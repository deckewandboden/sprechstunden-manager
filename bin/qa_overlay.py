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
    print('QA overlay verified',len(files),'files',hashlib.sha256(manifest.encode()).hexdigest())
