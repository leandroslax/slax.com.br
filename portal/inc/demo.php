<?php
declare(strict_types=1);
require_once __DIR__.'/service.php';

function synthetic_guard(PDO $db): void
{
    if (PHP_SAPI!=='cli' || getenv('SLAX_HML')!=='synthetic-only' ||
        $db->query('SELECT DATABASE()')->fetchColumn()!=='slax_stage1') throw new LogicException('HML sintética obrigatória');
}

function demo_plan(): Generator
{
    $subjects=['Oracle · revisar crescimento de tablespace','SQL Server · plano de consulta lento',
        'Backup · validar restauração em laboratório','Performance · reduzir leituras de índice',
        'Alertas · investigar atraso de réplica','Manutenção · revisar estatísticas'];
    $calendar=SERVICE_DEFAULT;
    $calendar['holidays']=['2026-10-12','2026-11-02','2026-11-20','2026-12-25'];
    foreach ([10,11,12] as $month) {
        $start=service_time("2026-$month-01 09:00");
        for ($i=0;$i<24;$i++) {
            $phase=$i%6;
            $group=intdiv($i,6);
            $slot=($group+$phase)%4;
            $priority=['critical','high','normal','low'][$slot];
            $policy=['name'=>'[DEMO] P'.($slot+1),'priority'=>$priority,'synthetic'=>true,'calendar'=>$calendar,
                'response_hours'=>[1,2,4,8][$slot],'resolution_hours'=>[4,8,16,32][$slot]];
            $created=service_due($calendar,$start,1+3600*(9*intdiv($i,2)+($i%2)))-1;
            $public=sprintf('DE3026%02X-%04X',$month,$i);
            $subject='[DEMO] '.$subjects[($phase+$group)%6].' · LAB-'.($group+1);
            $timeline=[[$created,'status','open',null]];
            $reply=$closed=$resolved=$workEnd=null;
            if ($phase) {
                $reply=$created+($group%2?10800:900);
                $workEnd=$reply+1800;
                $timeline[]=[$reply,'status','in_progress',null];
                $timeline[]=[$reply,'response','portal',null];
                if ($phase===2) $timeline[]=[$workEnd,'status','waiting_client','[DEMO] Aguardando janela do cliente'];
                if ($phase>=3) {
                    $resolved=$phase===3 && $month===12 ? service_time('2026-12-24 09:00') :
                        service_due($calendar,$created,3600*($group%2?10:2));
                    $timeline[]=[$resolved,'status','resolved',null];
                    if ($phase!==3 || $month!==12) {
                        $closed=$resolved+($phase===3?10800:600);
                        $timeline[]=[$closed,'status','closed',null];
                        if ($phase===5) $timeline[]=[$closed+300,'status','in_progress','[DEMO] Recorrência confirmada pelo cliente'];
                    }
                }
            }
            $owner=($i+$group)%2;
            yield compact('public','owner','subject','priority','policy','timeline','reply','workEnd','phase','closed','resolved','created');
        }
    }
}

function demo_seed(PDO $db,int $a,int $b,int $agent): int
{
    synthetic_guard($db);
    if (!$db->inTransaction() || $a===$b) throw new LogicException();
    foreach ([[$a,'client'],[$b,'client'],[$agent,'admin']] as [$id,$type]) {
        $u=portal_fetch_one($db,"SELECT full_name FROM users WHERE id=? AND account_type=? AND is_active=1
            AND email LIKE '%@example.test' FOR UPDATE",[$id,$type]);
        if (!$u) throw new LogicException('Conta sintética inválida');
        $names[$id]=$u['full_name'];
    }
    $count=0;
    foreach (demo_plan() as $item) {
        extract($item,EXTR_OVERWRITE);
        $client=[$a,$b][$owner];
        $existing=portal_fetch_one($db,'SELECT t.user_id,s.source FROM tickets t LEFT JOIN service_snapshot s ON s.ticket_id=t.id WHERE t.public_id=? FOR UPDATE',[$public]);
        if ($existing) {
            if ($existing['source']!=='demo' || (int)$existing['user_id']!==$client) throw new LogicException('Colisão DEMO');
            continue;
        }
        $last=end($timeline)[0];
        $state='open';
        foreach ($timeline as [, $kind, $value]) { if ($kind==='status') $state=$value; }
        $approval=$state==='resolved'?'pending':($state==='closed'?($phase===3?'auto_closed':'approved'):'none');
        $hasClosure=in_array($state,['closed','resolved'],true);
        $stamp=service_stamp($created);
        portal_execute($db,"INSERT INTO tickets(public_id,user_id,subject,description,category,priority,status,assigned_to,assigned_at,
            created_at,updated_at,sla_due_at,closure_requested_at,closure_due_at,closure_decision,closed_at,closure_note)
            VALUES (?,?,?,?,'dba',?,?,?,?,?,?,?,?,?,?,?,?)",
            [$public,$client,$subject,$subject.' · Evidência sintética para validação de atendimento.',$priority,$state,
            $reply?$agent:null,$reply?service_stamp($reply):null,$stamp,service_stamp($last),
            ($state==='waiting_client' || $resolved)?null:service_deadline($policy,$stamp),
            $hasClosure?service_stamp($resolved):null,$hasClosure?service_stamp($resolved+10800):null,$approval,
            $state==='closed'?service_stamp($closed):null,$hasClosure?'[DEMO] Validação técnica concluída':null]);
        $id=(int)$db->lastInsertId();
        service_snapshot($db,$id,$policy,$stamp,'demo',$client);
        foreach ($timeline as $i=>[$at,$kind,$value,$reason]) {
            $actor=$i===0 || $value==='closed' || ($phase===5 && $at>$closed)?$client:$agent;
            if ($value==='closed' && $phase===3) $actor=null;
            if ($i) service_event($db,$id,$kind,$value,$actor,$reason,service_stamp($at));
            $body=$reason??match($value) {
                'open'=>$subject,'portal'=>'[DEMO] Análise iniciada em laboratório.',
                'resolved'=>'[DEMO] Validação técnica concluída.','closed'=>'[DEMO] Encerramento confirmado.',default=>null
            };
            if ($body!==null) portal_execute($db,'INSERT INTO ticket_comments(ticket_id,user_id,author_name,author_role,body,created_at) VALUES (?,?,?,?,?,?)',
                [$id,$actor,$names[$actor]??'Sistema',$actor===null?'system':($actor===$client?'client':'admin'),$body,service_stamp($at)]);
        }
        if ($reply) portal_execute($db,'INSERT INTO ticket_time_entries(ticket_id,user_id,started_at,ended_at,duration_minutes,note,created_at)
            VALUES (?,?,?,?,30,?,?)',[$id,$agent,service_stamp($reply),service_stamp($workEnd),$subject,service_stamp($reply)]);
        ++$count;
    }
    return $count;
}
