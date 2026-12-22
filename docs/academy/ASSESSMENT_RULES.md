# Assessments, progression and certificates (M4-02 · REQ-046 / 048 / 049)

Status: implemented locally and tested on an isolated database. Nothing is deployed or published. Every live-affecting step goes through the shared preview contract (`hosting/admin/m4-preview.php`, see [CURRICULUM_VERSIONS.md](CURRICULUM_VERSIONS.md)).

## Where each thing is graded and kept

| Category | Graded | Result kept | Account needed |
|---|---|---|---|
| Lesson quiz (multiple choice, true/false, scenario) | on the device, against the key in the lesson feed (local practice) | device (`AcademyUserStore`, best attempt, with the verdict `passed` it had when taken) | no |
| Practice activities (matching, ordering, fill-in, open) | on the device by `academy_activity_engine.dart`; open and reflection items are never auto-graded | device; reflections never stored or sent | no |
| Track exam, level final, academy final | on the server (`academyExamGrade`); keys never leave the server before grading | the result is returned and stored on the device; the server stores only the attempt id and result, no identity | no |
| Exam started offline | cannot start; the app explains and starts nothing | none | no |
| Certificates | issued on the device from stored passing exam results | device; the typed name stays there | no |

Grading algorithms are not touched by M4-02. A stored attempt is never re-scored.

## What the owner can change (and what is refused)

| Setting | Supported | How |
|---|---|---|
| Pass mark of a lesson quiz | yes | new draft revision of the quiz (`academyAssessmentDraftPassMark`) |
| Pass mark of an exam | yes | through the existing exam decision path when the exam has a fixed form, otherwise a draft revision |
| Attempt limit | **no** | no shipped reader enforces one; needs a newer reader |
| New prerequisite kinds / gating by score | **no** | the reader computes the path from published lessons; needs a newer reader |
| Optional-unit prerequisites (`requires`) | yes, projection only | batch 01; cycles refused |

A pass mark must be a whole number from 1 to the question count. A stale revision, an unknown kind or another role is refused and nothing is saved.

## Safety facts, and the tests behind them

- **Draft is not live.** Saving a pass mark changes nothing learners read (test: quiz bytes and exam blueprint unchanged).
- **Preview before confirm.** `academyAssessmentPreview` shows the verdict of every score before/after, the student's view and the reference audit; a single-use token bound to the draft, the pinned questions, the live revision and the audit is required; any change, cancel, reuse, another record or another actor invalidates it.
- **Questions are pinned.** The published revision and content hash of every question a quiz serves (and the fixed form of an exam) are recorded in `academy_assessment_pins` (immutable) and bound into the confirmation. Activities stay pinned by the lesson bundle snapshot of the existing publish flow.
- **An attempt keeps its rules.** An exam attempt is pinned to the exam revision at start; a pass-mark change published mid-attempt does not affect it, re-sending the same answers returns the stored result, different answers are refused (`ATTEMPT_ALREADY_SUBMITTED`), the next attempt uses the new mark.
- **Earned results stay.** The verdict is stored with the attempt (`AcademyResult.passed`, "judged against the pass mark of the exam when it was taken"); a track remembered as cleared stays cleared when lessons are added (Dart: `academy_progression_preserved_test.dart`).
- **No answers to students.** The student view uses the public question shapes only; `academyAssessmentLeaks` rejects any answer/feedback/key field and the preview refuses to issue a confirmation if one appears. Local lesson-quiz practice keeps its keys in the lesson feed, as before.
- **Broken references are reported.** `academyAssessmentAudit` lists missing or unpublished questions under a quiz, duplicates, count and pass-mark mismatches, missing lessons; a quiz with a deleted reference cannot be published.
- **Imports.** The import report carries `assessmentProblems` (specific lines); a strict import refuses on any of them and on any quarantined record and saves nothing. A lenient import keeps its existing behaviour (good records saved, bad ones quarantined).
- **Prerequisite cycles** (self, direct, indirect) are found by `academyPrerequisiteCycle` and reported with the path (`a → b → a`).
- **Rollback writes forward.** `academyAssessmentRollbackDraft` creates a new draft with an earlier published revision's content; it is previewed and published like any change; the resulting quiz is byte-identical to the original.

## Certificate templates (REQ-049)

A template chooses only a title and an optional completion line, in Arabic and English, with the fields `{scope}`, `{date}`, `{id}`. Refused: any other field (`{name}`, `{email}`, …), a `name`/`learnerName`/`disclaimer`/link field, markup or links in text, text longer than 120 characters, Arabic that is not Arabic or English that is not Latin, a line in one language only, and any eligibility criterion other than the three the app already applies (track exam, level final, academy final passed). Future achievements are **not** built; the limit is recorded: any new criterion needs a newer reader.

The disclaimer is a constant in `certificate_content.dart` and is printed whatever a template says. The learner's name is typed on the device and never part of a template, a table or a request (there is no column or token for it). Versions follow the same draft → preview → confirm → publish/withdraw flow; withdrawing returns the app's own wording; a rollback reproduces the earlier sample certificates exactly.

**Reader limit.** The app now knows how to apply a validated template (`certificate_template.dart`, optional wording on `CertificateContent`, renderer prints it; the drawing itself is not pixel-tested), but no feed route carries templates yet and `certificateContentFor` does not fetch one. Publishing a template therefore changes nothing a learner sees until a release wires the fetch.

## Tests

| Command | Covers |
|---|---|
| `php hosting/tests/academy_assessment_test.php` | audit, draft/preview/publish/rollback, pins, token cases, exam attempt pinning, import checks, cycles, migration 15 |
| `php hosting/tests/academy_certificates_test.php` | validation, rendering, name, versions, rollback, withdraw, drift guard against the app's default title |
| `php hosting/tests/academy_assessment_admin_test.php` | owner-only actions, page handlers, rendering, ignored extra fields |
| `flutter test test/features/academy/academy_certificate_template_test.dart academy_progression_preserved_test.dart` | template parsing, disclaimer, name, eligibility, earned results |

## Rollback

Withdraw the template, or publish an earlier version through the preview; republish an earlier quiz/exam revision the same way. Schema 15 only adds tables. Code rollback: revert the M4-02 change.

## Discovery registration

**Private**: dashboard only, owner role; no public adapter, route, feed or sitemap; SEO/GEO not classified.

## M4-R04: reaching users

The certificate-template rules are now proven identical in the admin and in the app by a shared fixture (`hosting/tests/academy_rules_parity_test.php` writes `apps/mobile/test/fixtures/academy_certificate_rules.json`; `test/features/academy/academy_rules_parity_test.dart` must agree on every case). The limits above are unchanged: no feed route carries a template, and attempt limits and new prerequisite kinds need a newer reader. See [M4_R04_CORRECTIONS.md](../admin-platform/M4_R04_CORRECTIONS.md).
