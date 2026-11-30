#!/usr/bin/env python3
"""Builds the draft import for «الأربعون النووية» from HadeethEnc's official files.

Inputs are the two official CSV downloads (Arabic and English) that
HadeethEnc publishes at
  https://hadeethenc.com/ar/browse/download/ar/csv
  https://hadeethenc.com/en/browse/download/en/csv
Their terms (and the written approval recorded in
docs/hadith/SOURCES_AND_LICENSES.md) require the content to stay unmodified,
the publisher and version to be named, and the version header of the files to
be kept. This script therefore copies fields verbatim (leading and trailing
whitespace trimmed, nothing else), writes the versions it read into every
record, and leaves a field empty when the files do not give it. Placeholders
the files use for "nothing here" ("...", "---", "-") are treated as empty.
It writes drafts only: review, approval and publication are human steps in the
dashboard.

Usage:
  python3 -I build_payload.py --ar ar.csv --en en.csv --out-dir .

Outputs (in --out-dir):
  nawawi40.import.json      import envelope: the book and 42 hadith drafts
  nawawi40.source.json      the source record the owner registers first
  coverage_report.json/.md  what each hadith has, and what it lacks
"""
import argparse
import csv
import hashlib
import io
import json
import re
import sys
from pathlib import Path

BOOK_ID = "nawawi-40"
SOURCE_ID = "hadeethenc"
PLACEHOLDERS = {"", "...", "…", "---", "-", "—"}

# Number in the forty (conventional order) -> HadeethEnc id.
#
# Ids 66510–66541 are HadeethEnc's dedicated series for this collection:
# its wording names each narrator as the collection does and its takhrij is
# the collection's own. The others are HadeethEnc's general entries for the
# same narration, found by their opening words and takhrij. Whether those
# wordings equal the printed collection's is for the reviewer to confirm.
MAP = [
    (1, 66511), (2, 4563), (3, 66512), (4, 66513), (5, 66514), (6, 66515),
    (7, 66516), (8, 4211), (9, 66517), (10, 66518), (11, 66519), (12, 65255),
    (13, 66520), (14, 4714), (15, 5437), (16, 4709), (17, 66521), (18, 4302),
    (19, 66522), (20, 66523), (21, 66524), (22, 66525), (23, 66526), (24, 4810),
    (25, 4558), (26, 66527), (27, 66540), (28, 66529), (29, 66530), (30, 66510),
    (31, 4307), (32, 66531), (33, 66532), (34, 65001), (35, 4706), (36, 4801),
    (37, 66533), (38, 66534), (39, 4216), (40, 4704), (41, 66535), (42, 5456),
]
SERIES = range(66510, 66542)


def load(path: Path):
    raw = path.read_bytes()
    text = raw.decode("utf-8-sig")
    csv.field_size_limit(10**9)
    rows = list(csv.reader(io.StringIO(text)))
    header = next(i for i, r in enumerate(rows) if r and r[0] == "id")
    columns = rows[header]
    data = {r[0]: dict(zip(columns, r)) for r in rows[header + 1:] if len(r) == len(columns)}
    notice = rows[0][0]
    match = re.search(r"Last update: ([0-9: -]+) \(v([0-9.]+)\)", notice)
    if not match or "hadeethenc.com" not in notice:
        sys.exit(f"{path.name}: the publisher's version header is missing; refusing to continue")
    return {"sha256": hashlib.sha256(raw).hexdigest(), "version": match.group(2),
            "updated": match.group(1).strip(), "columns": columns, "rows": data, "notice": notice}


def clean(value):
    value = (value or "").strip()
    return "" if value in PLACEHOLDERS else value


def lines(value):
    return [line.strip() for line in clean(value).splitlines() if clean(line)]


def words(value):
    """«word : meaning» lines. A line without a colon is kept as a word with no meaning,
    which the record validator rejects, so it is reported instead of guessed at."""
    out, odd = [], []
    for line in lines(value):
        head, sep, tail = line.partition(":")
        if sep and head.strip() and tail.strip():
            out.append((head.strip(), tail.strip()))
        else:
            odd.append(line)
    return out, odd


def build(ar, en):
    version = f"ar {ar['version']} · en {en['version']}"
    items, report = [], []
    for number, hid in MAP:
        key = str(hid)
        a, e = ar["rows"].get(key), en["rows"].get(key)
        if a is None:
            sys.exit(f"hadith {number}: id {hid} is not in the Arabic file")
        notes, odd = [], []
        if e is None:
            notes.append("no row in the English file: no translation, English explanation or benefits")
            e = {}
        title = {"ar": clean(a["title"]), "en": clean(e.get("title"))}
        text = {"ar": clean(a["hadith_text"]), "en": clean(e.get("hadith_text"))}
        explanation = {"ar": clean(a["explanation"]), "en": clean(e.get("explanation"))}
        takhrij = {"ar": clean(a["takhrij"]), "en": clean(e.get("takhrij"))}
        grade = {"ar": clean(a["grade"]), "en": clean(e.get("grade"))}
        ben_ar, ben_en = lines(a["benefits"]), lines(e.get("benefits", ""))
        if len(ben_ar) == len(ben_en):
            benefits = [{"text": {"ar": x, "en": y}, "sourceId": SOURCE_ID} for x, y in zip(ben_ar, ben_en)]
        else:
            # Never pair lines that may not correspond.
            benefits = [{"text": {"ar": x, "en": ""}, "sourceId": SOURCE_ID} for x in ben_ar] + [
                {"text": {"ar": "", "en": y}, "sourceId": SOURCE_ID} for y in ben_en]
            notes.append(f"benefits: {len(ben_ar)} Arabic and {len(ben_en)} English lines, kept as separate items")
        pairs, odd = words(a["word_meanings"])
        if odd:
            notes.append(f"word meanings: {len(odd)} line(s) without a 'word : meaning' form were not imported")
        record = {
            "stableId": f"hadeethenc:{hid}", "legacyId": key, "title": title, "text": text,
            "explanation": explanation, "takhrij": takhrij,
            "sources": {"text": SOURCE_ID, "translation": SOURCE_ID, "explanation": SOURCE_ID},
            "sourceVersion": version, "references": [],
            "gradings": [{"grade": grade, "sourceId": SOURCE_ID}] if grade["ar"] or grade["en"] else [],
            "benefits": benefits,
            "words": [{"word": w, "meaning": {"ar": m, "en": ""}, "sourceId": SOURCE_ID} for w, m in pairs],
            "topics": [],
            "entries": [{"bookId": BOOK_ID, "chapterId": None, "number": str(number), "order": number, "edition": ""}],
        }
        for lang, value in takhrij.items():
            # The files cut some long values at 200 characters; kept as given, reported.
            if len(value) >= 200 and not value.rstrip().endswith((".", "؛", "،")):
                notes.append(f"takhrij ({lang}) looks cut off in the official file ({len(value)} characters); kept verbatim, to be reported to the publisher")
        for field, label in [(text["ar"], "Arabic text"), (grade["ar"] or grade["en"], "grade"), (takhrij["ar"] or takhrij["en"], "takhrij")]:
            if not field:
                notes.append(f"missing: {label}")
        items.append({"kind": "hadith", "operation": "upsert", "record": record})
        report.append({
            "number": number, "hadeethencId": hid, "link": a["link"],
            "match": "HadeethEnc series for this collection (ids 66510–66541)" if hid in SERIES
            else "general HadeethEnc entry for the same narration; wording to be confirmed against the printed text",
            "arabicText": bool(text["ar"]), "englishText": bool(text["en"]),
            "explanation": {"ar": bool(explanation["ar"]), "en": bool(explanation["en"])},
            "benefits": {"ar": len(ben_ar), "en": len(ben_en)},
            "wordMeanings": {"ar": len(pairs), "en": 0},
            "grade": {"ar": grade["ar"], "en": grade["en"]},
            "takhrij": {"ar": bool(takhrij["ar"]), "en": bool(takhrij["en"])},
            "notes": notes,
        })
    book = {
        "id": BOOK_ID, "slug": "nawawi-40",
        "title": {"ar": "الأربعون النووية", "en": "Al-Nawawi's Forty Hadith"},
        "author": {"ar": "الإمام النووي", "en": "Imam al-Nawawi"},
        "description": {"ar": "", "en": ""},
        "edition": "الترتيب المتداول (42 حديثًا)", "sortOrder": 1, "expectedCount": 42, "visibility": "visible",
    }
    payload = {"schemaVersion": 1, "items": [{"kind": "book", "operation": "upsert", "record": book}] + items}
    source = {
        "id": SOURCE_ID,
        "name": {"ar": "موسوعة الأحاديث النبوية (HadeethEnc.com)", "en": "Encyclopedia of Translated Prophetic Hadiths (HadeethEnc.com)"},
        "publisher": "HadeethEnc.com", "url": "https://hadeethenc.com",
        "license": "Republication permitted under the publisher's published conditions: no modification, publisher and source named, version stated. Written approval for offline use inside the app received by the owner (see docs/hadith/SOURCES_AND_LICENSES.md).",
        "version": version, "redistribution": "allowed", "modification": "forbidden",
        "credit": {"ar": "موسوعة الأحاديث النبوية (HadeethEnc.com)", "en": "HadeethEnc.com — Encyclopedia of Translated Prophetic Hadiths"},
        "notes": "Official files: " + f"ar v{ar['version']} (updated {ar['updated']}), en v{en['version']} (updated {en['updated']}).",
    }
    return payload, source, report


def summarize(report):
    total = len(report)
    count = lambda f: sum(1 for r in report if f(r))
    return {
        "hadiths": total,
        "arabicText": count(lambda r: r["arabicText"]), "englishText": count(lambda r: r["englishText"]),
        "explanationAr": count(lambda r: r["explanation"]["ar"]), "explanationEn": count(lambda r: r["explanation"]["en"]),
        "withBenefits": count(lambda r: r["benefits"]["ar"] or r["benefits"]["en"]),
        "withWordMeaningsAr": count(lambda r: r["wordMeanings"]["ar"]), "withWordMeaningsEn": 0,
        "withGrade": count(lambda r: r["grade"]["ar"] or r["grade"]["en"]),
        "withTakhrij": count(lambda r: r["takhrij"]["ar"] or r["takhrij"]["en"]),
        "fromSeries": count(lambda r: r["hadeethencId"] in SERIES),
        "needWordingCheck": count(lambda r: r["hadeethencId"] not in SERIES),
    }


def markdown(summary, report, ar, en):
    yes = lambda v: "✓" if v else "—"
    out = [
        "# الأربعون النووية — تقرير التغطية / Coverage report", "",
        f"المصدر: ملفات HadeethEnc الرسمية — العربية v{ar['version']} (SHA-256 `{ar['sha256'][:16]}…`) والإنجليزية v{en['version']} (SHA-256 `{en['sha256'][:16]}…`).",
        "الحالة: **مسودات للاستيراد فقط**. لا اعتماد ولا نشر قبل المراجعة الشرعية واللغوية.", "",
        "## الملخص", "",
        f"- الأحاديث: **{summary['hadiths']} من 42**",
        f"- النص العربي: {summary['arabicText']} · الترجمة الإنجليزية: {summary['englishText']}",
        f"- الشرح عربي: {summary['explanationAr']} · إنجليزي: {summary['explanationEn']}",
        f"- أحاديث لها فوائد: {summary['withBenefits']}",
        f"- أحاديث لها معاني كلمات: عربي {summary['withWordMeaningsAr']} · إنجليزي {summary['withWordMeaningsEn']}",
        f"- الدرجة: {summary['withGrade']} · التخريج: {summary['withTakhrij']}",
        f"- من سلسلة HadeethEnc المخصصة لهذه المجموعة: {summary['fromSeries']} · تحتاج مطابقة اللفظ مع النص المطبوع: {summary['needWordingCheck']}", "",
        "## ما لا يقدّمه المصدر (لم يُستكمل بمحتوى من عندنا)", "",
        "- **معاني الكلمات:** الملف يضع علامة «...» أو «---» حيث لا معنى، فلا معاني إلا حيث ذكرها المصدر. لا ملف إنجليزي لمعاني الكلمات.",
        "- **من حكم على الحديث:** المصدر يذكر الدرجة دون اسم العالم، وتُنسب إلى المصدر. يضيف المراجع اسم العالم إن لزم.",
        "- **الراوي:** لا حقل مستقل في الملف؛ اسمه ضمن مطلع نص الحديث.",
        "- **الطبعة:** الترقيم هو الترتيب المتداول للأحاديث الاثنين والأربعين. يؤكد المراجع الطبعة المعتمدة.", "",
        "## تفصيل كل حديث", "",
        "| # | معرّف HadeethEnc | عربي | إنجليزي | شرح ع | شرح en | فوائد ع/E | كلمات | الدرجة | التخريج | ملاحظات |",
        "|--:|--:|:-:|:-:|:-:|:-:|:-:|:-:|---|:-:|---|",
    ]
    for r in report:
        out.append("| {n} | [{i}]({l}) | {a} | {e} | {xa} | {xe} | {ba}/{be} | {w} | {g} | {t} | {no} |".format(
            n=r["number"], i=r["hadeethencId"], l=r["link"], a=yes(r["arabicText"]), e=yes(r["englishText"]),
            xa=yes(r["explanation"]["ar"]), xe=yes(r["explanation"]["en"]), ba=r["benefits"]["ar"], be=r["benefits"]["en"],
            w=r["wordMeanings"]["ar"], g=r["grade"]["ar"] or r["grade"]["en"] or "—", t=yes(r["takhrij"]["ar"] or r["takhrij"]["en"]),
            no="؛ ".join(([] if r["hadeethencId"] in SERIES else ["لفظ يُطابَق مع المطبوع"]) + r["notes"]) or "—"))
    return "\n".join(out) + "\n"


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--ar", type=Path, required=True)
    p.add_argument("--en", type=Path, required=True)
    p.add_argument("--out-dir", type=Path, default=Path("."))
    args = p.parse_args()
    ar, en = load(args.ar), load(args.en)
    payload, source, report = build(ar, en)
    summary = summarize(report)
    out = args.out_dir
    out.mkdir(parents=True, exist_ok=True)
    dump = lambda v: json.dumps(v, ensure_ascii=False, indent=2) + "\n"
    (out / "nawawi40.import.json").write_text(dump(payload), encoding="utf-8")
    (out / "nawawi40.source.json").write_text(dump(source), encoding="utf-8")
    (out / "coverage_report.json").write_text(dump({
        "files": {"ar": {"version": ar["version"], "updated": ar["updated"], "sha256": ar["sha256"]},
                  "en": {"version": en["version"], "updated": en["updated"], "sha256": en["sha256"]}},
        "summary": summary, "hadiths": report}), encoding="utf-8")
    (out / "coverage_report.md").write_text(markdown(summary, report, ar, en), encoding="utf-8")
    print(json.dumps(summary, ensure_ascii=False))


if __name__ == "__main__":
    main()
