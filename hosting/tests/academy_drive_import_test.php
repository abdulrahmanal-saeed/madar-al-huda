<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../admin/academy-drive-import.php';

/* Drive -> drafts: import jobs, change detection by content, conflicts, resume, retry. Fake Drive, synthetic text. */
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
$scan();
$run = static function (string $job) use ($db, $drive, $noSleep): array {
    do { $j = academyDriveImportStep($db, $drive, $job, 1, 20.0, $noSleep); } while ($j['status'] === 'running');
    return $j;
};

// 1. First import: everything becomes a draft; resume across calls (one lesson per step).
$job = academyDriveImportStart($db, 'user:1', []);
$j = academyDriveImportStep($db, $drive, $job, 1, 20.0, $noSleep);
adi($j['status'] === 'running' && $j['counts']['done'] === 1, 'one lesson per step, job still running');
$j = $run($job);
adi($j['status'] === 'done' && $j['counts']['lessons'] === 3 && $j['counts']['done'] === 3 && $j['counts']['failed'] === 0, 'first import ' . json_encode($j['counts']));
$snapshots = academyBackupList();
adi(count($snapshots) === 1 && $snapshots[0]['bytes'] > 0, 'a snapshot was taken before the first real import');
$snap = new PDO('sqlite:' . ACADEMY_BACKUP_DIR . '/' . $snapshots[0]['file']);
adi((int) $snap->query("SELECT COUNT(*) FROM academy_items WHERE kind = 'lesson'")->fetchColumn() === 0, 'the snapshot holds the state from before the import');
adi(str_contains(implode('|', array_column(academyJobLogLines($db, $job, 0, 50), 'message')), 'snapshot taken'), 'the job log names the snapshot');
foreach (['lesson' => 'FND-AQD-01', 'quiz' => 'FND-AQD-01-QUIZ', 'question' => 'FND-AQD-01-Q01', 'activity' => 'FND-AQD-01-A01', 'flashcard' => 'FND-AQD-01-R01'] as $kind => $id) {
    $it = academyItem($db, $kind, $id);
    adi($it !== null && $it['status'] === 'draft', "{$kind} {$id} is a draft");
}
$body = academyLatestBody($db, 'lesson', 'FND-AQD-01');
adi($body['evidence']['entries'][0]['id'] === 'FND-AQD-01-E01' && isset($body['sourceDocuments']['quiz']['sha256']) && $body['title']['ar'] === 'عنوان' && $body['title']['en'] === 'Title', 'lesson carries evidence and source revisions');
adi(str_starts_with((string) academyLatestRevisionActor($db, 'lesson', 'FND-AQD-01'), 'drive:'), 'actor recorded');
adi((int) $db->query("SELECT COUNT(*) FROM academy_items WHERE status != 'draft'")->fetchColumn() === 0, 'nothing is approved or published');
adi(count(academyJobLogLines($db, $job)) >= 5, 'per-job log');
$st = $db->query("SELECT state, imported_sha256 FROM academy_drive_files WHERE name LIKE 'FND-AQD-01 - 06%'")->fetch();
adi($st['state'] === 'unchanged' && strlen((string) $st['imported_sha256']) === 64, 'sha256 stored per file');

// 2. Nothing changed: nothing queued.
$scan();
$job2 = academyDriveImportStart($db, 'user:1', []);
adi(academyJobGet($db, $job2)['counts']['lessons'] === 0 && academyJobGet($db, $job2)['status'] === 'done', 'unchanged inventory queues nothing');

// 3. Touched upstream (new modified time, same text): detected as changed, skipped by content hash.
$drive->tree['ROOTFOLDER0001'][2] = adiFile('FNDAQD01QZXXXX', 'FND-AQD-01 - 06 - Quiz', '2026-12-09T00:00:00Z');
$scan();
$job3 = academyDriveImportStart($db, 'user:1', []);
$j = $run($job3);
adi($j['counts']['lessons'] === 1 && $j['counts']['skipped'] === 1 && $j['counts']['done'] === 0, 'identical content is skipped: ' . json_encode($j['counts']));

// 4. Real edit upstream: imported as a new draft revision.
$docs['FNDAQD01QZXXXX'] = adiQuiz('FND-AQD-01', 'O01');
$drive->docs = $docs;
$drive->tree['ROOTFOLDER0001'][2] = adiFile('FNDAQD01QZXXXX', 'FND-AQD-01 - 06 - Quiz', '2026-12-10T00:00:00Z');
$scan();
$job4 = academyDriveImportStart($db, 'user:1', ['lessons' => ['FND-AQD-01']]);
$j = $run($job4);
adi($j['counts']['done'] === 1 && $j['counts']['updated'] >= 1, 'edit imported ' . json_encode($j['counts']));
adi(academyLatestBody($db, 'question', 'FND-AQD-01-Q01')['answer'] === 'O01', 'new key is a new revision');
adi((int) academyItem($db, 'question', 'FND-AQD-01-Q01')['revision'] === 2, 'old revision kept');

// 5. A person edited the draft: a later import refuses to overwrite it unless forced.
$lesson = academyLatestBody($db, 'lesson', 'FND-AQD-02');
$lesson['title']['ar'] = 'عنوان معدّل يدويًا';
academySave($db, 'lesson', $lesson, (int) academyItem($db, 'lesson', 'FND-AQD-02')['revision'], 'user:9');
$docs['FNDAQD02ARXXXX'] = adiDoc([['TITLE', 'عنوان جديد'], ['NORMAL_TEXT', 'نص جديد.']]);
$drive->docs = $docs;
$drive->tree['ROOTFOLDER0001'][6] = adiFile('FNDAQD02ARXXXX', 'FND-AQD-02 - 01 - Lesson AR', '2026-12-11T00:00:00Z');
$scan();
$job5 = academyDriveImportStart($db, 'user:1', ['lessons' => ['FND-AQD-02']]);
$j = $run($job5);
adi($j['counts']['failed'] === 1, 'conflict fails the lesson');
$failed = academyDriveImportItems($db, $job5, 'failed');
adi(str_contains($failed[0]['error'], 'revision conflict') && str_contains($failed[0]['error'], 'user:9'), 'conflict names the editor');
adi(academyLatestBody($db, 'lesson', 'FND-AQD-02')['title']['ar'] === 'عنوان معدّل يدويًا', 'the person\'s edit is intact');
$job5b = academyDriveImportStart($db, 'user:1', ['lessons' => ['FND-AQD-02'], 'force' => true]);
$j = $run($job5b);
adi($j['counts']['done'] === 1 && academyLatestBody($db, 'lesson', 'FND-AQD-02')['title']['ar'] === 'عنوان جديد', 'force imports as a new revision');

// 6. A quiz with structural problems is not imported; the rest of the lesson is, and the part stays "changed".
$docs['INTAQD01QZXXXX'] = adiQuiz('INT-AQD-01', 'O02', false);
$drive->docs = $docs;
$drive->tree['ROOTFOLDER0001'][14] = adiFile('INTAQD01QZXXXX', 'INT-AQD-01 - 06 - Quiz', '2026-12-12T00:00:00Z');
$scan();
$job6 = academyDriveImportStart($db, 'user:1', ['prefix' => 'INT']);
$j = $run($job6);
adi($j['counts']['done'] === 1, 'lesson imported');
adi((int) academyItem($db, 'quiz', 'INT-AQD-01-QUIZ')['revision'] === 1, 'half-read quiz not imported; the earlier draft stays');
adi($db->query("SELECT state FROM academy_drive_files WHERE file_id = 'INTAQD01QZXXXX'")->fetchColumn() === 'changed', 'quiz document stays changed for the next run');
adi(count(array_filter(academyJobLogLines($db, $job6), fn($l) => $l['level'] === 'warn' && str_contains($l['message'], 'pass mark'))) === 1, 'warning names the problem');

// 7. Dry run writes nothing.
$docs['FNDAQD01ARXXXX'] = adiDoc([['TITLE', 'عنوان'], ['NORMAL_TEXT', 'نص مختلف تمامًا.']]);
$drive->docs = $docs;
$drive->tree['ROOTFOLDER0001'][0] = adiFile('FNDAQD01ARXXXX', 'FND-AQD-01 - 01 - Lesson AR', '2026-12-13T00:00:00Z');
$scan();
$before = (int) academyItem($db, 'lesson', 'FND-AQD-01')['revision'];
$job7 = academyDriveImportStart($db, 'user:1', ['lessons' => ['FND-AQD-01'], 'dryRun' => true]);
$j = $run($job7);
adi($j['counts']['done'] === 1 && (int) academyItem($db, 'lesson', 'FND-AQD-01')['revision'] === $before, 'dry run leaves the draft alone');
adi($db->query("SELECT state FROM academy_drive_files WHERE file_id = 'FNDAQD01ARXXXX'")->fetchColumn() === 'changed', 'dry run does not mark documents imported');

// 8. Transient errors retry inside a lesson; a hard failure is recorded and can be retried on purpose, up to a limit.
$drive->fail['doc:FNDAQD01ARXXXX'] = 2;
$job8 = academyDriveImportStart($db, 'user:1', ['lessons' => ['FND-AQD-01']]);
$j = $run($job8);
adi($j['counts']['done'] === 1 && $j['counts']['failed'] === 0, 'transient failures are retried');
unset($docs['FNDAQD01ENXXXX']);
$drive->docs = $docs;
$drive->tree['ROOTFOLDER0001'][1] = adiFile('FNDAQD01ENXXXX', 'FND-AQD-01 - 02 - Lesson EN', '2026-12-14T00:00:00Z');
$scan();
$job9 = academyDriveImportStart($db, 'user:1', ['lessons' => ['FND-AQD-01']]);
$j = $run($job9);
adi($j['counts']['failed'] === 1, 'a document Drive refuses fails the lesson only');
$n = academyDriveImportRetry($db, $job9);
adi($n === 1, 'failed lesson queued again');
$j = $run($job9);
adi($j['counts']['failed'] === 1, 'still failing is recorded again');
academyDriveImportRetry($db, $job9);
$run($job9);
adi(academyDriveImportRetry($db, $job9) === 0, 'gives up after the attempt limit');
$docs['FNDAQD01ENXXXX'] = adiDoc([['TITLE', 'Title'], ['NORMAL_TEXT', 'English paragraph.']]);
$drive->docs = $docs;

// 9. Scope: ids are validated; no lessons in scope is an error, not "everything".
try { academyDriveImportStart($db, 'u', ['lessons' => ['nonsense']]); adi(false, 'rejects'); } catch (InvalidArgumentException $e) { adi(true, 'ok'); }
try { academyDriveImportStart($db, 'u', ['prefix' => '!!!']); adi(false, 'rejects'); } catch (InvalidArgumentException $e) { adi(true, 'ok'); }
adi(count(academyJobList($db, 50, 0, 'import')) === 10, 'import jobs listed');
// A dry run takes no snapshot; keeping only the newest few; failure refuses the import.
$before = count(academyBackupList());
$dry = academyDriveImportStart($db, 'user:1', ['mode' => 'all', 'dryRun' => true]);
adi(count(academyBackupList()) === $before, 'a dry run takes no snapshot');
for ($i = 0; $i < 8; $i++) academyBackupBeforeImport($db, 'x');
adi(count(academyBackupList()) === ACADEMY_BACKUP_KEEP, 'only the newest snapshots are kept');
rename(ACADEMY_BACKUP_DIR, ACADEMY_BACKUP_DIR . '.away'); // the folder is gone (a plain file in its place): no snapshot can be taken
file_put_contents(ACADEMY_BACKUP_DIR, 'x');
$refused = false;
try { academyDriveImportStart($db, 'user:1', ['mode' => 'all']); } catch (RuntimeException $e) { $refused = str_contains($e->getMessage(), 'import was not started'); }
unlink(ACADEMY_BACKUP_DIR);
rename(ACADEMY_BACKUP_DIR . '.away', ACADEMY_BACKUP_DIR);
adi($refused, 'when no snapshot can be taken the import does not start');

// A question the import would quarantine (here an unknown eligible_for) makes the quiz incomplete at
// extraction, with the record's own reason, so academy_drive_extract never reports it as importable.
$docs['FNDAQD02QZXXXX'] = adiDoc([['TITLE', 'اختبار | Quiz'], ['NORMAL_TEXT', 'FND-AQD-02-QUIZ • ١ سؤال'],
    ['NORMAL_TEXT', 'FND-AQD-02-Q01 • multiple_choice • فهم / comprehension • eligible_for: lesson_quiz, homework'], ['NORMAL_TEXT', 'سؤال؟ | Question?'],
    ['NORMAL_TEXT', 'O01 • أ | A'], ['NORMAL_TEXT', 'O02 • ب | B'], ['NORMAL_TEXT', 'المفتاح O02. صواب: لأن | Correct: because'],
    ['HEADING_2', 'التصحيح | Scoring'], ['NORMAL_TEXT', 'النجاح ١ من ١.']]);
$drive->docs = $docs;
$x = academyDriveLessonExtract($db, $drive, 'FND-AQD-02');
adi(!$x['importable'] && $x['components']['quiz']['state'] === 'incomplete'
    && str_contains(implode(' ', $x['components']['quiz']['problems']), 'FND-AQD-02-Q01: unknown eligible_for homework'), 'record checks run at extraction ' . json_encode($x['components']['quiz'], JSON_UNESCAPED_UNICODE));
adi(array_filter($x['items'], static fn(array $i): bool => in_array($i['kind'], ['quiz', 'question'], true)) === [], 'no part of a refused quiz is carried');
// One document holding both articles, with no separate English article: read as an Arabic and an English part.
$savedAr = $docs['FNDAQD02ARXXXX'];
$docs['FNDAQD02ARXXXX'] = adiDoc([['TITLE', 'عنوان الدرس'], ['NORMAL_TEXT', 'FND-AQD-02 | التأسيس | مسودة'], ['NORMAL_TEXT', 'فقرة عربية أولى.'],
    ['NORMAL_TEXT', 'Lesson title'], ['NORMAL_TEXT', 'FND-AQD-02 | Foundation | Draft'], ['NORMAL_TEXT', 'An English paragraph.']]);
$drive->docs = $docs;
$db->exec("UPDATE academy_drive_files SET removed = 1 WHERE lesson_id = 'FND-AQD-02' AND part = 'article_en'");
$x = academyDriveLessonExtract($db, $drive, 'FND-AQD-02');
adi($x['components']['article_en']['state'] === 'ok' && $x['components']['article_ar']['blocks'] === 2 && $x['components']['article_en']['blocks'] === 2
    && in_array('one document holds both articles; read as Arabic and English parts', $x['warnings'], true), 'combined article split ' . json_encode([$x['components']['article_ar'], $x['components']['article_en']], JSON_UNESCAPED_UNICODE));
$db->exec("UPDATE academy_drive_files SET removed = 0 WHERE lesson_id = 'FND-AQD-02' AND part = 'article_en'");
$docs['FNDAQD02ARXXXX'] = $savedAr;
$drive->docs = $docs;
// The combined file is split only at distinct ordered boundaries.
$combined = [['NORMAL_TEXT', 'ADV-AQD-07 — Activity, Quiz & Flashcards'],
    ['NORMAL_TEXT', 'A01 | Activity'], ['NORMAL_TEXT', 'QUIZ | ADV-AQD-07-QUIZ | 1/1'],
    ['NORMAL_TEXT', 'Q01 | Question'], ['NORMAL_TEXT', 'FLASHCARDS | Review'],
    ['NORMAL_TEXT', 'R01 | Card']];
$split = academyDriveSplitAssessment($combined, 'ADV-AQD-07');
adi($split !== null && count($split['activity']) === 2 && count($split['quiz']) === 2 && count($split['flashcards']) === 2, 'combined assessment boundaries');
adi(academyDriveSplitAssessment(array_slice($combined, 0, 4), 'ADV-AQD-07') === null, 'missing card section cannot be inferred');
// Other combined layouts: a quiz header written with a dash or as `Quiz …`, cards that start at R01, and a later
// revision appended after the cards whose items go back to their own sections.
$combined2 = [['HEADING_1', 'النشاط والاختبار | Activity, Quiz & Flashcards'], ['NORMAL_TEXT', 'A01-1 سؤال نشاط'],
    ['NORMAL_TEXT', 'Quiz 2 objective questions; pass 2/2'], ['NORMAL_TEXT', 'Q01 O1: سؤال؟ / Q? a أ؛ b ب. a.'],
    ['NORMAL_TEXT', 'R01 E01: بطاقة؟ / Card? — ظهر / back.'], ['NORMAL_TEXT', 'تحديث v0.2'], ['NORMAL_TEXT', 'A01-2 نشاط آخر'],
    ['NORMAL_TEXT', 'Q02 O1: سؤال آخر؟ / Another? a أ؛ b ب. b.'], ['NORMAL_TEXT', 'R02 E01: بطاقة؟ / Card? — ظهر / back.']];
$split = academyDriveSplitAssessment($combined2, 'ADV-FST-01');
adi($split !== null && array_column($split['quiz'], 1) === ['Quiz 2 objective questions; pass 2/2', 'Q01 O1: سؤال؟ / Q? a أ؛ b ب. a.', 'Q02 O1: سؤال آخر؟ / Another? a أ؛ b ب. b.']
    && count($split['activity']) === 3 && count($split['flashcards']) === 3, 'appended revision returns to its sections ' . json_encode($split, JSON_UNESCAPED_UNICODE));
$split = academyDriveSplitAssessment([['NORMAL_TEXT', 'A1: نشاط'], ['NORMAL_TEXT', 'A2: نشاط'], ['NORMAL_TEXT', 'ADV-ZAK-08-QUIZ — 1 أسئلة، نجاح 1/1'],
    ['NORMAL_TEXT', 'Q01 OBJ1 — س؟ / Q? A أ؛ B ب. Key A.'], ['NORMAL_TEXT', 'R01 OBJ1: ب؟ / C? ظهر / back.'], ['NORMAL_TEXT', 'المراجعة بعد 1 يوم.']], 'ADV-ZAK-08');
adi($split !== null && count($split['quiz']) === 2 && count($split['flashcards']) === 2, 'dash quiz header and cards from R01');
adi(academyDriveSplitAssessment([['NORMAL_TEXT', 'A01'], ['NORMAL_TEXT', 'x'], ['NORMAL_TEXT', 'FLASHCARDS | c'], ['NORMAL_TEXT', 'R01 c'], ['NORMAL_TEXT', 'QUIZ | ADV-AQD-07-QUIZ'], ['NORMAL_TEXT', 'Q01 q']], 'ADV-AQD-07') === null, 'sections out of order are not split');
echo "Academy drive import tests passed\n";
