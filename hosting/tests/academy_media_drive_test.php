<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/sections.php';
require __DIR__ . '/../admin/library-media.php';
require __DIR__ . '/../admin/agent.php';
require __DIR__ . '/../admin/storage.php';

/* Media from Drive: matching by name, content checks, resume, grants. Fake Drive, synthetic bytes. */
$mdir = sys_get_temp_dir() . '/acm-drive-' . bin2hex(random_bytes(4));
mkdir($mdir, 0700, true);
define('ACADEMY_MEDIA_DIR', $mdir . '/media');
function adi(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/acdb-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$noSleep = static function (float $s): void {};

function adiDoc(array $pairs): array
{
    $body = [];
    foreach ($pairs as [$style, $text]) {
        $body[] = ['paragraph' => ['elements' => [['textRun' => ['content' => $text . "\n"]]], 'paragraphStyle' => ['namedStyleType' => $style]]];
    }
    return ['content' => ['tabs' => [['documentTab' => ['body' => ['content' => $body]]]]]];
}
function adiQuiz(string $l, string $keyOpt = 'O02', bool $passMark = true): array
{
    $n = 'NORMAL_TEXT';
    $rows = [['TITLE', 'اختبار | Quiz'], [$n, "{$l}-QUIZ • ١ سؤال"], ['HEADING_2', '١ • موضوع | Topic'],
        [$n, "{$l}-Q01 • multiple_choice • فهم / comprehension • eligible_for: lesson_quiz"], [$n, 'سؤال؟ | Question?'],
        [$n, 'O01 • أ | A'], [$n, 'O02 • ب | B'], [$n, "المفتاح {$keyOpt}. صواب: لأن | Correct: because"], [$n, 'تصحيح: حاول | Try again: retry'],
        [$n, "الدليل {$l}-E01."]];
    if ($passMark) { $rows[] = ['HEADING_2', 'التصحيح | Scoring']; $rows[] = [$n, 'نقطة للصحيح. النجاح ١ من ١.']; }
    return adiDoc($rows);
}
function adiLesson(string $l): array
{
    $n = 'NORMAL_TEXT';
    return [
        "{$l}-AR" => adiDoc([['TITLE', 'عنوان'], ['HEADING_1', 'قسم'], [$n, 'فقرة عربية.']]),
        "{$l}-EN" => adiDoc([['TITLE', 'Title'], [$n, 'English paragraph.']]),
        "{$l}-QZ" => adiQuiz($l),
        "{$l}-FC" => adiDoc([['TITLE', 'بطاقات'], [$n, "{$l}-R01 • O1 • E01"], [$n, 'سؤال؟ / Question?'], [$n, 'جواب. / Answer.']]),
        "{$l}-AC" => adiDoc([[$n, "{$l}-A01 • مطابقة / Matching"], [$n, 'N1 • أ | A'], [$n, 'D1 • ب | B'], [$n, 'المفتاح | Key: N1 → D1.']]),
        "{$l}-EV" => adiDoc([['HEADING_2', "{$l}-E01 • عنوان | Title"], [$n, 'نص الدليل. https://example.org/x']]),
    ];
}
function adiFile(string $id, string $name, string $mod = '2026-12-03T00:00:00Z'): array
{
    return ['id' => $id, 'name' => $name, 'mimeType' => ACADEMY_DRIVE_DOC_MIME, 'modifiedTime' => $mod, 'version' => '1'];
}
function adiTree(array $lessons): array
{
    $files = [];
    foreach ($lessons as $l) {
        foreach (['AR' => '01 - Lesson AR', 'EN' => '02 - Lesson EN', 'QZ' => '06 - Quiz', 'FC' => '07 - Flashcards', 'AC' => '05 - Activity', 'EV' => '08 - Evidence & Sources'] as $k => $label) {
            $files[] = adiFile(str_replace('-', '', $l) . $k . 'XXXX', "{$l} - {$label}");
        }
    }
    return ['ROOTFOLDER0001' => $files];
}
$lessons = ['FND-AQD-01', 'FND-AQD-02', 'INT-AQD-01'];
$docs = [];
foreach ($lessons as $l) foreach (adiLesson($l) as $k => $d) $docs[str_replace('-', '', explode('-', $k)[0] . explode('-', $k)[1] . explode('-', $k)[2]) . explode('-', $k)[3] . 'XXXX'] = $d;
$tree = adiTree($lessons);
$mp3 = static fn (int $seed): string => "ID3\x04\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00" . chr($seed) . str_repeat("\x00", 413), 6);
$blobs = ['MEDIAFILE0001' => $mp3(1), 'MEDIAFILE0002' => $mp3(2), 'MEDIAFILE0003' => 'not audio at all ' . str_repeat('x', 3000), 'MEDIAFILE0004' => $mp3(3), 'MEDIAFILE0005' => $mp3(4), 'MEDIAFILE0006' => $mp3(5)];
foreach (['MEDIAFILE0001' => 'FND-AQD-01-AR.mp3', 'MEDIAFILE0002' => 'FND-AQD-01-EN.mp3', 'MEDIAFILE0003' => 'FND-AQD-02-AR.mp3', 'MEDIAFILE0004' => 'intro.mp3',
    'MEDIAFILE0005' => 'FND-AQD-02-EN.mp3', 'MEDIAFILE0006' => 'FND-AQD-02-EN.mp3'] as $id => $name) {
    $tree['ROOTFOLDER0001'][] = ['id' => $id, 'name' => $name, 'mimeType' => 'audio/mpeg', 'modifiedTime' => '2026-12-03T00:00:00Z', 'version' => '1', 'size' => strlen($blobs[$id])];
}
$tree['ROOTFOLDER0001'][] = ['id' => 'MEDIAFILE0007', 'name' => 'FND-AQD-01 diagram.png', 'mimeType' => 'image/png', 'modifiedTime' => '2026-12-03T00:00:00Z', 'version' => '1'];
$tree['ROOTFOLDER0001'][] = ['id' => 'MEDIAFILE0008', 'name' => 'INT-AQD-01-AR.mp3', 'mimeType' => 'audio/mpeg', 'modifiedTime' => '2026-12-03T00:00:00Z', 'version' => '1', 'size' => strlen($mp3(8))];
$blobs['MEDIAFILE0008'] = $mp3(8);
$drive = new AcademyFakeDrive($tree, $docs, $blobs);
$scan = static function () use ($db, $drive): void {
    $job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
    do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
};
$run = static function (string $job) use ($db, $drive, $noSleep): array {
    do { $j = academyDriveImportStep($db, $drive, $job, 1, 20.0, $noSleep); } while ($j['status'] === 'running');
    return $j;
};



function amd(bool $ok, string $m): void { adi($ok, $m); }
function amdReject(callable $f, string $c): void
{
    try { $f(); } catch (AgentError | InvalidArgumentException | RuntimeException $e) { adi(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$GLOBALS['academy_drive_client'] = $drive;
$key = ['id' => 7];
$call = static fn (string $tool, array $args = []): array => academyDriveAgentCall($db, $key, $tool, $args);
$names = array_column(academyDriveAgentTools(), 'name');
amd(in_array('academy_media_import_from_drive', $names, true) && in_array('academy_media_status', $names, true) && in_array('academy_media_verify', $names, true), 'media tools listed');
amd(in_array('academy_media_status', array_column(agentTools(), 'name'), true), 'registered with the MCP server');
$job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
$run = academyDriveImportStart($db, 'user:1', ['mode' => 'all']);
do { $j = academyDriveImportStep($db, $drive, $run, 5, 20.0, static function (float $s): void {}); } while ($j['status'] === 'running');

amdReject(fn() => $call('academy_media_import_from_drive', ['dryRun' => true]), 'unscoped');
$dry = $call('academy_media_import_from_drive', ['dryRun' => true, 'prefix' => 'FND-']);
// Images are kept as media versions now (no served slot); the PNG counts as a file to download.
amd($dry['committed'] === false && $dry['attached'] === 4 && $dry['ambiguous'] === 2 && $dry['unsupported'] === 0, 'dry run plan ' . json_encode(array_diff_key($dry, ['items' => 1])));
amd($dry['unmatched'] === 0, 'intro.mp3 has no lesson id so it is not in a lesson-scoped run');
amd(academyMediaSlot($db, 'FND-AQD-01-AR.mp3') === null && glob($mdir . '/media/Academy-*') === [], 'dry run wrote nothing');

amdReject(fn() => $call('academy_media_import_from_drive', ['dryRun' => false, 'prefix' => 'FND-']), 'owner confirmation');
$r = $call('academy_media_import_from_drive', ['dryRun' => false, 'ownerConfirmed' => true, 'lessons' => ['FND-AQD-01', 'FND-AQD-02']]);
amd($r['committed'] === true && $r['attached'] === 2 && $r['rejected'] === 2 && $r['ambiguous'] === 2 && $r['activated'] === 2, 'real run ' . json_encode(array_diff_key($r, ['items' => 1])));
$s1 = academyMediaSlot($db, 'FND-AQD-01-AR.mp3');
amd($s1['status'] === 'ready' && $s1['bytes'] > 1000 && strlen((string) $s1['sha256']) === 64, 'slot ready with checksum');
amd(academyMediaSlot($db, 'FND-AQD-02-AR.mp3') === null && academyMediaVariant($db, 'FND-AQD-02.AR.audio.plain.v1')['status'] === 'rejected', 'fake mp3 refused by content');
amd(academyMediaSlot($db, 'FND-AQD-02-EN.mp3') === null, 'ambiguous slot untouched');
amd(glob($mdir . '/media/.incoming-*') === [], 'no temp files left');
$item = academyItem($db, 'lesson', 'FND-AQD-01');
amd($item['published_revision'] === null, 'nothing published');
amd(academyMediaServable($db, 'FND-AQD-01-AR.mp3') === null, 'not servable until its lesson is published');

// Resume / idempotence: second run downloads nothing.
$calls = $drive->calls;
$again = $call('academy_media_import_from_drive', ['dryRun' => false, 'ownerConfirmed' => true, 'lessons' => ['FND-AQD-01']]);
amd($again['attached'] === 0 && $again['unchanged'] === 2 && $drive->calls === $calls, 'already imported files are not downloaded again');

// Per-call budget and resume.
$lots = $call('academy_media_import_from_drive', ['dryRun' => false, 'ownerConfirmed' => true, 'prefix' => 'INT-']);
amd($lots['attached'] === 1 && $lots['remaining'] === 0, 'INT media attached ' . json_encode($lots, JSON_UNESCAPED_UNICODE));

// Unmatched names go to the queue once.
$un = $call('academy_media_import_from_drive', ['dryRun' => false, 'ownerConfirmed' => true, 'prefix' => 'FND-AQD-0']);
amd(is_array($un), 'prefix run');

// Status and verify.
$st = $call('academy_media_status');
// Durations are read from the files themselves now.
amd($st['readyWithoutDuration'] === 0 && $st['total'] >= 3 && (int) academyMediaSlot($db, 'FND-AQD-01-AR.mp3')['duration_seconds'] >= 1, 'status ' . json_encode(array_diff_key($st, ['slots' => 1])));
amd(count($call('academy_media_status', ['status' => 'ready'])['slots']) === 3 && $call('academy_media_status', ['status' => 'missing'])['slots'] === [], 'status filter');
$v = $call('academy_media_verify', ['slotId' => 'FND-AQD-01-AR.mp3']);
amd($v['ok'] === true && !isset($v['warnings']), 'verify ok ' . json_encode($v));
file_put_contents($mdir . '/media/' . $s1['file'], str_repeat('z', (int) $s1['bytes']));
$v = $call('academy_media_verify', ['slotId' => 'FND-AQD-01-AR.mp3']);
amd($v['ok'] === false && $v['problems'] !== [], 'verify catches a changed file');
amdReject(fn() => $call('academy_media_verify', ['slotId' => 'FND-AQD-02-AR.mp3']), 'Slot not found');
amdReject(fn() => $call('academy_media_verify', ['slotId' => 'FND-AQD-09-AR.mp3']), 'Slot not found');

// Grants with allow_media.
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$gin = ['label' => 'Media import', 'folders' => ['ROOTFOLDER0001'], 'levels' => ['FND'], 'kinds' => ['article'], 'allowCreate' => true, 'maxLessons' => 5, 'days' => 1, 'keyId' => 7];
// Make a fresh file to import: change a Drive modified time so it counts as new.
$db->prepare("UPDATE academy_drive_files SET modified_time = '2026-12-05T00:00:00Z' WHERE name = 'FND-AQD-01-EN.mp3'")->execute();
$noMedia = academyGrantCreate($db, $owner, $gin);
amdReject(fn() => $call('academy_media_import_from_drive', ['dryRun' => false, 'grantId' => $noMedia, 'lessons' => ['FND-AQD-01']]), 'does not allow media');
$levelOnly = academyGrantCreate($db, $owner, ['levels' => ['INT'], 'allowMedia' => true] + $gin);
amdReject(fn() => $call('academy_media_import_from_drive', ['dryRun' => false, 'grantId' => $levelOnly, 'lessons' => ['FND-AQD-01']]), 'outside the allowed levels');
$good = academyGrantCreate($db, $owner, ['allowMedia' => true] + $gin);
$g = $call('academy_media_import_from_drive', ['dryRun' => false, 'grantId' => $good, 'lessons' => ['FND-AQD-01']]);
amd($g['committed'] === true && $g['attached'] === 1, 'grant allows the media import ' . json_encode(array_diff_key($g, ['items' => 1])));
academyGrantRevoke($db, $owner, $good);
amdReject(fn() => $call('academy_media_import_from_drive', ['dryRun' => false, 'grantId' => $good, 'lessons' => ['FND-AQD-01']]), 'revoked');
echo "Academy media drive tests passed\n";
// ---- Readiness tools ----
amd(in_array('academy_readiness_report', array_column(agentTools(), 'name'), true), 'readiness tools registered');
$rep = $call('academy_readiness_report');
amd($rep['levels']['FND']['imported'] === 2 && $rep['levels']['INT']['imported'] === 1 && $rep['levels']['ADV']['imported'] === 0, 'levels ' . json_encode($rep['levels']));
amd($rep['levels']['FND']['planned'] === 80 && $rep['levels']['FND']['complete'] === 2 && $rep['levels']['FND']['published'] === 0, 'complete lessons counted, none published');
amd($rep['referentialProblems'] === 0 && str_contains($rep['disclaimer'], 'not mean correct'), 'clean references and honest disclaimer');
amd($rep['unpublishedLessons'] === 3 && $rep['levels']['FND']['draft'] === 2 && $rep['nextSteps'] !== [] && !isset($rep['humanReview']), 'unpublished lessons and next steps, no review stage');
amd(array_sum($rep['missingComponents']) === 0, 'no missing components in the synthetic lessons');

// Remove a component from a lesson: it shows up as missing.
$db->prepare("DELETE FROM academy_items WHERE kind = 'flashcard' AND id LIKE 'FND-AQD-02-%'")->execute();
$m = $call('academy_list_missing_content');
amd($m['total'] === 1 && $m['lessons'][0]['lessonId'] === 'FND-AQD-02' && $m['lessons'][0]['missing'] === ['flashcards'], 'missing flashcards ' . json_encode($m));
amd($call('academy_list_missing_content', ['level' => 'INT'])['total'] === 0 && $call('academy_list_missing_content', ['component' => 'quiz'])['total'] === 0, 'filters');
amd($call('academy_list_missing_content', ['component' => 'flashcards', 'limit' => 1])['lessons'][0]['lessonId'] === 'FND-AQD-02', 'component filter and paging');

// Referential validation catches orphans and bad links.
$ok = $call('academy_validate_relationships');
amd($ok['ok'] === true, 'consistent before tampering');
$db->prepare("DELETE FROM academy_items WHERE kind = 'quiz' AND id = 'FND-AQD-01-QUIZ'")->execute();
$db->prepare("INSERT INTO academy_relationships(from_id, target_type, target_ref, status) VALUES ('FND-AQD-09', 'hadith', 'h1', 'unresolved')")->execute();
$db->prepare("INSERT INTO academy_relationships(from_id, target_type, target_ref, status) VALUES ('FND-AQD-01', 'quran_verse', '2:999', 'resolved')")->execute();
$bad = $call('academy_validate_relationships');
$why = implode(' | ', array_column($bad['problems'], 'problem'));
amd($bad['ok'] === false && str_contains($why, 'question without its quiz') && str_contains($why, 'does not exist') && str_contains($why, 'invalid target') && $bad['unresolvedLinks'] === 1, 'problems found: ' . $why);
echo "Academy readiness tests passed\n";
