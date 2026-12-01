# Phase 05 (Hadith) — Hadith Encyclopedia & Offline Independence — موسوعة الحديث النبوي

**Phase goal:** تطوير قسم الحديث الحالي (لا قسم جديد) إلى موسوعة ثنائية اللغة تعمل دون إنترنت بعد تثبيت حزم البيانات، وتدار من لوحة مدار الهدى، دون اعتماد تشغيلي على API خارجي، ومع حفظ المفضلة وبيانات المستخدم.
**Live status:** [TRACKER.md](TRACKER.md#hadith-encyclopedia--موسوعة-الحديث)

> **ملاحظة الترقيم:** ملف `PHASE_05_BETA.md` موجود بالفعل لمرحلة Beta & QA بمعرّفات `P05-xx`. لذلك تستخدم هذه الخطة المعرّفات `P05H-xx`. المهام التي يغطيها `P03-01` و`P03-02` و`P03-03` تبقى تحت معرّفاتها كما تشترط قاعدة TRACKER، وتُربط هنا.

## Deliverables
- مراجعة الوضع الحالي وسجل مصادر وتراخيص لكل مصدر: [docs/hadith/SOURCES_AND_LICENSES.md](../docs/hadith/SOURCES_AND_LICENSES.md)
- معمارية ومخطط بيانات وترحيل موثّق: [ARCHITECTURE](../docs/hadith/ARCHITECTURE.md) · [DATA_SCHEMA](../docs/hadith/DATA_SCHEMA.md) · [MIGRATION](../docs/hadith/MIGRATION.md)
- سياسة مراجعة ونشر: [REVIEW_POLICY](../docs/hadith/REVIEW_POLICY.md)
- قاعدة محلية وHadithRepository وحزم بيانات مع SHA-256 وتحديث ذري: [OFFLINE_PACKAGES](../docs/hadith/OFFLINE_PACKAGES.md) · [IMPORT_GUIDE](../docs/hadith/IMPORT_GUIDE.md) · [QA_REPORT](../docs/hadith/QA_REPORT.md)
- لوحة إدارة وأدوات MCP للحديث: [ADMIN_GUIDE](../docs/hadith/ADMIN_GUIDE.md) · [IMPORT_GUIDE](../docs/hadith/IMPORT_GUIDE.md)
- واجهة الموسوعة والبحث المتقدم
- الأربعون النووية كأول مجموعة مكتملة ومعتمدة
- التعلم والحفظ والربط مع الأقسام الأخرى

## Pull requests

| PR | Scope | Tasks | Status |
|---|---|---|---|
| PR 1 | Audit, architecture, licensing, grading fix | P05H-01, P05H-02 (design), P05H-09 | `REVIEW` — [#125](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/125) |
| PR 2 | Offline repository & data packages | P05H-02 (code), P05H-03, P05H-08 (index) | `REVIEW` |
| PR 3 | Admin & MCP tools | P05H-05, P05H-06 | `REVIEW` |
| PR 4 | Mobile encyclopedia & search | P05H-07, P05H-08 | `REVIEW` |
| PR 5 | First collection (Nawawi 40) | P05H-04 | `REVIEW` (drafts ready; scholarly review pending) |
| PR 6 | Learning & integrations | P05H-10, P05H-11 | `REVIEW` (companions link and quizzes not done) |
| PR 7a (#131) | Remaining collections: source analysis, coverage reports, strict matcher with chapters, repeats, limits, provenance | P05H-04 | `REVIEW` (fixes after review) |
| PR 7b (#132) | Additive merge by entry identity, metadata preserved, multi-book tests, scale, release readiness | P05H-12, P05H-13 | `REVIEW` (fixes after review) |
| PR 7c (#133) | Real content kept out of the public repository | P05H-14 | `REVIEW` (owner approvals pending) |
| PR 7d (#134) | Riyad as-Salihin extraction engine and first full run | P05H-04h | `REVIEW` |
| PR 7e (#135) | Riyad as-Salihin offline support in the app | P05H-04h, P05H-12f | `REVIEW` |
| PR 7f (#136) | Structured editor, content filters, MCP read tools | P05H-15 | `REVIEW` |
| PR 7g (#137) | Source evaluation and editorial collection worksheets | P05H-04i–l | `REVIEW` |
| PR 7h | Final readiness: docs, QA, tracker | P05H-12, P05H-13 | `REVIEW` |
| PR 8 (#139) | SunnahSource adapter on the real API, private download of 18 collections, coverage and comparison reports, review fixes for #131–#138 | P05H-16, P05H-16a–h, P05H-17 | `REVIEW` (import blocked on the vendor's written terms) |

## Detailed tasks & acceptance criteria

| Task ID | Task | Acceptance evidence | Dependencies |
|---|---|---|---|
| `P05H-01` | Sources & licensing (extends `P03-01`) | سجل لكل مصدر بالحقول المطلوبة، وإيقاف أي مصدر غير واضح الترخيص | — |
| `P05H-02` | Hadith data architecture (extends `P03-02`) | مخطط يدعم تعدد الكتب والروايات والدرجات، وSchema versioning وMigrations مختبرة | P05H-01 |
| `P05H-03` | Offline hadith repository & packages | قراءة محلية أولًا، SHA-256، تحديث ذري، استئناف التنزيل، حذف حزمة دون فقد بيانات المستخدم | P05H-02 |
| `P05H-04` | Hadith collections | الأعداد تُحسب من البيانات المعتمدة فقط؛ الأربعون النووية 42 حديثًا مع تقرير تغطية | P05H-03, P05H-05 |
| `P05H-05` | Admin panel: Hadith Encyclopedia | كتب وأبواب وأحاديث ومصادر واستيراد/تصدير بمراحل المعاينة والمراجعة، ولا نشر تلقائي | P05H-02 |
| `P05H-06` | MCP / AI content tools | أدوات `hadith_*` بلا اعتماد أو نشر، مع Revision tokens واختبارات | P05H-05 |
| `P05H-07` | Mobile UI & UX | الصفحة الرئيسية وصفحة الكتاب وصفحة الحديث، RTL/LTR وليلي/نهاري، دون محتوى وهمي | P05H-03 |
| `P05H-08` | Advanced search (extends `P03-03`) | بحث عربي دون تشكيل وتوحيد الهمزات، إنجليزي، جزئي، ترتيب بالصلة، فلاتر، Pagination | P05H-03 |
| `P05H-09` | Grading bug fix | لا تصنيف بـ contains؛ «غير صحيح» و«إسناده صحيح» و«متفق عليه» لا تظهر كدرجة صحيح؛ اختبارات عربية وإنجليزية | — |
| `P05H-10` | Learning & memorization | حديث اليوم دون إنترنت، تقدم القراءة، الحفظ والمراجعة؛ لا أسئلة غير مراجعة | P05H-07 |
| `P05H-11` | Cross-module integration | روابط بـ Stable IDs للصحابة والفقه والأذكار والمقالات، والروابط المفقودة لا تكسر الصفحات | P05H-07 |
| `P05H-12` | Security & QA | الاختبارات المطلوبة في §15 من الخطة، اختبار أداء بعشرات الآلاف، واختبار وضع الطيران على جهاز | P05H-03..P05H-11 |
| `P05H-13` | Release readiness | CI ناجح، Release notes بالعربية والإنجليزية، ملفات لوحة التحكم جاهزة | P05H-12 |

## Attribution rule (owner decision, 2026-11-30)
- خانة «المصدر / التخريج» في صفحة الحديث تعرض المصادر الأصلية فقط (البخاري، مسلم، ...).
- لا يظهر اسم موقع الموسوعة مصدرًا للحديث، ولا يوضع رابطه في نص النسخ والمشاركة.
- يظهر سطر صغير خافت تحت الشرح والفوائد ومعاني الكلمات والترجمة يذكر «موسوعة الأحاديث النبوية (HadeethEnc.com)»، لأن شروط النشر لديها تشترط ذكر الناشر والمصدر بوضوح. يُذكر رقم الإصدار متى عُرف من حزمة البيانات.

## QA and validation
- لا يظهر حديث أو درجة بلا مصدر ومن حكم عليها متى توفّر ذلك.
- لا ينشر محتوى من مصدر حالته BLOCKED أو غير مصرح بإعادة توزيعه.
- المفضلة والتقدم محفوظان عبر التحديث والترحيل وحذف الحزم.
- نجاح Unit tests وحده لا يثبت الترحيل؛ يلزم اختبار على جهاز في وضع الطيران.

## Exit gate
جميع بنود Definition of Done في طلب المرحلة متحققة، والأربعون النووية معتمدة من مراجع شرعي باسم وتاريخ، ولا محتوى وهمي أو غير مرخص منشور.

## Handoff
تُسجّل كل مرحلة في `AI_BRIDGE/IMPLEMENTATION.md` (ما نُفّذ، الملفات، القرارات، الاختبارات التي شُغّلت فعلًا، الموانع، روابط PRs) وتُحدّث `TRACKER.md`.

**مهم:** وجود المحتوى مجانًا على الإنترنت لا يعني أنه مرخّص لإعادة التوزيع. الذكاء الاصطناعي لا يقوم مقام المراجع الشرعي.
