<?php
declare(strict_types=1);

require_once __DIR__ . '/site-model.php';
require_once __DIR__ . '/campaign-admin.php';
require_once __DIR__ . '/site-content-admin.php';
require_once __DIR__ . '/site-search-admin.php';

/* M6-01: the page «الموقع». It works without scripts: every step is a form or a link. site-model.php does the work. */

const SITE_ACTIONS = ['site_page_new', 'site_page_delete', 'site_downloads_save', 'site_page_save', 'site_block_add', 'site_block_save', 'site_block_do', 'site_menu_save', 'site_identity_save', 'site_help_save', 'site_question_save', 'site_question_do', 'site_contact_save', 'site_legal_save', 'site_legal_approve', 'site_search_page', 'site_search_articles', 'site_search_save', 'site_restore', 'site_preview', 'site_publish', 'site_switch_preview', 'site_switch', 'site_rewrite'];

function siteHandles(string $action): bool { return in_array($action, SITE_ACTIONS, true); }

function siteLink(array $query = []): string
{
    return './?' . http_build_query(['section' => 'site'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}

function siteRecordName(string $id, array $doc = []): string
{
    return ['home' => m2L('الرئيسية', 'Home'), 'menus' => m2L('القوائم', 'Menus'), 'identity' => m2L('الهوية', 'Identity'), 'downloads' => m2L('التحميل', 'Downloads'), 'search' => m2L('الظهور في البحث', 'Search'), 'help' => siteRecordTitle('help'), 'contact' => siteRecordTitle('contact'), 'legal-privacy' => siteRecordTitle('legal-privacy'), 'legal-terms' => siteRecordTitle('legal-terms')][$id] ?? siteTitle($doc['title'] ?? []) ?: m2L('صفحة بلا عنوان', 'Untitled page');
}

function siteTitle(array $title): string { return m2L(($title['ar'] ?? '') ?: ($title['en'] ?? ''), ($title['en'] ?? '') ?: ($title['ar'] ?? '')); }

function sitePair(string $name): array { return ['ar' => field($name . '_ar'), 'en' => field($name . '_en')]; }

/** @return array{notice?: string, to?: array, at?: string, preview?: array, switch?: array} */
function siteAction(PDO $db, array $user, string $action): array
{
    if (!siteEnabled()) throw new InvalidArgumentException(m2L('تحرير الموقع غير مفعّل على هذا الخادم.', 'Website editing is not turned on on this server.'));
    siteTables($db);
    $id = field('record') === '' ? 'home' : field('record');
    $revision = static fn (): int => integer(field('rev'), 0, 2100000000);
    $block = field('block');
    $saved = m2L('حُفظت المسودة. لم يتغير شيء عند الزوار.', 'Draft saved. Nothing changed for visitors.');
    switch ($action) {
        case 'site_page_new':
            $new = siteCreate($db, $user, strtolower(field('slug')), field('template'), field('copy'));
            return ['notice' => m2L('أُنشئت مسودة الصفحة. لا يراها أحد غيرك حتى تنشرها.', 'The page’s draft was made. Nobody else sees it until you publish it.'), 'to' => ['record' => $new['id']]];
        case 'site_page_delete':
            siteDiscard($db, $user, $id, $revision());
            return ['notice' => m2L('حُذفت المسودة.', 'The draft was deleted.'), 'to' => ['record' => 'pages']];
        case 'site_downloads_save':
            siteEdit($db, $user, 'downloads', $revision(), static fn (): array => ['play' => field('play') !== '']);
            return ['notice' => $saved, 'to' => ['record' => 'downloads']];
        case 'site_page_save':
            $doc = siteRecord($db, $id)['draft'];
            $source = sitePictureFrom($db, field('share'), sitePictureChoices($db, $doc));
            $share = $source === ($doc['share']['source'] ?? null) ? $doc['share'] ?? null : siteMakeShare($source);
            siteEdit($db, $user, $id, $revision(), static fn (array $doc): array => ['title' => sitePair('title'), 'description' => sitePair('description'), 'share' => $share] + ($id === 'home' ? [] : ['slug' => strtolower(field('slug')), 'locales' => array_values(array_filter(['ar', 'en'], static fn (string $l): bool => field('locale_' . $l) !== ''))]) + $doc);
            return ['notice' => $saved, 'to' => ['record' => $id]];
        case 'site_block_add':
            $new = siteBlockNew(field('type'));
            siteEdit($db, $user, $id, $revision(), static fn (array $doc): array => ['blocks' => [...$doc['blocks'], $new]] + $doc);
            return ['notice' => m2L('أُضيف القسم في آخر الصفحة. املأه ثم احفظ.', 'The section was added at the end. Fill it in, then save.'), 'to' => ['record' => $id, 'block' => $new['id']], 'at' => 'site-block'];
        case 'site_block_save':
            siteEdit($db, $user, $id, $revision(), static fn (array $doc): array => siteBlockChange($doc, $block, static fn (array $b): array => siteBlockPosted($db, $b, $doc)));
            return ['notice' => $saved, 'to' => ['record' => $id, 'block' => $block], 'at' => 'site-block'];
        case 'site_block_do':
            $do = field('do');
            siteEdit($db, $user, $id, $revision(), static fn (array $doc): array => match ($do) {
                'up', 'down' => ['blocks' => siteMove($doc['blocks'], $block, $do === 'up' ? -1 : 1)] + $doc,
                'hide', 'show' => siteBlockChange($doc, $block, static fn (array $b): array => ['hidden' => $do === 'hide'] + $b),
                'remove' => siteBlockChange($doc, $block, static fn (): ?array => null),
                default => throw new InvalidArgumentException(m2L('الإجراء غير متاح.', 'This action is not available.')),
            });
            return ['notice' => $saved, 'to' => ['record' => $id], 'at' => $do === 'remove' ? 'site-blocks' : 'block-' . $block];
        case 'site_menu_save':
            siteEdit($db, $user, 'menus', $revision(), static fn (): array => siteMenusPosted());
            return ['notice' => $saved, 'to' => ['record' => 'menus']];
        case 'site_identity_save':
            $made = siteIdentityPosted($db, siteRecord($db, 'identity')['draft']);
            siteEdit($db, $user, 'identity', $revision(), static fn (): array => $made);
            return ['notice' => m2L('حُفظت المسودة وصُنعت المقاسات. لم يتغير شيء عند الزوار.', 'Draft saved and the sizes were made. Nothing changed for visitors.'), 'to' => ['record' => 'identity']];
        case 'site_help_save': case 'site_contact_save': case 'site_legal_save':
            $kind = substr($action, 5, -5);
            if (siteKind($id) !== $kind) throw new InvalidArgumentException(m2L('هذا الجزء من الموقع غير موجود.', 'There is no such part of the website.'));
            siteEdit($db, $user, $id, $revision(), static fn (array $doc): array => siteContentPosted($kind, $doc));
            return ['notice' => $saved, 'to' => ['record' => $id]];
        case 'site_question_save':
            siteEdit($db, $user, 'help', $revision(), static fn (array $doc): array => siteQuestionPosted($doc, field('question')));
            return ['notice' => $saved, 'to' => ['record' => 'help'], 'at' => 'site-questions'];
        case 'site_question_do':
            [$q, $do] = [field('question'), field('do')];
            siteEdit($db, $user, 'help', $revision(), static fn (array $doc): array => match ($do) {
                'up', 'down' => siteQuestionMove($doc, $q, $do === 'up' ? -1 : 1),
                'hide', 'show' => siteQuestionChange($doc, $q, static fn (array $x): array => ['hidden' => $do === 'hide'] + $x),
                'remove' => siteQuestionChange($doc, $q, static fn (): ?array => null),
                default => throw new InvalidArgumentException(m2L('الإجراء غير متاح.', 'This action is not available.')),
            });
            return ['notice' => $saved, 'to' => ['record' => 'help'], 'at' => $do === 'remove' ? 'site-questions' : $q];
        case 'site_search_page': case 'site_search_articles': case 'site_search_save':
            siteEdit($db, $user, 'search', $revision(), static fn (array $doc): array => siteSearchPosted($db, $action, $doc));
            return ['notice' => $saved, 'to' => ['record' => 'search', 'page' => $action === 'site_search_page' ? field('page') : ''], 'at' => $action === 'site_search_articles' ? 'site-articles' : null];
        case 'site_legal_approve':
            if (siteKind($id) !== 'legal') throw new InvalidArgumentException(m2L('هذا الجزء ليس نصًا قانونيًا.', 'This part is not a legal text.'));
            $mode = field('mode') === 'withdraw' ? 'withdraw' : 'publish';
            if (field('legal_ok') === '') throw new InvalidArgumentException(m2L('علّم على إقرار الاعتماد أولًا. لم يتغير شيء.', 'Tick the approval statement first. Nothing was changed.'));
            $done = siteConfirm($db, $user, $id, $mode, field('m4_token'));
            return ['notice' => $mode === 'withdraw' ? m2L('سُحبت النسخة. بقيت في السجل مع من سحبها ومتى.', 'The version was withdrawn. It stays in the record, with who withdrew it and when.')
                : ($done['after']['effective'] > Madar\PublicWeb\Legal::today() ? m2L('اعتُمدت. الإعلان عنها يظهر الآن، وتسري وحدها في يومها.', 'Approved. It is announced now, and takes effect by itself on its day.') : m2L('اعتُمدت وهي سارية الآن.', 'Approved, and in effect now.')), 'to' => ['record' => $id]];
        case 'site_restore':
            siteRestore($db, $user, $id, $revision(), integer(field('version'), 0, 2100000000));
            if (siteKind($id) === 'legal') return ['notice' => m2L('نُسخ النص إلى المسودة. اكتب تاريخ سريان ومرجعًا جديدين ثم راجع الاعتماد.', 'The text was copied to the draft. Write a new effective date and reference, then review the approval.'), 'to' => ['record' => $id]];
            return ['notice' => m2L('عادت النسخة إلى المسودة. عاينها ثم انشرها ليراها الزوار.', 'The version is back in the draft. Preview it, then publish it for visitors.'), 'to' => ['record' => $id]];
        case 'site_preview': return ['preview' => sitePreview($db, $user, $id, field('mode') === 'withdraw' ? 'withdraw' : 'publish', null, siteWhenPosted())];
        case 'site_publish':
            if (siteKind($id) === 'legal') throw new InvalidArgumentException(m2L('النص القانوني يُعتمد من صفحته، لا من النشر العادي.', 'A legal text is approved from its own page, not by ordinary publishing.'));
            $mode = field('mode') === 'withdraw' ? 'withdraw' : 'publish';
            $done = siteConfirm($db, $user, $id, $mode, field('m4_token'), null, siteWhenPosted());
            if (isset($done['job'])) return ['notice' => m2L('حُدد الموعد: ', 'Scheduled: ') . publicationWhen($done['when']['start']['at']) . '. ' . m2L('لم يتغير شيء عند الزوار الآن.', 'Nothing changed for visitors now.'), 'to' => ['record' => $id]];
            return ['notice' => $mode === 'withdraw' ? m2L('سُحب من الموقع. النسخ محفوظة.', 'Withdrawn from the website. Its versions are kept.') : m2L('نُشر. يظهر للزائر عند أول زيارة أو تحديث للصفحة.', 'Published. A visitor sees it at the next visit or refresh.')
                . (siteIsOn() ? '' : ' ' . m2L('الموقع نفسه ما زال متوقفًا.', 'The website itself is still off.')), 'to' => ['record' => $id]];
        case 'site_switch_preview': return ['switch' => siteSwitchPreview($db, $user, field('on') === '1')];
        case 'site_switch':
            siteSwitch($db, $user, field('on') === '1', field('m4_token'));
            return ['notice' => field('on') === '1' ? m2L('الموقع يعمل الآن على /ar/ و/en/، والعنوان الرئيسي يفتح صفحة التعريف.', 'The website is on at /ar/ and /en/, and the main address opens it.') : m2L('توقف الموقع، وعادت كل العناوين إلى التطبيق.', 'The website is off, and every address is the app’s again.')];
        default:
            siteActor($user);
            siteWrite(siteProjection($db));
            return ['notice' => m2L('كُتب ملف الموقع من النسخ المنشورة نفسها.', 'The website’s file was written again from the same published versions.')];
    }
}

/** The time the page was asked to go out at, or null: now. */
function siteWhenPosted(): ?array { return field('timed') === '' ? null : ['start' => field('start'), 'end' => field('end')]; }

/** The posted form on top of the saved section. siteShape checks every rule again when the draft is saved. */
function siteBlockPosted(PDO $db, array $b, array $doc): array
{
    $rule = SITE_BLOCKS[$b['type']];
    $rows = static fn (string $name): array => is_array($_POST[$name] ?? null) ? $_POST[$name] : [];
    $text = static fn (mixed $v): string => is_string($v) ? $v : '';
    $pair = static fn (array $r, string $name): array => ['ar' => $text($r[$name . '_ar'] ?? ''), 'en' => $text($r[$name . '_en'] ?? '')];
    $known = sitePictureChoices($db, $doc);
    foreach (array_keys($rule['fields']) as $f) $b[$f] = sitePair($f);
    if ($rule['image'] ?? false) { $b['image'] = sitePictureFrom($db, field('image'), $known); $b['alt'] = sitePair('alt'); }
    if ($rule['buttons'] ?? false) {
        $b['buttons'] = [];
        foreach ($rows('button') as $r) if (is_array($r) && ($r['drop'] ?? '') === '') $b['buttons'][] = ['label' => $pair($r, 'label'), 'target' => siteTargetPosted($r)];
    }
    if (isset($rule['items'])) {
        $items = [];
        foreach (array_values($rows('item')) as $i => $r) {
            if (!is_array($r) || ($r['drop'] ?? '') !== '') continue;
            $one = ['id' => $text($r['id'] ?? ''), 'title' => $pair($r, 'title'), 'text' => $pair($r, 'text')];
            if ($rule['items']['image'] ?? false) $one += ['image' => sitePictureFrom($db, $text($r['image'] ?? ''), $known), 'alt' => $pair($r, 'alt')];
            if ($rule['items']['target'] ?? false) $one['target'] = siteTargetPosted($r);
            // The empty row at the end is only an invitation.
            if (trim(implode('', [...$one['title'], ...$one['text']])) === '' && ($one['image'] ?? null) === null && ($one['target'] ?? '') === '') continue;
            $items[] = ['order' => (int) $text($r['order'] ?? '') ?: $i + 1, 'row' => $one];
        }
        usort($items, static fn (array $a, array $c): int => $a['order'] <=> $c['order']);
        $b['items'] = array_column($items, 'row');
    }
    if ($b['type'] === 'academy') $b['subjects'] = field('subjects') !== '';
    if ($b['type'] === 'shared') { $b['source'] = field('source'); $b['limit'] = (int) field('limit'); }
    return $b;
}

function siteMenusPosted(): array
{
    $out = [];
    foreach (array_keys(SITE_MENUS) as $menu) {
        $rows = [];
        foreach (array_values(is_array($_POST[$menu] ?? null) ? $_POST[$menu] : []) as $i => $r) {
            if (!is_array($r) || ($r['drop'] ?? '') !== '') continue;
            $target = siteTargetPosted($r);
            $label = ['ar' => is_string($r['label_ar'] ?? null) ? $r['label_ar'] : '', 'en' => is_string($r['label_en'] ?? null) ? $r['label_en'] : ''];
            if ($target === '' && trim(implode('', $label)) === '') continue;
            $rows[] = ['order' => (int) (is_string($r['order'] ?? null) ? $r['order'] : '') ?: $i + 1, 'row' => ['id' => $r['id'] ?? '', 'target' => $target, 'label' => $label, 'style' => ($r['button'] ?? '') !== '' ? 'button' : 'link', 'hidden' => ($r['hidden'] ?? '') !== '']];
        }
        usort($rows, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        $out[$menu] = array_column($rows, 'row');
    }
    return $out;
}

/** A destination of the list, or the address typed beside it. */
function siteTargetPosted(array $r): string
{
    $url = is_string($r['url'] ?? null) ? trim($r['url']) : '';
    return $url !== '' ? $url : (is_string($r['target'] ?? null) ? $r['target'] : '');
}

/** The pictures of the media centre, with those this page already uses first. The same list and rules as the campaigns'. */
function sitePictureChoices(PDO $db, array $doc): array
{
    $now = [];
    $used = [...array_values(array_filter(array_map(static fn (string $k): ?array => $doc[$k]['source'] ?? null, ['logoLight', 'logoDark', 'icon', 'share']))), ...array_column(sitePictures(['blocks' => $doc['blocks'] ?? []]), 0)];
    foreach ($used as $image) $now[] = ['place' => 'block:site', 'crop' => null, 'ref' => ['kind' => 'https', 'url' => 'https://' . MEDIA_SITE_HOST . $image['path'], 'sha256' => $image['sha256']]];
    $out = array_filter(campaignPictureChoices($db, $now, m2L('في هذه الصفحة', 'On this page')), static fn (string $k): bool => !str_starts_with($k, 'bundled:'), ARRAY_FILTER_USE_KEY);
    $title = $db->prepare("SELECT a.title FROM media_assets a JOIN media_versions v ON v.asset_id = a.id WHERE v.sha256 = ? AND a.title <> '' ORDER BY a.store = 'files' DESC LIMIT 1");
    foreach ($out as $k => $c) if (str_starts_with($k, 'url:')) { $title->execute([substr($k, 4)]); $out[$k]['label'] = mb_strimwidth((string) $title->fetchColumn(), 0, 60, '…') ?: m2L('صورة ', 'Picture ') . substr($k, 4, 8); }
    return $out;
}

function sitePictureRef(?array $image): ?array { return $image === null ? null : ['kind' => 'https', 'url' => 'https://' . MEDIA_SITE_HOST . $image['path'], 'sha256' => $image['sha256']]; }

/** The chosen picture with its size. One of the media centre gets its fixed public address when it is first used. */
function sitePictureFrom(PDO $db, string $value, array $known): ?array
{
    $ref = campaignPictureFrom($db, $value, $known);
    if ($ref === null) return null;
    $path = (string) parse_url($ref['url'], PHP_URL_PATH);
    $size = is_file(ROOT . $path) ? @getimagesize(ROOT . $path) : false;
    if ($size === false) throw new InvalidArgumentException(m2L('الصورة غير موجودة على الخادم.', 'The picture is not on the server.'));
    return ['path' => $path, 'sha256' => $ref['sha256'], 'width' => $size[0], 'height' => $size[1]];
}

// ---- Fields --------------------------------------------------------------------------------------------------------------------------------

/** One text in both languages, side by side. */
function sitePairFields(string $name, string $label, array $value, int $max, bool $long = false, string $hint = ''): void
{
    foreach (['ar' => ['عربي', 'Arabic', 'rtl'], 'en' => ['إنجليزي', 'English', 'ltr']] as $l => $n) {
        $field = str_ends_with($name, ']') ? substr($name, 0, -1) . "_{$l}]" : "{$name}_{$l}";
        ?><label><?= e($label . ' — ' . m2L($n[0], $n[1])) ?> <?php if ($long): ?><textarea name="<?= e($field) ?>" rows="<?= $max > 1000 ? 8 : 3 ?>" maxlength="<?= $max ?>" dir="<?= $n[2] ?>" lang="<?= $l ?>"><?= e("\n" . $value[$l]) ?></textarea><?php else: ?><input name="<?= e($field) ?>" value="<?= e($value[$l]) ?>" maxlength="<?= $max ?>" dir="<?= $n[2] ?>" lang="<?= $l ?>"><?php endif; ?><?php if ($hint !== ''): ?><small><?= e($hint) ?></small><?php endif; ?></label><?php
    }
}

function siteTargetFields(PDO $db, string $name, string $now): void
{
    $own = str_starts_with($now, 'https://') ? $now : '';
    $groups = [m2L('شاشات التطبيق', 'Screens of the app') => [], m2L('الموقع', 'The website') => []];
    foreach (SITE_ROUTE_NAMES as $route => $n) $groups[m2L('شاشات التطبيق', 'Screens of the app')]['app:' . $route] = m2L(...$n);
    foreach (SITE_FIXED_NAMES as $path => $n) $groups[m2L('الموقع', 'The website')]['site:' . $path] = m2L(...$n);
    $live = array_filter(siteLive($db), static fn (string $id): bool => siteKind($id) === 'page', ARRAY_FILTER_USE_KEY);
    foreach ($live as $id => $r) $groups[m2L('الموقع', 'The website')]['page:' . $id] = siteTitle($r['body']['title']) . ($id === 'home' ? ' (' . siteRecordName('home') . ')' : '');
    foreach (sitePages($db) as $id => $r) if (!isset($live[$id])) $groups[m2L('الموقع', 'The website')]['page:' . $id] = siteRecordName($id, $r['draft']) . ' — ' . m2L('غير منشورة', 'not published');
    $known = array_merge(...array_values($groups));
    ?><label><?= e(m2L('يفتح', 'Opens')) ?> <select name="<?= e($name) ?>[target]"><option value=""><?= e(m2L('— لا شيء —', '— nothing —')) ?></option>
      <?php if ($now !== '' && $own === '' && !isset($known[$now])): ?><option value="<?= e($now) ?>" selected><?= e($now) ?></option><?php endif; ?>
      <?php foreach ($groups as $g => $rows): ?><optgroup label="<?= e($g) ?>"><?php foreach ($rows as $v => $label): ?><option value="<?= e($v) ?>" <?= $v === $now ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
    <label><?= e(m2L('أو عنوان https كامل', 'Or a full https address')) ?> <input name="<?= e($name) ?>[url]" value="<?= e($own) ?>" dir="ltr" inputmode="url" maxlength="500"></label><?php
}

function siteBlockLabel(array $b): string
{
    $title = siteTitle($b['title']);
    return m2L(...SITE_BLOCKS[$b['type']]['name']) . ($title === '' ? '' : ': ' . $title);
}

// ---- The page ------------------------------------------------------------------------------------------------------------------------------

function siteAdminView(PDO $db, array $user, ?array $result = null): void
{
    if (!siteEnabled()) { ?><section class="panel"><p><?= e(m2L('تحرير الموقع غير مفعّل على هذا الخادم بعد. يُشغّل عند إطلاق المرحلة السادسة.', 'Website editing is not turned on on this server yet. It is turned on when milestone six is released.')) ?></p></section><?php return; }
    siteTables($db);
    $get = static fn (string $name): string => is_string($_GET[$name] ?? null) ? substr($_GET[$name], 0, 60) : '';
    $id = $get('record') === '' ? 'home' : $get('record');
    $list = $id === 'pages';
    if (!$list) try { siteRecord($db, $id); } catch (InvalidArgumentException) { $id = 'home'; }
    if (isset($result['switch'])) siteSwitchView($result['switch']);
    if (isset($result['preview'])) sitePreviewView($db, $result['preview']);
    $live = siteLive($db);
    ?>
    <p class="<?= siteIsOn() ? 'muted' : 'alert warn' ?>" role="status"><?= e(siteIsOn() ? m2L('الموقع يعمل: ', 'The website is on: ') : m2L('الموقع متوقف: الزوار يفتحون التطبيق مباشرة من كل العناوين، وما تنشره هنا ينتظر التشغيل.', 'The website is off: visitors open the app at every address, and what you publish here waits for it to be turned on.')) ?>
      <?php if (siteIsOn()): ?><a href="/ar/" target="_blank" rel="noopener">/ar/</a> · <a href="/en/" target="_blank" rel="noopener">/en/</a><?php endif; ?></p>
    <?php if (!siteServedRight($db)): ?><form method="post" class="alert warn" action="<?= e(siteLink()) ?>"><?php controls('site_rewrite'); ?><p><?= e(m2L('الملف الذي يقرؤه الموقع لا يطابق آخر نشر.', 'The file the website reads does not match the last publication.')) ?></p><button><?= e(m2L('أعد كتابة ملف الموقع', 'Write the website’s file again')) ?></button></form><?php endif; ?>
    <nav class="site-tabs" aria-label="<?= e(m2L('أجزاء الموقع', 'Parts of the website')) ?>"><?php foreach (['home', 'menus'] as $r): $rec = siteRecord($db, $r); $state = siteState($rec, $live[$r] ?? null); ?>
      <a href="<?= e(siteLink(['record' => $r])) ?>" <?= $r === $id ? 'aria-current="page"' : '' ?>><?= e(siteRecordName($r)) ?> <?= siteBadge($state) ?></a><?php endforeach; ?>
      <a href="<?= e(siteLink(['record' => 'pages'])) ?>" <?= $list ? 'aria-current="page"' : (str_starts_with($id, 'p-') ? 'aria-current="true"' : '') ?>><?= e(m2L('الصفحات', 'Pages')) ?> <span class="badge"><?= count(sitePages($db)) ?></span></a>
      <?php foreach (['help', 'contact'] as $r): $rec = siteRecord($db, $r); ?><a href="<?= e(siteLink(['record' => $r])) ?>" <?= $r === $id ? 'aria-current="page"' : '' ?>><?= e(siteRecordName($r)) ?> <?= siteBadge(siteState($rec, $live[$r] ?? null)) ?></a><?php endforeach; ?>
      <a href="<?= e(siteLink(['record' => 'legal-privacy'])) ?>" <?= str_starts_with($id, 'legal-') ? 'aria-current="page"' : '' ?>><?= e(m2L('السياسات', 'Policies')) ?></a>
      <?php foreach (['search', 'downloads', 'identity'] as $r): $rec = siteRecord($db, $r); ?><a href="<?= e(siteLink(['record' => $r])) ?>" <?= $r === $id ? 'aria-current="page"' : '' ?>><?= e(siteRecordName($r)) ?> <?= siteBadge(siteState($rec, $live[$r] ?? null)) ?></a><?php endforeach; ?></nav>
    <?php
    if ($list) { sitePagesView($db, $live); siteSwitchPanel($live); return; }
    $record = siteRecord($db, $id);
    if (str_starts_with($id, 'p-')) { ?><h2><bdi><?= e(siteRecordName($id, $record['draft'])) ?></bdi></h2><?php }
    if ($record['kind'] === 'legal') { siteLegalView($db, $record); siteSwitchPanel($live); return; }
    sitePublishPanel($db, $record, $live[$id] ?? null);
    match ($record['kind']) { 'menus' => siteMenusView($db, $record), 'downloads' => siteDownloadsView($db, $record), 'identity' => siteIdentityView($db, $record), 'help' => siteHelpView($db, $record, $get('question'), $get('find')), 'contact' => siteContactView($db, $record), 'search' => siteSearchView($db, $record, $get('page')), default => sitePageView($db, $record, $get('block')) };
    siteHistoryView($db, $record, $live[$id] ?? null);
    siteSwitchPanel($live);
}

/** live: readers have the draft · changed: they have an older one · draft: never published */
function siteState(array $record, ?array $live): string { return $live === null ? 'draft' : (m4PreviewCanonical($live['body']) === m4PreviewCanonical($record['draft']) ? 'live' : 'changed'); }

function siteBadge(string $state): string
{
    [$tone, $ar, $en] = ['live' => ['published', 'منشور', 'Published'], 'changed' => ['warn', 'تعديلات لم تُنشر', 'Changes not published'], 'draft' => ['', 'مسودة', 'Draft']][$state];
    return '<span class="badge ' . $tone . '">' . e(m2L($ar, $en)) . '</span>';
}

function sitePublishPanel(PDO $db, array $record, ?array $live): void
{
    $state = siteState($record, $live);
    $job = siteJob($db, $record['id']);
    $timed = field('timed') !== '';
    ?><section class="panel site-publish"><p><?= siteBadge($state) ?> <?= e($live === null ? m2L('لم يُنشر بعد. ما تراه هنا اقتراح للبداية، عدّله كما تريد.', 'Not published yet. What you see is a starting proposal; change it as you like.') : m2L('آخر نشر: ', 'Last published: ') . publicationWhen($live['at'])) ?></p>
      <?php $slug = SITE_TEXT_PAGES[$record['id']] ?? $live['body']['slug'] ?? null; if ($live !== null && $slug !== null): foreach ($live['body']['locales'] ?? ['ar', 'en'] as $l): $path = Madar\PublicWeb\Site::path($slug, $l); ?><p><?php if (siteIsOn()): ?><a href="<?= e($path) ?>" target="_blank" rel="noopener"><bdi dir="ltr"><?= e($path) ?></bdi></a><?php else: ?><bdi dir="ltr"><?= e($path) ?></bdi><?php endif; ?></p><?php endforeach; endif; ?>
      <?php if ($job !== null): ?><p class="alert warn"><?= e(($job['status'] === 'live' ? m2L('تُعرض الآن بموعد ينتهي: ', 'Showing on a schedule that ends: ') . publicationWhen((int) $job['end_at']) : m2L('تُنشر في موعد: ', 'Goes out on a schedule: ') . publicationWhen((int) $job['start_at']))) ?> <a href="./?section=publication#<?= e($job['id']) ?>"><?= e(m2L('مواعيد النشر', 'Schedules')) ?></a></p><?php endif; ?>
      <?php if ($state !== 'live' && $job === null): ?><form method="post" action="<?= e(siteLink(['record' => $record['id']])) ?>#confirm-action"><?php controls('site_preview'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><button class="primary"><?= e(m2L('عاين قبل النشر', 'Preview before publishing')) ?></button></form>
      <?php if ($record['kind'] === 'page'): ?><details<?= $timed ? ' open' : '' ?>><summary><?= e(m2L('انشر في موعد', 'Publish at a time')) ?></summary><form method="post" class="pub-form" action="<?= e(siteLink(['record' => $record['id']])) ?>#confirm-action"><?php controls('site_preview'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="timed" value="1">
        <label><?= e(m2L('البداية بتوقيت القاهرة', 'Start, Cairo time')) ?> <input type="datetime-local" name="start" value="<?= e(field('start')) ?>" min="<?= e(publicationLocal(time())) ?>" required></label>
        <label><?= e(m2L('النهاية بتوقيت القاهرة', 'End, Cairo time')) ?> <input type="datetime-local" name="end" value="<?= e(field('end')) ?>"> <small><?= e(m2L('فارغ: تبقى منشورة. عند النهاية يعود ما كان قبلها.', 'Empty: it stays published. At the end, what was there before comes back.')) ?></small></label>
        <button><?= e(m2L('عاين الموعد', 'Preview the schedule')) ?></button></form></details><?php endif; endif; ?>
      <?php if ($live !== null && $record['kind'] === 'identity'): ?><form method="post" action="<?= e(siteLink(['record' => $record['id']])) ?>#confirm-action"><?php controls('site_preview'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="mode" value="withdraw"><button class="quiet"><?= e(m2L('ارجع إلى الهوية الأصلية', 'Go back to the built identity')) ?></button></form><?php endif; ?>
      <?php if ($live !== null && $job === null && (str_starts_with($record['id'], 'p-') || isset(SITE_TEXT_PAGES[$record['id']]))): ?><form method="post" action="<?= e(siteLink(['record' => $record['id']])) ?>#confirm-action"><?php controls('site_preview'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="mode" value="withdraw"><button class="quiet"><?= e(m2L('راجع سحبها من الموقع', 'Review withdrawing it')) ?></button></form><?php endif; ?></section><?php
}

/** Every page the owner made, and the way to begin another. */
function sitePagesView(PDO $db, array $live): void
{
    $pages = sitePages($db);
    $typed = field('action') === 'site_page_new';
    ?>
    <section class="panel"><h2><?= e(m2L('صفحات الموقع', 'Pages of the website')) ?></h2>
      <?php if ($pages === []): ?><p class="muted"><?= e(m2L('لا توجد صفحات غير الرئيسية بعد. ابدأ واحدة من الأسفل.', 'There are no pages besides Home yet. Begin one below.')) ?></p><?php endif; ?>
      <ul class="pub-list"><?php foreach ($pages as $id => $r): $slug = $r['draft']['slug']; ?><li><div><p><a href="<?= e(siteLink(['record' => $id])) ?>"><strong><bdi><?= e(siteRecordName($id, $r['draft'])) ?></bdi></strong></a> <?= siteBadge(siteState($r, $live[$id] ?? null)) ?></p>
          <p class="muted"><bdi dir="ltr"><?= e($slug === '' ? '—' : implode(' · ', array_map(static fn (string $l): string => Madar\PublicWeb\Site::path($slug, $l), $r['draft']['locales']))) ?></bdi></p></div>
        <div class="pub-buttons"><a class="button quiet" href="<?= e(siteLink(['record' => $id])) ?>"><?= e(m2L('افتح', 'Open')) ?></a>
          <?php if (siteVersions($db, $id, 1) === []): ?><form method="post" action="<?= e(siteLink(['record' => 'pages'])) ?>"><?php controls('site_page_delete'); ?><input type="hidden" name="record" value="<?= e($id) ?>"><input type="hidden" name="rev" value="<?= $r['revision'] ?>"><button class="quiet"><?= e(m2L('احذف المسودة', 'Delete the draft')) ?></button></form><?php endif; ?></div></li><?php endforeach; ?></ul></section>
    <section class="panel"><h2><?= e(m2L('صفحة جديدة', 'New page')) ?></h2>
      <form method="post" class="pub-form" action="<?= e(siteLink(['record' => 'pages'])) ?>"><?php controls('site_page_new'); ?>
        <label><?= e(m2L('تبدأ من', 'Begins as')) ?> <select name="template"><?php foreach (SITE_TEMPLATES as $t => $n): ?><option value="<?= e($t) ?>" <?= field('template') === $t ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label>
        <label><?= e(m2L('أو نسخة من', 'Or a copy of')) ?> <select name="copy"><option value=""><?= e(m2L('— لا شيء —', '— nothing —')) ?></option><option value="home" <?= field('copy') === 'home' ? 'selected' : '' ?>><?= e(siteRecordName('home')) ?></option><?php foreach ($pages as $id => $r): ?><option value="<?= e($id) ?>" <?= field('copy') === $id ? 'selected' : '' ?>><?= e(siteRecordName($id, $r['draft'])) ?></option><?php endforeach; ?></select></label>
        <?php siteSlugField($typed ? field('slug') : ''); ?>
        <button class="primary"><?= e(m2L('أنشئ المسودة', 'Make the draft')) ?></button></form></section>
    <?php
}

function siteSlugField(string $now): void
{
    ?><label><?= e(m2L('عنوان الصفحة في الرابط', 'The page’s address')) ?> <input name="slug" value="<?= e($now) ?>" dir="ltr" maxlength="60" pattern="[A-Za-z][A-Za-z0-9]*(-[A-Za-z0-9]+)*" autocapitalize="none" spellcheck="false" placeholder="academy"> <small><?= e(m2L('حروف إنجليزية وأرقام وشرطة. العنوان academy يفتح على /ar/academy/ و/en/academy/. لو غيّرته بعد النشر، القديم يحوّل إلى الجديد وحده.', 'English letters, digits and dashes. The address academy opens at /ar/academy/ and /en/academy/. If you change it after publishing, the old one leads to the new one by itself.')) ?></small></label><?php
}

/** Where people may get the app. Only the public page on Google Play can be turned on; the test versions are listed so that it is clear they are not offered. */
function siteDownloadsView(PDO $db, array $record): void
{
    $dev = null;
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'app_releases'")->fetchColumn() !== false) {
        $dev = $db->query("SELECT name FROM app_releases WHERE channel = 'dev' AND published = 1 ORDER BY code DESC LIMIT 1")->fetchColumn();
    }
    $web = @json_decode((string) @file_get_contents(ROOT . '/web-app/version.json'), true)['version'] ?? null;
    $play = field('action') === 'site_downloads_save' ? field('play') !== '' : $record['draft']['play'];
    $link = Madar\PublicWeb\Site::PLAY;
    $rows = [
        [m2L('Google Play للجميع', 'Google Play, for everyone'), 'Android', m2L('يعرضه Google Play نفسه', 'Shown by Google Play itself'), $record['draft']['play'] ? m2L('زر التنزيل، بعد نشر هذه المسودة', 'The download button, once this draft is published') : m2L('«قريبًا على Google Play»', '“Soon on Google Play”')],
        [m2L('من المتصفح', 'In the browser'), m2L('كل الأجهزة', 'Every device'), $web ?? m2L('غير معروف', 'Unknown'), m2L('زر «افتح من المتصفح» دائمًا', 'The “Open in the browser” button, always')],
        [m2L('الاختبار المغلق على Play', 'Closed testing on Play'), 'Android', m2L('من Play Console', 'In the Play Console'), m2L('لا يظهر أبدًا', 'Never shown')],
        [m2L('نسخة Dev', 'The Dev version'), 'Android', $dev === null || $dev === false ? m2L('غير معروف', 'Unknown') : (string) $dev, m2L('لا تظهر أبدًا', 'Never shown')],
    ];
    ?>
    <section class="panel"><h2><?= e(m2L('من أين يحصل الناس على التطبيق؟', 'Where do people get the app?')) ?></h2>
      <div class="table-wrap site-table"><table><thead><tr><th><?= e(m2L('القناة', 'Channel')) ?></th><th><?= e(m2L('المنصة', 'Platform')) ?></th><th><?= e(m2L('الإصدار', 'Version')) ?></th><th><?= e(m2L('ما يراه الزائر', 'What visitors see')) ?></th></tr></thead><tbody><?php foreach ($rows as $r): ?><tr><?php foreach ($r as $c): ?><td><bdi><?= e($c) ?></bdi></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
      <form method="post" class="pub-form" action="<?= e(siteLink(['record' => 'downloads'])) ?>"><?php controls('site_downloads_save'); ?><input type="hidden" name="record" value="downloads"><input type="hidden" name="rev" value="<?= $record['revision'] ?>">
        <label class="check alone"><input type="checkbox" name="play" value="1" <?= $play ? 'checked' : '' ?>> <?= e(m2L('التطبيق مفتوح للجميع على Google Play', 'The app is open to everyone on Google Play')) ?></label>
        <p class="muted alone"><?= e(m2L('قبل أن تختارها، افتح هذا الرابط من هاتف غير مشترك في الاختبار، وتأكد أن زر التثبيت يظهر. لوحة التحكم لا تستطيع التأكد بدلًا منك: ', 'Before you choose it, open this link on a phone that is not in the test, and see that the install button is there. The dashboard cannot check it for you: ')) ?><a href="<?= e($link) ?>" target="_blank" rel="noopener noreferrer"><bdi dir="ltr"><?= e($link) ?></bdi></a></p>
        <button><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php
}

function sitePageView(PDO $db, array $record, string $block): void
{
    $doc = $record['draft'];
    $posted = field('action') === 'site_page_save';
    $action = siteLink(['record' => $record['id']]);
    $hidden = static function () use ($record): void { ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="rev" value="<?= $record['revision'] ?>"><?php };
    ?>
    <section class="panel"><h2><?= e(m2L('الصفحة في المتصفح والبحث', 'The page in the browser and in search')) ?></h2>
      <form method="post" class="pub-form" action="<?= e($action) ?>"><?php controls('site_page_save'); $hidden(); ?>
        <?php if ($record['id'] !== 'home'): siteSlugField($posted ? field('slug') : $doc['slug']); ?><fieldset><legend><?= e(m2L('لغات الصفحة', 'The page’s languages')) ?></legend><?php foreach (['ar' => m2L('العربية', 'Arabic'), 'en' => m2L('الإنجليزية', 'English')] as $l => $n): ?><label class="check"><input type="checkbox" name="locale_<?= $l ?>" value="1" <?= ($posted ? field('locale_' . $l) !== '' : in_array($l, $doc['locales'], true)) ? 'checked' : '' ?>> <?= e($n) ?></label> <?php endforeach; ?></fieldset><?php endif; ?>
        <?php sitePairFields('title', m2L('العنوان', 'Title'), $posted ? sitePair('title') : $doc['title'], 80); sitePairFields('description', m2L('الوصف', 'Description'), $posted ? sitePair('description') : $doc['description'], 300, true); ?>
        <label class="alone"><?= e(m2L('صورة المشاركة لهذه الصفحة', 'Share picture for this page')) ?> <?php campaignPictureSelect('share', sitePictureRef($doc['share']['source'] ?? null), sitePictureChoices($db, $doc), m2L('الصورة العامة من صفحة الهوية', 'The general one, from the Identity page')); ?> <small><?= e(m2L('تظهر عند إرسال الرابط في واتساب أو فيسبوك. تُقص إلى 1200×630.', 'Shown when the link is sent in WhatsApp or Facebook. Cut to 1200×630.')) ?></small></label>
        <button><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <section class="panel" id="site-blocks"><h2><?= e(m2L('أقسام الصفحة بترتيب ظهورها', 'The page’s sections, in the order they show')) ?></h2>
      <ol class="site-blocks"><?php foreach ($doc['blocks'] as $i => $b): ?><li id="block-<?= e($b['id']) ?>"<?= $b['id'] === $block ? ' aria-current="true"' : '' ?>>
        <div><strong><?= e(siteBlockLabel($b)) ?></strong><?php if ($b['hidden']): ?> <span class="badge"><?= e(m2L('مخفي', 'Hidden')) ?></span><?php endif; ?></div>
        <form method="post" class="pub-buttons" action="<?= e($action) ?>"><?php controls('site_block_do'); $hidden(); ?><input type="hidden" name="block" value="<?= e($b['id']) ?>">
          <a class="button quiet" href="<?= e(siteLink(['record' => $record['id'], 'block' => $b['id']])) ?>#site-block"><?= e(m2L('عدّل', 'Edit')) ?></a>
          <button class="quiet" name="do" value="up" <?= $i === 0 ? 'disabled' : '' ?>><?= e(m2L('لأعلى', 'Up')) ?></button>
          <button class="quiet" name="do" value="down" <?= $i === count($doc['blocks']) - 1 ? 'disabled' : '' ?>><?= e(m2L('لأسفل', 'Down')) ?></button>
          <button class="quiet" name="do" value="<?= $b['hidden'] ? 'show' : 'hide' ?>"><?= e($b['hidden'] ? m2L('أظهر', 'Show') : m2L('أخفِ', 'Hide')) ?></button>
          <button class="quiet" name="do" value="remove"><?= e(m2L('احذف من المسودة', 'Remove from the draft')) ?></button></form></li><?php endforeach; ?></ol>
      <form method="post" class="row" action="<?= e($action) ?>"><?php controls('site_block_add'); $hidden(); ?>
        <label><?= e(m2L('قسم جديد', 'New section')) ?> <select name="type"><?php foreach (SITE_BLOCKS as $type => $rule): ?><option value="<?= e($type) ?>"><?= e(m2L(...$rule['name'])) ?></option><?php endforeach; ?></select></label>
        <button><?= e(m2L('أضف', 'Add')) ?></button></form></section>
    <?php
    foreach ($doc['blocks'] as $b) if ($b['id'] === $block) siteBlockView($db, $record, $b);
}

function siteBlockView(PDO $db, array $record, array $b): void
{
    $rule = SITE_BLOCKS[$b['type']];
    // A refused save shows what was typed, not what was stored.
    if (field('action') === 'site_block_save' && field('block') === $b['id']) try { $b = siteBlockPosted($db, $b, $record['draft']); } catch (InvalidArgumentException) {}
    $choices = ($rule['image'] ?? false) || ($rule['items']['image'] ?? false) ? sitePictureChoices($db, $record['draft']) : [];
    $ref = sitePictureRef(...);
    $none = m2L('بلا صورة', 'No picture');
    $empty = ['ar' => '', 'en' => ''];
    ?>
    <section class="panel" id="site-block"><h2><?= e(m2L('تعديل: ', 'Editing: ') . siteBlockLabel($b)) ?></h2>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => $record['id'], 'block' => $b['id']])) ?>#site-block"><?php controls('site_block_save'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="rev" value="<?= $record['revision'] ?>"><input type="hidden" name="block" value="<?= e($b['id']) ?>">
        <div class="pub-form"><?php
        $names = ['eyebrow' => m2L('سطر صغير فوق العنوان', 'Small line above the title'), 'title' => m2L('العنوان', 'Title'), 'text' => m2L('النص', 'Text')];
        foreach ($rule['fields'] as $f => $max) sitePairFields($f, $names[$f], $b[$f], $max, $f === 'text', $f === 'text' && $max > 1000 ? m2L('سطر فارغ يبدأ فقرة جديدة.', 'An empty line starts a new paragraph.') : '');
        if ($b['type'] === 'academy'): ?><label class="check alone"><input type="checkbox" name="subjects" value="1" <?= $b['subjects'] ? 'checked' : '' ?>> <?= e(m2L('اعرض مواد كل مستوى', 'Show each level’s subjects')) ?></label><p class="muted alone"><?= e(m2L('الأسماء والترتيب تُقرأ من الأكاديمية المنشورة عند كل زيارة. غيّرها هناك فتتغير هنا.', 'The names and their order are read from the published academy at each visit. Change them there and they change here.')) ?> <a href="./?section=academy"><?= e(m2L('الأكاديمية', 'Academy')) ?></a></p><?php endif;
        if ($b['type'] === 'download'): ?><p class="muted alone"><?= e(m2L('يعرض Google Play والمتصفح حسب ', 'Shows Google Play and the browser as set in ')) ?><a href="<?= e(siteLink(['record' => 'downloads'])) ?>"><?= e(siteRecordName('downloads')) ?></a>.</p><?php endif;
        if ($b['type'] === 'shared'): ?>
          <label><?= e(m2L('ما يُعرض', 'What is shown')) ?> <select name="source"><?php foreach (SITE_SHARED as $k => $n): ?><option value="<?= e($k) ?>" <?= $b['source'] === $k ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select> <small><?= e(m2L('يُقرأ من المنشور في التطبيق وقت الزيارة. تغييره من صفحته يغيّره هنا وفي التطبيق معًا، والقسم يختفي عندما لا يوجد ما يُعرض.', 'Read from what the app has at the moment of the visit. Changing it on its own page changes it here and in the app together, and the section disappears when there is nothing to show.')) ?></small></label>
          <label><?= e(m2L('أقصى عدد', 'At most')) ?> <input type="number" name="limit" min="1" max="12" value="<?= (int) $b['limit'] ?>"></label><?php endif;
        if ($rule['image'] ?? false): ?><label class="alone"><?= e(m2L('الصورة', 'Picture')) ?> <?php campaignPictureSelect('image', $ref($b['image']), $choices, $none); ?></label><?php sitePairFields('alt', m2L('وصف الصورة لمن لا يراها', 'Picture description for those who cannot see it'), $b['alt'], 200, false, m2L('اتركه فارغًا إذا كانت زينة فقط.', 'Leave empty when it is only decoration.')); endif; ?></div>
        <?php if (isset($rule['items'])): foreach ([...$b['items'], ['id' => '', 'title' => $empty, 'text' => $empty, 'image' => null, 'alt' => $empty, 'target' => '']] as $i => $r): $n = "item[$i]"; ?>
        <fieldset><legend><?= e($r['id'] === '' ? m2L('عنصر جديد', 'New item') : m2L('عنصر ', 'Item ') . ($i + 1)) ?></legend><input type="hidden" name="<?= $n ?>[id]" value="<?= e($r['id']) ?>"><div class="pub-form">
          <?php sitePairFields($n . '[title]', $b['type'] === 'faq' ? m2L('السؤال', 'Question') : m2L('العنوان', 'Title'), $r['title'], $rule['items']['title']); sitePairFields($n . '[text]', $b['type'] === 'faq' ? m2L('الجواب', 'Answer') : m2L('النص', 'Text'), $r['text'], $rule['items']['text'], true);
          if ($rule['items']['target'] ?? false) siteTargetFields($db, $n, $r['target']);
          if ($rule['items']['image'] ?? false): ?><label class="alone"><?= e(m2L('الصورة', 'Picture')) ?> <?php campaignPictureSelect($n . '[image]', $ref($r['image']), $choices, $none); ?></label><?php sitePairFields($n . '[alt]', m2L('وصف الصورة', 'Picture description'), $r['alt'], 200); endif; ?>
          <label><?= e(m2L('الترتيب', 'Order')) ?> <input type="number" name="<?= $n ?>[order]" min="1" max="99" value="<?= $i + 1 ?>"></label>
          <?php if ($r['id'] !== ''): ?><label class="check"><input type="checkbox" name="<?= $n ?>[drop]" value="1"> <?= e(m2L('احذف هذا العنصر', 'Remove this item')) ?></label><?php endif; ?></div></fieldset><?php endforeach; endif; ?>
        <?php if ($rule['buttons'] ?? false): foreach (count($b['buttons']) < SITE_MAX_BUTTONS ? [...$b['buttons'], ['label' => $empty, 'target' => '']] : $b['buttons'] as $i => $r): $n = "button[$i]"; ?>
        <fieldset><legend><?= e(isset($b['buttons'][$i]) ? m2L('زر ', 'Button ') . ($i + 1) : m2L('زر جديد', 'New button')) ?></legend><div class="pub-form"><?php sitePairFields($n . '[label]', m2L('نص الزر', 'Button text'), $r['label'], 40); siteTargetFields($db, $n, $r['target']); ?>
          <?php if (isset($b['buttons'][$i])): ?><label class="check"><input type="checkbox" name="<?= $n ?>[drop]" value="1"> <?= e(m2L('احذف هذا الزر', 'Remove this button')) ?></label><?php endif; ?></div></fieldset><?php endforeach; endif; ?>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php
}

// ---- Identity ------------------------------------------------------------------------------------------------------------------------------

/** The posted identity with every size made. A picture and options that did not change keep the files they have. */
function siteIdentityPosted(PDO $db, array $doc): array
{
    $doc += SITE_IDENTITY_START;
    $known = sitePictureChoices($db, $doc);
    $pick = static fn (string $name): ?array => sitePictureFrom($db, field($name), $known);
    $new = ['theme' => siteColor(field('theme')), 'iconBackground' => siteColor(field('icon_background')), 'iconFull' => field('icon_full') !== ''];
    foreach (['light', 'dark'] as $mode) foreach (['background', 'ink'] as $c) $new['loader'][$mode][$c] = siteColor(field("{$mode}_{$c}"));
    foreach (['logoLight', 'logoDark'] as $k) { $s = $pick($k); $new[$k] = $s === ($doc[$k]['source'] ?? null) ? $doc[$k] : siteMakeLogo($s); }
    $s = $pick('icon');
    $new['icon'] = $s === ($doc['icon']['source'] ?? null) && $new['iconFull'] === $doc['iconFull'] && $new['iconBackground'] === $doc['iconBackground'] ? $doc['icon'] : siteMakeIcon($s, $new['iconBackground'], $new['iconFull']);
    $s = $pick('share');
    $new['share'] = $s === ($doc['share']['source'] ?? null) ? $doc['share'] : siteMakeShare($s);
    return $new;
}

function siteIdentityView(PDO $db, array $record): void
{
    $doc = $record['draft'] + SITE_IDENTITY_START;
    $choices = sitePictureChoices($db, $doc);
    $typed = field('action') === 'site_identity_save';
    $colour = static function (string $name, string $label, string $now) use ($typed): void { $v = $typed && preg_match('/^#[0-9A-Fa-f]{6}$/D', field($name)) === 1 ? field($name) : $now; ?><label><?= e($label) ?> <input type="color" name="<?= e($name) ?>" value="<?= e(strtolower($v)) ?>"></label><?php };
    $picture = static function (string $name, string $label, string $hint) use ($doc, $choices): void { ?><label><?= e($label) ?> <?php campaignPictureSelect($name, sitePictureRef($doc[$name]['source'] ?? null), $choices, m2L('الأصلية المدمجة', 'The built one')); ?> <small><?= e($hint) ?></small></label><?php };
    ?>
    <section class="panel"><p class="muted"><?= e(m2L('للموقع وللتطبيق على الويب معًا. تطبيق الهاتف له هويته من «استوديو التصميم» ولا يتغير من هنا. الصور تُرفع في ', 'For the website and the web app together. The phone app has its own identity in the design studio, and does not change from here. Pictures are uploaded in the ')) ?><a href="./?section=media_center"><?= e(m2L('مركز الوسائط', 'media centre')) ?></a>.</p>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => 'identity'])) ?>"><?php controls('site_identity_save'); ?><input type="hidden" name="record" value="identity"><input type="hidden" name="rev" value="<?= $record['revision'] ?>">
        <fieldset><legend><?= e(m2L('الشعار', 'Logo')) ?></legend><div class="pub-form"><?php $picture('logoLight', m2L('للوضع الفاتح', 'For light mode'), m2L('أعلى صفحات الموقع وفي شاشة التحميل. الأفضل PNG بخلفية شفافة.', 'At the top of the website and on the loading screen. Best as a PNG with a clear background.')); $picture('logoDark', m2L('للوضع الداكن', 'For dark mode'), m2L('اتركه ليظهر الشعار الفاتح في الوضعين.', 'Leave it to use the light one in both.')); ?></div></fieldset>
        <fieldset><legend><?= e(m2L('الأيقونة', 'Icon')) ?></legend><div class="pub-form"><?php $picture('icon', m2L('صورة الأيقونة', 'Icon picture'), m2L('مربعة، 512 بكسل على الأقل. تُصنع منها أيقونة المتصفح وأيقونات التثبيت.', 'Square, at least 512 pixels. The tab icon and the install icons are made from it.')); $colour('icon_background', m2L('خلفية الأيقونة', 'Icon background'), $doc['iconBackground']); ?>
          <label class="check"><input type="checkbox" name="icon_full" value="1" <?= ($typed ? field('icon_full') !== '' : $doc['iconFull']) ? 'checked' : '' ?>> <?= e(m2L('الصورة تملأ الأيقونة كلها، ولها خلفيتها', 'The picture fills the whole icon and has its own background')) ?></label></div></fieldset>
        <fieldset><legend><?= e(m2L('المشاركة', 'Sharing')) ?></legend><div class="pub-form"><?php $picture('share', m2L('الصورة العامة', 'The general picture'), m2L('تظهر عند إرسال أي رابط ليست له صورة خاصة. تُقص إلى 1200×630.', 'Shown when a link without its own picture is sent. Cut to 1200×630.')); $colour('theme', m2L('لون شريط المتصفح على الهاتف', 'Browser bar colour on phones'), $doc['theme']); ?></div></fieldset>
        <fieldset><legend><?= e(m2L('شاشة التحميل', 'Loading screen')) ?></legend><div class="pub-form"><?php $colour('light_background', m2L('الخلفية — فاتح', 'Background — light'), $doc['loader']['light']['background']); $colour('light_ink', m2L('الكلام — فاتح', 'Text — light'), $doc['loader']['light']['ink']); $colour('dark_background', m2L('الخلفية — داكن', 'Background — dark'), $doc['loader']['dark']['background']); $colour('dark_ink', m2L('الكلام — داكن', 'Text — dark'), $doc['loader']['dark']['ink']); ?></div>
          <p class="muted"><?= e(m2L('تظهر حتى يفتح التطبيق فقط، ولا تؤخره.', 'It shows only until the app opens, and does not delay it.')) ?></p></fieldset>
        <button class="primary"><?= e(m2L('احفظ المسودة واصنع المقاسات', 'Save the draft and make the sizes')) ?></button></form></section>
    <?php
}

/** Every place the identity shows: the app's own first page, the icons at their sizes, the website, and the share cards. */
function siteIdentityFrames(array $p, bool $after): void
{
    $projection = $after ? $p['projection'] : $p['now'];
    $token = $p['views'][$after ? 'after' : 'before'];
    $shown = $projection['identity'] ?? null;
    $icons = ['favicon' => $shown['favicon']['path'] ?? '/web-app/favicon.png', 'any' => $shown['icons'][0]['path'] ?? '/web-app/icons/Icon-192.png', 'big' => $shown['icons'][1]['path'] ?? '/web-app/icons/Icon-512.png', 'mask' => $shown['maskable'][0]['path'] ?? '/web-app/icons/Icon-maskable-192.png', 'apple' => $shown['apple']['path'] ?? '/web-app/icons/Icon-192.png'];
    $view = static fn (string $look): string => './?site_view=' . $token . '&path=%2Fhome&look=' . $look;
    ?><h4><?= e(m2L('شاشة التحميل', 'Loading screen')) ?></h4><div class="site-frames"><?php foreach ([['phone', 390, 780, 'light', 'هاتف — فاتح', 'Phone — light'], ['phone', 390, 780, 'dark', 'هاتف — داكن', 'Phone — dark'], ['wide', 1280, 1100, 'light', 'كمبيوتر', 'Computer']] as [$class, $w, $h, $look, $ar, $en]): ?>
      <figure class="site-frame site-<?= $class ?>"><figcaption><?= e(m2L($ar, $en)) ?></figcaption><div><iframe src="<?= e($view($look)) ?>" width="<?= $w ?>" height="<?= $h ?>" title="<?= e(m2L('شاشة التحميل: ', 'Loading screen: ') . m2L($ar, $en)) ?>" sandbox="allow-same-origin"></iframe></div></figure><?php endforeach; ?></div>
    <h4><?= e(m2L('الأيقونات', 'Icons')) ?></h4><div class="site-icons">
      <figure><span class="site-tab"><img src="<?= e($icons['favicon']) ?>" width="16" height="16" alt=""> <?= e(m2L('مدار الهدى', 'Madar Al-Huda')) ?></span><figcaption><?= e(m2L('تبويب المتصفح', 'Browser tab')) ?></figcaption></figure>
      <figure><img src="<?= e($icons['mask']) ?>" width="72" height="72" alt="" class="site-circle"><figcaption><?= e(m2L('أندرويد، قص دائري', 'Android, cut to a circle')) ?></figcaption></figure>
      <figure><img src="<?= e($icons['mask']) ?>" width="72" height="72" alt="" class="site-squircle"><figcaption><?= e(m2L('أندرويد، زوايا ناعمة', 'Android, rounded corners')) ?></figcaption></figure>
      <figure><img src="<?= e($icons['apple']) ?>" width="72" height="72" alt="" class="site-squircle"><figcaption><?= e(m2L('آيفون', 'iPhone')) ?></figcaption></figure>
      <figure><img src="<?= e($icons['any']) ?>" width="72" height="72" alt=""><figcaption><?= e(m2L('كمبيوتر', 'Computer')) ?> 192</figcaption></figure>
      <figure><img src="<?= e($icons['big']) ?>" width="128" height="128" alt=""><figcaption><?= e(m2L('عند التثبيت', 'When installing')) ?> 512</figcaption></figure></div>
    <?php siteShareCards($projection, 'home'); ?>
    <h4><?= e(m2L('صفحات الموقع', 'The website’s pages')) ?></h4><?php siteFrames($token);
    ?><p class="muted"><?= e(m2L('من ثبّت الموقع على هاتفه يبقى عنده، ويفتح من المكان نفسه. أيقونته تتغير عندما يراجعها المتصفح، وقد يأخذ ذلك أيامًا.', 'Whoever installed the site keeps it, and it opens at the same place. Its icon changes when the browser checks it, which can take days.')) ?></p><?php
}

/** What a shared link looks like. Drawn here from the same title, description and picture as the page's own tags; no outside service is asked. */
function siteShareCards(array $projection, string $id): void
{
    $page = $projection['pages'][$id] ?? array_intersect_key(siteStart('home'), ['title' => 1, 'description' => 1, 'locales' => 1]);
    // A title or description for search is what a shared link carries too.
    foreach (['title', 'description'] as $f) foreach ($page['locales'] as $l) if (($projection['search'][$id][$f][$l] ?? '') !== '') $page[$f][$l] = $projection['search'][$id][$f][$l];
    $picture = $page['share']['path'] ?? $projection['identity']['share']['path'] ?? null;
    ?><h4><?= e(m2L('الرابط عند إرساله', 'The link when it is sent')) ?></h4><div class="site-cards"><?php foreach ($page['locales'] as $l) foreach (['whatsapp' => ['شبيه بواتساب', 'Like WhatsApp'], 'facebook' => ['شبيه بفيسبوك', 'Like Facebook']] as $kind => $name): ?>
      <figure><figcaption><?= e(m2L(...$name)) ?> · <?= e($l === 'ar' ? m2L('عربي', 'Arabic') : m2L('إنجليزي', 'English')) ?></figcaption><div class="site-card site-<?= $kind ?><?= $picture === null ? ' site-small' : '' ?>" dir="<?= $l === 'ar' ? 'rtl' : 'ltr' ?>" lang="<?= $l ?>"><img src="<?= e($picture ?? '/madar-web/mark.png') ?>" alt=""><div><strong><?= e($page['title'][$l]) ?></strong><p><?= e($page['description'][$l]) ?></p><small dir="ltr"><?= e(MEDIA_SITE_HOST) ?></small></div></div></figure><?php endforeach; ?></div>
    <p class="muted"><?= e(m2L('رسم تقريبي بنفس العنوان والوصف والصورة. واتساب وفيسبوك يحتفظان بنسخة قديمة لروابط أُرسلت من قبل، ولا يمكن تحديثها من هنا.', 'An approximate drawing with the same title, description and picture. WhatsApp and Facebook keep an old copy of links sent before, and it cannot be refreshed from here.')) ?></p><?php
}

function siteMenusView(PDO $db, array $record): void
{
    $doc = field('action') === 'site_menu_save' ? siteMenusPosted() : $record['draft'];
    ?>
    <section class="panel"><p class="muted"><?= e(m2L('هذه قوائم صفحات الموقع. قوائم التطبيق نفسه، على الهاتف وعلى الويب، تتغير من ', 'These are the menus of the website’s pages. The app’s own tabs, on phones and on the web, are changed in ')) ?><a href="./?section=screens"><?= e(m2L('محرر الشاشات', 'the screen editor')) ?></a>. <?= e(m2L('اترك الاسم فارغًا ليأخذ الرابط اسمه المعتاد في كل مكان، أو اكتب اسمًا يظهر في هذه القائمة فقط. الرابط الذي تُسحب صفحته يختفي وحده.', 'Leave the name empty to use the destination’s usual name, or write one that shows in this menu only. A link whose page is withdrawn disappears by itself.')) ?></p>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => 'menus'])) ?>"><?php controls('site_menu_save'); ?><input type="hidden" name="record" value="menus"><input type="hidden" name="rev" value="<?= $record['revision'] ?>">
      <?php foreach (SITE_MENUS as $menu => $name): ?><h2><?= e(m2L(...$name)) ?></h2>
        <?php foreach ([...$doc[$menu], ['id' => '', 'target' => '', 'label' => ['ar' => '', 'en' => ''], 'style' => 'link', 'hidden' => false]] as $i => $r): $n = "{$menu}[$i]"; $usual = $r['target'] === '' ? '' : m2L(...array_values(siteTargetName($r['target'], array_map(static fn (array $l): array => $l['body'], array_filter(siteLive($db), static fn (string $k): bool => siteKind($k) === 'page', ARRAY_FILTER_USE_KEY))))); ?>
        <fieldset><legend><?= e($r['id'] === '' ? m2L('رابط جديد', 'New link') : ($r['label']['ar'] !== '' ? m2L($r['label']['ar'], $r['label']['en'] ?: $r['label']['ar']) : $usual)) ?></legend><input type="hidden" name="<?= $n ?>[id]" value="<?= e($r['id']) ?>"><div class="pub-form">
          <?php siteTargetFields($db, $n, $r['target']); sitePairFields($n . '[label]', m2L('اسم خاص بهذه القائمة', 'A name for this menu only'), $r['label'], 40); ?>
          <label><?= e(m2L('الترتيب', 'Order')) ?> <input type="number" name="<?= $n ?>[order]" min="1" max="99" value="<?= $i + 1 ?>"></label>
          <?php if ($menu === 'header'): ?><label class="check"><input type="checkbox" name="<?= $n ?>[button]" value="1" <?= $r['style'] === 'button' ? 'checked' : '' ?>> <?= e(m2L('اعرضه كزر', 'Show as a button')) ?></label><?php endif; ?>
          <?php if ($r['id'] !== ''): ?><label class="check"><input type="checkbox" name="<?= $n ?>[hidden]" value="1" <?= $r['hidden'] ? 'checked' : '' ?>> <?= e(m2L('أخفه مؤقتًا', 'Hide for now')) ?></label>
          <label class="check"><input type="checkbox" name="<?= $n ?>[drop]" value="1"> <?= e(m2L('احذفه', 'Remove')) ?></label><?php endif; ?></div></fieldset><?php endforeach; endforeach; ?>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php
}

function siteHistoryView(PDO $db, array $record, ?array $live): void
{
    $rows = siteVersions($db, $record['id']);
    if ($rows === []) return;
    ?><details class="panel"><summary><?= e(m2L('النسخ المنشورة', 'Published versions')) ?> (<?= count($rows) ?>)</summary><ul class="pub-list"><?php foreach ($rows as $v): ?><li><div><p><?= e(m2L('نسخة ', 'Version ') . $v['id']) ?><?php if ((int) $v['id'] === ($live['version'] ?? 0)): ?> <span class="badge published"><?= e(m2L('عند الزوار الآن', 'Visitors have it now')) ?></span><?php endif; ?></p><p class="muted"><?= e(publicationWhen((int) $v['created_at'])) ?></p></div>
      <form method="post" action="<?= e(siteLink(['record' => $record['id']])) ?>"><?php controls('site_restore'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="rev" value="<?= $record['revision'] ?>"><input type="hidden" name="version" value="<?= (int) $v['id'] ?>"><button class="quiet"><?= e(m2L('أرجعها إلى المسودة', 'Put it back in the draft')) ?></button></form></li><?php endforeach; ?></ul></details><?php
}

function siteSwitchPanel(array $live): void
{
    $on = siteIsOn();
    ?><section class="panel"><h2><?= e(m2L('تشغيل الموقع', 'Turning the website on')) ?></h2><p><?= e($on ? m2L('إيقافه يعيد كل العناوين إلى التطبيق فورًا، ولا يحذف شيئًا.', 'Turning it off gives every address back to the app at once, and deletes nothing.') : m2L('تشغيله يجعل العنوان الرئيسي يفتح صفحة التعريف. التطبيق يبقى على /home وكل روابطه كما هي.', 'Turning it on makes the main address open the website. The app stays at /home, with all its links as they are.')) ?></p>
      <form method="post" action="<?= e(siteLink()) ?>#confirm-action"><?php controls('site_switch_preview'); ?><input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>"><button class="quiet"><?= e($on ? m2L('راجع الإيقاف', 'Review turning it off') : m2L('راجع التشغيل', 'Review turning it on')) ?></button></form></section><?php
}

/** The draft as visitors would get it: the website's own HTML on a phone and on a computer. */
function siteFrames(string $token, string $slug = '', array $locales = ['ar', 'en']): void
{
    // The policy is one page for both languages.
    $paths = $slug === '/privacy/' ? ['ar' => $slug] : array_map(static fn (string $l): string => Madar\PublicWeb\Site::path($slug, $l), array_combine($locales, $locales));
    $path = $paths['ar'] ?? $paths['en'];
    $shown = array_filter([isset($paths['ar']) ? ['phone', 390, 'هاتف — عربي', 'Phone — Arabic', $paths['ar']] : null, isset($paths['en']) ? ['phone', 390, 'هاتف — إنجليزي', 'Phone — English', $paths['en']] : null, ['wide', 1280, 'كمبيوتر', 'Computer', $path]]);
    $src = static fn (string $p): string => './?site_view=' . $token . '&path=' . rawurlencode($p);
    ?><div class="site-frames"><?php foreach ($shown as [$class, $width, $ar, $en, $p]): ?>
      <figure class="site-frame site-<?= $class ?>"><figcaption><?= e(m2L($ar, $en)) ?> · <a href="<?= e($src($p)) ?>" target="_blank" rel="noopener"><?= e(m2L('افتحها كاملة', 'Open it full size')) ?></a></figcaption><div><iframe src="<?= e($src($p)) ?>" width="<?= $width ?>" height="<?= $class === 'wide' ? 1600 : 780 ?>" title="<?= e(m2L($ar, $en)) ?>" sandbox="allow-same-origin"></iframe></div></figure><?php endforeach; ?></div><?php
}

/** A place of a document in words: «start › title › ar» becomes «start › العنوان › عربي». */
function siteWhat(string $path): string
{
    static $words = ['title' => ['العنوان', 'title'], 'text' => ['النص', 'text'], 'description' => ['الوصف', 'description'], 'eyebrow' => ['السطر الصغير', 'small line'], 'blocks' => ['الأقسام', 'sections'], 'items' => ['العناصر', 'items'], 'buttons' => ['الأزرار', 'buttons'],
        'label' => ['الاسم', 'name'], 'target' => ['الوجهة', 'destination'], 'image' => ['الصورة', 'picture'], 'alt' => ['وصف الصورة', 'picture description'], 'hidden' => ['مخفي', 'hidden'], 'share' => ['صورة المشاركة', 'share picture'], 'header' => ['أعلى الصفحة', 'top menu'], 'footer' => ['أسفل الصفحة', 'bottom menu'],
        'theme' => ['لون شريط المتصفح', 'browser bar colour'], 'loader' => ['شاشة التحميل', 'loading screen'], 'light' => ['الفاتح', 'light'], 'dark' => ['الداكن', 'dark'], 'background' => ['الخلفية', 'background'], 'ink' => ['الكلام', 'text'], 'logoLight' => ['الشعار الفاتح', 'light logo'], 'logoDark' => ['الشعار الداكن', 'dark logo'],
        'logo' => ['الشعار', 'logo'], 'icon' => ['الأيقونة', 'icon'], 'iconBackground' => ['خلفية الأيقونة', 'icon background'], 'iconFull' => ['تملأ الأيقونة', 'fills the icon'], 'source' => ['الأصل', 'original'], 'made' => ['المقاس', 'size'], 'type' => ['النوع', 'kind'], 'slug' => ['العنوان في الرابط', 'address'], 'locales' => ['اللغات', 'languages'], 'subjects' => ['المواد', 'subjects'], 'play' => ['مفتوح على Google Play', 'open on Google Play'], 'style' => ['الشكل', 'style'], 'limit' => ['العدد', 'count'], 'categories' => ['الأقسام', 'topics'], 'category' => ['القسم', 'topic'], 'questions' => ['الأسئلة', 'questions'], 'methods' => ['الوسائل', 'ways'], 'address' => ['العنوان', 'address'], 'note' => ['الشرح', 'description'], 'down' => ['متوقفة', 'out of order'], 'ar' => ['عربي', 'Arabic'], 'en' => ['إنجليزي', 'English']];
    return implode(' › ', array_map(static fn (string $p): string => isset($words[$p]) ? m2L(...$words[$p]) : $p, explode(' › ', $path)));
}

function siteProblemList(array $problems): void
{
    ?><div class="alert warn" role="alert"><p><?= e(m2L('لا يمكن النشر الآن:', 'It cannot be published now:')) ?></p><ul><?php foreach ($problems as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul></div><?php
}

/** The page that shows a change best: the page itself, the download page for its channels, and Home for the rest. @return array{0: string, 1: list<string>} */
function sitePreviewPlace(array $p, string $in): array
{
    if ($p['id'] === 'legal-privacy') return ['/privacy/', ['ar']];
    $pages = $p[$in]['pages'];
    $page = $p['record']['kind'] === 'downloads' ? (array_values(array_filter($pages, static fn (array $x): bool => in_array('download', array_column($x['blocks'], 'type'), true)))[0] ?? null) : ($pages[$p['id']] ?? null);
    return $page === null ? ['', ['ar', 'en']] : [$page['slug'], $page['locales'] === [] ? ['ar', 'en'] : $page['locales']];
}

function sitePreviewView(PDO $db, array $p): void
{
    ?>
    <section class="panel" id="confirm-action" tabindex="-1"><h2><?= e(($p['mode'] === 'withdraw' ? m2L('مراجعة السحب: ', 'Review withdrawing: ') : m2L('معاينة قبل النشر: ', 'Preview before publishing: ')) . siteRecordName($p['id'], $p['record']['draft'])) ?></h2>
      <?php if ($p['when'] !== null): ?><ul class="pub-facts"><li><strong><?= e(m2L('يبدأ', 'Starts')) ?></strong> <?= e(publicationWhen($p['when']['start']['at'])) ?></li><li><strong><?= e(m2L('ينتهي', 'Ends')) ?></strong> <?= e($p['when']['end'] === null ? m2L('لا ينتهي وحده', 'Does not end by itself') : publicationWhen($p['when']['end']['at']) . ' — ' . ($p['before'] === null ? m2L('ثم تُسحب الصفحة', 'then the page is withdrawn') : m2L('ثم يعود ما كان قبلها', 'then what was before comes back'))) ?></li></ul><?php endif; ?>
      <?php if ($p['quiet'] !== []): ?><p class="alert warn"><?= e(m2L('هذا القسم لا يظهر الآن لأن مصدره لا يحتوي شيئًا منشورًا، ويظهر وحده عند النشر هناك: ', 'This section shows nothing now, because its source has nothing published. It appears by itself once it does: ') . implode('، ', array_map(siteTitle(...), $p['quiet']))) ?></p><?php endif; ?>
      <?php if ($p['linked'] !== []): ?><p class="alert warn"><?= e(m2L('روابط هذه الصفحة تختفي وحدها من: ', 'Links to this page disappear by themselves from: ')) ?><?= e(implode('، ', array_map(static fn (string $r): string => siteRecordName($r, $p['projection']['pages'][$r] ?? []), $p['linked']))) ?></p><?php endif; ?>
      <?php if ($p['problems'] !== []) siteProblemList($p['problems']); m4PreviewBlockedNotice($p['publication']); ?>
      <?php if ($p['legal'] !== null) siteLegalReview($db, $p); ?>
      <?php if ($p['record']['kind'] === 'search') siteSearchReview($db, $p); ?>
      <h3><?= e($p['legal'] !== null && $p['mode'] !== 'withdraw' ? m2L('الصفحة في يوم سريانها', 'The page on the day it takes effect') : m2L('بعد النشر', 'After publishing')) ?></h3><p class="muted"><?= e(m2L('هذه صفحة الموقع نفسها بنفس الكود، وليست صورة لها. الرابط خاص بك وينتهي بعد 15 دقيقة.', 'This is the website’s own page, drawn by the same code, not a picture of it. The link is yours only and ends in 15 minutes.')) ?></p>
      <?php $p['record']['kind'] === 'identity' ? siteIdentityFrames($p, true) : siteFrames($p['views']['after'], ...sitePreviewPlace($p, 'projection')); if ($p['record']['kind'] === 'page' && $p['after'] !== null) siteShareCards($p['projection'], $p['id']); ?>
      <?php if ($p['views']['before'] !== null): ?><details><summary><?= e(m2L('ما يراه الزوار الآن', 'What visitors see now')) ?></summary><?php $p['record']['kind'] === 'identity' ? siteIdentityFrames($p, false) : siteFrames($p['views']['before'], ...sitePreviewPlace($p, 'now')); ?></details><?php endif; ?>
      <?php if ($p['before'] !== null && $p['diff'] !== []): ?><details open><summary><?= e(m2L('ما سيتغير', 'What changes')) ?> (<?= count($p['diff']) ?>)</summary><div class="table-wrap site-table"><table><thead><tr><th><?= e(m2L('المكان', 'Place')) ?></th><th><?= e(m2L('الآن', 'Now')) ?></th><th><?= e(m2L('بعد النشر', 'After')) ?></th></tr></thead><tbody><?php foreach (array_slice($p['diff'], 0, 60) as $d): ?><tr><td><bdi><?= e(siteWhat($d['what'])) ?></bdi></td><td><?= e(mb_strimwidth($d['before'], 0, 160, '…')) ?></td><td><?= e(mb_strimwidth($d['after'], 0, 160, '…')) ?></td></tr><?php endforeach; ?></tbody></table></div></details><?php endif; ?>
      <p class="muted"><?= e(m2L('يصل لكل زوار الموقع بالعربية والإنجليزية. تطبيق الهاتف لا يتأثر.', 'It reaches every visitor of the website, in Arabic and English. The phone app is not affected.')) ?></p>
      <?php if ($p['confirmation'] !== null): ?><form method="post" class="row" action="<?= e(siteLink(['record' => $p['id']])) ?>"><?php controls($p['legal'] === null ? 'site_publish' : 'site_legal_approve'); ?><input type="hidden" name="record" value="<?= e($p['id']) ?>"><input type="hidden" name="mode" value="<?= e($p['mode']) ?>"><?php if ($p['when'] !== null): ?><input type="hidden" name="timed" value="1"><input type="hidden" name="start" value="<?= e($p['when']['start']['local']) ?>"><input type="hidden" name="end" value="<?= e($p['when']['end']['local'] ?? '') ?>"><?php endif; ?><input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
        <?php if ($p['legal'] !== null): ?><label class="check"><input type="checkbox" name="legal_ok" value="1" required> <?= e($p['mode'] === 'withdraw' ? m2L('أقر أنني راجعت أثر السحب وأتحمله', 'I have reviewed what withdrawing does, and I take responsibility for it') : m2L('أقر أن هذا النص رُوجع باللغتين وأعتمده', 'I confirm this text was reviewed in both languages, and I approve it')) ?></label><?php endif; ?>
        <button class="primary"><?= e($p['legal'] !== null && $p['mode'] !== 'withdraw' ? m2L('اعتمد هذه النسخة', 'Approve this version') : ($p['mode'] === 'withdraw' ? m2L('اسحبه من الموقع', 'Withdraw it') : ($p['when'] !== null ? m2L('أكّد الموعد', 'Confirm the time') : m2L('انشر هذه النسخة', 'Publish this version')))) ?></button> <a class="button quiet" href="<?= e(siteLink(['record' => $p['id']])) ?>"><?= e(m2L('ارجع بدون نشر', 'Go back without publishing')) ?></a></form><?php endif; ?></section>
    <?php
}

function siteSwitchView(array $s): void
{
    ?>
    <section class="panel" id="confirm-action" tabindex="-1"><h2><?= e($s['on'] ? m2L('تشغيل الموقع', 'Turn the website on') : m2L('إيقاف الموقع', 'Turn the website off')) ?></h2>
      <?php if ($s['problems'] !== []) siteProblemList($s['problems']); ?>
      <div class="table-wrap site-table"><table><thead><tr><th><?= e(m2L('العنوان', 'Address')) ?></th><th><?= e(m2L('بعد التأكيد', 'After confirming')) ?></th></tr></thead><tbody>
        <tr><td><bdi dir="ltr">/</bdi></td><td><?= e($s['on'] ? m2L('صفحة التعريف بلغة متصفح الزائر', 'The website, in the visitor’s browser language') : m2L('التطبيق', 'The app')) ?></td></tr>
        <tr><td><bdi dir="ltr">/ar/ · /en/ · /robots.txt · /sitemap.xml</bdi></td><td><?= e($s['on'] ? m2L('صفحات الموقع المنشورة', 'The published pages') : m2L('التطبيق', 'The app')) ?></td></tr>
        <tr><td><bdi dir="ltr">/home · /quran · /library …</bdi></td><td><?= e(m2L('التطبيق، كما هي', 'The app, unchanged')) ?></td></tr>
        <tr><td><bdi dir="ltr">/admin/ · /privacy/ · /app/</bdi></td><td><?= e(m2L('كما هي', 'Unchanged')) ?></td></tr></tbody></table></div>
      <?php if ($s['on'] && $s['view'] !== null) siteFrames($s['view']); ?>
      <?php if ($s['confirmation'] !== null): ?><form method="post" class="row" action="<?= e(siteLink()) ?>"><?php controls('site_switch'); ?><input type="hidden" name="on" value="<?= $s['on'] ? '1' : '0' ?>"><input type="hidden" name="m4_token" value="<?= e($s['confirmation']['token']) ?>">
        <button class="primary"><?= e($s['on'] ? m2L('شغّل الموقع', 'Turn it on') : m2L('أوقف الموقع', 'Turn it off')) ?></button> <a class="button quiet" href="<?= e(siteLink()) ?>"><?= e(m2L('ارجع', 'Go back')) ?></a></form><?php endif; ?></section>
    <?php
}
