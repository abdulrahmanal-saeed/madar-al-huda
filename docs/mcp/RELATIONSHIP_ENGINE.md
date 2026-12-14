# Universal Relationship Engine

Implementation: `hosting/admin/relationships-v2.php`; tools `relationships_*`, reports `knowledge_graph_*`.

## 1. Model

```
id                deterministic: rel2-<24 hex> over (sourceType, sourceId, targetType, targetId, relationType[, sorted pair when symmetric])
schemaVersion     2
sourceType/Id     any catalog type/id
sourceRevision    optional, must match when supplied
targetType/Id
targetRevision
relationType      a code from the registry
direction         directed | symmetric
description.ar/en  editorial wording; never the source text
evidence[]        {sourceId, reference, note{ar,en}}
references[]      free references (string, bounded)
topics[]
origin            mcp | import | dashboard | legacy_hadith | legacy_academy
confidenceLevel   low | medium | high | verified | null
priority, displayMode, displayOrder
editorialStatus, scientificReviewStatus, rightsStatus, publicationStatus
runtimeVerificationStatus
blockers[]
createdAt, updatedAt, revision, createdBy, updatedBy
```

Titles are never ids. The id is derived from the logical link, so duplicates are detectable before any write. For symmetric types the pair is sorted, so A↔B and B↔A derive the same id.

The persisted row keeps flat bilingual columns; JSON columns hold evidence/references/topics/blockers. Every save writes an immutable `relationship_revisions` row (the only delete is a full import rollback).

## 2. Legacy compatibility

`relationshipLegacyHadith()` reads `hadith_items` kind `relationship`:

- keeps the original `rel-<24 hex>` id, source hadith, target type/id, evidence, descriptions, revision and draft/published state;
- `readOnly: true`, `sourceStore: "hadith"`;
- no row is copied into `relationship_records`.

`relationshipLegacyAcademy()` reads `academy_relationships`:

- id `academy-rel-<row id>`, source `academy_lesson`, target mapped to the catalog type;
- `relationType: curriculum_alignment`;
- `readOnly: true`, `sourceStore: "academy"`;
- unresolved/rejected/resolved maps to `runtimeVerificationStatus` and review status; publication is always draft because academy references have no publication state of their own.

Reads, coverage, graph traversal and duplicate detection include both adapters. Writes cannot target them. A create that matches a legacy record logically (same pair + relation type) is refused as `DUPLICATE_LEGACY`.

## 3. Validation order

`relationshipCheck()`:

1. allowed fields; no publication/review/rights fields accepted from a caller;
2. supported source/target types;
3. registry type exists;
4. direction valid;
5. source/target present and not the same record;
6. registry allows this source→target pair;
7. description present (Arabic or English);
8. evidence count and mandatory-evidence rule;
9. confidence/display enums;
10. expectedRevision when updating;
11. derived id, if supplied, must equal the derived one;
12. resolve source and target against their stores;
13. revision match when supplied;
14. compute publication blockers (source/target not published, required evidence missing).

Errors are `{code, message}`; warnings and blockers are separate. A draft may be saved while a target is unpublished; that is a publication blocker, not a save error.

## 4. Preview and commit

`relationships_preview_create/update/batch` return:

- `created`, `updated`, `unchanged`, `duplicates`, `invalid`, `unresolved`, `conflicts`, `blockedForPublication`, `warnings`;
- a token (`rt2.<expiry>.<32 hex>`), 15-minute TTL, stored as SHA-256 and bound to key id, scope `draft_write`, operation, payload hash.

`relationships_commit_*` require:

- the **same payload** (hash checked);
- the token;
- `ownerConfirmed: true`.

It re-validates, then writes all rows in one transaction. Any invalid/conflict item aborts the whole batch. `unchanged`/`duplicates` are skipped (no second row). Saved results are read back. Audit action: `relationship_draft_save`.

Idempotency/replay: a used token with the same payload returns the stored result and `replayed: true`; a token from another payload/key/operation is refused (`TOKEN_PAYLOAD_MISMATCH`, `TOKEN_MISMATCH`).

## 5. Update and archive rules

- Updating requires `expectedRevision` equal to the current revision.
- A **published** relationship is refused (`PUBLISHED_IMMUTABLE`); a person uses the dashboard workflow.
- Archiving applies to drafts only, each with `expectedRevision`; published records are refused. Archive is not deletion.
- No tool un-archives or publishes.

## 6. Graph reads

- `relationships_get_for_content` returns incoming and outgoing, paged by `limit`/`offset`; `total`, `hasMore` and `nextCursor` say what is left.
- `relationships_get_between` returns the links between two exact records (either direction).
- `relationships_get_neighbors` resolves one level and marks unresolved neighbors.
- `relationships_get_graph` is breadth-first with `depth ≤ 4`, `maxNodes ≤ 200`, `maxEdges ≤ 400`; it reports `truncated` instead of silently cutting.
- `relationships_find_path` is breadth-first, `maxDepth ≤ 6`, `maxNodes ≤ 500`, and returns the edge ids along the path.

No graph endpoint returns the whole graph; the only full read is the paged export (section 10). Records superseded by a completed remediation are left out of traversal and analysis (section 11).

## 6a. Filtering and pagination

One predicate (`relationshipFilterRow`) defines a match for list, count and export, in every store:

- `sourceType`, `sourceId`, `targetType`, `targetId`, `relationType`, `publicationStatus`, `origin`: exact;
- `contentType` and `contentId`: either end; given together they describe the **same** end;
- `query`: substring of id, source id, target id, descriptions, topics or relation type, with Arabic diacritics and letter variants folded. `%` and `_` are ordinary characters.

Order is binary `id` (the primary key, so there are no ties); legacy and universal records are merged in that order. There is no ceiling on the result set.

`relationships_list` / `relationships_search` (50 per page):

- `offset` and numeric cursors work as before;
- `paging: "keyset"`, then the returned `rc1.` cursor, continues after the last id and is bound to the filters (`CURSOR_FILTER_MISMATCH`, `CURSOR_INVALID`);
- `pagination` carries `nextCursor`, `hasMore`, `pageSize`, `returnedCount`, `truncatedBySize`. A page of heavy records is shortened to the response limit; **follow `nextCursor`, do not add `limit` to the offset yourself**.

The report tools (`find_duplicates`, `find_broken`, `find_stale`, `find_conflicts`, `knowledge_graph_duplicate_report`, `get_review_queue`) page the same way with `limit`/`offset`.

### Error codes

| Code | Meaning | Retry |
|---|---|---|
| `NOT_FOUND` | no relationship has this id | no |
| `TIMEOUT` | the database stayed busy | yes |
| HTTP 429 `RATE_LIMITED` | hourly or concurrency limit; see `Retry-After` | after waiting |
| `CURSOR_INVALID`, `CURSOR_FILTER_MISMATCH` | cursor altered, or used elsewhere | start again |
| `SNAPSHOT_NOT_FOUND`, `SNAPSHOT_EXPIRED` | export session gone | start again |
| `SNAPSHOT_LIMIT` | four sessions already open | release one |

## 7. Analysis

| Tool | What it answers |
|---|---|
| `relationships_find_duplicates` | same pair under different relation types, or same id |
| `relationships_find_broken` | source/target no longer resolves |
| `relationships_find_stale` | stored revision differs from current |
| `relationships_find_conflicts` | registry/publication/evidence contradictions |
| `relationships_get_coverage` | relationships by section and state |
| `relationships_get_missing_coverage` | content with no edge, split by review state (not a requirement) |
| `relationships_get_review_queue` | draft relationships needing human review |

`knowledge_graph_*` adds section/type/topic coverage, orphans, unresolved references, duplicates, review status, validation report and import readiness. Every ratio carries numerator, denominator and calculation.

## 8. Import/export and rollback

See `IMPORT_EXPORT_CONTRACT.md`. Imported relationships are tagged with `import_id`; rollback deletes only the drafts that import created and never a published row.

## 9. Security

- Reads are available to every connector key.
- Writes require a key whose scope is `draft_write`; a `read_only` key is refused.
- Payload size, batch size, graph depth and response size are capped.
- No SQL, filesystem or command access is exposed.

## 10. Full export

`relationships_export` takes the filters above (`relationshipType` is still accepted as a name for `relationType`), `pageSize` (or `limit`) up to 2000, `mode: full|compact`, and returns `relationships`, `total`, `returnedCount`, `hasMore`, `nextCursor`, `truncatedBySize`, `generatedAt`, `filters`, `sortOrder`, `sourceStores` (sessions) and `snapshotConsistency`.

| Reading | `snapshotConsistency` | Meaning |
|---|---|---|
| default | `live_keyset_no_snapshot` | no server state; a record edited while paging may be seen old or new |
| `snapshot: true` | `atomic_materialized_copy` | every match of all three stores is copied inside one `BEGIN IMMEDIATE` transaction of the single SQLite file |

A session (`snapshotId`) lives 24 hours; at most 4 are open; `release: true` frees one. Expired copies are deleted on the next export call, and the header answers `SNAPSHOT_EXPIRED` for 7 more days. Only `relationship_export_sessions` / `relationship_export_items` are written or deleted; no relationship, revision or legacy row is. Sessions carry `idsSha256`, `recordsSha256` and `compactRecordsSha256` (SHA-256 of one JSON record per line), so a saved JSONL file can be checked against the server.

`full` mode keeps every stored field, evidence and references included. `compact` keeps identity and state fields only.

Access is unchanged: a connector key (owner-issued; `read_only` is enough). Nothing of this is in the public site or app.

### The owner's command

```powershell
$env:MADAR_MCP_URL = Read-Host "Connector address"
php hosting/tools/relationships-export.php --out="D:/Madar Alhuda/exports/relationships"
```

The address holds the key: keep it in the environment only. Run the same command again to resume. It writes `relationships.jsonl` and `manifest.json` (counts, `uniqueCount`, `duplicateIds`, `missingIds`, pages, cursors, `fileSize`, `SHA256`, `completionStatus`); it reports `complete` only when the file's unique ids equal `totalMatchingRecords` and its hashes equal the server's. Options: `--filter=name=value` (repeatable), `--mode=compact`, `--page-size=100`, `--verify`, `--restart`, `--keep-snapshot`. The finished session is released.

## 11. Remediation

Correcting, replacing, merging, refreshing, retiring and rolling back existing relationships: see [Relationship Remediation](RELATIONSHIP_REMEDIATION.md).
