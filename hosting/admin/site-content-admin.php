<?php
declare(strict_types=1);

use Madar\PublicWeb\Legal;

/* M6-04: the screens for help, contact and the legal texts. site-content.php holds their rules. */

function siteContentPosted(string $kind, array $doc): array
{
    $rows = static function (string $name, callable $read): array {
        $out = [];
        foreach (array_values(is_array($_POST[$name] ?? null) ? $_POST[$name] : []) as $i => $r) {
            if (!is_array($r) || ($r['drop'] ?? '') !== '') continue;
            $text = static fn (string $k): string => is_string($r[$k] ?? null) ? $r[$k] : '';
            $one = $read($text);
            if ($one !== null) $out[] = ['order' => (int) $text('order') ?: $i + 1, 'row' => $one];
        }
        usort($out, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        return array_column($out, 'row');
    };
    $pair = static fn (callable $t, string $name): array => ['ar' => $t($name . '_ar'), 'en' => $t($name . '_en')];
    if ($kind === 'legal') return ['effective' => field('effective'), 'reference' => field('reference'), 'title' => sitePair('title'), 'text' => sitePair('text')];
    $head = ['title' => sitePair('title'), 'text' => sitePair('text')];
    if ($kind === 'help') return $head + ['categories' => $rows('category', static fn (callable $t): ?array => trim($t('title_ar') . $t('title_en')) === '' && $t('id') === '' ? null : ['id' => $t('id'), 'title' => $pair($t, 'title')])] + $doc;
    return $head + ['methods' => $rows('way', static fn (callable $t): ?array => trim($t('label_ar') . $t('label_en') . $t('address')) === '' && $t('id') === '' ? null
        : ['id' => $t('id'), 'type' => $t('type'), 'address' => $t('address'), 'label' => $pair($t, 'label'), 'note' => $pair($t, 'note'), 'down' => $t('down') !== '', 'hidden' => $t('hidden') !== ''])];
}

/** The question form on top of the draft. An empty id adds one at the end. */
function siteQuestionPosted(array $doc, string $id): array
{
    $one = ['id' => $id, 'category' => field('category'), 'hidden' => false, 'title' => sitePair('title'), 'text' => sitePair('text'), 'target' => siteTargetPosted(is_array($_POST['to'] ?? null) ? $_POST['to'] : [])];
    if ($id === '') return ['questions' => [...$doc['questions'], ['id' => 'q-' . bin2hex(random_bytes(4))] + $one]] + $doc;
    return siteQuestionChange($doc, $id, static fn (array $q): array => ['hidden' => $q['hidden']] + $one);
}

/** @param callable(array): ?array $change null removes the question */
function siteQuestionChange(array $doc, string $id, callable $change): array
{
    foreach ($doc['questions'] as $i => $q) if ($q['id'] === $id) {
        $new = $change($q);
        array_splice($doc['questions'], $i, 1, $new === null ? [] : [$new]);
        return $doc;
    }
    throw new InvalidArgumentException(m2L('السؤال لم يعد موجودًا.', 'The question is no longer there.'));
}

/** Moves a question before or after its neighbour of the same topic, which is where readers see it move. */
function siteQuestionMove(array $doc, string $id, int $by): array
{
    $category = siteQuestionOf($doc, $id)['category'] ?? throw new InvalidArgumentException(m2L('السؤال لم يعد موجودًا.', 'The question is no longer there.'));
    $places = array_keys(array_filter($doc['questions'], static fn (array $q): bool => $q['category'] === $category));
    $at = array_search($id, array_map(static fn (int $i): string => $doc['questions'][$i]['id'], $places), true);
    $to = $places[$at + $by] ?? null;
    if ($to !== null) [$doc['questions'][$places[$at]], $doc['questions'][$to]] = [$doc['questions'][$to], $doc['questions'][$places[$at]]];
    return $doc;
}

function siteQuestionOf(array $doc, string $id): ?array { foreach ($doc['questions'] as $q) if ($q['id'] === $id) return $q; return null; }

function siteHiddenFields(array $record, string $action): void
{
    controls($action);
    ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="rev" value="<?= $record['revision'] ?>"><?php
}

function siteHelpView(PDO $db, array $record, string $question, string $find): void
{
    $doc = $record['draft'];
    $typed = field('action') === 'site_help_save' ? siteContentPosted('help', $doc) : $doc;
    $action = siteLink(['record' => 'help']);
    $names = array_map(siteTitle(...), array_column($doc['categories'], 'title', 'id'));
    $asked = $question === 'new' ? ['id' => '', 'category' => array_key_first($names) ?? '', 'title' => ['ar' => '', 'en' => ''], 'text' => ['ar' => '', 'en' => ''], 'target' => ''] : siteQuestionOf($doc, $question);
    if ($asked !== null && field('action') === 'site_question_save') $asked = ['id' => $asked['id'], 'category' => field('category'), 'title' => sitePair('title'), 'text' => sitePair('text'), 'target' => siteTargetPosted(is_array($_POST['to'] ?? null) ? $_POST['to'] : [])];
    if ($asked !== null): ?>
    <section class="panel" id="site-question" tabindex="-1"><h2><?= e($asked['id'] === '' ? m2L('سؤال جديد', 'New question') : m2L('تعديل السؤال', 'Edit the question')) ?></h2>
      <form method="post" class="pub-form" action="<?= e(siteLink(['record' => 'help', 'question' => $question])) ?>#site-question"><?php siteHiddenFields($record, 'site_question_save'); ?><input type="hidden" name="question" value="<?= e($asked['id']) ?>">
        <label class="alone"><?= e(m2L('القسم', 'Topic')) ?> <select name="category" required><?php foreach ($names as $c => $name): ?><option value="<?= e($c) ?>" <?= $c === $asked['category'] ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select></label>
        <?php sitePairFields('title', m2L('السؤال', 'Question'), $asked['title'], 200); sitePairFields('text', m2L('الجواب', 'Answer'), $asked['text'], 3000, true); siteTargetFields($db, 'to', $asked['target']); ?>
        <button class="primary"><?= e(m2L('احفظ السؤال', 'Save the question')) ?></button> <a class="button quiet" href="<?= e($action) ?>"><?= e(m2L('أغلق', 'Close')) ?></a></form></section>
    <?php endif;
    $rows = $find === '' ? $doc['questions'] : array_values(array_filter($doc['questions'], static fn (array $q): bool => array_filter(['ar', 'en'], static fn (string $l): bool => Madar\PublicWeb\Help::find(['items' => [$q], 'categories' => $doc['categories']], $find, $l) !== []) !== []));
    ?>
    <section class="panel" id="site-questions"><h2><?= e(m2L('الأسئلة', 'Questions')) ?> (<?= count($doc['questions']) ?>)</h2>
      <form method="get" class="row" action="./"><input type="hidden" name="section" value="site"><input type="hidden" name="record" value="help"><label><?= e(m2L('ابحث', 'Search')) ?> <input type="search" name="find" value="<?= e($find) ?>" maxlength="60"></label> <button class="quiet"><?= e(m2L('ابحث', 'Search')) ?></button><?php if ($find !== ''): ?> <a class="button quiet" href="<?= e($action) ?>#site-questions"><?= e(m2L('كل الأسئلة', 'All questions')) ?></a><?php endif; ?></form>
      <p><a class="button quiet" href="<?= e(siteLink(['record' => 'help', 'question' => 'new'])) ?>#site-question"><?= e(m2L('أضف سؤالًا', 'Add a question')) ?></a></p>
      <?php if ($rows === []): ?><p class="muted"><?= e($find === '' ? m2L('لا توجد أسئلة بعد.', 'There are no questions yet.') : m2L('لا يوجد سؤال فيه هذه الكلمات.', 'No question holds these words.')) ?></p><?php endif; ?>
      <?php foreach ($names as $c => $name): $of = array_values(array_filter($rows, static fn (array $q): bool => $q['category'] === $c)); if ($of === []) continue; ?><h3><?= e($name) ?></h3>
      <ol class="site-blocks"><?php foreach ($of as $i => $q): ?><li id="<?= e($q['id']) ?>"<?= $q['id'] === $question ? ' aria-current="true"' : '' ?>><div><strong><bdi><?= e(siteTitle($q['title']) ?: m2L('سؤال بلا نص', 'Question with no text')) ?></bdi></strong><?php if ($q['hidden']): ?> <span class="badge"><?= e(m2L('مخفي', 'Hidden')) ?></span><?php endif; ?></div>
        <form method="post" class="pub-buttons" action="<?= e($action) ?>"><?php siteHiddenFields($record, 'site_question_do'); ?><input type="hidden" name="question" value="<?= e($q['id']) ?>">
          <a class="button quiet" href="<?= e(siteLink(['record' => 'help', 'question' => $q['id']])) ?>#site-question"><?= e(m2L('عدّل', 'Edit')) ?></a>
          <?php if ($find === ''): ?><button class="quiet" name="do" value="up" <?= $i === 0 ? 'disabled' : '' ?>><?= e(m2L('لأعلى', 'Up')) ?></button>
          <button class="quiet" name="do" value="down" <?= $i === count($of) - 1 ? 'disabled' : '' ?>><?= e(m2L('لأسفل', 'Down')) ?></button><?php endif; ?>
          <button class="quiet" name="do" value="<?= $q['hidden'] ? 'show' : 'hide' ?>"><?= e($q['hidden'] ? m2L('أظهر', 'Show') : m2L('أخفِ', 'Hide')) ?></button>
          <button class="quiet" name="do" value="remove"><?= e(m2L('احذف من المسودة', 'Remove from the draft')) ?></button></form></li><?php endforeach; ?></ol><?php endforeach; ?></section>
    <section class="panel"><h2><?= e(m2L('عنوان الصفحة وأقسامها', 'The page’s title and topics')) ?></h2>
      <form method="post" class="site-edit" action="<?= e($action) ?>"><?php siteHiddenFields($record, 'site_help_save'); ?><div class="pub-form"><?php sitePairFields('title', m2L('العنوان', 'Title'), $typed['title'], 80); sitePairFields('text', m2L('المقدمة', 'Introduction'), $typed['text'], 300, true); ?></div>
      <?php foreach ([...$typed['categories'], ['id' => '', 'title' => ['ar' => '', 'en' => '']]] as $i => $c): ?><fieldset><legend><?= e($c['id'] === '' ? m2L('قسم جديد', 'New topic') : siteTitle($c['title'])) ?></legend><input type="hidden" name="category[<?= $i ?>][id]" value="<?= e($c['id']) ?>"><div class="pub-form">
        <?php sitePairFields("category[$i][title]", m2L('اسم القسم', 'Topic name'), $c['title'], 60); ?>
        <label><?= e(m2L('الترتيب', 'Order')) ?> <input type="number" name="category[<?= $i ?>][order]" min="1" max="99" value="<?= $i + 1 ?>"></label>
        <?php if ($c['id'] !== ''): ?><label class="check"><input type="checkbox" name="category[<?= $i ?>][drop]" value="1"> <?= e(m2L('احذفه (بعد نقل أسئلته)', 'Remove (after moving its questions)')) ?></label><?php endif; ?></div></fieldset><?php endforeach; ?>
      <button><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php
}

function siteContactView(PDO $db, array $record): void
{
    $doc = field('action') === 'site_contact_save' ? siteContentPosted('contact', $record['draft']) : $record['draft'];
    ?>
    <section class="panel"><p class="muted"><?= e(m2L('ما تكتبه هنا يظهر لكل الناس بعد النشر. لا تضع بريدك الشخصي أو بريد البلاغات. الوسيلة المتوقفة تبقى في الصفحة ومعها البديل، ونموذج الرسائل يعمل بلا حساب.', 'What you write here is shown to everyone once published. Do not put your own address or the reports’ mailbox. A way that is out of order stays on the page with the one to use instead, and the message form needs no account.')) ?></p>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => 'contact'])) ?>"><?php siteHiddenFields($record, 'site_contact_save'); ?><div class="pub-form"><?php sitePairFields('title', m2L('العنوان', 'Title'), $doc['title'], 80); sitePairFields('text', m2L('المقدمة', 'Introduction'), $doc['text'], 300, true); ?></div>
      <?php foreach ([...$doc['methods'], ['id' => '', 'type' => 'email', 'address' => '', 'label' => ['ar' => '', 'en' => ''], 'note' => ['ar' => '', 'en' => ''], 'down' => false, 'hidden' => false]] as $i => $w): $n = "way[$i]"; $open = $w['type'] === 'form' || $w['address'] !== '' ? Madar\PublicWeb\Help::address($w) : null; ?>
      <fieldset><legend><?= e($w['id'] === '' ? m2L('وسيلة جديدة', 'New way') : (siteTitle($w['label']) ?: m2L(...(SITE_WAYS[$w['type']] ?? ['وسيلة', 'Way'])))) ?></legend><input type="hidden" name="<?= $n ?>[id]" value="<?= e($w['id']) ?>"><div class="pub-form">
        <?php if ($w['type'] === 'form'): ?><input type="hidden" name="<?= $n ?>[type]" value="form"><p class="alone"><?= e(m2L(...SITE_WAYS['form'])) ?> · <bdi dir="ltr">/settings/feedback</bdi></p><?php else: ?>
        <label><?= e(m2L('النوع', 'Kind')) ?> <select name="<?= $n ?>[type]"><?php foreach (['email', 'link'] as $t): ?><option value="<?= $t ?>" <?= $t === $w['type'] ? 'selected' : '' ?>><?= e(m2L(...SITE_WAYS[$t])) ?></option><?php endforeach; ?></select></label>
        <label><?= e(m2L('البريد أو الرابط', 'E-mail or link')) ?> <input name="<?= $n ?>[address]" value="<?= e($w['address']) ?>" dir="ltr" maxlength="500" autocapitalize="none" spellcheck="false" placeholder="https://"></label><?php endif; ?>
        <?php sitePairFields($n . '[label]', m2L('الاسم الظاهر', 'Name shown'), $w['label'], 60); sitePairFields($n . '[note]', m2L('شرح قصير', 'Short description'), $w['note'], 300); ?>
        <label><?= e(m2L('الترتيب', 'Order')) ?> <input type="number" name="<?= $n ?>[order]" min="1" max="99" value="<?= $i + 1 ?>"></label>
        <?php if ($w['id'] !== ''): ?><label class="check"><input type="checkbox" name="<?= $n ?>[down]" value="1" <?= $w['down'] ? 'checked' : '' ?>> <?= e(m2L('متوقفة الآن، اعرض البديل', 'Out of order: show the alternative')) ?></label>
        <label class="check"><input type="checkbox" name="<?= $n ?>[hidden]" value="1" <?= $w['hidden'] ? 'checked' : '' ?>> <?= e(m2L('أخفها', 'Hide it')) ?></label>
        <?php if ($w['type'] !== 'form'): ?><label class="check"><input type="checkbox" name="<?= $n ?>[drop]" value="1"> <?= e(m2L('احذفها', 'Remove it')) ?></label><?php endif; ?>
        <?php if ($open !== null): ?><p class="alone"><a href="<?= e($open) ?>" target="_blank" rel="noopener noreferrer"><?= e(m2L('افتحها لتتأكد بنفسك', 'Open it to check it yourself')) ?></a> <span class="muted"><?= e(m2L('لا نرسل شيئًا للتجربة.', 'We send nothing to test it.')) ?></span></p><?php endif; endif; ?></div></fieldset><?php endforeach; ?>
      <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php
}

// ---- Legal texts ---------------------------------------------------------------------------------------------------------------------------

function siteLegalWho(PDO $db, string $actor): string
{
    $q = $db->prepare('SELECT username FROM users WHERE id = ?');
    $q->execute([(int) substr($actor, 5)]);
    return (string) ($q->fetchColumn() ?: $actor);
}

function siteLegalView(PDO $db, array $record): void
{
    $id = $record['id'];
    $doc = field('action') === 'site_legal_save' ? siteContentPosted('legal', $record['draft']) : $record['draft'];
    $now = siteLegalNow($db, $id);
    $all = array_reverse(siteLegalVersions($db, $id, true));
    $today = Legal::today();
    $lang = m2L('ar', 'en');
    $last = array_values(array_filter($all, static fn (array $v): bool => $v['withdrawn_at'] === null))[0] ?? null;
    $place = $id === 'legal-privacy' ? '/privacy/' : '/ar/terms/';
    ?>
    <nav class="site-tabs" aria-label="<?= e(m2L('النصوص القانونية', 'Legal texts')) ?>"><?php foreach (SITE_LEGAL as $r => $n): ?><a href="<?= e(siteLink(['record' => $r])) ?>" <?= $r === $id ? 'aria-current="page"' : '' ?>><?= e(m2L(...$n)) ?></a><?php endforeach; ?></nav>
    <section class="panel"><h2><?= e(m2L('عند الزوار الآن', 'What visitors have now')) ?></h2>
      <?php if ($now === null): ?><p><?= e(m2L('لا توجد شروط سارية، والصفحة غير ظاهرة. اكتب النص المعتمد أو الصقه في المسودة.', 'No terms are in effect and the page does not show. Write or paste the approved text in the draft.')) ?></p>
      <?php else: ?><ul class="pub-facts"><li><strong><?= e(m2L('النسخة', 'Version')) ?></strong> <?= e($now['version'] === 0 ? m2L('الأصلية، من قبل المرحلة السادسة', 'The original, from before milestone six') : (string) $now['version']) ?></li><li><strong><?= e(m2L('سارية منذ', 'In effect since')) ?></strong> <?= e(Legal::date($now['body']['effective'], $lang)) ?></li><li><strong><?= e(m2L('اللغات', 'Languages')) ?></strong> <?= e(m2L('العربية والإنجليزية، من نفس النسخة', 'Arabic and English, from the same version')) ?></li></ul>
      <?php if ($id === 'legal-privacy' || siteIsOn()): ?><p><a href="<?= e($place) ?>" target="_blank" rel="noopener"><bdi dir="ltr"><?= e($place) ?></bdi></a></p><?php endif; endif; ?>
      <div class="pub-buttons"><form method="post" action="<?= e(siteLink(['record' => $id])) ?>#confirm-action"><?php controls('site_preview'); ?><input type="hidden" name="record" value="<?= e($id) ?>"><button class="primary"><?= e(m2L('قارن المسودة وراجع الاعتماد', 'Compare the draft and review the approval')) ?></button></form>
      <?php if ($last !== null): ?><form method="post" action="<?= e(siteLink(['record' => $id])) ?>#confirm-action"><?php controls('site_preview'); ?><input type="hidden" name="record" value="<?= e($id) ?>"><input type="hidden" name="mode" value="withdraw"><button class="quiet"><?= e(m2L('راجع سحب آخر نسخة معتمدة', 'Review withdrawing the last approved version')) ?></button></form><?php endif; ?></div></section>
    <section class="panel"><h2><?= e(m2L('مسودة نسخة جديدة', 'Draft of a new version')) ?></h2>
      <p class="muted"><?= e(m2L('هذا نص قانوني: لوحة التحكم لا تقترح كلامه. ضع النص بعد مراجعته، واكتب من راجعه ومتى. لا شيء يتغير عند الزوار قبل اعتمادك.', 'This is a legal text, and the dashboard does not propose its words. Put the text here after it was reviewed, and write who reviewed it and when. Nothing changes for visitors before you approve.')) ?></p>
      <?php if ($id === 'legal-privacy'): ?><p class="alert warn"><?= e(m2L('مدد حفظ البلاغات والصور لا تُطبق، والحذف التلقائي يبقى متوقفًا، حتى تسري نسخة من السياسة تذكرها.', 'Retention periods for reports and pictures are not applied, and automatic deletion stays off, until a version of the policy that states them is in effect.')) ?></p><?php endif; ?>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => $id])) ?>"><?php siteHiddenFields($record, 'site_legal_save'); ?><div class="pub-form">
        <label><?= e(m2L('تسري من يوم', 'Takes effect on')) ?> <input type="date" name="effective" value="<?= e($doc['effective']) ?>" min="<?= e($today) ?>"> <small><?= e(m2L('بتوقيت القاهرة. تظهر وحدها في يومها، ويُعلن عنها قبله.', 'Cairo time. It shows by itself on its day, and is announced before it.')) ?></small></label>
        <label><?= e(m2L('مرجع الاعتماد (لا يظهر للزوار)', 'Approval reference (not shown to visitors)')) ?> <input name="reference" value="<?= e($doc['reference']) ?>" maxlength="200" placeholder="<?= e(m2L('من راجع النص ومتى', 'Who reviewed the text, and when')) ?>"></label>
        <?php sitePairFields('title', m2L('العنوان', 'Title'), $doc['title'], 120); ?></div>
        <?php foreach (['ar' => ['النص العربي', 'Arabic text', 'rtl'], 'en' => ['النص الإنجليزي', 'English text', 'ltr']] as $l => $n): ?><label><?= e(m2L($n[0], $n[1])) ?> <textarea name="text_<?= $l ?>" rows="18" maxlength="40000" dir="<?= $n[2] ?>" lang="<?= $l ?>"><?= e("\n" . $doc['text'][$l]) ?></textarea></label><?php endforeach; ?>
        <p class="muted"><?= e(m2L('سطر يبدأ بـ', 'A line that begins with ')) ?> <code>##</code> <?= e(m2L('عنوان، وبـ', 'is a heading, with ')) ?> <code>-</code> <?= e(m2L('بند في قائمة، و', 'a list item, and ')) ?> <code>**…**</code> <?= e(m2L('خط ثقيل. الرابط:', 'is bold. A link:')) ?> <code dir="ltr">[<?= e(m2L('كلمات', 'words')) ?>](https://…)</code>. <?= e(m2L('سطر فارغ يبدأ فقرة.', 'An empty line begins a paragraph.')) ?></p>
        <button><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php if ($all !== [] || $id === 'legal-privacy'): ?><section class="panel"><h2><?= e(m2L('سجل الاعتماد', 'Approvals')) ?></h2><ul class="pub-list">
      <?php foreach ([...$all, ...($id === 'legal-privacy' ? [null] : [])] as $v):
        $state = match (true) { $v === null => $now['version'] === 0 ? 'now' : 'old', $v['withdrawn_at'] !== null => 'back', $v['effective'] > $today => 'next', $v['version'] === ($now['version'] ?? null) => 'now', default => 'old' };
        [$tone, $ar, $en] = ['now' => ['published', 'سارية', 'In effect'], 'next' => ['warn', 'معتمدة وتنتظر يومها', 'Approved, waiting for its day'], 'old' => ['', 'سابقة', 'Earlier'], 'back' => ['', 'مسحوبة', 'Withdrawn']][$state]; ?>
      <li><div><p><strong><?= e($v === null ? m2L('النسخة الأصلية', 'The original version') : m2L('نسخة ', 'Version ') . $v['version']) ?></strong> <span class="badge <?= $tone ?>"><?= e(m2L($ar, $en)) ?></span></p>
        <p class="muted"><?= e(m2L('تسري من ', 'In effect from ') . Legal::date($v['effective'] ?? siteBuiltPolicy()['effective'], $lang)) ?><?php if ($v !== null): ?> · <?= e(m2L('اعتمدها ', 'Approved by ')) ?><bdi><?= e(siteLegalWho($db, $v['approved_by'])) ?></bdi> · <?= e(publicationWhen($v['approved_at'])) ?> · <?= e(m2L('المرجع: ', 'Reference: ')) ?><bdi><?= e($v['reference']) ?></bdi><?php if ($v['withdrawn_at'] !== null): ?> · <?= e(m2L('سحبها ', 'Withdrawn by ')) ?><bdi><?= e(siteLegalWho($db, $v['withdrawn_by'])) ?></bdi> · <?= e(publicationWhen($v['withdrawn_at'])) ?><?php endif; endif; ?></p></div>
        <form method="post" action="<?= e(siteLink(['record' => $id])) ?>"><?php siteHiddenFields($record, 'site_restore'); ?><input type="hidden" name="version" value="<?= $v['version'] ?? 0 ?>"><button class="quiet"><?= e(m2L('انسخ نصها إلى المسودة', 'Copy its text to the draft')) ?></button></form></li><?php endforeach; ?></ul></section><?php endif;
}

/** What an approval or a withdrawal does, line by line, before it is confirmed. */
function siteLegalReview(PDO $db, array $p): void
{
    $lang = m2L('ar', 'en');
    $legal = $p['legal'];
    $after = $p['mode'] === 'withdraw' ? ($legal['then']['body'] ?? null) : $p['after'];
    $before = $legal['now']['body'] ?? null;
    ?><ul class="pub-facts"><?php if ($p['mode'] === 'withdraw' && $legal['last'] !== null): ?><li><strong><?= e(m2L('تُسحب', 'Withdrawn')) ?></strong> <?= e(m2L('نسخة ', 'version ') . $legal['last']['version'] . ' · ' . Legal::date($legal['last']['effective'], $lang)) ?></li>
      <li><strong><?= e(m2L('بعدها يرى الزوار', 'Then visitors see')) ?></strong> <?= e($legal['then'] === null ? m2L('لا شيء: الصفحة تختفي وروابطها معها', 'nothing: the page goes away, and its links with it') : ($legal['then']['version'] === 0 ? m2L('النسخة الأصلية', 'the original version') : m2L('نسخة ', 'version ') . $legal['then']['version'])) ?></li>
      <?php elseif ($p['mode'] !== 'withdraw'): ?><li><strong><?= e(m2L('تسري من', 'Takes effect on')) ?></strong> <?= e(siteLegalDay($p['after']['effective']) ? Legal::date($p['after']['effective'], $lang) : '—') ?></li><li><strong><?= e(m2L('المرجع', 'Reference')) ?></strong> <bdi><?= e($p['after']['reference'] ?: '—') ?></bdi></li><li><strong><?= e(m2L('تحل محل', 'Replaces')) ?></strong> <?= e($legal['now'] === null ? '—' : ($legal['now']['version'] === 0 ? m2L('النسخة الأصلية', 'the original version') : m2L('نسخة ', 'version ') . $legal['now']['version'])) ?></li><?php endif; ?></ul>
    <?php foreach ($legal['notes'] as $note): ?><p class="alert warn"><?= e($note) ?></p><?php endforeach;
    if ($after === null || $before === null) return;
    foreach (['ar' => ['العربية', 'Arabic', 'rtl'], 'en' => ['الإنجليزية', 'English', 'ltr']] as $l => $n):
        $lines = siteTextDiff($before['title'][$l] . "\n" . $before['text'][$l], $after['title'][$l] . "\n" . $after['text'][$l]);
        $changed = count(array_filter($lines, static fn (array $x): bool => $x[0] !== '='));
        ?><details<?= $changed > 0 ? ' open' : '' ?>><summary><?= e(m2L('ما يتغير في النص: ', 'What changes in the text: ') . m2L($n[0], $n[1])) ?> (<?= $changed ?>)</summary><?php if ($changed === 0): ?><p class="muted"><?= e(m2L('لا فرق.', 'No difference.')) ?></p><?php else: ?><ul class="diff"><?php foreach ($lines as [$op, $text]): if ($op === '=') continue; ?><li class="diff-<?= $op === '+' ? 'added' : 'removed' ?>"><strong><?= e($op === '+' ? m2L('جديد', 'New') : m2L('يُحذف', 'Removed')) ?></strong><bdi dir="<?= $n[2] ?>" lang="<?= $l ?>"><?= e($text) ?></bdi></li><?php endforeach; ?></ul><?php endif; ?></details><?php
    endforeach;
}
