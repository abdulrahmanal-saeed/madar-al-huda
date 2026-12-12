# Academy published feed and online exams

## Fast navigation

`?feed=academy-manifest&v=3&outline=1` adds ordered lesson IDs, published revisions, level, track, AR/EN titles and published lesson quiz IDs. The existing manifest is unchanged when the parameter is absent. The Academy publisher remains the source. The outline only reflects published records and drops withdrawals on the next refresh. Lesson text, attribution, questions and practice material stay in the existing lesson response. Online exam answers stay on the server.

This public application feed contains no learner data and adds no SEO or GEO landing page, structured data, alternate URLs, or sitemap entries. The app still respects the Academy switch. Navigation and offline copies are local to each device or browser.


Code: `hosting/admin/academy-feed-v3.php` (protocol 3, what a current app uses) and `hosting/admin/academy-feed.php` (protocol 2, kept for the clients that already shipped). Routed in `hosting/admin/index.php`. Nothing here publishes anything: it only reads records that a human owner has published (see `REVIEW_WORKFLOW.md`).

## Protocol 3 — one page at a time

| Endpoint | Method | Purpose |
|---|---|---|
| `?feed=academy-manifest&v=3` | GET/HEAD | The index alone: content version, last update, levels/tracks with lesson counts, published exams (id, level, track, question count, pass mark) and the endpoint names. A few KiB. |
| `?feed=academy-track&level=FND&track=AQD&page=0&size=25` | GET/HEAD | One page of lesson summaries (id, published revision, title, counts of cards/activities/quiz questions, media languages). `size` ≤ 50; order by `sort_order, id`; `pages`/`total` for stable paging. |
| `?feed=academy-lesson&id=FND-AQD-01` | GET/HEAD | One complete lesson: body, media, links, cards, activities, lesson quiz **and its own quiz keys**. 404 when the lesson is not published. |
| `?feed=academy-exam&exam=FND-FINAL` | GET | One built exam attempt, unchanged from protocol 2 (no keys). |
| `?feed=academy-grade` | POST JSON | Grading, unchanged from protocol 2. |

Every document is deterministic from the published rows, so it carries a strong `ETag`, answers `If-None-Match` with `304`, and is gzipped when the client accepts it. One lesson is one request and one cache file: an update asks again only for the lessons whose published revision moved.

## Protocol 2 — the legacy snapshot

`?feed=academy-manifest` (without `v=3`) still answers the shape the shipped apps expect: `protocol: 2`, 256 KiB parts, one section per level/track with `lessons` and `quizKeys`, plus `catalog` and `exams`. The encoded projection is stored once per content version in `academy_feed_cache` (migration 13), so the manifest is a table read and a part is one indexed lookup instead of re-serializing the whole academy.

The whole academy is about 25 MB and a shipped client accepts at most 16 MiB, so that manifest carries `catalog` + `exams` + as many level/track sections as fit **and says `truncated: true`**. A client on protocol 3 receives everything. The truncation is a property of the old client's hard limit, not of the data: no lesson is unpublished or altered.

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
