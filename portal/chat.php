<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_require_login();

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/chat.php');
}

portal_flash('info', 'O chat do cliente fica dentro de cada chamado. Abra o ticket desejado para conversar com o analista da Slax.');
portal_redirect('./tickets.php');
