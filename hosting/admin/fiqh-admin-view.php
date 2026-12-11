<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;
?>
<section class="panel">
  <h2>إدارة الفقه المقارن</h2>
  <p>المسودات لا تظهر للمستخدمين. احفظ المسودة ثم انشرها مباشرة من حساب له صلاحية النشر. قسم الفقه السابق محفوظ إلى حين ترحيله.</p>
  <?php if (fiqhAdminReady($db)): ?><p role="status"><?= fiqhPublicEnabled($db) ? 'المحتوى العام مفعّل للمسائل المنشورة فقط.' : 'المحرر مفعّل؛ المحتوى العام الجديد غير مفعّل حفاظًا على المحتوى السابق.' ?></p><?php endif; ?>
  <?php if (!fiqhAdminReady($db)): ?>
    <p role="status">قاعدة الفقه الجديدة غير مفعّلة. يلزم اكتمال ترحيل قاعدة البيانات عبر النشر.</p>
  <?php endif; ?>
</section>
<?php if (fiqhAdminReady($db)): ?>
<?php
$stats = fiqhAdminStats($db);
$reviewReady = fiqhDirectReady($db);
$categories = fiqhListMetadata($db, 'category');
$sources = fiqhListMetadata($db, 'source');
$fiqhPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$filter = is_string($_GET['category'] ?? null) && fiqhStableId($_GET['category']) ? $_GET['category'] : null;
$issues = fiqhListDrafts($db, $filter, 50, ($fiqhPage - 1) * 50);
$selected = is_string($_GET['issue'] ?? null) && fiqhStableId($_GET['issue']) ? fiqhLatestRevision($db, $_GET['issue']) : null;
$issue = $selected === null ? [] : json_decode($selected['body'], true, 64, JSON_THROW_ON_ERROR);
$pretty = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$fiqhLink = static fn (array $query): string => './?' . http_build_query(['section' => 'fiqh_editor'] + $query);
$failedSave = $error !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['action'] ?? '') === 'fiqh_draft_save';
$posted = $failedSave ? $_POST : [];
$fv = static fn (string $key, string|int $fallback = ''): string => fiqhEditorValue($posted, $key, $fallback);
$comparison = filter_var($_GET['compare'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$previous = $selected !== null && $comparison !== false ? fiqhGetRevision($db, $issue['id'], $comparison) : null;
?>
<section class="panel">
  <h2>نظرة عامة</h2>
  <?php foreach (['planned' => 'المخطط', 'created' => 'المسائل المنشأة', 'draft' => 'المسودات', 'published' => 'المسائل المنشورة'] as $key => $label): if (!array_key_exists($key,$stats)) continue; ?>
    <div class="row"><span><?= e($label) ?></span><strong><?= e($stats[$key]) ?></strong></div>
  <?php endforeach; ?>
  <?php if (!$reviewReady): ?><p>يلزم اكتمال تحديث نظام النشر.</p><?php endif; ?>
</section>
<section class="panel" id="fiqh-import">
  <h2>الاستيراد والتصدير</h2>
  <?= adminImportSteps($fiqhImportPreview === null ? 1 : 3) ?>
  <p>دفعة من 1 إلى 50 مسألة. JSON يدعم الإنشاء والتحديث بالإصدار المحدد؛ CSV ينشئ بيانات أساسية فقط ولا يستبدل مسألة موجودة. الحفظ في المسودات فقط.</p>
  <p><a href="<?= e($fiqhLink(['fiqh_export'=>'json','offset'=>($fiqhPage-1)*50])) ?>">تنزيل JSON (صفحة <?= e($fiqhPage) ?> من جميع المسودات)</a>
   · <a href="<?= e($fiqhLink(['fiqh_export'=>'csv','offset'=>($fiqhPage-1)*50])) ?>">تنزيل CSV للبيانات الأساسية</a></p>
  <form method="post" action="<?= e($fiqhLink([])) ?>#fiqh-import">
    <?php controls('fiqh_import_preview'); ?>
    <label>الصيغة<select name="import_format"><option value="json">JSON</option><option value="csv">CSV</option></select></label>
    <label>المحتوى<textarea name="import_payload" dir="ltr" rows="10" required><?= e(is_string($_POST['import_payload'] ?? null) ? $_POST['import_payload'] : '') ?></textarea></label>
    <p dir="ltr"><code>id,number,slug,categoryId,title_ar,title_en</code></p>
    <button class="primary">معاينة دون حفظ</button>
  </form>
  <?php if ($fiqhImportPreview !== null): ?>
    <h3>نتيجة المعاينة — لم تُحفظ الدفعة</h3>
    <?php foreach ($fiqhImportPreview['result']['results'] as $result): ?>
      <p><bdi><?= e($result['id']) ?> · v<?= e($result['revision']) ?></bdi> · <?= $result['changed'] ? 'تغيير' : 'دون تغيير' ?> · <?= count($result['completenessErrors']) ?> حقل ناقص</p>
    <?php endforeach; ?>
    <details><summary>عرض المحتوى الذي سيُحفظ</summary><pre dir="auto"><?= e($pretty($fiqhImportPreview['payload'])) ?></pre></details>
    <form method="post" action="<?= e($fiqhLink([])) ?>#fiqh-import">
      <?php controls('fiqh_import_commit'); ?>
      <input type="hidden" name="import_confirmation" value="<?= e($fiqhImportPreview['result']['confirmation']) ?>">
      <textarea name="import_payload" hidden><?= e(fiqhJson($fiqhImportPreview['payload'])) ?></textarea>
      <label><input type="checkbox" name="fiqh_confirm" value="yes" required> أؤكد حفظ هذه الدفعة في المسودات فقط.</label>
      <button class="primary">حفظ الدفعة</button>
    </form>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>الأقسام والمراجع</h2>
  <?php foreach (['category' => $categories, 'source' => $sources] as $kind => $records): ?>
    <details <?= $kind==='source'&&isset($_GET['source'])?'open':'' ?>><summary><?= $kind === 'category' ? 'إدارة الأقسام' : 'إدارة المراجع' ?> (<?= count($records) ?>)</summary>
    <?php if ($kind==='source'): ?>
      <p>أنواع المصادر: book، hadith_collection، quran، institution، article، collection، other. لا تخمّن الطبعات أو المؤلفين. حالة التوثيق والترخيص اختياريان ولا يمنعان النشر. حالة التوثيق pending أو documented (توثيق البيانات فقط).</p>
      <details><summary>إضافة أو تحديث المصادر دفعة واحدة (JSON)</summary>
        <form method="post" action="<?= e($fiqhLink([])) ?>">
          <?php controls('fiqh_sources_bulk'); ?>
          <p>مصفوفة من سجلات كاملة، expectedToken = null للإضافة أو رمز الإصدار الحالي للتعديل. العملية تحفظ المسودات فقط وتعيد فحص المسائل المرتبطة.</p>
          <textarea name="source_rows" dir="ltr" rows="12" required><?= e($pretty(array_map(fn($r)=>['record'=>$r['record'],'expectedToken'=>$r['editToken']],$sources))) ?></textarea>
          <label><input type="checkbox" name="fiqh_confirm" value="yes" required> أؤكد حفظ هذه المصادر في المسودة.</label>
          <button class="primary">حفظ المصادر دفعة واحدة</button>
        </form>
      </details>
    <?php endif; ?>
    <?php foreach ($records as $record): ?>
      <?php $sourceId=$record['record']['id']; $sourceMissing=$kind==='source'?fiqhSourceMissing($record['record']):[]; ?>
      <details <?= $kind==='source'?'id="source-'.e($sourceId).'"':'' ?> <?= $kind==='source'&&($_GET['source']??null)===$sourceId?'open':'' ?>><summary><?= e($record['record']['title']['ar']) ?> · <bdi><?= e($sourceId) ?></bdi><?= $sourceMissing?' · '.count($sourceMissing).' حقول ناقصة':'' ?></summary>
        <?php if ($sourceMissing): ?><p>البيانات الناقصة: <bdi><?= e(implode('، ',$sourceMissing)) ?></bdi></p><?php endif; ?>
        <form method="post" action="<?= e($fiqhLink([])) ?>">
          <?php controls('fiqh_metadata_save'); ?>
          <input type="hidden" name="kind" value="<?= e($kind) ?>">
          <input type="hidden" name="edit_token" value="<?= e($record['editToken']) ?>">
          <label>البيانات<textarea name="record" rows="12" dir="ltr" required data-structured><?= e($pretty($record['record'])) ?></textarea></label>
          <button class="primary">حفظ المسودة</button>
        </form>
      </details>
    <?php endforeach; ?>
    <details><summary>إضافة سجل</summary>
      <form method="post" action="<?= e($fiqhLink([])) ?>">
        <?php controls('fiqh_metadata_save'); ?><input type="hidden" name="kind" value="<?= e($kind) ?>">
        <label>سجل JSON جديد<textarea name="record" dir="ltr" rows="12" required data-structured><?= e($pretty($kind === 'category'
          ? ['id'=>'', 'title'=>['ar'=>'','en'=>''], 'description'=>['ar'=>'','en'=>''], 'icon'=>'book', 'order'=>0, 'parentId'=>null, 'plannedIssueCount'=>0, 'visible'=>true, 'status'=>'draft']
          : ['id'=>'', 'title'=>['ar'=>'','en'=>''], 'author'=>['ar'=>'','en'=>''], 'editor'=>['ar'=>'','en'=>''], 'madhhab'=>null, 'sourceType'=>'book', 'publisher'=>'', 'edition'=>'', 'publicationYear'=>null, 'url'=>null, 'license'=>'', 'documentationStatus'=>'pending', 'status'=>'placeholder'])) ?></textarea></label>
        <button class="primary">إضافة مسودة</button>
      </form>
    </details></details>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>المسائل</h2>
  <form method="get">
    <input type="hidden" name="section" value="fiqh_editor">
    <label>القسم<select name="category"><option value="">الكل</option>
    <?php foreach ($categories as $entry): $cat = $entry['record']; ?>
      <option value="<?= e($cat['id']) ?>" <?= $filter === $cat['id'] ? 'selected' : '' ?>><?= e($cat['title']['ar']) ?></option>
    <?php endforeach; ?></select></label><button>تصفية</button>
  </form>
  <p><a href="<?= e($fiqhLink([])) ?>#fiqh-issue">مسألة جديدة</a></p>
  <?php
  $bulkAllowed = $reviewReady && in_array($user['role'], ['owner', 'reviewer'], true);
  $onlyUnpublished = ($_GET['unpublished'] ?? '') === '1';
  $rows = [];
  foreach ($issues as $entry) {
      $state = $bulkAllowed ? fiqhPublishState($db, (string) $entry['issue']['id']) : null;
      if ($onlyUnpublished && $state !== null && $state['published']) continue;
      $rows[] = [$entry, $state];
  }
  $readyOnPage = count(array_filter($rows, static fn ($row) => $row[1] !== null && !$row[1]['published'] && $row[1]['errors'] === []));
  ?>
  <?php if ($bulkAllowed): ?>
    <p>
      <?php if ($onlyUnpublished): ?><a href="<?= e($fiqhLink(['category'=>$filter ?? ''])) ?>">عرض كل المسائل</a>
      <?php else: ?><a href="<?= e($fiqhLink(['category'=>$filter ?? '','unpublished'=>'1'])) ?>">غير المنشورة فقط</a><?php endif; ?>
    </p>
    <details class="fiqh-bulk-all"><summary>نشر كل الجاهز<?= $filter !== null ? ' في هذا القسم' : '' ?></summary>
      <form method="post" action="<?= e($fiqhLink(['category'=>$filter ?? ''])) ?>">
        <?php controls('fiqh_publish_bulk'); ?>
        <input type="hidden" name="bulk_scope" value="all_ready">
        <input type="hidden" name="category" value="<?= e($filter ?? '') ?>">
        <p>تُنشر كل مسألة مكتملة لم يُنشر أحدث إصدار منها<?= $filter !== null ? ' في القسم المختار' : '' ?>، حتى <?= FIQH_BULK_PUBLISH_MAX ?> مسألة في المرة. المسائل الناقصة تُتخطى.</p>
        <label><input type="checkbox" name="fiqh_confirm" value="yes" required> أؤكد نشر كل المسائل الجاهزة على التطبيق والموقع.</label>
        <button class="primary">نشر كل الجاهز</button>
      </form>
    </details>
    <form method="post" action="<?= e($fiqhLink(['category'=>$filter ?? ''])) ?>" class="fiqh-bulk">
      <?php controls('fiqh_publish_bulk'); ?>
      <input type="hidden" name="bulk_scope" value="selected">
  <?php endif; ?>
  <?php foreach ($rows as [$entry, $state]): ?>
    <div class="row">
      <?php if ($state !== null): ?>
        <?php $ready = !$state['published'] && $state['errors'] === []; ?>
        <input type="checkbox" name="issues[]" aria-label="تحديد <?= e($entry['issue']['title']['ar']) ?>"
          value="<?= e($state['id'] . '|' . $state['revision'] . '|' . $state['event']) ?>" <?= $ready ? '' : 'disabled' ?>>
      <?php endif; ?>
      <a href="<?= e($fiqhLink(['issue'=>$entry['issue']['id']])) ?>#fiqh-issue"><?= e($entry['issue']['title']['ar']) ?></a>
      <span><bdi><?= e($entry['issue']['number']) ?> · v<?= e($entry['revision']) ?></bdi> · <?= count($entry['completenessErrors']) ?> حقول ناقصة<?php if ($state !== null): ?> · <?= $state['published'] ? adminStateChip('published') : adminChip('draft', $state['everPublished'] ? 'تعديل غير منشور' : 'مسودة') ?><?php endif; ?></span>
    </div>
  <?php endforeach; ?>
  <?php if (!$rows): ?><p>لا توجد مسائل في هذه الصفحة.</p><?php endif; ?>
  <?php if ($bulkAllowed): ?>
      <?php if ($readyOnPage > 0): ?>
        <label><input type="checkbox" name="fiqh_confirm" value="yes" required> أؤكد نشر المسائل المحددة على التطبيق والموقع.</label>
        <button class="primary">نشر المحدد</button>
        <p>الجاهز للنشر في هذه الصفحة: <?= $readyOnPage ?>. المسائل الناقصة أو المنشورة لا يمكن تحديدها.</p>
      <?php endif; ?>
    </form>
  <?php endif; ?>
  <?php if ($fiqhPage > 1): ?><a href="<?= e($fiqhLink(['page'=>$fiqhPage-1,'category'=>$filter ?? ''])) ?>">السابق</a><?php endif; ?>
  <?php if (count($issues) === 50): ?><a href="<?= e($fiqhLink(['page'=>$fiqhPage+1,'category'=>$filter ?? ''])) ?>">التالي</a><?php endif; ?>
</section>
<section class="panel" id="fiqh-issue">
  <h2><?= $selected === null ? 'مسألة جديدة' : 'تعديل مسودة المسألة' ?></h2>
  <?php if ($selected !== null): ?><p>الإصدار <?= e($selected['revision']) ?>. الحفظ ينشئ إصدارًا جديدًا عند تغير المحتوى.</p><?php endif; ?>
  <?php if ($failedSave): ?><p class="alert warn">لم يُحفظ التعديل. بقيت المدخلات ورقم الإصدار الأصلي في النموذج. إذا تغيّر الإصدار في نافذة أخرى، انسخ تعديلاتك ثم أعد فتح أحدث إصدار وقارنها قبل الحفظ.</p><?php endif; ?>
  <form method="post" data-fiqh-editor action="<?= e($fiqhLink($selected === null ? [] : ['issue'=>$issue['id']])) ?>">
    <?php controls('fiqh_draft_save'); ?><input type="hidden" name="fiqh_revision" value="<?= e($fv('fiqh_revision', $selected['revision'] ?? 0)) ?>">
    <details open><summary>1. المعلومات العامة / General</summary>
      <p>الحقول التالية المعلّمة بأنها مطلوبة هي وحدها شروط النشر. يمكنك حفظ مسودة غير مكتملة. جميع الأقسام الأخرى اختيارية.</p>
      <?php foreach (['id','number','slug'] as $key): ?>
        <label><?= e($key) ?> (مطلوب للنشر)<input name="<?= e($key) ?>" dir="ltr" value="<?= e($fv($key, $issue[$key] ?? '')) ?>" required <?= $selected !== null ? 'readonly' : '' ?>></label>
      <?php endforeach; ?>
      <?php foreach (['categoryId'=>'القسم الرئيسي'] as $key=>$label): ?>
        <label><?= e($label) ?> (مطلوب للنشر)<select name="<?= e($key) ?>" <?= $key === 'categoryId' ? 'required' : '' ?>><option value="">اختر</option>
        <?php foreach ($categories as $entry): $cat=$entry['record']; if (($cat['parentId']??null)!==null && $cat['id']!==($issue['categoryId']??null)) continue; ?>
          <option value="<?= e($cat['id']) ?>" <?= $fv($key, $issue[$key] ?? '') === $cat['id'] ? 'selected' : '' ?>><?= e($cat['title']['ar']) ?></option>
        <?php endforeach; ?></select></label>
      <?php endforeach; ?>
      <?php foreach (['title'=>'العنوان','summary'=>'الملخص','introduction'=>'المقدمة','scope'=>'نطاق المسألة','scholarlySummary'=>'الخلاصة العلمية'] as $key=>$label): ?>
        <?php foreach (['ar'=>'rtl','en'=>'ltr'] as $lang=>$dir): ?>
          <label><?= e($label . ' (' . $lang . ')') ?> (مطلوب للنشر)<textarea name="<?= e($key . '_' . $lang) ?>" dir="<?= e($dir) ?>" rows="3" <?= $key==='title' ? 'required' : '' ?>><?= e($fv($key . '_' . $lang, $issue[$key][$lang] ?? '')) ?></textarea></label>
        <?php endforeach; ?>
      <?php endforeach; ?>
      <?php foreach (['relatedCategoryIds'=>'تصنيفات ذات صلة','relatedIssueIds'=>'مسائل ذات صلة','keywords'=>'الكلمات المفتاحية'] as $key=>$heading): ?>
        <label><?= e($heading) ?> <bdi dir="ltr"><?= e($key) ?></bdi><textarea name="<?= e($key) ?>" dir="ltr" rows="2" data-structured data-structured-empty="[]" data-structured-item='""'><?= e($fv($key, $pretty($issue[$key] ?? []))) ?></textarea></label>
      <?php endforeach; ?>
      <label>الترتيب<input type="number" min="0" name="displayOrder" value="<?= e($fv('displayOrder', $issue['displayOrder'] ?? 0)) ?>"></label>
      <label>المستوى<select name="difficulty"><?php foreach (['','beginner','intermediate','advanced'] as $level): ?>
        <option value="<?= e($level) ?>" <?= $fv('difficulty', $issue['difficulty'] ?? '') === $level ? 'selected' : '' ?>><?= e($level ?: 'غير محدد') ?></option>
      <?php endforeach; ?></select></label>
    </details>
    <?php foreach (['hanafi'=>'الحنفي','maliki'=>'المالكي','shafii'=>'الشافعي','hanbali'=>'الحنبلي'] as $school=>$label): $position=$issue['positions'][$school] ?? []; ?>
      <details><summary><?= e($label) ?></summary>
        <?php foreach (['ruling'=>'القول','explanation'=>'الشرح','reasoning'=>'التعليل'] as $key=>$heading): ?>
          <?php foreach (['ar'=>'rtl','en'=>'ltr'] as $lang=>$dir): ?>
            <label><?= e($heading . ' (' . $lang . ')') ?><textarea name="<?= e($school.'_'.$key.'_'.$lang) ?>" dir="<?= e($dir) ?>" rows="4"><?= e($fv($school.'_'.$key.'_'.$lang, $position[$key][$lang] ?? '')) ?></textarea></label>
          <?php endforeach; ?>
        <?php endforeach; ?>
        <label>الشروط والاستثناءات والأقوال الأخرى والمصادر والأدلة<textarea name="<?= e($school.'_details') ?>" dir="ltr" rows="8" data-structured data-structured-empty="{}"><?= e($fv($school.'_details', $pretty(array_diff_key($position, array_flip(['ruling','explanation','reasoning']))))) ?></textarea></label>
      </details>
    <?php endforeach; ?>
    <?php foreach (fiqhAdminSections() as $key=>$label): ?>
      <details><summary><?= e($label) ?></summary>
        <?php if ($key==='evidence'): ?>
          <div data-fiqh-evidence-builder hidden>
            <p>أضف دليلًا موثقًا إلى النموذج دون إنشاء نص أو مرجع تلقائي.</p>
            <label>معرّف الدليل<input data-evidence-id dir="ltr"></label>
            <label>النوع<select data-evidence-type><?php foreach (FIQH_EVIDENCE_TYPES as $type): ?><option value="<?= e($type) ?>"><?= e($type) ?></option><?php endforeach; ?></select></label>
            <?php foreach (['text'=>'النص','reference'=>'المرجع','explanation'=>'وجه الاستدلال'] as $field=>$heading):
              foreach (['ar'=>'rtl','en'=>'ltr'] as $lang=>$dir): ?>
                <label><?= e($heading.' '.$lang) ?><textarea data-evidence-field="<?= e($field.'_'.$lang) ?>" dir="<?= e($dir) ?>" rows="2"></textarea></label>
            <?php endforeach; endforeach; ?>
            <label>المصدر من المكتبة (اختياري)<select data-evidence-source><option value="">بدون ربط بمصدر</option>
              <?php foreach ($sources as $entry): $s=$entry['record']; ?><option value="<?= e($s['id']) ?>"><?= e($s['title']['ar'].' · '.$s['id']) ?></option><?php endforeach; ?>
            </select></label>
            <div data-evidence-quran hidden>
              <label>رقم السورة<input data-evidence-surah type="number" min="1" max="114"></label>
              <label>أول آية<input data-evidence-first type="number" min="1"></label>
              <label>آخر آية<input data-evidence-last type="number" min="1"></label>
            </div>
            <div data-evidence-hadith hidden>
              <?php foreach (['number'=>'رقم الحديث','book'=>'الكتاب','chapter'=>'الباب','editionLocator'=>'الطبعة والموضع','grading'=>'درجة الحديث','gradingAttribution'=>'صاحب الحكم'] as $field=>$heading):
                foreach (['ar'=>'rtl','en'=>'ltr'] as $lang=>$dir): ?>
                <label><?= e($heading.' '.$lang) ?><input data-evidence-field="<?= e($field.'_'.$lang) ?>" dir="<?= e($dir) ?>"></label>
              <?php endforeach; endforeach; ?>
            </div>
            <button type="button" data-evidence-add>إضافة الدليل إلى النموذج</button><p data-evidence-status role="status"></p>
          </div>
        <?php endif; ?>
        <label><?= e($label) ?><textarea name="<?= e($key) ?>" dir="ltr" rows="8" data-structured data-structured-empty="[]"><?= e($fv($key, $pretty($issue[$key] ?? []))) ?></textarea></label>
      </details>
    <?php endforeach; ?>
    <details><summary>المصادر المتاحة / Sources</summary>
      <p>ربط المصادر من المكتبة اختياري. عند إضافة مرجع، اختر المذهب واكتب موضع الاستشهاد الموثق باللغتين. لا تُضاف أرقام أو بيانات طبعات تلقائيًا.</p>
      <div data-fiqh-source-picker hidden>
        <label>البحث عن مصدر<input type="search" data-fiqh-source-search></label>
        <label>المصدر<select data-fiqh-source><option value="">اختر</option>
        <?php foreach ($sources as $entry): $source = $entry['record']; ?>
          <option value="<?= e($source['id']) ?>"><?= e($source['title']['ar'] . ' | ' . $source['title']['en'] . ' | ' . $source['id']) ?></option>
        <?php endforeach; ?></select></label>
        <label>المذهب<select data-fiqh-school><?php foreach (FIQH_SCHOOLS as $school): ?><option value="<?= e($school) ?>"><?= e($school) ?></option><?php endforeach; ?></select></label>
        <label>موضع الاستشهاد بالعربية<input data-fiqh-locator-ar dir="rtl"></label>
        <label>Reference locator in English<input data-fiqh-locator-en dir="ltr"></label>
        <button type="button" data-fiqh-add-source>إضافة المرجع إلى المسودة</button>
        <p role="status" data-fiqh-source-status></p>
      </div>
      <?php foreach ($sources as $entry): ?><p><bdi><?= e($entry['record']['id']) ?></bdi> · <?= e($entry['record']['title']['ar']) ?></p><?php endforeach; ?>
    </details>
    <details><summary>التحقق من اكتمال المسودة / Validation (اختياري للعرض)</summary><p>المعلومات العامة فقط مطلوبة للنشر. المذاهب والأدلة والمصادر ومواضع الاتفاق والاختلاف وبقية التفاصيل اختيارية. لا حاجة لملء بيانات غير متاحة.</p>
      <?php if ($selected !== null): foreach (fiqhDraftValidationErrors($selected) as $missing): ?>
      <?php if (preg_match('/^sources\.([a-z0-9_-]+)\.(.+)$/D',$missing,$m)): ?>
        <p><a href="<?= e($fiqhLink(['issue'=>$issue['id'],'source'=>$m[1]])) ?>#source-<?= e($m[1]) ?>"><?= e($m[1].' — '.$m[2]) ?></a></p>
      <?php else: ?><p><a href="#fiqh-issue" data-fiqh-error="<?= e($missing) ?>"><bdi><?= e($missing) ?></bdi></a></p><?php endif; ?>
    <?php endforeach; endif; ?>
    </details>
    <details><summary>معاينة المسودة / Preview</summary><p>معاينة بيانات الإصدار المحفوظ، وليست محاكاة Flutter.</p><pre dir="ltr"><?= e($pretty($issue)) ?></pre></details>
    <details <?= $previous !== null ? 'open' : '' ?>><summary>سجل الإصدارات / History</summary>
      <?php if ($selected !== null):
        $history=$db->prepare('SELECT revision, created_at, actor FROM fiqh_revisions WHERE issue_id = ? ORDER BY revision DESC LIMIT 100');
        $history->execute([$issue['id']]);
        foreach ($history->fetchAll(PDO::FETCH_ASSOC) as $version): ?>
          <p><bdi>v<?= e($version['revision']) ?> · <?= e($version['actor']) ?></bdi> · <?= e(publishedLabel((int)$version['created_at'])) ?>
          <a href="<?= e($fiqhLink(['issue'=>$issue['id'], 'compare'=>$version['revision']])) ?>#fiqh-issue">مقارنة بأحدث إصدار</a></p>
        <?php endforeach; endif; ?>
      <?php if ($previous !== null):
        $changes = fiqhRevisionDiff(
            ['body'=>json_decode($previous['body'], true, 64, JSON_THROW_ON_ERROR), 'sources'=>json_decode($previous['source_snapshot'], true, 64, JSON_THROW_ON_ERROR)],
            ['body'=>$issue, 'sources'=>json_decode($selected['source_snapshot'], true, 64, JSON_THROW_ON_ERROR)]
        ); ?>
        <h3>مقارنة v<?= e($previous['revision']) ?> مع v<?= e($selected['revision']) ?></h3>
        <?php if (!$changes): ?><p>لا توجد تغييرات في البيانات.</p><?php endif; ?>
        <?php foreach ($changes as $change): ?>
          <details><summary><bdi><?= e($change['path'] . ' · ' . $change['kind']) ?></bdi></summary>
            <h4>قبل</h4><pre dir="auto"><?= e($pretty($change['before'])) ?></pre>
            <h4>بعد</h4><pre dir="auto"><?= e($pretty($change['after'])) ?></pre>
          </details>
        <?php endforeach; ?>
      <?php endif; ?>
    </details>
    <?php if ($selected !== null): ?>
      <label data-fiqh-autosave-option hidden><input type="checkbox" data-fiqh-autosave> تفعيل الحفظ التلقائي للمسودة في هذه الصفحة فقط</label>
      <p data-fiqh-autosave-status role="status"></p>
      <p>بعد الحفظ التلقائي، أعد فتح الصفحة لتحديث معاينة الإصدار وسجل النشر. لا يُنشر المحتوى تلقائيًا.</p>
    <?php endif; ?>
    <p data-fiqh-dirty role="status" hidden>توجد تعديلات لم تُحفظ.</p>
    <button class="primary">حفظ مسودة المسألة</button>
  </form>
</section>

<?php if ($reviewReady && $selected !== null):
    $last=fiqhReviewCurrent($db,$issue['id'],(int)$selected['revision']);
    $published=fiqhPublishedRevision($db,$issue['id']);
    $currentPublished=$published!==null&&(int)$published['revision']===(int)$selected['revision'];
    $errors=fiqhReviewErrors($selected);
    $canPublish=in_array($user['role'],['owner','reviewer'],true);
?>
<section class="panel" id="fiqh-review">
  <h2>نشر المسألة</h2>
  <p>الحالة: <?= adminStateChip($currentPublished ? 'published' : 'draft') ?> · v<?= e($selected['revision']) ?></p>
  <?php if ($published!==null): ?><p>الإصدار الظاهر للمستخدمين: v<?= e($published['revision']) ?></p><?php endif; ?>
  <?php if (!$currentPublished): ?>
    <?php if ($errors): ?>
      <details open><summary>المعلومات العامة الناقصة قبل النشر (<?= count($errors) ?>)</summary>
        <?php foreach ($errors as $missing): ?>
          <?php if (preg_match('/^sources\.([a-z0-9_-]+)\.(.+)$/D',$missing,$m)): ?>
            <p><a href="<?= e($fiqhLink(['issue'=>$issue['id'],'source'=>$m[1]])) ?>#source-<?= e($m[1]) ?>"><?= e($m[1].' — '.$m[2]) ?></a></p>
          <?php else: ?><p><a href="#fiqh-issue" data-fiqh-error="<?= e($missing) ?>"><bdi><?= e($missing) ?></bdi></a></p><?php endif; ?>
        <?php endforeach; ?>
      </details>
    <?php endif; ?>
    <?php if ($canPublish): ?>
      <form method="post" action="<?= e($fiqhLink(['issue'=>$issue['id']])) ?>">
        <?php controls('fiqh_publish'); ?>
        <input type="hidden" name="id" value="<?= e($issue['id']) ?>">
        <input type="hidden" name="fiqh_revision" value="<?= e($selected['revision']) ?>">
        <input type="hidden" name="fiqh_review_event" value="<?= e((int)($last['id']??0)) ?>">
        <label><input type="checkbox" name="fiqh_confirm" value="yes" required> أؤكد نشر الإصدار المحفوظ على التطبيق والموقع.</label>
        <button class="primary" <?= $errors ? 'disabled' : '' ?>>نشر المسألة</button>
      </form>
    <?php else: ?><p>يمكنك حفظ المسودة؛ النشر لصاحب صلاحية النشر.</p><?php endif; ?>
  <?php endif; ?>
  <?php if ($published!==null && $canPublish): ?>
    <details><summary>سحب المسألة من النشر</summary>
      <form method="post" action="<?= e($fiqhLink(['issue'=>$issue['id']])) ?>">
        <?php controls('fiqh_archive'); ?>
        <input type="hidden" name="id" value="<?= e($issue['id']) ?>">
        <input type="hidden" name="fiqh_revision" value="<?= e($published['revision']) ?>">
        <label>سبب السحب<textarea name="notes" required></textarea></label>
        <label><input type="checkbox" name="fiqh_confirm" value="yes" required> أؤكد سحب الإصدار المنشور دون حذف بياناته.</label>
        <button>سحب النشر</button>
      </form>
    </details>
  <?php endif; ?>
  <details><summary>سجل النشر</summary>
    <?php $events=$db->prepare("SELECT revision,state,actor_name,notes,at FROM fiqh_review_events WHERE issue_id=? AND state IN ('published','archived') ORDER BY id DESC LIMIT 100");
    $events->execute([$issue['id']]); foreach ($events->fetchAll(PDO::FETCH_ASSOC) as $event): ?>
      <div class="row"><div><strong>v<?= e($event['revision']) ?> · <?= $event['state']==='published' ? 'نشر' : 'سحب النشر' ?></strong>
        <p><?= e($event['actor_name']) ?> · <?= e(publishedLabel((int)$event['at'])) ?></p>
        <p><?= e($event['notes']) ?></p>
      </div></div>
    <?php endforeach; ?>
  </details>
</section>
<?php endif; ?>
<?php endif; ?>
