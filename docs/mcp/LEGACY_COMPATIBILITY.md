# Legacy Compatibility

## 1. Existing MCP tools

All existing tools remain registered and dispatch unchanged: library sections/items, episode texts, articles, fiqh, hadith (including relationships/reviews/sources/exports), academy and academy Drive. `agentTools()` appends `catalogAgentTools()`; it does not replace any family. `hadith_agent_test.php` still asserts the full hadith tool set, and all existing tests pass on this branch.

## 2. Hadith relationships

- **No migration was run.** They stay in `hadith_items` kind `relationship` with their `rel-<24 hex>` ids, evidence, descriptions, revisions and draft/published states.
- `relationshipLegacyHadith()` reads them through `hadithRevisionBody()` and returns them in universal reads with `readOnly: true`, `sourceStore: "hadith"`.
- A universal create that logically matches one is refused as `DUPLICATE_LEGACY`; no second record.
- Package imports recognise them by pair + type, so `existing-relationships.json` does not duplicate them.
- The old `hadith_*` tools still work exactly as before; they do not know about the universal table.

## 3. Academy references

- **No migration was run.** They stay in `academy_relationships` with their row ids, statuses and notes.
- The adapter exposes them as `academy-rel-<id>` with `readOnly: true`, `sourceStore: "academy"`, `relationType: "curriculum_alignment"`.
- Academy import/save/feed code is untouched.
- The dashboard's academy «الروابط» tab still owns resolution; the universal tools only read.

## 4. Identifiers

- Library ids, hadith stable/legacy ids, fiqh ids, academy ids and `<section>/<episode>` strings are preserved as `originalId`.
- `canonicalId` adds a type prefix for the index; it is not written back into the source stores.
- No id is renamed. No title is used as an id.

## 5. APIs and feeds

- The MCP endpoint, auth header/secret, JSON-RPC protocol and tool names are unchanged.
- The app feeds (`library`, `hadith-*`, `academy-*`, `episode-texts`, `articles`, `fiqh`) are unchanged; MCP V2 does not modify them.
- New tables are additive; no existing table is altered except `agent_keys.scope` (an additive column with a default).

## 6. Deployment compatibility

- Same PHP 8 / SQLite host and endpoint.
- `CREATE TABLE IF NOT EXISTS` migrations run on first use; no manual migration step.
- The tool list hash changes the `serverInfo.version`, so a client that caches tool definitions is told to refresh.
- Reconnecting the ChatGPT/Claude integration may be needed to see the new tools; that is an integration action, not proof that the server is deployed. Verify with `tools/list` after the owner authorises deployment.

## 7. Rollback

- No legacy data was moved, so reverting the code restores the previous behaviour immediately.
- Universal tables can remain without affecting legacy tools; they are only read by the new families.
- Import rollback deletes only drafts created by that import.
- If a deployment must remove the new tables, export first; the audit tool and `catalog_import_items` keep the history.

## 8. Baseline audit

`hosting/tools/mcp-v2-audit.php` prints:

- catalog total and types;
- universal + legacy relationship counts;
- states, unresolved queue, broken and duplicates;
- topics and imports.

Pass a baseline JSON to fail (exit 1) when legacy or published counts fall:

```bash
php hosting/tools/mcp-v2-audit.php baseline.json
```
