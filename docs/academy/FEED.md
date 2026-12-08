# Academy published feed and online exams

Code: `hosting/admin/academy-feed.php`, routed in `hosting/admin/index.php`. Nothing here publishes anything: it only reads records that a human owner has published (see `REVIEW_WORKFLOW.md`).

| Endpoint | Method | Purpose |
|---|---|---|
| `?feed=academy-manifest` | GET/HEAD | Sections with byte size, SHA-256 and part hashes (same protocol as `library-manifest`, 256 KiB parts, ETag) |
| `?feed=academy-part&id=&part=&hash=` | GET | One part, served only if it matches the current published projection (409 otherwise) |
| `?feed=academy-exam&exam=FND-FINAL` | GET | One built exam attempt: questions without keys, options reshuffled with ids kept; `no-store` |
| `?feed=academy-grade` | POST JSON | `{examId, answers:[{id, revision, answer}]}` → score, pass, breakdown by level and track, explanations; `no-store`, 64 KiB cap, stores nothing |

## Sections

`catalog` (published lesson ids per level/track + planned 80/121/159), `exams` (published blueprints only), `lessons/<LEVEL>/<TRACK>` (lesson at its **published revision** plus its published lesson quiz), `quizKeys/<LEVEL>/<TRACK>` (keys for offline lesson quizzes).

## What never leaves the server

- Drafts, withdrawn records, records whose lesson is not published.
- Internal fields (`sourceDocuments`, Drive document ids) and reviewer data.
- The key (answer, feedback, evidence) of any question that is **not** in a published lesson quiz. Such an exam-only question appears only inside a built exam, without its key, and is graded on the server. Lesson-quiz keys ship in `quizKeys` because lesson quizzes must work offline and explain answers after submission anyway.

## Exams

- Pool: published questions of published lessons, eligible for `course_exam` (track exam, same level and track) or `final_exam` (level final: same level; academy final: all levels).
- A blueprint with `fixedForm` (an exam imported from the owner's document) is served as that stored form, in its written order, every question pinned to the form revision, with no key. It is graded on the server against the form's keys (`academyExamGradeFixedForm`): the attempt must hold exactly the form's questions at the form revision (a different revision is a 409 «changed during the attempt»). A form with any question held for review, or an unkeyed question, is refused (409) and the app says the exam is not available.
- A blueprint may carry `distribution` rules (`level` and/or `track` plus `count`, summing to `questionCount`). If the pool cannot fill a rule the exam is refused (409), never built partially.
- Scoring: one point per correct answer, zero for wrong or unanswered, no negative marking, no rounding; `passed = score >= passMark`.
- An attempt must contain exactly `questionCount` distinct pool questions, each pinned to a revision that was published. Corrections therefore never regrade an attempt the learner already saw.
- Stateless self-assessment: there is no account, no stored attempt and no proctoring. The result is kept on the device (certificates are local and say so).

## Media and links in lesson entries

A lesson entry may carry `media` (ready slots; MEDIA.md) and `links` (resolved references; RELATIONSHIPS.md). Both appear only with a published lesson and never contain private file names or reviewer notes.

## Offline and media

The feed is cached on disk by `HostedFeed`/`PartitionedLibrary`; after a fully verified snapshot, part files the manifest no longer references are removed. Lesson entries now carry `media` metadata (see MEDIA.md; served by `?feed=academy-media`). The app does not read it yet; files will be fetched through `LearningFiles` (`learning-media-v1`, size-checked, `.part` files) and listed in the download center.

## Not done

Rate limiting of the public exam endpoints beyond the body cap; the placement test (disabled until an approved bank exists); the Flutter client (ACA-10..12).

## Cards and activities (added)

A published lesson entry may also carry `cards` (published review cards: `id`, `revision`, `front`, `back`) and `activities` (published practice activities with their `key`, for self-checking; they never count toward a certificate). Both fields are left out when empty. Unpublished cards and activities never appear. Exam keys are still never shipped.

Activities in schema version 2 ([ACTIVITIES.md](ACTIVITIES.md)) also carry `gradingMode`, `completionMode`, `blocks`, `prompts`, `modelAnswer`, `acceptedAlternatives`, `declaredType` and `completion`. Provenance (`reader`, `internalLines`, `internal`, `sourceDocuments`, `delivery`) is never served. Older app versions show a schema-2 open activity as a study activity.
