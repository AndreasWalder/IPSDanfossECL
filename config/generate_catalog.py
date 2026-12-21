"""Generate metadata only from a local ECL Tool XML. Never emit Value or Default_val."""
import json, sys, collections
from pathlib import Path
import xml.etree.ElementTree as ET
source=Path(sys.argv[1])
raw=source.read_bytes()
if len(raw)>8_000_000 or b'<!DOCTYPE' in raw.upper() or b'<!ENTITY' in raw.upper():
    raise ValueError('Unsafe XML or too large')
root=ET.fromstring(raw)
groups=[g for g in root if g.tag.split('}')[-1]=='Group']
labels={
 8:'Firmware Build',19:'Bestellnummer (numerischer Teil)',34:'Hardware-Version (Rohcode)',35:'Firmware-Version (Rohcode)',36:'Seriennummer',38:'Modbus Geräteadresse',39:'Modbus Baudrate',
 2060:'Applikation Präfix (Rohcode)',2061:'Applikation Hauptnummer',2062:'Applikation Untertyp',2063:'Applikation Version',2099:'Produktionsdatum (Rohcode)',
 10201:'S1 Außentemperatur',10202:'S2 Speicherfühler (nicht bestätigt)',10203:'S3 Vorlauf Hauptkreis',10204:'S4 Vorlauf Heizkreis',10205:'S5 Rücklauf Hauptkreis, nicht FBH',10206:'S6 Rücklauf Heizkreis (nicht verifiziert)',10210:'S10 Warmwasserspeicher',10213:'ECA A Raumtemperatur',
 11201:'S1 gefilterter Wert Kreis 1',15253:'S3 Führungsregelkreis Vorlauf Soll',11254:'S4 Heizkreis Vorlauf Soll',15255:'S5 Führungsregelkreis Rücklauf Soll/Grenze',11256:'S6 Rücklauf Soll/Grenze',12260:'S10 Warmwasser Soll',
 11500:'Heizkreis Sende T-Soll',12500:'Warmwasserkreis Sende T-Soll',15017:'Führungsregelkreis Bedarfserhöhung',12054:'Warmwasser Zirkulationsregelung',
 11175:'Heizkurve Steigung',11177:'Vorlauf Minimum',11178:'Vorlauf Maximum',11179:'Sommerabschaltung',11180:'Raum Komfort Soll',11181:'Raum Sparen Soll',11182:'Raumeinfluss Maximum',11183:'Raumeinfluss Minimum',11184:'Proportionalband Xp',11185:'Nachstellzeit Tn',11186:'Motor Laufzeit',11187:'Neutralzone',11189:'Minimaler Stellimpuls',
 12190:'Warmwasser Komfort Soll',12191:'Warmwasser Sparen Soll',12122:'Legionellenprogramm Wochentagsmaske',12123:'Legionellenprogramm Start (Rohcode)',12124:'Legionellenprogramm Dauer',12125:'Legionellenprogramm Solltemperatur',
 3995:'Motor 1 Position geschätzt',3996:'Motor 2 Position geschätzt',3997:'Motor 3 Position geschätzt',3998:'Ausgangsbitmaske High',3999:'Ausgangsbitmaske Low',
 5997:'M-Bus Baudrate',5998:'M-Bus Kommando (nur lesen)',5999:'M-Bus Status'
}
for i in range(1,17):labels.setdefault(10200+i,f'S{i} Eingangs-Messwert')
for i in range(6):
 for base,title in [(4000,'Triac'),(4006,'Relais'),(4020,'Triac Handstatus'),(4026,'Relais Handstatus'),(4060,'Triac Override'),(4066,'Relais Override')]:labels[base+i]=f'{title} {i+1}'
for i in range(4):
 labels[4012+i]=f'ECA32 Relais {i+1}'
 labels[4201+i]=f'Kreis {i+1} Betriebsmodus'
 labels[4211+i]=f'Kreis {i+1} Betriebsstatus'
 for w in range(4):labels[4220+4*i+w]=f'Kreis {i+1} Begrenzerwort {w+1}'
for i in range(6):labels[11400+i]=f'Heizkurve Stützpunkt {i+1}'
for i in range(5):
 for off,name in {0:'Adresse',1:'Datensatztyp',2:'Scanintervall',3:'Seriennummer',5:'Reserviert',6:'Vorlauf',7:'Rücklauf',8:'Durchfluss',10:'Leistung',12:'Volumen kumuliert',14:'Energie kumuliert',16:'Datensatzabhängiger Zusatzwert 16',18:'Datensatzabhängiger Zusatzwert 18',20:'Datensatzabhängiger Zusatzwert 20',21:'Datensatzabhängiger Zusatzwert 21',22:'Datensatzabhängiger Zusatzwert 22'}.items():labels[6000+50*i+off]=f'Wärmezähler {i+1} {name}'
catalog=collections.defaultdict(list)
for g in groups:
 group=g.get('Name',''); gid=int(g.get('GroupNo.','0'))
 for p in g:
  if p.tag.split('}')[-1]!='Param':continue
  if not p.get('PNU','').isdigit():continue
  n=int(p.get('PNU')); t=p.get('Type',''); scale=p.get('Scale')
  if not 1<=n<=65535:continue
  item=dict(pnu=n,address=n-1,label=labels.get(n) or p.get('Descrip') or f'{group} · PNU {n}',group=group,groupId=gid,type=t,
   divisor=int(scale) if scale and scale.isdigit() and int(scale)>0 else None,unit=p.get('Unit',''),minRaw=p.get('Min'),maxRaw=p.get('Max'),
   conversion=p.get('Conversion_ID',''),description=p.get('Descrip',''),deviceWritable=p.get('Writable')=='TRUE',
   words=2 if t=='UI32' else 1,source='ECL Tool P330.15')
  catalog[n].append(item)
out={'profile':'P330.15','source':'ECL Tool metadata; no actual values or factory defaults','groupCount':len(groups),'entryCount':sum(map(len,catalog.values())),
     'registers':{str(k):v for k,v in sorted(catalog.items())}}
Path(sys.argv[2]).write_text(json.dumps(out,ensure_ascii=False,indent=2)+'\n')
print(out['groupCount'],out['entryCount'],len(catalog))
