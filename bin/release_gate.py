"""Hard release gate; passing component checks are not pixel acceptance."""
import argparse
import json
import sys
from pathlib import Path

MASTER_SHA256='8776f317fa9253234c4ce0379bec3dcabd030393ea2093cc58ffbefd2589f74a'
EXPECTED_BROWSERS={'chromium','firefox'}

# Fixed minimum coverage of the approved R08.61 comparisons. A shorter
# browser run must never become its own definition of complete coverage.
REQUIRED=json.loads((Path(__file__).resolve().parent.parent/'tests'/'r0861_coverage.json').read_text())

def coverage_errors(data):
    errors=[]
    for key,required in REQUIRED.items():
        seen=set()
        for case in data.get(key,[]):
            name=case.get('route','')
            if key!='componentResults':
                name=f"{name}@{case.get('width')}"
            if not name or name in seen:
                errors.append(f'{key} duplicate or unnamed comparison: {name}')
            seen.add(name)
        missing=set(required)-seen
        if missing:
            errors.append(f'{key} incomplete coverage: '+', '.join(sorted(missing)))
    return errors

def exact_image(case):
    p=case.get('pixels')
    return (isinstance(p,dict) and p.get('status')=='IDENTICAL'
            and type(p.get('pixels')) is int and p['pixels']>0
            and type(p.get('changed')) is int and p['changed']==0)

def evaluate(reports,evidence=None,expected_commit=None):
    problems=[]
    seen_browsers=set()
    seen_commits=set()
    for path in reports:
        data=json.loads(Path(path).read_text())
        problems.extend(f'{path}: {msg}' for msg in coverage_errors(data))
        if data.get('sourceSHA256')!=MASTER_SHA256:
            problems.append(f'{path}: wrong or missing approved-master SHA256')
        browser=data.get('browser')
        if browser not in EXPECTED_BROWSERS:
            problems.append(f'{path}: actual browser identity missing or unsupported')
        elif browser in seen_browsers:
            problems.append(f'{path}: duplicate browser evidence: {browser}')
        else:
            seen_browsers.add(browser)
        commit=data.get('commit')
        if not isinstance(commit,str) or len(commit)!=40 or any(c not in '0123456789abcdef' for c in commit):
            problems.append(f'{path}: missing exact tested commit')
        else:
            seen_commits.add(commit)
            if expected_commit is not None and commit!=expected_commit:
                problems.append(f'{path}: report belongs to a different commit')
        for key in ('results','dialogs','componentResults'):
            cases=data.get(key,[])
            if not cases: problems.append(f'{path}: {key} missing')
            unmatched=[case for case in cases if case.get('status')!='COMPONENT_MATCH']
            if unmatched: problems.append(f'{path}: {len(unmatched)}/{len(cases)} {key} not matched')
            pixel_unmatched=[case for case in cases if not exact_image(case)]
            if pixel_unmatched: problems.append(f'{path}: {len(pixel_unmatched)}/{len(cases)} {key} pixel mismatches or missing pixel evidence')
        for key in ('structuralGeometry','recordGeometry','sharedGeometry'):
            section=data.get(key)
            if not isinstance(section,dict) or 'failures' not in section:
                problems.append(f'{path}: {key} evidence missing')
                continue
            failures=section['failures']
            if failures:
                routes=sorted({str(f.get('route','unknown'))+'@'+str(f.get('width','?')) for f in failures})
                problems.append(f'{path}: {len(failures)} {key} failures: '+', '.join(routes))
        for key in ('unmappedReference','unmappedDialogs','newActual'):
            if not isinstance(data.get(key),list):
                problems.append(f'{path}: missing coverage statement: {key}')
            elif data[key]:
                problems.append(f'{path}: {key}: '+', '.join(data[key]))
        if data.get('exactPixelEquivalence')!='CERTIFIED':
            problems.append(f'{path}: exact visual equivalence not proven')
    if seen_browsers!=EXPECTED_BROWSERS: problems.append('Both Chromium and Firefox required')
    if len(seen_commits)!=1: problems.append('Reports must refer to the same exact commit')
    checks=('historical_requirements','all_dialogs_and_routes','cross_module_workflows',
            'privacy_retention_and_anonymization','real_graph_teams_outlook','real_smtp',
            'target_webspace_upgrade_and_restore','release_asset_integrity')
    for key in checks:
        item=(evidence or {}).get(key,{})
        if not isinstance(item,dict) or item.get('status')!='PASS' or not isinstance(item.get('evidence_reference'),str) or not item['evidence_reference'].strip():
            problems.append('Missing acceptance evidence: '+key)
        elif len(seen_commits)!=1 or item.get('commit')!=next(iter(seen_commits)):
            problems.append('Missing or stale acceptance commit: '+key)
    return problems

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('reports',nargs='*')
    parser.add_argument('--evidence',type=Path)
    parser.add_argument('--expected-commit')
    args=parser.parse_args()
    evidence=json.loads(args.evidence.read_text()) if args.evidence else None
    problems=evaluate(args.reports,evidence,args.expected_commit)
    if problems:
        print('RELEASE BLOCKED\n'+'\n'.join('- '+p for p in problems))
        sys.exit(1)
    print('RELEASE ALLOWED')
