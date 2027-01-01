"""Prepare the exact in-place QA overlay from the deterministic candidate."""
import hashlib
import subprocess
import sys
import tempfile
from pathlib import Path
from zipfile import ZipFile

root = Path(__file__).resolve().parents[1]
target = root / 'dist' / 'overlay'
target.mkdir(parents=True, exist_ok=False)
with tempfile.TemporaryDirectory() as tmp:
    archive = Path(tmp) / 'candidate.zip'
    subprocess.run([sys.executable, str(root/'bin/package.py'), str(archive)], check=True)
    with ZipFile(archive) as z:
        files = sorted(n for n in z.namelist() if n.startswith(('app/', 'bin/', 'database/', 'public/')))
        for name in files:
            z.extract(name, target)
        manifest = ''.join(f'{hashlib.sha256(z.read(n)).hexdigest()}  {n}\n' for n in files)
        (target/'SHA256SUMS').write_text(manifest, encoding='ascii')
    assert {p.name for p in target.iterdir()} == {'app','bin','database','public','SHA256SUMS'}
    subprocess.run(['php','bin/update.php','--check-files'], cwd=target, check=True)
    subprocess.run(['sha256sum','--check','--quiet','SHA256SUMS'], cwd=target, check=True)
    # Exercise the actual overlay in a separate existing installation. Private
    # files and local extras must survive, but stale runtime code must block.
    import shutil
    site = Path(tmp) / 'existing'
    saved = {'private/config.php': b'<?php exit(99);', 'private/uploads/photo.png': b'local-image',
             'private/.htaccess': b'Require all denied', 'private/key': b'local-key'}
    for name, contents in {**saved, 'app/obsolete.php': b'old', 'public/index.php': b'previous'}.items():
        (site/name).parent.mkdir(parents=True, exist_ok=True)
        (site/name).write_bytes(contents)
    shutil.copytree(target, site, dirs_exist_ok=True)
    check = ['php', 'bin/update.php', '--check-files']
    result = subprocess.run(check, cwd=site, capture_output=True)
    if result.returncode != 1 or b'app/obsolete.php' not in result.stderr:
        raise RuntimeError('Stale application file was not reported')
    (site/'app/obsolete.php').unlink()
    subprocess.run(check, cwd=site, check=True)
    if any((site/name).read_bytes() != contents for name, contents in saved.items()):
        raise RuntimeError('Private files changed during overlay')
    for path, marker in [('app/PortalController.php', 'class PortalExamples'), ('public/index.php', 'portal_examples_seed'), ('app/SessionWorkspace.php', 'preview_occurrence='), ('public/assets/portal-master-components.css', '.sm-mail-html')]:
        if marker not in (site/path).read_text(encoding='utf-8'):
            raise RuntimeError(f'Missing staging update in {path}')
    print('QA overlay verified',len(files),'files',hashlib.sha256(manifest.encode()).hexdigest())
