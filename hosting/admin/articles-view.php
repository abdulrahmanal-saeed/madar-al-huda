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
    <p><?= e($cat['title']['ar']) ?> · <bdi><?= e($cat['id']) ?></bdi> · <?= $cat['visible']?'ظاهر':'مخفي' ?> · <?= e($cat['order']) ?></p>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>إدارة التصنيفات والاستيراد الجماعي</h2>
  <p>JSON: مصفوفة عمليات، kind = article/category، operation = create/update، record = سجل يتضمن ID. لا تُستبدل الحقول غير المرسلة. لا يتم نشر المسودات تلقائيًا.</p>
  <details><summary>تصدير المسودات والتصنيفات (JSON)</summary>
    <textarea readonly dir="ltr" rows="12"><?= e(json_encode(['revision'=>$revision,'categories'=>$cats,'articles'=>$rows],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?></textarea>
  </details>
  <form method="post"><?php controls('article_preview',$revision); ?>
    <label>عمليات JSON<textarea name="article_operations" dir="ltr" rows="10" required><?= e(field('article_operations')?:'[]') ?></textarea></label>
    <button class="primary">معاينة الاستيراد</button>
  </form>
  <?php if ($articleImportPreview!==null&&!$articleImportPreview['saved']): ?>
    <pre dir="auto"><?= e(json_encode($articleImportPreview['operations'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?></pre>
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
    <label>معرفات المقالات ذات الصلة (بفواصل)<input name="relatedIds" dir="ltr" value="<?= e(implode(',',$current['relatedIds']??[])) ?>"></label>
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
