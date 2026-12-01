# Hadith encyclopedia — content management handoff (dashboard and MCP)

**Task:** `P05H-18` · After the merge and the code release. Everything here is a **draft-only** workflow: no tool approves or publishes.

## The 13 MCP tools that exist (from `hosting/admin/hadith-agent.php`; a test fails if one is added, renamed or becomes a review/publish tool)
| Tool | Access | What it does | Arguments |
|---|---|---|---|
| `hadith_import_contract` | read | the record shapes, operations and rules — **start here** | – |
| `hadith_list_books` | read | books with status, revision, entry counts, expected count | – |
| `hadith_get_book` | read | one book with revision, status, counts | `id` |
| `hadith_list_chapters` | read | the chapters of a book (nested, ordered) | `bookId`, `limit`, `offset` |
| `hadith_list_items` | read | up to 50 records of one kind by status, book or id prefix | `kind`, `status`, `bookId`, `query`, `limit`, `offset` |
| `hadith_find_hadiths` | read | by narrator, **source**, **topic**, chapter, wording, status, book, or a **missing field** (translation, explanation, takhrij, grading, narrator, benefits, words, reference) | `narrator`, `source`, `topic`, `chapter`, `text`, `status`, `bookId`, `missing`, `limit`, `offset` |
| `hadith_get_item` | read | one record with its revision token, **review status**, what blocks its publication, and history | `kind`, `id` |
| `hadith_list_revisions` | read | the saved revisions (who, when, hash) | `kind`, `id` |
| `hadith_list_sources` | read | registered sources with their licence facts (no notes) | – |
| `hadith_get_coverage` | read | counts by status, missing translations/explanations, expected counts, per-book coverage, packages | – |
| `hadith_export_drafts` | read | up to 50 latest records of a kind as a re-importable batch with revision tokens | `kind`, `limit`, `offset` |
| `hadith_preview_import` | read (saves nothing) | validates and previews a batch (≤ 200 items, ≤ 4 MiB): created/updated/unchanged/conflict/error, **conflicts per item**, and a preview token | `payload` |
| `hadith_commit_import` | **writes drafts only** | saves exactly the previewed batch as drafts; needs the preview token **and** `ownerConfirmed: true`; stale or changed payloads are refused | `payload`, `confirmation`, `ownerConfirmed` |

## What the tools cannot do (by design and by test)
- **No** tool approves, rejects, publishes, archives, rolls back, builds packages, edits sources or licences, or deletes anything. Review, approval, publication and package building are **people in the dashboard** (a signed-in person with the reviewer or owner role; MCP keys are not people).
- A batch cannot carry status, review or publication fields (refused). An `update` against published content becomes a new **draft** revision; what users receive stays the reviewed one.
- `removeEntries` (removing a link to a book) is refused for MCP; only a signed-in owner or reviewer can.
- An import never blanks documented data, never replaces a value written by another source, never applies an older source version, and a different wording under a used stable id is refused (see IMPORT_GUIDE.md).

## The workflow for the content team (what each need maps to)
| Need | Tool / place |
|---|---|
| Read books, chapters, hadiths | `hadith_list_books`, `hadith_get_book`, `hadith_list_chapters`, `hadith_list_items`, `hadith_get_item` |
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
