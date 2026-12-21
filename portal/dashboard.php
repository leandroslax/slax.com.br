<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/index.php');
}

$uid = (int) $user['id'];

// ── KPIs principais ───────────────────────────────────────────────────────────
$stats = portal_fetch_one($pdo,
    "SELECT
        COUNT(*) AS total,
        SUM(status IN ('open','in_progress','waiting_client','waiting_vendor','resolved')) AS active_count,
        SUM(status = 'closed') AS closed_count,
        SUM(priority = 'critical') AS critical_count,
        SUM(status = 'closed' AND sla_due_at IS NOT NULL AND closed_at <= sla_due_at) AS sla_ok,
        SUM(status = 'closed' AND sla_due_at IS NOT NULL) AS sla_total,
        AVG(CASE WHEN status = 'closed' AND closed_at IS NOT NULL
                 THEN TIMESTAMPDIFF(HOUR, created_at, closed_at) END) AS avg_resolution_hours
     FROM tickets WHERE user_id = :uid",
    ['uid' => $uid]
) ?? [];

$total          = (int)   ($stats['total']               ?? 0);
$active         = (int)   ($stats['active_count']        ?? 0);
$closed         = (int)   ($stats['closed_count']        ?? 0);
$critical       = (int)   ($stats['critical_count']      ?? 0);
$slaOk          = (int)   ($stats['sla_ok']              ?? 0);
$slaTotal       = (int)   ($stats['sla_total']           ?? 0);
$slaRate        = $slaTotal > 0 ? round($slaOk / $slaTotal * 100) : null;
$avgHours       = $stats['avg_resolution_hours'] !== null ? (float) $stats['avg_resolution_hours'] : null;
$resolutionRate = $total > 0 ? round($closed / $total * 100) : 0;

// Formata tempo médio de resolução
$avgResolutionLabel = '—';
if ($avgHours !== null) {
    if ($avgHours < 1) {
        $avgResolutionLabel = '< 1h';
    } elseif ($avgHours < 24) {
        $avgResolutionLabel = round($avgHours, 1) . 'h';
    } else {
        $avgResolutionLabel = round($avgHours / 24, 1) . ' dias';
    }
}

// ── Distribuição por categoria ─────────────────────────────────────────────
$byCat = portal_fetch_all($pdo,
    "SELECT category, COUNT(*) AS qty
     FROM tickets WHERE user_id = :uid
     GROUP BY category ORDER BY qty DESC",
    ['uid' => $uid]
);

// ── Distribuição por status ────────────────────────────────────────────────
$byStatus = portal_fetch_all($pdo,
    "SELECT status, COUNT(*) AS qty
     FROM tickets WHERE user_id = :uid
     GROUP BY status",
    ['uid' => $uid]
);

// ── Tickets por mês (últimos 6 meses) ────────────────────────────────────
$byMonth = portal_fetch_all($pdo,
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS month_key,
            DATE_FORMAT(created_at, '%b %Y')  AS month_label,
            COUNT(*) AS qty
     FROM tickets
     WHERE user_id = :uid AND created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
     GROUP BY month_key, month_label
     ORDER BY month_key ASC",
    ['uid' => $uid]
);

// ── Últimos chamados ──────────────────────────────────────────────────────
$tickets = portal_fetch_all($pdo,
    'SELECT public_id, subject, category, priority, status, sla_due_at, updated_at, closure_decision
     FROM tickets
     WHERE user_id = :uid
     ORDER BY updated_at DESC
     LIMIT 8',
    ['uid' => $uid]
);

// ── Chamados que precisam de ação do cliente ──────────────────────────────
$needAction = portal_fetch_all($pdo,
    "SELECT public_id, subject, status, updated_at
     FROM tickets
     WHERE user_id = :uid AND status IN ('waiting_client','resolved')
     ORDER BY updated_at ASC LIMIT 5",
    ['uid' => $uid]
);

$categories = portal_categories();
$statuses   = portal_statuses();

portal_render_start('Visão geral', [
    'app_shell'   => true,
    'site_root'   => '..',
    'portal_root' => '.',
    'active'      => './dashboard.php',
    'user'        => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Portal do cliente</p>
              <h1>Olá, <?= portal_e(explode(' ', $user['full_name'])[0]) ?>. Aqui está seu panorama de atendimento.</h1>
              <p class="portal-muted">Acompanhe o status da sua operação, histórico de chamados e indicadores de qualidade.</p>
            </div>
            <div class="portal-page-actions">
              <a class="button secondary" href="./meu-relatorio.php">Ver relatório completo</a>
              <a class="button primary"   href="./new-ticket.php">Abrir chamado</a>
            </div>
          </div>

          <?php if ($needAction !== []): ?>
          <div class="dash-action-banner">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v4M12 17h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <div>
              <strong>Sua ação é necessária em <?= count($needAction) ?> chamado<?= count($needAction) > 1 ? 's' : '' ?>.</strong>
              <?php foreach ($needAction as $na): ?>
                <a href="./ticket.php?id=<?= portal_e($na['public_id']) ?>">
                  <?= portal_e($na['public_id']) ?> — <?= portal_e(portal_excerpt($na['subject'], 52)) ?>
                  <span class="portal-badge status-<?= portal_e($na['status']) ?>" style="font-size:.7rem"><?= portal_e(portal_status_short($na['status'])) ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endif; ?>

          <!-- KPIs principais -->
          <div class="dash-kpi-grid">
            <article class="dash-kpi-card">
              <span class="dash-kpi-label">Total de chamados</span>
              <strong class="dash-kpi-value"><?= $total ?></strong>
              <p class="dash-kpi-desc"><?= $active ?> ativo<?= $active !== 1 ? 's' : '' ?> agora</p>
            </article>
            <article class="dash-kpi-card <?= $closed > 0 ? 'is-positive' : '' ?>">
              <span class="dash-kpi-label">Taxa de resolução</span>
              <strong class="dash-kpi-value"><?= $resolutionRate ?>%</strong>
              <p class="dash-kpi-desc"><?= $closed ?> chamado<?= $closed !== 1 ? 's' : '' ?> encerrado<?= $closed !== 1 ? 's' : '' ?></p>
            </article>
            <article class="dash-kpi-card">
              <span class="dash-kpi-label">Tempo médio de resolução</span>
              <strong class="dash-kpi-value"><?= portal_e($avgResolutionLabel) ?></strong>
              <p class="dash-kpi-desc">Média dos chamados encerrados</p>
            </article>
            <article class="dash-kpi-card <?= $slaRate !== null ? ($slaRate >= 90 ? 'is-positive' : ($slaRate >= 70 ? 'is-warning' : 'is-danger')) : '' ?>">
              <span class="dash-kpi-label">SLA no prazo</span>
              <strong class="dash-kpi-value"><?= $slaRate !== null ? $slaRate . '%' : '—' ?></strong>
              <p class="dash-kpi-desc"><?= $slaOk ?> / <?= $slaTotal ?> chamados dentro do prazo</p>
            </article>
            <?php if ($critical > 0): ?>
            <article class="dash-kpi-card is-danger">
              <span class="dash-kpi-label">Prioridade crítica</span>
              <strong class="dash-kpi-value"><?= $critical ?></strong>
              <p class="dash-kpi-desc">Chamados com impacto máximo</p>
            </article>
            <?php endif; ?>
          </div>

          <div class="dash-main-grid">

            <!-- Chamados por mês -->
            <section class="portal-section-card dash-chart-card">
              <div class="portal-section-head">
                <div>
                  <h2>Chamados por mês</h2>
                  <p>Evolução da abertura de chamados nos últimos 6 meses.</p>
                </div>
              </div>
              <?php if ($byMonth !== []): ?>
              <div class="dash-chart-wrap">
                <canvas id="chart-monthly" height="180"></canvas>
              </div>
              <?php else: ?>
              <p class="portal-muted" style="padding:20px 0">Sem chamados registrados nos últimos 6 meses.</p>
              <?php endif; ?>
            </section>

            <!-- Distribuição por status -->
            <section class="portal-section-card dash-donut-card">
              <div class="portal-section-head">
                <div>
                  <h2>Por status</h2>
                  <p>Distribuição atual da fila.</p>
                </div>
              </div>
              <?php if ($byStatus !== []): ?>
              <div class="dash-chart-wrap" style="max-width:220px;margin:0 auto">
                <canvas id="chart-status" height="220"></canvas>
              </div>
              <ul class="dash-legend">
                <?php foreach ($byStatus as $row): ?>
                  <li><span class="portal-badge status-<?= portal_e($row['status']) ?>"><?= portal_e($statuses[$row['status']] ?? $row['status']) ?></span> <strong><?= (int) $row['qty'] ?></strong></li>
                <?php endforeach; ?>
              </ul>
              <?php else: ?>
              <p class="portal-muted" style="padding:20px 0">Sem dados.</p>
              <?php endif; ?>
            </section>

            <!-- Últimos chamados -->
            <section class="portal-section-card dash-table-card">
              <div class="portal-section-head">
                <div>
                  <h2>Últimos chamados</h2>
                  <p>As últimas movimentações registradas na sua operação.</p>
                </div>
                <a class="button secondary" href="./tickets.php">Ver todos</a>
              </div>
              <div class="portal-table-wrap">
                <table class="portal-table portal-table-ops">
                  <thead>
                    <tr>
                      <th>Chamado</th>
                      <th>Prioridade</th>
                      <th>Status</th>
                      <th>SLA</th>
                      <th>Atualizado</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if ($tickets === []): ?>
                      <tr><td colspan="5">Nenhum chamado encontrado.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($tickets as $ticket): ?>
                      <?php $timer = portal_sla_timer($ticket['sla_due_at'], $ticket['status']); ?>
                      <tr class="portal-ticket-row <?= ($timer['state'] ?? '') === 'overdue' ? 'is-overdue' : '' ?>"
                          onclick="window.location='./ticket.php?id=<?= portal_e($ticket['public_id']) ?>'" style="cursor:pointer">
                        <td>
                          <strong style="display:block;color:#173159"><?= portal_e($ticket['public_id']) ?></strong>
                          <span style="color:#7988a3;font-size:.8rem"><?= portal_e(portal_excerpt($ticket['subject'], 50)) ?></span>
                        </td>
                        <td><span class="portal-badge priority-<?= portal_e($ticket['priority']) ?>"><?= portal_e(portal_badge_label(portal_priorities(), $ticket['priority'])) ?></span></td>
                        <td><span class="portal-badge status-<?= portal_e($ticket['status']) ?>"><?= portal_e(portal_status_short($ticket['status'])) ?></span></td>
                        <td>
                          <span class="portal-sla-live portal-sla-live-<?= portal_e($timer['state']) ?>"
                                data-deadline="<?= portal_e((string) $ticket['sla_due_at']) ?>"
                                data-status="<?= portal_e($ticket['status']) ?>">
                            <?= portal_e($timer['label']) ?>
                          </span>
                        </td>
                        <td style="white-space:nowrap;color:#9bb1c7;font-size:.8rem"><?= portal_e(portal_format_datetime($ticket['updated_at'])) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </section>

            <!-- Distribuição por categoria -->
            <section class="portal-section-card dash-cat-card">
              <div class="portal-section-head">
                <div>
                  <h2>Por categoria</h2>
                  <p>Concentração de demanda por área técnica.</p>
                </div>
              </div>
              <?php if ($byCat !== []): ?>
                <?php $catMax = max(array_column($byCat, 'qty')); ?>
                <div class="dash-bar-list">
                  <?php foreach ($byCat as $row): ?>
                    <?php $pct = $catMax > 0 ? round((int)$row['qty'] / $catMax * 100) : 0; ?>
                    <div class="dash-bar-item">
                      <span class="dash-bar-label"><?= portal_e($categories[$row['category']] ?? $row['category']) ?></span>
                      <div class="dash-bar-track">
                        <div class="dash-bar-fill" style="width:<?= $pct ?>%"></div>
                      </div>
                      <span class="dash-bar-qty"><?= (int) $row['qty'] ?></span>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <p class="portal-muted" style="padding:20px 0">Sem chamados registrados.</p>
              <?php endif; ?>

              <div style="margin-top:20px;padding-top:16px;border-top:1px solid rgba(215,226,239,.6)">
                <a class="button secondary" href="./meu-relatorio.php" style="width:100%;text-align:center">
                  Ver relatório completo →
                </a>
              </div>
            </section>

          </div>

<style>
/* ── Banner de ação necessária ────────────────────────────────────────────── */
.dash-action-banner {
  display: flex;
  gap: 14px;
  align-items: flex-start;
  padding: 14px 18px;
  background: rgba(245,158,11,.07);
  border: 1px solid rgba(245,158,11,.25);
  border-radius: 12px;
  color: #92400e;
}
.dash-action-banner svg {
  flex-shrink: 0;
  width: 20px; height: 20px;
  margin-top: 2px;
  color: #d97706;
}
.dash-action-banner strong { display: block; margin-bottom: 6px; font-size: .9rem; color: #78350f; }
.dash-action-banner a {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: .82rem;
  font-weight: 600;
  color: #92400e;
  text-decoration: none;
  margin-top: 4px;
}
.dash-action-banner a:hover { text-decoration: underline; }

/* ── KPI grid ─────────────────────────────────────────────────────────────── */
.dash-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: 14px;
}
.dash-kpi-card {
  background: #fff;
  border: 1px solid rgba(215,226,239,.85);
  border-radius: 14px;
  padding: 18px 20px;
  box-shadow: 0 2px 8px rgba(15,23,42,.04);
  border-left: 4px solid rgba(215,226,239,.8);
}
.dash-kpi-card.is-positive { border-left-color: #11b89a; }
.dash-kpi-card.is-warning  { border-left-color: #f59e0b; }
.dash-kpi-card.is-danger   { border-left-color: #ef4444; }
.dash-kpi-label {
  display: block;
  font-size: .7rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .07em;
  color: #7988a3;
  margin-bottom: 6px;
}
.dash-kpi-value {
  display: block;
  font-size: 2rem;
  font-weight: 800;
  color: #173159;
  line-height: 1;
  margin-bottom: 6px;
}
.dash-kpi-desc {
  font-size: .78rem;
  color: #9bb1c7;
  margin: 0;
}

/* ── Main grid ───────────────────────────────────────────────────────────── */
.dash-main-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  grid-template-rows: auto auto;
  gap: 16px;
}
.dash-chart-card { grid-column: 1; }
.dash-donut-card { grid-column: 2; }
.dash-table-card { grid-column: 1 / -1; }
.dash-cat-card   { grid-column: 1 / -1; }

@media (max-width: 860px) {
  .dash-main-grid { grid-template-columns: 1fr; }
  .dash-chart-card, .dash-donut-card, .dash-table-card, .dash-cat-card { grid-column: 1; }
}

.dash-chart-wrap { padding: 8px 0; position: relative; }

/* ── Legend ──────────────────────────────────────────────────────────────── */
.dash-legend {
  list-style: none;
  margin: 12px 0 0;
  padding: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 8px 14px;
}
.dash-legend li {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: .8rem;
  color: #48658d;
}
.dash-legend strong { color: #173159; }

/* ── Bar list ────────────────────────────────────────────────────────────── */
.dash-bar-list { display: grid; gap: 10px; }
.dash-bar-item {
  display: grid;
  grid-template-columns: 1fr auto auto;
  align-items: center;
  gap: 10px;
}
.dash-bar-label { font-size: .82rem; color: #48658d; font-weight: 600; }
.dash-bar-track {
  width: 100%;
  height: 8px;
  border-radius: 999px;
  background: rgba(215,226,239,.6);
  overflow: hidden;
  min-width: 80px;
}
.dash-bar-fill {
  height: 100%;
  border-radius: 999px;
  background: linear-gradient(90deg, #1f79ff, #11b89a);
  transition: width .4s ease;
}
.dash-bar-qty { font-size: .82rem; font-weight: 800; color: #173159; min-width: 24px; text-align: right; }
</style>

<?php
// Dados JSON para Chart.js
$monthLabels  = json_encode(array_column($byMonth, 'month_label'));
$monthValues  = json_encode(array_map('intval', array_column($byMonth, 'qty')));

$statusColors = [
    'open'            => '#1f79ff',
    'in_progress'     => '#8b5cf6',
    'waiting_client'  => '#f59e0b',
    'waiting_vendor'  => '#ec4899',
    'resolved'        => '#11b89a',
    'closed'          => '#64748b',
];
$statusLabelsJs = json_encode(array_map(fn($r) => $statuses[$r['status']] ?? $r['status'], $byStatus));
$statusValuesJs = json_encode(array_map(fn($r) => (int)$r['qty'], $byStatus));
$statusColorsJs = json_encode(array_map(fn($r) => $statusColors[$r['status']] ?? '#cbd5e1', $byStatus));
?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
(function() {
  Chart.defaults.font.family = "'Inter', 'Segoe UI', sans-serif";
  Chart.defaults.color = '#7988a3';

  <?php if ($byMonth !== []): ?>
  new Chart(document.getElementById('chart-monthly'), {
    type: 'bar',
    data: {
      labels: <?= $monthLabels ?>,
      datasets: [{
        label: 'Chamados abertos',
        data: <?= $monthValues ?>,
        backgroundColor: 'rgba(31,121,255,0.18)',
        borderColor: '#1f79ff',
        borderWidth: 2,
        borderRadius: 6,
      }]
    },
    options: {
      responsive: true,
      plugins: { legend: { display: false } },
      scales: {
        y: { beginAtZero: true, grid: { color: 'rgba(215,226,239,0.5)' }, ticks: { precision: 0 } },
        x: { grid: { display: false } }
      }
    }
  });
  <?php endif; ?>

  <?php if ($byStatus !== []): ?>
  new Chart(document.getElementById('chart-status'), {
    type: 'doughnut',
    data: {
      labels: <?= $statusLabelsJs ?>,
      datasets: [{
        data: <?= $statusValuesJs ?>,
        backgroundColor: <?= $statusColorsJs ?>,
        borderWidth: 2,
        borderColor: '#fff',
      }]
    },
    options: {
      responsive: true,
      cutout: '65%',
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: { label: function(ctx) { return ' ' + ctx.label + ': ' + ctx.raw; } } }
      }
    }
  });
  <?php endif; ?>
})();
</script>
<?php portal_render_end(true); ?>
