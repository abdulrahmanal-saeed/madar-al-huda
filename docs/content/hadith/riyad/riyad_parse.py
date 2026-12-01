#!/usr/bin/env python3
"""Reads downloaded Riyad as-Salihin pages into structured chapters, hadiths and their sections.

It copies what the site shows, section by section, and writes down what it could not
read. It never guesses a narrator, a grade or a Quran reference it cannot read plainly.

Input : the private folder written by riyad_fetch.py (raw/<lang>/page-N.html, toc.json)
Output: <out>/parsed/<lang>/page-N.json and <out>/structure_report.json (counts and labels
        only; safe to keep next to the code), so a change of the site's layout is noticed.
"""
import argparse
import json
import re
import sys
from collections import Counter
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from riyad_blocks import parse_blocks  # noqa: E402

HERE = Path(__file__).resolve().parent
SURAHS = json.loads((HERE / "surahs.json").read_text(encoding="utf-8"))

MARKS = re.compile("[ؐ-ًؚ-ٰٟۖ-ۭـ]")
LABEL_RE = re.compile(r"^\s*(\d+)\s*/\s*(\d+)\s*(?:[\-–—ـ‐‑]+\s*|(?=[\u0600-\u06ffA-Za-z\u201c\u00ab\"\u2018]))")
TITLE_NUMBER_RE = re.compile(r"^\s*(\d+)\s*(?:[\-–—ـ‐‑.)]+)\s*")
ITEM_RE = re.compile(r"^\s*(\d+)\s*\)\s*")
REF_RE = re.compile(r"\[\s*([^\]:\d][^\]:]*?)\s*:\s*(\d+)(?:\s*[\-–—ـ]\s*(\d+))?\s*\]")
_M = "[\u064b-\u065f\u0670\u0640]*"


def _loose(word: str) -> str:
    """The word with any diacritics allowed after each letter."""
    return _M.join(re.escape(c) for c in word) + _M


NARRATOR_AR = re.compile(r"^و?" + _M + _loose("عن") + r"\s+(.+?)\s+" + _loose("رضي").replace("ي", "[يى]") + r"\s+" + _loose("الله")
                         + r"\s+" + _loose("عن"), re.S)
NARRATOR_EN = re.compile(r"^(.+?)\s*\(\s*may Allah be pleased with [^)]*\)", re.S | re.I)

# Section labels, by language, after removing diacritics, colons and spaces.
SECTIONS = {
    "ar": {
        "هداية الايات": ("guidance_verses", False), "هداية الآية": ("guidance_verses", False), "فوائد الآية": ("guidance_verses", False),
        "غريب الايات": ("verse_words", False), "غريب الآيات": ("verse_words", False), "غريب الآية": ("verse_words", False),
        "غريب الحديث": ("words", False), "هداية الحديث": ("guidance", False),
        "هداية الاحاديث": ("guidance", True), "غريب الاحاديث": ("words", True),
        "فائده": ("benefit", False), "فوائد": ("benefit", False), "تنبيه": ("benefit", False), "تنبيهات": ("benefit", False),
    },
    "en": {
        "guidance from the verses": ("guidance_verses", False), "guidance from the verse": ("guidance_verses", False),
        "words in the verses": ("verse_words", False), "words in the verse": ("verse_words", False),
        "words in the hadith": ("words", False),
        "guidance from the hadith": ("guidance", False), "guidance from the hadiths": ("guidance", True),
        "guidance from the hadiiths": ("guidance", True), "guidance of the hadith": ("guidance", False),
        "words in the hadiths": ("words", True), "benefit": ("benefit", False), "benefits": ("benefit", False),
        "note": ("benefit", False), "notes": ("benefit", False), "warning": ("benefit", False),
    },
}
# Headings that only introduce the hadiths that follow; they carry no content of their own.
MARKERS_AR = ("واما الاحاديث", "وفي الباب احاديث", "اما بعد")
MARKERS_EN = ("as for the relevant hadith", "as for the hadith", "hadiths in this regard", "there are many other hadith", "the relevant hadiths include", "to proceed")
VARIANT_AR = ("وفي رواية", "وفي لفظ", "وفي روايةٍ", "ولمسلم", "ورواه", "وروي", "وفي رواية", "وفي لفظٍ")
VARIANT_EN = ("in another narration", "in a narration", "in one narration", "in another version", "in a version", "another narration", "in a wording", "in another wording")


def fold_label(text: str, lang: str) -> str:
    text = MARKS.sub("", text).strip().rstrip(":：").strip()
    text = text.replace("ـ", "")
    if lang == "ar":
        text = re.sub("[أإآٱ]", "ا", text).replace("ى", "ي").replace("ة", "ه")
        return re.sub(r"\s+", " ", text)
    text = text.lower().replace("ī", "i").replace("ā", "a").replace("’", "'")
    return re.sub(r"\s+", " ", text)


def surah_number(name: str):
    key = re.sub(r"^(?:سورة|surah)\s+", "", MARKS.sub("", name).strip())
    key = re.sub("[أإآٱ]", "ا", key).replace("ى", "ي").replace("ة", "ه")
    for s in SURAHS:
        n = re.sub("[أإآٱ]", "ا", MARKS.sub("", s["name"])).replace("ى", "ي").replace("ة", "ه")
        if n == key:
            return s["number"]
    return None


def quran_refs(spans) -> tuple:
    """Verse ranges from the site's reference spans, e.g. [البينة: 5]. Returns (refs, unread)."""
    refs, unread = [], []
    for span in spans:
        if "c5" not in span["classes"]:
            continue
        for name, start, end in REF_RE.findall(span["text"]):
            number = surah_number(name)
            first, last = int(start), int(end) if end else int(start)
            if number is None or first < 1 or last < first or last > SURAHS[number - 1]["verses"]:
                unread.append(span["text"])
            else:
                refs.append({"surah": number, "from": first, "to": last})
    return refs, unread


def is_variant(text: str, spans, lang: str) -> bool:
    head = text.strip()
    if lang == "ar":
        return head.startswith(VARIANT_AR) or any("c3" in s["classes"] for s in spans)
    return head.lower().startswith(VARIANT_EN)


TAKHRIJ_AR = ("رواه", "رواها", "رواهما", "رواهم", "اخرجه", "اخرجها", "متفق", "اسناده", "حديث صحيح", "حديث حسن", "صحيح", "حسن", "ضعيف",
              "رواية", "اخرجهما", "انفرد", "وراه", "ورواه")
TAKHRIJ_EN = ("[", "narrated", "reported", "related", "recorded", "agreed upon", "authentic", "transmitted", "it was narrated",
              "this hadith", "collected", "its chain", "(narrated", "(reported")


def looks_like_takhrij(remainder: str, lang: str) -> bool:
    """The text after the quoted words is a source attribution only when it opens like one; anything
    else (a gloss, a continuation) stays in the hadith text so nothing is lost or mislabelled."""
    head = fold_label(remainder.lstrip(".،:؛ ()[]-–—"), lang) if lang == "ar" else remainder.strip().lower().lstrip(".:; ")
    markers = TAKHRIJ_AR if lang == "ar" else TAKHRIJ_EN
    return any(head.startswith(fold_label(m, lang) if lang == "ar" else m) for m in markers)


def split_hadith(block, lang):
    """The printed label, the narrator, the text and the takhrij of a hadith paragraph."""
    text = block["text"]
    label = LABEL_RE.match(text)
    if not label:
        return None
    body = text[label.end():].strip()
    quote_close = ("»" if lang == "ar" else "”")
    cut = body.rfind(quote_close)
    if lang == "ar":
        c3 = [s for s in block["spans"] if "c3" in s["classes"]]
        cut = body.rfind(c3[-1]["text"]) + len(c3[-1]["text"]) if c3 and body.rfind(c3[-1]["text"]) >= 0 else cut + 1 if cut >= 0 else -1
    else:
        cut = cut + 1 if cut >= 0 else -1
    main, takhrij = (body[:cut].strip(), body[cut:].strip()) if cut > 0 else (body, "")
    takhrij = takhrij.lstrip(".،:؛ ").strip() if lang == "ar" else takhrij.strip()
    if takhrij and not looks_like_takhrij(takhrij, lang):
        main, takhrij = body, ""
    rx = NARRATOR_AR if lang == "ar" else NARRATOR_EN
    nm = rx.match(main)
    quoted = " ".join(sp["text"] for sp in block["spans"] if "c3" in sp["classes"]).strip().strip("«»").strip() if lang == "ar" else ""
    return {"first": int(label.group(1)), "second": int(label.group(2)), "label": label.group(0).strip(), "quoted": quoted,
            "text": main, "takhrij": takhrij, "narrator": nm.group(1).strip() if nm else "", "hasQuotedText": cut > 0}


def parse_words(items):
    words, odd = [], []
    for item in items:
        text = item.strip()
        if text in ("--", "-", "—", ""):
            continue
        head, sep, tail = text.partition(":")
        if sep and head.strip() and tail.strip():
            words.append({"word": head.strip(), "meaning": tail.strip()})
        else:
            odd.append(text)
    return words, odd


def parse_page(lang: str, page: int, html_text: str) -> dict:
    parsed = parse_blocks(html_text)
    labels = {fold_label(k, lang): v for k, v in SECTIONS[lang].items()}
    out = {"page": page, "lang": lang, "title": "", "chapterNumber": None, "front": [], "intro": [], "introSpans": [],
           "chapterSections": [], "hadiths": [], "unmappedHeadings": [], "markers": 0, "oddWordItems": [], "unattached": [],
           "unreadRefs": [], "unattachedAt": [], "unknownTags": parsed["unknownTags"], "blocks": len(parsed["blocks"]), "sharedSections": 0,
           "ambiguousScope": 0, "quranRefs": []}
    run, section, run_closed, current = [], None, False, None
    for block in parsed["blocks"]:
        tag, text = block["tag"], block["text"]
        if tag == "h1":
            if "title" in block["classes"]:
                out["title"] = text
                m = TITLE_NUMBER_RE.match(text)
                out["chapterNumber"] = int(m.group(1)) if m else None
            else:
                out["front"].append(text)
            continue
        if tag in ("h2", "h3", "h4"):
            key = fold_label(text, lang)
            if key in ("", "--", "-"):
                continue  # the site's empty marker
            if any(key.startswith(fold_label(m, lang)) for m in (MARKERS_AR if lang == "ar" else MARKERS_EN)):
                out["markers"] += 1
                continue
            kind, plural = labels.get(key, ("unmapped", False))
            if kind == "unmapped":
                # Any other heading opens a benefit section; its own wording is kept as the section's first line.
                out["unmappedHeadings"].append(text)
                kind = "benefit"
            section = {"kind": kind, "plural": plural, "label": text, "items": [], "owners": []}
            if kind in ("guidance_verses", "verse_words") or (kind == "benefit" and not out["hadiths"]):
                out["chapterSections"].append(section)  # before the first hadith: about the chapter or its verses
            else:
                owners = run if (plural and run) else run[-1:]
                if len(run) > 1 and not plural and kind in ("words", "guidance"):
                    out["ambiguousScope"] += 1  # a singular label after a run: the last hadith is taken
                section["owners"] = owners
                # A singular label after a run: which hadith it belongs to is a guess. It is kept apart for a reviewer.
                section["ambiguous"] = bool(len(run) > 1 and not plural and kind in ("words", "guidance"))
                section["candidates"] = len(run)
                if len(owners) > 1:
                    out["sharedSections"] += 1
                if not owners:
                    out["unattached"].append(f"section '{text}' before any hadith")
                    out["unattachedAt"].append({"after": 0, "kind": "section"})
                for hadith in owners:
                    hadith["sections"].append(section)
            run_closed, current = True, None
            continue
        if tag in ("p", "div"):
            hadith = split_hadith(block, lang) if ("special" in block["classes"] or LABEL_RE.match(text)) else None
            if hadith:
                if run_closed:
                    run, run_closed = [], False
                hadith.update({"variants": [], "notes": [], "sections": []})
                run.append(hadith)
                out["hadiths"].append(hadith)
                current, section = hadith, None
                continue
            if section is not None:
                section["items"].append(text)
            elif current is not None:
                (current["variants"] if is_variant(text, block["spans"], lang) else current["notes"]).append(text)
            elif not out["hadiths"]:
                out["intro"].append(text)
                out["introSpans"].extend(block["spans"])
            else:
                out["unattached"].append(text[:40])
                out["unattachedAt"].append({"after": len(out["hadiths"]), "kind": "text"})
            continue
        out["unattached"].append(tag)
        out["unattachedAt"].append({"after": len(out["hadiths"]), "kind": tag})
    refs, unread = quran_refs(out.pop("introSpans"))
    out["quranRefs"], out["unreadRefs"] = refs, unread
    return finalize(out)


def orient(out: dict) -> None:
    """The site prints «local/global» in Arabic and «global/local» in English. The local number counts
    1, 2, 3… inside the chapter, so the pair is read that way and checked; an irregular page is flagged."""
    hadiths = out["hadiths"]
    firsts, seconds = [h["first"] for h in hadiths], [h["second"] for h in hadiths]
    run = list(range(1, len(hadiths) + 1))
    first_local, second_local = firsts == run, seconds == run
    if first_local and second_local:
        local_is_first = out["lang"] == "ar"
    elif first_local:
        local_is_first = True
    elif second_local:
        local_is_first = False
    else:
        local_is_first = out["lang"] == "ar"
        out["numberingIrregular"] = True
    for h in hadiths:
        h["local"], h["number"] = (h["first"], h["second"]) if local_is_first else (h["second"], h["first"])
    out.setdefault("numberingIrregular", False)


def finalize(out: dict) -> dict:
    """Plain JSON: the sections of each hadith become lists; chapter-level verse guidance is gathered."""
    orient(out)
    out["chapterSections"] = [{"kind": s["kind"], "label": s["label"], "items": s["items"]} for s in out["chapterSections"]]
    for h in out["hadiths"]:
        h["words"], h["guidance"], h["benefits"], h["otherSections"], h["unassigned"] = [], [], [], [], []
        for s in h.pop("sections"):
            shared = len(s["owners"]) > 1
            if s.get("ambiguous"):
                # Not attributed to this hadith: the section could belong to any hadith of the run before it.
                h["unassigned"].append({"kind": s["kind"], "label": s["label"], "items": s["items"], "candidatesInRun": s["candidates"]})
                continue
            if s["kind"] == "words":
                words, odd = parse_words(s["items"])
                h["words"] += words
                out["oddWordItems"] += odd
            elif s["kind"] == "guidance":
                h["guidance"].append({"label": s["label"], "items": s["items"], "shared": shared})
            elif s["kind"] == "benefit":
                h["benefits"].append({"label": s["label"], "items": s["items"], "shared": shared})
            else:
                h["otherSections"].append({"label": s["label"], "items": s["items"]})
    return out


def parse_all(work: Path, langs=("ar", "en")) -> dict:
    """Parses every downloaded page and writes the structure report (counts and labels only)."""
    report = {"pages": {}, "unmappedHeadings": Counter(), "unknownTags": Counter(), "oddWordItems": 0, "unattached": 0}
    for lang in langs:
        folder = work / "raw" / lang
        (work / "parsed" / lang).mkdir(parents=True, exist_ok=True)
        stats = Counter()
        for path in sorted(folder.glob("page-*.html"), key=lambda p: int(re.search(r"(\d+)", p.stem).group(1))):
            page = int(re.search(r"(\d+)", path.stem).group(1))
            result = parse_page(lang, page, path.read_text(encoding="utf-8"))
            (work / "parsed" / lang / f"page-{page}.json").write_text(json.dumps(result, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
            stats["pages"] += 1
            stats["chapters"] += 1 if result["chapterNumber"] is not None else 0
            stats["hadiths"] += len(result["hadiths"])
            stats["hadithsWithoutNarrator"] += sum(1 for h in result["hadiths"] if not h["narrator"])
            stats["hadithsWithoutTakhrij"] += sum(1 for h in result["hadiths"] if not h["takhrij"])
            stats["variants"] += sum(len(h["variants"]) for h in result["hadiths"])
            stats["notes"] += sum(len(h["notes"]) for h in result["hadiths"])
            stats["sharedSections"] += result["sharedSections"]
            stats["ambiguousScope"] += result["ambiguousScope"]
            stats["unreadQuranRefs"] += len(result["unreadRefs"])
            stats["numberingIrregular"] += 1 if result["numberingIrregular"] else 0
            stats["unmappedHeadings"] += len(result["unmappedHeadings"])
            stats["markers"] += result["markers"]
            stats["chapterSections"] += len(result["chapterSections"])
            for label in result["unmappedHeadings"]:
                report["unmappedHeadings"][f"{lang}:{label[:30]}"] += 1
            for tag in result["unknownTags"]:
                report["unknownTags"][f"{lang}:{tag}"] += 1
            report["oddWordItems"] += len(result["oddWordItems"])
            report["unattached"] += len(result["unattached"])
        report["pages"][lang] = dict(stats)
    report["unmappedHeadings"] = dict(report["unmappedHeadings"])
    report["unknownTags"] = dict(report["unknownTags"])
    (work / "structure_report.json").write_text(json.dumps(report, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    return report


def main(argv):
    p = argparse.ArgumentParser()
    p.add_argument("--work", required=True, type=Path)
    args = p.parse_args(argv)
    report = parse_all(args.work)
    print(json.dumps(report, ensure_ascii=False, indent=1))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
