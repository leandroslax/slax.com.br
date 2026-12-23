<?php
declare(strict_types=1);

// ── Formata minutos em "Xh Ym" ───────────────────────────────────────────────
function portal_format_minutes(int $minutes): string
{
    if ($minutes <= 0) {
        return '0m';
    }

    $hours = intdiv($minutes, 60);
    $mins  = $minutes % 60;

    if ($hours > 0 && $mins > 0) {
        return sprintf('%dh %02dm', $hours, $mins);
    }

    if ($hours > 0) {
        return sprintf('%dh', $hours);
    }

    return sprintf('%dm', $mins);
}

// ── Retorna a entrada de tempo ativa (timer rodando) para um chamado ─────────
function portal_active_time_entry(PDO $pdo, int $ticketId): ?array
{
    return portal_fetch_one(
        $pdo,
        'SELECT te.*, u.full_name AS user_name
         FROM ticket_time_entries te
         INNER JOIN users u ON u.id = te.user_id
         WHERE te.ticket_id = :ticket_id AND te.ended_at IS NULL
         ORDER BY te.started_at DESC
         LIMIT 1',
        ['ticket_id' => $ticketId]
    );
}

// ── Inicia uma sessão de atendimento ─────────────────────────────────────────
function portal_start_time_entry(PDO $pdo, int $ticketId, int $userId): int
{
    // Encerra qualquer sessão aberta para este chamado antes de iniciar outra
    portal_stop_open_entries($pdo, $ticketId);

    portal_execute(
        $pdo,
        'INSERT INTO ticket_time_entries (ticket_id, user_id, started_at, created_at)
         VALUES (:ticket_id, :user_id, NOW(), NOW())',
        ['ticket_id' => $ticketId, 'user_id' => $userId]
    );

    return (int) $pdo->lastInsertId();
}

// ── Encerra uma sessão de atendimento pelo ID da entrada ──────────────────────
function portal_stop_time_entry(PDO $pdo, int $ticketId, int $entryId, string $note = ''): int
{
    $entry = portal_fetch_one(
        $pdo,
        'SELECT *,
                GREATEST(TIMESTAMPDIFF(MINUTE, started_at, NOW()), 1) AS elapsed_minutes
         FROM ticket_time_entries
         WHERE id = :id AND ticket_id = :ticket_id AND ended_at IS NULL
         LIMIT 1',
        ['id' => $entryId, 'ticket_id' => $ticketId]
    );

    if ($entry === null) {
        return 0;
    }

    $minutes = max(1, (int) ($entry['elapsed_minutes'] ?? 1));

    $statement = $pdo->prepare(
        'UPDATE ticket_time_entries
         SET ended_at = NOW(),
             duration_minutes = :duration,
             note = :note
         WHERE id = :id AND ticket_id = :ticket_id AND ended_at IS NULL'
    );
    $statement->execute([
        'ticket_id' => $ticketId,
        'duration' => $minutes,
        'note' => $note !== '' ? $note : null,
        'id' => $entryId,
    ]);

    return $statement->rowCount() === 1 ? $minutes : 0;
}

// ── Encerra todas as entradas abertas de um chamado ───────────────────────────
function portal_stop_open_entries(PDO $pdo, int $ticketId, string $note = ''): void
{
    $open = portal_fetch_all(
        $pdo,
        'SELECT id FROM ticket_time_entries WHERE ticket_id = :ticket_id AND ended_at IS NULL',
        ['ticket_id' => $ticketId]
    );

    foreach ($open as $entry) {
        portal_stop_time_entry($pdo, $ticketId, (int) $entry['id'], $note);
    }
}

// ── Lista todas as entradas de tempo de um chamado ───────────────────────────
function portal_ticket_time_entries(PDO $pdo, int $ticketId): array
{
    return portal_fetch_all(
        $pdo,
        'SELECT te.*, u.full_name AS user_name
         FROM ticket_time_entries te
         INNER JOIN users u ON u.id = te.user_id
         WHERE te.ticket_id = :ticket_id
         ORDER BY te.started_at ASC',
        ['ticket_id' => $ticketId]
    );
}

// ── Total de minutos registrados num chamado ──────────────────────────────────
function portal_ticket_total_minutes(PDO $pdo, int $ticketId): int
{
    $row = portal_fetch_one(
        $pdo,
        'SELECT COALESCE(SUM(duration_minutes), 0) AS total
         FROM ticket_time_entries
         WHERE ticket_id = :ticket_id AND ended_at IS NOT NULL',
        ['ticket_id' => $ticketId]
    );

    return (int) ($row['total'] ?? 0);
}

// ── Atribui chamado a um atendente ────────────────────────────────────────────
function portal_assign_ticket(PDO $pdo, int $ticketId, int $adminUserId): void
{
    portal_execute(
        $pdo,
        'UPDATE tickets
         SET assigned_to = :assigned_to,
             assigned_at = NOW(),
             updated_at  = NOW()
         WHERE id = :id',
        ['assigned_to' => $adminUserId, 'id' => $ticketId]
    );
}

// ── Dados de horas por chamado para relatório ─────────────────────────────────
function portal_time_report(PDO $pdo, ?string $from = null, ?string $to = null): array
{
    [$scope, $params] = portal_ticket_scope_sql();
    $where = 'te.ended_at IS NOT NULL' . $scope;

    if ($from !== null) {
        $where .= ' AND te.started_at >= :from';
        $params['from'] = $from . ' 00:00:00';
    }

    if ($to !== null) {
        $where .= ' AND te.started_at <= :to';
        $params['to'] = $to . ' 23:59:59';
    }

    return portal_fetch_all(
        $pdo,
        "SELECT
            t.public_id,
            t.subject,
            t.status,
            u_client.company_name,
            u_client.full_name AS client_name,
            u_admin.full_name  AS admin_name,
            te.started_at,
            te.ended_at,
            te.duration_minutes,
            te.note
         FROM ticket_time_entries te
         INNER JOIN tickets t        ON t.id = te.ticket_id
         INNER JOIN users u_client   ON u_client.id = t.user_id
         INNER JOIN users u_admin    ON u_admin.id  = te.user_id
         WHERE {$where}
         ORDER BY te.started_at DESC",
        $params
    );
}

// ── Sessões abertas no período/instante atual ────────────────────────────────
function portal_open_time_entries(PDO $pdo): array
{
    [$scope, $params] = portal_ticket_scope_sql();
    return portal_fetch_all(
        $pdo,
        "SELECT
            t.public_id,
            t.subject,
            t.status,
            u_client.company_name,
            u_admin.full_name AS admin_name,
            te.id,
            te.started_at,
            te.note,
            GREATEST(TIMESTAMPDIFF(MINUTE, te.started_at, NOW()), 1) AS elapsed_minutes
         FROM ticket_time_entries te
         INNER JOIN tickets t      ON t.id = te.ticket_id
         INNER JOIN users u_client ON u_client.id = t.user_id
         INNER JOIN users u_admin  ON u_admin.id = te.user_id
         WHERE te.ended_at IS NULL{$scope}
         ORDER BY te.started_at DESC",
        $params
    );
}

// ── Resumo de horas por chamado ───────────────────────────────────────────────
function portal_time_summary_by_ticket(PDO $pdo, ?string $from = null, ?string $to = null): array
{
    [$scope, $params] = portal_ticket_scope_sql();
    $where = 'te.ended_at IS NOT NULL' . $scope;

    if ($from !== null) {
        $where .= ' AND te.started_at >= :from';
        $params['from'] = $from . ' 00:00:00';
    }

    if ($to !== null) {
        $where .= ' AND te.started_at <= :to';
        $params['to'] = $to . ' 23:59:59';
    }

    return portal_fetch_all(
        $pdo,
        "SELECT
            t.public_id,
            t.subject,
            t.status,
            u.company_name,
            COUNT(te.id) AS session_count,
            SUM(te.duration_minutes) AS total_minutes,
            MAX(te.ended_at) AS last_ended_at
         FROM ticket_time_entries te
         INNER JOIN tickets t ON t.id = te.ticket_id
         INNER JOIN users u ON u.id = t.user_id
         WHERE {$where}
         GROUP BY t.id, t.public_id, t.subject, t.status, u.company_name
         ORDER BY total_minutes DESC, last_ended_at DESC",
        $params
    );
}

// ── Resumo de horas por cliente para faturamento ──────────────────────────────
function portal_billing_summary(PDO $pdo, ?string $from = null, ?string $to = null): array
{
    [$scope, $params] = portal_ticket_scope_sql();
    $where = 'te.ended_at IS NOT NULL' . $scope;

    if ($from !== null) {
        $where .= ' AND te.started_at >= :from';
        $params['from'] = $from . ' 00:00:00';
    }

    if ($to !== null) {
        $where .= ' AND te.started_at <= :to';
        $params['to'] = $to . ' 23:59:59';
    }

    return portal_fetch_all(
        $pdo,
        "SELECT
            u.company_name,
            u.full_name,
            u.email,
            COUNT(DISTINCT t.id)         AS ticket_count,
            COUNT(te.id)                 AS session_count,
            SUM(te.duration_minutes)     AS total_minutes
         FROM ticket_time_entries te
         INNER JOIN tickets t ON t.id = te.ticket_id
         INNER JOIN users u   ON u.id = t.user_id
         WHERE {$where}
         GROUP BY u.id
         ORDER BY total_minutes DESC",
        $params
    );
}
