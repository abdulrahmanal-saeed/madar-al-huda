#!/usr/bin/env python3
"""Private backup of the real hadith content files that are still in the public repository.

  create  --dest <folder outside the repository>   copies the files, writes MANIFEST.sha256
  verify  --dest <folder>                          re-reads every copy and compares SHA-256 with the
                                                   manifest AND with the file in the repository

The destination must be outside the git work tree (or git-ignored) and is created with mode 0700.
Nothing is deleted from the repository by this tool: removal needs the owner's separate approval.
"""
import argparse
import hashlib
import os
import shutil
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
FILES = [
    "docs/content/hadith/nawawi40/nawawi40.import.json",
    "docs/content/hadith/nawawi40/nawawi40.source.json",
    "docs/content/hadith/nawawi40/coverage_report.json",
    "docs/content/hadith/nawawi40/coverage_report.md",
]


def sha(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def outside_repo(dest: Path):
    probe = dest if dest.exists() else dest.parent
    while not probe.exists():
        probe = probe.parent
    top = subprocess.run(["git", "-C", str(probe), "rev-parse", "--show-toplevel"], capture_output=True, text=True)
    if top.returncode == 0:
        ignored = subprocess.run(["git", "-C", top.stdout.strip(), "check-ignore", "-q", "--no-index", str(dest / "x")], capture_output=True)
        if ignored.returncode != 0:
            sys.exit(f"{dest} is inside the repository and not git-ignored; choose a private folder outside it")


def create(dest: Path) -> None:
    dest = dest.resolve()
    outside_repo(dest)
    target = dest / datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    target.mkdir(parents=True, mode=0o700)
    lines = []
    for rel in FILES:
        src = ROOT / rel
        out = target / rel
        out.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(src, out)
        os.chmod(out, 0o600)
        lines.append(f"{sha(out)}  {rel}")
    (target / "MANIFEST.sha256").write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(f"backup written to {target} ({len(FILES)} files)")


def verify(dest: Path) -> None:
    dest = dest.resolve()
    runs = sorted(p for p in dest.iterdir() if (p / "MANIFEST.sha256").exists())
    if not runs:
        sys.exit("no backup with a manifest found")
    run = runs[-1]
    bad = 0
    for line in (run / "MANIFEST.sha256").read_text(encoding="utf-8").splitlines():
        digest, rel = line.split("  ", 1)
        copy, original = run / rel, ROOT / rel
        if not copy.exists() or sha(copy) != digest:
            print(f"BACKUP DAMAGED: {rel}")
            bad += 1
        elif original.exists() and sha(original) != digest:
            print(f"differs from the repository file (changed since the backup): {rel}")
            bad += 1
    if bad:
        sys.exit(1)
    print(f"verified {run.name}: every copy matches its manifest and the repository")


if __name__ == "__main__":
    p = argparse.ArgumentParser()
    p.add_argument("command", choices=["create", "verify"])
    p.add_argument("--dest", required=True, type=Path)
    a = p.parse_args()
    create(a.dest) if a.command == "create" else verify(a.dest)
