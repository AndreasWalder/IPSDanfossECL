<?php
declare(strict_types=1);
// Minimal Symcon API doubles: validates the integration/export read path with synthetic data.
class IPSModuleStrict {
    public int $InstanceID=1000;
    public array $values=[];
    public function ReadAttributeString(string $key): string {return '{}';}
    public array $properties=['GatewayID'=>2000,'Monitor'=>true,'Interval'=>60,'ConfirmP33015'=>true,'ReadFunction'=>4,'SelectedPNUs'=>'10204,10206,2060'];
    public function ReadPropertyInteger(string $key): int {return $this->properties[$key]??0;}
    public function ReadPropertyBoolean(string $key): bool {return $this->properties[$key];}
    public function ReadPropertyString(string $key): string {return $this->properties[$key];}
    public function SetValue(string $key,$value): void {if (is_string($value)&&strlen($value)>=1048576) throw new RuntimeException('fixture string limit');$this->values[$key]=$value;}
    public function GetValue(string $key) {return $this->values[$key]??null;}
}
require __DIR__.'/../IPSDanfossECL/module.php';
function ensure($value,string $message): void {if (!$value) throw new RuntimeException($message);}
function IPS_InstanceExists(int $id): bool {return $id===2000;}
function IPS_GetInstance(int $id): array {
    if ($id===2000) return ['ModuleInfo'=>['ModuleID'=>EclModel::GATEWAY_MODULE],'InstanceStatus'=>102];
    return ['ConnectionID'=>2000,'InstanceStatus'=>102];
}
function IPS_GetConfiguration(int $id): string {
    if ($id===2000) return json_encode(['DeviceID'=>1,'SwapWords'=>false,'Password'=>'secret-fixture-not-exportable','Host'=>'fixture-host.invalid']);
    return json_encode(['ByteOrder'=>0,'DataType'=>5,'EmulateStatus'=>false,'Factor'=>0.01,'Length'=>0,'Poller'=>60000,
        'ReadFunctionCode'=>4,'ReadAddress'=>[3001=>10203,3002=>10205,3003=>19998,3004=>2059][$id],
        'WriteAddress'=>0,'WriteFunctionCode'=>0,'Password'=>'secret-fixture-not-exportable']);
}
function IPS_GetInstanceListByModuleID(string $id): array {
    if ($id===EclModel::ADDRESS_MODULE) return [3001,3002,3003,3004];
    if ($id==='{43192F0B-135B-4CE7-A0A7-1475603F3060}') return [9000];
    return [];
}
function IPS_ObjectExists(int $id): bool {return in_array($id,[1000,3001,3002,3003,3004,4001,4002,4003,4004,5001,6001],true);}
function IPS_GetChildrenIDs(int $id): array {return $id===1000?[3001,3002,3003,3004,6001]:($id===3001?[4001,5001]:(in_array($id,[3002,3003,3004],true)?[$id+1000]:[]));}
function IPS_VariableExists(int $id): bool {return in_array($id,[4001,4002,4003,4004,5001,6001],true);}
function IPS_GetVariable(int $id): array {return ['VariableType'=>$id===5001?3:2,'VariableUpdated'=>in_array($id,[4002,4004],true)?0:time()-5,'VariableChanged'=>time()-8];}
function IPS_GetObject(int $id): array {return ['ObjectIdent'=>$id===4001?'Value':''];}
function IPS_GetName(int $id): string {return 'Fixture '.$id;}
function GetValue(int $id) {
    if ($id===4001) return 41.6;
    if ($id===5001) return 'secret-fixture-not-exportable';
    return 0.0;
}
function IPS_SemaphoreEnter(string $key,int $timeout): bool {return true;}
function IPS_SemaphoreLeave(string $key): void {}
function AC_GetLoggingStatus(int $archive,int $id): bool {return $id===4001;}
function AC_GetAggregationType(int $archive,int $id): int {return 0;}
function AC_GetAggregatedValues(int $archive,int $id,int $level,int $start,int $end,int $limit): array {
    ensure(($level===1&&$limit===8&&$end-$start===7*86400)||($level===0&&$limit===49&&$end-$start===48*3600),'bounded archive');
    return [['TimeStamp'=>$start,'Avg'=>41.6,'Min'=>40,'Max'=>43,'Count'=>12,'Secret'=>'secret-fixture-not-exportable']];
}
$m=new IPSDanfossECL();
$json=$m->ExportAnalysis();$out=json_decode($json,true,512,JSON_THROW_ON_ERROR);
ensure($m->values['AnalysisExport']===$json,'stored output matches return');
ensure($out['version']==='0.8'&&$out['schemaVersion']===3,'export schema');
ensure(count($out['nativeAddresses'])===4,'all native sources included');
ensure($out['sections']['LiveData']['registers'][10204]['value']===41.6,'fresh source');
ensure($out['sections']['LiveData']['registers'][10206]['reason']==='never_updated','never read sensor flag');
ensure($out['sections']['LiveData']['registers'][10206]['value']===null,'unread value not zero');
ensure($out['nativeAddresses'][2]['variables'][0]['cachedValue']===null,'unread native value not zero');
ensure(isset($out['sections']['LiveData']['unmappedExisting'][19999]),'unmapped register retained');
ensure($out['catalog']['uniquePNUs']===828&&!isset($out['catalog']['registers']),'catalog reference, no duplicate full catalog');
ensure($out['supplementalVariables']['count']===1&&$out['supplementalVariables']['items'][0]['variableId']===6001,'supplemental module variable');
ensure($out['summary']['nativeInstances']===4&&$out['summary']['selectedPNUs']===3,'summary counts');
ensure(!str_contains($json,'secret-fixture-not-exportable')&&!str_contains($json,'fixture-host.invalid'),'no credentials, socket IP or string values');
ensure($out['archive']['values'][0]['status']==='ok'&&$out['archive']['values'][0]['daily'][0]['Avg']===41.6,'daily archive from existing log');
ensure($out['archive']['values'][0]['hourlyLast48h'][0]['Avg']===41.6,'hourly archive');
ensure($out['archive']['values'][1]['status']==='not_logged'&&!$out['archive']['values'][1]['useForHeatingAnalysis'],'unlogged S6 excluded');
ensure($out['nativeAddresses'][0]['pnu']===2060,'sorted native list');
$m->properties['GatewayID']=0;
$bad=json_decode($m->ExportAnalysis(),true,512,JSON_THROW_ON_ERROR);
ensure(in_array('live_scan_failed',$bad['issues'],true)&&$bad['sections']===[],'invalid gateway never returns previous scan');
ensure($bad['nativeAddresses']===[],'invalid gateway no previous sources');
$m->properties['GatewayID']=2000;
$notice=$m->ExportAnalysisToVariable();
ensure(strlen($notice)<250&&str_contains($notice,'gespeichert'),'form returns short status, not JSON');
ensure(json_decode($m->values['AnalysisExport'],true)['version']==='0.8','fresh JSON stored');
ensure(str_contains($m->values['AnalysisExportStatus'],'Erfolgreich'),'visible status');
echo "Export checks OK\n";
