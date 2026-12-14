# Plan Changelog

## 2026-12-14 — Release: unified knowledge and lesson store (PR #317, D-28)
- Merged as `bd7153f` and deployed: hosted admin, web app, development APK `0.1.0-dev.274` (versionCode 274). No Google Play release.
- Before the merge: CI green on `f609554`; database and code backup taken and verified; upgrade rehearsed on a production copy.
- After the deploy: `integrity_check` ok, no foreign-key violations; the same 117 tables with content, relationship and publication counts unchanged; public feeds byte-identical. Only usage and backup logs grew.
- MCP: `hadith_resolve_number` added (215 → 216 tools, none removed). `lessons_*` tools are deployed but stay unregistered until a key is granted through `MADAR_LESSONS_DRAFT_KEY_IDS`.
- Lesson tables are created on first use and do not exist in production yet; no lesson was imported or published.
- PR #311 and #312 closed as merged; #313 closed as contained; #316 left open.
- Seen on the web home page both before and after this release: one uncaught script error in the console. Not investigated.

## 2026-11-22 — P00-07 source evidence
- Documented Tanzil official text v1.1 and verbatim-use, attribution and notice conditions. Exact chosen Quran dataset and hash, translation/tafsir/audio rights remain unverified, so P00-07 remains BLOCKED. Issue #26.


## 2026-11-22 — P01-08 Qibla mathematical foundation
- Added permission-free, offline true-north Qibla bearing calculator and four approximate manual city-centre locations, with deterministic tests and explicit non-unique/invalid-coordinate handling.
- Existing `/worship/qibla` remains gated until verified UI and sensor/calibration/manual fallback; no logo, UI shell or Quran content was rebuilt.
- P01-07 issue created for future method-aware, official-reference-tested prayer calculations; P00-10 UAE dated official expected values remain pending.


## 2026-11-22 — P00-04 bilingual wireframes merged
- PR #20 merged with all 3 CI jobs successful. P00-04 DONE for **design handoff only**, not a claim of implemented reader/player/prayer UI. Existing brand and Home remain unchanged.


## 2026-11-22 — P00-10 official reference groundwork
- Added two date-stamped Egypt Survey Authority prayer-time reference rows (Cairo/Alexandria, 2026-11-22); Dubai/Abu Dhabi official expected values explicitly pending, not invented.
- Added zoneinfo 2026 DST/UTC offset validation in a zero-dependency Python checker; P00-10 stays IN_PROGRESS until all four authorities/calculation comparisons are verified.


## 2026-11-22 — Existing identity approved; nonduplicative P00-04 design handoff
- Owner approved the current name/logo without changes. P00-03 creative identity DONE; official trademark/store clearance tracked separately in R-10 / Issue #19.
- P00-04: 14 source-controlled SVG wireframes (seven screens × Arabic RTL/English LTR), mapped to existing routes and content gates. No alterations to existing brand assets or Home screen. Static checker added to existing CI.


## 2026-11-19 — Phase 0 design reconciliation after PR #14 and #16
- P00-05 architectural design DONE after docs/ERD/RLS blueprint merged; does **not** mean live database or RLS role tests were run.
- P00-03 creative/Android icon assets merged, remains REVIEW for visual owner signoff and official naming/trademark clearance.
- RLS blueprint hardened with expiry-aware content gate; static design contract checker added to policy CI.

## 2026-11-19 — P00-03 brand assets
- Original SVG mark + AR/EN wordmark, native Android vector/mono, 5 PNG sizes, token JSON and CI verification. Creative identity ready for review; trademark and owner signoff not claimed.

## 2026-11-19 — P00-05 architecture baseline proposed
- وثائق ADR/ERD/RLS/Threat model + SQL blueprint مرجعي، دون تشغيل قاعدة بيانات أو إضافة أسرار. الحالة REVIEW لحين المراجعة والدمج.

## 2026-11-19 — Merge reconciliation
- [PR #4](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/4), [PR #5](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/5) و[PR #6](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/6) دُمجت في main بناءً على طلب المالك، بعد مراجعة الفروقات ونتائج CI على رؤوس PRs.
- `P00-09` DONE (التوثيق وقواعد الجودة دُمجت). `P00-06` REVIEW لحين فحص جهاز/محاكي باللغتين وAccessibility/copy. `P00-11` REVIEW لحين تفعيل أسرار توقيع التطوير وتجربة prerelease وتحديث Obtainium.
- لا يُفهم دمج كود التطوير على أنه اكتمال بوابات Phase 00 أو ترخيص نصوص دينية.

## 2026-11-19 — P00-11 dev update channel
- مهمة جديدة `P00-11` بطلب المالك: workflow `dev-release.yml` ينشر APK تطوير موقّع بعد نجاح CI على `main`، والتحديث عبر Obtainium. Phase 00 أصبحت 11 مهمة (المجموع 59). قرار D-17.

## 2026-11-19 — P00-09 QA rules & Definition of Done
- `P00-09` → `REVIEW`: [DEFINITION_OF_DONE.md](DEFINITION_OF_DONE.md) (انتقالات الحالة، قوائم الإنجاز حسب نوع المهمة، بوابات CI الحالية، المراجعات والأدلة، الخطورة)، و`docs/QA_CHECKLIST.md`، و`.github/pull_request_template.md`. لا يضيف CI جديدًا.

## 2026-11-19 — P00-06 implementation
- `P00-06` → `REVIEW`: Flutter skeleton في `apps/mobile` مع AR/EN وRTL/LTR وخمس وجهات تنقل وشاشات أقسام محجوبة المحتوى، وثيمات فاتح/داكن، وتفضيلات محلية، و81 اختبارًا، وGitHub Actions CI.
- قرارات مقترحة جديدة D-12 إلى D-16 في [DECISIONS.md](DECISIONS.md).

## 2026-11-19 — v1.0
- إنشاء خطة شاملة لـ Phase 00 إلى Phase 06، تشمل جميع أقسام التطبيق.
- تتبع 58 مهمة بحالة وتبعيات وشروط قبول وروابط تنفيذ.
- ربط خطة التأسيس المدمجة في PR #1 بأول مهمة Flutter الموجودة في Issue #2.
- الحقوق العلمية والشرعية وحقوق الوسائط موانع فعلية للنشر وليست مفترضة.
- الوضع الأولي: Phase 00 IN_PROGRESS، ولم يُنفَّذ Flutter app بعد.
