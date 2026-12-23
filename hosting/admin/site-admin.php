<?php
declare(strict_types=1);

require_once __DIR__ . '/site-model.php';
require_once __DIR__ . '/campaign-admin.php';

/* M6-01: the page «الموقع». It works without scripts: every step is a form or a link. site-model.php does the work. */

const SITE_ACTIONS = ['site_page_save', 'site_block_add', 'site_block_save', 'site_block_do', 'site_menu_save', 'site_restore', 'site_preview', 'site_publish', 'site_switch_preview', 'site_switch', 'site_rewrite'];

function siteHandles(string $action): bool { return in_array($action, SITE_ACTIONS, true); }

function siteLink(array $query = []): string
{
    return './?' . http_build_query(['section' => 'site'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}

function siteRecordName(string $id): string { return ['home' => m2L('الرئيسية', 'Home'), 'menus' => m2L('القوائم', 'Menus')][$id] ?? $id; }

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
        case 'site_page_save':
            siteEdit($db, $user, $id, $revision(), static fn (array $doc): array => ['title' => sitePair('title'), 'description' => sitePair('description')] + $doc);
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
        case 'site_restore':
            siteRestore($db, $user, $id, $revision(), integer(field('version'), 1, 2100000000));
            return ['notice' => m2L('عادت النسخة إلى المسودة. عاينها ثم انشرها ليراها الزوار.', 'The version is back in the draft. Preview it, then publish it for visitors.'), 'to' => ['record' => $id]];
        case 'site_preview': return ['preview' => sitePreview($db, $user, $id, field('mode') === 'withdraw' ? 'withdraw' : 'publish')];
        case 'site_publish':
            $mode = field('mode') === 'withdraw' ? 'withdraw' : 'publish';
            siteConfirm($db, $user, $id, $mode, field('m4_token'));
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
    foreach (sitePictures($doc) as [$image]) $now[] = ['place' => 'block:site', 'crop' => null, 'ref' => ['kind' => 'https', 'url' => 'https://' . MEDIA_SITE_HOST . $image['path'], 'sha256' => $image['sha256']]];
    $out = array_filter(campaignPictureChoices($db, $now, m2L('في هذه الصفحة', 'On this page')), static fn (string $k): bool => !str_starts_with($k, 'bundled:'), ARRAY_FILTER_USE_KEY);
    foreach ($out as $k => $c) if (str_starts_with($k, 'url:')) $out[$k]['label'] = m2L('صورة مستخدمة في الصفحة ', 'A picture on this page ') . substr($k, 4, 8);
    return $out;
}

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
    foreach (siteLive($db) as $id => $r) if (siteKind($id) === 'page') $groups[m2L('الموقع', 'The website')]['page:' . $id] = m2L($r['body']['title']['ar'], $r['body']['title']['en'] ?: $r['body']['title']['ar']) . ($id === 'home' ? ' (' . siteRecordName('home') . ')' : '');
    $known = array_merge(...array_values($groups));
    ?><label><?= e(m2L('يفتح', 'Opens')) ?> <select name="<?= e($name) ?>[target]"><option value=""><?= e(m2L('— لا شيء —', '— nothing —')) ?></option>
      <?php if ($now !== '' && $own === '' && !isset($known[$now])): ?><option value="<?= e($now) ?>" selected><?= e($now) ?></option><?php endif; ?>
      <?php foreach ($groups as $g => $rows): ?><optgroup label="<?= e($g) ?>"><?php foreach ($rows as $v => $label): ?><option value="<?= e($v) ?>" <?= $v === $now ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
    <label><?= e(m2L('أو عنوان https كامل', 'Or a full https address')) ?> <input name="<?= e($name) ?>[url]" value="<?= e($own) ?>" dir="ltr" inputmode="url" maxlength="500"></label><?php
}

function siteBlockLabel(array $b): string
{
    $title = m2L($b['title']['ar'], $b['title']['en'] !== '' ? $b['title']['en'] : $b['title']['ar']);
    return m2L(...SITE_BLOCKS[$b['type']]['name']) . ($title === '' ? '' : ': ' . $title);
}

// ---- The page ------------------------------------------------------------------------------------------------------------------------------

function siteAdminView(PDO $db, array $user, ?array $result = null): void
{
    if (!siteEnabled()) { ?><section class="panel"><p><?= e(m2L('تحرير الموقع غير مفعّل على هذا الخادم بعد. يُشغّل عند إطلاق المرحلة السادسة.', 'Website editing is not turned on on this server yet. It is turned on when milestone six is released.')) ?></p></section><?php return; }
    siteTables($db);
    $get = static fn (string $name): string => is_string($_GET[$name] ?? null) ? substr($_GET[$name], 0, 60) : '';
    $id = $get('record') === '' ? 'home' : $get('record');
    try { siteKind($id); } catch (InvalidArgumentException) { $id = 'home'; }
    if (isset($result['switch'])) siteSwitchView($result['switch']);
    if (isset($result['preview'])) sitePreviewView($result['preview']);
    $live = siteLive($db);
    ?>
    <p class="<?= siteIsOn() ? 'muted' : 'alert warn' ?>" role="status"><?= e(siteIsOn() ? m2L('الموقع يعمل: ', 'The website is on: ') : m2L('الموقع متوقف: الزوار يفتحون التطبيق مباشرة من كل العناوين، وما تنشره هنا ينتظر التشغيل.', 'The website is off: visitors open the app at every address, and what you publish here waits for it to be turned on.')) ?>
      <?php if (siteIsOn()): ?><a href="/ar/" target="_blank" rel="noopener">/ar/</a> · <a href="/en/" target="_blank" rel="noopener">/en/</a><?php endif; ?></p>
    <?php if (!siteServedRight($db)): ?><form method="post" class="alert warn" action="<?= e(siteLink()) ?>"><?php controls('site_rewrite'); ?><p><?= e(m2L('الملف الذي يقرؤه الموقع لا يطابق آخر نشر.', 'The file the website reads does not match the last publication.')) ?></p><button><?= e(m2L('أعد كتابة ملف الموقع', 'Write the website’s file again')) ?></button></form><?php endif; ?>
    <nav class="site-tabs" aria-label="<?= e(m2L('أجزاء الموقع', 'Parts of the website')) ?>"><?php foreach (['home', 'menus'] as $r): $rec = siteRecord($db, $r); $state = siteState($rec, $live[$r] ?? null); ?>
      <a href="<?= e(siteLink(['record' => $r])) ?>" <?= $r === $id ? 'aria-current="page"' : '' ?>><?= e(siteRecordName($r)) ?> <?= siteBadge($state) ?></a><?php endforeach; ?></nav>
    <?php
    $record = siteRecord($db, $id);
    sitePublishPanel($record, $live[$id] ?? null);
    $record['kind'] === 'menus' ? siteMenusView($db, $record) : sitePageView($db, $record, $get('block'));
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

function sitePublishPanel(array $record, ?array $live): void
{
    $state = siteState($record, $live);
    ?><section class="panel site-publish"><p><?= siteBadge($state) ?> <?= e($live === null ? m2L('لم يُنشر بعد. ما تراه هنا اقتراح للبداية، عدّله كما تريد.', 'Not published yet. What you see is a starting proposal; change it as you like.') : m2L('آخر نشر: ', 'Last published: ') . publicationWhen($live['at'])) ?></p>
      <?php if ($state !== 'live'): ?><form method="post" action="<?= e(siteLink(['record' => $record['id']])) ?>#confirm-action"><?php controls('site_preview'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><button class="primary"><?= e(m2L('عاين قبل النشر', 'Preview before publishing')) ?></button></form><?php endif; ?></section><?php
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
        <?php sitePairFields('title', m2L('العنوان', 'Title'), $posted ? sitePair('title') : $doc['title'], 80); sitePairFields('description', m2L('الوصف', 'Description'), $posted ? sitePair('description') : $doc['description'], 300, true); ?>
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
    $ref = static fn (?array $image): ?array => $image === null ? null : ['kind' => 'https', 'url' => 'https://' . MEDIA_SITE_HOST . $image['path'], 'sha256' => $image['sha256']];
    $none = m2L('بلا صورة', 'No picture');
    $empty = ['ar' => '', 'en' => ''];
    ?>
    <section class="panel" id="site-block"><h2><?= e(m2L('تعديل: ', 'Editing: ') . siteBlockLabel($b)) ?></h2>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => $record['id'], 'block' => $b['id']])) ?>#site-block"><?php controls('site_block_save'); ?><input type="hidden" name="record" value="<?= e($record['id']) ?>"><input type="hidden" name="rev" value="<?= $record['revision'] ?>"><input type="hidden" name="block" value="<?= e($b['id']) ?>">
        <div class="pub-form"><?php
        $names = ['eyebrow' => m2L('سطر صغير فوق العنوان', 'Small line above the title'), 'title' => m2L('العنوان', 'Title'), 'text' => m2L('النص', 'Text')];
        foreach ($rule['fields'] as $f => $max) sitePairFields($f, $names[$f], $b[$f], $max, $f === 'text', $f === 'text' && $max > 1000 ? m2L('سطر فارغ يبدأ فقرة جديدة.', 'An empty line starts a new paragraph.') : '');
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
function siteFrames(string $token, string $path = '/ar/'): void
{
    $src = static fn (string $p): string => './?site_view=' . $token . '&path=' . rawurlencode($p);
    ?><div class="site-frames"><?php foreach ([['phone', 390, 'هاتف — عربي', 'Phone — Arabic', $path], ['phone', 390, 'هاتف — إنجليزي', 'Phone — English', '/en' . substr($path, 3)], ['wide', 1280, 'كمبيوتر', 'Computer', $path]] as [$class, $width, $ar, $en, $p]): ?>
      <figure class="site-frame site-<?= $class ?>"><figcaption><?= e(m2L($ar, $en)) ?> · <a href="<?= e($src($p)) ?>" target="_blank" rel="noopener"><?= e(m2L('افتحها كاملة', 'Open it full size')) ?></a></figcaption><div><iframe src="<?= e($src($p)) ?>" width="<?= $width ?>" height="<?= $class === 'wide' ? 1600 : 780 ?>" title="<?= e(m2L($ar, $en)) ?>" sandbox="allow-same-origin"></iframe></div></figure><?php endforeach; ?></div><?php
}

function siteProblemList(array $problems): void
{
    ?><div class="alert warn" role="alert"><p><?= e(m2L('لا يمكن النشر الآن:', 'It cannot be published now:')) ?></p><ul><?php foreach ($problems as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul></div><?php
}

function sitePreviewView(array $p): void
{
    ?>
    <section class="panel" id="confirm-action" tabindex="-1"><h2><?= e(($p['mode'] === 'withdraw' ? m2L('مراجعة السحب: ', 'Review withdrawing: ') : m2L('معاينة قبل النشر: ', 'Preview before publishing: ')) . siteRecordName($p['id'])) ?></h2>
      <?php if ($p['problems'] !== []) siteProblemList($p['problems']); m4PreviewBlockedNotice($p['publication']); ?>
      <h3><?= e(m2L('بعد النشر', 'After publishing')) ?></h3><p class="muted"><?= e(m2L('هذه صفحة الموقع نفسها بنفس الكود، وليست صورة لها. الرابط خاص بك وينتهي بعد 15 دقيقة.', 'This is the website’s own page, drawn by the same code, not a picture of it. The link is yours only and ends in 15 minutes.')) ?></p>
      <?php siteFrames($p['views']['after']); ?>
      <?php if ($p['views']['before'] !== null): ?><details><summary><?= e(m2L('ما يراه الزوار الآن', 'What visitors see now')) ?></summary><?php siteFrames($p['views']['before']); ?></details><?php endif; ?>
      <?php if ($p['before'] !== null && $p['diff'] !== []): ?><details open><summary><?= e(m2L('ما سيتغير', 'What changes')) ?> (<?= count($p['diff']) ?>)</summary><div class="table-wrap site-table"><table><thead><tr><th><?= e(m2L('المكان', 'Place')) ?></th><th><?= e(m2L('الآن', 'Now')) ?></th><th><?= e(m2L('بعد النشر', 'After')) ?></th></tr></thead><tbody><?php foreach (array_slice($p['diff'], 0, 60) as $d): ?><tr><td><bdi><?= e($d['what']) ?></bdi></td><td><?= e(mb_strimwidth($d['before'], 0, 160, '…')) ?></td><td><?= e(mb_strimwidth($d['after'], 0, 160, '…')) ?></td></tr><?php endforeach; ?></tbody></table></div></details><?php endif; ?>
      <p class="muted"><?= e(m2L('يصل لكل زوار الموقع بالعربية والإنجليزية. تطبيق الهاتف لا يتأثر.', 'It reaches every visitor of the website, in Arabic and English. The phone app is not affected.')) ?></p>
      <?php if ($p['confirmation'] !== null): ?><form method="post" class="row" action="<?= e(siteLink(['record' => $p['id']])) ?>"><?php controls('site_publish'); ?><input type="hidden" name="record" value="<?= e($p['id']) ?>"><input type="hidden" name="mode" value="<?= e($p['mode']) ?>"><input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
        <button class="primary"><?= e($p['mode'] === 'withdraw' ? m2L('اسحبه من الموقع', 'Withdraw it') : m2L('انشر هذه النسخة', 'Publish this version')) ?></button> <a class="button quiet" href="<?= e(siteLink(['record' => $p['id']])) ?>"><?= e(m2L('ارجع بدون نشر', 'Go back without publishing')) ?></a></form><?php endif; ?></section>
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
