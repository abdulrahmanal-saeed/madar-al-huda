# Hadith encyclopedia — dashboard and MCP guide

**Tasks:** `P05H-05`, `P05H-06` · **Where:** dashboard → المكتبة → «موسوعة الحديث النبوي» (`/admin/?section=hadith_editor`) · **Code:** `hosting/admin/hadith-*.php`

Everything is stored in the dashboard's existing SQLite file. The tables are created on first use (`hadith_migrations` version 1). Nothing is published by saving, importing or using an AI assistant.

## Who can do what
| Step | Owner | Reviewer | Editor | MCP / AI key |
|---|:-:|:-:|:-:|:-:|
| Save a draft, import as drafts, send for review | ✓ | ✓ | ✓ | drafts only |
| Approve, reject, publish, withdraw, roll back | ✓ | ✓ | – | never |
| Register sources and set their licence facts | ✓ | ✓ | – | never (read-only) |
| Build the packages the app downloads | ✓ | ✓ | – | never |

Roles are checked twice: by the dashboard's action table (`governance.php`) and again in the storage functions, which need a signed-in person.

## Record lifecycle
`draft → pending_review → approved → published`, plus `rejected` and `archived`. Every record kind (hadith, book, chapter, topic) follows it. Rules enforced in code:
- Saving needs the record's **exact latest revision** (`0` to create). A stale revision is a conflict, so nobody overwrites a newer edit.
- Saving changes the status back to `draft` and drops any approval. An approval is bound to the exact content hash.
- Editing a published record leaves the **published revision live** until the new one is approved and published.
- Publishing is a separate step from approval and re-checks the gates below.
- Revisions and events can never be changed or deleted (database triggers). A rollback publishes an earlier **published** revision as a **new** revision.

## Publication gates (a hadith)
- `sources.text` names a registered source whose `redistribution` is `allowed`. A translation or explanation needs its own such source. Benefits, word meanings and gradings that name a source need it to be `allowed`.
- At least one reference or takhrij. Each grading says who graded it (scholar or source).
- Every book, chapter and topic it points to is **published**.
- Imported wording from a source whose `modification` is `forbidden` cannot be edited by hand (text, intro, narrator, isnad, translation, explanation, benefits, word meanings). It changes only by importing the source's newer `sourceVersion`. Our own notes go in `editorNote`.

## Tabs
- **نظرة عامة / Dashboard:** counts of hadiths, books, chapters, topics, sources, published, drafts, pending review, missing translations and explanations, package versions, last update, and per-book coverage against the book's `expectedCount`. Everything is counted from stored records.
- **الكتب والأبواب / Books:** add or edit a book (JSON), hide it (`visibility: hidden`), order it (`sortOrder`), set an optional https `coverUrl`, manage chapters, and run the review steps. Cover upload from a device is not available yet.
- **الأحاديث / Hadiths:** filter by status, book and id prefix; tick several and send for review, approve or publish (each record is checked on its own and skipped records are reported); edit a record (JSON); read the Arabic/English preview, what blocks publication, the revision list and the event log; roll back to a previously published revision; manage topics.
- **المصادر والتراخيص / Sources:** register a source and its licence facts (`redistribution`, `modification`, version, credit). See [SOURCES_AND_LICENSES.md](SOURCES_AND_LICENSES.md).
- **استيراد وتصدير / Import & export:** see [IMPORT_GUIDE.md](IMPORT_GUIDE.md).
- **حزم التطبيق / Packages:** build the packages from published records and see what the app is offered.

## Packages and the app
A package is built for each **published, visible** book from the **published revisions** only (see [OFFLINE_PACKAGES.md](OFFLINE_PACKAGES.md)). The build fails for a book, with the reasons shown, if a source stopped allowing redistribution or a chapter or topic is no longer published. Unchanged content builds nothing; changed content gets the next patch version, and old versions stay available. Hiding or withdrawing a book removes it from the manifest.

Feeds: `?feed=hadith-manifest` (404 until a package exists; `ETag`/304) and `?feed=hadith-package&id=&version=` (gzip file, `Accept-Ranges`, single-range `Range` for resumable downloads, immutable cache headers).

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
| `hadith_commit_import` | Save the previewed batch as drafts; needs the token and the owner's explicit approval |
| `hadith_export_drafts` | Re-importable export with revision tokens |
| `hadith_get_coverage` | Counts and per-book coverage |

There is deliberately **no tool** to approve, reject, publish, withdraw, roll back, register a source, change a licence, or build packages. Records sent through MCP are drafts under the actor `mcp-key:<id>`; a payload cannot carry status or review fields. The assistant must show the owner the preview and get approval before committing, and must never invent text, numbers, takhrij or gradings.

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
