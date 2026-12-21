<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$schema = portal_schema_status($pdo);
$config = $GLOBALS['portal_app_config'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
  <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Validação da instalação | Portal Slax</title>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="../styles.css">
    <link rel="stylesheet" href="./portal.css">
  </head>
  <body class="portal-body">
    <main class="portal-auth-main">
      <div class="container portal-auth-wrap">
        <section class="portal-auth-card">
          <div class="portal-auth-copy">
            <p class="eyebrow">Validação da instalação</p>
            <h1>Conexão do portal com a hospedagem.</h1>
            <p class="hero-text">
              Esta página ajuda a confirmar se o banco foi configurado corretamente e se o schema
              do service desk já está disponível para uso.
            </p>
          </div>

          <div class="portal-form-card">
            <div class="portal-alert portal-alert-success">
              Conexão com o MySQL estabelecida com sucesso.
            </div>

            <div class="portal-meta-grid">
              <div>
                <span>Host</span>
                <strong><?= portal_e((string) $config['db']['host']) ?></strong>
              </div>
              <div>
                <span>Banco</span>
                <strong><?= portal_e((string) $config['db']['name']) ?></strong>
              </div>
              <div>
                <span>Usuário</span>
                <strong><?= portal_e((string) $config['db']['user']) ?></strong>
              </div>
              <div>
                <span>Tabelas</span>
                <strong><?= $schema['ok'] ? 'OK' : 'Pendentes' ?></strong>
              </div>
            </div>

            <?php if ($schema['ok']): ?>
              <div class="portal-alert portal-alert-success">
                Todas as tabelas necessárias foram encontradas. O próximo passo é abrir
                <a href="./setup.php">/portal/setup.php</a> e criar o primeiro administrador.
              </div>
            <?php else: ?>
              <div class="portal-alert portal-alert-error">
                <?php if (!empty($schema['missing'])): ?>
                  Ainda faltam tabelas do schema: <?= portal_e(implode(', ', $schema['missing'])) ?>.
                  Importe o arquivo <code>portal/sql/schema.sql</code> no banco configurado acima.
                <?php elseif (!empty($schema['missing_columns'])): ?>
                  O banco foi importado, mas ainda faltam colunas de evoluções do portal:
                  <?= portal_e(implode(', ', $schema['missing_columns'])) ?>.
                  Execute as migrações mais recentes em <code>portal/sql/migrations/</code>.
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        </section>
      </div>
    </main>
  </body>
</html>
