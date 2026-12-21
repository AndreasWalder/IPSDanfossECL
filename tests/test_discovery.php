<?php
declare(strict_types=1);
// Synthetic Symcon API: no hardware, no actual polling or object changes.
class IPSModuleStrict {
    public int $InstanceID=1000;
    public array $values=[],$attributes=['DiscoveryState'=>'{}'],$timers=[];
    public array $properties=['GatewayID'=>2000,'Monitor'=>true,'Interval'=>60,'ConfirmP33015'=>true,'ReadFunction'=>4,'SelectedPNUs'=>'10204'];
    public function ReadPropertyInteger(string $key): int {return $this->properties[$key]??0;}
    public function ReadPropertyBoolean(string $key): bool {return $this->properties[$key];}
    public function ReadPropertyString(string $key): string {return $this->properties[$key];}
    public function ReadAttributeString(string $key): string {return $this->attributes[$key];}
    public function WriteAttributeString(string $key,string $v): void {$this->attributes[$key]=$v;}
    public function SetValue(string $key,$value): void {if (is_string($value)&&strlen($value)>=1048576) throw new RuntimeException('fixture string limit');$this->values[$key]=$value;}
    public function GetValue(string $key) {return $this->values[$key]??null;}
    public function SetTimerInterval(string $key,int $value): void {$this->timers[$key]=$value;}
}
require __DIR__.'/../IPSDanfossECL/module.php';
function ensure($c,string $m): void {if (!$c) throw new RuntimeException($m);}
function fixtureConfig(int $pnu,int $fc=4): array {return EclModel::nativeConfig(EclModel::lookup($pnu),$fc,60);}
$objects=[
    2000=>['module'=>EclModel::GATEWAY_MODULE,'parent'=>0,'connection'=>0,'ident'=>'Gateway','config'=>['DeviceID'=>15,'SwapWords'=>false],'status'=>102],
    3000=>['module'=>EclModel::ADDRESS_MODULE,'parent'=>9999,'connection'=>2000,'ident'=>'existing','config'=>fixtureConfig(10204),'status'=>102],
    4000=>['parent'=>3000,'ident'=>'Value','value'=>37.2,'updated'=>time()-1,'type'=>2],
    4001=>['parent'=>3000,'ident'=>'Derived','value'=>999.0,'updated'=>time()-1,'type'=>2],
];
$nextId=5000;$reads=[];$deleted=[];$blocked=[];$gatewayActive=true;$readPerInstance=[];
function IPS_ObjectExists(int $id): bool {global $objects;return isset($objects[$id]);}
function IPS_InstanceExists(int $id): bool {global $objects;return isset($objects[$id]['module']);}
function IPS_GetInstance(int $id): array {global $objects,$gatewayActive;$o=$objects[$id];return ['ModuleInfo'=>['ModuleID'=>$o['module']],'ConnectionID'=>$o['connection'],'InstanceStatus'=>$id===2000&&!$gatewayActive?104:$o['status']];}
function IPS_GetObject(int $id): array {global $objects;$o=$objects[$id];return ['ObjectIdent'=>$o['ident'],'ParentID'=>$o['parent']];}
function IPS_GetName(int $id): string {global $objects;return $objects[$id]['name']??'Fixture';}
function IPS_GetConfiguration(int $id): string {global $objects;return json_encode($objects[$id]['config']);}
function IPS_GetInstanceListByModuleID(string $mid): array {global $objects;return array_keys(array_filter($objects,fn($o)=>($o['module']??'')===$mid));}
function IPS_GetInstanceList(): array {global $objects;return array_keys(array_filter($objects,fn($o)=>isset($o['module'])));}
function IPS_GetChildrenIDs(int $id): array {global $objects;return array_keys(array_filter($objects,fn($o)=>$o['parent']===$id));}
function IPS_VariableExists(int $id): bool {global $objects;return isset($objects[$id]['type']);}
function IPS_GetVariable(int $id): array {global $objects;$o=$objects[$id];return ['VariableType'=>$o['type'],'VariableUpdated'=>$o['updated'],'VariableChanged'=>$o['updated']];}
function GetValue(int $id) {global $objects;return $objects[$id]['value'];}
function IPS_CreateInstance(string $mid): int {global $objects,$nextId;$id=$nextId++;$objects[$id]=['module'=>$mid,'parent'=>0,'connection'=>0,'ident'=>'','config'=>[],'status'=>102];return $id;}
function IPS_SetParent(int $id,int $parent): bool {global $objects;$objects[$id]['parent']=$parent;return true;}
function IPS_SetIdent(int $id,string $ident): bool {global $objects;$objects[$id]['ident']=$ident;return true;}
function IPS_SetName(int $id,string $name): bool {global $objects;$objects[$id]['name']=$name;return true;}
function IPS_SetHidden(int $id,bool $hidden): bool {global $objects;$objects[$id]['hidden']=$hidden;return true;}
function IPS_SetConfiguration(int $id,string $cfg): bool {global $objects;ensure($id>=5000,'never change existing configuration');$objects[$id]['config']=json_decode($cfg,true);return true;}
function IPS_ConnectInstance(int $id,int $gateway): bool {global $objects;ensure($id>=5000,'only new probe connects');$objects[$id]['connection']=$gateway;return true;}
function IPS_DisconnectInstance(int $id): bool {global $objects;$objects[$id]['connection']=0;return true;}
function IPS_ApplyChanges(int $id): bool {
    global $objects,$nextId;ensure($id>=5000,'only new probe applied');
    ensure($objects[$id]['config']['WriteFunctionCode']===0,'no write configuration');
    if (!IPS_GetChildrenIDs($id)) $objects[$nextId++]=['parent'=>$id,'ident'=>'Value','value'=>0,'updated'=>0,'type'=>1];
    return true;
}
function ModBus_RequestRead(int $id): bool {
    global $objects,$reads,$readPerInstance;
    $c=$objects[$id]['config'];ensure($c['Poller']===0&&$c['WriteFunctionCode']===0,'probe manual read only');
    $pnu=$c['ReadAddress']+1;$fc=$c['ReadFunctionCode'];$reads[]=[$pnu,$fc,$id];
    $readPerInstance[$id]=($readPerInstance[$id]??0)+1;
    // Real-world regression: every request returns true, but the native module
    // only updates the Value timestamp on the first newly created probe.
    if (!(($pnu===4007&&$fc===3)||($pnu===4006&&$fc===4))) return true;
    if ($readPerInstance[$id]===1) {
        $vid=IPS_GetChildrenIDs($id)[0];$objects[$vid]['value']=$pnu===4006?1:0;$objects[$vid]['updated']=time();
    }
    return true;
}
function IPS_DeleteVariable(int $id): bool {global $objects,$deleted;ensure($id>=5000,'never delete existing variables');$deleted[]=$id;unset($objects[$id]);return true;}
function IPS_DeleteInstance(int $id): bool {global $objects,$deleted;ensure($id>=5000&&!IPS_GetChildrenIDs($id),'only new empty instance deleted');$deleted[]=$id;unset($objects[$id]);return true;}
function IPS_GetLinkList(): array {return [];}
function IPS_GetEventList(): array {return [];}
function IPS_GetReferenceList(int $id): array {global $blocked;return $blocked;}
function IPS_SemaphoreEnter(string $key,int $timeout): bool {return true;}
function IPS_SemaphoreLeave(string $key): void {}
$m=new IPSDanfossECL();
ensure(str_contains($m->StartDiscovery(),'gestartet'),'start');
$s=json_decode($m->attributes['DiscoveryState'],true);
ensure(count($s['queue'])===828,'every catalog PNU scheduled');
$s['queue']=[10204,4006,4007,4008,4009,10206];$m->attributes['DiscoveryState']=json_encode($s);
function state(): array {global $m;return json_decode($m->attributes['DiscoveryState'],true);}
function step(): void {global $m;$m->DiscoveryTick();}
function until(callable $condition,int $limit=30): void {
    for ($i=0;$i<$limit&&!$condition();$i++) step();
    ensure($condition(),'timed out waiting for expected discovery state');
}
step();ensure(state()['results'][10204]['state']==='existing_valid'&&state()['results'][10204]['variableId']===4000,'native Value chosen despite derived variable');
ensure(state()['probe']['pnu']===4006,'first probe');
until(fn()=>isset(state()['results'][4006]));
$a=state()['results'][4006];
ensure($a['state']==='accepted'&&$a['fc']===4&&count($a['history'])===2,'unchanged nonzero confirmed');
ensure($a['history'][0]['probeId']!==$a['history'][1]['probeId']&&$a['history'][0]['raw']===$a['history'][1]['raw'],'two independent fresh objects, identical values');
until(fn()=>isset(state()['results'][4007]));
$a=state()['results'][4007];
ensure($a['state']==='accepted'&&$a['fc']===3&&count($a['history'])===4,'FC fallback and stable zero confirmed');
ensure($a['history'][2]['probeId']!==$a['history'][3]['probeId']&&$a['history'][2]['raw']===0&&$a['history'][3]['raw']===0,'true zero fresh twice');
$accepted=$a['instanceId'];ensure(IPS_InstanceExists($accepted)&&$objects[$accepted]['config']['Poller']>=60000,'accepted source polls');
until(fn()=>!empty(state()['probe']['awaitHeartbeat']));
$failed=state()['probe']['id'];ensure(IPS_InstanceExists($failed),'no deletion prior to independent fresh reference');
$gatewayActive=false;step();ensure(state()['status']==='paused'&&IPS_InstanceExists($failed),'gateway outage pauses without deletion');
$gatewayActive=true;ensure(str_contains($m->StartDiscovery(),'fortgesetzt'),'resume');
$objects[4000]['updated']=time()+1;step();ensure(!IPS_InstanceExists($failed)&&state()['results'][4008]['state']==='discarded','unconfirmed temporary probe discarded');
step();$protected=state()['probe']['id'];$blocked=[IPS_GetChildrenIDs($protected)[0]];until(fn()=>isset(state()['results'][4009]));
ensure(IPS_InstanceExists($protected)&&state()['results'][4009]['state']==='protected_probe','referenced probe preserved');
step();ensure(state()['results'][10206]['state']==='existing_or_sensor_protected'&&state()['status']==='complete','S6 excluded and scan complete');
ensure(IPS_InstanceExists(3000)&&$objects[4000]['value']===37.2&&$objects[4001]['value']===999.0,'old objects untouched');
$plan=json_decode($m->values['RegisterPlan'],true);
$protectedPlan=array_values(array_filter($plan,fn($r)=>$r['pnu']===4009));
ensure(count($protectedPlan)===1&&$protectedPlan[0]['state']==='protected_by_discovery','protected test never offered again for manual creation');
ensure(max($readPerInstance)===1,'no instance reused for confirmation');
ensure(json_decode($m->values['AnalysisExport'],true)['version']==='0.8','complete scan auto refreshes entire analysis JSON');
// Large-installation regression: simulate all eligible catalog entries, with a large
// discovery history and duplicated native variables, independent of user measurements.
$large=state();$large['queue']=EclModel::discoveryOrder();$large['results']=[];
foreach ($large['queue'] as $pnu) {
    $def=EclModel::lookup($pnu);
    if (!$def||!EclModel::eligible($def)) {$large['results'][$pnu]=['pnu'=>$pnu,'state'=>'metadata_only'];continue;}
    $id=$nextId++;$vid=$nextId++;
    $cfg=EclModel::nativeConfig($def,4,60);
    $objects[$id]=['module'=>EclModel::ADDRESS_MODULE,'parent'=>1000,'connection'=>2000,'ident'=>'ECLDiscovered_'.$pnu.'_'.$id,'config'=>$cfg,'status'=>102,'name'=>$def['label'].' (PNU '.$pnu.')'];
    $objects[$vid]=['parent'=>$id,'ident'=>'Value','value'=>0,'updated'=>time()-1,'type'=>2];
    $sample=['fc'=>4,'probeId'=>$id,'attempt'=>1,'requestOK'=>true,'before'=>0,'after'=>time()-1,'quality'=>'ok','raw'=>0,'value'=>0,'unit'=>$def['unit'],'note'=>'','variableId'=>$vid];
    $large['results'][$pnu]=['pnu'=>$pnu,'state'=>'accepted','timestamp'=>date(DATE_ATOM),'instanceId'=>$id,'variableId'=>$vid,'fc'=>4,'history'=>[$sample,$sample]];
}
$large['cursor']=count($large['queue']);$m->attributes['DiscoveryState']=json_encode($large);
$notice=$m->ExportAnalysisToVariable();
$json=$m->values['AnalysisExport'];$out=json_decode($json,true,512,JSON_THROW_ON_ERROR);
ensure($out['version']==='0.8'&&strlen($json)<900000&&strlen($notice)<250,'full installation respects both limits');
ensure(count($out['discovery']['results'])===828&&count($out['nativeAddresses'])>=652,'all discovered PNUs and native addresses retained');
ensure(count($out['sections']['LiveData']['registers'])>=825,'all unambiguous register rows retained');
ensure(isset($out['discovery']['results'][4007]['lastSample'])&&!isset($out['discovery']['results'][4007]['history']),'complete probe history available separately');
echo 'Large JSON export bytes: '.strlen($json)."\n";
echo "Discovery checks OK\n";
