# Production Verification — MCP V2

Date: 9 December 2026
Main commit: `fdf98a4` (merge), `fb00e68` (tracker)
Deploy workflow: `Deploy hosted admin to Hostinger`, run **48358730091**, conclusion **success**.

## 1. Server-side tool registry

The live MCP server (namespace `personal_quran_abdulrahmanalsaee`) exposes **198 tools**, including all 93 MCP V2 tools. `list_sections` returns `catalog_graph_tools` with the new names.

## 2. Live catalog counts

`catalog_overview` (read-only) on the production database:

| Content type | Total | Published | Reviewed |
|---|---:|---:|---:|
| hadith | 48,300 | 82 | 82 |
| hadith_chapter | 15,680 | 66 | 66 |
| hadith_book | 17 | 1 | 1 |
| academy_lesson | 360 | 360 | 360 |
| academy_activity | 366 | 366 | 366 |
| academy_assessment | 393 | 393 | 393 |
| academy_flashcard | 2,816 | 2,816 | 2,816 |
| academy_question | 2,724 | 2,724 | 2,724 |
| fiqh_issue | 200 | 200 | 200 |
| article | 100 | 100 | 100 |
| name_of_allah | 99 | 99 | 99 |
| dua | 307 | 307 | 307 |
| companion_story | 97 | 97 | 97 |
| seerah_episode | 66 | 66 | 66 |
| quran_surah | 114 | 114 | 114 |
| **catalog total** | **71,794** | **7,933** | **7,133** |

Publication states: published 7,933 · draft 63,847 · archived 1 · unknown 13 (derived academy level/track records with no store status).

## 3. Resolver

- `2:255` → `quran_verse:2:255`, published.
- `hadeethenc:4211` → `hadith:hadeethenc:4211`, published, revision 9.
- `mh:nawawi-1` → `NOT_FOUND`. This is expected in production: the Nawawi book id is `nawawi-40` and its hadiths use `hadeethenc:*` stable ids. No record was invented.

## 4. Knowledge graph

`knowledge_graph_overview`:

- total relationships **654**
  - `legacy_hadith` **649** (read-only adapter, original ids/evidence/states preserved)
  - `legacy_academy` **5**
- published **189**, draft **465**
- content with at least one relationship: **392 / 71,794**
- reviewed content: **7,133 / 71,794**
- reviewed with relationships: **96**
- reviewed without relationships: **7,037**
- content with draft proposals: **259**
- content with unresolved references: **0**

The 649 legacy hadith relationships match the earlier review baseline (649 total, 189 published, 460 drafts). No relationship was copied or created by the deployment.

## 5. Topics and validation

- `topics_search("الصبر")` returns the bootstrap topic `sabr` with `reviewStatus: proposed`.
- `relationships_validate_batch` on a synthetic hadith ↔ Quran link returned: `valid: true`, `created: 1`, no errors, no blockers. **Nothing was committed.**

## 6. Rate limiting observed

The live host answered HTTP 429 after a short burst of reads (about three calls in quick succession). The tools themselves returned normally when spaced; this is the connector/host rate limit, not a tool error. Clients should follow `Retry-After`/pace calls, as the existing MCP instructions already say.

## 7. Not done in production

- No relationship draft was committed during verification.
- No content, metadata or publication state was changed.
- Google Drive MCP is not connected; it is optional and separate from the Madar MCP.

## Hardening deployment (PR #267)

- Merge commit: `39878c0`
- Deploy workflow run `48387327372`: first attempt failed in the SSH step (transient); rerun attempt 2 succeeded.
- Live server `list_sections` exposes **101** catalog/graph tools (206 total), including Drive import, broken-target queue and actual runtime verification.

Live checks after deployment:

| Check | Result |
|---|---|
| `knowledge_graph_validation_report` | broken 0, conflicts 0, duplicates 0, unresolved 0 |
| `catalog_resolve_id("mh:nawawi-1")` | OK → `hadith:hadeethenc:66511`, published |
| `catalog_get_item("ADV-AQD-01")` | audio ar 1487s, en 1492s, subtitles ar/en ready, reading null, 4 active variants |
| `catalog_overview` | 71,919 records; 360 academy lessons with media; 25 prophet stories / 100 episodes |
| `knowledge_graph_import_readiness` | published 189 / 846 (live total changed from 654 due 192 MCP drafts created after the earlier review) |
| Stored runtime | 194 unverified/unresolved stored; actual broken is 0, showing the separation clearly |

The legacy relationship count remains 649 hadith + 5 academy; no legacy row was deleted, retargeted or republished.