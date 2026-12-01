#!/usr/bin/env python3
"""Builds the PRODUCTION import pack from verified private runs: one folder with plan.json, the import files in order, the source records and
SHA256SUMS. Nothing in it is committed to git; the owner uploads it to the server (outside public_html) and runs hosting/hadith-bulk-import.php.

Order: Al-Nawawi's Forty, Riyad as-Salihin, then the new books in the owner's priority order. For each new book only the LATEST run is used, after
every file of the run is checked against the SHA-256 in its manifest. Hisn al-Muslim is never included.

  python3 make_import_pack.py --runs <private>/ss-import/runs --riyad-run <private run folder> --nawawi-import docs/content/hadith/nawawi40/nawawi40.import.json \
      --nawawi-source docs/content/hadith/nawawi40/nawawi40.source.json --out <private>/production-pack
"""
import argparse
import hashlib
import json
import shutil
import sys
from datetime import datetime, timezone
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import sunnahsource_config as c  # noqa: E402

FORBIDDEN_BOOKS = ("hisn", "husn", "حصن")


class PackError(Exception):
    pass


def sha256(path: Path) -> str:
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def latest_run(folder: Path) -> Path:
    runs = sorted(p for p in folder.iterdir() if (p / "manifest.json").exists())
    if not runs:
        raise PackError(f"{folder}: no valid run (a run folder with manifest.json)")
    return runs[-1]


def verified_files(run: Path) -> tuple:
    """(book id, [import file paths in order], [source records]) after checking every file against the manifest."""
    manifest = json.loads((run / "manifest.json").read_text(encoding="utf-8"))
    for name, digest in manifest["files"].items():
        if sha256(run / name) != digest:
            raise PackError(f"{run.name}/{name}: does not match the SHA-256 in its manifest")
    extra = {p.name for p in run.glob("*.json")} - set(manifest["files"]) - {"manifest.json"}
    if extra:
        raise PackError(f"{run}: unexpected files {sorted(extra)}")
    sources = json.loads((run / manifest["sources"]).read_text(encoding="utf-8"))
    return manifest["book"], [run / n for n in manifest["importOrder"]], sources


def describe(path: Path) -> dict:
    items = json.loads(path.read_text(encoding="utf-8"))["items"]
    kinds = {}
    for item in items:
        kinds[item["kind"]] = kinds.get(item["kind"], 0) + 1
    return {"items": len(items), "kinds": kinds}


def build(runs: Path, riyad_run: Path, nawawi_import: Path, nawawi_source: Path, out: Path, only=None) -> dict:
    out.mkdir(parents=True, exist_ok=True)
    if any(out.iterdir()):
        raise PackError(f"{out} is not empty: a pack is never built over another one")
    groups = []          # (book, [paths])
    sources = {}
    nawawi_record = json.loads(nawawi_source.read_text(encoding="utf-8"))
    sources[nawawi_record["id"]] = nawawi_record
    groups.append(("nawawi-40", [nawawi_import]))
    book, paths, found = verified_files(riyad_run)
    groups.append((book, paths))
    for s in found:
        sources[s["id"]] = s
    for key in c.PRIORITY:
        if key not in c.NEW_BOOK_IDS or (only is not None and key not in only):
            continue
        folder = runs / c.NEW_BOOK_IDS[key]
        book, paths, found = verified_files(latest_run(folder))
        if book != c.NEW_BOOK_IDS[key]:
            raise PackError(f"{folder}: the run is for '{book}'")
        groups.append((book, paths))
        for s in found:
            sources[s["id"]] = s
    plan_files, expected_books, stable_ids = [], {}, set()
    order = 0
    for book, paths in groups:
        if any(word in book.lower() for word in FORBIDDEN_BOOKS):
            raise PackError(f"{book}: Hisn al-Muslim is never imported")
        for path in paths:
            order += 1
            target = out / "files" / f"{order:03d}-{book}" / path.name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(path, target)
            meta = describe(target)
            plan_files.append({"order": order, "book": book, "path": target.relative_to(out).as_posix(), "sha256": sha256(target), **meta})
            for item in json.loads(target.read_text(encoding="utf-8"))["items"]:
                record = item["record"]
                if item["kind"] == "chapter":
                    expected_books.setdefault(record["bookId"], {"appearances": 0, "chapters": 0})["chapters"] += 1
                elif item["kind"] == "hadith":
                    stable_ids.add(record["stableId"])
                    for e in record["entries"]:
                        expected_books.setdefault(e["bookId"], {"appearances": 0, "chapters": 0})["appearances"] += 1
    (out / "sources").mkdir()
    for sid, record in sources.items():
        (out / "sources" / f"{sid}.json").write_text(json.dumps(record, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    plan = {"format": 1, "createdAt": datetime.now(timezone.utc).isoformat(timespec="seconds"), "files": plan_files,
            "sources": {sid: {"redistribution": r["redistribution"], "modification": r["modification"], "version": r.get("version", "")} for sid, r in sources.items()},
            "expected": {"hadithRecords": len(stable_ids), "books": dict(sorted(expected_books.items()))}, "note": "Drafts only. Hisn al-Muslim is not part of this pack."}
    (out / "plan.json").write_text(json.dumps(plan, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    lines = [f"{sha256(p)}  {p.relative_to(out).as_posix()}" for p in sorted(out.rglob("*")) if p.is_file()]
    (out / "SHA256SUMS").write_text("\n".join(lines) + "\n", encoding="utf-8")
    return plan


def main(argv) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--runs", required=True, type=Path)
    p.add_argument("--riyad-run", required=True, type=Path)
    p.add_argument("--nawawi-import", required=True, type=Path)
    p.add_argument("--nawawi-source", required=True, type=Path)
    p.add_argument("--out", required=True, type=Path)
    p.add_argument("--only", help="comma-separated new books (default all 15)")
    a = p.parse_args(argv)
    try:
        c.ensure_private_output(a.out, create=True)
        plan = build(a.runs, a.riyad_run, a.nawawi_import, a.nawawi_source, a.out, a.only.split(",") if a.only else None)
    except (PackError, c.ConfigError) as error:
        print("error:", error, file=sys.stderr)
        return 2
    print(json.dumps({"files": len(plan["files"]), "books": len(plan["expected"]["books"]), "hadithRecords": plan["expected"]["hadithRecords"], "sources": sorted(plan["sources"])}))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
