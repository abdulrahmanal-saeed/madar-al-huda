<?php
declare(strict_types=1);

/*
 * M4-13: the pages of the private screen preview (m4-screen.php). The panel is a plain dashboard page of its own; the app runs inside
 * it in a sandboxed frame, from the installed build, with a small script in front of it (m4-screen-shim.js) that keeps storage in
 * memory and sends every request of the app to the private copy.
 */

/** The page's signed-in person, for buttons drawn deep inside a view. */
function m4ScreenViewer(?array $set = null): ?array
{
    static $user = null;
    if ($set !== null) $user = $set;
    return $user;
}

/** "Preview as the user sees it" for [$change]. Only the owner gets it; a signature change of the store is never made by looking. */
function m4ScreenButton(array $change, string $label = 'معاينة كما يراها المستخدم', string $note = ''): void
{
    if ((m4ScreenViewer()['role'] ?? null) !== 'owner') return;
    ?>
    <form method="post" action="./?section=home" target="_blank" class="inline m4-screen-open">
      <?php controls('m4_screen_open'); ?>
      <input type="hidden" name="change" value="<?= e(json_encode($change, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?>">
      <button><?= e($label) ?></button><?php if ($note !== ''): ?> <small><?= e($note) ?></small><?php endif; ?>
    </form>
    <?php
}

/** Editors whose text goes into the library draft => the screen of the app that shows it. */
const M4_SCREEN_LIBRARY_EDITORS = ['daily' => '/worship/adhkar', 'daily_duas' => '/home', 'merits' => '/worship/tasbih', 'hisn' => '/worship/adhkar', 'duas' => '/worship/adhkar/quran-duas', 'adhkar_groups' => '/worship/adhkar',
    'names' => '/library/names', 'fiqh' => '/library/fiqh', 'reciters' => '/quran', 'appearance' => '/home', 'library_sections' => '/library', 'story_titles' => '/library/prophet-stories', 'app_settings' => '/home', 'library_promo' => '/library',
    'widget_content' => '/home', 'articles' => '/library/articles', 'library_catalog' => '/library', 'quran_catalog' => '/quran', 'defaults_catalog' => '/worship/prayer-times', 'worship_catalog' => '/worship/adhkar'];

/** Editors that publish one item at a time: the change is previewed from the item's own confirmation page. */
const M4_SCREEN_ITEM_EDITORS = ['fiqh_editor' => '/library/fiqh', 'hadith_editor' => '/library/hadith', 'academy' => '/academy', 'journeys' => '/journeys', 'tafsir_journey' => '/journeys',
    'stories' => '/library/prophet-stories', 'episode_texts' => '/library', 'tafsir' => '/quran', 'catalog' => '/library', 'relationships' => '/library', 'topics' => '/library', 'review' => '/home',
    'design_studio' => '/home', 'm3_release' => '/home'];

function m4ScreenSectionButton(string $section): void
{
    if (isset(M4_SCREEN_LIBRARY_EDITORS[$section])) {
        m4ScreenButton(['kind' => 'library', 'start' => M4_SCREEN_LIBRARY_EDITORS[$section]], 'معاينة كما يراها المستخدم', 'المسودة كلها على نسخة خاصة، قبل وبعد.');
    } elseif (isset(M4_SCREEN_ITEM_EDITORS[$section])) {
        m4ScreenButton(['kind' => 'live', 'start' => M4_SCREEN_ITEM_EDITORS[$section]], 'معاينة كما يراها المستخدم', 'يفتح المنشور الآن. لمعاينة مسودة عنصر بعينه اضغط الزر نفسه من صفحة تأكيد نشره.');
    }
}

// ---- The panel ----------------------------------------------------------------------------------------------------------------

function m4ScreenPage(PDO $db, array $user, ?array $session): void
{
    $home = rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php')), '/\\') . '/';
    $asset = static fn (string $name): string => $home . $name . '?v=' . (string) @filemtime(__DIR__ . '/' . $name);
    $post = $home . '?section=home';
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; frame-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    $builds = m4ScreenBuilds();
    $proof = m4ScreenProofBuild();
    $views = [];
    if ($session !== null) foreach (array_slice(explode(',', is_string($_GET['v'] ?? null) ? $_GET['v'] : ''), 0, 2) as $id) {
        $row = m4ScreenViewRow($db, $session, $id);
        if ($row !== null) $views[] = $row;
    }
    $now = $views !== [] ? $views[0]['settings'] : ($session === null ? null : m4ScreenSettings([], $session));
    $changed = $session !== null && $session['problem'] === null && $session['change']['kind'] !== 'live';
    $form = static function (string $action) use ($post): void { ?><form method="post" action="<?= e($post) ?>" class="inline"><?php controls($action); };
    ?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>معاينة كما يراها المستخدم · مدار الهدى</title>
  <link rel="stylesheet" href="/madar-web/brand.css">
  <link rel="stylesheet" href="<?= e($asset('dashboard.css')) ?>">
  <link rel="stylesheet" href="<?= e($asset('m4-screen.css')) ?>">
</head>
<body class="screen-page">
<main id="screen-panel" tabindex="-1">
  <header class="screen-head">
    <h1>معاينة كما يراها المستخدم</h1>
    <p><a href="<?= e($home) ?>">لوحة الإدارة</a></p>
  </header>
  <?php if (is_string($_SESSION['m4_screen_notice'] ?? null)): ?><p class="alert" role="status"><?= e($_SESSION['m4_screen_notice']) ?></p><?php endif; ?>
  <?php if ($session === null): ?>
    <p class="alert warn" role="alert">لا توجد جلسة معاينة مفتوحة، أو انتهت. افتحها من زر «معاينة كما يراها المستخدم» في صفحة ما تعدّله.</p>
  <?php else: ?>
    <section class="panel" aria-labelledby="screen-what">
      <h2 id="screen-what"><bdi><?= e($session['label']) ?></bdi></h2>
      <p>هذا هو التطبيق نفسه يعمل على نسخة خاصة من البيانات لا يراها غيرك. لا يُنشر شيء من هنا، ولا يصل أي ضغط داخله إلى الخادم الحي.
        تنتهي الجلسة خلال <strong><?= e(arabicDigits((string) max(1, (int) ceil(($session['expires_at'] - time()) / 60)))) ?></strong> دقيقة وتُحذف نسختها.</p>
      <?php if ($session['problem'] !== null): ?><p class="alert warn" role="alert">لا يمكن عرض «بعد» الآن: <?= e($session['problem']) ?></p><?php endif; ?>
      <?php $form('m4_screen_close'); ?><button class="quiet">إغلاق المعاينة وحذف نسختها</button></form>
    </section>

    <?php if ($builds === []): ?>
      <p class="alert warn" role="alert">لم تُجهَّز نسخة التطبيق الخاصة بالمعاينة على هذا الخادم بعد، فلا يمكن عرض الشاشات. تُبنى بأداة <bdi dir="ltr">tool/screen_app/build.py</bdi> وتوضع في المخزن الخاص. المسودات تعمل كالمعتاد، والتغيير البصري يبقى موقوفًا.</p>
    <?php else: ?>

    <?php if ($changed && $session['visual']): ?>
    <section class="panel" aria-labelledby="screen-proof">
      <h2 id="screen-proof">إثبات الشكل قبل النشر</h2>
      <p>هذا التغيير يمس ما تراه العين، فلا يُنشر قبل أن تراجع الشاشات الأربع وتعتمدها واحدة واحدة. الإثبات لهذا التغيير وحده، ولمدة قصيرة، ويسقط إن تغيّر أي شيء.</p>
      <?php if ($proof === null): ?><p class="alert warn">لا توجد نسخة من الإصدار القادم تقيس شاشتها، فلا يمكن الإثبات.</p><?php endif; ?>
      <?php foreach ($session['needs'] as $need): $host = (string) parse_url($need['url'], PHP_URL_HOST); $own = $host === JRN_MEDIA_HOST; ?>
        <div class="screen-need"><span>يجب أن تظهر: <strong><?= e($need['label']) ?></strong> <small><bdi dir="ltr"><?= e($host) ?></bdi></small></span>
          <?php if (!$own && !in_array($need['url'], $session['allowed'], true)): $form('m4_screen_cover'); ?>
            <input type="hidden" name="url" value="<?= e($need['url']) ?>"><button>السماح بفتح الصورة من موقعها</button></form>
          <?php endif; ?></div>
      <?php endforeach; ?>
      <ol class="screen-looks">
        <?php foreach (M4_SCREEN_SCENARIOS as $name => $look): $state = m4ScreenScenario($db, $session, $name); ?>
          <li data-scenario="<?= e($name) ?>"><strong><?= e($look['label']) ?></strong>
            <span class="badge <?= $state['accepted'] ? 'published' : 'warn' ?>"><?= $state['accepted'] ? 'اعتمدتَها' : 'تنتظرك' ?></span>
            <?php if ($proof !== null) foreach ($state['missing'] === [] ? [['label' => '', 'start' => $session['start']]] : $state['missing'] as $need): $form('m4_screen_view'); ?>
              <input type="hidden" name="scenario" value="<?= e($name) ?>"><input type="hidden" name="start" value="<?= e($need['start']) ?>"><button><?= $need['label'] === '' ? 'افتحها' : 'افتحها عند ' . e($need['label']) ?></button></form>
            <?php endforeach; ?>
            <?php if (!$state['accepted'] && $state['views'] !== []): ?>
              <?php if ($state['problems'] === []): $form('m4_screen_confirm'); ?><input type="hidden" name="scenario" value="<?= e($name) ?>"><button class="primary">راجعتها وأعتمدها</button></form>
              <?php else: ?><ul><?php foreach (array_slice($state['problems'], 0, 6) as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul><?php endif; ?>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
    </section>
    <?php elseif ($changed): ?>
      <p class="panel">هذا التغيير لا يغيّر صورًا أو ألوانًا، فلا يحتاج إثبات شكل. نشره يعتمد على صفحة معاينته وتأكيدها كالمعتاد.</p>
    <?php endif; ?>

    <section class="panel" aria-labelledby="screen-free">
      <h2 id="screen-free">افتح شاشة بأي إعداد</h2>
      <form method="post" action="<?= e($post) ?>" class="screen-settings"><?php controls('m4_screen_view'); ?>
        <?php
        $select = static function (string $name, string $label, array $options, string $picked): void {
            echo '<label>' . e($label) . ' <select name="' . e($name) . '">';
            foreach ($options as $value => $text) echo '<option value="' . e((string) $value) . '"' . ((string) $value === $picked ? ' selected' : '') . '>' . e($text) . '</option>';
            echo '</select></label>';
        };
        $select('moment', 'اللحظة', $changed ? ['both' => 'قبل وبعد', 'after' => 'بعد التغيير', 'before' => 'قبل التغيير'] : ['before' => 'المنشور الآن'], count($views) === 2 ? 'both' : ($views[0]['moment'] ?? 'both'));
        $select('build', 'نسخة التطبيق', array_column(array_map(static fn (array $b): array => [$b['id'], ($b['kind'] === 'next' ? 'الإصدار القادم' : 'الإصدار المنشور') . ' · ' . $b['label']], $builds), 1, 0), $views[0]['build'] ?? ($proof['id'] ?? $builds[0]['id']));
        $select('platform', 'المنصة', ['android' => 'أندرويد', 'ios' => 'آيفون', 'web' => 'الموقع'], $now['platform']);
        $select('language', 'اللغة', ['ar' => 'العربية', 'en' => 'English'], $now['language']);
        $select('theme', 'الثيم', ['light' => 'فاتح', 'dark' => 'داكن'], $now['theme']);
        $select('learner', 'المستخدم', ['new' => 'جديد', 'half' => 'في منتصف الطريق', 'done' => 'أنهى كل شيء'], $now['learner']);
        $select('region', 'المنطقة', array_map(static fn (?array $r): string => $r['label'] ?? 'لم يحددها', m4ScreenRegions()), $now['region']);
        ?>
        <label>العرض <input name="width" type="number" min="280" max="1600" value="<?= e($now['width']) ?>"></label>
        <label>الارتفاع <input name="height" type="number" min="400" max="1200" value="<?= e($now['height']) ?>"></label>
        <label>حجم الخط ٪ <input name="scale" type="number" min="100" max="200" step="10" value="<?= e((int) round($now['scale'] * 100)) ?>"></label>
        <label>التاريخ <input name="date" type="date" value="<?= e($now['date']) ?>"></label>
        <label>أول شاشة <input name="start" dir="ltr" value="<?= e($now['start']) ?>" pattern="\/[A-Za-z0-9\/_:.%?=&amp;\-]*"></label>
        <button class="primary">افتح</button>
      </form>
    </section>

    <?php if ($views !== []): ?>
    <section class="screen-frames" aria-label="الشاشات">
      <?php foreach ($views as $view): $s = $view['settings']; ?>
        <figure>
          <figcaption><?= $view['moment'] === 'before' ? 'قبل' : 'بعد' ?><?= $view['scenario'] !== null ? ' · ' . e(M4_SCREEN_SCENARIOS[$view['scenario']]['label']) : '' ?>
            <button type="button" data-reload="<?= e($view['id']) ?>">إعادة الفتح</button></figcaption>
          <iframe title="<?= $view['moment'] === 'before' ? 'التطبيق قبل التغيير' : 'التطبيق بعد التغيير' ?>" sandbox="allow-scripts allow-same-origin" width="<?= e($s['width']) ?>" height="<?= e($s['height']) ?>"
            src="<?= e(m4ScreenBase() . 'view/' . $view['id'] . $s['start']) ?>" id="frame-<?= e($view['id']) ?>"></iframe>
          <div class="screen-state" data-state="<?= e(m4ScreenBase() . 'state/' . $view['id']) ?>" data-scenario="<?= e((string) $view['scenario']) ?>" role="status">تُفتح الشاشة…</div>
        </figure>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <details class="panel"><summary>ما الذي تثبته هذه المعاينة، وما الذي لا تثبته؟</summary>
      <ul>
        <li>تعرض كود التطبيق نفسه: شاشاته وخطوطه وتنقله وقارئ بياناته، داخل متصفحك.</li>
        <li>لا تثبت شكل الهاتف: الخط الاحتياطي والرموز التعبيرية والأداء والإشعارات والأذان تُجرَّب على جهاز.</li>
        <li>الصوت والفيديو وخدمة صفحات القرآن الخارجية لا تعمل هنا. الطبعات المستضافة على خادمنا تعمل.</li>
        <li>التاريخ المحاكى يخص التطبيق وحده؛ ما يحدده الخادم بوقته يتبع تاريخ اليوم.</li>
        <li>المستخدم الذي له تقدم مُختلق بالكامل؛ لا يوجد تقدم أي متعلم حقيقي على الخادم.</li>
      </ul>
    </details>
    <?php endif; ?>
  <?php endif; ?>
</main>
<script src="<?= e($asset('m4-screen-panel.js')) ?>" defer></script>
</body>
</html>
<?php
}

// ---- The app's own page -------------------------------------------------------------------------------------------------------

/** One text file of the build, only when it is the file the manifest names. */
function m4ScreenBuildText(array $build, string $file): string
{
    $path = m4ScreenBuildRoot() . "/{$build['id']}/app/{$file}";
    $body = is_file($path) && !is_link($path) ? (string) file_get_contents($path) : '';
    if ($body === '' || !hash_equals((string) ($build['files'][$file]['sha256'] ?? ''), hash('sha256', $body))) m4ScreenStop(409, 'ملف من نسخة المعاينة لا يطابق بصمته، فتوقفت المعاينة.');
    return $body;
}

/** What the preferences of the made-up user hold, in the app's own keys. */
function m4ScreenPreferences(PDO $copy, array $settings): array
{
    $put = ['settings.schemaVersion' => '1', 'settings.language' => $settings['language'], 'settings.theme' => $settings['theme'], 'settings.reduceMotion' => true, 'app.firstRunDone.v1' => true];
    $place = m4ScreenRegions()[$settings['region']]['place'] ?? null;
    if ($place !== null) $put['worship.city'] = json_encode($place, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if ($settings['learner'] === 'new') return $put;
    $day = $settings['date'] !== '' ? $settings['date'] : gmdate('Y-m-d');
    $began = gmdate('Y-m-d', (int) strtotime($day . ' 12:00 UTC') - 5 * 86400);
    // An old choice of someone who used the app before the owner's defaults existed: it must win over them.
    $put['tasbih.v1'] = json_encode(['phrase' => 1, 'goal' => 100, 'count' => 40, 'day' => $day, 'today' => 40, 'total' => 1240], JSON_THROW_ON_ERROR);
    $put['worship.dailyReadingPlan.v1'] = null;
    $journeys = [];
    foreach (jrnPublicPayload($copy, 'journeys', [])['journeys'] ?? [] as $row) {
        $def = $row['definition'] ?? [];
        $ids = array_map(static fn (array $s): string => (string) $s['id'], jrnSessions($def));
        if ($settings['learner'] === 'half') $ids = array_slice($ids, 0, intdiv(count($ids), 2));
        $done = [];
        foreach ($ids as $id) $done[$id] = ['completed' => true, 'completedOn' => $began];
        $journeys[$row['id']] = ['journeyId' => $row['id'], 'definitionVersion' => (int) ($def['version'] ?? 1), 'perDay' => 1, 'started' => $began, 'sessions' => (object) $done];
    }
    if ($journeys !== []) $put['journeys.v1'] = json_encode(['version' => 1, 'journeys' => $journeys], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return array_filter($put, static fn (mixed $v): bool => $v !== null);
}

/** The app's index page as it was built, with the private-preview script in front of it. */
function m4ScreenFrame(PDO $db, array $session, array $view): void
{
    $build = m4ScreenBuild($view['build']) ?? m4ScreenStop(409, 'نسخة التطبيق المطلوبة للمعاينة غير موجودة على الخادم.');
    $key = bin2hex(random_bytes(24));
    $db->prepare('UPDATE m4_screen_views SET report_key = ? WHERE id = ?')->execute([hash('sha256', $key), $view['id']]);
    $copy = m4ScreenOpenCopy(m4ScreenCopyFile($session['id'], $view['moment']));
    $s = $view['settings'];
    $base = m4ScreenBase();
    $files = "{$base}build/{$build['id']}/";
    $json = static fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    $config = $json(['files' => $files, 'feed' => "{$base}feed/{$view['id']}", 'report' => "{$base}report/{$view['id']}", 'key' => $key, 'host' => JRN_MEDIA_HOST, 'covers' => $session['allowed'],
        'settle' => $build['kind'] === 'shipped', 'platform' => $s['platform'], 'scale' => $s['scale'], 'date' => $s['date'], 'preferences' => (object) m4ScreenPreferences($copy, $s), 'learner' => m4ScreenLearner($copy, $s['learner'])]);
    $nonce = base64_encode(random_bytes(18));
    $boot = m4ScreenBuildText($build, 'flutter_bootstrap.js');
    // The build ends by starting itself with its own addresses; here it starts from the installed files.
    $cut = strrpos($boot, '_flutter.loader.load(');
    if ($cut === false || stripos($boot, '</script') !== false) m4ScreenStop(409, 'نسخة التطبيق لا تصلح للمعاينة.');
    $boot = substr($boot, 0, $cut) . '_flutter.loader.load({config:' . $json(['entrypointBaseUrl' => $files, 'assetBase' => $files, 'canvasKitBaseUrl' => $files . 'canvaskit/', 'fontFallbackBaseUrl' => $files . 'none/']) . '});';
    $page = m4ScreenBuildText($build, 'index.html');
    $shim = rtrim(dirname((string) $_SERVER['SCRIPT_NAME']), '/\\') . '/m4-screen-shim.js?v=' . (string) @filemtime(__DIR__ . '/m4-screen-shim.js');
    $page = preg_replace('#<base href="[^"]*">#', '<base href="' . e("{$base}view/{$view['id']}/") . '"><meta name="robots" content="noindex, nofollow"><script type="application/json" id="madar-screen">' . addcslashes($config, '\\$') . '</script><script src="' . e($shim) . '"></script>', $page, 1, $based);
    $page = preg_replace('#<link rel="(?:manifest|apple-touch-icon|icon)"[^>]*>#', '', (string) $page);
    $page = str_replace('src="splash-logo.png"', 'src="' . e($files) . 'splash-logo.png"', (string) $page);
    $page = preg_replace('#<script>#', '<script nonce="' . $nonce . '">', $page);
    $page = preg_replace_callback('#<script src="flutter_bootstrap\.js"[^>]*></script>#', static fn (): string => '<script nonce="' . $nonce . '">' . $boot . '</script>', (string) $page, 1, $booted);
    if ($based !== 1 || $booted !== 1) m4ScreenStop(409, 'نسخة التطبيق لا تصلح للمعاينة.');
    $covers = implode(' ', array_unique(array_filter(array_map(static function (string $url): string {
        $p = parse_url($url);
        return ($p['scheme'] ?? '') === 'https' && preg_match('/^[A-Za-z0-9.-]{3,253}$/D', (string) ($p['host'] ?? '')) === 1 && !isset($p['port'], $p['user']) ? 'https://' . $p['host'] : '';
    }, $session['allowed']))));
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-{$nonce}' 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' blob: data: {$covers}; connect-src 'self' {$covers}; font-src 'self' data: blob:; worker-src 'none'; media-src 'none'; frame-src 'none'; base-uri 'self'; form-action 'none'; frame-ancestors 'self'");
    header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
    echo $page;
}
