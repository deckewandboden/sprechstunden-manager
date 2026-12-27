"""Hard release gate; passing component checks are not pixel acceptance."""
import argparse
import json
import sys
from pathlib import Path

def evaluate(reports,evidence=None):
    problems=[]
    for path in reports:
        data=json.loads(Path(path).read_text())
        for key in ('results','dialogs','componentResults'):
            cases=data.get(key,[])
            if not cases: problems.append(f'{path}: {key} missing')
            unmatched=[case for case in cases if case.get('status')!='COMPONENT_MATCH']
            if unmatched: problems.append(f'{path}: {len(unmatched)}/{len(cases)} {key} not matched')
            pixel_unmatched=[case for case in cases if case.get('pixels',{}).get('status')!='IDENTICAL']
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
            if data.get(key): problems.append(f'{path}: {key}: '+', '.join(data[key]))
        if data.get('exactPixelEquivalence')!='CERTIFIED':
            problems.append(f'{path}: exact visual equivalence not proven')
    if len(reports)<2: problems.append('Both Chromium and Firefox required')
    checks=('historical_requirements','all_dialogs_and_routes','cross_module_workflows',
            'privacy_retention_and_anonymization','real_graph_teams_outlook','real_smtp',
            'target_webspace_upgrade_and_restore','release_asset_integrity')
    for key in checks:
        item=(evidence or {}).get(key,{})
        if item.get('status')!='PASS' or not item.get('evidence_reference'):
            problems.append('Missing acceptance evidence: '+key)
    return problems

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('reports',nargs='*')
    parser.add_argument('--evidence',type=Path)
    args=parser.parse_args()
    evidence=json.loads(args.evidence.read_text()) if args.evidence else None
    problems=evaluate(args.reports,evidence)
    if problems:
        print('RELEASE BLOCKED\n'+'\n'.join('- '+p for p in problems))
        sys.exit(1)
    print('RELEASE ALLOWED')
