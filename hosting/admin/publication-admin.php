<?php
declare(strict_types=1);

require_once __DIR__ . '/publication-jobs.php';

/* M5-04: the page «مواعيد النشر». It works without scripts: every step is a form or a link. publication-jobs.php does the work. */

const PUBLICATION_ACTIONS = ['pub_preview', 'pub_schedule', 'pub_cancel', 'pub_stop_preview', 'pub_stop', 'pub_reuse'];
const PUBLICATION_KIND_NAMES = ['article' => ['مقال', 'Article'], 'announcement' => ['إعلان الرئيسية', 'Home announcement'], 'card' => ['بطاقة أو بنر المكتبة', 'Library card or banner'],
    'dua' => ['دعاء اليوم', 'Daily supplication'], 'release' => ['إصدار تصميم موقّع', 'Signed design release'], 'site' => ['صفحة في الموقع', 'Website page']];
const PUBLICATION_STATUS_NAMES = ['scheduled' => ['في الانتظار', 'Waiting'], 'live' => ['يُعرض الآن', 'Showing now'], 'done' => ['نُشر', 'Published'], 'ended' => ['انتهى', 'Ended'],
    'cancelled' => ['أُلغي', 'Cancelled'], 'blocked' => ['توقف', 'Stopped'], 'missed' => ['فات موعده', 'Missed']];

const PUBLICATION_DAYS = [['الأحد', 'Sun'], ['الاثنين', 'Mon'], ['الثلاثاء', 'Tue'], ['الأربعاء', 'Wed'], ['الخميس', 'Thu'], ['الجمعة', 'Fri'], ['السبت', 'Sat']];

function publicationHandles(string $action): bool { return in_array($action, PUBLICATION_ACTIONS, true); }

function publicationLink(array $query = []): string
{
    return './?' . http_build_query(['section' => 'publication'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}

function publicationRequest(): array
{
    $out = [];
    foreach (['ref', 'generation', 'start', 'end', 'priority', 'replaces'] as $name) $out[$name] = field($name);
    // The list carries the release's own number, because two designs may wait for one channel.
    if (preg_match('/^(release:[^#]+)#(\d+)$/D', $out['ref'], $m) === 1) [$out['ref'], $out['generation']] = [$m[1], $m[2]];
    return $out;
}

/** @return array{notice?: string, preview?: array, stop?: array} */
function publicationAction(PDO $db, array $user, string $action): array
{
    $id = field('id');
    switch ($action) {
        case 'pub_preview': return ['preview' => publicationPreview($db, $user, $in = publicationRequest()), 'request' => $in];
        case 'pub_schedule':
            $job = publicationJob($db, publicationSchedule($db, $user, publicationRequest(), field('m4_token')));
            return ['notice' => m2L('حُدد الموعد: ', 'Scheduled: ') . $job['label'] . ' — ' . publicationWhen((int) $job['start_at'])];
        case 'pub_cancel':
            publicationCancel($db, $user, $id);
            return ['notice' => m2L('أُلغي الموعد. لم يصل شيء للمستخدمين.', 'Cancelled. Nothing reached readers.')];
        case 'pub_stop_preview': return ['stop' => publicationStopPreview($db, $user, $id)];
        case 'pub_stop':
            publicationStop($db, $user, $id, field('m4_token'));
            return ['notice' => m2L('توقف العرض وعاد ما قبله.', 'Stopped; what was before is back.')];
        default:
            publicationReuse($db, $id);
            return ['notice' => m2L('عاد العنصر إلى المسودة. اختره من القائمة وحدد موعدًا جديدًا.', 'The item is back in the draft. Choose it and give it a new time.')];
    }
}

/** "الجمعة 2027-02-05 06:00 القاهرة (04:00 UTC)" */
function publicationWhen(int $at): string
{
    $local = (new DateTimeImmutable("@$at"))->setTimezone(new DateTimeZone(PUBLICATION_ZONE));
    $utc = gmdate('Y-m-d', $at) === $local->format('Y-m-d') ? gmdate('H:i', $at) : gmdate('Y-m-d H:i', $at);
    // Isolated, so that an Arabic line does not turn the year, month and day around.
    return m2L(...PUBLICATION_DAYS[(int) $local->format('w')]) . " \u{2066}" . $local->format('Y-m-d H:i') . "\u{2069} " . m2L('القاهرة', 'Cairo') . " (\u{2066}{$utc} UTC\u{2069})";
}

function publicationKindName(string $kind): string { return m2L(...PUBLICATION_KIND_NAMES[$kind]); }

function publicationBadge(string $status): string
{
    $tone = ['live' => 'published', 'done' => 'published', 'blocked' => 'danger', 'missed' => 'danger', 'scheduled' => 'warn'][$status] ?? '';
    return '<span class="badge ' . $tone . '">' . e(m2L(...PUBLICATION_STATUS_NAMES[$status])) . '</span>';
}

/** What a person reads of an item, in both languages. */
function publicationItemView(?array $item, string $kind): void
{
    if ($item === null) { ?><p class="muted"><?= e(m2L('لا شيء: لا يراه المستخدم.', 'Nothing: readers do not see it.')) ?></p><?php return; }
    $line = static function (mixed $v): array { return is_array($v) ? [(string) ($v['ar'] ?? ''), (string) ($v['en'] ?? '')] : [(string) $v, '']; };
    $lines = match ($kind) {
        'article' => [$line($item['title'] ?? ''), $line($item['description'] ?? ''), $line($item['body'] ?? '')],
        'dua' => [$line($item['title'] ?? ''), $line($item['wording'] ?? ''), $line($item['source'] ?? '')],
        'release' => [['Gen ' . ($item['generation'] ?? ''), '']],
        'site' => [$line($item['title'] ?? ''), $line($item['description'] ?? ''), ...array_map(static fn (array $b): array => $line($b['title'] ?? ''), $item['blocks'] ?? [])],
        default => [[(string) ($item['ar'] ?? ''), (string) ($item['en'] ?? '')], [(string) ($item['subtitle_ar'] ?? ''), (string) ($item['subtitle_en'] ?? '')]],
    };
    foreach ($lines as [$ar, $en]) {
        if ($ar !== '') { ?><p dir="rtl" lang="ar"><?= e(mb_strimwidth($ar, 0, 600, '…')) ?></p><?php }
        if ($en !== '') { ?><p dir="ltr" lang="en"><?= e(mb_strimwidth($en, 0, 600, '…')) ?></p><?php }
    }
    if (($item['link'] ?? '') !== '') { ?><p><bdi class="media-key"><?= e((string) $item['link']) ?></bdi></p><?php }
}

function publicationPreviewView(array $p, array $request): void
{
    ?>
    <section class="panel pub-preview" id="confirm-action" aria-label="<?= e(m2L('معاينة الموعد', 'Schedule preview')) ?>">
      <h2><?= e(publicationKindName($p['kind'])) ?>: <bdi><?= e($p['title']) ?></bdi></h2>
      <ul class="pub-facts">
        <li><strong><?= e(m2L('يبدأ', 'Starts')) ?></strong> <?= e(publicationWhen($p['start']['at'])) ?><?php if ($p['start']['twice']): ?> <span class="badge warn"><?= e(m2L('هذه الساعة تتكرر ليلة نهاية التوقيت الصيفي؛ المقصود المرة الأولى', 'This hour comes twice that night; the first one is meant')) ?></span><?php endif; ?></li>
        <li><strong><?= e(m2L('ينتهي', 'Ends')) ?></strong> <?= e($p['end'] === null ? m2L('لا ينتهي وحده', 'Does not end by itself') : publicationWhen($p['end']['at'])) ?></li>
        <li><strong><?= e(m2L('الأولوية', 'Priority')) ?></strong> <?= e((string) $p['priority']) ?></li>
        <li><strong><?= e(m2L('النسخة', 'Version')) ?></strong> <bdi><?= e(substr(publicationSha($p['item']), 0, 12)) ?></bdi></li>
      </ul>
      <div class="media-compare">
        <div><h3><?= e(m2L('الآن عند المستخدم', 'Readers have now')) ?></h3><?php publicationItemView($p['base'], $p['kind']); ?></div>
        <div><h3><?= e(m2L('من وقت البداية', 'From the start time')) ?></h3><?php publicationItemView($p['item'], $p['kind']); ?></div>
      </div>
      <?php if (count($p['timeline']) > 2): ?><h3><?= e(m2L('من يظهر ومتى؟', 'Who shows when?')) ?></h3>
        <ol><?php foreach ($p['timeline'] as $t): ?><li><?= e(publicationWhen($t['from'])) ?>: <strong><?= e($t['label'] ?? m2L('ما كان قبل المواعيد', 'What was there before')) ?></strong></li><?php endforeach; ?></ol><?php endif; ?>
      <p class="muted"><?= e($p['kind'] === 'release' ? m2L('يُنشر هذا الإصدار الموقّع كما هو.', 'This signed release goes out as it is.')
          : m2L('يُنشر هذا العنصر وحده بهذا النص. أي تعديل بعد الآن في المسودة لا يدخل فيه. لا يُرسل إشعار.', 'Only this item goes out, with this text. Later edits of the draft do not enter it. No notification is sent.')) ?></p>
      <?php if ($p['problems'] !== []): ?><div class="alert warn" role="alert"><strong><?= e(m2L('لا يمكن تحديد الموعد:', 'It cannot be scheduled:')) ?></strong><ul><?php foreach ($p['problems'] as $why): ?><li><?= e($why) ?></li><?php endforeach; ?></ul></div>
      <?php else: ?>
        <?php if ($p['kind'] !== 'release') m4ScreenButton(['kind' => 'publication', 'request' => array_filter(['start' => $p['start']['local']] + $request, static fn (string $v): bool => $v !== '')], m2L('معاينة كما يراها المستخدم', 'See it as a user would')); ?>
        <?php if ($p['confirmation'] === null): ?><p class="alert warn" role="alert"><?= e((string) $p['publication']['reason']) ?></p>
        <?php else: ?>
          <form method="post" class="row" action="<?= e(publicationLink()) ?>"><?php controls('pub_schedule'); ?>
            <?php foreach (['start' => $p['start']['local']] + $request as $name => $value): ?><input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>"><?php endforeach; ?>
            <input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
            <button class="primary"><?= e(m2L('أكّد الموعد', 'Confirm the time')) ?></button> <a class="button quiet" href="<?= e(publicationLink()) ?>"><?= e(m2L('إلغاء', 'Cancel')) ?></a></form>
        <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}

function publicationStopView(array $s): void
{
    ?>
    <section class="panel pub-preview" id="confirm-action" aria-label="<?= e(m2L('معاينة الإيقاف', 'Stop preview')) ?>">
      <h2><?= e(m2L('إيقاف', 'Stop')) ?>: <bdi><?= e($s['job']['label']) ?></bdi></h2>
      <div class="media-compare">
        <div><h3><?= e(m2L('الآن', 'Now')) ?></h3><?php publicationItemView($s['now'], $s['job']['kind']); ?></div>
        <div><h3><?= e(m2L('بعد الإيقاف', 'After stopping')) ?></h3><?php publicationItemView($s['after'], $s['job']['kind']); ?></div>
      </div>
      <form method="post" class="row" action="<?= e(publicationLink()) ?>"><?php controls('pub_stop'); ?><input type="hidden" name="id" value="<?= e($s['job']['id']) ?>"><input type="hidden" name="m4_token" value="<?= e($s['confirmation']['token']) ?>">
        <button class="primary"><?= e(m2L('أوقفه الآن', 'Stop it now')) ?></button> <a class="button quiet" href="<?= e(publicationLink()) ?>"><?= e(m2L('اتركه', 'Leave it')) ?></a></form>
    </section>
    <?php
}

function publicationForm(PDO $db, array $request): void
{
    $moving = null;
    if (($request['replaces'] ?? '') !== '') { $moving = publicationJob($db, $request['replaces']); if ($moving['status'] !== 'scheduled') $moving = null; }
    $now = time();
    $value = static fn (string $name, string $else = ''): string => ($request[$name] ?? '') !== '' ? $request[$name] : $else;
    $groups = [];
    foreach ($moving === null ? publicationCandidates($db) : [] as $c) $groups[$c['kind']][] = $c;
    ?>
    <section class="panel" id="pub-new" aria-label="<?= e(m2L('موعد جديد', 'New schedule')) ?>">
      <h2><?= e($moving === null ? m2L('موعد جديد', 'New schedule') : m2L('تغيير الموعد: ', 'Change the time: ') . $moving['label']) ?></h2>
      <?php if ($moving === null && $groups === []): ?>
        <p><?= e(m2L('لا يوجد عنصر معتمد مختلف عن المنشور. اكتب المقال أو الإعلان أو البطاقة واعتمدها في المسودة، ولا تنشر المكتبة، ثم ارجع هنا.', 'No approved item differs from what readers have. Write and approve an article, announcement or card in the draft, do not publish the library, then come back.')) ?></p>
        <p class="row"><a class="button quiet" href="./?section=articles"><?= e(m2L('المقالات', 'Articles')) ?></a> <a class="button quiet" href="./?section=app_settings"><?= e(m2L('إعلان الرئيسية', 'Home announcement')) ?></a> <a class="button quiet" href="./?section=library_promo"><?= e(m2L('بطاقات المكتبة', 'Library cards')) ?></a></p>
      <?php else: ?>
      <form method="post" class="pub-form" action="<?= e(publicationLink()) ?>#confirm-action"><?php controls('pub_preview'); ?>
        <?php if ($moving !== null): ?><input type="hidden" name="ref" value="<?= e($moving['kind'] . ':' . $moving['subject']) ?>"><input type="hidden" name="replaces" value="<?= e($moving['id']) ?>">
        <?php else: ?><label><?= e(m2L('ما الذي يُنشر؟', 'What goes out?')) ?> <select name="ref" required>
          <?php foreach ($groups as $kind => $rows): ?><optgroup label="<?= e(publicationKindName($kind)) ?>"><?php foreach ($rows as $c): $ref = "{$kind}:{$c['subject']}" . ($kind === 'release' ? "#{$c['item']['generation']}" : ''); ?>
            <option value="<?= e($ref) ?>" <?= $value('ref') === "{$kind}:{$c['subject']}" ? 'selected' : '' ?>><?= e($c['title']) ?><?= $c['new'] ? '' : ' — ' . e(m2L('تعديل', 'changed')) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label><?php endif; ?>
        <label><?= e(m2L('البداية بتوقيت القاهرة', 'Start, Cairo time')) ?> <input type="datetime-local" name="start" value="<?= e($value('start', $moving['start_local'] ?? '')) ?>" min="<?= e(publicationLocal($now)) ?>"> <small><?= e(m2L('فارغ: الآن', 'Empty: now')) ?></small></label>
        <label><?= e(m2L('النهاية بتوقيت القاهرة', 'End, Cairo time')) ?> <input type="datetime-local" name="end" value="<?= e($value('end', $moving['end_local'] ?? '')) ?>"> <small><?= e(m2L('فارغ: لا ينتهي وحده', 'Empty: it does not end')) ?></small></label>
        <label><?= e(m2L('الأولوية', 'Priority')) ?> <input type="number" name="priority" min="1" max="99" value="<?= e($value('priority', (string) ($moving['priority'] ?? 10))) ?>"> <small><?= e(m2L('الأعلى يظهر عند التداخل', 'The higher shows when two overlap')) ?></small></label>
        <button class="primary"><?= e(m2L('عاين الموعد', 'Preview')) ?></button>
      </form>
      <?php endif; ?>
    </section>
    <?php
}

/** One month with what goes out on each day and the seasons of the app's own calendar. */
function publicationCalendar(PDO $db, string $month): void
{
    $tz = new DateTimeZone(PUBLICATION_ZONE);
    $first = DateTimeImmutable::createFromFormat('!Y-m-d', "$month-01", $tz) ?: new DateTimeImmutable('first day of this month midnight', $tz);
    $next = $first->modify('+1 month');
    $q = $db->prepare("SELECT * FROM publication_jobs WHERE status <> 'cancelled' AND start_at < ? AND COALESCE(end_at, start_at) >= CAST(? AS INTEGER) ORDER BY start_at");
    $q->execute([$next->getTimestamp(), $first->getTimestamp()]);
    $jobs = $q->fetchAll(PDO::FETCH_ASSOC);
    $today = substr(publicationLocal(time()), 0, 10);
    $months = [m2L('يناير', 'January'), m2L('فبراير', 'February'), m2L('مارس', 'March'), m2L('أبريل', 'April'), m2L('مايو', 'May'), m2L('يونيو', 'June'), m2L('يوليو', 'July'), m2L('أغسطس', 'August'), m2L('سبتمبر', 'September'), m2L('أكتوبر', 'October'), m2L('نوفمبر', 'November'), m2L('ديسمبر', 'December')];
    // The week starts on Saturday, as calendars in Egypt do.
    $lead = ((int) $first->format('w') + 1) % 7;
    ?>
    <section class="panel" aria-label="<?= e(m2L('التقويم', 'Calendar')) ?>">
      <div class="row head"><h2><?= e($months[(int) $first->format('n') - 1] . ' ' . $first->format('Y')) ?></h2>
        <span><a class="button quiet" href="<?= e(publicationLink(['month' => $first->modify('-1 month')->format('Y-m')])) ?>"><?= e(m2L('السابق', 'Previous')) ?></a> <a class="button quiet" href="<?= e(publicationLink(['month' => $next->format('Y-m')])) ?>"><?= e(m2L('التالي', 'Next')) ?></a></span></div>
      <div class="pub-week" aria-hidden="true"><?php foreach ([6, 0, 1, 2, 3, 4, 5] as $w): ?><span><?= e(m2L(...PUBLICATION_DAYS[$w])) ?></span><?php endforeach; ?></div>
      <ol class="pub-calendar">
        <?php for ($d = $first; $d < $next; $d = $d->modify('+1 day')):
            $ymd = $d->format('Y-m-d');
            $h = defaultsHijri($ymd);
            $marks = [];
            foreach (defaultsOccasions() as $o) if ($h !== null && $o['month'] === $h['month'] && $o['day'] === $h['day']) $marks[] = m2L($o['ar'], $o['en']);
            $season = campaignOn(campaignBuiltInSeasons(), $ymd);
            $rows = array_filter($jobs, static fn (array $j): bool => substr(publicationLocal((int) $j['start_at']), 0, 10) <= $ymd && $ymd <= substr(publicationLocal($j['end_at'] === null ? (int) $j['start_at'] : (int) $j['end_at'] - 1), 0, 10));
            ?>
          <li class="<?= $rows === [] && $marks === [] ? 'pub-empty' : '' ?>"<?= $ymd === $today ? ' aria-current="date"' : '' ?><?= $season === null ? '' : ' data-season="' . e($season) . '"' ?><?= $d == $first ? ' data-lead="' . $lead . '"' : '' ?>>
            <time datetime="<?= e($ymd) ?>"><?= e($d->format('j')) ?></time> <span class="pub-day"><?= e(m2L(...PUBLICATION_DAYS[(int) $d->format('w')])) ?></span> <small><?= $h === null ? '' : e($h['day'] . '/' . $h['month']) ?></small>
            <?php foreach ($marks as $mark): ?><span class="pub-mark"><?= e($mark) ?></span><?php endforeach; ?>
            <?php foreach ($rows as $j): ?><a href="#<?= e($j['id']) ?>" data-status="<?= e($j['status']) ?>"><?= e($j['label']) ?></a><?php endforeach; ?></li>
        <?php endfor; ?>
      </ol>
      <p class="muted"><?= e(m2L('الرقم الصغير هو اليوم والشهر الهجري بحساب التطبيق. زينة رمضان والعيد محفوظة على الهاتف وتعمل بلا إنترنت، وليست من هذه المواعيد.', 'The small number is the Hijri day and month by the app’s calendar. The Ramadan and Eid look is kept on the phone and works offline; it is not one of these schedules.')) ?></p>
    </section>
    <?php
}

function publicationList(PDO $db, array $filter): void
{
    $where = [];
    $args = [];
    if (isset(PUBLICATION_STATUS_NAMES[$filter['status']])) { $where[] = 'status = ?'; $args[] = $filter['status']; }
    if (isset(PUBLICATION_KIND_NAMES[$filter['kind']])) { $where[] = 'kind = ?'; $args[] = $filter['kind']; }
    $q = $db->prepare('SELECT * FROM publication_jobs' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . " ORDER BY CASE status WHEN 'live' THEN 0 WHEN 'scheduled' THEN 1 ELSE 2 END, CASE WHEN status IN ('live', 'scheduled') THEN start_at ELSE -start_at END LIMIT 200");
    $q->execute($args);
    $jobs = $q->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($db->query('SELECT id, username FROM users')->fetchAll(PDO::FETCH_ASSOC), 'username', 'id');
    ?>
    <section class="panel" aria-label="<?= e(m2L('كل المواعيد', 'All schedules')) ?>">
      <h2><?= e(m2L('كل المواعيد', 'All schedules')) ?></h2>
      <form method="get" class="row"><input type="hidden" name="section" value="publication">
        <label><?= e(m2L('الحالة', 'State')) ?> <select name="status"><option value=""><?= e(m2L('الكل', 'All')) ?></option><?php foreach (PUBLICATION_STATUS_NAMES as $id => $n): ?><option value="<?= e($id) ?>" <?= $filter['status'] === $id ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label>
        <label><?= e(m2L('النوع', 'Kind')) ?> <select name="kind"><option value=""><?= e(m2L('الكل', 'All')) ?></option><?php foreach (PUBLICATION_KIND_NAMES as $id => $n): ?><option value="<?= e($id) ?>" <?= $filter['kind'] === $id ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label>
        <button class="quiet"><?= e(m2L('اعرض', 'Show')) ?></button></form>
      <?php if ($jobs === []): ?><p class="muted"><?= e(m2L('لا توجد مواعيد هنا.', 'No schedules here.')) ?></p><?php endif; ?>
      <ul class="pub-list"><?php foreach ($jobs as $j): ?><li id="<?= e($j['id']) ?>">
        <div><p><strong><bdi><?= e($j['label']) ?></bdi></strong> <?= publicationBadge($j['status']) ?> <span class="badge"><?= e(publicationKindName($j['kind'])) ?></span></p>
          <p><?= e(m2L('من', 'From')) ?> <?= e(publicationWhen((int) $j['start_at'])) ?><?php if ($j['end_at'] !== null): ?><br><?= e(m2L('إلى', 'To')) ?> <?= e(publicationWhen((int) $j['end_at'])) ?><?php endif; ?></p>
          <?php if (in_array($j['status'], PUBLICATION_OPEN, true) && $j['status'] === 'scheduled' && publicationMoved($j)): ?><p class="alert warn"><?= e(m2L('تغيّرت قواعد التوقيت الصيفي بعد اعتماد هذا الموعد، فأصبحت ساعته مختلفة. غيّر الموعد إن أردت الساعة نفسها.', 'The summer-time rules changed after this was approved, so its clock time is different now. Change the time if you want the same hour.')) ?></p><?php endif; ?>
          <p class="muted"><?= e(m2L('الأولوية', 'Priority')) ?> <?= e((string) $j['priority']) ?> · <?= e(m2L('النسخة', 'Version')) ?> <bdi><?= e(substr($j['item_sha'], 0, 12)) ?></bdi> · <?= e(m2L('اعتمده', 'Approved by')) ?> <bdi><?= e((string) ($names[$j['actor']] ?? '—')) ?></bdi>
            <?php if ($j['applied_at'] !== null): ?> · <?= e(m2L('نُفذ', 'Ran')) ?> <?= e(publicationWhen((int) $j['applied_at'])) ?><?php endif; ?><?php if ((int) $j['attempts'] > 0): ?> · <?= e(m2L('محاولات فاشلة', 'Failed tries')) ?> <?= e((string) $j['attempts']) ?><?php endif; ?></p>
          <?php if (!in_array($j['result'], ['', 'cancelled'], true)): ?><p<?= in_array($j['status'], ['blocked', 'missed'], true) ? ' class="alert warn"' : '' ?>><?= e($j['result'] === 'replaced' ? m2L('استُبدل بموعد آخر.', 'Replaced by another time.') : $j['result']) ?></p><?php endif; ?></div>
        <div class="pub-buttons">
          <?php if ($j['kind'] === 'site'): ?><a class="button quiet" href="./?section=site&amp;record=<?= e(rawurlencode($j['subject'])) ?>"><?= e(m2L('افتح الصفحة', 'Open the page')) ?></a><?php endif; ?>
          <?php if ($j['status'] === 'scheduled'): if ($j['kind'] !== 'site'): ?><a class="button quiet" href="<?= e(publicationLink(['move' => $j['id']])) ?>#pub-new"><?= e(m2L('غيّر الموعد', 'Change the time')) ?></a><?php endif; ?>
            <form method="post" action="<?= e(publicationLink()) ?>"><?php controls('pub_cancel'); ?><input type="hidden" name="id" value="<?= e($j['id']) ?>"><button class="quiet"><?= e(m2L('ألغِ', 'Cancel it')) ?></button></form>
          <?php elseif ($j['status'] === 'live'): ?><form method="post" action="<?= e(publicationLink()) ?>#confirm-action"><?php controls('pub_stop_preview'); ?><input type="hidden" name="id" value="<?= e($j['id']) ?>"><button class="quiet"><?= e(m2L('أوقف الآن', 'Stop now')) ?></button></form>
          <?php elseif (!in_array($j['kind'], ['release', 'site'], true) && $j['status'] !== 'done'): ?><form method="post" action="<?= e(publicationLink()) ?>"><?php controls('pub_reuse'); ?><input type="hidden" name="id" value="<?= e($j['id']) ?>"><button class="quiet"><?= e(m2L('استخدمه من جديد', 'Use it again')) ?></button></form><?php endif; ?></div>
      </li><?php endforeach; ?></ul>
    </section>
    <?php
}

/** True when the zone's rules now give another moment for the hour the owner confirmed. The moment itself stays as it was confirmed. */
function publicationMoved(array $job): bool
{
    try { return publicationMoment($job['start_local'], $job['zone'])['at'] !== (int) $job['start_at']; } catch (InvalidArgumentException) { return true; }
}

function publicationAdminView(PDO $db, array $user, ?array $result = null): void
{
    publicationTables($db);
    $get = static fn (string $name): string => is_string($_GET[$name] ?? null) ? substr($_GET[$name], 0, 40) : '';
    if (isset($result['preview'])) publicationPreviewView($result['preview'], $result['request']);
    if (isset($result['stop'])) publicationStopView($result['stop']);
    $last = $db->query('SELECT last_run FROM publication_worker WHERE id = 1')->fetchColumn();
    $late = $last === false || (int) $last < time() - PUBLICATION_LATE;
    ?>
    <p class="<?= $late ? 'alert warn' : 'muted' ?>" role="status"><?= e($last === false ? m2L('المنفّذ التلقائي لم يعمل بعد على هذا الخادم. المواعيد تُحفظ، ولا يُنشر شيء حتى يعمل.', 'The automatic runner has not run on this server yet. Schedules are kept, and nothing goes out until it runs.')
        : ($late ? m2L('المنفّذ التلقائي متوقف منذ ', 'The automatic runner has been silent since ') : m2L('آخر عمل للمنفّذ التلقائي: ', 'The automatic runner last ran: ')) . publicationWhen((int) $last)) ?>
      <?= e(m2L('قد يتأخر التنفيذ حتى 5 دقائق عن الموعد، ويصل للهاتف عند أول مزامنة بعده.', 'An item may go out up to 5 minutes late, and reaches a phone at its next sync.')) ?></p>
    <?php
    publicationForm($db, $result['request'] ?? ['replaces' => $get('move')]);
    publicationCalendar($db, preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $get('month')) === 1 ? $get('month') : substr(publicationLocal(time()), 0, 7));
    publicationList($db, ['status' => $get('status'), 'kind' => $get('kind')]);
}
