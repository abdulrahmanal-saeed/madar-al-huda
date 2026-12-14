# Error Codes

MCP V2 answers are either a successful `structuredContent` object or an `isError: true` text result. Validation tools prefer structured results; commit tools throw a readable message with the code prefix.

## Resolution

| Code | Meaning | What to do |
|---|---|---|
| `NOT_FOUND` | no record / invalid grammar | check the id; list/search |
| `AMBIGUOUS` | several content types match | pass `contentType` |
| `UNPUBLISHED` | publication required but not published | use a published record or save as draft |
| `UNSUPPORTED_TYPE` | unknown content type | `catalog_list_types` |
| `REVISION_MISMATCH` | supplied revision ≠ current | re-read the record |
| `UNRESOLVED` | reference could not be resolved | queue/report; never fabricate |

## Relationship fields

| Code | Meaning |
|---|---|
| `UNSUPPORTED_FIELD` | a field not allowed by the contract (e.g. publication status) |
| `INVALID_RELATION_TYPE` | code not in the registry |
| `RELATION_TYPE_NOT_ALLOWED` | registry does not allow this source→target pair |
| `INVALID_DIRECTION` | not `directed`/`symmetric` |
| `MISSING_SOURCE` / `MISSING_TARGET` | empty id |
| `SELF_REFERENCE` | a record related to itself |
| `MISSING_DESCRIPTION` | neither Arabic nor English description |
| `MISSING_EVIDENCE` | this type requires evidence |
| `TOO_MUCH_EVIDENCE` | more than 20 evidence entries |
| `INVALID_CONFIDENCE` / `INVALID_DISPLAY` | enum violation |
| `MISSING_REVISION` | update without `expectedRevision` |
| `ID_MISMATCH` | supplied id is not the derived one |
| `INVALID_CANONICAL_TYPE` | a Quran type that does not match its id (a range typed `quran_verse`, `2:5-5`, `002`); create, update, batch and import refuse it and never convert it |
| `UNRESOLVED_SOURCE` / `UNRESOLVED_TARGET` | end does not resolve |
| `DUPLICATE_IN_BATCH` | two items in the same payload |
| `DUPLICATE_LEGACY` | the same link exists in the hadith/academy store |
| `PUBLISHED_IMMUTABLE` | published relationship cannot be changed by MCP |
| `LEGACY_READ_ONLY` | legacy row cannot be archived here |

## Confirmation

| Code | Meaning |
|---|---|
| `TOKEN_INVALID` | absent/malformed/not issued here |
| `TOKEN_MISMATCH` | another key, scope or operation |
| `TOKEN_PAYLOAD_MISMATCH` | the payload is not the previewed one |
| `TOKEN_EXPIRED` | older than 15 minutes |
| `TOKEN_REPLAY` | already committed; an identical retry returns the stored result |
| `REPLAYED` (flag) | result returned from the stored commit |

## Import

| Outcome | Meaning |
|---|---|
| `accepted` | will be written as a draft |
| `duplicate` | already exists (universal or legacy); not written |
| `unchanged` | same content; not written |
| `unresolved` | queued, not linked |
| `invalid` | malformed/unsupported; not written |
| `conflict` | revision or publication conflict; not written |

## Relationship remediation

`relationships_*_remediation*` errors (`REVISION_CONFLICT`, `INVALID_CANONICAL_TYPE`, `LEGACY_PROTECTED`, `ROLLBACK_CONFLICT`, …) are listed in [Relationship Remediation](RELATIONSHIP_REMEDIATION.md#10-error-codes). `SUPERSEDED` is also returned by the ordinary create/update and import paths.

## Transport / access

| Code | Meaning |
|---|---|
| `-32700` | JSON parse error |
| `-32600` | invalid request id |
| `-32601` | method not found |
| `-32001` | request too large (HTTP 413) |
| `-32002` | too many simultaneous requests (HTTP 429) |
| `-32003` | `READ_ONLY_KEY` (HTTP 403) |
| `RATE_LIMITED` | hourly allowance spent; follow `Retry-After` |

## Success semantics

`success: true` on a preview means the preview was produced, **not** that anything was saved. `saved: true` appears only after a verified write. `published` is `false` on every MCP write. `scientificReviewStatus` is never changed by a structural success.
