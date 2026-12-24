<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SLAX_HML')!=='synthetic-only')exit(1);
require __DIR__.'/../inc/zabbix.php';require __DIR__.'/../inc/demo.php';
$c=require __DIR__.'/../inc/config.php';$db=portal_db($c['db']);synthetic_guard($db);$ids=[];$sources=[];$checks=0;
function assert4($b){global $checks;if(!$b)throw new RuntimeException('HTTP stage4 assertion '.($checks+1));$checks++;}
function call4($body,$auth='',array $extra=[],string $path='zabbix.php',string $method='POST'):array{
 $h=['Content-Type: application/json','X-Forwarded-Proto: https'];if($auth!=='')$h[]='X-Slax-Authorization: '.$auth;
 $r=@file_get_contents('http://127.0.0.1/portal/'.$path,false,stream_context_create(['http'=>['method'=>$method,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>10,'header'=>implode("\r\n",array_merge($h,$extra)),'content'=>$body]]));
 preg_match('/HTTP\/\S+ (\d+)/',$http_response_header[0]??'',$m);return [(int)($m[1]??0),(string)$r];
}
try{
 foreach(array_keys(ZBX_CASES) as $n=>$scenario){$name='http4'.bin2hex(random_bytes(5));portal_execute($db,"INSERT INTO users(account_type,company_name,full_name,email,password_hash,created_at,updated_at) VALUES ('client',?,?,?,'!',NOW(),NOW())",[$name,$name,$name.'@example.test']);$ids[]=$id=(int)$db->lastInsertId();$sources[]=$name;$key=bin2hex(random_bytes(32));$auth='Bearer '.$name.'.'.$key;
 portal_execute($db,'INSERT INTO zbx_source(instance,client_id,digest,issued) VALUES (?,?,?,NOW())',[$name,$id,hash('sha256',$key)]);
 $e=['event_id'=>'100','problem_id'=>'100','phase'=>'PROBLEM','scenario'=>$scenario,'severity'=>5];$body=json_encode($e);
 assert4(call4($body)[0]===401);assert4(call4($body,'Bearer '.$name.'.'.str_repeat('0',64))[0]===401);
 assert4(call4($body,$auth,[],'zabbix.php?tenant=1')[0]===400);
 assert4(call4(json_encode(['client_id'=>999]+$e),$auth)[0]===422);
 assert4(call4(str_repeat('x',1025),$auth)[0]===413);
 assert4(call4($body,$auth,['X-Slax-Authorization: '.$auth])[0]===401);
 if($n===1){assert4(call4(json_encode(['event_id'=>'101','phase'=>'RECOVERY','severity'=>0]+$e),$auth)[0]===202);}
 assert4(call4($body,$auth)[0]===201);assert4(call4($body,$auth)[0]===200);
 $t=portal_fetch_one($db,'SELECT t.* FROM tickets t JOIN service_snapshot s ON s.ticket_id=t.id WHERE t.user_id=? AND s.source=?',[$id,'zabbix']);assert4($t&&$t['status']==='open');
 assert4(call4(json_encode(['event_id'=>'101','phase'=>'RECOVERY','severity'=>0]+$e),$auth)[0]===($n===1?200:201));
 assert4(portal_fetch_one($db,'SELECT status FROM tickets WHERE id=?',[$t['id']])['status']==='open');
 portal_execute($db,'UPDATE zbx_source SET hits=60,bucket=UNIX_TIMESTAMP() DIV 60 WHERE instance=?',[$name]);assert4(call4($body,$auth)[0]===429);
 portal_execute($db,'UPDATE zbx_source SET revoked=NOW(),digest=NULL WHERE instance=?',[$name]);assert4(call4($body,$auth)[0]===401);
 }
 echo "PASS $checks stage4 real HTTP checks: three tenants, auth, schema, oversize, duplicate headers, replay, recovery, limits, revocation\n";
}finally{foreach($sources as $name){portal_execute($db,'DELETE FROM zbx_event WHERE instance=?',[$name]);portal_execute($db,'DELETE FROM zbx_source WHERE instance=?',[$name]);}foreach($ids as $id)portal_execute($db,'DELETE FROM users WHERE id=?',[$id]);}
