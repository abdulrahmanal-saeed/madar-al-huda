# Private package and deployment contract

## Source extraction

Export the ten staging files and the validation document as UTF-8 JSON. The
extractor accepts the basenames in `tool/tafsir_journey/extract.py`. Place
original Google Docs API representations under `docs/<documentId>.json` in
the private staging directory. Include the full body, tabs, document ID,
title and revision from the authenticated export. Keep the input and output
outside the checkout and web root.

```shell
python -m tool.tafsir_journey.extract <private-staging> <new-private-pilot> --through 1
python -m tool.tafsir_journey.extract <private-staging> <new-private-juz> --through 4
```

The extractor checks the 840-entry source index, preserves source revisions,
paragraph runs, links, inline styles, tables and locator text, and reports
non-text elements for review. It checks numbered verse markers for AR and EN
against each unit, reconciles each original placement manifest's primary
scope, and recognizes only explicit assessment keys. The package retains the
upstream and output digests. Run a new private extraction when the source
revision changes. The generated manifest retains both gates as false.

## Draft persistence and rollback

`hosting/admin/tafsir-journey-import.php` defines the additive SQLite migration
and private storage for import receipts, current draft heads and immutable
draft revisions. Each revision retains its source documents. Canonical verse
keys and ranges are resolved from Tanzil metadata and cannot be edited through
the importer. Confirmations reuse the graph's token service, binding the
actor namespace, payload and preview revisions. The same exact successful
request can be replayed within the token lifetime. A failed transaction
keeps the prior heads and leaves the token available to retry. Rollback
restores only the affected heads, refuses later revisions and retains history.
No public route or feed reads this storage.

`MADAR_TAFSIR_JOURNEY_ADMIN=1` enables the owner workspace. Only a separate,
explicitly import-eligible package with its exact manifest SHA-256 set by
the deployment owner in `MADAR_TAFSIR_JOURNEY_IMPORT_SHA256` can get a write
confirmation. A package whose own import gate is false cannot get one.
The dashboard preview reads the three output JSON files. A confirmed write,
when allowed, requires the exact same files and owner acknowledgment.

## Feature registration and rollout

- **ID and access** `tafsir_journey` is a restricted preview. The admin
  workspace is owner-only. The Flutter route requires the explicit
  `MADAR_TAFSIR_JOURNEY_PREVIEW` build define. Current staging drafts are private.
- **Languages and privacy** The preview supports AR/EN with inherited app
  direction. Draft documents are excluded from client builds and Git.
  Learning progress stores local device selections and cursors.
- **SEO/GEO** Preview is excluded from public adapters, hubs, indexing,
  structured data, and sitemap enumeration. No public canonical URL exists.
- **Attribution** Quran view uses the application's Tanzil edition. Source
  tafsir uses the existing first-party catalog and attribution.
- **Publication and withdrawal** The draft subsystem has no publication
  action. A future public projection must enforce review, rights, source
  revision and withdrawal before allowing access or caching.
- **Staged rollout** Review this branch and exercise it against an isolated
  SQLite database and Flutter web build. Retain default-disabled flags.
  Deploy through the existing Hostinger workflow only after owner approval
  and release review. A lost/incomplete preview can be disabled with the
  relevant flag. Restore drafts with the audited rollback action when
  necessary.

## First increment release notes

Added canonical Mushaf coverage checks, private source extraction and
checksummed draft previews, a gated owner import workspace, and an internal
Flutter plan and Quran/tafsir preview for web and Android. Project text,
religious review and rights remain in the private workflow.
## Operator tools

Use `php hosting/tools/tafsir-journey-preview.php <private-package>` for the
same structural preview on an empty in-memory SQLite database. The manifest
contract is in [import-manifest.schema.json](import-manifest.schema.json).

The storage script accepts an explicitly named existing private database.
Use the existing backup process before an operator migration or rollback.

```shell
php hosting/tools/tafsir-journey-storage.php migrate <private-database>
php hosting/tools/tafsir-journey-storage.php rollback <private-database> <manifest-sha256> --confirm
```

To turn on the optional authenticated MCP tools, the owner sets
`MADAR_TAFSIR_JOURNEY_MCP_KEY_IDS` to the numeric IDs of the dedicated
approved connector keys. The tools support coverage, paginated unit reads,
one original document per response, plans, shared relationship reads and
preview/commit with an approved package. Revoking or removing a key revokes
its access. Public connectors and the general public catalog do not receive
private Journey content. The draft importer and dashboard share the same
revision, gate and confirmation logic.
