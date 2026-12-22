<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

/*
 * The preview of an Academy publish / unpublish / archive / restore, shown in place at the top of the page. The
 * confirmation is a server-side, single-use token bound to what is on this screen; the checkbox alone does nothing.
 */
$lcPreview = is_array($academyPreview ?? null) && isset($academyPreview['lifecycle']) ? $academyPreview['lifecycle'] : null;
if ($lcPreview !== null):
    $lcRequest = $lcPreview['request'];
    $lcSim = $lcPreview['simulation'];
    $lcLabels = ['starts_listing' => 'يبدأ بالظهور للمتعلمين', 'stops_listing' => 'يتوقف عن الظهور', 'changes_revision' => 'تتغير النسخة المنشورة'];
    $lcActionName = ['publish' => 'academy_publish', 'publish_lessons' => 'academy_publish', 'unpublish' => 'academy_unpublish', 'restore' => 'academy_restore', 'archive' => 'academy_archive'][$lcRequest['mode']];
    ?>
<section class="panel" id="lifecycle-preview" aria-labelledby="lifecycle-preview-title">
  <h2 id="lifecycle-preview-title">معاينة قبل التنفيذ — لم يتغيّر شيء بعد</h2>
  <?php if (!$lcSim['ok']): ?>
    <p role="alert"><strong>لا يمكن المتابعة:</strong></p>
    <ul><?php foreach ($lcSim['errors'] as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?php foreach ($lcSim['notes'] as $note): ?><p role="note"><?= e($note) ?></p><?php endforeach; ?>
  <?php if ($lcSim['changes'] !== []): ?>
    <ul><?php foreach ($lcSim['changes'] as $key => $change): ?>
      <li><bdi><?= e($key) ?></bdi> — <?= e($lcLabels[$change['change']] ?? $change['change']) ?><?= $change['after'] !== null ? ' (النسخة ' . e((string) $change['after']['revision']) . ')' : '' ?></li>
    <?php endforeach; ?></ul>
  <?php endif; ?>
  <?php if ($lcSim['dependents'] !== []): ?>
    <p role="note">تنبيه: وحدات منشورة في المنهج تذكر هذه الدروس: <bdi><?= e(implode('، ', $lcSim['dependents'])) ?></bdi>.</p>
  <?php endif; ?>
  <div class="row"><span>لا يُحذف أي سجل ولا تُمس نتائج المتعلمين وتقدمهم وشهاداتهم من الخادم</span><strong>✔</strong></div>
  <p>هذه محاكاة على الخادم تنفّذ الإجراء الحقيقي ثم تتراجع، ولا تدّعي تطابق شاشات Flutter. التأكيد لمرة واحدة، ينتهي بعد 15 دقيقة، ويبطل إن تغيّر المحتوى أو الأصول أو التبعيات أو النسخة الحية بعدها.</p>
  <?php m4ScreenButton(['kind' => 'lifecycle', 'request' => $lcRequest]); ?>
  <?php m4PreviewBlockedNotice($lcPreview['publication'] ?? null); ?>
  <?php if ($lcPreview['confirmation'] !== null): ?>
    <form method="post"><?php controls($lcActionName); ?>
      <input type="hidden" name="kind" value="<?= e($lcRequest['kind']) ?>"><input type="hidden" name="id" value="<?= e($lcRequest['id']) ?>">
      <input type="hidden" name="revision" value="<?= e((string) ($lcRequest['revision'] ?? '')) ?>"><input type="hidden" name="reason" value="<?= e($lcRequest['reason']) ?>">
      <?php foreach ($lcRequest['selected'] as $value): ?><input type="hidden" name="selected_lessons[]" value="<?= e($value) ?>"><?php endforeach; ?>
      <input type="hidden" name="token" value="<?= e($lcPreview['confirmation']['token']) ?>">
      <label><input type="checkbox" name="academy_confirm" value="yes" required> راجعت المعاينة وأؤكد التنفيذ</label>
      <button class="primary">تنفيذ</button>
    </form>
    <form method="post"><?php controls('academy_preview_cancel'); ?><input type="hidden" name="token" value="<?= e($lcPreview['confirmation']['token']) ?>"><button class="quiet">إلغاء دون أي تغيير</button></form>
  <?php endif; ?>
</section>
<?php endif; ?>
