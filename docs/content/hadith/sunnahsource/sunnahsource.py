#!/usr/bin/env python3
"""SunnahSource import adapter: fetch, normalise, verify, compare. It FEEDS the existing import pipeline; it does
not replace the local database, and the app never calls the API.

What is known and what is not
  * Known (public pages): SunnahSource is a paid API by Hafiz Developers; keys, the endpoint and the documentation
    are e-mailed after approval; no terms about caching, permanent storage or redistribution are published.
  * NOT known until the vendor's documentation is provided: the endpoint paths, the authentication style, the
    pagination and the response shape. They are therefore CONFIGURATION (see .env.example and `mapping.example.json`),
    and the code never guesses an endpoint or sends a key to a host that is not allowed.

Safety rules enforced here
  * keys only from the environment / a private env file outside the repository; redacted from every message, log,
    checkpoint and file; sent only over HTTPS to an allowed host;
  * one request at a time, spaced; retry with back-off only for network/5xx errors; HTTP 401/403/429/451 stop the run;
  * a checkpoint after every page; raw responses only in a private folder;
  * a FULL download needs SUNNAHSOURCE_TERMS_REF (the vendor's written confirmation of permanent storage and offline
    redistribution). Without it only a small sample (≤ 25 items per book) can be fetched, to study the structure.
  * an importable edition is produced only with that reference; the source is never marked `redistribution: allowed`
    on the strength of a key.
"""
import argparse
import hashlib
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(HERE.parent / "collections"))
from sunnahsource_config import (AUTHORS, BOOKS, COMPARE_ONLY, EXISTING_BOOK_IDS, MAX_PER_PAGE, NEW_BOOK_IDS, PRIORITY, ConfigError, Settings, ensure_private_output, redact)  # noqa: E402

SAMPLE_LIMIT = 25
STOP_CODES = {401, 403, 429, 451}
MAX_BYTES = 16 * 1024 * 1024
USER_AGENT = "MadarAlHudaImportTool/1.0 (licensed API client)"


class Stop(Exception):
    pass


def now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def write_atomic(path: Path, data: bytes) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".part")
    tmp.write_bytes(data)
    os.replace(tmp, path)


# --------------------------------------------------------------------------- client

class _NoRedirect(urllib.request.HTTPRedirectHandler):
    """A redirect could carry the key to another host. None is followed: it stops the run."""
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def build_opener():
    return urllib.request.build_opener(_NoRedirect)


class Client:
    def __init__(self, settings: Settings, opener=None, sleep=time.sleep, clock=time.monotonic, retries: int = 4):
        self.s, self.sleep, self.clock, self.retries = settings, sleep, clock, retries
        self.opener = opener or build_opener()
        self.last = None

    def url_for(self, book: str, params: dict) -> str:
        """The request URL: the allowed https base + the query. The key is NOT in it (it travels in a header)."""
        if book not in BOOKS:
            raise ConfigError(f"unknown book {book!r}")
        query = {"book": book, **params}
        if int(query.get("per_page", 1)) > MAX_PER_PAGE:
            raise ConfigError(f"per_page may not exceed {MAX_PER_PAGE}")
        return self.s.base_url + "?" + urllib.parse.urlencode(query)

    def _check_final(self, response, expected: str) -> None:
        final = getattr(response, "geturl", lambda: expected)()
        if urllib.parse.urlsplit(final).netloc.lower() != urllib.parse.urlsplit(expected).netloc.lower() or not final.startswith("https://"):
            raise Stop("the answer came from a different address than the one requested; stopping")

    def get_json(self, book: str, params: dict):
        attempt, waited = 0, False
        url = self.url_for(book, params)
        while True:
            if self.last is not None:
                wait = self.s.delay - (self.clock() - self.last)
                if wait > 0:
                    self.sleep(wait)
            self.last = self.clock()
            request = urllib.request.Request(url, headers={"X-API-Key": self.s.key(book), "Accept": "application/json", "User-Agent": USER_AGENT})
            try:
                with self.opener.open(request, timeout=30) as response:
                    self._check_final(response, url)
                    body = response.read(MAX_BYTES + 1)
                    if len(body) > MAX_BYTES:
                        raise Stop("an answer is larger than the allowed size")
                    return body
            except urllib.error.HTTPError as error:
                if 300 <= error.code < 400:
                    raise Stop(f"HTTP {error.code} redirect for {book}: not followed, so the key cannot reach another host")
                if error.code == 404:
                    return error.read() if hasattr(error, "read") else b""      # the API answers a missing number with 404 + JSON
                if error.code in STOP_CODES:
                    retry = error.headers.get("Retry-After") if error.headers else None
                    if error.code == 429 and retry and str(retry).isdigit() and int(retry) <= 120 and not waited:
                        waited = True
                        self.sleep(int(retry))
                        continue
                    raise Stop(f"HTTP {error.code} for {book}: an access restriction; stopping without trying to get around it")
                if error.code >= 500 and attempt < self.retries:
                    attempt += 1
                    self.sleep(min(60, 2 ** attempt))
                    continue
                raise Stop(f"HTTP {error.code} for {book}")
            except (urllib.error.URLError, TimeoutError, ConnectionError) as error:
                if attempt < self.retries:
                    attempt += 1
                    self.sleep(min(60, 2 ** attempt))
                    continue
                raise Stop(redact(f"network error for {book}: {error}", self.s.secrets()))


# --------------------------------------------------------------------------- files (owner-only) and checkpoints

def make_private_dirs(folder: Path) -> None:
    """Creates every missing folder level owner-only (mkdir's mode applies to the last level only)."""
    missing = []
    probe = folder
    while not probe.exists():
        missing.append(probe)
        probe = probe.parent
    for level in reversed(missing):
        level.mkdir(mode=0o700)
        os.chmod(level, 0o700)


def write_private(path: Path, data: bytes) -> None:
    make_private_dirs(path.parent)
    tmp = path.with_suffix(path.suffix + ".part")
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "wb") as handle:
        handle.write(data)
    os.replace(tmp, path)


def seal(checkpoint: dict) -> dict:
    body = {k: v for k, v in checkpoint.items() if k != "checkpointSha256"}
    body["checkpointSha256"] = hashlib.sha256(json.dumps(body, sort_keys=True, ensure_ascii=False).encode()).hexdigest()
    return body


def load_checkpoint(folder: Path, book: str) -> dict:
    """A new checkpoint, or the stored one after proving that it and every page it lists are intact."""
    path = folder / "checkpoint.json"
    if not path.exists():
        return {"version": 2, "book": book, "perPage": MAX_PER_PAGE, "total": None, "totalPages": None, "nextPage": 1, "done": False,
                "items": 0, "pages": {}, "createdAt": now()}
    try:
        stored = json.loads(path.read_text(encoding="utf-8"))
    except ValueError:
        raise Stop(f"{book}: the checkpoint is not readable; move the folder away and start again")
    if seal(stored)["checkpointSha256"] != stored.get("checkpointSha256"):
        raise Stop(f"{book}: the checkpoint's SHA-256 does not match (edited or damaged); not resuming")
    if stored.get("book") != book or stored.get("perPage") != MAX_PER_PAGE:
        raise Stop(f"{book}: the checkpoint was made with another book or page size; start a new folder instead of mixing pages")
    for number, page in stored["pages"].items():
        file = folder / "raw" / f"page-{int(number):05d}.json"
        if not file.exists() or hashlib.sha256(file.read_bytes()).hexdigest() != page["sha256"]:
            raise Stop(f"{book}: page {number} does not match its recorded SHA-256; not resuming")
    expected = {f"page-{int(n):05d}.json" for n in stored["pages"]}
    present = {f.name for f in (folder / "raw").glob("*")} if (folder / "raw").exists() else set()
    if present - expected:
        raise Stop(f"{book}: files in raw/ that the checkpoint does not list ({len(present - expected)}); not resuming")
    return stored


def save_checkpoint(folder: Path, checkpoint: dict) -> dict:
    sealed = seal(checkpoint)
    write_private(folder / "checkpoint.json", (json.dumps(sealed, indent=1) + "\n").encode())
    return sealed


# --------------------------------------------------------------------------- fetch

def check_page(book: str, data, page: int, state: dict, seen: set) -> list:
    """The shape the API was verified to have. Anything else stops the run instead of being guessed at."""
    if not isinstance(data, dict) or not isinstance(data.get("hadiths"), list):
        raise Stop(f"{book}: the answer has no hadiths list (the API changed?)")
    for key in ("page", "perPage", "total", "totalPages"):
        if not isinstance(data.get(key), int):
            raise Stop(f"{book}: '{key}' is missing from the answer")
    if data["page"] != page or data["perPage"] != state["perPage"]:
        raise Stop(f"{book}: asked for page {page} of {state['perPage']} and got page {data['page']} of {data['perPage']}")
    if state["total"] is not None and (data["total"] != state["total"] or data["totalPages"] != state["totalPages"]):
        raise Stop(f"{book}: the book's size changed during the download ({state['total']} -> {data['total']}); start again")
    ids = [h.get("id") for h in data["hadiths"]]
    # Ids are record keys, not positions (one record can carry a far larger id than its neighbours), so they are only
    # required to be integers and never repeat: not inside the page and not against any page already stored.
    if any(not isinstance(i, int) for i in ids) or len(set(ids)) != len(ids):
        raise Stop(f"{book}: page {page} has repeated or non-integer ids")
    if seen & set(ids):
        raise Stop(f"{book}: page {page} repeats records of an earlier page")
    expected = state["perPage"] if page < data["totalPages"] else data["total"] - state["perPage"] * (page - 1)
    if len(ids) != expected:
        raise Stop(f"{book}: page {page} has {len(ids)} records, expected {expected} (a record would be skipped or doubled)")
    return ids


def fetch_book(client: Client, book: str, out: Path, max_pages=None) -> dict:
    """Pages 1..totalPages at the server's maximum of 50 per page; a checkpoint after each page; safe to resume."""
    folder = Path(out) / book
    state = load_checkpoint(folder, book)
    seen = {h["id"] for h in load_raw(Path(out), book)}
    fetched = 0
    while not state["done"]:
        if max_pages is not None and fetched >= max_pages:
            break
        page = state["nextPage"]
        body = client.get_json(book, {"page": page, "per_page": state["perPage"]})
        try:
            data = json.loads(body)
        except ValueError:
            raise Stop(f"{book}: page {page} is not JSON")
        ids = check_page(book, data, page, state, seen)
        if page == 1:
            state.update(total=data["total"], totalPages=data["totalPages"], bookInfo=data.get("book", {}))
        write_private(folder / "raw" / f"page-{page:05d}.json", body)
        state["pages"][str(page)] = {"sha256": hashlib.sha256(body).hexdigest(), "items": len(ids)}
        state["items"] += len(ids)
        seen.update(ids)
        state["nextPage"] = page + 1
        if page >= state["totalPages"]:
            if state["items"] != state["total"]:
                raise Stop(f"{book}: {state['items']} hadiths received, the API reports {state['total']}")
            state["done"] = True
        state = save_checkpoint(folder, state)
        fetched += 1
    return state


def fetch_sample(client: Client, book: str, out: Path, count: int) -> dict:
    """A small first page for studying the structure. Kept apart from the full download, so the two never mix."""
    count = max(1, min(count, SAMPLE_LIMIT))
    body = client.get_json(book, {"page": 1, "per_page": count})
    data = json.loads(body)
    if not isinstance(data, dict) or not isinstance(data.get("hadiths"), list):
        raise Stop(f"{book}: unexpected sample answer")
    write_private(Path(out) / "sample" / book / "sample.json", body)
    return {"book": book, "items": len(data["hadiths"]), "reportedTotal": data.get("total")}


def load_raw(out: Path, book: str, require_done: bool = False) -> list:
    """The records of the pages the checkpoint lists, and only those: the checkpoint itself and every page are verified first (SHA-256),
    extra, missing or modified files are refused. With `require_done` an incomplete download is refused too, and the total number of
    records and the uniqueness of their ids are checked, so nothing is built from half a book."""
    folder = Path(out) / book
    if not (folder / "checkpoint.json").exists():
        if require_done:
            raise Stop(f"{book}: nothing was downloaded")
        return []
    state = load_checkpoint(folder, book)
    if require_done:
        if not state["done"] or state["total"] is None:
            raise Stop(f"{book}: the download is not finished ({state['items']} of {state['total']} records); nothing is built from an incomplete book")
        if sorted(int(n) for n in state["pages"]) != list(range(1, state["totalPages"] + 1)):
            raise Stop(f"{book}: pages are missing from the checkpoint")
    items = []
    for number in sorted(state["pages"], key=int):
        page = json.loads((folder / "raw" / f"page-{int(number):05d}.json").read_text(encoding="utf-8"))
        rows = page.get("hadiths", [])
        if len(rows) != state["pages"][number]["items"]:
            raise Stop(f"{book}: page {number} holds {len(rows)} records, the checkpoint says {state['pages'][number]['items']}")
        items += rows
    ids = [h.get("id") for h in items]
    if len(set(ids)) != len(ids):
        raise Stop(f"{book}: record ids are not unique")
    if require_done and len(items) != state["total"]:
        raise Stop(f"{book}: {len(items)} records read, the API reported {state['total']}")
    return items


# --------------------------------------------------------------------------- normalise / verify

def text_of(value) -> str:
    return value if isinstance(value, str) else ""


def normalise(items: list, book: str = "") -> list:
    """The API's own fields, unchanged. The Arabic text keeps its isnad and matn together: neither is guessed at."""
    records = []
    for index, item in enumerate(items, start=1):
        chapter, arabic, english = item.get("chapter") or {}, item.get("arabic") or {}, item.get("english") or {}
        records.append({
            "id": item.get("id"), "recordKey": f"sunnahsource:{book}:{item.get('id')}" if book else "",
            "number": str(item.get("hadithNumber", "")).strip(), "order": index,
            "chapterId": str(item.get("chapterId", "")).strip(),
            "kitab": {"number": str(chapter.get("number", "")).strip(), "ar": text_of(chapter.get("arabic")).strip(), "en": text_of(chapter.get("english")).strip()},
            "heading": {"ar": text_of(arabic.get("heading")).strip(), "en": text_of(english.get("heading")).strip()},
            "arabic": text_of(arabic.get("hadith")).strip(), "english": text_of(english.get("hadith")).strip(),
            "narratorEn": text_of(english.get("narrator")).strip(),
            "grading": text_of(item.get("grading")).strip(), "gradeArabic": text_of(item.get("gradeArabic")).strip(),
            "sunnahRef": text_of(item.get("sunnahRef")).strip(), "inBookRef": text_of(item.get("inBookRef")).strip(),
            "rawSha256": hashlib.sha256(json.dumps(item, sort_keys=True, ensure_ascii=False).encode()).hexdigest(),
        })
    return records


def verify_records(book: str, records: list, reported_total=None) -> dict:
    """Counts only (never wording): numbering, structure, empty fields, and the figure the vendor reports against what arrived."""
    numbers = [r["number"] for r in records]
    seen, dup = set(), []
    for n in numbers:
        (dup.append(n) if n in seen else seen.add(n))
    numeric = sorted({int(n) for n in numbers if re.fullmatch(r"\d+", n)})
    present = set(numeric)
    gaps = [n for n in range(numeric[0], numeric[-1] + 1) if n not in present] if numeric else []
    kitabs = {(r["kitab"]["number"], r["kitab"]["ar"], r["kitab"]["en"]) for r in records}
    return {
        "book": book, "received": len(records), "reportedByPanel": BOOKS[book]["reported"], "reportedByApi": reported_total,
        "matchesPanel": len(records) == BOOKS[book]["reported"], "matchesApiTotal": reported_total is None or len(records) == reported_total,
        "emptyNumber": sum(1 for n in numbers if not n), "nonNumericNumbers": sum(1 for n in numbers if n and not re.fullmatch(r"\d+", n)),
        "duplicateNumbers": sorted(set(dup))[:20], "duplicateCount": len(dup), "numberGapsCount": len(gaps), "numberGapsFirst": gaps[:20],
        "highestNumber": numeric[-1] if numeric else None,
        "emptyArabic": sum(1 for r in records if not r["arabic"]), "emptyEnglish": sum(1 for r in records if not r["english"]),
        "withGrade": sum(1 for r in records if r["grading"] or r["gradeArabic"]), "withArabicGrade": sum(1 for r in records if r["gradeArabic"]),
        "withEnglishNarratorLine": sum(1 for r in records if r["narratorEn"]),
        "kitabs": len(kitabs), "withoutKitab": sum(1 for r in records if not (r["kitab"]["ar"] or r["kitab"]["en"])),
        "withHeading": sum(1 for r in records if r["heading"]["ar"] or r["heading"]["en"]),
        "chapterIdEqualsKitabNumber": sum(1 for r in records if r["chapterId"] == r["kitab"]["number"]),
        "withSunnahRef": sum(1 for r in records if r["sunnahRef"]), "withInBookRef": sum(1 for r in records if r["inBookRef"]),
        "compareOnly": book in COMPARE_ONLY,
    }


# --------------------------------------------------------------------------- compare (no wording in the output)

def compare_numbered(ours: dict, theirs: dict) -> dict:
    """Our texts against SunnahSource's, by number. Statuses (numbers and counts only, never wording):
    exact, formatting_only, similar (differ only in letter forms), ours_inside_theirs / theirs_inside_ours (one is a part of the
    other once letter forms are folded: typically a quoted matn against the same with its isnad line), different, missing_in_source,
    and only_in_source. Only `exact` can ever justify linking two records; every other status is for a reviewer."""
    import match_book as mb
    names = ("exact", "formatting_only", "similar", "ours_inside_theirs", "theirs_inside_ours", "different")
    result = {name: [] for name in names}
    result.update(missing_in_source=[], only_in_source=sorted(set(theirs) - set(ours)))
    for number, text in ours.items():
        other = theirs.get(number)
        if other is None:
            result["missing_in_source"].append(number)
        elif mb.strict_key(text) == mb.strict_key(other):
            result["exact"].append(number)
        elif mb.formatting_key(text) == mb.formatting_key(other):
            result["formatting_only"].append(number)
        elif mb.search_key(text) == mb.search_key(other):
            result["similar"].append(number)
        elif mb.search_key(text) and mb.search_key(text) in mb.search_key(other):
            result["ours_inside_theirs"].append(number)
        elif mb.search_key(other) and mb.search_key(other) in mb.search_key(text):
            result["theirs_inside_ours"].append(number)
        else:
            result["different"].append(number)
    result["counts"] = {k: len(v) for k, v in result.items() if isinstance(v, list)}
    # How close the folded texts are (0..1), by number, and three bands for a reviewer's worklist. Numbers only.
    from difflib import SequenceMatcher
    ratios = {n: round(SequenceMatcher(None, mb.search_key(ours[n]), mb.search_key(theirs[n]), autojunk=False).ratio(), 2)
              for n in ours if n in theirs}
    result["ratios"] = ratios
    result["bands"] = {"minor_wording_differences": sorted((n for n, r in ratios.items() if r >= 0.9), key=_numkey),
                       "notable_differences": sorted((n for n, r in ratios.items() if 0.6 <= r < 0.9), key=_numkey),
                       "major_difference_check_numbering_or_text": sorted((n for n, r in ratios.items() if r < 0.6), key=_numkey)}
    return result


def offset_runs(ours: dict, theirs: dict, window: int = 2, floor: float = 0.75, prefix: int = 300) -> dict:
    """Where the two numberings disagree. For each of our numbers the best match among their numbers n-window..n+window is found (on the
    folded start of the text); runs of consecutive numbers with the same offset are reported. An offset of -1 means: our number n is their
    number n-1. Numbers only, never wording. A text that matches no neighbour well has offset None."""
    import match_book as mb
    from difflib import SequenceMatcher
    folded_theirs = {n: mb.search_key(t)[:prefix] for n, t in theirs.items()}
    offsets = {}
    for n in sorted(ours, key=_numkey):
        if not n.isdigit():
            continue
        mine = mb.search_key(ours[n])[:prefix]
        scored = {}
        for d in [0] + [x for k in range(1, window + 1) for x in (-k, k)]:
            other = folded_theirs.get(str(int(n) + d))
            if other is not None:
                scored[d] = SequenceMatcher(None, mine, other, autojunk=False).ratio()
        best = max(scored, key=scored.get) if scored else None
        offsets[int(n)] = best if best is not None and scored[best] >= floor else None
    runs, start, current, previous = [], None, "start", None
    for n in sorted(offsets):
        if offsets[n] != current:
            if start is not None:
                runs.append({"from": start, "to": previous, "offset": current, "count": previous - start + 1})
            start, current = n, offsets[n]
        previous = n
    if start is not None:
        runs.append({"from": start, "to": previous, "offset": current, "count": previous - start + 1})
    tally = {}
    for v in offsets.values():
        tally[str(v)] = tally.get(str(v), 0) + 1
    long_runs = [r for r in runs if r["count"] >= 9]
    return {"byOffset": tally, "runsOfNineOrMore": long_runs, "nonZeroRuns": [r for r in long_runs if r["offset"] not in (0, None)]}


def _numkey(number: str):
    match = re.match(r"(\d+)(.*)", number)
    return (int(match.group(1)), match.group(2)) if match else (10 ** 9, number)


# --------------------------------------------------------------------------- edition for match_book

SOURCE_ID = "sunnahsource"
# A book the source serves only in part is not described as complete.
PARTIAL = {"ahmad": {"ar": "جزء من المسند كما تقدمه المصدر (1374 رواية)، وليس المسند كاملًا.",
                     "en": "Part of the Musnad as the source serves it (1,374 records), not the complete Musnad."}}


def provenance_part(book: str, records: list, settings: Settings, api_info: dict, placeholder: bool = False) -> dict:
    fingerprint = hashlib.sha256("".join(r["rawSha256"] for r in records).encode()).hexdigest()
    return {"sourceId": SOURCE_ID, "name": {"ar": "SunnahSource", "en": "SunnahSource"}, "credit": {"ar": "SunnahSource.org", "en": "SunnahSource.org"},
            "author": "not stated by the source", "editor": "not stated by the source", "publisher": "SunnahSource (sunnahsource.org)",
            "edition": "SunnahSource: " + str(api_info.get("name") or BOOKS[book]["name"]),
            "year": "not stated by the source",
            "numbering": "sunnah.com reference numbers as served by the API (letters such as 8a occur); the API's own wording: 'Use the sunnah.com reference number'",
            "url": "https://sunnahsource.org/hadithapis/api/?book=" + book,
            "licence": "written confirmation: " + settings.terms_ref if settings.terms_ref else "PENDING: no written confirmation recorded",
            "dataVersion": f"API snapshot {now()[:10]}; {len(records)} records; the API publishes no version number",
            "sha256": fingerprint, "extractedAt": now()[:10],
            "redistribution": "allowed" if settings.terms_ref else "pending", "modification": "forbidden"}


def slug_id(prefix: str, *parts) -> str:
    return re.sub(r"[^a-z0-9_-]+", "-", "-".join([prefix, *map(str, parts)]).lower()).strip("-")[:64]


def build_structure(book_id: str, records: list):
    """Collection > Book (kitab: chapter.number/arabic/english) > Chapter (bab: the heading).

    A bab exists only where the API gives a heading, and one contiguous run of the same heading is one bab. A hadith with no heading
    is NOT attached to the nearest bab: it sits directly under its kitab. chapterId alone is never an identity: a kitab is the
    triple (number, Arabic, English)."""
    chapters, entries_chapter, kitab_ids, order_in = [], [], {}, {}
    current_bab = None
    previous_kitab = None
    for r in records:
        key = (r["kitab"]["number"], r["kitab"]["ar"], r["kitab"]["en"])
        if not any(key[1:]) and not key[0]:
            raise ConfigError(f"record {r['number']} has no kitab information; a chapter is not invented for it")
        if key not in kitab_ids:
            # A chapter id belongs to ONE book (the server refuses an id another book uses), so it carries the book's id.
            kid = slug_id(book_id, "k", key[0] or len(kitab_ids) + 1)
            if any(c["id"] == kid for c in chapters):
                kid = slug_id(book_id, "k", key[0], len(kitab_ids) + 1)
            kitab_ids[key] = kid
            chapters.append({"id": kid, "parentId": None, "title": {"ar": key[1], "en": key[2]}, "sortOrder": len(kitab_ids)})
        kid = kitab_ids[key]
        if key != previous_kitab:
            previous_kitab, current_bab = key, None
        heading = (r["heading"]["ar"], r["heading"]["en"])
        if heading != ("", ""):
            if current_bab is None or current_bab[0] != heading:
                order_in[kid] = order_in.get(kid, 0) + 1
                bid = slug_id(kid, "b", order_in[kid])
                chapters.append({"id": bid, "parentId": kid, "title": {"ar": heading[0], "en": heading[1]}, "sortOrder": order_in[kid]})
                current_bab = (heading, bid)
            entries_chapter.append(current_bab[1])
        else:
            current_bab = None              # an unheaded hadith ends the run: the next heading starts a new bab
            entries_chapter.append(kid)
    return chapters, entries_chapter


def entry_numbers(records: list, frozen=None) -> list:
    """The label shown for each record. Separate from its identity (the record key): a label, once shown, is kept in the id registry and
    never changes, even if the source renumbers or adds records. A record gets, from what the source gives and nothing else:
    its sunnah.com number when that identifies one record; else the number together with the source's in-book reference, else its sunnah
    reference, else its record id. A new label never takes one already shown to another record."""
    frozen = frozen or {}
    count = {}
    for r in records:
        count[r["number"]] = count.get(r["number"], 0) + 1
    in_book, sunnah = {}, {}
    for r in records:
        in_book[r["inBookRef"]] = in_book.get(r["inBookRef"], 0) + 1
        sunnah[r["sunnahRef"]] = sunnah.get(r["sunnahRef"], 0) + 1
    taken = {frozen[r["recordKey"]] for r in records if r.get("recordKey") in frozen}
    out = []
    for r in records:
        if r.get("recordKey") in frozen:
            out.append(frozen[r["recordKey"]])
            continue
        if r["number"] and count[r["number"]] == 1:
            label = r["number"]
        else:
            extra = (r["inBookRef"] if r["inBookRef"] and in_book[r["inBookRef"]] == 1 else
                     r["sunnahRef"] if r["sunnahRef"] and sunnah[r["sunnahRef"]] == 1 and r["sunnahRef"] != r["number"] else f"id {r['id']}")
            label = f"{r['number']} · {extra}" if r["number"] else extra
        if label in taken:
            label = f"{r['number']} · id {r['id']}" if r["number"] else f"id {r['id']}"
        if label in taken:
            label = f"id {r['id']}"
        taken.add(label)
        out.append(label)
    return out


def importable(records: list) -> tuple:
    """(records with Arabic text, ids of those without). A hadith without its Arabic text is not imported and not invented: it is listed."""
    return [r for r in records if r["arabic"]], [r["id"] for r in records if not r["arabic"]]


def to_edition(book: str, records: list, settings: Settings, api_info: dict, validate_only: bool = False, registry=None) -> dict:
    """The private edition file for match_book.py. Needs the vendor's written confirmation (SUNNAHSOURCE_TERMS_REF);
    `validate_only` builds it with the licence marked 'pending' so the structure can be checked, and the result is not importable."""
    if book in COMPARE_ONLY:
        raise ConfigError(f"{book} is for comparison only (it is already in the app); no import edition is produced")
    if book in EXISTING_BOOK_IDS:
        raise ConfigError(f"{book} already exists in the app as '{EXISTING_BOOK_IDS[book]}': it is compared with, never duplicated under another id")
    if not settings.terms_ref and not validate_only:
        raise ConfigError("SUNNAHSOURCE_TERMS_REF is empty: a key is not a licence; an importable edition needs the vendor's written "
                          "confirmation of permanent storage and offline redistribution")
    part = provenance_part(book, records, settings, api_info)
    all_records, records = records, importable(records)[0]
    chapters, per_entry = build_structure(NEW_BOOK_IDS[book], records)
    entries = []
    frozen = {k: v["number"] for k, v in (registry or {}).get("records", {}).items()}
    for r, chapter_id, number in zip(records, per_entry, entry_numbers(records, frozen)):
        entry = {"number": number, "chapterId": chapter_id, "order": r["order"], "text": r["arabic"]}
        if r.get("recordKey"):
            entry["recordKey"] = r["recordKey"]
        if r["english"]:
            entry["translation"] = r["english"]
        if r["narratorEn"]:
            entry["narrator"] = {"ar": "", "en": r["narratorEn"]}
        if r["grading"] or r["gradeArabic"]:
            entry["gradings"] = [{"grade": {"ar": r["gradeArabic"], "en": r["grading"]}, "scholar": {"ar": "", "en": ""}}]
        refs = [{"book": {"ar": BOOKS[book]["ar"], "en": str(api_info.get("name") or BOOKS[book]["name"])}, "edition": f"SunnahSource record id {r['id']}"}]
        if r["sunnahRef"]:
            refs.append({"book": {"ar": BOOKS[book]["ar"], "en": str(api_info.get("name") or BOOKS[book]["name"])}, "number": r["number"],
                         "edition": "sunnahRef: " + r["sunnahRef"]})
        if r["inBookRef"]:
            refs.append({"book": {"ar": BOOKS[book]["ar"], "en": str(api_info.get("name") or BOOKS[book]["name"])}, "chapter": r["inBookRef"],
                         "edition": "inBookRef (as served by SunnahSource)"})
        if refs:
            entry["references"] = refs
        entries.append(entry)
    author = AUTHORS.get(book, ("", ""))
    book_title = {"ar": str(api_info.get("arabicName") or BOOKS[book]["ar"]), "en": str(api_info.get("name") or BOOKS[book]["name"])}
    provenance = {"text": part, "structure": part, "translation": part}
    if any(r["grading"] or r["gradeArabic"] for r in records):
        provenance["gradings"] = part
    book_record = {"id": NEW_BOOK_IDS[book], "title": book_title, "author": {"ar": author[0], "en": author[1]}, "edition": part["edition"],
                   "sortOrder": 100 + PRIORITY.index(book)}
    if isinstance(api_info.get("hadithCount"), int):
        book_record["expectedCount"] = api_info["hadithCount"]            # what the source says it has: a gap shows in the coverage
    if book in PARTIAL:
        book_record["description"] = PARTIAL[book]
    return {"provenance": provenance, "book": book_record,
            "chapters": chapters, "entries": entries}


def validate_structure(book: str, records: list, settings: Settings, info: dict) -> dict:
    """Builds the edition with the licence marked pending and runs the existing pipeline's validator on it. Counts only."""
    import match_book as mb
    edition = to_edition(book, records, settings, info, validate_only=True)
    errors = [x for x in mb.validate_edition(edition) if "redistribution" not in x]
    babs = sum(1 for c in edition["chapters"] if c["parentId"])
    ids = {c["id"] for c in edition["chapters"]}
    bab_ids = {c["id"] for c in edition["chapters"] if c["parentId"]}
    kept, skipped = importable(records)
    return {"bookId": edition["book"]["id"], "skippedWithoutArabic": len(skipped), "skippedIds": skipped[:200],
            "numbersMadeUnique": sum(1 for e in edition["entries"] if " · " in e["number"] or e["number"].startswith("id ")), "valid": not errors, "problems": len(errors), "firstProblem": errors[0][:140] if errors else None,
            "kitabs": len(edition["chapters"]) - babs, "babs": babs,
            "hadithsInBabs": sum(1 for e in edition["entries"] if e["chapterId"] in bab_ids),
            "hadithsDirectlyUnderKitab": sum(1 for e in edition["entries"] if e["chapterId"] in ids - bab_ids), "entries": len(edition["entries"])}


def check_worksheets(records: list, review_dir: Path) -> dict:
    """The absent numbers and missing English of the Riyad encyclopedia, asked of SunnahSource (counts and found/not found only)."""
    by_number = {r["number"]: r for r in records}
    missing = json.loads((Path(review_dir) / "missingNumbers.json").read_text(encoding="utf-8"))
    english = json.loads((Path(review_dir) / "englishMissing.json").read_text(encoding="utf-8"))
    return {"records": len(records), "highestNumber": max((int(n) for n in by_number if n.isdigit()), default=None),
            "absentNumbers": {str(m["number"]): {"inSunnahSource": str(m["number"]) in by_number,
                                                 "hasEnglish": bool(by_number.get(str(m["number"]), {}).get("english"))} for m in missing},
            "missingEnglish": {"hadiths": len(english),
                               "sunnahSourceHasEnglish": sum(1 for x in english if by_number.get(str(x["number"]), {}).get("english")),
                               "sunnahSourceLacksIt": sum(1 for x in english if not by_number.get(str(x["number"]), {}).get("english"))}}


def best_neighbour(text: str, theirs_folded: dict, number: int, window: int = 3, prefix: int = 300):
    """(their number, ratio) of the record whose start best matches `text` among their numbers around `number`; never by number alone."""
    import match_book as mb
    from difflib import SequenceMatcher
    mine = mb.search_key(text)[:prefix]
    best = (None, 0.0)
    for d in [0] + [x for k in range(1, window + 1) for x in (-k, k)]:
        other = theirs_folded.get(str(number + d))
        if other is not None:
            ratio = SequenceMatcher(None, mine, other, autojunk=False).ratio()
            if ratio > best[1]:
                best = (str(number + d), ratio)
    return best


def riyad_candidates(ours: dict, records: list, review_dir: Path, floor: float = 0.75) -> tuple:
    """Candidates for the reviewer, never applied:
    - for each number the encyclopedia lacks: SunnahSource's record of that number, offered only as a candidate, with the evidence of its
      position (do the records before and after it read as our hadiths just before and after?);
    - for each hadith the encyclopedia lacks in English: SunnahSource's English, found by the TEXT of our Arabic among nearby numbers
      (the two numberings differ in places, so the number alone is never used).
    Returns (private candidates, public counts)."""
    import match_book as mb
    by_number = {r["number"]: r for r in records}
    folded = {n: mb.search_key(r["arabic"])[:300] for n, r in by_number.items()}
    missing = json.loads((Path(review_dir) / "missingNumbers.json").read_text(encoding="utf-8"))
    english = json.loads((Path(review_dir) / "englishMissing.json").read_text(encoding="utf-8"))
    absent, translations = [], []
    for m in missing:
        n = int(m["number"])
        record = by_number.get(str(n))
        around = []
        for side, ours_n in (("before", m["previousNumber"]), ("after", m["nextNumber"])):
            their, ratio = best_neighbour(ours.get(str(ours_n), ""), folded, ours_n) if ours.get(str(ours_n)) else (None, 0.0)
            around.append({"side": side, "ourNumber": ours_n, "theirNumber": their, "ratio": round(ratio, 2)})
        absent.append({"number": n, "status": "needs_review", "inSunnahSource": record is not None, "arabic": record["arabic"] if record else "",
                       "english": record["english"] if record else "", "sunnahSourceId": record["id"] if record else None,
                       "positionEvidence": around, "positionConsistent": all(a["theirNumber"] is not None and a["ratio"] >= floor for a in around)
                       and around[0]["theirNumber"] is not None and around[1]["theirNumber"] is not None
                       and int(around[0]["theirNumber"]) < n < int(around[1]["theirNumber"])})
    for x in english:
        n = int(x["number"])
        text = ours.get(str(n), "")
        their, ratio = best_neighbour(text, folded, n) if text else (None, 0.0)
        ok = their is not None and ratio >= floor and bool(by_number[their]["english"])
        translations.append({"ourNumber": n, "page": x.get("page"), "reason": x.get("reason"), "status": "needs_review" if ok else "no_candidate",
                             "theirNumber": their if ok else None, "ratio": round(ratio, 2), "sunnahSourceId": by_number[their]["id"] if ok else None,
                             "english": by_number[their]["english"] if ok else "", "numberDiffers": ok and their != str(n)})
    private = {"note": "Candidates for a reviewer. Nothing here is applied to any draft.", "absentNumbers": absent, "englishTranslations": translations}
    public = {"absentNumbers": {"total": len(absent), "inSunnahSource": sum(1 for a in absent if a["inSunnahSource"]),
                                "positionConsistentWithNeighbours": sum(1 for a in absent if a["positionConsistent"]), "numbers": [a["number"] for a in absent]},
              "englishTranslations": {"total": len(translations), "candidates": sum(1 for t in translations if t["status"] == "needs_review"),
                                      "noCandidate": sum(1 for t in translations if t["status"] == "no_candidate"),
                                      "foundUnderAnotherNumber": sum(1 for t in translations if t["numberDiffers"])},
              "appliedToDrafts": 0}
    return private, public


def existing_texts(path: Path) -> dict:
    """number -> Arabic text, from our own private draft files (an edition file, or a hadith import payload)."""
    data = json.loads(Path(path).read_text(encoding="utf-8"))
    if "entries" in data and isinstance(data["entries"], list):
        return {str(e["number"]): e.get("text", "") for e in data["entries"]}
    out = {}
    for item in data.get("items", []):
        record = item.get("record", {})
        if item.get("kind") == "hadith":
            for e in record.get("entries", []):
                out[str(e["number"])] = ((e.get("text") or {}).get("ar") or "") or (record.get("text") or {}).get("ar", "")
    return out


def coverage_report(book: str, records: list, verify: dict, compare=None) -> dict:
    """Aggregate numbers for the public repository: no wording, no keys."""
    report = {"book": book, "bookId": EXISTING_BOOK_IDS.get(book) or NEW_BOOK_IDS.get(book), "verify": verify}
    if compare:
        report["comparison"] = {"counts": compare["counts"], "bands": {k: len(v) for k, v in compare["bands"].items()},
                                "majorDifferenceNumbers": compare["bands"]["major_difference_check_numbering_or_text"][:100],
                                "missingInSource": compare["missing_in_source"][:100], "onlyInSource": compare["only_in_source"][:100]}
    return report


# --------------------------------------------------------------------------- command line

def main(argv) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = p.add_subparsers(dest="cmd", required=True)
    sub.add_parser("check-config")
    sa = sub.add_parser("sample", help="one small first page (max 25) to look at the structure")
    sa.add_argument("--book", required=True, choices=sorted(BOOKS))
    sa.add_argument("--out", required=True, type=Path)
    sa.add_argument("--count", type=int, default=5)
    f = sub.add_parser("fetch", help="the whole book at 50 per page, resumable; needs SUNNAHSOURCE_PRIVATE_USE or SUNNAHSOURCE_TERMS_REF")
    f.add_argument("--book", required=True, choices=sorted(BOOKS))
    f.add_argument("--out", required=True, type=Path)
    f.add_argument("--max-pages", type=int)
    v = sub.add_parser("verify")
    v.add_argument("--book", required=True, choices=sorted(BOOKS))
    v.add_argument("--out", required=True, type=Path)
    v.add_argument("--report", type=Path)
    e = sub.add_parser("edition", help="write the private edition file for match_book.py (needs SUNNAHSOURCE_TERMS_REF), or --validate-only")
    e.add_argument("--book", required=True, choices=sorted(BOOKS))
    e.add_argument("--out", required=True, type=Path)
    e.add_argument("--edition-file", type=Path)
    e.add_argument("--validate-only", action="store_true")
    e.add_argument("--ids", type=Path, help="the ids.json (or run folder) of the last build of this book: mandatory when the book was built before")
    c = sub.add_parser("compare", help="compare with our own private drafts, by number; writes counts only")
    c.add_argument("--book", required=True, choices=sorted(BOOKS))
    c.add_argument("--out", required=True, type=Path)
    c.add_argument("--existing", required=True, type=Path, help="our private edition file or hadith import payload")
    c.add_argument("--report", type=Path)
    c.add_argument("--offsets", action="store_true", help="also find where the two numberings are shifted against each other")
    w = sub.add_parser("check-worksheets", help="ask the downloaded SunnahSource book about the Riyad worksheets' absent numbers and missing English")
    w.add_argument("--book", default="riyadussalihin", choices=["riyadussalihin"])
    w.add_argument("--out", required=True, type=Path)
    w.add_argument("--review-dir", required=True, type=Path)
    w.add_argument("--report", type=Path)
    rc = sub.add_parser("riyad-candidates", help="candidates for the reviewer: the 4 absent Riyad numbers and the missing English texts (nothing is applied)")
    rc.add_argument("--out", required=True, type=Path)
    rc.add_argument("--existing", required=True, type=Path, help="our private Riyad edition")
    rc.add_argument("--review-dir", required=True, type=Path)
    rc.add_argument("--candidates-file", required=True, type=Path, help="private output")
    rc.add_argument("--report", type=Path, help="public counts")
    r = sub.add_parser("report-all", help="verify (and validate the structure of) every downloaded book; writes one counts-only file per book")
    r.add_argument("--out", required=True, type=Path)
    r.add_argument("--report-dir", required=True, type=Path)
    a = p.parse_args(argv)
    secrets = []
    try:
        s = Settings()
        secrets = s.secrets()
        if a.cmd == "check-config":
            print(json.dumps({"keys": {k: ("set" if ok else "missing") for k, ok in s.keys_present().items()},
                              "baseUrl": s.base_url, "privateUse": "set" if s.private_use else "missing: full download blocked",
                              "termsRef": "set" if s.terms_ref else "missing: importing drafts blocked"}, indent=1))
            return 0
        out = ensure_private_output(a.out, create=a.cmd in ("sample", "fetch"))
        if a.cmd == "sample":
            print(json.dumps(fetch_sample(Client(s), a.book, out, a.count)))
            return 0
        if a.cmd == "fetch":
            if not (s.private_use or s.terms_ref):
                raise ConfigError("a full download needs SUNNAHSOURCE_PRIVATE_USE (the owner's instruction to keep it in private storage) "
                                  "or SUNNAHSOURCE_TERMS_REF: the key alone is not permission to store or redistribute")
            state = fetch_book(Client(s), a.book, out, a.max_pages)
            print(json.dumps({"book": a.book, "items": state["items"], "total": state["total"], "pages": len(state["pages"]), "done": state["done"]}))
            return 0
        if a.cmd == "report-all":
            summary = {}
            for book in PRIORITY:
                if not (out / book / "checkpoint.json").exists():
                    summary[book] = {"downloaded": False}
                    continue
                st = load_checkpoint(out / book, book)
                recs = normalise(load_raw(out, book), book)
                entry = {"downloaded": st["done"], "verify": verify_records(book, recs, st.get("total"))}
                if st["done"] and book not in COMPARE_ONLY and book not in EXISTING_BOOK_IDS:
                    entry["structure"] = validate_structure(book, recs, s, st.get("bookInfo", {}))
                summary[book] = entry
                a.report_dir.mkdir(parents=True, exist_ok=True)
                (a.report_dir / f"coverage_{book}.json").write_text(json.dumps({"book": book, **entry}, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
            print(json.dumps({b: ({"records": v["verify"]["received"], "matchesPanel": v["verify"]["matchesPanel"], "valid": v.get("structure", {}).get("valid")} if v.get("downloaded") else v) for b, v in summary.items()}))
            return 0
        if a.cmd == "riyad-candidates":
            private, public = riyad_candidates(existing_texts(a.existing), normalise(load_raw(out, "riyadussalihin", require_done=True), "riyadussalihin"), a.review_dir)
            ensure_private_output(a.candidates_file.parent, create=True)
            write_private(a.candidates_file, (json.dumps(private, ensure_ascii=False, indent=1) + "\n").encode("utf-8"))
            text = json.dumps(public, ensure_ascii=False, indent=1)
            if a.report:
                a.report.write_text(text + "\n", encoding="utf-8")
            print(text)
            return 0
        state = load_checkpoint(out / a.book, a.book)
        records = normalise(load_raw(out, a.book, require_done=a.cmd != "verify"), a.book)
        if not state["done"] and a.cmd != "verify":
            raise ConfigError(f"{a.book}: the download is not finished; this step needs the whole book")
        if a.cmd == "edition":
            import match_book as mb
            lock = out / a.book / "edition.lock.json"
            registry = mb.load_ids(a.ids) if a.ids else None
            if lock.exists() and registry is None and not a.validate_only:
                raise ConfigError(f"{a.book}: an edition was built before ({lock.name}); pass --ids <the last build's run folder or ids.json> so every stable id and displayed number is kept")
            edition = to_edition(a.book, records, s, state.get("bookInfo", {}), a.validate_only, registry)
            errors = [x for x in mb.validate_edition(edition) if not (a.validate_only and x.endswith("redistribution: must be 'allowed' (a source that is not cleared is not imported)"))]
            if errors:
                raise ConfigError(f"{a.book}: the edition is not valid ({len(errors)} problems); first: {errors[0][:160]}")
            if not a.validate_only:
                if not a.edition_file:
                    raise ConfigError("--edition-file is required unless --validate-only")
                ensure_private_output(a.edition_file.parent)
                data = (json.dumps(edition, ensure_ascii=False, indent=1) + "\n").encode("utf-8")
                write_private(a.edition_file, data)
                write_private(lock, (json.dumps({"book": a.book, "builtAt": now(), "entries": len(edition["entries"]), "editionSha256": hashlib.sha256(data).hexdigest(),
                                                 "usedIds": bool(registry)}, indent=1) + "\n").encode())
            print(json.dumps({"book": a.book, "entries": len(edition["entries"]), "chapters": len(edition["chapters"]),
                              "babs": sum(1 for c in edition["chapters"] if c["parentId"]), "directlyUnderKitab": sum(1 for x in edition["entries"] if "-b-" not in x["chapterId"]),
                              "valid": True, "written": bool(not a.validate_only)}))
            return 0
        if a.cmd == "check-worksheets":
            result = check_worksheets(records, a.review_dir)
            text = json.dumps(result, ensure_ascii=False, indent=1)
            if a.report:
                a.report.write_text(text + "\n", encoding="utf-8")
            print(text)
            return 0
        if a.cmd == "compare":
            result = compare_numbered(existing_texts(a.existing), {r["number"]: r["arabic"] for r in records})
            report = coverage_report(a.book, records, verify_records(a.book, records, state.get("total")), result)
            if a.offsets:
                report["numberingOffsets"] = offset_runs(existing_texts(a.existing), {r["number"]: r["arabic"] for r in records})
            text = json.dumps(report, ensure_ascii=False, indent=1)
            if a.report:
                a.report.write_text(text + "\n", encoding="utf-8")
            print(text)
            return 0
        report = verify_records(a.book, records, state.get("total"))
        report["downloadComplete"] = state["done"]
        text = json.dumps(report, ensure_ascii=False, indent=1)
        if a.report:
            a.report.write_text(text + "\n", encoding="utf-8")
        print(text)
        return 0
    except (ConfigError, Stop) as error:
        print("error: " + redact(str(error), secrets), file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
