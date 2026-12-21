<?php
declare(strict_types=1);
// Synthetic object tree. The only permitted external mutation is IPS_SetParent.
class IPSModuleStrict {
    public int $InstanceID=1000;
    public array $values=[],$attributes=['DiscoveryState'=>'{}','MigrationApproval'=>'{}','MigrationJournalData'=>'[]'];
    public array $properties=['GatewayID'=>2000,'ConfirmP33015'=>true,'MigrationSourceRoot'=>9000,'MigrationAllowWritable'=>false];
    public function ReadPropertyInteger(string $key): int {return $this->properties[$key];}
    public function ReadPropertyBoolean(string $key): bool {return $this->properties[$key];}
    public function ReadAttributeString(string $key): string {return $this->attributes[$key];}
    public function WriteAttributeString(string $key,string $v): void {$this->attributes[$key]=$v;}
    public function SetValue(string $key,$v): void {$this->values[$key]=$v;}
}
require __DIR__.'/../IPSDanfossECL/module.php';
class MigrationFixture extends IPSDanfossECL {public function Scan(): void {}}
function ensure($c,string $why): void {if (!$c) throw new RuntimeException($why);}
$objects=[1000=>['parent'=>8000,'ident'=>'Ecl','module'=>'{FIXTURE}'],8000=>['parent'=>0,'ident'=>'Settings'],9000=>['parent'=>8000,'ident'=>'Old'],9100=>['parent'=>9000,'ident'=>'Nested'],9200=>['parent'=>8000,'ident'=>'Outside'],2000=>['parent'=>8000,'ident'=>'Gateway','module'=>EclModel::GATEWAY_MODULE,'gateway'=>0]];
function addAddress(int $id,int $parent,int $pnu,int $write=0,string $ident='',int $gateway=2000): void {
    global $objects;
    $objects[$id]=['parent'=>$parent,'ident'=>$ident,'module'=>EclModel::ADDRESS_MODULE,'gateway'=>$gateway,
        'config'=>['ReadFunctionCode'=>4,'ReadAddress'=>$pnu-1,'WriteFunctionCode'=>$write,'WriteAddress'=>$write?$pnu-1:0,'Factor'=>.01]];
    $objects[$id+10000]=['parent'=>$id,'ident'=>'Value','var'=>true,'value'=>37.2,'archive'=>[10,20,30]];
}
addAddress(3001,9100,10204);
addAddress(3002,9000,4201,6,'Mode');
addAddress(3003,9000,10205);
addAddress(3004,1000,10205); // duplicate
addAddress(3005,1000,10201);
addAddress(3006,9000,10206); // move physically without using the measurement
addAddress(3007,9000,11269,0,'ECLProbe_11269');
addAddress(3008,9200,10203); // outside branch
addAddress(3009,9000,10210,0,'Conflict');
$objects[9500]=['parent'=>1000,'ident'=>'Conflict'];
addAddress(3010,9000,6008,0,'OtherGateway',9999);
$objects[9600]=['parent'=>9200,'ident'=>'Link','target'=>13001];
$moves=[];
function IPS_ObjectExists(int $id): bool {global $objects;return isset($objects[$id]);}
function IPS_InstanceExists(int $id): bool {global $objects;return isset($objects[$id]['module']);}
function IPS_VariableExists(int $id): bool {global $objects;return isset($objects[$id]['var']);}
function IPS_GetObject(int $id): array {global $objects;return ['ParentID'=>$objects[$id]['parent'],'ObjectIdent'=>$objects[$id]['ident']];}
function IPS_GetName(int $id): string {return 'Fixture '.$id;}
function IPS_GetInstance(int $id): array {global $objects;return ['ModuleInfo'=>['ModuleID'=>$objects[$id]['module']],'ConnectionID'=>$objects[$id]['gateway']??0,'InstanceStatus'=>102];}
function IPS_GetInstanceListByModuleID(string $id): array {global $objects;return array_keys(array_filter($objects,fn($o)=>($o['module']??'')===$id));}
function IPS_GetChildrenIDs(int $id): array {global $objects;return array_keys(array_filter($objects,fn($o)=>$o['parent']===$id));}
function IPS_GetConfiguration(int $id): string {global $objects;return json_encode($objects[$id]['config']??[]);}
function IPS_SetParent(int $id,int $parent): bool {global $objects,$moves;ensure(!empty($objects[$id]['module']),'only complete instances move');$moves[]=[$id,$parent];$objects[$id]['parent']=$parent;return true;}
function IPS_SemaphoreEnter(string $key,int $timeout): bool {return true;}
function IPS_SemaphoreLeave(string $key): void {}
function IPS_DeleteVariable(...$args): void {throw new RuntimeException('No deletion');}
function IPS_DeleteInstance(...$args): void {throw new RuntimeException('No deletion');}
function IPS_SetConfiguration(...$args): void {throw new RuntimeException('No settings changes');}
function IPS_ApplyChanges(...$args): void {throw new RuntimeException('No apply');}
function SetValue(...$args): void {throw new RuntimeException('No external variable write');}
function RequestAction(...$args): void {throw new RuntimeException('No device action');}

$m=new MigrationFixture();
ensure(str_contains($m->ExecuteMigration(),'Vorschau'),'execution requires plan');
$m->PreviewMigration();$p=json_decode($m->values['MigrationPlan'],true);
ensure($p['counts']['ready']===2&&$p['counts']['writable_confirmation_required']===1,'read-only plus S6 are ready; writable requires approval');
ensure($p['counts']['duplicate_address_review']===1&&$p['counts']['ident_collision']===1&&$p['protectedProbes']===1,'conflicts and probe handled');
ensure(!$moves,'preview has no tree writes');
$objects[3001]['config']['Factor']=.1;
ensure(str_contains($m->ExecuteMigration(),'geändert')&&!$moves,'changed settings invalidate approval');
$objects[3001]['config']['Factor']=.01;
$m->properties['MigrationAllowWritable']=true;$m->PreviewMigration();
ensure(str_contains($m->ExecuteMigration(),'3 Instanzen verschoben'),'approved existing writable address included');
ensure($objects[3001]['parent']===1000&&$objects[3002]['parent']===1000&&$objects[3006]['parent']===1000,'whole instances moved');
ensure($objects[13001]['parent']===3001&&$objects[13001]['archive']===[10,20,30]&&$objects[9600]['target']===13001,'variable IDs, archives and links unchanged');
ensure($objects[3002]['config']['WriteFunctionCode']===6&&$objects[3002]['config']['WriteAddress']===4200,'legacy writable configuration preserved');
ensure($objects[3003]['parent']===9000&&$objects[3007]['parent']===9000&&$objects[3008]['parent']===9200&&$objects[3009]['parent']===9000&&$objects[3010]['parent']===9000,'duplicates, probes, ident conflicts, outside branch/gateway unchanged');
ensure(str_contains($m->ExecuteMigration(),'Vorschau'),'no reuse of approval');
$m->PreviewMigration();$p=json_decode($m->values['MigrationPlan'],true);
ensure(($p['counts']['ready']??0)===0,'idempotent');
$objects[3002]['config']['Factor']=.02;
ensure(str_contains($m->RollbackMigration(),'2 Instanzen zurückverschoben, 1'),'rollback refuses modified address');
ensure($objects[3001]['parent']===9100&&$objects[3006]['parent']===9000&&$objects[3002]['parent']===1000,'original nested parents restored');
$objects[3002]['config']['Factor']=.01;
ensure(str_contains($m->RollbackMigration(),'1 Instanzen zurückverschoben, 0'),'remaining unchanged instance can be restored');
$m->attributes['DiscoveryState']='{"status":"running"}';
ensure(str_contains($m->PreviewMigration(),'Vollscan zuerst'),'discovery lock policy');
echo "Migration checks OK: stable IDs, archives, existing write configuration, plan approval, scope, duplicates, protected probe, rollback\n";
