<?php
declare(strict_types=1);

$config = require __DIR__ . '/config.php';
$GLOBALS['portal_app_config'] = $config;

date_default_timezone_set($config['app']['timezone'] ?? 'America/Sao_Paulo');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure' => (bool) ($config['app']['secure_cookies'] ?? false),
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true,
    ]);
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/requests.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/chat.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/portal_v2.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/time.php';
require_once __DIR__ . '/closure.php';
// email_ingest.php é carregado apenas pelo email-ingest.php (cron) — não em cada page load

try {
    $pdo = portal_db($config['db']);
    portal_refresh_identity($pdo);
    try {
        portal_auto_close_due_tickets($pdo, $config['mail'] ?? []);
    } catch (Throwable) {
        // Não derruba o portal se a rotina de autoencerramento falhar.
    }
} catch (Throwable $exception) {
    http_response_code(500);
    $message = 'Serviço indisponível. Tente novamente mais tarde.';
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
  <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Configuração pendente | Portal Slax</title>
    <meta name="robots" content="noindex,nofollow">
    <style>
      body {
        margin: 0;
        font-family: Inter, Arial, sans-serif;
        background: linear-gradient(180deg, #f4f8fd 0%, #edf3fa 100%);
        color: #173159;
      }
      .wrap {
        max-width: 860px;
        margin: 48px auto;
        padding: 0 20px;
      }
      .card {
        background: rgba(255,255,255,0.94);
        border: 1px solid rgba(215,226,239,0.92);
        border-radius: 20px;
        box-shadow: 0 18px 48px rgba(54, 88, 140, 0.1);
        padding: 28px;
      }
      h1 { margin: 0 0 12px; font-size: 2rem; }
      p, li { line-height: 1.7; color: #4b678e; }
      code {
        background: #f4f8fd;
        border: 1px solid rgba(215,226,239,0.9);
        padding: 2px 6px;
        border-radius: 8px;
      }
      .error {
        margin-top: 18px;
        padding: 14px 16px;
        border-radius: 14px;
        background: rgba(225, 29, 72, 0.08);
        border: 1px solid rgba(225, 29, 72, 0.18);
        color: #b0103b;
        font-weight: 600;
      }
      ul { margin: 14px 0 0 18px; padding: 0; }
      a { color: #175ed8; font-weight: 700; text-decoration: none; }
    </style>
  </head>
  <body>
    <div class="wrap">
      <div class="card">
        <h1>O portal ainda precisa do banco de dados</h1>
        <p>
          A aplicação PHP carregou, mas não conseguiu abrir a conexão com o MySQL.
          Isso normalmente acontece quando a hospedagem ainda está com as credenciais
          padrão ou quando o banco ainda não foi importado.
        </p>

        <ul>
          <li>Edite <code>portal/inc/config.php</code> com o host, nome, usuário e senha do MySQL da Hostinger.</li>
          <li>Importe o arquivo <code>portal/sql/schema.sql</code> no phpMyAdmin da hospedagem.</li>
          <li>Depois abra <code>/portal/install-check.php</code> para validar a conexão e as tabelas.</li>
        </ul>

        <div class="error">
          Erro retornado: <?= portal_e($message) ?>
        </div>
      </div>
    </div>
  </body>
</html>
<?php
    exit;
}
