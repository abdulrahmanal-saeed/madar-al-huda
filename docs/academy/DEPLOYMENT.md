# Academy deployment plan (ACA-18)

Nothing here publishes content. Merging ships code; the Academy stays gated until the owner switches it on.

## What a merge to `main` triggers
| Workflow | Ships | Trigger |
|---|---|---|
| `hostinger-admin-deploy.yml` | dashboard, feeds (`academy-manifest/part/exam/grade/media`), MCP tools, schema up to v9 (lazy migration on first request: v8 adds `academy_exam_forms` (append-only), v9 adds the `allow_media_select` and `allow_exams` grant switches) | push to `main` touching `hosting/admin/**` |
| `web-app-deploy.yml` | Flutter web build (the site) | push to `main` touching `apps/mobile/**` |
| `mobile-ci.yml` | tests only | every PR and `main` |
| `play-aab.yml` | Android bundle | **manual only**: needs signing keys and a new version code; not run by the merge |

## Before the switch is turned on
1. Deploy snapshot exists (the admin deploy takes a `VACUUM INTO` copy first). Rollback = restore it.
2. Owner imports the real package as drafts (MCP preview/commit or dashboard import) from the extraction tool.
3. Named scholarly, language, assessment, media, sources and rights reviewers record their reviews for the exact revision hash; the owner publishes lesson by lesson.
4. Media: put files in the staging folder named like the slot (`FND-AQD-01-AR.mp3`), preview, then commit; check free disk first (512 MiB reserve is enforced).
5. Relationships: a person marks each non-verse link resolved.
6. Owner turns on `academy_enabled` in the dashboard. Until then the tab shows the gated page.

## After a deploy
- `GET ?feed=academy-manifest` answers with `protocol: 2` and an ETag; an empty Academy has empty sections only.
- `GET ?feed=academy-media&id=FND-AQD-01-AR.mp3` answers 404 for anything unpublished.
- Dashboard: Academy tab loads for owner, reviewer, editor; viewers cannot act.
- Withdraw path: withdrawing a lesson removes it, its media and its links from the feed at the next manifest.

## After this release (production import fixes)
- MCP `tools/list` includes `academy_drive_reclassify`, `academy_grant_status`, `academy_error_report`, the media-version, bulk and exam tools.
- Run reclassify, then rescan the pilot folders, then extract the pilot lessons; check the error report is empty or explained.
- `.madar-admin/` is ignored by git; backups and media never enter the repository.

## Not done / owner items
Google service account for Drive import; Hostinger disk quota for video; named reviewers; the Play upload (signing and version code); privacy-page note about local certificates; a real-device and browser pass.
