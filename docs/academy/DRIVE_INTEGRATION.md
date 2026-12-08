# Drive integration guide (CMP-05)

The Academy reads the owner's Google Drive **read-only**, through a Google service account. Nothing here writes to Drive, publishes content or approves anything.

## What it does
- **Scan** a folder tree: folders, Docs, MP3/MP4, images, PDF, JSON/TXT. Each file is mirrored into an inventory (id, name, path, modified time, version, MD5, size, lesson id, part such as `quiz` or `evidence`). Scans are resumable (the cursor is saved after every page) and have a call/time budget so a shared host never times out.
- **Change detection:** a file is `new` until imported, `changed` when its modified time, version or MD5 differs from the last scan, `unchanged` after an import that matches, `removed` when it disappears from a completed scan.
- **Retry:** 429, 5xx and network errors retry with exponential backoff (0.5 s doubling, jitter, five attempts). Anything else fails once, is logged against the job, and can be retried on purpose.
- **Per-job log:** every job has its own log; jobs are listed newest first and are pageable.

## Owner setup (once)
1. In Google Cloud, create a project and enable **Google Drive API** and **Google Docs API**.
2. Create a **service account** (no roles needed) and a JSON key for it.
3. In Drive, share the Academy folder with the service account's e-mail address as **Viewer**. That is the only access it has; it can see nothing else.
4. Upload the key file to the host, **outside the web root**, as `drive-service-account.json` next to the admin database (or set `MADAR_DRIVE_CREDENTIALS` to its path). Set its mode to `0600`.
5. Open the dashboard Academy section: the Drive card shows "configured" and the e-mail to share with. It never shows the key.

Do not put the key in GitHub, in a chat, in an environment file that is committed, or in the database. If it leaks: delete the key in Google Cloud and create another.

## Least privilege
Scope `drive.readonly` only. Only the fixed hosts `oauth2.googleapis.com`, `www.googleapis.com` and `docs.googleapis.com` are called, over HTTPS, without following redirects; file and folder ids are validated before they enter a URL (no SSRF, no injection into the Drive query).

## Honest status
Built and tested against a fake Drive (pagination, resume, change detection, removal, retry/backoff, token signing and caching, id validation). **Not exercised against the real Google endpoints from the host**: that needs the owner's key. Document extraction and media download are built; their production run is tracked in COMPLETION_TRACKER.md.

## Import jobs (Drive to drafts)
- **Scope:** specific lessons, a prefix (`FND`, `INT-AQD`), or everything; `mode: changed` (default) takes lessons whose documents are new or changed, `mode: all` re-reads everything.
- **Unit of work:** one lesson. A failure only fails that lesson; the job continues, can be resumed (call the step again) and failed lessons can be retried (up to three attempts each).
- **Dedupe:** each document's extracted text is hashed (SHA-256) and stored with Drive's modified time. A document Drive reports as touched but whose text is identical is skipped.
- **Dry run:** runs the real writes in a transaction and rolls back; nothing is stored and documents are not marked imported.
- **Drafts only:** records land as drafts. Nothing is reviewed, approved or published by an import.
- **Drafts first saved from an MCP package are completed, not replaced:** when any revision of a record was written by an owner-confirmed package (`mcp-key:N`), an import from Drive keeps every non-empty value of that draft (blocks, titles, question wording, quiz) and only adds what is missing (evidence, description, objectives, review cards, activity…). Existing questions, cards, activities and quizzes with the same id are kept as they are, so nothing is duplicated; links and media slots are not touched. The preview reports `completion`: fields added, fields kept where Drive differs, records kept. Values that differ are logged for a person to decide; the earlier revision stays in history. Only `force` (owner) replaces them.
- **Human edits are protected:** if the latest revision of a lesson was written by a person (not a Drive import) and it is not published, the import stops with a revision conflict. Re-run with `force` to import over it as a new revision (the earlier revision stays in history).
- **Half-read documents:** a quiz or activity with structural problems (no pass mark, key not among the options, unplaced lines that matter) is not imported, so there are no partial question sets; the problem is logged on the job with the document id and the document stays "changed".
- **Activities do not hold a lesson back** (owner's brief 2026-12-08, `ACADEMY_DEFERRABLE_PARTS`): the app does not show activities yet, so an activity the extractor cannot read, or a missing activity document, is reported as a warning; the lesson imports as a draft without an activity record, the activity is kept as written on the lesson (`internal.activityRaw`, never in the feed), and its document stays "changed" so a later extraction adds it. No activity item or key is made up.

## Classification by folder, name and type
- The lesson id is read from the file name, else from the nearest folder above it (`FND-AQD-01 …`). The id pattern does not need word boundaries, so `FND-AQD-01_AR.mp3` works.
- The part comes from the nearest numbered folder: `01 - Lesson AR`, `02 - Lesson EN`, `03 - Voiceover AR`, `04 - Voiceover EN`, `05 - Activities`, `06 - Quiz`, `07 - Flashcards`, `08 - Evidence & Sources`, `09 - Visuals`, `10 - Review` (separators `-`, `–`, `.`; Arabic aliases accepted), else from the name, else from the type (audio, video, subtitle, image, PDF). A Google Doc in a Voiceover folder is a recording script.
- Every row keeps a `reason`, so a file left as «other» says why. `academy_drive_reclassify` and the dashboard button re-run these rules on the stored inventory; nothing in Drive is renamed or moved.

## Completeness and the error report

- Problems in the optional documents (lesson card / review record, recording scripts) are listed as **warnings** that do not block (`ACADEMY_OPTIONAL_NOTE_PARTS`); their text is kept internally as written.
- The stored reasons are those of the last extraction of each document; after an extractor update, extract again (`academy_drive_extract` or an import preview) before reading the report.
- A part is marked imported only when its extraction has no errors; zero review cards, an activity without a key, or evidence ids declared but not read (E06–E09) are errors, not silent successes.
- Lesson status is per component (imported, found, alternative media, missing). An import of an existing lesson writes a new revision and keeps the old one in history.
- The error report lists classification, extraction, import and media problems with file, path, reason and action, and can be downloaded as CSV (UTF-8 with BOM, spreadsheet formulas neutralised) or JSON from the dashboard.
- Internal reviewer notes in the review log are kept admin-only and never enter the feed.

## Layouts read from the real pilots
- **Lesson cards:** compact (a placement line «… ٢ من ١٠ في المسار و٢ من ٨٠ في المستوى»), prose («المستوى …، المسار …، الوحدة …، الترتيب ١ من ١٥ في المسار», `وصف: … Description: …`, numbered `O1`/`OBJ1` outcomes) and heading-style (English title and order in the head line; the Arabic title from a review document titled «مراجعة مسودة …»). Text is stored as written.
- **Evidence:** headed entries, `E01 • …` paragraphs, and one-line entries (`E01 • source. text`), whose first sentence becomes the label.
- **Exams:** separate Arabic and English forms, or one bilingual paper (`Question paper`, `Learner Paper AR EN`, `Student Exam Draft`) with its key. A key is read as `Correct answer: A`, `display_key=B` (checked against `answer_key=` and the option's `[ID]`, and against the display-order table) or `Key: b — text` (checked against the option text); a coverage table is checked against the lessons in the key. Items in a «held / مؤجل» section are kept and reported as held: the form is a draft and is not to be administered or scored until they are approved. Answer keys stay on the server.

## Generic readers (2026-12-08)

When the layout readers leave a quiz with questions that have no options or no key, or write no review card at all, the
generic block readers in `academy-extract-generic.php` (and `extract_docs.py`) read the document as records: a record starts
at its id and holds metadata, a bilingual prompt, lettered options, one key and labelled feedback, in any order of lines.
Their result is used only when it has no problem at all; otherwise the layout reader's problems are reported. A summary key
(`Full key a,b,c`, `المفتاح A,B,C`) must agree with the questions. Nothing missing is filled in.

Batch 7 layouts (ADV and the INT remainder), read the same way, nothing filled in:
- options on one line split by `؛` or `;` (the run after the prompt's `?`/`؟`/`:` first), bare values (`A 60 B 50 C 70`),
  plain `a text` lines, and `ADV-…-Q01-A:` lines;
- keys as `Answer: …-Q01-B`, `Answer key: a`, or a bare letter after the options (`… c زيادة. a؛ …`), accepted only when
  that letter is one of the question's options;
- metadata `OBJ1 | understanding E01:`, `skill:`/`tags:` fields, case references (`C06`) skipped, `Evidence: E01/E02`
  lines, and a two-line prompt (Arabic line, then English line); pass marks written as `proposed mastery`;
- cards with only a back label (`خلف: …`) or as a question with its answer after it (`ما …؟ / What …? — …`);
- the combined «Activity, Quiz & Flashcards» file with no quiz header (the quiz starts at `Q01`, the cards at `R01`) and
  with a revision appended after the cards (lines go back to their section by id);
- evidence written `E01/S01 — …` (the source codes are the label) and `E11/SRC07 (معلق): …`.
