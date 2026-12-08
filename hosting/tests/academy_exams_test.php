<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../admin/content.php';
require_once __DIR__ . '/../admin/sections.php';
require_once __DIR__ . '/../admin/library-media.php';
require_once __DIR__ . '/../admin/agent.php';
require_once __DIR__ . '/../admin/storage.php';
require_once __DIR__ . '/../admin/academy-exams.php';
require_once __DIR__ . '/../admin/academy-feed.php';
require_once __DIR__ . '/../admin/academy-editor.php';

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
// A fixed form is served as written (its questions, in order, no keys) and graded against the stored key.
$att = academyExamBuild($db, $E);
aex(array_column($att['questions'], 'id') === ["{$E}-Q001", "{$E}-Q002", "{$E}-Q003"] && $att['questionCount'] === 3 && $att['passMark'] === 2, 'fixed form served as written');
aex($att['questions'][0]['revision'] === 1 && $att['questions'][0]['prompt'] === ['ar' => 'سؤال 1؟', 'en' => 'Question 1?'], 'bilingual prompt at the form revision');
aex(!str_contains(json_encode($att), '"answer"') && !str_contains(json_encode($att), 'Because') && !str_contains(json_encode($att), 'lessonId'), 'the attempt carries no key, feedback or lesson link');
$answers = static fn(array $given, int $rev = 1): array => array_map(static fn(string $id, ?string $a): array => ['id' => $id, 'revision' => $rev, 'answer' => $a],
    array_keys($given), array_values($given));
$g = academyExamGrade($db, $E, $answers(["{$E}-Q001" => 'b', "{$E}-Q002" => 'b', "{$E}-Q003" => 'a']));
aex($g['score'] === 2 && $g['total'] === 3 && $g['passed'] === true && $g['breakdown']['level']['ADV']['correct'] === 2, 'graded against the key ' . json_encode($g['breakdown']));
aex($g['review'][2]['correct'] === false && $g['review'][2]['answer'] === 'b' && $g['review'][2]['feedback'] === ['ar' => 'راجع.', 'en' => 'Review.'], 'wrong choice gets the written note');
aex($g['review'][0]['feedback'] === ['ar' => 'شرح.', 'en' => 'Because.'], 'right choice gets the explanation');
aex(academyExamGrade($db, $E, $answers(["{$E}-Q001" => null, "{$E}-Q002" => 'a', "{$E}-Q003" => 'a']))['passed'] === false, 'a failing attempt fails');
try { academyExamGrade($db, $E, $answers(["{$E}-Q001" => 'b', "{$E}-Q002" => 'b'])); aex(false, 'partial attempt graded'); } catch (AcademyExamError $e) { aex($e->errorCode === 'INVALID_ANSWER', 'partial attempt: INVALID_ANSWER'); }
try { academyExamGrade($db, $E, $answers(["{$E}-Q001" => 'b', "{$E}-Q002" => 'b', 'ADV-AQD-01-Q01' => 'b'])); aex(false, 'foreign question graded'); } catch (AcademyExamError $e) { aex($e->errorCode === 'INVALID_QUESTION', 'foreign question: INVALID_QUESTION'); }
try { academyExamGrade($db, $E, $answers(["{$E}-Q001" => 'b', "{$E}-Q002" => 'b', "{$E}-Q003" => 'b'], 2)); aex(false, 'other revision graded'); } catch (AcademyExamError $e) { aex($e->errorCode === 'EXAM_VERSION_NOT_FOUND', 'an unknown form revision is refused with its own code'); }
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

// MCP: status, extract and import never return keys; a real import needs confirmation or a grant that allows exams.
$drive->docs['EXAMDOCKEY0001'] = $key(4);
$drive->docs['EXAMDOCEN00001'] = $form('en', 4);
$drive->docs['EXAMDOCAR00001'] = $form('ar', 4);
$GLOBALS['academy_drive_client'] = $drive;
$mcp = static fn (string $tool, array $args): array => academyDriveAgentCall($db, ['id' => 7], $tool, $args);
$s = $mcp('academy_exams_status', []);
$x = $mcp('academy_exam_extract', ['examId' => $E]);
aex($x['importable'] === true && $x['questionCount'] === 4 && !array_key_exists('form', $x) && $x['keysReturned'] === false, 'MCP extract');
foreach ([$s, $x] as $out) aex(!str_contains(json_encode($out), 'Correct') && !str_contains(json_encode($out), '"answer"'), 'no keys in MCP output');
$d = $mcp('academy_exam_import', ['examId' => $E, 'dryRun' => true]);
aex($d['dryRun'] === true && $d['changed'] === true && (int) $db->query('SELECT COUNT(*) FROM academy_exam_forms')->fetchColumn() === 1, 'MCP dry run');
try { $mcp('academy_exam_import', ['examId' => $E, 'dryRun' => false]); aex(false, 'no confirmation'); } catch (AgentError $e) { aex(str_contains($e->getMessage(), 'confirmation'), 'confirmation required'); }
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$gin = ['label' => 'Exams', 'folders' => ['EXAMFOLDER0001'], 'levels' => ['ADV'], 'kinds' => ['quiz'], 'allowCreate' => true, 'allowUpdate' => true, 'keyId' => 7, 'days' => 1];
$noExams = academyGrantCreate($db, $owner, $gin);
try { $mcp('academy_exam_import', ['examId' => $E, 'dryRun' => false, 'grantId' => $noExams]); aex(false, 'grant without exams'); } catch (AgentError $e) { aex(str_contains($e->getMessage(), 'does not allow exams'), 'exams flag'); }
$fnd = academyGrantCreate($db, $owner, ['levels' => ['FND']] + $gin + ['allowExams' => true]);
try { $mcp('academy_exam_import', ['examId' => $E, 'dryRun' => false, 'grantId' => $fnd]); aex(false, 'level'); } catch (AgentError $e) { aex(str_contains($e->getMessage(), 'outside the allowed levels'), 'exam level'); }
$ok = academyGrantCreate($db, $owner, $gin + ['allowExams' => true]);
$r = $mcp('academy_exam_import', ['examId' => $E, 'dryRun' => false, 'grantId' => $ok]);
aex($r['revision'] === 2 && $r['published'] === false && academyItem($db, 'exam', $E)['published_revision'] === null, 'grant-bound exam import: new revision, still a draft');
aex(!str_contains(json_encode($r), 'Correct'), 'import result holds no key');
// The owner's decisions on the exam page are never replaced by a re-import: unchanged Drive keeps them, changed Drive is a conflict.
$dec = academyExamDecide($db, $owner, $E, 2, [], 3);
aex($dec['formRevision'] === 3 && $dec['passMark'] === 3, 'owner pass-mark decision ' . json_encode($dec));
$kept = academyExamImport($db, $drive, $E, 'user:1', true);
aex($kept['changed'] === false && $kept['revision'] === 3 && str_starts_with($kept['blueprint'], 'kept'), 'unchanged Drive keeps the owner form ' . json_encode($kept));
aex(academyLatestBody($db, 'exam', $E)['fixedForm'] === 3, 'the exam still points at the owner form');
$drive->docs['EXAMDOCAR00001'] = json_decode(str_replace('سؤال 1؟', 'سؤال 1 بعد التعديل؟', json_encode($form('ar', 4), JSON_UNESCAPED_UNICODE)), true);
try { academyExamImport($db, $drive, $E, 'user:1', true); aex(false, 'owner form replaced'); } catch (InvalidArgumentException $e) { aex(str_contains($e->getMessage(), 'conflict'), 'a changed Drive copy is a conflict'); }
aex((int) $db->query("SELECT MAX(revision) FROM academy_exam_forms WHERE exam_id = '{$E}'")->fetchColumn() === 3, 'nothing stored on conflict');
$drive->docs['EXAMDOCAR00001'] = $form('ar', 4);
try { $mcp('academy_exam_extract', ['examId' => 'FND-AQD-01']); aex(false, 'bad id'); } catch (AgentError $e) { aex(true, ''); }

// Bilingual papers (one paper in both languages, its own key): the three real layouts, synthetic wording.
$B = 'INT-AQD-EXAM';
$paper = aexDoc([['TITLE', "{$B} — امتحان"], [$n, 'تعليمات الطالب: 3 أسئلة. النجاح 2/3.'], [$n, 'Learner instructions: 3 questions. Pass at 2/3.'],
    ['HEADING_2', 'القسم الأول / Section A: candidate items'],
    [$n, "{$B}-Q01"], [$n, 'سؤال أول؟ / First question?'], [$n, 'A — خيار أ / Option A'], [$n, 'B — خيار ب / Option B'],
    [$n, "{$B}-Q02"], [$n, 'سؤال ثان؟'], [$n, 'Second question?'], [$n, 'A. أول / First'], [$n, 'B. ثان / Second'],
    ['HEADING_2', 'القسم الثاني: أسئلة مؤجلة لا تحتسب / Section B: held items — do not score'],
    ['HEADING_2', "{$B}-Q03"], [$n, 'سؤال ثالث؟'], [$n, 'Third question?'], [$n, 'a. جواب أ.'], [$n, 'Answer a.'], [$n, 'b. جواب ب.'], [$n, 'Answer b.'],
    [$n, 'نهاية الامتحان / End of examination']]);
$bkey = static fn(string $q2display, string $q3text): array => aexDoc([['TITLE', "{$B} — Question bank"],
    [$n, "{$B}-Q01 | INT-AQD-01 | موضوع / Topic | فهم | multiple_choice | INT-AQD-01-E01"], [$n, 'Correct answer: B'], [$n, 'شرح. / Because.'],
    [$n, "{$B}-Q02 | lesson_id INT-AQD-02 | original INT-AQD-02-Q01 | type MCQ"], [$n, 'سؤال ثان؟'], [$n, 'A [ONE] أول / First'], [$n, 'B [TWO] ثان / Second'],
    [$n, "answer_key=TWO; display_key={$q2display}; points=1."], [$n, 'explanation_correct AR/EN: شرح. Because.'],
    ['HEADING_2', "{$B}-Q03 | مؤجل / HELD | فهم | INT-AQD-03"], [$n, 'الأصل / Origin: Q01; الأدلة / Evidence: E01'],
    [$n, "المفتاح / Key: a — {$q3text} / Answer a."], [$n, 'التفسير عند الصواب / Correct feedback: شرح.'], [$n, 'Explanation.'],
    [$n, 'مفتاح نسخة العرض الثابتة / Display-order key:'], [$n, 'Q01 B | Q02 B | Q03 A'],
    [$n, 'تغطية الدروس / Coverage'], [$n, 'INT-AQD-01: 1 أسئلة / items'], [$n, 'INT-AQD-02: 1 أسئلة / items'], [$n, 'INT-AQD-03: 1 أسئلة / items']]);
$tree['BILFOLDER00001'] = [$file('BILPAPER00001', "{$B} - 01 - Learner Paper AR EN"), $file('BILKEY000001', "{$B} - 02 - Question Bank & Answer Key")];
$bd = new AcademyFakeDrive($tree, ['BILPAPER00001' => $paper, 'BILKEY000001' => $bkey('B', 'جواب أ.')]);
$job = academyDriveScanStart($db, 'BILFOLDER00001', 'user:1');
do { $j = academyDriveScanStep($db, $bd, $job, 50); } while ($j['status'] === 'running');
$bp = $db->query("SELECT part FROM academy_drive_files WHERE file_id IN ('BILPAPER00001','BILKEY000001') ORDER BY part")->fetchAll(PDO::FETCH_COLUMN);
aex($bp === ['exam_key', 'exam_paper'], 'bilingual paper classified ' . json_encode($bp));
$bx = academyExamExtract($db, $bd, $B);
aex($bx['importable'] === true && $bx['questionCount'] === 3 && $bx['passMark'] === '2/3' && $bx['held'] === ["{$B}-Q03"], 'bilingual extract ' . json_encode($bx['problems']));
$q2 = $bx['form']['questions'][1];
aex($q2['prompt'] === ['ar' => 'سؤال ثان؟', 'en' => 'Second question?'] && $q2['options'][1]['text'] === ['ar' => 'ثان', 'en' => 'Second'] && $bx['form']['questions'][2]['options'][0]['text']['en'] === 'Answer a.', 'both languages kept as written');
aex($bx['form']['keys']["{$B}-Q02"]['answer'] === 'b' && $bx['form']['keys']["{$B}-Q01"]['explanation'] === ['ar' => 'شرح.', 'en' => 'Because.'], 'keys read');
aex(!str_contains(json_encode(array_diff_key($bx, ['form' => 1])), 'Because'), 'the bilingual report holds no key');
// A display key that disagrees with the answer id, or a key text that differs from the option, is refused.
$bad = academyExamExtract($db, new AcademyFakeDrive($tree, ['BILPAPER00001' => $paper, 'BILKEY000001' => $bkey('A', 'جواب آخر')]), $B);
$joined = implode(' | ', $bad['problems']);
aex($bad['importable'] === false && str_contains($joined, 'display key and answer id disagree') && str_contains($joined, 'display-order table') && str_contains($joined, "answer text differs"), 'disagreements refused: ' . $joined);
// An English option may contain the Arabic honorific without becoming an Arabic line.
[$honorificPaper, , $honorificProblems] = academyParseExamPaperLines([
    [$n, 'ADV-AQD-EXAM-Q01'], [$n, 'سؤال؟ / Question?'],
    [$n, 'c — نص عربي'], [$n, 'An English sentence with ﷺ in it.'],
], 'ADV-AQD-EXAM');
aex($honorificProblems === [] && $honorificPaper['ADV-AQD-EXAM-Q01']['options']['c']['en'] === 'An English sentence with ﷺ in it.', 'English continuation with honorific is retained');
[$inline, $inlineFacts, $inlineProblems] = academyParseExamPaperLines([
    [$n, 'النجاح 1/1'], [$n, '1 سؤال'],
    [$n, 'FND-PUR-EXAM-Q01 | سؤال؟ / Question?'],
    [$n, 'A جواب / Answer'], [$n, 'B بديل / Alternative'],
], 'FND-PUR-EXAM');
aex($inlineProblems === [] && $inlineFacts['pass'] === [1, 1], 'compact bilingual paper facts');
// A closing «end of paper» line ends the last question instead of being reported as unplaced.
[, , $endProblems] = academyParseExamPaperLines([
    [$n, 'FND-PUR-EXAM-Q01 | سؤال؟ / Question?'], [$n, 'A جواب / Answer'], [$n, 'B بديل / Alternative'],
    [$n, 'نهاية ورقة الأسئلة | End of paper'],
], 'FND-PUR-EXAM');
aex($endProblems === [], 'end-of-paper line closes the paper: ' . json_encode($endProblems, JSON_UNESCAPED_UNICODE));
// Options with no letters (amounts, percentages) are the same in both languages; an `O01` label is an option.
[$numPaper, , $numProblems] = academyParseExamPaperLines([
    [$n, 'INT-ZAK-EXAM-Q01'], [$n, 'كم المقدار؟ / What is the amount?'],
    [$n, 'O01  600'], [$n, 'O02  25% (1/4)'],
], 'INT-ZAK-EXAM');
aex($numProblems === [] && $numPaper['INT-ZAK-EXAM-Q01']['options'] === ['O01' => ['ar' => '600', 'en' => '600'], 'O02' => ['ar' => '25% (1/4)', 'en' => '25% (1/4)']]
    && $numPaper['INT-ZAK-EXAM-Q01']['prompt'] === ['ar' => 'كم المقدار؟', 'en' => 'What is the amount?'], 'language-neutral options: ' . json_encode($numPaper, JSON_UNESCAPED_UNICODE));
// An English prompt that quotes an Arabic word keeps its English side.
aex(academyExamBi('ما حكم الميم في كلمة؟ / What is the rule of the mim in كلمة؟') === ['ar' => 'ما حكم الميم في كلمة؟', 'en' => 'What is the rule of the mim in كلمة؟'], 'English side quoting Arabic');
aex($inline['FND-PUR-EXAM-Q01']['prompt'] === ['ar' => 'سؤال؟', 'en' => 'Question?'], 'inline question prompt retained');
aex($inline['FND-PUR-EXAM-Q01']['options']['b'] === ['ar' => 'بديل', 'en' => 'Alternative'], 'space-separated bilingual options retained');
$compactPaper = [[$n, 'النجاح 1/1'], [$n, '1 سؤال'], [$n, 'FND-PUR-EXAM-Q01 | سؤال؟ / Question?'],
    [$n, 'A جواب / Answer'], [$n, 'B بديل / Alternative']];
$compactKey = [[$n, 'FND-PUR-EXAM-Q01 | A | FND-PUR-01 | E01,E04 | معرفة / Recall'],
    [$n, 'شرح. / Explanation.'], [$n, 'خريطة التغطية / Coverage matrix'], [$n, 'FND-PUR-01 — عنوان — 1 سؤال']];
[$compactForm, $compactProblems] = academyParseExamBilingual('FND-PUR-EXAM', $compactPaper, $compactKey);
aex($compactProblems === [] && $compactForm['keys']['FND-PUR-EXAM-Q01']['answer'] === 'a', 'compact answer key joins with paper');
aex($compactForm['keys']['FND-PUR-EXAM-Q01']['explanation'] === ['ar' => 'شرح.', 'en' => 'Explanation.'] && $compactForm['keys']['FND-PUR-EXAM-Q01']['evidence'] === 'E01,E04', 'compact explanation and evidence preserved');
aex($compactForm['questions'][0]['skill'] === ['ar' => 'معرفة', 'en' => 'Recall'], 'compact skill preserved');
$compactKey[3][1] = 'FND-PUR-01 — عنوان — 2 أسئلة';
[$badCompact, $badCompactProblems] = academyParseExamBilingual('FND-PUR-EXAM', $compactPaper, $compactKey);
aex($badCompact === null && str_contains(implode(' ', $badCompactProblems), 'coverage lists'), 'compact coverage mismatch refused');
// Foundation exam layouts with declared stable ids and source-question links.
$E2 = 'FND-FST-EXAM';
$paper2 = [[$n, 'النجاح 2/2'], [$n, '2 سؤال'], [$n, "{$E2}-Q01"],
    [$n, 'سؤال؟ / Question?'], [$n, 'A — جواب / Answer'], [$n, 'B — بديل / Alternative'], [$n, 'C — ثالث / Third'],
    [$n, "{$E2}-Q02"], [$n, 'الوقت؟ / Time?'], [$n, 'A — 05:00'], [$n, 'B — 04:45'], [$n, 'C — 06:20']];
$key2 = [[$n, 'A/B/C correspond to question_id-O01/O02/O03, regardless of display order.'],
    [$n, 'التغطية: FND-FST-01: 1 | FND-FST-02: 1'],
    [$n, "{$E2}-Q01 | FND-FST-01-Q03 | FND-FST-01-E01 | فهم / understanding"],
    [$n, "Key B ({$E2}-Q01-O02) — بديل / Alternative"],
    [$n, 'التفسير / Explanation: شرح. / Explanation.'], [$n, 'عند الخطأ / Incorrect: راجع. / Review.'],
    [$n, "{$E2}-Q02 | FND-FST-02-Q01 | E01,E02 | MCQ | application"],
    [$n, "Key A ({$E2}-Q02-O01) — 05:00"],
    [$n, 'صحيح: شرح. / Correct. خطأ: راجع. / Retry.']];
[$stableForm, $stableProblems] = academyParseExamBilingual($E2, $paper2, $key2);
aex($stableProblems === [], 'stable form: ' . json_encode($stableProblems));
aex($stableForm['questions'][0]['originalId'] === 'FND-FST-01-Q03' && $stableForm['questions'][0]['options'][1]['id'] === "{$E2}-Q01-O02", 'source question and stable option id preserved');
aex($stableForm['keys']["{$E2}-Q01"]['answer'] === "{$E2}-Q01-O02" && $stableForm['keys']["{$E2}-Q02"]['explanation']['en'] === 'Correct.', 'stable key and feedback preserved');
aex($stableForm['questions'][1]['options'][0]['text'] === ['ar' => '05:00', 'en' => '05:00'], 'numeric option invariant');
$key2[3][1] = "Key B ({$E2}-Q01-O01) — بديل / Alternative";
[$badStable, $badStableProblems] = academyParseExamBilingual($E2, $paper2, $key2);
aex($badStable === null && str_contains(implode(' ', $badStableProblems), 'display key and answer id disagree'), 'wrong stable id refused');
// Explicit pipe-delimited bilingual paper and labelled key used by Quranic/Hadith sciences.
$E3 = 'FND-QUR-EXAM';
$paper3 = [[$n, 'Pass: 1/1'], [$n, '1 question'], [$n, "{$E3}-Q01"],
    [$n, 'سؤال؟ | Question?'], [$n, 'A. جواب | Answer'], [$n, 'B. بديل | Alternative']];
$key3 = [[$n, 'Coverage / التغطية'], [$n, 'FND-QUR-01: عنوان | Title — 1 question (1).'],
    [$n, "{$E3}-Q01 | source: FND-QUR-01-Q02 | objective: O1 | difficulty: فهم"],
    [$n, 'Answer: A. جواب | Answer'], [$n, 'Feedback: شرح. | Explanation.'],
    [$n, 'Evidence: FND-QUR-01-E01'], [$n, 'Review: FND-QUR-01.']];
[$pipeForm, $pipeProblems] = academyParseExamBilingual($E3, $paper3, $key3);
aex($pipeProblems === [] && $pipeForm['keys']["{$E3}-Q01"]['answer'] === 'a', 'pipe exam form ' . json_encode($pipeProblems));
aex($pipeForm['keys']["{$E3}-Q01"]['evidence'] === 'FND-QUR-01-E01' && $pipeForm['questions'][0]['originalId'] === 'FND-QUR-01-Q02', 'pipe source ids preserved');
$key3[3][1] = 'Answer: A. جواب | Wrong wording';
[$badPipe, $badPipeProblems] = academyParseExamBilingual($E3, $paper3, $key3);
aex($badPipe === null && str_contains(implode(' ', $badPipeProblems), 'explicit en answer text differs'), 'English answer mismatch refused');
aex(academyExamBi('15 / 15') === ['ar' => '15', 'en' => '15'] && academyExamBi('5g') === ['ar' => '5g', 'en' => '5g'], 'shared numerical choices kept verbatim');
// Stable O-identifiers in the paper, and explicit source metadata in the key.
$eid = 'INT-ETH-EXAM';
$pp = [[$n, 'النجاح 1/1'], [$n, '1 سؤال'], [$n, "{$eid}-Q01"],
    [$n, 'سؤال؟ / Question?'], [$n, 'O01 جواب / Answer'], [$n, 'O02 — بديل / Alternative']];
$kk = [[$n, "{$eid}-Q01"], [$n, 'سؤال؟ / Question?'], [$n, 'O01 جواب / Answer'],
    [$n, 'O02 — بديل / Alternative'], [$n, 'lesson_id=INT-ETH-01; origin=INT-ETH-01-Q02'],
    [$n, 'answer_key=O02; source_key=O01'], [$n, 'صحيح: شرح. Correct: Explanation. خطأ: راجع. Incorrect: Review.']];
[$ff, $ee] = academyParseExamBilingual($eid, $pp, $kk);
aex($ee === [] && $ff['keys']["{$eid}-Q01"]['answer'] === 'O02', 'O-code exam ' . json_encode($ee));
aex($ff['questions'][0]['originalId'] === 'INT-ETH-01-Q02' && $ff['questions'][0]['options'][1]['id'] === 'O02', 'source and O-code preserved');
// Numbered learner paper is aligned to the bank only when both wording and options match.
$eid = 'INT-QUR-EXAM';
$pp = [[$n, 'النجاح 1/1'], [$n, '1 سؤال'], [$n, '1. سؤال؟ / Question?'], [$n, 'A. جواب / Answer'], [$n, 'B. بديل / Alternative']];
$kk = [[$n, "{$eid}-Q01 | INT-QUR-01 | O1"], [$n, 'Source item: INT-QUR-01-Q02 | Tags: test'],
    [$n, 'Prompt AR/EN: سؤال؟ / Question?'], [$n, 'A [O02] جواب / Answer'], [$n, 'B [O01] بديل / Alternative'],
    [$n, 'Answer key: O02 (عرض الطالب A)']];
[$ff, $ee] = academyParseExamBilingual($eid, $pp, $kk);
aex($ee === [] && $ff['keys']["{$eid}-Q01"]['answer'] === 'O02', 'numbered paper stable key ' . json_encode($ee));
$kk[2][1] = 'Prompt AR/EN: سؤال آخر؟ / Different question?';
[$ff, $ee] = academyParseExamBilingual($eid, $pp, $kk);
aex($ff === null && str_contains(implode(' ', $ee), 'numbered paper prompt'), 'numbered prompt mismatch refused');
$kk[2][1] = 'Prompt AR/EN: سؤال؟ / Question?';
$kk[3][1] = 'A [O02] جواب / Different wording';
[$ff, $ee] = academyParseExamBilingual($eid, $pp, $kk);
aex($ff === null && str_contains(implode(' ', $ee), 'repeated bank option'), 'numbered option mismatch refused');
$eid = 'INT-PUR-EXAM';
$pp = [[$n, 'النجاح 1/1'], [$n, '1 سؤال'], [$n, "1. {$eid}-Q01"], [$n, 'سؤال؟ / Question?'], [$n, 'A — جواب / Answer'], [$n, 'B — بديل / Alternative']];
$kk = [[$n, "{$eid}-Q01 | source_question_id=INT-PUR-01-Q01 | lesson_id=INT-PUR-01"],
    [$n, 'A | OPT_A — جواب / Answer'], [$n, 'B | OPT_B — بديل / Alternative'], [$n, 'correct_option_id=OPT_B | display_key=B']];
[$ff, $ee] = academyParseExamBilingual($eid, $pp, $kk);
aex($ee === [] && $ff['keys']["{$eid}-Q01"]['answer'] === 'OPT_B', 'numbered header and OPT key ' . json_encode($ee));
$eid = 'ADV-PUR-EXAM';
$pp = [[$n, 'النجاح المقترح بعد الاعتماد 1/1'], [$n, '1 سؤال'], [$n, "{$eid}-Q01 | ADV-PUR-01"], [$n, 'سؤال؟ / Question?'], [$n, 'a. جواب / Answer'], [$n, 'b. بديل / Alternative']];
$kk = [[$n, "{$eid}-Q01 | ADV-PUR-01 | O1"], [$n, 'المفتاح المقترح / Proposed key: b — بديل / Alternative']];
[$ff, $ee] = academyParseExamBilingual($eid, $pp, $kk);
aex($ee === [] && $ff['keys']["{$eid}-Q01"]['answer'] === 'b' && $ff['questions'][0]['prompt']['ar'] === 'سؤال؟', 'proposed key and lesson header ' . json_encode($ee));
aex(academyExamBi('375 U / 375 U') === ['ar' => '375 U', 'en' => '375 U'], 'hypothetical unit preserved');

// Generic layouts (synthetic wording): names, combined paper+key with stable option ids, header keys, short keys,
// alternating feedback, «end of assessment».
foreach (['ADV-PUR-EXAM - Questions AR-EN' => 'exam_paper', 'ADV-PUR-EXAM - 01 - Exam Questions' => 'exam_paper', 'ADV-PUR-EXAM - 01 - Student Assessment AR EN' => 'exam_paper',
    'ADV-PUR-EXAM - Course Exam' => 'exam_paper', 'ADV-PUR-EXAM - ورقة الطالب' => 'exam_paper', 'امتحان المسار ADV-PUR-EXAM' => 'exam_paper',
    'ADV-PUR-EXAM - Answer Key & Blueprint' => 'exam_key', 'ADV-PUR-EXAM - 02 - Answer Key and Blueprint' => 'exam_key', 'ADV-PUR-EXAM - 03 - Blueprint & Review' => 'exam_review',
    '01 - ACADEMY-FINAL - Exam AR' => 'exam_ar', '02 - ACADEMY-FINAL - Exam EN' => 'exam_en', '08 - ACADEMY-FINAL - Results & Scoring' => 'exam_results',
    '09 - ACADEMY-FINAL - Certificate Specifications' => 'exam_certificate', 'ADV-PUR-EXAM notes' => 'exam_other'] as $name => $want) {
    aex((academyDriveExamPart($name)[1] ?? null) === $want, "{$name} → " . json_encode(academyDriveExamPart($name)));
}
aex(academyExamBiFeedback('أول. / First. ثان | Second.') === ['ar' => 'أول. ثان', 'en' => 'First. Second.'], 'alternating feedback split: ' . json_encode(academyExamBiFeedback('أول. / First. ثان | Second.'), JSON_UNESCAPED_UNICODE));
aex(academyExamBiFeedback('شرح. / Because.') === ['ar' => 'شرح.', 'en' => 'Because.'], 'plain feedback unchanged');
$C = 'ADV-PUR-EXAM';
$combined = [['TITLE', 'امتحان / Exam'], [$n, "{$C} | 2 سؤال. النجاح 1/2. Pass 1/2."],
    [$n, "{$C}-Q01 | فهم | origin ADV-PUR-01-Q01"], [$n, 'سؤال أول؟'], [$n, 'First question?'], [$n, "{$C}-Q01-a: أ | A"], [$n, "{$C}-Q01-b: ب | B"],
    [$n, "{$C}-Q02 | تحليل | origin ADV-PUR-02-Q03"], [$n, 'سؤال ثان؟'], [$n, 'Second question?'], [$n, "{$C}-Q02-a: أ | A"], [$n, "{$C}-Q02-b: ب | B"],
    [$n, 'مفتاح الإجابة والتغذية الراجعة | Answer key and feedback'],
    [$n, "{$C}-Q01 | {$C}-Q01-b"], [$n, 'Correct: شرح. | Because.'], [$n, 'Incorrect: راجع. | Review.'], [$n, 'Evidence: ADV-PUR-01-E01'], [$n, 'Origin: ADV-PUR-01-Q01 — https://example.org/q'],
    [$n, "{$C}-Q02 | {$C}-Q02-a"], [$n, 'Correct: شرح. | Because.'], [$n, 'Incorrect: راجع. | Review.'], [$n, 'Origin: ADV-PUR-02-Q03 — https://example.org/q']];
aex(academyExamDetectRole($combined, $C) === 'combined', 'combined document detected from its content');
[$cp, $ck] = academyExamSplitCombined($combined, $C);
[$cf, $ce] = academyParseExamBilingual($C, $cp, $ck);
aex($ce === [], 'combined exam ' . json_encode($ce, JSON_UNESCAPED_UNICODE));
aex($cf['questions'][0]['options'][1]['id'] === "{$C}-Q01-b" && $cf['keys']["{$C}-Q01"]['answer'] === "{$C}-Q01-b" && $cf['keys']["{$C}-Q01"]['displayAnswer'] === 'b', 'stable option id kept apart from its display letter');
aex($cf['questions'][1]['lessonId'] === 'ADV-PUR-02' && $cf['questions'][1]['originalId'] === 'ADV-PUR-02-Q03' && $cf['questions'][0]['prompt'] === ['ar' => 'سؤال أول؟', 'en' => 'First question?'], 'catalogue header is not the prompt');
$tree['COMBFOLDER0001'] = [$file('COMBDOC000001', "{$C} - Course Exam")];
$cx = academyExamExtract($db, $scanned = (function () use ($db, $tree, $combined): AcademyFakeDrive {
    $d = new AcademyFakeDrive($tree, ['COMBDOC000001' => aexDoc($combined)]);
    $job = academyDriveScanStart($db, 'COMBFOLDER0001', 'user:1');
    do { $j = academyDriveScanStep($db, $d, $job, 50); } while ($j['status'] === 'running');
    return $d;
})(), $C);
aex($cx['importable'] === true && $cx['questionCount'] === 2 && ($cx['combined'] ?? false) === true, 'combined extract ' . json_encode($cx['problems']));
// Wrong stable id in a combined key is refused.
$wrong = $combined; $wrong[13] = [$n, "{$C}-Q01 | {$C}-Q02-b"];
[$wf, $we] = academyParseExamBilingual($C, ...academyExamSplitCombined($wrong, $C));
aex($wf === null && str_contains(implode(' ', $we), 'another question'), 'stable id of another question refused');

// Header keys ("correct=b", "key b"), "الإجابة / Answer", feedback with an English continuation line, short keys.
$H = 'ADV-HAJ-EXAM';
$hp = [[$n, 'Proposed pass after approval: 2/2'], ['HEADING_1', "{$H}-Q01"], [$n, 'سؤال؟'], [$n, 'Question?'], [$n, 'A. 9000'], [$n, 'B. 12000'],
    [$n, "{$H}-Q02 | ADV-HAJ-02"], [$n, 'سؤال ثان؟ | Second?'], [$n, 'a) أ | A'], [$n, 'b) ب | B'], [$n, 'انتهى الاختبار / End of assessment.']];
$hk = [[$n, "{$H}-Q01 | lesson ADV-HAJ-01 | OBJ1 | تحليل/Analysis | source ADV-HAJ-01-Q03 | correct=b | E03"], [$n, 'شرح. / Because.'], [$n, 'مراجعة / Review: الدرس.'],
    [$n, "{$H}-Q02 | lesson_id=ADV-HAJ-02 | review_status=draft"], [$n, 'source_question_id=ADV-HAJ-02-Q01; evidence_ref=ADV-HAJ-02-E03.'],
    [$n, 'answer_key=a; accepted_alternatives=none; points=1'], [$n, 'الإجابة / Answer: أ | A'],
    [$n, 'صواب / Correct: صحيح لأن. | Right because.'], [$n, 'خطأ / Incorrect: راجع. / Review. شرح | Explained.'], [$n, 'Quiz source: https://example.org/q'],
    [$n, 'المفاتيح المختصرة / Key: Q01=b, Q02=a, Q03=c.']];
[$hf, $he] = academyParseExamBilingual($H, $hp, $hk);
aex($he === [], 'header and short keys ' . json_encode($he, JSON_UNESCAPED_UNICODE));
$hq = $hf['keys'];
aex($hq["{$H}-Q01"]['answer'] === 'b' && $hq["{$H}-Q01"]['explanation'] === ['ar' => 'شرح.', 'en' => 'Because.'] && $hq["{$H}-Q01"]['evidence'] === 'E03' && $hq["{$H}-Q01"]['reviewNote'] === 'مراجعة / Review: الدرس.', 'header key ' . json_encode($hq["{$H}-Q01"], JSON_UNESCAPED_UNICODE));
aex($hq["{$H}-Q02"]['answer'] === 'a' && $hq["{$H}-Q02"]['incorrect'] === ['ar' => 'راجع. شرح', 'en' => 'Review. Explained.'] && $hq["{$H}-Q02"]['evidence'] === 'ADV-HAJ-02-E03' && $hf['questions'][1]['originalId'] === 'ADV-HAJ-02-Q01', 'labelled key ' . json_encode($hq["{$H}-Q02"], JSON_UNESCAPED_UNICODE));
aex($hf['questions'][0]['options'][0]['text'] === ['ar' => '9000', 'en' => '9000'] && $hf['questions'][0]['lessonId'] === 'ADV-HAJ-01' && $hf['passMark'] === 2, 'numeric option and lesson');
$hk2 = $hk; $hk2[10] = [$n, 'المفاتيح المختصرة / Key: Q01=a, Q02=a, Q03=c.'];
aex(academyParseExamBilingual($H, $hp, $hk2)[0] === null, 'short key that disagrees is refused');
$hk3 = $hk; $hk3[10] = [$n, 'المفتاح المختصر: b, a'];
aex(academyParseExamBilingual($H, $hp, $hk3)[1] === [], 'positional short key checked');
$hk3[10] = [$n, 'المفتاح المختصر: b, b'];
aex(academyParseExamBilingual($H, $hp, $hk3)[0] === null, 'positional short key that disagrees is refused');
// A form with an item held for review is neither served nor scored.
$heldQ = [['id' => "{$E}-Q001", 'held' => true, 'prompt' => ['ar' => 'س', 'en' => 'Q'], 'options' => [['id' => 'a', 'text' => ['ar' => 'أ', 'en' => 'A']]]]];
$db->prepare('INSERT INTO academy_exam_forms(exam_id, revision, content_sha256, question_count, pass_mark, pass_total, questions, keys, sources, actor, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['HELD-TEST', 1, 'x', 1, 1, 1, json_encode($heldQ), json_encode(["{$E}-Q001" => ['answer' => 'a']]), '{}', 'test', time()]);
try { academyExamFixedForm($db, 'HELD-TEST', 1); aex(false, 'held form served'); } catch (RuntimeException $e) { aex(str_contains($e->getMessage(), 'held'), 'held form refused'); }
echo "Academy exam tests passed\n";
