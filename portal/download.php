<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();
$name = (string) ($_GET['file'] ?? '');
$deny = static function (): never {
    http_response_code(404);
    exit('Arquivo não encontrado.');
};
if (strlen($name) > 255 || !preg_match('/^[A-Za-z0-9_.-]+$/D', $name)) {
    $deny();
}
$rows = portal_fetch_all($pdo, 'SELECT t.*, c.is_internal, a.mime_type, a.file_size
    FROM ticket_attachments a JOIN tickets t ON t.id=a.ticket_id
    JOIN ticket_comments c ON c.id=a.comment_id AND c.ticket_id=t.id WHERE BINARY a.file_name=:ticket
    UNION ALL
    SELECT t.*, 0, a.mime_type, a.file_size FROM chat_message_attachments a
    JOIN chat_messages m ON m.id=a.message_id JOIN chat_threads ct ON ct.id=m.thread_id
    JOIN tickets t ON t.id=ct.ticket_id AND t.user_id=ct.client_user_id WHERE BINARY a.file_name=:chat',
    ['ticket' => $name, 'chat' => $name]);
if (count($rows) !== 1 || !portal_ticket_can_access($user, $rows[0])
    || (!portal_is_admin() && (int) $rows[0]['is_internal'] !== 0)) {
    $deny();
}
foreach ([portal_upload_directory(), __DIR__ . '/uploads/tickets'] as $dir) {
    $path = $dir . '/' . $name;
    if (is_link($dir) || is_link($path)) {
        $deny();
    }
    if (is_file($path) && dirname(realpath($path)) === realpath($dir)) {
        $bytes = (string) file_get_contents($path, false, null, 0, 5242881);
        try {
            $mime = portal_attachment_mime($bytes, $name);
        } catch (InvalidArgumentException) {
            $deny();
        }
        if ($mime !== $rows[0]['mime_type'] || strlen($bytes) !== (int) $rows[0]['file_size']) {
            $deny();
        }
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . ($mime === 'text/plain' ? 'attachment' : 'inline') . '; filename="' . $name . '"');
        header('Content-Length: ' . strlen($bytes));
        exit($bytes);
    }
}
$deny();
