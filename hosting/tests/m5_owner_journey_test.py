"""M5-08: the owner's season from the dashboard's forms to the app without a connection.

PHP walks the forms of one synthetic dashboard and leaves the signed releases a phone would receive; Dart loads them the way the app does,
loses the connection, and passes the first day, the last day and the day after. Isolated keys and data; nothing is sent anywhere.
"""
from __future__ import annotations

import os
from pathlib import Path
import subprocess
import sys
import tempfile

sys.path.insert(0, str(Path(__file__).resolve().parent))
from m3_interop_test import ROOT, find_flutter


def main() -> int:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    with tempfile.TemporaryDirectory(prefix="madar-m5-journey-") as tmp:
        made = subprocess.run(["php", "-d", "log_errors=0", str(ROOT / "hosting/tests/m5_owner_journey_test.php"), tmp], cwd=ROOT, capture_output=True, text=True, encoding="utf-8", errors="replace")
        print(made.stdout)
        if made.returncode != 0:
            print(made.stderr, file=sys.stderr)
            return made.returncode
        seen = subprocess.run([find_flutter(), "test", "--no-pub", "test/app/m5_owner_journey_test.dart"], cwd=ROOT / "apps/mobile",
                              env={**os.environ, "M5_JOURNEY_DIR": tmp}, capture_output=True, text=True, encoding="utf-8", errors="replace")
        print(seen.stdout[-6000:])
        passed = "All tests passed!" in seen.stdout or "2 tests passed" in seen.stdout
        if seen.returncode != 0 or not passed or "skipped" in seen.stdout:
            print(seen.stderr[-2000:], file=sys.stderr)
            return seen.returncode or 1
    print("M5 owner journey PASS (dashboard forms, signed releases, a difference, a season without a connection)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
