<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/tickets.php');
}

$tab = trim((string) ($_GET['tab'] ?? 'all'));
$priorityFilter = trim((string) ($_GET['priority'] ?? ''));
$search = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 20;

$tabs = [
    'all' => ['label' => 'Todos', 'statuses' => []],
    'open' => ['label' => 'Abertos', 'statuses' => ['open']],
    'in_progress' => ['label' => 'Em andamento', 'statuses' => ['in_progress']],
    'waiting_client' => ['label' => 'Aguardando você', 'statuses' => ['waiting_client', 'resolved']],
    'waiting_vendor' => ['label' => 'Aguardando terceiros', 'statuses' => ['waiting_vendor']],
    'closed' => ['label' => 'Fechados', 'statuses' => ['closed']],
];
if (!isset($tabs[$tab])) {
    $tab = 'all';
}

$statusCounts = [
    'all' => 0,
    'open' => 0,
    'in_progress' => 0,
    'waiting_client' => 0,
    'waiting_vendor' => 0,
    'closed' => 0,
];
$countRows = portal_fetch_all(
    $pdo,
    'SELECT status, COUNT(*) AS qty FROM tickets WHERE user_id = :uid GROUP BY status',
    ['uid' => (int) $user['id']]
);
foreach ($countRows as $row) {
    $status = (string) $row['status'];
    $qty = (int) $row['qty'];
    $statusCounts['all'] += $qty;
    if ($status === 'resolved') {
        $statusCounts['waiting_client'] += $qty;
    } elseif (array_key_exists($status, $statusCounts)) {
        $statusCounts[$status] += $qty;
    }
}

$sql = "SELECT public_id, subject, category, priority, status, environment, sla_due_at, created_at, updated_at, closure_decision
        FROM tickets
        WHERE user_id = :uid";
$params = ['uid' => (int) $user['id']];

if ($tabs[$tab]['statuses'] !== []) {
    $placeholders = implode(', ', array_map(static fn($i) => ":s{$i}", array_keys($tabs[$tab]['statuses'])));
    $sql .= " AND status IN ({$placeholders})";
    foreach ($tabs[$tab]['statuses'] as $i => $status) {
        $params["s{$i}"] = $status;
    }
}
if ($priorityFilter !== '') {
    $sql .= ' AND priority = :priority';
    $params['priority'] = $priorityFilter;
}
if ($search !== '') {
    $sql .= ' AND (public_id LIKE :q1 OR subject LIKE :q2 OR COALESCE(environment, "") LIKE :q3)';
    $params['q1'] = '%' . $search . '%';
    $params['q2'] = '%' . $search . '%';
    $params['q3'] = '%' . $search . '%';
}

$totalRows = (int) (portal_fetch_one($pdo, 'SELECT COUNT(*) AS total FROM (' . $sql . ') AS filtered', $params)['total'] ?? 0);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$sql .= ' ORDER BY updated_at DESC LIMIT :limit OFFSET :offset';
$params['limit'] = $perPage;
$params['offset'] = ($page - 1) * $perPage;
$tickets = portal_fetch_all($pdo, $sql, $params);

$stats = portal_fetch_one(
    $pdo,
    "SELECT
        COUNT(*) AS total,
        SUM(status IN ('open','in_progress','waiting_client','waiting_vendor','resolved')) AS active_count,
        SUM(status = 'closed') AS closed_count,
        SUM(status IN ('waiting_client','resolved')) AS waiting_count,
        SUM(priority = 'critical' AND status NOT IN ('closed')) AS critical_count
     FROM tickets WHERE user_id = :uid",
    ['uid' => (int) $user['id']]
) ?? [];

$listUrl = static function (array $overrides = []) use ($tab, $priorityFilter, $search): string {
    $params = array_filter(array_merge([
        'tab' => $tab,
        'priority' => $priorityFilter,
        'q' => $search,
    ], $overrides), static fn($value): bool => $value !== '');
    return './tickets.php' . ($params !== [] ? '?' . http_build_query($params) : '');
};

portal_render_start('Meus chamados', [
    'app_shell' => true,
    'site_root' => '..',
    'portal_root' => '.',
    'active' => './tickets.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Acompanhamento</p>
              <h1>Meus chamados</h1>
              <p class="portal-muted">Acompanhe cada atendimento, o SLA restante e o histórico de interações da sua operação.</p>
            </div>
            <div class="portal-page-actions">
              <a class="button primary" href="./new-ticket.php">Abrir chamado</a>
            </div>
          </div>

          <div class="p-kpi-grid">
            <a class="p-kpi" href="<?= portal_e($listUrl(['tab' => 'all', 'page' => ''])) ?>">
              <div class="p-kpi-head">
                <span class="p-kpi-label">Total de chamados</span>
                <span class="p-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="M4 6.5h16a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1Z"/><path d="m3.5 12 4.2 1.4a2 2 0 0 0 1.3 0L13 12h8" stroke-linecap="round"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= (int) ($stats['total'] ?? 0) ?></div>
              <p class="p-kpi-meta">Histórico completo da sua conta</p>
            </a>
            <a class="p-kpi is-teal" href="<?= portal_e($listUrl(['tab' => 'all', 'page' => ''])) ?>">
              <div class="p-kpi-head">
                <span class="p-kpi-label">Ativos</span>
                <span class="p-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="13" r="7.5"/><path d="M12 9.5V13l2.5 1.5"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= (int) ($stats['active_count'] ?? 0) ?></div>
              <p class="p-kpi-meta"><?= (int) ($stats['critical_count'] ?? 0) ?> com prioridade crítica</p>
            </a>
            <a class="p-kpi is-amber" href="<?= portal_e($listUrl(['tab' => 'waiting_client', 'page' => ''])) ?>">
              <div class="p-kpi-head">
                <span class="p-kpi-label">Aguardando você</span>
                <span class="p-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= (int) ($stats['waiting_count'] ?? 0) ?></div>
              <p class="p-kpi-meta">Responda ou valide o encerramento</p>
            </a>
            <a class="p-kpi is-blue" href="<?= portal_e($listUrl(['tab' => 'closed', 'page' => ''])) ?>">
              <div class="p-kpi-head">
                <span class="p-kpi-label">Fechados</span>
                <span class="p-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="8.5"/><path d="m8.5 12 2.3 2.3 4.7-4.8"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= (int) ($stats['closed_count'] ?? 0) ?></div>
              <p class="p-kpi-meta">Chamados encerrados</p>
            </a>
          </div>

          <div class="p-list-panel">
            <div class="p-list-toolbar">
              <nav class="p-tabs" role="tablist" aria-label="Filtrar chamados">
                <?php foreach ($tabs as $key => $definition): ?>
                  <a class="p-tab<?= $tab === $key ? ' is-active' : '' ?>" href="<?= portal_e($listUrl(['tab' => $key, 'page' => ''])) ?>" role="tab" aria-selected="<?= $tab === $key ? 'true' : 'false' ?>">
                    <?= portal_e($definition['label']) ?>
                    <?php if (($statusCounts[$key] ?? 0) > 0): ?><span class="p-tab-count"><?= (int) $statusCounts[$key] ?></span><?php endif; ?>
                  </a>
                <?php endforeach; ?>
              </nav>
            </div>

            <form class="p-filter-form" method="get" action="./tickets.php">
              <input type="hidden" name="tab" value="<?= portal_e($tab) ?>">
              <label class="p-filter-field p-filter-search">
                <span>Busca</span>
                <input type="search" name="q" value="<?= portal_e($search) ?>" placeholder="Chamado, assunto ou ambiente…">
              </label>
              <label class="p-filter-field">
                <span>Prioridade</span>
                <select name="priority">
                  <option value="">Todas</option>
                  <?php foreach (portal_priorities() as $key => $label): ?>
                    <option value="<?= portal_e($key) ?>" <?= $priorityFilter === $key ? 'selected' : '' ?>><?= portal_e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <div class="p-filter-actions">
                <button class="button primary" type="submit">Aplicar</button>
                <?php if ($search !== '' || $priorityFilter !== ''): ?>
                  <a class="button tertiary" href="<?= portal_e($listUrl(['q' => '', 'priority' => '', 'page' => ''])) ?>">Limpar</a>
                <?php endif; ?>
              </div>
            </form>

            <?php if ($tickets === []): ?>
              <div class="p-empty">
                <svg viewBox="0 0 48 48" fill="none" aria-hidden="true"><rect x="8" y="10" width="32" height="32" rx="5" stroke="currentColor" stroke-width="2"/><path d="M16 20h16M16 26h10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                <p>Nenhum chamado nesta visão.</p>
                <a class="button secondary" href="<?= portal_e($listUrl(['tab' => 'all'])) ?>">Ver todos os chamados</a>
              </div>
            <?php else: ?>
              <div class="p-table-scroll">
                <table class="p-ticket-table">
                  <thead>
                    <tr>
                      <th class="p-col-id">Chamado</th>
                      <th class="p-col-subject">Assunto</th>
                      <th class="p-col-client">Categoria / ambiente</th>
                      <th class="p-col-priority">Prioridade</th>
                      <th class="p-col-status">Status</th>
                      <th class="p-col-sla">SLA</th>
                      <th class="p-col-updated">Atualizado</th>
                      <th class="p-col-actions"></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($tickets as $ticket): ?>
                      <?php $rowLink = './ticket.php?id=' . urlencode((string) $ticket['public_id']); ?>
                      <tr data-row-link="<?= portal_e($rowLink) ?>">
                        <td class="p-col-id"><a class="p-ticket-id" href="<?= portal_e($rowLink) ?>"><?= portal_e($ticket['public_id']) ?></a></td>
                        <td class="p-col-subject">
                          <div class="p-ticket-subject">
                            <strong><?= portal_e(portal_excerpt($ticket['subject'], 72)) ?></strong>
                            <small><?= portal_e($ticket['environment'] ?: '—') ?></small>
                          </div>
                        </td>
                        <td class="p-col-client"><?= portal_e(portal_badge_label(portal_categories(), $ticket['category'])) ?></td>
                        <td class="p-col-priority"><span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span></td>
                        <td class="p-col-status"><span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_ticket_status_label($ticket)) ?></span></td>
                        <td class="p-sla-cell p-col-sla"><?= portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status'], 'p-sla-compact') ?></td>
                        <td class="p-col-updated"><span class="p-ticket-id" title="<?= portal_e(portal_format_datetime($ticket['updated_at'])) ?>"><?= portal_e(portal_relative_time($ticket['updated_at'])) ?></span></td>
                        <td class="p-col-actions">
                          <a class="p-row-action" href="<?= portal_e($rowLink) ?>" aria-label="Abrir chamado <?= portal_e($ticket['public_id']) ?>">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h13M13 6l6 6-6 6"/></svg>
                          </a>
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
                        <span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_ticket_status_label($ticket)) ?></span>
                      </div>
                      <strong><?= portal_e(portal_excerpt($ticket['subject'], 90)) ?></strong>
                      <div class="p-mobile-ticket-meta">
                        <span><?= portal_e(portal_badge_label(portal_categories(), $ticket['category'])) ?></span>
                        <span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span>
                        <span><?= portal_e(portal_relative_time($ticket['updated_at'])) ?></span>
                      </div>
                      <?= portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status'], 'p-sla-compact') ?>
                    </div>
                  </a>
                <?php endforeach; ?>
              </div>

              <?php if ($totalPages > 1): ?>
                <nav class="p-pagination" aria-label="Paginação">
                  <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                    <a class="p-page <?= $p === $page ? 'is-active' : '' ?>" href="<?= portal_e($listUrl(['page' => (string) $p])) ?>"><?= $p ?></a>
                  <?php endfor; ?>
                  <span class="p-page-info"><?= $totalRows ?> chamados · página <?= $page ?> de <?= $totalPages ?></span>
                </nav>
              <?php endif; ?>
            <?php endif; ?>
          </div>
<?php portal_render_end(true); ?>
