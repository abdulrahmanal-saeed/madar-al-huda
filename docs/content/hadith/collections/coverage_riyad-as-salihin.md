# رياض الصالحين — Riyad as-Salihin: coverage report

**Status:** not importable yet. Nothing was imported, approved or published.

| Item | Value |
|---|---|
| Reference edition | **not chosen** |
| Actual count per the reference edition | unknown until the edition is chosen |
| Hadiths available (matched to the edition's text) | 0 |
| Matched to the original text | 0 |
| Need matching | 0 |
| Missing | unknown (needs the edition's list) |
| Candidate records that are **not** matched | 0 |
| HadeethEnc records that name this book | 0 |
| Arabic text coverage | 0 |
| English translation coverage | 0 |
| Explanation and benefits coverage | 0 |
| Word meanings coverage | 0 |
| Takhrij, grade and narrator coverage | 0 |
| Scholarly review | not started |
| Language review | not started |

## What the book needs
chapters and numbering of a named printed edition, with the text of each hadith in that edition.

## Sources and licences
- **riyadh.islamenc.com (IslamHouse)**: blocked — no published terms; see docs/hadith/SOURCES_AND_LICENSES.md. Not used, as instructed.
- **HadeethEnc**: approved-but-unstructured — topic-based entries; no book, chapter or number

## Blockers
- No reference edition has been chosen. The owner and the reviewer must name the edition (publisher, editor, numbering) first.
- HadeethEnc's files have no book, chapter or number columns, so the book's order, chapters and numbering cannot be taken from them.
- No authorized source with the book's structure and text is available to this project yet.
- None of HadeethEnc's records names this book, so there is no basis to link any record to it.
- The independent Riyad as-Salihin encyclopedia (riyadh.islamenc.com) has no published terms and is not used.

## When a source arrives
Give the owner's private edition file to `match_book.py` (see README). Records match only when the whole normalised Arabic text is equal; an equal opening is reported as "needs matching" and is never linked.
