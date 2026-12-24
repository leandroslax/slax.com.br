<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SLAX_HML')!=='synthetic-only')exit(1);
require __DIR__.'/../inc/helpers.php';require __DIR__.'/../inc/db.php';require __DIR__.'/../inc/monthly.php';
$c=require __DIR__.'/../inc/config.php';if($c['db']['name']!=='slax_stage1')exit(1);$db=portal_db($c['db']);synthetic_guard($db);
$now=service_time('2027-01-01 08:00');
if(($argv[1]??'')==='child'){$db->beginTransaction();$r=monthly_run($db,(int)$argv[2],'queue',$now);$db->commit();echo $r['job'];exit;}
$id=0;$workers=[];
try{
 $tag='monthly-'.bin2hex(random_bytes(5));
 portal_execute($db,"INSERT INTO users(account_type,company_name,full_name,email,password_hash,created_at,updated_at) VALUES ('client',?,?,?,'!',NOW(),NOW())",[$tag,$tag,$tag.'@example.test']);$id=(int)$db->lastInsertId();
 portal_execute($db,'INSERT INTO monthly_config(client_id,recipients) VALUES (?,?)',[$id,$tag.'@example.test']);
 $db->beginTransaction();$p=monthly_run($db,$id,'preview',$now);monthly_run($db,$id,'activate',$now,$p['confirm']);$db->commit();
 for($i=0;$i<2;$i++){$proc=proc_open([PHP_BINARY,__FILE__,'child',(string)$id],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('worker');fclose($pipes[0]);$workers[]=[$proc,$pipes];}
 $jobs=[];foreach($workers as [$proc,$pipes]){$jobs[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException('queue worker failed');}$workers=[];
 $row=portal_fetch_one($db,'SELECT COUNT(*) n FROM monthly_outbox WHERE client_id=?',[$id]);
 if(count(array_unique($jobs))!==1||strlen($jobs[0])!==64||(int)$row['n']!==1)throw new RuntimeException('concurrent duplicate');
 $attachment=portal_fetch_one($db,'SELECT attachment FROM monthly_outbox WHERE client_id=?',[$id])['attachment'];
 if(!str_starts_with($attachment,'%PDF-'))throw new RuntimeException('PDF');
 // Deliver only to the isolated GreenMail service, never a configured SMTP server.
 $sock=fsockopen('mail',3025,$errno,$error,5);if(!$sock)throw new RuntimeException('local SMTP');
 $reply=static function($sock):string{$out='';do{$line=fgets($sock);if($line===false)throw new RuntimeException('SMTP closed');$out.=$line;}while(($line[3]??'')==='-');return substr($out,0,3);};
 $reply($sock);foreach(['EHLO monthly.example.test','MAIL FROM:<reports@example.test>','RCPT TO:<'.$tag.'@example.test>','DATA'] as $cmd){fwrite($sock,$cmd."\r\n");if(!in_array($reply($sock),['250','354'],true))throw new RuntimeException('SMTP refused');}
 $mime="From: reports@example.test\r\nTo: $tag@example.test\r\nSubject: Synthetic monthly PDF\r\nMessage-ID: <$tag@example.test>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=monthlypdf\r\n\r\n--monthlypdf\r\nContent-Type: text/plain\r\n\r\nSynthetic test\r\n--monthlypdf\r\nContent-Type: application/pdf; name=SLAX-2026-12.pdf\r\nContent-Disposition: attachment; filename=SLAX-2026-12.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($attachment),76,"\r\n")."--monthlypdf--\r\n.\r\n";
 fwrite($sock,$mime);if($reply($sock)!=='250')throw new RuntimeException('SMTP DATA');fwrite($sock,"QUIT\r\n");fclose($sock);
 $box=imap_open('{mail:3143/imap/notls}INBOX',$tag.'@example.test','test');if(!$box)throw new RuntimeException('IMAP');
 try{$structure=imap_fetchstructure($box,1);$got=base64_decode(imap_fetchbody($box,1,'2'),true);if(!$structure||!is_string($got)||hash('sha256',$got)!==hash('sha256',$attachment))throw new RuntimeException('PDF attachment integrity');}finally{imap_delete($box,'1:*');imap_expunge($box);imap_close($box);}
 echo "PASS monthly simultaneous queue: one job; real PDF SMTP/IMAP byte integrity; empty tenant\n";
}finally{
 if($db->inTransaction())$db->rollBack();
 foreach($workers as [$proc,$pipes]){foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($proc);}
 if($id){foreach(['monthly_outbox','monthly_audit','monthly_config'] as $table)portal_execute($db,"DELETE FROM $table WHERE client_id=?",[$id]);portal_execute($db,'DELETE FROM users WHERE id=?',[$id]);}
}
