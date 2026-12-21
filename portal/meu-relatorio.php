<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/index.php');
}

$uid = (int) $user['id'];

// ── Período selecionado (padrão: últimos 12 meses) ─────────────────────────
$period    = trim((string) ($_GET['period'] ?? '12'));
$validPeriods = ['3' => '3 meses', '6' => '6 meses', '12' => '12 meses', 'all' => 'Todo o período'];
if (!isset($validPeriods[$period])) {
    $period = '12';
}

$dateFilter = $period === 'all' ? '' : "AND created_at >= DATE_SUB(NOW(), INTERVAL {$period} MONTH)";

// ── KPIs do período ────────────────────────────────────────────────────────
$stats = portal_fetch_one($pdo,
    "SELECT
        COUNT(*) AS total,
        SUM(status IN ('open','in_progress','waiting_client','waiting_vendor','resolved')) AS active_count,
        SUM(status = 'closed') AS closed_count,
        SUM(priority = 'critical') AS critical_count,
        SUM(priority = 'high') AS high_count,
        SUM(priority = 'normal') AS normal_count,
        SUM(priority = 'low') AS low_count,
        SUM(status = 'closed' AND sla_due_at IS NOT NULL AND closed_at <= sla_due_at) AS sla_ok,
        SUM(status = 'closed' AND sla_due_at IS NOT NULL AND closed_at > sla_due_at)  AS sla_breach,
        SUM(status = 'closed' AND sla_due_at IS NOT NULL) AS sla_total,
        AVG(CASE WHEN status = 'closed' AND closed_at IS NOT NULL
                 THEN TIMESTAMPDIFF(HOUR, created_at, closed_at) END) AS avg_hours,
        MIN(CASE WHEN status = 'closed' AND closed_at IS NOT NULL
                 THEN TIMESTAMPDIFF(HOUR, created_at, closed_at) END) AS min_hours,
        MAX(CASE WHEN status = 'closed' AND closed_at IS NOT NULL
                 THEN TIMESTAMPDIFF(HOUR, created_at, closed_at) END) AS max_hours
     FROM tickets WHERE user_id = :uid {$dateFilter}",
    ['uid' => $uid]
) ?? [];

$total      = (int)   ($stats['total']         ?? 0);
$active     = (int)   ($stats['active_count']  ?? 0);
$closed     = (int)   ($stats['closed_count']  ?? 0);
$slaOk      = (int)   ($stats['sla_ok']        ?? 0);
$slaBreach  = (int)   ($stats['sla_breach']    ?? 0);
$slaTotal   = (int)   ($stats['sla_total']     ?? 0);
$slaRate    = $slaTotal > 0 ? round($slaOk / $slaTotal * 100) : null;
$avgHours   = isset($stats['avg_hours']) && $stats['avg_hours'] !== null ? (float) $stats['avg_hours'] : null;
$minHours   = isset($stats['min_hours']) && $stats['min_hours'] !== null ? (float) $stats['min_hours'] : null;
$maxHours   = isset($stats['max_hours']) && $stats['max_hours'] !== null ? (float) $stats['max_hours'] : null;
$resRate    = $total > 0 ? round($closed / $total * 100) : 0;

function fmt_hours(?float $h): string {
    if ($h === null) return '—';
    if ($h < 1)    return '< 1h';
    if ($h < 24)   return round($h, 1) . 'h';
    return round($h / 24, 1) . ' dias';
}

// ── Por mês ───────────────────────────────────────────────────────────────
$byMonthPeriod = $period === 'all' ? 24 : (int) $period;
$byMonth = portal_fetch_all($pdo,
    "SELECT DATE_FORMAT(created_at,'%Y-%m') AS mk,
            DATE_FORMAT(created_at,'%b/%y')  AS ml,
            COUNT(*) AS total,
            SUM(status = 'closed') AS closed_m
     FROM tickets WHERE user_id = :uid
       AND created_at >= DATE_SUB(NOW(), INTERVAL {$byMonthPeriod} MONTH)
     GROUP BY mk, ml ORDER BY mk ASC",
    ['uid' => $uid]
);

// ── Por categoria ─────────────────────────────────────────────────────────
$byCat = portal_fetch_all($pdo,
    "SELECT category,
            COUNT(*) AS total,
            SUM(status = 'closed') AS resolved,
            AVG(CASE WHEN status='closed' AND closed_at IS NOT NULL
                     THEN TIMESTAMPDIFF(HOUR, created_at, closed_at) END) AS avg_h
     FROM tickets WHERE user_id = :uid {$dateFilter}
     GROUP BY category ORDER BY total DESC",
    ['uid' => $uid]
);

// ── Por prioridade ────────────────────────────────────────────────────────
$byPriority = portal_fetch_all($pdo,
    "SELECT priority, COUNT(*) AS qty
     FROM tickets WHERE user_id = :uid {$dateFilter}
     GROUP BY priority ORDER BY FIELD(priority,'critical','high','normal','low')",
    ['uid' => $uid]
);

// ── Tempo médio por categoria ─────────────────────────────────────────────
$avgByCat = array_filter($byCat, fn($r) => $r['avg_h'] !== null);

$categories = portal_categories();
$priorities = portal_priorities();
$statuses   = portal_statuses();

portal_render_start('Meu relatório', [
    'app_shell'   => true,
    'site_root'   => '..',
    'portal_root' => '.',
    'active'      => './meu-relatorio.php',
    'user'        => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Relatório de atendimento</p>
              <h1>Seu histórico completo de suporte técnico.</h1>
              <p class="portal-muted">Indicadores de qualidade, SLA, tempo de resposta e distribuição de chamados para <?= portal_e($user['company_name']) ?>.</p>
            </div>
            <div class="portal-page-actions">
              <!-- Seletor de período -->
              <form method="get" action="./meu-relatorio.php" style="display:flex;gap:6px;align-items:center">
                <select name="period" class="rpt-period-select" onchange="this.form.submit()">
                  <?php foreach ($validPeriods as $k => $v): ?>
                    <option value="<?= portal_e($k) ?>" <?= $period === $k ? 'selected' : '' ?>><?= portal_e($v) ?></option>
                  <?php endforeach; ?>
                </select>
              </form>
              <button class="button secondary rpt-print-button" type="button" onclick="window.print()">
                Exportar em PDF
              </button>
              <a class="button secondary" href="./dashboard.php">← Voltar ao painel</a>
            </div>
          </div>

          <!-- KPIs -->
          <div class="rpt-kpi-grid">
            <article class="rpt-kpi">
              <span>Total</span>
              <strong><?= $total ?></strong>
              <p>Chamados no período</p>
            </article>
            <article class="rpt-kpi <?= $resRate >= 80 ? 'is-ok' : ($resRate >= 50 ? 'is-warn' : '') ?>">
              <span>Resolvidos</span>
              <strong><?= $resRate ?>%</strong>
              <p><?= $closed ?> de <?= $total ?> encerrados</p>
            </article>
            <article class="rpt-kpi <?= $active > 0 ? 'is-info' : '' ?>">
              <span>Em aberto</span>
              <strong><?= $active ?></strong>
              <p>Itens ainda em atendimento</p>
            </article>
            <?php if ($slaRate !== null): ?>
            <article class="rpt-kpi <?= $slaRate >= 90 ? 'is-ok' : ($slaRate >= 70 ? 'is-warn' : 'is-danger') ?>">
              <span>SLA cumprido</span>
              <strong><?= $slaRate ?>%</strong>
              <p><?= $slaOk ?> em dia · <?= $slaBreach ?> em atraso</p>
            </article>
            <?php endif; ?>
            <article class="rpt-kpi">
              <span>Tempo médio</span>
              <strong><?= portal_e(fmt_hours($avgHours)) ?></strong>
              <p>Do registro ao encerramento</p>
            </article>
            <article class="rpt-kpi">
              <span>Mais rápido</span>
              <strong><?= portal_e(fmt_hours($minHours)) ?></strong>
              <p>Menor tempo de resolução</p>
            </article>
          </div>

          <div class="rpt-grid">

            <!-- Evolução mensal -->
            <section class="portal-section-card rpt-wide">
              <div class="portal-section-head">
                <div>
                  <h2>Evolução de chamados</h2>
                  <p>Abertura vs. encerramento mês a mês.</p>
                </div>
              </div>
              <?php if ($byMonth !== []): ?>
              <canvas id="chart-monthly" height="200"></canvas>
              <?php else: ?>
              <p class="portal-muted" style="padding:20px 0">Sem dados no período selecionado.</p>
              <?php endif; ?>
            </section>

            <!-- Prioridade (pizza) -->
            <section class="portal-section-card rpt-half">
              <div class="portal-section-head">
                <div>
                  <h2>Por prioridade</h2>
                  <p>Criticidade dos chamados no período.</p>
                </div>
              </div>
              <?php if ($byPriority !== []): ?>
              <div style="max-width:220px;margin:0 auto">
                <canvas id="chart-priority" height="220"></canvas>
              </div>
              <ul class="rpt-legend">
                <?php foreach ($byPriority as $r): ?>
                  <li><span class="portal-badge priority-<?= portal_e($r['priority']) ?>"><?= portal_e($priorities[$r['priority']] ?? $r['priority']) ?></span> <strong><?= (int)$r['qty'] ?></strong></li>
                <?php endforeach; ?>
              </ul>
              <?php endif; ?>
            </section>

            <!-- Tabela por categoria -->
            <section class="portal-section-card rpt-wide">
              <div class="portal-section-head">
                <div>
                  <h2>Desempenho por categoria</h2>
                  <p>Total, resolvidos e tempo médio por área técnica.</p>
                </div>
              </div>
              <?php if ($byCat !== []): ?>
              <div class="portal-table-wrap">
                <table class="portal-table portal-table-ops">
                  <thead>
                    <tr>
                      <th>Categoria</th>
                      <th style="text-align:center">Total</th>
                      <th style="text-align:center">Resolvidos</th>
                      <th style="text-align:center">Taxa</th>
                      <th style="text-align:center">Tempo médio</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($byCat as $r): ?>
                      <?php
                        $rTotal    = (int) $r['total'];
                        $rResolved = (int) $r['resolved'];
                        $rRate     = $rTotal > 0 ? round($rResolved / $rTotal * 100) : 0;
                        $rAvgH     = $r['avg_h'] !== null ? (float) $r['avg_h'] : null;
                      ?>
                      <tr>
                        <td><strong><?= portal_e($categories[$r['category']] ?? $r['category']) ?></strong></td>
                        <td style="text-align:center"><?= $rTotal ?></td>
                        <td style="text-align:center"><?= $rResolved ?></td>
                        <td style="text-align:center">
                          <span class="rpt-rate <?= $rRate >= 80 ? 'is-ok' : ($rRate >= 50 ? 'is-warn' : 'is-danger') ?>"><?= $rRate ?>%</span>
                        </td>
                        <td style="text-align:center;color:#48658d"><?= portal_e(fmt_hours($rAvgH)) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <?php else: ?>
              <p class="portal-muted" style="padding:20px 0">Sem chamados no período.</p>
              <?php endif; ?>
            </section>

            <!-- SLA detalhe -->
            <?php if ($slaTotal > 0): ?>
            <section class="portal-section-card rpt-half">
              <div class="portal-section-head">
                <div>
                  <h2>Conformidade SLA</h2>
                  <p>Compromissos cumpridos e violações no período.</p>
                </div>
              </div>
              <div style="max-width:220px;margin:0 auto">
                <canvas id="chart-sla" height="220"></canvas>
              </div>
              <ul class="rpt-legend" style="justify-content:center;margin-top:14px">
                <li><span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:#11b89a;margin-right:4px"></span> No prazo <strong><?= $slaOk ?></strong></li>
                <li><span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:#ef4444;margin-right:4px"></span> Em atraso <strong><?= $slaBreach ?></strong></li>
              </ul>
            </section>
            <?php endif; ?>

          </div>

<style>
.rpt-print-button {
  white-space: nowrap;
}

.rpt-period-select {
  height: 36px;
  padding: 0 10px;
  border: 1px solid rgba(203,213,225,.9);
  border-radius: 8px;
  font-size: .82rem;
  color: #173159;
  background: #fafcff;
  cursor: pointer;
}

/* ── KPI grid ─────────────────────────────────────────────────────────────── */
.rpt-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
  gap: 12px;
}
.rpt-kpi {
  background: #fff;
  border: 1px solid rgba(215,226,239,.85);
  border-radius: 12px;
  padding: 16px 18px;
  border-top: 3px solid rgba(215,226,239,.8);
}
.rpt-kpi.is-ok     { border-top-color: #11b89a; }
.rpt-kpi.is-warn   { border-top-color: #f59e0b; }
.rpt-kpi.is-danger { border-top-color: #ef4444; }
.rpt-kpi.is-info   { border-top-color: #1f79ff; }
.rpt-kpi span {
  display: block;
  font-size: .68rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .07em;
  color: #9bb1c7;
  margin-bottom: 4px;
}
.rpt-kpi strong {
  display: block;
  font-size: 1.8rem;
  font-weight: 800;
  color: #173159;
  line-height: 1;
  margin-bottom: 4px;
}
.rpt-kpi p { font-size: .76rem; color: #9bb1c7; margin: 0; }

/* ── Report grid ─────────────────────────────────────────────────────────── */
.rpt-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
}
.rpt-wide { grid-column: 1 / -1; }
.rpt-half { grid-column: span 1; }
@media (max-width: 860px) {
  .rpt-grid { grid-template-columns: 1fr; }
  .rpt-half { grid-column: 1; }
}

/* ── Legend ──────────────────────────────────────────────────────────────── */
.rpt-legend {
  list-style: none;
  margin: 12px 0 0;
  padding: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 8px 14px;
}
.rpt-legend li {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: .8rem;
  color: #48658d;
}

/* ── Rate badge ──────────────────────────────────────────────────────────── */
.rpt-rate {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: .76rem;
  font-weight: 800;
  background: rgba(203,213,225,.2);
  color: #64748b;
}
.rpt-rate.is-ok     { background: rgba(17,184,154,.12);  color: #0a7c69; }
.rpt-rate.is-warn   { background: rgba(245,158,11,.12);  color: #b66b00; }
.rpt-rate.is-danger { background: rgba(239,68,68,.1);    color: #b91c1c; }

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
  .portal-client-shell,
  .portal-client-rail-footer,
  .portal-page-actions form,
  .portal-page-actions .button:not(.rpt-print-button),
  .rpt-print-button,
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

  .portal-page-head .portal-muted,
  .portal-section-head p,
  .rpt-kpi p,
  .rpt-legend li,
  .portal-table td,
  .portal-table th {
    color: #334155 !important;
  }

  .rpt-kpi-grid,
  .rpt-grid {
    gap: 10px !important;
  }

  .rpt-kpi,
  .portal-section-card {
    break-inside: avoid;
    page-break-inside: avoid;
    box-shadow: none !important;
    border: 1px solid #dbe4f0 !important;
  }

  canvas {
    max-width: 100% !important;
  }
}
</style>

<?php
$monthLabels   = json_encode(array_column($byMonth, 'ml'));
$monthTotal    = json_encode(array_map('intval', array_column($byMonth, 'total')));
$monthClosed   = json_encode(array_map('intval', array_column($byMonth, 'closed_m')));

$priColors = ['critical' => '#ef4444','high' => '#f59e0b','normal' => '#1f79ff','low' => '#11b89a'];
$priLabels = json_encode(array_map(fn($r) => $priorities[$r['priority']] ?? $r['priority'], $byPriority));
$priValues = json_encode(array_map(fn($r) => (int)$r['qty'], $byPriority));
$priCols   = json_encode(array_map(fn($r) => $priColors[$r['priority']] ?? '#cbd5e1', $byPriority));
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
      datasets: [
        {
          label: 'Abertos',
          data: <?= $monthTotal ?>,
          backgroundColor: 'rgba(31,121,255,0.18)',
          borderColor: '#1f79ff',
          borderWidth: 2,
          borderRadius: 5,
        },
        {
          label: 'Encerrados',
          data: <?= $monthClosed ?>,
          backgroundColor: 'rgba(17,184,154,0.18)',
          borderColor: '#11b89a',
          borderWidth: 2,
          borderRadius: 5,
        }
      ]
    },
    options: {
      responsive: true,
      plugins: { legend: { position: 'top' } },
      scales: {
        y: { beginAtZero: true, grid: { color: 'rgba(215,226,239,0.5)' }, ticks: { precision: 0 } },
        x: { grid: { display: false } }
      }
    }
  });
  <?php endif; ?>

  <?php if ($byPriority !== []): ?>
  new Chart(document.getElementById('chart-priority'), {
    type: 'doughnut',
    data: {
      labels: <?= $priLabels ?>,
      datasets: [{ data: <?= $priValues ?>, backgroundColor: <?= $priCols ?>, borderWidth: 2, borderColor: '#fff' }]
    },
    options: {
      responsive: true,
      cutout: '62%',
      plugins: { legend: { display: false } }
    }
  });
  <?php endif; ?>

  <?php if ($slaTotal > 0): ?>
  new Chart(document.getElementById('chart-sla'), {
    type: 'doughnut',
    data: {
      labels: ['No prazo', 'Em atraso'],
      datasets: [{ data: [<?= $slaOk ?>, <?= $slaBreach ?>], backgroundColor: ['#11b89a','#ef4444'], borderWidth: 2, borderColor: '#fff' }]
    },
    options: {
      responsive: true,
      cutout: '62%',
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
