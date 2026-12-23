<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../inc/helpers.php';require __DIR__.'/../inc/db.php';$cfg=require __DIR__.'/../inc/config.php';$GLOBALS['portal_app_config']=$cfg;if($cfg['db']['name']!=='slax_stage1'){throw new RuntimeException('Synthetic only');}$pdo=portal_db($cfg['db']);$tag='migration'.bin2hex(random_bytes(6));$dir=sys_get_temp_dir().'/'.$tag;mkdir($dir,0700);$name=$tag.'.png';$to=portal_upload_directory().'/'.$name;$uid=0;
try{
$pdo->prepare('INSERT INTO users(account_type,company_name,full_name,email,password_hash,created_at,updated_at) VALUES(?,?,?,?,?,NOW(),NOW())')->execute(['client','SYNTHETIC',$tag,$tag.'@example.test',password_hash($tag,PASSWORD_DEFAULT)]);$uid=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO tickets(public_id,user_id,subject,category,description,created_at,updated_at) VALUES(?,?,?,?,?,NOW(),NOW())')->execute([substr($tag,0,20),$uid,'SYNTHETIC','dba','SYNTHETIC']);$tid=(int)$pdo->lastInsertId();$pdo->prepare('INSERT INTO ticket_comments(ticket_id,author_name,body,created_at) VALUES(?,?,?,NOW())')->execute([$tid,'SYNTHETIC','SYNTHETIC']);$cid=(int)$pdo->lastInsertId();
$bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII=');file_put_contents($dir.'/'.$name,$bytes);
$pdo->prepare('INSERT INTO ticket_attachments(ticket_id,comment_id,original_name,file_name,file_path,mime_type,file_size,created_at) VALUES(?,?,?,?,?,?,?,NOW())')->execute([$tid,$cid,$name,$name,'uploads/tickets/'.$name,'image/png',strlen($bytes)]);
$cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../ops/migrate-attachments.php').' '.escapeshellarg($dir).' >/dev/null 2>&1';
exec($cmd,$out,$code);if($code!==0||file_get_contents($to)!==$bytes||!is_file($dir.'/'.$name)){throw new RuntimeException('Copy/original preservation failed');}
exec($cmd,$out,$code);if($code!==0||file_get_contents($to)!==$bytes){throw new RuntimeException('Idempotence failed');}
file_put_contents($to,'SYNTHETIC DIFFERENT');exec($cmd,$out,$code);if($code===0||file_get_contents($to)!=='SYNTHETIC DIFFERENT'){throw new RuntimeException('Conflict fail-closed failed');}
echo "PASS 3 legacy attachment migration checks: copied with source/DB preserved, idempotent repeat, conflicting target rejected without overwrite.\n";
}finally{if($uid){$pdo->exec('DELETE FROM users WHERE id='.$uid);}@unlink($to);@unlink($dir.'/'.$name);@rmdir($dir);}
