<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-drive.php';
require_once __DIR__ . '/academy-media-variants.php';

/*
 * Lesson media from Drive. The inventory (academy-drive.php) lists the files; academy-media-variants.php reads each
 * name ("FND-AQD-01_AR_illustrated_v2.mp4", "FND-AQD-01-AR.mp3", "FND-AQD-01_EN.srt", ...), downloads in resumable
 * byte ranges, checks size/type/SHA-256, reads the duration, and keeps every version side by side. The only candidate of
 * a lesson/language/type fills the served slot; when there are several, a person (or an MCP client inside an owner's
 * grant) chooses. Drive is only read; nothing is approved or published.
 */

const ACADEMY_MEDIA_DRIVE_MAX_PER_CALL = 5;

/**
 * Kept for the existing tool and dashboard: the variants import, reported with the earlier counters
 * (attached = downloaded and verified now, ambiguous = files in a conflict, rejected = failed checks).
 *
 * @param array{lessons?: list<string>, prefix?: string, dryRun?: bool, maxFiles?: int, types?: list<string>, maxBytes?: int} $opts
 */
function academyMediaDriveImport(PDO $db, AcademyDriveClient $drive, string $actor, array $opts, ?callable $sleep = null): array
{
    academyMigrate($db);
    if (empty($opts['lessons']) && empty($opts['prefix'])) throw new InvalidArgumentException('give lessons or a prefix');
    $r = academyMediaVariantsImport($db, $drive, $actor, $opts, $sleep);
    $ambiguous = 0;
    foreach ($r['conflictList'] as $c) $ambiguous += count($c['files']);
    $items = $r['items'];
    foreach ($r['conflictList'] as $c) foreach ($c['files'] as $f) $items[] = ['mediaId' => $c['mediaId'], 'file' => $f['name'], 'outcome' => 'ambiguous', 'detail' => $c['reason']];
    foreach ($r['unmatchedList'] as $u) $items[] = ['file' => $u['name'], 'outcome' => 'unmatched', 'detail' => $u['reason'] . ' — ' . $u['action']];
    return ['committed' => $r['committed'], 'attached' => $r['imported'], 'unchanged' => $r['unchanged'], 'unmatched' => $r['unmatched'],
        'ambiguous' => $ambiguous, 'rejected' => $r['rejected'], 'unsupported' => 0, 'noLesson' => 0, 'remaining' => $r['remaining'],
        'inProgress' => $r['inProgress'], 'activated' => $r['activated'], 'choiceRequired' => $r['choiceRequired'],
        'excluded' => $r['excluded'], 'blocked' => $r['blocked'], 'capacityError' => $r['capacityError'], 'storage' => $r['storage'], 'items' => $items];
}

/** Re-checks a ready slot against the disk: file present, recorded size, content type and SHA-256. */
function academyMediaVerifySlot(PDO $db, string $slotId): array
{
    $row = academyMediaSlot($db, $slotId) ?? throw new InvalidArgumentException('Slot not found');
    $out = ['slot' => $slotId, 'status' => $row['status'], 'ok' => false, 'problems' => []];
    if ($row['status'] !== 'ready' || !is_string($row['file'])) { $out['problems'][] = 'no file in this slot'; return $out; }
    $path = academyMediaDirectory() . '/' . $row['file'];
    if (!is_file($path) || is_link($path)) { $out['problems'][] = 'the file is missing from storage'; return $out; }
    if (filesize($path) !== (int) $row['bytes']) $out['problems'][] = 'size differs from the recorded size';
    try { $facts = academyMediaVerify($path, $row); } catch (InvalidArgumentException $e) { $out['problems'][] = 'content check failed'; $facts = null; }
    if ($facts !== null && !hash_equals((string) $row['sha256'], $facts['sha256'])) $out['problems'][] = 'checksum differs from the recorded one';
    if ($row['duration_seconds'] === null) $out['warnings'][] = 'duration not recorded';
    $out['ok'] = $out['problems'] === [];
    return $out;
}

/** Counts by status and type, and slots with problems the owner should look at. */
function academyMediaStatus(PDO $db, ?string $status, ?string $prefix, int $limit, int $offset): array
{
    $counts = $db->query('SELECT status, type, COUNT(*) c FROM academy_media GROUP BY status, type')->fetchAll(PDO::FETCH_ASSOC);
    $where = [];
    $args = [];
    if ($status !== null) { $where[] = 'status = ?'; $args[] = $status; }
    if ($prefix !== null && $prefix !== '') { $where[] = 'lesson_id LIKE ?'; $args[] = preg_replace('/[^A-Z0-9-]/', '', $prefix) . '%'; }
    $w = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
    $total = $db->prepare('SELECT COUNT(*) FROM academy_media' . $w);
    $total->execute($args);
    $rows = $db->prepare('SELECT id, lesson_id, language, type, status, bytes, duration_seconds, updated_at FROM academy_media' . $w . ' ORDER BY id LIMIT ? OFFSET ?');
    $rows->execute([...$args, $limit, $offset]);
    $noDuration = (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE status = 'ready' AND duration_seconds IS NULL")->fetchColumn();
    return ['counts' => $counts, 'readyWithoutDuration' => $noDuration, 'total' => (int) $total->fetchColumn(), 'slots' => $rows->fetchAll(PDO::FETCH_ASSOC),
        'unmatched' => (int) $db->query('SELECT COUNT(*) FROM academy_media_unmatched')->fetchColumn(), 'storage' => academyMediaQuotaStatus($db)];
}
