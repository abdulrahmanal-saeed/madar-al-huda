# Implementation Tracker — MCP V2

Branch: `feature/mcp-v2-content-catalog` (merged into `main` at the owner's request)
Started: 9 December 2026
Last updated: 9 December 2026

Legend: **done** = implemented and locally tested; **partial** = implemented with a named limit; **pending** = not done and needs the owner or more work; **blocked** = needs access/decision.

## Milestone 1 — Architecture Audit + Content Resolver

| Item | Status | Evidence |
|---|---|---|
| Audit of MCP, storage, auth, existing relationships, CI | done | `ARCHITECTURE_AUDIT.md` |
| No parallel DB/service; reuse existing stores | done | adapters in `relationships-v2.php` |
| Canonical resolver, legacy ids, batch, ambiguity, revision/publication checks | done | `catalog.php`, `catalog_test.php` |
| Independent branch + permanent tracker | done | this file |
| Hadith/academy data snapshot against baseline | partial | `hosting/tools/mcp-v2-audit.php`; a real baseline is produced on the server by the owner |

## Milestone 2 — Content Catalog + Read-only MCP Tools

| Item | Status |
|---|---|
| Type registry, records from library/hadith/fiqh/academy/package overlay | done |
| Discovery/search/get/batch/children | done |
| Arabic/English search with folding | done |
| Null unknowns, no invented durations/languages/reviews | done |
| Read-only tool annotations, pagination, size guard | done |

## Milestone 3 — Universal Relationship Engine + Legacy Compatibility

| Item | Status |
|---|---|
| Universal record model, revisions, deterministic ids | done |
| Registry with semantics, evidence levels, direction, inverse, duplicate rules | done |
| Read-only hadith adapter (ids/evidence/states preserved) | done |
| Read-only academy adapter | done |
| No migration, no duplicate rows | done |
| Legacy duplicate detection by pair+type | done |

## Milestone 4 — Relationship Read / Validate / Preview / Commit

| Item | Status |
|---|---|
| Read/list/get/for-content/between/search | done |
| Neighbors/graph caps/path | done |
| Validate single/batch with codes and blockers | done |
| Create/update/batch/archive preview+commit | done |
| Token binding, expiry, idempotent replay, atomic commit | done |
| No publication/approval | done |

## Milestone 5 — Topics, Classification and Coverage

| Item | Status |
|---|---|
| Taxonomy table, bootstrap examples marked proposed | done |
| Import/upsert/mapping preview+commit | done |
| Arabic search with/without diacritics | done |
| Duplicates/unclassified/coverage | done |
| `knowledge_graph_*` reports with auditable ratios | done |

## Milestone 6 — Bulk Import and Export

| Item | Status |
|---|---|
| Package validation (manifest/schema/records), aliases, limits | done |
| Existing-relationship matching, unresolved queue | done |
| Draft import, idempotency, history | done |
| Export | done |
| Rollback preview/commit | done |
| Google Drive direct fetch | pending (by design: owner exports JSON; no hidden network dependency) |
| `content-sequences`, duration metadata, Eghtanem pool files applied | pending (accepted as documentation; not applied in v1 of the importer) |
| Ramadan V2 / Tafsir Journey adapters | partial: package-owned catalog records work; their specific schemas are not yet present to test against |

## Milestone 7 — Admin Dashboard Integration

| Item | Status |
|---|---|
| Catalog page, search, metadata form | done |
| Relationship manager (list/filter/create draft/archive) | done |
| Topic page (list/upsert/coverage) | done |
| Graph explorer | done: bounded SVG neighborhood, depth/node/edge caps, summary reports |
| Import center (dry run/commit/history/rollback UI) | done |
| Same backend services as MCP | done |
| Scientific review workflow | partial: existing dashboard workflows remain; no new universal review UI |
| Unresolved identifier management UI | done: list + resolve/reject (closing does not create a link) |

## Milestone 8 — Eghtanem Waqtak Content Pool Queries

| Item | Status |
|---|---|
| Eligible content, duration, topic, sequence, prerequisites, related, media, coverage | done |
| Published-only by default; drafts explicit | done |
| No invented duration | done |
| Building the Eghtanem Waqtak product | not in scope (correct) |

## Milestone 9 — Security, Performance, Documentation, Tests

| Item | Status |
|---|---|
| Key scope `read_only` + tool annotation check | done |
| Token/replay/size/depth limits | done |
| No SQL/filesystem/commands; no secret leakage in tool errors | done |
| Synthetic scale test | done: 3,000 records / 2,000 relationships; see `PERFORMANCE.md` |
| Documentation set + tool manifest | done |
| Regression tests | done for the touched families (hadith/academy/fiqh/articles/admin) |
| Full `mobile-ci` run on GitHub | pending: not executed here (local PHP tests only) |
| Owner UI for setting a key's scope | done: create/limits forms on the ChatGPT page (`agent-view.php`) |

## Milestone 10 — Deployment and MCP Verification

| Item | Status |
|---|---|
| Same endpoint, auth, protocol, tool names | done |
| Deployment plan | done: `DEPLOYMENT_PLAN.md` |
| Production deployment | **done**: merged to `main` and the Hostinger deploy workflow run 48358730091 completed successfully (2026-12-09) |
| Reconnect ChatGPT/Claude integration | **not done** (owner action) |
| Local MCP smoke test (real `php -S` + JSON-RPC) | done: `initialize` → version 2.0.0, `tools/list` → 198 tools, `catalog_overview` → 114 surahs, `catalog_resolve_id("2:255")` → `quran_verse`; a `read_only` key read successfully and was refused a commit tool with 403 |
| Real `tools/list` smoke test after deploy | partial: the live server now returns the 93 new names in `list_sections`; the connected client still caches the old list until it reconnects |
| Merge PR | **not done** (owner approval required) |

## Deliverables checklist

1. Architecture audit — done
2. Universal catalog — done
3. Canonical resolver — done
4. Universal engine — done
5. Type registry — done
6. Topics taxonomy — done (bootstrap proposed + importer)
7. Catalog tools — done (31)
8. Relationship tools — done (36)
9. Topics tools — done (16)
10. Coverage/analysis tools — done (10)
11. Bulk import — done (documented limits)
12. Bulk export — done
13. Legacy hadith adapter — done
14. Migration/rollback scripts — adapter means no migration; audit + rollback tools done
15. Admin catalog — done
16. Admin relationship manager — done
17. Graph explorer — done (bounded SVG neighborhood)
18. Scientific review workflow — partial (existing workflows; no new review screen)
19. Unresolved identifiers management — done (queue + resolve/reject)
20. Eghtanem queries — done
21. Security/permissions — done (scope column; UI pending)
22. MCP docs — done
23. Tool manifest — done (`tool-manifest.json`, generated)
24. Automated tests — done
25. Performance report — done (`PERFORMANCE.md`)
26. Deployment plan — done
27. Execution tracker — this file
28. Draft PR(s) — branch and merge commit pushed to `main`; no PR needed now.

## Resume point

If a session ends here: the branch is complete for milestones 1–6, 8 and 9 except the named partials. Continue with:

1. real package adapters once the Ramadan/Tafsir Journey JSON samples are available;
2. open the draft PR from the pushed branch (URL above) for owner review;
3. reconnect the MCP client (`/mcps`) so its tool list refreshes, then run a real `tools/list` + draft commit readback smoke test;
4. consider adding `catalog_performance_test.php` to CI behind a non-blocking job (it asserts timings on a shared runner).

## Hardening pass — `fix/mcp-v2-production-hardening`

Started 9 December 2026 after the live production review.

| Item | Status |
|---|---|
| Resolver: real legacy hadith entry index, series two-part/three-part aliases, section aliases | done |
| 11 broken legacy relationships root-caused (episode id form) | done, awaiting deploy verification |
| Academy media join (active slots + variants, per-language durations, subtitles) | done |
| Readiness published numerator includes legacy adapters | done |
| Prophet-story file-backed discovery | done |
| Topic review path (dashboard only) | done |
| Relationship review path + append-only history (dashboard only) | done |
| Broken-target queue preview/commit | done |
| Drive package import (JSON + Docs, read-only) | done |
| Import metadata files (sequences, durations, eligibility) | done |
| Report-only import files separated | done |
| Scale test 75k/150k/300k records, 10k/50k/100k relationships | done |
| Production deployment of this branch | pending owner approval |
| Post-deployment smoke test | pending deployment |

See `PRODUCTION_AUDIT.md`, `PRODUCTION_FIXES.md`, `RESOLVER_FIX_REPORT.md`, `BROKEN_RELATIONSHIPS_REPORT.md`, `MEDIA_INTEGRATION_REPORT.md`, `COVERAGE_ACCURACY_REPORT.md`, `IMPORT_READINESS_REPORT.md`, `PERFORMANCE_V2_REPORT.md`, `POST_DEPLOYMENT_SMOKE_TEST.md`.
### Hardening pass evidence

- Draft PR: https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/267
- Branch: `fix/mcp-v2-production-hardening`
- CI on commit `7481a64`: **all checks succeeded** (Secrets & policy, Quran Edge Function, Format/analyze/test, Android debug build, academy media verify).
- Local scale results: see `PERFORMANCE_V2_REPORT.md`.
- Tool count: **206** (198 + 2 broken-queue + 4 Drive + 1 review-history).

Remaining after this pass: owner approval to merge/deploy, then run `POST_DEPLOYMENT_SMOKE_TEST.md` against production.
### Review follow-up (same PR #267)

- Drive manifest completeness, real SHA-256, total byte cap, duplicate-name conflicts and missing/unreadable files: done.
- Chunked/resumable relationship import (200 per chunk) with chunk tracking, idempotency and rollback: done.
- `relationship-update-proposals` updates drafts with `expectedRevision`; published rows refused: done.
- Revision checks for duration/sequence/eligibility metadata: done.
- Stored runtime state vs actual endpoint resolution split; `knowledge_graph_runtime_verification` added: done.
- SQL pagination/indexed relationship reads; 100k test peak 384 MB: done.
- Regression tests: `catalog_drive_test`, `catalog_chunk_test`, `catalog_test`, `catalog_scale_test`.
- Tool count: 206.
### Review follow-up evidence (latest)

- PR: https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/267
- Latest code commit: `47c7fa9`
- CI on `47c7fa9`: **all checks succeeded** (Secrets & policy, Quran Edge Function, Format/analyze/test, Android debug build, academy verify).
- New regression tests: `catalog_chunk_test.php`; expanded `catalog_drive_test.php` for missing files, hash mismatch, duplicate names, missing manifest and total size.
- Tool count: **206**.
### Production hardening deployment (PR #267)

- Merged to `main` at `39878c0`; PR is closed/merged.
- Deploy run `48387327372` attempt 2 succeeded after a transient SSH failure on attempt 1.
- Live tool list: 206 total; 101 catalog/graph tools.
- Live validation: broken relationships 0; `mh:nawawi-1` resolves; `ADV-AQD-01` media/durations present; academy lessons with media 360; prophet stories 25 / episodes 100.
- Live readiness: published 189 / 846; the denominator rose because 192 MCP drafts were created after the earlier 654-row review.
- Actual runtime verification remains separate; stored unverified count is 194 while actual broken is 0.