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
Built and tested against a fake Drive (pagination, resume, change detection, removal, retry/backoff, token signing and caching, id validation). **Not exercised against the real Google endpoints from the host**: that needs the owner's key. Document extraction on the host (Docs JSON to draft package) and media download are the next steps (CMP-05b, CMP-06).

## Import jobs (Drive to drafts)
- **Scope:** specific lessons, a prefix (`FND`, `INT-AQD`), or everything; `mode: changed` (default) takes lessons whose documents are new or changed, `mode: all` re-reads everything.
- **Unit of work:** one lesson. A failure only fails that lesson; the job continues, can be resumed (call the step again) and failed lessons can be retried (up to three attempts each).
- **Dedupe:** each document's extracted text is hashed (SHA-256) and stored with Drive's modified time. A document Drive reports as touched but whose text is identical is skipped.
- **Dry run:** runs the real writes in a transaction and rolls back; nothing is stored and documents are not marked imported.
- **Drafts only:** records land as drafts. Nothing is reviewed, approved or published by an import.
- **Human edits are protected:** if the latest revision of a lesson was written by a person (not a Drive import) and it is not published, the import stops with a revision conflict. Re-run with `force` to import over it as a new revision (the earlier revision stays in history).
- **Half-read documents:** a quiz or activity with structural problems (no pass mark, key not among the options, unplaced lines that matter) is not imported, so there are no partial question sets; the problem is logged on the job with the document id and the document stays "changed".
