<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../inc/helpers.php';
require_once __DIR__.'/../inc/monthly.php';

function expect3(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

$c=SERVICE_DEFAULT;
$c['holidays']=['2026-12-25'];
$a=service_time('2026-12-24 17:00');
expect3(service_stamp(service_due($c,$a,3600))==='2026-12-24 18:00:00','exact closing');
expect3(service_stamp(service_due($c,$a,7200))==='2026-12-28 10:00:00','holiday weekend');
$pauses=[[$a+1800,service_time('2026-12-28 09:30')]];
$b=service_due($c,$a,7200,$pauses);
expect3(service_stamp($b)==='2026-12-28 11:00:00' && service_elapsed($c,$a,$b,$pauses)===7200,'pause overlap');
$ny=['zone'=>'America/New_York','days'=>[7],'start'=>'00:00','end'=>'05:00','holidays'=>[]];
foreach (['2026-03-08'=>4,'2026-11-01'=>6] as $day=>$h) {
    $start=new DateTimeImmutable($day,new DateTimeZone($ny['zone']));
    expect3(service_elapsed($ny,$start->getTimestamp(),$start->setTime(5,0)->getTimestamp())===$h*3600,'DST');
}
expect3(monthly_window(strtotime('2027-01-01 02:59 UTC'))['competence']==='2026-11','before local midnight');
expect3(monthly_window(strtotime('2027-01-01 03:00 UTC'))['competence']==='2026-12','year change');
expect3(monthly_window(service_time('2024-03-01 08:00'))['to']==='2024-02-29','leap');
expect3(!monthly_window(service_time('2026-12-02 10:59'),2,11)['due'],'schedule');
foreach (['=2+3',"\t+cmd","\rtest",' @x','-5',"\u{FEFF}=x"] as $bad) expect3(report_cell($bad)[0]==="'",'CSV');
expect3(report_stats(range(1,9))['p90']===null && report_stats(range(1,19))['p95']===null,'minimum sample');
expect3(report_stats(range(1,20))['p95']==19 && report_stats([1,3])['median']==2,'statistics');

$tickets=$events=$work=[];
foreach (demo_plan() as $id=>$d) {
    $created=service_stamp($d['created']);
    $p=$d['policy'];
    $tickets[]=['id'=>$id,'public_id'=>$d['public'],'user_id'=>$d['owner'],'subject'=>$d['subject'],'company_name'=>'Synthetic',
        'category'=>'dba','priority'=>$d['priority'],'source'=>'demo','assigned_to'=>3,'created_at'=>$created,
        'policy_json'=>json_encode($p),'response_due'=>service_deadline($p,$created,'response'),'resolution_due'=>service_deadline($p,$created)];
    foreach ($d['timeline'] as [$at,$kind,$value,$reason]) {
        $events[$id][]=['kind'=>$kind,'value_text'=>$value,'reason'=>$reason,'happened'=>service_stamp($at)];
    }
    if ($d['workEnd']>=service_time('2026-12-01')) $work[$id]=30;
}
$start=service_time('2026-12-01');
$end=service_time('2026-12-24 10:00')+1;
$r=report_metrics($tickets,$events,$work,$start,$end,null,false);
expect3(count($tickets)===72 && count(array_unique(array_column($tickets,'public_id')))===72,'demo size');
foreach (['initial'=>32,'final'=>48,'opened'=>24,'resolved'=>12,'closed'=>8,'reopened'=>4,'minutes'=>600,'paused'=>12] as $k=>$v) {
    expect3($r['flow'][$k]===$v,$k);
}
expect3($r['sla']['response']['total']===20 && $r['sla']['resolution']['total']===12,'milestones');
expect3($r['sla']['response']['met']===15 && $r['sla']['resolution']['met']===6,'demo compliance');
expect3($r['flow']['overdue']===24 && $r['flow']['soon']===0,'active risk');
expect3(array_sum($r['aging'])===48 && count($r['trends']['day'])===24,'buckets');
expect3(!isset($r['rows'][0]['technician']),'customer');
$legacy=$tickets[0];
$legacy['policy_json']=null;
$r=report_metrics([$legacy],[],[],$start,$end,null,false);
expect3($r['flow']['unknown']===1 && $r['sla']['resolution']['percent']===null && $r['rows'][0]['status']===null,'missing history');
echo "PASS calendar, sampling, CSV, demo, missing history\n";

expect3(report_period([],service_time('2026-12-24 10:00:00'))[0]==='2026-12-01','default first day of month');
