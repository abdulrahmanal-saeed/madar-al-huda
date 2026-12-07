<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/sections.php';
require __DIR__ . '/../admin/library-media.php';
require __DIR__ . '/../admin/agent.php';
require __DIR__ . '/../admin/storage.php';

/* Drive MCP tools: scan, inventory, extract, dry-run preview, token-bound commit, job control. Fake Drive, synthetic text. */
function adi(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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
$drive = new AcademyFakeDrive(adiTree($lessons), $docs);
$scan = static function () use ($db, $drive): void {
    $job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
    do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
};
$run = static function (string $job) use ($db, $drive, $noSleep): array {
    do { $j = academyDriveImportStep($db, $drive, $job, 1, 20.0, $noSleep); } while ($j['status'] === 'running');
    return $j;
};


function adaReject(callable $f, string $c): void
{
    try { $f(); } catch (AgentError $e) { adi(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$GLOBALS['academy_drive_client'] = $drive;
$key = ['id' => 7];
$call = static fn (string $tool, array $args = []): array => academyDriveAgentCall($db, $key, $tool, $args);
$names = array_column(academyDriveAgentTools(), 'name');
adi($names === ['academy_drive_status', 'academy_drive_scan', 'academy_drive_job_step', 'academy_drive_job', 'academy_drive_job_control',
    'academy_drive_inventory', 'academy_drive_extract', 'academy_drive_import_preview', 'academy_drive_import_commit'], 'tool names ' . implode(',', $names));
adi(!preg_grep('/publish|approve|withdraw|delete/', $names), 'no publish/approve/delete tool');
foreach (academyDriveAgentTools() as $t) adi($t['inputSchema']['additionalProperties'] === false && isset($t['annotations']['readOnlyHint']), $t['name'] . ' closed schema + annotation');
adi(in_array('academy_drive_scan', array_column(agentTools(), 'name'), true), 'registered with the MCP server');
adi(academyDriveAgentTools()[0]['annotations']['readOnlyHint'] === true, 'status is read-only');

// status never leaks the key; unconfigured host says so.
$st = $call('academy_drive_status');
adi(isset($st['drive']['configured']) && !str_contains(json_encode($st), 'private_key') && $st['scope'] === ACADEMY_DRIVE_SCOPE, 'status safe');

// scan resumes through job_step.
$s = $call('academy_drive_scan', ['folderId' => 'ROOTFOLDER0001']);
$sid = $s['job']['id'];
for ($i = 0; $i < 20 && $s['job']['status'] === 'running'; $i++) $s = $call('academy_drive_job_step', ['jobId' => $sid]);
adi($s['job']['status'] === 'done' && $s['job']['counts']['files'] === 18, 'scan done ' . json_encode($s['job']['counts']));
adaReject(fn() => $call('academy_drive_scan', ['folderId' => 'bad id!!!!!!!!']), 'invalid folder id');
adaReject(fn() => $call('academy_drive_job', ['jobId' => 'job-20260101-000000-deadbeef']), 'Job not found');
adaReject(fn() => $call('academy_drive_job_step', ['jobId' => 'job-20260101-000000-deadbeef']), 'Job not found');
adaReject(fn() => $call('academy_drive_scan', ['folderId' => 'ROOTFOLDER0001', 'extra' => 1]), 'Unexpected');

$inv = $call('academy_drive_inventory', ['lesson' => 'FND-AQD-01']);
adi($inv['total'] === 6 && count($inv['items']) === 6, 'inventory by lesson');
adi($call('academy_drive_inventory', ['part' => 'quiz', 'limit' => 2])['total'] === 3, 'inventory by part, paged');
adi($call('academy_drive_inventory', ['prefix' => 'INT-'])['total'] === 6, 'inventory by prefix');

// extract: reads, saves nothing.
$before = academyCounts($db);
$x = $call('academy_drive_extract', ['lessonId' => 'FND-AQD-01']);
adi($x['saved'] === false && $x['importable'] === true && $x['parts']['quiz']['questions'] === 1 && $x['parts']['article_ar']['blocks'] >= 1 && $x['problems'] === [], 'extract ' . json_encode($x));
adi(academyCounts($db) === $before, 'extract saved nothing');
adaReject(fn() => $call('academy_drive_extract', ['lessonId' => 'FND-AQD-77']), 'No documents');

// preview: nothing saved, token only when finished.
adaReject(fn() => $call('academy_drive_import_preview', []), 'unscoped');
$p = $call('academy_drive_import_preview', ['prefix' => 'FND-']);
adi($p['saved'] === false && $p['published'] === false && $p['job']['dryRun'] === true, 'preview is dry');
$pid = $p['job']['id'];
for ($i = 0; $i < 20 && $p['job']['status'] === 'running'; $i++) $p = $call('academy_drive_job_step', ['jobId' => $pid]);
adi($p['job']['status'] === 'done' && $p['job']['counts']['lessons'] === 2 && $p['job']['counts']['created'] > 0, 'preview counts ' . json_encode($p['job']['counts']));
adi(academyItem($db, 'lesson', 'FND-AQD-01') === null, 'preview wrote no draft');
$token = $p['job']['confirmation'];
adi(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, 'token after finished preview');
$jv = $call('academy_drive_job', ['jobId' => $pid]);
adi(count($jv['lessons']) === 2 && $jv['log'] !== [], 'job view has lessons and log');

// commit: all the guards.
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => $token]), 'Unexpected or missing');
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => $token, 'ownerConfirmed' => false]), 'owner confirmation');
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => str_repeat('0', 64), 'ownerConfirmed' => true]), 'stale');
adaReject(fn() => academyDriveAgentCall($db, ['id' => 8], 'academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => $token, 'ownerConfirmed' => true]), 'another key');
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $sid, 'confirmation' => $token, 'ownerConfirmed' => true]), 'Job not found'); // a scan job is not a preview
adi(academyItem($db, 'lesson', 'FND-AQD-01') === null, 'refused commits wrote nothing');

// A Drive change after the preview makes the token stale.
$db->prepare("UPDATE academy_drive_files SET modified_time = '2026-12-09T00:00:00Z' WHERE lesson_id = 'FND-AQD-01' AND part = 'quiz'")->execute();
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => $token, 'ownerConfirmed' => true]), 'stale');
$db->prepare("UPDATE academy_drive_files SET modified_time = '2026-12-03T00:00:00Z' WHERE lesson_id = 'FND-AQD-01' AND part = 'quiz'")->execute();

// An expired preview is refused.
$db->prepare('UPDATE academy_import_jobs SET updated_at = ? WHERE id = ?')->execute([time() - 3600, $pid]);
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => $token, 'ownerConfirmed' => true]), 'expired');
$db->prepare('UPDATE academy_import_jobs SET updated_at = ? WHERE id = ?')->execute([time(), $pid]);

// Good commit: drafts, never published, then the job drives to done.
$c = $call('academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => $token, 'ownerConfirmed' => true]);
adi($c['saved'] === true && $c['published'] === false && $c['job']['dryRun'] === false, 'commit starts a real job');
$cid = $c['job']['id'];
for ($i = 0; $i < 20 && $c['job']['status'] === 'running'; $i++) $c = $call('academy_drive_job_step', ['jobId' => $cid]);
adi($c['job']['status'] === 'done' && $c['job']['counts']['done'] === 2 && !isset($c['job']['confirmation']), 'commit finished ' . json_encode($c['job']['counts']));
foreach (['FND-AQD-01', 'FND-AQD-02'] as $l) {
    $item = academyItem($db, 'lesson', $l);
    adi($item !== null && $item['status'] === 'draft' && $item['published_revision'] === null, "{$l} saved as an unpublished draft");
}
adi(academyItem($db, 'lesson', 'INT-AQD-01') === null, 'lessons outside the scope were not touched');
adi(str_starts_with((string) academyLatestRevisionActor($db, 'lesson', 'FND-AQD-01'), 'drive:mcp-key:7'), 'revision actor names the key');

// Preview after import: nothing changed -> nothing to do; "changed" mode finds no lessons.
$p2 = $call('academy_drive_import_preview', ['prefix' => 'FND-']);
adi($p2['job']['status'] === 'done' && $p2['job']['counts']['lessons'] === 0, 'no changes left to import');

// Job control: cancel a queued preview; retry only on import jobs.
$q = $call('academy_drive_import_preview', ['prefix' => 'INT-', 'mode' => 'all']);
adi($q['job']['status'] === 'running' || $q['job']['status'] === 'done', 'second preview runs');
$q2 = $call('academy_drive_import_preview', ['lessons' => ['INT-AQD-01'], 'mode' => 'all']);
if ($q2['job']['status'] === 'running') {
    $cc = $call('academy_drive_job_control', ['jobId' => $q2['job']['id'], 'action' => 'cancel']);
    adi($cc['job']['status'] === 'cancelled', 'cancel');
    adaReject(fn() => $call('academy_drive_job_control', ['jobId' => $q2['job']['id'], 'action' => 'cancel']), 'already finished');
}
adaReject(fn() => $call('academy_drive_job_control', ['jobId' => $sid, 'action' => 'retry']), 'Only import jobs');
adi($call('academy_drive_job')['jobs'] !== [] && count($call('academy_drive_job', ['kind' => 'scan'])['jobs']) === 1, 'job list');

// Unconfigured Drive: clear message, nothing written.
unset($GLOBALS['academy_drive_client']);
adaReject(fn() => $call('academy_drive_scan', ['folderId' => 'ROOTFOLDER0001']), 'not connected');
echo "Academy drive agent tests passed\n";
