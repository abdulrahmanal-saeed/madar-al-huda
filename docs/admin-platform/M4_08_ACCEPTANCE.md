# M4-08 — تكامل M4 واختبارات القبول و GATE-M4

الحالة: `REVIEW` — محلي فقط، غير مرتكب، لا نشر ولا إنتاج ولا هاتف. هذه دفعة تكامل وإثبات وليست مراجعة مستقلة ولا إعلان إغلاق: إغلاق M4 قرار المالك بعد مراجعة مستقلة، ولا بدء لـ M5–M7.

## 1. الحالة التي بُنيت عليها

- الشجرة: `D:\02_Projects\Madar-F1-release-integration`، الفرع `claude/m4-01-academy-foundation`، HEAD `5cafd4de8cff1e69c61aaab7dd8c1d085a43d25b` = `origin/main` (لم يتغيّر؛ كل عمل M4 غير مرتكب). مستودع المصدر `…\madar-al-huda` لم يُمسّ سوى وثائق AI_BRIDGE.
- M2 وM3 وF1 مغلقة بقرار المالك (21 ديسمبر 2026)، ونسخة Play Alpha v5 قيد الاستخدام؛ ميزات الخادم M1–M3 ما زالت معطّلة بقرار المالك، فلا شيء من M4 «حيّ» أصلًا.
- تسليمات الدفعات 01–07 (+ تصحيحات R04 وR05) موجودة في `AI_BRIDGE/ADMIN_UPGRADE_OPENCODE.md`، وناتج كل منها موجود فعلًا في الشجرة (الملفات والاختبارات أدناه تُفحص آليًا بوجودها).

## 2. ما فعلته الدفعة 08

1. **مصفوفة قبول موحّدة** (`hosting/admin/m4-acceptance.php`): صف لكل REQ من الـ٢٩ (المصدر، الاختبار الإيجابي والسلبي، التوافق، الرجوع، حالة القارئ المثبّت، ما ينتظر إصدارًا، الحكم المحلي، الحدود). يتحقق `m4_acceptance_test.php` أن الصفوف هي نفسها قائمة الخطة (وتُقرأ من وثيقة الخطة إن وُجدت)، وأن كل ملف مذكور موجود، وأن كل بند إصدار هو ما يعلنه `m4ReleaseNeeds()`.
2. **اختبار تكامل على النسخة المجمّعة** (`hosting/tests/m4_acceptance_test.php`): نشر واحد يغيّر ثلاث مناطق (القرآن والافتراضيات والأذكار) بمعاينة واحدة وتأكيد واحد؛ تعديل أي منطقة بعد المعاينة يبطل التأكيد؛ **انقطاع كتابة** (لا يمكن تسجيل النشر) لا يغيّر الحي ولا يستهلك التأكيد؛ ما يقرؤه القارئ القديم متطابق **بايتًا ببايت**؛ **رجوع** بالمسار نفسه؛ تعارض تعديلين.
3. **M3 مقابل M4:** حزمة M3 الموقّعة الحقيقية (مفاتيح RSA معزولة) لا تتغيّر بايتًا ولا ETag بعد أي مسودة أو نشر M4، وإصدار M3 جديد لا يمسّ مسودة المكتبة؛ وحزمة M3 لا تحمل أي مفتاح محتوى M4.
4. **حجم الحزمة الموقّعة مقابل قرار REQ-142:** الفعلي ٤١٬٣٥٢ بايت (≈١٥٫٨٪ من ٢٥٦ كيلوبايت). M4 لا يضيف شيئًا لهذه الحزمة. **القرار المطلوب:** لا شيء الآن؛ تبقى الدلتا الموقّعة مؤجلة إلى M5 أو أول حمولة موثّقة تتجاوز ٢٥٦ كيلوبايت أيهما أقرب، والحد لم يُقترب منه. لم يُبدأ M5.
5. **رحلة متعلم كاملة على بيانات اصطناعية** (`m4_learner_journey_test.dart`): تنزيل ← قراءة بلا اتصال ← قراءة درس واجتياز اختباره ← نشر منهج مغيَّر (درس جديد ودرجة نجاح أشد) ← استكمال والامتحان ← شهادة محلية ← تراجع المالك. المقارنة قبل/بعد: المعرّفات، التقدّم، الحكم المخزّن للمحاولة (يبقى «ناجح» رغم رفع الدرجة)، الإجابات المخزّنة، الشهادة المحلية، وسجل الدرس الذي أُنجز أثناء وجوده (يبقى ولا يُمحى).
6. **بصمات خط الأساس 01:** أعدت توليد الأربعة (`baseline-legacy-fingerprint`، `learners-new-and-advanced`، `old-results`، `downloads`) من الشجرة المجمّعة بالسكربت نفسه: **كلها مطابقة لـ SHA-256 المسجّلة في 01** (إسقاطات الأكاديمية القديمة v2/v3 والنتائج السابقة والتنزيلات لم تتغيّر).
7. **عيب تكامل وجدته وأصلحته:** صفحات M4 الأربعة التي بنيتها (المكتبة، القرآن، الافتراضيات والتقويم، الأذكار والأسماء والزكاة) لم تكن في قائمة اللوحة، أي أن المالك لا يصل إليها إلا بكتابة العنوان. ضُمّت إلى القائمة (للمالك وحده)، وأُضيفت تسمياتها الإنجليزية، وفُحص ذلك في الاختبار بالعربية والإنجليزية وغياب الرابط عن المحرر.
8. **تصحيح سطر تغطية خاطئ:** صف «طابور المراجعة: نشر الفقه والتفسير والعلاقات والحديث» كان مسجّلًا تحت REQ-032/033/035 خطأً؛ هذه نطاقات M1 (REQ-016 و036 و037) وليست من الـ٢٩. صُحّح، وبقي `legacy-unbound` صراحة (انظر الباب 7).
9. **عرض اللوحة على عرض ضيق (٣٧٥ بكسل) بالعربية RTL والإنجليزية LTR:** عُرضت الصفحات الأربعة من دوال العرض الحقيقية على قاعدة اصطناعية بقالب `dashboard.css` الفعلي داخل متصفح التطبيق: لا تجاوز أفقي (`scrollWidth` = العرض) في الثماني حالات، كل عناصر التحكم بارتفاع ≥ ٣٢ بكسل، لا عنصر خارج ترتيب لوحة المفاتيح، التنقل بـ Tab يتبع ترتيب الصفحة وبحدّ تركيز ظاهر. **حدّ:** نصوص هذه الصفحات عربية؛ في وضع English يترجَم الغلاف وأسماء الأقسام (`adminTranslateLabel`) وتبقى متونها عربية كباقي صفحات اللوحة القائمة. لم تُفحص على نسخة مستضافة.

## 3. GATE-M4 — جدول الشروط بدليل لكل شرط

| الشرط | الدليل | النتيجة المحلية |
|---|---|---|
| كل المعرّفات محفوظة (دروس/اختبارات/أسئلة/رحلات/أذكار/حصن/طبعات) | `m4_acceptance_test` (إسقاط القارئ القديم بايتًا ببايت)، `academy_curriculum_test`، `m4_worship_test` (الترتيب بالمعرّفات، الاستعادة تحت المعرّف نفسه)، بصمات 01 الأربع مطابقة | PASS |
| تقدّم المتعلم والنتائج التاريخية والشهادات المحلية | `m4_learner_journey_test.dart` (٢)، `academy_progression_preserved_test.dart` | PASS |
| العدّادات والخطط والمفضلة لا تتأثر بالترتيب أو الافتراضيات | `adhkar_order_m4_test.dart` (١٣)، `m4_defaults_test`، `regional_defaults_m4_test.dart` (١٤) | PASS (محاكاة؛ لا جهاز) |
| لا تعديل ثيم أو منهج يغيّر نصًّا قرآنيًا مثبّتًا أو منطق التصحيح | لا حقل ثيم في أي مخزن M4 (`m4_defaults_test`)؛ حزمة M3 لا تتغيّر ولا تحمل محتوى M4 (`m4_acceptance_test`)؛ منطق التصحيح لم يُمسّ (`academy_progression_preserved_test`)؛ لا ملف نص قرآني معدَّل في الشجرة | PASS |
| العروض القديمة صالحة | بصمات 01؛ `academy_optional_unit_compat_test`؛ التغذية القديمة المقروءة بايتًا ببايت في النشر المدمج | PASS |
| لا مسار نشر يتجاوز المعاينة (M4-PRE) | جدول التغطية (الباب 6): كل منافذ محتوى الـ٢٩ `bound`؛ **لكن المراجعة اللاحقة (22 ديسمبر) كشفت خمسة مسارات نشر مباشرة لمجالات M1 (الفقه، الحديث، التفسير، العلاقات، وطابور المراجعة لها) بلا رمز M4-PRE ولا معاينة قبل/بعد** — كانت غائبة عن الجدول وصارت مسجّلة. `m4_pre_bindings_test`، `m4_targets_test`، `m4_acceptance_test` | **PASS لمجالات الـ٢٩ · FAIL/مفتوح لمنافذ M1 الخمسة** (تمنع قبول M4-PRE بنص الدفعة حتى يقرّر المالك ربطها أو قبولها) |
| حجم الحزمة الموقّعة مقابل REQ-142 | ٤١٬٣٥٢ بايت = ١٥٫٨٪ من ٢٥٦ ك.ب (`m4_acceptance_test`) | PASS — لا قرار جديد؛ يبقى M5 |
| استعادة مجرّبة محليًا | رجوع النشر المدمج بالمسار نفسه + انقطاع كتابة لا يغيّر الحي + رجوع منهج المتعلم (`m4_acceptance_test`، `m4_learner_journey_test`) | PASS |
| اختبار على قارئ جديد/هاتف/Play/نسخة مستضافة/إنتاج | غير منفَّذ (محظور بالتكليف) | **NOT_RUN** |

## 4. المصفوفة الموحّدة — صف لكل REQ

الحكم: `PASS` = أُثبت محليًا على بيانات اصطناعية ومعزولًا؛ `PASS-LIMITED` = أُثبت مع حدّ مكتوب في العمود الأخير (غالبًا: القارئ المثبّت لا يقرأ الدلالة الجديدة بعد). لا يعني أيّ منهما «أُغلق». التوليد من `m4AcceptanceMatrix()` فلا انحراف بين الوثيقة والاختبار.

| REQ | الموضوع | دفعة | المصدر | الاختبارات (إيجابي + سلبي) | الحالات السالبة المختبرة | التوافق | الرجوع | القارئ المثبّت | يحتاج | الحكم المحلي | الحدود |
|---|---|---|---|---|---|---|---|---|---|---|---|
| REQ-012 | مصاحف مثبّتة ومقترحة | 05 | `quran-resources.php`<br>`quran-m4.php`<br>`mushaf_source.dart` | `m4_quran_test.php`<br>`m4_quran_publish_test.php`<br>`mushaf_editions_m4_test.dart` | فهرس صفحات ناقص/مكرر/تالف، قالب أو مصدر غير مدعوم، طبعة مقترحة لا تدخل التغذية، إيقاف الكل مرفوض | المعرّفات والمجلدات كما هي (١ و١٩)، طبعة جديدة تُخفى عن القارئ القديم (readerLevel 2) | إعادة إتاحة الطبعة أو حذف المقترح من المسودة؛ العلامات وآخر موضع باقية | يحتاج إصدارًا | quran-edition-availability، quran-new-edition، quran-font-activation، signed-font-bundles | PASS-LIMITED | ملفات الطبعات الحقيقية NOT_RUN (فحوص على صفحات تركيبية)؛ لا رسم Flutter لطبعة جديدة |
| REQ-013 | القرّاء والرخص والصور | 05 | `quran-resources.php`<br>`advanced.php` | `m4_quran_test.php`<br>`m4_quran_view_test.php` | سور بلا تسجيل، ترخيص مقيَّد بلا مصدر، صورة من مضيف غير معتمد | قائمة سور القارئ المرخّص تصل التطبيق الحالي؛ بقية التفاصيل لا يقرؤها | حذف تفاصيل القارئ من المسودة | جزئي | reciter-details | PASS-LIMITED | مقارنة الصور والرخص بصوت فعلي لكل سورة NOT_RUN (لا ملفات صوت محليًا) |
| REQ-014 | توقيت الآيات وبديله | 05 | `quran-resources.php`<br>`verse_timings.dart` | `m4_quran_test.php`<br>`verse_timing_m4_test.dart` | توقيت ناقص/راجع/متخطٍّ/أطول من التسجيل ← بلا تظليل والصوت يستمر | الحكم نفسه في PHP وDart على العيّنات نفسها | لا كتابة: فحص فقط | يعمل الآن | — | PASS | عيّنات تركيبية؛ لا مزوّد توقيت حقيقي |
| REQ-015 | ترجمات القرآن | 05 | `quran-resources.php`<br>`quran_enc.dart` | `m4_quran_test.php` | خريطة آيات ≠ ٦٢٣٦، ترجمة بلا عزو أو لغة، رابط حر مرفوض | الفهرس مدعوم ثابت؛ التطبيق يطلب QuranEnc الثابتة | إيقاف الترجمة في المسودة | يحتاج إصدارًا | translation-catalog | PASS-LIMITED | لا نص ترجمة حقيقي في الفحص |
| REQ-017 | افتراضيات القراءة | 06 | `defaults-resources.php`<br>`reading_preferences.dart` | `m4_defaults_test.php`<br>`m4_defaults_publish_test.php`<br>`regional_defaults_m4_test.dart` | قيمة خارج حدود التطبيق، مفتاح ثيم أو إشعارات، اختيار صريح بالقيمة نفسها | الاختيار الصريح للمستخدم > افتراضي المالك > افتراضي التطبيق؛ لا يُكتب فوق اختيار | حذف الافتراضي من المسودة | يحتاج إصدارًا | reader-defaults | PASS-LIMITED | القارئ المثبّت لا يقرأ الافتراضيات بعد |
| REQ-018 | التحفيظ وتقدّم التمارين | 06 | `defaults-resources.php`<br>`memorize_screen.dart` | `m4_defaults_test.php`<br>`memorize_test.dart`<br>`regional_defaults_m4_test.dart` | تكرار أو نطاق خارج الحدود | تقدّم التحفيظ على الجهاز لا يمسّه تغيير الافتراضيات | حذف الافتراضي | يحتاج إصدارًا | reader-defaults | PASS-LIMITED | محاكاة؛ لا جهاز |
| REQ-020 | خدمة القرآن: الصحة والحصة | 05 | `quran-resources.php`<br>`handler.ts` | `m4_quran_test.php`<br>`m4_quran_view_test.php` | لا عمود لمفتاح أو IP؛ بلا جدول ← «غير متاح» | عرض فقط لجدول quran_service_status | جدول إضافي يُحذف | لا ينطبق | — | PASS-LIMITED | اختبارات Deno للدالة NOT_RUN (Deno غير مثبّت)؛ لا مغذٍّ للجدول بعد |
| REQ-021 | طرق الصلاة الإقليمية والإقامة | 06 | `defaults-resources.php`<br>`prayer_method.dart` | `m4_defaults_test.php`<br>`regional_defaults_m4_test.dart`<br>`iqama_test.dart` | طريقة ليست طريقة الدولة ولا من القائمتين المسموحتين، فاصل إقامة خارج الحد | المطابقة مع fixture مثبّت من adhan_dart 2.0.1 (ليس مرجعًا شرعيًا) | حذف الافتراضي الإقليمي | يحتاج إصدارًا | regional-prayer-defaults | PASS-LIMITED | لا مراجعة شرعية لأوقات الصلاة (قرار المالك منفصل) |
| REQ-023 | القبلة | 06 | `defaults-resources.php`<br>`qibla_screen.dart` | `m4_defaults_test.php`<br>`regional_defaults_m4_test.dart` | نص إرشاد يمسّ الحساب مرفوض | الحساب المحلي للاتجاه لا يتغير؛ إرشاد نصي فقط | حذف سطر الإرشاد | يحتاج إصدارًا | qibla-guidance | PASS-LIMITED | لا حساسات حقيقية (مستشعر البوصلة NOT_RUN) |
| REQ-024 | التقويم الهجري ورمضان | 06 | `defaults-resources.php`<br>`manage.php` | `m4_defaults_test.php`<br>`m4_defaults_publish_test.php`<br>`ramadan_test.dart` | تعديل أكثر من يومين، مناسبة مجهولة، تواريخ رمضان خارج المدى | التقويم مستقل عن الثيم وعن الإشعارات (اختبار فصل) | حذف التعديل | جزئي | calendar-overrides | PASS-LIMITED | القارئ الحالي يقرأ تواريخ رحلة رمضان فقط |
| REQ-025 | الأذكار والروتين: الترتيب | 07 | `worship-resources.php`<br>`content.php`<br>`adhkar_catalog.dart` | `m4_worship_test.php`<br>`m4_worship_publish_test.php`<br>`adhkar_order_m4_test.dart` | ترتيب يضيف أو يحذف أو يكرر مرفوض | العدّادات بمعرّف اليوم/المجموعة/الذكر/الصيغة فلا يتأثر بالموضع | ترتيب عكسي بالمعرّفات نفسها | يعمل الآن | — | PASS | لا جهاز |
| REQ-026 | الأدعية ومراجع الآيات | 07 | `worship-resources.php`<br>`content.php` | `m4_worship_test.php`<br>`m4_worship_publish_test.php`<br>`m4_worship_view_test.php` | مدى آيات خارج السورة أو ناقص، دعاء غير معتمد، اعتماد مزوّر لا يكفي | أهلية REQ-205 تُسجَّل (مرجع سليم + اعتماد للنص الحالي) بلا جدولة | سحب الاعتماد أو إعادة المسودة | يعمل الآن | — | PASS | الاعتماد قرار المالك وليس مراجعة شرعية |
| REQ-027 | حصن المسلم: الاستعادة | 07 | `worship-resources.php`<br>`content.php` | `m4_worship_test.php`<br>`m4_worship_publish_test.php`<br>`m4_worship_view_test.php` | نسخة غير معتمدة أو بمعرّف آخر أو الحالية مرفوضة؛ الاستعادة لا تعتمد نفسها | تحت المعرّف نفسه؛ آخر ٥ نسخ معتمدة | الاستعادة نفسها مراجعة ثم نشر بمعاينة | يعمل الآن | — | PASS | لا جهاز |
| REQ-028 | الأسماء والفضائل: مصدر واعتماد | 07 | `worship-resources.php`<br>`advanced.php` | `m4_worship_test.php`<br>`m4_worship_publish_test.php` | اسم بلا HTTPS أو فضيلة بلا مصدر أو تعديل بعد الاعتماد ← غير معتمد | يُفحص ما تغيّر فقط؛ مشكلة قديمة لم تُلمس لا توقف غيرها | إرجاع المسودة | يعمل الآن | — | PASS | لا مراجعة دينية (خارج النطاق) |
| REQ-029 | الزكاة: الإعدادات ومصدر السعر | 07 | `worship-resources.php`<br>`zakat.dart` | `m4_worship_test.php`<br>`m4_worship_view_test.php`<br>`adhkar_order_m4_test.dart`<br>`zakat_test.dart` | أي مفتاح معادلة، وحدة غير الجرام، عملة غير مدعومة، تاريخ مستقبلي، عملتان | المعادلة ثابتة في التطبيق؛ سعر المالك مرجعي بمصدره وتاريخه ومدة صلاحيته | حذف الإعداد | يحتاج إصدارًا | zakat-presets | PASS-LIMITED | القارئ لا يقرأ الأسعار بعد؛ لا اتصال بمصدر أسعار |
| REQ-030 | التسبيح والختمة: الافتراضيات | 07 | `worship-resources.php`<br>`tasbih_controller.dart`<br>`daily_reading_plan.dart` | `m4_worship_test.php`<br>`adhkar_order_m4_test.dart`<br>`tasbih_test.dart`<br>`khatma_test.dart` | عبارة أو هدف أو وتيرة خارج قوائم التطبيق | أي عدّاد أو خطة مخزّنة تُعدّ اختيارًا لصاحبها وتبقى كاملة | حذف الافتراضي | يحتاج إصدارًا | tasbih-khatma-defaults | PASS-LIMITED | القارئ لا يقرأ الافتراضيات بعد |
| REQ-032 | قصص الأنبياء: ترتيب الحلقات | 04 | `library-m4.php`<br>`stories.php` | `m4_library_test.php`<br>`m4_library_publish_test.php`<br>`library_series_identity_test.dart` | ترتيب يغيّر المصدر أو النص أو مرجع التشغيل مرفوض | القارئ يرتّب بالرقم ويتجاهل order | حذف الترتيب المخصص | يحتاج إصدارًا | episode-order | PASS-LIMITED | لا ملفات صوت |
| REQ-033 | السلاسل: الأسماء القديمة والمواسم | 04 | `library-m4.php`<br>`library-media.php` | `m4_library_test.php`<br>`m4_library_publish_test.php` | اسم قديم يصطدم بمعرّف، موسم مكرر الترتيب | الروابط القديمة تُحلّ بالاسم البديل | حذف الاسم البديل | يحتاج إصدارًا | series-aliases، series-covers | PASS-LIMITED | القارئ يعرف السلسلة بمعرّفها فقط |
| REQ-035 | المقالات: دورة الحياة | 04 | `articles-m4.php`<br>`articles-model.php` | `m4_articles_test.php`<br>`article_lifecycle_feed_test.dart` | مسحوب أو مسودة لا يظهر من أي نسخة مخزّنة | أهلية تُختبر عند القراءة (ليست جدولة REQ-205) | استعادة المقال | جزئي | single-language-articles | PASS-LIMITED | لا جدولة (M5) |
| REQ-038 | مزوّد الحديث الخارجي | 04 | `hadith-providers.php`<br>`hadeeth_enc.dart` | `m4_hadith_provider_test.php`<br>`hadeeth_enc_outage_test.dart` | عنوان حر أو عزو أو درجة مرفوض؛ انقطاع بلا بديل صالح | قائمة مدعومة ثابتة؛ لا نسخة مسحوبة من الكاش | اختيار المزوّد السابق | يحتاج إصدارًا | hadith-provider-choice | PASS-LIMITED | لا شبكة خارجية |
| REQ-040 | الدروس والاختبارات العامة (رحلات) | 03 | `journeys-conformance.php`<br>`journeys-public.php` | `journeys_conformance_test.php`<br>`journeys_control_test.php` | معرّف ناقص أو مكرر أو زائد، لغة ناقصة | تقرير هوية ثلاثة أنواع للدرس بلا دمج | withdraw/restore | يعمل الآن | — | PASS-LIMITED | مطابقة المحتوى الكامل لـ٩٧ درسًا NOT_RUN (لا حزمة رمضان محليًا) |
| REQ-041 | رحلات الإيمان: التفعيل والظهور | 03 | `journeys-control.php`<br>`journeys-admin.php` | `journeys_control_test.php`<br>`journeys_admin_m4_test.php`<br>`journey_snapshot_change_test.dart` | تفعيل جماعي مرفوض، نافذة إتاحة مجاوزة، رحلة موقوفة لا تعود من بيانات مدمجة | الاختيارات الموجودة محفوظة، المفتاح العام يتذكر الاختيارات | jrnControlRollbackSchema واستعادة الإعدادات | يعمل الآن | — | PASS-LIMITED | لا هاتف؛ نافذة الإتاحة لا تعرفها التطبيقات القديمة |
| REQ-042 | رحلة التفسير | 03 | `tafsir-journey-admin.php`<br>`domain` | `tafsir_journey_model_test.php`<br>`journey_snapshot_change_test.dart`<br>`journey_catch_up_test.dart` | نص مسحوب لا يعود، ETag قديم ← 200 ثم 304 | ما يقرؤه القارئ القديم متطابق حرفيًا قبل/بعد المراجعة | نسخة سابقة بالمعاينة | يعمل الآن | — | PASS-LIMITED | علاقات القرآن الحقيقية NOT_RUN |
| REQ-043 | دروس الرحلات الموحّدة | 03 | `journeys-editor.php`<br>`lessons-model.php` | `journeys_editor_test.php`<br>`journeys_admin_m4_test.php` | تعديل النص المحمي مرفوض، أساس قديم لدرس مرفوض | تعديل الدرس = نسخة جديدة غير قابلة للتغيير في مخزن الدروس | نشر نسخة سابقة بمعاينة | يعمل الآن | — | PASS | درس اصطناعي نصّه placeholder |
| REQ-044 | المنهج: وحدات اختيارية | 01 | `academy-curriculum.php`<br>`academy_path.dart` | `academy_curriculum_test.php`<br>`academy_curriculum_admin_test.php`<br>`academy_optional_unit_compat_test.dart`<br>`m4_learner_journey_test.dart` | نشر درس وحدة بالطريقة القديمة مرفوض؛ بصمة الإسقاطات القديمة تتغير ← يُرفض | المسار المطلوب في Flutter لا يتغير (إسقاطات v2/v3 بايت ببايت) | سحب إصدار المنهج | يحتاج إصدارًا | optional-units | PASS-LIMITED | القارئ لا يقرأ الوحدات |
| REQ-046 | الأنشطة والاختبارات والأسئلة | 02 | `academy-assessment.php`<br>`academy-model.php` | `academy_assessment_test.php`<br>`academy_assessment_admin_test.php`<br>`academy_progression_preserved_test.dart` | مرجع سؤال محذوف تحت اختبار منشور، تسريب مفتاح الإجابة للطالب | الحكم مخزّن مع المحاولة؛ لا نتيجة قديمة تُعاد | نشر نسخة سابقة بالمعاينة | يحتاج إصدارًا | attempt-limits | PASS | لا محتوى أكاديمي حقيقي |
| REQ-048 | التدرّج والإتمام | 02 | `academy-progression.php`<br>`academy_path.dart` | `academy_assessment_test.php`<br>`academy_curriculum_test.php`<br>`academy_progression_preserved_test.dart`<br>`m4_learner_journey_test.dart` | دورة متطلبات (ذاتية أو مباشرة أو غير مباشرة) مرفوضة | ما أُنجز لا يُسحب عند تغيير الدرجة أو إضافة درس | سحب المنهج؛ سجلات المتعلم باقية | يحتاج إصدارًا | progression-prerequisites | PASS-LIMITED | لا قواعد تدرّج جديدة تُنشر (القارئ يحسب بنفسه) |
| REQ-049 | الشهادات | 02 | `academy-certificates.php`<br>`certificate_template.dart` | `academy_certificates_test.php`<br>`academy_certificate_template_test.dart`<br>`academy_certificates_test.dart` | حقل {name} أو HTML أو رابط أو جملة بلغة واحدة مرفوض | الاسم يبقى على الجهاز فقط | سحب القالب | يحتاج إصدارًا | certificate-template | PASS-LIMITED | القارئ لا يجلب القوالب |
| REQ-052 | افتراضيات تشغيل الصوت | 06 | `defaults-resources.php`<br>`audio_playback.dart` | `m4_defaults_test.php`<br>`m4_defaults_publish_test.php`<br>`regional_defaults_m4_test.dart` | سرعة خارج القائمة، تشغيل جارٍ لا يُقطع بتغيير افتراضي | الإعداد الصريح محترم والتشغيل الجاري لا يتأثر | حذف الافتراضي | يحتاج إصدارًا | reader-defaults | PASS-LIMITED | القارئ لا يقرأ الافتراضيات بعد |


**السيناريوهات الأربعة الإضافية** (تُسجَّل تحت متطلباتها الأصلية بلا مضاعفة العدّ): M4-J1 (رمضان وحدها وبقية الحالات) `PASS-LIMITED` — `journeys_control_test.php`؛ M4-J2 (تحرير درس) `PASS-LIMITED` — `journeys_editor_test.php`؛ M4-Q1 (طبعة ثالثة) `PASS-LIMITED` — `mushaf_editions_m4_test.dart` (ملفات حقيقية `NOT_RUN`)؛ M4-Q2 (خط متوافق وآخر يحتاج إصدارًا) `PASS-LIMITED` — `m4_quran_test.php` (الحزم الموقّعة `DEFERRED` بقرار منفصل).

## 5. متاح الآن محليًا / يحتاج تفعيل خادم / يحتاج إصدار تطبيق / غير متحقق

| الفئة | ما تحتها |
|---|---|
| **متاح الآن محليًا** (يعمل مع التطبيق المثبّت أو في اللوحة وحدها) | ترتيب الأذكار والفضائل والحصن؛ مصدر ومرجع واعتماد الأذكار/الأدعية/الحصن/الأسماء/الفضائل؛ استعادة الحصن؛ سحب/استعادة المقالات والتحكم برحلات الإيمان وتفعيلها؛ تعديل دروس الرحلات بنسخ؛ قائمة سور القرّاء المرخّصين؛ تواريخ رحلة رمضان؛ المعاينة والتأكيد لكل ما سبق. كله خاص بالمالك ومسوّدات إلى أن يعاين ويؤكّد |
| **يحتاج تفعيل خادم** | ميزات الخادم M1–M3 معطّلة بقرار المالك (يُفعَّل ما يلزم عند النشر: `MADAR_M1/M2/M3`، وتغذية جدول `quran_service_status` لصحة الخدمة). لا شيء فُعِّل محليًا على الإنتاج |
| **يحتاج إصدار تطبيق** | ٢١ بندًا (الجدول أدناه): وحدات المنهج الاختيارية، قالب الشهادة، شروط التقدّم والمحاولات، ترتيب حلقات مخصص، أغلفة السلاسل وأسماؤها القديمة، مقال بلغة واحدة، اختيار مزوّد الحديث، إتاحة المصاحف وطبعة جديدة وتفاصيل القارئ وفهرس الترجمات، تفعيل الخطوط وحزم موقّعة، افتراضيات القراءة والإقليم والقبلة والتقويم والزكاة والتسبيح والختمة |
| **غير متحقق** | شكل الشاشة الفعلي في Flutter (المعاينات محاكاة خادم لا تدّعي تطابق التخطيط)؛ ملفات الطبعات والصوت الحقيقية؛ مطابقة ٩٧ درس رمضان؛ اختبارات Deno للدالة؛ الهاتف؛ النسخة المستضافة؛ الإنتاج |

| بند الإصدار | القدرة | الحالة | يعتمد عليه |
|---|---|---|---|
| `optional-units` | وحدات اختيارية في المنهج | يحتاج إصدار تطبيق | REQ-044 |
| `certificate-template` | قالب الشهادة من الخادم | يحتاج إصدار تطبيق | REQ-049 |
| `progression-prerequisites` | شروط التقدّم الجديدة (أنواع متطلبات، منع بالدرجة) | يحتاج إصدار تطبيق | REQ-048 |
| `attempt-limits` | حدّ عدد محاولات الاختبار | يحتاج إصدار تطبيق | REQ-046 |
| `episode-order` | ترتيب مخصص للحلقات (حقل order) | يحتاج إصدار تطبيق | REQ-032 |
| `series-covers` | أغلفة السلاسل والمواسم والمقالات | يحتاج إصدار تطبيق | REQ-033 |
| `series-aliases` | الأسماء القديمة للسلاسل (alias) | يحتاج إصدار تطبيق | REQ-033 |
| `single-language-articles` | مقال بلغة واحدة (سحب ترجمة أو أصل) | يحتاج إصدار تطبيق | REQ-035 |
| `hadith-provider-choice` | اختيار مزوّد الحديث من قائمة مدعومة | يحتاج إصدار تطبيق | REQ-038 |
| `quran-edition-availability` | إتاحة طبعة مصحف مثبّتة أو إيقافها من الإدارة | يحتاج إصدار تطبيق | REQ-012 |
| `quran-new-edition` | إضافة مصحف جديد من الإدارة (معالج M4-Q1) | يحتاج إصدار تطبيق | REQ-012 |
| `reciter-details` | رواية القارئ وصورته وترخيصه وسياسة التوقيت وإيقاف سور القرّاء الافتراضيين | يحتاج إصدار تطبيق | REQ-013 |
| `translation-catalog` | فهرس ترجمات مدعوم يُفعَّل ويُوقَف | يحتاج إصدار تطبيق | REQ-015 |
| `quran-font-activation` | خط عام جديد وخط صفحات لطبعة جديدة | يحتاج إصدار تطبيق | REQ-012 |
| `signed-font-bundles` | حزم خطوط موقّعة تُنزَّل (قرار منفصل، غير مفعّل) | يحتاج إصدار تطبيق | REQ-012 |
| `reader-defaults` | قيم افتراضية للقراءة والتحفيظ وسرعة التشغيل لمن لم يختر | يحتاج إصدار تطبيق | REQ-017 REQ-018 REQ-052 |
| `regional-prayer-defaults` | طريقة حساب الصلاة وفواصل الإقامة وعصر الحنفية افتراضيًا لكل دولة | يحتاج إصدار تطبيق | REQ-021 |
| `qibla-guidance` | سطر إرشاد للقبلة | يحتاج إصدار تطبيق | REQ-023 |
| `calendar-overrides` | تعديل التاريخ الهجري بيوم أو يومين وتواريخ مناسبات بعد الرؤية وإخفاء مناسبة | يحتاج إصدار تطبيق | REQ-024 |
| `zakat-presets` | أساس النصاب (ذهب أو فضة) وسعر مرجعي بمصدره وعملته وتاريخه ومدة صلاحيته | يحتاج إصدار تطبيق | REQ-029 |
| `tasbih-khatma-defaults` | عبارة وهدف التسبيح وصفحات جلسة الختمة افتراضيًا لمن لا عدّاد ولا خطة عنده | يحتاج إصدار تطبيق | REQ-030 |
| `layout-preview` | معاينة حقيقية لشكل الشاشة (الخطوط، RTL، الأبعاد) | غير متحقق | — |


## 6. جدول M4-PRE: الإجراء والعارض والإصدار ودليل المعاينة والمنع والإلغاء

كل إجراء يغيّر ما يراه القارئ يمرّ ببوابة `m4-preview.php`: رمز عشوائي ٤٨ خانة بتجزئة SHA-256 يُخزَّن مجزّأً، صلاحيته ٩٠٠ ثانية، لمرة واحدة، مربوط بالمستخدم والمجال والإجراء وبصمة المسودة والأصول والتبعيات والنسخة الحية والعارض والجمهور والجدول، ويُستهلك داخل معاملة الكتابة نفسها (يُعاد حسابه عند التنفيذ). المنع والإلغاء والتجاوز مختبرة في `m4_pre_bindings_test` و`m4_r05_test` و`m4_*_publish_test` (تجاوز الواجهة، معاينة قديمة، تعارض تعديلين، فشل أصل، إلغاء بلا أثر، مستخدم آخر، إعادة استخدام). **لا رابط معاينة عام**: المعاينة جزء من صفحة المالك ولا مسار عام لها ولا sitemap.

| الدفعة | المتطلبات | الإجراء / منفذ الكتابة | الأثر | الحالة | العارض ودليل المعاينة والمنع والإلغاء |
|---|---|---|---|---|---|
| 01 | REQ-044 | academy_curriculum_publish | Publishes a curriculum version with optional units | bound | before/after structure, synthetic new and returning learner, legacy projection fingerprint |
| 01 | REQ-044 | academy_curriculum_withdraw | Withdraws the published curriculum version | bound | same simulation in reverse |
| 02 | REQ-046/048 | academy_assessment_publish | Publishes a quiz or exam pass-mark change (also a rollback) | bound | student view without answers, verdict of every score before/after, pinned questions, reference audit |
| 02 | REQ-049 | academy_certificate_publish | Publishes a certificate template (also a rollback) | bound | sample certificates per kind and language before/after |
| 02 | REQ-049 | academy_certificate_withdraw | Withdraws the published certificate template | bound | sample certificates with the app's own wording |
| 02 | REQ-046 · M4-PRE | academy_publish / academy_publish_preview, academy_unpublish, academy_restore, academy_archive (+ academy_withdraw, lessons, questions, activities) | Publication of lesson bundles and records | bound | academy-lifecycle.php (M4-R04): runs the real action inside a rolled-back transaction and lists by id what starts or stops appearing; a single-use token bound to revision, assets, dependents, live set, actor and renderer; the checkbox alone does nothing. The renderer is a server simulation and says it does not claim Flutter parity. |
| 03 | REQ-040/041/042/043 · M4-J1/J2 | jrn_control_apply / jrn_control_only_apply / jrn_control_restore_apply (journey activation, Home visibility, availability window) | Which journeys readers see, and when | bound | feed before/after by journey id, the list of journeys that stop, what stays on devices |
| 03 | REQ-040/043 | jrn_release / jrn_withdraw (journey release and withdrawal) | Publishes or withdraws the approved sessions of a journey | bound | trial inside a rolled-back transaction: every session that appears or disappears, with what an older and a newer reader will read |
| 03 | REQ-043 | jrn_editor_lesson_apply (journey lesson publish / withdraw / rollback) | Publishes a journey lesson in the lesson store | bound | before/after of the published lesson, review gaps, the journeys and sessions that use it |
| 03 | REQ-040 · M4-PRE | review queue: publish of a journey or Academy selection (review_selected_preview → reviewSelection) | Existing multi-domain queue that can also publish a journey or Academy lessons | bound | review-queue-m4.php (M4-R04): journey publication is a trial inside a rolled-back transaction (feed difference by id, activation settings before and after) and the token is consumed inside the writing transaction before anything is written. Academy lessons share the lifecycle preview. Approving without publishing stays direct because it changes no reader view. |
| 08 | M1 rows REQ-016/036/037 (none of the 29 of M4) | review queue: publish of fiqh, tafsir, relations and hadith selections (reviewSelection) | The same shared queue for the other domains | legacy-unbound | owner confirmation checkbox and selection snapshot only. These are milestone M1 domains (tafsir, comparative fiqh, hadith collections), not one of the 29 requirements of M4, so M4-PRE does not oblige them; M4-08 re-checked and left them as they were. Stated honestly: extending M4-PRE to them is an owner decision. |
| 08 | M1 domains (hadith, fiqh, tafsir, relationships; not among the 29 REQ ids) | fiqh_publish / fiqh_publish_bulk / fiqh_archive (fiqh-admin.php) | Publishes or withdraws comparative-fiqh questions the app and site show | legacy-unbound | one confirmation checkbox (fiqh_confirm), no before/after view and no single-use server-bound token. Found by the independent review of M4-08 (22 Dec 2026): these direct write ports were not in this table before. |
| 08 | M1 domains (hadith, fiqh, tafsir, relationships; not among the 29 REQ ids) | hadith_publish / hadith_archive / hadith_bulk_publish / hadith_workspace_commit / hadith_release_commit (hadith-admin.php, hadith-release-admin.php) | Publishes or withdraws Hadith records and releases | legacy-unbound | needConfirm checkbox, and a release preview of its own for hadith_release_commit; none uses the single-use M4-PRE token. Not re-bound by M4. |
| 08 | M1 domains (hadith, fiqh, tafsir, relationships; not among the 29 REQ ids) | tafsir_publish / tafsir_unpublish (tafsir-admin.php) | Publishes or removes a Tafsir book version from the manifest | legacy-unbound | tafsir_publish asks for a checkbox; tafsir_unpublish asks for nothing. No preview of any kind. |
| 08 | M1 domains (hadith, fiqh, tafsir, relationships; not among the 29 REQ ids) | relationship_bulk_publish (catalog-admin.php), catalog_import_commit | Publishes relationships in bulk (owner override of per-record review) and commits catalog imports | legacy-unbound | owner override checkbox (confirm_override); the import has its own preview step; neither uses the M4-PRE token. |
| 08 | M1/M2 generic ports | agent_publish_approve (agent.php), m2_bulk_commit / m2_recycle_restore / m2_recycle_archive (m2.php) | Approves an agent-drafted library publication; bulk edit, archive and restore of library items | bound | checked by the independent review of M4-08: agent_publish_approve ends in updateLibrary(publish), the same storage.php branch that calls libraryM4Gate, so a gated area is refused without the m4 token; the m2 ports write only the library DRAFT (UPDATE library SET draft), never the live copy. |
| 04 | REQ-032/033/035/038 · M4-PRE | library publication (publish with m4_token): series, seasons, episode order, aliases, covers, articles, Hadith provider | Library content readers see | bound | library-m4.php: before/after of series, playback references, article reading per language now and at the embargo date, provider outage scenarios; a cover is a declared visual change (no final publish) |
| 04 | REQ-035 · M4-PRE | lib_article_apply (article withdrawal and restoration) | Withdraws or restores one published article | bound | articles-m4.php: feed and page state of every language before/after, now and at the embargo date |
| 04 | REQ-032 · M4-PRE | lib_story_apply, archive_story/restore_story/archive_stories/restore_stories (hide and show prophet-story recordings), upload_story and drive_import (land hidden) | Which story recordings the app lists | bound | library-m4.php: files moved, playback reference and transcript per episode; uploads wait hidden until their showing is confirmed |
| 05 | REQ-012/013/014/015/020 · M4-Q1/Q2 · M4-PRE | library publication (publish with m4_token), Quran area: installed-edition availability, reciters and their details, translations (+ qr_* drafts: edition wizard, fonts) | Which editions, reciters and translations readers are offered; reciter details; wizard and font records stay private drafts | bound | quran-m4.php: before/after of editions, reciters and translations with sample new and returning readers, reciter audit against real audio, portraits as a declared visual change, what needs an app release |
| 06 | REQ-017/018/021/023/024/052 · M4-PRE | library publication (publish with m4_token), defaults area: reading, memorising, playback, regional prayer methods and iqama, qibla guidance, Hijri calendar and Ramadan journey dates (+ df_* drafts) | The defaults a new user starts with and the calendar readers see; a user's own choices never change | bound | defaults-m4.php: simulated sample users (new, chose, chose the same value, written by an older app) per setting, regions with method fixtures, the Hijri date of a sample day, occasions, what stays fixed and what needs an app release |
| 07 | REQ-025/026/027/028/029/030 · M4-PRE | library publication (publish with m4_token), worship area: adhkar order, supplications, Hisn topics, merits and the Names with their sources and approvals, zakat presets and reference-price provenance, tasbih and khatma defaults (+ ws_* drafts) | Adhkar, duas, Hisn, names, zakat, tasbih/khatma | bound | worship area of the library preview (changed items and their review, order and counters, zakat example, new-plan defaults on four sample devices) |


## 7. أصغر قائمة عوائق (وما لا يمنع القبول المحلي)

1. **مراجعة مستقلة** لكل الدفعات 01–08 (لا اعتماد ذاتي مني).
2. **خمسة منافذ نشر مباشرة بلا M4-PRE (`legacy-unbound`)** لمجالات M1 التي في قائمة M4 للمالك: (أ) طابور المراجعة للفقه/التفسير/العلاقات/الحديث، (ب) `fiqh_publish`/`fiqh_publish_bulk`/`fiqh_archive`، (ج) `hadith_publish`/`hadith_bulk_publish`/`hadith_archive`/`hadith_workspace_commit`/`hadith_release_commit`، (د) `tafsir_publish`/`tafsir_unpublish` (الأخير بلا أي تأكيد)، (هـ) `relationship_bulk_publish` و`catalog_import_commit`. كلها بمربع تأكيد فقط أو معاينة خاصة بها. لا تمسّ الـ٢٩، لكن نص M4-PRE: «أي مسار نشر يتجاوز المعاينة يمنع قبول المرحلة». **هذا عوار في تسليمي الأول** (كتبت «مسار واحد» وكان فحصي من جدول كتبته بيدي لا من منافذ الكتابة نفسها). **قرار المالك:** ربطها بدفعة قبل التفعيل، أم قبولها كما هي صراحة.
3. **قرار إصدار التطبيق** الذي يقرأ الترتيب والأغلفة والأسماء واللغة الواحدة واختيار المزوّد وافتراضيات الإعدادات (٢١ بندًا): توصيتي إصدار واحد مجمَّع بعد M4 (تقدّم سابق).
4. **مدخلات لم تتوفر محليًا:** حزمة رمضان لمطابقة ٩٧ درسًا، ملفات مصاحف/صوت حقيقية، Deno لاختبارات دالة القرآن، مغذٍّ لجدول صحة الخدمة. كلها `NOT_RUN` وليست `PASS`.
5. **اختبار هاتف/Play/نسخة مستضافة** — خارج النطاق بالتكليف ويلزم قبل أي تفعيل.

## 8. سيناريو قبول للمالك من داخل الأدمن (بيانات تجريبية؛ لا يُنشر شيء حتى تضغط التأكيد)

1. افتح قائمة **الأذكار والأدعية ← الأذكار والأدعية والحصن والأسماء والزكاة**: انقل ذكرًا للأعلى في روتين الصباح، وسجّل سعر ذهب تجريبيًا بمصدره وتاريخه، واختر هدف تسبيح ٩٩. لاحظ أن الصفحة تقول: العدّادات تبقى، ولا يُحفظ أي مبلغ شخصي.
2. من **المكتبة ← القرآن** أوقف طبعة مثبّتة (واحدة فقط؛ إيقاف الكل مرفوض) ومن **التطبيق ← الإعدادات الافتراضية والتقويم** اضبط حجم خط افتراضيًا.
3. اضغط **معاينة نشر المكتبة**: ترى المناطق الثلاث في معاينة واحدة، وما يحتاج إصدارًا، وأجهزة نموذجية (مستخدم جديد/عدّاده جارٍ/ختمته جارية)، ومثال زكاة بأرقام مخترعة. لا يوجد زر نشر قبل المعاينة.
4. غيّر أي شيء آخر ثم حاول التأكيد بالمعاينة القديمة: يُرفض («تغيّر»). أعد المعاينة ثم **أكّد**؛ ويصبح الترتيب حيًّا.
5. بدّل ثيم التطبيق أو أصدر M3 جديدًا: المحتوى ما تغيّر. ارجع للنشر السابق من نفس المسار (معاينة ثم تأكيد) فيعود الترتيب الأصلي.
6. جرّب العرض على هاتف (٣٧٥ بكسل) وبـ English: الصفحات بلا تمرير أفقي، والقائمة بالإنجليزية.

## 9. خلاصة للمراجع المستقل

- **ما يُراجَع:** `m4-acceptance.php` (المصفوفة)، `m4_acceptance_test.php`، `m4_learner_journey_test.dart`، تغيير `admin-nav.php` (٤ روابط وتسميات إنجليزية)، وتصحيح صف التغطية في `m4-preview.php`، وكل ما سبق في الدفعات 01–07.
- **كيف تُعاد النتائج:** `php hosting/tests/*_test.php` حلقة (٧ فشل بيئية معروفة ومثبَّتة على `main` نظيف: academy_backup, academy_drive_import, academy_drive, academy_feed, academy_media, fiqh_stage, hadith_package)، `flutter analyze --no-pub --fatal-infos` و`flutter test --no-pub` (مع `sqlite3.dll` على PATH)، وفحوص الطفرة في الدليل الخاص.
- **ما لا يثبته هذا العمل:** سلوك قارئ لم يُبنَ، شاشات Flutter الفعلية، الإنتاج، صحة المحتوى الديني (مراجعة المالك المنفصلة).

## 10. النتائج الفعلية

| الفحص | الأمر | النتيجة |
|---|---|---|
| PHP (كل `hosting/tests/*_test.php`، حلقة بمهلة ٣٠٠ ث لكل ملف، تشغيل نهائي على الشجرة المجمّعة) | `php <file>` لكل ملف | **166 ملفًا، 159 نجح، 7 فشل**: academy_backup, academy_drive_import, academy_drive, academy_feed, academy_media, fiqh_stage, hadith_package |
| Flutter tests | `flutter test --no-pub` (٣٫٥٠، مع `sqlite3.dll` على PATH) | **1359 ناجحًا، 6 متخطاة** — exit=0 |
| Flutter analyze | `flutter analyze --no-pub --fatal-infos` | No issues found! (ran in 9.4s) — exit=0 |
| طفرات 08 | `mutate08.py` | ٦/٦ أُسقطت (واحدة صُحّحت طفرتها ثم أُسقطت) — `Madar-M4-07-evidence/mutations-08.txt` |
| طفرات 06 / 07 | `mutate06.py` / `mutate07*.py` | ٢٢/٢٢ و٢٧/٢٧ أُسقطت |
| بصمات خط الأساس 01 | `make_fixtures.php` على الشجرة المجمّعة | الأربعة **مطابقة** SHA-256 (`Madar-M4-08-evidence/fixtures-now`) |
| عرض ضيق ٣٧٥ بكسل (RTL وLTR، ٨ صفحات) | متصفح التطبيق على عرض لقطات اصطناعية | لا تجاوز أفقي؛ عناصر التحكم ≥ ٣٢ بكسل؛ التركيز بلوحة المفاتيح ظاهر |

**الفشل الذي لا يُعدّ جديدًا:** السبعة البيئية المعروفة ( academy_backup, academy_drive_import, academy_drive, academy_feed, academy_media, fiqh_stage, hadith_package ) ثابتة على `main` نظيف قبل أي عمل M4 (مسجّلة منذ R04/R05: اعتماد على بيئة غير متوفرة هنا).
**اختبارات Deno (`handler_test.ts`):** `NOT_RUN` — Deno غير مثبّت ولم أنزّله دون إذن؛ دالة `quran` لم تُعدَّل أصلًا.
**الهاتف / Play / النسخة المستضافة / الإنتاج:** `NOT_RUN` بالتكليف.


## 11. التراجع

كل عمل M4 غير مرتكب: حذف الملفات الجديدة وعكس المعدَّلة. بيانات: مفاتيح `library.quran/defaults/worship` يتجاهلها التطبيق الحالي وحذفها من المسودة يعيد كل شيء؛ جداول إضافية فقط (`quran_service_status`، مخازن الأكاديمية/الرحلات الإضافية) ولا ترحيل على الإنتاج. الدفعة 08 لم تضف ترحيلًا: ملف المصفوفة والاختبارات وتعديلان صغيران (`admin-nav.php`، `m4-preview.php`).
