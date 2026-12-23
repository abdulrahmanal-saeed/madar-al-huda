<?php
declare(strict_types=1);

require_once __DIR__ . '/news-campaigns.php';
require_once __DIR__ . '/site-admin.php';
require_once __DIR__ . '/publication-admin.php';

/* M6-06: the page «الإشعارات». It works without scripts. news-campaigns.php does the work; nothing here sends anything by itself. */

const NOTIFY_ACTIONS = ['ntf_new', 'ntf_save', 'ntf_template', 'ntf_delete', 'ntf_preview', 'ntf_send', 'ntf_cancel', 'ntf_stop', 'ntf_again'];

function notifyHandles(string $action): bool { return in_array($action, NOTIFY_ACTIONS, true); }

function notifyLink(array $query = []): string { return './?' . http_build_query(['section' => 'notifications'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null)); }

/** The time as it was chosen in the form. */
function notifyWhenPosted(): array
{
    $days = is_array($_POST['days'] ?? null) ? array_values(array_filter($_POST['days'], 'is_string')) : [];
    return match (field('mode')) {
        'once' => ['mode' => 'once', 'start' => field('start')],
        'repeat' => ['mode' => 'repeat', 'start' => field('start'), 'every' => field('every'), 'days' => array_map('intval', $days), 'until' => field('until')],
        default => ['mode' => 'now'],
    };
}

/** @return array{notice?: string, to?: array, at?: string, preview?: array} */
function notifyAction(PDO $db, array $user, string $action): array
{
    if (!siteEnabled()) throw new InvalidArgumentException(m2L('مركز الإشعارات غير مفعّل على هذا الخادم.', 'The notification centre is not turned on on this server.'));
    notifyTables($db);
    $id = field('message');
    switch ($action) {
        case 'ntf_new':
            return ['notice' => m2L('أُنشئت المسودة. لا تُرسل قبل أن تعاينها وتؤكدها.', 'The draft was made. It is not sent before you preview and confirm it.'), 'to' => ['message' => notifyNew($db, $user, field('from'))]];
        case 'ntf_save':
            $known = sitePictureChoices($db, ['blocks' => [['type' => 'text', 'image' => notifyMessage($db, $id)['doc']['image']]]]);
            notifySave($db, $user, $id, integer(field('rev'), 0, 2100000000), ['title' => sitePair('title'), 'body' => sitePair('body'), 'image' => sitePictureFrom($db, field('image'), $known), 'category' => field('category'),
                'locales' => array_filter(['ar', 'en'], static fn (string $l): bool => field('in_' . $l) !== ''), 'target' => field('target'), 'audience' => field('audience')]);
            return ['notice' => m2L('حُفظت المسودة. لم يصل شيء لأحد.', 'Draft saved. Nothing reached anyone.'), 'to' => ['message' => $id]];
        case 'ntf_template':
            $new = notifyNew($db, $user, $id, 'template', field('name'));
            return ['notice' => m2L('حُفظ القالب.', 'The template was saved.'), 'to' => ['message' => $new]];
        case 'ntf_delete':
            notifyDelete($db, $user, $id);
            return ['notice' => m2L('حُذف. ما اعتُمد منه من قبل باقٍ في السجل بمواعيده.', 'Deleted. What was approved from it stays in the record, with its times.'), 'to' => []];
        case 'ntf_preview': return ['preview' => notifyPreview($db, $user, $id, notifyWhenPosted())];
        case 'ntf_send':
            $when = notifyWhenPosted();
            $series = notifyApprove($db, $user, $id, $when, field('m4_token'));
            // «Now» does not wait for the worker's next round; if this try stops, the worker takes it up.
            if ($when['mode'] === 'now') notifyTick($db);
            return ['notice' => $when['mode'] === 'now' ? m2L('اعتُمد الإشعار. نتيجته الفعلية في السجل أسفل الصفحة.', 'The notification was approved. Its actual result is in the record below.') : m2L('حُدد الموعد. يمكنك إلغاؤه قبل أن يحين.', 'Scheduled. You can cancel it before its time.'),
                'at' => $when['mode'] === 'now' ? 'ntf-record' : 'ntf-waiting', 'to' => []];
        case 'ntf_cancel':
            $run = field('run') === '' ? null : integer(field('run'), 1, PHP_INT_MAX);
            $n = notifyCancel($db, $user, field('series'), $run);
            return ['notice' => $run === null ? m2L('أُلغي ما بقي من السلسلة: ', 'What was left of the series was cancelled: ') . $n : m2L('أُلغي الموعد.', 'That time was cancelled.'), 'to' => [], 'at' => 'ntf-waiting'];
        case 'ntf_stop':
            notifyStop($db, $user, integer(field('run'), 1, PHP_INT_MAX));
            return ['notice' => m2L('توقف ظهوره للأجهزة التي لم تسأل بعد. من وصله يبقى عنده.', 'Devices that have not asked yet will not find it. Those that have it keep it.'), 'to' => [], 'at' => 'ntf-record'];
        default:
            notifyAgain($db, $user, integer(field('run'), 1, PHP_INT_MAX));
            notifyTick($db);
            return ['notice' => m2L('أُعيدت المحاولة. النتيجة في السجل.', 'Tried again. The result is in the record.'), 'to' => [], 'at' => 'ntf-record'];
    }
}

/** What is known about a run, and nothing more. @return array{0: string, 1: string} */
function notifyState(array $r): array
{
    $retry = $r['status'] === 'sending' && (int) $r['attempts'] > 0 && (int) $r['next_run_at'] > 0;
    return match ($r['status']) {
        'scheduled' => ['', m2L('في انتظار موعده', 'Waiting for its time')],
        'sending' => ['warn', $retry ? m2L('لم يقبله المزوّد بعد، وتُعاد المحاولة', 'The provider has not accepted it yet; trying again') : m2L('جارٍ الإرسال', 'Being sent')],
        'accepted' => ['published', m2L('قبله المزوّد', 'Accepted by the provider')],
        'feed' => ['published', m2L('متاح للأجهزة عندما تسأل', 'Available to devices when they ask')],
        'failed' => ['danger', m2L('رفضه المزوّد', 'Not accepted by the provider')],
        'unknown' => ['warn', m2L('نتيجته غير معروفة', 'Result unknown')],
        'cancelled' => ['', m2L('ملغى', 'Cancelled')],
        'missed' => ['danger', m2L('فات موعده ولم يخرج', 'Its time passed; it did not go out')],
        'stopped' => ['', m2L('أوقفته', 'Stopped by you')],
        default => ['danger', m2L('لم يُسمح بخروجه', 'Not allowed to go out')],
    };
}

function notifyTitle(array $doc): string { return siteTitle($doc['title']) ?: m2L('بلا عنوان', 'Untitled'); }

function notifyAudience(array $doc): string { return $doc['audience'] === 'live' ? m2L('كل المستخدمين', 'Everyone') : m2L('أجهزة الاختبار فقط', 'Test phones only'); }

function notifyLocales(array $doc): string { return implode(m2L(' و', ' and '), array_map(static fn (string $l): string => $l === 'ar' ? m2L('العربية', 'Arabic') : m2L('الإنجليزية', 'English'), $doc['locales'])); }

function notifyPlanName(array $plan): string
{
    if ($plan['mode'] !== 'repeat') return $plan['mode'] === 'now' ? m2L('فوري', 'Right away') : m2L('مرة واحدة', 'Once');
    $days = implode(m2L('، ', ', '), array_map(static fn (int $d): string => m2L(...PUBLICATION_DAYS[$d % 7]), $plan['days']));
    return match ($plan['every']) { 'day' => m2L('كل يوم', 'Every day'), 'week' => m2L('كل أسبوع: ', 'Every week: ') . $days, default => m2L('كل شهر', 'Every month') } . ' ' . m2L('حتى', 'until') . " \u{2066}{$plan['until']}\u{2069}";
}

function notifyAdminView(PDO $db, array $user, ?array $result = null): void
{
    if (!siteEnabled()) { ?><section class="panel"><p><?= e(m2L('مركز الإشعارات غير مفعّل على هذا الخادم بعد. يُشغّل عند إطلاق المرحلة السادسة.', 'The notification centre is not turned on on this server yet. It is turned on when stage six is released.')) ?></p></section><?php return; }
    notifyTables($db);
    $id = is_string($_GET['message'] ?? null) ? substr($_GET['message'], 0, 40) : '';
    $message = null;
    if ($id !== '') try { $message = notifyMessage($db, $id); } catch (InvalidArgumentException) { ?><p class="alert warn" role="status"><?= e(m2L('هذا الإشعار حُذف.', 'That notification was deleted.')) ?></p><?php }
    if (isset($result['preview'])) notifyPreviewView($result['preview']);
    if ($message !== null) { notifyEditor($db, $message); return; }
    ?>
    <section class="panel"><h2><?= e(m2L('حالة الإرسال', 'Sending')) ?></h2><ul class="pub-facts">
      <li><?= e(notifyProviderReady() ? m2L('المزوّد: Firebase مجهّز على هذا الخادم.', 'Provider: Firebase is set up on this server.') : m2L('المزوّد: غير مجهّز. الإشعارات متاحة فقط عندما يسأل التطبيق، كل نصف ساعة تقريبًا.', 'Provider: not set up. Notifications are found only when the app asks, about every half hour.')) ?></li>
      <li><?= e(notifyLive() ? m2L('الإرسال لكل المستخدمين: مفعّل.', 'Sending to everyone: on.') : m2L('الإرسال لكل المستخدمين: مقفول. المتاح أجهزة الاختبار فقط.', 'Sending to everyone: off. Only the test phones are available.')) ?></li>
      <li><?= e(m2L('لا يصل إلا لمن سمح بالإشعارات في هاتفه وتركها مفتوحة في التطبيق.', 'It reaches only those who allowed notifications on their phone and left them on in the app.')) ?></li>
      <li><?= e(m2L('لا نعرف من وصله الإشعار ولا من فتحه، ولا نسأل الهاتف عن ذلك.', 'We do not know who got a notification or opened it, and do not ask the phone.')) ?></li></ul>
      <p><a href="./?section=defaults_catalog#df-reminders"><?= e(m2L('تذكيرات الصلاة والأذكار شيء آخر: يشغّلها المستخدم على هاتفه، وبدايتها من هنا', 'Prayer and adhkar reminders are separate: the user turns them on, on the phone. Their starting points are here')) ?></a></p></section>
    <section class="panel"><h2><?= e(m2L('إشعار جديد', 'New notification')) ?></h2>
      <?php $all = $db->query('SELECT * FROM notify_messages ORDER BY updated_at DESC, id LIMIT 200')->fetchAll(PDO::FETCH_ASSOC); $of = static fn (string $kind): array => array_filter($all, static fn (array $m): bool => $m['kind'] === $kind); ?>
      <form method="post" class="pub-form" action="<?= e(notifyLink()) ?>"><?php controls('ntf_new'); ?>
        <label><?= e(m2L('يبدأ من', 'Begins from')) ?> <select name="from"><?php foreach (notifyStarters() as $k => $s): ?><option value="<?= e($k) ?>"><?= e(m2L($s[0]['ar'], $s[0]['en'])) ?></option><?php endforeach; ?>
          <?php if ($of('template') !== []): ?><optgroup label="<?= e(m2L('قوالبك', 'Your templates')) ?>"><?php foreach ($of('template') as $m): ?><option value="<?= e($m['id']) ?>"><?= e($m['name']) ?></option><?php endforeach; ?></optgroup><?php endif; ?></select></label>
        <button class="primary"><?= e(m2L('أنشئ مسودة', 'Make a draft')) ?></button></form></section>
    <?php foreach (['draft' => m2L('المسودات', 'Drafts'), 'template' => m2L('القوالب', 'Templates')] as $kind => $name): if ($of($kind) === []) continue; ?><section class="panel"><h2><?= e($name) ?></h2><ul class="pub-list"><?php foreach ($of($kind) as $m): $doc = json_decode($m['doc'], true, 32, JSON_THROW_ON_ERROR); ?>
      <li><div><p><a href="<?= e(notifyLink(['message' => $m['id']])) ?>"><strong><bdi><?= e($m['name'] !== '' ? $m['name'] : notifyTitle($doc)) ?></bdi></strong></a> <span class="badge"><?= e(m2L(...NOTIFY_CATEGORIES[$doc['category']])) ?></span></p><p class="muted"><?= e(m2L('آخر تعديل: ', 'Last changed: ') . publicationWhen((int) $m['updated_at'])) ?></p></div>
        <div class="pub-buttons"><a class="button quiet" href="<?= e(notifyLink(['message' => $m['id']])) ?>"><?= e(m2L('افتح', 'Open')) ?></a> <?php notifyButton('ntf_new', ['from' => $m['id']], $kind === 'draft' ? m2L('انسخ', 'Copy') : m2L('استخدمه', 'Use it')); ?> <?php notifyButton('ntf_delete', ['message' => $m['id']], m2L('احذف', 'Delete')); ?></div></li><?php endforeach; ?></ul></section><?php endforeach;
    $waiting = notifyRuns($db, true);
    ?><section class="panel" id="ntf-waiting"><h2><?= e(m2L('المواعيد القادمة', 'Coming up')) ?></h2>
      <?php if ($waiting === []): ?><p class="muted"><?= e(m2L('لا يوجد إشعار ينتظر موعده.', 'No notification is waiting.')) ?></p><?php endif; ?>
      <ul class="pub-list"><?php $seen = []; foreach ($waiting as $r): ?><li><div><p><strong><bdi><?= e(notifyTitle($r['doc'])) ?></bdi></strong> <span class="badge<?= $r['doc']['audience'] === 'live' ? ' warn' : '' ?>"><?= e(notifyAudience($r['doc'])) ?></span></p><p><?= e(publicationWhen((int) $r['due_at'])) ?></p><p class="muted"><?= e(notifyPlanName($r['plan'])) ?></p></div>
        <div class="pub-buttons"><?php notifyButton('ntf_cancel', ['series' => $r['series'], 'run' => $r['id']], m2L('ألغِ هذا الموعد', 'Cancel this time')); if ((int) $r['total'] > 1 && !isset($seen[$r['series']])) notifyButton('ntf_cancel', ['series' => $r['series']], m2L('ألغِ ما بقي من السلسلة', 'Cancel the rest of the series')); $seen[$r['series']] = true; ?></div></li><?php endforeach; ?></ul>
      <p class="muted"><?= e(m2L('يعمل العامل كل خمس دقائق، فقد يخرج الإشعار بعد موعده بدقائق.', 'The worker runs every five minutes, so a notification may go out a few minutes after its time.')) ?></p></section>
    <section class="panel" id="ntf-record"><h2><?= e(m2L('السجل', 'Record')) ?></h2>
      <?php $past = notifyRuns($db, false); if ($past === []): ?><p class="muted"><?= e(m2L('لم يخرج أي إشعار من هنا بعد.', 'No notification has gone out from here yet.')) ?></p><?php endif; ?>
      <ul class="pub-list"><?php foreach ($past as $r): [$tone, $state] = notifyState($r); $fresh = (int) $r['opened_at'] > time() - NOTIFY_WEEK; $stopped = $r['news_id'] !== null && notifyStopped($db, (int) $r['news_id']); ?><li><div><p><strong><bdi><?= e(notifyTitle($r['doc'])) ?></bdi></strong> <span class="badge <?= $tone ?>"><?= e($state) ?></span> <span class="badge"><?= e(notifyAudience($r['doc'])) ?></span></p>
          <p><?= e(publicationWhen((int) ($r['opened_at'] ?? $r['due_at']))) ?></p><?php if ($r['note'] !== ''): ?><p class="muted"><?= e($r['note']) ?></p><?php endif; ?>
          <?php if ((int) $r['attempts'] > 0): ?><p class="muted"><?= e(m2L('محاولات: ', 'Tries: ') . $r['attempts']) ?></p><?php endif; ?></div>
        <div class="pub-buttons"><?php notifyButton('ntf_new', ['from' => $r['series']], m2L('انسخ لإشعار جديد', 'Copy to a new one'));
          if ($fresh && !$stopped && in_array($r['status'], notifyProviderReady() ? ['failed', 'unknown', 'feed'] : ['failed', 'unknown'], true)) notifyButton('ntf_again', ['run' => $r['id']], m2L('أعد المحاولة', 'Try again'));
          if ($fresh && !$stopped) notifyButton('ntf_stop', ['run' => $r['id']], m2L('أوقف ظهوره لمن لم يصله', 'Stop it for those who do not have it')); ?></div></li><?php endforeach; ?></ul>
      <p class="muted"><?= e(m2L('«قبله المزوّد» لا تعني أنه ظهر على الهاتف. وما خرج لا يمكن سحبه من الأجهزة.', '“Accepted by the provider” does not mean that a phone showed it. What went out cannot be taken back from devices.')) ?></p></section>
    <?php
}

function notifyStopped(PDO $db, int $news): bool { return $db->query('SELECT state FROM content_news WHERE id = ' . $news)->fetchColumn() === 'stopped'; }

function notifyButton(string $action, array $fields, string $label): void
{
    ?><form method="post" action="<?= e(notifyLink()) ?>"><?php controls($action); foreach ($fields as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?><button class="quiet"><?= e($label) ?></button></form><?php
}

function notifyEditor(PDO $db, array $m): void
{
    $doc = $m['doc'];
    $here = notifyLink(['message' => $m['id']]);
    $draft = $m['kind'] === 'draft';
    $published = notifyPublished($db);
    $groups = ['lesson' => m2L('دروس الأكاديمية', 'Academy lessons'), 'journey' => m2L('الرحلات الإيمانية', 'Faith journeys'), 'article' => m2L('المقالات', 'Articles')];
    $screens = notifyScreens($db);
    $target = notifyTarget($db, $doc['target'], $published, $screens);
    $choices = array_filter(sitePictureChoices($db, ['blocks' => [['type' => 'text', 'image' => $doc['image']]]]));
    ?>
    <p><a href="<?= e(notifyLink()) ?>"><?= e(m2L('كل الإشعارات', 'All notifications')) ?></a></p>
    <section class="panel"><h2><bdi><?= e($m['name'] !== '' ? $m['name'] : notifyTitle($doc)) ?></bdi> <span class="badge"><?= e($draft ? m2L('مسودة', 'Draft') : m2L('قالب', 'Template')) ?></span></h2>
      <?php if ($target === null || !$target['open']): ?><p class="alert warn"><?= e(m2L('ما يفتحه الإشعار لم يعد منشورًا. اختر وجهة أخرى.', 'What the notification opens is no longer published. Choose another.')) ?></p><?php endif; ?>
      <form method="post" class="pub-form" action="<?= e($here) ?>"><?php controls('ntf_save'); ?><input type="hidden" name="message" value="<?= e($m['id']) ?>"><input type="hidden" name="rev" value="<?= $m['revision'] ?>">
        <?php sitePairFields('title', m2L('العنوان', 'Title'), $doc['title'], NOTIFY_TITLE); sitePairFields('body', m2L('النص', 'Text'), $doc['body'], NOTIFY_BODY, true); ?>
        <fieldset class="alone"><legend><?= e(m2L('يصل لمن لغة تطبيقه', 'Goes to those whose app is in')) ?></legend><?php foreach (['ar' => m2L('العربية', 'Arabic'), 'en' => m2L('الإنجليزية', 'English')] as $l => $n): ?><label class="check"><input type="checkbox" name="in_<?= $l ?>" value="1" <?= in_array($l, $doc['locales'], true) ? 'checked' : '' ?>> <?= e($n) ?></label><?php endforeach; ?></fieldset>
        <label class="alone"><?= e(m2L('يفتح', 'Opens')) ?> <select name="target"><?php if ($target === null || !$target['open']): ?><option value="<?= e($doc['target']) ?>" selected><?= e(m2L('غير منشور: ', 'Not published: ') . $doc['target']) ?></option><?php endif; ?>
          <optgroup label="<?= e(m2L('شاشات وأقسام', 'Screens and sections')) ?>"><?php foreach ($screens as $route => $n): ?><option value="screen:<?= e($route) ?>" <?= $doc['target'] === 'screen:' . $route ? 'selected' : '' ?>><?= e($route === '/home' ? m2L('الشاشة الرئيسية', 'Home') : m2L(...$n)) ?></option><?php endforeach; ?></optgroup>
          <?php foreach ($groups as $kind => $g): if ($published[$kind] === []) continue; ?><optgroup label="<?= e($g) ?>"><?php foreach ($published[$kind] as $id => $n): ?><option value="<?= e("$kind:$id") ?>" <?= $doc['target'] === "$kind:$id" ? 'selected' : '' ?>><?= e(m2L($n['ar'], $n['en'])) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select>
          <small><?= e(m2L('المنشور فقط يظهر هنا. النسخ الأقدم من 9 لا تعرف فتح درس أو رحلة أو مقال بعينه، فتفتح الرئيسية أو قسم المقالات.', 'Only what is published is listed. Versions before 9 cannot open one lesson, journey or article; they open Home or the articles section.')) ?></small></label>
        <label><?= e(m2L('الفئة', 'Category')) ?> <select name="category"><?php foreach (NOTIFY_CATEGORIES as $k => $n): ?><option value="<?= e($k) ?>" <?= $doc['category'] === $k ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select> <small><?= e(m2L('من نسخة 9 يستطيع المستخدم إيقاف فئة وحدها.', 'From version 9 the user can turn off one category.')) ?></small></label>
        <label><?= e(m2L('الصورة (اختيارية)', 'Picture (optional)')) ?> <select name="image"><option value=""><?= e(m2L('بلا صورة', 'No picture')) ?></option><?php foreach ($choices as $v => $c): ?><option value="<?= e($v) ?>" <?= $doc['image'] !== null && $v === 'url:' . $doc['image']['sha256'] ? 'selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?></select> <small><?= e(m2L('من مركز الوسائط، حتى 1 ميجا، والأفضل بعرض ضعف الارتفاع. تظهر من نسخة 9.', 'From the media centre, up to 1 MB, best twice as wide as high. Shown from version 9.')) ?></small></label>
        <fieldset class="alone"><legend><?= e(m2L('لمن', 'To')) ?></legend><label class="check"><input type="radio" name="audience" value="dev" <?= $doc['audience'] === 'dev' ? 'checked' : '' ?>> <?= e(m2L('أجهزة الاختبار فقط (نسخة Dev)', 'Test phones only (the Dev version)')) ?></label>
          <label class="check"><input type="radio" name="audience" value="live" <?= $doc['audience'] === 'live' ? 'checked' : '' ?>> <?= e(m2L('كل المستخدمين الذين سمحوا بالإشعارات', 'Everyone who allowed notifications')) ?></label></fieldset>
        <button class="primary"><?= e(m2L('احفظ', 'Save')) ?></button></form></section>
    <?php if ($draft): $mode = field('mode') ?: 'now'; $days = is_array($_POST['days'] ?? null) ? $_POST['days'] : []; ?>
    <section class="panel"><h2><?= e(m2L('متى يخرج', 'When it goes out')) ?></h2><p class="muted"><?= e(m2L('احفظ تعديلاتك أولًا. هذه الخطوة تعرض المعاينة فقط ولا ترسل.', 'Save your changes first. This step only shows the preview; it does not send.')) ?></p>
      <form method="post" class="pub-form" action="<?= e($here) ?>#confirm-action"><?php controls('ntf_preview'); ?><input type="hidden" name="message" value="<?= e($m['id']) ?>">
        <fieldset class="alone"><legend><?= e(m2L('الموعد', 'Time')) ?></legend><?php foreach (['now' => m2L('الآن', 'Now'), 'once' => m2L('في موعد', 'At a time'), 'repeat' => m2L('متكرر بنهاية', 'Repeating, with an end')] as $k => $n): ?><label class="check"><input type="radio" name="mode" value="<?= $k ?>" <?= $mode === $k ? 'checked' : '' ?>> <?= e($n) ?></label><?php endforeach; ?></fieldset>
        <label><?= e(m2L('الموعد أو أول موعد، بتوقيت القاهرة', 'The time, or the first one, Cairo time')) ?> <input type="datetime-local" name="start" value="<?= e(field('start')) ?>" min="<?= e(publicationLocal(time())) ?>"></label>
        <label><?= e(m2L('يتكرر', 'Repeats')) ?> <select name="every"><?php foreach (['day' => m2L('كل يوم', 'Every day'), 'week' => m2L('كل أسبوع', 'Every week'), 'month' => m2L('كل شهر', 'Every month')] as $k => $n): ?><option value="<?= $k ?>" <?= (field('every') ?: 'week') === $k ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></label>
        <fieldset class="alone"><legend><?= e(m2L('أيام الأسبوع (للتكرار الأسبوعي)', 'Days of the week (for a weekly series)')) ?></legend><?php foreach ([6, 7, 1, 2, 3, 4, 5] as $d): ?><label class="check"><input type="checkbox" name="days[]" value="<?= $d ?>" <?= in_array((string) $d, $days, true) ? 'checked' : '' ?>> <?= e(m2L(...PUBLICATION_DAYS[$d % 7])) ?></label><?php endforeach; ?></fieldset>
        <label><?= e(m2L('آخر يوم للتكرار', 'Last day of the series')) ?> <input type="date" name="until" value="<?= e(field('until')) ?>"></label>
        <button class="primary"><?= e(m2L('عاين قبل الإرسال', 'Preview before sending')) ?></button></form></section>
    <section class="panel"><h2><?= e(m2L('احفظه قالبًا', 'Save as a template')) ?></h2><form method="post" class="pub-form" action="<?= e($here) ?>"><?php controls('ntf_template'); ?><input type="hidden" name="message" value="<?= e($m['id']) ?>"><label><?= e(m2L('اسم القالب', 'Template name')) ?> <input name="name" maxlength="60" required></label><button><?= e(m2L('احفظ القالب', 'Save the template')) ?></button></form></section>
    <?php else: ?><section class="panel"><?php notifyButton('ntf_new', ['from' => $m['id']], m2L('أنشئ منه إشعارًا', 'Make a notification from it')); ?></section><?php endif;
}

function notifyPreviewView(array $p): void
{
    $doc = $p['doc'];
    $n = count($p['runs']);
    ?>
    <section class="panel" id="confirm-action" tabindex="-1"><h2><?= e(m2L('راجع قبل الإرسال', 'Review before sending')) ?></h2>
      <?php if ($p['problems'] !== []) siteProblemList($p['problems']); ?>
      <?php foreach ($p['warnings'] as $w): ?><p class="alert warn"><?= e($w) ?></p><?php endforeach; ?>
      <div class="ntf-phones"><?php foreach ($doc['locales'] as $l): ?><figure><figcaption><?= e($l === 'ar' ? m2L('من يستخدم التطبيق بالعربية', 'Those who use the app in Arabic') : m2L('من يستخدم التطبيق بالإنجليزية', 'Those who use the app in English')) ?></figcaption>
        <div class="ntf-phone" lang="<?= $l ?>" dir="<?= $l === 'ar' ? 'rtl' : 'ltr' ?>"><p><small><?= $l === 'ar' ? 'مدار الهدى' : 'Madar Al-Huda' ?></small></p><strong><?= e($doc['title'][$l]) ?></strong><p><?= nl2br(e($doc['body'][$l])) ?></p><?php if ($doc['image'] !== null): ?><img src="<?= e($doc['image']['path']) ?>" alt="" width="<?= $doc['image']['width'] ?>" height="<?= $doc['image']['height'] ?>"><?php endif; ?><p><b><?= $l === 'ar' ? 'افتح' : 'Open' ?></b></p></div></figure><?php endforeach; ?></div>
      <p class="muted"><?= e(m2L('شكل تقريبي. كل هاتف يرسم الإشعار بطريقته وقد يقصّر النص.', 'An approximation. Each phone draws notifications its own way and may shorten the text.')) ?></p>
      <ul class="pub-facts"><li><?= e(m2L('لمن: ', 'To: ') . notifyAudience($doc) . ' · ' . notifyLocales($doc)) ?></li><li><?= e(m2L('الفئة: ', 'Category: ') . m2L(...NOTIFY_CATEGORIES[$doc['category']])) ?></li>
        <?php if ($p['target'] !== null): ?><li><?= e(m2L('يفتح: ', 'Opens: ')) ?><bdi><?= e(m2L($p['target']['name']['ar'], $p['target']['name']['en'])) ?></bdi> — <bdi dir="ltr"><?= e($p['target']['route']) ?></bdi></li>
        <li><?= e(m2L('في النسخ الأقدم من 9 يفتح: ', 'In versions before 9 it opens: ')) ?><bdi dir="ltr"><?= e($p['target']['old']) ?></bdi><?= e(in_array('ar', $doc['locales'], true) ? m2L('، بالنص العربي وبلا صورة', ', with the Arabic text and no picture') : m2L('، ولا يظهر فيها لأن نصه العربي غير مرسل', ', and is not shown there because the Arabic text is not sent')) ?></li><?php endif; ?>
        <li><?= e(m2L('ساعات الهدوء: من نسخة 9 ينتظر الإشعار نهايتها على الهاتف. النسخ الأقدم تعرضه فورًا.', 'Quiet hours: from version 9 the phone holds it until they end. Older versions show it at once.')) ?></li>
        <li><?= e($n === 1 ? ($p['plan']['mode'] === 'now' ? m2L('الموعد: فور تأكيدك', 'Time: as soon as you confirm') : m2L('الموعد: ', 'Time: ') . publicationWhen($p['runs'][0]['at'])) : notifyPlanName($p['plan']) . ' — ' . m2L($n === 2 ? 'موعدان' : ($n <= 10 ? "{$n} مواعيد" : "{$n} موعدًا"), "{$n} times")) ?></li></ul>
      <?php if ($n > 1): ?><details><summary><?= e(m2L('كل المواعيد', 'Every time')) ?></summary><ol><?php foreach ($p['runs'] as $r): ?><li><?= e(publicationWhen($r['at']) . ($r['moved'] ? ' — ' . m2L('بعد ساعة بسبب التوقيت الصيفي', 'an hour later because of summer time') : '')) ?></li><?php endforeach; ?></ol></details><?php endif; ?>
      <?php if ($p['confirmation'] !== null): ?><p class="alert warn"><?= e(m2L('بعد خروج الإشعار لا يمكن سحبه من الهواتف.', 'Once it goes out, it cannot be taken back from phones.')) ?></p>
      <form method="post" class="row" action="<?= e(notifyLink(['message' => $p['message']['id']])) ?>"><?php controls('ntf_send'); ?><input type="hidden" name="message" value="<?= e($p['message']['id']) ?>"><input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
        <?php foreach ($p['when'] as $k => $v): foreach ((array) $v as $x): ?><input type="hidden" name="<?= e($k . (is_array($v) ? '[]' : '')) ?>" value="<?= e((string) $x) ?>"><?php endforeach; endforeach; ?>
        <button class="primary"><?= e($p['plan']['mode'] !== 'now' ? m2L('أكّد الموعد', 'Confirm the time') : ($doc['audience'] === 'live' ? m2L('أرسل لكل المستخدمين الآن', 'Send to everyone now') : m2L('أرسل لأجهزة الاختبار الآن', 'Send to the test phones now'))) ?></button> <a class="button quiet" href="<?= e(notifyLink(['message' => $p['message']['id']])) ?>"><?= e(m2L('ارجع', 'Go back')) ?></a></form>
      <?php elseif ($p['problems'] === []): ?><p class="alert warn"><?= e($p['publication']['reason'] ?? '') ?></p><?php endif; ?></section>
    <?php
}
