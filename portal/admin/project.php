<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
$code = trim((string) ($_GET['code'] ?? ''));
$findProject = static function (string $projectCode): ?array {
    if (function_exists('portal_find_mock_project')) {
        return portal_find_mock_project($projectCode);
    }

    foreach (portal_mock_projects() as $projectItem) {
        if (($projectItem['code'] ?? '') === $projectCode) {
            return $projectItem;
        }
    }

    return null;
};

$project = $code !== '' ? $findProject($code) : null;

if ($project === null) {
    http_response_code(404);
    exit('Projeto não encontrado.');
}

$frameworkLabels = portal_project_frameworks();
$statusLabels = portal_project_statuses();
$healthLabels = portal_project_health_labels();
$relatedTickets = [];
$relatedTicketError = null;

try {
    $relatedTickets = portal_project_related_tickets($pdo, $project);
} catch (Throwable $exception) {
    $relatedTicketError = $exception->getMessage();
}

portal_render_start('Projeto ' . $project['code'], [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/projects.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Projeto · <?= portal_e($project['code']) ?></p>
              <h1><?= portal_e($project['name']) ?></h1>
              <p class="portal-muted"><?= portal_e($project['category']) ?> · <?= portal_e($project['client']) ?> · <?= portal_e($frameworkLabels[$project['framework']] ?? $project['framework']) ?></p>
            </div>
            <div class="portal-page-actions">
              <a class="button secondary" href="./agenda.php">Ver agenda</a>
              <a class="button secondary" href="./projects.php">← Voltar aos projetos</a>
            </div>
          </div>

          <div class="portal-stats-grid portal-stats-grid--projects">
            <div class="portal-stat-card">
              <span>Progresso</span>
              <strong><?= (int) $project['progress'] ?>%</strong>
              <p><?= (int) $project['tasks_done'] ?>/<?= (int) $project['tasks_total'] ?> entregas concluídas.</p>
            </div>
            <div class="portal-stat-card">
              <span>Status</span>
              <strong><?= portal_e($statusLabels[$project['status']] ?? $project['status']) ?></strong>
              <p>Etapa operacional do projeto no momento.</p>
            </div>
            <div class="portal-stat-card">
              <span>Saúde</span>
              <strong><?= portal_e($healthLabels[$project['health']] ?? $project['health']) ?></strong>
              <p>Sinal consolidado para risco, atenção ou estabilidade.</p>
            </div>
            <div class="portal-stat-card">
              <span>Próximo marco</span>
              <strong><?= portal_e(portal_format_datetime($project['next_milestone_date'])) ?></strong>
              <p><?= portal_e($project['next_milestone']) ?></p>
            </div>
          </div>

          <div class="portal-project-detail-grid">
            <section class="portal-section-card portal-project-detail-main">
              <div class="portal-section-head">
                <div>
                  <h2>Plano do projeto</h2>
                  <p>Visão consolidada de execução, método, marcos e governança.</p>
                </div>
                <span class="portal-project-method"><?= portal_e($frameworkLabels[$project['framework']] ?? $project['framework']) ?></span>
              </div>

              <div class="portal-project-stagebar">
                <?php foreach ($project['stages'] as $index => $stage): ?>
                  <span class="<?= $index < (int) $project['current_stage'] ? 'is-done' : ($index === (int) $project['current_stage'] ? 'is-current' : '') ?>">
                    <?= portal_e($stage) ?>
                  </span>
                <?php endforeach; ?>
              </div>

              <div class="portal-project-card-grid" style="margin-top:18px">
                <div class="portal-project-summary">
                  <div class="portal-project-progress">
                    <div class="portal-project-progress-top">
                      <strong><?= portal_e($project['sprint_label']) ?></strong>
                      <span><?= (int) $project['progress'] ?>%</span>
                    </div>
                    <div class="portal-project-progress-bar">
                      <span style="width: <?= (int) $project['progress'] ?>%"></span>
                    </div>
                    <small><?= (int) $project['tasks_done'] ?>/<?= (int) $project['tasks_total'] ?> entregas concluídas</small>
                  </div>

                  <div class="portal-project-meta">
                    <div><span>Cliente</span><strong><?= portal_e($project['client']) ?></strong></div>
                    <div><span>Owner</span><strong><?= portal_e($project['owner']) ?></strong></div>
                    <div><span>Delivery lead</span><strong><?= portal_e($project['delivery_lead']) ?></strong></div>
                    <div><span>Método</span><strong><?= portal_e($project['method_summary']) ?></strong></div>
                  </div>
                </div>

                <div class="portal-project-governance">
                  <div class="portal-project-governance-card">
                    <span>Início</span>
                    <strong><?= portal_e(portal_format_datetime($project['start_date'] . ' 09:00:00')) ?></strong>
                  </div>
                  <div class="portal-project-governance-card">
                    <span>Término previsto</span>
                    <strong><?= portal_e(portal_format_datetime($project['end_date'] . ' 18:00:00')) ?></strong>
                  </div>
                  <div class="portal-project-governance-card">
                    <span>Próximo marco</span>
                    <strong><?= portal_e($project['next_milestone']) ?></strong>
                    <small><?= portal_e(portal_format_datetime($project['next_milestone_date'])) ?></small>
                  </div>
                  <div class="portal-project-governance-card">
                    <span>Aplicação do método</span>
                    <strong><?= portal_e($frameworkLabels[$project['framework']] ?? $project['framework']) ?></strong>
                    <small><?= portal_e($project['method_summary']) ?></small>
                  </div>
                </div>
              </div>

              <div class="portal-project-risks" style="margin-top:18px">
                <strong>Riscos / atenção</strong>
                <ul>
                  <?php foreach ($project['risks'] as $risk): ?>
                    <li><?= portal_e($risk) ?></li>
                  <?php endforeach; ?>
                </ul>
              </div>
            </section>

            <aside class="portal-section-card portal-project-detail-side">
              <div class="portal-section-head">
                <div>
                  <h2>Chamados relacionados</h2>
                  <p>Operação vinculada ao cliente e ao contexto do projeto.</p>
                </div>
              </div>

              <?php if ($relatedTickets === []): ?>
                <p class="portal-muted">Nenhum chamado relacionado encontrado ainda para este contexto.</p>
              <?php else: ?>
                <div class="portal-project-related-list">
                  <?php foreach ($relatedTickets as $ticket): ?>
                    <a class="portal-project-related-item" href="./ticket.php?id=<?= portal_e($ticket['public_id']) ?>">
                      <div>
                        <strong><?= portal_e($ticket['public_id']) ?></strong>
                        <span><?= portal_e(portal_excerpt($ticket['subject'], 74)) ?></span>
                      </div>
                      <small><?= portal_e($ticket['company_name']) ?> · <?= portal_e(portal_format_datetime($ticket['updated_at'])) ?></small>
                    </a>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>

              <?php if ($relatedTicketError !== null): ?>
                <div class="portal-alert portal-alert-error" style="margin-top:16px">
                  A lista de chamados relacionados não pôde ser carregada agora. Detalhe técnico: <?= portal_e($relatedTicketError) ?>
                </div>
              <?php endif; ?>
            </aside>
          </div>
<?php portal_render_end(true); ?>
