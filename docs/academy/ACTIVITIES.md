# Academy activities (schema version 2)

An activity is practice. It never counts toward a certificate. It is never used to judge a learner's belief, piety or scholarly standing.

The canonical record is documented in [schemas/activity.schema.json](schemas/activity.schema.json). The server enforces it in `hosting/admin/academy-activity.php` (`academyValidateActivity`).

## Types and modes

| Group | Types | Grading | How the app shows it |
|---|---|---|---|
| Automatically checked | `single_choice`, `multiple_choice`, `true_false`, `matching`, `ordering`, `classification`, `categorization`, `sorting`, `fill_blanks`, `structured_comparison`, `multi_matching`, `scenario` | `automatic`, only with a complete key | Assign (drag and menu), per-item choices, ordering (drag and arrow button), blanks |
| Open and reflective | `guided_reading`, `guided_research`, `open_question`, `reflection`, `written_reflection`, `case_study`, `research_project`, `scholarly_comparison`, `evidence_analysis`, `source_analysis`, `text_analysis`, `argument_reconstruction`, `comparative_table`, `self_assessment`, `model_answer`, `short_answer`, `guided_study` | `self_assessed` (with a model answer) or `ungraded` | Text as written, an answer box per prompt, the model answer on request, then done |

### Grading modes

- `automatic`: checked against the key.
- `self_assessed`: the learner compares their answer with the model answer.
- `ungraded`: nothing is checked.

### Completion modes

- `submit_answer`
- `complete_interaction`
- `view_model_answer`
- `mark_complete`

### Rules

- Automatic grading needs every item keyed to an existing target or option.
- An open, research or reflective type can never be `automatic`.
- A missing key is never filled in.
- A research activity is never turned into multiple choice.
- When a source declares a graded type (for example "matching") but gives no usable key, the activity is kept open. Its `declaredType` records what the source said, and a warning is shown in the lesson.
- Fill-in-the-blanks compares only with the key and `acceptedAlternatives`. These differences are folded:
  - case and spaces;
  - surrounding punctuation;
  - Arabic diacritics and tatweel;
  - alef forms and alef maqsura.

  A different word is never accepted.

## What the learner writes

Everything the learner writes stays on the device (`academy_user.db`). It is never sent to a server.

- **Open activity.** The answers are kept so the learner can come back to them. The record holds the answers, whether the model answer was opened, and whether the activity is done.
- **Private activity** (`private: true`: reflections and self-assessments). The text is never written down, only that the activity was done.

### In the app

- Activities follow the app's language, in right-to-left or left-to-right order.
- A missing or empty side of a text falls back to the other language.
- Headings are announced as headings.
- Results and model answers are announced as live regions.
- Every drag has a menu or button alternative.

## Internal fields

These fields are stripped from the public feed:

- `reader`
- `internalLines`
- `internal`
- `sourceDocuments`
- `delivery`

## Reading activities from the documents

The Drive importer tries the structured reader first. When the structured reader stops, the generic open reader (`axGenericActivities` in PHP, `generic_activities` in Python) keeps the activity as written, ungraded. The lesson's warnings record what happened:

- why the structured reader stopped;
- which reader then read the activity;
- that nothing is graded automatically.

An activity with no learner text is still deferred into `lesson.internal.activityRaw`. The PHP and Python readers are checked for parity on synthetic cases (`hosting/tests/academy_extract_parity_test.php`).

## Backfill (for ChatGPT)

`academy_activity_backfill` gives lessons that were already imported the activities that were kept only as internal text. It saves drafts only and never publishes. It never changes:

- the lesson itself;
- its publication state;
- learner progress;
- a record a person edited in the dashboard. Such a record is reported as `conflict` and left alone.

Steps:

1. Check that importing is safe again:
   - `academy_storage_health` with `check=true, probe=true` starts a probe job, and reading it with `probeJob` reports
     `status: "done"` and `ok: true` (see [MCP.md](MCP.md#backup-probe-job));
   - the owner has said so.

   A commit takes a verified database snapshot first. If none can be taken, nothing is written.
2. Do not run it while a bulk import is running.
3. Run a dry run for one prefix or a list of lessons (at most 100):
   `{"prefix": "ADV-AQD-", "dryRun": true}`
   - `missingOnly` defaults to `true`: lessons that already have an activity are skipped (`state: has_activity`).
   - Add `"fromDrive": true` only for lessons whose stored lines are missing (`SOURCE_NOT_FOUND`). It re-reads that lesson's documents from Drive, read-only.
4. Read each lesson row in the dry run:
   - `reader` is `structured`, `generic-open` or `drive-extract`.
   - `activities` lists each activity's type, grading mode and prompt count.
   - `warnings` are shown in the lesson.
   - `code` is `SOURCE_NOT_FOUND` or `PARTIAL_EXTRACTION`.
   - `results` holds each record's outcome: created, unchanged, updated or conflict.
5. Show the owner the dry run. Commit only with their yes:
   `{"prefix": "ADV-AQD-", "dryRun": false, "confirmation": "<token>", "ownerConfirmed": true}`
   If anything changed since the dry run, the token no longer matches and nothing is written. Run the dry run again.
6. Running it again changes nothing (`unchanged`): it is idempotent.

Do not edit the original Google Drive documents, and do not write activity text yourself. If an activity reads badly, fix the source document (your responsibility), then run the dry run again.
