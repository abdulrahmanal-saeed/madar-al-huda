<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';
require __DIR__ . '/academy_builder_seed.php';

/*
 * M4-10 acceptance, from the page only: a new level and subject, a curriculum of 30 lessons and 5 exams with real questions,
 * no JSON typed anywhere; then its feeds over HTTP, a rule changed during an attempt, a second hand-in, withdrawal and return.
 */
function hc(bool $ok, string $what): void { static $n = 0; if (!$ok) { fwrite(STDERR, "FAILED: $what\n"); exit(1); } $n++; if ($what === 'done') echo "academy builder over HTTP: {$n} checks passed\n"; }
$site = new M4Site('builder');
$B = 'section=academy&tab=builder';
$legacy = static function () use ($site): string {   // everything the installed app can ask for
    $out = [];
    foreach (['feed=academy-manifest', 'feed=academy-manifest&v=3', 'feed=academy-track&level=FND&track=AQD', 'feed=library-manifest', 'feed=academy-exam&exam=FND-AQD-EXAM'] as $q) {
        $body = $site->get($q);
        if (json_decode($body) === null) throw new RuntimeException("{$q} is not a feed: " . substr($body, 0, 80));
        $out[] = $q . ' ' . $site->status . ' ' . hash('sha256', $body);
    }
    return implode(',', $out);
};
$oldFeeds = $legacy();
$page = $site->get($B);
hc($site->status === 200 && str_contains($page, 'منشئ المناهج') && str_contains($page, 'مستوى جديد'), 'the builder opens');
extract(academyBuilderSeed($site, hc(...)));
// A question opened again shows what was written, and a refused save keeps what was typed.
$db = $site->db();
$ordering = $db->query("SELECT id FROM academy_catalog_items WHERE kind = 'question' AND body LIKE '%\"ordering\"%'")->fetchColumn();
$form = M4Site::form($site->get("{$B}&id={$ordering}"), 'value="academy_cat_save"');
hc(in_array(['options[0][text][ar]', 'أولًا'], $form[1], true) && in_array(['options[1][pos]', '2'], $form[1], true), 'the ordering question opens in its right order');
$page = $site->submit("{$B}&id={$ordering}", ['value="academy_cat_save"'], []);
hc(str_contains($page, 'لا تغيير لحفظه'), 'opening and saving a question changes nothing');
$page = $site->submit("{$B}&kind=level", ['value="academy_cat_save"'], ['title[ar]' => 'اسم كتبته ولم يُقبل']);
hc(str_contains($page, 'الإنجليزي مطلوب') && str_contains($page, 'value="اسم كتبته ولم يُقبل"'), 'a refused form keeps the typed words');
// Unit 3 may also wait for the exam of unit 1.
$site->submit("{$B}&id={$units[3]}", ['value="academy_cat_save"'], ['requires[]' => [$exams['end of unit 1']]]);

// Nothing is ready yet; one button makes the whole level ready.
$page = $site->submit($B, ['value="academy_cat_state"', $level], []);
hc((int) $db->query("SELECT COUNT(*) FROM academy_catalog_items WHERE state = 'ready'")->fetchColumn() === 1 + 1 + 3 + 30 + 5, 'the level and everything under it is ready');
$page = $site->get($B);
hc(str_contains($page, 'مستوى 1، مادة 1، وحدة 3، درس 30، امتحان 5') && !str_contains($page, 'يجب إصلاح الآتي'), '30 lessons and 5 exams ready to publish');
foreach (['مادة من الواجهة ← الوحدة 1 ← امتحان منتصف الوحدة', 'مادة من الواجهة ← الوحدة 1 ← امتحان الوحدة الأولى', 'الوحدة 3 ← امتحان الوحدة الثالثة', 'مادة من الواجهة ← امتحان المادة', 'مستوى من الواجهة ← امتحان المستوى'] as $where) hc(str_contains($page, $where), "the exam table shows: {$where}");
hc(str_contains($page, 'الدرس 1-5') && str_contains($page, 'الوحدة 1، الوحدة 2، الوحدة 3') && str_contains($page, 'لا يفقد شيئًا'), 'with what opens each and the effect on learners');

$feed = static fn (string $q): ?array => json_decode($site->get($q), true);
hc($feed('feed=academy-catalog&reader=1')['version'] === 0, 'readers get an explicit empty catalog before publishing');
$page = $site->submit($B, ['value="academy_cat_publish"'], []);
hc($feed('feed=academy-catalog&reader=1')['version'] === 0 && str_contains($page, 'name="m4_token"'), 'the button only shows the preview');
$confirm = static function (string $page) use ($site, $B): string {
    $form = M4Site::form($page, 'name="m4_token"', 'm4_confirmed') ?? throw new RuntimeException('no confirmation on the page');
    $site->send($B, [...$form[1], ['m4_confirmed', 'yes']]);
    return $site->status === 303 ? $site->get($site->location()) : $site->last;
};
$page = $confirm($page);
hc(str_contains($page, 'نُشر المنهج الجديد'), 'confirmed and published');
$catalog = $feed('feed=academy-catalog&reader=1');
$etag = implode('', preg_grep('/^ETag:/i', $site->headers));
hc($catalog['version'] === 1 && count($catalog['levels'][0]['subjects'][0]['units']) === 3 && $legacy() === $oldFeeds, 'published to the new reader; the installed app gets byte for byte what it got');
$site->get('feed=academy-catalog&reader=1', ['If-None-Match: ' . trim(substr($etag, 5))]);
hc($site->status === 304, 'an unchanged catalog answers 304');
$site->get('feed=academy-catalog&reader=0');
hc($site->status === 409 && str_contains($site->last, 'READER_TOO_OLD'), 'an older reader is told so');
$lesson = $feed('feed=academy-catalog-lesson&id=' . $all[0]);
hc($lesson['blocks'][1]['text']['ar'] === 'نص الدرس رقم 1' && $lesson['quiz']['passMark'] === 1, 'a lesson arrives');
hc($feed('feed=academy-catalog-lesson&id=X-LS-ZZZZZZZZ')['code'] === 'LESSON_NOT_PUBLISHED' && $site->status === 404, 'an unknown lesson is 404');

// An attempt that began before the rule changed.
$exam = $exams['end of unit 1'];
$attempt = $feed("feed=academy-catalog-exam&exam={$exam}");
hc(count($attempt['questions']) === 3 && !preg_match('/answer|شرح-سري|correct/u', $site->last), 'an exam without its keys');
$site->submit("{$B}&id={$exam}", ['value="academy_cat_save"'], ['passMark' => '3']);
$confirm($site->submit($B, ['value="academy_cat_publish"'], []));
hc($feed('feed=academy-catalog&reader=1')['version'] === 2, 'the new rule is published');
$right = [];
foreach ($attempt['questions'] as $q) {
    $ids = array_column($q['options'], 'id', null);
    $text = static fn (string $t): string => $q['options'][array_search($t, array_map(static fn ($o) => $o['text']['ar'], $q['options']), true)]['id'];
    $right[] = ['id' => $q['id'], 'answer' => match ($q['type']) {
        'multiple_choice' => $text('خطأ'),   // one wrong on purpose
        'ordering' => $text('أولًا') . ',' . $text('ثانيًا') . ',' . $text('ثالثًا'),
        'matching' => $text('أ') . ':' . $q['matches'][array_search('١', array_map(static fn ($o) => $o['text']['ar'], $q['matches']), true)]['id'] . ',' . $text('ب') . ':' . $q['matches'][array_search('٢', array_map(static fn ($o) => $o['text']['ar'], $q['matches']), true)]['id'],
    }];
}
$grade = static fn (array $answers): ?array => json_decode($site->request('feed=academy-catalog-grade', json_encode(['attemptId' => $attempt['attemptId'], 'answers' => $answers]), ['Content-Type: application/json']), true);
$result = $grade($right);
hc($result['score'] === 2 && $result['passMark'] === 2 && $result['passed'] === true && $result['version'] === 1, 'graded by the rule it began with: ' . json_encode($result));
hc($grade($right)['replayed'] === true, 'the same hand-in again');
$right[0]['answer'] = null;
$grade($right);
hc($site->status === 409, 'another hand-in for the same attempt is refused');

// A file through the page's own upload steps.
$bytes = "ID3\x04\0\0\0\0\0\0" . str_repeat("\xFF\xFB\x90\x64" . str_repeat("\0", 413), 12);
$here = "{$B}&id={$all[1]}";
$csrf = M4Site::csrf($site->get($here));
$start = $site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_cat_media_start', 'lesson' => $all[1], 'language' => 'ar', 'type' => 'audio', 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], null);
$site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_media_chunk', 'uploadId' => $start['uploadId'] ?? '', 'offset' => 0], substr($bytes, 0, 3000));
$again = $site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_media_chunk', 'uploadId' => $start['uploadId'], 'offset' => 0], substr($bytes, 0, 3000));
hc($site->status >= 400 && preg_match('/المستلَم حتى الآن: 3000/u', $again['message'] ?? '') === 1, 'a repeated chunk is answered with where to go on from');
$site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_media_chunk', 'uploadId' => $start['uploadId'], 'offset' => 3000], substr($bytes, 3000));
$end = $site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_cat_media_finish', 'uploadId' => $start['uploadId'], 'duration' => '12'], null);
hc(($end['media'] ?? '') === $start['mediaId'] && str_contains($site->get($here), $start['mediaId']), 'the file is on its lesson');
$confirm($site->submit($B, ['value="academy_cat_publish"'], []));
$served = $site->get('feed=academy-media&id=' . $start['mediaId']);
hc($served === $bytes, 'and served once published (' . $site->status . ')');

// Withdraw, return to the first version, and the pages left no PHP complaint.
$page = $confirm($site->submit($B, ['value="academy_cat_withdraw"'], []));
hc($feed('feed=academy-catalog&reader=1')['levels'] === [] && str_contains($page, 'سُحبت النسخة'), 'withdrawn');
$form = M4Site::form($site->get($B), 'value="academy_cat_rollback"', 'name="version" value="1"');
$confirm($site->send($B, $form[1]));
$back = $feed('feed=academy-catalog&reader=1');
hc(['version' => 1] + $back === $catalog && $back['version'] === 4, 'the first version is back exactly as it was');
$page = $site->submit("{$B}&id=X-CORE", ['value="academy_cat_core_save"'], ['levels[FND][title][ar]' => 'اسم جديد للتأسيس', 'levels[FND][title][en]' => 'Renamed foundation', 'levelOrder[INT]' => '1', 'levelOrder[FND]' => '2', 'rules[tracksInOrder]' => '0']);
hc(str_contains($page, 'حُفظت أسماء وقواعد') && str_contains($page, 'value="اسم جديد للتأسيس"'), 'names and rules of the existing levels');
$confirm($site->submit($B, ['value="academy_cat_publish"'], []));
$core = $feed('feed=academy-catalog&reader=1')['core'];
hc($core['levels']['FND']['title']['en'] === 'Renamed foundation' && $core['levelOrder'] === ['INT', 'FND', 'ADV'] && $core['rules']['tracksInOrder'] === false && $legacy() === $oldFeeds, 'reach the new reader only');
hc(!str_contains($site->get("{$B}&id={$level}"), '{"'), 'no JSON on the page');
hc($site->complaints() === '', 'server log: ' . $site->complaints());
$db = null;
hc(true, 'done');
