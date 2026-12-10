"""Build and verify the published tafsir release tree.

The output mirrors what the Hostinger deployment expects and what the app
downloads::

    public_html/tafsir-data/manifest.json
    public_html/tafsir-data/<id>/<version>/tafsir-<sha12>.db.gz
    public_html/tafsir-data/<id>/<version>/metadata.json
    private-import/<id>-<version>.json.gz      (never in the web root)
    private-import/index.json
    validation.json
    RELEASE_NOTES.md
"""

from __future__ import annotations

import gzip
import hashlib
import io
import json
import shutil
import sqlite3
import tempfile
from datetime import date, datetime, timezone
from pathlib import Path

from .datasets import DATASET_VERSION, SCHEMA_VERSION
from .sources import TafsirSource

PUBLIC_DIR = "public_html"
DATA_DIR = "tafsir-data"
PRIVATE_DIR = "private-import"
COMPRESSION = "gzip"
DATABASE_SCHEMA_VERSION = 1
DEFAULT_BASE_URL = "https://quran.abdulrahmanalsaeed.com/" + DATA_DIR

# Identical to tafsirPublicHtaccess() in hosting/admin/tafsir-model.php.
HTACCESS = """# Managed by the Madar tafsir publisher. Artifacts are gzip files that must be
# served as-is, never re-compressed.
<IfModule mod_mime.c>
    AddType application/gzip .gz
</IfModule>
<IfModule mod_headers.c>
    <FilesMatch "\\.db\\.gz$">
        Header set Content-Type "application/gzip"
        Header unset Content-Encoding
        Header set Cache-Control "public, max-age=31536000, immutable"
        Header set X-Content-Type-Options "nosniff"
    </FilesMatch>
    <FilesMatch "manifest\\.json$">
        Header set Cache-Control "public, max-age=60"
        Header set X-Content-Type-Options "nosniff"
    </FilesMatch>
    <FilesMatch "edits-[0-9a-f]+\\.json$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>
</IfModule>
Options -Indexes
"""


class ReleaseError(Exception):
    pass


def _sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def _sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def _gzip_bytes(data: bytes) -> bytes:
    """Deterministic gzip: no file name, fixed mtime, maximum compression."""

    buffer = io.BytesIO()
    with gzip.GzipFile(
        filename="",
        mode="wb",
        fileobj=buffer,
        compresslevel=9,
        mtime=0,
    ) as handle:
        handle.write(data)
    return buffer.getvalue()


def _gzip_file(source: Path, destination: Path) -> dict:
    digest = hashlib.sha256()
    raw_bytes = 0
    buffer = io.BytesIO()
    with gzip.GzipFile(
        filename="", mode="wb", fileobj=buffer, compresslevel=9, mtime=0
    ) as handle:
        with source.open("rb") as reader:
            for chunk in iter(lambda: reader.read(1024 * 1024), b""):
                raw_bytes += len(chunk)
                digest.update(chunk)
                handle.write(chunk)
    compressed = buffer.getvalue()
    destination.write_bytes(compressed)
    return {
        "bytes": len(compressed),
        "sha256": _sha256_bytes(compressed),
        "uncompressed_bytes": raw_bytes,
        "uncompressed_sha256": digest.hexdigest(),
    }


def _roundtrip_check(compressed: Path, artifact: dict) -> None:
    """Decompress and compare length and digest before publishing anything."""

    digest = hashlib.sha256()
    total = 0
    with gzip.open(compressed, "rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            total += len(chunk)
            digest.update(chunk)
    if total != artifact["uncompressed_bytes"]:
        raise ReleaseError(
            f"{compressed}: {total} bytes after decompression, "
            f"expected {artifact['uncompressed_bytes']}"
        )
    if digest.hexdigest() != artifact["uncompressed_sha256"]:
        raise ReleaseError(f"{compressed}: decompressed SHA-256 mismatch")


def _integrity(path: Path) -> dict:
    connection = sqlite3.connect(f"file:{path.as_posix()}?mode=ro", uri=True)
    try:
        integrity = str(connection.execute("PRAGMA integrity_check").fetchone()[0])
        rows = int(connection.execute("SELECT COUNT(*) FROM tafsir").fetchone()[0])
        surahs = int(
            connection.execute(
                "SELECT COUNT(DISTINCT CAST(substr(ayah_key, 1, "
                "instr(ayah_key, ':') - 1) AS INTEGER)) FROM tafsir"
            ).fetchone()[0]
        )
        texts = int(
            connection.execute(
                "SELECT COUNT(*) FROM tafsir WHERE trim(text) <> ''"
            ).fetchone()[0]
        )
    finally:
        connection.close()
    return {
        "integrity_check": integrity,
        "rows": rows,
        "surahs": surahs,
        "text_rows": texts,
        "reference_rows": rows - texts,
    }


def build_release(
    sources: list[TafsirSource],
    output: Path,
    *,
    version: str = DATASET_VERSION,
    base_url: str = DEFAULT_BASE_URL,
    release_date: str | None = None,
    validation: dict | None = None,
) -> dict:
    """Write the release tree and return the manifest that was produced."""

    output = output.resolve()
    public = output / PUBLIC_DIR / DATA_DIR
    private = output / PRIVATE_DIR
    if output.exists():
        # Only replace a tree this command produced; never wipe an arbitrary
        # folder because of a mistyped --output.
        if not public.is_dir():
            raise ReleaseError(
                f"refusing to replace {output}: it is not a tafsir release tree"
            )
        shutil.rmtree(output)
    public.mkdir(parents=True)
    private.mkdir(parents=True)

    released = (release_date or date.today().isoformat())
    books = []
    private_index = []
    with tempfile.TemporaryDirectory() as temporary:
        staging = Path(temporary)
        for source in sources:
            dataset = source.dataset
            target = public / dataset.id / version
            target.mkdir(parents=True)

            staged_db = staging / f"{dataset.id}.db"
            shutil.copyfile(source.db_path, staged_db)
            artifact = _gzip_file(staged_db, target / "tafsir.db.gz")
            if artifact["uncompressed_sha256"] != source.db_sha256:
                raise ReleaseError(
                    f"{dataset.id}: the copied database does not match the source"
                )
            _roundtrip_check(target / "tafsir.db.gz", artifact)
            # The published file is content-addressed, so republishing a version
            # can never change the bytes an existing URL serves.
            artifact_name = f"tafsir-{artifact['sha256'][:12]}.db.gz"
            (target / "tafsir.db.gz").replace(target / artifact_name)

            info = _integrity(staged_db)
            if info["integrity_check"] != "ok":
                raise ReleaseError(f"{dataset.id}: integrity_check {info['integrity_check']}")
            if info["rows"] != 6236 or info["surahs"] != 114:
                raise ReleaseError(
                    f"{dataset.id}: {info['rows']} rows across {info['surahs']} surahs"
                )

            metadata = dataset.metadata()
            metadata.update(
                {
                    "dataset_version": version,
                    "database_schema_version": DATABASE_SCHEMA_VERSION,
                    "release_date": released,
                    "coverage": {
                        "surahs": info["surahs"],
                        "ayahs": info["rows"],
                        "text_entries": info["text_rows"],
                        "reference_entries": info["reference_rows"],
                    },
                    "artifact": {
                        "path": f"{dataset.id}/{version}/{artifact_name}",
                        "compression": COMPRESSION,
                        **artifact,
                    },
                }
            )
            (target / "metadata.json").write_text(
                json.dumps(metadata, ensure_ascii=False, indent=2) + "\n",
                encoding="utf-8",
            )

            private_json = private / f"{dataset.id}-{version}.json.gz"
            private_json.write_bytes(_gzip_bytes(source.json_path.read_bytes()))
            private_entry = {
                "id": dataset.id,
                "version": version,
                "file": private_json.name,
                "bytes": private_json.stat().st_size,
                "sha256": _sha256_file(private_json),
                "source_json_bytes": source.json_bytes,
                "source_json_sha256": source.json_sha256,
                "original_file": dataset.json_file,
            }
            private_index.append(private_entry)

            books.append(
                {
                    "id": dataset.id,
                    "name_ar": dataset.name_ar,
                    "name_en": dataset.name_en,
                    "author_ar": dataset.author_ar,
                    "author_en": dataset.author_en,
                    "language": dataset.language,
                    "direction": dataset.direction,
                    "version": version,
                    "metadata_path": f"{dataset.id}/{version}/metadata.json",
                    "download_url": f"{base_url}/{dataset.id}/{version}/{artifact_name}",
                    "artifact": {
                        "path": f"{dataset.id}/{version}/{artifact_name}",
                        "compression": COMPRESSION,
                        "download_url": f"{base_url}/{dataset.id}/{version}/{artifact_name}",
                        **artifact,
                    },
                    "coverage": metadata["coverage"],
                    "order": len(books) + 1,
                    "enabled": True,
                }
            )

    manifest = {
        "schema_version": SCHEMA_VERSION,
        "dataset_version": version,
        "release_date": released,
        "generated_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "verse_numbering": "kufi-6236",
        "surah_count": 114,
        "ayah_count": 6236,
        "database_schema_version": DATABASE_SCHEMA_VERSION,
        "compression": COMPRESSION,
        "books": books,
    }
    (public / "manifest.json").write_text(
        json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    (public / ".htaccess").write_text(HTACCESS, encoding="utf-8")
    (private / "index.json").write_text(
        json.dumps(
            {"version": version, "files": private_index}, ensure_ascii=False, indent=2
        )
        + "\n",
        encoding="utf-8",
    )
    if validation is not None:
        (output / "validation.json").write_text(
            json.dumps(validation, ensure_ascii=False, indent=2) + "\n",
            encoding="utf-8",
        )
    return manifest


def verify_release(release: Path, *, deep: bool = True) -> list[str]:
    """Check a built tree against its manifest; returns the problems found."""

    problems: list[str] = []
    data = release / PUBLIC_DIR / DATA_DIR
    manifest_path = data / "manifest.json"
    if not manifest_path.is_file():
        return [f"missing {manifest_path}"]
    try:
        manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as error:
        return [f"manifest is not valid JSON: {error}"]
    if manifest.get("schema_version") != SCHEMA_VERSION:
        problems.append(f"manifest schema_version {manifest.get('schema_version')}")
    books = manifest.get("books")
    if not isinstance(books, list) or not books:
        return problems + ["manifest has no books"]

    with tempfile.TemporaryDirectory() as temporary:
        for book in books:
            name = f"book {book.get('id')}"
            artifact = book.get("artifact") or {}
            path = data / str(artifact.get("path", ""))
            if not path.is_file():
                problems.append(f"{name}: missing {path}")
                continue
            if path.stat().st_size != artifact.get("bytes"):
                problems.append(f"{name}: size {path.stat().st_size} != {artifact.get('bytes')}")
            if _sha256_file(path) != artifact.get("sha256"):
                problems.append(f"{name}: compressed SHA-256 mismatch")
            expected_name = f"tafsir-{str(artifact.get('sha256'))[:12]}.db.gz"
            if Path(str(artifact.get("path", ""))).name != expected_name:
                problems.append(f"{name}: artifact name is not content-addressed")
            if manifest.get("dataset_version") != book.get("version"):
                problems.append(f"{name}: book version differs from the dataset version")
            if artifact.get("download_url") != book.get("download_url"):
                problems.append(f"{name}: download_url is not the artifact URL")
            if not str(book.get("download_url", "")).startswith("https://"):
                problems.append(f"{name}: download_url is not HTTPS")
            metadata_path = data / str(book.get("metadata_path", ""))
            if not metadata_path.is_file():
                problems.append(f"{name}: missing metadata.json")
            if not deep:
                continue
            unpacked = Path(temporary) / f"{book['id']}.db"
            with gzip.open(path, "rb") as reader, unpacked.open("wb") as writer:
                shutil.copyfileobj(reader, writer)
            if _sha256_file(unpacked) != artifact.get("uncompressed_sha256"):
                problems.append(f"{name}: uncompressed SHA-256 mismatch")
            if unpacked.stat().st_size != artifact.get("uncompressed_bytes"):
                problems.append(f"{name}: uncompressed size mismatch")
            info = _integrity(unpacked)
            if info["integrity_check"] != "ok":
                problems.append(f"{name}: integrity_check {info['integrity_check']}")
            if info["rows"] != 6236 or info["surahs"] != 114:
                problems.append(
                    f"{name}: {info['rows']} rows across {info['surahs']} surahs"
                )
            coverage = book.get("coverage") or {}
            if coverage.get("ayahs") != info["rows"]:
                problems.append(f"{name}: manifest coverage disagrees with the database")
            unpacked.unlink()
    return problems
