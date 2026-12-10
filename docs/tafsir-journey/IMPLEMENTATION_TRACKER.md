# Quran Tafsir Journey implementation tracker

## 1. Architecture audit and implementation plan

Baseline: origin/main at `0fc361d` from 2026-12-10. Recent changes include
[#270](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/270)
(first-run setup), [#269](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/269)
(the existing tafsir release pipeline), [#268](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/268)
(Academy synchronization, open at audit), and [#267](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/267)
(catalog and MCP production hardening).

| Surface | Existing implementation | Journey integration |
| --- | --- | --- |
| Quran | Verified Tanzil text and metadata pinned in Flutter's `mushaf_edition.dart`; recitation, reader settings and local cache in `features/quran`; web Tanzil adapter in `hosting/public-web` | Validate against existing Mushaf verse and quarter metadata; use existing reader and reciter selections |
| Tafsir | PHP `tafsir-*.php`, first-party manifest/ayah/search feeds and versioned rights-bearing SQLite releases; Flutter repository, reader and offline store; Supabase Quran edge function is a compatibility path | Read from existing releases for source switching and attribution; retain separate educational text |
| Host and storage | Hostinger PHP 8 + PDO SQLite, private database and sessions outside web root; static content and public web registry; Flutter web and Android | Use private SQLite for Journey drafts and same service for admin and MCP; defer any public adapter until publication exists |
| Academy and Ramadan | Academy draft importer and revisions, v3 feed, activity/quiz UI, guest/local progress and offline cache; current Ramadan client is `features/ramadan` and future sessions are package-owned catalog records | Reuse suitable Academy components and local key/value conventions. Resolve Ramadan session records through the catalog |
| Content relationships | `catalog.php`, `relationships-v2.php`, `catalog-import.php`, `catalog-agent.php`; Journey unit and media types already exist as package-owned catalog types | Resolve typed endpoints, batch reads, keep placement order independent of graph edges, and apply graph deduplication and publication rules |
| Navigation and localization | `app/app_router.dart`, Flutter AR/EN direction and theme, public web feature registry and sitemap, host admin section routing | Add one entry per supported surface behind a disabled flag. Keep private drafts out of discovery and sitemap |
| Deployment and CI | `mobile-ci.yml` checks PHP, Flutter and Android; main-only Hostinger admin and web deployment workflows | Validate locally and in a draft PR. No main merge or deployment under this brief |

The Home, Admin and repository entry points were checked read-only. The storage
layout is established by deployment code and documentation. A live database
dump was unnecessary and was not read. The attached checkout is isolated.

Primary design references are the [master plan](https://docs.google.com/document/d/1Sm5JiJykcj5DIjQ6UEt8P6lzIfYnWxTkaI2Llnf3baU/edit),
[unit boundary index](https://docs.google.com/document/d/16e8A62QnHjFACAAXS_ZjpqiCFdyaINMOjt7qVWfUgo8/edit),
[app integration requirements](https://docs.google.com/document/d/1eRBUk55CX9PDhJo-vkGE8RcJhoTaai2QPKqXi6G0tLc/edit),
[private import package](https://drive.google.com/drive/folders/1jhwSNb6CnW97yrLrEeAoumcj2PZKwspT),
and [Knowledge Graph project](https://drive.google.com/drive/folders/1CEYanvKwJVLP7xrHz6E9fbzY0pQyZgJx).

The ten staging documents parsed as JSON. They describe 120 units, 840
document references, four plans, 1,774 placements, 411 proposed edges, 497
source records and 120 editorial decision records. The frozen validation
report records 1,416 unresolved lookups, 368 resource lookups, 1,245 source
warnings, and zero human-approved or runtime-verified units.
`QTJ-staging-v0.1` is private staging with both import and publication
blocked. The private corpus and editorial records are excluded from Git.

## Milestones

| Milestone | Exit evidence | Status |
| --- | --- | --- |
| 1. Architecture and existing components | Main/PR audit, design references, private scope and dependency map | Review |
| 2. Data model and Quran coverage | Actual Mushaf metadata parity, immutable canonical keys, validated actual index | Review |
| 3. Source extraction and import | Original revisions and checksums, pilot then first juz then remaining units, replay and rollback tests | Pending |
| 4. Plans and progress | Local plans preserve durable progress across pause and plan changes | Pending |
| 5. Unit and Quran/Tafsir renderer | Bilingual original sources plus existing reader and tafsir integration | Pending |
| 6. Shared relationships | Typed references, source checks, ordered placements without recursive embeddings | Pending |
| 7. Web and admin | Protected preview, route and flag checks, editorial and import workflows | Pending |
| 8. Flutter and media | Accessible renderer, existing players, source eligibility, playback checks | Pending |
| 9. MCP, discovery, offline | Shared services, protected metadata and verified cache/withdrawal | Pending |
| 10. Release verification | Regression, security, deployment and rollback evidence, draft PR | Pending |

## Publication dependencies

Resolve exact runtime identifiers and editions from their owning systems and
keep optional unresolved references separate. Scholarly accuracy, English
consistency, source integrity and rights require review of the original
material and exact revision. Release eligibility follows those decisions.

## 2. Canonical coverage evidence

The 120 records in the actual private index match the consecutive pairs of
Tanzil hizb quarters in the application's bundled XML exactly. PHP regression
tests use the same metadata and exercise invalid numbering, a missing verse,
a repeated verse, changed boundaries, full Mushaf order, the four plans and
the first juz. The model builds ranges from the source's numbered ayat. It
stores neither Mushaf text nor a duplicate verse-count table.
## 3. Original sources and private importer

The pilot and first juz were tested with actual Drive sources. Each of the 28
files had its original document ID and revision. Across both languages the
verse markers equal the canonical 148 primary verses. The four original
manifests match their corresponding unit ranges and their assessment documents
contain explicit keys. The preview computed four creates, zero conflicts,
and zero structural errors, returned the original warning counts, and
issued no confirmation under the blocked import gate. The test database
contained zero draft heads afterward. Test fixtures independently exercise
trusted approval, stale revision, payload mismatch, idempotent retry,
interrupted transactions and non-destructive rollback.

A read-only production catalog batch found 90 distinct explicitly identified
targets as published (50 articles, 35 fiqh issues, five Names of Allah).
This verifies target visibility only. The Journey source records and edges
remain gated. Full comparison of the graph's newer proposal packages and
validation of scholarly references remain open.
