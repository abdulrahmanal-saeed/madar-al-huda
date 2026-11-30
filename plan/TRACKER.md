# Tracker — مصدر الحقيقة لحالة العمل

**Snapshot بتاريخ 2026-11-23:** 60 مهمة، 6 DONE، 3 REVIEW، 15 IN_PROGRESS، 6 BLOCKED، 29 TODO، 1 DEFERRED.

**Status:** `TODO` · `IN_PROGRESS` · `BLOCKED` · `REVIEW` · `DONE` · `DEFERRED` · `CANCELLED`.

**قاعدة:** `DONE` فقط بعد كود/محتوى صحيح، اختبارات مثبتة، مراجعة لازمة، Merge ورابط Evidence. لا يعتبر دمج docs تشغيلًا للتطبيق.

## Summary
- [Phase 00 — Foundation](PHASE_00_FOUNDATION.md): **IN_PROGRESS**, 11 tasks
- [Phase 01 — Quran & Prayer MVP](PHASE_01_QURAN_MVP.md): **IN_PROGRESS**, 9 tasks
- [Phase 02 — Worship & Daily Journey](PHASE_02_WORSHIP.md): **IN_PROGRESS**, 9 tasks
- [Phase 03 — Hadith & Fiqh](PHASE_03_HADITH_FIQH.md): **IN_PROGRESS**, 8 tasks
- [Phase 04 — Academy & CMS](PHASE_04_ACADEMY.md): **TODO**, 8 tasks
- [Phase 05 — Beta & QA](PHASE_05_BETA.md): **TODO**, 8 tasks
- [Phase 06 — Android Release & iOS](PHASE_06_RELEASE.md): **TODO**, 7 tasks
- [Phase 05 (Hadith) — Hadith Encyclopedia](PHASE_05_HADITH_ENCYCLOPEDIA.md): **IN_PROGRESS**, 13 tasks (`P05H-xx`; extends P03-01/02/03)

## Phase 00 — Foundation — التأسيس وتجهيز المنتج

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P00-01` | تثبيت قرارات المنتج والاسم | `DONE` | — | PR #1 |
| `P00-02` | دمج مستندات التأسيس على main | `DONE` | P00-01 | PR #1 |
| `P00-03` | اعتماد الهوية واسم المنتج بصريًا | `DONE` | P00-01 | [Issue #15](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/15) · [PR #16 merged](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/16): original editable SVG icon/wordmarks, Android adaptive + monochrome vectors, five legacy PNG densities, tokens and CI check. **Owner approved existing name and logo on 2026-11-22; no redesign.** Legal trademark/store/package verification is separate [R-10 / Issue #19](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/19) before Play publication; NOT claimed cleared. |
| `P00-04` | Wireframes عربية وإنجليزية | `DONE` | P00-03 | [Issue #18](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/18) · [14 AR/EN SVG wireframes](../docs/ux/README.md), mapped to existing routes, without duplicate logo or Home; [PR #20](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/20) **merged**, 3 green CI jobs on head ffd2071, including XML/source validation. This is a design handoff, not implemented future P01 UI. |
| `P00-05` | اعتماد ERD والمعمارية وRLS | `DONE` | P00-01 | [Issue #13](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/13) · architecture ADR, ERD, RLS matrix, SQL reference blueprint, threat model in `docs/architecture/`; [PR #14](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/14) **merged** with three green CI jobs. Engineering architecture baseline delegated for completion by owner; database design only, not deployed; later SQL migrations and role tests remain separate implementation gates |
| `P00-06` | Flutter skeleton + Android CI | `REVIEW` | P00-03,P00-05 | Issue #2 / MHD-001 · branch `claude/serene-galileo-f2ia01` · [PR #4](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/4) **merged**. الاختبارات الآلية ناجحة؛ اختبار Android على جهاز/محاكي بالعربية والإنجليزية، ومراجعة TalkBack والنص العربي لا تزال مطلوبة قبل إغلاق المهمة. بُني على Tokens وهوية **مؤقتة** ومعمارية **مقترحة** بقرار المالك حتى لا تتعطل الهندسة؛ لا يثبّت شيئًا من P00-03/P00-05 (D-16). |
| `P00-07` | تحقيق حقوق مصادر المصحف والتفسير والصوت | `BLOCKED` | P00-01 | [Issue #26](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/26) · [سجل المصادر](../docs/CONTENT_SOURCES.md). R-01: Tanzil مثبت في فرع [PR #28](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/28) ببصمة و114 سورة و6236 آية. Quran Foundation Production يعمل للتفسير 14 و15 والتلاوة 159. مراجعة الإصدارات وحقوق العرض النهائية مفتوحة. |
| `P00-08` | تعيين مراجع شرعي مؤهل للفقه | `BLOCKED` | P00-01 | R-02 / D-21: المالك اختار مراجعة التطبيق كاملًا في النهاية. اسم المراجع والاعتماد مطلوبان في مرحلة الإطلاق، والتنفيذ والاختبار التقني يبدأان بالتوازي. |
| `P00-09` | قواعد QA وDefinition of Done | `DONE` | P00-05 | branch `phase-00/p00-09-qa-dod` · [PR #5](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/5) **merged**; وثائق DoD وQA وقالب PR دُمجت بعد مراجعة الكود ونجاح CI — [DEFINITION_OF_DONE.md](DEFINITION_OF_DONE.md)، [QA_CHECKLIST](../docs/QA_CHECKLIST.md)، PR template. بُني مؤقتًا قبل اعتماد P00-05 بموافقة المالك. |
| `P00-10` | Prayer fixtures للإمارات ومصر | `IN_PROGRESS` | P00-05 | [Issue #21](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/21) · [official reference & timezone pack](../docs/prayer/README.md): Cairo and Alexandria 2026-11-22 ESA source rows plus 2026 DST tests; P01 preview compares Cairo and Alexandria, plus dated federal UAE rows for Dubai and Abu Dhabi and five dates from the IACAD-sponsored calendar. Broader verification and release review remain pending. |
| `P00-11` | قناة تحديث نسخ التطوير (APK موقّع + Obtainium) | `REVIEW` | P00-06 | طلب المالك 2026-11-19 · branch `phase-00/p00-11-dev-updates` · [PR #6](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/6) **merged** · [DEV_UPDATES.md](../docs/DEV_UPDATES.md) · D-17. تم بنجاح نشر أول APK تطوير موقّع في [v0.1.0-dev.2](https://github.com/abdulrahmanal-saeed/madar-al-huda/releases/tag/v0.1.0-dev.2)، وأكد المالك تثبيته واستلامه عبر Obtainium بتاريخ 2026-11-19 ([دليل](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/6#issuecomment-7012989410)). **المتبقي:** إثبات تحديث تلقائي على الجهاز فوق النسخة الحالية؛ الحالة REVIEW وليست DONE. |

## تنفيذ التصميم المحدّث

| الشاشات | التنفيذ | دليل التحقق المتبقي |
|---|---|---|
| الهوية والبداية | ألوان التصميم وخطوطه وشعار المدار لأيقونة Android وشاشة الإهداء. | تثبيت النسخة على هاتف ومراجعة العرض. |
| اليوم والمصحف | بطاقة الصلاة حسب الموقع، استكمال القراءة، دعاء اليوم، والفهرس والصفحات المتصلة والتفسير والتلاوة. | اختبار التلاوة مع قفل الشاشة وTalkBack. |
| الصلاة والقبلة | اختيار مشترك للموقع، وحساب العصر، والعدّ التنازلي، وقرص البوصلة مع حالة غياب الحساس. Mobile CI يختبر فتح الشاشتين وإعداد الموقع بإعدادات Dev الموقّعة. | التدوير والمعايرة على هاتف، ومراجعة عينات المواقيت وفق P00-10. |
| الورد والأذكار | الورد اليومي للقرآن والأقسام الخمسة للأذكار والأدعية بالعربية والإنجليزية. Mobile CI يختبر الشاشات وحفظ تقدم الورد بإعدادات Dev الموقّعة. | تدقيق المحتوى واختبار التقدم على هاتف وفق D-21. |
| المكتبة والحديث والإذاعة | المكتبة تفتح المصادر الفعلية، وشاشة الحديث والمفضلة، وتشغيل إذاعة القاهرة من المشغّل الأصلي في نسخة التجربة المهيأة. | مراجعة المحتوى غير المنشور، وتجربة الإذاعة مع قفل الشاشة وتوثيق الإتاحة للنشر. |

## Phase 01 — Quran & Prayer MVP — المصحف والصلاة والقبلة

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P01-01` | نص المصحف والآيات immutable | `REVIEW` | P00-07,P00-06 | [PR #28](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/28) · نص Tanzil Uthmani 1.1 وبياناته مثبتان بالبصمة، والمراجعة النهائية مفتوحة. [CI على كود المصحف](https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/45081381574). |
| `P01-02` | القارئ والفهرسة والتنقل | `IN_PROGRESS` | P01-01 | [PR #28](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/28): 604 صفحات مصحف متصلة وفهارس السور والأجزاء والأحزاب والصفحات وتحويل المسارات القديمة. المراجعة البصرية على جهاز مفتوحة. التصميم: فهرس مستقل داخل القارئ، وبحث ظاهر، وبيانات الجزء والحزب والصفحة. |
| `P01-03` | بحث وعلامات وآخر موضع | `IN_PROGRESS` | P01-01 | [PR #28](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/28): بحث محلي بالنص واسم السورة ورقم الآية، علامات مرجعية، واستعادة المؤشر القديم بالإصدار والسورة والآية. التصميم: استكمال القراءة من «اليوم»، وقائمة العلامات، ورقم الصفحة المباشر. |
| `P01-04` | ترجمة معاني القرآن للإنجليزية | `IN_PROGRESS` | P00-07,P01-01 | QuranEnc Rowwad `english_rwwad`: الإصدار المتاح وقت التحقق 1.0.21؛ معنى الآية يظهر عند الطلب في القارئ الإنجليزي مع المصدر والإصدار، والمراجعة النهائية مفتوحة. |
| `P01-05` | تفسير الطبري وابن كثير | `IN_PROGRESS` | P00-07,P01-01 | [PR #28](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/28) · Production أعاد تفسير 112:1 بالعربية من ابن كثير 14 والطبري 15؛ اعتماد العرض واختبار الجهاز مطلوبان. التصميم: لوحة للآية ومصادر التفسير والعلامة والنسخ والمشاركة. |
| `P01-06` | مشغل صوت وتلاوة أولى | `IN_PROGRESS` | P00-07,P00-06 | Production أعاد تلاوة الإخلاص لماهر المعيقلي 159 واستجاب مصدر الصوت 206 audio/mpeg. اختبارات Flutter تغطي ترتيب قائمة التلاوة من السورة المختارة، وتجاوز السور غير المتاحة للقارئ، وانتقال المشغّل إلى التسجيل التالي. اختبار الخلفية على هاتف ومراجعة المصدر مفتوحان. [PR #28](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/28) |
| `P01-07` | صلاة حسب المدينة والموقع | `IN_PROGRESS` | P00-10,P00-06 | [Issue #24](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/24). تشمل النسخة التجريبية الحساب دون اتصال، وخيار العصر، ومواقيت اليوم، والصلاة القادمة في «اليوم». يبدأ إعداد الموقع بعد شاشة البداية على Android ويغذّي «اليوم» والصلاة والقبلة. يبقى اختيار المدينة متاحًا، ويُحفظ تفضيل المصدر محليًا. أدلة المواقيت في [تقرير المقارنة](../docs/prayer/README.md). |
| `P01-08` | القبلة ومعايرة المستشعر | `IN_PROGRESS` | P00-06 | مؤشر البوصلة يحمل علامة الكعبة ويتبع اتجاه القبلة. أضفنا مسارَي احتياط لحساس الدوران على Android. اختبار Flutter يحاكي تغيير الدقة ويؤكد أن التصحيح المغناطيسي يُطلب مرة واحدة للموقع. زاوية المدن الأربع طابقت AlAdhan بفارق أقل من ٠٫٠٠١°. اختبار الحساس وإذن الموقع عند بدء التطبيق على هاتف فعلي مفتوح. [أدلة القبلة](../docs/qibla/README.md) |
| `P01-09` | قبول MVP End-to-End | `TODO` | P01-02,P01-03,P01-04,P01-05,P01-06,P01-07,P01-08 | — |

## Phase 02 — Worship & Daily Journey — الأذكار والدعاء والورد والتلاوات

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P02-01` | الحقوق والتوافر للقراء الثلاثة | `REVIEW` | P00-07,P01-06 | فهرس Yousef Heiba وفهرس الناشر تقاطعا على ١١٤ سورة للبنا و٩٣ لإسلام صبحي. تحقّقنا من تطابق ملفات العينة وإذن MP3Quran للنسخ والاستخدام. ماهر المعيقلي متاح أيضًا من Quran Foundation ومصدر التحميل MP3Quran. [سجل المصادر](../docs/CONTENT_SOURCES.md) |
| `P02-02` | خيارات الصوت المتقدمة | `TODO` | P02-01 | — |
| `P02-03` | مصادر ومراجعة الأذكار والأدعية | `IN_PROGRESS` | P00-07 | [حزمة الأقسام الخمسة بالعربي والإنجليزي](../docs/content/adhkar/README.md): الشاشات التجريبية مرتبطة بـ١٦ ذكرًا يوميًا فريدًا، و١٣٢ فصلًا في فهرس حصن المسلم، و٧ فضائل، و٧٥ دعاءً قرآنيًا. المراجعة النهائية واختبار الهاتف مفتوحان وفق D-21. |
| `P02-04` | العداد والمفضلة وورد الأذكار | `IN_PROGRESS` | P02-03 | الفرع التجريبي يحفظ العداد لكل رواية واختيار مجموعات الورد والمفضلة على الجهاز. [بيانات ورد الأذكار](../apps/mobile/assets/adhkar/catalog.json) تربط الأعداد بمصادرها. اختبار الهاتف مفتوح. شاشات الأذكار الخمس ضمن تبويب مستقل، مع اختصار لأذكار الصباح. |
| `P02-05` | خطة الختم والورد | `IN_PROGRESS` | P01-03 | [PR #29](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/29) مبني على قارئ PR #28. يضبط الورد بالصفحات ويحفظ التقدم محليًا ويفتح الصفحة التالية؛ اختبار الهاتف مفتوح. التصميم: شاشة الورد والهدف والتقدّم والصفحة التالية، وتسجيل الصفحات المتتالية أثناء التمرير. |
| `P02-06` | التنبيهات الاختيارية | `TODO` | P01-07,P02-03 | — |
| `P02-07` | تحميل التلاوات والاستماع دون اتصال | `REVIEW` | P02-01 | تنزيل السورة أو تنزيل كل السور المتاحة للقارئ من MP3Quran، مع تقدم التنزيل وإدارة المحمّلات داخل المصحف. اختبارات Flutter تغطي إدراج 114 سورة للمعيقلي، واستبعاد التحميل الناقص، واختيار الملفات المحلية لتشغيل السور المتتالية. اختبار وضع الطيران على هاتف مفتوح. [سجل الحقوق](../docs/CONTENT_SOURCES.md) |
| `P02-08` | QA العبادة اليومية | `TODO` | P02-04,P02-05,P02-06 | — |
| `P02-09` | إذاعة القرآن الكريم من القاهرة | `IN_PROGRESS` | P01-06 | المصدر: HLS من مشغّل المحطة الرسمي. التشغيل المباشر في نسخة التجربة المهيأة من «اليوم» والمكتبة، بمشغّل خلفية واحد مع التلاوة. اختبارات التطبيق تغطي التشغيل والإيقاف والتبديل والاستعادة بعد فشل الطلب. قفل الشاشة على هاتف وتوثيق الإتاحة للنشر ما زالا مطلوبين. [سجل المصدر](../docs/CONTENT_SOURCES.md) |

## Phase 03 — Hadith & Fiqh — الحديث والفقه للمذاهب الأربعة

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P03-01` | اختيار مصدر الحديث وترخيصه | `IN_PROGRESS` | P00-07 | HadeethEnc أعاد التصنيفات وقائمة الأحاديث وتفاصيل حديث بالعربية والإنجليزية. نسخة Dev تفتح فهرس المصدر، واختبار Flutter بنفس أعلام الإصدار يتحقق من فتحه. مراجعة المحتوى وشروط النشر النهائية مفتوحة. Sunnah.com إضافي ومعلّق على المفتاح وشروط الاستخدام. [سجل المصادر](../docs/CONTENT_SOURCES.md) · 2026-11-30: [سجل مصادر الحديث وتراخيصها](../docs/hadith/SOURCES_AND_LICENSES.md) يقتبس شروط HadeethEnc السبعة (مشروط، وتأكيد نطاق الحفظ دون إنترنت مطلوب كتابيًا)، وموسوعة رياض الصالحين BLOCKED لعدم وجود شروط منشورة (`P05H-01`). |
| `P03-02` | Data model للأحاديث والدرجات | `IN_PROGRESS` | P03-01,P00-05 | واجهة HadeethEnc التجريبية تعرض الهوية والدرجة والعزو والمرجع حيث يوفره المصدر. توحيد أرقام الكتب ومَن حكم على الدرجة وربط Sunnah.com ومراجعة المحتوى ما زالت مفتوحة. التصميم: شاشة المتن العربي والشرح والترجمة والمصدر والدرجة، ومفضلة محلية لمرجع الحديث. · 2026-11-30: [مخطط البيانات](../docs/hadith/DATA_SCHEMA.md) يدعم تعدد الكتب والترقيم والدرجات ومن حكم عليها، وقراءة الدرجة صارت منظمة بلا contains (`P05H-02`, `P05H-09`). |
| `P03-03` | بحث وتصنيف الحديث | `TODO` | P03-02 | يُنفذ ضمن `P05H-08`: فهرس FTS4 في PR 2 وواجهة البحث في PR 4. |
| `P03-04` | بناء مسائل الفقه وتغطية المذاهب | `TODO` | P00-05 | — |
| `P03-05` | إدخال أقوال فقهية مراجعة | `BLOCKED` | P00-08,P03-04 | — |
| `P03-06` | مقارنة المذاهب بدون إجماع وهمي | `TODO` | P03-05 | — |
| `P03-07` | Workflow نشر/تصحيح شرعي | `BLOCKED` | P00-08,P03-02,P03-04 | — |
| `P03-08` | QA الحديث والفقه والأذونات | `TODO` | P03-03,P03-06,P03-07 | — |

## Hadith Encyclopedia — موسوعة الحديث

خطة المرحلة: [PHASE_05_HADITH_ENCYCLOPEDIA.md](PHASE_05_HADITH_ENCYCLOPEDIA.md). المعرّفات `P05H-xx` تمنع التعارض مع `P05-xx` لمرحلة Beta.

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P05H-01` | المصادر والتراخيص | `REVIEW` | — | **2026-11-30: أبلغ المالك بموافقة كتابية من إدارة HadeethEnc على الاستخدام المطلوب (الحفظ دون إنترنت داخل التطبيق المجاني)؛ سُجّلت في السجل وأُغلق المانع B-HE-1، والبريد نفسه خارج المستودع ويُرفق لاحقًا.** [SOURCES_AND_LICENSES](../docs/hadith/SOURCES_AND_LICENSES.md): HadeethEnc مشروط بعدم التعديل وذكر المصدر والإصدار؛ رياض الصالحين BLOCKED. قرار المالك 2026-11-30: «المصدر/التخريج» للمصادر الأصلية فقط، وسطر صغير يذكر الموسوعة تحت الشرح والترجمة. [PR #125](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/125) |
| `P05H-02` | معمارية وقاعدة بيانات الحديث | `REVIEW` | P05H-01 | [ARCHITECTURE](../docs/hadith/ARCHITECTURE.md) · [DATA_SCHEMA](../docs/hadith/DATA_SCHEMA.md) · [MIGRATION](../docs/hadith/MIGRATION.md). PR 2: قاعدتا SQLite (محتوى قابل لإعادة البناء، وبيانات المستخدم منفصلة) مع Migrations مختبرة. |
| `P05H-03` | المستودع المحلي وحزم البيانات | `REVIEW` | P05H-02 | PR 2: `HadithRepository` يقرأ من الجهاز أولًا، وحزم بـ SHA-256 وتثبيت في معاملة واحدة، واستئناف التنزيل، وحزم Delta، وحذف حزمة دون مساس ببيانات المستخدم. 54 اختبارًا جديدًا، و20 ألف سجل تجريبي: تثبيت ~11 ث وبحث ~26 مللي ث. [OFFLINE_PACKAGES](../docs/hadith/OFFLINE_PACKAGES.md) · [QA_REPORT](../docs/hadith/QA_REPORT.md). اختبار وضع الطيران على جهاز مفتوح. |
| `P05H-04` | مجموعات الحديث (الأربعون النووية أولًا) | `IN_PROGRESS` | P05H-03,P05H-05 | PR 5: مسودات الأحاديث الـ42 من ملفات HadeethEnc الرسمية (عربي v1.8.0، إنجليزي v1.25.0) في [docs/content/hadith/nawawi40](../docs/content/hadith/nawawi40/README.md) مع [تقرير التغطية](../docs/content/hadith/nawawi40/coverage_report.md): النص والترجمة والشرح والفوائد والدرجة والتخريج لـ42 من 42، ومعاني الكلمات لحديث واحد (المصدر يضع علامات فارغة)، و16 حديثًا يلزم مطابقة لفظها مع النص المطبوع. اختبارات PHP وDart على المحتوى الحقيقي. **لم يُعتمد ولم يُنشر**: يلزم تسجيل المصدر ثم الاستيراد ثم المراجعة الشرعية (`P00-08`) ثم بناء الحزمة من اللوحة. |
| `P05H-05` | لوحة إدارة موسوعة الحديث | `REVIEW` | P05H-02 | PR 3: قسم «موسوعة الحديث النبوي» في اللوحة: نظرة عامة وتغطية، كتب وأبواب، أحاديث (مسودة ← مراجعة ← اعتماد ← نشر، وسحب، واستعادة إصدار كإصدار جديد)، مصادر وتراخيص، استيراد JSON/CSV/ZIP بمعاينة وتوكن، تصدير، وبناء حزم التطبيق. 5 ملفات اختبار PHP جديدة، واختبار فعلي على `index.php` عبر HTTP. الحقول المحمية والصلاحيات في [ADMIN_GUIDE](../docs/hadith/ADMIN_GUIDE.md). غير منجز: محرر نماذج (التحرير بصيغة JSON)، رفع غلاف، استيراد الملفات الرسمية للموسوعة. |
| `P05H-06` | أدوات MCP للحديث | `REVIEW` | P05H-05 | PR 3: 11 أداة `hadith_*` (قراءة ومعاينة وحفظ مسودات وتصدير وتغطية)، دون أي أداة اعتماد أو نشر أو تغيير ترخيص أو بناء حزم؛ رموز الإصدار تمنع الكتابة فوق تعديل أحدث؛ اختبارات في `hosting/tests/hadith_agent_test.php`. |
| `P05H-07` | واجهة الموسوعة في التطبيق | `IN_PROGRESS` | P05H-03 | PR 4: كتب الحديث المثبتة في الصفحة الرئيسية بأعدادها الفعلية، ومتابعة القراءة، وصفحة الكتاب (المؤلف والوصف والأعداد ونسبة القراءة والأبواب المتداخلة والبحث داخل الكتاب)، وصفحة الحديث (رقمه في الكتاب والراوي والنص والترجمة وكل الدرجات مع من حكم بها وتنبيه الاختلاف والتخريج والشرح والفوائد والكلمات والموضوعات والكتب الأخرى والأحاديث ذات الصلة)، والمفضلة والإشارة المرجعية ومقروء ومحفوظ وحجم الخط والنسخ والمشاركة والإبلاغ عن خطأ، وإدارة التنزيلات بالحجم قبل التنزيل والتحديث والحذف. الحقول الناقصة تُخفى. حديث اليوم والمحفوظات والمراجعة في PR 6. غير منجز: لقطات شاشة وفحص ليلي/نهاري على جهاز. |
| `P05H-08` | البحث المتقدم (يشمل `P03-03`) | `REVIEW` | P05H-03 | PR 2: فهرس FTS4 بحقول مطبّعة منفصلة. PR 4: شاشة البحث (النص والترجمة والعنوان والراوي والكتاب والرقم والشرح والفوائد والموضوعات والمصادر) بتمييز الكلمات المطابقة دون تغيير النص، وفلاتر الكتاب والدرجة والمفضلة، وترقيم النتائج، والبحث داخل كتاب، وفتح البحث من خانة البحث الحالية. فلتر «الراوي» و«الموضوع» و«المصدر» كحقول مستقلة غير منفذ؛ هذه الحقول تُبحث نصيًا. |
| `P05H-09` | إصلاح تصنيف الدرجات | `REVIEW` | — | `domain/hadith_grade.dart` بمطابقة عبارات كاملة، ونفي، وحكم على الإسناد فقط، و«متفق عليه» تخريج لا درجة؛ 47 اختبارًا في `test/features/hadith/hadith_grade_test.dart`. [PR #125](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/125) |
| `P05H-10` | التعلم والحفظ وحديث اليوم | `REVIEW` | P05H-07 | PR 6: حديث اليوم دون إنترنت (دورة مرتبة ثابتة على كل الأجهزة، لا يتكرر حديث قبل أن يظهر كل المثبّت، ولا يتكرر في يومين متتاليين)، وصفحة «التعلّم» (قائمة المقروء والمحفوظ والمراجعات المستحقة)، ومراجعة متباعدة (1 و3 و7 و14 و30 و60 يومًا؛ النسيان يعيد الحديث إلى المستوى 0)، وشاشة استرجاع، وتقدّم القراءة، وتذكير يومي اختياري بحديث اليوم (مطفأ افتراضيًا). التخزين في `user.sqlite` (ترحيل بإضافة أعمدة فقط). غير منجز: اختبارات الحفظ (لا أسئلة قبل اعتماد مراجع)، الصوت، لقطات شاشة وجهاز. اختبارات: `hadith_day_review_test.dart` و`hadith_learning_test.dart`. |
| `P05H-11` | الربط مع الصحابة والفقه والأذكار والمقالات | `IN_PROGRESS` | P05H-07 | PR 6: الأذكار ← الحديث (زر يفتح الحديث المثبّت أو القارئ القديم أو يعرض «غير متاح» دون كسر الصفحة)، والفقه المقارن ← الحديث (الحقل `hadithStableId` في موضع الدليل، ويتحقق منه الخادم)، ورابط عميق `https://quran.abdulrahmanalsaeed.com/app/library/hadith?open=<stableId>` للمقالات والدروس. غير منجز: الصحابة (لا وحدة بمعرّفات ثابتة؛ توجد نقطة ربط للراوي ترجع فارغة)، ولا نوع كتلة روابط داخلية في المقالات والدروس. |
| `P05H-12` | الأمان وضمان الجودة | `TODO` | P05H-03..P05H-11 | — |
| `P05H-13` | جاهزية الإصدار | `TODO` | P05H-12 | — |

## Phase 04 — Academy & CMS — الدروس والقصص والمقالات ولوحة المحتوى

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P04-01` | CMS وأدوار التحرير والمراجعة | `IN_PROGRESS` | P03-07 | تحقّق محليًا من صلاحيات المالك والتحرير والنشر للإدخالات ثنائية اللغة، وقائمة القرّاء المقيدة بالمصادر. [لوحة الإدارة](../docs/learning/ADMIN.md) |
| `P04-02` | مسارات ودروس الفقه والعقيدة والشريعة | `IN_PROGRESS` | P04-01 | إدارة الدرس ومصدره وأقوال الفقه المقارن من لوحة المالك، وعرض المحتوى المنشور في التطبيق. |
| `P04-03` | اختبارات وتقدم المتعلم | `IN_PROGRESS` | P04-02 | إضافة أسئلة اختيار من متعدد باللغتين، والتحقق من حفظ الإجابات الصحيحة في إصدار المكتبة المنشور. |
| `P04-04` | قصص الأنبياء الموثقة | `IN_PROGRESS` | P00-08,P04-01 | فهرس الاستضافة الحي يعرض آدم ١–٦ وإدريس ٠٠٧ بالصوت والفيديو. يلتقط الملفات الجديدة بأسمائها ويدعم التنزيل والقوائم المتتابعة. المراجعة والنشر العام ما زالا مفتوحين. [إضافة السلاسل](../docs/learning/MEDIA.md) |
| `P04-05` | مقالات موثقة ثنائية اللغة | `IN_PROGRESS` | P04-01 | أضيف تحرير المقال والمصدر باللغتين، واختُبر حفظ المسودة ونشرها وحذف المقال. |
| `P04-06` | مقتبسات مجدولة بعد الاعتماد | `TODO` | P02-06,P04-05 | — |
| `P04-07` | مزامنة وتراجع المحتوى | `IN_PROGRESS` | P04-01 | مزامنة فهرس القصص ونسخة الأدعية والأذكار المنشورة مع حفظ آخر نسخة سليمة. تدعم لوحة الإدارة المسودات والنشر واستعادة نسخة سابقة إلى المسودة. [لوحة الإدارة](../docs/learning/ADMIN.md) |
| `P04-08` | QA رحلة التعلم والنشر | `IN_PROGRESS` | P04-02,P04-03,P04-04,P04-05,P04-07 | نجح اختبار PHP المحلي للوحة القائمة وتوسعة المكتبة، ورفع APK موقّع إلى مسودة وعزله حتى النشر، والتحقق من البصمة وملف التنزيل وعزل قنوات الإشعار. |

## Phase 05 — Beta & QA — الأمان والاختبارات والتجربة المغلقة

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P05-01` | تدقيق القرآن والمصادر والتراخيص | `TODO` | P01-09,P02-08,P03-08,P04-08 | — |
| `P05-02` | تدقيق Security وRLS | `TODO` | P04-07 | — |
| `P05-03` | Android Device Matrix | `TODO` | P02-08 | — |
| `P05-04` | Accessibility وRTL/LTR QA | `TODO` | P04-08 | — |
| `P05-05` | أداء وOffline والاتصال | `IN_PROGRESS` | P01-09 | تنزيل ملفات القصص دفعة واحدة، والسور المتاحة لقارئ محدد، وحفظ المحتوى النصي المنشور. تبقى الملفات المكتملة متاحة بعد الانقطاع. |
| `P05-06` | Privacy وStore Data Safety | `TODO` | P05-02 | — |
| `P05-07` | Beta على أجهزة ومستخدمين حقيقيين | `TODO` | P05-01,P05-03,P05-04,P05-05,P05-06 | — |
| `P05-08` | قرار Go/No-Go للإطلاق | `TODO` | P05-07 | — |
| `P05-09` | تسجيل دخول Google اختياري على Android | `IN_PROGRESS` | P05-02 | إعدادات الحساب بالعربي والإنجليزي، وتسجيل الخروج من الجهاز. طلب PKCE الحي وصل إلى شاشة Google، وأعاد اختبار إلغاء التفويض رابط `madar-al-huda://auth/callback` من Supabase. نجحت اختبارات الإعدادات الـ23 و[Mobile CI](https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/45206728254)، وتحققنا من رابط الرجوع وتوقيع APK التجريبي 10. تسجيل الدخول بحساب حقيقي على هاتف Android ما زال ضمن الاختبار. [PR #38](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/38) |

## Phase 06 — Android Release & iOS — النشر والتشغيل والاستعداد لـ iOS

| ID | المهمة | Status | Dependencies | Evidence / Issue |
|---|---|---|---|---|
| `P06-01` | Build AAB وتوقيع التطبيق والمتجر | `TODO` | P05-08 | — |
| `P06-02` | إطلاق تدريجي ورصد الأعطال | `TODO` | P06-01 | — |
| `P06-03` | بلاغات وتصحيح وسحب محتوى | `TODO` | P06-02 | — |
| `P06-04` | متابعة ميزانية وحقوق الاستخدام | `TODO` | P06-02 | — |
| `P06-05` | iOS architecture readiness | `TODO` | P06-02 | — |
| `P06-06` | اختبار وبناء iOS (لاحقًا) | `DEFERRED` | P06-05 | — |
| `P06-07` | Roadmap التحسينات المستقبلية | `TODO` | P06-03,P06-04 | — |


## طريقة تحديث صف
غير حالة مهمة في هذا الملف وأضف Issue/PR/commit في العمود الأخير. عند `BLOCKED` اربطه برقم Risk من [RISKS_AND_BLOCKERS.md](RISKS_AND_BLOCKERS.md). لا تنشئ ID جديدًا لو يوجد بالفعل ID لنفس العمل.

**ربط مهام سابق:** `P00-06` تقابل [MHD-001 / GitHub Issue #2](https://github.com/abdulrahmanal-saeed/madar-al-huda/issues/2)، و`P00-02` مبنية على [PR #1 المدموج](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/1). ملفات `AI_BRIDGE` لتسليم العمل وليست نسخة ثانية من هذا Tracker.
