<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/sections.php';
require __DIR__ . '/../admin/library-media.php';
require __DIR__ . '/../admin/agent.php';
require __DIR__ . '/../admin/storage.php';

/*
 * Media versions with the real FND-AQD-01 layout (names only; synthetic bytes): 2 MP3, 8 MP4 (plain, illustrated,
 * illustrated v2, illustrated v3 per language) and 2 SRT inside "03 - Voiceover AR" / "04 - Voiceover EN".
 */
$tmp = sys_get_temp_dir() . '/acmv-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
define('ACADEMY_MEDIA_DIR', $tmp . '/media');
function amv(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite:' . $tmp . '/db.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);

// --- synthetic media ---
// MP3: ID3 tag, then a Xing frame announcing 1000 frames (1000 * 1152 / 44100 = 26 s), then a few real frames.
function amvMp3(int $seed, bool $xing = true): string
{
    $frame = static function (string $payload): string { return "\xFF\xFB\x90\x00" . str_pad($payload, 413, "\x00"); }; // 417 bytes, 128 kbps
    $out = "ID3\x04\x00\x00\x00\x00\x00\x00";
    if ($xing) $out .= $frame(str_repeat("\x00", 32) . 'Xing' . pack('N', 1) . pack('N', 1000));
    for ($i = 0; $i < 8; $i++) $out .= $frame(chr($seed) . chr($i));
    return $out;
}
// MP4: ftyp, a large mdat, then moov/mvhd at the end (as many encoders write it). Duration = 9000 / 600 = 15 s.
function amvMp4(int $bytes, int $seed, int $duration = 9000, int $scale = 600): string
{
    $ftyp = pack('N', 24) . 'ftyp' . 'isom' . pack('N', 512) . 'isom' . 'mp41';
    $mvhd = pack('N', 108) . 'mvhd' . "\x00\x00\x00\x00" . pack('N', 0) . pack('N', 0) . pack('N', $scale) . pack('N', $duration) . str_repeat("\x00", 80);
    $moov = pack('N', 8 + strlen($mvhd)) . 'moov' . $mvhd;
    $body = max(16, $bytes - strlen($ftyp) - strlen($moov) - 8);
    return $ftyp . pack('N', 8 + $body) . 'mdat' . str_repeat(chr($seed), $body) . $moov;
}
$srt = static fn (string $lang): string => "1\r\n00:00:00,000 --> 00:00:02,500\r\n" . ($lang === 'AR' ? 'بسم الله' : 'In the name of Allah') . "\r\n\r\n2\r\n00:00:02,600 --> 00:01:05,250\r\nline two\r\nsecond line\r\n";

$files = [
    'MP3AR00000001' => ['03 - Voiceover AR', 'FND-AQD-01_AR.mp3', 'audio/mpeg', amvMp3(1)],
    'MP3EN00000001' => ['04 - Voiceover EN', 'FND-AQD-01_EN.mp3', 'audio/mpeg', amvMp3(2, false)],
    'SRTAR00000001' => ['03 - Voiceover AR', 'FND-AQD-01_AR.srt', 'application/octet-stream', $srt('AR')],
    'SRTEN00000001' => ['04 - Voiceover EN', 'FND-AQD-01_EN.srt', 'application/octet-stream', $srt('EN')],
];
$n = 0;
foreach (['AR', 'EN'] as $lang) {
    foreach (['' => 1, '_illustrated' => 2, '_illustrated_v2' => 3, '_illustrated_v3' => 4] as $suffix => $seed) {
        $files['MP4' . $lang . str_pad((string) ++$n, 8, '0', STR_PAD_LEFT)] = [$lang === 'AR' ? '03 - Voiceover AR' : '04 - Voiceover EN', "FND-AQD-01_{$lang}{$suffix}.mp4", 'video/mp4', amvMp4(1_200_000 + $seed * 1000, $seed)];
    }
}
$tree = ['LESSONROOT001' => [
    ['id' => 'FOLDERAR00001', 'name' => '03 - Voiceover AR', 'mimeType' => ACADEMY_DRIVE_FOLDER_MIME],
    ['id' => 'FOLDEREN00001', 'name' => '04 - Voiceover EN', 'mimeType' => ACADEMY_DRIVE_FOLDER_MIME],
]];
$blobs = [];
foreach ($files as $id => [$folder, $name, $mime, $bytes]) {
    $tree[$folder === '03 - Voiceover AR' ? 'FOLDERAR00001' : 'FOLDEREN00001'][] = ['id' => $id, 'name' => $name, 'mimeType' => $mime, 'modifiedTime' => '2026-12-04T15:24:45Z', 'version' => '1', 'size' => (string) strlen($bytes)];
    $blobs[$id] = $bytes;
}
$drive = new AcademyFakeDrive($tree, [], $blobs);
$scan = static function () use ($db, $drive): array {
    $job = academyDriveScanStart($db, 'LESSONROOT001', 'user:1');
    do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
    return $j;
};
$j = $scan();
amv($j['counts']['files'] === 12, 'scan saw 12 media files');
$parts = academyDriveSummary($db);
amv(array_sum($parts['media'] ?? []) === 10 && array_sum($parts['subtitle'] ?? []) === 2 && !isset($parts['other']), 'classified: 10 media + 2 subtitles, nothing in other ' . json_encode($parts));
amv(academyDriveInventory($db, ['lesson' => 'FND-AQD-01'])['total'] === 12, 'all twelve linked to FND-AQD-01 (underscore names)');

// --- sync: 12 distinct media ids, no conflict, nothing unmatched ---
$sync = academyMediaVariantsSync($db, ['lessons' => ['FND-AQD-01']]);
amv($sync['variants'] === 12 && $sync['discovered'] === 12 && $sync['conflicts'] === [] && $sync['unmatched'] === [], 'sync ' . json_encode($sync));
amv(academyMediaVariant($db, 'FND-AQD-01.EN.video.illustrated.v3')['original_name'] === 'FND-AQD-01_EN_illustrated_v3.mp4', 'original name kept');
amv(academyMediaVariant($db, 'FND-AQD-01.AR.video.plain.v1') !== null && academyMediaVariant($db, 'FND-AQD-01.AR.video.illustrated.v1') !== null
    && academyMediaVariant($db, 'FND-AQD-01.AR.video.illustrated.v2') !== null, 'plain and illustrated versions kept apart');

// Dry run downloads nothing.
$calls = $drive->calls;
$dry = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-01'], 'dryRun' => true]);
amv($dry['imported'] === 12 && $drive->calls === $calls && glob(ACADEMY_MEDIA_DIR . '/variants/V-*') === [], 'dry run lists twelve, writes nothing');

// --- resumable download: 1 MiB per call, one transient failure on the way ---
$drive->fail['blob:MP4AR00000001'] = 1;
$noSleep = static function (float $s): void {};
$rounds = 0;
do {
    $r = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-01'], 'maxBytes' => 1024 * 1024], $noSleep);
    $rounds++;
} while ($r['remaining'] > 0 && $rounds < 40);
amv($r['remaining'] === 0 && $rounds > 8, "resumed over {$rounds} calls");
$ready = (int) $db->query("SELECT COUNT(*) FROM academy_media_variants WHERE status = 'ready'")->fetchColumn();
amv($ready === 12, "all twelve verified ({$ready})");
amv(glob(ACADEMY_MEDIA_DIR . '/variants/.part-*') === [], 'no partial files left');

// Facts read from the files.
$ar = academyMediaVariant($db, 'FND-AQD-01.AR.audio.plain.v1');
amv((int) $ar['duration_seconds'] === 26 && $ar['sha256'] === hash('sha256', $blobs['MP3AR00000001']), 'MP3 duration from the Xing frame count, checksum');
amv((int) academyMediaVariant($db, 'FND-AQD-01.EN.audio.plain.v1')['duration_seconds'] >= 1, 'MP3 duration by walking frames');
$v3 = academyMediaVariant($db, 'FND-AQD-01.AR.video.illustrated.v3');
amv((int) $v3['duration_seconds'] === 15 && (int) $v3['bytes'] === strlen($blobs['MP4AR00000004']), 'MP4 duration from moov/mvhd at the end of the file');
$sub = academyMediaVariant($db, 'FND-AQD-01.AR.subtitle.plain.v1');
amv($sub['mime'] === 'text/vtt' && (int) $sub['duration_seconds'] === 66, 'SRT parsed, converted to VTT, duration from the last cue');
$vtt = (string) file_get_contents(ACADEMY_MEDIA_DIR . '/' . $sub['path']);
amv(str_starts_with($vtt, "WEBVTT\n") && str_contains($vtt, '00:00:02.600 --> 00:01:05.250') && str_contains($vtt, 'بسم الله') && str_contains($vtt, "line two\nsecond line"), 'VTT keeps the text and line breaks');

// --- activation: the only candidate is used; several versions wait for a choice ---
amv(academyMediaSlot($db, 'FND-AQD-01-AR.mp3')['status'] === 'ready' && academyMediaSlot($db, 'FND-AQD-01-EN.mp3')['status'] === 'ready', 'single audio file activated');
amv(academyMediaSlot($db, 'FND-AQD-01-AR.vtt')['status'] === 'ready', 'single subtitle activated');
amv(academyMediaSlot($db, 'FND-AQD-01-AR.mp4') === null, 'no video chosen automatically (four versions)');
$list = academyMediaVariantsList($db, ['lessons' => ['FND-AQD-01']]);
$video = array_values(array_filter($list['slots'], fn ($s) => $s['type'] === 'video' && $s['lang'] === 'AR'))[0];
amv($video['state'] === 'choice_required' && count($video['candidates']) === 4 && $list['counts']['choiceRequired'] === 2, 'video slots say a choice is required');
amv(count(array_filter($video['candidates'], fn ($c) => $c['primary'])) === 1, 'the plain file is marked as the primary one');
$sel = academyMediaVariantSelect($db, 'mcp-key:7 grant g-1', 'FND-AQD-01.AR.video.illustrated.v2');
amv($sel['slot'] === 'FND-AQD-01-AR.mp4' && academyMediaSlot($db, 'FND-AQD-01-AR.mp4')['sha256'] === hash('sha256', $blobs['MP4AR00000003']), 'chosen version fills the served slot');
academyMediaVariantSelect($db, 'user:1', 'FND-AQD-01.AR.video.illustrated.v3');
amv((int) $db->query("SELECT COUNT(*) FROM academy_media_variants WHERE lesson_id = 'FND-AQD-01' AND lang = 'AR' AND type = 'video' AND is_active = 1")->fetchColumn() === 1, 'one active version at a time');
amv(academyMediaSlot($db, 'FND-AQD-01-AR.mp4')['sha256'] === hash('sha256', $blobs['MP4AR00000004']), 'switching replaces the slot file');
$log = $db->query("SELECT event, actor FROM academy_media_variant_log WHERE event = 'selected' ORDER BY id")->fetchAll();
amv(count($log) >= 4 && $log[count($log) - 2]['actor'] === 'mcp-key:7 grant g-1', 'every choice is logged with who made it');
try { academyMediaVariantSelect($db, 'user:1', 'FND-AQD-01.AR.video.nope.v1'); amv(false, 'unknown id'); } catch (InvalidArgumentException $e) { amv(true, ''); }

// --- nothing is served before a person publishes the lesson ---
amv(academyMediaServable($db, 'FND-AQD-01-AR.mp4') === null && academyMediaServable($db, 'FND-AQD-01-AR.vtt') === null, 'unpublished lesson: media not served');

// --- re-scan: nothing downloaded again; a changed Drive file is fetched again ---
$scan();
$calls = $drive->calls;
$again = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-01']], $noSleep);
amv($again['unchanged'] === 12 && $again['imported'] === 0 && $drive->calls === $calls, 'second run downloads nothing');
// Reproduce a terminated request after downloading but before slot activation.
$db->exec("UPDATE academy_media_variants SET is_active = 0 WHERE media_id = 'FND-AQD-01.AR.audio.plain.v1'");
$recovered = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-01']], $noSleep);
amv($recovered['activated'] === 1 && $recovered['imported'] === 0 && $drive->calls === $calls, 'ready inactive audio recovers without download');
amv((int) academyMediaVariant($db, 'FND-AQD-01.AR.audio.plain.v1')['is_active'] === 1, 'recovered audio is active');
$tree['FOLDEREN00001'][0]['modifiedTime'] = '2026-12-06T00:00:00Z';
$drive->tree = $tree;
$scan();
$changed = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-01']], $noSleep);
amv($changed['imported'] === 1 && $changed['unchanged'] === 11, 'only the changed file is read again ' . json_encode(array_diff_key($changed, ['items' => 1, 'conflictList' => 1, 'unmatchedList' => 1])));

// --- conflicts and unmatched files are reported, not dropped ---
$tree['FOLDERAR00001'][] = ['id' => 'DUPLICATE0001', 'name' => 'FND-AQD-01_AR_illustrated_v2.mp4', 'mimeType' => 'video/mp4', 'modifiedTime' => '2026-12-06T00:00:00Z', 'version' => '1', 'size' => '2000'];
$tree['LESSONROOT001'][] = ['id' => 'NOLANG0000001', 'name' => 'FND-AQD-01 intro.mp4', 'mimeType' => 'video/mp4', 'modifiedTime' => '2026-12-06T00:00:00Z', 'version' => '1', 'size' => '2000'];
$tree['LESSONROOT001'][] = ['id' => 'NOLESSON00001', 'name' => 'trailer_AR.mp4', 'mimeType' => 'video/mp4', 'modifiedTime' => '2026-12-06T00:00:00Z', 'version' => '1', 'size' => '2000'];
$drive->tree = $tree;
$scan();
$rep = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-01'], 'dryRun' => true]);
amv($rep['conflicts'] === 1 && count($rep['conflictList'][0]['files']) === 2 && $rep['conflictList'][0]['mediaId'] === 'FND-AQD-01.AR.video.illustrated.v2', 'two files for one version: a conflict naming both');
$reasons = array_column($rep['unmatchedList'], 'reason', 'name');
amv(($reasons['FND-AQD-01 intro.mp4'] ?? '') === 'language not found', 'missing language reported with the action to take ' . json_encode($rep['unmatchedList']));
amv(academyMediaVariant($db, 'FND-AQD-01.AR.video.illustrated.v2')['status'] === 'ready', 'a ready version is not thrown away by a later duplicate');

// --- a file whose bytes are not what its name says is rejected, and not retried until it changes ---
$db->exec("DELETE FROM academy_media_variants WHERE media_id = 'FND-AQD-01.AR.video.illustrated.v2'");
$tree['FOLDERAR00001'] = array_values(array_filter($tree['FOLDERAR00001'], fn ($f) => $f['id'] !== 'DUPLICATE0001'));
$tree['FOLDERAR00001'][] = ['id' => 'BADVIDEO00001', 'name' => 'FND-AQD-02_AR.mp4', 'mimeType' => 'video/mp4', 'modifiedTime' => '2026-12-06T00:00:00Z', 'version' => '1', 'size' => '5000'];
$blobs['BADVIDEO00001'] = str_repeat('not a video ', 416) . 'xxxxxxxx';
$drive->tree = $tree;
$drive->blobs = $blobs;
$scan();
$bad = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-02']], $noSleep);
amv($bad['rejected'] === 1 && str_contains($bad['items'][0]['detail'], 'not video'), 'content check rejects ' . json_encode($bad['items']));
$calls = $drive->calls;
$bad2 = academyMediaVariantsImport($db, $drive, 'user:1', ['lessons' => ['FND-AQD-02']], $noSleep);
amv($bad2['rejected'] === 1 && $drive->calls === $calls, 'a rejected file is not downloaded again on its own');

// --- subtitles and durations: pure functions ---
amv(academySubtitleParse("WEBVTT\n\n00:01.000 --> 00:02.000\nhi\n") === [['start' => 1.0, 'end' => 2.0, 'text' => 'hi']], 'VTT input with mm:ss times');
amv(academySubtitleParse('no cues here') === [], 'text without cues');
amv(academyMp4Duration(__FILE__) === null && academyMp3Duration(__FILE__) === null, 'non-media files have no duration');
$bytes = academyMediaBytesUsed($db);
amv($bytes > 8_000_000 && $bytes < 10_000_000, 'storage counts each file once (slot files are links): ' . $bytes);


// --- MCP tools: variants, choosing the active version (confirmation or a grant), subtitles, images, errors, grants ---
$GLOBALS['academy_drive_client'] = $drive;
$key = ['id' => 7];
$mcp = static fn (string $tool, array $args): array => academyDriveAgentCall($db, $key, $tool, $args);
$names = array_column(academyDriveAgentTools(), 'name');
foreach (['academy_drive_reclassify', 'academy_grant_status', 'academy_media_variants', 'academy_media_select_active', 'academy_subtitles_status', 'academy_images_status',
    'academy_error_report', 'academy_bulk_import_preview', 'academy_bulk_import_commit', 'academy_complete_missing', 'academy_exams_status', 'academy_exam_extract', 'academy_exam_import'] as $t) {
    amv(in_array($t, $names, true), "tool {$t} listed");
}
amv(preg_grep('/publish|approve|grant_create|revoke/', $names) === [], 'no MCP tool publishes, approves or makes grants');
$v = $mcp('academy_media_variants', ['lessons' => ['FND-AQD-01'], 'type' => 'video']);
amv($v['total'] === 2 && count($v['slots'][1]['candidates']) === 4 && !str_contains(json_encode($v), '"path"'), 'variants listed without storage paths');
$target = 'FND-AQD-01.EN.video.illustrated.v2';
try { $mcp('academy_media_select_active', ['mediaId' => $target]); amv(false, 'choice without confirmation'); } catch (AgentError $e) { amv(str_contains($e->getMessage(), 'confirmation'), 'choice needs confirmation or a grant'); }
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$gin = ['label' => 'Media choice', 'folders' => ['LESSONROOT001'], 'levels' => ['FND'], 'kinds' => ['article'], 'allowCreate' => true, 'keyId' => 7, 'days' => 1];
$plain = academyGrantCreate($db, $owner, $gin + ['allowMedia' => true]);
try { $mcp('academy_media_select_active', ['mediaId' => $target, 'grantId' => $plain]); amv(false, 'grant without media choice'); }
catch (AgentError $e) { amv(str_contains($e->getMessage(), 'choosing the active media version'), 'grant must allow the choice: ' . $e->getMessage()); }
$wrongLevel = academyGrantCreate($db, $owner, ['levels' => ['INT']] + $gin + ['allowMediaSelect' => true]);
try { $mcp('academy_media_select_active', ['mediaId' => $target, 'grantId' => $wrongLevel]); amv(false, 'level'); } catch (AgentError $e) { amv(str_contains($e->getMessage(), 'outside the allowed levels'), 'level checked'); }
$choose = academyGrantCreate($db, $owner, $gin + ['allowMediaSelect' => true]);
$r = $mcp('academy_media_select_active', ['mediaId' => $target, 'grantId' => $choose]);
amv($r['active'] === true && $r['slot'] === 'FND-AQD-01-EN.mp4' && $r['published'] === false && str_contains($r['selectedBy'], $choose), 'grant-bound choice fills the slot');
$r = $mcp('academy_media_select_active', ['mediaId' => 'FND-AQD-01.EN.video.plain.v1', 'ownerConfirmed' => true]);
amv($r['active'] === true, 'owner-confirmed choice');
$gs = $mcp('academy_grant_status', []);
amv($gs['active'] === 3 && $gs['grants'][0]['allows']['publish'] === false && $gs['grants'][0]['allows']['force'] === false, 'grant status read-only view');
$other = academyGrantCreate($db, $owner, ['keyId' => 8] + $gin);
amv(!in_array($other, array_column($mcp('academy_grant_status', [])['grants'], 'grantId'), true), 'grants of another key are not shown');
$sub = $mcp('academy_subtitles_status', ['prefix' => 'FND-AQD-01']);
amv($sub['total'] === 2 && $sub['withoutSubtitles'] === 0, 'subtitles status ' . json_encode(array_diff_key($sub, ['subtitles' => 1])));
$img = $mcp('academy_images_status', []);
amv(isset($img['images'], $img['withoutAltTextSource']), 'images status');
$err = $mcp('academy_error_report', []);
$cats = array_count_values(array_column($err['rows'], 'category'));
amv(($cats['media'] ?? 0) >= 2 && ($cats['classification'] ?? 0) >= 1 && $err['counts']['media'] >= 2, 'error report ' . json_encode($err['counts']));
amv(in_array('trailer_AR.mp4', array_column($err['rows'], 'file'), true) && in_array('FND-AQD-01 intro.mp4', array_column($err['rows'], 'file'), true), 'unplaced media named in the report');
$only = $mcp('academy_error_report', ['category' => 'media', 'limit' => 1]);
amv(count($only['rows']) === 1 && $only['total'] === $err['counts']['media'], 'error report filter and paging');
$csv = academyErrorReportCsv($db);
amv(str_starts_with($csv, "\xEF\xBB\xBFcategory,") && substr_count($csv, "\n") === $err['total'] + 1, 'CSV export');
$rc = $mcp('academy_drive_reclassify', ['prefix' => 'FND']);
amv($rc['checked'] > 0 && $rc['changed'] === 0 && $rc['published'] === false, 'reclassify is stable on classified files');

// Storage recovery: old rejected records, excluded versions, scoped filtering and safe capacity deferral.
$tree['FOLDERAR00001'][] = ['id' => 'EXCLUDED00001', 'name' => "DON'T USE - FND-AQD-03_AR.mp3", 'mimeType' => 'audio/mpeg', 'modifiedTime' => '2026-12-07T00:00:00Z', 'version' => '1', 'size' => (string) strlen(amvMp3(7))];
$tree['FOLDERAR00001'][] = ['id' => 'RETRYMP300001', 'name' => 'FND-AQD-03_AR_v2.mp3', 'mimeType' => 'audio/mpeg', 'modifiedTime' => '2026-12-07T00:00:00Z', 'version' => '1', 'size' => (string) strlen(amvMp3(8))];
$tree['FOLDERAR00001'][] = ['id' => 'RETRYSRT00001', 'name' => 'FND-AQD-03_AR_v2.srt', 'mimeType' => 'application/octet-stream', 'modifiedTime' => '2026-12-07T00:00:00Z', 'version' => '1', 'size' => (string) strlen($srt('AR'))];
$drive->tree = $tree;
$drive->blobs = $blobs + ['EXCLUDED00001' => amvMp3(7), 'RETRYMP300001' => amvMp3(8), 'RETRYSRT00001' => $srt('AR')];
$scan();
$scope = ['lessons' => ['FND-AQD-03'], 'types' => ['audio']];
$preview = $mcp('academy_media_import_from_drive', $scope + ['dryRun' => true]);
amv($preview['attached'] === 1 && $preview['excluded'] === 1 && count($preview['items']) === 2, 'filtered preview excludes producer version');
$id = 'FND-AQD-03.AR.audio.plain.v2';
$activeBefore = academyMediaSlot($db, 'FND-AQD-01-AR.mp3');
$existingPath = ACADEMY_MEDIA_DIR . '/' . $activeBefore['file'];
$db->prepare("UPDATE academy_media_variants SET status='rejected', error='old quota error' WHERE media_id=?")->execute([$id]);
$skip = $mcp('academy_media_import_from_drive', $scope + ['dryRun' => true]);
amv($skip['rejected'] === 1 && $skip['attached'] === 0, 'rejected requires explicit retry');
$retryPreview = $mcp('academy_media_import_from_drive', $scope + ['dryRun' => true, 'retry' => true]);
amv($retryPreview['attached'] === 1, 'retry is passed through MCP preview');
putenv('ACADEMY_MEDIA_QUOTA_BYTES=' . academyMediaBytesUsed($db));
$blocked = $mcp('academy_media_import_from_drive', $scope + ['dryRun' => false, 'retry' => true, 'ownerConfirmed' => true]);
amv($blocked['blocked'] === 1 && $blocked['remaining'] === 1 && $blocked['capacityError'] !== null && $blocked['rejected'] === 0, 'capacity stops retry without poisoning queue');
amv(academyMediaVariant($db, $id)['error'] === 'old quota error', 'previous rejection unchanged on capacity failure');
putenv('ACADEMY_MEDIA_QUOTA_BYTES');
$done = $mcp('academy_media_import_from_drive', $scope + ['dryRun' => false, 'retry' => true, 'ownerConfirmed' => true]);
amv($done['attached'] === 1 && $done['activated'] === 1 && $done['remaining'] === 0, 'explicit retry activates only eligible audio');
amv(academyMediaSlot($db, 'FND-AQD-03-AR.mp3')['sha256'] === hash('sha256', amvMp3(8)), 'correct version served');
amv(academyMediaSlot($db, 'FND-AQD-03-AR.vtt') === null, 'audio filter leaves subtitles alone');
amv(academyMediaSlot($db, 'FND-AQD-01-AR.mp3') === $activeBefore && is_file($existingPath), 'existing active record and file preserved');
$again = $mcp('academy_media_import_from_drive', $scope + ['dryRun' => false, 'retry' => true, 'ownerConfirmed' => true]);
amv($again['attached'] === 0 && $again['unchanged'] === 1, 'retry is idempotent on ready media');
$excluded = $db->query("SELECT * FROM academy_media_variants WHERE original_name LIKE 'DON%USE%'")->fetch();
amv(is_array($excluded) && $excluded['status'] === 'discovered' && !(int) $excluded['is_active'], 'excluded version retained in inventory');
try { academyMediaVariantSelect($db, 'user:1', $excluded['media_id']); amv(false, 'excluded selection'); }
catch (InvalidArgumentException $e) { amv(str_contains($e->getMessage(), 'DO NOT USE'), 'excluded selection blocked'); }
echo "Academy media variants tests passed\n";
