<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));

/* ── Parâmetros ──────────────────────────────────────────────────────────── */
$tab             = trim((string) ($_GET['tab'] ?? 'all'));
$filterSearch    = trim((string) ($_GET['q'] ?? ''));
$filterPriority  = trim((string) ($_GET['priority'] ?? ''));
$filterCategory  = trim((string) ($_GET['category'] ?? ''));
$filterAnalyst   = trim((string) ($_GET['analyst'] ?? ''));
$filterClient    = trim((string) ($_GET['client'] ?? ''));
$filterSla       = trim((string) ($_GET['sla'] ?? ''));
$filterTag       = trim((string) ($_GET['tag'] ?? ''));
$filterDateFrom  = trim((string) ($_GET['from'] ?? ''));
$filterDateTo    = trim((string) ($_GET['to'] ?? ''));
$view            = trim((string) ($_GET['view'] ?? 'list'));
$page            = max(1, (int) ($_GET['page'] ?? 1));
$perPage         = 25;

if (!in_array($view, ['list', 'kanban'], true)) {
    $view = 'list';
}

$tabs = [
    'all'            => ['label' => 'Todos',                 'statuses' => []],
    'open'           => ['label' => 'Abertos',               'statuses' => ['open']],
    'in_progress'    => ['label' => 'Em andamento',          'statuses' => ['in_progress']],
    'waiting_client' => ['label' => 'Aguardando cliente',    'statuses' => ['waiting_client']],
    'waiting_vendor' => ['label' => 'Aguardando terceiros',  'statuses' => ['waiting_vendor']],
    'resolved'       => ['label' => 'Resolvidos',            'statuses' => ['resolved']],
    'closed'         => ['label' => 'Fechados',              'statuses' => ['closed']],
];
if (!isset($tabs[$tab])) {
    $tab = 'all';
}

/* ── Ações em massa ──────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_update') {
    portal_verify_csrf();

    $ids = array_values(array_unique(array_filter(
        array_map('intval', (array) ($_POST['ticket_ids'] ?? [])),
        static fn(int $id): bool => $id > 0
    )));
    $bulkStatus   = trim((string) ($_POST['bulk_status'] ?? ''));
    $bulkReason = trim((string)($_POST['bulk_reason'] ?? ''));
    $bulkPriority = trim((string) ($_POST['bulk_priority'] ?? ''));
    $bulkAssignee = trim((string) ($_POST['bulk_assignee'] ?? ''));

    portal_authorize(in_array($bulkStatus, ['', 'open', 'in_progress', 'waiting_client', 'waiting_vendor'], true));
    $hasStatus   = $bulkStatus !== '' && isset(portal_statuses()[$bulkStatus]);
    $hasPriority = $bulkPriority !== '' && isset(portal_priorities()[$bulkPriority]);
    $hasAssignee = $bulkAssignee !== '';

    if ($ids === [] || (!$hasStatus && !$hasPriority && !$hasAssignee)) {
        portal_flash('error', 'Selecione ao menos um chamado e uma alteração para aplicar.');
    } else {
        [$scopeSql, $scopeParams] = portal_ticket_scope_sql('t');
        $idPlaceholders = [];
        $idParams = [];
        foreach ($ids as $index => $id) {
            $idPlaceholders[] = ':bulk_id' . $index;
            $idParams['bulk_id' . $index] = $id;
        }
        portal_begin_ticket_write($pdo, $user);
        $rows = portal_fetch_all(
            $pdo,
            "SELECT t.id, t.public_id, t.status, t.priority, t.category, t.closure_decision, t.assigned_to
             FROM tickets t
             WHERE t.id IN (" . implode(', ', $idPlaceholders) . ")" . $scopeSql . " ORDER BY t.id FOR UPDATE",
            array_merge($idParams, $scopeParams)
        );

        $assigneeId = $bulkAssignee === '__none__' ? null : (int) $bulkAssignee;
        portal_authorize(count($rows) === count($ids));
        portal_authorize(!$hasAssignee || portal_valid_assignee($pdo, $assigneeId));
        foreach ($rows as $row) {
            portal_authorize(portal_ticket_can_act($user, $row, 'bulk_update'));
            if ($hasStatus) {
                portal_authorize(!in_array($row['status'], ['resolved', 'closed'], true) && !portal_ticket_is_pending_closure($row));
            }
        }
        $updated = 0;

        foreach ($rows as $row) {
            $changes = [];
            $details = [];
            $params = ['id' => (int) $row['id']];

            if ($hasStatus && $bulkStatus !== (string) $row['status']) {
                portal_authorize($bulkStatus !== 'waiting_client' || ($bulkReason!=='' && mb_strlen($bulkReason)<=500));
                $changes[] = 'status = :status';
                $params['status'] = $bulkStatus;
                $details[] = 'status: ' . portal_status_short((string) $row['status']) . ' → ' . portal_status_short($bulkStatus);
            }

            if ($hasPriority && $bulkPriority !== (string) $row['priority']) {
                $changes[] = 'priority = :priority';
                $params['priority'] = $bulkPriority;
                $details[] = 'prioridade: ' . (portal_priorities()[(string) $row['priority']] ?? $row['priority']) . ' → ' . (portal_priorities()[$bulkPriority] ?? $bulkPriority);
            }

            if ($hasAssignee && $assigneeId !== (int) $row['assigned_to']) {
                $changes[] = 'assigned_to = :assigned_to';
                $changes[] = 'assigned_at = ' . ($assigneeId !== null ? 'NOW()' : 'NULL');
                $params['assigned_to'] = $assigneeId;
                $details[] = $assigneeId !== null ? 'responsável atualizado' : 'chamado sem responsável';
            }

            if ($changes === []) {
                continue;
            }

            $changes[] = 'updated_at = NOW()';
            $statement = $pdo->prepare('UPDATE tickets t SET ' . implode(', ', $changes) . ' WHERE id = :id' . $scopeSql);
            $statement->execute($params + $scopeParams);
            portal_authorize($statement->rowCount() === 1);
            portal_log_ticket_activity($pdo, (int) $row['id'], (int) $user['id'], 'bulk_update', 'Ação em massa — ' . implode('; ', $details));
            if (isset($params['status'])) service_change($pdo,(int)$row['id'],$bulkStatus,(int)$user['id'],$bulkStatus==='waiting_client'?$bulkReason:null);
            $updated++;
        }

        $pdo->commit();
        portal_flash($updated > 0 ? 'success' : 'info', $updated > 0
            ? $updated . ' chamado(s) atualizado(s) com sucesso.'
            : 'Nenhuma alteração foi necessária nos chamados selecionados.');
    }

    $redirect = array_filter([
        'tab' => $tab,
        'q' => $filterSearch,
        'priority' => $filterPriority,
        'category' => $filterCategory,
        'analyst' => $filterAnalyst,
        'client' => $filterClient,
        'sla' => $filterSla,
        'tag' => $filterTag,
        'from' => $filterDateFrom,
        'to' => $filterDateTo,
        'view' => $view,
        'page' => $page > 1 ? (string) $page : '',
    ], static fn($value): bool => $value !== '');

    portal_redirect('./tickets.php?' . http_build_query($redirect));
}

/* ── Contagens por status (respeita escopo) ──────────────────────────────── */
[$scopeSql, $scopeParams] = portal_ticket_scope_sql('t');
$counts = portal_fetch_all(
    $pdo,
    "SELECT t.status, COUNT(*) AS qty
     FROM tickets t
     INNER JOIN users u ON u.id = t.user_id
     WHERE 1 = 1" . $scopeSql . "
     GROUP BY t.status",
    $scopeParams
);
$countMap = ['all' => 0];
foreach ($counts as $row) {
    $countMap[(string) $row['status']] = (int) $row['qty'];
    $countMap['all'] += (int) $row['qty'];
}

/* ── Listas auxiliares ───────────────────────────────────────────────────── */
$filterTechnicians = portal_filter_people($pdo,'technician');
// Assignment targets have a separate policy from the ticket filters.
$analysts = portal_fetch_all(
    $pdo,
    "SELECT id, full_name, role FROM users WHERE account_type = 'admin' AND is_active = 1 ORDER BY full_name"
);
$clients = portal_fetch_all(
    $pdo,
    "SELECT DISTINCT u.company_name FROM users u INNER JOIN tickets t ON t.user_id = u.id
     WHERE u.account_type = 'client' AND u.is_active = 1{$scopeSql} ORDER BY u.company_name",
    $scopeParams
);
$tags = portal_all_tags($pdo);

/* ── Query principal ─────────────────────────────────────────────────────── */
$sql = "SELECT t.id, t.public_id, t.subject, t.category, t.priority, t.status,
               t.sla_due_at, t.created_at, t.updated_at,
               u.company_name, u.full_name AS client_name,
               a.full_name AS assigned_name, a.id AS assigned_id,
               (SELECT GROUP_CONCAT(tg.name ORDER BY tg.name SEPARATOR '|')
                FROM ticket_tags tt
                INNER JOIN tags tg ON tg.id = tt.tag_id
                WHERE tt.ticket_id = t.id) AS tag_list
        FROM tickets t
        INNER JOIN users u ON u.id = t.user_id
        LEFT JOIN users a ON a.id = t.assigned_to
        WHERE 1 = 1";
$params = [];

$activeStatuses = $tabs[$tab]['statuses'];
if ($activeStatuses !== []) {
    $placeholders = implode(', ', array_map(static fn($i) => ":s{$i}", array_keys($activeStatuses)));
    $sql .= " AND t.status IN ({$placeholders})";
    foreach ($activeStatuses as $i => $status) {
        $params["s{$i}"] = $status;
    }
}

if ($filterSearch !== '') {
    $sql .= ' AND (t.public_id LIKE :q1 OR t.subject LIKE :q2 OR t.description LIKE :q3 OR u.company_name LIKE :q4 OR u.full_name LIKE :q5)';
    $params['q1'] = '%' . $filterSearch . '%';
    $params['q2'] = '%' . $filterSearch . '%';
    $params['q3'] = '%' . $filterSearch . '%';
    $params['q4'] = '%' . $filterSearch . '%';
    $params['q5'] = '%' . $filterSearch . '%';
}
if ($filterPriority !== '') {
    $sql .= ' AND t.priority = :priority';
    $params['priority'] = $filterPriority;
}
if ($filterCategory !== '') {
    $sql .= ' AND t.category = :category';
    $params['category'] = $filterCategory;
}
if ($filterAnalyst === '__none__') {
    $sql .= ' AND t.assigned_to IS NULL';
} elseif ($filterAnalyst !== '') {
    $sql .= ' AND t.assigned_to = :analyst';
    $params['analyst'] = (int) $filterAnalyst;
}
if ($filterClient !== '') {
    $sql .= ' AND u.company_name = :client';
    $params['client'] = $filterClient;
}
if ($filterTag !== '') {
    $sql .= ' AND EXISTS (
        SELECT 1 FROM ticket_tags tt
        INNER JOIN tags tg ON tg.id = tt.tag_id
        WHERE tt.ticket_id = t.id AND tg.slug = :tag
    )';
    $params['tag'] = $filterTag;
}
if ($filterSla === 'overdue') {
    $sql .= " AND t.sla_due_at IS NOT NULL AND t.sla_due_at < NOW() AND t.status NOT IN ('resolved','closed')";
} elseif ($filterSla === 'due_today') {
    $sql .= " AND t.sla_due_at IS NOT NULL AND DATE(t.sla_due_at) = CURDATE() AND t.status NOT IN ('resolved','closed')";
} elseif ($filterSla === 'ok') {
    $sql .= " AND (t.sla_due_at IS NULL OR t.sla_due_at >= NOW() OR t.status IN ('resolved','closed'))";
}
if ($filterDateFrom !== '') {
    $sql .= ' AND DATE(t.created_at) >= :date_from';
    $params['date_from'] = $filterDateFrom;
}
if ($filterDateTo !== '') {
    $sql .= ' AND DATE(t.created_at) <= :date_to';
    $params['date_to'] = $filterDateTo;
}

[$scopeSql2, $scopeParams2] = portal_ticket_scope_sql('t');
$sql .= $scopeSql2;
$params = array_merge($params, $scopeParams2);

$sql .= " ORDER BY
            (t.sla_due_at IS NOT NULL AND t.sla_due_at < NOW() AND t.status NOT IN ('resolved','closed')) DESC,
            CASE t.priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END,
            t.updated_at DESC";

/* ── Paginação / Kanban ──────────────────────────────────────────────────── */
$totalTickets = 0;
$totalPages = 1;
$tickets = [];

if ($view === 'kanban') {
    $tickets = portal_fetch_all($pdo, $sql . ' LIMIT 120', $params);
    $totalTickets = count($tickets);
} else {
    $countSql = preg_replace('/^SELECT .+? FROM tickets t/s', 'SELECT COUNT(*) AS total FROM tickets t', $sql);
    $totalTickets = (int) (portal_fetch_all($pdo, $countSql, $params)[0]['total'] ?? 0);
    $totalPages = max(1, (int) ceil($totalTickets / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $tickets = portal_fetch_all($pdo, $sql . ' LIMIT :limit OFFSET :offset', array_merge($params, [
        'limit' => $perPage,
        'offset' => $offset,
    ]));
}

/* ── URLs preservando estado ────────────────────────────────────────────── */
$baseParams = array_filter([
    'tab' => $tab,
    'q' => $filterSearch,
    'priority' => $filterPriority,
    'category' => $filterCategory,
    'analyst' => $filterAnalyst,
    'client' => $filterClient,
    'sla' => $filterSla,
    'tag' => $filterTag,
    'from' => $filterDateFrom,
    'to' => $filterDateTo,
    'view' => $view,
], static fn($value): bool => $value !== '');

$listUrl = static function (array $overrides = []) use ($baseParams): string {
    $query = array_filter(array_merge($baseParams, $overrides), static fn($value): bool => $value !== '');
    return './tickets.php' . ($query !== [] ? '?' . http_build_query($query) : '');
};

/* ── Filtros ativos ─────────────────────────────────────────────────────── */
$activeFilters = [];
if ($filterSearch !== '') {
    $activeFilters['q'] = ['label' => 'Busca: "' . $filterSearch . '"'];
}
if ($filterPriority !== '') {
    $activeFilters['priority'] = ['label' => 'Prioridade: ' . (portal_priorities()[$filterPriority] ?? $filterPriority)];
}
if ($filterCategory !== '') {
    $activeFilters['category'] = ['label' => 'Categoria: ' . (portal_categories()[$filterCategory] ?? $filterCategory)];
}
if ($filterClient !== '') {
    $activeFilters['client'] = ['label' => 'Cliente: ' . $filterClient];
}
if ($filterSla !== '') {
    $slaLabels = ['overdue' => 'Em atraso', 'due_today' => 'Vence hoje', 'ok' => 'Dentro do prazo'];
    $activeFilters['sla'] = ['label' => 'SLA: ' . ($slaLabels[$filterSla] ?? $filterSla)];
}
if ($filterAnalyst !== '') {
    $analystName = $filterAnalyst === '__none__'
        ? 'Sem atendente'
        : ($filterTechnicians[$filterAnalyst] ?? 'Seleção indisponível');
    $activeFilters['analyst'] = ['label' => 'Responsável: ' . $analystName];
}
if ($filterTag !== '') {
    $tagName = array_values(array_filter($tags, static fn($t) => (string) $t['slug'] === $filterTag))[0]['name'] ?? $filterTag;
    $activeFilters['tag'] = ['label' => 'Tag: ' . $tagName];
}
if ($filterDateFrom !== '') {
    $activeFilters['from'] = ['label' => 'De: ' . date('d/m/Y', strtotime($filterDateFrom))];
}
if ($filterDateTo !== '') {
    $activeFilters['to'] = ['label' => 'Até: ' . date('d/m/Y', strtotime($filterDateTo))];
}
$hasFilters = $activeFilters !== [];

$kanbanColumns = [
    'open' => ['label' => 'Aberto', 'tone' => '#2563eb'],
    'in_progress' => ['label' => 'Em andamento', 'tone' => '#12b657'],
    'waiting_client' => ['label' => 'Aguardando cliente', 'tone' => '#f59e0b'],
    'waiting_vendor' => ['label' => 'Aguardando terceiros', 'tone' => '#8b5cf6'],
    'resolved' => ['label' => 'Resolvido', 'tone' => '#14b8a6'],
];

portal_render_start('Chamados', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/tickets.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Atendimento</p>
              <h1>Chamados</h1>
              <p class="portal-muted">Fila operacional com SLA, responsável e prioridade. Filtre, assuma e resolva sem perder o contexto.</p>
            </div>
            <div class="portal-page-actions">
              <span class="tkt-result-count"><?= $totalTickets ?> chamado<?= $totalTickets === 1 ? '' : 's' ?></span>
              <a class="button primary" href="./new-ticket.php">Novo chamado</a>
            </div>
          </div>

          <?php
            $scopeRole = portal_user_role();
            $scopeCategories = array_map(static fn($key) => portal_categories()[$key] ?? $key, portal_user_team_categories());
            if (in_array($scopeRole, ['analyst', 'manager', 'coordinator'], true)):
          ?>
          <div class="p-scope-note">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M12 11V17M12 7.5V8M12 21a9 9 0 1 1 0-18 9 9 0 0 1 0 18Z"/></svg>
            <span>
              <?php if ($scopeRole === 'analyst'): ?>
                Você está vendo <strong>sua fila de analista</strong><?= $scopeCategories ? ' — categorias: <strong>' . portal_e(implode(', ', $scopeCategories)) . '</strong>' : ' (chamados atribuídos a você)' ?>.
              <?php else: ?>
                Você está vendo os chamados da <strong>sua equipe</strong><?= $scopeCategories ? ' — categorias: <strong>' . portal_e(implode(', ', $scopeCategories)) . '</strong>' : '' ?>.
              <?php endif; ?>
            </span>
          </div>
          <?php endif; ?>

          <div class="p-list-panel">
            <div class="p-list-toolbar">
              <nav class="p-tabs" role="tablist" aria-label="Filtrar por status">
                <?php foreach ($tabs as $key => $def):
                    $qty = $key === 'all' ? ($countMap['all'] ?? 0) : array_sum(array_map(static fn($s) => $countMap[$s] ?? 0, $def['statuses']));
                    $isActive = $tab === $key;
                ?>
                  <a class="p-tab<?= $isActive ? ' is-active' : '' ?>" href="<?= portal_e($listUrl(['tab' => $key, 'page' => ''])) ?>" role="tab" aria-selected="<?= $isActive ? 'true' : 'false' ?>">
                    <?= portal_e($def['label']) ?>
                    <?php if ($qty > 0): ?><span class="p-tab-count"><?= $qty ?></span><?php endif; ?>
                  </a>
                <?php endforeach; ?>
              </nav>

              <div class="p-view-toggle" aria-label="Modo de visualização">
                <a class="<?= $view === 'list' ? 'is-active' : '' ?>" href="<?= portal_e($listUrl(['view' => 'list', 'page' => ''])) ?>">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01"/></svg>
                  Lista
                </a>
                <a class="<?= $view === 'kanban' ? 'is-active' : '' ?>" href="<?= portal_e($listUrl(['view' => 'kanban', 'page' => ''])) ?>">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="3.5" y="4" width="5" height="16" rx="1.2"/><rect x="9.5" y="4" width="5" height="10" rx="1.2"/><rect x="15.5" y="4" width="5" height="13" rx="1.2"/></svg>
                  Kanban
                </a>
              </div>
            </div>

            <form class="p-filter-form" method="get" action="./tickets.php" id="p-filter-form">
              <input type="hidden" name="tab" value="<?= portal_e($tab) ?>">
              <input type="hidden" name="view" value="<?= portal_e($view) ?>">

              <label class="p-filter-field p-filter-search">
                <span>Busca</span>
                <input type="search" name="q" value="<?= portal_e($filterSearch) ?>" placeholder="Assunto, ID, cliente ou contato…">
              </label>

              <label class="p-filter-field">
                <span>Prioridade</span>
                <select name="priority">
                  <option value="">Todas</option>
                  <?php foreach (portal_priorities() as $key => $label): ?>
                    <option value="<?= portal_e($key) ?>" <?= $filterPriority === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="p-filter-field">
                <span>Categoria</span>
                <select name="category">
                  <option value="">Todas</option>
                  <?php foreach (portal_categories() as $key => $label): ?>
                    <option value="<?= portal_e($key) ?>" <?= $filterCategory === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="p-filter-field">
                <span>Responsável</span>
                <select name="analyst">
                  <option value="">Todos</option>
                  <option value="__none__" <?= $filterAnalyst === '__none__' ? 'selected' : '' ?>>Sem responsável</option>
                  <?php foreach ($filterTechnicians as $id=>$name): ?>
                    <option value="<?= (int)$id ?>" <?= $filterAnalyst === (string)$id ? 'selected' : '' ?>><?= portal_e($name) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="p-filter-field">
                <span>Cliente</span>
                <select name="client">
                  <option value="">Todos</option>
                  <?php foreach ($clients as $client): ?>
                    <option value="<?= portal_e($client['company_name']) ?>" <?= $filterClient === $client['company_name'] ? 'selected' : '' ?>><?= portal_e($client['company_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="p-filter-field">
                <span>SLA</span>
                <select name="sla">
                  <option value="">Qualquer</option>
                  <option value="overdue" <?= $filterSla === 'overdue' ? 'selected' : '' ?>>Em atraso</option>
                  <option value="due_today" <?= $filterSla === 'due_today' ? 'selected' : '' ?>>Vence hoje</option>
                  <option value="ok" <?= $filterSla === 'ok' ? 'selected' : '' ?>>Dentro do prazo</option>
                </select>
              </label>

              <label class="p-filter-field">
                <span>Tag</span>
                <select name="tag">
                  <option value="">Todas</option>
                  <?php foreach ($tags as $tag): ?>
                    <option value="<?= portal_e($tag['slug']) ?>" <?= $filterTag === $tag['slug'] ? 'selected' : '' ?>><?= portal_e($tag['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="p-filter-field">
                <span>Abertura de</span>
                <input type="date" name="from" value="<?= portal_e($filterDateFrom) ?>" title="A partir de">
              </label>

              <label class="p-filter-field">
                <span>Até</span>
                <input type="date" name="to" value="<?= portal_e($filterDateTo) ?>" title="Até">
              </label>

              <div class="p-filter-actions">
                <button class="button primary" type="submit">Aplicar</button>
                <?php if ($hasFilters): ?>
                  <a class="button tertiary" href="<?= portal_e($listUrl(array_fill_keys(array_keys($activeFilters), '') + ['page' => ''])) ?>">Limpar</a>
                <?php endif; ?>
              </div>
            </form>

            <?php if ($hasFilters): ?>
            <div class="p-active-filters">
              <span>Filtros ativos</span>
              <?php foreach ($activeFilters as $key => $filter): ?>
                <a class="p-chip" href="<?= portal_e($listUrl([$key => '', 'page' => ''])) ?>">
                  <?= portal_e($filter['label']) ?> <i aria-hidden="true">×</i>
                </a>
              <?php endforeach; ?>
              <a class="p-chip p-chip-clear" href="<?= portal_e($listUrl(array_fill_keys(array_keys($activeFilters), '') + ['page' => ''])) ?>">Limpar tudo</a>
            </div>
            <?php endif; ?>

            <?php if ($tickets === []): ?>
              <div class="p-empty">
                <svg viewBox="0 0 48 48" fill="none" aria-hidden="true"><rect x="8" y="10" width="32" height="32" rx="5" stroke="currentColor" stroke-width="2"/><path d="M16 20h16M16 26h10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                <p><?= $hasFilters ? 'Nenhum chamado encontrado com os filtros aplicados.' : 'Nenhum chamado nesta visão.' ?></p>
                <?php if ($hasFilters): ?>
                  <a class="button secondary" href="<?= portal_e($listUrl(array_fill_keys(array_keys($activeFilters), '') + ['page' => ''])) ?>">Limpar filtros</a>
                <?php endif; ?>
              </div>
            <?php elseif ($view === 'kanban'): ?>
              <?php
                $grouped = [];
                foreach ($tickets as $ticket) {
                    $grouped[(string) $ticket['status']][] = $ticket;
                }
              ?>
              <div class="p-kanban" tabindex="0" role="region" aria-label="Quadro de chamados">
                <?php foreach ($kanbanColumns as $statusKey => $column): ?>
                  <?php $items = $grouped[$statusKey] ?? []; ?>
                  <section class="p-kanban-col" style="--tone: <?= portal_e($column['tone']) ?>">
                    <div class="p-kanban-head">
                      <strong><?= portal_e($column['label']) ?></strong>
                      <span><?= count($items) ?></span>
                    </div>
                    <div class="p-kanban-list">
                      <?php if ($items === []): ?>
                        <p class="p-kanban-empty">Nenhum chamado</p>
                      <?php endif; ?>
                      <?php foreach ($items as $ticket): ?>
                        <a class="p-kanban-card" href="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>" data-kanban-card="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>">
                          <div class="p-kanban-card-top">
                            <span class="p-kanban-card-id"><?= portal_e($ticket['public_id']) ?></span>
                            <span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span>
                          </div>
                          <strong><?= portal_e(portal_excerpt($ticket['subject'], 82)) ?></strong>
                          <small><?= portal_e($ticket['company_name']) ?></small>
                          <div class="p-kanban-card-foot">
                            <?= portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status'], 'p-sla-compact') ?>
                          </div>
                        </a>
                      <?php endforeach; ?>
                    </div>
                  </section>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <form method="post" action="<?= portal_e($listUrl()) ?>" data-bulk-form>
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="bulk_update">

                <div class="p-table-scroll">
                  <table class="p-ticket-table" data-bulk-table>
                    <thead>
                      <tr>
                        <th class="p-check-cell"><input class="p-check" type="checkbox" data-bulk-all aria-label="Selecionar todos os chamados"></th>
                        <th class="p-col-id">Chamado</th>
                        <th class="p-col-subject">Assunto</th>
                        <th class="p-col-client">Cliente</th>
                        <th class="p-col-priority">Prioridade</th>
                        <th class="p-col-status">Status</th>
                        <th class="p-col-assignee">Responsável</th>
                        <th class="p-col-sla">SLA</th>
                        <th class="p-col-updated">Atualizado</th>
                        <th class="p-col-actions"></th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($tickets as $ticket): ?>
                        <?php
                          $rowLink = './ticket.php?id=' . urlencode((string) $ticket['public_id']);
                          $tagNames = $ticket['tag_list'] !== null ? explode('|', (string) $ticket['tag_list']) : [];
                        ?>
                        <tr data-row-link="<?= portal_e($rowLink) ?>">
                          <td class="p-check-cell">
                            <input class="p-check" type="checkbox" name="ticket_ids[]" value="<?= (int) $ticket['id'] ?>" data-bulk-item aria-label="Selecionar chamado <?= portal_e($ticket['public_id']) ?>">
                          </td>
                          <td class="p-col-id">
                            <a class="p-ticket-id" href="<?= portal_e($rowLink) ?>"><?= portal_e($ticket['public_id']) ?></a>
                          </td>
                          <td>
                            <div class="p-ticket-subject">
                              <strong><?= portal_e(portal_excerpt($ticket['subject'], 70)) ?></strong>
                              <small>
                                <?= portal_e(portal_badge_label(portal_categories(), $ticket['category'])) ?>
                                <?php foreach (array_slice($tagNames, 0, 2) as $tagName): ?>
                                  · <span class="p-tag is-slate" style="padding:0 4px;height:16px;font-size:.55rem"><?= portal_e($tagName) ?></span>
                                <?php endforeach; ?>
                              </small>
                            </div>
                          </td>
                          <td class="p-col-client">
                            <div class="p-ticket-client">
                              <span class="portal-avatar <?= portal_e(portal_avatar_tone($ticket['company_name'])) ?>"><?= portal_e(portal_initials($ticket['company_name'])) ?></span>
                              <div class="p-ticket-client-copy">
                                <span><?= portal_e($ticket['company_name']) ?></span>
                                <small><?= portal_e($ticket['client_name']) ?></small>
                              </div>
                            </div>
                          </td>
                          <td class="p-col-priority">
                            <span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span>
                          </td>
                          <td class="p-col-status">
                            <span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_status_short($ticket['status'])) ?></span>
                          </td>
                          <td class="p-col-assignee">
                            <?php if ($ticket['assigned_name'] !== null): ?>
                              <span class="p-assignee">
                                <span class="portal-avatar <?= portal_e(portal_avatar_tone($ticket['assigned_name'])) ?>"><?= portal_e(portal_initials($ticket['assigned_name'])) ?></span>
                                <?= portal_e(explode(' ', $ticket['assigned_name'])[0]) ?>
                              </span>
                            <?php else: ?>
                              <span class="p-assignee is-empty">Sem responsável</span>
                            <?php endif; ?>
                          </td>
                          <td class="p-sla-cell p-col-sla">
                            <?= portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status'], 'p-sla-compact') ?>
                          </td>
                          <td class="p-col-updated">
                            <span class="p-ticket-id" title="<?= portal_e(portal_format_datetime($ticket['updated_at'])) ?>"><?= portal_e(portal_relative_time($ticket['updated_at'])) ?></span>
                          </td>
                          <td class="p-col-actions">
                            <span class="p-row-actions">
                              <a class="p-row-action" href="<?= portal_e($rowLink) ?>" aria-label="Abrir chamado <?= portal_e($ticket['public_id']) ?>">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h13M13 6l6 6-6 6"/></svg>
                              </a>
                            </span>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>

                <div class="p-mobile-tickets">
                  <?php foreach ($tickets as $ticket): ?>
                    <?php $mobileLink = './ticket.php?id=' . urlencode((string) $ticket['public_id']); ?>
                    <a class="p-mobile-ticket" href="<?= portal_e($mobileLink) ?>">
                      <div class="p-mobile-ticket-body">
                        <div class="p-mobile-ticket-top">
                          <span class="p-ticket-id"><?= portal_e($ticket['public_id']) ?></span>
                          <span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_status_short($ticket['status'])) ?></span>
                        </div>
                        <strong><?= portal_e(portal_excerpt($ticket['subject'], 90)) ?></strong>
                        <div class="p-mobile-ticket-meta">
                          <span><?= portal_e($ticket['company_name']) ?></span>
                          <span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span>
                          <span><?= portal_e(portal_relative_time($ticket['updated_at'])) ?></span>
                        </div>
                        <?= portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status'], 'p-sla-compact') ?>
                      </div>
                    </a>
                  <?php endforeach; ?>
                </div>

                <div class="p-bulk-bar" data-bulk-bar hidden>
                  <span class="p-bulk-count"><strong data-bulk-count>0</strong> selecionado(s)</span>
                  <select name="bulk_status" aria-label="Alterar status">
                    <option value="">Status…</option>
                    <?php foreach (['open', 'in_progress', 'waiting_client', 'waiting_vendor'] as $statusKey): ?>
                      <option value="<?= portal_e($statusKey) ?>"><?= portal_e(portal_status_short($statusKey)) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <input name="bulk_reason" maxlength="500" aria-label="Motivo da espera pelo cliente" placeholder="Motivo da espera">
                  <select name="bulk_priority" aria-label="Alterar prioridade">
                    <option value="">Prioridade…</option>
                    <?php foreach (portal_priorities() as $key => $label): ?>
                      <option value="<?= portal_e($key) ?>"><?= portal_e($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <select name="bulk_assignee" aria-label="Atribuir responsável">
                    <option value="">Responsável…</option>
                    <option value="__none__">Remover responsável</option>
                    <?php foreach ($analysts as $analyst): ?>
                      <option value="<?= (int) $analyst['id'] ?>"><?= portal_e($analyst['full_name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button class="button primary" type="submit">Aplicar</button>
                  <button class="p-bulk-cancel" type="button" data-bulk-clear aria-label="Limpar seleção">×</button>
                </div>
              </form>

              <?php if ($totalPages > 1): ?>
                <nav class="p-pagination" aria-label="Paginação">
                  <a class="p-page <?= $page <= 1 ? 'is-disabled' : '' ?>" href="<?= portal_e($listUrl(['page' => (string) max(1, $page - 1)])) ?>" aria-label="Anterior">
                    <svg viewBox="0 0 20 20" fill="none"><path d="M12 15l-5-5 5-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </a>
                  <?php
                    $pages = [];
                    for ($i = 1; $i <= $totalPages; $i++) {
                        if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2) {
                            $pages[] = $i;
                        }
                    }
                    $prev = null;
                    foreach ($pages as $p):
                        if ($prev !== null && $p - $prev > 1): ?>
                          <span class="p-page-ellipsis">…</span>
                        <?php endif; ?>
                        <a class="p-page <?= $p === $page ? 'is-active' : '' ?>" href="<?= portal_e($listUrl(['page' => (string) $p])) ?>" <?= $p === $page ? 'aria-current="page"' : '' ?>><?= $p ?></a>
                      <?php $prev = $p; endforeach; ?>
                  <a class="p-page <?= $page >= $totalPages ? 'is-disabled' : '' ?>" href="<?= portal_e($listUrl(['page' => (string) min($totalPages, $page + 1)])) ?>" aria-label="Próxima">
                    <svg viewBox="0 0 20 20" fill="none"><path d="M8 5l5 5-5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                  </a>
                  <span class="p-page-info"><?= $totalTickets ?> chamados · página <?= $page ?> de <?= $totalPages ?></span>
                </nav>
              <?php endif; ?>
            <?php endif; ?>
          </div>
<?php portal_render_end(true); ?>
