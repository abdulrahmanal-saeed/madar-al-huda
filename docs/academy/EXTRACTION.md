# Academy extraction tool

`tool/academy/extract_docs.py` turns the owner's Google Docs (exported as Docs API JSON) into `academy-package/1` files that the admin MCP or importer accepts as **drafts**. Python standard library only.

```bash
python3 tool/academy/extract_docs.py tracker PRODUCTION_TRACKER.txt > manifest.json
python3 tool/academy/extract_docs.py build manifest.json DOCS_DIR OUT_DIR
```

`DOCS_DIR` holds `<docId>.json` per document. Output (`package-0001.json` …, at most 100 records each, plus `validation.json`) is written **outside the repository**: real lesson text never enters git (`tool/check_private_content.py`).

## What it does and does not do

- Copies text verbatim (UTF-8, diacritics, citation markers such as `[مسلم، 8a]`). It never paraphrases, fixes or completes anything.
- `tracker`: reads lesson headers (`FND-AQD-01 • title`) and the document links under them (article AR/EN, scripts, activity, quiz, review cards, evidence, lesson card, or one "index" document).
- `build` parses today: **articles** (title, headings, paragraphs, tables) and **lesson quizzes** (question header with type/skill/objective/`eligible_for`, bilingual prompt and options, answer key, correct/incorrect feedback, evidence ids, pass mark, declared question count).
- Not parsed yet, reported under `unparsed`: activities, flashcards, evidence/source documents, lesson card. Their formats have not been verified against real files.
- Lessons that only have an index document are reported under `problems` until the index is resolved and fetched.
- `validation.json` lists missing documents, unparsed documents and problems (for example a quiz header that says 5 questions when 4 were read). The exit code is 1 when there are problems.

## Verification so far

- 8 unit tests with synthetic documents, including a cross-check that the PHP importer accepts every record produced.
- Pilot (scratchpad only): the real FND-AQD-01 quiz format (multiple choice, true/false, key, feedback, evidence, scoring) was read and parsed correctly; the real Arabic article uses TITLE / HEADING_2 / plain paragraphs, which the parser handles.
- Not done: Intermediate and Advanced pilots (their trackers were not readable in this session), the English articles and the other document types, and the full 360-lesson run, which is an owner-run step.
