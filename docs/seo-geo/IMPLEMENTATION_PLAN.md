# Implementation plan

Start with a shared engine and an explicit adapter registry. Each publisher declares stable identity, route, language, publication, source and discovery policies. Classify private and restricted modules without public routes. Metadata and indexing overrides must preserve editorial and licensing eligibility.

| PR | Scope | Review gate |
|---|---|---|
| 1 | Audit, route design, universal registry, access, localized metadata and fixtures | Contract and extension tests. No live routes. |
| 2 | Shared PHP templates, bilingual hubs, Apache staging, robots and split sitemap | Correct MIME, 404, canonicals, withdrawal and Flutter compatibility. |
| 3 | Quran, tafsir, recitations, adhkar, duas, Hisn and Names | Integrity, verified web rights, reviewed locales and source attribution. |
| 4 | Fiqh, hadith, articles, lessons and prayer-times pilot | Preserve publication safeguards. Stage canonicals and verify before legacy redirects. |
| 5 | Prophets, Seerah, companions and media | Real playable assets and per-asset permission. Video sitemap only for eligible watch pages. |
| 6 | Trust pages, source registry, correction process | Verify authorship, contact details, policy and cited editions. |
| 7 | SEO & GEO admin, registry, reporting, sitemap manager and settings | Existing roles, CSRF, audit, revision history and validation. |
| 8 | Publication automation, slug history, redirects, caching and IndexNow | Atomic state, bounded retries, deduplication and withdrawal. External services stay outside publish transactions. |
| 9 | Scale, accessibility, performance, Hostinger staging and rollout | Production authorization, full regression evidence and rollback rehearsal. |
| 10 | Search integrations and ASO | Record verified metrics or blockers. ASO follows stable web rollout and separate store approval. |

Split further where rights or rollout gates differ. Develop with synthetic fixtures while source and editorial inquiries proceed. Keep verified status in [Progress](PROGRESS.md).
