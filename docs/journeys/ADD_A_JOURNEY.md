# Adding a journey

A new journey needs no app release. It is a definition (its structure) and
session drafts (its words), carried in one package file, imported as
private drafts, reviewed by the owner, released, and staged. This page
walks through it. The engine and its contract are in [ENGINE.md](ENGINE.md),
the server side in [SERVER.md](SERVER.md), dates in [SCHEDULES.md](SCHEDULES.md).

## 1. Write the package

```json
{
  "schemaVersion": 1,
  "kind": "madar-journey-package",
  "packageId": "my-journey-2027-01",
  "journeyId": "my-journey",
  "publishAllowed": false,
  "definition": {
    "id": "my-journey",
    "version": 1,
    "title": {"ar": "…", "en": "…"},
    "description": {"ar": "…", "en": "…"},
    "category": "learning",
    "icon": "explore",
    "publication": "draft",
    "plans": [{"id": "steady", "strategy": "sequential"}],
    "phases": [{
      "id": "one",
      "title": {"ar": "…", "en": "…"},
      "sessions": [{
        "id": "S-01",
        "title": {"ar": "…", "en": "…"},
        "minutes": 10,
        "blocks": [
          {"id": "body", "type": "overview"},
          {"id": "ref-01", "type": "hadith", "required": false, "ref": {"kind": "hadith", "id": "<canonical id>"}}
        ]
      }]
    }]
  },
  "sessions": [{
    "id": "S-01",
    "title": {"ar": "…", "en": "…"},
    "documents": [
      {"kind": "overview", "language": "ar", "plainText": "…"},
      {"kind": "overview", "language": "en", "plainText": "…"}
    ],
    "source": {"documentId": "<the source document's id>"}
  }]
}
```

- **The definition holds structure and references only.** Religious text
  lives in the catalog (Quran, hadith, fiqh, Hisn, articles, Academy) and
  is linked by kind and canonical id. A reference that does not resolve to
  a published record is reported, never replaced.
- **Session drafts hold the source document's own words**, per language, as
  plain text. Text block kinds are `overview`, `detailed`, `reflection`,
  `note` and `vocabulary`; one of each per language.
- **Strategies.** `sequential`, `fixed-duration` (with `perDay`) and
  `flexible` are self-paced. `calendar-anchored` and `conditional-calendar`
  date every session with an `anchor`: an `event` (`ramadan-start`,
  `eid-al-fitr`, `dhul-hijjah-start`), `offsetDays` (up to 120 either way),
  `unlock` (`day-start`, `eve`, `maghrib`) and, for a session that applies
  only in a 30-day month, `condition: month-has-30-days`. Plans of the two
  kinds cannot be mixed.
- **A shelf in any order.** A self-paced plan may add `"open": true`: every
  session opens from the first day. App versions from before it follow the
  plan's strategy.
- **Stories.** A `story` document is the session's `lesson` with pictures and
  a question, for reading with a child. It needs the `lesson` beside it with
  exactly the same words, because app versions that do not know stories show
  the lesson. Two extra directives, refused in a `lesson`:

  ```text
  ::image 001-ab12cd34.webp | What the picture shows
  ::quiz The question
  - an answer
  * the right answer
  = said when the right answer is chosen
  ```

  A picture is a file name only and is read from
  `/journey-media/<journey id>/`. The readiness report counts the pictures
  that are not in that folder yet, and a journey with one missing cannot be
  released. Access is as for any journey session: public once released, app
  only, no page or sitemap entry of its own; answers are not stored or sent.
- **Updating later.** Add `baseDefinitionRevision`, and `baseRevision` per
  session, to say which revisions the package was prepared from. If
  someone saved a newer draft, the import holds those items as conflicts.
- `publishAllowed` must be `false`, and `publication` `draft` or
  `in-review`. The package itself can never publish.

## 2. Check it

Ask through MCP (`journeys_validate_package`), or upload it in the
dashboard's import view: the preview lists problems, warnings, what would
be created or updated, and how each reference resolves. For a calendar
journey, `journeys_preview_calendar_edition` shows the date of every
session in a given Hijri year.

## 3. Import it as drafts

In the dashboard, upload the same file again with the confirmation ticked.
Through MCP, `journeys_save_package_draft` needs the preview's token and
`ownerConfirmed: true`, which an assistant passes only after the owner said
yes. Either way the result is private drafts. A wrong import can be rolled
back from the import history.

## 4. Review

In the review view, the owner reads each session and approves it or asks
for changes. A correction is made in the source document and imported
again; the approval of the old text no longer counts for the new one.

## 5. Configure and release

In the manage view: set availability (on, Home, order, offline, cover), fix
labels or order if needed, then release once the readiness report has
nothing open. The release records exactly which approved revisions go out.

## 6. Stage and deploy

`php hosting/tools/journeys-stage.php <db> <new-folder>` writes the public
files for released journeys. Deploying them under `/journey-data/` is the
owner's step. Once released, a standard journey reaches the app through the `journeys` feed with no app release (see [Server](SERVER.md#app-feeds)).

## A third journey in the tests

`hosting/tests/journeys_import_test.php` builds a synthetic journey with
placeholder words and takes it through every step: package, preview,
commit, update, conflict, rollback, edits, settings, review, release,
staging, withdrawal, a calendar edition and the MCP and dashboard paths.
No code was added for it, which is the point: a journey is data.
