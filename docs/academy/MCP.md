# Academy MCP tools

Tools live in `hosting/admin/academy-agent.php` and are served by the existing MCP endpoint. They read, validate, preview and save **drafts only**. There is no tool to review, approve, publish, withdraw or delete.

| Tool | Kind | Purpose |
|---|---|---|
| `academy_contract` | read | Package format, id grammar, limits, rules. Start here. |
| `academy_overview` | read | Counts by kind/status, lessons per level against 80/121/159, missing media, unresolved links, recent imports |
| `academy_list_items`, `academy_get_item`, `academy_list_revisions` | read | Browse records, revision tokens, history |
| `academy_validate_package` | read | Structure and id-grammar check; touches nothing |
| `academy_preview_import` | read | Real import in a rolled-back transaction; returns outcomes and a confirmation token |
| `academy_commit_import` | write | Saves exactly the previewed package as drafts. Needs the token and `ownerConfirmed=true` |
| `academy_export` | read | Re-importable page of drafts with `baseRevision` |
| `academy_import_status` | read | Batch history and per-record outcomes |
| `academy_list_missing_media`, `academy_list_relationships`, `academy_review_queue` | read | Work lists (links are resolved by a person in the dashboard) |

## Rules the tools enforce

- Max 100 records and 1 MiB per call; send big sets in chunks (the same package hash stays idempotent across re-sends).
- The token is a hash of key, package and the preview outcome, so it fails when the package, the key, or the state it touches changes ("preview is stale").
- Bad records are quarantined with the reason; good ones still save. A save that changes a record returns it to draft and drops earlier approval.
- `baseRevision` on an entry makes the save fail as a conflict if someone edited the record since it was read.
- Rate and concurrency limits come from the existing per-key limits (`agent-limits.php`).

Separate "update" tools are not needed: an update is an import entry with `baseRevision`.
