# Hadith encyclopedia — content management handoff (dashboard and MCP)

**Task:** `P05H-18` · After the merge and the code release. Everything here is a **draft-only** workflow: no tool approves or publishes.

Use [direct draft enrichment](DIRECT_PUBLICATION.md#mcp-draft-contract) for normal edits. The private review namespace remains available for historical records.

## The 20 MCP tools that exist (from `hosting/admin/hadith-agent.php`; a test fails if one is added, renamed or becomes a review/publish tool)
| Tool | Access | What it does | Arguments |
|---|---|---|---|
| `hadith_review_contract` | read | the editorial review contract: allowed field paths, issue types, languages, lifecycle, rights rules, limits, preview/commit requirements — see [EDITORIAL_REVIEWS](EDITORIAL_REVIEWS.md) | – |
| `hadith_list_reviews` | read | editorial reviews with counts, ≤ 50 per page, `nextCursor` | `bookId`, `hadithId`, `hadithNumber`, `category`, `language`, `issueType`, `severity`, `status`, `rightsStatus`, `groupId`, `query`, `limit`, `cursor` |
| `hadith_get_review` | read | one review in full with revision, status, stale or not, history | `id` |
| `hadith_preview_reviews` | read (saves nothing) | validates up to 200 review items (create, update, inspect); statuses, warnings and a confirmation | `payload` |
| `hadith_commit_reviews` | **writes draft reviews only** | saves exactly the previewed batch, all or nothing; needs the confirmation (bound to key, payload and preview; 15 min) **and** `confirmDraft: true` | `payload`, `confirmation`, `confirmDraft` |
| `hadith_review_coverage` | read | observations, inspection and human approval counted apart | `bookId` |
| `hadith_import_contract` | read | the record shapes, operations and rules — **start here** | – |
| `hadith_list_books` | read | books with status, revision, entry counts, expected count | – |
| `hadith_get_book` | read | one book with revision, status, counts | `id` |
| `hadith_list_chapters` | read | the chapters of a book (nested, ordered) | `bookId`, `limit`, `offset` |
| `hadith_list_items` | read | up to 50 records of one kind by status, book or id prefix | `kind`, `status`, `bookId`, `query`, `limit`, `offset` |
| `hadith_find_hadiths` | read | by narrator, **source**, **topic**, chapter, wording, status, book, or a **missing field** (translation, explanation, takhrij, grading, narrator, benefits, words, reference) | `narrator`, `source`, `topic`, `chapter`, `text`, `status`, `bookId`, `missing`, `limit`, `offset` |
| `hadith_get_item` | read | one record with its revision token, **review status**, what blocks its publication, and history | `kind`, `id` |
| `hadith_get_items` | read | **up to 50 records of one kind in one call** (default kind `hadith`), each as `hadith_get_item` returns it; `maxBytes` (default 256 KiB, max 1 MiB) is a **hard cap on the whole JSON-RPC response**, measured on the real encoding (the envelope, the real JSON-RPC id of the request and both the text and structured copies of the data count; a request id must be a string or integer of at most 128 encoded bytes, otherwise the request is refused with HTTP 400 and costs nothing). Records that fit but not together are listed in `notReturned` (ask again with them); a record that cannot fit alone is **never forced in**: it is listed in `tooLarge` with `requiredMaxBytes` (or `null` when even 1 MiB is not enough: read that one with `hadith_get_item`). Unknown ids are in `missing`. If even the lists of ids (`missing`, `notReturned`, `tooLarge`) do not fit, the tool answers with a small error that says to raise `maxBytes` or ask for fewer ids; no id is dropped silently. `responseBytes` is the measured size (an upper bound within a few bytes) | `ids` (1–50), `kind`, `maxBytes` |
| `hadith_list_revisions` | read | the saved revisions (who, when, hash) | `kind`, `id` |
| `hadith_list_sources` | read | registered sources with their licence facts (no notes) | – |
| `hadith_list_relationships` | read | relationship records (hadith ↔ verse, tafsir, fiqh issue, adhkar, article, lesson, quiz, name of Allah, seerah episode, companion story, other hadith) with status and revision | `hadithId`, `targetType`, `targetId`, `relationType`, `status`, `limit`, `offset` |
| `hadith_validate_relationships` | read (saves nothing) | checks ≤ 200 relationship drafts: structure, that the hadith and the target exist, the derived id, duplicates, and what would still block publication | `payload` |
| `hadith_preview_relationships` | read (saves nothing) | previews saving them (created/updated/unchanged/error) and returns a confirmation token | `payload` |
| `hadith_commit_relationships` | **writes drafts only** | saves exactly the previewed batch as drafts; needs the preview token **and** `ownerConfirmed: true`; never reviews, approves or publishes | `payload`, `confirmation`, `ownerConfirmed` |
| `hadith_get_coverage` | read | counts by status, missing translations/explanations, expected counts, per-book coverage, packages | – |
| `hadith_export_drafts` | read | up to 50 latest records of a kind as a re-importable batch with revision tokens | `kind`, `limit`, `offset` |
| `hadith_preview_import` | read (saves nothing) | validates and previews a batch (≤ 200 items, ≤ 4 MiB): created/updated/unchanged/conflict/error, **conflicts per item**, and a preview token | `payload` |
| `hadith_commit_import` | **writes drafts only** | saves exactly the previewed batch as drafts; needs the preview token **and** `ownerConfirmed: true`; stale or changed payloads are refused | `payload`, `confirmation`, `ownerConfirmed` |

## Connection limits (per key, set by the owner in the dashboard)
Dashboard → ChatGPT → each link shows **used / limit per hour, remaining, when the next request is available**, and an owner-only form to change its limits **without touching code**:

| Limit | Default for a new key | Range | Notes |
|---|---|---|---|
| Tool calls per hour (rolling hour, only `tools/call` counts) | **3000** suggested (keys made before this change keep 300) | 60–20,000 | A call is **taken from the allowance atomically before the tool runs** (one log row, finished in place, so it is never counted twice and simultaneous requests cannot overshoot). Over the limit: HTTP **429**, `RATE_LIMITED`, header **`Retry-After`** (seconds until the key is under its limit again; if the limit was lowered below current usage, until enough calls have left the window), `X-RateLimit-Limit/Remaining/Reset` on every answer, `Remaining` counting the call being served |
| Request size | 256 KiB | **4 MiB** (+64 KiB JSON-RPC envelope) when "large requests" is ticked for the key | A larger request is refused with HTTP **413** and `maxBytes`; it is never cut off and processed |
| Simultaneous requests | 4 per key | 1–16 (24 across all keys) | Excess: HTTP 429, `Retry-After: 1`; a slot that never finished expires after 120 s |

The 200-records-per-import-batch limit, the preview token, explicit draft confirmation, draft-only saving and every source/protection rule are **unchanged**. Changing a limit is an owner action; it cannot be done through MCP. A client that gets 429 should wait `Retry-After` seconds, not retry in a loop.

## Editorial reviews over MCP
Reviews are observations kept apart from the hadith (see [EDITORIAL_REVIEWS](EDITORIAL_REVIEWS.md)). The six review tools can read them and save **draft** reviews after preview and the owner's explicit confirmation. They cannot approve, reject, resolve, set rights or publish, and they never change a hadith, its revision, its editorial note or its publication. The owner's confirmation to save is not a scholarly approval and not a rights decision.

## What the tools cannot do (by design and by test)
- **No** tool approves, rejects, publishes, archives, rolls back, builds packages, edits sources or licences, or deletes anything. Review, approval, publication and package building are **people in the dashboard** (a signed-in person with the reviewer or owner role; MCP keys are not people).
- A batch cannot carry status, review or publication fields (refused). An `update` against published content becomes a new **draft** revision; what users receive stays the reviewed one.
- **Editorial notes** (`editorNote`): through `hadith_preview_import` → owner approval → `hadith_commit_import`, an `update` with `expectedRevision` fills an **empty** note; a stored note is never replaced or deleted and an `upsert` never writes one. Ignored notes appear in the preview (`warnings`, `ignored`).
- `removeEntries` (removing a link to a book) is refused for MCP; only a signed-in owner or reviewer can.
- An import never blanks documented data, never replaces a value written by another source, never applies an older source version, and a different wording under a used stable id is refused (see IMPORT_GUIDE.md).

## The workflow for the content team (what each need maps to)
| Need | Tool / place |
|---|---|
| Read books, chapters, hadiths | `hadith_list_books`, `hadith_get_book`, `hadith_list_chapters`, `hadith_list_items`, `hadith_get_item`, `hadith_get_items` (batch of 50) |
| Search by source, narrator, topic | `hadith_find_hadiths` |
| Find what is missing | `hadith_find_hadiths` with `missing`, `hadith_get_coverage` (a book's `expectedCount` against what it holds shows gaps such as Malik's 125 records without Arabic text) |
| Create or edit drafts | `hadith_preview_import` → owner looks → `hadith_commit_import` (or the dashboard form) |
| Bulk import preview | `hadith_preview_import` (also the dashboard's import page) |
| Review status | `hadith_get_item` (`status`, `publishBlockers`), `hadith_list_items` with `status`, `hadith_list_revisions` |
| Coverage reports | `hadith_get_coverage`; per-book files in `docs/content/hadith/sunnahsource/reports/` and `docs/content/hadith/riyad/` |
| Approve and publish | **dashboard only**, by a person |

## Private material the content team needs (not in the repository)
The private archive (see [PRIVATE_CONTENT.md](PRIVATE_CONTENT.md)): SunnahSource downloads with checkpoints, the HadeethEnc official files, the Riyad pages and parsed data, import files with their `ids.json` registries, the review worksheets (4 absent numbers, 17 missing English texts, ambiguous sections, unattached blocks, numbering offsets) and the Riyad candidates from SunnahSource. **Registries are permanent**: rebuilding any book needs `--ids <last run>`.

## Before any import of the new books
1. The source's approval is recorded (what was approved, by whom, when) and `SUNNAHSOURCE_TERMS_REF` refers to it; the tools never set it.
2. `python3 docs/content/hadith/sunnahsource/prepare_import.py --ss … --he … --import-dir …` builds the files and runs the isolated full-size test on them.
3. The owner reviews the import preview in the dashboard, then saves drafts. Hisn al-Muslim is never imported; Ahmad is the part the source serves, not the complete Musnad; the 126 records without Arabic text stay missing.
