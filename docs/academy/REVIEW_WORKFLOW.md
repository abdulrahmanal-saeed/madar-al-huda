# Academy review workflow (retired)

The multi-stage review (`draft → source_verified → scholarly_reviewed → language_reviewed → approved → published`) was removed on
2026-12-08 at the owner's request. The Academy now has three states, draft, published and archived, and the owner publishes
directly. See [LIFECYCLE.md](LIFECYCLE.md).

What was kept:
- Every earlier review (`academy_reviews`) and event, read-only.
- The state each record had before the change (`academy_legacy_statuses`), shown to the owner as a note.
- Earlier «changes requested» notes, shown as notes that do not block.

Other sections (hadith, fiqh, articles) keep their own review systems; this change does not touch them.
