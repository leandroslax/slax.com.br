<?php
declare(strict_types=1);
// Disposable database only. Workers share an ephemeral random test credential over stdin.
if (PHP_SAPI!=='cli' || getenv('SLAX_HML')!=='synthetic-only') exit(1);
ini_set('zend.exception_ignore_args','1');
require __DIR__.'/../inc/zabbix.php';
require __DIR__.'/../inc/demo.php';
require __DIR__.'/../inc/auth.php';
require __DIR__.'/../inc/metrics.php';
$config=require __DIR__.'/../inc/config.php';
if ($config['db']['name']!=='slax_stage1') exit(1);
$db=portal_db($config['db']);
synthetic_guard($db);
function check4(bool $ok): void
{
    if (!$ok) throw new RuntimeException('stage4 assertion failed');
}
if (($argv[1]??'')==='worker') {
    echo "ready\n";
    [$header,$body]=json_decode(stream_get_contents(STDIN),true,3,JSON_THROW_ON_ERROR);
    echo zbx_receive($db,$header,$body)[0];
    exit;
}
$proxy=['REMOTE_ADDR'=>'192.0.2.9','HTTP_X_FORWARDED_PROTO'=>'https'];
check4(!zbx_https($proxy,'') && !zbx_https($proxy,'192.0.2.8') && zbx_https($proxy,'192.0.2.9'));
check4(zbx_https(['HTTPS'=>'on'],'') && !zbx_https(['HTTPS'=>'off'],''));
check4(!zbx_https(['HTTP_X_FORWARDED_PROTO'=>'https,http']+$proxy,'192.0.2.9'));
$prefix='lab'.bin2hex(random_bytes(5));
$workers=[];
$owners=[];
try {
    foreach (array_keys(ZBX_CASES) as $i=>$scenario) {
        $name=$prefix.'-'.$i;
        portal_execute($db,"INSERT INTO users(account_type,role,company_name,full_name,email,password_hash,created_at,updated_at)
            VALUES ('client','analyst',?,?,?,'!',NOW(),NOW())",[$name,$name,$name.'@example.test']);
        $owners[$i]=$owner=(int)$db->lastInsertId();
        $key=bin2hex(random_bytes(32));
        $header="Bearer $name.$key";
        portal_execute($db,'INSERT INTO zbx_source(instance,client_id,digest,issued) VALUES (?,?,?,NOW())',
            [$name,$owner,hash('sha256',$key)]);
        $problem=['phase'=>'PROBLEM','event_id'=>'10','problem_id'=>'10','scenario'=>$scenario,'severity'=>3+$i];
        $body=json_encode($problem);
        $recovery=json_encode(['phase'=>'RECOVERY','event_id'=>'11','severity'=>0]+$problem);
        $send=fn(string $raw)=>zbx_receive($db,$header,$raw)[0];
        check4(zbx_receive($db,'',$body)[0]===401);
        check4(zbx_receive($db,"Bearer $name.".str_repeat('0',64),$body)[0]===401);
        foreach ([['tenant'=>1],['owner'=>1],['source'=>'zabbix'],['client_id'=>1],['severity'=>'1'],
            ['severity'=>true],['severity'=>6],['event_id'=>10],['problem_id'=>'01'],['phase'=>'OK'],
            ['scenario'=>'unknown']] as $bad) check4($send(json_encode($bad+$problem))===422);
        check4($send('{"phase":"RECOVERY",'.substr($body,1))===422);
        check4($send('{')===422 && $send(str_repeat(' ',1025))===413);
        check4(!portal_fetch_one($db,'SELECT id FROM tickets WHERE user_id=?',[$owner]));
        if ($i===1) {
            check4($send($recovery)===202 && $send($recovery)===200);
            check4(!portal_fetch_one($db,'SELECT id FROM tickets WHERE user_id=?',[$owner]));
            check4($send(json_encode(['scenario'=>'database_down']+$problem))===409);
        }
        if ($i===2) {
            for ($j=0;$j<2;$j++) {
                $proc=proc_open([PHP_BINARY,__FILE__,'worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                check4(is_resource($proc));
                $workers[]=[$proc,$pipes];
            }
            foreach ($workers as [, $io]) check4(fgets($io[1])==="ready\n");
            foreach ($workers as [, $io]) {
                fwrite($io[0],json_encode([$header,$body]));
                fclose($io[0]);
            }
            foreach ($workers as [$proc,$io]) {
                $codes[]=(int)stream_get_contents($io[1]);
                check4(proc_close($proc)===0);
            }
            sort($codes);
            check4($codes===[200,201]);
        } else {
            check4($send($body)===201);
        }
        check4($send($body)===200 && $send(json_encode(['severity'=>1]+$problem))===409);
        if ($i!==1) check4($send($recovery)===201);
        check4($send($recovery)===200);
        check4($send(json_encode(['phase'=>'RECOVERY','event_id'=>'12']+$problem))===409);
        $tickets=portal_fetch_all($db,'SELECT t.*,s.source,s.resolution_due FROM tickets t
            LEFT JOIN service_snapshot s ON s.ticket_id=t.id WHERE t.user_id=?',[$owner]);
        check4(count($tickets)===1);
        $t=$tickets[0];
        check4($t['status']==='open' && $t['priority']===($i?'critical':'high') &&
            $t['source']==='zabbix' && $t['sla_due_at']===$t['resolution_due']);
        if (classification_enabled()) check4(count(portal_fetch_all($db,'SELECT id FROM classification_mock WHERE ticket_id=? AND tenant=?',[$t['id'],$owner]))===1);
        check4(count(portal_fetch_all($db,'SELECT id FROM zbx_event WHERE instance=? AND ticket_id=?',[$name,$t['id']]))===2);
        check4(count(portal_fetch_all($db,'SELECT id FROM service_event WHERE ticket_id=?',[$t['id']]))===1);
        $_SESSION['portal_user']=['id'=>$owner,'account_type'=>'client'];
        $report=report_load($db,['source'=>'zabbix'],time());
        check4(array_column($report['rows'],'ticket')===[$t['public_id']]);
        check4(!isset($report['rows'][0]['technician']));
        check4(report_load($db,['source'=>'portal'],time())['rows']===[]);
        portal_execute($db,'UPDATE zbx_source SET bucket=UNIX_TIMESTAMP() DIV 60,hits=60 WHERE instance=?',[$name]);
        check4($send($body)===429);
        portal_execute($db,'UPDATE zbx_source SET digest=NULL,revoked=NOW() WHERE instance=?',[$name]);
        check4($send($body)===401);
    }
    echo "stage4 database PASS\n";
} finally {
    foreach ($workers as [$proc,$io]) {
        foreach ($io as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($proc)) proc_close($proc);
    }
    foreach ($owners as $i=>$owner) {
        $name=$prefix.'-'.$i;
        portal_execute($db,'DELETE FROM zbx_event WHERE instance=?',[$name]);
        portal_execute($db,'DELETE FROM zbx_source WHERE instance=?',[$name]);
        if (classification_enabled()) {
            portal_execute($db,'DELETE FROM classification_mock WHERE tenant=?',[$owner]);
            portal_execute($db,'DELETE FROM classification_budget WHERE tenant=?',[$owner]);
        }
        portal_execute($db,'DELETE FROM users WHERE id=?',[$owner]);
    }
}
