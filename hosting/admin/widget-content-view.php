<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}

$widgetRow = static function (array $item): void {
    $value = static fn (string $key): string => is_string($item[$key] ?? null) ? $item[$key] : '';
    ?>
    <fieldset class="repeat-step">
      <legend>عنصر محتوى</legend>
      <label>العنوان بالعربية <input name="widget_title_ar[]" maxlength="80" value="<?= e($value('title_ar')) ?>"></label>
      <label>العنوان بالإنجليزية <input name="widget_title_en[]" dir="ltr" maxlength="80" value="<?= e($value('title_en')) ?>"></label>
      <label>النص بالعربية <textarea name="widget_text_ar[]" rows="3" maxlength="1200"><?= e($value('text_ar')) ?></textarea></label>
      <label>النص بالإنجليزية <textarea name="widget_text_en[]" dir="ltr" rows="3" maxlength="1200"><?= e($value('text_en')) ?></textarea></label>
      <label>المصدر بالعربية <input name="widget_source_ar[]" maxlength="120" value="<?= e($value('source_ar')) ?>"></label>
      <label>المصدر بالإنجليزية <input name="widget_source_en[]" dir="ltr" maxlength="120" value="<?= e($value('source_en')) ?>"></label>
      <label>رابط اختياري <input name="widget_url[]" dir="ltr" type="url" maxlength="500" value="<?= e($value('url')) ?>" placeholder="https://"></label>
      <div class="actions">
        <button type="button" data-repeat-move="up" hidden>حرّك لأعلى</button>
        <button type="button" data-repeat-move="down" hidden>حرّك لأسفل</button>
        <button type="button" data-repeat-remove hidden>احذف العنصر</button>
      </div>
    </fieldset>
    <?php
}; ?>
<section class="panel">
  <h2>محتوى الويدجت</h2>
  <p>أضف النص بأي من اللغتين، مع عنوان ومصدر ورابط حسب الحاجة. لو كتبت بلغة واحدة، يظهر نصها في اللغتين.</p>
  <p>احفظ التغييرات في المسودة ثم انشرها للتطبيق. القائمة الفارغة تعيد العرض الافتراضي.</p>
</section>
<?php foreach (WIDGET_CONTENT_SURFACES as $surface => $widgetTitle): ?>
  <?php $widgetPanel = widgetContentSettings($draft, $surface); ?>
  <section class="panel">
    <h2><?= e($widgetTitle) ?></h2>
    <form method="post" class="editor" data-repeat-editor>
      <?php controls('save', $revision); ?>
      <input type="hidden" name="widget_surface" value="<?= e($surface) ?>">
      <label>تبديل المحتوى
        <select name="widget_interval_hours">
          <?php for ($hours = 0; $hours <= 24; $hours++): ?>
            <?php $frequency = match (true) {
                $hours === 0 => 'ثبّت أول عنصر في القائمة',
                $hours === 1 => 'كل ساعة',
                $hours === 2 => 'كل ساعتين',
                $hours === 24 => 'كل يوم',
                $hours <= 10 => 'كل ' . $hours . ' ساعات',
                default => 'كل ' . $hours . ' ساعة',
            }; ?>
            <option value="<?= $hours ?>" <?= $widgetPanel['interval_hours'] === $hours ? 'selected' : '' ?>><?= e($frequency) ?></option>
          <?php endfor; ?>
        </select>
      </label>
      <div data-repeat-rows>
        <?php foreach ($widgetPanel['items'] ?: [[]] as $item): ?>
          <?php if (is_array($item)) $widgetRow($item); ?>
        <?php endforeach; ?>
      </div>
      <template><?php $widgetRow([]); ?></template>
      <div class="actions">
        <button type="button" data-repeat-add hidden>أضف عنصرًا</button>
        <button class="primary">حفظ في المسودة</button>
      </div>
    </form>
    <?php widgetSurfacePreview($surface, $widgetPanel); ?>
  </section>
<?php endforeach; ?>
