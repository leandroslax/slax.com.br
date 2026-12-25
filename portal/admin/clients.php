<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
portal_authorize(portal_can_register_clients());
$accountScope = portal_is_ceo() ? '' : " AND account_type = 'client'";
$editId = (int) ($_GET['edit'] ?? 0);
$search = trim((string) ($_GET['q'] ?? ''));

$editing = $editId > 0
    ? portal_fetch_one($pdo, "SELECT id, account_type, role, team_categories, company_name, full_name, email, is_active FROM users WHERE id = :id{$accountScope} LIMIT 1", ['id' => $editId])
    : null;
portal_authorize($editId === 0 || $editing !== null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();

    $accountType = (string) ($_POST['account_type'] ?? '');
    $role        = (string) ($_POST['role'] ?? '');
    $companyName = trim((string) ($_POST['company_name'] ?? ''));
    $fullName    = trim((string) ($_POST['full_name'] ?? ''));
    $email       = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password    = (string) ($_POST['password'] ?? '');
    $isActive    = isset($_POST['is_active']) ? 1 : 0;
    $userId      = (int) ($_POST['user_id'] ?? 0);

    portal_authorize(portal_can_manage_account($accountType) && $userId >= 0);
    if ($userId > 0) {
        $target = portal_fetch_one($pdo, "SELECT id FROM users WHERE id = :id{$accountScope}", ['id' => $userId]);
        portal_authorize($target !== null);
    }

    // team_categories: checkboxes de categorias → JSON
    $teamCatRaw  = (array) ($_POST['team_categories'] ?? []);
    $validCats   = array_keys(portal_categories());
    $teamCatClean = array_values(array_filter($teamCatRaw, fn($c) => in_array($c, $validCats, true)));
    $teamCatJson  = $teamCatClean !== [] ? json_encode($teamCatClean) : null;

    // role só se aplica a admins
    if ($accountType !== 'admin') {
        $role = 'analyst';
        $teamCatJson = null;
    }
    $allowedRoles = array_keys(portal_roles());
    portal_authorize(in_array($role, $allowedRoles, true));

    if ($companyName === '' || $fullName === '' || $email === '') {
        portal_flash('error', 'Preencha empresa, nome e email para salvar o usuário.');
        portal_redirect('./clients.php' . ($userId > 0 ? '?edit=' . $userId : ''));
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        portal_flash('error', 'Informe um email válido.');
        portal_redirect('./clients.php' . ($userId > 0 ? '?edit=' . $userId : ''));
    }

    if ($userId > 0) {
        $params = [
            'account_type'    => $accountType,
            'role'            => $role,
            'team_categories' => $teamCatJson,
            'company_name'    => $companyName,
            'full_name'       => $fullName,
            'email'           => $email,
            'is_active'       => $isActive,
            'id'              => $userId,
        ];

        $sql = 'UPDATE users
                SET account_type    = :account_type,
                    role            = :role,
                    team_categories = :team_categories,
                    company_name    = :company_name,
                    full_name       = :full_name,
                    email           = :email,
                    is_active       = :is_active,
                    updated_at      = NOW()';

        if ($password !== '') {
            $sql .= ', password_hash = :password_hash';
            $params['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }

        $sql .= ' WHERE id = :id' . $accountScope;

        portal_execute($pdo, $sql, $params);
        portal_flash('success', 'Usuário atualizado com sucesso.');
    } else {
        if (strlen($password) < 8) {
            portal_flash('error', 'Defina uma senha inicial com pelo menos 8 caracteres.');
            portal_redirect('./clients.php');
        }

        portal_execute(
            $pdo,
            'INSERT INTO users
            (account_type, role, team_categories, company_name, full_name, email, password_hash, is_active, created_at, updated_at)
            VALUES
            (:account_type, :role, :team_categories, :company_name, :full_name, :email, :password_hash, :is_active, NOW(), NOW())',
            [
                'account_type'    => $accountType,
                'role'            => $role,
                'team_categories' => $teamCatJson,
                'company_name'    => $companyName,
                'full_name'       => $fullName,
                'email'           => $email,
                'password_hash'   => password_hash($password, PASSWORD_DEFAULT),
                'is_active'       => $isActive,
            ]
        );
        portal_flash('success', 'Novo usuário criado no portal.');
    }

    portal_redirect('./clients.php');
}

$usersSql = 'SELECT id, account_type, role, team_categories, company_name, full_name, email, is_active, created_at, last_login_at
             FROM users
             WHERE 1 = 1' . $accountScope;
$usersParams = [];

if ($search !== '') {
    $usersSql .= ' AND (
        company_name LIKE :search1
        OR full_name LIKE :search2
        OR email LIKE :search3
    )';
    $usersParams['search1'] = '%' . $search . '%';
    $usersParams['search2'] = '%' . $search . '%';
    $usersParams['search3'] = '%' . $search . '%';
}

$usersSql .= ' ORDER BY account_type DESC, company_name ASC, full_name ASC';
$users = portal_fetch_all($pdo, $usersSql, $usersParams);

$userStats = [
    'total' => count($users),
    'clients' => 0,
    'admins' => 0,
    'active' => 0,
];

foreach ($users as $record) {
    if ((string) $record['account_type'] === 'admin') {
        $userStats['admins']++;
    } else {
        $userStats['clients']++;
    }

    if ((int) $record['is_active'] === 1) {
        $userStats['active']++;
    }
}

portal_render_start('Clientes e acessos', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/clients.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Gestão de acessos</p>
              <h1><?= portal_is_ceo() ? 'Clientes e administradores' : 'Clientes' ?></h1>
              <p class="portal-muted">Controle centralizado de quem acessa o portal, em qual papel e com qual empresa vinculada.</p>
            </div>
          </div>

          <div class="portal-queue-summary">
            <article class="portal-kpi-card">
              <span>Usuários</span>
              <strong><?= $userStats['total'] ?></strong>
              <small>Contas retornadas pela consulta atual.</small>
            </article>
            <article class="portal-kpi-card">
              <span>Clientes</span>
              <strong><?= $userStats['clients'] ?></strong>
              <small>Contas de clientes com acesso ao service desk.</small>
            </article>
            <article class="portal-kpi-card">
              <span>Admins</span>
              <strong><?= $userStats['admins'] ?></strong>
              <small>Usuários com acesso operacional ao portal.</small>
            </article>
            <article class="portal-kpi-card">
              <span>Ativos</span>
              <strong><?= $userStats['active'] ?></strong>
              <small>Contas habilitadas para login neste momento.</small>
            </article>
          </div>

          <form class="portal-filter-bar" method="get" action="./clients.php">
            <label class="field portal-field-search">
              <span>Busca</span>
              <input type="text" name="q" value="<?= portal_e($search) ?>" placeholder="Empresa, nome ou email">
            </label>
            <div class="portal-page-actions">
              <button class="button secondary" type="submit">Filtrar</button>
              <?php if ($search !== ''): ?>
                <a class="button tertiary" href="./clients.php">Limpar</a>
              <?php endif; ?>
            </div>
          </form>

          <div class="portal-two-column portal-clients-columns">
            <section class="portal-section-card">
              <div class="portal-section-head">
                <div>
                  <h2><?= $editing ? 'Editar usuário' : 'Novo usuário' ?></h2>
                  <p>Você controla manualmente quem entra, em qual papel e com qual empresa vinculada.</p>
                </div>
              </div>

              <form class="portal-form-card portal-form-inline" method="post" action="./clients.php">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="user_id" value="<?= portal_e((string) ($editing['id'] ?? 0)) ?>">

                <?php
                  $editAccType = (string) ($editing['account_type'] ?? 'client');
                  $editRole    = (string) ($editing['role'] ?? 'analyst');
                  $editCatsRaw = $editing['team_categories'] ?? null;
                  $editCats    = is_string($editCatsRaw) ? (json_decode($editCatsRaw, true) ?? []) : [];
                ?>
                <label class="field">
                  <span>Tipo de conta</span>
                  <select name="account_type" id="cli-account-type" onchange="toggleRoleFields(this.value)">
                    <option value="client" <?= $editAccType === 'client' ? 'selected' : '' ?>>Cliente</option>
                    <?php if (portal_is_ceo()): ?>
                    <option value="admin"  <?= $editAccType === 'admin'  ? 'selected' : '' ?>>Administrador interno</option>
                    <?php endif; ?>
                  </select>
                </label>

                <!-- Campos visíveis apenas para administradores internos -->
                <div id="cli-admin-fields" style="display:<?= $editAccType === 'admin' ? 'contents' : 'none' ?>">
                  <label class="field">
                    <span>Perfil / Papel</span>
                    <select name="role">
                      <?php foreach (portal_roles() as $k => $v): ?>
                        <option value="<?= portal_e($k) ?>" <?= $editRole === $k ? 'selected' : '' ?>><?= portal_e($v) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <small>Define o que este administrador pode ver e fazer no portal.</small>
                  </label>

                  <fieldset class="field cli-cats-field">
                    <legend>Categorias / Equipe</legend>
                    <small>Marque as categorias que este usuário gerencia ou atende. Deixe em branco para ver apenas os próprios chamados.</small>
                    <div class="cli-cats-grid">
                      <?php foreach (portal_categories() as $catKey => $catLabel): ?>
                        <label class="portal-check">
                          <input type="checkbox" name="team_categories[]" value="<?= portal_e($catKey) ?>" <?= in_array($catKey, $editCats, true) ? 'checked' : '' ?>>
                          <span><?= portal_e($catLabel) ?></span>
                        </label>
                      <?php endforeach; ?>
                    </div>
                  </fieldset>
                </div>

                <label class="field">
                  <span>Empresa</span>
                  <input type="text" name="company_name" value="<?= portal_e($editing['company_name'] ?? '') ?>" required>
                </label>

                <label class="field">
                  <span>Nome completo</span>
                  <input type="text" name="full_name" value="<?= portal_e($editing['full_name'] ?? '') ?>" required>
                </label>

                <label class="field">
                  <span>Email</span>
                  <input type="email" name="email" autocomplete="off" value="<?= portal_e($editing['email'] ?? '') ?>" required>
                </label>

                <label class="field">
                  <span><?= $editing ? 'Nova senha (opcional)' : 'Senha inicial' ?></span>
                  <input type="password" name="password" autocomplete="new-password" <?= $editing ? '' : 'required' ?>>
                </label>

                <label class="portal-check">
                  <input type="checkbox" name="is_active" value="1" <?= !isset($editing['is_active']) || (int) $editing['is_active'] === 1 ? 'checked' : '' ?>>
                  <span>Conta ativa</span>
                </label>

                <div class="portal-form-actions">
                  <button class="button primary" type="submit"><?= $editing ? 'Salvar alterações' : 'Criar usuário' ?></button>
                  <?php if ($editing): ?>
                    <a class="button secondary" href="./clients.php">Cancelar edição</a>
                  <?php endif; ?>
                </div>
              </form>
            </section>

            <section class="portal-section-card">
              <div class="portal-section-head">
                <div>
                  <h2>Usuários cadastrados</h2>
                  <p>Lista de clientes e administradores do service desk.</p>
                </div>
              </div>

              <div class="portal-table-wrap" tabindex="0">
                <table class="portal-table p-clients-table">
                  <thead>
                    <tr>
                      <th>Usuário</th>
                      <th>Papel</th>
                      <th>Status</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if ($users === []): ?>
                      <tr>
                        <td colspan="4">Nenhum usuário encontrado com os filtros atuais.</td>
                      </tr>
                    <?php endif; ?>
                    <?php foreach ($users as $record): ?>
                      <tr>
                        <td>
                          <div class="portal-ticket-cell">
                            <strong><?= portal_e($record['full_name']) ?></strong>
                            <span><?= portal_e($record['company_name']) ?></span>
                            <small><?= portal_e($record['email']) ?></small>
                            <small>Criado em <?= portal_e(portal_format_datetime($record['created_at'])) ?> · Último acesso <?= portal_e(portal_format_datetime($record['last_login_at'])) ?></small>
                          </div>
                        </td>
                        <td>
                          <?php
                            $recRole = (string) ($record['role'] ?? 'analyst');
                            $roles   = portal_roles();
                            if ($record['account_type'] === 'admin') {
                                echo '<span class="portal-owner-chip">' . portal_e($roles[$recRole] ?? 'Administrador') . '</span>';
                            } else {
                                echo '<span class="portal-owner-chip is-empty">Cliente</span>';
                            }
                          ?>
                        </td>
                        <td><span class="portal-badge status-<?= (int) $record['is_active'] === 1 ? 'open' : 'closed' ?>"><?= (int) $record['is_active'] === 1 ? 'Ativo' : 'Inativo' ?></span></td>
                        <td><a class="button tertiary" href="./clients.php?edit=<?= portal_e((string) $record['id']) ?>">Editar</a></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </section>
          </div>
<style>
.cli-cats-field {
  border: 1px solid rgba(203,213,225,.8);
  border-radius: 10px;
  padding: 14px 16px;
  margin: 0;
  background: rgba(248,251,255,.7);
}
.cli-cats-field legend {
  font-size: .78rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .06em;
  color: #7988a3;
  padding: 0 6px;
}
.cli-cats-field small {
  display: block;
  color: #9bb1c7;
  font-size: .75rem;
  margin-bottom: 10px;
}
.cli-cats-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px 14px;
}
</style>
<script>
function toggleRoleFields(accountType) {
  const wrap = document.getElementById('cli-admin-fields');
  if (!wrap) return;
  const isAdmin = accountType === 'admin';
  wrap.style.display = isAdmin ? 'contents' : 'none';
  // Desmarcar categorias se não for admin
  if (!isAdmin) {
    wrap.querySelectorAll('input[type="checkbox"]').forEach(function(cb) { cb.checked = false; });
  }
}
</script>
<?php portal_render_end(true); ?>
