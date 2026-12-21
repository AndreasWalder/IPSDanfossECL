<?php
declare(strict_types=1);
require __DIR__.'/../libs/EclConsumption.php';
function ensure($c,string $why): void {if (!$c) throw new RuntimeException($why);}
$sample=static fn(int $t,float $v)=>['TimeStamp'=>$t,'Value'=>$v];
$today=1770000000;$yesterday=$today-86400;$now=$today+3600;
$a=$sample($yesterday-120,1000);$b=$sample($today-60,1060);$c=$sample($now-30,1065.2);
$history=[$c,$b,$sample($yesterday+3600,1003)];
$x=EclConsumptionModel::period($yesterday,$today,$a,$b,$history);
ensure($x['quality']==='ok'&&$x['valueKWh']===60.0,'yesterday actual counter difference, unordered records');
$x=EclConsumptionModel::period($today,$now,$b,$c,$history);
ensure($x['valueKWh']===5.2&&$x['startAgeSeconds']===60,'today, no hourly Avg');
ensure(EclConsumptionModel::period($today,$now,$b,$b,[])['valueKWh']===0.0,'unchanged counter means valid zero');
ensure(EclConsumptionModel::period($today,$now,null,$c,[])['quality']==='missing_boundary','missing anchor is not zero');
ensure(EclConsumptionModel::period($today,$now,$b,$c,[$sample($today+5,0)])['quality']==='counter_decreased','counter reset is not silently added');
ensure(EclConsumptionModel::period($today,$now,$b,$c,[$sample($now-30,1065.3)])['quality']==='conflicting_archive_samples','same timestamp conflict');
ensure(EclConsumptionModel::period($today,$now,$sample($today-200000,1050),$c,[])['quality']==='boundary_too_old','old boundary');
ensure(EclConsumptionModel::period($today,$now,$b,$c,[$sample($now-1,1066)])['quality']==='endpoint_older_than_archive','archive newer than live sample');
$tz=new DateTimeZone('Europe/Vienna');
foreach (['2026-03-30 12:00'=>23,'2026-10-26 12:00'=>25] as $at=>$hours) {
    $bounds=EclConsumptionModel::boundaries((new DateTimeImmutable($at,$tz))->getTimestamp(),'Europe/Vienna');
    ensure($bounds['today']-$bounds['yesterday']===$hours*3600,'DST midnight');
}
echo "Consumption checks OK: calendar boundaries, actual counter, zero, resets, missing and stale archive, DST\n";
