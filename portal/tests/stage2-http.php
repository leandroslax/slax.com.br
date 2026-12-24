<?php
declare(strict_types=1);
// Loaded inside http.php's synthetic fixture and finally block.
if (PHP_SAPI !== 'cli' || !isset($login, $users, $pdo)) { exit(1); }

// Write all requests before reading any response. Independent sessions avoid PHP session serialization.
function multipart_batch(string $url, array $sessions, array $fields, array $uploads = []): array
{
    $boundary = bin2hex(random_bytes(16));
    $streams = [];
    foreach ($sessions as [$cookies, $csrf]) {
        $body = '';
        foreach (['_csrf' => $csrf] + $fields as $name => $value) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        foreach ($uploads as [$name, $mime, $bytes]) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"images[]\"; filename=\"$name\"\r\n"
                . "Content-Type: $mime\r\n\r\n$bytes\r\n";
        }
        $body .= "--$boundary--\r\n";
        $cookie = implode('; ', array_map(static fn($k,$v) => "$k=$v", array_keys($cookies), $cookies));
        $socket = fsockopen('127.0.0.1', 80, $errno, $error, 5);
        verify((bool) $socket, 'local HTTP socket');
        stream_set_timeout($socket, 15);
        $wire = "POST /portal/$url HTTP/1.0\r\nHost: 127.0.0.1\r\nCookie: $cookie\r\nConnection: close\r\n"
            . "Content-Type: multipart/form-data; boundary=$boundary\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body";
        verify(fwrite($socket, $wire) === strlen($wire), 'complete multipart request');
        $streams[] = $socket;
    }
    $codes = [];
    foreach ($streams as $socket) {
        $line = fgets($socket);
        stream_get_contents($socket);
        fclose($socket);
        $codes[] = (int) (explode(' ', (string) $line)[1] ?? 0);
    }
    return $codes;
}

$stageOwner = (int) $users['clientA'];
$other = $login('clientB');
$second = $login('clientA');
$form = request('new-ticket.php', $client)[1];
preg_match('/name="request_key" value="([a-f0-9]{32})"/', $form, $keyMatch);
verify(isset($keyMatch[1]), 'creation key rendered');
$sessions = [[$client, csrf($form)], [$second, csrf(request('new-ticket.php', $second)[1])]];
$bt = csrf(request('new-ticket.php', $other)[1]);
$xss = '<img src=x onerror="void(0)">';
$create = ['subject' => $tag.'-stage2', 'category' => 'dba', 'priority' => 'normal',
    'description' => $xss, 'request_key' => $keyMatch[1]];
$png = ['test.png', 'image/png', file_get_contents(portal_upload_directory().'/'.$files[0])];
$doc = ['report.txt', 'text/plain', "Synthetic evidence\n"];
$count = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$owned = "SELECT COUNT(*) FROM tickets WHERE user_id=$stageOwner";
$before = $count($owned);
verify(request('new-ticket.php', $client, $create)[0] === 403, 'creation CSRF');
foreach ([['bad.png','image/png','plain data'], ['bad.txt','text/plain','<svg></svg>'],
          ['bad.html','text/html','<b>test</b>'], ['bad.php','image/png',$png[2]],
          ['bad.png','image/png',$png[2].'<script>void(0)</script>']] as $bad) {
    verify(multipart_batch('new-ticket.php', [$sessions[0]], $create, [$png, $bad]) === [200], 'bad upload validation');
    verify($count($owned) === $before, 'bad upload no ticket');
}
verify(multipart_batch('new-ticket.php', $sessions, $create, [$png,$doc]) === [302,302], 'parallel create');
verify(multipart_batch('new-ticket.php', [$sessions[0]], $create, [$png,$doc]) === [302], 'creation retry');
verify($count($owned) === $before + 1, 'one created ticket');
verify(request('new-ticket.php', $client, ['_csrf'=>$ct,'description'=>'changed'] + $create)[0] === 409, 'changed replay');
$row = portal_fetch_one($pdo, 'SELECT * FROM tickets WHERE user_id=:owner AND subject=:subject',
    ['owner'=>$stageOwner, 'subject'=>$create['subject']]);
verify($row && $row['status']==='open' && $row['description']===$xss, 'ticket contents');
$id = (int) $row['id'];
verify($count("SELECT COUNT(*) FROM service_snapshot WHERE ticket_id=$id AND source='portal'")===1,'one snapshot');
if (classification_enabled()) verify($count("SELECT COUNT(*) FROM classification_mock WHERE ticket_id=$id")===1,'one portal MOCK');
$detail = 'ticket.php?id='.$row['public_id'];
$team = 'admin/'.$detail;
$html = request($detail, $client)[1];
verify(!str_contains($html,$xss) && str_contains($html,'&lt;img'), 'escaped client detail');
verify(request($detail,$other)[0]===404, 'B GET denied');
verify(request($detail,$other,['_csrf'=>$bt,'action'=>'reply','message'=>'denied','request_key'=>bin2hex(random_bytes(16))])[0]===404, 'B POST denied');
$comments = "SELECT COUNT(*) FROM ticket_comments WHERE ticket_id=$id";
verify($count($comments)===1, 'one initial comment');
$names = $pdo->query("SELECT file_name FROM ticket_attachments WHERE ticket_id=$id ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
verify(count($names)===2, 'exactly two attached files');
foreach ($names as $index=>$name) {
    $download = 'download.php?file='.$name;
    [$code,$bytes,$headers] = request($download,$client);
    verify($code===200 && $bytes===[$png,$doc][$index][2], 'download content');
    $headers = strtolower(implode(' ', $headers));
    verify(str_contains($headers,'nosniff') && str_contains($headers,'no-store') &&
        str_contains($headers,$index ? 'disposition: attachment' : 'disposition: inline'), 'download headers');
    verify(request($download,$other)[0]===404, 'B download denied');
}
$public = ['_csrf'=>$token,'action'=>'reply','message'=>$tag.'-public','request_key'=>bin2hex(random_bytes(16))];
verify(request($team,$ceo,$public)[0]===302 && request($team,$ceo,$public)[0]===302, 'team response retry');
$private = ['action'=>'reply','message'=>$tag.'-private','is_internal'=>1,'request_key'=>bin2hex(random_bytes(16))];
verify(multipart_batch($team,[[$ceo,$token]],$private,[$doc])===[302], 'internal attachment');
$privateName = $pdo->query("SELECT file_name FROM ticket_attachments WHERE ticket_id=$id ORDER BY id DESC LIMIT 1")->fetchColumn();
$html = request($detail,$client)[1];
verify(str_contains($html,$public['message']) && !str_contains($html,$private['message']) && !str_contains($html,$privateName), 'only public reply');
verify(request('download.php?file='.$privateName,$client)[0]===404, 'A private download denied');
verify($count("SELECT COUNT(*) FROM service_event WHERE ticket_id=$id AND kind='response'")===1,'exclude notes and retries');
$wait=['_csrf'=>$token,'action'=>'update_meta','status'=>'waiting_client'];
verify(request($team,$ceo,$wait)[0]===403,'pause needs evidence');
verify(request($team,$ceo,$wait+['pause_reason'=>'Test window','escalation'=>'Test lead'])[0]===302,'pause and escalation');
verify($count("SELECT COUNT(*) FROM service_event WHERE ticket_id=$id AND kind='escalation'")===1,'audit');
verify(!str_contains(request($detail,$client)[1],'Test lead'),'private escalation');
$thread = $count("SELECT id FROM chat_threads WHERE ticket_id=$id");
$api = 'chat-api.php';
$read = "$api?action=messages&ticket_id=$id";
$send = ['action'=>'send','ticket_id'=>$id,'message'=>$xss,'request_key'=>bin2hex(random_bytes(16))];
verify(request($read,$other)[0]===403 && request($api,$other,['_csrf'=>$bt]+$send)[0]===403, 'B chat read and send denied');
verify(multipart_batch($api,$sessions,$send,[$doc])===[200,200], 'parallel chat');
$answer = ['_csrf'=>$token,'action'=>'send','thread_id'=>$thread,'message'=>'Team answer','request_key'=>bin2hex(random_bytes(16))];
verify(request($api,$ceo,$answer)[0]===200 && request($api,$ceo,$answer)[0]===200,'team chat retry');
$messages = json_decode(request($read,$client)[1],true)['messages'];
verify(count($messages)===2 && $messages[0]['body']===$xss && $messages[1]['body']==='Team answer'
    && $messages[0]['id']<$messages[1]['id'] && $messages[1]['created_at']!=='', 'ordered chat without notes');
$chatFile = $messages[0]['attachments'][0]['file_name'];
verify(request('download.php?file='.$chatFile,$other)[0]===404 && request('download.php?file='.$chatFile,$client)[1]===$doc[2], 'chat file isolation');
verify(count(json_decode(request($read.'&after_id='.$messages[0]['id'],$client)[1],true)['messages'])===1, 'incremental chat');
foreach (array_reverse($messages) as $msg) {
    verify(request($api,$client,['_csrf'=>$ct,'ticket_id'=>$id,'action'=>'read','message_id'=>$msg['id']])[0]===200,'read acknowledgment');
}
verify($count("SELECT read_client_id FROM chat_threads WHERE id=$thread")===$messages[1]['id'], 'monotonic read position');
$reply = ['action'=>'reply','message'=>'A reply','request_key'=>bin2hex(random_bytes(16))];
verify(multipart_batch($detail,$sessions,$reply)===[302,302] && $count($comments)===4,'one A reply');
verify($count("SELECT COUNT(*) FROM tickets WHERE id=$id AND status='in_progress' AND sla_due_at IS NOT NULL")===1,'resume on client chat');
$approve = ['_csrf'=>$ct,'action'=>'approve_closure'];
$resolve = ['_csrf'=>$token,'action'=>'update_meta','status'=>'resolved','closure_note'=>'Synthetic done'];
verify(request($detail,$client,$approve)[0]===403, 'premature approval');
verify(request($team,$ceo,['status'=>'closed']+$resolve)[0]===403, 'direct close denied');
verify(request($team,$ceo,['status'=>'open','assigned_to'=>$users['clientB']]+$resolve)[0]===403, 'client assignee denied');
verify(request($team,$ceo,$resolve)[0]===302 && request($team,$ceo,$resolve)[0]===403, 'one resolution');
verify(request($team,$ceo,['_csrf'=>$token,'action'=>'start_timer'])[0]===403, 'pending timer denied');
verify(request($detail,$client,['_csrf'=>$ct]+$reply)[0]===403,'pending reply cannot reopen');
verify(request('admin/tickets.php',$ceo,['_csrf'=>$token,'action'=>'bulk_update','bulk_status'=>'open','ticket_ids'=>[$id,$tickets['A']]])[0]===403,'mixed bulk denied');
verify($pdo->query('SELECT status FROM tickets WHERE id='.$tickets['A'])->fetchColumn()==='in_progress','bulk unchanged');
$codes = multipart_batch($detail,$sessions,['action'=>'approve_closure']);
sort($codes);
verify($codes===[302,403] && $count("SELECT COUNT(*) FROM tickets WHERE id=$id AND status='closed'")===1,'one approval');
verify(request($detail,$client,['_csrf'=>$ct,'action'=>'reopen_ticket','reopen_reason'=>'Still affected'])[0]===302,'reopen');
verify($count("SELECT COUNT(*) FROM tickets WHERE id=$id AND sla_due_at IS NULL")===1,'no invented second SLA');
verify($count("SELECT COUNT(*) FROM tickets WHERE id=$id AND status='in_progress' AND closed_at IS NULL AND closure_due_at IS NULL")===1,'reopen state');
verify(request($team,$ceo,$resolve)[0]===302,'second resolution');
verify(request($detail,$client,['_csrf'=>$ct,'action'=>'reject_closure','rejection_reason'=>'Needs work'])[0]===302,'reject');
verify($count("SELECT COUNT(*) FROM tickets WHERE id=$id AND status='in_progress' AND closure_decision='rejected'")===1,'rejection state');
verify(request($team,$ceo,$resolve)[0]===302,'resolution before expiry');
$pdo->exec("UPDATE tickets SET closure_due_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=$id");
$prior = $count($comments);
request($detail,$client);
request($detail,$client);
verify($count($comments)===$prior+1 && $count("SELECT COUNT(*) FROM tickets WHERE id=$id AND closure_decision='auto_closed'")===1,'single expiry event');
foreach (['manager','coordinator','analyst'] as $role) {
    $restricted = $login($role);
    $rt = csrf(request('admin/tickets.php',$restricted)[1]);
    verify($rt!=='','restricted CSRF');
    verify(request('admin/ticket.php?id='.$tag.'B',$restricted,['_csrf'=>$rt,'action'=>'assign'])[0]===404,'out of scope write '.$role);
    $foreignThread = $count('SELECT id FROM chat_threads WHERE ticket_id='.$tickets['B']);
    verify($foreignThread>0 && request($api,$restricted,['_csrf'=>$rt,'thread_id'=>$foreignThread]+$answer)[0]===403,'out of scope chat '.$role);
}
$pdo->exec("UPDATE users SET is_active=0 WHERE id=$stageOwner");
verify(request($api,$second,['_csrf'=>$sessions[1][1]]+$send)[0]===302, 'revoked chat session');
