<?php
declare(strict_types=1);
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/db.php';

const ZBX_CASES = [
    'instance_down'=>['cloud','Instância indisponível'],
    'disk_critical'=>['cloud','Disco em nível crítico'],
    'database_down'=>['dba','Banco indisponível'],
];
const ZBX_PRIORITY = ['low','low','normal','high','critical','critical'];

function zbx_audit(PDO $db, ?string $instance, string $result): void
{
    portal_execute($db,'INSERT INTO zbx_audit(instance,outcome) VALUES (?,?)',[$instance,$result]);
}

function zbx_https(array $server, string $proxy): bool
{
    return in_array($server['HTTPS']??'', ['on','1'],true)
        || (filter_var($proxy,FILTER_VALIDATE_IP) && ($server['REMOTE_ADDR']??'')===$proxy
            && ($server['HTTP_X_FORWARDED_PROTO']??'')==='https');
}

// Flat ASCII vocabulary only. Count literal keys before decoding to reject duplicate members.
function zbx_parse(string $body): ?array
{
    if (strlen($body)>1024 || str_contains($body,'\\') || substr_count($body,':')!==5) return null;
    $e=json_decode($body,true,3);
    if (!is_array($e) || count($e)!==5) return null;
    foreach (['event_id','problem_id','phase','scenario'] as $field) {
        if (!is_string($e[$field]??null)) return null;
    }
    if (!is_int($e['severity']??null) || !isset(ZBX_PRIORITY[$e['severity']],ZBX_CASES[$e['scenario']])
        || !preg_match('/^[1-9][0-9]{0,19}$/D',$e['event_id'])
        || !preg_match('/^[1-9][0-9]{0,19}$/D',$e['problem_id'])
        || !in_array($e['phase'],['PROBLEM','RECOVERY'],true)
        || (($e['phase']==='PROBLEM')!==($e['event_id']===$e['problem_id']))) return null;
    return $e;
}

function zbx_ticket(PDO $db,int $client,array $e): int
{
    [$category,$label]=ZBX_CASES[$e['scenario']];
    $priority=ZBX_PRIORITY[$e['severity']];
    $created=service_stamp(time());
    $sla=service_policy($db,$client,$priority);
    portal_execute($db,"INSERT INTO tickets
        (public_id,user_id,subject,category,priority,status,description,sla_policy_id,sla_due_at,created_at,updated_at)
        VALUES (?,?,?,?,?,'open',?,?,?,?,?)",
        [portal_public_id(),$client,'[Zabbix] '.$label,$category,$priority,
        'Alerta sintético. Verifique o incidente antes de encerrar.',$sla['id']??null,
        service_deadline($sla,$created),$created,$created]);
    $id=(int)$db->lastInsertId();
    service_snapshot($db,$id,$sla,$created,'zabbix',null);
    return $id;
}

// Caller holds the source row through commit, including during credential rotation.
function zbx_record(PDO $db,string $instance,int $client,array $e,?int &$opened=null): array
{
    $problem=$e['problem_id'];
    $event=$e['event_id'];
    $ticket=null;
    $rows=portal_fetch_all($db,'SELECT * FROM zbx_event WHERE instance=? AND
        (problem_id IN (?,?) OR event_id IN (?,?)) FOR UPDATE',[$instance,$problem,$event,$problem,$event]);
    foreach ($rows as $row) {
        if ($row['problem_id']!==$problem || $row['scenario']!==$e['scenario']) return [409,'conflict'];
        if ($row['phase']===$e['phase']) {
            return $row['event_id']===$event && (int)$row['severity']===$e['severity']
                ? [200,'duplicate'] : [409,'conflict'];
        }
        $ticket=$row['ticket_id'];
    }
    if ($e['phase']==='PROBLEM') {
        $ticket=zbx_ticket($db,$client,$e);
        $opened=$ticket;
        portal_execute($db,'UPDATE zbx_event SET ticket_id=? WHERE instance=? AND problem_id=? AND ticket_id IS NULL',
            [$ticket,$instance,$problem]);
    }
    portal_execute($db,'INSERT INTO zbx_event(instance,event_id,problem_id,phase,scenario,severity,ticket_id)
        VALUES (?,?,?,?,?,?,?)',[$instance,$event,$problem,$e['phase'],$e['scenario'],$e['severity'],$ticket]);
    return $ticket===null ? [202,'pending'] : [201,'recorded'];
}

function zbx_receive(PDO $db,string $header,string $body): array
{
    $db->beginTransaction();
    try {
        $valid=preg_match('/^Bearer ([a-z][a-z0-9_-]{0,39})\.([a-f0-9]{64})$/D',$header,$m);
        $source=portal_fetch_one($db,'SELECT * FROM zbx_source WHERE instance=? FOR UPDATE',[$m[1]??'']);
        $matches=hash_equals($source['digest']??str_repeat('0',64),hash('sha256',$m[2]??''));
        $instance=null;
        if (!$valid || !$matches || !isset($source['digest']) || $source['revoked']!==null) {
            $result=[401,'unauthorized'];
        } else {
            $instance=$source['instance'];
            $client=(int)$source['client_id'];
            $limit=$db->prepare('UPDATE zbx_source SET hits=IF(bucket=UNIX_TIMESTAMP() DIV 60,hits+1,1),
                bucket=UNIX_TIMESTAMP() DIV 60 WHERE instance=? AND (bucket<>UNIX_TIMESTAMP() DIV 60 OR hits<60)');
            $limit->execute([$instance]);
            if (!$limit->rowCount()) {
                $result=[429,'limited'];
            } elseif (!portal_fetch_one($db,"SELECT id FROM users WHERE id=? AND account_type='client'
                AND is_active=1 AND email LIKE '%@example.test' LOCK IN SHARE MODE",[$client])) {
                $result=[403,'disabled'];
            } elseif (strlen($body)>1024) {
                $result=[413,'oversize'];
            } elseif (!($e=zbx_parse($body))) {
                $result=[422,'invalid'];
            } else {
                $result=zbx_record($db,$instance,$client,$e,$opened);
            }
        }
        zbx_audit($db,$instance,$result[1]);
        $db->commit();
        if (isset($opened)) classification_opened($db,$opened,$client);
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
