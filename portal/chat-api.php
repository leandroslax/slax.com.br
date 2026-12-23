<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

$user = portal_require_login();
$method = $_SERVER['REQUEST_METHOD'];
$request = $method === 'POST' ? $_POST : $_GET;
$action = (string) ($request['action'] ?? 'messages');
if ($method === 'POST' && $action === 'send') {
    portal_verify_csrf();
} elseif ($method !== 'GET' || $action !== 'messages') {
    http_response_code(405);
    exit(json_encode(['ok' => false]));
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

// ── Busca mensagens ───────────────────────────────────────────────────────────
if ($action === 'messages') {
    $afterId = (int) ($_GET['after_id'] ?? 0);
    $messageRows = portal_chat_messages($pdo, $threadId, $afterId);
    $attachmentsByMessage = [];
    try {
        $attachmentsByMessage = portal_chat_attachments_by_message($pdo, $threadId);
    } catch (Throwable) {
        $attachmentsByMessage = [];
    }
    $messages = array_map(
        static fn(array $message): array => portal_chat_format_message(
            $message,
            (int) $user['id'],
            $attachmentsByMessage[(int) $message['id']] ?? []
        ),
        $messageRows
    );
    portal_chat_mark_read($pdo, $threadId, (string) $user['account_type']);

    echo json_encode([
        'ok' => true,
        'thread' => [
            'id' => $threadId,
            'status' => $thread['status'],
            'last_read_admin_at' => $thread['last_read_admin_at'] ?? null,
            'last_read_client_at' => $thread['last_read_client_at'] ?? null,
        ],
        'messages' => $messages,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Envia mensagem ────────────────────────────────────────────────────────────
if ($action === 'send') {
    $message = trim((string) ($_POST['message'] ?? ''));
    $attachments = [];

    try {
        $attachments = portal_store_uploaded_images('images', 4, 5_242_880);
    } catch (Throwable $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        if ($message === '' && $attachments === []) {
            throw new RuntimeException('Escreva uma mensagem ou envie pelo menos uma imagem.');
        }
        $messageId = portal_chat_send_message($pdo, $threadId, $user, $message);
        if ($attachments !== []) {
            portal_chat_save_attachments($pdo, $messageId, (int) $user['id'], $attachments);
        }
        $attachmentMap = [];
        try {
            $attachmentMap = portal_chat_attachments_by_message($pdo, $threadId);
        } catch (Throwable) {
            $attachmentMap = [];
        }
        $payload = array_map(
            static fn(array $item): array => portal_chat_format_message(
                $item,
                (int) $user['id'],
                $attachmentMap[(int) $item['id']] ?? []
            ),
            portal_chat_messages($pdo, $threadId, $messageId - 1)
        );
        portal_chat_mark_read($pdo, $threadId, (string) $user['account_type']);

        echo json_encode(['ok' => true, 'messages' => $payload], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'message' => 'Ação inválida.'], JSON_UNESCAPED_UNICODE);
