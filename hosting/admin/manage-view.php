<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
?><?php if ($section === 'app_settings'): ?>
  <?php $settings = appSettings($draft); ?>
  <section class="panel">
    <h2>أقسام التطبيق وإعلان الرئيسية</h2>
    <p>أوقف أي ميزة لتختفي من التطبيق (الرئيسية والبحث والمكتبة) بعد النشر.</p>
    <form method="post" class="editor">
      <?php controls('save', $revision); ?>
      <fieldset>
        <legend>الأكاديمية</legend>
        <input type="hidden" name="academy_present" value="1">
        <label class="check"><input type="checkbox" name="academy_enabled" value="1" <?= $settings['academy'] ? 'checked' : '' ?>> تشغيل الأكاديمية في التطبيق</label>
        <p class="hint">مطفأة افتراضيًا: يبقى تبويب الأكاديمية على صفحة «قيد المراجعة العلمية». يسري التغيير بعد نشر المكتبة، ولا تُعرض إلا الدروس المنشورة والمعتمدة.</p>
      </fieldset>
      <fieldset>
        <legend>الرحلات الإيمانية</legend>
        <input type="hidden" name="journeys_present" value="1">
        <label class="check"><input type="checkbox" name="feature[journeys]" value="1" <?= $settings['features']['journeys'] ? 'checked' : '' ?>> إظهار الرحلات الإيمانية في التطبيق</label>
        <p class="hint">يظهر قسم «الرحلات الإيمانية» في الرئيسية وصفحات الرحلات وختمة التفسير وتذكيرها. أزل العلامة لإخفائها كلها عن المستخدمين، وأعدها لإظهارها. يسري التغيير على الموبايل والويب بعد نشر المكتبة، ولا يُعرض إلا المحتوى المنشور والمعتمد.</p>
      </fieldset>
      <fieldset>
        <legend>رحلة رمضان</legend>
        <label>أول يوم في رمضان (اتركه فارغًا للحساب)<input name="ramadan_start" type="date" value="<?= e($settings['ramadan']['start']) ?>"></label>
        <label>تظهر الرحلة من (فارغ = أول رجب)<input name="ramadan_show_from" type="date" value="<?= e($settings['ramadan']['show_from']) ?>"></label>
        <label>تختفي الرحلة بعد (فارغ = أسبوع بعد العيد)<input name="ramadan_show_until" type="date" value="<?= e($settings['ramadan']['show_until']) ?>"></label>
        <p class="hint">بعد إعلان رؤية الهلال اكتب أول يوم في رمضان لتتبعه جلسات الرحلة بدل الحساب. تاريخا الظهور والاختفاء يحددان متى تظهر رحلة رمضان في التطبيق؛ بدونهما تظهر من أول رجب وحتى أسبوع بعد عيد الفطر. يسري التغيير بعد نشر المكتبة.</p>
      </fieldset>
      <fieldset>
        <legend>الميزات الظاهرة</legend>
        <?php foreach (array_diff_key(APP_FEATURES, ['journeys' => true]) as $key => $label): ?>
          <label class="check"><input type="checkbox" name="feature[<?= e($key) ?>]" <?= $settings['features'][$key] ? 'checked' : '' ?>> <?= e($label) ?></label>
        <?php endforeach; ?>
      </fieldset>
      <fieldset>
        <legend>إعلان في أعلى الرئيسية (اتركه فارغًا لإخفائه)</legend>
        <label>النص بالعربية<textarea name="announcement_ar" maxlength="300"><?= e($settings['announcement']['ar']) ?></textarea></label>
        <label>النص بالإنجليزية<textarea name="announcement_en" dir="ltr" maxlength="300"><?= e($settings['announcement']['en']) ?></textarea></label>
        <label>رابط (اختياري)<input name="link" dir="ltr" value="<?= e($settings['announcement']['link']) ?>" placeholder="https://"></label>
        <label>يظهر حتى تاريخ (اختياري)<input name="until" type="date" value="<?= e($settings['announcement']['until']) ?>"></label>
      </fieldset>
      <fieldset>
        <legend>الإذاعة وتنبيهات الصلاة</legend>
        <label>رابط بث إذاعة القرآن (اتركه فارغًا للرابط الافتراضي)
          <input name="radio_url" dir="ltr" value="<?= e($settings['radio_url']) ?>" placeholder="https://stream.radiojar.com/8s5u5tpdtwzuv">
        </label>
        <label>آيات تنبيهات الصلاة، آية في كل سطر بصيغة <bdi dir="ltr">2:45</bdi> أو <bdi dir="ltr">29:45-45</bdi> (فارغ = آيات التطبيق الافتراضية)
          <textarea name="prayer_verses" dir="ltr" rows="6" placeholder="2:45&#10;20:132&#10;29:45"><?= e($settings['prayer_verses']) ?></textarea>
        </label>
        <p class="hint">يظهر تحت عنوان كل تنبيه صلاة نص آية من هذه القائمة بالتناوب، من المصحف المضمّن في التطبيق.</p>
      </fieldset>
      <fieldset>
        <legend>توافق الإصدارات</legend>
        <label>أقل رقم بناء للتطبيق يقبل هذه المكتبة (٠ = كل الإصدارات)
          <input name="min_app_version" type="number" min="0" dir="ltr" value="<?= e((int) ($draft['minAppVersion'] ?? 0)) ?>">
        </label>
        <p>ارفعه فقط عند تغيير لا تفهمه الإصدارات القديمة؛ تبقى عندها آخر مكتبة كانت تعمل.</p>
      </fieldset>
      <button class="primary">حفظ في المسودة</button>
    </form>
  </section>
<?php elseif ($section === 'widget_content'): ?>
  <?php require __DIR__ . '/widget-content-view.php'; ?>
<?php elseif ($section === 'story_titles'): ?>
  <?php $stories = is_array($draft['stories'] ?? null) ? $draft['stories'] : []; ?>
  <section class="panel">
    <h2>عناوين القصص والحلقات</h2>
    <p>عدّل عنوان القصة ووصفها وعناوين حلقاتها كما تظهر في التطبيق، أو أخفِ قصة. الملفات نفسها تُدار من صفحة «قصص الأنبياء».</p>
    <label>ابحث<input type="search" data-filter-list=".story-card" placeholder="اسم النبي"></label>
  </section>
  <section class="panel">
    <details>
      <summary><strong>قائمة الأنبياء وترتيبها</strong></summary>
      <p>نبي في كل سطر بالترتيب الذي يظهر في التطبيق: <bdi dir="ltr">id | الاسم | English | aliases</bdi>. المعرّف هو الجزء الذي يأتي في اسم الملف (<bdi dir="ltr">Madar-<strong>nuh</strong>-001.mp3</bdi>)، والأسماء البديلة تُقبل أيضًا في أسماء الملفات. احذف السطر لإزالة النبي من القائمة.</p>
      <form method="post" class="editor">
        <?php controls('save', $revision); ?>
        <textarea name="prophets" rows="14" required><?php foreach (storyProphets($draft) as $id => $prophet): ?><?= e($id . ' | ' . $prophet[0] . ' | ' . $prophet[1] . (($prophet[2] ?? []) !== [] ? ' | ' . implode(', ', $prophet[2]) : '')) . "\n" ?><?php endforeach; ?></textarea>
        <button class="primary">حفظ القائمة في المسودة</button>
      </form>
    </details>
  </section>
  <?php foreach (storyProphets($draft) as $id => [$ar, $en]): ?>
    <?php $story = $stories[$id] ?? []; ?>
    <section class="panel story-card">
      <details>
        <summary><strong><?= e($story['ar'] ?? '' ?: 'سيدنا ' . $ar . ' عليه السلام') ?></strong><?= !empty($story['hidden']) ? ' · <span class="badge">مخفية</span>' : '' ?></summary>
        <form method="post" class="editor">
          <?php controls('save', $revision); ?>
          <input type="hidden" name="story" value="<?= e($id) ?>">
          <label>العنوان بالعربية<input name="title_ar" maxlength="80" value="<?= e($story['ar'] ?? '') ?>" placeholder="<?= e('سيدنا ' . $ar . ' عليه السلام') ?>"></label>
          <label>العنوان بالإنجليزية<input name="title_en" dir="ltr" maxlength="80" value="<?= e($story['en'] ?? '') ?>" placeholder="<?= e($en . ', peace be upon him') ?>"></label>
          <label>وصف بالعربية<textarea name="description_ar" maxlength="600"><?= e($story['descriptionAr'] ?? '') ?></textarea></label>
          <label>وصف بالإنجليزية<textarea name="description_en" dir="ltr" maxlength="600"><?= e($story['descriptionEn'] ?? '') ?></textarea></label>
          <label>عناوين الحلقات، كل حلقة في سطر: <bdi>١: العنوان | English title</bdi>
            <textarea name="episodes" rows="5"><?php foreach (($story['episodes'] ?? []) as $number => $title): ?><?= e($number . ': ' . $title['ar'] . ($title['en'] !== '' ? ' | ' . $title['en'] : '')) . "\n" ?><?php endforeach; ?></textarea>
          </label>
          <label class="check"><input type="checkbox" name="hidden" <?= !empty($story['hidden']) ? 'checked' : '' ?>> إخفاء القصة من التطبيق</label>
          <button class="primary">حفظ في المسودة</button>
        </form>
      </details>
    </section>
  <?php endforeach; ?>
<?php elseif ($section === 'adhkar_groups'): ?>
  <?php $entryTitles = array_column(array_map(fn ($entry) => ['id' => $entry['id'], 'title' => $entry['title']['ar'] ?? $entry['id']], $draft['adhkar']['daily']['entries'] ?? []), 'title', 'id'); ?>
  <section class="panel">
    <h2>مجموعات أذكار اليوم</h2>
    <p>عدّل عنوان كل مجموعة وترتيب أذكارها: اكتب معرّف كل ذكر في سطر بالترتيب الذي يظهر به. المعرّفات المتاحة:</p>
    <ul class="ids"><?php foreach ($entryTitles as $id => $title): ?><li><bdi dir="ltr"><?= e($id) ?></bdi> · <?= e($title) ?></li><?php endforeach; ?></ul>
  </section>
  <?php foreach (($draft['adhkar']['daily']['groups'] ?? []) as $group): ?>
    <section class="panel">
      <h2><?= e($group['title']['ar'] ?? $group['id']) ?></h2>
      <form method="post" class="editor">
        <?php controls('save', $revision); ?>
        <input type="hidden" name="group" value="<?= e($group['id']) ?>">
        <label>العنوان بالعربية<input name="title_ar" maxlength="60" required value="<?= e($group['title']['ar'] ?? '') ?>"></label>
        <label>العنوان بالإنجليزية<input name="title_en" dir="ltr" maxlength="60" required value="<?= e($group['title']['en'] ?? '') ?>"></label>
        <label>الأذكار بالترتيب<textarea name="entries" dir="ltr" rows="<?= e(max(4, count($group['entries'] ?? []))) ?>" required><?= e(implode("\n", $group['entries'] ?? [])) ?></textarea></label>
        <button class="primary">حفظ في المسودة</button>
      </form>
    </section>
  <?php endforeach; ?>
<?php elseif ($section === 'library_promo'): ?>
  <?php
    $promo = promoSettings($draft);
    $choices = promoChoices($draft, isset($db) && $db instanceof PDO ? $db : null);
    $targetSections = $choices['series'];
    $customRows = $promo['custom'];
    while (count($customRows) < PROMO_CUSTOM_MAX) {
        $customRows[] = [];
    }
  ?>
  <section class="panel">
    <h2>بطاقات المكتبة</h2>
    <p>في الأوقات التي ليس فيها ذكر (مثل ما بين الظهر والعشاء)، يظهر مكان بطاقة الأذكار في صفحتي «اليوم» و«الأذكار» شريط بطاقات يعرّف بمحتوى المكتبة ويتقلّب تلقائيًا. يُحفظ هنا في المسودة ويصل للتطبيق بعد «نشر المسودة».</p>
    <form method="post" class="editor promo-form">
      <?php controls('save', $revision); ?>
      <fieldset>
        <legend>العرض</legend>
        <label class="check"><input type="checkbox" name="enabled" <?= $promo['enabled'] ? 'checked' : '' ?>> إظهار بطاقات المكتبة</label>
        <label>مدة كل بطاقة بالثواني (٢ – ١٠)
          <input name="seconds" type="number" min="2" max="10" required dir="ltr" value="<?= e($promo['seconds']) ?>">
        </label>
      </fieldset>
      <fieldset>
        <legend>أنواع البطاقات وترتيبها</legend>
        <p class="hint">يُختار محتوى كل نوع تلقائيًا ويتغيّر كل يوم، إلا إذا ثبّتّ محتوى معيّنًا. لكل سلسلة من المكتبة (السيرة، الصحابة…) بطاقة خاصة تعرض موسمًا منها، والضغط على أي بطاقة يفتح محتواها مباشرة. الأنواع التي ليس لها محتوى منشور، أو قسمها مخفي في المكتبة، لا تظهر.</p>
        <div data-promo-list>
          <?php foreach ($promo['slots'] as $key => $slot): ?>
            <?php
              $series = str_starts_with($key, 'series:');
              $options = $series ? ($promo['sections'][substr($key, 7)][1] ?? []) : ($choices[$key] ?? []);
              if ($slot['pin'] !== '' && !isset($options[$slot['pin']])) $options[$slot['pin']] = $slot['pin'];
            ?>
            <div class="row promo-slot" data-promo-item>
              <input type="hidden" name="slot[<?= e($key) ?>][order]" value="<?= e($slot['order']) ?>" data-promo-order>
              <label class="check"><input type="checkbox" name="slot[<?= e($key) ?>][show]" <?= $slot['show'] ? 'checked' : '' ?>> <?= e(promoRowLabel($key, $promo['sections'])) ?></label>
              <?php if ($key !== 'radio'): ?>
                <label><?= $series ? 'الموسم' : 'المحتوى' ?>
                  <select name="slot[<?= e($key) ?>][pin]">
                    <option value="">تلقائي (يتغيّر يوميًا)</option>
                    <?php foreach ($options as $id => $label): ?>
                      <option value="<?= e((string) $id) ?>" <?= (string) $id === $slot['pin'] ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
              <?php endif; ?>
              <span class="inline">
                <button type="button" data-promo-move="-1" aria-label="أعلى">▲</button>
                <button type="button" data-promo-move="1" aria-label="أسفل">▼</button>
              </span>
            </div>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <fieldset>
        <legend>بطاقات مخصصة (حتى ستّ بطاقات)</legend>
        <p class="hint">تظهر بعد بطاقات المكتبة. اترك العنوان فارغًا لبطاقة غير مستخدمة.</p>
        <?php foreach ($customRows as $index => $card): ?>
          <?php
            $target = isset($card['route']) ? 'route:' . $card['route'] : (isset($card['section']) ? 'section:' . $card['section'] : '');
            $name = 'custom[' . $index . ']';
          ?>
          <details class="panel" <?= $card !== [] ? 'open' : '' ?>>
            <summary><strong><?= e($card['ar'] ?? 'بطاقة جديدة') ?></strong></summary>
            <label>العنوان بالعربية<input name="<?= e($name) ?>[ar]" maxlength="80" value="<?= e($card['ar'] ?? '') ?>"></label>
            <label>العنوان بالإنجليزية (اختياري)<input name="<?= e($name) ?>[en]" dir="ltr" maxlength="80" value="<?= e($card['en'] ?? '') ?>"></label>
            <label>الوصف بالعربية (اختياري)<input name="<?= e($name) ?>[subtitle_ar]" maxlength="160" value="<?= e($card['subtitle_ar'] ?? '') ?>"></label>
            <label>الوصف بالإنجليزية (اختياري)<input name="<?= e($name) ?>[subtitle_en]" dir="ltr" maxlength="160" value="<?= e($card['subtitle_en'] ?? '') ?>"></label>
            <label>اللون
              <select name="<?= e($name) ?>[tone]">
                <?php foreach (PROMO_TONES as $tone => $label): ?>
                  <option value="<?= e($tone) ?>" <?= (int) ($card['tone'] ?? 0) === $tone ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>الأيقونة
              <select name="<?= e($name) ?>[icon]">
                <?php foreach (PROMO_ICONS as $icon => $label): ?>
                  <option value="<?= e($icon) ?>" <?= ($card['icon'] ?? 'star') === $icon ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>تفتح صفحة
              <select name="<?= e($name) ?>[target]">
                <option value="">—</option>
                <optgroup label="صفحات التطبيق">
                  <?php foreach (PROMO_ROUTES as $route => $label): ?>
                    <option value="route:<?= e($route) ?>" <?= $target === 'route:' . $route ? 'selected' : '' ?>><?= e($label) ?></option>
                  <?php endforeach; ?>
                </optgroup>
                <?php if ($targetSections !== []): ?>
                  <optgroup label="أقسام المكتبة">
                    <?php foreach ($targetSections as $id => $label): ?>
                      <option value="section:<?= e($id) ?>" <?= $target === 'section:' . $id ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                <?php endif; ?>
              </select>
            </label>
            <label>أو رابط خارجي (يُقدَّم على الصفحة)<input name="<?= e($name) ?>[link]" dir="ltr" maxlength="500" value="<?= e($card['link'] ?? '') ?>" placeholder="https://"></label>
            <label>تظهر حتى تاريخ (اختياري)<input name="<?= e($name) ?>[until]" type="date" value="<?= e($card['until'] ?? '') ?>"></label>
            <?php if ($card !== []): ?>
              <label class="check"><input type="checkbox" name="<?= e($name) ?>[remove]"> حذف هذه البطاقة</label>
            <?php endif; ?>
          </details>
        <?php endforeach; ?>
      </fieldset>
      <button class="primary">حفظ في المسودة</button>
    </form>
  </section>
<?php endif; ?>
