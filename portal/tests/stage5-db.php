<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('SLAX_HML')!=='synthetic-only') exit(1);
ini_set('zend.exception_ignore_args','1');
require_once __DIR__.'/../inc/db.php';
require_once __DIR__.'/../inc/demo.php';
require_once __DIR__.'/../inc/closure.php';
require_once __DIR__.'/../inc/helpers.php';
$config=require __DIR__.'/../inc/config.php';
if ($config['db']['name']!=='slax_stage1') exit(1);
$db=portal_db($config['db']);
synthetic_guard($db);
putenv('SLAX_CLASSIFICATION=MOCK');
if (isset($argv[1])) {
    echo "ready\n";
    fgets(STDIN);
    $claim=classification_claim($db,(int)$argv[1]);
    if ($claim) classification_finish($db,$claim,new MockClassification());
    echo (int)(bool)$claim;
    exit;
}
require __DIR__.'/stage5.php';
$owners=[];
$workers=[];
$make=static function(int $tenant) use ($db): int {
    portal_execute($db,"INSERT INTO tickets(public_id,user_id,subject,category,description,created_at,updated_at)
        VALUES (?,?,'SQL indisponível','other','SYNTHETIC',NOW(),NOW())",[portal_public_id(),$tenant]);
    return (int)$db->lastInsertId();
};
$jobFor=static fn(int $id)=>portal_fetch_one($db,'SELECT * FROM classification_mock WHERE ticket_id=?',[$id]);
$resetRate=static fn(int $tenant)=>portal_execute($db,'UPDATE classification_budget SET next_request=NULL WHERE tenant=?',[$tenant]);
try {
    foreach (['A','B','C'] as $label) {
        $name='mock'.$label.bin2hex(random_bytes(5));
        portal_execute($db,"INSERT INTO users(account_type,role,company_name,full_name,email,password_hash,created_at,updated_at)
            VALUES ('client','analyst',?,?,?,'!',NOW(),NOW())",[$name,$name,$name.'@example.test']);
        $owners[]=$owner=(int)$db->lastInsertId();
        $ids[]=$id=$make($owner);
        putenv('SLAX_CLASSIFICATION');
        classification_opened($db,$id,$owner);
        check5(!$jobFor($id));
        putenv('SLAX_CLASSIFICATION=MOCK');
        classification_opened($db,$id,$owner);
        classification_opened($db,$id,$owner);
        check5((int)$jobFor($id)['tenant']===$owner &&
            (int)portal_fetch_one($db,'SELECT jobs FROM classification_budget WHERE tenant=?',[$owner])['jobs']===1);
    }
    [$a,$b,$c]=$owners;
    [$one,$two,$three]=$ids;
    foreach ([1,2] as $_) {
        $proc=proc_open([PHP_BINARY,__FILE__,(string)$jobFor($one)['id']],[['pipe','r'],['pipe','w']],$pipes);
        $workers[]=[$proc,$pipes];
        check5(trim(fgets($pipes[1]))==='ready');
    }
    foreach ($workers as [$proc,$io]) fwrite($io[0],"go\n");
    $wins=0;
    foreach ($workers as [$proc,$io]) $wins+=(int)stream_get_contents($io[1]);
    check5($wins===1 && $jobFor($one)['state']==='ready' && (int)$jobFor($one)['attempts']===1);
    $claim=classification_claim($db,(int)$jobFor($two)['id']);
    portal_execute($db,'UPDATE tickets SET user_id=? WHERE id=?',[$c,$two]);
    portal_execute($db,'UPDATE tickets SET user_id=? WHERE id=?',[$b,$two]);
    classification_finish($db,$claim,$mock);
    check5($jobFor($two)['failure']==='stale');
    $claim=classification_claim($db,(int)$jobFor($three)['id']);
    portal_execute($db,'UPDATE classification_mock SET due=NOW()-INTERVAL 1 SECOND WHERE id=?',[$claim[0]]);
    classification_finish($db,$claim,$mock);
    check5(!classification_claim($db,(int)$claim[0]) && $jobFor($three)['failure']==='timeout');
    $invalid=$make($b);
    classification_opened($db,$invalid,$b);
    $resetRate($b);
    $claim=classification_claim($db,(int)$jobFor($invalid)['id']);
    classification_finish($db,$claim,new class implements ClassificationProvider {
        public function classify(array $input): string {
            return '{"category":"x@example.test","reasoning_content":"SYNTHETIC"}';
        }
    });
    check5($jobFor($invalid)['failure']==='invalid' && $jobFor($invalid)['category']===null
        && !str_contains(json_encode($jobFor($invalid)),'SYNTHETIC'));
    $retry=$make($a);
    classification_opened($db,$retry,$a);
    $jid=(int)$jobFor($retry)['id'];
    portal_execute($db,'UPDATE classification_budget SET next_request=NOW()+INTERVAL 1 MINUTE WHERE tenant=?',[$a]);
    check5(!classification_claim($db,$jid) && !(int)$jobFor($retry)['attempts']);
    $fault=new class implements ClassificationProvider {
        public int $calls=0;
        public function classify(array $input): string {
            throw new RuntimeException('SYNTHETIC',++$this->calls===1?429:408);
        }
    };
    foreach (['rate','timeout','timeout'] as $i=>$failure) {
        $resetRate($a);
        portal_execute($db,'UPDATE classification_mock SET due=NOW() WHERE id=?',[$jid]);
        $claim=classification_claim($db,$jid);
        classification_finish($db,$claim,$fault);
        classification_finish($db,$claim,$fault);
        check5($fault->calls===$i+1 && $jobFor($retry)['failure']===$failure &&
            $jobFor($retry)['state']===($i===2?'error':'pending') && !classification_claim($db,$jid));
    }
    foreach (['tokens=32000','requests=60'] as $i=>$limit) {
        $owner=$owners[$i];
        $id=$make($owner);
        classification_opened($db,$id,$owner);
        portal_execute($db,"UPDATE classification_budget SET $limit WHERE tenant=?",[$owner]);
        check5(!classification_claim($db,(int)$jobFor($id)['id']) && $jobFor($id)['failure']==='budget');
    }
    portal_execute($db,'UPDATE classification_budget SET jobs=40 WHERE tenant=?',[$c]);
    $id=$make($c);
    classification_opened($db,$id,$c);
    check5(!$jobFor($id));
    $db->exec('CREATE TEMPORARY TABLE classification_mock (unavailable INT)');
    $id=$make($c);
    classification_opened($db,$id,$c);
    check5(!$db->inTransaction() && (bool)portal_fetch_one($db,'SELECT id FROM tickets WHERE id=?',[$id]));
    $db->exec('DROP TEMPORARY TABLE classification_mock');
    echo "MOCK database PASS\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    foreach ($workers as [$proc,$io]) {
        foreach ($io as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($proc)) proc_close($proc);
    }
    foreach ($owners as $tenant) {
        portal_execute($db,'DELETE FROM classification_mock WHERE tenant=?',[$tenant]);
        portal_execute($db,'DELETE FROM classification_budget WHERE tenant=?',[$tenant]);
        portal_execute($db,'DELETE FROM users WHERE id=?',[$tenant]);
    }
}
