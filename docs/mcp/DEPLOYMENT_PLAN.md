# Deployment Plan — MCP V2

Status: **prepared, not executed**. Production deployment and PR merge need the owner's explicit approval.

## 1. What is deployed

The existing MCP endpoint is reused. No new server, port, subdomain or database:

- `hosting/admin/catalog.php`
- `hosting/admin/relationships-v2.php`
- `hosting/admin/topics.php`
- `hosting/admin/catalog-import.php`
- `hosting/admin/graph-analysis.php`
- `hosting/admin/catalog-agent.php`
- `hosting/admin/catalog-admin.php`
- edits to `agent.php`, `agent-limits.php`, `index.php`, `governance.php`
- `hosting/tests/catalog_test.php`, `catalog_performance_test.php`
- `hosting/tools/mcp-v2-audit.php`, `mcp-v2-manifest.php`
- `docs/mcp/*`

The new tables are created on first use. There is no migration command to run for existing content.

## 2. Pre-flight

1. Confirm the branch is merged into the deployment branch (owner approval).
2. On the server, take a backup of `.madar-admin/library.sqlite3` (VACUUM INTO) and note the file size.
3. Run the audit and save a baseline:

```bash
php hosting/tools/mcp-v2-audit.php > /tmp/mcp-v2-baseline.json
```

4. Record the current MCP tool count with the current deployment (`tools/list`) for backward-compatibility comparison. Expected after deploy: **198 tools**; new families 93.

## 3. Deploy

1. Upload the PHP files to `hosting/admin` (and the tests/tools/docs if the host serves them; docs are static).
2. Keep `.madar-admin` private; the new tables live in the same SQLite file.
3. Open `/admin/` as owner; the new navigation group «المعرفة والعلاقات» should appear (catalog, relationships, topics, graph, import center). This does not prove MCP tool discovery.
4. Open the ChatGPT page to confirm the connector still works and keys are intact.

## 4. Plugin / client

- The endpoint URL, secret and JSON-RPC protocol are unchanged.
- Tool definitions changed, so the client must refresh its tool list. `serverInfo.version` is `2.0.0+<hash>`; reconnect or refresh tools in the client.
- If a cached `tools/list` is served, reconnect the connector in ChatGPT/Claude. That is a client-side action, not a server deployment claim.

## 5. Authorised smoke test (after deployment)

Use an actual MCP client (not just the dashboard):

1. `initialize` → `serverInfo.version` starts with `2.0.0`.
2. `tools/list` → contains `catalog_list_types`, `relationships_validate_batch`, `topics_search`, `knowledge_graph_overview`; old tools still present (`list_sections`, `hadith_list_books`, `article_list`, `fiqh_list_categories`, `academy_contract`).
3. `catalog_overview` returns counts.
4. `catalog_resolve_id("2:255")` returns a `quran_verse`.
5. `relationships_validate` on a synthetic relationship with an unknown target returns `UNRESOLVED_*`.
6. `relationships_preview_create` on a valid synthetic pair returns a token; `relationships_commit_create` with `ownerConfirmed: true` saves a draft; `relationships_get` reads it back with `publicationStatus: "draft"`.
7. `relationships_list` shows the legacy hadith relationships with `readOnly: true`.
8. `topics_search("الصبر")` finds the proposed `sabr` topic.
9. `knowledge_graph_overview` returns ratios with numerator/denominator.
10. Old tool smoke: `hadith_get_coverage`, `fiqh_list_categories`, `article_list`, `academy_overview`.
11. Verify a read-only key (if configured) is refused a commit tool with `READ_ONLY_KEY`.

Record the answers under `docs/mcp/IMPLEMENTATION_TRACKER.md`.

## 6. Rollback

- Code: redeploy the previous commit. New tables are additive; old code ignores them.
- Data: no legacy record was moved, so there is nothing to migrate back. If a bad import was committed, use `relationships_preview_rollback` + `relationships_commit_rollback` (drafts only).
- If the whole SQLite file must be restored, stop writes, restore the pre-flight backup, and restart. This loses deployments made after the backup; use only with owner approval.

## 7. Operational checks

- `php hosting/tools/mcp-v2-audit.php baseline.json` exits 0 and shows legacy/published counts not falling.
- Watch `agent_log` for `RATE_LIMITED`, `READ_ONLY_KEY` and errors.
- Response-size refusals are expected on very broad list calls; clients should request smaller pages.
- Any unresolved queue growth is a data-production signal, not a server failure.

## 8. Not claimed

- The tools are not claimed to appear in ChatGPT until an authorised deployment and a real client `tools/list` confirm it.
- No production deployment, merge, reconnect or publication was performed in this branch.

## Hardening deployment (`fix/mcp-v2-production-hardening`)

- Expected tool count after this deployment: **205**.
- New files: `hosting/admin/catalog-drive-import.php`; updated catalog/relationship modules and admin views.
- The deploy workflow now also runs `catalog_test`, `catalog_security_test`, `catalog_admin_test`, `catalog_drive_test` before uploading.
- After deploy, follow `POST_DEPLOYMENT_SMOKE_TEST.md`. Confirm the 11 legacy relationships are no longer broken, academy media appears, and readiness is ≈189/654.
- Do not merge or deploy this branch without owner approval.