# Academy MCP tools

Tools live in `hosting/admin/academy-agent.php` and are served by the existing MCP endpoint. They read, validate, preview and save **drafts only**. There is no tool to review, approve, publish, withdraw or delete.

| Tool | Kind | Purpose |
|---|---|---|
| `academy_contract` | read | Package format, id grammar, limits, rules. Start here. |
| `academy_overview` | read | Counts by kind/status, lessons per level against 80/121/159, missing media, unresolved links, recent imports |
| `academy_list_items`, `academy_get_item`, `academy_list_revisions` | read | Browse records, revision tokens, history |
| `academy_validate_package` | read | Structure and id-grammar check; touches nothing |
| `academy_preview_import` | read | Real import in a rolled-back transaction; returns outcomes and a confirmation token |
| `academy_commit_import` | write | Saves exactly the previewed package as drafts. Needs the token and `ownerConfirmed=true` |
| `academy_export` | read | Re-importable page of drafts with `baseRevision` |
| `academy_import_status` | read | Batch history and per-record outcomes |
| `academy_list_missing_media`, `academy_list_relationships`, `academy_drafts` | read | Work lists (links are resolved by a person in the dashboard) |

## Rules the tools enforce

- Max 100 records and 1 MiB per call; send big sets in chunks (the same package hash stays idempotent across re-sends).
- The token is a hash of key, package and the preview outcome, so it fails when the package, the key, or the state it touches changes ("preview is stale").
- Bad records are quarantined with the reason; good ones still save. A save that changes a record returns it to draft and drops earlier approval.
- `baseRevision` on an entry makes the save fail as a conflict if someone edited the record since it was read.
- Rate and concurrency limits come from the existing per-key limits (`agent-limits.php`).

Separate "update" tools are not needed: an update is an import entry with `baseRevision`.

## Google Drive tools

Drive is read-only (`drive.readonly`); nothing here approves, publishes, withdraws or deletes. All saves are drafts.

| Tool | Reads/Writes | Purpose |
|---|---|---|
| `academy_drive_status` | read | Is the key present, which account the folder must be shared with, inventory counts by part and state. Never returns secrets. |
| `academy_drive_scan` | job | Scan a shared folder tree into the inventory and run its first step. |
| `academy_drive_job_step` | job | Advance a scan or import job by a bounded amount (repeat until `status` is `done`; resumes after a crash). |
| `academy_drive_job` | read | One job with counts, per-lesson results and log lines, or the recent jobs. Paged (limit ≤ 50). |
| `academy_drive_job_control` | job | `retry` failed lessons (3 attempts each) or `cancel` a running job. |
| `academy_drive_inventory` | read | Documents found, by lesson, prefix, part or state (new, changed, unchanged). Paged. |
| `academy_drive_extract` | read | Read one lesson's documents and report what the extractor found; saves nothing. |
| `academy_drive_import_preview` | job | A dry-run import job for a scope (`lessons`, `prefix`, `mode`); an unscoped call is refused. A finished clean job returns `confirmation`. |
| `academy_drive_import_commit` | write | Imports exactly what the preview covered as drafts. Needs `previewJob`, `confirmation` and `ownerConfirmed=true`. |

The confirmation token binds the key, the preview job, the scope, the selected lessons, a fingerprint of their Drive files and the previewed counts. A commit is refused when the preview is unfinished, older than 15 minutes, had failed lessons, belongs to another key, or when any of those Drive files changed since the preview. A draft that a person edited after the last import is reported as a revision conflict and is not overwritten unless the preview was started with `force`.

Typical cycle: `academy_drive_status` → `academy_drive_scan` (+ `academy_drive_job_step`) → `academy_drive_inventory` → `academy_drive_extract` for a sample lesson → `academy_drive_import_preview` (+ steps) → show the owner → `academy_drive_import_commit` (+ steps) → read the job. Media, readiness, exam and bulk tools are listed below.

### Scoped grants

The owner can create a grant in the dashboard (Academy → Overview): Drive folders, levels, document kinds, create and/or update, lessons per commit, up to 30 days, optionally one key. Pass its id as `grantId` on `academy_drive_import_commit` instead of `ownerConfirmed`. The grant is checked against the finished preview: revoked, expired, other key, `force`, a lesson outside the levels or folders, a document kind not allowed, creating or updating when not allowed, or too many lessons all refuse the commit and are logged. The preview, its token and the staleness checks still apply. A grant never approves, publishes, withdraws or deletes, and can be revoked at once.

## Media tools

| Tool | Purpose |
|---|---|
| `academy_media_status` | Slots by status/type, ready files without a recorded duration, size of the unmatched queue, a page of slots. |
| `academy_media_verify` | Re-check one ready slot: file present, size, content type, SHA-256. |
| `academy_media_import_from_drive` | Match audio/video in the Drive inventory to lesson slots by file name and, unless `dryRun`, download, verify by content and fill the slots (5 files per call; repeat until `remaining` is 0). Needs `ownerConfirmed=true` or a `grantId` with media allowed. |

Rules: the lesson must already be imported; ambiguous names (two files, one slot), unmatched names, images/PDFs (not imported yet) and files whose content is not the declared type are reported and never guessed; a file already imported with the same Drive modified time is not downloaded again; the disk reserve is checked first. A filled slot is served only after its lesson is published by a person. Durations are not read from the file yet and stay empty. Grants need the media box ticked and are checked for key, expiry, levels, folders and size.

## Readiness tools (read-only)

| Tool | Purpose |
|---|---|
| `academy_list_missing_content` | Imported lessons that lack an Arabic or English article, quiz, questions, review cards, activity or evidence; filter by level or component; paged. |
| `academy_validate_relationships` | Orphans (quiz/question/card/activity/media without their lesson or quiz), links that start at nothing or have an invalid target. Unresolved links are counted, not errors. |
| `academy_activity_backfill` | Gives imported lessons the activities kept only as internal text (stored lines, or `fromDrive=true` to re-read the lesson's documents, read-only): structured reader first, otherwise an ungraded open activity as written. `dryRun=true` returns per-lesson results and a token; the commit needs the token and `ownerConfirmed=true`, takes a verified snapshot first, saves drafts only, and reports a person's edit as a conflict. `missingOnly` defaults to true. See [ACTIVITIES.md](ACTIVITIES.md). |
| `academy_ai_source` | AI extraction fallback, manual mode: the source text of one lesson part (activity, flashcards, quiz), stored or read from Drive (`fromDrive=true`, read-only); the deterministic parser's result (AI is needed only when it fails); source hash, revision, parser and schema versions; a ready prompt; whether a provider is configured (never the key). See [AI_EXTRACTION.md](AI_EXTRACTION.md). |
| `academy_ai_submit` | Validates an assistant's JSON for that part: texts must appear in the source, keys need a source excerpt (`keySource`), ids belong to the lesson, state and internal fields refused. `dryRun=true` returns the diagnostic codes, diff, preview and a token; the commit needs the same output and `sourceHash`, the token and `ownerConfirmed=true`, refuses a changed source (`SOURCE_MISMATCH`), takes a snapshot and saves drafts only. |
| `academy_ai_run` | Automated mode (only with a provider configured on the server): sends the prompt within daily limits, retries and cache, then the same checks. Refused when the deterministic parser reads the part. Drafts only. |
| `academy_storage_health` | Read-only diagnostics of the storage behind imports: database, WAL and SHM files (size, mode, owner), free space and account quota where the host shows it, process file-size limits, temp folder, snapshots and media folders. `check=true` adds `quick_check` of the live file and the newest snapshot. `probe=true` starts a **probe job** (optionally `method="vacuum"` or `"online"` for one method) and answers at once with `probe.jobId`; call again with `probeJob` alone to read it. See [Backup probe job](#backup-probe-job). Never returns content or secrets. |
| `academy_readiness_report` | Per level, counts of lessons that are planned, imported, not imported, complete, incomplete, draft, published, archived, complete-but-draft, published-with-unpublished-changes, with technical errors, without an activity, with missing media and with unresolved references. Also, under `lessons`: the lesson ids for each of those cases and for activities that wait for a key from the source (at most 200 per list). Then missing components, items by status and next steps. "Complete" means all components exist as drafts, never that anything is reviewed, approved or publishable. |

### Backup probe job

A trial snapshot of the production database (about 380 MB) takes longer than an MCP client waits: on 2026-12-08 the
call timed out after 60 s with the first trial file at 353 MB. The probe finished and cleaned up on the server, but
its result was lost. The probe is therefore a job:

1. `{"probe": true}` (both methods) or `{"probe": true, "method": "online"}` (one method) answers at once with
   `probe.jobId` (`probe-YYYYMMDD-HHMMSS-xxxxxxxx`), `status: "queued"` and `runsAfterAnswer`.
   - `runsAfterAnswer: true`: the server (PHP-FPM or LiteSpeed) sends the answer first, then writes the trial copies.
   - `runsAfterAnswer: false`: the server cannot answer first, so the copy runs at the end of the same request. That
     call can still time out on a large database. The result is still saved, so read it with `probeJob` as below. A
     single `method` keeps each run shorter.
2. `{"probeJob": "<id>"}` (nothing else) returns only `probe`:
   - `status`: `queued`, `running` or `done`;
   - `pending`: the methods still to run;
   - `running`: while a method runs, its name, the seconds so far and `bytesWritten` (compare with `databaseBytes`);
   - `results`: one entry per method with `ok`, `seconds` and either `check` (`quickCheck`, `tables`, `bytes`, no rows)
     or `error` (the SQLite result code);
   - `ok`: once `done`, true only when every method passed;
   - `lastError`: why a queued job is waiting, for example another backup holding the lock.
   Call again while the status is `queued` or `running`. A few minutes per method is normal for a 380 MB database.
3. The job resumes on its own:
   - **Worker stopped by the host:** a method still marked running when no worker holds the job is recorded as
     `interrupted`. Its trial file is removed and it is not retried. The next read schedules the methods left
     (`scheduled: true`).
   - **Another backup holds the lock:** the job stays `queued` with `lastError`, and a later read schedules it again.

What stays the same:
- **Database:** the probe never writes to it. The job state is a small private file (0600) in
  `academy-backups/probe-jobs/`, not a database row, and job files are pruned after 7 days.
- **Existing snapshots:** never touched.
- **Trial file:** always removed, after the check, on an error, on a fatal error in the worker, or by the next worker
  when a worker was killed. The next worker holds the backup lock, so it removes any probe file it finds.
- **Answers:** no content, rows, paths or secrets are returned.
- **Imports:** probes and imports share the backup lock. Do not start an import commit while a probe is running: the
  import waits 30 s for the lock and is then refused.

## Classification, media versions, errors, bulk and exams (production import fixes)

| Tool | Kind | Purpose |
|---|---|---|
| `academy_drive_reclassify` | write (inventory only) | Re-run classification (name, numbered part folder, lesson folder, MIME) over the stored inventory without calling Drive. A file whose part or lesson changes becomes `changed`, so the next import picks it up. Drive files are never renamed. |
| `academy_grant_status` | read | Grants usable by this key: scope, flags, expiry, remaining use. Always reports `force`, `approve`, `publish` as false. Cannot create or extend a grant. |
| `academy_media_variants` | read | Every audio/video/subtitle/image version found for a lesson, with canonical id (`FND-AQD-01.AR.video.illustrated.v2`), status and which one is active per slot. |
| `academy_media_select_active` | write | Make one version the active file of its slot. Needs `ownerConfirmed=true` or a grant with «اختيار النسخة» and the lesson's level/folder. Nothing is assumed: with more than one candidate a slot stays «اختيار مطلوب». |
| `academy_subtitles_status`, `academy_images_status` | read | Subtitle files per lesson/language (cue count, last cue), images with their alt-text source (from the Visuals document; alt text is never invented). |
| `academy_error_report` | read | One paged list of files that cannot reach the Academy: category (classification, extraction, import, media), reason and the action to take. Same data as the dashboard CSV/JSON download. |
| `academy_bulk_import_preview` | job | Dry-run import for a whole level or track in chunks (≤ 50 lessons a job). |
| `academy_bulk_import_commit` | write | Commit a finished bulk preview. `grantId` is required; the same token, staleness and grant checks as `academy_drive_import_commit`. |
| `academy_complete_missing` | job | Preview-only re-import of up to 100 imported lessons that miss a component; commit with the usual tool. |
| `academy_exams_status` | read | Exam forms found on Drive (track exams, level finals, `ACADEMY-FINAL`) and what is stored. |
| `academy_exam_extract` | read | Join the AR form, EN form and key of one exam; report counts, pass mark and problems. **Keys are never returned** (`keysReturned: false`). |
| `academy_exam_import` | write | `dryRun` by default. A real run needs `ownerConfirmed=true` or a grant with «الامتحانات» covering every level of the exam; stores a new revision of the exam blueprint (draft) and the keys server-side only. Questions and keys are stored exactly as written. |

### Grants, extended
A grant now has three switches besides the import kinds: media import, choosing the active media version, and exams. With a valid grant the agent does not ask the owner per lesson. A grant can never force over a human edit, approve, publish, withdraw or delete, and only the owner can create or revoke one in the dashboard.

### Completing a draft saved from a package
A lesson created with `academy_commit_import` (actor `mcp-key:N`) is not a conflict for `academy_drive_import_preview`: the preview completes it. See DRIVE_INTEGRATION.md. Leave `force` out.

### Refreshing the tool list in a client
`tools/list` always returns the full current set (100 tools). The `serverInfo.version` in `initialize` is `1.3.0+<fingerprint of the tool list>`, so it changes whenever tools change. Clients that cache tool definitions (ChatGPT connectors) must refresh the connector after a deploy: ChatGPT → Settings → Apps & Connectors → Madar Al-Huda → Refresh (or remove and add it again with the same `/admin/mcp/<secret>` URL). The secret never needs to change for this.
