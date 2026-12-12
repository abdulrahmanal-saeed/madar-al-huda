# Journeys on the server

## Owner review queue

The Arabic dashboard under Review now supports selecting session drafts,
examining the Arabic and English documents, and approving a subset. Only
the owner can submit decisions. A separate action approves the selected
sessions, releases the complete journey and enables its Home card in one
transaction. Stale selections, unresolved references, incomplete reviews
and unapproved media prevent that release. The built-in Tafsir Journey
retains its own release process. Withdraw a release under Manage.

Decisions remain private. This page adds no public URL, SEO or GEO entry,
schema markup or sitemap item. Existing public feeds carry the released
documents, excluding private notes, Drive IDs and reviewer metadata.
The owner can approve an existing relationship whose source or target
is still unpublished. A combined decision publishes the eligible rows
and leaves these other approvals private until another explicit publish.
Missing endpoints, revision changes and evidence blockers still prevent
the decision. The Ramadan catalog reads the same approved release as
the learner feed. Private review notes and source IDs stay out of it.

The owner queue also supports eligible relationships, fiqh issues,
Academy lessons with their components and tafsir versions. Hadith notes
use editorial approval only. Whole-library changes and publication
requests retain their own review flows.

This covers the hosted admin side of the [Journey Engine](ENGINE.md):
where journey drafts are kept, how packages are imported, how the owner
reviews, configures and releases journeys, what MCP may do, and how media
is described. Nothing here deploys or publishes by itself. Approval records
a decision on one exact draft revision; a release records the owner's
choice of exactly which approved revisions go out; the public files are
built from that release by a separate command the owner runs.

There is still no public PHP endpoint for journeys. The Tafsir Journey keeps
its own static `/tafsir-journey-data/units/<id>.json` files, staged by
`tool/tafsir_journey/stage_release.py`. Other journeys are staged by
`hosting/tools/journeys-stage.php` (see [Staging](#staging)).

## Storage

The tables live in the same private admin SQLite database. The migration
only adds tables; it never alters or fills an existing one.

| Table | Holds |
| --- | --- |
| `journey_definition_heads` / `journey_definition_revisions` | Definition drafts for journeys other than the Tafsir Journey, one revision per change |
| `journey_session_heads` / `journey_session_revisions` | Session drafts for those journeys |
| `journey_reviews` | Append-only owner decisions: approved or changes requested, on one revision and its body hash |
| `journey_media` | Media manifest drafts: one row per media item |
| `journey_imports` | One row per package import: its digest, counts and rollback state |
| `journey_settings` | How a journey is offered once released: on or off, Home, order, offline, cover |
| `journey_releases` | Append-only owner releases and withdrawals, each with an exact snapshot |
| `journey_events` | Append-only history of imports, rollbacks, settings, edits and releases (ids and counts only) |
| `journey_schema` | The schema version that was applied |

The Tafsir Journey is read through an adapter. Its definition (four plans,
30 juz phases, 120 sessions, one `tafsir-journey-unit` block each) is built
in as revision 0, and its session drafts are read from the existing
`qtj_unit_heads` and `qtj_unit_revisions` tables. Those tables are never
written here. The id `quran-tafsir` is reserved, so a saved definition can
never replace it.

### Commands

Run these on a copy of the database first.

```sh
php hosting/tools/journeys-storage.php status   <private-sqlite-file>
php hosting/tools/journeys-storage.php migrate  <private-sqlite-file>
php hosting/tools/journeys-storage.php rollback <private-sqlite-file> --confirm --export=<new-json-file>
```

`migrate` can run more than once. `rollback` drops only the journey tables,
in one transaction. It refuses while those tables hold drafts or decisions,
unless `--export` writes them to a new file first (readable by the owner
only). Tafsir Journey tables and every other table are left as they were.

## Packages

A journey package is one JSON file with the definition and the session
drafts. [Adding a journey](ADD_A_JOURNEY.md) shows the format.

- **Preview** reads the file as untrusted data, checks every field, and
  shows what would be created, updated, left unchanged or held by a
  conflict, drafts that are no longer in the definition (they are kept,
  never deleted), and how every reference resolves. It saves nothing.
- **Commit** needs the preview's token and the owner's confirmation. It
  writes the definition and the drafts in one transaction. The token is
  bound to the drafts as they stood at preview, so a draft saved in between
  makes it invalid. Running the same commit again returns the first
  result; importing the same file again finds nothing to save.
- **Conflicts.** A package can name the revision it was prepared from
  (`baseDefinitionRevision`, and `baseRevision` per session). When that is
  not the current revision, the item is held as a conflict and nothing can
  be saved until a new package is prepared.
- **Rollback** restores the definition and every draft the import wrote to
  their previous revisions. It is refused as a whole when a newer draft was
  saved on top. The import's revisions stay in history, and a rolled-back
  file cannot be imported again as is.
- A package must say `publishAllowed: false`, and its definition must be
  `draft` or `in-review`. Importing never approves, releases or publishes.

The Ramadan V2 dry run can write its content as a package
(`--package=<file>`). See [Ramadan V2](RAMADAN_V2_IMPORT.md).

## Dashboard

The dashboard section "مراجعة الرحلات" is owner only, and appears only when
`MADAR_JOURNEYS_ADMIN=1` is set on the server. It has three views.

### Manage and release

- **Release.** Offered only when the readiness report has nothing open:
  every session approved, every reference resolving, every media row
  approved with rights cleared. The owner ticks a confirmation, and an
  exact snapshot of the approved revisions is recorded. A release can be
  withdrawn.
- **Availability.** On or off, shown in «الرحلات الإيمانية» on Home, its
  order there, whether it can be downloaded, and a cover under
  `/journey-media/<id>/`. These take effect only for a released journey.
- **Details.** The journey's own titles, description, category and icon.
  Session text is never edited here.
- **Order.** Move a session up or down in its phase. Prerequisites are
  checked again. For calendar journeys the date decides, so the order is
  for display.
- **Definition history.** Every revision, and a way to bring an earlier one
  back as a new revision.
- **History.** Imports, rollbacks, setting changes, edits and releases.

Every change here makes a new definition revision on top of the one that
was opened; if someone saved in between, it is refused.

### Import

Upload a package, read the preview, then upload the same file again with
the confirmation ticked. The import history lists every import with a
rollback button.

### Review

- Pick a journey, then filter sessions by state: no draft, waiting for
  review, changes requested, changed after approval, approved. Twenty a
  page.
- Each session shows its draft documents as escaped plain text. There is no
  text editor: corrections are made in the source document and imported
  again.
- The owner ticks "راجعتُ هذه النسخة" and approves or asks for changes
  (asking for changes needs a note). The form carries the revision and body
  hash that were shown. If the draft changed after the page opened, the
  decision is refused.
- A new draft after an approval moves the session to "changed after
  approval", so an old approval never covers new text.
- Approving a replacement in batches keeps the previously approved release
  available until the owner publishes the replacement. A request for changes
  still withholds the entire journey. Approval of different text cannot
  reinstate a withheld version. Withdrawal always removes the release.
- Media items are reviewed the same way.

## MCP

The 22 tools are named `journeys_*` and are offered only to the MCP keys
listed in `MADAR_JOURNEYS_MCP_KEY_IDS` (comma-separated key ids). Any other
key gets `PERMISSION_DENIED`.

| Tool | Does |
| --- | --- |
| `journeys_list` | Lists the Tafsir Journey and saved definition drafts |
| `journeys_get_definition` | Reads a definition draft and its revision |
| `journeys_validate_definition` | Checks a definition against the app's contract; saves nothing |
| `journeys_preview_definition_draft` | Previews a save and returns a confirmation token |
| `journeys_save_definition_draft` | Saves the previewed definition as a private draft; needs the token and the owner's confirmation |
| `journeys_list_sessions` | Sessions with draft revision and review state |
| `journeys_get_session` | One session draft, marked as untrusted source text |
| `journeys_review_queue` | What waits for the owner; read only |
| `journeys_readiness_report` | Definition issues, review counts, references and media |
| `journeys_validate_references` | Resolves block references against the catalog |
| `journeys_get_media_manifest` | The media manifest, always `unpublished` |
| `journeys_preview_media_draft` | Previews media rows and returns a confirmation token |
| `journeys_save_media_draft` | Saves the previewed media rows as drafts; needs the token and the owner's confirmation |
| `journeys_validate_package` | Checks a journey package; saves nothing |
| `journeys_preview_package_draft` | Previews importing a package as drafts and returns a confirmation token |
| `journeys_save_package_draft` | Saves the previewed package as drafts in one transaction; needs the token and the owner's confirmation |
| `journeys_package_history` | Past imports with counts and rollback state |
| `journeys_missing_references` | References that do not resolve to a published record |
| `journeys_search_references` | Searches the catalog for records to reference |
| `journeys_media_availability` | Media by review and rights state |
| `journeys_preview_calendar_edition` | The civil date of every session of a calendar journey in a Hijri year, with optional corrections |
| `journeys_availability` | Settings, the release in force and readiness; read only |

There is no tool to approve, release, publish, withdraw, roll back, change
availability or delete. Those are the owner's steps in the dashboard. A saved
definition must stay in `draft` or `in-review`. Definitions hold references
only, never religious text.

## Media manifest

Each media row names its session, title, language, URL, size, SHA-256 and
rights. The URL must be `https://quran.abdulrahmanalsaeed.com`, under
`/tafsir-journey-media/` for the Tafsir Journey or `/journey-media/<id>/`
for other journeys, with `.mp3` for audio and `.mp4` for video. Rights are
`cleared` or `pending`, and offline use has its own licence flag. The
readiness report counts a journey as ready only when every row's rights
are cleared and every row is approved. Every item in the
manifest reads `publicationStatus: unpublished`, with editorial `approved`
only once the owner approved that exact row.

## Calendar editions

`jrnCalendarEdition` (and the MCP tool) gives the civil date each session
falls on in a Hijri year, from the same tabular calendar the app uses
(checked against the app's code for 1440 to 1460 AH), with the app's
corrections: shift the month start by one day, or confirm 29 or 30 days.
It marks sessions that apply only in a 30-day month, sessions whose date
waits on the month length, and sessions on the day of Eid. Real dates
follow the moon sighting, and each learner can confirm them in the app.

## Staging

```sh
php hosting/tools/journeys-stage.php <private-sqlite-file> <new-output-folder>
```

It writes `catalog.json`, and per journey `definition.json` and
`sessions/<id>.json`, for journeys that are released and switched on. Each
session file is the exact released revision, and only while its approval
still stands; anything else is held back and listed. Source ids stay
private. It uploads nothing: serving the folder under `/journey-data/` is a
deploy step the owner runs. It has not been run against the live database.

## App feeds

`/admin/?feed=journeys` lists the journeys that are released and switched
on, each with its exact released definition and how the owner wants it
shown on Home. `/admin/?feed=journey-session&journey=<id>&session=<id>`
gives one session's released words. A journey is left out of both whole if
any of its sessions is not approved at its released revision, so the app
never sees unpublished text. Source ids stay private. Both answer GET and
HEAD only, carry an ETag, and answer 503 rather than a half list when the
store cannot be read. The app reads them only while the owner's
«الرحلات الإيمانية» switch is on, so a standard journey needs no app
release; a journey with a screen of its own, like the Tafsir Journey,
still ships in the app.

## Not in this change

Running any migration, import, release or staging on the live database;
deploying `/journey-data/`; importing the Ramadan V2 package into drafts.
