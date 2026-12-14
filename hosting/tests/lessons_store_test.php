<?php
declare(strict_types=1);

/*
 * The unified lesson store (D-23): versions, reviews, publication, withdrawal,
 * rollback, the folder importer and the journey-package copy check.
 * Placeholder words only, never religious text; every database is temporary.
 */

require __DIR__ . '/../admin/catalog.php';
require __DIR__ . '/../admin/lessons-import.php';

function ls(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function lsThrows(callable $work, string $contains): void
{
    try { $work(); } catch (Throwable $e) {
        ls(str_contains($e->getMessage(), $contains), "expected \"$contains\", got: " . $e->getMessage());
        return;
    }
    throw new RuntimeException("FAILED: expected an error containing \"$contains\"");
}

function lsDb(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    catalogTables($db);
    return $db;
}

function lsMarkup(string $language, string $extra = ''): string
{
    $practice = JRN_LESSON_PRACTICE[$language === 'ar' ? 0 : 1];
    $summary = JRN_LESSON_SUMMARY[$language === 'ar' ? 0 : 1];
    return implode("\n", ["@title Placeholder title $language", "@subtitle Placeholder subtitle", '', "Opening paragraph$extra with a note[^1].", '',
        '::quran 1:1', 'Placeholder verse words', '', "## $practice", '', '- Placeholder step.', '', "## $summary", '', 'Placeholder summary.', '',
        '[^1]: Placeholder source.']);
}

function lsLesson(string $session = 'S-01', string $extra = ''): array
{
    $id = "lesson:synthetic-journey:$session";
    $content = [];
    foreach (['ar', 'en'] as $language) {
        $markup = lsMarkup($language, $extra);
        $content[$language] = ['title' => "Placeholder title $language", 'subtitle' => 'Placeholder subtitle', 'markup' => $markup,
            'markupSha256' => hash('sha256', $markup), 'readingMinutes' => 3, 'wordCount' => 40];
    }
    return ['schema' => LESSON_SCHEMA, 'lessonId' => $id, 'journeyId' => 'synthetic-journey', 'sessionId' => $session,
        'version' => 1, 'status' => 'draft', 'visibility' => 'private', 'content' => $content,
        'related' => [['id' => 'article:placeholder', 'title' => ['ar' => 'عنوان', 'en' => 'Title']]], 'compositionRecord' => 'composition-record.json'];
}

/** A lesson folder as the authoring step writes it. */
function lsFolder(array $lesson): string
{
    $dir = sys_get_temp_dir() . '/lesson-folder-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $id = $lesson['lessonId'];
    file_put_contents("$dir/lesson.json", catalogJson($lesson));
    foreach (['ar', 'en'] as $language) {
        // The reading copy: the same words, rendered for people.
        $copy = str_replace(['@title ', '@subtitle ', '::quran 1:1'], ['# ', '_', ''], $lesson['content'][$language]['markup']);
        file_put_contents("$dir/lesson-$language.md", $copy);
    }
    file_put_contents("$dir/composition-record.json", catalogJson(['lessonId' => $id, 'objective' => ['ar' => 'هدف', 'en' => 'Placeholder objective'],
        'informationToReference' => [], 'relationshipsUsedAsInputs' => []]));
    file_put_contents("$dir/sources.json", catalogJson(['lessonId' => $id, 'sources' => [['id' => 'quran:1:1', 'kind' => 'quran_verse', 'reference' => '1:1',
        'internalStatus' => 'private bookkeeping']]]));
    file_put_contents("$dir/proposed-relations.json", '[]');
    file_put_contents("$dir/review-report.md", 'Placeholder review notes.');
    file_put_contents("$dir/validation-report.json", catalogJson(['lessonId' => $id, 'ok' => true]));
    return $dir;
}

$db = lsDb();
$actor = 'test';

// The importer reads every required file and refuses a folder with a gap.
$dir = lsFolder(lsLesson());
unlink("$dir/sources.json");
$refused = lessonImportFolder($db, $dir, $actor, 'first import');
ls($refused['status'] === 'refused' && in_array('missing sources.json', $refused['problems'], true), 'a missing file is refused');
ls(lessonList($db) === [], 'a refused folder saves nothing');

// A reading copy that says something else is refused.
$dir = lsFolder(lsLesson());
file_put_contents("$dir/lesson-en.md", 'Different words.');
ls(lessonImportFolder($db, $dir, $actor, 'first import')['status'] === 'refused', 'a reading copy that differs is refused');

// A wrong markup hash, a package that asks to be published, or a placeholder-free gap are refused.
$bad = lsLesson();
$bad['content']['ar']['markupSha256'] = str_repeat('0', 64);
ls(in_array('content.ar.markupSha256 does not match the markup', lessonNormalize($bad + ['composition' => ['lessonId' => $bad['lessonId']], 'sources' => [['id' => 'x', 'kind' => 'y']]])['problems'], true), 'markup hash is checked');
$bad = lsLesson();
$bad['status'] = 'published';
ls(in_array('status must stay draft or private', lessonNormalize($bad + ['composition' => ['lessonId' => $bad['lessonId']], 'sources' => [['id' => 'x', 'kind' => 'y']]])['problems'], true), 'a package never publishes');

// Import, then import the same folder again: no duplicate lesson or version.
$dir = lsFolder(lsLesson());
$first = lessonImportFolder($db, $dir, $actor, 'first import');
ls($first['status'] === 'created' && $first['version'] === 1, 'first import creates version 1: ' . implode('; ', $first['problems']));
$again = lessonImportFolder($db, $dir, $actor, 'first import');
ls($again['status'] === 'unchanged' && $again['version'] === 1, 'a repeated import changes nothing');
ls(count(lessonList($db)) === 1 && count(lessonVersions($db, $first['lessonId'])) === 1, 'one lesson, one version');
$id = $first['lessonId'];

// Practice and summary are read from the markup; objectives from the composition record.
$draft = lessonRead($db, $id, 'draft', null, true);
ls($draft['lesson']['content']['en']['practice'] === '- Placeholder step.', 'practice section is kept');
ls($draft['lesson']['content']['en']['summary'] === 'Placeholder summary.', 'summary section is kept');
ls($draft['lesson']['objectives']['en'] === ['Placeholder objective'], 'objectives are kept');
ls(isset($draft['lesson']['composition']), 'an authorised draft read can include the composition record');
ls(!isset(lessonRead($db, $id, 'draft')['lesson']['composition']), 'the composition record is only included when asked');

// A draft is not readable as published.
ls(lessonRead($db, $id, 'published') === null, 'a draft has no public read');

// Gates: AI review never stands in for a human one; publishing needs the owner.
lessonRecordReview($db, $id, 1, 'automated_validation', 'tool', 'lesson_tool', 'passed', null);
lessonRecordReview($db, $id, 1, 'ai_editorial_review', 'ai', 'AI pre-review', 'passed', 'Placeholder note');
lsThrows(fn () => lessonRecordReview($db, $id, 1, 'human_scholarly_review', 'ai', 'AI', 'approved', null), 'does not take a ai reviewer');
lsThrows(fn () => lessonRecordReview($db, $id, 1, 'owner_approval', 'ai', 'AI', 'approved', null), 'does not take a ai reviewer');
lessonRecordReview($db, $id, 1, 'translation_review', 'ai', 'AI', 'approved', null);
ls(in_array('translation_review', lessonPublishGaps($db, $id, 1), true), 'an AI translation review does not open the human gate');
ls(lessonPublishGaps($db, $id, 1) === ['translation_review', 'human_scholarly_review', 'human_language_review', 'owner_approval'], 'human gates stay open');
lsThrows(fn () => lessonPublish($db, $id, 1, true, $actor), 'Not ready to publish');
foreach (['translation_review', 'human_scholarly_review', 'human_language_review', 'owner_approval'] as $stage) {
    lessonRecordReview($db, $id, 1, $stage, 'human', 'Synthetic reviewer', 'approved', null);
}
lsThrows(fn () => lessonPublish($db, $id, 1, false, $actor), 'owner');
lessonPublish($db, $id, 1, true, $actor);
ls(lessonRead($db, $id, 'published')['version'] === 1, 'version 1 is published');
ls(!isset(lessonRead($db, $id, 'published')['lesson']['composition']), 'a public read never has the composition record');
ls(!isset(lessonRead($db, $id, 'published')['lesson']['sources'][0]['internalStatus']), 'a public read drops internal bookkeeping');

// A new draft version leaves the published version as it is.
$dir2 = lsFolder(lsLesson('S-01', ' (revised)'));
$second = lessonImportFolder($db, $dir2, $actor, 'editorial corrections');
ls($second['status'] === 'created' && $second['version'] === 2, 'a changed folder makes version 2');
ls(lessonRead($db, $id, 'published')['version'] === 1, 'the published version stays 1 while 2 is a draft');
ls(lessonRead($db, $id, 'draft')['version'] === 2 && lessonRead($db, $id, 'draft')['publishedVersion'] === 1, 'the draft read shows both');
ls(lessonPublishGaps($db, $id, 2) !== [], 'reviews of version 1 do not carry over to version 2');
ls(lessonRead($db, $id, 'published', 2) === null, 'version 2 is not readable as published');

// Publish 2, withdraw, roll back to 1. Nothing is deleted.
lessonRecordReview($db, $id, 2, 'automated_validation', 'tool', 'lesson_tool', 'passed', null);
foreach (['translation_review', 'human_scholarly_review', 'human_language_review', 'owner_approval'] as $stage) {
    lessonRecordReview($db, $id, 2, $stage, 'human', 'Synthetic reviewer', 'approved', null);
}
lessonPublish($db, $id, 2, true, $actor);
ls(lessonPublishedVersion($db, $id) === 2, 'version 2 is published');
lessonWithdraw($db, $id, 'synthetic withdrawal', true, $actor);
ls(lessonRead($db, $id, 'published') === null, 'a withdrawn lesson has no public read');
ls(lessonRead($db, $id, 'draft')['version'] === 2, 'a withdrawal keeps every version');
lsThrows(fn () => lessonRollback($db, $id, 3, 'no such', true, $actor), 'published before');
lessonRollback($db, $id, 1, 'back to the first version', true, $actor);
ls(lessonPublishedVersion($db, $id) === 1, 'rollback restores version 1');
ls(array_column(lessonPublicationHistory($db, $id), 'action') === ['publish', 'publish', 'withdraw', 'rollback'], 'the publication history is complete');
ls(count(lessonVersions($db, $id)) === 2, 'both versions remain');

// The store is append-only.
lsThrows(fn () => $db->exec("UPDATE lesson_versions SET change_reason = 'x'"), 'append-only');
lsThrows(fn () => $db->exec('DELETE FROM lesson_publications'), 'append-only');
lsThrows(fn () => $db->exec('DELETE FROM lesson_reviews'), 'append-only');

// Progress safety: the lesson and session ids never change between versions.
foreach ([1, 2] as $v) {
    $row = lessonVersion($db, $id, $v);
    ls($row['body']['lessonId'] === $id && $row['body']['sessionId'] === 'S-01', "version $v keeps the stable ids");
}

// A journey session carries a derived read copy that must equal the store version it names.
$copy = lessonJourneyDocuments($db, $id, 2);
$body = ['documents' => $copy['documents'], 'source' => $copy['source']];
ls(lessonCheckJourneyCopy($db, 'synthetic-journey', 'S-01', $body) === [], 'an exact copy passes');
$body['documents'][1]['plainText'] .= "\nchanged";
ls(lessonCheckJourneyCopy($db, 'synthetic-journey', 'S-01', $body) !== [], 'a changed copy is refused');
$body = ['documents' => $copy['documents'], 'source' => ['lessonId' => $id, 'lessonVersion' => '9']];
ls(lessonCheckJourneyCopy($db, 'synthetic-journey', 'S-01', $body) !== [], 'an unknown version is refused');
ls(lessonCheckJourneyCopy($db, 'synthetic-journey', 'S-02', ['documents' => $copy['documents'], 'source' => $copy['source']]) !== [], 'a copy under another session is refused');

// A second lesson in the same store keeps its own versions.
$other = lessonImportFolder($db, lsFolder(lsLesson('S-02')), $actor, 'first import');
ls($other['version'] === 1 && count(lessonList($db)) === 2, 'lessons are independent');
ls(count(lessonList($db, 'synthetic-journey')) === 2 && lessonList($db, 'another') === [], 'list by journey');

echo "lesson store tests passed\n";
