from pathlib import Path
from lxml import html
import json,re,collections,hashlib
f=Path('output/netstyle_digital_navigator_R07_1_Designprototyp.html')
d=html.fromstring(f.read_bytes());r=next(Path('design_master').rglob('01_UI_QUELLCODE_ORIGINAL'))
for css in d.xpath('//style[@data-source]'):
 assert css.text==(r/'static'/css.get('data-source')).read_text(),css.get('data-source')
assert d.xpath('//script[@data-source]')[0].text==(r/'static/js/portal_theme_r3329.js').read_text()
print('Original CSS',len(d.xpath('//style[@data-source]')),'+ JS byte-identical')
dataset=json.loads(Path('r08/rendered-fragments.json').read_text())
settings=d.xpath('//*[@id="settings"]')[0]
def check(name,root):
 ids=[el.get('id') for el in root.xpath('.//*[@id]')]
 dupe=[x for x,c in collections.Counter(ids).items() if c>1]
 assert not dupe,(name,dupe)
 for lab in root.xpath('.//label[@for]'):
  assert lab.get('for') in ids,(name,lab.get('for'))
 for sel in root.xpath('.//select'):
  assert 'portal-input' in sel.get('class',''),(name,html.tostring(sel)[:160])
 for btn in root.xpath('.//button[starts-with(@data-action,"delete-")]'):
  assert 'dn-danger' in btn.get('class',''),(name,btn.get('data-action'))
 for table in root.xpath('.//table'):
  wrapper=table.xpath('ancestor::*[@data-table-key]')
  assert wrapper,(name,'no table wrapper')
  assert wrapper[0].xpath('.//*[@data-table-query]'),(name,'no search')
  for th in table.xpath('.//th'):
   label=''.join(th.itertext()).strip()
   if label and label!='Aktionen':assert th.xpath('.//*[@data-action="table-sort"]'),(name,label)
 return len(root.xpath('.//table'))
print('Settings:',check('settings',settings),'tables;',len(settings.xpath('.//*[@data-settings-choice]')),'choice cards')
for kind,items in dataset.items():
 total=0
 for name,markup in items.items():
  if not markup:raise Exception(name)
  root=html.fragment_fromstring(markup,create_parent='div')
  total+=check(name,root)
 print(kind,len(items),'fragments,',total,'tables')
print('SHA256',hashlib.sha256(f.read_bytes()).hexdigest())
