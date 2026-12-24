<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/tickets.php');
}

$key = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['request_key'] ?? '') : bin2hex(random_bytes(16));
$form = [
    'subject' => '',
    'category' => 'dba',
    'priority' => 'normal',
    'environment' => '',
    'description' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();

    foreach (array_keys($form) as $field) {
        portal_authorize(is_string($_POST[$field] ?? ''));
    }
    $form['subject'] = trim((string) ($_POST['subject'] ?? ''));
    $form['category'] = (string) ($_POST['category'] ?? '');
    $form['priority'] = (string) ($_POST['priority'] ?? '');
    $form['environment'] = trim((string) ($_POST['environment'] ?? ''));
    $form['description'] = trim((string) ($_POST['description'] ?? ''));
    if (!isset(portal_categories()[$form['category']], portal_priorities()[$form['priority']])) {
        http_response_code(403);
        exit('Selecione uma categoria e prioridade válidas.');
    }

    $attachments = [];
    $createdTicketId = null;
    $createdDueAt = null;

    if (mb_strlen($form['subject']) > 190 || mb_strlen($form['environment']) > 190 || strlen($form['description']) > 1000000) {
        portal_flash('error', 'Limite o assunto e o ambiente a 190 caracteres e a descrição a 1 MB.');
    } elseif ($form['subject'] === '' || $form['description'] === '') {
        portal_flash('error', 'Preencha o assunto e descreva o contexto do chamado.');
    } else {
        try {
            portal_begin_ticket_write($pdo, $user);
            $previous = portal_claim_request($pdo, (int) $user['id'], $key, ['create', $form]);
            if ($previous !== null) {
                $pdo->commit();
                portal_flash('success', 'Este chamado já foi registrado.');
                portal_redirect('./ticket.php?id=' . urlencode($previous));
            }
            $attachments = portal_store_uploaded_images('images');
            $ticketId = portal_public_id();
            $sla = service_policy($pdo, (int)$user['id'], $form['priority']);
            $createdAt = service_stamp(time());
            $dueAt = service_deadline($sla,$createdAt);

            portal_execute(
                $pdo,
                'INSERT INTO tickets
                (public_id, user_id, subject, category, priority, status, environment, description, sla_policy_id, sla_due_at, created_at, updated_at)
                VALUES
                (:public_id, :user_id, :subject, :category, :priority, :status, :environment, :description, :sla_policy_id, :sla_due_at, :created_at, :updated_at)',
                [
                    'public_id' => $ticketId,
                    'user_id' => $user['id'],
                    'subject' => $form['subject'],
                    'category' => $form['category'],
                    'priority' => $form['priority'],
                    'status' => 'open',
                    'environment' => $form['environment'],
                    'description' => $form['description'],
                    'sla_policy_id' => $sla['id'] ?? null,
                    'sla_due_at' => $dueAt,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]
            );

            $ticketPk = (int) $pdo->lastInsertId();
            service_snapshot($pdo,$ticketPk,$sla,$createdAt,'portal',(int)$user['id']);

            portal_execute(
                $pdo,
                'INSERT INTO ticket_comments
                (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
                VALUES
                (:ticket_id, :user_id, :author_name, :author_role, :body, 0, :created_at)',
                [
                    'ticket_id' => $ticketPk,
                    'user_id' => $user['id'],
                    'author_name' => $user['full_name'],
                    'author_role' => 'client',
                    'body' => $form['description'],
                    'created_at' => $createdAt,
                ]
            );

            $commentId = (int) $pdo->lastInsertId();

            if ($attachments !== []) {
                portal_save_attachments($pdo, $ticketPk, $commentId, (int) $user['id'], $attachments);
            }

            portal_finish_request($pdo, (int) $user['id'], $key, $ticketId);
            classification_opened($pdo,$ticketPk,(int)$user["id"]);
            $createdTicketId = $ticketId;
            $createdDueAt = $dueAt;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
                portal_discard_uploads($attachments);
            }
            portal_flash('error', $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Falha ao registrar. Confira seus chamados antes de reenviar.');
            $attachments = [];
        }

        if ($createdTicketId === null) {
            // error already flashed
        } else {
            $mailBody = implode(PHP_EOL, [
                'Novo chamado aberto no portal da Slax.',
                '',
                'Chamado: ' . $createdTicketId,
                'Cliente: ' . $user['company_name'],
                'Responsável: ' . $user['full_name'],
                'Email: ' . $user['email'],
                'Categoria: ' . portal_badge_label(portal_categories(), $form['category']),
                'Prioridade: ' . portal_badge_label(portal_priorities(), $form['priority']),
                'Ambiente: ' . ($form['environment'] !== '' ? $form['environment'] : 'Não informado'),
                'SLA previsto: ' . ($createdDueAt !== null ? portal_format_datetime($createdDueAt) : 'Não configurado'),
                'Arquivos anexados: ' . count($attachments),
                '',
                'Assunto: ' . $form['subject'],
                '',
                $form['description'],
            ]);

            portal_send_mail(
                $config['mail'],
                $config['mail']['support_recipient'],
                '[Portal Slax] Novo chamado ' . $createdTicketId,
                $mailBody,
                $user['email']
            );

            portal_flash('success', 'Chamado aberto com sucesso. O time da Slax já pode atuar a partir desse contexto.');
            portal_redirect('./ticket.php?id=' . urlencode($createdTicketId));
        }
    }
}

portal_render_start('Abrir chamado', [
    'app_shell' => true,
    'site_root' => '..',
    'portal_root' => '.',
    'active' => './new-ticket.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Novo chamado</p>
              <h1>Abra um ticket com contexto técnico suficiente para o time agir rápido.</h1>
            </div>
          </div>

          <div class="p-ticket-layout" style="grid-template-columns:minmax(0,1fr) 320px">
            <div class="p-ticket-main">
              <form class="p-panel" method="post" action="./new-ticket.php" enctype="multipart/form-data">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="request_key" value="<?= portal_e($key) ?>">

                <div class="p-panel-head">
                  <div>
                    <h2>Contexto do chamado</h2>
                    <p>Quanto mais contexto, mais rápida a primeira resposta do time.</p>
                  </div>
                </div>

                <div class="portal-form-grid">
              <label class="field field-span-2">
                <span>Assunto</span>
                <input type="text" maxlength="190" name="subject" value="<?= portal_e($form['subject']) ?>" placeholder="Ex.: Lentidão crítica no SQL Server de produção" required>
              </label>

              <label class="field">
                <span>Categoria</span>
                <select name="category">
                  <?php foreach (portal_categories() as $key => $label): ?>
                    <option value="<?= portal_e($key) ?>" <?= $form['category'] === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="field">
                <span>Prioridade</span>
                <select name="priority">
                  <?php foreach (portal_priorities() as $key => $label): ?>
                    <option value="<?= portal_e($key) ?>" <?= $form['priority'] === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="field field-span-2">
                <span>Ambiente / stack</span>
                <input type="text" maxlength="190" name="environment" value="<?= portal_e($form['environment']) ?>" placeholder="Ex.: SQL Server 2019, Airflow, AWS RDS, dbt, produção">
              </label>

              <label class="field field-span-2">
                <span>Descrição</span>
                <textarea name="description" rows="12" placeholder="Descreva sintomas, impacto, horário, queries, jobs, ambientes e qualquer contexto útil para o diagnóstico." required><?= portal_e($form['description']) ?></textarea>
              </label>

              <label class="field field-span-2">
                <span>Imagens ou documento TXT</span>
                <input type="file" name="images[]" accept=".jpg,.jpeg,.png,.webp,.gif,.txt" multiple>
                <small class="portal-field-help">Você pode anexar até 4 arquivos por chamado, com até 5 MB cada.</small>
              </label>
            </div>

                <div class="portal-form-actions" style="margin-top:14px;justify-content:flex-end">
                  <a class="button secondary" href="./dashboard.php">Cancelar</a>
                  <button class="button primary" type="submit">Registrar chamado</button>
                </div>
              </form>
            </div>

            <aside class="p-ticket-side">
              <section class="p-side-card">
                <div class="p-side-card-head"><strong>Antes de abrir</strong></div>
                <div class="p-props">
                  <div class="p-props-row"><span>Assunto</span><strong>Objetivo e específico</strong></div>
                  <div class="p-props-row"><span>Ambiente</span><strong>Stack e versão</strong></div>
                  <div class="p-props-row"><span>Evidências</span><strong>Prints e logs</strong></div>
                  <div class="p-props-row"><span>Impacto</span><strong>Urgência real</strong></div>
                </div>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head"><strong>O que acontece depois</strong></div>
                <p class="portal-muted" style="font-size:.72rem;line-height:1.6">O chamado entra na fila com SLA calculado pela prioridade. Você acompanha o atendimento e responde ao time pelo próprio ticket, sem perder o histórico.</p>
                <a class="button secondary" href="./tickets.php" style="width:100%;margin-top:9px">Ver meus chamados</a>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head"><strong>Precisa de ajuda?</strong></div>
                <p class="portal-muted" style="font-size:.72rem;line-height:1.6">Se o ambiente estiver indisponível e o chamado for urgente, use o chat do portal para falar com a equipe.</p>
              </section>
            </aside>
          </div>
<?php portal_render_end(true); ?>
