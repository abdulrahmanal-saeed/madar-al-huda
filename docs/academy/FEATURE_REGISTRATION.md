# Academy — feature registration

Registered with the [feature template](../seo-geo/FEATURE_TEMPLATE.md) as AGENTS.md requires. Status: **designed and partly built, nothing public**. The Academy ships behind an owner switch that is off.

| Item | Decision |
|---|---|
| Feature ID | `academy` (module), `academy-student-data` (private) |
| Access | **Restricted**: no public adapter, route or sitemap membership until a lesson type is registered separately. **Private**: progress, attempts, reflections, review cards and certificates. Private data has no adapter, route or sitemap membership and never leaves the device. |
| SEO / GEO | Not classified for discovery. No public routes exist, so nothing is indexable. Public lesson pages, if the owner asks for them later, need their own registration through `ReviewedCatalog` and `WebApprovals` (approval, rights, hash of the exact text) and the `academy-fixture` pattern in `hosting/tests/public_web_core_test.php`. |
| AR / EN | Both. One stable ID per lesson, shared by the Arabic and English text. A lesson is not complete in one language only: the importer reports parity gaps and review needs both languages signed off. |
| Structured data | None emitted now. A future public lesson would use `LearningResource` (the existing fixture type) with title, language, level, estimated duration and sources from the lesson revision only. No question, answer key or activity data is projected publicly. |
| Source attribution | Every lesson carries evidence records (`<lesson>-E<nn>`: verse, hadith, scholar's statement) with collection or book, locator, edition and rights status. A lesson cannot be approved while a cited source is unverified. |
| Publication | Draft → source verified → scholarly reviewed → language reviewed → approved → published, per exact revision hash, with a named reviewer for each step (docs/CONTENT_GOVERNANCE.md). Passing tests never changes approval. MCP can only write drafts. |
| Withdrawal | A withdrawn lesson leaves the published feed at once. The app drops it, its quiz, cards and downloads on the next sync, keeps the user's own progress, and shows the lesson as withdrawn rather than deleting history. |
| Privacy | Progress is stored on the device only (D-11, privacy policy). No new accounts, analytics or server-side learner records. Final-exam answer keys are never shipped to the app; those exams are graded by a stateless request that stores nothing. Certificates are generated locally and say so. A one-time note (`academy_account_prompt.dart`, Android with Google sign-in available, nobody signed in) tells the learner this and offers the existing Google sign-in; it says that saving progress to an account is not available yet, and signing in sends no Academy data. |
| Sitemap eligibility | None. No `SitemapProvider`. |
| Switch | Owner-only «تشغيل الأكاديمية» in app settings → feed `app.features.academy` (true only), audited. Off by default. |
| Evidence | `apps/mobile/test/features/academy/`, `hosting/tests/academy_*_test.php`. Eligible and forbidden states are tested for each slice as it lands; see the [tracker](IMPLEMENTATION_TRACKER.md). |

## Drive import, media versions, error report and exams (production import fixes)
| Item | Decision |
|---|---|
| Access | **Private**: the «الاستيراد من Drive» tab, error-report downloads and the MCP tools are dashboard/agent only (session + role, or an MCP key). No public adapter, route or sitemap membership. |
| SEO / GEO | Not classified; nothing indexable. |
| AR / EN | Dashboard labels are Arabic; components are tracked per language; a lesson missing one language is «ناقص». |
| Structured data | None. |
| Source attribution | Evidence entries are stored verbatim with their source lines and rights notes; declared and extracted ids are compared. |
| Publication / withdrawal | Unchanged: imports, media choices, exams and grants only write drafts; publication stays the human review flow. Subtitle and media files are served only while their lesson is published. |
| Privacy | Reflection answers stay on the device (only "done" is stored). Exam keys stay server-side and are never returned by any tool or feed. Reviewer notes are admin-only. |
| Sitemap | None. |
