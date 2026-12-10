"""Create a blocked Tafsir Journey package from read-only Google Docs exports."""
from argparse import ArgumentParser
from collections import Counter
from hashlib import sha256
import json
from pathlib import Path
import re

FILES = {
    "units": "units", "plans": "plans", "placements": "placements",
    "relationships": "relationships", "catalog": "catalog",
    "source-registry": "sources", "editorial": "records",
    "unresolved": "unresolvedLookups", "review-status": "unitReviews", "media": "proposals",
}
GATES = {"visibility": "private_staging", "importAllowed": False, "publishAllowed": False}
VERSE = re.compile(r"^\s*(\d{1,3}:\d{1,3})[ \t]+[—–|\-][ \t]+\S", re.MULTILINE)
QUESTION = re.compile(r"^[ \t]*(Q\d+|\d+)[ \t]*(?:\||\.(?=[ \t])|(?=\([0-9]))", re.MULTILINE)
ANSWER = re.compile(r"(?<!\w)(?:Key[ \t]+|Answer(?:[ \t]*[:：])?[ \t]+|الإجابة[ \t]*[:：][ \t]*)([A-E])(?=\s|[;؛.،:：—–-]|$)", re.IGNORECASE)
TRAILING_ANSWER = re.compile(r"\.[ \t]+(?:الإجابة[ \t]+)?([A-C]):[ \t]+\S")
INLINE_CHOICES = re.compile(r"[?؟][ \t]+A[ \t]+\S.*?;[ \t]+B[ \t]+\S.*?;[ \t]+C[ \t]+\S")


def load_json(path):
    return json.loads(path.read_text(encoding="utf-8-sig"))


def digest(data):
    return sha256(data.encode("utf-8")).hexdigest()


def body_blocks(content):
    blocks = []
    for element in content:
        if "paragraph" in element:
            paragraph = element["paragraph"]
            runs = []
            for item in paragraph.get("elements", []):
                if "textRun" in item:
                    run = item["textRun"]
                    saved = {"text": run.get("content", "")}
                    style = run.get("textStyle", {})
                    if style.get("link", {}).get("url"):
                        saved["href"] = style["link"]["url"]
                    for name in ("bold", "italic", "underline"):
                        if style.get(name) is True:
                            saved[name] = True
                    runs.append(saved)
                else:
                    runs.append({"elementType": next(
                        (k for k in item if k not in {"startIndex", "endIndex"}), "unknown"
                    )})
            style = paragraph.get("paragraphStyle", {})
            blocks.append({"kind": "paragraph", "runs": runs,
                           "style": style.get("namedStyleType"), "direction": style.get("direction"),
                           "bullet": paragraph.get("bullet")})
        elif "table" in element:
            blocks.append({"kind": "table", "rows": [
                [{"rowSpan": cell.get("tableCellStyle", {}).get("rowSpan", 1),
                  "columnSpan": cell.get("tableCellStyle", {}).get("columnSpan", 1),
                  "blocks": body_blocks(cell.get("content", []))}
                 for cell in row.get("tableCells", [])] for row in element["table"].get("tableRows", [])
            ]})
        elif "sectionBreak" not in element:
            blocks.append({"kind": "unsupported", "elementType": next(
                (k for k in element if k not in {"startIndex", "endIndex"}), "unknown"
            )})
    return blocks


def blocks_text(blocks):
    result = []
    for block in blocks:
        if block["kind"] == "paragraph":
            result.append("".join(run.get("text", "") for run in block["runs"]))
        if block["kind"] == "table":
            result.append("\n".join("\t".join(blocks_text(cell["blocks"]) for cell in row)
                                    for row in block["rows"]))
    return "".join(result)


def check_block_support(blocks):
    for block in blocks:
        if block["kind"] == "unsupported":
            yield block["elementType"]
        if block["kind"] == "paragraph":
            yield from (run["elementType"] for run in block["runs"] if "elementType" in run)
        if block["kind"] == "table":
            for row in block["rows"]:
                for cell in row:
                    yield from check_block_support(cell["blocks"])


def extract(record, path):
    text = path.read_text(encoding="utf-8")
    doc = json.loads(text)
    if doc.get("documentId") != record["documentId"] or not doc.get("revisionId"):
        raise ValueError("Document identity or revision mismatch")
    if doc.get("title") != record["title"]:
        raise ValueError("Source title differs from the catalog")
    tabs = [tab for tab in doc.get("tabs") or [] if "content" in (tab.get("body") or {})]
    if not tabs:
        body = doc.get("body") or {}
        if "content" not in body:
            raise ValueError("Document body is missing; use a full Docs export")
        tabs = [{"tabId": None, "title": None, "body": body}]
    sections = [
        {"tabId": tab["tabId"], "title": tab.get("title"), "blocks": body_blocks(tab["body"]["content"])}
        for tab in tabs
    ]
    plain = "\n".join(blocks_text(section["blocks"]) for section in sections)
    if not plain.strip():
        raise ValueError("Empty document")
    unsupported = sorted({node for section in sections for node in check_block_support(section["blocks"])})
    return {
        "kind": record["kind"], "documentId": record["documentId"], "title": doc["title"],
        "revisionId": doc["revisionId"], "modifiedTime": doc.get("modified_time"), "sourceSha256": digest(text),
        "plainText": plain, "sections": sections, "unsupported": unsupported,
    }


def audit_unit(unit, docs):
    issues = []
    for kind in (2, 3):
        if kind in docs:
            found = VERSE.findall(docs[kind]["plainText"])
            expected = unit["verseKeys"]
            if found != expected:
                counter = Counter(found)
                issues.append({"code": "VERSE_MARKERS_DIFFER", "kind": kind,
                               "missing": [key for key in expected if key not in counter],
                               "additionalOrRepeated": sorted(key for key, count in counter.items()
                                                              if key not in expected or count > 1)})
    if 4 in docs:
        manifest = json.loads(docs[4]["plainText"])
        if (manifest.get("sourceId") != unit["id"] or manifest.get("verseKeys") != unit["verseKeys"]
                or manifest.get("visibility") != "private_staging" or manifest.get("publishAllowed") is not False):
            issues.append({"code": "ORIGINAL_MANIFEST_MISMATCH", "kind": 4})
    if 5 in docs:
        question_text = docs[5]["plainText"]
        markers = list(QUESTION.finditer(question_text))
        ids = [marker[1] for marker in markers]
        if not 2 <= len(set(ids)) == len(ids) <= 5:
            issues.append({"code": "QUESTION_MARKERS_REQUIRE_REVIEW", "kind": 5, "found": len(markers)})
        questions = []
        for index, marker in enumerate(markers):
            end = markers[index + 1].start() if index + 1 < len(markers) else len(question_text)
            original = question_text[marker.start():end]
            keys = list(ANSWER.finditer(original))
            if not keys and INLINE_CHOICES.search(original):
                keys = list(TRAILING_ANSWER.finditer(original))
            if len(keys) != 1 or not re.search(
                rf"(?:^|[\n.!?;؛؟])[ \t]*{keys[0][1]}(?:[.)])?[ \t]+\S",
                original[:keys[0].start()], re.MULTILINE
            ):
                issues.append({"code": "ANSWER_KEY_REQUIRES_REVIEW", "kind": 5, "questionId": marker[1]})
                continue
            questions.append({"id": marker[1], "original": original, "answerOption": keys[0][1],
                              "answerSource": original[keys[0].start():].rstrip("\n")})
        docs[5]["questions"] = questions
    for kind, doc in docs.items():
        if doc["unsupported"]:
            issues.append({"code": "RICH_ELEMENTS_REQUIRE_REVIEW", "kind": kind, "types": doc["unsupported"]})
    return issues


def build(staging, destination, through):
    base = {name: load_json(staging / f"{name}.json") for name in FILES}
    validation = load_json(staging / "validation.json")
    package_id = validation["packageId"]
    if any(validation.get(key) != val for key, val in GATES.items()):
        raise ValueError("Expected the blocked staging validation report")
    for name, key in FILES.items():
        data = base[name]
        if (data.get("schemaVersion") != 1 or data.get("packageId") != package_id
                or data.get("visibility") != "private_staging" or data.get("publishAllowed") is not False
                or data.get("importAllowed", False) is not False or not isinstance(data.get(key), list)):
            raise ValueError(f"Unexpected staging file envelope: {name}")

    all_units = base["units"]["units"]
    expected_ids = [f"QTJ-{n:03}" for n in range(1, 121)]
    if [u["id"] for u in all_units] != expected_ids:
        raise ValueError("Unexpected unit index")
    catalog = {(row["unitId"], row["kind"]): row for row in base["catalog"]["catalog"]}
    unique_ids = {row["documentId"] for row in catalog.values()}
    if (set(catalog) != {(unit_id, kind) for unit_id in expected_ids for kind in range(1, 8)}
            or len(base["catalog"]["catalog"]) != len(catalog) or len(unique_ids) != len(catalog)
            or any(not re.fullmatch(r"[\w-]{15,120}", doc_id, re.ASCII) for doc_id in unique_ids)):
        raise ValueError("Duplicate, missing or invalid original document index")

    checked = planned = 0
    reports = []
    drafts = []
    for unit in all_units[:through]:
        docs = {}
        issues = []
        for kind in range(1, 8):
            planned += 1
            record = catalog[unit["id"], kind]
            try:
                docs[kind] = extract(record, staging / "docs" / f"{record['documentId']}.json")
            except (OSError, ValueError) as err:
                issue = "MISSING_ORIGINAL" if isinstance(err, FileNotFoundError) else "INVALID_ORIGINAL"
                issues.append({"code": issue, "kind": kind, "documentId": record["documentId"]})
        checked += len(docs)
        try:
            issues += audit_unit(unit, docs)
        except (json.JSONDecodeError, AttributeError):
            issues.append({"code": "INVALID_ORIGINAL_MANIFEST", "kind": 4})
        reports.append({"unitId": unit["id"], "originals": len(docs), "issues": issues})
        drafts.append({"unit": unit, "documents": list(docs.values())})

    report = {
        "packageId": package_id, **GATES, "requestedUnits": through, "originalsRead": checked, "originalsExpected": planned,
        "unitsWithAllOriginals": sum(row["originals"] == 7 for row in reports),
        "unitsWithAllChecksPassed": sum(not row["issues"] for row in reports), "reports": reports,
        "openSourceWarnings": len(base["source-registry"].get("placementSourceWarnings", [])),
        "openLookups": len(base["unresolved"]["unresolvedLookups"]),
        "openResourceLookups": len(base["unresolved"].get("resourceLookups", [])),
    }
    files = {
        "drafts.json": {"units": drafts},
        "source-audit.json": report,
    }
    destination.mkdir(parents=True, exist_ok=False)
    manifest = {
        "schemaVersion": 1, "packageId": package_id, **GATES, "unitIds": expected_ids[:through],
        "upstreamFiles": {f"{name}.json": sha256((staging / f"{name}.json").read_bytes()).hexdigest()
                          for name in (*FILES, "validation")},
        "checksums": {},
    }
    for name, data in files.items():
        encoded = json.dumps(data, ensure_ascii=False, separators=(",", ":"), allow_nan=False)
        (destination / name).write_bytes(encoded.encode("utf-8"))
        manifest["checksums"][name] = digest(encoded)
    (destination / "manifest.json").write_bytes(
        json.dumps(manifest, ensure_ascii=False, indent=2).encode("utf-8"))
    return report


if __name__ == "__main__":
    cli = ArgumentParser(description=__doc__)
    cli.add_argument("staging", type=Path, help="Private directory with staging JSON and original Docs API exports")
    cli.add_argument("destination", type=Path, help="A new private output directory")
    cli.add_argument("--through", type=int, default=120, choices=range(1, 121), metavar="1..120")
    options = cli.parse_args()
    print(json.dumps(build(options.staging, options.destination, options.through), ensure_ascii=True))
