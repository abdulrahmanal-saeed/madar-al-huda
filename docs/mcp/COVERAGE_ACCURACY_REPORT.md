# Coverage Accuracy Report

## Defect

`knowledge_graph_import_readiness` reported:

```json
{"numerator": 0, "denominator": 654, "value": 0,
 "calculation": "published relationships / all relationships"}
```

while `relationships_overview` reported 189 published of 654. The numerator counted only `relationship_records` (the new universal table), excluding the 649 hadith and 5 academy legacy adapters.

## Fix

Readiness now uses one `relationshipAll()` list (universal + legacy), de-duplicated by each record's id. The published numerator is the number of records whose `publicationStatus` is `published`. The denominator is the actual list length (never `max(1, …)`).

The report separates:

1. `dataProduction` — external, not inferred;
2. `importReady` — schema/storage only;
3. `scientificApproval` — approved / all, human decision;
4. `publicationReady` — published / all, human action;
5. `actualPublicationCoverage` — same measured ratio, explicit;
6. `contentPublicationCoverage` — published catalog records / all;
7. `topicMappingCoverage` — mapped records / all;
8. `runtimeAvailability` — relationships with stored `runtimeVerificationStatus` not unresolved/unverified / all.

Expected production value after deploy: **189 / 654 ≈ 0.289** (28.9%), with the exact live count recomputed on each call.

## Consistency

- `relationships_overview` uses `relationshipAll()`.
- `knowledge_graph_overview` uses `relationshipAll()`.
- `relationships_get_coverage` groups `relationshipAll()`.
- `catalog_get_coverage` uses the same catalog records and relationship endpoints.
- `topics_get_coverage` uses the mapping table and catalog records.

No relationship is counted twice: each record has one id; legacy rows keep their original ids.

## Empty/zero rules

- A denominator of zero returns `value: null`, not 0 or 100%.
- A zero denominator is shown with its calculation.
- A structurally valid draft is not counted as published.
- Zero unresolved references is not used as a claim that every import package is ready.
