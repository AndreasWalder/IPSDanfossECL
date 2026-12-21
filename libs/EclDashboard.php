<?php
declare(strict_types=1);

/** Read-only, grouped operator view; no action controls or script. */
final class EclDashboard
{
    private static function esc($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function quality(string $q): string {
        return ['ok'=>'Gültig','missing'=>'Nicht vorhanden','metadata_only'=>'Nur Katalog','sensor_invalid'=>'Fühler ungültig',
            'sensor_unconfirmed'=>'Fühler nicht bestätigt','stale_or_manual'=>'Alt / manuell','out_of_range'=>'Unplausibel',
            'meter_layout_unconfirmed'=>'Zählertyp ungeklärt','ambiguous_source'=>'Mehrdeutige Quelle','instance_inactive'=>'Instanz inaktiv'][$q]??$q;
    }
    private static function value(array $r): string {
        if (($r['quality']??'')!=='ok') return '—';
        if (isset($r['display'])) return (string)$r['display'];
        $v=$r['value']??null;
        if (!is_numeric($v)) return '—';
        $unit=(string)($r['unit']??'');
        return trim(number_format((float)$v,in_array($unit,['°C','%','kW','m³','L/h'],true)?1:((float)$v===floor((float)$v)?0:2),',','.').' '.$unit);
    }
    public static function render(array $report,array $plan,array $consumption=[]): string
    {
        $e=static fn($v)=>self::esc($v);
        $rows=$report['registers']??[];
        $groups=[
            'Fernwärme & Wärmezähler'=>[6006=>'Primärvorlauf',6007=>'Primärrücklauf',6008=>'Durchfluss',6010=>'Momentanleistung',6014=>'Gesamtenergie',6012=>'Zählervolumen'],
            'Fußbodenheizung'=>[10201=>'Außen S1',11201=>'Außen gefiltert',10204=>'Vorlauf S4',11254=>'Vorlauf Soll',11175=>'Heizkurve',11177=>'Vorlauf Soll min.',11178=>'Vorlauf Soll max.',4201=>'Betriebsart',4211=>'Zeitprogrammstatus',10206=>'Rücklauf S6 (ausgeschlossen)'],
            'Warmwasser & Führungskreis'=>[10210=>'Warmwasser S10',12260=>'Warmwasser Soll',4202=>'Betriebsart Warmwasser',4212=>'Zeitprogrammstatus Warmwasser',10203=>'Vorlauf S3',15253=>'Vorlauf Soll S3',10205=>'Rücklauf S5 (nicht FBH)',15255=>'Rücklauf Soll/Grenze'],
            'Stellglieder & Reglerausgänge'=>[3995=>'M1 geschätzte Position',3996=>'M2 geschätzte Position',3997=>'M3 geschätzte Position',4006=>'P1 Reglerausgang',4007=>'P2 Reglerausgang',4010=>'P5 Ladeausgang',4013=>'P8 Kandidat (ECA32 Relais 2)']
        ];
        $alarms=EclModel::alarms($rows);
        $alarmText=match($alarms['state']) {'none'=>'Keine aktiven Alarmbits','active','active_partial'=>'Alarmbits aktiv: '.implode(', ',$alarms['activeAlarmIds']),default=>'Alarmstatus nicht vollständig'};
        $h='<style>.ecl-ui{font:14px/1.5 system-ui,sans-serif;color:#173246;background:#eef3f6;padding:20px;border-radius:16px}.ecl-ui *{box-sizing:border-box}.ecl-ui h2{margin:0;font-size:26px}.ecl-ui h3{margin:18px 0 10px;font-size:17px}.ecl-ui p{margin:5px 0 12px;color:#526b7a}.ecl-ui .summary{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}.ecl-ui .pill{background:#dce8ee;padding:5px 10px;border-radius:30px;font-weight:650;font-size:12px}.ecl-ui .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}.ecl-ui .card{background:white;border:1px solid #d5e0e6;border-left:4px solid #17836a;border-radius:10px;padding:12px;min-width:0}.ecl-ui .card.bad{border-left-color:#b27420}.ecl-ui .card strong{display:block;font-size:22px;line-height:1.35;overflow-wrap:anywhere}.ecl-ui .card small{color:#607582;display:block;font-size:11px}.ecl-ui details{background:white;border:1px solid #d5e0e6;border-radius:9px;padding:10px 12px;margin:6px 0}.ecl-ui summary{cursor:pointer;font-weight:700}.ecl-ui table{width:100%;border-collapse:collapse;font-size:12px}.ecl-ui td,.ecl-ui th{padding:7px;text-align:left;border-bottom:1px solid #e4eaee;vertical-align:top}.ecl-ui td:first-child{min-width:150px}.ecl-ui .overflow{overflow:auto}.ecl-ui .note{font-size:12px}.ecl-ui .value{font-weight:650;white-space:nowrap}</style>';
        $h.='<section class="ecl-ui"><h2>Danfoss ECL Comfort 310</h2><p>P330.15 · Nur lesend · '.$e($report['timestamp']??'').'</p><div class="summary"><span class="pill">'.$e($report['identity']['profileState']??'unbekannt').'</span><span class="pill">'.(int)($report['counts']['ok']??0).' gültige Parameter</span><span class="pill">'.$e($alarmText).'</span></div>';
        $h.='<h3>Verbrauch heute und gestern</h3><div class="cards">';
        foreach (['today'=>'Heute','yesterday'=>'Gestern'] as $k=>$label) {
            $r=$consumption['periods'][$k]??[];$v=$r['valueKWh']??null;$ok=($r['quality']??'')==='ok'&&is_numeric($v);
            $h.='<div class="card'.($ok?'':' bad').'"><small>'.$label.'</small><strong>'.($ok?$e(number_format((float)$v,2,',','.').' kWh'):'—').'</strong><small>'.$e($consumption['mode']??'Noch keine Vorschau').(isset($consumption['quality'])?' · '.$e($consumption['quality']):'').' · ID '.$e($consumption['targets'][$k]['id']??'—').' · '.$e($consumption['at']??'').'</small></div>';
        }
        $h.='</div>';
        foreach ($groups as $title=>$items) {
            $h.='<h3>'.$e($title).'</h3><div class="cards">';
            foreach ($items as $n=>$label) {
                $r=$rows[$n]??[];$ok=($r['quality']??'')==='ok';
                $h.='<div class="card'.($ok?'':' bad').'"><small>'.$e($label).'</small><strong>'.$e(self::value($r)).'</strong><small>'.$e(self::quality($r['quality']??'missing')).' · PNU '.$n.' · ID '.$e($r['variableId']??'—').(!empty($r['ageSeconds'])?' · '.$e($r['ageSeconds']).' s alt':'').'</small></div>';
            }
            $h.='</div>';
        }
        $h.='<p class="note">Reglerausgänge und geschätzte Ventilpositionen sind keine physische Rückmeldung. S6 wird nicht als FBH-Rücklauf verwendet.</p>';
        $schedules=EclModel::schedule($rows);$days=['Mo','Di','Mi','Do','Fr','Sa','So'];
        $h.='<h3>Zeitprogramme</h3>';
        foreach ($schedules as $c=>$week) {
            $h.='<details'.($c===1?' open':'').'><summary>Kreis '.$c.($c===1?' – Heizkreis':($c===2?' – Warmwasser':'')).'</summary><div class="overflow"><table><tr><th>Tag</th><th>Komfort 1</th><th>Komfort 2</th><th>Komfort 3</th></tr>';
            foreach ($week as $day=>$periods) {
                $h.='<tr><td>'.$days[$day].'</td>';
                foreach ($periods as $p) $h.='<td>'.$e($p['state']==='active'?$p['start'].' – '.$p['end']:($p['state']==='inactive'?'Aus':'Unbekannt / prüfen')).'</td>';
                $h.='</tr>';
            }
            $h.='</table></div></details>';
        }
        // Every register remains discoverable, grouped by source/parameter class.
        $catalog=[];
        foreach ($rows as $r) $catalog[$r['group']??'Weitere Parameter'][]=$r;
        $h.='<h3>Alle Register nach Funktionsgruppe</h3><p>Aufklappen für Details, Variable-ID, Rohwert, Qualität und Bedeutung. Ein Strich ist kein Nullwert.</p>';
        foreach ($catalog as $group=>$items) {
            $ok=count(array_filter($items,static fn($r)=>($r['quality']??'')==='ok'));
            $h.='<details><summary>'.$e($group).' · '.$ok.'/'.count($items).' gültig</summary><div class="overflow"><table><tr><th>Parameter</th><th>Wert</th><th>Qualität</th><th>Variable / Rohwert</th></tr>';
            foreach ($items as $r) {
                $m=EclModel::lookup((int)$r['pnu']);$description=$m['description']??'';
                $h.='<tr><td>'.$e($r['pnu'].' · '.$r['label']).'<br><small>'.$e($description).'</small></td><td class="value">'.$e(self::value($r)).'</td><td>'.$e(self::quality($r['quality'])).'</td><td>'.$e($r['variableId']??'—').' / '.$e($r['raw']??'—').'</td></tr>';
            }
            $h.='</table></div></details>';
        }
        return $h.'</section>';
    }
}
