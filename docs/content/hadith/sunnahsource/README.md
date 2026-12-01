# SunnahSource import adapter

A **server-side / import-tool** adapter for the SunnahSource API. It feeds the existing hadith import pipeline (`match_book.py` → dashboard import → drafts). **The mobile app never calls this API.** The app reads packages built from approved, published content.

> A key is a credential, not a licence. SunnahSource publishes no terms about permanent storage, caching or redistribution (checked 2026-12-01), so a **full download and an importable edition are blocked** until the vendor's written confirmation is recorded in `SUNNAHSOURCE_TERMS_REF`. See [SOURCES_AND_LICENSES](../../../hadith/SOURCES_AND_LICENSES.md).

## What is known and what is not
| Known (public pages) | Not known (needs the vendor's e-mailed documentation) |
|---|---|
| Paid API by Hafiz Developers; keys are issued after approval; the public sample file lists 21 books | production base URL and endpoint paths |
| Per-book keys; the vendor's panel reports the counts in `sunnahsource_config.py` (to be **verified**, never trusted) | authentication style (Bearer, header, query) |
| | pagination and the response shape (so the **mapping** below is an assumption) |
| | terms: permanent storage, offline redistribution, translations, gradings, rate limits, attribution |

So the endpoint, authentication, pagination and field mapping are **configuration**, not code. Nothing here guesses a URL or sends a key to a host that is not allowed. No real API call has been made by this repository's tooling.

## Adding the keys safely
1. Copy `.env.example` to a **private place outside the repository**, e.g. `~/.config/madar/sunnahsource.env`, and fill in the values the vendor gave you.
2. `chmod 600` it. The tools refuse a file readable by others, and refuse one inside the repository unless it is git-ignored.
3. Point the tools at it: `export SUNNAHSOURCE_ENV_FILE=~/.config/madar/sunnahsource.env` (or export the variables in your shell).
4. Never put a key in a file that git tracks, in a URL you paste, in a PR, an issue, a chat or a CI log. CI has **no keys** and runs only against an invented server. `tool/check_private_content.py` fails the build if key-shaped text is tracked; the text itself is never printed.
5. A key that was ever pasted somewhere shared (a chat, a ticket) should be rotated in the vendor's panel.
6. Raw responses go to a **private output folder outside the repository** (`--out`); the tool refuses a path inside a tracked folder.

## Commands (run from this folder)
```
python3 sunnahsource.py check-config                                   # names only: which keys, URL, mapping and terms are set
python3 sunnahsource.py fetch  --book nawawi40 --out ~/madar-private/ss --limit 5   # a small SAMPLE (max 25 items) to study the real structure
python3 sunnahsource.py verify --book nawawi40 --out ~/madar-private/ss --report ~/madar-private/ss/nawawi40.verify.json
python3 sunnahsource.py fetch  --book nawawi40 --out ~/madar-private/ss --all       # FULL download: refused unless SUNNAHSOURCE_TERMS_REF is set
python3 sunnahsource.py edition --book nawawi40 --out ~/madar-private/ss --edition-file ~/madar-private/ss/nawawi40.edition.json   # for match_book.py; needs the terms reference and a finished download
```
Order of work (the owner's priority): `nawawi40`, `bulugh`, `qudsi40`, `bukhari`, `muslim`, `riyadussalihin`, then the rest of the Six Books, `shamail`, `adab`, `malik`, `mishkat`, `ahmad`, `shahwaliullah40`, `virtues`. `hisn` is **comparison only**: it is already in the app (adhkar) and is never imported or duplicated.

Steps for each book, after the vendor's documentation is in hand:
1. Sample (≤ 25 items), study the real structure, write the private mapping file from `mapping.example.json` (set `SUNNAHSOURCE_MAPPING`).
2. `verify` (counts, number gaps, duplicates, empty fields, chapters, translations and grades present, the panel's figure against what arrived). Counts only; no wording in reports.
3. With the written terms recorded: full download, `verify` again, then `edition` → `match_book.py` (strict statuses; only exact matches are linked) → import as **drafts**.
4. Comparison against existing content (the 42 Nawawi drafts, Riyad, Hisn) uses `compare_numbered` (a function for now, not yet a command; exact / formatting-only / similar / different / missing; numbers and counts only).

## What it guarantees
- Keys only from the environment or a private env file; redacted from every message, checkpoint and file; sent only over HTTPS to `SUNNAHSOURCE_ALLOWED_HOSTS`; each book uses **its own** key.
- One request at a time, at least 1.0 s apart (default 1.5 s); retry with back-off for network and 5xx errors only; **HTTP 401/403/429/451 stop the run** (a `Retry-After` of ≤ 120 s on 429 is honoured once).
- A checkpoint after every page; an interrupted run resumes; raw pages are stored with their SHA-256.
- A wrong mapping fails loudly instead of importing partial data.
- The edition carries per-part provenance with the vendor named; `redistribution: allowed` is written only with a recorded written confirmation, `modification: forbidden` always.

## Tests
`python3 -m unittest -v test_sunnahsource` — an **invented** in-memory server; no network, no key, no real text. Key-shaped strings are built at run time.
