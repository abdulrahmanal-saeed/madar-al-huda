<?php
declare(strict_types=1);

require_once __DIR__ . '/ops-inbox.php';
require_once __DIR__ . '/ops-health-view.php';
require_once __DIR__ . '/ops-deploys-view.php';

/* M7-04: the page «صندوق المتابعة» and the bell in the head of every page. It works without scripts. */

/** Kind => its name, what it means, and the next step. */
const OPS_EVENT_NAMES = [
    'health' => [['عطل في جزء من المشروع', 'A part of the project has a fault'], ['', ''], ['', '']],
    'readings_old' => [['قراءات قديمة', 'Old readings'], ['بعض الأجزاء لم تُفحص في وقتها، فلا نعرف حالتها الآن.', 'Some parts were not checked in time, so their state now is not known.'], ['افتح صحة المشروع واضغط «افحص الآن».', 'Open Project health and press “Check now”.']],
    'deploy' => [['نشر لا يتطابق', 'A deployment does not match'], ['', ''], ['قارن الملفات في صفحة الإصدارات، وراجع آخر تشغيل على GitHub.', 'Compare the files on the releases page, and look at the last run on GitHub.']],
    'publication' => [['موعد نشر لم يتم', 'A scheduled publication did not happen'], ['', ''], ['افتح مواعيد النشر. اقرأ السبب المكتوب، ثم أعد جدولته من معاينة جديدة.', 'Open the publication schedule, read the reason, then schedule it again from a new preview.']],
    'notification' => [['إشعار لم يخرج', 'A notification did not go out'], ['', ''], ['افتح الإشعار. الإعادة من هناك فقط وبتأكيدك.', 'Open the notification. Sending again is only there, with your confirmation.']],
    'cloud_job' => [['مهمة تخزين سحابي فشلت', 'A cloud storage job failed'], ['توقفت بعد كل المحاولات. قد لا توجد نسخة حديثة.', 'It stopped after every try. There may be no recent copy.'], ['افتح التخزين السحابي وراجع الربط والمساحة.', 'Open Cloud storage and check the connection and the room.']],
    'upload' => [['رفع ملف لم يكتمل', 'A file upload did not finish'], ['بدأ الرفع قبل أكثر من ساعة ولم يصل الملف كاملًا.', 'The upload began over an hour ago and the whole file never arrived.'], ['ارفع نفس الملف مرة أخرى ليكمل من مكانه، أو ألغِه.', 'Upload the same file again and it goes on from there, or cancel it.']],
    'lesson_file' => [['ملفات دروس مفقودة', 'Lesson files are missing'], ['ملفات مذكورة في الدروس وغير موجودة على الخادم. العدد: ', 'Files that lessons name and the server does not have. Count: '], ['افتح ملفات الأكاديمية وارفع البديل.', 'Open the academy’s files and upload a replacement.']],
    'review_agent' => [['طلبات نشر تنتظر قرارك', 'Publication requests wait for you'], ['أرسلها مساعد متصل. العدد: ', 'Sent by a connected assistant. Count: '], ['اقبل أو ارفض من صفحة ChatGPT و Claude.', 'Accept or refuse on the ChatGPT and Claude page.']],
    'review_fiqh' => [['مسائل فقهية جاهزة للمراجعة', 'Fiqh issues are ready for review'], ['مسودات مكتملة لم تُنشر. العدد: ', 'Whole drafts that are not published. Count: '], ['راجعها من إدارة الفقه المقارن.', 'Review them in the comparative fiqh editor.']],
    'tickets' => [['رسائل دعم جديدة', 'New support messages'], ['لم يفتحها أحد. العدد: ', 'Nobody has opened them. Count: '], ['افتح الدعم. نص الرسائل لا يظهر هنا.', 'Open Support. Messages are never shown here.']],
    'app_errors' => [['أخطاء من هواتف المستخدمين', 'Errors from people’s phones'], ['أنواع أخطاء لم تُحل. العدد: ', 'Kinds of error not solved. Count: '], ['افتح أخطاء التطبيق.', 'Open App errors.']],
    'backup_done' => [['نسخة احتياطية اكتملت', 'A backup finished'], ['نسخة قاعدة البيانات رُفعت وتأكدت.', 'The database copy was uploaded and verified.'], ['لا شيء مطلوب.', 'Nothing to do.']],
    'deploy_done' => [['نشر اكتمل', 'A deployment finished'], ['الخادم سجل نهاية نشر ناجح.', 'The server recorded the end of a deployment.'], ['لا شيء مطلوب.', 'Nothing to do.']],
    'published' => [['محتوى نُشر في موعده', 'Something was published on time'], ['', ''], ['لا شيء مطلوب.', 'Nothing to do.']],
];
const OPS_EVENT_CODES = ['blocked' => ['مُنع قبل التنفيذ لأن شيئًا تغيّر أو لم يعد مسموحًا.', 'It was stopped because something changed or is no longer allowed.'], 'missed' => ['فات موعده ولم يُنفَّذ.', 'Its time passed and it was not carried out.'], 'failed' => ['فشل بعد كل المحاولات.', 'It failed after every try.'],
    'unknown' => ['لا نعرف إن كان خرج أم لا.', 'It is not known whether it went out.'], 'backup_db' => ['نسخ قاعدة البيانات.', 'Copying the database.'], 'upload_manifest' => ['رفع ملف إلى Drive.', 'Uploading a file to Drive.']];
const OPS_SEVERITY_NAMES = ['urgent' => ['عاجل', 'Urgent', 'down'], 'attention' => ['يحتاج متابعة', 'Needs attention', 'degraded'], 'info' => ['للعلم', 'For your information', 'unknown']];
const OPS_EVENT_STATE_NAMES = ['open' => ['جديد', 'New'], 'acked' => ['مستلَم', 'Taken'], 'resolved' => ['مغلق', 'Closed'], 'notice' => ['خبر', 'News']];
const OPS_FILTER_NAMES = ['needs' => ['يحتاج متابعة', 'Needs someone'], 'unread' => ['غير مقروء', 'Unread'], 'mine' => ['مسند لي', 'Mine'], 'open' => ['جديد', 'New'], 'acked' => ['مستلَم', 'Taken'], 'resolved' => ['مغلق', 'Closed'], 'notice' => ['أخبار', 'News'], 'all' => ['الكل', 'All']];
const OPS_DID = ['opened' => ['ظهر', 'Appeared'], 'again' => ['تكرر بعد إغلاقه', 'Happened again after closing'], 'still' => ['ما زال موجودًا بعد يوم من إغلاقه', 'Still there a day after closing'], 'worse' => ['زادت خطورته', 'Got worse'], 'gone' => ['زال السبب', 'The cause is gone'],
    'acked' => ['استلمه', 'Taken by'], 'assigned' => ['أسنده', 'Assigned by'], 'resolved' => ['أغلقه', 'Closed by'], 'reopened' => ['أعاد فتحه', 'Opened again by']];

const OPS_INBOX_ACTIONS = ['ops_event_read', 'ops_event_ack', 'ops_event_assign', 'ops_event_resolve', 'ops_event_reopen', 'ops_filter_save', 'ops_filter_delete', 'ops_inbox_look'];

/** @return array{notice: string, to: string} */
function opsInboxAction(PDO $db, array $user, string $action): array
{
    $now = time();
    opsInboxTables($db);
    $id = in_array($action, ['ops_event_ack', 'ops_event_assign', 'ops_event_resolve', 'ops_event_reopen'], true) ? integer(field('event'), 1, PHP_INT_MAX) : 0;
    $filter = opsFilterClean(is_array($_POST['f'] ?? null) ? $_POST['f'] : []);
    $back = opsLink('ops_inbox', $filter['state'] === 'needs' ? ['state' => ''] + $filter : $filter);
    $one = opsLink('ops_inbox', ['event' => $id]);
    switch ($action) {
        case 'ops_event_read':
            $ids = is_array($_POST['ids'] ?? null) ? array_filter($_POST['ids'], 'is_string') : [];
            if ($ids === []) throw new InvalidArgumentException(m2L('اختر تنبيهًا واحدًا على الأقل.', 'Choose at least one event.'));
            $n = opsEventsRead($db, $user, $ids, integer(field('seen'), 1, PHP_INT_MAX), $now);
            return ['notice' => m2L("عُلّمت كمقروءة: $n. القراءة لا تغلق العطل.", "Marked as read: $n. Reading does not close a fault."), 'to' => $back];
        case 'ops_event_ack': opsEventAck($db, $user, $id, $now); return ['notice' => m2L('استلمته. يبقى مفتوحًا حتى تغلقه أو يزول سببه.', 'You took it. It stays open until you close it or its cause is gone.'), 'to' => $one];
        case 'ops_event_assign': opsEventAssign($db, $user, $id, integer(field('person'), 1, PHP_INT_MAX), $now); return ['notice' => m2L('أُسند.', 'Assigned.'), 'to' => $one];
        case 'ops_event_resolve':
            opsEventResolve($db, $user, $id, integer(field('n'), 0, PHP_INT_MAX), field('note'), $now);
            return ['notice' => m2L('أُغلق. لو تكرر العطل يُفتح من جديد.', 'Closed. If it happens again it opens again.'), 'to' => $one];
        case 'ops_event_reopen': opsEventReopen($db, $user, $id, $now); return ['notice' => m2L('فُتح من جديد.', 'Opened again.'), 'to' => $one];
        case 'ops_filter_save': opsFilterSave($db, $user, field('name'), $filter, $now); return ['notice' => m2L('حُفظ الفلتر.', 'The filter was saved.'), 'to' => $back];
        case 'ops_filter_delete': opsFilterDelete($db, $user, field('name')); return ['notice' => m2L('حُذف الفلتر.', 'The filter was deleted.'), 'to' => opsLink('ops_inbox')];
        case 'ops_inbox_look':
            $r = opsInboxCollect($db, $now);
            return ['notice' => m2L("راجعنا كل المصادر. جديد: {$r['opened']}، تكرر: {$r['again']}، زال: {$r['gone']}.", "Every source was looked at. New: {$r['opened']}, again: {$r['again']}, gone: {$r['gone']}.") . ($r['unread'] === [] ? '' : ' ' . m2L('مصادر لم تُقرأ: ' . count($r['unread']), 'Sources that could not be read: ' . count($r['unread']))), 'to' => opsLink('ops_inbox')];
    }
    throw new InvalidArgumentException(m2L('الإجراء غير متاح.', 'This action is not available.'));
}

/** The bell. Never in the way of a page: if the list cannot be read, the page opens without a number. */
function opsBell(PDO $db, array $user): string
{
    if (!opsEnabled() || !canSee($user, 'ops_inbox')) return '';
    try { opsInboxFresh($db); $n = opsUnread($db, $user); } catch (Throwable $failure) { error_log('Madar bell: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine()); $n = null; }
    $say = $n === null ? m2L('صندوق المتابعة. تعذّرت قراءة العدد', 'Inbox. The count could not be read') : ($n === 0 ? m2L('صندوق المتابعة، لا جديد', 'Inbox, nothing new') : m2L("صندوق المتابعة، غير مقروء: $n", "Inbox, $n unread"));
    return '<a class="ops-bell" href="' . e(opsLink('ops_inbox')) . '" aria-label="' . e($say) . '" title="' . e($say) . '"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M18 15V10a6 6 0 0 0-12 0v5l-2 3h16zM10 21h4"/></svg>'
        . ($n === null ? '<b aria-hidden="true">؟</b>' : ($n > 0 ? '<b aria-hidden="true">' . ($n > 99 ? '99+' : $n) . '</b>' : '')) . '</a>';
}

/** An event in words: [title, what it means, the next step]. Built from its kind and code; nothing raw is ever shown. */
function opsEventText(array $e): array
{
    [$name, $what, $next] = OPS_EVENT_NAMES[$e['kind']];
    $title = m2L(...$name); $means = m2L(...$what); $step = m2L(...$next);
    switch ($e['kind']) {
        case 'health':
            $part = OPS_SOURCE_NAMES[$e['subject']] ?? null;
            return [($part === null ? $title : m2L(...$part[0]) . ': ' . m2L($e['severity'] === 'urgent' ? 'متوقف' : 'متأثر', $e['severity'] === 'urgent' ? 'down' : 'affected')), opsReason($e['code']), m2L(...(OPS_REASONS[$e['code']][1] ?? ['افتح البطاقة.', 'Open the card.']))];
        case 'deploy': return [m2L(...(OPS_COMPONENT_NAMES[$e['subject']][0] ?? $name)) . ': ' . $title, m2L(...(OPS_FLAGS[$e['code']] ?? ['', ''])), $step];
        case 'deploy_done': return [$title . ': ' . m2L(...(OPS_COMPONENT_NAMES[$e['subject']][0] ?? $name)), $means, $step];
        case 'lesson_file': case 'review_agent': case 'review_fiqh': case 'tickets': case 'app_errors': return [$title, $means . $e['subject'], $step];
        case 'readings_old': return [$title, $means, $step];
        case 'cloud_job': return [$title, m2L(...(OPS_EVENT_CODES[$e['code']] ?? ['', ''])) . ' ' . $means, $step];
        default: return [$title . ($e['subject'] === '' ? '' : ': ' . $e['subject']), $means !== '' ? $means : m2L(...(OPS_EVENT_CODES[$e['code']] ?? ['', ''])), $step];
    }
}

/** The things behind an event, under it on the inbox page: which errors, which numbers. */
function opsEventInside(PDO $db, array $e, int $now): void
{
    $rows = [];
    if ($e['kind'] === 'app_errors') {
        appErrorTables($db);
        foreach ($db->query('SELECT type, message, place, n, builds FROM app_errors WHERE done_at IS NULL ORDER BY last_at DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['message'] === '' ? $r['type'] : $r['message'], m2L("تكرر {$r['n']} مرة", "{$r['n']} times") . ($r['builds'] === '' ? '' : ' · ' . m2L('نسخة ', 'build ') . str_replace("\n", '، ', $r['builds']))];
        }
    } elseif ($e['kind'] === 'health' && isset(OPS_SOURCES[$e['subject']])) {
        foreach (opsCard($db, $e['subject'], $now)['facts'] ?? [] as $k => $v) if (isset(OPS_FACTS[$k]) && $v !== null) $rows[] = [m2L(OPS_FACTS[$k][0], OPS_FACTS[$k][1]), opsFactText($k, $v, $now)];
    }
    if ($rows === [] || $e['state'] === 'resolved') return;
    ?><ul class="ops-inside"><?php foreach ($rows as [$name, $value]): ?><li><bdi><?= e((string) $name) ?></bdi> <span class="muted"><?= e((string) $value) ?></span></li><?php endforeach; ?></ul><?php
}

function opsPeople(PDO $db): array { return array_map('strval', $db->query('SELECT id, username FROM users')->fetchAll(PDO::FETCH_KEY_PAIR)); }

function opsFilterFields(array $f): void { foreach ($f as $k => $v) if ($v !== '') echo '<input type="hidden" name="f[' . e($k) . ']" value="' . e($v) . '">'; }

function opsInboxView(PDO $db, array $user, ?int $now = null): void
{
    $now ??= time();
    opsInboxFresh($db, $now);
    $one = $_GET['event'] ?? null;
    if (is_string($one) && preg_match('/^[1-9]\d{0,15}$/D', $one) === 1) { opsEventView($db, $user, opsEvent($db, $user, (int) $one), $now); return; }
    $f = opsFilterClean($_GET);
    $rows = opsEvents($db, $user, $f, $now, static fn (array $e): string => implode(' ', opsEventText($e)));
    $people = opsPeople($db);
    $saved = opsFilters($db, $user);
    $unread = opsUnread($db, $user);
    $last = opsReader($db, 'inbox');
    $sections = opsEventSections($user);
    ?>
    <section class="panel ops-sum ops-sum-<?= $unread > 0 ? 'degraded' : 'healthy' ?>">
      <div><h2><?= e($unread === 0 ? m2L('قرأت كل شيء', 'You have read everything') : m2L("غير مقروء: $unread", "Unread: $unread")) ?></h2>
        <p class="muted"><?= e(m2L('قراءة التنبيه لا تعني أن العطل انتهى. يُغلق عندما يزول سببه أو تغلقه أنت.', 'Reading an event does not mean the fault is over. It closes when its cause is gone or when you close it.')) ?> <?= e(m2L('آخر مراجعة للمصادر: ', 'Sources last looked at: ') . opsWhen($last === null ? null : (int) $last['at'], $now)) ?></p></div>
      <?php if (allowedAction($user, 'ops_inbox_look', 'ops_inbox')): ?><form method="post" action="<?= e(opsLink('ops_inbox')) ?>"><?php controls('ops_inbox_look'); ?><button class="quiet"><?= e(m2L('راجع المصادر الآن', 'Look at the sources now')) ?></button></form><?php endif; ?>
    </section>
    <section class="panel"><form method="get" action="./" class="ops-filter"><input type="hidden" name="section" value="ops_inbox">
        <label><?= e(m2L('ابحث', 'Search')) ?><input type="search" name="q" maxlength="60" value="<?= e($f['q']) ?>"></label>
        <label><?= e(m2L('الحالة', 'State')) ?><select name="state"><?php foreach (OPS_FILTER_NAMES as $id => $n): ?><option value="<?= e($id) ?>"<?= $f['state'] === $id ? ' selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label>
        <label><?= e(m2L('الأهمية', 'Importance')) ?><select name="severity"><option value=""><?= e(m2L('الكل', 'All')) ?></option><?php foreach (OPS_SEVERITY_NAMES as $id => $n): ?><option value="<?= e($id) ?>"<?= $f['severity'] === $id ? ' selected' : '' ?>><?= e(m2L($n[0], $n[1])) ?></option><?php endforeach; ?></select></label>
        <label><?= e(m2L('النوع', 'Kind')) ?><select name="kind"><option value=""><?= e(m2L('الكل', 'All')) ?></option><?php foreach (OPS_EVENT_NAMES as $id => $n) if (in_array(OPS_EVENT_KINDS[$id][0], $sections, true)): ?><option value="<?= e($id) ?>"<?= $f['kind'] === $id ? ' selected' : '' ?>><?= e(m2L(...$n[0])) ?></option><?php endif; ?></select></label>
        <label><?= e(m2L('الوقت', 'Time')) ?><select name="days"><?php foreach (['' => ['أي وقت', 'Any time'], '1' => ['آخر 24 ساعة', 'Last 24 hours'], '7' => ['آخر 7 أيام', 'Last 7 days'], '30' => ['آخر 30 يومًا', 'Last 30 days']] as $id => $n): ?><option value="<?= e((string) $id) ?>"<?= $f['days'] === (string) $id ? ' selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label>
        <button class="primary"><?= e(m2L('اعرض', 'Show')) ?></button></form>
      <?php if ($saved !== []): ?><ul class="ops-saved" aria-label="<?= e(m2L('فلاترك المحفوظة', 'Your saved filters')) ?>"><?php foreach ($saved as $name => $s): ?><li><a href="<?= e(opsLink('ops_inbox', $s)) ?>"<?= $s === $f ? ' aria-current="true"' : '' ?>><?= e((string) $name) ?></a>
        <form method="post" action="<?= e(opsLink('ops_inbox')) ?>"><?php controls('ops_filter_delete'); ?><input type="hidden" name="name" value="<?= e((string) $name) ?>"><button class="quiet" aria-label="<?= e(m2L('احذف الفلتر ', 'Delete the filter ') . $name) ?>">×</button></form></li><?php endforeach; ?></ul><?php endif; ?>
      <details><summary><?= e(m2L('احفظ هذا الفلتر', 'Save this filter')) ?></summary><form method="post" class="ops-inline" action="<?= e(opsLink('ops_inbox')) ?>"><?php controls('ops_filter_save'); opsFilterFields($f); ?><label><?= e(m2L('الاسم', 'Name')) ?><input name="name" required maxlength="40"></label><button class="quiet"><?= e(m2L('احفظ', 'Save')) ?></button></form></details>
    </section>
    <?php if ($rows === []): ?><section class="panel"><p><?= e($f === opsFilterClean([]) ? m2L('لا يوجد ما يحتاج متابعة الآن.', 'Nothing needs anyone now.') : m2L('لا نتائج بهذا الفلتر.', 'Nothing matches this filter.')) ?></p></section><?php return; endif; ?>
    <form method="post" action="<?= e(opsLink('ops_inbox')) ?>"><?php controls('ops_event_read'); opsFilterFields($f); ?><input type="hidden" name="seen" value="<?= e($now) ?>">
      <ul class="ops-events">
        <?php foreach ($rows as $e): [$title, $means] = opsEventText($e); ?>
          <li class="ops-event<?= $e['unread'] ? ' ops-event-new' : '' ?> ops-edge-<?= e($e['state'] === 'resolved' ? 'healthy' : OPS_SEVERITY_NAMES[$e['severity']][2]) ?>">
            <label class="ops-pick"><input type="checkbox" name="ids[]" value="<?= e($e['id']) ?>"<?= $e['unread'] ? ' checked' : '' ?>><span class="visually-hidden"><?= e(m2L('اختر: ', 'Choose: ') . $title) ?></span></label>
            <div><h3><a href="<?= e(opsLink('ops_inbox', ['event' => $e['id']])) ?>"><?= e($title) ?></a><?php if ($e['unread']): ?> <span class="visually-hidden"><?= e(m2L('غير مقروء', 'unread')) ?></span><?php endif; ?></h3>
              <p><?= e($means) ?></p><?php opsEventInside($db, $e, $now); ?>
              <p class="ops-meta"><?= opsWordChip(OPS_SEVERITY_NAMES[$e['severity']]) ?> <span><?= e(m2L(...OPS_EVENT_STATE_NAMES[$e['state']])) ?></span><?php if ($e['n'] > 1): ?> <span><?= e(m2L("تكرر {$e['n']} مرات", "Happened {$e['n']} times")) ?></span><?php endif; ?>
                <?php if ($e['owner'] !== null): ?> <span><?= e(m2L('مع ', 'With ')) ?><bdi><?= e($people[$e['owner']] ?? '—') ?></bdi></span><?php endif; ?> <span><?= e(opsAge(max(0, $now - $e['last_at']))) ?></span></p></div></li>
        <?php endforeach; ?>
      </ul>
      <p><button class="primary"><?= e(m2L('علّم المختار كمقروء', 'Mark the chosen as read')) ?></button></p>
    </form>
    <?php
}

function opsEventView(PDO $db, array $user, ?array $e, int $now): void
{
    ?><p><a href="<?= e(opsLink('ops_inbox')) ?>"><?= e(m2L('صندوق المتابعة', 'Inbox')) ?></a></p><?php
    if ($e === null) { ?><section class="panel"><p><?= e(m2L('هذا التنبيه غير موجود أو ليس من صلاحيتك.', 'This event does not exist or is not yours to open.')) ?></p></section><?php return; }
    [$title, $means, $next] = opsEventText($e);
    [$href, $there] = opsEventTarget($db, $e);
    $people = opsPeople($db);
    $may = static fn (string $a): bool => allowedAction($user, $a, 'ops_inbox');
    $go = static function (string $action, string $label, string $class, array $hidden = [], string $extra = '') use ($e): void { ?><form method="post" action="<?= e(opsLink('ops_inbox', ['event' => $e['id']])) ?>"><?php controls($action); foreach (['event' => $e['id']] + $hidden as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; echo $extra; ?><button<?= $class === '' ? '' : ' class="' . e($class) . '"' ?>><?= e($label) ?></button></form><?php };
    $q = $db->prepare('SELECT * FROM ops_event_log WHERE event = ? ORDER BY id DESC LIMIT 100');
    $q->execute([$e['id']]);
    $mine = opsEventMine($user, $e);
    ?>
    <section class="panel ops-sum ops-sum-<?= e($e['state'] === 'resolved' ? 'healthy' : OPS_SEVERITY_NAMES[$e['severity']][2]) ?>">
      <div><h2><?= e($title) ?> <?= opsWordChip(OPS_SEVERITY_NAMES[$e['severity']]) ?></h2>
        <p><?= e($means) ?></p><?php opsEventInside($db, $e, $now); ?>
        <?php if ($e['state'] !== 'notice'): ?><p><strong><?= e(m2L('ما تفعله: ', 'What to do: ')) ?></strong><?= e($next) ?></p><?php endif; ?>
        <?php if ($e['state'] === 'resolved' && $e['cause'] === 1): ?><p class="alert warn"><?= e(m2L('أُغلق والسبب ما زال موجودًا. لو بقي يومًا كاملًا أو تكرر يُفتح من جديد.', 'It was closed while its cause is still there. If that lasts a day or happens again, it opens again.')) ?></p><?php endif; ?>
        <?php if (!$there): ?><p class="alert warn"><?= e(m2L('العنصر نفسه لم يعد موجودًا. الرابط يفتح القسم.', 'The thing itself is no longer there. The link opens its section.')) ?></p><?php endif; ?>
        <p><a class="button quiet" href="<?= e($href) ?>"><?= e($there ? m2L('افتح العنصر', 'Open it') : m2L('افتح القسم', 'Open the section')) ?></a></p></div>
    </section>
    <?php if ($e['state'] !== 'notice'): ?>
    <section class="panel"><h2><?= e(m2L('المتابعة', 'Follow up')) ?></h2>
      <div class="ops-do">
        <?php if ($e['state'] === 'open' && $may('ops_event_ack')) $go('ops_event_ack', m2L('استلمته', 'I have it'), 'primary'); ?>
        <?php if ($e['state'] === 'resolved' && $mine && $may('ops_event_reopen')) $go('ops_event_reopen', m2L('افتحه من جديد', 'Open it again'), 'quiet'); ?>
        <?php $can = opsEventPeople($db, $e['section']); if ($e['state'] !== 'resolved' && $may('ops_event_assign')):
            if (count($can) < 2): ?><p class="muted"><?= e(m2L('أنت الوحيد الذي يستطيع فتح هذا القسم، فلا يوجد من تُسنده إليه.', 'You are the only one who can open that section, so there is nobody to assign it to.')) ?></p><?php else:
            $options = ''; foreach ($can as $id => $name) $options .= '<option value="' . e($id) . '"' . ($e['owner'] === $id ? ' selected' : '') . '>' . e($name) . '</option>';
            $go('ops_event_assign', m2L('أسند', 'Assign'), 'quiet', [], '<label>' . e(m2L('أسنده إلى', 'Assign to')) . '<select name="person">' . $options . '</select></label>'); endif; endif; ?>
      </div>
      <?php if ($e['state'] !== 'resolved' && $mine && $may('ops_event_resolve')): ?><details><summary><?= e(m2L('أغلق التنبيه', 'Close the event')) ?></summary>
        <p class="hint"><?= e($e['cause'] === 1 && OPS_EVENT_KINDS[$e['kind']][1] ? m2L('السبب ما زال موجودًا. الإغلاق يخفيه من القائمة ولا يصلحه.', 'Its cause is still there. Closing hides it from the list and mends nothing.') : m2L('أغلقه بعد أن تعالج السبب.', 'Close it after you have dealt with the cause.')) ?></p>
        <?php $go('ops_event_resolve', m2L('أغلقه', 'Close it'), 'primary', ['n' => $e['n']], '<label>' . e(m2L('ماذا فعلت؟ (اختياري)', 'What did you do? (optional)')) . '<input name="note" maxlength="300"></label>'); ?></details><?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="panel"><h2><?= e(m2L('التفاصيل', 'Details')) ?></h2>
      <dl class="ops-facts">
        <div><dt><?= e(m2L('الحالة', 'State')) ?></dt><dd><?= e(m2L(...OPS_EVENT_STATE_NAMES[$e['state']])) ?></dd></div>
        <div><dt><?= e(m2L('مع', 'With')) ?></dt><dd><bdi><?= e($e['owner'] === null ? m2L('لا أحد', 'Nobody') : ($people[$e['owner']] ?? '—')) ?></bdi></dd></div>
        <div><dt><?= e(m2L('عدد المرات', 'Times')) ?></dt><dd><?= e($e['n']) ?></dd></div>
        <div><dt><?= e(m2L('أول ظهور', 'First seen')) ?></dt><dd><?= e(opsWhen($e['first_at'], $now)) ?></dd></div>
        <div><dt><?= e(m2L('آخر مرة', 'Last time')) ?></dt><dd><?= e(opsWhen($e['last_at'], $now)) ?></dd></div>
      </dl></section>
    <section class="panel"><h2><?= e(m2L('التاريخ', 'History')) ?></h2><ol class="ops-lines">
      <?php foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l): $by = (int) $l['actor']; ?><li><strong><?= e(m2L(...(OPS_DID[$l['did']] ?? [$l['did'], $l['did']]))) ?></strong><?php if ($by !== 0): ?> <bdi><?= e($people[$by] ?? '—') ?></bdi><?php endif; ?>
        <?php if ($l['did'] === 'assigned'): ?> <?= e(m2L('إلى', 'to')) ?> <bdi><?= e($people[(int) $l['detail']] ?? '—') ?></bdi><?php elseif ($l['did'] === 'resolved' && $l['detail'] !== ''): ?> · <?= e($l['detail']) ?><?php endif; ?> <span class="muted"><?= e(opsWhen((int) $l['at'], $now)) ?></span></li><?php endforeach; ?>
    </ol></section>
    <?php
}
