# Relationship Remediation, Replacement and Rollback

Part of the [Universal Relationship Engine](RELATIONSHIP_ENGINE.md). Implementation: `hosting/admin/relationship-remediation.php`; owner screen `hosting/admin/relationship-remediation-admin.php`; tests `hosting/tests/relationship_remediation_test.php` (synthetic data only).

It writes the same `relationship_records`, `relationship_revisions` and `relationship_reviews` tables as the rest of the engine. It is not a second relationship store.

## 1. Why a replacement and not an edit

A universal id is derived from (source, target, relation type). Correcting `quran_verse:2:183-185` to `quran_verse_range:2:183-185` changes the id, so it is a new record that supersedes the old one. The content id does not change. The old record is archived, never deleted.

A content revision refresh or an evidence update keeps the id and adds a revision.

## 2. Operations

| `type` | What it does |
|---|---|
| `REFRESH_CONTENT_REVISION` | Moves stored content revisions to the current ones, after the evidence is re-verified |
| `UPDATE_EVIDENCE` | Changes evidence, references, topics, description or confidence |
| `REPLACE_RELATIONSHIP` | Creates the canonical replacement and supersedes the old record |
| `LINK_EXISTING_REPLACEMENT` | Supersedes the old record by one that already exists |
| `FINALIZE_REPLACEMENT` | Publishes a staged replacement and archives the old record together |
| `MERGE_RELATIONSHIPS` | Folds other records of the same two items into the survivor (`relationshipId`) |
| `RETIRE_RELATIONSHIP` | Archives a record with no replacement |
| `LEGACY_REMEDIATION_PROPOSAL` | Stores a plan for a read-only legacy record. Changes nothing |

Common fields: `type`, `relationshipId`, `expectedRevision`, `reason`. Unknown fields are refused, so `authority` or `publicationStatus` cannot be sent.

| Field | Used by |
|---|---|
| `replacement` {sourceType, sourceId, targetType, targetId, relationType, direction, description, evidence, references, topics, confidenceLevel, priority, displayMode, displayOrder} | replace, legacy proposal; omitted fields are taken from the old record |
| `replacementId`, `replacementExpectedRevision` | link existing, finalize (revision only) |
| `publicationPlan`: `stage` (default) or `switch` | replace, link existing |
| `sourceRevision`, `targetRevision`, `evidenceVerification` {confirmed, note} | refresh |
| `changes` | update evidence |
| `merge` [{id, expectedRevision}], `mergeApproved` | merge |
| `excludedEvidence` [{sourceId, reference, reason}] | any operation that would leave old evidence behind |
| `scientificApproval` {confirmed, note} | owner approval of the **new** version |
| `acknowledgeContentRemoval` | retiring a published record |
| `allowArchived` | changing an archived record |

## 3. Preview, commit, rollback

1. **Preview** plans the operation and changes no relationship. It returns `classification` (`WOULD_REFRESH`, `WOULD_UPDATE`, `WOULD_CREATE_REPLACEMENT`, `WOULD_REUSE_EXISTING`, `WOULD_MERGE`, `WOULD_RETIRE`, `BLOCKED_LEGACY`, `BLOCKED_PUBLICATION`, `BLOCKED_REVIEW`, `BLOCKED_CONFLICT`, `INVALID`, `NO_CHANGE`), the old and proposed records, evidence that would be left out, publication and review impact, affected content, conflicts, blockers, warnings, `authorizationRequired` and rollback availability. When committable it returns a token `rm1.…` valid for 15 minutes.
2. **Commit** needs the same request, the token, a new `idempotencyKey` (8-100 characters) and `ownerConfirmed: true`. It plans again under the database write lock and refuses with `REVISION_CONFLICT` if anything the preview relied on changed (record revisions, publication state, content revisions, supersession links). A newer revision is never picked up silently.
3. **Rollback** is its own preview and commit, with a reason. It restores the earlier state as new revisions and archives records the operation created. It is refused (`ROLLBACK_CONFLICT`) if a later change touched them. A finalized replacement is rolled back before its stage. Nothing is removed from the operation log.

The token is bound to the request hash, the principal and the authority. Retrying a commit with the same `idempotencyKey` returns the stored result with `replayed: true`; the same key with another request is `IDEMPOTENCY_KEY_REUSED`.

## 4. Atomicity

All stores are one SQLite database. One operation is one `BEGIN IMMEDIATE` transaction: replacement, evidence, review entry, lineage, publication states, operation event and idempotency record are saved together or not at all. The old record is never archived in a separate step.

Batches (`{operations, atomicity, sha256?}`, at most 100):

- `atomicity: "batch"` — one transaction for all operations; any failure saves nothing.
- `atomicity: "per_operation"` — one transaction each, with per-operation results. It is **not** atomic as a batch. The same call with the same key resumes what did not finish.

A record named by two operations of one batch is `BATCH_OVERLAP`. Replacements run before the other operations. Rollback is per operation; undo a batch in reverse order.

## 5. Permissions

| | Connector key (`draft_write`) | Dashboard owner |
|---|---|---|
| Change drafts | yes | yes |
| Stage a draft replacement of a published record | yes | yes |
| Record a legacy proposal | yes | yes |
| Alter a published or archived record, finalize, publish | no | yes |
| Record a scientific approval | no | yes |

A `read_only` key can read and preview but cannot commit. Reviewer and editor accounts do not get the remediation screen. Authority comes from the server session, never from the request. Dashboard forms carry the CSRF token.

## 6. Publication protection

- A replacement is a new record: the old approval is not copied. Publishing it needs `scientificApproval`, or a review followed by `FINALIZE_REPLACEMENT`.
- `stage` keeps the old record published and visible while the replacement is a draft. There is no gap.
- `switch` publishes the replacement and archives the old one in one transaction. Both are never shown together.
- Publication blockers (unpublished end, non-canonical reference, stale revision, missing evidence) are never bypassed.
- The review queue approves a staged replacement but does not publish it; bulk publish and draft archive skip or refuse it.
- Removing a harmful link is its own operation (`RETIRE_RELATIONSHIP`) with an explicit acknowledgement.

## 7. Lineage and reads

`relationship_supersessions` holds `old_id`, `new_id`, operation, kind, reason, state (`staged`, `active`, `rolled_back`), previous and resulting revision, actor and time. Records read through `get` and `list` show `supersededByRelationshipId`, `supersedesRelationshipId`, `replacementState` and `replacementOperationId`.

| Read | Superseded records |
|---|---|
| `relationships_get`, `relationships_list`/`search`, `relationships_export`, `relationships_get_lineage` | included, annotated |
| for content, between, neighbors, graph, path, duplicates, broken, stale, conflicts, coverage, overview, knowledge graph reports | left out |

An import rollback keeps any record that takes part in a replacement. A superseded link cannot be created or updated again (`SUPERSEDED`).

The public website and the app do not read `relationship_records` today, so no change to either was needed.

## 8. Legacy records

Hadith and academy relationships are never written, hidden or suppressed. Any operation on them other than `LEGACY_REMEDIATION_PROPOSAL` is `BLOCKED_LEGACY`. A recorded proposal is a stored plan; applying it needs a separate migration that keeps provenance and is consistent in every read path. That migration does not exist yet.

## 9. MCP tools

| Tool | Writes |
|---|---|
| `relationships_preview_remediation` `{request}` | no |
| `relationships_commit_remediation` `{request, confirmation, idempotencyKey, ownerConfirmed}` | yes |
| `relationships_get_remediation_operation` `{operationId}` | no |
| `relationships_list_remediation_operations` `{relationshipId?, limit?, offset?}` | no |
| `relationships_preview_remediation_rollback` `{operationId}` | no |
| `relationships_commit_remediation_rollback` `{operationId, reason, confirmation, idempotencyKey, ownerConfirmed}` | yes |
| `relationships_get_lineage` `{relationshipId}` | no |

`relationships_preview_rollback`/`commit_rollback` remain the **import** rollback.

## 10. Error codes

| Code | Meaning |
|---|---|
| `REVISION_CONFLICT` | the record, its content or its replacement changed; preview again |
| `INVALID_CANONICAL_TYPE` | the reference resolves but its type or id is not canonical |
| `TOKEN_INVALID`, `TOKEN_MISMATCH`, `TOKEN_PAYLOAD_MISMATCH`, `TOKEN_EXPIRED` | confirmation token not usable |
| `OWNER_CONFIRMATION_REQUIRED` | `ownerConfirmed` missing |
| `PERMISSION_DENIED` | needs the dashboard owner |
| `LEGACY_PROTECTED` | legacy record |
| `PUBLICATION_BLOCKED`, `ARCHIVED_RELATIONSHIP` | publication state refuses it |
| `SCIENTIFIC_REVIEW_REQUIRED`, `EVIDENCE_VERIFICATION_REQUIRED`, `MERGE_NOT_APPROVED` | a human decision is missing |
| `EVIDENCE_EXCLUSION_REASON_REQUIRED` | evidence would be dropped without a reason |
| `DUPLICATE_DETECTED` | the canonical link already exists; reuse it |
| `SELF_REPLACEMENT`, `REPLACEMENT_CHAIN_CONFLICT`, `ALREADY_SUPERSEDED`, `REPLACEMENT_ALREADY_STAGED`, `NOT_EQUIVALENT`, `NOTHING_STAGED` | lineage rules |
| `OPERATION_ALREADY_COMPLETED`, `IDEMPOTENCY_KEY_REUSED`, `INVALID_IDEMPOTENCY_KEY` | execution control |
| `ROLLBACK_CONFLICT` | later changes, or the operation is not committed |
| `INVALID_BATCH`, `BATCH_OVERLAP`, `MANIFEST_HASH_MISMATCH` | batch manifest |

## 11. Examples

All ids are placeholders. Each request goes to preview first; commit sends the same object.

**Canonical replacement** (owner; publish and switch):

```json
{"type":"REPLACE_RELATIONSHIP","relationshipId":"rel2-OLD","expectedRevision":2,"reason":"verse range stored as a single verse",
 "replacement":{"targetType":"quran_verse_range"},"publicationPlan":"switch",
 "scientificApproval":{"confirmed":true,"note":"reviewed the new version"}}
```

With a connector key use `"publicationPlan":"stage"` and no approval; the owner later sends `FINALIZE_REPLACEMENT` with `replacementExpectedRevision`.

**Revision refresh**:

```json
{"type":"REFRESH_CONTENT_REVISION","relationshipId":"rel2-ID","expectedRevision":2,"reason":"hadith revised",
 "sourceRevision":3,"evidenceVerification":{"confirmed":true,"note":"the cited passage is unchanged"}}
```

**Existing replacement** (preview of a replacement answered `DUPLICATE_DETECTED`):

```json
{"type":"LINK_EXISTING_REPLACEMENT","relationshipId":"rel2-OLD","expectedRevision":2,"reason":"canonical record already exists",
 "publicationPlan":"switch","replacementId":"rel2-NEW","replacementExpectedRevision":2}
```

**Semantic merge**:

```json
{"type":"MERGE_RELATIONSHIPS","relationshipId":"rel2-KEEP","expectedRevision":2,"reason":"seasonal and thematic express one link",
 "merge":[{"id":"rel2-DROP","expectedRevision":2}],"mergeApproved":true,
 "excludedEvidence":[{"sourceId":"source-1","reference":"entry 1","reason":"repeats the kept evidence"}]}
```

**Legacy blocked**: any operation on `rel-…` answers `BLOCKED_LEGACY`. Only this is stored, and nothing changes:

```json
{"type":"LEGACY_REMEDIATION_PROPOSAL","relationshipId":"rel-LEGACY","expectedRevision":3,"reason":"wrong Quran type",
 "replacement":{"targetType":"quran_verse_range"}}
```

**Rollback**:

```json
{"operationId":"rmo-ID"}
```

then commit with `{"operationId":"rmo-ID","reason":"…","confirmation":"rm1.…","idempotencyKey":"…","ownerConfirmed":true}`.

## 12. Using it for the audit findings

Nothing below has been run. Each needs its own approval, a fresh export of current revisions and a database backup.

- **KG-001 (stale content revisions)** — list with `relationships_find_stale`; a person verifies the evidence of each; `REFRESH_CONTENT_REVISION` in batches of at most 100. Published records need the owner.
- **KG-003 (wrong Quran type)** — `REPLACE_RELATIONSHIP` per record; `DUPLICATE_DETECTED` means `LINK_EXISTING_REPLACEMENT`. Legacy records stay blocked: record proposals only.
- **KG-005 (semantic duplicates)** — a person decides each group; `MERGE_RELATIONSHIPS` with `mergeApproved`, or `RETIRE_RELATIONSHIP`. Nothing merges automatically.

The dashboard screen handles one record at a time on purpose. There is no unrestricted bulk button, and batches go through MCP or a reviewed script.

## 13. Feature registration

Restricted owner feature; no public page, feed, sitemap entry or SEO/GEO surface. The owner screen is available in Arabic and English. Source attribution travels with the evidence it already had. Publication and withdrawal follow section 6. No personal data beyond the acting account name in the operation log.

## 14. Known limits

- The ordinary create path still accepts a range id typed as `quran_verse`; remediation refuses it, but creation does not yet.
- No migration for legacy records (section 8).
- Schema changes are additive (`relationship_supersessions`, `relationship_operations`, `relationship_operation_events`), created on first use. Back up `library.sqlite3` before the first remediation.
- After any remediation has run, reverting the code would make superseded records appear in reads again; roll operations back first.
