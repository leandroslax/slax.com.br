<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

portal_logout();
portal_flash('success', 'Sessão encerrada com segurança.');
portal_redirect('./login.php');
