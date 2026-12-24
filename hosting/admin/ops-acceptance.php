<?php
declare(strict_types=1);

/*
 * M7-08: the acceptance table of milestone M7 and the last review of the whole plan, M0 to M7. Data only: nothing here reads or writes content.
 * ops_acceptance_test.php checks that the files and pages exist, that nothing is counted twice and, given the plan, that the lists are its own.
 * A verdict is a LOCAL one: what is live, and what was seen on a phone, are told apart. Closing a milestone is the owner's decision after an independent review.
 */

/** The plan's list of the 7 requirements of M7, in its order. */
const M7_REQUIREMENTS = ['REQ-039', 'REQ-069', 'REQ-070', 'REQ-078', 'REQ-107', 'REQ-143', 'REQ-209'];
/** PASS: proved here on made-up data. PASS-LIMITED: proved, and `limits` names what a computer cannot prove. DEFERRED: waits for a decision, and is not a success. */
const M7_VERDICTS = ['PASS', 'PASS-LIMITED', 'DEFERRED'];
/** How a change of the owner reaches people: at once, after a server switch, only in a new version of the app, or not before a decision. */
const M7_REACH = ['remote', 'server', 'release', 'decision'];

/** @return list<array{req: string, title: string, batch: string, page: string, optional: bool, tests: list<string>, negative: string, undo: string, result: string, limits: string}> */
function opsAcceptanceMatrix(): array
{
    $php = static fn (string ...$f): array => array_map(static fn (string $n): string => "hosting/tests/{$n}_test.php", $f);
    $app = static fn (string ...$f): array => array_map(static fn (string $n): string => "apps/mobile/test/{$n}_test.dart", $f);
    $row = static fn (string $req, string $title, string $batch, string $page, bool $optional, array $tests, string $negative, string $undo, string $result, string $limits): array => compact('req', 'title', 'batch', 'page', 'optional', 'tests', 'negative', 'undo', 'result', 'limits');
    return [
        $row('REQ-039', 'مكتبة الكتب PDF', '06', 'books', true, [...$php('books', 'books_http', 'm7_owner_journey'), ...$app('features/books/books')], 'ملف تالف أو مشفّر أو فيه أوامر، وكتاب بلا حق نشر، وتأكيد قديم', 'سحب الكتاب، أو رجوع إلى نسخة منشورة', 'PASS-LIMITED', 'الهاتف NOT_RUN. لا كتب حقيقية ولا حقوق بعد'),
        $row('REQ-069', 'صحة المشروع والنسخ والاستعادة', '01', 'ops_health', false, $php('ops_health', 'ops_health_http', 'ops_recovery', 'ops_recovery_http', 'm7_owner_journey'), 'عامل واقف، ومهلة منتهية، وقراءة قديمة أو من المستقبل، وجزء تالف من نسخة', 'قراءة فقط: قفل MADAR_M7 يخفي الصفحات', 'PASS-LIMITED', 'الخادم الحقيقي NOT_RUN. اللوحة لا تبلّغ عن وقوع الخادم الذي تعمل عليه'),
        $row('REQ-070', 'تحليلات الاستخدام', '06', '', true, [], 'لا كود ولا جمع بيانات', 'لا شيء يُرجع عنه', 'DEFERRED', 'بقرار المالك. بطاقة القرار في M7_06_ANALYTICS_DECISION.md'),
        $row('REQ-078', 'الإصدارات والنشر', '03', 'ops_deploys', false, $php('ops_deploys', 'ops_deploys_http', 'm7_owner_journey'), 'ملف عُدّل يدويًا، وتشغيل أقدم وصل متأخرًا، ورجوع ناقص، وسجل تالف', 'قراءة فقط: لا زر ينشر أو يرجع', 'PASS-LIMITED', 'تشغيل حقيقي على GitHub وHostinger NOT_RUN. حالة Play يكتبها المالك'),
        $row('REQ-107', 'أيقونة التطبيق حسب المناسبة', '07', 'campaigns', true, [...$php('season_looks', 'season_looks_http'), 'hosting/tests/season_look_rules_check.py', ...$app('app/season_look', 'core/config/m3_interop')], 'اسم غير معروف، وحملة انتهت، وتطبيق ظاهر على الشاشة، ونسخة قديمة', 'أوقف الحملة أو اختر «الأصلية»', 'PASS-LIMITED', 'الهاتف NOT_RUN. بقرار المالك: هو من يختار من اللوحة، وليس المستخدم كما في نص الخطة'),
        $row('REQ-143', 'مظهر الودجات', '07', 'campaigns', true, [...$php('season_looks', 'season_looks_http'), ...$app('app/season_look', 'features/prayer/prayer_widget')], 'رسمة غير موجودة، ومستخدم اختار المظهر بنفسه', 'يرجع وحده في نهاية المناسبة', 'PASS-LIMITED', 'الهاتف NOT_RUN. الرسومات مسودة تنتظر اعتماد المالك'),
        $row('REQ-209', 'جرس الإشعارات وصندوق المتابعة', '04', 'ops_inbox', false, $php('ops_inbox', 'ops_inbox_http', 'm7_owner_journey', 'm7_rights'), 'عطل يتكرر، وصفحة قديمة تغلق عطلًا أحدث، ودور بلا صلاحية', 'إعادة فتح الحدث، وسجله باق', 'PASS-LIMITED', 'الخادم الحقيقي NOT_RUN. لا يرسل بريدًا'),
    ];
}

/** The clauses of GATE-M7, each with what shows it. */
function opsAcceptanceGate(): array
{
    $php = static fn (string ...$f): array => array_map(static fn (string $n): string => "hosting/tests/{$n}_test.php", $f);
    $row = static fn (string $clause, array $tests, string $result = 'PASS', string $note = ''): array => compact('clause', 'tests', 'result', 'note');
    return [
        $row('مطابقة المعاينة مثبتة', $php('screen_compare', 'screen_compare_http', 'm4_screen'), 'PASS-LIMITED', 'مقارنة بصورة من هاتف حقيقي NOT_RUN'),
        $row('الرجوع مجرّب', $php('m7_owner_journey', 'season_looks_http', 'books_http')),
        $row('المراقبة مجرّبة', $php('ops_health', 'ops_health_http', 'm7_owner_journey')),
        $row('البدائل الأصلية بموافقة محلية صريحة', $php('season_looks_http'), 'DEFERRED', 'استبدلها قرار المالك: الأيقونة من اللوحة فقط. من اختار مظهر الودجات بنفسه يبقى على اختياره'),
        $row('الكتب والتحليلات بموافقة مستقلة', $php('books'), 'PASS', 'الكتب بموافقة المالك. التحليلات لم تُبن'),
        $row('رفض التخطيط غير المدعوم', $php('screens', 'screen_compare', 'm4_screen')),
        $row('تشخيص الأعطال بلا دخول إلى قاعدة البيانات', $php('m7_owner_journey')),
        $row('حالة الصحة والاستعادة مقيسة', $php('ops_health', 'ops_recovery'), 'PASS-LIMITED', 'القياس الحقيقي يبدأ بعد النشر'),
    ];
}

/** The owner's request, point by point: where it is, and how a change there reaches people. */
function opsAcceptanceOwnerList(): array
{
    $row = static fn (string $ability, string $page, string $reach, string $req): array => compact('ability', 'page', 'reach', 'req');
    return [
        $row('حالة كل جزء من المشروع وآخر فحص وسبب العطل', 'ops_health', 'server', 'REQ-069'), $row('الملفات المفقودة والروابط المكسورة', 'ops_health', 'server', 'REQ-069'),
        $row('آخر نسخة احتياطية، وما ينقصها، وتجربة استعادة معزولة', 'ops_recovery', 'server', 'REQ-069'),
        $row('ما بُني وما رُفع وما يعمل فعلًا وما يصل من Play', 'ops_deploys', 'server', 'REQ-078'), $row('قراءة حالة GitHub تلقائيًا', 'ops_deploys', 'decision', 'REQ-078'),
        $row('جرس في كل صفحة، وصندوق: قراءة واستلام وإسناد وإغلاق وإعادة فتح', 'ops_inbox', 'server', 'REQ-209'), $row('فلاتر محفوظة لكل مشرف', 'ops_inbox', 'server', 'REQ-209'),
        $row('شجرة المكونات وبحثها، ونسخ وترتيب وإعادة خطوة', 'screens', 'server', 'REQ-209'), $row('الحالي بجانب الجديد على نسختين ومقاسين', 'screens', 'server', 'REQ-209'),
        $row('رفع كتاب ونشره وسحبه', 'books', 'release', 'REQ-039'), $row('أيقونة التطبيق حسب المناسبة', 'campaigns', 'release', 'REQ-107'), $row('مظهر الودجات حسب المناسبة', 'campaigns', 'release', 'REQ-143'),
        $row('تحليلات الاستخدام', '', 'decision', 'REQ-070'),
    ];
}

/** What stands between each ability and the public today. Every step waits for the owner. */
function opsAcceptanceActivation(): array
{
    $row = static fn (string $ability, string $needs, string $cost): array => ['ability' => $ability, 'now' => 'مقفول', 'needs' => $needs, 'cost' => $cost];
    return [
        $row('كل M7', 'مراجعة، ثم رفع الفرع ودمجه، ثم MADAR_M7=1', 'لا تكلفة'),
        $row('القياس والتنبيه تلقائيًا', 'مهمة Cron في Hostinger تشغل publication-worker.php كل 5 دقائق. بدونها تعمل «افحص الآن» فقط', 'لا تكلفة'),
        $row('قراءة GitHub', 'MADAR_M7_GITHUB=1', 'لا تكلفة ولا مفتاح: المستودع عام'),
        $row('سجل النشر على الخادم', 'أول نشر بعد دمج تعديل ملف النشر', 'لا تكلفة'),
        $row('فحص الموقع من خارج الخادم', 'اختيار خدمة أو تشغيل GitHub مجدول', 'قد تكون له تكلفة'),
        $row('الكتب', 'نسخة Play جديدة، وملفات الكتب، وحق نشر كل كتاب', 'مساحة على الاستضافة'),
        $row('الأيقونات ومظهر الودجات', 'اعتماد الرسومات، ونسخة Play جديدة قبل رمضان 1448', 'لا تكلفة'),
        $row('التحليلات (DEC-07)', 'موافقة مستقلة وسياسة خصوصية جديدة', 'حسب الخيار'),
    ];
}

// ---- The whole plan, M0 to M7 ----------------------------------------------------------------------------------------------------------------------------

/** M1 to M3 as their own records left them (docs/ADMIN_M1_VALIDATION.md, ADMIN_M2_VALIDATION.md, ADMIN_M3_VALIDATION.md). M4 to M7 are read from their own tables. */
const OPS_REVIEW_EARLY = [
    'M1' => ['PASS' => '016 034 036 037 045 047 051 054 058 068 071 072 073 074 076 077 079 080', 'PASS-LIMITED' => '011 019 022 050 106 108 109 111 208', 'DEFERRED' => '204'],
    'M2' => ['PASS' => '031 075 132 135 201 202 203 206'],
    'M3' => ['PASS-LIMITED' => '002 003 007 008 055 059 060 065 101 105 113 115 117 118 119 120 122 123 131 133 137 140 141 142'],
];
/** What no dashboard may change: the plan leaves them out of the count (REQ-107 too, though the owner chose to have it). */
const OPS_BOUNDARIES = ['REQ-011', 'REQ-019', 'REQ-022', 'REQ-050', 'REQ-068', 'REQ-079', 'REQ-080', 'REQ-106', 'REQ-107', 'REQ-108', 'REQ-109', 'REQ-111'];
/** Families the dashboard could not control at all when the plan was written. */
const OPS_NOT_CONTROLLED_THEN = '001 002 009 010 012 014 015 017 020 021 038 039 040 043 044 048 049 052 054 056 060 062 063 064 070 078 101 102 103 104 105 110 113 114 115 118 122 127 128 129 131 132 133 135 143 205 208';

/** One verdict for each of the 127 families: [phase, verdict]. @return array<string, array{0: string, 1: string}> */
function opsPlatformReview(): array
{
    foreach (['m4', 'm5', 'm6'] as $f) require_once __DIR__ . "/$f-acceptance.php";
    $out = [];
    $add = static function (string $req, string $phase, string $verdict) use (&$out): void { if (isset($out[$req])) throw new LogicException("$req is counted twice"); $out[$req] = [$phase, $verdict]; };
    foreach (OPS_REVIEW_EARLY as $phase => $by) foreach ($by as $verdict => $list) foreach (explode(' ', $list) as $n) $add("REQ-$n", $phase, $verdict);
    foreach (['M4' => m4AcceptanceMatrix(), 'M5' => m5AcceptanceMatrix(), 'M6' => m6AcceptanceMatrix(), 'M7' => opsAcceptanceMatrix()] as $phase => $rows) foreach ($rows as $r) $add($r['req'], $phase, $r['result']);
    ksort($out);
    return $out;
}

/**
 * The count by the plan's own method. `controlled`: some control exists in the code. `accepted`: the requirement passed its local acceptance.
 * `served`: control that works on the server today: the code of M6 is there with its switch closed, and M7 is only here. None of them says that people have it: that takes a deployment, a switch and often a version of the app.
 */
function opsPlatformCoverage(): array
{
    $review = opsPlatformReview();
    $eligible = array_diff_key($review, array_flip(OPS_BOUNDARIES));
    $then = array_map(static fn (string $n): string => "REQ-$n", explode(' ', OPS_NOT_CONTROLLED_THEN));
    $made = static fn (string $req, array $r): bool => !in_array($req, $then, true) || $r[1] !== 'DEFERRED';
    $n = static fn (callable $which): int => count(array_filter($eligible, $which, ARRAY_FILTER_USE_BOTH));
    return [
        'families' => count($review), 'eligible' => count($eligible), 'boundaries' => count(OPS_BOUNDARIES),
        'controlled' => $n(static fn (array $r, string $req): bool => $made($req, $r)),
        'served' => $n(static fn (array $r, string $req): bool => $made($req, $r) && !(in_array($req, $then, true) && in_array($r[0], ['M6', 'M7'], true))),
        'accepted' => $n(static fn (array $r): bool => $r[1] !== 'DEFERRED'),
        'verdicts' => array_count_values(array_column($review, 1)),
        'deferred' => array_keys(array_filter($review, static fn (array $r): bool => $r[1] === 'DEFERRED')),
    ];
}

/** The plan's 112 of 115 is a target with conditions. It is not this table's result, even where a number looks alike. */
const OPS_TARGET = '112/115 هدف مشروط في الخطة، وليس نتيجة اختبار';

/** What is still open in an earlier phase. It belongs to that phase and is not closed here. */
function opsOpenGaps(): array
{
    $row = static fn (string $phase, string $gap, string $needs): array => compact('phase', 'gap', 'needs');
    return [
        $row('M1', 'النسخ السحابي لا يشمل صور وصوتيات الأكاديمية والمكتبة. صفحة «النسخ والاستعادة» تظهره', 'قرار المالك: مساحة ووجهة'),
        $row('M1', 'REQ-204 حقوق الأصول: خارج ما يقرره الذكاء الاصطناعي', 'المالك'),
        $row('M2', 'm2_r03_test يفشل من قبل M7 على ويندوز ولينكس', 'بند إصلاح مستقل'),
        $row('M3', 'm3_text_integrity_test يفشل من قبل M7 على ويندوز ولينكس', 'بند إصلاح مستقل'),
        $row('M3', 'تسعة أدلة من نسخة Play المثبتة، وقرارا DEC-03 وDEC-04', 'هاتف وقرار المالك'),
        $row('M4', 'تجارب الهاتف المؤجلة بقرار المالك وقت الإغلاق', 'هاتف'),
        $row('M5', 'REQ-121 حدود الأداء', 'قرار DEC-04'),
        $row('M5', 'مهمة Cron لم تُسجل على الخادم، فالمواعيد لا تُنفذ وحدها', 'موافقة المالك'),
        $row('M6', 'الكود على الخادم ومقفول: MADAR_M6 والموقع والإشعارات', 'خطوات التفعيل، كل واحدة بموافقة'),
    ];
}
