# Hadith content and the public repository

**Tasks:** `P05H-01b`, `P05H-14` · **The repository is public.** Source code, tools, documentation, synthetic fixtures, coverage reports (counts and ids) and checksums live in GitHub. Real religious content (hadith wording, translations, explanations, import and source files made from them) does not.

## Where real content lives
| What | Where | Public? |
|---|---|---|
| Edition files, HadeethEnc/Riyad source copies, import envelopes | a private folder chosen by the owner, **outside the repository and outside any web root** (`docs/content/hadith/_private/` is git-ignored if it must sit in the work tree) | no |
| Drafts and reviewed records | the dashboard database `.madar-admin/library.sqlite3`, which the server keeps **outside the web root** (`hosting/admin/storage.php`) | no |
| Published packages | served by `?feed=hadith-manifest` / `?feed=hadith-package`, only for published, reviewed, cleared records (tests: `hadith_package_test.php`) | yes, after review |
| Correspondence with source owners | the owner's private storage; the register records only date, sender and scope | no |

Drafts are never reachable from the web: the feeds read published revisions only, and the draft database is outside the document root.

## What is already in the public repository (history)
`docs/content/hadith/nawawi40/` was merged to `main` in PR #129 (commit `b4caf9d`, 2026-11-30) and therefore **appears in the public Git history**, in clones and in forks made since. Removing the files now does not remove them from history.

| File | SHA-256 |
|---|---|
| `nawawi40.import.json` (42 hadith drafts, HadeethEnc ar 1.8.0 / en 1.25.0) | `21797ea2b7f52d10b0b1bd4bf107a7875c7217a6ac7355d59fc742ac90c8f4bf` |
| `nawawi40.source.json` (source record, no hadith wording) | `f1f4994164f00e8d6690c87e3cda6e208e3232689c2f612f36466f3f0aff4599` |
| `coverage_report.json` (per-hadith grades and notes) | `f5f79f78558fcb2e02a350ef2e4abf156c10a5c20dd2e2560e6cc3d46b4d26d5` |
| `coverage_report.md` | `d899baa4829e65dceda80486ffaefa103f58d3f6e00c2c53fdae9e190500860d` |

Whether HadeethEnc's approval covers publishing these files in a public repository is **not confirmed** (`P05H-01b`). Their published conditions allow republication unmodified with credit, and the files keep the publisher, versions and credit, but the written approval reported by the owner is about offline packaging in the app.

## Migration plan (nothing is deleted without separate approval)
1. **Done in this PR:** the guard `tool/check_private_content.py` (CI) stops any new content or import file from being tracked; tests no longer need the real files (see below); the two `.json` files are on a closed allow-list `docs/content/hadith/PRIVATE_CONTENT_ALLOWLIST.txt`.
2. **Owner, on a machine they control:** `python3 tool/private_content_backup.py create --dest <private folder>` then `verify --dest <private folder>`. The tool refuses a destination inside the repository, copies the four files with mode 0600, writes `MANIFEST.sha256` and re-checks every copy against both the manifest and the repository file. *A backup made inside the build container (done once to test the tool, verified) does not survive the session and is not a backup.*
3. **Owner decision A (needs explicit approval):** remove the files from `main` in a new commit. They stay in history.
4. **Owner decision B (needs explicit approval, not done, not proposed lightly):** rewrite history (force push) to purge them, and/or change the repository's visibility. Neither is done by an assistant without an explicit instruction naming it. Forks and clones already made keep the content regardless.
5. After step 3, empty the allow-list and keep the guard.

## CI and logs
- Tests use **synthetic inputs by default** (`hosting/tests/hadith_forty_inputs.php`, `nawawi40_test.dart`, `hadith_*_test.php`). The same tests run on the real private files when `MADAR_PRIVATE_HADITH_DIR` points at a folder with them (verified locally for both PHP and Dart).
- CI never receives private files and uploads no artifact from content paths; the guard fails a workflow that does, or that prints content paths (`cat`, `head`, `echo` …) to the log. Test failures print ids and counts, not wording.
- Coverage reports written by the tools contain counts, ids and statuses only; `match_book.py` refuses to write one that would contain edition wording.

## For every new source
Put the import files in the private folder (`match_book.py --private-dir`), register the source and import through the dashboard, keep the approval correspondence privately, and commit only: the tool changes, synthetic tests, the aggregate coverage report and checksums.

## The permanent private archive (final closure)
The session's scratch folder can disappear, so the working data is archived with `tool/private_archive.py` (`create` and `verify`): one zip per group and a manifest with the SHA-256 of every file and every archive. It refuses a destination inside a git checkout, env files and any file holding key-shaped text, and `verify` re-reads every file. Groups made on 2026-12-01 (the owner received them and keeps them outside the repository; the keys are in none of them):
`sunnahsource-raw` (the 18 collections page by page with their checkpoints), `hadeethenc-official` (the official CSV files v1.8.0 / v1.25.0), `riyad-source` (the 752 pages, parsed pages, checkpoint, table of contents), `riyad-drafts-and-worksheets` (editions, the import runs with their `ids.json`, the review worksheets and the candidates from SunnahSource), `reports-and-id-registries`, `nawawi40-drafts`.
**Id registries are permanent**: a book built before can only be rebuilt with `--ids <last run>`; displayed numbers once shown stay with their record.

