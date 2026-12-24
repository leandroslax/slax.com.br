<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

$user = portal_require_admin();
portal_authorize(portal_admin_route_allowed(basename(__FILE__), $_SERVER['REQUEST_METHOD'] ?? 'GET'));
require_once __DIR__.'/../inc/report.php';
$report = report_request($pdo);
portal_render_start('Relatórios', [
    'app_shell' => true,
    'site_root' => '../..',
    'portal_root' => '..',
    'active' => '../admin/reports.php',
    'user' => $user,
]);
report_view($report,'full');
portal_render_end(true);
