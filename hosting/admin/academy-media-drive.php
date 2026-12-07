<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-drive.php';

/*
 * Lesson media from Drive. The inventory (academy-drive.php) already lists the files; this downloads the audio and
 * video whose names address a lesson slot (FND-AQD-01-AR.mp3, ...), checks them by content, and fills the slot.
 *
 *  - Drive is only read. Nothing is approved or published; a slot filled here is "ready" but is served only after
 *    its lesson is published by a person.
 *  - A name that fits no slot, two files claiming one slot, a lesson that has not been imported yet, a file whose
 *    content is not what its extension says, and a file that would leave too little disk are reported, not guessed.
 *  - A file already imported (same Drive modified time) is not downloaded again, so repeating a call resumes.
 *  - Images and PDFs are listed as "unsupported" (kept out until the app can show them); durations are not read
 *    from the file here and stay empty unless supplied.
 */

const ACADEMY_MEDIA_DRIVE_MAX_PER_CALL = 5;

/**
 * @param array{lessons?: list<string>, prefix?: string, dryRun?: bool, maxFiles?: int} $opts
 * @return array{committed: bool, attached: int, unchanged: int, unmatched: int, ambiguous: int, rejected: int, unsupported: int,
 *   noLesson: int, remaining: int, items: list<array<string, mixed>>}
 */
function academyMediaDriveImport(PDO $db, AcademyDriveClient $drive, string $actor, array $opts, ?callable $sleep = null): array
{
    academyMigrate($db);
    $dry = !empty($opts['dryRun']);
    $where = ["removed = 0", "part = 'media'", 'lesson_id IS NOT NULL'];
    $args = [];
    if (!empty($opts['lessons'])) {
        $lessons = array_values(array_filter((array) $opts['lessons'], static fn ($l): bool => is_string($l) && academyIdValid('lesson', $l)));
        if ($lessons === []) throw new InvalidArgumentException('no valid lesson ids');
        $where[] = 'lesson_id IN (' . implode(',', array_fill(0, count($lessons), '?')) . ')';
        array_push($args, ...$lessons);
    }
    if (!empty($opts['prefix'])) {
        $prefix = preg_replace('/[^A-Z0-9-]/', '', (string) $opts['prefix']);
        if ($prefix === '') throw new InvalidArgumentException('invalid prefix');
        $where[] = 'lesson_id LIKE ?';
        $args[] = $prefix . '%';
    }
    $stmt = $db->prepare('SELECT * FROM academy_drive_files WHERE ' . implode(' AND ', $where) . ' ORDER BY path, file_id');
    $stmt->execute($args);
    $files = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $claims = [];
    foreach ($files as $f) {
        $slot = academyMediaSlotFromName((string) $f['name']);
        if ($slot !== null) $claims[$slot['id']][] = $f['file_id'];
    }
    $report = ['committed' => !$dry, 'attached' => 0, 'unchanged' => 0, 'unmatched' => 0, 'ambiguous' => 0, 'rejected' => 0,
        'unsupported' => 0, 'noLesson' => 0, 'remaining' => 0, 'items' => []];
    $budget = max(1, min(ACADEMY_MEDIA_DRIVE_MAX_PER_CALL, (int) ($opts['maxFiles'] ?? ACADEMY_MEDIA_DRIVE_MAX_PER_CALL)));
    $done = 0;
    foreach ($files as $f) {
        $name = (string) $f['name'];
        $note = static function (string $outcome, string $detail = '', ?string $slotId = null) use (&$report, $name, $f): void {
            $report[$outcome]++;
            $report['items'][] = ['file' => $name, 'fileId' => $f['file_id'], 'outcome' => $outcome, 'slot' => $slotId, 'detail' => $detail];
        };
        if (preg_match('/\.(png|jpe?g|webp|pdf)$/i', $name)) { $note('unsupported', 'images and PDFs are not imported yet'); continue; }
        $slot = academyMediaSlotFromName($name);
        if ($slot === null) {
            $note('unmatched', 'the name does not address a slot (e.g. FND-AQD-01-AR.mp3)');
            if (!$dry) {
                $dup = $db->prepare('SELECT COUNT(*) FROM academy_media_unmatched WHERE name = ? AND reason = ?');
                $reason = 'drive: ' . $f['path'];
                $dup->execute([mb_substr($name, 0, 200), mb_substr($reason, 0, 300)]);
                if ((int) $dup->fetchColumn() === 0) {
                    $db->prepare('INSERT INTO academy_media_unmatched(name, sha256, bytes, reason, at) VALUES (?,?,?,?,?)')
                        ->execute([mb_substr($name, 0, 200), (string) $f['md5'], (int) $f['size'], mb_substr($reason, 0, 300), time()]);
                }
            }
            continue;
        }
        if (count($claims[$slot['id']]) > 1) { $note('ambiguous', 'more than one Drive file addresses this slot', $slot['id']); continue; }
        if (academyItem($db, 'lesson', $slot['lessonId']) === null) { $note('noLesson', 'import the lesson first', $slot['id']); continue; }
        if ($f['imported_modified'] !== null && $f['imported_modified'] === $f['modified_time']) { $note('unchanged', 'already imported', $slot['id']); continue; }
        if ($dry) { $note('attached', 'would be downloaded (' . (int) $f['size'] . ' bytes)', $slot['id']); continue; }
        if ($done >= $budget) { $report['remaining']++; continue; }
        $done++;
        $row = academyMediaSlot($db, $slot['id']);
        if ($row === null) {
            $db->prepare("INSERT INTO academy_media(id, lesson_id, language, type, status, updated_at) VALUES (?,?,?,?, 'missing', ?)")
                ->execute([$slot['id'], $slot['lessonId'], $slot['language'], $slot['type'], time()]);
            $row = academyMediaSlot($db, $slot['id']);
        }
        $tmp = null;
        try {
            academyMediaDiskCheck(academyMediaDirectory(), (int) $f['size']);
            academyMediaQuotaCheck($db, (int) $f['size'], $slot['id']);
            $tmp = tempnam(academyMediaDirectory(), '.incoming-');
            if ($tmp === false) throw new RuntimeException('temporary file could not be created');
            academyDriveRetry(fn(): int => $drive->downloadTo((string) $f['file_id'], $tmp, ACADEMY_MEDIA_MAX_BYTES), $sleep);
            $facts = academyMediaVerify($tmp, $row);
            if ($row['sha256'] !== null && $row['file'] !== null && hash_equals((string) $row['sha256'], $facts['sha256'])) {
                @unlink($tmp);
                $db->prepare('UPDATE academy_drive_files SET imported_modified = modified_time WHERE file_id = ?')->execute([$f['file_id']]);
                $note('unchanged', 'same content already in the slot', $slot['id']);
                continue;
            }
            academyTx($db, fn () => academyMediaAttach($db, $actor, $row, $tmp, $facts['sha256'], $facts['bytes'], null, true));
            $db->prepare('UPDATE academy_drive_files SET imported_modified = modified_time WHERE file_id = ?')->execute([$f['file_id']]);
            $note('attached', 'ready; shown in the app only after its lesson is published', $slot['id']);
        } catch (InvalidArgumentException | RuntimeException $e) {
            if (is_string($tmp)) @unlink($tmp);
            $note('rejected', mb_substr($e->getMessage(), 0, 300), $slot['id']);
        }
    }
    return $report;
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
        'unmatched' => (int) $db->query('SELECT COUNT(*) FROM academy_media_unmatched')->fetchColumn()];
}
