<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/time-report.php');
}

// ── Horas por chamado para este cliente ───────────────────────────────────────
$rows = portal_fetch_all(
    $pdo,
    "SELECT
        t.public_id,
        t.subject,
        t.status,
        t.created_at,
        COUNT(te.id)                         AS session_count,
        COALESCE(SUM(te.duration_minutes), 0) AS total_minutes
     FROM tickets t
     LEFT JOIN ticket_time_entries te
            ON te.ticket_id = t.id
           AND te.ended_at IS NOT NULL
     WHERE t.user_id = :user_id
     GROUP BY t.id
     ORDER BY t.updated_at DESC",
    ['user_id' => $user['id']]
);

$totalMinutes   = array_sum(array_column($rows, 'total_minutes'));
$totalTickets   = count($rows);
$totalSessions  = (int) array_sum(array_column($rows, 'session_count'));
$ticketsWithTime = count(array_filter($rows, fn($r) => (int) $r['total_minutes'] > 0));

portal_render_start('Relatório de horas', [
    'app_shell'   => true,
    'site_root'   => '..',
    'portal_root' => '.',
    'active'      => './time-report.php',
    'user'        => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Relatório de horas</p>
              <h1>Tempo de atendimento utilizado.</h1>
            </div>
          </div>

          <!-- KPIs -->
          <div class="portal-stats-grid">
            <div class="portal-stat-card">
              <span>Total de horas</span>
              <strong class="portal-time-highlight"><?= portal_e(portal_format_minutes($totalMinutes)) ?></strong>
              <p>Em <?= $totalSessions ?> sessão<?= $totalSessions !== 1 ? 'ões' : '' ?> de atendimento</p>
            </div>
            <div class="portal-stat-card">
              <span>Chamados com horas</span>
              <strong><?= $ticketsWithTime ?></strong>
              <p>De <?= $totalTickets ?> chamado<?= $totalTickets !== 1 ? 's' : '' ?> no total</p>
            </div>
            <div class="portal-stat-card">
              <span>Média por chamado</span>
              <strong class="portal-time-highlight">
                <?= $ticketsWithTime > 0
                    ? portal_e(portal_format_minutes((int) round($totalMinutes / $ticketsWithTime)))
                    : '—' ?>
              </strong>
            </div>
            <div class="portal-stat-card">
              <span>Média por sessão</span>
              <strong class="portal-time-highlight">
                <?= $totalSessions > 0
                    ? portal_e(portal_format_minutes((int) round($totalMinutes / $totalSessions)))
                    : '—' ?>
              </strong>
            </div>
          </div>

          <!-- Tabela por chamado -->
          <div class="portal-section-card portal-report-card">
            <h2>Horas por chamado</h2>

            <?php if ($rows === []): ?>
              <p style="color:var(--text-soft)">Nenhum chamado encontrado na sua conta.</p>
            <?php else: ?>

            <div class="portal-table-wrap" tabindex="0" role="region" aria-label="Tabela de horas com rolagem horizontal">
              <table class="portal-table p-hours-table">
                <thead>
                  <tr>
                    <th>Chamado</th>
                    <th>Status</th>
                    <th>Sessões</th>
                    <th>Total de horas</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($rows as $row):
                    $minutes = (int) $row['total_minutes'];
                    $sessions = (int) $row['session_count'];
                  ?>
                    <tr>
                      <td>
                        <strong><?= portal_e($row['public_id']) ?></strong>
                        <small style="display:block;color:var(--text-soft);margin-top:2px">
                          <?= portal_e(portal_excerpt($row['subject'], 60)) ?>
                        </small>
                      </td>
                      <td>
                        <span class="portal-badge status-<?= portal_e($row['status']) ?>">
                          <?= portal_e(portal_badge_label(portal_statuses(), $row['status'])) ?>
                        </span>
                      </td>
                      <td>
                        <?= $sessions > 0
                            ? $sessions . ' sessão' . ($sessions !== 1 ? 'ões' : '')
                            : '<span style="color:var(--text-soft)">—</span>' ?>
                      </td>
                      <td>
                        <?php if ($minutes > 0): ?>
                          <strong class="portal-time-highlight"><?= portal_e(portal_format_minutes($minutes)) ?></strong>
                        <?php else: ?>
                          <span style="color:var(--text-soft)">—</span>
                        <?php endif; ?>
                      </td>
                      <td style="text-align:right">
                        <a class="button secondary" style="padding:6px 14px;font-size:0.85rem"
                           href="./ticket.php?id=<?= portal_e($row['public_id']) ?>">
                          Ver chamado
                        </a>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
                <tfoot>
                  <tr>
                    <td colspan="2"><strong>Total geral</strong></td>
                    <td><strong><?= $totalSessions ?> sessões</strong></td>
                    <td colspan="2">
                      <strong class="portal-time-highlight" style="font-size:1.1rem">
                        <?= portal_e(portal_format_minutes($totalMinutes)) ?>
                      </strong>
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>

            <?php endif; ?>
          </div>
<?php portal_render_end(true); ?>
