<?php
declare(strict_types=1);
require_once __DIR__ . '/bulk.php';
require_once __DIR__ . '/library-catalog.php';

const MAX_LIBRARY_SEASONS = 30;
const MAX_SEASON_EPISODES = 200;
const MAX_DEVOTIONAL_RECORDING_BYTES = 12 * 1024 * 1024;

function seasonIndex(array $rows, string $id): int
{
    foreach ($rows as $i => $row) {
        if (($row['id'] ?? '') === $id) return $i;
    }
    throw new InvalidArgumentException('الموسم أو الحلقة غير موجودة.');
}

function libraryMediaDirectory(): string
{
    $dir = storage() . '/library-media';
    if ((!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) || is_link($dir)) {
        throw new RuntimeException('Media storage unavailable');
    }
    return $dir;
}

/** Immutable files are kept privately, including those needed by old publications. */
function storeLibraryMedia(string $tmp, string $format, bool $uploaded): array
{
    $extension = match ($format) {
        'audio' => 'mp3', 'video' => 'mp4',
        default => throw new InvalidArgumentException('اختر صوت MP3 أو فيديو MP4.'),
    };
    if (!is_file($tmp) || is_link($tmp) || ($uploaded && !is_uploaded_file($tmp))) {
        throw new InvalidArgumentException('ملف الرفع غير صالح.');
    }
    $bytes = filesize($tmp);
    $allowed = $format === 'audio' ? ['audio/mpeg'] : ['video/mp4', 'application/mp4'];
    if ($bytes === false || $bytes < 1024 || $bytes > MAX_STORY_BYTES ||
        !in_array((new finfo(FILEINFO_MIME_TYPE))->file($tmp), $allowed, true)) {
        throw new InvalidArgumentException('الصيغة أو الحجم غير صالح (الحد الأقصى ١٫٥ جيجابايت).');
    }
    $name = 'Library-' . bin2hex(random_bytes(16)) . '.' . $extension;
    $target = libraryMediaDirectory() . '/' . $name;
    if (!($uploaded ? move_uploaded_file($tmp, $target) : rename($tmp, $target))) {
        throw new RuntimeException('Media upload failed');
    }
    chmod($target, 0600);
    $digest = hash_file('sha256', $target);
    if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
        @unlink($target);
        throw new RuntimeException('Media integrity check failed');
    }
    // New references carry their content digest; legacy references without it remain readable.
    return ['file' => $name, 'bytes' => $bytes, 'sha256' => $digest];
}

function uploadLibraryMedia(string $format): array
{
    $file = $_FILES['recording'] ?? [];
    $tmp = $file['tmp_name'] ?? '';
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp)) {
        throw new InvalidArgumentException('تعذّر رفع الملف. تحقّق من الحد المسموح به في الاستضافة.');
    }
    return storeLibraryMedia($tmp, $format, true);
}

/** Final number identifies the episode; the season is chosen explicitly. */
function libraryRecordingIdentity(string $name): array
{
    if (strlen($name) > 200 || !preg_match('/\A(?:[A-Za-z0-9][A-Za-z0-9_-]*[-_])?([0-9]{1,6})\.(mp3|mp4)\z/i', $name, $m) || (int) $m[1] < 1) {
        throw new InvalidArgumentException('استخدم اسمًا مثل Madar-Seerah-001.mp3 أو 001.mp4.');
    }
    return [(int) $m[1], strtolower($m[2]) === 'mp3' ? 'audio' : 'video'];
}

/** Pair audio/video by number. Existing titles and recordings are never overwritten in bulk. */
function attachLibraryRecording(array $season, string $name, callable $store): array
{
    [$number, $format] = libraryRecordingIdentity($name);
    $index = array_search($number, array_column($season['episodes'], 'number'), true);
    if ($index === false) {
        if (count($season['episodes']) >= MAX_SEASON_EPISODES) {
            throw new InvalidArgumentException('بلغ الموسم الحد الأقصى للحلقات.');
        }
        $index = count($season['episodes']);
        $season['episodes'][] = [
            'id' => 'ep-' . bin2hex(random_bytes(8)),
            'number' => $number,
            'title' => ['ar' => 'الحلقة ' . $number, 'en' => 'Episode ' . $number],
            'media' => [],
        ];
    }
    if (isset($season['episodes'][$index]['media'][$format])) {
        throw new InvalidArgumentException('التسجيل موجود. استخدم زر الاستبدال داخل الحلقة.');
    }
    $season['episodes'][$index]['media'][$format] = $store($format);
    return $season;
}

/** Only metadata changes are published; removing an episode never deletes its file. */
function changeLibrarySeason(array $section, string $operation, ?string $staged = null, ?string $filename = null): array
{
    $seasons = $section['seasons'] ?? [];
    if ($operation === 'remove_seasons') {
        // Several seasons (with their episodes) out of the draft at once; every one named must exist.
        $chosen = bulkSelection();
        if ($chosen === []) throw new InvalidArgumentException('حدّد موسمًا واحدًا على الأقل.');
        foreach ($chosen as $one) seasonIndex($seasons, $one);
        $seasons = array_values(array_filter($seasons, static fn (array $s): bool => !in_array($s['id'], $chosen, true)));
    } elseif ($operation === 'add_season') {
        if (count($seasons) >= MAX_LIBRARY_SEASONS) throw new InvalidArgumentException('وصلت للحد الأقصى للمواسم.');
        $seasons[] = ['id' => 'season-' . bin2hex(random_bytes(8)), 'title' => bilingual('season'), 'episodes' => []];
    } elseif ($operation === 'episode_up' || $operation === 'episode_down') {
        // M4-04: a new place for an episode. Its number, id, files, titles and text are not touched (see library-catalog.php).
        seasonIndex($seasons, field('season'));
        $section['seasons'] = $seasons;
        return libraryEpisodeMove($section, field('season'), field('episode'), $operation === 'episode_up' ? 'up' : 'down');
    } else {
        $index = seasonIndex($seasons, field('season'));
        $season = &$seasons[$index];
        if ($operation === 'season_cover') {
            // A cover is a reference to an HTTPS picture; the picture is not stored here. Showing it needs a newer app release.
            if (trim(field('cover')) === '') unset($season['cover']);
            else $season['cover'] = httpsLink('cover');
        } elseif ($operation === 'rename_season') {
            $season['title'] = bilingual('season');
        } elseif ($operation === 'remove_season') {
            array_splice($seasons, $index, 1);
        } elseif ($operation === 'season_up' || $operation === 'season_down') {
            $next = $index + ($operation === 'season_up' ? -1 : 1);
            if (isset($seasons[$next])) {
                unset($season);
                [$seasons[$index], $seasons[$next]] = [$seasons[$next], $seasons[$index]];
            }
        } elseif ($operation === 'bulk_upload' || $operation === 'bulk_drive') {
            if ($operation === 'bulk_drive') {
                if ($staged === null || $filename === null) throw new InvalidArgumentException('لم يُنزّل الملف.');
                $season = attachLibraryRecording($season, $filename, fn ($format) => storeLibraryMedia($staged, $format, false));
            } else {
                $name = $_FILES['recording']['name'] ?? '';
                if (!is_string($name)) throw new InvalidArgumentException('اسم الملف غير صالح.');
                $season = attachLibraryRecording($season, $name, fn ($format) => uploadLibraryMedia($format));
            }
        } elseif ($operation === 'remove_episodes') {
            // Several episodes of this season out of the draft at once, with or without recordings (the files themselves are not touched).
            $chosen = bulkSelection();
            if ($chosen === []) throw new InvalidArgumentException('حدّد حلقة واحدة على الأقل.');
            foreach ($chosen as $one) seasonIndex($season['episodes'], $one);
            $season['episodes'] = array_values(array_filter($season['episodes'], static fn (array $e): bool => !in_array($e['id'], $chosen, true)));
        } elseif ($operation === 'add_episode') {
            $number = integer(field('number'), 1, 999999);
            if (count($season['episodes']) >= MAX_SEASON_EPISODES || in_array($number, array_column($season['episodes'], 'number'), true)) {
                throw new InvalidArgumentException('رقم الحلقة موجود أو بلغ الموسم الحد الأقصى.');
            }
            $season['episodes'][] = ['id' => 'ep-' . bin2hex(random_bytes(8)), 'number' => $number, 'title' => bilingual('episode'), 'media' => []];
        } else {
            $episodeIndex = seasonIndex($season['episodes'], field('episode'));
            $episode = &$season['episodes'][$episodeIndex];
            switch ($operation) {
                case 'rename_episode':
                    $number = integer(field('number'), 1, 999999);
                    foreach ($season['episodes'] as $i => $other) {
                        if ($i !== $episodeIndex && $other['number'] === $number) throw new InvalidArgumentException('رقم الحلقة موجود.');
                    }
                    $episode['number'] = $number;
                    $episode['title'] = bilingual('episode');
                    break;
                case 'remove_episode':
                    array_splice($season['episodes'], $episodeIndex, 1);
                    break;
                case 'upload_episode':
                    $format = field('format');
                    $episode['media'][$format] = uploadLibraryMedia($format);
                    break;
                case 'remove_media':
                    $format = field('format');
                    if (!in_array($format, ['audio', 'video'], true)) throw new InvalidArgumentException('صيغة غير صالحة.');
                    unset($episode['media'][$format]);
                    break;
                default:
                    throw new InvalidArgumentException('إجراء غير متاح.');
            }
        }
    }
    unset($episode, $season);
    $section['seasons'] = array_values($seasons);
    return $section;
}

function publishedLibraryMedia(array $payload, string $name): ?array
{
    foreach ($payload['appearance']['sections'] ?? [] as $section) {
        if (($section['kind'] ?? '') !== 'links' || ($section['visible'] ?? true) === false) continue;
        foreach ($section['seasons'] ?? [] as $season) {
            foreach ($season['episodes'] ?? [] as $episode) {
                foreach (['audio', 'video'] as $format) {
                    $media = $episode['media'][$format] ?? null;
                    if (($media['file'] ?? null) === $name) return $media;
                }
            }
        }
    }
    return publishedDevotionalAudio($payload, $name);
}

/**
 * Sets one explicitly uploaded recording on an entry. Direct form fields and
 * imported variant JSON cannot manufacture public media references.
 */
function devotionalAudio(array $item, array $previous, string $slot): array
{
    unset($item['recording']);
    $upload = $_FILES['devotional']['error'][$slot] ?? UPLOAD_ERR_NO_FILE;
    if ($upload !== UPLOAD_ERR_NO_FILE) {
        $tmp = $_FILES['devotional']['tmp_name'][$slot] ?? null;
        $size = $_FILES['devotional']['size'][$slot] ?? null;
        if ($upload !== UPLOAD_ERR_OK || !is_string($tmp) ||
            !is_int($size) || $size > MAX_DEVOTIONAL_RECORDING_BYTES) {
            throw new InvalidArgumentException('اختر ملف MP3 حجمه لا يتجاوز ١٢ ميجابايت.');
        }
        $item['recording'] = storeLibraryMedia($tmp, 'audio', true);
    } elseif (($_POST['remove_devotional'][$slot] ?? '') !== '1' &&
        isset($previous['recording'])) {
        $item['recording'] = $previous['recording'];
    }
    return $item;
}

/** Attaches one validated MP3 without editing the dua's other fields. */
function attachDailyDuaRecording(array $payload, string $id, string $staged): array
{
    $rows = contentRows($payload, 'daily_duas', '');
    $index = array_search($id, array_column($rows, 'id'), true);
    if ($id === '' || $index === false) {
        throw new InvalidArgumentException('الدعاء غير موجود. أعد فتح السجل ثم حاول مرة أخرى.');
    }
    $bytes = is_file($staged) ? filesize($staged) : false;
    if ($bytes === false || $bytes > MAX_DEVOTIONAL_RECORDING_BYTES) {
        throw new InvalidArgumentException('اختر ملف MP3 حجمه لا يتجاوز ١٢ ميجابايت.');
    }
    try {
        $rows[$index]['recording'] = storeLibraryMedia($staged, 'audio', false);
    } catch (InvalidArgumentException $failure) {
        throw new InvalidArgumentException('الملف الذي تم تنزيله ليس تسجيل MP3 صالحًا.', 0, $failure);
    }
    $payload['dailyDuas'] = $rows;
    return $payload;
}

function importDailyDuaAudio(
    PDO $db,
    array $seed,
    int $revision,
    string $id,
    string $link,
    array $actor,
    ?callable $recheckAccess = null,
): void {
    $state = library($db);
    if ((int) $state['revision'] !== $revision) {
        throw new InvalidArgumentException('تغيّرت المسودة. أعِد فتح الدعاء ثم أعد المحاولة.');
    }
    $payload = json_decode($state['draft'], true, 64, JSON_THROW_ON_ERROR);
    if ($id === '' || !in_array($id, array_column(contentRows($payload, 'daily_duas', ''), 'id'), true)) {
        throw new InvalidArgumentException('الدعاء غير موجود في المسودة.');
    }
    if (strlen($link) > 2048) {
        throw new InvalidArgumentException('رابط Google Drive طويل أكثر من اللازم.');
    }
    importDriveFile(trim($link), 'dua.mp3', bin2hex(random_bytes(16)), function (string $staged) use (
        $db, $seed, $revision, $id, $actor, $recheckAccess,
    ): void {
        $user = $recheckAccess === null ? $actor : $recheckAccess();
        $previousPost = $_POST;
        $_POST = ['revision' => (string) $revision, 'original' => $id];
        try {
            updateLibrary($db, 'save', $seed, 'daily_duas', '', $user, $staged);
        } finally {
            $_POST = $previousPost;
        }
    }, MAX_DEVOTIONAL_RECORDING_BYTES);
}

function devotionalEntryAudio(array $entry, array $previous, string $slot): array
{
    if (!isset($entry['variants'])) {
        return devotionalAudio($entry, ($entry['hadith'] ?? null) === ($previous['hadith'] ?? null) ? $previous : [], $slot);
    }
    $old = array_column($previous['variants'] ?? [], null, 'hadith');
    unset($entry['recording']);
    foreach ($entry['variants'] as &$variant) {
        $id = $variant['hadith'];
        $variant = devotionalAudio($variant, $old[$id] ?? [], $slot . '-' . $id);
    }
    unset($variant);
    return $entry;
}

function publishedDevotionalAudio(array $payload, string $name): ?array
{
    $adhkar = $payload['adhkar'] ?? [];
    $entries = [...($payload['dailyDuas'] ?? []), ...($adhkar['daily']['entries'] ?? []), ...($adhkar['merits'] ?? [])];
    foreach ($adhkar['hisn']['topics'] ?? [] as $topic) {
        array_push($entries, ...($topic['entries'] ?? []));
    }
    foreach ($entries as $entry) {
        foreach ($entry['variants'] ?? [$entry] as $variant) {
            $audio = $variant['recording'] ?? null;
            if (($audio['file'] ?? null) === $name) return $audio;
        }
    }
    return null;
}

/** Single byte ranges for Android video/audio seeking; rejects invalid ranges. */
function libraryByteRange(string $range, int $size): ?array
{
    if ($range === '') return [0, $size - 1];
    if (!preg_match('/\Abytes=([0-9]{0,18})-([0-9]{0,18})\z/', $range, $m) || ($m[1] === '' && $m[2] === '')) return null;
    if ($m[1] === '') {
        $suffix = (int) $m[2];
        return $suffix > 0 ? [max(0, $size - $suffix), $size - 1] : null;
    }
    $start = (int) $m[1];
    $end = $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2]);
    return $start < $size && $start <= $end ? [$start, $end] : null;
}

/**
 * Lightweight process counters for isolated regression/benchmark tests.
 * They never decide whether media is served; they only measure work done.
 */
function &libraryMediaStatsRef(): array
{
    static $stats = [
        'hash_calls' => 0, 'hash_bytes' => 0,
        'cache_hits' => 0, 'cache_misses' => 0,
        'request_hits' => 0, 'legacy_checks' => 0,
    ];
    return $stats;
}

function libraryMediaValidationStats(bool $reset = false): array
{
    $stats = &libraryMediaStatsRef();
    if ($reset) {
        foreach ($stats as $key => $_) $stats[$key] = 0;
    }
    return $stats;
}

function libraryMediaStatMeta(array $stat): array
{
    return [
        'dev' => (string) ($stat['dev'] ?? ''),
        'ino' => (string) ($stat['ino'] ?? ''),
        'mtime' => (int) ($stat['mtime'] ?? 0),
        'ctime' => (int) ($stat['ctime'] ?? 0),
        'bytes' => (int) ($stat['size'] ?? 0),
    ];
}

function libraryMediaMetaMatches(array $a, array $b): bool
{
    return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino']
        && $a['mtime'] === $b['mtime'] && $a['ctime'] === $b['ctime']
        && $a['bytes'] === $b['bytes'];
}

/** Ensure the additive media-validation cache exists without requiring the M1 runtime switch. */
function libraryMediaCacheTable(PDO $db): bool
{
    static $checked = null;
    if ($checked === null) $checked = new WeakMap();
    if (isset($checked[$db])) return $checked[$db];
    $ok = false;
    try {
        $db->query('SELECT 1 FROM m1_media_cache LIMIT 0');
        $ok = true;
    } catch (Throwable) {
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS m1_media_cache (
                file TEXT PRIMARY KEY, bytes INTEGER NOT NULL, sha256 TEXT NOT NULL,
                dev TEXT NOT NULL, ino TEXT NOT NULL, mtime INTEGER NOT NULL, ctime INTEGER NOT NULL,
                validated_at INTEGER NOT NULL)');
            $ok = true;
        } catch (Throwable) {
            $ok = false;
        }
    }
    $checked[$db] = $ok;
    return $ok;
}

/** Drop a cached verification row; the next request hashes the file again. */
function libraryMediaCacheForget(PDO $db, string $name): void
{
    if (!libraryMediaCacheTable($db)) return;
    try {
        $db->prepare('DELETE FROM m1_media_cache WHERE file = ?')->execute([$name]);
    } catch (Throwable) {
        // Cache is an optimisation only; integrity checks still run on a miss.
    }
}

function libraryMediaHashHandle($handle): array
{
    $stats = &libraryMediaStatsRef();
    $stats['hash_calls']++;
    $hash = hash_init('sha256');
    $bytes = 0;
    if (fseek($handle, 0) !== 0) return [null, 0];
    while (!feof($handle)) {
        $chunk = fread($handle, 1048576);
        if ($chunk === false) return [null, 0];
        if ($chunk === '') {
            if (feof($handle)) break;
            continue;
        }
        $length = strlen($chunk);
        $bytes += $length;
        $stats['hash_bytes'] += $length;
        hash_update($hash, $chunk);
    }
    return [hash_final($hash), $bytes];
}

/**
 * Inspect one media reference and return its actual SHA-256 when required.
 * Metadata cache entries are trusted only when device, inode, size, mtime and
 * ctime all match, the stored hash is well formed, and validation happened in
 * a later second than the file metadata (so same-second rewrites cannot hide).
 *
 * @return array{ok:bool, reason:string, actual:?string, meta?:array}
 */
function libraryMediaInspect(PDO $db, string $name, array $reference, bool $forceHash = false, bool $digestLegacy = false): array
{
    $stats = &libraryMediaStatsRef();
    $bytes = $reference['bytes'] ?? null;
    if (!is_int($bytes) || $bytes < 1) return ['ok' => false, 'reason' => 'reference', 'actual' => null];
    $dir = storage() . '/library-media';
    $path = $dir . '/' . $name;
    if (is_link($dir) || is_link($path) || !is_file($path)) return ['ok' => false, 'reason' => 'missing', 'actual' => null];
    clearstatcache(true, $path);
    $stat = @stat($path);
    if (!is_array($stat) || (int) $stat['size'] !== $bytes) return ['ok' => false, 'reason' => 'size', 'actual' => null];
    $hasDigest = array_key_exists('sha256', $reference) && $reference['sha256'] !== null;
    if ($hasDigest && (!is_string($reference['sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $reference['sha256']))) {
        return ['ok' => false, 'reason' => 'reference', 'actual' => null];
    }
    if (!$hasDigest && !$digestLegacy) {
        $stats['legacy_checks']++;
        return ['ok' => true, 'reason' => 'legacy', 'actual' => null];
    }
    $meta = libraryMediaStatMeta($stat);
    static $request = [];
    $cached = $request[$name] ?? null;
    if ($cached !== null && libraryMediaMetaMatches($cached['meta'], $meta) && (!$forceHash || $cached['fresh'])) {
        $stats['request_hits']++;
        return ['ok' => true, 'reason' => 'request', 'actual' => $cached['sha256'], 'meta' => $meta];
    }
    if (!$forceHash && libraryMediaCacheTable($db)) {
        try {
            $query = $db->prepare('SELECT bytes, sha256, dev, ino, mtime, ctime, validated_at FROM m1_media_cache WHERE file = ?');
            $query->execute([$name]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            $query->closeCursor();
            if ($row !== false && is_string($row['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $row['sha256'])) {
                $rowMeta = [
                    'dev' => (string) $row['dev'], 'ino' => (string) $row['ino'],
                    'mtime' => (int) $row['mtime'], 'ctime' => (int) $row['ctime'], 'bytes' => (int) $row['bytes'],
                ];
                if (libraryMediaMetaMatches($rowMeta, $meta) &&
                    (int) $row['validated_at'] > max((int) $row['mtime'], (int) $row['ctime'])) {
                    $stats['cache_hits']++;
                    $request[$name] = ['sha256' => $row['sha256'], 'meta' => $meta, 'fresh' => false];
                    return ['ok' => true, 'reason' => 'cache', 'actual' => $row['sha256'], 'meta' => $meta];
                }
            }
        } catch (Throwable) {
            // Cache read failed: fall through to a full integrity hash.
        }
    }
    $handle = @fopen($path, 'rb');
    if ($handle === false) return ['ok' => false, 'reason' => 'missing', 'actual' => null];
    $before = fstat($handle);
    if (!is_array($before) || !libraryMediaMetaMatches(libraryMediaStatMeta($before), $meta)) {
        fclose($handle);
        return ['ok' => false, 'reason' => 'changed', 'actual' => null];
    }
    $stats['cache_misses']++;
    [$actual, $readBytes] = libraryMediaHashHandle($handle);
    $after = fstat($handle);
    fclose($handle);
    if (!is_string($actual) || $readBytes !== $bytes || !is_array($after) ||
        !libraryMediaMetaMatches(libraryMediaStatMeta($after), $meta)) {
        return ['ok' => false, 'reason' => 'changed', 'actual' => null];
    }
    if (libraryMediaCacheTable($db)) {
        try {
            $db->prepare('INSERT INTO m1_media_cache(file, bytes, sha256, dev, ino, mtime, ctime, validated_at)
                VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(file) DO UPDATE SET
                bytes=excluded.bytes, sha256=excluded.sha256, dev=excluded.dev, ino=excluded.ino,
                mtime=excluded.mtime, ctime=excluded.ctime, validated_at=excluded.validated_at')
                ->execute([$name, $bytes, $actual, $meta['dev'], $meta['ino'], $meta['mtime'], $meta['ctime'], time()]);
        } catch (Throwable) {
            // The verified bytes are still returned; only the cache write failed.
        }
    }
    $request[$name] = ['sha256' => $actual, 'meta' => $meta, 'fresh' => true];
    return ['ok' => true, 'reason' => 'hash', 'actual' => $actual, 'meta' => $meta];
}

/** Legacy references without sha256 are checked by size; new ones by SHA-256 too. */
function libraryMediaFileValid(array $media, string $path, ?PDO $db = null, ?string $name = null, bool $forceHash = false): bool
{
    if (!isset($media['bytes']) || !is_int($media['bytes']) || $media['bytes'] < 1 ||
        is_link(dirname($path)) || is_link($path) || !is_file($path) || filesize($path) !== $media['bytes']) {
        return false;
    }
    if (!array_key_exists('sha256', $media) || $media['sha256'] === null) return true;
    if (!is_string($media['sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $media['sha256'])) return false;
    if ($db !== null && $name !== null) {
        $checked = libraryMediaInspect($db, $name, $media, $forceHash, false);
        $actual = $checked['actual'] ?? null;
    } else {
        $actual = hash_file('sha256', $path);
    }
    return is_string($actual) && hash_equals($media['sha256'], $actual);
}

function serveLibraryMedia(PDO $db, mixed $name): never
{
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    if (!is_string($name) || !preg_match('/\ALibrary-[a-f0-9]{32}\.(mp3|mp4)\z/', $name)) {
        http_response_code(404);
        exit;
    }
    $body = $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn();
    $media = is_string($body) ? publishedLibraryMedia(json_decode($body, true, 64, JSON_THROW_ON_ERROR), $name) : null;
    $path = libraryMediaDirectory() . '/' . $name;
    if ($media === null || !libraryMediaFileValid($media, $path, $db, $name)) {
        http_response_code(404);
        exit;
    }
    $size = $media['bytes'];
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    $bounds = libraryByteRange($range, $size);
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store');
    if ($bounds === null) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    [$start, $end] = $bounds;
    $remaining = $end - $start + 1;
    header('Content-Type: ' . (str_ends_with($name, '.mp3') ? 'audio/mpeg' : 'video/mp4'));
    header('Content-Length: ' . $remaining);
    if ($range !== '') {
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    if ($method === 'HEAD') exit;
    $file = fopen($path, 'rb');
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
