#!/usr/bin/env python3
"""Matches a book's edition list against HadeethEnc's official files.

For when the owner has an AUTHORIZED, structured edition of a book (its
chapters, numbering and the Arabic text of each hadith) and keeps it PRIVATE.
The edition file is never committed. This script:

  * links an edition hadith to a HadeethEnc record only when the whole
    normalised Arabic text is EQUAL ("matched");
  * reports a record that merely starts the same way, or is very similar, as
    "needs matching": it is NOT linked and NOT imported;
  * reports the rest as "missing";
  * writes the book's structure (chapters, numbers, order, edition) from the
    edition file only, never from HadeethEnc, and never changes any wording.

Outputs go to --private-dir (git-ignored; several files of at most 200 items each, import them in order) except the aggregate coverage report
(--report-dir), which has counts and ids only.

Edition file (JSON):
  {"book": {"id", "title": {"ar","en"}, "author": {"ar","en"}, "edition": "...",
            "expectedCount": N, "sortOrder": N},
   "source": {"name": "...", "licence": "..."},
   "chapters": [{"id", "title": {"ar","en"}, "sortOrder": N}],
   "entries": [{"number": "1", "chapterId": "...", "order": 1, "text": "<Arabic>"}]}

Usage:
  python3 -I match_book.py --edition edition.json --ar ar.csv --en en.csv \
      --private-dir ../_private --report-dir .
"""
import argparse
import csv
import io
import json
import re
import sys
from difflib import SequenceMatcher
from pathlib import Path

PLACEHOLDERS = {"", "...", "…", "---", "-", "—"}
MARKS = re.compile("[ؐ-ًؚ-ٰٟۖ-ۭـ]")
IMPORT_MAX_ITEMS = 200
OPENING_WORDS = 6
SIMILAR = 0.85


def norm(text: str) -> str:
    text = MARKS.sub("", text)
    text = re.sub("[أإآٱ]", "ا", text).replace("ى", "ي").replace("ة", "ه")
    return re.sub(r"\s+", " ", re.sub(r"[^\w\s]", " ", text)).strip()


def load(path: Path):
    csv.field_size_limit(10**9)
    rows = list(csv.reader(io.StringIO(path.read_bytes().decode("utf-8-sig"))))
    header = next(i for i, r in enumerate(rows) if r and r[0] == "id")
    cols = rows[header]
    meta = "\n".join(r[0] for r in rows[:header] if r)
    version = re.search(r"\(v([\d.]+)\)", meta)
    return (version.group(1) if version else "", [dict(zip(cols, r)) for r in rows[header + 1:] if len(r) == len(cols)])


def clean(value: str) -> str:
    value = (value or "").strip()
    return "" if value in PLACEHOLDERS else value


def lines(value):
    return [line.strip() for line in clean(value).splitlines() if clean(line)]


def words(value):
    """«word : meaning» lines; a line without that form is left out, not guessed."""
    out = []
    for line in lines(value):
        head, sep, tail = line.partition(":")
        if sep and head.strip() and tail.strip():
            out.append((head.strip(), tail.strip()))
    return out


def benefits(ar_lines, en_lines):
    """Paired only when both languages have the same number of lines AND the
    caller accepts it; equal counts do not prove the lines correspond, so the
    safe form keeps every line as its own item."""
    return ([{"text": {"ar": x, "en": ""}, "sourceId": "hadeethenc"} for x in ar_lines]
            + [{"text": {"ar": "", "en": y}, "sourceId": "hadeethenc"} for y in en_lines])


def classify(entry_text, index, records):
    """Returns (status, hadeethenc id or None, detail)."""
    key = norm(entry_text)
    if not key:
        return "missing", None, "edition text is empty"
    exact = index.get(key, [])
    if len(exact) == 1:
        return "matched", exact[0], "whole text equal"
    if len(exact) > 1:
        return "needs_matching", None, "several records have this text; the reviewer picks the narration"
    head = " ".join(key.split()[:OPENING_WORDS])
    starts = [r["id"] for r, k in records if k.startswith(head)] if head else []
    if starts:
        return "needs_matching", None, f"{len(starts)} record(s) start the same way; same opening is not same narration"
    best = None
    for r, k in records:
        if abs(len(k) - len(key)) > 0.25 * len(key):
            continue
        ratio = SequenceMatcher(None, key, k).quick_ratio()
        if ratio >= SIMILAR and SequenceMatcher(None, key, k).ratio() >= SIMILAR:
            best = r["id"]
            break
    if best:
        return "needs_matching", None, "very similar wording; a different narration is possible"
    return "missing", None, "no record with this text"


def main(argv):
    p = argparse.ArgumentParser()
    p.add_argument("--edition", required=True, type=Path)
    p.add_argument("--ar", required=True, type=Path)
    p.add_argument("--en", required=True, type=Path)
    p.add_argument("--private-dir", required=True, type=Path)
    p.add_argument("--report-dir", required=True, type=Path)
    args = p.parse_args(argv)
    edition = json.loads(args.edition.read_text(encoding="utf-8"))
    ver_ar, ar = load(args.ar)
    ver_en, en = load(args.en)
    en_by_id = {r["id"]: r for r in en}
    records = [(r, norm(r["hadith_text"])) for r in ar]
    index = {}
    for r, k in records:
        index.setdefault(k, []).append(r["id"])
    book = edition["book"]
    results, items = [], []
    for e in sorted(edition["entries"], key=lambda x: x["order"]):
        status, hid, detail = classify(e["text"], index, records)
        results.append({"number": e["number"], "order": e["order"], "status": status, "hadeethencId": hid, "detail": detail})
        if status != "matched":
            continue
        a = next(r for r, _ in records if r["id"] == hid)
        b = en_by_id.get(hid, {})
        record = {
            "stableId": f"hadeethenc:{hid}", "legacyId": hid,
            "title": {"ar": clean(a["title"]), "en": clean(b.get("title", ""))},
            "text": {"ar": clean(a["hadith_text"]), "en": clean(b.get("hadith_text", ""))},
            "explanation": {"ar": clean(a["explanation"]), "en": clean(b.get("explanation", ""))},
            "takhrij": {"ar": clean(a["takhrij"]), "en": clean(b.get("takhrij", ""))},
            "gradings": [{"grade": {"ar": clean(a["grade"]), "en": clean(b.get("grade", ""))}, "sourceId": "hadeethenc"}]
            if clean(a["grade"]) or clean(b.get("grade", "")) else [],
            "benefits": benefits(lines(a["benefits"]), lines(b.get("benefits", ""))),
            "words": [{"word": w, "meaning": {"ar": m, "en": ""}, "sourceId": "hadeethenc"} for w, m in words(a["word_meanings"])],
            "references": [], "topics": [],
            "sources": {"text": "hadeethenc", "translation": "hadeethenc", "explanation": "hadeethenc"},
            "sourceVersion": f"ar {ver_ar} · en {ver_en}",
            "entries": [{"bookId": book["id"], "chapterId": e.get("chapterId"), "number": e["number"], "order": e["order"], "edition": book["edition"]}],
        }
        items.append({"kind": "hadith", "operation": "upsert", "record": record})
    total = len(edition["entries"])
    count = lambda s: sum(1 for r in results if r["status"] == s)
    report = {
        "book": book["id"], "edition": book["edition"], "expectedCount": book.get("expectedCount"),
        "entriesInEdition": total, "matched": count("matched"), "needMatching": count("needs_matching"), "missing": count("missing"),
        "arabicText": sum(1 for i in items if i["record"]["text"]["ar"]),
        "englishTranslation": sum(1 for i in items if i["record"]["text"]["en"]),
        "explanation": sum(1 for i in items if i["record"]["explanation"]["ar"] or i["record"]["explanation"]["en"]),
        "benefits": sum(1 for i in items if i["record"]["benefits"]),
        "wordMeanings": sum(1 for i in items if i["record"]["words"]),
        "takhrij": sum(1 for i in items if i["record"]["takhrij"]["ar"]),
        "grade": sum(1 for i in items if i["record"]["gradings"]),
        "source": edition.get("source"), "files": {"ar": ver_ar, "en": ver_en},
        "reviewStatus": {"scholarly": "not started", "language": "not started"},
        "results": [{k: v for k, v in r.items() if k != "detail"} for r in results],
    }
    args.private_dir.mkdir(parents=True, exist_ok=True)
    args.report_dir.mkdir(parents=True, exist_ok=True)
    book_item = {"kind": "book", "operation": "upsert", "record": {
        "id": book["id"], "title": book["title"], "author": book.get("author", {"ar": "", "en": ""}),
        "sortOrder": book.get("sortOrder", 1), "expectedCount": total, "edition": book["edition"]}}
    # The dashboard accepts at most 200 items per import, so a book is written as several files, in order.
    # The first one carries the book itself.
    files = []
    pending = [book_item] + items
    for number, start in enumerate(range(0, len(pending), IMPORT_MAX_ITEMS), start=1):
        name = f"{book['id']}.import.{number:03d}.json"
        envelope = {"schemaVersion": 1, "items": pending[start:start + IMPORT_MAX_ITEMS]}
        (args.private_dir / name).write_text(json.dumps(envelope, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
        files.append(name)
    report["importFiles"] = len(files)
    (args.report_dir / f"match_{book['id']}.json").write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(f"{book['id']}: {report['matched']} matched, {report['needMatching']} need matching, {report['missing']} missing of {total}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
