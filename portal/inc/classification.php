<?php
declare(strict_types=1);
require_once __DIR__.'/classifier.php';

function classification_enabled(): bool
{
    return getenv('SLAX_CLASSIFICATION')==='MOCK';
}

function classification_budget(PDO $db,int $tenant): array
{
    portal_execute($db,'INSERT INTO classification_budget(tenant,day_key) VALUES (?,UTC_DATE())
        ON DUPLICATE KEY UPDATE tenant=tenant',[$tenant]);
    return portal_fetch_one($db,'SELECT *,UNIX_TIMESTAMP(next_request)-UNIX_TIMESTAMP() AS wait_seconds
        FROM classification_budget WHERE tenant=? AND day_key=UTC_DATE() FOR UPDATE',[$tenant]);
}

// Caller locks ticket first. One decision per revision, including manual retries.
function classification_enqueue(PDO $db,array $ticket,?int $actor): bool
{
    if (!classification_enabled() || !$db->inTransaction()) return false;
    $tenant=(int)$ticket['user_id'];
    $key=[$ticket['id'],$ticket['classification_revision']];
    if (portal_fetch_one($db,'SELECT id FROM classification_mock WHERE ticket_id=? AND revision=?',$key)) return true;
    $budget=classification_budget($db,$tenant);
    if ($budget['jobs']>=40) return false;
    portal_execute($db,'UPDATE classification_budget SET jobs=jobs+1 WHERE tenant=? AND day_key=?',[$tenant,$budget['day_key']]);
    portal_execute($db,'INSERT INTO classification_mock(ticket_id,revision,tenant,requested_by) VALUES (?,?,?,?)',
        [...$key,$tenant,$actor]);
    return true;
}

function classification_opened(PDO $db,int $id,int $tenant): void
{
    if (!classification_enabled()) return;
    try {
        if ($db->inTransaction()) return;
        $db->beginTransaction();
        $ticket=portal_fetch_one($db,'SELECT id,user_id,classification_revision FROM tickets
            WHERE id=? AND user_id=? AND classification_revision=0 FOR UPDATE',[$id,$tenant]);
        if ($ticket) classification_enqueue($db,$ticket,null);
        $db->commit();
    } catch (Throwable) {
        try { if ($db->inTransaction()) $db->rollBack(); } catch (Throwable) {}
    }
}

function classification_live(array $ticket): bool
{
    return in_array($ticket['status'],['open','in_progress','waiting_client','waiting_vendor'],true)
        && !portal_ticket_is_pending_closure($ticket);
}

function classification_current(PDO $db,array $job): ?array
{
    $ticket=portal_fetch_one($db,'SELECT subject,status,closure_decision,closure_requested_at,closure_due_at
        FROM tickets WHERE id=? AND user_id=? AND classification_revision=? FOR UPDATE',
        [$job['ticket_id'],$job['tenant'],$job['revision']]);
    return $ticket && classification_live($ticket)?$ticket:null;
}

// Commit reservation before dispatch. An uncertain dispatch is never replayed.
function classification_claim(PDO $db,?int $only=null): ?array
{
    if (!classification_enabled()) return null;
    $db->beginTransaction();
    $filter=$only===null?'':' AND id=?';
    $job=portal_fetch_one($db,"SELECT * FROM classification_mock WHERE state IN ('pending','reserved','running')
        AND due<=NOW() $filter ORDER BY due,id LIMIT 1 FOR UPDATE",$only===null?[]:[$only]);
    if (!$job) {
        $db->commit();
        return null;
    }
    $ticket=classification_current($db,$job);
    $failure=null;
    if ($job['state']!=='pending') $failure='timeout';
    elseif (!$ticket) $failure='stale';
    else {
        try { $input=classification_input($ticket['subject']); }
        catch (DomainException) { $failure='ambiguous'; }
    }
    if (!$failure) {
        $budget=classification_budget($db,(int)$job['tenant']);
        if ($budget['requests']>=60 || $budget['tokens']+640>32000) $failure='budget';
        elseif ($budget['wait_seconds']>0) {
            portal_execute($db,'UPDATE classification_mock SET due=? WHERE id=?',[$budget['next_request'],$job['id']]);
            $db->commit();
            return null;
        }
    }
    if ($failure) {
        portal_execute($db,"UPDATE classification_mock SET state='error',failure=? WHERE id=?",[$failure,$job['id']]);
        $db->commit();
        return null;
    }
    portal_execute($db,'UPDATE classification_budget SET requests=requests+1,tokens=tokens+640,
        next_request=NOW()+INTERVAL 5 SECOND WHERE tenant=? AND day_key=?',[$job['tenant'],$budget['day_key']]);
    portal_execute($db,"UPDATE classification_mock SET state='reserved',attempts=attempts+1,
        due=NOW()+INTERVAL 15 SECOND WHERE id=?",[$job['id']]);
    $db->commit();
    return [$job['id'],(int)$job['attempts']+1,$input];
}

function classification_finish(PDO $db,array $claim,ClassificationProvider $provider): void
{
    if (!classification_enabled()) return;
    [$id,$attempt,$input]=$claim;
    $db->beginTransaction();
    $reserved=portal_fetch_one($db,"SELECT * FROM classification_mock WHERE id=? AND attempts=?
        AND state='reserved' AND due>NOW() FOR UPDATE",[$id,$attempt]);
    if (!$reserved) {
        $db->commit();
        return;
    }
    $ticket=classification_current($db,$reserved);
    if (!$ticket || classification_input($ticket['subject'])!==$input) {
        portal_execute($db,"UPDATE classification_mock SET state='error',failure='stale' WHERE id=?",[$id]);
        $db->commit();
        return;
    }
    $dispatch=$db->prepare("UPDATE classification_mock SET state='running'
        WHERE id=? AND attempts=? AND state='reserved' AND due>NOW()");
    $dispatch->execute([$id,$attempt]);
    $sent=$dispatch->rowCount();
    $db->commit();
    if (!$sent) return;
    $start=hrtime(true);
    $failure=null;
    $result=null;
    try {
        $result=classification_validate($provider->classify($input),$input);
        if (hrtime(true)-$start>3000000000) $failure='timeout';
    } catch (Throwable $e) {
        $failure=match($e->getCode()) { 429=>'rate',408=>'timeout',default=>'invalid' };
    }
    $db->beginTransaction();
    $job=portal_fetch_one($db,"SELECT * FROM classification_mock WHERE id=? AND attempts=?
        AND state='running' AND due>NOW() FOR UPDATE",[$id,$attempt]);
    if ($job) {
        $ticket=classification_current($db,$job);
        if (!$ticket || classification_input($ticket['subject'])!==$input) $failure='stale';
        $retry=$attempt<3 && in_array($failure,['rate','timeout'],true);
        portal_execute($db,"UPDATE classification_mock SET state=?,failure=?,category=?,priority=?,
            due=TIMESTAMPADD(SECOND,?,NOW()) WHERE id=? AND due>NOW()",
            [$retry?'pending':($failure?'error':'ready'),$failure,$failure?null:$result['category'],
             $failure?null:$result['priority'],10*$attempt,$id]);
    }
    $db->commit();
}
