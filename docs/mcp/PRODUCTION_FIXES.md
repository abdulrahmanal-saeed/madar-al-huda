# Production Fixes

## Root causes

### 1. Series episodes had two incompatible id forms

The catalog built `seerah_episode` ids as `<section>/<season>/<episode>`, while the existing hadith relationships store the stable form `<section>/<episode>`. That single mismatch caused every broken legacy relationship in the review.

**Fix:** episodes are indexed by `<section>/<episode>` (the form already used by the legacy links); the season is carried in `parentId`/`seasonId`. Three-part ids and declared section tokens (`seerah/...`, `companions/...`) resolve as aliases. A placeholder such as `seerah/s1/ep1` is still not a real record and remains `NOT_FOUND`.

### 2. Legacy `mh:<collection>-<number>` ids

`mh:nawawi-1` is a documented legacy form, not a stored stable id. Production uses `nawawi-40` as the book and `hadeethenc:*` for the hadiths.

**Fix:** a legacy reference is resolved through `hadith_entry_index` by book and number. It returns the real stable id if it is unique. If the book or number does not exist, `NOT_FOUND`; no record is invented. `QTJ-001` stays unresolved until a Tafsir Journey package is imported (the catalog supports package-owned types, but has no local journey content).

### 3. Academy media was not joined

`academy_media` (the served slot) and `academy_media_variants` (active verified file) were not read by `catalog.php`.

**Fix:** `catalogAcademyMediaIndex()` reads only `academy_media.status='ready'` and `academy_media_variants.is_active=1, status='ready'`; the catalog record now has per-language audio/video durations, subtitle readiness, active variants, media revision and a derived readiness state. Reading time is never derived from audio. Old flat fields keep compatibility.

### 4. Readiness denominator/numerator used one store

`knowledgeGraphImportReadiness` counted `relationship_records` only, excluding 649 legacy hadith and 5 academy rows.

**Fix:** readiness uses `relationshipAll()` (universal + legacy), with one count per relationship; it separates data production, import, scientific approval, publication readiness, actual publication coverage, content publication, topic mapping and runtime availability. Every ratio has numerator/denominator/calculation.

### 5. Catalog discovery missed file-backed prophet stories

**Fix:** `catalogProphetSource()` indexes `Prophet Stories` files and the published library metadata as `prophet_story` / `prophet_episode` records, with media availability and no invented durations.

### 6. Large overlays were materialised in PHP

At 300k package records the old search exhausted 1GB.

**Fix:** `catalogOverview` aggregates in SQL; package-owned search uses SQL pagination; package records resolve by exact id in one query. The scale test now covers 75k/150k/300k records and 10k/50k/100k relationships.

## Files changed

- `hosting/admin/catalog.php`
- `hosting/admin/catalog-agent.php`
- `hosting/admin/catalog-import.php`
- `hosting/admin/catalog-drive-import.php` (new)
- `hosting/admin/relationships-v2.php`
- `hosting/admin/graph-analysis.php`
- `hosting/admin/topics.php`
- `hosting/admin/catalog-admin.php`
- `hosting/admin/agent.php`, `governance.php`, `agent-limits.php` (small wiring)
- tests: `catalog_test.php`, `catalog_security_test.php`, `catalog_admin_test.php`, `catalog_drive_test.php`, `catalog_scale_test.php`
- CI: `mobile-ci.yml`, `hostinger-admin-deploy.yml`

## Not changed

No source text, no hadith/fiqh/academy content, no relationship state, no published row, no topic approval.

### 7. Drive package integrity and large imports

`catalogDriveReadPackage` now requires `import-manifest.json`, matches every manifest file by exact path or unique basename, blocks missing/unreadable/truncated/ambiguous files, verifies the real SHA-256 (bytes for JSON, extracted text/canonical JSON for Docs), enforces a total 8 MiB package cap including Docs, and refuses silent duplicate-name overwrites. Relationship imports are split into 200-row atomic chunks tracked in `relationship_import_chunks`; package hashes make retries idempotent, partial imports resume, and rollback covers only created drafts. Update proposals use `expectedRevision` and are no longer classified as duplicates.

### 8. Memory and actual verification

Relationship list/graph/readiness use indexed SQL and bounded pages instead of loading every relationship. `knowledge_graph_import_readiness` reports the stored runtime state separately from `knowledge_graph_runtime_verification`, which performs actual source/target resolution page by page.