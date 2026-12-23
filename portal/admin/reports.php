<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
[$scopeSql, $scopeParams] = portal_ticket_scope_sql();

// ── KPIs ──────────────────────────────────────────────────────────────────────
$kpis = portal_fetch_one($pdo, "
    SELECT
        COUNT(*)                                                    AS total,
        SUM(status IN ('open', 'in_progress', 'waiting_client', 'waiting_vendor', 'resolved')) AS open_count,
        SUM(status = 'open')                                        AS new_count,
        SUM(status = 'closed')                                      AS resolved_count,
        SUM(DATE(created_at) = CURDATE())                           AS created_today,
        SUM(status = 'closed' AND DATE(resolved_at_calc) = CURDATE()) AS resolved_today,
        SUM(sla_due_at IS NOT NULL AND status NOT IN ('closed') AND sla_due_at < NOW()) AS sla_breached,
        SUM(sla_due_at IS NOT NULL AND status = 'closed' AND (closed_at IS NULL OR closed_at <= sla_due_at)) AS sla_met,
        SUM(sla_due_at IS NOT NULL)                                 AS sla_total,
        AVG(CASE WHEN status = 'closed' AND closed_at IS NOT NULL
                 THEN TIMESTAMPDIFF(HOUR, created_at, closed_at) END) AS avg_resolution_hours
    FROM (
        SELECT *, COALESCE(closed_at, updated_at) AS resolved_at_calc
        FROM tickets t WHERE 1 = 1{$scopeSql}
    ) t
", $scopeParams) ?? [];

$total            = (int) ($kpis['total'] ?? 0);
$openCount        = (int) ($kpis['open_count'] ?? 0);
$newCount         = (int) ($kpis['new_count'] ?? 0);
$resolvedCount    = (int) ($kpis['resolved_count'] ?? 0);
$createdToday     = (int) ($kpis['created_today'] ?? 0);
$resolvedToday    = (int) ($kpis['resolved_today'] ?? 0);
$slaBreached      = (int) ($kpis['sla_breached'] ?? 0);
$slaMet           = (int) ($kpis['sla_met'] ?? 0);
$slaTotal         = (int) ($kpis['sla_total'] ?? 0);
$slaCompliance    = $slaTotal > 0 ? round(($slaMet / $slaTotal) * 100, 1) : null;
$avgHours         = $kpis['avg_resolution_hours'] !== null ? round((float) $kpis['avg_resolution_hours'], 1) : null;

// ── Por status ────────────────────────────────────────────────────────────────
$byStatus = portal_fetch_all($pdo, "
    SELECT status, COUNT(*) AS qty
    FROM tickets t WHERE 1 = 1{$scopeSql}
    GROUP BY status
    ORDER BY FIELD(status, 'open','in_progress','waiting_client','waiting_vendor','resolved','closed')
", $scopeParams);

// ── Por prioridade ────────────────────────────────────────────────────────────
$byPriority = portal_fetch_all($pdo, "
    SELECT priority, COUNT(*) AS qty
    FROM tickets t WHERE 1 = 1{$scopeSql}
    GROUP BY priority
    ORDER BY FIELD(priority, 'critical','high','normal','low')
", $scopeParams);

// ── Por categoria ─────────────────────────────────────────────────────────────
$byCategory = portal_fetch_all($pdo, "
    SELECT category, COUNT(*) AS qty
    FROM tickets t WHERE 1 = 1{$scopeSql}
    GROUP BY category
    ORDER BY qty DESC
", $scopeParams);

// ── Série temporal — últimos 30 dias ─────────────────────────────────────────
$timeSeries = portal_fetch_all($pdo, "
    SELECT DATE(created_at) AS day, COUNT(*) AS qty
    FROM tickets t WHERE 1 = 1{$scopeSql} AND created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
    GROUP BY DATE(created_at)
    ORDER BY day ASC
", $scopeParams);

// Preenche dias sem chamados com 0
$tsMap = [];
foreach ($timeSeries as $row) {
    $tsMap[$row['day']] = (int) $row['qty'];
}
$tsLabels = [];
$tsValues = [];
for ($i = 29; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-{$i} days"));
    $tsLabels[] = date('d/m', strtotime($day));
    $tsValues[] = $tsMap[$day] ?? 0;
}

// ── Top clientes ──────────────────────────────────────────────────────────────
$topClients = portal_fetch_all($pdo, "
    SELECT u.company_name, u.full_name,
           COUNT(t.id) AS total,
           SUM(t.status IN ('open','in_progress','waiting_client','waiting_vendor','resolved')) AS open_count,
           SUM(t.status = 'closed') AS closed_count
    FROM tickets t
    INNER JOIN users u ON u.id = t.user_id
    WHERE 1 = 1{$scopeSql}
    GROUP BY u.id
    ORDER BY total DESC
    LIMIT 10
", $scopeParams);

// ── Tempo médio por prioridade ────────────────────────────────────────────────
$avgByPriority = portal_fetch_all($pdo, "
    SELECT priority,
           ROUND(AVG(TIMESTAMPDIFF(HOUR, created_at, closed_at)), 1) AS avg_hours,
           COUNT(*) AS qty
    FROM tickets t WHERE 1 = 1{$scopeSql} AND status = 'closed' AND closed_at IS NOT NULL
    GROUP BY priority
    ORDER BY FIELD(priority, 'critical','high','normal','low')
", $scopeParams);

// ── Helpers para JSON seguro ───────────────────────────────────────────────────
function js_json(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
}

portal_render_start('Relatórios', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/reports.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Relatórios</p>
              <h1>Análise de chamados e desempenho.</h1>
            </div>
            <div class="portal-page-actions">
              <button class="button secondary portal-print-button" type="button" onclick="window.print()">
                Exportar em PDF
              </button>
              <a class="button secondary" href="./time-report.php">⏱ Relatório de horas</a>
            </div>
          </div>

          <div class="portal-report-screen">
          <?php if ($total === 0): ?>
            <div class="portal-section-card" style="padding:40px;text-align:center;color:var(--text-soft)">
              Nenhum chamado registrado ainda. Os relatórios aparecem assim que os primeiros chamados forem abertos.
            </div>
          <?php else: ?>

          <!-- KPIs ─────────────────────────────────────────────────────────── -->
          <div class="portal-stats-grid portal-stats-grid--reports">
            <div class="portal-stat-card">
              <span>Total de chamados</span>
              <strong><?= $total ?></strong>
            </div>
            <div class="portal-stat-card">
              <span>Em aberto</span>
              <strong><?= $openCount ?></strong>
            </div>
            <div class="portal-stat-card">
              <span>Novos hoje</span>
              <strong><?= $createdToday ?></strong>
            </div>
            <div class="portal-stat-card">
              <span>Resolvidos hoje</span>
              <strong><?= $resolvedToday ?></strong>
            </div>
            <div class="portal-stat-card">
              <span>Conformidade SLA</span>
              <strong><?= $slaCompliance !== null ? $slaCompliance . '%' : '—' ?></strong>
            </div>
            <div class="portal-stat-card <?= $slaBreached > 0 ? 'portal-stat-card--alert' : '' ?>">
              <span>SLA em violação</span>
              <strong><?= $slaBreached ?></strong>
            </div>
            <div class="portal-stat-card">
              <span>Tempo médio resolução</span>
              <strong><?= $avgHours !== null ? $avgHours . 'h' : '—' ?></strong>
            </div>
            <div class="portal-stat-card">
              <span>Resolvidos / total</span>
              <strong><?= $resolvedCount ?> / <?= $total ?></strong>
            </div>
          </div>

          <!-- Série temporal ────────────────────────────────────────────────── -->
          <div class="portal-section-card portal-report-card">
            <h2>Chamados abertos — últimos 30 dias</h2>
            <div class="portal-chart-wrap portal-chart-wrap--timeline">
              <canvas id="chartTimeline"></canvas>
            </div>
          </div>

          <!-- Status + Prioridade ────────────────────────────────────────────── -->
          <div class="portal-report-row">
            <div class="portal-section-card portal-report-card">
              <h2>Por status</h2>
              <div class="portal-chart-wrap portal-chart-wrap--half portal-chart-wrap--donut">
                <canvas id="chartStatus"></canvas>
              </div>
            </div>
            <div class="portal-section-card portal-report-card">
              <h2>Por prioridade</h2>
              <div class="portal-chart-wrap portal-chart-wrap--half portal-chart-wrap--donut">
                <canvas id="chartPriority"></canvas>
              </div>
            </div>
          </div>

          <!-- Categoria ─────────────────────────────────────────────────────── -->
          <div class="portal-section-card portal-report-card">
            <h2>Por categoria</h2>
            <div class="portal-chart-wrap portal-chart-wrap--medium">
              <canvas id="chartCategory"></canvas>
            </div>
          </div>

          <?php if ($avgByPriority !== []): ?>
          <!-- Tempo médio por prioridade ────────────────────────────────────── -->
          <div class="portal-section-card portal-report-card">
            <h2>Tempo médio de resolução por prioridade</h2>
            <div class="portal-chart-wrap portal-chart-wrap--medium">
              <canvas id="chartAvgTime"></canvas>
            </div>
          </div>
          <?php endif; ?>

          <!-- Top clientes ───────────────────────────────────────────────────── -->
          <?php if ($topClients !== []): ?>
          <div class="portal-section-card portal-report-card">
            <h2>Volume por cliente</h2>
            <div class="portal-table-wrap">
              <table class="portal-table">
                <thead>
                  <tr>
                    <th>Empresa</th>
                    <th>Responsável</th>
                    <th>Total</th>
                    <th>Em aberto</th>
                    <th>Resolvidos</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($topClients as $client): ?>
                    <tr>
                      <td><?= portal_e($client['company_name']) ?></td>
                      <td><?= portal_e($client['full_name']) ?></td>
                      <td><strong><?= (int) $client['total'] ?></strong></td>
                      <td><?= (int) $client['open_count'] ?></td>
                      <td><?= (int) $client['closed_count'] ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
          <?php endif; ?>

          <?php endif; ?>
          </div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js" crossorigin="anonymous"></script>
<script>
(function () {
  const ACCENT   = '#1f79ff';
  const SOFT     = 'rgba(31,121,255,0.12)';
  const GRID     = 'rgba(191,208,228,0.5)';
  const FONT     = "'Inter', 'Arial', sans-serif";

  const STATUS_COLORS = {
    open:           '#1f79ff',
    in_progress:    '#f59e0b',
    waiting_client: '#8b5cf6',
    waiting_vendor: '#7c3aed',
    resolved:       '#10b981',
    closed:         '#94a3b8',
  };
  const PRIORITY_COLORS = {
    critical: '#ef4444',
    high:     '#f97316',
    normal:   '#1f79ff',
    low:      '#94a3b8',
  };
  const CAT_PALETTE = [
    '#1f79ff','#10b981','#f59e0b','#8b5cf6',
    '#ef4444','#06b6d4','#f97316','#64748b',
  ];

  Chart.defaults.font.family = FONT;
  Chart.defaults.font.size   = 13;
  Chart.defaults.color       = '#4b678e';

  function baseOptions(extra = {}) {
    return {
      responsive: true,
      maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { padding: 10, cornerRadius: 8 } },
      ...extra,
    };
  }

  // ── Timeline ───────────────────────────────────────────────────────────────
  const tsLabels = <?= js_json($tsLabels) ?>;
  const tsValues = <?= js_json($tsValues) ?>;

  new Chart(document.getElementById('chartTimeline'), {
    type: 'line',
    data: {
      labels: tsLabels,
      datasets: [{
        data: tsValues,
        borderColor: ACCENT,
        backgroundColor: SOFT,
        fill: true,
        tension: 0.38,
        pointRadius: 3,
        pointBackgroundColor: ACCENT,
      }],
    },
    options: baseOptions({
      scales: {
        x: { grid: { color: GRID }, ticks: { maxTicksLimit: 10 } },
        y: { grid: { color: GRID }, beginAtZero: true, ticks: { stepSize: 1 } },
      },
    }),
  });

  // ── Status ─────────────────────────────────────────────────────────────────
  const statusData = <?= js_json(array_values($byStatus)) ?>;
  const statusLabels = <?= js_json(array_column($byStatus, 'status')) ?>;
  const statusMap    = <?= js_json(portal_statuses()) ?>;

  new Chart(document.getElementById('chartStatus'), {
    type: 'doughnut',
    data: {
      labels: statusLabels.map(s => statusMap[s] || s),
      datasets: [{
        data: statusData.map(r => r.qty),
        backgroundColor: statusLabels.map(s => STATUS_COLORS[s] || '#94a3b8'),
        borderWidth: 2,
        borderColor: '#fff',
        hoverOffset: 6,
      }],
    },
    options: {
      ...baseOptions(),
      plugins: {
        legend: { display: true, position: 'bottom', labels: { padding: 16, usePointStyle: true } },
      },
    },
  });

  // ── Prioridade ─────────────────────────────────────────────────────────────
  const prioData   = <?= js_json(array_values($byPriority)) ?>;
  const prioLabels = <?= js_json(array_column($byPriority, 'priority')) ?>;
  const prioMap    = <?= js_json(portal_priorities()) ?>;

  new Chart(document.getElementById('chartPriority'), {
    type: 'doughnut',
    data: {
      labels: prioLabels.map(p => prioMap[p] || p),
      datasets: [{
        data: prioData.map(r => r.qty),
        backgroundColor: prioLabels.map(p => PRIORITY_COLORS[p] || '#94a3b8'),
        borderWidth: 2,
        borderColor: '#fff',
        hoverOffset: 6,
      }],
    },
    options: {
      ...baseOptions(),
      plugins: {
        legend: { display: true, position: 'bottom', labels: { padding: 16, usePointStyle: true } },
      },
    },
  });

  // ── Categoria ──────────────────────────────────────────────────────────────
  const catData   = <?= js_json(array_values($byCategory)) ?>;
  const catLabels = <?= js_json(array_column($byCategory, 'category')) ?>;
  const catMap    = <?= js_json(portal_categories()) ?>;

  new Chart(document.getElementById('chartCategory'), {
    type: 'bar',
    data: {
      labels: catLabels.map(c => catMap[c] || c),
      datasets: [{
        data: catData.map(r => r.qty),
        backgroundColor: catLabels.map((_, i) => CAT_PALETTE[i % CAT_PALETTE.length]),
        borderRadius: 6,
        borderSkipped: false,
      }],
    },
    options: baseOptions({
      indexAxis: 'y',
      scales: {
        x: { grid: { color: GRID }, beginAtZero: true, ticks: { stepSize: 1 } },
        y: { grid: { display: false } },
      },
    }),
  });

  <?php if ($avgByPriority !== []): ?>
  // ── Tempo médio por prioridade ─────────────────────────────────────────────
  const avgData   = <?= js_json(array_values($avgByPriority)) ?>;
  const avgLabels = <?= js_json(array_column($avgByPriority, 'priority')) ?>;

  new Chart(document.getElementById('chartAvgTime'), {
    type: 'bar',
    data: {
      labels: avgLabels.map(p => prioMap[p] || p),
      datasets: [{
        label: 'Horas',
        data: avgData.map(r => r.avg_hours),
        backgroundColor: avgLabels.map(p => PRIORITY_COLORS[p] || '#94a3b8'),
        borderRadius: 6,
        borderSkipped: false,
      }],
    },
    options: baseOptions({
      scales: {
        x: { grid: { display: false } },
        y: { grid: { color: GRID }, beginAtZero: true, title: { display: true, text: 'Horas' } },
      },
      plugins: {
        legend: { display: false },
        tooltip: {
          callbacks: {
            label: ctx => ` ${ctx.parsed.y}h (${avgData[ctx.dataIndex]?.qty ?? 0} chamados)`,
          },
          padding: 10,
          cornerRadius: 8,
        },
      },
    }),
  });
  <?php endif; ?>
})();
</script>
<style>
.portal-print-button {
  white-space: nowrap;
}

@media print {
  @page {
    size: A4 portrait;
    margin: 12mm;
  }

  html,
  body {
    background: #fff !important;
  }

  .portal-app-header,
  .portal-admin-rail,
  .portal-page-actions .button:not(.portal-print-button),
  .portal-print-button,
  script {
    display: none !important;
  }

  .portal-main,
  .portal-admin-shell,
  .portal-admin-workspace,
  .portal-panel,
  .portal-admin-panel {
    display: block !important;
    width: 100% !important;
    max-width: none !important;
    margin: 0 !important;
    padding: 0 !important;
    background: #fff !important;
    box-shadow: none !important;
    border: 0 !important;
  }

  .portal-page-head {
    display: block !important;
    margin-bottom: 16px !important;
    padding-bottom: 10px !important;
    border-bottom: 1px solid #dbe4f0 !important;
  }

  .portal-page-head h1 {
    font-size: 24pt !important;
    line-height: 1.15 !important;
    margin-bottom: 6px !important;
  }

  .portal-stats-grid,
  .portal-report-row {
    gap: 10px !important;
  }

  .portal-stat-card,
  .portal-section-card {
    break-inside: avoid;
    page-break-inside: avoid;
    box-shadow: none !important;
    border: 1px solid #dbe4f0 !important;
  }

  .portal-table {
    font-size: 11px !important;
  }

  canvas {
    max-width: 100% !important;
  }
}
</style>
<?php portal_render_end(true); ?>
