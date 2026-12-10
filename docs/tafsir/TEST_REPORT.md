# Test report

Environment: Windows 11, PHP 8.2.12, Python 3.14.0, Flutter 3.50.0 / Dart 3.14.0
(the project's pinned toolchain, fetched for this run), Node 24 with
`deno@2.9.6` through npx. SQLite for the Dart host tests: the official
`sqlite3.dll` 3.55.0 placed on `PATH` for the test process only.

Every command below was run in this working tree. Nothing is claimed that was
not executed.

## 0. Review round for PR #269

The review blockers were fixed and covered by regression tests (details in
§1–§4 and `FINAL_REPORT.md`). Linux CI for the review-fix head (`da8a7dd`) is
green: all five jobs succeeded — **Secrets & policy**, **Quran Edge Function**,
**Format, analyze & test** (format, analyze, 884 tests, web build, the signed
flag run), **Android debug build**, **verify** (run
<https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/48490717552>).
The previous head (`527525a`) was also green (run 48483261809).

A second independent review (comment 7578510273) found four more cases; they
are fixed and covered:

| Case | Fix | Regression test |
|---|---|---|
| Edit-only publication not detected | Release identity = DB hash + overrides hash, stored and compared; open handle/cache keyed by it | Dart: identity, needs-update, edit-only visible, removal visible |
| Overrides path pointed at staging | Persist `installed/<version>/edits.json`; `meta.json` points there | Dart: post-install file exists and the reader shows the edited text |
| Overrides failures swallowed | Download requires and verifies the declared file (status, digest, base, shape); failure aborts the install | Dart: 500/404/wrong SHA/invalid JSON/wrong base each keep the old copy |
| Publish rollback restored only one row | Snapshot every version row, manifest bytes and both metadata copies; restore all on failure | PHP: v1 published → v2 failure restores v1 + manifest; same-version failure too |
| Read/search used live draft edits | Publish snapshots `edits.json` privately; read and search use that snapshot | PHP: draft edit/revert invisible; published edit visible to read/search |

Linux CI for the second-review head (`ec59067`) is green: all five jobs
succeeded (run
<https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/48500431237>).

A third independent review (comment 7580712755) found two more cases; they are
fixed and covered:

| Case | Fix | Regression test |
|---|---|---|
| Failed publish left the new private `edits.json` in place | The private snapshot is part of the rollback; the published metadata digest is authoritative, and a mismatched or stale snapshot is ignored | PHP: published edit A → failed publish of edit B keeps A in read and search; failed removal keeps A; a stale snapshot after a published removal is ignored |
| Update deleted the old copy before `index.json` was written | Releases install into their own hash-named folder; the old folder is pruned only after the index commit; a failed commit deletes the new folder and keeps the old copy; `recover()` cleans up after a killed install; index writes are serialised and file-locked | Dart: failed index commit keeps the old readable copy and discards the new folder, retry succeeds; `recover()` removes orphans and dead rows; concurrent index updates keep both books |

Linux CI for the third-review head (`400c4e9`) is green: all five jobs succeeded
(run
<https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/48513405957>).

### Offline-only reading on the phone

After the live rollout the owner asked that tafsir never be read online in the
app and that the three books download by themselves on Wi-Fi after launch.
Implemented and covered:

| Case | Behaviour | Test |
|---|---|---|
| Book not installed on the phone | Hard `notInstalled`; no server request for text | `tafsir_engine_test`: a remote whose client fails the test is never called |
| Web build | Still online: remote reader plus the published manifest | existing `tafsir_remote_test`, manifest decode tests |
| Launch on Wi-Fi | Missing/outdated books download one at a time, no user action | `tafsir_auto_download_test`: Wi-Fi gate, queue, up-to-date skip |
| Wi-Fi lost | In-flight request aborts; partial file kept; resumes next time | unit test completing the shared stop signal |
| User deletes a book | Remembered and skipped by the automatic sync | `tafsir_auto_download_test`: the excluded id is not reinstalled |

## 1. Python data pipeline

```
python -m tool.tafsir inspect
python -m tool.tafsir validate
python -m tool.tafsir build --release-date 2026-12-10
python -m tool.tafsir verify --release build/tafsir-release
python -m unittest tool.tafsir.test_tafsir
```

Results:

- `inspect`: three files, 6,236 rows each, integrity `ok`.
- `validate`: 3/3 pass; one warning (`en-ibn-kathir` language attributes).
- `build`: 3 books, `verify` reports manifest, sizes, SHA-256, gzip roundtrip
  and SQLite integrity all match.
- Tests: **18 passed**. Covers: complete pair, missing ayah, unresolved
  reference, cycle, duplicate JSON key, invalid UTF-8, `<script>`, event
  handlers, JSON/SQLite text mismatch, deterministic gzip, content-addressed
  reproduction, build+verify, tampered artifact, missing manifest target,
  registry shape, refusing to wipe an unrelated output folder, and the
  manifest fields the app and site parse.

## 2. PHP backend

```
php -l hosting/admin/*.php hosting/tests/tafsir_test.php
php hosting/tests/tafsir_test.php
php hosting/tests/admin_boot_test.php
php hosting/tests/catalog_admin_test.php
php hosting/tests/catalog_security_test.php
php hosting/tests/public_web_core_test.php
php hosting/tests/release_required_test.php
```

- `tafsir_test.php`: **OK**. Covers inspection (complete/missing/duplicate/
  unsafe), catalog validation, import + idempotent re-import + version clash,
  bulk ZIP import (plain and gzipped, unknown book reported), draft→review→
  publish, content-addressed artifact names, republishing never rewriting an
  existing artifact, new edit sets producing new immutable overrides files,
  draft edits/reverts invisible until publish (read and search), published
  edit visible to both, concurrent publish refused by the lock, a failed
  manifest write restoring every version row (the previously published one
  included), the manifest bytes and metadata, the same for a same-version
  republish, registering a prebuilt release tree (database row + private
  `read.db` + readable API) and refusing a tampered one, manifest
  identity and hashes, every manifest path exists, metadata published,
  `.htaccess` rules, no private file in the public tree, read API contract for
  the app (all keys), shared passage, search, owner edit + revert, rollback,
  rebuild, unpublish, republish, disabled book, deletes, role matrix, HTML
  sanitiser, plain text.
- The other five suites pass unchanged (admin boot, catalog admin, catalog
  security, public web core, release required).
- **Whole CI PHP list** (the 94 `php`/`node` commands in `mobile-ci.yml`): 83–84
  pass, 10–11 fail. The failing files are the Windows-dependent ones that also
  fail on a clean `origin/main` worktree with the same PHP (§5):
  `web_app_htaccess_test`, `academy_feed_test`, `academy_media_test`,
  `academy_backup_test` (0600 mode), `academy_drive_test`,
  `academy_drive_import_test`, `hadith_package_test`, `agent_limits_test`,
  `cloud_migration_test`, `fiqh_stage_test`, plus `hadith_review_scale_test`,
  which is intermittent here (failed in two runs, passed in one; it also fails
  on `origin/main`). They depend on symlinks, POSIX permissions, `/tmp`-style
  paths or process isolation that Windows does not provide; CI runs them on
  Linux.
- Not exercised automatically: the multipart upload path itself
  (`$_FILES` → `move_uploaded_file`), because it needs a real HTTP POST; the
  functions it calls are covered, and the path is listed for manual QA.

## 3. Dart / Flutter

```
flutter gen-l10n
dart format lib test
flutter analyze --fatal-infos
flutter test
flutter build web --release --base-href / --no-wasm-dry-run
flutter build apk --debug
```

- `gen-l10n`: generated files updated and committed.
- `dart format`: no changes.
- `flutter analyze --fatal-infos`: **No issues found!**
- `flutter test` (whole suite): **900 passed, 8 failed**; all 8 are
  `academy_user_store_test.dart` failing in its own `tearDown` on Windows
  (`The process cannot access the file … errno = 32`). The same 8 fail on a
  clean `origin/main` checkout with the same toolchain (§5). Every other suite,
  including the 66 new tafsir tests and the updated unified reader test, passes.
- New tafsir tests: **66 passed**:
  - `tafsir_models_test.dart` — manifest parsing, HTTPS-only downloads,
    digest validation, unknown schema, ordering, overrides URL from the
    manifest path (and refusal of a path that escapes the tree), release
    identity and needs-update for edit-only/removal, verse keys, versions,
    entry parsing.
  - `tafsir_text_test.dart` — paragraphs/headings, bold/italic, script and
    event handlers dropped, entities, RTL quotations, `dir`, `<br>`, plain
    text, unbalanced markup, empty input.
  - `tafsir_engine_test.dart` — installed read, shared passage, missing verse,
    owner overrides, update visible despite the cache, rollback visible,
    edit-only release visible by identity, delete closes the handle and
    empties the cache, reinstall reads fresh, `invalidate()` for all books,
    no-source refusal.
  - `tafsir_downloader_test.dart` — install, checksum failure keeps the old
    version, no space, resume with `Range`, interrupted download + retry,
    cancel, update + prune, same version with new content replaces the local
    copy, a declared overrides file lands at its final path and is read,
    edit-only update, overrides removal, and 500/404/wrong-SHA/invalid-JSON/
    wrong-base overrides failures keeping the previous copy, a failed index
    commit keeping the old readable copy (new folder discarded, retry commits),
    `recover()` removing an orphan folder and a dead index row, concurrent
    index updates keeping both books, corrupt gzip, HTTP manifest refused.
  - `tafsir_preference_test.dart` — language default, saved choice, restart,
    no books, clearing.
  - `tafsir_remote_test.dart` — the website engine against the PHP response
    shape: verse read, 404 → null, 5xx → error, search parsing.
- `unified_reader_test.dart` (en + ar): long-press opens the sheet, the English
  passage renders LTR, bookmark toggles, closing returns to the same verse
  position.

- `flutter build web --release`: built.
- `flutter build apk --debug`: **built**
  (`app-debug.apk`, Gradle `assembleDebug` 464 s), which compiles the Kotlin
  change in `MainActivity.kt` (the Android free-space channel). The Android SDK
  licenses had to be accepted on this machine before Gradle would run.

## 4. Supabase / Deno

```
npx deno@2.9.6 test --allow-env supabase/functions/quran/handler_test.ts
npx deno@2.9.6 fmt --check supabase/functions/quran
```

- Tests: **4 passed**:
  - stored tafsir HTML becomes inert plain text (script dropped, entities
    decoded, blocks separated);
  - older builds receive ids 14/15/169 in the catalogue and a verse forwarded
    from `${MADAR_TAFSIR_ORIGIN}/admin/?feed=tafsir` as plain text;
  - unknown and failing resources answer 404, the QF tafsir provider is never
    contacted (`paths` contains no `/tafsirs/`), one token per used scope;
  - `MADAR_TAFSIR_COMPAT=0` empties the list and returns
    `404 tafsir_local_only`.
- `fmt --check`: only `index.ts` is reported, for CRLF line endings on this
  Windows checkout; the file is unchanged by this branch (`git diff` is empty)
  and the Linux CI checks out LF.

## 5. Baseline comparison (not caused by this branch)

| Test | This branch | Clean `origin/main` worktree |
|---|---|---|
| `academy_user_store_test.dart` (8) | fails in `tearDown` (Windows file lock) | fails identically |
| The 11 PHP files listed in §2 | fail (symlinks, 0600, paths) | fail identically |

The baseline worktree was created with
`git worktree add … origin/main` and run with the same Flutter/Dart/SQLite
toolchain.

## 6. What is still manual

- On-device checks (Android install, pause/resume across app restarts, Wi-Fi
  only prompt, free-space refusal, TalkBack reading order).
- A real dashboard upload with large files (> `post_max_size` behaviour).
- Publishing to Hostinger (no credentials here).
