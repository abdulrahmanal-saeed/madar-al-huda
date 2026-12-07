# Academy security review (ACA-18)

A self-review of the code in this branch. It is not an external audit and nothing here was penetration-tested.

## Checked and covered by tests
| Area | Control | Test |
|---|---|---|
| Exam answer keys | exam-only keys never leave the server; quiz keys ship only for published lesson quizzes; exams graded online and statelessly | `academy_feed_test.php` |
| Drafts and withdrawn records | never in feeds; links and media vanish with the lesson | `academy_feed_test.php`, `academy_media_test.php`, `academy_relations_test.php` |
| Roles | review roles owner/reviewer; publish/withdraw owner only; media, import and link actions owner/reviewer/editor; MCP cannot approve, publish or resolve | `academy_review_test.php`, `academy_agent_test.php`, `academy_admin_test.php` |
| Publication gate | every required role with a named reviewer for the exact revision hash; stale hash refused | `academy_review_test.php` |
| Media upload | exact-name slot matching, content-type sniffing (not name), size and SHA-256 verified, ordered chunks, disk reserve, private random names mode 0600, no overwrite, path traversal names refused | `academy_media_test.php` |
| Media serving | canonical slot id only, published lessons only, size-checked, byte ranges, `nosniff` | `academy_media_test.php` |
| Relationships | per-type grammar, real verse counts, people decide resolution, notes never published | `academy_relations_test.php` |
| Import | dry run writes nothing, token bound to actor and payload, strict mode, quarantine | `academy_import_test.php` |
| App | local-only progress; certificates carry the mandatory disclaimer; share uses the system sheet, no new permission; policy check bans tracking SDKs and unpinned packages | Flutter suite, `policy_checks.sh` |
| Public repo | no real religious content in git | `check_private_content.py` |

## Known gaps
- Public exam endpoints (`academy-exam`, `academy-grade`) are rate limited per visitor: 20 builds and 30 gradings per 10 minutes, then HTTP 429 with `Retry-After`. The visitor is stored only as a salted hash and rows expire after a window. The manifest and parts are not limited. A shared network address (a school, a mosque) shares one count; the limits are deliberately generous for that reason. Not load-tested.
- Chunk upload endpoints are session + CSRF protected but have no per-user upload quota beyond the 20 open sessions and the disk reserve.
- Durations are typed in, not read from files; the SHA-256 in the feed is not re-checked on the device (size only).
- The server does not verify that hadith/fiqh/article/adhkar targets exist; a human marks them resolved.
- Exam grading is stateless and unproctored: a learner can retake or share questions. That is stated in the app.
- Not exercised on the live host or in a browser; tests use synthetic files and in-memory databases.

## Added with the Drive pipeline

- **Backup before a bulk import:** a real Drive import takes a `VACUUM INTO` snapshot of the whole database first (newest 5 kept, file mode 0600, in the private storage folder, never served). If the snapshot cannot be written (no folder, low disk, failure) the import does not start. Dry runs take none. The job log names the snapshot. Restoring is a manual file replacement by the owner; there is no restore tool.
- **Media quota:** stored media plus open uploads plus the incoming file may not exceed `ACADEMY_MEDIA_QUOTA` (default 8 GiB, set it to the hosting plan). Applies to chunked upload, the staging folder and Drive import; a replacement frees its old file. The 512 MiB free-disk reserve still applies.
- **Drive access:** read-only scope, key outside the web root, never returned by any tool; an unconfigured host says so without detail.
- **Grants:** owner-only creation, expiry within 30 days, per key, instant revoke, append-only log, no force, no approve/publish.
- **Not done:** no automated restore, no antivirus/content scanning beyond type sniffing, no per-key upload byte quota (only the global one), not penetration tested.

## Added with the production import fixes
- **Resumable downloads:** the `.part` file name is `.part-<sha256(media id | drive id)>` inside the private variants folder (mode 0700, symlinks refused), never derived from a Drive name, so no path traversal. Size, sniffed MIME and SHA-256 are checked before a file is kept.
- **SSRF:** the Drive client refuses any URL that is not `https://www.googleapis.com/` or `https://docs.googleapis.com/` (token: `oauth2.googleapis.com`); ids are validated before entering a URL.
- **Serving:** audio, video and subtitle slots return 404 unless the lesson is published and the file on disk has the recorded size (`academy_media_variants_test.php`).
- **Exam keys:** stored in the append-only `academy_exam_forms` table; no MCP output, feed or report contains them (`academy_exams_test.php`).
- **Dashboard commit:** bound to the preview token for the acting user; a replay is refused.
- **CSV export:** cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with a quote.
- **Rate limits:** the new MCP tools go through the existing per-key limits; work per call is bounded (≤ 50 lessons a job step, ≤ 5 media files a call, 16 MiB ranges, 20 s per call).
- **Still not done:** per-key upload byte quota (the global media quota applies), antivirus scanning, automated restore, penetration test.
