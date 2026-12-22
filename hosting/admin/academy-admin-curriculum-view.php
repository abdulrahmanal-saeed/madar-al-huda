<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

/*
 * The versioned curriculum panel (M4-01 / REQ-044), shown at the top of the curriculum tab.
 * The tree below it stays exactly as it was: it is the required path every installed app uses.
 */
$curPublished = academyCurriculumPublished($db);
$curDraft = academyCurriculumDraft($db);
$curPreview = is_array($academyPreview ?? null) && isset($academyPreview['curriculum']) ? $academyPreview['curriculum'] : null;
$curCore = academyCurriculumCore($db);
$curCoreLessons = 0;
foreach ($curCore as $curTracks) foreach ($curTracks as $curLessons) $curCoreLessons += count($curLessons);
$curTick = static fn (bool $ok): string => $ok ? '✔' : '✘';
$curUnitLine = static function (array $unit): string {
    return $unit['key'] . ' · ' . $unit['level'] . '-' . $unit['track'] . ' · ' . count($unit['lessons']) . ' درس'
        . ($unit['requires'] !== [] ? ' · يتطلب ' . implode('، ', $unit['requires']) : '');
};
?>
<section class="panel" id="curriculum-versions">
  <h2>نسخ المنهج والوحدات الاختيارية</h2>
  <p>المسار المطلوب (الشجرة أدناه) يقرؤه كل تطبيق مثبّت ولا يتغير من هنا. الوحدة الاختيارية مجموعة دروس جديدة مرقمة من 100 فأكثر، لا تُغلق ولا تفتح أي درس موجود، ولا يراها التطبيق الحالي. كل تغيير يبقى مسودة خاصة حتى تعاين وتؤكد، ولا يظهر في أي مسار عام.</p>
  <div class="row"><span>الدروس المطلوبة المنشورة</span><strong><bdi><?= e($curCoreLessons) ?></bdi></strong></div>
  <div class="row"><span>النسخة المنشورة</span><strong><?= $curPublished === null ? 'لا شيء منشور' : '<bdi>' . e($curPublished['version']) . '</bdi> · ' . e(count(academyCurriculumUnits($curPublished))) . ' وحدة' ?></strong></div>
  <div class="row"><span>المسودة المفتوحة</span><strong><?= $curDraft === null ? '—' : '<bdi>' . e($curDraft['version']) . '</bdi> · مراجعة <bdi>' . e($curDraft['revision']) . '</bdi>' ?></strong></div>
</section>

<?php if ($curPreview !== null): $sim = $curPreview['simulation']; $isPublish = $curPreview['action'] === 'publish'; ?>
<section class="panel" id="curriculum-preview">
  <h2>معاينة <?= $isPublish ? 'النشر' : 'السحب' ?> · النسخة <bdi><?= e($curPreview['version']) ?></bdi></h2>
  <p>هذه محاكاة على الخادم بمتعلم جديد ومتعلم متقدم اصطناعيين. لا تقرأ تقدم أي مستخدم حقيقي ولا تكتب شيئًا. لا تدّعي تطابق شاشات Flutter: تطابقها يُختبر في اختبارات التطبيق، وقارئ يفهم الوحدات يحتاج إصدارًا لاحقًا.</p>
  <?php if (($sim['errors'] ?? []) !== []): ?>
    <p><strong>لا يمكن المتابعة:</strong></p><ul><?php foreach ($sim['errors'] as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?php if ($isPublish): ?>
    <div class="row"><span>ما يقرؤه التطبيق الحالي لا يتغير عند النشر</span><strong><?= e($curTick((bool) $sim['legacyUnchangedByPublish'])) ?></strong></div>
    <div class="row"><span>… ولا عند السحب</span><strong><?= e($curTick((bool) $sim['legacyUnchangedByWithdraw'])) ?></strong></div>
    <div class="row"><span>المسار المطلوب ومتعلم جديد ومتقدم دون تغيير</span><strong><?= e($curTick((bool) $sim['requiredPathUnchanged'])) ?></strong></div>
    <div class="row"><span>أُعيد كل شيء بعد المحاكاة</span><strong><?= e($curTick((bool) $sim['rolledBack'])) ?></strong></div>
    <div class="row"><span>أُضيفت</span><strong><?= e(implode('، ', $curPreview['diff']['added']) ?: '—') ?></strong></div>
    <div class="row"><span>تغيّرت</span><strong><?= e(implode('، ', $curPreview['diff']['changed']) ?: '—') ?></strong></div>
    <div class="row"><span>أُزيلت</span><strong><?= e(implode('، ', $curPreview['diff']['removed']) ?: '—') ?></strong></div>
    <div class="row"><span>القرّاء المستبعدون</span><strong><?= e(implode('؛ ', $curPreview['diff']['excludedReaders'])) ?></strong></div>
    <details><summary>ما سيستلمه قارئ يفهم الوحدات (معرّفات ونسخ مثبّتة، بلا نصوص)</summary><pre dir="ltr"><?= e(json_encode($sim['projection'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre></details>
  <?php else: ?>
    <div class="row"><span>ستختفي</span><strong><?= e(implode('، ', $curPreview['diff']['removed']) ?: '—') ?></strong></div>
    <p><?= e($sim['note'] ?? '') ?></p>
  <?php endif; ?>
  <?php m4ScreenButton(['kind' => 'curriculum', 'version' => $curPreview['version'], 'action' => $isPublish ? 'publish' : 'withdraw']); ?>
  <?php m4PreviewBlockedNotice($curPreview['publication'] ?? null); ?>
  <?php if ($curPreview['confirmation'] !== null): ?>
    <form method="post">
      <?php controls($isPublish ? 'academy_curriculum_publish' : 'academy_curriculum_withdraw'); ?>
      <input type="hidden" name="version" value="<?= e($curPreview['version']) ?>"><input type="hidden" name="token" value="<?= e($curPreview['confirmation']['token']) ?>">
      <label><input type="checkbox" name="academy_confirm" value="yes" required> راجعت المعاينة وأؤكد <?= $isPublish ? 'نشر' : 'سحب' ?> هذه النسخة. التأكيد صالح لمرة واحدة ولمدة قصيرة ويبطل إن تغيّر أي شيء.</label>
      <button class="primary"><?= $isPublish ? 'نشر' : 'سحب' ?></button>
    </form>
    <form method="post"><?php controls('academy_curriculum_cancel'); ?><input type="hidden" name="token" value="<?= e($curPreview['confirmation']['token']) ?>"><button class="quiet">إلغاء دون أي أثر</button></form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($isOwner): ?>
<section class="panel" id="curriculum-draft">
  <h2>مسودة المنهج</h2>
  <?php if ($curDraft === null): ?>
    <p>لا مسودة مفتوحة. تبدأ المسودة من النسخة المنشورة (أو من لا شيء) ولا تغيّر شيئًا حيًا.</p>
    <form method="post"><?php controls('academy_curriculum_draft'); ?><button class="primary">فتح مسودة</button></form>
  <?php else: $draftUnits = academyCurriculumUnits($curDraft); $draftErrors = academyCurriculumErrors($db, $draftUnits); ?>
    <?php foreach ($draftUnits as $unit): ?>
      <div class="row"><span><bdi><?= e($curUnitLine($unit)) ?></bdi> — <?= e($unit['title']['ar']) ?></span>
        <form method="post" style="display:inline"><?php controls('academy_curriculum_unit_remove'); ?>
          <input type="hidden" name="version" value="<?= e($curDraft['version']) ?>"><input type="hidden" name="base_revision" value="<?= e($curDraft['revision']) ?>"><input type="hidden" name="unit_key" value="<?= e($unit['key']) ?>">
          <button class="quiet">إزالة</button></form></div>
      <details><summary>دروس الوحدة</summary><ul><?php foreach ($unit['lessons'] as $lesson): ?><li><bdi><?= e($lesson['id']) ?></bdi> · نسخة مثبّتة <bdi><?= e($lesson['revision']) ?></bdi></li><?php endforeach; ?></ul></details>
    <?php endforeach; ?>
    <?php if ($draftUnits === []): ?><p>لا وحدات في المسودة بعد.</p><?php endif; ?>
    <?php if ($draftErrors !== []): ?><p><strong>مشاكل تمنع النشر:</strong></p><ul><?php foreach ($draftErrors as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul><?php endif; ?>

    <form method="post">
      <?php controls('academy_curriculum_unit_save'); ?>
      <input type="hidden" name="version" value="<?= e($curDraft['version']) ?>"><input type="hidden" name="base_revision" value="<?= e($curDraft['revision']) ?>">
      <h3>إضافة أو تعديل وحدة اختيارية</h3>
      <label>المفتاح الثابت (أحرف إنجليزية صغيرة وأرقام وشرطات، لا يُعاد استخدامه) <input name="unit_key" dir="ltr" required pattern="[a-z0-9][a-z0-9-]{2,39}"></label>
      <label>المستوى <select name="level"><?php foreach (array_keys(ACADEMY_LEVELS) as $code): ?><option><?= e($code) ?></option><?php endforeach; ?></select></label>
      <label>المادة <select name="track"><?php foreach (ACADEMY_SUBJECTS as $code): ?><option><?= e($code) ?></option><?php endforeach; ?></select></label>
      <label>العنوان بالعربية <input name="title_ar" lang="ar" dir="rtl" maxlength="120" required></label>
      <label>العنوان بالإنجليزية <input name="title_en" lang="en" dir="ltr" maxlength="120" required></label>
      <label>تأتي بعد الدرس (اختياري، درس منشور من نفس المادة) <input name="after" dir="ltr" placeholder="FND-AQD-05"></label>
      <label>تتطلب وحدات (مفاتيح مفصولة بمسافة) <input name="requires" dir="ltr"></label>
      <label>الدروس (معرّفات برقم 100 فأكثر، مسودات موجودة) <textarea name="lessons" rows="3" dir="ltr" required placeholder="FND-AQD-101 FND-AQD-102"></textarea></label>
      <button class="primary">حفظ في المسودة</button>
    </form>
    <div class="row">
      <form method="post"><?php controls('academy_curriculum_preview'); ?><input type="hidden" name="version" value="<?= e($curDraft['version']) ?>"><input type="hidden" name="preview_action" value="publish"><button class="primary">معاينة النشر</button></form>
      <form method="post"><?php controls('academy_curriculum_discard'); ?><input type="hidden" name="version" value="<?= e($curDraft['version']) ?>"><input type="hidden" name="base_revision" value="<?= e($curDraft['revision']) ?>">
        <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد إلغاء المسودة</label><button class="quiet">إلغاء المسودة</button></form>
    </div>
  <?php endif; ?>
  <?php if ($curPublished !== null): ?>
    <form method="post"><?php controls('academy_curriculum_preview'); ?><input type="hidden" name="version" value="<?= e($curPublished['version']) ?>"><input type="hidden" name="preview_action" value="withdraw"><button class="quiet">معاينة سحب النسخة المنشورة</button></form>
  <?php endif; ?>
  <details><summary>أين تُطبّق معاينة ما قبل النشر (M4-PRE)</summary>
    <?php foreach (m4PreviewCoverage() as $coverage): ?>
      <div class="row"><span><bdi><?= e($coverage['req']) ?></bdi> · <?= e($coverage['action']) ?></span><strong><?= e($coverage['status']) ?></strong></div>
    <?php endforeach; ?>
  </details>
</section>
<?php endif; ?>
