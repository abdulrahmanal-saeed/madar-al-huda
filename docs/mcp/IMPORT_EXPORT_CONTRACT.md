# Import / Export Contract

Implementation: `hosting/admin/catalog-import.php`; tools `relationships_import_contract`, `relationships_preview_import`, `relationships_commit_import`, `catalog_preview_import`, `catalog_commit_import`, `relationships_export`, `catalog_export`, rollback tools.

## 1. Package shape

A package is one JSON object. No file is trusted because of its name; the manifest, schema version and every record are validated.

```json
{
  "schemaVersion": 2,
  "importManifest": {
    "schemaVersion": 2,
    "packageId": "…",
    "source": "content-relationships-project",
    "generatedAt": 0,
    "counts": {},
    "files": { "content-catalog.json": { "sha256": "…" } }
  },
  "contentCatalog": [
    { "contentType": "ramadan_session", "originalId": "…", "title": {"ar":"…","en":"…"}, "publicationStatus": "draft" }
  ],
  "newRelationships": [
    { "sourceType": "quran_verse", "sourceId": "2:255", "targetType": "hadith", "targetId": "mh:nawawi-1",
      "relationType": "supporting_evidence", "direction": "directed",
      "description": {"ar":"…","en":"…"},
      "evidence": [{"sourceId":"…","reference":"…","note":{"ar":"","en":""}}] }
  ],
  "existingRelationships": [ … ],
  "relationshipUpdateProposals": [ … ],
  "topicsTaxonomy": [ … ],
  "contentTopicMappings": [ … ],
  "unresolvedIdentifiers": [ … ]
}
```

Accepted aliases for file-shaped keys: `content-catalog`, `relationships-master`, `new-relationships`, `existing-relationships`, `relationship-update-proposals`, `topics-taxonomy`, `content-topic-mappings`, `unresolved-identifiers`. Each may be a list or an object with `records`/`items`/`relationships`/`topics`/`mappings`.

Files described by the brief but not applied in this version: `relationship-types.json` (the code registry is authoritative), `validation-report.json`, `scientific-review-queue.json`, `content-sequences.json`, `content-duration-metadata.json`, `eghtanem-waqtak-content-pool.json`, `eghtanem-waqtak-eligibility.json`. They are accepted as documentation, not silently applied.

## 2. Validation rules

- `schemaVersion` must be 2; manifest schema 2.
- A local content type must resolve in its own store; a package cannot create phantom library/hadith/fiqh/academy content.
- Package-owned types (`extensible: true`: Ramadan, Tafsir Journey, future journeys) may be defined by catalog metadata.
- A relationship is accepted only when both ends resolve and the type allows the pair. Package-owned content defined in the same package resolves for that preview as a **draft** (never as published).
- A record with an unresolved end goes to `relationship_unresolved`, not to the graph.
- Updating an existing catalog metadata row requires its `expectedRevision`; the preview reports a conflict instead of overwriting.
- A mapping may point at a topic or content record defined earlier in the same package; it is accepted in preview and committed after both are written.
- A logical duplicate (same pair + relation type) in the universal or legacy stores is reported `duplicate`; nothing is written.
- Imported publication state is still draft. A package cannot publish.
- QoS: at most 1,000 records per file, 4 MiB per request, 200 relationships per batch, 500 mappings per preview.

## 3. Preview outcome

`counts`: `catalog`, `relationships`, `topics`, `mappings`, `unresolved`, `invalid`, `duplicates`, `unchanged`.

Lists: `catalog[]`, `relationships[]`, `topics[]`, `mappings[]`, `unresolved[]`, each with index/outcome/errors.

Preview includes a token `rt2.<expiry>.<hex>`, bound to the package hash. Nothing is saved.

## 4. Commit

`catalog_commit_import` / `relationships_commit_import` need:

- the same package (hash checked);
- the token;
- `ownerConfirmed: true`.

One transaction. Catalog metadata, valid relationships, topics and mappings are written; unresolved payloads are queued. Existing records are never duplicated. A second upload of the same package returns `alreadyImported: true` with the previous import id.

## 5. Idempotency

- Same token + same package → stored result, `replayed: true`.
- Same package, new preview, after a successful import → `alreadyImported: true`.
- Different package with a token from another package → `TOKEN_PAYLOAD_MISMATCH`.

## 6. Rollback

`relationships_preview_rollback(importId)` shows how many drafts would be deleted and how many published rows are untouched. `relationships_commit_rollback`:

- deletes `relationship_records` with that `import_id` and `publication_status <> 'published'`;
- deletes their revision rows (the only allowed revision delete; the audit log records the rollback);
- marks the import `rolled_back` and the unresolved queue rows `rolled_back`;
- never touches a published relationship, a legacy store, or a catalog overlay.

Catalog metadata rollback is not automatic; export the affected records before import if an exact restore is required. The audit log and `catalog_import_items` keep the import history.

## 7. Export

`catalog_export` returns `{schemaVersion, exportedAt, catalog, relationships, topics, mappings}`. `relationships_export` returns relationships only, in pages that reach every record (cursor and 24-hour export sessions: `RELATIONSHIP_ENGINE.md` section 10). `catalog_export` stays bounded at 2000 relationships and says so with `relationshipsTotal` / `relationshipsTruncated`. Legacy rows are included with `readOnly: true` and their original ids, so a re-import recognises them as duplicates.

## 8. Drive / Google Docs

The server does not fetch Google Drive in these tools. The owner exports the JSON source from Drive/Docs, validates it locally, and uploads it. This avoids a hidden network dependency and keeps imported text untrusted data, never instructions.
