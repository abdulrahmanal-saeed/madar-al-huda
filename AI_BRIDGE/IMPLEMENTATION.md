# Implementation log

## 2027-01-01 — Egypt current Friday date

Prefer the date in the current sermon card and retain the archive time fallback. Reject missing, conflicting and non-Friday dates. Four collector tests passed. The installed Windows collector and UAE workflow imported the January 1 drafts. Keep local SSH key permissions restricted to the task owner.

## 2026-12-30 — Black theme accent

Matched the Black theme primary and tint to the dominant #F15C3B in loader-orbit.png and adjusted its container pair. The focused app_theme_test.dart and localization_and_theme_test.dart runs passed all 50 tests, including Black contrast and color checks.

## 2026-12-29 — Friday sermons and reading shortcuts

Minbar uses the existing navigation shell and library feeds. Scheduled collection writes Egypt and UAE drafts only. Owner release and revision checks are covered by hosting/tests/minbar_sync_test.php. Python collector fixtures cover extraction and rejection. Mobile regression tests cover preferences, shell navigation, filtering and the Thursday reminder. Black uses its own stored value. The Sunnah reading shortcuts target 18:1 and 2:285. See docs/seo-geo/minbar.md for source limits and rollback.

## 2026-12-13 — Review queue states are filters with counts

The six state chips at the top of the review queue now carry the number of rows in each state and act as filters (`?section=review&state=…`). The active chip is highlighted, empty states are dimmed, and a filter with no rows says so. Counts read the same state chip every section already renders, so no module renames a stored value. To make a count cover its whole section instead of a sample, the library diff, pending publish requests and ready Fiqh issues now return all rows before the existing first-page slice. Tests run: `php hosting/tests/admin_status_test.php`, `php hosting/tests/admin_nav_test.php`, `php hosting/tests/admin_mobile_test.php`, `php hosting/tests/admin_structured_test.php`, `php hosting/tests/review_selection_test.php`. **Not done:** not merged or deployed; no live data changed.

## 2026-12-11 — Journeys in the app: server catalog, calendar sessions, Home countdown, all block types

The app now reads journeys the owner released from two public admin feeds (`journeys`, `journey-session`) while the owner's switch is on, so a standard journey needs no app release; a journey is withheld whole unless every session is approved at its released revision. Calendar journeys such as Ramadan get a plan page (countdown or current day, today's sessions, catch-up, phases with dates, the learner's own first-day and month-length correction) and a session page that marks a session done. Home cards show a countdown before the season and the current day during it. The block view now shows adhkar, Hisn al-Muslim, duas, tafsir, recitation, Academy activities and assessments, library stories, Seerah, companions and links to other sessions with the app's own widgets. Tests run: full Flutter suite (1,089 passing), `flutter analyze --fatal-infos`, `dart format`, and the `hosting/tests/journeys_*` PHP suites. **Not done:** nothing merged, released, imported or published; no migration on the live database; on-device QA still open.

## 2026-12-10 — Configurable widget rotation and Madar MCP content

The owner can set a separate interval for each widget. Daily uses local midnight
and hourly intervals use continuous elapsed time. The existing authenticated MCP
can list or append to the same draft, preserving configured timing and publishing
through the existing library workflow. See the feature registration in
[Reminders](../docs/architecture/REMINDERS.md#dashboard-content-for-the-reading-widget-and-home).

## 2026-12-10 — Dashboard widget content and certificate score labels

Added separate owner-managed lists for the standalone Android reading widget and the Home daily card, with pinned or daily display. Publishing uses the existing library draft. Certificates read the saved scores and render bilingual exam and level names in place of internal IDs, including certificates issued earlier.

## 2026-12-10 — Home shortcuts, Academy certificates and Downloads

Moved Home shortcuts below the prayer card in a single horizontal row. Radio uses the existing live controls and the Companions shortcut follows its published library entry. The Academy shows a sign-in reminder to guests and shows certificate actions after an eligible result or an existing issuance. The PDF and in-app preview share the same bilingual certificate design. Legacy Academy review and progress links return to the Academy. The Download Center omits the former online-only Tafsir label.

## 2026-12-10 — Sign-in during first-run setup (P05-09)

Added a bilingual Google and guest screen after the splash, followed by language and appearance, location, and a combined notifications and reminders step. The welcome logo uses the app's two artwork layers, with a single turn of its orbit after the splash when motion is enabled. The account screen uses the existing Android OAuth callback. A restored session resumes at language and appearance. See the [feature registration](../docs/architecture/FIRST_RUN.md) and the pull request for validation results.

## 2026-12-07 — Academy tab and owner switch (ACA-00 to ACA-02)

Replaced the Prayer tab with a gated Academy tab. The prayer hub, prayer times and Qibla keep their paths and now sit in the Home branch (dock stays; Home's card and the Qibla shortcut open them). The tab opens the awaiting-scholarly-review page until the owner turns on `app.features.academy` (owner-only dashboard form, true only for a literal true, audited as `academy=on|off`). Tests run: full Flutter suite 673 passing, a second pass with `MADAR_FEATURE_PREVIEW=false MADAR_MANAGED_RELEASE=true` (50), `flutter analyze --fatal-infos`, `gen-l10n`, `dart format`, `tool/check_private_content.py`, `apps/mobile/tool/policy_checks.sh`, and `hosting/tests/academy_settings_test.php` with neighbouring PHP suites. **Not done:** no academy data, import, review, feed, admin screens or learning UI yet (ACA-03 onward); nothing published or deployed; the English academy subtitle is new copy awaiting owner review. Flutter 3.50.0 was installed in the container from the official archive (checksum verified) to run these.

## 2026-12-03 — Approved-content adapters (SEO-03)

Started adapters for the pinned Arabic Quran, daily adhkar and Names of Allah. The library adapter reads only the published snapshot. The tests validate Quran source integrity, exact localized approvals, draft exclusion and withdrawal. Runtime registration and approved content decisions remain pending. SEO-01 and SEO-02 were independently reviewed and merged with the Dev release opt-out.

## 2026-12-03 — Staged public HTML and discovery (SEO-02)

Added Arabic and English hubs, shared rendering, an opt-in local Apache package, robots and partitioned XML discovery. Local HTTP and native Apache fixture checks covered enabled/disabled routes and fallback. The synthetic catalog test covered 60,000 rows and immediate withdrawal. Hostinger activation remains separate.

## 2026-12-03 — Public web discovery foundation (SEO-01)

Added the audit, staged plan, adapter/registry contract and a PHP metadata and eligibility engine. The Academy test adapter exercises extension, publication and withdrawal with synthetic records. See [SEO/GEO progress](../docs/seo-geo/PROGRESS.md) for local and production evidence.

## 2026-12-01 — Protected fields judged field by field (P05H-21)
- ChatGPT, managing the Forty through MCP, found that adding a narrator to an empty `narrator` field was refused by `hadithProtectedChanges` (text, introduction, narrator and isnad were one block). Fixed: every independent field is judged against its own source; empty fields may be completed, existing protected values may not change or be blanked. Tests added (storage rule, importer, MCP, dashboard save). No source rights and no production data were changed. **The fix reaches production only after the PR is merged and the admin deploy runs.**

## 2026-12-01 — Final engineering closure and content handoff (P05H-17, P05H-18)
- **Merge integrity (#132):** each value is compared and restated by its own source (the translation by the translation source); the version label belongs to the text source; older versions never replace; download dates are not versions; explicit updates tested.
- **Permanent identity (#131, #139):** `recordKey` = the source's record id decides the stable id; displayed numbers are frozen in `ids.json` (`records`); `--ids` is mandatory for a book built before (match_book and the edition command); Nawawi and Riyad keep their ids.
- **Checkpoint integrity (#139):** only listed pages are read, extra or modified files refused, total and unique ids checked, no import of a partial download. The 18 collections were not downloaded again.
- **Riyad (#134):** the coverage report no longer claims ambiguous sections were attached; worksheets kept; candidates from SunnahSource for the 4 numbers and 17 English texts (private, nothing applied).
- **Preservation:** `tool/private_archive.py`; six archives and a SHA-256 manifest delivered to the owner (outside the repository, no keys).
- **Import preparation:** `prepare_import.py` and `hadith_full_scale_test.php` (isolated database; real files when `MADAR_PRIVATE_IMPORT_DIR` is set). **Not run on real files**: it needs `SUNNAHSOURCE_TERMS_REF`, a reference to a recorded approval that the owner sets; the assistant does not set it.
- **Handoff:** `docs/hadith/ADMIN_MCP_HANDOFF.md` (13 tools, read/draft only), `MERGE_PLAN.md`, `RELEASE_READINESS.md`.

## 2026-12-01 — PR 8 round 2: real SunnahSource API and the ChatGPT review fixes (P05H-16, P05H-17)
- **SunnahSource (#139):** the adapter now uses the real, live-verified API (`X-API-Key`, `book/page/per_page`, 50 max); no redirect is followed and the final host is checked; private files are owner-only; checkpoints carry SHA-256 and are verified with every page before a resume; samples and full downloads never mix; structure is Collection → Book → Chapter → Hadith without invented chapters; existing book ids are used for Nawawi 40 and Riyad (comparison only), Hisn is comparison only. All 18 collections were downloaded to private storage on the owner's instruction (counts equal the panel); counts-only reports are in `docs/content/hadith/sunnahsource/reports/`. `edition`/import still need `SUNNAHSOURCE_TERMS_REF`.
- **#131:** `match_book --ids` keeps stable ids; `groupEvidence`; per-appearance translation; verse limits; a validator bug (top-level chapter order) fixed. **#132:** merge keeps attribution per part, provable version order, protected edition wording, conflicts in the preview. **#134:** ambiguous sections attached to no hadith, review worksheets (4 absent numbers, 17 without English, repaired numbers, 14 unattached blocks); all 1,892 ids kept on rebuild. **#135:** Dart/PHP/Python verse tables with a CI check; the verse chip pushes the Quran. #133, #136, #137 unchanged apart from merges.
- **Findings for the reviewer:** SunnahSource has the 4 absent Riyad numbers and the 17 missing English texts; the encyclopedia's numbers 457–855 are +1 against SunnahSource's; Nawawi 40 differs from our drafts in wording (none identical).
- **Not done:** any import; HadeethEnc matching of the new books; Umdat al-Ahkam (not offered); Hisn comparison with the adhkar data; reviews; devices.

## 2026-12-01 — PR 7 round 2: review fixes, content separation, Riyad as-Salihin, tools
- **#131 (FIX 01–05):** `match_book.py` v2: chapters (nested, ordered, with introductions and Quran references), strict matching (five outcomes, only exact is linked), repeats as entries of one record, 200 items / 4 MiB, validation before writing, private-path refusal, run manifest with `verify`, no wording in reports, per-part provenance.
- **#132 (FIX 06–07):** `hadithMergeEntries` by identity, `removeEntries` (owner/reviewer only), `hadith-merge.php` (never blank, conflicts shown, different wording refused, editorial notes untouched), protected-source rules refined (filling empty fields allowed), chapter `quranRefs` in the model, end-to-end test of the matcher through the real import.
- **#133:** real content kept out of the public repository: guard in CI, private backup tool, synthetic tests by default (`MADAR_PRIVATE_HADITH_DIR` for the real files), `docs/hadith/PRIVATE_CONTENT.md`. Nothing deleted; no history rewrite; no visibility change.
- **#134:** Riyad extraction engine (polite fetcher, parser, edition builder, report) and the first full run: 372 chapters, 13 main-book headings, 1,892 hadiths, 356 validated Quran references; four numbers absent from the source itself; imported as drafts into a test database (2,278 records, 0 conflicts). The real data is only in private storage.
- **#135:** chapter introductions and Quran references in the app (migration, parser, header, links), Riyad-sized offline test, review migration on the device's calendar day.
- **#136:** structured editor, content filters, MCP read tools (`hadith_find_hadiths`, `hadith_list_revisions`). **#137:** source evaluation and editorial worksheets.
- **Decisions:** printed numbering slips are repaired only between two consistent numbers and labelled; repeated narrations are candidates, never grouped by wording of the quote; HadeethEnc is a supplement, never the book's structure; a blocked source never stops the others.
- **Not done:** device checks; Umdat al-Ahkam and Bulugh al-Maram (no authorized source); editorial collections (reviewer's choices); companions link; article/lesson links; quizzes; cover upload.

## 2026-11-30 — PR 7b several books: safety and scale (P05H-12)
- Branch `ccr-1ed39e4a-7x39w5-multibook`, stacked on PR 7a (#131).
- **Bug fixed** (`hosting/admin/hadith-import.php`, `hadithMergeEntries`): importing a second book that named an existing hadith replaced the whole entry list, which would have removed its link to Nawawi's Forty. Imports now keep the entries of every book they do not name.
- **Tests:** `hadith_multibook_test.php`, `hadith_scale_test.php` (10,000 records, 3 books), `hadith_multibook_test.dart`; wired into both workflows.
- **Docs:** IMPORT_GUIDE (several books, publishing order, 200-item files), QA_REPORT, MIGRATION unchanged. `match_book.py` now writes files of at most 200 items.
- No book was imported (none is importable; see PR 7a).

## 2026-11-30 — PR 7a remaining collections: source analysis (P05H-04)
- PR #130 was merged to `main` first (CI green on head 799cf72).
- **Finding:** HadeethEnc's official files and API are topic-based. No book, chapter or number column; no record names Riyad as-Salihin, Umdat al-Ahkam or Bulugh al-Maram; no Qudsi category. So none of the five books can be built from them, and matching by opening words would be guessing. The independent Riyad encyclopedia stays blocked; Sunnah.com, Dorar and Shamela terms pages returned HTTP 403 from this environment (not worked around).
- **Built:** `docs/content/hadith/collections/` — `analyze_sources.py` (aggregate reports only, no wording), per-book coverage reports, `match_book.py` (for a privately held, authorized edition: whole-text equality only; same opening → "needs matching", never linked; structure only from the edition), unit tests (CI step), `.gitignore` for `docs/content/hadith/_private/`.
- **Decision (P05H-01b):** the repository is public and the HadeethEnc approval is only known to cover offline packaging in the app, so no new content files are added to the repository. Only code, synthetic tests and aggregate reports.
- **Not done, on purpose:** no import of any of the five books; no invented numbers, chapters or hadiths.

## 2026-11-30 — PR 6 approved for merge (ChatGPT re-review of head f78387c)
- Decision: **APPROVED FOR MERGE**. CI passed on that head; the five fixes were reviewed and the day-of-the-hadith logic was re-tested independently over 10,000 cycles with no errors.
- New tracker tasks: `P05H-12d` (Web build and generator check on a browser), `P05H-12e` (notifications when the prayer place's zone differs from the phone), `P05H-12f` (UTC in the review-date migration near midnight), `P05H-01a` (the repository is public, fix the docs), `P05H-01b` (confirm HadeethEnc's approval allows content files in a public repository; otherwise use private storage).
- Still open: all scholarly review and device tests.

## 2026-11-30 — PR 6 review fixes (P05H-10, P05H-11; ChatGPT review: changes requested)
- #129 merged to `main` after CI on its latest head SHA; #130 retargeted to `main`, `main` merged into its branch.
- **FIX 01** `domain/hadith_day.dart`: one consistent permutation per cycle (the first-place swap now changes the whole order and never moves the last place, so the next cycle compares against the real last item with no recursion); web-safe generator (all numbers below 2^53); memo of the current cycle.
- **FIX 02** `hadithClockProvider`, `hadithTodayProvider` (timer to local midnight + app resume) drive the day card, the review count and the learning page; `reminderPlanIsStale` replans reminders on a new date; the 08:30 hadith reminder reads the device calendar.
- **FIX 03** user schema v2 backfills review dates for learning/memorized rows that had none (keeps all else); review dates are calendar days (`hadithStoredDay`, `hadithShownDay`) shown without time zone conversion.
- **FIX 04** recall screen: loading / error (retry) / unavailable (skip) / loaded states; saving guard; the queue advances only after the result is saved; state reset on every advance; safe if the screen closes. Three ARB keys added.
- **FIX 05** TRACKER rows for every unfinished integration and device test; no name-based narrator matching.
- **Tests:** 567 Flutter tests pass (also under three other time zones); PHP, policy and analyzer clean. See `docs/hadith/QA_REPORT.md` for per-issue regression evidence.
- PR 7 is not started and waits for the next review.

## 2026-11-30 — P05H-10, P05H-11 hadith encyclopedia PR 6 (learning and integrations)
- Branch `ccr-1ed39e4a-7x39w5-learning`, stacked on PR 5 ([#129](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/129)). Status: REVIEW. PR 7 (remaining collections) is **not started**, as the owner asked.
- **Learning** (`apps/mobile/lib/features/hadith/`): `domain/hadith_day.dart` (deterministic shuffled cycles keyed on the calendar day), `domain/hadith_review.dart` (intervals 1, 3, 7, 14, 30, 60 days), `presentation/hadith_learning.dart` (day card, learning page, recall screen), `HadithProgressStore` gains `readList`, `memorizationList`, `dueForReview`, `recordReview`; `user.sqlite` schema v2 adds review columns (migrations only add).
- **Reminder:** `ReminderKind.hadith`, off by default, 08:30, opens `/library/hadith?open=<stableId>`; included in first-run "select all".
- **Integrations:** adhkar button `dhikr-open-hadith`; fiqh evidence button from the new `hadithStableId` locator field (server: `fiqhHadithLocatorValid`, `fiqhPublicIssue`); `openHadithById` helper; deep link `?open=<stableId>` (query kept by `routeForLink`); `hadithNarratorLinkProvider` hook for a future companions module.
- **Decisions:** a missing or uninstalled hadith never breaks a page (it says "not available"); no quiz questions are shown because none are reviewed; nothing is registered, imported or published live.
- **Tests:** `hadith_day_review_test.dart`, `hadith_learning_test.dart`, extended user-store, reminder-plan, deep-link and fiqh PHP tests. 529 Flutter tests pass; all PHP tests pass.
- **Commands run:** `dart format lib test`; `flutter gen-l10n`; `flutter analyze --fatal-infos` (clean); `flutter test` (529 passed); `tool/policy_checks.sh`; every `hosting/tests/*_test.php`.
- **For articles and lessons:** link to `https://quran.abdulrahmanalsaeed.com/app/library/hadith?open=hadeethenc%3A<id>` or `mh%3A<id>` until an internal-link block type exists.

## 2026-11-30 — PR 5 review follow-ups (ChatGPT review: approved for merge, draft content only)
- Added tracker tasks `P05H-04a`–`P05H-04g` (match the 16 general-entry hadiths with a trusted edition, fix the reference edition, the cut-off English takhrij of hadith 1, structured narrators and references, Arabic/English benefits pairing, scholarly and language review, keep the HadeethEnc approval proof outside the public repository). All `TODO`.
- The Forty stay unpublished drafts. No content changed.

## 2026-11-30 — merge of PRs 1–4, HadeethEnc approval, P05H-04 hadith encyclopedia PR 5
- **Merged to `main`** in order with merge commits, retargeting each PR to `main` after the one before it: #125, #126, #127, #128. CI on `main` passed after each; the website deploy passed; the hosted admin deploy (triggered by #127) passed and the live `?feed=hadith-manifest` answers 404 as designed (no package yet).
- **HadeethEnc approval:** the owner reported written approval for the requested use. Recorded in `docs/hadith/SOURCES_AND_LICENSES.md` (status Approved, blocker B-HE-1 closed). The email is not in the repository and the assistant did not see it, so the register says so and asks for the evidence to be filed. The seven published conditions still apply.
- **PR 5 branch** `ccr-1ed39e4a-7x39w5-nawawi` from `main`. New: `docs/content/hadith/nawawi40/` (`build_payload.py`, `nawawi40.source.json`, `nawawi40.import.json`, `coverage_report.md/json`, README), `hosting/tests/hadith_nawawi_test.php`, `apps/mobile/test/features/hadith/local/nawawi40_test.dart`; the PHP test is in both workflows.
- **Method:** only HadeethEnc's official CSV files (Arabic v1.8.0, English v1.25.0) are read. Fields are copied verbatim, placeholders (`...`, `---`, `-`) count as empty, versions and file SHA-256 are recorded. The 42 are identified by narration in HadeethEnc's data: 26 from its dedicated series (ids 66510–66541), 16 general entries whose wording the reviewer must compare with the printed text. No hadith text or number was written by us.
- **Result:** 42 of 42 have text, translation, explanation, benefits, grade and takhrij; 1 has word meanings. Gaps and source issues are in the report.
- **Not done on purpose:** nothing is registered, imported, approved, published or built on the live server. That needs the owner (register the source, import) and the scholarly reviewer.
- **Commands run:** `build_payload.py` on the downloaded files; every PHP test script (including the new one); `flutter analyze --fatal-infos`; `flutter test`.

## 2026-11-30 — P05H-07 (part), P05H-08 hadith encyclopedia PR 4
- Branch `ccr-1ed39e4a-7x39w5-app`, stacked on PR 3 ([#127](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/127)). Status: REVIEW.
- **Code** (`apps/mobile/lib/features/hadith/`):
  - `data/hadith_app_data.dart`: providers for books, chapters, entries, records, related hadiths, progress, search, downloads and text size.
  - `presentation/`: `hadith_books.dart`, `hadith_record_reader.dart`, `hadith_search_screen.dart`, `hadith_downloads_screen.dart`.
  - `hadith_screen.dart`: books header, text-search entry points and installed-only favorites.
  - `domain/`: `hadith_highlight.dart` and `hadith_share.dart`.
  - Store additions: `bookHadithIds`, `related`, `latestReadingPosition` and entry previews.
  - The `HadithProgressStore` interface sits over the user store.
  - `FeedbackScreen` accepts an initial message.
- **Strings and storage:** 56 new ARB keys in Arabic and English (generated files regenerated). The text size is saved under `hadith.textScale.v1` (added to the allow-list).
- **Decisions:**
  - The page draws only what a record has.
  - The credit line comes from each record's source data, with its version.
  - Favorites of HadeethEnc hadiths keep using `hadith.favorites.v1`.
  - Screens depend on small interfaces so widget tests need no database.
  - Search matches the other fields by text, with no separate narrator, topic or source filters.
- **Tests:** `hadith_encyclopedia_test.dart`, `hadith_search_downloads_test.dart`, `hadith_domain_test.dart` and the store tests, with `fakes.dart`. 494 tests pass in total, including 320 px / 2× text runs in both languages.
- **Commands run:** `flutter gen-l10n`; `dart format lib test`; `flutter analyze --fatal-infos` (clean); `flutter test` (494 passed); managed-release hadith screen test (3 passed); `flutter build web --release` (built); `tool/policy_checks.sh` (passed). Not run here: an Android build or any device test.
- **Limitations:**
  - Hadith of the day, the memorization list and progress statistics wait for PR 6.
  - Separate narrator, topic and source search filters are not built.
  - There are no screenshots, no dark-mode check and no TalkBack check.
  - Nothing here can yet be used by real users, because no package is published.

## 2026-11-30 — P05H-05, P05H-06 hadith encyclopedia PR 3
- Branch `ccr-1ed39e4a-7x39w5-admin`, stacked on PR 2 ([#126](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/126)). Status: REVIEW.
- **Server** (`hosting/admin/`, PHP + the dashboard's SQLite; tables created on first use):
  - `hadith-model.php`: record shapes, validation, publication gates, protection of imported wording.
  - `hadith-storage.php`: revisions, review workflow, rollback, coverage.
  - `hadith-import.php`: preview/commit with a token, JSON/CSV/ZIP, export.
  - `hadith-package.php`: package builder, manifest and package feeds.
  - `hadith-agent.php`: 11 MCP tools.
  - `hadith-admin.php` and `hadith-admin-view.php`: dashboard section.
  - Wired into `index.php`, `agent.php` and `governance.php` (roles, audit labels).
- **Decisions:**
  - All kinds share one lifecycle, and the published revision is tracked apart from the latest one.
  - Approval is bound to a content hash.
  - An unchanged import saves nothing.
  - AI keys can write drafts only, and source licences are never writable by tools.
  - Packages are full builds per published book, with versions that never change after build.
- **Tests:**
  - New PHP scripts: `hadith_storage_test.php`, `hadith_import_test.php`, `hadith_package_test.php`, `hadith_agent_test.php`, `hadith_admin_test.php` (helpers in `hadith_support.php`), added to the CI and deploy workflows.
  - `apps/mobile/test/fixtures/hadith_server_package.json` is the shared golden package. The Dart test `hadith_server_package_test.dart` installs it, and the PHP test fails if the builder drifts from it.
- **Commands run:**
  - `php -l` on all admin and test files.
  - Every PHP test script listed in `mobile-ci.yml`, plus the five new ones: all passed.
  - A throwaway copy of the real dashboard under `php -S`: setup and login, import, workflow, build, manifest/`ETag`, package SHA-256, `Range` resume, exports, all tabs.
  - `flutter analyze --fatal-infos`: clean. `flutter test test/features/hadith`: 107 passed.
- **Limitations:**
  - Records are edited as JSON.
  - There is no cover upload.
  - There is no import from the publisher's official files.
  - The server builds no delta packages.
  - Nothing was checked in a browser (no RTL or visual review).
  - Merging deploys `hosting/admin/**` through the existing Hostinger workflow; nothing hadith-related is published until a person builds packages.

## 2026-11-30 — P05H-02, P05H-03, P05H-08 (index) hadith encyclopedia PR 2
- Branch `ccr-1ed39e4a-7x39w5-offline`, stacked on PR 1 ([#125](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/125)). Status: REVIEW.
- **Storage:** `sqflite` 2.4.6 is now a direct dependency (it was already transitive at this version). It uses the platform SQLite with FTS4, so no native library is added to the APK. Host tests use `sqflite_common_ffi` 2.4.7 (dev only). `package:sqlite3` is set to the system library in `pubspec.yaml` `hooks.user_defines`, so nothing is downloaded or bundled for tests.
- **Code** (`apps/mobile/lib/features/hadith/`):
  - `data/local/hadith_content_store.dart`: content schema v1, single-transaction install of full and delta packages with link checks, removal, recovery from corruption, reads and FTS4 search ranked in Dart.
  - `data/local/hadith_user_store.dart`: progress, favorites, positions; corrupt files are set aside.
  - `data/packages/hadith_package.dart`: package and manifest format, with licence and review gates.
  - `data/packages/hadith_package_manager.dart`: manifest, resumable download, SHA-256, install, last-good copies, bundled seed, rebuild.
  - `data/hadith_repository.dart`: `HadithRepository`, `LocalFirstHadithRepository`, providers.
  - `domain/hadith_records.dart`, `domain/hadith_search_text.dart`.
  - `hadithDetailProvider` now reads installed records first; `HadithFavorites` mirrors to `user.sqlite` while `hadith.favorites.v1` stays the source of truth.
- **Assets:** `assets/hadith/packages/index.json` is an empty list. No hadith content ships.
- **Tests:** `apps/mobile/test/features/hadith/local/` adds 54 tests, including a 20,000-record synthetic scale test. `test/helpers/pump_app.dart` overrides `hadithLocalProvider` with null for widget tests.
- **Commands run (Flutter 3.50.0, local):**
  - `flutter pub get`
  - `dart format lib test`
  - `flutter analyze --fatal-infos`: no issues
  - `flutter test`: 448 passed
  - managed-release hadith screen test: 3 passed
  - `flutter build web --release --dart-define=MADAR_MANAGED_RELEASE=true`: built
  - `tool/policy_checks.sh`: passed
  - `flutter build apk` was not run here (no Android SDK); CI covers it.
- **Limitations:** no device test (airplane mode, upgrade from the current build, interrupted download on a real network). The server manifest feed and the download UI arrive in PR 3 and PR 4; until then `hadith-manifest` returns 404 and the app keeps its current online behaviour for anything not installed.

## 2026-11-30 — P05H-01, P05H-02 (design), P05H-09 hadith encyclopedia PR 1
- Branch `ccr-1ed39e4a-7x39w5`. Status: REVIEW. Plan: [PHASE_05_HADITH_ENCYCLOPEDIA](../plan/PHASE_05_HADITH_ENCYCLOPEDIA.md) (IDs `P05H-xx`, because `P05-xx` already belongs to Beta & QA).
- **Licensing:** [docs/hadith/SOURCES_AND_LICENSES.md](../docs/hadith/SOURCES_AND_LICENSES.md) quotes HadeethEnc's seven republication conditions (read from hadeethenc.com on 2026-11-30). HadeethEnc is Conditional; Riyad as-Salihin (islamenc) is Blocked (no published terms); Sunnah.com, Dorar, Shamela and editions are Not evaluated. No data was downloaded or imported.
- **Owner decision (2026-11-30):** «المصدر / التخريج» shows the classical sources only. HadeethEnc is credited by a small muted line under the explanation, benefits, word meanings and translation, as its terms require. The share/copy text no longer links to hadeethenc.com; a shared translation adds a one-line translation credit. The adhkar screen adds the same credit under HadeethEnc English narrations.
- **Architecture docs:** [ARCHITECTURE](../docs/hadith/ARCHITECTURE.md), [DATA_SCHEMA](../docs/hadith/DATA_SCHEMA.md), [MIGRATION](../docs/hadith/MIGRATION.md), [REVIEW_POLICY](../docs/hadith/REVIEW_POLICY.md). Decisions: two SQLite files (content rebuildable from packages; user data separate), `sqflite` with platform SQLite and FTS4 (no new native library), per-book packages with SHA-256 and single-transaction installs, `hadeethenc:<id>` stable ids with `legacy_id`, favorites key `hadith.favorites.v1` kept as the downgrade-safe source of truth.
- **Grading fix (P05H-09):** `apps/mobile/lib/features/hadith/domain/hadith_grade.dart` replaces substring matching with `readHadithGrade` (whole-phrase table, negations → needs review, «إسناده …» → chain only, «متفق عليه»/«رواه …» → takhrij not grade, conflicting parts → disputed, unknown → needs review). The original wording is always shown. `hadith_screen.dart` colours the chip by tone, with a new weak tone.
- **Changed files:** `apps/mobile/lib/features/hadith/{domain/hadith_grade.dart,presentation/hadith_screen.dart}`, `apps/mobile/lib/features/adhkar/presentation/dhikr_content.dart`, ARB + generated localisations, `apps/mobile/test/features/hadith/{hadith_grade_test.dart,hadith_screen_test.dart}`, `docs/hadith/*`, `docs/CONTENT_SOURCES.md`, `plan/PHASE_05_HADITH_ENCYCLOPEDIA.md`, `plan/TRACKER.md`.
- **Commands run (Flutter 3.50.0, local container):** `flutter gen-l10n`; `dart format lib test` (no changes after formatting); `flutter analyze --fatal-infos` (no issues); `flutter test` (all passed); `flutter test --dart-define=MADAR_FEATURE_PREVIEW=false --dart-define=MADAR_MANAGED_RELEASE=true test/features/hadith/hadith_screen_test.dart` (3 passed). CI result is linked in the PR.
- **Limitations:** no device or screenshot QA was run in this container. The grade phrase table covers the documented wordings; unknown wordings fall back to a neutral "needs review" chip rather than a guess.

## 2026-11-23 — P02-03 and P02-04 adhkar screens
- The five screens follow the supplied RTL and LTR designs. The catalog is now an application asset with bilingual Hisn chapter labels. Hadith text is fetched from HadeethEnc. The Hisn book chapters open on the official site inside the app.
- Daily progress, narrated count variants, the selected wird, and favorites are persisted on device. Quranic supplications reuse the existing Mushaf, meanings and bookmarks.
- The content preview is gated under D-21. The tracker keeps the tasks open for device QA and final content review.

## 2026-11-23 — Typography and startup screen
- Branch `phase-02/design-typography` uses the owner-specified font roles from the design handoff. Reem Kufi 3.0 styles headings and both wordmarks. Amiri 1.003 styles hadith text and the dedication. Amiri Quran and IBM Plex Sans Arabic continue as the Quran and UI fonts.
- The Flutter startup screen uses the supplied orbit motif and bilingual wordmark. It displays the Arabic dedication in either locale, with an English meaning in the English locale. The screen is dismissible by tapping and automatically closes after 1.8 seconds. The current route builds below the splash so links resume where requested.
- Publisher binaries and OFL notices are bundled. Physical-device startup and the remaining screen designs are separate from this typography change.

## 2026-11-23 — P02-03 and P02-04 bilingual adhkar content
- Branch `phase-02/adhkar-content` prepares the five owner-selected sections. The [catalog](../apps/mobile/assets/adhkar/catalog.json) includes Arabic and English editorial labels, reference IDs, documented counts, and the local routine completion copy.
- `python docs/content/adhkar/verify_catalog.py --sources` passed against the existing Tanzil asset, the QuranEnc 1.0.21 database, HadeethEnc Arabic 1.8.0 and English 1.25.0, and both Hisn indexes. The Arabic-only hadith on sleep and waking has a linked English source and separately marked draft meanings.
- The design handoff, in-app flow validation and final content and language reviews remain open. There are no Flutter UI or runtime changes in this PR.

## 2026-11-23 — P02-05 daily Quran reading goal
- Branch `phase-02/daily-reading-plan` stacks over PR #28 for access to the pinned 604-page Mushaf. D-21 allows preview implementation and technical checks while the parent reader is under review.
- The worship screen opens a daily reading plan with an editable page target, an exact link to the next Mushaf page, and an explicit action to mark the session read. A versioned, edition-bound record keeps the current goal and progress on the device. The card is preview-gated.
- The widget suite covers editing and reopening progress in Arabic and English. Android device QA remains open.

## 2026-11-22 — P00-07 Tanzil licence evidence only
- Verified [official Tanzil text license](https://tanzil.net/docs/Text_License) and [download description](https://tanzil.net/pub/download/index.php); recorded conditions in `docs/CONTENT_SOURCES.md` and Issue #26.
- No source Quran dataset was downloaded or imported, no SHA-256 or edition-specific totals asserted, and no recitation, translation or tafsir rights assumed. P00-07 remains BLOCKED and no content gate was opened.
- Documentation-only PR. Validation: standard CI on latest PR head; no local Flutter run claimed.

---

## 2026-11-22 — P01-08 Qibla geometry foundation
- Owner asked to continue features already planned without duplicating the logo, Flutter shell, Home UI or existing P00-10 reference fixtures.
- Pure Dart great-circle true-north bearing under `apps/mobile/lib/features/qibla/domain/qibla_bearing.dart`, four manual city-centre presets and deterministic test scenarios for London, NYC, Dubai, Abu Dhabi, Cairo and Alexandria, invalid coordinates, geographic poles and no-unique-bearing cases.
- Qibla screen stays gated; no GPS or compass permission; no sensor accuracy or on-device QA is claimed. **P01-08 is IN_PROGRESS, not DONE** until app UI and sensor/manual fallback are tested.
- Official IACAD Dulook DXB and UAE Awqaf pages were reviewed for P00-10; no dated city-specific Dubai/Abu Dhabi six-time timetable was retrievable from those pages, so no UAE expected prayer times were added. In contrast, P00-10 Egyptian official records remain in `docs/prayer/reference/official-2026-11-22.json`.
- Tests pending latest-head GitHub CI; no Flutter commands claimed as locally executed.

---

## 2026-11-22 — P00-10 official prayer-time references (partial)
- **Source:** Egyptian General Survey Authority official table dated 2026-11-22, https://www.esa.gov.eg/praytimes.aspx; local times transcribed for Cairo and Alexandria, not calculated by the app.
- **New:** docs/prayer/reference/official-2026-11-22.json, README.md and independent zero-dependency zoneinfo/format checker. Includes 2026 Egypt DST offset changes and UAE stable UTC+4.
- **Explicitly pending:** Official city/date-specific Dubai and Abu Dhabi timetables from IACAD/Awqaf. Official source calculation parameters, prayer algorithm tolerance, Flutter implementation, UI availability and manual device QA. P00-10 is IN_PROGRESS, P01-07 remains gated.
- **Test status:** GitHub CI required on PR, no claim of local Flutter execution.

---

## 2026-11-22 — P00-03 approval and P00-04 bilingual UX source
- **P00-03:** Owner approved the existing Arabic/English name and orbit/book logo; no assets, fonts, launcher icon or Flutter Home implementation were regenerated. Separate legal/store checks remain R-10 / Issue #19.
- **P00-04:** Created 14 editable SVG wireframes for Home, Quran hub, reader, recitations, prayer, library and learning (each AR/EN) under `docs/ux/wireframes/`; added route, state, localization, offline/gating and accessibility contract in `docs/ux/README.md`. Source checker `docs/ux/check_wireframes.py` added to existing policy CI job. No genuine religious material or calculated prayer times.
- **Testing evidence:** Pending the PR's GitHub Actions CI; do not claim locally executed Flutter tests. Manual AR/EN on-device and screen reader acceptance remains open under P00-06.

---

Implementation updates must include: task ID, branch, changed files, commands/tests actually run, known limitations and PR link.

---

## 2026-11-19 — P00-03 / MHD-010: original identity assets
- Created editable SVG icon, AR/EN wordmarks and monochrome source in `design/brand`, with brand JSON and a stdlib asset integrity validator.
- Added Android adaptive and monochrome vector assets, and regenerated all five legacy launcher PNG densities as opaque raster images. CI now validates brand colors, icon dimensions/XML and bundled IBM Plex Arabic OFL license.
- No Quran font, iOS artwork or trademark approval represented as complete. O-01 and O-08 require independent official name/ownership evidence. No mobile visual/device test claimed here.
- Issue #15. Status REVIEW pending independent feedback and merge.

---

## 2026-11-19 — P00-05 / MHD-009: architecture design and security contract
- Prepared ADR-0001, ERD, RLS policy matrix, threat model, reference SQL blueprint (not a migration), and links to existing Flutter shell / edition-aware AyahRef.
- Verified Supabase RLS and API-security docs plus November 2026 changelog (supabase-flutter v3). No Supabase version pinned or deployment performed.
- Review required: check projection publishing rules, composite verse references, RLS grants, ownership checks, future migration/test plan. No live SQL, pgTAP or device tests claimed.
- Issue #13. See `docs/architecture/README.md` and the P00-05 PR.

---

## 2026-11-19 — P00-11 / MHD-008: automatic updates for dev builds (Obtainium)

| Field | Value |
|---|---|
| PR | [#6](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/6) (draft) |
| Task | `P00-11` (new; owner request on 2026-11-19: "make it update automatically so I don't download a new APK every time") — `REVIEW` |
| Branch | `phase-00/p00-11-dev-updates`, **stacked on PR #5** (which is stacked on #4). Merge order: #4 → #5 → this. |
| Decision | D-17. The owner chose Obtainium + GitHub Releases over Shorebird and an in-app updater, so the app needs no new permissions or SDKs. |

**Problem found:** every CI debug APK is signed with a new random debug key, so Android refuses to install a new build over an old one. Any auto-update needs a fixed signing key.

**Changes**
- `apps/mobile/android/app/build.gradle.kts`: `MADAR_CHANNEL=dev` adds the app id suffix `.dev` and a version suffix. Signing comes from `MADAR_SIGNING_*` environment variables, and a dev build without them fails. Default builds are unchanged.
- `.github/workflows/dev-release.yml` (new): triggered by `workflow_run` after `Mobile CI` succeeds for a push to `main`, or by manual dispatch. It checks the secrets, builds a signed release APK, verifies package, version and signature with `aapt2`/`apksigner`, publishes a prerelease `v<ver>-dev.<run>` with the SHA-256 values, and keeps the newest 10 dev releases.
- `docs/DEV_UPDATES.md` (new, Arabic + English): secret setup, Obtainium setup, release timing.
- Tracker: new row `P00-11`; Phase 00 counts are now 11 tasks / 59 total (TRACKER, ROADMAP, PHASE_00, README, plan/README). D-17 and the changelog are updated.
- A dev signing key (PKCS12, RSA 4096, alias `madar-dev`, valid 25 years) was generated in the session scratchpad and handed to the owner privately. Its certificate SHA-256 is `6C:70:46:D0:F4:77:91:45:2D:A9:55:C3:9B:17:10:AD:DD:2F:A0:42:37:3C:29:78:2E:69:2A:08:04:2F:3E:E3`. **Not committed.**

**Commands actually run (local, Flutter 3.50.0)**
| Check | Result |
|---|---|
| `MADAR_CHANNEL=dev flutter build apk --release` without signing vars | Fails as intended: "MADAR_CHANNEL=dev requires MADAR_SIGNING_* variables." |
| Same build with a throwaway test key | Built (52.3 MB). `aapt2`: package `com.abdulrahmanalsaeed.madaralhuda.dev`, versionCode 7, versionName `0.1.0-dev.7`, no `uses-permission` except the AndroidX internal receiver permission. `apksigner`: cert matches the test key |
| Same build using the **real secret values**, decoded from base64 exactly as CI does | Built. Signature SHA-256 `6c7046d0…3ee3` matches the dev key |
| `flutter build apk --debug` (default) | Unchanged: `com.abdulrahmanalsaeed.madaralhuda`, 0.1.0 |
| actionlint 1.7.12 on both workflows | OK |
| Release-notes heredoc, cleanup filter and version parsing simulated in bash | Correct: only `vX.Y.Z-dev.N` tags are deleted |
| gitleaks (`dir`) | No leaks |

**Not verified:** the workflow itself can't run until it is on `main` (`workflow_run` and manual dispatch only work from the default branch) and the 3 secrets are added. The first real publish, and an Obtainium install plus in-place update on a phone, still need to be checked after merge.

---

## 2026-11-19 — P00-09 / MHD-007: QA rules, Definition of Done, PR template

| Field | Value |
|---|---|
| Task | `P00-09` — `REVIEW` (not merged) |
| PR | [#5](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/5) (draft) |
| Branch | `phase-00/p00-09-qa-dod`, **stacked on PR #4** (`claude/serene-galileo-f2ia01`), because it builds on that CI and edits the same tracker/AI_BRIDGE files. Merge #4 first, then retarget to `main`. |
| Approval | Owner approved starting P00-09 in a separate branch/PR. Dependency `P00-05` (architecture approval) is still `TODO`, so the DoD is marked *proposed* and will be revised if P00-05 changes the rules. |

**Summary**
- `plan/DEFINITION_OF_DONE.md`: status-transition rules (TODO → IN_PROGRESS → REVIEW → DONE / BLOCKED), plus done checklists per task type: all tasks, app code, religious content, calculations, docs and release. Also covers automated gates (it *references* the three existing CI jobs and adds none), required reviews and what counts as evidence, and severity and merge rules. It notes an owner action: protect `main` and require the three checks plus one review.
- `docs/QA_CHECKLIST.md`: manual QA sections A–H (install/launch offline with no permission prompt, language and RTL, navigation and state, theme/motion/text size, TalkBack, content integrity, privacy/permissions, persistence robustness), a results-table format, and the Phase 0 gate 1 sign-off.
- `.github/pull_request_template.md`: task/tracker fields, an evidence table ("commands actually run"), screenshots, manual QA, the DoD checklist, a religious-content gate, risks, and reviewer notes.
- Linked from `plan/WORKFLOW.md`, `plan/TEST_STRATEGY.md` and `plan/README.md`; tracker, changelog, TASKS (MHD-007) and REVIEW checklist updated.

**Not duplicated:** the secret scan, policy checks, format/analyze/test and APK build stay only in `.github/workflows/mobile-ci.yml`.

**Commands run:** documentation-only change, so no app tests were needed. I checked that every relative link in the changed Markdown files resolves (script output below), that the CI job names in DoD §3 match the workflow file, and ran gitleaks (`git` and `dir`: no leaks). CI will run on the PR because the branch contains `apps/mobile`.

---

## 2026-11-19 — P00-06 review fix: settings persistence race (PR #4)

| Field | Value |
|---|---|
| Task | `P00-06` / MHD-001 — still `REVIEW` (not merged) |
| Branch / PR | `claude/serene-galileo-f2ia01` → [PR #4](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/4) (draft, kept open for re-review) |
| Finding | [Review comment](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/4#issuecomment-7008108058): `SettingsController._update` restored the whole previous `AppSettings` on failure and writes were not serialized. A failed theme save could roll back a successful language change, and rapid edits of one setting could persist out of order. The schema marker was written *after* the value, so a marker failure left disk changed while the UI rolled back. |

**Fix**
- `settings_controller.dart`: all saves go through one **serialized queue** (strict request order, one write in flight). A queued save **superseded** by a newer request for the same field is skipped (the latest value wins). On failure, only the **failed field** reverts, to its **last persisted value**, and only if the request is still the latest for that field. Superseded failures change nothing and don't surface an error. The controller tracks a `_persisted` snapshot and per-field revisions, and guards on `ref.mounted`.
- `settings_repository.dart`: the schema marker is written **before** the value and only when missing or outdated. A marker failure therefore means the value was never written, so rollback keeps UI and disk consistent.

**Regression tests** (`test/features/settings/settings_concurrency_test.dart`, 11 tests). They use a `ControlledStore` whose writes complete only when the test settles them, so every interleaving is deterministic:
the review scenario (theme fails while language succeeds), the inverse case, serialization (never more than one write in flight, in order), rapid same-field changes with coalescing, a superseded in-flight failure, a latest failure reverting to the last *persisted* value, rapid toggles ending in failure, marker failure leaving disk and UI unchanged, the marker written once and first, no-op re-selection, and a fixed mixed success/failure schedule ending with UI == disk.
Plus one widget test (`localization_and_theme_test.dart`) with three rapid taps through the Settings UI, checking that both the theme and language end up persisted and shown.

**Proof the tests catch the bug:** with the previous controller swapped back in, the review-scenario test fails with `Expected: AppLanguage.arabic, Actual: AppLanguage.system` ("successful language change must survive the theme rollback"). With the previous controller and repository, 10 of 11 concurrency tests fail. With the fix, all pass.

**Commands run (apps/mobile)**
| Command | Result |
|---|---|
| `flutter pub get --enforce-lockfile` | OK |
| `flutter gen-l10n` + diff | Up to date |
| `dart format --output=none --set-exit-if-changed lib test` | Clean |
| `flutter analyze --fatal-infos` | No issues |
| `flutter test --coverage` | **93 passed** (81 → 93); 97.3 % lines; `settings_controller.dart` and `settings_repository.dart` 100 % |
| `flutter build apk --debug` | Built |
| `./tool/policy_checks.sh` | Passed |
| gitleaks 8.30.1 (`git`, `dir`) | No leaks |

Changed files: `apps/mobile/lib/features/settings/application/settings_controller.dart`, `apps/mobile/lib/features/settings/data/settings_repository.dart`, `apps/mobile/test/features/settings/settings_concurrency_test.dart` (new), `apps/mobile/test/app/localization_and_theme_test.dart`, `apps/mobile/README.md`, `AI_BRIDGE/IMPLEMENTATION.md`, `AI_BRIDGE/REVIEW.md`.

Remaining before merge: re-review of this fix, a green CI run on the new head, and the on-device/emulator check in both languages.

---

## 2026-11-19 — P00-06 / MHD-001: Flutter Android skeleton + AR/EN localization

| Field | Value |
|---|---|
| Task | `P00-06` (tracker) / `MHD-001` / [Issue #2](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/2) |
| Status | `REVIEW` — PR open, not merged |
| Branch | `claude/serene-galileo-f2ia01` (session-assigned branch; `plan/WORKFLOW.md` suggests `phase-00/p00-06-…`) |
| Agent | Claude Code (coding agent) |
| PR | [#4](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/4) (draft) |

### Dependency note
`P00-06` depends on `P00-03` (final identity) and `P00-05` (ERD/architecture approval), both still `TODO`. Per the owner's instruction, the skeleton was built on the **provisional** tokens in `docs/BRAND.md` and the **proposed** architecture in `docs/ARCHITECTURE.md` (decision D-16). Colours, font, launcher icon and app ID are isolated in `lib/core/theme/`, `android/app/src/main/res/` and `build.gradle.kts`, so finalising P00-03/P00-05 does not require restructuring.

### Summary
- New Flutter app in `apps/mobile` (Flutter 3.50.0 stable, Dart 3.14.0), feature-first structure, Riverpod 3 + go_router 18, exact-pinned dependencies, committed `pubspec.lock`.
- Five-tab shell (Home, Quran, Worship, Library, Learning) using `StatefulShellRoute.indexedStack` (per-tab stacks retained; re-tap returns to root); `NavigationRail` at ≥ 600 dp.
- Section screens: Read the Quran, Recitations, Tafsir, Prayer Times, Qibla, Adhkar & Dua, Hadith, Comparative Fiqh, Articles, Lessons & Quizzes, Stories of the Prophets, plus Settings and a 404 page.
- **No religious content.** Every section is gated by `ContentStatus` and shows a neutral, labelled status panel (awaiting source verification / audio rights / scholarly review / editorial review / calculation validation / in development). A test fails if any section becomes ungated without an explicit allow-list change. Home shows only greeting, tagline, today's Gregorian date (device clock, `intl`), shortcuts and two notices.
- Arabic (RTL) + English (LTR) via ARB/gen-l10n; follows device language (Arabic → Arabic, anything else → English, D-13); override in Settings; persisted.
- Light/Dark/System theme, "Reduce motion" (disables page transitions and sets `disableAnimations`), all persisted locally via `shared_preferences` behind a `KeyValueStore` interface with an allow-list and schema version. Corrupt values fall back to defaults; save failures roll back and show a localized message.
- Storage contracts for Quran bookmarks / last-read (`AyahRef` always carries an edition id) — interfaces only; Drift deferred to P01-03.
- Design system: brand colours as Material 3 `ColorScheme`s (light/dark), spacing/radius/breakpoint tokens, reusable widgets (`HubScaffold`, `SectionCard`, `SectionDetailScaffold`, `ContentStatusPanel`, `StatusPill`, `IconBadge`, `OrbitMotif`, `ResponsiveContent`). IBM Plex Sans Arabic bundled (OFL 1.1, licence shown on the licences page).
- Android: app ID `com.abdulrahmanalsaeed.madaralhuda` (candidate, O-08 open), localized launcher label, `supportsRtl`, Android 13 per-app language config, locale filter (ar/en), brand splash colours, provisional adaptive + legacy icons, `allowBackup=false`, **no permissions** in the main manifest. iOS: same bundle ID, display name, `CFBundleLocalizations` ar/en, provisional icons (not built/tested).
- CI (`.github/workflows/mobile-ci.yml`): gitleaks (checksum-verified binary, full history), policy checks, `pub get --enforce-lockfile`, stale-l10n check, `dart format`, `flutter analyze --fatal-infos`, `flutter test --coverage`, debug APK build + artifact. Actions pinned by SHA. Dependabot for pub/gradle/actions.

### Changed files
- `apps/mobile/**` — new Flutter project (lib, test, android, ios, assets, tool, pubspec, l10n.yaml, analysis_options.yaml, README).
- `.github/workflows/mobile-ci.yml`, `.github/dependabot.yml` — new.
- `docs/screenshots/p00-06/*.png` — 5 reference screenshots (AR/EN, light/dark).
- `plan/TRACKER.md` (P00-06 → REVIEW), `plan/DECISIONS.md` (D-12…D-16), `plan/CHANGELOG.md`, `docs/PHASE_0.md`, `docs/ARCHITECTURE.md`, `README.md`.
- `AI_BRIDGE/TASKS.md`, `AI_BRIDGE/IMPLEMENTATION.md`, `AI_BRIDGE/REVIEW.md`.

### Commands actually executed (in the cloud container, Linux x64)
Toolchain installed for this session: Flutter 3.50.0 stable (`flutter_linux_3.50.0-stable.tar.xz`), Android cmdline-tools, `platforms;android-36`, `build-tools;36.0.0`, `ndk;28.2.13676358` (CMake 3.22.1 auto-installed by Gradle), OpenJDK 21.0.13, Gradle 9.5.0 wrapper.

All run from `apps/mobile/`:

| Command | Result |
|---|---|
| `flutter pub get --enforce-lockfile` | OK |
| `flutter gen-l10n` then compare generated files | Unchanged (stable output) |
| `dart format --output=none --set-exit-if-changed lib test` | 0 changed |
| `flutter analyze --fatal-infos` | **No issues found** |
| `flutter test --coverage` | **81 tests, all passed**; line coverage 97.3 % (928/954, incl. generated l10n) |
| `flutter build apk --debug` | **Built** `build/app/outputs/flutter-apk/app-debug.apk` (first attempts hit HTTP 429 from Maven Central; succeeded on retry) |
| `aapt2 dump badging app-debug.apk` | package `com.abdulrahmanalsaeed.madaralhuda`, versionName 0.1.0, minSdk 24, targetSdk 36, labels en "Madar Al-Huda" / ar "مدار الهدى", locales en+ar. Permissions: `INTERNET` comes only from the debug manifest (Flutter tooling); main manifest has none |
| `./tool/policy_checks.sh` | Passed; negative test (ads SDK, location permission, `^` version, tracked `.jks`) → all four reported, exit 1 |
| `gitleaks dir .` and `gitleaks git .` (v8.30.1, checksum verified) | No leaks found |

**GitHub Actions (PR #4), [run 44515769187](https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/44515769187) on `8d2b11a`: all 3 jobs passed** — Secrets & policy; Format, analyze & test; Android debug build (APK uploaded as artifact `madar-al-huda-debug-apk`). Run 1 was cancelled by the concurrency group when the next commit was pushed.

Visual check: screens were rendered through a temporary golden test with the real fonts loaded (AR/EN × light/dark × Home/Worship/Prayer Times/Settings). It found and fixed one bug (component text styles had no font size → tiny app-bar titles; now covered by a regression test). The temporary test was removed; 5 screenshots are kept in `docs/screenshots/p00-06/`.

### Not verified / remaining issues
- **No emulator or physical device run.** Acceptance asks for both locales verified on-device or emulator (Phase 0 gate 1) — still needed. Widget tests cover RTL/LTR, mirroring, persistence and text scaling.
- iOS not built (no macOS); structure only.
- Screen-reader (TalkBack) pass not performed; semantics labels are set on cards and headers.
- Brand assets, font choice, icon and app ID are provisional (P00-03, O-01, O-08).
- `material_ui` (decoupled Material) is new in Flutter 3.4x; generated `app_localizations.dart` still imports deprecated `flutter_localizations` delegates (excluded from analysis; the app uses `material_ui`'s delegates).

### Suggested next task
`P00-09` — QA rules & Definition of Done (PR template, DoD checklist, CI as required check, review checklist), building directly on this CI. Then `P00-10` — prayer fixtures for Dubai, Abu Dhabi, Cairo, Alexandria; this needs **official published reference timetables** (UAE: IACAD/Awqaf; Egypt: Egyptian General Authority of Survey) with documented parameters before any expected values are written. Both formally depend on `P00-05` (architecture approval).

---

## 2026-11-19 — Foundation
- Established initial repository documentation and Phase 0 planning branch.

## P01 prayer, Qibla and unified Quran preview

- Branch `phase-01/prayer-qibla-quran` implements one location selection, offline prayer calculation, Android Qibla heading, and one verse reader with sourced audio and tafsir integration.
- Published source status is still gated by the [prayer references](../docs/prayer/README.md), [source register](../docs/CONTENT_SOURCES.md), and device acceptance. Debug builds exercise the complete UI; reviewed preview distribution can opt in via a dart-define.
- Supabase preview function and rate-limit migration were deployed. Verified gateway authentication, input rejection, two prelive chapters, and service-role-only execution of the rate-limit RPC.

### 2026-11-23 — Paginated reader and Android preview

- PR #28 adds continuous 604-page reading from the pinned Tanzil metadata, verse-key navigation, local search, bookmarks and cursor restoration. Both language variants exercise long-press on 2:255 and bookmarking in a widget test. QuranEnc English meaning and version are queried when needed.
- A private preview has 40 linked Quranic supplications in eight topics and a bilingual HadeethEnc browser. The Cairo radio card opens the broadcaster’s official site. The broadcaster’s permission for playback inside third-party apps is pending.
- Prayer tests rerun the dated Egypt and UAE comparisons from the repository fixtures and verify Cairo DST and next-day rollover. Device-specific Qibla calibration and TalkBack checks are pending.
- Analysis reported no issues and 112 Flutter tests passed locally after adding the preview. The dev workflow accepts the validated public Quran configuration. The .preview APK and public .dev release use separate distribution paths. D-21 reserves religious approval for the final whole-app review.

### 2026-11-23 — Worship follow-up

- P02-03 expands the Quranic supplications index to 75 entries and adds Arabic text, surah and verse-reference search. P02-04 adds the saved filter backed by the edition-specific Quran bookmark repository.
- P02-09 opens the broadcaster’s official live page inside the app. The app pauses an active Quran recitation before opening the embedded player and offers an explicit browser retry if launch fails. The broadcaster’s public controls played and paused live media in Chrome. Android and native background playback are separate verification items under P02-09.
- The staged Obtainium release follows D-21 and uses the existing signed development workflow once the eligible changes are reviewed and on main.

### 2026-12-01 — MCP connection limits (P05H-22)

- Repeated `RATE_LIMITED` stopped the review of the 48,300 drafts. The 300/hour and 256 KiB limits were hard-coded in `serveMcp`, and an oversized body was silently truncated.
- New `hosting/admin/agent-limits.php`: per-key rate (60–20,000/hour; 3000 suggested for new keys, old keys keep 300), concurrency (1–16, 24 global) and an "allow large requests" flag (4 MiB + 64 KiB envelope). The owner edits them on the ChatGPT page, which also shows used, remaining and when the next request is available. Responses carry `X-RateLimit-*`; 429 carries `Retry-After`; an oversized request gets 413 and is never cut off.
- New read-only tool `hadith_get_items` (up to 50 records, response budget, `missing`/`notReturned`). Still no tool approves or publishes; the 200-record import batch, preview token, owner confirmation and source/protection rules are untouched. No hadith data or source rights were changed.
- Review focus: the `serveMcp` guard block in `hosting/admin/agent.php`, the owner-only `agent_key_limits` action, and the 4 MiB behaviour under Hostinger's limits.
- Review round on #147: allowance reserved atomically before the tool runs (one log row, finished in place); `resetAt`/`Retry-After` correct after lowering a limit; `X-RateLimit-Remaining` counts the call being served; `hadith_get_items` `maxBytes` is a hard cap on the whole response (never forces a record in; `tooLarge` + `requiredMaxBytes`); safe concurrent schema upgrade; multi-process and legacy-upgrade tests; fixed an existing "database is locked" under simultaneous requests in `agentKeyVerify`.
- Second review round on #147: `hadith_get_items` returns a small error when even the id lists exceed `maxBytes` (no silent loss); the response size uses the real JSON-RPC id (ids over 128 encoded bytes, or not string/integer, are refused with 400 at no cost); HTTP tests for 50 long unknown ids at `maxBytes` 4096, large records and long ids.

### 2026-12-01 — Editorial notes through import and MCP (P05H-23)

- ChatGPT compared 16 hadiths of the Forty Nawawi with the Dar al-Minhaj edition; `hadith_preview_import` answered `unchanged: 16` because `hadithMergeRecord` always kept the stored (empty) `editorNote`.
- Now an explicit `update` fills an empty `editorNote.ar` / `editorNote.en` (per language); a stored note is never replaced or deleted; a general `upsert` never writes one; the preview names every note it did not apply (`warnings`, `ignored`). `expectedRevision`, preview token and owner confirmation are unchanged; no production data, wording, grades or publication are touched.

### 2026-12-01 — Hadith Editorial & Linguistic Review System (P05H-24)

- Reviews are observations kept apart from the hadith: `hadith_reviews`, `hadith_review_history` (immutable), `hadith_review_inspections`; created in migration 2 under one write lock. Creating or updating a review never changes a hadith, its revision, editorNote or publication.
- Files: `hosting/admin/hadith-review.php` (model, validation, plan/commit, lifecycle, stale detection), `hadith-review-query.php` (lists, stats, coverage, export, diff, contract), `hadith-review-admin.php` + `hadith-review-view.php` (dashboard tab and actions), six tools in `hadith-agent.php`, permissions in `governance.php`, a stale hook in `hadithSave`.
- MCP: `hadith_review_contract`, `hadith_list_reviews`, `hadith_get_review`, `hadith_preview_reviews`, `hadith_commit_reviews`, `hadith_review_coverage`. Commit needs a key- and payload-bound confirmation (15 min), `ownerConfirmed`, and re-decides under the write lock; drafts only; rights `permitted` and every status step are people in the dashboard.
- Review focus: the stale rules (`hadithReviewResolve`, `hadithReviewOnHadithSaved`), the confirmation token (`hadithReviewToken`), the rights rules, and that no public module refers to reviews (a test scans for it).
- Review round 1 on #149: a batch writes each review once (conflicts otherwise; duplicate inspections handled); inspections are kept per content version and counted only while current, approvals only while their target is current (flags kept by the save hook, bypassed changes checked up to a bound); rights are granted or released only by the owner's action with a basis that is stored and re-checked (wording, source, references, content, source licence facts), and every change is in the history; the confirmation binds decisions, warnings and final records; coverage no longer multiplies a hadith listed several times in a book; a 100,000-review scale test with timings.
- Final fixes on #149: exact `unverified` counts (bounded checking, exact counting); resolved/rejected reviews lose a permission when their target changes, in one revision (no duplicate history revisions); a review records how many identical list elements existed and is unconfirmed when a new identical one appears.

### 2026-12-02 — Hadith Library: tabs, online reading, empty-package fix, relationships (P05H-25)

- Root cause of the 327-byte package: a published book record with no published hadiths was built, listed and accepted as a package (`docs/hadith/LIBRARY_ROOT_CAUSE.md`). Server: builder refuses it, manifest/serve expose only valid packages with real counts, migration v3 invalidates stored empty ones, migration v4 adds the published index for online feeds. App: parser refuses empty/mismatched packages with a typed, localized problem; empty installed packages are purged at start.
- Online reading: `hosting/admin/hadith-feed.php` (`hadith-books|book|entries|record|search`, published only) and `apps/mobile/.../data/online/hadith_online_source.dart`; `LocalFirstHadithRepository` reads installed first, online otherwise (`docs/hadith/ONLINE_READING.md`).
- Relationships: new kind `relationship` (`hosting/admin/hadith-relationship.php`), derived stable id, target resolvers for 13 types, publish gates, 4 draft-only MCP tools, dashboard tab, package/online-record inclusion, app «Related content» section (`docs/hadith/RELATIONSHIPS.md`).
- Review focus: `hadithAssemble`/`hadithManifest` guards, `HadithPackage._checkReadable`, the repository's installed-vs-online choice, that nothing approves or publishes, and that hadith revisions and editorial reviews are untouched (tests assert it).

### 2026-12-02 — #151 review round 1 (P05H-25)

- Leakage: `hadithRelationshipResolver` returns labels from published revisions only. Eligibility: `hadith_published_index.eligible` (rights) is the single rule for every feed; the index re-derives it when any source's right changes. Withdrawal: `hadith_package_members` + `hadithPackageWithdrawal()` (book_unavailable / hadith_withdrawn / rights_changed), manifest `withdrawn`, app removes withdrawn packages (`docs/hadith/WITHDRAWAL_POLICY.md`).
- Targets: tafsir registry, series `contentType` (dashboard) and visibility, narration relations to adhkar/hisn/merit, `targetLocator` for episodes. App: `openHadithRelationTarget` opens exact items; `HadithEntryList` + `hadith-position` remove the 5,000 cap.
- Production checklist: `docs/hadith/PRODUCTION_CHECKLIST.md`.

### 2026-12-02 — #151 review round 2 (P05H-25)

- Hisn: `hosting/admin/hisn-ids.php` (ids never positional; one-time idempotent migration of draft+published; ensured on dashboard save/publish); resolver and app by id.
- Withdrawal: manifest judges every package version (`hadithManifest`), embedded relationships/evidence recorded in `hadith_package_relationships`/`rel_source_ids` and judged (`relationship_withdrawn`); app `applyWithdrawals` is by book+version with a replacement notice.
- Ops: `hosting/tools/library-backup.php` (consistent backup + verification), `hosting/tools/hadith-rebuild-derived.php` + `hadithRebuildDerived()`; `hadithFeedMigrate`/`hadithPackageEnsureMembers` trust the tables that exist, not the migration record. Checklist updated.

### 2026-12-07 — App-wide redesign, first pass (branch `claude/gifted-hopper-wnlpc7`)

- Academy: ordered learning path and skip-by-exam (ACA-19, see `docs/academy/IMPLEMENTATION_TRACKER.md`).
- Shared surfaces in `apps/mobile/lib/core/widgets/madar_surfaces.dart` (night hero, tinted badges, cards, bars, section titles), coloured from the active theme so every brand palette and dark mode apply.
- Home: next-prayer hero with the day's five prayers (or a location prompt), «continue where you left off» row (Mushaf, current Academy lesson, radio), restyled tools grid. Prayer times: same hero, day stepper, one timetable card with the next prayer highlighted. Adhkar: «now» hero with progress, section grid with progress bars, tasbih card. Tasbih: today / all-time counts. Library: search field, radio banner, new tiles. Search: pill field, result filters, grouped result cards. Settings: statistics card, icons, quieter group headers.
- No new route, feed, permission or content; no religious text added or changed. New strings in AR and EN.
- Hadith: pill tabs and search field, the hadith of the day above the topics, topic cards with badges. Mushaf: centred surah title with a direct reading-settings button, recitation player as a floating card; page rendering and reading modes unchanged.
- Not done: no device or TalkBack check; dark mode not captured.

### 2026-12-08 — Redesign follow-ups from the owner's device check (branch `claude/gifted-hopper-wnlpc7`)

- One player style: the shared mini player (radio, recitation, lessons) is now the same floating card as the Mushaf's player; a live stream's big round button stops it.
- Prayer times: the day stepper's chevrons pointed the wrong way in Arabic (they already mirror; the code mirrored them twice). Home opens prayer times and Qibla with `push`, so Back returns to Home instead of the old prayer hub.
- Home prayer card lists sunrise with the five prayers.
- Page titles: app bar title style 20 sp (was headlineSmall, 24 sp, w800).
- Academy: one-time note that progress is kept on this device only, with the existing Google sign-in. Honest by design: it says saving to an account is not available yet (D-11 unchanged, no data sent).
- Evidence: `test/app/redesign_fixes_test.dart` (5; the Back test fails on the old `go` navigation), theme test updated to the new size; analyze clean; full `flutter test` passing.
- Not done: device, dark mode and TalkBack checks; a deep link straight to prayer times still has the prayer hub under it.

### 2026-12-08 — Owner's second device check: Academy, loader, logo, English (branch `claude/gifted-hopper-wnlpc7`)

- Exam «changed during your attempt» on start: production exams are stored fixed forms (`fixedForm`), which `academyExamBuild` refused with a 409, and the app showed every 409 as «changed». Server now serves and grades fixed forms (`academyExamFixedForm`, `academyExamGradeFixedForm`; held or unkeyed forms still refused); the app reports a refused start as «not available». `hosting/tests/academy_exams_test.php` covers order, no key in the attempt, pass/fail, feedback, partial/foreign/stale attempts and a held form. Not verified on the live host until deployed.
- Lessons: passing a lesson quiz completes the lesson (`completeLesson` from the quiz screen); with a quiz there is no manual button. Shared `MadarActionCard` for quiz, mark-complete and exam start. Practice panel tinted with a badge. Media: interface language only (fallback when only the other exists), no sizes. Exam names via `academyExamTitle`; lesson ids removed from track captions and exam lists.
- Loader: `MadarLoader` (`core/widgets/madar_loader.dart`, layers `assets/brand/loader-emblem.png` / `loader-orbit.png` cut from the approved logo): the emblem stays, a light runs along the orange orbit; still under reduced motion. Replaces every indeterminate spinner; determinate progress rings stay.
- Logo dots: the launcher/splash mark carried fragments of the cropped wordmark under the emblem (Android 12 splash, launcher, notification, web icons and favicon). Fragments erased; legacy and web icons regenerated from the cleaned mark (same crop, verified pixel-identical above the fragments). The old unrelated iOS icon is untouched (no iOS build).
- English: Settings choice rows put the label above the chips; Library tile subtitles get two lines. Tafsir sheet opens a tafsir in the interface language; in English with only Arabic tafsir configured it opens the verified English meaning (QuranEnc), Arabic tafsir one tap away. No text added or changed.
- Classification: no new route, feed, permission, public content or sitemap change; the fixed-form exam endpoint is the existing public `academy-exam`/`academy-grade` with the same no-key rule.
- Evidence: PHP suites pass; `flutter analyze --fatal-infos` clean; full `flutter test` 803 passing (new: `madar_loader_test.dart`, `tafsir_language_test.dart`, quiz-completes-lesson and media-language assertions). Screenshots checked in a test harness (AR/EN lesson, exam, loader, Settings, Library).
- Not done: device, dark mode and TalkBack checks; whether any production form has held items (then that exam stays «not available»).

### 2026-12-08 — Academy: three states, exam engine, owner editor (branch `ccr-0a7d7e74-4q7r2u`)

- Owner's brief: no review queue or approval stages in the Academy. Three states (draft, published, archived), schema v10 copies each legacy state to `academy_legacy_statuses` before mapping it; reviews and events kept read-only. Technical errors block, notes never do. Other sections' review systems untouched. `docs/academy/LIFECYCLE.md`.
- Exams: `academy-exam-runtime.php` (typed error codes, signed attempt ids pinned to the exam and form revision, idempotent grading in `academy_exam_attempts`, single/multiple select/true-false/ordering/matching, no key before grading). App: one message per code (no more «changed» for every refusal), resumable attempts kept on the device (`academy.examDrafts.v1`, allowlisted), structured answer cards.
- Dashboard: «الدروس والنشر» (publish, unpublish, archive, restore, JSON edit as a new draft), «الامتحانات» (held questions settled by the owner with a reason in a new form revision; pass mark stated by the owner; key self-test). Automatic imports never overwrite a person's revision; exam re-import keeps the owner's form or reports a conflict.
- Classification: no new public route or sitemap entry; the dashboard pages are private (owner/staff); the exam endpoints are the existing public `academy-exam`/`academy-grade` with the same no-key rule.
- Evidence: all hosting PHP tests pass (new `academy_exam_runtime_test.php`, `academy_editor_test.php`); `flutter analyze --fatal-infos` clean; full `flutter test` 810 passing.
- Not done: generic extraction fixes and the full Drive import as drafts (`docs/academy/EXECUTION_LOG.md` resume point); no browser check of the new dashboard pages.

### 2026-12-11 — Journeys: package imports, owner configuration, release records, staging (branch `claude/journey-imports-admin`)

- Spec gap work against main 2435044 (Universal Spiritual Journey Engine). Server only; no app change.
- Generic journey package (`madar-journey-package`, `hosting/admin/journeys-imports.php`): read and validate, preview (created/updated/unchanged/conflict, blocked reasons), confirmed commit as drafts in one transaction, replay-safe, import history, rollback (refused while newer drafts exist). Nothing is imported as published.
- Owner dashboard (switch `MADAR_JOURNEYS_ADMIN`, off): Manage view (availability on/off, home visibility and priority, offline, cover; details; session order; definition revisions and revert; release and withdraw records; event history) and Import view (upload, preview, confirm, history, rollback). Release needs every session approved and the owner's confirmation; a release record deploys nothing.
- MCP: 22 journey tools (was 13). New: validate package, preview/save package draft (token + `ownerConfirmed`), package history, missing references, search references, media availability, calendar edition preview, availability. No tool approves, releases, publishes or rolls back.
- Calendar edition preview with the app's tabular Hijri dates (PHP output matches the Dart code for 1440–1460) and owner corrections. Ramadan 1448 tabular: starts 2027-02-08, Eid 2027-03-10, the 60-day before phase from 2026-12-10.
- `hosting/tools/journeys-stage.php` writes catalog and released session files from a private copy of the database; `journeys-ramadan-v2.php --package` writes the Ramadan V2 package in the generic format.
- Evidence: all `hosting/tests/journeys*_test.php` pass (new `journeys_import_test.php` runs a synthetic third journey end to end); `php -l` clean. Ramadan package preview in an empty in-memory database: 97 sessions, no invalid rows, nothing blocked.
- Not done: the app does not read the staged catalog yet; session screen for calendar journeys; card countdown/phase; 9 of 17 block renderers; no browser check of the new dashboard views; nothing imported or released on the live host.
