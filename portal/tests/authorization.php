<?php
declare(strict_types=1);
require __DIR__.'/../inc/db.php';
require __DIR__.'/../inc/auth.php';
$config=require __DIR__.'/../inc/config.php';
$pdo=portal_db($config['db']);
if ($config['db']['name'] !== 'slax_stage1') { throw new RuntimeException('Synthetic database only'); }
foreach(glob(__DIR__.'/../sql/migrations/*.sql') as $file){$pdo->exec(file_get_contents($file));}
session_start();
$checks=0;
function check(bool $condition,string $message):void {global $checks;if(!$condition){throw new RuntimeException($message);} $checks++;}
$pdo->beginTransaction();
try {
$insert=$pdo->prepare('INSERT INTO users (account_type,role,team_categories,company_name,full_name,email,password_hash,is_active,created_at,updated_at) VALUES (?,?,?,?,?,?,?,1,NOW(),NOW())');
$users=[];
foreach(['clientA','clientB','ceo','manager','coordinator','analyst','support','commercial'] as $name){
$type=str_starts_with($name,'client')?'client':'admin';
$insert->execute([$type,$type==='admin'?$name:'analyst','["dba"]','FICTICIO '.$name,$name,$name.'@example.test',password_hash('synthetic-only-not-a-login',PASSWORD_DEFAULT)]);
$users[$name]=portal_fetch_one($pdo,'SELECT * FROM users WHERE id=:id',['id'=>(int)$pdo->lastInsertId()]);
}
$tickets=[];
foreach([['clientA','dba',null],['clientB','cloud',null],['clientB','dba','analyst'],['clientA','cloud','manager']] as $i=>[$owner,$cat,$assignee]){
$pdo->prepare('INSERT INTO tickets (public_id,user_id,assigned_to,subject,category,description,created_at,updated_at) VALUES (?,?,?,?,?,?,NOW(),NOW())')->execute(['TEST-'.bin2hex(random_bytes(5)),$users[$owner]['id'],$assignee?$users[$assignee]['id']:null,'FICTICIO '.$i,$cat,'SYNTHETIC']);
$tickets[]=portal_fetch_one($pdo,'SELECT * FROM tickets WHERE id=:id',['id'=>(int)$pdo->lastInsertId()]);
}
$expected=['clientA'=>[true,false,false,true],'clientB'=>[false,true,true,false],'ceo'=>[true,true,true,true],'manager'=>[true,false,true,true],'coordinator'=>[true,false,true,false],'analyst'=>[true,false,true,false],'support'=>[true,true,true,true],'commercial'=>[true,true,true,true]];
foreach($users as $name=>$user){$_SESSION['portal_user']=$user;[$sql,$params]=portal_ticket_scope_sql('t');foreach($tickets as $i=>$ticket){check(portal_ticket_can_access($user,$ticket)===$expected[$name][$i],'policy '.$name.' '.$i);$params2=$params+['tid'=>$ticket['id']];$visible=portal_fetch_one($pdo,'SELECT t.id FROM tickets t WHERE t.id=:tid'.$sql,$params2)!==null;check($visible===$expected[$name][$i],'SQL '.$name.' '.$i);}}
foreach([[],['id'=>999,'account_type'=>'other'],['id'=>999,'account_type'=>'admin','role'=>'unknown']] as $unknown){$_SESSION['portal_user']=$unknown;[$sql,$params]=portal_ticket_scope_sql();check($sql===' AND 1 = 0','deny unknown');check(!portal_ticket_can_access($unknown,$tickets[0]),'deny predicate');}
$user=$users['manager'];$user['team_categories']=null;$_SESSION['portal_user']=$user;[$sql,$params]=portal_ticket_scope_sql();check(portal_fetch_one($pdo,'SELECT t.id FROM tickets t WHERE t.id=:tid'.$sql,$params+['tid'=>$tickets[0]['id']])===null,'no team denies unassigned');
$user=$users['analyst'];$user['access_stamp']=portal_access_stamp($user);$_SESSION['portal_user']=$user;portal_refresh_identity($pdo);check(portal_is_logged_in(),'active retained');$pdo->exec('UPDATE users SET is_active=0 WHERE id='.(int)$user['id']);portal_refresh_identity($pdo);check(!portal_is_logged_in(),'deactivation revokes');
$user=$users['manager'];$user['access_stamp']=portal_access_stamp($user);$_SESSION['portal_user']=$user;$pdo->exec("UPDATE users SET role='analyst' WHERE id=".(int)$user['id']);portal_refresh_identity($pdo);check(!portal_is_logged_in(),'role change revokes');
$pdo->rollBack();echo "PASS $checks checks: real MariaDB synthetic transaction, scope/predicate parity, A/B clients, six roles, deny default, no-team and session revocation. Fixtures rolled back.\n";
} catch(Throwable $e){if($pdo->inTransaction()){$pdo->rollBack();}throw $e;}
