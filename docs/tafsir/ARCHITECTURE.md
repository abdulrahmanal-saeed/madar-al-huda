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
- `tafsir-register-cli.php` — CLI-only registration of a prebuilt release tree
  (records the version, stores the database privately, builds `read.db`,
  publishes).
- `tafsir-admin-view.php` — the «إدارة التفاسير» section.
- `tafsir-public.php` — the read API used by the website.

Private storage lives in `.madar-admin/tafsir/` (outside the web root). A
published version is copied into `public_html/tafsir-data/` with an atomic
rename; the manifest is rewritten from the database, never hand-edited.

A release built with `python -m tool.tafsir build` is not published by copying
files: `php admin/tafsir-register-cli.php --release=<dir>` verifies every
artifact against the manifest, stores the database in the private area,
records the version in the dashboard database, creates the private `read.db`
and publishes the manifest. Without that record the read API returns nothing,
by design.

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

### Immutable artifacts

Published files are content-addressed:

```
tafsir-data/<id>/<version>/tafsir-<sha256[0:12]>.db.gz
tafsir-data/<id>/<version>/edits-<sha256[0:12]>.json
```

Publishing never overwrites a file that an existing URL serves. A new edit set
or a new database produces a new file name; the old file stays byte-identical
for devices or caches that still request it, and the manifest points at the
new one. If the same bytes are built again (the PHP gzip is deterministic) the
existing file is verified and reused. `tafsirInstallImmutable()` refuses to
replace a name with different bytes.

A per-installation lock (`tafsirStorage()/locks/publish.lock`, `flock`) makes
publish, unpublish and rebuild mutually exclusive: a second publisher gets
"another publish is running" instead of interleaving the manifest or the
artifact folder. A publish that fails while writing the manifest restores the
previous database rows (all of them), the manifest bytes, both metadata copies
and the private edits snapshot, so the record and the website never serve a
publication the manifest does not list.

### Owner edits

The uploaded database is immutable. An owner edit is a row in `tafsir_edits`
holding `original_text` and `text`; at publish the active edits are written to
`edits-<hash>.json` next to the artifact and snapshotted privately in
`builds/<id>/<version>/edits.json`, with their SHA-256 and the base database
hash. The website's read/search and the app's installed copy both use that
published snapshot; a draft edit or a draft revert is invisible until the next
publish. Reverting keeps both rows, so the history is never destroyed.

### Flutter (`apps/mobile/lib/features/tafsir`)

| Layer | File | Role |
|---|---|---|
| domain | `tafsir_models.dart` | Manifest/book/entry models; strict HTTPS and digest checks. |
| domain | `tafsir_text.dart` | Allow-list HTML → runs and blocks; script/style content dropped. |
| data | `tafsir_store.dart` | Paths, `index.json`, read-only SQLite access, search. |
| data | `tafsir_downloader.dart` | Resumable download, SHA-256, gunzip in an isolate, atomic install, free space. |
| data | `tafsir_repository.dart` | On the phone: installed SQLite only, never the network for text. On the web: the Madar API (no local database). Never an external provider. |
| application | `tafsir_providers.dart` | Manifest, installed list, preference, downloads, automatic sync, text size, last read. |
| presentation | `tafsir_auto_download.dart` | After launch, on Wi-Fi only: downloads every missing/updated book without user action. |
| presentation | `tafsir_reader.dart` | Book chips, compare, search, previous/next verse, size. |
| presentation | `tafsir_manager.dart` | Download manager + Download Center card. |
| presentation | `tafsir_search.dart` | Search sheet. |

Install layout on the device:

```
<app support>/tafsir/
  manifest.json                 last verified manifest (offline list)
  index.json                    installed versions (the commit point)
  index.lock                    cross-process index lock
  downloads/<id>-<v>.db.gz.part resumable partial
  installed/<id>/<v>-<db12>-<overrides12|none>/tafsir.db
  installed/<id>/<v>-<db12>-<overrides12|none>/edits.json (when published)
  installed/<id>/<v>-<db12>-<overrides12|none>/meta.json
```

`tafsir.db` is only opened after the compressed SHA-256, the decompressed
size/hash, and `PRAGMA integrity_check` all pass. Each release installs into its
own hash-named folder, so an update never overwrites the running copy. The
folder is renamed into place and `index.json` is written atomically (staging
file + rename) under a file lock; only after that commit is the old folder
pruned. If the index write fails, the new folder is deleted and the previous
index and copy stay readable. At start-up `recover()` rewrites the index without
rows whose files vanished and deletes unreferenced folders left by a killed
install, leaving dot-prefixed staging folders to the next install.

### Reading modes

The phone app reads tafsir **only** from the installed SQLite file. If a book
is not installed, the reader reports "not downloaded"; it never fetches text
from the server, so a reading session can never mix local and online content or
consume mobile data. The web build has no on-device database, so it is the only
reader that uses the Madar API (`?feed=tafsir` / `?feed=tafsir-search`).

### Automatic download

After launch, on the phone only, the app prepares all published books without
user action: it fetches the manifest, skips books already at the published
release identity, and downloads the rest one at a time. It runs only on Wi-Fi
(the moment Wi-Fi is lost the in-flight request is aborted and the partial file
kept), retries after the next Wi-Fi connection or app resume, and never starts
while the app is closed. A book the user deletes is remembered and is not
re-downloaded until they install it again; installing it manually clears that
mark. Progress and controls stay in the Download Center.

The engine re-reads `index.json` on every lookup (a few kilobytes) and keeps an
open handle only while the installed **release identity** matches: version,
database hash and overrides hash. An update, rollback, removal, reinstall or
edit-only publication therefore closes the old SQLite handle and drops the
verse cache before any read, even when the change did not come through the
app's own download flow. The download notifier also invalidates explicitly
before replacing or deleting the folder, which avoids a Windows file lock
during the atomic swap. The installed row stores both hashes, so a publisher
who keeps the version string but changes the database or the edits still shows
as an update. A declared overrides file is mandatory: if it cannot be fetched
and verified (status, SHA-256, base database, shape), the install fails and the
previous copy stays.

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

`supabase/functions/quran` no longer proxies tafsir to a provider: the
`/resources/tafsirs` call and `/tafsirs/<id>/by_ayah/...` are gone.

## Compatibility adapter for older builds

Builds that shipped before the local engine still ask the Quran function for
tafsir with the numeric ids 14, 15 and 169. They are kept working without an
external tafsir provider:

- `catalog` returns those three ids (Arabic/English names and language), so the
  old sheet lists them.
- `/quran/v1/tafsir?resource=…` fetches
  `${MADAR_TAFSIR_ORIGIN}/admin/?feed=tafsir&book=…&ayah=…` from Madar's own
  published data, converts the stored HTML to the plain text those builds
  display, and caches it for 60 seconds.
- `MADAR_TAFSIR_COMPAT=0` disables the adapter: the catalogue lists no tafsir
  and the route answers `404 tafsir_local_only`. `MADAR_TAFSIR_ORIGIN`
  overrides the origin (HTTPS only).

The new app ignores the numeric list and reads the manifest.

## Not done / open

- The QUL resource pages mark these three tafsirs «Licence not yet confirmed».
  The project owner approved use and redistribution; the licence record is in
  `DATA_SOURCES.md` and must stay visible until QUL or the publisher confirms
  terms.
- No data was uploaded to Hostinger from this machine (no SSH credentials in
  this session). See `DEPLOYMENT.md` for the exact steps.
- iOS has no free-space channel; the check is skipped there (Android uses
  `StatFs`). Downloads still verify size and hashes.
