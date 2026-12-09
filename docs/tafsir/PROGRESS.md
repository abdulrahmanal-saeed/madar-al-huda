# Tafsir engine — progress

Branch: `feature/local-tafsir-engine`
Dataset version: `1.0.0`
Started: 2026-12-10

This file records what is actually done, with the command that proves it. A
step is only marked done when its output exists in this working tree.

## Status

| # | Step | State | Evidence |
|---|---|---|---|
| 1 | Repository and source review | done | `docs/tafsir/ARCHITECTURE.md`, `DATA_SOURCES.md` |
| 2 | Inspect the three QUL source pairs | done | `python -m tool.tafsir inspect` |
| 3 | Validate coverage, references, UTF-8 and HTML | done | `docs/tafsir/VALIDATION_REPORT.md` |
| 4 | Build release 1.0.0 (gzip, metadata, manifest) | done | `python -m tool.tafsir build`, `build/tafsir-release/` |
| 5 | Pipeline tests | done | `python -m unittest tool.tafsir.test_tafsir` (15 pass) |
| 6 | Admin: tafsir management section | in progress | `hosting/admin/tafsir-*.php` |
| 7 | First-party read API for the website | todo | `?feed=tafsir*` |
| 8 | Flutter local engine + download manager | todo | `apps/mobile/lib/features/tafsir/**` |
| 9 | Reader UI (switch, compare, share, bookmarks) | todo | `mushaf_screen.dart` |
| 10 | Remove the external tafsir API call | todo | `supabase/functions/quran`, `quran_services.dart` |
| 11 | Tests: PHP, Dart, web | todo | see `TEST_REPORT.md` |
| 12 | Deploy artifacts to Hostinger | blocked (no SSH access in this environment) | `DEPLOYMENT.md` |
| 13 | Pull request | todo | — |

## Source facts (verified)

| Dataset | Rows | Passage texts | Shared ayahs | DB bytes | DB sha256 (first 16) |
|---|---|---|---|---|---|
| `ar-ibn-kathir` | 6,236 | 1,911 | 4,325 | 27,344,896 | `af6e8c6985f9e5de` |
| `ar-al-tabari` | 6,236 | 3,636 | 2,600 | 41,869,312 | `070168ba07a121d2` |
| `en-ibn-kathir` | 6,236 | 1,902 | 4,334 | 16,125,952 | `fc1ea60d053d842d` |

All three pass `PRAGMA integrity_check`, cover 114 surahs and 6,236 ayahs,
resolve every shared passage, and match their JSON twins character for
character. The English file is an abridged English rendering that usually
opens each entry with the verse translation; it is not a translation of the
Arabic file.

## Decisions

- The source files are never edited. Problems are reported, not "fixed".
- Passage text is stored once (QUL's own grouping); the app resolves
  `group_ayah_key` instead of duplicating text.
- Release ids are `ar-ibn-kathir`, `ar-al-tabari`, `en-ibn-kathir`; the
  English source file keeps its published misspelling `en-tafisr-…` on disk
  and is renamed only in the published artifact.
- The manifest carries the QUL resource version, its publication date and the
  JSON MD5 QUL lists, so a future source update can be detected.
