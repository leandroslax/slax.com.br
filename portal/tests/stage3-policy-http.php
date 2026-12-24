<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !isset($ceo,$pdo)) exit(1);
$policy=null;
try {
    $form=request('admin/slas.php',$ceo)[1];
    $payload=['_csrf'=>csrf($form),'name'=>$tag.'-policy','priority'=>'high','response_hours'=>1,'resolution_hours'=>3,
        'client_id'=>(string)$users['clientA'],'calendar'=>json_encode(['zone'=>'America/Sao_Paulo','days'=>[1,2,3,4,5],'start'=>'09:00','end'=>'18:00','holidays'=>['2026-12-25']])];
    verify(request('admin/slas.php',$ceo,$payload)[0]===302,'policy create');
    $policy=(int)$pdo->query("SELECT id FROM sla_policies WHERE name=".$pdo->quote($payload['name']))->fetchColumn();
    verify($policy>0,'policy persisted');
    verify((int)$pdo->query('SELECT COUNT(*) FROM service_policy_audit WHERE policy_id='.$policy)->fetchColumn()===1,'policy audit create');
    verify(request('admin/slas.php',$ceo,['sla_id'=>$policy,'resolution_hours'=>5]+$payload)[0]===302,'policy edit');
    $entries=$pdo->query('SELECT * FROM service_policy_audit WHERE policy_id='.$policy.' ORDER BY id')->fetchAll();
    verify(count($entries)===2 && json_decode($entries[1]['before_json'],true)['resolution_hours']==3 && json_decode($entries[1]['after_json'],true)['resolution_hours']==5,'policy audit before after');
    verify(request('admin/slas.php',$ceo,['sla_id'=>$policy,'_csrf'=>'invalid']+$payload)[0]===403,'policy CSRF');
} finally {
    if ($policy) { $pdo->exec('DELETE FROM service_policy_audit WHERE policy_id='.$policy);$pdo->exec('DELETE FROM sla_policies WHERE id='.$policy); }
}
