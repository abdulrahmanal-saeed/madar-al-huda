<?php
if (!defined('MADAR_ADMIN')) { http_response_code(404); exit; }
$cats=articleCategories($draft);
$publishedArticles=array_column($publishedPayload['library']['articles']??[],null,'id');
$editing=$current!==null||$edit==='new';
$importing=isset($_GET['import'])||field('article_operations')!==''||$articleImportPreview!==null;
$catNames=array_column($cats,'title','id');
$inCat=is_string($_GET['cat']??null)&&isset($catNames[$_GET['cat']])?$_GET['cat']:'';
$listed=$inCat===''?$rows:array_filter($rows,static fn(array $row):bool=>($row['categoryId']??null)===$inCat);
?>
<?php if ($editing): ?>
<p><a class="button quiet" href="<?= e(route('articles')) ?>">كل المقالات</a></p>
<section class="panel" id="article-editor">
  <h2><?= $current===null?'مقال جديد':'تعديل المقال' ?></h2>
  <form method="post"><?php controls('save',$revision); ?>
    <input type="hidden" name="original" value="<?= e($current['id']??'') ?>">
    <label>التصنيف<select name="categoryId"><option value="">اختر قبل النشر</option>
    <?php foreach ($cats as $cat): ?><option value="<?= e($cat['id']) ?>" <?= ($current['categoryId']??null)===$cat['id']?'selected':'' ?>><?= e($cat['title']['ar']) ?></option><?php endforeach; ?>
    </select></label>
    <?php foreach (['title'=>'العنوان','description'=>'الوصف','body'=>'المحتوى (Markdown)','references'=>'المراجع النصية'] as $key=>$label): ?>
      <?php foreach (['ar'=>'rtl','en'=>'ltr'] as $lang=>$dir): $name=$key==='title'?$lang:$key.'_'.$lang; ?>
        <label><?= e($label.' '.$lang) ?><textarea dir="<?= e($dir) ?>" name="<?= e($name) ?>" rows="<?= $key==='body'?12:3 ?>"><?= e($current[$key][$lang]??'') ?></textarea></label>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <?php foreach (['ar','en'] as $lang): ?><label>الوسوم <?= e($lang) ?> (سطر لكل وسم)<textarea name="tags_<?= e($lang) ?>"><?= e(implode("\n",$current['tags'][$lang]??[])) ?></textarea></label><?php endforeach; ?>
    <label>المقالات ذات الصلة (اختيار متعدد)
      <select name="relatedIds[]" multiple size="6">
        <?php foreach ($rows as $related): if ($related['id']===($current['id']??null)) continue; ?>
          <option value="<?= e($related['id']) ?>" <?= in_array($related['id'],$current['relatedIds']??[],true)?'selected':'' ?>><?= e($related['title']['ar']??$related['id']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>رابط المصدر (اختياري)<input name="source" type="url" dir="ltr" value="<?= e($current['source']??'') ?>"></label>
    <label>رابط الغلاف (اختياري)<input name="coverImage" type="url" dir="ltr" value="<?= e($current['coverImage']??'') ?>"></label>
    <label>الترتيب<input name="order" type="number" min="0" value="<?= e($current['order']??0) ?>"></label>
    <label><input type="checkbox" name="featured" value="1" <?= !empty($current['featured'])?'checked':'' ?>> مقال مميز</label>
    <button class="primary">حفظ في المسودة</button>
  </form>
  <?php if ($current!==null): ?>
    <?php foreach (['ar'=>'rtl','en'=>'ltr'] as $lang=>$dir): ?><details><summary>معاينة <?= e($lang) ?></summary><h3><?= e($current['title'][$lang]??'') ?></h3><pre dir="<?= e($dir) ?>"><?= e($current['body'][$lang]??'') ?></pre><pre dir="<?= e($dir) ?>"><?= e($current['references'][$lang]??'') ?></pre></details><?php endforeach; ?>
    <form method="post"><?php controls('delete',$revision); ?><input type="hidden" name="original" value="<?= e($current['id']) ?>"><button class="danger">حذف من المسودة</button></form>
  <?php endif; ?>
</section>
<?php else: ?>
<section class="panel">
  <div class="row head"><h2><?= $inCat===''?'كل المقالات':e($catNames[$inCat]['ar']) ?> <span class="badge muted"><?= e(arabicDigits((string)count($listed))) ?></span></h2><a class="button primary" href="<?= e(route('articles','','new')) ?>">مقال جديد</a></div>
  <nav class="topics" aria-label="التصنيفات">
    <a href="<?= e(route('articles')) ?>" <?= $inCat===''?'aria-current="page"':'' ?>>الكل</a>
    <?php foreach ($cats as $cat): ?><a href="<?= e(route('articles').'&cat='.rawurlencode($cat['id'])) ?>" <?= $inCat===$cat['id']?'aria-current="page"':'' ?>><?= e($cat['title']['ar']) ?></a><?php endforeach; ?>
  </nav>
  <label class="entry-filter">ابحث بالعنوان<input type="search" data-filter-list="#article-list .entry-row"></label>
  <?php if ($listed===[]): ?><p>لا توجد مقالات هنا بعد.</p><?php endif; ?>
  <div class="entry-list article-list" id="article-list">
  <?php foreach ($listed as $row): $live=isset($publishedArticles[$row['id']]); ?>
    <div class="entry-row"><a class="entry" href="<?= e(route('articles','',$row['id'])) ?>">
      <strong><?= e($row['title']['ar']??$row['id']) ?></strong>
      <span><?= e($catNames[$row['categoryId']??'']['ar']??'بلا تصنيف') ?> · <?= !$live?'لم يُنشر بعد':($publishedArticles[$row['id']]===$row?'منشور':'فيه تعديل لم يُنشر') ?></span>
    </a></div>
  <?php endforeach; ?>
  </div>
</section>
<details class="panel"><summary><strong>التصنيفات</strong> · أضف تصنيفًا أو غيّر اسمه وترتيبه</summary>
  <?php foreach ($cats as $cat): ?>
    <details><summary><?= e($cat['title']['ar']) ?> · <?= $cat['visible']?'ظاهر':'مخفي' ?></summary>
      <form method="post"><?php controls('article_commit',$revision); ?>
        <input type="hidden" name="article_category_form" value="1"><input type="hidden" name="category_operation" value="update">
        <input type="hidden" name="category_id" value="<?= e($cat['id']) ?>">
        <label>العربية<input name="category_ar" value="<?= e($cat['title']['ar']) ?>" required></label>
        <label>English<input name="category_en" value="<?= e($cat['title']['en']) ?>" required dir="ltr"></label>
        <label>الترتيب<input name="category_order" type="number" min="0" value="<?= e($cat['order']) ?>" required></label>
        <label><input type="checkbox" name="category_visible" value="1" <?= $cat['visible']?'checked':'' ?>> ظاهر</label>
        <button class="quiet">حفظ التصنيف في المسودة</button>
      </form>
    </details>
  <?php endforeach; ?>
  <details><summary>إضافة تصنيف</summary>
    <form method="post"><?php controls('article_commit',$revision); ?>
      <input type="hidden" name="article_category_form" value="1"><input type="hidden" name="category_operation" value="create">
      <label>ID<input name="category_id" required dir="ltr"></label>
      <label>العربية<input name="category_ar" required></label>
      <label>English<input name="category_en" required dir="ltr"></label>
      <label>الترتيب<input name="category_order" type="number" min="0" value="<?= e(count($cats)) ?>" required></label>
      <label><input type="checkbox" name="category_visible" value="1" checked> ظاهر</label>
      <button class="primary">إضافة في المسودة</button>
    </form>
  </details>
</details>
<details class="panel"<?= $importing?' open':'' ?>><summary><strong>استيراد وتنزيل عدة مقالات</strong> · ملف JSON</summary>
  <p><a class="button quiet" href="<?= e(route('articles').'&article_export=1') ?>">تنزيل JSON</a></p>
  <p>JSON: مصفوفة عمليات، kind = article/category، operation = create/update، record = سجل يتضمن ID. لا تُستبدل الحقول غير المرسلة. لا يتم نشر المسودات تلقائيًا.</p>
  <details><summary>تصدير المسودات والتصنيفات (JSON)</summary>
    <textarea readonly dir="ltr" rows="12"><?= e(json_encode(articleExport($draft,$revision),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?></textarea>
  </details>
  <details class="json-raw" id="article-import"<?= field('article_operations') || isset($_GET['import']) ? ' open' : '' ?>><summary>تعديل عدة مقالات أو تصنيفات دفعة واحدة</summary>
  <?= adminImportSteps($articleImportPreview !== null && !$articleImportPreview['saved'] ? 3 : 1) ?>
  <form method="post"><?php controls('article_preview',$revision); ?>
    <label>العمليات<textarea name="article_operations" dir="ltr" rows="10" required data-structured
      data-structured-item='<?= e(json_encode(['kind'=>'article','operation'=>'update','record'=>['id'=>'','title'=>['ar'=>'','en'=>'']]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?>'><?= e(field('article_operations')?:'[]') ?></textarea></label>
    <button class="primary">معاينة الاستيراد</button>
  </form>
  </details>
  <?php if ($articleImportPreview!==null&&!$articleImportPreview['saved']): ?>
    <pre dir="auto"><?= e(json_encode($articleImportPreview['preview'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?></pre>
    <form method="post"><?php controls('article_commit',$articleImportPreview['revision']); ?>
      <textarea name="article_operations" hidden><?= e(json_encode($articleImportPreview['operations'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?></textarea>
      <input type="hidden" name="article_token" value="<?= e($articleImportPreview['confirmation']) ?>">
      <label><input type="checkbox" name="article_confirm" value="yes" required> أؤكد الحفظ في المسودة فقط</label>
      <button class="primary">حفظ الدفعة</button>
    </form>
  <?php endif; ?>
</details>
<?php endif; ?>
