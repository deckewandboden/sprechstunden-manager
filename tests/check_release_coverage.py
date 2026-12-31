"""Negative controls against the browser's actual comparison output."""
import json
import sys
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'bin'))
import release_gate as gate

report=json.loads(Path(sys.argv[1]).read_text())
issues=gate.coverage_errors(report)
assert not issues, issues
for key,n in [('results',86),('dialogs',72),('componentResults',388)]:
    assert len(set(gate.REQUIRED[key]))>=n
    changed=dict(report)
    changed[key]=list(report[key])
    changed[key][0]=changed[key][1]
    errors=gate.coverage_errors(changed)
    assert any('incomplete coverage' in m for m in errors),errors
    assert any('duplicate' in m for m in errors),errors
assert not gate.exact_image({'pixels':{'status':'IDENTICAL','pixels':100,'changed':1}})
assert not gate.exact_image({'pixels':{'status':'IDENTICAL'}})
assert gate.exact_image({'pixels':{'status':'IDENTICAL','pixels':100,'changed':0}})
if report.get('commit'):
    item={'status':'PASS','evidence_reference':'unit-test','commit':'outdated'}
    def stale():
        messages=gate.evaluate([sys.argv[1]],{'real_smtp':item})
        return 'Missing or stale acceptance commit: real_smtp' in messages
    assert stale()
    item['commit']=report['commit']
    assert not stale()
print('Release controls passed: complete routes, dialogs, components, pixel counts and evidence revision')
