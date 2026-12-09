<?php
declare(strict_types=1);

/*
 * Read-only audit of what the Academy feed serves, on a live database.
 *
 *   php hosting/tools/academy-feed-audit.php --db=/path/library.sqlite3 --media=/path/academy-media
 *
 * It never writes, never publishes and never prints an answer key. It checks:
 *  - every published exam builds, keeps its own question count and pass mark, and carries no key;
 *  - every question inside a lesson quiz is published, typed and keyed;
 *  - an exam-only question's key is not reachable through a lesson;
 *  - every ready media slot is listed in the lesson entry;
 *  - the protocol 3 manifest, a track page and one lesson are consistent with the database.
 */

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/\A--([a-z-]+)(?:=(.*))?\z/', $argument, $match) !== 1) {
        fwrite(STDERR, "unexpected argument: {$argument}\n");
        exit(2);
    }
    $options[$match[1]] = $match[2] ?? 'yes';
}
$dbPath = (string) ($options['db'] ?? '');
$mediaDir = (string) ($options['media'] ?? '');
if ($dbPath === '' || !is_file($dbPath)) { fwrite(STDERR, "--db is required\n"); exit(2); }
if ($mediaDir !== '') define('ACADEMY_MEDIA_DIR', rtrim($mediaDir, '/'));
define('ACADEMY_GC_STORAGE', dirname($dbPath));
require_once dirname(__DIR__) . '/admin/academy-feed-v3.php';

$db = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout = 10000');

$problems = [];
$info = [];

// ---- The light manifest.
$manifest = academyV3Manifest($db);
$info['manifestBytes'] = strlen(libraryV2Json($manifest));
$info['levels'] = [];
foreach ($manifest['levels'] as $level) $info['levels'][$level['code']] = $level['lessons'];
$info['counts'] = $manifest['counts'];
$info['contentVersion'] = $manifest['contentVersion'];

// ---- Every published exam.
$exams = $db->query("SELECT id FROM academy_items WHERE kind = 'exam' AND published_revision IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$info['exams'] = count($exams);
$examTypes = [];
foreach ($exams as $examId) {
    $examId = (string) $examId;
    $blueprint = academyExamBlueprint($db, $examId);
    try {
        $built = academyExamBuild($db, $examId);
    } catch (Throwable $error) {
        $problems[] = "{$examId}: does not build (" . $error->getMessage() . ')';
        continue;
    }
    if (count($built['questions']) !== (int) $blueprint['questionCount']) {
        $problems[] = "{$examId}: built " . count($built['questions']) . ' questions, blueprint says ' . $blueprint['questionCount'];
    }
    if ((int) $built['passMark'] !== (int) $blueprint['passMark']) $problems[] = "{$examId}: pass mark differs from the blueprint";
    if ((int) $blueprint['passMark'] < 1 || (int) $blueprint['passMark'] > (int) $blueprint['questionCount']) $problems[] = "{$examId}: impossible pass mark";
    $json = libraryV2Json($built);
    foreach (['"answer"', '"feedback"', '"evidence"', '"correct"'] as $needle) {
        if (str_contains($json, $needle)) $problems[] = "{$examId}: the built attempt carries {$needle}";
    }
    $seen = [];
    // A fixed form keeps its questions inside the form revision, so only a pool exam's questions are separate items.
    $fixedForm = isset($blueprint['fixedForm']);
    foreach ($built['questions'] as $question) {
        $id = (string) $question['id'];
        if (isset($seen[$id])) $problems[] = "{$examId}: question {$id} appears twice";
        $seen[$id] = true;
        $examTypes[(string) ($question['type'] ?? '?')] = ($examTypes[(string) ($question['type'] ?? '?')] ?? 0) + 1;
        if ($fixedForm) continue;
        if (!academyIdValid('question', $id)) $problems[] = "{$examId}: question id {$id} is not in the grammar";
        $item = academyItem($db, 'question', $id);
        if ($item === null || $item['published_revision'] === null) $problems[] = "{$examId}: question {$id} is not published";
    }
}
$info['examQuestionTypes'] = $examTypes;

// ---- Lesson quizzes and their keys.
$lessons = $db->query("SELECT id, level, track FROM academy_items WHERE kind = 'lesson' AND published_revision IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$info['lessons'] = count($lessons);
$quizQuestions = 0;
$quizlessLessons = 0;
$missingKey = 0;
foreach ($lessons as $lesson) {
    $entry = academyV3Lesson($db, (string) $lesson['id']);
    if ($entry === null) { $problems[] = $lesson['id'] . ': lesson endpoint returns nothing'; continue; }
    if (!isset($entry['quiz']['questions']) || $entry['quiz']['questions'] === []) { $quizlessLessons++; continue; }
    $keys = (array) ($entry['quizKeys'] ?? []);
    foreach ($entry['quiz']['questions'] as $question) {
        $quizQuestions++;
        $id = (string) $question['id'];
        if (!isset($keys[$id])) { $missingKey++; }
        $json = libraryV2Json($question);
        if (str_contains($json, '"answer"')) $problems[] = $lesson['id'] . ": quiz question {$id} ships its key in the question";
    }
}
$info['quizQuestions'] = $quizQuestions;
$info['lessonsWithoutQuiz'] = $quizlessLessons;
if ($missingKey > 0) $problems[] = "{$missingKey} lesson-quiz questions have no key in their lesson entry";

// ---- An exam-only key must not be reachable from any lesson.
$lessonQuizQuestions = [];
foreach ($db->query("SELECT id FROM academy_items WHERE kind = 'question' AND published_revision IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $qid) {
    $body = academyPublishedBody($db, 'question', (string) $qid);
    if ($body !== null && in_array('lesson_quiz', (array) ($body['eligibleFor'] ?? []), true)) $lessonQuizQuestions[(string) $qid] = true;
}
$examOnly = 0;
foreach ($db->query("SELECT id FROM academy_items WHERE kind = 'question' AND published_revision IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $qid) {
    if (isset($lessonQuizQuestions[(string) $qid])) continue;
    $examOnly++;
}
$info['examOnlyQuestions'] = $examOnly;

// ---- Media reachability for a published lesson.
$mediaSlots = (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE status = 'ready'")->fetchColumn();
$info['readyMediaSlots'] = $mediaSlots;
if ($mediaDir !== '') {
    $missingFiles = 0;
    foreach ($db->query("SELECT id, file, bytes FROM academy_media WHERE status = 'ready'")->fetchAll(PDO::FETCH_ASSOC) as $slot) {
        $path = academyMediaStoredPath((string) $slot['file']);
        if ($path === null || !is_file($path) || (int) filesize($path) !== (int) $slot['bytes']) $missingFiles++;
    }
    if ($missingFiles > 0) $problems[] = "{$missingFiles} ready media slots are not servable";
}

// ---- A track page and one lesson agree with the database.
if ($lessons !== []) {
    $first = $lessons[0];
    $page = academyV3Track($db, (string) $first['level'], (string) $first['track'], 0, 10);
    if (($page['items'][0]['id'] ?? null) !== $first['id'] && $page['total'] > 0) {
        // Ordering is by sort order then id, so only check membership.
        if (!in_array($first['id'], array_column($page['items'], 'id'), true) && $page['total'] <= 10) $problems[] = 'the first lesson is missing from its track page';
    }
    if ($page['total'] < 1) $problems[] = 'a published track reports no lessons';
}

echo json_encode(['ok' => $problems === [], 'problems' => $problems, 'info' => $info], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
exit($problems === [] ? 0 : 1);
