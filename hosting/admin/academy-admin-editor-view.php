<?php
declare(strict_types=1);
/*
 * Visual lesson editor page (tab "editor"), included from academy-admin-view.php. Expects $db, $user, $aLink, $badge,
 * $isOwner and $academyPreview (the failed save, re-shown with what was typed). Server-rendered forms that work without
 * JavaScript; academy-editor.js adds the unsaved-changes warning, adding, removing and moving rows.
 */
if (!defined('MADAR_ADMIN')) exit;

$lessonId = is_string($_GET['id'] ?? null) && academyIdValid('lesson', $_GET['id']) ? $_GET['id'] : null;
$edSection = is_string($_GET['ed'] ?? null) && isset(ACADEMY_EDITOR_SECTIONS[$_GET['ed']]) ? $_GET['ed'] : 'general';
$bundle = $lessonId === null ? null : academyEditorBundle($db, $lessonId);
$failed = isset($academyPreview['editor']) && ($academyPreview['lessonId'] ?? null) === $lessonId ? $academyPreview : null;
if ($failed !== null) $edSection = $failed['section'];
$canSave = $isOwner;
$ed = static fn (array $q): string => $aLink(['tab' => 'editor'] + $q);
/** Two text boxes, Arabic right to left and English left to right. */
$pair = static function (string $name, mixed $value, string $label, int $rows = 2, bool $required = false): string {
    $v = is_array($value) ? $value : (is_string($value) ? ['ar' => $value] : []);
    $box = static fn (string $lang, string $dir, string $text) => '<label class="editor-lang">' . e($label) . ' (' . ($lang === 'ar' ? 'عربي' : 'English') . ')'
        . '<textarea name="' . e($name) . '[' . $lang . ']" rows="' . $rows . '" dir="' . $dir . '" lang="' . $lang . '"' . ($required && $lang === 'ar' ? ' required' : '') . '>' . e($text) . '</textarea></label>';
    return '<div class="editor-pair">' . $box('ar', 'rtl', (string) ($v['ar'] ?? '')) . $box('en', 'ltr', (string) ($v['en'] ?? '')) . '</div>';
};
/** Position and remove controls of a row (numbers work without JavaScript; the script adds move buttons). */
$rowControls = static fn (string $name, int $position): string => '<div class="row editor-row-controls"><label>الترتيب <input type="number" name="' . e($name)
    . '[position]" value="' . $position . '" step="1" class="editor-position"></label><label><input type="checkbox" name="' . e($name) . '[remove]" value="1"> حذف عند الحفظ</label></div>';
?>
<?php if ($lessonId === null || $bundle === null): ?>
<section class="panel">
  <h2>محرر الدروس</h2>
  <p>اختر درسًا لتحريره. كل حفظ ينشئ نسخة مسودة جديدة، ولا يُنشر شيء إلا بقرار المالك من زر النشر. الحالات ثلاث فقط: مسودة، منشور، مؤرشف.</p>
  <?php if ($lessonId !== null): ?><p class="error">الدرس <bdi><?= e($lessonId) ?></bdi> غير موجود.</p><?php endif; ?>
  <?php foreach (academyCurriculum($db) as $level => $tracks): ?>
    <details><summary><?= e($level) ?></summary>
    <?php foreach ($tracks as $track => $lessons): ?>
      <div class="row"><strong><?= e($level . '-' . $track) ?></strong><span>
      <?php foreach ($lessons as $l): ?><a class="button quiet" href="<?= e($ed(['id' => $l['id']])) ?>"><bdi><?= e($l['id']) ?></bdi></a> <?php endforeach; ?>
      </span></div>
    <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
</section>
<?php else:
  $lesson = $bundle['lesson'];
  // A failed save is shown again with what was typed, so nothing is lost.
  if ($failed !== null) {
      foreach ($failed['changes'] as [$k, $rid, , $body]) {
          if ($k === 'lesson') $bundle['lesson']['body'] = $body;
          elseif ($k === 'quiz') $bundle['quiz'] = ['kind' => 'quiz', 'id' => $rid, 'revision' => (int) ($bundle['quiz']['revision'] ?? 0), 'status' => $bundle['quiz']['status'] ?? 'draft', 'body' => $body];
          elseif ($k === 'question') $bundle['questions'][$rid] = ['kind' => $k, 'id' => $rid, 'revision' => (int) ($bundle['questions'][$rid]['revision'] ?? 0), 'status' => 'draft', 'body' => $body];
          else {
              $list = $k === 'flashcard' ? 'cards' : 'activities';
              $found = false;
              foreach ($bundle[$list] as $i => $r) if ($r['id'] === $rid) { $bundle[$list][$i]['body'] = $body; $found = true; }
              if (!$found) $bundle[$list][] = ['kind' => $k, 'id' => $rid, 'revision' => 0, 'status' => 'draft', 'body' => $body];
          }
      }
  }
  $body = $bundle['lesson']['body'];
  $records = array_merge([$bundle['lesson']], $bundle['quiz'] !== null ? [$bundle['quiz']] : [], array_values($bundle['questions']), $bundle['cards'], $bundle['activities']);
  $problems = [];
  foreach ($records as $r) {
      if ($r['revision'] === 0) continue;
      $t = academyTechnicalProblems($db, $r['kind'], $r['id']);
      $w = academyContentWarnings($db, $r['kind'], $r['id']);
      if ($t !== [] || $w !== []) $problems[$r['id']] = ['errors' => $t, 'warnings' => $w];
  }
?>
<section class="panel" id="academy-editor" data-editor-page>
  <h2><bdi><?= e($lessonId) ?></bdi> <?= e($body['title']['ar'] ?? '') ?> <?= $badge($lesson['status']) ?></h2>
  <div class="row"><span>النسخة الحالية</span><strong><bdi><?= e($lesson['revision']) ?></bdi> · النسخة المنشورة <?= ($pub = academyItem($db, 'lesson', $lessonId)['published_revision']) === null ? '—' : '<bdi>' . e($pub) . '</bdi>' ?></strong></div>
  <p>يُحفظ كل تعديل كنسخة مسودة جديدة ولا يُنشر إلا بقرارك. المعرّفات ثابتة لا تتغير. الحقول غير المعروضة هنا تبقى كما هي. <a href="<?= e($aLink(['tab' => 'lessons', 'kind' => 'lesson', 'id' => $lessonId])) ?>">النشر وإلغاء النشر والأرشفة وتحرير JSON المتقدم</a></p>
  <nav class="row" aria-label="أقسام المحرر">
    <?php foreach (ACADEMY_EDITOR_SECTIONS as $key => $label): ?>
      <a class="button <?= $edSection === $key ? 'primary' : 'quiet' ?>" href="<?= e($ed(['id' => $lessonId, 'ed' => $key])) ?>" <?= $edSection === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if (!$canSave): ?><p>للقراءة فقط: الحفظ للمالك.</p><?php endif; ?>
  <?php if ($problems !== []): ?>
    <details open><summary>الأخطاء والملاحظات داخل الدرس (<?= e(count($problems)) ?> سجل)</summary>
    <?php foreach ($problems as $rid => $p): ?>
      <div><strong><bdi><?= e($rid) ?></bdi></strong>
        <?php if ($p['errors'] !== []): ?><p>أخطاء فنية تمنع النشر:</p><ul><?php foreach ($p['errors'] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if ($p['warnings'] !== []): ?><p>ملاحظات (لا تمنع النشر):</p><ul><?php foreach ($p['warnings'] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul><?php endif; ?>
      </div>
    <?php endforeach; ?>
    </details>
  <?php endif; ?>
  <?php if ($failed !== null): ?>
    <div class="error" role="alert">
      <?php if (isset($failed['conflict'])): ?><p><strong>لم يُحفظ شيء: تغيّر سجل منذ فتحت الصفحة.</strong> <?= e($failed['conflict']) ?>. ما كتبته معروض أدناه؛ انسخه ثم أعد تحميل الصفحة وطبّقه على النسخة الأحدث.</p><?php endif; ?>
      <?php if ($failed['errors'] !== []): ?><p><strong>لم يُحفظ شيء: صحّح ما يلي.</strong></p><ul><?php foreach ($failed['errors'] as $rid => $list): foreach ($list as $x): ?><li><bdi><?= e($rid) ?></bdi>: <?= e($x) ?></li><?php endforeach; endforeach; ?></ul><?php endif; ?>
    </div>
  <?php endif; ?>
</section>

<?php if ($edSection === 'preview'):
  $lang = ($_GET['lang'] ?? 'ar') === 'en' ? 'en' : 'ar';
  $view = academyEditorPreview($bundle, $lang); ?>
<section class="panel">
  <h2>معاينة الطالب (المسودة الحالية)</h2>
  <nav class="row"><a class="button <?= $lang === 'ar' ? 'primary' : 'quiet' ?>" href="<?= e($ed(['id' => $lessonId, 'ed' => 'preview', 'lang' => 'ar'])) ?>">العربية</a><a class="button <?= $lang === 'en' ? 'primary' : 'quiet' ?>" href="<?= e($ed(['id' => $lessonId, 'ed' => 'preview', 'lang' => 'en'])) ?>">English</a></nav>
  <article class="editor-preview" dir="<?= $lang === 'ar' ? 'rtl' : 'ltr' ?>" lang="<?= $lang ?>">
    <h1><?= e($view['title']) ?></h1>
    <?php if ($view['description'] !== ''): ?><p><em><?= e($view['description']) ?></em></p><?php endif; ?>
    <?php foreach ($view['blocks'] as $b): ?>
      <?php if ($b['type'] === 'heading'): ?><h3><?= e($b['text']) ?></h3>
      <?php elseif ($b['type'] === 'quote'): ?><blockquote><?= e($b['text']) ?></blockquote>
      <?php elseif ($b['type'] === 'list_item'): ?><ul><li><?= e($b['text']) ?></li></ul>
      <?php else: ?><p><?= nl2br(e($b['text'])) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($view['activities'] !== []): ?><h2><?= $lang === 'ar' ? 'تدريب' : 'Practice' ?></h2><?php foreach ($view['activities'] as $a): ?><h3><?= e($a['title']) ?></h3><p><?= e($a['instructions']) ?></p><ol><?php foreach ($a['prompts'] as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ol><?php endforeach; ?><?php endif; ?>
    <?php if ($view['questions'] !== []): ?><h2><?= $lang === 'ar' ? 'الاختبار' : 'Quiz' ?></h2><ol><?php foreach ($view['questions'] as $q): ?><li><?= e($q['prompt']) ?><ul><?php foreach ($q['options'] as $o): ?><li><?= e($o) ?></li><?php endforeach; ?></ul></li><?php endforeach; ?></ol><?php endif; ?>
    <?php if ($view['cards'] !== []): ?><h2><?= $lang === 'ar' ? 'بطاقات المراجعة' : 'Review cards' ?></h2><?php foreach ($view['cards'] as $c): ?><details><summary><?= e($c['front']) ?></summary><p><?= e($c['back']) ?></p></details><?php endforeach; ?><?php endif; ?>
  </article>
  <p>المعاينة تعرض المسودة كما سيقرؤها الطالب، دون مفاتيح الإجابات. لا تنشر شيئًا.</p>
</section>

<?php elseif ($edSection === 'revisions'):
  $viewRev = isset($_GET['rev']) && ctype_digit((string) $_GET['rev']) ? (int) $_GET['rev'] : null; ?>
<section class="panel">
  <h2>نسخ الدرس</h2>
  <table><thead><tr><th>النسخة</th><th>بواسطة</th><th>الوقت</th><th></th></tr></thead><tbody>
  <?php foreach (academyEditorRevisions($db, 'lesson', $lessonId) as $rev): ?>
    <tr><td><bdi><?= e($rev['revision']) ?></bdi><?= (int) $rev['revision'] === (int) $lesson['revision'] ? ' (الحالية)' : '' ?></td><td><?= e($rev['actor']) ?></td><td><?= e(date('Y-m-d H:i', (int) $rev['created_at'])) ?></td>
      <td><a href="<?= e($ed(['id' => $lessonId, 'ed' => 'revisions', 'rev' => $rev['revision']])) ?>">عرض</a>
      <?php if ($canSave && (int) $rev['revision'] !== (int) $lesson['revision']): ?>
        <form method="post" class="inline"><?php controls('academy_editor_restore', (int) $lesson['revision']); ?><input type="hidden" name="lesson_id" value="<?= e($lessonId) ?>"><input type="hidden" name="kind" value="lesson"><input type="hidden" name="record_id" value="<?= e($lessonId) ?>"><input type="hidden" name="restore_revision" value="<?= e($rev['revision']) ?>"><input type="hidden" name="base_revision" value="<?= e($lesson['revision']) ?>">
          <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد</label><button class="quiet">استعادة كمسودة جديدة</button></form>
      <?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php if ($viewRev !== null && ($old = academyRevisionBody($db, 'lesson', $lessonId, $viewRev)) !== null): ?>
    <h3>النسخة <bdi><?= e($viewRev) ?></bdi></h3><pre dir="ltr"><?= e(json_encode($old, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre>
  <?php endif; ?>
</section>

<?php elseif ($edSection === 'media'): ?>
<section class="panel">
  <h2>الوسائط</h2>
  <?php if ($bundle['media'] === []): ?><p>لا توجد خانات وسائط لهذا الدرس بعد.</p><?php else: ?>
  <table><thead><tr><th>الخانة</th><th>اللغة</th><th>النوع</th><th>الحالة</th><th>المدة</th></tr></thead><tbody>
  <?php foreach ($bundle['media'] as $m): ?><tr><td><bdi><?= e($m['id']) ?></bdi></td><td><?= e($m['language']) ?></td><td><?= e($m['type']) ?></td><td><?= e($m['status'] === 'ready' ? 'جاهز' : 'ناقص') ?></td><td><?= $m['duration_seconds'] === null ? '—' : e(gmdate('i:s', (int) $m['duration_seconds'])) ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
  <p><a class="button quiet" href="<?= e($aLink(['tab' => 'media'])) ?>">رفع ملف أو اختيار نسخة من Drive</a> — الرفع والاختيار من تبويب الوسائط، ولا يظهر ملف في التطبيق إلا بعد نشر الدرس.</p>
</section>

<?php else: ?>
<form method="post" class="panel" data-editor-form>
  <?php if ($canSave) controls('academy_editor_save'); ?>
  <input type="hidden" name="lesson_id" value="<?= e($lessonId) ?>"><input type="hidden" name="section" value="<?= e($edSection) ?>">
  <?php foreach ($records as $r): if ($r['revision'] > 0): ?><input type="hidden" name="base[<?= e($r['kind'] . ':' . $r['id']) ?>]" value="<?= e($r['revision']) ?>"><?php endif; endforeach; ?>
  <h2><?= e(ACADEMY_EDITOR_SECTIONS[$edSection]) ?></h2>
  <fieldset class="editor-body" <?= $canSave ? '' : 'disabled' ?>>

  <?php if ($edSection === 'general'): ?>
    <?= $pair('title', $body['title'] ?? null, 'العنوان', 1, true) ?>
    <?= $pair('description', $body['description'] ?? null, 'الوصف', 3) ?>
    <?= $pair('objective', $body['objective'] ?? null, 'الهدف', 2) ?>
    <?= $pair('prerequisitesText', $body['prerequisitesText'] ?? null, 'المتطلبات السابقة', 2) ?>
    <label>المدة (كما تُكتب) <input name="duration" maxlength="80" value="<?= e(is_string($body['duration'] ?? null) ? $body['duration'] : '') ?>" dir="auto"></label>

  <?php elseif ($edSection === 'article'): ?>
    <p>كتل المقال بالترتيب. اختر لغة الكتلة (عربي فقط، إنجليزي فقط، أو كلاهما). كتلة فارغة في اللغتين تُحذف عند الحفظ.</p>
    <div data-editor-rows="blocks">
    <?php foreach (array_values((array) ($body['blocks'] ?? [])) as $i => $b): if (!is_array($b)) continue; $name = "blocks[{$i}]"; ?>
      <fieldset class="editor-row" data-editor-row>
        <legend>كتلة <?= e($i + 1) ?></legend>
        <input type="hidden" name="<?= e($name) ?>[from]" value="<?= e($i) ?>">
        <div class="row">
          <label>النوع <select name="<?= e($name) ?>[type]"><?php foreach (ACADEMY_EDITOR_BLOCK_TYPES as $t => $tl): ?><option value="<?= e($t) ?>" <?= ($b['type'] ?? '') === $t ? 'selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?><?php if (!isset(ACADEMY_EDITOR_BLOCK_TYPES[$b['type'] ?? ''])): ?><option value="" selected><?= e((string) ($b['type'] ?? '')) ?></option><?php endif; ?></select></label>
          <label>اللغة <select name="<?= e($name) ?>[language]"><option value="" <?= !isset($b['language']) ? 'selected' : '' ?>>كلاهما</option><option value="ar" <?= ($b['language'] ?? '') === 'ar' ? 'selected' : '' ?>>عربي</option><option value="en" <?= ($b['language'] ?? '') === 'en' ? 'selected' : '' ?>>English</option></select></label>
          <label>مستوى العنوان <input type="number" min="1" max="4" name="<?= e($name) ?>[level]" value="<?= e((int) ($b['level'] ?? 2)) ?>"></label>
        </div>
        <?= $pair($name . '[text]', $b['text'] ?? null, 'النص', 4) ?>
        <?= $rowControls($name, $i + 1) ?>
      </fieldset>
    <?php endforeach; ?>
    </div>
    <template data-editor-template="blocks"><fieldset class="editor-row" data-editor-row><legend>كتلة جديدة</legend>
      <div class="row"><label>النوع <select name="blocks[__N__][type]"><?php foreach (ACADEMY_EDITOR_BLOCK_TYPES as $t => $tl): ?><option value="<?= e($t) ?>" <?= $t === 'paragraph' ? 'selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?></select></label>
      <label>اللغة <select name="blocks[__N__][language]"><option value="">كلاهما</option><option value="ar">عربي</option><option value="en">English</option></select></label>
      <label>مستوى العنوان <input type="number" min="1" max="4" name="blocks[__N__][level]" value="2"></label></div>
      <?= $pair('blocks[__N__][text]', null, 'النص', 4) ?><?= $rowControls('blocks[__N__]', 9999) ?></fieldset></template>
    <button type="button" class="quiet" data-editor-add="blocks" hidden>إضافة كتلة</button>
    <noscript><p>لإضافة كتلة دون JavaScript استخدم تحرير JSON المتقدم.</p></noscript>

  <?php elseif ($edSection === 'evidence'): $evidence = is_array($body['evidence'] ?? null) ? $body['evidence'] : []; ?>
    <p>كل دليل له معرّف ثابت. الأجزاء: عنوان (مثل «الآية» أو «التخريج») ونص، سطرًا بسطر كما في المصدر. لا يُحذف تحذير علمي موجود في النص.</p>
    <div data-editor-rows="entries">
    <?php foreach (array_values((array) ($evidence['entries'] ?? [])) as $i => $entry): if (!is_array($entry)) continue; $name = "entries[{$i}]"; ?>
      <fieldset class="editor-row" data-editor-row><legend><bdi><?= e((string) ($entry['id'] ?? '')) ?></bdi></legend>
        <input type="hidden" name="<?= e($name) ?>[id]" value="<?= e((string) ($entry['id'] ?? '')) ?>">
        <?php foreach (array_values((array) ($entry['parts'] ?? [])) as $j => $part): $pn = "{$name}[parts][{$j}]"; ?>
          <div class="editor-part"><label>العنوان <input name="<?= e($pn) ?>[label]" value="<?= e((string) ($part['label'] ?? '')) ?>" dir="auto"></label>
          <label>النص<textarea name="<?= e($pn) ?>[text]" rows="3" dir="auto"><?= e(implode("\n", array_map('strval', (array) ($part['text'] ?? [])))) ?></textarea></label>
          <input type="hidden" name="<?= e($pn) ?>[position]" value="<?= e($j + 1) ?>"></div>
        <?php endforeach; $j = count((array) ($entry['parts'] ?? [])); $pn = "{$name}[parts][{$j}]"; ?>
          <div class="editor-part"><label>جزء جديد: العنوان <input name="<?= e($pn) ?>[label]" dir="auto"></label><label>النص<textarea name="<?= e($pn) ?>[text]" rows="2" dir="auto"></textarea></label><input type="hidden" name="<?= e($pn) ?>[position]" value="<?= e($j + 1) ?>"></div>
        <?= $rowControls($name, $i + 1) ?>
      </fieldset>
    <?php endforeach; $i = count((array) ($evidence['entries'] ?? [])); ?>
      <fieldset class="editor-row"><legend>دليل جديد (يأخذ المعرّف التالي)</legend>
        <div class="editor-part"><label>العنوان <input name="entries[<?= $i ?>][parts][0][label]" dir="auto"></label><label>النص<textarea name="entries[<?= $i ?>][parts][0][text]" rows="3" dir="auto"></textarea></label><input type="hidden" name="entries[<?= $i ?>][parts][0][position]" value="1"></div>
        <input type="hidden" name="entries[<?= $i ?>][position]" value="<?= $i + 1 ?>">
      </fieldset>
    </div>

  <?php elseif ($edSection === 'research'): $evidence = is_array($body['evidence'] ?? null) ? $body['evidence'] : []; ?>
    <p>الدراسات والبحث المرتبط بالدرس، وملاحظات الأدلة. سجل المصادر معروض للقراءة.</p>
    <div data-editor-rows="studies">
    <?php foreach (array_values((array) ($evidence['studies'] ?? [])) as $i => $s): if (!is_array($s)) continue; $name = "studies[{$i}]"; ?>
      <fieldset class="editor-row" data-editor-row><legend><bdi><?= e((string) ($s['id'] ?? '')) ?></bdi></legend>
        <input type="hidden" name="<?= e($name) ?>[id]" value="<?= e((string) ($s['id'] ?? '')) ?>">
        <label>العنوان <input name="<?= e($name) ?>[heading]" value="<?= e((string) ($s['heading'] ?? '')) ?>" dir="auto"></label>
        <label>النص<textarea name="<?= e($name) ?>[text]" rows="5" dir="auto"><?= e(implode("\n", array_map('strval', (array) ($s['text'] ?? [])))) ?></textarea></label>
        <?= $rowControls($name, $i + 1) ?>
      </fieldset>
    <?php endforeach; $i = count((array) ($evidence['studies'] ?? [])); ?>
      <fieldset class="editor-row"><legend>دراسة جديدة</legend><label>العنوان <input name="studies[<?= $i ?>][heading]" dir="auto"></label><label>النص<textarea name="studies[<?= $i ?>][text]" rows="4" dir="auto"></textarea></label><input type="hidden" name="studies[<?= $i ?>][position]" value="<?= $i + 1 ?>"></fieldset>
    </div>
    <label>ملاحظات الأدلة (سطر لكل ملاحظة)<textarea name="notes" rows="3" dir="auto"><?= e(implode("\n", array_map(static fn ($n): string => is_string($n) ? $n : json_encode($n, JSON_UNESCAPED_UNICODE), (array) ($evidence['notes'] ?? [])))) ?></textarea></label>
    <?php if (!empty($evidence['register'])): ?><details><summary>سجل المصادر (للقراءة)</summary><pre dir="auto"><?= e(json_encode($evidence['register'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre></details><?php endif; ?>

  <?php elseif ($edSection === 'quiz'): $quiz = $bundle['quiz']['body'] ?? []; ?>
    <label>درجة النجاح (عدد الإجابات الصحيحة) <input type="number" min="1" name="passMark" value="<?= e((string) ($quiz['passMark'] ?? '')) ?>"></label>
    <div data-editor-rows="questions">
    <?php $i = 0; foreach ($bundle['questions'] as $qid => $qr): $q = $qr['body']; $name = "questions[{$i}]"; ?>
      <fieldset class="editor-row" data-editor-row><legend><bdi><?= e($qid) ?></bdi> · <?= e((string) ($q['type'] ?? '')) ?></legend>
        <input type="hidden" name="<?= e($name) ?>[id]" value="<?= e($qid) ?>">
        <?= $pair($name . '[prompt]', $q['prompt'] ?? null, 'السؤال', 2, true) ?>
        <?php if (in_array($q['type'] ?? '', ['multiple_choice', 'true_false', 'scenario'], true)): ?>
          <?php foreach (array_values((array) ($q['options'] ?? [])) as $j => $o): $on = "{$name}[options][{$j}]"; ?>
            <div class="editor-option"><input type="hidden" name="<?= e($on) ?>[id]" value="<?= e((string) ($o['id'] ?? '')) ?>"><input type="hidden" name="<?= e($on) ?>[position]" value="<?= $j + 1 ?>">
              <label><input type="radio" name="<?= e($name) ?>[answer]" value="<?= e((string) ($o['id'] ?? '')) ?>" <?= ($q['answer'] ?? null) === ($o['id'] ?? '') ? 'checked' : '' ?>> الإجابة الصحيحة <bdi><?= e((string) ($o['id'] ?? '')) ?></bdi></label>
              <?= $pair($on . '[text]', $o['text'] ?? null, 'الخيار', 1) ?></div>
          <?php endforeach; $j = count((array) ($q['options'] ?? [])); ?>
          <div class="editor-option"><input type="hidden" name="<?= e($name) ?>[options][<?= $j ?>][position]" value="<?= $j + 1 ?>"><?= $pair("{$name}[options][{$j}][text]", null, 'خيار جديد', 1) ?></div>
        <?php else: ?><p>هذا النوع يُحرَّر من تحرير JSON المتقدم؛ هنا نص السؤال والتغذية الراجعة.</p><?php endif; ?>
        <?= $pair($name . '[feedback][correct]', $q['feedback']['correct'] ?? null, 'تغذية الإجابة الصحيحة', 2) ?>
        <?= $pair($name . '[feedback][incorrect]', $q['feedback']['incorrect'] ?? null, 'تغذية الإجابة الخاطئة', 2) ?>
        <?= $rowControls($name, $i + 1) ?>
        <p>«حذف عند الحفظ» يُخرج السؤال من الاختبار ولا يحذف سجله.</p>
      </fieldset>
    <?php $i++; endforeach; ?>
      <fieldset class="editor-row"><legend>سؤال جديد (اختيار من متعدد، يأخذ المعرّف التالي)</legend>
        <input type="hidden" name="questions[<?= $i ?>][position]" value="<?= $i + 1 ?>">
        <?= $pair("questions[{$i}][prompt]", null, 'السؤال', 2) ?>
        <?php for ($j = 0; $j < 4; $j++): ?><div class="editor-option"><input type="hidden" name="questions[<?= $i ?>][options][<?= $j ?>][position]" value="<?= $j + 1 ?>"><label><input type="radio" name="questions[<?= $i ?>][answer]" value="<?= e(sprintf('O%02d', $j + 1)) ?>"> الإجابة الصحيحة</label><?= $pair("questions[{$i}][options][{$j}][text]", null, 'خيار ' . ($j + 1), 1) ?></div><?php endfor; ?>
      </fieldset>
    </div>

  <?php elseif ($edSection === 'cards'): ?>
    <div data-editor-rows="cards">
    <?php foreach ($bundle['cards'] as $i => $c): $name = "cards[{$i}]"; ?>
      <fieldset class="editor-row" data-editor-row><legend><bdi><?= e($c['id']) ?></bdi> <?= $badge($c['status']) ?></legend>
        <input type="hidden" name="<?= e($name) ?>[id]" value="<?= e($c['id']) ?>"><input type="hidden" name="<?= e($name) ?>[position]" value="<?= $i + 1 ?>">
        <?= $pair($name . '[front]', $c['body']['front'] ?? null, 'الوجه', 2) ?><?= $pair($name . '[back]', $c['body']['back'] ?? null, 'الظهر', 3) ?>
      </fieldset>
    <?php endforeach; $i = count($bundle['cards']); ?>
      <fieldset class="editor-row"><legend>بطاقة جديدة</legend><input type="hidden" name="cards[<?= $i ?>][position]" value="<?= $i + 1 ?>"><?= $pair("cards[{$i}][front]", null, 'الوجه', 2) ?><?= $pair("cards[{$i}][back]", null, 'الظهر', 3) ?></fieldset>
    </div>
    <p>البطاقة تُؤرشف من صفحة السجل ولا تُحذف.</p>

  <?php elseif ($edSection === 'activities'): ?>
    <p>النشاط تدريب لا يُحتسب في شهادة. النشاط البحثي أو المفتوح لا يُصحَّح آليًا، ولا يُحوَّل إلى اختيار من متعدد. <a href="<?= e($aLink(['tab' => 'lessons', 'kind' => 'lesson', 'id' => $lessonId, 'ai_part' => 'activity']) . '#academy-ai') ?>">قراءة نشاط تعذّرت قراءته</a></p>
    <?php foreach ($bundle['activities'] as $i => $ar): $a = $ar['body']; $name = "activities[{$i}]"; ?>
      <fieldset class="editor-row"><legend><bdi><?= e($ar['id']) ?></bdi> <?= $badge($ar['status']) ?></legend>
        <input type="hidden" name="<?= e($name) ?>[id]" value="<?= e($ar['id']) ?>">
        <div class="row">
          <label>النوع <select name="<?= e($name) ?>[type]"><?php foreach (ACADEMY_ACTIVITY_TYPES as $t): ?><option <?= ($a['type'] ?? '') === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
          <label>التصحيح <select name="<?= e($name) ?>[gradingMode]"><option value="">—</option><?php foreach (ACADEMY_ACTIVITY_GRADING as $t): ?><option <?= ($a['gradingMode'] ?? '') === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
          <label>الإكمال <select name="<?= e($name) ?>[completionMode]"><option value="">—</option><?php foreach (ACADEMY_ACTIVITY_COMPLETION as $t): ?><option <?= ($a['completionMode'] ?? '') === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
        </div>
        <?php if (!empty($a['declaredType'])): ?><p>المصدر يصف النشاط بأنه <bdi><?= e($a['declaredType']) ?></bdi> دون مفتاح؛ يبقى مفتوحًا حتى يُضاف المفتاح من المصدر.</p><?php endif; ?>
        <?= $pair($name . '[title]', $a['title'] ?? null, 'العنوان', 1) ?><?= $pair($name . '[instructions]', $a['instructions'] ?? null, 'التعليمات', 2) ?><?= $pair($name . '[objective]', $a['objective'] ?? null, 'الهدف', 1) ?>
        <?php foreach (array_values((array) ($a['blocks'] ?? [])) as $j => $blk): if (!is_array($blk) || ($blk['type'] ?? '') === 'table') continue; ?><?= $pair("{$name}[blocks][{$j}]", $blk['text'] ?? null, 'نص (' . ($blk['type'] ?? '') . ')', 2) ?><?php endforeach; ?>
        <?php $prompts = array_values((array) ($a['prompts'] ?? [])); foreach ($prompts as $j => $p): $pn = "{$name}[prompts][{$j}]"; ?>
          <div class="editor-part"><input type="hidden" name="<?= e($pn) ?>[id]" value="<?= e((string) ($p['id'] ?? '')) ?>"><input type="hidden" name="<?= e($pn) ?>[position]" value="<?= $j + 1 ?>">
            <?= $pair($pn . '[text]', $p['text'] ?? null, 'سؤال ' . ($p['id'] ?? ''), 2) ?><?= $pair($pn . '[model]', $a['modelAnswer']['byPrompt'][$p['id'] ?? ''][0] ?? null, 'الإجابة النموذجية', 2) ?>
            <label><input type="checkbox" name="<?= e($pn) ?>[remove]" value="1"> حذف السؤال عند الحفظ</label></div>
        <?php endforeach; $j = count($prompts); ?>
          <div class="editor-part"><input type="hidden" name="<?= e($name) ?>[prompts][<?= $j ?>][position]" value="<?= $j + 1 ?>"><?= $pair("{$name}[prompts][{$j}][text]", null, 'سؤال جديد', 2) ?><?= $pair("{$name}[prompts][{$j}][model]", null, 'الإجابة النموذجية', 2) ?></div>
        <?php if (!empty($a['items'])): $targets = !empty($a['categories']) ? $a['categories'] : $a['items']; ?>
          <h3>العناصر والمفتاح</h3>
          <?php foreach ((array) $a['items'] as $it): if (!is_array($it)) continue; ?>
            <div class="editor-part"><?= $pair("{$name}[items][" . ($it['id'] ?? '') . ']', $it['text'] ?? null, 'العنصر ' . ($it['id'] ?? ''), 1) ?>
            <label>يطابق <select name="<?= e($name) ?>[key][<?= e((string) ($it['id'] ?? '')) ?>]"><option value="">— بلا مفتاح —</option><?php foreach ((array) $targets as $t): if (!is_array($t)) continue; ?><option value="<?= e((string) ($t['id'] ?? '')) ?>" <?= in_array($t['id'] ?? '', (array) ($a['key'][$it['id'] ?? ''] ?? []), true) ? 'selected' : '' ?>><?= e(($t['id'] ?? '') . ' — ' . ($t['text']['ar'] ?? $t['text']['en'] ?? '')) ?></option><?php endforeach; ?></select></label></div>
          <?php endforeach; ?>
          <?php foreach ((array) ($a['categories'] ?? []) as $ct): if (!is_array($ct)) continue; ?><?= $pair("{$name}[categories][" . ($ct['id'] ?? '') . ']', $ct['text'] ?? null, 'المجموعة ' . ($ct['id'] ?? ''), 1) ?><?php endforeach; ?>
        <?php endif; ?>
      </fieldset>
    <?php endforeach; $i = count($bundle['activities']); ?>
      <fieldset class="editor-row"><legend>نشاط جديد (سؤال مفتوح، بلا تصحيح آلي)</legend>
        <?= $pair("activities[{$i}][title]", null, 'العنوان', 1) ?><?= $pair("activities[{$i}][instructions]", null, 'التعليمات', 2) ?>
        <input type="hidden" name="activities[<?= $i ?>][prompts][0][position]" value="1"><?= $pair("activities[{$i}][prompts][0][text]", null, 'السؤال', 2) ?><?= $pair("activities[{$i}][prompts][0][model]", null, 'الإجابة النموذجية', 2) ?>
      </fieldset>
  <?php endif; ?>

  </fieldset>
  <?php if ($canSave): ?>
    <div class="row editor-actions"><button class="primary">حفظ كمسودة</button> <span data-editor-dirty hidden>تغييرات غير محفوظة</span></div>
  <?php endif; ?>
</form>
<?php endif; ?>
<?php endif; ?>
