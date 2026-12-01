#!/usr/bin/env python3
"""What HadeethEnc's official files can and cannot give for each book.

Reads the two official CSV files and writes AGGREGATE reports only: counts,
record ids and file versions. No hadith wording is written, so the reports are
safe to keep in a public repository. It never writes an import file.

A book can only be imported when its chapters, numbering and edition come from
a source that has them. HadeethEnc is organised by topic, so this script
measures that instead of assuming it, then writes one coverage report per book.

Usage:
  python3 -I analyze_sources.py --ar ar.csv --en en.csv --out-dir .
"""
import argparse
import csv
import hashlib
import io
import json
import re
import sys
from collections import Counter
from pathlib import Path

PLACEHOLDERS = {"", "...", "…", "---", "-", "—"}
MARKS = re.compile("[ؐ-ًؚ-ٰٟۖ-ۭـ]")
# Opening formulas of divine speech. A hint to look at a narration, never proof.
DIVINE_SPEECH = re.compile(
    "يرويه عن ربه|عن ربه تبارك|يقول الله تعالى|قال الله تعالى|قال الله عز وجل|"
    "يقول الله عز وجل|قال الله تبارك|يقول الله تبارك")
FIELDS_AR = ["title", "hadith_text", "explanation", "word_meanings", "benefits", "grade", "takhrij"]
FIELDS_EN = ["title", "hadith_text", "explanation", "benefits", "grade", "takhrij"]


def norm(text: str) -> str:
    text = MARKS.sub("", text)
    text = re.sub("[أإآٱ]", "ا", text).replace("ى", "ي").replace("ة", "ه")
    return re.sub(r"\s+", " ", re.sub(r"[^\w\s]", " ", text)).strip()


def load(path: Path):
    raw = path.read_bytes()
    text = raw.decode("utf-8-sig")
    csv.field_size_limit(10**9)
    rows = list(csv.reader(io.StringIO(text)))
    header = next(i for i, r in enumerate(rows) if r and r[0] == "id")
    cols = rows[header]
    version = re.search(r"\(v([\d.]+)\)", "\n".join(r[0] for r in rows[:header] if r)) 
    updated = re.search(r"Last update: ([^\n(]+)", "\n".join(r[0] for r in rows[:header] if r))
    records = [dict(zip(cols, r)) for r in rows[header + 1:] if len(r) == len(cols)]
    return {
        "sha256": hashlib.sha256(raw).hexdigest(),
        "version": version.group(1) if version else None,
        "updated": updated.group(1).strip() if updated else None,
        "columns": cols,
        "records": records,
    }


def filled(value: str) -> bool:
    return value.strip() not in PLACEHOLDERS


def blocks(ids):
    ids = sorted(ids)
    out, start, prev = [], ids[0], ids[0]
    for i in ids[1:]:
        if i != prev + 1:
            out.append((start, prev))
            start = i
        prev = i
    out.append((start, prev))
    return out


def analyse(ar, en):
    ar_rec, en_rec = ar["records"], en["records"]
    ids_ar = {int(r["id"]) for r in ar_rec if r["id"].isdigit()}
    ids_en = {int(r["id"]) for r in en_rec if r["id"].isdigit()}
    fill = {f: sum(1 for r in ar_rec if filled(r.get(f, ""))) for f in FIELDS_AR}
    fill_en = {f: sum(1 for r in en_rec if filled(r.get(f, ""))) for f in FIELDS_EN}
    sources = Counter()
    for r in ar_rec:
        for m in re.findall(r"رواه ([^،.\n]{2,40})", r["takhrij"]):
            sources[m.strip()] += 1
    agreed = sorted(int(r["id"]) for r in ar_rec if "متفق عليه" in r["takhrij"] and r["id"].isdigit())
    divine = sorted(int(r["id"]) for r in ar_rec if r["id"].isdigit() and DIVINE_SPEECH.search(r["hadith_text"]))
    return {
        "arabic": {"records": len(ar_rec), "distinctIds": len(ids_ar), "filledFields": fill},
        "english": {"records": len(en_rec), "distinctIds": len(ids_en), "filledFields": fill_en},
        "idsOnlyInArabic": len(ids_ar - ids_en),
        "idsOnlyInEnglish": len(ids_en - ids_ar),
        "idBlocks": len(blocks(ids_ar)),
        "longestIdBlocks": sorted(blocks(ids_ar), key=lambda b: b[0] - b[1])[:5],
        "hasBookChapterOrNumberColumn": any(
            c in ar["columns"] + en["columns"] for c in ("book", "chapter", "number", "book_id", "chapter_id", "hadith_number")),
        "columns": {"ar": ar["columns"], "en": en["columns"]},
        "agreedUpon": agreed,
        "divineSpeechFormula": divine,
        "takhrijFirstSources": sources.most_common(8),
    }


def mentions(ar, en, names):
    """Records whose own fields name the book. Counts and ids, no wording."""
    found = {}
    for lang, data in (("ar", ar), ("en", en)):
        for needle in names[lang]:
            key = norm(needle) if lang == "ar" else needle.lower()
            for r in data["records"]:
                blob = " ".join(r.get(f, "") for f in ("title", "hadith_text", "explanation", "benefits", "grade", "takhrij", "word_meanings"))
                blob = norm(blob) if lang == "ar" else blob.lower()
                if key and key in blob:
                    found.setdefault(r["id"], set()).add(lang)
    return sorted(int(i) for i in found if i.isdigit())


def book_report(book, general, ar, en):
    extraction = None
    if book.get("extractionReport"):
        path = Path(__file__).resolve().parent / book["extractionReport"]
        if path.exists():
            extraction = json.loads(path.read_text(encoding="utf-8"))
    named = mentions(ar, en, book["names"])
    # For Qudsi: records whose own fields call them Qudsi, plus narrations that
    # open with a divine-speech formula. Candidates for a reviewer, nothing more.
    divine = sorted(set(general["divineSpeechFormula"]) | set(named)) if book["id"] == "qudsi" else []
    agreed = general["agreedUpon"] if book["id"] == "sahihayn-selected" else []
    importable = extraction is not None
    h = extraction["hadiths"] if extraction else {}
    return {
        "book": book["id"],
        "title": book["title"],
        "referenceEdition": extraction["source"]["url"] if extraction else None,
        "expectedCount": None,
        "importable": importable,
        "extraction": ({"report": book["extractionReport"], "hadiths": h["extracted"], "chapters": extraction["structure"]["chapters"],
                        "mainBookHeadings": extraction["structure"]["mainBookHeadings"], "arabicText": h["arabicText"],
                        "englishTranslation": h["englishTranslation"]} if extraction else None),
        "counts": {
            "expectedPerReferenceEdition": None,
            "available": h.get("extracted", 0),
            "matchedToEditionText": 0,
            "needMatching": extraction["shared"]["candidatesInHadeethEncNotLinked"] if extraction else 0,
            "missing": None,
            "candidatesNotMatched": len(divine) or len(agreed) or (extraction["shared"]["candidatesInHadeethEncNotLinked"] if extraction else 0),
            "recordsThatNameTheBook": len(named),
        },
        "coverage": {"arabicText": h.get("arabicText", 0), "englishTranslation": h.get("englishTranslation", 0),
                     "explanationAndBenefits": h.get("withBenefitsOrGuidance", 0), "wordMeanings": h.get("withWordMeanings", 0),
                     "takhrijGradeNarrator": h.get("takhrijArabic", 0)},
        "candidateIds": divine or agreed,
        "recordsThatNameTheBook": named,
        "needs": book["needs"],
        "sources": book["sources"],
        "review": {"scholarly": "not started", "language": "not started"},
        "blockers": blockers(book, named, divine, agreed, extraction),
    }


def blockers(book, named, divine, agreed, extraction=None):
    if extraction is not None:
        return ["Drafts only: the scholarly and language review has not started.",
                "The encyclopedia's approval scope has open questions (B-RS-1) and its correspondence must be filed privately.",
                "The site's own numbering has four numbers absent from its Arabic text, and nine hadiths have no English counterpart: see the report.",
                "HadeethEnc candidates and repeated narrations are listed for a reviewer and not linked or grouped."]
    out = [
        "No reference edition has been chosen. The owner and the reviewer must name the edition (publisher, editor, numbering) first.",
        "HadeethEnc's files have no book, chapter or number columns, so the book's order, chapters and numbering cannot be taken from them.",
        "No authorized source with the book's structure and text is available to this project yet.",
    ]
    if not named:
        out.append("None of HadeethEnc's records names this book, so there is no basis to link any record to it.")
    if book["id"] == "qudsi" and divine:
        out.append(f"{len(divine)} narrations are candidates (the publisher's own text calls them Qudsi, or they open with a divine-speech formula); whether each is a Qudsi hadith in a given collection is a scholarly decision. They are not imported.")
    if book["id"] == "sahihayn-selected" and agreed:
        out.append(f"{len(agreed)} records have the takhrij «agreed upon», but a selection chosen by us would be a new book without an editor, so none is imported.")
    if book["id"] == "riyad-as-salihin":
        out.append("The independent Riyad as-Salihin encyclopedia (riyadh.islamenc.com) has no published terms and is not used.")
    return out


def md_general(general, ar, en):
    lines = [
        "# HadeethEnc's official files: what they can give for the five books",
        "",
        f"**Arabic** v{ar['version']} (updated {ar['updated']}), SHA-256 `{ar['sha256']}`  ",
        f"**English** v{en['version']} (updated {en['updated']}), SHA-256 `{en['sha256']}`",
        "",
        "Counts and ids only; no hadith wording is written here.",
        "",
        "## Size and shape",
        f"- Arabic records: {general['arabic']['records']}; English records: {general['english']['records']}.",
        f"- Ids only in the Arabic file: {general['idsOnlyInArabic']}; only in the English file: {general['idsOnlyInEnglish']}.",
        f"- Columns, Arabic: `{', '.join(general['columns']['ar'])}`.",
        f"- Columns, English: `{', '.join(general['columns']['en'])}`.",
        f"- A column for book, chapter or number: **{'yes' if general['hasBookChapterOrNumberColumn'] else 'no'}**.",
        f"- The ids form {general['idBlocks']} separate blocks; none of them is labelled with a book.",
        "",
        "## Fields filled (Arabic file)",
    ]
    for f, n in general["arabic"]["filledFields"].items():
        lines.append(f"- `{f}`: {n} of {general['arabic']['records']}")
    lines += ["", "## Fields filled (English file)"]
    for f, n in general["english"]["filledFields"].items():
        lines.append(f"- `{f}`: {n} of {general['english']['records']}")
    lines += [
        "",
        "## Reading",
        "HadeethEnc is organised by topic (its API lists 493 topic categories and none is a book). Its files carry no edition, chapter or number of Riyad as-Salihin, Umdat al-Ahkam or Bulugh al-Maram, and none of its records names those books. So it cannot be the source of their order, chapters or numbering, and matching a record to a book by its opening words would be a guess.",
        "",
    ]
    return "\n".join(lines)


def md_book(rep):
    c = rep["counts"]
    t = rep["title"]
    if rep.get("extraction"):
        x = rep["extraction"]
        return "\n".join([
            f"# {t['ar']} — {t['en']}: coverage report", "",
            f"**Status:** extracted from the encyclopedia as **drafts**: {x['hadiths']} hadiths in {x['chapters']} chapters under {x['mainBookHeadings']} main-book headings; Arabic text {x['arabicText']}, English translation {x['englishTranslation']}. Nothing is approved or published.", "",
            f"Full report (structure, numbering, alignment, sharing, review): [{x['report']}]({x['report'].replace('.json', '.md')}).", "",
            "## Sources and licences"] + [f"- **{s['name']}**: {s['status']} — {s['why']}" for s in rep["sources"]] + ["", "## Blockers"] + [f"- {b}" for b in rep["blockers"]] + [
            "", "## Review", "Scholarly review: not started. Language review: not started.", ""])
    lines = [
        f"# {t['ar']} — {t['en']}: coverage report",
        "",
        "**Status:** not importable yet. Nothing was imported, approved or published.",
        "",
        "| Item | Value |",
        "|---|---|",
        "| Reference edition | **not chosen** |",
        "| Actual count per the reference edition | unknown until the edition is chosen |",
        f"| Hadiths available (matched to the edition's text) | {c['available']} |",
        f"| Matched to the original text | {c['matchedToEditionText']} |",
        f"| Need matching | {c['needMatching']} |",
        "| Missing | unknown (needs the edition's list) |",
        f"| Candidate records that are **not** matched | {c['candidatesNotMatched']} |",
        f"| HadeethEnc records that name this book | {c['recordsThatNameTheBook']} |",
        "| Arabic text coverage | 0 |",
        "| English translation coverage | 0 |",
        "| Explanation and benefits coverage | 0 |",
        "| Word meanings coverage | 0 |",
        "| Takhrij, grade and narrator coverage | 0 |",
        "| Scholarly review | not started |",
        "| Language review | not started |",
        "",
        "## What the book needs",
        rep["needs"] + ".",
        "",
        "## Sources and licences",
    ]
    for s in rep["sources"]:
        lines.append(f"- **{s['name']}**: {s['status']} — {s['why']}")
    lines += ["", "## Blockers"] + [f"- {b}" for b in rep["blockers"]]
    if rep["candidateIds"]:
        lines += ["", "## Candidate HadeethEnc ids (unmatched, for the reviewer)", "`" + ", ".join(str(i) for i in rep["candidateIds"][:60]) + ("`" if len(rep["candidateIds"]) <= 60 else ", …`") + f" ({len(rep['candidateIds'])} in the JSON report)"]
    lines += ["", "## When a source arrives",
              "Give the owner's private edition file to `match_book.py` (see README). Records match only when the whole normalised Arabic text is equal; an equal opening is reported as \"needs matching\" and is never linked.", ""]
    return "\n".join(lines)


def main(argv):
    p = argparse.ArgumentParser()
    p.add_argument("--ar", required=True, type=Path)
    p.add_argument("--en", required=True, type=Path)
    p.add_argument("--out-dir", required=True, type=Path)
    p.add_argument("--books", type=Path, default=Path(__file__).with_name("books.json"))
    args = p.parse_args(argv)
    ar, en = load(args.ar), load(args.en)
    general = analyse(ar, en)
    books = json.loads(args.books.read_text(encoding="utf-8"))["books"]
    out = args.out_dir
    out.mkdir(parents=True, exist_ok=True)
    meta = {"arabic": {k: ar[k] for k in ("version", "updated", "sha256")}, "english": {k: en[k] for k in ("version", "updated", "sha256")}}
    (out / "structure_analysis.json").write_text(json.dumps({"files": meta, **general}, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    (out / "structure_analysis.md").write_text(md_general(general, ar, en), encoding="utf-8")
    summary = ["# Coverage of the five remaining collections", "",
               "| Book | Importable now | Available | Candidates (unmatched) | Main blocker |", "|---|---|---|---|---|"]
    for book in sorted(books, key=lambda b: b["order"]):
        rep = book_report(book, general, ar, en)
        (out / f"coverage_{book['id']}.json").write_text(json.dumps({"files": meta, **rep}, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        (out / f"coverage_{book['id']}.md").write_text(md_book(rep), encoding="utf-8")
        summary.append(f"| [{book['title']['ar']} — {book['title']['en']}](coverage_{book['id']}.md) | {'drafts, not published' if rep['importable'] else 'no'} | {rep['counts']['available']} | {rep['counts']['candidatesNotMatched']} | {'review pending' if rep['importable'] else 'no edition and no structured authorized source'} |")
    summary += ["", "See [structure_analysis.md](structure_analysis.md) for what HadeethEnc's files contain.", ""]
    (out / "coverage_summary.md").write_text("\n".join(summary), encoding="utf-8")
    print(f"wrote reports for {len(books)} books to {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
