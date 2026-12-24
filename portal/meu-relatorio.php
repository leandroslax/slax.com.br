<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/index.php');
}

require_once __DIR__.'/inc/report.php';
$report = report_request($pdo);
portal_render_start('Meu relatório', [
    'app_shell'   => true,
    'site_root'   => '..',
    'portal_root' => '.',
    'active'      => './meu-relatorio.php',
    'user'        => $user,
]);
report_view($report,'full');
portal_render_end(true);
