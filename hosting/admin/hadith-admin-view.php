<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

hadithMigrate($db);
$tabs = ['dashboard' => 'نظرة عامة', 'books' => 'الكتب والأبواب', 'hadiths' => 'الأحاديث', 'sources' => 'المصادر والتراخيص',
    'import' => 'استيراد وتصدير', 'packages' => 'حزم التطبيق', 'relationships' => 'العلاقات'];
if (in_array($user['role'], HADITH_ROLES_REVIEW, true)) $tabs['archive'] = 'الأرشيف والسجل';
/** A bilingual text input pair for the structured editor. */
$formPair = static function (string $name, string $label, array $value, bool $long = true): void {
    $field = static fn (string $lang, string $dir): string => '<label>' . e($label) . ' (' . strtoupper($lang) . ')'
        . ($long ? '<textarea rows="3" name="' . e($name . '_' . $lang) . '" lang="' . $lang . '" dir="' . $dir . '">' . e($value[$lang] ?? '') . '</textarea>'
            : '<input name="' . e($name . '_' . $lang) . '" lang="' . $lang . '" dir="' . $dir . '" value="' . e($value[$lang] ?? '') . '">') . '</label>';
    echo '<div class="row">' . $field('ar', 'rtl') . $field('en', 'ltr') . '</div>';
};
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'dashboard';
$hLink = static fn (array $query): string => './?' . http_build_query(['section' => 'hadith_editor'] + $query);
$pretty = static fn (mixed $value): string => hadithJson($value, true);
$canReview = in_array($user['role'], HADITH_ROLES_REVIEW, true);
$title = static fn (?array $body): string => $body === null ? '' : (hadithText($body['title'] ?? null, 'ar') ?: hadithText($body['title'] ?? null, 'en')
    ?: mb_substr(hadithText($body['text'] ?? null, 'ar') ?: hadithText($body['name'] ?? null, 'ar'), 0, 80));
$selectedId = is_string($_GET['id'] ?? null) && strlen($_GET['id']) <= 90 ? $_GET['id'] : '';
$templates = [
    'hadith' => ['stableId' => 'mh:example-1', 'legacyId' => null, 'title' => ['ar' => '', 'en' => ''], 'text' => ['ar' => '', 'en' => ''],
        'narrator' => ['id' => null, 'ar' => '', 'en' => ''], 'explanation' => ['ar' => '', 'en' => ''], 'takhrij' => ['ar' => '', 'en' => ''],
        'sources' => ['text' => null, 'translation' => null, 'explanation' => null], 'sourceVersion' => '', 'references' => [], 'gradings' => [],
        'benefits' => [], 'words' => [], 'topics' => [], 'entries' => [['bookId' => '', 'chapterId' => null, 'number' => '', 'order' => 1, 'edition' => '']]],
    'book' => ['id' => 'example-book', 'title' => ['ar' => '', 'en' => ''], 'author' => ['ar' => '', 'en' => ''], 'description' => ['ar' => '', 'en' => ''],
        'edition' => '', 'sortOrder' => 1, 'expectedCount' => null, 'visibility' => 'visible'],
    'chapter' => ['id' => 'example-chapter', 'bookId' => '', 'parentId' => null, 'title' => ['ar' => '', 'en' => ''], 'sortOrder' => 1],
    'topic' => ['id' => 'example-topic', 'parentId' => null, 'title' => ['ar' => '', 'en' => ''], 'sortOrder' => 1],
    'relationship' => ['sourceHadithId' => 'mh:example-1', 'targetType' => 'article', 'targetId' => '', 'relationType' => 'thematic',
        'description' => ['ar' => '', 'en' => ''], 'evidence' => [['sourceId' => null, 'reference' => '', 'note' => ['ar' => '', 'en' => '']]]],
    'source' => ['id' => 'example-source', 'name' => ['ar' => '', 'en' => ''], 'publisher' => '', 'url' => '', 'license' => '', 'version' => '',
        'redistribution' => 'unknown', 'modification' => 'unknown', 'credit' => ['ar' => '', 'en' => ''], 'notes' => ''],
];

$stepForms = static function (string $kind, array $item) use ($canReview): void {
    if (!$canReview) return;
    $button = static function (string $operation, string $label, string $class) use ($kind, $item): void {
        echo '<form method="post" class="inline">';
        controls('hadith_release_preview');
        echo '<input type="hidden" name="items[]" value="' . e($kind . '|' . $item['id'] . '|' . $item['revision']) . '">'
            . '<input type="hidden" name="release_operation" value="' . e($operation) . '">';
        if ($kind === 'hadith' && $operation === 'publish') {
            echo '<label><input type="checkbox" name="include_relationships" value="yes"> ضم العلاقات المؤهلة</label> ';
        }
        echo '<button class="' . e($class) . '">' . e($label) . '</button></form> ';
    };
    if ((int) $item['published_revision'] !== (int) $item['revision'] || $kind === 'hadith') {
        $button('publish', 'معاينة النشر', 'primary');
    }
    if ($item['published_revision'] !== null) $button('withdraw', 'سحب من النشر', 'danger');
};
?>
<section class="panel">
  <h2>موسوعة الحديث النبوي | Hadith Encyclopedia</h2>
  <p>تُحفظ التعديلات كمسودات. اختر الأحاديث أو الكتب، ثم راجع معاينة النشر وأكّدها.</p>
  <nav class="row" aria-label="أقسام الموسوعة">
    <?php foreach ($tabs as $key => $label): ?>
      <a class="button <?= $tab === $key ? 'primary' : 'quiet' ?>" href="<?= e($hLink(['tab' => $key])) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
</section>

<?php if (isset($hadithRelease)): ?>
<?php require __DIR__ . '/hadith-release-view.php'; ?>
<?php endif; ?>

<?php if ($tab === 'dashboard'): ?>
<?php $cov = hadithCoverage($db); $cov['drafts'] += array_sum(array_intersect_key($cov['hadithsByStatus'], array_flip(['pending_review', 'approved', 'rejected']))); ?>
<section class="panel">
  <h2>نظرة عامة</h2>
  <?php foreach (['hadiths' => 'الأحاديث', 'published' => 'المنشورة', 'drafts' => 'المسودات', 'books' => 'الكتب',
      'chapters' => 'الأبواب', 'topics' => 'التصنيفات', 'sources' => 'المصادر', 'missingTranslation' => 'بلا ترجمة إنجليزية', 'missingExplanation' => 'بلا شرح'] as $key => $label): ?>
    <div class="row"><span><?= e($label) ?></span><strong><?= e($cov[$key]) ?></strong></div>
  <?php endforeach; ?>
  <div class="row"><span>آخر تحديث</span><strong><?= $cov['lastUpdate'] ? e(date('Y-m-d H:i', $cov['lastUpdate'])) : '—' ?></strong></div>
</section>
<section class="panel">
  <h2>تغطية الكتب</h2>
  <?php if (!$cov['perBook']): ?><p>لا توجد كتب بعد. الأعداد هنا تُحسب من المحتوى المحفوظ فقط.</p><?php endif; ?>
  <?php foreach ($cov['perBook'] as $book): ?>
    <div class="row">
      <span><a href="<?= e($hLink(['tab' => 'books', 'id' => $book['id']])) ?>"><?= e(hadithText($book['title'], 'ar') ?: $book['id']) ?></a>
        <?= hadithStateChip($book['status']) ?></span>
      <span>
        <bdi><?= e($book['hadiths']) ?><?= $book['expectedCount'] !== null ? ' / ' . e($book['expectedCount']) : '' ?></bdi> حديث
        · منشور <bdi><?= e($book['published']) ?></bdi>
        · ترجمة <bdi><?= e($book['withTranslation']) ?></bdi> · شرح <bdi><?= e($book['withExplanation']) ?></bdi> · درجة <bdi><?= e($book['withGrading']) ?></bdi>
        <?= $book['complete'] ? ' · <strong>مكتمل</strong>' : '' ?>
      </span>
    </div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>حزم البيانات</h2>
  <?php if (!$cov['packages']): ?><p>لم تُبنَ حزم بعد. تُحدّث حزم الكتب عند النشر.</p><?php endif; ?>
  <?php foreach ($cov['packages'] as $package): ?>
    <div class="row"><span><bdi><?= e($package['id']) ?></bdi></span><span><?= e($package['versions']) ?> إصدار · آخر بناء <?= e(date('Y-m-d H:i', (int) $package['built_at'])) ?></span></div>
  <?php endforeach; ?>
</section>

<?php elseif ($tab === 'books'): ?>
<?php
$books = hadithList($db, 'book', [], 200)['rows'];
$selected = $selectedId !== '' && hadithId($selectedId) ? hadithItem($db, 'book', $selectedId) : null;
$record = $selected === null ? $templates['book'] : hadithLatestBody($db, 'book', $selected['id']);
$cov = hadithCoverage($db);
$counts = array_column($cov['perBook'], null, 'id');
?>
<section class="panel">
  <h2>الكتب</h2>
  <?php if ($canReview && $books): ?><form method="post" id="hadith-books-release">
    <?php controls('hadith_release_preview'); ?>
    <input type="hidden" name="release_scope" value="books">
    <label><input type="checkbox" name="include_relationships" value="yes"> ضم العلاقات المؤهلة</label>
    <button class="primary">معاينة نشر الكتب المحددة وأحاديثها</button>
  </form><?php endif; ?>
  <?php foreach ($books as $book): $body = hadithLatestBody($db, 'book', $book['id']); ?>
    <div class="row">
      <span><?php if ($canReview): ?><input type="checkbox" form="hadith-books-release" name="items[]" value="<?= e('book|' . $book['id'] . '|' . $book['revision']) ?>" aria-label="تحديد <?= e($title($body)) ?>"><?php endif; ?>
        <a href="<?= e($hLink(['tab' => 'books', 'id' => $book['id']])) ?>"><?= e($title($body) ?: $book['id']) ?></a>
        <?= hadithStateChip($book['status']) ?>
        <?= ($body['visibility'] ?? 'visible') === 'hidden' ? ' · مخفي' : '' ?></span>
      <span><bdi><?= e($counts[$book['id']]['hadiths'] ?? 0) ?></bdi> حديث · ترتيب <bdi><?= e($body['sortOrder']) ?></bdi></span>
    </div>
  <?php endforeach; ?>
  <?php if (!$books): ?><p>لا توجد كتب. أضف كتابًا من النموذج أدناه.</p><?php endif; ?>
</section>
<section class="panel" id="hadith-record">
  <h2><?= $selected ? 'تعديل كتاب' : 'إضافة كتاب' ?></h2>
  <p>الإخفاء والإظهار عبر <code>visibility</code>، والترتيب عبر <code>sortOrder</code>، وغلاف اختياري برابط <code>coverUrl</code> يبدأ بـ https. رفع الغلاف من الجهاز غير متاح بعد.</p>
  <?php if ($selected): ?>
  <form method="post" class="structured">
    <?php controls('hadith_save_form'); ?><input type="hidden" name="kind" value="book"><input type="hidden" name="id" value="<?= e($selected['id']) ?>">
    <input type="hidden" name="revision" value="<?= e($selected['revision']) ?>">
    <fieldset><legend>نموذج التحرير</legend>
      <?php $formPair('title', 'العنوان', $record['title'], false); $formPair('author', 'المؤلف', $record['author'], false); $formPair('description', 'الوصف', $record['description']); ?>
      <label>الطبعة <input name="edition" value="<?= e($record['edition'] ?? '') ?>" maxlength="200"></label>
      <label>رابط الغلاف (https) <input name="cover_url" dir="ltr" value="<?= e($record['coverUrl'] ?? '') ?>"></label>
      <button class="primary">حفظ مسودة من النموذج</button>
    </fieldset>
  </form>
  <?php endif; ?>
  <?php if ($selected): ?><details class="json-raw"><summary>تحرير السجل كاملًا (كل الحقول)</summary><?php endif; ?>
  <form method="post">
    <?php controls('hadith_save'); ?><input type="hidden" name="kind" value="book">
    <input type="hidden" name="revision" value="<?= e($selected['revision'] ?? 0) ?>">
    <label>السجل (JSON)<textarea name="record" rows="16" dir="ltr" spellcheck="false" data-structured><?= e(($error !== null && ($_POST["action"] ?? "") === "hadith_save") ? (string) ($_POST["record"] ?? "") : $pretty($record)) ?></textarea></label>
    <button class="primary">حفظ المسودة</button>
  </form>
  <?php if ($selected): ?></details><?php endif; ?>
  <?php if ($selected): ?><div class="row"><span>الحالة: <?= e(hadithStatusLabel($selected['status'])) ?> · إصدار <bdi><?= e($selected['revision']) ?></bdi></span><span><?php $stepForms('book', $selected); ?></span></div><?php endif; ?>
</section>
<?php if ($selected): ?>
<?php
$chapters = array_filter(hadithList($db, 'chapter', [], 200)['rows'], static fn (array $c): bool => (hadithLatestBody($db, 'chapter', $c['id'])['bookId'] ?? '') === $selected['id']);
$chapterId = is_string($_GET['chapter'] ?? null) && hadithId($_GET['chapter']) ? hadithItem($db, 'chapter', $_GET['chapter']) : null;
$chapterRecord = $chapterId === null ? ['bookId' => $selected['id']] + $templates['chapter'] : hadithLatestBody($db, 'chapter', $chapterId['id']);
?>
<section class="panel">
  <h2>الأبواب</h2>
  <?php foreach ($chapters as $chapter): $body = hadithLatestBody($db, 'chapter', $chapter['id']); ?>
    <div class="row"><span><a href="<?= e($hLink(['tab' => 'books', 'id' => $selected['id'], 'chapter' => $chapter['id']])) ?>"><?= e($title($body)) ?></a>
      <?= hadithStateChip($chapter['status']) ?></span>
      <span><?php $stepForms('chapter', $chapter); ?></span></div>
  <?php endforeach; ?>
  <?php if ($chapterId !== null): ?>
  <form method="post" class="structured">
    <?php controls('hadith_save_form'); ?><input type="hidden" name="kind" value="chapter"><input type="hidden" name="id" value="<?= e($chapterId['id']) ?>">
    <input type="hidden" name="revision" value="<?= e($chapterId['revision']) ?>">
    <fieldset><legend>نموذج تحرير الباب</legend>
      <?php $formPair('title', 'العنوان', $chapterRecord['title'], false); $formPair('intro', 'المقدمة', $chapterRecord['intro']); $formPair('description', 'الوصف', $chapterRecord['description']); ?>
      <p>الآيات المرتبطة (<code>quranRefs</code>) والباب الأب (<code>parentId</code>) في مربع JSON أدناه.</p>
      <button class="primary">حفظ مسودة الباب من النموذج</button>
    </fieldset>
  </form>
  <?php endif; ?>
  <form method="post">
    <?php controls('hadith_save'); ?><input type="hidden" name="kind" value="chapter"><input type="hidden" name="revision" value="<?= e($chapterId['revision'] ?? 0) ?>">
    <label>باب (JSON)<textarea name="record" rows="9" dir="ltr" spellcheck="false" data-structured><?= e($pretty($chapterRecord)) ?></textarea></label>
    <button class="primary">حفظ مسودة الباب</button>
  </form>
</section>
<?php endif; ?>

<?php elseif ($tab === 'hadiths'): ?>
<?php
$filter = hadithAdminFilters($_GET);
$advancedLinks = array_filter(array_intersect_key($filter, array_flip(['narrator', 'source', 'topic', 'chapter', 'text', 'missing'])), static fn (?string $v): bool => $v !== null && $v !== '');
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$list = hadithList($db, 'hadith', $filter, 50, ($page - 1) * 50);
$selected = $selectedId !== '' && hadithStableId($selectedId) ? hadithItem($db, 'hadith', $selectedId) : null;
$record = $selected === null ? $templates['hadith'] : hadithLatestBody($db, 'hadith', $selected['id']);
$allBooks = hadithList($db, 'book', [], 200)['rows'];
?>
<section class="panel">
  <h2>الأحاديث (<?= e($list['total']) ?>)</h2>
  <form method="get" class="inline">
    <input type="hidden" name="section" value="hadith_editor"><input type="hidden" name="tab" value="hadiths">
    <label>الحالة <select name="status"><option value="">الكل</option><?php foreach (['draft', 'published', 'archived'] as $s): ?><option value="<?= e($s) ?>" <?= $filter['status'] === $s ? 'selected' : '' ?>><?= e(hadithStatusLabel($s)) ?></option><?php endforeach; ?></select></label>
    <label>الكتاب <select name="book"><option value="">الكل</option><?php foreach ($allBooks as $b): ?><option value="<?= e($b['id']) ?>" <?= $filter['bookId'] === $b['id'] ? 'selected' : '' ?>><?= e($b['id']) ?></option><?php endforeach; ?></select></label>
    <label>المعرّف يبدأ بـ <input name="q" value="<?= e($filter['query'] ?? '') ?>" maxlength="64" dir="ltr"></label>
    <label>الراوي (اسم أو معرّف) <input name="narrator" value="<?= e($filter['narrator'] ?? '') ?>" maxlength="100"></label>
    <label>المصدر <input name="source" value="<?= e($filter['source'] ?? '') ?>" maxlength="64" dir="ltr"></label>
    <label>الموضوع <input name="topic" value="<?= e($filter['topic'] ?? '') ?>" maxlength="64" dir="ltr"></label>
    <label>الباب <input name="chapter" value="<?= e($filter['chapter'] ?? '') ?>" maxlength="64" dir="ltr"></label>
    <label>نص يحتويه <input name="text" value="<?= e($filter['text'] ?? '') ?>" maxlength="100"></label>
    <label>ينقصه <select name="missing"><option value="">—</option><?php foreach (['translation' => 'الترجمة', 'explanation' => 'الشرح', 'takhrij' => 'التخريج', 'grading' => 'الدرجة', 'narrator' => 'الراوي', 'benefits' => 'الفوائد', 'words' => 'معاني الكلمات', 'reference' => 'المرجع'] as $value => $label): ?><option value="<?= e($value) ?>" <?= ($filter['missing'] ?? '') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
    <button class="quiet">تصفية</button>
  </form>
  <form method="post" class="fiqh-bulk" id="hadith-bulk-form" data-bulk>
    <?php controls('hadith_release_preview'); ?>
    <?php if ($list['rows']): ?>
      <div class="row">
        <label hidden><input type="checkbox" data-bulk-all> تحديد كل أحاديث الصفحة</label>
        <span data-bulk-count role="status" aria-live="polite">لم يُحدَّد شيء</span>
      </div>
    <?php endif; ?>
    <?php foreach ($list['rows'] as $row): $body = hadithRevisionBody($db, 'hadith', $row['id'], (int) $row['revision']); ?>
      <div class="row">
        <label><?php if ($canReview): ?><input type="checkbox" data-bulk-item form="hadith-bulk-form" name="items[]" aria-label="تحديد الحديث <?= e($row['id']) ?>" value="<?= e('hadith|' . $row['id'] . '|' . $row['revision']) ?>"><?php endif; ?>
          <a href="<?= e($hLink(['tab' => 'hadiths', 'id' => $row['id'], 'status' => $filter['status'], 'book' => $filter['bookId']])) ?>#hadith-record"><bdi><?= e($row['id']) ?></bdi> — <?= e($title($body)) ?></a></label>
        <span><?= hadithStateChip($row['status']) ?>
          · <bdi>r<?= e($row['revision']) ?></bdi><?= $row['published_revision'] !== null && (int) $row['published_revision'] !== (int) $row['revision'] ? ' · المنشور r' . e($row['published_revision']) : '' ?></span>
      </div>
    <?php endforeach; ?>
    <?php if (!$list['rows']): ?><p>لا توجد أحاديث مطابقة.</p><?php elseif ($canReview): ?>
      <label><input type="checkbox" name="include_relationships" value="yes"> ضم العلاقات المؤهلة</label>
      <button class="primary" data-bulk-submit>معاينة نشر المحدد</button>
      <button class="quiet" name="withdraw_selection" value="yes" data-bulk-submit>معاينة سحب المحدد</button>
    <?php endif; ?>
  </form>
  <?php if ($canReview && $list['total'] > 0): ?><form method="post">
    <?php controls('hadith_release_preview'); ?>
    <input type="hidden" name="release_scope" value="filtered">
    <?php foreach (['status', 'book', 'q', 'narrator', 'source', 'topic', 'chapter', 'text', 'missing'] as $parameter): ?>
      <?php if (is_string($_GET[$parameter] ?? null)): ?><input type="hidden" name="release_filter[<?= e($parameter) ?>]" value="<?= e(mb_substr($_GET[$parameter], 0, 100)) ?>"><?php endif; ?>
    <?php endforeach; ?>
    <label><input type="checkbox" name="include_relationships" value="yes"> ضم العلاقات المؤهلة</label>
    <button class="primary">معاينة نشر كل النتائج (<?= e($list['total']) ?> عبر الصفحات)</button>
    <button class="quiet" name="withdraw_selection" value="yes">معاينة سحب كل النتائج</button>
  </form><?php endif; ?>
  <?php if ($page > 1): ?><a class="button quiet" href="<?= e($hLink(['tab' => 'hadiths', 'page' => $page - 1] + array_filter(['status' => $filter['status'], 'book' => $filter['bookId'], 'q' => $filter['query']] + $advancedLinks))) ?>">السابق</a><?php endif; ?>
  <?php if ($page * 50 < $list['total']): ?><a class="button quiet" href="<?= e($hLink(['tab' => 'hadiths', 'page' => $page + 1] + array_filter(['status' => $filter['status'], 'book' => $filter['bookId'], 'q' => $filter['query']] + $advancedLinks))) ?>">التالي</a><?php endif; ?>
</section>
<section class="panel" id="hadith-record">
  <h2><?= $selected ? 'تعديل حديث' : 'إضافة حديث' ?></h2>
  <?php if ($selected): ?>
    <p>الحالة: <strong><?= e(hadithStatusLabel($selected['status'])) ?></strong> · إصدار <bdi><?= e($selected['revision']) ?></bdi>
      <?= $selected['published_revision'] !== null ? ' · المنشور إصدار <bdi>' . e($selected['published_revision']) . '</bdi>' : '' ?></p>
    <div><?php $stepForms('hadith', $selected); ?></div>
  <?php endif; ?>
  <p>النص والترجمة والشرح المستوردة من مصدر يمنع ترخيصه التعديل تُرفض تعديلاتها اليدوية؛ تتغير باستيراد إصدار أحدث من المصدر. الملاحظات التحريرية في <code>editorNote</code>.</p>
  <?php if ($selected): ?>
  <form method="post" class="structured">
    <?php controls('hadith_save_form'); ?><input type="hidden" name="kind" value="hadith"><input type="hidden" name="id" value="<?= e($selected['id']) ?>">
    <input type="hidden" name="revision" value="<?= e($selected['revision']) ?>">
    <fieldset><legend>نموذج التحرير (النص والشرح والتخريج)</legend>
      <?php $formPair('title', 'العنوان', $record['title'], false); $formPair('text', 'النص', $record['text']); $formPair('intro', 'مقدمة', $record['intro']); ?>
      <?php $formPair('narrator', 'الراوي', ['ar' => $record['narrator']['ar'] ?? '', 'en' => $record['narrator']['en'] ?? ''], false); ?>
      <label>معرّف الراوي (ثابت، لا اسم) <input name="narrator_id" dir="ltr" value="<?= e($record['narrator']['id'] ?? '') ?>" maxlength="80"></label>
      <label>الإسناد <textarea name="isnad" rows="2" dir="rtl"><?= e($record['isnad'] ?? '') ?></textarea></label>
      <?php $formPair('takhrij', 'التخريج', $record['takhrij']); $formPair('explanation', 'الشرح', $record['explanation']); $formPair('editorNote', 'ملاحظة تحريرية (من مدار الهدى)', $record['editorNote']); ?>
      <?php foreach (HADITH_EDITOR_LIST_FIELDS as $key => $label): ?>
        <label><?= e($label) ?> <textarea name="hadith_<?= e($key) ?>" rows="<?= empty($record[$key]) ? 2 : 7 ?>" dir="auto" spellcheck="false" data-structured data-structured-empty="[]"><?= e(
          $error !== null && is_string($_POST['hadith_' . $key] ?? null) ? $_POST['hadith_' . $key] : $pretty($record[$key] ?? [])
        ) ?></textarea></label>
      <?php endforeach; ?>
      <button class="primary">حفظ مسودة من النموذج</button>
    </fieldset>
  </form>
  <?php endif; ?>
  <?php if ($selected): ?><details class="json-raw"<?= ($error !== null && ($_POST['action'] ?? '') === 'hadith_save') ? ' open' : '' ?>><summary>تحرير السجل كاملًا (كل الحقول)</summary><?php endif; ?>
  <form method="post">
    <?php controls('hadith_save'); ?><input type="hidden" name="kind" value="hadith">
    <input type="hidden" name="revision" value="<?= e($selected['revision'] ?? 0) ?>">
    <label>السجل (JSON)<textarea name="record" rows="26" dir="ltr" spellcheck="false" data-structured><?= e(($error !== null && ($_POST['action'] ?? '') === 'hadith_save') ? (string) ($_POST['record'] ?? '') : $pretty($record)) ?></textarea></label>
    <button class="primary">حفظ المسودة</button>
  </form>
  <?php if ($selected): ?></details><?php endif; ?>
  <?php if ($selected): ?>
    <h3>معاينة</h3>
    <div class="row"><div lang="ar" dir="rtl"><strong><?= e(hadithText($record['title'], 'ar')) ?></strong><p><?= e(hadithText($record['text'], 'ar')) ?></p><p><?= e(hadithText($record['explanation'], 'ar')) ?></p></div>
      <div lang="en" dir="ltr"><strong><?= e(hadithText($record['title'], 'en')) ?></strong><p><?= e(hadithText($record['text'], 'en')) ?></p><p><?= e(hadithText($record['explanation'], 'en')) ?></p></div></div>
    <?php foreach (['ar' => 'ملاحظة تحريرية', 'en' => 'Editorial note'] as $lang => $heading): ?>
      <?php if (hadithText($record['editorNote'], $lang) !== ''): ?><section lang="<?= e($lang) ?>" dir="<?= $lang === 'ar' ? 'rtl' : 'ltr' ?>"><h4><?= e($heading) ?></h4><p><?= e(hadithText($record['editorNote'], $lang)) ?></p></section><?php endif; ?>
    <?php endforeach; ?>
    <h3>المحتوى المرتبط</h3>
    <?php $related = hadithRelationshipList($db, ['hadithId' => $selected['id']], 50, 0); ?>
    <?php foreach ($related['rows'] as $relation): $relatedBody = $relation['record']; ?>
      <p><bdi><?= e($relatedBody['targetType'] . ' · ' . $relatedBody['targetId']) ?></bdi>
        · <?= e(hadithText($relatedBody['description'], 'ar') ?: hadithText($relatedBody['description'], 'en')) ?>
        · <?= e(hadithStatusLabel($relation['status'])) ?></p>
      <details><summary>تعديل العلاقة</summary><form method="post">
        <?php controls('hadith_save'); ?><input type="hidden" name="kind" value="relationship">
        <input type="hidden" name="revision" value="<?= e($relation['revision']) ?>">
        <label>بيانات العلاقة<textarea name="record" rows="6" dir="auto" data-structured><?= e($pretty($relatedBody)) ?></textarea></label>
        <button>حفظ العلاقة</button>
      </form></details>
    <?php endforeach; ?>
    <details><summary>إضافة علاقة</summary><form method="post">
      <?php controls('hadith_save'); ?><input type="hidden" name="kind" value="relationship"><input type="hidden" name="revision" value="0">
      <label>بيانات العلاقة<textarea name="record" rows="6" dir="auto" data-structured><?= e($pretty(['sourceHadithId' => $selected['id']] + $templates['relationship'])) ?></textarea></label>
      <button>حفظ العلاقة</button>
    </form></details>
    <?php if ($canReview): ?><p><a href="<?= e($hLink(['tab' => 'archive', 'id' => $selected['id']])) ?>">الأرشيف التحريري لهذا الحديث</a></p><?php endif; ?>
    <?php $blockers = hadithDirectPublicationErrors($db, 'hadith', $record); ?>
    <?php if ($blockers): ?><h3>ما يمنع النشر</h3><ul><?php foreach ($blockers as $b): ?><li><?= e($b) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <h3>السجل والإصدارات</h3>
    <?php foreach (hadithRevisions($db, 'hadith', $selected['id']) as $rev): ?>
      <div class="row"><span><bdi>r<?= e($rev['revision']) ?></bdi> · <?= e($rev['actor']) ?> · <?= e(date('Y-m-d H:i', (int) $rev['created_at'])) ?><?= $rev['wasPublished'] ? ' · نُشر' : '' ?></span>
        <span><?php if ($canReview && $rev['wasPublished'] && (int) $rev['revision'] !== (int) $selected['revision']): ?>
          <form method="post" class="inline"><?php controls('hadith_rollback'); ?><input type="hidden" name="kind" value="hadith"><input type="hidden" name="id" value="<?= e($selected['id']) ?>">
            <input type="hidden" name="revision" value="<?= e($selected['revision']) ?>"><input type="hidden" name="to_revision" value="<?= e($rev['revision']) ?>">
            <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكد</label> <button class="quiet danger">استعادة ونشر كإصدار جديد</button></form><?php endif; ?></span></div>
    <?php endforeach; ?>
    <?php foreach (hadithEvents($db, 'hadith', $selected['id'], 30) as $event): ?>
      <div class="row"><span><?= e($event['event']) ?> · <bdi>r<?= e($event['revision']) ?></bdi></span><span><?= e($event['actor']) ?> · <?= e(date('Y-m-d H:i', (int) $event['at'])) ?><?= $event['note'] !== '' ? ' · ' . e($event['note']) : '' ?></span></div>
    <?php endforeach; ?>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>التصنيفات</h2>
  <?php foreach (hadithList($db, 'topic', [], 200)['rows'] as $topic): ?>
    <div class="row"><span><bdi><?= e($topic['id']) ?></bdi> — <?= e($title(hadithLatestBody($db, 'topic', $topic['id']))) ?>
      <?= hadithStateChip($topic['status']) ?></span><span><?php $stepForms('topic', $topic); ?></span></div>
  <?php endforeach; ?>
  <form method="post"><?php controls('hadith_save'); ?><input type="hidden" name="kind" value="topic"><input type="hidden" name="revision" value="0">
    <label>تصنيف جديد (JSON)<textarea name="record" rows="7" dir="ltr" spellcheck="false" data-structured><?= e($pretty($templates['topic'])) ?></textarea></label>
    <button class="primary">حفظ مسودة التصنيف</button></form>
</section>

<?php elseif ($tab === 'sources'): ?>
<?php
$selected = $selectedId !== '' && hadithId($selectedId) ? hadithItem($db, 'source', $selectedId) : null;
$record = $selected === null ? $templates['source'] : hadithLatestBody($db, 'source', $selected['id']);
?>
<section class="panel">
  <h2>المصادر والتراخيص</h2>
  <p>لا يُنشر شيء من مصدر حالته غير <code>allowed</code> في إعادة التوزيع، ولا يُنشر محتوى لمصدر لم يُسجَّل. الوجود المجاني على الإنترنت لا يعني الترخيص. سجّل شروط المصدر كما نشرها صاحبه، وراجع <code>docs/hadith/SOURCES_AND_LICENSES.md</code>.</p>
  <?php foreach (hadithSources($db) as $id => $source): ?>
    <div class="row"><span><a href="<?= e($hLink(['tab' => 'sources', 'id' => $id])) ?>"><?= e(hadithText($source['name'], 'ar') ?: $id) ?></a> <bdi>(<?= e($id) ?>)</bdi></span>
      <span>إعادة التوزيع: <strong><?= e($source['redistribution']) ?></strong> · التعديل: <strong><?= e($source['modification']) ?></strong> · إصدار <bdi><?= e($source['version'] ?: '—') ?></bdi></span></div>
  <?php endforeach; ?>
</section>
<?php if ($canReview): ?>
<section class="panel">
  <h2><?= $selected ? 'تعديل مصدر' : 'إضافة مصدر' ?></h2>
  <form method="post"><?php controls('hadith_source_save'); ?><input type="hidden" name="revision" value="<?= e($selected['revision'] ?? 0) ?>">
    <label>المصدر (JSON)<textarea name="record" rows="16" dir="ltr" spellcheck="false" data-structured><?= e($pretty($record)) ?></textarea></label>
    <button class="primary">حفظ المصدر</button></form>
</section>
<?php else: ?><section class="panel"><p>تسجيل المصادر وتراخيصها للمالك والمراجع.</p></section><?php endif; ?>

<?php elseif ($tab === 'import'): ?>
<section class="panel">
  <h2>استيراد</h2>
  <?php $hadithImportFailed = $hadithImportPreview !== null && ($hadithImportPreview['summary']['error'] > 0 || $hadithImportPreview['summary']['conflict'] > 0); ?>
  <?= adminImportSteps($hadithImportPreview === null ? 1 : ($hadithImportFailed ? 2 : 3), $hadithImportFailed) ?>
  <p>المراحل: رفع ← تحليل ← تحقق ← معاينة ← كشف التكرار ← عرض التعارض ← مراجعة التغييرات ← حفظ كمسودة ← مراجعة شرعية ← نشر. الاستيراد قابل للتكرار دون تكرار السجلات، ولا ينشر تلقائيًا. صيغ الأعمدة والمغلّف في <code>docs/hadith/IMPORT_GUIDE.md</code>.</p>
  <form method="post" enctype="multipart/form-data"><?php controls('hadith_import_preview'); ?>
    <label>الصيغة <select name="import_format"><option value="json">JSON</option><option value="csv">CSV</option><option value="zip">ZIP</option></select></label>
    <label>ملف (يحدد الامتداد الصيغة) <input type="file" name="import_file" accept=".json,.csv,.zip"></label>
    <label>أو الصق المحتوى (JSON أو CSV)<textarea name="import_payload" rows="10" dir="ltr" spellcheck="false"><?= e(is_string($_POST['import_payload'] ?? null) && !$hadithImportPreview ? $_POST['import_payload'] : '') ?></textarea></label>
    <button class="primary">معاينة (لا يُحفظ شيء)</button>
  </form>
</section>
<?php if ($hadithImportPreview !== null): ?>
<section class="panel" id="hadith-import-result">
  <h2>نتيجة المعاينة</h2>
  <p>جديد <?= e($hadithImportPreview['summary']['created']) ?> · محدّث <?= e($hadithImportPreview['summary']['updated']) ?> · دون تغيير <?= e($hadithImportPreview['summary']['unchanged']) ?> · تعارض <?= e($hadithImportPreview['summary']['conflict']) ?> · أخطاء <?= e($hadithImportPreview['summary']['error']) ?></p>
  <?php foreach ($hadithImportPreview['results'] as $result): ?>
    <div class="row"><span><bdi><?= e($result['kind']) ?> · <?= e($result['id']) ?></bdi> — <strong><?= e($result['status']) ?></strong></span>
      <span><?php foreach ($result['errors'] as $problem): ?><span class="badge warn"><?= e($problem) ?></span> <?php endforeach; ?>
        <?php foreach ($result['warnings'] as $warning): ?><span class="badge"><?= e($warning) ?></span> <?php endforeach; ?></span></div>
  <?php endforeach; ?>
  <?php if ($hadithImportPreview['confirmation'] !== null): ?>
    <form method="post"><?php controls('hadith_import_commit'); ?>
      <input type="hidden" name="confirmation" value="<?= e($hadithImportPreview['confirmation']) ?>">
      <input type="hidden" name="import_payload" value="<?= e(hadithJson($hadithImportPreview['payload'])) ?>">
      <button class="primary">حفظ كمسودات (لا نشر ولا اعتماد)</button></form>
  <?php else: ?><p>أصلح الأخطاء ثم أعد المعاينة.</p><?php endif; ?>
</section>
<?php endif; ?>
<section class="panel">
  <h2>تصدير</h2>
  <p>تصدير حتى 50 سجلًا بصيغة قابلة لإعادة الاستيراد مع رموز الإصدار.</p>
  <?php foreach (['hadith' => 'الأحاديث', 'book' => 'الكتب', 'chapter' => 'الأبواب', 'topic' => 'التصنيفات'] as $kind => $label): ?>
    <a class="button quiet" href="<?= e($hLink(['hadith_export' => 'json', 'kind' => $kind])) ?>"><?= e($label) ?> JSON</a>
  <?php endforeach; ?>
  <a class="button quiet" href="<?= e($hLink(['hadith_export' => 'csv'])) ?>">الأحاديث CSV</a>
</section>

<?php elseif ($tab === 'packages'): ?>
<?php $cov = hadithCoverage($db); $manifest = hadithManifest($db); ?>
<section class="panel">
  <h2>حزم التطبيق</h2>
  <p>تُبنى الحزمة لكل كتاب منشور ومرئي، من النسخ المنشورة فقط. كل إصدار ثابت بعد بنائه. يصل المستخدمين ما في هذه القائمة، ولا يحتاجون إصدار APK جديدًا.</p>
  <?php foreach ($manifest['packages'] as $package): ?>
    <div class="row"><span><bdi><?= e($package['id']) ?> v<?= e($package['version']) ?></bdi> · <?= e($package['hadithCount']) ?> حديث</span>
      <span><?= e(number_format($package['bytes'] / 1024, 1)) ?> KB · <bdi dir="ltr"><?= e(substr($package['sha256'], 0, 16)) ?>…</bdi></span></div>
  <?php endforeach; ?>
  <?php if (!$manifest['packages']): ?><p>لا حزم معروضة للتطبيق حاليًا. لا تُبنى حزمة لكتاب ليس فيه حديث منشور.</p><?php endif; ?>
  <?php $plan = hadithPackagePlan($db); ?>
  <h3>ماذا سيحدث عند إعادة البناء</h3>
  <?php foreach ($plan as $step): ?>
    <div class="row"><span><bdi><?= e($step['book']) ?></bdi></span>
      <span><?= e(['build' => 'سيُبنى إصدار جديد', 'unchanged' => 'دون تغيير', 'blocked' => 'متوقف'][$step['action']]) ?> · <bdi><?= e($step['hadiths']) ?></bdi> حديث منشور
        <?= $step['reasons'] ? ' · ' . e(implode(' · ', array_slice($step['reasons'], 0, 3))) : '' ?></span></div>
  <?php endforeach; ?>
  <?php if (!$plan): ?><p>لا كتب منشورة لبناء حزمها.</p><?php endif; ?>
  <?php if ($canReview): ?>
    <form method="post"><?php controls('hadith_package_build'); ?>
      <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكد بناء حزم من المحتوى المنشور وإتاحتها للتطبيق</label>
      <button class="primary">بناء الحزم</button></form>
  <?php endif; ?>
</section>
<?php elseif ($tab === 'relationships'): ?>
<?php
$relFilter = ['hadithId' => is_string($_GET['hadith'] ?? null) && hadithStableId($_GET['hadith']) ? $_GET['hadith'] : null,
    'status' => is_string($_GET['status'] ?? null) && in_array($_GET['status'], HADITH_STATUSES, true) ? $_GET['status'] : null];
$relPage = hadithRelationshipList($db, array_filter($relFilter, static fn (?string $v): bool => $v !== null), 100, 0);
$relCounts = array_fill_keys(HADITH_STATUSES, 0);
foreach ($db->query("SELECT status, COUNT(*) AS n FROM hadith_items WHERE kind = 'relationship' GROUP BY status")->fetchAll() as $row) $relCounts[$row['status']] = (int) $row['n'];
$relLookup = hadithLookup($db);
?>
<section class="panel">
  <h2>العلاقات الموثّقة | Verified relationships</h2>
  <p>رابط محرَّر بين حديث ومحتوى آخر (آية، تفسير، مسألة فقهية، ذكر، مقال، درس، اختبار، اسم من الأسماء الحسنى، حلقة سيرة، قصة صحابي، أو حديث آخر) له معرّف ثابت ودليل ومراجعة بشرية. لا يُعتمد ولا يُنشر إلا بخطوة بشرية منفصلة، ولا يظهر للمستخدمين قبل ذلك، ولا يربط سجلين لتشابه نصيهما.</p>
  <div class="row"><?php foreach ($relCounts as $status => $n): ?><span><?= e(hadithStatusLabel($status)) ?>: <strong><?= e(arabicDigits((string) $n)) ?></strong></span><?php endforeach; ?></div>
  <form method="get" class="row"><input type="hidden" name="section" value="hadith_editor"><input type="hidden" name="tab" value="relationships">
    <label>الحديث <input name="hadith" value="<?= e((string) ($relFilter['hadithId'] ?? '')) ?>" dir="ltr" maxlength="90"></label>
    <label>الحالة <select name="status"><option value="">الكل</option><?php foreach (HADITH_STATUSES as $st): ?><option value="<?= e($st) ?>" <?= ($relFilter['status'] ?? '') === $st ? 'selected' : '' ?>><?= e(hadithStatusLabel($st)) ?></option><?php endforeach; ?></select></label>
    <button class="quiet">تصفية</button></form>
  <?php if ($relPage['rows'] === []): ?><p>لا علاقات بهذه المعايير.</p><?php endif; ?>
  <?php foreach ($relPage['rows'] as $relRow): $rb = $relRow['record']; $blockers = $relRow['status'] === 'published' ? [] : hadithPublishErrors('relationship', $rb, $relLookup); ?>
    <div class="row"><span><bdi><?= e($rb['sourceHadithId']) ?></bdi> → <strong><?= e($rb['targetType']) ?></strong> <bdi><?= e($rb['targetId']) ?></bdi> · <?= e($rb['relationType']) ?>
      <?= hadithStateChip($relRow['status']) ?>
      <br><small><?= e(hadithText($rb['description'], 'ar') ?: hadithText($rb['description'], 'en')) ?> · <bdi><?= e($relRow['id']) ?> · r<?= e((string) $relRow['revision']) ?></bdi></small>
      <?php foreach ($blockers as $blocker): ?><br><small class="hint">⚠ <?= e($blocker) ?></small><?php endforeach; ?></span>
      <span><?php $stepForms('relationship', ['id' => $relRow['id'], 'status' => $relRow['status'], 'revision' => $relRow['revision'], 'published_revision' => $relRow['publishedRevision']]); ?></span></div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <details><summary>إعداد أهداف السيرة وقصص الصحابة</summary>
    <p>تُقرأ صفة الهدف من نوع القسم في إعدادات المكتبة. يلزم ظهور الحلقة في المكتبة المنشورة قبل نشر علاقتها.</p>
    <?php $resolveEpisode = hadithRelationshipResolver($db); ?>
    <ul><?php foreach (HADITH_PILOT_EPISODE_CANDIDATES as [$type, $target]): $state = $resolveEpisode($type, $target); ?>
      <li><bdi><?= e($target) ?></bdi> · <?= $state['published'] ? 'متاح للنشر' : ($state['exists'] ? 'موجود في مسودة المكتبة' : 'يحتاج ضبط نوع القسم أو التحقق من الحلقة') ?></li>
    <?php endforeach; ?></ul>
    <?php if ($canReview): ?><a class="button quiet" href="./?section=library_sections">إعدادات أقسام المكتبة</a><?php endif; ?>
  </details>
</section>
<section class="panel">
  <h2>علاقة جديدة (مسودة) | New relationship (draft)</h2>
  <p>يُحسب المعرّف تلقائيًا من الحديث والهدف ونوع العلاقة فلا تتكرر العلاقة نفسها. يجب أن يكون الحديث والهدف موجودين. أنواع العلاقة <bdi>exact_narration / excerpt / related_narration</bdi> بين حديثين فقط. صيغ الأهداف: آية <bdi>2:255</bdi> أو <bdi>2:255-257</bdi>، تفسير <bdi>ibn-kathir:2:255</bdi>، حلقة <bdi>section-id/episode-id</bdi>.</p>
  <form method="post"><?php controls('hadith_save'); ?><input type="hidden" name="kind" value="relationship"><input type="hidden" name="revision" value="0">
    <label>السجل (JSON)<textarea name="record" rows="14" dir="ltr" spellcheck="false" data-structured><?= e($pretty($templates['relationship'])) ?></textarea></label>
    <button class="primary">حفظ مسودة العلاقة</button></form>
</section>

<?php elseif ($tab === 'archive' && $canReview): ?>
<?php require __DIR__ . '/hadith-archive-view.php'; ?>
<?php endif; ?>
