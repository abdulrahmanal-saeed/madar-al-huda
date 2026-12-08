#!/usr/bin/env python3
"""Academy extraction tool: Google Docs JSON -> academy-package/1 files.

Reads exports of the owner's own documents and writes draft packages that the
admin MCP/import accepts. It never writes or rewrites lesson text: lines are
copied verbatim (UTF-8, diacritics kept); what it cannot parse with certainty
is reported, not guessed. Output stays outside the repository.

  extract_docs.py tracker TRACKER.txt                  -> manifest JSON
  extract_docs.py build MANIFEST.json DOCS_DIR OUT_DIR -> package-NNNN.json + validation.json

DOCS_DIR holds one Docs API JSON file per document id: <docId>.json.
"""
import argparse
import hashlib
import json
import re
import sys
from pathlib import Path

FORMAT = "academy-package/1"
CHUNK = 100  # records per package file (the MCP limit)
ID = r"(?:FND|INT|ADV)-(?:AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2}"
DIGITS = str.maketrans("٠١٢٣٤٥٦٧٨٩", "0123456789")

# Tracker label -> document kind. Labels are the ones the production tracker uses.
LABELS = [
    ("المقال العربي", "article_ar"), ("English article", "article_en"),
    ("نص التسجيل العربي", "script_ar"), ("English recording script", "script_en"),
    ("نشاط", "activity"), ("اختبار الدرس", "quiz"), ("بطاقات المراجعة", "flashcards"),
    ("الأدلة والمصادر", "evidence"), ("بطاقة الدرس", "card"), ("فهرس الملفات", "index"),
]


# ---------- Docs JSON -> lines ----------

def _runs(paragraph):
    return "".join(r.get("textRun", {}).get("content", "") for r in paragraph.get("elements", []))


def doc_lines(doc):
    """[(style, text)] in reading order; tables become one 'TABLE' line per row. Blank lines dropped."""
    content = doc.get("content", doc)
    out = []

    def walk(elements):
        for e in elements:
            if "paragraph" in e:
                text = _runs(e["paragraph"]).rstrip("\n")
                if text.strip():
                    out.append((e["paragraph"].get("paragraphStyle", {}).get("namedStyleType", "NORMAL_TEXT"), text))
            elif "table" in e:
                for row in e["table"].get("tableRows", []):
                    cells = []
                    for cell in row.get("tableCells", []):
                        cells.append(" / ".join(
                            _runs(c["paragraph"]).strip() for c in cell.get("content", []) if "paragraph" in c and _runs(c["paragraph"]).strip()))
                    out.append(("TABLE", " | ".join(cells)))

    def tabs(items):
        for tab in items:
            walk(tab.get("documentTab", {}).get("body", {}).get("content", []))
            tabs(tab.get("childTabs", []))

    tabs(content.get("tabs", []))
    if not content.get("tabs"):
        walk(content.get("body", {}).get("content", []))
    return out


def split_bilingual(text):
    """'ar | en' -> (ar, en); a line without the separator is Arabic only."""
    if " | " in text:
        ar, en = text.split(" | ", 1)
        return ar.strip(), en.strip()
    return text.strip(), ""


_LATIN_START = re.compile(r"(?:(?<=\s)|^)(?=[A-Za-z“\"'‘][A-Za-z])")


def split_mixed(text):
    """'عربي English' (one space, no separator) -> (ar, en) at the first Latin word that follows
    Arabic. Text with no Arabic before the Latin part, or no Latin part, stays whole in the Arabic slot."""
    for m in _LATIN_START.finditer(text):
        if m.start() > 0 and re.search(r"[\u0600-\u06FF]", text[:m.start()]):
            return text[:m.start()].strip(), text[m.start():].strip()
    return text.strip(), ""


# ---------- Tracker -> manifest ----------

def parse_tracker(text):
    """{lessonId: {title, docs: {kind: docId}}}. Lessons that only point to an index document carry docs.index."""
    lessons = {}
    current = None
    for raw in text.splitlines():
        line = raw.strip()
        head = re.match(rf"^({ID})\s*(?:[•—-]\s*(.*?))?\s*(?:\||•\s*v[\d.]+.*)?$", line)
        if head and "docs.google.com" not in line and "drive.google.com" not in line:
            current = head.group(1)
            lessons.setdefault(current, {"title": (head.group(2) or "").split("|")[0].split("•")[0].strip(), "docs": {}})
            continue
        url = re.search(r"docs\.google\.com/document/d/([\w-]+)", line)
        if not url:
            continue
        owner = current
        prefixed = re.match(rf"^({ID})\s*\|\s*(.*)$", line)
        label = line
        if prefixed:
            owner, label = prefixed.group(1), prefixed.group(2)
            lessons.setdefault(owner, {"title": "", "docs": {}})
        if owner is None:
            continue
        for needle, kind in LABELS:
            if label.startswith(needle) or label.lstrip().startswith(needle):
                lessons[owner]["docs"].setdefault(kind, url.group(1))
                break
    return lessons


# ---------- Article ----------

def parse_article(lines, language, lesson_id=None):
    """Blocks copied verbatim. The first TITLE line is the title and is not repeated as a block. With no line in
    the Title style, a first line that is the title written beside the lesson id is the title."""
    title, blocks = "", []
    first = None
    if lesson_id is not None and not any(style == "TITLE" for style, _ in lines):
        first = generic_article_title(lines, lesson_id)
    for style, text in lines:
        if first is not None and not title:
            title = first
        elif style == "TITLE" and not title:
            title = text
        elif style.startswith("HEADING"):
            blocks.append({"type": "heading", "level": int(style[-1]), "language": language, "text": {language: text}})
        elif style == "TABLE":
            blocks.append({"type": "table", "language": language, "text": {language: text}})
        else:
            blocks.append({"type": "paragraph", "language": language, "text": {language: text}})
    return title, blocks


def split_bilingual_article(lines, lesson_id):
    """One document holding both articles (`Lesson AR EN`): {'ar': lines, 'en': lines} or None. The lesson id
    line (`<lesson> | …`) opens each language; the second part starts at the title written just before its id line.
    Each part must be written in one script (Arabic, or Latin), else nothing is split."""
    head = re.compile(re.escape(lesson_id) + r"\s*\|")
    ids = [i for i, (_, t) in enumerate(lines) if head.match(t.strip())]
    if len(ids) != 2:
        return None
    start = ids[1]
    for i in range(ids[1] - 1, ids[0], -1):
        if lines[i][1].strip():
            start = i
            break
    parts = [lines[:start], lines[start:]]

    def script(part):
        text = " ".join(t for _, t in part)
        ar, la = len(_ARABIC.findall(text)), len(re.findall(r"[A-Za-z]", text))
        return "ar" if ar > 3 * la else ("en" if la > 3 * ar else None)
    langs = [script(p) for p in parts]
    if sorted(langs, key=str) != ["ar", "en"]:
        return None
    # A part with no Title-style line: the line just before its id line is its title.
    for k, part in enumerate(parts):
        filled = [i for i, (_, t) in enumerate(part) if t.strip()]
        if not any(st == "TITLE" for st, _ in part) and len(filled) >= 2 and head.match(part[filled[1]][1].strip()):
            part = list(part)
            part[filled[0]] = ("TITLE", part[filled[0]][1])
            parts[k] = part
    return {langs[0]: parts[0], langs[1]: parts[1]}


# ---------- Generic block readers (fallback; hosting/admin/academy-extract-generic.php) ----------
# A record starts at its id (Q01 / <lesson>-Q01, R01 / <lesson>-R01) and runs to the next record or a closing
# note. Inside it the reader looks for the parts every layout has: metadata (O#, E##, a skill word), a bilingual
# prompt, lettered options, one key and labelled feedback. Used only when the layout readers could not read a
# document, so documents that already import are never read differently. Nothing is invented.

_ARABIC = re.compile(r"[؀-ۿ]")


def _g_sorted_dups(ids, message):
    return [f"{d}: {message}" for d in sorted({i for i in ids if ids.count(i) > 1})]


def _g_evidence(text, lesson_id):
    def expand(r):
        a, b = int(r.group(1)), int(r.group(2))
        if b < a or b - a > 30:
            return r.group(0)
        return "/".join(f"E{i:02d}" for i in range(a, b + 1))
    text = re.sub(r"\bE(\d{2})\s*[–—-]\s*E(\d{2})\b", expand, text)
    return list(dict.fromkeys(f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", text)))


def _g_bi(text):
    text = text.strip()
    for sep in (" / ", " | "):
        if sep in text:
            ar, en = text.split(sep, 1)
            if not ar.strip() or not en.strip():
                continue
            # Written English first (`importance of rights / عظم الحق`): the sides are named by their script.
            if not _ARABIC.search(ar) and _ARABIC.search(en) and not re.search(r"[A-Za-z]", en):
                ar, en = en, ar
            return {"ar": ar.strip(), "en": en.strip()}
    m = re.match(r"^(.*?[؟?])\s+([A-Za-z“\"‘'].*)$", text, re.S)
    if m and _ARABIC.search(m.group(1)):
        return {"ar": m.group(1).strip(), "en": m.group(2).strip()}
    ar, en = split_mixed(text)
    # Text with no Arabic letter at all is English (`recall`), never the Arabic side.
    if not en and not _ARABIC.search(ar) and re.search(r"[A-Za-z]{2}", ar):
        return {"ar": "", "en": ar}
    return {"ar": ar, "en": en}


_G_AGGREGATE = re.compile(r"^(?:Full key|(?:ال)?مفتاح(?:\s+(?:نهائي|النهائي|الثابت|التجميع))?|مراجعة المفاتيح)\s*:?\s*([A-Da-d](?:\s*[,،/]\s*[A-Da-d])+)(?![^\W_])")


def _g_keyed_line(t):
    """A line holding a question's key followed by more text (its feedback): what follows it closes the question."""
    return re.search(r"(?:^|[\s.])(?:Key\s*[:=]?\s*(?:Q\d{2}(?:-T)?-)?|المفتاح\s*[:=]?\s*|answer_key\s*=\s*)[A-Da-d](?![^\W_])\.?\s*\S", t) is not None


_G_LABELS = r"(?:التفسير\s*/\s*Correct|عند الخطأ\s*/\s*Incorrect|عند الخطأ|الصواب|صواب|صحيح|خطأ|Correct feedback|Incorrect feedback|Correct|Incorrect|Try again|Retry)\s*:"


def _g_feedback(text):
    text = text.strip()
    if not text:
        return {}
    parts = re.split("(" + _G_LABELS + ")", text)
    fb = {}

    def put(kind, english_only, body):
        body = re.sub(r"\s*/\s*$", "", body).strip()
        if not body:
            return
        # An English label over a bilingual body (`Correct feedback: نص. / Text.`) still splits.
        pair = {"ar": "", "en": body} if english_only and not _ARABIC.search(body) else _g_bi(body)
        for lang in ("ar", "en"):
            if pair[lang] and not fb.get(kind, {}).get(lang):
                fb.setdefault(kind, {})[lang] = pair[lang]
    put("correct", False, parts[0])
    for i in range(1, len(parts) - 1, 2):
        kind = "incorrect" if re.search(r"خطأ|Incorrect|Try again|Retry", parts[i]) else "correct"
        put(kind, bool(re.match(r"^(?:Correct|Incorrect|Try again|Retry)", parts[i])), parts[i + 1])
    return {k: {"ar": v.get("ar", ""), "en": v.get("en", "")} for k, v in sorted(fb.items())}


def _g_meta(s, lesson_id, prompt_follows):
    meta = {"objective": None, "evidence": [], "skill": None, "topic": None, "rest": ""}
    sep = r"(?:\s*[|•.:—–]\s*|\s+|$)"
    s = re.sub(r"^[\s|•:—–-]+", "", s)
    while s:
        m = re.match(r"^((?:OBJ|O)\d+(?:\s*[/,،–—-]\s*(?:OBJ|O)?\d+)*)" + sep, s)
        if m:
            if meta["objective"] is None:
                meta["objective"] = re.sub(r"\s+", "", m.group(1))
        elif (m := re.match(r"^(E\d{2}(?:\s*[/,،–—-]\s*E\d{2})*)" + sep, s)):
            meta["evidence"] = list(dict.fromkeys(meta["evidence"] + _g_evidence(m.group(1), lesson_id)))
        elif (m := re.match(r"^(?:[CA]\d{2}(?:-\d+)?)" + sep, s)):
            pass  # a reference to a case or an activity item: kept out of the prompt, not a record field
        elif (m := re.match(r"^(skill|tags?)\s*:\s*([^|]*?)\s*(?:\||$)", s, re.I)):
            if m.group(1).lower() == "skill" and meta["skill"] is None and m.group(2):
                meta["skill"] = _g_bi(m.group(2))
        elif (m := re.match(r"^(?:single|multiple)_choice\b" + sep, s)):
            pass  # the question type word
        elif meta["skill"] is None and (m := re.match(r"^([^|•؟?]{1,48}?\s\|\s[^|•؟?]{1,48}?)\s*•\s*", s)):
            meta["skill"] = _g_bi(m.group(1))
        elif meta["skill"] is None and (m := re.match(r"^([a-z][a-z_ -]{1,30}?)\s+(?=E\d{2}\b)", s)):
            meta["skill"] = {"ar": "", "en": m.group(1).strip()}
        elif meta["skill"] is None and (m := re.match(r"^([^|•؟?]{1,48}?)\s*[|•]\s*", s)):
            meta["skill"] = _g_bi(m.group(1))
        elif meta["skill"] is None and (m := re.match(r"^([a-z][a-z_ ]{1,30})\.\s+", s)):
            meta["skill"] = {"ar": "", "en": m.group(1).strip()}
        else:
            break
        s = re.sub(r"^[\s|•]+", "", s[len(m.group(0)):])
    # A bilingual skill (`تطبيق / auditory recognition (…)`) may be longer than a one-word skill.
    if prompt_follows and s and not re.search(r"[؟?]", s) and (
            len(s) <= 48 or (meta["skill"] is None and len(s) <= 96 and re.match(r"^[^/|]*[؀-ۿ][^/|]* / [A-Za-z][^؀-ۿ]*$", s))):
        if meta["skill"] is None:
            meta["skill"], s = _g_bi(s), ""
        elif meta["skill"]["en"] == "" and re.match(r"^[A-Za-z][A-Za-z \-]*$", s):
            meta["skill"]["en"], s = s, ""
        # A tag after a complete skill (`معرفة / recall | neighborhood`) names the topic; it is not the prompt.
        elif meta["skill"]["ar"] and meta["skill"]["en"] and re.match(r"^[A-Za-z][A-Za-z \-]*$", s):
            meta["topic"], s = s, ""
    meta["rest"] = re.sub(r"^[\s|•:—–-]+", "", s)
    return meta


def _g_side(s):
    """One side of an option or card: a value with no words (a number, a formula) reads the same in both languages."""
    s = re.sub(r"[\s.;؛,،]+$", "", s.strip())
    if not _ARABIC.search(s) and not re.search(r"[A-Za-z]{2}", s):
        return {"ar": s, "en": s}
    return _g_bi(s)


def _g_options(text):
    lines = text.split("\n")
    opts, keep = [], []
    for line in lines:
        m = re.match(r"^([A-Da-d])\s*(?:—|–|-|:|\)|\.)\s+(.+)$", line.strip())
        if m:
            opts.append({"id": m.group(1), "text": _g_side(m.group(2))})
        else:
            keep.append(line)
    if len(opts) >= 2:
        return opts, "\n".join(keep).strip()
    run, best = [], []
    for i, line in enumerate(lines):
        m = re.match(r"^([A-Da-d])\s+(\S.*)$", line.strip())
        prev = run[-1] if run else None
        if m and prev is not None and prev[0] == i - 1 and ord(m.group(1)) == ord(prev[1]) + 1:
            run.append((i, m.group(1), m.group(2)))
        elif m and m.group(1) in ("A", "a"):
            run = [(i, m.group(1), m.group(2))]
        else:
            run = []
        if len(run) >= 2:
            best = list(run)
    if best:
        taken = {r[0] for r in best}
        keep = [line for i, line in enumerate(lines) if i not in taken]
        return [{"id": r[1], "text": _g_side(r[2])} for r in best], "\n".join(keep).strip()
    flat = re.sub(r"\s+", " ", text)
    m = re.search(r"(?:^|\s)([aA]):\s", flat)
    if m:
        start = m.start()
        parts = [p for p in re.split(r"(?:^|\s)([a-dA-D]):\s+", flat[start:]) if p]
        opts = [{"id": parts[i], "text": _g_side(parts[i + 1])} for i in range(0, len(parts) - 1, 2)]
        if len(opts) >= 2:
            return opts, flat[:start].strip()
    for first, rng in (("A", "B-D"), ("a", "b-d")):
        second = rng[0]
        found = list(re.finditer(rf"(?:^|\s){first}\s+", flat))
        if not found:
            continue
        after_q = [f.start() for f in found if re.search(r"[?؟:]\s*$", flat[:f.start() + 1])]
        others = [f.start() for f in found if not re.search(r"[?؟:]\s*$", flat[:f.start() + 1])]
        for pos in list(reversed(after_q)) + list(reversed(others)):
            tail = flat[pos:]
            if not re.match(rf"^\s*{first}\s+.+?\s*[;؛]\s*{second}\s+", tail, re.S):
                continue
            opts = []
            for part in re.split(rf"\s*[;؛]\s*(?=[{rng}]\s)", tail.strip()):
                o = re.match(rf"^([{first}{rng}])\s+(.+)$", part, re.S)
                if not o:
                    return None
                opts.append({"id": o.group(1), "text": _g_side(o.group(2))})
            return opts, flat[:pos].strip()
    # `… ? A نص / text. B نص / text. C نص / text.`: after the prompt's question mark, letters in order, each
    # option closed by a full stop. A letter inside an option's text never starts one unless it is the next letter.
    for order in ("ABCD", "abcd"):
        at = re.search(rf"[?؟]\s+(?={order[0]}\s)", flat)
        if not at:
            continue
        pos = at.end()
        tail = flat[pos:].strip()
        opts = []
        for i in range(4):
            if not tail:
                break
            nxt = order[i + 1] if i < 3 else "Z"
            o = re.match(rf"^{order[i]}\s+(.+?)(?:\.\s+(?={nxt}\s)|\.?\s*$)", tail, re.S)
            if not o:
                break
            opts.append({"id": order[i], "text": _g_side(o.group(1))})
            tail = tail[o.end():].strip()
        if len(opts) >= 2 and tail == "":
            return opts, flat[:pos].strip()
    m = re.search(r"(?:^|\s)([Aa])\s+((?:[^\s\w]|[\d_])+)\s+([Bb])\s+((?:[^\s\w]|[\d_])+)(?:\s+([Cc])\s+((?:[^\s\w]|[\d_])+))?(?:\s+([Dd])\s+((?:[^\s\w]|[\d_])+))?\s*\.?\s*$", flat)
    if m:
        opts = []
        for i in range(1, 9, 2):
            if m.group(i):
                opts.append({"id": m.group(i), "text": _g_side(m.group(i + 1))})
        return opts, flat[:m.start()].strip()
    return None


_G_KEY_LINE = re.compile(r"^(?:answer_key\s*=|Key\s*[:=]?\s*[A-Da-d]\b|المفتاح\s*[:=]?\s*[A-Da-d]\b)")
_G_KEY_ANY = re.compile(r"(?:answer_key\s*=|\bKey\s*[:=]?\s*[A-Da-d]\b|المفتاح\s*[:=]?\s*[A-Da-d]\b)")


def generic_quiz(lines, lesson_id):
    """(quiz, [questions], [problems]) or None when the document has no Q## record."""
    L = re.escape(lesson_id)
    # `Q05-T` is the written alternative of Q05 (an item that needs approved media); it is never counted with it.
    head = re.compile(rf"^(?:{L}-)?Q(\d{{2}})(-T)?(?![0-9A-Za-z])(.*)$")
    end = re.compile(rf"^(?:(?:{L}-)?(?:[RIAF]\d{{2}}(?![0-9])|QUIZ\b)|FLASHCARDS\b|Flashcards\b|Case model\b|completion_mode\b|review_status\b|Blueprint\b|(?:Full key|المفتاح|Key)\s*:?\s*[A-Da-d]\s*[,،])")
    header, footer, blocks, aggregate, cur = [], [], [], None, -1
    for style, raw in lines:
        t = raw.replace("\\_", "_").strip()
        if not t or style == "TITLE":
            continue
        # An option written with its question id (`<lesson>-Q01-A: …`) is the lettered option `A: …`.
        t = re.sub(rf"^(?:{L}-)?Q\d{{2}}-([A-Da-d])\s*:", r"\1:", t)
        k = _G_AGGREGATE.match(t)
        if k:
            aggregate = re.split(r"\s*[,،/]\s*", k.group(1))
            if blocks:
                footer.append(t)
            cur = -1
            continue
        m = head.match(t)
        if m:
            blocks.append({"num": m.group(1), "alt": bool(m.group(2)), "head": m.group(3), "lines": [], "keyed": _g_keyed_line(m.group(3))})
            cur = len(blocks) - 1
            continue
        if cur < 0:
            (footer if blocks else header).append(t)
            continue
        if end.match(t):
            cur = -1
            continue
        # After a key line that carries its feedback, an unlabelled line is a closing note (scoring, policy).
        if blocks[cur]["keyed"] and not re.match(r"^(?:" + _G_LABELS + r"|E\d{2}\b|Evidence\s*:)", t):
            footer.append(t)
            cur = -1
            continue
        if _G_KEY_LINE.match(t) and _G_KEY_ANY.search("\n".join([blocks[cur]["head"]] + blocks[cur]["lines"])):
            cur = -1
            continue
        blocks[cur]["lines"].append(t)
        if _g_keyed_line(t):
            blocks[cur]["keyed"] = True
    if not blocks:
        return None
    questions, problems = [], []
    for b in blocks:
        qid = f"{lesson_id}-Q{b['num']}" + ("-T" if b["alt"] else "")
        # The full id repeated in brackets after the short one (`Q01 (<lesson>-Q01) • …`) must be the same id.
        full = re.match(r"^\s*\(\s*([A-Z]{3}-[A-Z]{3}-\d{2}-Q\d{2}(?:-T)?)\s*\)", b["head"])
        if full:
            if full.group(1) != qid:
                problems.append(f"{qid}: the full id {full.group(1)} written beside it is a different question")
            b["head"] = b["head"][full.end():]
        text = b["head"] + ("\n" + "\n".join(b["lines"]) if b["lines"] else "")
        q = {"id": qid, "type": "multiple_choice", "options": [], "feedback": {}, "evidence": []}
        key = after = None
        k = re.search(rf"(?:^|[\s.])(?:answer_key\s*=\s*|Answer\s+key\s*[:=]\s*|Answer\s*:\s*(?:{L}-)?(?:Q\d{{2}}-)?|Key\s*[:=]?\s*(?:Q\d{{2}}(?:-T)?-)?|المفتاح\s*[:=]?\s*|الإجابة(?: الصحيحة)?\s*[:=]\s*)([A-Da-d])(?![^\W_])\.?", text)
        if k:
            key = k.group(1)
            after = text[k.end():]
            # `المفتاح B يجمع …`: with no full stop the letter is the subject of the sentence that follows; kept.
            if not k.group(0).endswith(".") and re.match(r"^ +[^\W\d_]", after):
                after = key + after
            text = text[:k.start()]

        def read(text):
            parts = text.split("\n", 1)
            meta = _g_meta(parts[0], lesson_id, len(parts) > 1)
            body = (meta["rest"] + ("\n" + parts[1] if len(parts) > 1 else "")).strip()
            return meta, body, _g_options(body)
        meta, body, opt = read(text)
        # A key written as a bare letter after the last option counts only when the text before it reads as
        # options that include that letter.
        if key is None:
            for b2 in re.finditer(r"\.\s+([A-Da-d])\s*(?:[؛;.](?=\s|$)|$)", text):
                before = text[:b2.start() + 1]
                m2, body2, opt2 = read(before)
                if opt2 is None or b2.group(1) not in [o["id"] for o in opt2[0]]:
                    continue
                key, meta, body, opt = b2.group(1), m2, body2, opt2
                after = text[b2.end():]
                break
        if after is not None:
            after = re.sub(r"^\s*\|?\s*alternatives\s*:\s*none\b\.?", "", after, flags=re.I)
            ev = re.match(r"^\s*((?:E\d{2}(?:\s*[,،/–—-]\s*)?)+)\.?", after)
            if ev:
                q["evidence"] = _g_evidence(ev.group(1), lesson_id)
                after = after[ev.end():]
            ev = re.search(r"(?:^|\s)Evidence\s*:\s*((?:E\d{2}(?:\s*[,،/–—-]\s*|\s+)?)+)\.?", after)
            if ev:
                q["evidence"] = list(dict.fromkeys(q["evidence"] + _g_evidence(ev.group(1), lesson_id)))
                after = after.replace(ev.group(0), " ")
            # `E05,E06; media asset X; do not activate …. صحيح: …`: a production note between the evidence and the
            # feedback. Kept internal, never shown as feedback.
            nt = re.match(r"^\s*[;؛]\s*(.+?)\s*(?=" + _G_LABELS + r"|$)", after, re.S)
            if nt:
                q["note"] = nt.group(1).strip()
                asset = re.search(r"\bmedia asset\s+([A-Za-z0-9][A-Za-z0-9_.-]*[A-Za-z0-9])", nt.group(1))
                if asset:
                    q["media"] = asset.group(1)
                after = after[nt.end():]
            # The key repeated for the English feedback (`المفتاح A. نص. Key A. Text.`): both must name the same option.
            k2 = re.search(r"(?:^|\s)Key\s*[:=]?\s*(?:Q\d{2}(?:-T)?-)?([A-Da-d])(?![^\W_])\.?\s*", after)
            if k2:
                if k2.group(1) != key:
                    problems.append(f"{qid}: the Arabic key {key} and the English key {k2.group(1)} disagree")
                en = after[k2.end():]
                if "." not in k2.group(0) and re.match(r"^[^\W\d_]", en) and not re.match(_G_LABELS, en):
                    en = k2.group(1) + " " + en
                after = after[:k2.start()] + " " + (en if re.match(r"^\s*" + _G_LABELS, en) else "Correct: " + en)
            # Evidence closing the feedback, with the source it points to (`… rule. E02, Bukhari 6014.`).
            ev = re.search(r"(?:^|(?<=[.!?؟])\s+)(E\d{2}(?:\s*[,،/–—-]\s*E\d{2})*)(?:\s*[,،;]\s*([^.]*?))?\s*\.?\s*$", after)
            if ev:
                q["evidence"] = list(dict.fromkeys(q["evidence"] + _g_evidence(ev.group(1), lesson_id)))
                if ev.group(2):
                    q["locator"] = ev.group(2).strip()
                after = after[:ev.start()]
            q["feedback"] = _g_feedback(re.sub(r"\s+", " ", after))
        if opt is None:
            problems.append(f"{qid}: fewer than two options read")
            prompt = body
        else:
            q["options"], prompt = opt
        if meta["objective"] is not None:
            q["objective"] = meta["objective"]
        if meta["skill"] is not None:
            q["skill"] = meta["skill"]
        if meta["topic"] is not None:
            q["topic"] = meta["topic"]
        if b["alt"]:
            q["alternativeFor"] = f"{lesson_id}-Q{b['num']}"
        q["evidence"] = list(dict.fromkeys(meta["evidence"] + q["evidence"]))
        pl = prompt.split("\n")
        q["prompt"] = ({"ar": pl[0].strip(), "en": pl[1].strip()} if len(pl) == 2 and _ARABIC.search(pl[0]) and not _ARABIC.search(pl[1])
                       else _g_bi(re.sub(r"\s*\n\s*", " ", prompt)))
        if key is not None:
            q["answer"] = key
        ids = [o["id"] for o in q["options"]]
        if key is None:
            problems.append(f"{qid}: no answer found")
        elif opt is not None and key not in ids:
            problems.append(f"{qid}: key {key} is not one of its options")
        if len(set(ids)) != len(ids):
            problems.append(f"{qid}: option id repeated")
        if not q["prompt"]["ar"] or not q["prompt"]["en"]:
            problems.append(f"{qid}: the prompt is missing its Arabic or English text")
        # A run of Arabic words in the English prompt means a metadata or Arabic segment was read into it.
        elif re.search(r"(?:[؀-ۿ]+\s+){2}[؀-ۿ]+", q["prompt"]["en"]):
            problems.append(f"{qid}: the English prompt holds Arabic text")
        for o in q["options"]:
            if not o["text"]["ar"]:
                problems.append(f"{qid}: option {o['id']} has no Arabic text")
                break
        questions.append(q)
    pass_mark = total = declared = None
    # The pass mark may be stated before the questions or in the closing note after them (`النجاح 4 من 5`).
    for t in header + footer:
        m = re.search(r"(?:النجاح|نجاح|pass(?:es)?|threshold)\D{0,12}?([\d٠-٩]+)\s*(?:/|من|of|out of)\s*([\d٠-٩]+)|([\d٠-٩]+)\s*/\s*([\d٠-٩]+)\s*(?:passes|للنجاح|نجاح|meets|(?:proposed\s+)?mastery)", t, re.I)
        if pass_mark is None and m:
            pass_mark = int((m.group(1) or m.group(3)).translate(DIGITS))
            total = int((m.group(2) or m.group(4)).translate(DIGITS))
        m = re.search(r"\b(\d+)\s*×\s*1\b|\b(\d+)\s+(?:single[- ]choice\s+)?questions\b", t)
        if declared is None and m:
            declared = int(m.group(1) or m.group(2))
    # A written alternative replaces its item in an attempt: the quiz counts the main items only.
    every = questions
    alternatives = {}
    for q in every:
        if "alternativeFor" not in q:
            continue
        if q["alternativeFor"] not in [x["id"] for x in every]:
            problems.append(f"{q['id']}: an alternative of {q['alternativeFor']}, which the quiz does not have")
        alternatives[q["alternativeFor"]] = q["id"]
    questions = [q for q in every if "alternativeFor" not in q]
    n = len(questions)
    if pass_mark is None:
        problems.append("pass mark not found in the quiz header")
    elif total != n or pass_mark < 1 or pass_mark > n:
        problems.append(f"the pass mark {pass_mark}/{total} does not agree with the {n} questions read")
    if declared is not None and declared != n:
        problems.append(f"the quiz header declares {declared} questions but {n} were read")
    if aggregate is not None and aggregate != [str(q.get("answer", "")) for q in questions]:
        problems.append("the summary key does not agree with the keys of the questions")
    problems += _g_sorted_dups([q["id"] for q in every], "question id appears more than once")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": [q["id"] for q in questions], "questionCount": n}
    if alternatives:
        quiz["alternatives"] = dict(sorted(alternatives.items()))
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    return quiz, every, problems


_G_FRONT = r"(?:وجه\s*/\s*Front|الوجه|وجه|الأمام|أمام|Front|س)\s*:"
_G_BACK = r"(?:ظهر\s*/\s*Back|الظهر|ظهر|الخلف|خلف|Back|ج)\s*:"


def _g_side_labels(side):
    """`ما …؟ Front: …?`: an English side label inside one side marks where the English starts."""
    if " / " in side:
        return side
    return re.sub(r"\s+(?:Front|Back)\s*:\s*", " / ", side, count=1)


def _g_card_evidence(back, lesson_id, evidence):
    """Evidence ids closing the back (`… clause. E01,E05.`) when the card has none: (back, evidence)."""
    m = re.match(r"^(.*?)[\s.]*\s(E\d{2}(?:\s*[,،]\s*E\d{2})*)\s*\.?\s*$", back, re.S)
    if evidence or not m:
        return back, evidence
    return m.group(1), [f"{lesson_id}-{e}" for e in re.findall(r"E\d{2}", m.group(2))]


def generic_flashcards(lines, lesson_id):
    """([cards], [problems]) or None when the document has no R##/F## record."""
    L = re.escape(lesson_id)
    head = re.compile(rf"^(?:{L}-)?([RF])(\d{{2}})(?![0-9])(.*)$")
    end = re.compile(rf"^(?:(?:{L}-)?(?:[QIA]\d{{2}}(?![0-9])|QUIZ\b)|FLASHCARDS\b|All short IDs\b|review_status\b|(?:جدول المراجعة|المراجعة|مراجعة|مواعيد المراجعة|جدولة|الإجمالي|معرف كامل|Review schedule|Review after|Review according|Total)\b)")
    blocks, cur = [], -1
    for style, raw in lines:
        t = raw.strip()
        if not t or style == "TITLE":
            continue
        m = head.match(t)
        if m:
            blocks.append({"letter": m.group(1), "num": m.group(2), "text": m.group(3)})
            cur = len(blocks) - 1
            continue
        if cur < 0:
            continue
        if end.match(t):
            cur = -1
            continue
        blocks[cur]["text"] += "\n" + t
    if not blocks:
        return None
    cards, problems = [], []
    for b in blocks:
        cid = f"{lesson_id}-{b['letter']}{b['num']}"
        flat = re.sub(r"\s*\n\s*", " ", b["text"]).strip()
        # Forms written on the record's own line read that line only; a note on the lines after it is not the card.
        first = b["text"].split("\n")[0].strip()
        sides = qa = None
        m = re.match(rf"^(.*?){_G_FRONT}\s*(.*?)\s*{_G_BACK}\s*(.*)$", flat, re.S)
        if m:
            sides = [m.group(1), m.group(2), m.group(3)]
        if sides is None and "|" in flat:
            segments = [s.strip() for s in flat.split("|")]
            bi = [i for i, s in enumerate(segments) if " / " in s]
            if len(bi) >= 2:
                f, k = bi[-2], bi[-1]
                if k == f + 1 and k == len(segments) - 1:
                    sides = [" | ".join(segments[:f]), segments[f], segments[k]]
        m = re.match(r"^(.*?)(?:^|\s)(?:ظهر\s*/\s*Back|الظهر|ظهر|الخلف|خلف|Back)\s*:\s*(.*)$", first, re.S) if sides is None else None
        if m:
            # Only the back is labelled: the front is what follows the metadata.
            qa = (_g_meta(m.group(1), lesson_id, False), m.group(2))
        elif sides is None and re.search(r"[؟?]\s*[/|]\s*[^?]*\?\s*(?:[—–-]\s*)?\S", first):
            # `front؟ / front? back / back`, with or without a dash before the back.
            meta = _g_meta(first, lesson_id, False)
            m = re.match(r"^(.+?[؟?]\s*[/|]\s*[^?؟]*?\?)\s*(?:[—–-]\s*)?(\S.*)$", meta["rest"], re.S)
            if m:
                meta["rest"] = m.group(1)
                qa = (meta, m.group(2))
        elif sides is None and re.search(r"؟\s+[A-Za-z“\"‘'][^?؟]*\?\s+\S", first):
            # `front؟ front? back`: no label and no slash; the question marks close the two fronts.
            meta = _g_meta(first, lesson_id, False)
            m = re.match(r"^(.+?؟)\s+([A-Za-z“\"‘'][^?؟]*\?)\s+(\S.*)$", meta["rest"], re.S)
            if m:
                meta["rest"] = m.group(1) + " / " + m.group(2)
                qa = (meta, m.group(3))
        if qa is not None:
            meta = qa[0]
            back, evidence = _g_card_evidence(qa[1], lesson_id, meta["evidence"])
            card = {"id": cid, "front": _g_bi(_g_side_labels(meta["rest"])), "back": _g_side(re.sub(r"[\s.]+$", "", _g_side_labels(back))), "evidence": evidence}
            meta["rest"] = ""
        elif sides is None:
            problems.append(f"{cid}: front and back not found")
            continue
        else:
            meta = _g_meta(sides[0], lesson_id, False)
            back, evidence = _g_card_evidence(sides[2], lesson_id, meta["evidence"])
            card = {"id": cid, "front": _g_bi(_g_side_labels(sides[1])), "back": _g_bi(re.sub(r"[\s.]+$", "", _g_side_labels(back))), "evidence": evidence}
        if meta["objective"] is not None:
            card["objective"] = meta["objective"]
        kind = meta["skill"] if meta["skill"] is not None else (_g_bi(meta["rest"].rstrip(".")) if meta["rest"] else None)
        if kind is not None:
            card["kind"] = kind
        ok = True
        for side in ("front", "back"):
            for lang in ("ar", "en"):
                if not card[side][lang]:
                    ok = False
                    problems.append(f"{cid}: missing {side} {lang}")
        if ok:
            cards.append(card)
    return cards, problems + _g_sorted_dups([c["id"] for c in cards], "card id appears more than once")


def generic_article_title(lines, lesson_id):
    """The title written beside the lesson id on the first line, when no line has the Title style."""
    for _, raw in lines:
        t = raw.strip()
        if not t:
            continue
        if lesson_id not in t or len(t) > 200:
            return None
        title = re.sub(r"\s*[—–|:-]?\s*" + re.escape(lesson_id) + r"\s*[—–|:-]?\s*", " ", t).strip()
        return title or None
    return None


# ---------- Quiz ----------

def _local_text(rest):
    """Option or answer text: 'ar | en' (true/false options use 'ar / en')."""
    sep = " | " if " | " in rest else (" / " if " / " in rest else None)
    if sep is None:
        return {"ar": rest.strip(), "en": ""}
    ar, en = rest.split(sep, 1)
    return {"ar": ar.strip(), "en": en.strip()}


CARD_HEAD = re.compile(r"^(" + ID + r"-[RF]\d{2})\b\s*(?:•\s*(O\d+))?\s*(?:•\s*(E\d+(?:\s*[,،]\s*E\d+)*))?\s*$")
SCHEDULE = re.compile(r"^(?:مراجعة|راجع|Review|Recall)\b.*\d")
QA_PREFIX = re.compile(r"^(?:س|ج|Q|A)\s*:\s*")


def _split_bilingual(text):
    """{'ar','en'} when the line has exactly one ' / ' (Arabic left, English right); else None."""
    parts = text.split(" / ")
    if len(parts) == 2 and parts[0].strip() and parts[1].strip():
        return {"ar": parts[0].strip(), "en": parts[1].strip()}
    return None


def parse_flashcards_labeled(lines, lesson_id):
    """Layouts B/C: `<L>-R01 | O1 | kind` or `R01 • OBJ1 • kind`, then labelled sides
    (`وجه:`/`Front:`/`ظهر:`/`Back:` or `أمام:`/`خلف:` with both languages on one line) and evidence codes."""
    head_re = re.compile(rf"^(?:{re.escape(lesson_id)}-)?(R\d{{2}})\s*[|•]\s*(O(?:BJ)?\d+(?:\s*/\s*O(?:BJ)?\d+)*)\s*[|•]\s*(.*)$")
    cards, problems, cur = [], [], None
    for style, text in lines:
        text = text.strip()
        head = head_re.match(text)
        if head:
            cur = {"id": f"{lesson_id}-{head.group(1)}", "objective": head.group(2), "kind": split_bilingual(re.sub(r"\s*/\s*", " | ", head.group(3), count=1)) and
                   dict(zip(("ar", "en"), split_bilingual(re.sub(r"\s*/\s*", " | ", head.group(3), count=1)))), "side": {}, "evidence": []}
            cards.append(cur)
            continue
        if cur is None:
            continue
        if re.search(r"مراجعة بعد|^Review after", text):
            cur = None
            continue
        explicit = re.fullmatch(r"(وجه|أمام|ظهر|خلف)\s*:\s*(.*?)\s+/\s+(Front|Back)\s*:\s*(.+)", text)
        if explicit:
            side = "front" if explicit[1] in ("وجه", "أمام") else "back"
            if (side == "front") != (explicit[3] == "Front"):
                problems.append(f"{cur['id']}: conflicting side labels")
                continue
            if side in cur["side"]:
                problems.append(f"{cur['id']}: duplicate {side}")
            en = explicit[4].strip()
            if side == "back":
                loc = re.search(r"\s+(E\d{2}(?:\s*[–-]\s*E?\d{2})?(?:\s*[/،,]\s*E\d{2}(?:\s*[–-]\s*E?\d{2})?)*)(?=\s|[؛;,.]|$)(.*)$", en)
                if loc:
                    found = []
                    for first, last in re.findall(r"E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?", loc[1]):
                        a, b = int(first), int(last or first)
                        if a > b:
                            problems.append(f"{cur['id']}: reversed evidence range")
                        found.extend(f"{lesson_id}-E{n:02d}" for n in range(a, b + 1))
                    cur["evidence"] = list(dict.fromkeys(found))
                    cur["locator"] = en[loc.start():].strip()
                    en = en[:loc.start()].strip()
            cur["side"][side] = {"ar": explicit[2].strip(), "en": en}
            cur["last"] = side
            continue
        m = re.match(r"^(وجه|أمام|Front|ظهر|خلف|Back)\s*:\s*(.*)$", text)
        if m:
            side = "front" if m.group(1) in ("وجه", "أمام", "Front") else "back"
            entry = cur["side"].setdefault(side, {"ar": "", "en": ""})
            lang = "en" if m.group(1) in ("Front", "Back") else "ar"
            body = m.group(2)
            if lang == "ar":
                ar, en = split_mixed(body)
                entry["ar"], entry["en"] = ar, entry["en"] or en
            else:
                entry["en"] = body
            cur["last"] = side
            continue
        ev = re.match(r"^((?:E\d{2}|S\d{2})(?:\s*[/،,]\s*(?:E\d{2}|S\d{2}))*)\b", text)
        if ev and cur.get("last") == "back":
            cur["evidence"] = [f"{lesson_id}-{e}" for e in re.findall(r"E\d{2}", ev.group(1))]
    out = []
    for c in cards:
        trail = c["side"].get("back", {}).get("en", "")
        m = re.search(r"\s+((?:[ES]\d{2}/?)+)\.?$", trail)
        if m:  # evidence codes written at the end of the back line (Advanced)
            c["evidence"] = [f"{lesson_id}-{e}" for e in re.findall(r"E\d{2}", m.group(1))]
            c["side"]["back"]["en"] = trail[:m.start()].rstrip()
        for side in ("front", "back"):
            v = c["side"].get(side)
            if not v or not v["ar"] or not v["en"]:
                problems.append(f"{c['id']}: {side} is missing its Arabic or English text; card not written")
                break
        else:
            body = {"id": c["id"], "objective": c["objective"], "front": c["side"]["front"], "back": c["side"]["back"]}
            if c["kind"]:
                body["kind"] = c["kind"]
            if c["evidence"]:
                body["evidence"] = c["evidence"]
            if "locator" in c:
                body["locator"] = c["locator"]
            out.append(body)
    ids = [c["id"] for c in cards]
    for dup in sorted({i for i in ids if ids.count(i) > 1}):
        problems.append(f"{dup}: card id appears more than once")
    return out, problems


FRONT_LABELS = ("الوجه", "وجه", "الأمام", "أمام", "Front", "س", "Q")
SIDE_LABEL = re.compile(r"^(الوجه|وجه|الأمام|أمام|Front|الظهر|ظهر|الخلف|خلف|Back|س|ج|Q|A)\s*:\s*(.*)$")
SKILL_LABEL = re.compile(r"^(?:المهارة|مهارة|Skill)\s*:\s*(.*)$")


def parse_flashcards_headed(lines, lesson_id):
    """Layout D: `<L>-R01 • عنوان | Title`, then `الوجه: ar | en`, `الظهر: ar | en` and
    `المهارة: ar / en. الدليل <L>-E03.` (س/ج, Q/A, Front/Back accepted). `F##` is read as an alias of `R##`:
    the same number is written once. Text is copied as written; a line that fits no label is reported."""
    L = re.escape(lesson_id)
    head_re = re.compile(rf"^({L}-([RF])(\d{{2}}))\s*•\s*(.+)$")
    cards, problems, cur = [], [], None
    for style, text in lines:
        text = text.strip()
        h = head_re.match(text)
        if h:
            cur = {"id": h.group(1), "num": h.group(3), "title": _local_text(h.group(4)), "side": {}, "evidence": [], "skill": None}
            cards.append(cur)
            continue
        if style.startswith("HEADING"):
            cur = None  # a heading without a card id (the review schedule) ends the cards
            continue
        if re.match(r"^(?:مواعيد المراجعة|جدول المراجعة|المواعيد المقترحة|Review schedule)\s*:", text):
            cur = None  # the closing review-schedule note belongs to the deck, not to the last card
            continue
        if cur is None or style == "TITLE":
            continue
        if len(cur["side"]) == 2 and text.startswith("اعرض السؤال قبل الجواب"):
            cur = None
            continue
        m = SIDE_LABEL.match(text)
        if m:
            side_text = m.group(2)
            tail = re.search(rf"\s*•\s*({L}-E\d{{2}}(?:\s*[،,]\s*{L}-E\d{{2}})*)\.?\s*$", side_text)
            if tail:
                for e in re.findall(rf"{L}-E\d{{2}}", tail.group(1)):
                    if e not in cur["evidence"]:
                        cur["evidence"].append(e)
                side_text = side_text[:tail.start()]
            cur["side"]["front" if m.group(1) in FRONT_LABELS else "back"] = _local_text(side_text)
            continue
        m = SKILL_LABEL.match(text)
        if m:
            cur["evidence"] = re.findall(rf"{L}-E\d{{2}}", m.group(1))
            body = re.split(rf"\s+(?:الدليلان|الأدلة|الدليل|Evidence)\s*:?\s+(?={L}-E)", m.group(1), maxsplit=1)[0]
            cur["skill"] = _local_text(body)
            continue
        if len(cur["side"]) < 2:
            side_text = text
            evidence = []
            tail = re.search(rf"\s*•\s*({L}-E\d{{2}}(?:\s*[،,]\s*{L}-E\d{{2}})*)\.?\s*$", side_text)
            if tail:
                evidence = re.findall(rf"{L}-E\d{{2}}", tail.group(1))
                side_text = side_text[:tail.start()]
            side = _local_text(side_text)
            if side["ar"] and side["en"] and re.search(r"[\u0600-\u06ff]", side["ar"]) and re.search(r"[A-Za-z]", side["en"]):
                cur["side"]["back" if "front" in cur["side"] else "front"] = side
                for e in evidence:
                    if e not in cur["evidence"]:
                        cur["evidence"].append(e)
                continue
        problems.append(f"{cur['id']}: line not placed: {text[:80]}")
    out, seen = [], {}
    for c in cards:
        if c["num"] in seen:
            problems.append(f"{c['id']}: same card number as {seen[c['num']]}; written once")
            continue
        seen[c["num"]] = c["id"]
        bad = False
        for side in ("front", "back"):
            v = c["side"].get(side)
            if not v or not v["ar"] or not v["en"]:
                problems.append(f"{c['id']}: {side} is missing its Arabic or English text; card not written")
                bad = True
                break
        if bad:
            continue
        body = {"id": c["id"], "title": c["title"], "front": c["side"]["front"], "back": c["side"]["back"]}
        if c["skill"] is not None:
            body["skill"] = c["skill"]
        if c["evidence"]:
            body["evidence"] = c["evidence"]
        out.append(body)
    return out, problems


def _parse_flashcards_language_labels(lines, lesson_id):
    """Four explicitly labelled sides, independent of order."""
    if not any(re.match(r"^(?:Front|Back)\s+(?:AR|EN)\s*:", t.strip(), re.I) for _, t in lines):
        return None
    L = re.escape(lesson_id)
    cards, problems, cur = {}, [], None
    for _, raw in lines:
        text = raw.strip()
        if not text:
            continue
        m = re.match(rf"^({L}-[RF]\d{{2}})\s*\|\s*((?:O\d+)(?:\s*/\s*O\d+)*)\s*\|\s*(.+)$", text)
        if m:
            cur = m[1]
            if cur in cards:
                problems.append(f"{cur}: duplicate card id")
                continue
            cards[cur] = {"id": cur, "objective": m[2], "kind": _local_text(m[3]), "front": {}, "back": {}, "evidence": []}
            continue
        if cur is None:
            continue
        if re.match(r"^(?:جدول المراجعة|المراجعة بعد|مراجعة بعد|Review schedule|Review after)", text, re.I):
            cur = None
            continue
        m = re.match(r"^(Front|Back)\s+(AR|EN)\s*:\s*(.+)$", text, re.I)
        if m:
            side, lang = m[1].lower(), m[2].lower()
            if lang in cards[cur][side]:
                problems.append(f"{cur}: duplicate {side} {lang}")
            cards[cur][side][lang] = m[3]
            continue
        if re.match(r"^(?:Evidence\s*:?\s+|Evidence:\s*)?E\d{2}\b", text, re.I):
            def expand(r):
                first, last = int(r[1]), int(r[2])
                return "/".join(f"E{n:02}" for n in range(first, last + 1)) if first <= last else r[0]
            expanded = re.sub(r"\bE(\d{2})\s*[–—-]\s*E(\d{2})\b", expand, text)
            if re.search(r"\bE\d{2}\s*[–—-]\s*E\d{2}\b", expanded):
                problems.append(f"{cur}: invalid evidence range")
            refs = [f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", expanded)]
            cards[cur]["evidence"] = list(dict.fromkeys(cards[cur]["evidence"] + refs))
            cards[cur]["locator"] = text
            continue
        problems.append(f"{cur}: line not placed: {text[:80]}")
    out = []
    for card in cards.values():
        ok = True
        for side in ("front", "back"):
            for lang in ("ar", "en"):
                if not card[side].get(lang):
                    problems.append(f"{card['id']}: missing {side} {lang}")
                    ok = False
        if ok:
            out.append(card)
    return out, problems


def _parse_flashcards_inline_sides(lines, lesson_id):
    """Four inline side labels with either a one-line or two-line card header."""
    if not any(re.search(r"وجه:\s*.+\s+ظهر:\s*.+\s+Front:\s*.+\s+Back:", t) for _, t in lines):
        return None
    head = re.compile(rf"^({re.escape(lesson_id)}-[RF]\d{{2}})\s*\|\s*((?:O\d+)(?:/O\d+)*)(?:\s*\|\s*(.*)|\s*:\s*(.*))$")
    out, problems, seen = [], [], set()
    cur = None
    for _, raw in lines:
        t = raw.strip()
        if not t:
            continue
        m = head.match(t)
        if m:
            cur = {"id": m[1], "objective": m[2], "sourceText": [t]}
            if cur["id"] in seen:
                problems.append(f"{cur['id']}: duplicate card id")
            seen.add(cur["id"])
            t = (m[4] or m[3] or "").strip()
            if not t.startswith("وجه:"):
                continue
        elif cur is not None:
            cur["sourceText"].append(t)
        else:
            continue
        m = re.match(r"^وجه:\s*(.+?)\s+ظهر:\s*(.+?)\s+Front:\s*(.+?)\s+Back:\s*(.+?)\s+(E\d{2}(?:\s*[/،,]\s*E\d{2})*)\.?$", t)
        if not m:
            problems.append(f"{cur['id']}: inline sides or evidence missing")
            cur = None
            continue
        cur["front"] = {"ar": m[1].strip(), "en": m[3].strip()}
        cur["back"] = {"ar": m[2].strip(), "en": m[4].strip()}
        cur["evidence"] = list(dict.fromkeys(f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", m[5])))
        out.append(cur)
        cur = None
    return out, problems


def _parse_flashcards_combined_back(lines, lesson_id):
    """Separate front labels, combined bilingual back, explicit source locator."""
    if not any(re.match(r"^ظهر\s*/\s*Back:", t.strip()) for _, t in lines):
        return None
    cards, problems, cur = {}, [], None
    for _, raw in lines:
        t = raw.strip()
        if not t:
            continue
        m = re.match(rf"^({re.escape(lesson_id)}-R\d{{2}})\s*\|\s*((?:O\d+)(?:/O\d+)*)\s*\|\s*(.+)$", t)
        if m:
            cur = m[1]
            if cur in cards:
                problems.append(f"{cur}: duplicate card id")
                continue
            cards[cur] = {"id": cur, "objective": m[2], "kind": _local_text(m[3]), "front": {}, "back": {}, "evidence": [], "sourceText": [t]}
            continue
        if cur is None:
            continue
        c = cards[cur]
        c["sourceText"].append(t)
        m = re.match(r"^(وجه|Front):\s*(.+)$", t)
        back = re.match(r"^ظهر\s*/\s*Back:\s*(.+?)\s+/\s+(.+)$", t)
        if m:
            lang = "ar" if m[1] == "وجه" else "en"
            if lang in c["front"]:
                problems.append(f"{cur}: duplicate front {lang}")
            c["front"][lang] = m[2]
        elif back:
            if c["back"]:
                problems.append(f"{cur}: duplicate back")
            c["back"] = {"ar": back[1].strip(), "en": back[2].strip()}
        elif re.match(r"^المصدر\s*/\s*evidence:", t, re.I):
            if "locator" in c:
                problems.append(f"{cur}: duplicate source locator")
            c["locator"] = t
            c["evidence"] = list(dict.fromkeys(f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", t)))
        elif re.match(r"^(?:لا تقويم طبي|كل بطاقة تختبر|لا تُفعّل|لا تفعيل قبل (?:الإقرار|المراجعة)|R\d{2}(?:[/–-]R\d{2})*\s+(?:معلق|بعد إقرار).*لا تفعيل قبل)", t) and c["evidence"]:
            cur = None
        else:
            problems.append(f"{cur}: line not placed: {t[:80]}")
    out = []
    for c in cards.values():
        ok = True
        for side in ("front", "back"):
            for lang in ("ar", "en"):
                if not c[side].get(lang):
                    problems.append(f"{c['id']}: missing {side} {lang}")
                    ok = False
        if not c["evidence"]:
            problems.append(f"{c['id']}: evidence locator missing")
            ok = False
        if ok:
            out.append(c)
    return out, problems


def _parse_flashcards_one_paragraph(lines, lesson_id):
    """Single-paragraph bilingual cards: only split explicit or unambiguous boundaries."""
    L = re.escape(lesson_id)
    pipe = re.compile(rf"^(?:(R\d{{2}})\s+)?({L}-R\d{{2}})\s*\|\s*(O\d+(?:/O\d+)*)\s*\|\s*(?:(?!E\d{{2}})([^|]+?)\s*\|\s*)?(E\d{{2}}(?:[/،,]E\d{{2}})*)\s*\|\s*(.+)$")
    label = re.compile(r"^(R\d{2})\s+(O\d+(?:/O\d+)*)\s+([^:]+):\s*(.+?)\s+ظهر\s*/\s*Back:\s*(.+?)\s+(E\d{2}(?:[/،,]E\d{2})*)(.*)$")

    def pair(s):
        parts = [p.strip() for p in s.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    out, problems, seen = [], [], set()
    detected = False
    for _, raw in lines:
        t = raw.strip().strip("\ufeff").strip()
        m, lab = pipe.match(t), label.match(t)
        front = back = None
        if m:
            if m[6].count(" / ") < 2:
                continue
            detected = True
            ident = m[2]
            if m[1] and not ident.endswith("-" + m[1]):
                problems.append(f"{ident}: mismatched short id")
            card = {"id": ident, "objective": m[3], "sourceText": [t]}
            if m[4]:
                card["kind"] = {"ar": m[4].strip(), "en": ""}
            refs = m[5]
            s = re.match(r"^(.+?) / (.+?\?)\s+([\u0600-\u06ff].+?) / (.+)$", m[6])
            if s and m[6].count(" / ") == 2:
                front = {"ar": s[1].strip(), "en": s[2].strip()}
                back = {"ar": s[3].strip(), "en": s[4].strip()}
        elif lab:
            detected = True
            ident = f"{lesson_id}-{lab[1]}"
            card = {"id": ident, "objective": lab[2], "kind": _local_text(lab[3]), "sourceText": [t],
                    "locator": (lab[6] + lab[7]).strip()}
            front, back, refs = pair(lab[4]), pair(lab[5]), lab[6]
        else:
            continue
        if ident in seen:
            problems.append(f"{ident}: duplicate card id")
        seen.add(ident)
        if not front or not back or not all(front.values()) or not all(back.values()):
            problems.append(f"{ident}: ambiguous inline card boundaries")
            continue
        card["front"], card["back"] = front, back
        card["evidence"] = list(dict.fromkeys(f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", refs)))
        out.append(card)
    return (out, problems) if detected else None


def _parse_flashcards_header_evidence(lines, lesson_id):
    """Explicit short/full card IDs and evidence in the header, with labelled sides."""
    head = re.compile(rf"^(R\d{{2}})\s*\|\s*({re.escape(lesson_id)}-R\d{{2}})\s*\|\s*(O\d+(?:/O\d+)*)\s*\|\s*([^|]+?)\s*\|\s*(E\d{{2}}(?:\s*[–-]\s*E?\d{{2}})?(?:\s*/\s*E\d{{2}}(?:\s*[–-]\s*E?\d{{2}})?)*)$")
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not any(head.match(t) for t in source):
        return None
    cards, problems, cur = [], [], None
    closed = False
    for t in source:
        h = head.match(t)
        if h:
            if closed:
                problems.append("card after review schedule")
            if not h[2].endswith("-" + h[1]):
                problems.append(h[2] + ": card header codes disagree")
            ev = []
            for first, last in re.findall(r"E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?", h[5]):
                a, b = int(first), int(last or first)
                if a > b:
                    problems.append(h[2] + ": reversed evidence range")
                ev.extend(f"{lesson_id}-E{n:02d}" for n in range(a, b + 1))
            cur = {"id": h[2], "objective": h[3], "kind": {"ar": h[4].strip(), "en": ""},
                   "evidence": list(dict.fromkeys(ev)), "locator": h[5]}
            cards.append(cur)
            continue
        if cur is None:
            continue
        ident = cur["id"]
        if re.match(r"^(?:سياق مشترك، المراجعة|المراجعة بعد|Review after)", t):
            closed = True
            continue
        m = re.fullmatch(r"(وجه|ظهر):\s*(.*?)\s+/\s+(?:(Front|Back):\s*)?(.+)", t)
        if not closed and m:
            side = "front" if m[1] == "وجه" else "back"
            if m[3] and m[3].lower() != side:
                problems.append(f"{ident}: conflicting side labels")
            if side in cur:
                problems.append(f"{ident}: duplicate {side}")
            cur[side] = {"ar": m[2].strip(), "en": m[4].strip()}
            continue
        problems.append(f"{ident}: unplaced card line")
    for c in cards:
        for side in ("front", "back"):
            if not c.get(side, {}).get("ar") or not c.get(side, {}).get("en"):
                problems.append(c["id"] + f": missing bilingual {side}")
        if not c["evidence"]:
            problems.append(c["id"] + ": missing evidence")
    ids = [c["id"] for c in cards]
    for dup in sorted({i for i in ids if ids.count(i) > 1}):
        problems.append(f"{dup}: card id appears more than once")
    return cards, problems


def _parse_quran_inline_cards(lines, lesson_id):
    """Read explicit short-card IDs, bilingual sides and source locators."""
    if not re.fullmatch(r"INT-QUR-\d{2}", lesson_id):
        return None
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source or not source[0].startswith(lesson_id + " |"):
        return None
    refs_pattern = r"E\d{2}(?:\s*[–-]\s*E?\d{2})?(?:\s*[,/،]\s*E\d{2}(?:\s*[–-]\s*E?\d{2})?)*"
    labelled = re.compile(rf"^(R\d{{2}})\s+(O\d+(?:/O\d+)*):\s*(.+?)\s+ظهر:\s*(.+?)\s+({refs_pattern})\.(.*)$")
    piped = re.compile(rf"^(R\d{{2}})\s+(O\d+(?:/O\d+)*)\s+({refs_pattern})\s*\|\s*([^|]+)\|\s*([^|]+)$")
    if not any(labelled.fullmatch(t) or piped.fullmatch(t) for t in source[1:]):
        return None
    out, problems, seen = [], [], set()
    schedule = None
    for t in source[1:]:
        a, b = labelled.fullmatch(t), piped.fullmatch(t)
        if not a and not b:
            if re.match(r"^(?:المراجعة بعد|مراجعة أيام|مراجعة\s+\d|Review days)", t) and schedule is None:
                schedule = t
            else:
                problems.append("unplaced Quran card line: " + t[:80])
            continue
        ident = lesson_id + "-" + (a or b)[1]
        if ident in seen or schedule is not None:
            problems.append(ident + ": duplicate or late card")
        seen.add(ident)
        front, back, locator = (a[3], a[4], a[5] + "." + a[6]) if a else (b[4], b[5], b[3])
        refs = a[5] if a else b[3]
        def pair(s):
            p = [v.strip() for v in s.split(" / ")]
            return {"ar": p[0], "en": p[1]} if len(p) == 2 and all(p) else None
        fp, bp = pair(front), pair(back)
        if fp is None or bp is None:
            problems.append(ident + ": ambiguous bilingual card sides")
            continue
        evidence = []
        for first, last in re.findall(r"E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?", refs):
            lo, hi = int(first), int(last or first)
            if lo > hi:
                problems.append(ident + ": reversed evidence range")
            evidence.extend(f"{lesson_id}-E{n:02d}" for n in range(lo, hi + 1))
        if not evidence:
            problems.append(ident + ": missing evidence")
        out.append({"id": ident, "objective": (a or b)[2], "front": fp, "back": bp,
                    "locator": locator.strip(), "evidence": list(dict.fromkeys(evidence)), "sourceText": [t]})
    if schedule is None:
        problems.append("missing Quran card review schedule")
    else:
        for card in out:
            card["sourceText"].append(schedule)
    return out, problems


def parse_flashcards(lines, lesson_id):
    """The layout readers first; when they report a problem, the generic block reader is used if it reads every
    card with no problem and more cards than they did."""
    out, problems = _parse_flashcards_layouts(lines, lesson_id)
    if not problems:
        return out, problems
    generic = generic_flashcards(lines, lesson_id)
    # A complete generic reading is used when the layout readers wrote no card, or fewer cards than it reads.
    if generic is not None and generic[0] and not generic[1] and len(generic[0]) > len(out):
        return generic
    return out, problems


def _parse_flashcards_layouts(lines, lesson_id):
    """([flashcard bodies], [problems]). Every card id the document declares must come out as a card:
    a missing one, or a document with no card at all, is a problem (never a silent success)."""
    L = re.escape(lesson_id)
    labelled = _parse_quran_inline_cards(lines, lesson_id)
    if labelled is None:
        labelled = _parse_flashcards_header_evidence(lines, lesson_id)
    if labelled is None:
        labelled = _parse_flashcards_one_paragraph(lines, lesson_id)
    if labelled is None:
        labelled = _parse_flashcards_combined_back(lines, lesson_id)
    if labelled is None:
        labelled = _parse_flashcards_language_labels(lines, lesson_id)
    if labelled is None:
        labelled = _parse_flashcards_inline_sides(lines, lesson_id)
    if labelled is not None:
        out, problems = labelled
    elif any(re.match(rf"^{L}-[RF]\d{{2}}\s*•\s*(?![OE]\d)\S", t.strip()) for _, t in lines):
        out, problems = parse_flashcards_headed(lines, lesson_id)
    else:
        out, problems = _parse_flashcards_basic(lines, lesson_id)
    got = {c["id"][-2:] for c in out}
    declared = []
    for _, t in lines:
        m = re.match(rf"^(?:{L}-)?([RF])(\d{{2}})(?![0-9])", t.strip())
        if m and m.group(2) not in declared:
            declared.append(m.group(2))
    for num in declared:
        if num not in got and not any(re.match(rf"^{L}-[RF]{num}:", p) for p in problems):
            problems.append(f"{lesson_id}-R{num}: declared in the document but no card was written")
    if not out:
        problems.append("no review cards were read from this document")
    return out, problems


def _parse_flashcards_basic(lines, lesson_id):
    """([flashcard bodies], [problems]). A card is a header line (id, objective, evidence)
    followed by a front line and a back line, with or without the 's:'/'j:' markers.
    Text is copied verbatim; a line that does not split cleanly into Arabic / English is
    kept whole in 'raw' and reported, never guessed."""
    if any(re.match(rf"^(?:{re.escape(lesson_id)}-)?R\d{{2}}\s*[|•]\s*O(?:BJ)?\d+\s*[|•]\s*(?=\S)(?!E\d+\s*(?:[,،]|$))", t.strip()) for _, t in lines):
        return parse_flashcards_labeled(lines, lesson_id)
    cards, problems = [], []
    cur = None
    for style, text in lines:
        text = text.strip()
        head = CARD_HEAD.match(text)
        if head:
            card_id = head.group(1)
            if not card_id.startswith(lesson_id + "-"):
                problems.append(f"{card_id}: card id does not belong to {lesson_id}")
            cur = {"id": card_id, "lines": []}
            if head.group(2):
                cur["objective"] = head.group(2)
            if head.group(3):
                cur["evidence"] = [e.strip() for e in re.split(r"[,،]", head.group(3))]
            cards.append(cur)
        elif cur is not None and style != "TITLE":
            if SCHEDULE.match(text) and len(cur["lines"]) >= 2:
                cur = None  # the closing review-interval note is not card content
            else:
                cur["lines"].append(text)
    out = []
    for card in cards:
        body_lines = [QA_PREFIX.sub("", l, count=1) for l in card["lines"]]
        if len(body_lines) != 2:
            problems.append(f"{card['id']}: expected a front and a back line, found {len(body_lines)}; card not written")
            continue
        body = {"id": card["id"]}
        for key in ("objective", "evidence"):
            if key in card:
                body[key] = card[key]
        for field, text in zip(("front", "back"), body_lines):
            split = _split_bilingual(text)
            if not split and field == "back" and len(text.split(" / ")) == 3:
                pair = re.match(r"^(.+?)\s+/\s+([^\u0600-\u06ff]+[.!?])\s+([\u0600-\u06ff].+?)\s+/\s+([^\u0600-\u06ff]+)$", text)
                if pair and re.search(r"[\u0600-\u06ff]", pair[1]):
                    split = {"ar": pair[1].strip() + " " + pair[3].strip(), "en": pair[2].strip() + " " + pair[4].strip()}
            if split:
                body[field] = split
            else:
                body[field] = {"raw": text}
                problems.append(f"{card['id']}: {field} did not split into one Arabic and one English part; kept whole")
        out.append(body)
    ids = [c["id"] for c in cards]  # every header counts, even a card that was not written
    for dup in sorted({i for i in ids if ids.count(i) > 1}):
        problems.append(f"{dup}: card id appears more than once")
    return out, problems


OPT_WORD = re.compile(r"^([A-Z][A-Z0-9_]+)\s+—\s+(.+?)\s+—\s+(.+)$")
KEY_WORD = re.compile(r"^المفتاح\s*/\s*key:\s*([A-Z][A-Z0-9_]+)\.?\s*(.*)$")
RETRY_WORD = re.compile(r"^عند الخطأ\s*/\s*retry:\s*(.*)$")
LOCATOR_WORD = re.compile(r"^الدليل والموضع\s*/\s*source locator:\s*(.*)$")
PASS_SLASH = re.compile(r"(?:نجاح|threshold)\D{0,12}([\d٠-٩]+)\s*/\s*([\d٠-٩]+)")
PASS_MIN = re.compile(r"([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*تحقق")
OPT_SHORT = re.compile(r"^([a-z][a-z0-9_]*)\s+•\s+(.+)$")
KEY_SHORT = re.compile(r"^المفتاح\s+([a-z][a-z0-9_]*)\.\s*(.*)$")


def parse_quiz_words(lines, lesson_id):
    """Layout B (Intermediate/Advanced): `ID-Qnn | O1 | kind • skill`, options `CODE — ar — en`,
    `المفتاح / key: CODE. ar. en`, `عند الخطأ / retry:`, `الدليل والموضع / source locator:`.
    Option ids are the words as written; they are never renamed."""
    questions, problems, cur = [], [], None
    pass_mark = total = None
    head_re = re.compile(rf"^(?:{re.escape(lesson_id)}-)?(Q\d{{2}})\s*[|•]\s*(O(?:BJ)?\d+)\s*[|•]\s*(.*)$")
    for style, text in lines:
        m = PASS_SLASH.search(text) or PASS_MIN.search(text)
        if m and pass_mark is None and cur is None:
            pass_mark, total = int(m.group(1).translate(DIGITS)), int(m.group(2).translate(DIGITS))
        head = head_re.match(text)
        if head:
            parts = [p.strip() for p in head.group(3).split(" • ")]
            sources = []
            if parts and re.fullmatch(r"(?:[ES]\d{2}/?)+", parts[-1]):
                sources = parts.pop().split("/")
            cur = {"id": f"{lesson_id}-{head.group(1)}", "objective": head.group(2), "options": [], "feedback": {},
                   "sourceCodes": sources,
                   "evidence": [], "layout": "words", "type": "multiple_choice",
                   "skill": _local_text(" | ".join(parts)) if parts else {"ar": "", "en": ""}}
            questions.append(cur)
            continue
        if cur is None:
            continue
        opt, key = OPT_WORD.match(text), KEY_WORD.match(text) or KEY_SHORT.match(text)
        retry, loc = RETRY_WORD.match(text), LOCATOR_WORD.match(text)
        short = OPT_SHORT.match(text) if not opt and "answer" not in cur else None
        if short:
            ar, en = split_mixed(short.group(2))
            cur["options"].append({"id": short.group(1), "text": {"ar": ar, "en": en}})
        elif opt:
            cur["options"].append({"id": opt.group(1), "text": {"ar": opt.group(2).strip(), "en": opt.group(3).strip()}})
        elif key:
            cur["answer"] = key.group(1)
            ar, en = split_mixed(key.group(2))
            cur["feedback"]["correct"] = {"ar": ar, "en": en}
            if "عند الخطأ:" in ar:  # one-line form: correct and retry feedback in the same paragraph
                a1, a2 = ar.split("عند الخطأ:", 1)
                e1, _, e2 = en.partition("Recheck")
                lab = lambda v, pat: re.sub(pat, "", v.strip(), count=1).strip()  # noqa: E731
                cur["feedback"] = {"correct": {"ar": lab(a1, r"^صواب:\s*"), "en": lab(e1, r"^Correct:\s*")},
                                   "incorrect": {"ar": a2.strip(), "en": lab(e2, r"^:\s*") if e2 else ""}}
        elif retry:
            ar, en = split_mixed(retry.group(1))
            cur["feedback"]["incorrect"] = {"ar": ar, "en": en}
        elif loc:
            cur["evidence"] = [f"{lesson_id}-{e}" for e in re.findall(r"E\d{2}", loc.group(1))]
            cur["locator"] = loc.group(1).strip()
        elif "prompt" not in cur:
            ar, en = split_mixed(text)
            cur["prompt"] = {"ar": ar, "en": en}
        elif not cur["prompt"]["en"] and not cur["options"]:
            cur["prompt"]["en"] = text
    for q in questions:
        for needed in ("prompt", "answer"):
            if needed not in q:
                problems.append(f"{q['id']}: no {needed} found")
        if len(q["options"]) < 2:
            problems.append(f"{q['id']}: fewer than two options read")
        elif "answer" in q and q["answer"] not in [o["id"] for o in q["options"]]:
            problems.append(f"{q['id']}: key {q['answer']} is not one of its options")
    if total is not None and total != len(questions):
        problems.append(f"the quiz header declares {total} questions but {len(questions)} were read")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": [q["id"] for q in questions],
            "questionCount": len(questions)}
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    else:
        problems.append("pass mark not found in the quiz header")
    return quiz, questions, problems


def _parse_compact_quiz(lines, lesson_id):
    """Foundation compact letter/word option codes, explicit keys and pass marks."""
    L = re.escape(lesson_id)
    detected = any(
        (re.match(r"^المفتاح\s+[A-Z][A-Z0-9_]*\.\s*", t) or re.match(r"^[A-Z][A-Z0-9_]*\s+✓\s*", t))
        and not re.match(r"^المفتاح\s+(?:O\d{2}|T|F)\.", t) for _, t in lines)
    if not detected or any(re.match(rf"^{L}-Q\d{{2}}\s*•\s*(?:multiple_choice|true_false|scenario|matching|ordering|short_answer)\b", t) for _, t in lines):
        return None
    questions, problems = [], []
    pass_mark = total = None
    cur = None

    def refs(s):
        return list(dict.fromkeys(f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", s)))

    for style, raw in lines:
        text = raw.strip()
        if not text or style == "TITLE":
            continue
        m = re.search(r"(?:النجاح(?: المقترح)?\s*([\d٠-٩]+)\s*(?:/|من)\s*([\d٠-٩]+)|([\d٠-٩]+)\s*/\s*([\d٠-٩]+)\s*للنجاح)", text) if cur is None else None
        if m:
            pass_mark, total = int((m[1] or m[3]).translate(DIGITS)), int((m[2] or m[4]).translate(DIGITS))
            continue
        h = re.match(rf"^(?:{L}-)?(Q\d{{2}})\s*•\s*(.*)$", text)
        if h:
            parts = [s.strip() for s in h[2].split(" • ")]
            cur = {"id": f"{lesson_id}-{h[1]}", "type": "multiple_choice", "options": [], "feedback": {}, "evidence": refs(h[2])}
            if re.fullmatch(r"(?:OBJ|O)\d+", parts[0]):
                cur["objective"] = parts.pop(0)
                if parts and re.fullmatch(r"E\d{2}(?:\s*[,،/]\s*E\d{2})*", parts[-1]):
                    parts.pop()
            if parts:
                cur["skill"] = _local_text(parts.pop(0))
            if parts and parts[0] in ("سهل", "متوسط", "صعب"):
                cur["difficultyLabel"] = parts.pop(0)
            for part in parts:
                if re.fullmatch(r"الدرس(?:/المسار)?(?:/النهائي)?", part):
                    cur["eligibleFor"] = [{"الدرس": "lesson_quiz", "المسار": "course_exam", "النهائي": "final_exam"}[use] for use in part.split("/")]
            questions.append(cur)
            continue
        if cur is None:
            continue
        if re.match(r"^معرف(?:ات| كل)", text) and "answer" in cur:
            continue
        key = re.match(r"^المفتاح\s+([A-Z][A-Z0-9_]*)\.\s*(.*)$", text) or re.match(r"^([A-Z][A-Z0-9_]*)\s+✓\s*(.*)$", text)
        if key:
            if "answer" in cur:
                problems.append(f"{cur['id']}: repeated key")
            cur["answer"], body = key[1], key[2]
            tail = re.search(r"\s*•\s*(E\d{2}(?:\s*[,،/]\s*E\d{2})*)\.?$", body)
            if tail:
                cur["evidence"] = list(dict.fromkeys(cur["evidence"] + refs(tail[1])))
                body = body[:tail.start()]
            fb = _local_text(body)
            fb["en"] = re.sub(r"^(?:Key\s+)?" + re.escape(key[1]) + r"\.\s*", "", fb["en"])
            cur["feedback"]["correct"] = fb
            continue
        if "prompt" not in cur:
            cur["prompt"] = _local_text(text)
            continue
        opts = []
        one = re.match(r"^([A-Z][A-Z0-9_]*)\s*•\s*(.*)$", text)
        if one:
            opts.append({"id": one[1], "text": _local_text(one[2])})
        else:
            for part in re.split(r"\s+[•·]\s+", text):
                o = re.match(r"^([A-Z][A-Z0-9_]*)\s+(.+)$", part)
                if not o or " / " not in o[2]:
                    opts = []
                    break
                opts.append({"id": o[1], "text": _local_text(o[2])})
        if opts and "answer" not in cur:
            cur["options"].extend(opts)
        else:
            problems.append(f"{cur['id']}: unplaced line: {text[:80]}")
    for q in questions:
        ids = [o["id"] for o in q["options"]]
        if len(ids) < 2 or len(set(ids)) != len(ids):
            problems.append(f"{q['id']}: missing or duplicate options")
        if q.get("answer") not in ids:
            problems.append(f"{q['id']}: missing or invalid answer")
        for bi in [q.get("prompt", {}), q["feedback"].get("correct", {}), *[o["text"] for o in q["options"]]]:
            if not bi.get("ar") or not bi.get("en"):
                problems.append(f"{q['id']}: missing bilingual text")
    if pass_mark is None or total != len(questions) or not 1 <= pass_mark <= total:
        problems.append("compact quiz header count or pass mark does not agree with the extracted questions")
    if not questions:
        problems.append("no questions were recognised in the compact quiz")
    ids = [q["id"] for q in questions]
    for qid in dict.fromkeys(ids):
        if ids.count(qid) > 1:
            problems.append(f"{qid}: question id appears more than once")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": ids, "questionCount": len(questions)}
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    return quiz, questions, problems


def _parse_letter_key_quiz(lines, lesson_id):
    """Letter-coded MCQs with explicit bilingual feedback and an aggregate key."""
    L = re.escape(lesson_id)
    head = re.compile(rf"^({L}-Q\d{{2}})\s*\|\s*((?:O\d+)(?:/O\d+)*)\s*\|\s*MCQ\s*\|\s*(.+)$")
    if not any(head.match(t.strip()) for _, t in lines):
        return None
    questions, problems, aggregate = [], [], {}
    q = None
    pass_mark = total = None
    for _, raw in lines:
        text = raw.strip()
        if not text:
            continue
        m = re.search(r"النجاح(?: المقترح)?\s*([\d٠-٩]+)\s*/\s*([\d٠-٩]+)", text) if q is None else None
        if m:
            pass_mark, total = int(m[1].translate(DIGITS)), int(m[2].translate(DIGITS))
        h = head.match(text)
        if h:
            parts = h[3].split(" | ", 1)
            q = {"id": h[1], "objective": h[2], "type": "multiple_choice", "skill": _local_text(parts[0]),
                 "options": [], "feedback": {}, "evidence": [], "eligibleFor": ["lesson_quiz"]}
            if len(parts) > 1:
                q["sourceMetadata"] = parts[1]
            questions.append(q)
            continue
        if q is None:
            continue
        if text.startswith("Aggregate key:"):
            for qid, ans in re.findall(r"\b(Q\d{2})\s+([A-D])\b", text):
                full = f"{lesson_id}-{qid}"
                if full in aggregate:
                    problems.append("duplicate aggregate key " + qid)
                aggregate[full] = ans
            continue
        if "prompt" not in q:
            q["prompt"] = _local_text(text)
            continue
        o = re.match(r"^([A-D])\s+(.+)$", text)
        if o and "answer" not in q:
            q["options"].append({"id": o[1], "text": _local_text(o[2])})
            continue
        k = re.match(r"^Key\s+([A-D])\.\s*(.+)$", text)
        if k:
            if "answer" in q:
                problems.append(f"{q['id']}: duplicate key")
            q["answer"], body = k[1], k[2]
            tail = re.search(r"\s+(E\d{2}\b.*)$", body)
            if tail:
                q["locator"] = tail[1]
                body = body[:tail.start()]
                q["evidence"] = list(dict.fromkeys(f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", q["locator"])))
            fb = re.match(r"^(?:صحيح|صواب|التفسير):\s*(.*?)\s+(?:Correct|Explanation):\s*(.*?)\s+(?:خطأ|عند الخطأ):\s*(.*?)\s+(?:Retry|Incorrect):\s*(.+)$", body)
            if fb:
                q["feedback"] = {"correct": {"ar": fb[1].strip(), "en": fb[2].strip()},
                                 "incorrect": {"ar": fb[3].strip(), "en": fb[4].strip()}}
            else:
                problems.append(f"{q['id']}: feedback labels could not be separated")
            if not q["evidence"]:
                problems.append(f"{q['id']}: evidence locator missing")
            continue
        problems.append(f"{q['id']}: unplaced line: {text[:80]}")
    expected_keys = {}
    for q in questions:
        qid = q["id"]
        ids = [o["id"] for o in q["options"]]
        if qid in expected_keys:
            problems.append(f"{qid}: duplicate question")
        if q.get("answer") not in ids or len(ids) < 2 or len(set(ids)) != len(ids):
            problems.append(f"{qid}: missing or invalid key/options")
        expected_keys[qid] = q.get("answer", "")
        for bi in [q.get("prompt", {}), q["feedback"].get("correct", {}), q["feedback"].get("incorrect", {}), *[o["text"] for o in q["options"]]]:
            if not bi.get("ar") or not bi.get("en"):
                problems.append(f"{qid}: missing bilingual text")
    if expected_keys != aggregate:
        problems.append("aggregate key does not agree with the individual question keys")
    if pass_mark is None or total != len(questions) or not 1 <= pass_mark <= total:
        problems.append("quiz pass mark or question count is inconsistent")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": [q["id"] for q in questions], "questionCount": len(questions)}
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    return quiz, questions, problems


def _parse_inline_word_quiz(lines, lesson_id):
    """Pipe-headed MCQs: word IDs, slash-separated options, explicit bilingual Key line."""
    head = re.compile(rf"^({re.escape(lesson_id)}-Q\d{{2}})\s*\|\s*((?:O\d+)(?:/O\d+)*)\s*\|\s*(.+)$")
    if not any(re.match(r"^Key\s+[A-Z][A-Z0-9_]*\.\s+", t.strip()) for _, t in lines):
        return None
    if any(t.strip().startswith("Aggregate key:") for _, t in lines):
        return None
    if not any(re.match(r"^[A-Z][A-Z0-9_]*\s+—\s+", t.strip()) for _, t in lines) or not any(re.search(r"اجتياز\s+[\d٠-٩]+\s*/\s*[\d٠-٩]+", t) for _, t in lines):
        return None
    questions, problems, intro = [], [], []
    pass_mark = total = None
    q = None

    def pair(s):
        p = s.split(" / ", 1)
        return {"ar": p[0].strip(), "en": p[1].strip() if len(p) > 1 else p[0] if re.fullmatch(r"[0-9]+(?::[0-9]+)?", p[0]) else ""}

    for _, raw in lines:
        t = raw.strip()
        if not t:
            continue
        m = head.match(t)
        if m:
            q = {"id": m[1], "objective": m[2], "sourceHeading": t, "type": "multiple_choice",
                 "options": [], "evidence": [], "feedback": {}, "sourceText": [t]}
            questions.append(q)
            continue
        if q is None:
            intro.append(t)
            m = re.search(r"اجتياز\s+([\d٠-٩]+)\s*/\s*([\d٠-٩]+)", t)
            if m:
                if pass_mark is not None:
                    problems.append("duplicate pass mark")
                pass_mark, total = int(m[1].translate(DIGITS)), int(m[2].translate(DIGITS))
            continue
        q["sourceText"].append(t)
        opt = re.match(r"^([A-Z][A-Z0-9_]*)\s+—\s+(.+)$", t)
        key = re.match(r"^Key\s+([A-Z][A-Z0-9_]*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*/\s*Correct:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}(?:\s*[/،,]\s*E\d{2})*)\.?$", t)
        compact_key = re.match(r"^Key\s+([A-Z][A-Z0-9_]*)\.\s*(?!صواب:)(.*?)\s+/\s+(.*?)\s+(E\d{2}(?:\s*[/،,]\s*E\d{2})*)\.?$", t)
        if opt and "answer" not in q:
            q["options"].append({"id": opt[1], "text": pair(opt[2])})
        elif key:
            if "answer" in q:
                problems.append(f"{q['id']}: duplicate key")
            q["answer"] = key[1]
            q["feedback"] = {"correct": {"ar": key[2].strip(), "en": key[4].strip()},
                             "incorrect": {"ar": key[3].strip(), "en": key[5].strip()}}
            q["evidence"] = list(dict.fromkeys(f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", key[6])))
        elif compact_key:
            if "answer" in q:
                problems.append(f"{q['id']}: duplicate key")
            q["answer"] = compact_key[1]
            q["feedback"] = {"correct": {"ar": compact_key[2].strip(), "en": compact_key[3].strip()}}
            q["evidence"] = list(dict.fromkeys(f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", compact_key[4])))
        elif "prompt" not in q and not t.startswith("Key "):
            q["prompt"] = pair(t)
        elif "answer" not in q or not re.match(r"^التوزيع\b", t):
            problems.append(f"{q['id']}: unplaced line: {t[:80]}")
    for q in questions:
        ids = [o["id"] for o in q["options"]]
        if len(ids) < 2 or len(set(ids)) != len(ids) or q.get("answer", "") not in ids:
            problems.append(f"{q['id']}: missing or invalid key/options")
        for bi in [q.get("prompt", {}), q["feedback"].get("correct", {}), *([q["feedback"]["incorrect"]] if "incorrect" in q["feedback"] else []), *[o["text"] for o in q["options"]]]:
            if not bi.get("ar") or not bi.get("en"):
                problems.append(f"{q['id']}: missing bilingual text")
        if not q["evidence"]:
            problems.append(f"{q['id']}: evidence locator missing")
    if pass_mark is None or total != len(questions) or not 1 <= pass_mark <= total:
        problems.append("quiz pass mark or question count is inconsistent")
    ids = [q["id"] for q in questions]
    for qid in dict.fromkeys(ids):
        if ids.count(qid) > 1:
            problems.append(f"{qid}: question id appears more than once")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": ids, "questionCount": len(questions), "sourceInstructions": "\n".join(intro)}
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    return quiz, questions, problems


def _parse_numbered_quiz(lines, lesson_id):
    """Numbered options and separate prompts; validate the explicit aggregate key."""
    source = [t.strip() for _, t in lines if t.strip()]
    if not any(re.match(r"^key=O\d{2}(?:\.|$)", t) for t in source) or not any(re.match(r"^O\d{2}:?\s+.+\s+/\s+.+$", t) for t in source):
        return None
    questions, problems, intro = [], [], []
    cur = pass_mark = total = aggregate = closing = None

    def pair(t):
        p = t.split(" / ", 1)
        return {"ar": p[0].strip(), "en": p[1].strip()} if len(p) == 2 and all(x.strip() for x in p) else None

    def finish():
        nonlocal cur
        if cur is None:
            return
        iid = cur["id"]
        ids = [o["id"] for o in cur["options"]]
        if len(ids) < 2 or len(set(ids)) != len(ids) or cur.get("answer", "") not in ids:
            problems.append(f"{iid}: missing or invalid answer/options")
        for bi in [cur.get("prompt", {}), cur["feedback"].get("correct", {}), cur["feedback"].get("incorrect", {}), *[o["text"] for o in cur["options"]]]:
            if not bi.get("ar") or not bi.get("en"):
                problems.append(f"{iid}: missing bilingual text")
        if not cur["evidence"]:
            problems.append(f"{iid}: missing evidence")
        questions.append(cur)
        cur = None

    def refs(t):
        return list(dict.fromkeys(f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", t)))

    for t in source:
        m = re.match(rf"^({re.escape(lesson_id)}-Q\d{{2}})\s*\|\s*((?:O\d+)(?:/O\d+)*)\s*\|\s*(.+)$", t)
        if m:
            finish()
            cur = {"id": m[1], "objective": m[2], "sourceHeading": t, "type": "multiple_choice", "options": [], "feedback": {}, "evidence": [], "sourceText": [t]}
            continue
        if re.match(r"^(?:مراجعة المفاتيح|المفاتيح)(?::|\s+(?=Q\d{2}\s+O\d{2}))", t):
            finish()
            closing, aggregate = t, {}
            for qid, opt in re.findall(r"\b(Q\d{2})\s+(O\d{2})\b", t):
                qid = f"{lesson_id}-{qid}"
                if qid in aggregate:
                    problems.append("duplicate aggregate quiz key")
                aggregate[qid] = opt
            continue
        if cur is None:
            if questions:
                problems.append("unplaced quiz line: " + t[:80])
                continue
            intro.append(t)
            m = re.search(r"النجاح\s+([\d٠-٩]+)\s*/\s*([\d٠-٩]+)", t)
            if m:
                if pass_mark is not None:
                    problems.append("duplicate pass mark")
                pass_mark, total = int(m[1].translate(DIGITS)), int(m[2].translate(DIGITS))
            continue
        cur["sourceText"].append(t)
        iid = cur["id"]
        m = re.match(r"^(O\d{2}):?\s+(.+)$", t)
        if m and "answer" not in cur:
            p = pair(m[2])
            if p is None:
                problems.append(f"{iid}: invalid bilingual option")
            else:
                cur["options"].append({"id": m[1], "text": p})
            continue
        m = re.match(r"^key=(O\d{2})(?:\.\s*صحيح:\s*(.*?)\s*Correct:\s*(.+))?$", t)
        if m:
            if "answer" in cur:
                problems.append(f"{iid}: duplicate answer")
            cur["answer"] = m[1]
            if m[2] is not None:
                cur["feedback"]["correct"] = {"ar": m[2].strip(), "en": m[3].strip()}
            continue
        m = re.match(r"^(صحيح\s*/\s*correct|عند الخطأ\s*/\s*retry):\s*(.+)$", t, re.I)
        if m:
            field = "correct" if m[1].startswith("صحيح") else "incorrect"
            label = "correct feedback" if field == "correct" else "retry"
            if field in cur["feedback"]:
                problems.append(f"{iid}: duplicate {label}")
            p = pair(m[2])
            if p is None:
                problems.append(f"{iid}: invalid {label}" + (" feedback" if field == "incorrect" else ""))
            else:
                cur["feedback"][field] = p
            continue
        m = re.match(r"^عند الخطأ:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}\b.*)$", t)
        if m:
            if "incorrect" in cur["feedback"] or cur["evidence"]:
                problems.append(f"{iid}: duplicate retry or evidence")
            cur["feedback"]["incorrect"] = {"ar": m[1].strip(), "en": m[2].strip()}
            cur["locator"], cur["evidence"] = m[3], refs(m[3])
            continue
        if re.match(r"^التوثيق\s*/\s*source:", t, re.I):
            if cur["evidence"]:
                problems.append(f"{iid}: duplicate evidence")
            cur["locator"], cur["evidence"] = t, refs(t)
            continue
        if "answer" not in cur and not cur["options"]:
            prompt = cur.setdefault("prompt", {})
            if "ar" not in prompt:
                prompt["ar"] = t
                continue
            if "en" not in prompt:
                prompt["en"] = t
                continue
        problems.append(f"{iid}: unplaced line: {t[:80]}")
    finish()
    ids = [q["id"] for q in questions]
    keys = {q["id"]: q.get("answer", "") for q in questions}
    if aggregate is None or aggregate != keys:
        problems.append("aggregate quiz key disagrees with item keys")
    if pass_mark is None or total != len(questions) or not 1 <= pass_mark <= total:
        problems.append("quiz pass mark or question count is inconsistent")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": ids, "questionCount": len(questions), "sourceInstructions": "\n".join(intro)}
    if closing is not None:
        quiz["sourceReview"] = closing
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    return quiz, questions, problems + [f"{i}: question id appears more than once" for i in sorted(set(ids)) if ids.count(i) > 1]


def _parse_tagged_option_quiz(lines, lesson_id):
    """Tagged pipe quiz: preserve IDs and verify the redundant key."""
    head = re.compile(rf"^({re.escape(lesson_id)}-Q\d{{2}})\s*\|\s*(O(?:BJ)?\d+(?:/O(?:BJ)?\d+)*)\s*\|\s*(.+)$")
    source = [t.strip().strip("\ufeff").strip() for _, t in lines]
    header_evidence = re.compile(rf"^(?:(Q\d{{2}})\s*(?:\|\s*|\s+))?({re.escape(lesson_id)}-Q\d{{2}})\s*\|\s*(O\d+(?:/O\d+)*)\s*\|\s*([^|]+?)\s*\|\s*(E\d{{2}}(?:\s*[–-]\s*E?\d{{2}})?(?:\s*/\s*E\d{{2}}(?:\s*[–-]\s*E?\d{{2}})?)*)(?:\s*\|\s*tag:\s*([A-Za-z0-9_-]+))?$")
    tagged = any(head.match(t) and "tag:" in t for t in source)
    header_mode = any(header_evidence.match(t) for t in source) and any(re.match(r"^key\s+O\d{2}\.\s*(?:الصحيح|صحيح):.+\s+Incorrect:", t) for t in source)
    if not (tagged or header_mode) or not any(re.match(r"^O\d{2}\s+.+ / .+$", t) for t in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    questions, problems = [], []
    pass_mark = total = summary = cur = None
    for t in source:
        if not t:
            continue
        if cur is None:
            m = re.search(r"النجاح\s+(\d+)\s*/\s*(\d+)", t)
            if not m and header_mode:
                m = re.search(r"(\d+)\s*/\s*(\d+)\s+للنجاح", t)
            if m:
                p, n = int(m[1].translate(DIGITS)), int(m[2].translate(DIGITS))
                if pass_mark is not None and (p != pass_mark or n != total):
                    problems.append("conflicting pass marks")
                pass_mark, total = p, n
        he = header_evidence.match(t) if header_mode else None
        if he:
            if he[1] and not he[2].endswith("-" + he[1]):
                problems.append("question header codes disagree: " + he[2])
            ev = []
            for first, last in re.findall(r"E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?", he[5]):
                a, b = int(first), int(last or first)
                if a > b:
                    problems.append(f"{he[2]}: invalid evidence range")
                ev.extend(f"{lesson_id}-E{n:02d}" for n in range(a, b + 1))
            cur = {"id": he[2], "objective": he[3], "options": [], "feedback": {}, "evidence": list(dict.fromkeys(ev)),
                   "sourceCodes": [], "layout": "words", "type": "multiple_choice", "skill": _local_text(he[4])}
            if he[6]:
                cur["tag"] = he[6]
            questions.append(cur)
            continue
        h = head.match(t) if not header_mode else None
        if h:
            if summary is not None:
                problems.append("question after aggregate key")
            cur = {"id": h[1], "objective": h[2], "options": [], "feedback": {}, "evidence": [],
                   "sourceCodes": [], "layout": "words", "type": "multiple_choice",
                   "skill": _local_text(re.sub(r"\s*/\s*", " / ", h[3], count=1))}
            questions.append(cur)
            continue
        if cur is None:
            continue
        m = re.match(r"^(?:المفتاح|مفتاح|المفاتيح)\s+Q(\d{2})[–-](?:Q)?(\d{2})\s+(O\d{2}(?:/O\d{2})*)\.", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate key")
            keys = m[3].split("/")
            if len(keys) != int(m[2]) - int(m[1]) + 1:
                problems.append("aggregate key range mismatch")
            summary = [[f"{lesson_id}-Q{int(m[1])+i:02d}", key] for i, key in enumerate(keys)]
            continue
        m = re.match(r"^(?:المفتاح|مفتاح)\s+(Q\d{2}:O\d{2}(?:\s+Q\d{2}:O\d{2})*)\.", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate key")
            summary = [[f"{lesson_id}-{p.split(':')[0]}", p.split(':')[1]] for p in m[1].split()]
            continue
        m = re.match(r"^مفتاح الأسئلة:\s*(O\d{2}(?:/O\d{2})*)\.", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate key")
            summary = [[f"{lesson_id}-Q{n+1:02d}", key] for n, key in enumerate(m[1].split("/"))]
            continue
        ident = cur["id"]
        if header_mode and "answer" in cur and re.match(r"^(?:لا (?:اختبار|درجات|سؤال|أسئلة|فتوى فردية)|المصادر والمواضع|مرجع الأدلة)", t):
            continue
        hk = re.fullmatch(r"key\s+(O\d{2})\.\s*(?:الصحيح|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Incorrect:\s*(.+)", t) if header_mode else None
        if hk:
            if "answer" in cur:
                problems.append(f"{ident}: duplicate key")
            cur["answer"] = hk[1]
            cur["feedback"] = {"correct": {"ar": hk[2].strip(), "en": hk[3].strip()},
                               "incorrect": {"ar": hk[4].strip(), "en": hk[5].strip()}}
            continue
        opt = re.match(r"^(O\d{2})\s+(.+)$", t)
        key = re.match(r"^(?:key|المفتاح)\s+(O\d{2})\.\s*(?:الصواب|صواب):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:\s*[/,،–-]\s*E\d{2})*)(.*)$", t)
        if summary is not None:
            problems.append("unplaced text after aggregate key")
        elif opt:
            if "answer" in cur:
                problems.append(f"{ident}: option after key")
            if re.fullmatch(r"(?:O\d{2}\s+[\d,.%]+(?:\s*\|\s*|\s+))*O\d{2}\s+[\d,.%]+", t):
                for code, number in re.findall(r"(O\d{2})\s+([\d,.%]+)", t):
                    cur["options"].append({"id": code, "text": {"ar": number, "en": number}})
            else:
                bi = pair(opt[2])
                if bi is None:
                    problems.append(f"{ident}: invalid bilingual option")
                else:
                    cur["options"].append({"id": opt[1], "text": bi})
        elif key:
            if "answer" in cur:
                problems.append(f"{ident}: duplicate key")
            cur["answer"] = key[1]
            cur["feedback"] = {"correct": {"ar": key[2].strip(), "en": key[3].strip()},
                               "incorrect": {"ar": key[4].strip(), "en": key[5].strip()}}
            cur["locator"] = (key[6] + key[7]).strip()
            for a, b in re.findall(r"E(\d{2})(?:\s*[–-]\s*E(\d{2}))?", key[6]):
                start, end = int(a), int(b or a)
                if start > end:
                    problems.append(f"{ident}: invalid evidence range")
                cur["evidence"].extend(f"{lesson_id}-E{n:02d}" for n in range(start, end + 1))
            cur["evidence"] = list(dict.fromkeys(cur["evidence"]))
        elif "prompt" not in cur and pair(t) is not None:
            cur["prompt"] = pair(t)
        else:
            problems.append(f"{ident}: unplaced tagged quiz line")
    actual, seen = [], set()
    for q in questions:
        ident = q["id"]
        ids = [o["id"] for o in q["options"]]
        if ident in seen:
            problems.append(f"{ident}: duplicate question")
        seen.add(ident)
        if not q.get("prompt", {}).get("ar") or not q.get("prompt", {}).get("en"):
            problems.append(f"{ident}: missing bilingual prompt")
        if len(ids) < 2 or len(ids) != len(set(ids)):
            problems.append(f"{ident}: missing or duplicate options")
        if q.get("answer") not in ids:
            problems.append(f"{ident}: missing or invalid answer")
        if not q["evidence"]:
            problems.append(f"{ident}: missing evidence")
        actual.append([ident, q.get("answer", "")])
    if (not header_mode or summary is not None) and summary != actual:
        problems.append("aggregate key does not match individual keys")
    if pass_mark is None or total != len(questions) or not 1 <= pass_mark <= total:
        problems.append("tagged quiz count or pass mark mismatch")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": [q["id"] for q in questions],
            "questionCount": len(questions)}
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    if header_mode:
        quiz["sourceText"] = [t for t in source if t]
    return quiz, questions, problems


def _parse_quran_compact_quiz(lines, lesson_id):
    """Explicit bilingual four-line question blocks with an aggregate answer key."""
    if not re.fullmatch(r"INT-QUR-0[1-8]", lesson_id):
        return None
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if len(source) < 3 or not source[0].startswith(lesson_id + "-QUIZ |"):
        return None
    head = re.compile(r"(Q\d{2})\s*\|\s*(O\d+(?:/O\d+)*)\s*\|\s*(.+)")
    if not head.fullmatch(source[2]):
        return None
    refs_pattern = r"E\d{2}(?:\s*[–-]\s*E?\d{2})?(?:\s*[,/،]\s*E\d{2}(?:\s*[–-]\s*E?\d{2})?)*"
    questions, problems, seen = [], [], set()
    aggregate = None
    mark = re.search(r"(?:نجاح\s*|pass\s*)(\d+)\s*/\s*(\d+)|(\d+)\s*/\s*(\d+)\s*نجاح", source[1])
    passed, total = (int(mark[1] or mark[3]), int(mark[2] or mark[4])) if mark else (None, None)
    def pair(s):
        p = [v.strip() for v in s.split(" / ")]
        return {"ar": p[0], "en": p[1]} if len(p) == 2 and all(p) else None
    idx = 2
    while idx < len(source):
        t = source[idx]
        end = re.fullmatch(r"المفتاح\s+([A-Z](?:,[A-Z])+)\.(.*)", t)
        if end:
            if aggregate is not None or idx != len(source) - 1:
                problems.append("duplicate or nonfinal Quran quiz aggregate")
            aggregate = end[1].split(",")
            idx += 1
            continue
        h = head.fullmatch(t)
        if h is None or idx + 3 >= len(source):
            problems.append("unplaced Quran quiz line: " + t[:80])
            idx += 1
            continue
        ident = lesson_id + "-" + h[1]
        if ident in seen or aggregate is not None:
            problems.append(ident + ": duplicate or late question")
        seen.add(ident)
        prompt, skill = pair(source[idx + 1]), pair(h[3])
        opts = []
        for part in re.split(r"؛\s*(?=[A-Z]\s)", source[idx + 2]):
            o = re.fullmatch(r"([A-Z])\s+(.+)", part)
            bi = pair(o[2]) if o else None
            if not o or bi is None or any(v["id"] == o[1] for v in opts):
                problems.append(ident + ": invalid option")
            else:
                opts.append({"id": o[1], "text": bi})
        k = re.fullmatch(rf"Key\s+([A-Z])\.\s*({refs_pattern})\.\s*صحيح:\s*(.+?)\s+خطأ:\s*(.+)", source[idx + 3])
        if not k or prompt is None or skill is None or len(opts) < 2:
            problems.append(ident + ": incomplete question block")
            idx += 4
            continue
        correct, incorrect = pair(k[3]), pair(k[4])
        if correct is None or incorrect is None or k[1] not in [v["id"] for v in opts]:
            problems.append(ident + ": invalid feedback or key")
            idx += 4
            continue
        ev = []
        for first, last in re.findall(r"E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?", k[2]):
            a, b = int(first), int(last or first)
            if a > b:
                problems.append(ident + ": reversed evidence range")
            ev.extend(f"{lesson_id}-E{n:02d}" for n in range(a, b + 1))
        questions.append({"id": ident, "objective": h[2], "type": "multiple_choice", "skill": skill, "prompt": prompt,
                          "options": opts, "answer": k[1], "feedback": {"correct": correct, "incorrect": incorrect},
                          "evidence": list(dict.fromkeys(ev)), "locator": k[2], "eligibleFor": ["lesson_quiz"],
                          "sourceText": source[idx:idx+4]})
        idx += 4
    if aggregate != [q["answer"] for q in questions]:
        problems.append("Quran aggregate key disagrees with question keys")
    if passed is None or total != len(questions) or not 1 <= passed <= total:
        problems.append("Quran quiz pass mark or question count is inconsistent")
    quiz = {"id": lesson_id + "-QUIZ", "lessonId": lesson_id, "questionIds": [q["id"] for q in questions],
            "questionCount": len(questions), "sourceText": source}
    if passed is not None:
        quiz["passMark"] = passed
    return quiz, questions, problems


def parse_quiz(lines, lesson_id):
    """The layout readers first; when they leave questions without options or a key, the generic block reader is
    tried. It is used when it reads the whole document without a problem, or when it reads every question's options
    and key and more questions than the layout reader: its problems then name the real gaps in the document."""
    layout = _parse_quiz_layouts(lines, lesson_id)
    if not layout[2]:
        return layout

    def unread(qs):
        return any("answer" not in q or len(q.get("options") or []) < 2 for q in qs)
    if layout[1] and not unread(layout[1]):
        return layout
    generic = generic_quiz(lines, lesson_id)
    if generic is None or not generic[1]:
        return layout
    if not generic[2] or (not unread(generic[1]) and len(generic[1]) > len(layout[1])):
        return generic
    return layout


def _parse_quiz_layouts(lines, lesson_id):
    """(quiz item body, [question bodies], [problems]). Picks the layout by the question header form."""
    quran_compact = _parse_quran_compact_quiz(lines, lesson_id)
    if quran_compact is not None:
        return quran_compact
    tagged = _parse_tagged_option_quiz(lines, lesson_id)
    if tagged is not None:
        return tagged
    numbered = _parse_numbered_quiz(lines, lesson_id)
    if numbered is not None:
        return numbered
    letter = _parse_letter_key_quiz(lines, lesson_id)
    if letter is not None:
        return letter
    inline = _parse_inline_word_quiz(lines, lesson_id)
    if inline is not None:
        return inline
    compact = _parse_compact_quiz(lines, lesson_id)
    if compact is not None:
        return compact
    if any(re.match(rf"^(?:{re.escape(lesson_id)}-)?Q\d{{2}}\s*[|•]\s*O(?:BJ)?\d+\b", t) for _, t in lines):
        return parse_quiz_words(lines, lesson_id)
    # A bilingual question heading can precede a separate type/skill line.
    normalized = []
    i = 0
    while i < len(lines):
        style, text = lines[i]
        head = re.match(rf"^({re.escape(lesson_id)}-Q\d{{2}})\s*•\s*(.*)$", text)
        next_text = lines[i + 1][1] if i + 1 < len(lines) else ""
        if head and re.match(r"^(multiple_choice|true_false|scenario|matching|ordering|short_answer)\s*•", next_text):
            normalized.append((style, head.group(1) + " • " + next_text + " • الهدف: " + head.group(2)))
            i += 1
        else:
            normalized.append((style, text))
        i += 1
    lines = normalized
    questions, problems = [], []
    cur = None
    stop = False
    pass_mark = None
    expected = None
    for style, text in lines:
        if stop:
            m = re.search(r"النجاح\s+([\d٠-٩]+)\s+من\s+([\d٠-٩]+)", text)
            if m:
                pass_mark = int(m.group(1).translate(DIGITS))
            continue
        declared = re.match(rf"^{re.escape(lesson_id)}-QUIZ\b.*?([\d٠-٩]+)\s*(?:أسئلة|سؤال|questions)", text)
        if declared:
            expected = int(declared.group(1).translate(DIGITS))
        head = re.match(rf"^({re.escape(lesson_id)}-Q\d{{2}})\s*•\s*(.*)$", text)
        if head:
            cur = {"id": head.group(1), "options": [], "feedback": {}, "evidence": [], "eligibleFor": []}
            parts = [p.strip() for p in head.group(2).split(" • ")]
            cur["type"] = parts[0]
            for part in parts[1:]:
                if part.startswith("eligible_for:"):
                    cur["eligibleFor"] = [x.strip() for x in part.split(":", 1)[1].split(",") if x.strip()]
                elif part.startswith("الهدف:"):
                    cur["objective"] = _local_text(part.split(":", 1)[1].strip().replace(" / ", " | ", 1))
                elif "skill" not in cur:
                    cur["skill"] = _local_text(part.replace(" / ", " | ", 1))
            questions.append(cur)
            continue
        if style.startswith("HEADING") and "Scoring" in text:
            stop = True
            continue
        if cur is None:
            continue
        opt = re.match(r"^(O\d{2}|T|F)\s*•\s*(.*)$", text)
        key = re.match(r"^المفتاح\s+(O\d{2}|T|F)\.\s*(.*)$", text)
        fix = re.match(r"^تصحيح(?: الخطأ)?(?:\s*/\s*Try again)?\s*:\s*(.*)$", text)
        ev = re.match(r"^(?:الدليل|الدليلان|الأدلة)\s+(.*)$", text)
        if opt:
            item = _local_text(opt.group(2))
            cur["options"].append({"id": opt.group(1), "text": item})
        elif key:
            cur["answer"] = key.group(1)
            feedback = _local_text(re.sub(r"^(?:صواب|الصواب|صحيح)(?:\s*/\s*Correct)?\s*:\s*", "", key.group(2)))
            feedback["en"] = re.sub(r"^Correct:\s*", "", feedback["en"])
            cur["feedback"]["correct"] = feedback
        elif fix:
            feedback = _local_text(fix.group(1))
            feedback["en"] = re.sub(r"^Try again:\s*", "", feedback["en"])
            cur["feedback"]["incorrect"] = feedback
        elif ev:
            cur["evidence"] = re.findall(rf"{re.escape(lesson_id)}-E\d{{2}}", text)
        elif "prompt" not in cur:
            cur["prompt"] = _local_text(text)
        elif not cur["prompt"]["en"] and not cur["options"] and re.match(r"^[A-Za-z“‘]", text):
            cur["prompt"]["en"] = text
    if not questions:
        problems.append("no questions were recognised in the quiz document")
    for q in questions:
        for needed in ("prompt", "answer"):
            if needed not in q:
                problems.append(f"{q['id']}: no {needed} found")
    if expected is not None and expected != len(questions):
        problems.append(f"the quiz header declares {expected} questions but {len(questions)} were read")
    quiz = {"id": f"{lesson_id}-QUIZ", "lessonId": lesson_id, "questionIds": [q["id"] for q in questions],
            "questionCount": len(questions)}
    if pass_mark is not None:
        quiz["passMark"] = pass_mark
    else:
        problems.append("pass mark not found in the scoring section")
    return quiz, questions, problems


# ---------- Activities ----------

ACTIVITY_TYPES = [  # (keyword in the label, canonical type)
    ("مطابقة", "matching"), ("matching", "matching"), ("تصنيف", "classification"), ("classification", "classification"),
    ("ترتيب", "ordering"), ("ordering", "ordering"), ("فرز", "sorting"), ("sorting", "sorting"),
    ("صواب", "true_false"), ("true/false", "true_false"), ("سيناريو", "scenario"), ("scenario", "scenario"),
    ("إجابة قصيرة", "short_answer"), ("short answer", "short_answer"), ("تأمل", "reflection"), ("reflection", "reflection"),
]
MODE_TYPES = {"submit_classification": "classification", "submit_matching": "matching", "submit_order": "ordering"}


def _bi(text):
    """Arabic / English split for one activity line: ' | ', else ' / ' (once), else mixed spacing."""
    if " | " in text:
        ar, en = text.split(" | ", 1)
        return {"ar": ar.strip(), "en": en.strip()}
    parts = text.split(" / ")
    if len(parts) == 2:
        return {"ar": parts[0].strip(), "en": parts[1].strip()}
    ar, en = split_mixed(text)
    return {"ar": ar, "en": en}


def _strip_labels(side):
    side = dict(side)
    side["ar"] = re.sub(r"^(?:صواب|صحيح|عند الخطأ|إذا أصاب [A-Z]\d+|إذا أخطأ [A-Z]\d+):\s*", "", side["ar"]).strip()
    side["en"] = re.sub(r"^(?:Correct|Recheck|Locate|Try again)[^:]*:\s*", "", side["en"]).strip()
    return side


def _parse_open_task(lines, lesson_id):
    """Private, explicitly ungraded open response; keep model answers separate from prompts."""
    L = re.escape(lesson_id)
    act, title = None, None
    prompts, models, feedback, evidence = {}, {}, {}, {}
    unparsed, problems = [], []
    for style, raw in lines:
        text = raw.strip()
        if not text:
            continue
        if act is None:
            head = re.match(rf"^({L}-A\d{{2}})\s*•\s*open_task\s*•\s*(.*?)\s*•\s*هدف:\s*(.*)$", text)
            if head:
                act = {"id": head[1], "lessonId": lesson_id, "type": "reflection", "private": True,
                       "title": title or {"ar": "", "en": ""}, "duration": head[2], "objective": _local_text(head[3])}
            elif style == "TITLE":
                title = _local_text(text)
            continue
        m = re.match(r"^P(\d+)\s*•\s*(.*)$", text)
        if m:
            if m[1] in prompts:
                problems.append("duplicate prompt P" + m[1])
            prompts[m[1]] = _local_text(m[2])
            continue
        m = re.match(r"^M(\d+)\s*•\s*(.*)$", text)
        if m:
            if m[1] in models:
                problems.append("duplicate model M" + m[1])
            body = m[2]
            tail = re.search(rf"\s*•\s*({L}-E\d{{2}}(?:\s*[،,]\s*{L}-E\d{{2}})*)\.?$", body)
            if tail:
                evidence["P" + m[1]] = re.findall(rf"{L}-E\d{{2}}", tail[1])
                body = body[:tail.start()]
            models[m[1]] = _local_text(body)
            continue
        if text.startswith("فحص ذاتي:"):
            feedback["selfCheck"] = {"correct": _local_text(text)}
        elif text.startswith("إذا اكتمل المعنى:"):
            for i, part in enumerate(re.split(r"\s+(?=إذا غاب شيء:)", text, maxsplit=1), 1):
                feedback["guidance" + str(i)] = {"correct": _local_text(part)}
        elif text.startswith("يكتمل التدريب"):
            act["completion"] = text
        elif "instructions" not in act and not prompts:
            act["instructions"] = _local_text(text)
        else:
            unparsed.append(text)
    if act is None:
        return None
    act.update(items=[], key={}, feedback={})
    for n, value in prompts.items():
        act["items"].append({"id": "P" + n, "text": value})
        if n not in models:
            problems.append("missing model for P" + n)
        else:
            act["feedback"]["P" + n] = {"correct": models[n]}
    for n in models:
        if n not in prompts:
            problems.append("model M" + n + " has no prompt")
    act["feedback"].update(feedback)
    if evidence:
        act["itemEvidence"] = evidence
    if not prompts:
        problems.append("open task has no prompts")
    if "لا تصحيح آلي" not in act.get("completion", ""):
        problems.append("open task must explicitly be ungraded")
    for pair in [*prompts.values(), *models.values(), act.get("instructions", {}), act["objective"], act["title"]]:
        if not pair.get("ar") or not pair.get("en"):
            problems.append("open task is missing bilingual text")
    return act, unparsed, problems


def _parse_compact_matching(lines, lesson_id):
    """Compact matching and study cards, preserving their explicit keys."""
    if not any(re.match(r"^(?:[LS]\d+\s*—\s*|الوجوه\s*/\s*Fronts$)", raw.strip()) for _, raw in lines):
        return None
    L = re.escape(lesson_id)
    act = title = None
    items, targets, key, feedback, ev = {}, {}, {}, {}, {}
    notes, unparsed, problems = [], [], []
    phase = "items"
    for style, raw in lines:
        text = raw.strip()
        if not text:
            continue
        if act is None:
            if style == "TITLE":
                title = _local_text(text)
                continue
            h = re.match(rf"^({L}-A\d{{2}})\s*•\s*(O\d+)\s*•\s*matching\s*•\s*(.+)$", text)
            s = re.match(rf"^({L}-A\d{{2}})\s*•\s*بطاقات تعليمية\s*/\s*Study cards\s*•\s*(O\d+)\s*•\s*(.+)$", text)
            if not h and not s:
                return None
            m = h or s
            act = {"id": m[1], "lessonId": lesson_id, "type": "matching" if h else "study_cards",
                   "title": title or {"ar": "", "en": ""}, "objectives": [m[2]], "duration": m[3]}
            continue
        study = act["type"] == "study_cards"
        if "instructions" not in act:
            act["instructions"] = _local_text(text)
            continue
        if text.startswith("الإتمام"):
            act["completion"] = text
            continue
        if not study:
            m = re.match(r"^([LS]\d+)\s*—\s*(.+)$", text)
            if m:
                if m[1] in items or m[1] in targets:
                    problems.append("duplicate activity option " + m[1])
                (items if m[1].startswith("L") else targets)[m[1]] = _local_text(m[2])
                continue
            m = re.match(r"^المفتاح\s*\|\s*Key\s*•\s*(.+)$", text)
            if m:
                for pair in re.split(r"\s*[,،]\s*", m[1].rstrip(".")):
                    k = re.match(r"^(L\d+)\s*[–—-]\s*(S\d+)\s*\((E\d{2})\)$", pair)
                    if not k:
                        unparsed.append(pair)
                        continue
                    if k[1] in key:
                        problems.append("duplicate key " + k[1])
                    key[k[1]], ev[k[1]] = [k[2]], [lesson_id + "-" + k[3]]
                continue
            if text == "التغذية الراجعة / Feedback":
                continue
            m = re.match(r"^(L\d+)\s*✓\s*(.*?)\s*↺\s*(.+)$", text)
            if m:
                feedback[m[1]] = {"correct": _local_text(m[2]), "incorrect": _local_text(m[3])}
                continue
        else:
            if text == "الوجوه / Fronts":
                phase = "items"
                continue
            if text == "الأظهر / Backs":
                phase = "targets"
                continue
            if text == "مفتاح التقليب والتغذية الراجعة / Flip to check":
                phase = "key"
                continue
            m = re.match(r"^([A-Z][A-Z0-9_]+)\s+(.+)$", text) if phase != "key" else None
            if m:
                if m[1] in items or m[1] in targets:
                    problems.append("duplicate activity option " + m[1])
                (items if phase == "items" else targets)[m[1]] = _local_text(m[2])
                continue
            m = re.match(r"^([A-Z][A-Z0-9_]+)\s+(.+?)\s+—\s+([A-Z][A-Z0-9_]+)\s+(.+?)\s+•\s*(E\d{2})\s+•\s+(.+)$", text)
            if m:
                if m[1] in key:
                    problems.append("duplicate key " + m[1])
                if items.get(m[1]) != _local_text(m[2]) or targets.get(m[3]) != _local_text(m[4]):
                    problems.append("study card text disagrees with list: " + m[1])
                key[m[1]], ev[m[1]] = [m[3]], [lesson_id + "-" + m[5]]
                feedback[m[1]] = {"correct": _local_text(m[6])}
                continue
            if text.startswith(("صحيح:", "عند الخطأ:")):
                notes.append(text)
                continue
        unparsed.append(text)
    if act is None:
        return None
    act["items"] = [{"id": k, "text": v} for k, v in items.items()]
    act["categories"] = [{"id": k, "text": v} for k, v in targets.items()]
    act.update(key=key, feedback=feedback, itemEvidence=ev)
    if notes:
        act["delivery"] = notes
    if not items or not targets or len(key) != len(items):
        problems.append("compact activity has incomplete items or key")
    for k, to in key.items():
        if k not in items or to[0] not in targets or k not in feedback or k not in ev:
            problems.append("invalid or incomplete compact key " + k)
    for bi in [*items.values(), *targets.values(), act["title"], act.get("instructions", {})]:
        if not bi.get("ar") or not bi.get("en"):
            problems.append("compact activity is missing bilingual text")
    if "completion" not in act:
        problems.append("compact activity has no completion rule")
    return act, unparsed, problems


def _parse_shared_category_activity(lines, lesson_id):
    """Bilingual shared categories and explicitly keyed individual statements."""
    L = re.escape(lesson_id)
    act = None
    cats, items, key, feedback, ev, locators = {}, {}, {}, {}, {}, {}
    problems, unparsed, pre, footer = [], [], [], []
    original = [line[1] for line in lines]
    for _, raw in lines:
        text = raw.strip()
        if not text:
            continue
        if act is None:
            h = re.match(rf"^({L}-A\d{{2}})\s*\|\s*(.*?)\s*\|\s*v[\d.]+$", text)
            if not h:
                return None
            title = _local_text(h[2])
            if not title["en"]:
                return None
            act = {"id": h[1], "lessonId": lesson_id, "type": "classification", "title": title}
            continue
        if not items and not cats:
            start = re.search(r"(?:^|\s)A\s+(?=[\u0600-\u06ff])", text)
            if start:
                offset = start.start() + start[0].index("A")
                candidate, notes = {}, []
                for part in re.split(r"\s*؛\s*", text[offset:]):
                    m = re.match(r"^([A-Z])\s+(.+?)\s+/\s+(.+)$", part.strip())
                    if not m or m[1] in candidate:
                        candidate = {}
                        break
                    en = m[3].strip()
                    tail = re.match(r"^(.*?[.!?])\s+([\u0600-\u06ff].*)$", en)
                    if tail:
                        en = tail[1]
                        notes.append(tail[2])
                    candidate[m[1]] = {"ar": m[2].strip(), "en": en}
                if len(candidate) >= 2 and "A" in candidate:
                    cats = candidate
                    lead = text[:offset].strip()
                    if lead:
                        pre.append(lead)
                    pre.extend(notes)
                    continue
        m = re.match(r"^(I\d{2})\s*[—–:]\s*(.*?)\s+Key\s+([A-Z])\s*[,;]\s*((?:E\d{2})(?:\s*(?:/|,|[–—-])\s*E\d{2})*)\.\s*(.*)$", text)
        if m:
            if not cats:
                return None
            iid = m[1]
            if iid in items:
                problems.append("duplicate item " + iid)
            bi = _split_bilingual(m[2])
            if bi is None:
                ar, en = split_mixed(m[2])
                bi = {"ar": ar, "en": en}
            items[iid], key[iid] = bi, [m[3]]
            if m[3] not in cats:
                problems.append("unknown category " + m[3] + " for " + iid)
            locators[iid] = m[4]
            def expand(r):
                a, b = int(r[1]), int(r[2])
                return "/".join(f"E{n:02}" for n in range(a, b + 1)) if a <= b else r[0]
            expanded = re.sub(r"E(\d{2})\s*[–—-]\s*E(\d{2})", expand, m[4])
            ev[iid] = list(dict.fromkeys(f"{lesson_id}-{eid}" for eid in re.findall(r"\bE\d{2}\b", expanded)))
            if m[5]:
                fb = re.match(r"^(?:صحيح|صواب):\s*(.*?)\s+Correct:\s*(.+)$", m[5])
                if fb:
                    feedback[iid] = {"correct": {"ar": fb[1].strip(), "en": fb[2].strip()}}
                else:
                    ar, en = split_mixed(m[5])
                    feedback[iid] = {"correct": {"ar": ar, "en": en}}
            continue
        if not items:
            pre.append(text)
            continue
        if re.match(r"^(?:التغذية الراجعة|Feedback:|مفتاح)", text):
            footer.append(text)
            continue
        unparsed.append(text)
    if act is None or not cats or not items:
        return None
    act.update(items=[{"id": k, "text": v} for k, v in items.items()],
               categories=[{"id": k, "text": v} for k, v in cats.items()],
               key=key, feedback=feedback, itemEvidence=ev, itemLocators=locators, sourceText=original)
    instructions = {"ar": [], "en": []}
    for p in pre:
        ar, en = split_mixed(p)
        if ar:
            instructions["ar"].append(ar)
        if en:
            instructions["en"].append(en)
    act["instructions"] = {lang: "\n".join(parts) for lang, parts in instructions.items()}
    if footer:
        act["completion"] = "\n".join(footer)
    for p in footer:
        agg = re.search(r"مفتاح(?:\s+A\d{2})?\s*[:：]?\s*([A-Z](?:\s*[/,]\s*[A-Z])+)(?![A-Z])", p)
        if agg and re.split(r"\s*[/,]\s*", agg[1]) != [k[0] for k in key.values()]:
            problems.append("aggregate activity key disagrees with item keys")
    for bi in [*items.values(), *cats.values()]:
        if not bi["ar"] or not bi["en"]:
            problems.append("activity item or category is missing bilingual text")
    for line in original:
        m = re.match(r"^(I\d{2})\b", line.strip())
        if m and m[1] not in items:
            problems.append("unread activity item " + m[1])
    return act, unparsed, problems


def _parse_scenario_classification(lines, lesson_id):
    """Repeated scenario blocks with a common, explicitly stated category bank."""
    modes = [m[1] for _, t in lines if (m := re.match(r"^lesson_id\s+.*\|\s*(scenario_classification|branching_decision_chart|branching scenario \+ single choice)\s*\|", t.strip()))]
    if not modes:
        return None
    variable = modes[0] != "scenario_classification"
    act = None
    items, categories, key, feedback, ev, problems, unparsed, source = [], {}, {}, {}, {}, [], [], []
    instructions = {"ar": "", "en": ""}
    cur, opts = None, {}

    def finish():
        nonlocal cur, opts, categories, variable
        if cur is None:
            return
        iid = cur["id"]
        if not cur.get("text", {}).get("ar") or not cur.get("text", {}).get("en"):
            problems.append(f"{iid}: missing bilingual scenario")
        if len(opts) < 2:
            problems.append(f"{iid}: fewer than two categories")
        if not categories:
            categories = dict(opts)
        elif categories.keys() != opts.keys():
            variable = True
        elif categories != opts and not variable:
            problems.append(f"{iid}: categories differ from other scenarios")
        if iid not in key or key[iid][0] not in opts:
            problems.append(f"{iid}: missing or invalid key")
        if iid not in feedback or iid not in ev:
            problems.append(f"{iid}: missing feedback or evidence")
        cur["options"] = [{"id": oid, "text": label} for oid, label in opts.items()]
        if "text" in cur:
            items.append(cur)
        cur, opts = None, {}

    def pair(s):
        p = s.split(" / ", 1)
        return {"ar": p[0].strip(), "en": p[1].strip()} if len(p) == 2 else None

    for _, raw in lines:
        t = raw.strip()
        if not t:
            continue
        source.append(t)
        h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*—\s*(.*?)\s*\|\s*(.+)$", t)
        if act is None and h:
            act = {"id": h[1], "lessonId": lesson_id, "type": "classification", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
            continue
        if act is None:
            unparsed.append(t)
            continue
        if t.startswith("lesson_id "):
            continue
        m = re.match(r"^(?:التعليمات|تعليمات):\s*(.+)$", t)
        if m:
            instructions["ar"] = m[1]
            continue
        if t.startswith("Instructions:"):
            instructions["en"] = t[len("Instructions:"):].strip()
            continue
        m = re.match(rf"^{re.escape(act['id'])}-(I\d{{2}})\s*\|\s*(.+)$", t)
        if m:
            finish()
            if m[1] in [i["id"] for i in items]:
                problems.append(f"duplicate item {m[1]}")
            cur = {"id": m[1]}
            continue
        if re.match(r"^(?:الإتمام\s*:|حالة المحاكاة:)", t):
            finish()
            act["completion"] = t
            continue
        if cur is None:
            unparsed.append(t)
            continue
        iid = cur["id"]
        m = re.match(r"^([A-Z][A-Z0-9_]*)\s+—\s+(.+)$", t)
        if m:
            p = pair(m[2])
            if not p or not p["ar"] or not p["en"]:
                problems.append(f"{iid}: category is missing bilingual text")
            elif m[1] in opts:
                problems.append(f"{iid}: duplicate category {m[1]}")
            else:
                opts[m[1]] = p
            continue
        m = re.match(r"^Key\s+([A-Z][A-Z0-9_]*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*/\s*Correct:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}(?:\s*/\s*E\d{2})*)\.?$", t)
        if m:
            if iid in key:
                problems.append(f"{iid}: duplicate key")
            key[iid] = [m[1]]
            feedback[iid] = {"correct": {"ar": m[2].strip(), "en": m[4].strip()}, "incorrect": {"ar": m[3].strip(), "en": m[5].strip()}}
            ev[iid] = list(dict.fromkeys(f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", m[6])))
            for bi in feedback[iid].values():
                if not bi["ar"] or not bi["en"]:
                    problems.append(f"{iid}: missing bilingual feedback")
            continue
        if "text" not in cur and not t.startswith("Key "):
            p = pair(t)
            if p is not None:
                cur["text"] = p
                continue
        unparsed.append(t)
    finish()
    if act is None:
        return None, unparsed, ["scenario activity header missing"]
    if not items or len(key) != len(items):
        problems.append("scenario items or keys incomplete")
    if not instructions["ar"] or not instructions["en"]:
        problems.append("missing bilingual instructions")
    if variable:
        act["type"] = "scenario"
        category_list = []
    else:
        for item in items:
            item.pop("options")
        category_list = [{"id": iid, "text": t} for iid, t in categories.items()]
    act.update(instructions=instructions, items=items, categories=category_list,
               key=key, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_audio_text_matching(lines, lesson_id):
    """Text fallback for audio matching, with independent application choices."""
    source = [t.strip() for _, t in lines if t.strip()]
    if not any(re.match(r"^lesson_id\s+.*\|\s*audio_text_matching\s*\|", t) for t in source):
        return None
    act = None
    items, key, feedback, ev, bank, cards = [], {}, {}, {}, {}, {}
    used, problems, unparsed = set(), [], []
    instructions = {"ar": "", "en": ""}
    section, card, cur = "", None, None

    def pair(s):
        p = s.split(" / ", 1)
        return {"ar": p[0].strip(), "en": p[1].strip()} if len(p) == 2 and all(x.strip() for x in p) else None

    def finish():
        nonlocal cur
        if cur is None:
            return
        iid = cur["id"]
        ids = [o["id"] for o in cur["options"]]
        if not cur.get("text") or len(ids) < 2 or len(set(ids)) != len(ids) or iid not in key or key[iid][0] not in ids or iid not in feedback or iid not in ev:
            problems.append(f"{iid}: incomplete choice item")
        if "text" in cur:
            items.append(cur)
        cur = None

    for t in source:
        h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*—\s*(.*?)\s*\|\s*(.+)$", t)
        if act is None and h:
            act = {"id": h[1], "lessonId": lesson_id, "type": "matching", "title": {"ar": h[2], "en": h[3]}}
            continue
        if act is None:
            unparsed.append(t)
            continue
        if t.startswith("lesson_id "):
            continue
        m = re.match(r"^(?:تعليمات|التعليمات):\s*(.+)$", t)
        if m:
            instructions["ar"] = m[1]
            continue
        if t.startswith("Instructions:"):
            instructions["en"] = t[13:].strip()
            continue
        if t.startswith("بنك الأوصاف"):
            section = "bank"
            continue
        if t.startswith("بطاقات المادة"):
            section = "cards"
            continue
        if t.startswith("مفاتيح المطابقة"):
            section = "keys"
            continue
        m = re.match(r"^(D\d{2})\s+—\s+(.+)$", t)
        if section == "bank" and m:
            p = pair(m[2])
            if p is None or m[1] in bank:
                problems.append("invalid or duplicate description " + m[1])
            else:
                bank[m[1]] = p
            continue
        if section == "cards":
            if re.fullmatch(r"M\d{2}", t):
                if t in cards:
                    problems.append("duplicate stimulus " + t)
                card = t
                cards.setdefault(card, [])
                continue
            if card is not None:
                cards[card].append(t)
                continue
        m = re.match(rf"^{re.escape(act['id'])}-(I\d{{2}})\s*\|\s*(M\d{{2}})\s*→\s*(D\d{{2}})\s*\|\s*(E\d{{2}}(?:/E\d{{2}})*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*/\s*Correct:\s*(.*?)\s*Retry:\s*(.+)$", t)
        if section == "keys" and m:
            iid, mid, did = m[1], m[2], m[3]
            correct, right = pair(m[5]), pair(m[7])
            if iid in key or mid in used or not cards.get(mid) or did not in bank or correct is None or right is None:
                problems.append(f"{iid}: invalid matching row")
                continue
            used.add(mid)
            text = "\n".join(cards[mid])
            items.append({"id": iid, "text": {"ar": text, "en": text}, "options": [{"id": oid, "text": label} for oid, label in bank.items()], "type": "multiple_choice", "stimulusId": mid})
            key[iid] = [did]
            feedback[iid] = {"correct": {"ar": correct["ar"], "en": right["en"]}, "incorrect": {"ar": m[6], "en": m[8]}}
            ev[iid] = [f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", m[4])]
            continue
        m = re.match(rf"^{re.escape(act['id'])}-(I\d{{2}})\s*\|\s*(O\d+)(?:\s*\|.*)?$", t)
        if m:
            finish()
            section = "choice"
            if m[1] in key:
                problems.append("duplicate item " + m[1])
            cur = {"id": m[1], "options": [], "type": "multiple_choice"}
            continue
        if t.startswith("الإتمام:"):
            finish()
            act["completion"] = t
            continue
        if cur is not None:
            iid = cur["id"]
            m = re.match(r"^([A-Z][A-Z0-9_]*)\s+—\s+(.+)$", t)
            if m:
                p = pair(m[2])
                if p is None:
                    problems.append(f"{iid}: missing bilingual choice")
                else:
                    cur["options"].append({"id": m[1], "text": p})
                continue
            m = re.match(r"^Key\s+([A-Z][A-Z0-9_]*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*/\s*Correct:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}(?:/E\d{2})*)\.?$", t)
            if m:
                if iid in key:
                    problems.append(f"{iid}: duplicate key")
                key[iid] = [m[1]]
                feedback[iid] = {"correct": {"ar": m[2], "en": m[4]}, "incorrect": {"ar": m[3], "en": m[5]}}
                ev[iid] = [f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", m[6])]
                continue
            if "text" not in cur and not t.startswith("Key "):
                p = pair(t)
                if p is not None:
                    cur["text"] = p
                    continue
        unparsed.append(t)
    finish()
    if act is None:
        return None, unparsed, ["audio-text activity header missing"]
    if len(bank) < 2 or len(cards) != len(used) or len(items) <= len(used) or len(items) != len(key):
        problems.append("incomplete matching or application items")
    if not instructions["ar"] or not instructions["en"]:
        problems.append("missing bilingual instructions")
    act.update(instructions=instructions, items=items, key=key, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_keyed_matching(lines, lesson_id):
    """Explicit category bank, item keys/evidence and separate bilingual prompts."""
    source = [t.strip() for _, t in lines if t.strip()]
    if not any(re.match(r"^lesson_id=.*[؛;]\s*type=matching[؛;]", t) for t in source):
        return None
    act = None
    items, bank, key, feedback, ev, problems, unparsed = [], {}, {}, {}, {}, [], []
    cur = None

    def finish():
        nonlocal cur
        if cur is None:
            return
        iid = cur["id"]
        if len(cur["text"]) != 2 or iid not in key or iid not in feedback or iid not in ev or key[iid][0] not in bank:
            problems.append(f"{iid}: incomplete matching item")
        texts = cur["text"] + ["", ""]
        items.append({"id": iid, "text": {"ar": texts[0], "en": texts[1]}})
        cur = None

    for t in source:
        h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*(.*?)\s*\|\s*(.+)$", t)
        if act is None and h:
            act = {"id": h[1], "lessonId": lesson_id, "type": "matching", "title": {"ar": h[2], "en": h[3]}}
            continue
        if act is None:
            unparsed.append(t)
            continue
        if t.startswith("lesson_id="):
            continue
        if cur is None and not bank and re.match(r"^[A-Z][A-Z0-9_]*\s*=", t):
            for part in re.split(r"\s*؛\s*", t):
                m = re.match(r"^([A-Z][A-Z0-9_]*)\s*=\s*(.+?)\s+/\s+(.+)$", part.rstrip("."))
                if not m or m[1] in bank:
                    problems.append("invalid or duplicate matching category")
                else:
                    bank[m[1]] = {"ar": m[2].strip(), "en": m[3].strip()}
            continue
        m = re.match(rf"^{re.escape(act['id'])}-(I\d{{2}})\s*\|\s*(.+)$", t)
        if m:
            finish()
            if m[1] in [i["id"] for i in items]:
                problems.append("duplicate matching item " + m[1])
            cur = {"id": m[1], "text": []}
            continue
        if t.startswith("مفتاح المطابقة:"):
            finish()
            act["completion"] = t
            aggregate = {}
            for iid, target in re.findall(r"\b(I\d{2})=([A-Z][A-Z0-9_]*)\b", t):
                if iid in aggregate:
                    problems.append("duplicate aggregate key")
                aggregate[iid] = [target]
            if aggregate != key:
                problems.append("aggregate matching key disagrees with item keys")
            continue
        if cur is not None:
            iid = cur["id"]
            m = re.match(r"^key=([A-Z][A-Z0-9_]*);\s*evidence=(E\d{2}(?:\s*,\s*E\d{2})*)$", t)
            if m:
                if iid in key:
                    problems.append(f"{iid}: duplicate key")
                key[iid] = [m[1]]
                ev[iid] = [f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", m[2])]
                continue
            m = re.match(r"^صحيح:\s*(.*?)\s*Correct:\s*(.*?)\s*عند الخطأ:\s*(.*?)\s*Retry:\s*(.+)$", t)
            if m:
                if iid in feedback:
                    problems.append(f"{iid}: duplicate feedback")
                feedback[iid] = {"correct": {"ar": m[1], "en": m[2]}, "incorrect": {"ar": m[3], "en": m[4]}}
                continue
            if len(cur["text"]) < 2 and not t.startswith(("key=", "صحيح:")):
                cur["text"].append(t)
                continue
        if cur is None and not bank and "instructions" not in act:
            act["instructions"] = dict(zip(("ar", "en"), split_mixed(t)))
            continue
        unparsed.append(t)
    finish()
    if act is None:
        return None, unparsed, ["missing matching activity header"]
    if len(bank) < 2 or not items or len(key) != len(items) or "completion" not in act:
        problems.append("incomplete matching bank, items or aggregate key")
    if not act.get("instructions", {}).get("ar") or not act.get("instructions", {}).get("en"):
        problems.append("missing bilingual matching instructions")
    act.update(items=items, categories=[{"id": iid, "text": label} for iid, label in bank.items()], key=key, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_private_plan(lines, lesson_id):
    """Explicitly ungraded and untracked fictional plan, with models and template."""
    source = [t.strip() for _, t in lines if t.strip()]
    if not any(re.match(r"^lesson_id=.*[؛;]\s*activity_type=open_task[؛;]", t) for t in source):
        return None
    act = None
    items, feedback, problems, unparsed, evidence = {}, {}, [], [], []
    cur = None
    instruction = {"ar": [], "en": []}

    def split(t):
        return dict(zip(("ar", "en"), split_mixed(t)))

    for t in source:
        h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*(.*?)\s*\|\s*(.+)$", t)
        if act is None and h:
            act = {"id": h[1], "lessonId": lesson_id, "type": "reflection", "private": True, "trackCompletion": False, "title": {"ar": h[2], "en": h[3]}}
            continue
        if act is None:
            unparsed.append(t)
            continue
        if t.startswith("lesson_id="):
            continue
        if t.startswith(("التعليمات:", "فرضيات:")):
            pair = split(t)
            for lang in ("ar", "en"):
                instruction[lang].append(pair[lang])
            continue
        if t.startswith("الخيارات المرجعية:"):
            for lang in ("ar", "en"):
                instruction[lang].append(t)
            evidence = list(dict.fromkeys(f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", t)))
            continue
        m = re.match(r"^(C\d{2})\s*\|\s*(I\d{2})\s*\|\s*((?:O\d+)(?:/O\d+)*)\s*—\s*(.+)$", t)
        if m:
            cur = m[2]
            if cur in items:
                problems.append(f"duplicate plan item {cur}")
            items[cur] = {"id": cur, "text": split(m[4]), "sourceCase": m[1], "objective": m[3]}
            continue
        if t.startswith("نموذج:") and cur is not None:
            if cur in feedback:
                problems.append(f"{cur}: duplicate model")
            m = re.match(r"^نموذج:\s*(.*?)\s*Model:\s*(.+)$", t)
            if not m:
                problems.append(f"{cur}: missing bilingual model")
                continue
            ar, en = m[1], m[2]
            hint = re.match(r"^(.*?)\s*تلميح:\s*(.*?)\s*Hint:\s*(.+)$", en)
            if hint:
                ar += " تلميح: " + hint[2]
                en = hint[1] + " Hint: " + hint[3]
            feedback[cur] = {"correct": {"ar": ar, "en": en}}
            cur = None
            continue
        if t.startswith("قالب الجدول الخاص"):
            pair = _local_text(t)
            for lang in ("ar", "en"):
                instruction[lang].append(pair[lang])
            continue
        if t.startswith("اليوم الافتراضي /"):
            cols = {"ar": [], "en": []}
            for part in t.split(" | "):
                pair = part.split(" / ")
                if len(pair) != 2 or not all(p.strip() for p in pair):
                    problems.append("invalid private template column")
                else:
                    for lang, value in zip(("ar", "en"), pair):
                        cols[lang].append(value.strip())
            for lang in ("ar", "en"):
                instruction[lang].append(" | ".join(cols[lang]))
            continue
        if t.startswith("معايير مراجعة ذاتية"):
            feedback["selfCheck"] = {"correct": split(t)}
            continue
        if t.startswith("تغذية راجعة:"):
            act["completion"] = t
            m = re.match(r"^(.*?)\s*(If the choice.*?)\s*(البدائل الصحيحة:.*?)\s*(Completion mode:.*)$", t)
            if not m:
                problems.append("private plan feedback not placed")
            else:
                feedback["guidance"] = {"correct": {"ar": m[1] + " " + m[3], "en": m[2] + " " + m[4]}}
            continue
        unparsed.append(t)
    if act is None:
        return None, unparsed, ["missing private plan header"]
    if not items or not evidence or "No automated grading, no tracking" not in act.get("completion", ""):
        problems.append("private plan must explicitly be ungraded and untracked")
    for iid, item in items.items():
        model = feedback.get(iid, {}).get("correct", {})
        if not item["text"]["ar"] or not item["text"]["en"] or not model.get("ar") or not model.get("en"):
            problems.append(f"{iid}: missing bilingual private plan prompt or model")
    act.update(items=list(items.values()), key={}, feedback=feedback, evidence=evidence, sourceText=source,
               instructions={lang: "\n".join(parts) for lang, parts in instruction.items()})
    return act, unparsed, problems


def _parse_case_decision_activity(lines, lesson_id):
    """Case studies and text alternatives to decision trees; retain source keys and caveats."""
    source = [t.strip() for _, t in lines if t.strip()]
    mode = None
    for t in source:
        if re.match(r"^lesson_id=.*\|\s*case_study\s*\|", t):
            mode = "case"
        elif re.match(r"^lesson_id=.*;\s*activity_type=decision_tree;", t):
            mode = "decision"
    if mode is None:
        return None
    act, cur = None, None
    items, key, feedback, ev, problems, unparsed, instructions = [], {}, {}, {}, [], [], []

    def finish():
        nonlocal cur
        if cur is None:
            return
        iid = cur["id"]
        ids = [o["id"] for o in cur["options"]]
        if not cur.get("text", {}).get("ar") or not cur.get("text", {}).get("en") or len(ids) < 2 or len(set(ids)) != len(ids) or iid not in key or iid not in feedback or iid not in ev or key[iid][0] not in ids:
            problems.append(f"{iid}: incomplete case item")
        for bi in feedback.get(iid, {}).values():
            if not bi["ar"] or not bi["en"]:
                problems.append(f"{iid}: missing bilingual feedback")
        items.append(cur)
        cur = None

    def pair(t):
        p = t.split(" / ")
        return {"ar": p[0].strip(), "en": p[1].strip()} if len(p) == 2 and all(x.strip() for x in p) else None

    for t in source:
        h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*(.*?)\s*\|\s*(.+)$", t)
        if act is None and h:
            act = {"id": h[1], "lessonId": lesson_id, "type": "scenario", "title": {"ar": h[2], "en": h[3]}}
            continue
        if act is None:
            unparsed.append(t)
            continue
        if t.startswith("lesson_id="):
            continue
        h = re.match(r"^(C\d{2})\s*\|\s*(O\d+)\s*\|\s*(.*?)\s*\|\s*(.+)$", t) if mode == "case" else re.match(rf"^{re.escape(act['id'])}-(I\d{{2}})\s*\|\s*(C\d{{2}})\s*\|\s*(O\d+)$", t)
        if h:
            finish()
            if h[1] in [i["id"] for i in items]:
                problems.append("duplicate item " + h[1])
            cur = {"id": h[1], "objective": h[2] if mode == "case" else h[3], "options": []}
            if mode == "case":
                cur["text"] = {"ar": h[3] + " | " + h[4]}
            else:
                cur["sourceCase"] = h[2]
            continue
        if t.startswith("completion_mode="):
            finish()
            act["completion"] = t
            continue
        if t.startswith("حالة المراجعة:") and "completion" in act:
            act["reviewNote"] = t
            continue
        if cur is None and not items:
            instructions.append(t)
            continue
        if cur is None:
            unparsed.append(t)
            continue
        iid = cur["id"]
        if re.match(r"^[A-Z][A-Z0-9_]*:\s+", t) and iid not in key:
            for part in re.split(r"\s+(?=[A-Z][A-Z0-9_]*:\s+)", t):
                m = re.match(r"^([A-Z][A-Z0-9_]*):\s*(.*?)\s+/\s+(.+)$", part)
                if not m or not m[2].strip() or not m[3].strip():
                    problems.append(f"{iid}: invalid bilingual option")
                else:
                    cur["options"].append({"id": m[1], "text": {"ar": m[2].strip(), "en": m[3].strip()}})
            continue
        m = re.match(r"^(?:Key\s+|المفتاح:\s*)([A-Z][A-Z0-9_]*)(?:\s*\(([^)]+)\))?\.\s*(.*?)\s+(E\d{2}(?:\s*,\s*E\d{2})*)\.*$", t)
        if m:
            if iid in key:
                problems.append(f"{iid}: duplicate key")
            key[iid] = [m[1]]
            if m[2]:
                cur["keyQualifier"] = m[2]
            ev[iid] = [f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", m[4])]
            parts = re.split(r"\s+(?=خطأ:|عند الخطأ(?::|\s))", m[3], maxsplit=1)
            if len(parts) != 2:
                problems.append(f"{iid}: feedback not placed")
                continue
            good = re.sub(r"^صحيح:\s*", "", parts[0])
            bad = re.sub(r"^(?:خطأ:|عند الخطأ:?)\s*", "", parts[1])
            g = re.split(r"\s+Correct:\s*", good, maxsplit=1)
            r = re.split(r"\s+Retry:\s*", bad, maxsplit=1)
            correct = {"ar": g[0].strip(), "en": g[1].strip()} if len(g) == 2 else pair(good)
            incorrect = {"ar": r[0].strip(), "en": r[1].strip()} if len(r) == 2 else pair(bad)
            if correct is None or incorrect is None:
                problems.append(f"{iid}: feedback not bilingual")
            else:
                feedback[iid] = {"correct": correct, "incorrect": incorrect}
            continue
        if not cur.get("text", {}).get("ar"):
            cur.setdefault("text", {})["ar"] = t
            continue
        if not cur["text"].get("en"):
            cur["text"]["en"] = t
            continue
        unparsed.append(t)
    finish()
    if act is None:
        return None, unparsed, ["case activity header missing"]
    if not items or len(items) != len(key) or "completion" not in act or not instructions:
        problems.append("incomplete case activity")
    instruction = "\n".join(instructions)
    act.update(instructions={"ar": instruction, "en": instruction}, items=items, key=key, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_shared_case_bank(lines, lesson_id):
    """Separate case prompts with a common bilingual category bank and ordered key summary."""
    source = [t.strip() for _, t in lines if t.strip()]
    mode = None
    for t in source:
        m = re.match(r"^lesson_id=.*[؛;]\s*(?:activity_)?type=(classification|matching|case_study)[؛;]", t)
        if m:
            mode = m[1]
    if mode is None or not any(re.match(r"^key=[A-Z][A-Z0-9_]*$", t) for t in source):
        return None
    if not any(re.match(r"^(?:المفاتيح|مفتاح)\s+[A-Z](?:/[A-Z])+\b", t) for t in source):
        return None
    act = cur = aggregate = None
    items, bank, key, feedback, ev, problems, unparsed, instructions = [], {}, {}, {}, {}, [], [], []

    def pair(t):
        p = t.split(" / ", 1)
        return {"ar": p[0].strip(), "en": p[1].strip()} if len(p) == 2 and all(x.strip() for x in p) else None

    def finish():
        nonlocal cur
        if cur is None:
            return
        iid = cur["id"]
        if not cur["text"].get("ar") or not cur["text"].get("en") or iid not in key or not ev.get(iid) or key[iid][0] not in bank:
            problems.append(f"{iid}: incomplete shared case")
        for f in ("correct", "incorrect"):
            for lang in ("ar", "en"):
                if not feedback.get(iid, {}).get(f, {}).get(lang):
                    problems.append(f"{iid}: missing {f} {lang}")
        items.append(cur)
        cur = None

    for t in source:
        h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*(?:\||—)\s*(.*?)\s*\|\s*(.+)$", t)
        if act is None and h:
            act = {"id": h[1], "lessonId": lesson_id, "type": "matching" if mode == "matching" else "classification", "title": {"ar": h[2], "en": h[3]}}
            continue
        if act is None:
            unparsed.append(t)
            continue
        h = re.match(rf"^{re.escape(act['id'])}-(I\d{{2}})\s*\|\s*(C\d{{2}})\s*\|\s*(O\d+(?:/O\d+)*)$", t)
        if h:
            finish()
            if h[1] in [i["id"] for i in items]:
                problems.append("duplicate shared case " + h[1])
            cur = {"id": h[1], "sourceCase": h[2], "objective": h[3], "text": {}}
            continue
        m = re.match(r"^(?:المفاتيح|مفتاح)\s+([A-Z](?:/[A-Z])+)\b(.*)$", t)
        if m:
            finish()
            if aggregate is not None:
                problems.append("duplicate ordered summary")
            aggregate = m[1].split("/")
            act["completion"] = t
            continue
        if cur is None and not items and re.match(r"^[A-Z]\s*[:=]\s*", t):
            for p in re.split(r"\s*؛\s*(?=[A-Z]\s*[:=])", t):
                m = re.match(r"^([A-Z])\s*[:=]\s*(.+)$", p)
                bi = pair(m[2]) if m else None
                if bi is None or m[1] in bank:
                    problems.append("invalid or duplicate shared category")
                else:
                    bank[m[1]] = bi
            continue
        if cur is None and not items and aggregate is None:
            instructions.append(t)
            continue
        if cur is None:
            unparsed.append(t)
            continue
        iid = cur["id"]
        m = re.match(r"^key=([A-Z])$", t)
        if m:
            if iid in key:
                problems.append(f"{iid}: duplicate key")
            key[iid] = [m[1]]
            continue
        m = re.match(r"^(?:صحيح\s*/\s*Correct|عند الخطأ\s*/\s*Retry):\s*(.+)$", t)
        if m:
            f = "correct" if t.startswith("صحيح") else "incorrect"
            bi = pair(m[1])
            if bi is None or f in feedback.get(iid, {}):
                problems.append(f"{iid}: invalid or duplicate {f} feedback")
            else:
                feedback.setdefault(iid, {})[f] = bi
            continue
        m = re.match(r"^(صحيح|Correct):\s*(.+)$", t)
        if m:
            lang = "ar" if m[1] == "صحيح" else "en"
            f = feedback.setdefault(iid, {}).setdefault("correct", {})
            if lang in f:
                problems.append(f"{iid}: duplicate correct {lang}")
            f[lang] = m[2]
            continue
        m = re.match(r"^عند الخطأ:\s*(.*?)\s*/\s*Retry:\s*(.+)$", t)
        if m:
            f = feedback.setdefault(iid, {})
            if "incorrect" in f:
                problems.append(f"{iid}: duplicate incorrect feedback")
            f["incorrect"] = {"ar": m[1], "en": m[2]}
            continue
        m = re.match(r"^(?:(?:الدليل\s*/\s*)?Evidence:\s*)?(E\d{2}(?:\s*,\s*E\d{2})*)\.?$", t)
        if m:
            if iid in ev:
                problems.append(f"{iid}: duplicate evidence")
            ev[iid] = [f"{lesson_id}-{e}" for e in re.findall(r"\bE\d{2}\b", m[1])]
            continue
        if iid not in key:
            if "ar" not in cur["text"]:
                cur["text"]["ar"] = t
                continue
            if "en" not in cur["text"]:
                cur["text"]["en"] = t
                continue
        unparsed.append(t)
    finish()
    if act is None:
        return None, unparsed, ["missing shared case header"]
    ordered = [key.get(i["id"], [""])[0] for i in items]
    if aggregate != ordered:
        problems.append("ordered summary disagrees with case keys")
    if len(bank) < 2 or not items or len(key) != len(items) or not instructions:
        problems.append("incomplete shared case activity")
    instruction = "\n".join(instructions)
    act.update(instructions={"ar": instruction, "en": instruction}, items=items, categories=[{"id": iid, "text": label} for iid, label in bank.items()], key=key, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_compact_fasting_activity(lines, lesson_id):
    """Compact bilingual choices and explicitly private self-review plans."""
    source = [t.strip() for _, t in lines if t.strip()]
    mode = None
    for t in source:
        m = re.search(r"(?:^|[؛;]\s*)type=(comparison|timeline|case_study|self_plan)[؛;]", t)
        if m:
            mode = m[1]
    if mode is None or (mode == "case_study" and not any(re.search(r"\skey=[A-Z]\.", t) for t in source)):
        return None
    act = cur = aggregate = None
    model, items, bank, key, feedback, ev, problems, unparsed, instructions = {}, [], {}, {}, {}, {}, [], [], []

    def pair(t):
        p = t.split(" / ", 1)
        return {"ar": p[0].strip(), "en": p[1].strip()} if len(p) == 2 and all(x.strip() for x in p) else None

    def refs(t):
        out = []
        for a, b in re.findall(r"E(\d{2})(?:[–-]E(\d{2}))?", t):
            out.extend(f"{lesson_id}-E{i:02d}" for i in range(int(a), int(b or a) + 1))
        return list(dict.fromkeys(out))

    def finish():
        nonlocal cur
        if cur is None:
            return
        iid = cur["id"]
        if not cur["text"].get("ar") or not cur["text"].get("en"):
            problems.append(f"{iid}: missing bilingual prompt")
        if mode != "self_plan":
            ids = [o["id"] for o in cur["options"]]
            fb = feedback.get(iid, {})
            if len(ids) < 2 or len(ids) != len(set(ids)) or key.get(iid, [""])[0] not in ids or not ev.get(iid) or not fb.get("correct", {}).get("ar") or not (fb.get("correct", {}).get("en") or fb.get("incorrect", {}).get("en")):
                problems.append(f"{iid}: incomplete compact choice")
        items.append(cur)
        cur = None

    for t in source:
        h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*(?:\||—)\s*(.*?)\s*\|\s*(.+)$", t)
        if act is None and h:
            act = {"id": h[1], "lessonId": lesson_id, "type": "reflection" if mode == "self_plan" else "scenario", "title": {"ar": h[2], "en": h[3]}}
            if mode == "self_plan":
                act.update(private=True, trackCompletion=False)
            continue
        if act is None:
            unparsed.append(t)
            continue
        if mode == "self_plan":
            m = re.match(r"^(I\d{2})\s*\|\s*(O\d+)\s*\|\s*(.*?)\s+نموذج:\s*(.+)$", t)
            if m:
                bi = pair(m[3])
                if bi is None or m[1] in [i["id"] for i in items]:
                    problems.append("invalid or duplicate plan item")
                else:
                    items.append({"id": m[1], "objective": m[2], "text": bi})
                    feedback[m[1]] = {"correct": {"ar": m[4], "en": ""}}
                continue
            m = re.match(r"^(نموذج كامل AR|Model EN):\s*(.+)$", t)
            if m:
                lang = "en" if m[1] == "Model EN" else "ar"
                if lang in model:
                    problems.append("duplicate full plan model")
                model[lang] = m[2]
                continue
            if t.startswith("معايير المراجعة الذاتية / self-check:"):
                act.update(completion=t, evidence=refs(t))
                continue
            if not items:
                instructions.append(t)
                continue
            unparsed.append(t)
            continue
        m = re.match(r"^(?:مهمة مفتوحة غير محسوبة:.*?\s+)?المفاتيح\s+([A-Z](?:/[A-Z])+)\b(.*)$", t)
        if m:
            finish()
            aggregate = m[1].split("/")
            act["completion"] = t
            continue
        h = re.match(rf"^(?:{re.escape(act['id'])}-)?(I\d{{2}})\s*\|\s*(?:(C\d{{2}}(?:/C\d{{2}})*)\s*\|\s*)?(O\d+)\s*[:|]\s*(.+)$", t)
        if h:
            finish()
            if h[1] in [i["id"] for i in items]:
                problems.append("duplicate compact item " + h[1])
            parts = re.split(r"\s+key=", h[4], maxsplit=1)
            cur = {"id": h[1], "objective": h[3], "text": pair(parts[0]) or {}, "options": []}
            if h[2]:
                cur["sourceCase"] = h[2]
            if mode == "case_study" and len(parts) == 2:
                cur["options"] = list(bank.values())
                t = "key=" + parts[1]
            else:
                continue
        m = re.match(r"^(.*?)\s+(A=.+)$", t)
        if cur is None and not items and mode == "case_study" and m:
            instructions.append(m[1])
            for p in re.split(r"\s*؛\s*(?=[A-Z]=)", m[2]):
                o = re.match(r"^([A-Z])=(.+)$", p)
                bi = pair(o[2]) if o else None
                if bi is None or o[1] in bank:
                    problems.append("invalid compact category")
                else:
                    bank[o[1]] = {"id": o[1], "text": bi}
            continue
        if cur is None and not items:
            instructions.append(t)
            continue
        if cur is None:
            unparsed.append(t)
            continue
        iid = cur["id"]
        m = re.match(r"^(.*?)\bkey=([A-Z])\.\s*(.*?)\s+(E\d{2}(?:(?:,|[–-])E\d{2})*)\.?$", t)
        if m:
            if iid in key:
                problems.append(f"{iid}: duplicate key")
            if m[1].strip():
                for p in re.split(r"\s*؛\s*(?=[A-Z](?:[: ]))", m[1].strip()):
                    o = re.match(r"^([A-Z]):?\s+(.+)$", p)
                    bi = pair(o[2]) if o else None
                    if bi is None and o and re.fullmatch(r"T\d{2}/T\d{2}\.?", o[2]):
                        bi = {"ar": o[2], "en": o[2]}
                    if bi is None:
                        problems.append(f"{iid}: invalid compact option")
                    else:
                        cur["options"].append({"id": o[1], "text": bi})
            key[iid], ev[iid] = [m[2]], refs(m[4])
            body = re.sub(r"^(?:صحيح|صواب):\s*", "", m[3])
            parts = re.split(r"\s+(?=(?:خطأ|Correct|Retry):)", body)
            fb = {"correct": {"ar": parts.pop(0).strip(), "en": ""}}
            for p in parts:
                f = re.match(r"^(خطأ|Correct|Retry):\s*(.+)$", p)
                if not f:
                    problems.append(f"{iid}: feedback not placed")
                    continue
                field = "correct" if f[1] == "Correct" else "incorrect"
                lang = "ar" if f[1] == "خطأ" else "en"
                dst = fb.setdefault(field, {})
                if dst.get(lang):
                    problems.append(f"{iid}: duplicate feedback")
                dst[lang] = f[2]
            if "incorrect" in fb:
                for lang in ("ar", "en"):
                    fb["incorrect"].setdefault(lang, "")
            feedback[iid] = fb
            continue
        unparsed.append(t)
    finish()
    if act is None:
        return None, unparsed, ["missing compact activity title"]
    if not items or not instructions or "completion" not in act:
        problems.append("incomplete compact activity")
    if mode == "self_plan":
        if not model.get("ar") or not model.get("en") or not act.get("evidence"):
            problems.append("incomplete private plan model or evidence")
        else:
            feedback["fullModel"] = {"correct": model}
        act["key"] = []
    else:
        if aggregate != [key.get(i["id"], [""])[0] for i in items]:
            problems.append("ordered summary disagrees with compact keys")
        act.update(key=key, itemEvidence=ev)
    instruction = "\n".join(instructions)
    act.update(instructions={"ar": instruction, "en": instruction}, items=items, feedback=feedback, sourceText=source)
    return act, unparsed, problems


def _parse_plain_category_activity(lines, lesson_id):
    """Plain paragraph classification, with explicit per-item and aggregate keys."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.match(rf"^({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*(.*?)\s*\|\s*v[\d.]+\s*\|.*$", source[0])
    if not h or "تصنيف" not in h[2] or "classification" not in h[2]:
        return None
    if not any(re.match(r"^F\d{2}\s+.+ / .+$", t) for t in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    title = pair(h[2])
    if title is None:
        return None
    act = {"id": h[1], "lessonId": lesson_id, "type": "classification", "title": title}
    cats, items, key, feedback, ev = {}, {}, {}, {}, {}
    problems, unparsed, pre, footer = [], [], [], []
    summary = None
    for t in source[1:]:
        m = re.match(r"^(F\d{2})\s+(.+)$", t)
        if m:
            if items:
                problems.append("category after item")
            bi = pair(m[2])
            if bi is None or m[1] in cats:
                problems.append("invalid or duplicate category " + m[1])
            else:
                cats[m[1]] = bi
            continue
        m = re.match(r"^(I\d{2})\s+(.+?)\s+key\s+(F\d{2})\s+(E\d{2}(?:\s*[/,،–-]\s*E\d{2})*)\.\s*(?:صحيح|صواب):\s*(.+?)\s+Correct:\s*(.+?)\s+خطأ:\s*(.+?)\s+Incorrect:\s*(.+)$", t)
        if m:
            ident = m[1]
            if ident in items or summary is not None:
                problems.append("duplicate or late item " + ident)
            bi = pair(m[2])
            if bi is None:
                problems.append("invalid bilingual item " + ident)
                unparsed.append(t)
                continue
            items[ident], key[ident] = bi, [m[3]]
            if m[3] not in cats:
                problems.append(f"unknown category {m[3]} for {ident}")
            refs = []
            for a, b in re.findall(r"E(\d{2})(?:\s*[–-]\s*E(\d{2}))?", m[4]):
                start, end = int(a), int(b or a)
                if start > end:
                    problems.append("invalid evidence range for " + ident)
                refs.extend(f"{lesson_id}-E{n:02d}" for n in range(start, end + 1))
            ev[ident] = list(dict.fromkeys(refs))
            feedback[ident] = {"correct": {"ar": m[5].strip(), "en": m[6].strip()},
                               "incorrect": {"ar": m[7].strip(), "en": m[8].strip()}}
            continue
        m = re.match(r"^completion formative[؛;]\s*keys\s+(F\d{2}(?:/F\d{2})*)\.", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate activity key")
            summary = m[1].split("/")
            footer.append(t)
            continue
        if re.match(r"^[IF]\d{2}\b", t):
            problems.append("unread classification row: " + t[:60])
            unparsed.append(t)
            continue
        if not items:
            pre.append(t)
        else:
            unparsed.append(t)
    if len(cats) < 2 or not items or not pre:
        problems.append("incomplete classification activity")
    if summary != [v[0] for v in key.values()]:
        problems.append("aggregate activity key disagrees with item keys")
    act["items"] = [{"id": k, "text": v} for k, v in items.items()]
    act["categories"] = [{"id": k, "text": v} for k, v in cats.items()]
    instructions = "\n".join(pre)
    act["instructions"] = {"ar": instructions, "en": instructions}
    act["key"], act["feedback"], act["itemEvidence"] = key, feedback, ev
    act["sourceText"] = source
    if footer:
        act["completion"] = "\n".join(footer)
    return act, unparsed, problems


def _parse_prose_category_activity(lines, lesson_id):
    """Explicit F## category bank and prose items, retaining the unscored source footer."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*([^|]+?)\s*\|\s*([^|]+)", source[0])
    if not h:
        return None
    bank_re = re.compile(r"^(?:الفئات\s*/\s*(?:Categories|targets)|خيارات التصنيف لكل بند):\s*(.*)$")
    inline_bank_re = re.compile(r"^(تعليمات:.*?)\s+الفئات:\s*(F\d{2}\s+.+)$")
    short_bank_re = re.compile(r"^(?:(?:العقد|فئات)\s+)?(F\d{2}\s+.+[؛;]\s*F\d{2}\s+.+)$")
    if not any(bank_re.match(t) or inline_bank_re.match(t) or short_bank_re.match(t) for t in source) or not any(re.match(r"^I\d{2}\s+.+\s+key\s+F\d{2}\.", t) for t in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    act = {"id": h[1], "lessonId": lesson_id, "type": "classification", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
    cats, items, key, feedback, ev = {}, {}, {}, {}, {}
    problems, unparsed, pre = [], [], []
    summary = None

    def add(row):
        m = re.fullmatch(r"(F\d{2})\s+(.+)", row.strip())
        if not m:
            problems.append("unread category row")
            return
        bi = pair(m[2])
        if bi is None or m[1] in cats:
            problems.append("invalid or duplicate category " + m[1])
        else:
            cats[m[1]] = bi

    for t in source[1:]:
        short = short_bank_re.match(t)
        if short:
            if items or cats:
                problems.append("duplicate or late category bank")
            for row in re.split(r"\s*[؛;]\s*(?=F\d{2}\s)", short[1]):
                add(row)
            continue
        inline = inline_bank_re.match(t)
        if inline:
            if items or cats:
                problems.append("duplicate or late category bank")
            pre.append(inline[1].strip())
            for row in re.split(r"\s*[؛;]\s*(?=F\d{2}\s)", inline[2]):
                add(row)
            continue
        m = bank_re.match(t)
        if m:
            if items or cats:
                problems.append("duplicate or late category bank")
            bank = m[1]
            n = re.fullmatch(r"(.*?)(\s+اختر الإجابة بحسب العبارة.*)", bank)
            if n:
                bank = n[1]
                pre.append(n[2].strip())
            if bank:
                for row in re.split(r"\s*[؛;]\s*(?=F\d{2}\s)", bank):
                    add(row)
            continue
        if re.match(r"^F\d{2}\s", t):
            if items:
                problems.append("category after item")
            add(t)
            continue
        m = re.fullmatch(r"(I\d{2})\s+(.+?)\s+key\s+(F\d{2})\.\s*(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+)", t)
        if m:
            ident = m[1]
            if ident in items or summary is not None:
                problems.append("duplicate or late item " + ident)
            bi = pair(m[2])
            if bi is None:
                problems.append("invalid bilingual item " + ident)
                unparsed.append(t)
                continue
            items[ident], key[ident] = bi, [m[3]]
            if m[3] not in cats:
                problems.append(f"unknown category {m[3]} for {ident}")
            refs = []
            for a, b in re.findall(r"(?<![A-Za-z0-9-])E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?(?![0-9])", " ".join(m.groups()[3:])):
                start, end = int(a), int(b or a)
                if start > end:
                    problems.append("invalid evidence range for " + ident)
                refs.extend(f"{lesson_id}-E{n:02d}" for n in range(start, end + 1))
            ev[ident] = list(dict.fromkeys(refs))
            if not ev[ident]:
                problems.append("missing evidence for " + ident)
            feedback[ident] = {"correct": {"ar": m[4].strip(), "en": m[5].strip()},
                               "incorrect": {"ar": m[6].strip(), "en": m[7].strip()}}
            continue
        m = re.match(r"^(?:المفتاح|مفتاح)\s+(F\d{2}(?:/F\d{2})*)(?:[.;؛،]|\s|$)", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate activity key")
            summary = m[1].split("/")
            act["completion"] = t
            continue
        if re.match(r"^[IF]\d{2}\b", t):
            problems.append("unread classification row: " + t[:60])
            unparsed.append(t)
            continue
        if not items:
            pre.append(t)
        else:
            unparsed.append(t)
    if len(cats) < 2 or not items or not pre:
        problems.append("incomplete classification activity")
    if summary != [v[0] for v in key.values()]:
        problems.append("aggregate activity key disagrees with item keys")
    act["items"] = [{"id": k, "text": v} for k, v in items.items()]
    act["categories"] = [{"id": k, "text": v} for k, v in cats.items()]
    instructions = "\n".join(pre)
    act["instructions"] = {"ar": instructions, "en": instructions}
    act["key"], act["feedback"], act["itemEvidence"] = key, feedback, ev
    act["sourceText"] = source
    return act, unparsed, problems


def _parse_pipe_simulation_activity(lines, lesson_id):
    """Pipe-separated per-item options in explicitly keyed teaching simulations."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*([^|]+?)\s*\|\s*([^|]+)", source[0])
    if not h or not any(re.match(r"^I\d{2}:?\s+.+\s+O\d{2}\s+.+\s+\|\s+O\d{2}\s+.+\.\s+key\s+O\d{2}\.", t) for t in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    act = {"id": h[1], "lessonId": lesson_id, "type": "scenario", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
    items, key, feedback, ev = [], {}, {}, {}
    problems, unparsed, pre, footer = [], [], [], []
    summary = None
    for t in source[1:]:
        m = re.fullmatch(r"(I\d{2}):?\s+(.+?)\s+(O\d{2}\s+.*?)\.\s+key\s+(O\d{2})\.\s*(?:الصواب|صواب|صحيح)\s*:?\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:\s*(?:/|,|،|–|-)\s*E?\d{2})*)\.", t)
        if m:
            ident, prompt = m[1], pair(m[2])
            if ident in key or summary is not None:
                problems.append("duplicate or late simulation item " + ident)
            opts, seen = [], set()
            for part in re.split(r"\s*\|\s*(?=O\d{2}\s)", m[3]):
                o = re.fullmatch(r"(O\d{2})\s+(.+)", part)
                if not o:
                    problems.append(f"{ident}: invalid option row")
                    continue
                value = o[2].strip()
                bi = {"ar": value, "en": value} if re.fullmatch(r"\d+(?:[,.]\d+)*%?", value) else pair(value)
                if bi is None or o[1] in seen:
                    problems.append(f"{ident}: invalid or duplicate option")
                    continue
                seen.add(o[1])
                opts.append({"id": o[1], "text": bi})
            if prompt is None or len(opts) < 2 or m[4] not in seen:
                problems.append(f"{ident}: incomplete simulation item")
            items.append({"id": ident, "text": prompt or {"ar": "", "en": ""}, "options": opts})
            key[ident] = [m[4]]
            feedback[ident] = {"correct": {"ar": m[5].strip(), "en": m[6].strip()}, "incorrect": {"ar": m[7].strip(), "en": m[8].strip()}}
            found = []
            for a, b in re.findall(r"E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?", m[9]):
                start, end = int(a), int(b or a)
                if start > end:
                    problems.append(f"{ident}: reversed evidence range")
                found.extend(f"{lesson_id}-E{n:02d}" for n in range(start, end + 1))
            ev[ident] = list(dict.fromkeys(found))
            continue
        m = re.match(r"^(?:المفتاح|مفتاح)\s*:?\s*(O\d{2}(?:/O\d{2})*)(?:[.;؛]|\s|$)", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate simulation key")
            summary = m[1].split("/")
            footer.append(t)
            continue
        if t.startswith("مهمة مفتوحة:") and items:
            footer.append(t)
            continue
        if re.match(r"^I\d{2}\b", t):
            problems.append("unread simulation item: " + t[:60])
            unparsed.append(t)
            continue
        if not items:
            pre.append(t)
        else:
            unparsed.append(t)
    if not items or not pre:
        problems.append("incomplete simulation activity")
    if summary != [v[0] for v in key.values()]:
        problems.append("aggregate simulation key disagrees with item keys")
    instructions = "\n".join(pre)
    act.update(instructions={"ar": instructions, "en": instructions}, items=items, key=key, feedback=feedback, itemEvidence=ev, completion="\n".join(footer), sourceText=source)
    return act, unparsed, problems


def _parse_inline_key_comparison(lines, lesson_id):
    """Inline letter options with explicit key and source feedback, without inferred translation."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*(?:—|\|)\s*(.*?)\s*\|\s*([^|]+)", source[0])
    if not h or not any(re.search(r"(?:^|[؛;]\s*)type=comparison[؛;]", t) for t in source) or not any(re.match(r"^I\d{2}\s*\|.*\skey=[A-Z]؛\s*A=", t) for t in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    act = {"id": h[1], "lessonId": lesson_id, "type": "scenario", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
    items, key, feedback, ev = [], {}, {}, {}
    problems, unparsed, pre = [], [], []
    summary = None
    for t in source[1:]:
        m = re.fullmatch(r"(I\d{2})\s*\|\s*(O\d+)\s*\|\s*(.*?)\s+key=([A-Z])؛\s*(.*?)\.\s*((?:الصحيح|صحيح|صواب):\s*.*?)\s+(E\d{2}(?:\s*(?:,|/|–|-)\s*E\d{2})*)\.", t)
        if m:
            ident, prompt = m[1], pair(m[3])
            opts, seen = [], set()
            if ident in key or summary is not None:
                problems.append("duplicate or late comparison item " + ident)
            for part in re.split(r"\s*;\s*(?=[A-Z]=)", m[5]):
                o = re.fullmatch(r"([A-Z])=(.+)", part)
                if not o:
                    problems.append(f"{ident}: invalid option row")
                    continue
                bi = pair(o[2])
                if bi is None or o[1] in seen:
                    problems.append(f"{ident}: invalid or duplicate option")
                    continue
                seen.add(o[1])
                opts.append({"id": o[1], "text": bi})
            if prompt is None or len(opts) < 2 or m[4] not in seen:
                problems.append(f"{ident}: incomplete comparison item")
            items.append({"id": ident, "objective": m[2], "text": prompt or {"ar": "", "en": ""}, "options": opts})
            key[ident] = [m[4]]
            parts = re.split(r"\s+(?=(?:الخطأ|خطأ):)", m[6], maxsplit=1)
            good = re.sub(r"^(?:الصحيح|صحيح|صواب):\s*", "", parts[0])
            feedback[ident] = {"correct": pair(good) or {"ar": good.strip(), "en": ""}}
            if len(parts) == 2:
                bad = re.sub(r"^(?:الخطأ|خطأ):\s*", "", parts[1])
                feedback[ident]["incorrect"] = pair(bad) or {"ar": bad.strip(), "en": ""}
            found = []
            for a, b in re.findall(r"E(\d{2})(?:\s*[–-]\s*E(\d{2}))?", m[7]):
                start, end = int(a), int(b or a)
                if start > end:
                    problems.append(f"{ident}: reversed evidence range")
                found.extend(f"{lesson_id}-E{n:02d}" for n in range(start, end + 1))
            ev[ident] = list(dict.fromkeys(found))
            continue
        m = re.match(r"^(?:مهمة مفتوحة:.*?\s+)?المفاتيح\s+([A-Z](?:/[A-Z])+)\.", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate comparison key")
            summary = m[1].split("/")
            act["completion"] = t
            continue
        if re.match(r"^I\d{2}\b", t):
            problems.append("unread comparison item")
            unparsed.append(t)
            continue
        if not items:
            pre.append(t)
        else:
            unparsed.append(t)
    if not items or not pre:
        problems.append("incomplete comparison activity")
    if summary != [v[0] for v in key.values()]:
        problems.append("aggregate comparison key disagrees with item keys")
    instructions = "\n".join(pre)
    act.update(instructions={"ar": instructions, "en": instructions}, items=items, key=key, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_shared_prose_case_options(lines, lesson_id):
    """A declared shared case bank with explicit per-item and aggregate keys."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*([^|]+?)\s*\|\s*([^|]+)", source[0])
    if not h or not any(re.match(r"^الحالات\s*/\s*cases:\s*C\d{2}\s", t) for t in source) or not any(re.match(r"^I\d{2}\s+.+\s+options\s+C\d{2}(?:/C\d{2})+;\s+key\s+C\d{2}\.", t) for t in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    act = {"id": h[1], "lessonId": lesson_id, "type": "scenario", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
    bank, keys, feedback, ev = {}, {}, {}, {}
    items, problems, unparsed, pre = [], [], [], []
    declared = summary = None
    for t in source[1:]:
        m = re.fullmatch(r"الحالات\s*/\s*cases:\s*(C\d{2}\s+.+)", t)
        if m:
            if bank or items:
                problems.append("duplicate or late case bank")
            for row in re.split(r"\s+(?=C\d{2}\s)", m[1]):
                r = re.fullmatch(r"(C\d{2})\s+(.+)", row)
                if not r:
                    problems.append("invalid case row")
                    continue
                bi = pair(r[2])
                if bi is None or r[1] in bank:
                    problems.append("invalid or duplicate case " + r[1])
                    continue
                bank[r[1]] = {"id": r[1], "text": bi}
            continue
        m = re.fullmatch(r"(I\d{2})\s+(.+?)(?:\s+options\s+(C\d{2}(?:/C\d{2})+);\s*|\s+)key\s+(C\d{2})\.\s*(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:/E\d{2})*)\.", t)
        if m:
            ident = m[1]
            if ident in keys or summary is not None:
                problems.append("duplicate or late case item " + ident)
            if m[3]:
                ids = m[3].split("/")
                if declared is not None and ids != declared:
                    problems.append("inconsistent shared case options")
                declared = ids
                if ids != list(bank):
                    problems.append("declared case options disagree with bank")
            bi = pair(m[2])
            if bi is None or declared is None or m[4] not in declared or m[4] not in bank:
                problems.append(f"{ident}: incomplete case item")
            items.append({"id": ident, "text": bi or {"ar": "", "en": ""}, "options": list(bank.values())})
            keys[ident] = [m[4]]
            feedback[ident] = {"correct": {"ar": m[5].strip(), "en": m[6].strip()}, "incorrect": {"ar": m[7].strip(), "en": m[8].strip()}}
            ev[ident] = list(dict.fromkeys(f"{lesson_id}-{e}" for e in m[9].split("/")))
            continue
        m = re.match(r"^المفاتيح\s+(C\d{2}(?:/C\d{2})+)\.", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate case key")
            summary = m[1].split("/")
            act["completion"] = t
            continue
        if re.match(r"^[IC]\d{2}\b", t):
            problems.append("unread case row")
            unparsed.append(t)
            continue
        if not items:
            pre.append(t)
        else:
            unparsed.append(t)
    if len(bank) < 2 or not items or not pre or declared is None:
        problems.append("incomplete shared case activity")
    if summary != [v[0] for v in keys.values()]:
        problems.append("aggregate case key disagrees with item keys")
    instructions = "\n".join(pre)
    act.update(instructions={"ar": instructions, "en": instructions}, items=items, key=keys, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_prose_matching_activity(lines, lesson_id):
    """Matching with distinct item/target sections, explicit mapping and keyed feedback."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*([^|]+?)\s*\|\s*([^|]+)", source[0])
    if not h or "البطاقات / items:" not in source or "الفئات / targets:" not in source or not any(re.match(r"^المفتاح\s+I\d{2}:T\d{2}", s) for s in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    act = {"id": h[1], "lessonId": lesson_id, "type": "matching", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
    items, bank, key, feedback, ev = {}, {}, {}, {}, {}
    problems, unparsed, pre, footer = [], [], [], []
    phase = 0
    for t in source[1:]:
        if t == "البطاقات / items:":
            if phase != 0:
                problems.append("unexpected items section")
            phase = 1
            continue
        if t == "الفئات / targets:":
            if phase != 1:
                problems.append("unexpected targets section")
            phase = 2
            continue
        m = re.fullmatch(r"المفتاح\s+((?:I\d{2}:T\d{2})(?:\s+I\d{2}:T\d{2})*)\.(.*)", t)
        if m:
            if phase != 2 or key:
                problems.append("unexpected or duplicate matching key")
            for p in m[1].split():
                ident, target = p.split(":", 1)
                if ident in key:
                    problems.append("duplicate matching key " + ident)
                key[ident] = [target]
            footer.append(t)
            phase = 3
            continue
        if t == "التغذية الراجعة:":
            if phase != 3:
                problems.append("unexpected feedback section")
            phase = 4
            continue
        if phase in (1, 2):
            m = re.fullmatch(r"(I\d{2})\s+(.+)" if phase == 1 else r"(T\d{2})\s+(.+)", t)
            if not m:
                unparsed.append(t)
                continue
            bi = pair(m[2])
            if bi is None or m[1] in items or m[1] in bank:
                problems.append("invalid or duplicate matching row " + m[1])
                continue
            (items if phase == 1 else bank)[m[1]] = bi
            continue
        m = re.fullmatch(r"(I\d{2})\s+(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:/E\d{2})*)\.", t)
        if phase == 4 and m:
            ident = m[1]
            if ident in feedback:
                problems.append("duplicate feedback " + ident)
            feedback[ident] = {"correct": {"ar": m[2].strip(), "en": m[3].strip()}, "incorrect": {"ar": m[4].strip(), "en": m[5].strip()}}
            ev[ident] = list(dict.fromkeys(f"{lesson_id}-{e}" for e in m[6].split("/")))
            continue
        if phase == 4 and t.startswith("مهمة مفتوحة:"):
            footer.append(t)
            phase = 5
            continue
        if phase == 0:
            pre.append(t)
        else:
            unparsed.append(t)
    if len(bank) < 2 or not items or not pre or phase < 4:
        problems.append("incomplete prose matching activity")
    for ident in items:
        if ident not in key or ident not in feedback or ident not in ev or key[ident][0] not in bank:
            problems.append("incomplete matching item " + ident)
    for ident in dict.fromkeys(list(key) + list(feedback)):
        if ident not in items:
            problems.append("unknown matching item " + ident)
    instructions = "\n".join(pre)
    act.update(items=[{"id": k, "text": v} for k, v in items.items()], categories=[{"id": k, "text": v} for k, v in bank.items()],
               instructions={"ar": instructions, "en": instructions}, key=key, feedback=feedback, itemEvidence=ev, completion="\n".join(footer), sourceText=source)
    return act, unparsed, problems


def _parse_space_simulation_activity(lines, lesson_id):
    """Explicit inline choice codes and source feedback; share only literal arithmetic."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*([^|]+?)\s*\|\s*([^|]+)", source[0])
    if not h or not any(re.match(r"^I\d{2}\s+[^|]+\s+O01\s+[^|]+\s+O02\s+[^|]+\.\s+key\s+O\d{2}[.:]", s) for s in source):
        return None

    def pair(t):
        parts = [p.strip() for p in t.split(" / ")]
        return {"ar": parts[0], "en": parts[1]} if len(parts) == 2 and all(parts) else None

    act = {"id": h[1], "lessonId": lesson_id, "type": "scenario", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
    items, keys, feedback, ev = [], {}, {}, {}
    problems, unparsed, pre = [], [], []
    summary = None
    for t in source[1:]:
        m = re.fullmatch(r"(I\d{2})\s+(.+?)\s+(O01\s+[^|]+?)\.\s+key\s+(O\d{2})[.:]\s*(.+)", t)
        if m:
            ident, prompt = m[1], pair(m[2])
            opts, seen = [], set()
            if ident in keys or summary is not None:
                problems.append("duplicate or late simulation item " + ident)
            for part in re.split(r"\s+(?=O\d{2}\s)", m[3]):
                o = re.fullmatch(r"(O\d{2})\s+(.+)", part)
                if not o:
                    problems.append(f"{ident}: invalid option row")
                    continue
                value = o[2].strip()
                bi = {"ar": value, "en": value} if re.fullmatch(r"\d+(?:[,.]\d+)*%?", value) else pair(value)
                if bi is None or o[1] in seen:
                    problems.append(f"{ident}: invalid or duplicate option")
                    continue
                seen.add(o[1])
                opts.append({"id": o[1], "text": bi})
            if prompt is None or len(opts) < 2 or m[4] not in seen:
                problems.append(f"{ident}: incomplete simulation item")
            items.append({"id": ident, "text": prompt or {"ar": "", "en": ""}, "options": opts})
            keys[ident] = [m[4]]
            body = m[5]
            ev[ident] = list(dict.fromkeys(f"{lesson_id}-{e}" for e in re.findall(r"(?<![A-Za-z0-9-])E\d{2}(?!\d)", body)))
            if not ev[ident]:
                problems.append(f"{ident}: missing evidence")
            body = re.sub(r"\s+E\d{2}(?:/E\d{2})*\.$", "", body)
            fb = re.fullmatch(r"(.*?)\s+(?:الخطأ|خطأ):\s*(.*?)\s+Retry:\s*(.+)", body)
            if not fb:
                problems.append(f"{ident}: unplaced feedback")
                continue
            good = re.sub(r"^(?:الصواب|صواب|صحيح)\s*:?\s*", "", fb[1])
            parts = re.split(r"\s+Correct\s*:?\s+", good, maxsplit=1)
            ar, en = parts[0].strip(), parts[1].strip() if len(parts) > 1 else ""
            if not en and re.fullmatch(r"[\d,.+\-×÷/=()\s]+[.]?", ar):
                en = ar
            if not ar:
                problems.append(f"{ident}: missing correct feedback")
            feedback[ident] = {"correct": {"ar": ar, "en": en}, "incorrect": {"ar": fb[2].strip(), "en": fb[3].strip()}}
            continue
        m = re.match(r"^(?:المفتاح|مفتاح)\s+(O\d{2}(?:/O\d{2})+)\.", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate simulation key")
            summary = m[1].split("/")
            act["completion"] = t
            continue
        if re.match(r"^I\d{2}\b", t):
            problems.append("unread simulation item")
            unparsed.append(t)
            continue
        if not items:
            pre.append(t)
        else:
            unparsed.append(t)
    if not items or not pre:
        problems.append("incomplete simulation activity")
    if summary != [v[0] for v in keys.values()]:
        problems.append("aggregate simulation key disagrees with item keys")
    instructions = "\n".join(pre)
    act.update(instructions={"ar": instructions, "en": instructions}, items=items, key=keys, feedback=feedback, itemEvidence=ev, sourceText=source)
    return act, unparsed, problems


def _parse_timeline_choice_banks(lines, lesson_id):
    """Keep the explicitly labeled timeline date and classification banks separate."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*([^|]+?)\s*\|\s*([^|]+)", source[0])
    if not h or not any("| timeline/classification |" in s for s in source) or not any(s.startswith("خيارات التواريخ T01 ") for s in source):
        return None
    act = {"id": h[1], "lessonId": lesson_id, "type": "scenario", "title": {"ar": h[2].strip(), "en": h[3].strip()}}
    banks = {"T": {}, "F": {}}
    items, problems, unparsed, pre, footer = [], [], [], [], []
    keys, feedback, ev, cases = {}, {}, {}, set()
    summary = None
    for t in source[1:]:
        m = re.fullmatch(r"خيارات التواريخ\s+(T\d{2}\s+.+?)\.\s+فئات\s+(F\d{2}\s+.+)\.", t)
        if m:
            if items or banks["T"] or banks["F"]:
                problems.append("duplicate or late timeline banks")
            for prefix, bank in (("T", m[1]), ("F", m[2])):
                for row in re.split(r"\s*،\s*(?=[TF]\d{2}\s)", bank):
                    r = re.fullmatch(r"([TF]\d{2})\s+([^/]+)/([^/]+)", row)
                    if not r or r[1][0] != prefix or r[1] in banks[prefix]:
                        problems.append("invalid timeline option")
                        continue
                    banks[prefix][r[1]] = {"id": r[1], "text": {"ar": r[2].strip(), "en": r[3].strip()}}
            continue
        m = re.fullmatch(r"(C\d{2}):\s+.+", t)
        if not items and m:
            if m[1] in cases:
                problems.append("duplicate timeline case " + m[1])
            cases.add(m[1])
            pre.append(t)
            continue
        m = re.fullmatch(r"(I\d{2})\s+(C\d{2}):\s*(.+?؟)\s+(.+?\?)\s+([TF]\d{2})\.\s*(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:/E\d{2})*)\.", t)
        if m:
            ident, target = m[1], m[5]
            bank = banks[target[0]]
            if ident in keys or summary is not None:
                problems.append("duplicate or late timeline item " + ident)
            if m[2] not in cases or target not in bank or len(bank) < 2:
                problems.append("incomplete timeline item " + ident)
            items.append({"id": ident, "text": {"ar": m[2] + ": " + m[3].strip(), "en": m[2] + ": " + m[4].strip()}, "options": list(bank.values())})
            keys[ident] = [target]
            feedback[ident] = {"correct": {"ar": m[6].strip(), "en": m[7].strip()}, "incorrect": {"ar": m[8].strip(), "en": m[9].strip()}}
            ev[ident] = list(dict.fromkeys(f"{lesson_id}-{e}" for e in m[10].split("/")))
            continue
        m = re.fullmatch(r"مفتاح ثابت\s+((?:I\d{2}:[TF]\d{2})(?:\s+I\d{2}:[TF]\d{2})*)[؛.](.*)", t)
        if m:
            if summary is not None:
                problems.append("duplicate aggregate timeline key")
            summary = {}
            for p in m[1].split():
                ident, target = p.split(":", 1)
                if ident in summary:
                    problems.append("duplicate aggregate timeline item " + ident)
                summary[ident] = [target]
            footer.append(t)
            continue
        if summary is not None and t.startswith("مهمة مفتوحة:"):
            footer.append(t)
            continue
        if re.match(r"^[ICTF]\d{2}\b", t):
            problems.append("unread timeline row")
            unparsed.append(t)
            continue
        if not items:
            pre.append(t)
        else:
            unparsed.append(t)
    if not items or not pre or not cases or len(banks["T"]) < 2 or len(banks["F"]) < 2:
        problems.append("incomplete timeline activity")
    if summary is None or list(summary.items()) != list(keys.items()):
        problems.append("aggregate timeline key disagrees with item keys")
    instructions = "\n".join(pre)
    act.update(instructions={"ar": instructions, "en": instructions}, items=items, key=keys, feedback=feedback, itemEvidence=ev, completion="\n".join(footer), sourceText=source)
    return act, unparsed, problems


def _parse_ethics_letter_cases(lines, lesson_id):
    """Preserve the explicitly keyed fictional cases and ungraded open model."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*(.+?)\s*/\s*(Fictional case analysis|Comparing fictional spending decisions)\s*\|.*", source[0])
    if not h:
        return None
    items, keys, feedback, ev, pre, footer, problems, unparsed = [], {}, {}, {}, [], [], [], []
    current = None
    summary = None
    open_seen = False
    def pair(t):
        p = [v.strip() for v in t.split(" / ", 1)]
        return {"ar": p[0], "en": p[1]} if len(p) == 2 and all(p) else None
    for t in source[1:]:
        m = re.fullmatch(r"I(\d{2})\s+(?!\|)(.+)", t)
        if m and ("غير محسوب" in t):
            if current is not None or open_seen or not items or summary is not None:
                problems.append("unexpected open case")
            open_seen = True
            footer.append(t)
            continue
        if not m:
            m2 = re.fullmatch(r"(I\d{2})\s*\|\s*(.+?)\s*\|\s*(.+)", t)
        else:
            m2 = None
        if m or m2:
            ident = "I" + m[1] if m else m2[1]
            prompt = pair(m[2] if m else m2[3])
            if m2:
                label = pair(m2[2])
                if label and prompt:
                    prompt = {k: label[k] + " | " + prompt[k] for k in ("ar", "en")}
                else:
                    prompt = None
            if current is not None or ident in keys or open_seen or summary is not None or prompt is None:
                problems.append("invalid case " + ident)
            current = {"id": ident, "text": prompt or {"ar": "", "en": ""}, "options": []}
            continue
        o = re.fullmatch(r"([A-Z])\s+(.+)", t)
        if o and current is not None:
            bi = pair(o[2])
            if bi is None or any(v["id"] == o[1] for v in current["options"]):
                problems.append("invalid case option")
            else:
                current["options"].append({"id": o[1], "text": bi})
            continue
        k = re.fullmatch(r"key\s+([A-Z])\s*(?:\|\s*)?(E\d{2}(?:/E\d{2})*)\.\s*صحيح:\s*(.+)", t)
        if k and current is not None:
            ident = current["id"]
            if len(current["options"]) < 2 or k[1] not in [v["id"] for v in current["options"]]:
                problems.append("invalid case key " + ident)
            body = k[3]
            fb = re.fullmatch(r"(.+?)\s+Correct:\s*(.+?)\s+خطأ:\s*(.+?)\s+Incorrect:\s*(.+)", body)
            if fb:
                good_ar, good_en, bad_ar, bad_en = fb.groups()
            else:
                fb = re.fullmatch(r"(.+?)؛\s*خطأ:\s*(.+?)\s+Correct:\s*(.+?)[;؛]\s*incorrect:\s*(.+)", body)
                if fb:
                    good_ar, bad_ar, good_en, bad_en = fb.groups()
            if fb:
                feedback[ident] = {"correct": {"ar": good_ar.strip(), "en": good_en.strip()}, "incorrect": {"ar": bad_ar.strip(), "en": bad_en.strip()}}
            else:
                problems.append("invalid case feedback " + ident)
            keys[ident] = [k[1]]
            ev[ident] = [lesson_id + "-" + e for e in k[2].split("/")]
            items.append(current)
            current = None
            continue
        s = re.search(r"I01[–-](?:I)?05\s+مفاتيح(?: ثابتة)?\s+([A-Z](?:/[A-Z])+)", t)
        if s and (t.startswith("completion formative") or t.startswith("تلميح:")):
            if summary is not None or current is not None:
                problems.append("duplicate or premature case summary")
            summary = s[1].split("/")
            footer.append(t)
            continue
        if not items and current is None and not re.match(r"^I\d{2}\b", t):
            pre.append(t)
        else:
            unparsed.append(t)
            problems.append("unplaced case line")
    if current is not None or not pre or not open_seen or len(items) != 5 or summary != [v[0] for v in keys.values()]:
        problems.append("incomplete or inconsistent case sequence")
    instructions = "\n".join(pre)
    return {"id": h[1], "lessonId": lesson_id, "type": "scenario", "title": {"ar": h[2].strip(), "en": h[3]}, "instructions": {"ar": instructions, "en": instructions}, "items": items, "key": keys, "feedback": feedback, "itemEvidence": ev, "completion": "\n".join(footer), "sourceText": source}, unparsed, problems


def _parse_separated_classification(lines, lesson_id):
    """Read an explicit shared category bank, separate keys and an ungraded model."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if not source:
        return None
    h = re.fullmatch(rf"({re.escape(lesson_id)}-A\d{{2}})\s*\|\s*(.+?)\s*/\s*(Social competition classification)\s*\|.*", source[0])
    if not h:
        return None
    cats, items, keys, feedback, ev = {}, {}, {}, {}, {}
    pre, footer, unparsed, problems = [], [], [], []
    current = None
    open_seen = False
    summary = None

    def pair(t):
        p = [v.strip() for v in t.split(" / ", 1)]
        return {"ar": p[0], "en": p[1]} if len(p) == 2 and all(p) else None

    for t in source[1:]:
        c = re.fullmatch(r"(F\d{2})\s+(.+)", t)
        if c:
            bi = pair(c[2])
            if items or current is not None or c[1] in cats or bi is None:
                problems.append("invalid or late category " + c[1])
            else:
                cats[c[1]] = bi
            continue
        i = re.fullmatch(r"(I\d{2})\s+(.+)", t)
        if i and "غير محسوب" in t:
            if current is not None or open_seen or not items or summary is not None:
                problems.append("unexpected open classification model")
            open_seen = True
            footer.append(t)
            continue
        if i:
            bi = pair(i[2])
            if current is not None or i[1] in items or open_seen or summary is not None or bi is None:
                problems.append("invalid classification item " + i[1])
            current = (i[1], bi)
            continue
        k = re.fullmatch(r"key\s+(F\d{2})\s*\|\s*(E\d{2}(?:/E\d{2})*)\.\s*صحيح:\s*(.+?)\s+Correct:\s*(.+?)\s+خطأ:\s*(.+?)\s+Incorrect:\s*(.+)", t)
        if k and current is not None:
            ident, bi = current
            if k[1] not in cats:
                problems.append("unknown classification category " + k[1])
            items[ident] = bi or {"ar": "", "en": ""}
            keys[ident] = [k[1]]
            ev[ident] = [lesson_id + "-" + e for e in k[2].split("/")]
            feedback[ident] = {"correct": {"ar": k[3].strip(), "en": k[4].strip()}, "incorrect": {"ar": k[5].strip(), "en": k[6].strip()}}
            current = None
            continue
        s = re.search(r"completion formative؛\s*keys\s+(F\d{2}(?:/F\d{2})+)", t)
        if s and t.startswith("التغذية الراجعة والتلميح:"):
            if summary is not None or current is not None or not open_seen:
                problems.append("unexpected classification summary")
            summary = s[1].split("/")
            footer.append(t)
            continue
        if not cats and not items and current is None and not re.match(r"^[IF]\d{2}\b", t):
            pre.append(t)
        else:
            unparsed.append(t)
            problems.append("unplaced classification line")
    if len(cats) < 2 or not items or not pre or not open_seen or current is not None or summary != [v[0] for v in keys.values()]:
        problems.append("incomplete or inconsistent classification sequence")
    instructions = "\n".join(pre)
    return {"id": h[1], "lessonId": lesson_id, "type": "classification", "title": {"ar": h[2].strip(), "en": h[3]}, "instructions": {"ar": instructions, "en": instructions}, "categories": [{"id": k, "text": v} for k, v in cats.items()], "items": [{"id": k, "text": v} for k, v in items.items()], "key": keys, "feedback": feedback, "itemEvidence": ev, "completion": "\n".join(footer), "sourceText": source}, unparsed, problems


def parse_activity(lines, lesson_id):
    """(activity body, [unparsed lines], [problems]). Layouts: Foundation (`N1 • ar | en`, `المفتاح | Key: N1 → D1`,
    `إذا أصاب/أخطأ`), Intermediate (`-A01-I01` blocks, `I01 → TEXT | E03`), Advanced (`B1 • …`, `B1=T، E03. صواب…`).
    Every text is copied as written; ids are never renamed; anything not placed is returned in `unparsed`."""
    separated = _parse_separated_classification(lines, lesson_id)
    if separated is not None:
        return separated
    ethics_cases = _parse_ethics_letter_cases(lines, lesson_id)
    if ethics_cases is not None:
        return ethics_cases
    timeline_banks = _parse_timeline_choice_banks(lines, lesson_id)
    if timeline_banks is not None:
        return timeline_banks
    space_simulation = _parse_space_simulation_activity(lines, lesson_id)
    if space_simulation is not None:
        return space_simulation
    prose_matching = _parse_prose_matching_activity(lines, lesson_id)
    if prose_matching is not None:
        return prose_matching
    shared_cases = _parse_shared_prose_case_options(lines, lesson_id)
    if shared_cases is not None:
        return shared_cases
    inline_comparison = _parse_inline_key_comparison(lines, lesson_id)
    if inline_comparison is not None:
        return inline_comparison
    pipe_simulation = _parse_pipe_simulation_activity(lines, lesson_id)
    if pipe_simulation is not None:
        return pipe_simulation
    prose_category = _parse_prose_category_activity(lines, lesson_id)
    if prose_category is not None:
        return prose_category
    plain_category = _parse_plain_category_activity(lines, lesson_id)
    if plain_category is not None:
        return plain_category
    audio = _parse_audio_text_matching(lines, lesson_id)
    if audio is not None:
        return audio
    compact_fasting = _parse_compact_fasting_activity(lines, lesson_id)
    if compact_fasting is not None:
        return compact_fasting
    shared_case = _parse_shared_case_bank(lines, lesson_id)
    if shared_case is not None:
        return shared_case
    matched = _parse_keyed_matching(lines, lesson_id)
    if matched is not None:
        return matched
    plan = _parse_private_plan(lines, lesson_id)
    if plan is not None:
        return plan
    case = _parse_case_decision_activity(lines, lesson_id)
    if case is not None:
        return case
    scenario = _parse_scenario_classification(lines, lesson_id)
    if scenario is not None:
        return scenario
    shared = _parse_shared_category_activity(lines, lesson_id)
    if shared is not None:
        return shared
    compact = _parse_compact_matching(lines, lesson_id)
    if compact is not None:
        return compact
    open_task = _parse_open_task(lines, lesson_id)
    if open_task is not None:
        return open_task
    L = re.escape(lesson_id)
    head_re = re.compile(rf"^({L}-A\d{{2}})\b(.*)$")
    act, unparsed, problems = None, [], []
    items, cats, key, fb, ev, cat_hints = [], {}, {}, {}, {}, {}
    cur_item = None
    section = ""
    instructions = []
    completion = []
    delivery, strings, full_key, pre = [], {}, {}, []
    for style, text in lines:
        text = text.strip()
        if not text:
            continue
        m = head_re.match(text)
        if act is None and not m:
            pre.append(text)
            continue
        if m and act is None:
            act = {"id": m.group(1), "lessonId": lesson_id, "objective": None}
            labels = [x.strip() for x in m.group(2).split("•") if x.strip()]
            for label in labels:
                low = label.lower()
                if "type" not in act:
                    for kw, canon in ACTIVITY_TYPES:
                        if kw in low:
                            act["type"], act["typeLabel"] = canon, _bi(label.replace(" / ", " | ", 1))
                            break
                ob = re.match(r"^(?:هدف التدريب|الهدف|هدف)\s*:\s*(.*)$", label)
                if ob:
                    act["objective"] = _bi(ob.group(1))
                elif re.fullmatch(r"(?:O|OBJ)\d+(?:\s*[/،,]\s*(?:O|OBJ)\d+)*", label):
                    act["objectives"] = re.findall(r"(?:OBJ|O)\d+", label)
                elif re.search(r"\d+\s*(?:دقائق|دقيقة|minutes?)|دقيقتان|minutes", label):
                    act["duration"] = label
            continue
        if act is None:
            continue
        if style.startswith("HEADING"):
            if re.search(r"مفتاح|Key|key", text):
                section = "key"
            elif re.search(r"فئات|Categories|الأفرع|أفرع|Branch", text):
                section = "cats"
            elif re.match(r"^(?:الإتمام|Completion)", text):
                section = "completion"
            elif re.search(r"التشغيل|Delivery", text):
                section = "delivery"
            else:
                section = "body"
            continue
        if section == "completion":
            completion.append(text)
            continue
        if section == "delivery":
            fk = re.search(r"(?:المفتاح الكامل|Full key)\s*:?\s*((?:[A-Z]\d+\s*=\s*[A-Z]+\d*\s*[،,]?\s*)+)", text)
            if fk:
                for a, b in re.findall(r"([A-Z]\d+)\s*=\s*([A-Z]+\d*)", fk.group(1)):
                    full_key.setdefault(a, []).append(b)
            sm = re.findall(r"(زر التحقق|زر الإعادة|رسالة الإتمام)\s*:\s*(.*?)(?=\s*(?:زر التحقق|زر الإعادة|رسالة الإتمام)\s*:|$)", text)
            if sm:
                for label, body in sm:
                    strings[{"زر التحقق": "check", "زر الإعادة": "retry", "رسالة الإتمام": "complete"}[label]] = _local_text(body.strip())
                continue
            delivery.append(text)
            continue
        if act.get("objective") is None and not items:
            ob = re.match(r"^(?:الهدف|هدف)\s*:\s*(.*)$", text)
            if ob:
                act["objective"] = _bi(ob.group(1))
                act["objective"]["en"] = re.sub(r"^Objective\s*:\s*", "", act["objective"]["en"])
                continue
        mode = re.search(r"completion_mode:\s*(\w+)", text)
        if mode and "type" not in act and mode.group(1) in MODE_TYPES:
            act["type"] = MODE_TYPES[mode.group(1)]
        if re.match(r"^(?:الإتمام|يكتمل|الخريطة)", text) or "completion_mode" in text:
            completion.append(text)
            continue
        src = re.match(r"^(?:الأدلة\s*\|\s*Sources|Sources)\s*:\s*(.*)$", text)
        if src:
            act["evidence"] = [f"{lesson_id}-E{n}" for n in re.findall(r"E?(\d{2})", re.sub(rf"{L}-E", "E", src.group(1)))]
            continue
        # key
        fk = re.match(r"^المفتاح\s*\|\s*Key:\s*(.*)$", text)
        if fk:
            for pair in re.split(r"[،,]\s*", fk.group(1).rstrip(".")):
                a = re.match(r"^([A-Z]+\d*)\s*→\s*([A-Z]+\d*)$", pair.strip())
                if a:
                    key.setdefault(a.group(1), []).append(a.group(2))
                elif pair.strip():
                    unparsed.append(text)
            continue
        ik = re.match(r"^(I\d{2})\s*→\s*([A-Z][A-Z0-9_]*)\s*\|\s*(E\d{2}(?:/E\d{2})*)\s*$", text)
        if ik:
            key.setdefault(ik.group(1), []).append(ik.group(2))
            ev[ik.group(1)] = [f"{lesson_id}-{e}" for e in ik.group(3).split("/")]
            cur_item = ik.group(1)
            continue
        ak = re.match(r"^([A-Z]\d+)=([A-Z])[،,]\s*([A-Z0-9/]+)\.\s*(.*)$", text)
        if ak:
            key.setdefault(ak.group(1), []).append(ak.group(2))
            ev[ak.group(1)] = [f"{lesson_id}-{e}" for e in re.findall(r"E\d{2}", ak.group(3))]
            body = split_mixed(ak.group(4))
            ar, en = body
            a1, _, a2 = ar.partition("عند الخطأ:")
            e1, _, e2 = en.partition("Recheck")
            fb[ak.group(1)] = {"correct": {"ar": re.sub(r"^صواب:\s*", "", a1.strip()), "en": re.sub(r"^Correct:\s*", "", e1.strip())},
                               "incorrect": {"ar": a2.strip(), "en": re.sub(r"^[^:]*:\s*", "", ("Recheck" + e2).strip()) if e2 else ""}}
            continue
        ff = re.match(r"^إذا (أصاب|أخطأ) ([A-Z]+\d*):\s*(.*)$", text)
        if ff:
            fb.setdefault(ff.group(2), {})["correct" if ff.group(1) == "أصاب" else "incorrect"] = _bi(ff.group(3))
            continue
        kp = re.match(r"^([A-Z]\d+)\s*→\s*([A-Z]+\d*)\.\s+((?:صحيح|صواب)\s*:.*)$", text)
        if kp:
            key.setdefault(kp.group(1), []).append(kp.group(2))
            cur_item = kp.group(1)
            rest = kp.group(3)
            tail = re.search(rf"\s*•\s*((?:{L}-)?E\d{{2}}(?:\s*[،,]\s*(?:{L}-)?E\d{{2}})*)\.?\s*$", rest)
            if tail:
                ev[cur_item] = [f"{lesson_id}-E{n}" for n in re.findall(r"E(\d{2})", tail.group(1))]
                rest = rest[:tail.start()]
            parts = re.split(r"\s+(?=عند الخطأ\s*:)", rest, maxsplit=1)
            right, wrong = parts[0], (parts[1] if len(parts) > 1 else "")

            def pair(s, en_label):
                parts = re.split(r"\s+/\s+(?=" + en_label + r"\s*:)", s, maxsplit=1)
                return {"ar": parts[0].strip(), "en": parts[1].strip()} if len(parts) == 2 else _bi(s)
            fb.setdefault(cur_item, {})["correct"] = _strip_labels(pair(right, "Correct"))
            if wrong:
                fb[cur_item]["incorrect"] = _strip_labels(pair(wrong, "(?:Try again|Recheck|Locate)"))
            continue
        kf = re.match(r"^([A-Z]\d+)\s*→\s*([A-Z]+\d*)\s*•\s*((?:صواب|Correct)\s*:.*)$", text)
        if kf:
            key.setdefault(kf.group(1), []).append(kf.group(2))
            cur_item = kf.group(1)
            fb.setdefault(cur_item, {})["correct"] = _strip_labels(_bi(kf.group(3)))
            continue
        if cur_item and section == "key" and re.match(r"^(?:صواب|عند الخطأ):", text):
            side = "correct" if text.startswith("صواب:") else "incorrect"
            tail = re.search(rf"\s*•\s*((?:{L}-)?E\d{{2}}(?:\s*[،,]\s*(?:{L}-)?E\d{{2}})*)\.?\s*$", text)
            if tail:
                ev[cur_item] = [f"{lesson_id}-E{n}" for n in re.findall(r"E(\d{2})", tail.group(1))]
                text = text[:tail.start()]
            fb.setdefault(cur_item, {})[side] = _strip_labels(_bi(re.sub(r"^عند الخطأ:\s*", "عند الخطأ: ", text)))
            continue
        # categories
        ck = re.match(r"^([A-Z])\s+—\s+(.*)$", text)
        if ck:
            cats[ck.group(1)] = _bi(ck.group(2))
            continue
        if re.search(r"\b[A-Z]{3,}\s+—\s+", text) and section != "key":
            for c in re.finditer(r"([A-Z]{3,})\s+—\s+(.*?)(?=\s+[A-Z]{3,}\s+—\s+|$)", text):
                cats[c.group(1)] = _bi(c.group(2).strip())
            continue
        # items
        ib = re.match(rf"^{L}-A\d{{2}}-(I\d{{2}})$", text)
        if ib:
            cur_item = ib.group(1)
            items.append({"id": cur_item, "_lines": []})
            continue
        cb = re.match(r"^([A-Z]{1,2}\d+)\s+(?![•→=])(.+)$", text)
        if cb and section in ("cats", "body") and not re.match(r"^[A-Z]{1,2}\d+\s*•", text):
            if section == "cats":
                bits = re.split(r"\s+•\s+", cb.group(2), maxsplit=1)
                cats[cb.group(1)] = _bi(bits[0])
                if len(bits) > 1:
                    cat_hints[cb.group(1)] = _bi(bits[1])
            else:
                items.append({"id": cb.group(1), "text": _bi(cb.group(2)), "_lines": []})
                cur_item = cb.group(1)
            continue
        it = re.match(r"^([A-Z]{1,2}\d+)\s*•\s*(.*)$", text)
        if it and section == "cats":
            cats[it.group(1)] = _bi(it.group(2))
            continue
        if it:
            items.append({"id": it.group(1), "text": _bi(it.group(2)), "_lines": []})
            cur_item = it.group(1)
            continue
        if items and not items[-1].get("text") and section != "key" and re.fullmatch(r"I\d{2}", items[-1]["id"]):
            items[-1]["_lines"].append(text)
            continue
        if section in ("", "body") and not items and not key:
            instructions.append(text)
            continue
        unparsed.append(text)
    if act is None:
        return None, [], [f"no activity header {lesson_id}-A## found"]
    if act.get("objective") is None:
        act.pop("objective", None)
    if pre:
        act["title"] = _bi(pre[0]) if len(pre) == 1 else {"ar": pre[0], "en": pre[1]}
    for i in items:
        raw = i.pop("_lines")
        if raw and "text" not in i:
            ar = " ".join(l for l in raw if re.search(r"[\u0600-\u06FF]", l))
            en = " ".join(l for l in raw if not re.search(r"[\u0600-\u06FF]", l))
            i["text"] = {"ar": ar, "en": en}
    if "type" not in act:
        act["type"] = "unknown"
        problems.append(f"{act['id']}: activity type not recognised")
    if len(instructions) > 1 and not any(" | " in l for l in instructions):
        act["instructions"] = {"ar": " ".join(l for l in instructions if re.search(r"[\u0600-\u06FF]", l)),
                               "en": " ".join(l for l in instructions if not re.search(r"[\u0600-\u06FF]", l))}
    else:
        act["instructions"] = _bi(" ".join(instructions)) if instructions else {"ar": "", "en": ""}
    act["items"] = items
    if cats:
        act["categories"] = [{"id": k, "text": v, **({"hint": cat_hints[k]} if k in cat_hints else {})} for k, v in cats.items()]
    act["key"] = {k: v for k, v in key.items()}
    for k, v in ev.items():
        act.setdefault("itemEvidence", {})[k] = v
    if fb:
        act["feedback"] = {k: {s: _strip_labels(t) for s, t in v.items()} for k, v in fb.items()}
    if completion:
        act["completion"] = " ".join(completion)
    if delivery:
        act["delivery"] = delivery
    if strings:
        act["strings"] = strings
    if full_key:
        if key and full_key != key:
            problems.append(f"{act['id']}: the full key line does not agree with the per-item key")
        elif not key:
            key.update(full_key)
            act["key"] = {k: v for k, v in key.items()}
    if act["type"] == "reflection":
        act["private"] = True  # learners' reflections stay on their device
    ids = [i["id"] for i in items]
    for k, targets in key.items():
        if k not in ids:
            problems.append(f"{act['id']}: key names {k}, which is not an item")
        for t in targets:
            if cats and t not in cats and t not in ids:
                problems.append(f"{act['id']}: key {k} -> {t} is not a category or item")
            elif not cats and t not in ids:
                problems.append(f"{act['id']}: key {k} -> {t} is not an item")
    targets_seen = {t for v in key.values() for t in v}
    for i in ids:
        if i not in key and i not in targets_seen and key:
            problems.append(f"{act['id']}: item {i} has no key entry")
    if not items:
        problems.append(f"{act['id']}: no items read")
    if not key:
        problems.append(f"{act['id']}: no answer key read")
    return act, unparsed, problems


# ---------- Evidence and sources ----------

URL_RE = re.compile(r"https?://[^\s<>«»\"]+")


def _urls(text):
    return [u.rstrip(".،,;)\\") for u in URL_RE.findall(text)]


def _parse_assigned_evidence(lines, lesson_id):
    """Explicit short-id = full-id evidence register; retain source and supplementary text."""
    if not any(re.match(r"^E\d{2}\s*=\s*(?:FND|INT|ADV)-[A-Z]+-\d{2}-E\d{2}\b", t.strip()) for _, t in lines):
        return None
    entries, notes, problems, seen = [], [], [], set()
    cur = None
    for style, raw in lines:
        t = raw.strip()
        if not t or style == "TITLE":
            continue
        m = re.match(r"^(E\d{2})\s*=\s*((?:FND|INT|ADV)-[A-Z]+-\d{2}-E\d{2})\s*\|\s*(.+)$", t)
        if m:
            cur = None
            eid = f"{lesson_id}-{m[1]}"
            if eid != m[2] or eid in seen:
                problems.append(f"{eid}: mismatched or duplicate assigned evidence id")
                notes.append(t)
                continue
            seen.add(eid)
            parts = t.split(" | ", 2)
            if len(parts) != 3 or not parts[2].strip():
                problems.append(f"{eid}: assigned entry has no source text")
                notes.append(t)
                continue
            cur = {"id": eid, "title": {"ar": parts[1].strip(), "en": ""},
                   "parts": [{"label": parts[0] + " | " + parts[1], "text": [parts[2]]}]}
            entries.append(cur)
            continue
        if re.match(r"^E\d{2}\s*=", t):
            problems.append("malformed assigned evidence header")
            cur = None
        if re.match(r"^(?:المقارنة الفقهية|القراءات الموجهة|قراءتان موجهتان|الحالات|حالات افتراضية|خريطة التوثيق|التحقق والحقوق|سجل المصادر)", t):
            cur = None
        if cur is not None:
            cur["parts"][0]["text"].append(t)
        else:
            notes.append(t)
    for e in entries:
        part = e["parts"][0]
        blob = part["label"] + " " + " ".join(part["text"])
        e["urls"] = _urls(blob)
        e["sourceCodes"] = sorted(set(re.findall(r"(?<![A-Za-z0-9-])SRC-[A-Za-z0-9-]+", blob)))
        e["quotes"] = re.findall(r"﴿[^﴾]*﴾|«[^»]*»", blob)
    return {"entries": entries, "register": [], "studies": [], "crossReferences": [], "notes": notes}, [], problems


def _parse_source_prefixed_evidence(lines, lesson_id):
    """Explicit short evidence ID and source code; preserve text and notes verbatim."""
    # `E01/SRC01: …`, `E01 SRC-x — …`, `<lesson>-E01 / SRC-x — …`; a full id may follow a short lead-in
    # (`استكمال المقابلة • 4 ديسمبر • <lesson>-E05 / SRC-x. …`).
    L = re.escape(lesson_id)
    pattern = re.compile(rf"^(?:(?:[^•\n]{{1,40}}•\s*){{1,2}}{L}-|(?:{L}-)?)(E\d{{2}})(?:\s*/\s*(SRC\d{{2}})(?:\s*\([^)]{{1,40}}\))?\s*:|\s+(SRC-[A-Za-z0-9–-]+(?:/(?:SRC-)?[A-Za-z0-9–-]+)*)\s+—|\s*/\s*(SRC-[A-Za-z0-9–-]*[A-Za-z0-9])\s*[—.:])\s*(.*)$")
    source = [t.strip().strip("\ufeff").strip() for _, t in lines]
    if not any(pattern.match(t) for t in source):
        return None
    entries, notes, problems, seen = [], [], [], set()
    last = None
    for t in source:
        if not t:
            continue
        m = pattern.match(t)
        if not m:
            if last is not None and URL_RE.fullmatch(t.strip("<>")):
                # A link on its own line right after an entry belongs to it.
                last["parts"][0]["text"].append(t)
                last["urls"] += _urls(t)
                continue
            last = None
            if re.match(rf"^(?:{L}-)?E\d{{2}}(?:\s+SRC|\s*/\s*SRC|\s*[:•|—])", t):
                problems.append("unsupported evidence entry in source-prefixed register: " + t[:60])
            notes.append(t)
            continue
        ident, code, body = f"{lesson_id}-{m[1]}", m[2] or m[3] or m[4], m[5].strip()
        if ident in seen or not body:
            problems.append(f"{ident}: duplicate id or missing evidence text")
            notes.append(t)
            last = None
            continue
        seen.add(ident)
        label = t[:m.start(5)].strip()
        codes = sorted(set(code.split("/") + re.findall(r"(?<![A-Za-z0-9-])(?:SRC-[A-Za-z0-9–-]+|SRC\d{2})(?![A-Za-z0-9-])", t)))
        entries.append({"id": ident, "title": {"ar": code, "en": ""},
                        "parts": [{"label": label, "text": [body]}], "sourceCodes": codes,
                        "quotes": re.findall(r"﴿[^﴾]*﴾|«[^»]*»", body), "urls": _urls(body)})
        last = entries[-1]
    return {"entries": entries, "register": [], "studies": [], "crossReferences": [], "notes": notes}, [], problems


def parse_evidence(lines, lesson_id):
    """(evidence, unparsed, problems). `evidence` holds entries (E##), the source register, guided readings /
    cases / attributions, cross-reference lines and notes, all verbatim. Three real layouts are handled
    (heading entries, `E01 • …` paragraphs, `SRC-x — …` register). Quoted source text is never altered."""
    prefixed = _parse_source_prefixed_evidence(lines, lesson_id)
    if prefixed is not None:
        return prefixed
    assigned = _parse_assigned_evidence(lines, lesson_id)
    if assigned is not None:
        return assigned
    L = re.escape(lesson_id)
    entries, register, studies, xrefs, notes, unparsed = {}, [], [], [], [], []
    rights, links = [], []
    cur_entry = cur_study = None
    inline = set()  # (id, part) of entries written on one line ("E01 • source. text …"), not under a heading
    source_slash = False  # entries written `E01/S01 — …`: each is one paragraph, and what follows the last is notes
    section = "entries"
    e_head = re.compile(rf"^(?:{L}-)?E(\d{{2}})(?:\s*/\s*((?:SRC|S)\d{{2}}(?:\s*/\s*(?:SRC|S)\d{{2}})*))?\s*[•|—]\s*(.*)$")
    s_head = re.compile(rf"^{L}-([SCIO]\d{{2}})\s*[•|]?\s*(.*)$")
    for style, text in lines:
        text = text.strip()
        if not text or style == "TITLE":
            continue
        if style.startswith("HEADING") or style.startswith("TITLE"):
            hid = re.search(rf"{L}-([ESCIO]\d{{2}})\b", text)
            if hid and hid.group(1).startswith("E"):
                cur_entry = entries.setdefault(f"{lesson_id}-{hid.group(1)}", {"id": f"{lesson_id}-{hid.group(1)}", "parts": []})
                cur_entry["parts"].append({"label": text, "text": []})
                cur_study, section = None, "entries"
                continue
            if hid:
                cur_study = {"id": f"{lesson_id}-{hid.group(1)}", "heading": text, "text": []}
                studies.append(cur_study)
                cur_entry, section = None, "study"
                continue
            cur_entry = cur_study = None
            if re.search(r"الحقوق|permissions|Rights", text):
                section = "rights"
            elif re.search(r"الربط داخل|In-app", text):
                section = "links"
            elif re.search(r"سجل المصادر|مواضع المصادر|Source register|References", text):
                section = "register"
            elif re.search(r"خريطة|خريطت|Cross-reference|Mapping", text):
                section = "xref"
            elif re.search(r"قراءة موجّهة|Guided reading|دراسة حالة|Case|نسبة الأقوال|Attribution", text):
                section = "study"
            elif re.search(r"الأدلة|Evidence|النصوص|مقارنة|Compare|ملف الطالب|Source packet|المسألة", text):
                section = "entries"
            else:
                section = "other"
            continue
        if section == "rights":
            rights.append(text)
            continue
        if section == "links":
            links.append({"text": text, "refs": re.findall(r"[a-z][a-z0-9-]*:\d+", text), "urls": _urls(text)})
            continue
        for seg in re.split(rf"\s+(?={L}-[ESCIO]\d{{2}}\s*•)", text):
            seg = seg.strip()
            if not seg:
                continue
            m = e_head.match(seg)
            if m and section in ("entries", "other", "study"):
                eid = f"{lesson_id}-E{m.group(1)}"
                cur_entry = entries.setdefault(eid, {"id": eid, "parts": []})
                if re.match(r"^S\d{2}", m.group(2) or ""):
                    # `E01/S01 — text`: the source codes are the label and the whole paragraph is the entry's text.
                    source_slash = True
                    cur_entry["parts"].append({"label": re.sub(r"\s+", "", m.group(2)), "text": [m.group(3)] if m.group(3) else []})
                    cur_study = None
                    continue
                cur_entry["parts"].append({"label": ((m.group(2) + " | ") if m.group(2) else "") + m.group(3), "text": []})
                inline.add((eid, len(cur_entry["parts"]) - 1))
                cur_study = None
                continue
            m = s_head.match(seg)
            if m and not seg.startswith(f"{lesson_id}-E"):
                cur_study = {"id": f"{lesson_id}-{m.group(1)}", "heading": "", "text": [m.group(2)] if m.group(2) else []}
                studies.append(cur_study)
                cur_entry = None
                continue
            if re.match(r"^(?:Mapping:|E\d{2}\s*(?:→|←))", seg):
                xrefs.append(seg)
                continue
            if source_slash and cur_entry is not None:
                notes.append(seg)
                cur_entry = None
                continue
            if section == "register":
                reg = re.match(r"^(SRC-[A-Z0-9]+)\s+—\s+(.*)$", seg) or re.match(r"^(S\d{2})\s*•\s*(.*)$", seg)
                if reg:
                    for chunk in re.split(r"\s+(?=S\d{2}\s*•)", seg):
                        r2 = re.match(r"^(SRC-[A-Z0-9]+|S\d{2})\s*(?:—|•)\s*(.*)$", chunk.strip())
                        if r2:
                            register.append({"code": r2.group(1), "text": r2.group(2), "urls": _urls(r2.group(2))})
                    continue
                if URL_RE.fullmatch(seg.strip("<>")) and register:
                    register[-1]["urls"] += _urls(seg)
                    continue
                notes.append(seg)
                continue
            if section == "xref" or re.match(r"^(?:Mapping:|E\d{2}\s*(?:→|←))", seg):
                xrefs.append(seg)
                continue
            if cur_study is not None and section == "study":
                cur_study["text"].append(seg)
                continue
            if cur_entry is not None:
                cur_entry["parts"][-1]["text"].append(seg)
                continue
            if section == "other" or cur_entry is None:
                notes.append(seg) if section in ("entries", "other") else unparsed.append(seg)
    problems = []
    if not entries:
        problems.append("no evidence entries (E##) were recognised")
    declared = []
    for style, text in lines:
        m = re.match(rf"^(?:{L}-)?E(\d{{2}})(?:\s*/\s*(?:SRC|S)\d{{2}}(?:\s*/\s*(?:SRC|S)\d{{2}})*)?\s*[•|—]", text.strip())
        if m and f"{lesson_id}-E{m.group(1)}" not in declared:
            declared.append(f"{lesson_id}-E{m.group(1)}")
    for d in declared:
        if d not in entries:
            problems.append(f"{d}: declared in the document but not extracted")
    out_entries = []
    for e in entries.values():
        # A one-line entry with nothing under it: its first sentence is the label, the rest is its text.
        for k, p in enumerate(e["parts"]):
            sp = re.match(r"^(.+?)\.\s+(.+)$", p["label"], re.S) if not p["text"] and (e["id"], k) in inline else None
            if sp:
                e["parts"][k] = {"label": sp.group(1).strip(), "text": [sp.group(2).strip()]}
        blob = " ".join([p["label"] + " " + " ".join(p["text"]) for p in e["parts"]])
        e["urls"] = _urls(blob)
        e["sourceCodes"] = sorted(set(re.findall(r"(?<![A-Za-z0-9-])(?:SRC-[A-Z0-9]+|SRC\d{2})(?![A-Za-z0-9-])|(?<![A-Za-z0-9-])S\d{2}(?![A-Za-z0-9-])", blob)))
        e["quotes"] = re.findall(r"﴿[^﴾]*﴾|«[^»]*»", blob)
        head = re.match(rf"^(?:{L}-)?E\d{{2}}\s*[•|]\s*(.*)$", e["parts"][0]["label"])
        e["title"] = _local_text(head.group(1) if head else e["parts"][0]["label"])
        for p in e["parts"]:
            for t in p["text"]:
                mm = re.match(r"^(?:المعنى التعليمي|وجه الاستفادة)\s*:\s*(.*)$", t)
                if mm and "meaning" not in e:
                    e["meaning"] = _local_text(mm.group(1))
        if not any(p["text"] for p in e["parts"]):
            problems.append(f"{e['id']}: entry has a heading but no text")
        out_entries.append(e)
    evidence = {"entries": out_entries, "register": register, "studies": studies, "crossReferences": xrefs, "notes": notes}
    if rights:
        evidence["rightsNotes"] = rights
    if links:
        evidence["internalLinks"] = links
    return evidence, unparsed, problems


# ---------- Lesson card and review log ----------

REVIEW_FIELDS = [  # (label at the start of a line, field, bilingual on one line)
    (r"العنوان", "titleAr", False), (r"English title", "titleEn", False), (r"الوصف", "descriptionAr", False),
    (r"Description", "descriptionEn", False), (r"الهدف المنهجي|الهدف المعتمد|الهدف", "objective", True),
    (r"مؤشرات الفهم|المؤشرات", "indicators", True), (r"المدة", "duration", False), (r"وصف", "description", True),
    (r"محاور الدرس بالترتيب|محاور الدرس|المحاور", "outline", False),
]
PLACEMENT = re.compile(r"([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المسار\s*[،,]?\s*و\s*([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المستوى\.?")
PROSE_PLACEMENT = re.compile(r"^المستوى\s+([^،]+)،\s*المسار\s+([^،]+)،\s*الوحدة\s+([^،]+?)،\s*الترتيب\s+([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المسار\.?")
DOC_URL = re.compile(r"https://docs\.google\.com/[a-z]+/d/([A-Za-z0-9_-]+)")


def _review_bi(value):
    """A bilingual card value: "عربي | English", "عربي / English" or "عربي. Description: English"."""
    m = re.match(r"^(.*?)\s+(?:Description|Objective)\s*:\s*(.*)$", value, re.S)
    if m:
        return {"ar": m.group(1).strip(), "en": m.group(2).strip()}
    return _local_text(value)


def _review_objectives(value):
    """An objective line listing numbered outcomes "… O1 عربي / English. O2 …": the lead text is the objective,
    each outcome keeps its id and both sides, Arabic after the last English sentence is the outline. None
    when the line has no numbered outcomes. Text is kept as written."""
    parts = re.split(r"\s+In English\s*:\s*", value.strip(), maxsplit=1)
    english = parts[1].strip() if len(parts) > 1 else ""
    segments = re.split(r"\s+(?=(?:OBJ|O)\d+\s)", parts[0].strip())
    lead = ""
    if segments and not re.match(r"^(?:OBJ|O)\d+\s", segments[0]):
        lead = segments.pop(0).strip()
    if not segments:
        return None
    out = {"objective": {"ar": lead, "en": english}, "objectives": []}
    for i, segment in enumerate(segments):
        m = re.match(r"^((?:OBJ|O)\d+)\s+(.*?)(?:\s+/\s+(.*))?$", segment, re.S)
        if not m:
            return None
        en = m.group(3) or ""
        if i == len(segments) - 1:
            tail = re.split(r"(?<=\.)\s+(?=[\u0600-\u06FF])", en, maxsplit=1)
            en = tail[0]
            if len(tail) > 1 and tail[1].strip():
                out["outline"] = tail[1].strip()
        out["objectives"].append({"id": m.group(1), "ar": m.group(2).strip(), "en": en.strip()})
    return out


def _parse_prose_lesson_card(lines, lesson_id):
    """Compact prose card with inline title and a file index split across paragraphs."""
    L = re.escape(lesson_id)
    card = {"lessonId": lesson_id}
    internal = {"recording": [], "review": []}
    assets, problems = [], []
    pending = None
    index = placed = False
    for style, raw in lines:
        text = raw.strip()
        if not text or style == "TITLE":
            continue
        if "title" not in card:
            m = re.match(rf"^{L}\s*•\s*([^•]+?)\s+\|\s+([^•]+)$", text)
            if not m:
                return None
            card["title"] = {"ar": m[1].strip(), "en": m[2].strip()}
            continue
        if not placed:
            m = re.match(r"^المستوى\s+([^،]+)،\s*المسار\s+([^،]+)،\s*وحدة\s+([^،]+)،\s*الدرس\s+([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\.", text)
            if not m:
                return None
            placed = True
            bi = _local_text(text)
            for i, name in enumerate(("level", "track", "unit"), 1):
                card[name] = {"ar": m[i].strip()}
            card["trackOrder"] = int(m[4].translate(DIGITS))
            card["trackSize"] = int(m[5].translate(DIGITS))
            ep = re.match(r"^([^,]+),\s*([^,]+),\s*([^,]+?)\s+unit,\s*lesson\s+(\d+)\s+of\s+(\d+)", bi["en"], re.I)
            if ep:
                if card["trackOrder"] != int(ep[4]) or card["trackSize"] != int(ep[5]):
                    problems.append("bilingual placement counts disagree")
                for i, name in enumerate(("level", "track", "unit"), 1):
                    card[name]["en"] = ep[i].strip()
            vm = re.search(r"الإصدار\s+(\d+(?:\.\d+)*)", bi["ar"])
            if vm:
                card["version"] = "v" + vm[1]
            pre = re.search(r"(?:يوصى بسبق|متطلب سابق)\s+(.+)$", bi["ar"])
            if pre:
                card["prerequisitesText"] = pre[0].strip()
            card["placementText"] = text
            internal["review"].append(text)
            continue
        if re.match(r"^فهرس الملفات\s*\|\s*File index$", text, re.I):
            index = True
            continue
        if index:
            url = DOC_URL.search(text)
            if url:
                label = re.sub(r"[\s<—–-]+$", "", text[:url.start()].strip())
                if label and pending is not None:
                    problems.append(f"asset line without a document link: {pending[:80]}")
                assets.append({"label": label or pending or "", "fileId": url[1]})
                pending = None
            else:
                if pending is not None:
                    problems.append(f"asset line without a document link: {pending[:80]}")
                pending = text
            continue
        if "description" not in card and re.match(r"^(?:يتعلم|يستطيع|يتمكن)\s+", text) and " | " in text:
            card["description"] = card["objective"] = _local_text(text)
            continue
        if text.startswith("مدة المحتوى المتوقعة"):
            card["duration"] = text.split("،", 1)[0].strip()
            internal["recording"].append(text)
            continue
        if text.startswith("المحتوى التعليمي والمفاتيح:"):
            internal["review"].append(text)
            continue
        problems.append(f"line not placed: {text[:80]}")
    if not placed:
        return None
    if pending is not None:
        problems.append(f"asset line without a document link: {pending[:80]}")
    for field in ("title", "description", "objective"):
        for lang in ("ar", "en"):
            if not card.get(field, {}).get(lang):
                problems.append(f"{lesson_id}: missing {field} {lang}")
    if assets:
        card["assets"] = assets
    card["internal"] = internal
    return card, problems


def _parse_outcome_lesson_card(lines, lesson_id):
    """Plain lesson cards with an ordinal or code header and numbered outcomes."""
    L = re.escape(lesson_id)
    card = {"lessonId": lesson_id}
    internal = {"recording": [], "review": []}
    problems, indicators, seen = [], {"ar": [], "en": []}, set()
    header = False
    for style, raw in lines:
        text = raw.strip()
        if not text or style == "TITLE":
            continue
        if not header:
            m = re.match(r"^([^•|]+)\s*•\s*([^•|]+)\s*•\s*الدرس\s+([^|]+)\s*\|\s*([^•]+)\s*•\s*([^•]+)\s*•\s*Lesson\s+(\d+)$", text)
            n = re.match(rf"^{L}\s*•\s*([^•]+)\s*•\s*([^•]+)\s*•\s*(\d+)\s*•\s*(v[\d.]+)\s*•\s*(.+)$", text)
            if not m and not n:
                return None
            if m:
                card["level"] = {"ar": m[1].strip(), "en": m[4].strip()}
                card["track"] = {"ar": m[2].strip(), "en": m[5].strip()}
                card["trackOrder"] = int(m[6])
            else:
                card.update(track=_local_text(n[1]), level=_local_text(n[2]), trackOrder=int(n[3]), version=n[4])
            if card["trackOrder"] != int(lesson_id[-2:]):
                problems.append("lesson card order disagrees with identifier")
            internal["review"].append(text)
            header = True
            continue
        if "title" not in card:
            parts = [p.strip() for p in text.split(" • ")]
            card["title"] = _local_text(parts[0])
            for part in parts[1:]:
                if re.fullmatch(r"v[\d.]+", part):
                    card["version"] = part
            if len(parts) > 1:
                internal["review"].append(text)
            continue
        m = re.match(r"^وصف\s*:\s*(.+)$", text) or re.match(r"^(يتعلم\s+.+)$", text)
        if "description" not in card and m:
            card["description"] = card["objective"] = _local_text(m[1])
            continue
        m = re.match(r"^((?:OBJ|O)\d+)\s+(.+)$", text)
        if m:
            if m[1] in seen:
                problems.append("duplicate objective " + m[1])
            seen.add(m[1])
            bi = _local_text(m[2])
            for lang in ("ar", "en"):
                if not bi[lang]:
                    problems.append("objective is missing " + lang + ": " + m[1])
                indicators[lang].append(m[1] + " " + bi[lang])
            continue
        if re.match(r"^(?:للمراجعة السابقة|مراجعة سابقة):", text):
            card["prerequisitesText"] = text
            card["prerequisites"] = list(dict.fromkeys(re.findall(ID, text)))
            internal["recording"].append(text)
            continue
        if re.match(r"^(?:خريطة 03:|المادة البصرية:|Visual production:)", text):
            internal["recording"].append(text)
            continue
        if re.match(r"^(?:الأدلة E|التحرير الأولي:|المطابقة التحريرية:|Editorial checks completed|Human scholarly and language approval)", text):
            internal["review"].append(text)
            continue
        problems.append(f"line not placed: {text[:80]}")
    if not header:
        return None
    if seen:
        card["indicators"] = {lang: "\n".join(indicators[lang]) for lang in ("ar", "en")}
    for field in ("title", "description", "objective"):
        for lang in ("ar", "en"):
            if not card.get(field, {}).get(lang):
                problems.append(f"{lesson_id}: missing {field} {lang}")
    if not seen:
        problems.append("no numbered outcomes read")
    card["internal"] = internal
    return card, problems


def _parse_inline_metadata_card(lines, lesson_id):
    """Plain metadata with explicit AR/EN descriptions and numbered bilingual outcomes."""
    if not any(t.strip().startswith("وصف AR:") for _, t in lines):
        return None
    card = {"lessonId": lesson_id}
    internal = {"recording": [], "review": []}
    problems = []
    for style, raw in lines:
        t = raw.strip()
        if not t or style == "TITLE":
            continue
        m = re.match(r"^المستوى\s+([^،]+)،\s*المسار\s+([^،]+)،\s*(?:الوحدة\s*([^،]+)،\s*)?الترتيب\s+([\d٠-٩]+)\s*/\s*([\d٠-٩]+)\.\s*(.*?)\s+/\s+(.*?)\.\s*(v\d+(?:\.\d+)*)\b.*$", t)
        if m:
            for i, f in enumerate(("level", "track", "unit"), 1):
                if m[i]:
                    card[f] = {"ar": m[i].strip()}
            card["trackOrder"], card["trackSize"] = int(m[4].translate(DIGITS)), int(m[5].translate(DIGITS))
            card["title"] = {"ar": m[6].strip(), "en": m[7].strip()}
            card["version"], card["placementText"] = m[8], t
        else:
            m = re.match(r"^وصف AR:\s*(.*?)\s+EN:\s*(.*?)\s+(?:الهدف المنهجي|هدف المنهج):\s*(.*?)\.\s+(O1.*?)\s+المحاور:\s*(.*)$", t)
            if m:
                card["description"] = {"ar": m[1].strip(), "en": m[2].strip()}
                ar, en = [], []
                for outcome in re.split(r"\s+(?=O\d+\s)", m[4]):
                    parts = outcome.split(" / ", 1)
                    if len(parts) != 2 or not parts[1].strip():
                        problems.append("outcome missing bilingual text")
                        continue
                    ar.append(parts[0].strip())
                    en.append(parts[1].strip())
                if ar:
                    card["objective"] = {"ar": " ".join(ar), "en": " ".join(en)}
                card["outline"] = m[5]
                pre = re.search(r"(?:المتطلبات المنهجية|المتطلب)\s+([^؛،.]+)", m[5])
                if pre:
                    card["prerequisitesText"] = pre[1].strip()
                    ids = []
                    for ref in re.finditer(ID + r"(?:/\d{2})*", pre[1]):
                        first, *suffixes = ref.group(0).split("/")
                        ids.extend([first] + [first[:-2] + s for s in suffixes])
                    card["prerequisites"] = list(dict.fromkeys(ids))
            elif t.startswith("المقال AR"):
                internal["recording"].append(t)
        internal["review"].append(t)
    for f in ("title", "description", "objective"):
        for lang in ("ar", "en"):
            if not card.get(f, {}).get(lang):
                problems.append(f"{lesson_id}: missing {f} {lang}")
    if not 1 <= card.get("trackOrder", 0) <= card.get("trackSize", 0):
        problems.append(f"{lesson_id}: invalid placement")
    card["internal"] = internal
    return card, problems


def _parse_draft_metadata_card(lines, lesson_id):
    """Source explicitly supplies Arabic-only outcomes and an unconfirmed unit."""
    source = [t.strip() for _, t in lines if t.strip()]
    if not any(t.startswith("هدف المنهج:") for t in source) or not any(t.startswith(("البيانات:", "عنوان المنهج:")) for t in source):
        return None
    card = {"lessonId": lesson_id}
    internal = {"recording": [], "review": list(source)}
    problems = []
    for t in source:
        title = re.match(r"^عنوان المنهج:\s*(.*?)\s*\|\s*(.*?)\.?$", t)
        data = re.match(r"^البيانات:\s*(.*?)\s*\|\s*(.*?)\.\s*level=([A-Z]+)[،؛]\s*course_code=([A-Z]+)[،؛]\s*order=(\d+)/(\d+)\.\s*(.*?)\s+وصف:\s*(.*?)\s+Description:\s*(.+)$", t)
        place = re.match(r"^المستوى\s+([A-Z]+)،\s*المسار\s+([A-Z]+)،\s*الترتيب\s+(\d+)\s+من\s+(\d+)؛\s*الوحدة:\s*(.*?)\s+وصف:\s*(.*?)\s+Description:\s*(.+)$", t)
        ob = re.match(r"^هدف المنهج:\s*(.*?)\s+(O1.*?)\s+(?:المحاور(?: بالترتيب| حسب المنهج)?|محاور المنهج):\s*(.*)$", t)
        if title:
            card["title"] = {"ar": title[1].strip(), "en": title[2].strip()}
        elif data:
            card["title"] = {"ar": data[1].strip(), "en": data[2].strip()}
            card["level"], card["track"] = {"ar": data[3]}, {"ar": data[4]}
            card["trackOrder"], card["trackSize"] = int(data[5]), int(data[6])
            card["description"] = {"ar": data[8].strip(), "en": data[9].strip()}
            card["placementText"] = t
        elif place:
            card["level"], card["track"] = {"ar": place[1]}, {"ar": place[2]}
            card["trackOrder"], card["trackSize"] = int(place[3]), int(place[4])
            card["description"] = {"ar": place[6].strip(), "en": place[7].strip()}
            card["placementText"] = t
        elif ob:
            card["objective"] = {"ar": ob[1].strip() + " " + ob[2].strip(), "en": ""}
            card["outline"] = ob[3]
            pre = re.search(r"(?:المتطلبات المساندة|متطلبات مساندة|متطلب مساند)\s*:?\s*(.*)$", ob[3])
            if pre:
                card["prerequisitesText"] = pre[1].strip()
                card["prerequisites"] = list(dict.fromkeys(re.findall(ID, pre[1])))
        elif t.startswith(("القراءة:", "المقالات:")):
            internal["recording"].append(t)
        v = re.search(r"\bv(\d+(?:\.\d+)*)\b", t)
        if "version" not in card and v:
            card["version"] = "v" + v[1]
    for f in ("title", "description"):
        for lang in ("ar", "en"):
            if not card.get(f, {}).get(lang):
                problems.append(f"{lesson_id}: missing {f} {lang}")
    if not card.get("objective", {}).get("ar"):
        problems.append(f"{lesson_id}: missing Arabic objective")
    elif not card["objective"]["en"]:
        internal["review"].append("Source objective is Arabic-only; English objective requires human review.")
    if not 1 <= card.get("trackOrder", 0) <= card.get("trackSize", 0):
        problems.append(f"{lesson_id}: invalid placement")
    level, track, order = lesson_id.split("-")
    if card.get("level", {}).get("ar") != level or card.get("track", {}).get("ar") != track or card.get("trackOrder", 0) != int(order):
        problems.append(f"{lesson_id}: placement disagrees with lesson id")
    card["internal"] = internal
    return card, problems


def _parse_separate_prose_review(lines, lesson_id):
    """Explicit title, placement and labelled prose metadata; preserve the full review internally."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if len(source) < 4 or not re.fullmatch(rf"{re.escape(lesson_id)}\s*\|\s*(?:بيانات الدرس وسجل المراجعة|سجل مراجعة الدرس)\s*\|\s*Review", source[0]):
        return None
    title = re.split(r"\s+(?:\||—)\s+", source[1])
    if len(title) != 2 or not all(t.strip() for t in title):
        return None
    p = re.match(r"^المستوى\s+([A-Z]+)،\s*المسار\s+([A-Z]+)،\s*(?:(.*?)،\s*)?الترتيب\s+(\d+)\s+من\s+(\d+)؛\s*(v\d+(?:\.\d+)*)\b", source[2])
    if not p:
        p = re.match(r"^([A-Z]+)\s*\|\s*([A-Z]+)\s*\|\s*(.*?)\s*\|\s*الدرس\s+(\d+)\s+من\s+(\d+)\s*\|\s*(v\d+(?:\.\d+)*)\b", source[2])
    if not p:
        return None
    m = re.match(r"^(?:الهدف المنهجي|الهدف المعتمد):\s*(.*?)(?:\s+وصف:\s*(.*?))?\s+Description:\s*(.*?)(?=\s+المتطلب(?:ات)?\s+|\s+المحاور(?: الخمسة حسب المنهج)?:|$)(.*)$", source[3])
    if not m:
        return None
    card = {"lessonId": lesson_id, "title": {"ar": title[0].strip(), "en": title[1].strip()},
            "level": {"ar": p[1]}, "track": {"ar": p[2]}, "unit": {"ar": (p[3] or "").strip()},
            "trackOrder": int(p[4]), "trackSize": int(p[5]), "version": p[6],
            "description": {"ar": (m[2] or "").strip(), "en": m[3].strip()},
            "objective": {"ar": m[1].strip(), "en": ""},
            "internal": {"recording": [], "review": source.copy()}}
    problems = []
    level, track, order = lesson_id.split("-")
    if level != p[1] or track != p[2] or int(order) != card["trackOrder"] or not 1 <= card["trackOrder"] <= card["trackSize"]:
        problems.append(f"{lesson_id}: placement disagrees with lesson id")
    for lang in ("ar", "en"):
        if not card["description"][lang]:
            problems.append(f"{lesson_id}: missing {lang} description")
    if not card["description"]["ar"]:
        card["internal"]["review"].append("Source description is English-only; Arabic description requires human review.")
    if not card["unit"]["ar"]:
        card["internal"]["review"].append("Source does not name a unit; curriculum placement requires human review.")
    if not card["objective"]["ar"]:
        problems.append(f"{lesson_id}: missing Arabic objective")
    else:
        card["internal"]["review"].append("Source objective is Arabic-only; English objective requires human review.")
    pre = re.match(r"^\s*(المتطلب(?:ات)?\s+.*?)(?=\s+المحاور(?: الخمسة حسب المنهج)?:|$)", m[4])
    if pre:
        card["prerequisitesText"] = pre[1].strip()
    outline = re.search(r"(?:^|\s)المحاور(?: الخمسة حسب المنهج)?:\s*(.*)$", m[4])
    if outline:
        card["outline"] = outline[1]
    for t in source[4:]:
        if re.match(r"^(?:تقدير زمن القراءة|المقالان|المدة:|الوسيط:|الوسائط:)", t):
            card["internal"]["recording"].append(t)
        a = re.match(r"^(.+?)\s+—\s+https://docs\.google\.com/document/d/([A-Za-z0-9_-]+)", t)
        if a:
            card.setdefault("assets", []).append({"label": a[1], "fileId": a[2]})
    return card, problems


def _parse_locale_prose_review(lines, lesson_id):
    """Compact prose review with explicit locale markers and full internal source."""
    source = [t.strip().strip("\ufeff").strip() for _, t in lines if t.strip().strip("\ufeff").strip()]
    if len(source) < 3:
        return None
    h = re.match(rf"^{re.escape(lesson_id)}\s+—\s+(?:بيانات الدرس وسجل المراجعة|سجل المراجعة)\s*\|\s*(v\d+(?:\.\d+)*)\s*\|", source[0])
    if not h:
        return None
    meta, body_start = source[1], 2
    title = re.fullmatch(r"العنوان:\s*(.+?)\s*\|\s*(.+?)\.?", source[1])
    place = re.fullmatch(r"([A-Z]+)،\s*([A-Z]+)،\s*الدرس\s+(\d+)/(\d+)[؛،]\s*(.+)", source[2])
    if len(source) >= 4 and title and place:
        meta = f"{place[1]}، {place[2]}، ترتيب {place[3]}/{place[4]}. AR {title[1]}؛ EN {title[2]}. {place[5]}"
        body_start = 3
    m = re.fullmatch(r"(?:المستوى\s+)?([A-Z]+)[^،؛]*[،؛]\s*(?:(?:المسار|مسار)\s+)?([A-Z]+)[^،؛]*[،؛]\s*(?:الترتيب|ترتيب)\s+(\d+)/(\d+)\.\s*(?:العنوان\s+)?AR\s+(.+?)؛\s*EN\s+(.+?)\.\s+(.*)", meta)
    if not m:
        return None
    rest = m[7]
    boundary = r"(?:هدف المنهج:|(?:الوحدة|اسم الوحدة)|المتطلب(?:ات)?|محاور المنهج|المحاور|(?:الوصف|وصف)(?:\s+AR)?:|قوبل|خريطة العرض:)"
    d = re.search(r"(?:^|\s)(?:الوصف|وصف)(?:\s+AR)?:\s*(.*?)\s+EN:\s*(.*?)(?=\s+" + boundary + r"|$)", rest)
    o = re.search(r"(?:^|\s)هدف المنهج:\s*(.*?)(?=\s+" + boundary + r"|$)", rest)
    if not d or not o:
        return None
    card = {"lessonId": lesson_id, "title": {"ar": m[5].strip(), "en": m[6].strip()},
            "level": {"ar": m[1]}, "track": {"ar": m[2]}, "trackOrder": int(m[3]), "trackSize": int(m[4]),
            "version": h[1], "description": {"ar": d[1].strip(), "en": d[2].strip()},
            "objective": {"ar": o[1].strip(), "en": ""}, "internal": {"recording": [], "review": source.copy()}}
    problems = []
    level, track, order = lesson_id.split("-")
    if level != m[1] or track != m[2] or int(order) != card["trackOrder"] or not 1 <= card["trackOrder"] <= card["trackSize"]:
        problems.append(f"{lesson_id}: placement disagrees with lesson id")
    for field in ("title", "description"):
        for lang in ("ar", "en"):
            if not card[field][lang]:
                problems.append(f"{lesson_id}: missing {lang} {field}")
    if not card["objective"]["ar"]:
        problems.append(f"{lesson_id}: missing Arabic objective")
    else:
        card["internal"]["review"].append("Source objective is Arabic-only; English objective requires human review.")
    if re.search(r"(?:الوحدة|اسم الوحدة)[^.;؛]*(?:غير مثبت|غير مثبتة|غير مثبتان|يحتاجان مقابلة)", rest):
        card["internal"]["review"].append("Source does not establish a unit; curriculum placement requires human review.")
    p = re.search(r"(?:^|\s)(المتطلبات(?: المقترحة)?\s*:?\s*.*?)(?=\s+(?:المحاور|محاور المنهج|قوبل|المنهج وخريطة|خريطة العرض:|النشاط )|$)", rest)
    if p:
        card["prerequisitesText"] = p[1].strip()
    outline = re.search(r"(?:^|\s)((?:محاور المنهج|المحاور)[^:]*:\s*.*?)(?=\s+(?:المتطلبات|قوبل|المنهج وخريطة|خريطة العرض:|النشاط )|$)", rest)
    if outline:
        card["outline"] = outline[1].strip()
    for t in source[body_start:]:
        out = re.match(r"^(محاور المنهج[^:]*:\s*.*?)(?=\s+النشاط |$)", t)
        if "outline" not in card and out:
            card["outline"] = out[1].strip()
        if t.startswith("محاور المنهج") and ("المقالان " in t or "السكريبتان " in t):
            card["internal"]["recording"].append(t)
        if re.match(r"^(?:المقالان|المقالات|مقالات AR/EN|المدة:|الوسيط:|الوسائط:)", t):
            card["internal"]["recording"].append(t)
        a = re.match(r"^(.+?)\s+—\s+https://docs\.google\.com/document/d/([A-Za-z0-9_-]+)", t)
        if a:
            card.setdefault("assets", []).append({"label": a[1], "fileId": a[2]})
    return card, problems


def parse_review_log(lines, lesson_id):
    """(card, problems). The lesson card ("بطاقة الدرس وسجل المراجعة"): metadata for the lesson record
    (titles, description, objective, comprehension indicators, duration, order, prerequisites) plus the
    asset list, recording notes and the review record. Recording notes and the review record are internal:
    they go to `internal`, which is kept for the dashboard and never shipped to learners."""
    locale = _parse_locale_prose_review(lines, lesson_id)
    if locale is not None:
        return locale
    separate = _parse_separate_prose_review(lines, lesson_id)
    if separate is not None:
        return separate
    draft = _parse_draft_metadata_card(lines, lesson_id)
    if draft is not None:
        return draft
    inline = _parse_inline_metadata_card(lines, lesson_id)
    if inline is not None:
        return inline
    outcome = _parse_outcome_lesson_card(lines, lesson_id)
    if outcome is not None:
        return outcome
    prose = _parse_prose_lesson_card(lines, lesson_id)
    if prose is not None:
        return prose
    L = re.escape(lesson_id)
    card, internal, assets, problems = {"lessonId": lesson_id}, {"recording": [], "review": []}, [], []
    section = "meta"
    doc_title = None
    level_code, _, rest_id = lesson_id.partition("-")
    track_code = rest_id.partition("-")[0]
    for style, text in lines:
        text = text.strip()
        if not text:
            continue
        if style == "TITLE":
            if doc_title is None:
                doc_title = text
            continue
        if style.startswith("HEADING"):
            if re.search(r"مواد|assets|فهرس|ملفات", text, re.I):
                section = "assets"
            elif re.search(r"زمن التعلم|دورة الدرس والمدة|Timing|التسجيل|Recording|القراءة والصوت|الوسيط|وسائط", text):
                section = "recording"
            elif re.search(r"سجل المراجعة|Review record|المراجعة|تحقق", text):
                section = "review"
            elif re.search(r"الوصف|Description", text):
                section = "describe"
            else:
                section = "meta"
            continue
        named = re.match(rf"^{L}\s*\|\s*(.+?)\s*\|\s*(.+)$", text)
        if named and "titleAr" not in card:
            card["titleAr"], card["titleEn"] = named.group(1).strip(), named.group(2).strip()
            continue
        head = re.match(rf"^{L}\s*•\s*(.*)$", text)
        if head and "version" not in card:
            parts = [x.strip() for x in head.group(1).split("•")]
            for i, part in enumerate(parts):
                vm = re.match(r"^الإصدار\s*([\d.]+)$", part)
                om = re.match(r"^(?:(.+?)،\s*)?ترتيب\s+([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المسار$", part)
                if re.match(r"^v[\d.]+$", part):
                    card["version"] = part
                elif vm:
                    card["version"] = "v" + vm.group(1)
                elif om:
                    card["trackOrder"] = int(om.group(2).translate(DIGITS))
                    card["trackSize"] = int(om.group(3).translate(DIGITS))
                    if om.group(1):
                        card["unit"] = {"ar": om.group(1).strip()}
                elif part == level_code:
                    card["level"] = {"ar": part}
                elif part == track_code:
                    card["track"] = {"ar": part}
                elif i == 0 and re.match(r"^[A-Za-z][A-Za-z\s'’,:-]+$", part):
                    card["titleEn"] = part
            if len(parts) > 1 and not re.search(r"\d", parts[-1]):
                card["status"] = parts[-1]
            continue
        if section == "assets":
            url = DOC_URL.search(text)
            if url:
                assets.append({"label": re.sub(r"[\s<—–-]+$", "", text[:url.start()].strip()), "fileId": url.group(1)})
            else:
                problems.append(f"asset line without a document link: {text[:80]}")
            continue
        if section in ("recording", "review"):
            internal[section].append(text)
            continue
        desc = re.match(r"^الوصف\s*:\s*(.*)$", text)
        if desc and (" | " in desc[1] or " / " in desc[1]):
            card["description"] = _local_text(desc[1])
            continue
        ob = re.match(r"^الهدف\s*:\s*(.*?)\s+(مؤشرا الاختبار:\s*.*)$", text)
        if ob:
            card["objective"] = _local_text(ob[1])
            card["indicators"] = {"ar": ob[2], "en": ""}
            continue
        placed = False
        for label, field, bi in REVIEW_FIELDS:
            m = re.match(rf"^(?:{label})\s*:\s*(.*)$", text)
            if m:
                objectives = _review_objectives(m.group(1)) if field == "objective" else None
                if objectives is not None:
                    card.update(objectives)
                else:
                    card[field] = _review_bi(m.group(1)) if bi else m.group(1).strip()
                placed = True
                break
        if placed:
            continue
        dm = re.match(r"^([^A-Za-z]*[\u0600-\u06FF][^A-Za-z]*?[.!؟])\s+([A-Za-z].*)$", text, re.S) if section == "describe" and "description" not in card else None
        if dm:
            card["description"] = {"ar": dm.group(1).strip(), "en": dm.group(2).strip()}
            continue
        # Compact card: a placement line "… • ٢ من ١٠ في المسار و٢ من ٨٠ في المستوى. …", then the title "عنوان | Title".
        prose = PROSE_PLACEMENT.match(text)
        if prose:
            for i, name in enumerate(("level", "track", "unit")):
                card[name] = {"ar": prose.group(i + 1).strip()}
            card["trackOrder"] = int(prose.group(4).translate(DIGITS))
            card["trackSize"] = int(prose.group(5).translate(DIGITS))
            rest = text[prose.end():]
            vm = re.search(r"(?<![\w.])v(\d+(?:\.\d+)*)", rest)
            if "version" not in card and vm:
                card["version"] = "v" + vm.group(1)
            am = re.search(r"الجمهور\s+([^.]+)\.", rest)
            if am:
                card["audience"] = {"ar": am.group(1).strip()}
            pm = re.search(r"(?:المتطلبات|المتطلب)(?:\s+(?:المساندة|المساند|السابقة|السابق))?\s*:?\s+(.*)$", rest)
            if pm:
                card["prerequisitesText"] = pm.group(1).strip()
                card["prerequisites"] = re.findall(ID, pm.group(1))
            card["placementText"] = text
            continue
        pl = PLACEMENT.search(text)
        if pl:
            ar_part, _, en_part = text.partition(" | ")
            card["trackOrder"] = int(pl.group(1).translate(DIGITS))
            card["trackSize"] = int(pl.group(2).translate(DIGITS))
            card["levelOrder"] = int(pl.group(3).translate(DIGITS))
            card["levelSize"] = int(pl.group(4).translate(DIGITS))
            bits = [x.strip() for x in text[:pl.start()].split("•") if x.strip()]
            for name, bit in zip(("level", "track", "unit"), bits):
                card[name] = _local_text(bit) if " / " in bit else {"ar": bit}
            after = ar_part[pl.end():].strip()
            if after:
                card["prerequisitesText"] = after
                card["prerequisites"] = re.findall(ID, after)
            if en_part.strip():
                card["placementEn"] = en_part.strip()
            continue
        if "titleAr" not in card and "title" not in card and " | " in text and re.search(r"[\u0600-\u06FF]", text):
            ar, _, en = text.partition(" | ")
            card["titleAr"], card["titleEn"] = ar.strip(), en.strip()
            continue
        order = re.search(r"الترتيب\s*:\s*([\d٠-٩]+)\s*من\s*([\d٠-٩]+)[^،.]*(?:،\s*و?([\d٠-٩]+)\s*من\s*([\d٠-٩]+))?", text)
        if order:
            card["trackOrder"] = int(order.group(1).translate(DIGITS))
            card["trackSize"] = int(order.group(2).translate(DIGITS))
            if order.group(3):
                card["levelOrder"] = int(order.group(3).translate(DIGITS))
                card["levelSize"] = int(order.group(4).translate(DIGITS))
            bits = [x.strip() for x in text[:order.start()].split("•") if x.strip()]
            for name, bit in zip(("level", "track", "unit"), bits):
                card[name] = _local_text(bit)
            pre = re.search(r"متطلبات سابقة\s*:\s*(.*)$", text)
            if pre:
                card["prerequisitesText"] = pre.group(1).strip()
                card["prerequisites"] = re.findall(ID, pre.group(1))
            continue
        problems.append(f"line not placed: {text[:80]}")
    tm = re.match(r"^مراجعة(?:\s+مسودة)?\s+(.+)$", doc_title or "")
    if "titleAr" not in card and tm:
        card["titleAr"] = tm.group(1).strip()
    title = {"ar": card.pop("titleAr", ""), "en": card.pop("titleEn", "")}
    if isinstance(card.get("description"), dict):
        description = card["description"]
    else:
        description = {"ar": card.pop("descriptionAr", ""), "en": card.pop("descriptionEn", "")}
    card["title"], card["description"] = title, description
    for need, value in (("Arabic title", title["ar"]), ("English title", title["en"]), ("Arabic description", description["ar"]),
                        ("English description", description["en"])):
        if not value:
            problems.append(f"{lesson_id}: the lesson card has no {need}")
    if "objective" not in card:
        problems.append(f"{lesson_id}: the lesson card has no objective")
    if assets:
        card["assets"] = assets
    card["internal"] = internal
    return card, problems


# ---------- Build ----------

def build(manifest, docs_dir, out_dir):
    docs_dir, out_dir = Path(docs_dir), Path(out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    items, report = [], {"lessons": 0, "questions": 0, "missingDocuments": [], "unparsed": [], "problems": []}

    def load(doc_id):
        path = docs_dir / f"{doc_id}.json"
        return doc_lines(json.loads(path.read_text(encoding="utf-8"))) if path.is_file() else None

    for lesson_id in sorted(manifest):
        entry = manifest[lesson_id]
        docs = entry.get("docs", {})
        blocks, titles = [], {"ar": entry.get("title", ""), "en": ""}
        for kind, lang in (("article_ar", "ar"), ("article_en", "en")):
            if kind not in docs:
                report["missingDocuments"].append(f"{lesson_id}:{kind}")
                continue
            lines = load(docs[kind])
            if lines is None:
                report["missingDocuments"].append(f"{lesson_id}:{kind} (file not fetched)")
                continue
            title, article = parse_article(lines, lang, lesson_id)
            titles[lang] = title or titles[lang]
            blocks += article
        if blocks:
            items.append({"kind": "lesson", "body": {"id": lesson_id, "title": titles, "blocks": blocks,
                                                     "sourceDocuments": {k: v for k, v in sorted(docs.items())}}})
            report["lessons"] += 1
        else:
            report["problems"].append(f"{lesson_id}: no article text, lesson record not written")
        if "quiz" in docs:
            lines = load(docs["quiz"])
            if lines is None:
                report["missingDocuments"].append(f"{lesson_id}:quiz (file not fetched)")
            else:
                quiz, questions, problems = parse_quiz(lines, lesson_id)
                report["problems"] += [f"{lesson_id}: {p}" for p in problems]
                items.append({"kind": "quiz", "body": quiz})
                items += [{"kind": "question", "body": q} for q in questions]
                report["questions"] += len(questions)
        else:
            report["missingDocuments"].append(f"{lesson_id}:quiz")
        if "flashcards" in docs:
            lines = load(docs["flashcards"])
            if lines is None:
                report["missingDocuments"].append(f"{lesson_id}:flashcards (file not fetched)")
            else:
                cards, problems = parse_flashcards(lines, lesson_id)
                report["problems"] += [f"{lesson_id}: {p}" for p in problems]
                items += [{"kind": "flashcard", "body": c} for c in cards]
                report["flashcards"] = report.get("flashcards", 0) + len(cards)
        if "activity" in docs:
            lines = load(docs["activity"])
            if lines is None:
                report["missingDocuments"].append(f"{lesson_id}:activity (file not fetched)")
            else:
                activity, unparsed, problems = parse_activity(lines, lesson_id)
                report["problems"] += [f"{lesson_id}: {p}" for p in problems]
                report["unparsed"] += [f"{lesson_id}:activity: {u}" for u in unparsed]
                if activity:
                    items.append({"kind": "activity", "body": activity})
                    report["activities"] = report.get("activities", 0) + 1
        if "evidence" in docs:
            lines = load(docs["evidence"])
            if lines is None:
                report["missingDocuments"].append(f"{lesson_id}:evidence (file not fetched)")
            else:
                evidence, unparsed, problems = parse_evidence(lines, lesson_id)
                report["problems"] += [f"{lesson_id}: {p}" for p in problems]
                report["unparsed"] += [f"{lesson_id}:evidence: {u}" for u in unparsed]
                known = {e["id"] for e in evidence["entries"]}
                wanted = set()
                for it in items:
                    b = it["body"]
                    if it["kind"] == "question" and b.get("id", "").startswith(lesson_id):
                        wanted |= set(b.get("evidence", []))
                    if it["kind"] == "activity" and b.get("lessonId") == lesson_id:
                        wanted |= set(b.get("evidence", []))
                        for v in b.get("itemEvidence", {}).values():
                            wanted |= set(v)
                for missing in sorted(wanted - known):
                    report["problems"].append(f"{lesson_id}: {missing} is cited by a question or activity but the evidence document does not define it")
                for it in items:
                    if it["kind"] == "lesson" and it["body"]["id"] == lesson_id:
                        it["body"]["evidence"] = evidence
                report["evidenceEntries"] = report.get("evidenceEntries", 0) + len(known)
    files = []
    for n in range(0, len(items), CHUNK):
        package = {"format": FORMAT, "source": f"extract_docs {n // CHUNK + 1}", "items": items[n:n + CHUNK]}
        path = out_dir / f"package-{n // CHUNK + 1:04d}.json"
        path.write_text(json.dumps(package, ensure_ascii=False, indent=1), encoding="utf-8")
        files.append({"file": path.name, "items": len(package["items"]),
                      "sha256": hashlib.sha256(path.read_bytes()).hexdigest()})
    report["packages"] = files
    (out_dir / "validation.json").write_text(json.dumps(report, ensure_ascii=False, indent=1), encoding="utf-8")
    return report


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    t = sub.add_parser("tracker")
    t.add_argument("tracker")
    b = sub.add_parser("build")
    b.add_argument("manifest")
    b.add_argument("docs_dir")
    b.add_argument("out_dir")
    args = ap.parse_args(argv)
    if args.cmd == "tracker":
        json.dump(parse_tracker(Path(args.tracker).read_text(encoding="utf-8")), sys.stdout, ensure_ascii=False, indent=1)
        print()
        return 0
    report = build(json.loads(Path(args.manifest).read_text(encoding="utf-8")), args.docs_dir, args.out_dir)
    print(json.dumps({k: v for k, v in report.items() if k != "packages"} | {"packages": len(report["packages"])},
                     ensure_ascii=False, indent=1))
    return 1 if report["problems"] else 0


if __name__ == "__main__":
    sys.exit(main())


# ---------- activities: the generic open reader (academy-extract-generic.php axGenericActivities) ----------

G_ACTIVITY_TYPES = [
    ("قراءة موجهة", "guided_reading"), ("guided reading", "guided_reading"),
    ("مشروع بحثي", "research_project"), ("research project", "research_project"),
    ("بحث موجه", "guided_research"), ("guided research", "guided_research"),
    ("دراسة حالة", "case_study"), ("case study", "case_study"),
    ("جدول مقارن", "comparative_table"), ("comparative table", "comparative_table"), ("comparison table", "comparative_table"),
    ("مقارنة علمية", "scholarly_comparison"), ("scholarly comparison", "scholarly_comparison"),
    ("تحليل الأدلة", "evidence_analysis"), ("تحليل الدليل", "evidence_analysis"), ("evidence analysis", "evidence_analysis"),
    ("تحليل المصادر", "source_analysis"), ("تحليل المصدر", "source_analysis"), ("source analysis", "source_analysis"),
    ("تحليل النص", "text_analysis"), ("text analysis", "text_analysis"),
    ("إعادة بناء الحجة", "argument_reconstruction"), ("argument reconstruction", "argument_reconstruction"),
    ("تقييم ذاتي", "self_assessment"), ("self-assessment", "self_assessment"), ("self assessment", "self_assessment"),
    ("إجابة نموذجية", "model_answer"), ("model answer", "model_answer"),
    ("سؤال مفتوح", "open_question"), ("أسئلة مفتوحة", "open_question"), ("open question", "open_question"), ("open-ended", "open_question"), ("open_task", "open_question"),
    ("تأمل", "reflection"), ("reflection", "reflection"),
    ("مقارنة", "scholarly_comparison"), ("comparison", "scholarly_comparison"),
    ("بحث", "guided_research"), ("research", "guided_research"),
    ("حالة", "case_study"), ("قراءة", "guided_reading"), ("reading", "guided_reading"),
]
G_DECLARED_GRADED = [
    ("مطابقة", "matching"), ("matching", "matching"), ("تصنيف", "classification"), ("classification", "classification"),
    ("ترتيب", "ordering"), ("ordering", "ordering"), ("فرز", "sorting"), ("sorting", "sorting"),
    ("صواب وخطأ", "true_false"), ("true/false", "true_false"), ("اختيار من متعدد", "multiple_choice"), ("multiple choice", "multiple_choice"),
    ("املأ الفراغ", "fill_blanks"), ("أكمل الفراغ", "fill_blanks"), ("fill in the blank", "fill_blanks"), ("سيناريو", "scenario"), ("scenario", "scenario"),
]
G_PRIVATE_TYPES = ("reflection", "self_assessment")
G_MODEL_LABEL = re.compile(r"^(?:الإجابة النموذجية|الإجابات النموذجية|إجابة نموذجية|نموذج الإجابة|نماذج الإجابات|الإجابة المقترحة|إجابات مقترحة|مفتاح الإجابة|المفتاح|Model answers?|Suggested answers?|Answer key|Key)(?:\s*[|/]\s*(?:Model answers?|Suggested answers?|Answer key|Key))?\s*(?::|$)\s*(.*)$", re.I | re.S)
G_INTERNAL_LABEL = re.compile(r"^(?:التشغيل|ملاحظات التشغيل|ملاحظة للمطور|ملاحظات للمطور|Delivery|App notes?|Developer notes?|Implementation notes?)(?:\s*[|/:].*)?$|completion_mode|^(?:زر التحقق|زر الإعادة|رسالة الإتمام)\s*:", re.I | re.S)
G_COMPLETION_LABEL = re.compile(r"^(?:الإتمام|يكتمل|Completion)")
G_EVIDENCE_LABEL = re.compile(r"^(?:الأدلة|المصادر|Sources|Evidence)(?:\s*[|/]\s*(?:Sources|Evidence))?\s*:\s*(.*)$", re.S)
G_EVIDENCE_TAIL = re.compile(r"\s*\(?E[0-9]{2}(?:\s*[–—-]\s*E[0-9]{2})?(?:\s*[,،/]\s*E[0-9]{2}(?:\s*[–—-]\s*E[0-9]{2})?)*\)?\s*\.?$")
G_PROMPT = re.compile(r"^(?:[PQ]\s?([0-9]{1,2})|([0-9]{1,2}))\s*[.)\-–:•]\s*(.+)$", re.S)


def _g_activity_text(text):
    if not _ARABIC.search(text):
        return {"ar": "", "en": text.strip()}
    return _g_bi(text)


def _g_activity_type(text, table):
    low = text.lower()
    for kw, kind in table:
        if kw in low:
            return kind
    return None


def generic_activities(lines, lesson_id):
    """(activities, warnings): the activity kept as written, never graded automatically. See the PHP twin."""
    L = re.escape(lesson_id)
    head_re = re.compile(rf"^({L}-A[0-9]{{2}})(?![0-9A-Za-z])\s*[•|:—–-]?\s*(.*)$", re.S)
    groups, pre = [], []
    for style, raw in lines:
        text = (raw or "").strip()
        if not text:
            continue
        m = head_re.match(text)
        if m:
            groups.append({"id": m.group(1), "head": m.group(2), "lines": []})
            continue
        if not groups:
            pre.append((style or "", text))
            continue
        groups[-1]["lines"].append((style or "", text))
    title = None
    is_heading = lambda st: st == "TITLE" or st.startswith("HEADING")  # noqa: E731
    if not groups:
        body = []
        for style, text in pre:
            if title is None and not body and is_heading(style):
                title = text
                continue
            body.append((style, text))
        groups.append({"id": f"{lesson_id}-A01", "head": "", "lines": body})
    else:
        for style, text in pre:
            if title is None and is_heading(style):
                title = text
    out, warnings, seen = [], [], set()
    for index, g in enumerate(groups):
        if g["id"] in seen:
            warnings.append(f"{g['id']}: the activity id is repeated; the second one is not read")
            continue
        seen.add(g["id"])
        labels = [x.strip() for x in re.split(r"\s*•\s*", g["head"]) if x.strip()]
        act = {"id": g["id"], "lessonId": lesson_id, "schemaVersion": 2}
        type_text = " ".join(labels) + " " + (title if index == 0 and title is not None else "")
        first_body = g["lines"][0][1] if g["lines"] else ""
        kind = _g_activity_type(type_text, G_ACTIVITY_TYPES) or _g_activity_type(first_body, G_ACTIVITY_TYPES)
        declared = _g_activity_type(type_text, G_DECLARED_GRADED)
        head_title = None
        for label in labels:
            ob = re.match(r"^(?:هدف التدريب|الهدف|هدف|Objective)\s*:\s*(.*)$", label, re.I | re.S)
            if ob:
                act["objective"] = _g_activity_text(ob.group(1))
                continue
            if re.match(r"^(?:O|OBJ)[0-9]+(?:\s*[/،,]\s*(?:O|OBJ)[0-9]+)*$", label):
                act["objectives"] = re.findall(r"(?:OBJ|O)[0-9]+", label)
                continue
            if re.search(r"[0-9]+\s*(?:دقائق|دقيقة|minutes?)|دقيقتان", label):
                act["duration"] = label
                continue
            if _g_activity_type(label, G_ACTIVITY_TYPES) is not None or _g_activity_type(label, G_DECLARED_GRADED) is not None:
                continue
            if head_title is None:
                head_title = label
        title_text = head_title if head_title is not None else (title if index == 0 else None)
        if title_text is not None:
            act["title"] = _g_activity_text(title_text)
        blocks, prompts, model_blocks, by_prompt, evidence, completion = [], {}, [], {}, [], []
        section, internal = "body", 0
        for style, text in g["lines"]:
            heading = is_heading(style)
            mm = G_MODEL_LABEL.match(text)
            if mm:
                section = "model"
                if mm.group(1).strip():
                    text = mm.group(1).strip()
                else:
                    continue
            elif G_INTERNAL_LABEL.search(text):
                internal += 1
                if heading:
                    section = "internal"
                continue
            elif G_COMPLETION_LABEL.match(text):
                if heading:
                    section = "completion"
                else:
                    completion.append(text)
                continue
            elif G_EVIDENCE_LABEL.match(text):
                ev = G_EVIDENCE_LABEL.match(text)
                evidence = list(dict.fromkeys(evidence + _g_evidence(re.sub(rf"{L}-E", "E", ev.group(1)), lesson_id)))
                continue
            elif heading and section != "body":
                section = "body"
            if section == "internal":
                internal += 1
                continue
            if section == "completion":
                completion.append(text)
                continue
            p = G_PROMPT.match(text)
            if section == "model":
                if p:
                    pid = "P%02d" % int(p.group(1) or p.group(2))
                    by_prompt.setdefault(pid, []).append(_g_activity_text(p.group(3)))
                else:
                    model_blocks.append({"type": "paragraph", "text": _g_activity_text(text)})
                continue
            if heading:
                blocks.append({"type": "heading", "text": _g_activity_text(text)})
                continue
            if p:
                pid = "P%02d" % int(p.group(1) or p.group(2))
                if pid in prompts:
                    warnings.append(f"{g['id']}: prompt {pid} is repeated; kept as text")
                    blocks.append({"type": "paragraph", "text": _g_activity_text(text)})
                    continue
                prompts[pid] = {"id": pid, "text": _g_activity_text(G_EVIDENCE_TAIL.sub("", p.group(3), count=1))}
                pe = _g_evidence(p.group(3), lesson_id)
                if pe:
                    prompts[pid]["evidence"] = pe
                continue
            b = re.match(r"^[-•▪◦*]\s+(.+)$", text, re.S)
            if b:
                blocks.append({"type": "list_item", "text": _g_activity_text(b.group(1))})
                continue
            blocks.append({"type": "paragraph", "text": _g_activity_text(text)})
        if not blocks and not prompts and not model_blocks and not by_prompt:
            warnings.append(f"{g['id']}: no learner-facing text was found")
            continue
        for pid in by_prompt:
            if pid not in prompts:
                warnings.append(f"{g['id']}: model answer {pid} has no prompt")
        act["type"] = kind or "guided_study"
        if kind is None:
            warnings.append(f"{g['id']}: UNSUPPORTED_ACTIVITY_TYPE: no activity type was recognised; shown as guided study")
        if declared is not None:
            act["declaredType"] = declared
            warnings.append(f"{g['id']}: declared {declared} but its items or key were not read; shown as ungraded study, nothing graded")
        has_model = bool(model_blocks or by_prompt)
        act["gradingMode"] = "self_assessed" if has_model else "ungraded"
        act["completionMode"] = "view_model_answer" if has_model else "mark_complete"
        if act["type"] in G_PRIVATE_TYPES:
            act["private"] = True
        if blocks:
            act["blocks"] = blocks
        if prompts:
            act["prompts"] = list(prompts.values())
        if has_model:
            act["modelAnswer"] = {}
            if model_blocks:
                act["modelAnswer"]["blocks"] = model_blocks
            if by_prompt:
                act["modelAnswer"]["byPrompt"] = {k: by_prompt[k] for k in sorted(by_prompt)}
        if evidence:
            act["evidence"] = evidence
        if completion:
            act["completion"] = "\n".join(completion)
        if internal > 0:
            act["internalLines"] = internal
        act["reader"] = "generic-open-1"
        out.append(act)
    return out, warnings
