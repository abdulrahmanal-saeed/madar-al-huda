# Academy import contract

Two ways content reaches the Academy. Both write **drafts only**; nothing here approves, publishes, withdraws or deletes.

1. **Package** (`academy-package/1`): a JSON file sent through `academy_preview_import` → `academy_commit_import`, or produced by `tool/academy/extract_docs.py`. Schemas: [`schemas/`](schemas/).
2. **Drive pipeline**: the server reads Google Docs through a read-only service account, extracts them with the same parser, and writes the same drafts (`academy_drive_*` tools, see [MCP.md](MCP.md) and [DRIVE_INTEGRATION.md](DRIVE_INTEGRATION.md)).

## Package envelope

| Field | Rule |
|---|---|
| `format` | exactly `academy-package/1` |
| `source` | optional free text, kept 200 characters |
| `items` | list, at most 5000, each `{kind, body, baseRevision?}` |
| `media` | optional list of `{lessonId, language: ar\|en, type: audio\|video}`: creates an empty **missing** slot only |
| `relationships` | optional list of `{from, targetType, targetRef}`; unresolved until a person resolves them |

`kind` is one of `lesson, quiz, question, activity, flashcard, source, exam`. `body.id` must follow the grammar in [ID_GRAMMAR.md](ID_GRAMMAR.md); ids are kept verbatim and never regenerated.

## Behaviour guaranteed by the importer

- **Dry run first.** A preview runs the real write inside a transaction and rolls it back; the report has the same counts as a commit.
- **Idempotent.** An item whose canonical content hash equals the stored revision is `unchanged`; re-sending a package creates nothing.
- **Revisions are immutable.** A changed item adds a revision; with `baseRevision` set, a stale base is a `revision conflict` and that item is quarantined.
- **Quarantine, not failure.** An invalid item is listed with the reason and skipped; the others still import (`strict` refuses the whole package instead).
- **Human edits win.** The Drive pipeline will not overwrite a draft that a person edited unless the owner passes `force` (never allowed under a grant).
- **No approval.** Imported items are `draft`. Review roles, hash-bound approval and publication are separate, human steps ([REVIEW_WORKFLOW.md](REVIEW_WORKFLOW.md)).
- **Media is metadata only** in a package. Files arrive through the media manager ([MEDIA_UPLOAD_GUIDE.md](MEDIA_UPLOAD_GUIDE.md)).

## Per-kind required fields (validated server-side)

- `lesson`: `id`, `title{ar,en?}` (Arabic required), non-empty `blocks[{type,…}]`.
- `question`: `id`, `type`, `prompt{ar}`, `eligibleFor[]`; choice types need ≥ 2 `options[{id,text}]` and an `answer` that is one of the option ids.
- `exam`: `id` (track exam, level final or `ACADEMY-FINAL`), `questionCount`, `passMark` ≤ `questionCount`, optional `distribution` that sums to `questionCount`.
- `source`: lowercase `id`, `title`.
- `quiz`, `activity`, `flashcard`: id grammar plus a localized body; see the schemas.

## Drive document naming

The scanner maps a document to a lesson and part from its name (for example `FND-AQD-01-QUIZ`, article AR/EN, flashcards, activity, evidence). Unmatched or ambiguous names are listed, never guessed. Unsupported parts (diagrams, recording scripts, objectives, exams) are inventoried and reported as not imported yet.

## Schemas vs the server

`schemas/*.schema.json` cover shape and id grammar. Rules across fields (pass mark ≤ question count, distribution sums, answer ∈ options, duplicate option ids) are enforced only by the server. `python3 tool/academy/test_schemas.py` checks that the schemas and the PHP validator agree on synthetic bodies.

## Not covered

Real content, scholarly accuracy and licences are not checked by any validator; they are human review gates.
