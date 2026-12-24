<?php
declare(strict_types=1);

require_once __DIR__ . '/ops-health.php';

/* M7-01: the page «صحة المشروع». One card for each part, and for each card why it says so and where to go. It works without scripts. */

const OPS_STATE_NAMES = ['healthy' => ['سليم', 'Healthy'], 'degraded' => ['متأثر', 'Affected'], 'down' => ['متوقف', 'Down'], 'stale' => ['قراءة قديمة', 'Old reading'], 'unknown' => ['غير معروف', 'Unknown']];

/** name, what is read and from where, and the page where it is handled. */
const OPS_SOURCE_NAMES = [
    'site' => [['الموقع', 'Website'], ['الصفحة الرئيسية العامة، يطلبها الخادم من نفسه. لا يرى انقطاعًا بين الخادم والناس.', 'The public home page, asked for by the server itself. It cannot see a break between the server and visitors.'], 'site'],
    'hostinger' => [['Hostinger', 'Hostinger'], ['صفحة PHP على الاستضافة، وقدرتها على الكتابة في المجلد الخاص.', 'A PHP page on the host, and whether it can write to the private folder.'], ''],
    'database' => [['قاعدة البيانات', 'Database'], ['قراءة فعلية من ملف القاعدة، وفحص بنيته مرة كل يوم.', 'A real read of the database file, and a check of its structure once a day.'], ''],
    'accounts' => [['حسابات التطبيق (Firebase)', 'App accounts (Firebase)'], ['مخزن تقدم الحسابات يُسأل كغريب، والرد السليم أنه يرفض. لا يُقرأ حساب، ولا يُقاس تسجيل الدخول نفسه.', 'The store of accounts’ progress is asked as a stranger, and the healthy answer is a refusal. No account is read, and signing in itself is not measured.'], ''],
    'supabase' => [['Supabase', 'Supabase'], ['عنوان الصحة للخدمة التي تعمل عليها دالة القرآن، وفيها الحسابات القديمة قبل Firebase. لا تُقرأ حسابات.', 'The health address of the service that runs the Quran function and still holds the accounts from before Firebase. No account is read.'], ''],
    'quran' => [['خدمة القرآن', 'Quran service'], ['الفهرس والتلاوة والترجمة والتوقيت، من قياس الخدمة نفسها.', 'Catalogue, recitation, translation and timing, as measured on the service.'], 'quran_catalog'],
    'mushaf' => [['تنزيل المصاحف', 'Mushaf downloads'], ['صفحة مصحف من الخدمة. منفصلة عن الموقع وعن باقي خدمة القرآن.', 'A mushaf page from the service. Separate from the website and from the rest of the Quran service.'], 'quran_catalog'],
    'academy' => [['الأكاديمية', 'Academy'], ['تقرير أخطاء المحتوى والوسائط والاستيراد.', 'The report of content, media and import errors.'], 'academy'],
    'sync' => [['مزامنة التطبيق', 'App sync'], ['قائمة المكتبة كما يطلبها الهاتف، ومقارنتها بالمنشور الآن.', 'The library list as a phone asks for it, compared with what is published now.'], 'history'],
    'storage' => [['مساحة التخزين', 'Storage'], ['ما يشغله الموقع والمجلد الخاص. حد الحساب يُكتب في إعداد الخادم.', 'What the site and the private folder take. The account limit is set on the server.'], 'media_center'],
    'jobs' => [['المهام', 'Jobs'], ['مواعيد النشر والإشعارات والرفع للسحابة، ونبضة العامل. تُقرأ لحظة فتح الصفحة.', 'Scheduled publications, notifications and cloud uploads, and the worker’s heartbeat. Read as the page opens.'], 'publication'],
    'backups' => [['النسخ الاحتياطي', 'Backups'], ['نسخ قاعدة البيانات المؤكدة في السحابة.', 'Verified copies of the database in the cloud.'], 'ops_recovery'],
    'files' => [['الملفات المفقودة والتالفة', 'Missing and damaged files'], ['فحص مركز الوسائط، ويتجدد تلقائيًا كل يوم.', 'The media centre’s scan, taken again by itself every day.'], 'media_center'],
    'links' => [['الروابط المكسورة', 'Broken links'], ['الروابط الخارجية المستخدمة في المحتوى. المكسور ما رد بأنه غير موجود فقط.', 'Outside links used in the content. Only a clear «not there» counts as broken.'], 'media_center'],
];

/** Why, and what a person can safely do about it from here. */
const OPS_REASONS = [
    'never' => [['لم تصل أي قراءة بعد.', 'No reading has arrived yet.'], ['اضغط «افحص الآن». لو بقيت كذلك فسطر cron لا يحمل MADAR_M7=1.', 'Press “Check now”. If it stays so, the cron line does not carry MADAR_M7=1.']],
    'old' => [['آخر قراءة قديمة، فلا نعرف الحالة الآن.', 'The last reading is old, so the state now is not known.'], ['راجع بطاقة المهام: غالبًا توقف العامل.', 'See the Jobs card: the worker has probably stopped.']],
    'clock' => [['وقت القراءة في المستقبل. ساعة الخادم غير مضبوطة.', 'The reading is dated in the future. A server clock is wrong.'], ['راجع وقت الخادم في لوحة Hostinger.', 'Check the server time in the Hostinger panel.']],
    'not_production' => [['هذه نسخة محلية، فلا يُسأل الخادم الحقيقي منها.', 'This is a local copy, so it does not ask the real server.'], ['تعمل وحدها على الخادم الحقيقي.', 'It works by itself on the real server.']],
    'not_connected' => [['المصدر غير موصول بهذا الخادم.', 'This source is not connected to this server.'], ['ليس عطلًا مؤكدًا، ولا دليل سلامة. يحتاج إعدادًا على الخادم.', 'Not a proven fault, and not proof of health. It needs a setting on the server.']],
    'not_used' => [['لا توجد بيانات لهذا الجزء على هذا الخادم.', 'This part holds no data on this server.'], ['لا شيء مطلوب.', 'Nothing to do.']],
    'unreadable_source' => [['تعذّرت القراءة نفسها. بقية البطاقات لم تتأثر.', 'The reading itself failed. The other cards are not affected.'], ['التفاصيل في سجل أخطاء الخادم.', 'Details are in the server’s error log.']],
    'partly_measured' => [['ما قيس سليم، وبعض الأجزاء لم يُقس.', 'What was measured is fine, and some parts were never measured.'], ['يحتاج إعداد القياس على الخادم.', 'The measurement needs a setting on the server.']],
    'nothing_published' => [['لم تُنشر المكتبة بعد.', 'The library has not been published yet.'], ['لا شيء مطلوب.', 'Nothing to do.']],
    'slow' => [['الرد صحيح لكنه بطيء.', 'The answer is right but slow.'], ['راقبه في السجل بالأسفل. لو استمر ساعة فراجع حمل الاستضافة.', 'Watch it in the record below. If it lasts an hour, look at the host’s load.']],
    'timeout' => [['انتهت مهلة الانتظار قبل وصول الرد.', 'The wait ended before an answer came.'], ['انتظر الفحص التالي. لو تكرر فراجع حالة الخدمة.', 'Wait for the next check. If it repeats, look at the service’s status page.']],
    'no_answer' => [['لا يوجد رد من الخدمة.', 'The service does not answer.'], ['انتظر الفحص التالي، ثم راجع حالة الخدمة.', 'Wait for the next check, then look at the service’s status page.']],
    'no_name' => [['تعذّر الوصول إلى اسم النطاق.', 'The domain name could not be resolved.'], ['راجع إعدادات النطاق.', 'Check the domain settings.']],
    'server_error' => [['الخدمة ردت بخطأ داخلي.', 'The service answered with an internal error.'], ['راجع آخر نشر، ثم سجل أخطاء الخادم.', 'Look at the last deployment, then at the server’s error log.']],
    'refused' => [['الخدمة رفضت الطلب.', 'The service refused the request.'], ['غالبًا تغيّر مفتاح أو صلاحية على الخادم.', 'A key or permission on the server has probably changed.']],
    'strangers' => [['مخزن الحسابات لا يرفض الغرباء. قد تكون بيانات الحسابات مكشوفة.', 'The accounts’ store does not refuse strangers. Accounts’ data may be exposed.'], ['انشر قواعد الحماية المعتمدة من جديد فورًا (firebase/firestore.rules).', 'Deploy the approved rules again at once (firebase/firestore.rules).']],
    'limited' => [['وصلنا لحد الطلبات المسموح.', 'The allowed number of requests was reached.'], ['ينتظر تجدد الحصة.', 'It waits for the quota to renew.']],
    'missing' => [['المورد غير موجود عند الخدمة.', 'The service does not have this resource.'], ['راجع صفحة القرآن في اللوحة.', 'See the Quran page of the dashboard.']],
    'unexpected' => [['رد غير متوقع.', 'An unexpected answer.'], ['راجع رقم الرد بالأسفل.', 'See the answer number below.']],
    'wrong_page' => [['العنوان يرد، لكن الصفحة ليست صفحتنا.', 'The address answers, but the page is not ours.'], ['افتح الموقع، ثم راجع آخر نشر.', 'Open the website, then look at the last deployment.']],
    'unreadable' => [['الرد لا يُقرأ، فالهواتف لن تستقبل التحديث.', 'The answer cannot be read, so phones will not take the update.'], ['راجع آخر نشر للمكتبة.', 'Look at the library’s last publication.']],
    'mismatch' => [['ما يصل للهواتف يختلف عن المنشور الآن.', 'What phones receive differs from what is published now.'], ['لو نشرت منذ دقائق فانتظر الفحص التالي.', 'If you published minutes ago, wait for the next check.']],
    'not_writable' => [['المجلد الخاص لا يقبل الكتابة. الحفظ متوقف.', 'The private folder cannot be written. Saving has stopped.'], ['راجع المساحة وصلاحيات المجلد في Hostinger.', 'Check the space and the folder’s permissions in Hostinger.']],
    'damaged' => [['بنية ملف القاعدة بها خطأ.', 'The database file’s structure has an error.'], ['لا تنشر شيئًا. افتح صفحة النسخ الاحتياطي وراجع آخر نسخة سليمة.', 'Publish nothing. Open the backup page and look at the last sound copy.']],
    'empty' => [['القاعدة تُفتح لكن المكتبة غير موجودة فيها.', 'The database opens but does not hold the library.'], ['افتح صفحة النسخ الاحتياطي.', 'Open the backup page.']],
    'wal' => [['سجل الكتابة كبير ولم يُدمج.', 'The write log is large and was not merged.'], ['يزول وحده عادة. لو كبر فراجع العمليات الطويلة.', 'It usually clears by itself. If it grows, look for long-running work.']],
    'academy_errors' => [['في الأكاديمية أخطاء تحتاج مراجعة.', 'The Academy has errors to look at.'], ['افتح تقرير الأخطاء من الأكاديمية.', 'Open the error report in the Academy.']],
    'full' => [['المساحة شبه ممتلئة. الرفع والنسخ معرّضان للفشل.', 'The space is almost full. Uploads and backups may fail.'], ['راجع الملفات غير المستخدمة في مركز الوسائط.', 'Look at unused files in the media centre.']],
    'filling' => [['المساحة تقترب من الحد.', 'The space is getting close to its limit.'], ['راجع الملفات غير المستخدمة في مركز الوسائط.', 'Look at unused files in the media centre.']],
    'limit_unknown' => [['نعرف المستخدم، ولا نعرف حد الحساب.', 'What is used is known; the account’s limit is not.'], ['اكتب حد الباقة في MADAR_HOSTING_QUOTA_BYTES على الخادم.', 'Set the plan’s limit in MADAR_HOSTING_QUOTA_BYTES on the server.']],
    'worker_never' => [['لم تصل أي نبضة من العامل.', 'No heartbeat has come from the worker.'], ['راجع سطر cron في Hostinger، وأن فيه MADAR_M7=1.', 'Check the cron line in Hostinger, and that it carries MADAR_M7=1.']],
    'worker_running' => [['أول تشغيل للعامل لم ينته بعد.', 'The worker’s first run has not ended yet.'], ['حدّث الصفحة بعد دقائق.', 'Refresh in a few minutes.']],
    'worker_stopped' => [['العامل توقف. المواعيد لا تُنفذ.', 'The worker has stopped. Nothing scheduled is carried out.'], ['راجع Cron Jobs في Hostinger.', 'Check Cron Jobs in Hostinger.']],
    'worker_died' => [['آخر تشغيل بدأ ولم ينته.', 'The last run began and never ended.'], ['انتظر التشغيل التالي. لو تكرر فراجع سجل أخطاء الخادم.', 'Wait for the next run. If it repeats, see the server’s error log.']],
    'worker_failed' => [['العامل يعمل، وآخر تشغيل له انتهى بفشل.', 'The worker runs, and its last run ended in failure.'], ['افتح مواعيد النشر والإشعارات لمعرفة ما فشل.', 'Open the publication schedule and notifications to see what failed.']],
    'stuck' => [['مهمة محجوزة أطول من المعتاد.', 'A job has been held longer than usual.'], ['يعيدها العامل وحده. لو بقيت ساعة فافتح صفحتها.', 'The worker takes it again by itself. If it stays an hour, open its page.']],
    'overdue' => [['مهمة فات موعدها ولم تُنفذ.', 'A job is past its time and was not carried out.'], ['افتح مواعيد النشر واقرأ سببها.', 'Open the publication schedule and read its reason.']],
    'failed_jobs' => [['مهام فشلت في آخر 7 أيام.', 'Jobs failed in the last 7 days.'], ['افتح صفحتها وقرر: إعادة أو ترك.', 'Open their page and decide: again or leave.']],
    'never_backed_up' => [['لا توجد أي نسخة مؤكدة.', 'There is no verified copy at all.'], ['افتح التخزين السحابي وأنشئ أول نسخة.', 'Open cloud storage and make the first copy.']],
    'backup_old' => [['آخر نسخة مؤكدة قديمة.', 'The last verified copy is old.'], ['افتح صفحة النسخ الاحتياطي.', 'Open the backup page.']],
    'backup_blocked' => [['نسخة لم تكتمل توقف جدولة النسخ التالية.', 'An unfinished copy stops the next ones from being scheduled.'], ['افتح التخزين السحابي وشغّل العامل، أو أعد المهمة.', 'Open cloud storage and run the worker, or try the job again.']],
    'disconnected' => [['حساب السحابة مفصول. النسخ القديمة باقية، ولا نسخ جديدة.', 'The cloud account is disconnected. Old copies remain; no new ones are made.'], ['أعد الربط من التخزين السحابي.', 'Connect it again in cloud storage.']],
    'scan_running' => [['فحص الملفات لم يكتمل بعد.', 'The file scan has not finished yet.'], ['يكتمل على دفعات مع العامل.', 'The worker finishes it in pieces.']],
    'scan_partial' => [['الفحص الأخير لم يصل لكل الأماكن.', 'The last scan did not reach every place.'], ['افتح مركز الوسائط لمعرفة المكان.', 'Open the media centre to see which place.']],
    'scan_old' => [['آخر فحص للملفات قديم.', 'The last file scan is old.'], ['شغّل الفحص من مركز الوسائط.', 'Run the scan in the media centre.']],
    'files_missing' => [['ملفات مسجلة وغير موجودة.', 'Files that are listed and not there.'], ['افتح «المفقودة» في مركز الوسائط.', 'Open “Missing” in the media centre.']],
    'files_damaged' => [['ملفات موجودة لكنها تالفة.', 'Files that are there but damaged.'], ['افتح «التالفة» في مركز الوسائط.', 'Open “Damaged” in the media centre.']],
    'links_broken' => [['روابط خارجية لم تعد موجودة.', 'Outside links that are gone.'], ['افتح «المكسورة» في مركز الوسائط.', 'Open “Broken” in the media centre.']],
    'links_unchecked' => [['روابط لم تُفحص بعد.', 'Some links have not been checked yet.'], ['يكمل العامل الفحص على دفعات.', 'The worker checks them in pieces.']],
];

const OPS_HEALTH_ACTIONS = ['ops_check'];

function opsHealthHandles(string $action): bool { return in_array($action, OPS_HEALTH_ACTIONS, true); }

/** «افحص الآن»: the same turn the worker takes, for every part. Returns the notice. */
function opsHealthAction(PDO $db, array $user, string $action): string
{
    if (!opsEnabled()) throw new InvalidArgumentException(m2L('المراقبة غير مفعّلة على هذا الخادم.', 'Monitoring is not turned on on this server.'));
    if (($user['role'] ?? '') !== 'owner' || $action !== 'ops_check') throw new InvalidArgumentException(m2L('الفحص للمالك فقط.', 'Only the owner can check.'));
    $run = opsHealthTick($db, null, null, null, true, 45.0);
    return $run['broken'] === [] ? m2L('انتهى الفحص. اقرأ كل بطاقة بوقتها.', 'The check has ended. Read each card with its time.') : m2L('انتهى الفحص، وتعذّرت قراءة ' . count($run['broken']) . ' من الأجزاء.', 'The check has ended; ' . count($run['broken']) . ' parts could not be read.');
}

function opsChip(string $state): string { return '<span class="ops-chip ops-' . $state . '">' . e(m2L(...OPS_STATE_NAMES[$state])) . '</span>'; }

function opsReason(string $code): string { return $code === '' ? m2L('يعمل كما ينبغي.', 'Works as it should.') : m2L(...(OPS_REASONS[$code][0] ?? ['السبب غير مسجل.', 'The reason is not recorded.'])); }

function opsWhen(?int $at, int $now): string
{
    if ($at === null) return m2L('لم يحدث', 'Never');
    return publicationWhen($at) . ($at <= $now ? ' · ' . opsAge($now - $at) : '');
}

function opsFactText(string $key, ?int $value, int $now): string
{
    if ($value === null) return m2L('غير معروف', 'Not known');
    return match (OPS_FACTS[$key][2]) { 'b' => opsSize($value), 't' => opsWhen($value, $now), 'y' => $value === 1 ? m2L('نعم', 'Yes') : m2L('لا', 'No'), 'v' => intdiv($value, 10000) . '.' . intdiv($value % 10000, 100) . '.' . $value % 100, default => (string) $value };
}

function opsHealthView(PDO $db, array $user, ?int $now = null): void
{
    $now ??= time();
    opsTables($db);
    $one = $_GET['part'] ?? null;
    if (is_string($one) && isset(OPS_SOURCES[$one])) { opsHealthPart($db, $user, $one, $now); return; }
    $cards = opsCards($db, $now);
    $overall = opsOverall($cards);
    $counts = array_count_values(array_column($cards, 'state'));
    ?>
    <section class="panel ops-sum ops-sum-<?= e($overall) ?>" aria-labelledby="ops-sum-title">
      <div><h2 id="ops-sum-title"><?= e(match ($overall) {
          'healthy' => m2L('كل الأجزاء قُرئت حديثًا وسليمة', 'Every part was read lately and is healthy'), 'down' => m2L('جزء متوقف يحتاجك الآن', 'A part is down and needs you now'), 'degraded' => m2L('المشروع يعمل، وفيه جزء متأثر', 'The project works, and a part is affected'),
          default => m2L('لا يوجد عطل ظاهر، لكن الصورة ناقصة', 'No fault shows, but the picture is not complete') }) ?></h2>
        <p class="ops-counts"><?php foreach (OPS_STATES as $s) if (($counts[$s] ?? 0) > 0): ?><span><?= opsChip($s) ?> <?= e($counts[$s]) ?></span><?php endif; ?></p>
        <p class="muted"><?= e(m2L('البيئة: ', 'Environment: ') . (opsProduction() ? m2L('الخادم الحقيقي', 'the real server') : m2L('نسخة محلية', 'a local copy'))) ?> · <?= e(m2L('الأوقات بتوقيت القاهرة', 'Times are Cairo time')) ?></p></div>
      <?php if (allowedAction($user, 'ops_check', 'ops_health')): ?><form method="post" action="<?= e(opsLink('ops_health')) ?>"><?php controls('ops_check'); ?><button class="primary"><?= e(m2L('افحص الآن', 'Check now')) ?></button></form><?php endif; ?>
    </section>
    <ul class="ops-cards">
      <?php foreach ($cards as $source => $c): ?>
        <li class="ops-card ops-edge-<?= e($c['state']) ?>">
          <h3><a href="<?= e(opsLink('ops_health', ['part' => $source])) ?>"><?= e(m2L(...OPS_SOURCE_NAMES[$source][0])) ?></a> <?= opsChip($c['state']) ?></h3>
          <p><?= e(opsReason($c['code'])) ?><?php if ($c['state'] === 'stale'): ?> <span class="muted"><?= e(m2L('كانت: ', 'It was: ') . m2L(...OPS_STATE_NAMES[$c['was']])) ?></span><?php endif; ?></p>
          <dl>
            <div><dt><?= e(m2L('آخر فحص', 'Last check')) ?></dt><dd><?= e($c['at'] === null ? m2L('لم يحدث', 'Never') : opsAge(max(0, $now - $c['at']))) ?></dd></div>
            <?php if ($c['ms'] !== null): ?><div><dt><?= e(m2L('زمن الرد', 'Answer time')) ?></dt><dd><bdi><?= e($c['ms']) ?> ms</bdi></dd></div><?php endif; ?>
          </dl>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="hint"><?= e(m2L('هذه الصفحة على نفس الخادم، فلو توقف الخادم كله لن تُفتح لتخبرك.', 'This page is on the same server: if the whole server stops, it will not open to tell you.')) ?></p>
    <?php
}

function opsHealthPart(PDO $db, array $user, string $source, int $now): void
{
    $c = opsCard($db, $source, $now);
    [$name, $what, $page] = OPS_SOURCE_NAMES[$source];
    $q = $db->prepare('SELECT * FROM ops_samples WHERE source = ? ORDER BY id DESC LIMIT 30');
    $q->execute([$source]);
    $history = array_map(opsSampleRow(...), $q->fetchAll(PDO::FETCH_ASSOC));
    $rule = OPS_SOURCES[$source];
    ?>
    <p><a href="<?= e(opsLink('ops_health')) ?>"><?= e(m2L('كل البطاقات', 'All cards')) ?></a></p>
    <section class="panel ops-sum ops-sum-<?= e($c['state']) ?>">
      <div><h2><?= e(m2L(...$name)) ?> <?= opsChip($c['state']) ?></h2>
        <p><?= e(opsReason($c['code'])) ?></p>
        <?php if ($c['code'] !== ''): ?><p><strong><?= e(m2L('ما تفعله: ', 'What to do: ')) ?></strong><?= e(m2L(...(OPS_REASONS[$c['code']][1] ?? ['راجع سجل الخادم.', 'See the server log.']))) ?></p><?php endif; ?>
        <?php if ($page !== '' && canSee($user, $page)): ?><p><a class="button quiet" href="<?= e(opsLink($page)) ?>"><?= e(m2L('افتح الصفحة المسؤولة', 'Open the page for it')) ?></a></p><?php endif; ?></div>
    </section>
    <section class="panel"><h2><?= e(m2L('الدليل', 'The evidence')) ?></h2>
      <dl class="ops-facts">
        <div><dt><?= e(m2L('ماذا نقرأ', 'What is read')) ?></dt><dd><?= e(m2L(...$what)) ?></dd></div>
        <div><dt><?= e(m2L('البيئة', 'Environment')) ?></dt><dd><?= e(opsProduction() ? m2L('الخادم الحقيقي', 'The real server') : m2L('نسخة محلية', 'A local copy')) ?></dd></div>
        <div><dt><?= e(m2L('آخر فحص', 'Last check')) ?></dt><dd><?= e(opsWhen($c['at'], $now)) ?></dd></div>
        <?php if ($rule['every'] > 0): ?><div><dt><?= e(m2L('يُفحص كل', 'Checked every')) ?></dt><dd><?= e(intdiv($rule['every'], 60)) ?> <?= e(m2L('دقيقة، وتصبح القراءة قديمة بعد', 'min; the reading is old after')) ?> <?= e(intdiv($rule['fresh'], 60)) ?></dd></div><?php endif; ?>
        <?php if ($c['since'] !== null): ?><div><dt><?= e(m2L('على هذا الحال منذ', 'In this state since')) ?></dt><dd><?= e(opsWhen($c['since'], $now)) ?></dd></div><?php endif; ?>
        <?php if ($c['ms'] !== null): ?><div><dt><?= e(m2L('زمن الرد', 'Answer time')) ?></dt><dd><bdi><?= e($c['ms']) ?> ms</bdi></dd></div><?php endif; ?>
        <?php foreach ($c['facts'] as $k => $v) if (isset(OPS_FACTS[$k])): ?><div><dt><?= e(m2L(OPS_FACTS[$k][0], OPS_FACTS[$k][1])) ?></dt><dd><?= e(opsFactText($k, $v, $now)) ?></dd></div><?php endif; ?>
      </dl>
    </section>
    <?php if ($rule['every'] > 0): ?>
    <section class="panel"><h2><?= e(m2L('السجل', 'The record')) ?></h2>
      <?php if ($history === []): ?><p class="muted"><?= e(m2L('لا توجد قراءات.', 'There are no readings.')) ?></p><?php else: ?>
      <div class="site-table"><table><thead><tr><th scope="col"><?= e(m2L('الحالة', 'State')) ?></th><th scope="col"><?= e(m2L('السبب', 'Reason')) ?></th><th scope="col"><?= e(m2L('من', 'From')) ?></th><th scope="col"><?= e(m2L('إلى', 'To')) ?></th><th scope="col"><?= e(m2L('قراءات', 'Readings')) ?></th></tr></thead><tbody>
        <?php foreach ($history as $h): ?><tr><td><?= opsChip($h['state']) ?></td><td><?= e(opsReason($h['code'])) ?></td><td><?= e(publicationWhen($h['since'])) ?></td><td><?= e(publicationWhen($h['at'])) ?></td><td><?= e($h['n']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </section>
    <?php endif;
}
