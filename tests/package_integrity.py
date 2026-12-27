"""Run in CI; verify the exact candidate bytes and absence of stale local files."""
import hashlib
from pathlib import Path, PurePosixPath
import subprocess
import tempfile
import zipfile

root=Path(__file__).resolve().parents[1]
tracked=set(subprocess.check_output(["git","ls-files","-z"],cwd=root).decode().rstrip("\0").split("\0"))
expected={p for p in tracked if p.startswith(("app/","database/","public/","docs/"))}
expected.update({"private/.htaccess","private/.gitignore","bin/install.php","bin/process-jobs.php","bin/smtp-test.php","bin/account-recovery.php","bin/update.php","bin/prepare-webspace.ps1","README.md","AGENTS.md","reference/r07.1/README.md"})
sentinel=root/"public/assets/qa-package-untracked-stale.php"
with tempfile.TemporaryDirectory() as folder:
    generated=[]
    with sentinel.open("xb") as f:
        f.write(b"<?php /* CI stale file sentinel */")
    try:
        for name in ("first.zip","second.zip"):
            path=Path(folder)/name
            subprocess.run(["python3",str(root/"bin/package.py"),str(path)],check=True,cwd=root)
            generated.append(path)
        assert generated[0].read_bytes()==generated[1].read_bytes(),"non-deterministic package"
        with zipfile.ZipFile(generated[0]) as z:
            entries=z.namelist()
            assert len(entries)==len(set(x.casefold() for x in entries))
            assert set(entries)==expected|{"SHA256SUMS"}
            assert sentinel.relative_to(root).as_posix() not in entries
            assert z.testzip() is None
            sums=dict(line.split("  ",1)[::-1] for line in z.read("SHA256SUMS").decode().splitlines())
            assert set(sums)==expected
            for name in expected:
                path=PurePosixPath(name)
                assert not path.is_absolute() and ".." not in path.parts and "\\" not in name
                data=z.read(name)
                assert data==(root/name).read_bytes(),name
                assert sums[name]==hashlib.sha256(data).hexdigest(),name
            assert {name for name in entries if name.startswith("private/")}=={"private/.htaccess","private/.gitignore"}
            print(f"PASS candidate package: {len(expected)} tracked files, SHA256 manifest, deterministic build, no untracked PHP or runtime secrets")
    finally:
        sentinel.unlink()
