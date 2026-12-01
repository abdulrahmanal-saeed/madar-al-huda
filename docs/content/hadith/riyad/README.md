# Riyad as-Salihin — extraction engine

**Tasks:** `P05H-04h` · **Source:** the encyclopedia at https://riyadh.islamenc.com (Arabic and English), used under the management's approval recorded in [SOURCES_AND_LICENSES.md](../../../hadith/SOURCES_AND_LICENSES.md). **Nothing extracted is committed here**: the pages, the parsed data and the import files live in private storage outside the repository (see [PRIVATE_CONTENT.md](../../../hadith/PRIVATE_CONTENT.md)). This folder holds code, tests (invented pages only) and the facts about the source.

## Pipeline
| Step | Tool | Output (private) |
|---|---|---|
| 1. Discover | `riyad_fetch.py discover --out <private>` | the table of contents in both languages; the number of pages is **read from it**, never fixed in code |
| 2. Fetch | `riyad_fetch.py fetch --out <private> --pages 5,120,370` (three different chapters first), then `--all` | `raw/<lang>/page-N.html` byte for byte, `checkpoint.json` (SHA-256, time), `failures.jsonl` |
| 3. Parse | `riyad_parse.py --work <private>` | `parsed/<lang>/page-N.json` and `structure_report.json` (counts and labels only) |
| 4. Edition | `riyad_edition.py --work <private> --out <private>/riyad-edition.json --report <private>/alignment_report.json` | the edition file for `collections/match_book.py`, and an alignment report (numbers only) |
| 4b. Public report | `riyad_report.py --edition … --alignment … --match … --structure … --out .` | `coverage_riyad-as-salihin.md/.json` (counts only; refuses to write wording) |
| 5. Import files | `collections/match_book.py build --edition … --private-dir <private>` | files of ≤ 200 items and ≤ 4 MiB, a manifest, source records |
| 6. Import | the dashboard («موسوعة الحديث النبوي» → import): preview, then save as drafts | drafts; review and publication are separate human steps |

## Politeness and limits (enforced and tested)
One request at a time, at least 1.5 s apart; an identifying User-Agent; `robots.txt` obeyed; timeouts; retries with back-off for network errors and 5xx only; **HTTP 401, 403, 429 and 451 stop the run** (one wait for a `Retry-After` of at most 120 s, then stop) and nothing is done to get around a restriction; a checkpoint after every page so a run resumes; failures logged; raw pages refuse to be written under a git-tracked path.

## What the pages look like (read from the site, not assumed)
A chapter page holds, in order: the chapter title (`h1.title`, «N ــ باب …»); an introduction with Quran verses (`span.c2`/`c4`) and their references (`span.c5`, «[البينة: 5]»); «هداية الآيات»; then each hadith as a paragraph `p.special` labelled **«local/global»** in Arabic and «global/local» in English (the local number counts from 1 in the chapter, the global one runs through the book); after it, wording variants («وفي رواية …»), unlabeled notes, and the sections «غريب الحديث» (words), «هداية الحديث / الأحاديث» (guidance), «فائدة» (benefits). A hadith that the book repeats in another chapter is explained again there with that chapter's own words and guidance. Main-book headings («كتاب …») appear in the table of contents.

## How it is read (and what it refuses to guess)
- **Narrator**: read only from the opening formula «وعن X رضي الله عنه» / "X (may Allah be pleased with him)"; otherwise empty. No narrator id is invented: the app links narrators to companions' pages only by verified stable ids (`P05H-11a`).
- **Takhrij**: the text after the last quoted words, and only when it opens like an attribution («رواه», «متفق», «أخرجه»…, "Narrated", "Agreed upon"…); anything else stays in the hadith text so nothing is lost or mislabelled.
- **Grades**: not read out of free text. Statements such as «إسناده صحيح» stay in the takhrij; structured gradings stay empty until a reviewer adds them.
- **Quran references**: read from the site's markers and checked against the surah list and verse counts of the repository's Quran data (`surahs.json`, from `hosting/admin/quran-surahs.php`). One that cannot be read is reported, not guessed.
- **Words**: «word: meaning» lines; Arabic and English items are kept as **separate items** because their counts and order differ.
- **Shared sections**: a plural label («هداية الأحاديث») after a run of hadiths is attached to every hadith of the run, with a labelled editorial note; a singular label after a run could belong to any hadith of it, so it is attached to **none**: it is counted as ambiguous in the report and kept apart (with the run's size and candidate numbers) for a reviewer.
- **Arabic ↔ English alignment** is by the printed global number, checked: a different chapter number or count, an English number not in the Arabic page, or an Arabic number without an English counterpart is **listed and the English of that hadith is left out**, never paired by position.
- **HadeethEnc**: only the quoted words are compared with HadeethEnc's records, and a match makes a *candidate for the reviewer* (`needs_review`), never a link or a merge.

## What the first full run found (2026-12-01; counts only, see [coverage_riyad-as-salihin.md](coverage_riyad-as-salihin.md))
The table of contents lists 376 pages in each language (372 chapters, 13 main-book headings, 4 front-matter pages). All 752 pages were fetched with no failure and no restriction. The tool read **1,892 hadiths**; the site's own numbering runs to 1,896 and four numbers (1208, 1569, 1613, 1793) are absent from the site's Arabic text itself, so they are not extracted and not invented. Two printed numbers are evident slips (321 for 326, 134 for 1134) and were numbered by their place in the sequence with a labelled editorial note. English: nine hadiths have no English counterpart, two chapter numbers differ between the languages, and eight English numbers were repaired. 1,875 hadiths have an English text. Quran references (356) were all read and validated. Nothing is graded and nothing is linked to HadeethEnc automatically (35 candidates are listed for a reviewer).

## Tests
`python3 -m unittest -v test_riyad` (from this folder; invented pages only): block parser, section and label handling, numbering in both orders, narrator and takhrij rules, references, polite fetching (retry, restrictions, robots, spacing, resume, private path), table-of-contents reading in both languages, alignment, book headings, provenance.

## Review worksheets (after the ChatGPT review of #134)
`riyad_review.py --work <private> --out <private review dir> --public .` re-reads the parsed pages (no network, nothing re-fetched) and writes **private** worksheets plus the public counts-only `review_riyad-as-salihin.json`:
- **missing numbers** (1208, 1569, 1613, 1793): with the numbers on both sides and their pages — not extracted, not invented; `sunnahsource.py check-worksheets` asks SunnahSource whether it has them;
- **missing English** (17 hadiths: 9 pages whose English side has fewer hadiths, 2 pages whose chapter number differs between the languages): listed, never paired by position;
- **repaired numbers** (2 Arabic, 8 English printed slips, each with printed → used);
- **ambiguous sections** (132 Arabic, 117 English: a singular «غريب الحديث»/«هداية الحديث» label after a run of several hadiths): **no longer attached to any hadith** — they are kept apart with the run's size and candidate numbers until a reviewer assigns them, so no benefit or word meaning is attributed to a hadith by guesswork;
- **unattached blocks** (14: 7 Arabic, 7 English), placed by the hadith before them.
The original pages stay untouched in the private raw folder; a copy of the parsed state from before this change is kept privately. Rebuilding with `match_book.py --ids <earlier run>` kept all 1,892 stable ids.

