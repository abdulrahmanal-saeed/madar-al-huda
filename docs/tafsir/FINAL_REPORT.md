# Final report — local tafsir engine 1.0.0

Branch: `feature/local-tafsir-engine` (pushed; commits on top of `origin/main`)
Pull request: **not opened from this environment** — no `gh` CLI and no GitHub
token are available. GitHub prints the create URL after the push:
<https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/new/feature/local-tafsir-engine>

Suggested title: `Local tafsir engine: QUL pipeline, dashboard, first-party API, offline reader`

Note: `origin/main` already contains the first branch commit (`3d57cf9`,
the Python pipeline and its reports) because a concurrent
`feat/relationships-bulk-publish` merge (`d43291c`) took it as a base. The
remaining commits are only on the branch. Review the whole branch before
merging.

## Review blockers from PR #269

| # | Blocker | Resolution | Regression evidence |
|---|---|---|---|
| 1 | Old builds lose tafsir when the endpoint is removed | Compatibility adapter in the Quran function serves ids 14/15/169 from Madar's published data (`MADAR_TAFSIR_COMPAT`, `MADAR_TAFSIR_ORIGIN`); no external tafsir provider | Deno 4/4: catalogue list, proxied verse, unknown id, disabled mode |
| 2 | `LocalTafsirEngine.entry()` reads cache before the installed version | Index re-read per lookup; open handle + verse cache keyed by version **and** sha; invalidate on install/remove/rollback; provider recreated on content bump | Dart: update visible, rollback visible, delete empties, reinstall fresh |
| 3 | Published artifacts overwritten under immutable cache headers | Content-addressed names (`tafsir-<sha12>.db.gz`, `edits-<sha12>.json`); refuse different bytes under a name; same-version new data = new URL; installed row stores sha | Python (reproducible name, verify), PHP (old artifact bytes unchanged after republish; new edits file) |
| 4 | Publish not atomic under concurrency | Exclusive `flock` around publish/unpublish/rebuild; temp+rename; identical-name check; failed manifest write restores the version row | PHP: concurrent publish refused; failed manifest write leaves status `review`, retry publishes |
| 5 | Prebuilt deployment only copied files | `tafsir-register-cli.php` verifies the release, records it, creates `read.db`, publishes; docs no longer allow a bare copy | PHP: register a built tree, read it through the API, tampered artifact refused |
| 6 | Web/site/dashboard data compatibility unverified | Contract tests on both sides: manifest fields the app parses, read-response keys the app parses | Python 18, PHP suite |
| 7 | Regression tests + Linux CI | Suites listed in §4 | Linux CI run 48490717552 green on `da8a7dd` (all five jobs) |

## Second review (comment 7578510273)

| # | Finding | Resolution | Evidence |
|---|---|---|---|
| 1 | Manager/cache compared version + DB hash only | Release identity = artifact hash + overrides hash; persisted, compared, and used for the open handle and verse cache | Dart identity/update/edit-only/removal tests |
| 2 | Overrides path persisted from staging | Final `installed/<version>/edits.json` stored in index and `meta.json`; post-install read test | Dart overrides install test |
| 3 | Overrides failures swallowed | Declared file is mandatory and verified (HTTP status, digest, base SHA, JSON shape); failure aborts and keeps the previous copy | Dart 500/404/bad-hash/bad-JSON/bad-base tests |
| 4 | Rollback restored only the target row; read used live edits | Snapshot/restore every row of the book, the manifest bytes and metadata; publish snapshots `edits.json`, read/search use it; drafts stay invisible | PHP v1→v2 failure, same-version failure, draft/published edit tests |
| 5 | Deployment order | Documented order: dashboard → data → feed verification → edge function → app; old service stays until data is verified | `DEPLOYMENT.md` |

## Third review (comment 7580712755)

| # | Finding | Resolution | Evidence |
|---|---|---|---|
| 1 | A failed publish restored the rows, manifest and metadata but not the private `edits.json` of the previously published version | The private snapshot is snapshotted and restored with the rest; the published `metadata.json` digest is authoritative, so a mismatched or stale snapshot is ignored | PHP: published edit A → failed publish of B keeps A in read and search; failed removal keeps A; stale snapshot after a published removal is ignored |
| 2 | The install deleted the previous version before `index.json` was committed | Each release installs into its own hash-named folder; the old folder is pruned only after the index commit; a failed commit deletes the new folder and keeps the old copy; `recover()` cleans up after a killed install; index writes are serialised in process and file-locked | Dart: failed commit keeps the old readable copy and discards the new folder, retry succeeds; `recover()` removes orphans/dead rows; concurrent updates keep both books |

## 1. Files

### Created

| Area | Files |
|---|---|
| Pipeline | `tool/tafsir/__init__.py`, `__main__.py`, `datasets.py`, `sources.py`, `validate.py`, `release.py`, `test_tafsir.py` |
| Dashboard | `hosting/admin/tafsir-model.php`, `tafsir-admin.php`, `tafsir-admin-view.php`, `tafsir-public.php` |
| Backend test | `hosting/tests/tafsir_test.php` |
| Register CLI | `hosting/admin/tafsir-register-cli.php` |
| Flutter | `apps/mobile/lib/features/tafsir/domain/tafsir_models.dart`, `domain/tafsir_text.dart`, `data/tafsir_store.dart`, `data/tafsir_downloader.dart`, `data/tafsir_repository.dart`, `application/tafsir_providers.dart`, `presentation/tafsir_view.dart`, `presentation/tafsir_reader.dart`, `presentation/tafsir_manager.dart`, `presentation/tafsir_search.dart` |
| Flutter tests | `apps/mobile/test/features/tafsir/{fixtures,tafsir_models,tafsir_text,tafsir_engine,tafsir_downloader,tafsir_preference}_test.dart` |
| Docs | `docs/tafsir/{ARCHITECTURE,DATA_SOURCES,DATA_SCHEMA,IMPORT_GUIDE,DEPLOYMENT,VALIDATION_REPORT,TEST_REPORT,CHANGELOG,PROGRESS,FINAL_REPORT}.md` |

### Modified

`.github/workflows/mobile-ci.yml`, `.github/workflows/hostinger-admin-deploy.yml`,
`AI_BRIDGE/TASKS.md`, `docs/ARCHITECTURE.md`, `docs/CONTENT_SOURCES.md`,
`hosting/admin/index.php`, `hosting/admin/governance.php`,
`supabase/functions/quran/handler.ts`, `supabase/functions/quran/handler_test.ts`,
`apps/mobile/lib/main.dart`, `apps/mobile/lib/features/quran/data/quran_services.dart`,
`apps/mobile/lib/features/quran/presentation/mushaf_screen.dart`,
`apps/mobile/lib/features/downloads/presentation/download_center_screen.dart`,
`apps/mobile/lib/core/localization/arb/app_{ar,en}.arb` (+ generated),
`apps/mobile/android/.../MainActivity.kt`,
`apps/mobile/test/features/quran/unified_reader_test.dart`.

### Deleted

`apps/mobile/test/features/quran/tafsir_language_test.dart` (tested the removed
external-catalogue behaviour; replaced by `tafsir_preference_test.dart`).

## 2. Source validation (all three)

| Dataset | Rows | Passage texts | Shared ayahs | Integrity | JSON = SQLite | Coverage |
|---|---|---|---|---|---|---|
| `ar-ibn-kathir` | 6,236 | 1,911 | 4,325 | ok | yes | 114 / 6,236 |
| `ar-al-tabari` | 6,236 | 3,636 | 2,600 | ok | yes | 114 / 6,236 |
| `en-ibn-kathir` | 6,236 | 1,902 | 4,334 | ok | yes | 114 / 6,236 |

- No missing, duplicated or malformed keys; every shared passage resolves; no
  cycles; no empty text without a valid head.
- UTF-8 clean, no control characters, no U+FFFD, no bidi overrides.
- HTML: only `div`, `p`, `span`, `h2`, `h3` (+ `class`/`lang`); no script,
  frame, image, form, event handler or unsafe URL.
- One warning: the English file's `lang` attributes (62,022 nodes, 83 values)
  are inconsistent with its Latin text. Kept as published; direction comes from
  the dataset language.
- Full detail: `docs/tafsir/VALIDATION_REPORT.md`.

## 3. Sizes

| Dataset | Before (SQLite) | After (gzip) | Ratio |
|---|---|---|---|
| `ar-ibn-kathir` | 27,344,896 B (26.1 MiB) | 5,524,221 B (5.3 MiB) | 20.2% |
| `ar-al-tabari` | 41,869,312 B (39.9 MiB) | 8,583,189 B (8.2 MiB) | 20.5% |
| `en-ibn-kathir` | 16,125,952 B (15.4 MiB) | 3,837,724 B (3.7 MiB) | 23.8% |

Public payload: ~17.3 MiB + manifest. Private copies (raw + read.db) ~170 MiB
on the server. Private JSON imports are gzipped beside them and never public.

## 4. Tests

| Suite | Result |
|---|---|
| `python -m unittest tool.tafsir.test_tafsir` | **18 passed** |
| `php hosting/tests/tafsir_test.php` | **passed** |
| Whole CI PHP list (94 commands) | 83–84 passed; the 10–11 Windows-dependent failures also fail on `origin/main` |
| `flutter analyze --fatal-infos` | **No issues found** |
| `flutter test` (whole app) | **900 passed, 8 failed**; all 8 are the pre-existing Windows teardown failure in `academy_user_store_test.dart`, reproduced on `origin/main` |
| Tafsir Flutter tests | **66 passed** |
| `deno test` (Quran function) | **4 passed** |
| Linux CI on `400c4e9` | all 5 jobs success (Secrets & policy, Quran Edge Function, Format/analyze/test, Android debug build, verify) — run 48513405957 |
| `flutter build web --release` | **built** |
| `flutter build apk --debug` | **built** (464 s; Kotlin channel compiles) |
| `python -m tool.tafsir verify` | manifest, sizes, SHA-256, gzip roundtrip, integrity all match |

Details and commands: `docs/tafsir/TEST_REPORT.md`.

## 5. Hostinger

**Live.** The ten-review head was merged to `main` (PR #269) and the admin
and web-app deploy workflows succeeded. The three QUL datasets were uploaded
to the private home directory and registered with
`admin/tafsir-register-cli.php` (3 books, 0 failed). Verified live:
`?feed=tafsir-manifest` lists the three books; `?feed=tafsir` returns text
for each; search returns results; every artifact returns `206` with
`Content-Type: application/gzip`, no `Content-Encoding`, and a SHA-256 that
matches the manifest; `/tafsir-data/imports/...` is `404`; `tafsir-model.php`
is `403`.

Two deployment defects were found and fixed on the way: the register CLI
rejected the generated metadata format, and Hostinger's `077` umask made the
public folders unreadable. Both have regression coverage and are deployed.

Still not automated here: the Supabase edge function adapter (needs a
Supabase access token) and the Play Store AAB (needs the Play signing keys
and a version code). The dev APK is published as `v0.1.0-dev.244`.

The release tree stays at `build/tafsir-release/public_html/tafsir-data/`;
publishing later is the dashboard path or the SSH registration command in
`docs/tafsir/DEPLOYMENT.md`.

## 6. Dashboard, website and app

- **Dashboard:** new section «إدارة التفاسير», seeded with the three ids. It
  supports upload, inspection, preview, bulk ZIP import, draft/review/publish,
  enable/disable, ordering, versions, rollback, rebuild, export, per-verse edit
  with original text and revert, and search. Publishing is serialised by a
  lock, writes content-addressed files and restores the previous row if the
  manifest cannot be written. A prebuilt release is registered with
  `admin/tafsir-register-cli.php` (database row + private `read.db`), not
  copied. Actions go through the existing session, CSRF, role matrix and audit
  log.
- **Website:** the Flutter web build reads `?feed=tafsir-manifest`,
  `?feed=tafsir` and `?feed=tafsir-search` from the same host; no full database
  is downloaded to the browser. The overrides file is taken from the manifest
  path, never guessed. Contract tests cover both sides.
- **App:** offline engine, download manager, comparison, search, copy, share
  with source, bookmarks, last position, text size, Wi-Fi-only downloads,
  free-space check on Android, atomic updates. No tafsir database is bundled in
  the APK.

## 7. External tafsir API

Removed as a provider dependency. `supabase/functions/quran` no longer calls
Quran Foundation for tafsir; it serves older builds from Madar's own published
data through a compatibility adapter (ids 14/15/169 → `ar-ibn-kathir`,
`ar-al-tabari`, `en-ibn-kathir`), caching for 60 s and converting the stored
HTML to the plain text those builds display. `MADAR_TAFSIR_COMPAT=0` retires
the adapter. The new app reads the manifest directly. Chapters, recitations and
mushaf pages are untouched, and `QuranApi.tafsir()` is gone from the app.

On the **phone**, tafsir is now offline-only: an uninstalled book is a hard
"not downloaded" state, and the reader/search never call the server for text.
After launch the app downloads all three books by itself on Wi-Fi, resuming
after a dropped connection or the next launch, and remembers a deleted book so
it is not restored behind the user's back. The **web** build, which cannot keep
a SQLite database, remains the only online reader (manifest and verses from the
same published data).

## 8. Remaining issues

1. **Licence:** QUL marks all three resources «Licence not yet confirmed». The
   owner approved use and redistribution; the publisher/QUL confirmation is
   still open. Recorded in `DATA_SOURCES.md`, each `metadata.json` and
   `docs/CONTENT_SOURCES.md`.
2. **Edge function adapter** is not deployed: this machine has no Supabase
   access token. The live function keeps serving as before; new builds do not
   need it.
3. **Play Store AAB** was not built: it needs the Play signing keys and a
   version code. The dev channel is published (`v0.1.0-dev.245` at the time of
   writing).
4. **Manual device QA** not performed: install, pause across process death,
   Wi-Fi-only prompt, free-space refusal, TalkBack order.
5. **iOS free-space** check is absent (Android only).
6. The English file's `lang` attributes are wrong in the source; kept as-is.
7. Older app builds lose tafsir until updated (other Quran features unaffected).
8. Search over the largest book takes ~0.3 s on the server for a very common
   word; acceptable now, an FTS index is the next step if it grows.

## 9. Merge, deploy and APK

Strict order; keep the current Quran function and app in service until the
data is verified.

1. PR #269 is open as a draft; wait for Linux CI on the review-fix head
   (analyze, full tests, web build, PHP list, Android debug, Deno).
2. Merge to `main`. The admin workflow deploys `hosting/admin/**` over SSH
   (pinned host key) and runs `tafsir_test.php` before touching the server.
3. Publish the data from the dashboard (three books) or register the prebuilt
   tree over SSH with `admin/tafsir-register-cli.php`; do not copy files into
   `public_html` without registering them.
4. Verify all three books: `manifest.json`, artifact bytes/hash, `206` range
   response, `application/gzip` without `Content-Encoding`, and
   `?feed=tafsir` + `?feed=tafsir-search` for each book (including an edited
   verse when overrides exist).
5. Only now deploy the new Quran edge function (compatibility adapter) for
   older builds. Until this point the previous function stays untouched.
6. Release the app after Linux CI and store checks pass; the tafsir data is
   downloaded on first use, so the APK size is unchanged.
7. Bump the app version, publish the dev APK, then the store build once the
   licence question in §8.1 is settled and the QUL/publisher right to
   redistribute is confirmed.
