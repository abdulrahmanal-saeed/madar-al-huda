<?php
declare(strict_types=1);
// The dashboard's home page: what waits for this person, where work starts, and what is coming.
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

$homeQuery = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$homeNow = time();
$homeWaiting = homeWaiting($db, $user, $adminPending, $homeNow);
$homeComing = homeComing($db, $user, $homeNow);
$homeStarts = homeStarts($sections, $user);
$homeSize = strlen($state['draft']);
?>
<?php if ($homeQuery !== ''): ?>
  <?php $homeFound = adminSearch($adminLinks, $homeQuery, 30); ?>
  <section class="panel" aria-labelledby="home-search-title">
    <h2 id="home-search-title"><?= e(m2L('نتائج البحث عن', 'Search results for')) ?> «<?= e($homeQuery) ?>»</h2>
    <?php if ($homeFound === []): ?>
      <p><?= e(m2L('لا يوجد قسم بهذا الاسم. جرّب كلمة أخرى، مثل «الحديث» أو «الإصدارات».', 'No page has this name. Try another word, such as “Hadith” or “releases”.')) ?></p>
    <?php else: ?>
      <ul class="home-results">
        <?php foreach ($homeFound as $link): ?>
          <li><a href="<?= e($link['href']) ?>"><strong><?= e($link['label']) ?></strong><span><?= e(adminNavPlace($link)) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
<?php endif; ?>

<section class="panel" aria-labelledby="home-waiting-title">
  <h2 id="home-waiting-title"><?= e(m2L('ينتظر منك', 'Waiting for you')) ?></h2>
  <?php if ($homeWaiting['unread']): ?><p class="alert warn"><?= e(m2L('تعذّرت قراءة صندوق المتابعة الآن، فقد تكون القائمة ناقصة.', 'The inbox could not be read just now, so this list may not be complete.')) ?></p><?php endif; ?>
  <?php if ($homeWaiting['rows'] !== []): ?>
    <ul class="home-list">
      <?php foreach ($homeWaiting['rows'] as $row): ?>
        <li><i class="home-mark <?= e($row['tone']) ?>" aria-hidden="true"></i>
          <div><strong><?= e($row['title']) ?><?php if ($row['tone'] === 'urgent'): ?> <span class="badge urgent"><?= e(m2L('عاجل', 'Urgent')) ?></span><?php endif; ?></strong><?php if ($row['note'] !== ''): ?><span><?= e($row['note']) ?></span><?php endif; ?></div>
          <a class="button quiet" href="<?= e($row['href']) ?>"><?= e($row['action']) ?></a></li>
      <?php endforeach; ?>
    </ul>
  <?php elseif (!$homeWaiting['unread']): ?>
    <p><?= e(m2L('لا شيء ينتظر قرارك الآن.', 'Nothing waits for your decision now.')) ?></p>
  <?php endif; ?>
  <p class="home-more">
    <?php if (isset($sections['ops_inbox']) && canSee($user, 'ops_inbox')): ?><a href="<?= e(adminNavHref('ops_inbox')) ?>"><?= e($homeWaiting['more'] > 0 ? m2L('وأكثر في صندوق المتابعة: ', 'More in the inbox: ') . $homeWaiting['more'] : m2L('كل المتابعات', 'The whole inbox')) ?></a><?php endif; ?>
    <a href="<?= e(adminNavHref('review')) ?>"><?= e(m2L('محتوى ينتظر المراجعة', 'Content waiting for review')) ?></a>
  </p>
</section>

<div class="home-grid">
  <section class="panel" aria-labelledby="home-library-title">
    <h2 id="home-library-title"><?= e(m2L('ابدأ من هنا', 'Start here')) ?></h2>
    <ul class="home-starts">
      <?php foreach ($homeStarts as $item): ?>
        <li><a href="<?= e($item['href']) ?>"><?= e($item['label']) ?></a></li>
      <?php endforeach; ?>
    </ul>
    <p class="hint"><?= e(m2L('لا تجد صفحة؟ اكتب اسمها في البحث بالأعلى، ولو باسمها القديم.', 'Cannot find a page? Type its name in the search above, even its old name.')) ?></p>
  </section>
  <section class="panel" aria-labelledby="home-coming-title">
    <h2 id="home-coming-title"><?= e(m2L('القادم', 'Coming up')) ?></h2>
    <?php if ($homeComing === []): ?><p><?= e(m2L('لا مواعيد قادمة.', 'Nothing is scheduled.')) ?></p><?php else: ?>
      <ul class="home-coming">
        <?php foreach ($homeComing as $item): ?>
          <li><a href="<?= e($item['href']) ?>"><time datetime="<?= e($item['day']) ?>"><bdi><?= e($item['day']) ?></bdi></time> <span><?= e($item['title']) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <details class="home-size">
      <summary><?= e(m2L('حجم المكتبة', 'Library size')) ?></summary>
      <p><?= e(m2L('المسودة تستخدم', 'The draft uses')) ?> <?= e(feedSizeLabel($homeSize)) ?> <?= e(m2L('من حد النشر', 'of the publication limit')) ?> <?= e(feedSizeLabel(FEED_MAX_BYTES)) ?></p>
      <meter class="home-meter" min="0" max="<?= e(FEED_MAX_BYTES) ?>" low="<?= e(FEED_LEGACY_BYTES) ?>" high="<?= e((int) (FEED_MAX_BYTES * .85)) ?>" optimum="0" value="<?= e(min($homeSize, FEED_MAX_BYTES)) ?>"><?= e(feedSizeLabel($homeSize)) ?></meter>
      <?php if ($homeSize > FEED_LEGACY_BYTES): ?><p class="hint"><?= e(m2L('النسخ القديمة من التطبيق لا تستقبل أكثر من', 'Old builds of the app do not receive more than')) ?> <?= e(feedSizeLabel(FEED_LEGACY_BYTES)) ?>.</p><?php endif; ?>
    </details>
  </section>
</div>
