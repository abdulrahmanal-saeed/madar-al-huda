<?php
declare(strict_types=1);

require_once __DIR__ . '/media-index.php';
require_once __DIR__ . '/m4-preview.php';

/*
 * M5-02 (REQ-207): what the owner does with media: upload many files with resume, describe them, make a lighter copy of a picture,
 * put another file in one place or in all of them, and hold an unused file in quarantine until it is wanted again.
 *
 * - Nothing is overwritten: a file is stored under its own SHA-256, a changed picture is another file, and an old address keeps its bytes.
 * - A replacement writes drafts only. Readers see it after the usual preview and publication of that domain.
 * - Replacing and holding run from a single-use confirmation, and the uses of the file are read again at that moment, inside the
 *   transaction that writes: a use that appeared after the preview stops everything.
 * - Nothing is deleted for good. A held file is a verified copy, with the reason, the date and the way back.
 */

const MEDIA_UPLOAD_CHUNK = 8 * 1024 * 1024;
const MEDIA_UPLOAD_MAX = 512 * 1024 * 1024;
const MEDIA_UPLOAD_TTL = 172800;
const MEDIA_UPLOAD_OPEN = 60;
const MEDIA_UPLOAD_TYPES = ['png' => ['image/png'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'webp' => ['image/webp'], 'gif' => ['image/gif'], 'mp3' => ['audio/mpeg'],
    'mp4' => ['video/mp4', 'application/mp4'], 'pdf' => ['application/pdf']];
const MEDIA_IMAGE_PIXELS = 24000000;
const MEDIA_WORKSPACE_DOMAIN = 'media.workspace';
const MEDIA_HOLD_STORES = ['files', 'library', 'site'];
const MEDIA_HOLD_BYTES = 2 * 1024 * 1024 * 1024;

function mediaWorkspaceMigrate(PDO $db): void
{
    mediaMigrate($db);
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec("CREATE TABLE IF NOT EXISTS media_uploads(id TEXT PRIMARY KEY, name TEXT NOT NULL, folder TEXT NOT NULL DEFAULT '', bytes INTEGER NOT NULL, sha256 TEXT NOT NULL,
        received INTEGER NOT NULL DEFAULT 0, actor TEXT NOT NULL, created_at INTEGER NOT NULL, UNIQUE(actor, sha256))");
    $db->exec("CREATE TABLE IF NOT EXISTS media_replacements(id INTEGER PRIMARY KEY AUTOINCREMENT, old_asset TEXT NOT NULL, new_asset TEXT NOT NULL, places TEXT NOT NULL,
        actor TEXT NOT NULL, at INTEGER NOT NULL, undone_at INTEGER)");
    $db->exec("CREATE TABLE IF NOT EXISTS media_quarantine(id INTEGER PRIMARY KEY AUTOINCREMENT, asset_id TEXT NOT NULL, store TEXT NOT NULL, asset_key TEXT NOT NULL, title TEXT NOT NULL DEFAULT '',
        location TEXT NOT NULL, held TEXT NOT NULL, sha256 TEXT NOT NULL, bytes INTEGER NOT NULL, mtime INTEGER NOT NULL, record TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL,
        state TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL, restored_at INTEGER, restored_to TEXT NOT NULL DEFAULT '')");
    $done[$db] = true;
}

function mediaWorkspaceOwner(array $user): string
{
    if (($user['role'] ?? null) !== 'owner') throw new InvalidArgumentException('مركز الوسائط للمالك فقط.');
    return 'user:' . (int) ($user['id'] ?? 0);
}

/** A private folder of the workspace, made on first use. */
function mediaPrivateFolder(string $place): string
{
    $dir = $place === 'uploads' ? storage() . '/media-uploads' : mediaRoot($place);
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('Media folder unavailable');
    return $dir;
}

function mediaFilesQuota(): int
{
    $set = getenv('MADAR_MEDIA_QUOTA_BYTES');
    $bytes = $set === false ? false : filter_var($set, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $bytes === false ? 4 * 1024 * 1024 * 1024 : $bytes;
}

function mediaFilesUsed(PDO $db): int
{
    return (int) $db->query('SELECT COALESCE(SUM(bytes), 0) FROM media_files')->fetchColumn();
}

function mediaCapacity(PDO $db, int $incoming): void
{
    $open = (int) $db->query('SELECT COALESCE(SUM(bytes), 0) FROM media_uploads')->fetchColumn();
    if (mediaFilesUsed($db) + $open + $incoming > mediaFilesQuota()) throw new InvalidArgumentException('مساحة مركز الوسائط ممتلئة (' . intdiv(mediaFilesQuota(), 1048576) . ' ميجابايت). احجز ملفات غير مستخدمة أو ارفع الحصة.');
    academyMediaDiskCheck(mediaPrivateFolder('files'), $incoming);
}

// ---- Uploading ------------------------------------------------------------------------------------------------------------------------------

function mediaUploadPath(string $id): string
{
    if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) throw new InvalidArgumentException('رفع غير معروف.');
    return mediaPrivateFolder('uploads') . "/$id.part";
}

/** A name for people: the last part, without control characters. It is never used as a path. */
function mediaUploadName(string $name): string
{
    $name = trim(preg_replace('/[\x00-\x1f\x7f]+/u', '', basename(str_replace('\\', '/', $name))) ?? '');
    if ($name === '' || mb_strlen($name) > 150 || !mb_check_encoding($name, 'UTF-8')) throw new InvalidArgumentException('اسم الملف غير صالح.');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!isset(MEDIA_UPLOAD_TYPES[$ext])) throw new InvalidArgumentException('النوع غير مدعوم. المقبول: ' . strtoupper(implode('، ', array_keys(MEDIA_UPLOAD_TYPES))) . '.');
    return $name;
}

/** Opens an upload, or continues the one this owner already began with the same bytes. A file that is already here is not taken twice. */
function mediaUploadStart(PDO $db, array $user, string $name, int $bytes, string $sha256, string $folder = '', ?int $now = null): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    $now ??= time();
    $name = mediaUploadName($name);
    if ($bytes < 32 || $bytes > MEDIA_UPLOAD_MAX) throw new InvalidArgumentException('حجم الملف غير مقبول (حتى ' . intdiv(MEDIA_UPLOAD_MAX, 1048576) . ' ميجابايت).');
    if (preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) throw new InvalidArgumentException('بصمة الملف غير صالحة.');
    if ($folder !== '' && !in_array($folder, MEDIA_FOLDERS_MANUAL, true)) $folder = '';
    return locked($db, static function () use ($db, $actor, $name, $bytes, $sha256, $folder, $now): array {
        $q = $db->prepare("SELECT v.asset_id FROM media_versions v JOIN media_assets a ON a.id = v.asset_id WHERE v.sha256 = ? AND v.state = 'present' AND v.checked_at IS NOT NULL AND a.store NOT IN ('quarantine', 'pilot') ORDER BY a.store = 'files' DESC LIMIT 1");
        $q->execute([$sha256]);
        if (($same = $q->fetchColumn()) !== false) return ['duplicate' => $same];
        $stale = $db->prepare('SELECT id FROM media_uploads WHERE created_at < ?');
        $stale->execute([$now - MEDIA_UPLOAD_TTL]);
        foreach ($stale->fetchAll(PDO::FETCH_COLUMN) as $old) mediaUploadDrop($db, (string) $old);
        $q = $db->prepare('SELECT * FROM media_uploads WHERE actor = ? AND sha256 = ?');
        $q->execute([$actor, $sha256]);
        if (($open = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
            if ((int) $open['bytes'] !== $bytes) throw new InvalidArgumentException('حجم الملف لا يطابق الرفع المفتوح.');
            // The disk is the truth about what arrived: a chunk whose answer was lost is already in the file.
            clearstatcache();
            $held = is_file(mediaUploadPath($open['id'])) ? (int) filesize(mediaUploadPath($open['id'])) : 0;
            if ($held > $bytes) $held = 0;
            if ($held === 0) file_put_contents(mediaUploadPath($open['id']), '');
            $db->prepare('UPDATE media_uploads SET received = ?, name = ?, folder = ?, created_at = ? WHERE id = ?')->execute([$held, $name, $folder, $now, $open['id']]);
            return ['uploadId' => $open['id'], 'received' => $held, 'chunkBytes' => mediaUploadChunkBytes()];
        }
        if ((int) $db->query('SELECT COUNT(*) FROM media_uploads')->fetchColumn() >= MEDIA_UPLOAD_OPEN) throw new InvalidArgumentException('عمليات رفع مفتوحة كثيرة. أكملها أو ألغِها أولًا.');
        mediaCapacity($db, $bytes);
        $id = bin2hex(random_bytes(16));
        if (file_put_contents(mediaUploadPath($id), '') === false) throw new RuntimeException('Upload could not start');
        @chmod(mediaUploadPath($id), 0600);
        $db->prepare('INSERT INTO media_uploads VALUES(?,?,?,?,?,0,?,?)')->execute([$id, $name, $folder, $bytes, $sha256, $actor, $now]);
        return ['uploadId' => $id, 'received' => 0, 'chunkBytes' => mediaUploadChunkBytes()];
    });
}

/** What one request may carry on this server, never more than our own limit. */
function mediaUploadChunkBytes(): int
{
    $bytes = static function (string $name): int {
        $value = trim((string) ini_get($name));
        return $value === '' || $value === '0' ? PHP_INT_MAX : (int) $value * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($value, -1))] ?? 1);
    };
    return max(65536, min(MEDIA_UPLOAD_CHUNK, $bytes('upload_max_filesize'), $bytes('post_max_size') - 65536));
}

function mediaUploadRow(PDO $db, string $actor, string $id): array
{
    $q = $db->prepare('SELECT * FROM media_uploads WHERE id = ? AND actor = ?');
    $q->execute([$id, $actor]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('الرفع غير موجود أو انتهت مهلته. ابدأ رفع هذا الملف من جديد.');
}

/** Adds one part. A part that already arrived is answered with what is held, so the page goes on from there. */
function mediaUploadPart(PDO $db, array $user, string $id, int $offset, string $data): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    return locked($db, static function () use ($db, $actor, $id, $offset, $data): array {
        $row = mediaUploadRow($db, $actor, $id);
        $path = mediaUploadPath($id);
        clearstatcache(true, $path);
        $held = is_file($path) ? (int) filesize($path) : throw new InvalidArgumentException('الرفع غير موجود أو انتهت مهلته. ابدأ رفع هذا الملف من جديد.');
        if ($offset < $held) return ['received' => $held];
        if ($offset > $held || $data === '' || strlen($data) > MEDIA_UPLOAD_CHUNK || $offset + strlen($data) > (int) $row['bytes']) throw new InvalidArgumentException('الجزء غير مقبول. المستلَم ' . $held . ' بايت.');
        if (file_put_contents($path, $data, FILE_APPEND | LOCK_EX) !== strlen($data)) {
            // A full disk leaves half a part: cut it off so the next try starts clean.
            $handle = @fopen($path, 'r+b');
            if ($handle !== false) { ftruncate($handle, $held); fclose($handle); }
            throw new InvalidArgumentException('تعذّرت كتابة الجزء. راجع المساحة ثم أعد المحاولة.');
        }
        $db->prepare('UPDATE media_uploads SET received = ? WHERE id = ?')->execute([$held + strlen($data), $id]);
        return ['received' => $held + strlen($data)];
    });
}

function mediaUploadDrop(PDO $db, string $id): void
{
    @unlink(mediaUploadPath($id));
    $db->prepare('DELETE FROM media_uploads WHERE id = ?')->execute([$id]);
}

function mediaUploadCancel(PDO $db, array $user, string $id): void
{
    mediaWorkspaceMigrate($db);
    mediaUploadRow($db, mediaWorkspaceOwner($user), $id);
    mediaUploadDrop($db, $id);
}

/** The real type of the bytes, whatever the name says. Refuses what is not exactly one of the accepted types. */
function mediaCheckFile(string $path, string $name): array
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $ok = in_array($mime, MEDIA_UPLOAD_TYPES[$ext] ?? [], true);
    if (!$ok && $ext === 'mp3' && $mime === 'application/octet-stream') $ok = preg_match('/^(?:ID3|\xff[\xe2-\xff])/', (string) file_get_contents($path, false, null, 0, 4)) === 1;
    if (!$ok) throw new InvalidArgumentException('محتوى الملف ليس ' . strtoupper($ext) . ' (وُجد ' . $mime . '). لم يُحفظ.');
    $facts = ['ext' => $ext === 'jpeg' ? 'jpg' : $ext, 'kind' => mediaKind($name), 'width' => null, 'height' => null];
    if ($facts['kind'] === 'image') {
        $size = @getimagesize($path);
        if ($size === false || $size[0] < 1 || $size[1] < 1) throw new InvalidArgumentException('الصورة تالفة ولا يمكن قراءتها. لم تُحفظ.');
        [$facts['width'], $facts['height']] = [$size[0], $size[1]];
    }
    return $facts;
}

function mediaUploadFinish(PDO $db, array $user, string $id): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    $row = mediaUploadRow($db, $actor, $id);
    $path = mediaUploadPath($id);
    clearstatcache(true, $path);
    if ((int) @filesize($path) !== (int) $row['bytes']) throw new InvalidArgumentException('الرفع غير مكتمل: المستلَم ' . (int) @filesize($path) . ' من ' . $row['bytes'] . ' بايت.');
    try {
        if (!hash_equals($row['sha256'], (string) hash_file('sha256', $path))) throw new InvalidArgumentException('بصمة ما وصل تختلف عن الملف الأصلي. أعد رفع هذا الملف.');
        $facts = mediaCheckFile($path, $row['name']);
        $asset = mediaKeep($db, $actor, $path, $row['sha256'], (int) $row['bytes'], $facts, $row['name'], $row['folder']);
    } catch (InvalidArgumentException $failure) {
        mediaUploadDrop($db, $id);
        throw $failure;
    }
    mediaUploadDrop($db, $id);
    return ['asset' => $asset];
}

/** Puts a checked file in the store under its own digest and in the index at once. The source is moved. */
function mediaKeep(PDO $db, string $actor, string $from, string $sha, int $bytes, array $facts, string $name, string $folder = '', string $parent = '', array $recipe = []): string
{
    $key = $sha . '.' . $facts['ext'];
    $target = mediaPrivateFolder('files') . '/' . $key;
    clearstatcache(true, $target);
    if (is_file($target)) {
        if (!hash_equals($sha, (string) hash_file('sha256', $target))) throw new RuntimeException('Stored media does not match its digest');
        @unlink($from);
    } elseif (!@rename($from, $target)) throw new RuntimeException('Media could not be stored');
    @chmod($target, 0600);
    return locked($db, static function () use ($db, $actor, $key, $sha, $bytes, $facts, $name, $folder, $parent, $recipe, $target): string {
        $db->prepare('INSERT OR IGNORE INTO media_files(file_key, sha256, bytes, kind, width, height, name, parent, recipe, actor, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$key, $sha, $bytes, $facts['kind'], $facts['width'], $facts['height'], $name, $parent, $recipe === [] ? '' : json_encode($recipe, JSON_THROW_ON_ERROR), $actor, time()]);
        $id = mediaNote($db, 'files', $key, $parent === '' ? 'original' : 'derivative', 'files:' . $key, $target, $sha, ['title' => $name, 'place' => mediaFilesPlace($facts['kind'])] + $facts);
        if ($folder !== '') $db->prepare('UPDATE media_assets SET folder = ? WHERE id = ?')->execute([$folder, $id]);
        return $id;
    });
}

/** Writes one proven file into the index without waiting for a scan. */
function mediaNote(PDO $db, string $store, string $key, string $role, string $location, string $path, string $sha, array $facts): string
{
    clearstatcache(true, $path);
    $stat = @stat($path);
    if ($stat === false) throw new RuntimeException('Media file unavailable');
    $id = mediaAssetId($store, $key);
    $now = time();
    $scan = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM media_scans')->fetchColumn();
    $db->prepare('INSERT INTO media_assets(id, store, asset_key, kind, title, place, protected, note, created_at, updated_at) VALUES(?,?,?,?,?,?,0,?,?,?) ON CONFLICT(id) DO UPDATE SET updated_at = excluded.updated_at')
        ->execute([$id, $store, $key, mediaKind($location), $facts['title'] ?? basename($key), $facts['place'] ?? '', '', $now, $now]);
    $q = $db->prepare("SELECT id FROM media_versions WHERE asset_id = ? AND location = ? AND sha256 = ? ORDER BY id DESC LIMIT 1");
    $q->execute([$id, $location, $sha]);
    $state = $store === 'quarantine' ? 'quarantined' : 'present';
    $inode = (int) $stat['ino'] > 0 ? $stat['dev'] . ':' . $stat['ino'] : '';
    if (($have = $q->fetchColumn()) !== false) {
        $db->prepare("UPDATE media_versions SET state = ?, detail = '', bytes = ?, disk = ?, inode = ?, mtime = ?, checked_at = ?, last_scan = ? WHERE id = ?")->execute([$state, $stat['size'], academyGcDiskBytes($stat), $inode, $stat['mtime'], $now, $scan, $have]);
        return $id;
    }
    $q = $db->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM media_versions WHERE asset_id = ?');
    $q->execute([$id]);
    $db->prepare("INSERT INTO media_versions(asset_id, version, role, location, bytes, disk, inode, mtime, sha256, declared, mime, width, height, state, checked_at, first_seen, last_scan) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$id, (int) $q->fetchColumn(), $role, $location, $stat['size'], academyGcDiskBytes($stat), $inode, $stat['mtime'], $sha, $store === 'files' ? $sha : '', (string) (new finfo(FILEINFO_MIME_TYPE))->file($path), $facts['width'] ?? null, $facts['height'] ?? null, $state, $now, $now, $scan]);
    return $id;
}

/** The file of an asset that is here now, proven again: [path, version row]. */
function mediaCurrentFile(PDO $db, string $id): array
{
    $asset = mediaAsset($db, $id) ?? throw new InvalidArgumentException('الملف غير موجود في الفهرس.');
    if (in_array($asset['store'], ['quarantine', 'pilot', 'quran', 'external', 'bundled'], true)) throw new InvalidArgumentException('هذا الملف لا يُستخدم من هنا.');
    foreach ($asset['versions'] as $v) {
        if ($v['state'] !== 'present') continue;
        $path = mediaPath($v['location']);
        if ($path === null || is_link($path) || !is_file($path)) continue;
        $sha = (string) hash_file('sha256', $path);
        if ($v['sha256'] !== '' && !hash_equals($v['sha256'], $sha)) throw new InvalidArgumentException('الملف تغيّر أو تلف منذ آخر فحص. أعد الفحص أولًا.');
        return [$path, ['sha256' => $sha, 'bytes' => (int) filesize($path)] + $v, $asset];
    }
    throw new InvalidArgumentException('لا يوجد ملف سليم على القرص لهذا العنصر.');
}

// ---- Describing -----------------------------------------------------------------------------------------------------------------------------

const MEDIA_META_FIELDS = ['title_ar' => 150, 'title_en' => 150, 'alt_ar' => 300, 'alt_en' => 300, 'tags' => 300, 'credit' => 300];

function mediaMeta(PDO $db, string $id): array
{
    mediaMigrate($db);
    $q = $db->prepare('SELECT * FROM media_meta WHERE asset_id = ?');
    $q->execute([$id]);
    return ($q->fetch(PDO::FETCH_ASSOC) ?: []) + array_fill_keys(array_keys(MEDIA_META_FIELDS), '');
}

function mediaMetaSave(PDO $db, array $user, string $id, array $input): void
{
    $actor = mediaWorkspaceOwner($user);
    if (mediaAsset($db, $id) === null) throw new InvalidArgumentException('الملف غير موجود في الفهرس.');
    $row = [];
    foreach (MEDIA_META_FIELDS as $name => $limit) {
        $value = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($input[$name] ?? '')) ?? '');
        if (mb_strlen($value) > $limit) throw new InvalidArgumentException('النص أطول من المسموح (' . $limit . ' حرفًا).');
        $row[$name] = $value;
    }
    $db->prepare('INSERT OR REPLACE INTO media_meta(asset_id, title_ar, title_en, alt_ar, alt_en, tags, credit, actor, updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$id, ...array_values($row), $actor, time()]);
}

// ---- A lighter copy of a picture ------------------------------------------------------------------------------------------------------------

const MEDIA_OPTIMIZE_EDGES = [0, 2048, 1600, 1080, 720, 512];
const MEDIA_OPTIMIZE_FORMATS = ['webp', 'jpg', 'png'];

/**
 * Makes a smaller copy and keeps it beside the original, which is never touched. Returns the two sizes; when the copy is not smaller
 * nothing is kept and the owner is told.
 */
function mediaOptimize(PDO $db, array $user, string $id, int $edge, string $format, int $quality): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    if (!in_array($edge, MEDIA_OPTIMIZE_EDGES, true) || !in_array($format, MEDIA_OPTIMIZE_FORMATS, true) || $quality < 40 || $quality > 95) throw new InvalidArgumentException('إعداد الضغط غير مقبول.');
    if (!function_exists('imagecreatefromstring') || ($format === 'webp' && !function_exists('imagewebp'))) throw new InvalidArgumentException('أداة ضغط الصور غير متاحة على هذا الخادم. الأصل كما هو.');
    [$path, $version, $asset] = mediaCurrentFile($db, $id);
    if ($asset['kind'] !== 'image') throw new InvalidArgumentException('الضغط للصور فقط. لا توجد أداة موثوقة هنا للصوت والفيديو.');
    $size = @getimagesize($path);
    $type = $size === false ? 0 : $size[2];
    if (!in_array($type, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) throw new InvalidArgumentException('هذا النوع من الصور لا يُضغط هنا.');
    if ($size[0] * $size[1] > MEDIA_IMAGE_PIXELS) throw new InvalidArgumentException('أبعاد الصورة أكبر من حد الضغط (24 ميجابكسل).');
    // GD needs the whole picture in memory twice; running out would end the request, so it is worked out first.
    $need = $size[0] * $size[1] * 10 + 48 * 1048576;
    if (mediaMemoryLimit() < $need) @ini_set('memory_limit', (string) $need);
    if (mediaMemoryLimit() < $need) throw new InvalidArgumentException('الصورة أكبر من ذاكرة هذا الخادم. الأصل كما هو.');
    $bytes = (string) file_get_contents($path);
    if (($type === IMAGETYPE_WEBP && str_contains(substr($bytes, 0, 64), 'ANIM')) || ($type === IMAGETYPE_PNG && str_contains(substr($bytes, 0, 256), 'acTL'))) throw new InvalidArgumentException('الصورة متحركة، والضغط هنا يوقف حركتها.');
    $image = @imagecreatefromstring($bytes);
    if ($image === false) throw new InvalidArgumentException('تعذّرت قراءة الصورة. الأصل كما هو.');
    $turn = 0;
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) $turn = [3 => 180, 6 => -90, 8 => 90][(int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1)] ?? 0;
    elseif ($type === IMAGETYPE_JPEG && str_contains(substr($bytes, 0, 4096), "Exif\0\0")) throw new InvalidArgumentException('الصورة تحمل اتجاهًا لا يستطيع هذا الخادم قراءته، وقد تظهر مقلوبة. لم يُحفظ شيء.');
    unset($bytes);
    if ($turn !== 0) $image = imagerotate($image, $turn, 0);
    [$w, $h] = [imagesx($image), imagesy($image)];
    $scale = $edge === 0 ? 1.0 : min(1.0, $edge / max($w, $h));
    [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
    $copy = imagecreatetruecolor($nw, $nh);
    if ($format === 'jpg') {
        // JPEG has no transparency: a see-through picture would turn black without saying so.
        if ($type !== IMAGETYPE_JPEG && mediaHasAlpha($image)) throw new InvalidArgumentException('الصورة فيها شفافية، وJPEG لا يحفظها. اختر WebP أو PNG.');
    } else { imagealphablending($copy, false); imagesavealpha($copy, true); }
    imagecopyresampled($copy, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $temp = mediaPrivateFolder('uploads') . '/optimize-' . bin2hex(random_bytes(8)) . '.tmp';
    try {
        $made = match ($format) { 'webp' => imagewebp($copy, $temp, $quality), 'jpg' => imagejpeg($copy, $temp, $quality), default => imagepng($copy, $temp, 9) };
        clearstatcache(true, $temp);
        $check = $made && is_file($temp) ? @getimagesize($temp) : false;
        if ($check === false || $check[0] !== $nw || $check[1] !== $nh) throw new InvalidArgumentException('فشل صنع النسخة المضغوطة. الأصل كما هو ولم يتغيّر شيء.');
        $after = (int) filesize($temp);
        $result = ['before' => ['bytes' => $version['bytes'], 'width' => $size[0], 'height' => $size[1]], 'after' => ['bytes' => $after, 'width' => $nw, 'height' => $nh],
            'likeness' => mediaLikeness($copy, $temp), 'saved' => (int) $version['bytes'] - $after, 'asset' => null];
        if ($after >= (int) $version['bytes']) { @unlink($temp); return $result; }
        mediaCapacity($db, $after);
        $name = preg_replace('/\.[A-Za-z0-9]+$/', '', $asset['title'] !== '' ? $asset['title'] : basename($asset['asset_key'])) . "-{$nw}x{$nh}." . $format;
        $result['asset'] = mediaKeep($db, $actor, $temp, (string) hash_file('sha256', $temp), $after, ['ext' => $format, 'kind' => 'image', 'width' => $nw, 'height' => $nh], mb_substr($name, -150), $asset['folder'], $id,
            ['edge' => $edge, 'format' => $format, 'quality' => $quality, 'likeness' => $result['likeness'], 'from' => $version['sha256']]);
        return $result;
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}

function mediaMemoryLimit(): int
{
    $value = trim((string) ini_get('memory_limit'));
    return $value === '-1' || $value === '' ? PHP_INT_MAX : (int) $value * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($value, -1))] ?? 1);
}

function mediaHasAlpha(GdImage $image): bool
{
    [$w, $h] = [imagesx($image), imagesy($image)];
    imagepalettetotruecolor($image);
    for ($y = 0; $y < $h; $y += max(1, intdiv($h, 200))) for ($x = 0; $x < $w; $x += max(1, intdiv($w, 200))) if (((imagecolorat($image, $x, $y) >> 24) & 0x7f) > 0) return true;
    return false;
}

/** How close the stored copy looks to the picture it was made from, in percent, from a grid of sample points. A number to compare settings with, not a judgement of taste. */
function mediaLikeness(GdImage $wanted, string $path): float
{
    $made = @imagecreatefromstring((string) file_get_contents($path));
    if ($made === false) return 0.0;
    [$w, $h] = [imagesx($wanted), imagesy($wanted)];
    $sum = 0;
    $n = 0;
    for ($i = 0; $i < 64; $i++) for ($j = 0; $j < 64; $j++) {
        [$x, $y] = [intdiv($i * $w, 64), intdiv($j * $h, 64)];
        $a = imagecolorsforindex($wanted, imagecolorat($wanted, $x, $y));
        $b = imagecolorsforindex($made, imagecolorat($made, $x, $y));
        foreach (['red', 'green', 'blue'] as $c) { $sum += abs($a[$c] - $b[$c]); $n++; }
    }
    return round(100 - $sum / $n / 255 * 100, 1);
}

// ---- Public copies --------------------------------------------------------------------------------------------------------------------------

/** Copies a file to a public folder under its digest. An address that is taken by the same bytes is used as it is; other bytes are never written over. */
function mediaPublicCopy(string $from, string $sha, string $relative): string
{
    if (preg_match('#^(?:uploads/m3|journey-media/[A-Za-z0-9][A-Za-z0-9._-]{0,63})/m-[a-f0-9]{32}\.(?:png|jpg|webp)$#D', $relative) !== 1) throw new InvalidArgumentException('عنوان عام غير مقبول.');
    $target = ROOT . '/' . $relative;
    $folder = dirname($target);
    for ($dir = $folder; $dir !== ROOT && strlen($dir) > strlen(ROOT); $dir = dirname($dir)) if (is_link($dir)) throw new RuntimeException('Public folder is a link');
    if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) throw new RuntimeException('Public folder unavailable');
    if (is_link($target)) throw new RuntimeException('Public file is a link');
    if (!is_file($target)) {
        $temp = $target . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            if (!@copy($from, $temp) || !hash_equals($sha, (string) hash_file('sha256', $temp))) throw new RuntimeException('Public copy failed');
            @chmod($temp, 0644);
            if (!is_file($target) && !@rename($temp, $target)) throw new RuntimeException('Public copy failed');
        } finally { if (is_file($temp)) @unlink($temp); }
    }
    if (!hash_equals($sha, (string) hash_file('sha256', $target))) throw new RuntimeException('Public file holds other bytes');
    return $relative;
}

/** May the app read this picture at a public address? Asked by the preview and again when the copy is made. @return array{0: string, 1: array} its extension and its size */
function mediaPublicImage(string $path, array $version, array $asset, bool $design): array
{
    $size = $asset['kind'] === 'image' ? @getimagesize($path) : false;
    $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$size === false ? 0 : $size[2]] ?? throw new InvalidArgumentException('التطبيق يقرأ صور PNG وJPEG وWebP فقط هنا.');
    if ($design && ((int) $version['bytes'] > 2097152 || $size[0] * $size[1] > 4000000)) throw new InvalidArgumentException('صورة التصميم حدها 2 ميجابايت و4 ميجابكسل. اصنع لها نسخة مضغوطة أولًا، ثم استخدم النسخة.');
    if ((int) $version['bytes'] > 6 * 1048576) throw new InvalidArgumentException('الصورة أكبر من 6 ميجابايت. اصنع لها نسخة مضغوطة أولًا.');
    return [$ext, $size];
}

/** Makes an image available to the app at a fixed address. @return array{url: string, path: string, sha256: string} */
function mediaPublish(PDO $db, string $id, string $folder = 'uploads/m3', bool $design = false): array
{
    [$path, $version, $asset] = mediaCurrentFile($db, $id);
    [$ext, $size] = mediaPublicImage($path, $version, $asset, $design);
    $relative = mediaPublicCopy($path, $version['sha256'], $folder . '/m-' . substr($version['sha256'], 0, 32) . '.' . $ext);
    if (mediaAsset($db, mediaAssetId('site', $relative)) === null) mediaNote($db, 'site', $relative, 'original', 'site:' . $relative, ROOT . '/' . $relative, $version['sha256'], ['title' => $asset['title'], 'place' => mediaSitePlace($relative), 'width' => $size[0], 'height' => $size[1]]);
    return ['url' => 'https://' . MEDIA_SITE_HOST . '/' . $relative, 'path' => '/' . $relative, 'sha256' => $version['sha256']];
}

// ---- Replacing ------------------------------------------------------------------------------------------------------------------------------

/**
 * The places whose file can be changed from here, all of them drafts: covers and recordings of the library draft, the design's artwork, a
 * journey's cover. Others (lessons, the Mushaf, live tables) are changed on their own pages, with their own checks.
 *
 * @return array<string, array{writer: string, path: list<string|int>, label: string, link: string, value: mixed, store: string, key: string, kind: string}>
 */
function mediaEditable(PDO $db): array
{
    $out = [];
    $add = static function (string $writer, array $path, array $place, mixed $value, string $text) use (&$out): void {
        $tokens = array_values(mediaTokens($text));
        if (count($tokens) !== 1) return;
        $out[$writer . '|' . implode('/', $path)] = ['writer' => $writer, 'path' => $path, 'label' => $place[1], 'link' => $place[2], 'value' => $value, 'kind' => mediaKind($text)] + $tokens[0];
    };
    $row = mediaTableExists($db, 'library') ? $db->query('SELECT draft FROM library WHERE id = 1')->fetchColumn() : false;
    if (is_string($row)) {
        $draft = json_decode($row, true, 64, JSON_THROW_ON_ERROR);
        foreach (mediaStrings($draft) as $path => $text) {
            $last = end($path);
            if (in_array($last, ['cover', 'coverImage', 'portrait'], true)) $add('library', $path, mediaLibraryPlace($draft, $path), $text, $text);
            elseif ($last === 'file' && $path[0] === 'appearance' && str_starts_with($text, 'Library-')) {   // a series episode; a daily dua has its own limits and page
                $parent = array_slice($path, 0, -1);
                $value = mediaValueAt($draft, $parent);
                if (isset($value['bytes'])) $add('library', $parent, mediaLibraryPlace($draft, $path), $value, $text);
            }
        }
    }
    if (function_exists('m3Draft') && mediaTableExists($db, 'm3_drafts') && ($body = $db->query('SELECT body FROM m3_drafts WHERE id = 1')->fetchColumn()) !== false) {
        foreach (json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR)['design']['artwork'] ?? [] as $slot => $ref) {
            if (is_array($ref)) $add('design', ['design', 'artwork', $slot], ['design', 'تصميم التطبيق: ' . (MEDIA_ARTWORK_SLOTS[$slot] ?? $slot), 'section=m3_release'], $ref, (string) ($ref['url'] ?? $ref['asset'] ?? ''));
        }
    }
    if (function_exists('jrnControlDraft') && mediaTableExists($db, 'journey_settings')) {
        foreach ($db->query('SELECT journey_id FROM journey_settings')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $body = (jrnControlDraft($db, $id) ?? ['body' => jrnSettings($db, $id)])['body'];
            if (is_string($body['cover'] ?? null)) $add('journey', [$id], ['journeys', 'غلاف رحلة «' . (mediaRowTitle(jrnDefinition($db, $id)['definition'] ?? null) ?: $id) . '»', 'section=journeys&journey=' . rawurlencode($id) . '&view=settings'], $body['cover'], $body['cover']);
        }
    }
    if (function_exists('campaignMediaPlaces')) foreach (campaignMediaPlaces($db) as $key => $place) $out[$key] = $place;
    return $out;
}

function mediaValueAt(array $doc, array $path): mixed
{
    foreach ($path as $key) { if (!is_array($doc) || !array_key_exists($key, $doc)) return null; $doc = $doc[$key]; }
    return $doc;
}

function mediaValueSet(array &$doc, array $path, mixed $value): void
{
    $at = &$doc;
    foreach ($path as $key) { if (!is_array($at) || !array_key_exists($key, $at)) throw new InvalidArgumentException('المكان لم يعد موجودًا. اعرض المعاينة من جديد.'); $at = &$at[$key]; }
    $at = $value;
}

/** Every use of every file as it is now, not as the last scan saw it. Refuses when one source cannot be read. @return array<string, list<array>> by asset id */
function mediaUsesNow(PDO $db): array
{
    $out = [];
    foreach (['store' => mediaStoreReaders(), 'refs' => mediaReferenceSources()] as $type => $all) {
        foreach ($all as $name => $read) {
            try { $refs = $type === 'store' ? $read($db)['refs'] : $read($db); } catch (Throwable $failure) {
                error_log('Madar media uses: ' . $name . ' ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
                throw new InvalidArgumentException('تعذّرت قراءة «' . mediaStepLabel($type . ':' . $name) . '»، فلا يمكن التأكد من أماكن الاستخدام. لم يتغيّر شيء.');
            }
            foreach ($refs as $r) $out[mediaAssetId($r['store'], $r['key'])][] = ['label' => $r['label'], 'state' => $r['state'], 'link' => $r['link']];
        }
    }
    foreach ($out as &$list) {
        $list = array_values(array_unique($list, SORT_REGULAR));
        usort($list, static fn (array $a, array $b): int => [$a['label'], $a['state']] <=> [$b['label'], $b['state']]);
    }
    unset($list);
    return $out;
}

function mediaReplaceParts(PDO $db, string $old, string $new, array $keys): array
{
    $places = array_filter(mediaEditable($db), static fn (array $p): bool => mediaAssetId($p['store'], $p['key']) === $old);
    if ($keys === [] || array_diff($keys, array_keys($places)) !== []) throw new InvalidArgumentException('أماكن الاستخدام تغيّرت. اعرض المعاينة من جديد.');
    sort($keys);
    $chosen = array_intersect_key($places, array_flip($keys));
    $revision = [];
    foreach ($chosen as $p) $revision[$p['writer'] === 'journey' ? 'journey:' . $p['path'][0] : $p['writer']] = match ($p['writer']) {
        'library' => (int) $db->query('SELECT revision FROM library WHERE id = 1')->fetchColumn(),
        'design' => (int) $db->query('SELECT revision FROM m3_drafts WHERE id = 1')->fetchColumn(),
        'journey' => jrnControlRevision($db, $p['path'][0]) . '/' . jrnControlDraftToken(jrnControlDraft($db, $p['path'][0])),
        default => campaignMediaRevision($db, $p),
    };
    [$path, $version, $asset] = mediaCurrentFile($db, $new);
    foreach ($chosen as $p) {
        if ($p['kind'] !== $asset['kind']) throw new InvalidArgumentException('نوع الملف الجديد لا يناسب «' . $p['label'] . '».');
        if ($p['kind'] === 'image') mediaPublicImage($path, $version, $asset, !in_array($p['writer'], ['library', 'journey'], true));
    }
    return [$chosen, ['revision' => $revision, 'assets' => ['old' => $old, 'new' => $new, 'sha256' => $version['sha256']], 'dependencies' => ['places' => array_map(static fn (array $p): mixed => $p['value'], $chosen), 'uses' => mediaUsesNow($db)[$old] ?? []],
        'liveBase' => null, 'renderer' => ['id' => 'media-workspace/1'], 'audience' => null, 'schedule' => null]];
}

/** What changing the file in these places would do. Writes nothing but the confirmation. */
function mediaReplacePreview(PDO $db, array $user, string $old, string $new, array $keys): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    if ($old === $new) throw new InvalidArgumentException('اختر ملفًا آخر.');
    $before = mediaAsset($db, $old) ?? throw new InvalidArgumentException('الملف غير موجود في الفهرس.');
    [$chosen, $parts] = mediaReplaceParts($db, $old, $new, $keys);
    $kept = array_values(array_filter($parts['dependencies']['uses'], static fn (array $u): bool => $u['state'] === 'draft' ? !in_array($u['label'], array_column($chosen, 'label'), true) : true));
    return ['kind' => 'replace', 'old' => $before, 'new' => mediaAsset($db, $new), 'places' => $chosen, 'kept' => $kept, 'warnings' => mediaReplaceWarnings($db, $chosen), 'keys' => array_keys($chosen),
        'confirmation' => m4PreviewIssue($db, $actor, MEDIA_WORKSPACE_DOMAIN, 'replace:' . $old, 'publish', $parts)];
}

/** What the owner should know before changing these places. */
function mediaReplaceWarnings(PDO $db, array $places): array
{
    $out = [];
    if (in_array('design', array_column($places, 'writer'), true) && (m3Draft($db)['body']['design']['enabled'] ?? false) !== true) $out[] = 'تصميم التطبيق غير مفعّل في المسودة، فلن يظهر الشعار الجديد حتى تفعّله من صفحته.';
    return $out;
}

/** Writes new values into the drafts of these places. Inside the caller's transaction: all places change, or none. */
function mediaWritePlaces(PDO $db, array $user, array $places, callable $value, string $reason): array
{
    $done = [];
    $byWriter = [];
    foreach ($places as $key => $p) $byWriter[$p['writer']][$key] = $p;
    foreach ($byWriter as $writer => $list) {
        if ($writer === 'library') {
            $doc = json_decode((string) $db->query('SELECT draft FROM library WHERE id = 1')->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
            foreach ($list as $key => $p) mediaValueSet($doc, $p['path'], $done[$key] = $value($p));
            $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([encode($doc)]);
        } elseif ($writer === 'design') {
            $draft = m3Draft($db);
            foreach ($list as $key => $p) mediaValueSet($draft['body'], $p['path'], $done[$key] = $value($p));
            m3DraftSaveInTransaction($db, $user, $draft['body'], $draft['revision'], $reason);
        } elseif ($writer === 'journey') {
            foreach ($list as $key => $p) {
                $id = $p['path'][0];
                $draft = jrnControlDraft($db, $id);
                $body = ['cover' => $done[$key] = $value($p)] + ($draft['body'] ?? jrnSettings($db, $id));
                jrnControlDraftWrite($db, $user, $id, array_diff_key($body, ['explicit' => 1, 'updatedAt' => 1]), jrnControlRevision($db, $id), jrnControlDraftToken($draft));
            }
        } else foreach ($list as $key => $p) campaignMediaWrite($db, $user, $p, $done[$key] = $value($p));
    }
    return $done;
}

function mediaReplaceApply(PDO $db, array $user, string $old, string $new, array $keys, string $token): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    // The public copies come first: a draft never names a file that is not there. A copy nobody ends up naming is only an unused file.
    [$chosen] = mediaReplaceParts($db, $old, $new, $keys);
    $ready = [];
    foreach ($chosen as $key => $p) $ready[$key] = mediaReplacementValue($db, $new, $p);
    return locked($db, static function () use ($db, $user, $actor, $old, $new, $keys, $token, $ready): array {
        [$chosen, $parts] = mediaReplaceParts($db, $old, $new, $keys);
        m4PreviewConsume($db, $actor, $token, MEDIA_WORKSPACE_DOMAIN, 'replace:' . $old, 'publish', $parts);
        foreach ($chosen as $key => $p) $chosen[$key]['id'] = $key;
        $after = mediaWritePlaces($db, $user, $chosen, static fn (array $p): mixed => $ready[$p['id']], 'media replaced');
        $log = [];
        foreach ($chosen as $key => $p) $log[$key] = ['label' => $p['label'], 'link' => $p['link'], 'before' => $p['value'], 'after' => $after[$key]];
        $db->prepare('INSERT INTO media_replacements(old_asset, new_asset, places, actor, at) VALUES(?,?,?,?,?)')->execute([$old, $new, json_encode($log, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $actor, time()]);
        return ['id' => (int) $db->lastInsertId(), 'places' => $log];
    });
}

/** What a place holds after the change: an address for covers, address and digest for the design, a stored recording for an episode. */
function mediaReplacementValue(PDO $db, string $new, array $p): mixed
{
    if ($p['writer'] === 'journey') return mediaPublish($db, $new, 'journey-media/' . $p['path'][0])['path'];
    if ($p['kind'] === 'image') {
        $copy = mediaPublish($db, $new, 'uploads/m3', $p['writer'] !== 'library');
        return $p['writer'] === 'library' ? $copy['url'] : ['kind' => 'https', 'url' => $copy['url'], 'sha256' => $copy['sha256']];
    }
    [$path, $version] = mediaCurrentFile($db, $new);
    if (preg_match('/^Library-[a-f0-9]{32}\.(?:mp3|mp4)$/D', basename($path)) === 1 && str_starts_with($version['location'], 'library:')) return ['file' => basename($path), 'bytes' => $version['bytes'], 'sha256' => $version['sha256']];
    academyMediaDiskCheck(libraryMediaDirectory(), (int) $version['bytes']);
    $temp = mediaPrivateFolder('uploads') . '/library-' . bin2hex(random_bytes(8)) . '.tmp';
    if (!@copy($path, $temp)) throw new RuntimeException('Recording could not be copied');
    try {
        $stored = storeLibraryMedia($temp, $p['kind'], false);
    } finally { if (is_file($temp)) @unlink($temp); }
    if (!hash_equals($version['sha256'], $stored['sha256'])) throw new RuntimeException('Recording copy differs');
    return $stored;
}

/** Puts the earlier file back in the places a replacement changed. Refused whole when one of them was changed again since. */
function mediaReplaceUndo(PDO $db, array $user, int $id): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    return locked($db, static function () use ($db, $user, $id): array {
        $q = $db->prepare('SELECT * FROM media_replacements WHERE id = ?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('الاستبدال غير موجود.');
        if ($row['undone_at'] !== null) throw new InvalidArgumentException('رُجع عن هذا الاستبدال من قبل.');
        $log = json_decode($row['places'], true, 64, JSON_THROW_ON_ERROR);
        $now = mediaEditable($db);
        $places = [];
        foreach ($log as $key => $p) {
            if (!isset($now[$key]) || $now[$key]['value'] !== $p['after']) throw new InvalidArgumentException('«' . $p['label'] . '» تغيّر بعد الاستبدال، فلم يُرجع شيء. غيّره من صفحته.');
            $places[$key] = ['id' => $key] + $now[$key];
        }
        mediaWritePlaces($db, $user, $places, static fn (array $p): mixed => $log[$p['id']]['before'], 'media replacement undone');
        $db->prepare('UPDATE media_replacements SET undone_at = ? WHERE id = ?')->execute([time(), $id]);
        return ['old' => $row['old_asset'], 'places' => $log];
    });
}

/** Replacements this file took part in, newest first. */
function mediaReplacements(PDO $db, string $id): array
{
    mediaWorkspaceMigrate($db);
    $q = $db->prepare('SELECT * FROM media_replacements WHERE old_asset = ? OR new_asset = ? ORDER BY id DESC LIMIT 20');
    $q->execute([$id, $id]);
    return array_map(static fn (array $r): array => ['places' => json_decode($r['places'], true, 64, JSON_THROW_ON_ERROR)] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
}

// ---- Quarantine -----------------------------------------------------------------------------------------------------------------------------

/** Why each file may or may not be held, with uses read now. @return array<string, array{asset: array, reasons: list<string>, uses: list<array>, facts: ?array}> */
function mediaHoldCheck(PDO $db, array $ids, array $proven = []): array
{
    $uses = mediaUsesNow($db);
    $out = [];
    foreach ($ids as $id) {
        $asset = mediaAsset($db, $id) ?? throw new InvalidArgumentException('ملف غير موجود في الفهرس.');
        $mine = $uses[$id] ?? [];
        $reasons = [];
        if (!in_array($asset['store'], MEDIA_HOLD_STORES, true)) $reasons[] = 'ملفات «' . (MEDIA_STORES[$asset['store']] ?? $asset['store']) . '» لا تُحجز من هنا.';
        if ((int) $asset['protected'] === 1) $reasons[] = $asset['note'] !== '' ? 'ملف محمي: ' . $asset['note'] . '.' : 'ملف محمي.';
        if ($mine !== []) $reasons[] = 'مستخدم في ' . mediaPlaces(count(array_unique(array_column($mine, 'label')))) . ': ' . implode('، ', array_slice(array_values(array_unique(array_column($mine, 'label'))), 0, 5)) . '.';
        $facts = null;
        foreach ($asset['versions'] as $v) {
            if (!in_array($v['state'], ['present', 'damaged'], true)) continue;
            $path = mediaPath($v['location']);
            clearstatcache(true, (string) $path);
            if ($path === null || is_link($path) || !is_file($path)) continue;
            if ($facts !== null) { $reasons[] = 'له أكثر من ملف على القرص.'; break; }
            $facts = ['location' => $v['location'], 'path' => $path, 'bytes' => (int) filesize($path), 'mtime' => (int) filemtime($path)];
            // Bytes proven a moment ago are not read again while the database waits, unless the file's size or time moved.
            $known = $proven[$id]['facts'] ?? null;
            $facts['sha256'] = $known !== null && array_intersect_key($known, $facts) === $facts ? $known['sha256'] : (string) hash_file('sha256', $path);
        }
        if ($facts === null) $reasons[] = 'لا يوجد ملف على القرص.';
        $out[$id] = ['asset' => $asset, 'reasons' => array_values(array_unique($reasons)), 'uses' => $mine, 'facts' => $facts];
    }
    return $out;
}

function mediaHoldParts(array $check): array
{
    ksort($check);
    return ['revision' => null, 'assets' => array_map(static fn (array $c): array => array_diff_key((array) $c['facts'], ['path' => 1]), $check), 'dependencies' => array_map(static fn (array $c): array => $c['uses'], $check),
        'liveBase' => null, 'renderer' => ['id' => 'media-workspace/1'], 'audience' => null, 'schedule' => null];
}

function mediaHoldSubject(array $ids): string
{
    sort($ids);
    return 'hold:' . substr(hash('sha256', implode("\n", $ids)), 0, 32);
}

/** Which of these files can be held now, and a confirmation for exactly those. */
function mediaHoldPreview(PDO $db, array $user, array $ids): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    $ids = array_values(array_unique($ids));
    if ($ids === [] || count($ids) > 100) throw new InvalidArgumentException('حدّد من ملف واحد إلى 100 ملف.');
    $check = mediaHoldCheck($db, $ids);
    if (array_sum(array_map(static fn (array $c): int => $c['facts']['bytes'] ?? 0, $check)) > MEDIA_HOLD_BYTES) throw new InvalidArgumentException('مجموع الملفات المحددة أكبر من ' . intdiv(MEDIA_HOLD_BYTES, 1073741824) . ' جيجابايت. احجزها على دفعات.');
    $ok = array_filter($check, static fn (array $c): bool => $c['reasons'] === []);
    return ['kind' => 'hold', 'ok' => $ok, 'blocked' => array_diff_key($check, $ok), 'ids' => array_keys($ok),
        'confirmation' => $ok === [] ? null : m4PreviewIssue($db, $actor, MEDIA_WORKSPACE_DOMAIN, mediaHoldSubject(array_keys($ok)), 'withdraw', mediaHoldParts($ok))];
}

/**
 * Moves files to the quarantine: a verified copy and its record first, then the original leaves in a second transaction that reads the uses
 * again. If the work stops in between, the original is still in its place.
 */
function mediaHoldApply(PDO $db, array $user, array $ids, string $reason, string $token): array
{
    $actor = mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    $reason = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $reason) ?? '');
    if ($reason === '' || mb_strlen($reason) > 300) throw new InvalidArgumentException('اكتب سبب الحجز (حتى 300 حرف).');
    $check = mediaHoldCheck($db, $ids);
    $rows = [];
    locked($db, static function () use ($db, $actor, $ids, $token, $check, $reason, &$rows): void {
        foreach ($check as $c) if ($c['reasons'] !== []) throw new InvalidArgumentException('«' . $c['asset']['title'] . '»: ' . implode(' ', $c['reasons']) . ' لم يُحجز شيء. اعرض المعاينة من جديد.');
        m4PreviewConsume($db, $actor, $token, MEDIA_WORKSPACE_DOMAIN, mediaHoldSubject($ids), 'withdraw', mediaHoldParts($check));
        foreach ($check as $id => $c) {
            $record = '';
            if ($c['asset']['store'] === 'files') {
                $q = $db->prepare('SELECT * FROM media_files WHERE file_key = ?');
                $q->execute([$c['asset']['asset_key']]);
                $record = json_encode($q->fetch(PDO::FETCH_ASSOC) ?: null, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            $db->prepare("INSERT INTO media_quarantine(asset_id, store, asset_key, title, location, held, sha256, bytes, mtime, record, reason, state, actor, at) VALUES(?,?,?,?,?,'',?,?,?,?,?,'copying',?,?)")
                ->execute([$id, $c['asset']['store'], $c['asset']['asset_key'], $c['asset']['title'], $c['facts']['location'], $c['facts']['sha256'], $c['facts']['bytes'], $c['facts']['mtime'], $record, $reason, $actor, time()]);
            $rows[(int) $db->lastInsertId()] = $id;
        }
    });
    try {
        foreach ($rows as $row => $id) {
            $held = $row . '/' . basename($check[$id]['facts']['path']);
            $target = mediaPrivateFolder('quarantine') . '/' . $held;
            if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0700, true)) throw new RuntimeException('Quarantine unavailable');
            academyMediaDiskCheck(mediaPrivateFolder('quarantine'), $check[$id]['facts']['bytes']);
            if (!@copy($check[$id]['facts']['path'], $target) || !hash_equals($check[$id]['facts']['sha256'], (string) hash_file('sha256', $target))) throw new RuntimeException('Quarantine copy failed');
            @chmod($target, 0600);
            $db->prepare("UPDATE media_quarantine SET held = ?, state = 'copied' WHERE id = ?")->execute([$held, $row]);
        }
        return locked($db, static function () use ($db, $rows, $ids, $check): array {
            $again = mediaHoldCheck($db, $ids, $check);
            if (m4PreviewCanonical(mediaHoldParts($again)) !== m4PreviewCanonical(mediaHoldParts($check)) || array_filter(array_column($again, 'reasons')) !== []) throw new InvalidArgumentException('ظهر استخدام أو تغيّر ملف أثناء الحجز. لم يُحجز شيء.');
            foreach ($rows as $row => $id) {
                $facts = $check[$id]['facts'];
                if (!@unlink($facts['path'])) throw new RuntimeException('Original could not be moved');
                $db->prepare("UPDATE media_quarantine SET state = 'held' WHERE id = ?")->execute([$row]);
                $db->prepare("UPDATE media_versions SET state = 'held', disk = 0, inode = '', detail = 'محجوز للاستعادة.' WHERE asset_id = ? AND location = ?")->execute([$id, $facts['location']]);
                if ($check[$id]['asset']['store'] === 'files') $db->prepare('DELETE FROM media_files WHERE file_key = ?')->execute([$check[$id]['asset']['asset_key']]);
                $held = $row . '/' . basename($facts['path']);
                mediaNote($db, 'quarantine', 'quarantine/' . $held, 'quarantine', 'quarantine:' . $held, mediaRoot('quarantine') . '/' . $held, $facts['sha256'], ['title' => $check[$id]['asset']['title'], 'place' => 'quarantine']);
            }
            return array_keys($rows);
        });
    } catch (Throwable $failure) {
        // Whatever already left goes back from its verified copy; copies of files that never left are only marked.
        foreach ($rows as $row => $id) {
            $facts = $check[$id]['facts'];
            $copy = mediaRoot('quarantine') . '/' . $row . '/' . basename($facts['path']);
            clearstatcache();
            if (!is_file($facts['path']) && is_file($copy) && @copy($copy, $facts['path'])) @touch($facts['path'], $facts['mtime']);
            if (is_file($facts['path'])) { @unlink($copy); @rmdir(dirname($copy)); }
            $db->prepare("UPDATE media_quarantine SET state = 'cancelled' WHERE id = ? AND state <> 'held'")->execute([$row]);
        }
        throw $failure;
    }
}

function mediaHeld(PDO $db, int $limit = 200): array
{
    mediaWorkspaceMigrate($db);
    return $db->query("SELECT * FROM media_quarantine WHERE state IN ('held', 'copied', 'copying') ORDER BY id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Brings a held file back to its place. If another file stands there now, that one is not touched: the held file comes back under a new
 * name and the owner is told that old links still lead to the other one.
 */
function mediaHoldRestore(PDO $db, array $user, int $row): array
{
    mediaWorkspaceOwner($user);
    mediaWorkspaceMigrate($db);
    $q = $db->prepare("SELECT * FROM media_quarantine WHERE id = ? AND state IN ('held', 'copied')");
    $q->execute([$row]);
    $held = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('الملف المحجوز غير موجود أو أُعيد من قبل.');
    $copy = mediaRoot('quarantine') . '/' . $held['held'];
    if (is_link($copy) || !is_file($copy) || !hash_equals($held['sha256'], (string) hash_file('sha256', $copy))) throw new InvalidArgumentException('النسخة المحجوزة مفقودة أو تالفة، فلم يُستعد شيء.');
    $location = $held['location'];
    $path = mediaPath($location) ?? throw new RuntimeException('Bad location');
    $renamed = false;
    if (file_exists($path) && !(is_file($path) && !is_link($path) && hash_equals($held['sha256'], (string) hash_file('sha256', $path)))) {
        $renamed = true;
        $location = $held['store'] === 'library' ? 'library:Library-' . bin2hex(random_bytes(16)) . '.' . pathinfo($path, PATHINFO_EXTENSION)
            : preg_replace('/\.([A-Za-z0-9]+)$/', '-restored-' . $row . '.$1', $location);
        $path = mediaPath($location);
        if (file_exists($path)) throw new InvalidArgumentException('الاسم البديل محجوز أيضًا. لم يُستعد شيء.');
    }
    if (!is_file($path)) {
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), $held['store'] === 'site' ? 0755 : 0700, true)) throw new RuntimeException('Folder unavailable');
        academyMediaDiskCheck(dirname($path), (int) $held['bytes']);
        $temp = $path . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            if (!@copy($copy, $temp) || !hash_equals($held['sha256'], (string) hash_file('sha256', $temp))) throw new RuntimeException('Restore copy failed');
            @chmod($temp, $held['store'] === 'site' ? 0644 : 0600);
            @touch($temp, (int) $held['mtime']);
            // link() refuses an existing name, so a file that appeared this instant is not written over.
            if (!@link($temp, $path) && (file_exists($path) || !@rename($temp, $path))) throw new InvalidArgumentException('ظهر ملف آخر في المكان نفسه. أعد المحاولة.');
        } finally { if (is_file($temp)) @unlink($temp); }
    }
    $key = explode(':', $location, 2)[1];
    $id = locked($db, static function () use ($db, $held, $row, $location, $key, $path): string {
        if ($held['store'] === 'files' && $held['record'] !== '' && is_array($record = json_decode($held['record'], true))) {
            $db->prepare('INSERT OR IGNORE INTO media_files(' . implode(', ', array_keys($record)) . ') VALUES(' . implode(',', array_fill(0, count($record), '?')) . ')')->execute(array_values($record));
        }
        $size = mediaKind($location) === 'image' ? (@getimagesize($path) ?: [null, null]) : [null, null];
        $id = mediaNote($db, $held['store'], $key, 'original', $location, $path, $held['sha256'], ['title' => $held['title'], 'width' => $size[0], 'height' => $size[1]]);
        $db->prepare("UPDATE media_quarantine SET state = 'restored', restored_at = ?, restored_to = ? WHERE id = ?")->execute([time(), $location, $row]);
        $db->prepare("DELETE FROM media_versions WHERE asset_id = ?")->execute([mediaAssetId('quarantine', 'quarantine/' . $held['held'])]);
        $db->prepare("DELETE FROM media_assets WHERE id = ?")->execute([mediaAssetId('quarantine', 'quarantine/' . $held['held'])]);
        return $id;
    });
    // The same bytes stand in their place again, so the held copy is not needed.
    clearstatcache();
    if (hash_equals($held['sha256'], (string) hash_file('sha256', $path))) { @unlink($copy); @rmdir(dirname($copy)); }
    return ['asset' => $id, 'renamed' => $renamed, 'location' => $location];
}

// ---- Outside links --------------------------------------------------------------------------------------------------------------------------

/** Asks each outside address whether it still answers. Only when the owner presses the button. [$probe] returns an HTTP status, or 0 for no answer. */
function mediaCheckLinks(PDO $db, array $user, float $seconds = 15.0, ?callable $probe = null, ?int $now = null): array
{
    mediaWorkspaceOwner($user);
    mediaMigrate($db);
    $probe ??= mediaProbe(...);
    $now ??= time();
    $until = microtime(true) + $seconds;
    $out = ['checked' => 0, 'broken' => 0];
    $where = "FROM media_assets a LEFT JOIN media_links l ON l.asset_id = a.id WHERE a.store = 'external' AND (l.checked_at IS NULL OR l.checked_at < " . ($now - 3600) . ')';
    foreach ($db->query("SELECT a.id, a.asset_key $where ORDER BY COALESCE(l.checked_at, 0), a.id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (microtime(true) >= $until) break;
        $code = (int) $probe($row['asset_key']);
        // Only a clear «not there» is broken; a site that is slow or refuses robots is not called broken.
        $status = match (true) { $code >= 200 && $code < 400 => 'works', in_array($code, [404, 410], true) => 'broken', default => 'unsure' };
        $db->prepare('INSERT OR REPLACE INTO media_links(asset_id, status, code, checked_at) VALUES(?,?,?,?)')->execute([$row['id'], $status, $code, $now]);
        $out['checked']++;
        if ($status === 'broken') $out['broken']++;
    }
    return $out + ['left' => (int) $db->query("SELECT COUNT(*) $where")->fetchColumn()];
}

function mediaProbe(string $url): int
{
    $parts = parse_url($url);
    if (!function_exists('curl_init') || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])) return 0;
    $host = (string) ($parts['host'] ?? '');
    // The name is resolved once and pinned, and only to a public address, so a link cannot make the server knock on its own doors.
    $ip = gethostbyname($host);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return 0;
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_RESOLVE => ["$host:443:$ip"], CURLOPT_USERAGENT => 'MadarLinkCheck/1']);
    curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return $code;
}
