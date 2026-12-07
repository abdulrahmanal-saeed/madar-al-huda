# Academy dashboard

Section «الأكاديمية» under المكتبة (`hosting/admin/academy-admin.php`, `academy-admin-view.php`, wired in `index.php`).

| Tab | Who | What |
|---|---|---|
| نظرة عامة | all roles | Lessons per level against 80/121/159, approved/published counts, items waiting for a human, missing media, unresolved links, state of the app switch, recent imports |
| شجرة المنهج | all roles | Level → track → lessons with status; each lesson links to its review page |
| المراجعة والنشر | view: all; review: owner + reviewer; publish/withdraw: owner | Review queue with blockers; per record: required roles with the named reviewers, content (read-only, escaped), review form bound to the exact revision and hash, publish (owner, confirmation box), withdraw (owner, reason + confirmation), full event log |
| بنك الأسئلة | all roles | Questions per lesson of a level, by `eligible_for` use |
| الاستيراد | owner, reviewer, editor | Paste an `academy-package/1`, preview (rolled back), commit with the preview token (stale previews refused), strict mode, import history |
| الاستيراد من Drive | view: all; actions: owner, reviewer, editor; version choice and exam import: owner, reviewer | Stat cards; scan, rescan, reclassify, preview, import as drafts (confirmation box, bound to the preview token, a repost is refused), media import, pause/resume, retry failed; jobs with a real progress bar and log; lessons with the ten states (مكتشف حديثًا، معدّل، مستورد، لم يتغير، ناقص، غير مطابق، فشل الاستخراج، ينتظر المراجعة، جاهز، غير مطلوب) and filters by level, track, lesson, part, state; error drill-down with CSV/JSON download; media version choice; exams |
| الوسائط | all roles | Media slot status and missing slots. Staging-folder import, unmatched queue and disk report (see MEDIA.md) |

## Rules

- Actions: `academy_import_preview/commit` (owner, reviewer, editor), `academy_review` (owner, reviewer), `academy_publish`, `academy_withdraw` (owner). Unknown `academy_*` actions are refused for everyone; academy actions are accepted only from the academy section (and nothing else is accepted there). All are labelled in the audit log.
- Import saves drafts only. Nothing in the dashboard approves on its own: approval is the result of named reviews on the current hash.
- Turning the Academy on in the app is the separate owner-only switch in «إعدادات التطبيق» (ACA-02).

## Not done

Per-record editing forms (content arrives through packages), a browser upload page, visual check in a browser (the pages are covered by render tests, not yet looked at on a running dashboard).
