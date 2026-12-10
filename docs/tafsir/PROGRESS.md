# Tafsir engine — progress

Branch: `feature/local-tafsir-engine`
Dataset version: `1.0.0`
Started: 2026-12-10

This file records what is actually done, with the command that proves it. A
step is only marked done when its output exists in this working tree.

## Status

| # | Step | State | Evidence |
|---|---|---|---|
| 1 | Repository and source review | done | `ARCHITECTURE.md`, `DATA_SOURCES.md` |
| 2 | Inspect the three QUL source pairs | done | `python -m tool.tafsir inspect` |
| 3 | Validate coverage, references, UTF-8 and HTML | done | `VALIDATION_REPORT.md` |
| 4 | Build release 1.0.0 (gzip, metadata, manifest) | done | `build/tafsir-release/`, `verify` clean |
| 5 | Pipeline tests | done | 16 Python tests pass |
| 6 | Admin: tafsir management section | done | `tafsir_test.php` passes |
| 7 | First-party read API for the website | done | `?feed=tafsir*`, tested in PHP |
| 8 | Flutter local engine + download manager | done | 42 Flutter tests pass |
| 9 | Reader UI (switch, compare, share, bookmarks) | done | `unified_reader_test.dart` |
| 10 | Remove the external tafsir API call | done | `handler_test.ts` (2 pass), no `tafsirs` call |
| 11 | Tests: PHP, Dart, web | done | `TEST_REPORT.md`; web and debug APK built |
| 12 | Deploy artifacts to Hostinger | **blocked** — no SSH key or owner credentials here | `DEPLOYMENT.md` gives the exact steps |
| 13 | Pull request | **blocked** — branch pushed; no `gh`/token here to open the PR | `FINAL_REPORT.md` has the URL and body |
| 14 | Compatibility adapter for older builds | done | Deno 4/4 (ids 14/15/169 from Madar) |
| 15 | Engine cache/version regression | done | Dart tests: update, rollback, delete, reinstall |
| 16 | Immutable published versions | done | hashed names; PHP + Python immutability tests |
| 17 | Atomic/concurrent publish + rollback | done | lock test + failed-manifest rollback test |
| 18 | Register prebuilt releases | done | `tafsir-register-cli.php` + PHP register tests |
| 19 | Full release identity (DB + overrides) | done | Dart identity/needs-update tests |
| 20 | Overrides path + strict failure | done | Downloader tests: final path, 500/404/hash/JSON/base failures |
| 21 | Rollback all rows + metadata; published edits snapshot | done | PHP rollback/snapshot/search tests |
| 22 | Deployment order | done | `DEPLOYMENT.md` rollout order |
| 23 | Failed publish restores the served edits snapshot | done | PHP: failed edit/removal keeps the published text in read + search; stale snapshot ignored |
| 24 | Atomic update install + recovery | done | Dart: failed index commit keeps the old copy, `recover()`, concurrent index updates |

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

## Release sizes

| Dataset | Uncompressed | Gzip | Ratio |
|---|---|---|---|
| `ar-ibn-kathir` | 26.1 MiB | 5.3 MiB | 20% |
| `ar-al-tabari` | 39.9 MiB | 8.2 MiB | 21% |
| `en-ibn-kathir` | 15.4 MiB | 3.7 MiB | 24% |

## Decisions

- The source files are never edited. Problems are reported, not "fixed".
- Passage text is stored once (QUL's own grouping); the app resolves
  `group_ayah_key` instead of duplicating text.
- Release ids are `ar-ibn-kathir`, `ar-al-tabari`, `en-ibn-kathir`; the
  English source file keeps its published misspelling `en-tafisr-…` on disk
  and is renamed only in the published artifact.
- The manifest carries the QUL resource version, its publication date and the
  JSON MD5 QUL lists, so a future source update can be detected.
- Owner edits never rewrite the database: they live in `edits.json` with the
  original text kept in the dashboard log.

## Open

- QUL marks all three resources «Licence not yet confirmed»; recorded verbatim
  in `DATA_SOURCES.md`. Owner approval is not a publisher confirmation.
- Android free space uses `StatFs`; iOS has no channel yet, so the check is
  skipped there (size and hashes still gate the install).
- The public data has not been uploaded: no credentials in this environment.
