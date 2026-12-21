<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();
$publicId = trim((string) ($_GET['id'] ?? ''));
$result = [
    'user_id' => (int) ($user['id'] ?? 0),
    'account_type' => (string) ($user['account_type'] ?? ''),
    'public_id' => $publicId,
    'ticket_found' => false,
    'ticket_id' => null,
    'thread_before' => null,
    'thread_after' => null,
    'schema' => portal_schema_status($pdo),
    'error' => null,
];

$ticket = null;

if ($publicId !== '') {
    if (($user['account_type'] ?? '') === 'admin') {
        $ticket = portal_fetch_one(
            $pdo,
            'SELECT id, public_id, user_id, subject, status
             FROM tickets
             WHERE public_id = :public_id
             LIMIT 1',
            ['public_id' => $publicId]
        );
    } else {
        $ticket = portal_fetch_one(
            $pdo,
            'SELECT id, public_id, user_id, subject, status
             FROM tickets
             WHERE public_id = :public_id AND user_id = :user_id
             LIMIT 1',
            [
                'public_id' => $publicId,
                'user_id' => (int) $user['id'],
            ]
        );
    }
}

if ($ticket !== null) {
    $result['ticket_found'] = true;
    $result['ticket_id'] = (int) $ticket['id'];

    $result['thread_before'] = portal_fetch_one(
        $pdo,
        'SELECT id, ticket_id, client_user_id, status, created_at, updated_at
         FROM chat_threads
         WHERE ticket_id = :ticket_id
         LIMIT 1',
        ['ticket_id' => (int) $ticket['id']]
    );

    try {
        $thread = portal_chat_thread_for_ticket($pdo, (int) $ticket['id'], (int) $ticket['user_id'], true);
        $result['thread_after'] = $thread;
    } catch (Throwable $exception) {
        $result['error'] = [
            'class' => get_class($exception),
            'message' => $exception->getMessage(),
        ];
    }
}

header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="pt-BR">
  <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Diagnostico do chat | Portal Slax</title>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="../styles.css">
    <link rel="stylesheet" href="./portal.css">
  </head>
  <body class="portal-body">
    <main class="portal-auth-main">
      <div class="container portal-auth-wrap">
        <section class="portal-auth-card">
          <div class="portal-auth-copy">
            <p class="eyebrow">Diagnostico tecnico</p>
            <h1>Chat por chamado</h1>
            <p class="hero-text">
              Esta pagina tenta localizar o chamado, verificar o schema do banco e criar a thread
              exclusiva do chat para este ticket.
            </p>
            <p>
              Uso: <code>/portal/chat-check.php?id=PUBLIC_ID_DO_CHAMADO</code>
            </p>
          </div>

          <div class="portal-form-card">
            <div class="portal-meta-grid">
              <div>
                <span>Usuario</span>
                <strong><?= portal_e((string) $result['user_id']) ?></strong>
              </div>
              <div>
                <span>Perfil</span>
                <strong><?= portal_e((string) $result['account_type']) ?></strong>
              </div>
              <div>
                <span>Chamado</span>
                <strong><?= portal_e($publicId !== '' ? $publicId : '-') ?></strong>
              </div>
              <div>
                <span>Schema</span>
                <strong><?= $result['schema']['ok'] ? 'OK' : 'Pendente' ?></strong>
              </div>
            </div>

            <?php if ($ticket === null): ?>
              <div class="portal-alert portal-alert-error">
                Nenhum chamado acessivel foi encontrado para o ID informado.
              </div>
            <?php else: ?>
              <div class="portal-alert portal-alert-success">
                Chamado encontrado: <?= portal_e((string) $ticket['public_id']) ?> (ticket interno <?= portal_e((string) $ticket['id']) ?>)
              </div>

              <?php if ($result['thread_before'] !== null): ?>
                <div class="portal-alert portal-alert-info">
                  Ja existia uma thread antes do teste: #<?= portal_e((string) $result['thread_before']['id']) ?>.
                </div>
              <?php else: ?>
                <div class="portal-alert portal-alert-info">
                  Nao existia thread para este chamado antes do teste.
                </div>
              <?php endif; ?>

              <?php if ($result['error'] !== null): ?>
                <div class="portal-alert portal-alert-error">
                  Falha ao criar a thread: <?= portal_e((string) $result['error']['class']) ?> - <?= portal_e((string) $result['error']['message']) ?>
                </div>
              <?php elseif ($result['thread_after'] !== null): ?>
                <div class="portal-alert portal-alert-success">
                  Thread criada/encontrada com sucesso: #<?= portal_e((string) $result['thread_after']['id']) ?> vinculada ao ticket <?= portal_e((string) $result['thread_after']['ticket_id']) ?>.
                </div>
              <?php else: ?>
                <div class="portal-alert portal-alert-error">
                  O teste terminou sem erro, mas nenhuma thread foi retornada.
                </div>
              <?php endif; ?>
            <?php endif; ?>

            <pre style="white-space:pre-wrap;overflow:auto;background:#f7faff;border:1px solid rgba(215,226,239,.92);border-radius:14px;padding:16px;color:#173159;"><?= portal_e(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
          </div>
        </section>
      </div>
    </main>
  </body>
</html>
