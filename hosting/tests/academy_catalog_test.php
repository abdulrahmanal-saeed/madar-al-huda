<?php
declare(strict_types=1);
$ctDir = sys_get_temp_dir() . '/accat-' . bin2hex(random_bytes(4));
mkdir($ctDir, 0700);
define('ACADEMY_MEDIA_DIR', $ctDir . '/academy-media');
define('ACADEMY_MEDIA_STAGING', $ctDir . '/staging');
define('ACADEMY_BACKUP_DIR', $ctDir . '/backups');
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-admin.php';
require __DIR__ . '/m1_publish_support.php';
require __DIR__ . '/academy_catalog_support.php';

/* M4-10: the curriculum builder's store, rules, publication gate, exams and learners. Synthetic content only. */
$_SESSION = ['csrf' => 'synthetic'];
$db = ctStore($ctDir);
$legacy = academyCurriculumLegacyFingerprint($db);
$items = static fn (): array => $db->query('SELECT * FROM academy_catalog_items ORDER BY id')->fetchAll();

// ---- Ids: no old pattern accepts a new id, in PHP or in the app.
$sample = [];
foreach (array_keys(ACADEMY_CATALOG_CODES) as $kind) $sample[$kind] = academyCatalogNewId($db, $kind);
foreach ($sample as $kind => $id) {
    g(academyCatalogIdValid($id, $kind) && academyCatalogKind($id) === $kind, "$kind id is valid");
    g(academyParts($id) === [null, null, null] && academyKindOf($id) === null && academyLessonOfRecord($id) === null, "$kind: no old kind, level or lesson is read from it");
    g(academyMediaSlotFromName($id . '-AR.mp3') === null && academyMediaSlotFromName($id) === null, "$kind: not an old media slot");
}
$patterns = 0;
foreach ([...glob(__DIR__ . '/../admin/academy*.php'), ...glob(__DIR__ . '/../../apps/mobile/lib/features/academy/{data,domain,presentation}/*.dart', GLOB_BRACE)] as $file) {
    if (str_contains($file, 'academy-catalog')) continue;
    // Whole-value patterns that name an academy id: anchored at both ends, with a level or a three-letter code first.
    preg_match_all('~[\'"]?/?(?:\\\\A|\^)(\((?:\?:)?(?:FND|FIN)[^\'"\n]*?|\(*(?:\?:)?\[A-Z\]\{3\}[^\'"\n]*?)(?:\\\\z|\$)~', (string) file_get_contents($file), $found);
    foreach ($found[1] as $body) {
        $body = str_replace("' . ACADEMY_TRACK_RE . '", 'AQD', $body);
        $re = '~^(?:' . $body . ')$~D';
        if (@preg_match($re, '') === false) continue;
        $patterns++;
        foreach ($sample as $id) g(preg_match($re, $id) !== 1 && preg_match($re, $id . '-EXAM') !== 1, basename($file) . " refuses {$id}: {$re}");
    }
}
g($patterns >= 12, "the old id patterns were really found ($patterns)");
g(preg_match('/^[A-Za-z0-9._-]{1,64}$/', $sample['exam']) === 1, 'a new id fits the app route grammar');

// ---- Records: bounds, revisions, stale edits, order, links, states, copies.
gNo(fn () => academyCatalogSave($db, ['id' => 2, 'role' => 'editor', 'name' => 'e'], 'level', '', '', ['title' => ctPair('أ', 'a')], 0), '', 'an editor cannot write');
gNo(fn () => academyCatalogSave($db, CT_OWNER, 'level', '', '', ['title' => ctPair('أ', '')], 0), 'الإنجليزي', 'both names are needed');
gNo(fn () => ctNew($db, 'unit', 'FND', 'وحدة'), 'لا يمكن وضع', 'a unit cannot hang under a core level');
gNo(fn () => ctNew($db, 'lesson', $sample['unit'], 'درس'), 'لا يمكن وضع', 'an unknown parent');
g($items() === [], 'refused saves wrote nothing');
$c = ctCurriculum($db, 3);
g(academyCurriculumLegacyFingerprint($db) === $legacy, 'drafts leave the old feeds alone');
$l = $c['lessons'][0];
$old = academyCatalogItem($db, $l);
ctEdit($db, $l, ['title' => ctPair('درس معدل', 'Edited')]);
gNo(fn () => academyCatalogSave($db, CT_OWNER, 'lesson', $l, '', ['title' => ctPair('قديم', 'Old')], $old['revision']), 'تغيّر هذا السجل', 'a stale tab');
g(ctEdit($db, $l, [])['changed'] === false, 'saving the same words is not a revision');
academyCatalogRestoreRevision($db, CT_OWNER, $l, 1, 2);
g(academyCatalogItem($db, $l)['body'] === $old['body'] && academyCatalogItem($db, $l)['revision'] === 3, 'an earlier revision comes back as a new one');
gNo(fn () => $db->exec("UPDATE academy_catalog_revisions SET body = '{}'"), 'immutable', 'revisions cannot be rewritten');
$text = "# عنوان\n\nفقرة أولى\nسطر ثان\n\n> اقتباس\n\n- بند\n- بند آخر\n\n! تنبيه";
g(academyCatalogBlocksText(academyCatalogBlocks(['ar' => $text]), 'ar') === $text, 'the article survives the editor unchanged');
$order = static fn (string $parent, string $kind): array => array_column(array_filter(academyCatalogItems($db), static fn ($i) => $i['parent'] === $parent && $i['kind'] === $kind), 'id');
academyCatalogMove($db, CT_OWNER, $c['u1'][2], 'up');
g($order($c['unit1'], 'lesson') === [$c['u1'][0], $c['u1'][2], $c['u1'][1]], 'moved up');
academyCatalogMove($db, CT_OWNER, $c['u1'][2], 'down');
academyCatalogLink($db, CT_OWNER, $c['u2'][2], '');
g(academyCatalogItem($db, $c['u2'][2])['parent'] === '', 'unlinked, still stored under its id');
academyCatalogLink($db, CT_OWNER, $c['u2'][2], $c['unit2']);
$copy = academyCatalogCopy($db, CT_OWNER, $c['level']);
$all = academyCatalogItems($db);
$tree = academyCatalogSubtree($all, $copy);
g(count($tree) === count(academyCatalogSubtree($all, $c['level'])) && array_intersect($tree, academyCatalogSubtree($all, $c['level'])) === [], 'a copy has new ids throughout');
$copied = array_values(array_filter($tree, static fn ($i) => $all[$i]['kind'] === 'exam' && $all[$i]['body']['after'] !== ''))[0];
g(in_array($all[$copied]['body']['after'], $tree, true) && array_intersect($all[$copied]['body']['questions'], $all[$c['exams']['middle']]['body']['questions']) === [], 'rules and questions inside the copy are its own');
g($all[$copy]['state'] === 'draft', 'a copy is a draft');
academyCatalogState($db, CT_OWNER, $copy, 'archived');
g(count(array_filter(academyCatalogItems($db), static fn ($i) => $i['state'] === 'archived')) === count($tree), 'archived with everything under it');
gNo(fn () => academyCatalogBulk($db, CT_OWNER, 'lesson', $c['unit1'], "أ | a\nبلا ترجمة"), 'السطر 2', 'a bad line stops the whole list');
g(count($order($c['unit1'], 'lesson')) === 3, 'and adds nothing');

// ---- Questions of every type, graded by the existing runtime.
$q = static fn (array $in): array => academyCatalogBody('question', $in);
g(substr_count($q(['type' => 'multiple_select'] + ctChoice('م', 0, []) )['answer'], ',') === 0, 'one right answer of several');
$match = $q(['type' => 'matching', 'prompt' => ctPair('وصّل', ''), 'options' => [['text' => ctPair('أ', ''), 'match' => ctPair('١', '')], ['text' => ctPair('ب', ''), 'match' => ctPair('٢', '')]]]);
g(count($match['matches']) === 2 && substr_count($match['answer'], ':') === 2, 'matching pairs');
$sorted = $q(['type' => 'ordering'] + ctChoice('ر'));
g($sorted['answer'] === implode(',', array_column($sorted['options'], 'id')), 'ordering keeps the written order');
gNo(fn () => $q(['type' => 'multiple_choice', 'prompt' => ctPair('س', ''), 'options' => [['text' => ctPair('أ', '')], ['text' => ctPair('ب', '')]]]), 'إجابة صحيحة واحدة', 'no right answer');
gNo(fn () => $q(['type' => 'multiple_choice', 'prompt' => ctPair('س', ''), 'options' => [['text' => ctPair('أ', ''), 'correct' => '1'], ['text' => ctPair('أ', '')]]]), 'النص نفسه', 'the same words twice');
gNo(fn () => $q(['type' => 'true_false'] + ctChoice('س')), 'اختياران', 'three options for true or false');

// ---- What cannot be published, one reason each.
$errors = static fn (): string => implode("\n", academyCatalogBuild($db)['errors']);
g($errors() === '', 'the curriculum is publishable: ' . $errors());
$bad = static function (string $what, string $needle, callable $change) use ($db, $errors): void {
    $stored = $db->query('SELECT id, body FROM academy_catalog_items')->fetchAll(PDO::FETCH_KEY_PAIR);
    $change();
    g(str_contains($errors(), $needle), "$what: " . $errors());
    gNo(fn () => academyCatalogPublish($db, CT_OWNER), 'لا يمكن النشر', "$what cannot be published");
    foreach ($stored as $id => $body) $db->prepare('UPDATE academy_catalog_items SET body = ? WHERE id = ?')->execute([$body, $id]);
};
$_POST = ['action' => 'academy_cat_publish'];
$raw = static function (string $id, array $change) use ($db): void { $b = array_replace(academyCatalogItem($db, $id)['body'], $change); $db->prepare('UPDATE academy_catalog_items SET body = ? WHERE id = ?')->execute([m4PreviewCanonical($b), $id]); };
$x = $c['exams'];
foreach ([
    ['a pass mark above the questions', 'لا يمكن النجاح', fn () => $raw($x['unit1'], ['passMark' => 3])],
    ['a limit without a wait', 'يُقفل الطريق نهائيًا', fn () => $raw($x['unit1'], ['maxAttempts' => 2])],
    ['a wait without a limit', 'مع حد محاولات', fn () => $raw($x['unit1'], ['cooldownHours' => 2])],
    ['an exam longer than the wait', 'أطول من مدة الانتظار', fn () => $raw($x['unit1'], ['maxAttempts' => 1, 'cooldownHours' => 1, 'durationMinutes' => 90])],
    ['no questions', 'بلا أسئلة', fn () => $raw($x['unit1'], ['questions' => []])],
    ['a circle', 'شرط مستحيل', fn () => $raw($c['unit1'], ['requires' => [$c['unit2']]])],
    ['a child that waits for its own parent', 'شرط مستحيل', fn () => $raw($c['u1'][1], ['requires' => [$c['level']]])],
    ['a missing reference', 'غير موجود في هذه النسخة', fn () => $raw($c['unit2'], ['requires' => [$copy]])],
    ['an empty core subject', 'فلن يُفتح أبدًا', fn () => $raw($c['subject'], ['requires' => ['ADV-USL']])],
    ['more lessons than exist', 'تشترط إتمام', fn () => $raw($c['unit1'], ['minLessons' => 9])],
    ['a lesson with no Arabic', 'بلا نص عربي', fn () => $raw($c['u1'][0], ['blocks' => []])],
    ['an exam after a lesson of another unit', 'ليس ضمن الوحدة', fn () => $raw($x['unit2'], ['after' => $c['u1'][0]])],
    ['a question whose answer readers already have', 'إجابته تظهر للدارس', function () use ($raw, $db, $x) { $raw(academyCatalogItem($db, $x['unit1'])['body']['questions'][0], ['use' => 'quiz']); }],
] as [$what, $needle, $change]) $bad($what, $needle, $change);
g($errors() === '', 'every trial was undone');

// ---- The gate, with every refusal of M4-09.
$world = static fn (): string => m4PreviewCanonical([$items(), $db->query('SELECT * FROM academy_catalog_versions')->fetchAll(), $db->query('SELECT * FROM academy_catalog_blobs')->fetchAll(), $db->query('SELECT * FROM academy_catalog_attempts')->fetchAll()]);
$live = static fn (): string => m4PreviewCanonical(json_decode(json_encode(academyCatalogProjection($db)), true));
gNo(fn () => academyCatalogStore($db, 'user:1', [], [], null), 'المعاينة والتأكيد', 'the only writer refuses a direct call');
// If anything made a publication reach the old feeds (here: a trigger that withdraws an old lesson), the whole of it is refused.
$db->exec("CREATE TRIGGER ct_leak AFTER INSERT ON academy_catalog_versions BEGIN UPDATE academy_items SET published_revision = NULL WHERE id = 'FND-AQD-02'; END");
$was = $world();
gNo(fn () => academyCatalogPublish($db, CT_OWNER), 'ما يقرؤه التطبيق الحالي', 'a publication that would touch the installed app');
g($world() === $was && academyCurriculumLegacyFingerprint($db) === $legacy, 'and nothing of it stayed');
$db->exec('DROP TRIGGER ct_leak');
$preview = gDomain($db, 'catalog publish', ['action' => 'academy_cat_publish'], fn () => academyCatalogPublish($db, CT_OWNER), $live, $world, fn () => academyCatalogPublish($db, ['id' => 7, 'role' => 'owner', 'name' => 'x']));
g(academyCurriculumLegacyFingerprint($db) === $legacy, 'publishing changed nothing the installed app reads');
$first = academyCatalogLive($db);
$shown = json_encode($preview, JSON_UNESCAPED_UNICODE);
foreach ($x as $id) foreach (academyCatalogContent($db, $first, $id)['questions'] as $each) g(!str_contains($shown, '"answer":"' . $each['answer']), 'the preview prints no answer');

// ---- What readers get: no exam key anywhere, new version only for readers that ask for it.
$out = json_encode(academyCatalogProjection($db), JSON_UNESCAPED_UNICODE);
foreach (['"answer"', '"questions"', '"explanation"', '"correct"'] as $word) g(!str_contains($out, $word), "the outline has no {$word}");
g(academyCatalogLessonFor($db, $c['u1'][0])['title']['ar'] === 'درس 1-1' && academyCatalogLessonFor($db, 'FND-AQD-01') === null && academyCatalogLessonFor($db, $x['unit1']) === null, 'lessons only, by their own id');
$now = 1_800_000_000;
$attempt = academyCatalogExamStart($db, $x['unit1'], $now);
g(!preg_match('/answer|explanation|correct|شرح/u', json_encode($attempt, JSON_UNESCAPED_UNICODE)), 'an exam starts without its keys');
gNo(fn () => academyCatalogExamStart($db, $copied, $now), 'not published', 'an unpublished exam');
gNo(fn () => academyCatalogExamStart($db, 'FND-AQD-EXAM', $now), 'Unknown exam', 'an old exam id');

// ---- An attempt keeps the version it began with: the condition and a question change, the exam is withdrawn, it is still graded by its own version.
$answers = ctAnswers($db, $attempt, true);
ctEdit($db, $x['unit1'], ['passMark' => 2]);
$qid = academyCatalogItem($db, $x['unit1'])['body']['questions'][0];
$question = academyCatalogItem($db, $qid)['body'];
$flip = $question['options'];
foreach ($flip as $n => $o) $flip[$n] += $n === 0 ? ['correct' => '1'] : [];
academyCatalogSave($db, CT_OWNER, 'question', $qid, '', ['options' => $flip] + $question, 1);
g(academyCatalogLive($db)['outline_hash'] === $first['outline_hash'], 'editing does not touch the published version');
ctPublish($db);
$second = academyCatalogLive($db);
g($second['version'] === $first['version'] + 1 && academyCatalogContent($db, $second, $x['unit1'])['passMark'] === 2, 'version 2 has the new rule');
g(academyCatalogContent($db, academyCatalogVersion($db, $first['version']), $x['unit1'])['passMark'] === 1, 'version 1 kept its own');
$one = $answers;
$one[0]['answer'] = null;
$graded = academyCatalogExamGrade($db, $attempt['attemptId'], $one, $now + 60);
g($graded['version'] === $first['version'] && $graded['score'] === 1 && $graded['passMark'] === 1 && $graded['passed'] === true, 'graded by the version and rule it began with');
g(academyCatalogExamGrade($db, $attempt['attemptId'], $one, $now + 90)['replayed'] === true, 'the same answers again give the same result');
gNo(fn () => academyCatalogExamGrade($db, $attempt['attemptId'], $answers, $now + 90), 'already submitted', 'other answers for a finished attempt');
$fresh = academyCatalogExamStart($db, $x['unit1'], $now);
$b = academyCatalogExamGrade($db, $fresh['attemptId'], array_map(static fn ($a) => ['id' => $a['id'], 'answer' => null], $fresh['questions']), $now + 5);
g($b['score'] === 0 && !$b['passed'] && $b['passMark'] === 2 && $b['review'][0]['answer'] !== null, 'a new attempt uses the new rule');
$parts = explode('.', $fresh['attemptId']);
$parts[2] = (string) $first['version'];
gNo(fn () => academyCatalogExamGrade($db, implode('.', $parts), $answers, $now), 'Unknown attempt', 'a learner cannot choose an easier version');
gNo(fn () => academyCatalogExamGrade($db, academyCatalogExamStart($db, $x['unit2'], $now)['attemptId'], [], $now), 'exactly', 'a partial paper');
gNo(fn () => $db->exec("UPDATE academy_catalog_attempts SET result = '{}'"), 'immutable', 'results cannot be rewritten');

// ---- Time, limits and score-only review.
ctEdit($db, $x['subject'], ['durationMinutes' => 10, 'maxAttempts' => 2, 'cooldownHours' => 24, 'review' => 'score']);
ctPublish($db);
$timed = academyCatalogExamStart($db, $x['subject'], $now);
g($timed['expiresAt'] === $now + 600, 'the reader is told the time');
gNo(fn () => academyCatalogExamGrade($db, $timed['attemptId'], ctAnswers($db, $timed, true), $now + 600 + ACADEMY_CATALOG_GRACE_SECONDS + 1), 'time of this attempt', 'too late');
$failed = academyCatalogExamGrade($db, $timed['attemptId'], ctAnswers($db, $timed, false), $now + 610);
g(!$failed['passed'] && !preg_match('/شرح|"answer":"/u', json_encode($failed, JSON_UNESCAPED_UNICODE)), 'score only: a failed learner is not shown the key');
$rule = academyCatalogNodes(academyCatalogLive($db)['outline'])[$x['subject']];
g(academyCatalogAttempts($rule, [$now], $now + 1)['left'] === 1 && !academyCatalogAttempts($rule, [$now, $now + 9], $now + 10)['allowed'] && academyCatalogAttempts($rule, [$now, $now + 9], $now + 9 + 86400)['left'] === 2, 'two attempts, then a day, then two more');
g(!academyCatalogAttempts($rule, [$now, $now + 9], $now - 86400 * 9)['allowed'], 'a clock set back does not shorten the wait');

// ---- Learners: new content opens for a graduate and never takes a completion back.
$outline = academyCatalogLive($db)['outline'];
$steps = [...$c['lessons'], ...array_values($x)];
$graduate = ['read' => $c['lessons'], 'passed' => array_values($x), 'touched' => $steps, 'kept' => [], 'core' => []];
$start = academyCatalogStanding($outline, ['read' => [], 'passed' => []]);
g($start['next'] === $c['u1'][0] && $start['status'][$x['level']] === 'locked' && $start['blockers'][$x['unit1']] === [$c['u1'][0], $x['middle'], $c['u1'][1], $c['u1'][2]], 'a new learner begins at the first lesson, and the exam names what it waits for');
g(academyCatalogStanding($outline, $graduate)['status'][$c['level']] === 'done', 'a graduate has finished');
$extra = ctNew($db, 'lesson', $c['unit1'], 'درس مضاف', ['text' => ctPair('نص', 'Text')]);
academyCatalogState($db, CT_OWNER, $extra, 'ready');
ctPublish($db);
$grown = academyCatalogLive($db)['outline'];
$kept = academyCatalogStanding($grown, ['kept' => [$c['level'], $c['subject'], $c['unit1'], $c['unit2']]] + $graduate);
g($kept['status'][$c['level']] === 'done' && $kept['status'][$c['unit1']] === 'done' && $kept['status'][$extra] === 'open' && $kept['status'][$x['level']] === 'done', 'a new lesson opens for a graduate and undoes nothing');
g(array_column(academyCatalogLearners($outline, $grown), 'lost') === [[], [], []], 'no invented learner loses anything');

// ---- Withdraw and go back.
$post = ['action' => 'academy_cat_withdraw'];
$open = academyCatalogExamStart($db, $x['unit2'], $now);
gDomain($db, 'catalog withdraw', $post, fn () => academyCatalogWithdraw($db, CT_OWNER), $live, $world, fn () => academyCatalogWithdraw($db, ['id' => 7, 'role' => 'owner', 'name' => 'x']));
g(academyCatalogProjection($db)['version'] === 0 && academyCatalogLessonFor($db, $c['u1'][0]) === null, 'withdrawn: an explicit empty answer');
gNo(fn () => academyCatalogExamStart($db, $x['unit2'], $now), 'not published', 'no new attempt after a withdrawal');
g(academyCatalogExamGrade($db, $open['attemptId'], ctAnswers($db, $open, true), $now + 1)['passed'], 'who had begun may still hand in');
gNo(fn () => m1gPreview(['action' => 'academy_cat_rollback', 'version' => '999'], fn () => academyCatalogRollback($db, CT_OWNER, 999)), 'غير موجودة', 'an unknown version');
$drafts = $items();
gDomain($db, 'catalog rollback', ['action' => 'academy_cat_rollback', 'version' => (string) $first['version']], fn () => academyCatalogRollback($db, CT_OWNER, $first['version']), $live, $world, fn () => academyCatalogRollback($db, ['id' => 7, 'role' => 'owner', 'name' => 'x'], $first['version']));
g(academyCatalogLive($db)['outline_hash'] === $first['outline_hash'] && academyCatalogLive($db)['pins'] === $first['pins'] && $items() === $drafts, 'back to version 1 exactly, drafts untouched');

// ---- A new subject inside a core level, and the core path itself.
$own = ctNew($db, 'subject', 'FND', 'مادة داخل التأسيس', ['requires' => ['FND-AQD']]);
$u = ctNew($db, 'unit', $own, 'وحدة', ['optional' => '1']);
ctNew($db, 'lesson', $u, 'درس', ['text' => ctPair('نص', 'Text')]);
academyCatalogState($db, CT_OWNER, $own, 'ready');
g(str_contains($errors(), 'كل وحداته اختيارية'), 'a subject of optional units only has nothing to finish');
ctEdit($db, $u, ['optional' => '']);
gNo(fn () => academyCatalogSave($db, CT_OWNER, 'core', '', '', ['subjects' => ['AQD' => ['title' => ctPair('اسم', '')]]], 0), 'باللغتين', 'a core name in one language');
gNo(fn () => academyCatalogSave($db, CT_OWNER, 'core', '', '', ['levels' => array_fill_keys(array_keys(ACADEMY_LEVELS), ['hidden' => '1'])], 0), 'كل المستويات', 'every core level hidden');
gNo(fn () => academyCatalogSave($db, CT_OWNER, 'core', '', '', ['levelOrder' => ['FND', 'NEW']], 0), 'مرة واحدة', 'a core level cannot be added or dropped');
$core = academyCatalogSave($db, CT_OWNER, 'core', '', '', ['levels' => ['FND' => ['title' => ctPair('التأسيس الجديد', 'New foundation')]], 'levelOrder' => ['INT', 'FND', 'ADV'], 'rules' => ['tracksInOrder' => '0', 'trackDone' => 'lessons_and_exam']], 0);
g($core['body']['rules'] == ['lessonsInOrder' => true, 'tracksInOrder' => false, 'levelsInOrder' => true, 'trackDone' => 'lessons_and_exam', 'levelDone' => 'tracks'], 'core rules');
ctPublish($db);
$p = json_decode(json_encode(academyCatalogProjection($db)), true);
g($p['core']['levels']['FND']['title']['en'] === 'New foundation' && $p['attached']['FND'][0]['id'] === $own && array_keys($p['levels'][0]) !== [], 'names, rules and the new subject reach the new reader');
g(academyCurriculumLegacyFingerprint($db) === $legacy, 'the installed app still reads exactly what it read');
academyCatalogSave($db, CT_OWNER, 'core', '', '', ['subjects' => ['AQD' => ['hidden' => '1']]] + academyCatalogItem($db, ACADEMY_CATALOG_CORE)['body'], 1);
g(str_contains($errors(), 'مخفي في المسار الأساسي'), 'a condition on something hidden is refused');
academyCatalogRestoreRevision($db, CT_OWNER, ACADEMY_CATALOG_CORE, 1, 2);

// The names the owner sees for what exists are the app's own.
$arb = json_decode((string) file_get_contents(glob(__DIR__ . '/../../apps/mobile/lib/core/localization/*/*_ar.arb')[0] ?? glob(__DIR__ . '/../../apps/mobile/lib/core/localization/*_ar.arb')[0]), true);
foreach (ACADEMY_BUILDER_CORE_NAMES as $code => $label) g($label === $arb['academy' . (isset(ACADEMY_LEVELS[$code]) ? 'Level' : 'Track') . $code], "the app calls {$code} {$label}");

// ---- Files: chunks, a false hash, publication, unlinking, one served only while published.
$mp3 = 'ID3' . "\x04\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x64" . str_repeat("\0", 413), 12);
$up = static function (string $lesson, string $bytes, ?string $sha = null) use ($db): array {
    $s = academyCatalogMediaStart($db, CT_OWNER, $lesson, 'ar', 'audio', strlen($bytes), $sha ?? hash('sha256', $bytes));
    foreach (str_split($bytes, 2000) as $n => $part) academyMediaUploadChunk($db, academyActor(CT_OWNER), $s['uploadId'], $n * 2000, $part);
    return academyCatalogMediaFinish($db, CT_OWNER, $s['uploadId'], '12');
};
gNo(fn () => $up($c['u1'][0], $mp3, str_repeat('a', 64)), 'بصمة', 'a damaged file');
g((int) $db->query('SELECT COUNT(*) FROM academy_catalog_media')->fetchColumn() === 0, 'a refused file leaves no row');
$file = $up($c['u1'][0], $mp3)['media'];
g(academyMediaServable($db, $file) === null, 'an unpublished file is not served');
ctPublish($db);
g((academyMediaServable($db, $file)['sha256'] ?? '') === hash('sha256', $mp3) && academyCatalogLessonFor($db, $c['u1'][0])['media'][0]['durationSeconds'] === 12, 'served with its lesson');
academyCatalogMediaDetach($db, CT_OWNER, $file, true);
g(academyMediaServable($db, $file) !== null, 'unlinking a draft leaves the published lesson whole');
$with = academyCatalogLive($db)['version'];
ctPublish($db);
g(academyMediaServable($db, $file) === null && academyCatalogLessonFor($db, $c['u1'][0])['media'] === [], 'gone after publishing');
gNo(fn () => $db->exec('DELETE FROM academy_catalog_media'), 'never dropped', 'a stored file keeps its record');
gNo(fn () => $db->exec("UPDATE academy_catalog_media SET sha256 = 'x'"), 'never replaced', 'and its fingerprint');
$path = academyCatalogMediaDirectory() . '/' . $db->query('SELECT file FROM academy_catalog_media')->fetchColumn();
rename($path, $path . '.away');
gNo(fn () => m1gPreview(['action' => 'academy_cat_rollback', 'version' => (string) $with], fn () => academyCatalogRollback($db, CT_OWNER, $with)), 'مفقود', 'no way back to a version whose file is missing');
rename($path . '.away', $path);
m1gRun(['action' => 'academy_cat_rollback', 'version' => (string) $with], fn () => academyCatalogRollback($db, CT_OWNER, $with));
g(academyMediaServable($db, $file) !== null, 'the file is back with its version');

// ---- The migration is additive and repeatable; the shared examples are current.
academyMigrate($db);
g((int) $db->query('SELECT MAX(version) FROM academy_migrations')->fetchColumn() === ACADEMY_SCHEMA_VERSION && ACADEMY_SCHEMA_VERSION === max(array_keys(ACADEMY_MIGRATIONS)), 'migration 16 is recorded and is the declared version');
echo 'academy catalog: ' . gCount() . " checks passed\n";
$db = null;
