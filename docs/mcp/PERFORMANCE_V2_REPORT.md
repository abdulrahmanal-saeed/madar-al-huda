# Performance V2 Report

Test: `hosting/tests/catalog_scale_test.php` (isolated file-backed SQLite; synthetic data; PHP 8.2).
No production database is used.

## Catalog

| Records | Overview P50/P95 | Search P50/P95 | Resolve P50/P95 | Peak |
|---:|---:|---:|---:|---:|
| 75,000 | 412.4 / 449.3 ms | 558.5 / 806.7 ms | 0.1 / 0.2 ms | 2 MB |
| 150,000 | 619.9 / 745.0 ms | 819.1 / 859.8 ms | 0.2 / 0.2 ms | 2 MB |
| 300,000 | 1084.0 / 1281.9 ms | 1950.4 / 2236.2 ms | 0.2 / 0.2 ms | 2 MB |

Search is type-scoped for the overlay (the production `catalog_search` accepts `contentType`). A null-type search over more than 100k package records uses the same SQL overlay path and does not merge the local stores into the same page; the response is a package-overlay page, documented in the code.

## Relationships

| Relationships | List P50/P95 | Graph depth 2 P50/P95 | Readiness P50/P95 | Peak |
|---:|---:|---:|---:|---:|
| 10,000 | 16.7 / 17.5 ms | 3.8 / 9.8 ms | 54.5 / 95.4 ms | 40 MB |
| 50,000 | 13.1 / 13.4 ms | 0.7 / 1.2 ms | 39.8 / 70.9 ms | 188 MB |
| 100,000 | 33.5 / 49.8 ms | 1.3 / 1.4 ms | 206.6 / 264.3 ms | 378 MB |

List and graph reads now use indexed SQL per page/node instead of loading all relationships. Readiness uses SQL aggregates for the universal table plus the small legacy adapters. The 100k peak is 378 MB, leaving headroom under a 512 MB PHP limit; list/graph responses remain bounded (50 / 80 nodes).

## Previous test

The earlier 3,000-record/2,000-relationship test is no longer the evidence for production capacity. It is kept as a fast smoke test.

## Hostinger compatibility

- SQLite WAL + `BEGIN IMMEDIATE` + busy timeout are unchanged.
- The overview/search/readiness paths do not load full content bodies.
- Response-size guard remains 256 KiB; large reports must be paged.
- Coverage reports that need per-record relationship buckets still materialise the catalog records; at 300k package-only datasets use `catalog_overview` and `knowledge_graph_import_readiness` for the fast aggregate path. The local 71k production catalog is within the measured 75k range.

## Reproduce

```bash
php hosting/tests/catalog_scale_test.php catalog
php hosting/tests/catalog_scale_test.php relationships
```
