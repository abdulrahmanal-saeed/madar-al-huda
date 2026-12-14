<?php
declare(strict_types=1);
require_once __DIR__ . '/relationships-public.php';

/*
 * The owner's switch for showing universal relationships to users, and a
 * read-only check of what would be shown. Turning it off hides them from the
 * app and website and changes no relationship.
 */

function relatedPublicAdminView(PDO $db, array $user): void
{
    if (($user['role'] ?? '') !== 'owner') return;
    $enabled = relatedPublicEnabled($db);
    $report = ($_GET['public_report'] ?? '') === '1' ? relatedPublicReport($db) : null;
    $number = static fn (int $value): string => e(arabicDigits((string) $value));
    ?>
    <section class="panel">
      <h2>عرض العلاقات للمستخدم / Public display</h2>
      <p>الحالة: <strong><?= $enabled ? 'مُشغّل / On' : 'متوقف / Off' ?></strong>.
        يظهر للمستخدم المنشور الصالح فقط، ولا يتأثر عرض علاقات الحديث والأكاديمية القديمة داخل صفحاتها.</p>
      <form method="post"><?php controls('relationship_public_display'); ?>
        <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
        <button<?= $enabled ? ' class="quiet"' : '' ?>><?= $enabled ? 'إيقاف العرض / Turn off' : 'تشغيل العرض / Turn on' ?></button>
      </form>
      <p><a href="./?section=relationships&amp;public_report=1">فحص ما سيظهر (قراءة فقط) / Check what would be shown</a></p>
      <?php if ($report !== null): $counts = $report['counts']; ?>
        <ul>
          <li>تظهر / Shown: <?= $number($counts['ok']) ?> (منها بلا إصدار محفوظ / without a stored revision: <?= $number($counts['unrecorded']) ?>)</li>
          <li>محجوبة لتغير إصدار المحتوى / Content revision changed: <?= $number($counts['stale']) ?></li>
          <li>محجوبة لنوع قرآني غير قانوني / Non-canonical Quran type: <?= $number($counts['non_canonical']) ?></li>
          <li>محجوبة لأن أحد الطرفين غير منشور / An end is not published: <?= $number($counts['unavailable']) ?></li>
          <li>أزواج بأكثر من نوع علاقة / Pairs with several relation types: <?= $number($report['groups']['manyTypes']) ?></li>
          <li>أزواج مرتبطة بالاتجاهين / Pairs linked in both directions: <?= $number($report['groups']['bothDirections']) ?></li>
        </ul>
        <?php foreach (['stale', 'non_canonical', 'unavailable'] as $reason): if ($report['samples'][$reason] === []) continue; ?>
          <p dir="ltr"><?= e($reason) ?>: <?= e(implode(', ', $report['samples'][$reason])) ?></p>
        <?php endforeach; ?>
        <?php foreach ($report['groups']['examples'] as $group): ?>
          <p dir="ltr"><?= e($group['pair']) ?> — <?= e(implode(', ', $group['types'])) ?> (<?= e((string) $group['count']) ?>)<?= $group['bothDirections'] ? ' ⇄' : '' ?></p>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
    <?php
}
