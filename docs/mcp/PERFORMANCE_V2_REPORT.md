# Performance V2 Report

Test: `hosting/tests/catalog_scale_test.php` (isolated file-backed SQLite; synthetic data; PHP 8.2).
No production database is used.

## Catalog

| Records | Overview P50/P95 | Search P50/P95 | Resolve P50/P95 | Peak |
|---:|---:|---:|---:|---:|
| 75,000 | 99.8 / 100.3 ms | 138.7 / 139.1 ms | 0.1 / 0.1 ms | 2 MB |
| 150,000 | 197.9 / 199.2 ms | 277.9 / 278.1 ms | 0.1 / 0.1 ms | 2 MB |
| 300,000 | 415.7 / 467.2 ms | 617.1 / 759.8 ms | 0.1 / 0.2 ms | 2 MB |

Search is type-scoped for the overlay (the production `catalog_search` accepts `contentType`). A null-type search over more than 100k package records uses the same SQL overlay path and does not merge the local stores into the same page; the response is a package-overlay page, documented in the code.

## Relationships

| Relationships | List P50/P95 | Graph depth 2 P50/P95 | Readiness P50/P95 | Peak |
|---:|---:|---:|---:|---:|
| 10,000 | 18.3 / 20.8 ms | 24.0 / 31.6 ms | 13.8 / 13.8 ms | 48 MB |
| 50,000 | 73.9 / 85.3 ms | 137.7 / 143.5 ms | 47.7 / 51.5 ms | 224 MB |
| 100,000 | 216.9 / 219.2 ms | 347.2 / 349.4 ms | 136.8 / 142.1 ms | 448 MB |

The graph path builds one adjacency index instead of scanning every edge per node. The 100k peak is close to a 512 MB PHP limit; the documented operational ceiling is 100k relationships per request, with list/graph pages returning bounded results (50 / 80 nodes).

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
