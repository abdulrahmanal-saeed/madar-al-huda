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
