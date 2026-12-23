<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
[$scopeSql, $scopeParams] = portal_ticket_scope_sql();

$monthParam = trim((string) ($_GET['month'] ?? date('Y-m')));
try {
    $monthStart = new DateTimeImmutable($monthParam . '-01 00:00:00');
} catch (Throwable) {
    $monthStart = new DateTimeImmutable(date('Y-m-01 00:00:00'));
}

$projects = portal_mock_projects();
$events = portal_build_agenda_events($pdo, $projects, $monthStart);
$eventsByDay = portal_group_agenda_events_by_day($events);
$calendar = portal_calendar_matrix($monthStart);
$metrics = portal_project_metrics($projects);

$todayOpen = portal_fetch_one(
    $pdo,
    "SELECT
        SUM(DATE(created_at) = CURDATE()) AS opened_today,
        SUM(status IN ('open', 'in_progress', 'waiting_client', 'waiting_vendor', 'resolved')) AS active_now,
        SUM(sla_due_at IS NOT NULL AND DATE(sla_due_at) = CURDATE()) AS due_today
     FROM tickets t WHERE 1 = 1{$scopeSql}", $scopeParams
) ?? [];

$upcoming = array_slice(
    array_values(
        array_filter(
            $events,
            static function (array $event) use ($monthStart): bool {
                try {
                    return (new DateTimeImmutable((string) $event['date'])) >= new DateTimeImmutable('today');
                } catch (Throwable) {
                    return false;
                }
            }
        )
    ),
    0,
    8
);

$monthsPt = [
    'January' => 'Janeiro', 'February' => 'Fevereiro', 'March' => 'Março',
    'April' => 'Abril', 'May' => 'Maio', 'June' => 'Junho',
    'July' => 'Julho', 'August' => 'Agosto', 'September' => 'Setembro',
    'October' => 'Outubro', 'November' => 'Novembro', 'December' => 'Dezembro',
];
$monthLabel = ($monthsPt[$monthStart->format('F')] ?? $monthStart->format('F')) . ' de ' . $monthStart->format('Y');

portal_render_start('Agenda operacional', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/agenda.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Agenda operacional</p>
              <h1>Ritmo de operação, marcos de projeto e compromissos do time.</h1>
              <p class="portal-muted">Uma visão única para chamados críticos, rituais de delivery, milestones de dados e janelas operacionais.</p>
            </div>
            <div class="portal-page-actions">
              <a class="button secondary" href="./agenda.php?month=<?= portal_e($monthStart->modify('-1 month')->format('Y-m')) ?>">Mês anterior</a>
              <a class="button secondary" href="./agenda.php?month=<?= portal_e($monthStart->modify('+1 month')->format('Y-m')) ?>">Próximo mês</a>
            </div>
          </div>

          <div class="portal-stats-grid portal-stats-grid--agenda">
            <div class="portal-stat-card">
              <span>Chamados abertos hoje</span>
              <strong><?= (int) ($todayOpen['opened_today'] ?? 0) ?></strong>
              <p>Entrada diária da fila operacional.</p>
            </div>
            <div class="portal-stat-card">
              <span>Itens ativos agora</span>
              <strong><?= (int) ($todayOpen['active_now'] ?? 0) ?></strong>
              <p>Fila técnica ainda em atendimento ou validação.</p>
            </div>
            <div class="portal-stat-card">
              <span>SLA vence hoje</span>
              <strong><?= (int) ($todayOpen['due_today'] ?? 0) ?></strong>
              <p>Chamados que pedem atenção direta da operação.</p>
            </div>
            <div class="portal-stat-card">
              <span>Marcos próximos</span>
              <strong><?= (int) ($metrics['tasks_due_soon'] ?? 0) ?></strong>
              <p>Projetos com entregas ou validações em até 7 dias.</p>
            </div>
          </div>

          <div class="portal-agenda-grid">
            <section class="portal-section-card portal-agenda-calendar-card">
              <div class="portal-section-head">
                <div>
                  <h2><?= portal_e($monthLabel) ?></h2>
                  <p>Calendário consolidado de operação, cerimônias e marcos de projeto.</p>
                </div>
              </div>

              <div class="portal-agenda-calendar">
                <div class="portal-agenda-weekday">Dom</div>
                <div class="portal-agenda-weekday">Seg</div>
                <div class="portal-agenda-weekday">Ter</div>
                <div class="portal-agenda-weekday">Qua</div>
                <div class="portal-agenda-weekday">Qui</div>
                <div class="portal-agenda-weekday">Sex</div>
                <div class="portal-agenda-weekday">Sáb</div>

                <?php foreach ($calendar as $week): ?>
                  <?php foreach ($week as $day): ?>
                    <?php $dayEvents = $eventsByDay[$day['iso']] ?? []; ?>
                    <article class="portal-agenda-day <?= !$day['is_current_month'] ? 'is-outside' : '' ?> <?= $day['is_today'] ? 'is-today' : '' ?>">
                      <header>
                        <strong><?= $day['day'] ?></strong>
                        <?php if (count($dayEvents) > 0): ?>
                          <span><?= count($dayEvents) ?></span>
                        <?php endif; ?>
                      </header>
                      <div class="portal-agenda-day-events">
                        <?php foreach (array_slice($dayEvents, 0, 3) as $event): ?>
                          <?php $palette = portal_agenda_event_palette((string) $event['type']); ?>
                          <div class="portal-agenda-event <?= portal_e($palette['class']) ?>"
                               role="button" tabindex="0"
                               data-agenda-event
                               data-event-type="<?= portal_e($palette['label']) ?>"
                               data-event-class="<?= portal_e($palette['class']) ?>"
                               data-event-date="<?= portal_e($event['time_label']) ?>"
                               data-event-title="<?= portal_e($event['title']) ?>"
                               data-event-subtitle="<?= portal_e($event['subtitle']) ?>"
                               data-event-detail="<?= portal_e($event['detail']) ?>">
                            <small><?= portal_e($event['time_label']) ?> · <?= portal_e($palette['label']) ?></small>
                            <strong><?= portal_e($event['title']) ?></strong>
                            <span><?= portal_e($event['subtitle']) ?></span>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    </article>
                  <?php endforeach; ?>
                <?php endforeach; ?>
              </div>
            </section>

            <aside class="portal-aside-stack">

              <!-- Painel de detalhe do evento (aparece ao clicar) -->
              <section class="portal-section-card portal-agenda-detail-card" id="agenda-event-detail" hidden>
                <div class="portal-agenda-detail-head">
                  <div>
                    <span class="portal-badge portal-badge-event-type" id="agenda-detail-type"></span>
                    <p class="portal-agenda-detail-date" id="agenda-detail-date"></p>
                  </div>
                  <button type="button" class="portal-agenda-detail-close" id="agenda-detail-close" aria-label="Fechar">
                    <svg viewBox="0 0 24 24" aria-hidden="true" width="18" height="18"><path d="M18 6 6 18M6 6l12 12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                  </button>
                </div>
                <strong class="portal-agenda-detail-title" id="agenda-detail-title"></strong>
                <p class="portal-agenda-detail-subtitle" id="agenda-detail-subtitle"></p>
                <p class="portal-agenda-detail-info" id="agenda-detail-info"></p>
              </section>

              <section class="portal-section-card">
                <div class="portal-section-head">
                  <div>
                    <h2>Próximos compromissos</h2>
                    <p>Eventos priorizados para o time de DBA e engenharia de dados.</p>
                  </div>
                </div>
                <div class="portal-agenda-list">
                  <?php foreach ($upcoming as $event): ?>
                    <?php $palette = portal_agenda_event_palette((string) $event['type']); ?>
                    <article class="portal-agenda-list-item">
                      <span class="portal-agenda-dot <?= portal_e($palette['class']) ?>"></span>
                      <div>
                        <strong><?= portal_e($event['title']) ?></strong>
                        <small><?= portal_e(portal_format_datetime((string) $event['date'])) ?> · <?= portal_e($event['detail']) ?></small>
                        <p><?= portal_e($event['subtitle']) ?></p>
                      </div>
                    </article>
                  <?php endforeach; ?>
                </div>
              </section>

              <section class="portal-section-card">
                <div class="portal-section-head">
                  <div>
                    <h2>Cadência recomendada</h2>
                    <p>Boas práticas para operação contínua e delivery técnico.</p>
                  </div>
                </div>
                <div class="portal-delivery-patterns">
                  <article class="portal-pattern-card">
                    <strong>Scrum para evolução contínua</strong>
                    <p>Use para backlog de observabilidade, automação, IA aplicada, melhoria de pipelines e plataformas analíticas.</p>
                  </article>
                  <article class="portal-pattern-card">
                    <strong>PMBOK para marcos críticos</strong>
                    <p>Use para migração de banco, mudança de arquitetura, DR, cutover, governança e handoff executivo.</p>
                  </article>
                  <article class="portal-pattern-card">
                    <strong>Modelo híbrido para programas de dados</strong>
                    <p>Discovery e risco sob controle; execução incremental em sprints com checkpoints formais.</p>
                  </article>
                </div>
              </section>
            </aside>
          </div>
<?php portal_render_end(true); ?>
