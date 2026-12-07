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
| `academy_list_missing_media`, `academy_list_relationships`, `academy_review_queue` | read | Work lists (links are resolved by a person in the dashboard) |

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

Typical cycle: `academy_drive_status` → `academy_drive_scan` (+ `academy_drive_job_step`) → `academy_drive_inventory` → `academy_drive_extract` for a sample lesson → `academy_drive_import_preview` (+ steps) → show the owner → `academy_drive_import_commit` (+ steps) → read the job. Not yet available: media tools and the readiness report.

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
| `academy_readiness_report` | Planned vs imported vs complete lessons per level, missing components, media, links, items by status, next steps. "Complete" means all components exist as drafts, never that anything is reviewed, approved or publishable. |
