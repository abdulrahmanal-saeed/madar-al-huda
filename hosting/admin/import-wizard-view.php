<?php
declare(strict_types=1);
// «معالج الاستيراد», step 1: choose what to bring in. Each choice opens the module's own import,
// which shows the same four steps and saves drafts only.
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;
$importKinds = importWizardKinds($user);
?>
<section class="panel" aria-labelledby="import-wizard-title">
  <h2 id="import-wizard-title">ماذا تريد أن تستورد؟</h2>
  <?= adminImportSteps(1) ?>
  <p>اختر نوع المحتوى. في الخطوة التالية تضع المصدر، ثم يفحصه الخادم ويعرض ما سيتغير قبل أن يُحفظ أي شيء.</p>
  <?php if ($importKinds === []): ?>
    <p>لا يتاح لحسابك أي نوع من الاستيراد.</p>
  <?php else: ?>
    <ul class="import-kinds">
      <?php foreach ($importKinds as $key => $kind): ?>
        <li><a class="import-kind" href="<?= e($kind['href']) ?>">
          <strong><?= e($kind['title']) ?></strong>
          <span><?= e($kind['about']) ?></span>
          <small><?= e($kind['formats']) ?></small>
        </a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
