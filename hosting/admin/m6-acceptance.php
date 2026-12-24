<?php
declare(strict_types=1);

/*
 * M6-08: the acceptance table of milestone M6. One row for each of its 9 requirements in the plan's order, the clauses of the gate, the owner's
 * list from the request itself, what each ability still needs before it is live and what it means for privacy, and what M7 may build on. Data
 * only: nothing here reads or writes content. m6_acceptance_test.php checks that the files exist, that the pages are real pages and, given the plan,
 * that the rows are its own. A verdict is a LOCAL one. Closing the milestone is the owner's decision after an independent review.
 */

/** The plan's list of the 9 requirements of M6, in order. */
const M6_REQUIREMENTS = ['REQ-056', 'REQ-057', 'REQ-061', 'REQ-062', 'REQ-063', 'REQ-064', 'REQ-066', 'REQ-067', 'REQ-110'];
/** PASS: proved here on synthetic data. PASS-LIMITED: proved, and `limits` names what a computer cannot prove. DEFERRED: waits for a decision, and is not a success. */
const M6_VERDICTS = ['PASS', 'PASS-LIMITED', 'DEFERRED'];
/** Which app shows it: 0 any version, 9 the coming one, null nothing of it is in the app. */
const M6_BUILDS = [0, 9, null];
/** The plan's own words for its reach, 111 of 115, are an estimate with conditions. It is not a result of this table. */
const M6_REACH = '111/115 تقدير مشروط في الخطة، وليس نتيجة قياس';

/** @return list<array{req: string, title: string, batch: string, page: string, build: ?int, tests: list<string>, negative: string, undo: string, result: string, limits: string}> */
function m6AcceptanceMatrix(): array
{
    $php = static fn (string ...$f): array => array_map(static fn (string $n): string => "hosting/tests/{$n}_test.php", $f);
    $app = static fn (string ...$f): array => array_map(static fn (string $n): string => "apps/mobile/test/{$n}_test.dart", $f);
    $row = static fn (string $req, string $title, string $batch, string $page, ?int $build, array $tests, string $negative, string $undo, string $result, string $limits): array => compact('req', 'title', 'batch', 'page', 'build', 'tests', 'negative', 'undo', 'result', 'limits');
    $server = 'خادم Hostinger NOT_RUN';
    return [
        $row('REQ-056', 'بداية تذكيرات الجهاز', '06', 'defaults_catalog', 9, [...$php('m4_defaults', 'm4_targets', 'm6_owner_journey'), ...$app('core/content_news')], 'لوحة التحكم لا تشغّل تذكيرًا، واختيار المستخدم المحفوظ أقوى، ونص ديني لا حقل له', 'إرجاع القيم الأصلية من الشاشة نفسها', 'PASS-LIMITED', 'تذكير ينطلق في موعده بعد تغيير المنطقة الزمنية على هاتف حقيقي NOT_RUN'),
        $row('REQ-057', 'مركز الإشعارات', '06', 'notifications', 9, [...$php('news_campaigns', 'content_news', 'm4_targets', 'm6_owner_journey'), 'hosting/tests/content_news_rules_check.py', ...$app('core/content_news')], 'عاملان معًا، وتوقف في المنتصف، ووجهة سُحبت، ورد غير مفهوم من المزوّد، وإلغاء قبل الموعد', 'إلغاء موعد أو سلسلة. ما خرج لا يُسترجع', 'PASS-LIMITED', 'Firebase الحقيقي والإرسال لأي شخص NOT_RUN. لا دليل على الوصول للجهاز، فلا تدّعيه الشاشة'),
        $row('REQ-061', 'الموقع وقوائمه', '01', 'site', null, $php('site', 'site_http', 'web_app_htaccess', 'm6_owner_journey'), 'مسودة لا عنوان لها، وتعديلان معًا، وملف منشور تالف، وتجهيز الموقع مرتين', 'مفتاح الموقع: / تعود للتطبيق', 'PASS-LIMITED', $server . '. Safari وFirefox وقارئ شاشة حقيقي NOT_RUN. قوائم التطبيق على الويب تنتظر مفتاح توقيع لقناة الويب'),
        $row('REQ-062', 'صفحات الهبوط والتحميل', '03', 'site', null, $php('site_pages', 'site_http', 'publication_jobs', 'm6_owner_journey'), 'نسخة Dev أو الاختبار المغلق لا تُنشر كتحميل عام، ومسار مكرر أو محجوز', 'سحب، ثم استعادة على العنوان نفسه', 'PASS-LIMITED', $server . '. رابط Google Play العام ينتظر فتحه للجميع'),
        $row('REQ-063', 'السياسات والمساعدة والتواصل', '04', 'site', null, $php('site_legal', 'site_http', 'm6_owner_journey'), 'لغة ناقصة، ونسخة اعتُمدت بعد تغيّر نصها، وبريد أو رابط خاص', 'سحب النسخة: تعود السابقة، و/privacy/ لا تختفي', 'PASS-LIMITED', 'صحة البريد والروابط الحقيقية NOT_RUN. نص الشروط والسياسة الجديدة من المالك، ولم يُؤلَّف شيء منها'),
        $row('REQ-064', 'الظهور في البحث', '05', 'site', null, [...$php('site_search', 'site_http', 'public_web_sitemap', 'm6_owner_journey')], 'مسودة ومجدول ومسحوب ومقال تغيّر نصه: لا عنوان ولا خريطة', 'استبعاد الصفحة أو استعادة نسخة سابقة', 'PASS-LIMITED', 'محرك بحث حقيقي NOT_RUN. لا وعد بترتيب أو بظهور في إجابات الذكاء الاصطناعي. القرآن والحديث والأذكار خارج الفهرسة'),
        $row('REQ-066', 'الدعم والبلاغات', '07', 'reports', 9, [...$php('support', 'support_http', 'm6_owner_journey'), ...$app('features/settings/feedback')], 'ملاحظة داخلية في رد المرسل، ورقم صحيح مع رمز خطأ، ومرفق ليس صورة', 'فك الربط وإعادة الفتح. MADAR_M6=0 يعيد القائمة القديمة', 'PASS-LIMITED', $server . '. الحذف التلقائي مقفول حتى تسري سياسة تذكر المدد'),
        $row('REQ-067', 'طلبات حذف الحساب', '07', 'reports', null, $php('support', 'support_http', 'm6_owner_journey'), 'خطوة قبل إثبات الملكية، وخطوة تفشل، وإغلاق وفيه ناقص، وسؤال عن بريد لا حساب له', 'الحذف لا يُسترجع. الطلب يبقى مفتوحًا حتى يكتمل', 'PASS-LIMITED', 'الحذف في Firebase ينفذه المالك بيده NOT_RUN. رمز البريد على Hostinger NOT_RUN. النسخ الاحتياطية تُسجَّل كباقية'),
        $row('REQ-110', 'هوية الموقع', '02', 'site', null, $php('site_identity', 'site_http', 'm6_owner_journey'), 'صورة تالفة أو تفشل في المنتصف: تبقى الهوية السابقة كاملة', '«ارجع إلى الهوية الأصلية»', 'PASS-LIMITED', 'وجود GD على Hostinger، وموقع مثبَّت على هاتف، وبطاقة واتساب وفيسبوك الحقيقية NOT_RUN'),
    ];
}

/** The clauses of GATE-M6, each with the test that shows it. */
function m6AcceptanceGate(): array
{
    $php = static fn (string ...$f): array => array_map(static fn (string $n): string => "hosting/tests/{$n}_test.php", $f);
    return [
        ['clause' => 'الواجهتان وبياناتهما تتغير من غير إصدار Play', 'tests' => $php('m6_owner_journey', 'site_identity')],
        ['clause' => 'لا تسريب من المعاينة', 'tests' => $php('site_http', 'm6_owner_journey')],
        ['clause' => 'لا روابط مكسورة، والعناوين الموجودة باقية', 'tests' => $php('site_pages', 'site_http', 'web_app_htaccess')],
        ['clause' => 'لا فهرسة للخاص', 'tests' => $php('site_search', 'm6_owner_journey')],
        ['clause' => 'الإلغاء وموافقة المستخدم محترمان', 'tests' => [...$php('news_campaigns', 'm6_owner_journey'), 'hosting/tests/content_news_rules_check.py', 'apps/mobile/test/core/content_news_test.dart']],
        ['clause' => 'السحب والاستعادة', 'tests' => $php('site', 'site_legal', 'm6_owner_journey')],
        ['clause' => 'حالات من غير حساب', 'tests' => $php('support_http', 'm6_owner_journey')],
        ['clause' => 'قبول المزوّد غير الوصول الفعلي', 'tests' => $php('news_campaigns', 'm6_owner_journey')],
    ];
}

/** The owner's request, point by point: what can be controlled, where, and the version of the app that shows it. */
function m6AcceptanceOwnerList(): array
{
    $row = static fn (string $ability, string $page, ?int $build, string $req): array => compact('ability', 'page', 'build', 'req');
    return [
        $row('الصفحة الرئيسية والقوائم', 'site', null, 'REQ-061'), $row('صفحات التعريف والهبوط والتحميل', 'site', null, 'REQ-062'), $row('البنرات والأزرار والنصوص', 'site', null, 'REQ-061'),
        $row('العربي والإنجليزي وترتيب الأقسام', 'site', null, 'REQ-061'), $row('مستويات الأكاديمية وموادها داخل صفحة', 'site', null, 'REQ-062'),
        $row('شعار الموقع وFavicon', 'site', null, 'REQ-110'), $row('صور المشاركة', 'site', null, 'REQ-110'), $row('أيقونات PWA وشاشة التحميل', 'site', null, 'REQ-110'),
        $row('سياسة الخصوصية والشروط مع سجل النسخ والرجوع', 'site', null, 'REQ-063'), $row('الأسئلة الشائعة وصفحات المساعدة', 'site', null, 'REQ-063'), $row('التواصل ومعلومات المشروع', 'site', null, 'REQ-063'),
        $row('عنوان كل صفحة ووصفها وصورتها في البحث', 'site', null, 'REQ-064'), $row('الظهور أو الاستبعاد وسببه وخريطة الموقع', 'site', null, 'REQ-064'), $row('أدوات الذكاء الاصطناعي: السماح أو المنع', 'site', null, 'REQ-064'),
        $row('إشعار بعنوان ونص ولغة', 'notifications', 0, 'REQ-057'), $row('صورة الإشعار', 'notifications', 9, 'REQ-057'), $row('إشعار يفتح درسًا أو رحلة أو مقالًا بعينه', 'notifications', 9, 'REQ-057'),
        $row('معاينة وحفظ وجدولة وتكرار', 'notifications', 0, 'REQ-057'), $row('السجل والإلغاء والحالة الصادقة', 'notifications', 0, 'REQ-057'), $row('فئات يختارها المستخدم وساعات هدوئه', 'notifications', 9, 'REQ-057'),
        $row('بداية تذكيرات الصلاة والأذكار، والمستخدم هو من يشغّلها', 'defaults_catalog', 9, 'REQ-056'),
        $row('البلاغات وصورها', 'reports', 0, 'REQ-066'), $row('الأولوية والحالة والملاحظات الداخلية', 'reports', null, 'REQ-066'), $row('ربط المكرر والأكثر تكرارًا', 'reports', null, 'REQ-066'),
        $row('متابعة المرسل برقم ورمز من غير حساب', 'reports', 9, 'REQ-066'), $row('طلبات الخصوصية والحذف', 'reports', null, 'REQ-067'),
    ];
}

/** What stands between each ability and the public today, and what it does with personal data. Every step waits for the owner. */
function m6AcceptanceActivation(): array
{
    $row = static fn (string $ability, string $now, string $needs, string $privacy): array => compact('ability', 'now', 'needs', 'privacy');
    return [
        $row('الموقع والهوية والبحث', 'مقفول', 'نشر لوحة التحكم والموقع، ثم MADAR_M6=1 ومفتاح الموقع', 'لا حسابات ولا أدوات تتبع في الصفحات'),
        $row('مقالات وفقه في البحث', 'مقفول', 'تأكيد المالك لحق النشر على الويب', 'لا بيانات شخصية'),
        $row('السياسة الجديدة والشروط', 'مقفول', 'نص يعتمده المالك وتاريخ سريان، وتحديث Data safety', 'قبل Firebase وقبل الحذف التلقائي'),
        $row('إشعارات من غير Firebase', 'مقفول', 'MADAR_M6=1 وعامل cron. لكل المستخدمين: MADAR_NEWS_LIVE=1', 'الهاتف هو من يسأل، ولا يُعرف من سأل'),
        $row('إشعارات Firebase', 'مقفول', 'مشروع المالك وملف الخدمة على الخادم، ونسخة Play 9، والسياسة الجديدة أولًا', 'رمز الجهاز عند Google، لا في لوحة التحكم. لا تتبع للفتح'),
        $row('بداية التذكيرات', 'مقفول', 'نسخة Play 9', 'القرار على الجهاز، ولا يصل للخادم'),
        $row('الدعم والمتابعة', 'مقفول', 'MADAR_M6=1. الرقم داخل التطبيق: نسخة Play 9', 'وسيلة التواصل اختيارية، والرمز يُحفظ مجزّأ، والملاحظات لا تصل للمرسل'),
        $row('الحذف التلقائي 90 يومًا و12 شهرًا (DEC-06)', 'مقفول', 'سياسة سارية تذكر المدد باللغتين، ثم MADAR_SUPPORT_RETENTION=1', 'جُرّب على بيانات مؤلَّفة فقط'),
        $row('مدة النسخ الاحتياطية (DEC-06)', 'مقفول', 'قرار المالك', 'النسخ القديمة ما زالت تحمل ما حُذف'),
        $row('آخر نسختين من Chrome وEdge وSafari وFirefox (DEC-08)', 'مقفول', 'فتح الموقع فيها بعد النشر', 'جُرّب في متصفح من عائلة Chrome وحده'),
    ];
}

/** What M6 leaves to M7: names that stay as they are, and the events it may count. */
function m6AcceptanceContracts(): array
{
    return [
        ['name' => 'سجلات الموقع', 'file' => 'hosting/admin/site-model.php', 'functions' => ['siteTables', 'siteRecord', 'siteProjection', 'siteLive'], 'rule' => 'الزائر يقرأ ملفًا واحدًا منشورًا. لا يُفتح له طريق إلى قاعدة لوحة التحكم'],
        ['name' => 'الإشعارات', 'file' => 'hosting/admin/news-campaigns.php', 'functions' => ['notifyApprove', 'notifyTick', 'notifyCancel', 'notifyTarget'], 'rule' => 'المزوّد وراء دالة واحدة. «قبله المزوّد» لا تعني «وصل»'],
        ['name' => 'الدعم', 'file' => 'hosting/admin/support.php', 'functions' => ['supportRef', 'supportRetentionOn'], 'rule' => 'البلاغ غير المشكلة: يُعرض الرقمان معًا. لا حذف تلقائي من غير سياسة سارية'],
    ];
}

/** Events M7 may show as running totals. Names and counts only: `never` lists what must not be put beside them. */
function m6AcceptanceEvents(): array
{
    $row = static fn (string $event, string $table, array $count, string $never): array => compact('event', 'table', 'count', 'never');
    return [
        $row('إشعار جُدول أو خرج أو فشل أو أُلغي', 'notify_runs', ['status', 'due_at'], 'النص، ورد المزوّد الخام، ورموز الأجهزة'),
        $row('بلاغ وحالته وأولويته', 'support_tickets', ['status', 'priority'], 'النص والصورة ووسيلة التواصل والرقم والرمز والملاحظات'),
        $row('طلب خصوصية أُغلق', 'privacy_cases', ['finished_at'], 'البريد والسبب ومن هو صاحب الطلب'),
        $row('نسخة قانونية سارية', 'site_legal', ['version', 'effective'], 'المرجع واسم من اعتمد'),
        $row('نشر سجل من سجلات الموقع', 'site_versions', ['record'], 'المسودة واسم من عدّل'),
    ];
}
