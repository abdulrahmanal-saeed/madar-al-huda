#!/usr/bin/env python3
"""Deterministic checks for composed lessons (madar.lesson/1).

What it checks, and only this (everything is mechanical, nothing is a
judgement about meaning or religious soundness):

  package   the eight files of a lesson folder exist and parse; ids agree;
            status stays draft/private; nothing claims an approval
  markup    the same rules as the app and the store (jrnLessonProblems):
            one title, known directives, verse/hadith lines with words,
            every footnote marker has one note and every note is used;
            notes numbered 1..n in order of first use; no links or tags;
            no placeholders or template phrases; a practice and a summary
            section; title/subtitle/markupSha256 in lesson.json match
  quran     every Arabic ::quran block equals the approved Mushaf text
            (Tanzil Uthmani, the copy in the app) character by character;
            every inline ﴿…﴾ quote is an exact part of a verse; every
            reference exists
  hadith    ::hadith ids are well formed, use a known collection and have
            a source record
  sources   ids are unique and well formed; every footnote maps to at
            least one source and no source points at a missing note
  parity    Arabic and English have the same headings, verse and hadith
            blocks in the same order, the same lists and item counts, the
            same notes and the same marker sequence in each block
  relations related items and proposed relationships are well formed,
            unique, still proposals, and point from this lesson
  repeated  a sentence repeated inside a lesson, or across three or more
            lessons checked together (template sentences)
  store     (check-store) versions numbered 1..n, each body hashes to its
            content hash and parses, every review and publication is bound
            to an existing version hash, no published version without the
            human gates and the owner's approval, no AI decision on a human
            stage, and the append-only triggers are present

Passing means the package is mechanically consistent. It does NOT mean the
lesson is correct: translation quality, tafsir attribution, hadith grading,
fiqh soundness and language are human review stages, listed in every report
under notCheckedByTool.

Usage:
  python3 tool/lesson_tool/lesson_tool.py check FOLDER [FOLDER...] [--json] [--quran FILE]
  python3 tool/lesson_tool/lesson_tool.py check-store DB.sqlite [--json] [--quran FILE]
Exit status: 0 no errors (warnings allowed), 1 errors, 2 usage.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import sqlite3
import sys
import unicodedata
from pathlib import Path

SCHEMA = "madar.lesson/1"
ROOT = Path(__file__).resolve().parents[2]
DEFAULT_QURAN = ROOT / "apps/mobile/assets/quran/uthmani.txt"
FILES = ["lesson.json", "lesson-ar.md", "lesson-en.md", "sources.json", "composition-record.json",
         "proposed-relations.json", "review-report.md", "validation-report.json"]
LESSON_ID = re.compile(r"^lesson:([a-z0-9][a-z0-9-]{0,63}):([A-Za-z0-9][A-Za-z0-9._-]{0,63})$")
CATALOG_ID = re.compile(r"^[a-z_]+:\S{1,200}$")
LINK_OR_TAG = re.compile(r"<\s*/?\s*[a-zA-Z]|https?://|javascript:|\]\(", re.I)
QURAN_LINE = re.compile(r"^::quran (\d{1,3}):(\d{1,3})$")
HADITH_LINE = re.compile(r"^::hadith ([a-z]+):([0-9a-z]+) \| (.+)$")
NOTE_LINE = re.compile(r"^\[\^(\d{1,3})\]: \S")
MARKER = re.compile(r"\[\^(\d{1,3})\]")
PRACTICE = {"ar": "تطبيق عملي اختياري", "en": "Optional practical step"}
SUMMARY = {"ar": "خلاصة الدرس", "en": "Summary"}
# Reading speed used for the estimate (words a minute); a stored value more
# than a minute away is reported, not corrected.
WPM = {"ar": 130, "en": 200}
HADITH_COLLECTIONS = {"bukhari", "muslim", "abudawud", "tirmidhi", "nasai", "ibnmajah", "malik", "ahmad",
                      "darimi", "riyadussalihin", "nawawi", "nawawi40", "adab", "bulugh", "mishkat", "qudsi",
                      "shamail", "hisn", "hadeethenc"}
# Names the platform uses for its own records. They belong in sources.json,
# never in the words a reader sees (the same rule as jrnLessonInternalIds).
INTERNAL_ID = re.compile(r"(?<![\w:-])(?:(?:mh|hadeethenc|fiqh_issue|quran_verse|tafsir|article|hadith|lesson):[a-z0-9]"
                         r"|RAM-[A-Z]+-\d+|QTJ-\d+|[a-z]+(?:-[a-z]+)*-\d{3,}(?![\w-]))")


def internal_ids(markup: str) -> list[str]:
    visible = re.sub(r"^::(?:quran|hadith) \S+( \|)?", "", markup, flags=re.M)
    return sorted({m.group(0) for m in INTERNAL_ID.finditer(visible)})


RELATIONS_PHP = ROOT / "hosting/admin/relationships-v2.php"


def relation_types() -> set[str]:
    """The relationship types the platform knows, read from its registry."""
    try:
        text = RELATIONS_PHP.read_text(encoding="utf-8")
    except OSError:
        return set()
    return set(re.findall(r"^\s+'([a-z_]+)' => \$make\(", text, re.M))


PLACEHOLDER = re.compile(
    r"\bTODO\b|\bTBD\b|\bFIXME\b|\bXXX\b|lorem ipsum|\{\{|\}\}|\?\?\?|\[\s*(?:insert|placeholder|citation needed|source needed|add)[^\]]*\]"
    r"|PLACEHOLDER|اكتب هنا|نص مؤقت|ضع هنا|\(مصدر\)|\[مصدر\]", re.I)
NOT_CHECKED = [
    "whether the English renders the Arabic faithfully (only structure is compared)",
    "whether a tafsir, fiqh or hadith attribution says what the source says",
    "hadith grading and wording against the collection",
    "whether a quote marked as by meaning is fair to the original",
    "fiqh soundness and the fair statement of a disagreement",
    "Arabic and English language quality",
    "English Qur'an translation text (no approved copy in the repository)",
    "whether relationship proposals are correct",
]


# ---------------------------------------------------------------- Qur'an text

class Mushaf:
    """The approved Mushaf text: Tanzil Uthmani as packaged in the app.

    Verse 1 of every surah but Al-Fatiha carries the basmala in the file; the
    app strips it, and so does this reader, so a quoted verse is compared with
    what the reader sees.
    """

    def __init__(self, path: Path):
        self.path = path
        self.verses: dict[tuple[int, int], str] = {}
        basmala = None
        for line in path.read_text(encoding="utf-8").splitlines():
            if not line or line.startswith("#"):
                continue
            surah, ayah, text = line.split("|", 2)
            key = (int(surah), int(ayah))
            if key == (1, 1):
                basmala = text
            self.verses[key] = text
        if basmala:
            for (surah, ayah), text in list(self.verses.items()):
                if ayah == 1 and surah not in (1, 9) and text.startswith(basmala + " "):
                    self.verses[(surah, ayah)] = text[len(basmala) + 1:]
        self.nfc = {key: unicodedata.normalize("NFC", text) for key, text in self.verses.items()}
        self.counts: dict[int, int] = {}
        for surah, ayah in self.verses:
            self.counts[surah] = max(self.counts.get(surah, 0), ayah)

    def verse(self, surah: int, ayah: int) -> str | None:
        return self.verses.get((surah, ayah))

    def contains(self, quote: str) -> str | None:
        """'exact', 'nfc' (same letters and marks, marks stored in another
        canonical order) or None."""
        quote = quote.strip()
        if not quote:
            return None
        if any(quote in text for text in self.verses.values()):
            return "exact"
        quote = unicodedata.normalize("NFC", quote)
        return "nfc" if any(quote in text for text in self.nfc.values()) else None


# ---------------------------------------------------------------- markup

def parse(markup: str) -> dict:
    """The lesson as blocks, with the same reading rules as the app."""
    lines = markup.replace("\r\n", "\n").split("\n")
    out = {"title": [], "subtitle": None, "blocks": [], "notes": {}, "note_order": [], "problems": []}
    i = 0
    while i < len(lines):
        line = lines[i].rstrip()
        number = i + 1
        i += 1
        if not line.strip():
            continue
        if line.startswith("@title "):
            out["title"].append(line[7:].strip())
            continue
        if line.startswith("@subtitle "):
            out["subtitle"] = line[10:].strip()
            continue
        if line.startswith("## "):
            out["blocks"].append({"type": "heading", "text": line[3:].strip(), "line": number})
            continue
        q, h = QURAN_LINE.match(line), HADITH_LINE.match(line)
        if q or h:
            words = lines[i].strip() if i < len(lines) else ""
            i += 1
            if not words:
                out["problems"].append(f"line {number}: a verse or hadith without its words")
            if q:
                out["blocks"].append({"type": "quran", "ref": (int(q[1]), int(q[2])), "text": words, "line": number})
            else:
                out["blocks"].append({"type": "hadith", "collection": h[1], "number": h[2], "label": h[3].strip(),
                                      "text": words, "line": number})
            continue
        if line.startswith("::") or line.startswith("@"):
            out["problems"].append(f"line {number}: unknown directive")
            continue
        n = NOTE_LINE.match(line)
        if n:
            key = int(n[1])
            if key in out["notes"]:
                out["problems"].append(f"note {key} appears twice")
            out["notes"][key] = line[line.index(":") + 1:].strip()
            continue
        kind = "list" if re.match(r"^(?:[-*] |\d+[.)] )", line) else "paragraph"
        if kind == "list" and out["blocks"] and out["blocks"][-1]["type"] == "list":
            out["blocks"][-1]["items"].append(line)
            out["blocks"][-1]["markers"] += [int(m) for m in MARKER.findall(line)]
        else:
            block = {"type": kind, "text": line, "line": number, "markers": [int(m) for m in MARKER.findall(line)]}
            if kind == "list":
                block["items"] = [line]
            out["blocks"].append(block)
    for block in out["blocks"]:
        for marker in block.get("markers", []):
            if marker not in out["note_order"]:
                out["note_order"].append(marker)
    return out


def plain_words(doc: dict) -> int:
    text = " ".join([*doc["title"], doc["subtitle"] or ""] + [b.get("text", "") for b in doc["blocks"]]
                    + [" ".join(b.get("items", [])[1:]) for b in doc["blocks"] if b["type"] == "list"])
    text = MARKER.sub("", text).replace("**", "")
    return len([w for w in re.split(r"\s+", text) if re.search(r"\w", w)])


def markup_problems(language: str, markup: str, mushaf: Mushaf) -> tuple[list, list, dict]:
    errors: list[str] = []
    warnings: list[str] = []
    doc = parse(markup)
    errors += doc["problems"]
    if LINK_OR_TAG.search(markup):
        errors.append("has a link or a tag")
    if len(doc["title"]) != 1 or not (doc["title"] and doc["title"][0]):
        errors.append("needs one non-empty @title line")
    if not doc["subtitle"]:
        warnings.append("has no @subtitle")
    if not doc["blocks"]:
        errors.append("has no text")
    used = set(doc["note_order"])
    for marker in sorted(used - set(doc["notes"])):
        errors.append(f"marker {marker} has no note")
    for note in sorted(set(doc["notes"]) - used):
        errors.append(f"note {note} is not used")
    if doc["note_order"] and doc["note_order"] != list(range(1, len(doc["note_order"]) + 1)):
        errors.append("notes are not numbered 1..n in order of first use: " + ",".join(map(str, doc["note_order"])))
    for found in PLACEHOLDER.finditer(markup):
        errors.append(f"placeholder or template text: {found.group(0)!r}")
    headings = [b["text"] for b in doc["blocks"] if b["type"] == "heading"]
    if PRACTICE[language] not in headings:
        errors.append(f"no practice section ('## {PRACTICE[language]}')")
    if SUMMARY[language] not in headings:
        errors.append(f"no summary section ('## {SUMMARY[language]}')")
    if len(set(headings)) != len(headings):
        warnings.append("a heading appears twice")
    if doc["title"] and doc["title"][0] in headings:
        errors.append("the title is repeated as a heading")
    nfc: list[str] = []
    for block in doc["blocks"]:
        if block["type"] != "quran":
            continue
        surah, ayah = block["ref"]
        expected = mushaf.verse(surah, ayah)
        if expected is None:
            errors.append(f"line {block['line']}: no such verse {surah}:{ayah}")
        elif language == "ar" and block["text"] != expected:
            if unicodedata.normalize("NFC", block["text"]) == mushaf.nfc[(surah, ayah)]:
                nfc.append(f"{surah}:{ayah}")
            else:
                errors.append(f"line {block['line']}: verse {surah}:{ayah} differs from the Mushaf text")
    if language == "ar":
        for found in re.finditer(r"﴿([^﴾]{1,4000})﴾", markup):
            match = mushaf.contains(found.group(1))
            if match is None:
                errors.append(f"inline Qur'an quote is not an exact part of any verse: ﴿{found.group(1)[:40]}…﴾")
            elif match == "nfc":
                nfc.append("inline ﴿" + found.group(1)[:20] + "…﴾")
    if nfc:
        warnings.append("Qur'an text matches the Mushaf letter for letter and mark for mark, but the marks are stored in "
                        "Unicode NFC order, not the Tanzil file's order (the reader sees the same text; copy the Tanzil "
                        "bytes to keep it byte-identical): " + ", ".join(nfc))
    for block in doc["blocks"]:
        if block["type"] == "hadith" and block["collection"] not in HADITH_COLLECTIONS:
            warnings.append(f"line {block['line']}: unknown hadith collection '{block['collection']}'")
    words = plain_words(doc)
    stats = {"words": words, "estimatedMinutes": max(1, round(words / WPM[language])),
             "blocks": len(doc["blocks"]), "footnotes": len(doc["notes"])}
    return errors, warnings, doc | {"stats": stats}


def parity(ar: dict, en: dict) -> list[str]:
    problems = []

    def shape(doc):
        return [b["type"] for b in doc["blocks"] if b["type"] in ("heading", "quran", "hadith", "list")]

    if shape(ar) != shape(en):
        problems.append("the order of headings, verses, hadith and lists differs")
    for kind, key in (("quran", "ref"), ("hadith", "number")):
        a = [(b.get("collection"), b[key]) for b in ar["blocks"] if b["type"] == kind]
        e = [(b.get("collection"), b[key]) for b in en["blocks"] if b["type"] == kind]
        if a != e:
            problems.append(f"{kind} blocks differ: {a} / {e}")
    a_lists = [len(b["items"]) for b in ar["blocks"] if b["type"] == "list"]
    e_lists = [len(b["items"]) for b in en["blocks"] if b["type"] == "list"]
    if a_lists != e_lists:
        problems.append(f"list item counts differ: {a_lists} / {e_lists}")
    if sorted(ar["notes"]) != sorted(en["notes"]):
        problems.append(f"notes differ: {sorted(ar['notes'])} / {sorted(en['notes'])}")
    a_marks = [b["markers"] for b in ar["blocks"] if b.get("markers")]
    e_marks = [b["markers"] for b in en["blocks"] if b.get("markers")]
    if a_marks != e_marks:
        problems.append("footnote markers are placed in different blocks")
    if len(ar["blocks"]) != len(en["blocks"]):
        problems.append(f"block counts differ: {len(ar['blocks'])} / {len(en['blocks'])}")
    return problems


# ---------------------------------------------------------------- sentences

DIACRITICS = re.compile(r"[ً-ْٰـ]")


def sentences(markup: str) -> list[str]:
    out = []
    for line in markup.split("\n"):
        if not line.strip() or line.startswith(("@", "::", "[^", "## ")):
            continue
        for part in re.split(r"(?<=[.!?؟])\s+|[.!?؟]$", MARKER.sub("", line)):
            norm = DIACRITICS.sub("", unicodedata.normalize("NFKC", part)).lower()
            norm = re.sub(r"[^\w\s]", " ", norm)
            norm = re.sub(r"\s+", " ", norm).strip()
            if len(norm.split()) >= 6:
                out.append(norm)
    return out


# ---------------------------------------------------------------- one folder

def load_json(path: Path, errors: list) -> dict | None:
    try:
        value = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as error:
        errors.append(f"{path.name}: {error.__class__.__name__}")
        return None
    if not isinstance(value, dict):
        errors.append(f"{path.name}: not an object")
        return None
    return value


def claims_approval(value, path="") -> list[str]:
    found = []
    if isinstance(value, dict):
        for k, v in value.items():
            found += claims_approval(v, f"{path}.{k}" if path else k)
    elif isinstance(value, list):
        for n, v in enumerate(value):
            found += claims_approval(v, f"{path}[{n}]")
    elif isinstance(value, str) and value.strip().lower() in ("approved", "published", "passed_human_review"):
        found.append(path)
    return found


KNOWN_RELATIONS = relation_types()


def check_folder(folder: Path, mushaf: Mushaf) -> dict:
    errors: list[str] = []
    warnings: list[str] = []
    for name in FILES:
        if not (folder / name).is_file():
            errors.append(f"missing {name}")
    lesson = load_json(folder / "lesson.json", errors) if (folder / "lesson.json").is_file() else None
    report = {"folder": folder.name, "lessonId": None, "errors": errors, "warnings": warnings, "stats": {},
              "notCheckedByTool": NOT_CHECKED}
    if lesson is None:
        report["passed"] = False
        return report
    lesson_id = lesson.get("lessonId")
    report["lessonId"] = lesson_id
    if lesson.get("schema") != SCHEMA:
        errors.append(f"schema must be {SCHEMA}")
    m = LESSON_ID.match(lesson_id or "")
    if not m:
        errors.append("lessonId is not a stable lesson id (lesson:<journey>:<session>)")
    elif (lesson.get("journeyId"), lesson.get("sessionId")) != (m[1], m[2]):
        errors.append("journeyId and sessionId must match the lesson id")
    if not isinstance(lesson.get("version"), int) or lesson["version"] < 1:
        errors.append("version must be a whole number from 1")
    for field in ("status", "visibility"):
        if lesson.get(field) not in ("draft", "private", "in_review"):
            errors.append(f"{field} must stay draft or private (a package never publishes)")
    for where in claims_approval(lesson.get("review", {}), "review"):
        errors.append(f"{where} claims an approval; approvals live only in the store, recorded by a person")

    docs = {}
    content = lesson.get("content") or {}
    for language in ("ar", "en"):
        c = content.get(language)
        if not isinstance(c, dict) or not isinstance(c.get("markup"), str) or not c["markup"].strip():
            errors.append(f"content.{language}.markup is missing")
            continue
        markup = c["markup"]
        e, w, doc = markup_problems(language, markup, mushaf)
        errors += [f"{language}: {x}" for x in e]
        errors += [f"{language}: shows an internal id to the reader ({x})" for x in internal_ids(markup)]
        warnings += [f"{language}: {x}" for x in w]
        docs[language] = doc
        if c.get("markupSha256") and c["markupSha256"] != hashlib.sha256(markup.encode("utf-8")).hexdigest():
            errors.append(f"content.{language}.markupSha256 does not match the markup")
        if doc["title"] and (c.get("title") or "").strip() != doc["title"][0]:
            errors.append(f"content.{language}.title differs from the markup title")
        if (c.get("subtitle") or None) != doc["subtitle"]:
            warnings.append(f"content.{language}.subtitle differs from the markup subtitle")
        stats = doc["stats"]
        minutes = c.get("readingMinutes")
        if not isinstance(minutes, int) or not 1 <= minutes <= 180:
            errors.append(f"content.{language}.readingMinutes must be a whole number of minutes")
        elif abs(minutes - stats["estimatedMinutes"]) > 1:
            warnings.append(f"{language}: readingMinutes {minutes} but about {stats['estimatedMinutes']} at {WPM[language]} words a minute")
        if isinstance(c.get("wordCount"), int) and abs(c["wordCount"] - stats["words"]) > max(20, stats["words"] // 10):
            warnings.append(f"{language}: wordCount {c['wordCount']} but the text has about {stats['words']}")
        report["stats"][language] = stats | {"readingMinutes": minutes}
        md = folder / f"lesson-{language}.md"
        if md.is_file() and doc["title"]:
            first = md.read_text(encoding="utf-8").lstrip().split("\n", 1)[0]
            if first.lstrip("# ").strip() != doc["title"][0]:
                warnings.append(f"lesson-{language}.md does not start with the lesson title")
    if "ar" in docs and "en" in docs:
        errors += [f"parity: {x}" for x in parity(docs["ar"], docs["en"])]

    sources = load_json(folder / "sources.json", errors) if (folder / "sources.json").is_file() else None
    notes = set(docs["ar"]["notes"]) if "ar" in docs else set()
    if sources is not None:
        if sources.get("lessonId") != lesson_id:
            errors.append("sources.json belongs to another lesson")
        items = sources.get("sources")
        if not isinstance(items, list) or not items:
            errors.append("sources.json has no sources")
            items = []
        ids, mapped = [], set()
        for n, s in enumerate(items):
            if not isinstance(s, dict) or not isinstance(s.get("id"), str) or not isinstance(s.get("kind"), str):
                errors.append(f"sources[{n}] needs id and kind")
                continue
            ids.append(s["id"])
            if not CATALOG_ID.match(s["id"]):
                warnings.append(f"source id '{s['id']}' is not a catalog id (kind:id with no spaces)")
            used = s.get("usedInFootnotes", [])
            if not isinstance(used, list) or not all(isinstance(x, int) for x in used):
                errors.append(f"source {s['id']}: usedInFootnotes must be a list of note numbers")
                continue
            for x in used:
                if x not in notes:
                    errors.append(f"source {s['id']} points at note {x}, which does not exist")
                mapped.add(x)
        for dup in sorted({x for x in ids if ids.count(x) > 1}):
            errors.append(f"source id {dup} appears twice")
        for note in sorted(notes - mapped):
            errors.append(f"note {note} is not mapped to any source")
        for doc in docs.values():
            for block in doc["blocks"]:
                if block["type"] == "hadith" and f"hadith:{block['collection']}:{block['number']}" not in ids:
                    errors.append(f"hadith {block['collection']}:{block['number']} has no source record")
                    break
        if "ar" in docs:
            for block in docs["ar"]["blocks"]:
                if block["type"] == "quran":
                    s, a = block["ref"]
                    if not any(covers(i, s, a) for i in ids):
                        warnings.append(f"verse {s}:{a} has no quran source record")

    comp = load_json(folder / "composition-record.json", errors) if (folder / "composition-record.json").is_file() else None
    if comp is not None:
        for key in ("lessonId", "journeyId", "sessionId", "version", "objective", "relationshipsUsedAsInputs",
                    "needsReview", "reviewStatus", "generation"):
            if key not in comp:
                errors.append(f"composition record has no {key}")
        if comp.get("lessonId") != lesson_id or comp.get("version") != lesson.get("version"):
            errors.append("composition record belongs to another lesson or version")
        if comp.get("unmappedFootnotes"):
            errors.append("composition record lists unmapped footnotes")
        if comp.get("visibility") not in (None, "private"):
            errors.append("composition record must stay private")
        for where in claims_approval(comp.get("reviewStatus", {}), "reviewStatus"):
            errors.append(f"composition {where} claims an approval")
        generation = comp.get("generation") or {}
        if isinstance(generation, dict) and generation.get("aiAtReadTime") not in (None, False):
            errors.append("generation.aiAtReadTime must be false")

    rel = load_json(folder / "proposed-relations.json", errors) if (folder / "proposed-relations.json").is_file() else None
    if rel is not None:
        if rel.get("lessonId") != lesson_id:
            errors.append("proposed-relations.json belongs to another lesson")
        if not str(rel.get("status", "")).startswith("proposed"):
            errors.append("proposed relations must stay proposals")
        seen = set()
        for n, r in enumerate(rel.get("relations") or []):
            if not isinstance(r, dict):
                errors.append(f"relations[{n}] is not an object")
                continue
            if r.get("from") != lesson_id:
                errors.append(f"relations[{n}] does not start from this lesson")
            if not isinstance(r.get("to"), str) or not CATALOG_ID.match(r["to"]):
                errors.append(f"relations[{n}] target is not a catalog id")
            if r.get("type") not in KNOWN_RELATIONS:
                warnings.append(f"relations[{n}] type '{r.get('type')}' is not a known relationship type")
            key = (r.get("from"), r.get("type"), r.get("to"))
            if key in seen:
                errors.append(f"relations[{n}] is a duplicate")
            seen.add(key)
    related_ids = []
    for n, item in enumerate(lesson.get("related") or []):
        rid = item.get("id") if isinstance(item, dict) else None
        if not isinstance(rid, str) or not CATALOG_ID.match(rid):
            errors.append(f"related[{n}] id is not a catalog id")
        related_ids.append(rid)
    for dup in sorted({x for x in related_ids if x and related_ids.count(x) > 1}):
        errors.append(f"related item {dup} appears twice")

    for language, doc in docs.items():
        sent = sentences(content[language]["markup"])
        for dup in sorted({s for s in sent if sent.count(s) > 1}):
            warnings.append(f"{language}: a sentence repeats inside the lesson: '{dup[:60]}…'")
    report["_sentences"] = {lang: set(sentences(content[lang]["markup"])) for lang in docs}
    report["passed"] = not errors
    return report


def covers(source_id: str, surah: int, ayah: int) -> bool:
    m = re.match(r"^quran:(\d{1,3})(?::(\d{1,3})(?:-(\d{1,3}))?)?$", source_id)
    if not m or int(m[1]) != surah:
        return False
    if m[2] is None:
        return True
    start, end = int(m[2]), int(m[3] or m[2])
    return start <= ayah <= end


def check_folders(folders: list[Path], mushaf: Mushaf) -> dict:
    reports = [check_folder(f, mushaf) for f in folders]
    ids = [r["lessonId"] for r in reports if r["lessonId"]]
    for dup in sorted({x for x in ids if ids.count(x) > 1}):
        for r in reports:
            if r["lessonId"] == dup:
                r["errors"].append("another folder has the same lesson id")
                r["passed"] = False
    if len(reports) >= 3:
        for language in ("ar", "en"):
            counts: dict[str, int] = {}
            for r in reports:
                for s in r["_sentences"].get(language, ()):
                    counts[s] = counts.get(s, 0) + 1
            for r in reports:
                for s in sorted(r["_sentences"].get(language, ())):
                    if counts[s] >= 3:
                        r["warnings"].append(f"{language}: template sentence used in {counts[s]} lessons: '{s[:60]}…'")
    for r in reports:
        r.pop("_sentences", None)
    return {"tool": "tool/lesson_tool/lesson_tool.py", "schema": SCHEMA, "mushaf": "Tanzil Uthmani (apps/mobile/assets/quran/uthmani.txt)",
            "lessons": reports, "passed": all(r["passed"] for r in reports),
            "note": "Passing means mechanically consistent, not correct or approved."}


# ---------------------------------------------------------------- store

HUMAN_GATES = ("human_scholarly_review", "human_language_review", "owner_approval")
TOOL_GATES = ("automated_validation",)
HUMAN_ONLY = ("human_scholarly_review", "human_language_review", "owner_approval")


def check_store(path: Path, mushaf: Mushaf) -> dict:
    errors: list[str] = []
    warnings: list[str] = []
    db = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
    tables = {r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
    needed = {"lesson_items", "lesson_versions", "lesson_reviews", "lesson_publications"}
    if not needed <= tables:
        return {"store": path.name, "errors": [f"missing tables: {sorted(needed - tables)}"], "warnings": [], "passed": False}
    triggers = {r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='trigger'")}
    for table in ("lesson_versions", "lesson_reviews", "lesson_publications"):
        for op in ("update", "delete"):
            if f"{table}_no_{op}" not in triggers:
                errors.append(f"{table} has no append-only trigger for {op}")
    items = {r[0]: (r[1], r[2]) for r in db.execute("SELECT lesson_id, journey_id, session_id FROM lesson_items")}
    hashes: dict[tuple[str, int], str] = {}
    lessons = {}
    for lesson_id, version, body, content_hash in db.execute(
            "SELECT lesson_id, version, body, content_hash FROM lesson_versions ORDER BY lesson_id, version"):
        lessons.setdefault(lesson_id, []).append(version)
        hashes[(lesson_id, version)] = content_hash
        where = f"{lesson_id} v{version}"
        if lesson_id not in items:
            errors.append(f"{where}: no lesson item")
        if hashlib.sha256(body.encode("utf-8")).hexdigest() != content_hash:
            errors.append(f"{where}: body does not hash to its content hash")
        try:
            parsed = json.loads(body)
        except ValueError:
            errors.append(f"{where}: body is not JSON")
            continue
        if parsed.get("lessonId") != lesson_id or parsed.get("schema") != SCHEMA:
            errors.append(f"{where}: body belongs to another lesson or schema")
        for language in ("ar", "en"):
            markup = ((parsed.get("content") or {}).get(language) or {}).get("markup")
            if not isinstance(markup, str):
                errors.append(f"{where}: no {language} markup")
                continue
            e, _w, _d = markup_problems(language, markup, mushaf)
            errors += [f"{where} {language}: {x}" for x in e]
    for lesson_id, versions in lessons.items():
        if versions != list(range(1, len(versions) + 1)):
            errors.append(f"{lesson_id}: versions are not numbered 1..n")
    reviews: dict[tuple[str, int], dict[str, tuple[str, str]]] = {}
    for lesson_id, version, content_hash, stage, kind, decision in db.execute(
            "SELECT lesson_id, version, content_hash, stage, reviewer_kind, decision FROM lesson_reviews ORDER BY id"):
        where = f"{lesson_id} v{version} {stage}"
        if hashes.get((lesson_id, version)) != content_hash:
            errors.append(f"{where}: review is bound to a hash that is not this version's")
        if stage in HUMAN_ONLY and kind != "human":
            errors.append(f"{where}: a {kind} decision on a human stage")
        if decision != "note":
            reviews.setdefault((lesson_id, version), {})[stage] = (kind, decision)
    for lesson_id, action, version, content_hash in db.execute(
            "SELECT lesson_id, action, version, content_hash FROM lesson_publications ORDER BY id"):
        if action == "withdraw":
            continue
        where = f"{lesson_id} {action} v{version}"
        if hashes.get((lesson_id, version)) != content_hash:
            errors.append(f"{where}: publication is bound to a hash that is not this version's")
        state = reviews.get((lesson_id, version), {})
        for stage in TOOL_GATES + HUMAN_GATES:
            kind, decision = state.get(stage, (None, None))
            if decision not in ("passed", "approved") or (stage in HUMAN_GATES and kind != "human"):
                errors.append(f"{where}: published without {stage}")
    # Only the newest version of a lesson is held to the reader-facing rule
    # on internal ids: earlier versions are history and are never rewritten.
    for lesson_id, body in db.execute("SELECT lesson_id, body FROM lesson_versions v WHERE version = "
                                      "(SELECT MAX(version) FROM lesson_versions WHERE lesson_id = v.lesson_id)"):
        for language, c in (json.loads(body).get("content") or {}).items():
            errors += [f"{lesson_id} {language}: shows an internal id to the reader ({x})"
                       for x in internal_ids(c.get("markup") or "")]
    db.close()
    return {"store": path.name, "lessons": len(lessons), "versions": sum(len(v) for v in lessons.values()),
            "errors": errors, "warnings": warnings, "passed": not errors}


# ---------------------------------------------------------------- CLI

def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    sub = parser.add_subparsers(dest="command", required=True)
    for name in ("check", "check-store"):
        p = sub.add_parser(name)
        p.add_argument("paths", nargs="+", type=Path)
        p.add_argument("--json", action="store_true")
        p.add_argument("--quran", type=Path, default=DEFAULT_QURAN)
    args = parser.parse_args(argv)
    mushaf = Mushaf(args.quran)
    if args.command == "check":
        result = check_folders(args.paths, mushaf)
        rows = result["lessons"]
    else:
        rows = [check_store(p, mushaf) for p in args.paths]
        result = {"stores": rows, "passed": all(r["passed"] for r in rows)}
    if args.json:
        print(json.dumps(result, ensure_ascii=False, indent=1))
    else:
        for r in rows:
            name = r.get("lessonId") or r.get("folder") or r.get("store")
            print(f"{'PASS' if r['passed'] else 'FAIL'} {name}: {len(r['errors'])} errors, {len(r['warnings'])} warnings")
            for e in r["errors"]:
                print(f"  error: {e}")
            for w in r["warnings"]:
                print(f"  warning: {w}")
        print("Passing means mechanically consistent, not correct or approved.")
    return 0 if result["passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
