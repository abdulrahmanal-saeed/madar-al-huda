<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

/* M4-10: the curriculum builder. Works without scripts; academy-builder.js only adds the file upload. */
if (!$isOwner): ?>
<section class="panel"><h2>منشئ المناهج</h2><p>إنشاء المناهج ونشرها للمالك فقط.</p></section>
<?php return; endif;
$bItems = academyCatalogItems($db);
$bId = is_string($_GET['id'] ?? null) && (isset($bItems[$_GET['id']]) || $_GET['id'] === ACADEMY_CATALOG_CORE) ? $_GET['id'] : '';
$bKind = $bId === ACADEMY_CATALOG_CORE ? 'core' : ($bId !== '' ? $bItems[$bId]['kind'] : (is_string($_GET['kind'] ?? null) && in_array($_GET['kind'], ['level', 'subject', 'unit', 'lesson', 'exam', 'question'], true) ? $_GET['kind'] : ''));
$bParent = $bId !== '' ? ($bItems[$bId]['parent'] ?? '') : (is_string($_GET['part'] ?? null) ? $_GET['part'] : '');
$bUrl = static fn (array $q = []): string => $aLink(['tab' => 'builder'] + $q);
$bName = static fn (string $id): string => isset($bItems[$id]) ? ($bItems[$id]['body']['title']['ar'] ?? $bItems[$id]['body']['prompt']['ar'] ?? $id) : $id;
$bStates = ['draft' => ['مسودة', 'warn'], 'ready' => ['جاهز', 'published'], 'archived' => ['مؤرشف', 'warn']];
$bState = static fn (string $s): string => '<span class="badge ' . $bStates[$s][1] . '">' . $bStates[$s][0] . '</span>';
$bKids = static fn (string $parent, ?string $kind = null): array => array_filter($bItems, static fn (array $i): bool => $i['parent'] === $parent && $i['kind'] !== 'core' && $i['kind'] !== 'question' && ($kind === null || $i['kind'] === $kind) && ($parent !== '' || $i['kind'] === 'level'));
$bButton = static function (string $action, array $fields, string $label, string $url, string $class = 'quiet'): void {
    echo '<form method="post" class="inline" action="' . e($url) . '">';
    controls($action);
    foreach ($fields as $n => $v) echo '<input type="hidden" name="' . e($n) . '" value="' . e((string) $v) . '">';
    echo '<button class="' . $class . '">' . e($label) . '</button></form> ';
};
$bRow = static function (array $i, string $back) use ($bUrl, $bState, $bButton): void { ?>
  <div class="row"><span><small><?= e(ACADEMY_CATALOG_KINDS[$i['kind']]) ?></small> <a href="<?= e($bUrl(['id' => $i['id']])) ?>"><?= e($i['body']['title']['ar']) ?></a> <?= $bState($i['state']) ?></span>
    <span class="builder-actions"><?php
      if ($i['state'] !== 'archived') {
          $bButton('academy_cat_move', ['record_id' => $i['id'], 'direction' => 'up'], '↑', $back);
          $bButton('academy_cat_move', ['record_id' => $i['id'], 'direction' => 'down'], '↓', $back);
          $bButton('academy_cat_state', ['record_id' => $i['id'], 'state' => $i['state'] === 'ready' ? 'draft' : 'ready'], $i['state'] === 'ready' ? 'إعادة لمسودة' : 'جاهز مع ما تحته', $back);
          $bButton('academy_cat_copy', ['record_id' => $i['id']], 'تكرار', $back);
          $bButton('academy_cat_state', ['record_id' => $i['id'], 'state' => 'archived'], 'أرشفة', $back);
      } else {
          $bButton('academy_cat_state', ['record_id' => $i['id'], 'state' => 'draft'], 'استعادة من الأرشيف', $back);
      } ?></span></div>
<?php };
// After a refused save the form shows what was typed, not what is stored.
$bTyped = ($error ?? null) !== null && in_array($_POST['action'] ?? '', ['academy_cat_save', 'academy_cat_core_save', 'academy_cat_question_add'], true) ? $_POST : null;
$bPair = static function (string $field, string $label, array $value, int $rows = 0, bool $required = false): void {
    foreach (['ar' => 'عربي', 'en' => 'إنجليزي'] as $lang => $langName) {
        $must = $required && ($lang === 'ar' || $rows === 0) ? ' required' : '';
        echo '<label>' . e("{$label} ({$langName})");
        echo $rows > 0 ? '<textarea name="' . e($field) . '[' . $lang . ']" rows="' . $rows . '" dir="' . ($lang === 'ar' ? 'rtl' : 'ltr') . '"' . $must . '>' . e((string) ($value[$lang] ?? '')) . '</textarea>'
            : '<input name="' . e($field) . '[' . $lang . ']" dir="' . ($lang === 'ar' ? 'rtl' : 'ltr') . '" value="' . e((string) ($value[$lang] ?? '')) . '"' . $must . '>';
        echo '</label>';
    }
};
$bTick = static fn (string $name, string $label, bool $on): string => '<label><input type="checkbox" name="' . $name . '" value="1"' . ($on ? ' checked' : '') . '> ' . e($label) . '</label>';
$bNumber = static fn (string $name, string $label, int $value, int $min, int $max): string => '<label>' . e($label) . '<input type="number" name="' . $name . '" value="' . $value . '" min="' . $min . '" max="' . $max . '"></label>';
$bChoose = static function (string $name, string $label, array $choices, string $value): string {
    $out = '<label>' . e($label) . '<select name="' . $name . '">';
    foreach ($choices as $k => $v) $out .= '<option value="' . e((string) $k) . '"' . ((string) $k === $value ? ' selected' : '') . '>' . e($v) . '</option>';
    return $out . '</select></label>';
};
$bQuestionTypes = ['multiple_choice' => 'اختيار من متعدد', 'true_false' => 'صح أو خطأ', 'scenario' => 'موقف واختيار', 'multiple_select' => 'أكثر من إجابة', 'ordering' => 'ترتيب', 'matching' => 'توصيل'];
/** The fields of a question: ten rows, empty ones ignored. */
$bQuestionFields = static function (array $q) use ($bPair, $bChoose, $bQuestionTypes): void {
    echo $bChoose('type', 'نوع السؤال', $bQuestionTypes, (string) ($q['type'] ?? 'multiple_choice'));
    $bPair('prompt', 'نص السؤال', (array) ($q['prompt'] ?? []), 2, true);
    echo '<p>علّم الإجابة الصحيحة. في «ترتيب» اكتب العناصر ورقم كل واحد. في «توصيل» اكتب المقابل في الصف نفسه. الصفوف الفارغة تُهمل.</p>';
    $right = explode(',', (string) ($q['answer'] ?? ''));
    $rows = [];
    foreach (array_values((array) ($q['options'] ?? [])) as $n => $o) {
        if (!is_array($o)) continue;
        $match = [];
        foreach ($right as $pair) if (str_starts_with($pair, ($o['id'] ?? '') . ':')) foreach ((array) ($q['matches'] ?? []) as $m) if ($m['id'] === substr($pair, strlen($o['id']) + 1)) $match = $m;
        $at = array_search($o['id'] ?? '', $right, true);
        $rows[] = ['id' => $o['id'] ?? '', 'text' => (array) ($o['text'] ?? []), 'correct' => isset($o['correct']) ? $o['correct'] === '1' : ($at !== false && ($q['type'] ?? '') !== 'ordering'),
            'pos' => $o['pos'] ?? (($q['type'] ?? '') === 'ordering' && $at !== false ? $at + 1 : $n + 1), 'matchId' => $o['matchId'] ?? $match['id'] ?? '', 'match' => (array) ($o['match'] ?? $match['text'] ?? [])];
    }
    for ($n = 0; $n < 10; $n++) {
        $o = $rows[$n] ?? ['id' => '', 'text' => [], 'correct' => false, 'pos' => $n + 1, 'matchId' => '', 'match' => []];
        $f = "options[{$n}]";
        echo ($n === 4 ? '<details' . (count($rows) > 4 ? ' open' : '') . '><summary>اختيارات أكثر</summary>' : '') . '<fieldset><legend>الاختيار ' . ($n + 1) . '</legend>'
            . '<input type="hidden" name="' . $f . '[id]" value="' . e((string) $o['id']) . '"><input type="hidden" name="' . $f . '[matchId]" value="' . e((string) $o['matchId']) . '">'
            . '<label><input type="checkbox" name="' . $f . '[correct]" value="1"' . ($o['correct'] ? ' checked' : '') . '> إجابة صحيحة</label>'
            . '<label>رقمه في الترتيب<input type="number" min="1" max="10" name="' . $f . '[pos]" value="' . e((int) $o['pos']) . '"></label>';
        $bPair("{$f}[text]", 'النص', $o['text']);
        $bPair("{$f}[match]", 'المقابل (للتوصيل فقط)', $o['match']);
        echo '</fieldset>' . ($n === 9 ? '</details>' : '');
    }
    $bPair('explanation', 'شرح الإجابة', (array) ($q['explanation'] ?? []), 2);
    echo '<label>مرجع السؤال<input name="reference" value="' . e((string) ($q['reference'] ?? '')) . '"></label>';
};
$bWays = ['level' => ['subject', 'exam'], 'subject' => ['unit', 'exam'], 'unit' => ['lesson', 'exam']];
?>

<?php if ($bKind === ''): $bNext = academyCatalogBuild($db); $bLive = academyCatalogLive($db); ?>
<section class="panel" id="builder">
  <h2>منشئ المناهج</h2>
  <p>هنا تنشئ مستوى أو مادة أو منهجًا كاملًا بدروسه وامتحاناته. المستويات الثلاثة القديمة ونتائج الدارسين لا تُمس.</p>
  <p>المنشور من هنا يظهر في إصدار التطبيق الجديد فقط. التطبيق المثبّت الآن لا يراه.</p>
  <div class="row"><span>المنشور الآن</span><strong><?= $bLive === null ? 'لا شيء' : 'نسخة <bdi>' . e($bLive['version']) . '</bdi> · ' . e(academyCatalogCountText($bLive['outline'])) ?></strong></div>
  <div class="row"><span>الجاهز للنشر</span><strong><?= e(academyCatalogCountText($bNext['outline'])) ?></strong></div>
  <p><a class="button primary" href="<?= e($bUrl(['kind' => 'level'])) ?>">مستوى جديد</a> <a class="button quiet" href="<?= e($bUrl(['id' => ACADEMY_CATALOG_CORE])) ?>">أسماء وقواعد المستويات الحالية</a></p>
</section>

<section class="panel" id="builder-tree">
  <h2>المستويات الجديدة</h2>
  <?php if ($bKids('') === []): ?><p>لا توجد مستويات جديدة بعد.</p><?php endif; ?>
  <?php foreach ($bKids('') as $bLevel): $bRow($bLevel, $bUrl()); endforeach; ?>
  <h3>مواد جديدة داخل المستويات الحالية</h3>
  <?php foreach (array_keys(ACADEMY_LEVELS) as $bCode): ?>
    <div class="row"><strong><?= e(academyBuilderCoreName($bCode)) ?></strong><a class="button quiet" href="<?= e($bUrl(['kind' => 'subject', 'part' => $bCode])) ?>">مادة جديدة هنا</a></div>
    <?php foreach ($bKids($bCode) as $bSubject) $bRow($bSubject, $bUrl()); ?>
  <?php endforeach; ?>
  <?php $bLoose = array_filter($bItems, static fn (array $i): bool => $i['parent'] === '' && !in_array($i['kind'], ['level', 'question', 'core'], true)); if ($bLoose !== []): ?>
    <h3>غير مرتبط بمكان</h3>
    <?php foreach ($bLoose as $bItem) $bRow($bItem, $bUrl()); ?>
  <?php endif; ?>
</section>

<section class="panel" id="builder-check">
  <h2>قبل النشر</h2>
  <?php if ($bNext['errors'] !== []): ?><p><strong>يجب إصلاح الآتي:</strong></p><ul><?php foreach ($bNext['errors'] as $bLine): ?><li><?= e($bLine) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php $bExams = academyBuilderExams($bNext['outline']); if ($bExams !== []): ?>
  <h3>الامتحانات: موضعها وما يفتحها</h3>
  <div class="table-wrap"><table><thead><tr><th>الامتحان</th><th>موضعه</th><th>يُفتح بعد</th><th>قواعده</th></tr></thead><tbody>
    <?php foreach ($bExams as $x): ?><tr><td><a href="<?= e($bUrl(['id' => $x['id']])) ?>"><?= e($x['path']) ?></a></td><td><?= e($x['where']) ?></td>
      <td><?= e($x['needs'] === [] ? 'مفتوح مع مكانه' : (count($x['needs']) > 4 ? count($x['needs']) . ' عناصر، آخرها ' . end($x['needs']) : implode('، ', $x['needs']))) ?></td>
      <td><span>درجة النجاح <?= e($x['passMark'] . ' من ' . $x['questions']) ?> · المحاولات: <?= e($x['attempts']) ?> · الوقت: <?= e($x['minutes'] === 0 ? 'مفتوح' : $x['minutes'] . ' دقيقة') ?> · <?= $x['required'] ? 'إلزامي' : 'اختياري' ?></span></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
  <?php if ($bNext['errors'] === []): ?>
  <h3>أثر النشر على ثلاثة دارسين افتراضيين</h3>
  <?php foreach (academyCatalogLearners($bLive['outline'] ?? null, $bNext['outline']) as $bWho => $l): ?>
    <div class="row"><span>دارس <?= e($bWho) ?></span><span>أتمّ <bdi><?= e($l['before']['done']) ?> ← <?= e($l['after']['done']) ?></bdi> · مفتوح <bdi><?= e($l['before']['open']) ?> ← <?= e($l['after']['open']) ?></bdi><?= $l['next'] === null ? '' : ' · التالي: ' . e($l['next']) ?><?= $l['lost'] === [] ? ' · لا يفقد شيئًا' : ' · سيفقد: ' . e(implode('، ', $l['lost'])) ?></span></div>
  <?php endforeach; ?>
  <?php endif; ?>
  <p>حد المحاولات ومدة الانتظار يُحسبان على جهاز الدارس لأنه بلا حساب. من يمسح بيانات التطبيق أو يغيّر جهازه يبدأ العد من جديد.</p>
  <?php $bButton('academy_cat_publish', [], 'معاينة نشر الجاهز', $bUrl(), 'primary'); if ($bLive !== null) $bButton('academy_cat_withdraw', [], 'معاينة سحب المنشور', $bUrl()); ?>
</section>

<section class="panel" id="builder-versions">
  <h2>النسخ المنشورة سابقًا</h2>
  <?php $bVersions = $db->query('SELECT version, status, source, published_at, withdrawn_at FROM academy_catalog_versions ORDER BY version DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC); if ($bVersions === []): ?><p>لا توجد نسخ.</p><?php endif; ?>
  <?php foreach ($bVersions as $v): ?><div class="row"><span>نسخة <bdi><?= e((int) $v['version']) ?></bdi> · <?= e(date('Y-m-d H:i', (int) $v['published_at'])) ?><?= $v['source'] === null ? '' : ' · رجوع إلى ' . e((int) $v['source']) ?></span>
    <span><?php if ($v['status'] === 'published') echo '<strong>المنشورة</strong>'; else $bButton('academy_cat_rollback', ['version' => $v['version']], 'معاينة الرجوع إليها', $bUrl()); ?></span></div><?php endforeach; ?>
</section>

<?php elseif ($bKind === 'core'): $bCore = $bItems[ACADEMY_CATALOG_CORE] ?? null; $c = $bTyped ?? ($bCore['body'] ?? academyCatalogCoreDefault()); ?>
<section class="panel" id="builder-core">
  <p><a href="<?= e($bUrl()) ?>">← منشئ المناهج</a></p>
  <h2>أسماء وقواعد المستويات الحالية</h2>
  <p>المعرّفات ثابتة. اترك الاسم فارغًا ليبقى اسم التطبيق. لا قاعدة هنا تقفل ما فتحه دارس أو تلغي ما أتمّه.</p>
  <form method="post"><?php controls('academy_cat_core_save'); ?><input type="hidden" name="base_revision" value="<?= e($bCore['revision'] ?? 0) ?>">
    <?php foreach ([['levels', 'levelOrder', array_keys(ACADEMY_LEVELS)], ['subjects', 'subjectOrder', ACADEMY_SUBJECTS]] as [$bField, $bOrder, $bCodes]):
      $bAt = array_is_list((array) ($c[$bOrder] ?? [])) ? array_flip((array) ($c[$bOrder] ?? [])) : null; ?>
      <?php foreach ($bCodes as $n => $bCode): $row = (array) (((array) ($c[$bField] ?? []))[$bCode] ?? []); ?>
      <details<?= $row !== [] && array_filter($row, static fn ($x) => $x !== ['ar' => '', 'en' => '']) !== [] ? ' open' : '' ?>><summary><?= e(academyBuilderCoreName($bCode)) ?> <small><bdi><?= e($bCode) ?></bdi></small></summary>
        <?php $bPair("{$bField}[{$bCode}][title]", 'الاسم', (array) ($row['title'] ?? [])); $bPair("{$bField}[{$bCode}][description]", 'الوصف', (array) ($row['description'] ?? []), 2);
        echo $bTick("{$bField}[{$bCode}][hidden]", 'مخفي في التطبيق الجديد (من بدأه يبقى له)', in_array($row['hidden'] ?? false, [true, '1'], true));
        echo $bNumber("{$bOrder}[{$bCode}]", 'الترتيب', (int) ($bAt === null ? $c[$bOrder][$bCode] ?? $n + 1 : ($bAt[$bCode] ?? $n) + 1), 1, count($bCodes)); ?>
      </details>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <h3>قواعد الانتقال والإتمام</h3>
    <?php $r = (array) ($c['rules'] ?? []); $bOn = static fn (string $k): string => in_array($r[$k] ?? true, [true, '1'], true) ? '1' : '0'; $bSeq = ['1' => 'بالترتيب، واحد بعد الآخر', '0' => 'مفتوحة كلها'];
    echo $bChoose('rules[lessonsInOrder]', 'دروس المادة', $bSeq, $bOn('lessonsInOrder')), $bChoose('rules[tracksInOrder]', 'مواد المستوى', $bSeq, $bOn('tracksInOrder')), $bChoose('rules[levelsInOrder]', 'المستويات', $bSeq, $bOn('levelsInOrder')),
        $bChoose('rules[trackDone]', 'تكتمل المادة بـ', ['lessons_or_exam' => 'كل دروسها أو امتحانها', 'lessons' => 'كل دروسها', 'lessons_and_exam' => 'كل دروسها وامتحانها'], (string) ($r['trackDone'] ?? 'lessons_or_exam')),
        $bChoose('rules[levelDone]', 'يكتمل المستوى بـ', ['tracks' => 'كل مواده', 'tracks_and_final' => 'كل مواده والامتحان النهائي'], (string) ($r['levelDone'] ?? 'tracks')); ?>
    <button class="primary">حفظ كمسودة</button>
  </form>
</section>

<?php else: $bItem = $bId === '' ? null : $bItems[$bId]; $b = $bTyped !== null && ($bTyped['record_id'] ?? '') === $bId && $bTyped['action'] === 'academy_cat_save' ? $bTyped : ($bItem['body'] ?? []); $bSelf = $bId === '' ? $bUrl(['kind' => $bKind, 'part' => $bParent]) : $bUrl(['id' => $bId]);
  $bUp = isset($bItems[$bParent]) ? $bUrl(['id' => $bParent]) : $bUrl(); ?>
<section class="panel" id="builder-record">
  <p><a href="<?= e($bUp) ?>">← <?= e(isset($bItems[$bParent]) ? $bName($bParent) : 'منشئ المناهج') ?></a></p>
  <h2><?= $bItem === null ? e(ACADEMY_CATALOG_KINDS[$bKind] . (in_array($bKind, ['subject', 'unit'], true) ? ' جديدة' : ' جديد')) : e(ACADEMY_CATALOG_KINDS[$bKind] . ': ' . $bName($bId)) . ' ' . $bState($bItem['state']) ?></h2>
  <?php if ($bItem !== null): ?><p><small>المعرّف <bdi><?= e($bId) ?></bdi> · النسخة <bdi><?= e($bItem['revision']) ?></bdi></small></p><?php endif; ?>
  <form method="post" action="<?= e($bSelf) ?>"><?php controls('academy_cat_save'); ?>
    <input type="hidden" name="record_kind" value="<?= e($bKind) ?>"><input type="hidden" name="record_id" value="<?= e($bId) ?>"><input type="hidden" name="parent" value="<?= e($bParent) ?>"><input type="hidden" name="base_revision" value="<?= e($bItem['revision'] ?? 0) ?>">
    <?php if ($bKind === 'question'): ?><input type="hidden" name="use" value="<?= e((string) ($b['use'] ?? 'exam')) ?>"><p><?= ($b['use'] ?? 'exam') === 'quiz' ? 'سؤال اختبار قصير: إجابته تصل مع الدرس.' : 'سؤال امتحان: إجابته لا تخرج من الخادم قبل التصحيح.' ?></p><?php $bQuestionFields($b); else:
      $bPair('title', 'الاسم', (array) ($b['title'] ?? []), 0, true); $bPair('description', 'الوصف', (array) ($b['description'] ?? []), 2);
      if (in_array($bKind, ['level', 'subject', 'unit'], true)) echo $bTick('ordered', $bKind === 'level' ? 'مواده بالترتيب' : ($bKind === 'subject' ? 'وحداتها بالترتيب' : 'دروسها بالترتيب'), $b === [] || in_array($b['ordered'] ?? false, [true, '1'], true));
      if (in_array($bKind, ['level', 'subject'], true)) echo $bTick('certificate', 'شهادة محلية عند الإتمام', in_array($b['certificate'] ?? false, [true, '1'], true));
      if ($bKind === 'unit') echo $bTick('optional', 'وحدة اختيارية لا توقف ما بعدها', in_array($b['optional'] ?? false, [true, '1'], true)), $bNumber('minLessons', 'أقل عدد دروس لإتمامها (0 = كلها)', (int) ($b['minLessons'] ?? 0), 0, ACADEMY_CATALOG_UNIT_ITEMS);
      if ($bKind === 'lesson'): $bText = isset($b['text']) ? (array) $b['text'] : ['ar' => academyCatalogBlocksText((array) ($b['blocks'] ?? []), 'ar'), 'en' => academyCatalogBlocksText((array) ($b['blocks'] ?? []), 'en')]; ?>
        <p>سطر فارغ يفصل الفقرات. ابدأ السطر بـ <code dir="ltr"># </code> للعنوان، <code dir="ltr">&gt; </code> للاقتباس، <code dir="ltr">- </code> للقائمة، <code dir="ltr">! </code> للتنبيه.</p>
        <?php $bPair('text', 'نص الدرس', $bText, 14); ?>
        <label>المراجع، كل مرجع في سطر<textarea name="references" rows="3"><?= e(is_array($b['references'] ?? null) ? implode("\n", $b['references']) : (string) ($b['references'] ?? '')) ?></textarea></label>
        <?= $bNumber('minutes', 'مدة الدرس بالدقائق', (int) ($b['minutes'] ?? 0), 0, 600), $bChoose('completion', 'يكتمل الدرس بـ', ['read' => 'قراءته', 'quiz' => 'النجاح في اختباره القصير'], (string) ($b['completion'] ?? 'read')), $bNumber('quizPass', 'درجة نجاح الاختبار القصير', (int) ($b['quizPass'] ?? 0), 0, 40) ?>
      <?php endif; if ($bKind === 'exam'): ?>
        <?php if (($bItems[$bParent]['kind'] ?? '') === 'unit'): $bAfter = ['' => 'آخر الوحدة']; foreach ($bKids($bParent, 'lesson') as $l) $bAfter[$l['id']] = 'بعد: ' . $l['body']['title']['ar']; echo $bChoose('after', 'موضع الامتحان', $bAfter, (string) ($b['after'] ?? '')); else: ?><p>هذا امتحان <?= e(ACADEMY_CATALOG_KINDS[$bItems[$bParent]['kind'] ?? 'subject']) ?>: يُفتح بعد إتمام كل ما هو إلزامي فيه.</p><?php endif;
        echo $bTick('required', 'إلزامي للإتمام', $b === [] || in_array($b['required'] ?? false, [true, '1'], true)), $bNumber('passMark', 'درجة النجاح (عدد الإجابات الصحيحة)', (int) ($b['passMark'] ?? 1), 1, ACADEMY_CATALOG_EXAM_QUESTIONS), $bTick('shuffle', 'خلط ترتيب الأسئلة', $b === [] || in_array($b['shuffle'] ?? false, [true, '1'], true)),
          $bNumber('maxAttempts', 'حد المحاولات (0 = بلا حد)', (int) ($b['maxAttempts'] ?? 0), 0, 20), $bNumber('cooldownHours', 'ساعات الانتظار بعد نفاد المحاولات', (int) ($b['cooldownHours'] ?? 0), 0, 720), $bNumber('durationMinutes', 'مدة الامتحان بالدقائق (0 = مفتوح)', (int) ($b['durationMinutes'] ?? 0), 0, 600),
          $bChoose('review', 'بعد التصحيح', ['full' => 'تظهر الإجابات والشرح', 'score' => 'الدرجة فقط لمن لم ينجح'], (string) ($b['review'] ?? 'full')); ?>
      <?php endif;
      if (in_array($bKind, ['lesson', 'exam'], true) && $bItem !== null): $bField = $bKind === 'exam' ? 'questions' : 'quiz'; $bHas = $bItem['body'][$bField]; ?>
        <h3><?= $bKind === 'exam' ? 'أسئلة الامتحان' : 'أسئلة الاختبار القصير' ?> (<bdi><?= e(count($bHas)) ?></bdi>)</h3>
        <?php foreach ($bHas as $n => $q): ?><div class="row"><label><input type="checkbox" name="q[<?= e($q) ?>][on]" value="1" checked> <a href="<?= e($bUrl(['id' => $q])) ?>"><?= e(mb_substr($bName($q), 0, 120)) ?></a></label><label>ترتيبه<input type="number" name="q[<?= e($q) ?>][pos]" value="<?= $n + 1 ?>" min="1" max="100"></label></div><?php endforeach; ?>
        <?php $bFree = array_filter($bItems, static fn (array $i): bool => $i['kind'] === 'question' && $i['state'] !== 'archived' && $i['body']['use'] === ($bKind === 'exam' ? 'exam' : 'quiz') && !in_array($i['id'], $bHas, true)); if ($bFree !== []): ?>
          <label>إضافة أسئلة موجودة<select name="more[]" multiple size="6"><?php foreach ($bFree as $q): ?><option value="<?= e($q['id']) ?>"><?= e(mb_substr($q['body']['prompt']['ar'], 0, 120)) ?></option><?php endforeach; ?></select></label>
        <?php endif; ?>
      <?php endif; ?>
      <details<?= ($b['requires'] ?? []) !== [] ? ' open' : '' ?>><summary>شروط إضافية للفتح</summary>
        <label>لا يُفتح قبل إتمام (اختر أكثر من واحد بـ Ctrl)<select name="requires[]" multiple size="8"><?php foreach (academyBuilderTargets($bItems, $bId) as $t => $bLabel): ?><option value="<?= e($t) ?>"<?= in_array($t, (array) ($b['requires'] ?? []), true) ? ' selected' : '' ?>><?= e($bLabel) ?></option><?php endforeach; ?></select></label>
      </details>
    <?php endif; ?>
    <button class="primary"><?= $bItem === null ? 'إنشاء' : 'حفظ' ?></button>
  </form>
</section>

<?php if ($bItem !== null && isset($bWays[$bKind])): ?>
<section class="panel" id="builder-children">
  <h2>المحتوى</h2>
  <?php foreach ($bWays[$bKind] as $bChild): ?>
    <h3><?= e(['subject' => 'المواد', 'unit' => 'الوحدات', 'lesson' => 'الدروس', 'exam' => 'الامتحانات'][$bChild]) ?> (<bdi><?= e(count($bKids($bId, $bChild))) ?></bdi>)</h3>
    <?php foreach ($bKids($bId, $bChild) as $i) $bRow($i, $bSelf); ?>
    <p><a class="button quiet" href="<?= e($bUrl(['kind' => $bChild, 'part' => $bId])) ?>"><?= e(ACADEMY_CATALOG_KINDS[$bChild] . (in_array($bChild, ['subject', 'unit'], true) ? ' جديدة' : ' جديد')) ?></a></p>
    <?php if ($bChild !== 'exam'): ?><details><summary>إضافة عناوين كثيرة مرة واحدة</summary><form method="post" action="<?= e($bSelf) ?>"><?php controls('academy_cat_bulk'); ?><input type="hidden" name="record_kind" value="<?= e($bChild) ?>"><input type="hidden" name="parent" value="<?= e($bId) ?>">
      <label>كل عنوان في سطر: العنوان بالعربية | English title<textarea name="lines" rows="8" required></textarea></label><button>إضافة</button></form></details><?php endif; ?>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php if ($bItem !== null && in_array($bKind, ['exam', 'lesson'], true)): $bNew = $bTyped !== null && $bTyped['action'] === 'academy_cat_question_add' ? $bTyped : []; ?>
<section class="panel" id="builder-question">
  <h2>سؤال جديد <?= $bKind === 'exam' ? 'في هذا الامتحان' : 'في الاختبار القصير' ?></h2>
  <form method="post" action="<?= e($bSelf) ?>"><?php controls('academy_cat_question_add'); ?><input type="hidden" name="record_id" value="<?= e($bId) ?>"><?php $bQuestionFields($bNew); ?><button class="primary">إضافة السؤال</button></form>
</section>
<?php endif; ?>

<?php if ($bItem !== null && $bKind === 'lesson'): ?>
<section class="panel" id="builder-files">
  <h2>ملفات الدرس</h2>
  <?php foreach (academyCatalogMedia($db, $bId, true) as $m): ?><div class="row"><span><bdi><?= e($m['id']) ?></bdi> · <?= e($m['type'] === 'audio' ? 'صوت' : 'فيديو') ?> · <?= e($m['language'] === 'ar' ? 'عربي' : 'إنجليزي') ?> · <bdi><?= e(number_format($m['bytes'] / 1048576, 1)) ?> MB</bdi><?= $m['detached_at'] === null ? '' : ' · غير مرتبط' ?></span>
    <span><?php $bButton('academy_cat_media_detach', ['media' => $m['id'], 'detach' => $m['detached_at'] === null ? '1' : '0'], $m['detached_at'] === null ? 'فك من الدرس' : 'إعادة إلى الدرس', $bSelf); ?></span></div><?php endforeach; ?>
  <form method="post" action="<?= e($bSelf) ?>" data-builder-upload="<?= e($bId) ?>" hidden><?php controls('academy_cat_media_start'); ?>
    <?= $bChoose('type', 'النوع', ['audio' => 'صوت MP3', 'video' => 'فيديو MP4'], 'audio'), $bChoose('language', 'اللغة', ['ar' => 'عربي', 'en' => 'إنجليزي'], 'ar') ?>
    <label>الملف<input type="file" name="file" accept=".mp3,.mp4,audio/mpeg,video/mp4" required></label><button>رفع</button> <progress max="100" value="0" hidden></progress><p role="status" aria-live="polite"></p>
  </form>
  <noscript><p>رفع الملفات يحتاج تشغيل JavaScript.</p></noscript>
</section>
<?php endif; ?>

<?php if ($bItem !== null): ?>
<section class="panel" id="builder-more">
  <h2>المكان والنسخ</h2>
  <?php $bPlaces = []; foreach (ACADEMY_CATALOG_PARENTS[$bKind] ?? [] as $k) foreach ($bItems as $i) if ($i['kind'] === $k && $i['state'] !== 'archived' && $i['id'] !== $bParent) $bPlaces[$i['id']] = ACADEMY_CATALOG_KINDS[$k] . ': ' . $i['body']['title']['ar'];
  if ($bKind === 'subject') foreach (array_keys(ACADEMY_LEVELS) as $bCode) if ($bCode !== $bParent) $bPlaces[$bCode] = 'المستوى الحالي: ' . academyBuilderCoreName($bCode);
  if ($bPlaces !== [] || $bParent !== ''): if ($bParent !== '') $bPlaces = ['' => 'بلا مكان (فك الارتباط)'] + $bPlaces; ?>
    <form method="post" action="<?= e($bSelf) ?>"><?php controls('academy_cat_link'); ?><input type="hidden" name="record_id" value="<?= e($bId) ?>"><?= $bChoose('parent', 'نقل إلى', $bPlaces, '') ?><button class="quiet">نقل</button></form>
  <?php endif; ?>
  <?php $bRevs = $db->prepare('SELECT revision, actor, at FROM academy_catalog_revisions WHERE id = ? ORDER BY revision DESC LIMIT 20'); $bRevs->execute([$bId]); foreach ($bRevs->fetchAll(PDO::FETCH_ASSOC) as $v): ?>
    <div class="row"><span>نسخة <bdi><?= e((int) $v['revision']) ?></bdi> · <?= e(date('Y-m-d H:i', (int) $v['at'])) ?></span><span><?php if ((int) $v['revision'] !== $bItem['revision']) $bButton('academy_cat_revision_restore', ['record_id' => $bId, 'restore_revision' => $v['revision'], 'base_revision' => $bItem['revision']], 'استعادة', $bSelf); ?></span></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php endif; ?>
