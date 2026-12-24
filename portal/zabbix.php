<?php
declare(strict_types=1);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
header('Content-Type: application/json');
header('Cache-Control: no-store');

function zbx_reply(int $status,string $result): never
{
    http_response_code($status);
    if ($status===429) header('Retry-After: 60');
    echo json_encode(['result'=>$result]);
    exit;
}

try {
    require_once __DIR__.'/inc/zabbix.php';
    $config=require __DIR__.'/inc/config.php';
    if (($config['zabbix']['mode']??'')!=='synthetic-only' || $config['db']['name']!=='slax_stage1') {
        zbx_reply(404,'disabled');
    }
    if (!zbx_https($_SERVER,$config['zabbix']['proxy']??'')) zbx_reply(403,'https_required');
    if ($_SERVER['REQUEST_METHOD']!=='POST') {
        header('Allow: POST');
        zbx_reply(405,'method');
    }
    if (($_SERVER['QUERY_STRING']??'')!=='') zbx_reply(400,'query');
    if (isset($_SERVER['HTTP_CONTENT_ENCODING']) ||
        !preg_match('~^application/json(?: *; *charset=utf-8)?$~iD',$_SERVER['CONTENT_TYPE']??'')) {
        zbx_reply(415,'media');
    }
    $db=portal_db($config['db']);
    $gate=$db->exec('UPDATE zbx_gate SET hits=IF(bucket=UNIX_TIMESTAMP() DIV 60,hits+1,1),
        bucket=UNIX_TIMESTAMP() DIV 60 WHERE id=1 AND (bucket<>UNIX_TIMESTAMP() DIV 60 OR hits<300)');
    if (!$gate) zbx_reply(429,'limited');
    $body=(int)($_SERVER['CONTENT_LENGTH']??0)>1024 ? str_repeat(' ',1025)
        : file_get_contents('php://input',false,null,0,1025);
    if ($body===false) zbx_reply(400,'body');
    zbx_reply(...zbx_receive($db,$_SERVER['HTTP_X_SLAX_AUTHORIZATION']??'',$body));
} catch (Throwable) {
    zbx_reply(503,'unavailable');
}
