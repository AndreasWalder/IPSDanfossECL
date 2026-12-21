<?php
declare(strict_types=1);

final class EclModel
{
    const ADDRESS_MODULE = '{CB197E50-273D-4535-8C91-BB35273E3CA5}';
    const GATEWAY_MODULE = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
    const STARTER = [2060,2061,2062,2063,1024,1025,2052,2054,10201,10203,10204,10205,10210,15253,11254,15255,12260,4201,4202,4211,4212,3995,3996,4006,4007,4008,4009,4010,4011,4012,4013,4014,4015,4026,4027,4030,4033,4066,4067,4070,4073,6000,6001,6002,6006,6007,6008,6010,6012,6014,8,19,34,35,11175,11177,11178,11180,11181,12190,12191,11500,12500,15017,12054,4220,4221,4222,4223,4224,4225,4226,4227];

    public static function defaultSelection(): array {
        $ids=self::STARTER;
        for ($c=0;$c<2;$c++) for ($d=0;$d<7;$d++) for ($p=0;$p<6;$p++) $ids[]=3110+100*$c+10*$d+$p;
        return array_values(array_unique($ids));
    }
    public static function catalog(): array {
        static $data;
        if ($data === null) $data = json_decode(file_get_contents(__DIR__.'/../config/p33015.json'),true,512,JSON_THROW_ON_ERROR);
        return $data;
    }
    public static function discoveryOrder(): array {
        // Read meter configuration before dependent values, then important live signals.
        $priority=[2060,2061,2062,2063,10201,10204,10203,10205,11254,10210,12260,
            6000,6001,6002,6003,6006,6007,6008,6010,6012,6014,
            3995,3996,4006,4007,4010,4013,11175,11177,11178,11180,11181,12122,12123,12124,12125];
        for ($i=1;$i<5;$i++) { $b=6000+$i*50; array_push($priority,$b,$b+1,$b+2); }
        return array_values(array_unique(array_merge($priority,self::defaultSelection(),array_map('intval',array_keys(self::catalog()['registers'])))));
    }
    public static function lookup(int $pnu): ?array {
        $items=self::catalog()['registers'][$pnu]??[];
        if (count($items)!==1) return null;
        return $items[0];
    }
    public static function eligible(array $m): bool {
        // Ethernet, action commands, opaque converters, reserved/extended meter layout: metadata only.
        if ($m['groupId']===142 || in_array($m['pnu'],[1,1032,1033,2150,2151,5998],true)) return false;
        if ($m['divisor']===null || !in_array($m['type'],['I8','UI8','I16','UI16','UI32'],true)) return false;
        if ($m['pnu']>=6000 && $m['pnu']<6250) {
            $offset=($m['pnu']-6000)%50;
            if ($offset===5 || $offset>=16) return false;
        }
        if ($m['conversion']==='Schedule_Index_Scale') return false;
        if ($m['conversion']!=='' && !in_array($m['conversion'],['ECL_Scale_0_1','ECL_Scale_0_01','string Conversion_ID'],true)) return false;
        if ($m['conversion']==='string Conversion_ID' && !($m['pnu']>=6000 && $m['pnu']<6250)) return false;
        return true;
    }
    public static function nativeConfig(array $m,int $fc,int $interval): array {
        // Native Modbus template datatype IDs: UINT16=2, UINT32=3, INT16=5.
        // ECL UI8/I8 occupy an entire 16-bit register, not a byte selector.
        return ['ByteOrder'=>0,'DataType'=>$m['words']===2?3:($m['type'][0]==='U'?2:5),'EmulateStatus'=>false,'Factor'=>$m['divisor']===1?0.0:1.0/$m['divisor'],'Length'=>0,
            'Poller'=>max(60000,$interval*1000),'ReadAddress'=>$m['address'],'ReadFunctionCode'=>$fc===3?3:4,
            'WriteAddress'=>0,'WriteFunctionCode'=>0];
    }
    public static function decode(array $m,$value,array $config): array {
        $result=['raw'=>null,'value'=>null,'unit'=>$m['unit'],'quality'=>'unknown','note'=>''];
        if (!self::eligible($m)) return array_replace($result,['quality'=>'metadata_only']);
        if (!is_numeric($value)) return array_replace($result,['quality'=>'not_numeric']);
        $expected=$m['words']===2?[3]:[2,5];
        if (!in_array((int)($config['DataType']??-1),$expected,true) || (int)($config['ByteOrder']??-1)!==0)
            return array_replace($result,['quality'=>'datatype_or_byteorder_mismatch']);
        $factor=(float)($config['Factor']??0);
        if (!is_finite($factor) || $factor<0) return array_replace($result,['quality'=>'invalid_factor']);
        $raw=(float)$value/($factor===0.0?1.0:$factor);
        if (!is_finite($raw) || abs($raw-round($raw))>0.01) return array_replace($result,['quality'=>'invalid_raw']);
        $raw=(int)round($raw);
        if ($m['words']===1) {
            if ($raw < -32768 || $raw > 65535) return array_replace($result,['quality'=>'invalid_raw']);
            if ($m['type'][0]==='U' && $raw<0) $raw+=65536;
            if ($m['type'][0]==='I' && $raw>32767) $raw-=65536;
        } elseif ($raw<0 || $raw>4294967295) return array_replace($result,['quality'=>'invalid_raw']);
        $result['raw']=$raw;
        $actual=$raw/$m['divisor'];
        if ($m['unit']==='°C' && $m['divisor']===100 && in_array($raw,[-6400,19200],true)) {
            return array_replace($result,['quality'=>'sensor_invalid','note'=>'ECL Grenz-/Fehlerwert, nicht als Temperatur verwenden']);
        }
        if (in_array($m['pnu'],range(3110,3375),true) && in_array($m['groupId'],[10,35,60],true) && self::clock($raw)===null) return array_replace($result,['quality'=>'invalid_schedule_time']);
        if ($m['pnu']===10206) return array_replace($result,['quality'=>'sensor_unconfirmed','note'=>'S6 nicht als verifizierter Rücklauffühler freigegeben']);
        // Meter XML limits are generic placeholders, not actual ranges for 32-bit counters.
        // P330.15 ECL Tool metadata caps estimated motor positions at 78.13%.
        // Actual ECL snapshots exceed that value. Accept the physical percent
        // display range for these read-only estimates, not the original limit
        // as a control parameter. Keep the original catalog unchanged.
        $motorPosition=in_array($m['pnu'],[3995,3996,3997],true)&&$m['unit']==='%'&&$m['divisor']===100;
        if ($motorPosition) {
            if ($raw<0||$raw>10000) return array_replace($result,['quality'=>'out_of_range']);
            if ($raw>(float)$m['maxRaw']) $result['note']='ECL Tool Kataloggrenze überschritten; geschätzte Position im Anzeige-Bereich 0–100 %, keine physische Rückmeldung';
        } elseif ($m['words']===1 && is_numeric($m['minRaw']) && is_numeric($m['maxRaw']) && ($raw<(float)$m['minRaw'] || $raw>(float)$m['maxRaw']))
            return array_replace($result,['quality'=>'out_of_range']);
        $result['value']=$actual; $result['quality']='ok';
        if ($factor!==0.0 && abs($factor-1.0/$m['divisor'])>1e-8) $result['note']=trim($result['note'].'; Vorhandene Skalierung rückgerechnet; native Einstellung unverändert','; ');
        if ($m['pnu']>=4201 && $m['pnu']<=4204) $result['display']=['Handbetrieb','Zeitprogramm','Komfort','Sparen','Frostschutz'][$raw]??'Unbekannt';
        if ($m['pnu']>=4211 && $m['pnu']<=4214) $result['display']=['Sparen','Vor-Komfort','Komfort','Vor-Sparen'][$raw]??'Unbekannt';
        if (($m['pnu']>=4020&&$m['pnu']<=4035)||($m['pnu']>=4060&&$m['pnu']<=4075)) {
            $result['display']=[0=>'Automatik',1=>'Manuell/Override AUS',2=>'Manuell/Override EIN'][$raw]??'Unbekannter Steuercode';
        }
        if ($m['pnu']>=4000 && $m['pnu']<=4015) {
            $result['display']=[0=>'Ausgang AUS',1=>'Ausgang EIN'][$raw]??'Unbekannter Ausgangscode';
            if (!in_array($raw,[0,1],true)) $result['quality']='unknown_output_code';
        }
        return $result;
    }
    public static function meter(array $rows): array {
        // Do not assign units or evaluate inactive/unknown M-Bus data. Type 4 has a different layout.
        for ($i=0;$i<5;$i++) {
            $base=6000+$i*50;
            $typ=$rows[$base+1]??[];
            $addr=$rows[$base]??[];
            $valid=($typ['quality']??'')==='ok' && ($addr['quality']??'')==='ok' && $addr['value']>=0 && $addr['value']<255 && in_array((int)$typ['value'],[0,1,2,3],true);
            foreach ([6,7,8,10,12,14] as $n) {
                if (!isset($rows[$base+$n])) continue;
                $r=&$rows[$base+$n];
                if (!$valid && ($r['quality']??'')==='ok') {
                    $r['quality']='meter_layout_unconfirmed'; $r['value']=null; $r['note']='M-Bus Adresse und Typ 0–3 erforderlich; Typ 4 abweichend';
                } elseif ($valid && $n===14 && in_array((int)$typ['value'],[1,3],true) && $r['quality']==='ok') {
                    $r['unit']='MWh'; $r['note']='Große Energieeinheit laut M-Bus Datensatztyp';
                }
                unset($r);
            }
        }
        return $rows;
    }
    public static function clock(int $n): ?string {
        if ($n<0 || $n>2400 || $n%100>=60 || ($n>=2400 && $n!==2400)) return null;
        return sprintf('%02d:%02d',intdiv($n,100),$n%100);
    }
    public static function schedule(array $rows): array {
        $result=[];
        for ($c=1;$c<=3;$c++) for ($d=0;$d<7;$d++) for ($p=0;$p<3;$p++) {
            $n=3110+100*($c-1)+10*$d+2*$p;
            $a=$rows[$n]??[]; $b=$rows[$n+1]??[];
            $s=($a['quality']??'')==='ok'?self::clock((int)$a['value']):null;
            $e=($b['quality']??'')==='ok'?self::clock((int)$b['value']):null;
            $result[$c][$d][]=['period'=>$p+1,'start'=>$s,'end'=>$e,'state'=>$s===null||$e===null?'unknown':($s===$e?'inactive':($s<$e?'active':'check_order'))];
        }
        return $result;
    }
    public static function alarms(array $rows): array {
        $active=[];$known=0;
        foreach ([1025=>1,1024=>17] as $pnu=>$start) {
            $r=$rows[$pnu]??[];
            if (($r['quality']??'')!=='ok') continue;
            $known++;
            for ($b=0;$b<16;$b++) if (((int)$r['raw']>>$b)&1) $active[]=$start+$b;
        }
        return ['state'=>$known===2?($active?'active':'none'):($active?'active_partial':'unknown_or_partial'),
            'activeAlarmIds'=>$active,'knownWords'=>$known,'sensorMonitorValidMask'=>($rows[2052]['quality']??'')==='ok'?$rows[2052]['raw']:null,
            'sensorMonitorErrorMask'=>($rows[2054]['quality']??'')==='ok'?$rows[2054]['raw']:null,
            'note'=>'Alarmbedeutung applikationsspezifisch; keine Quittierung.'];
    }
    public static function limiter(array $rows): array {
        $result=[];
        foreach ([1=>4220,2=>4224,3=>4228,4=>4232] as $c=>$base) for ($i=0;$i<4;$i++) {
            $row=$rows[$base+$i]??[];
            if (($row['quality']??'')!=='ok') continue;
            $word=(int)$row['raw']; $flags=[];
            for ($bit=0;$bit<8;$bit++) {$flags[]=['index'=>$i*8+$bit,'code'=>($word>>($bit*2))&3];}
            $result[$c][]=['pnu'=>$base+$i,'raw'=>$word,'flags'=>$flags];
        }
        return $result;
    }
    public static function json($value): string {return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);}
}
