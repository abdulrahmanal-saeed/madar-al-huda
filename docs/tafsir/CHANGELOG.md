# Changelog — tafsir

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
