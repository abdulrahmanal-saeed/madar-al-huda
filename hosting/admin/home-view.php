<?php
declare(strict_types=1);
// The dashboard's home page: what waits for a decision, the library's state, and direct links.
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

$homeQuery = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$homeCards = [];
if ($dirty) {
    $homeChanges = count(array_merge(libraryDiff($publishedPayload, $publishableDraft), episodeTextChanges($db)));
    $homeCards[] = [arabicDigits((string) $homeChanges), 'تعديلات في المسودة لم تُنشر', canSee($user, 'history') ? adminNavHref('history') : '', true];
} else {
    $homeCards[] = ['✓', 'المكتبة في التطبيق محدّثة', '', false];
}
if (canSee($user, 'chatgpt')) {
    $homeCards[] = [arabicDigits((string) $adminPending), 'طلبات نشر من ChatGPT و Claude', adminNavHref('chatgpt'), $adminPending > 0];
}
if (canSee($user, 'reports')) {
    reportsTable($db);
    $homeReports = (int) $db->query('SELECT COUNT(*) FROM reports WHERE done = 0')->fetchColumn();
    $homeCards[] = [arabicDigits((string) $homeReports), 'بلاغات واقتراحات لم تُعالج', adminNavHref('reports'), $homeReports > 0];
}
$homeSize = strlen($state['draft']);
$homeLast = canSee($user, 'history')
    ? $db->query('SELECT revision, published_at FROM publications ORDER BY revision DESC LIMIT 1')->fetch() ?: null
    : null;
$homeLibrary = array_values(array_filter(
    array_values($adminNav['library']['groups'] ?? [])[0] ?? [], // the first group, whatever the language calls it
    static fn (array $item): bool => !$item['extra'],
));
?>
<?php if ($homeQuery !== ''): ?>
  <?php $homeFound = adminSearch($adminLinks, $homeQuery, 30); ?>
  <section class="panel" aria-labelledby="home-search-title">
    <h2 id="home-search-title">نتائج البحث عن «<?= e($homeQuery) ?>»</h2>
    <?php if ($homeFound === []): ?>
      <p>لا يوجد قسم بهذا الاسم. جرّب كلمة أخرى، مثل «الحديث» أو «الإصدارات».</p>
    <?php else: ?>
      <ul class="home-results">
        <?php foreach ($homeFound as $link): ?>
          <li><a href="<?= e($link['href']) ?>"><strong><?= e($link['label']) ?></strong><span><?= e($link['area_label']) ?> ← <?= e($link['group']) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
<?php endif; ?>

<section class="panel" aria-labelledby="home-waiting-title">
  <h2 id="home-waiting-title">ما يحتاجك الآن</h2>
  <div class="home-cards">
    <?php foreach ($homeCards as [$number, $label, $href, $hot]): ?>
      <?php $tag = $href !== '' ? 'a' : 'div'; ?>
      <<?= $tag ?> class="home-card<?= $hot ? ' hot' : '' ?>"<?= $href !== '' ? ' href="' . e($href) . '"' : '' ?>>
        <strong><?= e($number) ?></strong><span><?= e($label) ?></span>
      </<?= $tag ?>>
    <?php endforeach; ?>
  </div>
  <p><a href="<?= e(adminNavHref('review')) ?>">كل ما ينتظر قرارًا في كل الأقسام: قائمة المراجعة</a></p>
</section>

<div class="home-grid">
  <section class="panel" aria-labelledby="home-library-title">
    <h2 id="home-library-title">افتح قسمًا مباشرة</h2>
    <?php if ($homeLibrary === []): ?><p>لا توجد أقسام متاحة لدورك.</p><?php endif; ?>
    <ul class="home-chips">
      <?php foreach ($homeLibrary as $item): ?>
        <li><a href="<?= e($item['href']) ?>"><?= e($item['label']) ?></a></li>
      <?php endforeach; ?>
    </ul>
    <p class="hint">اضغط <kbd>Ctrl K</kbd> للبحث عن أي قسم في اللوحة بالاسم.</p>
  </section>
  <section class="panel" aria-labelledby="home-state-title">
    <h2 id="home-state-title">حالة المكتبة</h2>
    <p>المسودة تستخدم <?= e(feedSizeLabel($homeSize)) ?> من حد النشر <?= e(feedSizeLabel(FEED_MAX_BYTES)) ?></p>
    <meter class="home-meter" min="0" max="<?= e(FEED_MAX_BYTES) ?>" low="<?= e(FEED_LEGACY_BYTES) ?>" high="<?= e((int) (FEED_MAX_BYTES * .85)) ?>" optimum="0" value="<?= e(min($homeSize, FEED_MAX_BYTES)) ?>"><?= e(feedSizeLabel($homeSize)) ?></meter>
    <?php if ($homeSize > FEED_LEGACY_BYTES): ?><p class="hint">النسخ القديمة من التطبيق لا تستقبل أكثر من <?= e(feedSizeLabel(FEED_LEGACY_BYTES)) ?>.</p><?php endif; ?>
    <?php if ($homeLast !== null): ?>
      <p>آخر نشر: الإصدار <?= e(arabicDigits((string) $homeLast['revision'])) ?><?php if ($homeLast['published_at'] !== null): ?> · <bdi><?= e(publishedLabel((int) $homeLast['published_at'])) ?></bdi><?php endif; ?></p>
    <?php elseif (canSee($user, 'history')): ?>
      <p>لم تُنشر المكتبة بعد.</p>
    <?php endif; ?>
  </section>
</div>
