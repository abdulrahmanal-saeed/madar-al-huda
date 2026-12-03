# Independent review

## SEO-03 editorial projections and sources (#167)

An independent engineering review reproduced a withdrawn article resolving from an old share feed when the current library no longer contained it. The revised projection reconciles published share flags and category with the current library, which supplies the text and visibility. The renderer labels fiqh conditions, exceptions and other opinions separately. Hadith attribution uses the version recorded for the imported text source and preserves the separate translation source's version. A citation link now requires a visible label.

The staged HTTP tests cover closed catalog routes and absent sitemap entries. The code-only merge uses the Dev release opt-out.

## SEO-03 catalog navigation and review candidates (#166)

An independent engineering reviewer found that the numbered HTML placed the opening basmala inside the first ayah for ordinary surahs. The fix renders the opening separately, including the two chapter-specific spellings in the pinned Tanzil file. The original verse rows and their approval hashes remain intact. The navigation test renders all 114 chapters with synthetic approvals. Al-Fatihah and At-Tawbah retain their original first numbered verse.

The staged controller registers only the hubs. The changed paths avoid the direct production deployment workflows. The code-only merge uses the Dev release opt-out.

## SEO-03 approved-content adapters (#165)

Two independent engineering agents reviewed draft head 92bf7bd against main 5ecdb2f. They identified the missing Names section visibility check, explicit null values inheriting publication and access defaults, and loss of Arabic identity or transliteration on the localized Names pages. They also flagged incomplete validation of unsupported adhkar input shapes.

The revision follows the published Names visibility control, rejects malformed supplied fields, preserves both Names identity fields in the localized approval digest, and tests revocation with unchanged prior approvals. The staged HTTP test checks both locale trees and the sitemap index for disabled catalogs.

The code-only merge requires re-review and passing CI. Catalog runtime registration remains disabled pending documented editorial approval and web rights. Use the existing Dev release opt-out on the merge commit to keep Hostinger deployment pending.

## SEO-01 public web foundation (#161)

An independent engineering agent reviewed head 2dde1a3 against main 6b2cfb1. The core tests passed. The reviewer found that invisible-only Unicode text could earn sitemap eligibility and that the slashless form could exceed the canonical length limit. The revision adds canonical-length and visible-text checks with regression fixtures.

The rollout review also found that successful main CI can publish a Dev APK to the live Hostinger update channel. The revision adds a release-only opt-out to use on both SEO merge commits. Direct Hostinger workflow path filters exclude these PRs. Final merge eligibility follows independent re-review and GitHub checks on the updated head.

## SEO-02 staged public site (#162)

A second engineering agent reviewed head 47fa26b. The registry, sitemap load test and HTTP tests passed. The reviewer identified that nested child sitemaps could not list URLs in the separate locale trees under the sitemap location rules. The revision emits and serves root-level child XML. The [SEO-01 release guard](#seo-01-public-web-foundation-161) also applies to this merge.

## P05H-16 / P05H-17 review checklist (SunnahSource, PR 8; review fixes)

Status: **open**. Drafts only; nothing imported, approved or published.

### Must verify (engineering)
- [ ] No key or key-shaped text in any tracked file, commit, workflow or log; `.env.example` has names only; the guard fails on key-shaped text without printing it; public coverage files contain counts and numbers only.
- [ ] The key travels only in `X-API-Key`, to an allowed https host; a redirect stops the run; the answer's final address is checked; data files are owner-only.
- [ ] 401/403/429/451 stop the run; requests are spaced; a checkpoint with a wrong SHA-256, another page size or a changed book size is refused; a sample never mixes with a full download.
- [ ] No chapter is invented; a hadith without a heading sits under its book; Nawawi 40 / Riyad use their existing ids and are only compared; `hisn` never produces an edition; an edition and an import are impossible without `SUNNAHSOURCE_TERMS_REF`.
- [ ] Stable ids never change (`--ids`); merge keeps attribution and wording of an edition; versions are compared numerically; verse numbers are bounded by the surah.

### Must verify (owner / scholarly)
- [ ] The vendor's written terms are recorded privately and `SUNNAHSOURCE_TERMS_REF` is set only then; the operator is clarified; Umdat al-Ahkam availability; why Ahmad has 1,374 records.
- [ ] Which Riyad numbering matches the printed book (the encyclopedia's 457–855 are +1 against SunnahSource); the 4 absent numbers and 17 missing English texts taken from SunnahSource only after review.
- [ ] The Nawawi 40 wording differences (the 16 first); the 132 ambiguous Riyad sections assigned by a reviewer; the 14 unattached blocks.
- [ ] The keys pasted in a chat are rotated if that chat may be shared.

## P05H-04h review checklist (Riyad as-Salihin; PRs #131–#137)

Status: **open**. Drafts only; nothing approved or published.

### Must verify (engineering)
- [ ] `match_book.py` links only identical text with no narrator/takhrij difference; a formatting-only or similar text is never linked.
- [ ] `hadithMergeEntries`/`hadithMergeRecord`: no import drops another book's or another chapter's link, blanks documented data, or changes a protected wording; removal needs an owner or reviewer.
- [ ] No real content in the public repository (`tool/check_private_content.py`); the files already in history are on the allow-list pending the owner's decisions.
- [ ] The extractor stops on 401/403/429/451 and never works around a restriction.

### Must verify (scholarly reviewer)
- [ ] Each Riyad hadith's text, narrator and takhrij against a printed edition; the numbers absent from the site (1208, 1569, 1613, 1793) and the two repaired printed slips (326, 1134).
- [ ] The 81 repeat-candidate groups; the 35 HadeethEnc candidates; shared guidance sections attached to every hadith of a run.
- [ ] Explanations, word meanings and benefits (Arabic and English); the 9 hadiths without English; chapters 300 and 349 (differing chapter numbers).

### Must verify (owner)
- [ ] Riyad approval scope (`B-RS-1`) and its private filing; HadeethEnc scope for a public repository (`P05H-01b`); backup, removal and history/visibility decisions for the Forty files (`P05H-14`).

## P05H-04 review checklist (remaining collections, PR 7a)

Status: **open**. Analysis only.

### Must verify
- [ ] `docs/content/hadith/collections/structure_analysis.md` is right: HadeethEnc's files give no book order, chapters or numbering for the five books.
- [ ] `match_book.py` links on whole-text equality only; nothing is linked by opening words or similarity.
- [ ] No hadith wording was added to the public repository (`P05H-01b`).

### Owner decisions needed
- [ ] The reference edition for each book, and an authorized structured source for it (`P05H-04h`–`P05H-04l`).
- [ ] Written confirmation of whether HadeethEnc's approval allows content files in a public repository (`P05H-01b`).

## P05H-10 / P05H-11 review checklist (learning and integrations, PR 6)

Status: **approved for merge** (ChatGPT, head f78387c, 2026-11-30); device and scholarly checks stay open.

### Must verify
- [ ] Hadith of the day shows only installed, published hadiths, and is the same on two devices on the same day (`domain/hadith_day.dart`).
- [ ] Review gaps and forgetting behave as described in `domain/hadith_review.dart`; user progress survives removing a package.
- [ ] The reminder is off by default and its link opens the right hadith (`reminder_plan.dart`).
- [ ] A removed or uninstalled hadith never crashes the adhkar, fiqh or deep-link paths.
- [ ] `hadithStableId` in the fiqh evidence locator is validated server-side and does not accept free text.
- [ ] No quiz or memorization question is shown without reviewer approval (none exist yet).
- [ ] On a device: notification delivery, RTL/LTR, light/dark, TalkBack, large text on the day card, learning page and recall screen.

### Re-review after the fixes (PR 6)
- [ ] Every complete cycle contains each hadith once (`hadith_day_review_test.dart`), including the 2028-08-24 case.
- [ ] The card, review count and learning page change together at midnight and on resume.
- [ ] A version 1 user database upgrades without losing favorites, bookmarks, reading progress or existing review dates, and old learning/memorized rows get a review date.
- [ ] A review date never shows the previous day.
- [ ] Recall: no double save, no advance on a failed save, no «unavailable» while loading.

### Known gaps (tracked as separate TRACKER rows)
- Companions' stories link: `P05H-11a`, blocked (no stable-id module; ids only, never names).
- Links inside articles and lessons: `P05H-11b`; only the https app link exists.
- Reviewed quizzes `P05H-10a`; device offline, notifications and accessibility checks `P05H-12a–c`.

### Findings
_None yet._

---

## P05H-04 review checklist (Nawawi's Forty, PR 5)

Status: **open**. Content is draft; nothing approved or published.

### Must verify (scholarly reviewer)
- [ ] The numbering 1–42 and the edition the book follows.
- [ ] For each hadith: the Arabic text, the narrator named in it, and the takhrij against the printed text. Especially the 16 marked «لفظ يُطابَق مع المطبوع» in the report.
- [ ] Each grade, and add the scholar's name where the publisher gives none.
- [ ] Explanations and benefits are acceptable to publish.
- [ ] The English translation (language reviewer).

### Must verify (owner)
- [ ] Keep the HadeethEnc approval email outside the public repository (`P05H-04g`) and record only its date and sender in the register; confirm its scope matches `docs/hadith/SOURCES_AND_LICENSES.md`.
- [ ] Report to HadeethEnc the cut-off English takhrij and the placeholder word meanings (condition 5).

### Findings
_None yet._

---

## P05H-07 / P05H-08 review checklist (hadith encyclopedia PR 4)

Status: **open**, draft PR from `ccr-1ed39e4a-7x39w5-app` (stacked on #127).

### Must verify
- [ ] On a device: RTL and LTR, light and dark, TalkBack, large text. Check the book page, the hadith page, search and downloads.
- [ ] The old topic flow, HadeethEnc reader, favorites list, copy and share still work for a user with no installed book.
- [ ] A hadith page never shows an empty heading or an invented field when the record lacks it.
- [ ] The credit line names the publisher and the version of the source that really supplied the translation, explanation, benefits or word meanings.
- [ ] Favorites made before this build still appear, and favoriting an installed HadeethEnc hadith writes `hadith.favorites.v1`.
- [ ] Arabic wording of the 56 new strings (reviewer for AR; reviewer for EN).

### Should review
- [ ] Highlighting of attached particles and prefixes against real text.
- [ ] Whether search should also offer separate narrator, topic and source filters.

### Findings
_None yet._

---

## P05H-05 / P05H-06 review checklist (hadith encyclopedia PR 3)

Status: **open**, draft PR from `ccr-1ed39e4a-7x39w5-admin` (stacked on #126).

### Must verify
- [ ] No MCP tool can approve, publish, withdraw, roll back, register a source, set a licence or build packages (`hosting/admin/hadith-agent.php`, `hadith_agent_test.php`).
- [ ] An AI-saved edit of a published hadith leaves users on the reviewed revision.
- [ ] Editors cannot approve, publish, register sources or build packages; reviewers and owners can.
- [ ] A source that is not `redistribution: allowed` blocks publication and package builds.
- [ ] Imported wording whose licence forbids modification is rejected on manual edit.
- [ ] CSRF, confirmation boxes and escaping on the new forms (`hadith-admin-view.php`).
- [ ] Merge deploys `hosting/admin/**` through the Hostinger workflow: confirm the health checks still pass and that `?feed=hadith-manifest` is 404 until a package is built.
- [ ] In a browser: RTL layout, the JSON editors, bulk steps and the import preview.

### Should review
- [ ] `hadithTx` depth tracking with savepoints (`hadith-storage.php`).
- [ ] The publication gates against `docs/hadith/REVIEW_POLICY.md`.

### Findings
_None yet._

---

## P05H-02 / P05H-03 review checklist (hadith encyclopedia PR 2)

Status: **open**, draft PR from `ccr-1ed39e4a-7x39w5-offline` (stacked on #125).

### Must verify
- [ ] CI `build-android` passes with `sqflite` direct and the dev-only `sqlite3` hook set to `source: system`; the APK contains no extra `libsqlite3.so`.
- [ ] An install that fails at any step leaves the previous package version (tests: hash mismatch, corrupt gzip, broken delta).
- [ ] `hadith.favorites.v1` is never deleted or rewritten except by a user toggle.
- [ ] No hadith content is bundled (`assets/hadith/packages/index.json` is empty).
- [ ] On a device: upgrade with existing favorites, then airplane mode.

### Should review
- [ ] Search ranking weights and the 500-match window in `hadith_content_store.dart`.
- [ ] Package format in `docs/hadith/OFFLINE_PACKAGES.md` before the server side (PR 3) is built.

### Findings
_None yet._

---

## P05H-01 / P05H-09 review checklist (hadith encyclopedia PR 1)

Status: **open**, draft PR from `ccr-1ed39e4a-7x39w5`.

### Must verify
- [ ] The seven HadeethEnc conditions in `docs/hadith/SOURCES_AND_LICENSES.md` match the publisher's current download modal (ar and en).
- [ ] The credit line under the explanation and translation is visible but secondary, in Arabic and English, light and dark.
- [ ] Share/copy text: narration + takhrij, no publisher link; English share adds "Translation: HadeethEnc.com".
- [ ] `readHadithGrade`: «غير صحيح», "not authentic", «إسناده صحيح» and «متفق عليه» never show the authentic colour.
- [ ] No hadith content, numbering or grading was added or changed.

### Should review
- [ ] Phrase table in `hadith_grade.dart` against the grade wordings actually published by HadeethEnc (ar/en).
- [ ] Data schema covers multiple books, numbering per edition, multiple gradings with scholar, provenance per field.

### Findings
_None yet._

---

## 2026-11-22 — P00-04 design and P00-10 reference assessment
- P00-04 / PR #20: 14 new SVG source wireframes (7 × AR/EN) and a route/RTL/gating contract. Existing visual identity and existing Flutter screens were not modified. Static source validator, Flutter analyze/tests, and APK build passed on head `ffd2071` (CI 45042566520). This closes the *design source handoff* only; no on-device UI test or product content availability is inferred.
- P00-10 / PR #22: Egypt ESA 2026-11-22 expected values are source-transcribed, not generated by the app, and a Python checker verifies formats and IANA DST transitions. **Do not mark P00-10 DONE** until Dubai and Abu Dhabi expected times are obtained directly from official dated timetables, parameter matching is documented, and numerical prayer calculation tests pass.


Reviewers should post actionable findings with file paths, severity and suggested fix. No tests or runtime validation are claimed for documentation-only changes.

## P00-11 / MHD-008 review checklist (dev update channel)

Status: **PR #6 merged**, technical source review done; pending secrets and on-device Obtainium release/update verification.

- [ ] `.github/workflows/dev-release.yml` runs only after a **successful** `Mobile CI` for a **push** to `main` (never for PRs), or on manual dispatch; no CI checks are duplicated.
- [ ] Signing secrets are only read from `secrets.*`; the keystore is written to `$RUNNER_TEMP` and removed; nothing key-related is committed (gitleaks green).
- [ ] A dev build without signing variables fails (`build.gradle.kts`); local and CI debug builds are unchanged.
- [ ] Published APK: app id `…madaralhuda.dev`, versionName `x.y.z-dev.N`, **no permissions** in the merged manifest.
- [ ] Release cleanup only deletes `vX.Y.Z-dev.N` tags, keeps 10.
- [ ] Owner has added the 3 secrets; first run after merge publishes a prerelease; Obtainium installs and later updates it in place.

---

## P00-09 / MHD-007 review checklist (QA rules & DoD)

Status: **PR #5 merged**; P00-09 DONE. Manual device testing described by this document remains Phase 0 / P00-06 work.

- [ ] `plan/DEFINITION_OF_DONE.md` matches `plan/WORKFLOW.md`, `TEST_STRATEGY.md` and `docs/CONTENT_GOVERNANCE.md` (no contradictions).
- [ ] The religious-content gate (§2.3) is strict enough, and the scholarly/language review requirements are correct.
- [ ] §3 only *references* the existing CI jobs (no duplicated checks); job names match `.github/workflows/mobile-ci.yml`.
- [ ] `.github/pull_request_template.md` renders on a new PR and is practical to fill in.
- [ ] `docs/QA_CHECKLIST.md` steps are executable on an emulator; Phase 0 gate 1 sign-off table is usable.
- [ ] Owner action noted: branch protection on `main` requiring the three CI checks + 1 review.

### Findings
_None recorded yet._

---

## P00-06 / MHD-001 review checklist (Flutter skeleton)

Status: **PR #4 merged after technical re-review**; on-device AR/EN, TalkBack and language-copy review remain open. Implementation notes: [IMPLEMENTATION.md](IMPLEMENTATION.md).

### Must verify
- [ ] Mobile CI is green on the PR (secrets & policy, analyze/test, Android debug build).
- [ ] `flutter analyze --fatal-infos` and `flutter test` pass locally (`apps/mobile`).
- [ ] Debug APK installs and opens on an emulator/device **in Arabic and English** (Phase 0 gate 1 — not yet done by the coding agent).
- [ ] No religious text anywhere: no verses, hadith, tafsir, rulings, adhkar or prayer times (grep ARB files; open every section).
- [ ] Every section screen shows a gated status panel; `test/core/content_gating_test.dart` allow-list is empty.
- [ ] Arabic copy reads naturally and is accurate (language review), especially status messages.
- [ ] No network/location permission in `android/app/src/main/AndroidManifest.xml`; no login required.
- [ ] No API keys, keystores, ad/analytics SDKs (`tool/policy_checks.sh`, gitleaks).
- [ ] Dependencies pinned exactly; `pubspec.lock` committed.

### Should review
- [ ] Provisional brand items are clearly labelled provisional (icon, font, palette, app ID).
- [ ] Decisions D-12…D-16 in `plan/DECISIONS.md` are acceptable to the owner.
- [ ] Storage contracts in `features/quran/domain/quran_storage_contracts.dart` fit the data model (edition-aware references).
- [ ] TalkBack spot-check of navigation and Settings.

### Findings
| # | Severity | Source | Finding | Status |
|---|---|---|---|---|
| 1 | **Blocking** | ChatGPT review ([comment](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/4#issuecomment-7008108058)) | `SettingsController` overlapping async writes: whole-object rollback loses successful changes; same-field writes can persist out of order; schema-marker failure after a value write causes a UI/disk mismatch | **Fixed, technically re-reviewed, and merged.** Serialized and coalesced writes, field-scoped rollback to the last persisted value, marker written first. 12 deterministic regression tests; the old code fails the review-scenario test. See IMPLEMENTATION.md |
| 2 | Info | ChatGPT review | Device/emulator, TalkBack, final Arabic copy and final brand still open | Open (documented) |

---

## Foundation review checklist
- [ ] Product choices accurately recorded.
- [ ] Content sources and licenses marked pending until verified.
- [ ] Architecture separates immutable Quran text from mutable data, audio and translations.
- [ ] Guest-mode privacy and fiqh editorial gating represented.
- [ ] PR contains only planned documentation changes and no credentials.

---

## Phase 0 design reconciliation (2026-11-19)
- P00-05: [PR #14](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/14) merged, all three CI jobs succeeded; ADR, ERD and static RLS design accepted as design baseline under owner delegation. Not a Supabase migration or live authorization test.
- P00-03: [PR #16](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/16) merged after brand-validator, Flutter and Android build jobs succeeded. Editing master SVG and Android resources available; outstanding visual owner approval and official trademark/store/name check are explicit blockers to `DONE`.
