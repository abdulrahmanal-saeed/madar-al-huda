<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';
require_once __DIR__ . '/library-media.php';
require_once __DIR__ . '/m1-publish-m4.php';

/*
 * Academy media manager. A lesson has up to four slots, one per language and
 * type, named exactly like the production files: FND-AQD-01-AR.mp3,
 * FND-AQD-01-EN.mp4. The slot is created by the import package; a file only
 * ever fills a slot whose id equals its own name. Nothing is guessed from a
 * partial name, a Drive id or a folder: a file that matches no slot, or that
 * competes with another file for the same slot, goes to the unmatched queue
 * and waits for a person.
 *
 * Files are stored privately under random names and are never overwritten
 * (an older file stays on disk for publications that referenced it). They
 * reach learners only through academyServeMedia, and only while their lesson
 * is published. Nothing here approves or publishes anything.
 */

const ACADEMY_MEDIA_MAX_BYTES = 1536 * 1024 * 1024;
const ACADEMY_MEDIA_MIN_BYTES = 1024;
const ACADEMY_MEDIA_CHUNK_BYTES = 8 * 1024 * 1024;
/** Free space that must remain after an upload, so a full disk never takes the site down. */
const ACADEMY_MEDIA_RESERVE_BYTES = 512 * 1024 * 1024;
const ACADEMY_MEDIA_MAX_OPEN_UPLOADS = 20;
const ACADEMY_MEDIA_UPLOAD_TTL = 86400;

function academyMediaDirectory(): string
{
    $dir = defined('ACADEMY_MEDIA_DIR') ? ACADEMY_MEDIA_DIR : storage() . '/academy-media';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) {
        throw new RuntimeException('Academy media storage unavailable');
    }
    return $dir;
}

/** The slot a file name addresses, or null. Case is folded; nothing else is tolerated. */
function academyMediaSlotFromName(string $name): ?array
{
    if (!preg_match('/\A((?:FND|INT|ADV)-(?:AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3})-(AR|EN)\.(mp3|mp4)\z/i', $name, $m)) return null;
    $lesson = strtoupper($m[1]);
    $language = strtolower($m[2]);
    $extension = strtolower($m[3]);
    return ['id' => "{$lesson}-" . strtoupper($language) . ".{$extension}", 'lessonId' => $lesson, 'language' => $language,
        'type' => $extension === 'mp3' ? 'audio' : 'video', 'extension' => $extension];
}

/** Refuses an upload that would leave less than the reserve free. */
function academyMediaDiskCheck(string $dir, int $incoming, ?float $free = null): void
{
    $free ??= @disk_free_space($dir);
    if ($free === false) throw new RuntimeException('Disk space could not be read');
    if ($free < $incoming + ACADEMY_MEDIA_RESERVE_BYTES) {
        throw new AcademyMediaCapacityException('المساحة الحرة على الاستضافة لا تكفي لهذا الملف مع الاحتياطي الآمن. افرغ مساحة أو ارفع حصة التخزين.');
    }
}

const ACADEMY_MEDIA_QUOTA_DEFAULT = 32 * 1024 * 1024 * 1024;

/** Capacity failures are temporary; never classify the source file as invalid. */
class AcademyMediaCapacityException extends InvalidArgumentException {}

/** The most lesson media this Academy may hold: set ACADEMY_MEDIA_QUOTA (bytes) to match the hosting plan. */
function academyMediaQuota(): int
{
    if (defined('ACADEMY_MEDIA_QUOTA')) return (int) constant('ACADEMY_MEDIA_QUOTA');
    $configured = getenv('ACADEMY_MEDIA_QUOTA_BYTES');
    $bytes = $configured === false ? false : filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $bytes === false ? ACADEMY_MEDIA_QUOTA_DEFAULT : $bytes;
}

/** Refuses a file that would take stored media plus open uploads past the quota. A replacement frees its old file. */
function academyMediaQuotaCheck(PDO $db, int $incoming, ?string $slotId = null): void
{
    $used = function_exists('academyMediaBytesUsed') ? academyMediaBytesUsed($db) : (int) $db->query('SELECT COALESCE(SUM(bytes), 0) FROM academy_media WHERE file IS NOT NULL')->fetchColumn();
    $open = (int) $db->query('SELECT COALESCE(SUM(bytes), 0) FROM academy_media_uploads')->fetchColumn();
    $freed = 0;
    if ($slotId !== null) {
        $own = $db->prepare('SELECT COALESCE(bytes, 0) FROM academy_media WHERE id = ? AND file IS NOT NULL');
        $own->execute([$slotId]);
        $freed = (int) $own->fetchColumn();
    }
    if ($used + $open - $freed + $incoming > academyMediaQuota()) {
        throw new AcademyMediaCapacityException('حصة تخزين الوسائط ممتلئة (' . intdiv(academyMediaQuota(), 1048576) . ' ميجابايت). احذف ما لا حاجة له أو ارفع الحصة.');
    }
}

/** Logical quota (not the hosting account quota); physical copies may use more. */
function academyMediaQuotaStatus(PDO $db): array
{
    $used = function_exists('academyMediaBytesUsed') ? academyMediaBytesUsed($db) : (int) $db->query('SELECT COALESCE(SUM(bytes), 0) FROM academy_media WHERE file IS NOT NULL')->fetchColumn();
    $open = (int) $db->query('SELECT COALESCE(SUM(bytes), 0) FROM academy_media_uploads')->fetchColumn();
    $quota = academyMediaQuota();
    $free = @disk_free_space(academyMediaDirectory());
    return ['quotaBytes' => $quota, 'usedBytes' => $used, 'reservedUploadBytes' => $open,
        'remainingBytes' => max(0, $quota - $used - $open), 'filesystemFreeBytes' => $free === false ? null : (int) $free,
        'filesystemReserveBytes' => ACADEMY_MEDIA_RESERVE_BYTES];
}

function academyMediaSlot(PDO $db, string $id): ?array
{
    $row = $db->prepare('SELECT * FROM academy_media WHERE id = ?');
    $row->execute([$id]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: null;
}

function academyMediaMimeAllowed(string $mime, string $type): bool
{
    return in_array($mime, $type === 'audio' ? ['audio/mpeg'] : ['video/mp4', 'application/mp4'], true);
}

function academyMediaDuration(mixed $value): ?int
{
    if ($value === null || $value === '' || $value === 0) return null;
    $seconds = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 86400]]);
    if ($seconds === false) throw new InvalidArgumentException('مدة الملف غير صالحة (ثوانٍ من 1 إلى 86400).');
    return $seconds;
}

/** Moves a verified file into place and fills its slot. Returns the slot and any duplicate warning. */
function academyMediaAttach(PDO $db, string $actor, array $slot, string $path, string $sha256, int $bytes, ?int $duration, bool $moveFile): array
{
    if (($slot['sha256'] ?? null) !== $sha256) m1AttachmentAssert($db, (string) $slot['lesson_id']);
    if (getenv('MADAR_M1') === '1') {
        $previous = academyMediaSlot($db, $slot['id']);
        if (!$previous || (!empty($previous['file']) && $previous['sha256'] !== $sha256)) {
            throw new RuntimeException('Cannot replace a slot with unresolved references.');
        }
    }
    $duplicate = $db->prepare('SELECT id FROM academy_media WHERE sha256 = ? AND id <> ?');
    $duplicate->execute([$sha256, $slot['id']]);
    $duplicateOf = $duplicate->fetchColumn() ?: null;
    $name = 'Academy-' . bin2hex(random_bytes(16)) . '.' . ($slot['type'] === 'audio' ? 'mp3' : 'mp4');
    $target = academyMediaDirectory() . '/' . $name;
    // A preview runs this and rolls it back: the row is written, the uploaded file stays where it is.
    if (!m1PublishIsTrial()) {
        if (!($moveFile ? rename($path, $target) : copy($path, $target))) throw new RuntimeException('Media file could not be stored');
        chmod($target, 0600);
    }
    try {
        $db->prepare("UPDATE academy_media SET file = ?, sha256 = ?, bytes = ?, duration_seconds = ?, status = 'ready', updated_at = ? WHERE id = ?")
            ->execute([$name, $sha256, $bytes, $duration, time(), $slot['id']]);
        if (function_exists('audit') && function_exists('auditTable')) {
            auditTable($db);
            audit($db, $actor, 'academy_media_attach', 'academy', $slot['id']);
        }
    } catch (Throwable $error) {
        if (!m1PublishIsTrial()) @unlink($target);
        throw $error;
    }
    return ['slot' => $slot['id'], 'file' => $name, 'bytes' => $bytes, 'sha256' => $sha256, 'duplicateOf' => $duplicateOf];
}

/** Checks a complete file against its slot: size, type by content, and a real MP3/MP4 signature. */
function academyMediaVerify(string $path, array $slot): array
{
    if (!is_file($path) || is_link($path)) throw new InvalidArgumentException('ملف غير صالح.');
    $bytes = filesize($path);
    if ($bytes === false || $bytes < ACADEMY_MEDIA_MIN_BYTES || $bytes > ACADEMY_MEDIA_MAX_BYTES) {
        throw new InvalidArgumentException('حجم الملف غير مقبول (من 1 كيلوبايت إلى ١٫٥ جيجابايت).');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!is_string($mime) || !academyMediaMimeAllowed($mime, $slot['type'])) {
        throw new InvalidArgumentException('محتوى الملف لا يطابق نوع الخانة (' . $slot['type'] . ').');
    }
    return ['bytes' => $bytes, 'sha256' => hash_file('sha256', $path)];
}

// ---- Chunked upload -------------------------------------------------------------

function academyMediaUploadPath(string $id): string
{
    if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new InvalidArgumentException('رقم الرفع غير صالح.');
    return academyMediaDirectory() . "/upload-{$id}.part";
}

function academyMediaUploadStart(PDO $db, string $actor, string $slotId, int $bytes, string $sha256): array
{
    academyMigrate($db);
    $slot = academyMediaSlot($db, $slotId);
    if ($slot === null) throw new InvalidArgumentException('لا توجد خانة وسائط بهذا الرقم. استورد حزمة الدروس أولًا.');
    if ($bytes < ACADEMY_MEDIA_MIN_BYTES || $bytes > ACADEMY_MEDIA_MAX_BYTES) throw new InvalidArgumentException('حجم الملف غير مقبول (من 1 كيلوبايت إلى ١٫٥ جيجابايت).');
    if (preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1) throw new InvalidArgumentException('بصمة SHA-256 غير صالحة.');
    academyMediaPurgeStale($db);
    if ((int) $db->query('SELECT COUNT(*) FROM academy_media_uploads')->fetchColumn() >= ACADEMY_MEDIA_MAX_OPEN_UPLOADS) {
        throw new InvalidArgumentException('عمليات رفع مفتوحة كثيرة. أكمل ما بدأته أو انتظر انتهاءها.');
    }
    academyMediaDiskCheck(academyMediaDirectory(), $bytes);
    academyMediaQuotaCheck($db, $bytes, $slotId);
    // One open upload per slot: a restart replaces the earlier attempt.
    foreach ($db->query("SELECT id FROM academy_media_uploads WHERE slot_id = " . $db->quote($slotId))->fetchAll(PDO::FETCH_COLUMN) as $old) {
        academyMediaDropUpload($db, (string) $old);
    }
    $id = bin2hex(random_bytes(16));
    $path = academyMediaUploadPath($id);
    if (file_put_contents($path, '') === false) throw new RuntimeException('Upload could not start');
    chmod($path, 0600);
    $db->prepare('INSERT INTO academy_media_uploads(id, slot_id, bytes, sha256, received, actor, created_at) VALUES (?,?,?,?,0,?,?)')
        ->execute([$id, $slotId, $bytes, $sha256, $actor, time()]);
    return ['uploadId' => $id, 'chunkBytes' => ACADEMY_MEDIA_CHUNK_BYTES, 'received' => 0];
}

function academyMediaUpload(PDO $db, string $id, string $actor): array
{
    $row = $db->prepare('SELECT * FROM academy_media_uploads WHERE id = ? AND actor = ?');
    $row->execute([$id, $actor]);
    $upload = $row->fetch(PDO::FETCH_ASSOC);
    if (!$upload) throw new InvalidArgumentException('الرفع غير موجود أو انتهت مهلته.');
    return $upload;
}

function academyMediaUploadChunk(PDO $db, string $actor, string $id, int $offset, string $data): array
{
    academyMigrate($db);
    $upload = academyMediaUpload($db, $id, $actor);
    $length = strlen($data);
    if ($length < 1 || $length > ACADEMY_MEDIA_CHUNK_BYTES) throw new InvalidArgumentException('حجم الجزء غير مقبول.');
    // A retry of a chunk that already arrived is answered, never appended twice.
    if ($offset !== (int) $upload['received']) {
        throw new InvalidArgumentException('ترتيب الأجزاء غير صحيح. المستلَم حتى الآن: ' . $upload['received'] . ' بايت.');
    }
    if ($offset + $length > (int) $upload['bytes']) throw new InvalidArgumentException('الأجزاء تتجاوز الحجم المعلن.');
    $path = academyMediaUploadPath($id);
    if (!is_file($path) || filesize($path) !== $offset) throw new RuntimeException('Upload file is out of step');
    if (file_put_contents($path, $data, FILE_APPEND | LOCK_EX) !== $length) throw new RuntimeException('Chunk could not be written');
    $db->prepare('UPDATE academy_media_uploads SET received = ? WHERE id = ?')->execute([$offset + $length, $id]);
    return ['received' => $offset + $length, 'remaining' => (int) $upload['bytes'] - $offset - $length];
}

function academyMediaDropUpload(PDO $db, string $id): void
{
    @unlink(academyMediaUploadPath($id));
    $db->prepare('DELETE FROM academy_media_uploads WHERE id = ?')->execute([$id]);
}

function academyMediaPurgeStale(PDO $db): void
{
    $stale = $db->prepare('SELECT id FROM academy_media_uploads WHERE created_at < ?');
    $stale->execute([time() - ACADEMY_MEDIA_UPLOAD_TTL]);
    foreach ($stale->fetchAll(PDO::FETCH_COLUMN) as $id) academyMediaDropUpload($db, (string) $id);
}

function academyMediaUploadFinish(PDO $db, string $actor, string $id, mixed $duration = null): array
{
    academyMigrate($db);
    $upload = academyMediaUpload($db, $id, $actor);
    if ((int) $upload['received'] !== (int) $upload['bytes']) {
        throw new InvalidArgumentException('الرفع غير مكتمل: المستلَم ' . $upload['received'] . ' من ' . $upload['bytes'] . ' بايت.');
    }
    $slot = academyMediaSlot($db, (string) $upload['slot_id']);
    if ($slot === null) throw new InvalidArgumentException('خانة الوسائط لم تعد موجودة.');
    $path = academyMediaUploadPath($id);
    try {
        $facts = academyMediaVerify($path, $slot);
        if (!hash_equals((string) $upload['sha256'], $facts['sha256'])) throw new InvalidArgumentException('بصمة الملف لا تطابق ما أُعلن عند البدء. أعد الرفع.');
        $result = academyTx($db, fn (): array => academyMediaAttach($db, $actor, $slot, $path, $facts['sha256'], $facts['bytes'], academyMediaDuration($duration), true));
        $db->prepare('DELETE FROM academy_media_uploads WHERE id = ?')->execute([$id]);
        return $result;
    } catch (InvalidArgumentException $error) {
        academyMediaDropUpload($db, $id);
        throw $error;
    }
}

/** The dashboard's finish step: for a lesson learners already have it shows the change first and keeps the upload waiting. */
function academyMediaUploadFinishGated(PDO $db, array $user, string $id, mixed $duration = null): array
{
    academyMigrate($db);
    $upload = academyMediaUpload($db, $id, academyActor($user));
    $part = academyMediaUploadPath($id);
    $stored = null;
    try {
        return m1PublishRun($db, $user, m1AttachmentsSpec('academy_media_finish', $id,
            static fn (PDO $db): array => [array_diff_key($upload, ['updated_at' => 1]), academyMediaSlot($db, (string) $upload['slot_id'])],
            static function (PDO $db) use ($user, $id, $duration, &$stored): array {
                $done = academyMediaUploadFinish($db, academyActor($user), $id, $duration);
                if (!m1PublishIsTrial()) $stored = academyMediaDirectory() . '/' . $done['file'];
                return $done;
            }));
    } catch (Throwable $error) {
        // The rows were rolled back after the file had moved: put it back, so the upload is still there to confirm again.
        if ($stored !== null && !is_file($part) && is_file($stored)) @rename($stored, $part);
        throw $error;
    }
}

// ---- Matching a folder of files ---------------------------------------------------

/**
 * Decides what to do with a batch of files: [{name, sha256, bytes}].
 * Outcomes: match, unmatched (no valid name or no slot), ambiguous (two files
 * claim one slot), duplicate (this exact content already fills the slot).
 */
function academyMediaClassify(PDO $db, array $files): array
{
    $claims = [];
    foreach ($files as $file) {
        $slot = academyMediaSlotFromName((string) $file['name']);
        if ($slot !== null) $claims[$slot['id']][] = $file['name'];
    }
    $out = [];
    foreach ($files as $file) {
        $name = (string) $file['name'];
        $slot = academyMediaSlotFromName($name);
        if ($slot === null) { $out[] = ['name' => $name, 'outcome' => 'unmatched', 'reason' => 'الاسم لا يطابق نمط الخانة (مثل FND-AQD-01-AR.mp3)']; continue; }
        $row = academyMediaSlot($db, $slot['id']);
        if ($row === null) { $out[] = ['name' => $name, 'outcome' => 'unmatched', 'reason' => 'لا توجد خانة بهذا الرقم في المنهج المستورد']; continue; }
        if (count($claims[$slot['id']]) > 1) { $out[] = ['name' => $name, 'outcome' => 'ambiguous', 'slot' => $slot['id'], 'reason' => 'ملفان يطلبان الخانة نفسها']; continue; }
        if ($row['sha256'] !== null && hash_equals((string) $row['sha256'], (string) $file['sha256'])) { $out[] = ['name' => $name, 'outcome' => 'duplicate', 'slot' => $slot['id'], 'reason' => 'المحتوى نفسه موجود في الخانة']; continue; }
        $out[] = ['name' => $name, 'outcome' => 'match', 'slot' => $slot['id']];
    }
    return $out;
}

/**
 * Takes the files of a staging folder (put there by FTP or the file manager),
 * attaches the ones that match a slot and queues the rest. The staged files
 * are left in place: a person removes them once the report looks right.
 */
function academyMediaImportFolder(PDO $db, string $actor, string $folder, bool $commit): array
{
    academyMigrate($db);
    $real = realpath($folder);
    if ($real === false || !is_dir($real) || is_link($folder)) throw new InvalidArgumentException('مجلد التجهيز غير موجود.');
    $files = [];
    foreach (scandir($real) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $real . '/' . $entry;
        if (!is_file($path) || is_link($path)) continue;
        $files[$entry] = ['name' => $entry, 'path' => $path, 'bytes' => (int) filesize($path), 'sha256' => hash_file('sha256', $path)];
        if (count($files) > 500) throw new InvalidArgumentException('أكثر من 500 ملف في المجلد. قسّمها.');
    }
    $plan = academyMediaClassify($db, array_values($files));
    $report = ['committed' => $commit, 'attached' => 0, 'unmatched' => 0, 'ambiguous' => 0, 'duplicate' => 0, 'rejected' => 0, 'items' => []];
    foreach ($plan as $item) {
        $file = $files[$item['name']];
        $outcome = $item['outcome'];
        $detail = $item['reason'] ?? '';
        if ($outcome === 'match') {
            $slot = academyMediaSlot($db, $item['slot']);
            try {
                $facts = academyMediaVerify($file['path'], $slot);
                if ($commit) {
                    academyMediaDiskCheck(academyMediaDirectory(), $facts['bytes']);
                    academyMediaQuotaCheck($db, $facts['bytes'], $slot['id']);
                    academyTx($db, fn () => academyMediaAttach($db, $actor, $slot, $file['path'], $facts['sha256'], $facts['bytes'], null, false));
                }
                $outcome = 'attached';
            } catch (InvalidArgumentException $error) {
                $outcome = 'rejected';
                $detail = $error->getMessage();
            }
        } elseif ($outcome === 'unmatched' && $commit) {
            $db->prepare('INSERT INTO academy_media_unmatched(name, sha256, bytes, reason, at) VALUES (?,?,?,?,?)')
                ->execute([mb_substr($file['name'], 0, 200), $file['sha256'], $file['bytes'], $detail, time()]);
        }
        $report[$outcome]++;
        $report['items'][] = ['name' => $item['name'], 'outcome' => $outcome, 'slot' => $item['slot'] ?? null, 'detail' => $detail];
    }
    return $report;
}

function academyMediaUnmatched(PDO $db, int $limit = 100): array
{
    return $db->query('SELECT id, name, sha256, bytes, reason, at FROM academy_media_unmatched ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC);
}

function academyMediaDismissUnmatched(PDO $db, int $id): void
{
    $db->prepare('DELETE FROM academy_media_unmatched WHERE id = ?')->execute([$id]);
}

/** Files on disk that no slot points to (replaced files, aborted runs); never deleted automatically. */
function academyMediaStorageReport(PDO $db): array
{
    $dir = academyMediaDirectory();
    $used = array_flip($db->query('SELECT file FROM academy_media WHERE file IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
    $orphans = [];
    $bytes = 0;
    $physical = 0;
    $files = 0;
    $inodes = [];
    $walk = static function (string $pattern, bool $checkUsed) use (&$bytes, &$physical, &$files, &$inodes, &$orphans, $used): void {
        foreach (glob($pattern) ?: [] as $path) {
            clearstatcache(true, $path);
            $stat = @stat($path);
            if ($stat === false) continue;
            $files++;
            $bytes += (int) $stat['size'];
            // Hard links count once: the same inode is the same bytes on the host.
            $key = $stat['dev'] . ':' . $stat['ino'];
            if (!isset($inodes[$key])) { $inodes[$key] = true; $physical += (int) $stat['blocks'] * 512; }
            if ($checkUsed && !isset($used[basename($path)])) $orphans[] = basename($path);
        }
    };
    $walk($dir . '/variants/V-*', false);
    $walk($dir . '/Academy-*', true);
    $walk($dir . '/variants/.part-*', false);
    $walk($dir . '/upload-*.part', false);
    return ['bytes' => $bytes, 'physicalBytes' => $physical, 'files' => $files, 'orphans' => $orphans, 'freeBytes' => (int) (@disk_free_space($dir) ?: 0)];
}

// ---- Publication ------------------------------------------------------------------

/** What the feed says about a published lesson's files: ready slots only, no file names. */
function academyMediaForLesson(PDO $db, string $lessonId): array
{
    $rows = $db->prepare("SELECT id, language, type, bytes, sha256, duration_seconds FROM academy_media WHERE lesson_id = ? AND status = 'ready' AND file IS NOT NULL ORDER BY id");
    $rows->execute([$lessonId]);
    return array_map(static fn (array $r): array => array_filter(['id' => $r['id'], 'language' => $r['language'], 'type' => $r['type'],
        'bytes' => (int) $r['bytes'], 'sha256' => $r['sha256'], 'durationSeconds' => $r['duration_seconds'] === null ? null : (int) $r['duration_seconds']],
        static fn (mixed $v): bool => $v !== null), $rows->fetchAll(PDO::FETCH_ASSOC));
}

/** A stored file reference that is safe to resolve: the served slot copy or the verified variant behind it. */
function academyMediaStoredPath(string $file): ?string
{
    if (preg_match('/\AAcademy-[a-f0-9]{32}\.(mp3|mp4|vtt)\z/', $file) !== 1
        && preg_match('/\Avariants\/V-[a-f0-9]{32}\.(mp3|mp4|vtt)\z/', $file) !== 1) return null;
    return academyMediaDirectory() . '/' . $file;
}

/** A slot is servable only while its lesson is published and the file on disk still has the recorded size. */
function academyMediaServable(PDO $db, string $slotId): ?array
{
    // Audio/video slots, and subtitle slots (FND-AQD-01-AR.vtt) filled from an active subtitle file.
    // A file of a lesson made in the dashboard has its own id and its own rule: the published version must name it.
    if (function_exists('academyCatalogMediaServable') && str_starts_with($slotId, 'X-MD-')) return academyCatalogMediaServable($db, $slotId);
    $slot = academyMediaSlotFromName($slotId);
    $isSubtitle = preg_match('/\A(?:FND|INT|ADV)-[A-Z]{3}-\d{2,3}-(?:AR|EN)\.vtt\z/', $slotId) === 1;
    if (!$isSubtitle && ($slot === null || $slot['id'] !== $slotId)) return null;
    $row = academyMediaSlot($db, $slotId);
    if ($row === null || $row['status'] !== 'ready' || !is_string($row['file'])) return null;
    $path = academyMediaStoredPath($row['file']);
    if ($path === null) return null;
    $item = academyItem($db, 'lesson', (string) $row['lesson_id']);
    if ($item === null || $item['published_revision'] === null) return null;
    if (!is_file($path) || is_link($path) || filesize($path) !== (int) $row['bytes']) return null;
    return ['path' => $path, 'bytes' => (int) $row['bytes'], 'type' => $row['type'], 'sha256' => $row['sha256']];
}

function serveAcademyMedia(PDO $db, mixed $id): never
{
    academyMigrate($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    $media = is_string($id) ? academyMediaServable($db, $id) : null;
    if ($media === null) {
        http_response_code(404);
        exit;
    }
    $size = $media['bytes'];
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    $bounds = libraryByteRange($range, $size);
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($bounds === null) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    [$start, $end] = $bounds;
    $remaining = $end - $start + 1;
    header('Content-Type: ' . match ($media['type']) { 'audio' => 'audio/mpeg', 'subtitle' => 'text/vtt; charset=utf-8', default => 'video/mp4' });
    header('Content-Length: ' . $remaining);
    if ($range !== '') {
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    if ($method === 'HEAD') exit;
    $file = fopen($media['path'], 'rb');
    if ($file === false) exit;
    set_time_limit(0);
    fseek($file, $start);
    while ($remaining > 0 && !feof($file) && !connection_aborted()) {
        $chunk = fread($file, min(1048576, $remaining));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        $remaining -= strlen($chunk);
        flush();
    }
    fclose($file);
    exit;
}
