<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

$user = portal_require_login();
$method = $_SERVER['REQUEST_METHOD'];
$request = $method === 'POST' ? $_POST : $_GET;
$action = (string) ($request['action'] ?? 'messages');
if ($method === 'POST' && in_array($action, ['send', 'read'], true)) {
    portal_verify_csrf();
} elseif ($method !== 'GET' || $action !== 'messages') {
    http_response_code(405);
    exit(json_encode(['ok' => false]));
}

header('Cache-Control: private, no-store');
if ($method === 'POST') {
    portal_begin_ticket_write($pdo, $user);
    // Serializa envios antes de abrir o snapshot de leitura da conversa.
    $admin = $user['account_type'] === 'admin';
    $locked = portal_fetch_one($pdo, $admin
        ? 'SELECT t.* FROM tickets t JOIN chat_threads ct ON t.id=ct.ticket_id AND t.user_id=ct.client_user_id WHERE ct.id=:id FOR UPDATE'
        : 'SELECT * FROM tickets WHERE id=:id FOR UPDATE',
        ['id' => (int) ($request[$admin ? 'thread_id' : 'ticket_id'] ?? 0)]);
    portal_authorize($locked !== null && portal_ticket_can_access($user, $locked));
}

// ── Resolução da thread ───────────────────────────────────────────────────────
if ($user['account_type'] === 'admin') {
    // Admin acessa diretamente pelo thread_id
    $threadId = (int) ($request['thread_id'] ?? 0);

    if ($threadId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Parâmetro thread_id obrigatório para administradores.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $thread = portal_chat_thread_by_id($pdo, $threadId);
} else {
    // Cliente acessa pelo ticket_id — a thread é criada automaticamente se não existir
    $ticketId = (int) ($request['ticket_id'] ?? 0);

    if ($ticketId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Parâmetro ticket_id obrigatório.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Garante que o chamado pertence ao cliente logado
    $ticket = portal_fetch_one(
        $pdo,
        'SELECT id, user_id FROM tickets WHERE id = :id AND user_id = :user_id LIMIT 1',
        ['id' => $ticketId, 'user_id' => (int) $user['id']]
    );

    if ($ticket === null) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Chamado não encontrado ou sem permissão.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $thread = portal_chat_thread_for_ticket($pdo, $ticketId, (int) $user['id'], true);
    $threadId = (int) ($thread['id'] ?? 0);
}

// ── Validação de acesso ───────────────────────────────────────────────────────
if ($thread === null || !portal_chat_can_access($user, $thread)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Conversa não encontrada ou sem permissão.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$threadId = (int) $thread['id'];

if ($action === 'read') {
    portal_chat_mark_read($pdo, $threadId, $user['account_type'], (int) ($_POST['message_id'] ?? 0));
    $pdo->commit();
    exit(json_encode(['ok' => true]));
}

if ($action === 'messages') {
    $rows = portal_chat_messages($pdo, $threadId, (int) ($_GET['after_id'] ?? 0));
    $files = $rows ? portal_chat_attachments_by_message($pdo, $threadId) : [];
    $messages = array_map(static fn(array $row): array => portal_chat_format_message(
        $row, (int) $user['id'], $files[(int) $row['id']] ?? []
    ), $rows);
    exit(json_encode(['ok' => true, 'thread' => array_intersect_key($thread,
        array_flip(['id', 'status', 'last_read_admin_at', 'last_read_client_at'])),
        'messages' => $messages], JSON_INVALID_UTF8_SUBSTITUTE));
}

$attachments = [];
try {
    $message = trim((string) ($_POST['message'] ?? ''));
    $key = (string) ($_POST['request_key'] ?? '');
    $actor = (int) $user['id'];
    $previous = portal_claim_request($pdo, $actor, $key, ['chat', $threadId, $message]);
    if ($previous === null) {
        $attachments = portal_store_uploaded_images();
        if ($message === '' && !$attachments) {
            throw new InvalidArgumentException('Escreva uma mensagem ou envie um arquivo.');
        }
        $id = portal_chat_send_message($pdo, $threadId, $user, $message !== '' ? $message : 'Arquivo anexado.');
        portal_chat_save_attachments($pdo, $id, $actor, $attachments);
        service_message($pdo,(int)$locked['id'],$user,'chat');
        portal_finish_request($pdo, $actor, $key, (string) $id);
    } else {
        $id = (int) $previous;
        $pdo->commit();
    }
    echo json_encode(['ok' => true, 'message_id' => $id]);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
        portal_discard_uploads($attachments);
    }
    $invalid = $error instanceof InvalidArgumentException;
    http_response_code($invalid ? 422 : 503);
    echo json_encode(['ok' => false, 'message' => $invalid ? $error->getMessage() : 'Falha no envio. Tente novamente.']);
}
