<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-drive.php';

/*
 * Every media file of a lesson, side by side (audio, video and its illustrated versions, subtitles, images).
 *
 *  - The Drive inventory says which files exist; academyMediaParseName reads language, type, variant and version
 *    from the original name, which is kept as it is ("FND-AQD-01_AR_illustrated_v2.mp4"). Internally each file has a
 *    canonical media id: FND-AQD-01.AR.video.illustrated.v2.
 *  - Downloads are resumable: bytes arrive in ranges into a private ".part" file, so a long video continues where a
 *    broken call stopped. A finished file is checked by size (against Drive), content type and SHA-256; audio and
 *    video durations are read from the file itself (MP3 frames / MP4 header).
 *  - Nothing is chosen silently. A (lesson, language, type) with exactly one ready file uses it; with several, the slot
 *    says "choice required" until a person, or an MCP client inside an owner's grant, selects one. The choice is logged.
 *  - The active file fills the lesson's served slot (FND-AQD-01-AR.mp3 / .mp4 / .vtt). Slots are served only after the
 *    lesson is published by a person; nothing here approves or publishes.
 */

const ACADEMY_MEDIA_RANGE_BYTES = 16 * 1024 * 1024;
const ACADEMY_MEDIA_CALL_SECONDS = 20.0;
const ACADEMY_MEDIA_SUBTITLE_MAX_BYTES = 2 * 1024 * 1024;
const ACADEMY_MEDIA_IMAGE_MAX_BYTES = 30 * 1024 * 1024;
const ACADEMY_MEDIA_VARIANT_PARTS = ['media', 'subtitle', 'image', 'pdf'];

/** The producer explicitly marked this version as unsuitable. Keep it in the inventory, never download or select it. */
function academyMediaVariantExcluded(array $v): bool
{
    $variant = strtolower((string) ($v['variant'] ?? ''));
    $name = (string) ($v['original_name'] ?? $v['name'] ?? '');
    return preg_match('/(?:^|-)don-?t-use(?:-|$)/', $variant) === 1
        || preg_match("/\\bdon['’]?t[ _-]+use\\b/iu", $name) === 1;
}

function academyMediaVariantId(string $lesson, string $lang, string $type, string $variant, int $version): string
{
    $variant = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($variant)), '-') ?: 'plain';
    return "{$lesson}." . ($lang === '' ? 'XX' : strtoupper($lang)) . ".{$type}.{$variant}.v{$version}";
}

function academyMediaVariantDirectory(): string
{
    $dir = academyMediaDirectory() . '/variants';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('Academy media storage unavailable');
    return $dir;
}

function academyMediaVariant(PDO $db, string $mediaId): ?array
{
    $row = $db->prepare('SELECT * FROM academy_media_variants WHERE media_id = ?');
    $row->execute([$mediaId]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: null;
}

function academyMediaVariantLog(PDO $db, string $mediaId, string $event, string $actor, string $detail = ''): void
{
    $db->prepare('INSERT INTO academy_media_variant_log(media_id, event, actor, detail, at) VALUES (?,?,?,?,?)')
        ->execute([$mediaId, $event, $actor, mb_substr($detail, 0, 500), time()]);
}

/** The served slot an active variant fills, or null when that format is not served (images, PDFs, m4a ...). */
function academyMediaSlotForVariant(array $v): ?array
{
    $lang = strtoupper((string) $v['lang']);
    if (!in_array($lang, ['AR', 'EN'], true)) return null;
    $ext = match (true) {
        $v['type'] === 'audio' && $v['ext'] === 'mp3' => 'mp3',
        $v['type'] === 'video' && $v['ext'] === 'mp4' => 'mp4',
        $v['type'] === 'subtitle' => 'vtt',
        default => null,
    };
    if ($ext === null) return null;
    return ['id' => "{$v['lesson_id']}-{$lang}.{$ext}", 'lessonId' => $v['lesson_id'], 'language' => strtolower($lang), 'type' => $v['type'], 'extension' => $ext];
}

/**
 * Reads the inventory into academy_media_variants: one row per media id. Two Drive files that claim one media id are
 * a conflict (both reported, neither used). Files without a lesson, or audio/video/subtitles without a language, are
 * "unmatched" with the reason. Rows keep their download state when their Drive file has not changed.
 *
 * @return array{variants: int, discovered: int, conflicts: list<array<string, mixed>>, unmatched: list<array<string, mixed>>}
 */
function academyMediaVariantsSync(PDO $db, array $opts = []): array
{
    academyMigrate($db);
    [$where, $args] = academyMediaScopeSql($opts, 'lesson_id');
    $parts = "'" . implode("','", ACADEMY_MEDIA_VARIANT_PARTS) . "'";
    $stmt = $db->prepare("SELECT file_id, name, path, mime, size, modified_time, lesson_id, part, media_lang, media_type, media_variant, media_version
        FROM academy_drive_files WHERE removed = 0 AND part IN ({$parts})" . ($where === '' ? '' : " AND ({$where} OR lesson_id IS NULL)") . ' ORDER BY path, file_id');
    $stmt->execute($args);
    $claims = [];
    $out = ['variants' => 0, 'discovered' => 0, 'conflicts' => [], 'unmatched' => []];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $parsed = academyMediaParseName((string) $f['name'], dirname((string) $f['path']));
        $lesson = $f['lesson_id'];
        if ($parsed === null || $lesson === null) {
            if ($where !== '' && $lesson === null && !academyMediaPathInScope((string) $f['path'], $opts)) continue;
            $out['unmatched'][] = ['fileId' => $f['file_id'], 'name' => $f['name'], 'path' => $f['path'],
                'reason' => $lesson === null ? 'no lesson id in the name or its folders' : 'unknown media type', 'action' => 'put the lesson id in the name or the folder'];
            continue;
        }
        if (in_array($parsed['type'], ['audio', 'video', 'subtitle'], true) && $parsed['lang'] === null) {
            $out['unmatched'][] = ['fileId' => $f['file_id'], 'name' => $f['name'], 'path' => $f['path'], 'lesson' => $lesson,
                'reason' => 'language not found', 'action' => 'add _AR or _EN to the name, or keep it in a "Voiceover AR/EN" folder'];
            continue;
        }
        $id = academyMediaVariantId((string) $lesson, (string) ($parsed['lang'] ?? ''), $parsed['type'], $parsed['variant'], $parsed['version']);
        $claims[$id][] = $f + ['parsed' => $parsed];
    }
    $now = time();
    academyTx($db, function () use ($db, $claims, &$out, $now): void {
        foreach ($claims as $id => $files) {
            $out['variants']++;
            if (count($files) > 1) {
                $out['conflicts'][] = ['mediaId' => $id, 'files' => array_map(static fn (array $f): array => ['fileId' => $f['file_id'], 'name' => $f['name'], 'path' => $f['path']], $files),
                    'reason' => 'more than one Drive file has this lesson, language, type, variant and version', 'action' => 'remove or rename the extra copy in Drive'];
                $db->prepare("UPDATE academy_media_variants SET status = 'conflict', error = ?, updated_at = ? WHERE media_id = ? AND status <> 'ready'")
                    ->execute(['two Drive files claim this media id', $now, $id]);
                continue;
            }
            $f = $files[0];
            $p = $f['parsed'];
            $old = academyMediaVariant($db, $id);
            if ($old === null) {
                $db->prepare('INSERT INTO academy_media_variants(media_id, lesson_id, lang, type, variant, version, ext, original_name, drive_file_id, path, drive_modified, bytes, status, created_at, updated_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id, $f['lesson_id'], (string) ($p['lang'] ?? ''), $p['type'], $p['variant'], $p['version'], $p['ext'],
                    $f['name'], $f['file_id'], '', (string) $f['modified_time'], (int) $f['size'], 'discovered', $now, $now]);
                $out['discovered']++;
                continue;
            }
            // Same id from another Drive file, or the file changed in Drive since it was read: fetch it again.
            // A file that failed its checks is retried only once Drive has a new version (or on an explicit retry).
            $stale = $old['drive_file_id'] !== $f['file_id'] || $old['drive_modified'] !== (string) $f['modified_time'];
            $status = match (true) {
                $old['status'] === 'conflict' => 'discovered',
                $stale && $old['status'] === 'ready' => 'changed',
                $stale && $old['status'] === 'rejected' => 'discovered',
                default => $old['status'],
            };
            $db->prepare('UPDATE academy_media_variants SET original_name=?, drive_file_id=?, drive_modified=?, bytes=CASE WHEN status = \'ready\' AND ? = \'ready\' THEN bytes ELSE ? END, status=?, updated_at=? WHERE media_id=?')
                ->execute([$f['name'], $f['file_id'], (string) $f['modified_time'], $status, (int) $f['size'], $status, $now, $id]);
        }
    });
    return $out;
}

function academyMediaDriveModified(PDO $db, string $fileId): string
{
    $s = $db->prepare('SELECT modified_time FROM academy_drive_files WHERE file_id = ?');
    $s->execute([$fileId]);
    return (string) $s->fetchColumn();
}

function academyMediaDriveImported(PDO $db, string $fileId): string
{
    $s = $db->prepare('SELECT imported_modified FROM academy_drive_files WHERE file_id = ?');
    $s->execute([$fileId]);
    return (string) $s->fetchColumn();
}

/** @return array{0: string, 1: list<string>} a SQL filter for lessons/prefix/level and its arguments */
function academyMediaScopeSql(array $opts, string $column): array
{
    $where = [];
    $args = [];
    if (!empty($opts['lessons'])) {
        $lessons = array_values(array_filter((array) $opts['lessons'], static fn ($l): bool => is_string($l) && academyIdValid('lesson', $l)));
        if ($lessons === []) throw new InvalidArgumentException('no valid lesson ids');
        $where[] = "{$column} IN (" . implode(',', array_fill(0, count($lessons), '?')) . ')';
        array_push($args, ...$lessons);
    }
    if (!empty($opts['prefix'])) {
        $prefix = preg_replace('/[^A-Z0-9-]/', '', strtoupper((string) $opts['prefix']));
        if ($prefix === '') throw new InvalidArgumentException('invalid prefix');
        $where[] = "{$column} LIKE ?";
        $args[] = $prefix . '%';
    }
    return [implode(' AND ', $where), $args];
}

function academyMediaPathInScope(string $path, array $opts): bool
{
    foreach ((array) ($opts['lessons'] ?? []) as $l) if (is_string($l) && str_contains(strtoupper($path), strtoupper($l))) return true;
    $prefix = strtoupper((string) ($opts['prefix'] ?? ''));
    return $prefix !== '' && str_contains(strtoupper($path), $prefix);
}

/** Content types accepted per media type (by the file's bytes, not its name). */
function academyMediaVariantMimeOk(string $mime, string $type, string $ext): bool
{
    return match ($type) {
        'audio' => in_array($mime, ['audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/wav', 'audio/x-wav', 'audio/ogg'], true) || ($ext === 'mp3' && $mime === 'application/octet-stream'),
        'video' => in_array($mime, ['video/mp4', 'application/mp4', 'video/quicktime', 'video/webm', 'video/x-m4v'], true),
        'subtitle' => str_starts_with($mime, 'text/') || $mime === 'application/octet-stream' || $mime === 'application/x-subrip',
        'image' => in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/svg+xml'], true),
        'pdf' => $mime === 'application/pdf',
        default => false,
    };
}

function academyMediaVariantMaxBytes(string $type): int
{
    return match ($type) { 'subtitle' => ACADEMY_MEDIA_SUBTITLE_MAX_BYTES, 'image', 'pdf' => ACADEMY_MEDIA_IMAGE_MAX_BYTES, default => ACADEMY_MEDIA_MAX_BYTES };
}

/** Where a partial download lives. Built only from hex, so no name from Drive ever reaches a path. */
function academyMediaPartPath(array $v): string
{
    return academyMediaVariantDirectory() . '/.part-' . hash('sha256', $v['media_id'] . '|' . $v['drive_file_id']) ;
}

/**
 * Downloads (or resumes) discovered/changed variants in scope, within a byte and time budget per call.
 * Report counts: imported, unchanged, inProgress, rejected, conflicts, unmatched, remaining; items explain each file.
 *
 * @param array{lessons?: list<string>, prefix?: string, dryRun?: bool, types?: list<string>, maxBytes?: int, maxSeconds?: float} $opts
 */
function academyMediaVariantsImport(PDO $db, AcademyDriveClient $drive, string $actor, array $opts, ?callable $sleep = null): array
{
    $sync = academyMediaVariantsSync($db, $opts);
    $dry = !empty($opts['dryRun']);
    [$where, $args] = academyMediaScopeSql($opts, 'lesson_id');
    $types = array_values(array_intersect((array) ($opts['types'] ?? ['audio', 'video', 'subtitle', 'image', 'pdf']), ['audio', 'video', 'subtitle', 'image', 'pdf']));
    if ($types === []) throw new InvalidArgumentException('no media types selected');
    $sql = "SELECT * FROM academy_media_variants WHERE type IN ('" . implode("','", $types) . "')" . ($where === '' ? '' : " AND {$where}") . ' ORDER BY lesson_id, lang, type, variant, version';
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $report = ['committed' => !$dry, 'imported' => 0, 'unchanged' => 0, 'inProgress' => 0, 'rejected' => 0, 'conflicts' => count($sync['conflicts']),
        'unmatched' => count($sync['unmatched']), 'remaining' => 0, 'activated' => 0, 'choiceRequired' => 0, 'excluded' => 0, 'blocked' => 0, 'capacityError' => null, 'items' => [],
        'conflictList' => $sync['conflicts'], 'unmatchedList' => $sync['unmatched']];
    $byteBudget = max(1024 * 1024, min(256 * 1024 * 1024, (int) ($opts['maxBytes'] ?? 64 * 1024 * 1024)));
    $deadline = microtime(true) + max(1.0, min(60.0, (float) ($opts['maxSeconds'] ?? ACADEMY_MEDIA_CALL_SECONDS)));
    $spent = 0;
    $touched = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $note = static function (string $outcome, string $detail) use (&$report, $v): void {
            if (isset($report[$outcome])) $report[$outcome]++;
            $report['items'][] = ['mediaId' => $v['media_id'], 'fileId' => $v['drive_file_id'], 'file' => $v['original_name'], 'outcome' => $outcome, 'detail' => $detail];
        };
        if (academyMediaVariantExcluded($v)) { $note('excluded', 'producer marked DO NOT USE; existing data preserved'); continue; }
        if ($v['status'] === 'conflict') { $note('conflict', 'two Drive files claim this media id; nothing downloaded'); continue; }
        if ($v['status'] === 'ready') {
            // Recover from a previous call that completed the download but stopped before activation.
            if (in_array($v['type'], ['audio', 'video', 'subtitle'], true)) $touched[$v['lesson_id'] . '|' . $v['lang'] . '|' . $v['type']] = true;
            $note('unchanged', 'already imported and verified');
            continue;
        }
        if ($v['status'] === 'rejected' && empty($opts['retry'])) { $note('rejected', 'failed earlier: ' . $v['error'] . ' (pass retry to try again)'); continue; }
        if ($dry) { $note('imported', 'would be downloaded and verified (' . (int) $v['bytes'] . ' bytes)'); continue; }
        if ($report['capacityError'] !== null) { $report['remaining']++; $note('blocked', $report['capacityError']); continue; }
        if ($spent >= $byteBudget || microtime(true) >= $deadline) { $report['remaining']++; continue; }
        try {
            $result = academyMediaVariantDownload($db, $drive, $v, $byteBudget - $spent, $deadline, $sleep);
            $spent += $result['bytes'];
            if ($result['done']) {
                $touched[$v['lesson_id'] . '|' . $v['lang'] . '|' . $v['type']] = true;
                academyMediaVariantLog($db, $v['media_id'], 'imported', $actor, $result['detail']);
                $note('imported', $result['detail']);
            } else {
                $note('inProgress', $result['detail']);
                $report['remaining']++;
            }
        } catch (AcademyMediaCapacityException $e) {
            // Stop downloads in this batch without poisoning the queue or replacing any existing status.
            $report['capacityError'] = $e->getMessage();
            $report['remaining']++;
            $note('blocked', $e->getMessage());
        } catch (InvalidArgumentException | RuntimeException $e) {
            $db->prepare("UPDATE academy_media_variants SET status = 'rejected', error = ?, updated_at = ? WHERE media_id = ?")->execute([mb_substr($e->getMessage(), 0, 300), time(), $v['media_id']]);
            academyMediaVariantLog($db, $v['media_id'], 'rejected', $actor, $e->getMessage());
            $note('rejected', mb_substr($e->getMessage(), 0, 300));
        }
    }
    if (!$dry) {
        foreach (array_keys($touched) as $slotKey) {
            [$lesson, $lang, $type] = explode('|', $slotKey);
            if (!in_array($type, ['audio', 'video', 'subtitle'], true)) continue; // Images and PDFs have no served active slot.
            $auto = academyMediaAutoActivate($db, $actor, $lesson, $lang, $type);
            if ($auto === 'activated') $report['activated']++;
            if ($auto === 'choice') $report['choiceRequired']++;
        }
    }
    $report['storage'] = academyMediaQuotaStatus($db);
    return $report;
}

/** One resumable step of one variant. @return array{done: bool, bytes: int, detail: string} */
function academyMediaVariantDownload(PDO $db, AcademyDriveClient $drive, array $v, int $budget, float $deadline, ?callable $sleep): array
{
    $expected = (int) $v['bytes'];
    $max = academyMediaVariantMaxBytes((string) $v['type']);
    if ($expected > $max) throw new InvalidArgumentException('larger than allowed for ' . $v['type'] . ' (' . intdiv($max, 1048576) . ' MiB)');
    $part = academyMediaPartPath($v);
    $have = is_file($part) ? (int) filesize($part) : 0;
    if ($have === 0) {
        academyMediaDiskCheck(academyMediaDirectory(), max($expected, 1));
        academyMediaQuotaCheck($db, max($expected, 1));
    }
    $db->prepare("UPDATE academy_media_variants SET status = 'downloading', error = '', updated_at = ? WHERE media_id = ?")->execute([time(), $v['media_id']]);
    $got = 0;
    $eof = false;
    while (microtime(true) < $deadline && $got < $budget) {
        $len = min(ACADEMY_MEDIA_RANGE_BYTES, $budget - $got);
        if ($expected > 0) $len = min($len, $expected - $have);
        if ($len <= 0) break;
        try {
            $n = academyDriveRetry(fn (): int => $drive->downloadRange((string) $v['drive_file_id'], $part, $have, $len), $sleep);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'ignored the byte range')) { @unlink($part); $have = 0; }
            throw $e;
        }
        $have += $n;
        $got += $n;
        if ($have > $max) { @unlink($part); throw new InvalidArgumentException('larger than allowed for ' . $v['type']); }
        if ($n === 0 || $n < $len) { $eof = true; break; }
    }
    $complete = $expected > 0 ? ($have >= $expected || $eof) : ($eof && $have > 0);
    if (!$complete) return ['done' => false, 'bytes' => $got, 'detail' => sprintf('%d of %d bytes; call again to continue', $have, $expected)];
    if ($expected > 0 && $have !== $expected) { @unlink($part); throw new InvalidArgumentException("size {$have} differs from Drive ({$expected})"); }
    $facts = academyMediaVariantVerify($part, $v);
    if (getenv('MADAR_M1') === '1' && !empty(academyMediaVariant($db, (string) $v['media_id'])['path'])) {
        throw new RuntimeException('Retained variant requires a new version');
    }
    $name = 'V-' . bin2hex(random_bytes(16)) . '.' . ($v['type'] === 'subtitle' ? 'vtt' : preg_replace('/[^a-z0-9]/', '', (string) $v['ext']));
    $target = academyMediaVariantDirectory() . '/' . $name;
    if ($v['type'] === 'subtitle') {
        if (file_put_contents($target, $facts['vtt']) === false) throw new RuntimeException('subtitle could not be stored');
        @unlink($part);
        // The stored file is the converted WebVTT, not the SRT that arrived: its size and checksum are the ones the
        // server can verify later (the served size must equal the file on disk).
        clearstatcache(true, $target);
        $facts['bytes'] = (int) filesize($target);
        $facts['sha256'] = (string) hash_file('sha256', $target);
        $facts['mime'] = 'text/vtt';
    } elseif (!rename($part, $target)) {
        throw new RuntimeException('media file could not be stored');
    }
    chmod($target, 0600);
    $old = academyMediaVariant($db, (string) $v['media_id']);
    academyTx($db, function () use ($db, $v, $facts, $name, $old): void {
        $db->prepare("UPDATE academy_media_variants SET path = ?, sha256 = ?, mime = ?, bytes = ?, duration_seconds = ?, status = 'ready', error = '', updated_at = ? WHERE media_id = ?")
            ->execute(['variants/' . $name, $facts['sha256'], $facts['mime'], $facts['bytes'], $facts['duration'] ?? 0, time(), $v['media_id']]);
        $db->prepare('UPDATE academy_drive_files SET imported_modified = modified_time, imported_sha256 = ? WHERE file_id = ?')->execute([$facts['sha256'], $v['drive_file_id']]);
        // A new copy of the active file refreshes the served slot.
        if ($old !== null && (int) $old['is_active'] === 1) {
            // Learners already have this lesson: the slot keeps serving the previous file until the owner picks the new one.
            if ($old['sha256'] !== $facts['sha256'] && m1AttachmentIsLive($db, (string) $v['lesson_id'])) {
                $db->prepare('UPDATE academy_media_variants SET is_active = 0 WHERE media_id = ?')->execute([$v['media_id']]);
            } else {
                academyMediaFillSlot($db, 'drive-sync', academyMediaVariant($db, (string) $v['media_id']));
            }
        }
    });
    // Keep previous verified files on disk. Any future cleanup needs a separate audited retention operation.
    $dur = isset($facts['duration']) ? ', ' . $facts['duration'] . ' s' : '';
    return ['done' => true, 'bytes' => $got, 'detail' => "verified: {$facts['bytes']} bytes, {$facts['mime']}{$dur}, sha256 " . substr($facts['sha256'], 0, 12)];
}

/** @return array{bytes: int, sha256: string, mime: string, duration: ?int, vtt?: string} */
function academyMediaVariantVerify(string $path, array $v): array
{
    if (!is_file($path) || is_link($path)) throw new InvalidArgumentException('file missing');
    $bytes = (int) filesize($path);
    $min = in_array($v['type'], ['subtitle'], true) ? 10 : ACADEMY_MEDIA_MIN_BYTES;
    if ($bytes < $min) throw new InvalidArgumentException('file is too small to be ' . $v['type']);
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!academyMediaVariantMimeOk($mime, (string) $v['type'], (string) $v['ext'])) throw new InvalidArgumentException("content is {$mime}, not {$v['type']}");
    $facts = ['bytes' => $bytes, 'sha256' => hash_file('sha256', $path), 'mime' => $mime, 'duration' => null];
    if ($v['type'] === 'audio' && $v['ext'] === 'mp3') {
        $facts['duration'] = academyMp3Duration($path);
        if ($facts['duration'] === null) throw new InvalidArgumentException('no MP3 audio frames found');
    } elseif ($v['type'] === 'video' || ($v['type'] === 'audio' && in_array($v['ext'], ['m4a', 'mp4'], true))) {
        $facts['duration'] = academyMp4Duration($path);
        if ($facts['duration'] === null) throw new InvalidArgumentException('no MP4 movie header (moov/mvhd) found');
    } elseif ($v['type'] === 'subtitle') {
        $text = (string) file_get_contents($path);
        $cues = academySubtitleParse($text);
        if ($cues === []) throw new InvalidArgumentException('no subtitle cues could be read');
        $facts['vtt'] = academySubtitleToVtt($cues);
        $facts['duration'] = (int) ceil(end($cues)['end']);
        $facts['mime'] = 'text/vtt';
        $facts['cues'] = count($cues);
    }
    return $facts;
}

/**
 * MP3 duration in whole seconds: from a Xing/Info/VBRI frame count when present, otherwise by walking the frames
 * (exact for VBR and CBR). Returns null when no valid frame is found.
 */
function academyMp3Duration(string $path): ?int
{
    $f = fopen($path, 'rb');
    if ($f === false) return null;
    try {
        $head = (string) fread($f, 10);
        $offset = 0;
        if (str_starts_with($head, 'ID3') && strlen($head) === 10) {
            $size = ((ord($head[6]) & 0x7F) << 21) | ((ord($head[7]) & 0x7F) << 14) | ((ord($head[8]) & 0x7F) << 7) | (ord($head[9]) & 0x7F);
            $offset = 10 + $size + ((ord($head[5]) & 0x10) ? 10 : 0);
        }
        $bitrates = [
            1 => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],   // MPEG1 layer III
            2 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],      // MPEG2/2.5 layer III
        ];
        $rates = [3 => [44100, 48000, 32000], 2 => [22050, 24000, 16000], 0 => [11025, 12000, 8000]];
        $total = filesize($path);
        $seconds = 0.0;
        $frames = 0;
        $first = true;
        fseek($f, $offset);
        $buffer = '';
        $pos = $offset;
        while ($pos < $total) {
            fseek($f, $pos);
            $h = (string) fread($f, 4);
            if (strlen($h) < 4) break;
            $b1 = ord($h[0]); $b2 = ord($h[1]); $b3 = ord($h[2]);
            if ($b1 !== 0xFF || ($b2 & 0xE0) !== 0xE0) {
                // Resync: scan forward a little for the next frame header (junk/padding between frames).
                if ($frames === 0 && $pos - $offset > 65536) return null;
                $pos++;
                continue;
            }
            $version = ($b2 >> 3) & 0x03; // 3 = MPEG1, 2 = MPEG2, 0 = MPEG2.5
            $layer = ($b2 >> 1) & 0x03;   // 1 = layer III
            $bi = ($b3 >> 4) & 0x0F;
            $si = ($b3 >> 2) & 0x03;
            if ($version === 1 || $layer !== 1 || $bi === 0 || $bi === 15 || $si === 3) { $pos++; continue; }
            $rate = $rates[$version][$si];
            $kbps = $bitrates[$version === 3 ? 1 : 2][$bi];
            $samples = $version === 3 ? 1152 : 576;
            $padding = ($b3 >> 1) & 0x01;
            $len = intdiv(($version === 3 ? 144 : 72) * $kbps * 1000, $rate) + $padding;
            if ($len < 4) { $pos++; continue; }
            if ($first) {
                $first = false;
                // Xing/Info header (VBR) carries the frame count.
                $frame = (string) fread($f, min($len, 200));
                foreach (['Xing', 'Info'] as $tag) {
                    $at = strpos($frame, $tag);
                    if ($at !== false && strlen($frame) >= $at + 12) {
                        $flags = unpack('N', substr($frame, $at + 4, 4))[1];
                        if ($flags & 0x1) {
                            $count = unpack('N', substr($frame, $at + 8, 4))[1];
                            if ($count > 0) return max(1, (int) round($count * $samples / $rate));
                        }
                    }
                }
                $vbri = strpos($frame, 'VBRI');
                if ($vbri !== false && strlen($frame) >= $vbri + 18) {
                    $count = unpack('N', substr($frame, $vbri + 14, 4))[1];
                    if ($count > 0) return max(1, (int) round($count * $samples / $rate));
                }
            }
            $frames++;
            $seconds += $samples / $rate;
            $pos += $len;
        }
        return $frames > 0 ? max(1, (int) round($seconds)) : null;
    } finally {
        fclose($f);
    }
}

/** MP4/MOV duration in whole seconds from moov/mvhd (the box may sit at the end of the file). */
function academyMp4Duration(string $path): ?int
{
    $f = fopen($path, 'rb');
    if ($f === false) return null;
    try {
        $total = (int) filesize($path);
        $find = static function (int $start, int $end, string $want) use ($f): ?array {
            $pos = $start;
            while ($pos + 8 <= $end) {
                fseek($f, $pos);
                $h = (string) fread($f, 16);
                if (strlen($h) < 8) return null;
                $size = unpack('N', substr($h, 0, 4))[1];
                $type = substr($h, 4, 4);
                $header = 8;
                if ($size === 1) {
                    if (strlen($h) < 16) return null;
                    $parts = unpack('N2', substr($h, 8, 8));
                    $size = $parts[1] * 4294967296 + $parts[2];
                    $header = 16;
                } elseif ($size === 0) {
                    $size = $end - $pos;
                }
                if ($size < $header) return null;
                if ($type === $want) return [$pos + $header, $pos + $size];
                $pos += $size;
            }
            return null;
        };
        $moov = $find(0, $total, 'moov');
        if ($moov === null) return null;
        $mvhd = $find($moov[0], $moov[1], 'mvhd');
        if ($mvhd === null) return null;
        fseek($f, $mvhd[0]);
        $d = (string) fread($f, 32);
        if (strlen($d) < 20) return null;
        $version = ord($d[0]);
        if ($version === 1) {
            if (strlen($d) < 32) return null;
            $scale = unpack('N', substr($d, 20, 4))[1];
            $p = unpack('N2', substr($d, 24, 8));
            $duration = $p[1] * 4294967296 + $p[2];
        } else {
            $scale = unpack('N', substr($d, 12, 4))[1];
            $duration = unpack('N', substr($d, 16, 4))[1];
        }
        if ($scale <= 0 || $duration <= 0) return null;
        return max(1, (int) round($duration / $scale));
    } finally {
        fclose($f);
    }
}

/**
 * Cues from SRT or WebVTT text. Each cue: start, end (seconds) and text (kept exactly, line breaks included).
 * @return list<array{start: float, end: float, text: string}>
 */
function academySubtitleParse(string $text): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    if (str_starts_with($text, "\xEF\xBB\xBF")) $text = substr($text, 3);
    $cues = [];
    $time = '/^\s*((?:\d{1,2}:)?\d{1,2}:\d{2}[,.]\d{1,3})\s*-->\s*((?:\d{1,2}:)?\d{1,2}:\d{2}[,.]\d{1,3})/';
    $toSeconds = static function (string $t): float {
        $t = str_replace(',', '.', $t);
        $parts = array_map('floatval', explode(':', $t));
        return count($parts) === 3 ? $parts[0] * 3600 + $parts[1] * 60 + $parts[2] : $parts[0] * 60 + $parts[1];
    };
    foreach (preg_split('/\n{2,}/', trim($text)) ?: [] as $block) {
        $lines = explode("\n", trim($block, "\n"));
        foreach ($lines as $i => $line) {
            if (preg_match($time, $line, $m) === 1) {
                $body = trim(implode("\n", array_slice($lines, $i + 1)));
                $start = $toSeconds($m[1]);
                $end = $toSeconds($m[2]);
                if ($end >= $start && $body !== '') $cues[] = ['start' => $start, 'end' => $end, 'text' => $body];
                break;
            }
        }
    }
    return $cues;
}

function academySubtitleToVtt(array $cues): string
{
    $fmt = static function (float $s): string {
        $ms = (int) round($s * 1000);
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms % 3600000, 60000), intdiv($ms % 60000, 1000), $ms % 1000);
    };
    $out = "WEBVTT\n\n";
    foreach ($cues as $i => $c) {
        // "-->" inside the text would break a cue; it never appears in normal subtitles.
        $out .= ($i + 1) . "\n" . $fmt($c['start']) . ' --> ' . $fmt($c['end']) . "\n" . str_replace('-->', '→', $c['text']) . "\n\n";
    }
    return $out;
}

/**
 * Activates the only ready candidate of a (lesson, language, type) when no choice exists. With several candidates and
 * none active, the slot is "choice required" and nothing is filled. @return string activated|choice|kept|none
 */
function academyMediaAutoActivate(PDO $db, string $actor, string $lesson, string $lang, string $type): string
{
    $rows = $db->prepare("SELECT * FROM academy_media_variants WHERE lesson_id = ? AND lang = ? AND type = ? AND status IN ('ready','discovered','downloading','changed','rejected')");
    $rows->execute([$lesson, $lang, $type]);
    $all = $rows->fetchAll(PDO::FETCH_ASSOC);
    foreach ($all as $r) if ((int) $r['is_active'] === 1) return 'kept';
    $all = array_values(array_filter($all, static fn (array $r): bool => !academyMediaVariantExcluded($r)));
    $ready = array_values(array_filter($all, static fn (array $r): bool => $r['status'] === 'ready'));
    if (count($all) === 1 && count($ready) === 1) {
        if (!m1PublishActive('academy.attachments') && m1AttachmentIsLive($db, $lesson)) return 'choice';   // the owner decides, after a preview
        academyMediaVariantSelect($db, $actor . ' (only candidate)', (string) $ready[0]['media_id']);
        return 'activated';
    }
    return count($ready) > 1 || count($all) > 1 ? 'choice' : 'none';
}

/** Makes one ready variant the active one of its (lesson, language, type) and fills the served slot. Logged. */
function academyMediaVariantSelect(PDO $db, string $actor, string $mediaId): array
{
    $v = academyMediaVariant($db, $mediaId) ?? throw new InvalidArgumentException('Media not found');
    if (academyMediaVariantExcluded($v)) throw new InvalidArgumentException('This version is marked DO NOT USE by the producer');
    if ($v['status'] !== 'ready') throw new InvalidArgumentException('only a downloaded and verified file can be made active (status: ' . $v['status'] . ')');
    if (!in_array($v['type'], ['audio', 'video', 'subtitle'], true)) throw new InvalidArgumentException('images and PDFs have no active version');
    return academyTx($db, function () use ($db, $actor, $v): array {
        $db->prepare('UPDATE academy_media_variants SET is_active = 0 WHERE lesson_id = ? AND lang = ? AND type = ? AND is_active = 1')->execute([$v['lesson_id'], $v['lang'], $v['type']]);
        $db->prepare('UPDATE academy_media_variants SET is_active = 1, selected_by = ?, selected_at = ? WHERE media_id = ?')->execute([$actor, time(), $v['media_id']]);
        $slot = academyMediaFillSlot($db, $actor, academyMediaVariant($db, (string) $v['media_id']));
        academyMediaVariantLog($db, (string) $v['media_id'], 'selected', $actor, $slot === null ? 'no served slot for this format' : 'fills ' . $slot);
        return ['mediaId' => $v['media_id'], 'active' => true, 'slot' => $slot, 'selectedBy' => $actor];
    });
}

/** Fills the lesson's served slot from an active variant. The slot points at the verified variant file: one copy. */
function academyMediaFillSlot(PDO $db, string $actor, array $v): ?string
{
    $slot = academyMediaSlotForVariant($v);
    if ($slot === null) return null;
    $row = academyMediaSlot($db, $slot['id']);
    if ($row === null) {
        $db->prepare("INSERT INTO academy_media(id, lesson_id, language, type, status, updated_at) VALUES (?,?,?,?, 'missing', ?)")
            ->execute([$slot['id'], $slot['lessonId'], $slot['language'], $slot['type'], time()]);
        $row = academyMediaSlot($db, $slot['id']);
    }
    if ($row['sha256'] === $v['sha256'] && is_string($row['file'])) return $slot['id'];
    m1AttachmentAssert($db, (string) $slot['lessonId']);
    if (getenv('MADAR_M1') === '1' && !empty($row['file'])) {
        throw new RuntimeException('Cannot replace a slot with unresolved references.');
    }
    $source = academyMediaDirectory() . '/' . $v['path'];
    if (!is_file($source) || is_link($source)) throw new RuntimeException('stored file missing for ' . $v['media_id']);
    // Hostinger's PHP disables link(), so the old code copied the whole file for every slot: two physical files for
    // one media. The slot now records the verified variant path and is served from it, so nothing is duplicated.
    // A replacement never writes into an existing file: the pointer changes and the old file is left untouched.
    $db->prepare("UPDATE academy_media SET file = ?, sha256 = ?, bytes = ?, duration_seconds = ?, status = 'ready', updated_at = ? WHERE id = ?")
        ->execute([$v['path'], $v['sha256'], (int) $v['bytes'], (int) $v['duration_seconds'] > 0 ? (int) $v['duration_seconds'] : null, time(), $slot['id']]);
    if (function_exists('audit') && function_exists('auditTable')) {
        auditTable($db);
        audit($db, $actor, 'academy_media_attach', 'academy', $slot['id']);
    }
    return $slot['id'];
}

/**
 * Media of lessons grouped by (lesson, language, type): candidates with their state, which one is active, and
 * whether a choice is required. Pageable by lesson.
 */
function academyMediaVariantsList(PDO $db, array $opts = [], int $limit = 100, int $offset = 0): array
{
    academyMigrate($db);
    [$where, $args] = academyMediaScopeSql($opts, 'lesson_id');
    $filters = [];
    if ($where !== '') $filters[] = $where;
    if (!empty($opts['type'])) { $filters[] = 'type = ?'; $args[] = (string) $opts['type']; }
    if (!empty($opts['status'])) { $filters[] = 'status = ?'; $args[] = (string) $opts['status']; }
    $sql = 'SELECT media_id, lesson_id, lang, type, variant, version, ext, original_name, drive_file_id, path, sha256, mime, bytes, duration_seconds, status, is_active, selected_by, selected_at, error
        FROM academy_media_variants' . ($filters === [] ? '' : ' WHERE ' . implode(' AND ', $filters)) . ' ORDER BY lesson_id, lang, type, variant, version';
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $slots = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $key = "{$r['lesson_id']}|{$r['lang']}|{$r['type']}";
        $r['is_active'] = (int) $r['is_active'] === 1;
        $r['excluded'] = academyMediaVariantExcluded($r);
        $r['primary'] = !$r['excluded'] && $r['variant'] === 'plain' && (int) $r['version'] === 1;
        unset($r['path']);
        $slots[$key] ??= ['lesson' => $r['lesson_id'], 'lang' => $r['lang'], 'type' => $r['type'], 'active' => null, 'candidates' => []];
        $slots[$key]['candidates'][] = $r;
        if ($r['is_active']) $slots[$key]['active'] = $r['media_id'];
    }
    foreach ($slots as &$s) {
        $eligible = array_values(array_filter($s['candidates'], static fn (array $c): bool => !$c['excluded']));
        $ready = count(array_filter($eligible, static fn (array $c): bool => $c['status'] === 'ready'));
        $s['state'] = $s['active'] !== null ? 'active' : (in_array($s['type'], ['image', 'pdf'], true) ? ($ready > 0 ? 'ready' : 'pending')
            : (count($eligible) > 1 ? 'choice_required' : ($ready === 1 ? 'ready' : 'pending')));
    }
    unset($s);
    $all = array_values($slots);
    $counts = ['slots' => count($all), 'choiceRequired' => count(array_filter($all, static fn (array $s): bool => $s['state'] === 'choice_required'))];
    $byType = $db->query('SELECT type, status, COUNT(*) c, COALESCE(SUM(bytes),0) b FROM academy_media_variants GROUP BY type, status')->fetchAll(PDO::FETCH_ASSOC);
    return ['total' => count($all), 'counts' => $counts, 'byType' => $byType, 'slots' => array_slice($all, max(0, $offset), max(1, min(500, $limit)))];
}

/** Bytes kept by the Academy (variants + slot files that are not links of a variant). */
function academyMediaBytesUsed(PDO $db): int
{
    $variants = (int) $db->query("SELECT COALESCE(SUM(bytes), 0) FROM academy_media_variants WHERE status = 'ready'")->fetchColumn();
    $slots = (int) $db->query("SELECT COALESCE(SUM(bytes), 0) FROM academy_media WHERE file IS NOT NULL AND (sha256 IS NULL OR sha256 NOT IN (SELECT sha256 FROM academy_media_variants WHERE status = 'ready'))")->fetchColumn();
    return $variants + $slots;
}

/**
 * Subtitles per lesson and language: the subtitle versions found, which one is active, and the lessons whose audio or
 * video in a language has no subtitle in that language.
 */
function academySubtitlesStatus(PDO $db, ?string $prefix = null, int $limit = 50, int $offset = 0): array
{
    $opts = $prefix !== null && $prefix !== '' ? ['prefix' => $prefix] : [];
    $subs = academyMediaVariantsList($db, $opts + ['type' => 'subtitle'], 5000, 0)['slots'];
    $have = [];
    foreach ($subs as $s) $have[$s['lesson'] . '|' . $s['lang']] = true;
    [$where, $args] = academyMediaScopeSql($opts, 'lesson_id');
    $stmt = $db->prepare("SELECT DISTINCT lesson_id, lang FROM academy_media_variants WHERE type IN ('audio','video') AND lang <> ''" . ($where === '' ? '' : " AND {$where}") . ' ORDER BY lesson_id, lang');
    $stmt->execute($args);
    $missing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($have[$r['lesson_id'] . '|' . $r['lang']])) $missing[] = ['lesson' => $r['lesson_id'], 'lang' => $r['lang']];
    $ready = count(array_filter($subs, static fn (array $s): bool => in_array($s['state'], ['active', 'ready'], true)));
    return ['total' => count($subs), 'ready' => $ready, 'choiceRequired' => count(array_filter($subs, static fn (array $s): bool => $s['state'] === 'choice_required')),
        'withoutSubtitles' => count($missing), 'missing' => array_slice($missing, 0, 200), 'subtitles' => array_slice($subs, max(0, $offset), max(1, min(100, $limit))),
        'format' => 'SRT and VTT are both read; the app is served WebVTT'];
}

/**
 * Images per lesson, and whether the lesson's visuals document (the source of the diagram descriptions and alt text)
 * is in the Drive inventory. An image without that document is reported, never given an invented description.
 */
function academyImagesStatus(PDO $db, ?string $prefix = null, int $limit = 50, int $offset = 0): array
{
    $opts = $prefix !== null && $prefix !== '' ? ['prefix' => $prefix] : [];
    [$where, $args] = academyMediaScopeSql($opts, 'lesson_id');
    $stmt = $db->prepare("SELECT lesson_id, media_id, original_name, status, bytes, error FROM academy_media_variants WHERE type IN ('image','pdf')" . ($where === '' ? '' : " AND {$where}") . ' ORDER BY lesson_id, media_id');
    $stmt->execute($args);
    $visuals = [];
    foreach ($db->query("SELECT DISTINCT lesson_id FROM academy_drive_files WHERE removed = 0 AND part = 'visual' AND lesson_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $l) $visuals[$l] = true;
    $lessons = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $l = (string) $r['lesson_id'];
        $lessons[$l] ??= ['lesson' => $l, 'altTextSource' => isset($visuals[$l]) ? 'visuals document in Drive' : null, 'images' => []];
        $lessons[$l]['images'][] = ['mediaId' => $r['media_id'], 'file' => $r['original_name'], 'status' => $r['status'], 'bytes' => (int) $r['bytes'], 'error' => $r['error']];
    }
    $all = array_values($lessons);
    $images = array_sum(array_map(static fn (array $l): int => count($l['images']), $all));
    return ['lessons' => count($all), 'images' => $images,
        'ready' => array_sum(array_map(static fn (array $l): int => count(array_filter($l['images'], static fn (array $i): bool => $i['status'] === 'ready')), $all)),
        'withoutAltTextSource' => array_values(array_map(static fn (array $l): string => $l['lesson'], array_filter($all, static fn (array $l): bool => $l['altTextSource'] === null))),
        'items' => array_slice($all, max(0, $offset), max(1, min(100, $limit)))];
}
