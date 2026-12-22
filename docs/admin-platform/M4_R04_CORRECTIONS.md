# M4-R04-CORRECTIONS — delivery report

Status: **REVIEW** (local, nothing committed, nothing deployed, no production write). This batch corrects the independent review notes on M4-01, M4-02 and M4-03. It does not start M4-04. It does not close anything: closing is the independent reviewer's and the owner's call.

## Review note → fix → proof

| # | Review note | What changed | Proof (run locally) |
|---|---|---|---|
| 1 | «Only this journey» could be confirmed although the journey would not show | `jrnControlBlockers()` refuses the preview and the confirmation when the journey is withdrawn, never published, has held (unapproved) sessions, its window has not started or has ended, or the published global switch is off; the explanation is shown in the admin. After the writes and before COMMIT, `jrnControlAssertOutcome()` compares the real feed with the promise; a mismatch rolls everything back. No other journey is stopped by a refusal. | `journeys_corrections_test.php` (6 blocker cases, eligibility changed between preview and confirm, outcome-mismatch unit), `journeys_control_test.php` |
| 2 | The global-switch state read the M3 **draft** | `jrnControlGlobal()` reads only published `m3_releases` (latest per channel / platform / renderer), checks the payload hash and expiry, and reports on / off / mixed / unknown with build range per target. The draft is shown apart and is never part of the fingerprint. | `journeys_control_test.php` (draft ≠ published, rollback, emergency, differing releases, tampered payload, expiry, build ranges), `journeys_corrections_test.php` |
| 3 | Edit conflicts relied on second-resolution `updated_at` | `jrnControlRevision()` = last settings event id + body hash (same-second and ABA safe). Drafts store `base_revision` and a draft `revision`; save, preview and confirm compare them inside `BEGIN IMMEDIATE`. Lesson autosave uses a working-copy hash. A stale draft cannot re-enable a stopped journey. Review of the M4-01/02 paths: curriculum, assessment and certificates already used integer `revision` + content hashes (no `updated_at` comparison), recorded in the table below. | `journeys_corrections_test.php` (two edits in the same second, two windows, stale draft after stopping), `journeys_editor_test.php`, `academy_curriculum_test.php`, `academy_assessment_test.php`, `academy_certificates_test.php` |
| 4 | `legacy-unbound` publication paths | Academy publish / publish selected lessons / unpublish / archive / restore / withdraw now need a server preview and a single-use token (`academy-lifecycle.php`). The review-queue publication of a journey or Academy lessons needs one too (`review-queue-m4.php`); the token is consumed inside the writing transaction before any write. The checkbox alone does nothing. `m4PreviewCoverage()` lists these as **bound**. Other queue kinds (fiqh, tafsir, relations, hadith) stay `legacy-unbound` and are named as such. | `m4_pre_bindings_test.php`, `academy_admin_test.php`, `review_selection_test.php`, `journeys_control_test.php` |
| 5 | Reaching users: optional units, certificate templates, prerequisites, attempts | Audited against the shipped reader. See «Reach to users» below. A cross-language fixture now proves the PHP and Dart certificate rules agree on 23 cases. | `academy_rules_parity_test.php` + `academy_rules_parity_test.dart`, `academy_optional_unit_compat_test.dart` |
| 6 | Real preview | `m4-targets.php` registers every preview renderer and what it can prove (data / wording / behaviour / layout). An unknown renderer, or a change that requires an unproven claim, is refused at confirmation and at execution. Server pages never claim layout parity. No preview or draft machinery is loaded by any public file. | `m4_targets_test.php` |
| 7 | Ramadan journey | Definition-level check on the last captured production feed (97 ids and titles equal the reference list). Content-level check only for the one captured session. See «Ramadan» below. | evidence file |

## Reach to users (item 5)

| Item | Does it reach an installed app? | Why / what is needed |
|---|---|---|
| Optional units | **No, deliberately.** | The shipped reader computes the required path from published lessons. A unit lesson must never enter that feed. `academy_optional_unit_compat_test.dart` pins both facts. A reader that understands units is a **newer app release**. |
| Certificate templates | **No yet.** | The app already validates and prints a template (`certificate_template.dart`), and the rules are now proven identical to the admin's. No feed route carries a template and `certificateContentFor` does not fetch one: **needs a newer app release** that fetches it (plus a feed route, added then, not now). |
| Prerequisite rules | **No.** | Only the outline's quiz prerequisites exist in the shipped reader; new kinds or score gating need a newer reader. The admin refuses to publish a rule no reader applies. |
| Attempt counts | **No.** | No shipped reader enforces a limit. Needs a newer reader. |

Adding any of these to a public feed in this batch would change what every installed app receives, and Alpha v5 is live. So the batch proves compatibility and rule parity and does **not** widen a feed. Nothing was built for Play.

## Ramadan 97-lesson reference (item 7)

- Reference: `Ramadan-97.csv` (97 rows, ids + titles; content columns empty by design).
- Found: the production feed capture of 2026-12-20 (`apps/mobile/test/fixtures/r07/journeys_prod.json`, release 2, 3 phases) and one session capture (`journey_session_probe.json`, `RAM-BEF-01`).
- **Done:** 97 unique session ids equal the reference ids; Arabic and English titles equal for 97/97; offline flag true; the app tests that read these (`ramadan_r07_journey_test.dart`) pass.
- **Done (one session):** `RAM-BEF-01` has overview, detailed, note and reflection in both Arabic and English, all non-empty.
- **NOT_RUN:** full text of the other 96 sessions, both languages; real download of the 97; progress across them; compatibility on a device. No journey package and no fresh lab snapshot exists locally. Needed: the `madar-journey-package` file for `ramadan-v2` (or a lab snapshot of the 97 sessions) placed outside the repository, then `php hosting/tools/journeys-conformance.php <package> <Ramadan-97.csv>`. No text was invented and no religious text was changed.

## Limits stated plainly

- Previews are server simulations. They run the real server code in a rolled-back transaction; they do not draw a Flutter screen and do not claim to.
- Nothing here is a live change: no deployment, no commit, no Play build, no real data.
- Rollback: delete the new files and revert the edited ones (they are all uncommitted in the integration worktree); the two additive columns on `journey_setting_drafts` (`base_revision`, `revision`) have defaults and are ignored by older code, so leaving them in place is harmless.
