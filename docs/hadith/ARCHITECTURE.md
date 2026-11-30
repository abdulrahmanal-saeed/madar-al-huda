# Hadith encyclopedia — architecture

**Tasks:** `P05H-02`, `P05H-03` · **Status:** design accepted in PR 1, storage implemented in PR 2.

## Current state (audited 2026-11-30, `main` at d0e349e)
- `apps/mobile/lib/features/hadith/` reads everything live from `hadeethenc.com/api/v1` (`categories/list`, `hadeeths/list`, `hadeeths/one`) via `HadeethEnc` in `data/hadeeth_enc.dart`. Responses are cached as JSON files under `<app support>/hadeethenc/`, so visited hadiths open offline.
- Topics nest up to five levels; browsing is by topic only. Search matches topic titles only, locally.
- The reader shows the Arabic text, translation, explanation, benefits, word meanings, grade, takhrij (`attribution`) and `reference`; favorites, copy and share.
- Favorites: comma-separated HadeethEnc ids in shared preferences under `hadith.favorites.v1` (`data/hadith_favorites.dart`).
- The adhkar screen reuses `hadithDetailProvider` to show narrations by HadeethEnc id.
- There is no local database in the app and no hadith module on the server (`hosting/admin`).
- Known defects fixed in PR 1: substring grade matching (`domain/hadith_grade.dart`); the share text linked to the publisher's site instead of naming the classical source.

### Gaps against the phase goal
| Gap | Planned in |
|---|---|
| No local database; detail needs the API on first view | PR 2 |
| No books, chapters, numbering or multiple gradings | PR 2 (schema), PR 5/7 (data) |
| No admin or MCP management | PR 3 |
| Search covers topic titles only | PR 2 (index), PR 4 (UI) |
| No reading progress or memorization | PR 2 (storage), PR 6 (UI) |

## Layers

```
presentation (hadith_screen.dart, later book/home/search screens)
        │  Riverpod providers
        ▼
HadithRepository  ──────────────► LocalFirstHadithRepository
        │                                 │
        │                 ┌───────────────┴───────────────┐
        ▼                 ▼                               ▼
HadithContentStore   HadithUserStore              HadeethEnc (legacy API,
(content.sqlite)     (user.sqlite +               transition only, and the
        ▲             KeyValueStore mirror)        web build)
        │
HadithPackageManager ◄── manifest + packages from the Madar server (PR 3)
        ▲             ◄── bundled seed packages in assets/hadith/packages
```

- **Local first.** Every read goes to the local content store. Only data that is not installed falls back to the legacy API, and only during the transition. Once a book is installed, browsing it needs no external service.
- **Two database files.** `content.sqlite` holds only data that can be rebuilt from package files kept on the device. `user.sqlite` holds favorites, bookmarks, reading and memorization progress. Removing, updating or rebuilding content never touches user data.
- **Packages are the unit of update.** Each book (or optional bundle) is one package with its own version and SHA-256. Content updates arrive from the Madar server, never through a new APK. See [OFFLINE_PACKAGES.md](OFFLINE_PACKAGES.md).
- **Atomic installs.** A package is validated in full, then all of its rows are replaced inside one SQLite transaction. If anything fails, the transaction rolls back and the previous version stays.
- **Web.** The web build has no local SQLite store. It keeps today's online behaviour through the legacy API, behind a conditional import.

## Server (PR 3)
`hosting/admin/hadith-*.php`, in the dashboard's SQLite file: `hadith_items` (one row per record, with the latest and the published revision), immutable `hadith_revisions` and `hadith_events`, a unique `(book, edition, number)` index, and `hadith_packages` (built files). Model and gates: `hadith-model.php`; workflow: `hadith-storage.php`; import/export: `hadith-import.php`; packages and feeds: `hadith-package.php`; MCP: `hadith-agent.php`; dashboard: `hadith-admin*.php`. See [ADMIN_GUIDE.md](ADMIN_GUIDE.md).

## Screens (PR 4)
`apps/mobile/lib/features/hadith/presentation/`:
- `hadith_screen.dart`: the existing home, now with the installed books, «continue reading», the downloads button and the text search above the topics. Everything that worked before (topics, the HadeethEnc list and reader, favorites, copy, share) is unchanged.
- `hadith_books.dart`: the books header, the book page and the hadiths list of a book or chapter.
- `hadith_record_reader.dart`: one installed hadith per page with previous/next.
- `hadith_search_screen.dart` and `hadith_downloads_screen.dart`.

`data/hadith_app_data.dart` holds the providers. A change to installed content bumps `hadithContentVersionProvider`; a change to progress bumps `hadithProgressVersionProvider`. Screens read through the `HadithRepository`, `HadithProgressStore` and `HadithPackages` interfaces, so widget tests use in-memory copies.

What a hadith page shows depends only on the record: a field the record does not have is not drawn. The publisher credit is built from the record's own sources (credit text and version), never hard-coded.

## Storage choice
- App: `sqflite` (already in the dependency graph transitively) using the platform SQLite. No native library is added to the APK. Full-text search uses **FTS4**, which is available in Android's and iOS's system SQLite. FTS5 is not used because Android's framework SQLite does not guarantee it.
- Host tests: `sqflite_common_ffi` as a dev dependency, with `package:sqlite3` set to load the operating system's SQLite (`hooks.user_defines.sqlite3.source: system`) so tests use an FTS4-capable build. This dev-only setting does not affect the app.
- No code generation (Drift was considered and deferred again: it adds a build step and generated files to a CI that diffs generated output).

## Identity
- `stable_id` is global and never reused: `hadeethenc:<id>` for records that came from HadeethEnc, `mh:<id>` for records created in the Madar admin (PR 3).
- `legacy_id` keeps the HadeethEnc numeric id, so the current screens, favorites, adhkar links and deep links keep working.
- A hadith can appear in several books through `hadith_book_entries`; each entry keeps that book's number, order, edition and wording. Different narrations are different hadith records; similar wording never merges them.

## Attribution rendering
- «المصدر / التخريج» shows the classical sources only (from `hadith_references` and the takhrij text).
- Content from HadeethEnc (explanation, benefits, word meanings, translation) carries a small credit line with the publisher name and, once known from the package, the version. See [SOURCES_AND_LICENSES.md](SOURCES_AND_LICENSES.md).
- Copy and share include the narration and its takhrij; a shared translation adds a one-line translation credit.

## Grading
`domain/hadith_grade.dart` reads the published wording into a structured `HadithGradeReading` (level, tone, `isnadOnly`). The original wording is always the text shown. Multiple gradings by different scholars are separate rows in `hadith_gradings`; the UI lists them rather than collapsing them into one level.

## Search
Normalised copies of the searchable fields are written to a separate FTS4 table (`hadith_search`). The original text is never changed. Normalisation strips tashkeel and tatweel, folds alef/hamza forms, ى/ي and ة/ه, lowercases Latin text and removes Latin diacritics. Queries are normalised the same way and use prefix matching. Results are ranked in Dart by field weight.

## Security
- Packages are verified by SHA-256 before parsing; sizes are capped; JSON is validated against the schema before any row is written.
- The installer rejects records whose source is not `redistribution: allowed` or whose `review_status` is not `published`.
- No secrets are stored in the app or the repository. Public feeds are read-only.
