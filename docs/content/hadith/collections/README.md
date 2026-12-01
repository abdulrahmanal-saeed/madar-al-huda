# The five remaining collections — analysis (PR 7)

**Tasks:** `P05H-04` (collections), `P05H-01` (sources) · **Status:** analysis only. Nothing here is imported, approved or published.

The owner asked for Riyad as-Salihin, Umdat al-Ahkam, Bulugh al-Maram, selected hadiths from al-Bukhari and Muslim, and the Qudsi hadiths, in that order, using official authorized sources only and without assuming that HadeethEnc covers them.

## Result
**None of the five can be imported today.** The reasons are measured, not assumed:

- HadeethEnc's official files (Arabic v1.8.0, English v1.25.0) have no book, chapter or number column, and its API lists 493 topic categories, none of which is a book. No record names Riyad as-Salihin, Umdat al-Ahkam or Bulugh al-Maram. So the files cannot give a book's order, chapters or numbering, and linking a record to a book by its opening words would be a guess.
- No reference edition has been chosen for any of the five. A hadith count only means something for a named edition.
- The independent Riyad as-Salihin encyclopedia has no published terms (blocked, not used).
- Sunnah.com, Dorar and Shamela are not evaluated: their terms pages could not be read from this environment (HTTP 403), and no workaround was attempted.

Reports (counts and ids only, no wording): [coverage_summary.md](coverage_summary.md), one `coverage_<book>.md/.json` per book, and [structure_analysis.md](structure_analysis.md).

## Files
| File | What it is |
|---|---|
| `books.json` | Facts about the five books: names, what each needs, the status of each source. No counts and no wording. |
| `analyze_sources.py` | Reads the official CSVs and writes the aggregate reports above. |
| `match_book.py` | Builds import files from an **authorized, structured edition kept privately** (see below). Validates the edition completely first; writes the book, then its chapters (nested, in order, with introductions and Quran references), then the hadiths; one record per narration with one entry per appearance; strict matching against HadeethEnc; files of at most 200 items and 4 MiB in a run folder with a manifest; `verify` detects stale or edited files. |
| `test_match_book.py` | Unit tests on invented text. Run: `cd docs/content/hadith/collections && python3 -m unittest -v test_match_book` (24 tests). |

## The edition file (private, never committed)
```
{ "provenance": { "text": {...}, "structure": {...}, "translation": {...}, "explanation": {...}, "benefits": {...}, "gradings": {...} },
  "book":     { "id", "title": {ar,en}, "author", "description", "edition", "sortOrder", "expectedCount"? },
  "chapters": [ { "id", "title": {ar,en}, "parentId"?, "sortOrder", "intro": {ar,en}?, "quranRefs": [ {surah, from, to} ]? } ],
  "entries":  [ { "number", "chapterId", "order", "text" (Arabic), "translation"?, "title"?, "narrator"?, "isnad"?, "takhrij"?,
                  "explanation"?, "benefits"?, "words"?, "gradings"?, "references"?, "groupId"? } ] }
```
Each provenance part (`text` and `structure` are required) records: `sourceId`, `author`, `editor`, `publisher`, `edition`, `year`, `numbering`, `url`, `licence`, `dataVersion`, `sha256`, `extractedAt`, `redistribution` (must be `allowed`), `modification`. The text of the book, its structure, the translation, the explanation, the benefits and the gradings are documented separately; each becomes a source record in `<book>.sources.json` for the owner to register.

## How matching decides (strict)
| Status | Meaning | Linked to HadeethEnc? |
|---|---|---|
| `exact` | the same letters and diacritics, and the narrator and takhrij do not differ | yes: translation, explanation, benefits, words, grade, takhrij complete the record |
| `formatting_only` | the same letters; only spacing, tatweel, brackets, punctuation or diacritics differ | no: a reviewer confirms first |
| `similar` | the folded wording is equal (ة/ه, ى/ي, hamza differ) | no: may be another narration |
| `needs_review` | identical text but the narrator, isnad or takhrij differ, or several records have this text | no |
| `missing` | nothing found | no |
A narration repeated in several chapters becomes one record with one entry per appearance (number, chapter, order, edition and that appearance's wording). Same text with a different narrator is **not** grouped unless the edition says so with `groupId`.

## Rules these tools follow
- No hadith wording is committed to this public repository (`P05H-01b`): output goes to a private folder outside the repository (or an ignored one); the tool refuses a git-tracked path.
- Reports hold counts and ids only; the tool refuses to write one that would contain edition wording.
- Copies are verbatim; nothing is invented; missing fields stay empty.
- Equal counts of Arabic and English benefits are never treated as correspondence: every line is its own item.
- A hadith already in another book (for example Nawawi's Forty) keeps that link: an import merges entries by identity and never drops other links (PR 7b).
- Output is drafts only. Review, approval and publication are human steps in the dashboard.

## Using it
1. Owner supplies the edition file (and, if wanted, HadeethEnc's official CSVs) outside the repository.
2. `python3 -I match_book.py build --edition ed.json --ar ar.csv --en en.csv --private-dir <private> --report-dir .`
3. `python3 -I match_book.py verify --run-dir <private>/<book>/<run> --edition ed.json --ar ar.csv --en en.csv`
4. Register the sources in `<book>.sources.json`, then import the files in the order of `manifest.json` (preview, then save as drafts).

## Stable ids, groups and verse limits (review fixes)
- **A stable id never changes by itself.** Every build writes `ids.json` (number → stable id) into its run folder. Rebuilding with `--ids <earlier run folder or ids.json>` keeps every id already given: a later HadeethEnc match for a record that began as `mh:…` is kept as its `legacyId` and as the source of what it supplies, but the id stays, because favourites, memorisation and reading progress hang on it. If a kept `hadeethenc:` id would now match a different HadeethEnc record the build stops. The report counts ids `kept`, `new` and `changed`.
- **`groupId` joins appearances into one narration.** When the members already read as one narration (same text, narrator, isnad, takhrij) nothing more is needed. When they differ, **every member needs `groupEvidence`**: who verified they are one narration. Without it the edition is refused.
- **Each appearance keeps its own wording and translation** in its entry when they differ from the record's.
- **Verses in `quranRefs` may not exceed the surah's verse count** (`quran_verse_counts.py`; the same table is in the PHP and Dart code and `docs/content/hadith/collections/check_quran_verse_tables.py` compares them).

## Permanent identity (final closure)
- An entry may carry **`recordKey`**: the source's own identity for that record (for SunnahSource `sunnahsource:<book>:<record id>`). A new record's stable id is made from the record key (`mh:<book>-<local part>`), **never from the displayed number**; the number is only a label.
- The registry (`ids.json`, written into every run) now also holds `records`: `recordKey → {stableId, number}`. With `--ids`, a known record keeps **its id and the number it was shown with**: if the source renumbers, the old label stays and the report counts `numbersKept.renumberedBySource`; a new record may not take a label already shown (the edition builder avoids them). Records an earlier run had and this edition no longer offers stay in the registry, so an id is never reused.
- **`--ids` is mandatory when the book was built before**: if the private folder already holds a run of this book, `build` refuses without it. A book with no record keys (the first books) still uses the number-keyed registry as before.

