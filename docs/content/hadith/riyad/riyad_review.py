#!/usr/bin/env python3
"""Reviewer worksheets for the Riyad as-Salihin extraction. Reads the parsed pages (no network) and writes

  * PRIVATE worksheets (outside the repository): the four numbers absent from the source, English texts that are missing, numbers that
    were repaired, sections whose owner is ambiguous (kept out of every hadith until a reviewer assigns them), and blocks that could not
    be attached to any place;
  * a PUBLIC aggregate (counts and numbers only, never wording) for the repository.

Nothing is imported or changed by this tool. The check against a SunnahSource download of the same book (does it have the numbers
the encyclopedia lacks, and the English it lacks?) is `sunnahsource.py check-worksheets`, which reads these worksheets.

  python3 -I riyad_review.py --work <private work> --out <private review dir> --public <repo folder>
"""
import argparse
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import riyad_edition as ed  # noqa: E402


def private_check(path: Path) -> None:
    here = Path(__file__).resolve()
    for parent in [path.resolve(), *path.resolve().parents]:
        if (parent / ".git").exists() and not (path.resolve() == parent):
            raise SystemExit(f"{path} is inside a git checkout; private worksheets go outside the repository")


def collect(work: Path):
    ar, en = ed.load_pages(work, "ar"), ed.load_pages(work, "en")
    anomalies = []
    ed.repair_numbers(ar, "ar", anomalies)
    ed.repair_numbers(en, "en", anomalies)
    return ar, en, anomalies


def worksheets(ar, en, anomalies):
    numbers = sorted(h["number"] for p in ar.values() for h in p["hadiths"])
    present = set(numbers)
    top = max(numbers)
    absent = [n for n in range(1, top + 1) if n not in present]
    missing = []
    for n in absent:
        before = max((x for x in numbers if x < n), default=None)
        after = min((x for x in numbers if x > n), default=None)
        pages = sorted({page for page, d in ar.items() for h in d["hadiths"] if h["number"] in (before, after)})
        missing.append({"number": n, "previousNumber": before, "nextNumber": after, "arabicPages": pages})
    english_missing, chapter_mismatch = [], []
    for page, d in sorted(ar.items()):
        e = en.get(page)
        if not d["hadiths"]:
            continue
        if e is None:
            english_missing += [{"number": h["number"], "page": page, "reason": "no English page"} for h in d["hadiths"]]
            continue
        if e["chapterNumber"] != d["chapterNumber"]:
            chapter_mismatch.append({"page": page, "arabicChapter": d["chapterNumber"], "englishChapter": e["chapterNumber"]})
            english_missing += [{"number": h["number"], "page": page, "reason": "chapter number differs between the languages"} for h in d["hadiths"]]
            continue
        counts = {}
        for h in e["hadiths"]:
            counts[h["number"]] = counts.get(h["number"], 0) + 1
        for h in d["hadiths"]:
            if counts.get(h["number"], 0) != 1:
                english_missing.append({"number": h["number"], "page": page, "reason": "no single English hadith with this printed number"
                                        if not counts.get(h["number"]) else "the English page repeats this number"})
    repairs = [dict(a) for a in anomalies if a.get("resolved") and a.get("printed") != a.get("used")]
    unresolved = [dict(a) for a in anomalies if not a.get("resolved")]
    ambiguous, unattached = [], []
    for lang, pages in (("ar", ar), ("en", en)):
        for page, d in sorted(pages.items()):
            run_numbers = [h["number"] for h in d["hadiths"]]
            for h in d["hadiths"]:
                for u in h.get("unassigned", []):
                    ambiguous.append({"lang": lang, "page": page, "numberOfLastHadithInRun": h["number"], "section": u["kind"], "label": u["label"],
                                      "items": len(u["items"]), "hadithsInRun": u["candidatesInRun"],
                                      "candidateNumbers": run_numbers[max(0, run_numbers.index(h["number"]) - u["candidatesInRun"] + 1): run_numbers.index(h["number"]) + 1]})
            for u in d.get("unattachedAt", []):
                after = d["hadiths"][u["after"] - 1]["number"] if 0 < u["after"] <= len(d["hadiths"]) else None
                unattached.append({"lang": lang, "page": page, "afterHadithNumber": after, "kind": u["kind"]})
    return {"missingNumbers": missing, "englishMissing": english_missing, "chapterNumberMismatch": chapter_mismatch, "numberRepairs": repairs,
            "numberAnomaliesUnresolved": unresolved, "ambiguousSections": ambiguous, "unattachedBlocks": unattached, "highestNumber": top, "hadiths": len(numbers)}


def main(argv) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--work", required=True, type=Path)
    p.add_argument("--out", required=True, type=Path)
    p.add_argument("--public", required=True, type=Path)
    a = p.parse_args(argv)
    private_check(a.out)
    ar, en, anomalies = collect(a.work)
    sheets = worksheets(ar, en, anomalies)
    a.out.mkdir(parents=True, exist_ok=True)
    for name, rows in sheets.items():
        if isinstance(rows, list):
            (a.out / f"{name}.json").write_text(json.dumps(rows, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    kinds = {}
    for x in sheets["ambiguousSections"]:
        kinds[x["section"]] = kinds.get(x["section"], 0) + 1
    public = {"book": "riyad-as-salihin", "note": "counts and numbers only; the worksheets with context are private",
              "hadiths": sheets["hadiths"], "highestPrintedNumber": sheets["highestNumber"],
              "missingNumbers": [m["number"] for m in sheets["missingNumbers"]],
              "englishMissing": {"count": len(sheets["englishMissing"]), "numbers": [x["number"] for x in sheets["englishMissing"]]},
              "chapterNumberMismatch": [x["page"] for x in sheets["chapterNumberMismatch"]],
              "numberRepairs": [{"lang": r["lang"], "page": r["page"], "printed": r["printed"], "used": r["used"]} for r in sheets["numberRepairs"]],
              "numberAnomaliesUnresolved": len(sheets["numberAnomaliesUnresolved"]),
              "ambiguousSections": {"total": len(sheets["ambiguousSections"]), "byLanguage": {l: sum(1 for x in sheets["ambiguousSections"] if x["lang"] == l) for l in ("ar", "en")},
                                    "bySection": kinds, "keptOutOfEveryHadith": True},
              "unattachedBlocks": {"total": len(sheets["unattachedBlocks"]), "byLanguage": {l: sum(1 for x in sheets["unattachedBlocks"] if x["lang"] == l) for l in ("ar", "en")}}}
    (a.public / "review_riyad-as-salihin.json").write_text(json.dumps(public, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    print(json.dumps({k: v for k, v in public.items() if k != "note"}, ensure_ascii=False)[:1500])
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
