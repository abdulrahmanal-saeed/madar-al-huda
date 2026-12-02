# Reading published books online

A published book can be read without installing it. The app uses read-only feeds of the Madar server (`/admin/?feed=…`). They return **published content only**: a draft, an unapproved record, a hidden book, a source not cleared for redistribution, or a book with no published hadith does not exist for them (404 or absent from the list).

| Feed | Answer |
|---|---|
| `hadith-books` | readable books: titles, author, cover, **published** hadith and chapter counts, and the downloadable package (version, bytes, hadith count) when a valid one exists |
| `hadith-book&id=` | one book with its published chapters and per-chapter counts |
| `hadith-entries&book=&chapter=&offset=&limit=` | a page (≤ 100) of the book's published hadiths in edition order |
| `hadith-record&id=` | one published hadith in the **same package format** an installed book uses (validated by the same parser), including its approved relationships |
| `hadith-search&q=&book=&offset=&limit=` | search of published hadiths: text, title, narrator, id and hadith number; Arabic matched without tashkeel, with alef/ya/ta forms folded, English without case |

Answers carry an `ETag`; a feed is read-only (`GET`/`HEAD`).

## In the app
- `LocalFirstHadithRepository`: an **installed** book is always read from the device; only a book that is not installed is read online. The two are never mixed in one list.
- Search: online when connected (whole library); the installed books answer in airplane mode. Search inside an installed book, and by grade tone, stays on the device.
- Favorites, reading position and progress are keyed by the hadith's stable id, so they are the same online, offline, after an update and after removing a book.
- The Books tab lists published books from the server together with installed ones; offline it lists the installed ones and says so.
- Nothing is cached as "installed" by reading online; downloading is the explicit action.

Limits: the hadith list of a book read online loads up to 5,000 entries (50 pages) in order; chapters narrow it.
