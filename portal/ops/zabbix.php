<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('SLAX_HML')!=='synthetic-only') exit(1);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
umask(0077);
try {
    require_once __DIR__.'/../inc/zabbix.php';
    require_once __DIR__.'/../inc/demo.php';
    $config=require __DIR__.'/../inc/config.php';
    if ($config['db']['name']!=='slax_stage1') exit(1);
    $db=portal_db($config['db']);
    synthetic_guard($db);
    $action=$argv[1]??'';
    $instance=$argv[2]??'';
    if (!preg_match('/^[a-z][a-z0-9_-]{0,39}$/D',$instance)) throw new LogicException();
    $db->beginTransaction();
    $row=portal_fetch_one($db,'SELECT client_id,revoked FROM zbx_source WHERE instance=? FOR UPDATE',[$instance]);
    if ($action==='revoke' && $argc===3 && $row) {
        portal_execute($db,'UPDATE zbx_source SET digest=NULL,revoked=COALESCE(revoked,NOW()) WHERE instance=?',[$instance]);
    } elseif ($action==='issue' && $argc===4 && preg_match('/^[1-9][0-9]{0,9}$/D',$argv[3])) {
        $client=(int)$argv[3];
        if (($row && ($row['revoked']===null || (int)$row['client_id']!==$client)) ||
            !portal_fetch_one($db,"SELECT id FROM users WHERE id=? AND account_type='client'
                AND is_active=1 AND email LIKE '%@example.test' LOCK IN SHARE MODE",[$client])) throw new LogicException();

        $dir='/var/lib/slax-zabbix';
        if (realpath($dir)!==$dir || (fileperms($dir)&0777)!==0700 || fileowner($dir)!==posix_geteuid()) {
            throw new LogicException();
        }
        $file=fopen($dir.'/'.$instance.'.token','xb');
        if (!$file || (fstat($file)['mode']&0777)!==0600) throw new RuntimeException();
        $secret=bin2hex(random_bytes(32));
        $token=$instance.'.'.$secret;
        if (fwrite($file,$token)!==strlen($token) || !fflush($file) || !fsync($file) || !fclose($file)) {
            throw new RuntimeException();
        }
        $digest=hash('sha256',$secret);
        if ($row) {
            portal_execute($db,'UPDATE zbx_source SET digest=?,issued=NOW(),revoked=NULL WHERE instance=?',[$digest,$instance]);
        } else {
            portal_execute($db,'INSERT INTO zbx_source(digest,instance,client_id,issued) VALUES (?,?,?,NOW())',
                [$digest,$instance,$client]);
        }
    } else {
        throw new LogicException();
    }
    zbx_audit($db,$instance,$action);
    $db->commit();
    echo "OK\n";
} catch (Throwable) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,"Operação recusada. Confira o estado antes de repetir.\n");
    exit(1);
}
