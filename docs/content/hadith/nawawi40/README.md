# الأربعون النووية — Al-Nawawi's Forty (42 hadiths)

**Task:** `P05H-04` · **Status:** drafts ready to import; **not reviewed, not approved, not published**. Nothing in this folder is served to users or bundled in the app.

## What is here
| File | What it is |
|---|---|
| `build_payload.py` | Builds the files below from HadeethEnc's two official CSV downloads. Standard library only. |
| `nawawi40.source.json` | The source record to register first (licence facts, versions, credit). |
| `nawawi40.import.json` | An import envelope: the book and 42 hadith drafts (`upsert`). |
| `coverage_report.md` / `.json` | What each hadith has and lacks, how each was matched, file versions and SHA-256. |

Data comes only from HadeethEnc's official files (Arabic v1.8.0, English v1.25.0), under the terms and written approval recorded in [`docs/hadith/SOURCES_AND_LICENSES.md`](../../../hadith/SOURCES_AND_LICENSES.md). Fields are copied as given; where the files have nothing (or a placeholder such as `...`) the field is empty. Nothing was written by us to fill a gap.

## Numbering and matching
- Numbers 1–42 follow the conventional order of the collection. The book's `edition` says so; the reviewer confirms which printed edition is the reference.
- 26 hadiths come from HadeethEnc's dedicated series for this collection (ids 66510–66541), whose wording and takhrij follow the collection. The other 16 are HadeethEnc's general entries for the same narration, matched by opening words and takhrij; their wording must be compared with the printed text by the reviewer. The report marks each one.
- Each hadith keeps HadeethEnc's id as `legacyId` (stable id `hadeethenc:<id>`), so favorites and links made earlier keep working.

## Load it (people, in the dashboard: «موسوعة الحديث النبوي»)
1. **Sources → add** the content of `nawawi40.source.json` (owner or reviewer). It registers HadeethEnc as `redistribution: allowed`, `modification: forbidden`.
2. **Import → JSON** `nawawi40.import.json` → preview (43 new drafts, no errors) → save as drafts. An AI assistant can do this step through `hadith_preview_import` and `hadith_commit_import` after the owner approves the preview, but it cannot register the source.
3. **Review:** the scholarly reviewer reads each hadith against the printed text and the report, then sends for review, approves and publishes the book first and then the hadiths (bulk steps check each record on its own).
4. **Packages → build.** The app offers «الأربعون النووية» in Hadith → downloads; once installed it works offline, including search.

To rebuild after the publisher releases new files: download both CSVs, run `python3 -I build_payload.py --ar ar.csv --en en.csv --out-dir .`, and import again. Newer `sourceVersion` values replace the old wording; reviewed records go back to draft for a new review.

## What the source does not give (see the report)
- Word meanings: placeholders in 41 of 42; none in English (the English file has no such column).
- The name of the scholar behind a grade: the publisher gives the grade only, so it is attributed to the publisher.
- The narrator as a separate field: the name is at the start of the text.
- One English takhrij is cut off in the official file; it is kept as given and is to be reported to the publisher.
