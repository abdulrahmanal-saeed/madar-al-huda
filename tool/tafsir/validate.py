"""Validate a tafsir source pair without changing one character of it.

Every check returns pass / warn / fail with a human-readable detail. Warnings
are recorded in the report and do not block a release; failures do.
"""

from __future__ import annotations

import re
import unicodedata
from collections import Counter, defaultdict
from dataclasses import dataclass, field
from html.parser import HTMLParser

from .datasets import AYAH_COUNT, SURAH_COUNT
from .sources import SourceError, TafsirSource, expected_keys, load_sources

ALLOWED_TAGS = frozenset(
    {
        "p", "div", "span", "br", "b", "strong", "i", "em", "u", "s",
        "sup", "sub", "small", "blockquote", "ul", "ol", "li", "hr",
        "h1", "h2", "h3", "h4", "h5", "h6",
        "table", "thead", "tbody", "tfoot", "tr", "th", "td",
        "a",
    }
)
ALLOWED_ATTRIBUTES = frozenset({"class", "lang", "dir", "title"})
FORBIDDEN_TAGS = frozenset(
    {
        "script", "style", "iframe", "object", "embed", "form", "input",
        "button", "link", "meta", "base", "svg", "math", "video", "audio",
        "source", "canvas", "template", "noscript", "img", "frame", "frameset",
    }
)
VOID_TAGS = frozenset({"br", "hr", "img", "input", "meta", "link", "source"})
SAFE_URL = re.compile(r"^(?:https://|mailto:)[^\s\"'<>]+$")
AYAH_KEY = re.compile(r"^[1-9][0-9]{0,2}:[1-9][0-9]{0,2}$")


@dataclass
class Check:
    name: str
    status: str  # pass | warn | fail
    detail: str

    @property
    def ok(self) -> bool:
        return self.status != "fail"


@dataclass
class ValidationResult:
    dataset_id: str
    checks: list[Check] = field(default_factory=list)
    facts: dict = field(default_factory=dict)

    @property
    def failures(self) -> list[Check]:
        return [check for check in self.checks if check.status == "fail"]

    @property
    def warnings(self) -> list[Check]:
        return [check for check in self.checks if check.status == "warn"]

    @property
    def ok(self) -> bool:
        return not self.failures

    def add(self, name: str, status: str, detail: str) -> None:
        self.checks.append(Check(name, status, detail))


class _Collector(HTMLParser):
    """Collects tags, attributes and problems from one fragment."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.tags: Counter[str] = Counter()
        self.attributes: Counter[str] = Counter()
        self.forbidden: Counter[str] = Counter()
        self.unknown_attributes: Counter[str] = Counter()
        self.unsafe_urls: list[str] = []
        self.unclosed: list[str] = []
        self.stray_close: list[str] = []
        self._stack: list[str] = []

    def handle_starttag(self, tag, attrs):
        self.tags[tag] += 1
        if tag in FORBIDDEN_TAGS:
            self.forbidden[tag] += 1
        if tag not in VOID_TAGS:
            self._stack.append(tag)
        for name, value in attrs:
            self.attributes[name] += 1
            if name not in ALLOWED_ATTRIBUTES:
                self.unknown_attributes[name] += 1
            if name.startswith("on") or name == "style":
                self.unknown_attributes[name] += 1
            if name in {"href", "src"} and value is not None and not SAFE_URL.match(value):
                self.unsafe_urls.append(value[:80])

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in VOID_TAGS and self._stack and self._stack[-1] == tag:
            self._stack.pop()

    def handle_endtag(self, tag):
        if tag in VOID_TAGS:
            return
        if self._stack and self._stack[-1] == tag:
            self._stack.pop()
        elif tag in self._stack:
            # Close the unclosed elements above it.
            while self._stack and self._stack[-1] != tag:
                self.unclosed.append(self._stack.pop())
            if self._stack:
                self._stack.pop()
        else:
            self.stray_close.append(tag)

    def close(self):
        super().close()
        self.unclosed.extend(reversed(self._stack))
        self._stack.clear()


def _content_width(text: str) -> int:
    """Rough count of letters in a fragment, ignoring markup."""

    return sum(1 for ch in re.sub(r"<[^>]*>", " ", text) if ch.isalpha())


def _latin_ratio(text: str) -> float:
    letters = [ch for ch in re.sub(r"<[^>]*>", " ", text) if ch.isalpha()]
    if not letters:
        return 0.0
    latin = sum(1 for ch in letters if "LATIN" in unicodedata.name(ch, ""))
    return latin / len(letters)


def _arabic_ratio(text: str) -> float:
    letters = [ch for ch in re.sub(r"<[^>]*>", " ", text) if ch.isalpha()]
    if not letters:
        return 0.0
    arabic = sum(1 for ch in letters if "ARABIC" in unicodedata.name(ch, ""))
    return arabic / len(letters)


class _LangCollector(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.lang_nodes: list[tuple[str, str]] = []
        self._current: str | None = None
        self._buffer: list[str] = []

    def handle_starttag(self, tag, attrs):
        lang = dict(attrs).get("lang")
        if lang:
            self._current = lang
            self._buffer = []
            self._tag = tag

    def handle_data(self, data):
        if self._current:
            self._buffer.append(data)

    def handle_endtag(self, tag):
        if self._current and tag == self._tag:
            self.lang_nodes.append((self._current, "".join(self._buffer)))
            self._current = None


def validate_dataset(dataset, source_dir) -> tuple[ValidationResult, TafsirSource | None]:
    result = ValidationResult(dataset.id)
    try:
        source = load_sources(dataset, source_dir)
    except SourceError as error:
        result.add("source", "fail", str(error))
        return result, None

    strength = _validate_structure(source, result)
    _validate_text(source, result)
    _validate_markup(source, result)
    result.facts.update(strength)
    return result, source


def _validate_structure(source: TafsirSource, result: ValidationResult) -> dict:
    rows = source.rows
    canonical = source.canonical_rows()
    references = source.reference_rows()
    expected = expected_keys()

    result.add(
        "source_files",
        "pass",
        f"{source.db_path.name} {source.db_bytes:,} B sha256 {source.db_sha256}; "
        f"{source.json_path.name} {source.json_bytes:,} B sha256 {source.json_sha256}",
    )
    result.add(
        "sqlite_integrity",
        "pass" if source.integrity == "ok" else "fail",
        f"PRAGMA integrity_check = {source.integrity}",
    )
    result.add(
        "sqlite_schema",
        "pass",
        "table tafsir(ayah_key, group_ayah_key, from_ayah, to_ayah, ayah_keys, text) "
        f"with no extra index or trigger; page size {source.page_size}",
    )

    missing = [key for key in expected if key not in rows]
    extra = [key for key in rows if key not in set(expected)]
    result.add(
        "row_count",
        "pass" if len(rows) == AYAH_COUNT else "fail",
        f"{len(rows)} rows (expected {AYAH_COUNT})",
    )
    result.add(
        "verse_keys",
        "pass" if not missing and not extra else "fail",
        f"{len(missing)} missing, {len(extra)} unexpected"
        + (f"; first missing {missing[:5]}" if missing else "")
        + (f"; first unexpected {extra[:5]}" if extra else ""),
    )

    surahs = {int(key.split(":", 1)[0]) for key in rows if ":" in key}
    result.add(
        "surah_coverage",
        "pass" if len(surahs) == SURAH_COUNT else "fail",
        f"{len(surahs)} of {SURAH_COUNT} surahs present",
    )

    malformed = [key for key in rows if not AYAH_KEY.match(key)]
    result.add(
        "key_format",
        "pass" if not malformed else "fail",
        f"{len(malformed)} malformed keys" + (f" e.g. {malformed[:5]}" if malformed else ""),
    )

    # Group heads must own their text, point at themselves and list every member.
    member_of: dict[str, str] = {}
    duplicated_members: list[str] = []
    group_problems: list[str] = []
    for key, row in canonical.items():
        if row.group_ayah_key != key:
            group_problems.append(f"{key}: head points at {row.group_ayah_key}")
        keys = [part.strip() for part in row.ayah_keys.split(",") if part.strip()]
        if not keys:
            group_problems.append(f"{key}: empty ayah_keys")
            continue
        if keys[0] != key:
            group_problems.append(f"{key}: ayah_keys starts with {keys[0]}")
        first, last = keys[0], keys[-1]
        if (row.from_ayah, row.to_ayah) != (first, last):
            group_problems.append(
                f"{key}: from/to {row.from_ayah}/{row.to_ayah} but members "
                f"{first}/{last}"
            )
        for member in keys:
            if member not in rows:
                group_problems.append(f"{key}: member {member} has no row")
                continue
            if member in member_of and member_of[member] != key:
                duplicated_members.append(member)
            member_of[member] = key
            if member != key and rows[member].group_ayah_key != key:
                group_problems.append(
                    f"{key}: member {member} points at {rows[member].group_ayah_key}"
                )
    result.add(
        "group_heads",
        "pass" if not group_problems else "fail",
        f"{len(canonical)} passage heads"
        + (f"; {len(group_problems)} problems: {group_problems[:5]}" if group_problems else ""),
    )
    result.add(
        "group_membership",
        "pass" if not duplicated_members else "fail",
        f"{len(member_of)} ayahs mapped to a passage; "
        f"{len(duplicated_members)} in more than one",
    )

    unowned: list[str] = []
    for key, row in references.items():
        target = row.group_ayah_key
        if target not in rows:
            unowned.append(f"{key} -> {target} (no such ayah)")
        elif target not in canonical:
            unowned.append(f"{key} -> {target} (no text there)")
        elif member_of.get(key) != target:
            unowned.append(f"{key} -> {target} (not listed by its head)")
    result.add(
        "empty_text_references",
        "pass" if not unowned else "fail",
        f"{len(references)} ayahs share a neighbour's passage"
        + (f"; {len(unowned)} unresolved: {unowned[:5]}" if unowned else ""),
    )

    # A cycle needs a head that points at something other than itself; heads are
    # checked above, and references resolve to heads, so this is the closure.
    cycles: list[str] = []
    for key in rows:
        seen: set[str] = set()
        cursor = key
        while cursor in rows and cursor not in seen:
            seen.add(cursor)
            target = rows[cursor].group_ayah_key
            if target == cursor:
                cursor = ""
                break
            cursor = target
        if cursor in seen:
            cycles.append(key)
    result.add(
        "circular_references",
        "pass" if not cycles else "fail",
        f"{len(cycles)} ayahs reach a loop",
    )

    json_keys = set(source.document)
    result.add(
        "json_keys",
        "pass" if json_keys == set(rows) else "fail",
        f"{len(json_keys)} JSON keys; "
        f"{len(json_keys - set(rows))} not in SQLite, "
        f"{len(set(rows) - json_keys)} not in JSON",
    )

    text_mismatch: list[str] = []
    ref_mismatch: list[str] = []
    for key, row in rows.items():
        value = source.document.get(key)
        if isinstance(value, dict):
            text = value.get("text", "")
            if not isinstance(text, str):
                text_mismatch.append(f"{key}: JSON text is not a string")
                continue
            if text != row.text:
                text_mismatch.append(key)
            stated = value.get("ayah_keys")
            if stated is not None:
                if isinstance(stated, list):
                    stated = ",".join(str(part) for part in stated)
                if str(stated) != row.ayah_keys:
                    ref_mismatch.append(key)
        elif isinstance(value, str):
            if value != row.group_ayah_key or row.text.strip():
                ref_mismatch.append(key)
        else:
            text_mismatch.append(f"{key}: JSON value is {type(value).__name__}")
    result.add(
        "json_sqlite_text",
        "pass" if not text_mismatch else "fail",
        f"{len(text_mismatch)} text differences"
        + (f"; e.g. {text_mismatch[:5]}" if text_mismatch else ""),
    )
    result.add(
        "json_sqlite_references",
        "pass" if not ref_mismatch else "fail",
        f"{len(ref_mismatch)} reference differences"
        + (f"; e.g. {ref_mismatch[:5]}" if ref_mismatch else ""),
    )

    counts = Counter(len(row.ayah_keys.split(",")) for row in canonical.values())
    longest = max(canonical.values(), key=lambda row: len(row.ayah_keys.split(",")))
    lengths = [len(row.text) for row in canonical.values()]
    facts = {
        "rows": len(rows),
        "canonical_texts": len(canonical),
        "reference_rows": len(references),
        "group_sizes": dict(sorted(counts.items())),
        "longest_group": {
            "key": longest.ayah_key,
            "ayahs": len(longest.ayah_keys.split(",")),
        },
        "text_characters": sum(lengths),
        "mean_text_characters": round(sum(lengths) / len(lengths), 1),
        "longest_text": {
            "key": max(canonical.values(), key=lambda row: len(row.text)).ayah_key,
            "characters": max(lengths),
        },
    }
    return facts


def _validate_text(source: TafsirSource, result: ValidationResult) -> None:
    problematic: list[str] = []
    controls: Counter[str] = Counter()
    replacement = 0
    bidi_marks = 0
    for key, row in source.rows.items():
        try:
            row.text.encode("utf-8", errors="strict")
        except UnicodeEncodeError:
            problematic.append(key)
        for ch in row.text:
            if ch in "\n\t\r":
                continue
            category = unicodedata.category(ch)
            if category in {"Cc", "Cf"} and ch not in "\u200f\u200e":
                controls[hex(ord(ch))] += 1
            if ch == "\ufffd":
                replacement += 1
            if ch in "\u202a\u202b\u202c\u202d\u202e":
                bidi_marks += 1
    result.add(
        "utf8",
        "pass" if not problematic else "fail",
        f"all {len(source.rows)} texts are valid UTF-8"
        + (f"; {len(problematic)} not" if problematic else ""),
    )
    result.add(
        "control_characters",
        "pass" if not controls else "warn",
        f"{sum(controls.values())} control characters"
        + (f" {dict(controls)}" if controls else ""),
    )
    result.add(
        "replacement_characters",
        "pass" if replacement == 0 else "fail",
        f"{replacement} U+FFFD replacement characters",
    )
    result.add(
        "bidi_controls",
        "pass" if bidi_marks == 0 else "warn",
        f"{bidi_marks} explicit bidi override characters",
    )

    # Script check: the dataset's declared language should dominate its text.
    sample = [row.text for row in source.canonical_rows().values()]
    joined = " ".join(sample)
    if source.dataset.language == "ar":
        ratio = _arabic_ratio(joined)
        result.add(
            "script",
            "pass" if ratio > 0.5 else "fail",
            f"{ratio:.1%} of letters are Arabic",
        )
    else:
        ratio = _latin_ratio(joined)
        arabic = _arabic_ratio(joined)
        result.add(
            "script",
            "pass" if ratio > 0.5 else "fail",
            f"{ratio:.1%} of letters are Latin, {arabic:.1%} Arabic (Quran quotations)",
        )


def _validate_markup(source: TafsirSource, result: ValidationResult) -> None:
    tags: Counter[str] = Counter()
    attributes: Counter[str] = Counter()
    forbidden: Counter[str] = Counter()
    unknown: Counter[str] = Counter()
    unsafe: list[str] = []
    unbalanced: list[str] = []
    lang_nodes: list[tuple[str, str]] = []

    for key, row in source.canonical_rows().items():
        parser = _Collector()
        parser.feed(row.text)
        parser.close()
        tags.update(parser.tags)
        attributes.update(parser.attributes)
        forbidden.update(parser.forbidden)
        unknown.update(parser.unknown_attributes)
        unsafe.extend(parser.unsafe_urls)
        if parser.unclosed or parser.stray_close:
            unbalanced.append(
                f"{key}: unclosed {parser.unclosed[:3]} stray {parser.stray_close[:3]}"
            )
        if source.dataset.language == "en":
            lang = _LangCollector()
            lang.feed(row.text)
            lang.close()
            lang_nodes.extend(lang.lang_nodes)

    result.add(
        "html_tags",
        "pass" if not forbidden else "fail",
        f"tags {dict(sorted(tags.items()))}"
        + (f"; forbidden {dict(forbidden)}" if forbidden else ""),
    )
    unknown_tags = sorted(set(tags) - ALLOWED_TAGS)
    result.add(
        "html_unknown_tags",
        "pass" if not unknown_tags else "warn",
        f"unknown tags {unknown_tags}" if unknown_tags else "every tag is in the allow-list",
    )
    result.add(
        "html_attributes",
        "pass" if not unknown else "fail",
        f"attributes {dict(sorted(attributes.items()))}"
        + (f"; not allowed {dict(unknown)}" if unknown else ""),
    )
    result.add(
        "html_urls",
        "pass" if not unsafe else "fail",
        f"{len(unsafe)} unsafe URLs" + (f" e.g. {unsafe[:3]}" if unsafe else ""),
    )
    result.add(
        "html_structure",
        "pass" if not unbalanced else "warn",
        f"{len(unbalanced)} passages with imperfect nesting"
        + (f"; e.g. {unbalanced[:3]}" if unbalanced else ""),
    )

    # Repeated identical passages across different groups.
    by_text: dict[str, list[str]] = defaultdict(list)
    for key, row in source.canonical_rows().items():
        by_text[row.text].append(key)
    duplicated = {text: keys for text, keys in by_text.items() if len(keys) > 1}
    result.add(
        "duplicate_passages",
        "pass" if not duplicated else "warn",
        f"{len(duplicated)} identical passages stored under different heads"
        + (f"; e.g. {list(duplicated.values())[:3]}" if duplicated else ""),
    )

    if source.dataset.language == "en" and lang_nodes:
        distinct = sorted({lang for lang, _ in lang_nodes})
        mismatched = [
            lang
            for lang, text in lang_nodes
            if lang not in {"en", "ar"} and _latin_ratio(text) > 0.5 and len(text) > 40
        ]
        result.add(
            "language_attributes",
            "pass" if not mismatched else "warn",
            f"{len(lang_nodes):,} nodes carry a lang attribute; {len(distinct)} "
            f"distinct values ({', '.join(distinct[:8])}…); {len(mismatched):,} nodes "
            "mark Latin text with a non-English lang. A language detector evidently "
            "annotated the published file; the attributes are kept as-is and the "
            "reader takes direction from the dataset language.",
        )


def validate_all(datasets, source_dir) -> tuple[list[ValidationResult], dict]:
    results = []
    sources = {}
    for dataset in datasets:
        result, source = validate_dataset(dataset, source_dir)
        results.append(result)
        if source is not None:
            sources[dataset.id] = source
    return results, sources
