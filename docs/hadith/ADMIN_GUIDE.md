# Hadith Encyclopedia dashboard and MCP

The dashboard uses **Draft → Published**. A record with a newer draft continues
serving its last published revision. The ordinary editor shows bilingual
wording, explanations, sources, narrators, chains, takhrij, gradings, notes,
benefits, glossary, topics, relationships and revision history.

| Action | Roles |
| --- | --- |
| Create or edit a draft | Owner, reviewer, editor and authorized MCP |
| Preview, confirm publication or withdraw | Owner or reviewer |
| Edit sources and licences | Owner or reviewer through the dashboard |
| View the private historical archive | Owner or reviewer |

- Use **الأحاديث** for one record, a checked selection or all filtered results.
  **الكتب والأبواب** supports multiple selected books with their hadiths. The
  across-page selection freezes the previewed revisions. Withdraw accepts checked
  records or all matching published records.
- Choose **ضم العلاقات المؤهلة** to release eligible draft links with the hadiths.
  The preview lists counts, technical blockers and material scholarly warnings.
  The confirm button publishes the eligible revisions, refreshes online delivery
  and builds updated offline packages. The report lists package versions and any
  build errors.
- **الأرشيف والسجل** retains historical reviews, inspections and decisions.
  Revision history offers restore-and-publish for previously published content.

See [direct publication and the conversion runbook](DIRECT_PUBLICATION.md).

## MCP tools (ChatGPT / Claude connector)
Twenty tools, all in `hadith-agent.php`, behind the same keys, per-key rate limit (adjustable in the dashboard, see [ADMIN_MCP_HANDOFF](ADMIN_MCP_HANDOFF.md)) and log as the other connector tools:

| Tool | Does |
|---|---|
| `hadith_import_contract` | The record shapes, operations and rules |
| `hadith_list_books`, `hadith_get_book`, `hadith_list_chapters` | Read books and chapters with revisions and counts |
| `hadith_list_items`, `hadith_get_item` | Read records, their revision token, status, what blocks publication, recent history |
| `hadith_get_items` | Read up to 50 records in one call with a response-size budget (`maxBytes`) |
| `hadith_review_contract`, `hadith_list_reviews`, `hadith_get_review`, `hadith_review_coverage` | Read editorial reviews (observations about fields), their counts and coverage |
| `hadith_preview_reviews`, `hadith_commit_reviews` | Preview, then save as **draft** reviews with the preview token and the owner's explicit approval; see [EDITORIAL_REVIEWS](EDITORIAL_REVIEWS.md) |
| `hadith_list_sources` | Read sources and licence facts (read-only) |
| `hadith_list_relationships` / `hadith_validate_relationships` / `hadith_preview_relationships` / `hadith_commit_relationships` | List, check, preview and save relationship **drafts** (see RELATIONSHIPS.md); never approve or publish |
| `hadith_preview_import` | Validate a batch; nothing saved; returns errors, warnings, duplicates and a token |
| `hadith_commit_import` | Save the previewed batch as drafts; needs the preview token and confirmDraft |
| `hadith_export_drafts` | Re-importable export with revision tokens |
| `hadith_get_coverage` | Counts and per-book coverage |

There is deliberately **no tool** to approve, reject, publish, withdraw, roll back, register a source, change a licence, or build packages. Records sent through MCP are drafts under the actor `mcp-key:<id>`; a payload cannot carry status or review fields. Use the preview result and confirmDraft to commit. Never invent text, numbers, takhrij or gradings.

## Day-to-day
1. Register the source and its licence (owner/reviewer).
2. Import or write the book, chapters, topics and hadiths as drafts.
3. Send for review → scholarly reviewer approves → publish.
4. Build packages. The app offers them on its next check.
5. If something is wrong: withdraw the record, or roll back to an earlier published revision, then build again.

## Not done yet
- A structured form editor (records are edited as JSON), a separate book preview page, and cover upload.
- Import from the publisher's official data files. The file layout has not been verified against the publisher, and its licence is still conditional, so it is not guessed at here.
- Delta packages built by the server (the app already installs them).
