# Academy architecture fix and content import: execution log

Branch `ccr-0a7d7e74-4q7r2u`. Owner's brief of 2026-12-08: «Madar Al-Huda Academy — Complete Architecture Fix & Content Import».
Updated after each batch. A phase is marked done only with its evidence.

## Resume point

Read this section first. Next step: the owner merges PR #244 (code only, publishes nothing); then a fresh extraction of every level
(the stored error report predates the current extractor), then the rest of Phase 3 for what still fails, then Phase 6 (import everything as drafts through
MCP, after the PR is merged and deployed so the live server has the three-state model and the owner-edit protection).
Code, tests and docs of Phases 2, 4, 5, 8 and 9 (server and app parts) are in this branch.

## Baseline from the live server (2026-12-08, before any change, read through MCP)

| | FND | INT | ADV | Total |
|---|---|---|---|---|
| Planned lessons | 80 | 121 | 159 | 360 |
| Imported | 80 | 69 | 1 | 150 |
| Published | 80 | 28 | 1 | 109 |

- Exams: 18 forms stored. ADV-AQD-EXAM has held items Q02, Q08, Q12, Q18, Q19; FND-HAJ-EXAM was a draft; ADV-FINAL not
  imported; ACADEMY-FINAL not in the inventory.
- Error report: 446 extraction and 101 classification problems. Main causes: review documents counted as "line not placed",
  activity headers not found, quiz lines with "fewer than two options read" or "no answer found", ADV lessons with "no evidence
  entries".
- No import grant is active: MCP commits need `ownerConfirmed=true` per call.

## Phases

| Phase | State | Evidence / what is left |
|---|---|---|
| 1 Audit | done | Live baseline above; code audit of import, extraction, exams, feed, dashboard, MCP and app. Cause of «تغيّر الاختبار أثناء أدائك»: every refused start (409) was shown as «changed»; held or unkeyed forms were refused without a reason. |
| 2 Lifecycle | done | Three states, migration v10 with the legacy states copied first, review queue and approval stages removed, technical errors vs notes. `LIFECYCLE.md`; `academy_review_test.php` (lifecycle and migration). Other sections untouched. |
| 3 Content engine | in progress | Found: the stored error report is **stale**. A fresh `academy_drive_extract` of INT-PUR-04 reads its quiz (5 questions) and cards (3) that the report still lists as failing; only the activity blocks. Done: review-record and script problems are warnings, not errors (`ACADEMY_OPTIONAL_NOTE_PARTS`); an unreadable or missing activity no longer blocks a lesson: kept as written internally, reported, document left unmarked (`ACADEMY_DEFERRABLE_PARTS`). Tests: `academy_lesson_complete_test.php`, `academy_admin_test.php`. Left: structured parsers for the remaining activity layouts (e.g. "I01: … Key HB. E03. Correct: … Retry: …" matrix items), evidence layouts reported as "no E## entries" (re-check after a fresh extraction), exam papers with ordering/matching. ACADEMY-FINAL: its Drive folder holds only 04 Question Bank, 05 Coverage Matrix, 06 Evidence, 07 Review, 10 Tracker; there is **no exam paper (01/02) and no answer key (03)**, and the folder is not in the scanned inventory. It cannot be imported as a fixed form until the owner adds those documents (nothing is invented). |
| 4 Exam engine | done (code) | `academy-exam-runtime.php`: typed error codes (AR/EN messages in the app), attempts pinned by a signed attempt id, idempotent grading (`academy_exam_attempts`), all types (single, multiple select, true/false, ordering, matching), keys never sent before grading, held/unkeyed questions refused with ids. App: resume an attempt (`academy_exam_drafts.dart`), structured answers, one message per error code. Tests: `academy_exam_runtime_test.php`, `academy_exams_test.php`, `academy_feed_test.php`, app `academy_data_test.dart`, `academy_assessment_test.dart`, `academy_exam_drafts_test.dart`. Live exams still held until the owner decides (Phase 5 tools) or the Drive documents change. |
| 5 Dashboard | done (first pass) | Tabs: الدروس والنشر (no review tab), الامتحانات (new). Lesson page: technical errors, notes, Drive links, publish/unpublish/archive/restore, JSON editor (new draft). Exam page: questions, keys (owner only), held/excluded status, the owner's decision per question with reason, pass mark, key self-test. `academy-editor.php`; `academy_editor_test.php`, `academy_admin_test.php`. Not done: a structured (non-JSON) lesson editor; students/certificates sections (progress stays on the device by design, D-11). |
| 6 Drive import | not started | After deploy: fresh scan, extract per level, bulk preview, commit as drafts with `ownerConfirmed=true`; exams with `academy_exam_import`; media. Nothing is published. |
| 7 AI verification | not started | Warnings stored on each item (`warnings`), shown as notes. |
| 8 Data protection | done (code) | Deploy snapshot; nothing deleted (archive only); an automatic import never overwrites a person's revision (quarantined conflict); exam re-import keeps the owner's form or reports a conflict; nothing auto-published (MCP has no publish tool). |
| 9 Tests | done for the code above | All `hosting/tests/*_test.php` pass; `flutter analyze --fatal-infos` clean; full `flutter test` 810 passing. |
| 10 Deployment | pending | Draft PR; merge → admin deploy (schema v10 on first request). Content import afterwards. |
| 11–12 Acceptance, final report | pending | With numbers read from the live server after the import. |

## Batches

1. 2026-12-08 — lifecycle, exam engine, dashboard editor, data protection, docs. Commit `b54a76d`, draft PR #244.
2. 2026-12-08 — extraction: optional-document notes as warnings, activities deferred instead of blocking; ACADEMY-FINAL and stale-report findings.
