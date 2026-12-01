#!/usr/bin/env python3
"""The Quran verse-count table exists in three languages (Python builder, PHP importer, Dart app). They must be identical:
114 surahs, 6236 verses. Fails when one is edited alone. (The Dart table is required once the app reads chapter verse references.)"""
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[4]
FILES = {
    "python": ROOT / "docs/content/hadith/collections/quran_verse_counts.py",
    "php": ROOT / "hosting/admin/hadith-quran.php",
    "dart": ROOT / "apps/mobile/lib/features/hadith/domain/quran_verse_counts.dart",
}


def table(path: Path):
    if not path.exists():
        return None
    text = path.read_text(encoding="utf-8")
    match = re.search(r"(?:VERSE_COUNTS|HADITH_VERSE_COUNTS|verseCounts)\s*=\s*[\[(]([\d,\s]+)[\])]", text)
    return [int(x) for x in re.findall(r"\d+", match.group(1))] if match else None


def dart_required() -> bool:
    records = ROOT / "apps/mobile/lib/features/hadith/domain/hadith_records.dart"
    return records.exists() and "HadithQuranRef" in records.read_text(encoding="utf-8")


def main() -> int:
    tables = {name: table(path) for name, path in FILES.items()}
    problems = []
    for name, t in tables.items():
        if t is None and (name != "dart" or dart_required()):
            problems.append(f"{name}: table missing or unreadable ({FILES[name].relative_to(ROOT)})")
    present = {n: t for n, t in tables.items() if t is not None}
    for name, t in present.items():
        if len(t) != 114 or sum(t) != 6236:
            problems.append(f"{name}: expected 114 surahs and 6236 verses, found {len(t)} and {sum(t)}")
    if len({tuple(t) for t in present.values()}) > 1:
        problems.append("the tables differ: " + ", ".join(sorted(present)))
    if problems:
        print("Quran verse tables FAILED:\n  " + "\n  ".join(problems))
        return 1
    print("Quran verse tables agree (" + ", ".join(sorted(present)) + ")")
    return 0


if __name__ == "__main__":
    sys.exit(main())
