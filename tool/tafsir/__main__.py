"""Command line entry point: ``python -m tool.tafsir <command>``."""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

from .datasets import DATASETS, DATASET_VERSION
from .release import DEFAULT_BASE_URL, build_release, verify_release
from .sources import load_sources
from .validate import validate_all

ROOT = Path(__file__).resolve().parents[2]
DEFAULT_SOURCE_DIR = Path(r"D:\Madar Alhuda\تفسير")
DEFAULT_BUILD_DIR = ROOT / "build" / "tafsir-release"
DEFAULT_VALIDATION_JSON = ROOT / "build" / "tafsir-validation.json"
DEFAULT_VALIDATION_MD = ROOT / "docs" / "tafsir" / "VALIDATION_REPORT.md"


def _human(size: int) -> str:
    value = float(size)
    for unit in ("B", "KiB", "MiB", "GiB"):
        if value < 1024 or unit == "GiB":
            return f"{value:,.1f} {unit}" if unit != "B" else f"{int(value):,} B"
        value /= 1024
    return f"{size} B"


def _inspect(args: argparse.Namespace) -> int:
    for dataset in DATASETS:
        source = load_sources(dataset, args.source_dir, with_rows=True)
        canonical = source.canonical_rows()
        print(f"{dataset.id} ({dataset.language})")
        print(f"  db   {source.db_path.name}  {source.db_bytes:,} B  {source.db_sha256}")
        print(f"  json {source.json_path.name}  {source.json_bytes:,} B  {source.json_sha256}")
        print(f"  integrity {source.integrity}; page size {source.page_size}")
        print(
            f"  rows {len(source.rows)}; texts {len(canonical)}; "
            f"references {len(source.reference_rows())}"
        )
        lengths = [len(row.text) for row in canonical.values()]
        print(
            f"  text characters {sum(lengths):,}; longest {max(lengths):,} "
            f"({max(canonical.values(), key=lambda r: len(r.text)).ayah_key})"
        )
        largest = max(canonical.values(), key=lambda r: len(r.ayah_keys.split(",")))
        print(
            f"  largest passage {largest.ayah_key} covering "
            f"{len(largest.ayah_keys.split(','))} ayahs"
        )
    return 0


def _validate(args: argparse.Namespace) -> int:
    results, sources = validate_all(DATASETS, args.source_dir)
    payload = {
        "dataset_version": DATASET_VERSION,
        "checks": [
            {
                "dataset": result.dataset_id,
                "ok": result.ok,
                "facts": result.facts,
                "checks": [
                    {"name": c.name, "status": c.status, "detail": c.detail}
                    for c in result.checks
                ],
            }
            for result in results
        ],
    }
    if args.json:
        args.json.parent.mkdir(parents=True, exist_ok=True)
        args.json.write_text(
            json.dumps(payload, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
        )
        print(f"wrote {args.json}")
    if args.markdown:
        args.markdown.parent.mkdir(parents=True, exist_ok=True)
        args.markdown.write_text(markdown_report(results, payload), encoding="utf-8")
        print(f"wrote {args.markdown}")
    failed = 0
    for result in results:
        status = "PASS" if result.ok else "FAIL"
        print(f"{result.dataset_id}: {status}")
        for check in result.checks:
            if check.status != "pass":
                print(f"  {check.status.upper():4} {check.name}: {check.detail}")
        if not result.ok:
            failed += 1
    return 1 if failed else 0


def _build(args: argparse.Namespace) -> int:
    results, sources = validate_all(DATASETS, args.source_dir)
    failed = [result.dataset_id for result in results if not result.ok]
    if failed and not args.allow_failures:
        for result in results:
            for check in result.failures:
                print(f"{result.dataset_id}: {check.name}: {check.detail}", file=sys.stderr)
        print("Refusing to build a release from a source that failed validation.", file=sys.stderr)
        return 1
    ordered = [sources[dataset.id] for dataset in DATASETS if dataset.id in sources]
    validation = {
        "dataset_version": args.version,
        "checks": [
            {
                "dataset": result.dataset_id,
                "ok": result.ok,
                "facts": result.facts,
                "failures": [c.name for c in result.failures],
                "warnings": [c.name for c in result.warnings],
            }
            for result in results
        ],
    }
    manifest = build_release(
        ordered,
        args.output,
        version=args.version,
        base_url=args.base_url,
        release_date=args.release_date,
        validation=validation,
    )
    print(f"built {len(manifest['books'])} books at {args.output}")
    for book in manifest["books"]:
        artifact = book["artifact"]
        print(
            f"  {book['id']:<16} {_human(artifact['uncompressed_bytes'])} -> "
            f"{_human(artifact['bytes'])}  sha256 {artifact['sha256'][:16]}…"
        )
    problems = verify_release(args.output)
    if problems:
        for problem in problems:
            print(f"verify: {problem}", file=sys.stderr)
        return 1
    print("verify: manifest, sizes, checksums, roundtrip and SQLite integrity all match")
    return 0


def _verify(args: argparse.Namespace) -> int:
    problems = verify_release(args.release, deep=not args.fast)
    if problems:
        for problem in problems:
            print(f"FAIL {problem}")
        return 1
    print(f"OK {args.release}")
    return 0


def markdown_report(results, payload) -> str:
    lines = [
        "# Tafsir validation report",
        "",
        "Generated by `python -m tool.tafsir validate` from the QUL source files.",
        "No text was generated, summarised or reworded: every check reads the",
        "published source as it is.",
        "",
        f"Dataset version: `{payload['dataset_version']}`",
        "",
        "## Summary",
        "",
        "| Dataset | Rows | Passage texts | Shared ayahs | Result |",
        "|---|---|---|---|---|",
    ]
    for result in results:
        facts = result.facts
        lines.append(
            f"| `{result.dataset_id}` | {facts.get('rows', 0):,} | "
            f"{facts.get('canonical_texts', 0):,} | "
            f"{facts.get('reference_rows', 0):,} | "
            f"{'pass' if result.ok else '**fail**'} |"
        )
    for result in results:
        lines += ["", f"## `{result.dataset_id}`", ""]
        if result.facts:
            facts = result.facts
            lines += [
                f"- Passage heads: {facts['canonical_texts']:,}; shared ayahs: "
                f"{facts['reference_rows']:,}",
                f"- Passage sizes: {facts['group_sizes']}",
                f"- Largest passage: `{facts['longest_group']['key']}` covering "
                f"{facts['longest_group']['ayahs']} ayahs",
                f"- Text: {facts['text_characters']:,} characters, mean "
                f"{facts['mean_text_characters']:,} per passage, longest "
                f"`{facts['longest_text']['key']}` at {facts['longest_text']['characters']:,}",
                "",
            ]
        lines += ["| Check | Status | Detail |", "|---|---|---|"]
        for check in result.checks:
            detail = check.detail.replace("|", "\\|")
            lines.append(f"| `{check.name}` | {check.status} | {detail} |")
    lines += [
        "",
        "## How to read this",
        "",
        "- `pass` — the property was verified.",
        "- `warn` — the source has a property worth recording; it does not stop a",
        "  release because the text is published exactly as QUL distributes it.",
        "- `fail` — the source does not have the shape the app requires; the build",
        "  command refuses to publish it.",
        "",
    ]
    return "\n".join(lines) + "\n"


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(prog="python -m tool.tafsir", description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)

    source = argparse.ArgumentParser(add_help=False)
    source.add_argument(
        "--source-dir",
        type=Path,
        default=DEFAULT_SOURCE_DIR,
        help="folder holding the QUL .db and .json files",
    )

    inspect = sub.add_parser("inspect", parents=[source], help="print what the files hold")
    inspect.set_defaults(func=_inspect)

    validate = sub.add_parser("validate", parents=[source], help="run every check")
    validate.add_argument("--json", type=Path, default=DEFAULT_VALIDATION_JSON)
    validate.add_argument("--markdown", type=Path, default=DEFAULT_VALIDATION_MD)
    validate.set_defaults(func=_validate)

    build = sub.add_parser("build", parents=[source], help="build the release tree")
    build.add_argument("--output", type=Path, default=DEFAULT_BUILD_DIR)
    build.add_argument("--version", default=DATASET_VERSION)
    build.add_argument("--base-url", default=DEFAULT_BASE_URL)
    build.add_argument("--release-date", default=None)
    build.add_argument("--allow-failures", action="store_true")
    build.set_defaults(func=_build)

    verify = sub.add_parser("verify", help="verify a built release tree")
    verify.add_argument("--release", type=Path, default=DEFAULT_BUILD_DIR)
    verify.add_argument("--fast", action="store_true", help="skip decompression")
    verify.set_defaults(func=_verify)

    args = parser.parse_args(argv)
    return args.func(args)


if __name__ == "__main__":
    raise SystemExit(main())
