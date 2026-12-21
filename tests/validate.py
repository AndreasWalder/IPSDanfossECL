from pathlib import Path
import json,re
base=Path(__file__).resolve().parents[1]
cat=json.loads((base/'config/p33015.json').read_text())
r=cat['registers']
assert len(r)==828 and sum(len(x) for x in r.values())==831
assert len({v['groupId'] for vl in r.values() for v in vl})==56
for n,items in r.items():
    for item in items:
        assert item['pnu']==int(n) and item['address']==int(n)-1
        assert item['words']==(2 if item['type']=='UI32' else 1)
        assert not {'Value','value','Default_val','default'}.intersection(item)
assert r['10204'][0]['divisor']==100
assert r['10206'][0]['minRaw']=='-6400' and r['10206'][0]['maxRaw']=='19200'
assert '11253' not in r and '15253' in r and '15255' in r
assert r['6014'][0]['type']=='UI32' and r['6014'][0]['words']==2
assert all(str(3110+c*100+d*10+p) in r for c in range(3) for d in range(7) for p in range(6))
model=(base/'libs/EclModel.php').read_text()
starter=list(map(int,re.search(r'STARTER = \[([^\]]+)\]',model)[1].split(',')))
assert all(str(p) in r for p in starter)
module=(base/'IPSDanfossECL/module.php').read_text()
assert 'RequestAction(' not in module and 'ModBus_Write' not in module and "'WriteFunctionCode'=>0" in model
assert 'IPSECL_Scan' in module
for path in list(base.rglob('*.json')):
    json.loads(path.read_text())
print('Metadata/schema/read-only static checks passed')
