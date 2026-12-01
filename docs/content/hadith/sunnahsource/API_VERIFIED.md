# SunnahSource API — verified facts (2026-12-01)

Measured by real requests with the owner's per-book keys (never printed). Counts and shapes only; no hadith wording is recorded here.

## The API
| | |
|---|---|
| Base URL | `https://sunnahsource.org/hadithapis/api/` (GET) |
| Authentication | header `X-API-Key` (a `key` query parameter also exists; **not used**, a key must not sit in a URL). One key per book. Without a key: HTTP 401 `{"error":"Missing API key…"}` |
| One hadith | `?book=<slug>&number=<n>` (HTTP 404 with `error`, `nearest`, `hint` for a number that does not exist; the hint says numbers are sunnah.com reference numbers such as `1`, `8a`, `272`) |
| A page | `?book=<slug>&page=<n>&per_page=<m>` |
| Page size | **`per_page`** (the names `limit`, `pageSize`, `size`, `perPage`, `page_size` are ignored). **Capped at 50**: `per_page=100` returns 50 and says `perPage: 50` |
| Page envelope | `book{slug,name,arabicName,languagePair,hadithCount}`, `page`, `perPage`, `total`, `totalPages`, `hadiths[]` (a single-number answer has `hadith` and a one-item `hadiths`) |
| End of the book | a page beyond the last is HTTP 200 with an empty `hadiths`; `page=0` behaves as page 1; with no `page` the first page is returned |
| Record | `id` (integer key, **not a position**: one Bukhari record has id 40751 among ids 126 and 128), `hadithNumber` (string), `chapterId` (equals `chapter.number` in every record seen), `bookSlug`, `arabic{hadith,heading}`, `english{hadith,heading,narrator}`, `chapter{number,arabic,english}`, `grading`, `gradeArabic`, `source`, `sunnahRef`, `inBookRef` |
| Same shape in all 18 books | yes (every field above, in every collection). Differences are in what is filled, see below |
| Rate limiting | none met at one request per 1.5 s (about 1,000 requests, no 429) |

## How the hierarchy is read
`chapter` is the **book (kitab)** of the collection (number, Arabic, English); `arabic.heading`/`english.heading` is the **chapter (bab)** and appears only on some hadiths (for example in Bulugh al-Maram it is on 338 of 1,767). The adapter therefore builds Collection → Book → Chapter → Hadith, makes a chapter only where a heading exists (one run of the same heading is one chapter) and puts a hadith without a heading **directly under its book**; it never attaches it to the nearest chapter. `chapterId` alone is not used as an identity.

## What differs between collections
- **Grades** (`grading`, `gradeArabic`): present for Abu Dawud (Al-Albani), Tirmidhi, Nasa'i, Ibn Majah (Darussalam), Shama'il (Zubair Aliza'i), Mishkat (Albani and Zubair Aliza'i, joined with `;`), Ahmad (Darussalam), and for 2 hadiths of Bulugh and Virtues; **empty** for Bukhari, Muslim, Malik, Adab, Riyad as-Salihin, Nawawi 40, Qudsi 40, Hisn and Shah Waliullah 40. Empty stays empty. The grader's name is inside the grade text and is kept as written.
- **Numbers**: `hadithNumber` is the sunnah.com reference number (Muslim's are mostly of the form `1a`/`1b`, unique). It is **not unique** in several books (Bulugh, Tirmidhi, Malik, Ibn Majah, Nasa'i, Adab) and empty or `0` for a few records (Bukhari 1, Mishkat 13 (twelve `0` and one empty), Malik 125). The in-book reference (`inBookRef`, or `sunnahRef` in Malik) is unique in most of them.
- **Missing text**: 125 Malik records and 1 Bukhari record have no Arabic text (the English exists for most).
- **`inBookRef`** is empty in Nawawi 40, Qudsi 40, Shah Waliullah 40, Virtues and Hisn, and partly empty in Adab (50 records), Malik (40) and Ahmad (15); `sunnahRef` is filled for every record of every book.
- Ahmad: **1,374** records (the public sample file mentions 28,000): this key serves a part of the Musnad; completeness is the vendor's to explain.

## Per book (all counts from the API; the panel figures the owner reported all match)
| book | panel | received | match | books (kitab) | chapters (bab) | hadiths without a chapter heading | with a grade | duplicate numbers | empty numbers | no Arabic (skipped) | no English | role |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| nawawi40 | 42 | 42 | yes | 1 | – | – | 0 | 0 | 0 | – | 0 | compare with existing `nawawi-40` |
| bulugh | 1767 | 1767 | yes | 16 | 19 | 1429 | 2 | 252 | 0 | 0 | 0 | new book `bulugh-al-maram` |
| qudsi40 | 40 | 40 | yes | 1 | 0 | 40 | 0 | 0 | 0 | 0 | 0 | new book `forty-hadith-qudsi` |
| bukhari | 7278 | 7278 | yes | 97 | 3853 | 6 | 0 | 0 | 1 | 1 | 1 | new book `sahih-al-bukhari` |
| muslim | 7459 | 7459 | yes | 57 | 1339 | 177 | 0 | 0 | 0 | 0 | 1 | new book `sahih-muslim` |
| riyadussalihin | 1896 | 1896 | yes | 20 | – | – | 0 | 0 | 0 | – | 0 | compare with existing `riyad-as-salihin` |
| abudawud | 5276 | 5276 | yes | 43 | 1884 | 0 | 5195 | 0 | 0 | 0 | 0 | new book `sunan-abi-dawud` |
| tirmidhi | 4053 | 4053 | yes | 49 | 2238 | 0 | 3905 | 55 | 0 | 0 | 0 | new book `jami-at-tirmidhi` |
| nasai | 5768 | 5768 | yes | 52 | 2507 | 0 | 5405 | 3 | 0 | 0 | 0 | new book `sunan-an-nasai` |
| ibnmajah | 4345 | 4345 | yes | 38 | 1536 | 0 | 4184 | 8 | 0 | 0 | 0 | new book `sunan-ibn-majah` |
| shamail | 402 | 402 | yes | 57 | 0 | 402 | 396 | 0 | 0 | 0 | 0 | new book `ash-shamail-al-muhammadiyah` |
| adab | 1326 | 1326 | yes | 57 | 575 | 141 | 0 | 1 | 0 | 0 | 6 | new book `al-adab-al-mufrad` |
| malik | 1985 | 1985 | yes | 61 | 0 | 1860 | 0 | 145 | 125 | 125 | 12 | new book `muwatta-malik` |
| mishkat | 5319 | 5319 | yes | 29 | 713 | 305 | 4814 | 11 | 1 | 0 | 0 | new book `mishkat-al-masabih` |
| ahmad | 1374 | 1374 | yes | 8 | 0 | 1374 | 1358 | 0 | 0 | 0 | 15 | new book `musnad-ahmad` |
| shahwaliullah40 | 40 | 40 | yes | 1 | 0 | 40 | 0 | 0 | 0 | 0 | 0 | new book `forty-hadith-shah-waliullah` |
| virtues | 93 | 93 | yes | 1 | 64 | 0 | 2 | 0 | 0 | 0 | 0 | new book `virtues-of-quran-chapters` |
| hisn | 268 | 268 | yes | 1 | – | – | 0 | 0 | 0 | – | 0 | compare only (in the app) |

## How numbers are made unique for an import (nothing is invented)
A number is kept as it is when it identifies one record. When several records share it, or it is empty, every one of them gets it together with the source's own in-book reference (`6 · Book 1, Hadith 7`), else its sunnah reference, else its record id (`id 15515`). Each entry also carries a reference to its SunnahSource record id. A record with no Arabic text is **not imported**; its id is listed in the coverage report.

## Riyad as-Salihin against the encyclopedia (counts only; see `reports/compare_riyadussalihin.json`)
SunnahSource has all **1,896** numbers (1–1896, no gap), headings for every record, and the **four numbers the encyclopedia lacks (1208, 1569, 1613, 1793)** with Arabic and English. It also has the English of all **17** hadiths the encyclopedia lacks in English. Compared by number, the texts are close (1,209 of 1,892 at minor wording differences), but **our numbers 457–855 are one more than SunnahSource's for the same text** (about 390 hadiths; the best-matching neighbour is number − 1), so Riyad hadiths are never linked by number alone. Which numbering matches the printed book is a reviewer's question.

## Al-Nawawi's Forty against our 42 drafts
Same numbers 1–42, no gaps. None is identical (our stored wording comes from HadeethEnc; SunnahSource's includes the narrator's line and other wording): 28 at minor differences, 13 notable, 1 major (`reports/compare_nawawi40.json`). The 16 hadiths whose HadeethEnc entry is a general one: 11 minor, 5 notable (numbers 12, 14, 18, 31, 39) in `reports/nawawi40_16_wording_check.json`. A reviewer decides; nothing is changed.
