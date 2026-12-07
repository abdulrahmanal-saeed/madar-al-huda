<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../admin/academy-drive-import.php';

/*
 * A lesson first saved from an owner-confirmed MCP package (actor mcp-key:N), then completed from Drive:
 * revision 1 stays in history, its blocks, questions, quiz, links and media slots are kept as they are,
 * Drive adds only what was missing, nothing is duplicated, forced or published. Synthetic text only.
 */
function apc(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/acdb-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
function apcDoc(array $pairs): array
{
    $body = [];
    foreach ($pairs as [$style, $text]) $body[] = ['paragraph' => ['elements' => [['textRun' => ['content' => $text . "\n"]]], 'paragraphStyle' => ['namedStyleType' => $style]]];
    return ['content' => ['tabs' => [['documentTab' => ['body' => ['content' => $body]]]]]];
}
$L = 'FND-AQD-01';
$n = 'NORMAL_TEXT';
$docs = [
    'PKGLESSONAR01' => apcDoc([['TITLE', 'عنوان من Drive'], ['HEADING_1', 'قسم'], [$n, 'فقرة عربية من Drive.']]),
    'PKGLESSONEN01' => apcDoc([['TITLE', 'Title from Drive'], [$n, 'English paragraph from Drive.']]),
    'PKGQUIZDOC001' => apcDoc([['TITLE', 'اختبار | Quiz'], [$n, "{$L}-QUIZ • ١ سؤال"], ['HEADING_2', '١ • موضوع | Topic'],
        [$n, "{$L}-Q01 • multiple_choice • فهم / comprehension • eligible_for: lesson_quiz"], [$n, 'سؤال؟ | Question?'],
        [$n, 'O01 • أ | A'], [$n, 'O02 • ب | B'], [$n, 'المفتاح O02. صواب: لأن | Correct: because'], [$n, 'تصحيح: حاول | Try again: retry'],
        [$n, "الدليل {$L}-E01."], ['HEADING_2', 'التصحيح | Scoring'], [$n, 'نقطة للصحيح. النجاح ١ من ١.']]),
    'PKGCARDSDOC01' => apcDoc([['TITLE', 'بطاقات'], [$n, "{$L}-R01 • O1 • E01"], [$n, 'سؤال؟ / Question?'], [$n, 'جواب. / Answer.']]),
    'PKGEVIDENCE01' => apcDoc([['HEADING_2', "{$L}-E01 • عنوان | Title"], [$n, 'نص الدليل. https://example.org/x']]),
];
$file = static fn (string $id, string $name): array => ['id' => $id, 'name' => $name, 'mimeType' => ACADEMY_DRIVE_DOC_MIME, 'modifiedTime' => '2026-12-07T00:00:00Z', 'version' => '1'];
$drive = new AcademyFakeDrive(['PKGROOTFOLDER' => [$file('PKGLESSONAR01', "{$L} - 01 - Lesson AR"), $file('PKGLESSONEN01', "{$L} - 02 - Lesson EN"),
    $file('PKGQUIZDOC001', "{$L} - 06 - Quiz"), $file('PKGCARDSDOC01', "{$L} - 07 - Flashcards"), $file('PKGEVIDENCE01', "{$L} - 08 - Evidence & Sources")]], $docs);
$job = academyDriveScanStart($db, 'PKGROOTFOLDER', 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job, 50); } while ($j['status'] === 'running');

// Revision 1 from an MCP package: the same quiz and question ids as Drive (the question wording differs), plus
// links and media slots that Drive does not carry.
$x = academyDriveLessonExtract($db, $drive, $L);
$byKind = [];
foreach ($x['items'] as $i) $byKind[$i['kind']][] = $i;
$question = $byKind['question'][0]['body'];
$question['prompt'] = ['ar' => 'صياغة الحزمة؟', 'en' => 'Package wording?'];
$packageLesson = ['id' => $L, 'title' => ['ar' => 'عنوان الحزمة', 'en' => 'Package title'],
    'blocks' => [['type' => 'paragraph', 'language' => 'ar', 'text' => ['ar' => 'نص الحزمة.']], ['type' => 'paragraph', 'language' => 'en', 'text' => ['en' => 'Package text.']]],
    'sourceDocuments' => ['article_ar' => 'PKGLESSONAR01']];
$pkg = ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'test', 'items' => [['kind' => 'lesson', 'body' => $packageLesson], $byKind['quiz'][0], ['kind' => 'question', 'body' => $question]],
    'media' => [['lessonId' => $L, 'language' => 'ar', 'type' => 'audio'], ['lessonId' => $L, 'language' => 'en', 'type' => 'audio']],
    'relationships' => [['from' => $L, 'targetType' => 'quran_verse', 'targetRef' => '51:56'], ['from' => $L, 'targetType' => 'quran_verse', 'targetRef' => '98:5']]];
$r = academyImport($db, $pkg, 'mcp-key:2', true);
apc($r['created'] === 3 && $r['quarantined'] === 0, 'package saved: ' . json_encode($r));
$countRows = static fn (string $t): int => (int) $db->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
$linksBefore = $countRows('academy_relationships');
$mediaBefore = $countRows('academy_media');
$questionRevBefore = (int) academyItem($db, 'question', $question['id'])['revision'];
apc(academyRecordOrigin($db, 'lesson', $L) === 'package' && academyRecordOrigin($db, 'question', $question['id']) === 'package', 'origin is the package');

// Preview: no conflict, a completion report, nothing saved.
$preview = academyDriveImportStart($db, 'mcp-key:2', ['lessons' => [$L], 'mode' => 'all', 'dryRun' => true]);
do { $p = academyDriveImportStep($db, $drive, $preview); } while ($p['status'] === 'running');
apc($p['counts']['failed'] === 0 && $p['counts']['done'] === 1, 'preview of a package draft does not fail: ' . json_encode($p['counts']));
$detail = json_decode((string) academyDriveImportItems($db, $preview)[0]['detail'], true);
$c = $detail['completion'];
apc($c['mode'] === 'complete' && in_array('evidence', $c['lessonAdded'], true) && in_array('blocks', $c['lessonKept'], true) && in_array('title.ar', $c['lessonKept'], true),
    'lesson: evidence added, package blocks and title kept ' . json_encode($c));
apc(in_array('question ' . $question['id'], $c['itemsKeptDiffer'], true) && in_array('quiz ' . $byKind['quiz'][0]['body']['id'], $c['itemsKept'], true), 'items kept ' . json_encode($c));
apc((int) academyItem($db, 'lesson', $L)['revision'] === 1, 'the preview saved nothing');

// Commit: revision 2 completes revision 1.
$commit = academyDriveImportStart($db, 'mcp-key:2', ['lessons' => [$L], 'mode' => 'all']);
do { $p = academyDriveImportStep($db, $drive, $commit); } while ($p['status'] === 'running');
apc($p['counts']['failed'] === 0, 'commit ok');
$lesson = academyItem($db, 'lesson', $L);
$body = academyLatestBody($db, 'lesson', $L);
apc((int) $lesson['revision'] === 2 && $lesson['published_revision'] === null && $lesson['status'] === 'draft', 'revision 2, still a draft');
apc(academyCanonicalJson(academyRevisionBody($db, 'lesson', $L, 1)) === academyCanonicalJson($packageLesson), 'revision 1 kept in history unchanged');
apc(academyCanonicalJson($body['blocks']) === academyCanonicalJson($packageLesson['blocks']) && $body['title'] === $packageLesson['title'] && $body['sourceDocuments']['article_ar'] === 'PKGLESSONAR01', 'package values kept');
apc(!empty($body['evidence']), 'evidence added from Drive');
apc((int) academyItem($db, 'question', $question['id'])['revision'] === $questionRevBefore && academyCanonicalJson(academyLatestBody($db, 'question', $question['id'])['prompt']) === academyCanonicalJson($question['prompt']), 'package question untouched');
$card = $byKind['flashcard'][0]['body']['id'];
apc(academyItem($db, 'flashcard', $card) !== null, 'missing review card added');
apc($countRows('academy_relationships') === $linksBefore && $countRows('academy_media') === $mediaBefore, 'links and media slots intact');
apc((int) $db->query("SELECT COUNT(*) FROM academy_items WHERE kind = 'question'")->fetchColumn() === 1, 'no duplicate question');
apc((int) $db->query('SELECT COUNT(*) FROM academy_items WHERE published_revision IS NOT NULL')->fetchColumn() === 0, 'nothing published');

// Running it again changes nothing; the lesson stays protected after the Drive revision.
$again = academyDriveImportStart($db, 'mcp-key:2', ['lessons' => [$L], 'mode' => 'all']);
do { $p = academyDriveImportStep($db, $drive, $again); } while ($p['status'] === 'running');
apc($p['counts']['failed'] === 0 && (int) academyItem($db, 'lesson', $L)['revision'] === 2 && academyCanonicalJson(academyLatestBody($db, 'lesson', $L)['blocks']) === academyCanonicalJson($packageLesson['blocks']), 'a second run adds no revision');

// A person's later edit still stops the import (no completion over a dashboard edit).
$edited = academyLatestBody($db, 'lesson', $L);
$edited['title']['ar'] = 'تعديل يدوي';
academySave($db, 'lesson', $edited, 2, 'user:9');
$person = academyDriveImportStart($db, 'mcp-key:2', ['lessons' => [$L], 'mode' => 'all', 'dryRun' => true]);
do { $p = academyDriveImportStep($db, $drive, $person); } while ($p['status'] === 'running');
apc($p['counts']['failed'] === 1 && str_contains((string) academyDriveImportItems($db, $person, 'failed')[0]['error'], 'user:9'), 'a person edit is a conflict');

// The merge helper: lists are whole values, nested maps are completed key by key.
[$m, $a, $d] = academyCompleteBody(['t' => ['ar' => 'x', 'en' => ''], 'l' => [1, 2]], ['t' => ['ar' => 'y', 'en' => 'z'], 'l' => [3], 'n' => 'new']);
apc($m === ['t' => ['ar' => 'x', 'en' => 'z'], 'l' => [1, 2], 'n' => 'new'] && $a === ['t.en', 'n'] && $d === ['t.ar', 'l'], 'merge ' . json_encode([$m, $a, $d]));
echo "Academy package completion tests passed\n";
