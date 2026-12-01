#!/usr/bin/env python3
"""One command from the private SunnahSource download to checked import files, for every new book (not Nawawi 40, Riyad or Hisn).

  SUNNAHSOURCE_ENV_FILE=<private env file> python3 prepare_import.py --ss <private ss dir> --he <private dir with ar.csv, en.csv> --import-dir <private output>

It REFUSES to run unless SUNNAHSOURCE_TERMS_REF is set: the reference to the recorded approval of the source (what was approved, by whom, when).
For each book, in the owner's priority order, it builds the edition (with the registry of the last build when there is one: ids and displayed
numbers already given are kept), builds the import files with the strict HadeethEnc matcher, verifies them, and at the end runs the isolated
full-size import test (`hosting/tests/hadith_full_scale_test.php`) on the REAL files in a temporary database. Nothing is sent anywhere and
nothing is imported into a live dashboard: the files are for the owner's import preview.
"""
import argparse
import json
import os
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import sunnahsource_config as c  # noqa: E402


def run(args, **kw):
    r = subprocess.run(args, capture_output=True, text=True, **kw)
    return r.returncode, (r.stdout + r.stderr).strip()


def main(argv) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--ss", required=True, type=Path)
    p.add_argument("--he", required=True, type=Path)
    p.add_argument("--import-dir", required=True, type=Path)
    p.add_argument("--books", help="comma-separated; default all new books")
    p.add_argument("--skip-test", action="store_true")
    a = p.parse_args(argv)
    try:
        settings = c.Settings()
    except c.ConfigError as error:
        print("error:", error, file=sys.stderr)
        return 2
    if not settings.terms_ref:
        print("error: SUNNAHSOURCE_TERMS_REF is empty. Record the approval of the source first (what was approved, by whom, when); "
              "the tools never set it for you.", file=sys.stderr)
        return 2
    c.ensure_private_output(a.import_dir, create=True)
    books = a.books.split(",") if a.books else [b for b in c.PRIORITY if b in c.NEW_BOOK_IDS]
    report = {}
    for book in books:
        edition = a.import_dir / "editions" / f"{book}.edition.json"
        command = [sys.executable, str(HERE / "sunnahsource.py"), "edition", "--book", book, "--out", str(a.ss), "--edition-file", str(edition)]
        runs = sorted((a.import_dir / "runs" / c.NEW_BOOK_IDS[book]).glob("*/ids.json"))
        if runs:
            command += ["--ids", str(runs[-1].parent)]
        else:
            # An edition that never became a run has no ids to keep: its lock (written with the edition) must not block the first real build.
            (a.ss / book / "edition.lock.json").unlink(missing_ok=True)
        code, out = run(command)
        if code:
            report[book] = {"error": out[-300:]}
            print(f"{book}: edition FAILED: {out[-200:]}")
            continue
        build = [sys.executable, "-I", str(HERE.parent / "collections" / "match_book.py"), "build", "--edition", str(edition), "--ar", str(a.he / "ar.csv"),
                 "--en", str(a.he / "en.csv"), "--private-dir", str(a.import_dir / "runs"), "--report-dir", str(a.import_dir / "reports")]
        if runs:
            build += ["--ids", str(runs[-1].parent)]
        code, out = run(build)
        report[book] = {"built": code == 0, "summary": (out.splitlines() or [""])[-1][:240]}
        if code == 0:
            # The files must be exactly what the manifest says, made from exactly these inputs (SHA-256), before anything uses them.
            newest = sorted((a.import_dir / "runs" / c.NEW_BOOK_IDS[book]).iterdir())[-1]
            vcode, vout = run([sys.executable, "-I", str(HERE.parent / "collections" / "match_book.py"), "verify", "--run-dir", str(newest), "--edition", str(edition),
                               "--ar", str(a.he / "ar.csv"), "--en", str(a.he / "en.csv")])
            report[book]["verified"] = vcode == 0
            report[book]["run"] = newest.name
            if vcode:
                report[book]["built"] = False
                report[book]["error"] = vout[-200:]
        print(f"{book}: {report[book]['summary'] if code == 0 else 'BUILD FAILED: ' + out[-200:]}")
    (a.import_dir / "prepare_report.json").write_text(json.dumps(report, indent=1) + "\n", encoding="utf-8")
    if a.skip_test or any("error" in v or not v.get("built") for v in report.values()):
        return 0 if all(v.get("built") for v in report.values()) else 1
    repo = HERE.parents[3]
    code, out = run(["php", str(repo / "hosting/tests/hadith_full_scale_test.php")], env=dict(os.environ, MADAR_PRIVATE_IMPORT_DIR=str(a.import_dir / "runs")))
    print(out[-1500:])
    return 0 if code == 0 else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
