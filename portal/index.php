<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

$user = portal_current_user();

if ($user === null) {
    portal_redirect('./login.php');
}

if ($user['account_type'] === 'admin') {
    portal_redirect('./admin/index.php');
}

portal_redirect('./dashboard.php');
