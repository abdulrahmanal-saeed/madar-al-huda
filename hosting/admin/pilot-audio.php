<?php
declare(strict_types=1);

/*
 * Private voice notes for the Pilot Review channel.
 *
 * Files live under the private storage folder (outside public_html) in
 * pilot-audio/ with server-generated names. The database keeps only metadata
 * and a relative storage name. Playback is authenticated:
 *   - a reviewer (X-Pilot-Key) may play only their own active attachment and
 *     only while their key is active and the lesson is still assigned to them;
 *   - the owner (admin session) may play or download any attachment and may
 *     remove a file while keeping the audit row.
 *
 * An audio submission creates one append-only lesson_reviews row (decision
 * "note") plus one pilot_audio_notes row linked to it. A note, with or without
 * audio, never counts as scholarly/language approval or publication consent.
 */

const PILOT_AUDIO_ID_PATTERN = '/\Apa_[a-f0-9]{32}\z/D';
const PILOT_AUDIO_STORAGE_PATTERN = '/\Apa_[a-f0-9]{32}\.m4a\z/D';
const PILOT_AUDIO_DEFAULT_MAX_DURATION = 600;
const PILOT_AUDIO_DEFAULT_MAX_BYTES = 15728640; // 15 MiB
const PILOT_AUDIO_DEFAULT_QUOTA_BYTES = 1073741824; // 1 GiB
const PILOT_AUDIO_TMP_TTL = 3600;
const PILOT_AUDIO_IDEMPOTENCY_PATTERN = '/\A[A-Za-z0-9_-]{8,80}\z/D';

final class PilotAudioError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}

function pilotAudioMigrate(PDO $db): void
{
    pilotMigrate($db);
    $db->exec('CREATE TABLE IF NOT EXISTS pilot_audio_notes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        attachment_id TEXT NOT NULL UNIQUE,
        review_id INTEGER NOT NULL,
        lesson_id TEXT NOT NULL,
        lesson_version INTEGER NOT NULL,
        content_hash TEXT NOT NULL,
        reviewer_key_id INTEGER NOT NULL,
        reviewer_name TEXT NOT NULL,
        format TEXT NOT NULL DEFAULT \'m4a\',
        mime TEXT NOT NULL DEFAULT \'audio/mp4\',
        bytes INTEGER NOT NULL,
        duration_ms INTEGER NOT NULL,
        sha256 TEXT NOT NULL,
        storage_name TEXT NOT NULL,
        upload_status TEXT NOT NULL DEFAULT \'ready\',
        idempotency_key TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        deleted_at INTEGER,
        deleted_by TEXT,
        UNIQUE (reviewer_key_id, idempotency_key)
    )');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS pilot_audio_review ON pilot_audio_notes(review_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS pilot_audio_lesson ON pilot_audio_notes(lesson_id, lesson_version, content_hash)');
    $db->exec('CREATE INDEX IF NOT EXISTS pilot_audio_key ON pilot_audio_notes(reviewer_key_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS pilot_audio_status ON pilot_audio_notes(upload_status, created_at)');
}

/** Configurable limits, stored in pilot_settings (metadata only; never file reads). */
function pilotAudioSettings(PDO $db): array
{
    pilotMigrate($db);
    $defaults = [
        'audio_max_duration_seconds' => PILOT_AUDIO_DEFAULT_MAX_DURATION,
        'audio_max_bytes' => PILOT_AUDIO_DEFAULT_MAX_BYTES,
        'audio_quota_bytes' => PILOT_AUDIO_DEFAULT_QUOTA_BYTES,
    ];
    $rows = $db->query("SELECT name, value FROM pilot_settings WHERE name IN ('audio_max_duration_seconds','audio_max_bytes','audio_quota_bytes')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if (isset($defaults[$row['name']]) && preg_match('/^\d+$/D', (string) $row['value'])) {
            $defaults[$row['name']] = (int) $row['value'];
        }
    }
    return $defaults;
}

function pilotAudioSaveSettings(PDO $db, int $durationSeconds, int $maxBytes, int $quotaBytes): array
{
    if ($durationSeconds < 1 || $durationSeconds > 1800) throw new InvalidArgumentException('Recording duration must be between 1 and 1800 seconds.');
    if ($maxBytes < 1024 || $maxBytes > 104857600) throw new InvalidArgumentException('Maximum file size must be between 1 KB and 100 MB.');
    if ($quotaBytes < $maxBytes || $quotaBytes > 10737418240) throw new InvalidArgumentException('Storage quota must cover the maximum file size and not exceed 10 GB.');
    pilotMigrate($db);
    $save = $db->prepare('INSERT INTO pilot_settings(name, value) VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value');
    $save->execute(['audio_max_duration_seconds', (string) $durationSeconds]);
    $save->execute(['audio_max_bytes', (string) $maxBytes]);
    $save->execute(['audio_quota_bytes', (string) $quotaBytes]);
    return ['max_duration_seconds' => $durationSeconds, 'max_bytes' => $maxBytes, 'quota_bytes' => $quotaBytes];
}

/** The private audio folder: never inside public_html. */
function pilotAudioDirectory(): string
{
    $dir = defined('PILOT_AUDIO_DIR') ? (string) constant('PILOT_AUDIO_DIR') : storage() . '/pilot-audio';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) {
        throw new RuntimeException('Private audio storage is unavailable');
    }
    @chmod($dir, 0700);
    if (!is_writable($dir)) throw new RuntimeException('Private audio storage is not writable');
    return rtrim($dir, '/\\');
}

function pilotAudioTempDirectory(): string
{
    $dir = pilotAudioDirectory() . '/tmp';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) {
        throw new RuntimeException('Audio temporary folder is unavailable');
    }
    @chmod($dir, 0700);
    return $dir;
}

function pilotAudioStoragePath(string $storageName): string
{
    if (preg_match(PILOT_AUDIO_STORAGE_PATTERN, $storageName) !== 1) {
        throw new InvalidArgumentException('Invalid audio storage reference');
    }
    return pilotAudioDirectory() . '/' . $storageName;
}

function pilotAudioTempPath(string $token): string
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $token) !== 1) throw new InvalidArgumentException('Invalid temporary token');
    return pilotAudioTempDirectory() . '/' . $token . '.part';
}

/** Deletes abandoned temporary files. Returns the count removed. */
function pilotAudioCleanupTemporary(?int $maxAgeSeconds = PILOT_AUDIO_TMP_TTL): int
{
    $dir = pilotAudioTempDirectory();
    $cutoff = time() - max(1, $maxAgeSeconds ?? PILOT_AUDIO_TMP_TTL);
    $removed = 0;
    foreach (glob($dir . '/*.part') ?: [] as $path) {
        if (!is_file($path) || is_link($path)) continue;
        $mtime = @filemtime($path);
        if ($mtime !== false && $mtime < $cutoff && @unlink($path)) $removed++;
    }
    return $removed;
}

/** Read one MP4 box header at the current stream offset. */
function pilotAudioBox($handle, int $limit): ?array
{
    $pos = ftell($handle);
    if ($pos === false || $pos + 8 > $limit) return null;
    $header = fread($handle, 8);
    if (!is_string($header) || strlen($header) !== 8) return null;
    $parts = unpack('Nsize/a4type', $header);
    $size = (int) $parts['size'];
    $type = (string) $parts['type'];
    if ($size === 1) {
        $ext = fread($handle, 8);
        if (!is_string($ext) || strlen($ext) !== 8) return null;
        $hi = unpack('N', substr($ext, 0, 4))[1];
        $lo = unpack('N', substr($ext, 4, 4))[1];
        if ($hi !== 0) return null;
        $size = $lo;
        $headerSize = 16;
    } else {
        $headerSize = 8;
    }
    if ($size === 0) $size = $limit - $pos;
    if ($size < $headerSize || $pos + $size > $limit) return null;
    return ['type' => $type, 'size' => $size, 'headerSize' => $headerSize, 'offset' => $pos, 'end' => $pos + $size];
}

function pilotAudioFindBoxes(string $bytes, int $start, int $end, int $depth = 0): array
{
    $out = [];
    $offset = $start;
    while ($offset + 8 <= $end && count($out) < 4096) {
        $header = substr($bytes, $offset, 8);
        $parts = unpack('Nsize/a4type', $header);
        $size = (int) $parts['size'];
        $type = (string) $parts['type'];
        $headerSize = 8;
        if ($size === 1) {
            if ($offset + 16 > $end) break;
            $ext = unpack('Nhi/Nlo', substr($bytes, $offset + 8, 8));
            if ($ext['hi'] !== 0) break;
            $size = $ext['lo'];
            $headerSize = 16;
        } elseif ($size === 0) {
            $size = $end - $offset;
        }
        if ($size < $headerSize || $offset + $size > $end) break;
        $box = ['type' => $type, 'start' => $offset + $headerSize, 'end' => $offset + $size, 'size' => $size];
        if ($depth < 3 && in_array($type, ['moov', 'trak', 'mdia', 'minf', 'stbl', 'udta'], true)) {
            $box['children'] = pilotAudioFindBoxes($bytes, $box['start'], $box['end'], $depth + 1);
        }
        $out[] = $box;
        $offset += $size;
    }
    return $out;
}

function pilotAudioFlattenBoxes(array $boxes): array
{
    $out = [];
    foreach ($boxes as $box) {
        $out[] = $box;
        if (isset($box['children'])) $out = array_merge($out, pilotAudioFlattenBoxes($box['children']));
    }
    return $out;
}

/**
 * Validates the real MP4/M4A structure: ftyp brand, moov/mvhd duration and an
 * audio handler (soun). Returns metadata or throws PilotAudioError.
 */
function pilotAudioInspectM4a(string $path, array $settings): array
{
    if (!is_file($path) || is_link($path)) throw new PilotAudioError(422, 'invalid_audio');
    $bytes = filesize($path);
    if ($bytes === false || $bytes < 32) throw new PilotAudioError(422, 'invalid_audio');
    if ($bytes > $settings['audio_max_bytes']) throw new PilotAudioError(413, 'too_large');

    $finfoMime = null;
    if (class_exists('finfo')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $finfoMime = is_string($mime) ? strtolower($mime) : null;
        $allowedMimes = ['audio/mp4', 'video/mp4', 'audio/x-m4a', 'application/mp4', 'application/octet-stream'];
        if ($finfoMime !== null && !in_array($finfoMime, $allowedMimes, true)) {
            throw new PilotAudioError(422, 'invalid_audio');
        }
    }

    $handle = fopen($path, 'rb');
    if ($handle === false) throw new PilotAudioError(422, 'invalid_audio');
    try {
        $hasFtyp = false;
        $majorBrand = '';
        $moov = null;
        $scanLimit = min($bytes, 256 * 1024 * 1024);
        $offset = 0;
        while ($offset + 8 <= $scanLimit) {
            if (fseek($handle, $offset) !== 0) break;
            $box = pilotAudioBox($handle, $bytes);
            if ($box === null) break;
            if ($box['type'] === 'ftyp') {
                if ($box['size'] < 12 || $box['size'] > 4096) throw new PilotAudioError(422, 'invalid_audio');
                $payload = fread($handle, min(16, $box['size'] - $box['headerSize']));
                $majorBrand = substr((string) $payload, 0, 4);
                $hasFtyp = true;
            } elseif ($box['type'] === 'moov') {
                if ($box['size'] > 16777216) throw new PilotAudioError(422, 'invalid_audio');
                $moov = fread($handle, $box['size'] - $box['headerSize']);
                if (!is_string($moov) || strlen($moov) !== $box['size'] - $box['headerSize']) throw new PilotAudioError(422, 'invalid_audio');
            }
            $offset += $box['size'];
        }
    } finally {
        fclose($handle);
    }
    $allowedBrands = ['M4A ', 'M4B ', 'mp42', 'mp41', 'isom', 'iso2', 'iso5', 'iso6', '3gp4', '3gp5', 'dash'];
    if (!$hasFtyp || !in_array($majorBrand, $allowedBrands, true)) throw new PilotAudioError(422, 'invalid_audio');
    if ($moov === null) throw new PilotAudioError(422, 'invalid_audio');

    $boxes = pilotAudioFlattenBoxes(pilotAudioFindBoxes($moov, 0, strlen($moov)));
    $durationMs = null;
    $hasAudioHandler = false;
    foreach ($boxes as $box) {
        $payload = substr($moov, $box['start'], $box['end'] - $box['start']);
        if ($box['type'] === 'mvhd' && strlen($payload) >= 20) {
            $version = ord($payload[0]);
            if ($version === 0 && strlen($payload) >= 20) {
                $timescale = unpack('N', substr($payload, 12, 4))[1];
                $duration = unpack('N', substr($payload, 16, 4))[1];
            } elseif ($version === 1 && strlen($payload) >= 32) {
                $timescale = unpack('N', substr($payload, 20, 4))[1];
                $hi = unpack('N', substr($payload, 24, 4))[1];
                $lo = unpack('N', substr($payload, 28, 4))[1];
                if ($hi !== 0) throw new PilotAudioError(422, 'invalid_audio');
                $duration = $lo;
            } else {
                throw new PilotAudioError(422, 'invalid_audio');
            }
            if ($timescale <= 0 || $duration <= 0) throw new PilotAudioError(422, 'duration_invalid');
            $durationMs = (int) round($duration * 1000 / $timescale);
        }
        if ($box['type'] === 'hdlr' && strlen($payload) >= 12 && substr($payload, 8, 4) === 'soun') {
            $hasAudioHandler = true;
        }
    }
    if ($durationMs === null || !$hasAudioHandler) throw new PilotAudioError(422, 'invalid_audio');
    if ($durationMs > $settings['audio_max_duration_seconds'] * 1000) throw new PilotAudioError(422, 'duration_too_long');
    if ($durationMs < 100) throw new PilotAudioError(422, 'duration_invalid');
    $sha = hash_file('sha256', $path);
    if (!is_string($sha) || $sha === '') throw new PilotAudioError(503, 'storage_error');
    return [
        'format' => 'm4a',
        'mime' => 'audio/mp4',
        'bytes' => (int) $bytes,
        'durationMs' => $durationMs,
        'sha256' => $sha,
    ];
}

function pilotAudioPublicMeta(array $row): array
{
    return [
        'id' => (string) $row['attachment_id'],
        'mime' => (string) $row['mime'],
        'format' => (string) $row['format'],
        'bytes' => (int) $row['bytes'],
        'durationMs' => (int) $row['duration_ms'],
        'createdAt' => (int) $row['created_at'],
    ];
}

/** Audio attachments of one exact lesson text, keyed by review_id. */
function pilotAudioNotesForLesson(PDO $db, string $lessonId, int $version, string $hash): array
{
    pilotAudioMigrate($db);
    $query = $db->prepare('SELECT * FROM pilot_audio_notes WHERE lesson_id = ? AND lesson_version = ? AND content_hash = ? AND upload_status = \'ready\'');
    $query->execute([$lessonId, $version, $hash]);
    $out = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['review_id']] = $row;
    return $out;
}

function pilotAudioRowById(PDO $db, string $attachmentId): ?array
{
    pilotAudioMigrate($db);
    if (preg_match(PILOT_AUDIO_ID_PATTERN, $attachmentId) !== 1) return null;
    $query = $db->prepare('SELECT * FROM pilot_audio_notes WHERE attachment_id = ?');
    $query->execute([$attachmentId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function pilotAudioStoredFile(array $row): ?string
{
    if ((string) $row['upload_status'] !== 'ready') return null;
    $path = pilotAudioStoragePath((string) $row['storage_name']);
    if (!is_file($path) || is_link($path)) return null;
    $bytes = filesize($path);
    if ($bytes === false || (int) $bytes !== (int) $row['bytes']) return null;
    return $path;
}

/** The authenticated reviewer's own ready attachment, respecting key, limits and lesson assignment. */
function pilotAudioReviewerAccess(PDO $db, string $attachmentId, array $person): ?array
{
    $row = pilotAudioRowById($db, $attachmentId);
    if ($row === null || (int) $row['reviewer_key_id'] !== (int) $person['id'] || (string) $row['upload_status'] !== 'ready') return null;
    $assigned = false;
    foreach (pilotAssignedLessons(lessonList($db), $person) as $lesson) {
        if ($lesson['lessonId'] === $row['lesson_id']) { $assigned = true; break; }
    }
    if (!$assigned) return null;
    $path = pilotAudioStoredFile($row);
    return $path === null ? null : ['row' => $row, 'path' => $path];
}

/** Owner access: any ready attachment, no key required. */
function pilotAudioOwnerAccess(PDO $db, string $attachmentId): ?array
{
    $row = pilotAudioRowById($db, $attachmentId);
    if ($row === null || (string) $row['upload_status'] !== 'ready') return null;
    $path = pilotAudioStoredFile($row);
    return $path === null ? null : ['row' => $row, 'path' => $path];
}

/** Parse one HTTP Range header against the file size. */
function pilotAudioRange(string $range, int $size): ?array
{
    if ($range === '') return [0, $size - 1];
    if (preg_match('/\Abytes=(\d{0,12})-(\d{0,12})\z/D', trim($range), $m) !== 1) return null;
    if ($m[1] === '' && $m[2] === '') return null;
    if ($m[1] === '') {
        $len = (int) $m[2];
        if ($len <= 0) return null;
        $start = max(0, $size - $len);
        $end = $size - 1;
    } else {
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2]);
    }
    return $start >= 0 && $start < $size && $start <= $end ? [$start, $end] : null;
}

/** Stream an authenticated file with Range support. Never exposes filesystem paths. */
function pilotAudioStream(array $access, bool $download): never
{
    $row = $access['row'];
    $path = $access['path'];
    $size = (int) $row['bytes'];
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    $bounds = pilotAudioRange($range, $size);
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: audio/mp4');
    if ($download) {
        header('Content-Disposition: attachment; filename="voice-note-' . (string) $row['attachment_id'] . '.m4a"');
    } else {
        header('Content-Disposition: inline; filename="voice-note.m4a"');
    }
    if ($bounds === null) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    [$start, $end] = $bounds;
    $remaining = $end - $start + 1;
    header('Content-Length: ' . $remaining);
    if ($range !== '') {
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    } else {
        http_response_code(200);
    }
    if ($method === 'HEAD') exit;
    $file = fopen($path, 'rb');
    if ($file === false) { http_response_code(404); exit; }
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

/** Copy/move an uploaded temp file into our private staged temp path. */
function pilotAudioStageTemp(string $uploadedPath, string $stagedPath): void
{
    if (is_uploaded_file($uploadedPath)) {
        if (!move_uploaded_file($uploadedPath, $stagedPath)) throw new PilotAudioError(500, 'storage_error');
    } else {
        if (!copy($uploadedPath, $stagedPath)) throw new PilotAudioError(500, 'storage_error');
    }
    @chmod($stagedPath, 0600);
}

/**
 * Core submit: creates one append-only note review plus one audio attachment.
 * $input holds lessonId, version (int), hash, idempotencyKey, notes.
 */
function pilotAudioStore(PDO $db, array $person, array $input, string $uploadedPath, int $declaredBytes = 0, int $uploadError = UPLOAD_ERR_OK): array
{
    pilotAudioMigrate($db);
    $settings = pilotAudioSettings($db);
    $id = $input['lessonId'] ?? null;
    $version = $input['version'] ?? null;
    $hash = $input['hash'] ?? null;
    $idempotency = $input['idempotencyKey'] ?? null;
    $notes = isset($input['notes']) && is_string($input['notes']) ? trim($input['notes']) : '';
    if (!is_string($id) || !lessonIsId($id) || !is_int($version) || !is_string($hash) || !is_string($idempotency) || preg_match(PILOT_AUDIO_IDEMPOTENCY_PATTERN, $idempotency) !== 1) {
        throw new InvalidArgumentException('Malformed voice note request');
    }
    if (mb_strlen($notes) > PILOT_MAX_NOTE) throw new InvalidArgumentException('Note too long');
    if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) throw new PilotAudioError(413, 'too_large');
    if ($uploadError === UPLOAD_ERR_PARTIAL) throw new PilotAudioError(400, 'interrupted');
    if ($uploadError !== UPLOAD_ERR_OK) throw new PilotAudioError(400, 'upload_failed');
    if (!is_file($uploadedPath) || is_link($uploadedPath)) throw new PilotAudioError(400, 'missing_audio');
    $declaredSize = filesize($uploadedPath);
    if ($declaredSize === false || $declaredSize <= 0) throw new PilotAudioError(400, 'missing_audio');
    if ($declaredSize > $settings['audio_max_bytes'] || ($declaredBytes > 0 && $declaredBytes > $settings['audio_max_bytes'])) throw new PilotAudioError(413, 'too_large');

    // Fast replay path for retries.
    $existingQuery = $db->prepare('SELECT * FROM pilot_audio_notes WHERE reviewer_key_id = ? AND idempotency_key = ?');
    $existingQuery->execute([(int) $person['id'], $idempotency]);
    $existing = $existingQuery->fetch(PDO::FETCH_ASSOC);
    if ($existing !== false) return pilotAudioReplay($db, $person, $existing, $id, $version, $hash, $notes);

    $all = lessonList($db);
    $assigned = null;
    foreach (pilotAssignedLessons($all, $person) as $lesson) if ($lesson['lessonId'] === $id) $assigned = $lesson;
    if ($assigned === null) {
        foreach ($all as $lesson) if ($lesson['lessonId'] === $id) throw new InvalidArgumentException('Lesson is not assigned to this key');
        throw new InvalidArgumentException('No such lesson');
    }
    $lessonRow = lessonVersion($db, $id, $assigned['latestVersion']);
    if ($lessonRow === null || $assigned['latestVersion'] !== $version || !hash_equals((string) $lessonRow['contentHash'], $hash)) {
        throw new LogicException('stale');
    }

    // Storage quota check uses metadata only (SUM(bytes)); no file reading.
    $used = (int) $db->query("SELECT COALESCE(SUM(bytes),0) FROM pilot_audio_notes WHERE upload_status = 'ready'")->fetchColumn();
    if ($used + $declaredSize > $settings['audio_quota_bytes']) throw new PilotAudioError(507, 'quota_exceeded');

    pilotAudioCleanupTemporary();
    $stageToken = bin2hex(random_bytes(16));
    $staged = pilotAudioTempPath($stageToken);
    pilotAudioStageTemp($uploadedPath, $staged);
    $attachmentId = 'pa_' . bin2hex(random_bytes(16));
    $storageName = $attachmentId . '.m4a';
    $finalPath = pilotAudioStoragePath($storageName);
    try {
        $facts = pilotAudioInspectM4a($staged, $settings);
    } catch (Throwable $error) {
        @unlink($staged);
        throw $error;
    }

    $db->exec('BEGIN IMMEDIATE');
    try {
        // A concurrent retry may have inserted while we staged the file.
        $existingQuery->execute([(int) $person['id'], $idempotency]);
        $again = $existingQuery->fetch(PDO::FETCH_ASSOC);
        if ($again !== false) {
            $db->exec('ROLLBACK');
            @unlink($staged);
            return pilotAudioReplay($db, $person, $again, $id, $version, $hash, $notes);
        }
        $review = lessonRecordReview($db, $id, $version, PILOT_STAGE, 'human', (string) $person['name'], 'note', $notes === '' ? null : $notes);
        if (!isset($review['id'])) throw new RuntimeException('Review id missing');
        $now = time();
        $insert = $db->prepare('INSERT INTO pilot_audio_notes(attachment_id, review_id, lesson_id, lesson_version, content_hash, reviewer_key_id, reviewer_name, format, mime, bytes, duration_ms, sha256, storage_name, upload_status, idempotency_key, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insert->execute([$attachmentId, (int) $review['id'], $id, $version, $hash, (int) $person['id'], (string) $person['name'],
            $facts['format'], $facts['mime'], $facts['bytes'], $facts['durationMs'], $facts['sha256'], $storageName,
            'ready', $idempotency, $now]);
        if (!@rename($staged, $finalPath)) throw new PilotAudioError(500, 'storage_error');
        @chmod($finalPath, 0600);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        try { $db->exec('ROLLBACK'); } catch (Throwable) {}
        @unlink($staged);
        @unlink($finalPath);
        if ($error instanceof PilotAudioError || $error instanceof InvalidArgumentException || $error instanceof LogicException) throw $error;
        error_log('Madar pilot audio store: ' . $error->getMessage());
        throw new PilotAudioError(503, 'storage_error');
    }
    $row = pilotAudioRowById($db, $attachmentId);
    $lesson = pilotAudioLessonPayload($db, $person, $id);
    return ['lesson' => $lesson, 'audio' => pilotAudioPublicMeta($row), 'replayed' => false];
}

function pilotAudioReplay(PDO $db, array $person, array $row, string $lessonId, int $version, string $hash, string $notes): array
{
    $reviewQuery = $db->prepare('SELECT notes FROM lesson_reviews WHERE id = ?');
    $reviewQuery->execute([(int) $row['review_id']]);
    $storedNotes = $reviewQuery->fetchColumn();
    $storedNotes = is_string($storedNotes) ? trim($storedNotes) : '';
    if ((string) $row['lesson_id'] !== $lessonId || (int) $row['lesson_version'] !== $version
        || !hash_equals((string) $row['content_hash'], $hash) || $storedNotes !== $notes) {
        throw new PilotAudioError(409, 'idempotency_conflict');
    }
    if ((string) $row['upload_status'] !== 'ready') throw new PilotAudioError(410, 'attachment_removed');
    $lesson = pilotAudioLessonPayload($db, $person, $lessonId);
    if ($lesson === null) throw new PilotAudioError(409, 'lesson_changed');
    return ['lesson' => $lesson, 'audio' => pilotAudioPublicMeta($row), 'replayed' => true];
}

/** One lesson payload as the reviewer sees it now; null when no longer assigned. */
function pilotAudioLessonPayload(PDO $db, array $person, string $lessonId): ?array
{
    foreach (pilotAssignedLessons(lessonList($db), $person) as $lesson) {
        if ($lesson['lessonId'] === $lessonId) return pilotLessonPayload($db, $lesson, $person);
    }
    return null;
}

/** Per-review metadata for the owner history view, keyed by review id. */
function pilotAudioNotesForOwner(PDO $db): array
{
    pilotAudioMigrate($db);
    $out = [];
    foreach ($db->query('SELECT * FROM pilot_audio_notes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int) $row['review_id']] = $row;
    }
    return $out;
}

/** Efficient aggregate statistics: SQL only, never reads audio files. */
function pilotAudioStats(PDO $db): array
{
    pilotAudioMigrate($db);
    $settings = pilotAudioSettings($db);
    $written = (int) $db->query("SELECT COUNT(*) FROM lesson_reviews WHERE decision = 'note' AND notes IS NOT NULL AND trim(notes) <> ''")->fetchColumn();
    $voice = (int) $db->query('SELECT COUNT(*) FROM pilot_audio_notes')->fetchColumn();
    $deleted = (int) $db->query("SELECT COUNT(*) FROM pilot_audio_notes WHERE upload_status = 'deleted'")->fetchColumn();
    $duration = (int) $db->query('SELECT COALESCE(SUM(duration_ms),0) FROM pilot_audio_notes')->fetchColumn();
    $bytes = (int) $db->query("SELECT COALESCE(SUM(bytes),0) FROM pilot_audio_notes WHERE upload_status = 'ready'")->fetchColumn();
    $combined = (int) $db->query("SELECT COUNT(*) FROM lesson_reviews r JOIN pilot_audio_notes a ON a.review_id = r.id WHERE r.decision = 'note' AND r.notes IS NOT NULL AND trim(r.notes) <> ''")->fetchColumn();
    $quota = $settings['audio_quota_bytes'];
    return [
        'written_notes' => $written,
        'voice_notes' => $voice,
        'deleted_audio' => $deleted,
        'combined_reviews' => $combined,
        'total_duration_ms' => $duration,
        'total_bytes' => $bytes,
        'quota_bytes' => $quota,
        'quota_percent' => $quota > 0 ? round($bytes / $quota * 100, 1) : 0.0,
        'max_duration_seconds' => $settings['audio_max_duration_seconds'],
        'max_bytes' => $settings['audio_max_bytes'],
    ];
}

/**
 * Filtered review history for the owner dashboard (newest first). Filters:
 * review_type all|written|voice|combined, reviewer, lesson, date_from, date_to, version.
 */
function pilotReviewHistory(PDO $db, array $filters = [], int $limit = 200): array
{
    pilotAudioMigrate($db);
    $where = [];
    $args = [];
    $type = (string) ($filters['review_type'] ?? 'all');
    $hasWritten = "(r.notes IS NOT NULL AND trim(r.notes) <> '')";
    if ($type === 'written') $where[] = 'a.id IS NULL AND ' . $hasWritten;
    elseif ($type === 'voice') $where[] = "a.id IS NOT NULL AND (r.notes IS NULL OR trim(r.notes) = '')";
    elseif ($type === 'combined') $where[] = 'a.id IS NOT NULL AND ' . $hasWritten;
    if (is_string($filters['reviewer'] ?? null) && $filters['reviewer'] !== '') {
        $where[] = 'r.reviewer = ?';
        $args[] = $filters['reviewer'];
    }
    if (is_string($filters['lesson'] ?? null) && $filters['lesson'] !== '') {
        $where[] = 'r.lesson_id = ?';
        $args[] = $filters['lesson'];
    }
    if (is_int($filters['version'] ?? null)) {
        $where[] = 'r.version = ?';
        $args[] = $filters['version'];
    }
    foreach (['date_from' => '>=', 'date_to' => '<'] as $key => $op) {
        $raw = is_string($filters[$key] ?? null) ? $filters[$key] : '';
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $raw) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
            if ($date !== false) {
                $ts = $date->getTimestamp();
                if ($key === 'date_to') $ts += 86400;
                $where[] = "r.at $op ?";
                $args[] = $ts;
            }
        }
    }
    $sql = 'SELECT r.*, a.attachment_id, a.format, a.mime, a.bytes, a.duration_ms, a.upload_status, a.sha256, a.deleted_at, a.deleted_by,
            a.reviewer_name AS audio_reviewer, a.created_at AS audio_created_at
            FROM lesson_reviews r LEFT JOIN pilot_audio_notes a ON a.review_id = r.id'
        . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
        . ' ORDER BY r.at DESC, r.id DESC LIMIT ' . max(1, min(1000, $limit));
    $query = $db->prepare($sql);
    $query->execute($args);
    $titles = [];
    foreach (lessonList($db) as $lesson) $titles[$lesson['lessonId']] = $lesson['title'];
    $out = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $hasAudio = is_string($row['attachment_id'] ?? null);
        $note = is_string($row['notes']) ? trim($row['notes']) : '';
        $reviewType = $hasAudio ? ($note === '' ? 'voice' : 'combined') : 'written';
        $audio = null;
        if ($hasAudio) {
            $deleted = (string) $row['upload_status'] === 'deleted';
            $audio = [
                'id' => (string) $row['attachment_id'],
                'status' => (string) $row['upload_status'],
                'format' => (string) $row['format'],
                'mime' => (string) $row['mime'],
                'bytes' => (int) $row['bytes'],
                'durationMs' => (int) $row['duration_ms'],
                'createdAt' => (int) $row['audio_created_at'],
                'deletedAt' => $row['deleted_at'] === null ? null : (int) $row['deleted_at'],
                'deletedBy' => $row['deleted_by'] === null ? null : (string) $row['deleted_by'],
            ];
        }
        $out[] = [
            'id' => (int) $row['id'],
            'lessonId' => (string) $row['lesson_id'],
            'lessonVersion' => (int) $row['version'],
            'contentHash' => (string) $row['content_hash'],
            'stage' => (string) $row['stage'],
            'decision' => (string) $row['decision'],
            'reviewer' => (string) $row['reviewer'],
            'at' => (int) $row['at'],
            'notes' => $note === '' ? null : $note,
            'type' => $reviewType,
            'title' => $titles[$row['lesson_id']] ?? ['ar' => null, 'en' => null],
            'audio' => $audio,
        ];
    }
    return $out;
}

function pilotReviewFilterOptions(PDO $db): array
{
    pilotAudioMigrate($db);
    $reviewers = $db->query('SELECT DISTINCT reviewer FROM lesson_reviews ORDER BY reviewer')->fetchAll(PDO::FETCH_COLUMN);
    $lessons = [];
    foreach (lessonList($db) as $lesson) {
        $lessons[] = ['id' => $lesson['lessonId'], 'title' => $lesson['title']];
    }
    $versions = $db->query('SELECT DISTINCT version FROM lesson_reviews ORDER BY version DESC')->fetchAll(PDO::FETCH_COLUMN);
    return ['reviewers' => array_map('strval', $reviewers), 'lessons' => $lessons, 'versions' => array_map('intval', $versions)];
}

/** Owner removal: keeps the review and metadata row for audit, removes the file. */
function pilotAudioOwnerDelete(PDO $db, string $attachmentId, string $actor): array
{
    $row = pilotAudioRowById($db, $attachmentId);
    if ($row === null) throw new InvalidArgumentException('Unknown audio note.');
    if ((string) $row['upload_status'] === 'deleted') return ['id' => $attachmentId, 'status' => 'deleted', 'already' => true];
    $db->prepare("UPDATE pilot_audio_notes SET upload_status = 'deleted', deleted_at = ?, deleted_by = ? WHERE attachment_id = ?")
        ->execute([time(), $actor, $attachmentId]);
    try {
        $path = pilotAudioStoragePath((string) $row['storage_name']);
        if (is_file($path) && !is_link($path)) @unlink($path);
    } catch (Throwable $error) {
        error_log('Madar pilot audio delete: ' . $error->getMessage());
    }
    return ['id' => $attachmentId, 'status' => 'deleted', 'already' => false];
}

function pilotAudioJsonError(Throwable $error): never
{
    if ($error instanceof PilotAudioError) pilotJson($error->status, ['error' => $error->errorCode]);
    if ($error instanceof LogicException) pilotJson(409, ['error' => 'lesson_changed']);
    if ($error instanceof InvalidArgumentException) pilotJson(422, ['error' => $error->getMessage()]);
    error_log('Madar pilot audio: ' . $error->getMessage());
    pilotJson(503, ['error' => 'unavailable']);
}

/** POST multipart: audio, lessonId, version, hash, idempotencyKey, notes?. */
function servePilotAudioUpload(PDO $db): never
{
    $person = pilotAuthenticate($db, (string) ($_SERVER['HTTP_X_PILOT_KEY'] ?? ''));
    if ($person === null) pilotJson(401, ['error' => 'unauthorized']);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') pilotJson(405, ['error' => 'method'], ['Allow: POST']);
    try {
        $settings = pilotAudioSettings($db);
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > $settings['audio_max_bytes'] + 1048576) throw new PilotAudioError(413, 'too_large');
        $file = $_FILES['audio'] ?? null;
        if (!is_array($file)) throw new PilotAudioError(400, 'missing_audio');
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError === UPLOAD_ERR_NO_FILE) throw new PilotAudioError(400, 'missing_audio');
        $tmp = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        $rawVersion = $_POST['version'] ?? null;
        $version = is_string($rawVersion) && preg_match('/^\d{1,9}$/D', $rawVersion) === 1 ? (int) $rawVersion : null;
        $result = pilotAudioStore($db, $person, [
            'lessonId' => is_string($_POST['lessonId'] ?? null) ? $_POST['lessonId'] : null,
            'version' => $version,
            'hash' => is_string($_POST['hash'] ?? null) ? $_POST['hash'] : null,
            'idempotencyKey' => is_string($_POST['idempotencyKey'] ?? null) ? $_POST['idempotencyKey'] : null,
            'notes' => is_string($_POST['notes'] ?? null) ? $_POST['notes'] : '',
        ], $tmp, (int) ($file['size'] ?? 0), $uploadError);
        pilotJson(200, $result);
    } catch (Throwable $error) {
        pilotAudioJsonError($error);
    }
}

/** Reviewer playback: GET/HEAD ?feed=pilot-audio-play&id=... with X-Pilot-Key. */
function servePilotReviewerAudio(PDO $db, array $query): never
{
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET', 'HEAD'], true)) { header('Allow: GET, HEAD'); http_response_code(405); exit; }
    $person = pilotAuthenticate($db, (string) ($_SERVER['HTTP_X_PILOT_KEY'] ?? ''));
    if ($person === null) pilotJson(401, ['error' => 'unauthorized']);
    $id = is_string($query['id'] ?? null) ? $query['id'] : '';
    $access = pilotAudioReviewerAccess($db, $id, $person);
    if ($access === null) { http_response_code(404); exit; }
    pilotAudioStream($access, false);
}

/** Owner playback/download via authenticated admin session. */
function servePilotOwnerAudio(PDO $db, ?array $user, array $query): never
{
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET', 'HEAD'], true)) { header('Allow: GET, HEAD'); http_response_code(405); exit; }
    if ($user === null || ($user['role'] ?? null) !== 'owner') { http_response_code(403); exit; }
    $id = is_string($query['id'] ?? null) ? $query['id'] : '';
    $access = pilotAudioOwnerAccess($db, $id);
    if ($access === null) { http_response_code(404); exit; }
    $download = (string) ($query['download'] ?? '') === '1';
    pilotAudioStream($access, $download);
}
