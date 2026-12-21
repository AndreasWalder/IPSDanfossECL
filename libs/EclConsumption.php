<?php
declare(strict_types=1);

/** Arithmetic for raw, already scaled, cumulative kWh readings. */
final class EclConsumptionModel
{
    public static function boundaries(int $now,string $timezone): array
    {
        $local=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($timezone));
        $today=$local->setTime(0,0,0);
        return ['yesterday'=>$today->modify('-1 day')->getTimestamp(),'today'=>$today->getTimestamp(),'now'=>$now];
    }
    public static function sample(array $row): ?array
    {
        if (!isset($row['TimeStamp'],$row['Value'])||!is_numeric($row['TimeStamp'])||!is_numeric($row['Value'])) return null;
        $t=(float)$row['TimeStamp'];$v=(float)$row['Value'];
        if (!is_finite($t)||floor($t)!==$t||$t<=0||!is_finite($v)||$v<0||$v>429496729.5) return null;
        return ['TimeStamp'=>(int)$t,'Value'=>$v];
    }
    public static function anchor(array $records,int $boundary): ?array
    {
        $best=null;
        foreach ($records as $r) {
            $s=self::sample($r);
            if ($s===null) return null;
            if ($s['TimeStamp']<=$boundary&&($best===null||$s['TimeStamp']>$best['TimeStamp'])) $best=$s;
        }
        return $best;
    }
    public static function period(int $start,int $end,?array $first,?array $last,array $history): array
    {
        $r=['start'=>$start,'end'=>$end,'startSample'=>$first,'endSample'=>$last,'valueKWh'=>null,'quality'=>'unknown','note'=>''];
        if ($first===null||$last===null) return array_replace($r,['quality'=>'missing_boundary']);
        $first=self::sample($first);$last=self::sample($last);
        if ($first===null||$last===null||$end<$start||$first['TimeStamp']>$start||$last['TimeStamp']>$end||$last['TimeStamp']<$first['TimeStamp'])
            return array_replace($r,['quality'=>'invalid_boundary']);
        $r['startAgeSeconds']=$start-$first['TimeStamp'];$r['endAgeSeconds']=$end-$last['TimeStamp'];
        // A very old boundary sample cannot distinguish a real zero from a logging outage.
        if ($r['startAgeSeconds']>172800||$r['endAgeSeconds']>172800) return array_replace($r,['quality'=>'boundary_too_old']);
        $points=[$first,$last];
        foreach ($history as $row) {
            $t=$row['TimeStamp']??null;
            if (!is_numeric($t)) return array_replace($r,['quality'=>'invalid_archive_sample']);
            if ($t<=$start||$t>$end) continue;
            $s=self::sample($row);
            if ($s===null) return array_replace($r,['quality'=>'invalid_archive_sample']);
            if ($s['TimeStamp']>$last['TimeStamp']) return array_replace($r,['quality'=>'endpoint_older_than_archive']);
            $points[]=$s;
        }
        usort($points,static fn($a,$b)=>$a['TimeStamp']<=>$b['TimeStamp']);
        $previous=null;
        foreach ($points as $s) {
            if ($previous!==null) {
                if ($s['TimeStamp']===$previous['TimeStamp']&&abs($s['Value']-$previous['Value'])>0.000001)
                    return array_replace($r,['quality'=>'conflicting_archive_samples']);
                if ($s['Value']+0.000001<$previous['Value'])
                    return array_replace($r,['quality'=>'counter_decreased','note'=>'Zählerreset, Überlauf oder ungültiger Messwert; nicht automatisch als Verbrauch schätzen.']);
            }
            $previous=$s;
        }
        $r['valueKWh']=max(0.0,round($last['Value']-$first['Value'],3));
        $r['quality']='ok';
        $r['note']='Differenz der letzten verfügbaren Zählerstände an den Grenzen; kein exakter Mitternachtsmesswert, falls dort keine Messung liegt.';
        return $r;
    }
}

trait EclConsumption
{
    private const ARCHIVE_MODULE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private function consumptionTargets(): array
    {
        $targets=[
            'today'=>['id'=>$this->ReadPropertyInteger('ConsumptionTodayID'),'legacyScript'=>$this->ReadPropertyInteger('ConsumptionTodayScriptID')],
            'yesterday'=>['id'=>$this->ReadPropertyInteger('ConsumptionYesterdayID'),'legacyScript'=>$this->ReadPropertyInteger('ConsumptionYesterdayScriptID')]
        ];
        $counter=$this->ReadPropertyInteger('ConsumptionCounterID');
        if ($targets['today']['id']===$targets['yesterday']['id']||in_array($counter,array_column($targets,'id'),true))
            throw new RuntimeException('consumption_target_collision');
        foreach ($targets as &$target) {
            $id=$target['id'];$script=$target['legacyScript'];
            if ($id<=1||!IPS_VariableExists($id)) throw new RuntimeException('consumption_target_missing');
            $v=IPS_GetVariable($id);
            if ((int)$v['VariableType']!==2||(int)($v['VariableAction']??0)>1||(int)($v['VariableCustomAction']??0)>1)
                throw new RuntimeException('consumption_target_not_passive_float');
            $parent=(int)(IPS_GetObject($id)['ParentID']??0);
            if (IPS_InstanceExists($parent)&&strtoupper((string)IPS_GetInstance($parent)['ModuleInfo']['ModuleID'])===EclModel::ADDRESS_MODULE)
                throw new RuntimeException('consumption_target_is_native_modbus');
            if ($script>1&&IPS_ScriptExists($script)) {
                if ((int)(IPS_GetObject($script)['ParentID']??0)!==$id)
                    throw new RuntimeException('legacy_script_identity_unconfirmed');
                $target['legacyScriptState']='present_verified';
            } elseif ($this->ReadPropertyBoolean('ConsumptionLegacyRetired')) {
                // Missing legacy scripts are allowed ONLY after explicit operator confirmation.
                // Keep the configured ID for audit; never automatically remove scripts/events.
                $target['legacyScriptState']='retired_confirmed';
            } else {
                throw new RuntimeException('legacy_script_identity_unconfirmed');
            }
            // Check every direct legacy script beneath the output, including the selected one.
            $events=[];
            foreach (IPS_GetChildrenIDs($id) as $child) {
                if (IPS_EventExists($child)) $events[]=$child;
                if (IPS_ScriptExists($child)) foreach (IPS_GetChildrenIDs($child) as $e) if (IPS_EventExists($e)) $events[]=$e;
            }
            $target['activeLegacyEvents']=[];
            foreach (array_unique($events) as $e) {
                if ((bool)(IPS_GetEvent($e)['EventActive']??true)) $target['activeLegacyEvents'][]=$e;
            }
            $current=GetValue($id);
            $target['previousValue']=is_numeric($current)&&is_finite((float)$current)?(float)$current:null;
        }
        unset($target);
        return $targets;
    }

    private function consumptionSource(): array
    {
        if (!$this->gatewayOK()||!$this->ReadPropertyBoolean('ConfirmP33015')) throw new RuntimeException('gateway_or_profile_unconfirmed');
        $index=$this->index();
        foreach ([6000,6001,6014] as $n) if (count($index[$n]??[])!==1) throw new RuntimeException('meter_source_missing_or_ambiguous');
        $gateway=$this->gatewayInfo();$rows=[];
        foreach ([6000,6001,6014] as $n) $rows[$n]=$this->source($index[$n],EclModel::lookup($n),$gateway);
        $rows=EclModel::meter($rows);$row=$rows[6014];
        if ((int)($row['variableId']??0)!==$this->ReadPropertyInteger('ConsumptionCounterID')||
            ($row['unit']??'')!=='kWh'||abs((float)($row['configuredFactor']??0)-0.1)>0.00000001||
            !in_array((int)($rows[6001]['value']??-1),[0,2],true))
            throw new RuntimeException('meter_kwh_source_or_scale_unconfirmed');
        $archive=$this->ReadPropertyInteger('ConsumptionArchiveID');
        if ($archive<=1||!IPS_InstanceExists($archive)||strtoupper((string)IPS_GetInstance($archive)['ModuleInfo']['ModuleID'])!==self::ARCHIVE_MODULE||
            !AC_GetLoggingStatus($archive,$row['variableId']))
            throw new RuntimeException('counter_archive_not_logged');
        return [$row,$archive];
    }

    private function consumptionCalculate(): array
    {
        $targets=$this->consumptionTargets();
        [$row,$archive]=$this->consumptionSource();
        $now=time();$timezone=$this->ReadPropertyString('ConsumptionTimezone');
        $b=EclConsumptionModel::boundaries($now,$timezone);$id=$row['variableId'];
        // AC_GetLoggedValues returns newest first. Query exactly one boundary record
        // per calendar day; never average the counter over an hour.
        $y=AC_GetLoggedValues($archive,$id,0,$b['yesterday'],1);
        $t=AC_GetLoggedValues($archive,$id,0,$b['today'],1);
        $history=AC_GetLoggedValues($archive,$id,$b['yesterday'],$now,10000);
        if (!is_array($y)||!is_array($t)||!is_array($history)||count($history)>=10000)
            throw new RuntimeException('archive_read_failed_or_limit');
        $yAnchor=EclConsumptionModel::anchor($y,$b['yesterday']);
        $tAnchor=EclConsumptionModel::anchor($t,$b['today']);
        $live=($row['quality']??'')==='ok'&&isset($row['updated'],$row['value'])?
            EclConsumptionModel::sample(['TimeStamp'=>$row['updated'],'Value'=>$row['value']]):null;
        $periods=[
            'today'=>EclConsumptionModel::period($b['today'],$now,$tAnchor,$live,$history),
            'yesterday'=>EclConsumptionModel::period($b['yesterday'],$b['today'],$yAnchor,$tAnchor,$history)
        ];
        if ($live===null) $periods['today']['quality']='counter_not_fresh';
        return ['at'=>date(DATE_ATOM,$now),'timezone'=>$timezone,'counterId'=>$id,'archiveId'=>$archive,
            'sourceQuality'=>$row['quality'],'counterKWh'=>$live['Value']??null,'targets'=>$targets,'periods'=>$periods,
            'archiveRecords'=>count($history),'mode'=>'preview','writtenIds'=>[]];
    }

    private function consumptionRun(bool $write): string
    {
        if (!IPS_SemaphoreEnter('IPSECL_Consumption_'.$this->InstanceID,1000)) return 'Verbrauchsauswertung läuft bereits.';
        try {
            if ($write&&!$this->ReadPropertyBoolean('ConsumptionEnabled')) {
                $this->SetValue('ConsumptionStatus','Deaktiviert – alte Variablen unverändert');
                $this->SetValue('ConsumptionReport',EclModel::json(['at'=>date(DATE_ATOM),'mode'=>'disabled']));
                return 'Verbrauchsübernahme deaktiviert.';
            }
            $r=$this->consumptionCalculate();
            $blocked=false;
            foreach ($r['targets'] as $target) if ($target['activeLegacyEvents']) $blocked=true;
            if ($write&&!$blocked) {
                $r['mode']='active';
                foreach ($r['periods'] as $key=>$period) {
                    if ($period['quality']!=='ok') continue;
                    $target=$r['targets'][$key]['id'];
                    // Only these explicitly selected passive float variables, never
                    // a native Modbus address, and never RequestAction().
                    try {
                        if (!SetValueFloat($target,(float)$period['valueKWh'])) throw new RuntimeException('write_failed');
                        $r['writtenIds'][]=$target;
                    } catch(Throwable $e) {
                        $r['periods'][$key]['quality']='output_write_failed';
                    }
                }
            } elseif ($write) $r['mode']='blocked_legacy_events';
            $this->SetValue('ConsumptionReport',EclModel::json($r));
            $status=sprintf('Heute: %s · Gestern: %s · %s', 
                $r['periods']['today']['valueKWh']===null?$r['periods']['today']['quality']:$r['periods']['today']['valueKWh'].' kWh',
                $r['periods']['yesterday']['valueKWh']===null?$r['periods']['yesterday']['quality']:$r['periods']['yesterday']['valueKWh'].' kWh',
                $blocked?'Alte Ereignisse aktiv – keine Übernahme':($write?count($r['writtenIds']).' Werte geschrieben':'Vorschau – keine Änderungen'));
            $this->SetValue('ConsumptionStatus',$status);return $status;
        } catch(Throwable $e) {
            // Keep the old calculated variables unchanged when input/identity fails;
            // status is intentionally separate from their numeric values.
            $code=$e->getMessage();
            if (!preg_match('/^[a-z_]+$/D',$code)) $code='consumption_read_or_write_error';
            $this->SetValue('ConsumptionReport',EclModel::json(['at'=>date(DATE_ATOM),'mode'=>'error','quality'=>$code]));
            $this->SetValue('ConsumptionStatus','Verbrauchsauswertung: '.$code.' – Werte prüfen.');
            return 'Verbrauchsauswertung: '.$code.' – Details im JSON.';
        } finally {IPS_SemaphoreLeave('IPSECL_Consumption_'.$this->InstanceID);}
    }

    public function PreviewConsumption(): string {return $this->consumptionRun(false);}
    public function RefreshConsumption(): string {return $this->consumptionRun(true);}
}
