# Test report

Environment: Windows 11, PHP 8.2.12, Python 3.14.0, Flutter 3.50.0 / Dart 3.14.0
(the project's pinned toolchain, fetched for this run), Node 24 with
`deno@2.9.6` through npx. SQLite for the Dart host tests: the official
`sqlite3.dll` 3.55.0 placed on `PATH` for the test process only.

Every command below was run in this working tree. Nothing is claimed that was
not executed.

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
- Tests: **16 passed** (`Ran 16 tests in 87.690s`, `OK`).
  Covers: complete pair, missing ayah, unresolved reference, cycle, duplicate
  JSON key, invalid UTF-8, `<script>`, event handlers, JSON/SQLite text
  mismatch, deterministic gzip, build+verify, tampered artifact, missing
  manifest target, registry shape, and refusing to wipe an unrelated output
  folder.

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
  publish, artifact bytes = untouched source, manifest identity
  and hashes, every manifest path exists, metadata published, `.htaccess`
  rules, no private file in the public tree, read API + shared passage + last
  ayah, search, owner edit + revert + overrides file, rollback, rebuild,
  unpublish, republish, disabled book, deletes, role matrix, HTML sanitiser,
  plain text.
- The other five suites pass unchanged (admin boot, catalog admin, catalog
  security, public web core, release required).
- **Whole CI PHP list** (the 94 `php`/`node` commands in `mobile-ci.yml`): 83
  pass, 11 fail. All 11 fail identically on a clean `origin/main` worktree with
  the same PHP on Windows (§5): `web_app_htaccess_test`,
  `academy_feed_test`, `academy_media_test`, `academy_backup_test` (0600 mode),
  `academy_drive_test`, `academy_drive_import_test`, `hadith_package_test`,
  `agent_limits_test`, `cloud_migration_test`, `hadith_review_scale_test`,
  `fiqh_stage_test`. They depend on symlinks, POSIX permissions, `/tmp`-style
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
- `flutter test` (whole suite): **876 passed, 8 failed**; all 8 are
  `academy_user_store_test.dart` failing in its own `tearDown` on Windows
  (`The process cannot access the file … errno = 32`). The same 8 fail on a
  clean `origin/main` checkout with the same toolchain (§5). Every other suite,
  including the 42 new tafsir tests and the updated unified reader test, passes.
- New tafsir tests: **42 passed**:
  - `tafsir_models_test.dart` — manifest parsing, HTTPS-only downloads,
    digest validation, unknown schema, ordering, overrides URL, verse keys,
    versions, entry parsing.
  - `tafsir_text_test.dart` — paragraphs/headings, bold/italic, script and
    event handlers dropped, entities, RTL quotations, `dir`, `<br>`, plain
    text, unbalanced markup, empty input.
  - `tafsir_engine_test.dart` — installed read, shared passage, missing verse,
    owner overrides, removal, version change, no-source refusal.
  - `tafsir_downloader_test.dart` — install, checksum failure keeps the old
    version, no space, resume with `Range`, interrupted download + retry,
    cancel, update + prune, corrupt gzip, HTTP manifest refused.
  - `tafsir_preference_test.dart` — language default, saved choice, restart,
    no books, clearing.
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

- Tests: **2 passed**. `/tafsir` now answers `404 tafsir_local_only`, the
  catalogue has `tafsirs: []` and `availability.tafsir: "local"`, recitations
  still work, and no upstream URL contains `tafsir`.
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
