<?php
declare(strict_types=1);
require_once __DIR__.'/classification.php';
require_once __DIR__.'/service.php';

function portal_db(array $config): PDO
{
    static $pdo = null;
    static $signature = null;

    if (
        trim((string) ($config['host'] ?? '')) === '' ||
        trim((string) ($config['name'] ?? '')) === '' ||
        trim((string) ($config['user'] ?? '')) === ''
    ) {
        throw new RuntimeException('As credenciais do banco ainda não foram configuradas em portal/inc/config.php.');
    }

    $newSignature = md5(json_encode($config));

    if ($pdo instanceof PDO && $signature === $newSignature) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        $config['name'],
        $config['charset']
    );

    $pdo = new PDO($dsn, $config['user'], $config['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $timezone = trim((string) ($config['timezone'] ?? '-03:00'));
    if ($timezone !== '') {
        $stmt = $pdo->prepare('SET time_zone = :timezone');
        $stmt->execute(['timezone' => $timezone]);
    }

    $signature = $newSignature;

    return $pdo;
}

function portal_required_tables(): array
{
    return [
        'users',
        'sla_policies', 'service_snapshot', 'service_event',
        'tickets',
        'ticket_comments',
        'ticket_attachments',
        'ticket_email_messages',
        'portal_requests',
        'chat_threads',
        'chat_messages',
        'chat_message_attachments',
        'knowledge_clients',
        'knowledge_accesses',
        'knowledge_notes',
    ];
}

function portal_required_columns(): array
{
    return [
        'chat_threads' => ['ticket_id', 'client_user_id', 'last_read_admin_at', 'last_read_client_at', 'read_admin_id', 'read_client_id'],
        'chat_messages' => ['body'],
        'tickets' => ['assigned_to', 'closed_at', 'sla_due_at', 'closure_note', 'closure_requested_at', 'closure_due_at', 'closure_decision'],
        'ticket_time_entries' => ['started_at', 'ended_at', 'duration_minutes'],
        'chat_message_attachments' => ['message_id', 'file_name', 'file_path'],
        'knowledge_clients'        => ['company_name', 'created_by', 'created_at'],
        'knowledge_accesses'       => ['client_id', 'access_type', 'label', 'username', 'secret'],
        'knowledge_notes'          => ['client_id', 'title', 'body', 'author_id'],
    ];
}

function portal_schema_status(PDO $pdo): array
{
    $rows = portal_fetch_all($pdo, 'SHOW TABLES');
    $tableNames = [];

    foreach ($rows as $row) {
        $tableNames[] = (string) array_values($row)[0];
    }

    $existing = array_map('strtolower', $tableNames);
    $missing = [];

    foreach (portal_required_tables() as $table) {
        if (!in_array(strtolower($table), $existing, true)) {
            $missing[] = $table;
        }
    }

    $missingColumns = [];

    foreach (portal_required_columns() as $table => $columns) {
        if (in_array($table, $missing, true)) {
            continue;
        }

        $columnRows = portal_fetch_all($pdo, 'SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '`');
        $existingColumns = array_map(
            static fn(array $row): string => strtolower((string) ($row['Field'] ?? '')),
            $columnRows
        );

        foreach ($columns as $column) {
            if (!in_array(strtolower($column), $existingColumns, true)) {
                $missingColumns[] = $table . '.' . $column;
            }
        }
    }

    return [
        'ok' => $missing === [] && $missingColumns === [],
        'missing' => $missing,
        'missing_columns' => $missingColumns,
    ];
}

function portal_fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

function portal_fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function portal_execute(PDO $pdo, string $sql, array $params = []): bool
{
    $stmt = $pdo->prepare($sql);
    return $stmt->execute($params);
}

function portal_default_sla(PDO $pdo, string $priority): ?array
{
    $sla = portal_fetch_one(
        $pdo,
        'SELECT * FROM sla_policies WHERE client_id IS NULL AND is_active = 1 AND priority = :priority ORDER BY is_default DESC, id ASC LIMIT 1',
        ['priority' => $priority]
    );

    if ($sla !== null) {
        return $sla;
    }

    return portal_fetch_one(
        $pdo,
        'SELECT * FROM sla_policies WHERE client_id IS NULL AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1'
    );
}
