<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

if (portal_is_logged_in()) {
    portal_redirect('./index.php');
}

$form = [
    'email' => '',
];

$adminExists = portal_fetch_one($pdo, "SELECT id FROM users WHERE account_type = 'admin' LIMIT 1") !== null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_verify_csrf();

    $form['email'] = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    if ($form['email'] === '' || $password === '') {
        portal_flash('error', 'Preencha email e senha para entrar.');
    } elseif (!portal_login($pdo, $form['email'], $password)) {
        portal_flash('error', 'Email ou senha inválidos.');
    } else {
        portal_flash('success', 'Bem-vindo ao portal da Slax.');
        portal_redirect('./index.php');
    }
}

portal_render_start('Entrar no portal', [
    'app_shell' => false,
    'site_root' => '..',
    'portal_root' => '.',
    'description' => 'Acesse o portal do cliente Slax Data Services.',
]);
?>
        <section class="portal-auth-card">
          <div class="portal-auth-copy">
            <p class="eyebrow">Portal do cliente</p>
            <h1>Entre para acompanhar chamados, SLAs e atualizações.</h1>
            <p class="hero-text">
              O acesso é criado manualmente pela Slax para cada cliente. Use o email cadastrado
              e sua senha para consultar tickets, responder o time e acompanhar o andamento.
            </p>
          </div>

          <form class="portal-form-card" method="post" action="./login.php">
            <?= portal_csrf_input() ?>

            <label class="field">
              <span>Email</span>
              <input type="email" autocomplete="username" name="email" value="<?= portal_e($form['email']) ?>" placeholder="voce@empresa.com.br" required>
            </label>

            <label class="field">
              <span>Senha</span>
              <input type="password" autocomplete="current-password" name="password" placeholder="Sua senha de acesso" required>
            </label>

            <button class="button primary" type="submit">Entrar no portal</button>

            <div class="portal-auth-links">
              <?php if (!$adminExists): ?>
                <a href="./setup.php">Criar primeiro administrador</a>
              <?php endif; ?>
              <a href="../contact.php">Preciso de ajuda para acessar</a>
            </div>
          </form>
        </section>
<?php portal_render_end(false); ?>
