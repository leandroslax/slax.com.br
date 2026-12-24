<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../inc/auth.php';
require __DIR__ . '/../inc/closure.php';
require __DIR__ . '/../inc/chat.php';

$checks = 0;
function expect_policy(bool $ok, string $context): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($context);
    }
    $checks++;
}

// Owner, category, assignee. Include another analyst's ticket and direct cross-team assignment.
$tickets = [[1, 'dba', null], [2, 'cloud', null], [2, 'dba', 99], [1, 'cloud', 7], [2, 'DBA', null]];
$matrix = [
    'clientA' => '10010', 'clientB' => '01101',
    'ceo' => '11111', 'support' => '11111', 'commercial' => '11111',
    'manager' => '10110', 'coordinator' => '10110', 'analyst' => '10010',
    'unknown' => '00000',
];
foreach ($matrix as $role => $mask) {
    $client = str_starts_with($role, 'client');
    $actor = ['account_type' => $client ? 'client' : 'admin', 'role' => $role,
        'id' => $client ? ($role === 'clientA' ? 1 : 2) : 7, 'team_categories' => '["dba"]'];
    $_SESSION['portal_user'] = $actor;
    expect_policy(portal_can_manage_account('client') === in_array($role, ['ceo','commercial'], true), "$role client management");
    expect_policy(portal_can_manage_account('admin') === ($role === 'ceo'), "$role staff management");
    expect_policy(!portal_can_manage_account('invalid'), "$role invalid account");
    foreach ($tickets as $i => [$owner, $category, $assignee]) {
        $ticket = ['user_id' => $owner, 'category' => $category, 'assigned_to' => $assignee, 'status' => 'open'];
        $allowed = $mask[$i] === '1';
        $context = "$role ticket $i";
        expect_policy(portal_ticket_can_access($actor, $ticket) === $allowed, $context);
        $thread = $ticket + ['ticket_id' => $i + 1, 'client_user_id' => $owner];
        expect_policy(portal_chat_can_access($actor, $thread) === $allowed, "$context chat");
        $thread['client_user_id'] = 3 - $owner;
        expect_policy(!portal_chat_can_access($actor, $thread), "$context mismatched owner");
        expect_policy(portal_ticket_can_act($actor, $ticket, 'reply') === $allowed, "$context reply");
        foreach (['assign','update_meta','start_timer','stop_timer','bulk_update'] as $action) {
            expect_policy(portal_ticket_can_act($actor, $ticket, $action) === ($allowed && !$client), "$context $action");
        }
        foreach (['', 'unknown', 'approve_closure', 'reject_closure', 'reopen_ticket', 'csat'] as $action) {
            expect_policy(!portal_ticket_can_act($actor, $ticket, $action), "$context invalid $action");
        }
        $ticket['status'] = 'resolved';
        $ticket['closure_decision'] = 'pending';
        foreach (['approve_closure','reject_closure'] as $action) {
            expect_policy(portal_ticket_can_act($actor, $ticket, $action) === ($allowed && $client), "$context $action");
        }
        expect_policy(!portal_ticket_can_act($actor, $ticket, 'start_timer'), "$context pending timer denied");
        if ($client) {
            expect_policy(!portal_ticket_can_act($actor, $ticket, 'reply'), "$context explicit rejection required");
        }
        $ticket['status'] = 'closed';
        $ticket['closure_decision'] = 'approved';
        foreach (['csat','reopen_ticket'] as $action) {
            expect_policy(portal_ticket_can_act($actor, $ticket, $action) === ($allowed && $client), "$context $action");
        }
    }
}
$admin = ['id' => 7, 'account_type' => 'admin'];
foreach ([$admin, [], ['role' => 'invalid'] + $admin, ['role' => 'ceo', 'is_active' => 0] + $admin,
          ['id' => '7foo', 'role' => 'support'] + $admin] as $bad) {
    $_SESSION['portal_user'] = $bad;
    expect_policy(portal_ticket_scope_sql() === [' AND 1 = 0', []], 'invalid identity SQL');
    expect_policy(!portal_ticket_can_access($bad, ['assigned_to' => 7]), 'invalid identity predicate');
}
foreach ([null, 'bad', '{"key":"dba"}', ['dba', []], []] as $badTeam) {
    $actor = $admin + ['role' => 'manager', 'team_categories' => $badTeam];
    $_SESSION['portal_user'] = $actor;
    expect_policy(portal_ticket_scope_sql() === [' AND t.assigned_to = :scope_uid', ['scope_uid' => 7]], 'assignment only');
    expect_policy(!portal_ticket_can_access($actor, ['category' => 'dba']), 'invalid team');
    expect_policy(portal_ticket_can_access($actor, ['assigned_to' => 7]), 'direct assignment');
}
echo "PASS $checks offline policy checks\n";
