# Academy completion tracker (content import and management)

Resume point for the second stage: ChatGPT MCP runs the whole preparation cycle (Drive → inventory → extract → validate → preview → authorised draft import → media → verification → relationship check → readiness report). Human review and owner publication stay human. Branch: `claude/modest-archimedes-rbvzjq` (restarted from `main` after PR #171).

State words: DONE (built and tested here), PARTIAL, TODO, BLOCKED (needs the owner or an external setup).

| ID | Scope | State | Evidence / notes |
|---|---|---|---|
| CMP-01 | Stable-ID conflict: review cards are `-R<nn>` in production, code expected `-F<nn>` | DONE | Real files read: FND-AQD-05 and FND-AQD-06 card docs use `FND-AQD-05-R01 • O1 • E02`. `-R<nn>` is canonical; `-F<nn>` is a legacy alias stored as `-R<nn>`; alias-aware lookup; a pre-existing legacy row blocks a second card; `academy_ids_test.php` |
| CMP-02 | Extractor: review cards (both real layouts, with and without `س:`/`ج:`) | DONE | `parse_flashcards`; lines that do not split into one Arabic and one English part are kept whole in `raw` and reported; 2 new tests |
| CMP-03 | Extractor: activities, evidence/sources, diagrams (+alt text), recording scripts, objectives, prerequisites, exams | PARTIAL | Done: quizzes and review cards (3 layouts), activities (3 layouts; matching/classification), evidence entries + source register + guided readings/cases + cross-references (3 layouts, stored on the lesson draft as `evidence`; citations that the evidence file does not define are reported). Not done: diagrams + alt text, recording scripts as separate parts, objectives, prerequisites, exams. Unplaced lines are listed in the report |
| CMP-04 | Verify ID grammar on Intermediate and Advanced files | PARTIAL | Read INT-AQD-01 and ADV-AQD-01 (quiz, activity, flashcards; evidence for INT). Three layouts, see `ID_GRAMMAR.md` "Layouts seen". Quiz and review-card extractors now read all three; activity and evidence layouts for INT/ADV are not parsed yet. One lesson per level only, so uniformity is not assumed |
| CMP-05 | Drive integration: inventory/scan, extract, import jobs, resume, retry, dedupe, revisions, per-job log, service account | PARTIAL | Done: schema v4; `academy-drive.php` (scan, inventory, change/removal detection, backoff, service-account client); `academy-extract.php` (PHP port, parity-tested); `academy-drive-import.php` (per-lesson jobs, resume across calls, content SHA-256 + Drive modified time, skip identical, dry run, retry with attempt limit, conflict on human-edited drafts unless forced, quiz/activity with problems not imported, everything a draft). Tests use a fake Drive. Not done: MCP tools and dashboard around these, media download, never run against real Google (needs the owner key) |
| CMP-06 | Media: duration, images/PDF, resumable upload, retry, statuses, preview, bulk import from Drive | PARTIAL | Done (earlier): chunked upload, disk check, content check, staging-folder import, unmatched queue. Done now: Drive media import by file name (dry run, ambiguity/unmatched/unsupported reports, content verification, resume without re-download, grant `allow_media`), status and verify tools, tests with synthetic MP3s. Not done: duration extraction, images/PDF/WebP, thumbnails/preview, never run against real Google or real media sizes |
| CMP-07 | MCP tool surface (jobs, Drive, media, readiness) with pagination | PARTIAL | Done: 9 Drive tools in `academy-drive-agent.php` (status, scan, job step/view/control, inventory, extract, dry-run import preview, token-bound commit); the 13 earlier tools unchanged; tests on a fake Drive. Media tools and readiness tools (`academy_list_missing_content`, `academy_validate_relationships`, `academy_readiness_report`) are done and tested. Not done: bulk media match/upload-session tools over MCP, dashboard view of the readiness report. Tool-definition refresh inside ChatGPT is unverified |
| CMP-08 | Scoped import authorisation (folders, levels, kinds, duration, revoke, audit) | PARTIAL | Done: schema v5 grants + append-only log; owner-only create/revoke in the dashboard overview tab (audited); `grantId` on `academy_drive_import_commit` waives only the per-call owner confirmation after folder/level/kind/size/create-update/expiry/key checks; force refused; instant revoke; every use and refusal logged; tests. The owner-confirmation flow stays the default. Not done: media upload/link scope (flag stored, not enforced until media tools exist); not exercised in a browser |
| CMP-09 | Activities engine in the app | TODO | |
| CMP-10 | Flashcards UI in the app | TODO | Reuses `ReviewSchedule` |
| CMP-11 | Exams: blueprint fidelity checks, rate limiting of public exam endpoints | TODO | |
| CMP-12 | Cross-section links: existence check of targets | TODO | |
| CMP-13 | Dashboard: central completeness and readiness view | TODO | |
| CMP-14 | Security items from SECURITY_REVIEW.md | TODO | |
| CMP-15 | Guides, schemas, readiness checklist; PR; verify MCP on Hostinger and in ChatGPT | TODO | |

## Facts read from real documents (private, not committed)
- Foundation tracker: 80 lessons; each lesson links its own documents; the set varies by lesson (9 or 10 documents). Titles use `ID | Arabic | English` and the tracker lists a Drive folder per lesson.
- Review card document: header line `<lessonId>-R<nn> • O<n> • E<nn>` (objective `O1` is not an option id; evidence `E02`), then a front line and a back line, each `Arabic / English`; a closing line states the review intervals (1, 3, 7, 14, 30 days).
- Back lines can contain more than one ` / `, so the Arabic/English split is not always certain.

## Owner items
Google Drive access for the import (OAuth consent or a service account, secrets kept out of GitHub); re-authenticate the Drive connector for samples; confirm that the lesson `FND-AQD-01` (draft revision 1) stays as it is.
