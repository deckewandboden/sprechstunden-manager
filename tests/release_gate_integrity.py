"""Isolated gate logic test; synthetic metadata is NOT release evidence."""
import copy
import importlib.util
import json
from pathlib import Path
from tempfile import TemporaryDirectory

spec=importlib.util.spec_from_file_location('release_gate',Path(__file__).resolve().parents[1]/'bin/release_gate.py')
gate=importlib.util.module_from_spec(spec); spec.loader.exec_module(gate)
commit='1'*40
case={'status':'COMPONENT_MATCH','pixels':{'status':'IDENTICAL'}}
sample={'sourceSHA256':gate.MASTER_SHA256,'commit':commit,'browser':'chromium',
        'results':[case],'dialogs':[case],'componentResults':[case],
        'structuralGeometry':{'failures':[]},'recordGeometry':{'failures':[]},
        'sharedGeometry':{'failures':[]},'exactPixelEquivalence':'CERTIFIED',
        'unmappedReference':[],'unmappedDialogs':[],'newActual':[]}
evidence={k:{'status':'PASS','evidence_reference':'SYNTHETIC UNIT TEST ONLY'} for k in (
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
    check({'browser':'chromium'},'duplicate browser')
    check({'sourceSHA256':'0'*64},'approved-master SHA256')
    check({'commit':'2'*40},'different commit')
    check({'dialogs':[]},'dialogs missing')
    check({'results':[{'status':'COMPONENT_MATCH','pixels':{'status':'DIFFERENT'}}]},'pixel mismatches')
    check({'newActual':['untested page']},'newActual')
    assert gate.evaluate([a,a],evidence,commit)
    assert gate.evaluate([a,b],None,commit)
print('PASS: release gate rejects stale commit, duplicate browser, wrong master, missing states and pixel mismatches')
