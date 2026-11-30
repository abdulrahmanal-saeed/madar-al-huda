# Hadith encyclopedia — offline data packages

**Task:** `P05H-03` · **Code:** `apps/mobile/lib/features/hadith/data/packages/`, `.../data/local/`

Content reaches phones as **packages**: one per book or optional bundle, each with its own version and SHA-256. Updating content never needs a new APK.

## Files on the device
```
<app support>/hadith/
  content.sqlite          installed content (rebuildable)
  user.sqlite             favorites, bookmarks, reading and memorization progress
  packages/<id>/<version>.full.pkg    last good full copy
  packages/<id>/<version>.delta.pkg   deltas applied on top of it
  downloads/<id>-<version>-<kind>.part  partial download (resumable)
```

## Manifest (served by the Madar server, built in PR 3)
`GET https://quran.abdulrahmanalsaeed.com/admin/?feed=hadith-manifest`

```json
{
  "schemaVersion": 1,
  "kind": "hadith_packages",
  "packages": [
    {
      "id": "nawawi40",
      "version": "1.0.0",
      "kind": "full",
      "bytes": 123456,
      "sha256": "<64 hex>",
      "url": "/admin/?feed=hadith-package&id=nawawi40&version=1.0.0",
      "minSchema": 1,
      "hadithCount": 42,
      "titles": {"ar": "الأربعون النووية", "en": "An-Nawawi's Forty"}
    }
  ]
}
```
- A 404 means nothing is published yet; the app keeps what is installed.
- Package URLs must be `https` on the manifest's host.
- `bytes` (≤ 64 MiB) is shown before downloading. `hadithCount` is informational; the app counts installed entries itself.
- A delta lists `"kind": "delta"` and `"baseVersion"`. The app installs deltas, but the server builds **full packages only** for now; a delta builder can be added later without changing the app.

## Server side (`hosting/admin/hadith-package.php`)
- One package per **published, visible** book, built from the **published revisions** only, by a reviewer or owner (dashboard → Packages). The package id is the book id.
- The file is gzip JSON; its SHA-256 and size go in the manifest. Versions start at `1.0.0` and the patch number increases when the content changes; an unchanged book builds nothing. Built versions are immutable and old ones stay downloadable.
- A build fails for a book (and the reasons are shown) if a source is not `allowed`, or a chapter, topic or parent is not published.
- `GET ?feed=hadith-manifest` → 404 until a package exists, otherwise the manifest with `ETag` (304 supported). `GET ?feed=hadith-package&id=&version=` → the file, `Accept-Ranges: bytes`, single-range `Range` answered with `206`/`Content-Range` (so an interrupted download resumes), `416` for bad ranges, immutable cache headers. A hidden or withdrawn book is neither listed nor served.
- The Dart test `hadith_server_package_test.dart` parses and installs the file the PHP test writes to `apps/mobile/test/fixtures/hadith_server_package.json` (synthetic placeholders), and the PHP test fails if the builder's output drifts from it, so the two sides cannot disagree silently. Regenerate with `HADITH_WRITE_GOLDEN=1 php hosting/tests/hadith_package_test.php`.

## Package file
Gzip-compressed JSON (plain JSON is also accepted, for bundled review copies). Decoded size is capped at 256 MiB.

```json
{
  "schemaVersion": 1,
  "kind": "hadith_package",
  "package": {"id": "nawawi40", "version": "1.0.0", "kind": "full",
              "titles": {"ar": "…", "en": "…"}},
  "sources": [{"id": "hadeethenc", "name": {"ar": "…", "en": "…"},
               "publisher": "HadeethEnc.com", "url": "https://hadeethenc.com",
               "license": "…", "version": "1.8.0",
               "redistribution": "allowed", "modification": "forbidden",
               "credit": {"ar": "…", "en": "…"}}],
  "books":    [{"id": "nawawi40", "title": {…}, "author": {…}, "description": {…},
                "edition": "…", "sortOrder": 1}],
  "chapters": [{"id": "…", "bookId": "…", "parentId": null, "title": {…},
                "intro": {…}, "sortOrder": 1}],
  "topics":   [{"id": "…", "parentId": null, "title": {…}}],
  "hadiths":  [{"stableId": "hadeethenc:4", "legacyId": "4", "revision": 1,
                "reviewStatus": "published", "updatedAt": "…",
                "title": {…}, "text": {…}, "intro": {…},
                "narrator": {"id": null, "ar": "…", "en": "…"}, "isnad": "…",
                "explanation": {…}, "editorNote": {…}, "takhrij": {…},
                "sources": {"text": "hadeethenc", "translation": "hadeethenc",
                            "explanation": "hadeethenc"},
                "sourceVersion": "1.8.0",
                "references": [{"book": {…}, "author": {…}, "chapter": "…",
                                "number": "…", "volume": "…", "page": "…",
                                "edition": "…", "url": "…"}],
                "gradings": [{"grade": {…}, "scholar": {…}, "reference": "…",
                              "notes": "…", "reviewedAt": "…", "sourceId": "…"}],
                "benefits": [{"text": {…}, "sourceId": "…"}],
                "words": [{"word": "…", "meaning": {…}, "sourceId": "…"}],
                "topics": ["…"]}],
  "entries":  [{"id": "nawawi40:1", "hadithId": "hadeethenc:4",
                "bookId": "nawawi40", "chapterId": null, "number": "1",
                "order": 1, "edition": "…", "text": {…}}],
  "deletes":  {"hadiths": [], "entries": [], "chapters": [], "books": [], "topics": []}
}
```
`{…}` is `{"ar": "…", "en": "…"}`; either side may be empty. `deletes` is allowed in deltas only.

## Validation (in the app, before any write)
1. SHA-256 of the file equals the manifest's (or the bundled index's) value.
2. `schemaVersion` is known; newer packages are refused and the installed version stays.
3. Ids are well formed; `stableId` is `namespace:id`; no duplicate stable ids, legacy ids, books, chapters, topics or entries.
4. **Licence gate:** every source has `redistribution: "allowed"`, and every field's `sourceId` is listed.
5. **Review gate:** every hadith has `reviewStatus: "published"`.
6. Every hadith has text in at least one language; every entry has a number.
7. Links resolve (entries → hadiths, books, chapters; chapters → books; topics). For a delta this is checked inside the transaction against the installed rows.
8. A number never repeats within the same book and edition.

## Install
- One SQLite transaction: delete the package's rows (full) or the touched rows (delta), insert, check links, rebuild search rows, record the version. Any error rolls back and the previous version stays.
- After commit, the file is kept as the last good copy; older copies are removed (a full package also removes stale deltas).
- A delta installs only when the installed version equals its `baseVersion`; otherwise the full package is downloaded instead.

## Download
- Streams to `downloads/*.part`. If a partial file exists, the request sends `Range: bytes=<n>-` and appends only on `206` with a matching `Content-Range`; a `200` restarts the file.
- A file larger than listed, or with the wrong hash, is deleted. An incomplete file is kept so the next attempt resumes.

## Bundled packages
`apps/mobile/assets/hadith/packages/index.json` lists packages shipped in the APK:
```json
{"schemaVersion": 1, "packages": [{"id": "…", "version": "…", "file": "….pkg", "sha256": "…"}]}
```
They install on first run, offline. A bundled copy never replaces a newer version downloaded from the server. **The list is empty in PR 2**; the first reviewed collection is added in PR 5.

## Removal and recovery
- Removing a package deletes its rows and files only; `user.sqlite` is untouched.
- If `content.sqlite` fails `PRAGMA quick_check` or cannot open, it is recreated and every stored package is re-imported (full first, then deltas in version order).
