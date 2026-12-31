"""Isolated gate logic test; synthetic metadata is NOT release evidence."""
import base64
import gzip
import hashlib
import copy
import importlib.util
import json
from pathlib import Path
from tempfile import TemporaryDirectory

spec=importlib.util.spec_from_file_location('release_gate',Path(__file__).resolve().parents[1]/'bin/release_gate.py')
gate=importlib.util.module_from_spec(spec); spec.loader.exec_module(gate)
# Verify the pinned release constant independently against the exact
# original transfer bytes, rather than only testing it against itself.
# Reconstruction is identical to design_reference.cjs (no master edits).
root=Path(__file__).resolve().parent
raw=gzip.decompress(base64.b64decode((root/'design_reference_r0861.html.gz.b64').read_bytes().strip()))
parts=sorted((root/'reference_original_portrait').glob('[0-9][0-9].b64'))
assert len(parts)==8,'original portrait transfer must contain all eight chunks'
portrait=b''.join(part.read_bytes() for part in parts)
original=raw.replace(b'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7',b'data:image/png;base64,'+portrait)
assert len(gate.MASTER_SHA256)==64 and hashlib.sha256(original).hexdigest()==gate.MASTER_SHA256,'pinned gate digest differs from original R08.61'
print('PASS: pinned approved-master SHA256 verified against reconstructed original R08.61')

commit='1'*40
case={'status':'COMPONENT_MATCH','pixels':{'status':'IDENTICAL','pixels':1,'changed':0}}
def cases(key):
    out=[]
    for name in gate.REQUIRED[key]:
        route,_,width=name.partition('@')
        out.append(dict(case,route=route,width=int(width) if width else 1920))
    return out
sample={'sourceSHA256':gate.MASTER_SHA256,'commit':commit,'browser':'chromium',
        'results':cases('results'),'dialogs':cases('dialogs'),'componentResults':cases('componentResults'),
        'structuralGeometry':{'failures':[]},'recordGeometry':{'failures':[]},
        'sharedGeometry':{'failures':[]},'exactPixelEquivalence':'CERTIFIED',
        'unmappedReference':[],'unmappedDialogs':[],'newActual':[]}
evidence={k:{'commit':commit,'status':'PASS','evidence_reference':'SYNTHETIC UNIT TEST ONLY'} for k in (
    'historical_requirements','all_dialogs_and_routes','cross_module_workflows',
    'privacy_retention_and_anonymization','real_graph_teams_outlook','real_smtp',
    'target_webspace_upgrade_and_restore','release_asset_integrity')}
with TemporaryDirectory() as tmp:
    a=Path(tmp)/'chromium.json';b=Path(tmp)/'firefox.json'
    def check(overrides=None,expected=None):
        a.write_text(json.dumps(sample))
        second=copy.deepcopy(sample);second['browser']='firefox';second.update(overrides or {})
        b.write_text(json.dumps(second))
        result=gate.evaluate([a,b],evidence,commit)
        if expected is None: assert not result,result
        else: assert any(expected in x for x in result),result
    check()
    check({'results':[case],'dialogs':[case],'componentResults':[case]},'incomplete coverage')
    check({'dialogs':sample['dialogs'][:-1]+sample['dialogs'][:1]},'duplicate or unnamed')
    check({'results':[dict(sample['results'][0],pixels={'status':'IDENTICAL'})]+sample['results'][1:]},'pixel mismatches')
    evidence['real_smtp']['commit']='0'*40
    check({},'stale acceptance commit: real_smtp')
    evidence['real_smtp']['commit']=commit
    check({'browser':'chromium'},'duplicate browser')
    check({'sourceSHA256':'0'*64},'approved-master SHA256')
    check({'commit':'2'*40},'different commit')
    check({'dialogs':[]},'dialogs missing')
    check({'results':[{'status':'COMPONENT_MATCH','pixels':{'status':'DIFFERENT'}}]},'pixel mismatches')
    check({'newActual':['untested page']},'newActual')
    assert gate.evaluate([a,a],evidence,commit)
    assert gate.evaluate([a,b],None,commit)
print('PASS: release gate rejects stale commit, duplicate browser, wrong master, missing states and pixel mismatches')
