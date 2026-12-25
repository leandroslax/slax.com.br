<?php
declare(strict_types=1);

/**
 * Portal v2 — funções de apresentação e domínio usadas pela nova interface
 * (shell, dashboard, fila, detalhe do chamado, busca e notificações).
 *
 * Todas as funções são tolerantes a falhas de schema: se uma tabela nova ainda
 * não tiver sido migrada, a interface continua funcionando.
 */

function portal_connection(): PDO
{
    $config = $GLOBALS['portal_app_config'] ?? [];
    return portal_db(is_array($config) ? ($config['db'] ?? []) : []);
}

/* ── Identidade visual ─────────────────────────────────────────────────── */

function portal_initials(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '?';
    }

    $parts = preg_split('/\s+/', $name) ?: [];
    $first = mb_substr((string) ($parts[0] ?? ''), 0, 1);
    $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

    return mb_strtoupper($first . $last);
}

function portal_avatar_tone(string $seed): string
{
    $hash = crc32($seed);
    return 'tone-' . ($hash % 6);
}

function portal_status_short(string $status): string
{
    return match ($status) {
        'open' => 'Aberto',
        'in_progress' => 'Em andamento',
        'waiting_client' => 'Aguardando cliente',
        'waiting_vendor' => 'Aguardando terceiros',
        'resolved' => 'Em validação',
        'closed' => 'Fechado',
        default => ucfirst(str_replace('_', ' ', $status)),
    };
}

function portal_role_label(?string $role): string
{
    $roles = portal_roles();
    return $roles[(string) $role] ?? 'Analista';
}

function portal_relative_time(?string $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    try {
        $date = new DateTimeImmutable($value);
    } catch (Throwable) {
        return '—';
    }

    $now = new DateTimeImmutable('now');
    $seconds = $now->getTimestamp() - $date->getTimestamp();

    if ($seconds < 0) {
        return 'agora';
    }
    if ($seconds < 60) {
        return 'agora';
    }
    if ($seconds < 3600) {
        return 'há ' . intdiv($seconds, 60) . ' min';
    }
    if ($seconds < 86400) {
        return 'há ' . intdiv($seconds, 3600) . ' h';
    }
    if ($seconds < 172800) {
        return 'ontem';
    }
    if ($seconds < 604800) {
        return 'há ' . intdiv($seconds, 86400) . ' dias';
    }

    return $date->format('d/m/Y');
}

function portal_human_short_duration(int $seconds): string
{
    $seconds = max(0, $seconds);
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    if ($days > 0) {
        return $days . 'd ' . $hours . 'h';
    }
    if ($hours > 0) {
        return $hours . 'h ' . $minutes . 'm';
    }

    return max(1, $minutes) . ' min';
}

/* ── SLA ───────────────────────────────────────────────────────────────── */

/**
 * Retorna um estado de SLA pronto para a interface:
 * state: ok | warning | overdue | done | none
 * percent: 0-100 de tempo consumido da janela do SLA
 * label: "6h 12m restantes", "Atrasado há 2h", "Encerrado", "Sem SLA"
 */
function portal_sla_status(?string $dueAt, ?string $createdAt, string $status): array
{
    if (in_array($status, ['resolved', 'closed'], true)) {
        return [
            'state' => 'done',
            'label' => $status === 'closed' ? 'Encerrado' : 'Resolvido',
            'percent' => 100,
            'seconds' => null,
        ];
    }

    if ($dueAt === null || $dueAt === '') {
        return ['state' => 'none', 'label' => 'Sem prazo ativo', 'percent' => 0, 'seconds' => null];
    }

    try {
        $due = new DateTimeImmutable($dueAt);
        $start = $createdAt !== null && $createdAt !== ''
            ? new DateTimeImmutable($createdAt)
            : $due->modify('-4 hours');
    } catch (Throwable) {
        return ['state' => 'none', 'label' => 'Sem prazo ativo', 'percent' => 0, 'seconds' => null];
    }

    $now = new DateTimeImmutable('now');
    $remaining = $due->getTimestamp() - $now->getTimestamp();
    $window = max(60, $due->getTimestamp() - $start->getTimestamp());
    $elapsed = max(0, min($window, $now->getTimestamp() - $start->getTimestamp()));
    $percent = (int) round($elapsed / $window * 100);

    if ($remaining < 0) {
        return [
            'state' => 'overdue',
            'label' => 'Atrasado há ' . portal_human_short_duration(abs($remaining)),
            'percent' => 100,
            'seconds' => $remaining,
        ];
    }

    if ($remaining <= 7200) {
        return [
            'state' => 'warning',
            'label' => 'Faltam ' . portal_human_short_duration($remaining),
            'percent' => $percent,
            'seconds' => $remaining,
        ];
    }

    return [
        'state' => 'ok',
        'label' => portal_human_short_duration($remaining) . ' restantes',
        'percent' => $percent,
        'seconds' => $remaining,
    ];
}

/**
 * HTML do medidor de SLA (usado em tabelas, cards e sidebar).
 */
function portal_sla_html(?string $dueAt, ?string $createdAt, string $status, string $extraClass = ''): string
{
    $sla = portal_sla_status($dueAt, $createdAt, $status);
    $state = (string) $sla['state'];
    $percent = (int) $sla['percent'];

    return '<div class="p-sla is-' . portal_e($state) . ($extraClass !== '' ? ' ' . portal_e($extraClass) : '') . '"'
        . ' data-deadline="' . portal_e((string) $dueAt) . '"'
        . ' data-created="' . portal_e((string) $createdAt) . '"'
        . ' data-status="' . portal_e($status) . '">'
        . '<div class="p-sla-top"><span>SLA</span><strong>' . portal_e((string) $sla['label']) . '</strong></div>'
        . '<div class="p-sla-bar"><span style="width:' . $percent . '%"></span></div>'
        . '</div>';
}

/* ── Tags ──────────────────────────────────────────────────────────────── */

function portal_all_tags(PDO $pdo): array
{
    try {
        return portal_fetch_all($pdo, 'SELECT id, name, slug, color FROM tags ORDER BY name');
    } catch (Throwable) {
        return [];
    }
}

function portal_ticket_tags(PDO $pdo, int $ticketId): array
{
    try {
        return portal_fetch_all(
            $pdo,
            'SELECT tg.id, tg.name, tg.slug, tg.color
             FROM tags tg
             INNER JOIN ticket_tags tt ON tt.tag_id = tg.id
             WHERE tt.ticket_id = :id
             ORDER BY tg.name',
            ['id' => $ticketId]
        );
    } catch (Throwable) {
        return [];
    }
}

function portal_set_ticket_tags(PDO $pdo, int $ticketId, array $tagIds): void
{
    $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds), fn(int $id): bool => $id > 0)));

    $own = !$pdo->inTransaction();
    try {
        if ($own) { $pdo->beginTransaction(); }
        portal_execute($pdo, 'DELETE FROM ticket_tags WHERE ticket_id = :id', ['id' => $ticketId]);

        if ($tagIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($tagIds), '?'));
            $valid = $pdo->prepare("SELECT id FROM tags WHERE id IN ({$placeholders})");
            $valid->execute($tagIds);

            $insert = $pdo->prepare('INSERT INTO ticket_tags (ticket_id, tag_id) VALUES (:ticket_id, :tag_id)');
            foreach ($valid->fetchAll(PDO::FETCH_COLUMN) as $tagId) {
                $insert->execute(['ticket_id' => $ticketId, 'tag_id' => (int) $tagId]);
            }
        }

        if ($own) { $pdo->commit(); }
    } catch (Throwable $error) {
        if (!$own) { throw $error; }
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

/* ── Respostas rápidas ─────────────────────────────────────────────────── */

function portal_canned_responses(PDO $pdo): array
{
    try {
        return portal_fetch_all(
            $pdo,
            'SELECT id, title, body, category FROM canned_responses WHERE is_active = 1 ORDER BY category, title'
        );
    } catch (Throwable) {
        return [];
    }
}

/* ── Trilha de atividade ───────────────────────────────────────────────── */

function portal_log_ticket_activity(PDO $pdo, int $ticketId, ?int $userId, string $action, string $detail): void
{
    $userName = 'Sistema';
    if ($userId !== null && $userId > 0) {
        try {
            $row = portal_fetch_one($pdo, 'SELECT full_name FROM users WHERE id = :id LIMIT 1', ['id' => $userId]);
            $userName = $row['full_name'] ?? 'Sistema';
        } catch (Throwable) {
            $userName = 'Sistema';
        }
    }

    portal_execute(
        $pdo,
        'INSERT INTO ticket_activity (ticket_id, user_id, user_name, action, detail, created_at)
         VALUES (:ticket_id, :user_id, :user_name, :action, :detail, NOW())',
        [
            'ticket_id' => $ticketId,
            'user_id' => $userId,
            'user_name' => $userName,
            'action' => $action,
            'detail' => mb_substr($detail, 0, 500),
        ]
    );
}

function portal_ticket_activity(PDO $pdo, int $ticketId, int $limit = 50): array
{
    try {
        return portal_fetch_all(
            $pdo,
            'SELECT id, user_name, action, detail, created_at
             FROM ticket_activity
             WHERE ticket_id = :id
             ORDER BY created_at DESC, id DESC
             LIMIT ' . max(1, min(200, $limit)),
            ['id' => $ticketId]
        );
    } catch (Throwable) {
        return [];
    }
}

/* ── Notificações ──────────────────────────────────────────────────────── */

function portal_notifications(PDO $pdo, bool $isAdmin, int $userId): array
{
    $items = [];

    try {
        if ($isAdmin) {
            [$scopeSql, $scopeParams] = portal_ticket_scope_sql('t');

            $counts = portal_fetch_one(
                $pdo,
                "SELECT
                    SUM(t.status NOT IN ('resolved','closed') AND t.sla_due_at IS NOT NULL AND t.sla_due_at < NOW()) AS overdue,
                    SUM(t.status NOT IN ('resolved','closed') AND t.sla_due_at IS NOT NULL AND t.sla_due_at >= NOW() AND t.sla_due_at <= DATE_ADD(NOW(), INTERVAL 2 HOUR)) AS due_soon,
                    SUM(t.status NOT IN ('resolved','closed') AND t.assigned_to IS NULL) AS unassigned,
                    SUM(t.status IN ('waiting_client','resolved') AND t.updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS waiting
                 FROM tickets t
                 WHERE 1 = 1" . $scopeSql,
                $scopeParams
            ) ?? [];

            if ((int) ($counts['overdue'] ?? 0) > 0) {
                $items[] = [
                    'tone' => 'danger',
                    'title' => (int) $counts['overdue'] . ' chamado(s) com SLA vencido',
                    'detail' => 'Priorize a retomada antes de abrir nova frente.',
                    'path' => 'admin/tickets.php?sla=overdue',
                ];
            }
            if ((int) ($counts['due_soon'] ?? 0) > 0) {
                $items[] = [
                    'tone' => 'warning',
                    'title' => (int) $counts['due_soon'] . ' chamado(s) vencendo em até 2h',
                    'detail' => 'SLA próximo do limite. Verifique a fila.',
                    'path' => 'admin/tickets.php?sla=due_today',
                ];
            }
            if ((int) ($counts['unassigned'] ?? 0) > 0) {
                $items[] = [
                    'tone' => 'info',
                    'title' => (int) $counts['unassigned'] . ' chamado(s) sem responsável',
                    'detail' => 'Distribua a fila para evitar atraso na primeira resposta.',
                    'path' => 'admin/tickets.php?analyst=__none__&tab=open',
                ];
            }
            if ((int) ($counts['waiting'] ?? 0) > 0) {
                $items[] = [
                    'tone' => 'neutral',
                    'title' => (int) $counts['waiting'] . ' chamado(s) aguardando cliente há +24h',
                    'detail' => 'Considere um lembrete ou follow-up.',
                    'path' => 'admin/tickets.php?tab=waiting_client',
                ];
            }
        } else {
            $counts = portal_fetch_one(
                $pdo,
                "SELECT
                    SUM(status IN ('waiting_client','resolved')) AS action_needed,
                    SUM(status = 'closed' AND closed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) AS recently_closed
                 FROM tickets
                 WHERE user_id = :uid",
                ['uid' => $userId]
            ) ?? [];

            if ((int) ($counts['action_needed'] ?? 0) > 0) {
                $items[] = [
                    'tone' => 'warning',
                    'title' => (int) $counts['action_needed'] . ' chamado(s) aguardando você',
                    'detail' => 'Responda ou valide o encerramento para seguirmos.',
                    'path' => 'tickets.php?tab=waiting_client',
                ];
            }
            if ((int) ($counts['recently_closed'] ?? 0) > 0) {
                $items[] = [
                    'tone' => 'success',
                    'title' => (int) $counts['recently_closed'] . ' chamado(s) encerrado(s) nos últimos 7 dias',
                    'detail' => 'Consulte o histórico e avalie o atendimento.',
                    'path' => 'tickets.php?tab=closed',
                ];
            }
        }

        if (function_exists('portal_chat_unread_total_for_admin')) {
            $unread = $isAdmin
                ? portal_chat_unread_total_for_admin($pdo)
                : portal_chat_unread_total_for_client($pdo, $userId);

            if ((int) $unread > 0) {
                $items[] = [
                    'tone' => 'brand',
                    'title' => (int) $unread . ' mensagem(ns) não lida(s) no chat',
                    'detail' => 'Continue a conversa em tempo real.',
                    'path' => $isAdmin ? 'admin/chat.php' : 'chat.php',
                ];
            }
        }
    } catch (Throwable) {
        // Notificações são complementares.
    }

    $count = 0;
    foreach ($items as $item) {
        preg_match('/^(\d+)\b/', (string) $item['title'], $quantity);
        $count += (int) ($quantity[1] ?? 0);
    }

    return ['items' => $items, 'count' => $count];
}

/* ── Busca global ──────────────────────────────────────────────────────── */

function portal_global_search(PDO $pdo, string $term): array
{
    portal_require_login();
    $isAdmin = portal_is_admin();
    [$scopeSql, $scopeParams] = portal_ticket_scope_sql();
    $term = trim($term);
    if (mb_strlen($term) < 2) {
        return ['term' => $term, 'total' => 0, 'groups' => []];
    }

    $like = '%' . $term . '%';
    $groups = [];

    try {
        if ($isAdmin) {
            $tickets = portal_fetch_all(
                $pdo,
                "SELECT t.public_id, t.subject, t.status, t.priority, t.updated_at, u.company_name
                 FROM tickets t
                 INNER JOIN users u ON u.id = t.user_id
                 WHERE (t.public_id LIKE :q1 OR t.subject LIKE :q2 OR t.description LIKE :q3 OR u.company_name LIKE :q4){$scopeSql}
                 ORDER BY t.updated_at DESC LIMIT 10",
                $scopeParams + ['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like]
            );

            $clients = portal_can_register_clients() ? portal_fetch_all(
                $pdo,
                "SELECT id, full_name, company_name, email
                 FROM users
                 WHERE account_type = 'client'
                   AND (full_name LIKE :q1 OR company_name LIKE :q2 OR email LIKE :q3)
                 ORDER BY company_name LIMIT 8",
                ['q1' => $like, 'q2' => $like, 'q3' => $like]
            ) : [];

            $notes = [];
            if (portal_admin_route_allowed('conhecimento.php','GET')) {
                try {
                    $notes = portal_fetch_all(
                        $pdo,
                        'SELECT id, title, updated_at FROM knowledge_notes WHERE title LIKE :q1 OR body LIKE :q2 ORDER BY updated_at DESC LIMIT 6',
                        ['q1' => $like, 'q2' => $like]
                    );
                } catch (Throwable) {
                    $notes = [];
                }
            }

            if ($tickets !== []) {
                $groups[] = ['label' => 'Chamados', 'type' => 'ticket', 'items' => $tickets];
            }
            if ($clients !== []) {
                $groups[] = ['label' => 'Clientes', 'type' => 'client', 'items' => $clients];
            }
            if ($notes !== []) {
                $groups[] = ['label' => 'Base de conhecimento', 'type' => 'note', 'items' => $notes];
            }
        } else {
            $tickets = portal_fetch_all(
                $pdo,
                'SELECT t.public_id, t.subject, t.status, t.priority, t.updated_at, u.company_name
                 FROM tickets t
                 INNER JOIN users u ON u.id = t.user_id
                 WHERE 1 = 1' . $scopeSql . '
                   AND (t.public_id LIKE :q1 OR t.subject LIKE :q2 OR t.description LIKE :q3)
                 ORDER BY t.updated_at DESC LIMIT 12',
                $scopeParams + ['q1' => $like, 'q2' => $like, 'q3' => $like]
            );

            if ($tickets !== []) {
                $groups[] = ['label' => 'Meus chamados', 'type' => 'ticket', 'items' => $tickets];
            }
        }
    } catch (Throwable) {
        return ['term' => $term, 'total' => 0, 'groups' => []];
    }

    $total = 0;
    foreach ($groups as $group) {
        $total += count($group['items']);
    }

    return ['term' => $term, 'total' => $total, 'groups' => $groups];
}

/* ── CSAT ──────────────────────────────────────────────────────────────── */

function portal_csat_label(?int $score): string
{
    return match ($score) {
        1 => 'Muito insatisfeito',
        2 => 'Insatisfeito',
        3 => 'Neutro',
        4 => 'Satisfeito',
        5 => 'Muito satisfeito',
        default => 'Sem avaliação',
    };
}

// Filter choices come only from visible tickets, independent of the selected period.
function portal_filter_people(PDO $db,string $dimension): array
{
    if (!portal_is_admin()) return [];
    [$scope,$params]=portal_ticket_scope_sql();
    $sql=match ($dimension) {
        'client'=>"SELECT DISTINCT u.id,u.company_name AS label
            FROM tickets t JOIN users u ON u.id=t.user_id
            WHERE u.account_type='client' AND u.is_active=1{$scope} ORDER BY label,u.id",
        'technician'=>"SELECT DISTINCT u.id,u.full_name AS label
            FROM tickets t JOIN users u ON u.id=t.assigned_to
            WHERE u.account_type='admin' AND u.is_active=1{$scope} ORDER BY label,u.id",
    };
    $people=[];
    foreach (portal_fetch_all($db,$sql,$params) as $row) {
        $people[$row['id']]=$row['label'] ?: 'Sem nome';
    }
    return $people;
}
