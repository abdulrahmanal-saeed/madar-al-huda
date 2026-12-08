# Academy architecture fix and content import: execution log

Branch `ccr-0a7d7e74-4q7r2u`. Owner's brief of 2026-12-08: «Madar Al-Huda Academy — Complete Architecture Fix & Content Import».
Updated after each batch. A phase is marked done only with its evidence.

## Resume point

Read this section first. Batches 1–12 are merged and deployed (batch 12: PR #249). After batch 12, INT-ETH-11,
INT-ETH-13, INT-ETH-14 and INT-QUR-11 were imported as drafts (57 records, job `job-20261208-134527-f4579a41`).
From the owner's brief of 2026-12-08 (afternoon) the content work (Drive corrections, lesson, media and exam imports)
belongs to another assistant; this branch only does code: (0) the production backup failure, (1) the activity engine
and backfill tool, (2) the AI extraction fallback, (3) the visual lesson editor. No bulk import runs from here.
Batch 13 is the backup fix. Nothing is published.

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
| 6 Drive import | in progress | Batches 3, 5 and 7: INT 93 and ADV 20 lessons saved as drafts in this run (see batches). Batch 3: 34 INT lessons saved as drafts (job `job-20261208-051627-c0a565c7`: 290 records created, 88 updated, 0 quarantined, nothing published). The other 50 changed INT lessons and most ADV lessons wait for the generic readers (batch 4). ADV-AQD-02/03/04 have no quiz or card document in Drive. |
| 7 AI verification | not started | Warnings stored on each item (`warnings`), shown as notes. |
| 8 Data protection | done (code) | Deploy snapshot; nothing deleted (archive only); an automatic import never overwrites a person's revision (quarantined conflict); exam re-import keeps the owner's form or reports a conflict; nothing auto-published (MCP has no publish tool). |
| 9 Tests | done for the code above | All `hosting/tests/*_test.php` pass; `flutter analyze --fatal-infos` clean; full `flutter test` 810 passing. |
| 10 Deployment | pending | Draft PR; merge → admin deploy (schema v10 on first request). Content import afterwards. |
| 11–12 Acceptance, final report | pending | With numbers read from the live server after the import. |

## Batches

1. 2026-12-08 — lifecycle, exam engine, dashboard editor, data protection, docs. Commit `b54a76d`, draft PR #244.
2. 2026-12-08 — extraction: optional-document notes as warnings, activities deferred instead of blocking; ACADEMY-FINAL and stale-report findings.
3. 2026-12-08 — import: INT preview of 84 changed lessons (34 importable); the 34 committed as drafts. Found: another MCP key
   (`mcp-key:2`) runs import jobs at the same time, which locks the database; steps retried one at a time.
4. 2026-12-08 — extraction: generic block readers for quizzes and cards (`academy-extract-generic.php`, same in
   `extract_docs.py`), used only when the layout readers leave a document unread, so documents that already import are
   unchanged (parity: 136 cases). They read one-line questions (`Q01 O1 | … | prompt A …; B …. Key A.`), option lines
   (`a: … b: …`, `A — …`), keys (`Key A`, `answer_key=A`, `المفتاح A`), labelled feedback, summary keys (checked), and cards
   as `R01 … | front | back`, `أمام: … خلف: …` or `وجه / Front:` lines. A lesson title written beside the lesson id on the
   first article line is read when no line has the Title style (11 INT lessons were quarantined for a missing title).
   Option id grammar accepts a single lowercase letter (`a`), as the ADV quizzes write it (ids are never renamed).
   Tests: `academy_extract_generic_test.php`, parity cases.
5. 2026-12-08 — import: INT preview rerun after batch 4; 59 more INT lessons committed as drafts. Still blocked:
   INT-AQD-02..06, ETH-11..15, HAD-02, PUR-09..12, QUR-09..11, SAL-01, SAL-06 (quiz layouts, missing titles, INT-ETH-11
   has no English article, evidence variants), listed in the error report.
6. 2026-12-08 — exams: dry runs. INT-HAD-EXAM Q17 needs the owner's decision. Still not importable as fixed forms:
   ADV-QUR (Q21), FND-FINAL (key layout), INT-FINAL (separate-form `A —` options and key), ADV-FST/HAD/HAJ/SAL/USL (a key
   only, no paper), ACADEMY-FINAL (no paper), ADV-AQD-EXAM (held questions, owner's decision).
7. 2026-12-08 — ADV: 19 lessons committed as drafts. Extraction for the ADV layouts (see `DRIVE_INTEGRATION.md`, batch 7
   layouts): one-line `؛` options, bare keys, `Answer key`/`Evidence:` lines, back-only and question-answer cards, the
   combined assessment file without headers or with an appended revision, `E01/S01` evidence. Tests: generic cases 8–11,
   splitter cases, parity 158 cases.

### Batch 8 — ADV drafts (2026-12-08)

54 ADV lessons committed as drafts (job `job-20261208-100532-b3ce20cb`). Blocked lessons stay listed in the error report:
quiz layouts, flashcards declared but not written (ADV-ZAK-09..15), ADV-AQD-02 title.

### Batch 9 — concurrency and exam layouts (2026-12-08)

- SQLite in WAL mode with a 10 s busy timeout; Drive reads happen outside write transactions; each import/scan job step
  holds a 120 s lease (`academy_import_jobs.lease_until`, migration 11), so two workers never step the same job, and a
  second caller gets `busy` instead of "database is locked". Test: `hosting/tests/academy_concurrency_test.php`.
- Exam names: "Questions AR-EN", "Exam Questions", "Student Assessment AR EN", "Course Exam", "ورقة الطالب",
  "امتحان المسار"; names carrying AR and EN are one bilingual paper; Results/Certificate specifications; any other
  document with the exam id is `exam_other` and is placed by its content.
- Combined paper + key (ADV-ETH-EXAM) split at the key heading; printed option ids (`EXAM-Q01-a`) are stable ids apart
  from the display letter; keys in item headers (`correct=b`, `key b`, `EXAM-Q01-b`); `answer_key=`, `الإجابة / Key|Answer`;
  `صواب|صحيح / Correct`, `خطأ / Incorrect`, distractor feedback, alternating AR/EN feedback; short keys
  (`Q01=b, …`, `Q01:B، …`, `b, c, a …`) checked against every item; «انتهى الاختبار / End of assessment».


### Batch 10 — finals layouts and owner items (2026-12-08)

- Separate AR/EN forms now read heading ids, "type | points" lines, `A.` / `A —` / Arabic-letter options, `P01.` items,
  section lines (`Name | AQD`), and keys given as `الإجابة: C (EXAM-Q001-O03) — text` / `Answer: …` (single, ordering
  `D (…) ؛ C (…)`, matching and classification `P01 → C (…)`) or as a header `| O02 | Display: B` with
  `الإجابة العربية:` / `Answer EN:`. The display letter is the form's option id; the stable id from the key is kept
  beside it (`answerIds`), never assumed to equal it. Every repeated answer text is checked against the option in both
  languages; ordering lists every option once; matching answers every item; classification may reuse a category.
  Scoring stays all-or-nothing per question. Classification is served as matching with `format: classification`.
- `17 / Seventeen`: a numeral is the Arabic side when the English side spells it out (ADV-QUR-EXAM-Q21).
- **Owner action — INT-HAD-EXAM-Q17.** The learner paper (`1kJTOBLs9S4ONMKHTQWLt-EbDXCOLz2ayjSoJuDFjAfs`) has
  the prompt «A→B→C→S وY→D→C→S؛ بالنسبة إلى A؟» and then the line «A. and Y converge at C, same Companion S? A متابعة
  قاصرة / partial»: the start of the English prompt became option A. The original quiz item INT-HAD-08-Q04
  (`1E2tEZRkcl9Tegqp166ZhaoX_X9Z-hKxHcRbOKJVH07c`) reads: prompt AR as above, prompt EN «A and Y converge at C, same
  Companion S?», options A «متابعة قاصرة / partial», B «تامة / complete», C «موضوع / fabricated», key A. The connector
  cannot edit the file and the importer does not rewrite exam text, so the exam stays unimported until the paper
  line is corrected in Drive (English prompt on its own line, then `A. متابعة قاصرة / partial`).

### Batch 11 — one-paragraph lesson quizzes and written alternatives (2026-12-08)

Read against the ten INT quiz documents named in the brief (local check only, nothing copied into the repository):

- Generic quiz reader (PHP `academy-extract-generic.php`, Python `extract_docs.py`, parity cases added): the full id in
  brackets after the short one (checked to be the same id), an `ar | en` skill closed by `•`, a topic tag after the
  skill, options closed by full stops after the prompt's question mark (`A … . B … . C …`, letters in order only),
  `Key Q01-B`, the key repeated for the English feedback (`المفتاح A … Key A …`, both must agree), a key with no full
  stop kept as the subject of its sentence, evidence closing the feedback with its source (`E02, Bukhari 6014` →
  evidence + `locator`), a production note after the evidence (`; media asset X; …` → internal `note`, `media`),
  closing notes after the last question, the pass mark in the closing note (`النجاح 4 من 5`), and summary keys
  `مفتاح نهائي` / `المفتاح الثابت` / `مراجعة المفاتيح`.
- Script, not position, names the language: an option written English first (`importance … / عظم …`) and an English
  skill word (`recall`) go to the English side. A run of Arabic words read into the English prompt is a problem.
- `Q05-T`: a written alternative of an item that needs approved media. Stable id `<lesson>-Q05-T`; the quiz keeps five
  items (`questionIds`) with `alternatives: {Q05: Q05-T}`. The feed serves Q05-T in Q05's slot until Q05 is marked
  `mediaReady`; never both. An item whose media is not ready never enters an exam pool.
- When the layout readers cannot read a quiz, the generic reading is used if it reads every question's options and key,
  so the problems name the real gaps. Real gaps found (owner action, nothing invented): INT-AQD-04-Q04 and Q05 and
  INT-HAD-02-Q06 have no English prompt in the source document.
- Local readings after the change: INT-ETH-11, INT-ETH-12 (13–15 share its layout), INT-QUR-09, INT-QUR-10 and
  INT-QUR-11 read with no problem; INT-AQD-04 and INT-HAD-02 stop only on the missing English prompts above.
- Exam answer keys: an unlabelled paragraph after a text field (evidence, explanation, feedback, context) continues
  that field, e.g. a quoted wording on its own line under `الدليل:`. After an answer or identity line it is still a
  problem. This was the only thing stopping FND-FINAL's key (Q061–Q067); locally its key now reads 80 keys, no problem.
- Exams imported as drafts through MCP in this batch (dry run, then `ownerConfirmed=true`): ADV-FST, ADV-HAD, ADV-HAJ,
  ADV-SAL, ADV-USL, ADV-ETH (combined document, `COMBINED_DOCUMENT` noted) and ADV-QUR (25 questions, pass 20/25).
- INT-FINAL imported as a draft (100 questions, 100 keys, pass 80/100, no problem in the extraction report).
- ACADEMY-FINAL (its folder now holds 01–10, including both papers and the key): the key header `ID | B | ID-O01`
  gives the display letter and the option's full stable id (kept as written); under a key with no labelled field the
  unlabelled paragraphs are the explanation (language by script) and `راجع / Review <lesson>:` lines the feedback,
  naming the lesson. The pass mark may be written as a total and a proposed pass in one sentence (`الدرجة 100 والنجاح
  المقترح 80` / `Total 100; proposed pass 80`). Locally the key reads 100 keys, no problem. The documents are marked
  «COMPLETE TEXT DRAFT — NOT FOR ADMINISTRATION» and the pass mark as proposed: stored as a draft only, the owner decides.


### Batch 12 — remaining finals, INT lesson imports, cards, evidence and combined articles (2026-12-08)

- Batch 11 merged and deployed (PR #248). Exams stored as drafts through MCP (extract, dry run, `ownerConfirmed=true`):
  FND-FINAL (80 questions, 64/80), INT-FINAL (100, 80/100), ACADEMY-FINAL (100, 80/100; documents marked «COMPLETE
  TEXT DRAFT — NOT FOR ADMINISTRATION», pass mark written as proposed). Exams stored: 32 of 33. INT-HAD-EXAM still
  stops on Q17 (prompt missing in one language; the paper's numbered prompt does not match the bank): owner's Drive
  correction needed. Nothing published.
- Ten INT lessons previewed. Imported as drafts: INT-ETH-12, INT-ETH-15, INT-QUR-09, INT-QUR-10 (63 records; the
  activity of each is deferred and kept internally, as for every lesson). Stopped by source gaps (owner action):
  INT-AQD-04 Q04/Q05 and INT-HAD-02 Q06 have no English prompt.
- Cards: when a layout reader reports a problem, a complete generic reading with more cards is used (INT-ETH-13/14
  wrote `ظهر / Back:` on the first card only and `ظهر:` after it). Evidence ids closing the back (`… E01,E05.`) are
  the card's evidence. New generic form `front؟ front? back` with no labels, and `Front:` / `Back:` inside one side
  (INT-QUR-11). PHP and Python in parity.
- Evidence: full-id entries with hyphenated source codes (`<lesson>-E01 / SRC-Q42-11 — …`), an entry after a short
  lead-in (`استكمال المقابلة • date • <lesson>-E05 / SRC-x. …`), and a link on its own line after an entry belongs to
  it (INT-AQD-04: six entries read locally).
- One document holding both articles (`Lesson AR EN`, INT-ETH-11): with no separate English article, it is split at
  the title before the second `<lesson> | …` id line, each part checked to be in one script; otherwise nothing is
  split. Parity cases and a drive-import test added.

### Batch 13 — production backup failure (2026-12-08)

- Symptom (owner, through the other assistant): ADV-AQD-02 previews cleanly (`job-20261208-151232-f5d8e9d9`:
  importable, 10 records), but the commit fails twice with «The backup could not be written (SQLSTATE[HY000]: General
  error: 10 disk I/O error); the import was not started». Last good import: `job-20261208-151127-80f96460`.
- The PDO error carries only the primary code (10, SQLITE_IOERR); the cause cannot be read from it. No server access
  from this session other than MCP, so a read-only diagnostic tool comes first: `academy_storage_health` (database,
  WAL, SHM, journal: size, mode, owner; free space; `quota` and `df` where the host allows them; process file-size
  limit; temp folder; snapshot and media folders; optional `quick_check` of the live file and the newest snapshot;
  optional trial snapshot with each method, checked and deleted).
- The snapshot is made robust against each candidate cause without disabling it: one at a time (lock file), written
  to `.partial` through a separate SQLite3 connection with a busy timeout, VACUUM INTO with `temp_store = MEMORY`
  (no system temp folder), the online backup API as the second method, the copy switched to a single self-contained
  file, opened and checked (`quick_check`, tables, rows) before it is renamed into place, old snapshots pruned only
  after that (or before, oldest first, when the free space is short, always keeping the newest). Failures now name
  the extended SQLite code of each method (e.g. SQLITE_IOERR_WRITE (778)).
- Tests (synthetic): WAL database with rows only in the WAL and a concurrent reader, restore drill in an isolated
  folder (integrity_check, every row, byte-identical, writable, back to WAL), both methods, fallback, broken file,
  lock held by another process, stale partials, diagnostics returning no content.
- PR #251 merged. Its deploy stopped on the server at the deploy's own pre-deploy snapshot (`php -r … VACUUM INTO`,
  exit 255, before any file was replaced, so production kept the previous code): the same copy that fails for the
  import fails over SSH too, which rules out a web-server-only cause. The deploy keeps a full database copy in
  `backups/admin-ci.*` on every run and never removed one. Follow-up: the deploy prints a storage report (df, inodes,
  quota, file-size limit, database/WAL/SHM sizes, folder sizes, snapshot count), keeps the newest three deploy
  snapshots and prints the SQLite error if the copy still fails.
- Retention follow-up (#254): the remote shell has no `/dev/fd`, so the pruning loop now reads from a plain pipe.
- **Deploy run 48143601876 (2026-12-08):**
  - **Before:**
    - 43 deploy snapshots (about 330–366 MB each), with `backups` at about 14.4 GB.
    - The other large folders: `library-media` 6.9 GB, `academy-media` 5.6 GB, `stories-archive` 3.0 GB, `academy-backups` 1.8 GB.
    - The database was 380 MB.
    - The shared filesystem showed 50% used and 54% of inodes. `quota` is not installed, and `ulimit -f` is unlimited.
  - **Pruning:** 40 snapshots removed and 3 kept. `backups` is now 840 MB, and 13.5 GB was freed.
  - **After pruning:** the same `VACUUM INTO` snapshot that had failed now succeeded ("Private backup created"), and every health check passed.
  - **What this shows:** the copy fails while about 32 GB of the account's private storage is used and succeeds once it is under 19 GB. That fits an account storage limit that `df` does not show, because `df` reports the shared disk. The host does not print the limit itself, so this is the strongest evidence available from the deploy shell.
  - **Remaining check:** `academy_storage_health` with `check=true, probe=true` exercises the import's own backup path (the PHP process behind the web server). Run it before the next import commit.

### Batch 14 — activity engine, open activities and backfill (2026-12-08)

- **Canonical activity, schema 2** (`academy-activity.php`, [ACTIVITIES.md](ACTIVITIES.md)):
  - Types: 12 automatically checked and 17 open, research and reflective.
  - `gradingMode`: automatic, self-assessed or ungraded.
  - `completionMode`: submit answer, complete interaction, view model answer, or mark complete.
  - Content: blocks, prompts, a model answer (whole and per prompt), and accepted alternatives.
  - Server validation: automatic grading needs a complete key to known targets, and open types are never automatic.
  - Provenance is stripped from the feed.
- **Generic open reader** (PHP and Python in parity, 4 new synthetic cases, 173 parity cases in all):
  - When the structured reader stops, the activity is kept as written and ungraded. It is no longer deferred.
  - The lesson's warnings say why it stopped and which reader then read the activity.
  - A declared graded type with no key stays open, with `declaredType` and a warning.
- **`academy_activity_backfill`** (MCP):
  - Dry run with a token; commit with the token and `ownerConfirmed`.
  - Takes a verified snapshot before writing.
  - Missing-only by default, or selected lessons or a prefix (at most 100 lessons).
  - Optionally re-reads the lesson's documents from Drive, read-only, before any write.
  - Idempotent. A person's edit is reported as a conflict.
  - Drafts only. The lesson, its publication state and learner progress are untouched.
  - Diagnostic codes `SOURCE_NOT_FOUND` and `PARTIAL_EXTRACTION`.
- **App:**
  - Open activities show their text as written (headings, paragraphs, lists, quotations, tables) with one answer box per prompt.
  - Answers are saved on the device after a short pause and restored when the learner comes back. A private activity keeps only that it was done.
  - Model answer on request, then done.
  - Fill in the blanks is checked against the key and the accepted alternatives, with spelling variants folded.
  - Works right to left and left to right, with language fallback, screen-reader headings and live regions.
- **Blocked:** the backfill must not run in production until imports are safe again (batch 13; PR #252 awaits the owner's decision).

### Batch 15 — AI extraction fallback (2026-12-08)

- **Hybrid pipeline:** the deterministic parsers run first, and an AI reading is offered only for a part they cannot read (activity, flashcards, quiz). The Academy works with no AI provider at all. See [AI_EXTRACTION.md](AI_EXTRACTION.md).
- **Manual mode** (dashboard lesson page and MCP `academy_ai_source` / `academy_ai_submit`):
  - The source is read from stored lines or from Drive, read-only.
  - A prompt is generated with the source between markers.
  - The pasted JSON is validated and diffed against what is stored, then previewed.
  - Saving needs the token and a confirmation. It takes a snapshot first and saves drafts only.
- **Source preservation:**
  - Every learner-facing text must appear in the source.
  - A key needs a source excerpt that names it.
  - State and internal fields are refused.
  - Provenance is kept on the record: source hash and revision, parser and schema versions, method, provider and model. It is never served.
- **Automated mode (optional):**
  - Providers: OpenAI-compatible (OpenAI, DeepSeek, local servers), Anthropic and Gemini.
  - Settings live in private storage or the environment; the key is never shown or logged.
  - Daily call and input limits, a timeout, retries with backoff, and a response cache.
  - Never called inside a transaction.
- **Diagnostic codes:** all 12 from the brief.
- **Refactor:** the lesson's Drive sources are now read by `academyDriveLessonSources`, which the importer and the fallback share.

### Batch 16 — visual lesson editor (2026-12-08)

- **New "محرر الدروس" tab.** One page per lesson, with these sections: general, article, evidence, research, quiz, cards, activities, media, student preview and revisions. See [EDITOR.md](EDITOR.md).
- **Every save is a draft revision.** It runs in one transaction, keeps fields the editor does not show, and never renames an id. New records take the next free id.
- **Concurrency:** base revisions are sent with the form. A record saved by anyone since then refuses the whole save, and what was typed is shown again.
- **Bilingual fields:** each field has an Arabic (right to left) and an English (left to right) box.
- **Errors and warnings** are shown inside the lesson.
- **Restore:** an earlier revision is restored as a new draft.
- **Student preview** shows no answer keys.
- **Only three states:** draft, published and archived. There is no review step. Publishing stays a separate owner action on the publish panel.
- **Permissions:** saving and restoring are owner-only and audited. Other roles see the editor read-only.

### Batch 17 — readiness distinctions (2026-12-08)

- **New per-level counts in `academyReadinessReport`** (the MCP `academy_readiness_report` and the dashboard «مركز المتابعة» table):
  - not imported and incomplete;
  - complete but still a draft;
  - published with draft changes not yet published;
  - lessons with technical errors (previously always 0);
  - lessons without an activity;
  - lessons with missing media;
  - lessons with unresolved references.
- **Lesson ids for each case** are listed in `lessons`. This includes activities that the source calls graded but gives no key for.
- **Dashboard:** each list links to the lesson in the visual editor.
- **Tests:** `academy_lesson_editor_test.php` covers every distinction with synthetic lessons.

### Batch 18 — backup probe as a job (2026-12-08)

- **Symptom:** `academy_storage_health` with `probe=true` timed out after 60 s in the MCP client. The trial file had
  reached 353 MB (database about 380 MB) and was still being written. The probe then finished and cleaned up on the
  server, but its result was never returned because the probe stored nothing.
- **Change:**
  - `probe=true` now starts a probe job and answers at once with `probe.jobId`.
  - `method` (`vacuum` or `online`) limits the job to one method.
  - `probeJob` alone reads the job: queued or running (with `bytesWritten` against `databaseBytes`), then done with
    each method's result.
  - The job's state is a JSON file in `academy-backups/probe-jobs/`, not a database row.
  - The work starts after the answer is sent on PHP-FPM or LiteSpeed (`fastcgi_finish_request` or
    `litespeed_finish_request`), otherwise at the end of the request (`runsAfterAnswer: false`).
  - A worker the host stopped is recorded as `interrupted` and not retried, its trial file is removed, and the job
    resumes with the methods left. A busy backup lock leaves the job queued with the reason.
  - `academyBackupProbe($db, $method)` (synchronous) stays for scripts and tests.
  - Details: [MCP.md](MCP.md#backup-probe-job).
- **Unchanged:** the database and the existing snapshots are never touched, every trial file is removed, and no
  content, rows, paths or secrets are returned.
- **Tests (synthetic):**
  - `hosting/tests/academy_backup_probe_test.php`:
    - one method or both;
    - the start copies nothing;
    - a later read gets the result;
    - no second run and no takeover of a live worker;
    - progress while running;
    - a dead worker settled and resumed;
    - a stray probe file swept;
    - a busy lock queued, then resumed;
    - a separate PHP process whose probe ran at shutdown and was read afterwards;
    - refused ids and methods;
    - old jobs pruned;
    - `PRAGMA data_version`, content hash and snapshot hash unchanged;
    - job files 0600.
  - `academy_backup_test.php` and `academy_drive_agent_test.php` were updated, including the MCP argument rules.
  - Mutations that remove the settle, the sweep, the job claim or the trial-file removal each make the new test fail.
- **Not verified:**
  - The early answer on the live host (PHP-FPM or LiteSpeed). The container had no PHP-FPM, so only the CLI
    fallback (`runsAfterAnswer: false`) ran.
  - Whether the host stops a long worker after the answer. If it does, the job reports `interrupted` for that
    method.
- **Classification:** private admin MCP tool only. No public route, feed, sitemap or content change.
- **MCP clients:** the tool's schema changed (`method` and `probeJob`), so `serverInfo.version` changes. Refresh
  cached connectors after the deploy.
