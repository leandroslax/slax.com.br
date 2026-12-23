<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
[$scopeSql, $scopeParams] = portal_ticket_scope_sql();

$activeClientCount = portal_global_ticket_role($user)
    ? "(SELECT COUNT(*) FROM users WHERE account_type = 'client' AND is_active = 1)"
    : "COUNT(DISTINCT CASE WHEN t.user_id IN (SELECT id FROM users WHERE account_type = 'client' AND is_active = 1) THEN t.user_id END)";

/* ── Indicadores da operação ─────────────────────────────────────────────── */
$stats = portal_fetch_one(
    $pdo,
    "SELECT
        COUNT(*) AS total_tickets,
        SUM(status IN ('open', 'in_progress', 'waiting_client', 'waiting_vendor', 'resolved')) AS active_tickets,
        SUM(status = 'open') AS open_tickets,
        SUM(status = 'in_progress') AS in_progress_tickets,
        SUM(status = 'waiting_client') AS waiting_client_tickets,
        SUM(status = 'waiting_vendor') AS waiting_vendor_tickets,
        SUM(status IN ('waiting_client', 'resolved')) AS waiting_validation,
        SUM(status NOT IN ('resolved', 'closed') AND priority = 'critical') AS critical_tickets,
        SUM(status NOT IN ('resolved', 'closed') AND assigned_to IS NULL) AS unassigned_tickets,
        SUM(status NOT IN ('resolved', 'closed') AND sla_due_at IS NOT NULL AND sla_due_at < NOW()) AS overdue_tickets,
        SUM(status NOT IN ('resolved', 'closed') AND sla_due_at IS NOT NULL AND sla_due_at >= NOW() AND sla_due_at <= DATE_ADD(NOW(), INTERVAL 2 HOUR)) AS due_soon_tickets,
        SUM(status = 'closed' AND DATE(closed_at) = CURDATE()) AS resolved_today,
        SUM(DATE(created_at) = CURDATE()) AS new_today,
        {$activeClientCount} AS active_clients,
        AVG(CASE WHEN status = 'closed' AND closed_at IS NOT NULL
                 THEN TIMESTAMPDIFF(HOUR, created_at, closed_at) END) AS avg_resolution_hours
     FROM tickets t WHERE 1 = 1{$scopeSql}", $scopeParams
) ?? [];

$activeTickets    = (int) ($stats['active_tickets'] ?? 0);
$openTickets      = (int) ($stats['open_tickets'] ?? 0);
$inProgress       = (int) ($stats['in_progress_tickets'] ?? 0);
$waitingClient    = (int) ($stats['waiting_client_tickets'] ?? 0);
$waitingVendor    = (int) ($stats['waiting_vendor_tickets'] ?? 0);
$waitingValidation = (int) ($stats['waiting_validation'] ?? 0);
$criticalTickets  = (int) ($stats['critical_tickets'] ?? 0);
$unassigned       = (int) ($stats['unassigned_tickets'] ?? 0);
$overdue          = (int) ($stats['overdue_tickets'] ?? 0);
$dueSoon          = (int) ($stats['due_soon_tickets'] ?? 0);
$resolvedToday    = (int) ($stats['resolved_today'] ?? 0);
$newToday         = (int) ($stats['new_today'] ?? 0);
$activeClients    = (int) ($stats['active_clients'] ?? 0);
$riskTickets      = $overdue + $dueSoon;

$avgHours = $stats['avg_resolution_hours'] !== null ? (float) $stats['avg_resolution_hours'] : null;
$avgResolutionLabel = '—';
if ($avgHours !== null) {
    $avgResolutionLabel = $avgHours < 1
        ? '< 1h'
        : ($avgHours < 24 ? round($avgHours, 1) . 'h' : round($avgHours / 24, 1) . ' dias');
}

$csatAvg = null;
$csatCount = 0;
try {
    $csatRow = portal_fetch_one($pdo, "SELECT AVG(csat_score) AS avg_score, COUNT(csat_score) AS total FROM tickets t WHERE 1 = 1{$scopeSql} AND csat_score IS NOT NULL", $scopeParams) ?? [];
    $csatCount = (int) ($csatRow['total'] ?? 0);
    $csatAvg = $csatRow['avg_score'] !== null ? round((float) $csatRow['avg_score'], 1) : null;
} catch (Throwable) {
    $csatAvg = null;
}

/* ── Fila prioritária ────────────────────────────────────────────────────── */
$priorityTickets = portal_fetch_all(
    $pdo,
    "SELECT t.public_id, t.subject, t.category, t.priority, t.status, t.sla_due_at, t.created_at,
            t.updated_at, t.environment, u.company_name, u.full_name AS client_name,
            a.full_name AS assigned_name
     FROM tickets t
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN users a ON a.id = t.assigned_to
     WHERE 1 = 1{$scopeSql} AND t.status NOT IN ('resolved', 'closed')
     ORDER BY
        (t.sla_due_at IS NOT NULL AND t.sla_due_at < NOW()) DESC,
        CASE t.priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END,
        (t.sla_due_at IS NULL) ASC,
        t.sla_due_at ASC,
        t.updated_at DESC
     LIMIT 6", $scopeParams
);

/* ── Distribuição por status e categoria ─────────────────────────────────── */
$statusRows = portal_fetch_all($pdo, "SELECT status, COUNT(*) AS qty FROM tickets t WHERE 1 = 1{$scopeSql} GROUP BY status", $scopeParams);
$statusMap = [];
foreach ($statusRows as $row) {
    $statusMap[(string) $row['status']] = (int) $row['qty'];
}

$categoryRows = portal_fetch_all(
    $pdo,
    "SELECT category, COUNT(*) AS qty
     FROM tickets t WHERE 1 = 1{$scopeSql} AND status NOT IN ('resolved', 'closed')
     GROUP BY category
     ORDER BY qty DESC", $scopeParams
);

$health = [
    ['label' => 'Aberto', 'count' => $openTickets, 'tone' => '#2563eb'],
    ['label' => 'Em andamento', 'count' => $inProgress, 'tone' => '#12b657'],
    ['label' => 'Aguardando cliente', 'count' => $waitingClient, 'tone' => '#f59e0b'],
    ['label' => 'Aguardando terceiros', 'count' => $waitingVendor, 'tone' => '#8b5cf6'],
    ['label' => 'Sem responsável', 'count' => $unassigned, 'tone' => '#e5484d'],
];

/* ── Volume diário (14 dias) ─────────────────────────────────────────────── */
$dailyRows = portal_fetch_all(
    $pdo,
    "SELECT DATE(created_at) AS day, COUNT(*) AS qty
     FROM tickets t WHERE 1 = 1{$scopeSql} AND created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
     GROUP BY DATE(created_at)", $scopeParams
);
$dailyMap = [];
foreach ($dailyRows as $row) {
    $dailyMap[(string) $row['day']] = (int) $row['qty'];
}
$daily = [];
for ($i = 13; $i >= 0; $i--) {
    $timestamp = strtotime("-{$i} days");
    $daily[] = [
        'label' => date('d/m', $timestamp),
        'qty' => $dailyMap[date('Y-m-d', $timestamp)] ?? 0,
    ];
}

/* ── Projetos e agenda ───────────────────────────────────────────────────── */
$projects = portal_mock_projects();
$projectMetrics = portal_project_metrics($projects);
$agendaMonth = new DateTimeImmutable(date('Y-m-01 00:00:00'));
$agendaEvents = portal_build_agenda_events($pdo, $projects, $agendaMonth);
$agendaPreview = array_slice($agendaEvents, 0, 5);

$months = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
$todayLabel = date('d') . ' de ' . $months[(int) date('n')] . ' de ' . date('Y');

$statusColors = [
    'open' => '#2563eb',
    'in_progress' => '#12b657',
    'waiting_client' => '#f59e0b',
    'waiting_vendor' => '#8b5cf6',
    'resolved' => '#14b8a6',
    'closed' => '#94a3b8',
];

$statusChart = [];
foreach ($statusMap as $key => $qty) {
    if ($qty <= 0) continue;
    $statusChart[] = [
        'label' => portal_status_short($key),
        'qty' => $qty,
        'color' => $statusColors[$key] ?? '#94a3b8',
    ];
}

portal_render_start('Visão geral', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/index.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Atendimento</p>
              <h1>Visão geral da operação</h1>
              <p class="portal-muted">A fila, os SLAs e o ritmo do time em uma leitura só. Priorize o que está em risco e mantenha o cliente informado.</p>
            </div>
            <div class="portal-page-actions">
              <span class="portal-owner-chip"><?= portal_e($todayLabel) ?></span>
              <a class="button secondary" href="./reports.php">Ver indicadores</a>
            </div>
          </div>

          <?php if ($overdue > 0 || $unassigned > 0): ?>
          <div class="p-dash-alert">
            <span class="p-dash-alert-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4M12 17h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/></svg>
            </span>
            <div>
              <?php if ($overdue > 0): ?>
                <strong><?= $overdue ?> chamado<?= $overdue > 1 ? 's' : '' ?> com SLA vencido.</strong>
              <?php endif; ?>
              <?php if ($unassigned > 0): ?>
                <span><?= $overdue > 0 ? ' Além disso, ' : '' ?><?= $unassigned ?> ticket<?= $unassigned > 1 ? 's' : '' ?> sem responsável na fila.</span>
              <?php endif; ?>
            </div>
            <a href="<?= $overdue > 0 ? './tickets.php?sla=overdue' : './tickets.php?analyst=__none__&tab=open' ?>">Priorizar agora →</a>
          </div>
          <?php endif; ?>

          <div class="p-kpi-grid">
            <a class="p-kpi" href="./tickets.php">
              <div class="p-kpi-head">
                <span class="p-kpi-label">Chamados ativos</span>
                <span class="p-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="M4 6.5h16a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1Z"/><path d="m3.5 12 4.2 1.4a2 2 0 0 0 1.3 0L13 12h8" stroke-linecap="round"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= $activeTickets ?> <small>tickets</small></div>
              <p class="p-kpi-meta"><strong><?= $newToday ?></strong> novos hoje · <strong><?= $activeClients ?></strong> clientes ativos</p>
            </a>

            <a class="p-kpi is-teal" href="./tickets.php?tab=in_progress">
              <div class="p-kpi-head">
                <span class="p-kpi-label">Em atendimento</span>
                <span class="p-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="13" r="7.5"/><path d="M12 9.5V13l2.5 1.5M9 3.5h6"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= $inProgress ?> <small>em andamento</small></div>
              <p class="p-kpi-meta"><?= $waitingClient ?> aguardando cliente · <?= $waitingValidation ?> em validação</p>
            </a>

            <a class="p-kpi <?= $riskTickets > 0 ? 'is-red' : '' ?>" href="./tickets.php?sla=overdue">
              <div class="p-kpi-head">
                <span class="p-kpi-label">SLA em risco</span>
                <span class="p-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4M12 17h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= $riskTickets ?> <small>em risco</small></div>
              <p class="p-kpi-meta"><span class="<?= $overdue > 0 ? 'is-danger' : '' ?>"><?= $overdue ?> vencidos</span> · <span class="<?= $dueSoon > 0 ? 'is-warning' : '' ?>"><?= $dueSoon ?> em até 2h</span></p>
            </a>

            <a class="p-kpi is-blue" href="./tickets.php?tab=closed">
              <div class="p-kpi-head">
                <span class="p-kpi-label">Resolvidos hoje</span>
                <span class="p-kpi-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="8.5"/><path d="m8.5 12 2.3 2.3 4.7-4.8"/></svg></span>
              </div>
              <div class="p-kpi-value"><?= $resolvedToday ?> <small>fechados</small></div>
              <p class="p-kpi-meta">Tempo médio: <strong><?= $avgResolutionLabel ?></strong> · CSAT: <strong><?= $csatCount > 0 ? number_format((float) $csatAvg, 1, ',', '.') . '/5' : '—' ?></strong></p>
            </a>
          </div>

          <div class="p-dash-grid">
            <section class="p-panel">
              <div class="p-panel-head">
                <div>
                  <h2>Fila prioritária</h2>
                  <p>O que exige ação agora — SLA vencido, criticidade e tempo parado.</p>
                </div>
                <a class="p-panel-link" href="./tickets.php">Ver fila completa →</a>
              </div>

              <?php if ($priorityTickets === []): ?>
                <div class="p-empty">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M4 6.5h16a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1Z"/><path d="m3.5 12 4.2 1.4a2 2 0 0 0 1.3 0L13 12h8"/></svg>
                  <p>Nenhum chamado ativo. A fila está limpa.</p>
                </div>
              <?php else: ?>
                <div class="p-queue">
                  <?php foreach ($priorityTickets as $ticket): ?>
                    <div class="p-queue-row">
                      <div class="p-queue-subject">
                        <a href="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>"><?= portal_e(portal_excerpt($ticket['subject'], 72)) ?></a>
                        <small>
                          <span class="p-queue-id"><?= portal_e($ticket['public_id']) ?></span>
                          <span class="p-q-cat">· <?= portal_e(portal_badge_label(portal_categories(), $ticket['category'])) ?></span>
                          · <span class="p-queue-status status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_status_short($ticket['status'])) ?></span>
                          <span class="p-q-time">· <?= portal_e(portal_relative_time($ticket['updated_at'])) ?></span>
                        </small>
                      </div>
                      <div class="p-queue-client">
                        <span class="portal-avatar <?= portal_e(portal_avatar_tone($ticket['company_name'])) ?>"><?= portal_e(portal_initials($ticket['company_name'])) ?></span>
                        <span><?= portal_e($ticket['company_name']) ?></span>
                      </div>
                      <div class="p-queue-badges">
                        <span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_priorities()[$ticket['priority']] ?? $ticket['priority']) ?></span>
                      </div>
                      <div class="p-queue-sla">
                        <?= portal_sla_html($ticket['sla_due_at'], $ticket['created_at'], $ticket['status'], 'p-sla-compact') ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>

              <?php if ($categoryRows !== []): ?>
                <?php
                  $catMax = max(1, ...array_map(static fn(array $row): int => (int) $row['qty'], $categoryRows));
                  $catTones = ['#12b657', '#0ea5e9', '#8b5cf6', '#f59e0b', '#14b8a6', '#64748b'];
                ?>
                <div style="margin-top:16px;padding-top:13px;border-top:1px solid var(--p-line)">
                  <div class="p-panel-head" style="margin-bottom:9px">
                    <div><h2 style="font-size:.8rem">Fila por categoria</h2><p>Concentração dos chamados ativos.</p></div>
                  </div>
                  <div class="p-health-list">
                    <?php foreach (array_slice($categoryRows, 0, 5) as $index => $row): ?>
                      <?php $catPercent = (int) round((int) $row['qty'] / $catMax * 100); ?>
                      <div class="p-health-item" style="--tone: <?= portal_e($catTones[$index % count($catTones)]) ?>">
                        <div class="p-health-top">
                          <span><?= portal_e(portal_badge_label(portal_categories(), (string) $row['category'])) ?></span>
                          <strong><?= (int) $row['qty'] ?></strong>
                        </div>
                        <div class="p-health-bar"><span style="width: <?= $catPercent ?>%"></span></div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>
            </section>

            <aside class="p-dash-side">
              <section class="p-panel">
                <div class="p-panel-head">
                  <div>
                    <h2>Saúde da fila</h2>
                    <p>Distribuição atual dos chamados ativos.</p>
                  </div>
                </div>
                <div class="p-health-list">
                  <?php foreach ($health as $item): ?>
                    <?php $percent = $activeTickets > 0 ? min(100, (int) round($item['count'] / $activeTickets * 100)) : 0; ?>
                    <div class="p-health-item" style="--tone: <?= portal_e($item['tone']) ?>">
                      <div class="p-health-top">
                        <span><?= portal_e($item['label']) ?></span>
                        <strong><?= (int) $item['count'] ?></strong>
                      </div>
                      <div class="p-health-bar"><span style="width: <?= $percent ?>%"></span></div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </section>

              <section class="p-panel">
                <div class="p-panel-head">
                  <div>
                    <h2>Resumo do dia</h2>
                    <p>Ritmo de abertura e resolução.</p>
                  </div>
                </div>
                <div class="p-mini-list">
                  <div class="p-mini-row">
                    <span class="p-mini-row-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg></span>
                    <span class="p-mini-row-copy"><strong>Novos hoje</strong><small>Chamados abertos nas últimas 24h</small></span>
                    <span class="p-mini-row-value"><?= $newToday ?></span>
                  </div>
                  <div class="p-mini-row">
                    <span class="p-mini-row-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 4 4L19 6"/></svg></span>
                    <span class="p-mini-row-copy"><strong>Resolvidos hoje</strong><small>Chamados encerrados hoje</small></span>
                    <span class="p-mini-row-value"><?= $resolvedToday ?></span>
                  </div>
                  <div class="p-mini-row">
                    <span class="p-mini-row-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.9 3.13-6.5 7-6.5s7 2.6 7 6.5"/></svg></span>
                    <span class="p-mini-row-copy"><strong>Sem responsável</strong><small>Fila aguardando atribuição</small></span>
                    <span class="p-mini-row-value" style="<?= $unassigned > 0 ? 'color:#b42318;font-weight:600' : '' ?>"><?= $unassigned ?></span>
                  </div>
                  <div class="p-mini-row">
                    <span class="p-mini-row-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="13" r="7.5"/><path d="M12 9.5V13l2.5 1.5"/></svg></span>
                    <span class="p-mini-row-copy"><strong>Tempo médio</strong><small>Resolução dos chamados fechados</small></span>
                    <span class="p-mini-row-value"><?= $avgResolutionLabel ?></span>
                  </div>
                  <div class="p-mini-row">
                    <span class="p-mini-row-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3.5 2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.8-5.2 2.8 1-5.8L3.5 9.7l5.9-.9L12 3.5Z"/></svg></span>
                    <span class="p-mini-row-copy"><strong>CSAT</strong><small>Satisfação das avaliações recebidas</small></span>
                    <span class="p-mini-row-value"><?= $csatCount > 0 ? number_format((float) $csatAvg, 1, ',', '.') . '/5' : '—' ?></span>
                  </div>
                </div>
              </section>
            </aside>
          </div>

          <div class="p-dash-lists">
            <section class="p-panel">
              <div class="p-panel-head">
                <div>
                  <h2>Volume de chamados</h2>
                  <p>Abertura diária nos últimos 14 dias.</p>
                </div>
                <a class="p-panel-link" href="./reports.php">Relatórios →</a>
              </div>
              <div class="p-chart-wrap"><canvas id="p-daily-chart"></canvas></div>
            </section>

            <section class="p-panel">
              <div class="p-panel-head">
                <div>
                  <h2>Distribuição por status</h2>
                  <p>Composição da base atual.</p>
                </div>
              </div>
              <?php if ($statusChart === []): ?>
                <div class="p-empty"><p>Sem chamados registrados.</p></div>
              <?php else: ?>
                <div class="p-donut-wrap"><canvas id="p-status-chart"></canvas></div>
                <ul class="p-legend">
                  <?php foreach ($statusChart as $item): ?>
                    <li><span style="background: <?= portal_e($item['color']) ?>"></span><?= portal_e($item['label']) ?><strong><?= (int) $item['qty'] ?></strong></li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
            </section>
          </div>

          <div class="p-dash-lists">
            <section class="p-panel">
              <div class="p-panel-head">
                <div>
                  <h2>Projetos em andamento</h2>
                  <p>Delivery técnico estruturado para DBA, dados e IA aplicada.</p>
                </div>
                <a class="p-panel-link" href="./projects.php">Ver portfólio →</a>
              </div>
              <div class="p-projects">
                <?php foreach (array_slice($projects, 0, 3) as $project): ?>
                  <article class="p-project">
                    <div class="p-project-head">
                      <div>
                        <strong><?= portal_e($project['code']) ?> · <?= portal_e($project['name']) ?></strong>
                        <small><?= portal_e($project['client']) ?> · <?= portal_e($project['delivery_lead']) ?></small>
                      </div>
                      <span class="p-project-method"><?= portal_e(portal_project_frameworks()[$project['framework']] ?? $project['framework']) ?></span>
                    </div>
                    <div class="p-project-bar"><span style="width: <?= (int) $project['progress'] ?>%"></span></div>
                    <div class="p-project-foot"><span><?= portal_e($project['sprint_label']) ?></span><strong><?= (int) $project['progress'] ?>%</strong></div>
                  </article>
                <?php endforeach; ?>
              </div>
            </section>

            <section class="p-panel">
              <div class="p-panel-head">
                <div>
                  <h2>Agenda do time</h2>
                  <p>Rituais, marcos e janelas de atendimento.</p>
                </div>
                <a class="p-panel-link" href="./agenda.php">Abrir agenda →</a>
              </div>
              <div class="p-mini-list">
                <?php foreach ($agendaPreview as $event): ?>
                  <div class="p-mini-row">
                    <span class="p-mini-row-icon" aria-hidden="true">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16"/></svg>
                    </span>
                    <span class="p-mini-row-copy">
                      <strong><?= portal_e($event['title']) ?></strong>
                      <small><?= portal_e($event['subtitle']) ?></small>
                    </span>
                    <span class="p-mini-row-value"><?= portal_e(date('d/m H:i', strtotime((string) $event['date']))) ?></span>
                  </div>
                <?php endforeach; ?>
              </div>
            </section>
          </div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
(function () {
  if (typeof Chart === "undefined") return;

  Chart.defaults.font.family = 'Inter, system-ui, sans-serif';
  Chart.defaults.font.size = 10;
  Chart.defaults.color = '#93a1b0';

  var daily = <?= json_encode($daily, JSON_UNESCAPED_UNICODE) ?>;
  var dailyEl = document.getElementById('p-daily-chart');
  if (dailyEl) {
    new Chart(dailyEl, {
      type: 'bar',
      data: {
        labels: daily.map(function (d) { return d.label; }),
        datasets: [{
          data: daily.map(function (d) { return d.qty; }),
          backgroundColor: '#12b657',
          hoverBackgroundColor: '#0a8f45',
          borderRadius: 5,
          maxBarThickness: 24
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
          x: { grid: { display: false }, ticks: { color: '#93a1b0' } },
          y: { beginAtZero: true, ticks: { precision: 0, color: '#93a1b0' }, grid: { color: '#eef2ef' } }
        }
      }
    });
  }

  var status = <?= json_encode($statusChart, JSON_UNESCAPED_UNICODE) ?>;
  var statusEl = document.getElementById('p-status-chart');
  if (statusEl && status.length) {
    new Chart(statusEl, {
      type: 'doughnut',
      data: {
        labels: status.map(function (s) { return s.label; }),
        datasets: [{
          data: status.map(function (s) { return s.qty; }),
          backgroundColor: status.map(function (s) { return s.color; }),
          borderWidth: 0,
          hoverOffset: 4
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '68%',
        plugins: { legend: { display: false } }
      }
    });
  }
})();
</script>
<?php portal_render_end(true); ?>
