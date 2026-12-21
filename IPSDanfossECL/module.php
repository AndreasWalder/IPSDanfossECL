<?php
declare(strict_types=1);
require_once __DIR__.'/../libs/EclModel.php';
require_once __DIR__.'/../libs/EclDiscovery.php';
require_once __DIR__.'/../libs/EclMigration.php';
require_once __DIR__.'/../libs/EclConsumption.php';
require_once __DIR__.'/../libs/EclDashboard.php';

class IPSDanfossECL extends IPSModuleStrict
{
    private const VERSION = '0.9';
    private const EXPORT_MAX_BYTES = 900000;
    use EclDiscovery;
    use EclMigration;
    use EclConsumption;

    public function Create(): void {
        parent::Create();
        $this->RegisterPropertyInteger('GatewayID',0);
        $this->RegisterPropertyBoolean('ConsumptionEnabled',false);
        $this->RegisterPropertyBoolean('ConsumptionLegacyRetired',false);
        $this->RegisterPropertyInteger('ConsumptionArchiveID',17597);
        $this->RegisterPropertyInteger('ConsumptionCounterID',55983);
        $this->RegisterPropertyInteger('ConsumptionTodayID',59458);
        $this->RegisterPropertyInteger('ConsumptionYesterdayID',12046);
        $this->RegisterPropertyInteger('ConsumptionTodayScriptID',21940);
        $this->RegisterPropertyInteger('ConsumptionYesterdayScriptID',54388);
        $this->RegisterPropertyString('ConsumptionTimezone','Europe/Vienna');
        $this->RegisterPropertyInteger('MigrationSourceRoot',0);
        $this->RegisterPropertyBoolean('MigrationAllowWritable',false);
        $this->RegisterAttributeString('MigrationApproval','{}');
        $this->RegisterAttributeString('MigrationJournalData','[]');
        $this->RegisterPropertyBoolean('Monitor',true);
        $this->RegisterPropertyBoolean('ConfirmP33015',false);
        $this->RegisterPropertyInteger('ReadFunction',4);
        $this->RegisterPropertyInteger('Interval',60);
        $this->RegisterPropertyString('SelectedPNUs',implode(',',EclModel::defaultSelection()));
        $this->RegisterVariableString('Status','Status',[],10);
        $this->RegisterVariableString('Dashboard','Danfoss Live-Übersicht',['PRESENTATION'=>VARIABLE_PRESENTATION_WEB_CONTENT,'HTML_TYPE'=>0,'PADDING'=>false],20);
        $this->RegisterVariableString('LiveData','Messwerte und Quellen (JSON)',[],30);
        $this->RegisterVariableString('RegisterPlan','Registerplan (JSON)',[],40);
        $this->RegisterVariableString('DeviceInfo','Regler und Applikation (JSON)',[],50);
        $this->RegisterVariableString('Schedules','Zeitprogramme (JSON)',[],60);
        $this->RegisterVariableString('Limiter','Begrenzer (JSON)',[],70);
        $this->RegisterVariableString('Catalog','Parameterkatalog (JSON)',[],80);
        $this->RegisterVariableString('Alarms','Alarme und Fühlerüberwachung (JSON)',[],85);
        $this->RegisterVariableString('PlantSignals','Anlagensignale für IPSAdaptiveHeating (JSON)',[],90);
        $this->RegisterVariableString('AnalysisExport','Gesamtanalyse für ChatGPT (JSON)',[],100);
        $this->RegisterVariableString('AnalysisExportStatus','Gesamtanalyse Exportstatus',[],101);
        $this->RegisterAttributeString('DiscoveryState','{}');
        $this->RegisterVariableString('DiscoveryProgress','Vollscan Fortschritt',[],105);
        $this->RegisterVariableString('DiscoveryReport','Vollscan Ergebnisse (JSON)',[],110);
        $this->RegisterVariableString('MigrationPlan','Übernahmeplan (JSON)',[],120);
        $this->RegisterVariableString('MigrationJournal','Übernahmejournal (JSON)',[],125);
        $this->RegisterVariableString('ConsumptionStatus','Fernwärmeverbrauch – Status',[],130);
        $this->RegisterVariableString('ConsumptionReport','Fernwärmeverbrauch (JSON)',[],135);
        $this->RegisterTimer('ConsumptionTimer',0,'IPSECL_RefreshConsumption($_IPS["TARGET"]);');
        $this->RegisterTimer('DiscoveryTimer',0,'IPSECL_DiscoveryTick($_IPS["TARGET"]);');
        $this->RegisterTimer('ScanTimer',0,'IPSECL_Scan($_IPS["TARGET"]);');
    }
    public function ApplyChanges(): void {
        parent::ApplyChanges();
        $this->SetTimerInterval('ScanTimer',0);
        $this->SetTimerInterval('ConsumptionTimer',0);
        $this->SetTimerInterval('DiscoveryTimer',0);
        $discovery=$this->discoveryState();
        if (($discovery['status']??'')==='running') { $discovery['status']='paused'; $discovery['reason']='configuration_or_restart'; $this->saveDiscovery($discovery); }
        $ok=$this->gatewayOK();
        $this->SetStatus($ok?102:104);
        $this->SetValue('Catalog',EclModel::json(EclModel::catalog()));
        if (!$ok) {$this->SetValue('Status','Bitte vorhandenes Danfoss ModBus Gateway auswählen.');return;}
        if ($this->ReadPropertyBoolean('Monitor')) $this->SetTimerInterval('ScanTimer',max(30,min(3600,$this->ReadPropertyInteger('Interval')))*1000);
        if ($this->ReadPropertyBoolean('ConsumptionEnabled')) $this->SetTimerInterval('ConsumptionTimer',60000);
        else {
            $this->SetValue('ConsumptionStatus','Deaktiviert – Vorschau möglich, alte Variablen unverändert');
            $this->SetValue('ConsumptionReport',EclModel::json(['at'=>date(DATE_ATOM),'mode'=>'disabled']));
        }
        if (IPS_GetKernelRunlevel()===KR_READY) {
            $this->Scan();
            if ($this->ReadPropertyBoolean('ConsumptionEnabled')) $this->RefreshConsumption();
        }
    }
    private function gatewayOK(): bool {
        $id=$this->ReadPropertyInteger('GatewayID');
        return $id>0&&IPS_InstanceExists($id)&&strtoupper(IPS_GetInstance($id)['ModuleInfo']['ModuleID'])===EclModel::GATEWAY_MODULE;
    }
    private function index(): array {
        $out=[]; $gateway=$this->ReadPropertyInteger('GatewayID');
        if (!$this->gatewayOK()) return $out;
        foreach (IPS_GetInstanceListByModuleID(EclModel::ADDRESS_MODULE) as $id) {
            $inst=IPS_GetInstance($id);
            if ((int)$inst['ConnectionID']!==$gateway) continue;
            if (str_starts_with((string)(IPS_GetObject($id)['ObjectIdent']??''),'ECLProbe_')) continue;
            $cfg=json_decode(IPS_GetConfiguration($id),true);
            if (!is_array($cfg)||!in_array((int)($cfg['ReadFunctionCode']??0),[3,4],true)) continue;
            $pnu=($cfg['ReadAddress']??-2)+1;
            if ($pnu<1) continue;
            $vars=[];
            foreach (IPS_GetChildrenIDs($id) as $child) if (IPS_VariableExists($child)&&in_array(IPS_GetVariable($child)['VariableType'],[1,2],true)) $vars[]=$child;
            $out[$pnu][]=['instanceId'=>$id,'status'=>$inst['InstanceStatus'],'variableIds'=>$vars,'name'=>IPS_GetName($id),'config'=>$cfg];
        }
        ksort($out,SORT_NUMERIC);return $out;
    }
    private function source(array $rows,array $m,array $gateway): array {
        $row=['pnu'=>$m['pnu'],'address'=>$m['address'],'label'=>$m['label'],'group'=>$m['group'],'unit'=>$m['unit'],'quality'=>'missing','value'=>null,'raw'=>null];
        if (!EclModel::eligible($m)) return array_replace($row,['quality'=>'metadata_only']);
        if (!$rows) return $row;
        $row['candidates']=array_map(static function($x){return ['instanceId'=>$x['instanceId'],'variableIds'=>$x['variableIds'],'name'=>$x['name']];},$rows);
        if (count($rows)!==1) {
            $choices=array_map(fn($candidate)=>$this->source([$candidate],$m,$gateway),$rows);
            $valid=array_values(array_filter($choices,static fn($r)=>$r['quality']==='ok'));
            if (count($valid)===1) return array_replace($valid[0],['candidates'=>$row['candidates'],'note'=>'Einzige gültige Quelle unter mehreren Adressinstanzen']);
            return array_replace($row,['quality'=>'ambiguous_source','candidateQualities'=>array_column($choices,'quality')]);
        }
        $s=$rows[0];$c=$s['config'];$id=$this->nativeValue($s['instanceId'],$s['variableIds']);
        if (!$id) return array_replace($row,['quality'=>'ambiguous_source']);
        $meta=IPS_GetVariable($id);$updated=(int)$meta['VariableUpdated'];
        $row=array_replace($row,['instanceId'=>$s['instanceId'],'variableId'=>$id,'updated'=>$updated,'ageSeconds'=>$updated>0?max(0,time()-$updated):null,
            'additionalVariableIds'=>array_values(array_diff($s['variableIds'],[$id])),'configuredFactor'=>$c['Factor']??null,'expectedDivisor'=>$m['divisor'],'nativeName'=>$s['name'],'nativeWriteEnabled'=>(int)($c['WriteFunctionCode']??0)!==0]);
        if ($s['status']!==102 || !($gateway['active']??false)) return array_replace($row,['quality'=>'instance_inactive']);
        if ($m['words']===2 && ($gateway['swapWords']??true)) return array_replace($row,['quality'=>'word_order_mismatch']);
        $poller=(int)($c['Poller']??0);
        // Poller 0 is manual-only; never treat cached historic values as current.
        if ($poller<=0 || $updated<=0 || time()-$updated>max(180,(int)ceil($poller/1000)*3+30)) {
            $reason=$updated<=0?'never_updated':($poller<=0?'manual_or_disabled_polling':'stale');
            return array_replace($row,['quality'=>'stale_or_manual','reason'=>$reason]);
        }
        try {$decoded=EclModel::decode($m,GetValue($id),$c);}
        catch(Throwable $e) {return array_replace($row,['quality'=>'read_error','note'=>$e->getMessage()]);}
        return array_replace($row,$decoded);
    }
    private function gatewayInfo(): array {
        $id=$this->ReadPropertyInteger('GatewayID');$inst=IPS_GetInstance($id);$cfg=json_decode(IPS_GetConfiguration($id),true);
        return ['instanceId'=>$id,'deviceID'=>$cfg['DeviceID']??null,'swapWords'=>$cfg['SwapWords']??true,'active'=>$inst['InstanceStatus']===102,'name'=>IPS_GetName($id)];
    }
    private function selected(): array {
        $selected=[];
        foreach (preg_split('/[\s,;]+/',trim($this->ReadPropertyString('SelectedPNUs')),-1,PREG_SPLIT_NO_EMPTY) as $token) {
            if (ctype_digit($token) && (int)$token>=1 && (int)$token<=65535) $selected[(int)$token]=(int)$token;
        }
        return array_values($selected);
    }
    private function identity(array $rows): array {
        $read=static function(int $pnu) use($rows): ?int {return ($rows[$pnu]['quality']??'')==='ok'?(int)$rows[$pnu]['raw']:null;};
        $prefix=$read(2060);$number=$read(2061);$sub=$read(2062);$version=$read(2063);$app=null;
        if ($prefix!==null&&$prefix>=65&&$prefix<=90&&$number!==null&&$number>0&&$sub!==null) $app=chr($prefix).$number.'.'.$sub;
        $hardware=$read(34);$fw=$read(35);$production=$read(2099);$code=$read(19);
        return ['model'=>'Danfoss ECL Comfort 310','expectedProfile'=>'P330.15','detectedApplication'=>$app,
            'applicationVersion'=>$version!==null?($version>>8):null,'profileState'=>$app===null?'unverified':($app==='P330.15'?'matched':'mismatch'),
            'firmware'=>$fw!==null?sprintf('%d.%02d',$fw>>8,$fw&255):null,'build'=>$read(8),
            'hardware'=>$hardware!==null&&($hardware>>8)>=65&&($hardware>>8)<=90?chr($hardware>>8).'.'.($hardware&255):null,
            'orderCode'=>$code!==null?sprintf('087H%04d',$code):null,'serialNumber'=>$read(36),
            'production'=>$production!==null&&($production&255)>=1&&($production&255)<=53?['year'=>2000+($production>>8),'week'=>$production&255]:null,
            'haProfiles'=>['A237.1 V04','A266.10 V03','A337.2 V02','A367.1 V01','A367.1 V02','A367.1 V03','A367.1 V04'],
            'haExactProfileAvailable'=>false];
    }
    private function meterAllowed(int $pnu,array $rows): bool {
        if ($pnu<6000||$pnu>=6250) return true;
        $base=6000+50*intdiv($pnu-6000,50);$off=$pnu-$base;
        if ($off<=2) return true;
        $addr=$rows[$base]??[];$typ=$rows[$base+1]??[];
        return ($addr['quality']??'')==='ok'&&($typ['quality']??'')==='ok'&&$addr['value']<255&&in_array((int)$typ['value'],[0,1,2,3],true);
    }
    private function plan(array $index,array $rows,array $identity): array {
        $result=[];$discoveryState=$this->discoveryState();$discoveryResults=$discoveryState['results']??[];
        foreach ($this->plannedPNUs() as $pnu) {
            $m=EclModel::lookup($pnu);
            if ($m===null) {$result[]=['pnu'=>$pnu,'state'=>'unknown_or_ambiguous_metadata'];continue;}
            $state='ready';
            if (!EclModel::eligible($m)) $state='metadata_only';
            elseif (isset($index[$pnu])) $state=count($index[$pnu])===1?'existing':'duplicate_existing';
            elseif (($discoveryState['strategy']??'')===self::DISCOVERY_STRATEGY && isset($discoveryResults[$pnu]) && $discoveryResults[$pnu]['state']==='discarded') $state='discarded_by_discovery';
            elseif (($discoveryState['strategy']??'')===self::DISCOVERY_STRATEGY && ($discoveryResults[$pnu]['state']??'')==='protected_probe') $state='protected_by_discovery';
            elseif ($identity['profileState']==='mismatch') $state='profile_mismatch';
            // Existing observation works even if profile is not live verified; creating needs a human confirmation.
            elseif (!$this->ReadPropertyBoolean('ConfirmP33015')) $state='confirm_profile_first';
            elseif (!$this->meterAllowed($pnu,$rows)) $state='meter_layout_unconfirmed';
            $result[]=['pnu'=>$pnu,'address'=>$m['address'],'label'=>$m['label'],'state'=>$state,'writeEnabled'=>false,
                'config'=>EclModel::eligible($m)?EclModel::nativeConfig($m,$this->ReadPropertyInteger('ReadFunction'),$this->pollSeconds($m)):null];
        }
        return $result;
    }
    private function pollSeconds(array $m): int {
        if ($m['groupId']===140 || $m['groupId']===141 || $m['groupId']===200) return 3600;
        if ($m['deviceWritable']||str_contains($m['group'],'Wochen')) return 300;
        return max(60,min(3600,$this->ReadPropertyInteger('Interval')));
    }
    public function Scan(): void {
        if (!$this->gatewayOK()) return;
        try {$this->scanAndPublish();}
        catch(Throwable $e) {$this->SetValue('RegisterPlan','[]');$this->SetValue('PlantSignals','{}');$this->SetValue('Status','Scan-Fehler: '.$e->getMessage());}
    }
    private function scanAndPublish(): array {
        if (!$this->gatewayOK()) throw new RuntimeException('Gateway nicht ausgewählt oder ungültig');
        $index=$this->index();$gateway=$this->gatewayInfo();$rows=[];$unmapped=[];
        $wanted=array_unique(array_merge(array_keys($index),$this->plannedPNUs(),EclModel::STARTER,[36,2099]));
        foreach ($wanted as $pnu) {
            $m=EclModel::lookup((int)$pnu);
            if ($m===null) {
                if (isset($index[$pnu])) $unmapped[$pnu]=array_map(static function($x){return ['instanceId'=>$x['instanceId'],'variableIds'=>$x['variableIds'],'name'=>$x['name']];},$index[$pnu]);
                continue;
            }
            $rows[$pnu]=$this->source($index[$pnu]??[],$m,$gateway);
        }
        $rows=EclModel::meter($rows);ksort($rows,SORT_NUMERIC);
        $identity=$this->identity($rows);
        if ($identity['profileState']==='mismatch') {
            foreach ($rows as &$row) if ($row['pnu']>3000) {$row['value']=null;$row['quality']='profile_mismatch';}unset($row);
        }
        $plan=$this->plan($index,$rows,$identity);
        $counts=array_count_values(array_column($rows,'quality'));
        $report=['version'=>self::VERSION,'timestamp'=>date(DATE_ATOM),'gateway'=>$gateway,'identity'=>$identity,'catalog'=>['groups'=>56,'entries'=>831,'uniquePNUs'=>828],'counts'=>$counts,
            'registers'=>$rows,'unmappedExisting'=>$unmapped,'writeCommands'=>0,'note'=>'Reglerausgang ist kein Pumpenlaufnachweis. S6 wird nicht als FBH-Rücklauf verwendet.'];
        $sections=['LiveData'=>$report,'DeviceInfo'=>$identity,'RegisterPlan'=>$plan,
            'Schedules'=>EclModel::schedule($rows),'Limiter'=>EclModel::limiter($rows),
            'PlantSignals'=>$this->plantSignals($rows,$identity),'Alarms'=>EclModel::alarms($rows)];
        foreach ($sections as $ident=>$data) $this->SetValue($ident,EclModel::json($data));
        $this->SetValue('Dashboard',EclDashboard::render($report,$plan,json_decode((string)$this->GetValue('ConsumptionReport'),true)?:[]));
        $nativeCount=array_sum(array_map('count',$index));
        $status=sprintf('%d Native Adressen · %d valide Messwerte · %s · nur lesend',$nativeCount,$counts['ok']??0,$identity['profileState']);
        $this->SetValue('Status',$status);
        return ['status'=>$status,'sections'=>$sections];
    }
    // Explicit, local, read-only snapshot. No Modbus request/write, object creation or archive configuration.
    public function ExportAnalysis(): string {
        if (!IPS_SemaphoreEnter('IPSECL_Export_'.$this->InstanceID,1000))
            return EclModel::json(['version'=>self::VERSION,'status'=>'export_busy']);
        try {
            $generated=time();
            // The console output and a Symcon string variable each have a hard size limit.
            // Replace old reports immediately so an error cannot look like a current export.
            $marker=['schema'=>'IPSDanfossECL.AnalysisExport','schemaVersion'=>3,'version'=>self::VERSION,
                'generatedAt'=>date(DATE_ATOM,$generated),'instanceId'=>$this->InstanceID,'status'=>'generating'];
            $this->SetValue('AnalysisExport',EclModel::json($marker));
            $this->SetValue('AnalysisExportStatus','Gesamtanalyse wird erstellt …');
            $configuration=['GatewayID'=>$this->ReadPropertyInteger('GatewayID'),
                'Monitor'=>$this->ReadPropertyBoolean('Monitor'),'Interval'=>$this->ReadPropertyInteger('Interval'),
                'ConfirmP33015'=>$this->ReadPropertyBoolean('ConfirmP33015'),'ReadFunction'=>$this->ReadPropertyInteger('ReadFunction'),
                'SelectedPNUs'=>$this->selected()];
            $snapshot=['status'=>'scan_failed','sections'=>[]];
            $issues=[];
            try {$snapshot=$this->scanAndPublish();} catch(Throwable $e) {$issues[]='live_scan_failed';}
            $native=[];
            try {$native=$this->exportNative();} catch(Throwable $e) {$issues[]='native_inventory_failed';}
            $history=[];
            try {$history=$this->exportArchive($native,$generated);} catch(Throwable $e) {$history=['status'=>'archive_unavailable'];$issues[]='archive_export_failed';}
            $supplemental=[];
            try {$supplemental=$this->exportSupplemental($native);} catch(Throwable $e) {$supplemental=['status'=>'inventory_failed'];$issues[]='supplemental_inventory_failed';}
            $consumption=json_decode((string)$this->GetValue('ConsumptionReport'),true)?:['mode'=>'not_calculated'];
            if (in_array($consumption['mode']??'', ['error','blocked_legacy_events'],true)) $issues[]='consumption_'.$consumption['mode'];
            $plan=$snapshot['sections']['RegisterPlan']??[];
            $result=['schema'=>'IPSDanfossECL.AnalysisExport','schemaVersion'=>3,'version'=>self::VERSION,
                'generatedAt'=>date(DATE_ATOM,$generated),'instanceId'=>$this->InstanceID,
                'status'=>$snapshot['status'],'issues'=>$issues,'configuration'=>$configuration,
                'summary'=>['nativeInstances'=>count($native),'selectedPNUs'=>count($configuration['SelectedPNUs']),
                    'plannedPNUs'=>count($plan),'discoveryCounts'=>$this->discoveryState()['counts']??[],
                    'planCounts'=>array_count_values(array_column($plan,'state')),
                    'qualityCounts'=>$snapshot['sections']['LiveData']['counts']??[]],
                'sections'=>$snapshot['sections'],'nativeAddresses'=>$native,'archive'=>$history,
                'consumption'=>$consumption,
                'supplementalVariables'=>$supplemental,
                'discovery'=>$this->compactDiscovery($this->discoveryState()),
                'catalog'=>$this->compactCatalog(),'privacy'=>['gateway_network_configuration_included'=>false,
                    'credentials_included'=>false,'native_string_values_included'=>false],
                'notes'=>['Modbus values are cached Symcon values, not a new polling request.',
                    'Never-updated variables have null cachedValue; do not infer zero.',
                    'Archive daily values are in the native variable scale and may contain historical invalid sensor values.',
                    'Export does not modify existing addresses, archive, or controller settings. Discovery creates only its own read-only instances.',
                    'Compact export: full catalog, proposed register configurations and complete probe histories remain in the dedicated JSON variables. All native configurations, current cached values, source IDs, schedules and selected archives are retained. Repeated single-source candidate descriptions are omitted.']];
            foreach ($result['sections']['RegisterPlan']??[] as $i=>$entry) unset($result['sections']['RegisterPlan'][$i]['config']);
            foreach ($result['sections']['LiveData']['registers']??[] as $pnu=>$row) {
                if (count($row['candidates']??[])<=1) unset($result['sections']['LiveData']['registers'][$pnu]['candidates']);
                unset($result['sections']['LiveData']['registers'][$pnu]['nativeName']);
            }
            $json=EclModel::json($result);
            if (strlen($json)>self::EXPORT_MAX_BYTES) {
                // Drop only repeated display/source descriptions; source IDs and all data remain.
                foreach ($result['sections']['RegisterPlan']??[] as $i=>$entry)
                    if (isset($result['sections']['LiveData']['registers'][$entry['pnu']??0])) unset($result['sections']['RegisterPlan'][$i]['label']);
                foreach ($result['nativeAddresses'] as $i=>$entry) foreach ($entry['variables'] as $j=>$unused)
                    unset($result['nativeAddresses'][$i]['variables'][$j]['ageSeconds']);
                $result['notes'][]='Repeated register-plan labels and derived variable ages omitted to stay below the string size limit.';
                $json=EclModel::json($result);
            }
            if (strlen($json)>self::EXPORT_MAX_BYTES) {
                $error=array_replace($marker,['status'=>'export_too_large','bytes'=>strlen($json),'limitBytes'=>self::EXPORT_MAX_BYTES,
                    'summary'=>$result['summary'],'help'=>'Bitte die separaten JSON-Variablen Messwerte, Registerplan, Vollscan Ergebnisse und Parameterkatalog kopieren.']);
                $json=EclModel::json($error);
                $this->SetValue('AnalysisExport',$json);
                $this->SetValue('AnalysisExportStatus','Gesamtanalyse zu groß; separate JSON-Variablen verwenden.');
                return $json;
            }
            $this->SetValue('AnalysisExport',$json);
            if ($this->GetValue('AnalysisExport')!==$json) throw new RuntimeException('export_storage_not_confirmed');
            $this->SetValue('AnalysisExportStatus',sprintf('%s · %s · %d Bytes · %d native Adressen',
                date('d.m.Y H:i:s',$generated),$issues?'Teilweise erstellt – Hinweise im JSON':'Erfolgreich erstellt',strlen($json),count($native)));
            return $json;
        } catch(Throwable $e) {
            $error=EclModel::json(['schema'=>'IPSDanfossECL.AnalysisExport','schemaVersion'=>3,'version'=>self::VERSION,
                'generatedAt'=>date(DATE_ATOM),'instanceId'=>$this->InstanceID,'status'=>'export_failed']);
            $this->SetValue('AnalysisExport',$error);
            $this->SetValue('AnalysisExportStatus','Gesamtanalyse nicht erstellt. Bitte erneut versuchen und Symcon-Meldungen prüfen.');
            return $error;
        } finally {IPS_SemaphoreLeave('IPSECL_Export_'.$this->InstanceID);}
    }
    // The configuration form must NEVER echo the entire JSON to its limited output buffer.
    public function ExportAnalysisToVariable(): string {
        $json=$this->ExportAnalysis();
        $result=json_decode($json,true);
        $state=$result['status']??'export_failed';
        if (in_array($state,['export_busy','export_failed','export_too_large','generating'],true)) return 'Gesamtanalyse: '.$state.'. Bitte Exportstatus prüfen.';
        return 'Gesamtanalyse gespeichert ('.strlen($json).' Bytes). Bitte den Wert der Variable „Gesamtanalyse für ChatGPT (JSON)“ kopieren.';
    }
    private function compactCatalog(): array {
        $catalog=EclModel::catalog();
        unset($catalog['registers']);
        $catalog['uniquePNUs']=count(EclModel::catalog()['registers']);
        $catalog['fullDefinitionsIn']='Parameterkatalog (JSON)';
        return $catalog;
    }
    private function compactDiscovery(array $state): array {
        // Preserve every result and final sample; the standalone report preserves every attempt.
        foreach ($state['results']??[] as $pnu=>$row) {
            if (!isset($row['history'])) continue;
            $history=$row['history'];
            $state['results'][$pnu]['attemptCount']=count($history);
            if ($history) $state['results'][$pnu]['lastSample']=array_intersect_key($history[count($history)-1],array_flip(['fc','requestOK','after','quality','raw','value','unit','variableId']));
            unset($state['results'][$pnu]['history']);
        }
        unset($state['queue']);
        $state['fullHistoryIn']='Vollscan Ergebnisse (JSON)';
        return $state;
    }
    private function exportNative(): array {
        if (!$this->gatewayOK()) return [];
        $gateway=$this->ReadPropertyInteger('GatewayID');$native=[];
        foreach (IPS_GetInstanceListByModuleID(EclModel::ADDRESS_MODULE) as $id) {
            $inst=IPS_GetInstance($id);
            if ((int)$inst['ConnectionID']!==$gateway) continue;
            $config=json_decode(IPS_GetConfiguration($id),true);
            // Strict allowlist: never include socket/network configuration, passwords, or arbitrary options.
            $safe=[];
            foreach (['ByteOrder','DataType','EmulateStatus','Factor','Length','Poller','ReadAddress','ReadFunctionCode','WriteAddress','WriteFunctionCode'] as $k) {
                if (isset($config[$k])&&(is_numeric($config[$k])||is_bool($config[$k]))) $safe[$k]=is_bool($config[$k])?$config[$k]:$config[$k]+0;
            }
            $read=(int)($safe['ReadFunctionCode']??0);
            $pnu=in_array($read,[3,4],true)&&isset($safe['ReadAddress'])?(int)$safe['ReadAddress']+1:null;
            $variables=[];
            foreach (IPS_GetChildrenIDs($id) as $child) {
                if (!IPS_VariableExists($child)) continue;
                $meta=IPS_GetVariable($child);$type=(int)$meta['VariableType'];
                $updated=(int)$meta['VariableUpdated'];$changed=(int)$meta['VariableChanged'];
                $value=null;$state=$updated<=0?'never_updated':'cached';
                if ($updated>0&&in_array($type,[0,1,2],true)) {
                    try {
                        $v=GetValue($child);
                        if (is_bool($v)||is_int($v)||(is_float($v)&&is_finite($v))) $value=$v;
                        else $state='invalid_numeric_value';
                    } catch(Throwable $e) {$state='read_error';}
                } elseif (!in_array($type,[0,1,2],true)) $state='string_or_other_not_exported';
                $variables[]=['variableId'=>$child,'type'=>$type,'updated'=>$updated,'changed'=>$changed,
                    'ident'=>(string)(IPS_GetObject($child)['ObjectIdent']??''),'ageSeconds'=>$updated>0?max(0,time()-$updated):null,'state'=>$state,'cachedValue'=>$value];
            }
            $native[]=['instanceId'=>$id,'name'=>IPS_GetName($id),'status'=>(int)$inst['InstanceStatus'],
                'parentId'=>(int)(IPS_GetObject($id)['ParentID']??0),
                'pnu'=>$pnu,'temporaryProbe'=>str_starts_with((string)(IPS_GetObject($id)['ObjectIdent']??''),'ECLProbe_'),'config'=>$safe,'variables'=>$variables];
        }
        usort($native,static function($a,$b){return (($a['pnu']??PHP_INT_MAX)<=>($b['pnu']??PHP_INT_MAX))?:($a['instanceId']<=>$b['instanceId']);});
        return $native;
    }
    private function exportArchive(array $native,int $end): array {
        $start=$end-7*86400;
        $result=['status'=>'ok','start'=>$start,'end'=>$end,'days'=>7,'aggregationLevel'=>1,'maxRecordsPerVariable'=>8,
            'scope'=>'Relevant temperature, setpoint, output and meter sources; only existing logged variables. S6 archives are diagnostic only.',
            'values'=>[]];
        $archives=IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        if (!$archives) return array_replace($result,['status'=>'no_archive']);
        $priority=[10201,10203,10204,10205,10206,10210,11201,11254,11256,15253,15255,12260,
            3995,3996,4006,4007,4010,4013,4201,4202,4211,4212,6006,6007,6008,6010,6012,6014];
        $seen=[];$queried=0;
        foreach ($native as $entry) {
            if (($entry['temporaryProbe']??false)||!in_array($entry['pnu'],$priority,true)) continue;
            foreach ($entry['variables'] as $v) {
                $id=$v['variableId'];
                if (isset($seen[$id])||!in_array($v['type'],[0,1,2],true)) continue;
                $seen[$id]=true;
                $row=['pnu'=>$entry['pnu'],'variableId'=>$id,'nativeConfig'=>$entry['config'],'status'=>'not_logged','archiveId'=>null,'daily'=>[],'hourlyLast48h'=>[],'useForHeatingAnalysis'=>$entry['pnu']!==10206];
                if ($queried>=48) {$row['status']='export_limit';$result['values'][]=$row;continue;}
                $queried++;
                try {
                    foreach ($archives as $archive) {
                        if (!AC_GetLoggingStatus($archive,$id)) continue;
                        $row['archiveId']=$archive;$row['aggregationType']=AC_GetAggregationType($archive,$id);
                        $records=AC_GetAggregatedValues($archive,$id,1,$start,$end,8);
                        if (!is_array($records)) {$row['status']='read_error';break;}
                        foreach ($records as $record) {
                            $clean=[];
                            foreach (['TimeStamp','Avg','Min','Max','MinTime','MaxTime','Duration','Count'] as $key) {
                                if (isset($record[$key])&&is_numeric($record[$key])&&is_finite((float)$record[$key])) $clean[$key]=$record[$key]+0;
                            }
                            if ($clean) $row['daily'][]=$clean;
                        }
                        $row['status']=$row['daily']?'ok':'logged_no_data';
                        // Hourly snapshots around recent temperature excursions, without enabling logging.
                        if (in_array($entry['pnu'],[10201,10203,10204,10205,10210,11201,11254,15253,12260,3995,3996,4006,4007,4010,4013,6008,6010],true)) {
                            try {
                                $hours=AC_GetAggregatedValues($archive,$id,0,$end-48*3600,$end,49);
                                if (is_array($hours)) foreach ($hours as $record) {
                                    $clean=[];
                                    foreach (['TimeStamp','Avg','Min','Max','MinTime','MaxTime','Duration','Count'] as $key)
                                        if (isset($record[$key])&&is_numeric($record[$key])&&is_finite((float)$record[$key])) $clean[$key]=$record[$key]+0;
                                    if ($clean) $row['hourlyLast48h'][]=$clean;
                                }
                            } catch(Throwable $ignored) {}
                        }
                        break;
                    }
                } catch(Throwable $e) {$row['status']='read_error';}
                $result['values'][]=$row;
            }
        }
        return $result;
    }
    public function Preview(): string {
        $this->Scan();return GetValue($this->GetIDForIdent('RegisterPlan'));
    }
    public function CreateSelected(): string {
        if (in_array(($this->discoveryState()['status']??''),['running','paused'],true)) return 'Bitte zuerst den Vollscan abschließen.';
        if (!$this->gatewayOK()||!$this->ReadPropertyBoolean('ConfirmP33015')) return 'Zuerst Gateway und Applikation P330.15 bestätigen.';
        if (!IPS_SemaphoreEnter('IPSECL_Create_'.$this->InstanceID,1000)) return 'Registeranlage läuft bereits.';
        try {
            $this->Scan();$plan=json_decode(GetValue($this->GetIDForIdent('RegisterPlan')),true);
            if (!is_array($plan)) return 'Keine Vorschau verfügbar.';
            $g=$this->gatewayInfo();
            if (!$g['active']||!empty($g['swapWords'])) return 'Gateway nicht aktiv oder Wortreihenfolge nicht Standard; keine Anlage.';
            $done=[];$errors=[];$count=0;
            foreach ($plan as $entry) {
                if ($entry['state']!=='ready'||$count>=12||!in_array($entry['pnu'],$this->selected(),true)) continue;
                if (isset($this->index()[$entry['pnu']])) continue;
                $id=0;$count++;
                try {
                    $id=IPS_CreateInstance(EclModel::ADDRESS_MODULE);
                    IPS_SetName($id,$entry['label'].' (PNU '.$entry['pnu'].')');
                    IPS_SetParent($id,$this->InstanceID);
                    // Explicitly connect to the existing gateway; no changes to gateway or socket.
                    $old=(int)IPS_GetInstance($id)['ConnectionID'];
                    if ($old!==0&&$old!==$g['instanceId']) IPS_DisconnectInstance($id);
                    if ((int)IPS_GetInstance($id)['ConnectionID']!==$g['instanceId']&&!IPS_ConnectInstance($id,$g['instanceId'])) throw new RuntimeException('Gateway konnte nicht verbunden werden');
                    $cfg=json_decode(IPS_GetConfiguration($id),true);
                    if (!is_array($cfg)) throw new RuntimeException('Native Konfiguration fehlt');
                    $cfg=array_replace($cfg,$entry['config']);
                    IPS_SetConfiguration($id,EclModel::json($cfg));
                    if (!IPS_ApplyChanges($id)) throw new RuntimeException('ApplyChanges fehlgeschlagen');
                    // Verify only our new object and its configuration; never change existing ones.
                    $actual=json_decode(IPS_GetConfiguration($id),true);
                    if ((int)($actual['WriteFunctionCode']??-1)!==0 || (int)($actual['ReadAddress']??-1)!==$entry['address']) throw new RuntimeException('Native Konfiguration nicht bestätigt');
                    $done[]=['pnu'=>$entry['pnu'],'instanceId'=>$id];
                } catch(Throwable $e) {
                    // Disable polling and writes on a partially configured NEW object only.
                    if ($id>0&&IPS_InstanceExists($id)) {
                        try {IPS_SetProperty($id,'Poller',0);IPS_SetProperty($id,'WriteFunctionCode',0);IPS_ApplyChanges($id);} catch(Throwable $ignored) {}
                    }
                    $errors[]=['pnu'=>$entry['pnu'],'newInstanceId'=>$id,'message'=>$e->getMessage()];
                    break;
                }
            }
            $this->Scan();
            return EclModel::json(['created'=>$done,'errors'=>$errors,'note'=>'Maximal 12 neue native Leseinstanzen je Aufruf. Vorhandene Instanzen unverändert.']);
        } finally {IPS_SemaphoreLeave('IPSECL_Create_'.$this->InstanceID);}
    }
    private function plantSignals(array $rows,array $identity): array {
        $signals=[];
        foreach (['outside'=>10201,'outsideFiltered'=>11201,'s3'=>10203,'s4'=>10204,'s5'=>10205,'s5target'=>15255,'s6'=>10206,'s10'=>10210,'s3target'=>15253,'s4target'=>11254,'s10target'=>12260,'meterSupply'=>6006,'meterReturn'=>6007,'meterFlow'=>6008,'meterPower'=>6010,'meterVolume'=>6012,'meterEnergy'=>6014,'heatingCurve'=>11175,'heatingFlowMin'=>11177,'heatingFlowMax'=>11178,'heatingMode'=>4201,'heatingStatus'=>4211,'hotWaterMode'=>4202,'hotWaterStatus'=>4212,'m1Position'=>3995,'m2Position'=>3996,'m3Position'=>3997] as $signal=>$pnu) {
            $r=$rows[$pnu]??[];
            $signals[$signal]=['pnu'=>$pnu,'variableId'=>$r['variableId']??null,'value'=>($r['quality']??'')==='ok'?$r['value']:null,'quality'=>$r['quality']??'missing','unit'=>$r['unit']??null,'updated'=>$r['updated']??null];
        }
        foreach (['m1Position','m2Position','m3Position'] as $name) {
            $signals[$name]['meaning']='estimated_position_not_physical_feedback';
        }
        // Documented generic P330 connections; not proven against the actual installation. No flow claim.
        $pumps=[];
        foreach (['P1'=>4006,'P2'=>4007,'P5'=>4010,'P8'=>4013] as $name=>$pnu) {
            $r=$rows[$pnu]??[];
            $pumps[$name]=['candidatePnu'=>$pnu,'variableId'=>$r['variableId']??null,'outputValue'=>($r['quality']??'')==='ok'?$r['value']:null,'quality'=>$r['quality']??'missing','assignment'=>'candidate_verify_wiring','physicalFlow'=>null,'rotationDirection'=>null];
        }
        return ['timestamp'=>date(DATE_ATOM),'profileState'=>$identity['profileState'],'signals'=>$signals,'pumpCandidates'=>$pumps];
    }
    /** All variables in the module branch not already represented by nativeAddresses.
     *  Never duplicate huge JSON payloads or export arbitrary string contents. */
    private function exportSupplemental(array $native): array
    {
        $represented=[];
        foreach ($native as $entry) foreach ($entry['variables'] as $v) $represented[$v['variableId']]=true;
        $ownRefs=['Status'=>'status','Dashboard'=>'Danfoss Live-Übersicht','LiveData'=>'sections.LiveData','RegisterPlan'=>'sections.RegisterPlan',
            'DeviceInfo'=>'sections.DeviceInfo','Schedules'=>'sections.Schedules','Limiter'=>'sections.Limiter','Catalog'=>'catalog (compact)',
            'Alarms'=>'sections.Alarms','PlantSignals'=>'sections.PlantSignals','AnalysisExport'=>'self','AnalysisExportStatus'=>'export status',
            'DiscoveryProgress'=>'discovery','DiscoveryReport'=>'discovery (compact)','MigrationPlan'=>'separate JSON','MigrationJournal'=>'separate JSON',
            'ConsumptionStatus'=>'consumption status','ConsumptionReport'=>'consumption'];
        $todo=IPS_GetChildrenIDs($this->InstanceID);$seen=[];$items=[];$external=[];
        // Include explicitly associated legacy outputs even if the old Leistung
        // folder has not yet been moved into the module.
        try {foreach ($this->consumptionTargets() as $t) {$todo[]=$t['id'];$external[$t['id']]=true;}} catch(Throwable $ignored) {}
        while ($todo&&count($seen)<5000) {
            $id=(int)array_pop($todo);
            if ($id<=0||isset($seen[$id])) continue;
            $seen[$id]=true;
            if (!IPS_ObjectExists($id)) continue;
            $o=IPS_GetObject($id);
            foreach (IPS_GetChildrenIDs($id) as $child) $todo[]=$child;
            if (isset($represented[$id])||!IPS_VariableExists($id)) continue;
            $meta=IPS_GetVariable($id);$type=(int)$meta['VariableType'];$updated=(int)$meta['VariableUpdated'];
            $item=['variableId'=>$id,'parentId'=>(int)($o['ParentID']??0),'name'=>IPS_GetName($id),
                'ident'=>(string)($o['ObjectIdent']??''),'type'=>$type,'updated'=>$updated,'value'=>null,
                'state'=>$updated>0?'cached':'never_updated','source'=>isset($external[$id])?'configured_consumption_target':'module_subtree'];
            if (isset($ownRefs[$item['ident']])&&$item['parentId']===$this->InstanceID) {
                $item['state']='report_reference';$item['includedIn']=$ownRefs[$item['ident']];
            } elseif ($updated>0&&in_array($type,[0,1,2],true)) {
                $value=GetValue($id);
                if (is_bool($value)||is_int($value)||(is_float($value)&&is_finite($value))) $item['value']=$value;
                else $item['state']='invalid_numeric_value';
            } elseif ($type===3) $item['state']='string_not_exported';
            $items[]=$item;
        }
        usort($items,static fn($a,$b)=>$a['variableId']<=>$b['variableId']);
        return ['status'=>$todo?'limit_reached':'ok','nativeVariablesAlreadyIncluded'=>count($represented),'count'=>count($items),'items'=>$items];
    }
}
