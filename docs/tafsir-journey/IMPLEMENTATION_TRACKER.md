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
| 3. Source extraction and import | Original revisions and checksums, pilot then first juz then remaining units, replay and rollback tests | Review |
| 4. Plans and progress | Local plans preserve progress across pause and plan changes | Preview |
| 5. Unit and Quran/Tafsir renderer | Bilingual original sources plus existing reader and tafsir integration | Partial |
| 6. Shared relationships | Typed references, source checks, ordered placements without recursive embeddings | Partial |
| 7. Web and admin | Protected preview, route and flag checks, editorial and import workflows | Preview |
| 8. Flutter and media | Accessible renderer, existing players, source eligibility, playback checks | Partial |
| 9. MCP, discovery, offline | Shared services, protected metadata and verified cache/withdrawal | Partial |
| 10. Release verification | Regression, security, deployment and rollback evidence, draft PR | Review |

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
## 4–9. Preview integration and boundaries

- **Plans and progress.** Four pace choices share the same 120 canonical
  units. The local preview saves plan, pause state and verse cursor. It has
  a progress model with unique completion and study-cycle history. The
  preview cannot record educational completion while the original lessons
  remain outside the learner's surface.
- **Reader.** The web/Android Flutter preview runs beneath the existing
  Quran navigation. It reads numbered ayat from the mounted Tanzil edition
  and opens the existing tafsir component for a selected ayah. It inherits
  language, appearance and text size. The existing recitation interface is
  accessible through the Quran reader.
- **Admin and MCP.** The owner workspace previews the uploaded original
  teaching and assessment text, validates the package, and records gated
  draft imports and rollbacks. The MCP work uses the same service, scoped
  key access, and shared relationship reads. Existing catalog source data
  and graph history were not modified.
- **Complete private corpus.** All 840 originals from 120 units were
  retrieved with revisions. The extractor reconciled both language
  sequences, all 120 placement manifests and 599 explicitly keyed questions.
  A full isolated preview reported 120 candidate creates, zero structural
  errors and zero conflicts, and made no writes to the draft store. The
  source warnings and unresolved counts remain in the report.
- **Relationships.** The live graph reports 960 outgoing and 219 incoming
  edges for the Journey unit type. The catalog resolved 90 distinct explicit
  package targets as published. Connector limits interrupted the comparison
  of all candidate tuples. Existing graph records were left in place and
  no duplicate imports were attempted.
- **Media.** The production manifest describes 12 audio episodes and four
  accompanying videos. The 24 MP3 and eight MP4 Drive objects match the
  manifest IDs and filenames. All ranges fit their specified units. The
  current manifest has zero published episodes and no recorded per-file
  checksums. Editorial clearance, rights confirmation, measured playback
  and an operational media release remain outstanding.

## Release scope and pending work

The learner flow is ready for protected editorial preview. Operational
publication, measured playback of approved Journey episodes, and human
approval remain pending. The private source reports track unresolved
identifiers, verification of source editions, scholarly and bilingual
review, and rights decisions. Both content gates remain false.

[Draft PR #272](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/272)
carries the implementation under review. See [PRIVATE_IMPORT.md](PRIVATE_IMPORT.md)
for the schema, flags, CLI and safe rollout sequence.
## Local verification

- Flutter 3.50.0 analyzer passed on the preview code. The release-mode
  Flutter Web preview and Android debug APK built locally with the explicit
  preview define.
- Playwright on the local web build opened the phased route, selected the
  30-day plan, displayed the four units, opened QTJ-001, and advanced from
  al-Fatihah 1:1 to 1:2. The remote library feed restricts loopback origins
  via CORS. Browser playback of the live tafsir sources was outside that
  local check.
- PHP coverage, import, MCP permissions, admin boot, local tafsir, catalog,
  catalog security, Academy import and agent, public web registry/catalog/
  sitemap and hadith Quran validation checks passed. The existing Apache
  fixture check passed against the committed LF files after the Windows
  CRLF checkout affected its whitespace assertion.
- Python extraction regression checks passed. Local pilot, first-juz and
  full-package preview evidence is supplied in the private export.

## Follow-up on the same draft PR

- The protected loopback adapter reads the existing blocked package and projects
  all 120 unit lessons and 599 explicitly keyed questions. Their original
  ayah locators and source text are retained. All 411 explicit related placements
  resolve to current published article, fiqh or Names of Allah texts in the
  optional first-party snapshot. The relationship is still a draft proposal.
- Unit-level Quran recitation uses the existing global audio session with
  source clips whose boundaries come from that recording's timing table.
  The in-page study questions use the Academy activity engine.
- The media/download projection requires a separately approved publication
  and item-level rights. Native downloads verify media length and SHA-256.
  The current package serves only for protected private preview. It has no
  downloadable unit or playable Journey media projection.
- The separate release stager prepares public paths from a previously
  approved release envelope. It refuses private staging and changes no
  source flags. No production operation was performed.

- Native downloads cover a unit, a juz or selected units and show the
  transfer size before confirmation. Group retries reuse approved files
  already stored on the device. Unit texts and individual media can be
  removed from the Journey screens. Group controls are hidden in the
  blocked preview and on the web.

## Stacked improvement PRs (December 2026)

These draft PRs build on
[#278](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/278)
(Journey design). PR #272 has since been merged. Both content gates stay
closed, and nothing in these PRs imports, approves or publishes content.

| PR | Scope | Status |
| --- | --- | --- |
| [#279](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/279) | Progress v2: day each unit was finished, no refill after today's units, catch-up capped at twice the daily target, pace, plan change re-anchoring, read/listen/explanation/question steps, saved answers, verse and juz counters, version 1 migration on the same key. Offline copies renew their 7-day window on a matching server check, and verified media is not hashed again | Draft, CI passed |
| [#280](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/280) | Daily session flow (step strip, next unit, "today's units are done"), whole-passage view and swipe between verses, opening words on unit cards, juz index with per-juz progress and the current juz open, flexible target chips, finished-journey card with restart, shared Madar card/loader/bar, progress ring that grows with text size, clearer load errors. Recitation uses the reciter chosen in the Mushaf, with no picker | Draft, CI passed on the first commit |
| [#281](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/281) | Shared journey definitions, progress for several journeys at once and shared pacing. Tafsir progress moves to the shared store (`journeys.v1`) and is still mirrored to `tafsir_journey.progress.v1`. See [Journey Engine](../journeys/ENGINE.md) | Draft |
| [#282](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/282) | Six schedule strategies, Ramadan and Eid dates with a learner correction, sessions that open at Maghrib, a conditional thirtieth day, shared block views, and optional overview, vocabulary and reflection sections on the unit page. See [Schedules](../journeys/SCHEDULES.md) | Draft |
| [#283](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/283) | Additive journey tables with export-first rollback, an owner-only review queue that approves one exact draft revision and publishes nothing, 13 read and draft MCP tools with no approve or publish tool, and a media manifest that always reads unpublished. See [Journeys on the server](../journeys/SERVER.md) | Draft |
| [#284](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/284) | Reads the owner's Ramadan V2 package, builds the 97-session journey definition with Ramadan and Eid dates, and reports what still stands before staging. It imports, writes and publishes nothing; the 13 hadith lookups stay pending. Eid opens on its own when Ramadan ends, and the live site wins over the package's fiqh flags. See [Ramadan V2 dry run](../journeys/RAMADAN_V2_IMPORT.md) | Draft |
| [#285](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/285) | A "Faith journeys" section on Home under the remembrance card, a journeys page and a page per journey, inside the Home branch so the five-item dock stays. It lists only journeys whose own screen is switched on, so the Ramadan draft never appears. Off in release builds until `MADAR_JOURNEYS_HOME=true`. See [Journey Engine](../journeys/ENGINE.md#home-and-journey-pages) | Draft |
| [#286](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/286) | One offline store for every journey with shared media, reuse of the Tafsir Journey's media, the size before any download, a storage list with remove, a privacy panel with "Remove my progress", and an optional journey reminder that is off by default, respects quiet hours and names no session. See [Journey Engine](../journeys/ENGINE.md#offline-reminders-and-privacy) | Draft |
| Test journey, safety tests and docs (this PR) | A third test journey added as data only, with no journey-specific code; safety tests in the app and on the server (MCP cannot approve, publish, import or delete; switches off by default; dashboard owner-only; only licensed published sessions go offline; no AI service); and an overview of the stack. See [Faith journeys](../journeys/README.md) | Draft |

Not yet done on the learner side: a surah index, a quick review of
previously missed questions, a Journey entry outside the Mushaf menu, and
on-device QA in Arabic and English. "Open in Mushaf" still uses `go`, as the
other verse links in the app do, which leaves the Journey screen.
