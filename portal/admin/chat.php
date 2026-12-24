<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));

$threads = [];
$chatMigrationPending = false;
try {
    $threads = portal_chat_threads_for_admin($pdo);
} catch (Throwable) {
    $chatMigrationPending = true;
}

$requestedThreadId = (int) ($_GET['thread'] ?? 0);
$selectedThread = null;
$messages = [];

if (!$chatMigrationPending) {
    if ($requestedThreadId > 0) {
        $selectedThread = portal_chat_thread_by_id($pdo, $requestedThreadId);
    }

    if ($requestedThreadId === 0 && $threads !== []) {
        $selectedThread = portal_chat_thread_by_id($pdo, (int) $threads[0]['id']);
    }

    if ($selectedThread !== null) {
        $attachmentsByMessage = [];
        try {
            $attachmentsByMessage = portal_chat_attachments_by_message($pdo, (int) $selectedThread['id']);
        } catch (Throwable) {
            $attachmentsByMessage = [];
        }
        $messages = array_map(
            static fn(array $message): array => portal_chat_format_message(
                $message,
                (int) $user['id'],
                $attachmentsByMessage[(int) $message['id']] ?? []
            ),
            portal_chat_messages($pdo, (int) $selectedThread['id'])
        );
    }
}

portal_render_start('Chat com clientes', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/chat.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Chat operacional</p>
              <h1>Conversas por chamado.</h1>
            </div>
          </div>

          <?php if ($chatMigrationPending): ?>
            <div class="portal-alert portal-alert-error">
              Migração pendente: execute <code>portal/sql/migrations/20260429_ticket_scoped_chat.sql</code> no phpMyAdmin para ativar o chat por chamado.
            </div>
          <?php else: ?>
          <div class="portal-chat-layout">
            <aside class="portal-chat-list">
              <div class="portal-section-head">
                <div>
                  <h2>Chamados com chat</h2>
                  <p>Selecione um chamado para conversar.</p>
                </div>
              </div>

              <div class="portal-chat-thread-list">
                <?php if ($threads === []): ?>
                  <div class="portal-empty-chat">Nenhuma conversa iniciada ainda.</div>
                <?php endif; ?>
                <?php foreach ($threads as $thread): ?>
                  <a class="portal-chat-thread <?= $selectedThread !== null && (int) $selectedThread['id'] === (int) $thread['id'] ? 'is-active' : '' ?>"
                     href="./chat.php?thread=<?= portal_e((string) $thread['id']) ?>">
                    <strong><?= portal_e($thread['company_name']) ?></strong>
                    <span><?= portal_e($thread['ticket_public_id'] . ' — ' . portal_excerpt($thread['ticket_subject'], 40)) ?></span>
                    <p><?= portal_e(portal_excerpt((string) ($thread['last_message_body'] ?? 'Sem mensagens ainda.'), 72)) ?></p>
                    <small>
                      <?php if (!empty($thread['last_message_role'])): ?>
                        <?= portal_e(($thread['last_message_role'] === 'admin' ? 'Slax' : ($thread['last_message_name'] ?: 'Cliente')) . ' por último') ?> ·
                      <?php endif; ?>
                      <?= portal_e(portal_format_datetime((string) ($thread['last_message_created_at'] ?? $thread['created_at']))) ?>
                      <?php $hasUnread = (int) ($thread['unread_for_admin'] ?? 0) === 1; ?>
                      <?php if ($hasUnread): ?>
                        <span class="portal-chat-unread-dot"><?= (int) ($thread['unread_count_admin'] ?? 0) ?> nova<?= (int) ($thread['unread_count_admin'] ?? 0) > 1 ? 's' : '' ?></span>
                      <?php endif; ?>
                    </small>
                  </a>
                <?php endforeach; ?>
              </div>
            </aside>

            <section class="portal-chat-window" <?= $selectedThread !== null ? 'data-chat-widget' : '' ?>>
              <?php if ($selectedThread === null): ?>
                <div class="portal-empty-chat portal-empty-chat-large">
                  Nenhum chat iniciado ainda. Os chats aparecem aqui quando clientes enviarem mensagens nos chamados.
                </div>
              <?php else: ?>
                <header class="portal-chat-header">
                  <div>
                    <strong><?= portal_e($selectedThread['company_name']) ?></strong>
                    <span>
                      <?= portal_e($selectedThread['client_name']) ?>
                      · <a href="./ticket.php?id=<?= portal_e($selectedThread['ticket_public_id']) ?>" style="color:var(--accent)">
                          <?= portal_e($selectedThread['ticket_public_id']) ?>
                        </a>
                    </span>
                  </div>
                  <span class="portal-badge status-open">Chat ativo</span>
                </header>

                <div
                  class="portal-chat-feed"
                  data-chat-feed
                  data-thread-id="<?= portal_e((string) $selectedThread['id']) ?>"
                  data-current-user-id="<?= portal_e((string) $user['id']) ?>"
                >
                  <?php foreach ($messages as $message): ?>
                    <article class="portal-chat-bubble <?= $message['is_self'] ? 'is-self' : 'is-other' ?>" data-message-id="<?= portal_e((string) $message['id']) ?>">
                      <header>
                        <strong><?= portal_e($message['sender_name']) ?></strong>
                        <span><?= $message['sender_role'] === 'admin' ? 'Slax' : 'Cliente' ?> · <?= portal_e($message['created_label']) ?></span>
                      </header>
                      <p><?= nl2br(portal_e($message['body'])) ?></p>
                        <?php foreach ($message['attachments'] as $file): ?>
                          <a href="<?= portal_e($file['url']) ?>"><?= portal_e($file['original_name']) ?></a>
                        <?php endforeach; ?>
                    </article>
                  <?php endforeach; ?>
                </div>

                <form class="portal-chat-composer" data-chat-form data-api-url="../chat-api.php">
                  <?= portal_csrf_input() ?>
                  <input type="hidden" name="thread_id" value="<?= portal_e((string) $selectedThread['id']) ?>">
                  <label class="field field-span-2">
                    <span>Mensagem</span>
                    <textarea name="message" rows="4" placeholder="Escreva aqui sua mensagem para o cliente."></textarea>
                  </label>
                  <label class="field field-span-2">
                    <span>Imagens ou TXT</span>
                    <input type="file" name="images[]" accept=".jpg,.jpeg,.png,.webp,.gif,.txt" multiple>
                    <small class="portal-field-help">Envie prints e evidências no próprio chat.</small>
                  </label>
                  <div class="portal-form-actions">
                    <a class="button secondary" href="./ticket.php?id=<?= portal_e($selectedThread['ticket_public_id']) ?>">Ver chamado completo</a>
                    <button class="button primary" type="submit">Enviar mensagem</button>
                  </div>
                </form>
              <?php endif; ?>
            </section>
          </div>
          <?php endif; ?>
<?php portal_render_end(true); ?>
