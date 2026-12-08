# Academy content lifecycle (three states)

Code: `hosting/admin/academy-review.php` (states, publishing, archiving), `academy-editor.php` (owner edits and exam decisions),
`academy-exam-runtime.php` (what an exam needs to run). Schema v10 (`academy-storage.php`). Owner decision of 2026-12-08:
the Academy has no review queue and no approval stages. Other sections of the app (hadith, fiqh, articles) keep their own
review systems unchanged.

## States

| State | Meaning | In the app |
|---|---|---|
| `draft` | Imported or edited, not shown | No (a record that was published before keeps serving its published revision until it is unpublished or archived) |
| `published` | The owner published this revision | Yes, when the Academy switch is on |
| `archived` | Taken out of use, kept with its whole history | No |

Transitions (owner only, each confirmed, logged in `academy_events` and `academy_publications`):

- draft → published: `academyPublish` / `academyPublishLessons` (a lesson with its quiz, questions, activities and cards). Bulk: tick lessons on «الدروس والنشر».
- published → draft: `academyUnpublish` (reason optional). Hidden at the next manifest.
- any → archived: `academyArchive` (reason required). `academyWithdraw` is kept as an alias for older callers.
- archived → draft: restore (`academy_restore`).
- A new revision (import or owner edit) is a draft revision; an archived record stays archived.

Nothing is deleted. Revisions, events, the publication log, exam forms and graded attempts are append-only (triggers).

## Technical errors vs. notes

- **Technical errors block** publishing and serving because the record cannot work as it is: validation failures, a quiz naming a
  missing question, an exam form with held questions, a question without a valid key, a key naming an option the question does
  not have, a declared count that disagrees with the form (`academyTechnicalProblems`, `academyExamFormProblems`).
- **Notes never block**: warnings carried by the record (`warnings`, `validationWarnings`), the legacy state from before the
  migration, earlier «changes requested» notes (`academyContentWarnings`). They are shown to the owner; the decision is the owner's.

## Migration (v10)

1. Each record whose status is not one of the three states is copied to `academy_legacy_statuses` (kind, id, old status,
   approved hash, revision, published revision) before anything changes.
2. `withdrawn` → `archived`; `source_verified`, `scholarly_reviewed`, `language_reviewed`, `approved` → `draft`.
   `published_revision` is not touched, so published content keeps serving and student progress (on the device, pinned to
   revisions) stays valid.
3. `academy_reviews` and `academy_events` are untouched (history kept, read-only).
4. `academy_exam_attempts` is created for idempotent grading (no identity stored).

The admin deploy takes a `VACUUM INTO` snapshot before the first request runs the migration; rollback = restore it.

## Owner editing (dashboard)

- Any lesson, quiz, question, activity, card, source or exam record: «تعديل المحتوى» saves the JSON as a new draft revision
  (`academy_item_save`). The id cannot change, a stale base revision is refused, and an exam's form pointer is changed only by
  exam decisions.
- An automatic import (Drive, MCP) never writes over a revision a person saved: it is quarantined as a conflict unless it names
  that revision as its base (`academyLatestActorIsPerson`).

## Exam decisions (no review queue)

A question held in the source documents, or without a valid key, makes the exam unavailable, with the question ids as the
reason. The owner settles it on «الامتحانات» → the exam:

- `key`: the owner states the answer (checked against the question's options and type).
- `exclude`: the question stays in the stored form as history but is never asked nor graded. The question count changes, so the
  owner must state the pass mark; it is never recomputed silently.
- `include`: brings an excluded question back (pass mark stated again).

Each decision needs a reason, is recorded on the question (`ownerDecisions`, `heldInSource`) and creates a new form revision
(forms are append-only, earlier attempts keep their version). The exam stays a draft until the owner publishes it. A Drive
re-import keeps the owner's form when the Drive copy has not changed and refuses with a conflict when it has
(`academyExamOwnerForm`). «اختبار التصحيح» grades the stored key (full marks, passes) and a blank attempt (zero, fails).

## MCP

MCP imports drafts only and has no tool that publishes, unpublishes, archives or decides (tested by tool-name and source
checks). `academy_drafts` lists what is not published; it replaces `academy_review_queue`.
