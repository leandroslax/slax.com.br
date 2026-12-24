<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../inc/helpers.php';require __DIR__.'/../inc/db.php';require __DIR__.'/../inc/email_ingest.php';
$config=require __DIR__.'/../inc/config.php';$GLOBALS['portal_app_config']=$config;if($config['db']['name']!=='slax_stage1'){throw new RuntimeException('Synthetic DB only');}$pdo=portal_db($config['db']);$checks=0;
function ck(bool $v,string $m):void{global $checks;if(!$v){throw new RuntimeException($m);}$checks++;}
function smtp_line($s):string{$out='';do{$line=fgets($s);if($line===false){throw new RuntimeException('SMTP closed');}$out.=$line;}while(isset($line[3])&&$line[3]==='-');return $out;}
function send_local(string $sender,string $recipient,string $subject,string $id,string $mode='normal'):void{
$s=fsockopen('mail',3025,$errno,$error,5);if(!$s){throw new RuntimeException('Local SMTP unavailable');}smtp_line($s);
foreach(['EHLO synthetic.test','MAIL FROM:<'.$sender.'>','RCPT TO:<'.$recipient.'>','DATA'] as $line){fwrite($s,$line."\r\n");$reply=smtp_line($s);if(!in_array(substr($reply,0,3),['250','354'],true)){throw new RuntimeException('SMTP command failed');}}
$mime="From: $sender\r\nTo: $recipient\r\nSubject: $subject\r\nMessage-ID: <$id@example.test>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=slaxsynthetic\r\n\r\n--slaxsynthetic\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nSYNTHETIC EMAIL TEST\r\n--slaxsynthetic\r\nContent-Type: image/png; name=test.png\r\nContent-Disposition: attachment; filename=test.png\r\nContent-Transfer-Encoding: base64\r\n\r\niVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII=\r\n--slaxsynthetic--\r\n.\r\n";
if ($mode === 'parent') {
    $parent = substr($id,0,-2).'-1';
    $mime = str_replace("MIME-Version:", "In-Reply-To: <$parent@example.test>\r\nMIME-Version:", $mime);
}
if ($mode === 'inline') {
    $mime = str_replace(
        ["text/plain; charset=UTF-8", "SYNTHETIC EMAIL TEST", "image/png; name=test.png", "attachment; filename=test.png"],
        ["text/html; charset=UTF-8", "<p>Safe reply</p><script>void(0)</script><img src=\"cid:fixture\">", "image/png", "inline\r\nContent-ID: <fixture>"],
        $mime
    );
}
if ($mode === 'bad') {
    $mime = preg_replace('/iVBOR[^\r\n]+/', base64_encode('<svg></svg>'), $mime);
}
fwrite($s,$mime);if(substr(smtp_line($s),0,3)!=='250'){throw new RuntimeException('SMTP delivery failed');}fwrite($s,"QUIT\r\n");fclose($s);
}
// Separate PHP processes have independent IMAP and MariaDB connections.
if (($argv[1] ?? '') === 'race') {
    $inbox = $argv[2] ?? '';
    if (!preg_match('/^inboxmail[a-f0-9]{12}@example\.test$/D', $inbox)) { exit(2); }
    $workerBox = imap_open('{mail:3143/imap/notls}INBOX', $inbox, 'synthetic');
    if (!$workerBox) { exit(3); }
    echo "ready\n";
    if (trim((string) fgets(STDIN)) !== 'go') { exit(4); }
    $outcome = portal_ingest_email_message($pdo, ['create_unknown_clients'=>false], $workerBox, 4);
    imap_close($workerBox);
    echo $outcome['status'];
    exit;
}
$tag='mail' .bin2hex(random_bytes(6));$sender=$tag.'@example.test';$recipient='inbox'.$tag.'@example.test';$otherId=0;$otherSender='other'.$sender;$uid=0;$box=null;$names=[];
try{
$pdo->prepare('INSERT INTO users(account_type,company_name,full_name,email,password_hash,created_at,updated_at) VALUES(?,?,?,?,?,NOW(),NOW())')->execute(['client','SYNTHETIC',$tag,$sender,password_hash(bin2hex(random_bytes(12)),PASSWORD_DEFAULT)]);$uid=(int)$pdo->lastInsertId();
send_local($sender,$recipient,'Synthetic new',$tag.'-1');$box=imap_open('{mail:3143/imap/notls}INBOX',$recipient,'synthetic');ck($box!==false,'local IMAP');imap_reopen($box,'{mail:3143/imap/notls}INBOX');
$cfg=['create_unknown_clients'=>false,'default_category'=>'dba','default_priority'=>'normal'];$result=portal_ingest_email_message($pdo,$cfg,$box,1);ck($result['status']==='new_ticket','email creates ticket');$ticket=portal_fetch_one($pdo,'SELECT * FROM tickets WHERE user_id=:id',['id'=>$uid]);ck($ticket!==null,'ticket owner');
if (classification_enabled()) ck(count(portal_fetch_all($pdo,'SELECT id FROM classification_mock WHERE ticket_id=? AND tenant=?',[$ticket['id'],$uid]))===1,'one email MOCK');
$n=(int)$pdo->query('SELECT COUNT(*) FROM ticket_attachments WHERE ticket_id='.(int)$ticket['id'])->fetchColumn();ck($n===1,'email PNG attachment');
$result=portal_ingest_email_message($pdo,$cfg,$box,1);ck($result['status']==='skipped','same message id idempotent');
send_local($sender,$recipient,'Re: '.$ticket['public_id'],$tag.'-2');imap_reopen($box,'{mail:3143/imap/notls}INBOX');$result=portal_ingest_email_message($pdo,$cfg,$box,2);ck($result['status']==='comment','reply bound to ticket');ck((int)$pdo->query('SELECT COUNT(*) FROM tickets WHERE user_id='.$uid)->fetchColumn()===1,'reply no duplicate ticket');ck((int)$pdo->query('SELECT COUNT(*) FROM ticket_attachments WHERE ticket_id='.(int)$ticket['id'])->fetchColumn()===2,'reply PNG attachment');
$pdo->prepare('INSERT INTO users(account_type,company_name,full_name,email,password_hash,created_at,updated_at) VALUES(?,?,?,?,?,NOW(),NOW())')
    ->execute(['client','SYNTHETIC','Other',$otherSender,password_hash(bin2hex(random_bytes(12)),PASSWORD_DEFAULT)]);
$otherId = (int) $pdo->lastInsertId();
send_local($otherSender,$recipient,'Re: '.$ticket['public_id'],$tag.'-3');
imap_reopen($box,'{mail:3143/imap/notls}INBOX');
ck(portal_ingest_email_message($pdo,$cfg,$box,3)['status']==='ignored','foreign reply ignored');
ck((int)$pdo->query('SELECT COUNT(*) FROM tickets WHERE user_id='.$otherId)->fetchColumn()===0,'no fallback ticket');
send_local($sender,$recipient,'Re: '.$ticket['public_id'],$tag.'-4','inline');
$workers = [];
try {
    for ($i=0; $i<2; $i++) {
        $process = proc_open([PHP_BINARY,__FILE__,'race',$recipient],[0=>['pipe','r'],1=>['pipe','w']],$pipes);
        ck(is_resource($process),'worker started');
        $workers[] = [$process,$pipes];
        stream_set_timeout($pipes[1],20);
        ck(trim((string)fgets($pipes[1]))==='ready','worker connected');
    }
    foreach ($workers as [, $pipes]) { fwrite($pipes[0],"go\n"); }
    $results = [];
    foreach ($workers as [, $pipes]) { $results[] = stream_get_contents($pipes[1]); }
} finally {
    foreach ($workers as [$process,$pipes]) {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($process);
    }
}
sort($results);
ck($results===['comment','skipped'],'one concurrent reply');
$tid=(int)$ticket['id'];
ck((int)$pdo->query("SELECT COUNT(*) FROM service_snapshot WHERE ticket_id=$tid AND source='email'")->fetchColumn()===1,'email SLA snapshot');
$bodies=$pdo->query("SELECT body FROM ticket_comments WHERE ticket_id=$tid ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
ck(count($bodies)===3 && trim($bodies[2])==='Safe reply','plain text HTML conversion and no foreign or duplicate comment');
ck((int)$pdo->query("SELECT COUNT(*) FROM ticket_attachments WHERE ticket_id=$tid")->fetchColumn()===3,'one inline PNG');
send_local($sender,$recipient,'Re: '.$ticket['public_id'],$tag.'-5','bad');
imap_reopen($box,'{mail:3143/imap/notls}INBOX');
$failed=false;
try { portal_ingest_email_message($pdo,$cfg,$box,5); } catch (InvalidArgumentException) { $failed=true; }
ck($failed && !$pdo->inTransaction(),'bad MIME failure rolls back');
ck((int)$pdo->query("SELECT COUNT(*) FROM ticket_comments WHERE ticket_id=$tid")->fetchColumn()===3,'invalid reply leaves no comment');
ck((int)$pdo->query("SELECT COUNT(*) FROM ticket_email_messages WHERE ticket_id=$tid")->fetchColumn()===3,'exactly one record per accepted message');
send_local($sender,$recipient,'Changed subject',$tag.'-6','parent');
imap_reopen($box,'{mail:3143/imap/notls}INBOX');
ck(portal_ingest_email_message($pdo,$cfg,$box,6)['status']==='comment','In-Reply-To binds changed subject');
ck((int)$pdo->query("SELECT COUNT(*) FROM ticket_comments WHERE ticket_id=$tid")->fetchColumn()===4,'parent ticket received reply');
echo "PASS $checks real local SMTP/IMAP checks: image, new ticket, reply association and message-id idempotence. No external email.\n";
}finally{
if ($otherId) {
    $pdo->prepare('DELETE FROM ticket_email_messages WHERE sender_email=?')->execute([$otherSender]);
    $pdo->exec('DELETE FROM users WHERE id='.$otherId);
}
if (classification_enabled()) foreach ([$uid??0,$otherId??0] as $tenant) {
    portal_execute($pdo,'DELETE FROM classification_mock WHERE tenant=?',[$tenant]);
    portal_execute($pdo,'DELETE FROM classification_budget WHERE tenant=?',[$tenant]);
}
if($box){imap_delete($box,'1:*');imap_expunge($box);imap_close($box);}if($uid){$names=$pdo->query('SELECT a.file_name FROM ticket_attachments a INNER JOIN tickets t ON t.id=a.ticket_id WHERE t.user_id='.$uid)->fetchAll(PDO::FETCH_COLUMN);$pdo->prepare('DELETE FROM ticket_email_messages WHERE sender_email=?')->execute([$sender]);$pdo->exec('DELETE FROM users WHERE id='.$uid);foreach($names as $name){@unlink(portal_upload_directory().'/'.$name);}}}
