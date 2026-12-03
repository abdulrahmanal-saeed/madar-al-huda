# Hadith encyclopedia — import guide

**Tasks:** `P05H-05`, `P05H-06` · **Code:** `hosting/admin/hadith-import.php` · Dashboard: «استيراد وتصدير» · MCP: `hadith_preview_import` / `hadith_commit_import`

Use [revision-bound patches](DIRECT_PUBLICATION.md#mcp-draft-contract) to update actual draft fields. This guide covers additive source import.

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

## A hadith in several books, and imports in batches
- **Entries merge by identity.** An entry is identified by (book, edition, number). An import updates the entry with the same identity in place, adds entries with new identities after the existing ones, and **never drops** an entry it does not mention: not another book's, and not another chapter's in the same book (so a large book can be imported in several files, and a hadith repeated in two chapters keeps both appearances). Repeating an import changes nothing. A number already used in a book by another hadith is an error.
- **Removing a link is explicit.** Only an `update` item with `removeEntries: [{bookId, edition, number}]` (at most 50) removes links, and only when the signed-in user is an owner or reviewer; the MCP connector and editors cannot. The preview says how many links would be removed.
- **Documented data is not lost.** For an existing hadith the import never blanks a stored value or list; an empty incoming value or list changes nothing. New references, gradings, benefits and topics are added; **editorial notes** (`editorNote.ar` / `editorNote.en`) follow their own rule: an explicit `update` (with `expectedRevision`, previewed and approved like any batch) fills a note only where it is **empty**, per language; a stored note is never replaced or deleted, and a general `upsert` never writes one. A note that is not applied is named in the preview (`warnings`, and `ignored` on the item) instead of passing as plain `unchanged`; the stored value is kept when the import offers a different one and the conflict is listed in the preview (`conflicts`). A stored value is replaced only by the same source's newer `sourceVersion` or a source that allows changes, or by an explicit `update`. A different Arabic wording under the same stable id is refused: a different narration needs its own stable id and narrations are never merged. A protected source's own items (its wording, benefits, word meanings) change only through its newer version; filling an empty field is allowed (this is how a second source completes a record).
- **Review is not bypassed.** The saved revision is a new draft. The revision users already receive does not change until a reviewer approves and publishes the new one, and a published book's package stays byte-identical meanwhile.
- A hadith can only be published after every book and chapter it links to is published. Publish the book and its chapters first.
- Same wording is never merged automatically: two records with the same text are reported and stay separate. Equal opening words, or an equal count of Arabic and English benefits, prove nothing and are never used to link or pair records.
- **Limits:** at most 200 items and 4 MiB per file (over MCP the request itself may be up to 4 MiB only for a key the owner allowed; a larger request is refused with HTTP 413, never cut). Reading back is `hadith_get_items`: up to 50 records per call. A large book is imported as several files in order: the book, then its chapters (parents first), then the hadiths. `collections/match_book.py` writes them that way, with a manifest, and `verify` rejects stale or edited files.

## Riyad as-Salihin (and other sources with their own structure)
`docs/content/hadith/riyad/` extracts the encyclopedia politely into private storage; `collections/match_book.py` turns the edition file into the import files above. The real files stay out of the public repository (see PRIVATE_CONTENT.md).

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
- **Protected wording is judged field by field (fix after ChatGPT's finding on the Forty).** `hadithProtectedChanges` used to treat the Arabic text, introduction, narrator and isnad as one block, so adding a narrator to an empty `narrator` field of a record whose text was already stored was refused although the text was untouched. Each independent field is now judged on its own against the source behind it: `text.ar`, `intro.ar`, `narrator.ar/en/id`, `isnad`, `text.en`, `intro.en`, `explanation.ar/en`. A field that is still empty **may be completed** with documented data (also next to a filled neighbour, e.g. the English narrator beside the Arabic one); a value that exists **may not be changed or blanked** (values are compared literally with `===`: a space or line break at the start or end of protected wording is a change; `trim` only decides whether the OLD field counts as empty, so a field holding nothing but whitespace may be completed) (except by a provably newer version of the same source, as before). Source rights are unchanged. Tests: `hadith_protected_fields_test.php` (the storage rule, the importer, the MCP connector, the dashboard save).

## Editorial reviews are not imported
Observations about a hadith's wording (a mistranslation, an unaligned benefit, a stray character) are **reviews**, not import records: they go through `hadith_preview_reviews` / `hadith_commit_reviews` and never change the hadith. See [EDITORIAL_REVIEWS](EDITORIAL_REVIEWS.md).
