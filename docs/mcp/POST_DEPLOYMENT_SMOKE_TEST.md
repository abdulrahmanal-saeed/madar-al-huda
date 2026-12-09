# Post-Deployment Smoke Test

Run only after the owner-authorised deployment of `fix/mcp-v2-production-hardening`.

## 1. Tool registry

- `initialize` → `serverInfo.version` starts with `2.0.0`.
- `tools/list` → **206** tools (198 + 2 broken-queue + 4 Drive + 1 review-history + 1 actual-runtime verification).
- The old tools (`list_sections`, `hadith_*`, `fiqh_*`, `article_*`, `academy_*`) are still present.

## 2. Resolver

| Reference | Expected |
|---|---|
| `2:255` | OK |
| `2:255-257` | OK |
| `ar-tafsir-ibn-kathir:2:255` | OK |
| `FND-AQD-01` | OK |
| `hadeethenc:4211` | OK, revision 9 (production stable id) |
| `mh:nawawi-1` | OK through `nawawi-40` entry index |
| `s-9ca73c08c3bd/ep-9b4f5350c00d0787` | OK |
| `s-9ca73c08c3bd/s1/ep-9b4f5350c00d0787` | OK (alias) |
| `seerah/ep-9b4f5350c00d0787` | OK (declared-section alias) |
| `seerah/s1/ep1` | `NOT_FOUND` (placeholder; documented) |
| `QTJ-001` | `NOT_FOUND` until its package is imported |

## 3. Broken relationships

`knowledge_graph_validation_report` must return **0 broken** (the 11 `legacy_hadith` seerah targets now resolve). If any row remains, its `target.id` and `target.code` are in the report; queue it with the graph-page button or `relationships_commit_broken_queue`; do not retarget it.

## 4. Academy media

`catalog_get_item("ADV-AQD-01", contentType: "academy_lesson")` must show:

- `availableMedia` includes `audio`, `video`, `subtitle`;
- `actualAudioDuration` 1487 (Arabic compatibility field);
- `mediaDetails.audio.en` 1492;
- `mediaDetails.subtitles.ar` and `.en` = `ready`;
- `estimatedReadingDuration` null;
- at least one active variant.
`catalog_overview` must count 360 academy lessons with media (or the live equivalent).

## 5. Coverage

`knowledge_graph_import_readiness`:

- `publicationReady.ratio.numerator` equals the published count in `relationships_overview` (expected 189);
- denominator 654 (or live total);
- `value` ≈ 0.289;
- no `max(1, …)` fallback.

## 6. Eghtanem

`catalog_get_eligible_content` with 10 minutes / `ar` / `sabr` may legitimately return zero because the taxonomy has no mappings. The response must include `diagnostics.reason` (`no_topic_mapping_or_topic_field`). With a synthetic isolated dataset, 5/10/15/30/60-minute scenarios are covered by `catalog_test.php`.

## 7. Topics and review

- `topics_search("الصبر")` → `sabr`.
- The dashboard topics page shows approve/reject buttons for owner/reviewer only.
- A topic review is append-only in the audit log; MCP cannot approve.
- A relationship review decision is append-only; MCP can read it, not write it.
- `thematic` cannot be approved as direct evidence by the engine.

## 8. Import and Drive

- `catalog_drive_status` → configured or a clear reason.
- `catalog_drive_inventory` on a readable folder → files only, no content.
- `catalog_drive_preview_import` → files/skipped/counts/token; nothing saved.
- `catalog_drive_commit_import` with the same folder, token and `ownerConfirmed=true` → drafts only.
- A second commit of the same package → `alreadyImported`/replay, not a duplicate.
- Remove one manifest-listed file or alter one byte: preview/commit must be refused (missing/hash mismatch), never partially imported.
- A package above 8 MiB total (Docs included) must be refused.
- More than 200 relationships: `catalog_import_status` shows chunk counts; a retry resumes; rollback removes all drafts from the import.
- `knowledge_graph_runtime_verification` is separate from the stored runtime ratio in `knowledge_graph_import_readiness`.

## 9. Security

- A `read_only` key succeeds on `catalog_search` and is refused on `catalog_drive_commit_import` / `relationships_commit_*` with HTTP 403 `READ_ONLY_KEY`.
- A token from another payload/key/operation is refused.
- 429 responses include `Retry-After`; clients pace calls.

## 10. Rollback

- Code: redeploy the previous commit; new tables are additive.
- Data: no legacy row was migrated. A bad import is rolled back with the import id (drafts only).
