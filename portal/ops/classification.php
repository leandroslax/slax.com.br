<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('SLAX_HML')!=='synthetic-only') exit(1);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
try {
    require_once __DIR__.'/../inc/db.php';
    require_once __DIR__.'/../inc/closure.php';
    if (!classification_enabled()) exit(0);
    $config=require __DIR__.'/../inc/config.php';
    if ($config['db']['name']!=='slax_stage1') exit(1);
    $db=portal_db($config['db']);
    $db->exec('SET SESSION innodb_lock_wait_timeout=3');
    $claim=classification_claim($db);
    if ($claim) classification_finish($db,$claim,new MockClassification());
} catch (Throwable) {
    exit(1);
}
