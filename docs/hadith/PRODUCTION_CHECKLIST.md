# Production migration, backup and rollback checklist — PR #151 (P05H-25)

Nothing here imports, edits, approves or publishes a hadith. Do not merge before the final review.

## What the deploy changes in the database (`library.sqlite3`)
| Change | When | Reversible? |
|---|---|---|
| `hadith_migrations` v3: `hadith_packages` gains `entry_count`, `chapter_count`, `valid`, `source_ids`, `members_ready`, `rel_source_ids`, `rels_ready`; new **derived** tables `hadith_package_members`, `hadith_package_relationships` (filled from each stored package file); stored packages are recounted from their files and empty/unreadable ones marked `valid = 0` | first request that touches packages or feeds | additive; no row deleted. Roll back by ignoring the new columns; the two tables are derived and rebuildable |
| `hadith_migrations` v4: **derived** tables `hadith_published_index` (+ `source_ids`, `eligible`), `hadith_published_entries`, `hadith_feed_meta` | first feed request | a copy of published revisions; may be dropped and rebuilt any time (see *Recovery of derived tables*); the code recreates any missing derived table itself, whatever the migration record says |
| `maintenance` row `hisn-topic-ids-v1`: every Hisn topic of the stored draft **and** published library without an `id` gets one (existing ids, content and order untouched; the draft revision moves by 1 if anything was added) | first request after deploy | additive: ids are new keys on topics; remove the `id` keys only if you also drop the relationships that use them |
| `hadith_items.kind = 'relationship'` records | only when the content team saves relationship drafts | records are immutable revisions like all others |
| library sections may gain an optional `contentType` (`seerah`/`companions`) | only when an owner sets it | remove the key |

## Before deploying
1. **Back up consistently — never by copying the live file.** A copy of `library.sqlite3` made while the site is writing (or without its `-wal`) can look fine and be corrupt. Use SQLite's own snapshot, one of:
   - `php hosting/tools/library-backup.php <path>/.madar-admin/library.sqlite3 <safe-path>/library.pre-p05h25-$(date +%F).sqlite3` — takes a `VACUUM INTO` snapshot in one read transaction, refuses to overwrite, runs `PRAGMA integrity_check` on the copy, and prints the row count of **every table** live (before/after) and in the copy; exit code 0 only when the copy is intact and its counts equal a live database that did not change during the run (if writes happened it says so and you re-run in a quiet moment);
   - or `sqlite3 library.sqlite3 ".backup 'library.pre-p05h25.sqlite3'"` (SQLite's online-backup API), then verify the copy yourself: `sqlite3 <copy> "PRAGMA integrity_check;"` must print `ok` and compare `SELECT COUNT(*)` of `hadith_items`, `hadith_revisions`, `hadith_packages`, `library` with the live database;
   - or stop writes for the duration (a short maintenance window: no one saves in the dashboard) and then use either of the above.
   The tool is not part of the web deploy (it must not be web-reachable): run it from a checkout of this repository on a machine that can read the private storage folder, or upload `hosting/tools/` next to (not inside) the web root.
2. **Verify before deploying** — record from the live database and from the backup copy: `integrity_check` = `ok`; counts of hadith items (`kind='hadith'`, published = `published_revision IS NOT NULL`), `hadith_revisions`, `hadith_packages` rows, `library` revision. They must match. Keep the backup until the post-deploy verification below passes.
3. Note the current manifest: `curl -s '<site>/admin/?feed=hadith-manifest'` (404 is normal when no package is published).
4. Confirm CI is green on the final head SHA and the PR was reviewed.

## Deploy and verify
1. Merge → the *Hostinger admin deploy* workflow runs the PHP tests then ships `hosting/`.
2. Open the dashboard once (any hadith tab) — or `GET /admin/?feed=hadith-books` — to run the migrations and build the published index (a few seconds for ~50,000 records; it works in batches inside one request).
3. Verify: same counts as recorded in *Before deploying*; Dashboard → «نظرة عامة» shows the stage table and **no** unexpected warnings; `hadith-books` lists only books with published hadiths (the Nawawi book is **not** listed until its hadiths are published — expected); `hadith-manifest` lists no package of 327 bytes; `PRAGMA integrity_check` is `ok`.
4. Packages built before this PR are re-judged by what is published now; any that are withdrawn appear under `withdrawn` with a reason and a dashboard warning.
5. After the content team publishes hadiths by their own review, a person presses «بناء الحزم»; check the plan first (it builds nothing).

## Recovery of derived tables (index and package membership)
Everything derived from the records can be dropped and rebuilt without touching a hadith, revision, review, source or package file. The code recreates a missing derived table by itself on the next request (it checks the tables that really exist, not the migration record, so dropping them while migration 4 stays recorded is safe). For an explicit, idempotent rebuild:

```
php hosting/tools/library-backup.php <live> <backup>          # verified backup first
php hosting/tools/hadith-rebuild-derived.php <live library.sqlite3>   # prints {"index":N,"members":N,"relationships":N}
```
It can be run any number of times (a half-finished run is finished by the next) and is covered by `hosting/tests/hadith_recovery_test.php`, which drops the tables while migration 4 is recorded, rebuilds, and checks that every feed answers exactly as before and that the records and package files are byte-identical. Manual equivalent: `DROP TABLE hadith_published_index; DROP TABLE hadith_published_entries; DROP TABLE hadith_feed_meta; DROP TABLE hadith_package_members; DROP TABLE hadith_package_relationships;` then open the dashboard or `GET /admin/?feed=hadith-books` once — the tables are created again and refilled.

## Rollback
- **Code**: revert the merge commit and redeploy. The extra columns/tables are ignored by older code (they are additive); relationship records are unknown kinds to older code and are not served; Hisn topic ids are extra keys older code ignores.
- **Data**: restore the verified backup only if data (not code) is in doubt; anything saved after the backup would be lost, so prefer the code rollback. Restore = stop writes, replace `library.sqlite3` (and delete any stale `-wal`/`-shm`) with the backup copy, then run `PRAGMA integrity_check`.
- **App**: installed apps with this version remove withdrawn package versions and ignore unknown feed fields; an older app keeps working (the package schema stays 1, additive fields only). Content DB schema v3 migrates in place; a downgrade rebuilds the content DB from stored package files (user data untouched).

## Monitoring after deploy
Dashboard warnings `published_without_hadiths`, `package_withdrawn`, `rights_blocked`, `package_out_of_date`, `invalid_packages`; the Hisn topic ids (`adhkar.hisn.topics[].id`) present in the published library; MCP `hadith_list_relationships` for drafts the content team saved; the app's Books tab for the withdrawal notice.
