<?php
declare(strict_types=1);
require_once __DIR__.'/../libs/EclModel.php';

class IPSDanfossECL extends IPSModuleStrict
{
    public function Create(): void {
        parent::Create();
        $this->RegisterPropertyInteger('GatewayID',0);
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
        $this->RegisterTimer('ScanTimer',0,'IPSECL_Scan($_IPS["TARGET"]);');
    }
    public function ApplyChanges(): void {
        parent::ApplyChanges();
        $this->SetTimerInterval('ScanTimer',0);
        $ok=$this->gatewayOK();
        $this->SetStatus($ok?102:104);
        $this->SetValue('Catalog',EclModel::json(EclModel::catalog()));
        if (!$ok) {$this->SetValue('Status','Bitte vorhandenes Danfoss ModBus Gateway auswählen.');return;}
        if ($this->ReadPropertyBoolean('Monitor')) $this->SetTimerInterval('ScanTimer',max(30,min(3600,$this->ReadPropertyInteger('Interval')))*1000);
        if (IPS_GetKernelRunlevel()===KR_READY) $this->Scan();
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
        if (count($rows)!==1 || count($rows[0]['variableIds'])!==1) return array_replace($row,['quality'=>'ambiguous_source']);
        $s=$rows[0];$c=$s['config'];$id=$s['variableIds'][0];
        $meta=IPS_GetVariable($id);$updated=(int)$meta['VariableUpdated'];
        $row=array_replace($row,['instanceId'=>$s['instanceId'],'variableId'=>$id,'updated'=>$updated,'ageSeconds'=>max(0,time()-$updated),
            'configuredFactor'=>$c['Factor']??null,'expectedDivisor'=>$m['divisor'],'nativeName'=>$s['name'],'nativeWriteEnabled'=>(int)($c['WriteFunctionCode']??0)!==0]);
        if ($s['status']!==102 || !($gateway['active']??false)) return array_replace($row,['quality'=>'instance_inactive']);
        if ($m['words']===2 && ($gateway['swapWords']??true)) return array_replace($row,['quality'=>'word_order_mismatch']);
        $poller=(int)($c['Poller']??0);
        // Poller 0 is manual-only; never treat cached historic values as current.
        if ($poller<=0 || $updated<=0 || time()-$updated>max(180,(int)ceil($poller/1000)*3+30))
            return array_replace($row,['quality'=>'stale_or_manual']);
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
        $result=[];
        foreach ($this->selected() as $pnu) {
            $m=EclModel::lookup($pnu);
            if ($m===null) {$result[]=['pnu'=>$pnu,'state'=>'unknown_or_ambiguous_metadata'];continue;}
            $state='ready';
            if (!EclModel::eligible($m)) $state='metadata_only';
            elseif (isset($index[$pnu])) $state=count($index[$pnu])===1?'existing':'duplicate_existing';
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
        try {
            $index=$this->index();$gateway=$this->gatewayInfo();$rows=[];$unmapped=[];
            $wanted=array_unique(array_merge(array_keys($index),$this->selected(),EclModel::STARTER,[36,2099]));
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
            $report=['version'=>'0.1','timestamp'=>date(DATE_ATOM),'gateway'=>$gateway,'identity'=>$identity,'catalog'=>['groups'=>56,'entries'=>831,'uniquePNUs'=>828],'counts'=>$counts,
                'registers'=>$rows,'unmappedExisting'=>$unmapped,'writeCommands'=>0,'note'=>'Reglerausgang ist kein Pumpenlaufnachweis. S6 wird nicht als FBH-Rücklauf verwendet.'];
            $this->SetValue('LiveData',EclModel::json($report));
            $this->SetValue('DeviceInfo',EclModel::json($identity));
            $this->SetValue('RegisterPlan',EclModel::json($plan));
            $this->SetValue('Schedules',EclModel::json(EclModel::schedule($rows)));
            $this->SetValue('Limiter',EclModel::json(EclModel::limiter($rows)));
            $this->SetValue('PlantSignals',EclModel::json($this->plantSignals($rows,$identity)));
            $this->SetValue('Alarms',EclModel::json(EclModel::alarms($rows)));
            $this->SetValue('Dashboard',$this->render($report,$plan));
            $this->SetValue('Status',sprintf('%d Native Adressen · %d valide Messwerte · %s · nur lesend',count($index),$counts['ok']??0,$identity['profileState']));
        } catch(Throwable $e) {$this->SetValue('RegisterPlan','[]');$this->SetValue('PlantSignals','{}');$this->SetValue('Status','Scan-Fehler: '.$e->getMessage());}
    }
    public function Preview(): string {
        $this->Scan();return GetValue($this->GetIDForIdent('RegisterPlan'));
    }
    public function CreateSelected(): string {
        if (!$this->gatewayOK()||!$this->ReadPropertyBoolean('ConfirmP33015')) return 'Zuerst Gateway und Applikation P330.15 bestätigen.';
        if (!IPS_SemaphoreEnter('IPSECL_Create_'.$this->InstanceID,1000)) return 'Registeranlage läuft bereits.';
        try {
            $this->Scan();$plan=json_decode(GetValue($this->GetIDForIdent('RegisterPlan')),true);
            if (!is_array($plan)) return 'Keine Vorschau verfügbar.';
            $g=$this->gatewayInfo();
            if (!$g['active']||!empty($g['swapWords'])) return 'Gateway nicht aktiv oder Wortreihenfolge nicht Standard; keine Anlage.';
            $done=[];$errors=[];$count=0;
            foreach ($plan as $entry) {
                if ($entry['state']!=='ready'||$count>=12) continue;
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
        foreach (['outside'=>10201,'s3'=>10203,'s4'=>10204,'s5'=>10205,'s5target'=>15255,'s6'=>10206,'s10'=>10210,'s3target'=>15253,'s4target'=>11254,'s10target'=>12260,'meterFlow'=>6008,'meterPower'=>6010,'meterEnergy'=>6014] as $signal=>$pnu) {
            $r=$rows[$pnu]??[];
            $signals[$signal]=['pnu'=>$pnu,'variableId'=>$r['variableId']??null,'value'=>($r['quality']??'')==='ok'?$r['value']:null,'quality'=>$r['quality']??'missing','unit'=>$r['unit']??null,'updated'=>$r['updated']??null];
        }
        // Documented generic P330 connections; not proven against the actual installation. No flow claim.
        $pumps=[];
        foreach (['P1'=>4006,'P2'=>4007,'P5'=>4010,'P8'=>4013] as $name=>$pnu) {
            $r=$rows[$pnu]??[];
            $pumps[$name]=['candidatePnu'=>$pnu,'variableId'=>$r['variableId']??null,'outputValue'=>($r['quality']??'')==='ok'?$r['value']:null,'quality'=>$r['quality']??'missing','assignment'=>'candidate_verify_wiring','physicalFlow'=>null,'rotationDirection'=>null];
        }
        return ['timestamp'=>date(DATE_ATOM),'profileState'=>$identity['profileState'],'signals'=>$signals,'pumpCandidates'=>$pumps];
    }
    private function render(array $report,array $plan): string {
        $esc=static function($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');};
        $h='<div style="font:14px system-ui;color:inherit;padding:12px"><h2>Danfoss ECL Comfort 310</h2>';
        $h.='<p>Profil P330.15 · Nur lesend · '. $esc($report['identity']['profileState']).' · '.$esc($report['timestamp']).'</p>';
        $h.='<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:8px">';
        foreach ([10201,10203,10204,10205,10210,11254,12260,6008,6010,6014] as $n) {
            $r=$report['registers'][$n]??[];$ok=($r['quality']??'')==='ok';
            $h.='<div style="border:1px solid #87909a88;border-radius:8px;padding:12px"><div style="font-size:12px;opacity:.8">'.$esc($r['label']??$n).'</div><strong style="font-size:21px">'.($ok?$esc(number_format((float)$r['value'],1,',','.').' '.$r['unit']):'—').'</strong><div style="font-size:11px;opacity:.8">'.$esc($r['quality']??'missing').'</div></div>';
        }
        $h.='</div><p>S6 nicht als FBH-Rücklauf verwenden. Relaisstatus ist kein Nachweis für Wasserfluss oder Pumpendrehung.</p>';
        $h.='<h3>Vorhandene Quellen / Register</h3><div style="overflow:auto"><table style="width:100%;border-collapse:collapse"><tr><th align="left">PNU · Parameter</th><th align="left">Wert</th><th align="left">Qualität</th><th align="left">Variable</th></tr>';
        foreach ($report['registers'] as $r) {
            $v=$r['quality']==='ok'?($r['display']??(string)$r['value'].' '.$r['unit']):'—';
            $h.='<tr><td style="padding:5px;border-bottom:1px solid #8883">'.$esc($r['pnu'].' · '.$r['label']).'</td><td>'.$esc($v).'</td><td>'.$esc($r['quality']).'</td><td>'.$esc($r['variableId']??'—').'</td></tr>';
        }
        $ready=count(array_filter($plan,static function($x){return $x['state']==='ready';}));
        return $h.'</table></div><p>Weitere anlegbare Register in der Auswahl: '.$ready.'. Vollständiger Katalog und Plan als JSON.</p></div>';
    }
}
