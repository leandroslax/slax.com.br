<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !isset($expectedA)) exit(1);
$reportPath=$client?'meu-relatorio.php':'admin/reports.php';
$dashboardPath=$client?'dashboard.php':'admin/index.php';
foreach (['print','download','json','csv','pdf'] as $format) {
    $path=$reportPath.'?format='.$format;
    verify(request($path,$anon)[0]===302,'anonymous report denied');
    [$code,$export,$headers]=request($path,$cookies);
    verify($code===200 && str_contains(strtolower(implode(' ',$headers)),'no-store'),'protected '.$format);
    foreach (['A'=>$expectedA,'B'=>$expectedB] as $letter=>$visible) {
        verify(str_contains($export,$tag.'-SUBJECT-'.$letter)===$visible,$role.' scoped '.$format.' '.$letter);
    }
    if ($format==='json') {
        $data=json_decode($export,true,512,JSON_THROW_ON_ERROR);
        $dash=json_decode(request($dashboardPath.'?format=json',$cookies)[1],true,512,JSON_THROW_ON_ERROR);
        verify($dash['flow']===$data['flow'] && $dash['sla']===$data['sla'],'shared aggregates');
        if ($client) verify(!str_contains($export,'"technician"'),'no staff analysis');
    }
}
verify(request($reportPath.'?format=json&from=2026-02-30',$cookies)[0]===400,'invalid date');
[$code,$export]=request($reportPath.'?format=json&client='.$users['clientB'],$cookies);
verify($client?$code===400:($code===200 && !str_contains($export,$tag.'-SUBJECT-A') &&
    str_contains($export,$tag.'-SUBJECT-B')===$expectedB),'tenant cannot expand scope');
