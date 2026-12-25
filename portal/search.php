<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();
$isAdmin = portal_is_admin();
$term = trim((string) ($_GET['q'] ?? ''));
$results = portal_global_search($pdo, $term);

$ticketBase = $isAdmin ? './admin/ticket.php?id=' : './ticket.php?id=';

portal_render_start('Busca', [
    'app_shell' => true,
    'site_root' => '..',
    'portal_root' => '.',
    'active' => '',
    'breadcrumb_group' => 'Portal',
    'breadcrumb_label' => 'Busca',
    'search_term' => $term,
    'user' => $user,
]);
?>
          <div class="portal-page-head">
            <div>
              <p class="eyebrow">Busca</p>
              <h1>Busca global</h1>
              <p class="portal-muted">Pesquise nos módulos disponíveis para sua conta. Use <kbd style="font-family:var(--p-mono);font-size:.68rem;border:1px solid var(--p-line);border-radius:4px;padding:1px 5px;background:#fff">⌘K</kbd> em qualquer página.</p>
            </div>
          </div>

          <form class="p-search-form" method="get" action="./search.php" role="search">
            <input type="search" aria-label="Termo de busca" name="q" value="<?= portal_e($term) ?>" placeholder="Digite um número de chamado ou assunto…" autofocus>
            <button class="button primary" type="submit">Buscar</button>
          </form>

          <?php if (mb_strlen($term) < 2): ?>
            <div class="p-panel">
              <div class="p-panel-head"><div><h2>O que você procura?</h2><p>Digite ao menos 2 caracteres. Alguns atalhos úteis:</p></div></div>
              <div class="p-search-hint">
                <a class="p-chip" href="<?= portal_e($isAdmin ? './admin/tickets.php' : './tickets.php') ?>">Chamados</a>
                <?php if ($isAdmin): ?>
                  <?php if (portal_can_register_clients()): ?><a class="p-chip" href="./admin/clients.php">Clientes</a><?php endif; ?>
                  <?php if (portal_admin_route_allowed('conhecimento.php','GET')): ?><a class="p-chip" href="./admin/conhecimento.php">Base de conhecimento</a><?php endif ?>
                  <a class="p-chip" href="./admin/reports.php">Indicadores</a>
                <?php else: ?>
                  <a class="p-chip" href="./new-ticket.php">Abrir chamado</a>
                  <a class="p-chip" href="./meu-relatorio.php">Meus relatórios</a>
                <?php endif; ?>
              </div>
            </div>
          <?php elseif ($results['total'] === 0): ?>
            <div class="p-empty">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4" stroke-linecap="round"/></svg>
              <p>Nenhum resultado para <strong><?= portal_e($term) ?></strong>.</p>
              <span class="portal-muted" style="font-size:.74rem">Tente outro termo, um ID de chamado ou o nome da empresa.</span>
            </div>
          <?php else: ?>
            <p class="portal-muted" style="font-size:.74rem;margin-bottom:12px"><?= (int) $results['total'] ?> resultado<?= (int) $results['total'] === 1 ? '' : 's' ?> para <strong><?= portal_e($term) ?></strong>.</p>

            <?php foreach ($results['groups'] as $group): ?>
              <section class="p-panel p-search-results" style="margin-bottom:12px">
                <div class="p-panel-head">
                  <div><h2><?= portal_e($group['label']) ?></h2><p><?= count($group['items']) ?> resultado<?= count($group['items']) === 1 ? '' : 's' ?></p></div>
                </div>
                <div class="p-mini-list">
                  <?php if ($group['type'] === 'ticket'): ?>
                    <?php foreach ($group['items'] as $item): ?>
                      <a class="p-mini-row" href="<?= portal_e($ticketBase . urlencode((string) $item['public_id'])) ?>">
                        <span class="p-mini-row-icon"><?= portal_nav_icon('inbox') ?></span>
                        <span class="p-mini-row-copy">
                          <strong><?= portal_e($item['subject']) ?></strong>
                          <small><?= portal_e($item['public_id']) ?> · <?= portal_e($item['company_name']) ?> · <?= portal_e(portal_relative_time($item['updated_at'])) ?></small>
                        </span>
                        <span class="p-mini-row-value" style="display:flex;gap:5px;align-items:center">
                          <span class="portal-badge priority-<?= portal_e($item['priority']) ?>"><?= portal_e(portal_priorities()[$item['priority']] ?? $item['priority']) ?></span>
                          <span class="portal-badge status-<?= portal_e($item['status']) ?>"><?= portal_e(portal_status_short($item['status'])) ?></span>
                        </span>
                      </a>
                    <?php endforeach; ?>
                  <?php elseif ($group['type'] === 'client'): ?>
                    <?php foreach ($group['items'] as $item): ?>
                      <a class="p-mini-row" href="./admin/clients.php?q=<?= urlencode((string) ($item['company_name'] ?? '')) ?>">
                        <span class="portal-avatar <?= portal_e(portal_avatar_tone((string) $item['company_name'])) ?>" style="flex:0 0 30px;width:30px;height:30px;font-size:.6rem"><?= portal_e(portal_initials((string) $item['company_name'])) ?></span>
                        <span class="p-mini-row-copy">
                          <strong><?= portal_e($item['company_name']) ?> · <?= portal_e($item['full_name']) ?></strong>
                          <small><?= portal_e($item['email']) ?></small>
                        </span>
                        <span class="p-mini-row-value">Cliente</span>
                      </a>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <?php foreach ($group['items'] as $item): ?>
                      <a class="p-mini-row" href="./admin/conhecimento.php">
                        <span class="p-mini-row-icon"><?= portal_nav_icon('book') ?></span>
                        <span class="p-mini-row-copy">
                          <strong><?= portal_e($item['title']) ?></strong>
                          <small>Nota operacional · atualizada <?= portal_e(portal_relative_time($item['updated_at'])) ?></small>
                        </span>
                        <span class="p-mini-row-value">Conhecimento</span>
                      </a>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>
              </section>
            <?php endforeach; ?>
          <?php endif; ?>
<?php portal_render_end(true); ?>
