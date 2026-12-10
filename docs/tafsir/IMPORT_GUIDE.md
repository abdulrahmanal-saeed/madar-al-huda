# Import guide

Two ways to import: the reproducible offline pipeline (recommended for the
first release and for a source update), and the dashboard upload (for an
operator with the files in hand).

## A. Offline pipeline

Requirements: Python 3.11+ and the three source pairs on disk.

```bash
# 1. Look at what the files contain.
python -m tool.tafsir inspect --source-dir "D:/Madar Alhuda/تفسير"

# 2. Run every check and rewrite the validation report.
python -m tool.tafsir validate --source-dir "D:/Madar Alhuda/تفسير"

# 3. Build the release tree (deterministic gzip, metadata, manifest).
python -m tool.tafsir build --source-dir "D:/Madar Alhuda/تفسير" \
    --version 1.0.0 --output build/tafsir-release --release-date 2026-12-10

# 4. Verify the bytes that would be published.
python -m tool.tafsir verify --release build/tafsir-release
```

`build` refuses to run when a dataset has a blocking problem. Warnings are
copied into `validation.json` and shown in the report.

Output:

```
build/tafsir-release/
  public_html/tafsir-data/…      upload this tree
  private-import/…               keep private, never in the web root
  validation.json
```

The pipeline never edits the source. `gzip` is deterministic (no file name, no
mtime), so building twice from the same files gives the same hashes.

Adding a future tafsir:

1. Add a `Dataset(...)` entry in `tool/tafsir/datasets.py` with a stable id,
   file names, names/authors, language, QUL resource URL and version.
2. Drop the `.db` and `.json` in the source folder.
3. Run `validate` then `build` with a new dataset version.
4. In the dashboard, add the book with the same id, upload the files, publish.

No Flutter or PHP code changes are needed: the app lists whatever the manifest
publishes, and the dashboard accepts any book id that matches the publisher
rules.

## B. Dashboard upload

1. Open `/admin/?section=tafsir`.
2. «إضافة تفسير» if the book does not exist; use the same id as the pipeline.
3. Under «رفع إصدار» pick the version and choose files:
   - `*.db` + `*.json`, or
   - `*.db.gz`, or
   - a `.zip` containing both.
4. The upload is inspected immediately: SQLite integrity, 114 surahs, 6,236
   ayahs, missing/duplicate ayahs, shared passages and unsafe markup.
5. A blocked file is rejected and nothing is stored. A file with warnings is
   stored as a **draft** and the warnings are listed.
6. Press «معاينة» to see sample passages from the draft.
7. «اعتماد للمراجعة», then «نشر». Publishing builds the gzip, writes
   `metadata.json`, copies into `public_html/tafsir-data/`, installs the
   `.htaccess` and rewrites `manifest.json`.

### Bulk import

«استيراد جماعي (ZIP)» takes one archive laid out as:

```
<book-id>/<version>/tafsir.db        or .db.gz
<book-id>/<version>/tafsir.json      optional, .json.gz also accepted
```

Every pair is inspected and stored as its own draft; the message names each
one and any failure. An id that is not in the catalog is reported, never
created on the fly. Files outside that shape (and `notes.txt`-style extras)
are ignored.

Server limits: PHP's `upload_max_filesize`/`post_max_size` must allow the
largest compressed artifact (~8.6 MB for at-tabari). The copy of the raw
database is kept in `.madar-admin/tafsir/imports/<id>/<version>/`; PHP's
`storage` folder needs room for it (about 88 MB for all three).

## C. Registering a prebuilt release

A release built by section A is published on the server with the CLI, not by
copying files:

```bash
php ~/domains/quran.abdulrahmanalsaeed.com/public_html/admin/tafsir-register-cli.php \
    --release=$HOME/tafsir-release-1.0.0
```

It verifies each artifact against `manifest.json`, records the book/version in
the dashboard database, stores the database privately, builds `read.db` and
publishes. Copying `public_html/tafsir-data` alone leaves the read API empty.

## Immutability rules

- Published artifact and overrides names contain a content hash; the publisher
  never overwrites them (`tafsirInstallImmutable` refuses different bytes).
- Re-importing the same version with different database bytes is refused; use
  a new version.
- Republishing after an edit produces a new `edits-<hash>.json`; the manifest
  points at it and the old file stays.
- A lock makes publish/unpublish/rebuild exclusive.

## Re-import rules

- Same version + identical SHA-256 → recognised, nothing duplicated.
- Same version + different bytes → refused; use a new version number.
- New version → another row; the previous version stays importable and can be
  republished as a rollback.

## Editing a verse

The database is never modified. «تفسير آية وتعديله» stores the original and the
new text in `tafsir_edits`; publishing writes `edits.json`. Reverting restores
the original text while keeping both rows in the log. The edit is validated
against the same allow-list (no script/style/iframe/form/img/svg, no event
handlers).

## Removing a book

Unpublish first (it leaves the manifest and disappears from the app), then
delete the book. Deleting while published is refused. Deleting removes the
private imports for that book; old public artifacts stay on disk until removed
manually, which is intentional: a published URL never 404s for a device that
already has the manifest.
