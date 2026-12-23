<?php
declare(strict_types=1);

/**
 * Layout do Portal v2 — shell de service desk com sidebar, topbar,
 * busca global, notificações e área de autenticação dedicada.
 */

function portal_nav_items(bool $isAdmin, string $portalRoot): array
{
    $user = portal_current_user();
    $chatBadge = null;
    $ticketBadge = null;
    $overdueBadge = null;

    try {
        $pdo = portal_connection();

        if ($isAdmin) {
            [$scopeSql, $scopeParams] = portal_ticket_scope_sql('t');

            $row = portal_fetch_one(
                $pdo,
                "SELECT
                    SUM(t.status IN ('open','in_progress','waiting_client','waiting_vendor')) AS active_count,
                    SUM(t.status NOT IN ('resolved','closed') AND t.sla_due_at IS NOT NULL AND t.sla_due_at < NOW()) AS overdue_count
                 FROM tickets t
                 WHERE 1 = 1" . $scopeSql,
                $scopeParams
            ) ?? [];

            $ticketBadge = (int) ($row['active_count'] ?? 0);
            $overdueBadge = (int) ($row['overdue_count'] ?? 0);

            if (function_exists('portal_chat_unread_total_for_admin')) {
                $chatBadge = portal_chat_unread_total_for_admin($pdo);
            }
        } else {
            $uid = (int) ($user['id'] ?? 0);
            $row = portal_fetch_one(
                $pdo,
                "SELECT COUNT(*) AS active_count
                 FROM tickets
                 WHERE user_id = :uid AND status NOT IN ('resolved','closed')",
                ['uid' => $uid]
            ) ?? [];
            $ticketBadge = (int) ($row['active_count'] ?? 0);

            if (function_exists('portal_chat_unread_total_for_client')) {
                $chatBadge = portal_chat_unread_total_for_client($pdo, $uid);
            }
        }
    } catch (Throwable) {
        // Se o schema ainda não estiver pronto, a navegação continua funcionando.
    }

    if ($isAdmin) {
        return [
            ['href' => $portalRoot . '/admin/index.php',        'label' => 'Visão geral',      'icon' => 'grid',      'group' => 'Atendimento'],
            ['href' => $portalRoot . '/admin/tickets.php',      'label' => 'Chamados',         'icon' => 'inbox',     'group' => 'Atendimento', 'badge' => $ticketBadge, 'alert' => $overdueBadge],
            ['href' => $portalRoot . '/admin/chat.php',         'label' => 'Chat',             'icon' => 'message',   'group' => 'Atendimento', 'badge' => $chatBadge],
            ['href' => $portalRoot . '/admin/agenda.php',       'label' => 'Agenda',           'icon' => 'calendar',  'group' => 'Atendimento'],
            ...(portal_can_register_clients() ? [
                ['href' => $portalRoot . '/admin/clients.php',      'label' => 'Clientes',         'icon' => 'users',     'group' => 'Gestão'],
            ] : []),
            ['href' => $portalRoot . '/admin/projects.php',     'label' => 'Projetos',         'icon' => 'briefcase', 'group' => 'Gestão'],
            ['href' => $portalRoot . '/admin/slas.php',         'label' => 'SLAs',             'icon' => 'timer',     'group' => 'Gestão'],
            ['href' => $portalRoot . '/admin/reports.php',      'label' => 'Indicadores',      'icon' => 'chart',     'group' => 'Gestão'],
            ['href' => $portalRoot . '/admin/conhecimento.php', 'label' => 'Conhecimento',     'icon' => 'book',      'group' => 'Conhecimento'],
        ];
    }

    return [
        ['href' => $portalRoot . '/dashboard.php',     'label' => 'Visão geral',    'icon' => 'grid',    'group' => 'Atendimento'],
        ['href' => $portalRoot . '/tickets.php',       'label' => 'Meus chamados',  'icon' => 'inbox',   'group' => 'Atendimento', 'badge' => $ticketBadge],
        ['href' => $portalRoot . '/new-ticket.php',    'label' => 'Abrir chamado',  'icon' => 'plus',    'group' => 'Atendimento'],
        ['href' => $portalRoot . '/chat.php',          'label' => 'Chat',           'icon' => 'message', 'group' => 'Atendimento', 'badge' => $chatBadge],
        ['href' => $portalRoot . '/meu-relatorio.php', 'label' => 'Relatórios',     'icon' => 'chart',   'group' => 'Gestão'],
        ['href' => $portalRoot . '/time-report.php',   'label' => 'Horas',          'icon' => 'timer',   'group' => 'Gestão'],
    ];
}

function portal_nav_icon(string $name): string
{
    $icons = [
        'grid'      => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.8"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.8"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.8"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>',
        'inbox'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6.5h16a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="m3.5 12 4.2 1.4a2 2 0 0 0 1.3 0L13 12h8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'home'      => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 10.5 12 4l8 6.5V20a1 1 0 0 1-1 1h-4.75v-6h-4.5v6H5a1 1 0 0 1-1-1z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>',
        'ticket'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 6h14a1 1 0 0 1 1 1v3a2.5 2.5 0 0 0 0 5v3a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-3a2.5 2.5 0 0 0 0-5V7a1 1 0 0 1 1-1Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M9 8.5h6M9 12h6M9 15.5h4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'message'   => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 6.5h14a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1H9l-4.5 3v-3H5a1 1 0 0 1-1-1v-8a1 1 0 0 1 1-1Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M8 10.5h8M8 13.5h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'users'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Zm7 1.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M4 19a5 5 0 0 1 10 0M14 19a4 4 0 0 1 6 0" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'timer'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 4h6M12 8v4.5l3 2M7 3l-1.5 1.5M17 3l1.5 1.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="12" cy="14" r="7" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>',
        'chart'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19h16M7 16V9M12 16V5M17 16v-7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'calendar'  => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3v3M17 3v3M4 9h16M6 5h12a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M9 13h2M13 13h2M9 17h2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'briefcase' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2M4 9h16a1 1 0 0 1 1 1v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-8a1 1 0 0 1 1-1Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M4 12h16M10 15h4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'search'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="m16 16 4 4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'bell'      => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 16h12l-1.2-1.6A5 5 0 0 1 15.8 11V9a3.8 3.8 0 1 0-7.6 0v2a5 5 0 0 1-1 3.4Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M10 19a2 2 0 0 0 4 0" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'logout'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17 15 12 10 7M15 12H4M13 4h5a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'book'      => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h10a2 2 0 0 1 2 2v13a2 2 0 0 0-2-2H4z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M16 4h2a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M8 8h6M8 12h6M8 16h4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'plus'      => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        'collapse'  => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'menu'      => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'chevron'   => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 10 4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'sliders'   => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h2M10 17h10" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="16" cy="7" r="2" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="8" cy="17" r="2" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>',
        'lifebuoy'  => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="12" r="3.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="m6 6 3.5 3.5M18 6l-3.5 3.5M18 18l-3.5-3.5M6 18l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>',
    ];

    return $icons[$name] ?? $icons['grid'];
}

function portal_render_start(string $title, array $context = []): void
{
    $user       = $context['user'] ?? portal_current_user();
    $appShell   = $context['app_shell'] ?? false;
    $siteRoot   = $context['site_root'] ?? '..';
    $portalRoot = $context['portal_root'] ?? '.';
    $active     = $context['active'] ?? '';
    $flash      = portal_consume_flash();
    $isAdmin    = $appShell && portal_is_admin();
    $isClient   = $appShell && !portal_is_admin() && $user !== null;
    $useShell   = $isAdmin || $isClient;

    $GLOBALS['portal_layout_site_root']   = $siteRoot;
    $GLOBALS['portal_layout_portal_root'] = $portalRoot;
    $GLOBALS['portal_layout_is_admin']    = $isAdmin;
    $GLOBALS['portal_layout_use_shell']   = $useShell;

    $pageTitle   = portal_e($title . ' | SLAX AI Data Services');
    $description = portal_e($context['description'] ?? 'Portal do cliente SLAX AI Data Services.');

    $navItems = $useShell ? portal_nav_items($isAdmin, $portalRoot) : [];
    $currentNav = null;
    foreach ($navItems as $item) {
        if ($active === $item['href']) {
            $currentNav = $item;
            break;
        }
    }

    $breadcrumbGroup = $context['breadcrumb_group'] ?? ($currentNav['group'] ?? 'Portal');
    $breadcrumbLabel = $context['breadcrumb_label'] ?? ($currentNav['label'] ?? $title);
    $searchTerm = (string) ($context['search_term'] ?? '');

    $notifications = ['items' => [], 'count' => 0];
    if ($useShell) {
        try {
            $notifications = portal_notifications(portal_connection(), $isAdmin, (int) ($user['id'] ?? 0));
        } catch (Throwable) {
            $notifications = ['items' => [], 'count' => 0];
        }
    }

    $userInitials = portal_initials((string) ($user['full_name'] ?? 'Usuário'));
    $userTone = portal_avatar_tone((string) ($user['email'] ?? $user['full_name'] ?? 'slax'));
    $userRole = $isAdmin ? portal_role_label((string) ($user['role'] ?? 'analyst')) : 'Cliente';
    $newTicketUrl = $isAdmin
        ? $portalRoot . '/admin/new-ticket.php'
        : $portalRoot . '/new-ticket.php';
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
  <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?></title>
    <meta name="description" content="<?= $description ?>">
    <meta name="color-scheme" content="light">
    <meta name="theme-color" content="#071a2e">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="icon" type="image/png" href="<?= portal_e($siteRoot) ?>/favicon-slax.png?v=2">
    <link rel="shortcut icon" type="image/png" href="<?= portal_e($siteRoot) ?>/favicon-slax.png?v=2">
    <link rel="apple-touch-icon" href="<?= portal_e($siteRoot) ?>/favicon-slax.png?v=2">
    <link rel="stylesheet" href="<?= portal_e($siteRoot) ?>/styles.css?v=20261112b">
    <link rel="stylesheet" href="<?= portal_e($portalRoot) ?>/portal.css?v=20261112">
    <link rel="stylesheet" href="<?= portal_e($portalRoot) ?>/portal-v2.css?v=20261112">
    <script>
      document.documentElement.classList.add("portal-v2");
    </script>
  </head>
  <body class="portal-body <?= $useShell ? 'portal-app-body' : 'portal-auth-body' ?>">

<?php if ($useShell): ?>
    <div class="portal-shell" data-portal-shell>
      <aside class="portal-sidebar" id="portal-sidebar" aria-label="Navegação do portal">
        <div class="portal-sidebar-head">
          <a class="portal-brand" href="<?= portal_e($isAdmin ? $portalRoot . '/admin/index.php' : $portalRoot . '/dashboard.php') ?>" aria-label="SLAX Service Desk">
            <picture>
              <source srcset="<?= portal_e($siteRoot) ?>/logo-slax-wordmark-light.webp" type="image/webp">
              <img src="<?= portal_e($siteRoot) ?>/logo-slax-wordmark-light.png" alt="SLAX AI Data Services" width="520" height="166">
            </picture>
          </a>
          <button class="portal-sidebar-collapse" type="button" data-portal-sidebar-toggle aria-label="Recolher menu lateral" title="Recolher menu">
            <?= portal_nav_icon('collapse') ?>
          </button>
        </div>

        <div class="portal-workspace">
          <span class="portal-workspace-mark"><?= $isAdmin ? 'SD' : portal_e(portal_initials((string) ($user['company_name'] ?? 'Cliente'))) ?></span>
          <span class="portal-workspace-copy">
            <strong><?= $isAdmin ? 'Slax Service Desk' : portal_e($user['company_name'] ?? 'Minha empresa') ?></strong>
            <small><?= $isAdmin ? 'Operação · Suporte técnico' : portal_e($user['full_name'] ?? '') ?></small>
          </span>
          <span class="portal-workspace-status" title="Ambiente conectado" aria-hidden="true"></span>
        </div>

        <nav class="portal-sidebar-nav" aria-label="<?= $isAdmin ? 'Módulos administrativos' : 'Área do cliente' ?>">
          <?php
            $lastGroup = null;
            foreach ($navItems as $item):
                $group = (string) ($item['group'] ?? 'Portal');
                if ($group !== $lastGroup):
                    if ($lastGroup !== null): ?>
            </div>
                    <?php endif; ?>
            <div class="portal-nav-group">
              <span class="portal-nav-label"><?= portal_e($group) ?></span>
                    <?php $lastGroup = $group;
                endif;
                $isActive = $active === $item['href'];
          ?>
            <a class="portal-nav-link <?= $isActive ? 'is-active' : '' ?>"
               href="<?= portal_e($item['href']) ?>"
               <?= $isActive ? 'aria-current="page"' : '' ?>
               title="<?= portal_e($item['label']) ?>">
              <span class="portal-nav-icon" aria-hidden="true"><?= portal_nav_icon((string) ($item['icon'] ?? 'grid')) ?></span>
              <span class="portal-nav-text"><?= portal_e($item['label']) ?></span>
              <?php if (!empty($item['alert'])): ?>
                <span class="portal-nav-alert" title="SLA vencido"><?= (int) $item['alert'] ?></span>
              <?php elseif (!empty($item['badge'])): ?>
                <span class="portal-nav-badge"><?= (int) $item['badge'] ?></span>
              <?php endif; ?>
            </a>
          <?php endforeach; ?>
            </div>
        </nav>

        <div class="portal-sidebar-foot">
          <a class="portal-sidebar-user" href="<?= portal_e($portalRoot) ?>/logout.php" title="Sair do portal">
            <span class="portal-avatar <?= portal_e($userTone) ?>"><?= portal_e($userInitials) ?></span>
            <span class="portal-sidebar-user-copy">
              <strong><?= portal_e($user['full_name'] ?? 'Usuário') ?></strong>
              <small><?= portal_e($userRole) ?></small>
            </span>
            <span class="portal-sidebar-user-action" aria-hidden="true"><?= portal_nav_icon('logout') ?></span>
          </a>
        </div>
      </aside>

      <div class="portal-shell-main">
        <header class="portal-topbar">
          <button class="portal-mobile-menu" type="button" data-portal-menu-toggle aria-label="Abrir menu" aria-expanded="false" aria-controls="portal-sidebar">
            <?= portal_nav_icon('menu') ?>
          </button>

          <a class="portal-mobile-brand" href="<?= portal_e($isAdmin ? $portalRoot . '/admin/index.php' : $portalRoot . '/dashboard.php') ?>" aria-label="SLAX AI Data Services">
            <picture>
              <source srcset="<?= portal_e($siteRoot) ?>/logo-slax-wordmark.webp" type="image/webp">
              <img src="<?= portal_e($siteRoot) ?>/logo-slax-wordmark.png" alt="SLAX AI Data Services" width="520" height="166">
            </picture>
          </a>

          <div class="portal-breadcrumb" aria-label="Localização">
            <span><?= portal_e($breadcrumbGroup) ?></span>
            <i aria-hidden="true">/</i>
            <strong><?= portal_e($breadcrumbLabel) ?></strong>
          </div>

          <form class="portal-global-search" method="get" action="<?= portal_e($portalRoot) ?>/search.php" role="search">
            <?= portal_nav_icon('search') ?>
            <input type="search" name="q" value="<?= portal_e($searchTerm) ?>" placeholder="Buscar chamados, clientes, conhecimento…" aria-label="Busca global" autocomplete="off" data-portal-search>
            <kbd>⌘K</kbd>
          </form>

          <div class="portal-topbar-actions">
            <a class="portal-topbar-new" href="<?= portal_e($newTicketUrl) ?>">
              <?= portal_nav_icon('plus') ?>
              <span><?= $isAdmin ? 'Novo chamado' : 'Abrir chamado' ?></span>
            </a>

            <a class="portal-icon-button portal-mobile-search" href="<?= portal_e($portalRoot) ?>/search.php" aria-label="Buscar no portal">
              <?= portal_nav_icon('search') ?>
            </a>

            <details class="portal-popover-wrap portal-notifications" data-portal-popover>
              <summary class="portal-icon-button" aria-label="Notificações<?= (int) $notifications['count'] > 0 ? ' (' . (int) $notifications['count'] . ')' : '' ?>">
                <?= portal_nav_icon('bell') ?>
                <?php if ((int) $notifications['count'] > 0): ?>
                  <span class="portal-notify-dot"><?= (int) $notifications['count'] > 9 ? '9+' : (int) $notifications['count'] ?></span>
                <?php endif; ?>
              </summary>
              <div class="portal-popover portal-popover-notifications">
                <header class="portal-popover-head">
                  <strong>Notificações</strong>
                  <span><?= (int) $notifications['count'] ?> alerta<?= (int) $notifications['count'] === 1 ? '' : 's' ?></span>
                </header>
                <?php if ($notifications['items'] === []): ?>
                  <div class="portal-popover-empty">
                    <?= portal_nav_icon('lifebuoy') ?>
                    <p>Tudo em dia por aqui. Nenhum alerta de SLA ou fila no momento.</p>
                  </div>
                <?php else: ?>
                  <div class="portal-notification-list">
                    <?php foreach ($notifications['items'] as $item): ?>
                      <a class="portal-notification is-<?= portal_e($item['tone']) ?>" href="<?= portal_e($portalRoot . '/' . $item['path']) ?>">
                        <span class="portal-notification-dot" aria-hidden="true"></span>
                        <span>
                          <strong><?= portal_e($item['title']) ?></strong>
                          <small><?= portal_e($item['detail']) ?></small>
                        </span>
                      </a>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
                <a class="portal-popover-link" href="<?= portal_e($portalRoot . ($isAdmin ? '/admin/tickets.php' : '/tickets.php')) ?>">Ver todos os chamados</a>
              </div>
            </details>

            <details class="portal-popover-wrap portal-profile" data-portal-popover>
              <summary class="portal-profile-summary" aria-label="Menu do usuário">
                <span class="portal-avatar <?= portal_e($userTone) ?>"><?= portal_e($userInitials) ?></span>
                <span class="portal-profile-copy">
                  <strong><?= portal_e(explode(' ', (string) ($user['full_name'] ?? 'Usuário'))[0]) ?></strong>
                  <small><?= portal_e($userRole) ?></small>
                </span>
                <?= portal_nav_icon('chevron') ?>
              </summary>
              <div class="portal-popover portal-popover-profile">
                <div class="portal-profile-card">
                  <span class="portal-avatar portal-avatar-lg <?= portal_e($userTone) ?>"><?= portal_e($userInitials) ?></span>
                  <div>
                    <strong><?= portal_e($user['full_name'] ?? 'Usuário') ?></strong>
                    <small><?= portal_e($user['email'] ?? '') ?></small>
                  </div>
                </div>
                <div class="portal-profile-meta">
                  <span><i>Perfil</i><strong><?= portal_e($userRole) ?></strong></span>
                  <?php if ($isClient): ?>
                    <span><i>Empresa</i><strong><?= portal_e($user['company_name'] ?? '—') ?></strong></span>
                  <?php else: ?>
                    <span><i>Ambiente</i><strong>Produção</strong></span>
                  <?php endif; ?>
                </div>
                <div class="portal-popover-actions">
                  <a href="<?= portal_e($siteRoot) ?>/index.html" target="_blank" rel="noopener">Ir para o site</a>
                  <a class="is-danger" href="<?= portal_e($portalRoot) ?>/logout.php">Sair do portal</a>
                </div>
              </div>
            </details>
          </div>
        </header>

        <main class="portal-content" id="portal-content">
          <div class="portal-content-inner">
            <?php if ($flash !== null): ?>
              <div class="portal-alert portal-alert-<?= portal_e($flash['type']) ?>" role="status">
                <span class="portal-alert-icon" aria-hidden="true"></span>
                <span><?= portal_e($flash['message']) ?></span>
                <button type="button" class="portal-alert-close" data-portal-dismiss aria-label="Fechar aviso">×</button>
              </div>
            <?php endif; ?>
<?php else: ?>
    <!-- ── Área de autenticação ─────────────────────────────────────────── -->
    <main class="portal-auth-shell">
      <aside class="portal-auth-brand">
        <a class="portal-auth-logo" href="<?= portal_e($siteRoot) ?>/index.html" aria-label="SLAX AI Data Services">
          <picture>
            <source srcset="<?= portal_e($siteRoot) ?>/logo-slax-wordmark-light.webp" type="image/webp">
            <img src="<?= portal_e($siteRoot) ?>/logo-slax-wordmark-light.png" alt="SLAX AI Data Services" width="520" height="166">
          </picture>
        </a>
        <div class="portal-auth-brand-copy">
          <span class="portal-auth-kicker">Service Desk</span>
          <h2>Atendimento técnico com rastreabilidade de ponta a ponta.</h2>
          <p>Chamados, SLA, conversas e conhecimento operacional em um único lugar — com a profundidade técnica da SLAX.</p>
        </div>
        <ul class="portal-auth-features">
          <li><span aria-hidden="true"></span> Acompanhe o SLA em tempo real</li>
          <li><span aria-hidden="true"></span> Centralize evidências e conversas</li>
          <li><span aria-hidden="true"></span> Consulte o histórico da sua operação</li>
        </ul>
        <p class="portal-auth-brand-foot">SLAX AI Data Services · DBA · Data · IA</p>
      </aside>

      <section class="portal-auth-panel">
        <div class="portal-auth-panel-inner">
          <a class="portal-auth-mobile-logo" href="<?= portal_e($siteRoot) ?>/index.html" aria-label="SLAX AI Data Services">
            <picture>
              <source srcset="<?= portal_e($siteRoot) ?>/logo-slax-wordmark.webp" type="image/webp">
              <img src="<?= portal_e($siteRoot) ?>/logo-slax-wordmark.png" alt="SLAX AI Data Services" width="520" height="166">
            </picture>
          </a>

          <?php if ($flash !== null): ?>
            <div class="portal-alert portal-alert-<?= portal_e($flash['type']) ?>" role="status">
              <span class="portal-alert-icon" aria-hidden="true"></span>
              <span><?= portal_e($flash['message']) ?></span>
            </div>
          <?php endif; ?>
<?php endif; }
function portal_render_end(bool $appShell = false): void
{
    $siteRoot   = $GLOBALS['portal_layout_site_root']   ?? '..';
    $portalRoot = $GLOBALS['portal_layout_portal_root'] ?? '.';
    $useShell   = $GLOBALS['portal_layout_use_shell']   ?? false;

    if ($useShell): ?>
          </div>
        </main>
      </div>
    </div>
    <div class="portal-scrim" data-portal-scrim hidden></div>
<?php else: ?>
        </div>
        <p class="portal-auth-foot">© <?= date('Y') ?> SLAX AI Data Services · <a href="<?= portal_e($siteRoot) ?>/contact.php">Precisa de ajuda?</a></p>
      </section>
    </main>
<?php endif; ?>

    <script src="<?= portal_e($portalRoot) ?>/portal.js?v=20261112"></script>
    <script src="<?= portal_e($portalRoot) ?>/portal-v2.js?v=20261112"></script>
  </body>
</html>
<?php
}
