<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !isset($login,$users,$pdo)) exit(1);
require_once __DIR__.'/../inc/closure.php';
(static function() use ($login,$users,$pdo,$tag) {
    $ceo=$login('ceo');
    $analyst=$login('analyst');
    $support=$login('support');
    $client=$login('clientA');
    $owner=$users['clientA'];
    $subject=$tag.' cloud indisponível';
    $form=request('admin/new-ticket.php',$ceo)[1];
    verify(request('admin/new-ticket.php',$ceo,['_csrf'=>csrf($form),'request_key'=>bin2hex(random_bytes(16)),
        'client_id'=>$owner,'subject'=>$subject,'category'=>'dba','priority'=>'normal','description'=>'SYNTHETIC',
        'assigned_to'=>''])[0]===302,'internal opening');
    $ticket=portal_fetch_one($pdo,'SELECT * FROM tickets WHERE subject=?',[$subject]);
    verify((bool)$ticket,'internal persisted');
    $id=(int)$ticket['id'];
    $url='admin/ticket.php?id='.$ticket['public_id'];
    $snapshot=static fn()=>portal_fetch_one($pdo,'SELECT s.*,t.status,t.assigned_to,t.sla_due_at,t.sla_policy_id
        FROM service_snapshot s JOIN tickets t ON t.id=s.ticket_id WHERE t.id=?',[$id]);
    $before=$snapshot();
    $current=static fn()=>portal_fetch_one($pdo,'SELECT * FROM tickets WHERE id=?',[$id]);
    $latest=static fn()=>portal_fetch_one($pdo,'SELECT * FROM classification_mock WHERE ticket_id=? ORDER BY id DESC LIMIT 1',[$id]);
    $run=static function() use ($pdo,$latest,$owner) {
        portal_execute($pdo,'UPDATE classification_budget SET next_request=NULL WHERE tenant=?',[$owner]);
        $claim=classification_claim($pdo,(int)$latest()['id']);
        verify((bool)$claim,'MOCK claim');
        classification_finish($pdo,$claim,new MockClassification());
        verify($latest()['state']==='ready','MOCK ready');
    };
    verify($latest()['state']==='pending' && str_contains(request($url,$ceo)[1],'MOCK pendente'),'internal queued');
    $run();
    verify($current()['priority']==='normal' && $current()['category']==='dba','suggest only');
    verify(!str_contains(request('ticket.php?id='.$ticket['public_id'],$client)[1],'MOCK'),'client blind');
    $post=['target'=>$ticket['public_id'],'action'=>'mock_accept','revision'=>'0','job'=>$latest()['id']];
    verify(request($url,$ceo,$post)[0]===403,'MOCK CSRF');
    verify(request($url,$support,['_csrf'=>csrf(request($url,$support)[1])]+$post)[0]===403,'support denied');
    $html=request($url,$analyst)[1];
    verify(str_contains($html,'Sugestão MOCK'),'analyst panel');
    $a=['_csrf'=>csrf($html)]+$post;
    verify(request($url,$analyst,['target'=>$tag.'B']+$a)[0]===403,'cross-ticket form');
    verify(request($url,$analyst,['job'=>'0']+$a)[0]===403,'foreign job');
    verify(request($url,$analyst,$a)[0]===403,'analyst transfer denied');
    verify(request($url,$analyst,['action'=>'mock_edit','category'=>'cloud','priority'=>'low']+$a)[0]===403,'edit transfer denied');
    verify(request($url,$analyst,['action'=>'mock_edit','category'=>'dba','priority'=>'low','status'=>'closed']+$a)[0]===302,'edit');
    verify($current()['priority']==='low' && $latest()['old_priority']==='normal' && $latest()['state']==='edited','edit audit');
    $post=['_csrf'=>csrf(request($url,$ceo)[1])]+$post;
    verify(request($url,$ceo,$post)[0]===403,'stale replay');
    foreach (['mock_reject','mock_accept'] as $action) {
        $manual=['action'=>'mock_request','revision'=>$current()['classification_revision']]+$post;
        verify(request($url,$ceo,$manual)[0]===302 && $latest()['state']==='pending','manual');
        $run();
        $decision=['action'=>$action,'job'=>$latest()['id']]+$manual;
        verify(request($url,$ceo,$decision)[0]===302 && request($url,$ceo,$decision)[0]===403,'single review');
        if ($action==='mock_reject') {
            verify($current()['priority']==='low' && $latest()['state']==='rejected','reject unchanged');
            portal_execute($pdo,'UPDATE tickets SET updated_at=NOW() WHERE id=?',[$id]);
        }
    }
    verify($current()['category']==='cloud' && $current()['priority']==='high' && $latest()['state']==='accepted','accept');
    $reviewHtml=request($url,$ceo)[1];
    verify(str_contains($reviewHtml,'Revisões anteriores (3)') && str_contains($reviewHtml,'Sugestão aceita') && str_contains($reviewHtml,'Sugestão editada') && str_contains($reviewHtml,'Sugestão rejeitada'),'human review history survives ticket revision');
    verify($before && $snapshot()===$before,'immutable SLA, assignee and lifecycle');
    $manual=['action'=>'mock_request','revision'=>$current()['classification_revision']]+$post;
    verify(request($url,$ceo,$manual)[0]===302,'reanalysis');
    $run();
    $decision=['action'=>'mock_accept','job'=>$latest()['id']]+$manual;
    portal_execute($pdo,'UPDATE tickets SET user_id=? WHERE id=?',[$users['clientB'],$id]);
    verify(request($url,$ceo,$decision)[0]===403,'tenant swap denied');
    portal_execute($pdo,'UPDATE tickets SET user_id=? WHERE id=?',[$owner,$id]);
    verify(request($url,$ceo,$decision)[0]===403,'restored tenant stale');
    portal_execute($pdo,"UPDATE tickets SET status='closed' WHERE id=?",[$id]);
    verify(request($url,$ceo,['revision'=>$current()['classification_revision']]+$manual)[0]===403,'closed denied');
})();
