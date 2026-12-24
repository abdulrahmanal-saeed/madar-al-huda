<?php
declare(strict_types=1);

require_once __DIR__ . '/screen-admin.php';
require_once __DIR__ . '/design-theme.php';

/*
 * M5-07: the page «شكل التطبيق»: the theme, how the parts are drawn, and the few words of the app that may change. design-style.php and
 * design-theme.php hold the rules. Every form saves the draft; what readers have changes only by dsg_approve and dsg_stop.
 */

const DESIGN_ACTIONS = ['dsg_copy', 'dsg_use', 'dsg_archive', 'dsg_restore', 'dsg_colours', 'dsg_theme', 'dsg_style', 'dsg_words', 'dsg_reset', 'dsg_undo', 'dsg_look', 'dsg_approve_preview', 'dsg_approve', 'dsg_stop_preview', 'dsg_stop', 'dsg_redo', 'dsg_compare', 'dsg_view_save', 'dsg_view_delete'];
const WORD_NAMES = ['appName' => ['اسم التطبيق داخل الشاشات', 'Name of the app inside its screens'], 'welcomeTitle' => ['عنوان الترحيب', 'Title of the welcome'], 'welcomeBody' => ['نص الترحيب', 'Text of the welcome'], 'setupTitle' => ['عنوان خطوة المظهر', 'Title of the look step'],
    'splashWelcome' => ['ترحيب تحت شاشة البداية', 'Welcome under the start picture'], 'loading' => ['أثناء التحميل (لقارئ الشاشة)', 'While loading (for screen readers)'], 'emptyText' => ['لا يوجد محتوى', 'Nothing here'], 'problemText' => ['تعذّر التحميل', 'Could not load'], 'retry' => ['زر إعادة المحاولة', 'The retry button']];
/** [label, names of the choices in the order of STYLE_CHOICES] */
const STYLE_NAMES = [
    'depth' => [['بروز الكروت', 'Depth of cards'], [['مسطح', 'Flat'], ['ظل خفيف', 'Soft shadow'], ['بارز', 'Raised']]],
    'dialog' => [['النوافذ', 'Dialogs'], [['بسيطة', 'Plain'], ['بإطار', 'Outlined'], ['بارزة', 'Raised']]],
    'sheet' => [['الأوراق السفلية', 'Bottom sheets'], [['بسيطة', 'Plain'], ['بإطار', 'Outlined'], ['بارزة', 'Raised']]],
    'veil' => [['تعتيم ما خلف النافذة', 'Shade behind a window'], [['عادي', 'Normal'], ['خفيف', 'Light'], ['قوي', 'Strong']]],
    'field' => [['حقول الكتابة', 'Text fields'], [['بإطار', 'Outlined'], ['ممتلئة', 'Filled'], ['بخط سفلي', 'Underlined']]],
    'focus' => [['حد العنصر المحدد', 'Edge of the focused part'], [['رفيع', 'Thin'], ['سميك', 'Thick']]],
    'press' => [['أثر الضغط', 'Mark of a press'], [['عادي', 'Normal'], ['هادئ', 'Soft'], ['واضح', 'Strong']]],
    'loader' => [['علامة التحميل', 'Loading sign'], [['تدور', 'Turning'], ['تنبض', 'Pulsing'], ['ثابتة', 'Still']]],
    'bar' => [['شريط التقدم', 'Progress bar'], [['عادي', 'Normal'], ['رفيع', 'Thin'], ['سميك', 'Thick']]],
    'screens' => [['الانتقال بين الشاشات', 'Moving between screens'], [['حسب الهاتف', 'As the phone does'], ['ظهور تدريجي', 'Fade'], ['صعود خفيف', 'Rise'], ['بدون', 'None']]],
    'pace' => [['سرعة الحركة', 'Pace of motion'], [['عادية', 'Normal'], ['هادئة', 'Calm'], ['سريعة', 'Quick']]],
];
const STYLE_PARTS = [['السطح والنوافذ', 'Surfaces and windows', ['depth', 'dialog', 'sheet', 'veil', 'field']], ['اللمس والحالات', 'Touch and states', ['focus', 'press', 'loader', 'bar']], ['الحركة', 'Motion', ['screens', 'pace']]];
const VEIL_NAMES = ['strong' => ['طبقة قوية', 'Strong layer'], 'medium' => ['طبقة متوسطة', 'Medium layer'], 'soft' => ['طبقة خفيفة', 'Soft layer']];

function designHandles(string $action): bool { return in_array($action, DESIGN_ACTIONS, true); }

function designLink(array $query = []): string
{
    return './?' . http_build_query(['section' => 'app_look'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}

/** @return array{notice?: string, to?: array, at?: string, preview?: array} */
function designAction(PDO $db, array $user, string $action): array
{
    if (!m3Enabled() || !m3Protected()) throw new InvalidArgumentException(m2L('تصميم التطبيق عن بُعد غير مفعّل على هذا الخادم.', 'Remote design is not turned on on this server.'));
    screenTables($db);
    $place = in_array($action, ['dsg_copy', 'dsg_use', 'dsg_archive', 'dsg_restore', 'dsg_colours', 'dsg_theme'], true) ? 'theme' : (['dsg_style' => 'style', 'dsg_words' => 'words'][$action] ?? field('place'));
    if (!isset(DESIGN_NAMES[$place])) throw new InvalidArgumentException(m2L('جزء غير معروف.', 'Unknown part.'));
    $revision = in_array($action, ['dsg_use', 'dsg_theme', 'dsg_style', 'dsg_words', 'dsg_reset', 'dsg_undo'], true) ? integer(field('draft'), 1, 2100000000) : 0;
    $target = field('target');
    $id = 'screen:' . $place;
    $to = ['to' => ['place' => $place]];
    $saved = ['notice' => m2L('حُفظت المسودة. لم يصل شيء للمستخدمين.', 'Draft saved. Nothing reached readers.')] + $to;
    switch ($action) {
        case 'dsg_copy':
            $new = themeCopy($db, $user, field('theme'), field('name_ar'), field('name_en'));
            return ['notice' => m2L('نُسخ الثيم بوضعيه الفاتح والداكن. غيّر ألوانه، ثم اختره للمسودة.', 'The theme was copied, light and dark. Change its colours, then choose it for the draft.'), 'at' => 't-' . $new] + $to;
        case 'dsg_use': themeUse($db, $user, $revision, field('theme')); return $saved;
        case 'dsg_archive': case 'dsg_restore':
            themeArchive($db, $user, field('theme'), $action === 'dsg_archive');
            return ['notice' => $action === 'dsg_archive' ? m2L('أُرشف الثيم. لم يُحذف منه شيء.', 'The theme is archived. Nothing of it was deleted.') : m2L('عاد الثيم.', 'The theme is back.'), 'at' => 't-' . field('theme')] + $to;
        case 'dsg_colours':
            $moved = themeColoursSave($db, $user, field('theme'), field('side'), integer(field('revision'), 1, 2100000000), ['primary' => field('primary'), 'secondary' => field('secondary'), 'surface' => field('surface')]);
            return ['notice' => m2L('حُفظت الألوان.', 'Colours saved.') . ($moved ? ' ' . m2L('غيّرنا درجة لون منها قليلًا ليبقى مقروءًا على الخلفية.', 'One of them was moved a little so that it can be read on the background.') : ''), 'at' => 't-' . field('theme')] + $to;
        case 'dsg_theme': screenEdit($db, $user, $revision, 'theme', static fn (?array $d): array => themePosted($db, $d)); return $saved;
        case 'dsg_style':
            // "As it came" in every field is no style at all, so that older builds are not asked for more than they need.
            screenEdit($db, $user, $revision, 'style', static fn (?array $s): ?array => ($new = stylePosted($db, $s ?? styleStart())) === styleStart() ? null : $new);
            return $saved;
        case 'dsg_words': screenEdit($db, $user, $revision, 'words', static fn (): ?array => wordsPosted()); return $saved;
        case 'dsg_reset': screenEdit($db, $user, $revision, $place, static fn (): ?array => $place === 'theme' ? m3DefaultDraft()['design'] : null); return ['notice' => m2L('رجعت المسودة لشكل التطبيق الأصلي.', 'The draft is the app as it came.')] + $to;
        case 'dsg_redo': case 'dsg_compare': case 'dsg_view_save': case 'dsg_view_delete': return screenCompareAction($db, $user, substr($action, 4), 'dsg', $place, $target);
        case 'dsg_undo': screenUndo($db, $user, $revision, $place); return ['notice' => m2L('رجعت خطوة. المنشور لم يتغير.', 'One step back. What is published did not change.')] + $to;
        case 'dsg_look':
            $_SESSION['dsg_look'] = ['place' => $place, 'target' => $target, 'token' => campaignPreviewToken($db, $user, $id, $target)];
            return ['notice' => m2L('المعاينة جاهزة لمدة 15 دقيقة.', 'The preview is ready for 15 minutes.'), 'to' => ['place' => $place, 'target' => $target], 'at' => 'scr-publish'];
        case 'dsg_approve_preview': return ['preview' => campaignPreview($db, $user, $id, $target, 'publish')];
        case 'dsg_stop_preview': return ['preview' => campaignPreview($db, $user, $id, $target, 'withdraw')];
        case 'dsg_approve':
            campaignConfirm($db, $user, $id, $target, 'publish', field('m4_token'));
            unset($_SESSION['dsg_look']);
            return ['notice' => m2L('اعتُمد الشكل في إصدار موقّع. يصل للأجهزة عند أول مزامنة.', 'Approved in a signed release. Devices get it at their next sync.'), 'to' => ['place' => $place, 'target' => $target]];
        default:
            campaignConfirm($db, $user, $id, $target, 'withdraw', field('m4_token'));
            return ['notice' => m2L('رجع شكل التطبيق الأصلي في إصدار موقّع جديد. يصل لكل جهاز عند أول مزامنة له.', 'The app as it came is back in a new signed release. Each device gets it at its next sync.'), 'to' => ['place' => $place, 'target' => $target]];
    }
}

// ---- What a version holds, in words ---------------------------------------------------------------------------------------------------------

/** @return array<string, string> label → value; a colour stands as itself, "#RRGGBB" */
function designFacts(string $place, ?array $v): array
{
    $none = m2L('كما في التطبيق', 'As the app has it');
    $out = [];
    if ($place === 'words') {
        foreach (WORD_NAMES as $id => $name) foreach (['ar' => 'ع', 'en' => 'EN'] as $lang => $sign) $out[m2L(...$name) . " ({$sign})"] = $v[$id][$lang] ?? $none;
        return $out;
    }
    if ($place === 'style') {
        $v ??= styleStart();
        foreach (STYLE_NAMES as $key => [$name, $names]) $out[m2L(...$name)] = m2L(...$names[array_search($v[$key], STYLE_CHOICES[$key], true)]);
        foreach (['backgrounds' => m2L('خلفية ', 'Background: '), 'pictures' => m2L('رسمة ', 'Picture: ')] as $group => $label) foreach ($v[$group] as $at => $p) $out[$label . m2L(...DESIGN_PLACE_NAMES[$at])] = $p === null ? $none : designPictureName($p['light']) . ' / ' . designPictureName($p['dark']) . (isset($p['veil']) ? ' — ' . m2L(...VEIL_NAMES[$p['veil']]) : '');
        return $out;
    }
    $design = $v['design'] ?? null;
    if ($design === null) return [];
    $out[m2L('الثيم', 'Theme')] = m2L($design['name']['ar'], $design['name']['en']);
    foreach (THEME_SIDES as $side => $sideName) foreach (THEME_MAIN + ['onSurface' => ['النص', 'Text'], 'heroStart' => ['الكارت الليلي', 'Night card']] as $role => $name) $out[m2L(...$name) . ' — ' . m2L(...$sideName)] = $design['mergedProfiles']['regular-' . $side][$role];
    $at = static function (array $path) use ($design): mixed { $x = $design['tokens']; foreach ($path as $k) $x = $x[$k]; return $x; };
    foreach (THEME_NUMBERS as [$path, , , $ar, $en]) $out[m2L($ar, $en)] = (string) $at($path);
    foreach (THEME_PICKS as [$path, $names, $ar, $en]) $out[m2L($ar, $en)] = isset($names[$at($path)]) ? m2L(...$names[$at($path)]) : (string) $at($path);
    foreach (THEME_ARTWORK as $slot => $name) $out[m2L(...$name)] = $design['artwork'][$slot] === m3DefaultArtwork()[$slot] ? $none : designPictureName($design['artwork'][$slot]);
    $out[m2L('مدة شاشة البداية', 'Length of the start screen')] = $design['splash']['durationMs'] / 1000 . ' ' . m2L('ث', 's');
    $out[m2L('اختفاء شاشة البداية', 'How the start screen leaves')] = $design['splash']['transition'] === 'fade' ? m2L('تدريجي', 'Fade') : m2L('فوري', 'At once');
    // Every other colour is counted, so that a change made in the full editor is not silent here.
    $rest = [];
    foreach ($design['mergedProfiles'] as $profile => $colours) $rest[$profile] = array_diff_key($colours, str_starts_with($profile, 'regular-') ? THEME_MAIN + ['onSurface' => 1, 'heroStart' => 1] : []);
    $out[m2L('باقي الألوان (بصمة)', 'All other colours (mark)')] = substr(hash('sha256', m3CanonicalJson($rest)), 0, 8);
    return $out;
}

function designPictureName(array $ref): string { return $ref['kind'] === 'bundled' ? basename($ref['asset']) : m2L('صورة ', 'picture ') . substr($ref['sha256'], 0, 8); }

/** The facts of one side of a comparison: only those that differ from [$other], and how many are the same. */
function designFactsView(string $place, ?array $value, ?array $other): void
{
    $mine = designFacts($place, $value);
    $its = designFacts($place, $other);
    if ($mine === []) { ?><p><?= e(m2L('شكل التطبيق الأصلي', 'The app as it came')) ?></p><?php return; }
    $differ = $its === [] ? $mine : array_filter($mine, static fn (string $v, string $k): bool => $v !== ($its[$k] ?? null), ARRAY_FILTER_USE_BOTH);
    ?><dl class="dsg-facts"><?php foreach ($differ as $label => $v): ?><div><dt><?= e($label) ?></dt><dd><?php if (preg_match('/^#[0-9A-F]{6}$/i', $v) === 1): designSwatch([$v]); ?> <code dir="ltr"><?= e($v) ?></code><?php else: ?><bdi><?= e($v) ?></bdi><?php endif; ?></dd></div><?php endforeach; ?></dl><?php
    if (count($mine) > count($differ)) { ?><p class="muted"><?= e(m2L('لا فرق في الباقي: ', 'The rest is the same: ') . (count($mine) - count($differ))) ?></p><?php }
}

/** Colours side by side. Drawn as a picture: the page allows no style of its own. */
function designSwatch(array $colours): void
{
    $n = count($colours);
    ?><svg class="dsg-swatch" viewBox="0 0 <?= $n * 24 ?> 24" width="<?= $n * 24 ?>" height="24" aria-hidden="true"><?php foreach (array_values($colours) as $i => $c): ?><rect x="<?= $i * 24 ?>" width="24" height="24" fill="<?= e(substr($c, 0, 7)) ?>"/><?php endforeach; ?></svg><?php
}

/** A small drawing of one side: a page, a card, a button and the night card, with the real colours and corners. */
function designSample(array $c, array $radii, string $label): void
{
    $round = static fn (int $r): float => min($r, 28) / 2;
    ?><svg class="dsg-sample" viewBox="0 0 160 200" role="img" aria-label="<?= e($label) ?>"><rect width="160" height="200" rx="10" fill="<?= e($c['surface']) ?>"/><rect x="12" y="14" width="136" height="48" rx="<?= $round($radii['card']) ?>" fill="<?= e($c['heroStart']) ?>"/><rect x="24" y="28" width="70" height="7" rx="3" fill="<?= e($c['heroInk']) ?>"/><rect x="24" y="42" width="44" height="5" rx="2" fill="<?= e($c['heroInk']) ?>" opacity=".7"/>
      <rect x="12" y="74" width="136" height="60" rx="<?= $round($radii['card']) ?>" fill="<?= e($c['surfaceContainerLow']) ?>" stroke="<?= e(substr($c['outlineVariant'], 0, 7)) ?>"/><rect x="24" y="88" width="84" height="7" rx="3" fill="<?= e($c['onSurface']) ?>"/><rect x="24" y="102" width="104" height="5" rx="2" fill="<?= e($c['onSurfaceVariant']) ?>"/><rect x="24" y="114" width="56" height="5" rx="2" fill="<?= e($c['secondary']) ?>"/>
      <rect x="12" y="148" width="136" height="34" rx="<?= $round($radii['button']) ?>" fill="<?= e($c['primary']) ?>"/><rect x="54" y="162" width="52" height="7" rx="3" fill="<?= e($c['onPrimary']) ?>"/></svg><?php
}

// ---- The page -------------------------------------------------------------------------------------------------------------------------------

function designSelect(string $name, string $label, array $options, string $now, string $extra = ''): void
{
    ?><label><?= e($label) ?> <select name="<?= e($name) ?>"><?php if (!isset($options[$now])): ?><option value=""><?= e($extra) ?></option><?php endif; foreach ($options as $id => $n): ?><option value="<?= e((string) $id) ?>" <?= (string) $id === $now ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label><?php
}

function designThemeView(PDO $db, array $design, int $revision): void
{
    $here = designLink(['place' => 'theme']);
    $chosen = $design['enabled'] ? (string) $design['pairId'] : '';
    ?>
    <section class="panel" id="dsg-themes" aria-label="<?= e(m2L('الثيمات', 'Themes')) ?>"><h2><?= e(m2L('الثيمات', 'Themes')) ?></h2>
      <p class="muted"><?= e(m2L('كل ثيم وضعان: فاتح وداكن. اختياره يغيّر المسودة فقط.', 'A theme has a light and a dark side. Choosing one changes the draft only.')) ?></p>
      <ul class="dsg-themes"><?php foreach (themeList($db) as $t): $readers = themeReaders($db, $t['id']); $whole = $t['light'] !== null && $t['dark'] !== null; ?>
        <li id="t-<?= e($t['id']) ?>" class="dsg-theme<?= $chosen === $t['id'] ? ' is-chosen' : '' ?>">
          <h3><bdi><?= e(m2L(...array_values($t['name']))) ?></bdi></h3>
          <p><?php if ($chosen === $t['id']): ?><span class="badge"><?= e(m2L('في المسودة', 'In the draft')) ?></span> <?php endif; if ($readers !== []): ?><span class="badge"><?= e(m2L('عند المستخدمين', 'Readers have it')) ?></span> <?php endif; if ($t['status'] === 'archived'): ?><span class="badge warn"><?= e(m2L('مؤرشف', 'Archived')) ?></span><?php endif; ?></p>
          <?php if ($whole): ?><div class="dsg-pair"><?php foreach (THEME_SIDES as $side => $n) designSample($t[$side]['colours'], $design['tokens']['radii'], m2L(...array_values($t['name'])) . ' — ' . m2L(...$n)); ?></div><?php else: ?><p class="alert warn"><?= e(m2L('جزء من هذا الثيم غير موجود.', 'A side of this theme is missing.')) ?></p><?php endif; ?>
          <div class="pub-buttons"><?php if ($t['status'] !== 'archived' && $whole && $chosen !== $t['id']): ?><form method="post" action="<?= e($here) ?>"><?php controls('dsg_use'); ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="theme" value="<?= e($t['id']) ?>"><button class="quiet"><?= e(m2L('اختره للمسودة', 'Choose for the draft')) ?></button></form><?php endif;
            if ($t['id'] !== '' && $chosen !== $t['id']): ?><form method="post" action="<?= e($here) ?>"><?php controls($t['status'] === 'archived' ? 'dsg_restore' : 'dsg_archive'); ?><input type="hidden" name="theme" value="<?= e($t['id']) ?>"><button class="quiet"><?= e($t['status'] === 'archived' ? m2L('استعده', 'Restore') : m2L('أرشفه', 'Archive')) ?></button></form><?php endif; ?></div>
          <?php if ($whole && $t['status'] !== 'archived'): ?>
          <details><summary><?= e(m2L('انسخه لثيم جديد', 'Copy to a new theme')) ?></summary><form method="post" class="pub-form" action="<?= e($here) ?>"><?php controls('dsg_copy'); ?><input type="hidden" name="theme" value="<?= e($t['id']) ?>">
            <label><?= e(m2L('الاسم بالعربية', 'Name in Arabic')) ?> <input name="name_ar" lang="ar" dir="rtl" maxlength="40" required></label><label><?= e(m2L('الاسم بالإنجليزية', 'Name in English')) ?> <input name="name_en" lang="en" dir="ltr" maxlength="40" required></label><button class="quiet"><?= e(m2L('انسخ', 'Copy')) ?></button></form></details>
          <?php if ($t['own']): ?><details><summary><?= e(m2L('ألوانه', 'Its colours')) ?></summary><?php foreach (THEME_SIDES as $side => $n): $s = $t[$side]; ?>
            <form method="post" class="pub-form dsg-colours" action="<?= e($here) ?>"><?php controls('dsg_colours'); ?><input type="hidden" name="theme" value="<?= e($t['id']) ?>"><input type="hidden" name="side" value="<?= $side ?>"><input type="hidden" name="revision" value="<?= $s['revision'] ?>"><strong><?= e(m2L(...$n)) ?></strong>
              <?php foreach (THEME_MAIN as $role => $name): ?><label><?= e(m2L(...$name)) ?> <input type="color" name="<?= $role ?>" value="<?= e(strtolower($s['colours'][$role])) ?>"></label><?php endforeach; ?><button class="quiet"><?= e(m2L('احفظ الألوان', 'Save the colours')) ?></button>
              <p class="muted"><?= e(m2L('باقي الألوان تُحسب منها لتبقى مقروءة.', 'The other colours follow from these, so that all stays readable.')) ?> <a href="./?<?= e(http_build_query(['section' => 'design_studio', 'theme' => $s['id']])) ?>"><?= e(m2L('عدّل كل لون وحده', 'Change each colour by itself')) ?></a></p></form><?php endforeach; ?></details><?php endif; endif; ?>
        </li><?php endforeach; ?></ul></section>
    <?php
    $at = static function (array $path) use ($design): mixed { $x = $design['tokens']; foreach ($path as $k) $x = $x[$k]; return $x; };
    $choices = campaignPictureChoices($db, themePictures($design), m2L('في الثيم', 'In the theme'));
    $pick = static function (string $name) use ($at): void { [$path, $options, $ar, $en] = THEME_PICKS[$name]; designSelect($name, m2L($ar, $en), $options, (string) $at($path), m2L('كما هو الآن', 'As it is now')); };
    $number = static function (string $name) use ($at): void { [$path, $least, $most, $ar, $en] = THEME_NUMBERS[$name]; ?><label><?= e(m2L($ar, $en)) ?> <input type="number" name="<?= $name ?>" min="<?= $least ?>" max="<?= $most ?>" value="<?= (int) $at($path) ?>" required> <small><?= e(m2L("من {$least} إلى {$most}", "{$least} to {$most}")) ?></small></label><?php };
    ?>
    <section class="panel" id="dsg-form" aria-label="<?= e(m2L('المقاسات والشعار', 'Sizes and logo')) ?>"><h2><?= e(m2L('المقاسات والشعار', 'Sizes and logo')) ?></h2>
      <form method="post" action="<?= e($here) ?>"><?php controls('dsg_theme'); ?><input type="hidden" name="draft" value="<?= $revision ?>">
        <fieldset class="pub-form"><legend><?= e(m2L('الخط والمسافات', 'Type and spacing')) ?></legend><?php $number('text'); $number('titles'); $pick('ui'); $pick('heading'); $number('space'); $pick('density'); $number('icon'); ?></fieldset>
        <fieldset class="pub-form"><legend><?= e(m2L('الكروت والأزرار والحواف', 'Cards, buttons and corners')) ?></legend><?php $pick('cards'); $pick('buttons'); foreach (['card', 'button', 'input', 'sheet', 'dialog'] as $n) $number($n); ?></fieldset>
        <fieldset class="pub-form"><legend><?= e(m2L('الشعار وشاشة البداية', 'Logo and start screen')) ?></legend><?php foreach (THEME_ARTWORK as $slot => $name): $ref = $design['artwork'][$slot]; ?><label><?= e(m2L(...$name)) ?> <?php campaignPictureSelect("art[{$slot}]", $ref === m3DefaultArtwork()[$slot] ? null : $ref, $choices, m2L('رسمة التطبيق', 'The app’s own')); ?></label><?php endforeach; ?>
          <label><?= e(m2L('أطول مدة لشاشة البداية (مللي ثانية)', 'Longest start screen (milliseconds)')) ?> <input type="number" name="splash_ms" min="0" max="1800" step="50" value="<?= (int) $design['splash']['durationMs'] ?>" required> <small><?= e(m2L('حتى 1800، ويمكن تخطيها دائمًا', 'Up to 1800, and it can always be skipped')) ?></small></label>
          <?php designSelect('splash_move', m2L('اختفاؤها', 'How it leaves'), ['fade' => ['تدريجي', 'Fade'], 'none' => ['فوري', 'At once']], $design['splash']['transition']); ?>
          <p class="muted"><?= e(m2L('الآية والإهداء واسم التطبيق وأيقونته على الهاتف لا تتغير من هنا.', 'The verse, the dedication, and the name and icon on the phone do not change here.')) ?></p></fieldset>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php
}

function designStyleView(PDO $db, ?array $style, int $revision): void
{
    $style ??= styleStart();
    $choices = campaignPictureChoices($db, stylePictures($style), m2L('في شكل المكونات', 'In the parts'));
    ?>
    <section class="panel" id="dsg-form" aria-label="<?= e(m2L('شكل المكونات والحركة', 'Parts and motion')) ?>"><h2><?= e(m2L('شكل المكونات والحركة', 'Parts and motion')) ?></h2>
      <p class="muted"><?= e(m2L('أول اختيار في كل قائمة هو شكل التطبيق الأصلي. من يطلب «تقليل الحركة» من هاتفه لا تصله أي حركة.', 'The first choice of every list is the app as it came. Whoever asks their phone to reduce motion gets none.')) ?></p>
      <form method="post" action="<?= e(designLink(['place' => 'style'])) ?>"><?php controls('dsg_style'); ?><input type="hidden" name="draft" value="<?= $revision ?>">
        <?php foreach (STYLE_PARTS as [$ar, $en, $keys]): ?><fieldset class="pub-form"><legend><?= e(m2L($ar, $en)) ?></legend><?php foreach ($keys as $key) designSelect($key, m2L(...STYLE_NAMES[$key][0]), array_combine(STYLE_CHOICES[$key], STYLE_NAMES[$key][1]), $style[$key]); ?></fieldset><?php endforeach;
        foreach (['backgrounds' => [m2L('خلفيات الشاشات', 'Backgrounds of screens'), m2L('طبقة من لون الخلفية تغطي الصورة وتزيد وحدها لو النص لن يُقرأ.', 'A layer of the background colour covers the picture, and grows by itself when a text could not be read.')], 'pictures' => [m2L('رسومات الحالات', 'Pictures of states'), m2L('الصورة للزينة؛ النص يبقى ظاهرًا معها.', 'The picture is for decoration; the text stays with it.')]] as $group => [$title, $hint]): ?>
        <fieldset class="dsg-places"><legend><?= e($title) ?></legend><p class="muted"><?= e($hint) ?></p><?php foreach ($style[$group] as $at => $p): ?><div class="pub-form" role="group" aria-label="<?= e(m2L(...DESIGN_PLACE_NAMES[$at])) ?>"><strong><?= e(m2L(...DESIGN_PLACE_NAMES[$at])) ?></strong>
          <?php foreach (THEME_SIDES as $side => $n): ?><label><?= e(m2L(...$n)) ?> <?php campaignPictureSelect("{$group}[{$at}][{$side}]", $p[$side] ?? null, $choices, m2L('بدون صورة', 'No picture')); ?></label><?php endforeach;
          if ($group === 'backgrounds') designSelect("backgrounds[{$at}][veil]", m2L('الطبقة فوقها', 'The layer over it'), VEIL_NAMES, $p['veil'] ?? 'strong'); ?></div><?php endforeach; ?></fieldset><?php endforeach; ?>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php
}

function designWordsView(?array $words, int $revision): void
{
    ?>
    <section class="panel" id="dsg-form" aria-label="<?= e(m2L('النصوص والبداية', 'Words and start')) ?>"><h2><?= e(m2L('النصوص والبداية', 'Words and start')) ?></h2>
      <p class="muted"><?= e(m2L('اترك الحقلين فارغين ليبقى نص التطبيق. أنت المسؤول عن النص باللغتين.', 'Leave both fields empty to keep the words of the app. You answer for the text in both languages.')) ?></p>
      <form method="post" action="<?= e(designLink(['place' => 'words'])) ?>"><?php controls('dsg_words'); ?><input type="hidden" name="draft" value="<?= $revision ?>">
        <?php foreach (WORD_PLACES as $id => $max): ?><fieldset class="pub-form"><legend><?= e(m2L(...WORD_NAMES[$id])) ?></legend><?php foreach (['ar' => ['rtl', 'بالعربية', 'in Arabic'], 'en' => ['ltr', 'بالإنجليزية', 'in English']] as $lang => [$dir, $ar, $en]): $now = $words[$id][$lang] ?? ''; $own = WORD_DEFAULTS[$id][$lang] ?? ''; $name = "word[{$id}][{$lang}]"; ?>
          <label><?= e(m2L($ar, $en)) ?> <?php if ($max > 100): ?><textarea name="<?= e($name) ?>" rows="3" lang="<?= $lang ?>" dir="<?= $dir ?>" maxlength="<?= $max ?>" placeholder="<?= e($own) ?>"><?= e($now) ?></textarea><?php else: ?><input name="<?= e($name) ?>" lang="<?= $lang ?>" dir="<?= $dir ?>" maxlength="<?= $max ?>" placeholder="<?= e($own) ?>" value="<?= e($now) ?>"><?php endif; ?></label><?php endforeach; ?></fieldset><?php endforeach; ?>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form>
      <details><summary><?= e(m2L('ما لا يتغير من هنا', 'What does not change here')) ?></summary><p><?= e(m2L('الموافقات والتحذيرات، ترتيب أذونات الهاتف، ملاحظة الخصوصية، الآيات والأحاديث، علامة Google، الإهداء، واسم التطبيق وأيقونته على الهاتف.', 'Consents and warnings, the order of phone permissions, the privacy note, verses and hadith, the Google mark, the dedication, and the name and icon of the app on the phone.')) ?></p></details></section>
    <?php
}

function designAdminView(PDO $db, array $user, ?array $result = null): void
{
    if (!m3Enabled() || !m3Protected()) { ?><section class="panel"><p><?= e(m2L('تصميم التطبيق عن بُعد غير مفعّل على هذا الخادم بعد. شكل التطبيق كما هو.', 'Remote design is not turned on on this server yet. The app looks as it came.')) ?></p></section><?php return; }
    m3Prepare($db);
    screenTables($db);
    $get = static fn (string $name): string => is_string($_GET[$name] ?? null) ? substr($_GET[$name], 0, 80) : '';
    $asked = isset($result['preview']) ? substr($result['preview']['id'], 7) : $get('place');
    $place = isset(DESIGN_NAMES[$asked]) ? $asked : 'theme';
    $target = $result['preview']['target'] ?? (in_array($get('target'), CAMPAIGN_TARGETS, true) ? $get('target') : CAMPAIGN_TARGETS[0]);
    if (isset($result['preview'])) screenConfirmView($result['preview']);
    $draft = m3Draft($db);
    $now = screenDraft($draft['body'], $place);
    ?><nav class="scr-places" aria-label="<?= e(m2L('أجزاء الشكل', 'Parts of the look')) ?>"><?php foreach (DESIGN_NAMES as $p => $name): ?><a class="button quiet" href="<?= e(designLink(['place' => $p])) ?>" <?= $p === $place ? 'aria-current="page"' : '' ?>><?= e(m2L(...array_values($name))) ?></a><?php endforeach; ?></nav><?php
    $original = $place === 'theme' ? $now === m3DefaultDraft()['design'] : $now === null;
    if (screenUndoLeft($db, $place) > 0 || !$original) { ?><div class="pub-buttons dsg-back"><?php foreach ([['dsg_undo', screenUndoLeft($db, $place) > 0, m2L('تراجع خطوة', 'Undo one step')], ['dsg_reset', !$original, m2L('المسودة للشكل الأصلي', 'Draft back to the original')]] as [$do, $on, $label]) if ($on) { ?><form method="post" action="<?= e(designLink(['place' => $place])) ?>"><?php controls($do); ?><input type="hidden" name="draft" value="<?= $draft['revision'] ?>"><input type="hidden" name="place" value="<?= e($place) ?>"><button class="quiet"><?= e($label) ?></button></form><?php } ?></div><?php }
    screenRedoButton($db, $place, $now, 'dsg', designLink(['place' => $place]), $draft['revision']);
    if ($place === 'theme') designThemeView($db, $now, $draft['revision']);
    elseif ($place === 'style') designStyleView($db, $now, $draft['revision']);
    else designWordsView($now, $draft['revision']);
    try { $ready = $original && $place === 'theme' ? null : screenReady($db, $draft['body'], $place); } catch (InvalidArgumentException $e) { ?><p class="alert warn" role="alert"><?= e($e->getMessage()) ?></p><?php return; }
    screenPublishView($db, $place, $ready, $target, $user);
}
