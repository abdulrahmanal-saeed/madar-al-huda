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

Safety rules:

- `import-manifest.json` is mandatory for a Drive package.
- Every file listed in the manifest is required. Missing, unreadable, truncated or duplicate-basename files block the preview and the commit.
- JSON SHA-256 is over the exact downloaded bytes.
- Google Docs have no binary file in the API: the SHA-256 is over the extracted UTF-8 text by default, or over canonical JSON when the manifest declares `hashBasis: "json"`. The manifest can use `"text"` or `"docs-text"` for the text basis.
- A declared size must match the bytes read.
- Duplicate names across folders are a conflict unless the manifest gives exact distinct paths; files are never silently overwritten.
- The inventory is capped at 40 files, depth 3 and 4 MiB per file; the whole package (Google Docs included) is capped at 8 MiB.
- It skips non-JSON/non-Doc files and reports why; those files cannot satisfy a required manifest entry.
- Preview and commit use the same package hash; a changed folder fails the token payload check.
- Drive is never written back.

## Chunked/resumable package import

- Relationships are committed in atomic chunks of 200.
- `relationship_import_chunks` tracks `pending/committed/failed/rolled_back` per chunk with its hash and counts.
- A package hash has one import id; a committed package returns `alreadyImported`; a partial package resumes at the first uncommitted chunk.
- A failed chunk keeps earlier committed chunks and returns `Import stopped at chunk N`; retrying the same package resumes.
- Rollback deletes only drafts created by that import (all chunks) and never published/legacy rows.
- `relationship-update-proposals.json` updates an existing draft only with the matching `expectedRevision`; published and legacy relationships are refused.
- Duration, sequence and eligibility files use the same revision check as `content-catalog.json`.

## Ramadan V2 / Tafsir Journey

The catalog supports their package-owned content types (`ramadan_session`, `tafsir_journey_unit`, `tafsir_media_episode`, `future_journey_session`). Their actual schemas and files were not available in this environment; no substitute schema was invented. Once a folder is readable and its manifest is present, the Drive importer is the intended path. V1/V2 de-duplication must be supplied by the package's canonical ids/provenance; the importer does not treat the same content under two versions as two records.

## Idempotency and rollback

- Exact package hash: a retried import returns `alreadyImported`.
- Preview token: same payload replay returns the stored result.
- Rollback: deletes only drafts created by that import; published and legacy rows are untouched.
- Catalog metadata rollback is not automatic; export before an import that must be reversible.
