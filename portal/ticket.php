<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/ticket.php?id=' . urlencode((string) ($_GET['id'] ?? '')));
}

$publicId = trim((string) ($_GET['id'] ?? ''));

$ticket = portal_fetch_one(
    $pdo,
    'SELECT t.*, s.name AS sla_name
     FROM tickets t
     LEFT JOIN sla_policies s ON s.id = t.sla_policy_id
     WHERE t.public_id = :public_id AND t.user_id = :user_id
     LIMIT 1',
    [
        'public_id' => $publicId,
        'user_id' => $user['id'],
    ]
);

if ($ticket === null || !portal_ticket_can_access($user, $ticket)) {
    http_response_code(404);
    exit('Chamado não encontrado.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();

    $action = (string) ($_POST['action'] ?? '');
    portal_authorize(portal_ticket_can_act($user, $ticket, $action));

    if ($action === 'approve_closure' && portal_ticket_is_pending_closure($ticket)) {
        portal_approve_ticket_closure($pdo, $ticket, $user);

        portal_send_mail(
            $config['mail'],
            $config['mail']['support_recipient'],
            '[Portal Slax] Cliente aprovou o encerramento ' . $ticket['public_id'],
            implode(PHP_EOL, [
                'O cliente aprovou o encerramento do chamado.',
                '',
                'Chamado: ' . $ticket['public_id'],
                'Cliente: ' . $user['company_name'],
                'Contato: ' . $user['full_name'],
            ]),
            $user['email']
        );

        portal_flash('success', 'Encerramento aprovado com sucesso.');
        portal_redirect('./ticket.php?id=' . urlencode($publicId));
    }

    if ($action === 'reject_closure' && portal_ticket_is_pending_closure($ticket)) {
        $rejectionReason = trim((string) ($_POST['rejection_reason'] ?? ''));

        try {
            portal_reject_ticket_closure($pdo, $ticket, $user, $rejectionReason);
        } catch (Throwable $exception) {
            portal_flash('error', $exception->getMessage());
            portal_redirect('./ticket.php?id=' . urlencode($publicId));
        }

        portal_send_mail(
            $config['mail'],
            $config['mail']['support_recipient'],
            '[Portal Slax] Cliente não aprovou o encerramento ' . $ticket['public_id'],
            implode(PHP_EOL, [
                'O cliente solicitou continuidade do atendimento.',
                '',
                'Chamado: ' . $ticket['public_id'],
                'Cliente: ' . $user['company_name'],
                'Contato: ' . $user['full_name'],
                '',
                'Motivo informado:',
                $rejectionReason,
            ]),
            $user['email']
        );

        portal_flash('success', 'Retorno enviado para a Slax. O chamado voltou para atendimento.');
        portal_redirect('./ticket.php?id=' . urlencode($publicId));
    }

    if ($action === 'reopen_ticket' && (string) $ticket['status'] === 'closed') {
        $reopenReason = trim((string) ($_POST['reopen_reason'] ?? ''));

        if ($reopenReason === '') {
            portal_flash('error', 'Informe o motivo para reabrir o chamado.');
            portal_redirect('./ticket.php?id=' . urlencode($publicId));
        }

        portal_execute(
            $pdo,
            'UPDATE tickets
             SET status = "in_progress",
                 closure_decision = "rejected",
                 closure_due_at = NULL,
                 closure_requested_at = NULL,
                 closed_at = NULL,
                 updated_at = NOW()
             WHERE id = :id',
            ['id' => (int) $ticket['id']]
        );

        portal_execute(
            $pdo,
            'INSERT INTO ticket_comments
            (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
            VALUES
            (:ticket_id, :user_id, :author_name, "client", :body, 0, NOW())',
            [
                'ticket_id' => (int) $ticket['id'],
                'user_id' => (int) $user['id'],
                'author_name' => (string) $user['full_name'],
                'body' => "Cliente reabriu o chamado:\n\n" . $reopenReason,
            ]
        );

        portal_send_mail(
            $config['mail'],
            $config['mail']['support_recipient'],
            '[Portal Slax] Cliente reabriu o chamado ' . $ticket['public_id'],
            implode(PHP_EOL, [
                'O cliente reabriu um chamado anteriormente encerrado.',
                '',
                'Chamado: ' . $ticket['public_id'],
                'Cliente: ' . $user['company_name'],
                'Contato: ' . $user['full_name'],
                '',
                'Motivo informado:',
                $reopenReason,
            ]),
            $user['email']
        );

        portal_flash('success', 'Chamado reaberto com sucesso. O time da Slax foi notificado.');
        portal_redirect('./ticket.php?id=' . urlencode($publicId));
    }

    if ($action === 'csat' && (string) $ticket['status'] === 'closed') {
        if (!empty($ticket['csat_score'])) {
            portal_flash('info', 'Este atendimento já foi avaliado. Obrigado pelo retorno.');
            portal_redirect('./ticket.php?id=' . urlencode($publicId));
        }

        $score = (int) ($_POST['score'] ?? 0);
        $comment = trim((string) ($_POST['comment'] ?? ''));

        if ($score < 1 || $score > 5) {
            portal_flash('error', 'Escolha uma nota de 1 a 5 para avaliar o atendimento.');
            portal_redirect('./ticket.php?id=' . urlencode($publicId));
        }

        portal_execute(
            $pdo,
            'UPDATE tickets SET csat_score = :score, csat_comment = :comment, csat_at = NOW(), updated_at = NOW() WHERE id = :id',
            ['score' => $score, 'comment' => mb_substr($comment, 0, 500), 'id' => (int) $ticket['id']]
        );
        portal_log_ticket_activity($pdo, (int) $ticket['id'], (int) $user['id'], 'csat', 'Cliente avaliou o atendimento com ' . $score . '/5.');
        portal_flash('success', 'Obrigado pela avaliação!');
        portal_redirect('./ticket.php?id=' . urlencode($publicId));
    }

    $message = trim((string) ($_POST['message'] ?? ''));
    $attachments = [];

    try {
        $attachments = portal_store_uploaded_images('images');
    } catch (Throwable $exception) {
        portal_flash('error', $exception->getMessage());
        portal_redirect('./ticket.php?id=' . urlencode($publicId));
    }

    if ($message === '' && $attachments === []) {
        portal_flash('error', 'Escreva uma atualização ou envie pelo menos uma imagem.');
    } else {
        portal_execute(
            $pdo,
            'INSERT INTO ticket_comments
            (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
            VALUES
            (:ticket_id, :user_id, :author_name, :author_role, :body, 0, NOW())',
            [
                'ticket_id' => (int) $ticket['id'],
                'user_id' => $user['id'],
                'author_name' => $user['full_name'],
                'author_role' => 'client',
                'body' => $message !== '' ? $message : 'Atualização com imagem anexada.',
            ]
        );

        $commentId = (int) $pdo->lastInsertId();

        if ($attachments !== []) {
            portal_save_attachments($pdo, (int) $ticket['id'], $commentId, (int) $user['id'], $attachments);
        }

        portal_execute(
            $pdo,
            "UPDATE tickets
             SET status = CASE WHEN status IN ('resolved', 'closed') THEN 'in_progress' ELSE status END,
                 closure_decision = CASE WHEN status IN ('resolved', 'closed') THEN 'rejected' ELSE closure_decision END,
                 closure_due_at = CASE WHEN status IN ('resolved', 'closed') THEN NULL ELSE closure_due_at END,
                 closure_requested_at = CASE WHEN status IN ('resolved', 'closed') THEN NULL ELSE closure_requested_at END,
                 closed_at = CASE WHEN status = 'closed' THEN NULL ELSE closed_at END,
                 updated_at = NOW()
             WHERE id = :id",
            ['id' => (int) $ticket['id']]
        );

        portal_send_mail(
            $config['mail'],
            $config['mail']['support_recipient'],
            '[Portal Slax] Atualização do cliente em ' . $ticket['public_id'],
            implode(PHP_EOL, [
                'O cliente atualizou um chamado no portal.',
                '',
                'Chamado: ' . $ticket['public_id'],
                'Cliente: ' . $user['company_name'],
                'Responsável: ' . $user['full_name'],
                'Imagens anexadas: ' . count($attachments),
                '',
                $message !== '' ? $message : 'Atualização enviada com imagens anexadas.',
            ]),
            $user['email']
        );

        portal_flash('success', 'Atualização enviada para o time da Slax.');
        portal_redirect('./ticket.php?id=' . urlencode($publicId));
    }
}

$comments = portal_fetch_all(
    $pdo,
    'SELECT id, author_name, author_role, body, created_at
     FROM ticket_comments
     WHERE ticket_id = :ticket_id AND is_internal = 0
     ORDER BY created_at ASC',
    ['ticket_id' => (int) $ticket['id']]
);

$attachmentsByComment = [];
try {
    $attachmentsByComment = portal_ticket_attachments_by_comment($pdo, (int) $ticket['id']);
} catch (Throwable) {
    // ticket_attachments table may not exist yet — run migrations
}

$slaTimer = portal_sla_timer($ticket['sla_due_at'], $ticket['status']);
$closureTimer = portal_deadline_timer($ticket['closure_due_at']);

$chatThread = null;
$chatMessages = [];
$chatIssueMessage = null;
try {
    $chatThread = portal_chat_thread_for_ticket($pdo, (int) $ticket['id'], (int) $user['id'], true);
    if ($chatThread !== null) {
        portal_chat_mark_read($pdo, (int) $chatThread['id'], 'client');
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
} catch (Throwable $exception) {
    $schema = portal_schema_status($pdo);
    $missingChatTables = array_values(array_filter(
        $schema['missing'] ?? [],
        static fn(string $table): bool => in_array($table, ['chat_threads', 'chat_messages', 'chat_message_attachments'], true)
    ));
    $missingChatColumns = array_values(array_filter(
        $schema['missing_columns'] ?? [],
        static fn(string $column): bool => str_starts_with($column, 'chat_threads.') || str_starts_with($column, 'chat_messages.') || str_starts_with($column, 'chat_message_attachments.')
    ));

    if ($missingChatTables !== [] || $missingChatColumns !== []) {
        $chatIssueMessage = 'O banco do portal ainda está sem as migrações do chat por chamado. Execute as migrações 20260429_ticket_scoped_chat.sql e 20260430_chat_read_and_attachments.sql no phpMyAdmin da Hostinger.';
    } else {
        $chatIssueMessage = 'O canal de chat deste chamado não pôde ser iniciado agora. Se o problema persistir, valide as migrações do portal e a configuração do banco.';
    }
}

portal_render_start('Detalhe do chamado', [
    'app_shell' => true,
    'site_root' => '..',
    'portal_root' => '.',
    'active' => './tickets.php',
    'user' => $user,
]);
?>
          <?php
            $clientName = (string) ($user['full_name'] ?? 'Cliente');
            $companyName = (string) ($user['company_name'] ?? '');
            $clientTone = portal_avatar_tone($companyName);
            $clientInitials = portal_initials($companyName);
            $slaHtml = portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status']);
            $isClosedTicket = (string) $ticket['status'] === 'closed';
            $pendingClosure = portal_ticket_is_pending_closure($ticket);
          ?>
          <div class="p-ticket-head">
            <div class="p-ticket-head-main">
              <a class="p-ticket-back" href="./tickets.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H6M11 6l-6 6 6 6"/></svg>
                Meus chamados
              </a>
              <div class="p-ticket-title">
                <span class="p-ticket-id"><?= portal_e($ticket['public_id']) ?></span>
                <h1><?= portal_e($ticket['subject']) ?></h1>
                <span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_ticket_status_label($ticket)) ?></span>
                <span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span>
              </div>
              <div class="p-ticket-subline">
                <span><?= portal_e($companyName) ?> · <?= portal_e($clientName) ?></span>
                <span>·</span><span><?= portal_e(portal_badge_label(portal_categories(), $ticket['category'])) ?></span>
                <?php if (!empty($ticket['environment'])): ?>
                  <span>·</span><span><?= portal_e($ticket['environment']) ?></span>
                <?php endif; ?>
                <span>·</span><span>Aberto em <?= portal_e(portal_format_datetime($ticket['created_at'])) ?></span>
              </div>
            </div>
            <div class="p-ticket-head-actions">
              <a class="button secondary" href="./tickets.php">Voltar à lista</a>
              <a class="button primary" href="./new-ticket.php">Abrir novo chamado</a>
            </div>
          </div>

          <?php if ($pendingClosure): ?>
            <section class="p-panel p-closure-panel">
              <div class="p-panel-head">
                <div>
                  <h2>A Slax concluiu a atuação e aguarda sua aprovação</h2>
                  <p>Revise a nota de encerramento e confirme se o problema foi resolvido.</p>
                </div>
                <span class="portal-sla-live portal-sla-live-<?= portal_e($closureTimer['state']) ?>" data-deadline="<?= portal_e((string) $ticket['closure_due_at']) ?>" data-status="waiting_client"><?= portal_e($closureTimer['label']) ?></span>
              </div>
              <div class="p-closure-note"><?= nl2br(portal_e((string) ($ticket['closure_note'] ?? 'Sem nota de encerramento informada.'))) ?></div>
              <p class="portal-field-help" style="margin-top:8px">Se não houver retorno em até 3 horas, o chamado será encerrado automaticamente. Mesmo assim, você poderá reabri-lo depois se ainda precisar de continuidade.</p>

              <div class="p-closure-actions">
                <form method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>">
                  <?= portal_csrf_input() ?>
                  <input type="hidden" name="action" value="approve_closure">
                  <button class="button primary" type="submit">Aprovar encerramento</button>
                </form>
                <form class="p-closure-reject" method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>">
                  <?= portal_csrf_input() ?>
                  <input type="hidden" name="action" value="reject_closure">
                  <label class="field">
                    <span>Se não aprovar, diga o que ainda precisa ser tratado</span>
                    <textarea name="rejection_reason" rows="3" placeholder="Descreva o que ainda precisa ser revisado antes do encerramento."></textarea>
                  </label>
                  <button class="button secondary" type="submit">Solicitar continuidade</button>
                </form>
              </div>
            </section>
          <?php endif; ?>

          <?php if ($isClosedTicket): ?>
            <section class="p-panel">
              <div class="p-panel-head">
                <div>
                  <h2>Chamado encerrado</h2>
                  <p>Se algo ainda precisar de continuidade, reabra o atendimento com o contexto abaixo.</p>
                </div>
                <span class="portal-badge status-closed">Fechado</span>
              </div>
              <form class="portal-form-inline" method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>" style="display:grid;gap:8px;max-width:560px">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="reopen_ticket">
                <label class="field">
                  <span>Motivo da reabertura</span>
                  <textarea name="reopen_reason" rows="3" placeholder="Explique o que ainda precisa ser tratado para reabrir o atendimento."></textarea>
                </label>
                <button class="button secondary" type="submit">Reabrir chamado</button>
              </form>
            </section>
          <?php endif; ?>

          <?php if ($isClosedTicket && empty($ticket['csat_score'])): ?>
            <section class="p-panel p-csat-card">
              <div class="p-panel-head">
                <div>
                  <h2>Como foi o atendimento?</h2>
                  <p>Sua avaliação ajuda a SLAX a evoluir o service desk.</p>
                </div>
              </div>
              <form class="p-csat-form" method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="csat">
                <div class="p-csat-stars" role="radiogroup" aria-label="Nota de 1 a 5">
                  <?php for ($i = 5; $i >= 1; $i--): ?>
                    <input type="radio" id="csat-<?= $i ?>" name="score" value="<?= $i ?>" required>
                    <label for="csat-<?= $i ?>" title="<?= $i ?> estrela<?= $i > 1 ? 's' : '' ?>">★</label>
                  <?php endfor; ?>
                </div>
                <label class="field">
                  <span>Comentário (opcional)</span>
                  <textarea name="comment" rows="3" placeholder="O que funcionou bem e o que podemos melhorar?"></textarea>
                </label>
                <button class="button primary" type="submit">Enviar avaliação</button>
              </form>
            </section>
          <?php elseif ($isClosedTicket && !empty($ticket['csat_score'])): ?>
            <section class="p-panel">
              <div class="p-panel-head">
                <div><h2>Sua avaliação</h2><p>Obrigado por avaliar este atendimento.</p></div>
                <span class="portal-badge status-resolved"><?= (int) $ticket['csat_score'] ?>/5</span>
              </div>
              <div class="p-csat-result">
                <span class="p-csat-result-stars"><?= str_repeat('★', (int) $ticket['csat_score']) ?><span><?= str_repeat('★', 5 - (int) $ticket['csat_score']) ?></span></span>
                <?php if (!empty($ticket['csat_comment'])): ?><p><?= nl2br(portal_e((string) $ticket['csat_comment'])) ?></p><?php endif; ?>
              </div>
            </section>
          <?php endif; ?>

          <div class="p-ticket-layout">
            <div class="p-ticket-main">
              <section class="p-panel" style="padding:0;overflow:hidden">
                <div class="p-ticket-tabs">
                  <span class="p-ticket-tab is-active">Conversa <span><?= count($comments) + 1 ?></span></span>
                </div>
                <div class="p-timeline">
                  <article class="p-opening">
                    <header>
                      <div style="display:flex;align-items:center;gap:8px">
                        <span class="portal-avatar <?= portal_e($clientTone) ?>" style="flex-basis:26px;width:26px;height:26px;font-size:.55rem"><?= portal_e($clientInitials) ?></span>
                        <strong><?= portal_e($clientName) ?></strong>
                      </div>
                      <time><?= portal_e(portal_format_datetime($ticket['created_at'])) ?></time>
                    </header>
                    <p><?= nl2br(portal_e((string) $ticket['description'])) ?></p>
                  </article>

                  <?php if ($comments === []): ?>
                    <p class="portal-muted" style="padding:14px 0;font-size:.76rem">Sem interações registradas ainda. Use o campo abaixo para atualizar o time.</p>
                  <?php endif; ?>

                  <?php foreach ($comments as $comment): ?>
                    <?php
                      $isClientComment = ($comment['author_role'] ?? '') === 'client';
                      $commentTone = portal_avatar_tone((string) $comment['author_name']);
                    ?>
                    <article class="p-message <?= $isClientComment ? 'is-client' : 'is-agent' ?>">
                      <span class="portal-avatar p-message-avatar <?= portal_e($commentTone) ?>"><?= portal_e(portal_initials((string) $comment['author_name'])) ?></span>
                      <div class="p-message-body">
                        <div class="p-message-head">
                          <strong><?= portal_e($comment['author_name']) ?></strong>
                          <span class="p-message-role <?= $isClientComment ? 'is-client' : 'is-agent' ?>"><?= $isClientComment ? 'Cliente' : 'SLAX' ?></span>
                          <span class="p-message-time" title="<?= portal_e(portal_format_datetime($comment['created_at'])) ?>"><?= portal_e(portal_relative_time($comment['created_at'])) ?></span>
                        </div>
                        <div class="p-message-text"><?= nl2br(portal_e((string) $comment['body'])) ?></div>
                        <?php if (!empty($attachmentsByComment[(int) $comment['id']])): ?>
                          <div class="p-message-atts">
                            <?php foreach ($attachmentsByComment[(int) $comment['id']] as $attachment): ?>
                              <a class="p-message-att" href="<?= portal_e(portal_upload_public_path($attachment['file_name'])) ?>" target="_blank" rel="noopener noreferrer">
                                <img src="<?= portal_e(portal_upload_public_path($attachment['file_name'])) ?>" alt="<?= portal_e($attachment['original_name']) ?>">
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
              </section>

              <form class="p-composer" method="post" action="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>" enctype="multipart/form-data">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="reply">
                <div class="p-composer-head">
                  <div class="p-composer-modes">
                    <span class="p-composer-mode is-active">Atualizar chamado</span>
                  </div>
                  <span class="portal-muted" style="font-size:.62rem">O time SLAX é notificado</span>
                </div>
                <div class="p-composer-body">
                  <textarea name="message" rows="5" placeholder="Descreva o contexto, as evidências ou o retorno solicitado pelo time…"></textarea>
                  <div class="p-composer-toolbar">
                    <label>
                      <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" style="display:inline-block;vertical-align:-2px"><path d="m21 12-8.5 8.5a5 5 0 0 1-7-7L14 5a3.5 3.5 0 0 1 5 5l-8.5 8.5a2 2 0 0 1-3-3L16 7"/></svg>
                      <span data-file-label>Anexar evidência</span>
                      <input type="file" name="images[]" accept=".jpg,.jpeg,.png,.webp,.gif,image/*" multiple style="display:none">
                    </label>
                    <button class="button primary p-composer-send" type="submit">Enviar atualização</button>
                  </div>
                  <p class="p-composer-hint">Sua mensagem entra no histórico oficial e notifica o time da SLAX.</p>
                </div>
              </form>
            </div>

            <aside class="p-ticket-side">
              <section class="p-side-card">
                <div class="p-side-card-head"><strong>Resumo</strong><span><?= portal_e($ticket['public_id']) ?></span></div>
                <div class="p-props">
                  <div class="p-props-row"><span>Status</span><strong><span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_ticket_status_label($ticket)) ?></span></strong></div>
                  <div class="p-props-row"><span>Prioridade</span><strong><span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span></strong></div>
                  <div class="p-props-row"><span>Categoria</span><strong><?= portal_e(portal_badge_label(portal_categories(), $ticket['category'])) ?></strong></div>
                  <div class="p-props-row"><span>Ambiente</span><strong><?= portal_e($ticket['environment'] ?: '—') ?></strong></div>
                  <div class="p-props-row"><span>Atualizado</span><strong><?= portal_e(portal_format_datetime($ticket['updated_at'])) ?></strong></div>
                </div>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head"><strong>SLA</strong><span>Prazo de atendimento</span></div>
                <div class="p-sla-card">
                  <?= $slaHtml ?>
                  <div class="p-sla-dates">
                    <span>Prazo <strong><?= portal_e(portal_format_datetime($ticket['sla_due_at'])) ?></strong></span>
                    <span>Aberto em <strong><?= portal_e(portal_format_datetime($ticket['created_at'])) ?></strong></span>
                  </div>
                </div>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head"><strong>Chat em tempo real</strong><span><?= count($chatMessages) ?> mensagem(ns)</span></div>
                <?php if ($chatThread !== null): ?>
                  <p class="portal-muted" style="font-size:.72rem;line-height:1.55;margin-bottom:9px">Converse com o analista sem sair do chamado. O canal fica vinculado exclusivamente a este atendimento.</p>
                  <button class="button secondary" type="button" data-chat-modal-open="ticket-chat-modal" style="width:100%">Abrir chat do chamado</button>
                <?php else: ?>
                  <div class="portal-alert portal-alert-info" style="margin:0"><?= portal_e($chatIssueMessage ?? 'O canal de chat deste chamado ainda não está disponível. Se isso persistir, nos avise para validarmos a configuração do portal.') ?></div>
                <?php endif; ?>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head"><strong>Precisa de ajuda?</strong></div>
                <p class="portal-muted" style="font-size:.72rem;line-height:1.55">Se o canal de chat não estiver disponível, fale com a SLAX pelo email de contato do portal.</p>
                <a class="button secondary" href="mailto:contato@slax.com.br" style="width:100%;margin-top:8px">contato@slax.com.br</a>
              </section>
            </aside>
          </div>

          <?php if ($chatThread !== null): ?>
          <div class="portal-chat-modal" data-chat-modal id="ticket-chat-modal" aria-hidden="true">
            <div class="portal-chat-modal-backdrop" data-chat-modal-close></div>
            <section class="portal-chat-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="ticket-chat-modal-title">
              <header class="portal-chat-modal-head">
                <div>
                  <p class="eyebrow">Canal direto</p>
                  <h2 id="ticket-chat-modal-title">Conversa com o analista da Slax</h2>
                  <p>Abra a conversa sem sair do chamado e receba um aviso quando houver resposta nova.</p>
                </div>
                <button class="portal-chat-modal-close" type="button" aria-label="Fechar conversa" data-chat-modal-close>
                  <span aria-hidden="true">&times;</span>
                </button>
              </header>

              <div class="portal-chat-modal-body" data-chat-widget>
                <section class="portal-chat-window portal-chat-window-modal">
                  <header class="portal-chat-header">
                    <div>
                      <strong>Equipe Slax</strong>
                      <span>Conversa ativa vinculada ao seu atendimento.</span>
                    </div>
                    <span class="portal-badge status-open">Chat ativo</span>
                  </header>

                  <div class="portal-chat-feed" data-chat-feed data-ticket-id="<?= portal_e((string) $ticket['id']) ?>" data-current-user-id="<?= portal_e((string) $user['id']) ?>">
                    <?php foreach ($chatMessages as $message): ?>
                      <article class="portal-chat-bubble <?= $message['is_self'] ? 'is-self' : 'is-other' ?>" data-message-id="<?= portal_e((string) $message['id']) ?>">
                        <header>
                          <strong><?= portal_e($message['sender_name']) ?></strong>
                          <span><?= portal_e($message['created_label']) ?></span>
                        </header>
                        <p><?= nl2br(portal_e($message['body'])) ?></p>
                      </article>
                    <?php endforeach; ?>
                  </div>

                  <form class="portal-chat-composer" data-chat-form data-api-url="./chat-api.php">
                    <?= portal_csrf_input() ?>
                    <input type="hidden" name="ticket_id" value="<?= portal_e((string) $ticket['id']) ?>">
                    <label class="field field-span-2">
                      <span>Mensagem</span>
                      <textarea name="message" rows="4" placeholder="Escreva aqui sua mensagem para o analista da Slax."></textarea>
                    </label>
                    <label class="field field-span-2">
                      <span>Imagens</span>
                      <input type="file" name="images[]" accept=".jpg,.jpeg,.png,.webp,.gif,image/*" multiple>
                      <small class="portal-field-help">Envie prints e evidências sem sair da conversa.</small>
                    </label>
                    <div class="portal-chat-modal-actions">
                      <button class="button primary" type="submit">Enviar mensagem</button>
                    </div>
                  </form>
                </section>
              </div>
            </section>
          </div>
          <?php endif; ?>
<?php portal_render_end(true); ?>
