# Hadith encyclopedia — QA report

Records what was actually run. Passing unit tests does not prove a migration or a release; device checks are listed separately and stay open until done.

## PR 1 — sources, architecture, grading fix (2026-11-30)
Environment: Linux container, Flutter 3.50.0 (stable), no Android SDK or device.

| Check | Result |
|---|---|
| `flutter analyze --fatal-infos` | No issues |
| `flutter test` | All passed (394) |
| `test/features/hadith/hadith_grade_test.dart` | 47 passed: Arabic/English positives, negations, chain-only, takhrij, compound, disputed, unknown, tones |
| `hadith_screen_test.dart` with `MADAR_FEATURE_PREVIEW=false MADAR_MANAGED_RELEASE=true` | 3 passed |
| `tool/policy_checks.sh` | Passed |

## PR 2 — offline repository and packages (2026-11-30)
Same environment. Host tests use `sqflite_common_ffi` with the system SQLite 3.45.1 (FTS4).

| Check | Result |
|---|---|
| `flutter analyze --fatal-infos` | No issues |
| `flutter test` | All passed (448) |
| `flutter build web --release --dart-define=MADAR_MANAGED_RELEASE=true` | Built; the web build keeps the online path |
| `tool/policy_checks.sh` | Passed |
| `flutter build apk --debug` | Not run here (no Android SDK); CI `build-android` |

### Covered by tests (`apps/mobile/test/features/hadith/local/`)
| Area | Tests |
|---|---|
| Package validation | licence gate (unknown/restricted source), review gate (draft, pending, approved, rejected), unknown source references, newer schema, duplicate ids and legacy ids, repeated numbers per book, broken links, missing text, deletes outside a delta, gzip/plain/garbage decoding, manifest https/host rule, version ordering |
| Content store | schema version, install with counted totals, idempotent re-install, one hadith in two books with separate numbers, newest revision wins, failed install keeps the old version, delta update/add/delete, delta with a broken link rolls back, removal of one package only, corrupt file rebuilt |
| Search | Arabic without tashkeel and with any hamza form, particles («النيات» finds «بالنيات»), prefixes, English case, numbers, book filter, grade filter, paging, title ranks first, original text returned, empty/symbol queries |
| Package manager | 404 manifest, download + verify + keep file, hash mismatch keeps old version, corrupt gzip keeps old version, interrupted download resumes with `Range`, server ignoring the range, delta falling back to full, removal, rebuild from stored files after corruption, bundled empty list, bundled install offline without downgrade, bundled wrong hash skipped |
| User data | legacy favorites import, idempotence and reconciliation, other favorites untouched, read/memorization/bookmark/position, corrupt user file set aside, progress and favorites survive removing and deleting content |
| Repository | installed hadith opens with the publisher API unreachable, missing translations stay hidden, non-installed falls back to the online path, empty results without a local store |

### Scale (synthetic, test-only)
`hadith_performance_test.dart`, 20,000 placeholder records in one package, host FFI without an isolate:

| Step | Time |
|---|---|
| Parse and validate | ~0.6 s |
| Install (one transaction, with search index) | ~11 s |
| Three searches (Arabic prefix over all rows, English two words, number) | ~26 ms |
| Page at offset 15,000 + one full record | ~22 ms |

Install runs off the UI thread on devices (sqflite runs queries on a background thread; package decoding runs in a separate isolate). Search is capped at ranking 500 matches.

## Open — must be checked on a device before release
- [ ] Android: install a build with favorites, upgrade, confirm favorites and the old screens still work.
- [ ] Android: install a package, enable airplane mode, open installed hadiths and search.
- [ ] Android: interrupt a download (toggle network), confirm it resumes.
- [ ] Android system SQLite FTS4 on the minimum supported API level.
- [ ] iOS readiness: same checks when an iOS build exists.
- [ ] RTL/LTR and light/dark on the credit line (PR 1) and the new screens (PR 4).
