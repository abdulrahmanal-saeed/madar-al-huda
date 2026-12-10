# Changelog — tafsir

## 1.2.0 — offline-only reading on the phone (PR #269 follow-up)

- **No online tafsir on the phone.** An uninstalled book is a hard "not
  downloaded" state; the reader and search never call the server for text.
  Only the web build, which has no local database, keeps the API reader.
- **The three books download by themselves after launch**, on Wi-Fi only and
  without the user opening the download screen. Losing Wi-Fi aborts the request
  in flight and keeps the partial file; the next Wi-Fi connection or app resume
  resumes it. Progress and manual controls remain in the Download Center.
- **A deleted book stays deleted**: removal is remembered and the automatic
  sync skips it until the user installs it again.
- The automatic sync is enabled for managed phone releases, like the hadith
  package sync.

## 1.1.2 — third review fixes (PR #269)

- **A failed publish restores the private edits snapshot too**, not only the
  version rows, manifest and metadata. The published `metadata.json` is the
  source of truth: the private `edits.json` is used only when its SHA-256
  matches the digest recorded there, otherwise the public hashed file, otherwise
  the unedited base text. A failed edit or a failed edit removal therefore keeps
  serving the previously published text in both read and search, and a stale
  snapshot left after a published removal is ignored.
- **Installing an update is atomic end to end**: the new release lands in its
  own hash-named folder, the previous folder is only pruned after `index.json`
  is written, and a failed index write deletes the new folder and keeps the old
  copy readable. `recover()` runs at start-up and drops index rows whose files
  vanished plus unreferenced directories left by a killed install; index writes
  are serialised in process and guarded by a file lock across processes.
- **Registration follows the generated release format**: the Python builder
  writes the book id but no `version` in `metadata.json`, and the CLI no longer
  refuses it (a version, when present, must still match). Public release
  folders are created `0755` explicitly, because Hostinger's CLI umask is `077`
  and previously produced folders Apache could not traverse; `/tafsir-data` is
  a server-managed path in the root `.htaccess`, so a missing artifact is a
  real `404` instead of the app shell.

## 1.1.1 — second review fixes (PR #269)

- **Release identity** is the database hash plus the overrides hash. The app
  persists both (`sha256`, `overridesSha256`), compares the full identity for
  updates, and ties the open SQLite handle and verse cache to it, so an
  edit-only publication or a reverted edit is visible without a version bump.
- **Overrides path** is stored as the final installed path, not the staging
  path, and the installed `meta.json` points at the final file.
- **Overrides are mandatory when declared**: HTTP errors, missing digest,
  SHA-256 mismatch, invalid JSON, a different base database or an invalid edit
  block the install and keep the previous version. No silent fallback.
- **Publish rollback restores every affected row** (the archived previous
  version included), the served manifest bytes and both metadata copies.
- **Published edits snapshot**: `tafsirRead` and `tafsirSearch` read
  `builds/<id>/<version>/edits.json`, not the live draft table. Draft edits and
  draft reverts are not public until published.
- **Deployment order** documented and enforced operationally: dashboard, data,
  data verification, edge function, app.

## 1.1.0 — review fixes (PR #269)

- **Compatibility adapter**: older app builds keep working from Madar's own
  published data through the Quran function (ids 14/15/169), with
  `MADAR_TAFSIR_COMPAT=0` to retire it. No external tafsir provider.
- **Engine cache correctness**: `LocalTafsirEngine` re-reads the installed row
  on every lookup and keys both the open handle and the verse cache by version
  and content hash. Update, rollback, removal and reinstall close the old
  SQLite handle and drop cached verses. The download notifier invalidates
  before replacing the folder.
- **Immutable releases**: artifact and overrides file names include the
  content hash (`tafsir-<sha12>.db.gz`, `edits-<sha12>.json`). Publishing never
  overwrites a served file; a same-version dataset or edit change gets a new
  URL, and the installed row stores `sha256` so the app still sees the update.
- **Safe publishing**: an exclusive `flock` serialises publish/unpublish/
  rebuild; a failed manifest write restores the previous version row; files
  are installed through temp+rename and an identical-name check.
- **Registering prebuilt trees**: `admin/tafsir-register-cli.php` verifies a
  `tool/tafsir build` tree, records it in the database, creates the private
  `read.db` and publishes. Copying into `public_html` is no longer a supported
  deployment path.
- **Tests**: PHP regression tests for immutability, lock, rollback, register
  and the read contract; Dart tests for cache invalidation, rollback and
  same-version updates; Deno tests for the compatibility adapter.

## 1.0.0 — 2026-12-10

First local tafsir release. Three books, served by Madar, read on the device.

### Added

- **Data pipeline** (`tool/tafsir`): `inspect`, `validate`, `build`, `verify`.
  Deterministic gzip, SHA-256 for compressed and uncompressed bytes, private
  JSON import copies, generated validation report.
- **Release tree** `tafsir-data/` with `manifest.json`, per-book `metadata.json`
  and gzipped SQLite artifacts; `private-import/` stays out of the web root.
- **Datasets**: `ar-ibn-kathir`, `ar-al-tabari`, `en-ibn-kathir` — 6,236 ayahs,
  114 surahs each, every shared passage resolved.
- **Dashboard section** «إدارة التفاسير — Tafsir Management»: catalog, upload
  (`.db`, `.json`, `.db.gz`, `.zip`), bulk ZIP import, automatic
  coverage/HTML validation, preview, draft → review → published,
  enable/disable, ordering, versions, rollback by republishing, export,
  rebuild, and per-verse editing with the original text and a revert log.
- **First-party read API**: `?feed=tafsir-manifest`, `?feed=tafsir`,
  `?feed=tafsir-search`, public and versioned, with ETag and safe HTML.
- **Flutter local engine**: manifest, installed store, read-only SQLite access,
  shared-passage resolution, offline-first repository with the Madar API as the
  web/transition fallback.
- **Download manager**: resume, pause, cancel, retry, update, delete, progress,
  Wi-Fi-only preference, free-space check (Android `StatFs`), SHA-256 and
  integrity checks, isolate decompression, atomic install that keeps the
  previous version on failure.
- **Reader**: book switching, comparison of two books, passage range label,
  font size, copy, share with surah/ayah/source, search, previous/next verse,
  last-read memory, bookmarks through the existing Quran bookmarks.
- **Tests**: 16 Python, the PHP `tafsir_test.php` suite, 42 Flutter tests
  (models, text sanitiser, engine, downloader, preference), Deno handler tests.
- **Docs**: `docs/tafsir/*`.

### Changed

- `supabase/functions/quran`: tafsir removed from the upstream proxy. The
  catalogue returns `tafsirs: []` and `availability.tafsir: "local"`;
  `/quran/v1/tafsir` answers `404 tafsir_local_only`. Quran chapters, mushaf
  pages and recitations are unchanged.
- `QuranApi.tafsir()` removed from the app; the tafsir sheet now uses the local
  engine.
- The Mushaf «tafsir unavailable» banner no longer depends on the external
  tafsir catalogue.
- `readerPreliveCoverage` now speaks about recitation only, since tafsir is
  local.

### Compatibility

- Existing preferences, bookmarks and reading positions are untouched. The
  preferred tafsir is a new key (`tafsir.preferred.v1`); with no saved choice,
  the reader opens the first book in the interface language (English → English
  Ibn Kathir), as before.
- Older app builds that still call the external tafsir route will get a 404 for
  tafsir only; recitation, chapters and the mushaf keep working. They need an
  APK update for the new tafsir.

### Known limitations

- QUL marks all three resources «Licence not yet confirmed»; the owner approval
  and the open question are recorded in `DATA_SOURCES.md`.
- The English file's `lang` attributes are inconsistent with its text; kept
  as published, direction comes from the dataset language.
- iOS has no free-space channel yet.
- Public artifacts were not uploaded to Hostinger from this environment.
