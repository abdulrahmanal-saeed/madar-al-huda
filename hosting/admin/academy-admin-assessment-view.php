<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

/*
 * Assessment settings and certificate templates (M4-02 / REQ-046, REQ-048, REQ-049), at the top of the exams tab.
 * Only what every shipped reader already understands is editable: a pass mark. Attempt limits and new prerequisite
 * kinds are not offered because no reader applies them yet.
 */
$asPreview = is_array($academyPreview ?? null) && isset($academyPreview['assessment']) ? $academyPreview['assessment'] : null;
$ctPreview = is_array($academyPreview ?? null) && isset($academyPreview['certificate']) ? $academyPreview['certificate'] : null;
$asTick = static fn (bool $ok): string => $ok ? '✔' : '✘';
$asRows = [];
foreach ($db->query("SELECT kind, id, revision, published_revision FROM academy_items WHERE kind IN ('quiz','exam') AND (published_revision IS NULL OR revision <> published_revision) ORDER BY kind, id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $asRows[] = academyAssessmentCurrent($db, (string) $row['kind'], (string) $row['id']);
}
$asProblems = academyAssessmentAudit($db);
$ctPublished = academyCertificateByStatus($db, 'published');
$ctDraft = academyCertificateByStatus($db, 'draft');
?>
<section class="panel" id="assessment-settings">
  <h2>إعدادات الاختبارات والتدرّج</h2>
  <p>المتاح للتعديل هنا ما تفهمه كل نسخ التطبيق المثبتة: درجة النجاح في اختبار الدرس والامتحان. حد المحاولات وشروط مسبقة جديدة لا يقرؤها أي إصدار حاليًا فلا تُعرض. كل تغيير مسودة خاصة حتى تعاين وتؤكد. نتائج المتعلمين المحفوظة لا تُعاد، والمحاولة المفتوحة تكمل بالقواعد التي بدأت بها.</p>
  <?php if ($asProblems !== []): ?>
    <p><strong>مراجع تحتاج إصلاحًا (<bdi><?= e(count($asProblems)) ?></bdi>):</strong></p>
    <ul><?php foreach (array_slice($asProblems, 0, 10) as $problem): ?><li><bdi><?= e($problem['id']) ?></bdi> — <?= e($problem['problem']) ?></li><?php endforeach; ?></ul>
  <?php else: ?><p>كل المراجع بين الاختبارات والأسئلة سليمة ✔</p><?php endif; ?>

  <?php if ($asPreview !== null): $sim = $asPreview['simulation']; ?>
    <h3>معاينة نشر <bdi><?= e($asPreview['id']) ?></bdi></h3>
    <?php if ($sim['errors'] !== []): ?><p><strong>لا يمكن المتابعة:</strong></p><ul><?php foreach ($sim['errors'] as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if ($sim['effect'] !== null): $fx = $sim['effect']; ?>
      <div class="row"><span>درجة النجاح الحالية ← الجديدة</span><strong><bdi><?= e($fx['live'] ?? '—') ?> ← <?= e($fx['draft']) ?></bdi> من <bdi><?= e($fx['total']) ?></bdi></strong></div>
      <div class="row"><span>درجات يتغير حكمها عند محاولة جديدة</span><strong><bdi><?= e(implode('، ', $fx['changed']) ?: '—') ?></bdi></strong></div>
    <?php endif; ?>
    <div class="row"><span>نتائج المتعلمين المحفوظة لا تُعاد</span><strong><?= e($asTick(!$sim['learners']['storedResultsRewritten'])) ?></strong></div>
    <div class="row"><span>المحاولات المفتوحة تحتفظ بقواعدها</span><strong><?= e($asTick((bool) $sim['learners']['openExamAttemptsKeepTheirRevision'])) ?></strong></div>
    <div class="row"><span>المسارات المنجزة سابقًا تبقى منجزة</span><strong><?= e($asTick((bool) $sim['learners']['clearedTracksStayCleared'])) ?></strong></div>
    <details><summary>ما يراه الطالب (<bdi><?= e(count($sim['studentView']['questions'])) ?></bdi> سؤال، بلا إجابات)</summary>
      <ol><?php foreach ($sim['studentView']['questions'] as $question): ?><li><bdi><?= e($question['id']) ?></bdi> · <?= e((string) ($question['prompt']['ar'] ?? '')) ?></li><?php endforeach; ?></ol></details>
    <p>هذه محاكاة على الخادم بدرجات اصطناعية، ولا تدّعي تطابق شاشات Flutter.</p>
    <?php m4ScreenButton(['kind' => 'assessment', 'of' => $asPreview['kind'], 'id' => $asPreview['id']]); ?>
    <?php m4PreviewBlockedNotice($asPreview['publication'] ?? null); ?>
    <?php if ($asPreview['confirmation'] !== null): ?>
      <form method="post"><?php controls('academy_assessment_publish'); ?>
        <input type="hidden" name="kind" value="<?= e($asPreview['kind']) ?>"><input type="hidden" name="id" value="<?= e($asPreview['id']) ?>"><input type="hidden" name="token" value="<?= e($asPreview['confirmation']['token']) ?>">
        <label><input type="checkbox" name="academy_confirm" value="yes" required> راجعت المعاينة وأؤكد النشر. التأكيد لمرة واحدة ويبطل إن تغيّر أي شيء.</label>
        <button class="primary">نشر</button></form>
      <form method="post"><?php controls('academy_preview_cancel'); ?><input type="hidden" name="token" value="<?= e($asPreview['confirmation']['token']) ?>"><button class="quiet">إلغاء دون أي أثر</button></form>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($isOwner): ?>
    <h3>تغيير درجة النجاح (مسودة)</h3>
    <form method="post"><?php controls('academy_assessment_passmark'); ?>
      <label>النوع <select name="kind"><option value="quiz">اختبار درس</option><option value="exam">امتحان</option></select></label>
      <label>المعرّف <input name="id" dir="ltr" required placeholder="FND-AQD-01-QUIZ" pattern="[A-Za-z0-9-]{3,40}"></label>
      <label>مراجعة السجل الحالية <input name="base_revision" type="number" min="1" required></label>
      <label>درجة النجاح الجديدة <input name="pass_mark" type="number" min="1" required></label>
      <button class="primary">حفظ كمسودة</button></form>
    <h3>العودة إلى مراجعة سابقة (مسودة جديدة)</h3>
    <form method="post"><?php controls('academy_assessment_rollback'); ?>
      <label>النوع <select name="kind"><option value="quiz">اختبار درس</option><option value="exam">امتحان</option></select></label>
      <label>المعرّف <input name="id" dir="ltr" required pattern="[A-Za-z0-9-]{3,40}"></label>
      <label>مراجعة السجل الحالية <input name="base_revision" type="number" min="1" required></label>
      <label>العودة إلى مراجعة منشورة سابقًا <input name="to_revision" type="number" min="1" required></label>
      <button class="quiet">إنشاء مسودة</button></form>
    <?php if ($asRows !== []): ?>
      <h3>مسودات تنتظر المعاينة</h3>
      <?php foreach ($asRows as $row): ?>
        <div class="row"><span><bdi><?= e($row['id']) ?></bdi> · مراجعة <bdi><?= e($row['revision']) ?></bdi> · النجاح <bdi><?= e($row['passMark'] ?? '—') ?></bdi> (المنشور <bdi><?= e($row['liveMark'] ?? '—') ?></bdi>)</span>
          <form method="post" style="display:inline"><?php controls('academy_assessment_preview'); ?><input type="hidden" name="kind" value="<?= e($row['kind']) ?>"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button class="primary">معاينة</button></form></div>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php endif; ?>
</section>

<section class="panel" id="certificate-template">
  <h2>قالب الشهادة</h2>
  <p>القالب يغيّر العنوان وجملة الإتمام فقط، بالحقول المعروفة <bdi>{scope} {date} {id}</bdi>. لا يحمل اسم المتعلم (يبقى على جهازه ولا يُرسل)، ولا يغيّر التنبيه الثابت، ولا يضيف روابط. شروط الاستحقاق هي القواعد القائمة نفسها (اختبار المسار أو ختام المستوى أو ختام الأكاديمية)، وأي معيار آخر يحتاج إصدارًا أحدث. لا يقرأ أي إصدار تطبيق القوالب حتى الآن، فالنشر لا يغيّر ما يراه المتعلم قبل إصدار لاحق.</p>
  <div class="row"><span>القالب المنشور</span><strong><?= $ctPublished === null ? 'صياغة التطبيق نفسها' : '<bdi>' . e($ctPublished['version']) . '</bdi>' ?></strong></div>
  <?php if ($ctPreview !== null): $sim = $ctPreview['simulation']; $isPublish = $ctPreview['action'] === 'publish'; ?>
    <h3>معاينة <?= $isPublish ? 'النشر' : 'السحب' ?></h3>
    <?php if ($sim['errors'] !== []): ?><ul><?php foreach ($sim['errors'] as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php foreach (['before' => 'قبل', 'after' => 'بعد'] as $side => $sideLabel): ?>
      <h4><?= e($sideLabel) ?></h4>
      <?php foreach (($sim[$side] ?? []) as $kind => $langs): ?>
        <div class="row"><span><bdi><?= e($kind) ?></bdi></span><strong dir="rtl"><?= e($langs['ar']['title']) ?> · <?= e($langs['ar']['line']) ?></strong><strong dir="ltr"><?= e($langs['en']['title']) ?> · <?= e($langs['en']['line']) ?></strong></div>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <p><?= e($sim['disclaimer'] ?? '') ?> · <?= e($sim['name'] ?? '') ?></p>
    <?php m4ScreenButton(['kind' => 'certificate', 'version' => $ctPreview['version'], 'action' => $ctPreview['action'], 'start' => '/academy']); ?>
    <?php m4PreviewBlockedNotice($ctPreview['publication'] ?? null); ?>
    <?php if ($ctPreview['confirmation'] !== null): ?>
      <form method="post"><?php controls($isPublish ? 'academy_certificate_publish' : 'academy_certificate_withdraw'); ?>
        <input type="hidden" name="version" value="<?= e($ctPreview['version']) ?>"><input type="hidden" name="token" value="<?= e($ctPreview['confirmation']['token']) ?>">
        <label><input type="checkbox" name="academy_confirm" value="yes" required> راجعت المعاينة وأؤكد.</label><button class="primary"><?= $isPublish ? 'نشر' : 'سحب' ?></button></form>
      <form method="post"><?php controls('academy_preview_cancel'); ?><input type="hidden" name="token" value="<?= e($ctPreview['confirmation']['token']) ?>"><button class="quiet">إلغاء دون أي أثر</button></form>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($isOwner): ?>
    <?php if ($ctDraft === null): ?>
      <form method="post"><?php controls('academy_certificate_draft'); ?><button class="primary">فتح مسودة قالب</button></form>
    <?php else: $ctBody = academyCertificateBody($ctDraft); ?>
      <form method="post"><?php controls('academy_certificate_save'); ?>
        <input type="hidden" name="version" value="<?= e($ctDraft['version']) ?>"><input type="hidden" name="base_revision" value="<?= e($ctDraft['revision']) ?>">
        <label>العنوان بالعربية <input name="title_ar" lang="ar" dir="rtl" maxlength="120" required value="<?= e($ctBody['title']['ar']) ?>"></label>
        <label>العنوان بالإنجليزية <input name="title_en" lang="en" dir="ltr" maxlength="120" required value="<?= e($ctBody['title']['en']) ?>"></label>
        <label>جملة الإتمام بالعربية (اختياري) <input name="line_ar" lang="ar" dir="rtl" maxlength="120" value="<?= e($ctBody['line']['ar']) ?>"></label>
        <label>جملة الإتمام بالإنجليزية (اختياري) <input name="line_en" lang="en" dir="ltr" maxlength="120" value="<?= e($ctBody['line']['en']) ?>"></label>
        <button class="primary">حفظ في المسودة</button></form>
      <div class="row">
        <form method="post"><?php controls('academy_certificate_preview'); ?><input type="hidden" name="version" value="<?= e($ctDraft['version']) ?>"><input type="hidden" name="preview_action" value="publish"><button class="primary">معاينة النشر</button></form>
        <form method="post"><?php controls('academy_certificate_discard'); ?><input type="hidden" name="version" value="<?= e($ctDraft['version']) ?>"><input type="hidden" name="base_revision" value="<?= e($ctDraft['revision']) ?>"><label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد إلغاء المسودة</label><button class="quiet">إلغاء المسودة</button></form>
      </div>
    <?php endif; ?>
    <?php if ($ctPublished !== null): ?>
      <form method="post"><?php controls('academy_certificate_preview'); ?><input type="hidden" name="version" value="<?= e($ctPublished['version']) ?>"><input type="hidden" name="preview_action" value="withdraw"><button class="quiet">معاينة سحب القالب المنشور</button></form>
    <?php endif; ?>
  <?php endif; ?>
</section>
