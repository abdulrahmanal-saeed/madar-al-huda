# Academy implementation tracker

Resume point. Read this first, then continue from the first unfinished slice. Branch: `claude/modest-archimedes-rbvzjq`.

## Owner decisions
1. The Academy tab replaces «الصلاة» (the fourth tab) from the first release; the prayer pages keep their paths and open from Home.
2. Gated page until the owner switches the Academy on in the dashboard (off by default).
3. Import both ways: an extraction tool now, direct Drive import later (needs a Google service account from the owner).
4. Media stays on current Hostinger storage, with disk checks.

## Slices
| ID | Scope | State | Evidence |
|---|---|---|---|
| ACA-00 | Docs: registration, audit, IDs, tracker | REVIEW | this folder |
| ACA-01 | Academy tab replaces Prayer; gated page | REVIEW | commit `d067b96`; full Flutter suite 673 passing, analyze clean, private-content and policy checks clean |
| ACA-02 | Owner-only dashboard switch, audited | REVIEW | commit `91eefce`; `academy_settings_test.php` passing |
| ACA-03 | Schema, migrations, ID validation, migration CLI | REVIEW | `academy-model.php`, `academy-storage.php`, `academy-migrate.php`; `academy_storage_test.php` passing; CLI preview/apply/backup run on a scratch DB. Items are generic kind/id revisions (lesson, quiz, question, activity, flashcard, source, exam) rather than one table per kind |
| ACA-04 | Import engine (dry run, idempotent, rollback) | REVIEW | `academy-import.php` (package format `academy-package/1`, preview=rollback, strict mode, quarantine, history, export); `academy_import_test.php` passing. Tool-side JSON schema file deferred to ACA-06 |
| ACA-05 | MCP tools | REVIEW | `academy-agent.php` (12 tools), registered in `agent.php`; `academy_agent_test.php` passing with hadith/fiqh/articles/limits/media agent tests; `docs/academy/MCP.md`. Update tools folded into import via `baseRevision` |
| ACA-06 | Docs extraction tool and pilot | REVIEW | `tool/academy/extract_docs.py`, `test_extract.py` (8 tests, PHP cross-check), `docs/academy/EXTRACTION.md`. Articles and quizzes parsed; activities/flashcards/evidence reported as unparsed. FND pilot only (quiz format verified on a real file); INT/ADV pilots not done |
| ACA-07 | Review workflow and publication gates | REVIEW | `academy-review.php`, schema v2 (reviewer name, qualification, publication log); `academy_review_test.php` passing (forbidden transitions, stale hash, roles, withdrawal); `docs/academy/REVIEW_WORKFLOW.md`. Dashboard screens come with ACA-09 |
| ACA-08 | Published feed and online exam grading | REVIEW | `academy-feed.php` + routes; `academy_feed_test.php` passing (leak tests, exam build/grade, pinned revisions, HTTP statuses); `docs/academy/FEED.md`. Found and fixed in ACA-07 code: kinds without source roles (exam) could never reach approved. Not done: per-IP rate limit on exam endpoints |
| ACA-09 | Admin UI | REVIEW | `academy-admin.php`, `academy-admin-view.php`, index/governance wiring; `academy_admin_test.php` (permissions, import token flow, review/publish/withdraw through the dashboard, render of every tab per role, escaping); all hosting tests pass; `docs/academy/ADMIN.md`. Not looked at in a browser; no record editor yet (content comes via packages); media tab is read-only |
| ACA-10 | Flutter data layer | REVIEW | `features/academy/{domain,data}`: models parsed defensively, `PartitionedLibrary` generalised (feedName, cache prefix, depth 3; library behaviour unchanged and its test passes), `AcademyUserStore` (`academy_user.db`: progress, positions, activities, attempts pinned to question revisions, review cards, achievements, certificates, JSON export/restore all-or-nothing, corrupt file set aside), `AcademyExamService` (online build/grade, classified failures), providers. Tests `academy_data_test.dart`, `academy_user_store_test.dart` with synthetic fixtures; `flutter analyze --fatal-infos` clean, format clean, gen-l10n no diff, full `flutter test` 693 passing, plus the managed-release flag mode for `test/app` and `test/features/academy`. No `storageAllowList` change: no new SharedPreferences keys (reading settings arrive with ACA-11). Not run: device, web build, APK |
| ACA-11 | Flutter UI | REVIEW | Academy home (continue card + level cards with progress), level, track and lesson screens (`/academy/level/:level`, `/academy/track/:level/:track`, `/academy/lesson/:id`); lesson shows blocks in the learner's language (other language as fallback; unknown block types skipped), adjustable text size (`academy.textScale.v1`, in `storageAllowList`), resumable reading position, completion, previous/next. `academy_screens_test.dart` (10 tests, synthetic content); analyze clean; full `flutter test` 703 passing; gen-l10n no diff. Not done: audio/video (needs ACA-16 media matching), sources and related-links panels (ACA-17), quiz/activities (ACA-12), visual check in a browser or on a device. The ten track names (AQD=Creed … USL=Principles of jurisprudence) and the three level names are my reading of the ID codes: owner to confirm the wording |
| ACA-12 | Assessment engine | PARTIAL / REVIEW | Done: lesson quiz screen (offline, marked from published keys, options shuffled with ids kept, true/false keeps order, attempt saved pinned to question revisions, breakdown by skill, retry); online exam screen (start, answer, server grading, result recomputed locally as `score >= passMark`, breakdown by level and track, attempt saved on the device; offline/unavailable/rejected messages); entry points (lesson → quiz, level page → its exams, home → ACADEMY-FINAL). `academy_assessment_test.dart` (6 tests, synthetic); analyze clean; full `flutter test` 709 passing. **Not done:** (1) activity engine: the published feed has no activity section and the extractor does not parse activities yet, so there is nothing real to render and nothing was invented; (2) question types matching/ordering/short_answer: the quiz reports and leaves them out instead of marking them; (3) placement test stays disabled (no approved bank); (4) no device/browser check |
| ACA-13 | Spaced repetition (shared logic only) | PARTIAL / REVIEW | `lib/core/learning/spaced_review.dart` (`ReviewSchedule`, day-based due rule) extracted from `hadith_review.dart`, which keeps its public API and its six-step ladder (`[1,3,7,14,30,60]`); `features/academy/domain/academy_review.dart` (`[1,3,7,14,30]`, a miss resets to step 0 and counts a lapse, daily session of 5); `AcademyUserStore.syncLessonCards` / `recordReview` / `dueCards` (whole-day rule). Tests: `spaced_review_test.dart`, store review tests; hadith suites unchanged and passing; full `flutter test` 717 passing, analyze clean. **Not done:** no flashcards are published (the feed has no flashcard section and the extractor does not parse them), so there is no review screen, no wrong-answer link back to the lesson and no reminders; those wait for data | 
| ACA-14 – 17 | Activities, exams, spaced repetition, certificates, offline, media manager, relationships | TODO | |
| ACA-18 | QA, security review, release notes, deployment plan | TODO | |

## Needs the owner
- Google service account for direct Drive import.
- Free disk quota on Hostinger for the videos.
- Named scholarly and language reviewers.
- Review of the English strings (the English academy subtitle is new copy; the Arabic tagline is the owner's).
- Turning the switch on; merging; deploying.

## Environment notes
Flutter is not preinstalled in the cloud container: Flutter 3.50.0 was installed from the official archive (checksum verified) into `/opt/sdk-flutter`, with `PUB_CACHE=/opt/sdk-flutter/pub-cache`.
