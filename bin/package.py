"""Create deterministic webspace release ZIP from explicit allowlist; excludes runtime secrets."""
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
import hashlib
import sys
root=Path(__file__).resolve().parents[1]
output=Path(sys.argv[1]) if len(sys.argv)>1 else root/"dist"/"SprechstundenManager_R08.71_CI_NICHT_INSTALLIEREN.zip"
output.parent.mkdir(parents=True,exist_ok=True)
files=[]
for folder in ("app","database","public"):
    for path in (root/folder).rglob("*"):
        if path.is_file() and not path.is_symlink() and (path.suffix in (".php",".sql",".css",".js") or path.name==".htaccess"):
            files.append(path)
for relative in ("private/.htaccess","private/.gitignore","bin/install.php","bin/process-jobs.php","bin/smtp-test.php","bin/account-recovery.php","bin/update.php","bin/prepare-webspace.ps1","README.md","AGENTS.md","reference/r07.1/README.md"):
    files.append(root/relative)
files.extend(p for p in (root/'docs').glob('*.md') if p.is_file() and not p.is_symlink())
with ZipFile(output,"w",compression=ZIP_DEFLATED) as z:
    for p in sorted(files):
        if not p.is_file(): raise RuntimeError(f"Missing package file: {p}")
        info=ZipInfo(p.relative_to(root).as_posix(),(2026,12,16,0,0,0))
        info.compress_type=ZIP_DEFLATED
        info.create_system=3
        # Runtime and public assets must be readable by the webserver after a normal UNIX unzip.
        # No configuration, login keys, user uploads or secrets are in the archive.
        info.external_attr=(0o100644 << 16)
        z.writestr(info,p.read_bytes())
with ZipFile(output) as z:
    if z.testzip() is not None: raise RuntimeError("Archive corrupt")
    assert "private/config.json" not in z.namelist()
    assert "private/setup.key" not in z.namelist()
    assert "private/mfa.key" not in z.namelist()
    assert "bin/account-recovery.php" in z.namelist()
print(str(output),hashlib.sha256(output.read_bytes()).hexdigest())
