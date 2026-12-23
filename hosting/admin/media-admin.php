<?php
declare(strict_types=1);

require_once __DIR__ . '/media-index.php';
require_once __DIR__ . '/media-workspace-view.php';

/*
 * M5-01/02: «مركز الوسائط» (section media_center) and its actions (media_*). Owner only.
 * The page reads the index; a scan and a proof of bytes change nothing outside the index's own tables.
 */

const MEDIA_ADMIN_ACTIONS = ['media_scan', 'media_verify', 'media_folder', ...MEDIA_WORKSPACE_ACTIONS];
/** Actions the page's script calls step by step; they answer in JSON when asked to. */
const MEDIA_ADMIN_JSON = ['media_scan', 'media_verify', ...MEDIA_WORKSPACE_JSON];
const MEDIA_TABS = ['all' => ['كل الملفات', 'All files'], 'unused' => ['غير مستخدم', 'Unused'], 'duplicate' => ['مكرر', 'Duplicates'], 'damaged' => ['تالف', 'Damaged'], 'missing' => ['مفقود', 'Missing'],
    'links' => ['روابط خارجية', 'Outside links'], 'broken' => ['رابط معطل', 'Broken links'], 'quarantine' => ['الحجر', 'Quarantine']];
const MEDIA_FOLDERS_EN = ['app-images' => 'App images', 'logos' => 'Logos', 'banners' => 'Banners', 'covers' => 'Covers', 'academy' => 'Academy', 'stories' => 'Prophet stories', 'seerah' => 'Seerah', 'series' => 'Library series',
    'journeys' => 'Journeys', 'quran' => 'Quran', 'audio' => 'Audio', 'video' => 'Video', 'documents' => 'Documents', 'quarantine' => 'Held for recovery'];
const MEDIA_STATES_EN = ['verified' => 'Sound (digest proven)', 'unchecked' => 'Present, digest not checked', 'damaged' => 'Damaged', 'missing' => 'Missing', 'unknown' => 'Not checked (store unavailable)', 'remote' => 'In Drive, not downloaded',
    'external' => 'On another site', 'bundled' => 'Inside the app', 'quarantined' => 'Held for recovery', 'held' => 'Moved to quarantine', 'broken' => 'Broken link', 'works' => 'Link works', 'unsure' => 'Link state unknown', 'replaced' => 'Earlier version'];
const MEDIA_REF_STATES_EN = ['published' => 'Live', 'draft' => 'Draft', 'scheduled' => 'Scheduled', 'retained' => 'Kept for going back'];
const MEDIA_ROLES = ['original' => ['الأصل', 'Original'], 'served' => ['النسخة المعروضة', 'Served copy'], 'hidden' => ['مخفي', 'Hidden'], 'derivative' => ['مشتق محسَّن', 'Optimised copy'], 'quarantine' => ['محجوز', 'Held']];

function mediaAdminHandles(string $action): bool
{
    return in_array($action, MEDIA_ADMIN_ACTIONS, true);
}

/** How far a scan is, for the page and its script. */
function mediaScanProgress(array $scan): array
{
    $done = count(array_filter($scan['steps'], static fn (array $s): bool => $s['state'] !== 'pending'));
    $next = array_search('pending', array_map(static fn (array $s): string => $s['state'], $scan['steps']), true);
    return ['status' => $scan['status'], 'done' => $done, 'total' => count($scan['steps']), 'next' => $next === false ? '' : mediaStepLabel($next),
        'unread' => array_values(array_map('mediaStepLabel', array_keys(array_filter($scan['steps'], static fn (array $s): bool => $s['state'] === 'unavailable'))))];
}

/** Runs one media_* action: ['notice' => string, 'json' => array, 'to' => query of the page to return to]. */
function mediaAdminAction(PDO $db, array $user, string $action): array
{
    if (!mediaAdminHandles($action)) throw new InvalidArgumentException('Unknown media action');
    if (($user['role'] ?? null) !== 'owner') throw new InvalidArgumentException('مركز الوسائط للمالك فقط.');
    $actor = 'user:' . (int) ($user['id'] ?? 0);
    if (in_array($action, MEDIA_WORKSPACE_ACTIONS, true)) return mediaWorkspaceAction($db, $user, $action);
    switch ($action) {
        case 'media_scan':
            $scan = mediaScanRun($db, $actor, wantsJson() ? 4.0 : 20.0);
            $p = mediaScanProgress($scan);
            return ['json' => $p, 'notice' => match ($p['status']) {
                'running' => m2L("الفحص مستمر ({$p['done']} من {$p['total']}). اضغط «أكمل الفحص».", "The scan is still going ({$p['done']} of {$p['total']}). Press “Continue”."),
                'partial' => m2L('انتهى الفحص ناقصًا: ', 'The scan ended with gaps: ') . implode('، ', $p['unread']) . m2L('. لا يُحكم على أي ملف بأنه غير مستخدم.', '. No file is called unused.'),
                default => m2L('اكتمل الفحص.', 'The scan is complete.'),
            }];
        case 'media_verify':
            $done = mediaVerify($db, wantsJson() ? 6.0 : 20.0, 2147483648, field('id') === '' ? null : field('id'));
            return ['json' => $done, 'to' => field('id') === '' ? [] : ['id' => field('id')],
                'notice' => m2L("فُحصت بصمة {$done['checked']} ملف، منها {$done['damaged']} تالف، والباقي {$done['left']}.", "Checked {$done['checked']} files, {$done['damaged']} damaged, {$done['left']} left.")];
        default:
            mediaSetFolder($db, field('id'), field('folder'));
            return ['to' => ['id' => field('id')], 'notice' => m2L('تغيّر مجلد العرض. مكان الملف ورابطه كما هما.', 'The folder label changed. The file and its address did not move.')];
    }
}

/**
 * Sends one file to the signed-in owner: a picture inside the page, or a download with ranges so it can be resumed.
 * Only the versions the index knows can be asked for, never a path.
 */
function mediaServe(PDO $db, string $id, int $version, bool $download): never
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $asset = mediaAsset($db, $id);
    $row = null;
    foreach ($asset['versions'] ?? [] as $v) if ((int) $v['id'] === $version) $row = $v;
    $path = $row === null || in_array($asset['store'], ['pilot', 'quran'], true) ? null : mediaPath($row['location']);
    if ($path === null || is_link($path) || !is_file($path)) { http_response_code(404); exit; }
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf'];
    $name = preg_replace('/^[a-f0-9]{16}--/', '', basename($row['location'])) ?? 'file';
    $type = $types[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    // Anything that is not a plain picture, sound or film is only ever downloaded: nothing uploaded may run as a page of the dashboard.
    $inline = !$download && preg_match('#^(image|audio|video)/#', $type) === 1;
    $size = filesize($path);
    [$from, $to] = [0, $size - 1];
    header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . ($inline ? $type : 'application/octet-stream'));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . '"');
    if (preg_match('/^bytes=(\d*)-(\d*)$/D', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m) === 1 && $m[1] . $m[2] !== '') {
        [$from, $to] = $m[1] === '' ? [max(0, $size - (int) $m[2]), $size - 1] : [(int) $m[1], $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2])];
        if ($from > $to || $from >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206);
        header("Content-Range: bytes $from-$to/$size");
    }
    header('Content-Length: ' . ($to - $from + 1));
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // a long download must not hold the owner's other pages
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
    while (ob_get_level() > 0) ob_end_clean();
    $in = fopen($path, 'rb');
    if ($in === false) exit;
    fseek($in, $from);
    for ($left = $to - $from + 1; $left > 0 && !feof($in) && !connection_aborted(); $left -= strlen($part)) {
        $part = (string) fread($in, min(1048576, $left));
        if ($part === '') break;
        echo $part;
        flush();
    }
    fclose($in);
    exit;
}

// ---- The page -------------------------------------------------------------------------------------------------------------------------------

function mediaLink(array $query): string
{
    return './?' . http_build_query(['section' => 'media_center'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}

function mediaSize(int $bytes): string
{
    foreach ([[1 << 30, 'ج.ب', 'GB'], [1 << 20, 'م.ب', 'MB'], [1 << 10, 'ك.ب', 'KB']] as [$unit, $ar, $en]) {
        if ($bytes >= $unit) return rtrim(rtrim(number_format($bytes / $unit, $bytes >= 10 * $unit ? 0 : 1, '.', ''), '0'), '.') . ' ' . m2L($ar, $en);
    }
    return $bytes . ' ' . m2L('بايت', 'B');
}

function mediaTime(?int $at): string
{
    return $at === null ? '—' : (new DateTimeImmutable('@' . $at))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i');
}

function mediaFolderName(string $folder): string { return m2L(MEDIA_FOLDERS[$folder] ?? $folder, MEDIA_FOLDERS_EN[$folder] ?? $folder); }
function mediaStateName(string $state): string { return m2L(MEDIA_STATE_LABELS[$state] ?? $state, MEDIA_STATES_EN[$state] ?? $state); }
function mediaStateBadge(string $state): string
{
    $tone = ['verified' => 'published', 'damaged' => 'danger', 'missing' => 'danger', 'broken' => 'danger', 'works' => 'published', 'unknown' => 'warn', 'unchecked' => 'warn'][$state] ?? '';
    return '<span class="badge ' . $tone . '">' . e(mediaStateName($state)) . '</span>';
}

/** A small picture of the file, or a sign of its type. The picture comes through the signed-in route, never from another site. */
function mediaThumb(array $asset, ?array $version): string
{
    if ($asset['kind'] === 'image' && $version !== null && in_array($version['state'], ['present', 'quarantined'], true) && !str_ends_with(strtolower($version['location']), '.svg')) {
        return '<img class="media-thumb" loading="lazy" alt="" src="' . e(mediaLink(['file' => $asset['id'], 'v' => $version['id']])) . '">';
    }
    return '<span class="media-thumb media-type" aria-hidden="true">' . e(['image' => '▧', 'audio' => '♪', 'video' => '▶', 'document' => '≡'][$asset['kind']] ?? '•') . '</span>';
}

function mediaUsageList(array $places): void
{
    if ($places === []) { ?><p class="muted"><?= e(m2L('لا يوجد أي استخدام معروف في آخر فحص.', 'The last scan found no use of it.')) ?></p><?php return; }
    ?><ul class="media-places">
      <?php foreach ($places as $p): ?><li>
        <span><?php if ($p['link'] !== ''): ?><a href="./?<?= e($p['link']) ?>"><?= e($p['label']) ?></a><?php else: ?><?= e($p['label']) ?><?php endif; ?>
          <?php if ($p['copy'] !== null): ?><small>(<?= e(m2L('عبر', 'through')) ?> <a href="<?= e(mediaLink(['id' => $p['copy']])) ?>"><?= e(m2L('نسخة مطابقة', 'an identical copy')) ?></a>)</small><?php endif; ?></span>
        <span><?php foreach ($p['states'] as $s): ?><span class="badge <?= $s === 'published' ? 'published' : '' ?>"><?= e(m2L(MEDIA_REF_STATES[$s], MEDIA_REF_STATES_EN[$s])) ?></span> <?php endforeach; ?></span>
      </li><?php endforeach; ?>
    </ul><?php
}

function mediaScanPanel(PDO $db): void
{
    $last = mediaLatestScan($db);
    $open = mediaOpenScan($db);
    $space = mediaSpace($db);
    ?>
    <section class="panel media-status" aria-label="<?= e(m2L('حالة الفحص والمساحة', 'Scan and space')) ?>">
      <div class="media-facts">
        <div><strong><?= e(mediaSize($space['physical'])) ?></strong><span><?= e(m2L('المساحة الفعلية على القرص', 'Really used on disk')) ?></span></div>
        <div><strong><?= e(mediaSize($space['logical'])) ?></strong><span><?= e(m2L('مجموع أحجام الملفات', 'Sum of file sizes')) ?></span></div>
        <div><strong><?= e(mediaSize($space['quota'])) ?></strong><span><?= e(m2L('حصة وسائط الأكاديمية', 'Academy media quota')) ?></span></div>
        <div><strong><?= e($space['free'] === null ? '—' : mediaSize($space['free'])) ?></strong><span><?= e(m2L('المتاح على القرص', 'Free on disk')) ?></span></div>
      </div>
      <p><?= e(m2L('الأصول', 'Originals')) ?>: <?= e(mediaSize($space['roles']['original'])) ?> · <?= e(m2L('نسخ معروضة', 'Served copies')) ?>: <?= e(mediaSize($space['roles']['served'])) ?> · <?= e(m2L('مشتقات', 'Optimised')) ?>: <?= e(mediaSize($space['roles']['derivative'])) ?> · <?= e(m2L('الحجر', 'Held')) ?>: <?= e(mediaSize($space['roles']['quarantine'])) ?></p>
      <?php if ($last === null): ?>
        <p class="alert warn" role="status"><?= e(m2L('لم يُفحص شيء بعد. الفحص يقرأ فقط: لا ينقل ملفًا ولا يحذفه.', 'Nothing was scanned yet. A scan only reads: it moves and deletes nothing.')) ?></p>
      <?php elseif ($last['status'] === 'partial'): ?>
        <div class="alert warn" role="status"><?= e(m2L('آخر فحص ناقص، فلا يُحكم على أي ملف بأنه غير مستخدم أو يمكن إزالته:', 'The last scan has gaps, so no file is called unused or removable:')) ?>
          <ul><?php foreach ($last['steps'] as $name => $s): if ($s['state'] === 'unavailable'): ?><li><?= e(mediaStepLabel($name)) ?>: <?= e($s['error']) ?></li><?php endif; endforeach; ?></ul></div>
      <?php endif; ?>
      <div class="row">
        <form method="post" action="<?= e(mediaLink([])) ?>" data-media-steps="scan"><?php controls('media_scan'); ?>
          <button class="primary"><?= e($open !== null ? m2L('أكمل الفحص', 'Continue the scan') : m2L('افحص كل الوسائط', 'Scan all media')) ?></button></form>
        <form method="post" action="<?= e(mediaLink([])) ?>" data-media-steps="verify"><?php controls('media_verify'); ?>
          <button class="quiet"><?= e(m2L('افحص بصمات الملفات', 'Prove the files’ digests')) ?></button></form>
        <span class="muted" data-media-progress role="status"><?php if ($last !== null): ?><?= e(m2L('آخر فحص مكتمل القراءة:', 'Last finished scan:')) ?> <bdi><?= e(mediaTime((int) $last['finished_at'])) ?></bdi> (<?= e(m2L('القاهرة', 'Cairo')) ?>)<?php endif; ?></span>
      </div>
      <?php $notes = $last === null ? [] : array_merge(...array_values(array_map(static fn (array $s): array => $s['notes'] ?? [], $last['steps']))); if ($notes !== []): ?>
        <ul><?php foreach ($notes as $note): ?><li><small><?= e($note) ?></small></li><?php endforeach; ?></ul><?php endif; ?>
    </section>
    <?php
}

function mediaAssetView(PDO $db, string $id): void
{
    $asset = mediaAsset($db, $id);
    if ($asset === null) { ?><p class="alert warn"><?= e(m2L('الملف غير موجود في الفهرس.', 'This file is not in the index.')) ?></p><?php return; }
    $scan = mediaLatestScan($db);
    $verdict = mediaRemovalVerdict($db, $id);
    $live = array_values(array_filter($asset['versions'], static fn (array $v): bool => !in_array($v['state'], ['missing', 'replaced'], true)));
    $first = $live[0] ?? $asset['versions'][0] ?? null;
    ?>
    <p><a href="<?= e(mediaLink([])) ?>"><?= e(m2L('كل الوسائط', 'All media')) ?></a></p>
    <section class="panel media-asset">
      <div class="media-asset-head"><?= mediaThumb($asset, $first) ?>
        <div><h2><bdi><?= e($asset['title'] !== '' ? $asset['title'] : $asset['asset_key']) ?></bdi></h2>
          <p><bdi class="media-key"><?= e($asset['asset_key']) ?></bdi></p>
          <p><?= $first === null ? '' : mediaStateBadge(mediaStateOf($first, $scan, $asset['store'])) ?> <span class="badge"><?= e(m2L(MEDIA_STORES[$asset['store']] ?? $asset['store'], ucfirst($asset['store']))) ?></span>
            <?php foreach (mediaFoldersOf($asset) as $folder): ?><span class="badge"><?= e(mediaFolderName($folder)) ?></span> <?php endforeach; ?></p>
          <?php if ($asset['note'] !== ''): ?><p class="muted"><?= e($asset['note']) ?></p><?php endif; ?></div></div>
      <h3><?= e(m2L('أين يُستخدم؟', 'Where is it used?')) ?></h3>
      <?php mediaUsageList(mediaUsage($db, $id)); ?>
      <h3><?= e(m2L('هل يمكن إزالته بأمان؟', 'Can it leave safely?')) ?></h3>
      <?php if ($verdict['allowed']): ?><p class="alert" role="status"><?= e(m2L('نعم: لا يستخدمه شيء في آخر فحص كامل.', 'Yes: nothing uses it in the last complete scan.')) ?></p>
      <?php else: ?><div class="alert warn" role="status"><?= e(m2L('لا، للأسباب التالية:', 'No, because:')) ?><ul><?php foreach ($verdict['reasons'] as $reason): ?><li><?= e($reason) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      <?php mediaWorkspaceActions($db, $asset, $verdict); ?>
      <h3><?= e(m2L('النسخ والأماكن', 'Versions and places')) ?></h3>
      <div class="media-scroll"><table class="data-table"><thead><tr><th><?= e(m2L('النسخة', 'Version')) ?></th><th><?= e(m2L('الدور', 'Role')) ?></th><th><?= e(m2L('الحالة', 'State')) ?></th><th><?= e(m2L('الحجم', 'Size')) ?></th><th><?= e(m2L('المكان والبصمة', 'Place and digest')) ?></th><th></th></tr></thead><tbody>
        <?php foreach ($asset['versions'] as $v): $state = mediaStateOf($v, $scan, $asset['store']); ?><tr>
          <td><?= e((string) $v['version']) ?></td><td><?= e(m2L(...(MEDIA_ROLES[$v['role']] ?? [$v['role'], $v['role']]))) ?></td>
          <td><?= mediaStateBadge($state) ?><?php if ($v['detail'] !== ''): ?><br><small><?= e($v['detail']) ?></small><?php endif; ?><?php if ($v['checked_at'] !== null): ?><br><small><?= e(m2L('فُحصت بصمته', 'Proven')) ?> <bdi><?= e(mediaTime((int) $v['checked_at'])) ?></bdi></small><?php endif; ?></td>
          <td><?= e(mediaSize((int) $v['bytes'])) ?><?php if ($v['width'] !== null): ?><br><small><bdi><?= e($v['width'] . '×' . $v['height']) ?></bdi></small><?php endif; ?></td>
          <td><bdi class="media-key"><?= e($v['location']) ?></bdi><?php if ($v['sha256'] !== ''): ?><br><small><bdi class="media-key"><?= e($v['sha256']) ?></bdi></small><?php endif; ?></td>
          <td><?php if (in_array($v['state'], ['present', 'damaged', 'quarantined'], true) && !in_array($asset['store'], ['quran', 'pilot'], true)): ?><a class="button quiet" href="<?= e(mediaLink(['file' => $id, 'v' => $v['id'], 'download' => 1])) ?>"><?= e(m2L('تنزيل', 'Download')) ?></a><?php endif; ?></td>
        </tr><?php endforeach; ?></tbody></table></div>
      <?php if ($asset['store'] !== 'quarantine'): ?>
      <form method="post" class="row" action="<?= e(mediaLink(['id' => $id])) ?>"><?php controls('media_folder'); ?><input type="hidden" name="id" value="<?= e($id) ?>">
        <label><?= e(m2L('مجلد العرض', 'Folder label')) ?> <select name="folder"><option value=""><?= e(m2L('تلقائي', 'Automatic')) ?> (<?= e(mediaFolderName($asset['place'])) ?>)</option>
          <?php foreach (MEDIA_FOLDERS_MANUAL as $folder): ?><option value="<?= e($folder) ?>" <?= $asset['folder'] === $folder ? 'selected' : '' ?>><?= e(mediaFolderName($folder)) ?></option><?php endforeach; ?></select></label>
        <button><?= e(m2L('انقله في العرض', 'File it here')) ?></button> <small class="muted"><?= e(m2L('تنظيم فقط: الملف ورابطه لا يتحركان.', 'Only a label: the file and its address do not move.')) ?></small></form><?php endif; ?>
    </section>
    <?php
}

function mediaAdminView(PDO $db, array $user, ?array $result = null): void
{
    $get = static fn (string $name): string => is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
    mediaMigrate($db);
    if (mediaWorkspaceResult($db, $result)) return;
    if ($get('id') !== '') { mediaAssetView($db, $get('id')); return; }
    $filter = ['tab' => isset(MEDIA_TABS[$get('tab')]) ? $get('tab') : 'all', 'folder' => isset(MEDIA_FOLDERS[$get('folder')]) ? $get('folder') : '', 'q' => mb_substr($get('q'), 0, 100), 'sort' => $get('sort') === 'size' ? 'size' : '', 'page' => $get('page')];
    $counts = mediaCounts($db);
    $list = mediaList($db, $filter);
    mediaScanPanel($db);
    mediaWorkspaceUpload($db, $filter['folder']);
    ?>
    <div class="media-layout">
      <nav class="panel media-tree" aria-label="<?= e(m2L('مجلدات مركز الوسائط', 'Media folders')) ?>">
        <h2><?= e(m2L('مركز الوسائط', 'Media center')) ?></h2>
        <ul><li><a href="<?= e(mediaLink(['tab' => $filter['tab'] === 'all' ? '' : $filter['tab']])) ?>" <?= $filter['folder'] === '' ? 'aria-current="true"' : '' ?>><?= e(m2L('كل المجلدات', 'All folders')) ?></a></li>
          <?php foreach (array_keys(MEDIA_FOLDERS) as $folder): ?><li><a href="<?= e(mediaLink(['folder' => $folder])) ?>" <?= $filter['folder'] === $folder ? 'aria-current="true"' : '' ?>><span><?= e(mediaFolderName($folder)) ?></span> <small><?= e((string) $counts['folders'][$folder]) ?></small></a></li><?php endforeach; ?></ul>
      </nav>
      <section class="panel media-files" aria-label="<?= e(m2L('الملفات', 'Files')) ?>">
        <nav class="media-tabs" aria-label="<?= e(m2L('حالة الملفات', 'File state')) ?>"><?php foreach (MEDIA_TABS as $tab => $names): ?>
          <a href="<?= e(mediaLink(['tab' => $tab === 'all' ? '' : $tab, 'folder' => $filter['folder']])) ?>" <?= $filter['tab'] === $tab ? 'aria-current="true"' : '' ?>><?= e(m2L(...$names)) ?> <small><?= e((string) $counts['tabs'][$tab]) ?></small></a><?php endforeach; ?></nav>
        <form method="get" class="row" role="search"><input type="hidden" name="section" value="media_center"><?php foreach (['tab', 'folder'] as $keep): if ($filter[$keep] !== '' && $filter[$keep] !== 'all'): ?><input type="hidden" name="<?= $keep ?>" value="<?= e($filter[$keep]) ?>"><?php endif; endforeach; ?>
          <label><?= e(m2L('ابحث بالاسم أو بمكان الاستخدام', 'Search by name or by place of use')) ?> <input type="search" name="q" value="<?= e($filter['q']) ?>"></label>
          <label><?= e(m2L('الترتيب', 'Order')) ?> <select name="sort"><option value=""><?= e(m2L('الاسم', 'Name')) ?></option><option value="size" <?= $filter['sort'] === 'size' ? 'selected' : '' ?>><?= e(m2L('الأكبر حجمًا', 'Largest')) ?></option></select></label>
          <button class="quiet"><?= e(m2L('ابحث', 'Search')) ?></button></form>
        <?php if ($list['rows'] === []): ?><p class="muted"><?= e($filter['tab'] === 'unused' && (mediaLatestScan($db)['status'] ?? '') !== 'complete' ? m2L('لا يُعرف غير المستخدم قبل فحص كامل.', 'Unused files are only known after a complete scan.') : m2L('لا توجد ملفات هنا.', 'No files here.')) ?></p>
        <?php else: ?>
        <?php mediaWorkspaceBulkOpen($filter); ?>
        <ul class="media-list">
          <?php foreach ($list['rows'] as $row): $v = $row['current']; ?><li>
            <?php mediaWorkspaceBulkBox($row); ?>
            <?= mediaThumb($row, $v) ?>
            <div class="media-name"><a href="<?= e(mediaLink(['id' => $row['id']])) ?>"><bdi><?= e($row['title'] !== '' ? $row['title'] : $row['asset_key']) ?></bdi></a>
              <small><?= e(m2L(MEDIA_STORES[$row['store']], ucfirst($row['store']))) ?><?php if ($v !== null && (int) $v['bytes'] > 0): ?> · <?= e(mediaSize((int) $v['bytes'])) ?><?php endif; ?><?php if ($row['physical'] > 1): ?> · <?= e($row['physical'] . ' ' . m2L('نسخ على القرص', 'copies on disk')) ?><?php endif; ?></small></div>
            <div class="media-facts-line"><?= mediaStateBadge($row['shown']) ?> <span class="badge"><?= e((int) $row['places'] === 0 ? m2L('بلا استخدام', 'No use') : m2L('مستخدم في ' . mediaPlaces((int) $row['places']), 'Used in ' . $row['places'])) ?></span></div>
          </li><?php endforeach; ?></ul>
        <?php mediaWorkspaceBulkClose($filter); ?>
        <?php if ($list['pages'] > 1): ?><nav class="row" aria-label="<?= e(m2L('الصفحات', 'Pages')) ?>">
          <?php if ($list['page'] > 1): ?><a class="button quiet" href="<?= e(mediaLink(['page' => $list['page'] - 1] + $filter)) ?>"><?= e(m2L('السابق', 'Previous')) ?></a><?php endif; ?>
          <span><?= e($list['page'] . ' / ' . $list['pages']) ?></span>
          <?php if ($list['page'] < $list['pages']): ?><a class="button quiet" href="<?= e(mediaLink(['page' => $list['page'] + 1] + $filter)) ?>"><?= e(m2L('التالي', 'Next')) ?></a><?php endif; ?></nav><?php endif; ?>
        <?php endif; ?>
      </section>
    </div>
    <?php
}
