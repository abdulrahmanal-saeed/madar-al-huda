# Journey Engine

Status: draft, app side only. Nothing here is published or enabled for
learners. The Tafsir Journey stays behind `MADAR_TAFSIR_JOURNEY_PREVIEW` and
`MADAR_TAFSIR_JOURNEY_RELEASE`.

The engine lets the app run more than one spiritual journey (Quran Tafsir
Journey first, Journey to Ramadan next) on one set of models instead of a
separate architecture per journey. A standard new journey is a definition
plus content references; only a genuinely new kind of content needs a new
renderer.

## What is in the app today

| Part | File | Notes |
| --- | --- | --- |
| Definition | `lib/features/journeys/domain/journey_definition.dart` | Journey, phases, sessions, content blocks, content references, plans, publication state. JSON in and out, `validate()` for structural problems |
| Progress | `lib/features/journeys/domain/journey_enrollment.dart` | One enrollment per journey: plan, start, pause, archive, per-session completion, steps, answers and position, past runs |
| Pacing | `lib/features/journeys/domain/journey_pacing.dart` | Daily amount, catch-up (at most twice the daily amount), pace, estimated finish, re-anchoring when the plan changes. Used by the Tafsir Journey |
| Store | `lib/features/journeys/data/journeys_store.dart` | Key `journeys.v1`, one document for every journey |
| Tafsir adapter | `lib/features/tafsir_journey/domain/tafsir_journey_policy.dart` | The Tafsir definition (30 juz phases, 120 units, four plans) and the mapping between the Tafsir model and an enrollment |
| Calendar | `lib/features/journeys/domain/journey_calendar.dart` | Hijri month dates from the civil calendar, the learner's one-day correction and confirmed month length, per Hijri year. See [Schedules](SCHEDULES.md) |
| Schedule | `lib/features/journeys/domain/journey_schedule.dart` | Places every session in time for all six strategies: due, open, upcoming, locked or skipped |
| Block view | `lib/features/journeys/presentation/journey_blocks.dart` | Shows a session block with the app's own article, fiqh, hadith, names, Academy, audio and Mushaf widgets. Anything else shows as unavailable |

## Home and journey pages

| Part | File | Notes |
| --- | --- | --- |
| Catalog | `lib/features/journeys/application/journeys_catalog.dart` | `journeyCatalogProvider` lists the journeys available in this build. A journey is listed only when its own screen is switched on; the Tafsir Journey needs `MADAR_TAFSIR_JOURNEY_PREVIEW` or `MADAR_TAFSIR_JOURNEY_RELEASE`. Nothing unpublished, such as the Ramadan V2 draft, is listed. Progress is read from the device on each build: the Tafsir Journey through `loadTafsirProgress`, others from `journeys.v1` |
| Screens | `lib/features/journeys/presentation/journeys_screens.dart` | `JourneysHomeSection` (Home, under the remembrance card, at most two journeys and "See all"), `JourneysScreen` (`/journeys`) and `JourneyScreen` (`/journeys/:id`): state, sessions done out of the required ones, stages and sessions, and a button into the journey's own screen |
| Switch | `MADAR_JOURNEYS_HOME` | On in debug builds, off in release builds unless the dart-define is set. The section also hides itself when no journey is listed |

The routes sit in the Home branch, like the prayer pages, so the five-item
dock stays and no tab is added. The pages show titles, descriptions and
counts only; they never show session text.

## Definition contract (version 1)

```json
{
  "id": "synthetic-test-journey",
  "version": 1,
  "title": {"ar": "…", "en": "…"},
  "description": {"ar": "…", "en": "…"},
  "category": "quran | season | worship | learning | character",
  "icon": "flag",
  "publication": "draft | in-review | published | withdrawn",
  "plans": [
    {"id": "TEST-7-DAY", "strategy": "fixed-duration", "perDay": 1},
    {"id": "TEST-SELF", "strategy": "flexible"}
  ],
  "phases": [
    {
      "id": "phase-a",
      "title": {"ar": "…", "en": "…"},
      "sessions": [
        {
          "id": "TEST-01",
          "title": {"ar": "…", "en": "…"},
          "minutes": 10,
          "optional": false,
          "prerequisites": [],
          "blocks": [
            {
              "id": "read",
              "type": "article",
              "required": true,
              "ref": {"kind": "article", "id": "TEST-ARTICLE-1", "revision": "r1"}
            }
          ]
        }
      ]
    }
  ]
}
```

- Ids match `^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$` and never change once
  published. Progress is keyed by session id.
- A definition carries no religious text. Blocks point to existing records
  by kind and canonical id: `quran-range`, `tafsir`, `recitation`, `hadith`,
  `fiqh`, `adhkar`, `hisn`, `dua`, `names-of-allah`, `article`, `story`,
  `seerah`, `companion-story`, `academy-lesson`, `academy-activity`,
  `academy-assessment`, `journey-session`, `tafsir-journey-unit`, `media`.
  Another kind is kept and reported by `validate()`, never guessed at.
- Strategies: `sequential`, `fixed-duration`, `flexible`,
  `calendar-anchored`, `recurring-annual`, `conditional-calendar`. The three
  calendar strategies are named in the contract; their date rules (Ramadan
  start, a thirtieth day, Eid) come with the schedules PR.
- A malformed definition is refused as a whole. `validate()` lists
  structural problems: missing Arabic or English title, duplicate ids,
  a prerequisite that is not earlier, a fixed plan without `perDay`, an
  unknown reference kind, no required session.
- `publication` is read only. The engine never moves a definition between
  states, and checking that each reference resolves to approved content is a
  separate readiness step.

`test/fixtures/synthetic_journey.json` is a complete example. It is test data
only, has no religious text and is never shipped.

## Progress storage and migration

`journeys.v1` holds `{"version": 1, "journeys": {"<journeyId>": {…}}}`.
Saving one journey leaves the others as stored, including entries a newer
app version wrote that this version cannot read. Progress stays on the
device; nothing is sent anywhere and no sign-in is needed. Only study steps
and right/wrong answers are kept, never reflections or worship details.

Tafsir Journey migration:

1. On open, if `journeys.v1` has no `quran-tafsir` entry, progress is read
   from `tafsir_journey.progress.v1` (version 1 or 2) exactly as before.
2. Every save writes the `quran-tafsir` enrollment and, unchanged, the
   original `tafsir_journey.progress.v1` document.
3. The enrollment records a digest of the original document it was saved
   with. If the original key later differs (an older app version saved
   progress), it is read from there again, so progress made after a
   downgrade is not lost.

Rollback: an older app reads `tafsir_journey.progress.v1`, which is always
current, and ignores `journeys.v1`. The mirror can be dropped in a later
release once no supported version needs it.

## Adding a future journey

1. Write the definition as data (see the contract), pointing only to
   existing, reviewed content.
2. Run `validate()` and the readiness check (coming with the admin and MCP
   work) until both are clean.
3. Leave it as `draft` or `in-review`. Publishing stays with the owner in the
   dashboard; MCP tools and imports cannot publish.

A journey with its own rules (like the Tafsir units or Ramadan's dates) adds
a small policy adapter next to its feature, as `tafsir_journey_policy.dart`
does, instead of putting those rules in the engine.

## Not in this PR

Reminders and offline packages for other journeys, and session screens for
calendar journeys. Each comes in its own draft PR. The Home section and the
journey pages are described above. The
Ramadan V2 package has a dry run only, described in
[Ramadan V2 dry run](RAMADAN_V2_IMPORT.md). Server storage, the owner's review queue and the MCP
tools are described in [Journeys on the server](SERVER.md).
