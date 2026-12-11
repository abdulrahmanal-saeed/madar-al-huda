<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$canReview) exit;
hadithReviewMigrate($db);
$archiveId = hadithStableId($selectedId) ? $selectedId : '';
$archiveBook = hadithId($_GET['book'] ?? null) ? $_GET['book'] : '';
$archivePage = max(1, min(1000000, (int) ($_GET['page'] ?? 1)));
$offset = ($archivePage - 1) * 50;
$archiveRows = $db->prepare('SELECT * FROM hadith_reviews WHERE (? = \'\' OR hadith_id = ?) ORDER BY seq DESC LIMIT 50 OFFSET ' . $offset);
$archiveRows->execute([$archiveId, $archiveId]);
$rows = $archiveRows->fetchAll(PDO::FETCH_ASSOC);
?>
<section class="panel">
  <h2>الأرشيف التحريري</h2>
  <form method="get"><input type="hidden" name="section" value="hadith_editor"><input type="hidden" name="tab" value="archive">
    <label>معرّف الحديث <input name="id" dir="ltr" value="<?= e($archiveId) ?>"></label>
    <label>معرّف الكتاب <input name="book" dir="ltr" value="<?= e($archiveBook) ?>"></label><button>عرض السجل</button>
  </form>
  <p><a href="<?= e($hLink(['hadith_review_export' => 'json', 'hadith' => $archiveId])) ?>">تصدير JSON</a> ·
    <a href="<?= e($hLink(['hadith_review_export' => 'csv', 'hadith' => $archiveId])) ?>">تصدير CSV</a></p>
  <?php if (!$rows): ?><p>لا توجد سجلات في هذه الصفحة.</p><?php endif; ?>
  <?php foreach ($rows as $row): ?>
    <details id="<?= e($row['id']) ?>"><summary><bdi><?= e($row['id']) ?></bdi> · <bdi><?= e($row['hadith_id'] . ' · ' . $row['field_path']) ?></bdi>
      · <?= adminStateChip((string) $row['status'], hadithReviewStatusLabel((string) $row['status'])) ?></summary>
      <pre dir="auto"><?= e(hadithJson(hadithReviewAuthored($row), true)) ?></pre>
      <?php foreach (hadithReviewHistory($db, $row['id']) as $event): ?>
        <details><summary><?= e($event['event']) ?> · r<?= e($event['revision']) ?> · <?= e($event['actor']) ?></summary>
          <pre dir="auto"><?= e(hadithJson($event, true)) ?></pre>
        </details>
      <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
  <?php if ($archivePage > 1): ?><a href="<?= e($hLink(['tab' => 'archive', 'id' => $archiveId, 'book' => $archiveBook, 'page' => $archivePage - 1])) ?>">السابق</a><?php endif; ?>
  <?php if (count($rows) === 50): ?><a href="<?= e($hLink(['tab' => 'archive', 'id' => $archiveId, 'book' => $archiveBook, 'page' => $archivePage + 1])) ?>">التالي</a><?php endif; ?>
  <?php if ($archiveBook !== ''): ?>
    <details><summary>سجل الكتاب</summary><pre dir="auto"><?= e(hadithJson(hadithEvents($db, 'book', $archiveBook, 200), true)) ?></pre></details>
  <?php endif; ?>
  <?php if ($archiveId !== ''): ?>
    <details><summary>الأحداث وقرارات الإصدارات</summary>
      <pre dir="auto"><?= e(hadithJson(hadithEvents($db, 'hadith', $archiveId, 200), true)) ?></pre>
    </details>
    <?php $inspections = $db->prepare('SELECT * FROM hadith_review_inspections WHERE hadith_id = ? ORDER BY field_path, checked_at'); $inspections->execute([$archiveId]); ?>
    <details><summary>فحوص الحقول</summary><pre dir="auto"><?= e(hadithJson($inspections->fetchAll(PDO::FETCH_ASSOC), true)) ?></pre></details>
  <?php endif; ?>
</section>
