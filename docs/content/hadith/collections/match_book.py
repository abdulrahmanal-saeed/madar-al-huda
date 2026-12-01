#!/usr/bin/env python3
"""Builds import files for a book from an AUTHORIZED, structured edition file.

The edition file (the book's chapters, numbering and Arabic text, with the
provenance of each part) is kept PRIVATE and is never committed. HadeethEnc's
official files are used only to complete what the edition does not give
(translation, explanation, benefits, word meanings, grade, takhrij), and only
for hadiths proven to be the same narration.

What it does
  * validates the edition completely before writing anything;
  * writes: the book, then its chapters (nested, in the original order,
    parents first, with introductions and Quran references), then the
    hadiths. One record per narration, with one entry per appearance in the
    book (a hadith repeated in several chapters keeps every appearance, its
    number, chapter, order and wording);
  * matches against HadeethEnc STRICTLY (see classify): only identical text
    counts as the same narration, and even then the narrator, isnad and
    takhrij must not differ. Letters are never folded (ة is not ه, ى is not ي,
    hamza forms are different) when deciding that; the folded comparison is
    only used to report "similar narration" for a reviewer;
  * writes import files of at most 200 items and 4 MiB each, in a run folder
    with a manifest (inputs, SHA-256 of every file) so old files cannot be
    mistaken for current ones;
  * refuses to write private content inside a git-tracked path;
  * writes an aggregate coverage report with counts and ids only, and refuses
    to write it if any edition wording would appear in it.

Usage
  python3 -I match_book.py build  --edition ed.json --ar ar.csv --en en.csv \
        --private-dir <outside the repository> --report-dir .
  python3 -I match_book.py verify --run-dir <private>/<book>/<run> \
        --edition ed.json --ar ar.csv --en en.csv
"""
import argparse
import csv
import hashlib
import io
import json
import re
import subprocess
import sys
import unicodedata
from datetime import datetime, timezone
from difflib import SequenceMatcher
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))   # python3 -I does not put the script's folder on the path
from quran_verse_counts import verse_count  # noqa: E402

TOOL_VERSION = "2.0"
IMPORT_MAX_ITEMS = 200
IMPORT_MAX_BYTES = 4 * 1024 * 1024 - 4096  # the server's limit is 4 MiB; keep a margin
PLACEHOLDERS = {"", "...", "…", "---", "-", "—"}
ID = re.compile(r"^[a-z0-9][a-z0-9_-]{0,63}$")
RECORD_KEY = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$")
STABLE = re.compile(r"^[a-z][a-z0-9]{1,15}:[A-Za-z0-9_.-]{1,64}$")
HEX64 = re.compile(r"^[a-f0-9]{64}$")
DATE = re.compile(r"^\d{4}-\d{2}-\d{2}")
PROVENANCE_KEYS = ("author", "editor", "publisher", "edition", "year", "numbering", "url", "licence", "dataVersion", "sha256", "extractedAt")
PROVENANCE_REQUIRED = ("text", "structure")
PROVENANCE_OPTIONAL = ("translation", "explanation", "benefits", "gradings")
# Statuses of a comparison with a HadeethEnc record.
EXACT, FORMATTING, SIMILAR, REVIEW, MISSING = "exact", "formatting_only", "similar", "needs_review", "missing"

MARKS = re.compile("[ؐ-ًؚ-ٰٟۖ-ۭ]")
TATWEEL_AND_INVISIBLE = re.compile("[ـ​-‏‪-‮⁦-⁩﻿]")
ORNAMENTS = re.compile(r"[\"'«»“”‘’()\[\]{}﴿﴾<>,.;:!?،؛؟\-–—_*/\\]")


class EditionError(Exception):
    pass


# --------------------------------------------------------------------------
# Text comparison. Three different questions, three different functions.

def strict_key(text: str) -> str:
    """Identity of a narration: NFC and trimmed whitespace, nothing else. Every letter
    and every diacritic counts."""
    return re.sub(r"\s+", " ", unicodedata.normalize("NFC", text or "")).strip()


def formatting_key(text: str) -> str:
    """The same letters: ignores only whitespace, tatweel, invisible marks, ornamental
    brackets and punctuation, and diacritics. ة/ه, ى/ي and hamza forms still differ."""
    text = unicodedata.normalize("NFC", text or "")
    text = TATWEEL_AND_INVISIBLE.sub("", MARKS.sub("", text))
    return re.sub(r"\s+", " ", ORNAMENTS.sub(" ", text)).strip()


def search_key(text: str) -> str:
    """For finding a similar narration to show a reviewer. NEVER used to decide that two
    texts are the same narration."""
    text = formatting_key(text)
    text = re.sub("[أإآٱ]", "ا", text).replace("ى", "ي").replace("ة", "ه")
    return text


def clean(value) -> str:
    value = (value or "").strip()
    return "" if value in PLACEHOLDERS else value


def lines(value) -> list:
    return [line.strip() for line in clean(value).splitlines() if clean(line)]


# --------------------------------------------------------------------------
# The official HadeethEnc files.

def sha256_file(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def load_csv(path: Path) -> dict:
    csv.field_size_limit(10**9)
    raw = path.read_bytes()
    rows = list(csv.reader(io.StringIO(raw.decode("utf-8-sig"))))
    header = next(i for i, r in enumerate(rows) if r and r[0] == "id")
    cols = rows[header]
    notice = "\n".join(r[0] for r in rows[:header] if r)
    version = re.search(r"\(v([\d.]+)\)", notice)
    if "hadeethenc" not in notice.lower() or not version:
        raise EditionError(f"{path.name}: the publisher's version header is missing")
    return {"version": version.group(1), "sha256": hashlib.sha256(raw).hexdigest(),
            "rows": {r[0]: dict(zip(cols, r)) for r in rows[header + 1:] if len(r) == len(cols)}}


# --------------------------------------------------------------------------
# Edition validation: complete, before anything is written.

def _text(value) -> bool:
    return isinstance(value, str) and value.strip() != ""


def validate_provenance(prov) -> list:
    errors = []
    if not isinstance(prov, dict):
        return ["provenance: object required"]
    for part in PROVENANCE_REQUIRED:
        if part not in prov:
            errors.append(f"provenance.{part}: required (who wrote, edited and published it, and under what licence)")
    for part, row in prov.items():
        if part not in PROVENANCE_REQUIRED + PROVENANCE_OPTIONAL:
            errors.append(f"provenance.{part}: unknown part")
            continue
        if not isinstance(row, dict):
            errors.append(f"provenance.{part}: object required")
            continue
        if not ID.match(str(row.get("sourceId", ""))):
            errors.append(f"provenance.{part}.sourceId: a registered source id is required")
        for key in PROVENANCE_KEYS:
            if not _text(str(row.get(key, ""))):
                errors.append(f"provenance.{part}.{key}: required (write 'not stated by the source' if it is not given; never leave it empty)")
        if "sha256" in row and not HEX64.match(str(row["sha256"])):
            errors.append(f"provenance.{part}.sha256: 64 hex characters")
        if "extractedAt" in row and not DATE.match(str(row["extractedAt"])):
            errors.append(f"provenance.{part}.extractedAt: ISO date")
        if str(row.get("redistribution", "")) != "allowed":
            errors.append(f"provenance.{part}.redistribution: must be 'allowed' (a source that is not cleared is not imported)")
        if str(row.get("modification", "")) not in ("allowed", "forbidden"):
            errors.append(f"provenance.{part}.modification: 'allowed' or 'forbidden'")
    return errors


def validate_quran_refs(refs, where) -> list:
    errors = []
    if not isinstance(refs, list):
        return [f"{where}: list required"]
    for i, ref in enumerate(refs):
        ok = isinstance(ref, dict) and set(ref) <= {"surah", "from", "to"} and all(isinstance(ref.get(k), int) for k in ("surah", "from"))
        ok = ok and 1 <= ref["surah"] <= 114 and ref["from"] >= 1 and ref.get("to", ref["from"]) >= ref["from"]
        if not ok:
            errors.append(f"{where}[{i}]: {{surah 1-114, from, to}} with integers")
        elif ref.get("to", ref["from"]) > verse_count(ref["surah"]):
            errors.append(f"{where}[{i}]: surah {ref['surah']} has {verse_count(ref['surah'])} verses, not {ref.get('to', ref['from'])}")
    return errors


def validate_edition(ed) -> list:
    errors = []
    if not isinstance(ed, dict):
        return ["edition: object required"]
    errors += validate_provenance(ed.get("provenance"))
    book = ed.get("book")
    if not isinstance(book, dict) or not ID.match(str(book.get("id", ""))):
        return errors + ["book.id: lowercase letters, digits, - and _ (max 64)"]
    for key in ("title",):
        if not isinstance(book.get(key), dict) or not (_text(book[key].get("ar")) or _text(book[key].get("en"))):
            errors.append(f"book.{key}: {{ar, en}} with at least one language")
    if not _text(book.get("edition")):
        errors.append("book.edition: the edition's name is required (never 'unknown')")
    chapters = ed.get("chapters")
    if not isinstance(chapters, list) or not chapters:
        errors.append("chapters: a non-empty list is required (a book without chapters has one chapter for all its hadiths)")
        chapters = []
    ids, parents = {}, {}
    orders = set()
    for i, ch in enumerate(chapters):
        where = f"chapters[{i}]"
        if not isinstance(ch, dict) or not ID.match(str(ch.get("id", ""))):
            errors.append(f"{where}.id: invalid")
            continue
        if ch["id"] in ids:
            errors.append(f"{where}.id: duplicate '{ch['id']}'")
        ids[ch["id"]] = ch
        parents[ch["id"]] = ch.get("parentId")
        if not isinstance(ch.get("title"), dict) or not (_text(ch["title"].get("ar")) or _text(ch["title"].get("en"))):
            errors.append(f"{where}.title: {{ar, en}} with at least one language")
        # Unique among siblings at the top level only: a child's order counts from 1 under its own parent.
        if not isinstance(ch.get("sortOrder"), int) or (ch.get("parentId") is None and ch["sortOrder"] in orders):
            errors.append(f"{where}.sortOrder: an integer, unique among the top-level chapters")
        if ch.get("parentId") is None:
            orders.add(ch.get("sortOrder"))
        if ch.get("intro") is not None and not isinstance(ch["intro"], dict):
            errors.append(f"{where}.intro: {{ar, en}}")
        errors += validate_quran_refs(ch.get("quranRefs", []), f"{where}.quranRefs")
    for cid, parent in parents.items():
        if parent is not None and parent not in ids:
            errors.append(f"chapter '{cid}': parent '{parent}' does not exist")
    for cid in parents:  # cycles
        seen, cur = set(), cid
        while cur is not None and cur in parents:
            if cur in seen:
                errors.append(f"chapter '{cid}': its parents form a cycle")
                break
            seen.add(cur)
            cur = parents[cur]
    entries = ed.get("entries")
    if not isinstance(entries, list) or not entries:
        errors.append("entries: a non-empty list is required")
        entries = []
    numbers, orders, keys = set(), set(), set()
    for i, e in enumerate(entries):
        where = f"entries[{i}]"
        if not isinstance(e, dict):
            errors.append(f"{where}: object")
            continue
        if e.get("recordKey") is not None:
            # The source's own identity of this record. It, not the displayed number, decides the record's permanent stable id.
            if not RECORD_KEY.match(str(e["recordKey"])):
                errors.append(f"{where}.recordKey: letters, digits and . _ : - (max 100)")
            elif e["recordKey"] in keys:
                errors.append(f"{where}.recordKey: '{e['recordKey']}' is used twice")
            keys.add(e.get("recordKey"))
        if not _text(str(e.get("number", ""))):
            errors.append(f"{where}.number: required")
        elif e["number"] in numbers:
            errors.append(f"{where}.number: '{e['number']}' is used twice in this edition (each appearance has its own number)")
        numbers.add(e.get("number"))
        if not isinstance(e.get("order"), int) or e["order"] in orders:
            errors.append(f"{where}.order: a unique integer (the original order)")
        orders.add(e.get("order"))
        if e.get("chapterId") not in ids:
            errors.append(f"{where}.chapterId: '{e.get('chapterId')}' is not a chapter of this edition")
        if not _text(e.get("text")):
            errors.append(f"{where}.text: the Arabic text is required")
    # An explicit group joins appearances into ONE narration. When its members do not already read as one narration (same text,
    # narrator, isnad and takhrij), every member needs documented verification, or two different narrations would be merged.
    members = {}
    for i, e in enumerate(entries):
        if isinstance(e, dict) and e.get("groupId"):
            members.setdefault(e["groupId"], []).append((i, e))
    for gid, rows in members.items():
        if len({narration_key(e) for _, e in rows if _text(e.get("text"))}) > 1:
            for i, e in rows:
                if not (_text(e.get("groupEvidence")) and len(e["groupEvidence"].strip()) >= 10):
                    errors.append(f"entries[{i}].groupEvidence: group '{gid}' joins appearances that differ in wording, narrator, isnad or takhrij; "
                                  "document who verified they are one narration, or remove the groupId")
    return errors


# --------------------------------------------------------------------------
# Matching.

def compare(entry, rows, index_strict, index_format, index_search):
    """Returns (status, hadeethenc id or None, reasons)."""
    text = entry["text"]
    sk = strict_key(text)
    exact = index_strict.get(sk, [])
    if len(exact) > 1:
        return REVIEW, None, ["several HadeethEnc records have exactly this text; the reviewer picks the narration"]
    if len(exact) == 1:
        hid = exact[0]
        return EXACT, hid, []
    fk = formatting_key(text)
    same_letters = index_format.get(fk, [])
    if same_letters:
        return FORMATTING, same_letters[0] if len(same_letters) == 1 else None, [
            "same letters, different formatting or diacritics; a reviewer confirms before it is linked"]
    folded = search_key(text)
    similar = index_search.get(folded, [])
    if similar:
        return SIMILAR, similar[0] if len(similar) == 1 else None, [
            "similar wording (letters such as ة/ه, ى/ي or hamza differ); this may be a different narration"]
    return MISSING, None, ["no HadeethEnc record with this wording"]


def metadata_differs(entry, row, en_row) -> list:
    """Narrator, isnad and takhrij of the edition against the publisher's. Only what both give is compared."""
    reasons = []
    ed_takhrij = strict_key((entry.get("takhrij") or {}).get("ar", ""))
    he_takhrij = strict_key(clean(row.get("takhrij")))
    if ed_takhrij and he_takhrij and formatting_key(ed_takhrij) != formatting_key(he_takhrij):
        reasons.append("takhrij differs")
    ed_narrator = strict_key((entry.get("narrator") or {}).get("ar", ""))
    if ed_narrator and ed_narrator not in strict_key(clean(row.get("hadith_text"))) and ed_narrator not in strict_key(clean(row.get("title"))):
        # The publisher keeps the narrator inside the text: the edition's narrator must appear there.
        reasons.append("narrator is not the one named in the publisher's text")
    return reasons


# --------------------------------------------------------------------------
# Building the records.

def narration_key(entry) -> tuple:
    return (strict_key(entry["text"]), strict_key((entry.get("narrator") or {}).get("ar", "")), strict_key(entry.get("isnad", "")),
            strict_key((entry.get("takhrij") or {}).get("ar", "")))


def load_ids(path) -> dict:
    """Stable ids given in earlier runs: {number: stableId}. Either a registry file (ids.json of a run) or a run folder.
    An id that was given to a number is never changed by a later build, whatever is matched afterwards."""
    path = Path(path)
    if path.is_dir() and not (path / "ids.json").exists():
        # A run made before registries existed: its ids are read from its import files.
        ids, book_id = {}, None
        for file in sorted(path.glob("*.import.*.json")):
            for item in json.loads(file.read_text(encoding="utf-8")).get("items", []):
                if item.get("kind") == "book":
                    book_id = item["record"]["id"]
                if item.get("kind") == "hadith":
                    for e in item["record"].get("entries", []):
                        ids[str(e["number"])] = item["record"]["stableId"]
        if not ids:
            raise EditionError(f"{path}: no ids.json and no import files to read ids from")
        return {"book": book_id, "ids": ids, "records": {}}
    if path.is_dir():
        path = path / "ids.json"
    data = json.loads(path.read_text(encoding="utf-8"))
    ids = data.get("ids")
    if not isinstance(ids, dict) or not all(isinstance(k, str) and STABLE.match(str(v)) for k, v in ids.items()):
        raise EditionError(f"{path}: not an id registry")
    records = data.get("records", {})
    if not isinstance(records, dict) or not all(isinstance(v, dict) and STABLE.match(str(v.get("stableId", ""))) and str(v.get("number", "")) != "" for v in records.values()):
        raise EditionError(f"{path}: not an id registry (records)")
    return {"book": data.get("book"), "ids": ids, "records": records}


def build_records(ed, ar, en, prior=None, notes=None):
    book = ed["book"]["id"]
    prior_ids = (prior or {}).get("ids", {})
    prior_records = (prior or {}).get("records", {})
    if prior and prior.get("book") not in (None, book):
        raise EditionError(f"the id registry belongs to book '{prior['book']}', not '{book}'")
    prov = ed["provenance"]
    text_src = prov["text"]["sourceId"]
    rows = ar["rows"] if ar else {}
    en_rows = en["rows"] if en else {}
    index_strict, index_format, index_search = {}, {}, {}
    for hid, row in rows.items():
        t = clean(row.get("hadith_text"))
        if t:
            index_strict.setdefault(strict_key(t), []).append(hid)
            index_format.setdefault(formatting_key(t), []).append(hid)
            index_search.setdefault(search_key(t), []).append(hid)

    groups, order, per_entry = {}, [], []
    # A number once shown for a record stays: the source may renumber or add duplicates later, the record keeps its label and its id.
    renumbered = []
    entries_in_order = []
    for entry in ed["entries"]:
        known = prior_records.get(entry.get("recordKey"))
        if known and str(entry["number"]) != str(known["number"]):
            renumbered.append({"recordKey": entry["recordKey"], "kept": known["number"], "offered": str(entry["number"])})
            entry = dict(entry, number=known["number"])
        entries_in_order.append(entry)
    shown = [str(e["number"]) for e in entries_in_order]
    if len(set(shown)) != len(shown):
        raise EditionError("keeping the numbers already shown would give two entries the same number; the edition must avoid the numbers in the id registry")
    ed = dict(ed, entries=entries_in_order)
    if notes is not None:
        notes["renumbered"], notes["entries"] = renumbered, entries_in_order
    for entry in sorted(ed["entries"], key=lambda e: e["order"]):
        status, hid, reasons = compare(entry, rows, index_strict, index_format, index_search)
        if status == MISSING and entry.get("matchText"):
            # The edition's text adds the narrator and the takhrij around the quoted words. The quoted
            # words alone can show a candidate, never a link: a reviewer decides if it is the same narration.
            probe = dict(entry, text=entry["matchText"])
            probe_status, probe_id, _ = compare(probe, rows, index_strict, index_format, index_search)
            if probe_status in (EXACT, FORMATTING) and probe_id:
                status, hid, reasons = REVIEW, probe_id, ["the quoted words equal a HadeethEnc record; the edition adds more around them, so a reviewer confirms it is the same narration"]
        supplement = None
        if status == EXACT:
            diffs = metadata_differs(entry, rows[hid], en_rows.get(hid, {}))
            if diffs:
                status, reasons = REVIEW, ["text is identical but " + "; ".join(diffs)]
            else:
                supplement = hid
        per_entry.append({"number": entry["number"], "order": entry["order"], "chapterId": entry["chapterId"], "status": status,
                          "hadeethencId": hid if status in (EXACT,) else None, "candidateId": hid if status != EXACT else None, "reasons": reasons})
        explicit = entry.get("groupId")
        key = ("group", explicit) if explicit else ("narration",) + narration_key(entry)
        if key not in groups:
            groups[key] = {"entries": [], "supplement": supplement, "first": entry}
            order.append(key)
        group = groups[key]
        group["entries"].append(entry)
        if group["supplement"] is None:
            group["supplement"] = supplement
        elif supplement is not None and group["supplement"] != supplement:
            raise EditionError(f"entries {group['entries'][0]['number']} and {entry['number']} are grouped as one narration but match different HadeethEnc records")

    records = []
    used_ids = set()
    for key in order:
        group = groups[key]
        first = group["first"]
        hid = group["supplement"]
        # New record: the id comes from the source's record key when there is one (never from the displayed number).
        local = str(first["recordKey"]).rsplit(":", 1)[-1] if first.get("recordKey") else first["number"]
        stable = f"hadeethenc:{hid}" if hid else f"mh:{book}-{local}"
        stable = re.sub(r"[^A-Za-z0-9_.:-]", "-", stable)
        # A stable id, once given, stays: a newly found match never turns mh:… into hadeethenc:… (favourites, memorisation and
        # reading progress hang on the id). The match is kept as the legacy id and as the source of what it supplies.
        earlier = set()
        for e in group["entries"]:
            if e.get("recordKey"):
                if e["recordKey"] in prior_records:
                    earlier.add(prior_records[e["recordKey"]]["stableId"])      # the source's own record identity decides
            elif str(e["number"]) in prior_ids:
                earlier.add(prior_ids[str(e["number"])])                          # an edition without record keys: by number, as before
        if len(earlier) > 1:
            raise EditionError(f"entries {[e['number'] for e in group['entries']]} had different stable ids in the earlier run: {sorted(earlier)}")
        if earlier:
            kept = next(iter(earlier))
            if kept.startswith("hadeethenc:") and hid and kept != f"hadeethenc:{hid}":
                raise EditionError(f"entry {first['number']} had stable id {kept} but now matches HadeethEnc {hid}; a reviewer must resolve it")
            stable = kept
        if not STABLE.match(stable):
            raise EditionError(f"cannot form a stable id for entry {first['number']}")
        if stable in used_ids:
            raise EditionError(f"stable id {stable} would be written twice in this book")
        used_ids.add(stable)
        a = rows.get(hid) if hid else None
        b = en_rows.get(hid, {}) if hid else {}
        sources = {"text": text_src, "translation": None, "explanation": None}
        text_en = clean(first.get("translation"))
        if text_en and "translation" in prov:
            sources["translation"] = prov["translation"]["sourceId"]
        elif a and clean(b.get("hadith_text")):
            text_en, sources["translation"] = clean(b.get("hadith_text")), "hadeethenc"
        explanation = first.get("explanation") or {}
        exp_ar, exp_en = clean(explanation.get("ar")), clean(explanation.get("en"))
        if (exp_ar or exp_en) and "explanation" in prov:
            sources["explanation"] = prov["explanation"]["sourceId"]
        elif a and (clean(a.get("explanation")) or clean(b.get("explanation"))):
            exp_ar, exp_en, sources["explanation"] = clean(a.get("explanation")), clean(b.get("explanation")), "hadeethenc"
        takhrij = first.get("takhrij") or {}
        tk_ar, tk_en = clean(takhrij.get("ar")), clean(takhrij.get("en"))
        if a and not tk_ar:
            tk_ar, tk_en = clean(a.get("takhrij")), clean(b.get("takhrij"))
        gradings = [{"grade": {"ar": clean(g.get("grade", {}).get("ar")), "en": clean(g.get("grade", {}).get("en"))},
                     "scholar": {"ar": clean(g.get("scholar", {}).get("ar")), "en": clean(g.get("scholar", {}).get("en"))},
                     "sourceId": prov.get("gradings", {}).get("sourceId", text_src)} for g in first.get("gradings", [])]
        if a and not gradings and (clean(a.get("grade")) or clean(b.get("grade"))):
            gradings = [{"grade": {"ar": clean(a.get("grade")), "en": clean(b.get("grade"))}, "sourceId": "hadeethenc"}]
        # Several appearances of one narration: every appearance's own benefits and words are kept (union, in order).
        def union(field):
            seen_items, merged_items = set(), []
            for appearance in group["entries"]:
                for item in appearance.get(field, []):
                    key = json.dumps(item, sort_keys=True, ensure_ascii=False)
                    if key not in seen_items:
                        seen_items.add(key)
                        merged_items.append(item)
            return merged_items

        benefits = [{"text": {"ar": clean(x.get("ar")), "en": clean(x.get("en"))}, "sourceId": prov.get("benefits", {}).get("sourceId", text_src)}
                    for x in union("benefits")]
        if a and not benefits:
            # One item per line and per language: equal counts do not prove the lines correspond.
            benefits = ([{"text": {"ar": x, "en": ""}, "sourceId": "hadeethenc"} for x in lines(a.get("benefits"))]
                        + [{"text": {"ar": "", "en": y}, "sourceId": "hadeethenc"} for y in lines(b.get("benefits"))])
        words = [{"word": w["word"], "meaning": {"ar": clean(w.get("meaning", {}).get("ar")), "en": clean(w.get("meaning", {}).get("en"))},
                  "sourceId": prov.get("explanation", {}).get("sourceId", text_src)} for w in union("words")]
        if a and not words:
            for line in lines(a.get("word_meanings")):
                head, sep, tail = line.partition(":")
                if sep and head.strip() and tail.strip():
                    words.append({"word": head.strip(), "meaning": {"ar": tail.strip(), "en": ""}, "sourceId": "hadeethenc"})
        narrator = first.get("narrator") or {}
        version = prov["text"]["dataVersion"]
        if a:
            version += f" · hadeethenc ar {ar['version']} · en {en['version'] if en else '-'}"
        record = {
            "stableId": stable, "legacyId": hid if hid else None,
            "title": {"ar": clean((first.get("title") or {}).get("ar")), "en": clean((first.get("title") or {}).get("en"))},
            "text": {"ar": first["text"].strip(), "en": text_en},
            "narrator": {"id": narrator.get("id"), "ar": clean(narrator.get("ar")), "en": clean(narrator.get("en"))},
            "isnad": clean(first.get("isnad")),
            "explanation": {"ar": exp_ar, "en": exp_en}, "takhrij": {"ar": tk_ar, "en": tk_en},
            "sources": sources, "sourceVersion": version,
            "references": first.get("references", []), "gradings": gradings, "benefits": benefits, "words": words,
            "topics": [],
            "entries": [{"bookId": book, "chapterId": e["chapterId"], "number": str(e["number"]), "order": e["order"],
                         "edition": ed["book"]["edition"],
                         # Wording of this appearance when it is not the record's own (collection-specific wording).
                         "text": {"ar": e["text"].strip() if strict_key(e["text"]) != strict_key(first["text"]) else "",
                                  "en": clean(e.get("translation")) if clean(e.get("translation")) and strict_key(clean(e.get("translation"))) != strict_key(text_en) else ""}}
                        for e in group["entries"]],
        }
        note = next((e["editorNote"] for e in group["entries"] if e.get("editorNote")), None)
        if note:
            record["editorNote"] = {"ar": clean(note.get("ar")), "en": clean(note.get("en"))}
        if not record["narrator"]["id"]:
            del record["narrator"]["id"]
            record["narrator"]["id"] = None
        records.append(record)
    return records, per_entry


def chapter_items(ed):
    """Chapters parents-first, each parent's children in their original order."""
    chapters = ed["chapters"]
    by_parent = {}
    for ch in chapters:
        by_parent.setdefault(ch.get("parentId"), []).append(ch)
    for kids in by_parent.values():
        kids.sort(key=lambda c: c["sortOrder"])
    out = []

    def walk(parent):
        for ch in by_parent.get(parent, []):
            record = {"id": ch["id"], "bookId": ed["book"]["id"], "parentId": ch.get("parentId"), "title": {"ar": clean(ch["title"].get("ar")), "en": clean(ch["title"].get("en"))},
                      "sortOrder": ch["sortOrder"]}
            if ch.get("description"):
                record["description"] = {"ar": clean(ch["description"].get("ar")), "en": clean(ch["description"].get("en"))}
            if ch.get("intro"):
                record["intro"] = {"ar": clean(ch["intro"].get("ar")), "en": clean(ch["intro"].get("en"))}
            if ch.get("quranRefs"):
                record["quranRefs"] = ch["quranRefs"]
            out.append({"kind": "chapter", "operation": "upsert", "record": record})
            walk(ch["id"])

    walk(None)
    return out


def source_records(ed):
    """One source record per source id. Parts with identical facts are listed together, so the notes stay short."""
    out = {}
    for part, row in ed["provenance"].items():
        sid = row["sourceId"]
        notes = "; ".join(f"{k}: {row[k]}" for k in PROVENANCE_KEYS if k != "licence")
        entry = out.setdefault(sid, {"id": sid, "name": row.get("name") or {"ar": sid, "en": sid}, "publisher": row["publisher"],
                                     "url": row["url"], "license": row["licence"], "version": row["dataVersion"],
                                     "redistribution": row["redistribution"], "modification": row["modification"],
                                     "credit": row.get("credit") or row.get("name") or {"ar": sid, "en": sid}, "_groups": {}})
        entry["_groups"].setdefault(notes, []).append(part)
    for entry in out.values():
        groups = entry.pop("_groups")
        entry["notes"] = "\n".join(f"[{', '.join(parts)}] {notes}" for notes, parts in groups.items())
        if len(entry["notes"]) > 1900:
            raise EditionError(f"the provenance notes of source {entry['id']} are too long for a source record; shorten the values")
    return list(out.values())


# --------------------------------------------------------------------------
# Writing: private folder, limits, manifest, report.

def ensure_private(path: Path):
    """Private content never goes into a git-tracked path."""
    path = path.resolve()
    probe = path if path.exists() else path.parent
    while not probe.exists():
        probe = probe.parent
    try:
        top = subprocess.run(["git", "-C", str(probe), "rev-parse", "--show-toplevel"], capture_output=True, text=True, timeout=20)
    except (OSError, subprocess.SubprocessError):
        return
    if top.returncode != 0:
        return  # not inside a repository
    ignored = subprocess.run(["git", "-C", top.stdout.strip(), "check-ignore", "-q", "--no-index", str(path / "x")], capture_output=True)
    if ignored.returncode != 0:
        raise EditionError(f"{path} is inside the repository at {top.stdout.strip()} and is not git-ignored; private content must go outside the repository or to an ignored folder")


def dump(obj) -> bytes:
    return json.dumps(obj, ensure_ascii=False, separators=(",", ":")).encode("utf-8")


def chunk(items):
    """Files of at most 200 items and 4 MiB. An item that alone is too large is an error."""
    files, current, size = [], [], 100
    for item in items:
        blob = len(dump(item)) + 1
        if blob > IMPORT_MAX_BYTES - 100:
            raise EditionError("one item is larger than the import limit (4 MiB)")
        if current and (len(current) >= IMPORT_MAX_ITEMS or size + blob > IMPORT_MAX_BYTES):
            files.append(current)
            current, size = [], 100
        current.append(item)
        size += blob
    if current:
        files.append(current)
    return files


def check_envelope(envelope):
    """The same shape the server accepts, checked here so no unusable file is written."""
    assert set(envelope) == {"schemaVersion", "items"} and envelope["schemaVersion"] == 1
    assert 1 <= len(envelope["items"]) <= IMPORT_MAX_ITEMS, "item count"
    assert len(dump(envelope)) <= 4 * 1024 * 1024, "size"
    seen = set()
    for item in envelope["items"]:
        assert set(item) <= {"kind", "operation", "expectedRevision", "record", "removeEntries"}, "item keys"
        assert item["kind"] in ("hadith", "book", "chapter") and item["operation"] == "upsert"
        rid = item["record"].get("stableId") or item["record"].get("id")
        assert (item["kind"], rid) not in seen, f"duplicate {item['kind']} {rid} in one file"
        seen.add((item["kind"], rid))
        if item["kind"] == "hadith":
            assert STABLE.match(rid), rid
        else:
            assert ID.match(rid), rid


def assert_no_wording(report_text: str, ed):
    """The public report may not carry the edition's wording."""
    pieces = []
    for e in ed["entries"]:
        for key in ("text", "translation"):
            pieces.append(str(e.get(key, "")))
        for sub in ("explanation", "takhrij", "narrator", "title"):
            pieces += [str(v) for v in (e.get(sub) or {}).values()] if isinstance(e.get(sub), dict) else []
    # A chapter's title or introduction is the book's table of contents, not its text; a short common word such as "Introduction" may
    # also be part of a report key. They count as wording only when the report carries them as a whole value.
    structure = []
    for ch in ed["chapters"]:
        structure += [str(v) for v in (ch.get("title") or {}).values()] + [str(v) for v in (ch.get("intro") or {}).values()]
    # The book's own title and edition name are metadata the report is meant to carry; a chapter named like the book (a book with one chapter)
    # is not wording of the text.
    metadata = {str(v).strip() for v in (ed["book"].get("title") or {}).values()} | {str(ed["book"].get("edition", "")).strip()}
    for row in ed["provenance"].values():
        metadata |= {str(row.get(k, "")).strip() for k in ("edition", "numbering", "publisher", "author", "licence", "dataVersion", "url")}
    metadata.discard("")
    for piece in pieces:
        piece = piece.strip()
        if piece in metadata:
            continue
        if len(piece) >= 8 and piece in report_text:
            raise EditionError("the report would contain edition wording; refusing to write it")
    for piece in structure:
        piece = piece.strip()
        if piece in metadata:
            continue
        if len(piece) >= 8 and json.dumps(piece, ensure_ascii=False) in report_text:
            raise EditionError("the report would contain a chapter title; refusing to write it")


def repeat_candidates(ed, key=None):
    """Appearances whose QUOTED wording is identical but whose whole text differs (a different narrator formula,
    variants or takhrij around the same words). They may be one narration repeated in another chapter, but only a
    reviewer can say so: they are listed by number and never grouped automatically."""
    groups = {}
    for entry in ed["entries"]:
        quoted = (key or strict_key)(entry.get("matchText", ""))
        if quoted:
            groups.setdefault(quoted, []).append(str(entry["number"]))
    return [numbers for numbers in groups.values() if len(numbers) > 1]


def coverage(ed, records, per_entry, ar, en):
    def n(pred):
        return sum(1 for r in records if pred(r))
    status = {s: sum(1 for p in per_entry if p["status"] == s) for s in (EXACT, FORMATTING, SIMILAR, REVIEW, MISSING)}
    appearances = sum(len(r["entries"]) for r in records)
    return {
        "chapters": len(ed["chapters"]), "topLevelChapters": sum(1 for c in ed["chapters"] if not c.get("parentId")),
        "entries": len(ed["entries"]), "hadithRecords": len(records), "repeatedHadiths": n(lambda r: len(r["entries"]) > 1),
        "appearancesOfRepeated": sum(len(r["entries"]) for r in records if len(r["entries"]) > 1),
        "sharedWithHadeethenc": n(lambda r: r["stableId"].startswith("hadeethenc:")),
        "arabicText": n(lambda r: r["text"]["ar"]), "englishTranslation": n(lambda r: r["text"]["en"]),
        "explanation": n(lambda r: r["explanation"]["ar"] or r["explanation"]["en"]),
        "benefits": n(lambda r: r["benefits"]), "wordMeanings": n(lambda r: r["words"]),
        "gradings": n(lambda r: r["gradings"]), "takhrij": n(lambda r: r["takhrij"]["ar"] or r["takhrij"]["en"]),
        "narrator": n(lambda r: r["narrator"]["ar"] or r["narrator"]["en"]), "isnad": n(lambda r: r["isnad"]),
        "chaptersWithIntro": sum(1 for c in ed["chapters"] if c.get("intro")),
        "chaptersWithQuranRefs": sum(1 for c in ed["chapters"] if c.get("quranRefs")),
        "repeatCandidates": repeat_candidates(ed),
        "repeatCandidatesIgnoringFormatting": repeat_candidates(ed, formatting_key),
        "matching": status,
        "notLinkedForReview": [{"number": p["number"], "status": p["status"], "candidateId": p["candidateId"]} for p in per_entry
                               if p["status"] in (FORMATTING, SIMILAR, REVIEW)],
    }


def build(args):
    ed = json.loads(Path(args.edition).read_text(encoding="utf-8"))
    errors = validate_edition(ed)
    if errors:
        raise EditionError("the edition file is not valid:\n  " + "\n  ".join(errors[:40]) + (f"\n  … and {len(errors) - 40} more" if len(errors) > 40 else ""))
    ar = load_csv(Path(args.ar)) if args.ar else None
    en = load_csv(Path(args.en)) if args.en else None
    book = ed["book"]
    prior = load_ids(args.ids) if getattr(args, "ids", None) else None
    # Stable ids are permanent: a book that was built before MUST be built again with its registry, or its records could get new ids.
    earlier_runs = [p for p in (Path(args.private_dir) / ed["book"]["id"]).glob("*/ids.json")] if (Path(args.private_dir) / ed["book"]["id"]).exists() else []
    if earlier_runs and prior is None:
        raise EditionError(f"book '{ed['book']['id']}' was built before ({len(earlier_runs)} earlier run(s) in the private folder): pass --ids <earlier run> so every stable id is kept")
    notes = {}
    records, per_entry = build_records(ed, ar, en, prior, notes)
    ed = dict(ed, entries=notes["entries"])
    book_record = {"id": book["id"], "title": {"ar": clean(book["title"].get("ar")), "en": clean(book["title"].get("en"))},
                   "author": {"ar": clean((book.get("author") or {}).get("ar")), "en": clean((book.get("author") or {}).get("en"))},
                   "description": {"ar": clean((book.get("description") or {}).get("ar")), "en": clean((book.get("description") or {}).get("en"))},
                   "edition": book["edition"], "sortOrder": book.get("sortOrder", 1)}
    if isinstance(book.get("expectedCount"), int):
        book_record["expectedCount"] = book["expectedCount"]
    items = [{"kind": "book", "operation": "upsert", "record": book_record}] + chapter_items(ed) \
        + [{"kind": "hadith", "operation": "upsert", "record": r} for r in records]
    report = {"tool": TOOL_VERSION, "book": book["id"], "edition": book["edition"], "expectedCount": book.get("expectedCount"),
              "provenance": ed["provenance"], "files": {"ar": {"version": ar["version"], "sha256": ar["sha256"]} if ar else None,
                                                         "en": {"version": en["version"], "sha256": en["sha256"]} if en else None},
              "coverage": coverage(ed, records, per_entry, ar, en),
              "review": {"scholarly": "not started", "language": "not started"}, "perEntry": per_entry}
    report_text = json.dumps(report, ensure_ascii=False, indent=2) + "\n"
    assert_no_wording(report_text, ed)

    private = Path(args.private_dir)
    ensure_private(private)
    run_id = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%S%fZ")
    run = private / book["id"] / run_id
    if run.exists():
        raise EditionError(f"{run} already exists; runs are never overwritten")
    run.mkdir(parents=True)
    names = []
    for number, part in enumerate(chunk(items), start=1):
        envelope = {"schemaVersion": 1, "items": part}
        check_envelope(envelope)
        name = f"{book['id']}.import.{number:03d}.json"
        (run / name).write_bytes(dump(envelope) + b"\n")
        names.append(name)
    registry_records = {}
    by_number_key = {str(e["number"]): e.get("recordKey") for e in ed["entries"]}
    for r in records:
        for e in r["entries"]:
            key_of = by_number_key.get(str(e["number"]))
            if key_of:
                registry_records[key_of] = {"stableId": r["stableId"], "number": str(e["number"])}
    # Records of earlier runs that this edition no longer offers stay in the registry: an id is never reused for another record.
    for key_of, row in (prior or {}).get("records", {}).items():
        registry_records.setdefault(key_of, row)
    registry = {"version": 2, "book": book["id"], "ids": {str(e["number"]): r["stableId"] for r in records for e in r["entries"]}, "records": registry_records}
    (run / "ids.json").write_text(json.dumps(registry, indent=1, sort_keys=True) + "\n", encoding="utf-8")
    (run / f"{book['id']}.sources.json").write_text(json.dumps(source_records(ed), ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    inputs = {"edition": sha256_file(Path(args.edition)), "ar": ar["sha256"] if ar else None, "en": en["sha256"] if en else None}
    manifest = {"tool": TOOL_VERSION, "book": book["id"], "runId": run_id, "createdAt": datetime.now(timezone.utc).isoformat(),
                "inputs": inputs, "importOrder": names, "sources": f"{book['id']}.sources.json",
                "files": {n: sha256_file(run / n) for n in names + [f"{book['id']}.sources.json", "ids.json"]}}
    (run / "manifest.json").write_text(json.dumps(manifest, indent=1) + "\n", encoding="utf-8")
    Path(args.report_dir).mkdir(parents=True, exist_ok=True)
    report["runId"] = run_id
    prior_ids = (prior or {}).get("ids", {})
    report["numbersKept"] = {"renumberedBySource": len(notes["renumbered"]), "recordKeys": [x["recordKey"] for x in notes["renumbered"]][:100]}
    report["stableIds"] = {"kept": sum(1 for n, v in registry["ids"].items() if prior_ids.get(n) == v), "new": sum(1 for n in registry["ids"] if n not in prior_ids),
                           "changed": sum(1 for n, v in registry["ids"].items() if n in prior_ids and prior_ids[n] != v)}
    out = Path(args.report_dir) / f"match_{book['id']}.json"
    out.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    c = report["coverage"]
    print(f"{book['id']}: {c['chapters']} chapters, {c['entries']} entries -> {c['hadithRecords']} hadith records; "
          f"exact {c['matching'][EXACT]}, formatting-only {c['matching'][FORMATTING]}, similar {c['matching'][SIMILAR]}, "
          f"needs review {c['matching'][REVIEW]}, missing {c['matching'][MISSING]}; {len(names)} import file(s) in {run}")
    return 0


def verify(args):
    """Fails when the files were changed, or were made from other inputs than the ones given."""
    run = Path(args.run_dir)
    manifest = json.loads((run / "manifest.json").read_text(encoding="utf-8"))
    for name, digest in manifest["files"].items():
        if sha256_file(run / name) != digest:
            raise EditionError(f"{name} changed after it was written")
    current = {"edition": sha256_file(Path(args.edition)), "ar": sha256_file(Path(args.ar)) if args.ar else None,
               "en": sha256_file(Path(args.en)) if args.en else None}
    if current != manifest["inputs"]:
        raise EditionError("these import files were made from other inputs than the ones given (stale run); build again")
    extra = {p.name for p in run.glob("*.json")} - set(manifest["files"]) - {"manifest.json"}
    if extra:
        raise EditionError("unexpected files in the run folder: " + ", ".join(sorted(extra)))
    print(f"{manifest['book']} run {manifest['runId']}: {len(manifest['files'])} files verified; import in this order: " + ", ".join(manifest["importOrder"]))
    return 0


def main(argv):
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = p.add_subparsers(dest="command", required=True)
    b = sub.add_parser("build")
    b.add_argument("--edition", required=True)
    b.add_argument("--ar")
    b.add_argument("--en")
    b.add_argument("--ids", help="the ids.json (or run folder) of an earlier build of this book: ids already given are kept")
    b.add_argument("--private-dir", required=True)
    b.add_argument("--report-dir", required=True)
    v = sub.add_parser("verify")
    v.add_argument("--run-dir", required=True)
    v.add_argument("--edition", required=True)
    v.add_argument("--ar")
    v.add_argument("--en")
    args = p.parse_args(argv)
    try:
        return build(args) if args.command == "build" else verify(args)
    except EditionError as error:
        print(f"error: {error}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
