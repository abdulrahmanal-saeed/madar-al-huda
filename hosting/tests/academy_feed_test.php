<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-feed.php';

/* Published academy feed, exam building and grading. Synthetic placeholder text only. */
function acf(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acfReject(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { acf(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$file = tempnam(sys_get_temp_dir(), 'acf') . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];

function acfPublish(PDO $db, array $owner, string $kind, string $id): void
{
    $item = academyItem($db, $kind, $id);
    academyPublish($db, $owner, $kind, $id, (int) $item['revision']);
}
function acfQuestion(string $id, string $answer, array $eligible, string $word = 'س'): array
{
    return ['id' => $id, 'type' => 'multiple_choice', 'prompt' => ['ar' => "{$word} {$id}", 'en' => "Q {$id}"],
        'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]],
        'answer' => $answer, 'feedback' => ['correct' => ['ar' => 'صح', 'en' => 'ok'], 'incorrect' => ['ar' => 'خطأ', 'en' => 'no']],
        'evidence' => [substr($id, 0, 10) . '-E01'], 'eligibleFor' => $eligible];
}
$lesson = static fn (string $id) => ['id' => $id, 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => "نص {$id}"]]],
    'sourceDocuments' => ['article_ar' => 'SECRETDOCID']];
$save = static fn (string $kind, array $body) => academySave($db, $kind, $body, 0, 'user:9');

// FND-AQD-01 (published): quiz Q01, Q02; exam-only question Q03. FND-PUR-01 (published): quiz Q01 + exam-only Q02. FND-AQD-02: draft only.
foreach (['FND-AQD-01', 'FND-PUR-01', 'FND-AQD-02'] as $id) $save('lesson', $lesson($id));
$save('question', acfQuestion('FND-AQD-01-Q01', 'O02', ['lesson_quiz', 'course_exam', 'final_exam']));
$save('question', acfQuestion('FND-AQD-01-Q02', 'O01', ['lesson_quiz']));
$save('question', acfQuestion('FND-AQD-01-Q03', 'O02', ['course_exam', 'final_exam'], 'سؤالامتحانفقط'));
$save('question', acfQuestion('FND-PUR-01-Q01', 'O01', ['lesson_quiz']));
$save('question', acfQuestion('FND-PUR-01-Q02', 'O02', ['final_exam'], 'سؤالامتحانفقط'));
$save('question', acfQuestion('FND-AQD-02-Q01', 'O01', ['lesson_quiz', 'course_exam']));
$save('quiz', ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q02'], 'questionCount' => 2, 'passMark' => 2]);
$save('quiz', ['id' => 'FND-PUR-01-QUIZ', 'lessonId' => 'FND-PUR-01', 'questionIds' => ['FND-PUR-01-Q01'], 'questionCount' => 1, 'passMark' => 1]);
$save('flashcard', ['id' => 'FND-AQD-01-R01', 'front' => ['ar' => 'سؤال', 'en' => 'Q'], 'back' => ['ar' => 'جواب', 'en' => 'A'], 'sourceDocuments' => ['x' => 'SECRETDOCID']]);
$save('flashcard', ['id' => 'FND-AQD-01-R02', 'front' => ['ar' => 'مسودة', 'en' => 'Draft card'], 'back' => ['ar' => 'ب', 'en' => 'B']]);
$save('activity', ['id' => 'FND-AQD-01-A01', 'lessonId' => 'FND-AQD-01', 'type' => 'matching', 'instructions' => ['ar' => '', 'en' => ''],
    'items' => [['id' => 'N1', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'D1', 'text' => ['ar' => 'ب', 'en' => 'B']]], 'key' => ['N1' => ['D1']]]);
$save('exam', ['id' => 'FND-AQD-EXAM', 'questionCount' => 2, 'passMark' => 2]);
$save('exam', ['id' => 'FND-FINAL', 'questionCount' => 3, 'passMark' => 2, 'distribution' => [['track' => 'AQD', 'count' => 2], ['track' => 'PUR', 'count' => 1]]]);

// Nothing is published yet: the feed is empty.
$empty = academyFeedManifest($db);
acf(count($empty['sections']) === 2 && $empty['bytes'] < 200, 'only empty catalog and exams before publication');
acfReject(fn() => academyExamBuild($db, 'FND-AQD-EXAM'), 'not published');

foreach (['lesson' => ['FND-AQD-01', 'FND-PUR-01'], 'question' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q02', 'FND-AQD-01-Q03', 'FND-PUR-01-Q01', 'FND-PUR-01-Q02'],
    'quiz' => ['FND-AQD-01-QUIZ', 'FND-PUR-01-QUIZ'], 'flashcard' => ['FND-AQD-01-R01'], 'activity' => ['FND-AQD-01-A01'], 'exam' => ['FND-AQD-EXAM', 'FND-FINAL']] as $kind => $ids) {
    foreach ($ids as $id) acfPublish($db, $owner, $kind, $id);
}

// Manifest and parts reassemble to the sections, and hashes are enforced.
$manifest = academyFeedManifest($db);
$all = '';
$byPath = [];
foreach ($manifest['sections'] as $section) {
    $text = '';
    foreach ($section['parts'] as $i => $partHash) {
        $chunk = academyFeedPart($db, $section['id'], $i, $partHash);
        acf($chunk !== null, 'part served for ' . implode('/', $section['path']));
        $text .= $chunk;
    }
    acf(hash('sha256', $text) === $section['hash'], 'section hash');
    $byPath[implode('/', $section['path'])] = json_decode($text, true);
    $all .= $text;
}
acf(academyFeedPart($db, $manifest['sections'][0]['id'], 0, str_repeat('0', 64)) === null, 'wrong part hash refused');
acf(academyFeedPart($db, 'zz', 0, 'zz') === null, 'malformed ids refused');
acf(isset($byPath['lessons/FND/AQD']['FND-AQD-01']) && isset($byPath['lessons/FND/PUR']['FND-PUR-01']), 'published lessons grouped by level and track');
acf($byPath['catalog']['levels']['FND']['AQD'] === ['FND-AQD-01'], 'catalog lists published lessons only');
acf($byPath['catalog']['planned']['ADV'] === 159, 'catalog carries planned counts');

// What must never be in the feed.
acf(!str_contains($all, 'FND-AQD-02'), 'draft lesson and its question never appear');
acf(!str_contains($all, 'SECRETDOCID') && !str_contains($all, 'sourceDocuments'), 'internal document ids stripped');
acf(!str_contains($all, 'سؤالامتحانفقط') && !str_contains($all, 'FND-AQD-01-Q03') && !str_contains($all, 'FND-PUR-01-Q02'), 'exam-only questions never in the feed');
$lessonQuiz = $byPath['lessons/FND/AQD']['FND-AQD-01']['quiz'];
acf(count($lessonQuiz['questions']) === 2 && !array_key_exists('answer', $lessonQuiz['questions'][0]) && !array_key_exists('feedback', $lessonQuiz['questions'][0]), 'quiz questions carry no key');
acf($byPath['quizKeys/FND/AQD']['FND-AQD-01-Q01']['answer'] === 'O02' && array_keys($byPath['quizKeys/FND/AQD']) === ['FND-AQD-01-Q01', 'FND-AQD-01-Q02'], 'lesson quiz keys ship separately');
acf(substr_count($all, '"answer"') === 3, 'answers appear only in the quiz key sections');
$published = $byPath['lessons/FND/AQD']['FND-AQD-01'];
acf(count($published['cards']) === 1 && $published['cards'][0]['id'] === 'FND-AQD-01-R01' && $published['cards'][0]['revision'] === 1, 'published cards ship with the lesson');
acf(!str_contains($all, 'Draft card'), 'an unpublished card never ships');
acf(count($published['activities']) === 1 && $published['activities'][0]['key'] === ['N1' => ['D1']], 'published activities ship with their key (practice, not scored)');
acf(!isset($byPath['lessons/FND/PUR']['FND-PUR-01']['cards']) && !isset($byPath['lessons/FND/PUR']['FND-PUR-01']['activities']), 'lessons without them carry no empty fields');
acf(isset($byPath['exams']['FND-FINAL']) && !isset($byPath['exams']['FND-FINAL']['questionIds']), 'exam blueprints only');

// Withdrawal removes content from the next manifest at once.
academyWithdraw($db, $owner, 'lesson', 'FND-PUR-01', 'test withdrawal');
$after = academyFeedManifest($db);
acf(!str_contains(json_encode($after), 'PUR') || count($after['sections']) < count($manifest['sections']), 'withdrawn lesson leaves the manifest');
$ids = array_map(fn($s) => implode('/', $s['path']), $after['sections']);
acf(!in_array('lessons/FND/PUR', $ids, true), 'withdrawn lesson section gone');
acf($after['sections'][0]['hash'] !== $manifest['sections'][0]['hash'], 'catalog hash changes');

// Exams: built without keys, never partial.
$exam = academyExamBuild($db, 'FND-AQD-EXAM');
acf($exam['questionCount'] === 2 && count($exam['questions']) === 2 && $exam['passMark'] === 2, 'track exam built');
$qids = array_column($exam['questions'], 'id');
sort($qids);
acf($qids === ['FND-AQD-01-Q01', 'FND-AQD-01-Q03'], 'drawn from the track pool for course_exam');
foreach ($exam['questions'] as $q) acf(!array_key_exists('answer', $q) && !array_key_exists('feedback', $q) && !array_key_exists('evidence', $q), 'built exam carries no key');
acf(!str_contains(json_encode($exam), '"answer"'), 'no answer anywhere in a built exam');
acf(array_column($exam['questions'][0]['options'], 'id') !== [] && count($exam['questions'][0]['options']) === 2, 'option ids kept');
acfReject(fn() => academyExamBuild($db, 'FND-FINAL'), 'pool is incomplete');
acfReject(fn() => academyExamBuild($db, 'FND-AQD-01'), 'Unknown exam');
acfReject(fn() => academyExamBuild($db, 'INT-FINAL'), 'not in the Academy');

// Grading: 1/0, no negative marking, no rounding, explanations after submission.
$rev = fn (string $id) => (int) academyItem($db, 'question', $id)['published_revision'];
$answers = fn (string $q1, ?string $q3) => [['id' => 'FND-AQD-01-Q01', 'revision' => $rev('FND-AQD-01-Q01'), 'answer' => $q1],
    ['id' => 'FND-AQD-01-Q03', 'revision' => $rev('FND-AQD-01-Q03'), 'answer' => $q3]];
$g = academyExamGrade($db, 'FND-AQD-EXAM', $answers('O02', 'O02'));
acf($g['score'] === 2 && $g['total'] === 2 && $g['passed'] === true && $g['breakdown']['track']['AQD'] === ['correct' => 2, 'total' => 2], 'perfect score');
acf($g['review'][0]['answer'] === 'O02' && $g['review'][0]['feedback']['correct']['en'] === 'ok', 'explanations returned');
$g = academyExamGrade($db, 'FND-AQD-EXAM', $answers('O02', 'O01'));
acf($g['score'] === 1 && $g['passed'] === false, 'one wrong, threshold not met');
$g = academyExamGrade($db, 'FND-AQD-EXAM', $answers('O01', null));
acf($g['score'] === 0 && $g['review'][1]['given'] === null, 'wrong and unanswered both score zero, never negative');
acf(array_sum(array_column($g['breakdown']['level'], 'total')) === 2, 'breakdown totals');

// Attempts are checked, not trusted.
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', array_slice($answers('O02', 'O02'), 0, 1)), 'exactly 2');
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', [$answers('O02', 'O02')[0], $answers('O02', 'O02')[0]]), 'repeated');
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', [$answers('O02', 'O02')[0], ['id' => 'FND-AQD-01-Q02', 'revision' => $rev('FND-AQD-01-Q02'), 'answer' => 'O01']]), 'not part of this exam');
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', [$answers('O02', 'O02')[0], ['id' => 'FND-AQD-02-Q01', 'revision' => 1, 'answer' => 'O01']]), 'not part of this exam');
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', [$answers('O02', 'O02')[0], ['id' => 'FND-AQD-01-Q03', 'revision' => 9, 'answer' => 'O02']]), 'not part of this exam');
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', [$answers('O02', 'O02')[0], ['id' => 'x', 'revision' => 1]]), 'Invalid');
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', [$answers('O02', 'O02')[0], ['id' => 'FND-AQD-01-Q03', 'revision' => '1', 'answer' => 'O02']]), 'Invalid');

// An attempt stays pinned to the revision the learner saw, even after a correction is published.
$old = $rev('FND-AQD-01-Q01');
$q = academyLatestBody($db, 'question', 'FND-AQD-01-Q01');
$q['answer'] = 'O01';
academySave($db, 'question', $q, $old, 'user:9');
acfPublish($db, $owner, 'question', 'FND-AQD-01-Q01');
acf($rev('FND-AQD-01-Q01') === $old + 1, 'correction published as a new revision');
acf(academyExamGrade($db, 'FND-AQD-EXAM', [['id' => 'FND-AQD-01-Q01', 'revision' => $old, 'answer' => 'O02'], $answers('O02', 'O02')[1]])['score'] === 2, 'old revision graded against its own key');
acf(academyExamGrade($db, 'FND-AQD-EXAM', [['id' => 'FND-AQD-01-Q01', 'revision' => $old + 1, 'answer' => 'O01'], $answers('O02', 'O02')[1]])['score'] === 2, 'new revision graded against the new key');
// A draft revision that was never published cannot be graded against.
$draft = academyLatestBody($db, 'question', 'FND-AQD-01-Q01'); $draft['answer'] = 'O02';
academySave($db, 'question', $draft, $old + 1, 'user:9');
acfReject(fn() => academyExamGrade($db, 'FND-AQD-EXAM', [['id' => 'FND-AQD-01-Q01', 'revision' => $old + 2, 'answer' => 'O02'], $answers('O02', 'O02')[1]]), 'not part of this exam');

// Distribution rules are validated at save time.
acf(academyValidate('exam', ['id' => 'FND-FINAL', 'questionCount' => 3, 'passMark' => 2, 'distribution' => [['track' => 'AQD', 'count' => 1]]]) !== [], 'distribution must add up');
acf(academyValidate('exam', ['id' => 'FND-FINAL', 'questionCount' => 3, 'passMark' => 2, 'distribution' => [['count' => 3]]]) !== [], 'rule needs level or track');
acf(academyValidate('exam', ['id' => 'ACADEMY-FINAL', 'questionCount' => 3, 'passMark' => 2, 'distribution' => [['level' => 'XXX', 'count' => 3]]]) !== [], 'unknown level');

// HTTP layer, run as a separate process because the handlers exit.
$run = function (array $get, string $method, ?string $body = null, ?string $etag = null) use ($file): array {
    $code = '$_SERVER["REQUEST_METHOD"]=$argv[2];require "hosting/admin/academy-feed.php";'
        . '$db=new PDO("sqlite:".$argv[1]);$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);'
        . 'register_shutdown_function(function(){fwrite(STDERR,"HTTP ".(http_response_code()?:200));});'
        . 'serveAcademyFeed($db,$argv[3],json_decode($argv[4],true),$argv[2],$argv[6]===""?null:$argv[6],$argv[5]===""?null:$argv[5]);';
    $p = proc_open(['php', '-r', $code, $file, $method, $get['feed'], json_encode($get), $body ?? '', $etag ?? ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($p);
    preg_match('/HTTP (\d+)/', $err, $m);
    return [(int) ($m[1] ?? 0), $out];
};
[$status, $out] = $run(['feed' => 'academy-manifest'], 'GET');
acf($status === 200 && json_decode($out, true)['protocol'] === 2, 'manifest over HTTP');
acf($run(['feed' => 'academy-manifest'], 'POST')[0] === 405, 'manifest is GET only');
acf($run(['feed' => 'academy-grade'], 'GET')[0] === 405, 'grading is POST only');
acf($run(['feed' => 'academy-part', 'id' => 'a', 'part' => '0', 'hash' => 'b'], 'GET')[0] === 409, 'bad part is a conflict');
acf($run(['feed' => 'academy-part', 'id' => 'a'], 'GET')[0] === 400, 'missing part arguments');
[$status, $out] = $run(['feed' => 'academy-exam', 'exam' => 'FND-AQD-EXAM'], 'GET');
acf($status === 200 && !str_contains($out, '"answer"') && count(json_decode($out, true)['questions']) === 2, 'exam over HTTP carries no key');
[$status, $out] = $run(['feed' => 'academy-exam', 'exam' => 'FND-FINAL'], 'GET');
acf($status === 409 && json_decode($out, true)['code'] === 'INVALID_EXAM_CONFIGURATION', 'incomplete pool is refused with its code, not partially built');
[$status, $out] = $run(['feed' => 'academy-exam', 'exam' => 'nope'], 'GET');
acf($status === 404 && json_decode($out, true)['code'] === 'EXAM_NOT_FOUND', 'unknown exam: EXAM_NOT_FOUND');
[$status, $out] = $run(['feed' => 'academy-exam', 'exam' => 'INT-FINAL'], 'GET');
acf($status === 404 && json_decode($out, true)['code'] === 'EXAM_NOT_FOUND', 'exam not in the Academy');
[$status, $out] = $run(['feed' => 'academy-grade'], 'POST', json_encode(['examId' => 'FND-AQD-EXAM', 'answers' => $answers('O01', 'O02')]));
acf($status === 200 && json_decode($out, true)['score'] === 2, 'grading over HTTP');
[$status, $out] = $run(['feed' => 'academy-grade'], 'POST', str_repeat('x', 70000));
acf($status === 413 && json_decode($out, true)['code'] === 'PAYLOAD_TOO_LARGE', 'oversized body refused');
[$status, $out] = $run(['feed' => 'academy-grade'], 'POST', 'not json');
acf($status === 400 && json_decode($out, true)['code'] === 'BAD_REQUEST', 'bad JSON refused');
$tag = '"' . hash('sha256', $run(['feed' => 'academy-manifest'], 'GET')[1]) . '"';
acf($run(['feed' => 'academy-manifest'], 'GET', null, $tag)[0] === 304, 'ETag honoured');

// Rate limit: the public exam endpoints count requests per visitor and window; other feeds are untouched.
$t0 = 1_800_000_000;
for ($i = 0; $i < ACADEMY_EXAM_RATE_MAX['academy-exam']; $i++) acf(academyRateHit($db, 'academy-exam', '203.0.113.9', $t0 + $i) === 0, 'within the limit');
$wait = academyRateHit($db, 'academy-exam', '203.0.113.9', $t0 + 30);
acf($wait > 0 && $wait <= ACADEMY_EXAM_RATE_WINDOW, 'over the limit waits ' . $wait);
acf(academyRateHit($db, 'academy-exam', '198.51.100.7', $t0 + 30) === 0, 'another visitor is not affected');
acf(academyRateHit($db, 'academy-grade', '203.0.113.9', $t0 + 30) === 0, 'another endpoint has its own count');
acf(academyRateHit($db, 'academy-manifest', '203.0.113.9', $t0) === 0, 'the manifest is not limited');
acf(academyRateHit($db, 'academy-exam', '203.0.113.9', $t0 + ACADEMY_EXAM_RATE_WINDOW + 1) === 0, 'a new window starts clean');
acf((int) $db->query("SELECT COUNT(*) FROM academy_rate_limits WHERE window_start < " . ($t0 + 1))->fetchColumn() === 0, 'expired rows are removed');
acf(!str_contains(json_encode($db->query('SELECT * FROM academy_rate_limits')->fetchAll(PDO::FETCH_ASSOC)), '203.0.113'), 'no address is stored');
// Over HTTP: a visitor already at the limit gets 429 with Retry-After and nothing else is served.
$db->exec("DELETE FROM academy_rate_limits");
$db->prepare('INSERT INTO academy_rate_limits(bucket, window_start, hits) VALUES (?,?,?)')
    ->execute([hash('sha256', 'academy-rate|academy-exam|local'), time(), ACADEMY_EXAM_RATE_MAX['academy-exam']]);
[$status, $out] = $run(['feed' => 'academy-exam', 'exam' => 'FND-AQD-EXAM'], 'GET');
acf($status === 429 && !str_contains($out, 'questions'), 'a visitor over the limit is refused over HTTP');
acf($run(['feed' => 'academy-manifest'], 'GET')[0] === 200, 'the manifest still works for them');

// A quiz item that needs a media asset is served only once its media is marked ready; until then its written
// alternative (Q03-T) takes its slot, so the attempt keeps its count and never holds both.
$media = acfQuestion('FND-AQD-01-Q05', 'O01', ['lesson_quiz']) + ['media' => 'CLIP-01'];
$save('question', $media);
$save('question', acfQuestion('FND-AQD-01-Q05-T', 'O02', ['lesson_quiz'], 'بديلمكتوب') + ['alternativeFor' => 'FND-AQD-01-Q05']);
academySave($db, 'quiz', ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q05'],
    'alternatives' => ['FND-AQD-01-Q05' => 'FND-AQD-01-Q05-T'], 'questionCount' => 2, 'passMark' => 2], (int) academyItem($db, 'quiz', 'FND-AQD-01-QUIZ')['revision'], 'user:9');
acf(academyItem($db, 'question', 'FND-AQD-01-Q05-T')['parent_id'] === 'FND-AQD-01', 'a written alternative belongs to its lesson');
foreach (['question' => ['FND-AQD-01-Q05', 'FND-AQD-01-Q05-T'], 'quiz' => ['FND-AQD-01-QUIZ']] as $kind => $ids) {
    foreach ($ids as $id) acfPublish($db, $owner, $kind, $id);
}
$served = static function () use ($db): array {
    foreach (academyFeedSections($db) as [$path, $data]) {
        if ($path === ['lessons', 'FND', 'AQD']) return array_column($data['FND-AQD-01']['quiz']['questions'], 'id');
    }
    return [];
};
acf(academyIdValid('question', 'FND-AQD-01-Q05-T') && !academyIdValid('question', 'FND-AQD-01-Q05-X'), 'a written alternative has its own stable id');
acf($served() === ['FND-AQD-01-Q01', 'FND-AQD-01-Q05-T'], 'the written alternative is served while the media is not ready');
acf(!academyQuestionFitsExam('FND-AQD-EXAM', 'FND-AQD-01-Q05', $media + ['eligibleFor' => ['course_exam']]), 'an item whose media is not ready never enters an exam');
academySave($db, 'question', $media + ['mediaReady' => true], (int) academyItem($db, 'question', 'FND-AQD-01-Q05')['revision'], 'user:9');
acfPublish($db, $owner, 'question', 'FND-AQD-01-Q05');
acf($served() === ['FND-AQD-01-Q01', 'FND-AQD-01-Q05'], 'the media item is served once its media is ready, never with its alternative');

unlink($file);
echo "Academy feed tests passed\n";
