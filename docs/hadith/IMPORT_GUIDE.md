# Hadith encyclopedia — import guide

**Tasks:** `P05H-05`, `P05H-06` · **Code:** `hosting/admin/hadith-import.php` · Dashboard: «استيراد وتصدير» · MCP: `hadith_preview_import` / `hadith_commit_import`

## Pipeline
1. **Upload** a JSON, CSV or ZIP file, or paste JSON/CSV.
2. **Parse** into the canonical model ([DATA_SCHEMA.md](DATA_SCHEMA.md)).
3. **Validate** every field, id, link-shaped value, number per book and edition.
4. **Preview** the records with the results of the real write path, rolled back.
5. **Detect duplicates:** an id or `legacyId` that already belongs to another hadith, a repeated number in a book and edition, and identical Arabic wording under another id. Similar wording is **reported, never merged**.
6. **Show conflicts:** a stale revision token is a `conflict` and blocks the commit.
7. **Review changes:** each record shows `created`, `updated` or `unchanged`, with errors and warnings (missing books, unregistered sources).
8. **Commit to draft** with the preview's token. The token binds the batch, the actor and the results; any change to the payload, a different actor or a stale preview is refused.
9. **Scholarly review**, then 10. **publish**, both separate human steps ([REVIEW_POLICY.md](REVIEW_POLICY.md)).

Import never publishes or approves. Running the same file again changes nothing: records are matched by stable id and identical content saves no new revision.

## Envelope (JSON)
```json
{"schemaVersion": 1,
 "items": [
   {"kind": "book", "operation": "upsert", "record": {"id": "…", "title": {"ar": "…", "en": "…"}}},
   {"kind": "hadith", "operation": "update", "expectedRevision": 3, "record": {"stableId": "mh:…", "…": "…"}}
 ]}
```
- `kind`: `hadith`, `book`, `chapter`, `topic`. Sources are not importable; the owner registers them.
- `operation`: `create` (revision 0), `update` (exact latest revision), `upsert` (create or update by id; `expectedRevision` optional and checked when given).
- 1–200 items, 4 MiB. Records carry no status or review fields; those are refused.
- The full field list is returned by `hadith_import_contract`.

## CSV
Header columns (any subset, `stableId` required): `stableId, legacyId, bookId, number, order, edition, chapterId, title_ar, title_en, text_ar, text_en, narrator_ar, narrator_en, explanation_ar, explanation_en, takhrij_ar, takhrij_en, grade_ar, grade_en, grader_ar, grader_en, textSource, translationSource, explanationSource, sourceVersion, reference_book_ar, reference_book_en, reference_number, topics`.
- One row per hadith per book; rows with the same `stableId` merge their entries (a hadith in two books keeps each book's number).
- `topics` are `;`-separated ids. Quoted cells may contain line breaks. A UTF-8 BOM is accepted.
- Every row is an `upsert` draft. The export uses the same columns.

## ZIP data package
`payload.json` (a full envelope), or any of `topics.json`, `books.json`, `chapters.json`, `hadiths.json` (lists of records) and `hadiths.csv`. At most 8 files, read in memory, no other names accepted, 4 MiB per file.

## Export
Up to 50 records of a kind as an envelope with revision tokens (re-importable unchanged), and the hadith CSV. Dashboard buttons or `hadith_export_drafts`.

## Rules for imported data
- Keep imported text exactly as published. Wording from a source whose licence forbids modification can change only when the file carries a newer `sourceVersion`.
- Record the source and its version for every field group.
- Do not import from a source whose status in [SOURCES_AND_LICENSES.md](SOURCES_AND_LICENSES.md) is not cleared.
- Leave missing data empty. Never generate hadith text, numbers, takhrij or gradings.

## Not implemented
Import from the publisher's official data files (CSV/SQLite). Their column layout has not been verified and the licence is conditional; a mapping profile should be added only after both are settled.
