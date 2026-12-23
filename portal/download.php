<?php
declare(strict_types=1);
require __DIR__.'/inc/bootstrap.php';
$user=portal_require_login();$name=(string)($_GET['file']??'');
$deny=static function():never {http_response_code(404);exit('Arquivo não encontrado.');};
if($name==='' || strlen($name)>255 || !preg_match('/^[A-Za-z0-9_.-]+$/D',$name) || basename($name)!==$name){$deny();}
$rows=portal_fetch_all($pdo,'SELECT t.*, c.is_internal FROM ticket_attachments a INNER JOIN tickets t ON t.id=a.ticket_id INNER JOIN ticket_comments c ON c.id=a.comment_id AND c.ticket_id=t.id WHERE a.file_name=:name',['name'=>$name]);
if(!$rows){$rows=portal_fetch_all($pdo,'SELECT t.*, 0 AS is_internal FROM chat_message_attachments a INNER JOIN chat_messages m ON m.id=a.message_id INNER JOIN chat_threads ct ON ct.id=m.thread_id INNER JOIN tickets t ON t.id=ct.ticket_id AND t.user_id=ct.client_user_id WHERE a.file_name=:name',['name'=>$name]);}
if(count($rows)!==1 || !portal_ticket_can_access($user,$rows[0]) || (!portal_is_admin() && (int)$rows[0]['is_internal']===1)){$deny();}
$path=null;foreach([portal_upload_directory(),__DIR__.'/uploads/tickets'] as $dir){$base=realpath($dir);$candidate=realpath($dir.'/'.$name);if($base!==false && $candidate!==false && dirname($candidate)===$base && is_file($candidate) && !is_link($dir.'/'.$name)){$path=$candidate;break;}}
if($path===null){$deny();}$mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);if(!isset(portal_allowed_image_mimes()[$mime])){$deny();}
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header('Content-Type: '.$mime);header('Content-Disposition: inline; filename="'.basename($name).'"');header('Content-Length: '.filesize($path));readfile($path);
