<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
$filters = [];
foreach (['code','from','to','q'] as $key) {
    $filters[$key] = is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
}
$projects = array_filter(portal_mock_projects(), static function (array $project) use ($filters): bool {
    $text = implode(' ', [$project['name'], $project['category'], $project['client'], $project['next_milestone']]);
    return ($filters['code'] === '' || stripos($project['code'], $filters['code']) !== false)
        && ($filters['q'] === '' || mb_stripos($text, $filters['q']) !== false)
        && ($filters['from'] === '' || $project['start_date'] >= $filters['from'])
        && ($filters['to'] === '' || $project['end_date'] <= $filters['to']);
});
$metrics = portal_project_metrics($projects);
$frameworkLabels = portal_project_frameworks();
$statusLabels = portal_project_statuses();
$healthLabels = portal_project_health_labels();

portal_render_start('Projetos', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/projects.php',
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Projetos</p>
              <h1>Portfólio de projetos</h1>
              <p class="portal-muted">Projetos de demonstração. Acompanhe prazos, entregas e riscos.</p>
            </div>
            <div class="portal-page-actions">
              <a class="button secondary" href="./agenda.php">Ver agenda</a>
              <a class="button primary" href="#filtros">Filtrar projetos</a>
            </div>
          </div>

          <div class="portal-stats-grid portal-stats-grid--projects">
            <div class="portal-stat-card">
              <span>Projetos ativos</span>
              <strong><?= (int) ($metrics['active'] ?? 0) ?></strong>
              <p>Iniciativas em andamento no portfólio da Slax.</p>
            </div>
            <div class="portal-stat-card">
              <span>Scrum</span>
              <strong><?= (int) ($metrics['scrum'] ?? 0) ?></strong>
              <p>Fluxos iterativos para evolução contínua e automação.</p>
            </div>
            <div class="portal-stat-card">
              <span>PMBOK</span>
              <strong><?= (int) ($metrics['pmbok'] ?? 0) ?></strong>
              <p>Projetos com marcos, risco, aceite e controle formal.</p>
            </div>
            <div class="portal-stat-card <?= (int) ($metrics['risk'] ?? 0) > 0 ? 'portal-stat-card--alert' : '' ?>">
              <span>Em risco</span>
              <strong><?= (int) ($metrics['risk'] ?? 0) ?></strong>
              <p>Itens que pedem escalonamento ou decisão imediata.</p>
            </div>
            <div class="portal-stat-card">
              <span>Marcos próximos</span>
              <strong><?= (int) ($metrics['tasks_due_soon'] ?? 0) ?></strong>
              <p>Entregas e checkpoints que vencem em até 7 dias.</p>
            </div>
          </div>

          <form id="filtros" class="portal-project-toolbar portal-section-card" method="get">
            <div class="portal-project-toolbar-grid">
              <?php foreach (['code'=>'Código','from'=>'Início a partir de','to'=>'Término até','q'=>'Projeto, cliente ou marco'] as $key=>$label): ?>
                <label class="field">
                  <span><?= portal_e($label) ?></span>
                  <input type="<?= in_array($key,['from','to'],true)?'date':'search' ?>" name="<?= $key ?>" value="<?= portal_e($filters[$key]) ?>">
                </label>
              <?php endforeach ?>
            </div>
            <div class="portal-form-actions">
              <button class="button primary">Aplicar filtros</button>
              <a class="button secondary" href="./projects.php">Limpar</a>
            </div>
          </form>
          <?php if (!$projects): ?><p role="status">Nenhum projeto encontrado para esses filtros.</p><?php endif ?>

          <div class="portal-project-list">
            <?php foreach ($projects as $project): ?>
              <article class="portal-project-card health-<?= portal_e($project['health']) ?>">
                <div class="portal-project-card-head">
                  <div class="portal-project-card-title">
                    <span class="portal-project-code"><?= portal_e($project['code']) ?></span>
                    <h2><?= portal_e($project['name']) ?></h2>
                    <p><?= portal_e($project['category']) ?></p>
                  </div>
                  <div class="portal-project-card-badges">
                    <span class="portal-badge status-<?= portal_e($project['status'] === 'delivery' ? 'in_progress' : ($project['status'] === 'completed' ? 'closed' : 'waiting_client')) ?>">
                      <?= portal_e($statusLabels[$project['status']] ?? $project['status']) ?>
                    </span>
                    <span class="portal-project-method"><?= portal_e($frameworkLabels[$project['framework']] ?? $project['framework']) ?></span>
                  </div>
                </div>

                <div class="portal-project-card-grid">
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
                      <div><span>Responsável</span><strong><?= portal_e($project['owner']) ?></strong></div>
                      <div><span>Líder de entrega</span><strong><?= portal_e($project['delivery_lead']) ?></strong></div>
                      <div><span>Saúde</span><strong><?= portal_e($healthLabels[$project['health']] ?? $project['health']) ?></strong></div>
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
                      <span>Método</span>
                      <strong><?= portal_e($project['method_summary']) ?></strong>
                    </div>
                  </div>
                </div>

                <div class="portal-project-stagebar">
                  <?php foreach ($project['stages'] as $index => $stage): ?>
                    <span class="<?= $index < (int) $project['current_stage'] ? 'is-done' : ($index === (int) $project['current_stage'] ? 'is-current' : '') ?>">
                      <?= portal_e($stage) ?>
                    </span>
                  <?php endforeach; ?>
                </div>

                <div class="portal-project-bottom">
                  <div class="portal-project-risks">
                    <strong>Riscos / atenção</strong>
                    <ul>
                      <?php foreach ($project['risks'] as $risk): ?>
                        <li><?= portal_e($risk) ?></li>
                      <?php endforeach; ?>
                    </ul>
                  </div>
                  <div class="portal-project-actions">
                    <a class="button secondary" href="./agenda.php">Ver agenda</a>
                    <a class="button secondary" href="./project.php?code=<?= portal_e(urlencode((string) $project['code'])) ?>">Ver detalhes</a>
                    <a class="button primary" href="./project.php?code=<?= portal_e(urlencode((string) $project['code'])) ?>#plano">Abrir plano</a>
                  </div>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
<?php portal_render_end(true); ?>
