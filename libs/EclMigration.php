<?php
declare(strict_types=1);

/**
 * Structural takeover only: move entire pre-existing native addresses.
 * No object deletion, recreation, address configuration, value writes or archive migration.
 */
trait EclMigration
{
    private function migrationInBranch(int $object,int $root): bool
    {
        $seen=[];
        while ($object>0 && !isset($seen[$object])) {
            if ($object===$root) return true;
            $seen[$object]=true;
            $object=(int)(IPS_GetObject($object)['ParentID']??0);
        }
        return false;
    }

    private function migrationRecord(int $id): array
    {
        $object=IPS_GetObject($id);
        $instance=IPS_GetInstance($id);
        $config=json_decode(IPS_GetConfiguration($id),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($config)) throw new RuntimeException('Instanzkonfiguration ungültig');
        ksort($config);
        $children=IPS_GetChildrenIDs($id);
        sort($children,SORT_NUMERIC);
        $variables=array_values(array_filter($children,static fn($child)=>IPS_VariableExists($child)));
        return [
            'instanceId'=>$id,'parentId'=>(int)$object['ParentID'],'name'=>(string)IPS_GetName($id),
            'ident'=>(string)($object['ObjectIdent']??''),'gatewayId'=>(int)$instance['ConnectionID'],
            'moduleId'=>strtoupper((string)$instance['ModuleInfo']['ModuleID']),
            'readFunction'=>(int)($config['ReadFunctionCode']??0),'readAddress'=>(int)($config['ReadAddress']??-1),
            'writeFunction'=>(int)($config['WriteFunctionCode']??-1),'writeAddress'=>(int)($config['WriteAddress']??-1),
            'configurationHash'=>hash('sha256',EclModel::json($config)),
            'children'=>$children,'variableIds'=>$variables
        ];
    }

    private function migrationSame(array $current,array $old,int $parent): bool
    {
        // The entire configuration (including writable options) and every child
        // must be unchanged. The parent is the only permitted difference.
        $old['parentId']=$parent;
        return $current===$old;
    }

    private function migrationIdentFree(array $entry,int $parent): bool
    {
        if ($entry['ident']==='') return true;
        foreach (IPS_GetChildrenIDs($parent) as $child) {
            if ($child===$entry['instanceId']) continue;
            if ((IPS_GetObject($child)['ObjectIdent']??'')===$entry['ident']) return false;
        }
        return true;
    }

    private function migrationContext(): array
    {
        if (!$this->gatewayOK()||!$this->ReadPropertyBoolean('ConfirmP33015'))
            throw new RuntimeException('Gateway und Applikation zuerst bestätigen.');
        $discovery=$this->discoveryState();
        if (in_array($discovery['status']??'',['running','paused'],true)||!empty($discovery['probe']))
            throw new RuntimeException('Vollscan zuerst abschließen; keine aktive Testinstanz übernehmen.');
        $root=$this->ReadPropertyInteger('MigrationSourceRoot');
        if ($root<=0||!IPS_ObjectExists($root)||$this->migrationInBranch($root,$this->InstanceID))
            throw new RuntimeException('Bitte den bisherigen Danfoss-Ordner außerhalb der neuen Instanz auswählen.');
        if (IPS_InstanceExists($root)&&strtoupper((string)IPS_GetInstance($root)['ModuleInfo']['ModuleID'])===EclModel::ADDRESS_MODULE)
            throw new RuntimeException('Den Ordner oberhalb der alten Modbus-Adressen auswählen, nicht eine Adresse.');
        return [$root,$this->ReadPropertyInteger('GatewayID'),$this->ReadPropertyBoolean('MigrationAllowWritable')];
    }

    private function migrationBuild(): array
    {
        [$root,$gateway,$allowWritable]=$this->migrationContext();
        $records=[];$duplicates=[];$idents=[];$managed=0;$protected=0;
        foreach (IPS_GetInstanceListByModuleID(EclModel::ADDRESS_MODULE) as $id) {
            if ((int)IPS_GetInstance($id)['ConnectionID']!==$gateway) continue;
            $r=$this->migrationRecord($id);
            if (in_array($r['readFunction'],[3,4],true)&&$r['readAddress']>=0)
                $duplicates[$r['readAddress']][]=$id;
            if (str_starts_with($r['ident'],'ECLProbe_')) {$protected++;continue;}
            if ($this->migrationInBranch($id,$this->InstanceID)) {$managed++;continue;}
            if (!$this->migrationInBranch($id,$root)) continue;
            $records[$id]=$r;
            if ($r['ident']!=='') $idents[$r['ident']][]=$id;
        }
        ksort($records,SORT_NUMERIC);$rows=[];
        foreach ($records as $r) {
            $state='ready';
            $pnu=$r['readAddress']+1;
            if ($this->migrationInBranch($this->InstanceID,$r['instanceId'])) $state='target_is_descendant';
            elseif (!in_array($r['readFunction'],[3,4],true)||$r['readAddress']<0) $state='unsupported_read_function';
            elseif (count($duplicates[$r['readAddress']]??[])!==1) $state='duplicate_address_review';
            elseif ($r['writeFunction']<0) $state='configuration_review';
            elseif ($r['writeFunction']!==0&&!$allowWritable) $state='writable_confirmation_required';
            elseif ($r['ident']!==''&&(count($idents[$r['ident']]??[])!==1||!$this->migrationIdentFree($r,$this->InstanceID))) $state='ident_collision';
            elseif (!$r['variableIds']) $state='missing_variable';
            $rows[]=['pnu'=>$pnu,'state'=>$state,'writeEnabled'=>$r['writeFunction']!==0,'sensorExcluded'=>$pnu===10206,'instance'=>$r];
        }
        return ['gatewayId'=>$gateway,'oldRootId'=>$root,'targetId'=>$this->InstanceID,'includeWritable'=>$allowWritable,
            'alreadyManaged'=>$managed,'protectedProbes'=>$protected,'counts'=>array_count_values(array_column($rows,'state')),
            'items'=>$rows,'note'=>'Nur Verschieben vollständiger Instanzen. IDs, Archivierung, Verknüpfungen, Konfiguration und Schreibmöglichkeiten bleiben unverändert. Keine Löschung.'];
    }

    private function migrationJournal(): array
    {
        $v=json_decode($this->ReadAttributeString('MigrationJournalData'),true);
        return is_array($v)?$v:[];
    }
    private function migrationSaveJournal(array $journal): void
    {
        $this->WriteAttributeString('MigrationJournalData',EclModel::json($journal));
        $this->SetValue('MigrationJournal',EclModel::json($journal));
    }

    public function PreviewMigration(): string
    {
        if (!IPS_SemaphoreEnter($this->discoveryLock(),1000)) return 'Registeranlage läuft bereits.';
        try {
            // Invalidate any previous approval even if rebuilding the plan fails.
            $this->WriteAttributeString('MigrationApproval','{}');
            $plan=$this->migrationBuild();
            $this->SetValue('MigrationPlan',EclModel::json($plan));
            $this->WriteAttributeString('MigrationApproval',EclModel::json(['hash'=>hash('sha256',EclModel::json($plan)),'at'=>time()]));
            return sprintf('%d adressenbereit · %d bereits im Modul · %d zu prüfen. Details: Übernahmeplan (JSON). Gültig für 15 Minuten.',
                $plan['counts']['ready']??0,$plan['alreadyManaged'],count($plan['items'])-($plan['counts']['ready']??0));
        } catch(Throwable $e) {
            $this->SetValue('MigrationPlan',EclModel::json(['error'=>'Übernahmeplan nicht verfügbar']));
            return 'Übernahmeplan nicht erstellt: '.$e->getMessage();
        } finally {IPS_SemaphoreLeave($this->discoveryLock());}
    }

    public function ExecuteMigration(): string
    {
        if (!IPS_SemaphoreEnter($this->discoveryLock(),1000)) return 'Registeranlage läuft bereits.';
        try {
            $plan=$this->migrationBuild();
            $approval=json_decode($this->ReadAttributeString('MigrationApproval'),true);
            if (!is_array($approval)||time()-(int)($approval['at']??0)>900||($approval['hash']??'')!==hash('sha256',EclModel::json($plan)))
                return 'Übernahmeplan fehlt, ist abgelaufen oder hat sich geändert. Erneut Vorschau erstellen und prüfen.';
            $this->WriteAttributeString('MigrationApproval','{}');
            $journal=$this->migrationJournal();$moved=0;$error=false;
            foreach ($plan['items'] as $row) {
                if ($row['state']!=='ready') continue;
                $old=$row['instance'];$id=$old['instanceId'];
                // Persist the original parent before the move, including a crash recovery marker.
                if (count($journal)>=2000) return 'Übernahmejournal voll; keine weiteren Verschiebungen.';
                if (!$this->migrationSame($this->migrationRecord($id),$old,$old['parentId'])||!$this->migrationIdentFree($old,$this->InstanceID)) {
                    $error=true;break;
                }
                $journal[]=['at'=>date(DATE_ATOM),'state'=>'moving','original'=>$old];
                $i=count($journal)-1;
                $this->migrationSaveJournal($journal);
                try {
                    if (!IPS_SetParent($id,$this->InstanceID)||!$this->migrationSame($this->migrationRecord($id),$old,$this->InstanceID))
                        throw new RuntimeException('Verschiebung nicht bestätigt.');
                    $journal[$i]['state']='moved';$moved++;
                } catch(Throwable $e) {
                    // Journal retains both IDs even if a partial operation happened.
                    $journal[$i]['state']='review';
                    $error=true;
                }
                $this->migrationSaveJournal($journal);
                if ($error) break;
            }
            $this->Scan();
            return sprintf('%d Instanzen verschoben. %s Keine Variablen gelöscht, keine Reglerbefehle.', $moved,
                $error?'Abbruch: Übernahmejournal prüfen. Rücknahme möglich.':'Alle freigegebenen Adressen verarbeitet.');
        } catch(Throwable $e) {
            return 'Übernahme abgebrochen. Übernahmejournal prüfen; keine Objekte gelöscht.';
        } finally {IPS_SemaphoreLeave($this->discoveryLock());}
    }

    public function RollbackMigration(): string
    {
        if (!IPS_SemaphoreEnter($this->discoveryLock(),1000)) return 'Registeranlage läuft bereits.';
        try {
            $discovery=$this->discoveryState();
            if (in_array($discovery['status']??'',['running','paused'],true)||!empty($discovery['probe'])) return 'Vollscan zuerst abschließen.';
            $journal=$this->migrationJournal();$count=0;$blocked=0;
            for ($i=count($journal)-1;$i>=0;$i--) {
                if (!in_array($journal[$i]['state']??'',['moving','moved','review','rollback_review'],true)) continue;
                $old=$journal[$i]['original'];$id=$old['instanceId'];$parent=$old['parentId'];
                try {
                    if (!IPS_InstanceExists($id)) throw new RuntimeException('Instanz fehlt');
                    $current=$this->migrationRecord($id);
                    if ($this->migrationSame($current,$old,$parent)) {$journal[$i]['state']='restored';}
                    else {
                        if (!$this->migrationSame($current,$old,$this->InstanceID)||!IPS_ObjectExists($parent)
                          ||$this->migrationInBranch($parent,$id)||!$this->migrationIdentFree($old,$parent))
                            throw new RuntimeException('Objekt oder Zielpfad inzwischen verändert');
                        if (!IPS_SetParent($id,$parent)||!$this->migrationSame($this->migrationRecord($id),$old,$parent))
                            throw new RuntimeException('Rücknahme nicht bestätigt');
                        $journal[$i]['state']='restored';$count++;
                    }
                } catch(Throwable $e) {$journal[$i]['state']='rollback_review';$blocked++;}
                $this->migrationSaveJournal($journal);
            }
            $this->Scan();
            return sprintf('%d Instanzen zurückverschoben, %d manuell zu prüfen. Keine Löschung.', $count,$blocked);
        } finally {IPS_SemaphoreLeave($this->discoveryLock());}
    }
}
