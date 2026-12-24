<?php
declare(strict_types=1);

require_once __DIR__ . '/support.php';
require_once __DIR__ . '/publication-admin.php';

/* M6-07: the page «الدعم والبلاغات». It works without scripts. support.php does the work; what a sender sees is drawn by supportPublicView(). */

const SUPPORT_ACTIONS = ['sup_save', 'sup_note', 'sup_draft', 'sup_send', 'sup_link', 'sup_unlink', 'sup_code', 'sup_confirm', 'sup_step', 'sup_finish'];

function supportHandles(string $action): bool { return in_array($action, SUPPORT_ACTIONS, true); }

function supportUrl(array $query = []): string { return './?' . http_build_query(['section' => 'reports'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null && $v !== 0)); }

/** @return array{notice: string, to: array, at?: string} */
function supportAction(PDO $db, array $user, string $action): array
{
    if (!supportEnabled()) throw new InvalidArgumentException(m2L('مركز الدعم غير مفعّل على هذا الخادم.', 'The support centre is not turned on on this server.'));
    supportTables($db);
    $ref = field('ticket'); $rev = integer(field('rev'), 0, 2100000000);
    $to = ['ticket' => $ref];
    switch ($action) {
        case 'sup_save':
            supportSave($db, $user, $ref, $rev, ['status' => field('status'), 'priority' => field('priority'), 'category' => field('category'), 'owner' => field('owner'), 'decision' => field('decision'), 'refuse' => field('refuse')]);
            return ['notice' => m2L('حُفظ.', 'Saved.'), 'to' => $to];
        case 'sup_note':
            supportNote($db, $user, $ref, $rev, field('note'));
            return ['notice' => m2L('حُفظت الملاحظة. لا يراها غير فريق الإدارة.', 'The note was saved. Only the dashboard sees it.'), 'to' => $to, 'at' => 'sup-notes'];
        case 'sup_draft':
            supportDraft($db, $user, $ref, $rev, field('reply'));
            return ['notice' => m2L('حُفظ الرد ولم يُرسل. راجعه كما سيظهر، ثم أرسله.', 'The reply was saved, not sent. Look at it as it will show, then send it.'), 'to' => $to, 'at' => 'sup-sender'];
        case 'sup_send':
            supportSend($db, $user, $ref, $rev, field('seen'), field('wait') === '1');
            return ['notice' => m2L('أصبح الرد ظاهرًا لصاحب البلاغ عندما يفتح صفحة المتابعة.', 'The sender now sees the reply when they open the follow-up page.'), 'to' => $to, 'at' => 'sup-sender'];
        case 'sup_link':
            supportLink($db, $user, $ref, $rev, integer(field('issue') === '' ? '0' : field('issue'), 0, PHP_INT_MAX), field('title'));
            return ['notice' => m2L('رُبط البلاغ بالمشكلة. نصه وصورته كما هما.', 'The report was linked to the problem. Its text and picture are unchanged.'), 'to' => $to, 'at' => 'sup-issue'];
        case 'sup_unlink':
            supportUnlink($db, $user, $ref, $rev);
            return ['notice' => m2L('فُك الربط. يُحسب البلاغ وحده من جديد.', 'Unlinked. The report counts on its own again.'), 'to' => $to, 'at' => 'sup-issue'];
        case 'sup_code':
            $sent = privacySendCode($db, $user, $ref, $rev, field('email'));
            if (!$sent) throw new InvalidArgumentException(m2L('لم يقبل الخادم إرسال البريد. لم يُحسب ضمن المرات الثلاث.', 'The server did not take the e-mail. It does not count as one of the three.'));
            return ['notice' => m2L('سلّم الخادم الرسالة للبريد. لا نعرف إن كانت قد وصلت.', 'The server handed the message over. We cannot know whether it arrived.'), 'to' => $to, 'at' => 'sup-privacy'];
        case 'sup_confirm':
            privacyConfirm($db, $user, $ref, $rev, field('why'));
            return ['notice' => m2L('سُجل إثبات الملكية وسببه.', 'Ownership was recorded, with how it was confirmed.'), 'to' => $to, 'at' => 'sup-privacy'];
        case 'sup_step':
            $row = privacyStep($db, $user, $ref, $rev, field('step'), field('state'), field('note'), field('email'));
            return ['notice' => $row['state'] === 'failed' ? m2L('سُجلت الخطوة كفاشلة، ويمكن إعادتها.', 'The step was recorded as failed; it can be tried again.') : m2L('سُجلت الخطوة.', 'The step was recorded.'), 'to' => $to, 'at' => 'sup-privacy'];
        case 'sup_finish':
            privacyFinish($db, $user, $ref, $rev);
            return ['notice' => m2L('انتهى الطلب. مُسحت بيانات صاحبه من هنا وبقي الإثبات.', 'The request is finished. The person’s details were wiped from here and the proof stays.'), 'to' => $to, 'at' => 'sup-privacy'];
    }
    throw new InvalidArgumentException(m2L('الإجراء غير متاح.', 'This action is not available.'));
}

function supportSelect(string $name, array $options, string $chosen, ?string $none = null): string
{
    $html = '<select name="' . e($name) . '">' . ($none === null ? '' : '<option value="">' . e($none) . '</option>');
    foreach ($options as $value => $label) $html .= '<option value="' . e((string) $value) . '"' . ((string) $value === $chosen ? ' selected' : '') . '>' . e(is_array($label) ? m2L(...$label) : $label) . '</option>';
    return $html . '</select>';
}

function supportFields(array $t, string $action): void
{
    controls($action);
    ?><input type="hidden" name="ticket" value="<?= e($t['ref']) ?>"><input type="hidden" name="rev" value="<?= e((string) $t['revision']) ?>"><?php
}

function supportTone(string $status): string { return match ($status) { 'new', 'waiting' => ' warn', 'solved' => ' published', default => ' muted' }; }

function supportAdminView(PDO $db, array $user): void
{
    supportTables($db);
    if (is_string($_GET['ticket'] ?? null) && $_GET['ticket'] !== '') {
        try { $ticket = supportTicket($db, $_GET['ticket']); } catch (InvalidArgumentException $gone) { $ticket = null; }
        if ($ticket !== null) { supportTicketView($db, $ticket); return; }
        ?><p class="alert" role="alert"><?= e($gone->getMessage() . ' ' . m2L('ربما حُذف، أو حُذف مع بيانات صاحبه.', 'It may have been deleted, or deleted with its sender’s data.')) ?></p><?php
    }
    $tab = in_array($_GET['tab'] ?? '', ['numbers', 'privacy', 'settings'], true) ? $_GET['tab'] : '';
    $open = static fn (int $private): int => (int) $db->query("SELECT COUNT(*) FROM support_tickets WHERE private = $private AND status IN ('new','checking','waiting')")->fetchColumn();
    ?><nav class="pub-buttons" aria-label="<?= e(m2L('أقسام الدعم', 'Support pages')) ?>"><?php foreach (['' => m2L('البلاغات والاقتراحات', 'Reports and suggestions') . ' (' . $open(0) . ')', 'privacy' => m2L('طلبات الخصوصية والحذف', 'Privacy and deletion requests') . ' (' . $open(1) . ')', 'numbers' => m2L('الأكثر تكرارًا', 'Most frequent'), 'settings' => m2L('البريد ومدد الحفظ', 'E-mail and how long it is kept')] as $key => $name): ?>
      <a class="button <?= $key === $tab ? 'primary' : 'quiet' ?>" href="<?= e(supportUrl(['tab' => $key])) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= e($name) ?></a><?php endforeach; ?></nav><?php
    match ($tab) { 'numbers' => supportNumbersView($db), 'settings' => supportSettingsView($db), default => supportListView($db, $tab === 'privacy') };
}

function supportListView(PDO $db, bool $private): void
{
    $get = static fn (string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
    $f = ['private' => $private, 'status' => $get('status') === '' ? 'open' : $get('status')];
    foreach (['kind', 'priority', 'category', 'find', 'issue', 'days'] as $k) $f[$k] = $get($k);
    $rows = supportList($db, $f, 101);
    ?><section class="panel"><h2><?= e($private ? m2L('طلبات الخصوصية والحذف', 'Privacy and deletion requests') : m2L('البلاغات والاقتراحات', 'Reports and suggestions')) ?></h2>
      <?php if ($private): ?><p><?= e(m2L('طلبات من صفحة الخصوصية، من غير التطبيق. من عنده التطبيق يحذف حسابه بنفسه من الإعدادات، ولا يظهر هنا.', 'Requests from the privacy page, without the app. People with the app delete their account themselves in Settings and do not show here.')) ?></p><?php endif; ?>
      <form method="get" class="pub-form" action="./"><input type="hidden" name="section" value="reports"><?php if ($private): ?><input type="hidden" name="tab" value="privacy"><?php endif; ?><?php if ((int) $f['issue'] > 0): ?><input type="hidden" name="issue" value="<?= e($f['issue']) ?>"><?php endif; ?>
        <label class="alone"><?= e(m2L('ابحث برقم أو كلمة أو وسيلة تواصل', 'Search by number, word or contact')) ?> <input type="search" name="find" value="<?= e($f['find']) ?>" maxlength="100"></label>
        <label><?= e(m2L('الحالة', 'State')) ?> <?= supportSelect('status', ['open' => m2L('كل المفتوح', 'All open'), 'all' => m2L('الكل', 'All')] + SUPPORT_STATUS, $f['status']) ?></label>
        <?php if (!$private): ?><label><?= e(m2L('النوع', 'Kind')) ?> <?= supportSelect('kind', ['problem' => ['مشكلة', 'Problem'], 'suggestion' => ['اقتراح', 'Suggestion']], $f['kind'], m2L('الكل', 'All')) ?></label>
        <label><?= e(m2L('الفئة', 'Category')) ?> <?= supportSelect('category', ['none' => m2L('بلا فئة', 'No category')] + SUPPORT_CATEGORY, $f['category'], m2L('الكل', 'All')) ?></label><?php endif; ?>
        <label><?= e(m2L('الأولوية', 'Priority')) ?> <?= supportSelect('priority', SUPPORT_PRIORITY, $f['priority'], m2L('الكل', 'All')) ?></label>
        <button class="primary"><?= e(m2L('اعرض', 'Show')) ?></button></form>
      <?php if ($rows === []): ?><p class="muted"><?= e(m2L('لا شيء هنا بهذا الاختيار.', 'Nothing here with this choice.')) ?></p><?php endif; ?>
      <ul class="pub-list"><?php foreach (array_slice($rows, 0, 100) as $t): $message = $t['private'] ? trim((string) preg_replace('/^\[[^\]]*\]/', '', $t['message'])) : $t['message']; ?><li><div>
        <p><a href="<?= e(supportUrl(['ticket' => $t['ref']])) ?>"><strong><bdi dir="ltr"><?= e(supportRef($t['ref'])) ?></bdi></strong></a> <span class="badge<?= supportTone($t['status']) ?>"><?= e(m2L(...SUPPORT_STATUS[$t['status']])) ?></span><?php if (in_array($t['priority'], ['urgent', 'high'], true)): ?> <span class="badge danger"><?= e(m2L(...SUPPORT_PRIORITY[$t['priority']])) ?></span><?php endif; ?> <span class="badge muted"><?= e($t['private'] ? m2L(...PRIVACY_KINDS[privacyCase($db, (int) $t['report'])['kind']]) : ($t['kind'] === 'problem' ? m2L('مشكلة', 'Problem') : m2L('اقتراح', 'Suggestion'))) ?></span></p>
        <p class="report-text"><bdi><?= e($message === '' ? m2L('مُسح النص', 'The text was wiped') : mb_strimwidth($message, 0, 180, '…')) ?></bdi></p>
        <p class="muted"><?= e(publicationWhen((int) $t['at'])) ?><?php if ($t['category'] !== ''): ?> · <?= e(m2L(...SUPPORT_CATEGORY[$t['category']])) ?><?php endif; if ($t['issue_title'] !== null): ?> · <?= e(m2L('ضمن مشكلة: ', 'Under: ')) ?><bdi><?= e($t['issue_title']) ?></bdi><?php endif; if ($t['has_image']): ?> · <?= e(m2L('معه صورة', 'With a picture')) ?><?php endif; ?></p></div>
        <div class="pub-buttons"><a class="button quiet" href="<?= e(supportUrl(['ticket' => $t['ref']])) ?>"><?= e(m2L('افتح', 'Open')) ?></a></div></li><?php endforeach; ?></ul>
      <?php if (count($rows) > 100): ?><p class="muted"><?= e(m2L('هذه أول 100. ضيّق البحث لترى غيرها.', 'These are the first 100. Narrow the search to see others.')) ?></p><?php endif; ?></section><?php
}

/** What the sender sees, drawn from supportPublic() and nothing else. */
function supportPublicView(array $public): void
{
    ?><div class="sup-sender"><p><strong><bdi dir="ltr"><?= e(supportRef($public['ref'])) ?></bdi></strong> <span class="badge<?= supportTone($public['status']) ?>"><?= e(m2L(...SUPPORT_STATUS[$public['status']])) ?></span></p>
      <ol><?php foreach ($public['lines'] as $line): ?><li><small><?= e(publicationWhen($line['at'])) ?></small><br><?php
        echo match ($line['kind']) {
            'opened' => e(m2L('وصلنا طلبك.', 'We received your message.')),
            'finished' => e(m2L('انتهى طلب الخصوصية. قد تبقى نسخة احتياطية قديمة حتى تُستبدل.', 'Your privacy request is finished. An older backup copy may remain until it is replaced.')),
            'status' => e(m2L('الحالة: ', 'State: ') . m2L(...SUPPORT_STATUS[$line['status']])),
            'reply' => '<strong>' . e(m2L('رد مدار الهدى', 'Reply from Madar Al-Huda')) . '</strong><br><bdi>' . nl2br(e($line['text'])) . '</bdi>',
            'answer' => '<strong>' . e(m2L('ردّك', 'Your answer')) . '</strong><br><bdi>' . nl2br(e($line['text'])) . '</bdi>',
        }; ?></li><?php endforeach; ?></ol></div><?php
}

function supportTicketView(PDO $db, array $t): void
{
    $private = (int) $t['private'] === 1;
    $events = supportEvents($db, (int) $t['report']);
    $finished = $private && privacyCase($db, (int) $t['report'])['finished_at'] !== null;
    $url = supportUrl(['ticket' => $t['ref']]);
    ?><p><a href="<?= e(supportUrl(['tab' => $private ? 'privacy' : ''])) ?>"><?= e(m2L('كل الطلبات', 'All of them')) ?></a></p>
    <section class="panel"><h2><bdi dir="ltr"><?= e(supportRef($t['ref'])) ?></bdi> <span class="badge<?= supportTone($t['status']) ?>"><?= e(m2L(...SUPPORT_STATUS[$t['status']])) ?></span></h2>
      <p class="muted"><?= e(publicationWhen((int) $t['at'])) ?><?php if ($t['app'] !== ''): ?> · <bdi dir="ltr"><?= e($t['app']) ?></bdi><?php endif; if ((int) $t['reopened'] > 0): ?> · <?= e(m2L('أُعيد فتحه: ', 'Opened again: ') . $t['reopened']) ?><?php endif; ?></p>
      <p class="report-text"><bdi><?= $t['message'] === '' ? e(m2L('مُسح النص.', 'The text was wiped.')) : nl2br(e($t['message'])) ?></bdi></p>
      <?php if ($t['has_image']): ?><p><a href="./?report_image=<?= e((string) $t['report']) ?>" target="_blank" rel="noopener"><img src="./?report_image=<?= e((string) $t['report']) ?>" alt="<?= e(m2L('الصورة المرفقة', 'The attached picture')) ?>" width="180" loading="lazy"><br><?= e(m2L('افتح الصورة بحجمها', 'Open the picture full size')) ?></a></p><?php endif; ?>
      <?php if ($t['contact'] !== ''): ?><p><?= e(m2L('للتواصل: ', 'Contact: ')) ?><bdi><?= e($t['contact']) ?></bdi></p><?php endif; ?>
      <?php if (!$finished): ?><form method="post" class="pub-form" action="<?= e($url) ?>"><?php supportFields($t, 'sup_save'); ?>
        <label><?= e(m2L('الحالة', 'State')) ?> <?= supportSelect('status', SUPPORT_STATUS, $t['status']) ?></label>
        <label><?= e(m2L('الأولوية', 'Priority')) ?> <?= supportSelect('priority', SUPPORT_PRIORITY, $t['priority']) ?></label>
        <?php if (!$private): ?><label><?= e(m2L('الفئة', 'Category')) ?> <?= supportSelect('category', SUPPORT_CATEGORY, $t['category'], m2L('بلا فئة', 'No category')) ?></label><?php endif; ?>
        <label><?= e(m2L('المسؤول', 'Who has it')) ?> <?= supportSelect('owner', array_column($db->query("SELECT id, username FROM users WHERE disabled = 0 AND role = 'owner' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), 'username', 'id'), (string) $t['owner'], m2L('لا أحد', 'Nobody')) ?></label>
        <?php if (!$private): ?><label class="alone"><?= e(m2L('ما الذي تقرر؟ (عند الحل أو القفل)', 'What was decided? (when solved or closed)')) ?> <?= supportSelect('decision', SUPPORT_DECISION, $t['decision'], m2L('لم يُقرر', 'Not decided')) ?></label>
        <?php else: ?><label class="check alone"><input type="checkbox" name="refuse" value="1"> <?= e(m2L('أقفله من غير تنفيذ (مثلًا لم تثبت الملكية)', 'Close it without carrying it out (for example, ownership was not confirmed)')) ?></label><?php endif; ?>
        <button class="primary"><?= e(m2L('احفظ', 'Save')) ?></button></form><?php endif; ?>
      <?php if (!$private): ?><form method="post" action="<?= e(supportUrl()) ?>"><?php controls('report_delete'); ?><input type="hidden" name="report" value="<?= e((string) $t['report']) ?>"><button class="quiet danger"><?= e(m2L('احذف البلاغ نهائيًا', 'Delete the report for good')) ?></button></form><?php endif; ?></section>
    <?php if ($private) privacyView($db, $t, $url); else supportIssueView($db, $t, $url); ?>
    <section class="panel" id="sup-sender"><h2><?= e(m2L('ما يراه صاحب البلاغ', 'What the sender sees')) ?></h2>
      <?php if ($t['code'] === ''): ?><p class="alert warn"><?= e(m2L('وصل هذا البلاغ قبل أرقام المتابعة، أو من نسخة تطبيق لا تعرضها. صاحبه لا يرى شيئًا من هنا.', 'This report came before follow-up numbers. Its sender sees nothing from here.')) ?></p>
      <?php else: supportPublicView(supportPublic($db, $t, $t['draft'])); ?>
        <p class="muted"><?= e(m2L('يرى هذا فقط، برقمه ورمزه السري.', 'They see only this, with their number and secret code.') . ($private ? '' : ' ' . m2L('نسخ التطبيق الأقدم من 9 لا تعرض الرقم، فمن أرسل منها لن يصله الرد هنا.', 'App versions before 9 do not show the number, so people who wrote from them do not get the reply here.'))) ?></p>
        <?php if (!$finished): if ($t['draft'] !== ''): ?><p class="alert warn"><?= e(m2L('آخر رد في الأعلى مسودة لم تُرسل.', 'The last reply above is a draft; it has not been sent.')) ?></p>
          <form method="post" action="<?= e($url) ?>"><?php supportFields($t, 'sup_send'); ?><input type="hidden" name="seen" value="<?= e(hash('sha256', $t['draft'])) ?>"><label class="check"><input type="checkbox" name="wait" value="1"> <?= e(m2L('أنتظر منه إجابة (يمكنه الكتابة مرة)', 'I need an answer (they can write once)')) ?></label><button class="primary"><?= e(m2L('أرسل الرد كما في المعاينة', 'Send the reply as previewed')) ?></button></form><?php endif; ?>
        <form method="post" class="site-edit" action="<?= e($url) ?>#sup-sender"><?php supportFields($t, 'sup_draft'); ?><label><?= e(m2L('الرد', 'Reply')) ?> <textarea name="reply" rows="4" maxlength="<?= SUPPORT_TEXT ?>"><?= e($t['draft']) ?></textarea></label><button class="quiet"><?= e(m2L('احفظ وعاين', 'Save and preview')) ?></button></form><?php endif; endif; ?></section>
    <section class="panel" id="sup-notes"><h2><?= e(m2L('السجل والملاحظات الداخلية', 'Record and internal notes')) ?></h2>
      <?php if (!$finished): ?><form method="post" class="site-edit" action="<?= e($url) ?>"><?php supportFields($t, 'sup_note'); ?><label><?= e(m2L('ملاحظة لا يراها صاحب البلاغ', 'A note the sender does not see')) ?> <textarea name="note" rows="3" maxlength="<?= SUPPORT_TEXT ?>" required></textarea></label><button class="quiet"><?= e(m2L('أضف الملاحظة', 'Add the note')) ?></button></form><?php endif; ?>
      <ul class="pub-list"><?php foreach (array_reverse($events) as $x): ?><li><div><p><?= supportEventText($x) ?></p><p class="muted"><?= e(publicationWhen((int) $x['at'])) ?> · <bdi><?= e($x['actor'] !== '' ? $x['actor'] : ($x['kind'] === 'expired' ? m2L('تلقائي', 'Automatic') : m2L('صاحب الطلب', 'The sender'))) ?></bdi></p></div></li><?php endforeach; ?></ul></section><?php
}

function supportEventText(array $x): string
{
    $name = static fn (array $list): string => $x['detail'] === '' ? m2L('بلا', 'none') : (isset($list[$x['detail']]) ? m2L(...$list[$x['detail']]) : $x['detail']);
    $line = match ($x['kind']) {
        'opened' => m2L('وصل', 'Received'), 'status' => m2L('الحالة: ', 'State: ') . $name(SUPPORT_STATUS), 'priority' => m2L('الأولوية: ', 'Priority: ') . $name(SUPPORT_PRIORITY),
        'category' => m2L('الفئة: ', 'Category: ') . $name(SUPPORT_CATEGORY), 'decision' => m2L('القرار: ', 'Decision: ') . $name(SUPPORT_DECISION), 'owner' => m2L('المسؤول: ', 'Who has it: ') . $name([]),
        'linked' => m2L('رُبط بمشكلة: ', 'Linked to: ') . $x['detail'], 'unlinked' => m2L('فُك من مشكلة: ', 'Unlinked from: ') . $x['detail'],
        'note' => m2L('ملاحظة داخلية: ', 'Internal note: ') . $x['detail'], 'reply' => m2L('رد أُرسل: ', 'Reply sent: ') . $x['detail'], 'answer' => m2L('كتب صاحب البلاغ: ', 'The sender wrote: ') . $x['detail'],
        'code_sent' => m2L('سُلّم رمز التأكيد للبريد', 'Confirmation code handed to the mail server'), 'code_failed' => m2L('لم يُرسل رمز التأكيد', 'Confirmation code not sent'),
        'verified' => m2L('ثبتت الملكية', 'Ownership confirmed') . ($x['detail'] === 'code' ? m2L(' بالرمز', ' with the code') : ($x['detail'] === '' ? '' : ': ' . $x['detail'])),
        'step' => (static function () use ($x): string { [$s, $state] = explode(':', $x['detail']) + ['', '']; return m2L(...PRIVACY_STEPS[$s] ?? ['', '']) . ': ' . privacyStateName($state); })(),
        'finished' => m2L('انتهى الطلب', 'The request was finished'), 'expired' => $x['detail'] === 'private' ? m2L('حُذفت الصورة ووسيلة التواصل لانتهاء مدتهما', 'Picture and contact deleted: past their time') : m2L('حُذف النص لانتهاء مدته', 'Text deleted: past its time'),
        default => $x['kind'],
    };
    return '<bdi>' . nl2br(e($line)) . '</bdi>';
}

function supportIssueView(PDO $db, array $t, string $url): void
{
    $issues = array_values(array_filter(supportIssues($db, $t['kind']), static fn (array $i): bool => (int) $i['id'] !== (int) $t['issue']));
    ?><section class="panel" id="sup-issue"><h2><?= e(m2L('المشكلة', 'The problem')) ?></h2>
      <p class="muted"><?= e(m2L('البلاغ رسالة وصلت. المشكلة ما تتحدث عنه، وقد تصل عنها عشر رسائل. اربط الرسائل التي تتحدث عن الشيء نفسه لتُحسب مشكلة واحدة. كل بلاغ يبقى كما هو.', 'A report is a message that arrived. The problem is what it is about, and ten messages may be about one. Link those about the same thing to count one problem. Every report stays as it is.')) ?></p>
      <?php if ($t['issue'] !== null): ?><p><strong><bdi><?= e($t['issue_title']) ?></bdi></strong> · <a href="<?= e(supportUrl(['issue' => $t['issue'], 'status' => 'all'])) ?>"><?= e(m2L('كل بلاغاتها', 'All its reports')) ?></a></p>
        <form method="post" action="<?= e($url) ?>"><?php supportFields($t, 'sup_unlink'); ?><button class="quiet"><?= e(m2L('فك الربط', 'Unlink')) ?></button></form>
      <?php else: if ($issues !== []): ?><form method="post" class="pub-form" action="<?= e($url) ?>"><?php supportFields($t, 'sup_link'); ?><label class="alone"><?= e(m2L('ضمّه إلى مشكلة موجودة', 'Put it under an existing problem')) ?> <?= supportSelect('issue', array_column(array_map(static fn (array $i): array => ['id' => $i['id'], 'name' => $i['title'] . ' (' . $i['reports'] . ')'], $issues), 'name', 'id'), '') ?></label><button class="quiet"><?= e(m2L('اربط', 'Link')) ?></button></form><?php endif; ?>
        <form method="post" class="pub-form" action="<?= e($url) ?>"><?php supportFields($t, 'sup_link'); ?><label class="alone"><?= e(m2L('أو سمِّ مشكلة جديدة (من غير اسم أو بيانات صاحب البلاغ)', 'Or name a new problem (without the sender’s name or details)')) ?> <input name="title" maxlength="120" required></label><button class="quiet"><?= e(m2L('أنشئها واربطه بها', 'Make it and link')) ?></button></form><?php endif; ?></section><?php
}

function privacyStateName(string $state): string
{
    return m2L(...['todo' => ['لم تتم', 'Not done'], 'done' => ['تمت', 'Done'], 'failed' => ['فشلت', 'Failed'], 'none' => ['لا يوجد ما يُحذف', 'Nothing to delete'], 'later' => ['باقٍ حتى تُستبدل النسخ', 'Remains until the copies are replaced']][$state] ?? [$state, $state]);
}

function privacyView(PDO $db, array $t, string $url): void
{
    $case = privacyCase($db, (int) $t['report']);
    $over = $case['finished_at'] !== null;
    ?><section class="panel" id="sup-privacy"><h2><?= e(m2L(...PRIVACY_KINDS[$case['kind']])) ?></h2>
      <?php if ($over): $proof = json_decode($case['proof'], true); ?><p><?= e(m2L('انتهى: ', 'Finished: ') . publicationWhen((int) $case['finished_at'])) ?></p>
        <h3><?= e(m2L('الإثبات، من غير بيانات شخصية', 'Proof, without personal data')) ?></h3><pre dir="ltr" class="sup-proof"><?= e(json_encode($proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></section><?php return; endif; ?>
      <?php if ($case['kind'] !== 'privacy inquiry'): ?>
        <h3><?= e(m2L('1. من صاحب الحساب؟', '1. Who owns the account?')) ?></h3>
        <?php if ($case['verified_at'] !== null): ?><p><span class="badge published"><?= e(m2L('ثبتت', 'Confirmed')) ?></span> <?= e(publicationWhen((int) $case['verified_at'])) ?></p>
        <?php else: ?><p><?= e(m2L('أرسل رمزًا إلى بريد الحساب نفسه. من يكتبه في صفحة المتابعة هو صاحب البريد. الصفحة لا تقول للزائر إن كان هناك حساب.', 'Send a code to the account’s own e-mail. Whoever enters it on the follow-up page owns that address. The page does not tell the visitor whether there is an account.')) ?></p>
          <?php if ((int) $case['codes'] < PRIVACY_CODES): ?><form method="post" class="pub-form" action="<?= e($url) ?>"><?php supportFields($t, 'sup_code'); ?><label class="alone"><?= e(m2L('بريد الحساب', 'The account’s e-mail')) ?> <input type="email" name="email" dir="ltr" required value="<?= e(filter_var($t['contact'], FILTER_VALIDATE_EMAIL) ?: '') ?>"></label><button class="primary"><?= e(m2L('أرسل الرمز', 'Send the code')) ?> (<?= PRIVACY_CODES - (int) $case['codes'] ?>)</button></form><?php endif; ?>
          <details><summary><?= e(m2L('تأكدت بطريقة أخرى', 'I confirmed it another way')) ?></summary><form method="post" class="pub-form" action="<?= e($url) ?>"><?php supportFields($t, 'sup_confirm'); ?><label class="alone"><?= e(m2L('كيف؟ (من غير بيانات شخصية)', 'How? (without personal details)')) ?> <input name="why" maxlength="200" minlength="5" required></label><button class="quiet"><?= e(m2L('سجّل الإثبات', 'Record it')) ?></button></form></details><?php endif; ?>
        <h3><?= e(m2L('2. الحذف', '2. Deletion')) ?></h3>
        <?php foreach ($case['list'] as $step => $s): ?><div class="sup-step"><p><strong><?= e(m2L(...PRIVACY_STEPS[$step])) ?></strong> <span class="badge<?= match ($s['state']) { 'done' => ' published', 'failed' => ' danger', 'none' => ' muted', default => ' warn' } ?>"><?= e(privacyStateName($s['state'])) ?></span><?php if ($s['count'] !== null): ?> <?= e(m2L('العدد: ', 'Count: ') . $s['count']) ?><?php endif; ?></p>
          <p class="muted"><?= e(match ($step) {
              'account' => m2L('تحذفه أنت في Firebase، من صفحة Users تحت Authentication. انسخ User UID قبل الحذف لأنك تحتاجه في الخطوة التالية، ولا تكتبه هنا. لو كان له حساب قديم في Supabase بنفس البريد فاحذفه أيضًا. لوحة التحكم لا تدخل Firebase ولا Supabase.', 'You delete it in Firebase → Authentication → Users. Copy the User UID first: the next step needs it, and it is not written here. If the same address still has an old account in Supabase, delete that too. The dashboard reaches neither.'),
              'progress' => m2L('لا يُحذف مع الحساب من تلقاء نفسه. بعد ساعة من حذف الحساب (حتى ينتهي أي دخول مفتوح) احذف من Firestore المستند الذي اسمه User UID داخل users، ومعه كل ما تحته، من غير أن تقرأ محتواه.', 'It does not go with the account by itself. An hour after deleting the account, when any open sign-in has ended, delete the document named after the User UID under users in Firestore, with everything below it, without reading what is in it.'),
              'reports' => m2L('تحذفها لوحة التحكم الآن: كل بلاغ أُرسل بهذا البريد، مع صورته وسجله. لا يمكن التراجع.', 'The dashboard deletes them now: every report sent with this address, with its picture and record. This cannot be undone.'),
              'backups' => m2L('النسخ المأخوذة قبل اليوم ما زالت تحمل ما حُذف. تُمسح وحدها بعد 90 يومًا، وتُسجل هنا كباقية:', 'Copies made before today still hold what was deleted. They are removed by themselves after 90 days, and are recorded here as remaining:'),
          }) ?></p>
          <?php if ($s['note'] !== ''): ?><p class="alert warn"><bdi><?= e($s['note']) ?></bdi></p><?php endif; ?>
          <?php if ($step === 'backups'): ?><ul><?php foreach (privacyBackups($db) as $b): ?><li><?= e(m2L(...$b['names'])) ?>: <?= $b['count'] ?><?php if ($b['oldest'] !== null): ?> · <?= e(m2L('أقدمها ', 'oldest ') . publicationWhen((int) $b['oldest'])) ?><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?>
          <?php if ($case['verified_at'] !== null && in_array($s['state'], ['todo', 'failed'], true)): ?>
            <form method="post" class="pub-form" action="<?= e($url) ?>"><?php supportFields($t, 'sup_step'); ?><input type="hidden" name="step" value="<?= e($step) ?>">
              <?php if ($step === 'reports'): $mail = filter_var($t['contact'], FILTER_VALIDATE_EMAIL) ?: ''; ?><label class="alone"><?= e(m2L('البريد', 'E-mail')) ?> <input type="email" name="email" dir="ltr" value="<?= e($mail) ?>"></label><?php if ($mail !== ''): ?><p class="muted alone"><?= e(m2L('بلاغات أخرى بهذا البريد: ', 'Other reports with this address: ') . count(privacyReports($db, $mail, (int) $t['report']))) ?></p><?php endif; endif; ?>
              <?php if (in_array($step, ['account', 'progress'], true)): ?><label class="alone"><?= e(m2L('ملاحظة أو سبب الفشل', 'A note, or why it failed')) ?> <input name="note" maxlength="200"></label><?php endif; ?>
              <div class="pub-buttons alone"><button class="<?= $step === 'reports' ? 'quiet danger' : 'primary' ?>" name="state" value="done"><?= e(match ($step) { 'reports' => m2L('احذف بلاغاته', 'Delete their reports'), 'backups' => m2L('سجّل أنها باقية', 'Record that they remain'), default => m2L('حذفته وتأكدت', 'I deleted it and checked') }) ?></button>
                <?php if ($step !== 'backups'): ?><button class="quiet" name="state" value="none"><?= e(m2L('لا يوجد', 'There is none')) ?></button><?php endif; if (in_array($step, ['account', 'progress'], true)): ?><button class="quiet" name="state" value="failed"><?= e(m2L('فشل', 'It failed')) ?></button><?php endif; ?></div></form><?php endif; ?></div><?php endforeach; endif; ?>
      <form method="post" action="<?= e($url) ?>"><?php supportFields($t, 'sup_finish'); ?><p><?= e(m2L('عند الإنهاء تُمسح رسالة صاحب الطلب وبريده من هنا، ويبقى الرقم والمواعيد والأعداد.', 'Finishing wipes the person’s message and address from here; the number, times and counts stay.')) ?></p><button class="primary"><?= e(m2L('أنهِ الطلب', 'Finish the request')) ?></button></form></section><?php
}

function supportNumbersView(PDO $db): void
{
    $days = in_array($_GET['days'] ?? '', ['30', '90', '365'], true) ? $_GET['days'] : '';
    $category = isset(SUPPORT_CATEGORY[$_GET['category'] ?? '']) ? $_GET['category'] : '';
    $status = isset(SUPPORT_STATUS[$_GET['status'] ?? '']) || ($_GET['status'] ?? '') === 'open' ? $_GET['status'] : '';
    $n = supportNumbers($db, ['days' => $days, 'category' => $category, 'status' => $status]);
    $kinds = ['problem' => ['مشكلة', 'Problem'], 'suggestion' => ['اقتراح', 'Suggestion']];
    $table = static function (string $title, array $rows, array $names) : void {
        ?><h3><?= e($title) ?></h3><div class="site-table"><table><thead><tr><th scope="col"><?= e($title) ?></th><th scope="col"><?= e(m2L('بلاغات', 'Reports')) ?></th><th scope="col"><?= e(m2L('مشكلات فريدة', 'Unique problems')) ?></th></tr></thead><tbody><?php foreach ($rows as $r): ?><tr><th scope="row"><?= e(isset($names[$r['name']]) ? m2L(...$names[$r['name']]) : m2L('بلا فئة', 'No category')) ?></th><td><?= (int) $r['reports'] ?></td><td><?= (int) $r['problems'] ?></td></tr><?php endforeach; ?></tbody></table></div><?php
    };
    ?><section class="panel"><h2><?= e(m2L('الأكثر تكرارًا', 'Most frequent')) ?></h2>
      <form method="get" class="pub-form" action="./"><input type="hidden" name="section" value="reports"><input type="hidden" name="tab" value="numbers">
        <label><?= e(m2L('الفترة', 'Period')) ?> <?= supportSelect('days', ['30' => ['آخر 30 يومًا', 'Last 30 days'], '90' => ['آخر 90 يومًا', 'Last 90 days'], '365' => ['آخر سنة', 'Last year']], $days, m2L('كل الوقت', 'All time')) ?></label>
        <label><?= e(m2L('الفئة', 'Category')) ?> <?= supportSelect('category', SUPPORT_CATEGORY, $category, m2L('الكل', 'All')) ?></label>
        <label><?= e(m2L('الحالة', 'State')) ?> <?= supportSelect('status', ['open' => m2L('كل المفتوح', 'All open')] + SUPPORT_STATUS, $status, m2L('الكل', 'All')) ?></label><button class="primary"><?= e(m2L('اعرض', 'Show')) ?></button></form>
      <p><strong><?= (int) $n['total']['reports'] ?></strong> <?= e(m2L('بلاغًا واقتراحًا عن', 'reports and suggestions about')) ?> <strong><?= (int) $n['total']['problems'] ?></strong> <?= e(m2L('موضوعًا.', 'subjects.')) ?></p>
      <p class="muted"><?= e(m2L('إذا وصلت خمس رسائل عن عطل واحد وربطتها، فهي خمسة بلاغات ومشكلة واحدة. البلاغ غير المربوط يُحسب مشكلة وحده. الأرقام من الرسائل التي وصلت فقط: لا نقيس استخدام التطبيق، ولا تدخل طلبات الخصوصية.', 'If five messages came about one fault and you linked them, that is five reports and one problem. A report that is not linked counts as a problem of its own. The numbers are from messages received only: we do not measure use of the app, and privacy requests are not in them.')) ?></p>
      <?php foreach ($kinds as $kind => $name): $top = array_filter($n['top'], static fn (array $r): bool => $r['kind'] === $kind); ?><h3><?= e($kind === 'problem' ? m2L('أكثر المشكلات', 'Most reported problems') : m2L('أكثر ما طُلب', 'Most requested')) ?></h3>
        <?php if ($top === []): ?><p class="muted"><?= e(m2L('لا شيء مربوط بعد.', 'Nothing is linked yet.')) ?></p><?php else: ?><ol><?php foreach ($top as $r): ?><li><a href="<?= e(supportUrl(['issue' => $r['id'], 'status' => 'all'])) ?>"><bdi><?= e($r['title']) ?></bdi></a>: <?= (int) $r['reports'] ?> <?= e(m2L('بلاغات، مفتوح منها ', 'reports, open: ')) ?><?= (int) $r['open'] ?></li><?php endforeach; ?></ol><?php endif; endforeach;
      if ((int) $n['total']['reports'] > 0) { $table(m2L('النوع', 'Kind'), $n['kind'], $kinds); $table(m2L('الفئة', 'Category'), $n['category'], SUPPORT_CATEGORY); $table(m2L('الحالة', 'State'), $n['status'], SUPPORT_STATUS); } ?></section><?php
}

function supportSettingsView(PDO $db): void
{
    $due = supportExpired($db); $on = supportRetentionOn($db);
    ?><section class="panel"><h2><?= e(m2L('إرسال البلاغات بالبريد', 'Reports by e-mail')) ?></h2>
      <p><?= e(m2L('كل بلاغ يُحفظ هنا، ويصل إلى هذا البريد تنبيه برابطه، بلا نصه أو وسيلة التواصل. اتركه فارغًا لإيقاف الإرسال.', 'Every report is kept here, and this address gets a notice with its link, without its text or contact details. Leave it empty to stop.')) ?></p>
      <form method="post" class="pub-form" action="<?= e(supportUrl(['tab' => 'settings'])) ?>"><?php controls('report_settings'); ?><label class="alone"><?= e(m2L('البريد الإلكتروني', 'E-mail')) ?> <input type="email" name="report_email" dir="ltr" value="<?= e(adminSetting($db, 'report_email')) ?>" autocomplete="email"></label><button class="primary"><?= e(m2L('احفظ', 'Save')) ?></button></form></section>
    <section class="panel"><h2><?= e(m2L('مدد الحفظ', 'How long it is kept')) ?></h2>
      <ul><li><?= e(m2L('الصورة ووسيلة التواصل: ' . SUPPORT_KEEP_PRIVATE . ' يومًا بعد قفل البلاغ.', 'Picture and contact: ' . SUPPORT_KEEP_PRIVATE . ' days after the report is closed.')) ?></li><li><?= e(m2L('نص البلاغ والردود والملاحظات: 12 شهرًا بعد قفله.', 'The text, replies and notes: 12 months after it is closed.')) ?></li><li><?= e(m2L('البلاغ المفتوح لا يُمس، والرقم والمواعيد تبقى.', 'An open report is not touched, and the number and dates stay.')) ?></li></ul>
      <p><span class="badge<?= $on ? ' published' : ' muted' ?>"><?= e($on ? m2L('الحذف التلقائي يعمل', 'Automatic deletion is on') : m2L('الحذف التلقائي متوقف', 'Automatic deletion is off')) ?></span></p>
      <?php if (!$on): ?><p><?= e(m2L('يعمل بعد شيئين معًا: سياسة خصوصية معتمدة وسارية تذكر هذه المدد، والمفتاح MADAR_SUPPORT_RETENTION=1 في أمر الجدولة على الخادم.', 'It starts after two things together: an approved privacy policy in force that states these times, and MADAR_SUPPORT_RETENTION=1 in the server’s scheduled command.')) ?></p><?php endif; ?>
      <p><?= e(m2L('لو عمل الآن لحذف صورة أو وسيلة تواصل من ', 'If it ran now it would delete a picture or contact from ') . count($due['private']) . m2L(' بلاغ، والنص من ', ' reports, and the text of ') . count($due['text']) . '.') ?></p></section><?php
}
