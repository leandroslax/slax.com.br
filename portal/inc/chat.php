<?php
declare(strict_types=1);

// ── Busca ou cria thread vinculada a um ticket específico ─────────────────────
function portal_chat_thread_for_ticket(PDO $pdo, int $ticketId, int $clientUserId, bool $createIfMissing = true): ?array
{
    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    $thread = portal_fetch_one(
        $pdo,
        'SELECT ct.*, t.user_id, t.assigned_to, t.category, u.full_name AS client_name, u.company_name, u.email
         FROM chat_threads ct
         INNER JOIN users u ON u.id = ct.client_user_id
         INNER JOIN tickets t ON t.id = ct.ticket_id AND t.user_id = ct.client_user_id
         WHERE ct.ticket_id = :ticket_id AND ct.client_user_id = :client_user_id' . $scopeSql . '
         LIMIT 1',
        $scopeParams + ['ticket_id' => $ticketId, 'client_user_id' => $clientUserId]
    );

    if ($thread !== null || !$createIfMissing) {
        return $thread;
    }

    try {
        portal_execute(
            $pdo,
            'INSERT INTO chat_threads (ticket_id, client_user_id, status, last_message_at, created_at, updated_at)
             SELECT t.id, t.user_id, "open", NULL, NOW(), NOW()
             FROM tickets t
             WHERE t.id = :ticket_id AND t.user_id = :client_user_id' . $scopeSql,
            $scopeParams + ['ticket_id' => $ticketId, 'client_user_id' => $clientUserId]
        );
    } catch (PDOException $exception) {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        if ($sqlState !== '23000' && $driverCode !== 1062) {
            throw $exception;
        }
    }

    return portal_chat_thread_for_ticket($pdo, $ticketId, $clientUserId, false);
}

// ── Busca thread pelo ID (uso admin) ─────────────────────────────────────────
function portal_chat_thread_by_id(PDO $pdo, int $threadId): ?array
{
    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    return portal_fetch_one(
        $pdo,
        'SELECT ct.*, t.user_id, t.assigned_to, t.category, u.full_name AS client_name, u.company_name, u.email,
                t.public_id AS ticket_public_id, t.subject AS ticket_subject
         FROM chat_threads ct
         INNER JOIN users u ON u.id = ct.client_user_id
         INNER JOIN tickets t ON t.id = ct.ticket_id AND t.user_id = ct.client_user_id
         WHERE ct.id = :id' . $scopeSql . '
         LIMIT 1',
        $scopeParams + ['id' => $threadId]
    );
}

// ── Lista todas as threads para o painel admin ────────────────────────────────
function portal_chat_threads_for_admin(PDO $pdo): array
{
    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    return portal_fetch_all(
        $pdo,
        'SELECT
            ct.*,
            u.full_name AS client_name,
            u.company_name,
            u.email,
            t.public_id AS ticket_public_id,
            t.subject AS ticket_subject,
            t.status AS ticket_status,
            (
                SELECT cm.body
                FROM chat_messages cm
                WHERE cm.thread_id = ct.id
                ORDER BY cm.id DESC
                LIMIT 1
            ) AS last_message_body,
            (
                SELECT cm.sender_role
                FROM chat_messages cm
                WHERE cm.thread_id = ct.id
                ORDER BY cm.id DESC
                LIMIT 1
            ) AS last_message_role,
            (
                SELECT cm.sender_name
                FROM chat_messages cm
                WHERE cm.thread_id = ct.id
                ORDER BY cm.id DESC
                LIMIT 1
            ) AS last_message_name,
            (
                SELECT cm.created_at
                FROM chat_messages cm
                WHERE cm.thread_id = ct.id
                ORDER BY cm.id DESC
                LIMIT 1
            ) AS last_message_created_at,
            (
                SELECT COUNT(*)
                FROM chat_messages cm
                WHERE cm.thread_id = ct.id
                  AND BINARY cm.sender_role = BINARY "client"
                  AND (
                    ct.last_read_admin_at IS NULL
                    OR cm.created_at > ct.last_read_admin_at
                  )
            ) AS unread_count_admin,
            CASE
                WHEN ct.last_message_at IS NOT NULL
                 AND (ct.last_read_admin_at IS NULL OR ct.last_message_at > ct.last_read_admin_at)
                THEN 1
                ELSE 0
            END AS unread_for_admin
         FROM chat_threads ct
         INNER JOIN users u ON u.id = ct.client_user_id
         INNER JOIN tickets t ON t.id = ct.ticket_id AND t.user_id = ct.client_user_id
         WHERE 1 = 1' . $scopeSql . '
         ORDER BY unread_for_admin DESC, COALESCE(ct.last_message_at, ct.updated_at, ct.created_at) DESC, ct.id DESC',
        $scopeParams
    );
}

function portal_chat_unread_total_for_admin(PDO $pdo): int
{
    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    $row = portal_fetch_one(
        $pdo,
        'SELECT COUNT(*) AS total
         FROM chat_threads ct
         INNER JOIN tickets t ON t.id = ct.ticket_id AND t.user_id = ct.client_user_id
         WHERE EXISTS (
            SELECT 1
            FROM chat_messages cm
            WHERE cm.thread_id = ct.id
              AND BINARY cm.sender_role = BINARY "client"
              AND (
                ct.last_read_admin_at IS NULL
                OR cm.created_at > ct.last_read_admin_at
              )
         )' . $scopeSql,
        $scopeParams
    );

    return (int) ($row['total'] ?? 0);
}

function portal_chat_unread_total_for_client(PDO $pdo, int $clientUserId): int
{
    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    $row = portal_fetch_one(
        $pdo,
        'SELECT COUNT(*) AS total
         FROM chat_threads ct
         INNER JOIN tickets t ON t.id = ct.ticket_id AND t.user_id = ct.client_user_id
         WHERE ct.client_user_id = :client_user_id
           AND EXISTS (
              SELECT 1
              FROM chat_messages cm
              WHERE cm.thread_id = ct.id
                AND BINARY cm.sender_role = BINARY "admin"
                AND (
                  ct.last_read_client_at IS NULL
                  OR cm.created_at > ct.last_read_client_at
                )
           )' . $scopeSql,
        $scopeParams + ['client_user_id' => $clientUserId]
    );

    return (int) ($row['total'] ?? 0);
}

// ── Mensagens de uma thread ───────────────────────────────────────────────────
function portal_chat_messages(PDO $pdo, int $threadId, int $afterId = 0): array
{
    $sql = 'SELECT id, thread_id, sender_user_id, sender_role, sender_name, body, created_at
            FROM chat_messages
            WHERE thread_id = :thread_id';

    $params = ['thread_id' => $threadId];

    if ($afterId > 0) {
        $sql .= ' AND id > :after_id';
        $params['after_id'] = $afterId;
    }

    $sql .= ' ORDER BY id ASC';

    return portal_fetch_all($pdo, $sql, $params);
}

function portal_chat_attachments_by_message(PDO $pdo, int $threadId): array
{
    $rows = portal_fetch_all(
        $pdo,
        'SELECT cma.id, cma.message_id, cma.original_name, cma.file_name, cma.file_path, cma.mime_type, cma.file_size, cma.created_at
         FROM chat_message_attachments cma
         INNER JOIN chat_messages cm ON cm.id = cma.message_id
         WHERE cm.thread_id = :thread_id
         ORDER BY cma.created_at ASC, cma.id ASC',
        ['thread_id' => $threadId]
    );

    $grouped = [];
    foreach ($rows as $row) {
        $grouped[(int) $row['message_id']][] = $row;
    }

    return $grouped;
}

// ── Valida acesso à thread ────────────────────────────────────────────────────
function portal_chat_can_access(array $user, array $thread): bool
{
    return isset($thread['ticket_id'], $thread['user_id'], $thread['client_user_id'])
        && (int) $thread['ticket_id'] > 0
        && (int) $thread['user_id'] > 0
        && (int) $thread['client_user_id'] === (int) $thread['user_id']
        && portal_ticket_can_access($user, $thread);
}

// ── Envia mensagem ────────────────────────────────────────────────────────────
function portal_chat_send_message(PDO $pdo, int $threadId, array $user, string $body): int
{
    $trimmed = trim($body);

    if ($trimmed === '') {
        throw new RuntimeException('Escreva uma mensagem antes de enviar.');
    }

    $role = ($user['account_type'] ?? 'client') === 'admin' ? 'admin' : 'client';
    $markAdminRead = $role === 'admin' ? 1 : 0;
    $markClientRead = $role === 'client' ? 1 : 0;

    portal_execute(
        $pdo,
        'INSERT INTO chat_messages
        (thread_id, sender_user_id, sender_role, sender_name, body, created_at)
        VALUES
        (:thread_id, :sender_user_id, :sender_role, :sender_name, :body, NOW())',
        [
            'thread_id' => $threadId,
            'sender_user_id' => (int) $user['id'],
            'sender_role' => $role,
            'sender_name' => $user['full_name'],
            'body' => $trimmed,
        ]
    );

    $messageId = (int) $pdo->lastInsertId();

    portal_execute(
        $pdo,
        'UPDATE chat_threads
         SET status = "open",
             last_message_at = NOW(),
             last_read_admin_at = CASE WHEN :mark_admin_read = 1 THEN NOW() ELSE last_read_admin_at END,
             last_read_client_at = CASE WHEN :mark_client_read = 1 THEN NOW() ELSE last_read_client_at END,
             updated_at = NOW()
         WHERE id = :id',
        [
            'id' => $threadId,
            'mark_admin_read' => $markAdminRead,
            'mark_client_read' => $markClientRead,
        ]
    );

    return $messageId;
}

function portal_chat_mark_read(PDO $pdo, int $threadId, string $accountType): void
{
    if ($accountType === 'admin') {
        portal_execute(
            $pdo,
            'UPDATE chat_threads SET last_read_admin_at = NOW(), updated_at = updated_at WHERE id = :id',
            ['id' => $threadId]
        );
        return;
    }

    portal_execute(
        $pdo,
        'UPDATE chat_threads SET last_read_client_at = NOW(), updated_at = updated_at WHERE id = :id',
        ['id' => $threadId]
    );
}

function portal_chat_save_attachments(PDO $pdo, int $messageId, ?int $userId, array $attachments): void
{
    foreach ($attachments as $attachment) {
        portal_execute(
            $pdo,
            'INSERT INTO chat_message_attachments
            (message_id, uploaded_by_user_id, original_name, file_name, file_path, mime_type, file_size, created_at)
            VALUES
            (:message_id, :uploaded_by_user_id, :original_name, :file_name, :file_path, :mime_type, :file_size, NOW())',
            [
                'message_id' => $messageId,
                'uploaded_by_user_id' => $userId,
                'original_name' => $attachment['original_name'],
                'file_name' => $attachment['file_name'],
                'file_path' => $attachment['file_path'],
                'mime_type' => $attachment['mime_type'],
                'file_size' => $attachment['file_size'],
            ]
        );
    }
}

// ── Formata mensagem para o frontend ─────────────────────────────────────────
function portal_chat_format_message(array $message, int $currentUserId, array $attachments = []): array
{
    return [
        'id' => (int) $message['id'],
        'thread_id' => (int) $message['thread_id'],
        'sender_user_id' => (int) $message['sender_user_id'],
        'sender_role' => (string) $message['sender_role'],
        'sender_name' => (string) $message['sender_name'],
        'body' => (string) $message['body'],
        'created_at' => (string) $message['created_at'],
        'created_label' => portal_format_datetime((string) $message['created_at']),
        'is_self' => (int) $message['sender_user_id'] === $currentUserId,
        'attachments' => array_map(
            static fn(array $attachment): array => [
                'original_name' => (string) $attachment['original_name'],
                'file_name' => (string) $attachment['file_name'],
                'url' => portal_upload_public_path((string) $attachment['file_name']),
                'size_label' => portal_format_file_size((int) $attachment['file_size']),
            ],
            $attachments
        ),
    ];
}
