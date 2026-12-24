<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('SLAX_HML')!=='synthetic-only') exit(1);
require_once __DIR__.'/../inc/helpers.php';
require_once __DIR__.'/../inc/db.php';
require_once __DIR__.'/../inc/demo.php';
require_once __DIR__.'/../inc/monthly.php';
$config=require __DIR__.'/../inc/config.php';
if ($config['db']['name']!=='slax_stage1') exit(1);
$db=portal_db($config['db']);
synthetic_guard($db);
$action=$argv[1]??'';
$id=(int)($argv[2]??0);
$db->beginTransaction();
try {
    $result=match ($action) {
        'seed'=>demo_seed($db,$id,(int)($argv[3]??0),(int)($argv[4]??0)),
        'plan'=>report_load($db,['reference'=>'1'],time(),$id,true),
        'dry-run','preview','activate','queue'=>monthly_run($db,$id,$action,time(),$argv[3]??''),
        default=>throw new InvalidArgumentException('Comando inválido')
    };
    $db->commit();
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}
