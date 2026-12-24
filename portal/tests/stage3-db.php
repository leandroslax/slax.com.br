<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('SLAX_HML')!=='synthetic-only') exit(1);
require __DIR__.'/stage3.php';
require_once __DIR__.'/../inc/db.php';
require_once __DIR__.'/../inc/auth.php';
$config=require __DIR__.'/../inc/config.php';
if ($config['db']['name']!=='slax_stage1') exit(1);
$db=portal_db($config['db']);
synthetic_guard($db);
function refused3(callable $operation): void
{
    try { $operation(); } catch (LogicException) { return; }
    throw new RuntimeException('Expected denial');
}
$db->beginTransaction();
try {
    foreach (['client','client','admin'] as $index=>$type) {
        $name='fixture-'.$index.'-'.bin2hex(random_bytes(4));
        portal_execute($db,'INSERT INTO users(account_type,role,company_name,full_name,email,password_hash,created_at,updated_at)
            VALUES (?,?,?,?,?,?,NOW(),NOW())',[$type,$type==='admin'?'ceo':'analyst',$name,$name,$name.'@example.test','!']);
        $ids[]=(int)$db->lastInsertId();
        $names[]=$name;
    }
    [$a,$b,$agent]=$ids;
    expect3(demo_seed($db,$a,$b,$agent)===72 && demo_seed($db,$a,$b,$agent)===0,'repeat on clean DB');
    $_SESSION['portal_user']=['id'=>$agent,'role'=>'ceo','account_type'=>'admin'];
    $filters=['reference'=>'1','source'=>'demo'];
    $now=service_time('2027-01-01 08:00');
    $r=report_load($db,$filters,$now);
    expect3($r['flow']['opened']===24 && $r['flow']['minutes']===600 && $r['flow']['final']===48,'SQL totals');
    expect3(report_load($db,$filters+['queue'=>'free'],$now)['flow']['opened']===4,'queue');
    expect3(report_load($db,$filters+['client'=>(string)$a],$now)['flow']['opened']===12,'tenant');
    foreach (report_load($db,$filters,$now,null,true) as $plan) expect3(isset($plan[0]['table']),'EXPLAIN');

    portal_execute($db,"INSERT INTO sla_policies(name,priority,client_id,response_hours,resolution_hours,created_at,updated_at)
        VALUES ('test','high',?,1,3,NOW(),NOW())",[$a]);
    $policyId=(int)$db->lastInsertId();
    $p=service_policy($db,$a,'high');
    expect3((int)$p['id']===$policyId && (int)service_policy($db,$b,'high')['id']!==$policyId,'priority and owner');
    $stamp='2026-12-09 09:00:00';
    portal_execute($db,"INSERT INTO tickets(public_id,user_id,subject,category,description,created_at,updated_at)
        VALUES ('TEST3-ONE',?,'=FORMULA','dba','test',?,?)",[$a,$stamp,$stamp]);
    $id=(int)$db->lastInsertId();
    service_snapshot($db,$id,$p,$stamp,'portal',$a);
    portal_execute($db,'UPDATE sla_policies SET resolution_hours=9 WHERE id=?',[$policyId]);
    expect3(portal_fetch_one($db,'SELECT resolution_due FROM service_snapshot WHERE ticket_id=?',[$id])['resolution_due']==='2026-12-09 12:00:00','snapshot');
    foreach ([$a,$b] as $client) portal_execute($db,'INSERT INTO monthly_config(client_id,recipients) VALUES (?,?)',[$client,'review-'.$client.'@example.test']);
    refused3(fn()=>monthly_run($db,$a,'queue',$now));
    monthly_run($db,$a,'dry-run',$now);
    refused3(fn()=>monthly_run($db,$a,'activate',$now,'bad'));
    foreach ([$a,$b] as $client) {
        $preview=monthly_run($db,$client,'preview',$now);
        monthly_run($db,$client,'activate',$now,$preview['confirm']);
        $job=monthly_run($db,$client,'queue',$now)['job'];
        expect3($job===monthly_run($db,$client,'queue',$now)['job'],'repeat');
        refused3(fn()=>monthly_test_dispatch($db,$client===$a?$b:$a,$job,$now,fn()=>true));
        $received=[];
        $sink=static function($key,$to,$filename,$html) use (&$received,$client,$a): bool {
            $received[]=[$to,$filename,$html];
            return $client===$a && count($received)===2;
        };
        foreach ([0,1,300,900,2000] as $offset) $state=monthly_test_dispatch($db,$client,$job,$now+$offset,$sink);
        expect3($client===$a?($state==='sent' && count($received)===2):($state==='failed' && count($received)===3),'bounded retries');
        [$to,$filename,$html]=$received[0];
        expect3($to==='review-'.$client.'@example.test' && $filename==='SLAX-2026-12.pdf' && str_starts_with($html,'%PDF-') && str_contains($html,'[DEMO]')
            && str_contains($html,$names[$client===$a?0:1]) && !str_contains($html,$names[$client===$a?1:0]),'attachment isolation');
        expect3(portal_fetch_one($db,'SELECT COUNT(*) n FROM monthly_outbox WHERE job=?',[$job])['n']==1,'unique');
        portal_execute($db,'UPDATE monthly_config SET report_version=2 WHERE client_id=?',[$client]);
        refused3(fn()=>monthly_run($db,$client,'queue',$now));
    }
    echo "PASS MariaDB, plan, repeat, test sink\n";
} finally {
    $db->rollBack();
}
