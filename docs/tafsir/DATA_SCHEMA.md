# Data schema

## 1. Source (QUL) — one SQLite table

```sql
CREATE TABLE tafsir (
  ayah_key        TEXT,  -- "2:255"
  group_ayah_key  TEXT,  -- the row that holds the text
  from_ayah       TEXT,  -- first ayah of the passage, on the head row
  to_ayah         TEXT,  -- last ayah, on the head row
  ayah_keys       TEXT,  -- "2:255,2:256" on the head row
  text            TEXT   -- HTML; empty on the other rows
);
```

Rules verified for all three files:

- 6,236 rows, one per ayah of the Kufi numbering.
- Every key appears once.
- A row with text has `group_ayah_key = ayah_key` and lists every member in
  `ayah_keys` (comma-separated, no spaces).
- A row with empty text points at a row that has text; no cycles.
- The JSON twin maps each key to either `{"text": "...", "ayah_keys": [...]}`
  or a string naming the head row. Text is identical to SQLite.

The published artifact is this database, unchanged, inside gzip.

## 2. Manifest — `tafsir-data/manifest.json`

```json
{
  "schema_version": 1,
  "dataset_version": "1.0.0",
  "generated_at": "2026-12-10T…Z",
  "verse_numbering": "kufi-6236",
  "surah_count": 114,
  "ayah_count": 6236,
  "compression": "gzip",
  "books": [
    {
      "id": "ar-ibn-kathir",
      "name_ar": "تفسير ابن كثير",
      "name_en": "Tafsir Ibn Kathir (Arabic)",
      "author_ar": "…",
      "author_en": "…",
      "language": "ar",
      "direction": "rtl",
      "version": "1.0.0",
      "metadata_path": "ar-ibn-kathir/1.0.0/metadata.json",
      "download_url": "https://quran.abdulrahmanalsaeed.com/tafsir-data/ar-ibn-kathir/1.0.0/tafsir-699b186d6490.db.gz",
      "artifact": {
        "path": "ar-ibn-kathir/1.0.0/tafsir-699b186d6490.db.gz",
        "compression": "gzip",
        "download_url": "https://quran.abdulrahmanalsaeed.com/tafsir-data/ar-ibn-kathir/1.0.0/tafsir-699b186d6490.db.gz",
        "bytes": 5526105,
        "sha256": "…",
        "uncompressed_bytes": 27344896,
        "uncompressed_sha256": "…"
      },
      "coverage": {
        "surahs": 114,
        "ayahs": 6236,
        "text_entries": 1911,
        "reference_entries": 4325
      },
      "overrides": {
        "path": "ar-ibn-kathir/1.0.0/edits-5c1f0a9b7d2e.json",
        "sha256": "…",
        "count": 1
      },
      "order": 1,
      "enabled": true
    }
  ]
}
```

`schema_version` lets a new shape ship without breaking older clients: the app
refuses a manifest newer than it understands instead of guessing. `overrides`
is absent when the owner has no active edits.

The Python builder writes this file; the dashboard rewrites the same shape from
the database on every publish/unpublish/rebuild. The dashboard never writes a
book without a current published artifact, so the manifest cannot point at a
missing file.

## 3. `metadata.json` (per version)

Same book fields plus:

```json
{
  "dataset_version": "1.0.0",
  "database_schema_version": 1,
  "release_date": "2026-12-10",
  "source": "Quranic Universal Library (QUL)",
  "source_url": "https://qul.tarteel.ai/resources/tafsir",
  "resource_page": "https://qul.tarteel.ai/resources/tafsir/22",
  "source_resource_version": "1742144730",
  "source_resource_updated": "2025-03-16",
  "source_json_md5": "…",
  "licence": "QUL resource licence not yet confirmed; …",
  "edition_verified": false,
  "edition_note": "…",
  "translator_en": "",
  "artifact": { "…": "as in the manifest" }
}
```

## 4. `edits.json` → `edits-<sha12>.json` (owner overrides)

The file name carries the SHA-256 prefix of its own bytes. A new edit set is a
new file; an old URL is never rewritten.

```json
{
  "schema_version": 1,
  "book_id": "ar-ibn-kathir",
  "base_sha256": "<sha256 of the source database>",
  "edits": [
    {
      "ayah_key": "2:255",
      "text": "<p>…</p>",
      "note": "سبب التعديل",
      "base_text_sha256": "<sha256 of the original passage>",
      "updated_at": "2026-12-10T…Z"
    }
  ]
}
```

The client checks nothing cryptographically here (the file itself is covered by
its own digest in the manifest), but it only applies an edit to the ayah key it
names. `base_sha256` and `base_text_sha256` make a stale edit visible to a
future audit.

Publishing also writes the exact same bytes to the private
`.madar-admin/tafsir/builds/<id>/<version>/edits.json`. The website's read and
search use that private snapshot, and the app downloads the public hashed file,
so both serve the same published edits — a draft edit or revert is invisible
until the next publish. The published `metadata.json` is authoritative: the
private file is used only when its SHA-256 matches the digest recorded there;
otherwise the public hashed file is tried, and if neither matches the base text
is served. A failed publish restores this private snapshot (including removing
it when the previous release had none) together with the manifest and metadata.

## 5. First-party read responses

`GET /admin/?feed=tafsir&book=ar-ibn-kathir&ayah=2:255`

```json
{
  "book": "ar-ibn-kathir",
  "ayah": "2:255",
  "group": "2:255",
  "from": "2:255",
  "to": "2:255",
  "ayahs": ["2:255"],
  "text": "<div class=ar>…</div>",
  "edited": false,
  "version": "1.0.0",
  "language": "ar",
  "direction": "rtl",
  "name": { "ar": "…", "en": "…" },
  "author": { "ar": "…", "en": "…" },
  "source": "Quranic Universal Library (QUL)",
  "source_url": "https://…",
  "licence": "…"
}
```

`GET /admin/?feed=tafsir-search&book=…&q=…` returns
`{"book","term","total","hits":[{"ayah","from","to","ayahs","excerpt"}]}`.
Errors are `{"error": code, "message": text}` with 400/404/405/503.

## 6. Dashboard tables (SQLite, private)

```sql
tafsir_books(id PK, name_ar, name_en, author_ar, author_en, language,
  description_ar, description_en, source, source_url, licence, sort_order,
  enabled, created_at, updated_at)

tafsir_versions(id PK, book_id, version, status, source_db, source_db_sha256,
  source_db_bytes, source_json, source_json_sha256, source_json_bytes,
  artifact_sha256, artifact_bytes, uncompressed_sha256, uncompressed_bytes,
  coverage_surahs, coverage_ayahs, text_entries, reference_entries, problems,
  notes, created_at, created_by, reviewed_at, reviewed_by, published_at,
  UNIQUE(book_id, version))

tafsir_edits(id PK, book_id, ayah_key, original_text, text, note, created_at,
  created_by, reverted_at)

tafsir_events(id PK, at, user_id, action, book_id, version, detail)
```

`source_db` points inside `.madar-admin/tafsir/imports/`, never inside the web
root. `problems` is a JSON list of `[code, message, samples]`.
