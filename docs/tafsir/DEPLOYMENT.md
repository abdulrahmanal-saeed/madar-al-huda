# Deployment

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

## Option 2 — publish the prebuilt tree

If the release was built locally with `python -m tool.tafsir build`, the
`public_html/tafsir-data` tree can be copied as-is (it includes the
`.htaccess` with the same rules the dashboard writes). Only the artifacts and
manifest are public; `private-import/` must never be copied to the web root.

```bash
# On a machine with the Hostinger SSH key (port 65002, same account as the
# deploy workflow):
scp -P 65002 -r build/tafsir-release/public_html/tafsir-data \
    <user>@<host>:~/domains/quran.abdulrahmanalsaeed.com/public_html/
```

Then verify:

```bash
curl -fsS https://quran.abdulrahmanalsaeed.com/tafsir-data/manifest.json | head
curl -fsSI https://quran.abdulrahmanalsaeed.com/tafsir-data/ar-ibn-kathir/1.0.0/tafsir.db.gz
# expect: 200, Content-Type: application/gzip, no Content-Encoding,
#         Accept-Ranges: bytes, long Cache-Control
curl -fsS -r 0-1023 -o /tmp/head.bin \
    https://quran.abdulrahmanalsaeed.com/tafsir-data/ar-ibn-kathir/1.0.0/tafsir.db.gz
# expect: 206 Partial Content, 1024 bytes
sha256sum build/tafsir-release/public_html/tafsir-data/*/*/*.db.gz
```

**This environment had no SSH key or owner credentials**, so no upload was
performed and no URL above is claimed to be live. The local tree is verified
(`python -m tool.tafsir verify`) and ready for either option.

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
