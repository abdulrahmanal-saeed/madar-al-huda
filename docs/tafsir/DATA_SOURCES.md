# Data sources

All three datasets come from the Quranic Universal Library (QUL) by Tarteel
and contributors: <https://qul.tarteel.ai/resources/tafsir>. The local files in
`D:\Madar Alhuda\تفسير` are the published QUL JSON and SQLite pairs. They were
inspected, not re-downloaded, and never edited.

## What is known for certain

| Dataset id | Source files | Rows | Passage texts | Shared ayahs |
|---|---|---|---|---|
| `ar-ibn-kathir` | `ar-tafsir-ibn-kathir.db` / `.json` | 6,236 | 1,911 | 4,325 |
| `ar-al-tabari` | `ar-tafsir-al-tabari.db` / `.json` | 6,236 | 3,636 | 2,600 |
| `en-ibn-kathir` | `en-tafisr-ibn-kathir.db` / `.json` | 6,236 | 1,902 | 4,334 |

The English file name is spelled `en-tafisr-…` as distributed. The published id
is `en-ibn-kathir`; the files on disk keep their original name.

Sizes and SHA-256 of the exact files used are recorded in
`VALIDATION_REPORT.md` and in every `metadata.json` of the release.

## Dataset records

### `ar-ibn-kathir` — تفسير ابن كثير

- **Work:** تفسير القرآن العظيم.
- **Author:** إسماعيل بن عمر بن كثير (d. 774 AH).
- **Language:** Arabic (RTL).
- **QUL resource:** <https://qul.tarteel.ai/resources/tafsir/22>.
- **QUL version:** `1742144730`, updated 16 March 2025; JSON MD5
  `5b0025817be94fac4f3090a5eb6c1d2e`.
- **Edition:** not verified. The text carries a critical apparatus with
  manuscript sigla (أ، جـ، و، ط، م) and editor notes in `[[ … ]]`, which means
  it follows a multi-manuscript critical edition; the printed edition and its
  editor are not named in the files.
- **Nature of the text:** commentary only. One passage often covers several
  consecutive ayahs.

### `ar-al-tabari` — تفسير الطبري

- **Work:** جامع البيان عن تأويل آي القرآن.
- **Author:** محمد بن جرير الطبري (d. 310 AH).
- **Language:** Arabic (RTL).
- **QUL resource:** <https://qul.tarteel.ai/resources/tafsir/tafsir-al-tabari>.
- **QUL version:** `1750073873`, updated 16 June 2025; JSON MD5
  `d47fb8e59541a361da8c533c494a2cd6`.
- **Edition:** not verified. Same critical-apparatus markers as above.
- **Nature of the text:** commentary with isnad chains and footnotes; Qur'anic
  quotations are wrapped in `qpc-hafs` spans.

### `en-ibn-kathir` — Tafsir Ibn Kathir (English)

- **Work:** an abridged English rendering of Ibn Kathir's tafsir (not a
  translation of the Arabic file above).
- **Author of the original:** إسماعيل بن عمر بن كثير (d. 774 AH).
- **Translators / publisher:** not stated in the files; **not verified**.
- **Language:** English (LTR).
- **QUL resource:**
  <https://qul.tarteel.ai/resources/tafsir/tafsir-ibn-kathir-english>.
- **QUL version:** `1763643754`, updated 20 November 2025; JSON MD5
  `c9ddeec1640a22ab8ce59df341f73b29`.
- **Nature of the text:** shorter than the Arabic file. Each entry usually
  opens with the English translation of the verse (`class="en translation"`),
  then the abridged commentary, with Arabic quotations kept in Arabic.
- **Known data quirk:** 62,022 nodes carry a `lang` attribute with 83 distinct
  values (`en`, `ar`, `sd`, `su`, `jv`, `ceb`, `ps`, …). Many of those values
  sit on English text, evidently from a language detector. The attributes are
  kept exactly as published; the reader takes direction from the dataset
  language and marks only `ar`/`qpc-hafs` spans as RTL. This is recorded as a
  warning in the validation report.

## Licence and rights

The three QUL resource pages state, for each of these tafsirs:

> Licence not yet confirmed … Until we do, treat it as all rights reserved and
> check its terms with the publisher before you use it.

The project owner has approved using these files and redistributing them inside
Madar Al-Huda. That approval is recorded here as the project decision; it is
**not** a statement that QUL or the publisher has confirmed terms. The state is:

- `licence`: “QUL resource licence not yet confirmed; the project owner
  approved use and redistribution.”
- The same sentence is written into each published `metadata.json` and the
  manifest, so the attribution travels with the data.

Before a store release, the licence question should be settled with QUL or the
publisher, and this file updated with the answer. No edition, editor or
translator was invented to fill the gap.

## Attribution shown to readers

The reader shows `tafsirSource` (author · work name). The metadata and the
dashboard link back to the QUL resource page. The app does not hide the
source, and the dashboard states it next to each book.

## Update procedure

1. Download the newer QUL pair (JSON + SQLite).
2. Replace both files in the same folder, keeping the file names.
3. Run `python -m tool.tafsir validate` and check the report.
4. Run `python -m tool.tafsir build` with a new `--version` if the text
   changed.
5. Import and publish the new version from the dashboard; the previous version
   can be republished as a rollback.

The `qul_version`, `qul_updated` and `qul_json_md5` fields in
`tool/tafsir/datasets.py` must be updated at the same time, so the manifest
records which QUL revision a release came from.
