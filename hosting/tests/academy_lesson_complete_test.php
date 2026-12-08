<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../admin/academy-drive-import.php';
require_once __DIR__ . '/../admin/academy-feed.php';

/*
 * Completing a lesson that already has a draft (revision 1) from the production folder layout: numbered part folders,
 * lesson card, recording scripts, headed review cards, C/I activity and evidence headings. Synthetic wording only.
 */
function alc(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/acdb-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$noSleep = static function (float $s): void {};
$L = 'FND-AQD-01';
$n = 'NORMAL_TEXT';
$h = 'HEADING_2';

function alcDoc(array $pairs): array
{
    $body = [];
    foreach ($pairs as [$style, $text]) $body[] = ['paragraph' => ['elements' => [['textRun' => ['content' => $text . "\n"]]], 'paragraphStyle' => ['namedStyleType' => $style]]];
    return ['content' => ['tabs' => [['documentTab' => ['body' => ['content' => $body]]]]]];
}
$cards = static fn(bool $complete): array => alcDoc([['TITLE', 'بطاقات | Cards'], [$n, "{$L} • وحدة • v1.0"],
    [$h, "{$L}-R01 • عنوان | Title"], [$n, 'الوجه: سؤال؟ | Question?'], [$n, 'الظهر: جواب. | Answer.'], [$n, "المهارة: مهارة / Skill. الدليل {$L}-E03."],
    [$h, "{$L}-R02 • عنوان ثان | Second"], [$n, 'الوجه: سؤال ثان؟ | Second question?'], ...($complete ? [[$n, 'الظهر: جواب ثان. | Second answer.']] : []),
    [$n, "المهارة: مهارة / Skill. الدليل {$L}-E01."],
    [$h, "{$L}-R03 • عنوان ثالث | Third"], [$n, 'الوجه: ثالث؟ | Third?'], [$n, 'الظهر: ثالث. | Third.'], [$n, "المهارة: م / S. الدليلان {$L}-E05 و{$L}-E07."],
    [$h, 'مواعيد العرض | Review schedule'], [$n, 'بعد يوم ثم ٣ أيام.']]);
$docs = [
    'DOCAR0000001' => alcDoc([['TITLE', 'ما العنوان؟'], ['HEADING_1', 'قسم'], [$n, 'فقرة عربية.']]),
    'DOCEN0000001' => alcDoc([['TITLE', 'What title?'], [$n, 'English paragraph.']]),
    'DOCSA0000001' => alcDoc([['TITLE', 'نص التسجيل'], [$n, 'نص يُقرأ.']]),
    'DOCSE0000001' => alcDoc([['TITLE', 'Recording script'], [$n, 'Text to read.']]),
    'DOCQZ0000001' => alcDoc([['TITLE', 'اختبار | Quiz'], [$n, "{$L}-QUIZ • ١ سؤال"], [$h, '١ • موضوع | Topic'],
        [$n, "{$L}-Q01 • multiple_choice • فهم / comprehension • eligible_for: lesson_quiz"], [$n, 'سؤال؟ | Question?'],
        [$n, 'O01 • أ | A'], [$n, 'O02 • ب | B'], [$n, 'المفتاح O02. صواب: لأن | Correct: because'], [$n, 'تصحيح: حاول | Try again: retry'],
        [$n, "الدليل {$L}-E03."], [$h, 'التصحيح | Scoring'], [$n, 'نقطة للصحيح. النجاح ١ من ١.']]),
    'DOCFC0000001' => $cards(true),
    'DOCAC0000001' => alcDoc([['TITLE', 'سؤال النشاط؟'], [$n, 'Activity question?'], [$n, "{$L}-A01 • classification • ترتيب العرض ١ • ٢–٤ دقائق • v1.0"],
        [$n, 'الهدف: هدف. | Objective: Goal.'], [$h, 'تعليمات المتعلم | Instructions'], [$n, 'اقرأ.'], [$n, 'Read.'],
        [$h, 'الفئات | Categories'], [$n, 'C1 • أولى | First'], [$n, 'C2 • ثانية | Second'],
        [$h, 'البطاقات | Cards'], [$n, 'I1 • بطاقة | Card'], [$n, 'I2 • بطاقة ثانية | Second card'],
        [$h, 'مفتاح التصحيح والتغذية الراجعة | Key and feedback'], [$n, 'I1 → C1 • صواب: نعم. | Correct: Yes.'],
        [$n, "عند الخطأ: أعد. | Try again: Again. • {$L}-E05"], [$n, 'I2 → C2 • صواب: نعم. | Correct: Yes.'],
        [$n, "عند الخطأ: أعد. | Try again: Again. • {$L}-E04، {$L}-E06"],
        [$h, 'التشغيل | Delivery'], [$n, 'المفتاح الكامل I1=C1، I2=C2.'], [$n, 'زر التحقق: تحقق / Check.']]),
    'DOCEV0000001' => alcDoc([['TITLE', 'سجل الأدلة'], [$n, "{$L} • v1.0"],
        ...array_merge(...array_map(static fn(int $i): array => [[$h, sprintf('%s-E%02d • عنوان | Title', $L, $i)], [$n, "نص {$i} ﴿مشكول﴾ https://example.org/{$i}"]], range(1, 9))),
        [$h, 'النصوص والحقوق | Text and permissions'], [$n, 'ملاحظة حقوق.'],
        [$h, 'الربط داخل مدار الهدى | In-app reading'], [$n, 'سجل hadeethenc:1، منشور. | Open it.']]),
    'DOCRV0000001' => alcDoc([['TITLE', 'بطاقة الدرس وسجل المراجعة'], [$n, "{$L} • v1.0 • ٤ ديسمبر • مسودة"],
        [$h, 'بيانات الدرس | Lesson metadata'], [$n, 'العنوان: ما العنوان؟'], [$n, 'English title: What title?'],
        [$n, 'التأسيس / Foundation • العقيدة / Creed (AQD) • الوحدة الأولى / Unit one • الترتيب: ١ من ١٠ في المسار، و١ من ٨٠ في المستوى. متطلبات سابقة: لا توجد.'],
        [$n, 'الوصف: وصف الدرس.'], [$n, 'Description: The lesson.'], [$n, 'الهدف المعتمد: هدف. | Goal.'], [$n, 'مؤشرات الفهم: مؤشر. | Indicator.'],
        [$n, 'المدة: نحو ٥ دقائق.'], [$h, 'ملاحظات التسجيل | Recording notes'], [$n, 'ملاحظة تسجيل داخلية.'],
        [$h, 'سجل المراجعة | Review record'], [$n, 'ملاحظة المراجع الداخلية.']]),
];
$doc = static fn(string $id, string $name): array => ['id' => $id, 'name' => $name, 'mimeType' => ACADEMY_DRIVE_DOC_MIME, 'modifiedTime' => '2026-12-04T00:00:00Z', 'version' => '1'];
$folder = static fn(string $id, string $name): array => ['id' => $id, 'name' => $name, 'mimeType' => ACADEMY_DRIVE_FOLDER_MIME, 'modifiedTime' => '2026-12-04T00:00:00Z'];
$tree = [
    'ROOTFOLDER0001' => [$folder('LESSONFOLDER01', $L)],
    'LESSONFOLDER01' => [$folder('FOLDERPART01', '01 - Lesson AR'), $folder('FOLDERPART02', '02 - Lesson EN'), $folder('FOLDERPART03', '03 - Voiceover AR'), $folder('FOLDERPART04', '04 - Voiceover EN'),
        $folder('FOLDERPART05', '05 - Activity'), $folder('FOLDERPART06', '06 - Quiz'), $folder('FOLDERPART07', '07 - Flashcards'), $folder('FOLDERPART08', '08 - Evidence & Sources'), $folder('FOLDERPART10', '10 - Review')],
    'FOLDERPART01' => [$doc('DOCAR0000001', 'المقال العربي — v1.0')], 'FOLDERPART02' => [$doc('DOCEN0000001', 'English article — v1.0')],
    'FOLDERPART03' => [$doc('DOCSA0000001', 'نص التسجيل العربي — v1.0')], 'FOLDERPART04' => [$doc('DOCSE0000001', 'English recording script — v1.0')],
    'FOLDERPART05' => [$doc('DOCAC0000001', 'نشاط التصنيف — v1.0')], 'FOLDERPART06' => [$doc('DOCQZ0000001', 'الاختبار ومفتاح الإجابة | Quiz — v1.0')],
    'FOLDERPART07' => [$doc('DOCFC0000001', 'بطاقات المراجعة | Review cards — v1.0')], 'FOLDERPART08' => [$doc('DOCEV0000001', 'سجل الأدلة والمصادر — v1.0')],
    'FOLDERPART10' => [$doc('DOCRV0000001', 'بطاقة الدرس وسجل المراجعة — v1.0')],
];
$drive = new AcademyFakeDrive($tree, $docs);
$job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
$parts = $db->query("SELECT part FROM academy_drive_files WHERE lesson_id = '{$L}' ORDER BY part")->fetchAll(PDO::FETCH_COLUMN);
alc($parts === ['activity', 'article_ar', 'article_en', 'evidence', 'flashcards', 'quiz', 'review', 'script_ar', 'script_en'], 'every part classified from its folder: ' . json_encode($parts));

// Revision 1 as production has it: lesson with two articles, quiz and question, five links, two audio slots.
$rev1 = academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'rev1', 'items' => [
    ['kind' => 'lesson', 'body' => ['id' => $L, 'title' => ['ar' => 'ما العنوان؟', 'en' => 'What title?'], 'blocks' => [['type' => 'paragraph', 'language' => 'ar', 'text' => ['ar' => 'فقرة عربية.']]],
        'legacyNote' => 'kept from revision 1']],
    ['kind' => 'quiz', 'body' => ['id' => "{$L}-QUIZ", 'lessonId' => $L, 'questionIds' => ["{$L}-Q01"], 'questionCount' => 1, 'passMark' => 1]],
], 'relationships' => array_map(static fn(int $v): array => ['from' => $L, 'targetType' => 'quran_verse', 'targetRef' => "1:{$v}"], range(1, 5)),
    'media' => [['lessonId' => $L, 'language' => 'ar', 'type' => 'audio'], ['lessonId' => $L, 'language' => 'en', 'type' => 'audio']]], 'drive:user:1', true);
alc($rev1['created'] === 2, 'revision 1 in place');
$links = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM academy_relationships WHERE from_id = '{$L}'")->fetchColumn();
$slots = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE lesson_id = '{$L}'")->fetchColumn();
alc($links() === 5 && $slots() === 2, 'five links and two audio slots');

// The extract the MCP tool reports.
$x = academyDriveLessonExtract($db, $drive, $L);
alc($x['importable'] === true && $x['problems'] === [], 'importable: ' . json_encode($x['problems'], JSON_UNESCAPED_UNICODE));
alc($x['components']['flashcards']['cards'] === 3 && $x['components']['evidence']['entries'] === 9 && $x['components']['activity']['keyed'] === 2, 'component counts');
alc($x['components']['review']['state'] === 'ok' && $x['components']['script_ar']['state'] === 'ok', 'lesson card and scripts read');

// Import: revision 2, revision 1 kept, nothing duplicated or lost.
$run = static function (array $scope) use ($db, $drive, $noSleep): array {
    $job = academyDriveImportStart($db, 'user:1', $scope);
    do { $j = academyDriveImportStep($db, $drive, $job, 5, 20.0, $noSleep); } while ($j['status'] === 'running');
    return [$job, $j];
};
[$job, $j] = $run(['lessons' => [$L]]);
alc($j['counts']['done'] === 1 && $j['counts']['failed'] === 0, 'import done ' . json_encode($j['counts']));
$lesson = academyItem($db, 'lesson', $L);
alc((int) $lesson['revision'] === 2 && $lesson['published_revision'] === null, 'lesson at revision 2, still a draft');
alc(academyRevisionBody($db, 'lesson', $L, 1)['legacyNote'] === 'kept from revision 1', 'revision 1 stays in history');
$body = academyLatestBody($db, 'lesson', $L);
alc($body['legacyNote'] === 'kept from revision 1', 'a field only revision 1 had is carried forward');
alc($body['description']['ar'] === 'وصف الدرس.' && $body['trackOrder'] === 1 && $body['levelOrder'] === 1, 'lesson card fields on the lesson');
alc($body['internal']['review'] === ['ملاحظة المراجع الداخلية.'] && isset($body['scripts']['ar'], $body['scripts']['en']), 'internal notes and scripts kept for the dashboard');
alc((int) academyItem($db, 'quiz', "{$L}-QUIZ")['revision'] === 1, 'unchanged quiz keeps revision 1');
alc(count(array_filter(['R01', 'R02', 'R03'], static fn(string $r): bool => academyItem($db, 'flashcard', "{$L}-{$r}") !== null)) === 3, 'three cards');
alc(academyItem($db, 'activity', "{$L}-A01") !== null && academyLatestBody($db, 'activity', "{$L}-A01")['key'] === ['I1' => ['C1'], 'I2' => ['C2']], 'activity and its key');
alc($links() === 5 && $slots() === 2, 'links and audio slots untouched');
alc((int) $db->query("SELECT COUNT(*) FROM academy_items WHERE kind = 'lesson'")->fetchColumn() === 1, 'no duplicate lesson');
alc((int) $db->query("SELECT COUNT(*) FROM academy_drive_files WHERE lesson_id = '{$L}' AND state <> 'unchanged'")->fetchColumn() === 0, 'every part marked imported');

// Nothing was published and the feed shows nothing.
$feed = iterator_to_array((function () use ($db) { foreach (academyFeedSections($db) as $s) yield $s; })(), false);
alc($feed[0][1]['levels'] === [], 'feed has no lessons while nothing is published');
// If it were published, internal notes, scripts, source ids and delivery notes would still stay out.
$db->exec("UPDATE academy_items SET published_revision = revision WHERE id IN ('{$L}', '{$L}-A01')");
$sections = iterator_to_array((function () use ($db) { foreach (academyFeedSections($db) as $s) yield $s; })(), false);
$lessonSection = null;
foreach ($sections as [$path, $data]) if ($path[0] === 'lessons') $lessonSection = $data[$L];
alc($lessonSection !== null && !isset($lessonSection['lesson']['internal']) && !isset($lessonSection['lesson']['scripts']) && !isset($lessonSection['lesson']['sourceDocuments']), 'feed drops internal fields');
alc(!isset($lessonSection['activities'][0]['delivery']) && isset($lessonSection['activities'][0]['key']), 'feed drops delivery notes');
$db->exec("UPDATE academy_items SET published_revision = NULL WHERE id IN ('{$L}', '{$L}-A01')");

// Re-running changes nothing.
[, $j] = $run(['lessons' => [$L], 'mode' => 'all']);
alc((int) academyItem($db, 'lesson', $L)['revision'] === 2, 'second import: no new revision ' . json_encode($j['counts']));

// An incomplete part: the written cards stay, the part is not marked imported, the lesson is not importable.
$drive->docs['DOCFC0000001'] = $cards(false);
$drive->tree['FOLDERPART07'][0]['modifiedTime'] = '2026-12-05T00:00:00Z';
$job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
$x = academyDriveLessonExtract($db, $drive, $L);
alc($x['importable'] === false && $x['components']['flashcards']['state'] === 'incomplete' && str_contains(implode('|', $x['problems']), 'R02: back is missing'), 'missing card reported');
[$job] = $run(['lessons' => [$L]]);
alc((string) $db->query("SELECT state FROM academy_drive_files WHERE file_id = 'DOCFC0000001'")->fetchColumn() === 'changed', 'incomplete part stays changed for the next run');
alc(str_contains(implode('|', array_column(academyJobLogLines($db, $job, 0, 50), 'message')), 'R02: back is missing'), 'the job log names the missing card');

// A person's edit of a child record (a card) is a conflict, not overwritten.
$card = academyLatestBody($db, 'flashcard', "{$L}-R01");
$card['back']['en'] = 'Edited by a reviewer.';
academySave($db, 'flashcard', $card, (int) academyItem($db, 'flashcard', "{$L}-R01")['revision'], 'user:2');
$drive->docs['DOCFC0000001'] = $cards(true);
$drive->tree['FOLDERPART07'][0]['modifiedTime'] = '2026-12-06T00:00:00Z';
$job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
[$job, $j] = $run(['lessons' => [$L], 'mode' => 'all']);
alc($j['counts']['failed'] === 1, 'conflict reported ' . json_encode($j['counts']));
alc(str_contains(implode('|', array_column(academyDriveImportItems($db, $job), 'error')), "flashcard {$L}-R01 was last written by user:2"), 'conflict names the edited card');
alc(academyLatestBody($db, 'flashcard', "{$L}-R01")['back']['en'] === 'Edited by a reviewer.', 'the reviewer edit is intact');

// An activity no structured reader can read does not hold the lesson back and is not hidden: it is kept as written as an
// open activity, never graded automatically, with no key made up for it.
$drive->docs['DOCAC0000001'] = alcDoc([['TITLE', 'نشاط'], [$n, "{$L}-A01 | نشاط بصيغة غير معروفة / Unknown layout | v0.1"], [$n, 'I01: سطر تجريبي؟ / Sample line? Key X.']]);
$drive->tree['FOLDERPART05'][0]['modifiedTime'] = '2026-12-07T00:00:00Z';
$job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
$x = academyDriveLessonExtract($db, $drive, $L);
alc($x['importable'] === true && $x['deferred'] === [] && $x['components']['activity']['state'] === 'ok' && $x['components']['activity']['reader'] === 'generic-open', 'an unreadable activity is read as an open activity ' . json_encode($x['problems'], JSON_UNESCAPED_UNICODE));
alc(str_contains(implode('|', $x['warnings']), 'activity: structured reading stopped') && str_contains(implode('|', $x['warnings']), 'nothing is graded automatically'), 'the structured problems stay visible as warnings');
$open = array_values(array_filter($x['items'], static fn(array $i): bool => $i['kind'] === 'activity'));
alc(count($open) === 1 && $open[0]['body']['id'] === "{$L}-A01" && $open[0]['body']['gradingMode'] === 'ungraded' && !isset($open[0]['body']['key']), 'one ungraded activity, no key made up');
alc(($open[0]['body']['blocks'][0]['text']['ar'] ?? '') === 'I01: سطر تجريبي؟' && ($open[0]['body']['blocks'][0]['text']['en'] ?? '') === 'Sample line? Key X.', 'its text is kept as written');
alc(academyValidate('activity', $open[0]['body']) === [], 'the open activity passes the record checks');

// With no learner-facing text at all, the activity is deferred and kept internally as before.
$drive->docs['DOCAC0000001'] = alcDoc([['TITLE', 'نشاط'], [$n, "{$L}-A01 | نشاط بصيغة غير معروفة / Unknown layout | v0.1"], [$n, 'completion_mode: none']]);
$drive->tree['FOLDERPART05'][0]['modifiedTime'] = '2026-12-07T01:00:00Z';
$job = academyDriveScanStart($db, 'ROOTFOLDER0001', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');
$x = academyDriveLessonExtract($db, $drive, $L);
alc($x['importable'] === true && $x['deferred'] === ['activity'] && $x['components']['activity']['state'] === 'incomplete', 'an activity with no text is deferred');
alc(($x['lesson']['internal']['activityRaw'][1][1] ?? '') === "{$L}-A01 | نشاط بصيغة غير معروفة / Unknown layout | v0.1", 'the activity is kept as written');
alc(!in_array('activity', array_column($x['items'], 'kind'), true), 'no activity record is made up');

echo "Academy lesson completion tests passed\n";
