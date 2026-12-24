# ADM-00-04 — Recovery readiness

Status: BLOCKED on actual production recovery evidence. Owner: ChatGPT (engineering); independent review pending. Baseline main: 7302afdfa53198ddc85dbab5f52266c740e96c4f. Evidence collected 2026-12-15. This public-safe document contains no private backup paths, keys, database contents or production manifests.

## Verified evidence

- Authenticated read-only Academy storage health returned a successful live SQLite quick_check and successful latest Academy snapshot quick_check. Account-level quota and inode allowance were not returned.
- Hostinger deployment run [49377440314](https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/49377440314), job 151968075652, logged successful Academy backup tests and actual creation of a private deployment snapshot on 2026-12-14 UTC, followed by deployment success. This is newer than the Academy-only backup shown by MCP. Current existence, independent checksum and restorable state of that deployment snapshot are not yet verified.
- Existing Academy backup test includes a synthetic WAL restore drill, checks byte-identical fixture content, database integrity, writes and both snapshot methods. Historical CI passed; no new local test was run.
- Exact default cloud root was not found through the connected Drive account. This is not proof of missing backups: cloud OAuth may use another account or a configured root. The current connector exposes no read-only cloud manifest or quota status.
- No production backup probe, deletion, migration or restore was attempted.

## Source coverage map

| Mechanism | Source behavior | Missing evidence |
|---|---|---|
| Academy snapshot | hosting/admin/academy-backup.php: consistent whole SQLite snapshot, VACUUM INTO / online fallback, private permissions and limited retention | Recent verified recovery point and isolated real restore |
| Deployment snapshot | .github/workflows/hostinger-admin-deploy.yml: code/web copies and VACUUM INTO DB, copies older than 90 days removed, the newest kept (`backup-retention.php`) | Current retention, exact inventory, verified remote copy, restore |
| Standalone database tool | hosting/tools/library-backup.php: integrity_check, table counts before/after, flags concurrent writes | Actual authorized offline run |
| Cloud DB | hosting/admin/cloud-backup.php: encryption, upload, download/decrypt/hash verification, scheduler at most every six hours when worker runs | Actual recent verified manifest, worker schedule, independent recovery-key availability |
| Cloud historical migration | hosting/admin/cloud-admin.php and cloud-backup.php: scans backups, academy-backups and stories-archive | Coverage reconciliation; active Academy/library media are not included in this historical scan |
| Encryption | hosting/admin/cloud-vault.php: AES-256-GCM and passphrase-wrapped recovery key | Independent owner-held recovery material and successful restore without live key file |
| Media / private configuration | Active media and separate files are outside SQLite | Inventory and versioned backup of every referenced original/variant, required configuration and artifacts |

## Gate checklist — isolated environment only

1. Owner verifies admin cloud/storage panel: current connected state, last verified DB manifest UTC, job failures, wrapped recovery key present and off-server recovery material available. No passwords, tokens or keys in chat, logs or Git.
2. Obtain actual hosting account disk and inode limits, usage and headroom for database copies, encrypted copies, media and staging. Server-wide free space is not account quota.
3. Establish an authorized consistent recovery point. Capture DB snapshot checksum, deployed code/build identity, schema, per-table counts, stable IDs and canonical content hashes, media checksums and manifest, with concurrent changes explicitly accounted for. Keep this evidence private. Include protected data and necessary private config using approved secure backup procedures.
4. Copy the verified backup to a separate private, non-production environment. Recover the encrypted database using owner-held recovery material without depending on the live server's key file. Verify ciphertext/plaintext checksums against trusted manifests; fail closed on mismatch. Never copy a live WAL database file directly. Do not overwrite any original.
5. On the isolated copy run SQLite integrity_check and foreign_key_check; reconcile schema, counts, IDs, published revisions, learner records, references and media hashes against the same recovery point. Document any pre-existing anomalies separately. Test a read/write transaction on a disposable working copy only.
6. Start the matching application build against that isolated copy with external mail, notifications, OAuth, scheduled jobs, publication and production endpoints disabled. Verify Arabic/English content, media, access policy, Academy progress and exam fixtures. No public staging exposure or real-user data leakage.
7. Record recovery time, recovery-point age, evidence and independent reviewer decision; retain originals, remove temporary copies only under approved private retention policy. No production cutover. Phase 1 remains gated until actual restore and other baseline criteria pass.

## Related open work

- #257: backup probe job; review separately, no merge assumed.
- #261: verified historical snapshot cleanup; do not clean any backup during baseline.
- #268: Academy v3 incomplete client sync; relevant to later client compatibility and device smoke checks.

No claims of actual cloud recovery, media coverage, production restore or new test execution. 
