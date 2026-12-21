<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

$catalog = episodeTextCatalog($draft, is_dir(ROOT . '/Prophet Stories') ? ROOT . '/Prophet Stories' : null);
$chosen = is_string($_GET['series'] ?? null) ? $_GET['series'] : '';
$current = null;
foreach ($catalog as $entry) {
    if ($entry['id'] === $chosen) $current = $entry;
}
$texts = $current === null ? [] : episodeTextsFor($db, $current['id']);
$link = static fn (array $query): string => './?' . http_build_query(['section' => 'episode_texts'] + $query);
$counts = [];
foreach ($db->query('SELECT series, COUNT(*) AS n FROM episode_texts WHERE draft_ar <> \'\' GROUP BY series') as $row) {
    $counts[$row['series']] = (int) $row['n'];
}
?>
<section class="panel">
  <h2>نصوص الحلقات</h2>
  <p>اكتب نص القصة لكل حلقة ليظهر في التطبيق اختيار «اقرأ» بجانب «اسمع» و«شاهد». يحفظ النص في المسودة، ويظهر للمستخدمين بعد «نشر المسودة للتطبيق».</p>
  <p>التنسيق البسيط مدعوم: سطر يبدأ بـ <bdi dir="ltr">#</bdi> عنوان، و<bdi dir="ltr">&gt;</bdi> اقتباس، و<bdi dir="ltr">-</bdi> نقطة، و<bdi dir="ltr">**نص**</bdi> عريض. سطر فارغ يبدأ فقرة جديدة.</p>
  <p>يمكن أيضًا كتابة النصوص من ChatGPT أو Claude عبر صفحة «ChatGPT» (أداتا <bdi dir="ltr">update_episode_text</bdi> و<bdi dir="ltr">bulk_update_episode_texts</bdi>).</p>
  <form method="get">
    <input type="hidden" name="section" value="episode_texts">
    <label>السلسلة<select name="series">
      <option value="">اختر</option>
      <?php foreach ($catalog as $entry): ?>
        <option value="<?= e($entry['id']) ?>" <?= $entry['id'] === $chosen ? 'selected' : '' ?>>
          <?= e($entry['title']) ?> (<?= count($entry['episodes']) ?> حلقة<?= isset($counts[$entry['id']]) ? ' · ' . $counts[$entry['id']] . ' نص' : '' ?>)
        </option>
      <?php endforeach; ?>
    </select></label>
    <button>فتح</button>
  </form>
</section>
<?php if ($current !== null): ?>
  <section class="panel">
    <h2><?= e($current['title']) ?></h2>
    <?php if ($current['episodes'] === []): ?><p>لا توجد حلقات في هذه السلسلة بعد.</p><?php endif; ?>
    <?php foreach ($current['episodes'] as $number => $title): ?>
      <?php
        $row = $texts[$number] ?? null;
        $draftAr = (string) ($row['draft_ar'] ?? '');
        $publishedAr = $row['published_ar'] ?? null;
        $state = $row === null || ($draftAr === '' && $publishedAr === null) ? 'لا يوجد نص'
            : ($draftAr === (string) ($publishedAr ?? '') && (string) $row['draft_en'] === (string) ($row['published_en'] ?? '')
                ? 'منشور' : ($draftAr === '' ? 'سيُحذف عند النشر' : 'مسودة غير منشورة'));
      ?>
      <details id="episode-<?= e($number) ?>" <?= ($_GET['episode'] ?? '') === (string) $number ? 'open' : '' ?>>
        <summary><strong><?= e($number) ?></strong><?= $title !== '' ? ' · ' . e($title) : '' ?> · <span class="badge <?= $state === 'منشور' ? 'published' : ($state === 'لا يوجد نص' ? '' : 'warn') ?>"><?= e($state) ?></span><?= $draftAr !== '' ? ' · ' . e(number_format(mb_strlen($draftAr))) . ' حرف' : '' ?></summary>
        <form method="post" action="<?= e($link(['series' => $current['id'], 'episode' => $number])) ?>" class="editor">
          <?php controls('episode_text_save'); ?>
          <input type="hidden" name="series" value="<?= e($current['id']) ?>">
          <input type="hidden" name="episode" value="<?= e($number) ?>">
          <label>النص بالعربية<textarea name="text_ar" rows="14" maxlength="<?= EPISODE_TEXT_MAX_CHARS ?>"><?= e($draftAr) ?></textarea></label>
          <label>النص بالإنجليزية (اختياري)<textarea name="text_en" rows="6" dir="ltr" maxlength="<?= EPISODE_TEXT_MAX_CHARS ?>"><?= e((string) ($row['draft_en'] ?? '')) ?></textarea></label>
          <p>لحذف النص من التطبيق امسح الخانتين ثم احفظ وانشر.</p>
          <button class="primary">حفظ في المسودة</button>
        </form>
        <?php if (function_exists('m1Enabled') && m1Enabled() && allowedAction($user, 'm1_text_restore', 'episode_texts')):
            $versions = $db->prepare('SELECT id,at FROM m1_texts WHERE series=? AND episode=? ORDER BY id DESC');
            $versions->execute([$current['id'], $number]);
            $history = $versions->fetchAll(PDO::FETCH_ASSOC);
            if (count($history) > 1): ?>
              <form method="post" action="<?= e($link(['series' => $current['id'], 'episode' => $number])) ?>">
                <?php controls('m1_text_restore'); ?>
                <input type="hidden" name="series" value="<?= e($current['id']) ?>">
                <input type="hidden" name="episode" value="<?= e($number) ?>">
                <input type="hidden" name="latest" value="<?= e($history[0]['id']) ?>">
                <select name="history_id" aria-label="نسخة النص">
                  <?php foreach (array_slice($history, 1) as $version): ?>
                    <option value="<?= e($version['id']) ?>">#<?= e($version['id']) ?> · <?= e(publishedLabel((int) $version['at'])) ?></option>
                  <?php endforeach; ?>
                </select>
                <button>استعادة إلى المسودة فقط</button>
              </form>
            <?php endif; endif; ?>
      </details>
    <?php endforeach; ?>
  </section>
<?php endif; ?>
