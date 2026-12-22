# Versioned curriculum and optional units (M4-01 · REQ-044)

Status: implemented locally and tested on an isolated database. Nothing is deployed, published or enabled. Publishing a curriculum version in production is a separate, owner-confirmed step through the preview described below.

## What the owner can do

In the Academy page, tab «شجرة المنهج» (the existing tab; there is no 13th tab), the owner can:

1. open one private **draft** of the curriculum (it starts from the published version, or from nothing);
2. add, change or remove an **optional unit**: a named group of new draft lessons (numbered 100 or higher) placed after a published lesson of the same subject, with optional prerequisite units;
3. **preview** the change: a diff against the live version, plus a server-side simulation of publish and withdraw that proves nothing an installed app reads changes;
4. **confirm** (single-use, 15 minutes, bound to the exact preview) and publish, or withdraw the published version later.

The twelve tabs, the ten subjects, import/extraction/Drive grants, immutable exam forms and the legacy plus v3 projections are untouched.

## Why optional units are separate

The required learning path is computed on the device from the published lessons (`apps/mobile/lib/features/academy/domain/academy_path.dart`). A lesson published into a track becomes required for every installed app. So an optional unit must never reach the legacy lesson feed. Design:

- unit lessons stay `draft` in `academy_items` (`published_revision IS NULL`); `academyPublish()` refuses a lesson that belongs to a draft or published unit (`academyAssertNotOptionalUnit`);
- a curriculum version stores units and, for each lesson, the immutable revision and hash it was pinned to;
- publishing writes only `academy_curriculum_versions` and the audit table. A **legacy fingerprint** (feed version, v3 outline, every v3 track page, published question ids) is computed before and after and the change is refused if it differs;
- the additive projection (`academyCurriculumLiveProjection`) has no public route, feed or sitemap entry. A reader that understands units is a later release. Until then installed apps ignore units, so opening or publishing a unit never closes a lesson or changes a result.

Flutter parity is **not claimed** for the simulation: it runs on the server with synthetic learners. The Dart test `academy_optional_unit_compat_test.dart` pins the two facts the design relies on (extra curriculum data beside the feed changes no step; a leaked lesson would reopen a track).

## Data model (schema v14)

| Table | Purpose |
|---|---|
| `academy_curriculum_versions` | `version` PK, `status` draft/published/archived, `units` JSON, `units_hash`, `base_hash` (hash of the core path it was written against), `revision` (optimistic concurrency), audit columns. One partial unique index each for one draft and one published. |
| `academy_curriculum_events` | append-only audit (update/delete triggers). |
| `academy_unit_keys` | a unit key is never reused for another level/subject. |
| `m4_preview_confirmations` | M4-PRE tokens (hash only), see below. |

Unit keys match `^[a-z0-9][a-z0-9-]{2,39}$`; lesson ids follow `ID_GRAMMAR.md` with number ≥ 100; at most 30 lessons per unit and 40 units per version.

## Compatibility map

| Link | Source | Key | Relation | Permission | API / feed | Flutter | Local storage |
|---|---|---|---|---|---|---|---|
| Core path | `academy_items` lessons with `published_revision` | `LEVEL-TRACK-NN` | track order, lesson order | owner publishes | `academy-feed.php` (v2), `academy-feed-v3.php` | `computeAcademyPath`, `academyPathLevelOrder/TrackOrder` | progress, cleared tracks (device only) |
| Optional units | `academy_curriculum_versions.units` | unit key + lesson id@revision:hash | `after` (published core lesson), `requires` (units, same subject, acyclic) | owner only (`ACTION_ROLES`) | none yet (projection only) | none (ignored by installed apps) | none |

Minimum compatible reader: every shipped Academy reader (they read lessons from the v2/v3 feeds only). Deletion states: draft → published → archived (withdrawn); a withdrawn version removes only the projection. Legacy links: relations, exams, quizzes and media stay keyed by lesson id and are not copied.

## M4-PRE: preview before anything reaches users

Shared contract: `hosting/admin/m4-preview.php`.

- the confirmation token is random (48 hex), stored only as a SHA-256 hash, single use, 900 seconds, tied to actor, domain, subject and action;
- it is bound server-side to a **fingerprint** of revision, assets, dependencies, live base, renderer, audience and schedule; any change invalidates it and the fingerprint is recomputed at execution;
- cancel revokes it with no other effect; drafts are saved separately from publishing;
- no preview link is created in batch 01 (nothing is public), so there is nothing to cache or index.

Coverage table of live-affecting actions: `m4PreviewCoverage()`. Batch 01 binds `academy_curriculum_publish` and `academy_curriculum_withdraw`; rows for batches 02–07 are `pending` and each later batch must bind its own actions to this contract.

## Tests

| Command | Covers |
|---|---|
| `php hosting/tests/academy_curriculum_test.php` | validation, concurrency, legacy publish guard, simulation, M4-PRE (no token, stale, reused, expired, wrong actor/action, cancelled), publish/withdraw, audit, migration on an old database |
| `php hosting/tests/academy_curriculum_admin_test.php` | owner-only actions, labels, page handlers, rendering, token flow through the page |
| `flutter test --no-pub test/features/academy/academy_optional_unit_compat_test.dart` | installed-reader invariance |

Needs `sqlite3.dll` on PATH for the other Flutter Academy tests when run on Windows.

## Rollback

Withdraw the published curriculum version (preview then confirm) or discard the draft; both leave every lesson, result, download and legacy projection unchanged. Code rollback: revert the M4-01 change; migration 14 only adds tables, so older code ignores them (drop them only on the isolated test database).

## Discovery registration (docs/seo-geo/FEATURE_TEMPLATE.md)

| Item | Decision |
|---|---|
| Access | **Private**: dashboard only, owner role. No public adapter, route, feed or sitemap. |
| SEO / GEO | Not classified; nothing indexable. |
| AR / EN | Dashboard Arabic; unit titles require Arabic and English. |
| Lifecycle | draft → preview → confirm → publish → withdraw; each step audited. |
| Evidence | tests above. |

## M4-R04: publication paths

Publishing, unpublishing, archiving and restoring a lesson, question or activity (and the review queue's Academy publication) now go through the same preview and single-use confirmation (`academy-lifecycle.php`). An optional unit still never enters the legacy lesson feed; a reader that understands units remains a newer app release.

## M4-R05: draft discard

`academyCurriculumDiscard` now needs the revision the window was looking at and refuses (nothing discarded) when it changed; discarding revokes every unused confirmation for that version. Version numbers are `AUTOINCREMENT` and are never reused, so a recreated draft is a new version and an old confirmation cannot publish it. The same holds for certificate templates (`academyCertificateDiscard`). Publication is also gated by the server-side action table in [M4_R05_FINAL_CORRECTIONS.md](../admin-platform/M4_R05_FINAL_CORRECTIONS.md).
