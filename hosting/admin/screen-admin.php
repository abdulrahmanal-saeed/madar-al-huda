<?php
declare(strict_types=1);

require_once __DIR__ . '/campaign-admin.php';
require_once __DIR__ . '/screen-compare-view.php';

/*
 * M5-06: the page «محرر الشاشات». screens.php holds the rules, screen-release.php the draft and the way to readers. Every change is one saved
 * draft revision, so "undo" is always one step. Without scripts everything works with buttons; screens.js only adds dragging.
 */

const SCREEN_ACTIONS = ['scr_start', 'scr_edit', 'scr_move', 'scr_add', 'scr_save', 'scr_tabs', 'scr_undo', 'scr_look', 'scr_approve_preview', 'scr_approve', 'scr_stop_preview', 'scr_stop',
    'scr_redo', 'scr_compare', 'scr_view_save', 'scr_view_delete'];
const SCREEN_TEMPLATE_NAMES = ['ordinary' => ['الترتيب الحالي', 'Today’s arrangement'], 'ramadan' => ['رئيسية رمضان', 'Ramadan Home'], 'simple' => ['رئيسية مختصرة', 'Short Home']];
const SCREEN_ICON_NAMES = ['menu_book' => ['مصحف', 'Open book'], 'explore' => ['بوصلة', 'Compass'], 'radio' => ['راديو', 'Radio'], 'school' => ['تعليم', 'School'], 'balance' => ['ميزان', 'Scales'], 'people' => ['أشخاص', 'People'], 'touch_app' => ['لمسة', 'Tap'], 'psychology' => ['حفظ', 'Memory'],
    'wb_twilight' => ['شروق', 'Sunrise'], 'format_quote' => ['اقتباس', 'Quote'], 'auto_stories' => ['قصص', 'Stories'], 'notifications' => ['جرس', 'Bell'], 'search' => ['بحث', 'Search'], 'insights' => ['إحصاءات', 'Statistics'], 'calculate' => ['حاسبة', 'Calculator'], 'nightlight' => ['هلال', 'Crescent'],
    'book' => ['كتاب', 'Book'], 'schedule' => ['ساعة', 'Clock'], 'headphones' => ['سماعات', 'Headphones'], 'home' => ['بيت', 'Home'], 'local_library' => ['مكتبة', 'Library'], 'mosque' => ['مسجد', 'Mosque'], 'favorite' => ['قلب', 'Heart'], 'star' => ['نجمة', 'Star'], 'public' => ['كرة أرضية', 'Globe'],
    'video_library' => ['فيديو', 'Video'], 'volunteer_activism' => ['عطاء', 'Giving'], 'celebration' => ['احتفال', 'Celebration'], 'tour' => ['رحلة', 'Journey'], 'download' => ['تنزيل', 'Download'], 'person' => ['شخص', 'Person'], 'lightbulb' => ['فكرة', 'Idea']];
const SCREEN_SURFACE_NAMES = ['none' => ['بدون خلفية', 'No background'], 'soft' => ['خلفية هادئة', 'Soft background'], 'accent' => ['خلفية بارزة', 'Strong background']];
const SCREEN_SEASON_NAMES = ['ramadan' => ['في رمضان', 'In Ramadan'], 'eid' => ['يوم العيد (1 شوال)', 'On Eid (1 Shawwal)'], 'ordinary' => ['في غير رمضان والعيد', 'Outside Ramadan and Eid']];
const SCREEN_DAY_NAMES = [6 => ['السبت', 'Sat'], 7 => ['الأحد', 'Sun'], 1 => ['الاثنين', 'Mon'], 2 => ['الثلاثاء', 'Tue'], 3 => ['الأربعاء', 'Wed'], 4 => ['الخميس', 'Thu'], 5 => ['الجمعة', 'Fri']];
const SCREEN_TAB_NAMES = ['home' => ['الرئيسية', 'Home'], 'quran' => ['القرآن', 'Quran'], 'adhkar' => ['الأذكار', 'Adhkar'], 'academy' => ['الأكاديمية', 'Academy'], 'library' => ['المكتبة', 'Library']];
/** Asked for often, and not something the installed app can draw yet: shown, never selectable. */
const SCREEN_LATER = [['فيديو يعمل داخل الشاشة', 'A video that plays inside the screen'], ['عدّاد تنازلي', 'A countdown'], ['نموذج أو استبيان', 'A form or survey'], ['تبويبات داخل الشاشة', 'Tabs inside a screen']];

function screenHandles(string $action): bool { return in_array($action, SCREEN_ACTIONS, true); }

function screenLink(array $query = []): string
{
    return './?' . http_build_query(['section' => 'screens'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}

/** @return array{notice?: string, to?: array, at?: string, preview?: array} */
function screenAction(PDO $db, array $user, string $action): array
{
    if (!m3Enabled() || !m3Protected()) throw new InvalidArgumentException(m2L('تصميم التطبيق عن بُعد غير مفعّل على هذا الخادم.', 'Remote design is not turned on on this server.'));
    screenTables($db);
    $place = field('place');
    $target = field('target');
    $screen = 'screen:' . $place;
    if (in_array($action, ['scr_look', 'scr_approve_preview', 'scr_approve', 'scr_stop_preview', 'scr_stop', 'scr_compare'], true) && !isset(SCREEN_NAMES[$place])) throw new InvalidArgumentException(m2L('رئيسية الحملة تُعتمد مع حملتها.', 'The Home of a campaign is approved with its campaign.'));
    $revision = in_array($action, ['scr_start', 'scr_edit', 'scr_move', 'scr_add', 'scr_save', 'scr_tabs', 'scr_undo'], true) ? integer(field('draft'), 1, 2100000000) : 0;
    $edit = static function (callable $work) use ($db, $user, $revision, $place): void { screenEdit($db, $user, $revision, $place, $work); };
    $needed = static fn (?array $blocks): array => $blocks ?? throw new InvalidArgumentException(m2L('ابدأ التعديل من قالب أولًا.', 'Start from a template first.'));
    $saved = m2L('حُفظت المسودة. لم يصل شيء للمستخدمين.', 'Draft saved. Nothing reached readers.');
    $block = field('block');
    switch ($action) {
        case 'scr_redo': case 'scr_compare': case 'scr_view_save': case 'scr_view_delete': return screenCompareAction($db, $user, substr($action, 4), 'scr', $place, $target);
        case 'scr_start':
            $name = field('template');
            if ($name === 'none') { $edit(static fn (): ?array => null); return ['notice' => m2L('رجعت المسودة للترتيب الأصلي.', 'The draft is the original arrangement again.'), 'to' => ['place' => $place]]; }
            if ($place === 'navigation') $edit(static fn (): array => screenNavigationStart());
            else {
                $published = screenOf($place) === 'home' && $name !== 'ordinary' ? screenPublished($db, screenFirstDay(m3Draft($db)['body'], $place)) : ['journeys' => [], 'lessons' => []];
                $edit(static fn (?array $was, array $body): array => screenOf($place) === 'home' ? screenTemplate($name, $body, $published['journeys'], array_map('strval', array_keys($published['lessons']))) : screenStart(screenOf($place), $body));
            }
            return ['notice' => $saved, 'to' => ['place' => $place]];
        case 'scr_edit':
            [$do, $id] = explode(':', field('do'), 2) + ['', ''];
            $edit(static function (?array $blocks) use ($needed, $do, $id): array {
                $held = screenFind($needed($blocks), $id) ?? throw new InvalidArgumentException(m2L('القسم غير موجود. حدّث الصفحة.', 'The section is not there. Reload the page.'));
                return match ($do) {
                    'up', 'down' => screenMove($blocks, $id, $held['parent'], $held['at'] + ($do === 'up' ? -1 : 1)),
                    // The same as dragging in and out, for a keyboard.
                    'into' => screenMove($blocks, $id, screenBeside($blocks, $held)['id'], PHP_INT_MAX),
                    'out' => screenOutOf($blocks, $id, $held),
                    'copy' => screenChange($blocks, $id, static fn (array $b): array => [$b, screenAgain($b)]),
                    'hide', 'show' => screenChange($blocks, $id, static fn (array $b): array => [array_replace($b, ['visible' => $do === 'show'])]),
                    'remove' => screenChange($blocks, $id, static fn (array $b): array => []),
                    default => throw new InvalidArgumentException(m2L('إجراء غير معروف.', 'Unknown action.')),
                };
            });
            return ['notice' => $do === 'remove' ? m2L('خرج القسم من الشاشة. محتواه نفسه لم يُحذف، ويمكنك التراجع.', 'The section left the screen. Its content was not deleted, and you can undo.') : $saved, 'to' => ['place' => $place], 'at' => $do === 'remove' ? 'scr-canvas' : 'b-' . $id];
        case 'scr_move':
            $edit(static fn (?array $blocks): array => screenMove($needed($blocks), $block, field('parent'), integer(field('at'), 0, SCREEN_MAX_BLOCKS)));
            return ['notice' => $saved, 'to' => ['place' => $place], 'at' => 'b-' . $block];
        case 'scr_add':
            $type = field('type');
            $routes = ['journey' => '/journeys/', 'lesson' => '/academy/lesson/'];
            $new = screenBlock($type);
            if (isset($routes[$type])) {
                $first = $type === 'journey' ? (screenJourneys($db, screenFirstDay(m3Draft($db)['body'], $place))[0] ?? null) : (array_key_first(screenPublished($db)['lessons']));
                $new['target'] = $routes[$type] . ($first ?? throw new InvalidArgumentException($type === 'journey' ? m2L('لا توجد رحلة منشورة بعد.', 'No journey is published yet.') : m2L('لا يوجد درس منشور بعد.', 'No lesson is published yet.')));
            } elseif (in_array($type, ['link', 'banner'], true)) $new = array_replace($new, ['title' => ['ar' => 'عنوان جديد', 'en' => 'New title'], 'target' => '/quran', 'icon' => $type === 'link' ? 'star' : null]);
            elseif (in_array($type, array_keys(SCREEN_HOME_PARTS), true) || $type === 'main') $new['id'] = $type . '-' . bin2hex(random_bytes(2));
            $edit(static fn (?array $blocks): array => screenInsert($needed($blocks), $new, field('parent'), field('at') === '' ? PHP_INT_MAX : integer(field('at'), 0, SCREEN_MAX_BLOCKS)));
            return ['notice' => m2L('أُضيف القسم. اضبطه ثم احفظ.', 'Added. Set it up, then save.'), 'to' => ['place' => $place, 'block' => $new['id']], 'at' => 'b-' . $new['id']];
        case 'scr_save':
            $held = screenFind($needed(screenDraft(m3Draft($db)['body'], $place)), $block)['block'] ?? throw new InvalidArgumentException(m2L('القسم غير موجود. حدّث الصفحة.', 'The section is not there. Reload the page.'));
            $new = screenPosted($db, $held, screenDraft(m3Draft($db)['body'], $place));
            $edit(static fn (?array $blocks): array => screenChange($needed($blocks), $block, static fn (array $b): array => [array_replace($new, ['items' => $b['items']])]));
            return ['notice' => $saved, 'to' => ['place' => $place, 'block' => $block], 'at' => 'b-' . $block];
        case 'scr_tabs':
            $edit(static fn (): array => screenTabsPosted());
            return ['notice' => $saved, 'to' => ['place' => $place]];
        case 'scr_undo':
            screenUndo($db, $user, $revision, $place);
            return ['notice' => m2L('رجعت خطوة. المنشور لم يتغير.', 'One step back. What is published did not change.'), 'to' => ['place' => $place]];
        case 'scr_look':
            $_SESSION['scr_look'] = ['place' => $place, 'target' => $target, 'token' => campaignPreviewToken($db, $user, $screen, $target)];
            return ['notice' => m2L('المعاينة جاهزة لمدة 15 دقيقة.', 'The preview is ready for 15 minutes.'), 'to' => ['place' => $place, 'target' => $target], 'at' => 'scr-publish'];
        case 'scr_approve_preview': return ['preview' => campaignPreview($db, $user, $screen, $target, 'publish')];
        case 'scr_stop_preview': return ['preview' => campaignPreview($db, $user, $screen, $target, 'withdraw')];
        case 'scr_approve':
            campaignConfirm($db, $user, $screen, $target, 'publish', field('m4_token'));
            unset($_SESSION['scr_look']);
            return ['notice' => m2L('اعتُمد الترتيب في إصدار موقّع. يصل للأجهزة عند أول مزامنة.', 'Approved in a signed release. Devices get it at their next sync.'), 'to' => ['place' => $place, 'target' => $target]];
        default:
            campaignConfirm($db, $user, $screen, $target, 'withdraw', field('m4_token'));
            return ['notice' => m2L('رجع الترتيب الأصلي في إصدار موقّع جديد. يصل لكل جهاز عند أول مزامنة له.', 'The original arrangement is back in a new signed release. Each device gets it at its next sync.'), 'to' => ['place' => $place, 'target' => $target]];
    }
}

/** The posted form of one block on top of the saved one. The rules are checked again when the draft is saved. */
function screenPosted(PDO $db, array $saved, ?array $blocks): array
{
    $fields = screenFields($saved['type']);
    $out = $saved;
    foreach (['title', 'body'] as $k) if ($fields[$k]) $out[$k] = ['ar' => field($k . '_ar'), 'en' => field($k . '_en')];
    if ($fields['icon']) $out['icon'] = field('icon') === '' ? null : field('icon');
    if ($fields['columns']) $out['columns'] = integer(field('columns'), 1, 4);
    if ($fields['target']) $out['target'] = field('target_route');
    $out['surface'] = field('surface');
    if ($fields['asset']) {
        $out['asset'] = campaignPictureFrom($db, field('asset'), campaignPictureChoices($db, screenPictures('', $blocks), m2L('في هذه الشاشة', 'On this screen')));
        $out['crop'] = field('crop');
    }
    $days = array_map('intval', array_filter(is_array($_POST['days'] ?? null) ? $_POST['days'] : [], 'is_string'));
    sort($days);
    $when = ['season' => field('season') === '' ? null : field('season'), 'weekdays' => count($days) === 7 ? [] : $days, 'from' => field('from') === '' ? null : field('from'), 'to' => field('to') === '' ? null : field('to')];
    $out['when'] = $when === ['season' => null, 'weekdays' => [], 'from' => null, 'to' => null] ? null : $when;
    return $out;
}

function screenTabsPosted(): array
{
    $rows = is_array($_POST['tab'] ?? null) ? $_POST['tab'] : [];
    $tabs = [];
    foreach (SCREEN_TABS as $i => $id) {
        $row = is_array($rows[$id] ?? null) ? array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', $rows[$id]) : [];
        // The Home tab has no checkbox: it always stays.
        if ($id !== 'home' && ($row['on'] ?? '') === '') continue;
        $tabs[] = ['order' => (int) ($row['order'] ?? 0) ?: $i + 1, 'tab' => ['id' => $id, 'label' => ['ar' => $row['ar'] ?? '', 'en' => $row['en'] ?? ''], 'icon' => $row['icon'] ?? '']];
    }
    usort($tabs, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
    return ['tabs' => array_column($tabs, 'tab'), 'wide' => field('wide'), 'current' => field('current')];
}

/** "في رمضان، الجمعة، من 21:00 إلى 02:00" */
function screenWhenWords(array $when): string
{
    $out = $when['season'] === null ? [] : [m2L(...SCREEN_SEASON_NAMES[$when['season']])];
    foreach (SCREEN_DAY_NAMES as $day => $name) if (in_array($day, $when['weekdays'], true)) $out[] = m2L(...$name);
    if ($when['from'] !== null) $out[] = m2L('من', 'from') . " \u{2066}{$when['from']}\u{2069} " . m2L('إلى', 'to') . " \u{2066}{$when['to']}\u{2069}";
    return implode(m2L('، ', ', '), $out);
}

function screenPlaceName(string $place, array $body): string
{
    return str_starts_with($place, 'campaign:') ? m2L('رئيسية حملة: ', 'Home of the campaign: ') . m2L(...array_values(campaignFind($body, substr($place, 9))['name'])) : m2L(...array_values(SCREEN_NAMES[$place]));
}

/** One list of blocks, with the ones inside. All its buttons belong to the one form #scr-edit. */
function screenListView(array $blocks, string $screen, string $place, string $open, string $parent, string $parentType, callable $editor, array $outer = []): void
{
    $kept = screenKept($screen);
    $takes = $parent === '' ? array_keys(screenTypes($screen)) : SCREEN_BLOCKS[$parentType]['in'];
    ?><ol class="scr-list" data-parent="<?= e($parent) ?>" data-accepts="<?= e(implode(' ', $parent === '' ? array_keys(screenTypes($screen)) : SCREEN_BLOCKS[$parentType]['in'])) ?>"><?php
    foreach ($blocks as $i => $b): $name = screenBlockName($b); $fixed = $parent === '' && $b['type'] === $kept; ?>
      <li class="scr-block<?= $b['visible'] ? '' : ' is-hidden' ?><?= $open === $b['id'] ? ' is-open' : '' ?>" id="b-<?= e($b['id']) ?>" data-id="<?= e($b['id']) ?>" data-type="<?= e($b['type']) ?>">
        <div class="scr-row"><span class="scr-grip" aria-hidden="true">⠿</span>
          <p><strong><?= e($name) ?></strong> <?php if ($b['title']['ar'] !== ''): ?><small><?= e(m2L(...SCREEN_TYPE_NAMES[$b['type']])) ?></small><?php endif; ?>
            <?php if (!$b['visible']): ?><span class="badge warn"><?= e(m2L('مخفي', 'Hidden')) ?></span><?php endif; ?>
            <?php if ($b['when'] !== null): ?><span class="badge"><?= e(screenWhenWords($b['when'])) ?></span><?php endif; ?>
            <?php if ($fixed): ?><span class="badge"><?= e(m2L('ثابت', 'Always there')) ?></span><?php endif; ?></p>
          <div class="scr-tools"><?php
            $button = static function (string $do, string $sign, string $label, bool $off = false) use ($b, $name): void { ?><button type="submit" form="scr-edit" name="do" value="<?= e($do . ':' . $b['id']) ?>" class="quiet" title="<?= e($label) ?>" aria-label="<?= e($label . ': ' . $name) ?>" <?= $off ? 'disabled' : '' ?>><?= $sign ?></button><?php };
            $button('up', '↑', m2L('انقله لأعلى', 'Move up'), $i === 0);
            $button('down', '↓', m2L('انقله لأسفل', 'Move down'), $i === count($blocks) - 1);
            if (!$fixed && opsEnabled()) {
                if ($i > 0 && in_array($b['type'], SCREEN_BLOCKS[$blocks[$i - 1]['type']]['in'] ?? [], true)) $button('into', '⤵', m2L('أدخله في القسم الذي قبله', 'Put it in the section before it'));
                if (in_array($b['type'], $outer, true)) $button('out', '⤴', m2L('أخرجه من هذا القسم', 'Take it out of this section'));
            }
            if (!$fixed) {
                $button('copy', '⧉', m2L('انسخه', 'Copy'));
                $button($b['visible'] ? 'hide' : 'show', $b['visible'] ? '◌' : '●', $b['visible'] ? m2L('أخفه', 'Hide') : m2L('أظهره', 'Show'));
                $button('remove', '✕', m2L('أخرجه من الشاشة', 'Take it off the screen'));
            } ?>
            <a class="button quiet" href="<?= e(screenLink(['place' => $place, 'block' => $open === $b['id'] ? null : $b['id']])) ?>#b-<?= e($b['id']) ?>" aria-label="<?= e(($open === $b['id'] ? m2L('أغلق', 'Close') : m2L('عدّل', 'Edit')) . ': ' . $name) ?>" <?= $open === $b['id'] ? 'aria-current="true"' : '' ?>><?= e($open === $b['id'] ? m2L('أغلق', 'Close') : m2L('عدّل', 'Edit')) ?></a></div></div>
        <?php if ($open === $b['id']) $editor($b, $fixed);
        if ((SCREEN_BLOCKS[$b['type']]['in'] ?? []) !== []) { screenListView($b['items'], $screen, $place, $open, $b['id'], $b['type'], $editor, $takes); screenAddView($place, $b['id'], SCREEN_BLOCKS[$b['type']]['in'], $name); } ?>
      </li><?php endforeach; ?></ol><?php
}

function screenAddView(string $place, string $parent, array $types, string $where): void
{
    ?><p class="scr-add"><label><?= e($parent === '' ? m2L('أضف قسمًا', 'Add a section') : m2L('أضف داخل', 'Add inside') . ' ' . $where) ?> <select name="type" form="scr-add-<?= e($parent) ?>"><?php foreach ($types as $type): ?><option value="<?= e($type) ?>"><?= e(m2L(...SCREEN_TYPE_NAMES[$type])) ?></option><?php endforeach; ?></select></label>
      <button type="submit" form="scr-add-<?= e($parent) ?>" class="quiet"><?= e(m2L('أضف', 'Add')) ?></button></p><?php
}

/** The form of one block. It stands inside the list, so it owns its fields by name of the form. */
function screenBlockForm(PDO $db, array $b, bool $fixed, string $place, int $revision, array $blocks): void
{
    $f = screenFields($b['type']);
    $own = 'form="scr-save"';
    $select = static function (string $name, string $label, array $options, mixed $now, ?string $empty = null) use ($own): void {
        ?><label><?= e($label) ?> <select name="<?= e($name) ?>" <?= $own ?>><?php if ($empty !== null): ?><option value=""><?= e($empty) ?></option><?php endif; foreach ($options as $id => $n): ?><option value="<?= e((string) $id) ?>" <?= (string) $id === (string) $now ? 'selected' : '' ?>><?= e(is_array($n) ? m2L(...array_values($n)) : $n) ?></option><?php endforeach; ?></select></label><?php
    };
    ?><div class="pub-form scr-form"><?php
      foreach (['title' => [m2L('العنوان', 'Title'), 80], 'body' => [m2L('النص', 'Text'), 200]] as $k => [$label, $max]) if ($f[$k]) foreach (['ar' => ['rtl', m2L('بالعربية', 'in Arabic')], 'en' => ['ltr', m2L('بالإنجليزية', 'in English')]] as $lang => [$dir, $which]) {
          ?><label><?= e("$label $which") ?> <input type="text" <?= $own ?> name="<?= $k . '_' . $lang ?>" lang="<?= $lang ?>" dir="<?= $dir ?>" maxlength="<?= $max ?>" value="<?= e($b[$k][$lang]) ?>"></label><?php
      }
      if ($b['type'] === 'journey') $select('target_route', m2L('الرحلة', 'Journey'), array_combine(array_map(static fn (string $id): string => '/journeys/' . $id, $ids = array_values(array_unique([...screenJourneys($db, isset($b['when']['season']) ? screenSeasonDay($b['when']['season'], screenFirstDay(m3Draft($db)['body'], $place) ?? campaignToday()) : screenFirstDay(m3Draft($db)['body'], $place)), substr((string) $b['target'], 10)]))), $ids), $b['target']);
      elseif ($b['type'] === 'lesson') {
          $lessons = [];
          foreach (screenPublished($db)['lessons'] as $id => $title) $lessons['/academy/lesson/' . $id] = $title;
          $select('target_route', m2L('الدرس', 'Lesson'), $lessons + [$b['target'] => m2L('غير منشور: ', 'Not published: ') . $b['target']], $b['target']);
      } elseif ($f['target']) { ?><label><?= e(m2L('يفتح شاشة', 'Opens')) ?> <input type="text" <?= $own ?> name="target_route" dir="ltr" list="scr-routes" value="<?= e((string) $b['target']) ?>"></label><?php }
      if ($f['icon']) $select('icon', m2L('الأيقونة', 'Symbol'), SCREEN_ICON_NAMES, $b['icon'], m2L('بدون', 'None'));
      if ($f['asset']) {
          ?><label><?= e(m2L('الصورة', 'Picture')) ?> <?php campaignPictureSelect('asset', $b['asset'], campaignPictureChoices($db, screenPictures('', $blocks), m2L('في هذه الشاشة', 'On this screen')), m2L('بدون صورة', 'No picture'), 'scr-save'); ?> <small><?= e(m2L('عريضة، 16×7 تقريبًا', 'Wide, about 16×7')) ?></small></label><?php
          $select('crop', m2L('الجزء الظاهر عند القص', 'Part kept when cropped'), CAMPAIGN_CROP_NAMES, $b['crop']);
      }
      if ($f['columns']) $select('columns', m2L('الأعمدة', 'Columns'), array_combine(range(1, 4), array_map('strval', range(1, 4))), $b['columns']);
      $select('surface', m2L('الخلفية', 'Background'), SCREEN_SURFACE_NAMES, $b['surface']);
      if (!$fixed) { ?><fieldset class="scr-when"><legend><?= e(m2L('متى يظهر؟ (فارغ: دائمًا)', 'When does it show? (Empty: always)')) ?></legend>
        <?php $select('season', m2L('الموسم', 'Season'), SCREEN_SEASON_NAMES, $b['when']['season'] ?? '', m2L('أي وقت في السنة', 'Any time of the year')); ?>
        <p class="scr-days"><?php foreach (SCREEN_DAY_NAMES as $day => $n): ?><label class="check"><input type="checkbox" <?= $own ?> name="days[]" value="<?= $day ?>" <?= in_array($day, $b['when']['weekdays'] ?? [], true) ? 'checked' : '' ?>> <?= e(m2L(...$n)) ?></label><?php endforeach; ?></p>
        <label><?= e(m2L('من الساعة', 'From')) ?> <input type="time" <?= $own ?> name="from" value="<?= e((string) ($b['when']['from'] ?? '')) ?>"></label> <label><?= e(m2L('إلى الساعة', 'To')) ?> <input type="time" <?= $own ?> name="to" value="<?= e((string) ($b['when']['to'] ?? '')) ?>"></label>
        <p class="muted"><?= e(m2L('بساعة جهاز المستخدم وتقويمه، ويعمل بلا إنترنت. الوقت الذي يعبر منتصف الليل يتبع اليوم الذي بدأ فيه: الجمعة من 22:00 إلى 02:00 تنتهي فجر السبت.', 'By the reader’s own clock and calendar, without a connection. Hours that pass midnight belong to the day they began on: Friday 22:00 to 02:00 ends early on Saturday.')) ?></p></fieldset><?php } ?>
      <form method="post" id="scr-save" action="<?= e(screenLink(['place' => $place])) ?>"><?php controls('scr_save'); ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="place" value="<?= e($place) ?>"><input type="hidden" name="block" value="<?= e($b['id']) ?>"><button class="primary"><?= e(m2L('احفظ القسم', 'Save the section')) ?></button></form>
    </div><?php
}

function screenEditorView(PDO $db, string $place, ?array $blocks, array $body, int $revision, string $open): void
{
    $screen = screenOf($place);
    $here = screenLink(['place' => $place]);
    $hidden = static function () use ($place, $revision): void { ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="place" value="<?= e($place) ?>"><?php };
    $templates = array_intersect_key(SCREEN_TEMPLATE_NAMES, $screen === 'home' ? SCREEN_TEMPLATE_NAMES : ['ordinary' => 1]);
    $starts = static function () use ($templates, $here, $hidden): void {
        foreach ($templates as $id => $name) { ?><form method="post" action="<?= e($here) ?>"><?php controls('scr_start'); $hidden(); ?><input type="hidden" name="template" value="<?= e($id) ?>"><button class="quiet"><?= e(m2L(...$name)) ?></button></form><?php }
    };
    ?>
    <section class="panel" id="scr-canvas" aria-label="<?= e(m2L('ترتيب الشاشة', 'Arrangement of the screen')) ?>">
      <div class="row head"><h2><bdi><?= e(screenPlaceName($place, $body)) ?></bdi></h2><?php if (screenUndoLeft($db, $place) > 0): ?><form method="post" action="<?= e($here) ?>"><?php controls('scr_undo'); $hidden(); ?><button class="quiet"><?= e(m2L('تراجع خطوة', 'Undo one step')) ?></button></form><?php endif; screenRedoButton($db, $place, $blocks, 'scr', $here, $revision); ?></div>
      <?php if ($blocks === null): ?>
      <p><?= e(str_starts_with($place, 'campaign:') ? m2L('الرئيسية أثناء الحملة كما هي في الأيام العادية.', 'During this campaign Home is as on ordinary days.') : m2L('الترتيب الأصلي الموجود في التطبيق. ابدأ من قالب لتعدّله.', 'The original arrangement of the app. Start from a template to change it.')) ?></p>
      <div class="pub-buttons"><?php $starts(); ?></div>
      <?php else: ?>
      <p class="muted" id="scr-help"><?= e(m2L('اسحب القسم من علامة النقاط، أو استخدم الأسهم. كل تغيير يُحفظ في المسودة وحده.', 'Drag a section by its dots, or use the arrows. Every change is saved to the draft by itself.')) ?><?php if (opsEnabled()): ?> <span class="scr-keys"><?= e(m2L('من لوحة المفاتيح: Alt مع السهمين للنقل، وShift معهما للإدخال والإخراج، وCtrl+Z وCtrl+Y للتراجع والإعادة.', 'From the keyboard: Alt with the arrows moves, Shift as well puts in and takes out, and Ctrl+Z and Ctrl+Y undo and redo.')) ?></span><?php endif; ?></p>
      <form method="post" id="scr-edit" action="<?= e($here) ?>"><?php controls('scr_edit'); $hidden(); ?></form>
      <form method="post" id="scr-move" action="<?= e($here) ?>"><?php controls('scr_move'); $hidden(); ?><input type="hidden" name="block"><input type="hidden" name="parent"><input type="hidden" name="at"></form>
      <?php foreach (['' => 1] + array_column(array_filter(screenEach($blocks), static fn (array $b): bool => (SCREEN_BLOCKS[$b['type']]['in'] ?? []) !== []), 'id', 'id') as $parent => $_): ?><form method="post" id="scr-add-<?= e((string) $parent) ?>" action="<?= e($here) ?>"><?php controls('scr_add'); $hidden(); ?><input type="hidden" name="parent" value="<?= e((string) $parent) ?>"></form><?php endforeach; ?>
      <?php screenListView($blocks, $screen, $place, $open, '', '', static function (array $b, bool $fixed) use ($db, $place, $revision, $blocks): void { screenBlockForm($db, $b, $fixed, $place, $revision, $blocks); });
      $times = array_count_values(array_column($blocks, 'type'));
      screenAddView($place, '', array_keys(array_filter(screenTypes($screen), static fn (int $max, string $type): bool => ($times[$type] ?? 0) < $max, ARRAY_FILTER_USE_BOTH)), ''); ?>
      <datalist id="scr-routes"><?php foreach (array_keys(m3RouteRegistry($db)) as $route): ?><option value="<?= e((string) $route) ?>"<?= m3RouteSinceLabel((string) $route) ?>><?php endforeach; ?></datalist>
      <details><summary><?= e(m2L('ابدأ من جديد', 'Start over')) ?></summary><p class="muted"><?= e(m2L('يستبدل المسودة، ويمكنك التراجع.', 'This replaces the draft, and you can undo it.')) ?></p><div class="pub-buttons"><?php $starts(); ?>
        <form method="post" action="<?= e($here) ?>"><?php controls('scr_start'); $hidden(); ?><input type="hidden" name="template" value="none"><button class="quiet"><?= e(str_starts_with($place, 'campaign:') ? m2L('كالأيام العادية', 'As on ordinary days') : m2L('الترتيب الأصلي', 'The original arrangement')) ?></button></form></div></details>
      <details><summary><?= e(m2L('مكونات غير مدعومة بعد', 'Not supported yet')) ?></summary><ul class="scr-later"><?php foreach (SCREEN_LATER as $n): ?><li><?= e(m2L(...$n)) ?></li><?php endforeach; ?></ul><p class="muted"><?= e(m2L('تحتاج نسخة جديدة من التطبيق أولًا.', 'These need a new version of the app first.')) ?></p></details>
      <?php endif; ?>
      <?php if (str_starts_with($place, 'campaign:')): ?><p><a class="button quiet" href="<?= e(campaignLink(['id' => substr($place, 9)])) ?>"><?= e(m2L('ارجع للحملة لتعاينها وتعتمدها', 'Back to the campaign to preview and approve it')) ?></a></p><?php endif; ?>
    </section>
    <?php
}

function screenTabsView(PDO $db, ?array $navigation, int $revision): void
{
    $here = screenLink(['place' => 'navigation']);
    $hidden = static function () use ($revision): void { ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="place" value="navigation"><?php };
    $start = static function (string $template, string $label) use ($here, $hidden): void { ?><form method="post" action="<?= e($here) ?>"><?php controls('scr_start'); $hidden(); ?><input type="hidden" name="template" value="<?= e($template) ?>"><button class="quiet"><?= e($label) ?></button></form><?php };
    ?>
    <section class="panel" id="scr-canvas" aria-label="<?= e(m2L('التبويبات الرئيسية', 'Main tabs')) ?>">
      <div class="row head"><h2><?= e(m2L('التبويبات الرئيسية', 'Main tabs')) ?></h2><?php if (screenUndoLeft($db, 'navigation') > 0): ?><form method="post" action="<?= e($here) ?>"><?php controls('scr_undo'); $hidden(); ?><button class="quiet"><?= e(m2L('تراجع خطوة', 'Undo one step')) ?></button></form><?php endif; screenRedoButton($db, 'navigation', $navigation, 'scr', $here, $revision); ?></div>
      <?php if ($navigation === null): ?><p><?= e(m2L('التبويبات الأصلية الموجودة في التطبيق.', 'The original tabs of the app.')) ?></p><?php $start('ordinary', m2L('عدّلها', 'Change them')); ?>
      <?php else:
        $at = array_column($navigation['tabs'], null, 'id');
        $order = [...array_keys($at), ...array_diff(SCREEN_TABS, array_keys($at))]; ?>
      <p class="muted"><?= e(m2L('من 3 إلى 5 تبويبات. التبويب الذي تخرجه يبقى مفتوحًا للمستخدم من آخر الرئيسية ومن الروابط.', '3 to 5 tabs. One you take out can still be opened from the end of Home and from links.')) ?></p>
      <form method="post" action="<?= e($here) ?>"><?php controls('scr_tabs'); $hidden(); ?>
        <?php foreach ($order as $i => $id): $t = $at[$id] ?? ['label' => ['ar' => '', 'en' => ''], 'icon' => SCREEN_TAB_ICONS[$id]]; ?><fieldset class="pub-form scr-tab"><legend><?= e(m2L(...SCREEN_TAB_NAMES[$id])) ?></legend>
          <?php if ($id === 'home'): ?><p class="muted"><?= e(m2L('ثابت: منه الإعدادات والخصوصية.', 'Always there: it opens Settings and Privacy.')) ?></p><?php else: ?><label class="check"><input type="checkbox" name="tab[<?= e($id) ?>][on]" value="1" <?= isset($at[$id]) ? 'checked' : '' ?>> <?= e(m2L('في الشريط', 'In the bar')) ?></label><?php endif; ?>
          <label><?= e(m2L('الترتيب', 'Order')) ?> <input type="number" name="tab[<?= e($id) ?>][order]" min="1" max="9" value="<?= $i + 1 ?>"></label>
          <label><?= e(m2L('الاسم بالعربية', 'Name in Arabic')) ?> <input type="text" name="tab[<?= e($id) ?>][ar]" lang="ar" dir="rtl" maxlength="20" value="<?= e($t['label']['ar']) ?>" placeholder="<?= e(SCREEN_TAB_NAMES[$id][0]) ?>"></label>
          <label><?= e(m2L('الاسم بالإنجليزية', 'Name in English')) ?> <input type="text" name="tab[<?= e($id) ?>][en]" lang="en" dir="ltr" maxlength="20" value="<?= e($t['label']['en']) ?>" placeholder="<?= e(SCREEN_TAB_NAMES[$id][1]) ?>"></label>
          <label><?= e(m2L('الأيقونة', 'Symbol')) ?> <select name="tab[<?= e($id) ?>][icon]"><?php foreach (SCREEN_ICON_NAMES as $icon => $n): ?><option value="<?= e($icon) ?>" <?= $t['icon'] === $icon ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label></fieldset><?php endforeach; ?>
        <fieldset class="pub-form"><legend><?= e(m2L('الشكل', 'Style')) ?></legend>
          <label><?= e(m2L('على الشاشة العريضة', 'On a wide screen')) ?> <select name="wide"><option value="rail" <?= $navigation['wide'] === 'rail' ? 'selected' : '' ?>><?= e(m2L('شريط جانبي', 'Side rail')) ?></option><option value="bar" <?= $navigation['wide'] === 'bar' ? 'selected' : '' ?>><?= e(m2L('شريط سفلي', 'Bottom bar')) ?></option></select></label>
          <label><?= e(m2L('أيقونة التبويب المفتوح', 'Symbol of the open tab')) ?> <select name="current"><option value="filled" <?= $navigation['current'] === 'filled' ? 'selected' : '' ?>><?= e(m2L('ممتلئة', 'Filled')) ?></option><option value="outlined" <?= $navigation['current'] === 'outlined' ? 'selected' : '' ?>><?= e(m2L('محددة فقط', 'Outline')) ?></option></select></label></fieldset>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form>
      <?php $start('none', m2L('الترتيب الأصلي', 'The original arrangement')); endif; ?>
    </section>
    <?php
}

/** Look at it in the app itself, then approve; or go back to the original. */
/** Which page the preview and approval of [$place] stand on, and its words. The design studio (design-admin.php) uses the same two views. */
function screenKit(string $place): array
{
    $newer = m2L('يحتاج التطبيق نسخة 7 أو أحدث؛ النسخ الأقدم تبقى كما هي.', 'The app needs version 7 or newer; older ones stay as they are.');
    if (isset(DESIGN_NAMES[$place])) return ['do' => 'dsg', 'section' => 'app_look', 'link' => 'designLink', 'facts' => 'designFactsView', 'original' => m2L('شكل التطبيق الأصلي', 'the app as it came'), 'back' => m2L('ارجع بالمستخدمين للشكل الأصلي', 'Give readers the app as it came'),
        'looks' => [[m2L('الوضع الداكن', 'Dark side'), ['m3_mode' => 'dark']], [m2L('معرض الأشكال', 'Gallery of parts'), ['m3_open' => 'gallery']], [m2L('المعرض داكن', 'Gallery, dark'), ['m3_open' => 'gallery', 'm3_mode' => 'dark']]], 'needs' => $place === 'theme' ? m2L('يصل لكل النسخ التي تقرأ التصميم.', 'It reaches every version that reads the design.') : $newer];
    return ['do' => 'scr', 'section' => 'screens', 'link' => 'screenLink', 'facts' => static function (string $place, ?array $value, ?array $other): void { screenFactsView($place, $value); }, 'original' => m2L('الترتيب الأصلي', 'the original arrangement'), 'back' => m2L('ارجع بالمستخدمين للترتيب الأصلي', 'Give readers the original arrangement'), 'looks' => [], 'needs' => $newer];
}

function screenPublishView(PDO $db, string $place, ?array $draft, string $target, array $user = []): void
{
    $kit = screenKit($place);
    $now = screenLive(campaignLive($db, $target), $place);
    $same = $draft !== null && $now !== null && m3CanonicalJson($draft) === m3CanonicalJson($now);
    $look = $_SESSION[$kit['do'] . '_look'] ?? null;
    $url = is_array($look) && $look['place'] === $place && $look['target'] === $target ? static fn (array $more): string => m3PreviewWebUrl($look['token'], $more) : null;
    $today = campaignToday();
    $season = static fn (string $id): string => campaignNext(array_column(campaignBuiltInSeasons(), 'window', 'id')[$id], $today)['from'];
    $hidden = static function () use ($place, $target): void { ?><input type="hidden" name="place" value="<?= e($place) ?>"><input type="hidden" name="target" value="<?= e($target) ?>"><?php };
    $here = $kit['link'](['place' => $place, 'target' => $target]);
    ?>
    <section class="panel" id="scr-publish" aria-label="<?= e(m2L('المعاينة والاعتماد', 'Preview and approval')) ?>">
      <h2><?= e(m2L('المعاينة والاعتماد', 'Preview and approval')) ?></h2>
      <form method="get" class="row"><input type="hidden" name="section" value="<?= $kit['section'] ?>"><input type="hidden" name="place" value="<?= e($place) ?>">
        <label><?= e(m2L('الوجهة', 'Destination')) ?> <select name="target"><?php foreach (CAMPAIGN_TARGETS as $t): ?><option value="<?= e($t) ?>" <?= $t === $target ? 'selected' : '' ?>><?= e(campaignTargetName($t)) ?></option><?php endforeach; ?></select></label> <button class="quiet"><?= e(m2L('اختر', 'Choose')) ?></button></form>
      <p><?= e(m2L('عند المستخدمين الآن: ', 'Readers have now: ')) ?><strong><?= e($now === null ? $kit['original'] : ($same ? m2L('هذه النسخة', 'this version') : m2L('نسخة أخرى معتمدة', 'another approved version'))) ?></strong></p>
      <?php if ($draft !== null && !$same): ?><ol class="cmp-steps">
        <li><form method="post" action="<?= e($here) ?>#scr-publish"><?php controls($kit['do'] . '_look'); $hidden(); ?><button class="quiet"><?= e(m2L('جهّز المعاينة الخاصة', 'Prepare the private preview')) ?></button></form>
          <?php if ($url !== null): ?>
          <p class="pub-buttons"><?php foreach ([[m2L('اليوم', 'Today'), []], [m2L('أول رمضان', 'First day of Ramadan'), ['m3_day' => $season('ramadan')]], [m2L('يوم العيد', 'Eid'), ['m3_day' => $season('eid')]], [m2L('التاسعة مساءً', 'Nine in the evening'), ['m3_time' => '21:00']], ...$kit['looks']] as [$name, $more]): ?><a class="button quiet" href="<?= e($url($more)) ?>" target="_blank" rel="noopener noreferrer"><?= e($name) ?></a><?php endforeach; ?></p>
          <fieldset class="scr-sizes"><legend><?= e(m2L('المقاس', 'Size')) ?></legend><?php foreach (['390' => m2L('هاتف', 'Phone'), '320' => m2L('هاتف صغير', 'Small phone'), '820' => m2L('جهاز لوحي', 'Tablet')] as $size => $label): ?><label class="check"><input type="radio" name="scr_size" value="<?= $size ?>" <?= (string) $size === '390' ? 'checked' : '' ?>> <?= e($label) ?></label><?php endforeach; ?></fieldset>
          <div class="scr-screen" tabindex="0" role="region" aria-label="<?= e(m2L('معاينة قابلة للتمرير', 'Scrollable preview')) ?>"><iframe src="<?= e($url([])) ?>"<?= opsEnabled() ? ' name="scr-preview"' : '' ?> title="<?= e(m2L('معاينة التطبيق الخاصة', 'Private preview of the app')) ?>" referrerpolicy="no-referrer"></iframe></div>
          <?php endif; ?></li>
        <li><form method="post" action="<?= e($here) ?>#confirm-action"><?php controls($kit['do'] . '_approve_preview'); $hidden(); ?><button class="primary"><?= e(m2L('راجع واعتمد', 'Review and approve')) ?></button></form></li></ol><?php endif; ?>
      <?php if ($now !== null): ?><form method="post" action="<?= e($here) ?>#confirm-action"><?php controls($kit['do'] . '_stop_preview'); $hidden(); ?><button class="quiet"><?= e($kit['back']) ?></button></form><?php endif; ?>
    </section>
    <?php
    if (opsEnabled() && $user !== [] && $draft !== null && !$same) screenCompareView($db, $user, $kit, $place, $target);
}

/** One arrangement in words: blocks with the ones inside them, or the tabs. */
function screenFactsView(string $place, ?array $value): void
{
    if ($value === null) { ?><p><?= e(m2L('الترتيب الأصلي الموجود في التطبيق', 'The original arrangement of the app')) ?></p><?php return; }
    if ($place === 'navigation') { ?><ol><?php foreach ($value['tabs'] as $t): ?><li><?= e($t['label']['ar'] === '' ? m2L(...SCREEN_TAB_NAMES[$t['id']]) : m2L(...array_values($t['label']))) ?> <small>(<?= e(m2L(...SCREEN_ICON_NAMES[$t['icon']])) ?>)</small></li><?php endforeach; ?></ol>
      <p><?= e($value['wide'] === 'rail' ? m2L('شريط جانبي على الشاشة العريضة', 'A side rail on a wide screen') : m2L('شريط سفلي دائمًا', 'Always a bottom bar')) ?></p><?php return; }
    ?><ol><?php foreach ($value as $b): ?><li><?= e(screenBlockName($b)) ?><?= $b['visible'] ? '' : ' (' . e(m2L('مخفي', 'hidden')) . ')' ?><?php if ($b['when'] !== null): ?> <small><?= e(screenWhenWords($b['when'])) ?></small><?php endif; if ($b['items'] !== []) screenFactsView($place, $b['items']); ?></li><?php endforeach; ?></ol><?php
}

function screenConfirmView(array $p): void
{
    $stop = $p['mode'] === 'withdraw';
    $place = substr($p['id'], 7);
    $kit = screenKit($place);
    $back = $kit['link'](['place' => $place, 'target' => $p['target']]);
    ?>
    <section class="panel cmp-confirm" id="confirm-action" aria-label="<?= e(m2L('مراجعة قبل التنفيذ', 'Review before it happens')) ?>">
      <h2><?= e($stop ? m2L('العودة للأصل', 'Back to the original') : m2L('اعتماد', 'Approve')) ?>: <?= e(m2L(...array_values($p['name']))) ?></h2>
      <p><?= e(campaignTargetName($p['target'])) ?></p>
      <div class="media-compare"><div><h3><?= e(m2L('عند المستخدمين الآن', 'Readers have now')) ?></h3><?php $kit['facts']($place, $p['before'], $p['after']); ?></div><div><h3><?= e(m2L('بعد التنفيذ', 'After')) ?></h3><?php $kit['facts']($place, $p['after'], $p['before']); ?></div></div>
      <?php if (opsEnabled()): ?><h3><?= e(m2L('الفرق', 'Differences')) ?></h3><?php screenDiffView(screenDiff($place, $p['before'] ?? screenBase($p['live'], $place), $p['after'] ?? screenBase(['payload' => array_diff_key($p['live']['payload'] ?? [], ['layouts' => 1, 'navigation' => 1])], $place))); endif; ?>
      <p class="muted"><?= e(m2L('يخرج إصدار موقّع فيه ما عند المستخدمين الآن مع هذا التغيير وحده.', 'A signed release goes out with what readers have now and this one change.') . ' ' . $kit['needs']) ?></p>
      <?php if ($p['problems'] !== []): ?><div class="alert warn" role="alert"><strong><?= e(m2L('لا يمكن التنفيذ:', 'It cannot be done:')) ?></strong><ul><?php foreach ($p['problems'] as $why): ?><li><?= e($why) ?></li><?php endforeach; ?></ul></div>
      <?php elseif ($p['confirmation'] === null): ?><p class="alert warn" role="alert"><?= e(m2L('افتح المعاينة الخاصة لهذه النسخة أولًا، ثم ارجع واعتمدها. أي تعديل بعد المعاينة يحتاج معاينة جديدة.', 'Open the private preview of this version first, then come back and approve it. A change after the preview needs a new one.')) ?></p>
      <?php else: ?><form method="post" class="row" action="<?= e($back) ?>"><?php controls($kit['do'] . ($stop ? '_stop' : '_approve')); ?><input type="hidden" name="place" value="<?= e($place) ?>"><input type="hidden" name="target" value="<?= e($p['target']) ?>"><input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
        <button class="primary"><?= e($stop ? m2L('ارجع للأصل الآن', 'Go back now') : m2L('اعتمد', 'Approve')) ?></button> <a class="button quiet" href="<?= e($back) ?>"><?= e(m2L('إلغاء', 'Cancel')) ?></a></form><?php endif; ?>
    </section>
    <?php
}

function screenAdminView(PDO $db, array $user, ?array $result = null): void
{
    if (!m3Enabled() || !m3Protected()) { ?><section class="panel"><p><?= e(m2L('تصميم التطبيق عن بُعد غير مفعّل على هذا الخادم بعد. الشاشات والتبويبات كما هي في التطبيق.', 'Remote design is not turned on on this server yet. Screens and tabs are as the app has them.')) ?></p></section><?php return; }
    m3Prepare($db);
    screenTables($db);
    $get = static fn (string $name): string => is_string($_GET[$name] ?? null) ? substr($_GET[$name], 0, 80) : '';
    $draft = m3Draft($db);
    $campaigns = array_column($draft['body']['campaigns'] ?? [], 'name', 'id');
    $places = [...array_keys(SCREEN_NAMES), ...array_map(static fn (string $id): string => 'campaign:' . $id, array_map('strval', array_keys($campaigns)))];
    $asked = isset($result['preview']) ? substr($result['preview']['id'], 7) : $get('place');
    $place = in_array($asked, $places, true) ? $asked : 'home';
    $target = $result['preview']['target'] ?? (in_array($get('target'), CAMPAIGN_TARGETS, true) ? $get('target') : CAMPAIGN_TARGETS[0]);
    if (isset($result['preview'])) screenConfirmView($result['preview']);
    ?><nav class="scr-places" aria-label="<?= e(m2L('الشاشات', 'Screens')) ?>"><?php foreach ($places as $p): ?><a class="button quiet" href="<?= e(screenLink(['place' => $p])) ?>" <?= $p === $place ? 'aria-current="page"' : '' ?>><bdi><?= e(screenPlaceName($p, $draft['body'])) ?></bdi></a><?php endforeach; ?></nav><?php
    $now = screenDraft($draft['body'], $place);
    $own = isset(SCREEN_NAMES[$place]);
    if ($place === 'navigation') screenTabsView($db, $now, $draft['revision']);
    else {
        $look = $_SESSION['scr_look'] ?? null;
        $url = is_array($look) && $look['place'] === $place ? static fn (array $more): string => m3PreviewWebUrl($look['token'], $more) : null;
        if (opsEnabled() && $now !== null) screenTreeView($now, $place, $get('block'), trim($get('find')), $url);
        screenEditorView($db, $place, $now, $draft['body'], $draft['revision'], $get('block'));
    }
    if ($own) screenPublishView($db, $place, $now, $target, $user);
}
