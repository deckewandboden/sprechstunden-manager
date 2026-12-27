"""Build a deterministic test package from the tracked application sources only."""
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
import hashlib
import subprocess
import sys

root=Path(__file__).resolve().parents[1]
output=Path(sys.argv[1]) if len(sys.argv)>1 else root/"dist"/"SprechstundenManager_R08.74_CI_NICHT_INSTALLIEREN.zip"
output.parent.mkdir(parents=True,exist_ok=True)
fixed={"private/.htaccess","private/.gitignore","bin/install.php","bin/process-jobs.php","bin/smtp-test.php","bin/account-recovery.php","bin/update.php","bin/prepare-webspace.ps1","README.md","AGENTS.md","reference/r07.1/README.md"}
# The build runs in a Git checkout. Untracked caches, uploads and old PHP/CSS
# files must never be incorporated merely because they exist in that checkout.
tracked=set(subprocess.check_output(["git","ls-files","-z"],cwd=root).decode("utf-8").rstrip("\0").split("\0"))
if not fixed <= tracked:
    raise RuntimeError("Missing tracked package files: "+", ".join(sorted(fixed-tracked)))
files=set(fixed)
for relative in tracked:
    path=Path(relative)
    if path.parts[0] in ("app","database","public"):
        if path.suffix not in (".php",".sql",".css",".js") and path.name!=".htaccess":
            raise RuntimeError("Unclassified runtime file: "+relative)
        files.add(relative)
    elif path.parent==Path("docs") and path.suffix==".md":
        files.add(relative)
if len({p.casefold() for p in files})!=len(files):
    raise RuntimeError("Case-insensitive package path collision")
payload={}
for relative in sorted(files):
    path=root/relative
    if not path.is_file() or any(p.is_symlink() for p in [path,*path.parents] if p!=root and root in p.parents):
        raise RuntimeError("Missing or linked package file: "+relative)
    payload[relative]=path.read_bytes()
payload["SHA256SUMS"]="".join(f"{hashlib.sha256(data).hexdigest()}  {name}\n" for name,data in payload.items()).encode("utf-8")
with ZipFile(output,"w",compression=ZIP_DEFLATED) as z:
    for name,data in sorted(payload.items()):
        info=ZipInfo(name,(2026,12,16,0,0,0))
        info.compress_type=ZIP_DEFLATED
        info.create_system=3
        info.external_attr=(0o100644 << 16)
        z.writestr(info,data)
with ZipFile(output) as z:
    if z.testzip() is not None or set(z.namelist())!=set(payload):
        raise RuntimeError("Archive corrupt or incomplete")
    for name,data in payload.items():
        if z.read(name)!=data:
            raise RuntimeError("Archive content changed: "+name)
print(str(output),hashlib.sha256(output.read_bytes()).hexdigest())
