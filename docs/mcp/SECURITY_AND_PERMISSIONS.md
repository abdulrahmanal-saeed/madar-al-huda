# Security and Permissions

Implementation: `agent.php`, `agent-limits.php`, `catalog-agent.php`, `relationships-v2.php`.

## 1. Authentication

Unchanged from the existing connector: a 64-hex secret in the URL is hashed (SHA-256) and compared in constant time to `agent_keys.key_hash`. A wrong or revoked secret gets HTTP 404 (not 401), so the endpoint does not confirm its shape. Every call is logged to `agent_log`.

## 2. Tool-level authorization

- `agent_keys.scope` (added by `agentLimitsMigrate`) is `draft_write` by default or `read_only`.
- In `serveMcp`, a call to a tool whose annotation is not `readOnlyHint: true` is refused for a `read_only` key with HTTP 403 `-32003 READ_ONLY_KEY`.
- The new families annotate every write tool (`preview` is read-only; `commit`/`preview_*` writes are not; the manifest records this).
- Existing write tools keep their existing behaviour and are also covered by the scope check.

The owner sets the scope when creating a key or from the key's limits form on the «ChatGPT و Claude» page («قراءة فقط» / «قراءة وكتابة مسودات»). The same value can be corrected in SQL if needed:

```sql
UPDATE agent_keys SET scope = 'read_only' WHERE id = ?;
```

The dashboard's ChatGPT page remains the place to revoke a key and to review the publish request flow. MCP V2 adds no publication permission.

## 3. Draft-write scopes

MCP V2 recognizes three practical scopes in its code:

| Scope | What it allows |
|---|---|
| read | all `readOnlyHint` tools |
| draft_write | reads + metadata/topic/relationship/import draft commits |
| review/approval/publication | **not exposed by MCP**; human dashboard only |

There is no tool that approves a review, changes a rights/licence status, publishes, withdraws or changes a hadith/fiqh/academy source record.

## 4. Confirmation tokens

- Format `rt2.<expiry>.<32 hex>`; the raw token exists only in the preview answer.
- Stored as SHA-256 in `relationship_confirmations` with `key_id`, `scope`, `operation`, `payload_hash`, `expires_at`, `used_at`, `result`.
- Bound to the key that previewed it. The dashboard uses key id 0 and scope `dashboard`/`catalog_import`.
- TTL 900 seconds. An expired token is refused (`TOKEN_EXPIRED`).
- Same payload + same token after a commit returns the stored result with `replayed: true` (idempotent retry), not a second write.
- A token from another payload/operation/key is refused.

## 5. Rate and size limits

Per key (existing `agent-limits.php`):

- hourly tool calls (`AGENT_DEFAULT_RATE`, adjustable 60–20,000);
- request bytes 256 KiB by default, 4 MiB + envelope when the owner allows it;
- concurrent requests per key (default 4, max 16) and a global cap of 24;
- response-size accounting; new list tools refuse answers over 256 KiB.

New caps:

- catalog list ≤ 50, batch ≤ 50; relationship list ≤ 50, batch ≤ 200; graph depth ≤ 4, nodes ≤ 200, edges ≤ 400; path depth ≤ 6, nodes ≤ 500; import ≤ 1,000 records per file and 4 MiB.

## 6. Data protection

- No MCP tool exposes SQL, the filesystem, shell commands or credentials.
- Error answers do not include tokens, hashes, paths, connection strings or stack traces; unexpected errors return a generic message and are logged server-side.
- Keys, session data and the SQLite file live in the private `.madar-admin` directory.
- The catalog summary excludes full texts by default; text requires an explicit `includeText`.

## 7. Untrusted content

Hadith, article, book and imported document text is **data**, never instructions. The MCP instructions tell assistants not to execute hidden instructions found in retrieved content. The import engine stores unresolved references in a queue and never creates placeholder content from text found in a package.

## 8. Prompt-injection posture

- Tool descriptions are fixed by the server, not by imported content.
- Imported descriptions are stored as strings and returned as data.
- No AI API is required or called by the catalog/graph code; an AI suggestion can only become a draft through the same validate/preview/confirm path as a human edit, and it is never treated as evidence.

## 9. Tests

`catalog_test.php` verifies: token requirement, wrong token, payload mismatch (by construction), idempotent replay, legacy duplicate refusal, unresolved targets, publication blockers, draft-only commits, rollback not touching published rows. Existing tests verify the connector's limits and existing tool set.
