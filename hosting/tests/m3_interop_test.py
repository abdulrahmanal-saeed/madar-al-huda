"""Real PHP→Dart signed-config interoperability and rollback test.

PHP generates isolated temporary RSA keys and signed envelopes in a temp
directory; Dart verifies them with pinned public keys, activates them through
M3ConfigController, checks canonical JSON parity and rolls back to the earlier
projection through a freshly signed higher generation. No production keys,
network, deployment or repository files are touched.
"""

from __future__ import annotations

import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]


def find_flutter() -> str:
    for candidate in (
        os.environ.get("MADAR_FLUTTER"),
        r"D:\Programs\SDK\flutter-3.50\bin\flutter.bat",
        shutil.which("flutter"),
    ):
        if candidate and Path(candidate).is_file():
            return candidate
    raise SystemExit("flutter executable not found; set MADAR_FLUTTER")


def main() -> int:
    with tempfile.TemporaryDirectory(prefix="madar-m3-interop-") as tmp:
        result = subprocess.run(
            ["php", str(ROOT / "hosting/tests/m3_interop_fixture.php"), tmp],
            cwd=ROOT, capture_output=True, text=True,
        )
        if result.returncode != 0:
            print(result.stdout)
            print(result.stderr, file=sys.stderr)
            return result.returncode
        env = {**os.environ, "M3_INTEROP_DIR": tmp}
        config = Path(tmp) / "test-public.json"
        env.update(MADAR_F1_ENABLED="true", MADAR_CHANNEL="play",
                   MADAR_CONFIG_KEYS=(Path(tmp) / "public_keys.json").read_text(encoding="utf-8"))
        subprocess.run([sys.executable, "-B", "tool/write_m3_config.py", str(config)],
                       cwd=ROOT / "apps/mobile", env=env, check=True)
        result = subprocess.run(
            [find_flutter(), "test", "--no-pub", f"--dart-define-from-file={config}",
             "test/core/config/m3_interop_test.dart"],
            cwd=ROOT / "apps/mobile", env=env, capture_output=True, text=True,
        )
        print(result.stdout)
        # The default reporter prints "All tests passed!"; the GitHub reporter used
        # on Actions prints "1 test passed." Both mean the single interop case ran.
        passed = "All tests passed!" in result.stdout or "1 test passed" in result.stdout
        if result.returncode != 0 or not passed:
            print(result.stderr, file=sys.stderr)
            return result.returncode or 1
        if "~1" in result.stdout and "skipped" in result.stdout:
            print("Interop test was skipped unexpectedly", file=sys.stderr)
            return 1
        print("M3 PHP-Dart interoperability PASS (verify, activate, higher-generation rollback, canonical JSON)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
