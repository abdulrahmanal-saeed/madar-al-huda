# Performance Report

Test: `hosting/tests/catalog_performance_test.php` (synthetic, in-memory SQLite, PHP 8.2.12, Windows development machine).

Dataset: **3,000 catalog records** (package-owned `ramadan_session` metadata), **2,000 relationships**, 114 Quran surahs added by the catalog, no hadith/fiqh/academy store (so the legacy adapters were empty).

Measured (single run, milliseconds):

| Operation | Measured | Ceiling asserted |
|---|---:|---:|
| `catalogRecords` (build + cache) | 36.5 | 5,000 |
| `catalogSearch` | 29.8 | 2,000 |
| `catalogResolveMany(50)` | 62.8 | 1,500 |
| `relationshipList(50)` | 21.9 | 2,000 |
| `relationshipGraph(depth 2, max 80 nodes)` | 28.0 | 2,000 |
| relationship preview (200) | 333.5 | 5,000 |
| relationship commit (200, atomic) | 620.3 | 10,000 |
| **total** | **1,132.8** | — |

After the first optimization pass: per-request catalog caching and one graph load per validation batch (the first draft was 67 s because every item re-read the whole graph).

## Measured limits

- Relationship batch: 200 (contract), preview/commit remain sub-second at 200 on this dataset.
- Catalog list: 50/page; batch: 50 ids.
- Graph: depth 4, 200 nodes, 400 edges.
- Response: 256 KiB guard; larger answers are refused with a smaller-request message.
- Request: 256 KiB default; 4 MiB + envelope when the owner allows a large key.

## Not measured here

- MySQL/PostgreSQL, because the dashboard and MCP use SQLite.
- Concurrent writers on the shared host; the engine uses the existing WAL + `BEGIN IMMEDIATE` + 10 s busy timeout. A 200-row import transaction is short; the test shows the work itself is well under a second.
- Real hadith/academy legacy adapters at full size: the adapter queries are indexed by `kind`/`source`; `catalog_test.php` exercises them on a small synthetic store. A production audit should record timings with `mcp-v2-audit.php`.

## Reproduce

```bash
php hosting/tests/catalog_performance_test.php
```

The test does not touch the real database and publishes nothing.
