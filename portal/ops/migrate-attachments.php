<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../inc/bootstrap.php';
$source=realpath($argv[1] ?? __DIR__.'/../uploads/tickets');$target=portal_upload_directory();
if(!is_dir($target) && !mkdir($target,0700,true)){throw new RuntimeException('Cannot create private storage');}
$count=0;$names=$pdo->query('SELECT file_name FROM ticket_attachments UNION SELECT file_name FROM chat_message_attachments')->fetchAll(PDO::FETCH_COLUMN);
foreach($names as $name){if(!preg_match('/^[A-Za-z0-9_.-]+$/D',$name)){throw new RuntimeException('Invalid registered filename');}$to=$target.'/'.$name;$from=$source===false?null:$source.'/'.$name;
if($from===null||!is_file($from)){if(is_file($to)&&!is_link($to)){continue;}throw new RuntimeException('Missing registered source');}if(is_link($from)||is_link($to)){throw new RuntimeException('Symlink forbidden');}
if(!is_file($to)){$tmp=tempnam($target,'.migrate-');if(!copy($from,$tmp)){throw new RuntimeException('Copy failed');}chmod($tmp,0600);if(hash_file('sha256',$from)!==hash_file('sha256',$tmp)){unlink($tmp);throw new RuntimeException('Copy verification failed');}if(!rename($tmp,$to)){throw new RuntimeException('Rename failed');}}
if(hash_file('sha256',$from)!==hash_file('sha256',$to)){throw new RuntimeException('Destination differs; stop');}$count++;}
echo "Verified $count registered legacy files. DB references and originals preserved.\n";
