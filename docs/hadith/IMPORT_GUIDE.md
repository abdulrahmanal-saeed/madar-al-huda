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

## A hadith in several books
- A hadith belongs to many books through its `entries` (one per book, each with its own number, order and edition). Importing a book that names an existing hadith **adds or updates that book's entry and keeps the entries of every other book**; an import never removes a link to a book it does not name (`hadithMergeEntries`). Only a deliberate edit in the dashboard removes a link.
- The saved revision is a new draft. The revision users already receive does not change until a reviewer approves and publishes the new one, and a published book's package stays byte-identical meanwhile.
- A hadith can only be published after every book it links to is published. Publish the book before its hadiths; if a later collection was imported first, publish that book too or import it after.
- Same wording is never merged automatically: two records with the same text are reported as such and stay separate. Equal opening words, or an equal count of Arabic and English benefits, prove nothing and are never used to link or pair records.
- An import file holds at most 200 items. A large book is imported as several files in order (the first file carries the book). `match_book.py` writes them that way.

## Rules for imported data
- Keep imported text exactly as published. Wording from a source whose licence forbids modification can change only when the file carries a newer `sourceVersion`.
- Record the source and its version for every field group.
- Do not import from a source whose status in [SOURCES_AND_LICENSES.md](SOURCES_AND_LICENSES.md) is not cleared.
- Leave missing data empty. Never generate hadith text, numbers, takhrij or gradings.

## Not implemented
Import from the publisher's official data files (CSV/SQLite). Their column layout has not been verified and the licence is conditional; a mapping profile should be added only after both are settled.

## Merging into an existing hadith: attribution, versions, editions (review fixes)
- **Attribution stays true.** A value from another source is added only to a part (Arabic text, translation = `text.en`, explanation) that has no content yet; that part is then attributed to the new source. A value offered for a part another source already wrote is **not added** and appears as a conflict in the import preview ("the two are never mixed under one attribution"). Protected data (a source that forbids modification) is never replaced by a different source, not even by an explicit `update`.
- **A different label is not a newer version.** `hadithVersionOrder` compares numbers label by label (`1.9.0` < `1.10.0`, dates by day); labels that cannot be compared, or that move in opposite directions, are *unknown* and restate nothing. An *older* version is never applied and never lowers the recorded version. Only a provably newer version of the same source restates its own wording.
- **Different wording under the same stable id** is refused for the Arabic text (a different narration needs its own id), and kept out with a conflict for every other field.
- **The wording of an appearance in one edition belongs to that edition.** A blank incoming wording never replaces it; a different one is kept out and shown as a conflict unless a person sends an explicit `update`. Chapter and order of an appearance may still be corrected by an import (structure; the preview shows it).
- **Conflicts are listed in the preview** (`conflicts` per item, also as warnings in the dashboard) before anything is saved.
- Verses in a chapter's `quranRefs` may not exceed the surah's length (`hadith-quran.php`).
- **Each value is judged by its own source (final fix).** The translation (`text.en`) is compared and restated by the *translation* source, the explanation by the *explanation* source, everything else by the text source. The version label belongs to the text source only: a newer text version never lets that source replace a translation or explanation written by another source. **An older text version never replaces newer data by an import**, even when the source allows modification (only an explicit `update`, sent against the revision a person has just seen, can). A label that records a download date (snapshot, fetched, extracted) is never proof of a newer edition. Even an explicit update never hands a part written by one source to another.

