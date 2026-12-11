# Journey schedules, dates and content blocks

This builds on the [Journey Engine](ENGINE.md). Nothing here is reachable
from a screen yet: the journey pages on Home show progress only, and session
screens for calendar journeys come later. No
content is imported, approved or published, and no religious text is
written by the app.

## Six strategies

A plan names one strategy. `JourneySchedule.build` places every session and
gives each one a state: `done`, `due` (asked for today), `open` (available
but not asked for today), `upcoming`, `locked` (waits for a prerequisite)
or `skipped` (does not apply this year).

| Strategy | How sessions are given out |
| --- | --- |
| `sequential` | The next session only |
| `fixed-duration` | Today's share of a fixed plan, with the shared catch-up rule, plus one more open for reading ahead |
| `flexible` | The learner's chosen amount a day, plus one more open |
| `calendar-anchored` | Dated sessions in one Hijri year (`hijriYear` on the plan), or the nearest year whose sessions have not all passed |
| `recurring-annual` | Dated sessions, offered again each year. Last year's ticks do not count toward this year |
| `conditional-calendar` | Dated sessions where some apply only when a condition holds |

Calendar and self-paced plans cannot be mixed in one definition, and every
session of a calendar journey needs an `anchor`.

## Anchors

```json
{"event": "ramadan-start", "offsetDays": 4, "unlock": "eve"}
{"event": "ramadan-start", "offsetDays": 29, "unlock": "eve", "condition": "month-has-30-days"}
{"event": "eid-al-fitr", "offsetDays": 1}
```

- `event`: `ramadan-start`, `eid-al-fitr` (the day after the last day of
  Ramadan) or `dhul-hijjah-start`.
- `offsetDays`: up to 120 days before or after.
- `unlock`: `day-start` (default), `eve` (Maghrib the evening before, when
  the Hijri day begins) or `maghrib` (Maghrib on the day). Sunset comes from
  the learner's prayer place. Without a place, a sunset session opens at the
  start of its day, never earlier than it should.
- `condition`: `month-has-30-days`. A conditional session counts toward
  finishing only in a year where it applies.

## Dates

Dates start from the tabular civil Hijri calendar the app already uses, so
they are marked as expected. Moon sighting can move them, so the learner can:

- move the start of a month by one day either way, for one Hijri year only;
- confirm the month's length (29 or 30), which settles day 30 and Eid.

Corrections are stored on the device under `journeys.calendar.v1` as dates
only. A slot carries `dateExpected` while its date can still move and
`mayNotApply` while its condition waits on the month's length.

Dated sessions from earlier days stay open. They are listed by `catchUp` so
a screen can offer them gently; nothing counts them as missed or failed.

## Content blocks

`JourneyBlockView` shows one block by reusing the app's widgets:

| Reference kind | Shown with |
| --- | --- |
| `article` | The published article catalog, opening the article screen |
| `fiqh` | The published fiqh catalog, opening the issue screen |
| `hadith` | The hadith repository, opening the hadith reader |
| `names-of-allah` | The names list |
| `academy-lesson` | The Academy catalog, opening the lesson |
| `media` | The library audio player, for library recordings only |
| `quran-range` | `surah:from-to`, opening the Mushaf |
| `tafsir-journey-unit` | A link to the Tafsir Journey |

Blocks without a reference (`overview`, `detailed`, `reflection`, `note`,
`vocabulary`) show reviewed words that come with the session's content.
Any other kind, an unknown id or a record that is not published shows
"This part is not available yet", and never says what it would have held.

## Tafsir unit sections

A unit's lesson document may add, per language:

```json
"sections": {
  "overview": "…",
  "vocabulary": [{"term": "…", "meaning": "…", "verse": "1:2"}],
  "reflection": "…"
}
```

Each part is optional and shows only when present. The verse-by-verse
explanation stays as it is. The import tooling does not produce these
parts yet; that comes with the server work.
