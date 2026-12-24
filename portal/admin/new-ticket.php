<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));

$clients = portal_fetch_all(
    $pdo,
    "SELECT id, company_name, full_name, email
     FROM users
     WHERE account_type = 'client' AND is_active = 1
     ORDER BY company_name, full_name"
);

$analysts = portal_fetch_all(
    $pdo,
    "SELECT id, full_name, role FROM users WHERE account_type = 'admin' AND is_active = 1 ORDER BY full_name"
);

$slas = portal_fetch_all(
    $pdo,
    'SELECT id, name, priority, response_hours, resolution_hours FROM sla_policies WHERE is_active = 1 ORDER BY resolution_hours ASC'
);

$key = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['request_key'] ?? '') : bin2hex(random_bytes(16));
$form = [
    'client_id' => (string) ($_GET['client_id'] ?? ''),
    'subject' => '',
    'category' => 'dba',
    'priority' => 'normal',
    'environment' => '',
    'description' => '',
    'assigned_to' => (string) $user['id'],
    'sla_policy_id' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();

    $form['client_id'] = trim((string) ($_POST['client_id'] ?? ''));
    $form['subject'] = trim((string) ($_POST['subject'] ?? ''));
    $form['category'] = trim((string) ($_POST['category'] ?? 'other'));
    $form['priority'] = trim((string) ($_POST['priority'] ?? 'normal'));
    $form['environment'] = trim((string) ($_POST['environment'] ?? ''));
    $form['description'] = trim((string) ($_POST['description'] ?? ''));
    portal_authorize(isset(portal_categories()[$form['category']], portal_priorities()[$form['priority']]));

    $form['assigned_to'] = trim((string) ($_POST['assigned_to'] ?? ''));
    $form['sla_policy_id'] = trim((string) ($_POST['sla_policy_id'] ?? ''));

    portal_begin_ticket_write($pdo, $user);
    $client = portal_fetch_one(
        $pdo,
        "SELECT id, company_name, full_name, email FROM users WHERE id = :id AND account_type = 'client' AND is_active = 1 LIMIT 1 FOR UPDATE",
        ['id' => (int) $form['client_id']]
    );

    if ($client === null) {
        portal_flash('error', 'Selecione um cliente válido para abrir o chamado.');
    } elseif ($form['subject'] === '' || $form['description'] === '') {
        portal_flash('error', 'Informe o assunto e a descrição do chamado.');
    } elseif (!isset(portal_categories()[$form['category']])) {
        portal_flash('error', 'Categoria inválida.');
    } elseif (!isset(portal_priorities()[$form['priority']])) {
        portal_flash('error', 'Prioridade inválida.');
    } else {
        $previous = portal_claim_request($pdo, (int) $user['id'], $key, ['admin_create', $form]);
        if ($previous !== null) {
            $pdo->commit();
            portal_redirect('./ticket.php?id=' . urlencode($previous));
        }
        $sla = null;
        if ($form['sla_policy_id'] !== '') {
            $sla = portal_fetch_one($pdo, 'SELECT * FROM sla_policies WHERE id = :id AND is_active = 1 LIMIT 1', ['id' => (int) $form['sla_policy_id']]);
        }
        if ($sla === null) {
            $sla = portal_fetch_one(
                $pdo,
                'SELECT * FROM sla_policies WHERE priority = :priority AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1',
                ['priority' => $form['priority']]
            );
        }

        $now = date('Y-m-d H:i:s');
        $dueAt = $sla !== null ? portal_due_at($now, (int) $sla['resolution_hours']) : null;
        $assignedTo = $form['assigned_to'] === '' ? null : (int) $form['assigned_to'];
        portal_authorize(portal_valid_assignee($pdo, $assignedTo));
        $publicId = portal_public_id();

        portal_execute(
            $pdo,
            'INSERT INTO tickets
                (public_id, user_id, assigned_to, assigned_at, subject, category, priority, status, environment, description,
                 sla_policy_id, sla_due_at, created_at, updated_at)
             VALUES
                (:public_id, :user_id, :assigned_to, :assigned_at, :subject, :category, :priority, :status, :environment, :description,
                 :sla_policy_id, :sla_due_at, :created_at, :updated_at)',
            [
                'public_id' => $publicId,
                'user_id' => (int) $client['id'],
                'assigned_to' => $assignedTo,
                'assigned_at' => $assignedTo !== null ? $now : null,
                'subject' => mb_substr($form['subject'], 0, 190),
                'category' => $form['category'],
                'priority' => $form['priority'],
                'status' => 'open',
                'environment' => $form['environment'] !== '' ? mb_substr($form['environment'], 0, 190) : null,
                'description' => $form['description'],
                'sla_policy_id' => $sla !== null ? (int) $sla['id'] : null,
                'sla_due_at' => $dueAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        $ticketId = (int) $pdo->lastInsertId();
        portal_log_ticket_activity($pdo, $ticketId, (int) $user['id'], 'created', 'Chamado aberto pelo time de atendimento.');

        portal_finish_request($pdo, (int) $user['id'], $key, $publicId);
        try {
            portal_send_mail(
                $config['mail'],
                (string) $client['email'],
                '[Portal Slax] Chamado ' . $publicId . ' aberto',
                implode(PHP_EOL, [
                    'Olá, ' . $client['full_name'] . '!',
                    '',
                    'Um chamado foi aberto para a sua empresa pela equipe SLAX.',
                    '',
                    'Chamado: ' . $publicId,
                    'Assunto: ' . $form['subject'],
                    'Prioridade: ' . (portal_priorities()[$form['priority']] ?? $form['priority']),
                    'Prazo de SLA: ' . ($dueAt !== null ? portal_format_datetime($dueAt) : 'a definir'),
                    '',
                    'Acesse o portal para acompanhar o atendimento e responder ao time.',
                ])
            );
        } catch (Throwable) {
            // O envio de email é complementar.
        }

        portal_flash('success', 'Chamado ' . $publicId . ' aberto com sucesso.');
        portal_redirect('./ticket.php?id=' . urlencode($publicId));
    }
    $pdo->rollBack();
}

portal_render_start('Abrir chamado', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/new-ticket.php',
    'breadcrumb_group' => 'Atendimento',
    'breadcrumb_label' => 'Abrir chamado',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Atendimento</p>
              <h1>Abrir chamado em nome do cliente</h1>
              <p class="portal-muted">Registre a demanda com contexto, responsável e SLA desde o primeiro minuto.</p>
            </div>
            <div class="portal-page-actions">
              <a class="button secondary" href="./tickets.php">Voltar à fila</a>
            </div>
          </div>

          <form class="p-ticket-layout" method="post" action="./new-ticket.php" style="grid-template-columns:minmax(0,1fr) 330px">
            <?= portal_csrf_input() ?>
            <input type="hidden" name="request_key" value="<?= portal_e($key) ?>">

            <div class="p-ticket-main">
              <section class="p-panel">
                <div class="p-panel-head">
                  <div>
                    <h2>Contexto do chamado</h2>
                    <p>Quanto mais contexto, mais rápida a primeira resposta.</p>
                  </div>
                </div>

                <div class="portal-form-inline" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
                  <label class="field" style="grid-column:1/-1">
                    <span>Cliente *</span>
                    <select name="client_id" required>
                      <option value="">Selecione o cliente</option>
                      <?php foreach ($clients as $client): ?>
                        <option value="<?= (int) $client['id'] ?>" <?= (string) $client['id'] === $form['client_id'] ? 'selected' : '' ?>>
                          <?= portal_e($client['company_name']) ?> · <?= portal_e($client['full_name']) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </label>

                  <label class="field" style="grid-column:1/-1">
                    <span>Assunto *</span>
                    <input type="text" name="subject" maxlength="190" value="<?= portal_e($form['subject']) ?>" placeholder="Resumo objetivo do que precisa ser resolvido" required>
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
                    <select name="priority" id="new-ticket-priority">
                      <?php foreach (portal_priorities() as $key => $label): ?>
                        <option value="<?= portal_e($key) ?>" <?= $form['priority'] === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>

                  <label class="field">
                    <span>Responsável</span>
                    <select name="assigned_to">
                      <option value="">Não atribuir agora</option>
                      <?php foreach ($analysts as $analyst): ?>
                        <option value="<?= (int) $analyst['id'] ?>" <?= (string) $analyst['id'] === $form['assigned_to'] ? 'selected' : '' ?>>
                          <?= portal_e($analyst['full_name']) ?> · <?= portal_e(portal_role_label((string) $analyst['role'])) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </label>

                  <label class="field">
                    <span>Política de SLA</span>
                    <select name="sla_policy_id" id="new-ticket-sla">
                      <option value="">Automática pela prioridade</option>
                      <?php foreach ($slas as $sla): ?>
                        <option value="<?= (int) $sla['id'] ?>" data-priority="<?= portal_e($sla['priority']) ?>" <?= $form['sla_policy_id'] === (string) $sla['id'] ? 'selected' : '' ?>>
                          <?= portal_e($sla['name']) ?> · resposta <?= (int) $sla['response_hours'] ?>h · resolução <?= (int) $sla['resolution_hours'] ?>h
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </label>

                  <label class="field" style="grid-column:1/-1">
                    <span>Ambiente / contexto técnico</span>
                    <input type="text" name="environment" maxlength="190" value="<?= portal_e($form['environment']) ?>" placeholder="Ex.: AWS + PostgreSQL + dbt, SQL Server produção, Oracle 19c">
                  </label>

                  <label class="field" style="grid-column:1/-1">
                    <span>Descrição *</span>
                    <textarea name="description" rows="8" placeholder="Descreva o problema, impacto, ambiente, evidências e o que já foi validado." required><?= portal_e($form['description']) ?></textarea>
                  </label>
                </div>

                <div class="portal-page-actions" style="margin-top:14px;justify-content:flex-end">
                  <a class="button secondary" href="./tickets.php">Cancelar</a>
                  <button class="button primary" type="submit">Abrir chamado</button>
                </div>
              </section>
            </div>

            <aside class="p-ticket-side">
              <section class="p-side-card">
                <div class="p-side-card-head"><strong>Como funciona</strong></div>
                <div class="p-props">
                  <div class="p-props-row"><span>1. Registro</span><strong>Chamado criado</strong></div>
                  <div class="p-props-row"><span>2. Primeira resposta</span><strong>Dentro do SLA</strong></div>
                  <div class="p-props-row"><span>3. Acompanhamento</span><strong>Portal + email</strong></div>
                  <div class="p-props-row"><span>4. Encerramento</span><strong>Validação do cliente</strong></div>
                </div>
              </section>

              <section class="p-side-card">
                <div class="p-side-card-head"><strong>Boas práticas</strong></div>
                <p class="portal-muted" style="font-size:.72rem;line-height:1.6">
                  Use um assunto objetivo, informe o ambiente e anexe evidências no primeiro contato. Isso reduz o tempo de diagnóstico e melhora a experiência do cliente.
                </p>
              </section>
            </aside>
          </form>

<script>
(function () {
  var priority = document.getElementById('new-ticket-priority');
  var sla = document.getElementById('new-ticket-sla');
  if (!priority || !sla) return;

  priority.addEventListener('change', function () {
    if (sla.value !== '') return;
    var match = Array.from(sla.options).find(function (option) {
      return option.getAttribute('data-priority') === priority.value;
    });
    if (match) sla.value = match.value;
  });
})();
</script>
<?php portal_render_end(true); ?>
