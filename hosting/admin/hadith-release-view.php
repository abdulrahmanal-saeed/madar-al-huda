<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$canReview) exit;
$previewing = isset($hadithRelease['token']);
$withdrawing = $hadithRelease['operation'] === 'withdraw';
$affected = count($hadithRelease['changed']);
?>
<section class="panel" id="hadith-release" aria-labelledby="hadith-release-title">
  <h2 id="hadith-release-title"><?= $previewing ? 'تأكيد الإجراء' : 'نتيجة الإجراء' ?></h2>
  <p><strong><?= e($affected) ?></strong> <?= $previewing
      ? ($withdrawing ? 'سجل سيتم سحبه' : 'سجل جاهز للنشر')
      : ($withdrawing ? 'سجل تم سحبه' : 'سجل تم نشره') ?>
    · <?= e(count($hadithRelease['blocked'])) ?> متعذّر · <?= e($hadithRelease['unchanged']) ?> منشور دون تغيير</p>
  <?php if ($hadithRelease['blocked']): ?>
    <h3>السجلات المستبعدة</h3>
    <ul><?php foreach ($hadithRelease['blocked'] as $id => $errors): ?>
      <li><bdi><?= e($id) ?></bdi> · <?= e(implode(' · ', $errors)) ?></li>
    <?php endforeach; ?></ul>
  <?php endif; ?>
  <?php foreach ([true => 'تنبيهات علمية ومشكلات توثيق', false => 'حقول اختيارية فارغة'] as $material => $heading): ?>
    <?php $shown = false; foreach ($hadithRelease['warnings'] as $id => $warnings): foreach ($warnings as $warning):
      if ($warning['material'] !== (bool) $material) continue;
      if (!$shown): $shown = true; ?><details <?= $material ? 'open' : '' ?>><summary><?= e($heading) ?></summary><ul><?php endif; ?>
      <li><bdi><?= e($id) ?></bdi> · <bdi><?= e($warning['text']) ?></bdi></li>
    <?php endforeach; endforeach; if ($shown): ?></ul></details><?php endif; ?>
  <?php endforeach; ?>
  <?php if ($affected): ?>
    <details><summary>الإصدارات المشمولة</summary><ul>
      <?php foreach ($hadithRelease['changed'] as $id => $release): ?>
        <li><bdi><?= e($id) ?></bdi> · r<?= e($withdrawing ? $release['previous'] : $release['revision']) ?></li>
      <?php endforeach; ?>
    </ul></details>
  <?php endif; ?>
  <?php if ($previewing && $affected): ?>
    <form method="post">
      <?php controls('hadith_release_commit'); ?>
      <input type="hidden" name="release_token" value="<?= e($hadithRelease['token']) ?>">
      <button class="<?= $withdrawing ? 'danger' : 'primary' ?>"><?= $withdrawing ? 'تأكيد سحب' : 'تأكيد نشر' ?> <?= e($affected) ?> سجل</button>
    </form>
  <?php elseif (isset($hadithRelease['packages'])): $delivery = $hadithRelease['packages']; ?>
    <h3>حزم التنزيل</h3>
    <p><?= e(count($delivery['built'])) ?> محدّثة · <?= e(count($delivery['unchanged'])) ?> دون تغيير</p>
    <?php foreach ($delivery['built'] as $package): ?><p><bdi><?= e($package['id'] . ' v' . $package['version']) ?></bdi></p><?php endforeach; ?>
    <?php foreach ($delivery['errors'] as $book => $errors): ?><p role="status"><bdi><?= e($book) ?></bdi> · <?= e(implode(' · ', $errors)) ?></p><?php endforeach; ?>
  <?php endif; ?>
</section>
