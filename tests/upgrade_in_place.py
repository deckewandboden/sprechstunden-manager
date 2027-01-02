"""Exercise the same-directory swap against the isolated CI restore only."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

if os.getenv("CI") != "true" or os.getenv("SM_TEST_ISOLATED") != "1":
    raise SystemExit("CI only")
package = Path(__file__).resolve().parents[1]
parts = ("app", "bin", "database", "public")


def fingerprint(folder):
    return {p.relative_to(folder): (p.stat().st_ino, p.stat().st_mode, hashlib.sha256(p.read_bytes()).digest())
            for p in folder.rglob("*") if p.is_file()}


with tempfile.TemporaryDirectory() as work:
    root = Path(work) / "sprechstunde.netstyle"
    backup = Path(work) / "offline-backup"
    root.mkdir()
    backup.mkdir()
    shutil.copytree(package / "private", root / "private")
    config = root / "private/config.json"
    values = json.loads(config.read_text())
    database = values["database"]
    assert database["dsn"] == "mysql:host=127.0.0.1;port=3306;dbname=sm_upgrade_test;charset=utf8mb4"
    database["dsn"] = database["dsn"].replace("sm_upgrade_test", "sm_upgrade_restore")
    config.write_text(json.dumps(values))
    private = fingerprint(root / "private")
    identity = root.stat().st_ino

    def cli(mode, ok=True):
        result = subprocess.run(["php", "bin/update.php", mode], cwd=root,
                                capture_output=True, text=True, timeout=90)
        if (result.returncode == 0) != ok:
            raise RuntimeError(f"{mode} returned {result.returncode}: {result.stderr[:240]}")
        return result.stdout + result.stderr

    for folder in parts:
        shutil.copytree(package / folder, root / folder)
    shutil.copyfile(package / "SHA256SUMS", root / "SHA256SUMS")
    for path in ["public/old.php", "public/assets/obsolete.js", "database/migrations/999_old.sql",
                 "bin/stale.php", "app/stale.php"]:
        (root / path).write_text("obsolete")
    original = fingerprint(root)
    for folder in parts:
        shutil.copytree(package / folder, root / folder, dirs_exist_ok=True)
    warning = cli("--check-files", False)
    assert "public/old.php" in warning and "999_old.sql" in warning and "obsolete.js" in warning
    print("PASS merge leaves stale files and distribution check detects them")

    for folder in parts:
        (root / folder).rename(backup / folder)
        shutil.copytree(package / folder, root / folder)
    cli("--check-files")
    sample = root / "public/assets/portal.css"
    sample.write_bytes(sample.read_bytes() + b" ")
    (root / "public/.htaccess").unlink()
    link = root / "public/bad-link"
    link.symlink_to(root / "private", target_is_directory=True)
    warning = cli("--check-files", False)
    assert all(x in warning for x in ["portal.css", ".htaccess", "bad-link"])
    assert "config.json" not in warning and "mfa.key" not in warning
    link.unlink()
    for path in ["public/assets/portal.css", "public/.htaccess"]:
        shutil.copy2(package / path, root / path)
    cli("--check-files")
    print("PASS changed CSS, missing hidden file and unexpected link fail closed")

    # Rehearse file rollback before any schema change.
    for folder in parts:
        shutil.rmtree(root / folder)
        (backup / folder).rename(root / folder)
    assert fingerprint(root) == original
    for folder in parts:
        (root / folder).rename(backup / folder)
        shutil.copytree(package / folder, root / folder)
    cli("--check-files")
    assert "Migrationen: 28" in cli("--check")
    cli("--backup-confirmed")
    assert "Migrationen: 0" in cli("--check")
    cli("--backup-confirmed")
    assert root.stat().st_ino == identity and fingerprint(root / "private") == private
    print("PASS same root, reversible folder swap, restored 19-to-47 database and unchanged private files")
