<?php
declare(strict_types=1);
require_once __DIR__.'/metrics.php';

function report_request(PDO $db): array
{
    portal_authorize($_SERVER['REQUEST_METHOD']==='GET');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $format=$_GET['format']??'screen';
    try {
        $r=report_load($db,$_GET,time());
    } catch (InvalidArgumentException) {
        http_response_code(400);
        exit('Filtro inválido. Selecione até 366 dias e apenas campos permitidos.');
    }
    if ($format==='screen') return $r;
    if ($format==='json') {
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    if ($format==='pdf') {
        try { $pdf=report_pdf($r); } catch (Throwable) { http_response_code(503); exit('PDF temporariamente indisponível.'); }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="SLAX-ServiceDesk.pdf"');
        exit($pdf);
    }
    if ($format==='csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="SLAX.csv"');
        $out=fopen('php://output','wb');
        $keys=['ticket','subject','client','category','priority','status','source','opened','minutes','risk','response','response_due','resolution','resolution_due'];
        if (portal_is_admin()) $keys[]='technician';
        fputcsv($out,$keys,',','"','');
        foreach ($r['rows'] as $row) fputcsv($out,array_map(fn($k)=>report_cell($row[$k]??''),$keys),',','"','');
        exit;
    }
    if (in_array($format,['print','download'],true)) {
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=utf-8');
        if ($format==='download') header('Content-Disposition: attachment; filename="SLAX.html"');
        report_document($r);
        exit;
    }
    http_response_code(400);
    exit;
}

function report_document(array $r): void
{
    ?><!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>SLAX · Serviço mensal</title>
    <style>body{font:14px Arial,sans-serif;margin:0 auto;max-width:960px;padding:16px}
    @page {size:A4;margin:16mm 15mm 20mm;@bottom-right{content:"SLAX   /   " counter(page) " de " counter(pages);font:9pt Arial;color:#18335e}}
    @media print{body{padding:0;font-size:10pt}footer{position:fixed;bottom:-13mm}thead{display:table-header-group}
    h2,h3,h4{break-after:avoid}tr,.brief article{break-inside:avoid}.appendix{break-before:page}}</style>
    <body><footer>SLAX · Confidencial · <?=portal_e($r['cutoff'])?></footer><?php
    report_view($r,'print');
    ?></body></html><?php
}

function report_view(array $r,string $mode): void
{
    $screen=$mode!=='print';
    $f=$r['flow'];
    $filters=['from'=>$r['from'],'to'=>$r['to']]+$r['filters'];
    $url=($screen && portal_is_admin())?'reports.php':'meu-relatorio.php';
    $fields=['from'=>'Início','to'=>'Fim','status'=>'Estado','priority'=>'Prioridade','category'=>'Categoria','source'=>'Origem','queue'=>'Fila'];
    if ($screen && portal_is_admin()) $fields+=['client'=>'Cliente (ID)','technician'=>'Técnico (ID)'];
    $choices=['status'=>portal_statuses(),'category'=>portal_categories(),'priority'=>portal_priorities(),
        'queue'=>['assigned'=>'Atribuída','free'=>'Sem responsável'],
        'source'=>['demo'=>'DEMO','portal'=>'Portal','internal'=>'Interno','email'=>'Email','zabbix'=>'Zabbix']];
    $labels=['opened'=>'Abertos','resolved'=>'Resolvidos','closed'=>'Fechados','reopened'=>'Reabertos',
        'initial'=>'Fila inicial','final'=>'Fila final','net'=>'Saldo','overdue'=>'Vencidos','soon'=>'Até 2 h','paused'=>'Pausados','unknown'=>'Histórico parcial'];
    ?>
    <?php if (isset($f['escalated'])) $labels['escalated']='Escalados';
    $labels['recurrence']='Recorrências'; ?>
    <style>
    .brief{color:#132f54;background:white;padding:1em;line-height:1.45;overflow-wrap:anywhere;border-top:4px solid #08797a;margin:12px 0}
    .brief h2,.brief h3{color:#123860;margin:1em 0 .4em}.brief h2{font-size:1.5em;margin-top:0}
    .brief small,.brief p{color:#395574}.brief a{color:#005c88;text-decoration:underline;margin-right:12px}
    .brief form,.brief .tiles{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0}.brief input,.brief select{display:block;width:10em;padding:6px;border:1px solid #7590a9;border-radius:5px}
    .brief article{flex:1 1 115px;border:1px solid #b9cadb;padding:8px;border-radius:6px}
    .brief article b{display:block;font-size:1.5em;color:#006560}.brief table{width:100%;border-collapse:collapse;font-size:.93em;table-layout:fixed}
    .brief td,.brief th{text-align:left;padding:5px;border-bottom:1px solid #cddae7;white-space:normal;vertical-align:top}
    .brief th{color:#073760;background:#e6eff9}.brief i{display:block;border-bottom:4px solid #007478}
    .brief .warn{border-left:4px solid #aa4700;padding-left:8px}
    @media(max-width:600px){.brief{padding:6px}.brief table{font-size:11px}.brief td,.brief th{padding:3px}}
    </style>
    <section class="brief">
    <h2>SLAX &nbsp; / &nbsp; Desempenho do atendimento</h2>
    <strong><?=portal_e($r['label'])?></strong>
    <p><?=portal_e($r['scope'])?> · <?=portal_e($r['from'])?> a <?=portal_e($r['to'])?> · Corte inclusivo <?=portal_e($r['cutoff'])?> (America/Sao_Paulo)<br>
    <?=portal_e($r['filters']?http_build_query($r['filters'],'',' · '):'Todos os chamados autorizados')?></p>
    <?php if ($screen): ?>
    <a href="?reference=1&amp;source=demo">Referência DEMO · dezembro de 2026</a>
    <form method="get">
    <?php foreach ($fields as $key=>$name): ?>
    <label><?=portal_e($name)?>
    <?php if (isset($choices[$key])): ?>
    <select name="<?=$key?>"><option value="">Todos</option>
    <?php foreach ($choices[$key] as $value=>$description): ?>
    <option value="<?=portal_e($value)?>" <?=($filters[$key]??'')===$value?'selected':''?>><?=portal_e($description)?></option>
    <?php endforeach ?></select>
    <?php else: ?><input type="<?=in_array($key,['from','to'])?'date':'text'?>" name="<?=$key?>" value="<?=portal_e($filters[$key]??'')?>"><?php endif ?></label>
    <?php endforeach ?>
    <?php if (isset($filters['reference'])): ?><label><input type="checkbox" name="reference" value="1" checked>Fixar referência de dezembro</label><?php endif ?>
    <button class="button primary">Aplicar</button></form>
    <small>Use os códigos da tabela. Fila free ou assigned. Origem portal, internal, email ou demo.</small><p>
    <?php foreach (['screen'=>'Detalhar','pdf'=>'Baixar PDF','print'=>'Imprimir','download'=>'HTML offline','json'=>'JSON','csv'=>'CSV'] as $fmt=>$text): ?>
    <a href="<?=portal_e($url.'?'.http_build_query($filters+['format'=>$fmt]))?>"><?=$text?></a>
    <?php endforeach ?></p>
    <?php endif ?>
    <div class="tiles">
    <?php foreach ($labels as $key=>$label): ?><article><?=$label?><b><?=$f[$key]??'N/D'?></b></article><?php endforeach ?>
    <article>Horas lançadas<b><?=round($f['minutes']/60,2)?></b></article></div>
    <?php if ($f['unknown']): ?><p class="warn">Cobertura parcial. Sem histórico completo em <?=$f['unknown']?> chamados. Fila, transições e prazos mostram apenas evidências disponíveis. N/D indica informação indisponível.</p><?php endif ?>
    <h3>Metas de serviço</h3>
    <table><thead><tr><th>Marco</th><th>No prazo / medidos</th><th>Índice</th><th>Vencidos</th><th>Até 2 h</th></tr></thead><tbody>
    <?php foreach (['response'=>'Resposta','resolution'=>'Resolução'] as $k=>$name): $s=$r['sla'][$k]; ?>
    <tr><td><?=$name?></td><td><?=$s['met']?> / <?=$s['total']?></td><td><?=$s['percent']===null?'N/D':$s['percent'].'%'?><i style="width:<?=$s['percent']??0?>%"></i></td><td><?=$s['overdue']?></td><td><?=$s['soon']?></td></tr>
    <?php endforeach ?></tbody></table>
    <p><?=portal_e($r['definitions']['sla'].' '.$r['definitions']['risk'])?></p>
    <?php if ($mode==='dashboard'): ?></section><?php return; endif ?>
    <?php if ($r['recommendations']): ?><h3>Ações recomendadas</h3><ul>
    <?php foreach ($r['recommendations'] as $line): ?><li><?=portal_e($line)?></li><?php endforeach ?></ul><?php endif ?>
    <h3>Tempo até o primeiro marco · horas</h3>
    <table><thead><tr><th>Relógio</th><th>n</th><th>Média</th><th>Mediana</th><th>P90</th><th>P95</th></tr></thead><tbody>
    <?php foreach ($r['stats'] as $kind=>$modes): foreach ($modes as $clock=>$stats): ?>
    <tr><td><?=$kind==='response'?'TMR':'MTTR'?> <?=$clock==='business'?'úteis':'corridas'?></td>
    <?php foreach ($stats as $x): ?><td><?=$x??'N/D'?></td><?php endforeach ?></tr>
    <?php endforeach; endforeach ?></tbody></table>
    <p>TMR mede resposta e MTTR mede resolução desde a criação. P90 exige 10 amostras e P95 exige 20. Horas úteis seguem o calendário congelado e descontam pausas da resolução.</p>
    <p><?=portal_e($r['definitions']['flow'].' '.$r['definitions']['coverage'])?></p>
    <?php foreach (['month'=>'Mensal','week'=>'Semanal','day'=>'Diária'] as $unit=>$name):
        $max=max(1,...array_column($r['trends'][$unit],'opened')); ?>
    <h3>Tendência · <?=$name?></h3>
    <table><thead><tr><th>Período</th><th>Abertos</th><th>Resolvidos</th><th>Fechados</th><th>Reabertos</th></tr></thead><tbody>
    <?php foreach ($r['trends'][$unit] as $date=>$counts): ?><tr><td><?=portal_e($date)?></td>
    <?php foreach ($counts as $k=>$n): ?><td><?=$n?><?php if ($k==='opened'): ?><i style="width:<?=100*$n/$max?>%"></i><?php endif ?></td><?php endforeach ?></tr>
    <?php endforeach ?></tbody></table><?php endforeach ?>
    <?php foreach (['Idade da fila · chamados'=>$r['aging'],'Permanência no período · horas corridas'=>array_map(fn($x)=>round($x/3600,2),$r['durations']),
        'Horas lançadas · cliente e categoria'=>array_map(fn($x)=>round($x/60,2),$r['hours'])]+$r['groups'] as $name=>$values): ?>
    <?php $peak=$values?max(1,max($values)):1; ?>
    <h3><?=portal_e($name)?></h3><table><tbody>
    <?php foreach ($values as $label=>$val): ?><tr><td><?=portal_e($label)?></td><td><?=$val?><i style="width:<?=100*$val/$peak?>%"></i></td></tr><?php endforeach ?>
    </tbody></table><?php endforeach ?>
    <h3 class="appendix">Atividades · chamados do período ou em fila</h3>
    <table><thead><tr><th>Chamado</th><th style="width:32%">Atividade</th><th>Estado</th><th>Risco</th><th>Min.</th></tr></thead><tbody>
    <?php foreach ($r['rows'] as $row): ?><tr><td><?php if ($screen): ?><a href="ticket.php?id=<?=rawurlencode($row['ticket'])?>"><?=portal_e($row['ticket'])?></a><?php else: ?><?=portal_e($row['ticket'])?><?php endif ?>
    <br><?=portal_e($row['priority'])?><?=isset($row['technician'])?' · T'.(int)$row['technician']:''?></td>
    <td><?=portal_e($row['subject'])?><br><small><?=portal_e($row['client'].' · '.$row['category'])?></small></td>
    <td><?=portal_e($row['status']??'N/D')?></td><td><?=portal_e($row['risk']?:'—')?><?=!empty($row['escalated'])?' · escalado':''?><?=!empty($row['recurrence'])?' · recorrente':''?></td><td><?=$row['minutes']?></td></tr><?php endforeach ?>
    </tbody></table></section>
    <?php
}

function report_bars(array $series,string $field): void
{
    $max=max(1,...array_column($series,'qty'));
    ?><div style="display:flex;height:175px;gap:4px;align-items:end;overflow-x:auto"><?php
    foreach ($series as $item) {
        $n=(int)$item['qty'];
        ?><div style="flex:1;min-width:39px;text-align:center;font-size:11px">
        <?=$n?><div style="background:#007878;border-radius:4px;height:<?=120*$n/$max?>px"></div>
        <?=portal_e($item[$field])?></div><?php
    }
    ?></div><?php
}

function report_ring(array $items): void
{
    $total=array_sum(array_column($items,'qty'));
    $angle=0;
    $stops=[];
    foreach ($items as $i=>$item) {
        $color=$item['color']??['#1f79ff','#8b5cf6','#f59e0b','#ec4899','#11b89a','#64748b'][$i%6];
        $end=$angle+360*$item['qty']/max(1,$total);
        $stops[]="$color {$angle}deg {$end}deg";
        $angle=$end;
    }
    ?><div aria-hidden="true" style="margin:auto;display:grid;place-items:center;width:136px;height:136px;border-radius:50%;background:conic-gradient(<?=portal_e(implode(',',$stops))?>)">
    <b style="background:white;border-radius:50%;padding:28px"><?=$total?></b></div><?php
}

function report_pdf(array $report): string
{
    $body=json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\n",'content'=>$body,'timeout'=>45,'ignore_errors'=>true]]);
    $pdf=@file_get_contents('http://pdf:8090/render',false,$context,0,16000000);
    if (!is_string($pdf)||!str_starts_with($pdf,'%PDF-')||!preg_match('/^HTTP\/\S+ 200/',$http_response_header[0]??'')) throw new RuntimeException('PDF renderer unavailable');
    return $pdf;
}
