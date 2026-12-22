# Deployment

## Rollout order (do not change it)

The compatibility adapter and the new client both depend on published data, so
the data must be live before either is switched on. Keep the current Quran
function and the current app in service until every step below passes.

1. **Deploy the dashboard code** (`hosting/admin/**`). The workflow runs
   `tafsir_test.php` before touching the server.
2. **Import or register the three datasets** (`ar-ibn-kathir`,
   `ar-al-tabari`, `en-ibn-kathir`) and publish them.
3. **Verify the published data and all three first-party feeds**:
   `?feed=tafsir-manifest`, `?feed=tafsir` for each book and a known verse,
   `?feed=tafsir-search`, the artifact URLs (size, SHA-256, gzip headers,
   ranges), and one edited verse if overrides exist.
4. **Deploy the new Quran edge function** (compatibility adapter) only after
   step 3 passes. Until then the current function stays as it is and serves
   whatever it served before; the adapter points at the data published in
   step 2, so there is no window with an empty tafsir.
5. **Release the app** after the Linux CI and the store checks pass. Older
   builds keep reading through the adapter; new builds use the manifest.

Confirm the QUL/publisher right to redistribute before any public release; the
owner approval recorded in `DATA_SOURCES.md` is not a licence confirmation.

## What this branch deploys

- Code: the new `hosting/admin/tafsir-*.php`, `index.php`, `governance.php`,
  the new PHP test, the Flutter feature, the docs.
- Data: **not** in this branch. Databases stay out of git; they are published
  from the dashboard after the code is live.

The existing workflow `.github/workflows/hostinger-admin-deploy.yml` deploys
`hosting/admin/**` to
`~/domains/quran.abdulrahmanalsaeed.com/public_html/admin/` over SSH with a
pinned host key. It does not touch `public_html/tafsir-data/`, so the first
data upload is a separate, deliberate step.

## Server layout used by this feature

```
domains/quran.abdulrahmanalsaeed.com/
├── public_html/
│   ├── admin/                    dashboard (existing deploy)
│   └── tafsir-data/              NEW public artifacts
│       ├── manifest.json
│       ├── .htaccess
│       └── <id>/<version>/tafsir.db.gz, metadata.json, edits.json
└── .madar-admin/
    ├── library.sqlite3           dashboard data (tafsir_* tables live here)
    └── tafsir/                   NEW private storage
        ├── imports/<id>/<version>/source.db, source.json
        └── builds/<id>/<version>/read.db, metadata.json
```

`public_html/tafsir-data/` is created automatically on the first publish. The
dashboard writes `.htaccess` there with:

- `Content-Type: application/gzip` for `*.db.gz`
- `Header unset Content-Encoding` (so Apache never double-compresses)
- `Cache-Control: public, max-age=31536000, immutable` for artifacts
- `Cache-Control: public, max-age=60` for the manifest
- `Options -Indexes`

Apache serves static files with range support by default; the app uses it to
resume a download. HTTPS is already enforced on the domain.

## Option 1 — publish from the dashboard (recommended)

Prerequisite: credentials for the existing owner account and the files
reachable from the browser.

1. Deploy the code (merge to `main` or run the workflow manually).
2. Sign in at `https://quran.abdulrahmanalsaeed.com/admin/`.
3. Open «إدارة التفاسير».
4. For each book: add/edit the metadata, upload the `.db.gz` (or `.db` + `.json`),
   inspect the preview, «اعتماد للمراجعة», then «نشر».
5. Confirm `https://quran.abdulrahmanalsaeed.com/tafsir-data/manifest.json`
   returns the three books, and that each `download_url` returns a file whose
   SHA-256 equals the manifest value.

The dashboard does the copy, gzip, metadata, `.htaccess` and manifest rewrite;
nothing has to be uploaded by hand.

## Option 2 — register a prebuilt tree on the server

A release built with `python -m tool.tafsir build` must be **registered**, not
copied: the feed reads the private `read.db` and the dashboard database, so a
plain `scp` into `public_html` produces a manifest that the site cannot serve.
The registration command verifies every artifact against the manifest, stores
the database in `.madar-admin/tafsir/`, records the version, builds `read.db`
and publishes the manifest.

```bash
# Upload the release folder to the private home directory, outside public_html
scp -P 65002 -r build/tafsir-release \
    <user>@<host>:~/tafsir-release-1.0.0

ssh -p 65002 <user>@<host> \
  'php ~/domains/quran.abdulrahmanalsaeed.com/public_html/admin/tafsir-register-cli.php \
     --release=$HOME/tafsir-release-1.0.0'
```

This first run changes nothing: it prints each book that would go live, the
version it replaces and a code. Run the same command again with
`--confirm=<code>` to publish. The code stops working if the release or the
published set changes in between.

The command prints one line per book (`OK <id> <version>: <ayahs> ayahs, sha …`)
and exits non-zero if any book failed. Run it over SSH: the file lives in
`admin/`, where `.htaccess` denies every PHP file except `index.php`.
`--public=` and `--storage=` override the destination and the private tafsir
root when testing.

Do **not** copy `private-import/` anywhere on the server; it is only a backup
of the source JSON.

Then verify (artifact names carry the content hash, so read them from the
manifest):

```bash
curl -fsS https://quran.abdulrahmanalsaeed.com/tafsir-data/manifest.json \
  | python3 -c 'import json,sys; m=json.load(sys.stdin); [print(b["id"], b["artifact"]["path"]) for b in m["books"]]'
# for each printed path:
curl -fsSI "https://quran.abdulrahmanalsaeed.com/tafsir-data/<path>"
# expect: 200, Content-Type: application/gzip, no Content-Encoding,
#         Accept-Ranges: bytes, Cache-Control: immutable
curl -fsS -r 0-1023 -o /tmp/head.bin \
    "https://quran.abdulrahmanalsaeed.com/tafsir-data/<path>"
# expect: 206 Partial Content, 1024 bytes
# and the hash matches the manifest:
curl -fsS "https://quran.abdulrahmanalsaeed.com/tafsir-data/<path>" \
  | sha256sum    # equals artifact.sha256 in manifest.json
```

Republishing the same version with the same data reuses the same hashed file;
a new dataset or edit set appears under a new name, so the old URL keeps
serving the bytes it always served.

The release was uploaded and registered with the `madar-admin-deploy` SSH key
(3 books, 0 failed). Registration must set public folders to `0755`; the CLI
runs under Hostinger's `077` umask, and the code now does that explicitly.

## Older app builds

The Quran edge function serves tafsir to builds that predate the local engine
(ids 14/15/169) from Madar's own published data (`MADAR_TAFSIR_ORIGIN`,
default `https://quran.abdulrahmanalsaeed.com`). Set `MADAR_TAFSIR_COMPAT=0`
to retire that adapter once the old installs are gone; the catalogue then
lists no tafsir and the route returns `404 tafsir_local_only`. Nothing in the
adapter calls an external tafsir provider.

## Concurrency and rollback

Publish/unpublish/rebuild take an exclusive `flock` in
`.madar-admin/tafsir/locks/publish.lock`; a second publisher is refused rather
than interleaving the manifest. Artifacts are content-addressed and never
overwritten, and a publish whose manifest write fails restores the previous
version row.

## Post-deploy checks

| Check | Expected |
|---|---|
| `GET /admin/?feed=tafsir-manifest` | 200 JSON, three books (or 404 before the first publish) |
| `GET /admin/?feed=tafsir&book=ar-ibn-kathir&ayah=2:255` | 200 JSON with text |
| `GET /admin/?feed=tafsir&book=missing&ayah=1:1` | 404 |
| `GET /admin/?feed=tafsir-search&book=ar-ibn-kathir&q=الرحمن` | 200 JSON |
| `GET /admin/tafsir-model.php` | 403/404 (`.htaccess` denies it) |
| `GET /admin/` signed out | login page |
| `GET /tafsir-data/…/tafsir.db.gz` | 200, `application/gzip`, ranges |
| `GET /tafsir-data/imports/…` | 404 |

The deploy workflow already checks that non-index PHP files answer 403; the new
files follow the same rule.

## Permissions

`public_html/tafsir-data/` needs to be writable by the PHP user (the dashboard
creates it with `0755`). The private folder is created `0700`. The published
files are `0644`. No `.env`, key or token is used by this feature; the
dashboard uses the existing session and role matrix.

## Rollback

- Content: publish the previous version again; the artifacts and manifest are
  rewritten, and devices update on their next check.
- Code: revert the merge commit; the data folder is left in place and the old
  app simply ignores it (the tafsir sheet then falls back to the old external
  call only if that build still contains it — the new build does not).

## Storage budget

| Item | Size |
|---|---|
| `tafsir-data` public artifacts | ~17.3 MiB compressed + 3 metadata files |
| `.madar-admin/tafsir/imports` | ~85 MiB raw + JSON |
| `.madar-admin/tafsir/builds` | ~85 MiB `read.db` copies |

If the host quota is tight, delete old `builds/<id>/<old version>/read.db`
after publishing a new version; the source in `imports/` is what rebuilds it.
