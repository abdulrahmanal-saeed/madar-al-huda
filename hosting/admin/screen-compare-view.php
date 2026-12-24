<?php
declare(strict_types=1);

require_once __DIR__ . '/screen-compare.php';

/* M7-05: the tree of a screen, the differences in words and paths, and the comparison. Everything here works without scripts; screens.js adds quicker ways. */

const SCREEN_DIFF_NAMES = ['added' => ['أُضيف', 'Added'], 'removed' => ['خرج', 'Taken out'], 'moved' => ['انتقل', 'Moved'], 'changed' => ['تغيّر', 'Changed']];

/** The way to one part of the page in the private preview: the app opens that screen and frames that block. */
function screenFocusUrl(callable $url, string $place, string $block): string
{
    return $url(array_filter(['m3_open' => screenOf($place) === 'home' ? '' : screenOf($place), 'm3_focus' => $block]));
}

/** The blocks that match [$find], with the sections around them. */
function screenFound(array $blocks, string $find): array
{
    if ($find === '') return $blocks;
    $flat = static fn (string $s): string => mb_strtolower((string) preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه'])));
    $out = [];
    foreach ($blocks as $b) {
        $words = implode(' ', [$b['title']['ar'], $b['title']['en'], $b['body']['ar'], $b['body']['en'], ...SCREEN_TYPE_NAMES[$b['type']], $b['id'], (string) $b['target']]);
        $in = screenFound($b['items'], $find);
        if (str_contains($flat($words), $flat($find))) $out[] = $b;
        elseif ($in !== []) $out[] = ['items' => $in] + $b;
    }
    return $out;
}

function screenTreeView(array $blocks, string $place, string $open, string $find, ?callable $url): void
{
    $shown = screenFound($blocks, $find);
    $all = count(screenEach($blocks));
    $list = static function (array $blocks) use (&$list, $place, $open, $url): void {
        ?><ul><?php foreach ($blocks as $b): $name = screenBlockName($b); $row = static function () use ($b, $name, $place, $open, $url): void { ?>
          <span class="scr-leaf"><a href="<?= e(screenLink(['place' => $place, 'block' => $b['id']])) ?>#b-<?= e($b['id']) ?>" <?= $open === $b['id'] ? 'aria-current="true"' : '' ?>><?= e($name) ?></a>
            <?php if (!$b['visible']): ?><span class="badge warn"><?= e(m2L('مخفي', 'Hidden')) ?></span><?php endif; if ($b['when'] !== null): ?><span class="badge"><?= e(screenWhenWords($b['when'])) ?></span><?php endif; ?>
            <?php if ($url !== null && $b['visible']): ?><a class="scr-goto" target="scr-preview" href="<?= e(screenFocusUrl($url, $place, $b['id'])) ?>" aria-label="<?= e(m2L('اعرضه في المعاينة: ', 'Show it in the preview: ') . $name) ?>" title="<?= e(m2L('اعرضه في المعاينة', 'Show it in the preview')) ?>">◎</a><?php endif; ?></span><?php }; ?>
        <li data-find="<?= e(implode(' ', [$b['title']['ar'], $b['title']['en'], ...SCREEN_TYPE_NAMES[$b['type']], $b['id'], (string) $b['target']])) ?>"><?php if ($b['items'] === []) $row(); else { ?><details open><summary><?php $row(); ?></summary><?php $list($b['items']); ?></details><?php } ?></li><?php endforeach; ?></ul><?php
    };
    ?>
    <section class="panel scr-tree" id="scr-tree" aria-label="<?= e(m2L('شجرة العناصر', 'Tree of parts')) ?>"><details open><summary><h2><?= e(m2L('شجرة العناصر', 'Tree of parts')) ?> <small>(<?= $all ?>)</small></h2></summary>
      <form method="get" action="./" class="scr-find" role="search"><input type="hidden" name="section" value="screens"><input type="hidden" name="place" value="<?= e($place) ?>"><label><?= e(m2L('ابحث في العناصر', 'Search the parts')) ?> <input type="search" name="find" maxlength="60" value="<?= e($find) ?>"></label> <button class="quiet"><?= e(m2L('ابحث', 'Search')) ?></button></form>
      <?php if ($shown === []): ?><p><?= e(m2L('لا يوجد عنصر بهذا الاسم.', 'No part has that name.')) ?></p><?php else: $list($shown); endif; ?>
      <p class="muted"><?= e($url === null ? m2L('جهّز المعاينة الخاصة بالأسفل، وتظهر علامة ◎ التي تفتح المعاينة عند العنصر.', 'Prepare the private preview below, and the sign ◎ opens it at a part.') : m2L('الاسم يفتح التعديل. وعلامة ◎ تفتح المعاينة عند العنصر.', 'The name opens its form. The sign ◎ opens the preview at that part.')) ?></p></details></section>
    <?php
}

/** @param list<array> $diff */
function screenDiffView(array $diff): void
{
    if ($diff === []) { ?><p><?= e(m2L('لا فرق.', 'No difference.')) ?></p><?php return; }
    ?><ul class="scr-diff"><?php foreach (array_slice($diff, 0, 60) as $d): ?><li class="scr-d-<?= e($d['kind']) ?>"><span class="badge"><?= e(m2L(...SCREEN_DIFF_NAMES[$d['kind']])) ?></span> <span><?= e((string) preg_replace('/^[^:]+: /u', '', screenDiffLine($d))) ?></span> <code dir="ltr"><?= e($d['path']) ?></code></li><?php endforeach; ?></ul><?php
    if (count($diff) > 60) { ?><p class="muted"><?= e(m2L('و' . (count($diff) - 60) . ' فرقًا آخر.', 'And ' . (count($diff) - 60) . ' more.')) ?></p><?php }
}

/** What each version of the app does with this release. */
function screenReadersView(array $payload, string $target): void
{
    ?><ul class="scr-readers"><?php foreach (SCREEN_READERS as $id => $r): $sees = screenReaderSees($payload, (string) $id); ?><li><strong><?= e(m2L(...$r['name'])) ?></strong>
      <?php if ($sees['refused'] !== []): ?><span class="badge warn"><?= e(m2L('ترفضه كله', 'Refuses all of it')) ?></span> <?= e(m2L('وتبقى على ما عندها، بسبب شاشات لا تعرفها:', 'and keeps what it has, because of screens it does not know:')) ?>
        <?php foreach ($sees['refused'] as $f): ?><span class="scr-path"><code dir="ltr"><?= e($f['path']) ?></code> → <code dir="ltr"><?= e($f['route']) ?></code> <?= e(m2L("(من نسخة {$f['since']}. البديل: شاشة أقدم)", "(from version {$f['since']}. Instead: an older screen)")) ?></span><?php endforeach;
      elseif ($sees['ignored'] !== []): ?><span class="badge"><?= e(m2L('تتجاهل الجديد', 'Ignores the new part')) ?></span> <?= e(m2L('وتعرض الشكل القديم. لا يصلها:', 'and shows the old arrangement. It does not get:')) ?>
        <?php foreach ($sees['ignored'] as $path): ?><code dir="ltr"><?= e($path) ?></code> <?php endforeach;
      else: ?><span class="badge"><?= e(m2L('تقرأ كل شيء', 'Reads everything')) ?></span><?php endif; ?></li><?php endforeach; ?></ul>
    <?php if (!str_starts_with($target, 'play/')): ?><p class="muted"><?= e(m2L('هذه الوجهة تصلها أحدث نسخة دائمًا. القائمة لنسخ Google Play.', 'This destination always has the newest version. The list is about versions from Google Play.')) ?></p><?php endif;
}

function screenAsksWords(array $asks): string
{
    $out = [m2L(...SCREEN_READERS[$asks['reader']]['name']), m2L(...SCREEN_SIZES[$asks['size']]) . ' ' . $asks['size']];
    foreach (SCREEN_VIEW_ASKS as $k => $names) if ($asks[$k] !== (string) array_key_first($names) || $k === 'lang' || $k === 'mode') $out[] = ($k === 'pictures' ? m2L('الصور ', 'pictures ') : ($k === 'text' ? m2L('خط ', 'text ') : '')) . m2L(...$names[$asks[$k]]);
    return implode(m2L('، ', ', '), $out);
}

/** The questions of a pane as the app's private preview reads them. */
function screenPaneUrl(string $token, array $view, string $place): string
{
    $season = static fn (string $id): string => campaignNext(array_column(campaignBuiltInSeasons(), 'window', 'id')[$id], campaignToday())['from'];
    return m3PreviewWebUrl($token, array_filter(['m3_lang' => $view['lang'], 'm3_mode' => $view['mode'], 'm3_text' => $view['text'], 'm3_day' => $view['day'] === '' ? '' : $season($view['day']), 'm3_pictures' => $view['pictures'] === 'off' ? 'off' : '',
        'm3_open' => isset(SCREENS_BY_NAME[screenOf($place)]) && screenOf($place) !== 'home' ? screenOf($place) : '']));
}

function screenCompareView(PDO $db, array $user, array $kit, string $place, string $target): void
{
    screenCompareTables($db);
    $actor = m3Actor($user);
    try { $plan = campaignPlan($db, 'screen:' . $place, $target, 'publish'); } catch (InvalidArgumentException $e) { ?><section class="panel"><p class="alert warn" role="alert"><?= e($e->getMessage()) ?></p></section><?php return; }
    $of = m4PreviewFingerprint($plan['domain'], $plan['subject'], 'publish', $plan['parts']);
    $held = $_SESSION[$kit['do'] . '_cmp'] ?? null;
    $held = is_array($held) && $held['place'] === $place && $held['target'] === $target ? $held['set'] : null;
    $view = screenViewClean(is_array($_GET['v'] ?? null) ? $_GET['v'] : ($held['view'] ?? []));
    $saved = screenViews($db, $actor);
    $here = $kit['link'](['place' => $place, 'target' => $target]);
    $hidden = static function () use ($place, $target): void { ?><input type="hidden" name="place" value="<?= e($place) ?>"><input type="hidden" name="target" value="<?= e($target) ?>"><?php };
    $pick = static function (string $name, string $label, array $options, string $now): void { ?><label><?= e($label) ?> <select name="<?= e($name) ?>"><?php foreach ($options as $id => $n): ?><option value="<?= e((string) $id) ?>" <?= (string) $id === $now ? 'selected' : '' ?>><?= e(m2L(...($n['name'] ?? $n))) ?></option><?php endforeach; ?></select></label><?php };
    $flat = static function (array $view): array { $out = []; foreach ($view as $k => $v) foreach ((array) $v as $i => $x) $out[is_array($v) ? "v[$k][$i]" : "v[$k]"] = (string) $x; return $out; };
    ?>
    <section class="panel" id="scr-compare" aria-label="<?= e(m2L('الفرق والمقارنة', 'Differences and comparison')) ?>"><h2><?= e(m2L('الفرق والمقارنة', 'Differences and comparison')) ?></h2>
      <h3><?= e(m2L('ما يتغير عند المستخدمين', 'What changes for readers')) ?></h3><?php screenDiffView(screenDiff($place, screenBase($plan['live'], $place), $plan['after'])); ?>
      <h3><?= e(m2L('ما تفعله كل نسخة من التطبيق', 'What each version of the app does')) ?></h3><?php screenReadersView($plan['payload'], $target); ?>
      <h3><?= e(m2L('الحالي بجانب الجديد', 'Now beside new')) ?></h3>
      <?php if ($saved !== []): ?><ul class="ops-saved" aria-label="<?= e(m2L('طرق العرض المحفوظة', 'Your saved views')) ?>"><?php foreach ($saved as $name => $v): ?><li><a href="<?= e($kit['link'](['place' => $place, 'target' => $target, 'v' => $v])) ?>#scr-compare" <?= $v === $view ? 'aria-current="true"' : '' ?>><?= e((string) $name) ?></a>
        <form method="post" action="<?= e($here) ?>"><?php controls($kit['do'] . '_view_delete'); $hidden(); ?><input type="hidden" name="name" value="<?= e((string) $name) ?>"><button class="quiet" aria-label="<?= e(m2L('احذف طريقة العرض ', 'Delete the view ') . $name) ?>">×</button></form></li><?php endforeach; ?></ul><?php endif; ?>
      <form method="post" class="ops-filter" action="<?= e($here) ?>"><?php controls($kit['do'] . '_compare'); $hidden();
        $pick('v[readers][0]', m2L('النسخة الأولى', 'First version'), SCREEN_READERS, $view['readers'][0]); $pick('v[readers][1]', m2L('النسخة الثانية', 'Second version'), SCREEN_READERS, $view['readers'][1]);
        $pick('v[sizes][0]', m2L('المقاس الأول', 'First size'), SCREEN_SIZES, $view['sizes'][0]); $pick('v[sizes][1]', m2L('المقاس الثاني', 'Second size'), SCREEN_SIZES, $view['sizes'][1]);
        foreach (['lang' => ['اللغة', 'Language'], 'mode' => ['الوضع', 'Side'], 'text' => ['حجم الخط', 'Text size'], 'day' => ['اليوم', 'Day'], 'pictures' => ['الصور', 'Pictures']] as $k => $label) $pick("v[$k]", m2L(...$label), SCREEN_VIEW_ASKS[$k], $view[$k]); ?>
        <button class="primary"><?= e(m2L('جهّز المقارنة', 'Prepare the comparison')) ?></button></form>
      <details><summary><?= e(m2L('احفظ طريقة العرض', 'Save this view')) ?></summary><form method="post" class="ops-inline" action="<?= e($here) ?>"><?php controls($kit['do'] . '_view_save'); $hidden(); foreach ($flat($view) as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?><label><?= e(m2L('الاسم', 'Name')) ?> <input name="name" required maxlength="40"></label><button class="quiet"><?= e(m2L('احفظ', 'Save')) ?></button></form></details>
      <?php if ($held !== null && ($held['of'] !== $of || $held['at'] + M3_PREVIEW_TTL <= time())): ?><p class="alert warn" role="alert"><?= e($held['of'] !== $of ? m2L('تغيّرت المسودة أو ما عند المستخدمين بعد هذه المقارنة. جهّزها من جديد.', 'The draft or what readers have changed after this comparison. Prepare it again.') : m2L('انتهت مدة المقارنة. جهّزها من جديد.', 'The comparison has run out. Prepare it again.')) ?></p>
      <?php elseif ($held !== null):
        $cases = screenCases($held['view']);
        $case = is_string($_GET['case'] ?? null) && isset($cases[(int) $_GET['case']]) ? (int) $_GET['case'] : 0;
        $now = $cases[$case];
        $refused = screenReaderSees($plan['payload'], $now['reader'])['refused'] !== []; ?>
        <nav class="scr-places" aria-label="<?= e(m2L('الحالات', 'Cases')) ?>"><?php foreach ($cases as $i => $c): ?><a class="button quiet" href="<?= e($kit['link'](['place' => $place, 'target' => $target, 'case' => (string) $i])) ?>#scr-compare" <?= $i === $case ? 'aria-current="page"' : '' ?>><?= e(m2L(...SCREEN_READERS[$c['reader']]['name']) . ' · ' . m2L(...SCREEN_SIZES[$c['size']])) ?></a><?php endforeach; ?></nav>
        <p class="muted"><?= e(m2L('محاكاة بالعارض الحالي للتطبيق على الويب. النسخة الأقدم تُعرض بما يصلها فقط، وليست النسخة القديمة نفسها.', 'A simulation in the app’s present web reader. An older version is shown with only what it gets; it is not that old version itself.')) ?><?= $refused ? ' ' . e(m2L('هذه النسخة ترفض الإصدار، فالجديد عندها هو الحالي.', 'This version refuses the release, so its new side is what it has now.')) : '' ?></p>
        <div class="scr-pair" tabindex="0" role="region" aria-label="<?= e(m2L('مقارنة قابلة للتمرير', 'Scrollable comparison')) ?>"><?php foreach (['live' => m2L('الحالي', 'Now'), 'new' => m2L('الجديد', 'New')] as $side => $label): ?><figure><figcaption><?= e($label) ?></figcaption><iframe class="scr-w<?= e($now['size']) ?>" src="<?= e(screenPaneUrl($held['panes'][$case][$side], $held['view'], $place)) ?>" title="<?= e($label . ': ' . screenAsksWords($now + $held['view'])) ?>" referrerpolicy="no-referrer"></iframe></figure><?php endforeach; ?></div>
      <?php endif;
      $rows = screenParity($db, $actor, $of); ?>
      <h3><?= e(m2L('ما اتفتح لهذه النسخة بالضبط', 'What was opened for exactly this version')) ?></h3>
      <?php if ($rows === []): ?><p><?= e(m2L('لم تفتح أي مقارنة لهذه النسخة بعد.', 'No comparison was opened for this version yet.')) ?></p><?php else: ?>
      <div class="scr-table" tabindex="0" role="region" aria-label="<?= e(m2L('جدول قابل للتمرير', 'Scrollable table')) ?>"><table><thead><tr><?php foreach ([m2L('الحالة', 'Case'), m2L('الحالي على الويب', 'Now, on the web'), m2L('الجديد على الويب', 'New, on the web'), m2L('هاتف أندرويد', 'Android phone')] as $h): ?><th scope="col"><?= e($h) ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr><th scope="row"><?= e(screenAsksWords($r['asks'])) ?></th><?php foreach (['live', 'new'] as $side): ?><td><?= e($r[$side] === null ? m2L('لم يُفتح', 'Not opened') : m2L('فُتح', 'Opened')) ?></td><?php endforeach; ?><td><code dir="ltr">NOT_RUN</code></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
      <details><summary><?= e(m2L('كيف تقارن على هاتف حقيقي', 'How to compare on a real phone')) ?></summary><ol><li><?= e(m2L('اعتمد الترتيب على وجهة «تجربة أندرويد»، لا على Google Play.', 'Approve the arrangement for the Android test destination, not for Google Play.')) ?></li><li><?= e(m2L('افتح نسخة التجربة على الهاتف بنفس اللغة والوضع وحجم الخط المكتوبة في الصف.', 'Open the test build on the phone in the language, side and text size of the row.')) ?></li><li><?= e(m2L('التقط الشاشة وضعها بجانب المعاينة. فتح الويب وحده لا يثبت شكل الهاتف.', 'Take a screenshot and lay it beside the preview. Opening the web alone does not prove how a phone looks.')) ?></li></ol></details>
    </section>
    <?php
}

/** The four actions both pages share: `redo`, `compare`, `view_save`, `view_delete`. */
function screenCompareAction(PDO $db, array $user, string $verb, string $do, string $place, string $target): array
{
    if (!opsEnabled()) throw new InvalidArgumentException(m2L('الإجراء غير متاح.', 'This action is not available.'));
    screenCompareTables($db);
    $asked = is_array($_POST['v'] ?? null) ? $_POST['v'] : [];
    $to = ['place' => $place, 'target' => $target === '' ? null : $target];
    switch ($verb) {
        case 'redo': screenRedo($db, $user, integer(field('draft'), 1, 2100000000), $place); return ['notice' => m2L('رجعت الخطوة. المنشور لم يتغير.', 'The step is back. What is published did not change.'), 'to' => ['place' => $place]];
        case 'compare':
            $_SESSION[$do . '_cmp'] = ['place' => $place, 'target' => $target, 'set' => screenCompareMake($db, $user, 'screen:' . $place, $target, screenViewClean($asked))];
            return ['notice' => m2L('المقارنة جاهزة لمدة 15 دقيقة.', 'The comparison is ready for 15 minutes.'), 'to' => $to, 'at' => 'scr-compare'];
        case 'view_save': screenViewSave($db, m3Actor($user), field('name'), $asked); return ['notice' => m2L('حُفظت طريقة العرض.', 'The view was saved.'), 'to' => $to + ['v' => screenViewClean($asked)], 'at' => 'scr-compare'];
        default: screenViewDelete($db, m3Actor($user), field('name')); return ['notice' => m2L('حُذفت طريقة العرض.', 'The view was deleted.'), 'to' => $to, 'at' => 'scr-compare'];
    }
}

function screenRedoButton(PDO $db, string $place, ?array $now, string $do, string $here, int $revision): void
{
    if (!opsEnabled()) return;
    screenCompareTables($db);
    if (screenRedoStep($db, $place, $now) === null) return;
    ?><form method="post" action="<?= e($here) ?>"><?php controls($do . '_redo'); ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="place" value="<?= e($place) ?>"><button class="quiet"><?= e(m2L('أعد الخطوة', 'Do it again')) ?></button></form><?php
}
