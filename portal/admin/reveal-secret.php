<?php
declare(strict_types=1);
require __DIR__.'/../inc/bootstrap.php';
header('Cache-Control: no-store');header('Content-Type: application/json; charset=UTF-8');header('X-Content-Type-Options: nosniff');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
$user=portal_require_admin();portal_authorize(portal_is_ceo());
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('{}');}
portal_verify_csrf();$field=(string)($_POST['field']??'');portal_authorize(in_array($field,['username','secret','mfa_info'],true));
$access=portal_fetch_one($pdo,'SELECT id,username,secret,mfa_info FROM knowledge_accesses WHERE id=:id',['id'=>(int)($_POST['access_id']??0)]);
if(!$access){http_response_code(404);exit('{}');}
portal_execute($pdo,'INSERT INTO security_audit(actor_id,event,resource_id,field_name) VALUES(:actor,:event,:resource,:field)',['actor'=>$user['id'],'event'=>'knowledge_reveal','resource'=>$access['id'],'field'=>$field]);
echo json_encode(['value'=>portal_decrypt_secret($access[$field])],JSON_THROW_ON_ERROR);
