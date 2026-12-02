<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

$wsBooks = hadithList($db, 'book', [], 200)['rows'];
$wsBookId = is_string($_GET['book'] ?? null) && hadithId($_GET['book']) ? $_GET['book']
    : (hadithItem($db, 'book', HADITH_EDITORIAL_PILOT_BOOK) !== null ? HADITH_EDITORIAL_PILOT_BOOK : ($wsBooks[0]['id'] ?? ''));
$wsPage = max(1, min(100000, (int) (is_string($_GET['page'] ?? null) ? $_GET['page'] : 1)));
$wsMode = in_array($_GET['view'] ?? '', ['draft', 'online', 'offline'], true) ? $_GET['view'] : '';
$wsLang = ($_GET['lang'] ?? '') === 'en' ? 'en' : 'ar';
$wsPublished = $wsMode === '' && ($_GET['scope'] ?? '') === 'published';
$wsOwner = ($user['role'] ?? '') === 'owner';
$wsLink = static fn (array $params = []): string => $hLink(['tab' => 'workspace'] + $params + ['book' => $wsBookId]);
$wsState = ['pending' => 'قيد الانتظار', 'approved' => 'معتمد', 'changes_required' => 'يحتاج تعديلًا', 'outdated' => 'تغيّر أساس القرار'];
$wsAxes = ['scholarly' => 'الاعتماد العلمي', 'language' => 'الاعتماد اللغوي', 'rights' => 'حقوق الإصدار'];
$wsPreview = $hadithWorkspacePreview ?? null;
?>
<section class="panel">
  <h2>اعتماد الكتاب ومعاينة النشر</h2>
  <form method="get" class="row">
    <input type="hidden" name="section" value="hadith_editor"><input type="hidden" name="tab" value="workspace">
    <label>معرّف الكتاب <input name="book" value="<?= e($wsBookId) ?>" list="hadith-workspace-books" dir="ltr" required></label>
    <datalist id="hadith-workspace-books"><?php foreach ($wsBooks as $bookOption): ?><option value="<?= e($bookOption['id']) ?>"><?= e($title(hadithLatestBody($db, 'book', $bookOption['id']))) ?></option><?php endforeach; ?></datalist>
    <button>فتح الكتاب</button>
  </form>
</section>
<?php
if ($wsBookId === '') return;
try {
    $ws = hadithWorkspaceBook($db, $wsBookId, ($wsPage - 1) * HADITH_WORKSPACE_PAGE, $wsPublished);
} catch (InvalidArgumentException $error) {
    echo '<p class="notice error">' . e($error->getMessage()) . '</p>';
    return;
}
$bookItem = hadithItem($db, 'book', $wsBookId);
$wsRows = $ws['rows'];
$wsOffline = $wsMode === 'offline' ? hadithWorkspaceOffline($db, $wsBookId) : null;
$wsOfflineRecords = array_column($wsOffline['hadiths'] ?? [], null, 'stableId');
$wsOnline = $wsMode === 'online'
    ? hadithFeedEntries($db, $wsBookId, null, ($wsPage - 1) * HADITH_WORKSPACE_PAGE, HADITH_WORKSPACE_PAGE) : null;
$wsDeliveryEntries = $wsMode === 'offline' ? ($wsOffline['entries'] ?? []) : ($wsOnline['entries'] ?? []);
$wsCount = $wsPublished ? (int) $ws['delivery']['published'] : $ws['coverage']['hadiths']['total'];
if ($wsMode === 'online') $wsCount = $wsOnline['total'] ?? 0;
if ($wsMode === 'offline') {
    $wsCount = count($wsDeliveryEntries);
    $wsDeliveryEntries = array_slice($wsDeliveryEntries, ($wsPage - 1) * HADITH_WORKSPACE_PAGE, HADITH_WORKSPACE_PAGE);
}
if (in_array($wsMode, ['online', 'offline'], true)) {
    $wsRows = [];
    foreach ($wsDeliveryEntries as $entry) {
        $wsRows[$entry['id']] = ['number' => $entry['number'], 'delivery' => $entry];
    }
}
?>
<section class="panel">
  <h2><?= e($title($ws['book'])) ?></h2>
  <p>
    <a class="button quiet" href="<?= e($wsLink()) ?>">حالة الجاهزية</a>
    <a class="button quiet" href="<?= e($wsLink(['scope' => 'published'])) ?>">اعتماد الإصدارات المنشورة</a>
    <a class="button quiet" href="<?= e($hLink(['tab' => 'reviews', 'book' => $wsBookId])) ?>">المراجعات الخاصة والحقوق</a>
    <?php foreach (['draft' => 'معاينة المسودة', 'online' => 'القراءة المنشورة', 'offline' => 'الحزمة المتاحة'] as $mode => $label): ?>
      <a class="button quiet" href="<?= e($wsLink(['view' => $mode, 'lang' => $wsLang])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
  </p>
  <?php if (!$ws['enrolled'] && $wsOwner): ?>
    <form method="post"><?php controls('hadith_workspace_enroll', (int) $bookItem['revision']); ?>
      <input type="hidden" name="book" value="<?= e($wsBookId) ?>">
      <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكد طلب اعتماد علمي ولغوي وحقوق موثقة للإصدارات القادمة لهذا الكتاب</label>
      <button>تفعيل المسار</button>
    </form>
  <?php endif; ?>
</section>

<?php if ($wsPreview !== null): ?>
<section class="panel">
  <h2>تأكيد القرار للإصدارات المحددة</h2>
  <p><?= e($wsAxes[$wsPreview['axis']] . ' · ' . $wsState[$wsPreview['decision']] . ' · ' . $wsPreview['note']) ?></p>
  <?php $wsCanCommit = true; foreach ($wsPreview['rows'] as $id => $row): ?>
    <h3><bdi><?= e($id) ?> · r<?= e($row['revision']) ?></bdi></h3>
    <?php if ($wsPreview['axis'] === 'rights'): ?>
      <?php foreach (hadithRecordSourceIds($row['body']) as $sourceId) hadithWorkspaceSourceFacts($sourceId, $row['sources'][$sourceId] ?? null); ?>
      <?php if ($row['rightsErrors'] !== []):
          if ($wsPreview['decision'] === 'approved') $wsCanCommit = false; ?>
        <p class="notice error"><?= e(implode(' · ', $row['rightsErrors'])) ?></p>
      <?php endif; ?>
    <?php endif; ?>
    <details<?= $wsPreview['axis'] === 'rights' ? ' open' : '' ?>><summary>المحتوى والإضافات والإحالات في هذا الإصدار</summary><pre dir="ltr"><?= e($pretty(hadithPublicRecordFields($row['body'], $row['revision'], 0))) ?></pre></details>
  <?php endforeach; ?>
  <?php if ($wsCanCommit): ?>
  <form method="post"><?php controls('hadith_workspace_commit'); ?>
    <input type="hidden" name="workspace_token" value="<?= e($wsPreview['token']) ?>">
    <label><input type="checkbox" name="hadith_confirm" value="yes" required> أقرّ بأنني راجعت الإصدارات والأساس المعروض</label>
    <button class="primary">تسجيل القرار</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($wsMode === ''): ?>
<section class="panel">
  <h3>تغطية الكتاب</h3>
  <p>الأحاديث <bdi><?= e($ws['coverage']['hadiths']['total']) ?></bdi> · حقول مفحوصة <bdi><?= e($ws['coverage']['inspection']['fieldsInspected']) ?></bdi>
    · أحاديث عليها ملاحظات <bdi><?= e($ws['coverage']['hadiths']['withReviews']) ?></bdi>
    · حقوق اقتراحات معلّقة <bdi><?= e($ws['coverage']['observations']['rightsPending']) ?></bdi></p>
  <p>أحاديث منشورة <bdi><?= e($ws['delivery']['published']) ?></bdi>
    · متاحة في القارئ الآن <bdi><?= e($ws['delivery']['readable']) ?></bdi></p>
  <?php if ($wsOwner && !$wsPublished): ?>
    <details><summary>متطلبات اكتمال هذا الكتاب</summary>
      <form method="post"><?php controls('hadith_workspace_policy', (int) $bookItem['revision']); ?>
        <input type="hidden" name="book" value="<?= e($wsBookId) ?>">
        <input type="hidden" name="policy_event" value="<?= e($ws['policy']['event']) ?>">
        <label>المتطلبات <textarea dir="ltr" name="policy" rows="12" required><?= e($pretty($ws['policy']['rules'])) ?></textarea></label>
        <label>سبب تعديل المتطلبات <input name="note" maxlength="1000" required></label>
        <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكد تطبيق المتطلبات على قرارات النشر القادمة</label>
        <button>حفظ المتطلبات</button>
      </form>
    </details>
  <?php endif; ?>
  <h3><?= $wsPublished ? 'الإصدارات المنشورة في الصفحة الحالية' : 'الجاهزية في الصفحة الحالية' ?></h3>
  <?php if ($wsPublished): ?><p>طلب تعديل على اعتماد علمي أو لغوي لهذا الإصدار يوقف إتاحته في القارئ والحزم حتى تسجيل اعتماد جديد.</p><?php endif; ?>
  <?php foreach (['prepared' => 'تستوفي متطلبات الإعداد', 'reviewed' => 'مراجعة علمية ولغوية مكتملة', ...$wsAxes, 'structured' => 'تتضمن إضافات منظّمة',
      'readerStructured' => 'إضافاتها متاحة في القارئ', 'relationshipBlocks' => 'علاقات عليها عوائق', 'eligible' => 'إصدارات مؤهلة', 'published' => 'أحاديث لها إصدار منشور'] as $key => $label): ?>
    <div class="row"><span><?= e($label) ?></span><strong><bdi><?= e($ws['totals'][$key]) ?></bdi></strong></div>
  <?php endforeach; ?>
  <?php if ($canReview && $wsRows !== []): ?>
  <form id="hadith-workspace-decision" method="post" class="structured"><?php controls('hadith_workspace_preview'); ?>
    <input type="hidden" name="book" value="<?= e($wsBookId) ?>">
    <div class="row">
      <label>نوع القرار <select name="axis" required><?php foreach ($wsAxes as $axis => $label): if ($axis === 'rights' && !$wsOwner) continue; ?>
        <option value="<?= e($axis) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label>القرار <select name="decision" required><option value="">—</option><option value="approved">اعتماد</option><option value="changes_required">يحتاج تعديلًا</option></select></label>
      <label>التوثيق <input name="note" maxlength="1000" required></label>
    </div>
    <button>معاينة قرار الأحاديث المحددة أدناه</button>
  </form>
  <?php endif; ?>
</section>
<?php else: ?>
<section class="panel">
  <h3><?= e(['draft' => 'معاينة المسودة حسب تنسيق الإصدار', 'online' => 'معاينة القراءة المنشورة', 'offline' => 'معاينة حزمة التنزيل الحالية'][$wsMode]) ?></h3>
  <p><a class="button quiet" href="<?= e($wsLink(['view' => $wsMode, 'lang' => 'ar', 'page' => $wsPage])) ?>">العربية</a>
    <a class="button quiet" href="<?= e($wsLink(['view' => $wsMode, 'lang' => 'en', 'page' => $wsPage])) ?>">English</a></p>
  <?php if ($wsMode === 'online' && $wsOnline === null): ?><p>الكتاب غير متاح للقراءة المنشورة.</p><?php endif; ?>
  <?php if ($wsMode === 'offline'): ?><p><?= $wsOffline === null ? 'لا توجد حزمة متاحة للتنزيل.' : 'إصدار الحزمة ' . e($wsOffline['package']['version']) ?></p><?php endif; ?>
  <?php if ($wsMode === 'draft'): ?><p>هذه قراءة داخلية للإصدار المرشّح، وتعرض الإضافات المحفوظة في مسودته.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php foreach ($wsRows as $key => $row):
    $delivery = $row['delivery'] ?? null;
    $id = $delivery['hadithId'] ?? $key;
    $item = $row['item'] ?? null;
    $body = $row['body'] ?? null;
    $revision = (int) ($item['revision'] ?? 0);
    $feed = $wsMode === 'online' ? hadithFeedRecord($db, $id) : null;
    $projection = match ($wsMode) {
        'draft' => hadithPublicRecordFields($body, $revision, hadithRevisionTime($db, $id, $revision)),
        'online' => $feed['hadiths'][0] ?? null,
        'offline' => $wsOfflineRecords[$id] ?? null,
        default => null,
    };
    $heading = $wsMode === '' ? $title($body) : ($projection['title'][$wsLang] ?? '');
?>
<section class="panel">
  <h3><bdi><?= e($row['number']) ?> · <?= e($id) ?></bdi> · <?= e($heading) ?></h3>
  <?php if ($wsMode !== ''):
      $payload = $wsMode === 'offline' ? $wsOffline : $feed;
      if ($projection === null): ?><p>هذا الحديث غير متاح في هذه القناة.</p>
      <?php else:
          hadithWorkspaceReader($projection, $wsLang);
          $entries = array_values(array_filter($payload['entries'] ?? $body['entries'] ?? [], static fn (array $entry): bool =>
              $entry['bookId'] === $wsBookId && ($delivery === null || $entry['id'] === $delivery['id'])));
          $links = array_values(array_filter($payload['relationships'] ?? [], static fn (array $link): bool => $link['hadithId'] === $id));
          $sourceIds = hadithRecordSourceIds($projection);
          $credits = array_values(array_filter($payload['sources'] ?? [], static fn (array $source): bool => in_array($source['id'], $sourceIds, true))); ?>
        <details><summary>البيانات والإحالات · <bdi>r<?= e($projection['revision']) ?></bdi></summary>
          <pre dir="ltr"><?= e($pretty(['record' => $projection, 'entries' => $entries, 'relationships' => $links, 'sources' => $credits])) ?></pre>
        </details>
      <?php endif; ?>
  <?php else:
      $decisionIds = array_column($row['decisions'], 'event');
      $selector = implode('|', [$id, $revision, $item['content_hash'], ...$decisionIds, $row['decisions']['rights']['basis'], $wsPublished ? 'published' : 'latest']); ?>
    <?php if ($canReview): ?><label><input type="checkbox" form="hadith-workspace-decision" name="workspace_items[]" value="<?= e($selector) ?>"> تحديد الإصدار <bdi>r<?= e($revision) ?></bdi></label><?php endif; ?>
    <p><?php if (!$wsPublished): ?><bdi><?= e($item['status']) ?></bdi> · <?= $row['eligible'] ? 'مؤهل للنشر' : 'بانتظار استيفاء الشروط' ?> · <?php endif; ?>
      الإصدار المنشور <bdi><?= e($item['published_in_book'] ?? '—') ?></bdi>
      <?= $row['readable'] ? ' · متاح في القارئ' : ' · غير متاح في القارئ' ?>
      · <?= $row['managed'] ? 'الاعتمادات الثلاثة مطلوبة' : 'مسار النشر المعتاد' ?></p>
    <p><?php foreach ($wsAxes as $axis => $label): ?><?= e($label . ' · ' . $wsState[$row['decisions'][$axis]['state']]) ?> · <?php endforeach; ?></p>
    <p><a href="<?= e($hLink(['tab' => 'reviews', 'book' => $wsBookId, 'hadith' => $id])) ?>">المراجعات والمقترحات (<?= e($row['entryReviews']['total']) ?>)</a>
      · <a href="<?= e($hLink(['tab' => 'editorial', 'id' => $id])) ?>">إعداد مسودة تحريرية</a></p>
    <details>
      <summary>الحقول والتغطية</summary>
      <p>فُحص <?= e(count($row['inspected'])) ?> حقلًا في الإصدار الحالي.</p>
      <p dir="ltr"><?= e(implode(' · ', array_keys($row['inspected']))) ?></p>
      <p>المراجعات حسب الحقل <bdi><?= e($pretty($row['entryReviews']['category'])) ?></bdi></p>
      <p>حقوق المقترحات <bdi><?= e($pretty($row['entryReviews']['rightsStatus'])) ?></bdi></p>
      <p>الإضافات المحفوظة <bdi><?= e($pretty($row['structured'])) ?></bdi></p>
    </details>
    <details<?= $row['completeness']['blocking'] !== [] && !$wsPublished ? ' open' : '' ?>>
      <summary>اكتمال إعداد المحتوى</summary>
      <p dir="ltr"><?= e($pretty($row['completeness']['counts'])) ?></p>
      <?php if ($row['readerStructured'] !== []): ?>
        <p>الإضافات المتاحة للقارئ <bdi><?= e(implode(' · ', array_keys($row['readerStructured']))) ?></bdi></p>
      <?php endif; ?>
      <?php if ($row['completeness']['missing'] !== []): ?>
        <?php if ($canReview && !$wsPublished): ?>
          <form method="post"><?php controls('hadith_workspace_exception', $revision); ?>
            <input type="hidden" name="book" value="<?= e($wsBookId) ?>">
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <input type="hidden" name="completeness_basis" value="<?= e($row['completeness']['basis']) ?>">
        <?php endif; ?>
        <?php foreach ($row['completeness']['missing'] as $requirement => $gap): ?>
          <?php $exception = $row['completeness']['exceptions'][$requirement] ?? null; ?>
          <label><?php if ($canReview && !$wsPublished): ?><input type="checkbox" name="exception_fields[]" value="<?= e($requirement) ?>"><?php endif; ?>
            <bdi><?= e($requirement . ' · ' . (is_string($gap) ? $gap : $pretty($gap))) ?></bdi>
            <?= $exception === null ? '' : ' · استثناء موثّق ' . e($exception) ?></label>
        <?php endforeach; ?>
        <?php if ($canReview && !$wsPublished): ?>
            <label>القرار <select name="exception_decision"><option value="allow">تسجيل استثناء</option><option value="withdraw">سحب استثناء</option></select></label>
            <label>سبب الاستثناء أو سحبه <textarea name="note" maxlength="1000" rows="2" required></textarea></label>
            <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكّد القرار للإصدار المعروض</label>
            <button>حفظ قرار الاكتمال</button>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </details>
    <details<?= $row['issues'] !== [] ? ' open' : '' ?>>
      <summary>المسائل الجوهرية المفتوحة (<?= e(count($row['issues'])) ?>)</summary>
      <?php foreach ($row['issues'] as $issue): ?>
        <p><a href="<?= e($hLink(['tab' => 'reviews', 'book' => $wsBookId, 'hadith' => $id, 'review' => $issue['id']])) ?>"><bdi><?= e($issue['field_path']) ?></bdi></a>
          · <?= e(hadithReviewSeverityLabel($issue['severity'])) ?> · <bdi><?= e($issue['issue_type']) ?></bdi></p>
      <?php endforeach; ?>
      <?php if (!$row['materialReady'] && $canReview && !$wsPublished): ?>
        <form method="post"><?php controls('hadith_editorial_ready', $revision); ?>
          <input name="id" type="hidden" value="<?= e($id) ?>"><input name="issues_hash" type="hidden" value="<?= e(hadithEditorialReadinessHash($row['issues'])) ?>">
          <label>القرار الموثق بشأن المسائل في هذا الإصدار <input name="note" maxlength="900" required></label>
          <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكد القرار</label>
          <button>تسجيل قرار الجاهزية</button>
        </form>
      <?php elseif ($row['issues'] !== []): ?><p>سُجّل قرار لهذه المسائل في هذا الإصدار.</p><?php endif; ?>
    </details>
    <details>
      <summary>شروط النشر والعلاقات (<?= e(count($row['links'])) ?>)</summary>
      <?php foreach (array_unique([...$row['errors'], ...$row['rightsErrors']]) as $problem): ?><p dir="ltr"><?= e($problem) ?></p><?php endforeach; ?>
      <?php foreach ($row['links'] as $link): ?>
        <p><bdi><?= e($link['target']) ?> · <?= e($link['status']) ?></bdi>
          <?php if (isset($link['candidateLocator'])): ?> · <bdi><?= e($link['candidateLocator']['season'] . ' · ' . $link['candidateLocator']['episode']) ?></bdi><?php endif; ?>
          · <?= e($link['targetState']['published'] ? 'الهدف منشور' : ($link['targetState']['exists'] ? 'الهدف في المسودة' : 'الهدف غير متاح')) ?>
          <?php if ($link['errors'] !== []): ?> · <bdi><?= e(implode(' · ', $link['errors'])) ?></bdi><?php endif; ?>
        </p>
      <?php endforeach; ?>
    </details>
    <details>
      <summary>سجل الإجراءات للإصدار <bdi>r<?= e($revision) ?></bdi></summary>
      <?php foreach (hadithEvents($db, 'hadith', $id) as $event): if ((int) $event['revision'] !== $revision) continue; ?>
        <p><bdi><?= e(hadithIso((int) $event['at'])) ?> · <?= e($event['actor']) ?> · <?= e($event['event']) ?></bdi> · <?= e($event['note']) ?></p>
      <?php endforeach; ?>
      <a href="<?= e($hLink(['tab' => 'hadiths', 'id' => $id])) ?>">كل الإصدارات</a>
    </details>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<?php if ($wsPage > 1): ?><a class="button quiet" href="<?= e($wsLink(['page' => $wsPage - 1, 'view' => $wsMode, 'lang' => $wsLang, 'scope' => $wsPublished ? 'published' : 'latest'])) ?>">السابق</a><?php endif; ?>
<?php if ($wsPage * HADITH_WORKSPACE_PAGE < $wsCount): ?><a class="button quiet" href="<?= e($wsLink(['page' => $wsPage + 1, 'view' => $wsMode, 'lang' => $wsLang, 'scope' => $wsPublished ? 'published' : 'latest'])) ?>">التالي</a><?php endif; ?>
