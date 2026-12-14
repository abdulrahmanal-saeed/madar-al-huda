"""Serve the blocked Journey corpus to a local Flutter web preview, read-only."""

import argparse
from hashlib import sha256
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import json
from pathlib import Path
import re
from urllib.parse import urlsplit
from urllib.request import Request, urlopen

from tool.tafsir_journey.extract import VERSE

UNIT = re.compile(r"QTJ-(?:00[1-9]|0[1-9][0-9]|1[01][0-9]|120)")
OPTION = re.compile(r"(?:^|[\n.;!?؟؛])[ \t]*([A-E])(?:[.)])?[ \t]+(?=\S)")
RELATED_ID = re.compile(r"[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}")
RELATED_TYPES = frozenset({"article", "fiqh_issue", "name_of_allah"})


def question_projection(question):
    original = question["original"]
    answer_source = question.get("answerSource")
    end = original.rfind(answer_source) if answer_source else -1
    if end < 0:
        return None
    prompt_options = original[:end].rstrip()
    markers = list(OPTION.finditer(prompt_options))
    ids = [marker[1] for marker in markers]
    if ids != list("ABCDE"[:len(ids)]) or len(ids) < 2 or question["answerOption"] not in ids:
        return None
    prompt = prompt_options[:markers[0].start(1)].strip()
    options = []
    for index, marker in enumerate(markers):
        end = markers[index + 1].start(1) if index + 1 < len(markers) else len(prompt_options)
        text = prompt_options[marker.end():end].strip()
        if not text:
            return None
        options.append({"id": marker[1], "text": text})
    return {"id": question["id"], "prompt": prompt, "options": options,
            "answer": question["answerOption"], "answerSource": answer_source}


def read_published_resources():
    # These are the same anonymous published feeds used by the app.
    feeds = (
        ("article", "articles", "published_articles", "articles", "body"),
        ("fiqh_issue", "fiqh&optional=1", "published_fiqh", "issues", "summary"),
        ("name_of_allah", "library", None, "names", "description"),
    )
    entries = {}
    for kind, query, schema, field, body_key in feeds:
        url = f"https://quran.abdulrahmanalsaeed.com/admin/?feed={query}"
        with urlopen(Request(url, headers={"Accept": "application/json"}), timeout=15) as reply:
            if urlsplit(reply.url).netloc != urlsplit(url).netloc:
                raise ValueError("Unexpected published feed origin")
            raw = reply.read(8 * 1024 * 1024 + 1)
        if len(raw) > 8 * 1024 * 1024:
            raise ValueError("Published feed exceeded its size budget")
        result = json.loads(raw)
        if schema is not None:
            if result.get("schemaVersion") != 1 or result.get("kind") != schema:
                raise ValueError(f"Unexpected published feed shape: {kind}")
            rows = [row for row in result[field] if row.get("status") == "published"]
        else:
            rows = result["library"][field]
        for row in rows:
            title, body = row.get("title"), row.get(body_key)
            if isinstance(title, dict) and isinstance(body, dict):
                entries[(kind, row["id"])] = {
                    lang: {"title": title[lang], "body": body[lang]}
                    for lang in ("ar", "en")
                    if isinstance(title.get(lang), str) and title[lang].strip()
                    and isinstance(body.get(lang), str) and 0 < len(body[lang].strip()) <= 12000
                }
    return entries


def project(row, published_resources=None):
    unit = row["unit"]
    docs = {doc["kind"]: doc for doc in row["documents"]}
    manifest = json.loads(docs[4]["plainText"])
    if (manifest.get("sourceId") != unit["id"] or manifest.get("publishAllowed") is not False
            or manifest.get("verseKeys") != unit["verseKeys"]):
        raise ValueError(f"Original manifest disagrees with {unit['id']}")
    lessons = {}
    for lang, kind in (("ar", 2), ("en", 3)):
        doc = docs[kind]
        verse_text = {}
        for line in doc["plainText"].splitlines():
            match = VERSE.match(line)
            if match:
                # Keep the exact locator, text and citation from the original.
                verse_text[match[1]] = line
        if list(verse_text) != unit["verseKeys"]:
            raise ValueError(f"Verse coverage mismatch in {unit['id']} ({lang})")
        lessons[lang] = {"text": doc["plainText"], "verses": verse_text}

    assessment = docs[5]
    originals = assessment["questions"]
    first = assessment["plainText"].find(originals[0]["original"]) if originals else -1
    activity = assessment["plainText"][:first].strip() if first >= 0 else ""
    questions = [parsed for question in originals if (parsed := question_projection(question))]
    related = []
    seen = set()
    for candidate in manifest.get("relationshipCandidates", []):
        kind, identifier = candidate.get("targetType"), candidate.get("targetId")
        if kind not in RELATED_TYPES or not isinstance(identifier, str) or not RELATED_ID.fullmatch(identifier):
            continue
        key = (kind, identifier, str(candidate.get("verseScope", "")))
        if key in seen:
            continue
        seen.add(key)
        link = {"type": kind, "id": identifier, "scope": key[2],
                "relation": str(candidate.get("relationType", ""))}
        if published_resources and (text := published_resources.get((kind, identifier))):
            link["previewText"] = text
        related.append(link)
    material = {"version": 1, "visibility": "private_staging", "id": unit["id"], "title": unit["title"],
                "verses": unit["verseKeys"], "lessons": lessons, "activity": activity, "questions": questions,
                "questionCount": len(originals), "related": related}
    return json.dumps(material, ensure_ascii=False, separators=(",", ":")).encode("utf-8")


def load_package(path, published_resources=None):
    manifest = json.loads((path / "manifest.json").read_bytes())
    if (manifest.get("schemaVersion") != 1 or manifest.get("visibility") != "private_staging"
            or manifest.get("importAllowed") is not False or manifest.get("publishAllowed") is not False):
        raise ValueError("The local preview requires a blocked private staging manifest")
    payloads = {}
    for name in ("drafts.json", "source-audit.json"):
        file = path / name
        if file.stat().st_size > 40 * 1024 * 1024:
            raise ValueError("Private preview file exceeds its size budget")
        payloads[name] = file.read_bytes()
        if sha256(payloads[name]).hexdigest() != manifest["checksums"][name]:
            raise ValueError(f"Checksum mismatch in {name}")
    rows = json.loads(payloads["drafts.json"])["units"]
    keys = [row["unit"]["id"] for row in rows]
    if keys != manifest["unitIds"] or len(set(keys)) != len(keys) or not all(UNIT.fullmatch(key) for key in keys):
        raise ValueError("Invalid private unit list")
    return {row["unit"]["id"]: project(row, published_resources) for row in rows}


LESSON_ID = "lesson:quran-tafsir-journey:{}"
LESSON_MAX = 200 * 1024


def attach_lessons(units, folder):
    """Add finished lessons from lesson-package folders to the private preview.

    Each `folder/<QTJ-nnn>/lesson.json` that names a unit in `units` adds
    `lessons.<lang>.lesson`, the lesson's `madar.lesson/1` markup, which the
    app draws with the journey lesson reader. Only private drafts are taken;
    nothing here can publish. Returns the unit ids that got a lesson.
    """
    attached = []
    for path in sorted(Path(folder).glob("QTJ-*/lesson.json")):
        unit_id = path.parent.name
        if unit_id not in units:
            continue
        package = json.loads(path.read_bytes())
        if (package.get("lessonId") != LESSON_ID.format(unit_id)
                or package.get("status") not in ("draft", "in_review")
                or package.get("visibility") != "private"):
            raise ValueError(f"Only a private draft lesson can be previewed: {unit_id}")
        material = json.loads(units[unit_id])
        for lang in ("ar", "en"):
            markup = ((package.get("content") or {}).get(lang) or {}).get("markup")
            if markup is None:
                continue
            if (not isinstance(markup, str) or not markup.startswith("@title ")
                    or len(markup.encode("utf-8")) > LESSON_MAX):
                raise ValueError(f"Invalid lesson markup: {unit_id} ({lang})")
            material["lessons"][lang]["lesson"] = markup
        units[unit_id] = json.dumps(material, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        attached.append(unit_id)
    return attached


def handler_for(web_root, units):
    titles = {key: json.loads(unit)["title"] for key, unit in units.items()}
    title_payload = json.dumps({"version": 1, "titles": titles}, ensure_ascii=False,
                               separators=(",", ":")).encode("utf-8")

    class PreviewHandler(SimpleHTTPRequestHandler):
        def __init__(self, *args, **kwargs):
            super().__init__(*args, directory=web_root, **kwargs)

        def end_headers(self):
            self.send_header("Cache-Control", "no-store")
            self.send_header("X-Content-Type-Options", "nosniff")
            self.send_header("Referrer-Policy", "no-referrer")
            super().end_headers()

        def do_GET(self):
            path = urlsplit(self.path).path
            if path.startswith("/__qtj_preview/"):
                # DNS-rebinding or a cross-site fetch cannot read local editor data.
                port = self.server.server_port
                host = self.headers.get("Host")
                valid_hosts = {f"127.0.0.1:{port}", f"localhost:{port}"}
                origin = self.headers.get("Origin")
                if (host not in valid_hosts or origin not in (None, f"http://{host}")
                        or self.headers.get("Sec-Fetch-Site") == "cross-site"):
                    self.send_error(403)
                    return
                match = re.fullmatch(r"/__qtj_preview/units/([^/]+)\.json", path)
                payload = (title_payload if path == "/__qtj_preview/titles.json"
                           else units.get(match[1]) if match else None)
                if payload is None:
                    self.send_error(404)
                    return
                self.send_response(200)
                self.send_header("Content-Type", "application/json; charset=utf-8")
                self.send_header("Content-Length", str(len(payload)))
                self.end_headers()
                self.wfile.write(payload)
            else:
                if path in {"/quran/tafsir-journey", "/app/quran/tafsir-journey"}:
                    self.path = "/index.html"
                if not Path(self.translate_path(self.path)).resolve().is_relative_to(web_root):
                    self.send_error(404)
                    return
                super().do_GET()

        def list_directory(self, path):
            self.send_error(404)
            return None

        def do_HEAD(self):
            if urlsplit(self.path).path.startswith("/__qtj_preview/"):
                self.send_error(405)
            elif not Path(self.translate_path(self.path)).resolve().is_relative_to(web_root):
                self.send_error(404)
            else:
                super().do_HEAD()

    return PreviewHandler


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("private_package", type=Path)
    parser.add_argument("web_root", type=Path)
    parser.add_argument("--port", type=int, default=8786)
    parser.add_argument("--lessons", type=Path,
                        help="Folder of private lesson packages (QTJ-nnn/lesson.json) to show as finished lessons")
    parser.add_argument("--fetch-related", action="store_true",
                        help="Resolve linked texts from the first-party published catalogs for loopback preview")
    args = parser.parse_args()
    web_root = args.web_root.resolve()
    package = args.private_package.resolve()
    if not (web_root / "flutter_bootstrap.js").is_file() or not (web_root / "index.html").is_file():
        parser.error("Provide the isolated Flutter web build directory")
    if package == web_root or web_root in package.parents:
        parser.error("Keep the private package outside the web build directory")
    units = load_package(package, read_published_resources() if args.fetch_related else None)
    if args.lessons:
        print(f"Finished lessons: {', '.join(attach_lessons(units, args.lessons)) or 'none'}", flush=True)
    with ThreadingHTTPServer(("127.0.0.1", args.port), handler_for(web_root, units)) as server:
        print(f"Private Journey: {len(units)} units on http://127.0.0.1:{server.server_port}/quran/tafsir-journey",
              flush=True)
        server.serve_forever()


if __name__ == "__main__":
    main()
