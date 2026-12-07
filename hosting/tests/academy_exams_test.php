<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../admin/academy-exams.php';
require_once __DIR__ . '/../admin/academy-feed.php';

/* Fixed exam forms from Drive (synthetic wording): classification, joining AR/EN/key, checks, keys kept server-side. */
function aex(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/acdb-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$n = 'NORMAL_TEXT';
function aexDoc(array $pairs): array
{
    $body = [];
    foreach ($pairs as [$style, $text]) $body[] = ['paragraph' => ['elements' => [['textRun' => ['content' => $text . "\n"]]], 'paragraphStyle' => ['namedStyleType' => $style]]];
    return ['content' => ['tabs' => [['documentTab' => ['body' => ['content' => $body]]]]]];
}
$E = 'ADV-FINAL';
$form = static function (string $lang, int $count) use ($E, $n): array {
    $rows = [['TITLE', "{$E} | " . ($lang === 'ar' ? 'الامتحان' : 'Exam')], [$n, $lang === 'ar' ? "التعليمات: {$count} سؤال، النجاح 2/{$count}." : "Instructions: {$count} questions. Pass 2/{$count}."]];
    for ($i = 1; $i <= $count; $i++) {
        $rows[] = [$n, sprintf('%s-Q%03d', $E, $i)];
        $rows[] = [$n, $lang === 'ar' ? "سؤال {$i}؟" : "Question {$i}?"];
        foreach (['a', 'b', 'c'] as $o) $rows[] = [$n, "{$o}. " . ($lang === 'ar' ? "خيار {$o}" : "Option {$o}")];
    }
    return aexDoc($rows);
};
$key = static function (int $count, string $wrongFor = '') use ($E, $n): array {
    $rows = [['TITLE', "{$E} | Answer Key"], [$n, "Draft v0.1. Each correct choice earns 1 point. Pass: 2/{$count}."]];
    for ($i = 1; $i <= $count; $i++) {
        $id = sprintf('%s-Q%03d', $E, $i);
        array_push($rows, [$n, $id], [$n, 'Correct Answer: ' . ($id === $wrongFor ? 'z' : 'b')], [$n, 'Explanation AR: شرح.'], [$n, 'Explanation EN: Because.'],
            [$n, 'Incorrect Answer Feedback AR: راجع.'], [$n, 'Incorrect Answer Feedback EN: Review.'], [$n, 'Lesson ID: ADV-AQD-01'],
            [$n, 'Original Question ID: ADV-AQD-EXAM-Q01'], [$n, 'Evidence Reference: E05'], [$n, 'Source Reference: https://example.org/doc\\_1']);
    }
    return aexDoc($rows);
};
$file = static fn(string $id, string $name): array => ['id' => $id, 'name' => $name, 'mimeType' => ACADEMY_DRIVE_DOC_MIME, 'modifiedTime' => '2026-12-06T00:00:00Z', 'version' => '1'];
$tree = ['EXAMFOLDER0001' => [$file('EXAMDOCAR00001', "01 - {$E} - Exam AR"), $file('EXAMDOCEN00001', "02 - {$E} - Exam EN"),
    $file('EXAMDOCKEY0001', "03 - {$E} - Answer Key"), $file('EXAMDOCCOV0001', "05 - {$E} - Coverage Matrix")]];
$drive = new AcademyFakeDrive($tree, ['EXAMDOCAR00001' => $form('ar', 3), 'EXAMDOCEN00001' => $form('en', 3), 'EXAMDOCKEY0001' => $key(3), 'EXAMDOCCOV0001' => aexDoc([])]);
$job = academyDriveScanStart($db, 'EXAMFOLDER0001', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
$parts = $db->query('SELECT part FROM academy_drive_files ORDER BY part')->fetchAll(PDO::FETCH_COLUMN);
aex($parts === ['exam_ar', 'exam_coverage', 'exam_en', 'exam_key'], 'exam documents classified ' . json_encode($parts));
aex((int) $db->query('SELECT COUNT(*) FROM academy_drive_files WHERE lesson_id IS NOT NULL')->fetchColumn() === 0, 'exam documents belong to no lesson');

$x = academyExamExtract($db, $drive, $E);
aex($x['importable'] === true && $x['questionCount'] === 3 && $x['keyed'] === 3 && $x['passMark'] === '2/3', 'extract ' . json_encode($x['problems']));
aex(!str_contains(json_encode(array_diff_key($x, ['form' => 1])), 'Correct'), 'the report itself holds no key');

$before = academyCounts($db);
$dry = academyExamImport($db, $drive, $E, 'user:1', false);
aex($dry['dryRun'] === true && academyCounts($db) === $before && (int) $db->query('SELECT COUNT(*) FROM academy_exam_forms')->fetchColumn() === 0, 'dry run saves nothing');
$r = academyExamImport($db, $drive, $E, 'user:1', true);
aex($r['revision'] === 1 && $r['changed'] === true && $r['blueprint'] === 'created', 'stored ' . json_encode($r));
$bp = academyLatestBody($db, 'exam', $E);
aex($bp['questionCount'] === 3 && $bp['passMark'] === 2 && $bp['fixedForm'] === 1 && !str_contains(json_encode($bp), '"answer"'), 'blueprint holds no keys');
aex(academyItem($db, 'exam', $E)['published_revision'] === null, 'the exam stays a draft');
$keys = json_decode((string) $db->query("SELECT keys FROM academy_exam_forms WHERE exam_id = '{$E}'")->fetchColumn(), true);
aex($keys["{$E}-Q001"]['answer'] === 'b' && $keys["{$E}-Q001"]['source'] === 'https://example.org/doc_1', 'keys kept as written, server-side');
$again = academyExamImport($db, $drive, $E, 'user:1', true);
aex($again['changed'] === false && $again['revision'] === 1, 'unchanged form adds no revision');

// Published or not, the feed never carries the form keys, and a fixed form is not rebuilt from the pool.
$db->exec("UPDATE academy_items SET published_revision = revision WHERE id = '{$E}'");
foreach (academyFeedSections($db) as [$path, $data]) {
    if ($path === ['exams']) aex(isset($data[$E]) && !str_contains(json_encode($data), 'Correct') && !isset($data[$E]['sourceDocuments']), 'exam feed has no keys or sources');
}
try { academyExamBuild($db, $E); aex(false, 'fixed form built from the pool'); } catch (RuntimeException $e) { aex(str_contains($e->getMessage(), 'fixed form'), 'fixed form refused'); }
$db->exec("UPDATE academy_items SET published_revision = NULL WHERE id = '{$E}'");

// Append-only.
try { $db->exec('DELETE FROM academy_exam_forms'); aex(false, 'delete allowed'); } catch (PDOException $e) { aex(str_contains($e->getMessage(), 'append-only'), 'exam forms are append-only'); }

// Problems: a key naming a missing option, a question missing from English, a count mismatch. Nothing stored.
$drive->docs['EXAMDOCKEY0001'] = $key(3, "{$E}-Q002");
$drive->docs['EXAMDOCEN00001'] = $form('en', 2);
$x = academyExamExtract($db, $drive, $E);
$p = implode('|', $x['problems']);
aex($x['importable'] === false && str_contains($p, 'Q002: the key names an option') && str_contains($p, 'Q003: in the Arabic form but not the English one'), 'problems ' . $p);
try { academyExamImport($db, $drive, $E, 'user:1', true); aex(false, 'imported with problems'); } catch (InvalidArgumentException $e) { aex(str_contains($e->getMessage(), 'not importable'), 'refused'); }
aex((int) $db->query('SELECT COUNT(*) FROM academy_exam_forms')->fetchColumn() === 1, 'no partial revision');

$st = academyExamStatus($db);
aex(count($st) === 1 && $st[0]['examId'] === $E && $st[0]['stored'] && $st[0]['passMark'] === '2/3' && in_array('exam_coverage', $st[0]['documents'], true), 'status ' . json_encode($st));
echo "Academy exam tests passed\n";
