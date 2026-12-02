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

## PR 7 round 2 — review fixes, content separation, Riyad as-Salihin, tools (2026-12-01)
Environment: Flutter 3.50.0, PHP 8.3, Python 3.13, Chromium (web platform), all on host. Reviews by ChatGPT: #131 and #132 changes requested (all items fixed); #129, #130 merged earlier.

| Check | Result |
|---|---|
| `dart format lib test`, `flutter gen-l10n` | no changes |
| `flutter analyze --fatal-infos` | no issues |
| `flutter test` | see the CI run on the final head (count in the PR); hadith, reminders and localization tests also run under other time zones |
| Day generator on the **web platform** (`flutter test --platform chrome`, Chromium) | 28 passed, including the pinned values (P05H-12d) |
| `flutter build web --release` (managed release) | see the final PR's CI |
| Every `hosting/tests/*_test.php` (33 files) | passed |
| `test_match_book` (collections, 30), `test_riyad` (37), `tool.test_private_content` (6) | passed |
| `tool/check_private_content.py`, `tool/policy_checks.sh` | passed |

Regression evidence per review item:
| Item | Test |
|---|---|
| FIX 01 chapters | `test_match_book` Structure (book, nested chapters with intro and Quran references, parents first, every reference resolved, 13 invalid-edition cases write nothing) and `hadith_matcher_e2e_test.php` (the tool's output through the real import, review and package build) |
| FIX 02 strict matching | `Matching`: diacritics only = formatting-only, ة/ه and ى/ي = not exact, same opening = missing, identical text with another takhrij/narrator = needs review, quoted words alone = candidate never link |
| FIX 03 repeats | `Repeats`, `Appearances`: one record with entries per appearance, same text with another narrator not grouped, explicit `groupId`, union of benefits and words |
| FIX 04 limits and validation | `Limits` (200 items, 4 MiB, an oversize item), `Safety` (git-tracked path refused, stale and hand-edited files detected, report without wording) |
| FIX 05 provenance | `Provenance` (each part has author, editor, publisher, edition, year, numbering, URL, licence, data version, SHA-256, extraction date) |
| FIX 06 additive merge | `hadith_merge_test.php`: a hadith repeated in two chapters imported in separate batches keeps both; another book adds without touching the first; matching identity updates in place; explicit removal only by an owner or reviewer; a connector cannot |
| FIX 07 metadata preserved | `hadith_merge_test.php`: reviewed records keep narrator, isnad, explanation, takhrij, grades, references, benefits, words, topics, editorial notes, sources and the published revision; conflicts shown in the preview; different wording refused; same-source newer version restates but never blanks |

Riyad as-Salihin (details in `docs/content/hadith/riyad/coverage_riyad-as-salihin.md`):
| Measure | Result |
|---|---|
| First three chapters (5, 120, 370), both languages | parsed and aligned before the full run |
| Full run | 376 pages × 2 languages, 752 fetches, 0 failures, 0 restrictions |
| Extracted | 372 chapters, 13 main-book headings, **1,892 hadiths**; numbering printed to 1,896; 4 numbers absent from the source itself |
| Quran references | 356, all valid against the surah list |
| English | 1,875 translations; 9 hadiths without a counterpart; 2 chapter numbers differ |
| Import into an empty database next to the Forty (local, real private files) | 2,278 drafts created in 0.9 s, 0 conflicts, repeat changes nothing, nothing published, the Forty byte-identical |
| Offline (app store, Riyad-sized synthetic book) | install ≈ 1.2 s, four searches ≈ 25 ms; update and removal keep favorites, reading position, memorization |

**Pending (not done, not claimed):** a real device in airplane mode with the real package; notification arrival (`P05H-12a/b/e`); RTL/LTR, light/dark, TalkBack, large text (`P05H-12c`); Android release build on a device; the Riyad scholarly and language review; scope questions `B-RS-1` and `P05H-01b`.

## Real-data import test (2026-12-01, after the owner's approval of storage and redistribution)
The 15 new books were built from the private SunnahSource download with `prepare_import.py` (strict HadeethEnc matching, SHA-256 verified run per book, ids kept from the registry) and imported through preview and commit into an **isolated temporary database** together with the REAL drafts of Al-Nawawi's Forty and Riyad as-Salihin.
| Check | Result |
|---|---|
| Size | **48,300 hadiths in 17 books** (the 15 new books hold 46,366 records / 46,399 appearances; a narration repeated in a book is one record with several appearances) |
| Time | new books 43.1 s (0.93 ms per hadith); unchanged re-import 36.0 s; coverage 2.0 s; database file 239 MB |
| Chapters and links | every chapter and every appearance imported once, per book |
| Previous content | every stored Nawawi and Riyad record is byte-identical after the import |
| Duplicates | no book duplicated; one Nawawi and one Riyad book |
| Re-import | nothing created or updated, no conflict, no error |
| Stable ids | 46,399 kept, 0 changed on a rebuild; numbers already shown kept |
| HadeethEnc strict matching | exact 0 for every new book (a few formatting-only candidates: Qudsi 1, Mishkat 2, Virtues 4+1); the sources word the texts differently, so nothing is linked automatically |
**A real defect found by this test and fixed:** chapter ids (`k1`, …) were shared between books, so the second book silently took the first book's chapter over. Chapter ids now carry the book's id, and the importer refuses a chapter id that belongs to another book (test added). Also fixed: a version label counts as newer only when provably so (import), the report guard no longer mistakes a one-chapter book's title or a word such as "Introduction" for wording, and a book whose edition was built but never imported no longer blocks its first build.
A time-of-day flake unrelated to this work (`navigation_test`: the prayer card shows the iqama label for some minutes after each adhan) failed CI on main-equivalent code during the Asr iqama window and passed outside it; it is recorded in `P05H-12`.

## Protected fields judged one by one (2026-12-01, after ChatGPT's finding on the Forty)
| Check | Result |
|---|---|
| The defect | adding a narrator to an empty `narrator` field was refused because the text, introduction, narrator and isnad were judged as one block (references alone worked) |
| `hadith_protected_fields_test.php` | pass: completing an empty narrator (ar, en, id), isnad, English text, explanation or introduction is allowed, also next to filled neighbours; changing or blanking a stored text, translation, narrator, isnad or explanation is still refused; a newer version of the same source still replaces its own wording; a source that allows modification is not protected; through the importer and MCP (narrator + isnad completed, text and source unchanged, a different narrator kept out with a conflict, an explicit update does not replace a protected narrator, a different text refused) and through the dashboard save |
| Literal comparison (review of bb9fb2c) | old and new values are compared with `===`; `trim` only decides whether the OLD field is empty; same for the isnad. Tests: leading/trailing space, tab, line break and CRLF added to or removed from the text, translation, narrator, explanation, introduction and isnad are refused; a field with only whitespace may be completed; a space cannot slip into the text while the narrator is completed; through MCP a trailing line break on the text is refused and a padded narrator does not replace the stored one. These fail on the trim version (verified) |
| The test against the old rule | fails ("completing an empty field is allowed: a narrator in Arabic"); passes on the fix |
| Other PHP hadith tests | pass |
| Source rights, production database | not touched |

## Final closure (2026-12-01)
| Check | Result |
|---|---|
| `hadith_merge_test.php` (new final-integrity section) | pass: the translation is judged by the translation source; a newer text version does not replace another source's translation or explanation; an older version never replaces newer data even when the source allows modification; a snapshot date is not a newer edition; an explicit update changes only its own source's value and never hands a part to another source |
| `test_match_book` (+ permanent identity) | 38 pass: ids from the record key, a shown number stays when the source renumbers or adds a record, a new record may not take a shown label, a rebuild without `--ids` is refused, ids kept from a registry-less run |
| `test_sunnahsource` | 44 pass: only checkpoint-listed pages are read (extra, missing or modified files refused), nothing is built from half a book, total and ids checked, record keys and frozen labels, edition command needs `--ids` after the first build, Riyad candidates by text, `prepare_import` refuses without an approval reference |
| Flutter | `analyze` 0 issues; hadith tests pass incl. renumbered display keeps favourite, memorisation and reading position |
| `tool/test_private_archive.py` | 5 pass; the real archive (6 groups, 2,588 files) verified file by file |
| `hadith_full_scale_test.php` (isolated temporary database, invented text, real counts and shape) | **48,033 hadiths in 17 books**: new books import 34.5 s (0.74 ms per hadith), unchanged re-import 33.0 s (nothing created or updated), 2,000 reviewed in 48 s, packages 1.1 s, coverage 1.7 s, database file 89.4 MB. Existing Nawawi (42) and Riyad (1,892, 400 published) unchanged byte for byte; no book duplicated; shared narrations keep every book's link; a different wording under a used id is refused; Malik shows 1,860 of 1,985 and Ahmad 1,374; Hisn is absent |
| Riyad candidates from SunnahSource | the 4 absent numbers exist and their neighbours match ours by text; 15 of the 17 missing English texts have a candidate (5 under another number); nothing applied |

Not done: import of the real new-book files (needs the recorded approval; `prepare_import.py` then runs the same test on them), devices, reviews.

## PR 8 — SunnahSource adapter on the real API, and the review fixes (2026-12-01)
Environment: Linux container, Python 3.13, PHP 8, Flutter 3.50.0.

### Live API (about 1,000 read-only requests, 1.5 s apart, no restriction met; keys never printed)
| Check | Result |
|---|---|
| Bukhari hadith 1, Muslim hadith 1 | HTTP 200, schema as described in API_VERIFIED |
| Nawawi 40 sample, two consecutive Bukhari pages, `per_page` 5/20/50/100 | `per_page` is the size parameter; capped at 50; `totalPages` follows the size; a page past the end is 200 with no hadiths |
| Structure across the 18 collections | same fields in all; differences in grades, headings, numbers (API_VERIFIED) |
| Full download of the 18 collections into private storage | all 18 totals equal the vendor panel; checkpoints and pages SHA-256 verified |
| `report-all` (verify + the existing pipeline's edition validator, licence marked pending) | 15 new books valid (0 problems); Nawawi 40, Riyad and Hisn are compared, not built |
| Real quirks found and handled without inventing | non-unique sunnah.com numbers (made unique from the source's own references), empty numbers, 126 records without Arabic (listed, not imported), an id that is a key not a position |
| Riyad: absent numbers | 1208, 1569, 1613, 1793 exist in SunnahSource (Arabic + English); English exists for all 17 hadiths the encyclopedia lacks |
| Riyad numbering | our numbers 457–855 are +1 against SunnahSource (≈390 hadiths): no link by number |
| Nawawi 40 | numbering 1–42 equal; none identical; 28 minor, 13 notable, 1 major difference; the 16: 11 minor, 5 notable |

### Tests
| Check | Result |
|---|---|
| `python3 -m unittest -v test_sunnahsource` (invented server shaped like the real API) | 37 pass: header key, no redirect, final host, spacing, stops, backoff, key never in errors, tampered checkpoint/page refused, page size mismatch refused, sample never mixes with the full download, repeated/short pages stop the run, ids are keys, hierarchy without invented chapters, unique numbers, edition validated by the real validator and built by `match_book`, offsets found by text |
| `collections` unit tests (`test_match_book`) | 36 pass: stable ids kept by `--ids` (also from a run without a registry), group evidence, per-appearance translation, verse limits, top-level chapter order |
| `riyad` unit tests | 40 pass: ambiguous sections attached to no hadith, unattached blocks located, worksheets |
| PHP hadith tests (11 files, incl. `hadith_merge_test`, `hadith_quran_test`) | pass: several sources and attribution, older/newer/unknown versions, protected edition wording, verse limits |
| Flutter `analyze --fatal-infos`, `dart format`, `flutter test test/features/hadith` | 0 issues, 0 changed, 236 pass (includes: a new explanation source keeps the stable id, favourite, memorisation and reading position; a verse chip opens the Quran at that verse and back returns; a verse beyond the surah is refused) |
| `check_quran_verse_tables.py` | the Python, PHP and Dart tables agree (114 surahs, 6,236 verses) |
| `tool/check_private_content.py` + its tests | pass; key-shaped text in tracked files fails without being printed; public coverage files contain no Arabic text and no key |

Not covered: importing any SunnahSource book (blocked on the written terms), HadeethEnc matching of the new books, scholarly/language review, devices.

## PR 7b — several books, scale (2026-11-30)
Environment: PHP 8.3 (SQLite in memory), Flutter 3.50.0 with the FFI SQLite, host only.

| Check | Result |
|---|---|
| `hadith_multibook_test.php` | Passed: a second and third book import the same hadiths and **no earlier link is lost**; nothing deleted or duplicated; numbering indexed once per book; the revision users receive is unchanged and still needs a new review; book A's package is byte-identical; editors cannot approve, publish or build; repeating either import changes nothing; an explicit update naming one book changes nothing else; a used number is refused; same wording stays a separate record with a warning; imported wording cannot be changed by another book; an AI import keeps links and leaves drafts |
| `hadith_scale_test.php` | Passed: 10,000 records in 3 books (1,000 in all three): import 4.9 s, review 2.6 s, 3 packages 1.5 s, coverage 0.24 s, deep page 0.01 s |
| `hadith_multibook_test.dart` | Passed (10): one record per shared hadith, listed in each book, found once; installing a book keeps earlier links; updating one book leaves the other; removing a book removes only its links; re-installing makes no duplicates; different narrations stay different; a draft hadith or a source not cleared is refused and earlier books stay; favorites, bookmarks, read status, memorization, review date and reading position survive install, update and removal; 5 overlapping books (9,500 rows) install in about 5 s, searches and a deep page in about 30 ms |
| Existing 20,000-record app test | Unchanged |
| Python `test_match_book` | 7 passed (adds: a big book is split in files of at most 200 items) |

Real bug found and fixed: importing a second book that named an existing hadith replaced its whole entry list, so the first book's link (for example Nawawi's Forty) would have been dropped. The import now merges entries by book.

Not covered: a real import of any of the five books (none is importable, see PR 7a), a device, and the live server.

## PR 7a — remaining collections: source analysis (2026-11-30)
Environment: Python 3.13 on host; official CSV files Arabic v1.8.0 and English v1.25.0 (SHA-256 in the reports).

| Check | Result |
|---|---|
| `analyze_sources.py` on the official files | 5 coverage reports + structure analysis, aggregate only (no wording) |
| `python3 -m unittest test_match_book` (synthetic text) | 6 passed: whole-text match links; same opening is "needs matching" and not linked; duplicate text needs matching; wording copied unchanged; benefits never paired by count; reports hold no wording |
| Existing Flutter, PHP and policy checks | Unchanged by this PR (no app or server code) |

Findings: no book, chapter or number column; no record names Riyad as-Salihin, Umdat al-Ahkam or Bulugh al-Maram; no Qudsi category; 35 Qudsi candidates and 1,354 «agreed upon» records are not matched to any edition. Result: 0 of 5 books importable.

Not covered: any import (nothing to import), and Sunnah.com / Dorar / Shamela terms (pages unreadable from this environment).

## PR 6 review fixes (2026-11-30)
Review by ChatGPT of PR #130: changes requested. Environment: Flutter 3.50.0, PHP 8.3, host only.

| Check | Result |
|---|---|
| `dart format lib test` / `flutter gen-l10n` | No changes / generated files committed |
| `flutter analyze --fatal-infos` | No issues |
| `flutter test` | 567 passed |
| Hadith, reminder and app tests under `TZ=America/Los_Angeles`, `Pacific/Kiritimati`, `America/New_York` | Passed (289, 242, 242) |
| Managed-release hadith screen test | 3 passed |
| `tool/policy_checks.sh` / every `hosting/tests/*_test.php` | Passed / no failures |

Regression evidence, one row per review item:

| Fix | What was wrong | Test that now covers it (and fails on the old code) |
|---|---|---|
| 01 Hadith of the day | The first-place swap applied only at position 0, so the other positions used the unswapped order: with 42 hadiths the cycle beginning 2028-08-24 returned 41 distinct hadiths. | `hadith_day_review_test.dart` → «whole cycles»: that exact cycle; sizes 2, 3, 4, 5, 7, 42, 100, 365, 1000, 5000 over many cycles (each hadith once, never the same two days running, across cycle boundaries); sizes 2–60 over 12 years; any input order; install/remove still returns a listed hadith; 50 000-hadith cycle in one shuffle; values pinned for phone/web agreement. Run against the old algorithm the exact-cycle test and every size from 2 to 100 failed. |
| 02 Daily rollover | Provider read `DateTime.now()` once; card, due count and learning page stayed on the old day overnight. The reminder plan was laid out on the prayer place's calendar, not the device's. | `hadith_learning_test.dart` → «the day changes while the app is open»: card moves at midnight; review count follows; resume after a long sleep (timer never ran); resume in another zone; `reminder_plan_test.dart`: plan follows the device calendar when laid out in another zone, and `reminderPlanIsStale` (new date, long gap, offset change); `hadith_day_review_test.dart` → «calendar days». |
| 03 Migration and dates | v1 learning/memorized rows with no `review_at` never came up for review; `reviewAt.toLocal()` showed the previous day west of Greenwich. | `local/hadith_user_store_test.dart` → «upgrading a real version 1 database» (7 realistic rows incl. empty date, existing dates, planned, plain favorites, reading position, sync marker: scheduled once, everything else kept, re-opening changes nothing, a review date is a calendar day); `hadith_learning_test.dart` «the next review date is the stored calendar day in any zone» (fails under `TZ=America/Los_Angeles` with `toLocal()`, passes with the fix). |
| 04 Recall screen | «Unavailable» showed while loading; `_shown` was not reset when skipping; no guard against double taps; the queue advanced even if saving failed; `ref` was used after the screen could be gone. | `hadith_learning_test.dart` → «recall screen reliability»: loading, read failure and retry, removed book then skip (next hadith starts hidden), content removed while open, three rapid taps = one saved review and one step, failed save keeps the hadith and can be repeated, closing the screen while saving. |
| 05 Tracking | PR 6 rows could read as complete. | TRACKER: P05H-11a (companions, `BLOCKED`), P05H-11b (links in articles/lessons), P05H-10a (reviewed quizzes), P05H-12a/b/c (device offline, notifications, RTL/LTR, light/dark, TalkBack) are separate `TODO`/`BLOCKED` rows. The narrator hook accepts a `narratorId` only; names are never matched. |

Remaining after these fixes: nothing in the list above is done on a device; the web build of the new generator is verified by CI only.

## PR 6 — learning and integrations (2026-11-30)
Environment: Flutter 3.50.0, PHP 8.3 CLI. Everything runs on host; no device.

| Check | Result |
|---|---|
| `dart format lib test` | No changes |
| `flutter gen-l10n` | Generated files committed, no diff |
| `flutter analyze --fatal-infos` | No issues |
| `flutter test` | 529 passed |
| `bash tool/policy_checks.sh` | Passed |
| Every `hosting/tests/*_test.php` | No fatal error or warning (fiqh tests extended for `hadithStableId`) |

Covered:
- **Hadith of the day** (`hadith_day_review_test.dart`): deterministic and the same on every device for a given day; every hadith appears once before any repeats; never the same hadith two days in a row; independent of the order of ids; adding a book never leaves a day empty; works with no network.
- **Spaced review:** levels and gaps (1, 3, 7, 14, 30, 60 days), forgetting sends a hadith back to level 0, a due day counts for the whole day, a missing due date is due.
- **Screens** (`hadith_learning_test.dart`): the day card (opens the hadith, hidden when no book is installed), the learning page (reading list, memorization list, due reviews), the recall screen (show, remembered, forgotten, progress saved), Arabic and English, 320 px wide at 2× text with overflow failing the test.
- **Progress storage:** user-store tests for reading and memorization lists, review levels, due dates and the schema upgrade (migrations only add columns; favorites and bookmarks are untouched).
- **Reminder:** an optional daily hadith reminder (off by default) opening `/library/hadith?open=<stableId>`; the plan test checks its time, text and link, and that the first-run "select all" turns it on.
- **Links between sections:** adhkar «open the hadith» button (`dhikr-open-hadith`) opens an installed hadith by its `hadeethenc:<id>`, falls back to the existing online reader for a HadeethEnc id that is not installed, and otherwise shows "not available" without breaking the page; the fiqh evidence shows `fiqh-open-hadith-<stableId>` when the locator has `hadithStableId` (server validates and publishes the field; PHP tests cover accept/reject); the deep link `https://quran.abdulrahmanalsaeed.com/app/library/hadith?open=<stableId>` maps to the in-app route with its query kept (`deep_links_test.dart`).

Not covered: companions' stories (no module with stable ids exists; only a narrator-link hook that returns nothing today), articles and lessons (no internal-link block type exists; they can use the https link above), quizzes (not built; none will be shown unless a reviewer approves the questions), audio, screenshots, dark mode, TalkBack, notification delivery on a device, and a run with the real Nawawi package on a device.

## PR 5 — Al-Nawawi's Forty, first collection (2026-11-30)
Real content from HadeethEnc's official files, as **drafts**. See [the coverage report](../content/hadith/nawawi40/coverage_report.md).

| Check | Result |
|---|---|
| Coverage | 42 of 42 hadiths: Arabic text, English translation, explanation (ar and en), benefits, grade and takhrij for every one. Word meanings for 1 (the source has placeholders for the rest, and no English column). |
| `hosting/tests/hadith_nawawi_test.php` | Passed: 43 drafts import with no errors and nothing published; re-import changes nothing; manual edits of imported wording are refused; a hadith cannot be published before its book or with a source that is not cleared; after a test account's review steps, one package holds 42 hadiths numbered 1–42 in order, and every title, text, explanation, takhrij, grade and benefit in it equals the imported value |
| `test/features/hadith/local/nawawi40_test.dart` | Passed: the app's own parser accepts all 42 as imported; installed, the first hadith opens by its old HadeethEnc id, Arabic search without tashkeel finds it, English search works, and every hadith has its text, translation, explanation, grade and takhrij |
| Every other PHP and Flutter test | Passed (no regressions) |

Findings for the reviewer and the publisher:
- 16 hadiths come from HadeethEnc's general entries rather than its series for this collection; their wording must be compared with the printed text.
- One English takhrij is cut off in the official file.
- Grades name no scholar; the publisher is the stated source.

Not done: scholarly review, approval, publication, packages on the live server, and a run on a device with the real package.

## PR 4 — mobile encyclopedia and search (2026-11-30)
Environment: Flutter 3.50.0 on Linux, widget tests with in-memory data.

| Check | Result |
|---|---|
| `flutter analyze --fatal-infos` | No issues |
| `flutter test` | 494 passed (150 in `test/features/hadith`) |
| Managed-release run of `hadith_screen_test.dart` | 3 passed |
| `flutter build web --release --dart-define=MADAR_MANAGED_RELEASE=true` | Built |
| `tool/policy_checks.sh` | Passed |

Covered by `hadith_encyclopedia_test.dart`, `hadith_search_downloads_test.dart`, `hadith_domain_test.dart` and the store tests:
- **Home and book:** books with counts from the installed entries, «continue reading», no book installed, book details and progress, nested chapters, a chapter's own hadiths, titleless hadiths shown by their text.
- **Hadith page:** every field with its credit and version; all gradings with who graded and the «scholars differ» note; hidden fields for a sparse record; previous/next with the saved position; favorites (old key for HadeethEnc hadiths, device database otherwise, both in the favorites list); bookmark, read, memorized; text size saved and applied; report an error prefilled; a missing hadith.
- **Search:** Arabic without tashkeel and with ة/ه, English by prefix, grade and favorites filters, empty state, opening a result, search from the home field and inside a book, no installed book; highlighted words are slices of the unchanged text.
- **Downloads:** size shown first, install, update, failed download and retry, remove with confirmation keeping favorites and progress, empty and offline list, Arabic labels and digits.
- **Layout:** English and Arabic at 320 px wide with text scaled 2×, through home, downloads, search, book, chapter and reader, with any overflow failing the test. This found and fixed two real overflows (reader's bottom bar, books header).
- A real bug found by the downloads test and fixed: refreshing after an install invalidated a provider that depended on the downloads state, which reported a successful install as failed.

Not covered: screenshots, dark mode, TalkBack, a physical device, the real SQLite database behind these screens (covered separately in PR 2), and a download from the live server (PR 3's feed).

## PR 3 — dashboard, import, packages, MCP (2026-11-30)
Environment: PHP 8.3 CLI, SQLite in memory; plus a throwaway copy of the real `index.php` served by `php -S`.

| Check | Result |
|---|---|
| `php -l` on every admin and test file | Clean |
| Every existing PHP test script in CI | Passed (no regressions) |
| `hadith_storage_test.php` | Passed: validation, revisions and conflicts, immutable history, unique numbering and legacy ids, review workflow, approval bound to content, rollback as a new revision, licence and provenance gates, protected wording, coverage counts |
| `hadith_import_test.php` | Passed: preview writes nothing, token binding (payload, actor, staleness), repeat import creates no duplicates, create/update/upsert, conflicts, same-wording warnings, CSV, ZIP (unexpected names refused), export round trip |
| `hadith_package_test.php` | Passed: no package until built, role checks, versions and rebuild detection, drafts and withdrawn records excluded, hidden book not served, licence change blocks a build, range responses, golden file shared with the app |
| `hadith_agent_test.php` | Passed: exactly 11 tools and none that reviews or publishes, key and argument checks, preview/commit, lifecycle fields refused, revision tokens protect newer human edits, an AI edit leaves published content untouched |
| `hadith_admin_test.php` | Passed: role table, every action incl. confirmations and bulk steps, dashboard import, all six tabs render for each role with PHP warnings treated as failures, filters escaped |
| `flutter test test/features/hadith` | 107 passed, incl. the server package golden file |
| Real `index.php` over HTTP | Setup and login; source save; import preview → commit; submit/approve/publish for topic, book, chapter and two hadiths; manifest 404 → build → 200 with `ETag`/304; package size and SHA-256 match the manifest; `Range` resume rebuilds the identical file; exports; all tabs 200 with no warnings |

Not covered: browsers (no screenshots or RTL visual check of the dashboard), another user's account on the live server, and the Hostinger deployment itself.

## MCP connection limits (P05H-22)
- `hosting/tests/agent_limits_test.php` (also run by CI and the deploy workflow): key defaults and the 3000 suggestion; per-key edits validated, not clamped; usage, remaining and next-available time (rolling hour, per key); concurrency slots (per key, global, expiry, release); owner-only permission; and a real `php -S` server running `serveMcp()`: rate headers on every answer, 413 for 300 KiB on a normal key and for 4 MiB + 70 KB on an allowed key, 4 MiB accepted for an allowed key, one byte over the limit refused, 429 + `Retry-After` for simultaneous requests and for the hourly limit, limit raised then it works at once, wrong address gives 404.
- `hadith_agent_test.php`: exactly 14 tools; `hadith_get_items` order, `missing`, validation (empty, 51 ids, duplicates, bad ids, `maxBytes` bounds, extra arguments); **`maxBytes` is a hard cap on the whole response**: the measured size never exceeds it for a range of caps, a record that cannot fit alone goes to `tooLarge` with the budget it needs (and is returned when asked again with that budget), a 200 KB record does not block the small ones, `hadith_get_item` still reads it whole.
- Review round on #147 (ChatGPT, `a8db89c`): (1) the call is reserved atomically before the tool runs and finished in place, tested with **16 real PHP processes** racing for 2 remaining calls (exactly 2 granted, log = limit) and with **16 simultaneous HTTP calls against 8 server workers** (exactly the remaining allowance answered, the rest 429 + `Retry-After`); a mutation check (plain `BEGIN` instead of `BEGIN IMMEDIATE`) makes the test fail; (2) lowering a limit below usage: `resetAt`/`Retry-After` are when the (used − limit + 1)th oldest call leaves the window; (3) `X-RateLimit-Remaining` counts the call being served; (5) the schema upgrade (`agentLimitsMigrate`) runs under one write lock, takes no lock when nothing is to be done, and 12 processes upgrading one old database together all succeed with each column once; (6) upgrade of a database made before the limits existed keeps keys, log and the old defaults. The concurrency tests also exposed a real bug fixed here: `agentKeyVerify` left its read open while it wrote, so simultaneous requests could fail with "database is locked".
- Second review round (`7a2a072`): the lists of ids alone can exceed `maxBytes` → a small clear error (50 long unknown ids with `maxBytes` 4096, over HTTP: error within the cap, none silently dropped); the real JSON-RPC id is measured (longest accepted: 128 encoded bytes; longer, non-scalar or float ids are refused with 400 and cost no call); HTTP tests over caps from 4096 to 1 MiB with a 128-byte id check that the whole response is within the cap and every requested id is accounted for exactly once.
- Not checked here: behaviour behind Hostinger's own web-server limits (`post_max_size`, `LimitRequestBody`) for a 4 MiB request. Check on production with a real large preview after the deploy.

## Editorial notes via import and MCP (P05H-23)
- `hosting/tests/hadith_editor_notes_test.php` (CI and deploy): the reported case (16 hadiths with empty notes, explicit `update`) previews as 16 updates and saves drafts with only the notes changed; the same test fails on the previous merge code (`unchanged: 16`). Stored notes are never replaced or deleted (update with other text, blank, or the same text); per-language fill; a whitespace-only note counts as empty; `upsert` never writes a note and names it in `warnings`/`ignored`; other fields of that upsert still merge; a new record keeps the note it is created with; stale or missing `expectedRevision` refused; wording changes still judged as before; over MCP: preview, token, `ownerConfirmed`, drafts only; a person can still edit a note in the dashboard.

## Editorial and linguistic reviews (P05H-24)
- `hosting/tests/hadith_review_test.php` (CI and deploy) covers: bilingual drafts; preview writes nothing; commit only with a valid, unexpired, key-bound, payload-bound confirmation and `ownerConfirmed`; unknown hadith, forbidden and malformed paths, category/language mismatch, excerpt not in the text, wrong hash; duplicates (stored, within a batch, across processes); review-revision conflicts; target changed after preview; staleness only for the changed field (with the unrelated-field case), at save, at preview/commit and at approval; every hadith, revision, event and numbering row unchanged byte for byte after reviews, approvals and rights; existing `editorNote` and publication state untouched; no MCP approval, resolution, rights or publication; role matrix and dashboard actions; 200-item batch and the response limits; paging visiting every review once; coverage figures on a known fixture; the four alignment relations and the invalid ones, reordered and changed benefits; source rights; the eight regression shapes (synthetic); history and transitions, immutable history; rollback of a failing batch; real HTML escaping, CSRF on every form, export roles and CSV formulas; no reference to reviews in packages, drafts export, contract, coverage or any public module; 12 processes upgrading one database and 8 processes sending the same batch (two reviews created, not sixteen), 6 racing for one review revision (one wins).
- Mutation checks: removing the stale-result check, the stale detection in the save hook, the one-write-per-review rule in a batch, the rights basis check, the "current" condition on inspection counts, the warnings/records in the confirmation hash, or the resolved-target marking each makes the tests fail.
- **Review round 1 on #149 (ChatGPT, `5214321`)**: (1) one batch cannot write one review twice (two updates, create + update, an update equal to another write, inspect twice with different notes → conflict, no confirmation, nothing saved, no duplicate history revision); (2) inspection and approval coverage count only content that is still current, per field, with the old records kept; resolved reviews whose target changed are not counted; bypassed changes are found; (3) rights: no item can grant or release; a permission lapses when wording, source, references, content or the source's licence facts change; the owner's action needs a note; every change is in the history; references must name registered sources; no source record is touched; (4) the confirmation binds decisions, warnings and the final records with the rights facts; a source-rights change, a person's decision or a rights decision between preview and commit makes it stale; expiry is checked again under the lock; (5) a hadith listed three times in a book is counted once in coverage, list, export and statistics; identical list elements and reordering; scale figures above.
- Not checked here: the dashboard on a phone/tablet width, with a screen reader, or against real data volume (100,000 reviews) beyond the indexes; performance of the book filter on the full 48,300 hadiths.

- **Final fixes on #149 (ChatGPT, `f27e9bf`)**: (1) `unverified` is counted exactly (2105 inspection and 2105 approval rows that bypassed the detector: 2000 checked, 105 unverified, every row accounted for once; boundaries 2000/2001); (2) a resolved or rejected review whose target changed loses its permission in the same single revision, one history entry, no duplicate history revision in any test database, and a change that bypassed the detector lapses at the next check; (3) an identical element added next to a unique reviewed one makes it unconfirmed (stale) though it is still at its index, twins that existed keep their behaviour, a further copy is new doubt, aligned items too. Each of the three fails its tests when disabled.

## Open — must be checked on a device before release
- [ ] Android: install a build with favorites, upgrade, confirm favorites and the old screens still work.
- [ ] Android: install a package, enable airplane mode, open installed hadiths and search.
- [ ] Android: interrupt a download (toggle network), confirm it resumes.
- [ ] Android system SQLite FTS4 on the minimum supported API level.
- [ ] iOS readiness: same checks when an iOS build exists.
- [ ] RTL/LTR and light/dark on the credit line (PR 1) and the new screens (PR 4, PR 6).
- [ ] Android: hadith-of-the-day notification arrives at 08:30 and opens the hadith; leave the app open across midnight and after a time zone change.

## Hadith library (books/topics tabs, online reading, empty-package fix, relationships)

| Check | Where | Result |
|---|---|---|
| Root cause reproduced; empty book refused, not listed, not served; legacy empty rows invalidated; real counts; published-only feeds; Arabic normalization; hidden book; pipeline stages and warning; protection of revisions and editorial reviews; concurrent migration | `hosting/tests/hadith_library_test.php` (42-record fixture, 30 published) | pass |
| Relationship validation, target resolution (all 13 types), duplicates, broken links, lifecycle (draft/review/approved never visible), publication gates, packages and online record, MCP list/validate/preview/commit (draft only, owner + token) | `hosting/tests/hadith_relationship_test.php` | pass |
| Books default tab, Topics preserved, Arabic RTL, both titles, published count, size, status, update, offline note, zero-published book hidden, online reading without install, reader, relationships, localized install error | `test/features/hadith/hadith_library_tabs_test.dart` | pass |
| Online feeds parsing, 42-record install and offline reading/search, empty/corrupt/mismatched/damaged package refused with the old version kept, update, empty-installed purge, favorites and progress survive update and removal | `test/features/hadith/local/hadith_library_flow_test.dart` | pass |
| Relationship parsing (all types), unknown types left out, broken ones refuse the package, honest counts, target routes | `test/features/hadith/local/hadith_relationships_test.dart` | pass |

Not provable in this environment: a real airplane-mode run on a phone and production data (the content team publishes hadiths and rebuilds packages).

### Review round 1 on #151 (draft leakage, eligibility, withdrawal, targets, navigation, paging)

| Fix | Regression test | Result |
|---|---|---|
| Relationship labels from the **published** revision / published library only (a draft title never travels with a published link) | `hosting/tests/hadith_withdrawal_test.php` §1 (secret draft title/text never in records, search or packages) | pass |
| One eligibility rule (published + every cited source allows redistribution) for counts, entries, search, record, relationships, packages | `hadith_withdrawal_test.php` §2 (`$paths()` agrees on all seven paths before/after a licence change and after restore); `hadith_library_test.php` | pass |
| Withdrawn publication: package members/sources recorded; manifest `withdrawn` list; old versions unreachable by URL; revocable cache headers; app removes withdrawn packages (favorites/progress kept; bundled not reinstalled; offline unchanged) | `hadith_withdrawal_test.php` §3 (+ hidden/unpublished book, legacy-row backfill); `hadith_library_flow_test.dart` «withdrawn content» (4 tests); `hadith_library_tabs_test.dart` (notice) | pass |
| Tafsir validated against a trusted registry | `hadith_relationship_test.php` (well-formed unknown tafsir id refused) | pass |
| Seerah/companion validated by the section's declared type and visibility | `hadith_relationship_test.php` (type mismatch, untyped, hidden) | pass |
| Narration relations (exact/excerpt/related) to adhkar, Hisn, merits | `hadith_relationship_test.php`; `hadith_relationships_test.dart` | pass |
| Exact-item navigation by id (article, lesson, quiz, name, dhikr, merit, Hisn topic, fiqh issue, episode locator, verse) and "not on this device" | `hadith_relationship_navigation_test.dart` (7) | pass |
| No 5,000 cap: paged list + paged reader + `hadith-position` | `hadith_paging_test.php` (5,120 entries); `hadith_library_tabs_test.dart` (5,200 online: scroll to last, previous, continue at 5,100); `hadith_library_flow_test.dart` (5,200 installed) | pass |

Complete suites run locally on the final commit: PHP — all 45 `hosting/tests/*_test.php` (exit code 0); Flutter — `flutter test` 637 passed, `flutter analyze --fatal-infos` clean, `dart format` clean, `flutter gen-l10n` diff clean, managed-release rerun and `tool/policy_checks.sh` pass.

### Review round 2 on #151 (stable Hisn ids, version-specific withdrawal, backup, index recovery)

| Fix | Regression test | Result |
|---|---|---|
| Hisn topic ids: assigned once, never rewritten, draft and published agree, idempotent and race-safe migration; resolver and app use ids only; bare numbers refused | `hosting/tests/hisn_ids_test.php` (ensure/preserve/derive/collision; migration incl. two connections and a lost marker; **reorder, insert, delete** keep a link on its topic; dashboard save assigns an id and renaming keeps it); `hadith_relationship_navigation_test.dart` (Hisn topic opens by id after reorder/insert/delete; deleted topic reports "not available") | pass |
| Withdrawal by book **and version**: manifest judges every valid version, offers the newest eligible, lists every withdrawn one; app removes the installed withdrawn version even when a newer eligible one is listed (progress kept, replacement installs); a different installed version is untouched; bundled guard is per version | `hadith_withdrawal_test.php` §4 (exact regression: v1 withdrawn + v2 offered); `hadith_library_flow_test.dart` (older version removed despite newer listed, progress kept, replacement installs; newer version untouched; bundled per-version); `hadith_library_tabs_test.dart` (notice with replacement) | pass |
| Embedded relationships and their evidence: a package is withdrawn when a relationship written into it is unpublished, its target is unpublished, or an evidence source loses its redistribution right (hadiths still eligible) | `hadith_withdrawal_test.php` §4 (unpublished relationship, evidence-source rights change and restore, target no longer published; rebuilds drop the link and are offered) | pass |
| Consistent backup (`VACUUM INTO`, integrity check, per-table counts, refuses overwrite) | `hosting/tests/hadith_recovery_test.php` (WAL database; a writer with an uncommitted transaction during the backup; restored copy serves the same answers; CLI exit codes) | pass |
| Index recovery: derived tables recreated even when migration 4 stays recorded; explicit rebuild is idempotent and finishes half-done states | `hadith_recovery_test.php` (drop index tables, drop membership tables, rebuild twice, half-finished state, rights change during rebuild, CLI tool on a file DB; records and package files byte-identical). The same test **fails on the previous code** (`no such table: hadith_feed_meta`) | pass |

Complete suites run locally on the final commit: see the PR description for the counts and CI link.
