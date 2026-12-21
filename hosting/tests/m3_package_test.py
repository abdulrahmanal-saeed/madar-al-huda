"""M3 prepared-package checks. Synthetic temp copy only; no deployment."""
from __future__ import annotations

import re
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
ALLOWLIST = re.compile(r"^[a-zA-Z0-9_-]+\.(php|css|js)$")


def check(cond: bool, message: str) -> None:
    if not cond:
        raise AssertionError("FAILED: " + message)
    print("PASS", message, flush=True)


def main() -> int:
    with tempfile.TemporaryDirectory(prefix="madar-m3-package-") as tmp:
        admin = Path(tmp) / "admin"
        res = subprocess.run(
            [sys.executable, "-B", "-X", "utf8", str(ROOT / "hosting/prepare_admin.py"), str(admin), "--update"],
            cwd=ROOT, capture_output=True, text=True,
        )
        check(res.returncode == 0, "--update preparation exits 0")
        for name in ["m3.php", "m3-view.php", "m3.css", "index.php", "m2.php"]:
            check((admin / name).is_file(), f"prepared package includes {name}")
        check(not (admin / "seed.php").exists() and not (admin / "setup-config.php").exists(), "package has no setup/seed code")
        files = sorted(p for p in admin.rglob("*") if p.is_file())
        bad = []
        for path in files:
            rel = path.relative_to(admin).as_posix()
            if path.is_symlink() or "/" in rel or not (ALLOWLIST.match(rel) or rel == ".htaccess"):
                bad.append(rel)
        check(not bad, "all prepared files stay flat and match deploy allowlist")
        index = (admin / "index.php").read_text(encoding="utf-8")
        check("require_once __DIR__ . '/m3.php'" in index and "m3-config" in index
              and "m3-preview" in index and "$sections['m3_release']" in index
              and "m3RenderSection" in index,
              "index wires public signed feed, private preview and owner section")
        m3 = (admin / "m3.php").read_text(encoding="utf-8")
        check("-----BEGIN PRIVATE KEY-----" not in m3 and "-----BEGIN RSA PRIVATE KEY-----" not in m3,
              "prepared M3 code carries no embedded private key")
        check("C:\\Users\\" not in m3 and "/Users/" not in m3, "prepared M3 code exposes no local path")
        for php_file in ["m3.php", "m3-view.php", "index.php", "governance.php"]:
            lint = subprocess.run(["php", "-l", str(admin / php_file)], capture_output=True, text=True)
            check(lint.returncode == 0, f"php -l {php_file}")
        check("m3_release" in (admin / "governance.php").read_text(encoding="utf-8")
              and "m3_release_create" in (admin / "governance.php").read_text(encoding="utf-8"),
              "governance restricts M3 to the owner")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
