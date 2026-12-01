#!/usr/bin/env python3
"""Review worksheets for Madar Al-Huda's two editorial collections.

«Selected hadiths from al-Bukhari and Muslim» and «Qudsi hadiths» are collections made by
Madar Al-Huda, not copies of one printed book. This tool does NOT choose their contents. It
prepares what a scholarly reviewer needs to choose and to check each candidate:

  * a PRIVATE worksheet (CSV, with the wording) in --private-dir, one row per candidate, with
    flags that help the review: how the attribution is phrased, the publisher's grade, whether
    an English text and an explanation exist, and a duplicate group when two records have exactly
    the same Arabic text;
  * a PUBLIC aggregate report (counts and ids only, no wording) in --report-dir.

Nothing here is a selection. A record becomes part of a collection only when the reviewer marks it
in the worksheet and the owner imports it as a draft that then goes through the usual review.

Criteria written down for the reviewers (see editorial/README.md):
  Sahihayn candidates : the publisher's takhrij says «متفق عليه» (agreed upon) or names both
                        al-Bukhari and Muslim; records are listed, never counted as chosen.
  Qudsi candidates    : the publisher's own text calls the narration Qudsi, or the narration
                        opens with a divine-speech formula. A formula alone is weak evidence.
"""
import argparse
import csv
import io
import json
import re
import sys
from collections import Counter, defaultdict
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from match_book import PLACEHOLDERS, clean, ensure_private, load_csv, strict_key  # noqa: E402

MARKS = re.compile("[ؐ-ًؚ-ٰٟۖ-ۭـ]")
DIVINE = re.compile("يرويه عن ربه|عن ربه تبارك|يقول الله تعالى|قال الله تعالى|قال الله عز وجل|يقول الله عز وجل|قال الله تبارك|يقول الله تبارك")


def fold(text: str) -> str:
    return re.sub(r"\s+", " ", re.sub("[أإآٱ]", "ا", MARKS.sub("", text)).replace("ى", "ي").replace("ة", "ه")).strip()


def attribution(takhrij: str) -> str:
    """How the publisher phrases the attribution, as a label for the reviewer (not a ruling)."""
    t = fold(takhrij)
    if "متفق عليه" in t:
        return "agreed_upon"
    if "البخاري" in t and "مسلم" in t:
        return "both_named"
    if "البخاري" in t:
        return "bukhari_only"
    if "مسلم" in t:
        return "muslim_only"
    return "other"


def sahihayn_candidate(row) -> bool:
    return attribution(row.get("takhrij", "")) in ("agreed_upon", "both_named")


def qudsi_flags(row):
    named = any(k in fold(" ".join(row.get(f, "") for f in ("title", "hadith_text", "explanation", "benefits", "grade", "takhrij")))
                for k in ("الحديث القدسي", "حديث قدسي", "الاحاديث القدسيه"))
    formula = bool(DIVINE.search(row.get("hadith_text", "")))
    return named, formula


def build(ar_path: Path, en_path: Path, private_dir: Path, report_dir: Path) -> dict:
    ar, en = load_csv(ar_path), load_csv(en_path)
    rows = ar["rows"]
    dup = defaultdict(list)
    for hid, row in rows.items():
        dup[strict_key(clean(row.get("hadith_text")))].append(hid)
    group_of = {}
    for i, (key, ids) in enumerate((k, v) for k, v in dup.items() if len(v) > 1 and k):
        for hid in ids:
            group_of[hid] = f"dup-{i + 1}"

    def line(hid, row, extra):
        e = en["rows"].get(hid, {})
        return {"id": hid, "link": row.get("link", ""), "takhrij": clean(row.get("takhrij")), "grade": clean(row.get("grade")),
                "hasEnglish": bool(clean(e.get("hadith_text"))), "hasExplanation": bool(clean(row.get("explanation"))),
                "hasBenefits": bool(clean(row.get("benefits"))), "duplicateGroup": group_of.get(hid, ""), **extra,
                "text": clean(row.get("hadith_text")), "decision": "", "reviewerNote": ""}

    sahih = [line(h, r, {"attribution": attribution(r.get("takhrij", ""))}) for h, r in rows.items() if sahihayn_candidate(r)]
    qudsi = []
    for h, r in rows.items():
        named, formula = qudsi_flags(r)
        if named or formula:
            qudsi.append(line(h, r, {"namedQudsiByPublisher": named, "divineFormula": formula}))
    ensure_private(private_dir)
    private_dir.mkdir(parents=True, exist_ok=True)
    for name, data in (("sahihayn-candidates", sahih), ("qudsi-candidates", qudsi)):
        out = io.StringIO()
        w = csv.DictWriter(out, fieldnames=list(data[0].keys()) if data else ["id"])
        w.writeheader()
        w.writerows(data)
        (private_dir / f"{name}.csv").write_text(out.getvalue(), encoding="utf-8")
    report = {
        "files": {"ar": {"version": ar["version"], "sha256": ar["sha256"]}, "en": {"version": en["version"], "sha256": en["sha256"]}},
        "criteria": "docs/content/hadith/collections/editorial/README.md",
        "sahihayn": {"candidates": len(sahih), "byAttribution": dict(Counter(r["attribution"] for r in sahih)),
                     "withEnglish": sum(r["hasEnglish"] for r in sahih), "withExplanation": sum(r["hasExplanation"] for r in sahih),
                     "inDuplicateGroups": sum(1 for r in sahih if r["duplicateGroup"]),
                     "duplicateGroups": len({r["duplicateGroup"] for r in sahih if r["duplicateGroup"]}),
                     "ids": [int(r["id"]) for r in sahih if r["id"].isdigit()]},
        "qudsi": {"candidates": len(qudsi), "namedByPublisher": sum(r["namedQudsiByPublisher"] for r in qudsi),
                  "formulaOnly": sum(1 for r in qudsi if r["divineFormula"] and not r["namedQudsiByPublisher"]),
                  "both": sum(1 for r in qudsi if r["divineFormula"] and r["namedQudsiByPublisher"]),
                  "withEnglish": sum(r["hasEnglish"] for r in qudsi), "withExplanation": sum(r["hasExplanation"] for r in qudsi),
                  "ids": [int(r["id"]) for r in qudsi if r["id"].isdigit()]},
        "chosen": 0, "reviewStatus": {"scholarly": "not started", "language": "not started"},
    }
    report_dir.mkdir(parents=True, exist_ok=True)
    (report_dir / "editorial_candidates.json").write_text(json.dumps(report, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    return report


def main(argv) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--ar", required=True, type=Path)
    p.add_argument("--en", required=True, type=Path)
    p.add_argument("--private-dir", required=True, type=Path)
    p.add_argument("--report-dir", required=True, type=Path)
    args = p.parse_args(argv)
    report = build(args.ar, args.en, args.private_dir, args.report_dir)
    print(json.dumps({k: {x: y for x, y in v.items() if x != "ids"} for k, v in report.items() if k in ("sahihayn", "qudsi")}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
