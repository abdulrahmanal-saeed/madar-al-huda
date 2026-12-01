# Production draft import — runbook and status

**Task:** `P05H-19`/`P05H-20` · Drafts only. Nothing is reviewed, approved or published by any step here. The pack, the backups and every content file stay **outside git** (private storage); only this runbook and counts are in the repository.

## Why a command-line tool
The dashboard and the MCP connector take at most 200 items per request (the connector at most 256 KiB), so 48,300 hadiths and 15,680 chapters would need about 330 requests (and the connector's 300-per-hour limit). `hosting/hadith-bulk-import.php` runs the **same import code** (`hadithImportRun`: validation, preview, token, additive merge, drafts only) over the verified pack, in order, on the server. It cannot review, approve or publish, register sources or remove links; it refuses to save without the owner's name, a verified backup and a successful rehearsal of the same pack. It is **not** deployed to the web (the deploy copies only listed paths) and exits unless run from the command line.

## What the pack holds (built by `make_import_pack.py` from the latest valid run of each book; every file checked against its manifest's SHA-256 and listed in `plan.json` and `SHA256SUMS`)
Order: Al-Nawawi's Forty, Riyad as-Salihin, then the 15 new books in the owner's priority order. **329 import files, 17 books, 48,300 hadith records, 63,997 items.**
| Book id | Appearances (hadith entries) | Chapters |
|---|---|---|
| `al-adab-al-mufrad` | 1,326 | 632 |
| `ash-shamail-al-muhammadiyah` | 402 | 57 |
| `bulugh-al-maram` | 1,767 | 35 |
| `forty-hadith-qudsi` | 40 | 1 |
| `forty-hadith-shah-waliullah` | 40 | 1 |
| `jami-at-tirmidhi` | 4,053 | 2,287 |
| `mishkat-al-masabih` | 5,319 | 742 |
| `musnad-ahmad` | 1,374 | 8 |
| `muwatta-malik` | 1,860 | 61 |
| `nawawi-40` | 42 | 0 |
| `riyad-as-salihin` | 1,892 | 385 |
| `sahih-al-bukhari` | 7,277 | 3,950 |
| `sahih-muslim` | 7,459 | 1,396 |
| `sunan-abi-dawud` | 5,276 | 1,927 |
| `sunan-an-nasai` | 5,768 | 2,559 |
| `sunan-ibn-majah` | 4,345 | 1,574 |
| `virtues-of-quran-chapters` | 93 | 65 |

Hisn al-Muslim is not in the pack (the maker refuses it, and the verification flags it if it ever appears). Musnad Ahmad is the part the source serves (1,374 records), not the complete Musnad. The 126 source records without Arabic text (Malik 125, Bukhari 1) are not imported and not invented. No HadeethEnc explanation is attached to a new book by approximate matching (strict matching found no exact match).

## Sources the owner registers first in the dashboard (the tool only checks them; their records are in the pack's `sources/`)
| Source id | redistribution | modification |
|---|---|---|
| `hadeethenc` | allowed | forbidden |
| `riyad-islamenc` | allowed | forbidden |
| `sunnahsource` | allowed | forbidden |

## Steps (owner, or ChatGPT after the owner's go-ahead)
1. **Back up** in hPanel as usual, then upload the pack folder and `hosting/hadith-bulk-import.php` to a private folder **outside `public_html`** (for example `~/hadith-import/`). Do not upload them into any web-served folder.
2. In the dashboard, register the three sources with the values above (`sources/<id>.json` has every field).
3. Over SSH (`ssh -p 65002 …`), with `DB=~/domains/quran.abdulrahmanalsaeed.com/.madar-admin/library.sqlite3` and `ADMIN=~/domains/quran.abdulrahmanalsaeed.com/public_html/admin`:
   - `php hadith-bulk-import.php check --db $DB --admin $ADMIN` — integrity and the current counts (the migrations run here, as they do on the first dashboard request);
   - `php hadith-bulk-import.php backup --db $DB --admin $ADMIN --backup-dir ~/hadith-import/backups` — a consistent copy with its SHA-256 and an integrity check;
   - `php hadith-bulk-import.php sources --db $DB --admin $ADMIN --pack ~/hadith-import/pack` — the three sources exist with the expected rights;
   - `php hadith-bulk-import.php rehearse … --report rehearsal.json` — imports the whole pack into a **copy** of the live database (preview then save, file by file in the order above), checks the counts per book and imports it **a second time** to prove nothing is duplicated. The live database is untouched. **Show this report to the owner.**
4. Only after the owner approves the report: `php hadith-bulk-import.php commit … --backup <the backup> --rehearsal rehearsal.json --approved-by "<the owner's name>" --report commit.json`. Everything is saved as **drafts** named after the owner.
5. `php hadith-bulk-import.php verify …` — counts per book, no published item, no non-draft hadith, no Hisn, and a second import that changes nothing. Then ChatGPT confirms through the connector (`hadith_get_coverage`: 48,300 hadiths, 17 books, 3 sources, 0 published; `hadith_list_books`; `hadith_find_hadiths`).
6. Keep the backup; remove the pack from the server when done. Review, approval, publication and package building stay human steps in the dashboard.

## Verified so far (no production access was available to the assistant)
- The tool, run on the **real pack** against a simulated empty production database (three sources registered, as ChatGPT found it): rehearsal **70 s, 63,997 items created, 0 errors, 0 conflicts; the second import changed nothing; 0 published, 0 non-draft; the live copy untouched**; commit 50 s; verify green. Per-file results are in the rehearsal report (private).
- Automated tests: `hosting/tests/hadith_bulk_import_test.php` (needs approval, backup and rehearsal; refuses a changed file; saves drafts only; a damaged backup is refused; Hisn flagged), `test_make_import_pack.py` (latest run only, SHA-256, order, never over another pack, Hisn refused).
- **Done on the real server by the owner (2026-12-01):** backup, source registration, rehearsal (73 s, 0 errors), commit (drafts), verify: 48,300 hadiths, 17 books, 15,680 chapters, 3 sources, 0 published. Still to do: ChatGPT's read-back through the connector, removing the pack from the server, scholarly review.
