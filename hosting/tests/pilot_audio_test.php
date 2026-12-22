<?php
declare(strict_types=1);

/*
 * Pilot Review voice notes: private storage, permissions, limits, idempotency,
 * privacy, owner access/removal, statistics and consistency. Synthetic data
 * and an isolated temporary folder only; never touches production storage.
 */

$audioRoot = sys_get_temp_dir() . '/madar-pilot-audio-test-' . bin2hex(random_bytes(4));
define('PILOT_AUDIO_DIR', $audioRoot);

require __DIR__ . '/../admin/catalog.php';
require __DIR__ . '/../admin/lessons-import.php';
require __DIR__ . '/../admin/pilot-review.php';

function pa(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function paThrows(callable $work, string $class, ?string $contains = null): void
{
    try { $work(); } catch (Throwable $e) {
        pa($e instanceof $class, 'expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
        if ($contains !== null) pa(str_contains($e->getMessage(), $contains), "expected \"$contains\" in " . $e->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected ' . $class);
}

function paDb(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    catalogTables($db);
    return $db;
}

function paMarkup(string $language, string $extra = ''): string
{
    $practice = JRN_LESSON_PRACTICE[$language === 'ar' ? 0 : 1];
    $summary = JRN_LESSON_SUMMARY[$language === 'ar' ? 0 : 1];
    return implode("\n", ["@title Placeholder title $language", "@subtitle Placeholder subtitle", '', "Opening paragraph$extra with a note[^1].", '',
        '::quran 1:1', 'Placeholder verse words', '', "## $practice", '', '- Placeholder step.', '', "## $summary", '', 'Placeholder summary.', '',
        '[^1]: Placeholder source.']);
}

function paLesson(PDO $db, string $session, string $extra = ''): void
{
    $id = "lesson:synthetic-journey:$session";
    $content = [];
    foreach (['ar', 'en'] as $language) {
        $markup = paMarkup($language, $extra);
        $content[$language] = ['title' => "Placeholder title $language", 'subtitle' => 'Placeholder subtitle', 'markup' => $markup,
            'readingMinutes' => 3, 'wordCount' => 40];
    }
    $body = ['lessonId' => $id, 'journeyId' => 'synthetic-journey', 'sessionId' => $session, 'content' => $content,
        'sources' => [['id' => 'pilot-upload', 'kind' => 'pilot_upload', 'reference' => 'test']],
        'composition' => ['lessonId' => $id, 'addedFrom' => 'test', 'addedBy' => 'test']];
    lessonSaveVersion($db, $body, $extra === '' ? 'import' : 'edit', 'test');
}

/** Minimal structural M4A (ftyp/moov/mvhd/trak/mdia/hdlr soun + mdat) for tests. */
function paBox(string $type, string $payload): string
{
    return pack('N', 8 + strlen($payload)) . $type . $payload;
}

function paM4a(int $durationMs = 1500, int $padBytes = 0, string $majorBrand = 'M4A '): string
{
    $timescale = 1000;
    $duration = max(1, (int) round($durationMs * $timescale / 1000));
    $mvhd = pack('N', 0) . pack('N', 0) . pack('N', 0) . pack('N', $timescale) . pack('N', $duration) . str_repeat("\0", 80);
    $hdlr = pack('N', 0) . pack('N', 0) . 'soun' . str_repeat("\0", 12) . "Sound\0";
    $moov = paBox('moov', paBox('mvhd', $mvhd) . paBox('trak', paBox('mdia', paBox('hdlr', $hdlr))));
    $ftyp = paBox('ftyp', $majorBrand . "\0\0\0\0" . $majorBrand . 'mp42isom');
    return $ftyp . $moov . paBox('mdat', str_repeat("\0", $padBytes));
}

function paTempFile(string $name, string $bytes): string
{
    $path = sys_get_temp_dir() . '/madar-audio-fixture-' . bin2hex(random_bytes(4)) . '-' . $name;
    file_put_contents($path, $bytes);
    return $path;
}

function paInput(string $lesson, int $version, string $hash, string $idem, string $notes = ''): array
{
    return ['lessonId' => $lesson, 'version' => $version, 'hash' => $hash, 'idempotencyKey' => $idem, 'notes' => $notes];
}

function paRemoveTree(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = $dir . '/' . $name;
        if (is_dir($path) && !is_link($path)) paRemoveTree($path); else @unlink($path);
    }
    @rmdir($dir);
}

register_shutdown_function(static function () use ($audioRoot): void { paRemoveTree($audioRoot); });

$db = paDb();
paLesson($db, 'S-01');
paLesson($db, 'S-02');
$lessonId = 'lesson:synthetic-journey:S-01';
$secondId = 'lesson:synthetic-journey:S-02';
$hash = lessonVersion($db, $lessonId, 1)['contentHash'];
$secondHash = lessonVersion($db, $secondId, 1)['contentHash'];

$fullKey = pilotKeyCreate($db, 'Tester Full');
$limitedKey = pilotKeyCreate($db, 'Tester Limited', 1);
$otherKey = pilotKeyCreate($db, 'Tester Other');
$person = pilotAuthenticate($db, $fullKey['key']);
$limited = pilotAuthenticate($db, $limitedKey['key']);
$other = pilotAuthenticate($db, $otherKey['key']);
pa($person['role'] === 'tester' && $person['lessonLimit'] === null, 'tester key ready');

// Defaults come from settings and feed advertises the limits to the app.
$settings = pilotAudioSettings($db);
pa($settings['audio_max_duration_seconds'] === 600 && $settings['audio_max_bytes'] === 15728640 && $settings['audio_quota_bytes'] === 1073741824, 'balanced audio defaults');
$feed = pilotPayload($db, $person);
pa($feed['audioLimits']['maxDurationMs'] === 600000 && $feed['audioLimits']['maxBytes'] === 15728640, 'feed carries audio limits');
pilotAudioSaveSettings($db, 30, 5 * 1048576, 50 * 1048576);
pa(pilotAudioSettings($db)['audio_max_bytes'] === 5 * 1048576, 'owner can configure audio limits');
pilotAudioSaveSettings($db, 600, 15728640, 1073741824);
paThrows(static fn () => pilotAudioSaveSettings($db, 0, 1024, 1024), InvalidArgumentException::class);
paThrows(static fn () => pilotAudioSaveSettings($db, 10, 2048, 1024), InvalidArgumentException::class, 'quota');

// Audio-only submission: creates one append-only note review plus one attachment.
$fixture = paTempFile('one.m4a', paM4a(1500, 128));
$stored = pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-voice-0001'), $fixture);
pa($stored['replayed'] === false && $stored['audio']['format'] === 'm4a' && $stored['audio']['mime'] === 'audio/mp4' && $stored['audio']['durationMs'] === 1500, 'voice note stored');
$attachmentId = $stored['audio']['id'];
pa(preg_match(PILOT_AUDIO_ID_PATTERN, $attachmentId) === 1, 'server generated attachment id');
$row = pilotAudioRowById($db, $attachmentId);
pa($row !== null && (int) $row['reviewer_key_id'] === $person['id'] && $row['reviewer_name'] === 'Tester Full' && $row['upload_status'] === 'ready', 'metadata row linked to reviewer key identity');
pa(preg_match('/\Apa_[a-f0-9]{32}\.m4a\z/D', $row['storage_name']) === 1 && str_starts_with($row['storage_name'], $attachmentId), 'storage name is generated');
$path = pilotAudioStoragePath($row['storage_name']);
pa(is_file($path) && str_starts_with(realpath($path) ?: '', realpath($audioRoot) ?: ''), 'file lives in the private audio folder');
pa(!str_contains((string) file_get_contents(__FILE__), (string) file_get_contents($path)), 'no audio data in source');
$reviews = lessonReviews($db, $lessonId, 1);
pa(count($reviews) === 1 && $reviews[0]['decision'] === 'note' && $reviews[0]['notes'] === null && $reviews[0]['reviewer'] === 'Tester Full', 'audio-only review row keeps append-only note');
pa(lessonReviewState($db, $lessonId, 1)[PILOT_STAGE]['decision'] === 'not_started', 'voice note does not count as approval');

// Own payload exposes the audio metadata; another tester gets neither audio URL nor metadata.
$own = pilotLessonPayload($db, lessonList($db)[0], $person);
pa(count($own['reviews']) === 1 && ($own['reviews'][0]['audio']['id'] ?? null) === $attachmentId, 'own voice note metadata is present');
$otherPayload = pilotLessonPayload($db, lessonList($db)[0], $other);
pa($otherPayload['reviews'] === [], 'other tester does not receive an audio-only review');
pa(!str_contains(json_encode($otherPayload), $attachmentId), 'other tester receives no attachment id');

// Combined written + voice note; another tester sees only the written text, never audio metadata.
$fixture2 = paTempFile('two.m4a', paM4a(2100, 256));
$combined = pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-combined-0002', 'A written note with voice'), $fixture2);
$combinedId = $combined['audio']['id'];
pa($combined['lesson']['reviews'] !== [] && $combined['audio']['durationMs'] === 2100, 'combined note stored');
$otherPayload = pilotLessonPayload($db, lessonList($db)[0], $other);
pa(count($otherPayload['reviews']) === 1 && $otherPayload['reviews'][0]['notes'] === 'A written note with voice', 'other tester sees only the written note');
pa(!isset($otherPayload['reviews'][0]['audio']) && !str_contains(json_encode($otherPayload), $combinedId), 'other tester receives no audio metadata for combined note');

// Written-only legacy path still works.
$textOnly = pilotRecordReview($db, $person, ['lessonId' => $lessonId, 'version' => 1, 'hash' => $hash, 'decision' => 'note', 'notes' => 'Text only note']);
pa(count($textOnly['reviews']) === 3 && $textOnly['reviews'][2]['notes'] === 'Text only note', 'written-only note remains supported');

// Idempotency: retry returns the same attachment/review and does not duplicate; mismatched retry is refused.
$reviewCountBefore = (int) $db->query('SELECT COUNT(*) FROM lesson_reviews')->fetchColumn();
$retryFixture = paTempFile('retry.m4a', paM4a(1500, 128));
$replay = pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-voice-0001'), $retryFixture);
pa($replay['replayed'] === true && $replay['audio']['id'] === $attachmentId, 'retry replays the original attachment');
pa((int) $db->query('SELECT COUNT(*) FROM lesson_reviews')->fetchColumn() === $reviewCountBefore, 'retry creates no duplicate review');
pa((int) $db->query('SELECT COUNT(*) FROM pilot_audio_notes')->fetchColumn() === 2, 'retry creates no duplicate attachment');
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-voice-0001', 'different text'), paTempFile('conflict.m4a', paM4a(1500, 128))), PilotAudioError::class, 'idempotency_conflict');

// Assigned lesson limit and content version checks.
paThrows(static fn () => pilotAudioStore($db, $limited, paInput($secondId, 1, $secondHash, 'idem-limit-00001'), paTempFile('limit.m4a', paM4a(1500, 128))), InvalidArgumentException::class, 'not assigned');
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, str_repeat('0', 64), 'idem-badhash-001'), paTempFile('hash.m4a', paM4a(1500, 128))), LogicException::class, 'stale');
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 2, $hash, 'idem-badver-0001'), paTempFile('ver.m4a', paM4a(1500, 128))), LogicException::class, 'stale');
// Forged reviewer identity in input is ignored; identity comes from the authenticated key.
$spoof = pilotAudioStore($db, $other, paInput($secondId, 1, $secondHash, 'idem-spoof-0001') + ['reviewer' => 'Tester Full', 'reviewerName' => 'Tester Full', 'keyId' => $person['id']], paTempFile('spoof.m4a', paM4a(1200, 64)));
$spoofRow = pilotAudioRowById($db, $spoof['audio']['id']);
pa($spoofRow['reviewer_name'] === 'Tester Other' && (int) $spoofRow['reviewer_key_id'] === $other['id'], 'forged client identity ignored');

// Format, duration, size and malicious payload checks.
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-text-00001'), paTempFile('evil.php', "<?php echo 'pwn'; ?>")), PilotAudioError::class, 'invalid_audio');
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-brand-00001'), paTempFile('bad.m4a', paM4a(1500, 128, 'XXXX'))), PilotAudioError::class, 'invalid_audio');
pilotAudioSaveSettings($db, 1, 15728640, 1073741824);
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-long-00001'), paTempFile('long.m4a', paM4a(2500, 128))), PilotAudioError::class, 'duration_too_long');
pilotAudioSaveSettings($db, 600, 1024, 1048576);
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-big-000001'), paTempFile('big.m4a', paM4a(1500, 2048))), PilotAudioError::class, 'too_large');
pilotAudioSaveSettings($db, 600, 2048, 2048);
$quotaFixture = paTempFile('quota.m4a', paM4a(1500, 1500));
// Existing bytes already exceed the small test quota, proving the metadata SUM check.
paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-quota-00001'), $quotaFixture), PilotAudioError::class, 'quota_exceeded');
pilotAudioSaveSettings($db, 600, 15728640, 1073741824);

// DB failure rolls back the review/row and removes the staged file; no orphan attachment.
$db->exec("CREATE TRIGGER fail_review_insert BEFORE INSERT ON lesson_reviews BEGIN SELECT RAISE(ABORT, 'boom'); END");
$beforeRows = (int) $db->query('SELECT COUNT(*) FROM pilot_audio_notes')->fetchColumn();
try {
    paThrows(static fn () => pilotAudioStore($db, $person, paInput($lessonId, 1, $hash, 'idem-dbfail-0001'), paTempFile('dbfail.m4a', paM4a(1500, 128))), PilotAudioError::class, 'storage_error');
} finally {
    $db->exec('DROP TRIGGER fail_review_insert');
}
pa((int) $db->query('SELECT COUNT(*) FROM pilot_audio_notes')->fetchColumn() === $beforeRows, 'failed transaction leaves no attachment row');
pa(count(glob(pilotAudioTempDirectory() . '/*.part') ?: []) === 0, 'failed transaction leaves no staged temporary file');

// Reviewer playback access: own only, still assigned, and key must be active.
$ownAccess = pilotAudioReviewerAccess($db, $attachmentId, $person);
pa($ownAccess !== null && $ownAccess['row']['attachment_id'] === $attachmentId, 'reviewer can access own ready audio');
pa(pilotAudioReviewerAccess($db, $attachmentId, $other) === null, 'another reviewer cannot access the recording');
pa(pilotAudioReviewerAccess($db, $attachmentId, $limited) === null, 'limited key cannot access a lesson outside its slice');
pa(pilotAudioReviewerAccess($db, 'pa_' . str_repeat('0', 32), $person) === null, 'unknown attachment id is refused');
pa(pilotAudioReviewerAccess($db, '../../etc/passwd', $person) === null, 'path traversal style id is refused');
paThrows(static fn () => pilotAudioStoragePath('../library.sqlite3'), InvalidArgumentException::class);

// Owner access and deletion preserve audit history; deleted audio is no longer served.
pa(pilotAudioOwnerAccess($db, $attachmentId) !== null, 'owner can access any ready recording');
$delete = pilotAudioOwnerDelete($db, $attachmentId, 'dashboard:owner');
pa($delete['status'] === 'deleted' && $delete['already'] === false, 'owner deletion marks attachment deleted');
pa(!is_file($path) && pilotAudioOwnerAccess($db, $attachmentId) === null && pilotAudioReviewerAccess($db, $attachmentId, $person) === null, 'deleted file is removed from storage and unavailable');
$deletedRow = pilotAudioRowById($db, $attachmentId);
pa($deletedRow !== null && $deletedRow['upload_status'] === 'deleted' && $deletedRow['deleted_by'] === 'dashboard:owner' && $deletedRow['deleted_at'] !== null, 'deletion keeps metadata row and audit fields');
pa(count(lessonReviews($db, $lessonId, 1)) >= 3, 'deletion keeps the append-only review history');
pa(pilotAudioOwnerDelete($db, $attachmentId, 'dashboard:owner')['already'] === true, 'owner deletion is idempotent');

// Statistics and history filters use metadata, not file reads.
$stats = pilotAudioStats($db);
pa($stats['voice_notes'] === 3, 'voice note count [' . $stats['voice_notes'] . ']');
pa($stats['combined_reviews'] >= 1 && $stats['total_duration_ms'] > 0 && $stats['total_bytes'] > 0 && $stats['deleted_audio'] === 1, 'stats aggregates');
$allHistory = pilotReviewHistory($db, ['review_type' => 'all']);
$voiceOnly = pilotReviewHistory($db, ['review_type' => 'voice']);
$writtenOnly = pilotReviewHistory($db, ['review_type' => 'written']);
$combinedOnly = pilotReviewHistory($db, ['review_type' => 'combined']);
pa(count($allHistory) >= 4 && $writtenOnly !== [] && $combinedOnly !== [] && $voiceOnly !== [], 'review history returns each type');
foreach ($writtenOnly as $item) pa($item['type'] === 'written' && $item['audio'] === null, 'written filter excludes audio');
foreach ($voiceOnly as $item) pa($item['type'] === 'voice' && $item['notes'] === null && $item['audio'] !== null, 'voice filter returns audio-only');
foreach ($combinedOnly as $item) pa($item['type'] === 'combined' && $item['notes'] !== null && $item['audio'] !== null, 'combined filter returns both');
$byReviewer = pilotReviewHistory($db, ['reviewer' => 'Tester Other']);
pa(count($byReviewer) === 1 && $byReviewer[0]['reviewer'] === 'Tester Other', 'reviewer filter');
$byLesson = pilotReviewHistory($db, ['lesson' => $secondId]);
pa(count($byLesson) === 1 && $byLesson[0]['lessonId'] === $secondId, 'lesson filter');
$byVersion = pilotReviewHistory($db, ['version' => 1]);
pa($byVersion !== [], 'version filter');
$byDate = pilotReviewHistory($db, ['date_from' => gmdate('Y-m-d', time() + 2 * 86400)]);
pa($byDate === [], 'future date filter is empty');
$options = pilotReviewFilterOptions($db);
pa(in_array('Tester Full', $options['reviewers'], true) && count($options['lessons']) >= 2, 'filter options');

// Temporary file cleanup and range parser.
$oldPart = pilotAudioTempDirectory() . '/' . bin2hex(random_bytes(16)) . '.part';
file_put_contents($oldPart, 'partial');
touch($oldPart, time() - 7200);
pa(pilotAudioCleanupTemporary(3600) === 1 && !is_file($oldPart), 'abandoned temporary upload is cleaned');
pa(pilotAudioRange('', 100) === [0, 99] && pilotAudioRange('bytes=0-9', 100) === [0, 9] && pilotAudioRange('bytes=90-', 100) === [90, 99] && pilotAudioRange('bytes=-10', 100) === [90, 99], 'range parsing');
pa(pilotAudioRange('bytes=200-300', 100) === null && pilotAudioRange('garbage', 100) === null, 'invalid range refused');

// Revoked key loses access: authentication itself fails, so every reviewer endpoint refuses it.
pilotKeyRevoke($db, $fullKey['id']);
pa(pilotAuthenticate($db, $fullKey['key']) === null, 'revoked key is rejected');
pa(pilotAudioReviewerAccess($db, $combinedId, ['id' => $person['id'], 'name' => $person['name'], 'role' => 'tester', 'lessonLimit' => null]) !== null, 'direct access check is key-independent; HTTP layer requires live authentication');

// Dashboard CSP allows same-origin audio elements and owner route is only after session auth.
$index = (string) file_get_contents(__DIR__ . '/../admin/index.php');
pa(str_contains($index, "media-src 'self'"), 'dashboard CSP allows audio media');
pa(str_contains($index, "pilot-audio-owner") && str_contains($index, "servePilotReviewerAudio"), 'audio routes are wired');

foreach (glob(sys_get_temp_dir() . '/madar-audio-fixture-*') ?: [] as $tmp) @unlink($tmp);
echo "pilot audio tests passed\n";
