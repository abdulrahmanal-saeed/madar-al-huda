# Production migration, backup and rollback checklist — PR #151 (P05H-25)

Nothing here imports, edits, approves or publishes a hadith. Do not merge before the final review.

## What the deploy changes in the database (`library.sqlite3`)
| Change | When | Reversible? |
|---|---|---|
| `hadith_migrations` v3: `hadith_packages` gains `entry_count`, `chapter_count`, `valid`, `source_ids`, `members_ready`; new table `hadith_package_members`; stored packages are recounted from their files and empty/unreadable ones marked `valid = 0` | first request that touches packages or feeds | additive; no row deleted. Roll back by ignoring the new columns |
| `hadith_migrations` v4: `hadith_published_index` (+ `source_ids`, `eligible`), `hadith_published_entries`, `hadith_feed_meta` | first feed request | a derived copy of published revisions; may be dropped and rebuilt any time |
| `hadith_items.kind = 'relationship'` records | only when the content team saves relationship drafts | records are immutable revisions like all others |
| library sections may gain an optional `contentType` (`seerah`/`companions`) | only when an owner sets it | remove the key |

## Before deploying
1. **Back up** `.madar-admin/library.sqlite3` (and `-wal`/`-shm` if present) from the Hostinger private storage: `cp -a library.sqlite3 library.sqlite3.pre-p05h25-$(date +%F)`; verify with `sqlite3 <copy> "PRAGMA integrity_check; SELECT count(*) FROM hadith_items;"`. Record the counts: hadith items, `kind='hadith'` published, `hadith_packages` rows.
2. Note the current manifest: `curl -s '<site>/admin/?feed=hadith-manifest'` (404 is normal when no package is published).
3. Confirm CI is green on the final head SHA and the PR was reviewed.

## Deploy and verify
1. Merge → the *Hostinger admin deploy* workflow runs the PHP tests then ships `hosting/`.
2. Open the dashboard once (any hadith tab) — or `GET /admin/?feed=hadith-books` — to run the migrations and build the published index (a few seconds for ~50,000 records; it works in batches inside one request).
3. Verify: same counts as step 1; Dashboard → «نظرة عامة» shows the stage table and **no** unexpected warnings; `hadith-books` lists only books with published hadiths (the Nawawi book is **not** listed until its hadiths are published — expected); `hadith-manifest` lists no package of 327 bytes; `PRAGMA integrity_check` is `ok`.
4. Packages built before this PR are re-judged by what is published now; any that are withdrawn appear under `withdrawn` with a reason and a dashboard warning.
5. After the content team publishes hadiths by their own review, a person presses «بناء الحزم»; check the plan first (it builds nothing).

## Rollback
- **Code**: revert the merge commit and redeploy. The extra columns/tables are ignored by older code (they are additive); relationship records are unknown kinds to older code and are not served.
- **Data**: restore `library.sqlite3` from the pre-deploy copy only if data (not code) is in doubt; any hadith/review/package saved after the backup would be lost, so prefer the code rollback.
- **Index only**: `DROP TABLE hadith_published_index; DROP TABLE hadith_published_entries; DELETE FROM hadith_feed_meta;` then request `hadith-books` to rebuild.
- **App**: installed apps with this version remove withdrawn packages and ignore unknown feed fields; an older app keeps working (the package schema stays 1, additive fields only). Content DB schema v3 migrates in place; a downgrade rebuilds the content DB from stored package files (user data untouched).

## Monitoring after deploy
Dashboard warnings `published_without_hadiths`, `package_withdrawn`, `rights_blocked`, `package_out_of_date`, `invalid_packages`; MCP `hadith_list_relationships` for drafts the content team saved; the app's Books tab for the withdrawal notice.
