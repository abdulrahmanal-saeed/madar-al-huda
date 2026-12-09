# Local tafsir engine — architecture

Status: implemented on `feature/local-tafsir-engine`; published data is not yet
uploaded to Hostinger from this environment (see `DEPLOYMENT.md`).

## Goal

Madar Al-Huda serves tafsir from its own storage. The app reads an installed
SQLite file on the phone; the website reads the same published data through a
first-party endpoint. No tafsir request reaches an external provider, and no
tafsir text is generated, summarised or reworded.

## Components

```
D:\...\تفسير\*.db, *.json            QUL source pairs (untouched)
        │
        │  tool/tafsir (Python)
        ▼
build/tafsir-release/
  public_html/tafsir-data/manifest.json
  public_html/tafsir-data/<id>/<version>/{tafsir.db.gz,metadata.json,edits.json?,.htaccess}
  private-import/<id>-<version>.json.gz          (never published)
        │
        │  dashboard upload (or an equivalent secure copy)
        ▼
.madar-admin/tafsir/        private: imports/, builds/<id>/<version>/read.db
        │
        │  Publish
        ▼
public_html/tafsir-data/    public: versioned artifacts + manifest
        │
        ├── app: GET manifest → download → SHA-256 → gunzip → atomic install
        └── web: GET ?feed=tafsir&book=&ayah= (same published version)
```

### Data pipeline (`tool/tafsir`)

| Command | Purpose |
|---|---|
| `python -m tool.tafsir inspect` | Sizes, hashes, row counts, passage counts. |
| `python -m tool.tafsir validate` | Every check, written to `docs/tafsir/VALIDATION_REPORT.md`. |
| `python -m tool.tafsir build` | Deterministic gzip, metadata, manifest, private JSON. |
| `python -m tool.tafsir verify` | Re-reads the tree: sizes, hashes, roundtrip, SQLite integrity. |

The registry in `tool/tafsir/datasets.py` is the only place a dataset is
described. Adding a fourth tafsir is a registry entry plus a `build` run; no
application code changes (see `IMPORT_GUIDE.md`).

### Dashboard (`hosting/admin/tafsir-*.php`)

- `tafsir-model.php` — schema, validation, import, artifact build, publish,
  manifest, first-party read, search, owner edits, HTML sanitiser.
- `tafsir-admin.php` — actions: save book, upload, bulk ZIP import, review,
  publish, unpublish, delete, rebuild, edit, revert, export.
- `tafsir-admin-view.php` — the «إدارة التفاسير» section.
- `tafsir-public.php` — the read API used by the website.

Private storage lives in `.madar-admin/tafsir/` (outside the web root). A
published version is copied into `public_html/tafsir-data/` with an atomic
rename; the manifest is rewritten from the database, never hand-edited.

### Versions and states

```
draft ──review──▶ review ──publish──▶ published ──unpublish──▶ archived
  ▲                  │                                          │
  └──back_to_draft───┘                     publish again ◀────────┘
```

- One published version per book. Publishing another archives the previous one
  (it stays on disk and can be published again = rollback).
- `published_at` is strictly increasing, so a rollback is unambiguous even
  within the same second.
- A draft cannot be published; a review or archived version can.
- Blocking validation problems (integrity, schema, coverage, duplicates,
  unresolved references) stop the publish. Warnings (unsafe HTML, odd language
  attributes) are shown and kept in the record.

### Owner edits

The uploaded database is immutable. An owner edit is a row in `tafsir_edits`
holding `original_text` and `text`; at publish the active edits are written to
`edits.json` next to the artifact, with their SHA-256 and the base database
hash. The app applies them when reading the passage head. Reverting keeps both
rows, so the history is never destroyed.

### Flutter (`apps/mobile/lib/features/tafsir`)

| Layer | File | Role |
|---|---|---|
| domain | `tafsir_models.dart` | Manifest/book/entry models; strict HTTPS and digest checks. |
| domain | `tafsir_text.dart` | Allow-list HTML → runs and blocks; script/style content dropped. |
| data | `tafsir_store.dart` | Paths, `index.json`, read-only SQLite access, search. |
| data | `tafsir_downloader.dart` | Resumable download, SHA-256, gunzip in an isolate, atomic install, free space. |
| data | `tafsir_repository.dart` | Installed copy first, Madar API second; never an external provider. |
| application | `tafsir_providers.dart` | Manifest, installed list, preference, downloads, text size, last read. |
| presentation | `tafsir_reader.dart` | Book chips, compare, search, previous/next verse, size. |
| presentation | `tafsir_manager.dart` | Download manager + Download Center card. |
| presentation | `tafsir_search.dart` | Search sheet. |

Install layout on the device:

```
<app support>/tafsir/
  manifest.json                 last verified manifest (offline list)
  index.json                    installed versions
  downloads/<id>-<v>.db.gz.part resumable partial
  installed/<id>/<v>/tafsir.db
  installed/<id>/<v>/edits.json (when published)
  installed/<id>/<v>/meta.json
```

`tafsir.db` is only opened after the compressed SHA-256, the decompressed
size/hash, and `PRAGMA integrity_check` all pass. The update path renames the
new folder into place and only then deletes the old one; on any failure the
previous folder is untouched.

### Website

The website is the Flutter web build, which cannot read SQLite locally. The
same reader widget uses `RemoteTafsirEngine` against:

```
/admin/?feed=tafsir&book=<id>&ayah=<surah>:<ayah>
/admin/?feed=tafsir-search&book=<id>&q=<term>
/admin/?feed=tafsir-manifest
```

Those endpoints only answer for a published, enabled book, apply the same
owner edits, and never expose import files, the private storage or dashboard
actions. Responses carry an ETag and a short cache lifetime; artifacts carry a
one-year immutable cache and are served as `application/gzip` without a
`Content-Encoding` (so Apache does not double-compress them).

## Trust boundaries

- The manifest is the only source of download URLs; each must be HTTPS, with a
  positive size and a 64-hex digest.
- The app never trusts the download: size and hashes are checked before a file
  is opened.
- Rendered text passes through the allow-list parser on the client and the
  sanitiser on the dashboard; no stored HTML is executed.
- Admin actions require the existing session, CSRF token and role matrix
  (`tafsir_publish`, `tafsir_upload`, … in `governance.php`).
- The public API validates book ids and ayah keys and caps search work.

## What was removed

`supabase/functions/quran` no longer proxies tafsir: `QF_TAFSIR_IDS`, the
`/resources/tafsirs` call and `/tafsirs/<id>/by_ayah/...` are gone, and
`/quran/v1/tafsir` answers `404 tafsir_local_only`. The catalogue keeps an
empty `tafsirs` list so builds already in the field still parse the response,
and `availability.tafsir` is `"local"`. Recitations, chapters and the mushaf
page are unchanged.

## Not done / open

- The QUL resource pages mark these three tafsirs «Licence not yet confirmed».
  The project owner approved use and redistribution; the licence record is in
  `DATA_SOURCES.md` and must stay visible until QUL or the publisher confirms
  terms.
- No data was uploaded to Hostinger from this machine (no SSH credentials in
  this session). See `DEPLOYMENT.md` for the exact steps.
- iOS has no free-space channel; the check is skipped there (Android uses
  `StatFs`). Downloads still verify size and hashes.
