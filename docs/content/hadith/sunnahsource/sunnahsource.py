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
from sunnahsource_config import (BOOKS, COMPARE_ONLY, PRIORITY, ConfigError, Settings, ensure_private_output, redact)  # noqa: E402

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

class Client:
    def __init__(self, settings: Settings, opener=None, sleep=time.sleep, clock=time.monotonic, retries: int = 4):
        self.s, self.sleep, self.clock, self.retries = settings, sleep, clock, retries
        self.opener = opener or urllib.request.build_opener()
        self.last = None

    def _request(self, book: str, params: dict) -> urllib.request.Request:
        path = self.s.get("HADITH_PATH")
        if "{book}" not in path:
            raise ConfigError("SUNNAHSOURCE_HADITH_PATH must contain {book}: take it from the vendor's documentation")
        url = self.s.base_url + path.format(book=urllib.parse.quote(book))
        style = self.s.get("AUTH_STYLE", "bearer")
        key = self.s.key(book)
        headers = {"User-Agent": USER_AGENT, "Accept": "application/json"}
        query = dict(params)
        if style == "bearer":
            headers["Authorization"] = "Bearer " + key
        elif style.startswith("header:"):
            headers[style.split(":", 1)[1]] = key
        elif style.startswith("query:"):
            query[style.split(":", 1)[1]] = key
        else:
            raise ConfigError("SUNNAHSOURCE_AUTH_STYLE must be bearer, header:<Name> or query:<parameter>")
        if query:
            url += ("&" if "?" in url else "?") + urllib.parse.urlencode(query)
        return urllib.request.Request(url, headers=headers)

    def get_page(self, book: str, params: dict) -> bytes:
        attempt, waited = 0, False
        while True:
            if self.last is not None:
                wait = self.s.delay - (self.clock() - self.last)
                if wait > 0:
                    self.sleep(wait)
            self.last = self.clock()
            request = self._request(book, params)
            try:
                with self.opener.open(request, timeout=30) as response:
                    body = response.read(MAX_BYTES + 1)
                    if len(body) > MAX_BYTES:
                        raise Stop("an answer is larger than the allowed size")
                    return body
            except urllib.error.HTTPError as error:
                if error.code in STOP_CODES:
                    retry = error.headers.get("Retry-After") if error.headers else None
                    if error.code == 429 and retry and retry.isdigit() and int(retry) <= 120 and not waited:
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


# --------------------------------------------------------------------------- mapping

def dig(value, path: str):
    """`a.b.0.c` -> value['a']['b'][0]['c'] or None."""
    for part in path.split(".") if path else []:
        if isinstance(value, dict):
            value = value.get(part)
        elif isinstance(value, list) and part.isdigit() and int(part) < len(value):
            value = value[int(part)]
        else:
            return None
    return value


def load_mapping(path: Path) -> dict:
    mapping = json.loads(path.read_text(encoding="utf-8"))
    for key in ("itemsPath", "fields"):
        if key not in mapping:
            raise ConfigError(f"mapping: {key} is required")
    for key in ("number", "arabic"):
        if key not in mapping["fields"]:
            raise ConfigError(f"mapping.fields.{key} is required")
    return mapping


# --------------------------------------------------------------------------- fetch

def fetch_book(client: Client, book: str, out: Path, mapping: dict, limit=None) -> dict:
    """Pages until the end (or `limit` items). A checkpoint after every page; a stopped run resumes."""
    s = client.s
    cp_path = out / "checkpoint.json"
    checkpoint = json.loads(cp_path.read_text()) if cp_path.exists() else {}
    state = checkpoint.setdefault(book, {"nextPage": 1, "items": 0, "done": False, "pages": {}})
    page_param, limit_param = s.get("PAGE_PARAM", "page"), s.get("LIMIT_PARAM", "limit")
    size = int(s.get("PAGE_SIZE", "100"))
    total = None
    while not state["done"]:
        if limit is not None and state["items"] >= limit:
            break
        want = size if limit is None else min(size, limit - state["items"])
        body = client.get_page(book, {page_param: state["nextPage"], limit_param: want})
        try:
            data = json.loads(body)
        except ValueError:
            raise Stop(f"{book}: the answer is not JSON (page {state['nextPage']})")
        items = dig(data, mapping["itemsPath"])
        if not isinstance(items, list):
            raise Stop(f"{book}: no list at '{mapping['itemsPath']}': the mapping does not match the real response")
        write_atomic(out / "raw" / book / f"page-{state['nextPage']:05d}.json", body)
        state["pages"][str(state["nextPage"])] = {"sha256": hashlib.sha256(body).hexdigest(), "items": len(items), "fetchedAt": now()}
        state["items"] += len(items)
        if mapping.get("totalPath"):
            total = dig(data, mapping["totalPath"])
            state["reportedTotal"] = total if isinstance(total, int) else state.get("reportedTotal")
        nxt = dig(data, mapping["nextPath"]) if mapping.get("nextPath") else None
        state["nextPage"] += 1
        if not items or (mapping.get("nextPath") and not nxt) or (isinstance(total, int) and state["items"] >= total):
            state["done"] = True
        write_atomic(cp_path, (json.dumps(checkpoint, indent=1) + "\n").encode())
        if limit is not None and state["items"] >= limit:
            break
    write_atomic(cp_path, (json.dumps(checkpoint, indent=1) + "\n").encode())
    return state


def load_raw(out: Path, book: str, mapping: dict) -> list:
    items = []
    for page in sorted((out / "raw" / book).glob("page-*.json")):
        items += dig(json.loads(page.read_text(encoding="utf-8")), mapping["itemsPath"]) or []
    return items


# --------------------------------------------------------------------------- normalise / verify

def normalise(items: list, mapping: dict) -> list:
    f = mapping["fields"]
    records = []
    for index, item in enumerate(items, start=1):
        number = dig(item, f["number"])
        translations = dig(item, f["translations"]) if f.get("translations") else None
        if not isinstance(translations, dict):
            translations = {}
        records.append({
            "number": "" if number is None else str(number).strip(), "order": index,
            "chapterId": None if not f.get("chapterId") or dig(item, f["chapterId"]) is None else str(dig(item, f["chapterId"])),
            "chapterTitle": {"ar": str(dig(item, f.get("chapterTitleAr", "")) or ""), "en": str(dig(item, f.get("chapterTitleEn", "")) or "")},
            "arabic": str(dig(item, f["arabic"]) or "").strip(),
            "translations": {k: str(v).strip() for k, v in translations.items() if v},
            "grade": str(dig(item, f["grade"]) or "").strip() if f.get("grade") else "",
            "narrator": str(dig(item, f["narrator"]) or "").strip() if f.get("narrator") else "",
            "rawSha256": hashlib.sha256(json.dumps(item, sort_keys=True, ensure_ascii=False).encode()).hexdigest(),
        })
    return records


def verify_records(book: str, records: list, reported_total=None) -> dict:
    """Counts only. Numbering, chapters, empty fields, and the figure the vendor's panel shows against what arrived."""
    numbers = [r["number"] for r in records]
    seen, dup = set(), []
    for n in numbers:
        (dup.append(n) if n in seen else seen.add(n))
    numeric = sorted({int(n) for n in numbers if re.fullmatch(r"\d+", n)})
    gaps = [n for n in range(numeric[0], numeric[-1] + 1) if n not in set(numeric)] if numeric else []
    return {
        "book": book, "received": len(records), "reportedByPanel": BOOKS[book]["reported"], "reportedByResponse": reported_total,
        "matchesPanel": len(records) == BOOKS[book]["reported"],
        "publicSampleFigure": BOOKS[book].get("publicSampleFigure"),
        "emptyNumber": sum(1 for r in records if not r["number"]), "nonNumericNumbers": sum(1 for n in numbers if n and not re.fullmatch(r"\d+", n)),
        "duplicateNumbers": sorted(set(dup))[:20], "duplicateCount": len(dup), "numberGapsCount": len(gaps), "numberGapsFirst": gaps[:20],
        "emptyArabic": sum(1 for r in records if not r["arabic"]),
        "withTranslation": {lang: sum(1 for r in records if r["translations"].get(lang)) for lang in sorted({l for r in records for l in r["translations"]})},
        "withGrade": sum(1 for r in records if r["grade"]), "withNarrator": sum(1 for r in records if r["narrator"]),
        "chapters": len({r["chapterId"] for r in records if r["chapterId"]}), "withoutChapter": sum(1 for r in records if not r["chapterId"]),
        "compareOnly": book in COMPARE_ONLY,
    }


# --------------------------------------------------------------------------- compare (no wording in the output)

def compare_numbered(ours: dict, theirs: dict) -> dict:
    """Our texts against SunnahSource's, by number. Statuses as in match_book; counts and numbers only."""
    import match_book as mb
    result = {"exact": [], "formatting_only": [], "similar": [], "different": [], "missing_in_source": [], "only_in_source": sorted(set(theirs) - set(ours))}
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
        else:
            result["different"].append(number)
    result["counts"] = {k: len(v) for k, v in result.items() if isinstance(v, list)}
    return result


# --------------------------------------------------------------------------- edition for match_book

def to_edition(book: str, records: list, settings: Settings, mapping: dict) -> dict:
    """The private edition file for match_book.py. Refused without the vendor's written confirmation."""
    if not settings.terms_ref:
        raise ConfigError("SUNNAHSOURCE_TERMS_REF is empty: a key is not a licence; an importable edition needs the vendor's written "
                          "confirmation of permanent storage and offline redistribution")
    if book in COMPARE_ONLY:
        raise ConfigError(f"{book} is for comparison only (it is already in the app); no import edition is produced")
    part = {"sourceId": "sunnahsource", "name": {"ar": "SunnahSource", "en": "SunnahSource (Hafiz Developers)"},
            "credit": {"ar": "SunnahSource.org", "en": "SunnahSource.org"}, "author": BOOKS[book]["name"],
            "editor": "not stated by the source", "publisher": "SunnahSource / Hafiz Developers", "edition": mapping.get("edition", "not stated by the source"),
            "year": "not stated by the source", "numbering": mapping.get("numbering", "not stated by the source"),
            "url": "https://sunnahsource.org/apis/hadith-22-books/", "licence": "written confirmation: " + settings.terms_ref,
            "dataVersion": "API snapshot", "sha256": hashlib.sha256("".join(r["rawSha256"] for r in records).encode()).hexdigest(),
            "extractedAt": now()[:10], "redistribution": "allowed", "modification": "forbidden"}
    chapters, order = {}, 0
    for r in records:
        if r["chapterId"] and r["chapterId"] not in chapters:
            order += 1
            chapters[r["chapterId"]] = {"id": f"ss-{book}-{re.sub(r'[^a-z0-9_-]', '-', r['chapterId'].lower())}"[:64],
                                        "title": {"ar": r["chapterTitle"]["ar"] or r["chapterTitle"]["en"], "en": r["chapterTitle"]["en"]}, "sortOrder": order}
    if not chapters:
        chapters["_"] = {"id": f"ss-{book}-all", "title": {"ar": BOOKS[book]["ar"], "en": BOOKS[book]["name"]}, "sortOrder": 1}
    entries = []
    for r in records:
        chapter = chapters.get(r["chapterId"] or "_") or next(iter(chapters.values()))
        entry = {"number": r["number"], "chapterId": chapter["id"], "order": r["order"], "text": r["arabic"]}
        if r["translations"].get("en"):
            entry["translation"] = r["translations"]["en"]
        if r["narrator"]:
            entry["narrator"] = {"ar": r["narrator"] if re.search("[؀-ۿ]", r["narrator"]) else "", "en": "" if re.search("[؀-ۿ]", r["narrator"]) else r["narrator"]}
        if r["grade"]:
            arabic = bool(re.search("[؀-ۿ]", r["grade"]))
            entry["gradings"] = [{"grade": {"ar": r["grade"] if arabic else "", "en": "" if arabic else r["grade"]}, "scholar": {"ar": "", "en": ""}}]
        entries.append(entry)
    return {"provenance": {"text": part, "structure": part, "translation": part, "gradings": part},
            "book": {"id": f"ss-{book}", "title": {"ar": BOOKS[book]["ar"], "en": BOOKS[book]["name"]}, "author": {"ar": "", "en": BOOKS[book]["name"]},
                     "edition": part["edition"], "sortOrder": 100 + PRIORITY.index(book)},
            "chapters": list(chapters.values()), "entries": entries}


# --------------------------------------------------------------------------- command line

def main(argv) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = p.add_subparsers(dest="cmd", required=True)
    sub.add_parser("check-config")
    f = sub.add_parser("fetch")
    f.add_argument("--book", required=True, choices=sorted(BOOKS))
    f.add_argument("--out", required=True, type=Path)
    f.add_argument("--all", action="store_true", help="a full download; needs SUNNAHSOURCE_TERMS_REF")
    f.add_argument("--limit", type=int, default=10)
    v = sub.add_parser("verify")
    v.add_argument("--book", required=True, choices=sorted(BOOKS))
    v.add_argument("--out", required=True, type=Path)
    v.add_argument("--report", type=Path)
    e = sub.add_parser("edition", help="write the private edition file for match_book.py; needs SUNNAHSOURCE_TERMS_REF")
    e.add_argument("--book", required=True, choices=sorted(BOOKS))
    e.add_argument("--out", required=True, type=Path)
    e.add_argument("--edition-file", required=True, type=Path, help="where to write it: a private path outside the repository")
    a = p.parse_args(argv)
    try:
        s = Settings()
        if a.cmd == "check-config":
            print(json.dumps({"keys": {k: ("set" if ok else "missing") for k, ok in s.keys_present().items()},
                              "baseUrl": "set" if s.get("BASE_URL") else "missing", "hadithPath": "set" if s.get("HADITH_PATH") else "missing",
                              "mapping": "set" if s.get("MAPPING") else "missing", "termsRef": "set" if s.terms_ref else "missing: full download blocked"}, indent=1))
            return 0
        mapping = load_mapping(Path(s.get("MAPPING"))) if s.get("MAPPING") else (_ for _ in ()).throw(ConfigError("SUNNAHSOURCE_MAPPING is empty"))
        ensure_private_output(a.out)
        if a.cmd == "fetch":
            if a.all and not s.terms_ref:
                raise ConfigError("a full download needs SUNNAHSOURCE_TERMS_REF: the key alone is not permission to store or redistribute")
            limit = None if a.all else max(1, min(a.limit, SAMPLE_LIMIT))
            state = fetch_book(Client(s), a.book, a.out, mapping, limit)
            print(json.dumps({"book": a.book, "items": state["items"], "done": state["done"], "reportedTotal": state.get("reportedTotal")}))
            return 0
        records = normalise(load_raw(a.out, a.book, mapping), mapping)
        if a.cmd == "edition":
            ensure_private_output(a.edition_file.parent)
            state = json.loads((a.out / "checkpoint.json").read_text()).get(a.book, {})
            if not state.get("done"):
                raise ConfigError(f"{a.book}: the download is not finished; an edition is built only from a complete book")
            write_atomic(a.edition_file, (json.dumps(to_edition(a.book, records, s, mapping), ensure_ascii=False, indent=1) + "\n").encode("utf-8"))
            print(json.dumps({"book": a.book, "entries": len(records), "written": "private edition file"}))
            return 0
        total = json.loads((a.out / "checkpoint.json").read_text()).get(a.book, {}).get("reportedTotal")
        report = verify_records(a.book, records, total)
        text = json.dumps(report, ensure_ascii=False, indent=1)
        if a.report:
            a.report.write_text(text + "\n", encoding="utf-8")
        print(text)
        return 0
    except (ConfigError, Stop) as error:
        print("error: " + redact(str(error), Settings().secrets() if os.environ else []), file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
