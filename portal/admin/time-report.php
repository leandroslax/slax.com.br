<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));

$from = trim((string) ($_GET['from'] ?? ''));
$to   = trim((string) ($_GET['to'] ?? ''));

if ($from === '') $from = date('Y-m-01'); // primeiro dia do mês
if ($to   === '') $to   = date('Y-m-d');  // hoje

$entries = portal_time_report($pdo, $from, $to);
$billing = portal_billing_summary($pdo, $from, $to);
$byTicket = portal_time_summary_by_ticket($pdo, $from, $to);
$openEntries = portal_open_time_entries($pdo);

$totalMinutesAll = array_sum(array_column($entries, 'duration_minutes'));
$sessionCount = count($entries);
$ticketCount = count($byTicket);
$avgSessionMinutes = $sessionCount > 0 ? (int) round($totalMinutesAll / $sessionCount) : 0;

portal_render_start('Relatório de horas', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/time-report.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Relatório de horas</p>
              <h1>Horas de atendimento e faturamento</h1>
            </div>
            <div class="portal-page-actions">
              <button class="button secondary portal-print-button" type="button" onclick="window.print()">
                Exportar em PDF
              </button>
              <a class="button secondary" href="./reports.php">← Voltar aos relatórios</a>
            </div>
          </div>

          <!-- Filtro de período -->
          <div class="portal-section-card portal-report-card">
            <form method="get" action="./time-report.php" class="portal-form-inline portal-form-row">
              <label class="field">
                <span>De</span>
                <input type="date" name="from" value="<?= portal_e($from) ?>">
              </label>
              <label class="field">
                <span>Até</span>
                <input type="date" name="to" value="<?= portal_e($to) ?>">
              </label>
              <button class="button primary" type="submit" style="align-self:flex-end">Filtrar</button>
            </form>
          </div>

          <?php if ($entries === [] && $openEntries === []): ?>
            <div class="portal-section-card" style="padding:40px;text-align:center;color:var(--text-soft)">
              Nenhum atendimento registrado no período selecionado.
            </div>
          <?php else: ?>

          <div class="portal-stats-grid">
            <article class="portal-stat-card">
              <span>Total de horas</span>
              <strong><?= portal_e(portal_format_minutes($totalMinutesAll)) ?></strong>
              <p>Soma das sessões encerradas no período filtrado.</p>
            </article>
            <article class="portal-stat-card">
              <span>Sessões</span>
              <strong><?= $sessionCount ?></strong>
              <p>Atendimentos finalizados e prontos para apuração.</p>
            </article>
            <article class="portal-stat-card">
              <span>Chamados com apontamento</span>
              <strong><?= $ticketCount ?></strong>
              <p>Tickets que receberam esforço técnico registrado.</p>
            </article>
            <article class="portal-stat-card">
              <span>Média por sessão</span>
              <strong><?= portal_e(portal_format_minutes($avgSessionMinutes)) ?></strong>
              <p>Duração média das sessões concluídas.</p>
            </article>
          </div>

          <?php if ($openEntries !== []): ?>
          <div class="portal-section-card portal-report-card">
            <h2>Sessões abertas agora</h2>
            <div class="portal-table-wrap" tabindex="0">
            <table class="portal-table portal-table-ops">
              <thead>
                <tr>
                  <th>Início</th>
                  <th>Chamado</th>
                  <th>Empresa</th>
                  <th>Atendente</th>
                  <th>Tempo em andamento</th>
                  <th>Observação</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($openEntries as $entry): ?>
                  <tr>
                    <td><?= portal_e(portal_format_datetime($entry['started_at'])) ?></td>
                    <td>
                      <a class="portal-ticket-cell" href="./ticket.php?id=<?= portal_e($entry['public_id']) ?>">
                        <strong><?= portal_e($entry['public_id']) ?></strong>
                        <span><?= portal_e(portal_excerpt($entry['subject'], 56)) ?></span>
                      </a>
                    </td>
                    <td><?= portal_e($entry['company_name']) ?></td>
                    <td><?= portal_e($entry['admin_name']) ?></td>
                    <td><strong class="portal-time-highlight"><?= portal_e(portal_format_minutes((int) $entry['elapsed_minutes'])) ?></strong></td>
                    <td><?= portal_e((string) ($entry['note'] ?? '—')) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
            </div>
          </div>
          <?php endif; ?>

          <!-- Resumo por cliente (faturamento) -->
          <?php if ($entries !== []): ?>
          <div class="portal-section-card portal-report-card">
            <h2>Resumo por cliente — <?= portal_e($from) ?> a <?= portal_e($to) ?></h2>
            <div class="portal-table-wrap" tabindex="0">
            <table class="portal-table p-hours-table">
              <thead>
                <tr>
                  <th>Empresa</th>
                  <th>Responsável</th>
                  <th>Chamados</th>
                  <th>Sessões</th>
                  <th>Total de horas</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($billing as $row): ?>
                  <tr>
                    <td><strong><?= portal_e($row['company_name']) ?></strong></td>
                    <td><?= portal_e($row['full_name']) ?></td>
                    <td><?= (int) $row['ticket_count'] ?></td>
                    <td><?= (int) $row['session_count'] ?></td>
                    <td><strong class="portal-time-highlight"><?= portal_e(portal_format_minutes((int) $row['total_minutes'])) ?></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <td colspan="4"><strong>Total geral</strong></td>
                  <td><strong class="portal-time-highlight"><?= portal_e(portal_format_minutes($totalMinutesAll)) ?></strong></td>
                </tr>
              </tfoot>
            </table>
            </div>
          </div>

          <div class="portal-section-card portal-report-card">
            <h2>Resumo por chamado</h2>
            <div class="portal-table-wrap" tabindex="0">
            <table class="portal-table portal-table-ops">
              <thead>
                <tr>
                  <th>Chamado</th>
                  <th>Empresa</th>
                  <th>Status</th>
                  <th>Sessões</th>
                  <th>Total apontado</th>
                  <th>Última sessão</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($byTicket as $row): ?>
                  <tr>
                    <td>
                      <a class="portal-ticket-cell" href="./ticket.php?id=<?= portal_e($row['public_id']) ?>">
                        <strong><?= portal_e($row['public_id']) ?></strong>
                        <span><?= portal_e(portal_excerpt($row['subject'], 64)) ?></span>
                      </a>
                    </td>
                    <td><?= portal_e($row['company_name']) ?></td>
                    <td><span class="portal-badge status-<?= portal_e($row['status']) ?>"><?= portal_e(portal_badge_label(portal_statuses(), $row['status'])) ?></span></td>
                    <td><?= (int) $row['session_count'] ?></td>
                    <td><strong class="portal-time-highlight"><?= portal_e(portal_format_minutes((int) $row['total_minutes'])) ?></strong></td>
                    <td><?= portal_e(portal_format_datetime($row['last_ended_at'])) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
            </div>
          </div>

          <!-- Detalhamento por sessão -->
          <div class="portal-section-card portal-report-card">
            <h2>Detalhamento de sessões</h2>
            <div class="portal-table-wrap" tabindex="0">
            <table class="portal-table portal-table-ops">
              <thead>
                <tr>
                  <th>Data/hora</th>
                  <th>Fim</th>
                  <th>Chamado</th>
                  <th>Empresa</th>
                  <th>Atendente</th>
                  <th>Duração</th>
                  <th>Observação</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($entries as $entry): ?>
                  <tr>
                    <td><?= portal_e(portal_format_datetime($entry['started_at'])) ?></td>
                    <td><?= portal_e(portal_format_datetime($entry['ended_at'])) ?></td>
                    <td>
                      <a class="portal-ticket-cell" href="./ticket.php?id=<?= portal_e($entry['public_id']) ?>">
                        <strong><?= portal_e($entry['public_id']) ?></strong>
                        <span><?= portal_e(portal_excerpt($entry['subject'], 50)) ?></span>
                      </a>
                    </td>
                    <td><?= portal_e($entry['company_name']) ?></td>
                    <td><?= portal_e($entry['admin_name']) ?></td>
                    <td><strong><?= portal_e(portal_format_minutes((int) $entry['duration_minutes'])) ?></strong></td>
                    <td><?= portal_e((string) ($entry['note'] ?? '—')) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
            </div>
          </div>
          <?php else: ?>
          <div class="portal-section-card portal-report-card">
            <h2>Sessões encerradas</h2>
            <p class="portal-muted">Ainda não há sessões concluídas no período selecionado. Se houver atendimento em andamento, ele aparece no bloco de sessões abertas.</p>
          </div>
          <?php endif; ?>

          <?php endif; ?>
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
  form.portal-form-inline,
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
}
</style>
<?php portal_render_end(true); ?>
