<?php
declare(strict_types=1);
require_once __DIR__.'/report.php';
require_once __DIR__.'/demo.php';

function monthly_window(int $now,int $day=1,int $hour=8): array
{
    if ($day<1 || $day>28 || $hour<0 || $hour>23) throw new InvalidArgumentException();
    $local=(new DateTimeImmutable("@$now"))->setTimezone(new DateTimeZone(SERVICE_ZONE));
    $first=$local->modify('first day of this month')->setTime(0,0);
    $previous=$first->modify('-1 month');
    return ['from'=>$previous->format('Y-m-d'),'to'=>$first->modify('-1 day')->format('Y-m-d'),
        'competence'=>$previous->format('Y-m'),'due'=>$local >= $first->modify('+'.($day-1).' days')->setTime($hour,0)];
}

function monthly_config(PDO $db,int $client): array
{
    synthetic_guard($db);
    if (!$db->inTransaction()) throw new LogicException();
    $c=portal_fetch_one($db,"SELECT c.* FROM monthly_config c JOIN users u ON u.id=c.client_id
        WHERE c.client_id=? AND u.is_active=1 AND u.account_type='client' AND u.email LIKE '%@example.test' FOR UPDATE",[$client]);
    if (!$c || $c['report_version']<1) throw new LogicException('Configuração indisponível');
    $list=array_unique(array_map('trim',explode(',',strtolower($c['recipients']))));
    foreach ($list as $email) {
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || !str_ends_with($email,'@example.test')) throw new LogicException('Somente destinos de teste');
    }
    sort($list,SORT_STRING);
    $c['recipients']=implode(',',$list);
    $c['signature']=hash('sha256',implode('|',[$client,$c['recipients'],$c['report_version'],$c['run_day'],$c['run_hour']]));
    return $c;
}

function monthly_audit(PDO $db,int $client,string $job,string $action): void
{
    portal_execute($db,'INSERT INTO monthly_audit(client_id,job,action_name) VALUES (?,?,?)',[$client,$job,$action]);
}

function monthly_run(PDO $db,int $client,string $action,int $now,string $confirm=''): array
{
    $c=monthly_config($db,$client);
    $w=monthly_window($now,(int)$c['run_day'],(int)$c['run_hour']);
    $signature=$c['signature'];
    $job=hash('sha256',implode('|',[$client,$w['competence'],$c['report_version'],$c['recipients']]));
    $meta=$w+['job'=>$job,'client'=>$client,'recipients'=>$c['recipients'],'version'=>$c['report_version']];
    if ($action==='activate') {
        if ($confirm!==$signature || $c['preview_hash']!==$signature) throw new LogicException('Prévia obrigatória');
        portal_execute($db,'UPDATE monthly_config SET activated_hash=? WHERE client_id=?',[$signature,$client]);
        monthly_audit($db,$client,$job,'activated-local');
        return $meta;
    }
    if ($action==='queue') {
        if ($c['activated_hash']!==$signature || !$w['due']) throw new LogicException('Inativo ou antes da janela');
        $old=portal_fetch_one($db,'SELECT state FROM monthly_outbox WHERE job=? FOR UPDATE',[$job]);
        if ($old) return $meta+$old;
    }
    $r=report_load($db,$w,$now,$client);
    if ($action==='dry-run') return $meta+['report'=>$r];
    if ($action==='preview') {
        portal_execute($db,'UPDATE monthly_config SET preview_hash=? WHERE client_id=?',[$signature,$client]);
        monthly_audit($db,$client,$job,'preview');
        return $meta+['confirm'=>$signature,'report'=>$r];
    }
    if ($action!=='queue') throw new InvalidArgumentException();
    $attachment=report_pdf($r);
    portal_execute($db,'INSERT INTO monthly_outbox(job,client_id,competence,report_version,recipients,attachment,next_try)
        VALUES (?,?,?,?,?,?,?)',[$job,$client,$w['competence'],$c['report_version'],$c['recipients'],$attachment,service_stamp($now)]);
    monthly_audit($db,$client,$job,'pending');
    return $meta+['state'=>'pending'];
}

// Test-only transactional sink. No SMTP or delivery command is exposed.
function monthly_test_dispatch(PDO $db,int $client,string $job,int $now,callable $sink): string
{
    $c=monthly_config($db,$client);
    $j=portal_fetch_one($db,'SELECT * FROM monthly_outbox WHERE job=? AND client_id=? FOR UPDATE',[$job,$client]);
    if (!$j || $c['signature']!==$c['activated_hash'] || $c['recipients']!==$j['recipients'] ||
        $c['report_version']!=$j['report_version']) throw new LogicException('Entrega negada');
    if ($j['state']!=='pending' || service_time($j['next_try'])>$now) return $j['state'];
    $attempt=(int)$j['attempts']+1;
    try {
        $ok=$sink($job,$j['recipients'],'SLAX-'.$j['competence'].'.pdf',$j['attachment'])===true;
    } catch (Throwable) {
        $ok=false;
    }
    $state=$ok?'sent':($attempt>=3?'failed':'pending');
    portal_execute($db,'UPDATE monthly_outbox SET state=?,attempts=?,next_try=? WHERE job=? AND client_id=?',
        [$state,$attempt,service_stamp($now+300*$attempt),$job,$client]);
    monthly_audit($db,$client,$job,'test-'.$state);
    return $state;
}
