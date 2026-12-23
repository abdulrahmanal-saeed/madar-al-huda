<?php
declare(strict_types=1);

/*
 * M5-08: the acceptance table of milestone M5. One row for each of its 22 requirements in the plan's order, REQ-142 on a row of its own, the
 * clauses of the gate, and the owner's list: every ability, the page it is on and the version of the app it needs. Data only: nothing here reads
 * or writes content. m5_acceptance_test.php checks that the files exist, that the pages are real pages and, given the plan, that the rows are its own.
 * A verdict is a LOCAL one. Closing the milestone is the owner's decision after an independent review.
 */

/** The plan's list of the 22 requirements of M5, in order. */
const M5_REQUIREMENTS = ['REQ-001', 'REQ-004', 'REQ-005', 'REQ-006', 'REQ-009', 'REQ-010', 'REQ-053', 'REQ-102', 'REQ-103', 'REQ-104', 'REQ-114', 'REQ-121', 'REQ-124', 'REQ-125', 'REQ-126', 'REQ-127', 'REQ-128',
    'REQ-129', 'REQ-130', 'REQ-138', 'REQ-205', 'REQ-207'];
/** PASS: proved here on synthetic data. PASS-LIMITED: proved, and `limits` names what a computer cannot prove. DEFERRED: waits for a decision, and is not a success. */
const M5_VERDICTS = ['PASS', 'PASS-LIMITED', 'DEFERRED'];
/** Which app shows it: 0 any version, 7 the coming one, null nothing of it is in the app. */
const M5_BUILDS = [0, 7, null];

/** @return list<array{req: string, title: string, batch: string, page: string, build: ?int, tests: list<string>, negative: string, undo: string, result: string, limits: string}> */
function m5AcceptanceMatrix(): array
{
    $php = static fn (string ...$f): array => array_map(static fn (string $n): string => "hosting/tests/{$n}_test.php", $f);
    $app = static fn (string ...$f): array => array_map(static fn (string $n): string => "apps/mobile/test/{$n}_test.dart", $f);
    $row = static fn (string $req, string $title, string $batch, string $page, ?int $build, array $tests, string $negative, string $undo, string $result, string $limits): array => compact('req', 'title', 'batch', 'page', 'build', 'tests', 'negative', 'undo', 'result', 'limits');
    $phone = 'هاتف حقيقي NOT_RUN';
    return [
        $row('REQ-001', 'القوائم والشريط السفلي والجانبي', '06', 'screens', 7, [...$php('screens', 'screen_http'), ...$app('app/screen_blocks', 'core/config/screen_layout')], 'أقل من 3 تبويبات أو أكثر من 5، وتبويب الرئيسية محذوف', 'تراجع، ثم «العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-004', 'إعلان الرئيسية', '05', 'publication', 0, $php('campaign_surfaces', 'publication_jobs', 'publication_http'), 'رابط غير آمن، لغة ناقصة، إعلان منتهٍ على قارئ قديم', 'إيقاف من مواعيد النشر', 'PASS-LIMITED', $phone . '. نهاية الإعلان تُحسب عند تحميل الإعدادات'),
        $row('REQ-005', 'السلايدر الترويجي', '05', 'library_promo', 0, [...$php('campaign_surfaces', 'library_promo'), ...$app('features/library/library_promo_carousel')], 'سحب بطاقة من المنتصف ومن الآخر', 'إعادة البطاقة من المسودة', 'PASS-LIMITED', $phone),
        $row('REQ-006', 'كارت الرئيسية وودجت أندرويد', '05', 'widget_content', 0, [...$php('widget_content', 'campaign_surfaces'), ...$app('features/home/widget_content')], 'محتوى بلغة واحدة أو أطول من المساحة', 'إرجاع المسودة', 'PASS-LIMITED', 'الودجت على شاشة هاتف حقيقي NOT_RUN. شكله الأصلي لم يتغير'),
        $row('REQ-009', 'جدولة تصميم المواسم', '05', 'campaigns', 7, [...$php('campaign_schedule', 'campaigns', 'campaign_http', 'publication_release', 'm5_owner_journey'), ...$app('core/config/campaign_schedule', 'core/config/campaign_runtime', 'app/m5_owner_journey')], 'تداخل بالأولوية نفسها، موعد انتهى، حدود الموسم من غير إنترنت', 'إيقاف الحملة', 'PASS-LIMITED', $phone),
        $row('REQ-010', 'نصوص الواجهة والبداية', '07', 'app_look', 7, [...$php('design', 'design_http'), ...$app('core/config/style', 'app/look', 'app/first_run')], 'لغة ناقصة، ونص موافقة أو تحذير لا حقل له', '«العودة للأصل» في تبويب النصوص', 'PASS-LIMITED', $phone),
        $row('REQ-053', 'فهرس الوسائط', '01', 'media_center', null, $php('media_index', 'media_center_http', 'm5_owner_journey'), 'فحص ناقص يمنع أي إزالة، ومرجع تاريخي يحمي الملف', 'الفهرس قراءة فقط', 'PASS-LIMITED', 'بيانات الإنتاج NOT_RUN حتى بروفة الإطلاق'),
        $row('REQ-102', 'شعارات المواسم وزينتها', '05', 'campaigns', 7, [...$php('campaigns', 'campaign_http'), ...$app('core/config/campaign_runtime')], 'قص يخفي أكثر من 40%، صورة مفقودة أو تالفة، مستخدم أغلق الزينة', 'إيقاف الحملة', 'PASS-LIMITED', $phone . '. رسومات الحج والأضحى ينتظرها المالك'),
        $row('REQ-103', 'الاسم داخل التطبيق والترحيب', '07', 'app_look', 7, [...$php('design', 'design_http'), ...$app('app/look', 'app/startup_splash')], 'لغة ناقصة. الاسم المثبّت على الهاتف لا حقل له', '«العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-104', 'الرسومات وشاشات البداية', '07', 'app_look', 7, [...$php('design', 'design_http'), ...$app('app/look', 'app/first_run')], 'علامة Google وترتيب الأذونات لا يتغيران، صورة لوضع واحد مرفوضة', '«العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-114', 'شاشة البداية ومؤشر التحميل', '07', 'app_look', 7, [...$php('design'), ...$app('app/startup_splash', 'app/look')], 'حدها 1.8 ثانية وتُتخطى دائمًا، ولا تقدّم وهميًا', '«العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-121', 'الظلال والارتفاع', '07', 'app_look', 7, [...$php('design'), ...$app('app/look', 'core/config/style')], 'درجة غير مسجلة مرفوضة', '«العودة للأصل»', 'DEFERRED', 'الشكل PASS محليًا. القياس على حدود الأداء ينتظر قرار DEC-04 وهاتفًا'),
        $row('REQ-124', 'أيقونات التنقل وشكله', '06', 'screens', 7, [...$php('screens', 'screen_http'), ...$app('app/screen_blocks', 'core/config/screen_layout')], 'أيقونة غير مسجلة مرفوضة', 'تراجع، ثم «العودة للأصل»', 'PASS-LIMITED', $phone . '. قارئ شاشة حقيقي NOT_RUN'),
        $row('REQ-125', 'النوافذ والأوراق السفلية', '07', 'app_look', 7, [...$php('design'), ...$app('app/look')], 'تأكيد الحذف يبقى كما هو', '«العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-126', 'الحقول والتحقق', '07', 'app_look', 7, [...$php('design'), ...$app('app/look')], 'الشكل وحده يتغير، قواعد التحقق ثابتة', '«العودة للأصل»', 'PASS-LIMITED', $phone . '. قارئ شاشة حقيقي NOT_RUN'),
        $row('REQ-127', 'التحميل والتقدم', '07', 'app_look', 7, [...$php('design'), ...$app('app/look')], 'لا حالة اكتمال وهمية، والوصف باقٍ لقارئ الشاشة', '«العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-128', 'الانتقالات والحركة', '07', 'app_look', 7, [...$php('design'), ...$app('app/look')], '«تقليل الحركة» أقوى من أي اختيار', '«العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-129', 'حالات الفراغ والخطأ', '07', 'app_look', 7, [...$php('design', 'design_http'), ...$app('app/look')], 'زر المحاولة هو زر الشاشة نفسها، ولا تفاصيل تقنية', '«العودة للأصل»', 'PASS-LIMITED', 'الأكاديمية والمكتبة والفقه والصفحة غير الموجودة. باقي الشاشات برسالتها. ' . $phone),
        $row('REQ-130', 'خلفيات الشاشات', '07', 'app_look', 7, [...$php('design', 'design_http'), ...$app('app/look')], 'صورة تالفة أو لم تصل، تباين عالٍ، صورة شديدة السواد أو البياض', '«العودة للأصل»', 'PASS-LIMITED', 'أربع شاشات رئيسية. ' . $phone),
        $row('REQ-138', 'الشبكات والقوائم والظهور', '06', 'screens', 7, [...$php('screens', 'screen_http'), ...$app('app/screen_blocks', 'core/config/screen_layout')], 'أكثر من 20 قسمًا أو 60 عنصرًا أو 3 مستويات، قسم فارغ', 'تراجع، ثم «العودة للأصل»', 'PASS-LIMITED', $phone),
        $row('REQ-205', 'مواعيد النشر', '04', 'publication', 0, $php('publication_jobs', 'publication_http', 'publication_release', 'm5_owner_journey'), 'منفّذان معًا، انقطاع بعد التنفيذ، إلغاء، اعتماد سُحب', 'إلغاء قبل الموعد أو إيقاف بعده', 'PASS-LIMITED', 'cron على خادم الإنتاج NOT_RUN. الدقة 5 دقائق'),
        $row('REQ-207', 'مدير الوسائط', '02', 'media_center', null, $php('media_workspace', 'media_workspace_http', 'm5_owner_journey'), 'مرجع يظهر بعد المعاينة، حصة ممتلئة، نوع مرفوض', 'رجوع الاستبدال، واستعادة من الحجر', 'PASS-LIMITED', 'وجود GD على خادم الإنتاج NOT_RUN. لا ضغط للصوت والفيديو'),
    ];
}

/** REQ-142 belongs to M3 and was finished here; it is not one of the 22. */
function m5AcceptanceDelta(): array
{
    return ['req' => 'REQ-142', 'title' => 'المزامنة التفاضلية', 'batch' => '03', 'page' => 'm3_release', 'build' => 7,
        'tests' => ['hosting/tests/m3_delta_test.php', 'hosting/tests/m3_delta_http_test.php', 'hosting/tests/m3_interop_test.py', 'hosting/tests/m5_owner_journey_test.php', 'apps/mobile/test/core/config/m3_delta_test.dart', 'apps/mobile/test/app/m5_owner_journey_test.dart'],
        'negative' => 'أساس خطأ، توقيع خطأ، رد مقطوع، قرص ممتلئ، خادم لا يعرف الفروق', 'undo' => 'النسخة الكاملة هي الرجوع دائمًا', 'result' => 'PASS-LIMITED', 'limits' => 'شبكة هاتف حقيقية وخادم الإنتاج NOT_RUN'];
}

/** The clauses of GATE-M5, each with the test that shows it. */
function m5AcceptanceGate(): array
{
    return [
        ['clause' => 'بداية ونهاية التصميم من غير إنترنت وصوره محمّلة مسبقًا', 'tests' => ['hosting/tests/m5_owner_journey_test.php', 'apps/mobile/test/app/m5_owner_journey_test.dart']],
        ['clause' => 'حملات متداخلة', 'tests' => ['hosting/tests/campaigns_test.php', 'apps/mobile/test/core/config/campaign_schedule_test.dart']],
        ['clause' => 'تغيير التبويبات من غير فقد المكان', 'tests' => ['apps/mobile/test/app/screen_blocks_test.dart', 'apps/mobile/test/app/m5_owner_journey_test.dart']],
        ['clause' => 'خريطة الاستخدام كاملة', 'tests' => ['hosting/tests/media_index_test.php', 'hosting/tests/m5_owner_journey_test.php']],
        ['clause' => 'حجر واستعادة', 'tests' => ['hosting/tests/media_workspace_test.php', 'hosting/tests/m5_owner_journey_test.php']],
        ['clause' => 'الروابط ثابتة، والاستبدال غير الآمن ممنوع', 'tests' => ['hosting/tests/media_workspace_test.php', 'hosting/tests/media_workspace_http_test.php']],
        ['clause' => 'الأصول والمشتقات والحجر مفصولة في المساحة', 'tests' => ['hosting/tests/media_index_test.php', 'hosting/tests/m5_owner_journey_test.php']],
        ['clause' => 'إصدار معطوب وعميل قديم', 'tests' => ['apps/mobile/test/core/config/m3_delta_test.dart', 'hosting/tests/m3_interop_test.py', 'apps/mobile/test/app/m5_owner_journey_test.dart']],
    ];
}

/** The owner's own list: what can be controlled, where, and the version of the app that shows it. */
function m5AcceptanceOwnerList(): array
{
    $row = static fn (string $ability, string $page, ?int $build, string $req): array => compact('ability', 'page', 'build', 'req');
    return [
        $row('رفع مجموعة ملفات بإيقاف وإكمال', 'media_center', null, 'REQ-207'), $row('تنزيل ملفات', 'media_center', null, 'REQ-207'), $row('ضغط الصور مع بقاء الأصل', 'media_center', null, 'REQ-207'),
        $row('معرفة أين يُستخدم كل ملف', 'media_center', null, 'REQ-053'), $row('المكرر والتالف والمفقود وغير المستخدم', 'media_center', null, 'REQ-207'), $row('استبدال ملف في مكان واحد أو أكثر والرجوع', 'media_center', null, 'REQ-207'),
        $row('حجز ملف واستعادته', 'media_center', null, 'REQ-207'), $row('المساحة والحصة', 'media_center', null, 'REQ-053'),
        $row('ترتيب أقسام الرئيسية بالسحب', 'screens', 7, 'REQ-138'), $row('أقسام في المكتبة والعبادات والأكاديمية', 'screens', 7, 'REQ-138'), $row('إظهار قسم في موسم أو يوم أو ساعة', 'screens', 7, 'REQ-138'),
        $row('التبويبات: ترتيب واسم وأيقونة', 'screens', 7, 'REQ-001'), $row('شريط جانبي على الشاشة العريضة', 'screens', 7, 'REQ-124'),
        $row('ثيم جديد بألوانه الفاتحة والداكنة', 'app_look', 0, 'REQ-104'), $row('الشعار وشاشة البداية', 'app_look', 0, 'REQ-114'), $row('حواف الكروت والأزرار والمسافات', 'app_look', 0, 'REQ-121'),
        $row('الظلال والنوافذ والحقول', 'app_look', 7, 'REQ-125'), $row('خلفيات الشاشات', 'app_look', 7, 'REQ-130'), $row('التحميل والانتقالات', 'app_look', 7, 'REQ-128'), $row('حالات الفراغ والخطأ', 'app_look', 7, 'REQ-129'),
        $row('الاسم داخل الشاشات والترحيب والنصوص', 'app_look', 7, 'REQ-010'),
        $row('حملة رمضان والفطر والحج والأضحى', 'campaigns', 7, 'REQ-009'), $row('ألوان وصور وتحية وبنرات للموسم', 'campaigns', 7, 'REQ-102'), $row('رئيسية خاصة بالموسم', 'campaigns', 7, 'REQ-138'), $row('إيقاف حملة قبل موعدها', 'campaigns', 7, 'REQ-009'),
        $row('موعد لمقال أو إعلان أو بطاقة أو دعاء اليوم', 'publication', 0, 'REQ-205'), $row('إلغاء موعد أو تغييره', 'publication', 0, 'REQ-205'), $row('إعلان الرئيسية ينتهي وحده', 'publication', 0, 'REQ-004'),
        $row('السلايدر الترويجي', 'library_promo', 0, 'REQ-005'), $row('محتوى الودجت', 'widget_content', 0, 'REQ-006'),
        $row('تنزيل الفرق وحده بدل النسخة الكاملة', 'm3_release', 7, 'REQ-142'),
    ];
}

/** What M5 leaves to M6: names that stay as they are, so the next milestone extends them instead of making its own. */
function m5AcceptanceContracts(): array
{
    return [
        ['name' => 'الوسائط', 'file' => 'hosting/admin/media-index.php', 'functions' => ['mediaAsset', 'mediaAssetId', 'mediaUsesNow', 'mediaPublish'], 'rule' => 'مخزن أو مرجع جديد يُسجَّل في قوائم القراءة، وإلا صار الفحص ناقصًا فتتوقف الإزالة'],
        ['name' => 'المهام', 'file' => 'hosting/admin/publication-jobs.php', 'functions' => ['publicationSchedule', 'publicationTick', 'publicationCancel'], 'rule' => 'المهمة تحمل العنصر المعتمد نفسه وبصمة المنشور. الإشعارات في M6 مهمة مستقلة ولا تُرسل من هنا'],
        ['name' => 'المعاينة', 'file' => 'hosting/admin/m4-preview.php', 'functions' => ['m4PreviewIssue', 'm4PreviewConsume'], 'rule' => 'لا نشر من غير معاينة وتأكيد لمرة واحدة مربوط بالبصمة'],
    ];
}
