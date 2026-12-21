<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/bulk-view.php';
$librarySections = currentSections($draft);
$editing = null;
foreach ($librarySections as $candidate) {
    if ($candidate['kind'] === 'links' && $candidate['id'] === $edit) {
        $editing = $candidate;
    }
}
?><?php if ($editing === null): ?>
<div class="editor-grid">
  <section class="panel">
    <h2>أقسام المكتبة في التطبيق</h2>
    <p>رتّب الأقسام بالأسهم، وأخفِ ما لا تريد ظهوره. الأقسام الأساسية تُخفى ولا تُحذف. بعد تغيير الإظهار أو الترتيب انشر مسودة المكتبة من زر النشر العام حتى تصل الإعدادات إلى التطبيق. الفقه المقارن يظهر عند تفعيل القسم ووجود مسألة منشورة في إدارة الفقه المقارن. لا تُعرض المسودات.</p>
    <?php $last = count($librarySections) - 1; ?>
    <?php if (count(array_filter($librarySections, static fn (array $s): bool => $s['kind'] !== 'builtin')) > 0): ?>
      <?php bulkForm('bulk-sections', 'delete', $revision, ['op' => 'sections'], 'حذف الأقسام المحددة', 'تحديد كل الأقسام الإضافية'); ?>
    <?php endif; ?>
    <?php foreach ($librarySections as $index => $item): ?>
      <div class="row section-row<?= ($item['visible'] ?? true) ? '' : ' hidden-section' ?>">
        <span class="section-name">
          <?php if ($item['kind'] !== 'builtin') bulkCheckbox('bulk-sections', $item['id'], 'تحديد ' . sectionLabel($item)); ?>
          <strong><?= e(sectionLabel($item)) ?></strong>
          <span class="badge"><?= $item['kind'] === 'builtin' ? 'أساسي' : 'روابط · ' . e(count($item['items'] ?? [])) . ' / مواسم · ' . e(count($item['seasons'] ?? [])) ?></span>
          <?php if (!($item['visible'] ?? true)): ?><span class="badge muted">مخفي</span><?php endif; ?>
        </span>
        <span class="section-actions">
          <form method="post"><?php controls('save', $revision); ?><input type="hidden" name="op" value="up"><input type="hidden" name="id" value="<?= e($item['id']) ?>"><button class="quiet" aria-label="تحريك لأعلى" <?= $index === 0 ? 'disabled' : '' ?>>↑</button></form>
          <form method="post"><?php controls('save', $revision); ?><input type="hidden" name="op" value="down"><input type="hidden" name="id" value="<?= e($item['id']) ?>"><button class="quiet" aria-label="تحريك لأسفل" <?= $index === $last ? 'disabled' : '' ?>>↓</button></form>
          <form method="post"><?php controls('save', $revision); ?><input type="hidden" name="op" value="toggle"><input type="hidden" name="id" value="<?= e($item['id']) ?>"><button class="quiet"><?= ($item['visible'] ?? true) ? 'إخفاء' : 'إظهار' ?></button></form>
          <?php if ($item['kind'] !== 'builtin'): ?>
            <a class="button quiet" href="<?= e(route($section, '', $item['id'])) ?>">تعديل</a>
            <form method="post"><?php controls('delete', $revision); ?><input type="hidden" name="id" value="<?= e($item['id']) ?>"><button class="quiet danger">حذف</button></form>
          <?php endif; ?>
        </span>
      </div>
    <?php endforeach; ?>
  </section>
  <section class="panel">
    <h2>إضافة قسم جديد</h2>
    <p>مثلًا «السيرة النبوية». بعد الإضافة افتح «تعديل» وأضف المواسم والحلقات والتسجيلات أو الروابط.</p>
    <form method="post">
      <?php controls('save', $revision); ?>
      <input type="hidden" name="op" value="add">
      <label>اسم القسم بالعربية<input name="title_ar" required maxlength="120"></label>
      <label>اسم القسم بالإنجليزية<input name="title_en" dir="ltr" required maxlength="120"></label>
      <label>وصف قصير بالعربية (اختياري)<input name="subtitle_ar" maxlength="200"></label>
      <label>وصف قصير بالإنجليزية (اختياري)<input name="subtitle_en" dir="ltr" maxlength="200"></label>
      <button class="primary">إضافة القسم</button>
    </form>
  </section>
</div>
<?php else: ?>
<p><a class="button quiet" href="<?= e(route($section)) ?>">→ كل الأقسام</a></p>
<?php require __DIR__ . '/library-seasons-view.php'; ?>
<div class="editor-grid">
  <section class="panel">
    <h2>روابط «<?= e($editing['title']['ar']) ?>»</h2>
    <?php if (($editing['items'] ?? []) === []): ?><p>لا توجد روابط بعد.</p><?php endif; ?>
    <?php if (($editing['items'] ?? []) !== []): ?>
      <?php bulkForm('bulk-links', 'delete', $revision, ['op' => 'links', 'id' => $editing['id']], 'حذف الروابط المحددة', 'تحديد كل الروابط'); ?>
    <?php endif; ?>
    <?php foreach ($editing['items'] ?? [] as $position => $link): ?>
      <div class="row">
        <span class="section-name"><?php bulkCheckbox('bulk-links', (string) $position, 'تحديد ' . $link['title']['ar']); ?><strong><?= e($link['title']['ar']) ?></strong><bdi dir="ltr" class="url"><?= e($link['url']) ?></bdi></span>
        <form method="post"><?php controls('save', $revision); ?><input type="hidden" name="op" value="remove_item"><input type="hidden" name="id" value="<?= e($editing['id']) ?>"><input type="hidden" name="item" value="<?= e($position) ?>"><button class="quiet danger">إزالة</button></form>
      </div>
    <?php endforeach; ?>
    <h2 class="spaced">إضافة رابط</h2>
    <form method="post">
      <?php controls('save', $revision); ?>
      <input type="hidden" name="op" value="add_item">
      <input type="hidden" name="id" value="<?= e($editing['id']) ?>">
      <label>العنوان بالعربية<input name="item_ar" required maxlength="200"></label>
      <label>العنوان بالإنجليزية<input name="item_en" dir="ltr" required maxlength="200"></label>
      <label>الرابط (فيديو MP4 أو صفحة)<input name="url" type="url" dir="ltr" required placeholder="https://"></label>
      <button class="primary">إضافة الرابط</button>
    </form>
  </section>
  <section class="panel">
    <h2>نوع القسم</h2>
    <p class="hint">يُستخدم للتحقق من روابط موسوعة الحديث: لا تُربط حلقة بحديث كحلقة سيرة أو قصة صحابي إلا إذا أعلنتَ هنا نوع القسم. «بلا نوع» هو الافتراضي.</p>
    <form method="post">
      <?php controls('save', $revision); ?>
      <input type="hidden" name="op" value="content_type">
      <input type="hidden" name="id" value="<?= e($editing['id']) ?>">
      <label>النوع <select name="content_type">
        <?php foreach (['' => 'بلا نوع', 'seerah' => 'السيرة النبوية', 'companions' => 'قصص الصحابة'] as $value => $label): ?>
          <option value="<?= e($value) ?>" <?= ($editing['contentType'] ?? '') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select></label>
      <button class="primary">حفظ النوع</button>
    </form>
    <?php if (isset(HADITH_LIBRARY_SECTION_TYPES[$editing['id']])): ?>
      <form method="post"><?php controls('save', $revision); ?>
        <input type="hidden" name="op" value="declare_hadith_types">
        <button class="quiet">تهيئة نوع السيرة وقصص الصحابة في المسودة</button>
      </form>
    <?php endif; ?>
  </section>
  <section class="panel">
    <h2>اسم القسم</h2>
    <form method="post">
      <?php controls('save', $revision); ?>
      <input type="hidden" name="op" value="rename">
      <input type="hidden" name="id" value="<?= e($editing['id']) ?>">
      <label>بالعربية<input name="title_ar" required maxlength="120" value="<?= e($editing['title']['ar']) ?>"></label>
      <label>بالإنجليزية<input name="title_en" dir="ltr" required maxlength="120" value="<?= e($editing['title']['en']) ?>"></label>
      <label>وصف قصير بالعربية<input name="subtitle_ar" maxlength="200" value="<?= e($editing['subtitle']['ar'] ?? '') ?>"></label>
      <label>وصف قصير بالإنجليزية<input name="subtitle_en" dir="ltr" maxlength="200" value="<?= e($editing['subtitle']['en'] ?? '') ?>"></label>
      <button class="primary">حفظ الاسم</button>
    </form>
  </section>
</div>
<?php endif; ?>
<?php if (m2Enabled() && isset($db) && $db instanceof PDO): $sectionSnapshot = m2SectionsSnapshot($db); $layoutPreview = (isset($m2ViewData) && is_array($m2ViewData['layout_preview'] ?? null)) ? $m2ViewData['layout_preview'] : null; ?>
<section class="panel" id="m2-library-layout">
  <h2>M2 — تصدير واستيراد ترتيب الأقسام والروابط (مسودة فقط)</h2>
  <p>تصدير/استعادة JSON يحافظ على المعرّفات القديمة والأقسام الأساسية والأقسام الإضافية القائمة، ويرفض الحقول المجهولة والروابط غير الآمنة أو غير HTTPS وتعديل الموسومات/الحلقات/الوسائط (تبقى مملوكة للخادم) ويحافظ على المراجع. المعاينة تعرض الفروق والتبعيات قبل الحفظ. لا يُنشر شيء تلقائيًا.</p>
  <details><summary>عرض JSON الحالي (مراجعة <?= e((string) $sectionSnapshot['revision']) ?>)</summary>
    <textarea readonly dir="ltr" rows="12"><?= e(json_encode($sectionSnapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?></textarea>
  </details>
  <form method="post">
    <?php controls('m2_layout_preview', $revision); ?>
    <input type="hidden" name="library_revision" value="<?= e((string) $revision) ?>">
    <label>حزمة JSON للترتيب والروابط<textarea name="layout_json" dir="ltr" rows="8" required></textarea></label>
    <button class="primary">فحص الفروق والتبعيات (معاينة)</button>
  </form>
  <?php if ($layoutPreview !== null): ?>
  <div class="alert <?= !empty($layoutPreview['destructive']) ? 'warn' : '' ?>" role="status">
    <p><strong>معاينة قبل الحفظ</strong> — المراجعة <?= e((string) $layoutPreview['libraryRevision']) ?> · الأقسام: <?= e((string) $layoutPreview['counts']['before']) ?> ← <?= e((string) $layoutPreview['counts']['after']) ?> · التغييرات: <?= e((string) $layoutPreview['counts']['changed']) ?></p>
    <?php if (!empty($layoutPreview['diff']['removed'])): ?><p><strong>محذوف:</strong> <?= e(implode('، ', $layoutPreview['diff']['removed'])) ?></p><?php endif; ?>
    <?php if (!empty($layoutPreview['diff']['added'])): ?><p><strong>مضاف:</strong> <?= e(implode('، ', $layoutPreview['diff']['added'])) ?></p><?php endif; ?>
    <?php if (!empty($layoutPreview['diff']['changes'])): ?>
      <details open><summary>الفروق التفصيلية</summary>
      <table class="m2-table"><thead><tr><th>القسم</th><th>النوع</th><th>الفروق</th></tr></thead><tbody>
      <?php foreach ($layoutPreview['diff']['changes'] as $change): ?><tr><td><bdi><?= e((string) $change['id']) ?></bdi></td><td><?= e((string) $change['type']) ?></td><td><bdi dir="ltr"><?= e(json_encode($change['fields'] ?? ['order' => $change['order'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></bdi></td></tr><?php endforeach; ?>
      </tbody></table></details>
    <?php endif; ?>
    <details><summary>تبعيات الأقسام (روابط/مواسم/حلقات/وسائط)</summary>
      <table class="m2-table"><thead><tr><th>القسم</th><th>روابط</th><th>مواسم</th><th>حلقات</th><th>وسائط</th></tr></thead><tbody>
      <?php foreach ($layoutPreview['dependencies'] as $dep): ?><tr><td><bdi><?= e((string) $dep['id']) ?></bdi></td><td><?= e((string) $dep['items']) ?></td><td><?= e((string) $dep['seasons']) ?></td><td><?= e((string) $dep['episodes']) ?></td><td><?= e((string) $dep['media']) ?></td></tr><?php endforeach; ?>
      </tbody></table></details>
  </div>
  <form method="post">
    <?php controls('m2_layout_import', $revision); ?>
    <input type="hidden" name="library_revision" value="<?= e((string) $layoutPreview['libraryRevision']) ?>">
    <input type="hidden" name="layout_json" value="<?= e((string) ($m2ViewData['layout_raw'] ?? '')) ?>">
    <label class="check"><input type="checkbox" name="confirm" value="yes" required> راجعت الفروق والتبعيات وأؤكد الحفظ في المسودة فقط دون نشر.</label>
    <button class="primary">تطبيق التخطيط بعد المعاينة</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
