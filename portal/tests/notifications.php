<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SLAX_HML')!=='synthetic-only')exit(1);
require __DIR__.'/../inc/helpers.php';require __DIR__.'/../inc/db.php';require __DIR__.'/../inc/auth.php';require __DIR__.'/../inc/portal_v2.php';require __DIR__.'/../inc/demo.php';
$config=require __DIR__.'/../inc/config.php';$db=portal_db($config['db']);synthetic_guard($db);$db->beginTransaction();
try{
$tag='notice'.bin2hex(random_bytes(5));
portal_execute($db,"INSERT INTO users(account_type,role,company_name,full_name,email,password_hash,created_at,updated_at) VALUES ('admin','analyst',?,?,?,'!',NOW(),NOW())",[$tag,$tag,$tag.'@example.test']);$owner=(int)$db->lastInsertId();$_SESSION['portal_user']=portal_fetch_one($db,'SELECT * FROM users WHERE id=?',[$owner]);
foreach([['open','-1 DAY'],['open','1 HOUR'],['waiting_client',null]] as [$status,$due]){
portal_execute($db,"INSERT INTO tickets(public_id,user_id,assigned_to,subject,category,description,status,sla_due_at,created_at,updated_at) VALUES (?,?,?,?,?,'SYNTHETIC',?,".($due?'DATE_ADD(NOW(), INTERVAL '.$due.')':'NULL').",NOW(),DATE_SUB(NOW(),INTERVAL 2 DAY))",[portal_public_id(),$owner,$owner,$tag,'dba',$status]);
}
$n=portal_notifications($db,true,$owner);
if(count($n['items'])!==3||$n['count']!==3)throw new RuntimeException('Notification quantity must exclude the 2h/24h labels');
if(!str_contains(json_encode($n['items']),'24h'))throw new RuntimeException('Missing waiting-age fixture');
echo "PASS notification count: three scoped tickets; 2h and 24h labels do not inflate count; transaction rolled back\n";
}finally{$db->rollBack();unset($_SESSION['portal_user']);}
