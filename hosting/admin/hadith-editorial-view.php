<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

$editorialId = is_string($_GET['id'] ?? null) && hadithStableId($_GET['id']) ? $_GET['id'] : null;
$editorialItem = $editorialId === null ? null : hadithItem($db, 'hadith', $editorialId);
$preview = $hadithEditorialPreview ?? null;
$sample = ['items' => []];
if ($editorialItem !== null) {
    $saved = hadithLatestBody($db, 'hadith', $editorialId) ?? [];
    $sample['items'][] = ['hadithId' => $editorialId, 'expectedRevision' => (int) $editorialItem['revision']]
        + hadithEditorialFields($saved) + array_fill_keys(HADITH_EDITORIAL_FIELDS, []);
}
?>
<section class="panel">
  <h2>البيانات التحريرية للأحاديث</h2>
  <p>أضف حديثًا واحدًا أو مجموعة أحاديث. الحقول المرسلة تستبدل القوائم التحريرية المحددة. ترك الحقل خارج الطلب يحفظه كما هو. المعاينة ثم الحفظ ينشئان مسودات فقط.</p>
  <?php if ($editorialItem !== null): ?>
    <?php $reviews = array_filter(hadithReviewList($db, ['hadithId' => $editorialId, 'rightsStatus' => 'permitted'], 50)['items'],
        static fn (array $review): bool => in_array($review['status'], ['approved', 'resolved'], true)); ?>
    <?php if ($reviews): ?><h3>المراجعات المعتمدة ذات الحقوق المسموحة</h3>
      <p>حدّد المراجعات التي تستند إليها الإضافات المؤلفة يدويًا، أو أدرج معرّفاتها في <code>reviewIds</code>. أضف المصدر والإحالة لكل إضافة.</p>
      <?php foreach ($reviews as $review):
          $detail = hadithReviewDetail($db, $review['id'], 1, false);
          if (!$detail['target']['current'] || !$detail['rightsBasisCurrent']) continue; ?>
        <details><summary><bdi><?= e($review['fieldPath'] . ' · ' . $review['id']) ?></bdi></summary>
          <label><input type="checkbox" form="hadith-annotation-draft" name="editorial_reviews[]" value="<?= e($review['id'] . '|' . $review['reviewRevision']) ?>"> الاستناد إلى هذه المراجعة</label>
          <p lang="ar" dir="rtl"><?= nl2br(e($detail['suggestedText']['ar'])) ?></p>
          <p lang="en" dir="ltr"><?= nl2br(e($detail['suggestedText']['en'])) ?></p>
        </details>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php endif; ?>
  <form method="post" id="hadith-annotation-draft"><?php controls('hadith_editorial_preview'); ?>
    <input name="editorial_hadith" type="hidden" value="<?= e($editorialId ?? '') ?>">
    <label>السجل أو الدفعة (JSON)<textarea name="editorial_payload" rows="16" dir="ltr" spellcheck="false" required><?= e(($_POST['action'] ?? '') === 'hadith_editorial_preview' ? (string) ($_POST['editorial_payload'] ?? '') : $pretty($sample)) ?></textarea></label>
    <button>معاينة البيانات التحريرية</button>
  </form>
</section>
<?php if ($preview !== null): ?><section class="panel">
  <h2>معاينة قبل حفظ المسودة</h2>
  <?php foreach ($preview['plan'] as $id => $row): ?>
    <h3><bdi><?= e($id) ?> · r<?= e($row['revision']) ?></bdi></h3>
    <div class="row"><div><h4>قبل</h4><pre dir="ltr"><?= e($pretty($row['before'])) ?></pre></div>
      <div><h4>بعد</h4><pre dir="ltr"><?= e($pretty($row['after'])) ?></pre></div></div>
    <?php if ($row['reviews'] !== []): ?><p>المقترحات المختارة: <bdi><?= e(implode(', ', array_keys($row['reviews']))) ?></bdi></p><?php endif; ?>
  <?php endforeach; ?>
  <form method="post"><?php controls('hadith_editorial_commit'); ?>
    <input type="hidden" name="editorial_token" value="<?= e($preview['token']) ?>">
    <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكد حفظ المسودات المعاينة</label>
    <button class="primary">حفظ المسودات</button>
  </form>
</section><?php endif; ?>
