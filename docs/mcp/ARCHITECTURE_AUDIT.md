# Phase 0 — Architecture Audit

Audit date: 9 December 2026. Branch: `feature/mcp-v2-content-catalog` (from `main` at `209ce9e`).

## 1. MCP server

- **Endpoint:** `/admin/mcp/<64-hex secret>`; `serveMcp()` in `hosting/admin/agent.php`, routed from `index.php` (`$_GET['mcp']`). Streamable HTTP JSON-RPC over POST; `initialize`, `tools/list`, `tools/call`, `ping`.
- **Authentication:** SHA-256 hash of the URL secret in `agent_keys`; revoked keys are refused with 404. Key limits live in `agent-limits.php` (hourly calls, request bytes, per-key and global concurrency, in-flight slots, response-size accounting).
- **Tool registry:** a PHP array assembled from `agentLibraryTools()`, `agentEpisodeTextTools()`, `fiqhAgentTools()`, `articleAgentTools()`, `hadithAgentTools()`, `academyAgentTools()`, `academyDriveAgentTools()`, and the new `catalogAgentTools()`. Dispatch is by prefix in `agentCall()`.
- **Existing tools:** the prompt's list matched the repository. The repository has more (hadith reviews/revisions/sources/exports, academy media/exams/drive, cloud jobs). All remain registered.
- **Storage:** SQLite in `../.madar-admin/library.sqlite3`, opened by `storage.php::database()` with WAL and `busy_timeout`. The library is one JSON draft/published pair; hadith, fiqh and academy use revision tables.
- **Database:** not Supabase for the dashboard. Supabase is used only for the Quran edge function (tafsir/recitation metadata), not for catalog or relationship storage.

## 2. Existing relationship models

| Model | Location | Ids | Lifecycle |
|---|---|---|---|
| Hadith relationships | `hadith-relationship.php`; `hadith_items` kind `relationship` | `rel-<24 hex>` derived from source hadith + target type/id + relation type | draft → pending → approved → published; human only |
| Academy references | `academy-relationships.php`; `academy_relationships` | numeric row id; `from_id` lesson + target type/ref | unresolved → resolved/rejected; human only |
| Article related ids | library articles `relatedIds` | article id | no lifecycle |
| Fiqh related issues | `fiqh_revision_related` | issue ids | tied to fiqh revision |

There was **no** universal content registry or universal relationship engine before this work. The academy and Ramadan material did not include one. Therefore MCP V2 creates one engine, but it does **not** duplicate the two existing models: it adapts them read-only and keeps their ids, evidence, revisions and states intact.

## 3. Content identifiers in use

- Quran verse `surah:ayah` (and `surah:from-to`); surah counts in `quran-surahs.php` (Tanzil metadata).
- Tafsir `<work>:<surah>:<ayah>` with a trusted work registry.
- Hadith stable ids (`mh:nawawi-1`, `hadeethenc:…`) with legacy ids.
- Library series `<section>/<episode>`; companion episodes `<section>/<episode>`.
- Academy lesson `FND-AQD-01` etc. with kind-specific grammars in `academy-model.php`.
- Library rows use free-form ids (`morning-1`, article ids, lesson ids, Hisn stable ids).
- Ramadan V2 / Tafsir Journey / Eghtanem Waqtak packages are **not present** in the repository or on this server; only references (Drive, Docs) exist. No content was invented for them.

## 4. Draft and publication workflows

- Library: one draft JSON and one published JSON; publishing is a human dashboard action with a revision guard.
- Hadith/fiqh/academy: immutable revisions; drafts from imports/MCP; publish/approve are human dashboard actions; MCP cannot publish.
- No existing audit of universal relationships; `audit()` is the shared audit log (`audit` table).

## 5. Deployment and CI

- Deployment is Hostinger shared hosting for `hosting/admin`, `hosting/public-web`, `hosting/web`; assets under `.madar-admin` are private.
- CI: `.github/workflows/mobile-ci.yml` lints every PHP file and runs each PHP test explicitly. New tests must be added to that list.
- No Docker/Kubernetes; no separate MCP server. MCP V2 stays on the same endpoint and same PHP process, as required.

## 6. Decisions taken

1. **Index, not copy.** Catalog records are built from source stores plus a metadata overlay (`catalog_metadata`). No content text is duplicated.
2. **One universal engine, two adapters.** New relationships live in `relationship_records`; legacy hadith and academy records are merged into reads with `readOnly: true` and their original ids.
3. **Drafts only.** No new publication tool. Published relationships are immutable through MCP.
4. **Tokens.** Preview tokens are random, stored hashed, bound to key/scope/operation/payload hash, expire in 15 minutes, and are single-use except for an identical replay.
5. **Unknowns are null / unresolved.** No placeholder records, durations, languages or review states.
6. **Coverage is auditable.** Every ratio returns `numerator`, `denominator`, `value`, `calculation`; absence of a relationship is reported, not required.

## 7. Risks and mitigations

| Risk | Mitigation |
|---|---|
| Duplicate legacy relationship written again | Pair/type duplicate check against both legacy stores before create; package imports match logically |
| Source text changed via metadata | `catalogEditableFields()` excludes text and rights/publication decisions; metadata is a separate table |
| Whole graph returned by accident | Depth/node/edge caps; list limits; 256 KiB response guard |
| Token replay | Hash storage, expiry, payload hash, key/scope/operation binding; identical replay is idempotent |
| Shared SQLite write contention | Same WAL + `BEGIN IMMEDIATE` + busy timeout as the dashboard |
| Legacy migration data loss | No migration; read-only adapter; audit tool compares baseline counts |

## 8. Verification baseline

Before changes: `hadith_relationship_test.php`, `hadith_agent_test.php`, `academy_relations_test.php`, `fiqh_agent_test.php`, `articles_agent_test.php` and `admin_boot_test.php` passed. After changes they still pass, plus the new `catalog_test.php`.
