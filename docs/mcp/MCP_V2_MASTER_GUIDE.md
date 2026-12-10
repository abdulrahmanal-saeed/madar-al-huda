# MCP V2 — Master Guide

**Scope:** the universal content catalog, the canonical content resolver, the universal relationship engine, the topics taxonomy, coverage reporting and the import/export center.

**Status:** implemented on branch `feature/mcp-v2-content-catalog` (not merged, not deployed). This guide describes the code as it exists in the repository, not an intention.

## 1. What changed, and what did not

The existing MCP is a PHP 8 JSON-RPC server at `/admin/mcp/<64-hex secret>` (`hosting/admin/agent.php`, `serveMcp`). It already exposed section editing and the hadith, fiqh, articles and academy tool families. MCP V2 **adds 101 tools** in four families and keeps all existing tools and their behaviour.

Nothing was copied or migrated:

| Store | Owner | MCP V2 access |
|---|---|---|
| Library draft/published JSON (`library` table) | `storage.php` / `content.php` | catalog reads; metadata overlay only |
| Hadith encyclopedia (`hadith_items`, revisions, entries) | `hadith-model.php`, `hadith-storage.php`, `hadith-relationship.php` | catalog reads; relationships through a **read-only adapter** |
| Fiqh (`fiqh_*`) | `fiqh-*` modules | catalog reads |
| Academy (`academy_items`, revisions) | `academy-storage.php` | catalog reads; academy references through a **read-only adapter** |
| New universal relationships | `relationships-v2.php` | drafts from MCP or the dashboard only |
| New catalog metadata overlay | `catalog.php` (`catalog_metadata`) | descriptive fields only |
| Topics | `topics.php` (`topics`, `content_topic_map`) | draft upserts |
| Import/export | `catalog-import.php` | drafts only |

The original content is the source of truth. The catalog is an index built at read time from the owning store. A metadata overlay can change a title, topic, duration, language list or review label; it can never change the source text.

## 2. Safe write workflow

Every new write tool follows the same seven gates:

1. **Validate** structure, ids, relation type, direction, evidence.
2. **Resolve** both ends against the real stores (`catalogResolveOne`).
3. **Check duplicates** against universal records *and* the legacy hadith/academy stores.
4. **Check revisions** (`expectedRevision`, `sourceRevision`, `targetRevision`).
5. **Preview** with created / updated / unchanged / duplicates / invalid / unresolved / conflicts / publication blockers / warnings.
6. **Confirm** with a token bound to key id, scope, operation, payload hash and expiry (`RELATIONSHIP_TOKEN_TTL` = 15 minutes). A token for one payload never commits another.
7. **Commit exactly the previewed payload** in one `BEGIN IMMEDIATE` transaction, then read back and audit.

Writes are **drafts**. There is no MCP tool that publishes, approves, withdraws, changes a source text, changes a rights/licence state or changes a scholarly review decision. Published relationships are refused for direct update; a person uses the dashboard workflow.

Idempotency: re-sending the **same token with the same payload** returns the stored result with `replayed: true`; a retried package with the same hash returns `alreadyImported: true`.

## 3. New tool families

| Family | Tools | Purpose |
|---|---|---|
| `catalog_*` | 35 | discovery, search, item/batch reads, hierarchy, resolution, metadata previews, imports, exports, Eghtanem Waqtak reads |
| `relationships_*` | 39 | read, validate, graph traversal, path finding, duplicates/broken/stale/conflicts, create/update/batch/archive drafts, package import/export/rollback |
| `topics_*` | 16 | taxonomy reads, search, coverage, upserts, content mappings, duplicates, unclassified content |
| `knowledge_graph_*` | 11 | section/type/topic coverage, orphans, unresolved, duplicates, review status, validation, import readiness |

The machine-readable list is [`tool-manifest.json`](tool-manifest.json), generated from the running registry:

```bash
php hosting/tools/mcp-v2-manifest.php docs/mcp/tool-manifest.json
```

### Reading widget and Home card

Use `widget_content_list` to read the two draft lists. After the owner confirms
the exact wording and destination, `widget_content_add` appends one item to
`android`, `home` or `both`. Provide Arabic text, English text or both, with
optional titles, source labels and an HTTPS link. An identical item is kept once
per list. The dashboard manages ordering, timing and publication.

## 4. Authentication and permissions

The existing URL-secret key model is unchanged. MCP V2 adds a **key scope** column (`draft_write` default, `read_only` allowed). A read-only key is refused every tool whose annotation is not `readOnlyHint: true` with `READ_ONLY_KEY`. Owners can set it in the database/UI work described in `SECURITY_AND_PERMISSIONS.md`.

Existing per-key limits still apply: hourly tool calls, request size, concurrent requests and the global concurrency cap. New list tools cap at 50 rows; relationship batches cap at 200; catalog batches at 50; graph depth at 4 and nodes/edges at 200/400. Answers over 256 KiB are refused with a request to ask for less, never silently cut.

## 5. Storage

New tables are created idempotently (`CREATE TABLE IF NOT EXISTS`) in the same SQLite file as the dashboard:

- `catalog_metadata`, `catalog_aliases`, `catalog_imports`, `catalog_import_items`
- `relationship_records`, `relationship_revisions`, `relationship_confirmations`, `relationship_unresolved`, `relationship_imports`, `relationship_import_items`
- `topics`, `content_topic_map`

Legacy hadith relationships remain in `hadith_items` (kind `relationship`). Legacy academy references remain in `academy_relationships`. No migration is required; the adapter exposes both read-only.

## 6. Local verification

```bash
php hosting/tests/catalog_test.php
php hosting/tests/hadith_relationship_test.php
php hosting/tests/hadith_agent_test.php
php hosting/tests/academy_relations_test.php
php hosting/tests/admin_boot_test.php
php hosting/tools/mcp-v2-audit.php
```

`catalog_test.php` uses synthetic placeholder data only. It covers discovery, Arabic search with and without diacritics, English search, resolution failure codes, hierarchy, metadata preview/commit, relationship validation/duplicate/legacy/revision flows, topics, import/duplicate/unresolved/idempotency/rollback and auditable coverage ratios.

## 7. What is deliberately absent

- No publication or approval tool.
- No direct SQL/filesystem/command access through MCP.
- No AI API dependency; the catalog and graph work without one.
- No content or relationship production. The repository's packages come from the Content Relationships project; this code validates and stores them.
- No automatic conversion of `thematic` to `supporting_evidence`.
- No invented ids, durations, languages, review states or publication states: unknown values are `null`, and the reason a link is unresolved is returned as a code.

## 8. Related documents

- [ARCHITECTURE_AUDIT.md](ARCHITECTURE_AUDIT.md)
- [CONTENT_CATALOG.md](CONTENT_CATALOG.md)
- [CONTENT_RESOLVER.md](CONTENT_RESOLVER.md)
- [RELATIONSHIP_ENGINE.md](RELATIONSHIP_ENGINE.md)
- [RELATIONSHIP_TYPES.md](RELATIONSHIP_TYPES.md)
- [TOPICS_TAXONOMY.md](TOPICS_TAXONOMY.md)
- [IMPORT_EXPORT_CONTRACT.md](IMPORT_EXPORT_CONTRACT.md)
- [SECURITY_AND_PERMISSIONS.md](SECURITY_AND_PERMISSIONS.md)
- [ERROR_CODES.md](ERROR_CODES.md)
- [LEGACY_COMPATIBILITY.md](LEGACY_COMPATIBILITY.md)
- [TOOL_EXAMPLES.md](TOOL_EXAMPLES.md)
- [IMPLEMENTATION_TRACKER.md](IMPLEMENTATION_TRACKER.md)
