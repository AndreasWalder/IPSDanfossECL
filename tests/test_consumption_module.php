<?php
declare(strict_types=1);
// No real device, archive or variables. Only two authorized float targets may be written.
class IPSModuleStrict {
    public int $InstanceID=1000;
    public array $values=[],$properties=['GatewayID'=>2000,'ConfirmP33015'=>true,'ConsumptionEnabled'=>false,'ConsumptionLegacyRetired'=>false,
        'ConsumptionArchiveID'=>9000,'ConsumptionCounterID'=>4003,'ConsumptionTodayID'=>4101,'ConsumptionYesterdayID'=>4102,
        'ConsumptionTodayScriptID'=>5101,'ConsumptionYesterdayScriptID'=>5102,'ConsumptionTimezone'=>'Europe/Vienna'];
    public function ReadPropertyBoolean($k): bool {return $this->properties[$k];}
    public function ReadPropertyInteger($k): int {return $this->properties[$k];}
    public function ReadPropertyString($k): string {return $this->properties[$k];}
    public function SetValue($k,$v): void {$this->values[$k]=$v;}
}
require __DIR__.'/../IPSDanfossECL/module.php';
function ensure($c,string $why): void {if (!$c) throw new RuntimeException($why);}
$bounds=EclConsumptionModel::boundaries(time(),'Europe/Vienna');
$log=[['TimeStamp'=>$bounds['yesterday']-100,'Value'=>1000.0],['TimeStamp'=>$bounds['today']-10,'Value'=>1070.0]];
$values=[4001=>1,4002=>0,4003=>1075.5,4101=>5.3,4102=>69.9];$writes=[];$active=true;$retired=false;$directEvent=false;$moved=false;
function IPS_InstanceExists($id): bool {return in_array($id,[2000,3001,3002,3003,9000],true);}
function IPS_GetInstance($id): array {return ['ModuleInfo'=>['ModuleID'=>$id===9000?'{43192F0B-135B-4CE7-A0A7-1475603F3060}':($id===2000?EclModel::GATEWAY_MODULE:EclModel::ADDRESS_MODULE)],'ConnectionID'=>$id===2000?0:2000,'InstanceStatus'=>102];}
function IPS_GetConfiguration($id): string {return json_encode($id===2000?['DeviceID'=>1,'SwapWords'=>false]:EclModel::nativeConfig(EclModel::lookup([3001=>6000,3002=>6001,3003=>6014][$id]),4,60));}
function IPS_GetInstanceListByModuleID($id): array {return $id===EclModel::ADDRESS_MODULE?[3001,3002,3003]:[];}
function IPS_GetChildrenIDs($id): array {global $retired,$directEvent;return [3001=>[4001],3002=>[4002],3003=>[4003],4101=>array_merge($retired?[]:[5101],$directEvent?[6103]:[]),4102=>$retired?[]:[5102],5101=>[6101],5102=>[6102]][$id]??[];}
function IPS_GetObject($id): array {global $moved;return ['ParentID'=>[4001=>3001,4002=>3002,4003=>3003,4101=>99,4102=>99,5101=>$moved?99:4101,5102=>4102][$id]??0,'ObjectIdent'=>in_array($id,[4001,4002,4003],true)?'Value':''];}
function IPS_GetName($id): string {return 'Fixture '.$id;}
function IPS_VariableExists($id): bool {return in_array($id,[4001,4002,4003,4101,4102],true);}
function IPS_ScriptExists($id): bool {global $retired;return !$retired&&in_array($id,[5101,5102],true);}
function IPS_EventExists($id): bool {return in_array($id,[6101,6102,6103],true);}
function IPS_GetEvent($id): array {global $active;return ['EventActive'=>$active];}
function IPS_GetVariable($id): array {return ['VariableType'=>in_array($id,[4001,4002],true)?1:2,'VariableUpdated'=>time(),'VariableAction'=>0,'VariableCustomAction'=>0];}
function GetValue($id) {global $values;return $values[$id];}
function SetValueFloat($id,$v): bool {global $writes,$values;ensure(in_array($id,[4101,4102],true),'only selected legacy variables written');$writes[$id]=$v;$values[$id]=$v;return true;}
function IPS_SemaphoreEnter($key,$ms): bool {return true;}
function IPS_SemaphoreLeave($key): void {}
function AC_GetLoggingStatus($id,$var): bool {return $id===9000&&$var===4003;}
function AC_GetLoggedValues($id,$var,$start,$end,$limit): array {global $log; $v=array_values(array_filter($log,fn($r)=>$r['TimeStamp']>=$start&&$r['TimeStamp']<=$end));usort($v,fn($a,$b)=>$b['TimeStamp']<=>$a['TimeStamp']);return array_slice($v,0,$limit);}
$m=new IPSDanfossECL();
$m->PreviewConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='preview'&&$r['periods']['today']['valueKWh']===5.5&&$r['periods']['yesterday']['valueKWh']===70&&$writes===[],'correct preview with old timers active');
$m->properties['ConsumptionEnabled']=true;$m->RefreshConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='blocked_legacy_events'&&$writes===[],'active legacy events prohibit double writer');
$active=false;$m->RefreshConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='active'&&$writes===[4101=>5.5,4102=>70.0],'only two legacy float IDs updated');
$writes=[];$retired=true;$m->RefreshConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='error'&&$r['quality']==='legacy_script_identity_unconfirmed'&&$writes===[],'missing scripts do not imply consent');
$m->properties['ConsumptionLegacyRetired']=true;
$m->PreviewConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='preview'&&$r['targets']['today']['legacyScriptState']==='retired_confirmed'&&$writes===[],'confirmed retirement supports preview only');
$m->RefreshConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='active'&&$writes===[4101=>5.5,4102=>70.0],'confirmed retirement preserves target IDs');
$writes=[];$directEvent=true;$active=true;$m->RefreshConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='blocked_legacy_events'&&$writes===[],'remaining active target event still blocks after retirement');
$directEvent=false;$active=false;$retired=false;$moved=true;$m->RefreshConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='error'&&$writes===[],'existing misassigned script still blocks after retirement confirmation');
$retired=true;$moved=false;$m->properties['ConsumptionTodayScriptID']=0;$m->properties['ConsumptionYesterdayScriptID']=0;$m->RefreshConsumption();$r=json_decode($m->values['ConsumptionReport'],true);
ensure($r['mode']==='active'&&$writes===[4101=>5.5,4102=>70.0],'explicit retirement supports empty script selections');
$writes=[];$m->properties['ConsumptionTodayID']=4003;$m->RefreshConsumption();ensure($writes===[],'counter cannot be output target');
echo "Consumption module OK: preview/no writes, confirmed PNU+archive, old event interlock, explicit retirement, same target IDs\n";
