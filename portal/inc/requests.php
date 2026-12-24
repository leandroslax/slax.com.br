<?php
declare(strict_types=1);

// Mantém a identidade estável até o commit, inclusive em sessões simultâneas.
function portal_begin_ticket_write(PDO $pdo, array $user): void
{
    $pdo->beginTransaction();
    $fresh = portal_fetch_one($pdo, 'SELECT * FROM users WHERE id=:id LOCK IN SHARE MODE',
        ['id' => (int) $user['id']]);
    portal_authorize($fresh && portal_known_identity($fresh)
        && hash_equals((string) ($user['access_stamp'] ?? ''), portal_access_stamp($fresh)));
}

// A chave e o resultado são gravados na mesma transação da operação.
function portal_claim_request(PDO $pdo, int $actor, string $key, array $payload): ?string
{
    portal_authorize($pdo->inTransaction() && preg_match('/^[a-f0-9]{32}$/D', $key) === 1);
    foreach (portal_normalize_uploaded_files('images') as $file) {
        if ($file['error'] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size'] > 5242880) {
            throw new InvalidArgumentException('Falha no envio. Verifique o limite de 5 MB por arquivo.');
        }
        $payload[] = [$file['name'], hash_file('sha256', $file['tmp_name'])];
    }
    $hash = hash('sha256', serialize($payload));
    $params = ['actor' => $actor, 'token' => $key];
    portal_execute($pdo, 'INSERT INTO portal_requests(actor_id, request_key, payload_hash)
        VALUES (:actor, :token, :digest) ON DUPLICATE KEY UPDATE request_key = request_key',
        $params + ['digest' => $hash]);
    $row = portal_fetch_one($pdo, 'SELECT payload_hash, result_id FROM portal_requests
        WHERE actor_id=:actor AND request_key=:token FOR UPDATE', $params);
    if (!$row || $row['payload_hash'] !== $hash) {
        http_response_code(409);
        exit('Envio já utilizado com outro conteúdo. Recarregue a página.');
    }
    return $row['result_id'];
}

function portal_finish_request(PDO $pdo, int $actor, string $key, string $result): void
{
    portal_execute($pdo, 'UPDATE portal_requests SET result_id=:result WHERE actor_id=:actor AND request_key=:token',
        ['result' => $result, 'actor' => $actor, 'token' => $key]);
    $pdo->commit();
}

// O detalhe já bloqueou e autorizou o chamado. Só o primeiro envio notifica.
function portal_record_reply(PDO $pdo, array $ticket, array $user, string $message, bool $internal): array
{
    $files = [];
    $id = (int) $ticket['id'];
    $actor = (int) $user['id'];
    $key = (string) ($_POST['request_key'] ?? '');
    $url = './ticket.php?id=' . urlencode($ticket['public_id']);
    try {
        if (portal_claim_request($pdo, $actor, $key, ['reply', $id, $internal, $message]) !== null) {
            $pdo->commit();
            portal_flash('success', 'Resposta já registrada.');
            portal_redirect($url);
        }
        $files = portal_store_uploaded_images();
        if ($message === '' && !$files) {
            throw new InvalidArgumentException('Escreva uma mensagem ou anexe um arquivo.');
        }
        portal_execute($pdo, 'INSERT INTO ticket_comments
            (ticket_id, user_id, author_name, author_role, body, is_internal, created_at)
            VALUES (:ticket, :actor, :name, :role, :body, :internal, NOW())', [
                'ticket' => $id, 'actor' => $actor, 'name' => $user['full_name'],
                'role' => $user['account_type'], 'internal' => (int) $internal,
                'body' => $message !== '' ? $message : 'Arquivo anexado.',
            ]);
        $comment = (int) $pdo->lastInsertId();
        portal_save_attachments($pdo, $id, $comment, $actor, $files);
        portal_execute($pdo, 'UPDATE tickets SET updated_at=NOW() WHERE id=:id', ['id' => $id]);
        if (!$internal) service_message($pdo,$id,$user,'portal');
        portal_log_ticket_activity($pdo, $id, $actor, $internal ? 'internal_note' : 'public_reply',
            $internal ? 'Nota interna adicionada.' : 'Resposta pública registrada.');
        portal_finish_request($pdo, $actor, $key, (string) $comment);
        return $files;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
            portal_discard_uploads($files);
        }
        portal_flash('error', $error instanceof InvalidArgumentException ? $error->getMessage() : 'Falha ao registrar a resposta. Confira o histórico.');
        portal_redirect($url);
    }
}
