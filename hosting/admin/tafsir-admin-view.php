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
$statusLabels = ['draft' => 'مسودة', 'review' => 'مراجعة', 'published' => 'منشور', 'archived' => 'مسحوب'];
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
            $ayahError = 'لا يوجد نص منشور لهذه الآية بعد.';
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
    $name = $surahs[$surah - 1][0] ?? ('سورة ' . $surah);
    return $name . ' · ' . $number;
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
  <h2>إدارة التفاسير — Tafsir Management</h2>
  <p>التفاسير تُحفظ في مساحة خاصة خارج الويب، ويُنشر منها ملف مضغوط واحد لكل إصدار مع بصمة SHA-256. التطبيق والموقع يقرآن <bdi>tafsir-data/manifest.json</bdi> ولا يتصلان بأي مزوّد تفسير خارجي.</p>
  <div class="row">
    <span>المنشور الآن: <strong><?= e((string) count(array_filter($books, fn (array $b): bool => tafsirCurrentVersion($db, (string) $b['id']) !== null))) ?></strong> من <?= e((string) count($books)) ?> تفسير</span>
    <span class="section-actions">
      <a class="button quiet" href="/tafsir-data/manifest.json" target="_blank" rel="noopener">manifest المنشور</a>
      <form method="post"><?php controls('tafsir_export'); ?><button class="quiet">تصدير نسخة احتياطية</button></form>
      <form method="post"><?php controls('tafsir_rebuild'); ?><button class="quiet">إعادة بناء الملفات</button></form>
    </span>
  </div>
  <p><small>لا تُرفع قواعد البيانات إلى GitHub. الاستيراد هنا يحفظ الملف في <bdi>.madar-admin/tafsir/</bdi>، والنشر ينسخ المضغوط إلى <bdi>public_html/tafsir-data/</bdi>.</small></p>
</section>

<section class="panel">
  <div class="row head">
    <h2>التفاسير</h2>
    <a class="button quiet" href="<?= e($link(['tafsir_add' => '1'])) ?>#tafsir-form">إضافة تفسير</a>
  </div>
  <?php if ($books === []): ?><p>لا توجد تفاسير بعد.</p><?php endif; ?>
  <div class="entry-list">
    <?php foreach ($books as $book): $bookCurrent = tafsirCurrentVersion($db, (string) $book['id']); $bookVersions = tafsirVersions($db, (string) $book['id']); ?>
      <div class="row">
        <span class="section-name">
          <a href="<?= e($link(['tafsir_book' => $book['id']])) ?>" <?= $book['id'] === $selectedId ? 'aria-current="page"' : '' ?>><strong><?= e($book['name_ar']) ?></strong></a>
          <bdi dir="ltr"><?= e($book['id']) ?></bdi>
          <span class="badge<?= $book['language'] === 'ar' ? '' : ' muted' ?>"><?= $book['language'] === 'ar' ? 'العربية' : 'English' ?></span>
          <?php if ((int) $book['enabled'] !== 1): ?><span class="badge muted">معطّل</span><?php endif; ?>
          <?php if ($bookCurrent !== null): ?><span class="badge published">v<?= e($bookCurrent['version']) ?></span><?php else: ?><span class="badge muted">غير منشور</span><?php endif; ?>
        </span>
        <span class="section-actions">
          <bdi><?= e((string) count($bookVersions)) ?> إصدار</bdi>
          <a class="button quiet" href="<?= e($link(['tafsir_book' => $book['id']])) ?>#tafsir-form">تعديل</a>
        </span>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<?php if ($editing || $selectedBook !== null): ?>
<section class="panel" id="tafsir-form">
  <h2><?= $editing && $selectedBook === null ? 'إضافة تفسير' : 'بيان التفسير' ?></h2>
  <form method="post">
    <?php controls('tafsir_book_save'); ?>
    <div class="fields">
      <label>المعرّف (بالإنجليزية)<input name="book_id" dir="ltr" required pattern="[a-z0-9][a-z0-9-]*" value="<?= e((string) ($selectedBook['id'] ?? '')) ?>" <?= $selectedBook !== null ? 'readonly' : '' ?> placeholder="ar-ibn-kathir"></label>
      <label>اللغة<select name="language">
        <?php foreach (['ar' => 'العربية', 'en' => 'English'] as $code => $label): ?>
          <option value="<?= e($code) ?>" <?= ($selectedBook['language'] ?? 'ar') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select></label>
      <label>الاسم بالعربية<input name="name" required maxlength="120" value="<?= e((string) ($selectedBook['name_ar'] ?? '')) ?>"></label>
      <label>الاسم بالإنجليزية<input name="name_en" dir="ltr" value="<?= e((string) ($selectedBook['name_en'] ?? '')) ?>"></label>
      <label>المؤلف<input name="author" value="<?= e((string) ($selectedBook['author_ar'] ?? '')) ?>"></label>
      <label>المؤلف بالإنجليزية<input name="author_en" dir="ltr" value="<?= e((string) ($selectedBook['author_en'] ?? '')) ?>"></label>
      <label>المصدر<input name="source" value="<?= e((string) ($selectedBook['source'] ?? 'Quranic Universal Library (QUL)')) ?>"></label>
      <label>رابط المصدر<input name="source_url" dir="ltr" type="url" value="<?= e((string) ($selectedBook['source_url'] ?? '')) ?>"></label>
      <label>الترخيص / حقوق الاستخدام<input name="licence" value="<?= e((string) ($selectedBook['licence'] ?? '')) ?>"></label>
      <label>الترتيب<input name="sort_order" type="number" min="0" max="999" value="<?= e((string) ($selectedBook['sort_order'] ?? count($books) + 1)) ?>"></label>
      <label>الحالة<select name="enabled">
        <option value="1" <?= (int) ($selectedBook['enabled'] ?? 1) === 1 ? 'selected' : '' ?>>مفعّل</option>
        <option value="0" <?= (int) ($selectedBook['enabled'] ?? 1) === 0 ? 'selected' : '' ?>>معطّل (يُخفى من التطبيق)</option>
      </select></label>
    </div>
    <label>وصف بالعربية<textarea name="description" rows="3"><?= e((string) ($selectedBook['description_ar'] ?? '')) ?></textarea></label>
    <label>وصف بالإنجليزية<textarea name="description_en" dir="ltr" rows="3"><?= e((string) ($selectedBook['description_en'] ?? '')) ?></textarea></label>
    <button class="primary">حفظ البيان</button>
  </form>
  <?php if ($selectedBook !== null && $current === null): ?>
    <form method="post" onsubmit="return confirm('حذف هذا التفسير وكل إصداراته غير المنشورة؟')">
      <?php controls('tafsir_book_delete'); ?>
      <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
      <button class="quiet danger">حذف التفسير</button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($selectedBook !== null): ?>
<section class="panel" id="tafsir-upload">
  <h2>رفع إصدار</h2>
  <p>ارفع <bdi>.db</bdi> مع <bdi>.json</bdi>، أو <bdi>.db.gz</bdi>، أو ملف <bdi>.zip</bdi> يحتويهما. يُفحص الملف قبل الحفظ: سلامة SQLite، تغطية 114 سورة و6236 آية، الإحالات المشتركة، والنصوص الفارغة.</p>
  <form method="post" enctype="multipart/form-data">
    <?php controls('tafsir_upload'); ?>
    <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
    <div class="fields">
      <label>رقم الإصدار<input name="version" dir="ltr" required pattern="[0-9]+\.[0-9]+\.[0-9]+" value="<?= e((string) ($current['version'] ?? '1.0.0')) ?>"></label>
      <label>ملاحظات الاستيراد<input name="notes" value=""></label>
    </div>
    <label>الملفات<input type="file" name="tafsir_files[]" accept=".db,.sqlite,.sqlite3,.json,.gz,.zip" multiple required></label>
    <button class="primary">فحص وحفظ كمسودة</button>
  </form>
  <details>
    <summary>استيراد جماعي (ZIP)</summary>
    <p>ملف ZIP واحد بالشكل <bdi dir="ltr">&lt;book-id&gt;/&lt;version&gt;/tafsir.db[.gz]</bdi> مع <bdi dir="ltr">tafsir.json</bdi> اختياريًا. كل زوج يُفحص ويُحفظ كمسودة مستقلة، والتقرير يسمّي ما فشل.</p>
    <form method="post" enctype="multipart/form-data">
      <?php controls('tafsir_bundle'); ?>
      <label>ملف ZIP<input type="file" name="bundle" accept=".zip" required></label>
      <button class="primary">استيراد الكل</button>
    </form>
  </details>
</section>

<section class="panel">
  <h2>إصدارات «<?= e($selectedBook['name_ar']) ?>»</h2>
  <?php if ($versions === []): ?><p>لا توجد إصدارات مرفوعة بعد.</p><?php endif; ?>
  <?php foreach ($versions as $version): $problems = json_decode((string) $version['problems'], true) ?: []; ?>
    <div class="row">
      <span class="section-name">
        <strong><bdi>v<?= e($version['version']) ?></bdi></strong>
        <span class="<?= e($badgeClass[$version['status']] ?? 'badge') ?>"><?= e($statusLabels[$version['status']] ?? $version['status']) ?></span>
        <bdi><?= e(arabicDigits((string) $version['coverage_ayahs'])) ?> آية · <?= e(arabicDigits((string) $version['text_entries'])) ?> نص مقطع</bdi>
        <?php if ($problems !== []): ?><span class="badge warn"><?= e((string) count($problems)) ?> ملاحظة</span><?php endif; ?>
        <?php if ($version['artifact_bytes'] !== null): ?><bdi><?= e(feedSizeLabel((int) $version['artifact_bytes'])) ?></bdi><?php endif; ?>
      </span>
      <span class="section-actions">
        <a class="button quiet" href="<?= e($link(['tafsir_book' => $selectedId, 'preview' => $version['version']])) ?>#tafsir-preview">معاينة</a>
        <?php if ($version['status'] === 'draft'): ?>
          <form method="post"><?php controls('tafsir_review'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><button class="quiet">اعتماد للمراجعة</button></form>
        <?php endif; ?>
        <?php if ($version['status'] === 'review'): ?>
          <form method="post"><?php controls('tafsir_back_to_draft'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><button class="quiet">إرجاع لمسودة</button></form>
        <?php endif; ?>
        <?php if (in_array($version['status'], ['review', 'archived'], true)): ?>
          <form method="post" onsubmit="return confirm('نشر v<?= e($version['version']) ?>؟ سيصبح هو ما يقرأه التطبيق والموقع.')">
            <?php controls('tafsir_publish'); ?>
            <input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><input type="hidden" name="confirmed" value="yes">
            <button class="primary">نشر</button>
          </form>
        <?php endif; ?>
        <?php if ($version['status'] === 'published'): ?>
          <form method="post" onsubmit="return confirm('إيقاف نشر هذا التفسير؟ سيُزال من manifest ولن يظهر للقراء.')">
            <?php controls('tafsir_unpublish'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><button class="quiet danger">إيقاف النشر</button>
          </form>
        <?php endif; ?>
        <?php if ($version['status'] !== 'published'): ?>
          <form method="post" onsubmit="return confirm('حذف الإصدار v<?= e($version['version']) ?> وملفاته الخاصة؟')">
            <?php controls('tafsir_version_delete'); ?><input type="hidden" name="book_id" value="<?= e($selectedId) ?>"><input type="hidden" name="version" value="<?= e($version['version']) ?>"><button class="quiet danger">حذف</button>
          </form>
        <?php endif; ?>
      </span>
    </div>
    <?php if ($problems !== []): ?>
      <details><summary>تفاصيل الفحص</summary>
        <ul>
          <?php foreach ($problems as $problem): ?>
            <li><strong><?= e(tafsirProblemLabel((string) ($problem[0] ?? ''))) ?></strong>: <?= e((string) ($problem[1] ?? '')) ?>
              <?php if (!empty($problem[2])): ?><br><bdi dir="ltr"><?= e(implode('، ', array_map('strval', (array) $problem[2]))) ?></bdi><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </details>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if ($current !== null): ?>
    <p><small>المنشور الحالي: <bdi>v<?= e($current['version']) ?></bdi> — <bdi dir="ltr"><?= e(substr((string) $current['artifact_sha256'], 0, 24)) ?>…</bdi></small></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($draftPreview !== null): ?>
<section class="panel" id="tafsir-preview">
  <h2>معاينة v<?= e($draftPreview['version']['version']) ?> قبل الاعتماد</h2>
  <p>عيّنة من أربع آيات، بالنص الأصلي داخل قاعدة البيانات (بلا تعديل). الآيات التي تشترك في مقطع تُعرض من رأس المقطع.</p>
  <?php foreach ($draftPreview['samples'] as $sample): ?>
    <div class="row"><span><strong><?= e($ayahLabel($sample['ayah'])) ?></strong> <bdi dir="ltr"><?= e($sample['ayah']) ?></bdi></span></div>
    <?php if ($sample['text'] === null): ?>
      <p><small>لا نص لهذه الآية في هذا الملف.</small></p>
    <?php else: ?>
      <details><summary>عرض النص (<?= e(arabicDigits((string) mb_strlen(tafsirPlainText($sample['text'])))) ?> حرفًا)</summary>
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
  <h2>البحث داخل نصوص التفسير</h2>
  <form method="get" action="./#tafsir-search">
    <input type="hidden" name="section" value="tafsir">
    <div class="fields">
      <label>التفسير<select name="search_book">
        <?php foreach ($books as $book): ?><option value="<?= e($book['id']) ?>" <?= $book['id'] === $searchBook ? 'selected' : '' ?>><?= e($book['name_ar']) ?></option><?php endforeach; ?>
      </select></label>
      <label>الكلمة<input type="search" name="q" value="<?= e($search) ?>" minlength="2" required></label>
    </div>
    <button class="primary">بحث</button>
  </form>
  <?php if ($searchError !== null): ?><p role="alert"><?= e($searchError) ?></p><?php endif; ?>
  <?php if ($searchResult !== null): ?>
    <p><?= e(arabicDigits((string) $searchResult['total'])) ?> نتيجة</p>
    <?php foreach ($searchResult['hits'] as $hit): ?>
      <div class="row">
        <span><a href="<?= e($link(['tafsir_book' => $searchBook, 'ayah' => $hit['ayah']])) ?>#tafsir-ayah"><?= e($ayahLabel($hit['ayah'])) ?></a>
          <small><?= e(mb_substr($hit['excerpt'], 0, 160)) ?>…</small></span>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</section>

<?php if ($selectedBook !== null && $current !== null): ?>
<section class="panel" id="tafsir-ayah">
  <h2>تفسير آية وتعديله</h2>
  <form method="get" action="./#tafsir-ayah">
    <input type="hidden" name="section" value="tafsir">
    <input type="hidden" name="tafsir_book" value="<?= e($selectedId) ?>">
    <label>الآية (سورة:آية)<input name="ayah" dir="ltr" required pattern="[0-9]{1,3}:[0-9]{1,3}" value="<?= e($ayah) ?>" placeholder="2:255"></label>
    <button class="quiet">عرض</button>
  </form>
  <?php if ($ayahError !== null): ?><p role="alert"><?= e($ayahError) ?></p><?php endif; ?>
  <?php if ($ayahData !== null): ?>
    <div class="row head">
      <h3><?= e($ayahLabel($ayahData['group'])) ?></h3>
      <span>
        <?php if (count($ayahData['ayahs']) > 1): ?><span class="badge">مقطع <?= e($ayahData['from']) ?>–<?= e($ayahData['to']) ?> (<?= e(arabicDigits((string) count($ayahData['ayahs']))) ?> آية)</span><?php endif; ?>
        <?php if ($ayahEdit !== null): ?><span class="badge warn">معدّل من المالك</span><?php endif; ?>
        <bdi>v<?= e($ayahData['version']) ?></bdi>
      </span>
    </div>
    <p><small>المصدر: <?= e($ayahData['source']) ?> · <bdi dir="ltr"><?= e($ayahData['source_url']) ?></bdi></small></p>
    <p><small>تجميع المقطع كما نشره المصدر: تعديل نص المقطع يسري على كل آياته (<?= e(arabicDigits((string) count($ayahData['ayahs']))) ?>).</small></p>
    <?php if ($ayahEdit !== null): ?>
      <details><summary>النص الأصلي قبل التعديل</summary>
        <div class="tafsir-preview" dir="<?= e($ayahData['direction']) ?>"><?= tafsirSafeHtml((string) $ayahEdit['original_text']) ?></div>
      </details>
    <?php endif; ?>
    <form method="post">
      <?php controls('tafsir_edit_save'); ?>
      <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
      <input type="hidden" name="ayah_key" value="<?= e($ayahData['group']) ?>">
      <label>نص التفسير (HTML بوسوم آمنة فقط)<textarea name="text" rows="14" dir="<?= e($ayahData['direction']) ?>" required><?= e($ayahEdit !== null ? (string) $ayahEdit['text'] : (string) $ayahData['text']) ?></textarea></label>
      <label>سبب التعديل<input name="note" maxlength="300" value=""></label>
      <button class="primary">حفظ التعديل</button>
    </form>
    <?php if ($ayahEdit !== null): ?>
      <form method="post" onsubmit="return confirm('إعادة النص الأصلي لهذه الآية؟')">
        <?php controls('tafsir_edit_revert'); ?>
        <input type="hidden" name="book_id" value="<?= e($selectedId) ?>">
        <input type="hidden" name="ayah_key" value="<?= e($ayahData['group']) ?>">
        <button class="quiet danger">إعادة النص الأصلي</button>
      </form>
    <?php endif; ?>
    <p><small>التعديل لا يغيّر قاعدة البيانات المنشورة: يُحفظ في <bdi>edits.json</bdi> ويطبّقه القارئ، ويظهر بعد إعادة النشر. النص الأصلي يبقى في السجل دائمًا.</small></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($edits !== []): ?>
<section class="panel">
  <h2>سجل تعديلات الملك</h2>
  <?php foreach ($edits as $edit): ?>
    <div class="row">
      <span><strong><?= e($ayahLabel((string) $edit['ayah_key'])) ?></strong>
        <?php if ($edit['note'] !== ''): ?><small><?= e($edit['note']) ?></small><?php endif; ?></span>
      <span class="section-actions"><bdi><?= e(publishedLabel((int) $edit['created_at'])) ?></bdi>
        <a class="button quiet" href="<?= e($link(['tafsir_book' => $selectedId, 'ayah' => $edit['ayah_key']])) ?>#tafsir-ayah">فتح</a></span>
    </div>
  <?php endforeach; ?>
  <p><small>كل تعديل محفوظ بنصه الأصلي. إعادة النص الأصلي تُبقي السجل وتضيف إشارة إرجاع.</small></p>
</section>
<?php endif; ?>
