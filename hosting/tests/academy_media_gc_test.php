<?php
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/acmgc-' . bin2hex(random_bytes(6));
define('ACADEMY_MEDIA_DIR', $dir . '/media');
define('ACADEMY_GC_STORAGE', $dir . '/storage');
require_once __DIR__ . '/../admin/academy-media-gc.php';

/* Academy media storage collector. Synthetic files only: no real lesson media is touched. */
function gcm(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
function gcmReject(callable $work, string $needle): void
{
    try { $work(); } catch (InvalidArgumentException | RuntimeException $error) {
        gcm(str_contains($error->getMessage(), $needle), 'wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a rejection containing ' . $needle);
}
/** Bytes the sniffer accepts as MP3: an ID3 tag then MPEG frames. */
function gcmMp3(int $seed = 1): string
{
    return "ID3\x04\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00" . chr($seed) . str_repeat("\x00", 413), 6);
}
/** Cues the subtitle reader accepts (SRT). */
function gcmSrt(string $text = 'hello'): string
{
    return "1\n00:00:01,000 --> 00:00:03,500\n{$text}\n\n";
}

$file = tempnam(sys_get_temp_dir(), 'acmgc') . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$media = academyMediaDirectory();
@mkdir($media . '/variants', 0700, true);

/** @return array<string,mixed> the row that was written */
function gcmVariant(PDO $db, string $lesson, string $lang, string $type, string $ext, string $bytes, string $sha, int $active = 1, string $status = 'ready'): array
{
    $media = academyMediaDirectory();
    $dir = $media . '/variants';
    $path = 'variants/V-' . bin2hex(random_bytes(16)) . '.' . $ext;
    file_put_contents($media . '/' . $path, $bytes);
    chmod($media . '/' . $path, 0600);
    $id = $lesson . '.' . strtoupper($lang) . '.' . $type . '.plain.v1';
    $db->prepare('INSERT INTO academy_media_variants(media_id, lesson_id, lang, type, variant, version, ext, original_name, drive_file_id, path, drive_modified, sha256, mime, bytes, duration_seconds, status, is_active, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id, $lesson, strtoupper($lang), $type, 'plain', 1, $ext, $lesson . '_' . $lang . '.' . $ext, 'drive-' . $id, $path, '2026-01-01T00:00:00.000Z',
            $sha, 'audio/mpeg', strlen($bytes), 0, $status, $active, time(), time()]);
    return academyMediaVariant($db, $id);
}

// ---- 1. A filled slot points at the verified variant: one physical file, not two.
$audio = gcmMp3(1);
$variant = gcmVariant($db, 'FND-AQD-01', 'ar', 'audio', 'mp3', $audio, hash('sha256', $audio));
academyMediaFillSlot($db, 'test', $variant);
$slot = academyMediaSlot($db, 'FND-AQD-01-AR.mp3');
gcm($slot !== null && $slot['file'] === $variant['path'], 'the slot points at the variant file, no copy');
$files = academyGcWalk($media);
gcm(count($files) === 1, 'one physical file after a fill, found ' . count($files));
$scan = academyGcScan($db);
gcm($scan['totals']['duplicateBytes'] === 0, 'no duplicate reported');
gcm($scan['totals']['activeBytes'] === (int) $files[0]['disk'], 'active bytes measured from the disk');

// ---- 2. A legacy copy (the old link()-less fill) is recognised, cleaned and restored.
$copy = 'Academy-' . str_repeat('b', 32) . '.mp3';
copy($media . '/' . $variant['path'], $media . '/' . $copy);
chmod($media . '/' . $copy, 0600);
$db->prepare('UPDATE academy_media SET file = ?, updated_at = ? WHERE id = ?')->execute([$copy, time(), 'FND-AQD-01-AR.mp3']);
$scan = academyGcScan($db);
gcm($scan['totals']['duplicateBytes'] > 0, 'the second copy is counted as reclaimable');
$plan = academyGcPlan($db);
$actions = array_values(array_filter($plan, static fn (array $a): bool => $a['action'] === 'repoint_slot' && $a['path'] === $copy));
gcm(count($actions) === 1, 'the plan repoints the copied slot');

// Nothing moves on a preview.
$preview = academyGcRun($db, ['apply' => false, 'actor' => 'test']);
gcm($preview['planned'] >= 1 && is_file($media . '/' . $copy), 'preview touches nothing');

$applied = academyGcRun($db, ['apply' => true, 'actor' => 'test', 'actions' => ['repoint_slot']]);
gcm($applied['failed'] === 0, 'apply without a failure');
$slot = academyMediaSlot($db, 'FND-AQD-01-AR.mp3');
gcm($slot['file'] === $variant['path'], 'the slot points at the variant after the clean');
gcm(!is_file($media . '/' . $copy), 'the redundant copy is gone');
gcm(is_file($media . '/' . $variant['path']), 'the variant itself stays');
$quarantine = academyGcQuarantineDir() . '/' . $applied['runId'] . '/' . $copy;
gcm(is_file($quarantine) && hash_file('sha256', $quarantine) === $slot['sha256'], 'the removed copy is in the quarantine, byte for byte');

// ---- 3. Restore puts the file and the pointer back.
$originalM1 = getenv('MADAR_M1');
putenv('MADAR_M1=1');
require_once __DIR__ . '/../admin/m1.php';
m1Boot($db);
$db->exec("CREATE TEMP TRIGGER reject_restore BEFORE INSERT ON m1_log
    WHEN NEW.event='academy_media_gc_items.UPDATE' BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
gcmReject(fn()=>academyGcRestore($db, 'test', (int) $applied['runId']), 'audit unavailable');
gcm(!file_exists($media . '/' . $copy), 'failed audit leaves disk alone');
$db->exec('DROP TRIGGER reject_restore');
file_put_contents($media . '/' . $copy, 'newer-file');
gcmReject(fn()=>academyGcRestore($db, 'test', (int) $applied['runId']), 'content mismatch');
gcm(file_get_contents($media . '/' . $copy) === 'newer-file', 'no overwrite on conflict');
gcm(academyMediaSlot($db, 'FND-AQD-01-AR.mp3')['file'] === $variant['path'], 'restore conflict rolls back slot');
unlink($media . '/' . $copy);
$restore = academyGcRestore($db, 'test', (int) $applied['runId']);
gcm((int)$db->query("SELECT COUNT(*) FROM m1_log WHERE event='academy_media_gc_items.UPDATE'")->fetchColumn() === 1,
    'only the successful restore was committed');
putenv($originalM1 === false ? 'MADAR_M1' : 'MADAR_M1=' . $originalM1);
gcm($restore['restored'] === 1 && $restore['failed'] === 0, 'restore of one file');
gcm(is_file($media . '/' . $copy), 'the file is back on disk');
gcm(academyMediaSlot($db, 'FND-AQD-01-AR.mp3')['file'] === $copy, 'the slot points at the restored file again');
$runs = academyGcRuns($db, 5);
gcm($runs !== [] && (int) $runs[0]['restorable'] === 0, 'the run records the restore');

// ---- 4. A partial file no session owns is removed, and brought back.
$part = $media . '/variants/.part-' . str_repeat('c', 64);
file_put_contents($part, str_repeat('x', 4096));
touch($part, time() - 7200);
$plan = academyGcPlan($db);
gcm(count(array_filter($plan, static fn (array $a): bool => $a['action'] === 'temp')) === 1, 'the leftover part is planned');
$applied = academyGcRun($db, ['apply' => true, 'actor' => 'test', 'actions' => ['temp']]);
gcm($applied['done'] === 1 && !is_file($part), 'the leftover part is removed');
$restore = academyGcRestore($db, 'test', (int) $applied['runId']);
gcm($restore['restored'] === 1 && is_file($part), 'the part is restorable');
unlink($part);

// ---- 5. A live import, an open upload or a download blocks the clean.
$db->prepare("INSERT INTO academy_import_jobs(id, kind, scope, status, cursor, counts, actor, created_at, updated_at, lease_until, lease_owner) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
    ->execute(['job-test', 'scan', '{}', 'running', '{}', '{}', 'test', time(), time(), time() + 300, 'test']);
gcmReject(fn () => academyGcRun($db, ['apply' => true, 'actor' => 'test']), 'import job is running');
$db->prepare("UPDATE academy_import_jobs SET status = 'done', lease_until = 0, closed_at = ? WHERE id = ?")->execute([time(), 'job-test']);
$db->prepare('INSERT INTO academy_media_uploads(id, slot_id, bytes, sha256, received, actor, created_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([str_repeat('d', 32), 'FND-AQD-01-AR.mp3', 10, str_repeat('e', 64), 0, 'test', time()]);
gcmReject(fn () => academyGcRun($db, ['apply' => true, 'actor' => 'test']), 'upload is open');
$db->exec('DELETE FROM academy_media_uploads');

// ---- 6. A subtitle keeps the size and checksum of the file that is stored, so the served size matches.
$srt = gcmSrt('subtitle text');
$slotBefore = academyMediaSlot($db, 'FND-AQD-01-AR.vtt');
if ($slotBefore === null) {
    $db->prepare("INSERT INTO academy_media(id, lesson_id, language, type, status, updated_at) VALUES (?,?,?,?, 'missing', ?)")
        ->execute(['FND-AQD-01-AR.vtt', 'FND-AQD-01', 'ar', 'subtitle', time()]);
}
$vttPath = 'variants/V-' . bin2hex(random_bytes(16)) . '.vtt';
$vttBody = academySubtitleToVtt(academySubtitleParse($srt));
file_put_contents($media . '/' . $vttPath, $vttBody);
$subId = 'FND-AQD-01.AR.subtitle.plain.v1';
$db->prepare('INSERT INTO academy_media_variants(media_id, lesson_id, lang, type, variant, version, ext, original_name, drive_file_id, path, drive_modified, sha256, mime, bytes, duration_seconds, status, is_active, created_at, updated_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$subId, 'FND-AQD-01', 'AR', 'subtitle', 'plain', 1, 'vtt', 'FND-AQD-01_AR.srt', 'drive-sub', $vttPath, '2026-01-01T00:00:00.000Z',
        hash('sha256', $vttBody), 'text/vtt', strlen($vttBody), 3, 'ready', 1, time(), time()]);
academyMediaFillSlot($db, 'test', academyMediaVariant($db, $subId));
$slot = academyMediaSlot($db, 'FND-AQD-01-AR.vtt');
gcm($slot['file'] === $vttPath && (int) $slot['bytes'] === strlen($vttBody), 'a subtitle slot keeps the stored size');
gcm($slot['sha256'] === hash('sha256', $vttBody), 'a subtitle slot keeps the stored checksum');
$stored = academyMediaStoredPath($slot['file']);
gcm($stored !== null && (int) filesize($stored) === (int) $slot['bytes'], 'the served size equals the file on disk');

// ---- 7. A slot that is not selected and not served is never repointed by the collector.
$db->prepare('UPDATE academy_media_variants SET is_active = 0 WHERE media_id = ?')->execute([$variant['media_id']]);
$plan = academyGcPlan($db);
gcm(count(array_filter($plan, static fn (array $a): bool => $a['action'] === 'repoint_slot')) === 0, 'no pointer moves without a selected variant');
$db->prepare('UPDATE academy_media_variants SET is_active = 1 WHERE media_id = ?')->execute([$variant['media_id']]);

// ---- 8. An archive action keeps the row and can be restored.
$db->prepare('UPDATE academy_media_variants SET is_active = 0 WHERE media_id = ?')->execute([$variant['media_id']]);
$plan = academyGcPlan($db, ['includeSuperseded' => true]);
$archive = array_values(array_filter($plan, static fn (array $a): bool => $a['action'] === 'archive'));
gcm($archive !== [], 'a verified but unselected variant can be archived');
$applied = academyGcRun($db, ['apply' => true, 'actor' => 'test', 'actions' => ['archive'], 'includeSuperseded' => true]);
gcm($applied['done'] >= 1, 'archive applied');
$row = academyMediaVariant($db, $variant['media_id']);
gcm($row !== null && $row['status'] === 'archived', 'the row is marked archived, not deleted');
gcm(!is_file($media . '/' . $variant['path']), 'the local file is gone');
$restore = academyGcRestore($db, 'test', (int) $applied['runId']);
gcm($restore['restored'] >= 1 && is_file($media . '/' . $variant['path']), 'the archived file comes back');
$db->prepare("UPDATE academy_media_variants SET status = 'ready' WHERE media_id = ?")->execute([$variant['media_id']]);

// ---- 9. The database stays consistent.
$check = $db->query('PRAGMA quick_check')->fetchColumn();
gcm($check === 'ok', 'quick_check: ' . (string) $check);
$fk = $db->query('PRAGMA foreign_key_check')->fetchAll();
gcm($fk === [], 'foreign keys hold');

echo "academy_media_gc_test: OK\n";
