# Journeys on the server

This covers the hosted admin side of the [Journey Engine](ENGINE.md):
where journey drafts are kept, how the owner reviews them, what MCP may
do, and how media is described. Nothing here publishes. Approval records
a decision on one exact draft revision and stops there; publishing stays a
separate, later step that this code does not offer.

The app is unchanged by this work. It still reads published Tafsir units
from the static `/tafsir-journey-data/units/<id>.json` files that
`tool/tafsir_journey/stage_release.py` stages, and there is still no public
PHP endpoint for journeys.

## Storage

The tables live in the same private admin SQLite database. The migration
only adds tables; it never alters or fills an existing one.

| Table | Holds |
| --- | --- |
| `journey_definition_heads` / `journey_definition_revisions` | Definition drafts for journeys other than the Tafsir Journey, one revision per change |
| `journey_session_heads` / `journey_session_revisions` | Session drafts for those journeys |
| `journey_reviews` | Append-only owner decisions: approved or changes requested, on one revision and its body hash |
| `journey_media` | Media manifest drafts: one row per media item |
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

## Review queue

The dashboard section "مراجعة الرحلات" is owner only, and appears only when
`MADAR_JOURNEYS_ADMIN=1` is set on the server.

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
- Media items are reviewed the same way.

## MCP

The 13 tools are named `journeys_*` and are offered only to the MCP keys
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

There is no tool to approve, publish, withdraw, import or delete. A saved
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

## Not in this change

Publishing, staging journey files for the app, importing the Ramadan V2
package (it has a [dry run](RAMADAN_V2_IMPORT.md) only), the Home section and journey screens, reminders and offline packages for
other journeys. No migration has been run on the live database.
