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
| `match_book.py` | For when the owner has an authorized, structured edition of a book **kept privately**. Links an edition hadith to a HadeethEnc record only when the whole normalised Arabic text is equal; "same opening" or "very similar" is reported as *needs matching* and is never linked. Structure (chapters, numbers, order, edition) comes from the edition file only. Writes the import envelope to a private, git-ignored folder and an aggregate report here. |
| `test_match_book.py` | Unit tests on invented text. Run: `cd docs/content/hadith/collections && python3 -m unittest -v test_match_book`. |

## Rules these tools follow
- No hadith wording is committed to this public repository (`P05H-01b`): the import files go to `docs/content/hadith/_private/` (ignored by git) or to storage the owner chooses.
- Copies are verbatim; nothing is invented; missing fields stay empty.
- Equal count of Arabic and English benefits is not treated as correspondence: every line stays its own item.
- A hadith that already belongs to another book (for example Nawawi's Forty) keeps that link: a second book's import adds its own entry and keeps the others (PR 7b).
- Output is drafts only. Review, approval and publication are human steps in the dashboard.

## What the owner needs to provide, per book
1. The reference edition (publisher, editor, numbering) and its licence terms in writing.
2. A structured file of that edition (chapters, numbers, Arabic text), kept privately.
3. Then: `python3 -I match_book.py --edition <file> --ar ar.csv --en en.csv --private-dir ../_private --report-dir .`, review the report, import the private envelope in the dashboard, and send it to the scholarly reviewer.
