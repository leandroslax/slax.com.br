<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../inc/helpers.php';require __DIR__.'/../inc/db.php';
$config=require __DIR__.'/../inc/config.php';$GLOBALS['portal_app_config']=$config;
if($config['db']['name']!=='slax_stage1'){throw new RuntimeException('Synthetic database only');}$pdo=portal_db($config['db']);
$checks=0;$uids=[];$kids=[];$files=[];
function verify(bool $ok,string $label):void{global $checks;if(!$ok){throw new RuntimeException($label);} $checks++;}
function request(string $url,array &$cookies,?array $post=null):array{
$headers=['Cookie: '.implode('; ',array_map(static fn($k,$v)=>$k.'='.$v,array_keys($cookies),$cookies))];
$opts=['http'=>['method'=>$post===null?'GET':'POST','ignore_errors'=>true,'follow_location'=>0,'timeout'=>10,'header'=>implode("\r\n",$headers)]];
if($post!==null){$opts['http']['header'].="\r\nContent-Type: application/x-www-form-urlencoded";$opts['http']['content']=http_build_query($post);}
$body=file_get_contents('http://127.0.0.1/portal/'.$url,false,stream_context_create($opts));$response=$http_response_header??[];
foreach($response as $h){if(preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i',$h,$m)){$cookies[$m[1]]=$m[2];}}
preg_match('/HTTP\/\S+ (\d+)/',$response[0]??'',$m);return [(int)($m[1]??0),(string)$body,$response];}
function csrf(string $html):string{preg_match('/name="_csrf" value="([^"]+)"/',$html,$m);return $m[1]??'';}
$tag='http'.bin2hex(random_bytes(5));$password=bin2hex(random_bytes(16));$users=[];$tickets=[];
try{
foreach(['clientA','clientB','ceo','manager','coordinator','analyst','support','commercial'] as $name){$type=str_starts_with($name,'client')?'client':'admin';$pdo->prepare('INSERT INTO users(account_type,role,team_categories,company_name,full_name,email,password_hash,is_active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,1,NOW(),NOW())')->execute([$type,$type==='admin'?$name:'analyst','["dba"]',$tag.'-'.$name,$tag.'-'.$name,$tag.'-'.$name.'@example.test',password_hash($password,PASSWORD_DEFAULT)]);$uids[]=$users[$name]=(int)$pdo->lastInsertId();}
foreach(['A'=>'dba','B'=>'cloud'] as $name=>$cat){$pdo->prepare('INSERT INTO tickets(public_id,user_id,subject,category,description,created_at,updated_at) VALUES(?,?,?,?,?,NOW(),NOW())')->execute([$tag.$name,$users['client'.$name],$tag.'-SUBJECT-'.$name,$cat,'SYNTHETIC']);$tickets[$name]=(int)$pdo->lastInsertId();}
$secret='SYNTHETIC-'.bin2hex(random_bytes(12));$pdo->prepare('INSERT INTO knowledge_clients(company_name) VALUES(?)')->execute([$tag]);$kid=(int)$pdo->lastInsertId();$kids[]=$kid;$pdo->prepare('INSERT INTO knowledge_accesses(client_id,access_type,label,secret) VALUES(?,?,?,?)')->execute([$kid,'other',$tag,portal_encrypt_secret($secret)]);$access=(int)$pdo->lastInsertId();
foreach([0,1] as $internal){$pdo->prepare('INSERT INTO ticket_comments(ticket_id,user_id,author_name,author_role,body,is_internal,created_at) VALUES(?,?,?,?,?,?,NOW())')->execute([$tickets['A'],$users['ceo'],'SYNTHETIC','admin',$tag.'-NOTE-'.$internal,$internal]);$cid=(int)$pdo->lastInsertId();$name=$tag.'-'.$internal.'.png';$files[]=$name;file_put_contents(portal_upload_directory().'/'.$name,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII='));$pdo->prepare('INSERT INTO ticket_attachments(ticket_id,comment_id,original_name,file_name,file_path,mime_type,file_size,created_at) VALUES(?,?,?,?,?,?,?,NOW())')->execute([$tickets['A'],$cid,$name,$name,'uploads/tickets/'.$name,'image/png',filesize(portal_upload_directory().'/'.$name)]);}
$anon=[];verify(request('download.php?file='.urlencode($files[0]),$anon)[0]===302,'anonymous attachment denied');
foreach($users as $role=>$id){$cookies=[];[$status,$body]=request('login.php',$cookies);verify($status===200,'login GET '.$role);$token=csrf($body);verify($token!=='','login CSRF '.$role);verify(request('login.php',$cookies,['email'=>$tag.'-'.$role.'@example.test','password'=>$password,'_csrf'=>$token])[0]===302,'login POST '.$role);
$client=str_starts_with($role,'client');$base=$client?'ticket.php?id=':'admin/ticket.php?id=';$expectedA=$role!=='clientB';$expectedB=in_array($role,['clientB','ceo','support','commercial'],true);
require __DIR__.'/stage3-http.php';
foreach(['A'=>$expectedA,'B'=>$expectedB] as $letter=>$allowed){[$status,$body]=request($base.$tag.$letter,$cookies);verify($status===($allowed?200:404),'detail '.$role.' '.$letter.' status '.$status);if($role==='clientA'){verify(!str_contains($body,$tag.'-NOTE-1'),'internal note hidden');}if($allowed){$negative=request($base.$tag.$letter,$cookies,['action'=>'reply','message'=>'SYNTHETIC']);verify($negative[0]===403,'ticket CSRF '.$role.$letter.' got '.$negative[0].' body '.substr(strip_tags($negative[1]),0,100));$token=csrf($body);verify(request($base.$tag.$letter,$cookies,['action'=>'unknown','_csrf'=>$token])[0]===403,'unknown action '.$role.$letter);}}
foreach($files as $i=>$filename){[$status]=request('download.php?file='.$filename,$cookies);$allowed=$expectedA&&(!$client||$i===0);verify($status===($allowed?200:404),'download '.$role.' internal='.$i.' status='.$status);}
verify(request('download.php?file=..%2Finc%2Fconfig.php',$cookies)[0]===404,'download traversal '.$role);
foreach($client?['tickets.php','search.php?q='.$tag,'meu-relatorio.php','time-report.php']:['admin/tickets.php','search.php?q='.$tag,'admin/index.php','admin/reports.php','admin/chat.php','admin/agenda.php'] as $url){[$status,$body]=request($url,$cookies);verify($status===200,'read '.$role.' '.$url.' status='.$status);if($role==='clientA'||in_array($role,['manager','coordinator','analyst'],true)){verify(!str_contains($body,$tag.'-SUBJECT-B'),'B scope '.$role.' '.$url);}}
if(!$client){[$status,$body]=request('admin/clients.php',$cookies);verify($status===(in_array($role,['ceo','commercial'],true)?200:403),'accounts '.$role);[$status,$body]=request('admin/conhecimento.php?client='.$kid.'&tab=acessos',$cookies);verify($status===(in_array($role,['ceo','support','commercial'],true)?200:403),'knowledge '.$role);verify(!str_contains($body,$secret),'no embedded secret '.$role);$token=csrf($body);if($role==='ceo'){verify($token!=='','reveal token');verify(request('admin/reveal-secret.php',$cookies,['access_id'=>$access,'field'=>'secret'])[0]===403,'reveal CSRF');[$st,$value,$headers]=request('admin/reveal-secret.php',$cookies,['access_id'=>$access,'field'=>'secret','_csrf'=>$token]);verify($st===200&&str_contains($value,$secret),'explicit reveal');verify(str_contains(implode(' ',$headers),'no-store'),'reveal no-store');}else{verify(request('admin/reveal-secret.php',$cookies,['access_id'=>$access,'field'=>'secret','_csrf'=>$token])[0]===403,'reveal denied '.$role);}}
foreach(['index.php','agenda.php','projects.php','project.php?code=missing','reports.php','time-report.php','chat.php','tickets.php','new-ticket.php','slas.php','clients.php','conhecimento.php','reveal-secret.php'] as $adminRoute){
 [$rs,$rb]=request('admin/'.$adminRoute,$cookies);
 $expected=$client?[302]:($adminRoute==='clients.php'&&!in_array($role,['ceo','commercial'],true)?[403]:($adminRoute==='conhecimento.php'&&!in_array($role,['ceo','support','commercial'],true)?[403]:($adminRoute==='project.php?code=missing'?[404]:($adminRoute==='reveal-secret.php'?($role==='ceo'?[405]:[403]):[200]))));
 verify(in_array($rs,$expected,true),'admin route matrix '.$role.' '.$adminRoute.' got '.$rs);
}
if(!$client){foreach(['index.php','agenda.php','projects.php','project.php','reports.php','time-report.php','chat.php'] as $readOnly){verify(request('admin/'.$readOnly,$cookies,['action'=>'invalid'])[0]===403,'readonly POST '.$role.$readOnly);}}
verify(request('chat-api.php',$cookies,['action'=>'send','message'=>'SYNTHETIC'])[0]===403,'chat CSRF '.$role);
if($role==='clientA'){$pdo->exec('UPDATE users SET is_active=0 WHERE id='.$id);verify(request('tickets.php',$cookies)[0]===302,'revoked HTTP session');}
}
foreach(['role','team_categories','password_hash'] as $changed){$c=[];[, $b]=request('login.php',$c);verify(request('login.php',$c,['email'=>$tag.'-manager@example.test','password'=>$password,'_csrf'=>csrf($b)])[0]===302,'session setup '.$changed);$value=match($changed){'role'=>'analyst','team_categories'=>'["cloud"]',default=>password_hash('SYNTHETIC-CHANGED',PASSWORD_DEFAULT)};$pdo->prepare('UPDATE users SET '.$changed.'=? WHERE id=?')->execute([$value,$users['manager']]);verify(request('admin/tickets.php',$c)[0]===302,'revocation '.$changed);$pdo->prepare('UPDATE users SET role=?,team_categories=?,password_hash=? WHERE id=?')->execute(['manager','["dba"]',password_hash($password,PASSWORD_DEFAULT),$users['manager']]);}
$c=[];[, $b]=request('login.php',$c);request('login.php',$c,['email'=>$tag.'-commercial@example.test','password'=>$password,'_csrf'=>csrf($b)]);[, $b]=request('admin/clients.php',$c);$validToken=csrf($b);
verify(request('admin/clients.php',$c,['account_type'=>'admin','role'=>'ceo','user_id'=>$users['clientB'],'_csrf'=>$validToken])[0]===403,'commercial promotion denied');
verify(request('admin/clients.php',$c,['account_type'=>'client','role'=>'analyst','user_id'=>$users['ceo'],'_csrf'=>$validToken])[0]===403,'commercial internal target denied');
verify(request('admin/slas.php',$c,['name'=>'SYNTHETIC','priority'=>'normal','response_hours'=>1,'resolution_hours'=>2,'_csrf'=>$validToken])[0]===403,'commercial SLA write denied');
// Positive workflows, solely synthetic fixtures and local mail disabled.
$pdo->exec('UPDATE users SET is_active=1 WHERE id='.$users['clientA']);
$login=static function(string $role)use($tag,$password):array{$c=[];[, $body]=request('login.php',$c);verify(request('login.php',$c,['email'=>$tag.'-'.$role.'@example.test','password'=>$password,'_csrf'=>csrf($body)])[0]===302,'workflow login '.$role);return $c;};
$ceo=$login('ceo');$client=$login('clientA');$url='admin/ticket.php?id='.$tag.'A';[, $body]=request($url,$ceo);$token=csrf($body);
verify(request($url,$ceo,['action'=>'assign','_csrf'=>$token])[0]===302,'assign');verify((int)$pdo->query('SELECT assigned_to FROM tickets WHERE id='.$tickets['A'])->fetchColumn()===$users['ceo'],'assignment persisted');
verify(request($url,$ceo,['action'=>'start_timer','_csrf'=>$token])[0]===302,'timer starts');$entry=(int)$pdo->query('SELECT id FROM ticket_time_entries WHERE ticket_id='.$tickets['A'].' AND ended_at IS NULL')->fetchColumn();verify($entry>0,'timer entry exists');
verify(request($url,$ceo,['action'=>'stop_timer','entry_id'=>$entry,'timer_note'=>'SYNTHETIC','_csrf'=>$token])[0]===302,'timer stops');verify((int)$pdo->query('SELECT duration_minutes FROM ticket_time_entries WHERE id='.$entry)->fetchColumn()>0,'timer duration recorded');
verify(request($url,$ceo,['action'=>'stop_timer','entry_id'=>$entry,'_csrf'=>$token])[0]===403,'timer stop idempotent denial');
verify(request($url,$ceo,['action'=>'reply','request_key'=>bin2hex(random_bytes(16)),'message'=>'SYNTHETIC PUBLIC REPLY','_csrf'=>$token])[0]===302,'admin public reply');
[, $body]=request('ticket.php?id='.$tag.'A',$client);$ct=csrf($body);verify(request('chat-api.php',$client,['action'=>'send','ticket_id'=>$tickets['A'],'request_key'=>bin2hex(random_bytes(16)),'message'=>'SYNTHETIC CHAT','_csrf'=>$ct])[0]===200,'client ticket chat send');
verify(request('chat-api.php?action=messages&ticket_id='.$tickets['A'],$client)[0]===200,'client own chat read');verify(in_array(request('chat-api.php?action=messages&ticket_id='.$tickets['B'],$client)[0],[403,404],true),'client other chat denied');
verify(request($url,$ceo,['action'=>'update_meta','status'=>'resolved','priority'=>'normal','category'=>'dba','closure_note'=>'SYNTHETIC COMPLETE','_csrf'=>$token])[0]===302,'closure request');verify($pdo->query('SELECT closure_decision FROM tickets WHERE id='.$tickets['A'])->fetchColumn()==='pending','closure pending');
verify(request('ticket.php?id='.$tag.'A',$client,['action'=>'approve_closure','_csrf'=>$ct])[0]===302,'client approves');verify($pdo->query('SELECT status FROM tickets WHERE id='.$tickets['A'])->fetchColumn()==='closed','ticket closed');
verify(request('ticket.php?id='.$tag.'A',$client,['action'=>'reopen_ticket','reopen_reason'=>'SYNTHETIC REOPEN','_csrf'=>$ct])[0]===302,'client reopens');verify($pdo->query('SELECT status FROM tickets WHERE id='.$tickets['A'])->fetchColumn()==='in_progress','ticket reopened');
$audit=portal_fetch_one($pdo,'SELECT * FROM security_audit WHERE resource_id=:id',['id'=>$access]);verify($audit!==null&&!str_contains(json_encode($audit),$secret),'sanitized audit');
require __DIR__.'/stage3-policy-http.php';
if (classification_enabled()) require __DIR__.'/stage5-http.php';
require __DIR__.'/stage2-http.php';
echo "PASS $checks HTTP checks: A/B, six roles, detail/list/search/reports, CSRF, internal notes, private images, traversal, explicit reveal/audit and session revocation.\n";
}finally{
if(isset($access)){$pdo->prepare('DELETE FROM security_audit WHERE resource_id=?')->execute([$access]);}
foreach($kids as $id){$pdo->prepare('DELETE FROM knowledge_clients WHERE id=?')->execute([$id]);}
if (isset($stageOwner)) {
    $files = array_merge($files, $pdo->query("SELECT a.file_name FROM ticket_attachments a JOIN tickets t ON t.id=a.ticket_id WHERE t.user_id=$stageOwner
        UNION ALL SELECT a.file_name FROM chat_message_attachments a JOIN chat_messages m ON m.id=a.message_id JOIN chat_threads c ON c.id=m.thread_id WHERE c.client_user_id=$stageOwner")->fetchAll(PDO::FETCH_COLUMN));
}
if (classification_enabled()) foreach ($uids as $tenant) {
    portal_execute($pdo,'DELETE FROM classification_mock WHERE tenant=?',[$tenant]);
    portal_execute($pdo,'DELETE FROM classification_budget WHERE tenant=?',[$tenant]);
}
foreach($uids as $id){$pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);}
foreach(array_unique($files) as $name){@unlink(portal_upload_directory().'/'.$name);}
}
