<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$adminExists = portal_fetch_one($pdo, "SELECT id FROM users WHERE account_type = 'admin' LIMIT 1");

if ($adminExists !== null) {
    portal_flash('info', 'O primeiro administrador já foi criado. Entre no portal para continuar.');
    portal_redirect('./login.php');
}

$form = [
    'full_name' => '',
    'email' => '',
    'company_name' => 'Slax Data Services',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();

    $form['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
    $form['email'] = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $form['company_name'] = trim((string) ($_POST['company_name'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if ($form['full_name'] === '' || $form['email'] === '' || $password === '') {
        portal_flash('error', 'Preencha nome, email e senha do primeiro administrador.');
    } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        portal_flash('error', 'Informe um email válido.');
    } elseif (strlen($password) < 8) {
        portal_flash('error', 'Use uma senha com pelo menos 8 caracteres.');
    } elseif ($password !== $confirmPassword) {
        portal_flash('error', 'A confirmação de senha não confere.');
    } else {
        portal_execute(
            $pdo,
            'INSERT INTO users (account_type, company_name, full_name, email, password_hash, is_active, created_at, updated_at)
             VALUES (:account_type, :company_name, :full_name, :email, :password_hash, 1, NOW(), NOW())',
            [
                'account_type' => 'admin',
                'company_name' => $form['company_name'] !== '' ? $form['company_name'] : 'Slax Data Services',
                'full_name' => $form['full_name'],
                'email' => $form['email'],
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]
        );

        // O primeiro administrador nasce como CEO para enxergar toda a operação.
        try {
            portal_execute(
                $pdo,
                "UPDATE users SET role = 'ceo' WHERE id = :id",
                ['id' => (int) $pdo->lastInsertId()]
            );
        } catch (Throwable) {
            // Coluna role ainda não migrada: o portal continua funcionando com o padrão.
        }

        portal_flash('success', 'Primeiro administrador criado. Agora é só entrar no portal.');
        portal_redirect('./login.php');
    }
}

portal_render_start('Configurar portal', [
    'app_shell' => false,
    'site_root' => '..',
    'portal_root' => '.',
    'description' => 'Crie o primeiro administrador do service desk Slax Data Services.',
]);
?>
        <section class="portal-auth-card">
          <div class="portal-auth-copy">
            <p class="eyebrow">Configuração inicial</p>
            <h1>Crie o primeiro administrador do service desk.</h1>
            <p class="hero-text">
              Esta tela só funciona enquanto ainda não existir nenhum usuário administrador.
              Depois disso, a gestão de clientes e acessos passa a acontecer dentro do próprio painel.
            </p>
          </div>

          <form class="portal-form-card" method="post" action="./setup.php">
            <?= portal_csrf_input() ?>

            <label class="field">
              <span>Nome completo</span>
              <input type="text" name="full_name" value="<?= portal_e($form['full_name']) ?>" required>
            </label>

            <label class="field">
              <span>Email</span>
              <input type="email" name="email" value="<?= portal_e($form['email']) ?>" required>
            </label>

            <label class="field">
              <span>Empresa</span>
              <input type="text" name="company_name" value="<?= portal_e($form['company_name']) ?>">
            </label>

            <label class="field">
              <span>Senha</span>
              <input type="password" name="password" required>
            </label>

            <label class="field">
              <span>Confirmar senha</span>
              <input type="password" name="confirm_password" required>
            </label>

            <button class="button primary" type="submit">Criar administrador</button>
          </form>
        </section>
<?php portal_render_end(false); ?>
