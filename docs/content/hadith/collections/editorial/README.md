# Editorial collections — «Selected hadiths from al-Bukhari and Muslim» and «Qudsi hadiths»

**Tasks:** `P05H-04k`, `P05H-04l` · **Status:** criteria and review worksheets only. **Nothing is chosen, imported or published.**

These two collections are made by Madar Al-Huda. They are not copies of one printed book, so there is no edition to match them against and no expected count. What they contain is decided by a qualified reviewer, one record at a time.

## What the tool prepares
`python3 -I editorial_candidates.py --ar ar.csv --en en.csv --private-dir <private> --report-dir .`

- **Private worksheet** (`sahihayn-candidates.csv`, `qudsi-candidates.csv`, with the Arabic wording, outside the repository): one row per candidate with the HadeethEnc id and link, the publisher's takhrij and grade, whether an English text, an explanation and benefits exist, a duplicate group when two records have exactly the same Arabic text, and empty `decision` and `reviewerNote` columns for the reviewer.
- **Public report** [`editorial_candidates.json`](editorial_candidates.json): counts and ids only.

## Criteria for a candidate (they only decide who is listed for review)
| Collection | Listed when |
|---|---|
| Selected hadiths from al-Bukhari and Muslim | the publisher's takhrij says «متفق عليه» (agreed upon), or names both al-Bukhari and Muslim |
| Qudsi hadiths | the publisher's own text calls the narration Qudsi, or the narration opens with a divine-speech formula («قال الله تعالى», «يرويه عن ربه» …). The formula alone is weak evidence |

## What the reviewer must do before anything is imported
1. Verify each candidate against the original collections (the takhrij names the book and often the number): confirm it is in both Sahihs (agreed upon) or is a Qudsi hadith as scholars classify it; reject the rest, with a note.
2. Choose the **narration**: one record per narration; a hadith that the sources give in several wordings is not merged (the dashboard keeps them separate and warns).
3. Document the **selection criteria** and the **order** (a thematic order of chapters decided by the reviewer; HadeethEnc has no order of its own).
4. Confirm the grade and the takhrij against the original sources, and the language of the Arabic and the English.
5. Write the **description** of the collection: exactly what it is (a selection by Madar Al-Huda, how it was chosen, that it is not a printed book and not complete).
6. Only then does the owner build an edition file (see `README.md` in this folder, `match_book.py`) with the chosen records and import it as drafts, which go through the normal review and publication.

## What is not done
- No candidate is accepted automatically; no final count is invented; no collection is described as complete.
- The candidate lists are not counted as "available hadiths" in any coverage report (they are shown as unmatched candidates).
