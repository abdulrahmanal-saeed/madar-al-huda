# SunnahSource import adapter

A **server / import-tool** adapter for the SunnahSource API (`https://sunnahsource.org/hadithapis/api/`). It feeds the existing pipeline (`collections/match_book.py` → dashboard import → drafts). **The mobile app never calls this API.** Verified facts and per-book counts: [API_VERIFIED.md](API_VERIFIED.md). Counts-only reports: [reports/](reports/).

> A key is a credential, not a licence. Downloading into **private** storage needs `SUNNAHSOURCE_PRIVATE_USE` (the owner's instruction). An **importable edition** (the source marked `redistribution: allowed`) and the dashboard import need `SUNNAHSOURCE_TERMS_REF`: a reference to the vendor's written confirmation of permanent storage and offline redistribution. Nothing here sets either for you. See [SOURCES_AND_LICENSES](../../../hadith/SOURCES_AND_LICENSES.md).

## Adding the keys safely
1. Copy `.env.example` to a **private place outside the repository** (e.g. `~/.config/madar/sunnahsource.env`) and fill in the 18 `SUNNAHSOURCE_KEY_<BOOK>` values.
2. `chmod 600` it. The tools refuse a file others can read, and refuse one inside the repository unless it is git-ignored.
3. `export SUNNAHSOURCE_ENV_FILE=~/.config/madar/sunnahsource.env`
4. Never put a key in a tracked file, a URL, a PR, an issue or a log. The key travels only in the `X-API-Key` header, only to an allowed https host, and **no redirect is ever followed**. CI has no keys; `tool/check_private_content.py` fails on key-shaped text in tracked files and never prints it.
5. A key pasted anywhere shared should be rotated in the vendor's panel.
6. Raw responses go to a **private output folder outside the repository** (folders `700`, files `600`; the tool tightens a folder that is more open and refuses a path inside a tracked folder).

## Commands (run from this folder)
```
python3 sunnahsource.py check-config
python3 sunnahsource.py sample  --book nawawi40 --out ~/madar-private/ss --count 5        # one small page (max 25) to look at the structure
python3 sunnahsource.py fetch   --book bulugh   --out ~/madar-private/ss                   # the whole book, 50 per page, resumable (needs SUNNAHSOURCE_PRIVATE_USE)
python3 sunnahsource.py verify  --book bulugh   --out ~/madar-private/ss
python3 sunnahsource.py report-all --out ~/madar-private/ss --report-dir reports          # counts-only report for every downloaded book
python3 sunnahsource.py compare --book nawawi40 --out ~/madar-private/ss --existing <our private drafts> --report reports/compare_nawawi40.json --offsets
python3 sunnahsource.py check-worksheets --out ~/madar-private/ss --review-dir <riyad review dir>   # does SunnahSource have the numbers/English the encyclopedia lacks?
python3 sunnahsource.py edition --book bulugh --out ~/madar-private/ss --edition-file <private>/bulugh.edition.json   # needs SUNNAHSOURCE_TERMS_REF; or --validate-only
```
Then `collections/match_book.py build --edition … --ar … --en … --ids <earlier run>` and the dashboard's import preview. Imports are **drafts**.

## What it guarantees
- Keys: environment or private env file only; redacted from every message, checkpoint and file; one key per book; header only; no redirect; the final address of every answer is checked.
- One request at a time, at least 1.0 s apart (default 1.5 s); retries with back-off for network and 5xx errors only; **HTTP 401/403/429/451 stop the run**.
- `per_page` is never above the server's cap of 50. A full download is pages 1…`totalPages` at 50 and **cannot mix with a sample** (different folders); a checkpoint after every page carries its own SHA-256 and the SHA-256 of every page; a resume is refused if either does not match, if the page size differs, or if the book's size changed. Each page is checked for the page number, page size, expected record count and repeated ids.
- Structure: Collection → Book (kitab) → Chapter (bab) → Hadith, exactly as the API gives it; a hadith without a heading sits directly under its book; nothing is invented. Arabic text is kept whole (isnad and matn are not separated by guesswork).
- Identity: our existing book ids are used for Al-Nawawi's Forty (`nawawi-40`) and Riyad as-Salihin (`riyad-as-salihin`): those two are **compared**, never duplicated; Hisn al-Muslim is **compare only**. A number shared by several records, or empty, is made unique from the source's own references; a record without Arabic text is listed, not imported.
- Authors are editorial metadata (`AUTHORS` in the config, for a reviewer to confirm), never taken from the collection's title.
- Reports hold counts and numbers only; the edition's provenance names SunnahSource per part and states `modification: forbidden`.

## Tests
`python3 -m unittest -v test_sunnahsource`: an **invented** in-memory server shaped like the real API (no network, no key, no real text; key-shaped strings are built at run time).
