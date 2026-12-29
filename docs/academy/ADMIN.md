# Academy dashboard

Section «الأكاديمية» under المكتبة (`hosting/admin/academy-admin.php`, `academy-admin-view.php`, wired in `index.php`).

| Tab | Who | What |
|---|---|---|
| نظرة عامة | all roles | Lessons per level against 80/121/159, draft/published/archived counts, lessons not yet published, missing media, unresolved links, state of the app switch, recent imports |
| شجرة المنهج | all roles | Level → track → lessons with status; each lesson links to its page |
| الدروس والنشر (`tab=lessons`; old `tab=review` links still open it) | view: all; publish, unpublish, archive, restore, edit: owner | Bulk publish of lessons with their parts; per record: technical errors (block) and notes (never block), Drive source links, publish (confirmation box), unpublish, archive (reason), restore, JSON editor saving a new draft revision, event log |
| الامتحانات | view: all; questions, keys and decisions: owner | Every exam with its state, form revision and reasons it is unavailable; per exam: Drive sources, key self-test, every question with options, stored key and status (held, excluded, no key), the owner's decision (set or change the key, exclude, bring back) with a reason, pass mark, links to publishing and re-import |
| بنك الأسئلة | all roles | Questions per lesson of a level, by `eligible_for` use |
| الاستيراد | owner, reviewer, editor | Paste an `academy-package/1`, preview (rolled back), commit with the preview token (stale previews refused), strict mode, import history |
| الاستيراد من Drive | view: all; actions: owner, reviewer, editor; version choice and exam import: owner, reviewer | Stat cards; scan, rescan, reclassify, preview, import as drafts (confirmation box, bound to the preview token, a repost is refused), media import, pause/resume, retry failed; jobs with a real progress bar and log; lessons with the ten states (مكتشف حديثًا، معدّل، مستورد، لم يتغير، ناقص، غير مطابق، فشل الاستخراج، ينتظر المراجعة، جاهز، غير مطلوب) and filters by level, track, lesson, part, state; error drill-down with CSV/JSON download; media version choice; exams |
| الوسائط | all roles | Media slot status and missing slots. Staging-folder import, unmatched queue and disk report (see MEDIA.md) |

## Rules

- Actions: `academy_import_preview/commit` (owner, reviewer, editor); `academy_publish`, `academy_unpublish`, `academy_archive` (`academy_withdraw` is an alias), `academy_restore`, `academy_item_save`, `academy_exam_decide` (owner). `academy_review` no longer exists. Unknown `academy_*` actions are refused for everyone; academy actions are accepted only from the academy section (and nothing else is accepted there). All are labelled in the audit log.
- Import saves drafts only. There are no review stages: the owner publishes directly (see LIFECYCLE.md).
- Turning the Academy on in the app is the separate owner-only switch at the top of the Academy's overview page (ACA-02).

## Not done

A browser upload page; a structured (non-JSON) lesson editor; visual check in a browser (the pages are covered by render tests, not yet looked at on a running dashboard).
