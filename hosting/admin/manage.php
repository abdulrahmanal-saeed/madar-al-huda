<?php
declare(strict_types=1);

/*
 * App settings, story titles and adhkar groups, kept in the library draft
 * and published with it like everything else.
 */

/** Features the dashboard can show or hide in the app. */
const APP_FEATURES = [
    'search' => 'البحث الشامل', 'khatma' => 'هدف الختمة', 'memorize' => 'التحفيظ',
    'stats' => 'إحصائياتي', 'zakat' => 'حاسبة الزكاة', 'tasbih' => 'السبحة',
    'radio' => 'الإذاعة', 'ramadan' => 'وضع رمضان', 'hadith' => 'الحديث',
    'stories' => 'قصص الأنبياء', 'qibla' => 'القبلة',
    // Shown in its own box on the settings page («الرحلات الإيمانية»).
    'journeys' => 'الرحلات الإيمانية',
];

function appSettings(array $draft): array
{
    $app = is_array($draft['app'] ?? null) ? $draft['app'] : [];
    $features = [];
    foreach (APP_FEATURES as $key => $_) {
        $features[$key] = ($app['features'][$key] ?? true) !== false;
    }
    $announcement = is_array($app['announcement'] ?? null) ? $app['announcement'] : [];
    $verses = [];
    foreach ($app['prayer_verses'] ?? [] as $range) {
        if (is_array($range) && count($range) === 3) {
            $verses[] = $range[1] === $range[2] ? "{$range[0]}:{$range[1]}" : "{$range[0]}:{$range[1]}-{$range[2]}";
        }
    }
    return [
        'features' => $features,
        // Unlike the switches above, the Academy is off until the owner turns it on.
        'academy' => ($app['features']['academy'] ?? false) === true,
        'radio_url' => (string) ($app['radio_url'] ?? ''),
        'prayer_verses' => implode("\n", $verses),
        'announcement' => [
            'ar' => (string) ($announcement['ar'] ?? ''),
            'en' => (string) ($announcement['en'] ?? ''),
            'link' => (string) ($announcement['link'] ?? ''),
            'until' => (string) ($announcement['until'] ?? ''),
        ],
        'ramadan' => ramadanDates($app['ramadan'] ?? null),
    ];
}

/** The Ramadan journey's dates: an empty one keeps the app's own calculation. */
const RAMADAN_DATE_FIELDS = [
    'start' => 'أول يوم في رمضان',
    'show_from' => 'تاريخ ظهور رحلة رمضان',
    'show_until' => 'تاريخ اختفاء رحلة رمضان',
];

function ramadanDates(mixed $raw): array
{
    $dates = [];
    foreach (RAMADAN_DATE_FIELDS as $key => $_) {
        $value = is_array($raw) ? ($raw[$key] ?? '') : '';
        $dates[$key] = is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) ? $value : '';
    }
    return $dates;
}

/** Reads the three dates from the form; each is empty or a real day. */
function postedRamadanDates(): array
{
    $dates = [];
    foreach (RAMADAN_DATE_FIELDS as $key => $label) {
        $value = field('ramadan_' . $key);
        if ($value !== '') {
            $parts = preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) ? $m : null;
            if ($parts === null || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException("اكتب {$label} بصيغة سنة-شهر-يوم.");
            }
        }
        $dates[$key] = $value;
    }
    if ($dates['show_from'] !== '' && $dates['show_until'] !== '' && $dates['show_from'] > $dates['show_until']) {
        throw new InvalidArgumentException('تاريخ ظهور رحلة رمضان يجب أن يسبق تاريخ اختفائها.');
    }
    return array_filter($dates, static fn ($value) => $value !== '');
}

function changeAppSettings(array $content, array $ayahCounts): array
{
    // The Academy and the faith journeys are switched from their own pages: one switch, nothing else on this page changes.
    $only = field('switch');
    if ($only !== '') {
        if (!in_array($only, ['academy', 'journeys'], true)) throw new InvalidArgumentException('مفتاح غير معروف.');
        $content['app']['features'][$only] = $only === 'academy' ? ($_POST['academy_enabled'] ?? '') === '1' : isset($_POST['feature']['journeys']);
        return $content;
    }
    $radio = field('radio_url');
    if (function_exists('m1Enabled') && m1Enabled()) m1Radio($radio);
    if ($radio !== '' && (!preg_match('~\Ahttps://[^\s]+\z~', $radio) || mb_strlen($radio) > 500)) {
        throw new InvalidArgumentException('رابط بث الإذاعة يجب أن يبدأ بـ https://');
    }
    $verses = [];
    foreach (preg_split('/\R/u', field('prayer_verses')) as $line) {
        $line = trim(strtr($line, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '–' => '-']));
        if ($line === '') {
            continue;
        }
        if (!preg_match('/\A(\d{1,3})\s*:\s*(\d{1,3})(?:\s*-\s*(\d{1,3}))?\z/', $line, $parts)) {
            throw new InvalidArgumentException("اكتب كل آية في سطر بصيغة سورة:آية أو سورة:من-إلى. السطر: {$line}");
        }
        $verses[] = verseRange((int) $parts[1], (int) $parts[2], (int) ($parts[3] ?? $parts[2]), $ayahCounts);
    }
    if (count($verses) > 60) {
        throw new InvalidArgumentException('٦٠ آية على الأكثر في تنبيهات الصلاة.');
    }
    $features = [];
    foreach (APP_FEATURES as $key => $_) {
        $features[$key] = isset($_POST['feature'][$key]);
    }
    // The app opens the Academy only for a literal true; anything else (a
    // missing key, an old feed, a bad value) leaves it on its review page.
    // Neither of these two is in this form unless it says so: what is saved stays.
    $features['academy'] = ($_POST['academy_present'] ?? '') === '1' ? ($_POST['academy_enabled'] ?? '') === '1' : ($content['app']['features']['academy'] ?? false) === true;
    if (($_POST['journeys_present'] ?? '') !== '1') $features['journeys'] = ($content['app']['features']['journeys'] ?? true) !== false;
    $link = field('link');
    if ($link !== '' && !preg_match('~\Ahttps://[^\s]+\z~', $link)) {
        throw new InvalidArgumentException('رابط الإعلان يجب أن يبدأ بـ https://');
    }
    $until = field('until');
    if ($until !== '' && !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $until)) {
        throw new InvalidArgumentException('اكتب تاريخ انتهاء الإعلان بصيغة سنة-شهر-يوم.');
    }
    $ar = field('announcement_ar');
    $en = field('announcement_en');
    if (mb_strlen($ar) > 300 || mb_strlen($en) > 300) {
        throw new InvalidArgumentException('اختصر نص الإعلان إلى ٣٠٠ حرف.');
    }
    $minimum = field('min_app_version');
    if ($minimum !== '' && !preg_match('/\A[0-9]{1,9}\z/', $minimum)) {
        throw new InvalidArgumentException('أقل رقم بناء للتطبيق رقم صحيح.');
    }
    // Builds older than this keep their last library instead of this one.
    $content['minAppVersion'] = (int) $minimum;
    $content['app'] = array_filter([
        'features' => $features,
        'announcement' => ['ar' => $ar, 'en' => $en, 'link' => $link, 'until' => $until],
        // Empty values keep the app's own defaults.
        'radio_url' => $radio,
        'prayer_verses' => $verses,
        // Set on their own page («مواعيد رمضان والعيد»).
        'ramadan' => is_array($content['app']['ramadan'] ?? null) ? $content['app']['ramadan'] : [],
        // Set on its own page («بطاقات المكتبة»).
        'promo' => is_array($content['app']['promo'] ?? null) ? $content['app']['promo'] : [],
        'widget_content' => is_array($content['app']['widget_content'] ?? null) ? $content['app']['widget_content'] : [],
    ], static fn ($value) => $value !== '' && $value !== []);
    return $content;
}

/** One switch on the page it belongs to: is this part of the app shown? Saved in the draft like any other change. */
function appSwitchForm(array $draft, string $which, int $revision): void
{
    $settings = appSettings($draft);
    $on = $which === 'academy' ? $settings['academy'] : $settings['features']['journeys'];
    [$label, $hint] = $which === 'academy'
        ? [m2L('الأكاديمية ظاهرة في التطبيق', 'The Academy shows in the app'), m2L('لو أطفأتها تظهر مكانها رسالة قصيرة أنها غير متاحة الآن، ولا يُحذف أي درس.', 'When off, a short message says it is not available now. No lesson is deleted.')]
        : [m2L('الرحلات الإيمانية ظاهرة في التطبيق', 'The faith journeys show in the app'), m2L('لو أطفأتها تختفي كل الرحلات وتذكيرها من التطبيق، ولا يُحذف شيء.', 'When off, every journey and its reminder leave the app. Nothing is deleted.')];
    ?>
    <section class="panel app-switch" id="app-switch">
      <form method="post" action="./?section=app_settings">
        <?php controls('save', $revision); ?>
        <input type="hidden" name="switch" value="<?= e($which) ?>"><input type="hidden" name="<?= e($which) ?>_present" value="1">
        <label class="check"><input type="checkbox" name="<?= $which === 'academy' ? 'academy_enabled' : 'feature[journeys]' ?>" value="1" <?= $on ? 'checked' : '' ?>> <strong><?= e($label) ?></strong></label>
        <button><?= e(m2L('حفظ في المسودة', 'Save to the draft')) ?></button>
      </form>
      <p class="hint"><?= e($hint . ' ' . m2L('يصل للتطبيق بعد «راجع وانشر» من الرئيسية.', 'It reaches the app after “Review and publish” on the home page.')) ?></p>
    </section>
    <?php
}

const WIDGET_CONTENT_SURFACES = [
    'android' => 'ويدجت آية اليوم على أندرويد',
    'home' => 'كارت حديث اليوم في الرئيسية',
];
const WIDGET_CONTENT_FIELDS = [
    'title_ar' => 80, 'title_en' => 80, 'text_ar' => 1200, 'text_en' => 1200,
    'source_ar' => 120, 'source_en' => 120, 'url' => 500,
];
const WIDGET_CONTENT_LIMIT = 25;

function widgetContentSettings(array $draft, string $surface): array
{
    $panel = $draft['app']['widget_content'][$surface] ?? null;
    $panel = is_array($panel) ? $panel : [];
    $daily = ($panel['mode'] ?? null) === 'daily';
    $hours = $panel['interval_hours'] ?? null;
    return [
        'mode' => $daily ? 'daily' : 'fixed',
        'interval_hours' => !$daily ? 0 : (is_int($hours) && $hours >= 1 && $hours <= 24 ? $hours : 24),
        'items' => is_array($panel['items'] ?? null) ? $panel['items'] : [],
    ];
}

/** The words the packaged widget shows for one item: WidgetContentPanel in the app, AyahWidget on Android. */
function widgetContentWords(array $item, string $language): array
{
    $text = static function (string $key) use ($item, $language): string {
        foreach ([$language, $language === 'ar' ? 'en' : 'ar'] as $lang) if (is_string($item["{$key}_$lang"] ?? null) && trim($item["{$key}_$lang"]) !== '') return trim($item["{$key}_$lang"]);
        return '';
    };
    $title = $text('title');
    return ['tag' => implode(' · ', array_filter([$title !== '' ? $title : ($language === 'ar' ? 'اختيار اليوم' : 'Featured today'), $text('source')], static fn (string $v): bool => $v !== '')),
        'text' => $text('text'), 'hint' => $language === 'ar' ? 'عرض المحتوى' : 'View content'];
}

/** M5-05: each place is previewed on its own. Home opens the real app; the Android widget is drawn with the colours and sizes of the skin packaged in the app, which nothing here changes. */
function widgetSurfacePreview(string $surface, array $panel): void
{
    $items = array_values(array_filter($panel['items'], 'is_array'));
    ?><div class="widget-preview"><h3><?= e($surface === 'android' ? m2L('معاينة ودجت أندرويد', 'Android widget preview') : m2L('معاينة كارت الرئيسية', 'Home card preview')) ?></h3><?php
    if ($surface === 'home') {
        ?><p><?= e(m2L('تفتح الشاشة الرئيسية من التطبيق نفسه بالمسودة المحفوظة.', 'Opens the Home of the app itself with the saved draft.')) ?></p><?php
        if (function_exists('m4ScreenButton')) m4ScreenButton(['kind' => 'library', 'start' => '/home'], m2L('افتح الرئيسية بالمسودة', 'Open Home with the draft'));
    } elseif ($items === []) {
        ?><p><?= e(m2L('لا يوجد عنصر محفوظ، فيعرض الودجت آية اليوم كالمعتاد.', 'Nothing is saved, so the widget shows the verse of the day as usual.')) ?></p><?php
    } else {
        ?><p><?= e(m2L('بألوان ومقاسات الودجت الموجود في التطبيق، والشكل لا يتغير من هنا. خط الهاتف وحجم الودجت قد يغيّران مكان انتهاء السطر.', 'In the colours and sizes of the widget inside the app; its design cannot be changed here. The phone’s font and the widget’s size may change where lines end.')) ?></p>
        <?php foreach ($items as $i => $item): ?><<?= $i === 0 ? 'div' : 'details' ?>><?php if ($i > 0): ?><summary><?= e(m2L('العنصر ', 'Item ') . ($i + 1)) ?></summary><?php endif; ?><div class="widget-row"><?php
          foreach ($i === 0 ? ['violet', 'light', 'dark'] : ['violet'] as $skin) foreach (['ar' => 'rtl', 'en' => 'ltr'] as $language => $dir): $w = widgetContentWords($item, $language); ?>
          <figure><div class="widget-card widget-<?= $skin ?>" lang="<?= $language ?>" dir="<?= $dir ?>"><p class="widget-tag"><?= e($w['tag']) ?></p><p class="widget-verse"><?= e($w['text']) ?></p><p class="widget-hint"><?= e($w['hint']) ?></p></div>
            <figcaption><?= e(['violet' => m2L('الشكل الأساسي', 'Default'), 'light' => m2L('مع النظام: فاتح', 'Follow system: light'), 'dark' => m2L('مع النظام: داكن', 'Follow system: dark')][$skin] . ' — ' . ($language === 'ar' ? m2L('عربي', 'Arabic') : m2L('إنجليزي', 'English'))) ?></figcaption></figure><?php
          endforeach; ?></div></<?= $i === 0 ? 'div' : 'details' ?>><?php endforeach;
        if (function_exists('m4ScreenButton')) m4ScreenButton(['kind' => 'library', 'start' => '/widget-content?surface=android'], m2L('ما يفتح عند الضغط على الودجت', 'What a tap on the widget opens'));
    }
    ?></div><?php
}

/** The dashboard and MCP accept the same text and links. */
function widgetContentItem(array $row): ?array
{
    $item = [];
    foreach (WIDGET_CONTENT_FIELDS as $key => $limit) {
        $value = array_key_exists($key, $row) ? $row[$key] : '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value)) > $limit) {
            throw new InvalidArgumentException("أحد حقول الويدجت غير صالح أو تجاوز {$limit} حرفًا.");
        }
        $item[$key] = trim($value);
    }
    if (array_filter($item, static fn ($value) => $value !== '') === []) return null;
    if ($item['text_ar'] === '' && $item['text_en'] === '') {
        throw new InvalidArgumentException('اكتب نصًا بالعربية أو الإنجليزية لكل عنصر.');
    }
    $link = $item['url'];
    if ($link !== '') {
        $parts = parse_url($link);
        if (!filter_var($link, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('استخدم رابطًا عامًا يبدأ بـ https://.');
        }
    }
    return $item;
}

function setWidgetContentPanel(array $content, string $surface, int $hours, array $items): array
{
    if (count($items) > WIDGET_CONTENT_LIMIT) {
        throw new InvalidArgumentException('يمكن إضافة ما يصل إلى ٢٥ عنصرًا لكل ويدجت.');
    }
    $app = is_array($content['app'] ?? null) ? $content['app'] : [];
    $panels = is_array($app['widget_content'] ?? null) ? $app['widget_content'] : [];
    if ($items === [] && $hours === 0) {
        unset($panels[$surface]);
    } else {
        $panels[$surface] = ['mode' => $hours === 0 ? 'fixed' : 'daily', 'interval_hours' => $hours, 'items' => $items];
    }
    if ($panels === []) {
        unset($app['widget_content']);
    } else {
        $app['widget_content'] = $panels;
    }
    $content['app'] = $app;
    return $content;
}

function changeWidgetContent(array $content): array
{
    $surface = field('widget_surface');
    $interval = field('widget_interval_hours');
    if (!isset($_POST['widget_interval_hours'])) {
        $interval = match (field('widget_mode')) { 'fixed' => '0', 'daily' => '24', default => '' };
    }
    if (!isset(WIDGET_CONTENT_SURFACES[$surface]) || !preg_match('/^(?:[0-9]|1[0-9]|2[0-4])$/D', $interval)) {
        throw new InvalidArgumentException('اختيار الويدجت أو طريقة العرض غير صالح.');
    }
    $columns = [];
    foreach (WIDGET_CONTENT_FIELDS as $key => $_) {
        $column = $_POST['widget_' . $key] ?? [];
        if (!is_array($column) || !array_is_list($column) || count($column) > WIDGET_CONTENT_LIMIT) {
            throw new InvalidArgumentException('يمكن إضافة ما يصل إلى ٢٥ عنصرًا لكل ويدجت.');
        }
        $columns[$key] = $column;
    }
    $rows = count($columns['text_ar']);
    foreach ($columns as $column) {
        if (count($column) !== $rows) {
            throw new InvalidArgumentException('حقول المحتوى غير مكتملة. أعد تحميل الصفحة.');
        }
    }
    $items = [];
    for ($index = 0; $index < $rows; $index++) {
        $row = array_map(static fn (array $column) => $column[$index], $columns);
        $item = widgetContentItem($row);
        if ($item !== null) $items[] = $item;
    }
    return setWidgetContentPanel($content, $surface, (int) $interval, $items);
}

/** Library cards shown between remembrance times, in the app's default order. */
const PROMO_KINDS = [
    'name' => 'اسم من أسماء الله الحسنى', 'story' => 'قصة نبي', 'fiqh' => 'مسألة فقهية',
    'article' => 'مقالة', 'series' => 'سلسلة من المكتبة', 'radio' => 'الإذاعة',
];
/** Pages a custom card may open (the app accepts exactly these). */
const PROMO_ROUTES = [
    'quran' => 'المصحف', 'adhkar' => 'الأذكار', 'library' => 'المكتبة', 'fiqh' => 'الفقه المقارن',
    'articles' => 'المقالات', 'stories' => 'قصص الأنبياء', 'names' => 'أسماء الله الحسنى',
    'hadith' => 'الحديث', 'prayer' => 'مواقيت الصلاة',
];
const PROMO_ICONS = [
    'star' => 'نجمة', 'book' => 'كتاب', 'mosque' => 'مسجد', 'headphones' => 'سماعات',
    'video' => 'فيديو', 'idea' => 'فكرة', 'campaign' => 'إعلان', 'heart' => 'قلب',
];
const PROMO_TONES = ['الأخضر', 'الذهبي', 'الأزرق', 'البنفسجي'];
const PROMO_CUSTOM_MAX = 6;

/** The library's own sections (Seerah, Companions…): id => [title, seasons id => title]. */
function promoSections(array $draft): array
{
    $sections = [];
    foreach ($draft['appearance']['sections'] ?? [] as $row) {
        if (!is_array($row) || ($row['kind'] ?? null) !== 'links' || !is_string($row['id'] ?? null)
            || !preg_match('/\A[a-z0-9-]{1,64}\z/', $row['id'])) {
            continue;
        }
        $seasons = [];
        foreach ($row['seasons'] ?? [] as $season) {
            if (is_array($season) && is_string($season['id'] ?? null)) {
                $title = $season['title'] ?? null;
                $seasons[$season['id']] = is_array($title) ? (string) ($title['ar'] ?? $season['id']) : (is_string($title) ? $title : $season['id']);
            }
        }
        $title = $row['title'] ?? null;
        $sections[$row['id']] = [is_array($title) ? (string) ($title['ar'] ?? $row['id']) : $row['id'], $seasons];
    }
    return $sections;
}

/**
 * The rows of the dashboard form, in the saved order, filled with the
 * defaults the app uses without settings: every kind, and one series row
 * per library section. Keys are a kind, or "series:<section id>".
 */
function promoSettings(array $draft): array
{
    $promo = is_array($draft['app']['promo'] ?? null) ? $draft['app']['promo'] : [];
    $sections = promoSections($draft);
    $saved = is_array($promo['slots'] ?? null);
    $rows = [];
    $order = 1;
    $add = static function (string $key, bool $show, string $pin) use (&$rows, &$order): void {
        if (!isset($rows[$key])) {
            $rows[$key] = ['show' => $show, 'order' => $order++, 'pin' => $pin];
        }
    };
    foreach ($saved ? $promo['slots'] : [] as $slot) {
        $kind = is_array($slot) ? ($slot['kind'] ?? null) : null;
        if (!is_string($kind) || !isset(PROMO_KINDS[$kind])) {
            continue;
        }
        $pin = is_string($slot['pin'] ?? null) ? $slot['pin'] : '';
        if ($kind !== 'series') {
            $add($kind, true, $pin);
        } elseif (is_string($slot['section'] ?? null)) {
            if (isset($sections[$slot['section']])) {
                $add('series:' . $slot['section'], true, $pin);
            }
        } else {
            // Saved before series had a card each: every section shows.
            foreach ($sections as $id => $_) {
                $add('series:' . $id, true, '');
            }
        }
    }
    // Without saved settings everything shows; once saved, a missing row is hidden.
    foreach (PROMO_KINDS as $kind => $_) {
        if ($kind === 'series') {
            foreach ($sections as $id => $_) {
                $add('series:' . $id, !$saved, '');
            }
        } else {
            $add($kind, !$saved, '');
        }
    }
    uasort($rows, static fn ($a, $b) => $a['order'] <=> $b['order']);
    $seconds = $promo['seconds'] ?? 3;
    return [
        'enabled' => ($promo['enabled'] ?? true) !== false,
        'seconds' => is_int($seconds) && $seconds >= 2 && $seconds <= 10 ? $seconds : 3,
        'slots' => $rows,
        'sections' => $sections,
        'custom' => array_values(array_filter($promo['custom'] ?? [], 'is_array')),
    ];
}

/** The label of a form row: a kind, or a series by its section's title. */
function promoRowLabel(string $key, array $sections): string
{
    return str_starts_with($key, 'series:')
        ? 'سلسلة: ' . ($sections[substr($key, 7)][0] ?? substr($key, 7))
        : PROMO_KINDS[$key];
}

function promoText(mixed $value, int $max, string $label, bool $required = false): string
{
    $text = is_string($value) ? trim($value) : '';
    if (!is_string($value) && $value !== null) {
        throw new InvalidArgumentException('قيمة الحقل غير صالحة.');
    }
    if ($required && $text === '') {
        throw new InvalidArgumentException("اكتب {$label}.");
    }
    if (mb_strlen($text) > $max) {
        throw new InvalidArgumentException("اختصر {$label} إلى {$max} حرفًا.");
    }
    return $text;
}

function changeLibraryPromo(array $content): array
{
    $seconds = filter_var(field('seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 10]]);
    if ($seconds === false) {
        throw new InvalidArgumentException('مدة كل بطاقة من ٢ إلى ١٠ ثوانٍ.');
    }
    $posted = $_POST['slot'] ?? [];
    if (!is_array($posted)) {
        throw new InvalidArgumentException('قيمة الحقل غير صالحة.');
    }
    $sections = promoSections($content);
    $keys = array_keys(array_diff_key(PROMO_KINDS, ['series' => true]));
    foreach ($sections as $id => $_) {
        $keys[] = 'series:' . $id;
    }
    foreach (array_keys($posted) as $key) {
        if (!in_array($key, $keys, true)) {
            throw new InvalidArgumentException('قسم غير موجود في بطاقات المكتبة.');
        }
    }
    $slots = [];
    foreach ($keys as $key) {
        $label = promoRowLabel($key, $sections);
        $row = is_array($posted[$key] ?? null) ? $posted[$key] : [];
        $order = filter_var($row['order'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
        if ($order === false) {
            throw new InvalidArgumentException("ترتيب «{$label}» رقم من ١ إلى ٩٩٩.");
        }
        $pin = is_string($row['pin'] ?? null) ? trim($row['pin']) : '';
        if ($pin !== '' && !preg_match('/\A[A-Za-z0-9_.:-]{1,120}\z/', $pin)) {
            throw new InvalidArgumentException("المحتوى المثبت في «{$label}» غير صالح.");
        }
        $slot = str_starts_with($key, 'series:')
            ? ['kind' => 'series', 'section' => substr($key, 7), 'pin' => $pin]
            : ['kind' => $key, 'pin' => $pin];
        if (isset($row['show'])) {
            $slots[] = ['order' => $order, 'index' => count($slots), 'slot' => array_filter($slot)];
        }
    }
    usort($slots, static fn ($a, $b) => [$a['order'], $a['index']] <=> [$b['order'], $b['index']]);
    $rows = $_POST['custom'] ?? [];
    if (!is_array($rows)) {
        throw new InvalidArgumentException('قيمة الحقل غير صالحة.');
    }
    $custom = [];
    foreach (array_values($rows) as $index => $row) {
        if (!is_array($row) || $index >= PROMO_CUSTOM_MAX) {
            continue;
        }
        $number = $index + 1;
        $ar = promoText($row['ar'] ?? null, 80, "عنوان البطاقة {$number}");
        if ($ar === '' || isset($row['remove'])) {
            continue;
        }
        $card = [
            'ar' => $ar,
            'en' => promoText($row['en'] ?? null, 80, "العنوان الإنجليزي للبطاقة {$number}"),
            'subtitle_ar' => promoText($row['subtitle_ar'] ?? null, 160, "وصف البطاقة {$number}"),
            'subtitle_en' => promoText($row['subtitle_en'] ?? null, 160, "الوصف الإنجليزي للبطاقة {$number}"),
        ];
        $tone = filter_var($row['tone'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => count(PROMO_TONES) - 1]]);
        $icon = $row['icon'] ?? 'star';
        if ($tone === false || !is_string($icon) || !isset(PROMO_ICONS[$icon])) {
            throw new InvalidArgumentException("اختر لون البطاقة {$number} وأيقونتها من القائمة.");
        }
        $card['tone'] = $tone;
        $card['icon'] = $icon;
        $target = is_string($row['target'] ?? null) ? trim($row['target']) : '';
        $link = promoText($row['link'] ?? null, 500, "رابط البطاقة {$number}");
        if ($link !== '') {
            if (!preg_match('~\Ahttps://[^\s/@]+(?:/[^\s]*)?\z~', $link) || parse_url($link, PHP_URL_HOST) === null) {
                throw new InvalidArgumentException("رابط البطاقة {$number} يجب أن يبدأ بـ https://");
            }
            $card['link'] = $link;
        } elseif (str_starts_with($target, 'route:') && isset(PROMO_ROUTES[substr($target, 6)])) {
            $card['route'] = substr($target, 6);
        } elseif (str_starts_with($target, 'section:') && preg_match('/\A[a-z0-9-]{1,64}\z/', substr($target, 8))) {
            $card['section'] = substr($target, 8);
        } else {
            throw new InvalidArgumentException("اختر الصفحة التي تفتحها البطاقة {$number} أو اكتب رابطًا.");
        }
        $until = is_string($row['until'] ?? null) ? trim($row['until']) : '';
        if ($until !== '') {
            if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $until) || !checkdate((int) substr($until, 5, 2), (int) substr($until, 8, 2), (int) substr($until, 0, 4))) {
                throw new InvalidArgumentException("اكتب تاريخ انتهاء البطاقة {$number} بصيغة سنة-شهر-يوم.");
            }
            $card['until'] = $until;
        }
        $custom[] = array_filter($card, static fn ($value) => $value !== '');
    }
    $app = is_array($content['app'] ?? null) ? $content['app'] : [];
    $app['promo'] = [
        'enabled' => isset($_POST['enabled']),
        'seconds' => $seconds,
        'slots' => array_column($slots, 'slot'),
        'custom' => $custom,
    ];
    $content['app'] = $app;
    return $content;
}

/**
 * What a card kind can be pinned to, for the dashboard's lists:
 * kind => [id => title]. Fiqh issues come from the published fiqh tables.
 */
function promoChoices(array $draft, ?PDO $db): array
{
    $title = static fn (mixed $value, string $fallback): string => is_array($value)
        ? (string) ($value['ar'] ?? $fallback) : (is_string($value) ? $value : $fallback);
    $choices = array_fill_keys(array_keys(PROMO_KINDS), []);
    foreach ($draft['library']['names'] ?? [] as $index => $row) {
        if (is_array($row)) {
            $number = is_int($row['number'] ?? null) ? $row['number'] : $index + 1;
            $choices['name'][(string) $number] = $number . ' · ' . $title($row['title'] ?? null, '');
        }
    }
    foreach (storyProphets($draft) as $id => $prophet) {
        $choices['story'][$id] = $prophet[0];
    }
    foreach ($draft['library']['articles'] ?? [] as $row) {
        if (is_array($row) && is_string($row['id'] ?? null)) {
            $choices['article'][$row['id']] = $title($row['title'] ?? null, $row['id']);
        }
    }
    foreach ($draft['appearance']['sections'] ?? [] as $row) {
        if (is_array($row) && ($row['kind'] ?? null) === 'links' && is_string($row['id'] ?? null)) {
            $choices['series'][$row['id']] = $title($row['title'] ?? null, $row['id']);
        }
    }
    if ($db !== null) {
        try {
            $rows = $db->query('SELECT r.issue_id, r.body FROM fiqh_published p
                JOIN fiqh_revisions r ON r.issue_id = p.issue_id AND r.revision = p.revision ORDER BY r.issue_id');
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $body = json_decode((string) $row['body'], true);
                $choices['fiqh'][(string) $row['issue_id']] = $title(is_array($body) ? ($body['title'] ?? null) : null, (string) $row['issue_id']);
            }
        } catch (PDOException) {
            // No fiqh tables yet: nothing to pin.
        }
    }
    return $choices;
}

/**
 * Prophets in the stories catalog, in order: id => [Arabic, English,
 * aliases]. The dashboard's list, when it has one, replaces the default.
 */
function storyProphets(?array $content = null): array
{
    $custom = [];
    foreach (($content['storyProphets'] ?? []) as $row) {
        if (is_array($row) && is_string($row[0] ?? null) && is_string($row[1] ?? null) && is_string($row[2] ?? null)) {
            $custom[$row[0]] = [$row[1], $row[2], is_array($row[3] ?? null) ? $row[3] : []];
        }
    }
    if ($custom !== []) {
        return $custom;
    }
    // Same list and file-name aliases as prophet-stories/catalog.php.
    return [
        'adam' => ['آدم', 'Adam', []],
        'idris' => ['إدريس', 'Idris', []],
        'nuh' => ['نوح', 'Nuh', ['noah']],
        'hud' => ['هود', 'Hud', []],
        'salih' => ['صالح', 'Salih', ['saleh']],
        'ibrahim' => ['إبراهيم', 'Ibrahim', ['abraham', 'ibraheem']],
        'lut' => ['لوط', 'Lut', ['lot']],
        'ismail' => ['إسماعيل', 'Ismail', ['ishmael']],
        'ishaq' => ['إسحاق', 'Ishaq', ['isaac']],
        'yaqub' => ['يعقوب', 'Yaqub', ['jacob', 'yaqoob']],
        'yusuf' => ['يوسف', 'Yusuf', ['joseph', 'yousef']],
        'ayyub' => ['أيوب', 'Ayyub', ['job', 'ayoub']],
        'shuayb' => ['شعيب', 'Shuayb', ['shuaib', 'shoaib']],
        'musa' => ['موسى', 'Musa', ['moses', 'mousa']],
        'harun' => ['هارون', 'Harun', ['aaron', 'haroon']],
        'dhulkifl' => ['ذو الكفل', 'Dhul-Kifl', ['dhul-kifl', 'dhualkifl', 'dhu-al-kifl']],
        'dawud' => ['داود', 'Dawud', ['david', 'dawood']],
        'sulayman' => ['سليمان', 'Sulayman', ['solomon', 'sulaiman']],
        'ilyas' => ['إلياس', 'Ilyas', ['elijah', 'elias']],
        'alyasa' => ['اليسع', 'Al-Yasa', ['al-yasa', 'elisha']],
        'yunus' => ['يونس', 'Yunus', ['jonah', 'younes']],
        'zakariya' => ['زكريا', 'Zakariya', ['zechariah', 'zakaria']],
        'yahya' => ['يحيى', 'Yahya', ['john']],
        'isa' => ['عيسى', 'Isa', ['jesus', 'eesa']],
        'muhammad' => ['محمد', 'Muhammad', ['mohamed', 'mohammed']],
    ];
}

/**
 * Reads «1: عنوان الحلقة | Episode title» lines into episode titles.
 *
 * @return array<string, array{ar: string, en: string}>
 */
function parseEpisodeTitles(string $text): array
{
    $episodes = [];
    foreach (preg_split('/\R/', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (!preg_match('/\A([0-9٠-٩]{1,4})\s*[:：-]\s*(.+)\z/u', $line, $parts)) {
            throw new InvalidArgumentException("اكتب كل حلقة في سطر: «١: العنوان | Title». السطر: $line");
        }
        $number = (int) strtr($parts[1], ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        [$ar, $en] = array_map('trim', array_pad(explode('|', $parts[2], 2), 2, ''));
        if ($number < 1 || mb_strlen($ar) > 120 || mb_strlen($en) > 120) {
            throw new InvalidArgumentException("عنوان الحلقة غير صالح: $line");
        }
        $episodes[(string) $number] = ['ar' => $ar, 'en' => $en];
    }
    ksort($episodes, SORT_NUMERIC);
    return $episodes;
}

/** «id | الاسم | English | alias, alias» lines into the prophets list. */
function changeStoryProphets(array $content): array
{
    $rows = [];
    $tokens = [];
    foreach (preg_split('/\R/u', field('prophets')) as $line) {
        if (trim($line) === '') {
            continue;
        }
        [$id, $ar, $en, $aliases] = array_map('trim', array_pad(explode('|', $line, 4), 4, ''));
        $id = strtolower($id);
        $aliases = array_values(array_filter(array_map(static fn ($a) => strtolower(trim($a)), explode(',', $aliases))));
        if (!preg_match('/\A[a-z][a-z-]{1,30}\z/', $id) || $ar === '' || $en === '' || mb_strlen($ar) > 40 || mb_strlen($en) > 60) {
            throw new InvalidArgumentException("اكتب كل نبي في سطر: المعرّف | الاسم | English | أسماء ملفات بديلة. السطر: {$line}");
        }
        foreach ([$id, ...$aliases] as $token) {
            if (!preg_match('/\A[a-z][a-z-]{1,30}\z/', $token) || isset($tokens[$token])) {
                throw new InvalidArgumentException("الاسم «{$token}» مكرر أو غير صالح؛ استخدم حروفًا إنجليزية صغيرة وشرطة.");
            }
            $tokens[$token] = true;
        }
        $rows[] = [$id, $ar, $en, $aliases];
    }
    if ($rows === [] || count($rows) > 60) {
        throw new InvalidArgumentException('أضف نبيًا واحدًا على الأقل (٦٠ على الأكثر).');
    }
    $content['storyProphets'] = $rows;
    return $content;
}

function changeStoryTitles(array $content): array
{
    if (isset($_POST['prophets'])) {
        return changeStoryProphets($content);
    }
    $id = field('story');
    if (!isset(storyProphets($content)[$id])) {
        throw new InvalidArgumentException('اختر قصة صالحة.');
    }
    if (field('op') === 'move_episode') {
        // M4-04: a new place for one episode; recordings, titles and text stay exactly as they are (see library-catalog.php).
        $known = [];
        try {
            foreach (groupStoryFiles(listStoryFiles(storyMedia(), false), false) as $episode) {
                $identity = libraryStoryEpisode($episode['key'], $content);
                if ($identity !== null && $identity['prophet'] === $id) $known[] = $identity['number'];
            }
        } catch (Throwable) {
            // No media folder (a test or a fresh site): the titled episodes are the known ones.
        }
        return libraryStoryMove($content, $id, integer(field('number'), 1, 999999), field('direction'), $known);
    }
    $entry = [
        'ar' => field('title_ar'), 'en' => field('title_en'),
        'descriptionAr' => field('description_ar'), 'descriptionEn' => field('description_en'),
        'hidden' => isset($_POST['hidden']),
        'episodes' => parseEpisodeTitles(field('episodes')),
    ];
    // The owner's episode order (M4-04) is not part of this form; saving the titles keeps it.
    if (isset($content['stories'][$id]['order'])) $entry['order'] = $content['stories'][$id]['order'];
    foreach (['ar', 'en'] as $key) {
        if (mb_strlen($entry[$key]) > 80) {
            throw new InvalidArgumentException('اختصر عنوان القصة.');
        }
    }
    foreach (['descriptionAr', 'descriptionEn'] as $key) {
        if (mb_strlen($entry[$key]) > 600) {
            throw new InvalidArgumentException('اختصر وصف القصة إلى ٦٠٠ حرف.');
        }
    }
    $content['stories'] = is_array($content['stories'] ?? null) ? $content['stories'] : [];
    $content['stories'][$id] = $entry;
    return $content;
}

function changeAdhkarGroups(array $content): array
{
    $id = field('group');
    $groups = $content['adhkar']['daily']['groups'] ?? [];
    $entries = array_column($content['adhkar']['daily']['entries'] ?? [], null, 'id');
    foreach ($groups as $index => $group) {
        if (($group['id'] ?? null) !== $id) {
            continue;
        }
        $ar = field('title_ar');
        $en = field('title_en');
        if ($ar === '' || $en === '' || mb_strlen($ar) > 60 || mb_strlen($en) > 60) {
            throw new InvalidArgumentException('اكتب عنوان المجموعة بالعربية والإنجليزية (٦٠ حرفًا على الأكثر).');
        }
        $order = array_values(array_filter(array_map('trim', preg_split('/\R/', field('entries')))));
        if ($order === []) {
            throw new InvalidArgumentException('اختر ذكرًا واحدًا على الأقل للمجموعة.');
        }
        foreach ($order as $entry) {
            if (!isset($entries[$entry])) {
                throw new InvalidArgumentException("الذكر «{$entry}» غير موجود في أذكار اليوم.");
            }
        }
        if (count(array_unique($order)) !== count($order)) {
            throw new InvalidArgumentException('ذكر مكرر في المجموعة.');
        }
        $content['adhkar']['daily']['groups'][$index]['title'] = ['ar' => $ar, 'en' => $en];
        $content['adhkar']['daily']['groups'][$index]['entries'] = $order;
        return $content;
    }
    throw new InvalidArgumentException('المجموعة غير موجودة.');
}
