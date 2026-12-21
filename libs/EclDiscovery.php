<?php
declare(strict_types=1);

/**
 * Explicit, resumable, serial read-only discovery. At most one temporary address
 * and one manual read per timer tick. Never owns pre-existing addresses.
 */
trait EclDiscovery
{
    private const DISCOVERY_STRATEGY = 'independent_fresh_probes_v2';
    private function discoveryState(): array {
        $state=json_decode($this->ReadAttributeString('DiscoveryState'),true);
        return is_array($state)?$state:[];
    }
    private function plannedPNUs(): array {
        $state=$this->discoveryState();
        return !empty($state['queue'])?array_values(array_unique(array_merge($state['queue'],$this->selected()))):$this->selected();
    }
    private function nativeValue(int $instance,array $candidates=[]): int {
        if (!$candidates) foreach (IPS_GetChildrenIDs($instance) as $child)
            if (IPS_VariableExists($child)&&in_array(IPS_GetVariable($child)['VariableType'],[1,2],true)) $candidates[]=$child;
        $native=array_values(array_filter($candidates,static fn($id)=>(IPS_GetObject($id)['ObjectIdent']??'')==='Value'));
        if (count($native)===1) return $native[0];
        return count($native)===0&&count($candidates)===1?$candidates[0]:0;
    }
    private function saveDiscovery(array $state): void {
        $state['updatedAt']=date(DATE_ATOM);
        $state['counts']=array_count_values(array_column($state['results']??[],'state'));
        $this->WriteAttributeString('DiscoveryState',EclModel::json($state));
        $this->SetValue('DiscoveryReport',EclModel::json($state));
        $this->SetValue('DiscoveryProgress',sprintf('%s · %d/%d geprüft · %d übernommen · %d verworfen · %s',
            $state['status']??'idle',count($state['results']??[]),count($state['queue']??[]),
            $state['counts']['accepted']??0,$state['counts']['discarded']??0,
            isset($state['probe'])?'PNU '.$state['probe']['pnu'].(!empty($state['probe']['awaitHeartbeat'])?' (warte auf Referenzfühler)':''):($state['reason']??'')));
    }
    private function discoveryLock(): string {return 'IPSECL_Create_'.$this->InstanceID;}
    private function discoveryContext(): array {
        if (!$this->gatewayOK()||!$this->ReadPropertyBoolean('ConfirmP33015')) throw new RuntimeException('gateway_or_profile_not_confirmed');
        $gateway=$this->gatewayInfo();
        if (!$gateway['active']||$gateway['swapWords']) throw new RuntimeException('gateway_inactive_or_word_order');
        $index=$this->index();$rows=[];
        $pnus=[2060,2061,2062,2063,10201,10203,10204];
        for ($i=0;$i<5;$i++) { $base=6000+$i*50; $pnus[]=$base; $pnus[]=$base+1; }
        foreach ($pnus as $pnu) $rows[$pnu]=$this->source($index[$pnu]??[],EclModel::lookup($pnu),$gateway);
        // An online gateway alone is not proof that the controller is reachable.
        $healthy=false;
        foreach ([10201,10203,10204] as $n) if (($rows[$n]['quality']??'')==='ok') $healthy=true;
        if (!$healthy) throw new RuntimeException('no_fresh_reference_sensor');
        if ($this->identity($rows)['profileState']==='mismatch') throw new RuntimeException('profile_mismatch');
        return [$gateway,$index,$rows];
    }
    public function StartDiscovery(): string {
        if (!IPS_SemaphoreEnter($this->discoveryLock(),1000)) return 'Registeranlage läuft bereits.';
        try {
            [$g]=$this->discoveryContext();
            $s=$this->discoveryState();
            if (($s['status']??'')==='running') return 'Vollscan läuft bereits.';
            if (($s['status']??'')==='paused') {
                if (($s['strategy']??'')!==self::DISCOVERY_STRATEGY) {
                    if (!empty($s['probe'])) return 'Alte Prüfung zuerst zurücksetzen, dann den korrigierten Vollscan starten.';
                    $s['status']='reset';
                }
            }
            if (($s['status']??'')==='paused') {
                if (($s['gatewayId']??0)!==$g['instanceId']||($s['deviceId']??null)!==$g['deviceID'])
                    return 'Gateway/Geräteadresse geändert: alte Prüfung nicht automatisch fortsetzbar.';
                unset($s['reason']);
            } else {
                $s=['status'=>'running','startedAt'=>date(DATE_ATOM),'gatewayId'=>$g['instanceId'],'deviceId'=>$g['deviceID'],
                    'queue'=>EclModel::discoveryOrder(),'cursor'=>0,'results'=>[],'preferredFC'=>$this->ReadPropertyInteger('ReadFunction')===3?3:4,
                    'writeCommands'=>0,'strategy'=>self::DISCOVERY_STRATEGY,'probe'=>null];
            }
            $s['status']='running';$this->saveDiscovery($s);$this->SetTimerInterval('DiscoveryTimer',3000);
            return 'Vollscan gestartet/fortgesetzt. Fortschritt und Ergebnisse stehen unter der Instanz. Keine Regler-Schreibbefehle.';
        } catch(Throwable $e) {return 'Vollscan nicht gestartet: '.$e->getMessage();}
        finally {IPS_SemaphoreLeave($this->discoveryLock());}
    }
    public function PauseDiscovery(): string {
        if (!IPS_SemaphoreEnter($this->discoveryLock(),1000)) return 'Lesevorgang läuft. Bitte erneut versuchen.';
        try {
            $s=$this->discoveryState();
            if (($s['status']??'')==='running') {
                $s['status']='paused';$s['reason']='user_pause';$this->saveDiscovery($s);
            }
            $this->SetTimerInterval('DiscoveryTimer',0);
            return 'Vollscan pausiert. Fortsetzen über denselben Start-Button.';
        } finally {IPS_SemaphoreLeave($this->discoveryLock());}
    }
    public function ResetDiscovery(): string {
        if (!IPS_SemaphoreEnter($this->discoveryLock(),1000)) return 'Lesevorgang läuft. Bitte erneut versuchen.';
        try {
            $s=$this->discoveryState();
            if (($s['status']??'')==='running') return 'Zuerst Vollscan pausieren.';
            // Abandon only the unfinished temporary object; accepted and all pre-existing IDs remain.
            if (!empty($s['probe'])) {
                $p=$s['probe'];
                $deleted=$this->discardProbe($p,$s);
                $s['abandonedProbe']=['id'=>$p['id'],'deleted'=>$deleted,'pnu'=>$p['pnu']];
                $s['probe']=null;
            }
            $s['status']='reset';$s['reason']='user_reset';$this->saveDiscovery($s);
            $this->SetTimerInterval('DiscoveryTimer',0);
            return 'Prüfung zurückgesetzt. Nicht sicher löschbare Testobjekte bleiben geschützt. Über Start erneut prüfen.';
        } catch(Throwable $e) {return 'Reset nicht abgeschlossen. Testobjekt unverändert prüfen.';}
        finally {IPS_SemaphoreLeave($this->discoveryLock());}
    }
    private function completeDiscoveryItem(array &$s,int $pnu,string $status,array $extra=[]): void {
        $s['results'][$pnu]=array_replace(['pnu'=>$pnu,'state'=>$status,'timestamp'=>date(DATE_ATOM)],$extra);
        $s['cursor']++;
        $s['probe']=null;
    }
    private function probeConfig(array $m,int $fc): array {
        return array_replace(EclModel::nativeConfig($m,$fc,60),['Poller'=>0]);
    }
    private function sameProbe(array $p,array $s): bool {
        $id=(int)($p['id']??0);
        if (!$id||!IPS_InstanceExists($id)) return false;
        $i=IPS_GetInstance($id);$o=IPS_GetObject($id);
        if (strtoupper($i['ModuleInfo']['ModuleID']??'')!==EclModel::ADDRESS_MODULE||
            (int)($i['ConnectionID']??0)!==$s['gatewayId']||(int)($o['ParentID']??0)!==$this->InstanceID||
            ($o['ObjectIdent']??'')!==$p['ident']) return false;
        $cfg=json_decode(IPS_GetConfiguration($id),true);
        if (!is_array($cfg)) return false;
        foreach ($p['config'] as $k=>$v) if (!array_key_exists($k,$cfg)||$cfg[$k]!=$v) return false;
        return true;
    }
    private function writeProbeConfig(int $id,array $config): void {
        $cfg=json_decode(IPS_GetConfiguration($id),true);
        if (!is_array($cfg)) throw new RuntimeException('probe_config_missing');
        if (!IPS_SetConfiguration($id,EclModel::json(array_replace($cfg,$config)))||!IPS_ApplyChanges($id))
            throw new RuntimeException('probe_apply_failed');
    }
    private function prepareProbe(array &$s,array $m,array $g,array $existing,?array $previous=null): void {
        $other=$s['preferredFC']===4?3:4;
        // For a non-responsive existing source, try the other FC first.
        if (count($existing)===1 && (int)($existing[0]['config']['ReadFunctionCode']??0)===$s['preferredFC']) $fc=$other;
        else $fc=$s['preferredFC'];
        if ($previous!==null) $fc=$previous['fc'];
        $id=IPS_CreateInstance(EclModel::ADDRESS_MODULE);
        if ($id<=0) throw new RuntimeException('probe_create_failed');
        $p=array_replace($previous??['functionIndex'=>0,'reads'=>0,'validReads'=>0,'history'=>[]],
            ['id'=>$id,'pnu'=>$m['pnu'],'ident'=>'ECLProbe_'.$m['pnu'].'_'.$id,'fc'=>$fc,
                'config'=>$this->probeConfig($m,$fc),'attempt'=>count($previous['history']??[])+1]);
        unset($p['replacePending']);
        $s['probe']=$p;
        // Journal immediately so any interruption leaves a visible record of the temporary ID.
        $this->saveDiscovery($s);
        if (!IPS_SetParent($id,$this->InstanceID)||!IPS_SetIdent($id,$p['ident'])||
            !IPS_SetName($id,'[Prüfung] '.$m['label'].' (PNU '.$m['pnu'].')')||!IPS_SetHidden($id,true))
            throw new RuntimeException('probe_metadata_failed');
        // Set only read configuration on this newly created address before connecting.
        $cfg=json_decode(IPS_GetConfiguration($id),true);
        if (!is_array($cfg)||!IPS_SetConfiguration($id,EclModel::json(array_replace($cfg,$p['config']))))
            throw new RuntimeException('probe_config_missing');
        $old=(int)IPS_GetInstance($id)['ConnectionID'];
        if ($old!==0&&$old!==$g['instanceId']&&!IPS_DisconnectInstance($id)) throw new RuntimeException('probe_disconnect_failed');
        if ((int)IPS_GetInstance($id)['ConnectionID']!==$g['instanceId']&&!IPS_ConnectInstance($id,$g['instanceId']))
            throw new RuntimeException('probe_connect_failed');
        if (!IPS_ApplyChanges($id)||!$this->sameProbe($p,$s)) throw new RuntimeException('probe_config_not_confirmed');
    }
    private function probeRead(array &$p,array $m): array {
        $id=$p['id'];$vid=$this->nativeValue($id);
        // Explicit read success plus a NEW update, not merely a default/cached zero.
        $before=$vid?(int)IPS_GetVariable($vid)['VariableUpdated']:0;
        $started=time();$p['firstRequestAt']=$p['firstRequestAt']??$started;$success=false;
        try {$success=@ModBus_RequestRead($id)===true;} catch(Throwable $ignored) {}
        $vid=$this->nativeValue($id);
        $after=$vid?(int)IPS_GetVariable($vid)['VariableUpdated']:0;
        $sample=['fc'=>$p['fc'],'probeId'=>$id,'attempt'=>$p['attempt']??1,'requestOK'=>$success,'before'=>$before,'after'=>$after,
            'quality'=>'no_fresh_response','raw'=>null,'value'=>null];
        if ($success&&$vid&&$after>$before&&$after>=$started&&(int)IPS_GetInstance($id)['InstanceStatus']===102) {
            $sample=array_replace($sample,EclModel::decode($m,GetValue($vid),$p['config']));
            $sample['variableId']=$vid;
        }
        $p['reads']++;if ($sample['quality']==='ok') $p['validReads']++;
        $p['history'][]=$sample;
        return $sample;
    }
    private function discardProbe(array $p,array $s): bool {
        // Never delete an adapted/moved/referenced/archived object or any existing address.
        if (!$this->sameProbe($p,$s)) return false;
        $id=$p['id'];$children=IPS_GetChildrenIDs($id);
        if (count($children)>1) return false;
        foreach ($children as $child) {
            if (!IPS_VariableExists($child)||IPS_GetChildrenIDs($child)||
                (IPS_GetObject($child)['ObjectIdent']??'')!=='Value') return false;
            $v=IPS_GetVariable($child);
            if (!empty($v['VariableCustomAction'])||!empty($v['VariableCustomProfile'])) return false;
            foreach (IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}') as $archive)
                if (AC_GetLoggingStatus($archive,$child)) return false;
        }
        $targets=array_merge([$id],$children);
        foreach (IPS_GetLinkList() as $link) if (in_array((int)IPS_GetLink($link)['TargetID'],$targets,true)) return false;
        foreach (IPS_GetEventList() as $event) if (in_array((int)(IPS_GetEvent($event)['TriggerVariableID']??0),$targets,true)) return false;
        foreach (IPS_GetInstanceList() as $other)
            if ($other!==$id&&array_intersect($targets,IPS_GetReferenceList($other))) return false;
        foreach ($children as $child) if (!IPS_DeleteVariable($child)) return false;
        return IPS_DeleteInstance($id)&&!IPS_InstanceExists($id);
    }
    // ModBus_Address may suppress VariableUpdated when the returned value stays unchanged.
    // Each validation attempt uses an independent newly created instance/Value variable.
    // Reusing an old Value (including after a change of FC) cannot prove a second response.
    private function replaceProbe(array &$s,array $p,array $next,array $m): void {
        // Persist the replacement intent BEFORE deleting the current temporary probe.
        // On interruption the next tick can safely continue after a confirmed missing ID.
        $p['replacePending']=$next;
        $s['probe']=$p;
        $this->saveDiscovery($s);
    }
    private function retainProbe(array $p,array $s,array $m): void {
        if (!$this->sameProbe($p,$s)) throw new RuntimeException('probe_modified_before_acceptance');
        // Slow parameter/schedule polling, fast only for relevant process signals.
        $live=in_array($m['pnu'],[10201,10203,10204,10205,10210,11201,11254,15253,12260,3995,3996,4006,4007,4010,4013,4201,4202,4211,4212,6006,6007,6008,6010,6012,6014],true);
        $seconds=$live?max(60,$this->pollSeconds($m)):3600;
        $new=EclModel::nativeConfig($m,$p['fc'],$seconds);
        $this->writeProbeConfig($p['id'],$new);
        $expected=array_replace($p,['config'=>$new]);
        if (!$this->sameProbe($expected,$s)) throw new RuntimeException('accepted_config_not_confirmed');
        if (!IPS_SetName($p['id'],$m['label'].' (PNU '.$m['pnu'].')')||!IPS_SetIdent($p['id'],'ECLDiscovered_'.$m['pnu'].'_'.$p['id'])||!IPS_SetHidden($p['id'],false))
            throw new RuntimeException('accepted_metadata_failed');
    }
    public function DiscoveryTick(): void {
        if (!IPS_SemaphoreEnter($this->discoveryLock(),0)) return;
        $s=[];
        try {
            $s=$this->discoveryState();
            if (($s['status']??'')!=='running') {$this->SetTimerInterval('DiscoveryTimer',0);return;}
            [$g,$index,$rows]=$this->discoveryContext();
            if ($s['gatewayId']!==$g['instanceId']||$s['deviceId']!==$g['deviceID']) throw new RuntimeException('gateway_changed');
            // Skip a bounded number of metadata/known items per tick; at most one network read.
            for ($skipped=0;$skipped<25;$skipped++) {
                if ($s['cursor']>=count($s['queue'])) {
                    $s['status']='complete';$s['finishedAt']=date(DATE_ATOM);$this->SetTimerInterval('DiscoveryTimer',0);
                    $this->saveDiscovery($s);$this->ExportAnalysis();return;
                }
                $pnu=$s['queue'][$s['cursor']];$m=EclModel::lookup($pnu);$existing=$index[$pnu]??[];
                if (!$m||!EclModel::eligible($m)) {
                    $this->completeDiscoveryItem($s,$pnu,'metadata_only',['reason'=>$m?'unsafe_or_unsupported_layout':'ambiguous_definition']);continue;
                }
                if (!$this->meterAllowed($pnu,$rows)) {
                    $this->completeDiscoveryItem($s,$pnu,'meter_layout_unconfirmed');continue;
                }
                if ($s['probe']===null) {
                    $source=$this->source($existing,$m,$g);
                    if ($source['quality']==='ok') {
                        $this->completeDiscoveryItem($s,$pnu,'existing_valid',['instanceId'=>$source['instanceId'],'variableId'=>$source['variableId']]);continue;
                    }
                    // S6 remains excluded. Never replace a live but semantically invalid/ambiguous existing source.
                    if ($pnu===10206 || ($existing&&!in_array($source['quality'],['stale_or_manual','instance_inactive'],true))) {
                        $this->completeDiscoveryItem($s,$pnu,'existing_or_sensor_protected',['quality'=>$source['quality']]);continue;
                    }
                    $this->prepareProbe($s,$m,$g,$existing);break;
                }
                $p=$s['probe'];
                if ($p['pnu']!==$pnu) throw new RuntimeException('probe_modified_or_missing');
                if (isset($p['replacePending'])) {
                    // A previous attempt is never reused. If it is protected, do not delete
                    // or create another poller; report it and keep the original object.
                    if (IPS_InstanceExists($p['id'])&&!$this->discardProbe($p,$s)) {
                        $this->completeDiscoveryItem($s,$pnu,'protected_probe',['probeId'=>$p['id'],'history'=>$p['history'],'reason'=>'replacement_not_safe']);break;
                    }
                    $next=$p['replacePending'];
                    $this->prepareProbe($s,$m,$g,$existing,$next);
                    break;
                }
                if (!$this->sameProbe($p,$s)) throw new RuntimeException('probe_modified_or_missing');
                if (!empty($p['awaitHeartbeat'])) {
                    // A fresh independently polled sensor after the attempted reads distinguishes
                    // unsupported registers from a disconnected controller. No extra bus traffic.
                    $heartbeat=max(array_map(static fn($n)=>(($rows[$n]['quality']??'')==='ok')?(int)$rows[$n]['updated']:0,[10201,10203,10204]));
                    if ($heartbeat<=$p['firstRequestAt']) break;
                    $deleted=$this->discardProbe($p,$s);
                    $this->completeDiscoveryItem($s,$pnu,$deleted?'discarded':'protected_probe',['probeId'=>$p['id'],'history'=>$p['history'],'reason'=>'not_validated_two_fresh_reads']);
                    break;
                }
                $sample=$this->probeRead($p,$m);$s['probe']=$p;
                if ($p['validReads']>=2) {
                    // A concurrently created valid source must not cause another permanent duplicate.
                    $current=$this->source($this->index()[$pnu]??[],$m,$g);
                    if ($current['quality']==='ok') {
                        $deleted=$this->discardProbe($p,$s);
                        $this->completeDiscoveryItem($s,$pnu,$deleted?'existing_valid':'protected_probe',['history'=>$p['history'],'probeId'=>$p['id'],'instanceId'=>$current['instanceId']]);
                    } else {
                        $this->retainProbe($p,$s,$m);
                        $this->completeDiscoveryItem($s,$pnu,'accepted',['instanceId'=>$p['id'],'variableId'=>$sample['variableId'],'fc'=>$p['fc'],'history'=>$p['history']]);
                    }
                } elseif ($p['reads']>=2) {
                    if ($p['functionIndex']===0) {
                        // Fallback also starts with a new native variable; an FC03 request
                        // must not be validated on an old FC04 cached value.
                        $next=$p;$next['fc']=$p['fc']===3?4:3;$next['functionIndex']=1;$next['reads']=0;$next['validReads']=0;
                        $this->replaceProbe($s,$p,$next,$m);
                    } else {
                        // If there was no actual fresh reply, wait for an independent fresh sensor
                        // before discarding. Otherwise the controller did respond, but not validly.
                        $fresh=array_filter($p['history'],static fn($h)=>$h['requestOK']&&$h['after']>$h['before']&&$h['quality']!=='no_fresh_response');
                        if (!$fresh) { $p['awaitHeartbeat']=true;$s['probe']=$p; }
                        else {
                            $deleted=$this->discardProbe($p,$s);
                            $this->completeDiscoveryItem($s,$pnu,$deleted?'discarded':'protected_probe',['probeId'=>$p['id'],'history'=>$p['history'],'reason'=>'not_validated_two_fresh_reads']);
                        }
                    }
                } else {
                    // First attempt on this function: replace with independent empty Value
                    // even when the first reply was valid (zero and constants included).
                    $this->replaceProbe($s,$p,$p,$m);
                }
                break;
            }
            $this->saveDiscovery($s);
        } catch(Throwable $e) {
            if ($s) {$s['status']='paused';$s['reason']='discovery_interrupted';$s['detailCode']=in_array($e->getMessage(),['gateway_or_profile_not_confirmed','gateway_inactive_or_word_order','no_fresh_reference_sensor','profile_mismatch','gateway_changed','probe_modified_or_missing'],true)?$e->getMessage():'probe_operation_failed';$this->saveDiscovery($s);}
            $this->SetTimerInterval('DiscoveryTimer',0);
        } finally {IPS_SemaphoreLeave($this->discoveryLock());}
    }
}
