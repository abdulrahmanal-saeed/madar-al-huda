<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-feed-v3.php';

/* Protocol 3 delivery: light manifest, paged tracks, one lesson at a time, and what must never ship. */
function afv(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$file = tempnam(sys_get_temp_dir(), 'afv') . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$save = static fn (string $kind, array $body) => academySave($db, $kind, $body, 0, 'user:9');
$publish = static function (PDO $db, array $owner, string $kind, string $id): void {
    $item = academyItem($db, $kind, $id);
    academyPublish($db, $owner, $kind, $id, (int) $item['revision']);
};
$lesson = static fn (string $id, string $level, string $track): array => ['id' => $id, 'level' => $level, 'track' => $track,
    'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id],
    'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص ' . $id, 'en' => 'Text ' . $id]]],
    'sourceDocuments' => ['article_ar' => 'SECRET-DOC'], 'internal' => ['reviewer' => 'SECRET-REVIEWER'], 'scripts' => ['SECRET-SCRIPT']];
$question = static fn (string $id, string $answer, array $eligible): array => ['id' => $id, 'type' => 'multiple_choice',
    'prompt' => ['ar' => 'سؤال ' . $id, 'en' => 'Q ' . $id],
    'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]],
    'answer' => $answer, 'feedback' => ['correct' => ['ar' => 'صحيح', 'en' => 'ok'], 'incorrect' => ['ar' => 'خطأ', 'en' => 'no']],
    'eligibleFor' => $eligible];

// Two levels, three tracks, five lessons, one draft, one exam-only question.
$lessons = [['FND-AQD-01', 'FND', 'AQD'], ['FND-AQD-02', 'FND', 'AQD'], ['FND-PUR-01', 'FND', 'PUR'], ['INT-AQD-01', 'INT', 'AQD'], ['ADV-USL-01', 'ADV', 'USL']];
foreach ($lessons as [$id, $level, $track]) $save('lesson', $lesson($id, $level, $track));
$save('lesson', $lesson('FND-AQD-03', 'FND', 'AQD')); // stays a draft
$save('question', $question('FND-AQD-01-Q01', 'O02', ['lesson_quiz', 'course_exam']));
$save('question', $question('FND-AQD-01-Q02', 'O01', ['lesson_quiz']));
$save('question', $question('FND-AQD-01-Q09', 'O02', ['final_exam'])); // exam only: key must never ship in a lesson
$save('quiz', ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q02'], 'questionCount' => 2, 'passMark' => 2]);
$save('flashcard', ['id' => 'FND-AQD-01-R01', 'front' => ['ar' => 'س', 'en' => 'Q'], 'back' => ['ar' => 'ج', 'en' => 'A']]);
$save('flashcard', ['id' => 'FND-AQD-01-R02', 'front' => ['ar' => 'س2', 'en' => 'Q2'], 'back' => ['ar' => 'ج2', 'en' => 'A2']]);
$save('activity', ['id' => 'FND-AQD-01-A01', 'lessonId' => 'FND-AQD-01', 'type' => 'matching', 'instructions' => ['ar' => '', 'en' => ''],
    'items' => [['id' => 'N1', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'D1', 'text' => ['ar' => 'ب', 'en' => 'B']]], 'key' => ['N1' => ['D1']]]);
$save('exam', ['id' => 'FND-AQD-EXAM', 'level' => 'FND', 'track' => 'AQD', 'questionCount' => 2, 'passMark' => 2,
    'questionIds' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q09']]);
foreach (['lesson' => ['FND-AQD-01', 'FND-AQD-02', 'FND-PUR-01', 'INT-AQD-01', 'ADV-USL-01'],
    'question' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q02', 'FND-AQD-01-Q09'],
    'quiz' => ['FND-AQD-01-QUIZ'], 'flashcard' => ['FND-AQD-01-R01', 'FND-AQD-01-R02'], 'activity' => ['FND-AQD-01-A01'], 'exam' => ['FND-AQD-EXAM']] as $kind => $ids) {
    foreach ($ids as $id) $publish($db, $owner, $kind, $id);
}

// ---- 0. Authoring codes leave on the way out; the stored revision keeps them.
$coded = $lesson('FND-AQD-02', 'FND', 'AQD');
$coded['title'] = ['ar' => 'FND-AQD-02 — عنوان', 'en' => 'FND-AQD-02 — Title'];
$coded['blocks'] = [['type' => 'paragraph', 'text' => ['ar' => 'نص [مسلم، 8a، E01].', 'en' => 'Text (E01).']],
    ['type' => 'paragraph', 'text' => ['ar' => 'المصدر: E01–E02', 'en' => 'Source: E01–E02']]];
academySave($db, 'lesson', $coded, (int) academyItem($db, 'lesson', 'FND-AQD-02')['revision'], 'user:9');
$publish($db, $owner, 'lesson', 'FND-AQD-02');
$sent = academyV3Lesson($db, 'FND-AQD-02');
afv($sent['lesson']['blocks'] === [['type' => 'paragraph', 'text' => ['ar' => 'نص [مسلم، ٨].', 'en' => 'Text.']]], 'lesson text is sent clean');
afv($sent['lesson']['title'] === ['ar' => 'عنوان', 'en' => 'Title'], 'lesson title is sent without its code');
$item = academyItem($db, 'lesson', 'FND-AQD-02');
$stored = academyRevisionBody($db, 'lesson', 'FND-AQD-02', (int) $item['published_revision']);
afv($stored['blocks'][0]['text']['en'] === 'Text (E01).' && count($stored['blocks']) === 2, 'stored revision is untouched');
foreach ([academyV3Outline($db)['outline'], academyV3Track($db, 'FND', 'AQD', 0, 25)['items']] as $rows) {
    afv(array_column($rows, 'title', 'id')['FND-AQD-02'] === ['ar' => 'عنوان', 'en' => 'Title'], 'listed titles are clean');
}

// A number the lesson and its quiz cite with different letters keeps both, so they stay two narrations.
$save('question', ['prompt' => ['ar' => 'سؤال [مسلم، 8b].', 'en' => 'Q']] + $question('FND-PUR-01-Q01', 'O01', ['lesson_quiz']));
$save('quiz', ['id' => 'FND-PUR-01-QUIZ', 'lessonId' => 'FND-PUR-01', 'questionIds' => ['FND-PUR-01-Q01'], 'questionCount' => 1, 'passMark' => 1]);
$told = $lesson('FND-PUR-01', 'FND', 'PUR');
$told['blocks'] = [['type' => 'paragraph', 'text' => ['ar' => 'نص [مسلم، 8a].', 'en' => 'Text.']]];
academySave($db, 'lesson', $told, (int) academyItem($db, 'lesson', 'FND-PUR-01')['revision'], 'user:9');
foreach (['question' => 'FND-PUR-01-Q01', 'quiz' => 'FND-PUR-01-QUIZ', 'lesson' => 'FND-PUR-01'] as $kind => $id) $publish($db, $owner, $kind, $id);
$sent = academyV3Lesson($db, 'FND-PUR-01');
afv($sent['lesson']['blocks'][0]['text']['ar'] === 'نص [مسلم، 8a].', 'lesson keeps its letter');
afv($sent['quiz']['questions'][0]['prompt']['ar'] === 'سؤال [مسلم، 8b].', 'quiz keeps its letter');

// ---- 1. The manifest is an index, not the content.
$manifest = academyV3Manifest($db);
afv($manifest['schema'] === 3 && $manifest['protocol'] === 3, 'protocol 3');
$encoded = libraryV2Json($manifest);
afv(strlen($encoded) < 4096, 'manifest stays small, got ' . strlen($encoded));
afv(!str_contains($encoded, 'SECRET-'), 'no internal notes in the manifest');
afv(!str_contains($encoded, 'blocks') && !str_contains($encoded, 'title'), 'no lesson bodies in the manifest');
afv($manifest['counts']['lessons'] === 5, 'five published lessons');
afv(count($manifest['exams']) === 1 && $manifest['exams'][0]['id'] === 'FND-AQD-EXAM', 'the exam is listed by blueprint only');
afv(!str_contains(libraryV2Json($manifest['exams']), 'O02'), 'no answer key in the manifest');
$byLevel = array_column($manifest['levels'], null, 'code');
afv(isset($byLevel['FND'], $byLevel['INT'], $byLevel['ADV']), 'all three levels listed');
afv($byLevel['FND']['lessons'] === 3 && count($byLevel['FND']['tracks']) === 2, 'FND counts and tracks');
afv($byLevel['FND']['planned'] === 80, 'planned counts kept for progress');
afv(preg_match('/\A[0-9a-f]{32}\z/', $manifest['contentVersion']) === 1, 'content version is a short hash');

$outline = academyV3Outline($db);
$titles = array_column($outline['outline'], null, 'id');
afv(count($titles) === 5 && !isset($titles['FND-AQD-03']), 'only published lessons in the outline');
afv($titles['FND-AQD-01']['quizId'] === 'FND-AQD-01-QUIZ' && $titles['FND-AQD-02']['quizId'] === null, 'quiz links');
afv($titles['FND-AQD-01']['title']['en'] === 'Title FND-AQD-01', 'published title only');
foreach (['SECRET-', 'blocks', 'questionIds', 'O02', 'quizKeys'] as $private) {
    afv(!str_contains(libraryV2Json($outline), $private), 'outline excludes ' . $private);
}

// ---- 2. A track page is paged, ordered and bounded.
$page = academyV3Track($db, 'FND', 'AQD', 0, 1);
afv($page['total'] === 2 && $page['pages'] === 2 && count($page['items']) === 1, 'page of one of two');
afv($page['items'][0]['id'] === 'FND-AQD-01', 'stable order starts at the first lesson');
$second = academyV3Track($db, 'FND', 'AQD', 1, 1);
afv($second['items'][0]['id'] === 'FND-AQD-02', 'second page continues without repeating');
afv($page['items'][0]['cards'] === 2 && $page['items'][0]['activities'] === 1 && $page['items'][0]['quiz'] === 2, 'counts per lesson');
afv(!isset($page['items'][0]['lesson']), 'a summary carries no body');
afv(count(academyV3Track($db, 'FND', 'AQD', 0, 25)['items']) === 2, 'draft lesson excluded');

// ---- 3. One lesson carries everything it needs, and only its own keys.
$one = academyV3Lesson($db, 'FND-AQD-01');
afv($one !== null && $one['id'] === 'FND-AQD-01' && $one['level'] === 'FND' && $one['track'] === 'AQD', 'lesson identity');
afv(isset($one['lesson']['title']) && isset($one['lesson']['blocks']), 'lesson body');
afv(!str_contains(libraryV2Json($one), 'SECRET-'), 'internal fields stripped');
afv(count($one['quiz']['questions']) === 2, 'lesson quiz questions');
afv(isset($one['quizKeys']['FND-AQD-01-Q01'], $one['quizKeys']['FND-AQD-01-Q02']), 'lesson quiz keys ship for offline grading');
afv(!isset($one['quizKeys']['FND-AQD-01-Q09']), 'an exam-only key never ships with a lesson');
afv(count($one['cards']) === 2 && count($one['activities']) === 1, 'cards and activities');
afv($one['quiz']['questions'][0]['options'][0]['id'] === 'O01', 'options carry ids only');

// ---- 4. Nothing unpublished is reachable.
afv(academyV3Lesson($db, 'FND-AQD-03') === null, 'a draft lesson is not served');
afv(academyV3Lesson($db, 'FND-AQD-99') === null, 'an unknown lesson is not served');
afv(academyV3Lesson($db, '../etc/passwd') === null, 'a malformed id is refused');

// ---- 5. The version moves when something published moves, not otherwise.
$before = academyV3Version($db)['version'];
afv($before === academyV3Version($db)['version'], 'the version is stable');
$changed = $lesson('FND-AQD-01', 'FND', 'AQD');
$changed['title'] = ['ar' => 'عنوان محدث', 'en' => 'Updated'];
academySave($db, 'lesson', $changed, 1, 'user:9');
afv(!str_contains(libraryV2Json(academyV3Outline($db)), 'Updated'), 'unpublished edit stays hidden');
$publish($db, $owner, 'lesson', 'FND-AQD-01');
afv(str_contains(libraryV2Json(academyV3Outline($db)), 'Updated'), 'published edit is visible');
$after = academyV3Version($db)['version'];
afv($after !== $before, 'publishing a change moves the version');

// ---- 6. Protocol 2 still answers, from the encoded cache, and stays inside what a shipped client accepts.
$v2 = academyFeedManifest($db);
afv($v2['protocol'] === 2 && $v2['bytes'] > 0, 'protocol 2 manifest still builds');
afv($v2['bytes'] <= ACADEMY_FEED_V2_BUDGET, 'protocol 2 fits the 16 MiB client budget');
$rebuild = academyFeedManifest($db);
afv($rebuild['bytes'] === $v2['bytes'] && $rebuild['sections'][0]['id'] === $v2['sections'][0]['id'], 'the manifest is reproducible');
$first = $v2['sections'][0];
$text = '';
foreach ($first['parts'] as $index => $hash) {
    $chunk = academyFeedPart($db, $first['id'], (int) $index, (string) $hash);
    afv($chunk !== null, 'a part is served from the cache');
    $text .= $chunk;
}
afv(hash('sha256', $text) === $first['hash'], 'the reassembled section matches its hash');
afv(academyFeedPart($db, $first['id'], 0, str_repeat('0', 64)) === null, 'a wrong part hash is refused');

$check = $db->query('PRAGMA quick_check')->fetchColumn();
afv($check === 'ok', 'quick_check: ' . (string) $check);

echo "academy_feed_v3_test: OK\n";
