# Journeys: activation, availability, release preview and the lesson editor (M4-03)

Owner-only, in the dashboard section «الرحلات الإيمانية», behind the existing `MADAR_JOURNEYS_ADMIN` switch. Nothing here has a public route, feed or sitemap entry. Status: built and tested locally; **nothing deployed, committed or published**.

## Where the switches live (traced, M4-J1)

| Switch | Where it is stored | Who reads it | What it does |
|---|---|---|---|
| Whole «الرحلات الإيمانية» section | M3 signed release feature flag `features.flags.journeys` (+ `emergencyDisabled`), draft in `m3_drafts` | The app (`AppFeature.journeys`, on until a published library says false) | Pauses the whole section. Per-journey choices are **not** touched, so switching it back on restores only what was chosen. The server journeys feed does not look at it. Unchanged by M4-03; the control panel only reads and displays it. |
| One journey on/off, Home visibility, order, offline, cover | `journey_settings` row, written by `jrnSaveSettings` | `jrnStageBundle()` (the only source of the public feed) | `enabled=false` removes the journey from the list, search, direct links and the API at once on the server. |
| Availability window (new) | Same row, keys `availableFrom` / `availableUntil` | `jrnStageBundle()` | Dates in UTC, both ends inclusive, evaluated **by the server**. Old apps know nothing about it: they simply stop receiving the journey. |
| Tafsir journey (`quran-tafsir`) | Built into the app; own switches in the «رحلة مع القرآن» section | The app | Independent. It cannot be switched from here and is listed as such. |
| Release of a journey | `journey_releases` | `jrnStageBundle()` | A journey without a current release is never listed. |

### Bulk activation (found and fixed)

`review-selection.php`, `reviewJourneySelection(..., $publish=true)` (the multi-domain review queue) wrote `enabled=true, homeVisible=true` for the journey it published. It never touched another journey, but it silently overrode the owner's choice for that one. Rule now: until the owner makes an explicit choice for a journey (any save of the new control form sets `explicit=true`), the queue behaves exactly as before; **after** it, publishing a selection leaves the owner's activation and Home choices alone and says so. Upgrade is neutral: a journey with no `explicit` flag stores exactly the same bytes as before.

## How the owner controls it

1. **التفعيل والظهور**: a table of every journey with its state and the reason (live, off, not released, outside window, held because a session is no longer approved, paused by the global key, independent).
2. **Save = private draft.** The form saves `journey_setting_drafts`; the live settings do not move. A draft is refused if the live settings changed after it was written.
3. **Preview** shows, by journey id, which journeys start or stop being listed, what changes on Home, which journeys stop (for «فعّل هذه الرحلة وحدها»), and what stays on devices (downloads, progress and enrolments are never deleted; a stopped journey stays on devices until their next sync; offline devices keep their last list; old apps ignore the window).
4. **Confirm** needs the single-use token the preview issued and the confirmation box. The token is bound to a fingerprint of the draft, the settings, the live release state, the feed renderer, the audience and the schedule. Any change after the preview, a cancelled preview, a second use, another user, or an expired token is refused with a message that says so.
5. **Only this journey**: switches this one on and every other enabled journey off, in one confirmed step, with the list of journeys readers lose. A normal toggle changes only that journey. The previous state is recorded and can be restored byte for byte (with its own preview).
6. **Release / withdraw** of a journey now goes through the same preview. The preview runs the real operation inside a transaction that is always rolled back and shows every session that appears or disappears, by id, with the document kinds an older reader (which skips `lesson`) and a newer reader will read.

## Explorer and lesson editor (REQ-043)

Search → journey → plans → phases → sessions → one session with the **whole** text in both languages (never an excerpt), sources, references with their state, media and questions. Three different things are called "lesson" and are never merged: general lessons (library section, catalog type `lesson`), journey lessons (lesson store `lesson:<journey>:<session>`, catalog type `journey_lesson`) and Academy lessons (`FND-…` etc., `academy_lesson`). `jrnIdentityReport` lists the three id spaces and reports any id that appears in two of them.

* Editing a journey lesson creates a **new lesson-store version**; versions are immutable and nothing is published by saving. Review gates start from zero for the new version.
* Verse and hadith blocks (`::quran`, `::hadith` with their words) and the footnote sources are **protected**: an edit that changes, adds, removes or reorders any of them is refused, naming the segment.
* A journey session carries its own **copy** of one store version. Editing the store lesson does not change the session; the owner updates the copy explicitly (a new draft revision of the session, whose approval becomes stale), re-approves it, and releases the journey through the preview. «Shared lesson impact» lists every session that uses a lesson, whether its copy is the latest, and whether it is released.
* Dates (calendar journeys only: a date can be moved, not removed), prerequisites (cycles are refused by the definition check) and optional links can be edited as a new draft of the definition. The released definition is what readers get until the next release.
* **Autosave** keeps a working copy apart from the versions (flagged stale if the lesson moved); the page warns before leaving unsaved text.
* Publishing, withdrawing or rolling back a journey lesson goes through the preview and a single-use confirmation. History and line differences between versions are shown, with a flag when a protected segment differs.

## Conformance against the 97-lesson reference (REQ-040/041)

`hosting/tools/journeys-conformance.php <package.json> <reference.csv>` loads a journey package into a throw-away in-memory database and prints ids, counts, hashes and lengths (no text). It reports duplicates, missing and extra ids, title mismatches, and per language: `complete` (a `lesson` document of real length in the right script), `short` (an excerpt), `overview_only` (the old format), `wrong_language`, `missing`. A count of 97 is never treated as proof; `conforms` is true only when every session is complete in both languages and ids and titles match exactly. The old sample is not replaced by anything here.

## Limits (stated, not hidden)

* The fresh lab snapshot of `RAM-BEF-01` is not in this workspace. The Flutter test builds a synthetic "new snapshot" from the released one by adding AR/EN placeholder `lesson` documents; it proves the cache, ETag, 304, offline and reopen mechanics, not the real new text.
* The full-content conformance of the 97 Ramadan lessons cannot be run here: no Ramadan package or feed with all session files exists locally. Definition level was checked against the reference with the released feed fixture (97 ids, 97 titles in both languages, no duplicates, nothing missing or extra); content level is **NOT_RUN** and the tool is ready.
* The review queue's journey publish remains unbound from M4-PRE (shared with other domains): batch 08.
* The M3 global key keeps its own signed release; it is not re-wrapped here.
* A process killed in the middle of a download cannot be simulated in a unit test; the test covers a refused body and a leftover staging file.
* Server-side simulation is not a Flutter run of the future reader; the old/new reader columns are computed from the document kinds each reader keeps.

## Rollback

`jrnControlRollbackSchema` and `jrnEditorRollbackSchema` drop only the two new tables (`journey_setting_drafts`, `journey_editor_autosave`). The extra settings keys are optional and ignored by older code. Settings changes are restored from the control history; lesson versions and releases are append-only.

## M4-R04 corrections (control and editor)

* **Only this journey** is refused, with an explanation, when the journey would not really show: withdrawn, never published, sessions held back (approval incomplete), window not started or ended, or the published global switch off. Nothing else is stopped by a refusal. After the writes and before COMMIT the real feed is compared with the promise; any difference undoes the whole change.
* **Global switch** is read only from published M3 releases (latest per channel / platform / renderer, payload hash and expiry checked) and shown per target with its build range as on / off / mixed / unknown. The M3 draft is shown apart and never decides anything.
* **Edit conflicts** use a revision (`<last settings event id>:<body hash>`), not `updated_at`. Draft save, preview and confirm compare it inside `BEGIN IMMEDIATE`; a draft written from another window is refused without overwriting; a stale draft cannot switch a stopped journey back on. Lesson autosave compares a working-copy hash.
* Publication from the review queue needs the preview and its token like every other publish (`review-queue-m4.php`).
* Delivery report: [M4_R04_CORRECTIONS.md](../admin-platform/M4_R04_CORRECTIONS.md).

## M4-R05 final corrections (control and editor)

* **A draft has a permanent identity.** Every draft lifecycle gets its own random id (`journey_draft_lifecycles`, ended with a reason: `apply` or `discard`) next to its revision. The window's token is `<id>:<revision>`. Save, discard, preview, apply and restore compare that token inside `BEGIN IMMEDIATE`, so a window that held an old draft can neither delete nor overwrite a newer one, even when the new draft has the same text and the same revision number. The lesson editor's working copy has its own id the same way (`copy_id`); saving a version removes only the copy the window was looking at. Curriculum and certificate drafts already had a never-reused version number; their discard now also needs the revision the window saw.
* **A confirmation dies with its draft.** Discarding or replacing a draft revokes every unused confirmation for it, and the token is bound to the draft's identity as well as to its content and revision: create, preview, discard, recreate the same text, confirm with the old token is refused.
* **The global switch is judged by the feed's own rules.** A published release counts as evidence only if `m3ReleaseEligibility` accepts it (exact manifest, manifest hash, canonical form, target, build range at both ends, payload hash, signing key and signature, expiry, payload validation). Otherwise the switch is `unknown`, never `on` and never `off`; unknown pauses nothing.
* **"Only this journey" needs a proven switch.** With an `unknown` or `mixed` global switch it is refused at the preview and at the confirmation: nothing is stopped, nothing is saved. A mixed or unknown switch could stop the other journeys while this one does not reach some or all devices.
* **A visual change waits for a layout proof.** Changing a journey cover is declared visual from the data; no server page can prove layout, so its final publication is refused (the draft, the save and the simulation still work). Rollbacks and withdrawals are never blocked by this rule. The full table is in [M4_R05_FINAL_CORRECTIONS.md](../admin-platform/M4_R05_FINAL_CORRECTIONS.md).
* Rollback: `jrnControlRollbackSchema` also drops `journey_draft_lifecycles`; the extra `draft_id` and `copy_id` columns have defaults and are ignored by older code.
