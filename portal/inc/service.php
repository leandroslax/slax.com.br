<?php
declare(strict_types=1);

const SERVICE_ZONE = 'America/Sao_Paulo';
const SERVICE_DEFAULT = ['zone'=>SERVICE_ZONE,'days'=>[1,2,3,4,5],'start'=>'09:00','end'=>'18:00','holidays'=>[]];

function service_stamp(int $epoch): string
{
    return (new DateTimeImmutable("@$epoch"))->setTimezone(new DateTimeZone(SERVICE_ZONE))->format('Y-m-d H:i:s');
}

function service_time(string $stamp): int
{
    return (new DateTimeImmutable($stamp, new DateTimeZone(SERVICE_ZONE)))->getTimestamp();
}

function service_calendar(array $c): array
{
    if (!is_array($c['days']) || !in_array($c['zone'],DateTimeZone::listIdentifiers(),true)) throw new InvalidArgumentException();
    new DateTimeZone($c['zone']);
    foreach (['start','end'] as $key) {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $c[$key])) {
            throw new InvalidArgumentException('Horário inválido');
        }
    }
    if ($c['start'] >= $c['end'] || !$c['days'] || !is_array($c['holidays']) || count($c['holidays']) > 366) {
        throw new InvalidArgumentException('Calendário inválido');
    }
    foreach ($c['days'] as $d) {
        if (!is_int($d) || $d<1 || $d>7) throw new InvalidArgumentException('Dia inválido');
    }
    foreach ($c['holidays'] as $day) {
        if (!is_string($day) || !preg_match('/^\d{4}-\d\d-\d\d$/D',$day) || substr(service_stamp(service_time($day)),0,10)!==$day) {
            throw new InvalidArgumentException('Feriado inválido');
        }
    }
    return $c;
}

// Iterate civil days, but measure elapsed seconds between local boundaries.
// Pauses are ordered, disjoint, half-open intervals from the status journal.
function service_windows(array $c, int $from, array $pauses, ?int $until): Generator
{
    $day = (new DateTimeImmutable("@$from"))->setTimezone(new DateTimeZone($c['zone']))->setTime(12,0);
    $i = 0;
    while (true) {
        $date = $day->format('Y-m-d');
        $a = max($from, (new DateTimeImmutable("$date ".$c['start'],$day->getTimezone()))->getTimestamp());
        if ($until !== null && $a >= $until) return;
        if (in_array((int)$day->format('N'),$c['days'],true) && !in_array($date,$c['holidays'],true)) {
            $b = min($until ?? PHP_INT_MAX,(new DateTimeImmutable("$date ".$c['end'],$day->getTimezone()))->getTimestamp());
            while (isset($pauses[$i]) && $pauses[$i][0] < $b) {
                [$left,$right] = $pauses[$i];
                if ($left > $a) yield [$a,$left];
                $a = max($a,$right);
                if ($right >= $b) break;
                ++$i;
            }
            if ($b > $a) yield [$a,$b];
        }
        $day = $day->modify('+1 day');
    }
}

function service_due(array $calendar, int $from, int $seconds, array $pauses=[]): int
{
    foreach (service_windows($calendar,$from,$pauses,null) as [$a,$b]) {
        if ($seconds <= $b-$a) return $a+$seconds;
        $seconds -= $b-$a;
    }
    throw new LogicException();
}

function service_elapsed(array $calendar, int $from, int $to, array $pauses=[]): int
{
    $sum=0;
    foreach (service_windows($calendar,$from,$pauses,$to) as [$a,$b]) $sum += $b-$a;
    return $sum;
}

function service_policy(PDO $db, int $client, string $priority, int $choice=0): array
{
    $row = portal_fetch_one($db,'SELECT * FROM sla_policies WHERE is_active=1 AND priority=?
        AND (client_id=? OR client_id IS NULL)
        ORDER BY client_id IS NOT NULL DESC, id=? DESC, is_default DESC, id LIMIT 1',[$priority,$client,$choice]);
    [$r,$s] = ['critical'=>[1,4],'high'=>[2,8],'normal'=>[4,16],'low'=>[8,32]][$priority];
    $p = $row ?? ['id'=>null,'name'=>'Simulação','response_hours'=>$r,'resolution_hours'=>$s];
    $p['priority']=$priority;
    $p['calendar']=service_calendar(json_decode($p['calendar_json'] ?? '{}',true,32,JSON_THROW_ON_ERROR)+SERVICE_DEFAULT);
    $p['synthetic']=true;
    if ($p['response_hours']<1 || $p['resolution_hours']<$p['response_hours'] || $p['resolution_hours']>8760) {
        throw new InvalidArgumentException('SLA inválido');
    }
    return $p;
}

function service_deadline(array $p,string $created,string $kind='resolution',array $pauses=[]): string
{
    return service_stamp(service_due($p['calendar'],service_time($created),3600*$p[$kind.'_hours'],$pauses));
}

function service_event(PDO $db,int $id,string $kind,string $value,?int $actor,?string $reason=null,?string $at=null): void
{
    portal_execute($db,'INSERT INTO service_event(ticket_id,kind,value_text,actor,reason,happened)
        VALUES (?,?,?,?,?,COALESCE(?,NOW()))',[$id,$kind,$value,$actor,$reason,$at]);
}

function service_snapshot(PDO $db,int $id,array $policy,string $created,string $source,?int $actor): void
{
    portal_execute($db,'INSERT INTO service_snapshot(ticket_id,source,policy_json,response_due,resolution_due) VALUES (?,?,?,?,?)',
        [$id,$source,json_encode($policy,JSON_THROW_ON_ERROR),service_deadline($policy,$created,'response'),service_deadline($policy,$created)]);
    service_event($db,$id,'status','open',$actor,null,$created);
}

function service_pauses(array $events,int $cut): array
{
    $start=null;
    $pauses=[];
    foreach ($events as $e) {
        if ($e['kind']!=='status') continue;
        $at=service_time($e['happened']);
        if ($at>$cut) break;
        if ($start!==null) $pauses[]=[$start,$at];
        $start=$e['value_text']==='waiting_client' && trim((string)$e['reason'])!=='' ? $at : null;
    }
    if ($start!==null) $pauses[]=[$start,$cut];
    return $pauses;
}

// Called with the ticket locked, after the transition and before commit.
function service_change(PDO $db,int $id,string $status,?int $actor,?string $reason=null): void
{
    service_event($db,$id,'status',$status,$actor,$reason);
    $s=portal_fetch_one($db,'SELECT s.*,t.created_at FROM service_snapshot s JOIN tickets t ON t.id=s.ticket_id WHERE ticket_id=? FOR UPDATE',[$id]);
    if (!$s) return;
    $events=portal_fetch_all($db,'SELECT * FROM service_event WHERE ticket_id=? ORDER BY happened,id FOR UPDATE',[$id]);
    $at=service_time(end($events)['happened']);
    $p=json_decode($s['policy_json'],true,32,JSON_THROW_ON_ERROR);
    $due=service_deadline($p,$s['created_at'],'resolution',service_pauses($events,$at));
    if ($status==='waiting_client' && $reason!==null && service_time($due)>$at) $due=null;
    foreach ($events as $event) {
        if ($event['kind']==='status' && $event['value_text']==='resolved') {
            // A reopened case has no new contractual clock.
            $due=null;
            break;
        }
    }
    portal_execute($db,'UPDATE tickets SET sla_due_at=? WHERE id=?',[$due,$id]);
}

function service_message(PDO $db,int $id,array $user,string $channel): void
{
    if ($user['account_type']==='admin') {
        service_event($db,$id,'response',$channel,(int)$user['id']);
    } else {
        $q=$db->prepare("UPDATE tickets SET status='in_progress',updated_at=NOW()
            WHERE id=? AND status='waiting_client' AND closure_decision<>'pending'");
        $q->execute([$id]);
        if ($q->rowCount()) service_change($db,$id,'in_progress',(int)$user['id']);
    }
}
