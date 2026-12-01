# Hadith encyclopedia — data schema

**Task:** `P05H-02` (extends `P03-02`) · Supersedes the hadith lines of [../DATA_MODEL.md](../DATA_MODEL.md).

There are two shapes of the same model:

1. **Canonical (server, PR 3).** Normalised: one row per hadith, linked to books, topics and sources. Admin edits and reviews happen here.
2. **Device (app, PR 2).** Each package is self-contained so a book can be installed or removed on its own. Device rows are keyed by `(package_id, id)`. When the same `stable_id` arrives in two packages, the repository uses the row with the highest `revision`. This duplication exists only on the device cache, never in the authored data.

## Field provenance
- **Imported fields** (from a licensed source) are stored verbatim and carry the `source_id` of their group: `text_source_id`, `translation_source_id`, `explanation_source_id`, and `source_id` on benefits/words/gradings. If the source forbids modification, the admin locks them (PR 3).
- **Editorial fields** written by the Madar team (`editor_note_ar/en`) are kept separate and labelled in the UI. They never overwrite imported text.

## Logical entities → device tables

### `hadith_packages`
| Column | Type | Notes |
|---|---|---|
| id | TEXT PK | e.g. `nawawi40` |
| version | TEXT | package version, semver |
| schema_version | INTEGER | package format version |
| sha256 | TEXT | of the package file |
| bytes | INTEGER | |
| title_ar, title_en | TEXT | |
| bundled | INTEGER | 1 if it came with the app |
| installed_at | TEXT | ISO-8601 UTC |

### `hadith_sources` (`hadith_sources` in the spec)
`package_id, id, name_ar, name_en, publisher, url, license, version, redistribution ('allowed'|'restricted'|'unknown'), modification ('allowed'|'forbidden'|'unknown'), credit_ar, credit_en`. PK `(package_id, id)`.

### `hadith_books`
`package_id, id, slug, title_ar, title_en, author_ar, author_en, description_ar, description_en, edition, cover_url, sort_order`. Visibility and publication status live on the server; a book only reaches the device when published.

### `hadith_chapters`
`package_id, id, book_id, parent_id, title_ar, title_en, description_ar, description_en, intro_ar, intro_en, quran_refs (TEXT, JSON list of {surah, from, to}; content schema 2), sort_order`. Nested chapters (كتاب → باب) use `parent_id`; siblings keep the source's order in `sort_order`. The introduction (often Quran verses) is `intro_*`; the verses it refers to are `quran_refs`, validated (surah 1–114, from ≤ to, at most 50 ranges) and shown as links into the Quran reader; the source's guidance from those verses and other chapter-level notes go in `description_*`. All of them only when a licensed source provides them.

### `hadiths`
| Column | Notes |
|---|---|
| package_id, stable_id | PK |
| legacy_id | HadeethEnc id, nullable |
| revision | INTEGER, increases on every published change |
| title_ar, title_en | |
| text_ar, text_en | full report as published |
| intro_ar, intro_en | narrator opening, when the source marks it |
| narrator_id | stable id of the companion record (cross-module, PR 6), nullable |
| narrator_ar, narrator_en | |
| isnad_ar | |
| explanation_ar, explanation_en | |
| editor_note_ar, editor_note_en | Madar editorial note, separate from imported text |
| takhrij_ar, takhrij_en | e.g. «متفق عليه», «رواه مسلم» — takhrij, never a grade |
| text_source_id, translation_source_id, explanation_source_id | provenance |
| source_version | version of the export the record came from |
| review_status | only `published` is accepted on the device |
| updated_at | ISO-8601 UTC |

### `hadith_book_entries`
`package_id, id, hadith_id, book_id, chapter_id, number (TEXT, original numbering, e.g. "1", "12a"), sort_order (INTEGER, original order), edition, text_ar, text_en` (collection-specific wording when it differs from the hadith record). The same hadith may appear in several books with different numbers and wording, and several times in one book (each appearance has its own number, chapter, order and wording). The identity of an entry is (book, edition, number); numbers are unique per book and edition. On the server an import merges entries by that identity (see IMPORT_GUIDE).

### `hadith_references`
`package_id, id, hadith_id, book_ar, book_en, author_ar, author_en, chapter, number, volume, page, edition, url, sort_order`. Shown under «المصدر / التخريج».

### `hadith_gradings`
`package_id, id, hadith_id, grade_ar, grade_en (verbatim), scholar_ar, scholar_en, reference, notes, reviewed_at, source_id, sort_order`. Several rows per hadith when scholars differ. The app reads each wording with `readHadithGrade` and lists all of them.

### `hadith_benefits`
`package_id, id, hadith_id, text_ar, text_en, source_id, sort_order`.

### `hadith_words`
`package_id, id, hadith_id, word_ar, meaning_ar, meaning_en, source_id, sort_order`.

### `hadith_topics`, `hadith_topic_links`
Topics: `package_id, id, parent_id, title_ar, title_en, sort_order`. Links: `package_id, hadith_id, topic_id`.

### `hadith_search` (FTS4)
`package_id (not indexed), stable_id (not indexed), title, body, narrator, book, numbers, explanation, extra`. All indexed columns hold normalised text only (see [ARCHITECTURE.md](ARCHITECTURE.md#search)).

## User database (`user.sqlite`)

### `hadith_user_progress`
| Column | Notes |
|---|---|
| stable_id | PK |
| favorite | 0/1 |
| bookmarked | 0/1 |
| read_status | `unread` \| `read` |
| memorization_status | `none` \| `planned` \| `learning` \| `memorized` |
| last_read_at | ISO-8601, nullable |
| review_at | next memorization review, nullable |
| updated_at | ISO-8601 |

### `hadith_reading_positions`
`book_id PK, stable_id, entry_id, updated_at` — the last hadith read in each book.

### `hadith_user_meta`
`key PK, value` — e.g. the legacy favorites import marker.

## Editorial reviews (server only, migration 2)
`hadith_reviews`, `hadith_review_history` and `hadith_review_inspections` live in the dashboard database next to the hadith tables and are **not** part of any package or of the device databases. See [EDITORIAL_REVIEWS](EDITORIAL_REVIEWS.md).

## Schema versioning
- Each database uses `PRAGMA user_version`.
- Migrations are an ordered list; each step runs in its own transaction and is tested from every earlier version.
- Content DB migrations may drop and rebuild tables, because content can be re-imported from stored packages. User DB migrations must preserve every row.
- The package format has its own `schemaVersion`; the app rejects packages newer than it understands and keeps the installed version.
