<?php
declare(strict_types=1);
require __DIR__.'/../libs/EclModel.php';
function check($condition,string $message): void {if (!$condition) throw new RuntimeException($message);}
function decode(int $n,$value,int $type=5,float $factor=0): array {return EclModel::decode(EclModel::lookup($n),$value,['DataType'=>$type,'ByteOrder'=>0,'Factor'=>$factor]);}
check(EclModel::catalog()['entryCount']===831,'definition count');
check(count(EclModel::catalog()['registers'])===828,'unique count');
check(EclModel::lookup(10204)['address']===10203,'PNU offset');
check(decode(10204,41.6,5,0.01)['value']===41.6,'existing scaled');
check(decode(10204,4160)['value']===41.6,'raw');
check(decode(10206,19.2,5,0.001)['quality']==='sensor_invalid','sentinel mis-scaled');
check(decode(10206,192,5,0.01)['quality']==='sensor_invalid','sentinel correct scale');
check(decode(10206,20.0,5,0.01)['quality']==='sensor_unconfirmed','no verified sensor');
check(decode(3996,8570)['value']===85.7&&decode(3996,8570)['quality']==='ok','real observed estimated motor position above catalog bound');
check(decode(3995,10000)['quality']==='ok'&&decode(3997,10001)['quality']==='out_of_range'&&decode(3996,-1)['quality']==='out_of_range','bounded estimated motor position');
check(EclModel::lookup(3996)['maxRaw']==='7813','source metadata preserved');
check(decode(10201,-520)['value']===-5.2,'signed raw');
check(decode(4220,-1)['raw']===65535,'unsigned reinterpretation');
check(decode(6014,123456,3,0.1)['value']===123456.0||decode(6014,123456,3,0.1)['value']===123456,'32 bit scaled');
check(EclModel::lookup(11253)===null&&EclModel::lookup(15253)!==null,'profile-specific master');
check(EclModel::clock(600)==='06:00'&&EclModel::clock(1260)===null&&EclModel::clock(2400)==='24:00','HHMM');
check(EclModel::nativeConfig(EclModel::lookup(10204),4,60)['WriteFunctionCode']===0,'no write');
check(EclModel::nativeConfig(EclModel::lookup(6014),4,60)['DataType']===3,'meter word length');
check(EclModel::nativeConfig(EclModel::lookup(4220),4,60)['DataType']===2,'uint16');
$rows=[6000=>['quality'=>'ok','value'=>1],6001=>['quality'=>'ok','value'=>1],6014=>['quality'=>'ok','value'=>130,'unit'=>'kWh']];
check(EclModel::meter($rows)[6014]['unit']==='MWh','meter type 1');
$rows[6001]['value']=4;
check(EclModel::meter($rows)[6014]['quality']==='meter_layout_unconfirmed','type 4 not misinterpreted');
$rows=[3110=>['quality'=>'ok','value'=>600],3111=>['quality'=>'ok','value'=>2200]];
check(EclModel::schedule($rows)[1][0][0]['state']==='active','weekly period');
check(EclModel::schedule($rows)[1][0][1]['state']==='unknown','missing weekly data');
check(EclModel::alarms([1024=>['quality'=>'ok','raw'=>2],1025=>['quality'=>'ok','raw'=>1]])['activeAlarmIds']===[1,18],'alarm bit mask');
echo "Model checks OK\n";
