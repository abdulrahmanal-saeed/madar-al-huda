# Import Readiness Report

## Applied data files

| File | Behaviour |
|---|---|
| `content-catalog.json` | package-owned records only; local types must already exist |
| `relationships-master.json` / `new-relationships.json` | validated relationships, drafts |
| `existing-relationships.json` | census only: matched, never created |
| `relationship-update-proposals.json` | update with `expectedRevision` |
| `topics-taxonomy.json` | topics, drafts, review status as data only |
| `content-topic-mappings.json` | mapping after the content/topic exist |
| `content-sequences.json` | `sequenceOrder`, `prerequisites` metadata |
| `content-duration-metadata.json` | reading/audio/video durations (never estimated) |
| `eghtanem-waqtak-content-pool.json` | descriptive fields and `publicEligibility` |
| `eghtanem-waqtak-eligibility.json` | `publicEligibility` and descriptive fields |
| `unresolved-identifiers.json` | queued, never linked |
| `import-manifest.json` | schema/version and file metadata |

## Report-only files

Never imported as relationships or content:

- `duplicate-relationships.json`
- `scientific-review-queue.json`
- `validation-report.json`
- `relationship-types.json` (the code registry is authoritative; unknown codes are warnings, not new types)

The preview returns `reports` counts for these files so the owner can see what was read without applying it.

## Google Drive

`catalog-drive-import.php` reuses the existing Academy Drive service-account client (`drive.readonly`).

Tools:

- `catalog_drive_status`
- `catalog_drive_inventory`
- `catalog_drive_preview_import`
- `catalog_drive_commit_import`

It reads:

- JSON files;
- Google Docs whose text contains one JSON object.

It skips other files, reports why, caps the inventory at 40 files / 4 MiB / depth 3, validates through the same package importer, previews with a token, and commits drafts only after `ownerConfirmed=true`. Drive is never written back. The commit re-reads the folder, so a changed package fails the payload hash instead of applying an unreviewed change.

## Ramadan V2 / Tafsir Journey

The catalog supports their package-owned content types (`ramadan_session`, `tafsir_journey_unit`, `tafsir_media_episode`, `future_journey_session`). Their actual schemas and files were not available in this environment; no substitute schema was invented. Once a folder is readable and its manifest is present, the Drive importer is the intended path. V1/V2 de-duplication must be supplied by the package's canonical ids/provenance; the importer does not treat the same content under two versions as two records.

## Idempotency and rollback

- Exact package hash: a retried import returns `alreadyImported`.
- Preview token: same payload replay returns the stored result.
- Rollback: deletes only drafts created by that import; published and legacy rows are untouched.
- Catalog metadata rollback is not automatic; export before an import that must be reversible.
