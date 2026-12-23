<?php
declare(strict_types=1);

require_once __DIR__ . '/media-workspace.php';

/* M5-02: the actions and the parts of the media center page that change something. media-admin.php owns the page itself. */

const MEDIA_WORKSPACE_ACTIONS = ['media_upload_start', 'media_upload_chunk', 'media_upload_finish', 'media_upload_cancel', 'media_meta', 'media_optimize', 'media_replace_preview', 'media_replace_apply',
    'media_replace_undo', 'media_hold_preview', 'media_hold_apply', 'media_restore', 'media_links'];
const MEDIA_WORKSPACE_JSON = ['media_upload_start', 'media_upload_chunk', 'media_upload_finish', 'media_upload_cancel', 'media_links'];

/** The ticked rows of a list, or one field written as a comma list (the confirmation form). */
function mediaPostedList(string $name): array
{
    $value = $_POST[$name] ?? [];
    if (is_string($value)) $value = $value === '' ? [] : explode(',', $value);
    if (!is_array($value) || count($value) > 200) throw new InvalidArgumentException('اختيار غير صالح.');
    foreach ($value as $one) if (!is_string($one) || strlen($one) > 300) throw new InvalidArgumentException('اختيار غير صالح.');
    return array_values(array_unique($value));
}

function mediaWorkspaceAction(PDO $db, array $user, string $action): array
{
    $id = in_array($action, ['media_upload_start', 'media_upload_chunk', 'media_upload_finish', 'media_upload_cancel', 'media_restore', 'media_replace_undo'], true) ? '' : field('id');
    $back = $id === '' ? [] : ['id' => $id];
    switch ($action) {
        case 'media_upload_start':
            return ['json' => mediaUploadStart($db, $user, field('name'), integer(field('bytes'), 1, PHP_INT_MAX), field('sha256'), field('folder'))];
        case 'media_upload_chunk':
            $part = $_FILES['chunk'] ?? null;
            if (!is_array($part) || ($part['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($part['tmp_name'] ?? null) || !is_uploaded_file($part['tmp_name']) || $part['size'] > MEDIA_UPLOAD_CHUNK) throw new InvalidArgumentException('لم يصل الجزء كاملًا. سيُعاد إرساله.');
            return ['json' => mediaUploadPart($db, $user, field('uploadId'), integer(field('offset'), 0, PHP_INT_MAX), (string) file_get_contents($part['tmp_name']))];
        case 'media_upload_finish':
            set_time_limit(300);
            return ['json' => mediaUploadFinish($db, $user, field('uploadId')), 'audit' => true];
        case 'media_upload_cancel':
            mediaUploadCancel($db, $user, field('uploadId'));
            return ['json' => ['cancelled' => true], 'audit' => true];
        case 'media_links':
            $done = mediaCheckLinks($db, $user, wantsJson() ? 8.0 : 20.0);
            return ['json' => $done, 'to' => ['tab' => 'links'], 'audit' => true,
                'notice' => m2L("فُحص {$done['checked']} رابط، منها {$done['broken']} معطل، والباقي {$done['left']}.", "Checked {$done['checked']} links, {$done['broken']} broken, {$done['left']} left.")];
        case 'media_meta':
            mediaMetaSave($db, $user, $id, $_POST);
            return ['to' => $back, 'notice' => m2L('حُفظ وصف الملف.', 'The description was saved.')];
        case 'media_optimize':
            set_time_limit(120);
            $r = mediaOptimize($db, $user, $id, integer(field('edge'), 0, 4096), field('format'), integer(field('quality'), 1, 100));
            if ($r['asset'] === null) return ['to' => $back, 'notice' => m2L('النسخة المضغوطة ليست أصغر (' . mediaSize($r['after']['bytes']) . ' مقابل ' . mediaSize($r['before']['bytes']) . ')، فلم تُحفظ. الأصل كما هو.', 'The copy is not smaller, so it was not kept. The original is as it was.')];
            return ['to' => ['id' => $r['asset']], 'notice' => m2L('صُنعت نسخة أخف: ' . mediaSize($r['after']['bytes']) . ' بدل ' . mediaSize($r['before']['bytes']) . '. الأصل محفوظ كما هو. لا يستخدمها شيء حتى تختارها.', 'A lighter copy was made: ' . mediaSize($r['after']['bytes']) . ' instead of ' . mediaSize($r['before']['bytes']) . '. The original is kept. Nothing uses the copy until you choose it.')];
        case 'media_replace_preview':
            return ['view' => mediaReplacePreview($db, $user, $id, field('new'), mediaPostedList('places'))];
        case 'media_replace_apply':
            set_time_limit(300);
            $r = mediaReplaceApply($db, $user, $id, field('new'), mediaPostedList('places'), field('m4_token'));
            return ['to' => ['id' => $id], 'notice' => m2L('تغيّر الملف في مسودة ' . mediaPlaces(count($r['places'])) . '. المستخدمون يرونه بعد نشر القسم.', 'The file changed in ' . count($r['places']) . ' draft place(s). Readers see it after that section is published.')];
        case 'media_replace_undo':
            $r = mediaReplaceUndo($db, $user, integer(field('replacement'), 1, PHP_INT_MAX));
            return ['to' => ['id' => $r['old']], 'notice' => m2L('عاد الملف السابق إلى المسودات.', 'The earlier file is back in the drafts.')];
        case 'media_hold_preview':
            set_time_limit(300);
            return ['view' => mediaHoldPreview($db, $user, mediaPostedList('ids'))];
        case 'media_hold_apply':
            set_time_limit(600);
            $ids = mediaPostedList('ids');
            mediaHoldApply($db, $user, $ids, field('reason'), field('m4_token'));
            return ['to' => ['tab' => 'quarantine'], 'notice' => m2L('حُجز ' . count($ids) . ' ملف ويمكن استعادته من تبويب «الحجر». لم يُحذف شيء.', count($ids) . ' file(s) held; they can be restored from “Quarantine”. Nothing was deleted.')];
        case 'media_restore':
            set_time_limit(300);
            $r = mediaHoldRestore($db, $user, integer(field('held'), 1, PHP_INT_MAX));
            return ['to' => ['id' => $r['asset']], 'notice' => $r['renamed'] ? m2L('عاد الملف باسم جديد لأن مكانه فيه ملف آخر. الروابط القديمة ما زالت تفتح الملف الآخر.', 'The file is back under a new name, because another file stands in its place. Old links still open that other file.') : m2L('عاد الملف إلى مكانه.', 'The file is back in its place.')];
    }
    throw new InvalidArgumentException('Unknown media action');
}

// ---- Parts of the page ----------------------------------------------------------------------------------------------------------------------

function mediaWorkspaceUpload(PDO $db, string $folder): void
{
    mediaWorkspaceMigrate($db);
    ?>
    <section class="panel" aria-label="<?= e(m2L('رفع ملفات', 'Upload files')) ?>">
      <h2><?= e(m2L('رفع ملفات', 'Upload files')) ?></h2>
      <form method="post" action="<?= e(mediaLink([])) ?>" data-media-upload hidden><?php controls('media_upload_start'); ?>
        <div class="row"><label><?= e(m2L('اختر ملفًا أو أكثر', 'Choose one or more files')) ?> <input type="file" name="files" multiple accept="<?= e('.' . implode(',.', array_keys(MEDIA_UPLOAD_TYPES))) ?>"></label>
          <label><?= e(m2L('مجلد العرض', 'Folder label')) ?> <select name="folder"><option value=""><?= e(m2L('تلقائي', 'Automatic')) ?></option>
            <?php foreach (MEDIA_FOLDERS_MANUAL as $name): ?><option value="<?= e($name) ?>" <?= $folder === $name ? 'selected' : '' ?>><?= e(mediaFolderName($name)) ?></option><?php endforeach; ?></select></label></div>
        <ul class="media-queue" data-media-queue aria-live="polite"></ul>
        <div class="row" data-media-queue-tools hidden><button type="button" class="quiet" data-media-pause><?= e(m2L('إيقاف مؤقت', 'Pause')) ?></button>
          <button type="button" class="quiet" data-media-retry hidden><?= e(m2L('أعد ما فشل', 'Retry the failed ones')) ?></button>
          <a class="button quiet" href="<?= e(mediaLink([])) ?>" data-media-reload hidden><?= e(m2L('حدّث القائمة', 'Refresh the list')) ?></a></div>
        <p class="muted"><?= e(m2L('الملف الجديد خاص ولا يراه أحد حتى تضعه في مكان وتنشره. إن انقطع الاتصال فاختر الملف نفسه خلال يومين ليكمل من حيث توقف. الحد ' . intdiv(MEDIA_UPLOAD_MAX, 1048576) . ' ميجابايت للملف، والمستخدم من حصة المركز ', 'A new file is private until you put it somewhere and publish. If the connection breaks, choose the same file within two days and it goes on from where it stopped. Up to ' . intdiv(MEDIA_UPLOAD_MAX, 1048576) . ' MB a file; used of the center’s quota: ')) ?><bdi><?= e(mediaSize(mediaFilesUsed($db)) . ' / ' . mediaSize(mediaFilesQuota())) ?></bdi></p>
      </form>
      <noscript><p class="alert warn"><?= e(m2L('الرفع يحتاج تشغيل JavaScript.', 'Uploading needs JavaScript.')) ?></p></noscript>
    </section>
    <?php
}

/** Images and recordings that can take the place of this one, newest first. */
function mediaCandidates(PDO $db, array $asset, string $search): array
{
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $q = $db->prepare("SELECT a.*, (SELECT v.id FROM media_versions v WHERE v.asset_id = a.id AND v.state = 'present' ORDER BY v.version DESC LIMIT 1) AS v FROM media_assets a
        WHERE a.kind = ? AND a.id <> ? AND a.store IN ('files', 'site', 'library') AND v IS NOT NULL AND (a.title LIKE ? ESCAPE '\\' OR a.asset_key LIKE ? ESCAPE '\\') ORDER BY a.store = 'files' DESC, a.updated_at DESC LIMIT 24");
    $q->execute([$asset['kind'], $asset['id'], $like, $like]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function mediaWorkspaceActions(PDO $db, array $asset, array $verdict): void
{
    mediaWorkspaceMigrate($db);
    $id = $asset['id'];
    $meta = mediaMeta($db, $id);
    $names = ['title_ar' => ['الاسم بالعربية', 'Name in Arabic'], 'title_en' => ['الاسم بالإنجليزية', 'Name in English'], 'alt_ar' => ['وصف الصورة بالعربية (لقارئ الشاشة)', 'Picture description in Arabic (screen readers)'],
        'alt_en' => ['وصف الصورة بالإنجليزية', 'Picture description in English'], 'tags' => ['وسوم', 'Tags'], 'credit' => ['المصدر والحقوق', 'Source and rights']];
    $record = null;
    if ($asset['store'] === 'files') { $q = $db->prepare('SELECT * FROM media_files WHERE file_key = ?'); $q->execute([$asset['asset_key']]); $record = $q->fetch(PDO::FETCH_ASSOC) ?: null; }
    if ($record !== null && $record['parent'] !== '' && ($parent = mediaAsset($db, $record['parent'])) !== null) mediaCompare([[m2L('الأصل', 'Original'), $parent], [m2L('هذه النسخة', 'This copy'), $asset]],
        m2L('التشابه مع الأصل', 'Likeness to the original') . ': ' . (json_decode($record['recipe'], true)['likeness'] ?? '—') . '%');
    if ($asset['store'] === 'quarantine') { mediaHeldForm($db, $asset); return; }
    $places = array_filter(mediaEditable($db), static fn (array $p): bool => mediaAssetId($p['store'], $p['key']) === $id);
    if ($places !== []):
        $search = is_string($_GET['with'] ?? null) ? mb_substr($_GET['with'], 0, 100) : '';
        $candidates = mediaCandidates($db, $asset, $search); ?>
      <details class="media-tool" <?= $search !== '' ? 'open' : '' ?>><summary><?= e(m2L('ضع ملفًا آخر مكانه', 'Put another file in its place')) ?></summary>
        <form method="get" class="row" role="search"><input type="hidden" name="section" value="media_center"><input type="hidden" name="id" value="<?= e($id) ?>">
          <label><?= e(m2L('ابحث عن الملف الجديد', 'Search for the new file')) ?> <input type="search" name="with" value="<?= e($search) ?>"></label><button><?= e(m2L('ابحث', 'Search')) ?></button></form>
        <?php if ($candidates === []): ?><p class="muted"><?= e(m2L('لا يوجد ملف من النوع نفسه. ارفعه أولًا من صفحة المركز.', 'No file of the same type. Upload it first on the center’s page.')) ?></p><?php else: ?>
        <form method="post" action="<?= e(mediaLink(['id' => $id])) ?>"><?php controls('media_replace_preview'); ?><input type="hidden" name="id" value="<?= e($id) ?>">
          <fieldset><legend><?= e(m2L('أين يتغيّر؟', 'Where should it change?')) ?></legend><?php foreach ($places as $key => $p): ?>
            <label class="check"><input type="checkbox" name="places[]" value="<?= e($key) ?>" checked> <?= e($p['label']) ?></label><?php endforeach; ?></fieldset>
          <fieldset class="media-pick"><legend><?= e(m2L('الملف الجديد', 'The new file')) ?></legend><?php foreach ($candidates as $c): ?>
            <label><input type="radio" name="new" value="<?= e($c['id']) ?>" required> <?= mediaThumb($c, ['id' => $c['v'], 'state' => 'present', 'location' => $c['asset_key']]) ?> <span><bdi><?= e($c['title']) ?></bdi></span></label><?php endforeach; ?></fieldset>
          <button class="primary"><?= e(m2L('اعرض ما سيتغيّر', 'Show what will change')) ?></button></form><?php endif; ?></details>
    <?php elseif ($verdict['places'] !== []): ?><p class="muted"><?= e(m2L('أماكن استخدام هذا الملف تتغيّر من صفحاتها، بفحوصها الخاصة. افتح المكان من القائمة أعلاه.', 'The places that use this file are changed on their own pages, with their own checks. Open the place from the list above.')) ?></p><?php endif;
    foreach (mediaReplacements($db, $id) as $r): ?>
      <div class="row media-log"><span><?= e(m2L('استبدال', 'Replacement')) ?> <bdi><?= e(mediaTime((int) $r['at'])) ?></bdi>: <?= e(implode('، ', array_column($r['places'], 'label'))) ?></span>
        <?php if ($r['undone_at'] !== null): ?><span class="badge"><?= e(m2L('رُجع عنه', 'Undone')) ?></span><?php else: ?>
        <form method="post" action="<?= e(mediaLink(['id' => $id])) ?>"><?php controls('media_replace_undo'); ?><input type="hidden" name="replacement" value="<?= e((string) $r['id']) ?>"><button class="quiet"><?= e(m2L('أعد الملف السابق', 'Put the earlier file back')) ?></button></form><?php endif; ?></div>
    <?php endforeach;
    if ($asset['kind'] === 'image' && !in_array($asset['store'], ['external', 'bundled', 'pilot', 'quran'], true)): ?>
      <details class="media-tool"><summary><?= e(m2L('اصنع نسخة أخف من الصورة', 'Make a lighter copy of the picture')) ?></summary>
        <form method="post" class="row" action="<?= e(mediaLink(['id' => $id])) ?>"><?php controls('media_optimize'); ?><input type="hidden" name="id" value="<?= e($id) ?>">
          <label><?= e(m2L('أطول ضلع', 'Longest side')) ?> <select name="edge"><?php foreach (MEDIA_OPTIMIZE_EDGES as $edge): ?><option value="<?= $edge ?>" <?= $edge === 1600 ? 'selected' : '' ?>><?= e($edge === 0 ? m2L('كما هو', 'As it is') : $edge . ' px') ?></option><?php endforeach; ?></select></label>
          <label><?= e(m2L('الصيغة', 'Format')) ?> <select name="format"><?php foreach (MEDIA_OPTIMIZE_FORMATS as $format): ?><option value="<?= $format ?>"><?= strtoupper($format) ?></option><?php endforeach; ?></select></label>
          <label><?= e(m2L('الجودة', 'Quality')) ?> <input type="number" name="quality" min="40" max="95" value="82" inputmode="numeric"></label>
          <button><?= e(m2L('اصنع النسخة', 'Make the copy')) ?></button> <small class="muted"><?= e(m2L('الأصل لا يتغيّر.', 'The original does not change.')) ?></small></form></details><?php endif; ?>
      <details class="media-tool"><summary><?= e(m2L('الاسم والوصف والوسوم', 'Name, description and tags')) ?></summary>
        <form method="post" action="<?= e(mediaLink(['id' => $id])) ?>"><?php controls('media_meta'); ?><input type="hidden" name="id" value="<?= e($id) ?>"><div class="media-compare">
          <?php foreach ($names as $name => $label): ?><label><?= e(m2L(...$label)) ?> <input name="<?= $name ?>" maxlength="<?= MEDIA_META_FIELDS[$name] ?>" value="<?= e($meta[$name]) ?>" <?= str_ends_with($name, '_en') ? 'dir="ltr" lang="en"' : '' ?>></label><?php endforeach; ?></div>
          <button><?= e(m2L('احفظ الوصف', 'Save the description')) ?></button></form></details>
    <?php if ($verdict['allowed'] && in_array($asset['store'], MEDIA_HOLD_STORES, true)): ?>
      <form method="post" class="row" action="<?= e(mediaLink(['id' => $id])) ?>"><?php controls('media_hold_preview'); ?><input type="hidden" name="id" value="<?= e($id) ?>"><input type="hidden" name="ids" value="<?= e($id) ?>">
        <button class="quiet"><?= e(m2L('انقله إلى الحجر', 'Move it to quarantine')) ?></button> <small class="muted"><?= e(m2L('يمكن استعادته في أي وقت. لا يوجد حذف نهائي.', 'It can be restored at any time. There is no permanent delete.')) ?></small></form><?php endif;
}

/** Two files side by side with their numbers. */
function mediaCompare(array $sides, string $note = ''): void
{
    ?><div class="media-compare"><?php foreach ($sides as [$name, $asset]): $v = array_values(array_filter($asset['versions'], static fn (array $v): bool => $v['state'] === 'present'))[0] ?? $asset['versions'][0] ?? null; ?>
      <figure><figcaption><strong><?= e($name) ?></strong>: <a href="<?= e(mediaLink(['id' => $asset['id']])) ?>"><bdi><?= e($asset['title']) ?></bdi></a></figcaption>
        <?php if ($v !== null && $asset['kind'] === 'image' && $v['state'] === 'present'): ?><img alt="" src="<?= e(mediaLink(['file' => $asset['id'], 'v' => $v['id']])) ?>"><?php elseif ($v !== null && $v['state'] === 'present' && in_array($asset['kind'], ['audio', 'video'], true)): ?>
          <<?= $asset['kind'] ?> controls preload="none" src="<?= e(mediaLink(['file' => $asset['id'], 'v' => $v['id']])) ?>"></<?= $asset['kind'] ?>><?php endif; ?>
        <?php if ($v !== null && (int) $v['bytes'] > 0): ?><p><?= e(mediaSize((int) $v['bytes'])) ?><?php if ($v['width'] !== null): ?> · <bdi><?= e($v['width'] . '×' . $v['height']) ?></bdi><?php endif; ?></p><?php endif; ?></figure><?php endforeach; ?></div>
    <?php if ($note !== ''): ?><p class="muted"><?= e($note) ?></p><?php endif;
}

function mediaHeldForm(PDO $db, array $asset): void
{
    $q = $db->prepare("SELECT * FROM media_quarantine WHERE held = ? AND state IN ('held', 'copied')");
    $q->execute([str_starts_with($asset['asset_key'], 'quarantine/') ? substr($asset['asset_key'], 11) : '']);
    $held = $q->fetch(PDO::FETCH_ASSOC);
    if ($held === false) { ?><p class="muted"><?= e(m2L('هذا الملف حجزته الأكاديمية، ويُستعاد من أداة الأكاديمية.', 'The Academy’s own tool held this file and restores it.')) ?></p><?php return; }
    ?><div class="alert"><p><?= e(m2L('سبب الحجز', 'Why it is held')) ?>: <?= e($held['reason']) ?> · <bdi><?= e(mediaTime((int) $held['at'])) ?></bdi></p><p><?= e(m2L('مكانه الأصلي', 'Its own place')) ?>: <bdi class="media-key"><?= e($held['location']) ?></bdi></p>
      <form method="post" action="<?= e(mediaLink(['tab' => 'quarantine'])) ?>"><?php controls('media_restore'); ?><input type="hidden" name="held" value="<?= e((string) $held['id']) ?>"><button class="primary"><?= e(m2L('أعده إلى مكانه', 'Put it back')) ?></button></form></div><?php
}

/** What a preview found, with the button that carries it out. Returns true when it filled the page. */
function mediaWorkspaceResult(PDO $db, ?array $result): bool
{
    $view = $result['view'] ?? null;
    if ($view === null) return false;
    if ($view['kind'] === 'replace'): $c = $view['confirmation']; ?>
      <section class="panel" aria-label="<?= e(m2L('معاينة الاستبدال', 'Replacement preview')) ?>"><h2><?= e(m2L('ما الذي سيتغيّر؟', 'What will change?')) ?></h2>
        <?php mediaCompare([[m2L('الآن', 'Now'), $view['old']], [m2L('بعد الاستبدال', 'After'), $view['new']]]); ?>
        <h3><?= e(m2L('تتغيّر مسودة', 'These drafts change')) ?></h3><ul><?php foreach ($view['places'] as $p): ?><li><?= e($p['label']) ?></li><?php endforeach; ?></ul>
        <?php if ($view['kept'] !== []): ?><h3><?= e(m2L('يبقى على الملف القديم', 'These keep the old file')) ?></h3><ul><?php foreach ($view['kept'] as $u): ?><li><?= e($u['label']) ?> <span class="badge"><?= e(m2L(MEDIA_REF_STATES[$u['state']], MEDIA_REF_STATES_EN[$u['state']])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
        <?php foreach ($view['warnings'] as $warning): ?><p class="alert warn"><?= e($warning) ?></p><?php endforeach; ?>
        <p><?= e(m2L('المستخدمون لا يرون شيئًا الآن: التغيير يصلهم بعد معاينة ونشر القسم نفسه. الملف القديم ورابطه باقيان.', 'Readers see nothing yet: it reaches them after that section is previewed and published. The old file and its address stay.')) ?></p>
        <form method="post" class="row" action="<?= e(mediaLink(['id' => $view['old']['id']])) ?>"><?php controls('media_replace_apply'); ?><input type="hidden" name="id" value="<?= e($view['old']['id']) ?>"><input type="hidden" name="new" value="<?= e($view['new']['id']) ?>">
          <?php foreach ($view['keys'] as $key): ?><input type="hidden" name="places[]" value="<?= e($key) ?>"><?php endforeach; ?><input type="hidden" name="m4_token" value="<?= e($c['token']) ?>">
          <button class="primary"><?= e(m2L('غيّره في هذه المسودات', 'Change it in these drafts')) ?></button> <a class="button quiet" href="<?= e(mediaLink(['id' => $view['old']['id']])) ?>"><?= e(m2L('إلغاء', 'Cancel')) ?></a></form></section>
    <?php else: ?>
      <section class="panel" aria-label="<?= e(m2L('معاينة الحجز', 'Quarantine preview')) ?>"><h2><?= e(m2L('نقل إلى الحجر', 'Move to quarantine')) ?></h2>
        <?php if ($view['blocked'] !== []): ?><div class="alert warn" role="status"><p><?= e(m2L('هذه الملفات لن تُحجز:', 'These files stay:')) ?></p><ul><?php foreach ($view['blocked'] as $c): ?><li><strong><bdi><?= e($c['asset']['title']) ?></bdi></strong>: <?= e(implode(' ', $c['reasons'])) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php if ($view['ok'] !== []): ?><p><?= e(m2L('يُحجز:', 'To be held:')) ?></p><ul><?php foreach ($view['ok'] as $c): ?><li><bdi><?= e($c['asset']['title']) ?></bdi> · <?= e(mediaSize($c['facts']['bytes'])) ?></li><?php endforeach; ?></ul>
        <p><?= e(m2L('تُنسخ الملفات إلى الحجر وتُطابق بصمتها قبل أن تترك مكانها. أي رابط مباشر محفوظ خارج مشروعنا سيتوقف حتى تعيدها.', 'Each file is copied and its digest matched before it leaves its place. A direct link kept outside our project stops working until you put it back.')) ?></p>
        <form method="post" class="row" action="<?= e(mediaLink([])) ?>"><?php controls('media_hold_apply'); ?><input type="hidden" name="ids" value="<?= e(implode(',', $view['ids'])) ?>"><input type="hidden" name="m4_token" value="<?= e($view['confirmation']['token']) ?>">
          <label><?= e(m2L('السبب', 'Reason')) ?> <input name="reason" required maxlength="300"></label><button class="primary"><?= e(m2L('احجزها', 'Hold them')) ?></button><?php else: ?><p><?php endif; ?>
          <a class="button quiet" href="<?= e(mediaLink([])) ?>"><?= e(m2L('إلغاء', 'Cancel')) ?></a><?= $view['ok'] !== [] ? '</form>' : '</p>' ?></section>
    <?php endif;
    return true;
}

function mediaWorkspaceBulkOpen(array $filter): void
{
    ?><form method="post" action="<?= e(mediaLink([])) ?>" data-media-bulk><?php controls('media_hold_preview');
}

function mediaWorkspaceBulkBox(array $row): void
{
    $v = $row['current'];
    $here = $v !== null && in_array($v['state'], ['present', 'damaged', 'quarantined'], true) && !in_array($row['store'], ['pilot', 'quran'], true);
    ?><input type="checkbox" name="ids[]" value="<?= e($row['id']) ?>" aria-label="<?= e(m2L('حدّد', 'Select') . ' ' . $row['title']) ?>" <?= $here ? '' : 'disabled' ?><?php if ($here): ?> data-name="<?= e($row['title'] !== '' ? $row['title'] : $row['asset_key']) ?>" data-url="<?= e(mediaLink(['file' => $row['id'], 'v' => $v['id'], 'download' => 1])) ?>"<?php endif; ?>><?php
}

function mediaWorkspaceBulkClose(array $filter): void
{
    ?><div class="row media-bulk"><?php if ($filter['tab'] !== 'quarantine'): ?><button class="quiet"><?= e(m2L('احجز المحدد إن كان غير مستخدم', 'Hold the selected ones if unused')) ?></button><?php endif; ?>
        <button type="button" class="quiet" data-media-download hidden><?= e(m2L('نزّل المحدد', 'Download the selected ones')) ?></button> <span class="muted" data-media-bulk-line role="status"></span></div></form><?php
    if ($filter['tab'] === 'links' || $filter['tab'] === 'broken'): ?>
      <form method="post" class="row" data-media-links action="<?= e(mediaLink(['tab' => 'links'])) ?>"><?php controls('media_links'); ?><button><?= e(m2L('افحص هل الروابط تعمل', 'Check whether the links work')) ?></button>
        <small class="muted"><?= e(m2L('الخادم يسأل كل موقع عن الرابط مرة واحدة ولا ينزّل شيئًا.', 'The server asks each site about the link once and downloads nothing.')) ?></small> <span role="status"></span></form><?php endif;
}
