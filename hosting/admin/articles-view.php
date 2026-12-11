<?php
if (!defined('MADAR_ADMIN')) { http_response_code(404); exit; }
$cats=articleCategories($draft);
$publishedArticles=array_column($publishedPayload['library']['articles']??[],null,'id');
?>
<div class="editor-grid">
<section class="panel">
  <h2>المقالات الإسلامية</h2>
  <a class="button quiet" href="<?= e(route('articles','','new')) ?>">إضافة مقال</a>
  <?php foreach ($rows as $row): ?>
    <a class="entry" href="<?= e(route('articles','',$row['id'])) ?>">
      <strong><?= e($row['title']['ar']??$row['id']) ?></strong>
      <span><?= isset($publishedArticles[$row['id']])&&$publishedArticles[$row['id']]===$row?'منشور':'مسودة' ?></span>
    </a>
  <?php endforeach; ?>
  <h3>التصنيفات</h3>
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
</section>
<section class="panel">
  <h2>إدارة التصنيفات والاستيراد الجماعي</h2>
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
</section>
<?php if ($current!==null||$edit==='new'): ?>
<section class="panel">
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
<?php endif; ?>
</div>
