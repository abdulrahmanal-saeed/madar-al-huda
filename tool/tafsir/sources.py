"""Read one tafsir source (SQLite + JSON) without modifying it."""

from __future__ import annotations

import hashlib
import json
import sqlite3
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path

from .datasets import AYAH_COUNT, Dataset


class SourceError(Exception):
    """The source pair cannot be read or does not have the expected shape."""


class DuplicateKeyError(SourceError):
    def __init__(self, key: str) -> None:
        super().__init__(f"duplicate JSON key: {key}")
        self.key = key


def _pairs(pairs: list[tuple[str, object]]) -> dict:
    result: dict[str, object] = {}
    for key, value in pairs:
        if key in result:
            raise DuplicateKeyError(key)
        result[key] = value
    return result


@dataclass(frozen=True)
class TafsirRow:
    ayah_key: str
    group_ayah_key: str
    from_ayah: str
    to_ayah: str
    ayah_keys: str
    text: str


@dataclass(frozen=True)
class TafsirSource:
    dataset: Dataset
    db_path: Path
    json_path: Path
    rows: dict[str, TafsirRow]
    document: dict[str, object]
    integrity: str
    page_size: int
    encoding: str
    db_bytes: int
    json_bytes: int
    db_sha256: str
    json_sha256: str

    @property
    def id(self) -> str:
        return self.dataset.id

    def canonical_rows(self) -> dict[str, TafsirRow]:
        """Rows that hold their own text (the head of a passage group)."""
        return {
            key: row
            for key, row in self.rows.items()
            if row.text.strip() and row.group_ayah_key == key
        }

    def reference_rows(self) -> dict[str, TafsirRow]:
        return {
            key: row
            for key, row in self.rows.items()
            if not row.text.strip()
        }


def _sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def load_sources(
    dataset: Dataset,
    source_dir: Path,
    *,
    with_rows: bool = True,
) -> TafsirSource:
    """Open ``dataset`` read-only from ``source_dir``.

    Both files must exist, be readable and match the documented shape. The
    source files are never written to.
    """

    db_path = source_dir / dataset.db_file
    json_path = source_dir / dataset.json_file
    for path in (db_path, json_path):
        if not path.is_file():
            raise SourceError(f"missing source file: {path}")

    integrity, page_size = _read_database_header(db_path)
    rows: dict[str, TafsirRow] = {}
    if with_rows:
        rows = _read_rows(db_path)

    encoding, document = _read_document(json_path)

    return TafsirSource(
        dataset=dataset,
        db_path=db_path,
        json_path=json_path,
        rows=rows,
        document=document,
        integrity=integrity,
        page_size=page_size,
        encoding=encoding,
        db_bytes=db_path.stat().st_size,
        json_bytes=json_path.stat().st_size,
        db_sha256=_sha256(db_path),
        json_sha256=_sha256(json_path),
    )


def _read_database_header(path: Path) -> tuple[str, int]:
    connection = sqlite3.connect(f"file:{path.as_posix()}?mode=ro", uri=True)
    try:
        integrity = str(connection.execute("PRAGMA integrity_check").fetchone()[0])
        page_size = int(connection.execute("PRAGMA page_size").fetchone()[0])
        tables = {
            row[0]
            for row in connection.execute(
                "SELECT name FROM sqlite_master WHERE type = 'table'"
            )
        }
        if "tafsir" not in tables:
            raise SourceError(f"{path.name}: no tafsir table")
        columns = [
            row[1] for row in connection.execute("PRAGMA table_info(tafsir)")
        ]
        expected = [
            "ayah_key",
            "group_ayah_key",
            "from_ayah",
            "to_ayah",
            "ayah_keys",
            "text",
        ]
        if columns != expected:
            raise SourceError(
                f"{path.name}: unexpected columns {columns!r}, expected {expected!r}"
            )
        for row in connection.execute(
            "SELECT type, name FROM sqlite_master WHERE type IN ('index', 'trigger')"
        ):
            raise SourceError(f"{path.name}: unexpected {row[0]} {row[1]}")
    finally:
        connection.close()
    return integrity, page_size


def _read_rows(path: Path) -> dict[str, TafsirRow]:
    connection = sqlite3.connect(f"file:{path.as_posix()}?mode=ro", uri=True)
    connection.row_factory = sqlite3.Row
    try:
        rows: dict[str, TafsirRow] = {}
        for row in connection.execute(
            "SELECT ayah_key, group_ayah_key, from_ayah, to_ayah, ayah_keys, text "
            "FROM tafsir"
        ):
            key = row["ayah_key"]
            if key in rows:
                raise SourceError(f"{path.name}: duplicate ayah_key {key}")
            rows[key] = TafsirRow(
                ayah_key=key,
                group_ayah_key=row["group_ayah_key"] or "",
                from_ayah=row["from_ayah"] or "",
                to_ayah=row["to_ayah"] or "",
                ayah_keys=row["ayah_keys"] or "",
                text=row["text"] or "",
            )
    finally:
        connection.close()
    return rows


def _read_document(path: Path) -> tuple[str, dict[str, object]]:
    raw = path.read_bytes()
    if raw.startswith(b"\xef\xbb\xbf"):
        raise SourceError(f"{path.name}: unexpected UTF-8 BOM")
    try:
        text = raw.decode("utf-8", errors="strict")
    except UnicodeDecodeError as error:
        raise SourceError(f"{path.name}: not valid UTF-8 ({error})") from error
    try:
        document = json.loads(text, object_pairs_hook=_pairs)
    except DuplicateKeyError:
        raise
    except json.JSONDecodeError as error:
        raise SourceError(f"{path.name}: invalid JSON ({error})") from error
    if not isinstance(document, dict):
        raise SourceError(f"{path.name}: top level is not an object")
    return "utf-8", document


def expected_keys() -> list[str]:
    """The 6236 ayah keys of the Kufi numbering, in order.

    The per-surah counts come from the app's own bundled metadata so the
    package, the app and the tests agree on one numbering.
    """

    counts = surah_ayah_counts()
    return [
        f"{surah}:{ayah}"
        for surah, count in enumerate(counts, start=1)
        for ayah in range(1, count + 1)
    ]


@lru_cache(maxsize=1)
def surah_ayah_counts() -> list[int]:
    root = Path(__file__).resolve().parents[2]
    metadata = root / "apps" / "mobile" / "assets" / "quran" / "metadata.xml"
    if not metadata.is_file():
        raise SourceError(f"missing Quran metadata: {metadata}")
    import re

    counts = [
        int(match)
        for match in re.findall(r'<sura index="\d+" ayas="(\d+)"', metadata.read_text("utf-8"))
    ]
    if len(counts) != 114 or sum(counts) != AYAH_COUNT:
        raise SourceError(
            f"Quran metadata lists {len(counts)} surahs totalling {sum(counts)} ayahs"
        )
    return counts
