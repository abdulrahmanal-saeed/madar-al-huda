# Ramadan V2 conversion and import

The hosted owner dashboard enables Journeys by default. Set
MADAR_JOURNEYS_ADMIN=0 to hide it. The separate MCP grant is unchanged.
Use the Import tab to preview the converted JSON and save the same file
as private drafts. Conversion alone never changes the site.

The activity note includes the existing goal card fields or the complete
worksheet, including checks and answers, in each language. These are
read-only prompts. There are no submissions, scores or personal responses.
Source IDs and revision details stay in private draft metadata. The
existing release, withdrawal and access rules apply. No SEO or GEO page,
sitemap entry or structured data is generated.

## Original readiness review

Status: dry run only. Nothing was imported, written to a database, linked
or published. The package says `publishAllowed: false`, and so does
everything this tool produces.

## What it does

```
php hosting/tools/journeys-ramadan-v2.php dry-run <package-dir> \
  [--live=<checks.json>] [--report=<file>] [--definition=<file>] \
  [--package=<file>]
```

- Reads the four package files (`ramadan-sessions`, `ramadan-relationships`,
  `ramadan-content-catalog`, `ramadan-editorial-decisions`, as `.json` or
  `.txt`). A wrong schema, package id or `publishAllowed` stops it.
- Lists every content problem instead of fixing it: ids that disagree with
  their phase and day, sessions that are not private drafts, privacy that
  allows activity submission or worship tracking, links missing from a
  session's `relationIds`, links an editorial decision removed, catalog
  targets that are unused or missing, and lookups that are required.
- Builds the journey definition the engine would hold and checks it with
  the same parser and validator the server uses (`jrnParseDefinition`,
  `jrnValidateDefinition`).
- Reconciles the package with a live-checks file, when given one, and
  writes a readiness report of ids, counts and hashes. The report holds no
  session text.

- With `--package`, writes the same journey as a generic journey package
  (`madar-journey-package`, see [Add a journey](ADD_A_JOURNEY.md)) that the
  dashboard's Import view can preview. Writing the file stores nothing;
  importing it into drafts is the owner's step.

It has no import or commit command. Session words are carried as the
package holds them; nothing here writes or rewrites them.

## How the package maps onto the engine

| Package | Engine |
| --- | --- |
| `before`, day 1 to 60 | `ramadan-start`, 60 days before to 1 day before |
| `during`, day 1 to 30 | `ramadan-start`, day 0 to 29 |
| `ramadan_length_is_30` (day 30) | `condition: month-has-30-days` |
| `after`, day 1 to 7 | `eid-al-fitr`, day 0 to 6 |
| Session body and activity | `overview` block, then an optional `note` block |
| Each link, by `position` | An optional reference block `ref-NN` |
| `quran_verse` | `quran-range`; a single verse is written `s:a-a` |
| `article`, `fiqh_issue`, `hadith`, `hisn`, `academy_lesson`, `academy_activity` | The matching reference kind |
| `ramadan_session` | `journey-session`, a link inside this journey |
| `unresolvedLookups` | Not turned into blocks |

The plan is `conditional-calendar`, the category `season`, and the
publication state `draft`. The journey title is a working name for the
owner to change.

## Readiness on 2026-12-11

Live checks were read-only Madar MCP calls (`catalog_list_items`,
`catalog_resolve_ids`, `catalog_validate_references`, `hadith_list_books`,
`hadith_get_items`). Nothing was written.

| Check | Result |
| --- | --- |
| Package problems | None |
| Definition problems | None; 97 sessions in 3 phases |
| Sessions in the catalog by code | 97 of 97, all draft |
| Links | 346, to 167 distinct targets |
| Links an editorial decision removed | 12, none present |
| Targets found on the site | 167 of 167 |
| Published and scientifically approved | 124: 49 Quran references, 32 Academy lessons, 2 Academy activities, 27 fiqh issues, 14 hadith |
| Published, no scientific review status | 37: 30 articles, 7 Hisn entries |
| Draft session targets | 6, all links inside this journey |
| Hadith lookups | 13, all pending; none became a block |

The package listed the 27 fiqh issues as draft only. The live site shows
them published and approved. The owner decided the site wins, so the
report lists them under `packageFlagsOutOfDate` (27 targets, 37 links).

## Owner decisions (2026-12-11)

- **Eid follows Ramadan.** The after-Eid days open when Ramadan ends, on
  day 29 or 30 by the month length, with no confirmation step. The engine
  already works this way: `eid-al-fitr` is the day after the last day of
  Ramadan, and the date stays marked as expected until the learner confirms
  the length. A schedule test covers it.
- **The site wins over the package's flags.** The package files live in
  the owner's Drive and are not in this repo, so they are not edited here.
  The fix belongs in two files there:
  - `03 - V2 ramadan-content-catalog.json`: the 27 `fiqh_issue` targets,
    `existence` `confirmed_draft_record` and `publication`
    `draft_only_unverified_public`, to a published record.
  - `02 - V2 ramadan-relationships.json`: the 37 links to those targets,
    `resolutionStatus` and `publicationStatus` the same way.

### Hadith lookups

Sahih al-Bukhari and Sahih Muslim are both draft on the site, so no record
from them can show to learners yet. There is a second problem: the number
in a stable id such as `mh:sahih-al-bukhari-6306` is the source record's
id, not the printed hadith number. Matching a lookup by that id would
point at a different hadith. A match has to go through the printed number
and be confirmed by a person.

| Lookup | Session | Book | Printed number | Finding |
| --- | --- | --- | --- | --- |
| RAM-HLOOK-01 | RAM-BEF-06 | sahih-al-bukhari | 6306 | Stable id number is a record id |
| RAM-HLOOK-02 | RAM-BEF-32 | sahih-al-bukhari | 1969 | Stable id number is a record id |
| RAM-HLOOK-03 | RAM-BEF-49 | sahih-al-bukhari | 2017 | Stable id number is a record id |
| RAM-HLOOK-04 | RAM-BEF-50 | sahih-al-bukhari | 1503 | Stable id number is a record id |
| RAM-HLOOK-05 | RAM-DAY-01 | sahih-al-bukhari | 1899 | Stable id number is a record id |
| RAM-HLOOK-06 | RAM-DAY-02 | sahih-al-bukhari | 1901 | Stable id number is a record id |
| RAM-HLOOK-07 | RAM-DAY-20 | sahih-al-bukhari | 2017 | Stable id number is a record id |
| RAM-HLOOK-08 | RAM-DAY-21 | sahih-al-bukhari | 1901 | Stable id number is a record id |
| RAM-HLOOK-09 | RAM-DAY-27 | sahih-al-bukhari | 2017 | Stable id number is a record id |
| RAM-HLOOK-10 | RAM-DAY-28 | sahih-al-bukhari | 1503 | Stable id number is a record id |
| RAM-HLOOK-11 | RAM-AFT-01 | sahih-al-bukhari | 953 | Not checked (result size limit) |
| RAM-HLOOK-12 | RAM-AFT-01 | sahih-al-bukhari | 1991 | Not checked (result size limit) |
| RAM-HLOOK-13 | RAM-AFT-03 | sahih-muslim | 1164 | No record with that stable id |

All 13 are optional in the package, so the sessions work without them.

## Open gaps

- **Single verses:** 84 links point at one verse. They are written as a
  one-verse range because the app reads `quran-range` only; the catalog
  checks the single form as `quran_verse`.
- **Kinds the app does not show yet:** Hisn (12 links), Academy activity
  (6) and links to another session (7) show as "not available yet" until
  the journey screens can open them.
- **Inline or expandable:** the package marks 99 links inline and 247
  expandable. The engine has no such setting yet.
- **Scientific review:** 30 articles and 7 Hisn entries carry no review
  status.
- **Hadith lookups:** see above.

## Before anything is staged

1. The owner reviews this report and the generated definition.
2. The owner decides on the hadith lookups.
3. A staging import, as its own change, writes drafts to the journey tables
   for the review queue. It stays a draft until the owner approves each
   session, and publishing stays with the owner in the dashboard.
