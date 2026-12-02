<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;
require_once __DIR__ . '/hadith-workspace-components.php';

/*
 * Editorial Reviews tab (المراجعات التحريرية) inside the hadith editor. Included by hadith-admin-view.php, so it shares its variables
 * ($db, $user, $hLink, $canReview). Every value is escaped with e(); every form carries the CSRF token through controls().
 * Reviews are observations: nothing on this page changes a hadith, and the original text is only ever displayed.
 */
hadithReviewMigrate($db);
$rvFilters = [];
$rvError = null;
try {
    $rvFilters = hadithReviewFiltersFromQuery($_GET);
} catch (InvalidArgumentException $error) {
    $rvError = $error->getMessage();
}
$rvAfter = isset($_GET['after']) && is_string($_GET['after']) && ctype_digit($_GET['after']) ? (int) $_GET['after'] : 0;
$rvId = isset($_GET['review']) && is_string($_GET['review']) && preg_match('/^rv-[a-z0-9][a-z0-9-]{2,60}$/D', $_GET['review']) === 1 ? $_GET['review'] : '';
$rvQuery = static fn (array $extra = []): string => $hLink(['tab' => 'reviews'] + $extra + array_intersect_key($_GET, array_flip(['book', 'hadith', 'number', 'category', 'language', 'issue', 'severity', 'status', 'rights', 'group', 'source', 'q'])));
$rvOptions = static function (array $values, string $selected, callable $label): void {
    echo '<option value="">—</option>';
    foreach ($values as $value) echo '<option value="' . e($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . e($label($value)) . '</option>';
};
$rvStats = $rvError === null ? hadithReviewStats($db, $rvFilters) : null;
$rvCoverage = hadithReviewCoverage($db, $rvFilters['bookId'] ?? null);
$rvBooks = hadithList($db, 'book', [], 200)['rows'];
$rvCanEdit = in_array($user['role'], HADITH_ROLES_EDIT, true);
$rvPaths = ['title.ar', 'title.en', 'text.ar', 'text.en', 'narrator.ar', 'narrator.en', 'narrator.id', 'isnad', 'explanation.ar', 'explanation.en', 'takhrij.ar', 'takhrij.en',
    'editorNote.ar', 'editorNote.en', 'benefits', 'words', 'gradings', 'references', 'context'];
?>
<section class="panel">
  <h2>المراجعات التحريرية | Editorial Reviews</h2>
  <p>ملاحظات لغوية وتحريرية وعلمية على حقول الأحاديث، محفوظة بمعزل عن الحديث. إنشاء مراجعة أو اعتمادها <strong>لا يغيّر الحديث ولا يرفع إصداره ولا ينشر شيئًا</strong>، ولا يُطبَّق أي اقتراح تلقائيًا. المراجعات للموظفين فقط ولا تظهر في التطبيق ولا في الحزم.</p>
  <?php if ($rvError !== null): ?><p class="notice error"><?= e($rvError) ?></p><?php endif; ?>
</section>

<section class="panel">
  <h2>إحصائيات</h2>
  <div class="row"><span>الأحاديث التي عليها مراجعات</span><strong><bdi><?= e($rvCoverage['hadiths']['withReviews']) ?></bdi> من <bdi><?= e($rvCoverage['hadiths']['total']) ?></bdi></strong></div>
  <div class="row"><span>مراجعات معتمدة / مسودات / مرفوضة</span><strong><bdi><?= e($rvCoverage['observations']['approved']) ?> / <?= e($rvCoverage['observations']['draft']) ?> / <?= e($rvCoverage['observations']['rejected']) ?></bdi></strong></div>
  <div class="row"><span>حرجة غير معالجة</span><strong><bdi><?= e($rvCoverage['observations']['unresolvedCritical']) ?></bdi></strong></div>
  <div class="row"><span>قديمة (تغيّر المحتوى)</span><strong><bdi><?= e($rvCoverage['observations']['stale']) ?></bdi></strong></div>
  <div class="row"><span>حقوقها قيد التحقق</span><strong><bdi><?= e($rvCoverage['observations']['rightsPending']) ?></bdi></strong></div>
  <div class="row"><span>حقول فُحصت</span><strong><bdi><?= e($rvCoverage['inspection']['fieldsInspected']) ?></bdi> في <bdi><?= e($rvCoverage['inspection']['hadithsInspected']) ?></bdi> حديث</strong></div>
  <div class="row"><span>أحاديث لها مراجعة اعتمدها إنسان</span><strong><bdi><?= e($rvCoverage['humanApproval']['hadithsWithApprovedReviews']) ?></bdi></strong></div>
  <p><small>وجود مراجعة على حديث لا يعني أنه رُوجع بالكامل؛ الملاحظات والفحص والاعتماد البشري تُحسب منفصلة.</small></p>
</section>

<section class="panel">
  <h2>بحث وتصفية</h2>
  <form method="get" class="structured">
    <input type="hidden" name="section" value="hadith_editor"><input type="hidden" name="tab" value="reviews">
    <div class="row">
      <label>الكتاب <select name="book"><?php $rvOptions(array_column($rvBooks, 'id'), $rvFilters['bookId'] ?? '', static fn (string $id): string => $id); ?></select></label>
      <label>رقم الحديث <input name="number" maxlength="40" value="<?= e($rvFilters['hadithNumber'] ?? '') ?>" dir="ltr"></label>
      <label>معرّف الحديث <input name="hadith" maxlength="90" value="<?= e($rvFilters['hadithId'] ?? '') ?>" dir="ltr"></label>
      <label>بحث في النص <input name="q" maxlength="100" value="<?= e($rvFilters['query'] ?? '') ?>"></label>
    </div>
    <div class="row">
      <label>اللغة <select name="language"><?php $rvOptions(HADITH_REVIEW_LANGUAGES, $rvFilters['language'] ?? '', static fn (string $v): string => $v); ?></select></label>
      <label>الحقل <select name="category"><?php $rvOptions(HADITH_REVIEW_CATEGORIES, $rvFilters['category'] ?? '', static fn (string $v): string => $v); ?></select></label>
      <label>النوع <select name="issue"><?php $rvOptions(HADITH_REVIEW_ISSUES, $rvFilters['issueType'] ?? '', static fn (string $v): string => $v); ?></select></label>
      <label>الأولوية <select name="severity"><?php $rvOptions(HADITH_REVIEW_SEVERITIES, $rvFilters['severity'] ?? '', 'hadithReviewSeverityLabel'); ?></select></label>
      <label>الحالة <select name="status"><?php $rvOptions(HADITH_REVIEW_STATUSES, $rvFilters['status'] ?? '', 'hadithReviewStatusLabel'); ?></select></label>
      <label>حقوق الاستخدام <select name="rights"><?php $rvOptions(HADITH_REVIEW_RIGHTS, $rvFilters['rightsStatus'] ?? '', 'hadithReviewRightsLabel'); ?></select></label>
    </div>
    <div class="row">
      <label>معرّف المصدر <input name="source" value="<?= e($rvFilters['sourceId'] ?? '') ?>" maxlength="90" dir="ltr"></label>
      <label>مجموعة المراجعة <input name="group" value="<?= e($rvFilters['groupId'] ?? '') ?>" maxlength="90" dir="ltr"></label>
    </div>
    <button class="primary">تصفية</button>
    <?php if ($canReview): ?>
      <a class="button quiet" href="<?= e($rvQuery(['hadith_review_export' => 'json'])) ?>">تصدير JSON</a>
      <a class="button quiet" href="<?= e($rvQuery(['hadith_review_export' => 'csv'])) ?>">تصدير CSV</a>
    <?php endif; ?>
  </form>
  <?php if ($rvStats !== null): ?>
    <p><small>المطابق: <bdi><?= e($rvStats['total']) ?></bdi> — <?php foreach ($rvStats['status'] as $status => $count): ?><?= e(hadithReviewStatusLabel($status)) ?> <bdi><?= e($count) ?></bdi> · <?php endforeach; ?></small></p>
  <?php endif; ?>
</section>

<?php if (($rvBatch = $hadithReviewBatchPreview ?? null) !== null): ?>
<section class="panel">
  <h2>معاينة قرار المراجعات</h2>
  <p><?= e($rvBatch['operation'] === 'rights' ? hadithReviewRightsLabel($rvBatch['decision']) : hadithReviewStatusLabel($rvBatch['decision'])) ?>
    · <bdi><?= e($rvBatch['origin']) ?></bdi> · <?= e($rvBatch['note']) ?></p>
  <?php foreach ($rvBatch['plan'] as $id => $entry): $review = $entry['review']; ?>
    <h3><bdi><?= e($id . ' · r' . $entry['revision'] . ' · ' . $review['hadithId'] . ' · ' . $review['fieldPath']) ?></bdi></h3>
    <div class="row"><label>النص الحالي<textarea rows="4" readonly dir="auto"><?= e(is_string($entry['current']) ? $entry['current'] : $pretty($entry['current'])) ?></textarea></label>
      <label>الاقتراح<textarea rows="4" readonly dir="auto"><?= e(implode("
", $review['suggestedText'])) ?></textarea></label></div>
    <?php foreach ($review['references'] as $reference): ?>
      <p><bdi><?= e(($reference['sourceId'] ?? '—') . ' · ' . $reference['title'] . ' · ' . $reference['locator'] . ' · ' . $reference['url']) ?></bdi></p>
    <?php endforeach; ?>
    <p>تصنيف مصدر الاقتراح <bdi><?= e($entry['materialProvenance']) ?></bdi></p>
    <?php foreach ($entry['sources'] as $sourceId => $facts): ?>
      <p><bdi><?= e($facts['provenance']) ?></bdi></p>
      <?php hadithWorkspaceSourceFacts($sourceId, $facts['record']); ?>
    <?php endforeach; ?>
  <?php endforeach; ?>
  <form method="post"><?php controls('hadith_review_batch_commit'); ?>
    <input type="hidden" name="review_token" value="<?= e($rvBatch['token']) ?>">
    <label><input type="checkbox" name="hadith_confirm" value="yes" required> أؤكّد القرار بعد فحص النصوص والمراجع والتراخيص المعروضة</label>
    <button class="primary">تسجيل القرار</button>
  </form>
</section>
<?php endif; ?>

<?php
$rvPage = $rvError === null ? hadithReviewList($db, $rvFilters, 25, $rvAfter) : ['items' => [], 'nextCursor' => null];
?>
<section class="panel">
  <h2>المراجعات</h2>
  <?php if ($rvPage['items'] !== []): ?>
    <form method="post" id="hadith-review-batch" class="structured"><?php controls('hadith_review_batch_preview'); ?>
      <label>الإجراء <select name="review_operation"><option value="review">قرار مراجعة</option>
        <?php if ($user['role'] === 'owner'): ?><option value="rights">حقوق الاقتراح</option><?php endif; ?>
      </select></label>
      <div class="row">
        <label>قرار المراجعة <select name="review_decision"><option value="in_review">إرسال للمراجعة</option>
          <?php if ($canReview): foreach (array_slice(HADITH_PRIVATE_DECISIONS, 1) as $decision): ?>
            <option value="<?= e($decision) ?>"><?= e(hadithReviewStatusLabel($decision)) ?></option>
          <?php endforeach; endif; ?>
        </select></label>
        <?php if ($user['role'] === 'owner'): ?>
          <label>قرار الحقوق <select name="rights"><?php foreach (HADITH_REVIEW_RIGHTS as $rights): ?>
            <option value="<?= e($rights) ?>"><?= e(hadithReviewRightsLabel($rights)) ?></option>
          <?php endforeach; ?></select></label>
          <label>منشأ نص الاقتراح <select name="origin">
            <option value="">—</option><option value="madar_original">تحرير أصلي من مدار</option>
            <option value="third_party_verbatim">نقل حرفي من طرف ثالث</option><option value="third_party_adapted">اقتباس معدّل من طرف ثالث</option>
          </select></label>
        <?php endif; ?>
        <label>توثيق أساس القرار <input name="note" maxlength="1000" required></label>
      </div>
      <button>معاينة القرار للمراجعات المحددة أدناه</button>
    </form>
  <?php endif; ?>
  <?php if (!$rvPage['items']): ?><p>لا مراجعات مطابقة.</p><?php endif; ?>
  <?php foreach ($rvPage['items'] as $row): ?>
    <div class="row">
      <span><input type="checkbox" name="review_items[]" form="hadith-review-batch" aria-label="<?= e('تحديد ' . $row['id']) ?>"
        value="<?= e($row['id'] . '|' . $row['reviewRevision']) ?>">
      <a href="<?= e($rvQuery(['review' => $row['id']])) ?>"><bdi><?= e($row['hadithId']) ?></bdi> · <bdi><?= e($row['fieldPath']) ?></bdi></a>
        <span class="badge <?= $row['status'] === 'stale' ? 'danger' : ($row['status'] === 'approved' || $row['status'] === 'resolved' ? 'published' : 'warn') ?>"><?= e(hadithReviewStatusLabel($row['status'])) ?></span>
        <span class="badge"><?= e(hadithReviewSeverityLabel($row['severity'])) ?></span></span>
      <span><bdi><?= e($row['issueType']) ?></bdi> · <?= e($row['language']) ?> · <?= e(hadithReviewRightsLabel($row['rightsStatus'])) ?></span>
    </div>
  <?php endforeach; ?>
  <?php if ($rvPage['nextCursor'] !== null): ?><p><a class="button quiet" href="<?= e($rvQuery(['after' => $rvPage['nextCursor']])) ?>">التالي ←</a></p><?php endif; ?>
  <?php if ($rvAfter > 0): ?><p><a class="button quiet" href="<?= e($rvQuery()) ?>">→ من البداية</a></p><?php endif; ?>
</section>

<?php
$rvDetail = null;
if ($rvId !== '') {
    try {
        $rvDetail = hadithReviewDetail($db, $rvId, 50, true);
    } catch (InvalidArgumentException) {
        $rvDetail = null;
    }
}
if ($rvDetail !== null):
    $rvBody = hadithLatestBody($db, 'hadith', $rvDetail['hadithId']) ?? [];
    $rvResolved = hadithReviewResolve($rvBody, $rvDetail['fieldPath'], null);
    $rvCurrent = $rvResolved['ok'] ? $rvResolved['value'] : '';
    $rvCurrentText = is_string($rvCurrent) ? $rvCurrent : hadithJson($rvCurrent, true);
    $rvSuggested = trim($rvDetail['suggestedText']['ar'] . ($rvDetail['suggestedText']['ar'] !== '' && $rvDetail['suggestedText']['en'] !== '' ? "\n" : '') . $rvDetail['suggestedText']['en']);
    $rvRevision = (int) $rvDetail['reviewRevision'];
    $rvButton = static function (string $action, string $label, bool $note = false, string $class = 'quiet') use ($rvDetail, $rvRevision): void {
        echo '<form method="post" class="inline">';
        controls($action);
        echo '<input type="hidden" name="id" value="' . e($rvDetail['id']) . '"><input type="hidden" name="revision" value="' . e($rvRevision) . '">';
        if ($note) echo '<label>ملاحظة <input name="note" maxlength="1000" required></label> ';
        echo '<button class="' . e($class) . '">' . e($label) . '</button></form> ';
    };
?>
<section class="panel" id="review-detail">
  <h2>مراجعة <bdi><?= e($rvDetail['id']) ?></bdi></h2>
  <?php if ($rvDetail['stale']): ?>
    <p class="notice error"><strong>تنبيه:</strong> تغيّر المحتوى الذي كُتبت عنه هذه المراجعة بعد كتابتها. لا تُعتمد ولا تُعالج قبل إعادة مقابلتها بالنص الحالي وتحديثها.</p>
  <?php endif; ?>
  <?php if (!$rvDetail['stale'] && $rvDetail['targetChangedSinceDecision']): ?>
    <p class="notice error"><strong>تنبيه:</strong> تغيّر المحتوى بعد معالجة هذه المراجعة، فلا تُحتسب اعتمادًا للنص الحالي.</p>
  <?php endif; ?>
  <?php if (!$rvDetail['rightsBasisCurrent']): ?>
    <p class="notice error"><strong>تنبيه:</strong> تغيّر ما استندت إليه موافقة الحقوق؛ ستعود إلى «قيد التحقق» ولا يُعتمد بها حتى يؤكدها المالك من جديد.</p>
  <?php endif; ?>
  <div class="row"><span>الحديث</span><strong><bdi><?= e($rvDetail['hadithId']) ?></bdi> (الإصدار الحالي <bdi><?= e($rvDetail['hadith']['revision']) ?></bdi> · روجع عند <bdi><?= e($rvDetail['sourceRevision']) ?></bdi>)</strong></div>
  <div class="row"><span>الحقل</span><strong><bdi><?= e($rvDetail['fieldPath']) ?></bdi> · <?= e($rvDetail['category']) ?> · <?= e($rvDetail['language']) ?></strong></div>
  <div class="row"><span>النوع</span><strong><bdi><?= e($rvDetail['issueType']) ?></bdi> (<?= e($rvDetail['nature']) ?>) · <?= e(hadithReviewSeverityLabel($rvDetail['severity'])) ?></strong></div>
  <div class="row"><span>الحالة</span><strong><?= e(hadithReviewStatusLabel($rvDetail['status'])) ?> · إصدار المراجعة <bdi><?= e($rvRevision) ?></bdi></strong></div>
  <div class="row"><span>حقوق استخدام الاقتراح</span><strong><?= e(hadithReviewRightsLabel($rvDetail['rightsStatus'])) ?></strong></div>
  <?php if ($rvDetail['source'] !== null): ?><div class="row"><span>المصدر</span><strong><bdi><?= e($rvDetail['source']['id']) ?></bdi> · إعادة النشر <?= e($rvDetail['source']['redistribution']) ?> · التعديل <?= e($rvDetail['source']['modification']) ?></strong></div><?php endif; ?>
  <div class="row">
    <label>النص الحالي (للعرض فقط)<textarea rows="6" readonly dir="auto"><?= e($rvCurrentText) ?></textarea></label>
    <label>الاقتراح<textarea rows="6" readonly dir="auto"><?= e($rvSuggested) ?></textarea></label>
  </div>
  <?php if (is_string($rvCurrent) && $rvSuggested !== ''): ?>
    <p><strong>الفروق:</strong> <span dir="auto" class="rv-diff"><?= hadithReviewDiffHtml($rvCurrentText, $rvSuggested) ?></span></p>
  <?php endif; ?>
  <?php if ($rvDetail['originalExcerpt'] !== ''): ?><p>المقتطف: <q dir="auto"><?= e($rvDetail['originalExcerpt']) ?></q></p><?php endif; ?>
  <div class="row"><span>السبب</span><strong><span lang="ar" dir="rtl"><?= e($rvDetail['reason']['ar']) ?></span> <span lang="en" dir="ltr"><?= e($rvDetail['reason']['en']) ?></span></strong></div>
  <?php foreach ($rvDetail['references'] as $ref): ?>
    <div class="row"><span>مرجع</span><strong dir="auto"><?= e($ref['title']) ?> <?= e($ref['locator']) ?> <?= $ref['url'] !== '' ? '<a href="' . e($ref['url']) . '" rel="noopener noreferrer">' . e($ref['url']) . '</a>' : '' ?></strong></div>
  <?php endforeach; ?>
  <?php if ($rvDetail['alignment'] !== null): ?>
    <div class="row"><span>المقابلة (<?= e($rvDetail['alignment']['relation']) ?>)</span><strong><?php foreach ($rvDetail['alignment']['targets'] as $target): ?><bdi><?= e($target['path']) ?></bdi> (<?= e($target['language']) ?>) · <?php endforeach; ?></strong></div>
  <?php endif; ?>
  <?php if ($rvDetail['resolutionNote'] !== ''): ?><div class="row"><span>ملاحظة القرار</span><strong dir="auto"><?= e($rvDetail['resolutionNote']) ?></strong></div><?php endif; ?>

  <h3>الخطوات</h3>
  <div>
    <?php
    $rvStatus = $rvDetail['status'];
    if ($rvCanEdit && in_array($rvStatus, ['draft', 'needs_changes'], true)) $rvButton('hadith_review_submit', 'إرسال للمراجعة');
    if ($canReview && $rvStatus === 'in_review') { $rvButton('hadith_review_approve', 'اعتماد المراجعة', false, 'primary'); $rvButton('hadith_review_changes', 'طلب تعديل', true); }
    if ($canReview && in_array($rvStatus, ['draft', 'in_review', 'needs_changes', 'approved', 'stale'], true)) $rvButton('hadith_review_reject', 'رفض', true);
    if ($canReview && $rvStatus === 'approved') { $rvButton('hadith_review_resolve', 'تمت المعالجة (اذكر كيف)', true, 'primary'); $rvButton('hadith_review_changes', 'طلب تعديل', true); }
    if ($canReview && $rvStatus === 'rejected') $rvButton('hadith_review_reopen', 'إعادة فتح كمسودة', true);
    ?>
    <p><small>الاعتماد هنا اعتماد للملاحظة وليس نشرًا ولا تطبيقًا للاقتراح. تعديل نص الحديث يتم من محرر الحديث وفق حقوق مصدره.</small></p>
  </div>
  <?php if ($user['role'] === 'owner'): ?>
    <p><a href="<?= e($rvQuery(['hadith' => $rvDetail['hadithId']])) ?>#hadith-review-batch">تحديد مراجعة من القائمة وتوثيق حقوقها</a></p>
  <?php endif; ?>

  <h3>سجل التغييرات</h3>
  <?php foreach ($rvDetail['history'] as $h): ?>
    <div class="row"><span><bdi><?= e(date('Y-m-d H:i', $h['at'])) ?></bdi> · <?= e($h['actor']) ?> · <?= e($h['event']) ?> · الإصدار <bdi><?= e($h['revision']) ?></bdi></span>
      <span><?= e(($h['from'] ?? '—') . ' → ' . ($h['to'] ?? '—')) ?> <?= $h['note'] !== '' ? '· ' . e($h['note']) : '' ?></span></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php if ($rvCanEdit):
    $rvEdit = $rvDetail !== null && in_array($rvDetail['status'], ['draft', 'needs_changes', 'stale'], true) ? $rvDetail : null;
    $v = static fn (string $key, mixed $default = ''): string => $rvEdit !== null ? (string) ($rvEdit[$key] ?? $default) : (string) $default;
?>
<section class="panel">
  <h2><?= $rvEdit !== null ? 'تعديل المراجعة (تعود مسودة)' : 'إضافة مراجعة' ?></h2>
  <form method="post" class="structured">
    <?php controls('hadith_review_save'); ?>
    <?php if ($rvEdit !== null): ?><input type="hidden" name="review_id" value="<?= e($rvEdit['id']) ?>"><input type="hidden" name="revision" value="<?= e($rvEdit['reviewRevision']) ?>"><?php endif; ?>
    <div class="row">
      <label>معرّف الحديث <input name="hadith_id" required maxlength="90" dir="ltr" value="<?= e($rvEdit['hadithId'] ?? '') ?>" <?= $rvEdit !== null ? 'readonly' : '' ?>></label>
      <label>الحقل <input name="field_path" required maxlength="60" dir="ltr" list="rv-paths" value="<?= e($rvEdit['fieldPath'] ?? '') ?>"></label>
      <datalist id="rv-paths"><?php foreach ($rvPaths as $path): ?><option value="<?= e($path) ?>"><?php endforeach; ?></datalist>
    </div>
    <div class="row">
      <label>اللغة <select name="language"><?php foreach (HADITH_REVIEW_LANGUAGES as $l): ?><option <?= $v('language') === $l ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label>الفئة <select name="category"><?php foreach (HADITH_REVIEW_CATEGORIES as $c): ?><option <?= $v('category') === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></label>
      <label>النوع <select name="issue_type"><?php foreach (HADITH_REVIEW_ISSUES as $i): ?><option <?= $v('issueType') === $i ? 'selected' : '' ?>><?= e($i) ?></option><?php endforeach; ?></select></label>
      <label>الأولوية <select name="severity"><?php foreach (HADITH_REVIEW_SEVERITIES as $s): ?><option value="<?= e($s) ?>" <?= $v('severity', 'medium') === $s ? 'selected' : '' ?>><?= e(hadithReviewSeverityLabel($s)) ?></option><?php endforeach; ?></select></label>
    </div>
    <label>مقتطف من النص الحالي (حرفيًا؛ فارغ إن كان الحقل فارغًا)<textarea name="original_excerpt" rows="2" maxlength="500" dir="auto"><?= e($rvEdit['originalExcerpt'] ?? '') ?></textarea></label>
    <?php if ($rvEdit !== null && $rvEdit['stale']): ?><label>بصمة المحتوى الحالي لإعادة الربط <input name="original_hash" dir="ltr" maxlength="64" value="<?= e($rvEdit['target']['currentHash'] ?? '') ?>"></label><?php endif; ?>
    <?php $formPair('suggested', 'الاقتراح', $rvEdit['suggestedText'] ?? ['ar' => '', 'en' => '']); $formPair('reason', 'السبب', $rvEdit['reason'] ?? ['ar' => '', 'en' => '']); ?>
    <div class="row">
      <label>مصدر مسجّل (اختياري) <input name="source_id" maxlength="64" dir="ltr" value="<?= e($rvEdit['sourceId'] ?? '') ?>"></label>
      <label>مجموعة ملاحظات (اختياري) <input name="group_id" maxlength="64" dir="ltr" value="<?= e($rvEdit['groupId'] ?? '') ?>"></label>
    </div>
    <label>مراجع JSON (اختياري) <span dir="ltr">[{"title":"","locator":"","url":"https://"}]</span><textarea name="references" rows="2" dir="ltr"><?= e($rvEdit !== null && $rvEdit['references'] !== [] ? hadithJson($rvEdit['references']) : '') ?></textarea></label>
    <label>مقابلة الفوائد (اختياري) <span dir="ltr">{"relation":"one-to-many","targets":[{"path":"benefits[0]","hash":"…","language":"ar"}]}</span><textarea name="alignment" rows="2" dir="ltr"><?= e($rvEdit !== null && $rvEdit['alignment'] !== null ? hadithJson($rvEdit['alignment']) : '') ?></textarea></label>
    <button class="primary"><?= $rvEdit !== null ? 'حفظ التعديل كمسودة' : 'حفظ كمسودة' ?></button>
    <p><small>تُحفظ المراجعة كمسودة. حقوق استخدام الاقتراح تبدأ «قيد التحقق»، ولا يغيّرها إلا المالك.</small></p>
  </form>
</section>
<?php endif; ?>
