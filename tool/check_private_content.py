#!/usr/bin/env python3
"""Keeps real religious content out of the public repository and out of CI output.

Fails when:
  * a git-tracked file is under a `_private` folder;
  * a tracked import/source file under docs/content/hadith is not on the reviewed
    allow-list (docs/content/hadith/PRIVATE_CONTENT_ALLOWLIST.txt: the files that
    appeared in history before the separation, until the owner decides what to do
    with them). Tests and synthetic fixtures are exempt;
  * .gitignore does not ignore docs/content/hadith/_private/;
  * a workflow uploads an artifact from, or prints, hadith content paths.

Run: python3 tool/check_private_content.py   (from the repository root)
"""
import fnmatch
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
CONTENT_PATTERNS = ["*.import.json", "*.import.[0-9][0-9][0-9].json", "*.sources.json", "*.source.json", "manifest.json"]
SAFE_DIRS = ("hosting/tests/", "apps/mobile/test/", "docs/content/hadith/collections/test_")
ALLOWLIST = ROOT / "docs/content/hadith/PRIVATE_CONTENT_ALLOWLIST.txt"
HADITH_PATH = re.compile(r"docs/content/hadith|_private|\.import\.|MADAR_PRIVATE_HADITH_DIR")


def tracked():
    out = subprocess.run(["git", "-C", str(ROOT), "ls-files"], capture_output=True, text=True, check=True).stdout
    return [line for line in out.splitlines() if line]


def main() -> int:
    problems = []
    allowed = set()
    if ALLOWLIST.exists():
        for line in ALLOWLIST.read_text(encoding="utf-8").splitlines():
            line = line.split("#")[0].strip()
            if line:
                allowed.add(line)
    for path in tracked():
        if "/_private/" in "/" + path:
            problems.append(f"{path}: private content is tracked")
            continue
        name = path.rsplit("/", 1)[-1]
        if path.startswith(SAFE_DIRS) or not path.startswith("docs/content/hadith/"):
            continue
        if any(fnmatch.fnmatch(name, pattern) for pattern in CONTENT_PATTERNS) and path not in allowed:
            problems.append(f"{path}: content/import file is not on the allow-list (keep real content in private storage)")
    for path in sorted(allowed):
        if not (ROOT / path).exists():
            problems.append(f"allow-list names a file that no longer exists: {path} (remove the line)")
    gitignore = (ROOT / ".gitignore").read_text(encoding="utf-8")
    if "docs/content/hadith/_private/" not in gitignore:
        problems.append(".gitignore must ignore docs/content/hadith/_private/")
    for workflow in sorted((ROOT / ".github/workflows").glob("*.yml")):
        text = workflow.read_text(encoding="utf-8")
        for block in re.split(r"\n\s*- name:", text):
            if "upload-artifact" in block and HADITH_PATH.search(block):
                problems.append(f"{workflow.name}: uploads an artifact that may include hadith content")
            for line in block.splitlines():
                stripped = line.strip()
                if re.match(r"^(run:\s*)?(\|\s*)?(cat|head|tail|type|echo|print)\b", stripped) and HADITH_PATH.search(stripped):
                    problems.append(f"{workflow.name}: prints hadith content to the log: {stripped}")
    if problems:
        print("Private-content check FAILED:\n  " + "\n  ".join(problems))
        return 1
    print("Private-content check passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
