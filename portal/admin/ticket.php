<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

require_once __DIR__.'/../inc/classification_review.php';
$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
$publicId = trim((string) ($_GET['id'] ?? ''));

$writing = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($writing) {
    portal_verify_csrf();
    portal_begin_ticket_write($pdo, $user);
}
$ticket = portal_fetch_one(
    $pdo,
    'SELECT t.*, u.full_name AS client_name, u.company_name, u.email, s.policy_json, s.response_due, s.resolution_due
     FROM tickets t
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN service_snapshot s ON s.ticket_id = t.id
     WHERE t.public_id = :public_id
     LIMIT 1' . ($writing ? ' FOR UPDATE' : ''),
    ['public_id' => $publicId]
);

if ($ticket === null || !portal_ticket_can_access($user, $ticket)) {
    portal_abort_page(404, 'Chamado não encontrado.');
}

$assignees = portal_fetch_all(
    $pdo,
    "SELECT id, full_name, role FROM users WHERE account_type = 'admin' AND is_active = 1 ORDER BY full_name"
);

/* ── Ações ───────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (str_starts_with($action,'mock_')) {
        try {
            classification_action($pdo,$user,$ticket,$_POST);
            $pdo->commit();
            portal_flash('success','Classificação MOCK registrada.');
        } catch (Throwable) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            portal_flash('error','Classificação MOCK indisponível.');
        }
        portal_redirect('./ticket.php?id='.urlencode($publicId));
    }
    portal_authorize(portal_ticket_can_act($user, $ticket, $action));

    if ($action === 'update_meta') {
        $status = (string) ($_POST['status'] ?? $ticket['status']);
        $priority = (string) ($_POST['priority'] ?? $ticket['priority']);
        $category = (string) ($_POST['category'] ?? $ticket['category']);
        portal_authorize(isset(portal_statuses()[$status], portal_priorities()[$priority], portal_categories()[$category]));
        $closureNote = trim((string) ($_POST['closure_note'] ?? ''));
        $resolvedClosureNote = $closureNote !== '' ? $closureNote : portal_default_closure_note($ticket);

        $assigneeField = $_POST['assigned_to'] ?? null;
        $currentAssignee = !empty($ticket['assigned_to']) ? (int) $ticket['assigned_to'] : null;
        $assigneeId = $currentAssignee;
        if ($assigneeField !== null) {
            $assigneeId = ($assigneeField === '__none__' || $assigneeField === '') ? null : (int) $assigneeField;
        }
        portal_authorize($currentAssignee === $assigneeId || portal_valid_assignee($pdo, $assigneeId));

        portal_authorize($status !== 'closed');
        if ($status === 'resolved') {
            portal_authorize(!in_array($ticket['status'], ['resolved', 'closed'], true) && !portal_ticket_is_pending_closure($ticket));
            try {
                portal_request_ticket_closure($pdo, $ticket, $user, $resolvedClosureNote);
            } catch (Throwable $exception) {
                portal_flash('error', 'Não foi possível alterar o encerramento. Confira os dados.');
                portal_redirect('./ticket.php?id=' . urlencode($publicId));
            }

            portal_log_ticket_activity($pdo, (int) $ticket['id'], (int) $user['id'], 'closure_requested', 'Encerramento enviado para aprovação do cliente.');

            $pdo->commit();
            portal_send_mail(
                $config['mail'],
                $ticket['email'],
                '[Portal Slax] Aprovação de encerramento do chamado ' . $ticket['public_id'],
                implode(PHP_EOL, [
                    'A Slax concluiu a atuação técnica neste chamado e aguarda sua validação.',
                    '',
                    'Chamado: ' . $ticket['public_id'],
                    'Assunto: ' . $ticket['subject'],
                    'Prazo para reprovação automática: 3 horas',
                    '',
                    'Nota de encerramento:',
                    $resolvedClosureNote,
                    '',
                    'Acesse o portal para aprovar o encerramento ou solicitar continuidade do atendimento.',
                    'Caso não haja retorno em 3 horas, o chamado será encerrado automaticamente.',
                    'Mesmo após isso, o cliente poderá reabri-lo caso seja necessário.',
                ])
            );

            portal_flash('success', 'Encerramento enviado para aprovação do cliente com prazo automático de 3 horas.');
            portal_redirect('./ticket.php?id=' . urlencode($publicId));
        }

        // Reabrir chamado encerrado exige confirmação explícita.
        $wasClosed = portal_ticket_is_pending_closure($ticket) || in_array($ticket['status'], ['closed', 'resolved'], true);
        $isReopening = $wasClosed && !in_array($status, ['closed', 'resolved'], true);
        if ($isReopening && ($_POST['confirm_reopen'] ?? '') !== '1') {
            portal_flash('error', 'Para reabrir um chamado encerrado é necessário confirmar a ação.');
            portal_redirect('./ticket.php?id=' . urlencode($publicId));
        }

        $assignedAt = $assigneeId !== null
            ? (($currentAssignee !== null && $currentAssignee === $assigneeId && !empty($ticket['assigned_at'])) ? $ticket['assigned_at'] : (new DateTimeImmutable())->format('Y-m-d H:i:s'))
            : null;

        $oldTags = portal_ticket_tags($pdo, (int) $ticket['id']);
        $oldTagNames = array_map(static fn(array $tag): string => (string) $tag['name'], $oldTags);

        portal_execute(
            $pdo,
            'UPDATE tickets
             SET status = :status,
                 priority = :priority,
                 category = :category,
                 assigned_to = :assigned_to,
                 assigned_at = :assigned_at,
                 closure_note = NULL,
                 closure_requested_at = NULL,
                 closure_due_at = NULL,
                 closure_decision = "none",
                 closed_at = :closed_at,
                 updated_at = NOW()
             WHERE id = :id',
            [
                'status' => $status,
                'priority' => $priority,
                'category' => $category,
                'assigned_to' => $assigneeId,
                'assigned_at' => $assignedAt,
                'closed_at' => null,
                'id' => (int) $ticket['id'],
            ]
        );

        if ($status !== $ticket['status']) {
            $reason = $status==='waiting_client' ? trim((string)($_POST['pause_reason'] ?? '')) : null;
            portal_authorize($reason===null || ($reason!=='' && mb_strlen($reason)<=500));
            service_change($pdo,(int)$ticket['id'],$status,(int)$user['id'],$reason);
        }
        $parent = trim((string)($_POST['recurrence_of'] ?? ''));
        if ($parent!=='') {
            $prior=portal_fetch_one($pdo,'SELECT * FROM tickets WHERE public_id=? AND user_id=? AND id<? FOR UPDATE',
                [$parent,$ticket['user_id'],$ticket['id']]);
            portal_authorize($prior!==null && portal_ticket_can_access($user,$prior));
            service_event($pdo,(int)$ticket['id'],'recurrence',$prior['public_id'],(int)$user['id']);
            portal_log_ticket_activity($pdo,(int)$ticket['id'],(int)$user['id'],'update','Recorrência documentada.');
        }
        $escalation = trim((string)($_POST['escalation'] ?? ''));
        if ($escalation!=='') {
            portal_authorize(mb_strlen($escalation)<=500);
            service_event($pdo,(int)$ticket['id'],'escalation','internal',(int)$user['id'],$escalation);
            portal_log_ticket_activity($pdo,(int)$ticket['id'],(int)$user['id'],'update','Escalonamento interno registrado');
        }
        $newTagIds = array_map('intval', (array) ($_POST['tags'] ?? []));
        portal_set_ticket_tags($pdo, (int) $ticket['id'], $newTagIds);
        $newTags = portal_ticket_tags($pdo, (int) $ticket['id']);
        $newTagNames = array_map(static fn(array $tag): string => (string) $tag['name'], $newTags);

        if ($isReopening) {
            portal_execute(
                $pdo,
                'INSERT INTO ticket_comments
                (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
                VALUES
                (:ticket_id, :user_id, :author_name, "system", :body, 1, NOW())',
                [
                    'ticket_id' => (int) $ticket['id'],
                    'user_id' => $user['id'],
                    'author_name' => 'Sistema',
                    'body' => 'Chamado reaberto manualmente por ' . $user['full_name'] . '. Novo status: ' . portal_badge_label(portal_statuses(), $status) . '. O timer de atendimento precisa ser iniciado novamente para registrar novas horas.',
                ]
            );
        }

        $changes = [];
        if ($status !== (string) $ticket['status']) {
            $changes[] = 'status: ' . portal_status_short((string) $ticket['status']) . ' → ' . portal_status_short($status);
        }
        if ($priority !== (string) $ticket['priority']) {
            $changes[] = 'prioridade: ' . (portal_priorities()[(string) $ticket['priority']] ?? $ticket['priority']) . ' → ' . (portal_priorities()[$priority] ?? $priority);
        }
        if ($category !== (string) $ticket['category']) {
            $changes[] = 'categoria: ' . (portal_categories()[(string) $ticket['category']] ?? $ticket['category']) . ' → ' . (portal_categories()[$category] ?? $category);
        }
        if ($assigneeId !== $currentAssignee) {
            $changes[] = $assigneeId === null ? 'responsável removido' : 'responsável atualizado';
        }
        if ($oldTagNames !== $newTagNames) {
            $changes[] = 'tags atualizadas';
        }

        if ($changes !== []) {
            portal_log_ticket_activity($pdo, (int) $ticket['id'], (int) $user['id'], 'update', implode('; ', $changes));
        }

        portal_flash('success', 'Chamado atualizado.');
    }

    if ($action === 'reply') {
        $message = trim((string) ($_POST['message'] ?? ''));
        $isInternal = isset($_POST['is_internal']) ? 1 : 0;
        $attachments = portal_record_reply($pdo, $ticket, $user, $message, (bool) $isInternal);
        if ($isInternal === 0) {
            portal_send_mail(
                $config['mail'],
                $ticket['email'],
                '[Portal Slax] Nova resposta no chamado ' . $ticket['public_id'],
                implode(PHP_EOL, [
                    'O time da Slax adicionou uma atualização ao seu chamado.',
                    '',
                    'Chamado: ' . $ticket['public_id'],
                    'Assunto: ' . $ticket['subject'],
                    'Arquivos anexados: ' . count($attachments),
                    '',
                    $message !== '' ? $message : 'Atualização enviada com arquivos anexados.',
                ])
            );
        }

        portal_flash('success', $isInternal === 1 ? 'Nota interna registrada.' : 'Resposta enviada ao cliente.');
    }

    if ($action === 'assign') {
        portal_assign_ticket($pdo, (int) $ticket['id'], (int) $user['id']);
        portal_log_ticket_activity($pdo, (int) $ticket['id'], (int) $user['id'], 'assigned', 'Chamado assumido por ' . $user['full_name'] . '.');
        portal_flash('success', 'Chamado atribuído a você.');
    }

    if ($action === 'start_timer') {
        portal_authorize(portal_active_time_entry($pdo, (int) $ticket['id']) === null);
        portal_start_time_entry($pdo, (int) $ticket['id'], (int) $user['id']);
        if ($ticket['status'] === 'open') {
            service_change($pdo,(int)$ticket['id'],'in_progress',(int)$user['id']);
            portal_execute($pdo, "UPDATE tickets SET status = 'in_progress', updated_at = NOW() WHERE id = :id", ['id' => (int) $ticket['id']]);
        }
        portal_log_ticket_activity($pdo, (int) $ticket['id'], (int) $user['id'], 'timer_started', 'Sessão de atendimento iniciada.');
        portal_flash('success', 'Atendimento iniciado. Timer rodando.');
    }

    if ($action === 'stop_timer') {
        $entryId = (int) ($_POST['entry_id'] ?? 0);
        $note = trim((string) ($_POST['timer_note'] ?? ''));
        portal_authorize($entryId > 0);
        $minutes = portal_stop_time_entry($pdo, (int) $ticket['id'], $entryId, $note);
        portal_authorize($minutes > 0);
        portal_log_ticket_activity($pdo, (int) $ticket['id'], (int) $user['id'], 'timer_stopped', 'Sessão encerrada: ' . portal_format_minutes($minutes) . ' registrados.');
        portal_flash('success', 'Atendimento encerrado. Tempo registrado: ' . portal_format_minutes($minutes) . '.');
    }

    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
    portal_redirect('./ticket.php?id=' . urlencode($publicId));
}

/* ── Dados da visão ──────────────────────────────────────────────────────── */
$comments = portal_fetch_all(
    $pdo,
    'SELECT id, author_name, author_role, body, is_internal, created_at
     FROM ticket_comments
     WHERE ticket_id = :ticket_id
     ORDER BY created_at ASC, id ASC',
    ['ticket_id' => (int) $ticket['id']]
);


$attachmentsByComment = portal_ticket_attachments_by_comment($pdo, (int) $ticket['id']);
$attachmentsFlat = [];
foreach ($attachmentsByComment as $items) {
    foreach ($items as $attachment) {
        $attachmentsFlat[] = $attachment;
    }
}

$slaTimer = portal_sla_timer($ticket['sla_due_at'], $ticket['status']);
$slaHtml = portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status']);
$isClosedState = (string) $ticket['status'] === 'closed';
$closureTimer = portal_deadline_timer($ticket['closure_due_at']);
$isPendingClosure = portal_ticket_is_pending_closure($ticket);

$commentStats = ['total' => count($comments), 'internal' => 0, 'client' => 0, 'admin' => 0, 'attachments' => count($attachmentsFlat)];
foreach ($comments as $commentRow) {
    if ((int) ($commentRow['is_internal'] ?? 0) === 1) {
        $commentStats['internal']++;
    }
    if (($commentRow['author_role'] ?? '') === 'client') {
        $commentStats['client']++;
    }
    if (($commentRow['author_role'] ?? '') === 'admin') {
        $commentStats['admin']++;
    }
}

$activeEntry = portal_active_time_entry($pdo, (int) $ticket['id']);
$timeEntries = portal_ticket_time_entries($pdo, (int) $ticket['id']);
$totalMinutes = portal_ticket_total_minutes($pdo, (int) $ticket['id']);

$assignedAdmin = null;
if (!empty($ticket['assigned_to'])) {
    $assignedAdmin = portal_fetch_one($pdo, 'SELECT full_name FROM users WHERE id = :id LIMIT 1', ['id' => (int) $ticket['assigned_to']]);
}

$ticketTags = portal_ticket_tags($pdo, (int) $ticket['id']);
$allTags = portal_all_tags($pdo);
$ticketTagIds = array_map(static fn(array $tag): int => (int) $tag['id'], $ticketTags);
$cannedResponses = portal_canned_responses($pdo);
$internalEvents=portal_fetch_all($pdo,'SELECT happened,kind,reason,actor FROM service_event
    WHERE ticket_id=? AND reason IS NOT NULL ORDER BY happened DESC,id DESC LIMIT 50',[(int)$ticket['id']]);
$activity = portal_ticket_activity($pdo, (int) $ticket['id'], 50);
$activity[] = [
    'user_name' => $ticket['client_name'],
    'action' => 'created',
    'detail' => 'Chamado aberto no portal.',
    'created_at' => $ticket['created_at'],
];

$chatThread = null;
$chatMessages = [];
try {
    $chatThread = portal_chat_thread_for_ticket($pdo, (int) $ticket['id'], (int) $ticket['user_id'], true);
    if ($chatThread !== null) {
        $attachmentsByMessage = [];
        try {
            $attachmentsByMessage = portal_chat_attachments_by_message($pdo, (int) $chatThread['id']);
        } catch (Throwable) {
            $attachmentsByMessage = [];
        }
        $chatMessages = array_map(
            static fn(array $message): array => portal_chat_format_message(
                $message,
                (int) $user['id'],
                $attachmentsByMessage[(int) $message['id']] ?? []
            ),
            portal_chat_messages($pdo, (int) $chatThread['id'])
        );
    }
} catch (Throwable) {
    // chat indisponível
}

$clientTone = portal_avatar_tone((string) $ticket['company_name']);
$clientInitials = portal_initials((string) $ticket['company_name']);
$assigneeInitials = $assignedAdmin !== null ? portal_initials((string) $assignedAdmin['full_name']) : '';
$closureDefault = (string) (($ticket['closure_note'] ?? '') !== '' ? $ticket['closure_note'] : portal_default_closure_note($ticket));

portal_render_start('Chamado ' . $ticket['public_id'], [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/tickets.php',
    'user' => $user,
]);
?>
          <div class="p-ticket-head">
            <div class="p-ticket-head-main">
              <a class="p-ticket-back" href="./tickets.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H6M11 6l-6 6 6 6"/></svg>
                Chamados
              </a>
              <div class="p-ticket-title">
                <span class="p-ticket-id"><?= portal_e($ticket['public_id']) ?></span>
                <h1><?= portal_e($ticket['subject']) ?></h1>
                <?php if (($config['zabbix']['mode']??'')==='synthetic-only'):
                  $signals=portal_fetch_all($pdo,'SELECT e.instance,e.event_id,e.phase,e.severity,e.received
                    FROM zbx_event e JOIN zbx_source z ON z.instance=e.instance
                    WHERE e.ticket_id=? AND z.client_id=? ORDER BY e.id',[$ticket['id'],$ticket['user_id']]);
                  foreach ($signals as $signal): ?>
                    <p>Zabbix · <?= portal_e(implode(' · ', $signal)) ?></p>
                  <?php endforeach; if ($signals): ?>
                    <small>Ordem de recebimento. RECOVERY exige conferência humana e não encerra o chamado.</small>
                  <?php endif; endif; ?>
                <span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_ticket_status_label($ticket)) ?></span>
                <span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span>
              </div>
              <div class="p-ticket-subline">
                <span><?= portal_e($ticket['company_name']) ?> · <?= portal_e($ticket['client_name']) ?></span>
                <span>·</span>
                <span><?= portal_e(portal_badge_label(portal_categories(), $ticket['category'])) ?></span>
                <?php if (!empty($ticket['environment'])): ?>
                  <span>·</span><span><?= portal_e($ticket['environment']) ?></span>
                <?php endif; ?>
                <span>·</span><span>Aberto em <?= portal_e(portal_format_datetime($ticket['created_at'])) ?></span>
                <?php if ($assignedAdmin !== null): ?>
                  <span>·</span><span>Responsável: <strong><?= portal_e($assignedAdmin['full_name']) ?></strong></span>
                <?php else: ?>
                  <span>·</span><span style="color:#b45309">Sem responsável</span>
                <?php endif; ?>
              </div>
              <?php if ($ticketTags !== []): ?>
                <div class="p-tags" style="margin-top:8px">
                  <?php foreach ($ticketTags as $tag): ?>
                    <span class="p-tag is-<?= portal_e($tag['color']) ?>"><?= portal_e($tag['name']) ?></span>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
            <div class="p-ticket-head-actions">
              <a class="button secondary" href="./tickets.php">Voltar à fila</a>
              <?php if ((int) ($ticket['assigned_to'] ?? 0) !== (int) $user['id']): ?>
                <form method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>">
                  <?= portal_csrf_input() ?>
                  <input type="hidden" name="action" value="assign">
                  <button class="button secondary" type="submit">Assumir chamado</button>
                </form>
              <?php endif; ?>
              <button class="button primary" type="submit" form="form-update-meta">Salvar alterações</button>
            </div>
          </div>

          <?php if ($isPendingClosure): ?>
            <div class="p-dash-alert">
              <span class="p-dash-alert-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="13" r="7.5"/><path d="M12 9.5V13l2.5 1.5"/></svg>
              </span>
              <div><strong>Aguardando aprovação do cliente.</strong> <span>O encerramento foi enviado e o prazo para retorno é de 3 horas. <?= portal_e($closureTimer['label']) ?>.</span></div>
              <a href="#form-update-meta">Revisar</a>
            </div>
          <?php endif; ?>

          <div class="p-ticket-layout">
            <div class="p-ticket-main">
              <section class="p-panel" style="padding:0;overflow:hidden">
                <div class="p-ticket-tabs" role="tablist" aria-label="Seções do chamado">
                  <button class="p-ticket-tab is-active" type="button" role="tab" aria-selected="true" data-ticket-tab="conversa">Conversa <span><?= $commentStats['total'] + 1 ?></span></button>
                  <button class="p-ticket-tab" type="button" role="tab" aria-selected="false" data-ticket-tab="atividade">Atividade <span><?= count($activity) ?></span></button>
                  <button class="p-ticket-tab" type="button" role="tab" aria-selected="false" data-ticket-tab="anexos">Anexos <span><?= count($attachmentsFlat) ?></span></button>
                  <button class="p-ticket-tab" type="button" role="tab" aria-selected="false" data-ticket-tab="horas">Horas <span><?= $totalMinutes > 0 ? portal_e(portal_format_minutes($totalMinutes)) : '0h' ?></span></button>
                </div>

                <div data-ticket-pane="conversa">
                  <div class="p-timeline">
                    <article class="p-opening">
                      <header>
                        <div style="display:flex;align-items:center;gap:8px">
                          <span class="portal-avatar <?= portal_e($clientTone) ?>" style="flex-basis:26px;width:26px;height:26px;font-size:.55rem"><?= portal_e($clientInitials) ?></span>
                          <strong><?= portal_e($ticket['client_name']) ?></strong>
                        </div>
                        <time datetime="<?= portal_e($ticket['created_at']) ?>"><?= portal_e(portal_format_datetime($ticket['created_at'])) ?></time>
                      </header>
                      <p><?= nl2br(portal_e((string) $ticket['description'])) ?></p>
                    </article>

                    <?php if ($comments === []): ?>
                      <p class="portal-muted" style="padding:16px 0;font-size:.76rem">Sem interações registradas ainda. Use o campo abaixo para responder ao cliente.</p>
                    <?php endif; ?>

                    <?php foreach ($comments as $comment): ?>
                      <?php
                        $isInternal = (int) $comment['is_internal'] === 1;
                        $isClient = ($comment['author_role'] ?? '') === 'client';
                        $commentTone = portal_avatar_tone((string) $comment['author_name']);
                      ?>
                      <article class="p-message <?= $isInternal ? 'is-internal' : ($isClient ? 'is-client' : 'is-agent') ?>">
                        <span class="portal-avatar p-message-avatar <?= portal_e($commentTone) ?>"><?= portal_e(portal_initials((string) $comment['author_name'])) ?></span>
                        <div class="p-message-body">
                          <div class="p-message-head">
                            <strong><?= portal_e($comment['author_name']) ?></strong>
                            <span class="p-message-role <?= $isInternal ? 'is-internal' : ($isClient ? 'is-client' : 'is-agent') ?>">
                              <?= $isInternal ? 'Nota interna' : ($isClient ? 'Cliente' : 'SLAX') ?>
                            </span>
                            <span class="p-message-time" title="<?= portal_e(portal_format_datetime($comment['created_at'])) ?>"><?= portal_e(portal_relative_time($comment['created_at'])) ?></span>
                          </div>
                          <div class="p-message-text"><?= nl2br(portal_e((string) $comment['body'])) ?></div>
                          <?php if (!empty($attachmentsByComment[(int) $comment['id']])): ?>
                            <div class="p-message-atts">
                              <?php foreach ($attachmentsByComment[(int) $comment['id']] as $attachment): ?>
                                <a class="p-message-att" href="<?= portal_e(portal_upload_public_path($attachment['file_name'])) ?>" target="_blank" rel="noopener noreferrer">
                                  <?php if ($attachment['mime_type'] !== 'text/plain'): ?><img src="<?= portal_e(portal_upload_public_path($attachment['file_name'])) ?>" alt="<?= portal_e($attachment['original_name']) ?>"><?php endif; ?>
                                  <span><?= portal_e($attachment['original_name']) ?></span>
                                  <small><?= portal_e(portal_format_file_size((int) $attachment['file_size'])) ?></small>
                                </a>
                              <?php endforeach; ?>
                            </div>
                          <?php endif; ?>
                        </div>
                      </article>
                    <?php endforeach; ?>
                  </div>
                </div>

                <div data-ticket-pane="atividade" hidden>
                  <div class="p-activity-list">
                    <?php foreach ($activity as $event): ?>
                      <div class="p-activity-item">
                        <div class="p-activity-copy">
                          <p><strong><?= portal_e($event['user_name']) ?></strong> — <?= portal_e($event['detail']) ?></p>
                          <time title="<?= portal_e(portal_format_datetime($event['created_at'])) ?>"><?= portal_e(portal_relative_time($event['created_at'])) ?> · <?= portal_e(portal_format_datetime($event['created_at'])) ?></time>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>

                <div data-ticket-pane="anexos" hidden>
                  <div style="padding:16px 18px">
                    <?php if ($attachmentsFlat === []): ?>
                      <p class="portal-muted" style="font-size:.76rem">Nenhum anexo neste chamado.</p>
                    <?php else: ?>
                      <div class="portal-attachments">
                        <?php foreach ($attachmentsFlat as $attachment): ?>
                          <a class="portal-attachment" href="<?= portal_e(portal_upload_public_path($attachment['file_name'])) ?>" target="_blank" rel="noopener noreferrer">
                            <?php if ($attachment['mime_type'] !== 'text/plain'): ?><img src="<?= portal_e(portal_upload_public_path($attachment['file_name'])) ?>" alt="<?= portal_e($attachment['original_name']) ?>"><?php endif; ?>
                            <span><?= portal_e($attachment['original_name']) ?></span>
                            <small><?= portal_e(portal_format_file_size((int) $attachment['file_size'])) ?></small>
                          </a>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>

                <div data-ticket-pane="horas" hidden>
                  <div style="padding:16px 18px;display:grid;gap:12px">
                    <div class="p-timer">
                      <?php if ($activeEntry !== null): ?>
                        <div class="p-timer-running">
                          <span class="p-timer-dot" aria-hidden="true"></span>
                          <div>
                            <span>Atendimento em andamento</span>
                            <strong class="portal-timer-live" data-started="<?= portal_e($activeEntry['started_at']) ?>">—</strong>
                          </div>
                        </div>
                        <form method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>" style="display:grid;gap:8px">
                          <?= portal_csrf_input() ?>
                          <input type="hidden" name="action" value="stop_timer">
                          <input type="hidden" name="entry_id" value="<?= portal_e((string) $activeEntry['id']) ?>">
                          <label class="field"><span>Observação (opcional)</span><input type="text" name="timer_note" placeholder="Ex.: diagnóstico de performance, ajuste de índices…"></label>
                          <button class="button primary" type="submit">Encerrar atendimento</button>
                        </form>
                      <?php elseif (portal_ticket_can_act($user, $ticket, 'start_timer')): ?>
                        <form method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>">
                          <?= portal_csrf_input() ?>
                          <input type="hidden" name="action" value="start_timer">
                          <button class="button primary" type="submit">Iniciar atendimento</button>
                        </form>
                      <?php endif; ?>
                    </div>

                    <?php if ($timeEntries !== []): ?>
                      <div class="portal-table-wrap">
                        <table class="portal-table portal-table-compact">
                          <thead><tr><th>Início</th><th>Atendente</th><th>Duração</th><th>Observação</th></tr></thead>
                          <tbody>
                            <?php foreach ($timeEntries as $entry): ?>
                              <tr>
                                <td><?= portal_e(portal_format_datetime($entry['started_at'])) ?></td>
                                <td><?= portal_e($entry['user_name']) ?></td>
                                <td><?php if ($entry['ended_at'] !== null): ?><strong><?= portal_e(portal_format_minutes((int) $entry['duration_minutes'])) ?></strong><?php else: ?><span class="portal-badge status-open">Em andamento</span><?php endif; ?></td>
                                <td><?= portal_e((string) ($entry['note'] ?? '—')) ?></td>
                              </tr>
                            <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    <?php endif; ?>

                    <div class="p-timer-total"><span>Total registrado</span><strong><?= portal_e(portal_format_minutes($totalMinutes)) ?></strong></div>
                  </div>
                </div>
              </section>

              <form class="p-composer" method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>" enctype="multipart/form-data" data-composer data-ticket-context="<?= portal_e($ticket['client_name'] . '|' . $ticket['public_id'] . '|' . $user['full_name']) ?>">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="reply">
                <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
                <input type="checkbox" name="is_internal" value="1" data-composer-internal hidden>

                <div class="p-composer-head">
                  <div class="p-composer-modes">
                    <button class="p-composer-mode is-active" type="button" data-composer-mode="public">Responder ao cliente</button>
                    <button class="p-composer-mode is-internal" type="button" data-composer-mode="internal">Nota interna</button>
                  </div>
                  <span class="portal-muted" style="font-size:.62rem">SLA e histórico preservados</span>
                </div>

                <div class="p-composer-body">
                  <textarea name="message" rows="5" placeholder="Escreva a resposta que será enviada ao cliente…" aria-label="Resposta pública ao chamado"></textarea>
                  <div class="p-composer-toolbar">
                    <select data-canned aria-label="Resposta rápida">
                      <option value="">Resposta rápida…</option>
                      <?php foreach ($cannedResponses as $response): ?>
                        <option value="<?= (int) $response['id'] ?>" data-body="<?= portal_e((string) $response['body']) ?>"><?= portal_e($response['title']) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <label>
                      <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" style="display:inline-block;vertical-align:-2px"><path d="m21 12-8.5 8.5a5 5 0 0 1-7-7L14 5a3.5 3.5 0 0 1 5 5l-8.5 8.5a2 2 0 0 1-3-3L16 7"/></svg>
                      <span data-file-label>Anexar</span>
                      <input type="file" name="images[]" accept=".jpg,.jpeg,.png,.webp,.gif,.txt" multiple style="display:none">
                    </label>
                    <button class="button primary p-composer-send" type="submit">Enviar mensagem</button>
                  </div>
                  <p class="p-composer-hint" data-composer-hint>Resposta pública: o cliente recebe uma notificação por email.</p>
                </div>
              </form>
            </div>

            <aside class="p-ticket-side">
              <?php classification_panel($pdo,$user,$ticket); ?>
              <section class="p-side-card">
                <div class="p-side-card-head">
                  <strong>Propriedades</strong>
                  <span><?= portal_e($ticket['public_id']) ?></span>
                </div>

                <form id="form-update-meta" class="p-property-form" method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>" data-original-status="<?= portal_e($ticket['status']) ?>" data-default-closure-note="<?= portal_e($closureDefault) ?>">
                  <?= portal_csrf_input() ?>
                  <input type="hidden" name="action" value="update_meta">
                  <input type="hidden" name="confirm_reopen" value="0" id="confirm-reopen-flag">

                  <label class="field">
                    <span>Status</span>
                    <select name="status" id="ticket-status-select">
                      <?php foreach (portal_statuses() as $key => $label): ?>
                        <?php if ($key === 'closed' && !$isClosedState) continue; ?>
                        <option value="<?= portal_e($key) ?>" <?= $ticket['status'] === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>

                  <div style="display:grid;grid-template-columns:1fr 1fr;gap:7px">
                    <label class="field">
                      <span>Prioridade</span>
                      <select name="priority">
                        <?php foreach (portal_priorities() as $key => $label): ?>
                          <option value="<?= portal_e($key) ?>" <?= $ticket['priority'] === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </label>

                    <label class="field">
                      <span>Categoria</span>
                      <select name="category">
                        <?php foreach (portal_categories() as $key => $label): ?>
                          <option value="<?= portal_e($key) ?>" <?= $ticket['category'] === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </label>
                  </div>

                  <label class="field">
                    <span>Responsável</span>
                    <select name="assigned_to">
                      <option value="__none__" <?= empty($ticket['assigned_to']) ? 'selected' : '' ?>>Não atribuído</option>
                      <?php foreach ($assignees as $assignee): ?>
                        <option value="<?= (int) $assignee['id'] ?>" <?= (int) ($ticket['assigned_to'] ?? 0) === (int) $assignee['id'] ? 'selected' : '' ?>><?= portal_e($assignee['full_name']) ?> · <?= portal_e(portal_role_label((string) $assignee['role'])) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>

                  <label class="field">
                    <span>Motivo da espera pelo cliente (obrigatório ao entrar)</span>
                    <input name="pause_reason" maxlength="500">
                  </label>
                  <label class="field">
                    <span>Recorrência confirmada · código do chamado anterior</span>
                    <input name="recurrence_of" maxlength="20">
                  </label>
                  <label class="field">
                    <span>Escalar internamente · informe destino e motivo</span>
                    <input name="escalation" maxlength="500">
                  </label>

                  <div class="field">
                    <span>Tags</span>
                    <div class="p-tag-options">
                      <?php foreach ($allTags as $tag): ?>
                        <label class="p-tag-option">
                          <input type="checkbox" name="tags[]" value="<?= (int) $tag['id'] ?>" <?= in_array((int) $tag['id'], $ticketTagIds, true) ? 'checked' : '' ?>>
                          <?= portal_e($tag['name']) ?>
                        </label>
                      <?php endforeach; ?>
                    </div>
                  </div>

                  <details class="p-closure-details" id="closure-details">
                    <summary>Mensagem de encerramento</summary>
                    <label class="field" style="margin-top:8px">
                      <span>Nota enviada ao cliente</span>
                      <textarea name="closure_note" id="ticket-closure-note" rows="4" placeholder="Descreva a solução aplicada e o critério de conclusão."><?= portal_e($closureDefault) ?></textarea>
                    </label>
                    <small class="portal-field-help">Ao selecionar “Resolvido” ou “Fechado”, esta mensagem é enviada para aprovação. Sem retorno em 3h, o chamado é encerrado automaticamente.</small>
                  </details>

                  <button class="button primary" type="submit">Salvar alterações</button>
                </form>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head">
                  <strong>SLA</strong>
                  <span><?= portal_e(json_decode($ticket['policy_json'] ?? '{}',true)['name'] ?? 'Histórico indisponível') ?></span>
                </div>
                <div class="p-sla-card">
                  <?= $slaHtml ?>
                  <?php foreach ($internalEvents as $event): ?>
                    <p><?=portal_e($event['happened'].' · #'.$event['actor'].' · '.($event['kind']==='escalation'?'Escalação':'Transição').' · '.$event['reason'])?></p>
                  <?php endforeach ?>
                  <div class="p-sla-dates">
                    <small>Teste sintético · metas da abertura</small>
                    <span>Resposta <strong><?=portal_e(portal_format_datetime($ticket['response_due']))?></strong></span>
                    <span>Resolução original <strong><?=portal_e(portal_format_datetime($ticket['resolution_due']))?></strong></span>
                    <span>Prazo ativo <strong><?= portal_e(portal_format_datetime($ticket['sla_due_at'])) ?></strong></span>
                    <span>Criado em <strong><?= portal_e(portal_format_datetime($ticket['created_at'])) ?></strong></span>
                  </div>
                </div>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head">
                  <strong>Cliente</strong>
                  <a class="p-panel-link" href="./clients.php?q=<?= urlencode((string) $ticket['company_name']) ?>">Ver cadastro</a>
                </div>
                <div class="p-client-block">
                  <span class="portal-avatar <?= portal_e($clientTone) ?>"><?= portal_e($clientInitials) ?></span>
                  <div>
                    <strong><?= portal_e($ticket['company_name']) ?></strong>
                    <small><?= portal_e($ticket['client_name']) ?></small>
                  </div>
                </div>
                <div class="p-client-meta">
                  <span>Email <strong><?= portal_e($ticket['email']) ?></strong></span>
                  <span>Ambiente <strong><?= portal_e($ticket['environment'] ?: '—') ?></strong></span>
                  <span>Tempo <strong><?= portal_e(portal_format_minutes($totalMinutes)) ?></strong></span>
                  <?php if (!empty($ticket['csat_score'])): ?>
                    <span>CSAT <strong><?= str_repeat('★', (int) $ticket['csat_score']) ?> <?= portal_e(portal_csat_label((int) $ticket['csat_score'])) ?></strong></span>
                  <?php endif; ?>
                </div>
              </section>

              <?php if ($chatThread !== null): ?>
                <details class="p-side-card p-chat-inline" data-chat-widget>
                  <summary class="p-side-card-head">
                    <strong>Chat em tempo real</strong>
                    <span><?= count($chatMessages) ?> mensagem(ns)</span>
                  </summary>
                  <section class="portal-chat-window portal-chat-window-inline">
                    <div class="portal-chat-feed" data-chat-feed data-thread-id="<?= portal_e((string) $chatThread['id']) ?>" data-current-user-id="<?= portal_e((string) $user['id']) ?>">
                      <?php foreach ($chatMessages as $message): ?>
                        <article class="portal-chat-bubble <?= $message['is_self'] ? 'is-self' : 'is-other' ?>" data-message-id="<?= portal_e((string) $message['id']) ?>">
                          <header>
                            <strong><?= portal_e($message['sender_name']) ?></strong>
                            <span><?= portal_e($message['created_label']) ?></span>
                          </header>
                          <p><?= nl2br(portal_e($message['body'])) ?></p>
                        <?php foreach ($message['attachments'] as $file): ?>
                          <a href="<?= portal_e($file['url']) ?>"><?= portal_e($file['original_name']) ?></a>
                        <?php endforeach; ?>
                        </article>
                      <?php endforeach; ?>
                    </div>
                    <form class="portal-chat-composer" data-chat-form data-api-url="../chat-api.php">
                      <?= portal_csrf_input() ?>
                      <input type="hidden" name="thread_id" value="<?= portal_e((string) $chatThread['id']) ?>">
                      <textarea name="message" rows="2" placeholder="Responda diretamente ao cliente…" aria-label="Mensagem do chat do chamado"></textarea>
                      <div class="p-composer-toolbar">
                        <label>
                          <span>Anexar</span>
                          <input type="file" name="images[]" accept=".jpg,.jpeg,.png,.webp,.gif,.txt" multiple style="display:none">
                        </label>
                        <button class="button primary p-composer-send" type="submit">Enviar</button>
                      </div>
                    </form>
                  </section>
                </details>
              <?php endif; ?>
            </aside>
          </div>

<script>
(function () {
  var form = document.getElementById('form-update-meta');
  if (!form) return;

  var originalStatus = form.dataset.originalStatus || '';
  var defaultClosureNote = form.dataset.defaultClosureNote || '';
  var closedStatuses = ['closed', 'resolved'];
  var statusSelect = document.getElementById('ticket-status-select');
  var closureField = document.getElementById('ticket-closure-note');
  var closureDetails = document.getElementById('closure-details');

  function syncClosureTemplate() {
    if (!statusSelect || !closureField) return;
    var wantsClosure = closedStatuses.indexOf(statusSelect.value) !== -1;
    if (!wantsClosure) return;
    if (closureField.value.trim() === '' || closureField.value.trim() === defaultClosureNote.trim()) {
      closureField.value = defaultClosureNote;
    }
    if (closureDetails) closureDetails.open = true;
  }

  if (statusSelect) {
    statusSelect.addEventListener('change', syncClosureTemplate);
    syncClosureTemplate();
  }

  if (closedStatuses.indexOf(originalStatus) === -1) return;

  form.addEventListener('submit', function (event) {
    var newStatus = statusSelect.value;
    var isReopening = closedStatuses.indexOf(newStatus) === -1;
    if (!isReopening) return;

    event.preventDefault();
    var labels = <?= json_encode(portal_statuses(), JSON_UNESCAPED_UNICODE) ?>;
    var originalLabel = labels[originalStatus] || originalStatus;
    var newLabel = labels[newStatus] || newStatus;

    var confirmed = window.confirm(
      'Atenção: este chamado está com status "' + originalLabel + '".\n\n' +
      'Deseja reabri-lo como "' + newLabel + '"?\n\n' +
      'Após reabrir, o timer de horas precisará ser iniciado novamente para registrar novas sessões.'
    );

    if (confirmed) {
      document.getElementById('confirm-reopen-flag').value = '1';
      form.submit();
    }
  });
})();
</script>
<?php portal_render_end(true); ?>
