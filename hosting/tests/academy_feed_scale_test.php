<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-feed-v3.php';

/*
 * Growth check, in an isolated database: 5,000 published lessons with questions, flashcards, activities and quizzes.
 * The point is that the manifest stays an index, one track page stays bounded, one lesson stays small, and the
 * protocol 2 cache never grows past what a shipped client accepts.
 */
function afs(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }

$file = tempnam(sys_get_temp_dir(), 'afs') . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);

$lessons = (int) (getenv('ACADEMY_SCALE_LESSONS') ?: 5000);
$perTrack = 10;
$tracks = ['AQD', 'PUR', 'SAL', 'FST', 'ZAK', 'HAJ', 'ETH', 'QUR', 'HAD', 'USL'];
$levels = ['FND' => 80, 'INT' => 121, 'ADV' => 159];
$insertItem = $db->prepare('INSERT INTO academy_items(kind, id, level, track, parent_id, revision, status, published_revision, approved_hash, content_hash, sort_order, updated_at, updated_by)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
$insertRev = $db->prepare('INSERT INTO academy_revisions(kind, id, revision, body, content_hash, actor, created_at) VALUES (?,?,?,?,?,?,?)');
$body = static fn (array $data): string => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

$start = microtime(true);
$db->exec('BEGIN IMMEDIATE');
$now = time();
$made = 0;
// Three-digit lesson numbers: the grammar accepts 2 or 3 digits, so one track can hold 999 lessons and the academy
// as a whole can grow past 5,000 without a new id shape.
foreach ($levels as $level => $planned) {
    foreach ($tracks as $track) {
        for ($number = 1; $number <= 999 && $made < $lessons; $number++) {
            $id = sprintf('%s-%s-%03d', $level, $track, $number);
        $lessonBody = ['id' => $id, 'title' => ['ar' => 'عنوان ' . $made, 'en' => 'Title ' . $made],
            'blocks' => [['type' => 'paragraph', 'text' => ['ar' => str_repeat('نص ', 400), 'en' => str_repeat('text ', 400)]]]];
        $insertItem->execute(['lesson', $id, $level, $track, '', 1, 'published', 1, null, hash('sha256', $body($lessonBody)), $made, $now, 'scale']);
        $insertRev->execute(['lesson', $id, 1, $body($lessonBody), hash('sha256', $body($lessonBody)), 'scale', $now]);

        foreach ([1, 2] as $n) {
            $cardId = $id . '-R0' . $n;
            $card = ['id' => $cardId, 'front' => ['ar' => 'سؤال ' . $n, 'en' => 'Q' . $n], 'back' => ['ar' => 'جواب', 'en' => 'A']];
            $insertItem->execute(['flashcard', $cardId, $level, $track, $id, 1, 'published', 1, null, hash('sha256', $body($card)), 0, $now, 'scale']);
            $insertRev->execute(['flashcard', $cardId, 1, $body($card), hash('sha256', $body($card)), 'scale', $now]);
        }
        $questionId = $id . '-Q01';
        $question = ['id' => $questionId, 'type' => 'multiple_choice', 'prompt' => ['ar' => 'سؤال', 'en' => 'Question'],
            'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]],
            'answer' => 'O02', 'eligibleFor' => ['lesson_quiz', 'course_exam']];
        $insertItem->execute(['question', $questionId, $level, $track, $id, 1, 'published', 1, null, hash('sha256', $body($question)), 0, $now, 'scale']);
        $insertRev->execute(['question', $questionId, 1, $body($question), hash('sha256', $body($question)), 'scale', $now]);
        $quizId = $id . '-QUIZ';
        $quiz = ['id' => $quizId, 'lessonId' => $id, 'questionIds' => [$questionId], 'questionCount' => 1, 'passMark' => 1];
        $insertItem->execute(['quiz', $quizId, $level, $track, $id, 1, 'published', 1, null, hash('sha256', $body($quiz)), 0, $now, 'scale']);
        $insertRev->execute(['quiz', $quizId, 1, $body($quiz), hash('sha256', $body($quiz)), 'scale', $now]);
            $made++;
        }
    }
}
$db->exec('COMMIT');
$writeSeconds = microtime(true) - $start;
printf("seeded %d lessons in %.1fs\n", $made, $writeSeconds);

$published = (int) $db->query("SELECT COUNT(*) FROM academy_items WHERE kind = 'lesson' AND published_revision IS NOT NULL")->fetchColumn();
afs($published >= $lessons, 'all lessons published');

// ---- The manifest stays an index at 5,000 lessons.
$t0 = microtime(true);
memory_reset_peak_usage();
$manifest = academyV3Manifest($db);
$manifestMs = (microtime(true) - $t0) * 1000;
$manifestBytes = strlen(libraryV2Json($manifest));
$peak = memory_get_peak_usage(true) / 1048576;
printf("manifest: %d bytes, %.0f ms, peak %.1f MB\n", $manifestBytes, $manifestMs, $peak);
afs($manifestBytes < 64 * 1024, 'manifest stays small: ' . $manifestBytes);
afs($manifest['counts']['lessons'] === $published, 'manifest counts every lesson');
afs($peak < 64, 'manifest stays light on memory: ' . round($peak, 1) . ' MB');

// ---- One track page is bounded and one query-heavy page stays fast.
$firstLevel = $manifest['levels'][0]['code'];
$firstTrack = $manifest['levels'][0]['tracks'][0]['code'];
$t0 = microtime(true);
$page = academyV3Track($db, $firstLevel, $firstTrack, 0, ACADEMY_V3_PAGE_MAX);
$pageMs = (microtime(true) - $t0) * 1000;
$pageBytes = strlen(libraryV2Json($page));
printf("track page: %d items, %d bytes, %.0f ms\n", count($page['items']), $pageBytes, $pageMs);
afs(count($page['items']) <= ACADEMY_V3_PAGE_MAX, 'page respects its size');
afs($pageBytes < 128 * 1024, 'a page stays small: ' . $pageBytes);
afs($pageMs < 1500, 'a page is fast: ' . round($pageMs) . ' ms');

// Pagination over a large track covers every lesson exactly once.
$all = [];
$paged = academyV3Track($db, $firstLevel, $firstTrack, 0, 7);
for ($p = 0; $p < $paged['pages']; $p++) {
    foreach (academyV3Track($db, $firstLevel, $firstTrack, $p, 7)['items'] as $item) $all[] = $item['id'];
}
afs(count($all) === count(array_unique($all)), 'pages do not repeat a lesson');
afs(count($all) === academyV3Track($db, $firstLevel, $firstTrack, 0, 1)['total'], 'pages cover the whole track');

// ---- One lesson is small enough to fetch on its own.
$t0 = microtime(true);
$one = academyV3Lesson($db, $page['items'][0]['id']);
$lessonMs = (microtime(true) - $t0) * 1000;
$lessonBytes = strlen(libraryV2Json($one));
printf("lesson: %d bytes, %.0f ms\n", $lessonBytes, $lessonMs);
afs($one !== null && $lessonBytes < ACADEMY_V3_LESSON_MAX_BYTES, 'a lesson fits its own limit');
afs($lessonMs < 500, 'a lesson is fast: ' . round($lessonMs) . ' ms');

// ---- The protocol 2 cache never grows past what a shipped client accepts.
$t0 = microtime(true);
$v2 = academyFeedManifest($db);
$v2Ms = (microtime(true) - $t0) * 1000;
printf("protocol 2: %d bytes in %d sections, %.0f ms (truncated: %s)\n", $v2['bytes'], count($v2['sections']), $v2Ms, ($v2['truncated'] ?? false) ? 'yes' : 'no');
afs($v2['bytes'] <= ACADEMY_FEED_V2_BUDGET, 'protocol 2 fits the client budget: ' . $v2['bytes']);
afs(count($v2['sections']) <= 256, 'protocol 2 keeps at most 256 sections');
if ($published >= 3000) afs(($v2['truncated'] ?? false) === true, 'protocol 2 reports that it is truncated at this size');

// ---- The second read is a table read, not a rebuild.
$t0 = microtime(true);
academyFeedManifest($db);
$cachedMs = (microtime(true) - $t0) * 1000;
printf("protocol 2 (cached): %.0f ms\n", $cachedMs);
afs($cachedMs < 500, 'the cached manifest is a table read: ' . round($cachedMs) . ' ms');

$check = $db->query('PRAGMA quick_check')->fetchColumn();
afs($check === 'ok', 'quick_check: ' . (string) $check);

@unlink($file);
echo "academy_feed_scale_test: OK ($lessons lessons)\n";
