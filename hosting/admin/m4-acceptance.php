<?php
declare(strict_types=1);

/*
 * M4-08, brought up to date by M4-14: the acceptance matrix. One row for every one of the 29 requirements of milestone M4 (the list in the master
 * plan's M4 section), with where it lives, the tests that prove it (positive and negative), what an installed reader
 * does today, how it is rolled back, and the honest local verdict. Data only: nothing here reads or writes content.
 * The test m4_acceptance_test.php checks that every file named here exists, that the 29 rows are exactly the plan's
 * list, and that the release needs it points to are the ones m4ReleaseNeeds() declares. A verdict is a LOCAL one,
 * never "closed": closing the milestone is the owner's decision after an independent review.
 */

require_once __DIR__ . '/m4-targets.php';
require_once __DIR__ . '/m4-preview.php';

/** The plan's list of the 29 requirements of M4, in order. */
function m4AcceptanceRequirementIds(): array
{
    return ['REQ-012', 'REQ-013', 'REQ-014', 'REQ-015', 'REQ-017', 'REQ-018', 'REQ-020', 'REQ-021', 'REQ-023', 'REQ-024', 'REQ-025', 'REQ-026', 'REQ-027', 'REQ-028', 'REQ-029', 'REQ-030',
        'REQ-032', 'REQ-033', 'REQ-035', 'REQ-038', 'REQ-040', 'REQ-041', 'REQ-042', 'REQ-043', 'REQ-044', 'REQ-046', 'REQ-048', 'REQ-049', 'REQ-052'];
}

/**
 * Local verdict vocabulary: PASS = proved on synthetic data, isolated, locally; PASS-LIMITED = proved, with the limit
 * written in `limits`. "المعمل" in a limit means the coming reader of this tree, on a computer: `reader` stays the state
 * of the app people have installed, which reads none of it.
 */
function m4AcceptanceMatrix(): array
{
    $t = static fn (string ...$f): array => $f;
    $php = static fn (string $f): string => 'hosting/tests/' . $f;
    $dart = static fn (string $f): string => 'apps/mobile/test/' . $f;
    return [
        ['req' => 'REQ-012', 'title' => 'مصاحف مثبّتة ومقترحة', 'batch' => '05', 'source' => $t('hosting/admin/quran-resources.php', 'hosting/admin/quran-editions.php', 'hosting/admin/quran-m4.php', 'apps/mobile/lib/features/quran/data/mushaf_source.dart'),
            'tests' => $t($php('m4_quran_test.php'), $php('quran_editions_test.php'), $php('m4_quran_publish_test.php'), $php('quran_editions_http_test.php'), $dart('features/quran/mushaf_editions_m4_test.dart'), $dart('features/quran/hosted_mushaf_test.dart'), $dart('features/quran/mushaf_real_v1_test.dart')),
            'negative' => 'فهرس صفحات ناقص/مكرر/تالف، قالب أو مصدر غير مدعوم، طبعة مقترحة لا تدخل التغذية، إيقاف الكل مرفوض', 'compat' => 'المعرّفات والمجلدات كما هي (١ و١٩)، طبعة جديدة تُخفى عن القارئ القديم (readerLevel 2)',
            'rollback' => 'إعادة إتاحة الطبعة أو حذف المقترح من المسودة؛ العلامات وآخر موضع باقية', 'reader' => 'needs-release', 'needs' => $t('quran-edition-availability', 'quran-new-edition', 'quran-audio-sources', 'quran-font-activation', 'signed-font-bundles'), 'result' => 'PASS-LIMITED',
            'limits' => 'المصحف الحقيقي QPC V1 ‏1405هـ بُني وقُرئ في القارئ القادم على الحاسوب؛ شروط الخط من المجمّع لم تُقرأ فلا نشر قبل قرار حقوق؛ الهاتف NOT_RUN'],
        ['req' => 'REQ-013', 'title' => 'القرّاء والرخص والصور', 'batch' => '05', 'source' => $t('hosting/admin/quran-resources.php', 'hosting/admin/advanced.php'),
            'tests' => $t($php('m4_quran_test.php'), $php('m4_quran_view_test.php')), 'negative' => 'سور بلا تسجيل، ترخيص مقيَّد بلا مصدر، صورة من مضيف غير معتمد',
            'compat' => 'قائمة سور القارئ المرخّص تصل التطبيق الحالي؛ بقية التفاصيل لا يقرؤها', 'rollback' => 'حذف تفاصيل القارئ من المسودة', 'reader' => 'mixed', 'needs' => $t('reciter-details'), 'result' => 'PASS-LIMITED',
            'limits' => 'القارئ القادم يعرض الرواية والصورة ويخفي السور الموقوفة (معمل)؛ مقارنة الصوت المسموع لكل سورة NOT_RUN'],
        ['req' => 'REQ-014', 'title' => 'توقيت الآيات وبديله', 'batch' => '05', 'source' => $t('hosting/admin/quran-resources.php', 'apps/mobile/lib/features/quran/data/verse_timings.dart'),
            'tests' => $t($php('m4_quran_test.php'), $dart('features/quran/verse_timing_m4_test.dart')), 'negative' => 'توقيت ناقص/راجع/متخطٍّ/أطول من التسجيل ← بلا تظليل والصوت يستمر',
            'compat' => 'الحكم نفسه في PHP وDart على العيّنات نفسها', 'rollback' => 'لا كتابة: فحص فقط', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS', 'limits' => 'عيّنات تركيبية؛ لا مزوّد توقيت حقيقي'],
        ['req' => 'REQ-015', 'title' => 'ترجمات القرآن', 'batch' => '05', 'source' => $t('hosting/admin/quran-resources.php', 'apps/mobile/lib/features/quran/data/quran_enc.dart'),
            'tests' => $t($php('m4_quran_test.php')), 'negative' => 'خريطة آيات ≠ ٦٢٣٦، ترجمة بلا عزو أو لغة، رابط حر مرفوض', 'compat' => 'الفهرس مدعوم ثابت؛ التطبيق يطلب QuranEnc الثابتة',
            'rollback' => 'إيقاف الترجمة في المسودة', 'reader' => 'needs-release', 'needs' => $t('translation-catalog'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يشغّل الترجمة المعتمدة أو يوقفها (معمل)؛ ترجمة من خارج القائمة تحتاج كودًا'],
        ['req' => 'REQ-017', 'title' => 'افتراضيات القراءة', 'batch' => '06', 'source' => $t('hosting/admin/defaults-resources.php', 'apps/mobile/lib/features/quran/application/reading_preferences.dart'),
            'tests' => $t($php('m4_defaults_test.php'), $php('m4_defaults_publish_test.php'), $dart('features/worship/regional_defaults_m4_test.dart')), 'negative' => 'قيمة خارج حدود التطبيق، مفتاح ثيم أو إشعارات، اختيار صريح بالقيمة نفسها',
            'compat' => 'الاختيار الصريح للمستخدم > افتراضي المالك > افتراضي التطبيق؛ لا يُكتب فوق اختيار', 'rollback' => 'حذف الافتراضي من المسودة', 'reader' => 'needs-release', 'needs' => $t('reader-defaults'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يطبّقها على من لم يختر ومن التشغيل التالي (معمل)؛ الهاتف NOT_RUN'],
        ['req' => 'REQ-018', 'title' => 'التحفيظ وتقدّم التمارين', 'batch' => '06', 'source' => $t('hosting/admin/defaults-resources.php', 'apps/mobile/lib/features/quran/presentation/memorize_screen.dart'),
            'tests' => $t($php('m4_defaults_test.php'), $dart('features/quran/memorize_test.dart'), $dart('features/worship/regional_defaults_m4_test.dart')), 'negative' => 'تكرار أو نطاق خارج الحدود', 'compat' => 'تقدّم التحفيظ على الجهاز لا يمسّه تغيير الافتراضيات',
            'rollback' => 'حذف الافتراضي', 'reader' => 'needs-release', 'needs' => $t('reader-defaults'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يطبّقها (معمل)؛ الهاتف NOT_RUN'],
        ['req' => 'REQ-020', 'title' => 'خدمة القرآن: الصحة والحصة', 'batch' => '05', 'source' => $t('hosting/admin/quran-resources.php', 'supabase/functions/quran/handler.ts'),
            'tests' => $t($php('m4_quran_test.php'), $php('m4_quran_view_test.php')), 'negative' => 'لا عمود لمفتاح أو IP؛ بلا جدول ← «غير متاح»', 'compat' => 'عرض فقط لجدول quran_service_status',
            'rollback' => 'جدول إضافي يُحذف', 'reader' => 'not-applicable', 'needs' => $t(), 'result' => 'PASS-LIMITED', 'limits' => 'لا مغذٍّ لجدول الصحة بعد: يظهر «غير متاح» حتى تكتب فيه خدمة القرآن بقرار نشر منفصل'],
        ['req' => 'REQ-021', 'title' => 'طرق الصلاة الإقليمية والإقامة', 'batch' => '06', 'source' => $t('hosting/admin/defaults-resources.php', 'apps/mobile/lib/features/prayer/domain/prayer_method.dart'),
            'tests' => $t($php('m4_defaults_test.php'), $dart('features/worship/regional_defaults_m4_test.dart'), $dart('features/prayer/iqama_test.dart')), 'negative' => 'طريقة ليست طريقة الدولة ولا من القائمتين المسموحتين، فاصل إقامة خارج الحد',
            'compat' => 'المطابقة مع fixture مثبّت من adhan_dart 2.0.1 (ليس مرجعًا شرعيًا)', 'rollback' => 'حذف الافتراضي الإقليمي', 'reader' => 'needs-release', 'needs' => $t('regional-prayer-defaults'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يطبّقها لكل دولة (معمل)؛ لا مراجعة شرعية للطرق'],
        ['req' => 'REQ-023', 'title' => 'القبلة', 'batch' => '06', 'source' => $t('hosting/admin/defaults-resources.php', 'apps/mobile/lib/features/qibla/presentation/qibla_screen.dart'),
            'tests' => $t($php('m4_defaults_test.php'), $dart('features/worship/regional_defaults_m4_test.dart')), 'negative' => 'نص إرشاد يمسّ الحساب مرفوض', 'compat' => 'الحساب المحلي للاتجاه لا يتغير؛ إرشاد نصي فقط',
            'rollback' => 'حذف سطر الإرشاد', 'reader' => 'needs-release', 'needs' => $t('qibla-guidance'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يعرض السطر (معمل)؛ مستشعر البوصلة NOT_RUN'],
        ['req' => 'REQ-024', 'title' => 'التقويم الهجري ورمضان', 'batch' => '06', 'source' => $t('hosting/admin/defaults-resources.php', 'hosting/admin/manage.php'),
            'tests' => $t($php('m4_defaults_test.php'), $php('m4_defaults_publish_test.php'), $dart('features/ramadan/ramadan_test.dart')), 'negative' => 'تعديل أكثر من يومين، مناسبة مجهولة، تواريخ رمضان خارج المدى', 'compat' => 'التقويم مستقل عن الثيم وعن الإشعارات (اختبار فصل)',
            'rollback' => 'حذف التعديل', 'reader' => 'mixed', 'needs' => $t('calendar-overrides'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يطبّق التعديل والمناسبات (معمل)؛ المثبّت يقرأ تواريخ رحلة رمضان فقط'],
        ['req' => 'REQ-025', 'title' => 'الأذكار والروتين: الترتيب', 'batch' => '07', 'source' => $t('hosting/admin/worship-resources.php', 'hosting/admin/content.php', 'apps/mobile/lib/features/adhkar/data/adhkar_catalog.dart'),
            'tests' => $t($php('m4_worship_test.php'), $php('m4_worship_publish_test.php'), $dart('features/adhkar/adhkar_order_m4_test.dart')), 'negative' => 'ترتيب يضيف أو يحذف أو يكرر مرفوض',
            'compat' => 'العدّادات بمعرّف اليوم/المجموعة/الذكر/الصيغة فلا يتأثر بالموضع', 'rollback' => 'ترتيب عكسي بالمعرّفات نفسها', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS', 'limits' => 'الهاتف NOT_RUN'],
        ['req' => 'REQ-026', 'title' => 'الأدعية ومراجع الآيات', 'batch' => '07', 'source' => $t('hosting/admin/worship-resources.php', 'hosting/admin/content.php'),
            'tests' => $t($php('m4_worship_test.php'), $php('m4_worship_publish_test.php'), $php('m4_worship_view_test.php')), 'negative' => 'مدى آيات خارج السورة أو ناقص، دعاء غير معتمد، اعتماد مزوّر لا يكفي',
            'compat' => 'أهلية REQ-205 تُسجَّل (مرجع سليم + اعتماد للنص الحالي) بلا جدولة', 'rollback' => 'سحب الاعتماد أو إعادة المسودة', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS', 'limits' => 'الاعتماد قرار المالك وليس مراجعة دينية من الكود'],
        ['req' => 'REQ-027', 'title' => 'حصن المسلم: الاستعادة', 'batch' => '07', 'source' => $t('hosting/admin/worship-resources.php', 'hosting/admin/content.php'),
            'tests' => $t($php('m4_worship_test.php'), $php('m4_worship_publish_test.php'), $php('m4_worship_view_test.php')), 'negative' => 'نسخة غير معتمدة أو بمعرّف آخر أو الحالية مرفوضة؛ الاستعادة لا تعتمد نفسها',
            'compat' => 'تحت المعرّف نفسه؛ آخر ٥ نسخ معتمدة', 'rollback' => 'الاستعادة نفسها مراجعة ثم نشر بمعاينة', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS', 'limits' => 'الهاتف NOT_RUN'],
        ['req' => 'REQ-028', 'title' => 'الأسماء والفضائل: مصدر واعتماد', 'batch' => '07', 'source' => $t('hosting/admin/worship-resources.php', 'hosting/admin/advanced.php'),
            'tests' => $t($php('m4_worship_test.php'), $php('m4_worship_publish_test.php')), 'negative' => 'اسم بلا HTTPS أو فضيلة بلا مصدر أو تعديل بعد الاعتماد ← غير معتمد', 'compat' => 'يُفحص ما تغيّر فقط؛ مشكلة قديمة لم تُلمس لا توقف غيرها',
            'rollback' => 'إرجاع المسودة', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS', 'limits' => 'لا مراجعة دينية (خارج النطاق)'],
        ['req' => 'REQ-029', 'title' => 'الزكاة: الإعدادات ومصدر السعر', 'batch' => '07', 'source' => $t('hosting/admin/worship-resources.php', 'apps/mobile/lib/features/zakat/domain/zakat.dart'),
            'tests' => $t($php('m4_worship_test.php'), $php('m4_worship_view_test.php'), $dart('features/adhkar/adhkar_order_m4_test.dart'), $dart('features/zakat/zakat_test.dart')), 'negative' => 'أي مفتاح معادلة، وحدة غير الجرام، عملة غير مدعومة، تاريخ مستقبلي، عملتان',
            'compat' => 'المعادلة ثابتة في التطبيق؛ سعر المالك مرجعي بمصدره وتاريخه ومدة صلاحيته', 'rollback' => 'حذف الإعداد', 'reader' => 'needs-release', 'needs' => $t('zakat-presets'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يعرض السعر بمصدره وعمره (معمل)؛ المعادلة ثابتة في الكود'],
        ['req' => 'REQ-030', 'title' => 'التسبيح والختمة: الافتراضيات', 'batch' => '07', 'source' => $t('hosting/admin/worship-resources.php', 'apps/mobile/lib/features/tasbih/application/tasbih_controller.dart', 'apps/mobile/lib/features/worship/data/daily_reading_plan.dart'),
            'tests' => $t($php('m4_worship_test.php'), $dart('features/adhkar/adhkar_order_m4_test.dart'), $dart('features/tasbih/tasbih_test.dart'), $dart('features/worship/khatma_test.dart')), 'negative' => 'عبارة أو هدف أو وتيرة خارج قوائم التطبيق',
            'compat' => 'أي عدّاد أو خطة مخزّنة تُعدّ اختيارًا لصاحبها وتبقى كاملة', 'rollback' => 'حذف الافتراضي', 'reader' => 'needs-release', 'needs' => $t('tasbih-khatma-defaults'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يطبّقها على من لا عدّاد ولا خطة له (معمل)'],
        ['req' => 'REQ-032', 'title' => 'قصص الأنبياء: ترتيب الحلقات', 'batch' => '04', 'source' => $t('hosting/admin/library-m4.php', 'hosting/admin/stories.php'),
            'tests' => $t($php('m4_library_test.php'), $php('m4_library_publish_test.php'), $dart('features/library/library_series_identity_test.dart')), 'negative' => 'ترتيب يغيّر المصدر أو النص أو مرجع التشغيل مرفوض', 'compat' => 'القارئ يرتّب بالرقم ويتجاهل order',
            'rollback' => 'حذف الترتيب المخصص', 'reader' => 'needs-release', 'needs' => $t('episode-order'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يرتّب ويشغّل بالترتيب الجديد (معمل)؛ الصوت المسموع NOT_RUN'],
        ['req' => 'REQ-033', 'title' => 'السلاسل: الأسماء القديمة والمواسم', 'batch' => '04', 'source' => $t('hosting/admin/library-m4.php', 'hosting/admin/library-media.php'),
            'tests' => $t($php('m4_library_test.php'), $php('m4_library_publish_test.php')), 'negative' => 'اسم قديم يصطدم بمعرّف، موسم مكرر الترتيب', 'compat' => 'الروابط القديمة تُحلّ بالاسم البديل',
            'rollback' => 'حذف الاسم البديل', 'reader' => 'needs-release', 'needs' => $t('series-aliases', 'series-covers'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يفتح الاسم القديم ويعرض الغلاف (معمل)؛ نشر الغلاف يحتاج اعتماد أربع شاشات مقيسة'],
        ['req' => 'REQ-035', 'title' => 'المقالات: دورة الحياة', 'batch' => '04', 'source' => $t('hosting/admin/articles-m4.php', 'hosting/admin/articles-model.php'),
            'tests' => $t($php('m4_articles_test.php'), $dart('features/articles/article_lifecycle_feed_test.dart')), 'negative' => 'مسحوب أو مسودة لا يظهر من أي نسخة مخزّنة', 'compat' => 'أهلية تُختبر عند القراءة (ليست جدولة REQ-205)',
            'rollback' => 'استعادة المقال', 'reader' => 'mixed', 'needs' => $t('single-language-articles'), 'result' => 'PASS-LIMITED', 'limits' => 'لا جدولة (M5)'],
        ['req' => 'REQ-038', 'title' => 'مزوّد الحديث الخارجي', 'batch' => '04', 'source' => $t('hosting/admin/hadith-providers.php', 'apps/mobile/lib/features/hadith/data/hadeeth_enc.dart'),
            'tests' => $t($php('m4_hadith_provider_test.php'), $dart('features/hadith/hadeeth_enc_outage_test.dart')), 'negative' => 'عنوان حر أو عزو أو درجة مرفوض؛ انقطاع بلا بديل صالح', 'compat' => 'قائمة مدعومة ثابتة؛ لا نسخة مسحوبة من الكاش',
            'rollback' => 'اختيار المزوّد السابق', 'reader' => 'needs-release', 'needs' => $t('hadith-provider-choice'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يتبع المزوّد وبديله (معمل)؛ الشبكة الفعلية NOT_RUN'],
        ['req' => 'REQ-040', 'title' => 'الدروس والاختبارات العامة (رحلات)', 'batch' => '03', 'source' => $t('hosting/admin/journeys-conformance.php', 'hosting/admin/journeys-public.php'),
            'tests' => $t($php('journeys_conformance_test.php'), $php('journeys_control_test.php')), 'negative' => 'معرّف ناقص أو مكرر أو زائد، لغة ناقصة', 'compat' => 'تقرير هوية ثلاثة أنواع للدرس بلا دمج',
            'rollback' => 'withdraw/restore', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS-LIMITED', 'limits' => '٩٧ مسودة كاملة باللغتين موجودة محليًا وطابقت المرجع في المعمل؛ لم تُراجع بشريًا ولم تُستورد؛ المحتوى الحيّ NOT_RUN'],
        ['req' => 'REQ-041', 'title' => 'رحلات الإيمان: التفعيل والظهور', 'batch' => '03', 'source' => $t('hosting/admin/journeys-control.php', 'hosting/admin/journeys-admin.php'),
            'tests' => $t($php('journeys_control_test.php'), $php('journeys_admin_m4_test.php'), $dart('features/journeys/journey_snapshot_change_test.dart')), 'negative' => 'تفعيل جماعي مرفوض، نافذة إتاحة مجاوزة، رحلة موقوفة لا تعود من بيانات مدمجة', 'compat' => 'الاختيارات الموجودة محفوظة، المفتاح العام يتذكر الاختيارات',
            'rollback' => 'jrnControlRollbackSchema واستعادة الإعدادات', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS-LIMITED', 'limits' => 'الهاتف NOT_RUN؛ نافذة الإتاحة لا تعرفها التطبيقات القديمة'],
        ['req' => 'REQ-042', 'title' => 'رحلة التفسير', 'batch' => '03', 'source' => $t('hosting/admin/tafsir-journey-admin.php', 'apps/mobile/lib/features/tafsir_journey/domain'),
            'tests' => $t($php('tafsir_journey_model_test.php'), $dart('features/journeys/journey_snapshot_change_test.dart'), $dart('features/tafsir_journey/journey_catch_up_test.dart')), 'negative' => 'نص مسحوب لا يعود، ETag قديم ← 200 ثم 304', 'compat' => 'ما يقرؤه القارئ القديم متطابق حرفيًا قبل/بعد المراجعة',
            'rollback' => 'نسخة سابقة بالمعاينة', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS-LIMITED', 'limits' => 'علاقات القرآن الحقيقية NOT_RUN'],
        ['req' => 'REQ-043', 'title' => 'دروس الرحلات الموحّدة', 'batch' => '03', 'source' => $t('hosting/admin/journeys-editor.php', 'hosting/admin/lessons-model.php'),
            'tests' => $t($php('journeys_editor_test.php'), $php('journeys_admin_m4_test.php')), 'negative' => 'تعديل النص المحمي مرفوض، أساس قديم لدرس مرفوض', 'compat' => 'تعديل الدرس = نسخة جديدة غير قابلة للتغيير في مخزن الدروس',
            'rollback' => 'نشر نسخة سابقة بمعاينة', 'reader' => 'current', 'needs' => $t(), 'result' => 'PASS', 'limits' => 'التعديل جُرّب على درس صناعي'],
        ['req' => 'REQ-044', 'title' => 'المنهج: وحدات اختيارية', 'batch' => '01', 'source' => $t('hosting/admin/academy-curriculum.php', 'hosting/admin/academy-catalog.php', 'apps/mobile/lib/features/academy/domain/academy_path.dart'),
            'tests' => $t($php('academy_curriculum_test.php'), $php('academy_curriculum_admin_test.php'), $php('academy_catalog_test.php'), $php('academy_catalog_http_test.php'), $dart('features/academy/academy_optional_unit_compat_test.dart'), $dart('features/academy/m4_learner_journey_test.dart')), 'negative' => 'نشر درس وحدة بالطريقة القديمة مرفوض؛ بصمة الإسقاطات القديمة تتغير ← يُرفض',
            'compat' => 'المسار المطلوب في Flutter لا يتغير (إسقاطات v2/v3 بايت ببايت)', 'rollback' => 'سحب إصدار المنهج', 'reader' => 'needs-release', 'needs' => $t('optional-units', 'academy-catalog'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يدرس الوحدات والمناهج الجديدة حتى الشهادة (معمل)؛ المثبّت لا يعرفها'],
        ['req' => 'REQ-046', 'title' => 'الأنشطة والاختبارات والأسئلة', 'batch' => '02', 'source' => $t('hosting/admin/academy-assessment.php', 'hosting/admin/academy-model.php', 'hosting/admin/academy-catalog.php'),
            'tests' => $t($php('academy_assessment_test.php'), $php('academy_assessment_admin_test.php'), $php('academy_catalog_test.php'), $dart('features/academy/academy_progression_preserved_test.dart')), 'negative' => 'مرجع سؤال محذوف تحت اختبار منشور، تسريب مفتاح الإجابة للطالب', 'compat' => 'الحكم مخزّن مع المحاولة؛ لا نتيجة قديمة تُعاد',
            'rollback' => 'نشر نسخة سابقة بالمعاينة', 'reader' => 'needs-release', 'needs' => $t('attempt-limits', 'academy-catalog'), 'result' => 'PASS', 'limits' => 'لا محتوى أكاديمي حقيقي في التجربة'],
        ['req' => 'REQ-048', 'title' => 'التدرّج والإتمام', 'batch' => '02', 'source' => $t('hosting/admin/academy-progression.php', 'hosting/admin/academy-catalog-rules.php', 'apps/mobile/lib/features/academy/domain/academy_path.dart'),
            'tests' => $t($php('academy_assessment_test.php'), $php('academy_curriculum_test.php'), $php('academy_catalog_fixtures_test.php'), $dart('features/academy/academy_progression_preserved_test.dart'), $dart('features/academy/m4_learner_journey_test.dart')), 'negative' => 'دورة متطلبات (ذاتية أو مباشرة أو غير مباشرة) مرفوضة', 'compat' => 'ما أُنجز لا يُسحب عند تغيير الدرجة أو إضافة درس',
            'rollback' => 'سحب المنهج؛ سجلات المتعلم باقية', 'reader' => 'needs-release', 'needs' => $t('progression-prerequisites', 'academy-catalog'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يطبّق القواعد (معمل)؛ المثبّت لا يقرؤها'],
        ['req' => 'REQ-049', 'title' => 'الشهادات', 'batch' => '02', 'source' => $t('hosting/admin/academy-certificates.php', 'apps/mobile/lib/features/academy/domain/certificate_template.dart'),
            'tests' => $t($php('academy_certificates_test.php'), $dart('features/academy/academy_certificate_template_test.dart'), $dart('features/academy/academy_certificates_test.dart')), 'negative' => 'حقل {name} أو HTML أو رابط أو جملة بلغة واحدة مرفوض', 'compat' => 'الاسم يبقى على الجهاز فقط',
            'rollback' => 'سحب القالب', 'reader' => 'needs-release', 'needs' => $t('certificate-template'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يجلب النص ويصدر الشهادة (معمل)؛ الهاتف NOT_RUN'],
        ['req' => 'REQ-052', 'title' => 'افتراضيات تشغيل الصوت', 'batch' => '06', 'source' => $t('hosting/admin/defaults-resources.php', 'apps/mobile/lib/core/audio/audio_playback.dart'),
            'tests' => $t($php('m4_defaults_test.php'), $php('m4_defaults_publish_test.php'), $dart('features/worship/regional_defaults_m4_test.dart')), 'negative' => 'سرعة خارج القائمة، تشغيل جارٍ لا يُقطع بتغيير افتراضي', 'compat' => 'الإعداد الصريح محترم والتشغيل الجاري لا يتأثر',
            'rollback' => 'حذف الافتراضي', 'reader' => 'needs-release', 'needs' => $t('reader-defaults'), 'result' => 'PASS-LIMITED', 'limits' => 'القارئ القادم يطبّقها على من لم يختر (معمل)؛ الصوت المسموع NOT_RUN'],
    ];
}

/**
 * M4-14: the owner's own list ("what will I be able to manage?"), one row per thing. [where] is the admin page, [do] the
 * action there, [now] what still stands between the owner and real users: "server" = deploy and switch on M1–M4, the app
 * people have reads it already; "release" = that, and a new app release; "decision" = something only the owner can settle
 * first; "protected" = refused on purpose. All of it works in the lab. [needs] names the entries of m4ReleaseNeeds().
 *
 * @return list<array{area: string, item: string, where: string, do: string, now: string, needs: list<string>, tests: list<string>, undo: string, note: string}>
 */
function m4AcceptanceOwnerList(): array
{
    $p = static fn (string $f): string => 'hosting/tests/' . $f . '_test.php';
    $d = static fn (string $f): string => 'apps/mobile/test/' . $f . '_test.dart';
    $made = $d('features/academy/academy_made_server');
    $screens = $d('core/managed_feeds_screens');
    $row = static fn (string $area, string $item, string $where, string $do, string $now, array $needs, array $tests, string $undo, string $note = ''): array => compact('area', 'item', 'where', 'do', 'now', 'needs', 'tests', 'undo', 'note');
    $back = 'نشر النسخة السابقة أو سحبها بمعاينة';
    $draft = 'إرجاع القيمة ثم نشر بمعاينة';
    return [
        $row('الأكاديمية', 'المستويات', 'academy', 'إنشاء وتسمية وترتيب وأرشفة', 'release', ['academy-catalog'], [$p('academy_catalog'), $p('academy_catalog_http'), $made], $back, 'المستويات الثلاثة الحالية تُسمّى وتُرتّب ولا يتغير معرّفها'),
        $row('الأكاديمية', 'المواد', 'academy', 'إنشاء وتسمية وترتيب وأرشفة', 'release', ['academy-catalog'], [$p('academy_catalog'), $made], $back),
        $row('الأكاديمية', 'المناهج', 'academy', 'منهج كامل ثم نشره مرة واحدة', 'release', ['academy-catalog'], [$p('academy_catalog_http'), $made], $back, 'جُرّب ٣٠ درسًا و٥ امتحانات من الصفحات نفسها'),
        $row('الأكاديمية', 'الوحدات', 'academy', 'وحدة داخل مادة، واختيارية', 'release', ['optional-units', 'academy-catalog'], [$p('academy_curriculum'), $d('features/academy/academy_made')], $back),
        $row('الأكاديمية', 'الدروس', 'academy', 'كتابة ونشر؛ ودرس جديد في منهج جديد', 'server', [], [$p('academy_lesson_editor'), $p('academy_editor'), $d('features/academy/academy_reader')], $back, 'دروس المواد الحالية تصل المثبّت؛ درس في مادة جديدة يحتاج الإصدار القادم'),
        $row('الأكاديمية', 'الأسئلة', 'academy', 'سؤال وخيارات ونسخة لكل تعديل', 'server', [], [$p('academy_review'), $p('academy_feed_v3'), $d('features/academy/academy_practice')], $back, 'الإجابات لا تخرج في الامتحان'),
        $row('الأكاديمية', 'الامتحانات', 'academy', 'امتحان وحدة أو مادة أو مستوى', 'release', ['academy-catalog', 'attempt-limits'], [$p('academy_catalog'), $p('academy_exam_runtime'), $made], $back),
        $row('الأكاديمية', 'درجات النجاح', 'academy', 'تعديل الدرجة بمعاينة أثرها', 'release', ['academy-catalog'], [$p('academy_assessment'), $p('academy_assessment_admin'), $made], $back, 'محاولة قديمة تحتفظ بحكمها'),
        $row('الأكاديمية', 'شروط الانتقال', 'academy', 'متطلبات قبل فتح المستوى أو المادة', 'release', ['progression-prerequisites', 'academy-catalog'], [$p('academy_catalog'), $p('academy_catalog_fixtures'), $d('features/academy/academy_path')], $back, 'ما فُتح لدارس لا يُغلق'),
        $row('الأكاديمية', 'متطلبات إتمام المستوى', 'academy', 'دروس وامتحانات لازمة', 'release', ['academy-catalog'], [$p('academy_catalog_fixtures'), $d('features/academy/academy_path')], $back),
        $row('الأكاديمية', 'الشهادات', 'academy', 'نص الشهادة بالعربية والإنجليزية', 'release', ['certificate-template'], [$p('academy_certificates'), $made], $back, 'الاسم على جهاز الدارس فقط'),
        $row('الأكاديمية', 'الرحلات التعليمية', 'journeys', 'تفعيل وإخفاء من الرئيسية وترتيب ونافذة إتاحة وتعديل درس', 'server', [], [$p('journeys_control'), $p('journeys_editor'), $p('journeys_admin_m4'), $d('features/journeys/journeys_control_m4')], 'استعادة الإعدادات السابقة', 'نافذة الإتاحة وغلاف الرحلة يحتاجان الإصدار القادم'),
        $row('الأكاديمية', 'المرفقات', 'academy', 'رفع وربط وفك', 'release', ['academy-catalog'], [$p('academy_media'), $p('academy_catalog_http'), $made], $back, 'مرفقات الدروس الحالية يقرؤها المثبّت'),
        $row('الأكاديمية', 'حفظ تقدّم الطلاب ونتائجهم', 'academy', 'لا إجراء: يُحفظ وحده عند كل تغيير', 'server', [], [$p('academy_curriculum'), $d('features/academy/academy_progression_preserved'), $d('features/academy/m4_learner_journey')], 'لا يُمسّ'),
        $row('المكتبة', 'قصص الأنبياء', 'library_catalog', 'ترتيب الحلقات وعناوين ونصوص وإخفاء تسجيل', 'release', ['episode-order'], [$p('m4_library'), $p('m4_library_publish'), $screens], $draft, 'العناوين والنصوص والإخفاء يقرؤها المثبّت؛ الترتيب وحده ينتظر'),
        $row('المكتبة', 'السيرة النبوية', 'library_catalog', 'ترتيب ومواسم وسحب واسم قديم', 'release', ['episode-order', 'series-aliases'], [$p('m4_library'), $d('core/managed_feeds'), $screens], $draft),
        $row('المكتبة', 'الصحابة', 'library_catalog', 'ترتيب ومواسم وسحب واسم قديم', 'release', ['episode-order', 'series-aliases'], [$p('m4_library'), $d('core/managed_feeds'), $screens], $draft),
        $row('المكتبة', 'السلاسل', 'library_catalog', 'إضافة سلسلة وترتيبها وغلافها', 'release', ['series-covers', 'series-aliases'], [$p('m4_library_publish'), $p('m4_screen'), $screens], $draft, 'السلسلة نفسها يقرؤها المثبّت؛ الغلاف بعد اعتماد أربع شاشات'),
        $row('المكتبة', 'المواسم والحلقات', 'library_catalog', 'مواسم وترتيب، والرقم مرجع ثابت', 'release', ['episode-order'], [$p('m4_library'), $screens], $draft),
        $row('المكتبة', 'المقالات', 'library_catalog', 'سحب واستعادة، ومقال بلغة واحدة', 'release', ['single-language-articles'], [$p('m4_articles'), $d('features/articles/article_lifecycle_feed'), $screens], 'استعادة المقال', 'المقال باللغتين وسحبه يصلان المثبّت'),
        $row('المكتبة', 'الأحاديث', 'hadith_editor', 'تحرير ومراجعة ونشر، واختيار المزوّد', 'release', ['hadith-provider-choice'], [$p('hadith_direct_publication'), $p('m4_hadith_provider'), $d('features/hadith/local/hadith_providers_m4')], $back, 'الأحاديث والحزم يقرؤها المثبّت؛ اختيار المزوّد ينتظر'),
        $row('المكتبة', 'الفقه المقارن', 'fiqh_editor', 'مسائل ومصادر وتصنيفات', 'server', [], [$p('m1_publish_gate'), $p('fiqh_review'), $d('features/fiqh/fiqh_catalog')], $back),
        $row('المكتبة', 'العلاقات بين المحتوى', 'relationships', 'نشر جماعي وسحب بمعاينة', 'server', [], [$p('m1_publish_gate'), $p('relationships_export'), $d('features/hadith/local/hadith_relationships')], $back),
        $row('القرآن', 'القراء', 'quran_catalog', 'تفعيل وإيقاف', 'server', [], [$p('m4_quran'), $d('features/quran/offline_recitations')], $draft),
        $row('القرآن', 'بيانات كل قارئ', 'quran_catalog', 'رواية وصورة وترخيص وسور موقوفة', 'release', ['reciter-details'], [$p('m4_quran'), $screens], $draft),
        $row('القرآن', 'مصادر الصوت', 'quran_catalog', 'ترتيب وإيقاف من القائمة المعتمدة', 'release', ['quran-audio-sources'], [$p('quran_editions'), $d('features/quran/published_quran')], $draft, 'مصدر من خارج القائمة يحتاج كودًا'),
        $row('القرآن', 'طبعات المصحف', 'quran_catalog', 'استيراد وفحص ومعاينة وإيقاف وعودة', 'decision', ['quran-new-edition', 'quran-edition-availability'], [$p('quran_editions_http'), $d('features/quran/hosted_mushaf'), $d('features/quran/mushaf_real_v1')], 'إيقاف الطبعة، وملفات المستخدم تبقى', 'شروط خط المجمّع تُقرأ قبل نشر QPC V1؛ ثم إصدار واحد يكفي لكل طبعة من البروتوكول نفسه'),
        $row('القرآن', 'التفاسير المدعومة', 'tafsir', 'نشر نسخة وسحبها وبيانات الكتاب', 'server', [], [$p('m1_publish_tafsir'), $d('features/tafsir/tafsir_remote')], $back),
        $row('القرآن', 'الترجمات المدعومة', 'quran_catalog', 'تشغيل وإيقاف من القائمة المعتمدة', 'release', ['translation-catalog'], [$p('m4_quran'), $d('features/quran/unified_reader')], $draft, 'ترجمة من خارج القائمة تحتاج كودًا'),
        $row('القرآن', 'إعدادات القراءة', 'defaults_catalog', 'وضع وحجم وورق لمن لم يختر', 'release', ['reader-defaults'], [$p('m4_defaults'), $d('core/managed_feeds'), $d('features/quran/mushaf_fixed_page')], $draft, 'اختيار المستخدم أقوى دائمًا'),
        $row('القرآن', 'إعدادات الحفظ', 'defaults_catalog', 'عدد التكرار والعرض', 'release', ['reader-defaults'], [$p('m4_defaults'), $d('features/quran/memorize')], $draft),
        $row('القرآن', 'إعدادات الاستماع', 'defaults_catalog', 'سرعة البداية', 'release', ['reader-defaults'], [$p('m4_defaults'), $d('core/managed_feeds')], $draft, 'لا يُقطع صوت شغال'),
        $row('القرآن', 'الخدمات الخارجية', 'quran_catalog', 'حالة الخدمة، وتفعيل وبديل للمدعوم', 'decision', ['quran-audio-sources', 'hadith-provider-choice'], [$p('m4_quran_view'), $p('m4_hadith_provider'), $d('features/hadith/hadeeth_enc_outage')], $draft, 'قياس حالة خدمة القرآن يحتاج نشر مغذّيه بقرار منفصل؛ والمفاتيح لا تُعرض'),
        $row('القرآن', 'نص القرآن', 'quran_catalog', 'للقراءة فقط: لا حقل ولا إجراء يعدّله', 'protected', [], [$p('m4_acceptance'), $p('quran_editions'), $d('features/quran/verse_image')], 'لا شيء', 'الطبعة التي تنقص كلمة أو آية تُرفض'),
        $row('العبادات', 'الأذكار', 'worship_catalog', 'نص ومصدر وترتيب ومجموعات', 'server', [], [$p('m4_worship'), $p('m4_worship_publish'), $d('features/adhkar/adhkar_order_m4')], $draft, 'العدّاد مربوط بالذكر لا بمكانه'),
        $row('العبادات', 'الأدعية', 'worship_catalog', 'إضافة ومرجع آيات واعتماد', 'server', [], [$p('m4_worship'), $p('m4_worship_view'), $d('features/worship/duas_and_radio')], $draft),
        $row('العبادات', 'حصن المسلم', 'worship_catalog', 'موضوعات واستعادة نسخة معتمدة', 'server', [], [$p('m4_worship_publish'), $p('hisn_ids'), $d('features/worship/adhkar_screens')], 'استعادة إحدى آخر خمس نسخ'),
        $row('العبادات', 'أسماء الله الحسنى', 'worship_catalog', 'نص ومصدر واعتماد', 'server', [], [$p('m4_worship'), $d('features/names/names')], $draft),
        $row('العبادات', 'فضائل الذكر', 'worship_catalog', 'نص ومصدر واعتماد', 'server', [], [$p('m4_worship'), $d('features/worship/adhkar_screens')], $draft),
        $row('العبادات', 'مواقيت الصلاة', 'defaults_catalog', 'طريقة الدولة وعصر الحنفية', 'release', ['regional-prayer-defaults'], [$p('m4_defaults'), $screens], $draft, 'الوقت نفسه يحسبه التطبيق'),
        $row('العبادات', 'إعدادات الحساب والإقامة حسب المنطقة', 'defaults_catalog', 'فواصل الإقامة لكل دولة', 'release', ['regional-prayer-defaults'], [$p('m4_defaults'), $d('features/worship/regional_defaults_m4')], $draft),
        $row('العبادات', 'التقويم الهجري', 'defaults_catalog', 'تقديم أو تأخير يوم أو يومين', 'release', ['calendar-overrides'], [$p('m4_defaults_publish'), $d('core/managed_feeds')], 'حذف التعديل'),
        $row('العبادات', 'المناسبات', 'defaults_catalog', 'تاريخ بعد الرؤية وإخفاء مناسبة', 'release', ['calendar-overrides'], [$p('m4_defaults'), $screens], 'حذف التعديل', 'تواريخ رحلة رمضان يقرؤها المثبّت'),
        $row('العبادات', 'الزكاة', 'worship_catalog', 'أساس النصاب وسعر مرجعي بمصدره', 'release', ['zakat-presets'], [$p('m4_worship'), $screens], 'حذف الإعداد', 'المعادلة ثابتة'),
        $row('العبادات', 'التسبيح', 'worship_catalog', 'عبارة وهدف البداية', 'release', ['tasbih-khatma-defaults'], [$p('m4_worship'), $screens], 'حذف الافتراضي'),
        $row('العبادات', 'الختمة', 'worship_catalog', 'صفحات الجلسة في البداية', 'release', ['tasbih-khatma-defaults'], [$p('m4_worship'), $screens], 'حذف الافتراضي'),
        $row('العبادات', 'القبلة', 'defaults_catalog', 'سطر إرشاد فقط', 'release', ['qibla-guidance'], [$p('m4_defaults'), $screens], 'حذف السطر', 'الاتجاه يحسبه الجهاز ولا يُعدَّل'),
    ];
}

/** The four extra owner scenarios of the plan (recorded under their original requirements, never counted twice). */
function m4AcceptanceScenarios(): array
{
    return [
        ['id' => 'M4-J1', 'reqs' => 'REQ-041/042', 'what' => 'رمضان وحدها، لا شيء، مخفية من الرئيسية مع بقاء الإتاحة، إيقاف واستئناف', 'proof' => 'hosting/tests/journeys_control_test.php', 'result' => 'PASS-LIMITED', 'limits' => 'لا هاتف'],
        ['id' => 'M4-J2', 'reqs' => 'REQ-040/043', 'what' => 'من تبويب الرحلات إلى الجلسة والدرس الكامل، نسخ غير قابلة للتغيير، معاينة بلا أثر على رحلات أخرى', 'proof' => 'hosting/tests/journeys_editor_test.php', 'result' => 'PASS-LIMITED', 'limits' => '٩٧ مسودة محلية غير مراجعة؛ لا استيراد'],
        ['id' => 'M4-Q1', 'reqs' => 'REQ-012', 'what' => 'طبعة ثالثة تجريبية من الحفظ إلى القراءة بلا اتصال ثم التراجع', 'proof' => 'apps/mobile/test/features/quran/mushaf_editions_m4_test.dart', 'result' => 'PASS-LIMITED', 'limits' => 'QPC V1 الحقيقي في القارئ القادم على الحاسوب؛ حقوق الخط والهاتف NOT_RUN'],
        ['id' => 'M4-Q2', 'reqs' => 'REQ-012/017', 'what' => 'سجل الخطوط: خط واجهة ≠ خط صفحات، لا رابط حر، «يحتاج إصدارًا»', 'proof' => 'hosting/tests/m4_quran_test.php', 'result' => 'PASS-LIMITED', 'limits' => 'الحزم الموقّعة قرار منفصل DEFERRED'],
    ];
}

/**
 * Every release need with the requirements that wait for it, derived from m4ReleaseNeeds() so the two cannot drift.
 * A need no installed reader can read is "app-release"; the layout preview is "not-verified" (the server previews are
 * simulations and never claim Flutter parity).
 */
function m4AcceptanceAvailability(): array
{
    $byReq = [];
    foreach (m4AcceptanceMatrix() as $row) foreach ($row['needs'] as $id) $byReq[$id][] = $row['req'];
    $out = [];
    foreach (m4ReleaseNeeds() as $need) {
        $out[] = ['id' => $need['id'], 'capability' => $need['capability'], 'status' => $need['id'] === 'layout-preview' ? 'not-verified' : 'app-release', 'reqs' => $byReq[$need['id']] ?? []];
    }
    return $out;
}

/** GATE-M4 as a table of conditions, each with the files that prove it (the acceptance test checks they exist). */
function m4AcceptanceGate(): array
{
    return [
        ['id' => 'ids', 'condition' => 'كل المعرّفات محفوظة (دروس، اختبارات، أسئلة، رحلات، أذكار، حصن، طبعات)', 'proof' => ['hosting/tests/m4_acceptance_test.php', 'hosting/tests/academy_curriculum_test.php', 'hosting/tests/m4_worship_test.php']],
        ['id' => 'progress', 'condition' => 'تقدّم المتعلم والنتائج التاريخية والشهادات المحلية باقية عبر تغيير المنهج والتراجع', 'proof' => ['apps/mobile/test/features/academy/m4_learner_journey_test.dart', 'apps/mobile/test/features/academy/academy_progression_preserved_test.dart']],
        ['id' => 'counters', 'condition' => 'العدّادات والخطط والمفضلة على الجهاز لا تتأثر بالترتيب أو بتغيير الافتراضيات', 'proof' => ['apps/mobile/test/features/adhkar/adhkar_order_m4_test.dart', 'hosting/tests/m4_defaults_test.php']],
        ['id' => 'quran-grading', 'condition' => 'لا تعديل ثيم أو منهج يغيّر نصًّا قرآنيًا مثبّتًا أو منطق التصحيح', 'proof' => ['hosting/tests/m4_acceptance_test.php', 'hosting/tests/m4_defaults_test.php', 'apps/mobile/test/features/academy/academy_progression_preserved_test.dart']],
        ['id' => 'legacy', 'condition' => 'العروض القديمة صالحة (إسقاطات v2/v3 والتغذية القديمة بلا تغيير)', 'proof' => ['hosting/tests/m4_acceptance_test.php', 'apps/mobile/test/features/academy/academy_optional_unit_compat_test.dart']],
        ['id' => 'pre', 'condition' => 'لا مسار نشر لمحتوى المتطلبات التسعة والعشرين يتجاوز معاينة وتأكيدًا مربوطًا بالخادم', 'proof' => ['hosting/tests/m4_acceptance_test.php', 'hosting/tests/m4_pre_bindings_test.php', 'hosting/tests/m4_targets_test.php']],
        ['id' => 'size', 'condition' => 'حجم الحزمة الموقعة الفعلية مقابل قرار REQ-142 (٢٥٦ كيلوبايت)', 'proof' => ['hosting/tests/m4_acceptance_test.php']],
        ['id' => 'rollback', 'condition' => 'استعادة مجرّبة محليًا لنشر مدمج', 'proof' => ['hosting/tests/m4_acceptance_test.php']],
    ];
}
