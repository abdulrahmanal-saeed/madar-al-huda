# Faith journeys

Status: draft. No journey is published, nothing is imported, and every
switch below is off in release builds. This page is the overview; the
details live in the pages it links to.

The app runs several spiritual journeys (the Quran Tafsir Journey first,
Journey to Ramadan next) on one engine. A standard journey is a definition
written as data plus references to content that already exists and has been
reviewed. The engine places its sessions in time, keeps progress on the
device, shows it on Home and in `/journeys`, and can save it for offline use.
Nothing in the engine writes, explains or chooses religious content.

| Page | Covers |
| --- | --- |
| [Journey Engine](ENGINE.md) | Definition contract, progress storage and migration, Home and journey pages, offline files, reminder and privacy |
| [Schedules](SCHEDULES.md) | The six strategies, Ramadan and Eid dates, sessions at Maghrib, content blocks |
| [Journeys on the server](SERVER.md) | Draft storage, the owner's review queue, package imports with rollback, availability and release records, the 22 MCP tools, calendar editions, staging |
| [Add a journey](ADD_A_JOURNEY.md) | The package format and the steps from a file to a released journey |
| [Ramadan V2 dry run](RAMADAN_V2_IMPORT.md) | Reading the owner's Ramadan package and what stands before staging |

## The stack

Each draft PR builds on the one before it. None is merged.

| PR | Adds |
| --- | --- |
| [#279](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/279) | Tafsir Journey progress v2 |
| [#280](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/280) | Tafsir Journey screens |
| [#281](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/281) | Engine core: definitions, enrollments, pacing, the shared store |
| [#282](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/282) | Schedules, calendar dates and content blocks |
| [#283](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/283) | Server storage, review queue, MCP tools, media manifest |
| [#284](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/284) | Ramadan V2 dry run and the owner's decisions |
| [#285](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/285) | Home section and journey pages |
| [#286](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/286) | Offline files, reminder and privacy |
| This PR | A third test journey added as data only, the safety tests and this page |

## Switches

The owner shows or hides the journeys for users from the dashboard: app
settings («إعدادات التطبيق»), box «الرحلات الإيمانية», then publish the
library. Release builds (update channel, Play bundle and website) are built
with `MADAR_JOURNEYS_HOME` and `MADAR_TAFSIR_JOURNEY_RELEASE` on, so this
switch alone decides what users see. It is on in the first release.
Every other switch is off unless the owner turns it on.

| Switch | Where | Default | Turns on |
| --- | --- | --- | --- |
| `MADAR_JOURNEYS_HOME` | App dart-define | On in debug builds; set on in the release workflows | The Home section and `/journeys` pages. They still show nothing while no journey is listed |
| `MADAR_TAFSIR_JOURNEY_PREVIEW` | App dart-define | Off | The Tafsir Journey preview from the owner workspace. The Dev release workflow sets it only for a signed test APK that is not sent to the update channel (`tafsir_journey_preview` with `verify_only`) |
| `MADAR_TAFSIR_JOURNEY_RELEASE` | App dart-define | Off in code; set on in the release workflows | The Tafsir Journey's public release path. It shows only published, approved units; others read as under review |
| «الرحلات الإيمانية» | Dashboard, app settings (owner only) | Shown | Shows the Home section, the journeys pages, the Tafsir Journey's entry in the Mushaf menu and the journey reminder. Cleared and published, the app lists no journey. Read from `app.features.journeys` in the published library; a missing key shows them. Each save is audited as `journeys=on` or `journeys=off` |
| Journey reminder | Reminder settings, on the device | Off | One daily reminder on days a session is due. Offered only when a journey is listed |
| `MADAR_JOURNEYS_ADMIN` | Server environment | Off | The owner-only review queue in the dashboard |
| `MADAR_JOURNEYS_MCP_KEY_IDS` | Server environment | Empty | The `journeys_*` MCP tools, for the listed key ids only |

## Adding a journey

The third test journey,
[`apps/mobile/test/fixtures/third_journey.json`](../../apps/mobile/test/fixtures/third_journey.json),
is the worked example. It was added without a line of journey-specific code:
a different category, a sequential and a flexible plan, three phases, a
prerequisite chain, an optional session and placeholder references.
[`third_journey_test.dart`](../../apps/mobile/test/features/journeys/third_journey_test.dart)
shows it validating, scheduling, pacing, appearing in the list, counting
toward the reminder, being removed, and being refused for offline use while
it is a draft. The server reads the same file in
[`journeys_safety_test.php`](../../hosting/tests/journeys_safety_test.php).

1. Write the definition as JSON (see [the contract](ENGINE.md#definition-contract-version-1)).
   Each block points to existing content by kind, id and, where known, the
   revision it was reviewed against. A definition holds no religious text.
2. Check it with `journeys_validate_definition`, or `validate()` in the app,
   until it reports no issues. `journeys_validate_references` lists every
   reference that does not resolve; an unresolved one is reported, never
   replaced.
3. Save it with `journeys_preview_definition_draft` and then
   `journeys_save_definition_draft`, with the preview's token and the
   owner's explicit confirmation. It is stored as `draft` or `in-review`.
4. Import session drafts as a package (see [Add a journey](ADD_A_JOURNEY.md)):
   the dashboard's Import view or `journeys_preview_package_draft` and
   `journeys_save_package_draft`. Every import is a draft, has a history
   entry and can be rolled back. Then have the owner review each session
   and media row in the dashboard. `journeys_readiness_report` shows what
   is still open.
5. Releasing is the owner's step in the dashboard's Manage view, and only
   when every session is approved. A release record is not a deploy:
   `hosting/tools/journeys-stage.php` builds the files to ship, and
   shipping them stays a separate step.

A journey with rules of its own (like the Tafsir units or Ramadan's dates)
adds a small policy adapter beside its feature, as
`tafsir_journey_policy.dart` does, rather than changing the engine.

## Safety guarantees and their tests

| Guarantee | Tested in |
| --- | --- |
| A new journey needs data only, and reads the same in the app and on the server | `third_journey_test.dart`, `journeys_safety_test.php` |
| MCP can read, validate and save drafts only: no tool approves, publishes, withdraws, imports, deletes or commits, and none is destructive | `journeys_safety_test.php`, `journeys_test.php` |
| An MCP save needs the preview's token and `ownerConfirmed: true`; `false`, `"true"`, `1` or a forged token are refused | `journeys_safety_test.php` |
| A definition can be stored only as `draft` or `in-review`; `published` and `withdrawn` get no token | `journeys_safety_test.php`, `journeys_test.php` |
| Approving a revision publishes nothing, and a later draft makes it stale | `journeys_test.php` |
| The dashboard is off by default and owner-only; its one action records a review, and publish, import, delete, withdraw and edit actions are refused | `journeys_safety_test.php`, `journeys_test.php` |
| Every journey switch is off in a release build, and nothing is listed without the owner's flag | `journeys_safety_test.dart` |
| The reminder is off until the learner turns it on, and names no session | `journeys_safety_test.dart`, `reminder_plan_test.dart`, `third_journey_test.dart` |
| Only published, editor-approved, rights-cleared, offline-licensed sessions are saved on the device | `journeys_safety_test.dart`, `journey_offline_files_test.dart` |
| No AI service is used by the app or the journeys server code, so nothing explains or writes tafsir on the fly | `journeys_safety_test.dart`, `journeys_safety_test.php` |
| Journeys need no account and send no progress anywhere | `journeys_safety_test.dart` |
| The five-item dock stays | `journeys_screens_test.dart` |

These tests check the code paths; they do not replace the scholarly review
of each session, which stays with people.

## Still open

- Session screens for calendar journeys, and moving the Tafsir Journey's
  own download screen onto the shared offline store.
- The app still lists journeys from `journeyCatalogProvider` in code. It does
  not yet read the staged `catalog.json`, so a released journey still needs
  an app release to appear.
- Countdown, phase and current session on the Home journey cards, and a
  calendar view of the season.
- Nine of the seventeen block types have no renderer yet, and blocks have no
  inline or expandable display mode.
- A session finished while the app stays open removes that day's reminder
  only when the app is opened again.
- Staging the Ramadan V2 package: its 13 hadith lookups are still pending,
  and the package is not imported into drafts.
- On-device QA in Arabic and English.
- No migration has been run on the live database, and nothing is published.
