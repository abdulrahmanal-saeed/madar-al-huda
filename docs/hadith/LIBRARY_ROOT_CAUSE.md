# The 327-byte Nawawi package: root cause and fix

## What was observed
The downloadable «الأربعون النووية» package was 327 bytes. Installing it did not make the book readable: the app showed a book with no hadiths.

## Root cause (reproduced)
`hadithAssemble()` built a package for **every published book record**. The book record had been published, but its 42 hadiths were still drafts (an imported hadith is a draft until a person reviews, approves and publishes it). The builder therefore produced a package that held the book's metadata and nothing else, and every later step accepted it:

1. **Builder** — no check that the package held a hadith; `hadith_count` was stored as it came (0, or the number the builder believed).
2. **Manifest and download** — the latest stored package of every published book was listed and served, empty or not.
3. **App** — `HadithPackage.parse` validated links and licences but not that anything was inside, so an empty package installed "successfully".
4. **Dashboard** — nothing showed that a published book had no published hadith.

Reproduction: publish a book, import its hadiths as drafts, press «build packages» (see `hosting/tests/hadith_library_test.php`, section 1).

## What changed
| Where | Change |
|---|---|
| `hadith-package.php` `hadithAssemble` | a book with no published hadith is **refused** ("the book has no published hadiths yet") and nothing is stored |
| `hadithBuildPackages` | the gzip file is read back and its real counts must match before it is stored; counts (`hadith_count`, `entry_count`, `chapter_count`, `valid`) are stored per package |
| `hadithManifest`, `hadithPackageRow` | only the latest **valid** package with ≥ 1 hadith is listed or served; the manifest carries `hadithCount`, `entryCount`, `chapterCount`, size, version and SHA-256 |
| Migration v3 (`hadithPackageMigrate`) | recounts every stored package from its file and marks empty/unreadable ones `valid = 0` (never deleted); race-safe |
| Package format | `package.counts` (`hadiths`, `entries`, `chapters`, `relationships`) — the app compares them with what it parsed |
| App `HadithPackage.parse` | a full package must hold hadiths and entries and a book record; declared counts must be true; a typed `HadithPackageProblem` (empty, checksum, incomplete, invalid, unsupported, mismatch, base) is shown as a localized message |
| App manifest | an entry the server counts as empty (`hadithCount: 0`) is dropped |
| App install | the file must be the package that was listed (id, version, hadith/entry counts); one SQLite transaction, the previous version stays on any failure |
| App start | `purgeEmptyInstalled()` removes an installed package with no hadith so the book is offered again; favorites and progress live in `user.sqlite` and are untouched |
| Dashboard | per-book stages (imported, draft, in review, approved, published, observations, reviewed, downloadable package), a warning for a published book with no published hadith, and a rebuild **plan** that builds nothing |

## Migration and deployment
- Server: the schema migrations run on first use (`hadith_migrations` versions 3 and 4, both idempotent and safe under concurrent requests). No data is rewritten; invalid packages are only marked.
- Existing installed apps: an empty package that is already installed is removed on the next start; a build of the book becomes available again only after its hadiths are published and the packages are rebuilt by a person.
- The content team's review workflow is untouched: nothing here approves, publishes or edits a hadith.
