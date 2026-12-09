<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

tafsirAdminSeed($db);
$books = tafsirBooks($db);
$selectedId = is_string($_GET['tafsir_book'] ?? null) ? (string) $_GET['tafsir_book'] : '';
$selectedBook = $selectedId !== '' ? tafsirBook($db, $selectedId) : null;
if ($selectedBook === null && $books !== []) {
    $selectedBook = $books[0];
    $selectedId = (string) $selectedBook['id'];
}
$versions = $selectedBook === null ? [] : tafsirVersions($db, $selectedId);
$current = $selectedBook === null ? null : tafsirCurrentVersion($db, $selectedId);
$edits = $selectedBook === null ? [] : tafsirEdits($db, $selectedId);
$link = static fn (array $query): string => './?' . http_build_query(['section' => 'tafsir'] + $query);
$editing = is_string($_GET['tafsir_add'] ?? null) || $selectedBook === null;
$statusLabels = ['draft' => 'Ù…Ø³ÙˆØ¯Ø©', 'review' => 'Ù…Ø±Ø§Ø¬Ø¹Ø©', 'published' => 'Ù…Ù†Ø´ÙˆØ±', 'archived' => 'Ù…Ø³Ø­ÙˆØ¨'];
$badgeClass = ['draft' => 'badge muted', 'review' => 'badge warn', 'published' => 'badge published', 'archived' => 'badge muted'];
$surahs = tafsirSurahs();
$ayah = is_string($_GET['ayah'] ?? null) ? (string) $_GET['ayah'] : '';
$search = is_string($_GET['q'] ?? null) ? trim((string) $_GET['q']) : '';
$searchBook = is_string($_GET['search_book'] ?? null) ? (string) $_GET['search_book'] : $selectedId;
$searchResult = null;
$searchError = null;
if ($search !== '') {
    try {
        $searchResult = tafsirSearch($db, $searchBook, $search);
    } catch (Throwable $failure) {
        $searchError = $failure->getMessage();
    }
}
$ayahError = null;
$ayahData = null;
if ($ayah !== '' && $selectedBook !== null) {
    try {
        $ayahData = tafsirRead($db, $selectedId, $ayah);
        if ($ayahData === null) {
            $ayahError = 'Ù„Ø§ ÙŠÙˆØ¬Ø¯ Ù†Øµ Ù…Ù†Ø´ÙˆØ± Ù„Ù‡Ø°Ù‡ Ø§Ù„Ø¢ÙŠØ© Ø¨Ø¹Ø¯.';
        }
    } catch (Throwable $failure) {
        $ayahError = $failure->getMessage();
    }
}
$ayahEdit = null;
if ($ayahData !== null) {
    foreach ($edits as $edit) {
        if ($edit['ayah_key'] === $ayahData['group']) {
            $ayahEdit = $edit;
            break;
        }
    }
}
$ayahLabel = static function (string $key) use ($surahs): string {
    $parts = explode(':', $key);
    $surah = (int) ($parts[0] ?? 0);
    $number = (int) ($parts[1] ?? 0);
    $name = $surahs[$surah - 1][0] ?? ('Ø³ÙˆØ±Ø© ' . $surah);
    return $name . ' Â· ' . $number;
};
$draftPreview = null;
if (is_string($_GET['preview'] ?? null)) {
    $preview = tafsirVersion($db, $selectedId, (string) $_GET['preview']);
    if ($preview !== null) {
        $samples = [];
        foreach (['1:1', '2:255', '3:7', '114:6'] as $sample) {
            $text = null;
            try {
                $text = tafsirSourceText($preview, $sample);
            } catch (Throwable) {
                $text = null;
            }
            $samples[] = ['ayah' => $sample, 'text' => $text];
        }
        $draftPreview = ['version' => $preview, 'samples' => $samples];
    }
}
?>
<section class="panel">
  <h2>Ø¥Ø¯Ø§Ø±Ø© Ø§Ù„ØªÙØ§Ø³ÙŠØ± â€” Tafsir Management</h2>
  <p>Ø§Ù„ØªÙØ§Ø³ÙŠØ± ØªÙØ­ÙØ¸ ÙÙŠ Ù…Ø³Ø§Ø­Ø© Ø®Ø§ØµØ© Ø®Ø§Ø±Ø¬ Ø§Ù„ÙˆÙŠØ¨ØŒ ÙˆÙŠÙÙ†Ø´Ø± Ù…Ù†Ù‡Ø§ Ù…Ù„Ù Ù…Ø¶ØºÙˆØ· ÙˆØ§Ø­Ø¯ Ù„ÙƒÙ„ Ø¥ØµØ¯Ø§Ø± Ù…Ø¹ Ø¨ØµÙ…Ø© SHA-256. Ø§Ù„ØªØ·Ø¨ÙŠÙ‚ ÙˆØ§Ù„Ù…ÙˆÙ‚Ø¹ ÙŠÙ‚Ø±Ø¢Ù† <bdi>tafsir-data/manifest.json</bdi> ÙˆÙ„Ø§ ÙŠØªØµÙ„Ø§Ù† Ø¨Ø£ÙŠ Ù…Ø²ÙˆÙ‘Ø¯ ØªÙØ³ÙŠØ± Ø®Ø§Ø±Ø¬ÙŠ.</p>
  <div class="row">
    <span>Ø§Ù„Ù…Ù†Ø´ÙˆØ± Ø§Ù„Ø¢Ù†: <strong><?= e((string) count(array_filter($books, fn (array $b): bool => tafsirCurrentVersion($db, (string) $b['id']) !== null))) ?></strong> Ù…Ù† <?= e((string) count($books)) ?> ØªÙØ³ÙŠØ±</span>
    <span class="section-actions">
      <a class="button quiet" href="/tafsir-data/manifest.json" target="_blank" rel="noopener">manifest Ø§Ù„Ù…Ù†Ø´ÙˆØ±</a>
      <form method="post"><?php controls('tafsir_export'); ?><button class="quiet">ØªØµØ¯ÙŠØ± Ù†Ø³Ø®Ø© Ø§Ø­ØªÙŠØ§Ø·ÙŠØ©</button></form>
      <form method="post"><?php controls('tafsir_rebuild'); ?><button class="quiet">Ø¥Ø¹Ø§Ø¯Ø© Ø¨Ù†Ø§Ø¡ Ø§Ù„Ù…Ù„ÙØ§Øª</button></form>
    </span>
  </div>
  <p><small>Ù„Ø§ ØªÙØ±ÙØ¹ Ù‚ÙˆØ§Ø¹Ø¯ Ø§Ù„Ø¨ÙŠØ§Ù†Ø§Øª Ø¥Ù„Ù‰ GitHub. Ø§Ù„Ø§Ø³ØªÙŠØ±Ø§Ø¯ Ù‡Ù†Ø§ ÙŠØ­ÙØ¸ Ø§Ù„Ù…Ù„Ù ÙÙŠ <bdi>.madar-admin/tafsir/</bdi>ØŒ ÙˆØ§Ù„Ù†Ø´Ø± ÙŠÙ†Ø³Ø® Ø§Ù„Ù…Ø¶ØºÙˆØ· Ø¥Ù„Ù‰ <bdi>public_html/tafsir-data/</bdi>.</small></p>
</section>

<section class="panel">
  <div class="row head">
    <h2>Ø§Ù„ØªÙØ§Ø³ÙŠØ±</h2>
    <a class="button quiet" href="<?= e($link(['tafsir_add' => '1'])) ?>#tafsir-form">Ø¥Ø¶Ø§ÙØ© ØªÙØ³ÙŠØ±</a>
  </div>
  <?php if ($books === []): ?><p>Ù„Ø§ ØªÙˆØ¬Ø¯ ØªÙØ§Ø³ÙŠØ± Ø¨Ø¹Ø¯.</p><?php endif; ?>
  <div class="entry-list">
    <?php foreach ($books as $book): $bookCurrent = tafsirCurrentVersion($db, (string) $book['id']); $bookVersions = tafsirVersions($db, (string) $book['id']); ?>
      <div class="row">
        <span class="section-name">
          <a href="<?= e($link(['tafsir_book' => $book['id']])) ?>" <?= $book['id'] === $selectedId ? 'aria-current="page"' : '' ?>><strong><?= e($book['name_ar']) ?></strong></a>
          <bdi dir="ltr"><?= e($book['id']) ?></bdi>
          <span class="badge<?= $book['language'] === 'ar' ? '' : ' muted' ?>"><?= $book['language'] === 'ar' ? 'Ø§Ù„Ø¹Ø±Ø¨ÙŠØ©' : 'English' ?></span>
          <?php if ((int) $book['enabled'] !== 1): ?><span class="badge muted">Ù…Ø¹Ø·Ù‘Ù„</span><?php endif; ?>
          <?php if ($bookCurrent !== null): ?><span class="badge published">v<?= e($bookCurrent['version']) ?></span><?php else: ?><span class="badge muted">ØºÙŠØ± Ù…Ù†Ø´ÙˆØ±</span><?php endif; ?>
        </span>
        <span class="section-actions">
          <bdi><?= e((string) count($bookVersions)) ?> Ø¥ØµØ¯Ø§Ø±</bdi>
          <a class="button quiet" href="<?= e($link(['tafsir_book' => $book['id']])) ?>#tafsir-form">ØªØ¹Ø¯ÙŠÙ„</a>
        </span>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<?php if ($editing || $selectedBook !== null): ?>
<section class="panel" id="tafsir-form">
  <h2><?= $editing && $selectedBook === null ? 'Ø¥Ø¶Ø§ÙØ© ØªÙØ³ÙŠØ±' : 'Ø¨ÙŠØ§Ù† Ø§Ù„ØªÙØ³ÙŠØ±' ?></h2>
  <form method="post">
    <?php controls('tafsir_book_save'); ?>
    <div class="fields">
      <label>Ø§Ù„Ù…Ø¹Ø±Ù‘Ù (Ø¨Ø§Ù„Ø¥Ù†Ø¬Ù„ÙŠØ²ÙŠØ©)<input name="book_id" dir="ltr" required pattern="[a-z0-9][a-z0-9-]*" value="<?= e((string) ($selectedBook['id'] ?? '')) ?>" <?= $selectedBook !== null ? 'readonly' : '' ?> placeholder="ar-ibn-kathir"></label>
      <label>Ø§Ù„Ù„ØºØ©<select name="language">
        <?php foreach (['ar' => 'Ø§Ù„Ø¹Ø±Ø¨ÙŠØ©', 'en' => 'English'] as $code => $label): ?>
          <option value="<?= e($code) ?>" <?= ($selectedBook['language'] ?? 'ar') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select></label>
      <label>Ø§Ù„Ø§Ø³Ù… Ø¨Ø§Ù„Ø¹Ø±Ø¨ÙŠØ©<input name="name" required maxlength="120" value="<?= e((string) ($selectedBook['name_ar'] ?? '')) ?>"></label>
      <label>Ø§Ù„Ø§Ø³Ù… Ø¨Ø§Ù„Ø¥Ù†Ø¬Ù„ÙŠØ²ÙŠØ©<input name="name_en" dir="ltr" value="<?= e((string) ($selectedBook['name_en'] ?? '')) ?>"></label>
      <label>Ø§Ù„Ù…Ø¤Ù„Ù<input name="author" value="<?= e((string) ($selectedBook['author_ar'] ?? '')) ?>"></label>
      <label>Ø§Ù„Ù…Ø¤Ù„Ù Ø¨Ø§Ù„Ø¥Ù†Ø¬Ù„ÙŠØ²ÙŠØ©<input name="author_en" dir="ltr" value="<?= e((string) ($selectedBook['author_en'] ?? '')) ?>"></label>
      <label>Ø§Ù„Ù…ØµØ¯Ø±<input name="source" value="<?= e((string) ($selectedBook['source'] ?? 'Quranic Universal Library (QUL)')) ?>"></label>
      <label>Ø±Ø§Ø¨Ø· Ø§Ù„Ù…ØµØ¯Ø±<input name="source_url" dir="ltr" type="url" value="<?= e((string) ($selectedBook['source_url'] ?? '')) ?>"></label>
      <label>Ø§Ù„ØªØ±Ø®ÙŠØµ / Ø­Ù‚ÙˆÙ‚ Ø§Ù„Ø§Ø³ØªØ®Ø¯Ø§Ù…<input name="licence" value="<?= e((string) ($selectedBook['licence'] ?? '')) ?>"></label>
      <label>Ø§Ù„ØªØ±ØªÙŠØ¨<input name="sort_order" type="number" min="0" max="999" value="<?= e((string) ($selectedBook['sort_order'] ?? count($books) + 1)) ?>"></label>
      <label>Ø§Ù„Ø­Ø§Ù„Ø©<select name="enabled">
        <option value="1" <?= (int) ($selectedBook['enabled'] ?? 1) === 1 ? 'selected' : '' ?>>Ù…ÙØ¹Ù‘Ù„</option>
        <option value="0" <?= (int) ($selectedBook['enabled'] ?? 1) === 0 ? 'selected' : '' ?>>Ù…Ø¹Ø·Ù‘Ù„ (ÙŠÙØ®ÙÙ‰ Ù…Ù† Ø§Ù„ØªØ·Ø¨ÙŠÙ‚)</option>
      </select></label>
    </div>
    <label>ÙˆØµÙ Ø¨Ø§Ù„Ø¹Ø±Ø¨ÙŠØ©<textarea name="description" rows="3"><?= e((string) ($selectedBook['description_ar'] ?? '')) ?></textarea></label>
    <label>ÙˆØµÙ Ø¨Ø§Ù„Ø¥Ù†Ø¬Ù„ÙŠØ²ÙŠØ©<textarea name="description_en" dir="ltr" rows="3"><?= e((string) ($selectedBook['description_en'] ?? '')) ?></textarea></label>
    <button class="primary">Ø­ÙØ¸ Ø§Ù„Ø¨ÙŠØ§Ù†</button>
  </form>
  <?php if ($selectedBook !== null && $current === null): ?>
    <form method="post" onsubmit="return confirm('Ø­Ø°Ù Ù‡Ø°Ø§ Ø§Ù„ØªÙØ³ÙŠØ± ÙˆÙƒÙ„ Ø¥ØµØ¯Ø§Ø±Ø§ØªÙ‡ ØºÙŠØ± Ø§Ù„Ù…Ù†Ø´ÙˆØ±Ø©ØŸ')">
      <?php controls('tafsir_book_delete'); ?>
      <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
      <button class="quiet danger">Ø­Ø°Ù Ø§Ù„ØªÙØ³ÙŠØ±</button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($selectedBook !== null): ?>
<section class="panel" id="tafsir-upload">
  <h2>Ø±ÙØ¹ Ø¥ØµØ¯Ø§Ø±</h2>
  <p>Ø§Ø±ÙØ¹ <bdi>.db</bdi> Ù…Ø¹ <bdi>.json</bdi>ØŒ Ø£Ùˆ <bdi>.db.gz</bdi>ØŒ Ø£Ùˆ Ù…Ù„Ù <bdi>.zip</bdi> ÙŠØ­ØªÙˆÙŠÙ‡Ù…Ø§. ÙŠÙÙØ­Øµ Ø§Ù„Ù…Ù„Ù Ù‚Ø¨Ù„ Ø§Ù„Ø­ÙØ¸: Ø³Ù„Ø§Ù…Ø© SQLiteØŒ ØªØºØ·ÙŠØ© 114 Ø³ÙˆØ±Ø© Ùˆ6236 Ø¢ÙŠØ©ØŒ Ø§Ù„Ø¥Ø­Ø§Ù„Ø§Øª Ø§Ù„Ù…Ø´ØªØ±ÙƒØ©ØŒ ÙˆØ§Ù„Ù†ØµÙˆØµ Ø§Ù„ÙØ§Ø±ØºØ©.</p>
  <form method="post" enctype="multipart/form-data">
    <?php controls('tafsir_upload'); ?>
    <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
    <div class="fields">
      <label>Ø±Ù‚Ù… Ø§Ù„Ø¥ØµØ¯Ø§Ø±<input name="version" dir="ltr" required pattern="[0-9]+\.[0-9]+\.[0-9]+" value="<?= e((string) ($current['version'] ?? '1.0.0')) ?>"></label>
      <label>Ù…Ù„Ø§Ø­Ø¸Ø§Øª Ø§Ù„Ø§Ø³ØªÙŠØ±Ø§Ø¯<input name="notes" value=""></label>
    </div>
    <label>Ø§Ù„Ù…Ù„ÙØ§Øª<input type="file" name="tafsir_files[]" accept=".db,.sqlite,.sqlite3,.json,.gz,.zip" multiple required></label>
    <button class="primary">ÙØ­Øµ ÙˆØ­ÙØ¸ ÙƒÙ…Ø³ÙˆØ¯Ø©</button>
  </form>
</section>

<section class="panel">
  <h2>Ø¥ØµØ¯Ø§Ø±Ø§Øª Â«<?= e($selectedBook['name_ar']) ?>Â»</h2>
  <?php if ($versions === []): ?><p>Ù„Ø§ ØªÙˆØ¬Ø¯ Ø¥ØµØ¯Ø§Ø±Ø§Øª Ù…Ø±ÙÙˆØ¹Ø© Ø¨Ø¹Ø¯.</p><?php endif; ?>
  <?php foreach ($versions as $version): $problems = json_decode((string) $version['problems'], true) ?: []; ?>
    <div class="row">
      <span class="section-name">
        <strong><bdi>v<?= e($version['version']) ?></bdi></strong>
        <span class="<?= e($badgeClass[$version['status']] ?? 'badge') ?>"><?= e($statusLabels[$version['status']] ?? $version['status']) ?></span>
        <bdi><?= e(arabicDigits((string) $version['coverage_ayahs'])) ?> Ø¢ÙŠØ© Â· <?= e(arabicDigits((string) $version['text_entries'])) ?> Ù†Øµ Ù…Ù‚Ø·Ø¹</bdi>
        <?php if ($problems !== []): ?><span class="badge warn"><?= e((string) count($problems)) ?> Ù…Ù„Ø§Ø­Ø¸Ø©</span><?php endif; ?>
        <?php if ($version['artifact_bytes'] !== null): ?><bdi><?= e(feedSizeLabel((int) $version['artifact_bytes'])) ?></bdi><?php endif; ?>
      </span>
      <span class="section-actions">
        <a class="button quiet" href="<?= e($link(['tafsir_book' => $selectedId, 'preview' => $version['version']])) ?>#tafsir-preview">Ù…Ø¹Ø§ÙŠÙ†Ø©</a>
        <?php if ($version['status'] === 'draft'): ?>
          <form method="post"><?php controls('tafsir_review'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><button class="quiet">Ø§Ø¹ØªÙ…Ø§Ø¯ Ù„Ù„Ù…Ø±Ø§Ø¬Ø¹Ø©</button></form>
        <?php endif; ?>
        <?php if ($version['status'] === 'review'): ?>
          <form method="post"><?php controls('tafsir_back_to_draft'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><button class="quiet">Ø¥Ø±Ø¬Ø§Ø¹ Ù„Ù…Ø³ÙˆØ¯Ø©</button></form>
        <?php endif; ?>
        <?php if (in_array($version['status'], ['review', 'archived'], true)): ?>
          <form method="post" onsubmit="return confirm('Ù†Ø´Ø± v<?= e($version['version']) ?>ØŸ Ø³ÙŠØµØ¨Ø­ Ù‡Ùˆ Ù…Ø§ ÙŠÙ‚Ø±Ø£Ù‡ Ø§Ù„ØªØ·Ø¨ÙŠÙ‚ ÙˆØ§Ù„Ù…ÙˆÙ‚Ø¹.')">
            <?php controls('tafsir_publish'); ?>
            <input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><input type="hidden" name="confirmed" value="yes">
            <button class="primary">Ù†Ø´Ø±</button>
          </form>
        <?php endif; ?>
        <?php if ($version['status'] === 'published'): ?>
          <form method="post" onsubmit="return confirm('Ø¥ÙŠÙ‚Ø§Ù Ù†Ø´Ø± Ù‡Ø°Ø§ Ø§Ù„ØªÙØ³ÙŠØ±ØŸ Ø³ÙŠÙØ²Ø§Ù„ Ù…Ù† manifest ÙˆÙ„Ù† ÙŠØ¸Ù‡Ø± Ù„Ù„Ù‚Ø±Ø§Ø¡.')">
            <?php controls('tafsir_unpublish'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><button class="quiet danger">Ø¥ÙŠÙ‚Ø§Ù Ø§Ù„Ù†Ø´Ø±</button>
          </form>
        <?php endif; ?>
        <?php if ($version['status'] !== 'published'): ?>
          <form method="post" onsubmit="return confirm('Ø­Ø°Ù Ø§Ù„Ø¥ØµØ¯Ø§Ø± v<?= e($version['version']) ?> ÙˆÙ…Ù„ÙØ§ØªÙ‡ Ø§Ù„Ø®Ø§ØµØ©ØŸ')">
            <?php controls('tafsir_version_delete'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><button class="quiet danger">Ø­Ø°Ù</button>
          </form>
        <?php endif; ?>
      </span>
    </div>
    <?php if ($problems !== []): ?>
      <details><summary>ØªÙØ§ØµÙŠÙ„ Ø§Ù„ÙØ­Øµ</summary>
        <ul>
          <?php foreach ($problems as $problem): ?>
            <li><strong><?= e(tafsirProblemLabel((string) ($problem[0] ?? ''))) ?></strong>: <?= e((string) ($problem[1] ?? '')) ?>
              <?php if (!empty($problem[2])): ?><br><bdi dir="ltr"><?= e(implode('ØŒ ', array_map('strval', (array) $problem[2]))) ?></bdi><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </details>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if ($current !== null): ?>
    <p><small>Ø§Ù„Ù…Ù†Ø´ÙˆØ± Ø§Ù„Ø­Ø§Ù„ÙŠ: <bdi>v<?= e($current['version']) ?></bdi> â€” <bdi dir="ltr"><?= e(substr((string) $current['artifact_sha256'], 0, 24)) ?>â€¦</bdi></small></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($draftPreview !== null): ?>
<section class="panel" id="tafsir-preview">
  <h2>Ù…Ø¹Ø§ÙŠÙ†Ø© v<?= e($draftPreview['version']['version']) ?> Ù‚Ø¨Ù„ Ø§Ù„Ø§Ø¹ØªÙ…Ø§Ø¯</h2>
  <p>Ø¹ÙŠÙ‘Ù†Ø© Ù…Ù† Ø£Ø±Ø¨Ø¹ Ø¢ÙŠØ§ØªØŒ Ø¨Ø§Ù„Ù†Øµ Ø§Ù„Ø£ØµÙ„ÙŠ Ø¯Ø§Ø®Ù„ Ù‚Ø§Ø¹Ø¯Ø© Ø§Ù„Ø¨ÙŠØ§Ù†Ø§Øª (Ø¨Ù„Ø§ ØªØ¹Ø¯ÙŠÙ„). Ø§Ù„Ø¢ÙŠØ§Øª Ø§Ù„ØªÙŠ ØªØ´ØªØ±Ùƒ ÙÙŠ Ù…Ù‚Ø·Ø¹ ØªÙØ¹Ø±Ø¶ Ù…Ù† Ø±Ø£Ø³ Ø§Ù„Ù…Ù‚Ø·Ø¹.</p>
  <?php foreach ($draftPreview['samples'] as $sample): ?>
    <div class="row"><span><strong><?= e($ayahLabel($sample['ayah'])) ?></strong> <bdi dir="ltr"><?= e($sample['ayah']) ?></bdi></span></div>
    <?php if ($sample['text'] === null): ?>
      <p><small>Ù„Ø§ Ù†Øµ Ù„Ù‡Ø°Ù‡ Ø§Ù„Ø¢ÙŠØ© ÙÙŠ Ù‡Ø°Ø§ Ø§Ù„Ù…Ù„Ù.</small></p>
    <?php else: ?>
      <details><summary>Ø¹Ø±Ø¶ Ø§Ù„Ù†Øµ (<?= e(arabicDigits((string) mb_strlen(tafsirPlainText($sample['text'])))) ?> Ø­Ø±ÙÙ‹Ø§)</summary>
        <div class="tafsir-preview" dir="<?= $selectedBook !== null && $selectedBook['language'] === 'en' ? 'ltr' : 'rtl' ?>"><?php
          // Preview only: the stored source is shown with the same allow-list the
          // reader uses. Nothing is rewritten.
          echo tafsirSafeHtml($sample['text']);
        ?></div>
      </details>
    <?php endif; ?>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<section class="panel" id="tafsir-search">
  <h2>Ø§Ù„Ø¨Ø­Ø« Ø¯Ø§Ø®Ù„ Ù†ØµÙˆØµ Ø§Ù„ØªÙØ³ÙŠØ±</h2>
  <form method="get" action="./#tafsir-search">
    <input type="hidden" name="section" value="tafsir">
    <div class="fields">
      <label>Ø§Ù„ØªÙØ³ÙŠØ±<select name="search_book">
        <?php foreach ($books as $book): ?><option value="<?= e($book['id']) ?>" <?= $book['id'] === $searchBook ? 'selected' : '' ?>><?= e($book['name_ar']) ?></option><?php endforeach; ?>
      </select></label>
      <label>Ø§Ù„ÙƒÙ„Ù…Ø©<input type="search" name="q" value="<?= e($search) ?>" minlength="2" required></label>
    </div>
    <button class="primary">Ø¨Ø­Ø«</button>
  </form>
  <?php if ($searchError !== null): ?><p role="alert"><?= e($searchError) ?></p><?php endif; ?>
  <?php if ($searchResult !== null): ?>
    <p><?= e(arabicDigits((string) $searchResult['total'])) ?> Ù†ØªÙŠØ¬Ø©</p>
    <?php foreach ($searchResult['hits'] as $hit): ?>
      <div class="row">
        <span><a href="<?= e($link(['tafsir_book' => $searchBook, 'ayah' => $hit['ayah']])) ?>#tafsir-ayah"><?= e($ayahLabel($hit['ayah'])) ?></a>
          <small><?= e(mb_substr($hit['excerpt'], 0, 160)) ?>â€¦</small></span>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</section>

<?php if ($selectedBook !== null && $current !== null): ?>
<section class="panel" id="tafsir-ayah">
  <h2>ØªÙØ³ÙŠØ± Ø¢ÙŠØ© ÙˆØªØ¹Ø¯ÙŠÙ„Ù‡</h2>
  <form method="get" action="./#tafsir-ayah">
    <input type="hidden" name="section" value="tafsir">
    <input type="hidden" name="tafsir_book" value="<?= e($selectedId) ?>">
    <label>Ø§Ù„Ø¢ÙŠØ© (Ø³ÙˆØ±Ø©:Ø¢ÙŠØ©)<input name="ayah" dir="ltr" required pattern="[0-9]{1,3}:[0-9]{1,3}" value="<?= e($ayah) ?>" placeholder="2:255"></label>
    <button class="quiet">Ø¹Ø±Ø¶</button>
  </form>
  <?php if ($ayahError !== null): ?><p role="alert"><?= e($ayahError) ?></p><?php endif; ?>
  <?php if ($ayahData !== null): ?>
    <div class="row head">
      <h3><?= e($ayahLabel($ayahData['group'])) ?></h3>
      <span>
        <?php if (count($ayahData['ayahs']) > 1): ?><span class="badge">Ù…Ù‚Ø·Ø¹ <?= e($ayahData['from']) ?>â€“<?= e($ayahData['to']) ?> (<?= e(arabicDigits((string) count($ayahData['ayahs']))) ?> Ø¢ÙŠØ©)</span><?php endif; ?>
        <?php if ($ayahEdit !== null): ?><span class="badge warn">Ù…Ø¹Ø¯Ù‘Ù„ Ù…Ù† Ø§Ù„Ù…Ø§Ù„Ùƒ</span><?php endif; ?>
        <bdi>v<?= e($ayahData['version']) ?></bdi>
      </span>
    </div>
    <p><small>Ø§Ù„Ù…ØµØ¯Ø±: <?= e($ayahData['source']) ?> Â· <bdi dir="ltr"><?= e($ayahData['source_url']) ?></bdi></small></p>
    <?php if ($ayahEdit !== null): ?>
      <details><summary>Ø§Ù„Ù†Øµ Ø§Ù„Ø£ØµÙ„ÙŠ Ù‚Ø¨Ù„ Ø§Ù„ØªØ¹Ø¯ÙŠÙ„</summary>
        <div class="tafsir-preview" dir="<?= e($ayahData['direction']) ?>"><?= tafsirSafeHtml((string) $ayahEdit['original_text']) ?></div>
      </details>
    <?php endif; ?>
    <form method="post">
      <?php controls('tafsir_edit_save'); ?>
      <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
      <input type="hidden" name="ayah_key" value="<?= e($ayahData['group']) ?>">
      <label>Ù†Øµ Ø§Ù„ØªÙØ³ÙŠØ± (HTML Ø¨ÙˆØ³ÙˆÙ… Ø¢Ù…Ù†Ø© ÙÙ‚Ø·)<textarea name="text" rows="14" dir="<?= e($ayahData['direction']) ?>" required><?= e($ayahEdit !== null ? (string) $ayahEdit['text'] : (string) $ayahData['text']) ?></textarea></label>
      <label>Ø³Ø¨Ø¨ Ø§Ù„ØªØ¹Ø¯ÙŠÙ„<input name="note" maxlength="300" value=""></label>
      <button class="primary">Ø­ÙØ¸ Ø§Ù„ØªØ¹Ø¯ÙŠÙ„</button>
    </form>
    <?php if ($ayahEdit !== null): ?>
      <form method="post" onsubmit="return confirm('Ø¥Ø¹Ø§Ø¯Ø© Ø§Ù„Ù†Øµ Ø§Ù„Ø£ØµÙ„ÙŠ Ù„Ù‡Ø°Ù‡ Ø§Ù„Ø¢ÙŠØ©ØŸ')">
        <?php controls('tafsir_edit_revert'); ?>
        <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
        <input type="hidden" name="ayah_key" value="<?= e($ayahData['group']) ?>">
        <button class="quiet danger">Ø¥Ø¹Ø§Ø¯Ø© Ø§Ù„Ù†Øµ Ø§Ù„Ø£ØµÙ„ÙŠ</button>
      </form>
    <?php endif; ?>
    <p><small>Ø§Ù„ØªØ¹Ø¯ÙŠÙ„ Ù„Ø§ ÙŠØºÙŠÙ‘Ø± Ù‚Ø§Ø¹Ø¯Ø© Ø§Ù„Ø¨ÙŠØ§Ù†Ø§Øª Ø§Ù„Ù…Ù†Ø´ÙˆØ±Ø©: ÙŠÙØ­ÙØ¸ ÙÙŠ <bdi>edits.json</bdi> ÙˆÙŠØ·Ø¨Ù‘Ù‚Ù‡ Ø§Ù„Ù‚Ø§Ø±Ø¦ØŒ ÙˆÙŠØ¸Ù‡Ø± Ø¨Ø¹Ø¯ Ø¥Ø¹Ø§Ø¯Ø© Ø§Ù„Ù†Ø´Ø±. Ø§Ù„Ù†Øµ Ø§Ù„Ø£ØµÙ„ÙŠ ÙŠØ¨Ù‚Ù‰ ÙÙŠ Ø§Ù„Ø³Ø¬Ù„ Ø¯Ø§Ø¦Ù…Ù‹Ø§.</small></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($edits !== []): ?>
<section class="panel">
  <h2>Ø³Ø¬Ù„ ØªØ¹Ø¯ÙŠÙ„Ø§Øª Ø§Ù„Ù…Ù„Ùƒ</h2>
  <?php foreach ($edits as $edit): ?>
    <div class="row">
      <span><strong><?= e($ayahLabel((string) $edit['ayah_key'])) ?></strong>
        <?php if ($edit['note'] !== ''): ?><small><?= e($edit['note']) ?></small><?php endif; ?></span>
      <span class="section-actions"><bdi><?= e(publishedLabel((int) $edit['created_at'])) ?></bdi>
        <a class="button quiet" href="<?= e($link(['tafsir_book' => $selectedId, 'ayah' => $edit['ayah_key']])) ?>#tafsir-ayah">ÙØªØ­</a></span>
    </div>
  <?php endforeach; ?>
  <p><small>ÙƒÙ„ ØªØ¹Ø¯ÙŠÙ„ Ù…Ø­ÙÙˆØ¸ Ø¨Ù†ØµÙ‡ Ø§Ù„Ø£ØµÙ„ÙŠ. Ø¥Ø¹Ø§Ø¯Ø© Ø§Ù„Ù†Øµ Ø§Ù„Ø£ØµÙ„ÙŠ ØªÙØ¨Ù‚ÙŠ Ø§Ù„Ø³Ø¬Ù„ ÙˆØªØ¶ÙŠÙ Ø¥Ø´Ø§Ø±Ø© Ø¥Ø±Ø¬Ø§Ø¹.</small></p>
</section>
<?php endif; ?>
