<?php
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/acm-' . bin2hex(random_bytes(6));
define('ACADEMY_MEDIA_DIR', $dir . '/media');
define('ACADEMY_MEDIA_STAGING', $dir . '/dashboard-stage');
require_once __DIR__ . '/../admin/academy-import.php';
require_once __DIR__ . '/../admin/academy-review.php';
require_once __DIR__ . '/../admin/academy-feed.php';
require_once __DIR__ . '/../admin/academy-admin.php';
require_once __DIR__ . '/../admin/governance.php';

/* Academy media manager. Synthetic files only. */
function acm(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acmReject(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { acm(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
/** A file the content sniffer takes for MP3: an ID3 tag, then MPEG frames. */
function acmMp3(int $seed = 0): string
{
    return "ID3\x04\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00" . chr($seed) . str_repeat("\x00", 413), 6);
}
$file = tempnam(sys_get_temp_dir(), 'acm') . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$actor = 'user:1';

// Names: exact grammar, case folded, nothing else.
$s = academyMediaSlotFromName('fnd-aqd-01-ar.MP3');
acm($s !== null && $s['id'] === 'FND-AQD-01-AR.mp3' && $s['type'] === 'audio' && $s['language'] === 'ar', 'name folds case');
acm(academyMediaSlotFromName('FND-AQD-01-EN.mp4')['type'] === 'video', 'mp4 is video');
foreach (['FND-AQD-01.mp3', 'FND-AQD-01-AR.wav', 'FND-AQD-1-AR.mp3', '../FND-AQD-01-AR.mp3', 'x/FND-AQD-01-AR.mp3', 'FND-ZZZ-01-AR.mp3', 'FND-AQD-01-AR.mp3.exe', "FND-AQD-01-AR.mp3\n"] as $bad) {
    acm(academyMediaSlotFromName($bad) === null, "rejects {$bad}");
}

// Slots come from the import package.
academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 't',
    'items' => [['kind' => 'lesson', 'body' => ['id' => 'FND-AQD-01', 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]]]],
    'media' => [['lessonId' => 'FND-AQD-01', 'language' => 'ar', 'type' => 'audio'], ['lessonId' => 'FND-AQD-01', 'language' => 'en', 'type' => 'audio'], ['lessonId' => 'FND-AQD-01', 'language' => 'en', 'type' => 'video']]], $actor, true);

// Disk check: refuses when the reserve would be eaten, accepts otherwise.
acmReject(fn () => academyMediaDiskCheck(sys_get_temp_dir(), 1000, 100.0), 'المساحة الحرة');
academyMediaDiskCheck(sys_get_temp_dir(), 1000, (float) (ACADEMY_MEDIA_RESERVE_BYTES + 5000));

// Chunked upload: start, out-of-order and oversize chunks refused, finish verifies.
$data = acmMp3(1);
$hash = hash('sha256', $data);
acmReject(fn () => academyMediaUploadStart($db, $actor, 'FND-AQD-09-AR.mp3', strlen($data), $hash), 'لا توجد خانة');
acmReject(fn () => academyMediaUploadStart($db, $actor, 'FND-AQD-01-AR.mp3', 10, $hash), 'حجم');
acmReject(fn () => academyMediaUploadStart($db, $actor, 'FND-AQD-01-AR.mp3', strlen($data), 'zz'), 'بصمة');
$up = academyMediaUploadStart($db, $actor, 'FND-AQD-01-AR.mp3', strlen($data), $hash);
$half = intdiv(strlen($data), 2);
acmReject(fn () => academyMediaUploadChunk($db, $actor, $up['uploadId'], 5, substr($data, 0, $half)), 'ترتيب');
acmReject(fn () => academyMediaUploadChunk($db, 'user:2', $up['uploadId'], 0, substr($data, 0, $half)), 'غير موجود');
acmReject(fn () => academyMediaUploadFinish($db, $actor, $up['uploadId']), 'غير مكتمل');
acm(academyMediaUploadChunk($db, $actor, $up['uploadId'], 0, substr($data, 0, $half))['received'] === $half, 'first chunk');
acmReject(fn () => academyMediaUploadChunk($db, $actor, $up['uploadId'], 0, substr($data, 0, $half)), 'ترتيب'); // a repeated chunk is not appended twice
acmReject(fn () => academyMediaUploadChunk($db, $actor, $up['uploadId'], $half, $data . 'x'), 'تتجاوز');
acm(academyMediaUploadChunk($db, $actor, $up['uploadId'], $half, substr($data, $half))['remaining'] === 0, 'second chunk');
$done = academyMediaUploadFinish($db, $actor, $up['uploadId'], 95);
$slot = academyMediaSlot($db, 'FND-AQD-01-AR.mp3');
acm($slot['status'] === 'ready' && $slot['sha256'] === $hash && (int) $slot['bytes'] === strlen($data) && (int) $slot['duration_seconds'] === 95, 'slot filled');
acm(is_file($dir . '/media/' . $done['file']) && (fileperms($dir . '/media/' . $done['file']) & 0777) === 0600 && !is_file($dir . "/media/upload-{$up['uploadId']}.part"), 'stored privately, session file gone');
acm((int) $db->query('SELECT COUNT(*) FROM academy_media_uploads')->fetchColumn() === 0, 'session closed');

// A wrong checksum, or content that is not the slot's type, is refused and cleaned up.
$bad = academyMediaUploadStart($db, $actor, 'FND-AQD-01-EN.mp3', strlen($data), str_repeat('a', 64));
academyMediaUploadChunk($db, $actor, $bad['uploadId'], 0, $data);
acmReject(fn () => academyMediaUploadFinish($db, $actor, $bad['uploadId']), 'بصمة');
acm(!is_file($dir . "/media/upload-{$bad['uploadId']}.part") && academyMediaSlot($db, 'FND-AQD-01-EN.mp3')['status'] === 'missing', 'bad upload leaves nothing');
$text = str_repeat('not media ', 200);
$fake = academyMediaUploadStart($db, $actor, 'FND-AQD-01-EN.mp3', strlen($text), hash('sha256', $text));
academyMediaUploadChunk($db, $actor, $fake['uploadId'], 0, $text);
acmReject(fn () => academyMediaUploadFinish($db, $actor, $fake['uploadId']), 'محتوى');
acm(academyMediaSlot($db, 'FND-AQD-01-EN.mp3')['file'] === null, 'fake mp3 refused by content, not by name');

// Restarting a slot's upload replaces the earlier attempt.
$a = academyMediaUploadStart($db, $actor, 'FND-AQD-01-EN.mp3', strlen($data), $hash);
$b = academyMediaUploadStart($db, $actor, 'FND-AQD-01-EN.mp3', strlen($data), $hash);
acm(!is_file($dir . "/media/upload-{$a['uploadId']}.part") && is_file($dir . "/media/upload-{$b['uploadId']}.part"), 'one open upload per slot');
academyMediaDropUpload($db, $b['uploadId']);

// Folder import: matches fill slots, the rest are queued; a preview changes nothing.
$stage = $dir . '/stage';
mkdir($stage, 0700, true);
file_put_contents($stage . '/FND-AQD-01-EN.mp3', acmMp3(2));
file_put_contents($stage . '/fnd-aqd-01-ar.mp3', acmMp3(1));      // same content as the slot already holds
file_put_contents($stage . '/FND-AQD-77-AR.mp3', acmMp3(3));      // no such lesson
file_put_contents($stage . '/lesson one.mp3', acmMp3(4));         // no slot name
file_put_contents($stage . '/FND-AQD-01-EN.MP4', acmMp3(5));      // a different slot name, but audio inside: rejected
$preview = academyMediaImportFolder($db, $actor, $stage, false);
acm($preview['attached'] === 1 && $preview['duplicate'] === 1 && $preview['unmatched'] === 2 && $preview['rejected'] === 1 && $preview['committed'] === false, 'preview report ' . json_encode($preview));
acm(academyMediaSlot($db, 'FND-AQD-01-EN.mp3')['file'] === null && count(academyMediaUnmatched($db)) === 0, 'preview writes nothing');
$run = academyMediaImportFolder($db, $actor, $stage, true);
acm(academyMediaSlot($db, 'FND-AQD-01-EN.mp3')['status'] === 'ready' && count(academyMediaUnmatched($db)) === 2, 'commit fills and queues');
acm(count(glob($stage . '/*')) === 5, 'staged files are left in place');
acm(in_array('FND-AQD-01-EN.mp3', array_column(array_filter($run['items'], fn ($i) => $i['outcome'] === 'attached'), 'name'), true), 'report names the attached file');
$queue = academyMediaUnmatched($db);
academyMediaDismissUnmatched($db, (int) $queue[0]['id']);
acm(count(academyMediaUnmatched($db)) === 1, 'dismiss');

// Two files claiming one slot are both held back.
$stage2 = $dir . '/stage2';
mkdir($stage2, 0700, true);
file_put_contents($stage2 . '/FND-AQD-01-AR.mp3', acmMp3(7));
file_put_contents($stage2 . '/fnd-aqd-01-ar.MP3', acmMp3(8));
$amb = academyMediaImportFolder($db, $actor, $stage2, true);
acm($amb['ambiguous'] === 2 && $amb['attached'] === 0, 'ambiguous files attach nothing');
acm(academyMediaSlot($db, 'FND-AQD-01-AR.mp3')['sha256'] === $hash, 'slot untouched by ambiguous claim');

// Same content under another slot is reported as a duplicate of it.
$stage3 = $dir . '/stage3';
mkdir($stage3, 0700, true);
$db->exec("INSERT INTO academy_media(id, lesson_id, language, type, status, updated_at) VALUES ('FND-AQD-02-AR.mp3','FND-AQD-02','ar','audio','missing',1)");
file_put_contents($stage3 . '/FND-AQD-02-AR.mp3', acmMp3(1));
$dupe = academyMediaImportFolder($db, $actor, $stage3, true);
acm($dupe['attached'] === 1, 'content copied to a second slot is allowed but visible');
acm($db->query("SELECT COUNT(*) FROM academy_media WHERE sha256 = '{$hash}'")->fetchColumn() == 2, 'both slots carry the hash');
acmReject(fn () => academyMediaImportFolder($db, $actor, $dir . '/nope', true), 'غير موجود');

// Disk report: replaced files stay on disk and show as unreferenced.
$rep = academyMediaStorageReport($db);
acm($rep['bytes'] > 0 && count($rep['orphans']) === 0, 'no orphans yet');
academyMediaImportFolder($db, $actor, $stage, true); // EN slot gets a new file? same hash => duplicate, nothing new
acm(count(academyMediaStorageReport($db)['orphans']) === 0, 'duplicate content makes no new file');
file_put_contents($stage . '/FND-AQD-01-EN.mp3', acmMp3(9));
academyMediaImportFolder($db, $actor, $stage, true);
acm(count(academyMediaStorageReport($db)['orphans']) === 1, 'replaced file is kept and reported, not deleted');

// Publication: a draft lesson's media is neither in the feed nor servable.
acm(academyMediaServable($db, 'FND-AQD-01-AR.mp3') === null, 'draft lesson: not servable');
foreach (academyRequiredRoles($db, 'lesson', 'FND-AQD-01') as $role) {
    $item = academyItem($db, 'lesson', 'FND-AQD-01');
    academyReviewRecord($db, $owner, 'lesson', 'FND-AQD-01', (int) $item['revision'], (string) $item['content_hash'], $role, 'approve', 'Named Reviewer', 'Qualification');
}
acm(in_array('media', academyRequiredRoles($db, 'lesson', 'FND-AQD-01'), true), 'a lesson with a file needs a media review');
academyPublish($db, $owner, 'lesson', 'FND-AQD-01', (int) academyItem($db, 'lesson', 'FND-AQD-01')['revision']);
$served = academyMediaServable($db, 'FND-AQD-01-AR.mp3');
acm($served !== null && $served['type'] === 'audio' && $served['bytes'] === strlen($data), 'published lesson: servable');
acm(academyMediaServable($db, 'FND-AQD-02-AR.mp3') === null, 'unpublished lesson: not servable');
acm(academyMediaServable($db, '../FND-AQD-01-AR.mp3') === null && academyMediaServable($db, 'fnd-aqd-01-ar.mp3') === null, 'only the canonical slot id is accepted');

$feed = [];
foreach (academyFeedSections($db) as [$path, $content]) $feed[implode('/', $path)] = $content;
$entry = $feed['lessons/FND/AQD']['FND-AQD-01'];
$ids = array_column($entry['media'], 'id');
acm($ids === ['FND-AQD-01-AR.mp3', 'FND-AQD-01-EN.mp3'], 'feed lists the ready slots');
acm(!str_contains(json_encode($entry['media']), 'Academy-') && !str_contains(json_encode($entry['media']), '"file"'), 'feed never names the private file');
acm($entry['media'][0]['sha256'] === $hash && $entry['media'][0]['durationSeconds'] === 95, 'feed carries size facts');

// Withdrawing the lesson takes the media off the feed and the endpoint.
academyWithdraw($db, $owner, 'lesson', 'FND-AQD-01', 'test');
acm(academyMediaServable($db, 'FND-AQD-01-AR.mp3') === null, 'withdrawn: not servable');

// A file that vanished or changed size on disk is not served.
$db->exec("UPDATE academy_items SET status='published', published_revision = revision WHERE kind='lesson' AND id='FND-AQD-01'");
acm(academyMediaServable($db, 'FND-AQD-01-AR.mp3') !== null, 'republished state');
file_put_contents($dir . '/media/' . academyMediaSlot($db, 'FND-AQD-01-AR.mp3')['file'], 'short', FILE_APPEND);
acm(academyMediaServable($db, 'FND-AQD-01-AR.mp3') === null, 'size drift: not servable');

// Dashboard action: scans the staging folder; without the confirmation box it only previews.
mkdir($dir . '/dashboard-stage', 0700, true);
file_put_contents($dir . '/dashboard-stage/FND-AQD-02-AR.mp3', acmMp3(40));
file_put_contents($dir . '/dashboard-stage/random.mp3', acmMp3(41));
$_POST = [];
$notice = academyAdminChange($db, $owner, 'academy_media_scan');
acm(str_contains($notice, 'معاينة فقط') && academyMediaSlot($db, 'FND-AQD-02-AR.mp3')['sha256'] === $hash, 'dashboard preview changes nothing');
$_POST = ['academy_confirm' => 'yes'];
$notice = academyAdminChange($db, $owner, 'academy_media_scan');
acm(str_contains($notice, 'رُبط 1') && str_contains($notice, 'لم يُعتمد أو يُنشر'), 'dashboard commit reports and never publishes');
foreach (['academy_media_start', 'academy_media_chunk', 'academy_media_finish', 'academy_media_scan', 'academy_media_dismiss'] as $action) {
    acm(isset(ACTION_ROLES[$action]) && !in_array('viewer', ACTION_ROLES[$action], true), "{$action} has roles");
}

// Quota: stored media plus open uploads plus the incoming file may not pass it; a replacement frees its own file.
acm(academyMediaQuota() === ACADEMY_MEDIA_QUOTA_DEFAULT, 'default quota');
academyMediaQuotaCheck($db, 1024);
acmReject(fn () => academyMediaQuotaCheck($db, ACADEMY_MEDIA_QUOTA_DEFAULT + 1), 'حصة');
$db->exec("UPDATE academy_media SET bytes = " . (ACADEMY_MEDIA_QUOTA_DEFAULT - 1000) . ", file = 'Academy-" . str_repeat('a', 32) . ".mp3' WHERE id = 'FND-AQD-01-AR.mp3'");
acmReject(fn () => academyMediaQuotaCheck($db, 2000), 'حصة');
academyMediaQuotaCheck($db, 2000, 'FND-AQD-01-AR.mp3'); // replacing the big file frees its space
acmReject(fn () => academyMediaUploadStart($db, $actor, 'FND-AQD-01-EN.mp3', 5000, str_repeat('b', 64)), 'حصة');

echo "Academy media tests passed\n";
