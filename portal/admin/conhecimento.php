<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();

// Ações que exigem perfil CEO ou Comercial
const CONHECIMENTO_RESTRICTED_ACTIONS = ['save_client', 'delete_client', 'save_access', 'delete_access'];

// ─── Action routing (POST) ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    // Verificação de permissão para ações sensíveis
    if (in_array($action, CONHECIMENTO_RESTRICTED_ACTIONS, true) && !portal_can_register_clients()) {
        portal_flash('error', 'Apenas perfis CEO e Comercial podem cadastrar ou editar clientes e credenciais.');
        portal_redirect('./conhecimento.php');
    }

    // --- Salvar dados cadastrais do cliente -----------------------------------
    if ($action === 'save_client') {
        $clientId   = (int) ($_POST['client_id'] ?? 0);
        $userId     = (int) ($_POST['user_id'] ?? 0) ?: null;
        $company    = trim((string) ($_POST['company_name'] ?? ''));
        $trading    = trim((string) ($_POST['trading_name'] ?? ''));
        $cnpj       = trim((string) ($_POST['cnpj'] ?? ''));
        $segment    = trim((string) ($_POST['segment'] ?? ''));
        $contactName  = trim((string) ($_POST['contact_name'] ?? ''));
        $contactEmail = trim((string) ($_POST['contact_email'] ?? ''));
        $contactPhone = trim((string) ($_POST['contact_phone'] ?? ''));
        $techName     = trim((string) ($_POST['tech_contact_name'] ?? ''));
        $techEmail    = trim((string) ($_POST['tech_contact_email'] ?? ''));
        $techPhone    = trim((string) ($_POST['tech_contact_phone'] ?? ''));
        $address      = trim((string) ($_POST['address'] ?? ''));
        $genNotes     = trim((string) ($_POST['general_notes'] ?? ''));

        if ($company === '') {
            portal_flash('error', 'O nome da empresa é obrigatório.');
            portal_redirect('./conhecimento.php' . ($clientId > 0 ? '?client=' . $clientId : ''));
        }

        if ($clientId > 0) {
            portal_execute($pdo,
                'UPDATE knowledge_clients SET
                    user_id            = :user_id,
                    company_name       = :company_name,
                    trading_name       = :trading_name,
                    cnpj               = :cnpj,
                    segment            = :segment,
                    contact_name       = :contact_name,
                    contact_email      = :contact_email,
                    contact_phone      = :contact_phone,
                    tech_contact_name  = :tech_contact_name,
                    tech_contact_email = :tech_contact_email,
                    tech_contact_phone = :tech_contact_phone,
                    address            = :address,
                    general_notes      = :general_notes,
                    updated_at         = NOW()
                 WHERE id = :id',
                [
                    'id'               => $clientId,
                    'user_id'          => $userId,
                    'company_name'     => $company,
                    'trading_name'     => $trading ?: null,
                    'cnpj'             => $cnpj    ?: null,
                    'segment'          => $segment ?: null,
                    'contact_name'     => $contactName  ?: null,
                    'contact_email'    => $contactEmail ?: null,
                    'contact_phone'    => $contactPhone ?: null,
                    'tech_contact_name'  => $techName  ?: null,
                    'tech_contact_email' => $techEmail ?: null,
                    'tech_contact_phone' => $techPhone ?: null,
                    'address'          => $address   ?: null,
                    'general_notes'    => $genNotes  ?: null,
                ]
            );
            portal_flash('success', 'Dados do cliente atualizados.');
        } else {
            portal_execute($pdo,
                'INSERT INTO knowledge_clients
                 (user_id, company_name, trading_name, cnpj, segment,
                  contact_name, contact_email, contact_phone,
                  tech_contact_name, tech_contact_email, tech_contact_phone,
                  address, general_notes, created_by, created_at, updated_at)
                 VALUES
                 (:user_id, :company_name, :trading_name, :cnpj, :segment,
                  :contact_name, :contact_email, :contact_phone,
                  :tech_contact_name, :tech_contact_email, :tech_contact_phone,
                  :address, :general_notes, :created_by, NOW(), NOW())',
                [
                    'user_id'          => $userId,
                    'company_name'     => $company,
                    'trading_name'     => $trading ?: null,
                    'cnpj'             => $cnpj    ?: null,
                    'segment'          => $segment ?: null,
                    'contact_name'     => $contactName  ?: null,
                    'contact_email'    => $contactEmail ?: null,
                    'contact_phone'    => $contactPhone ?: null,
                    'tech_contact_name'  => $techName  ?: null,
                    'tech_contact_email' => $techEmail ?: null,
                    'tech_contact_phone' => $techPhone ?: null,
                    'address'          => $address  ?: null,
                    'general_notes'    => $genNotes ?: null,
                    'created_by'       => (int) ($user['id'] ?? 0),
                ]
            );
            $clientId = (int) $pdo->lastInsertId();
            portal_flash('success', 'Cliente adicionado à base de conhecimento.');
        }

        portal_redirect('./conhecimento.php?client=' . $clientId . '&tab=dados');
    }

    // --- Salvar acesso / credencial ------------------------------------------
    if ($action === 'save_access') {
        $clientId  = (int) ($_POST['client_id'] ?? 0);
        $accessId  = (int) ($_POST['access_id'] ?? 0);
        $type      = (string) ($_POST['access_type'] ?? 'other');
        $label     = trim((string) ($_POST['label'] ?? ''));
        $env       = (string) ($_POST['environment'] ?? '');
        $url       = trim((string) ($_POST['url'] ?? ''));
        $username  = trim((string) ($_POST['username'] ?? ''));
        $secret    = trim((string) ($_POST['secret'] ?? ''));
        $mfa       = trim((string) ($_POST['mfa_info'] ?? ''));
        $extra     = trim((string) ($_POST['extra_info'] ?? ''));
        $notes     = trim((string) ($_POST['access_notes'] ?? ''));

        if ($clientId <= 0 || $label === '') {
            portal_flash('error', 'Informe o rótulo do acesso.');
            portal_redirect('./conhecimento.php?client=' . $clientId . '&tab=acessos');
        }

        $encUsername = $username !== '' ? portal_encrypt_secret($username) : null;
        $encSecret   = $secret   !== '' ? portal_encrypt_secret($secret)   : null;
        $encMfa      = $mfa      !== '' ? portal_encrypt_secret($mfa)      : null;

        if ($accessId > 0) {
            // Preserve existing secret if field was left blank (means "não alterar")
            $existing = portal_fetch_one($pdo, 'SELECT * FROM knowledge_accesses WHERE id = :id AND client_id = :cid', ['id' => $accessId, 'cid' => $clientId]);
            if ($existing !== null) {
                if ($username === '') $encUsername = $existing['username'];
                if ($secret   === '') $encSecret   = $existing['secret'];
                if ($mfa      === '') $encMfa      = $existing['mfa_info'];
            }
            portal_execute($pdo,
                'UPDATE knowledge_accesses SET
                    access_type  = :access_type,
                    label        = :label,
                    environment  = :environment,
                    url          = :url,
                    username     = :username,
                    secret       = :secret,
                    mfa_info     = :mfa_info,
                    extra_info   = :extra_info,
                    notes        = :notes,
                    updated_at   = NOW()
                 WHERE id = :id AND client_id = :client_id',
                [
                    'id'          => $accessId,
                    'client_id'   => $clientId,
                    'access_type' => $type,
                    'label'       => $label,
                    'environment' => $env ?: null,
                    'url'         => $url ?: null,
                    'username'    => $encUsername,
                    'secret'      => $encSecret,
                    'mfa_info'    => $encMfa,
                    'extra_info'  => $extra ?: null,
                    'notes'       => $notes ?: null,
                ]
            );
            portal_flash('success', 'Acesso atualizado.');
        } else {
            portal_execute($pdo,
                'INSERT INTO knowledge_accesses
                 (client_id, access_type, label, environment, url, username, secret, mfa_info, extra_info, notes, created_by, created_at, updated_at)
                 VALUES
                 (:client_id, :access_type, :label, :environment, :url, :username, :secret, :mfa_info, :extra_info, :notes, :created_by, NOW(), NOW())',
                [
                    'client_id'   => $clientId,
                    'access_type' => $type,
                    'label'       => $label,
                    'environment' => $env ?: null,
                    'url'         => $url ?: null,
                    'username'    => $encUsername,
                    'secret'      => $encSecret,
                    'mfa_info'    => $encMfa,
                    'extra_info'  => $extra ?: null,
                    'notes'       => $notes ?: null,
                    'created_by'  => (int) ($user['id'] ?? 0),
                ]
            );
            portal_flash('success', 'Acesso adicionado com sucesso.');
        }
        portal_redirect('./conhecimento.php?client=' . $clientId . '&tab=acessos');
    }

    // --- Excluir acesso -------------------------------------------------------
    if ($action === 'delete_access') {
        $clientId = (int) ($_POST['client_id'] ?? 0);
        $accessId = (int) ($_POST['access_id'] ?? 0);
        portal_execute($pdo, 'DELETE FROM knowledge_accesses WHERE id = :id AND client_id = :cid', ['id' => $accessId, 'cid' => $clientId]);
        portal_flash('success', 'Acesso removido.');
        portal_redirect('./conhecimento.php?client=' . $clientId . '&tab=acessos');
    }

    // --- Salvar nota operacional ----------------------------------------------
    if ($action === 'save_note') {
        $clientId = (int) ($_POST['client_id'] ?? 0);
        $noteId   = (int) ($_POST['note_id'] ?? 0);
        $title    = trim((string) ($_POST['note_title'] ?? ''));
        $body     = trim((string) ($_POST['note_body'] ?? ''));

        if ($title === '' || $body === '') {
            portal_flash('error', 'Preencha o título e o conteúdo da nota.');
            portal_redirect('./conhecimento.php?client=' . $clientId . '&tab=notas');
        }

        if ($noteId > 0) {
            portal_execute($pdo,
                'UPDATE knowledge_notes SET title = :title, body = :body, updated_at = NOW()
                 WHERE id = :id AND client_id = :cid',
                ['id' => $noteId, 'cid' => $clientId, 'title' => $title, 'body' => $body]
            );
            portal_flash('success', 'Nota atualizada.');
        } else {
            portal_execute($pdo,
                'INSERT INTO knowledge_notes (client_id, title, body, author_id, created_at, updated_at)
                 VALUES (:client_id, :title, :body, :author_id, NOW(), NOW())',
                ['client_id' => $clientId, 'title' => $title, 'body' => $body, 'author_id' => (int) ($user['id'] ?? 0)]
            );
            portal_flash('success', 'Nota adicionada.');
        }
        portal_redirect('./conhecimento.php?client=' . $clientId . '&tab=notas');
    }

    // --- Excluir nota ---------------------------------------------------------
    if ($action === 'delete_note') {
        $clientId = (int) ($_POST['client_id'] ?? 0);
        $noteId   = (int) ($_POST['note_id'] ?? 0);
        portal_execute($pdo, 'DELETE FROM knowledge_notes WHERE id = :id AND client_id = :cid', ['id' => $noteId, 'cid' => $clientId]);
        portal_flash('success', 'Nota removida.');
        portal_redirect('./conhecimento.php?client=' . $clientId . '&tab=notas');
    }

    portal_redirect('./conhecimento.php');
}

// ─── GET: parâmetros de rota ──────────────────────────────────────────────────
$clientId    = (int) ($_GET['client'] ?? 0);
$activeTab   = (string) ($_GET['tab']    ?? 'dados');
$editAccess  = (int) ($_GET['edit_access'] ?? 0);
$editNote    = (int) ($_GET['edit_note']   ?? 0);
$newClient   = isset($_GET['new']);
$search      = trim((string) ($_GET['q'] ?? ''));
$kbPage      = max(1, (int) ($_GET['page'] ?? 1));
$kbPerPage   = 25;

// ─── Dados para a visão de detalhe do cliente ─────────────────────────────────
$kbClient  = null;
$accesses  = [];
$notes     = [];
$editingAccess = null;
$editingNote   = null;

if ($clientId > 0) {
    $kbClient = portal_fetch_one($pdo,
        'SELECT kc.*, u.full_name AS portal_full_name, u.email AS portal_email
         FROM knowledge_clients kc
         LEFT JOIN users u ON u.id = kc.user_id
         WHERE kc.id = :id',
        ['id' => $clientId]
    );

    if ($kbClient === null) {
        portal_flash('error', 'Cliente não encontrado na base de conhecimento.');
        portal_redirect('./conhecimento.php');
    }

    $accesses = portal_fetch_all($pdo,
        'SELECT * FROM knowledge_accesses WHERE client_id = :cid ORDER BY access_type, label',
        ['cid' => $clientId]
    );

    $notes = portal_fetch_all($pdo,
        'SELECT kn.*, u.full_name AS author_name
         FROM knowledge_notes kn
         LEFT JOIN users u ON u.id = kn.author_id
         WHERE kn.client_id = :cid
         ORDER BY kn.created_at DESC',
        ['cid' => $clientId]
    );

    if ($editAccess > 0) {
        $editingAccess = portal_fetch_one($pdo, 'SELECT * FROM knowledge_accesses WHERE id = :id AND client_id = :cid', ['id' => $editAccess, 'cid' => $clientId]);
    }

    if ($editNote > 0) {
        $editingNote = portal_fetch_one($pdo, 'SELECT * FROM knowledge_notes WHERE id = :id AND client_id = :cid', ['id' => $editNote, 'cid' => $clientId]);
    }
}

// ─── Listagem de clientes KB ──────────────────────────────────────────────────
$listSql    = 'SELECT kc.id, kc.company_name, kc.trading_name, kc.segment, kc.contact_name, kc.contact_email,
                      kc.updated_at,
                      (SELECT COUNT(*) FROM knowledge_accesses ka WHERE ka.client_id = kc.id) AS access_count,
                      (SELECT COUNT(*) FROM knowledge_notes    kn WHERE kn.client_id = kc.id) AS note_count
               FROM knowledge_clients kc WHERE 1=1';
$listParams = [];

if ($search !== '') {
    $listSql   .= ' AND (kc.company_name LIKE :q1 OR kc.trading_name LIKE :q2 OR kc.contact_name LIKE :q3 OR kc.contact_email LIKE :q4)';
    $listParams['q1'] = '%' . $search . '%';
    $listParams['q2'] = '%' . $search . '%';
    $listParams['q3'] = '%' . $search . '%';
    $listParams['q4'] = '%' . $search . '%';
}

$listSql   .= ' ORDER BY kc.company_name ASC';

// ── Contagem total (para paginação) ───────────────────────────────────────────
$kbCountSql    = preg_replace('/^SELECT .+? FROM knowledge_clients kc/s', 'SELECT COUNT(*) AS total FROM knowledge_clients kc', $listSql);
$kbTotal       = (int) (portal_fetch_all($pdo, $kbCountSql, $listParams)[0]['total'] ?? 0);
$kbTotalPages  = max(1, (int) ceil($kbTotal / $kbPerPage));
$kbPage        = min($kbPage, $kbTotalPages);
$kbOffset      = ($kbPage - 1) * $kbPerPage;
$kbPageFirst   = $kbTotal > 0 ? $kbOffset + 1 : 0;
$kbPageLast    = min($kbOffset + $kbPerPage, $kbTotal);

$listSql      .= ' LIMIT :kb_limit OFFSET :kb_offset';
$listParams['kb_limit']  = $kbPerPage;
$listParams['kb_offset'] = $kbOffset;

$kbClients  = portal_fetch_all($pdo, $listSql, $listParams);
$kbGlobalMetrics = portal_fetch_one(
    $pdo,
    'SELECT
        (SELECT COUNT(*) FROM knowledge_accesses) AS total_accesses,
        (SELECT COUNT(*) FROM knowledge_notes) AS total_notes'
) ?? ['total_accesses' => 0, 'total_notes' => 0];

$portalUsers = portal_fetch_all($pdo, 'SELECT id, full_name, company_name FROM users WHERE account_type = "client" AND is_active = 1 ORDER BY company_name, full_name');

$accessTypes = portal_knowledge_access_types();
$envLabels   = [
    'production'  => 'Produção',
    'staging'     => 'Homologação',
    'development' => 'Desenvolvimento',
    'other'       => 'Outro',
];

$encryptionOk = portal_knowledge_secret_configured();
$hasUnreadableSecrets = false;

foreach ($accesses as $accessRow) {
    if (
        portal_secret_unreadable($accessRow['username'] ?? '') ||
        portal_secret_unreadable($accessRow['secret'] ?? '') ||
        portal_secret_unreadable($accessRow['mfa_info'] ?? '')
    ) {
        $hasUnreadableSecrets = true;
        break;
    }
}

// ─── Render ───────────────────────────────────────────────────────────────────
portal_render_start('Gestão do Conhecimento', [
    'app_shell'   => true,
    'site_root'   => '../..',
    'portal_root' => '..',
    'active'      => '../admin/conhecimento.php',
    'user'        => $user,
]);
?>

<?php if (!$encryptionOk): ?>
<div class="portal-alert portal-alert-error" style="margin-bottom:18px">
    <strong>Atenção:</strong> A chave de criptografia ainda não foi configurada.
    Edite <code>portal/inc/config.php</code> e defina <code>knowledge_secret</code>
    (ou a variável de ambiente <code>SLAX_KNOWLEDGE_SECRET</code>) antes de salvar credenciais.
</div>
<?php endif; ?>

<?php if ($kbClient !== null): ?>
<!-- ═══════════════════════ VISÃO DETALHE DO CLIENTE ══════════════════════════ -->

<div class="portal-page-head">
  <div>
    <p class="eyebrow">
      <a href="./conhecimento.php" style="color:inherit;text-decoration:none">Gestão do Conhecimento</a>
      &rsaquo; <?= portal_e($kbClient['company_name']) ?>
    </p>
    <h1><?= portal_e($kbClient['company_name']) ?></h1>
    <?php if ($kbClient['trading_name']): ?>
      <p class="portal-muted"><?= portal_e($kbClient['trading_name']) ?><?= $kbClient['segment'] ? ' · ' . portal_e($kbClient['segment']) : '' ?></p>
    <?php endif; ?>
  </div>
  <div class="portal-page-actions">
    <a class="button secondary" href="./conhecimento.php">← Voltar</a>
  </div>
</div>

<!-- Tabs de navegação -------------------------------------------------------->
<nav class="portal-tabs-bar" role="tablist">
  <?php foreach (['dados' => 'Dados cadastrais', 'acessos' => 'Acessos & Credenciais', 'notas' => 'Notas operacionais'] as $tab => $tabLabel): ?>
    <a class="portal-tab-btn <?= $activeTab === $tab ? 'is-active' : '' ?>"
       href="./conhecimento.php?client=<?= $clientId ?>&tab=<?= $tab ?>"
       role="tab" aria-selected="<?= $activeTab === $tab ? 'true' : 'false' ?>">
       <?= portal_e($tabLabel) ?>
       <?php if ($tab === 'acessos' && count($accesses) > 0): ?>
         <span class="portal-tab-count"><?= count($accesses) ?></span>
       <?php endif; ?>
       <?php if ($tab === 'notas' && count($notes) > 0): ?>
         <span class="portal-tab-count"><?= count($notes) ?></span>
       <?php endif; ?>
    </a>
  <?php endforeach; ?>
</nav>

<!-- ─────────────────── TAB: DADOS CADASTRAIS ───────────────────────────────>
<?php if ($activeTab === 'dados'): ?>
<div class="portal-two-column">
  <section class="portal-section-card">
    <div class="portal-section-head">
      <div>
        <h2>Dados do cliente</h2>
        <p>Informações cadastrais, contatos e vínculo com portal.</p>
      </div>
    </div>

    <form class="portal-form-card portal-form-inline" method="post" action="./conhecimento.php">
      <?= portal_csrf_input() ?>
      <input type="hidden" name="action" value="save_client">
      <input type="hidden" name="client_id" value="<?= $clientId ?>">

      <label class="field">
        <span>Empresa (razão social) *</span>
        <input type="text" name="company_name" value="<?= portal_e($kbClient['company_name']) ?>" required>
      </label>
      <label class="field">
        <span>Nome fantasia</span>
        <input type="text" name="trading_name" value="<?= portal_e($kbClient['trading_name'] ?? '') ?>">
      </label>
      <div class="portal-form-row">
        <label class="field">
          <span>CNPJ</span>
          <input type="text" name="cnpj" value="<?= portal_e($kbClient['cnpj'] ?? '') ?>" placeholder="00.000.000/0000-00">
        </label>
        <label class="field">
          <span>Segmento</span>
          <input type="text" name="segment" value="<?= portal_e($kbClient['segment'] ?? '') ?>" placeholder="Ex: Varejo, Financeiro…">
        </label>
      </div>

      <hr class="portal-divider">
      <p class="portal-field-group-label">Contato comercial</p>

      <label class="field">
        <span>Nome</span>
        <input type="text" name="contact_name" value="<?= portal_e($kbClient['contact_name'] ?? '') ?>">
      </label>
      <div class="portal-form-row">
        <label class="field">
          <span>Email</span>
          <input type="email" name="contact_email" value="<?= portal_e($kbClient['contact_email'] ?? '') ?>">
        </label>
        <label class="field">
          <span>Telefone</span>
          <input type="text" name="contact_phone" value="<?= portal_e($kbClient['contact_phone'] ?? '') ?>">
        </label>
      </div>

      <hr class="portal-divider">
      <p class="portal-field-group-label">Contato técnico</p>

      <label class="field">
        <span>Nome</span>
        <input type="text" name="tech_contact_name" value="<?= portal_e($kbClient['tech_contact_name'] ?? '') ?>">
      </label>
      <div class="portal-form-row">
        <label class="field">
          <span>Email</span>
          <input type="email" name="tech_contact_email" value="<?= portal_e($kbClient['tech_contact_email'] ?? '') ?>">
        </label>
        <label class="field">
          <span>Telefone</span>
          <input type="text" name="tech_contact_phone" value="<?= portal_e($kbClient['tech_contact_phone'] ?? '') ?>">
        </label>
      </div>

      <hr class="portal-divider">

      <label class="field">
        <span>Endereço</span>
        <input type="text" name="address" value="<?= portal_e($kbClient['address'] ?? '') ?>">
      </label>

      <label class="field">
        <span>Vínculo com usuário do portal</span>
        <select name="user_id">
          <option value="">— Nenhum vínculo —</option>
          <?php foreach ($portalUsers as $pu): ?>
            <option value="<?= portal_e((string) $pu['id']) ?>" <?= (int) ($kbClient['user_id'] ?? 0) === (int) $pu['id'] ? 'selected' : '' ?>>
              <?= portal_e($pu['company_name'] . ' — ' . $pu['full_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label class="field">
        <span>Observações gerais</span>
        <textarea name="general_notes" rows="4"><?= portal_e($kbClient['general_notes'] ?? '') ?></textarea>
      </label>

      <div class="portal-form-actions">
        <button class="button primary" type="submit">Salvar dados cadastrais</button>
      </div>
    </form>
  </section>

  <section class="portal-section-card">
    <div class="portal-section-head">
      <div>
        <h2>Resumo do cliente</h2>
        <p>Visão rápida dos dados atuais na base.</p>
      </div>
    </div>

    <div class="portal-meta-grid">
      <div><span>Empresa</span><strong><?= portal_e($kbClient['company_name']) ?></strong></div>
      <?php if ($kbClient['cnpj']): ?>
      <div><span>CNPJ</span><strong><?= portal_e($kbClient['cnpj']) ?></strong></div>
      <?php endif; ?>
      <?php if ($kbClient['segment']): ?>
      <div><span>Segmento</span><strong><?= portal_e($kbClient['segment']) ?></strong></div>
      <?php endif; ?>
      <?php if ($kbClient['contact_email']): ?>
      <div><span>Contato comercial</span><strong><?= portal_e($kbClient['contact_name'] ?? '') ?></strong><small><?= portal_e($kbClient['contact_email']) ?></small></div>
      <?php endif; ?>
      <?php if ($kbClient['tech_contact_email']): ?>
      <div><span>Contato técnico</span><strong><?= portal_e($kbClient['tech_contact_name'] ?? '') ?></strong><small><?= portal_e($kbClient['tech_contact_email']) ?></small></div>
      <?php endif; ?>
      <?php if ($kbClient['portal_email']): ?>
      <div><span>Acesso portal</span><strong><?= portal_e($kbClient['portal_full_name'] ?? '') ?></strong><small><?= portal_e($kbClient['portal_email']) ?></small></div>
      <?php endif; ?>
      <div><span>Acessos cadastrados</span><strong><?= count($accesses) ?></strong></div>
      <div><span>Notas operacionais</span><strong><?= count($notes) ?></strong></div>
      <div><span>Atualizado em</span><strong><?= portal_e(portal_format_datetime($kbClient['updated_at'])) ?></strong></div>
    </div>

    <?php if ($kbClient['general_notes']): ?>
    <div style="margin-top:18px">
      <p class="portal-field-group-label">Observações gerais</p>
      <div class="portal-note-body"><?= nl2br(portal_e($kbClient['general_notes'])) ?></div>
    </div>
    <?php endif; ?>
  </section>
</div>
<?php endif; ?>

<!-- ─────────────────── TAB: ACESSOS & CREDENCIAIS ──────────────────────────>
<?php if ($activeTab === 'acessos'): ?>

<?php if (!$encryptionOk): ?>
  <div class="portal-alert portal-alert-error" style="margin-bottom:16px">
    Configure a chave de criptografia antes de adicionar credenciais.
  </div>
<?php endif; ?>

<?php if ($encryptionOk && $hasUnreadableSecrets): ?>
  <div class="portal-alert portal-alert-warning" style="margin-bottom:16px">
    <strong>Algumas credenciais não puderam ser exibidas.</strong>
    Os registros existem, mas parecem ter sido criptografados com outra chave.
    Revise o valor de <code>knowledge_secret</code> em <code>portal/inc/config.php</code> antes de editar esses acessos.
  </div>
<?php endif; ?>

<div class="portal-two-column">
  <?php if (portal_can_register_clients()): ?>
  <section class="portal-section-card">
    <div class="portal-section-head">
      <div>
        <h2><?= $editingAccess ? 'Editar acesso' : 'Novo acesso' ?></h2>
        <p>Usuário e senha ficam criptografados no banco com AES-256-CBC.</p>
      </div>
    </div>

    <form class="portal-form-card portal-form-inline" method="post" action="./conhecimento.php">
      <?= portal_csrf_input() ?>
      <input type="hidden" name="action"    value="save_access">
      <input type="hidden" name="client_id" value="<?= $clientId ?>">
      <input type="hidden" name="access_id" value="<?= portal_e((string) ($editingAccess['id'] ?? 0)) ?>">

      <div class="portal-form-row">
        <label class="field">
          <span>Tipo *</span>
          <select name="access_type">
            <?php foreach ($accessTypes as $k => $v): ?>
              <option value="<?= portal_e($k) ?>" <?= ($editingAccess['access_type'] ?? 'cloud') === $k ? 'selected' : '' ?>><?= portal_e($v) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="field">
          <span>Ambiente</span>
          <select name="environment">
            <option value="">— Não informado —</option>
            <?php foreach ($envLabels as $k => $v): ?>
              <option value="<?= portal_e($k) ?>" <?= ($editingAccess['environment'] ?? '') === $k ? 'selected' : '' ?>><?= portal_e($v) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>

      <label class="field">
        <span>Rótulo / descrição *</span>
        <input type="text" name="label" value="<?= portal_e($editingAccess['label'] ?? '') ?>" placeholder="Ex: AWS Produção, VPN Matriz, PostgreSQL RDS…" required>
      </label>

      <label class="field">
        <span>URL / endpoint / host</span>
        <input type="text" name="url" value="<?= portal_e($editingAccess['url'] ?? '') ?>" placeholder="https://… ou hostname:porta">
      </label>

      <label class="field">
        <span>Usuário / login <?= $editingAccess ? '(deixe em branco para não alterar)' : '' ?></span>
        <input type="text" name="username" value="" autocomplete="off" placeholder="<?= $editingAccess ? '••••••' : 'usuario@dominio ou login' ?>">
      </label>

      <label class="field">
        <span>Senha / token / chave <?= $editingAccess ? '(deixe em branco para não alterar)' : '' ?></span>
        <input type="password" name="secret" value="" autocomplete="new-password" placeholder="<?= $editingAccess ? '••••••••' : 'Senha ou token de acesso' ?>">
      </label>

      <label class="field">
        <span>MFA / TOTP secret <?= $editingAccess ? '(deixe em branco para não alterar)' : '' ?></span>
        <input type="password" name="mfa_info" value="" autocomplete="new-password" placeholder="<?= $editingAccess ? '••••••••' : 'Seed TOTP ou instruções de MFA' ?>">
      </label>

      <label class="field">
        <span>Informações extras (não-sensíveis)</span>
        <input type="text" name="extra_info" value="<?= portal_e($editingAccess['extra_info'] ?? '') ?>" placeholder="Porta, região AWS, schema, projeto…">
      </label>

      <label class="field">
        <span>Notas sobre este acesso</span>
        <textarea name="access_notes" rows="3" placeholder="Procedimentos, restrições, janela de manutenção…"><?= portal_e($editingAccess['notes'] ?? '') ?></textarea>
      </label>

      <div class="portal-form-actions">
        <button class="button primary" type="submit"><?= $editingAccess ? 'Salvar alterações' : 'Adicionar acesso' ?></button>
        <?php if ($editingAccess): ?>
          <a class="button secondary" href="./conhecimento.php?client=<?= $clientId ?>&tab=acessos">Cancelar</a>
        <?php endif; ?>
      </div>
    </form>
  </section>
  <?php else: ?>
  <section class="portal-section-card">
    <div class="portal-section-head"><div><h2>Acessos</h2><p>Visualização de credenciais.</p></div></div>
    <div class="portal-alert portal-alert-info" style="margin:0">
      <strong>Acesso restrito.</strong> O cadastro e edição de credenciais é exclusivo dos perfis CEO e Comercial.
    </div>
  </section>
  <?php endif; ?>

  <section class="portal-section-card">
    <div class="portal-section-head">
      <div>
        <h2>Acessos cadastrados</h2>
        <p><?= count($accesses) ?> registro(s). Clique em Revelar para ver a credencial.</p>
      </div>
    </div>

    <?php if ($accesses === []): ?>
      <p class="portal-muted" style="padding:16px 0">Nenhum acesso cadastrado ainda.</p>
    <?php endif; ?>

    <?php foreach ($accesses as $acc): ?>
      <?php
        $decUser   = portal_decrypt_secret($acc['username']  ?? '');
        $decSecret = portal_decrypt_secret($acc['secret']    ?? '');
        $decMfa    = portal_decrypt_secret($acc['mfa_info']  ?? '');
        $userUnreadable   = portal_secret_unreadable($acc['username'] ?? '');
        $secretUnreadable = portal_secret_unreadable($acc['secret'] ?? '');
        $mfaUnreadable    = portal_secret_unreadable($acc['mfa_info'] ?? '');
        $envLabel  = $envLabels[$acc['environment'] ?? ''] ?? '';
        $typeLabel = $accessTypes[$acc['access_type'] ?? ''] ?? $acc['access_type'];
      ?>
      <div class="portal-access-card">
        <div class="portal-access-card-head">
          <div>
            <span class="portal-badge status-<?= portal_e((string) ($acc['access_type'] ?? 'other')) ?> portal-badge-access"><?= portal_e($typeLabel) ?></span>
            <?php if ($envLabel): ?><span class="portal-badge portal-badge-env"><?= portal_e($envLabel) ?></span><?php endif; ?>
            <strong><?= portal_e($acc['label']) ?></strong>
          </div>
          <div class="portal-access-card-actions">
            <?php if (portal_can_register_clients()): ?>
              <a class="button tertiary" href="./conhecimento.php?client=<?= $clientId ?>&tab=acessos&edit_access=<?= (int) $acc['id'] ?>">Editar</a>
              <form method="post" action="./conhecimento.php" style="display:inline" onsubmit="return confirm('Remover este acesso?')">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="delete_access">
                <input type="hidden" name="client_id" value="<?= $clientId ?>">
                <input type="hidden" name="access_id" value="<?= (int) $acc['id'] ?>">
                <button class="button tertiary is-danger" type="submit">Remover</button>
              </form>
            <?php endif; ?>
          </div>
        </div>

        <?php if ($userUnreadable || $secretUnreadable || $mfaUnreadable): ?>
          <div class="portal-alert portal-alert-warning" style="margin:0 0 14px">
            Este acesso possui dados criptografados que não puderam ser lidos com a chave atual.
          </div>
        <?php endif; ?>

        <?php if ($acc['url']): ?>
          <div class="portal-access-row">
            <span>URL / Host</span>
            <code><?= portal_e($acc['url']) ?></code>
          </div>
        <?php endif; ?>

        <?php if ($decUser !== ''): ?>
          <div class="portal-access-row">
            <span>Usuário</span>
            <div class="portal-secret-field">
              <span class="portal-secret-mask">••••••••</span>
              <code class="portal-secret-value" hidden><?= portal_e($decUser) ?></code>
              <button class="portal-secret-toggle button tertiary" type="button" data-reveal-label="Revelar" data-hide-label="Ocultar">Revelar</button>
              <button class="portal-copy-btn button tertiary" type="button" data-copy="<?= portal_e($decUser) ?>" title="Copiar">Copiar</button>
            </div>
          </div>
        <?php elseif ($userUnreadable): ?>
          <div class="portal-access-row">
            <span>Usuário</span>
            <span class="portal-muted">Indisponível com a chave atual</span>
          </div>
        <?php endif; ?>

        <?php if ($decSecret !== ''): ?>
          <div class="portal-access-row">
            <span>Senha / Token</span>
            <div class="portal-secret-field">
              <span class="portal-secret-mask">••••••••</span>
              <code class="portal-secret-value" hidden><?= portal_e($decSecret) ?></code>
              <button class="portal-secret-toggle button tertiary" type="button" data-reveal-label="Revelar" data-hide-label="Ocultar">Revelar</button>
              <button class="portal-copy-btn button tertiary" type="button" data-copy="<?= portal_e($decSecret) ?>" title="Copiar">Copiar</button>
            </div>
          </div>
        <?php elseif ($secretUnreadable): ?>
          <div class="portal-access-row">
            <span>Senha / Token</span>
            <span class="portal-muted">Indisponível com a chave atual</span>
          </div>
        <?php endif; ?>

        <?php if ($decMfa !== ''): ?>
          <div class="portal-access-row">
            <span>MFA / TOTP</span>
            <div class="portal-secret-field">
              <span class="portal-secret-mask">••••••••</span>
              <code class="portal-secret-value" hidden><?= portal_e($decMfa) ?></code>
              <button class="portal-secret-toggle button tertiary" type="button" data-reveal-label="Revelar" data-hide-label="Ocultar">Revelar</button>
            </div>
          </div>
        <?php elseif ($mfaUnreadable): ?>
          <div class="portal-access-row">
            <span>MFA / TOTP</span>
            <span class="portal-muted">Indisponível com a chave atual</span>
          </div>
        <?php endif; ?>

        <?php if ($acc['extra_info']): ?>
          <div class="portal-access-row"><span>Extras</span><span><?= portal_e($acc['extra_info']) ?></span></div>
        <?php endif; ?>

        <?php if ($acc['notes']): ?>
          <div class="portal-access-row portal-access-row--notes"><span>Notas</span><span><?= nl2br(portal_e($acc['notes'])) ?></span></div>
        <?php endif; ?>

        <div class="portal-access-row portal-access-row--meta">
          <span>Adicionado em</span>
          <span><?= portal_e(portal_format_datetime($acc['created_at'])) ?></span>
        </div>
      </div>
    <?php endforeach; ?>
  </section>
</div>
<?php endif; ?>

<!-- ─────────────────── TAB: NOTAS OPERACIONAIS ──────────────────────────────>
<?php if ($activeTab === 'notas'): ?>
<div class="portal-two-column">
  <section class="portal-section-card">
    <div class="portal-section-head">
      <div>
        <h2><?= $editingNote ? 'Editar nota' : 'Nova nota' ?></h2>
        <p>Documentos de procedimento, topologias, runbooks e contexto técnico.</p>
      </div>
    </div>

    <form class="portal-form-card portal-form-inline" method="post" action="./conhecimento.php">
      <?= portal_csrf_input() ?>
      <input type="hidden" name="action"    value="save_note">
      <input type="hidden" name="client_id" value="<?= $clientId ?>">
      <input type="hidden" name="note_id"   value="<?= portal_e((string) ($editingNote['id'] ?? 0)) ?>">

      <label class="field">
        <span>Título *</span>
        <input type="text" name="note_title" value="<?= portal_e($editingNote['title'] ?? '') ?>" required placeholder="Ex: Topologia do ambiente, Runbook de failover…">
      </label>
      <label class="field">
        <span>Conteúdo *</span>
        <textarea name="note_body" rows="10" required placeholder="Descreva o procedimento, topologia ou contexto técnico aqui."><?= portal_e($editingNote['body'] ?? '') ?></textarea>
      </label>

      <div class="portal-form-actions">
        <button class="button primary" type="submit"><?= $editingNote ? 'Salvar nota' : 'Adicionar nota' ?></button>
        <?php if ($editingNote): ?>
          <a class="button secondary" href="./conhecimento.php?client=<?= $clientId ?>&tab=notas">Cancelar</a>
        <?php endif; ?>
      </div>
    </form>
  </section>

  <section class="portal-section-card">
    <div class="portal-section-head">
      <div>
        <h2>Notas cadastradas</h2>
        <p><?= count($notes) ?> nota(s) para este cliente.</p>
      </div>
    </div>

    <?php if ($notes === []): ?>
      <p class="portal-muted" style="padding:16px 0">Nenhuma nota adicionada ainda.</p>
    <?php endif; ?>

    <?php foreach ($notes as $note): ?>
      <div class="portal-note-card">
        <div class="portal-note-head">
          <strong><?= portal_e($note['title']) ?></strong>
          <div class="portal-access-card-actions">
            <a class="button tertiary" href="./conhecimento.php?client=<?= $clientId ?>&tab=notas&edit_note=<?= (int) $note['id'] ?>">Editar</a>
            <form method="post" action="./conhecimento.php" style="display:inline" onsubmit="return confirm('Remover esta nota?')">
              <?= portal_csrf_input() ?>
              <input type="hidden" name="action"    value="delete_note">
              <input type="hidden" name="client_id" value="<?= $clientId ?>">
              <input type="hidden" name="note_id"   value="<?= (int) $note['id'] ?>">
              <button class="button tertiary is-danger" type="submit">Remover</button>
            </form>
          </div>
        </div>
        <div class="portal-note-body"><?= nl2br(portal_e($note['body'])) ?></div>
        <div class="portal-note-meta">
          <?= portal_e($note['author_name'] ?? 'Slax') ?> · <?= portal_e(portal_format_datetime($note['created_at'])) ?>
        </div>
      </div>
    <?php endforeach; ?>
  </section>
</div>
<?php endif; ?>

<?php else: ?>
<!-- ═══════════════════════ LISTAGEM DE CLIENTES KB ═══════════════════════════ -->

<div class="portal-page-head">
  <div>
    <p class="eyebrow">Operações &rsaquo; Conhecimento</p>
    <h1>Gestão do Conhecimento</h1>
    <p class="portal-muted">Base de dados cadastrais, ambientes e credenciais de acesso dos clientes Slax.</p>
  </div>
  <div class="portal-page-actions">
    <?php if (portal_can_register_clients()): ?>
      <a class="button primary" href="./conhecimento.php?new">+ Novo cliente</a>
    <?php endif; ?>
  </div>
</div>

<div class="portal-queue-summary">
  <article class="portal-kpi-card">
    <span>Clientes na base</span>
    <strong><?= $kbTotal ?></strong>
    <small>Registros na base de conhecimento.</small>
  </article>
  <article class="portal-kpi-card">
    <span>Total de acessos</span>
    <strong><?= (int) ($kbGlobalMetrics['total_accesses'] ?? 0) ?></strong>
    <small>Credenciais cadastradas (criptografadas).</small>
  </article>
  <article class="portal-kpi-card">
    <span>Notas operacionais</span>
    <strong><?= (int) ($kbGlobalMetrics['total_notes'] ?? 0) ?></strong>
    <small>Runbooks, topologias e procedimentos.</small>
  </article>
  <article class="portal-kpi-card <?= $encryptionOk ? '' : 'is-warning' ?>">
    <span>Criptografia</span>
    <strong><?= $encryptionOk ? 'Ativa' : 'Não configurada' ?></strong>
    <small><?= $encryptionOk ? 'AES-256-CBC configurado.' : 'Configure SLAX_KNOWLEDGE_SECRET.' ?></small>
  </article>
</div>

<div class="kb-filter-row">
  <!-- Dropdown de acesso rápido por cliente -->
  <?php if ($kbClients !== []): ?>
  <div class="kb-quick-select-wrap">
    <label class="kb-quick-label" for="kb-quick-select">
      <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M6 8l4 4 4-4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
      Ir para cliente
    </label>
    <select id="kb-quick-select" class="kb-quick-select" onchange="kbGoToClient(this.value)">
      <option value="">Selecionar cliente…</option>
      <?php foreach ($kbClients as $kbc): ?>
        <option value="<?= portal_e((string)$kbc['id']) ?>">
          <?= portal_e($kbc['company_name']) ?><?= $kbc['trading_name'] && $kbc['trading_name'] !== $kbc['company_name'] ? ' — ' . portal_e($kbc['trading_name']) : '' ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php endif; ?>

  <!-- Busca textual -->
  <form class="portal-filter-bar kb-search-form" method="get" action="./conhecimento.php">
    <label class="field portal-field-search">
      <span>Busca</span>
      <input type="text" name="q" value="<?= portal_e($search) ?>" placeholder="Empresa, contato ou email" autofocus>
    </label>
    <div class="portal-page-actions">
      <button class="button secondary" type="submit">Filtrar</button>
      <?php if ($search !== ''): ?>
        <a class="button tertiary" href="./conhecimento.php">Limpar</a>
      <?php endif; ?>
    </div>
  </form>
</div>

<script>
function kbGoToClient(clientId) {
  if (!clientId) return;
  const el = document.getElementById('kb-client-' + clientId);
  if (el) {
    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    el.classList.add('kb-highlight');
    setTimeout(() => el.classList.remove('kb-highlight'), 1800);
  }
}
</script>

<?php if ($newClient): ?>
<!-- Formulário de novo cliente inline -->
<section class="portal-section-card" style="margin-bottom:24px">
  <div class="portal-section-head">
    <div>
      <h2>Novo cliente na base</h2>
      <p>Preencha os dados básicos. Você poderá adicionar acessos e notas em seguida.</p>
    </div>
    <a class="button tertiary" href="./conhecimento.php">Cancelar</a>
  </div>
  <form class="portal-form-card portal-form-inline" method="post" action="./conhecimento.php">
    <?= portal_csrf_input() ?>
    <input type="hidden" name="action"    value="save_client">
    <input type="hidden" name="client_id" value="0">

    <label class="field">
      <span>Empresa (razão social) *</span>
      <input type="text" name="company_name" required autofocus>
    </label>
    <div class="portal-form-row">
      <label class="field">
        <span>Nome fantasia</span>
        <input type="text" name="trading_name">
      </label>
      <label class="field">
        <span>CNPJ</span>
        <input type="text" name="cnpj" placeholder="00.000.000/0000-00">
      </label>
    </div>
    <label class="field">
      <span>Segmento</span>
      <input type="text" name="segment" placeholder="Ex: Varejo, Financeiro, Saúde…">
    </label>
    <div class="portal-form-row">
      <label class="field">
        <span>Nome do contato</span>
        <input type="text" name="contact_name">
      </label>
      <label class="field">
        <span>Email do contato</span>
        <input type="email" name="contact_email">
      </label>
    </div>
    <label class="field">
      <span>Vínculo com usuário do portal</span>
      <select name="user_id">
        <option value="">— Nenhum vínculo —</option>
        <?php foreach ($portalUsers as $pu): ?>
          <option value="<?= portal_e((string) $pu['id']) ?>">
            <?= portal_e($pu['company_name'] . ' — ' . $pu['full_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <div class="portal-form-actions">
      <button class="button primary" type="submit">Criar e configurar cliente</button>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="portal-section-card">
  <div class="portal-section-head">
    <div>
      <h2>Clientes na base de conhecimento</h2>
      <p>
        Clique em um cliente para ver ou editar dados cadastrais, acessos e notas.
        Exibindo <?= $kbPageFirst ?>–<?= $kbPageLast ?> de <?= $kbTotal ?> registro(s).
      </p>
    </div>
  </div>

  <div class="portal-table-wrap">
    <table class="portal-table portal-table-ops">
      <thead>
        <tr>
          <th>Empresa</th>
          <th>Segmento</th>
          <th>Contato</th>
          <th>Acessos</th>
          <th>Notas</th>
          <th>Atualizado</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php if ($kbClients === []): ?>
          <tr><td colspan="7">Nenhum cliente cadastrado ainda. Clique em "+ Novo cliente" para começar.</td></tr>
        <?php endif; ?>
        <?php foreach ($kbClients as $kb): ?>
          <tr id="kb-client-<?= portal_e((string)$kb['id']) ?>">
            <td>
              <div class="portal-ticket-cell">
                <strong><?= portal_e($kb['company_name']) ?></strong>
                <?php if ($kb['trading_name']): ?><span><?= portal_e($kb['trading_name']) ?></span><?php endif; ?>
              </div>
            </td>
            <td><?= portal_e($kb['segment'] ?? '—') ?></td>
            <td>
              <?php if ($kb['contact_name'] || $kb['contact_email']): ?>
                <div class="portal-ticket-cell">
                  <?php if ($kb['contact_name']): ?><span><?= portal_e($kb['contact_name']) ?></span><?php endif; ?>
                  <?php if ($kb['contact_email']): ?><small><?= portal_e($kb['contact_email']) ?></small><?php endif; ?>
                </div>
              <?php else: ?>
                <span class="portal-muted">—</span>
              <?php endif; ?>
            </td>
            <td><span class="portal-badge portal-badge-count"><?= (int) $kb['access_count'] ?></span></td>
            <td><span class="portal-badge portal-badge-count"><?= (int) $kb['note_count'] ?></span></td>
            <td><?= portal_e(portal_format_datetime($kb['updated_at'])) ?></td>
            <td>
              <a class="button tertiary" href="./conhecimento.php?client=<?= (int) $kb['id'] ?>">Abrir</a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- ── Paginação da listagem KB ──────────────────────────────────────────── -->
<?php if ($kbTotalPages > 1): ?>
<nav class="tkt-pagination" aria-label="Paginação de clientes">
  <?php if ($kbPage > 1): ?>
    <a class="tkt-page-btn" href="./conhecimento.php?<?= http_build_query(array_filter(['q' => $search, 'page' => $kbPage - 1], fn($v) => $v !== '' && $v !== 0 && $v !== 1 || ($v > 1))) ?>">
      <svg viewBox="0 0 20 20" fill="none"><path d="M12 15l-5-5 5-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </a>
  <?php else: ?>
    <span class="tkt-page-btn tkt-page-btn--disabled"><svg viewBox="0 0 20 20" fill="none"><path d="M12 15l-5-5 5-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
  <?php endif; ?>

  <?php
    $kbWindow = 2; $kbPages = []; $kbPrev = null;
    for ($i = 1; $i <= $kbTotalPages; $i++) {
        if ($i === 1 || $i === $kbTotalPages || abs($i - $kbPage) <= $kbWindow) $kbPages[] = $i;
    }
    foreach ($kbPages as $p):
        if ($kbPrev !== null && $p - $kbPrev > 1): ?>
          <span class="tkt-page-ellipsis">…</span>
        <?php endif;
        $pUrl = array_filter(['q' => $search, 'page' => $p > 1 ? $p : ''], fn($v) => $v !== '' && $v !== 0);
  ?>
    <a class="tkt-page-btn <?= $p === $kbPage ? 'tkt-page-btn--active' : '' ?>"
       href="./conhecimento.php?<?= http_build_query($pUrl) ?>"
       <?= $p === $kbPage ? 'aria-current="page"' : '' ?>><?= $p ?></a>
  <?php $kbPrev = $p; endforeach; ?>

  <?php if ($kbPage < $kbTotalPages): ?>
    <a class="tkt-page-btn" href="./conhecimento.php?<?= http_build_query(array_filter(['q' => $search, 'page' => $kbPage + 1], fn($v) => $v !== '' && $v !== 0)) ?>">
      <svg viewBox="0 0 20 20" fill="none"><path d="M8 5l5 5-5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </a>
  <?php else: ?>
    <span class="tkt-page-btn tkt-page-btn--disabled"><svg viewBox="0 0 20 20" fill="none"><path d="M8 5l5 5-5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
  <?php endif; ?>

  <span class="tkt-page-info"><?= $kbTotal ?> clientes · página <?= $kbPage ?> de <?= $kbTotalPages ?></span>
</nav>
<?php endif; ?>

<?php endif; ?>

<script>
(function () {
  // Revelar / ocultar segredos
  document.querySelectorAll('.portal-secret-toggle').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var field  = btn.closest('.portal-secret-field');
      var mask   = field.querySelector('.portal-secret-mask');
      var value  = field.querySelector('.portal-secret-value');
      var hidden = value.hidden;
      value.hidden = !hidden;
      mask.hidden  = hidden;
      btn.textContent = hidden ? (btn.dataset.hideLabel || 'Ocultar') : (btn.dataset.revealLabel || 'Revelar');
    });
  });

  // Copiar para a área de transferência
  document.querySelectorAll('.portal-copy-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var text = btn.dataset.copy || '';
      navigator.clipboard.writeText(text).then(function () {
        var orig = btn.textContent;
        btn.textContent = 'Copiado!';
        setTimeout(function () { btn.textContent = orig; }, 1500);
      });
    });
  });
})();
</script>

<?php portal_render_end(true); ?>
