#!/usr/bin/env python3
"""Polite, resumable downloader for the Riyad as-Salihin encyclopedia (riyadh.islamenc.com).

Use is limited to what the site's management approved for Madar Al-Huda (see
docs/hadith/SOURCES_AND_LICENSES.md). The tool is deliberately gentle:

  * one request at a time, at least --delay seconds apart (default 1.5);
  * an honest User-Agent; robots.txt is read and obeyed;
  * timeouts, and retries with back-off only for network errors and 5xx answers;
  * 401, 403, 429 and 451 are access restrictions: it waits once when the server
    says `Retry-After` (at most 120 s) and otherwise STOPS. It never tries another
    address, header or route to get around a restriction;
  * a checkpoint after every page, so a stopped run resumes where it left off;
  * every page saved byte for byte in PRIVATE storage (never in the repository),
    with its SHA-256 and the time it was fetched.

Commands (all need --out, a private folder outside the repository):
  discover                       read the table of contents of both languages
  fetch --pages 5,120,370        fetch the given pages (both languages)
  fetch --all                    fetch every page the table of contents lists
  status                         what has been fetched, what failed
"""
import argparse
import hashlib
import html
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request
import urllib.robotparser
from datetime import datetime, timezone
from pathlib import Path

BASE = "https://riyadh.islamenc.com"
LANGS = ("ar", "en")
USER_AGENT = "MadarAlHudaOfflineApp/1.0 (+approved use; contact via the project owner)"
STOP_CODES = {401, 403, 429, 451}
MAX_BYTES = 8 * 1024 * 1024


class Stop(Exception):
    """An access restriction or an unrecoverable condition: the run ends, nothing is bypassed."""


def now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def ensure_private(path: Path) -> None:
    """Raw pages are the site's content: never write them inside a git-tracked path."""
    path = path.resolve()
    probe = path
    while not probe.exists():
        probe = probe.parent
    top = subprocess.run(["git", "-C", str(probe), "rev-parse", "--show-toplevel"], capture_output=True, text=True)
    if top.returncode != 0:
        return
    ignored = subprocess.run(["git", "-C", top.stdout.strip(), "check-ignore", "-q", "--no-index", str(path / "x")], capture_output=True)
    if ignored.returncode != 0:
        raise Stop(f"{path} is inside the repository and is not git-ignored; use a private folder outside it")


def write_atomic(path: Path, data: bytes) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".part")
    tmp.write_bytes(data)
    os.replace(tmp, path)


class Client:
    def __init__(self, delay: float = 1.5, timeout: float = 30.0, retries: int = 4, opener=None, sleep=time.sleep, clock=time.monotonic):
        self.delay, self.timeout, self.retries = delay, timeout, retries
        self.opener = opener or urllib.request.build_opener()
        self.sleep, self.clock = sleep, clock
        self.last = None
        self.robots = None

    def load_robots(self) -> None:
        parser = urllib.robotparser.RobotFileParser()
        try:
            body = self.get(BASE + "/robots.txt", check_robots=False)[1].decode("utf-8", "replace")
            parser.parse(body.splitlines())
        except Stop:
            raise
        except Exception:
            parser.parse([])  # no robots.txt is no restriction
        self.robots = parser

    def allowed(self, url: str) -> bool:
        return self.robots is None or self.robots.can_fetch(USER_AGENT, url)

    def _throttle(self) -> None:
        if self.last is not None:
            wait = self.delay - (self.clock() - self.last)
            if wait > 0:
                self.sleep(wait)
        self.last = self.clock()

    def get(self, url: str, check_robots: bool = True):
        """Returns (status, body). Raises Stop on a restriction."""
        if check_robots and not self.allowed(url):
            raise Stop(f"robots.txt does not allow {url}")
        attempt, waited = 0, False
        while True:
            self._throttle()
            request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT, "Accept": "text/html,application/xhtml+xml"})
            try:
                with self.opener.open(request, timeout=self.timeout) as response:
                    body = response.read(MAX_BYTES + 1)
                    if len(body) > MAX_BYTES:
                        raise Stop(f"{url}: the answer is larger than {MAX_BYTES} bytes")
                    return response.status, body
            except urllib.error.HTTPError as error:
                if error.code in STOP_CODES:
                    retry = error.headers.get("Retry-After") if error.headers else None
                    if error.code == 429 and retry and retry.isdigit() and int(retry) <= 120 and not waited:
                        waited = True
                        self.sleep(int(retry))
                        continue
                    raise Stop(f"{url}: HTTP {error.code}, an access restriction; stopping without trying to get around it")
                if error.code >= 500 and attempt < self.retries:
                    attempt += 1
                    self.sleep(min(60, 2 ** attempt))
                    continue
                if error.code == 404:
                    return 404, b""
                raise Stop(f"{url}: HTTP {error.code}")
            except (urllib.error.URLError, TimeoutError, ConnectionError) as error:
                if attempt < self.retries:
                    attempt += 1
                    self.sleep(min(60, 2 ** attempt))
                    continue
                raise Stop(f"{url}: {error}")


# --------------------------------------------------------------------------
# The table of contents.

TOC_LINK = re.compile(r'<a\b([^>]*?)href="[^"]*/(?:ar|en|id)/page/(\d+)"([^>]*)>(.*?)</a>', re.S)


def parse_toc(page_html: str) -> list:
    """Entries of the book's table of contents: page, level (tagh1…, or `page` for a top entry), title."""
    start = page_html.find('id="book-titles"')
    section = page_html[start:] if start >= 0 else ""
    entries = []
    for before, page, after, inner in TOC_LINK.findall(section):
        heading = re.search(r"<h(\d)[^>]*>(.*?)</h\1>", inner, re.S)
        if not heading:
            continue
        attrs = before + after
        level = re.search(r"tagh(\d)", attrs)
        text = html.unescape(re.sub(r"<[^>]+>", "", heading.group(2)))
        entries.append({"page": int(page), "level": f"tagh{level.group(1)}" if level else "page", "heading": int(heading.group(1)),
                        "title": re.sub(r"\s+", " ", text).strip()})
    return entries


def page_ids(entries: list) -> list:
    return sorted({e["page"] for e in entries})


# --------------------------------------------------------------------------

def load_json(path: Path, default):
    return json.loads(path.read_text(encoding="utf-8")) if path.exists() else default


def save_json(path: Path, value) -> None:
    write_atomic(path, (json.dumps(value, ensure_ascii=False, indent=1) + "\n").encode("utf-8"))


def cmd_discover(client: Client, out: Path) -> int:
    toc = {}
    for lang in LANGS:
        status, body = client.get(f"{BASE}/{lang}")
        if status != 200:
            raise Stop(f"{lang} index: HTTP {status}")
        write_atomic(out / "raw" / lang / "index.html", body)
        entries = parse_toc(body.decode("utf-8", "replace"))
        if not entries:
            raise Stop(f"{lang} index: no table of contents found; the site's structure changed")
        toc[lang] = {"sha256": hashlib.sha256(body).hexdigest(), "fetchedAt": now(), "entries": entries, "pages": page_ids(entries)}
        print(f"{lang}: {len(entries)} table-of-contents entries, {len(toc[lang]['pages'])} pages")
    save_json(out / "toc.json", toc)
    ar, en = set(toc["ar"]["pages"]), set(toc["en"]["pages"])
    if ar != en:
        print(f"note: pages only in Arabic {sorted(ar - en)[:10]}; only in English {sorted(en - ar)[:10]}")
    return 0


def cmd_fetch(client: Client, out: Path, pages, langs) -> int:
    checkpoint_path = out / "checkpoint.json"
    checkpoint = load_json(checkpoint_path, {"pages": {}})
    failures_path = out / "failures.jsonl"
    done = 0
    for page in pages:
        for lang in langs:
            key = f"{lang}/{page}"
            target = out / "raw" / lang / f"page-{page}.html"
            record = checkpoint["pages"].get(key)
            if record and record.get("status") == "ok" and target.exists() and hashlib.sha256(target.read_bytes()).hexdigest() == record["sha256"]:
                continue  # resume: already fetched and intact
            url = f"{BASE}/{lang}/page/{page}"
            try:
                status, body = client.get(url)
            except Stop as stop:
                with failures_path.open("a", encoding="utf-8") as log:
                    log.write(json.dumps({"url": url, "at": now(), "error": str(stop)}, ensure_ascii=False) + "\n")
                save_json(checkpoint_path, checkpoint)
                print(f"STOPPED at {key}: {stop}", file=sys.stderr)
                return 3
            if status != 200 or len(body) < 2000:
                checkpoint["pages"][key] = {"status": f"http-{status}", "fetchedAt": now()}
                with failures_path.open("a", encoding="utf-8") as log:
                    log.write(json.dumps({"url": url, "at": now(), "error": f"HTTP {status}, {len(body)} bytes"}) + "\n")
            else:
                write_atomic(target, body)
                checkpoint["pages"][key] = {"status": "ok", "sha256": hashlib.sha256(body).hexdigest(), "bytes": len(body), "url": url, "fetchedAt": now()}
                done += 1
            save_json(checkpoint_path, checkpoint)
    print(f"fetched {done} page file(s); checkpoint has {sum(1 for r in checkpoint['pages'].values() if r['status'] == 'ok')} ok")
    return 0


def cmd_status(out: Path) -> int:
    checkpoint = load_json(out / "checkpoint.json", {"pages": {}})
    statuses = {}
    for record in checkpoint["pages"].values():
        statuses[record["status"]] = statuses.get(record["status"], 0) + 1
    print(json.dumps(statuses))
    failures = out / "failures.jsonl"
    print(f"failures logged: {sum(1 for _ in failures.open(encoding='utf-8')) if failures.exists() else 0}")
    return 0


def main(argv) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("command", choices=["discover", "fetch", "status"])
    parser.add_argument("--out", required=True, type=Path)
    parser.add_argument("--pages", help="comma-separated page numbers")
    parser.add_argument("--all", action="store_true")
    parser.add_argument("--langs", default="ar,en")
    parser.add_argument("--delay", type=float, default=1.5)
    args = parser.parse_args(argv)
    try:
        ensure_private(args.out)
        args.out.mkdir(parents=True, exist_ok=True)
        if args.command == "status":
            return cmd_status(args.out)
        client = Client(delay=max(args.delay, 1.0))
        client.load_robots()
        if args.command == "discover":
            return cmd_discover(client, args.out)
        toc = load_json(args.out / "toc.json", None)
        if args.all:
            if not toc:
                raise Stop("run `discover` first: --all needs the table of contents")
            pages = sorted(set(toc["ar"]["pages"]) | set(toc["en"]["pages"]))
        elif args.pages:
            pages = [int(p) for p in args.pages.split(",")]
        else:
            raise Stop("give --pages or --all")
        return cmd_fetch(client, args.out, pages, [l for l in args.langs.split(",") if l in LANGS])
    except Stop as stop:
        print(f"error: {stop}", file=sys.stderr)
        return 3


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
