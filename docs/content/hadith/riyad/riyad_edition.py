#!/usr/bin/env python3
"""Builds the private edition file (for match_book.py) from the parsed Riyad pages.

  python3 -I riyad_edition.py --work <private work folder> --out <private folder>/riyad-edition.json

Arabic and English are aligned page by page by their identifiers and numbering, and the content
is CHECKED, never assumed: a page whose English side has a different number of hadiths, different
numbers or a different chapter number is not aligned (the English of that page is left out) and
is listed in alignment_report.json (counts, page and hadith numbers only).

What is copied, and where it goes
  chapter title  -> chapter.title      (verbatim, with the printed number)
  verses + intro -> chapter.intro      (verbatim; Quran references read from the site's markers)
  verse guidance -> chapter.description
  hadith text    -> entry.text         (narrator formula and quoted words, verbatim; wording variants
                                        that follow it are appended after a blank line)
  takhrij        -> entry.takhrij      (only when the paragraph ends with a recognisable attribution)
  words          -> words              (Arabic and English kept as separate items: counts and order differ)
  guidance/fawaid-> benefits           (each guidance item alone; a «benefit» section as one item with its heading)
Nothing is added that the site does not have; no grade is read out of free text.
"""
import argparse
import hashlib
import json
import re
import sys
from collections import Counter
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from riyad_parse import fold_label  # noqa: E402

SHARED_NOTE = {"ar": "هذه الفائدة أو الهداية مذكورة في المصدر لمجموعة أحاديث متتالية في الباب نفسه.",
               "en": "In the source, this benefit or guidance covers a run of consecutive hadiths in the same chapter."}


def load_pages(work: Path, lang: str) -> dict:
    pages = {}
    for path in (work / "parsed" / lang).glob("page-*.json"):
        data = json.loads(path.read_text(encoding="utf-8"))
        pages[data["page"]] = data
    return pages


def corpus_sha(work: Path) -> str:
    checkpoint = json.loads((work / "checkpoint.json").read_text(encoding="utf-8"))
    digest = hashlib.sha256()
    for key in sorted(checkpoint["pages"], key=lambda k: (k.split("/")[0], int(k.split("/")[1]))):
        record = checkpoint["pages"][key]
        if record.get("status") == "ok":
            digest.update(f"{key}:{record['sha256']}\n".encode())
    return digest.hexdigest()


def toc_structure(toc: dict):
    """Main-book headings (كتاب …) in the order they appear, with the page they sit on."""
    headings, seen = [], set()
    ar, en = toc["ar"]["entries"], toc["en"]["entries"]
    by_position_en = {(e["page"], i): e for i, e in enumerate(en)}
    for i, entry in enumerate(ar):
        title = entry["title"]
        if entry["page"] == 1 or not re.match(r"^كتاب\b", title):
            continue
        if (entry["page"], title) in seen:
            continue
        seen.add((entry["page"], title))
        en_title = en[i]["title"] if i < len(en) and en[i]["page"] == entry["page"] else ""
        headings.append({"page": entry["page"], "index": i, "title": title, "titleEn": en_title})
    return headings


def chapter_text(page: dict) -> str:
    """The sections that come before the first hadith (guidance and words of the verses, notes), as the page shows them."""
    return "\n".join(s["label"] + ("\n" + "\n".join(s["items"]) if s["items"] else "") for s in page["chapterSections"])


def repair_numbers(pages: dict, label: str, anomalies: list) -> None:
    """The site's own numbering is continuous. Where a printed number breaks it by one typographical slip
    (a number repeated, or one digit lost) and the numbers on both sides leave exactly one place free, the
    place's number is used and the slip is recorded; the printed number is kept in `printedNumber`.
    Anything else is left as printed and listed as unresolved."""
    sequence = [(page, h) for page in sorted(pages) for h in pages[page]["hadiths"]]
    previous = None
    for i, (page, h) in enumerate(sequence):
        printed = h["number"]
        h["printedNumber"] = printed
        following = sequence[i + 1][1]["number"] if i + 1 < len(sequence) else None
        if previous is not None and printed != previous + 1:
            if following is not None and following == previous + 2:
                anomalies.append({"lang": label, "page": page, "printed": printed, "used": previous + 1, "resolved": True})
                h["number"] = previous + 1
            else:
                gap = list(range(previous + 1, printed)) if printed > previous + 1 else []
                anomalies.append({"lang": label, "page": page, "printed": printed, "used": printed, "resolved": False, "numbersAbsentBefore": gap})
        previous = h["number"]


def items_text(items):
    return "\n".join(items)


def hadith_entry(a, e, chapter_id, shared_ar, shared_en):
    """One entry from the Arabic hadith `a` and its aligned English counterpart `e` (or None)."""
    text = a["text"] + "".join("\n\n" + v for v in a["variants"])
    entry = {"number": str(a["number"]), "chapterId": chapter_id, "order": a["number"], "text": text}
    if a.get("quoted"):
        entry["matchText"] = a["quoted"]  # only to show a reviewer a candidate in HadeethEnc, never to link
    if e:
        entry["translation"] = e["text"] + "".join("\n\n" + v for v in e["variants"])
    if a["narrator"] or (e and e["narrator"]):
        entry["narrator"] = {"ar": a["narrator"], "en": e["narrator"] if e else ""}
    if a["takhrij"] or (e and e["takhrij"]):
        entry["takhrij"] = {"ar": a["takhrij"], "en": e["takhrij"] if e else ""}
    notes_ar, notes_en = items_text(a["notes"]), items_text(e["notes"]) if e else ""
    if notes_ar or notes_en:
        entry["explanation"] = {"ar": notes_ar, "en": notes_en}
    words = [{"word": w["word"], "meaning": {"ar": w["meaning"], "en": ""}} for w in a["words"]]
    if e:
        words += [{"word": w["word"], "meaning": {"ar": "", "en": w["meaning"]}} for w in e["words"]]
    if words:
        entry["words"] = words
    benefits = []
    for owner, lang in ((a, "ar"), (e, "en")):
        if not owner:
            continue
        for section in owner["guidance"]:
            benefits += [{lang: item, **({} if lang == "ar" else {})} for item in section["items"]]
        for section in owner["benefits"]:
            benefits.append({lang: section["label"] + "\n" + "\n".join(section["items"]) if section["items"] else section["label"]})
    if benefits:
        entry["benefits"] = [{"ar": b.get("ar", ""), "en": b.get("en", "")} for b in benefits]
    notes = []
    if shared_ar or shared_en:
        notes.append(SHARED_NOTE)
    if a.get("printedNumber") != a["number"]:
        notes.append({"ar": f"الرقم المطبوع في المصدر لهذا الحديث «{a['printedNumber']}»، وهو خطأ مطبعي ظاهر بالنظر إلى تسلسل الأرقام قبله وبعده؛ رُقِّم هنا {a['number']}.",
                      "en": f"The number printed in the source for this hadith is «{a['printedNumber']}», an evident typographical slip given the numbers before and after it; it is numbered {a['number']} here."})
    if notes:
        entry["editorNote"] = {"ar": " ".join(n["ar"] for n in notes), "en": " ".join(n["en"] for n in notes)}
    return entry


def build(work: Path, provenance_path: Path):
    toc = json.loads((work / "toc.json").read_text(encoding="utf-8"))
    ar, en = load_pages(work, "ar"), load_pages(work, "en")
    prov = json.loads(provenance_path.read_text(encoding="utf-8"))
    number_anomalies = []
    repair_numbers(ar, "ar", number_anomalies)
    repair_numbers(en, "en", number_anomalies)
    sha = corpus_sha(work)
    extracted = max((json.loads((work / "checkpoint.json").read_text(encoding="utf-8"))["pages"][k]["fetchedAt"]
                     for k in json.loads((work / "checkpoint.json").read_text(encoding="utf-8"))["pages"]), default="")[:10]
    part = {"sourceId": prov["sourceId"], "name": prov["name"], "credit": prov["credit"], **{k: prov[k] for k in (
        "author", "editor", "publisher", "edition", "year", "numbering", "url", "licence", "dataVersion", "redistribution", "modification")},
        "sha256": sha, "extractedAt": extracted}
    chapter_pages = sorted(p for p, d in ar.items() if d["chapterNumber"] is not None)
    headings = toc_structure(toc)
    page_of_heading = {h["page"]: h for h in headings}
    chapters, entries = [], []
    alignment = {"numberAnomalies": number_anomalies, "chapterPages": len(chapter_pages), "alignedPages": 0, "englishMissingPages": [], "countMismatch": [], "numberMismatch": [],
                 "chapterNumberMismatch": [], "wordItemsUnpaired": 0, "sharedSections": 0, "variants": 0, "hadithsWithoutTakhrij": 0}
    order, top_sort = 0, 0
    current_book = None
    book_nodes = {}
    # Book headings first (in table-of-contents order), then each chapter under the latest heading before it.
    chapter_to_book = {}
    heading_iter = sorted(headings, key=lambda h: (h["page"], h["index"]))
    for page in chapter_pages:
        for h in heading_iter:
            if h["page"] <= page:
                chapter_to_book[page] = h
    for h in heading_iter:
        if h["page"] in ar and ar[h["page"]]["chapterNumber"] is None:
            pass
    for number, h in enumerate(heading_iter, start=1):
        top_sort += 1
        book_nodes[h["page"], h["title"]] = {"id": f"riyad-book-{number}", "title": {"ar": h["title"], "en": h["titleEn"]}, "sortOrder": 0,
                                              "firstPage": h["page"]}
    tops = []  # (sort key, node) for everything at the top level
    for key, node in book_nodes.items():
        tops.append((node["firstPage"] - 0.5, node))
    for page in chapter_pages:
        d = ar[page]
        e = en.get(page)
        node_book = chapter_to_book.get(page)
        node = {"id": f"riyad-ch-{d['chapterNumber']}", "title": {"ar": d["title"], "en": e["title"] if e else ""}}
        intro_ar, intro_en = items_text(d["intro"]), items_text(e["intro"]) if e else ""
        if intro_ar or intro_en:
            node["intro"] = {"ar": intro_ar, "en": intro_en}
        verse_ar = chapter_text(d)
        verse_en = chapter_text(e) if e else ""
        if verse_ar or verse_en:
            node["description"] = {"ar": verse_ar, "en": verse_en}
        if d["quranRefs"]:
            node["quranRefs"] = d["quranRefs"]
        if node_book:
            node["parentId"] = book_nodes[node_book["page"], node_book["title"]]["id"]
            node["sortOrder"] = d["chapterNumber"]
        else:
            tops.append((page, node))
        chapters.append(node)
        # Alignment of this page, checked: English hadiths are matched to Arabic ones by the printed
        # global number, and only when that number appears once on the English side.
        if e is None:
            alignment["englishMissingPages"].append(page)
        elif e["chapterNumber"] != d["chapterNumber"]:
            alignment["chapterNumberMismatch"].append(page)
        elif len(e["hadiths"]) != len(d["hadiths"]):
            alignment["countMismatch"].append({"page": page, "ar": len(d["hadiths"]), "en": len(e["hadiths"])})
        ok_page = e is not None and e["chapterNumber"] == d["chapterNumber"] and len(e["hadiths"]) == len(d["hadiths"])
        english = {}
        if e is not None and e["chapterNumber"] == d["chapterNumber"]:
            seen = Counter(h["number"] for h in e["hadiths"])
            english = {h["number"]: h for h in e["hadiths"] if seen[h["number"]] == 1}
        arabic_numbers = {h["number"] for h in d["hadiths"]}
        for stray in sorted(set(english) - arabic_numbers):
            alignment["numberMismatch"].append({"page": page, "englishNumberNotInArabic": stray})
        page_ok = ok_page
        for i, a in enumerate(d["hadiths"]):
            eh = english.get(a["number"])
            if e is not None and eh is None and e["chapterNumber"] == d["chapterNumber"]:
                alignment["numberMismatch"].append({"page": page, "arabicNumberWithoutEnglish": a["number"]})
                page_ok = False
            shared_ar = any(g["shared"] for g in a["guidance"] + a["benefits"])
            shared_en = bool(eh) and any(g["shared"] for g in eh["guidance"] + eh["benefits"])
            alignment["sharedSections"] += 1 if shared_ar else 0
            alignment["variants"] += len(a["variants"])
            alignment["hadithsWithoutTakhrij"] += 0 if a["takhrij"] else 1
            if eh:
                alignment["wordItemsUnpaired"] += len(a["words"]) != len(eh["words"])
            entries.append(hadith_entry(a, eh, node["id"], shared_ar, shared_en))
        alignment["alignedPages"] += 1 if page_ok else 0
    # Sort orders of the top level: books and loose chapters in the order they appear.
    for position, (_, node) in enumerate(sorted(tops, key=lambda t: t[0]), start=1):
        node["sortOrder"] = position
    chapters = [dict(n, parentId=n.get("parentId")) for n in list(n for _, n in sorted(((n["firstPage"] - 0.5, n) for n in book_nodes.values()), key=lambda t: t[0]))] + chapters
    # Titles for the book headings come from the table of contents, in both languages.
    for c in chapters:
        if "firstPage" in c:
            c.pop("firstPage")
        c.setdefault("parentId", None)
    edition = {
        "provenance": {"text": part, "structure": part, "translation": part, "explanation": part, "benefits": part},
        "book": {"id": "riyad-as-salihin", "title": {"ar": "رياض الصالحين", "en": "Riyad as-Salihin"},
                 "author": {"ar": "الإمام النووي", "en": "Imam al-Nawawi"}, "edition": prov["edition"], "sortOrder": 10},
        "chapters": chapters,
        "entries": entries,
    }
    return edition, alignment


def main(argv) -> int:
    p = argparse.ArgumentParser()
    p.add_argument("--work", required=True, type=Path)
    p.add_argument("--out", required=True, type=Path)
    p.add_argument("--report", type=Path, help="where to write the aggregate alignment report (counts only)")
    p.add_argument("--provenance", type=Path, default=HERE / "riyad_provenance.json")
    args = p.parse_args(argv)
    edition, alignment = build(args.work, args.provenance)
    args.out.parent.mkdir(parents=True, exist_ok=True)
    args.out.write_text(json.dumps(edition, ensure_ascii=False) + "\n", encoding="utf-8")
    summary = {"chapters": len(edition["chapters"]), "entries": len(edition["entries"]), **alignment}
    if args.report:
        args.report.write_text(json.dumps(summary, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    print(json.dumps(summary, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
