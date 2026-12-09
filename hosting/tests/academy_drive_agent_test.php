<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/sections.php';
require __DIR__ . '/../admin/library-media.php';
require __DIR__ . '/../admin/agent.php';
require __DIR__ . '/../admin/storage.php';

/* Drive MCP tools: scan, inventory, extract, dry-run preview, token-bound commit, job control. Fake Drive, synthetic text. */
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
    'academy_drive_inventory', 'academy_drive_extract', 'academy_drive_import_preview', 'academy_drive_import_commit',
    'academy_media_status', 'academy_media_verify', 'academy_media_import_from_drive',
    'academy_list_missing_content', 'academy_validate_relationships', 'academy_drive_reclassify', 'academy_grant_status', 'academy_media_variants',
    'academy_media_select_active', 'academy_subtitles_status', 'academy_images_status', 'academy_error_report', 'academy_bulk_import_preview',
    'academy_bulk_import_commit', 'academy_complete_missing', 'academy_exams_status', 'academy_exam_extract', 'academy_exam_import',
    'academy_activity_backfill', 'academy_ai_source', 'academy_ai_submit', 'academy_ai_run', 'academy_storage_health', 'academy_readiness_report'], 'tool names ' . implode(',', $names));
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
adi($x['saved'] === false && $x['importable'] === true && $x['components']['quiz']['questions'] === 1 && $x['components']['article_ar']['blocks'] >= 1 && $x['problems'] === [], 'extract ' . json_encode($x));
adi($x['components']['evidence']['entries'] === 1 && $x['components']['evidence']['ids'] === ['FND-AQD-01-E01'], 'evidence entries are counted, not the keys of the evidence object');
adi($x['components']['flashcards']['cards'] === 1 && $x['components']['review']['state'] === 'missing' && $x['components']['review']['required'] === false, 'optional lesson card reported as missing');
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
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pid, 'confirmation' => $token]), 'owner confirmation');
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


// ---- Scoped grants (CMP-08) ----
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'ed'];
$gin = ['label' => 'Foundation import', 'folders' => ['ROOTFOLDER0001'], 'levels' => ['FND', 'INT'], 'kinds' => array_keys(ACADEMY_GRANT_KINDS),
    'allowCreate' => true, 'maxLessons' => 5, 'days' => 2, 'keyId' => 7];
foreach ([['label' => 'x'], ['folders' => []], ['folders' => ['bad']], ['levels' => []], ['levels' => ['ZZZ']], ['kinds' => ['video']],
    ['allowCreate' => false], ['maxLessons' => 0], ['maxLessons' => 9999], ['days' => 0], ['days' => 31]] as $bad) {
    try { academyGrantCreate($db, $owner, $bad + $gin); adi(false, 'bad grant accepted ' . json_encode($bad)); } catch (InvalidArgumentException) {}
}
try { academyGrantCreate($db, $editor, $gin); adi(false, 'editor created a grant'); } catch (InvalidArgumentException) {}
$previewDone = static function (array $scope) use ($call): array {
    $p = $call('academy_drive_import_preview', $scope);
    for ($i = 0; $i < 20 && $p['job']['status'] === 'running'; $i++) $p = $call('academy_drive_job_step', ['jobId' => $p['job']['id']]);
    return $p['job'];
};
// Fresh drive state: INT lesson is still un-imported (new), FND lessons are imported (unchanged).
$pj = $previewDone(['prefix' => 'INT-']);
adi($pj['status'] === 'done' && $pj['counts']['lessons'] === 1 && is_string($pj['confirmation']), 'INT preview ready');
$grant = academyGrantCreate($db, $owner, $gin);
$commit = static fn (array $job, string $g, array $extra = []): array => $call('academy_drive_import_commit',
    ['previewJob' => $job['id'], 'confirmation' => $job['confirmation'], 'grantId' => $g] + $extra);

// Wrong key, expired, revoked, force, out-of-scope: all refused and logged.
try { academyDriveAgentCall($db, ['id' => 9], 'academy_drive_import_commit', ['previewJob' => $pj['id'], 'confirmation' => $pj['confirmation'], 'grantId' => $grant]); adi(false, 'x'); }
catch (AgentError $e) { adi(str_contains($e->getMessage(), 'another key'), 'other key: ' . $e->getMessage()); }
$other = academyGrantCreate($db, $owner, ['levels' => ['FND']] + $gin);
adaReject(fn() => $commit($pj, $other), 'outside the allowed levels');
$noFolder = academyGrantCreate($db, $owner, ['folders' => ['OTHERFOLDER99']] + $gin);
adaReject(fn() => $commit($pj, $noFolder), 'folder the grant does not name');
$noKind = academyGrantCreate($db, $owner, ['kinds' => ['article']] + $gin);
adaReject(fn() => $commit($pj, $noKind), 'kind the grant does not allow');
$noCreate = academyGrantCreate($db, $owner, ['allowCreate' => false, 'allowUpdate' => true] + $gin);
adaReject(fn() => $commit($pj, $noCreate), 'does not allow creating');
$small = academyGrantCreate($db, $owner, ['maxLessons' => 1] + $gin);
$big = $previewDone(['prefix' => 'FND-', 'mode' => 'all']);
adaReject(fn() => $commit($big, $small), 'exceed the limit');
$forced = $previewDone(['prefix' => 'INT-', 'force' => true]);
adaReject(fn() => $commit($forced, $grant), 'force is never allowed');
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pj['id'], 'confirmation' => $pj['confirmation'], 'grantId' => 'gr-000000000000']), 'Grant not found');
$db->prepare('UPDATE academy_import_grants SET expires_at = ? WHERE id = ?')->execute([time() - 1, $other]);
adaReject(fn() => $commit($pj, $other), 'expired');
adi(academyItem($db, 'lesson', 'INT-AQD-01') === null, 'every refused grant wrote nothing');
adi(count(array_filter(academyGrantLogLines($db, $noKind), fn($l) => $l['event'] === 'refused')) === 1, 'refusal is logged');

// A good grant waives ownerConfirmed but still needs the token.
adaReject(fn() => $call('academy_drive_import_commit', ['previewJob' => $pj['id'], 'confirmation' => str_repeat('1', 64), 'grantId' => $grant]), 'stale');
$ok = $commit($pj, $grant);
adi($ok['saved'] === true && $ok['published'] === false, 'grant commit saved drafts');
$oj = $ok['job'];
for ($i = 0; $i < 20 && $oj['status'] === 'running'; $i++) $oj = $call('academy_drive_job_step', ['jobId' => $oj['id']])['job'];
adi($oj['status'] === 'done' && academyItem($db, 'lesson', 'INT-AQD-01')['status'] === 'draft', 'imported as a draft');
$g0 = academyGrantList($db)[array_search($grant, array_column(academyGrantList($db), 'id'))];
adi($g0['uses'] === 1 && $g0['state'] === 'active', 'use counted');
adi(in_array('used', array_column(academyGrantLogLines($db, $grant), 'event'), true), 'use logged');

// Instant revoke.
$pj2 = $previewDone(['prefix' => 'INT-', 'mode' => 'all']);
try { academyGrantRevoke($db, $editor, $grant); adi(false, 'editor revoked'); } catch (InvalidArgumentException) {}
academyGrantRevoke($db, $owner, $grant);
adaReject(fn() => $commit($pj2, $grant), 'revoked');
try { academyGrantRevoke($db, $owner, $grant); adi(false, 'double revoke'); } catch (InvalidArgumentException) {}
try { $db->exec("UPDATE academy_grant_log SET detail = 'x'"); adi(false, 'log editable'); } catch (PDOException) {}
try { $db->exec('DELETE FROM academy_grant_log'); adi(false, 'log deletable'); } catch (PDOException) {}
adi(academyItem($db, 'lesson', 'FND-AQD-01')['published_revision'] === null, 'nothing was published by any path');


// Bulk preview by level (chunked) and grant-only bulk commit; complete_missing previews only.
$bp = $call('academy_bulk_import_preview', ['level' => 'FND', 'mode' => 'all']);
adi($bp['saved'] === false && $bp['totalLessons'] === 2 && $bp['chunks'] === 1 && $bp['lessons'] === ['FND-AQD-01', 'FND-AQD-02'], 'bulk preview chunk ' . json_encode(array_diff_key($bp, ['job' => 1])));
$bj = $bp['job'];
for ($i = 0; $i < 20 && $bj['status'] === 'running'; $i++) $bj = $call('academy_drive_job_step', ['jobId' => $bj['id']])['job'];
adi($bj['status'] === 'done' && is_string($bj['confirmation']), 'bulk preview finished');
adaReject(fn() => $call('academy_bulk_import_commit', ['previewJob' => $bj['id'], 'confirmation' => $bj['confirmation'], 'ownerConfirmed' => true]), 'Unexpected or missing');
$bulkGrant = academyGrantCreate($db, $owner, ['levels' => ['FND'], 'allowUpdate' => true] + $gin);
$bc = $call('academy_bulk_import_commit', ['previewJob' => $bj['id'], 'confirmation' => $bj['confirmation'], 'grantId' => $bulkGrant]);
adi($bc['saved'] === true && $bc['published'] === false, 'bulk commit under a grant');
adi($call('academy_bulk_import_preview', ['level' => 'FND', 'chunk' => 3])['note'] !== '', 'chunk past the end or nothing changed');
$cm = $call('academy_complete_missing', ['level' => 'FND']);
adi($cm['saved'] === false && $cm['published'] === false, 'complete_missing only previews');
adi(academyItem($db, 'lesson', 'FND-AQD-01')['published_revision'] === null, 'bulk paths published nothing');

// A completed dry run with incomplete components or quarantined records must never issue a commit token.
$guardJobId = academyJobCreate($db, 'import', ['dryRun' => true], 'mcp-key:7');
$guardCounts = ['lessons' => 1, 'done' => 1, 'skipped' => 0, 'failed' => 0, 'created' => 1, 'updated' => 0, 'unchanged' => 0, 'quarantined' => 0];
$guardIns = $db->prepare("INSERT INTO academy_import_job_items(job_id, file_id, state, detail, updated_at) VALUES (?,?, 'done', ?, ?)");
$guardIns->execute([$guardJobId, 'FND-AQD-01', json_encode(['importable' => false, 'skippedParts' => ['quiz']]), time()]);
academyJobSave($db, $guardJobId, 'done', [], $guardCounts);
$guardJob = academyJobGet($db, $guardJobId);
adi(!academyDriveAgentPreviewClean($db, $guardJob), 'incomplete preview refused');
adi(academyDriveAgentJobView($db, 'mcp-key:7', $guardJob)['confirmation'] === null, 'no token for incomplete preview');
$guardCounts['quarantined'] = 1;
academyJobSave($db, $guardJobId, 'done', [], $guardCounts);
adi(!academyDriveAgentPreviewClean($db, academyJobGet($db, $guardJobId)), 'quarantined preview refused');

// Storage probe through MCP: probe=true answers at once with a job id; probeJob alone reads it; method needs probe.
$probeQueue = [];
$GLOBALS['academy_probe_runner'] = static function (callable $work) use (&$probeQueue): bool { $probeQueue[] = $work; return true; };
$hs = $call('academy_storage_health', ['probe' => true, 'method' => 'online']);
adi($hs['probe']['status'] === 'queued' && $hs['probe']['methods'] === ['online'] && count($probeQueue) === 1, 'probe starts a one-method job');
foreach ($probeQueue as $work) $work();
$hp = $call('academy_storage_health', ['probeJob' => $hs['probe']['jobId']]);
adi(array_keys($hp) === ['probe'] && $hp['probe']['status'] === 'done' && $hp['probe']['ok'] === true, 'probeJob reads the finished job only');
adaReject(fn() => $call('academy_storage_health', ['method' => 'online']), 'only with probe=true');
adaReject(fn() => $call('academy_storage_health', ['probe' => true, 'method' => 'copy']), 'Unknown backup method');
adaReject(fn() => $call('academy_storage_health', ['probeJob' => $hs['probe']['jobId'], 'probe' => true]), 'pass it alone');
adaReject(fn() => $call('academy_storage_health', ['probeJob' => '../x']), 'Unknown probe job');
unset($GLOBALS['academy_probe_runner']);

// Unconfigured Drive: clear message, nothing written.
unset($GLOBALS['academy_drive_client']);
adaReject(fn() => $call('academy_drive_scan', ['folderId' => 'ROOTFOLDER0001']), 'not connected');
echo "Academy drive agent tests passed\n";
