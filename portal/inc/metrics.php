<?php
declare(strict_types=1);
require_once __DIR__.'/service.php';

function report_period(array $input,int $now): array
{
    $today=substr(service_stamp($now),0,10);
    $from=$input['from'] ?? substr($today,0,7).'-01';
    $to=$input['to'] ?? $today;
    foreach ([$from,$to] as $day) {
        if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day) ||
            !checkdate((int)substr($day,5,2),(int)substr($day,8,2),(int)substr($day,0,4))) throw new InvalidArgumentException();
    }
    $start=service_time($from);
    $end=min($now+1,service_time($to.' +1 day'));
    if ($start >= $end || $end-$start > 366*86400+3600) throw new InvalidArgumentException();
    return [$from,$to,$start,$end];
}

// The CLI supplies only the configured client's id. Web callers always intersect session scope.
function report_load(PDO $db,array $input,int $now,?int $tenant=null,bool $explain=false): array
{
    if (($input['reference']??'')==='1') {
        $input['from']='2026-12-01';
        $input['to']='2026-12-24';
        $now=service_time('2026-12-24 10:00:00');
    }
    [$from,$to,$start,$end]=report_period($input,$now);
    if ($tenant!==null) {
        if (PHP_SAPI!=='cli' || $tenant<1) throw new LogicException();
        [$scopeSql,$params]=[' AND t.user_id=:scope_uid',['scope_uid'=>$tenant]];
        $staff=false;
    } else {
        [$scopeSql,$params]=portal_ticket_scope_sql();
        $staff=portal_is_admin();
    }
    $params['cut']=service_stamp($end);
    $filters=($input['reference']??'')==='1'?['reference'=>'1']:[];
    $fields=['client'=>'t.user_id','priority'=>'t.priority','category'=>'t.category','source'=>'s.source',
        'technician'=>'t.assigned_to','queue'=>"IF(t.assigned_to IS NULL,'free','assigned')"];
    foreach ($fields as $name=>$column) {
        $value=$input[$name] ?? '';
        if ($value==='') continue;
        if (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$value)
            || (!$staff && in_array($name,['client','technician'],true))
            || (in_array($name,['client','technician'],true) && !ctype_digit($value))) throw new InvalidArgumentException();
        $scopeSql.=" AND $column=:$name";
        $params[$name]=$filters[$name]=$value;
    }
    if (($input['status'] ?? '')!=='') {
        if (!is_string($input['status']) || !isset(portal_statuses()[$input['status']])) throw new InvalidArgumentException();
        $filters['status']=$input['status'];
    }
    $base=" FROM tickets t LEFT JOIN service_snapshot s ON s.ticket_id=t.id";
    $where=" WHERE t.created_at<:cut{$scopeSql}";
    $queries=[
        ["SELECT t.id,t.public_id,t.user_id,t.subject,t.category,t.priority,t.created_at,t.assigned_to,
            s.policy_json,s.source,s.response_due,s.resolution_due,u.company_name $base JOIN users u ON u.id=t.user_id $where ORDER BY t.created_at,t.id",$params],
        ["SELECT e.ticket_id,e.kind,e.happened,e.value_text,(LENGTH(e.reason)>0) AS reason
            $base JOIN service_event e ON e.ticket_id=t.id $where AND e.happened<:event_end ORDER BY e.ticket_id,e.happened,e.id",
            $params+['event_end'=>$params['cut']]],
        ["SELECT w.ticket_id,SUM(w.duration_minutes) AS minutes $base JOIN ticket_time_entries w ON w.ticket_id=t.id
            $where AND w.ended_at>=:start AND w.ended_at<:work_end AND w.duration_minutes IS NOT NULL GROUP BY w.ticket_id",
            $params+['start'=>service_stamp($start),'work_end'=>$params['cut']]]
    ];
    $own=!$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $sets=[];
        foreach ($queries as [$sql,$args]) $sets[]=portal_fetch_all($db,($explain?'EXPLAIN ':'').$sql,$args);
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own) $db->rollBack();
        throw $e;
    }
    if ($explain) return $sets;
    $events=[];
    foreach ($sets[1] as $e) $events[$e['ticket_id']][]=$e;
    return ['from'=>$from,'to'=>$to,'cutoff'=>service_stamp($end-1),'zone'=>SERVICE_ZONE,
        'label'=>'HML · TESTE SINTÉTICO · metas sem valor contratual','filters'=>$filters,
        'scope'=>$staff?'Equipe autorizada':'Conta do cliente']+
        report_metrics($sets[0],$events,array_column($sets[2],'minutes','ticket_id'),$start,$end,$filters['status']??null,$staff);
}

function report_stats(array $xs): array
{
    sort($xs,SORT_NUMERIC);
    $n=count($xs);
    return ['n'=>$n,'mean'=>$n?round(array_sum($xs)/$n,2):null,
        'median'=>$n?round(($xs[intdiv($n-1,2)]+$xs[intdiv($n,2)])/2,2):null,
        'p90'=>$n>=10?round($xs[(int)ceil(.9*$n)-1],2):null,'p95'=>$n>=20?round($xs[(int)ceil(.95*$n)-1],2):null];
}

function report_active(?string $s): bool
{
    return $s!==null && !in_array($s,['resolved','closed'],true);
}

function report_metrics(array $tickets,array $events,array $work,int $start,int $end,?string $status,bool $staff): array
{
    $flow=array_fill_keys(['opened','resolved','closed','reopened','initial','final','unknown','overdue','soon','paused','minutes'],0);
    if ($staff) $flow['escalated']=0;
    $flow['recurrence']=null;
    $aging=['<24h'=>0,'1–6d'=>0,'7–29d'=>0,'30d+'=>0];
    $trends=$groups=$durations=$rows=$hours=$samples=[];
    $sla=array_fill_keys(['response','resolution'],['met'=>0,'total'=>0,'overdue'=>0,'soon'=>0]);
    $bump=static function(array &$map,string $key,int $amount=1):void {
        $map[$key]=($map[$key]??0)+$amount;
    };
    $track=static function(int $at,?string $type) use (&$trends,&$flow):void {
        if ($type) ++$flow[$type];
        $dt=(new DateTimeImmutable("@$at"))->setTimezone(new DateTimeZone(SERVICE_ZONE));
        foreach (['day'=>'Y-m-d','week'=>'o-\WW','month'=>'Y-m'] as $unit=>$fmt) {
            $key=$dt->format($fmt);
            $trends[$unit][$key]??=array_fill_keys(['opened','resolved','closed','reopened'],0);
            if ($type) ++$trends[$unit][$key][$type];
        }
    };
    for ($day=$start;$day<$end;$day=service_time(substr(service_stamp($day),0,10).' +1 day')) $track($day,null);
    foreach ($tickets as $t) {
        $id=$t['id'];
        $history=$events[$id]??[];
        $created=service_time($t['created_at']);
        $known=$t['policy_json']!==null && ($history[0]['value_text']??null)==='open' && $history[0]['happened']===$t['created_at'];
        $state=$initial=null;
        $last=$created;
        $first=$changes=$spent=[];
        $recurrence=$escalated=false;
        foreach ($history as $e) {
            $at=service_time($e['happened']);
            if ($at >= $end) break;
            if ($at>=$start && $e['kind']==='recurrence') $recurrence=true;
            if ($staff && $at>=$start && $e['kind']==='escalation') $escalated=true;
            if ($e['kind']==='response') $first['response']??=$at;
            if ($e['kind']!=='status') continue;
            $next=$e['value_text'];
            if ($next==='resolved') $first['resolution']??=$at;
            if ($at<$start) $initial=$next;
            else {
                if ($state!==null) $bump($spent,$state,$at-max($start,$last));
                if (in_array($next,['resolved','closed'],true)) $changes[]=[$at,$next];
                if (in_array($state,['resolved','closed'],true) && report_active($next)) $changes[]=[$at,'reopened'];
            }
            $last=$at;
            $state=$next;
        }
        if ($status!==null && $status!==$state) continue;
        $active=report_active($state);
        $minutes=(int)($work[$id]??0);
        if ($last<$start && !$active && !$changes && !$minutes && !$recurrence && !$escalated && $state!==null) continue;
        if ($recurrence) $flow['recurrence']=($flow['recurrence']??0)+1;
        if ($escalated) ++$flow['escalated'];
        if ($created >= $start) $track($created,'opened');
        foreach ($changes as [$at,$type]) $track($at,$type);
        if (!$known) ++$flow['unknown'];
        if (report_active($initial)) ++$flow['initial'];
        if ($state!==null) $bump($spent,$state,$end-max($last,$start));
        foreach ($spent as $key=>$seconds) $bump($durations,$key,$seconds);
        if ($active) {
            ++$flow['final'];
            $age=($end-1-$created)/86400;
            $bump($aging,$age<1?'<24h':($age<7?'1–6d':($age<30?'7–29d':'30d+')));
        }
        $flow['minutes']+=$minutes;
        $client=$t['company_name'].' #'.$t['user_id'];
        if ($minutes) $bump($hours,$client.' · '.$t['category'],$minutes);
        $risk=[];
        $details=[];
        if ($known) {
            $p=json_decode($t['policy_json'],true,32,JSON_THROW_ON_ERROR);
            foreach (['response','resolution'] as $kind) {
                $hit=$first[$kind]??null;
                $stop=$hit??($end-1);
                $pauses=$kind==='resolution'?service_pauses($history,$stop):[];
                $due=$pauses?service_deadline($p,$t['created_at'],$kind,$pauses):$t[$kind.'_due'];
                $delta=service_time($due)-$stop;
                $details[$kind]=$hit===null?null:service_stamp($hit);
                $details[$kind.'_due']=$due;
                if ($hit!==null) {
                    if ($hit<$start) continue;
                    ++$sla[$kind]['total'];
                    if ($delta>=0) ++$sla[$kind]['met'];
                    $samples[$kind]['calendar'][]=($hit-$created)/3600;
                    $samples[$kind]['business'][]=service_elapsed($p['calendar'],$created,$hit,$pauses)/3600;
                } elseif ($active) {
                    $paused=$kind==='resolution' && $state==='waiting_client' && $pauses && end($pauses)[1]===$stop && $delta>0;
                    if ($paused) {
                        ++$flow['paused'];
                        $details['resolution_due']=null;
                        $risk['paused']=true;
                    } elseif ($delta<=7200) {
                        $flag=$delta<0?'overdue':'soon';
                        ++$sla[$kind][$flag];
                        $risk[$flag]=true;
                    }
                }
            }
        }
        if (isset($risk['overdue'])) ++$flow['overdue'];
        elseif (isset($risk['soon'])) ++$flow['soon'];
        foreach (['category'=>$t['category'],'priority'=>$t['priority'],'status'=>$state,'source'=>$t['source'],'client'=>$client] as $dim=>$key) {
            $groups[$dim]??=[];
            $bump($groups[$dim],$key??'N/D');
        }
        $row=['ticket'=>$t['public_id'],'subject'=>$t['subject'],'client'=>$client,'category'=>$t['category'],
            'priority'=>$t['priority'],'source'=>$t['source'],'status'=>$state,'opened'=>$t['created_at'],'minutes'=>$minutes,
            'risk'=>implode(',',array_keys($risk))]+$details;
        if ($recurrence) $row['recurrence']=true;
        if ($staff) {
            $groups['technician']??=[];
            $groups['queue']??=[];
            $bump($groups['technician'],$t['assigned_to']===null?'Sem responsável':'T'.(int)$t['assigned_to']);
            $bump($groups['queue'],$t['assigned_to']===null?'Livre':'Atribuída');
            $row['technician']=$t['assigned_to'];
            $row['escalated']=$escalated;
        }
        $rows[]=$row;
    }
    foreach ($sla as $kind=>$v) {
        $sla[$kind]['percent']=$v['total']?round(100*$v['met']/$v['total'],1):null;
        foreach (['calendar','business'] as $mode) $stats[$kind][$mode]=report_stats($samples[$kind][$mode]??[]);
    }
    $flow['net']=$flow['final']-$flow['initial'];
    $recommendations=[];
    if ($flow['recurrence']) $recommendations[]="Analisar causa raiz em {$flow['recurrence']} chamados com vínculo de recorrência.";
    if ($staff && $flow['escalated']) $recommendations[]="Verificar a tratativa dos {$flow['escalated']} chamados escalados.";
    if ($flow['overdue']) $recommendations[]="Priorizar os {$flow['overdue']} chamados com prazo vencido.";
    if ($flow['reopened']) $recommendations[]="Revisar os critérios de aceite das {$flow['reopened']} reaberturas.";
    if ($flow['unknown']) $recommendations[]="Validar a cobertura histórica de {$flow['unknown']} chamados antes de comparar metas.";
    if ($hours) {
        arsort($hours);
        $recommendations[]='Revisar capacidade em '.array_key_first($hours).' ('.round(reset($hours)/60,2).' h).';
    }
    $definitions=[
        'sla'=>'Primeira resposta pública humana (inclui chat e proposta técnica) e primeira resolução ocorridas no período. Metas congeladas na abertura. Só a resolução desconta espera justificada pelo cliente.',
        'risk'=>'Risco conta chamados ativos uma vez. Atraso prevalece sobre vencimento nas próximas duas horas corridas.',
        'flow'=>'Fila ativa exclui resolvidos e fechados. Saldo = final − inicial. Transições incluem novas resoluções após reabertura. Fechamento é o aceite ou encerramento automático.',
        'coverage'=>'Estado no corte, demais atributos atuais. Horas lançadas pelo término. Recorrência exige vínculo registrado. Sem inferência de disponibilidade ou satisfação.',
        'units'=>'Permanência em segundos corridos, trabalho em minutos e estatísticas em horas. N/D indica ausência de evidência ou amostra insuficiente.'
    ];
    return compact('definitions','flow','sla','stats','aging','durations','hours','groups','trends','rows','recommendations');
}

function report_cell(mixed $value): string
{
    $text=(string)$value;
    return preg_match('/^[\p{Z}\p{C}\s]*[=+@\-＝＋＠－]|^[\t\r\n]/u',$text) ? "'".$text : $text;
}
