<?php
declare(strict_types=1);

/*
 * The pilot review channel: keys, the reader's feed, decisions on an exact text.
 * Placeholder words only; every database is temporary.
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

require __DIR__ . '/../admin/pilot-review.php';

$db = lsDb();
foreach (['S-01', 'S-02'] as $s) {
    $r = lessonImportFolder($db, lsFolder(lsLesson($s)), 'test', 'import');
    ls($r['status'] === 'created', 'import ' . $s);
}
$id = 'lesson:synthetic-journey:S-01';

// Keys: stored as a hash, found by the plain key, revoked at once.
$scholar = pilotKeyCreate($db, 'Scholar One', 'scholar');
$language = pilotKeyCreate($db, 'Language One', 'language');
$tester = pilotKeyCreate($db, 'Tester One', 'tester');
ls(!str_contains(json_encode($db->query('SELECT * FROM pilot_keys')->fetchAll()), $scholar['key']), 'the plain key is never stored');
lsThrows(static fn () => pilotKeyCreate($db, 'X', 'owner'), 'دور غير معروف');
lsThrows(static fn () => pilotKeyCreate($db, ' ', 'scholar'), 'اكتب اسم');
ls(pilotAuthenticate($db, 'mpk_' . str_repeat('0', 40)) === null, 'unknown key refused');
ls(pilotAuthenticate($db, 'nonsense') === null, 'malformed key refused');
$sp = pilotAuthenticate($db, $scholar['key']);
$lp = pilotAuthenticate($db, $language['key']);
$tp = pilotAuthenticate($db, $tester['key']);
ls($sp['role'] === 'scholar' && $lp['name'] === 'Language One', 'keys resolve to their person');

// The reader sees every lesson, newest version, with its text and nothing published.
$payload = pilotPayload($db, $sp);
ls(count($payload['lessons']) === 2 && $payload['stage'] === 'human_scholarly_review', 'the feed lists both lessons');
$first = $payload['lessons'][0];
ls($first['needsMe'] === true && $first['mine'] === null && $first['ar'] !== '' && $first['en'] !== '', 'a lesson no one reviewed needs the scholar');
ls(lessonPublishedVersion($db, $id) === null, 'nothing is published');

// A decision is recorded under the person's own stage and name, kind human.
$out = pilotRecordReview($db, $sp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'approved']);
ls($out['mine'] === 'approved' && $out['needsMe'] === false && $out['state']['human_scholarly_review'] === 'approved', 'the scholar approves');
$stored = lessonReviews($db, $id, 1);
ls(count($stored) === 1 && $stored[0]['reviewer'] === 'Scholar One' && $stored[0]['reviewerKind'] === 'human' && $stored[0]['stage'] === 'human_scholarly_review', 'stored under the right stage and name');
ls($out['state']['human_language_review'] === 'not_started', 'the other stages are untouched');

// Reviewed work is not asked again; the language reviewer still sees it as theirs to do.
ls(pilotPayload($db, $sp)['lessons'][0]['needsMe'] === false, 'reviewed: not asked again');
ls(pilotPayload($db, $lp)['lessons'][0]['needsMe'] === true, 'the language review is still open');

// Changes need words; a tester only leaves notes, and a note changes no stage.
lsThrows(static fn () => pilotRecordReview($db, $lp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'changes_requested']), 'needs its words');
lsThrows(static fn () => pilotRecordReview($db, $tp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'approved']), 'only leave notes');
$noted = pilotRecordReview($db, $tp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'note', 'notes' => 'a typo in paragraph 2']);
ls($noted['state']['translation_review'] === 'not_started' && count($noted['reviews']) === 2, 'a note is kept and changes no stage');
lsThrows(static fn () => pilotRecordReview($db, $lp, ['lessonId' => 'lesson:synthetic-journey:NOPE', 'version' => 1, 'hash' => 'x', 'decision' => 'approved']), 'No such lesson');
lsThrows(static fn () => pilotRecordReview($db, $lp, ['lessonId' => $id, 'version' => '1', 'hash' => $first['hash'], 'decision' => 'approved']), 'Malformed');
lsThrows(static fn () => pilotRecordReview($db, $lp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'rejected']), 'Unknown decision');

// Names: a reviewer sees only their own; the dashboard (no person) sees all.
$seen = pilotPayload($db, $lp)['lessons'][0]['reviews'];
ls(array_unique(array_column($seen, 'reviewer')) === [PILOT_OTHER_REVIEWER], 'another reviewer is not named: ' . json_encode($seen, JSON_UNESCAPED_UNICODE));
ls(in_array('Scholar One', array_column(pilotPayload($db, $sp)['lessons'][0]['reviews'], 'reviewer'), true), 'a reviewer sees their own name');
$all = pilotLessonPayload($db, lessonList($db)[0], null)['reviews'];
ls(in_array('Tester One', array_column($all, 'reviewer'), true) && in_array('Scholar One', array_column($all, 'reviewer'), true), 'the owner sees every name');
lsThrows(static fn () => pilotKeyCreate($db, 'Scholar One', 'language'), 'مستعمل');

// A lesson that changed after the reviewer read it refuses the old hash; the new version starts clean.
$changed = lessonImportFolder($db, lsFolder(lsLesson('S-01', ' changed')), 'test', 'edit');
ls($changed['status'] === 'updated' || $changed['version'] === 2, 'the edit is version 2: ' . json_encode($changed));
try { pilotRecordReview($db, $lp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'approved']); throw new RuntimeException('FAILED: stale accepted'); }
catch (LogicException $e) { ls($e->getMessage() === 'stale', 'a decision on the old text is refused'); }
$again = pilotPayload($db, $sp)['lessons'][0];
ls($again['version'] === 2 && $again['needsMe'] === true && $again['reviews'] === [] && $again['state']['human_scholarly_review'] === 'not_started', 'the new text needs review again');

// Adding lessons: a separate password, set by the owner and stored as a hash; five wrong tries lock the key.
$adder = pilotKeyCreate($db, 'Adder', 'language');
$ap = pilotAuthenticate($db, $adder['key']);
try { pilotCheckAddPassword($db, $ap, 'whatever'); throw new RuntimeException('FAILED: no password set'); }
catch (DomainException $e) { ls($e->getMessage() === 'not_configured', 'the button is off until a password is set'); }
lsThrows(static fn () => pilotSetAddPassword($db, '123'), 'قصيرة');
pilotSetAddPassword($db, 'secret-pass-1');
ls(!str_contains(json_encode($db->query('SELECT * FROM pilot_settings')->fetchAll()), 'secret-pass-1'), 'the password is only a hash');
ls(pilotCheckAddPassword($db, $ap, 'secret-pass-1') === true, 'the right password opens it');
for ($i = 0; $i < PILOT_ADD_MAX_FAILS; $i++) ls(pilotCheckAddPassword($db, $ap, 'wrong') === false, 'a wrong password is refused');
try { pilotCheckAddPassword($db, $ap, 'secret-pass-1'); throw new RuntimeException('FAILED: not locked'); }
catch (PilotLocked $e) { ls(true, 'locked'); }
ls(pilotCheckAddPassword($db, $sp, 'secret-pass-1') === true, 'another key is not locked');

$ar = lsMarkup('ar');
$en = lsMarkup('en');
$added = pilotAddLessons($db, $sp, [
    ['id' => 'lesson:synthetic-journey:S-09', 'ar' => $ar, 'en' => $en],
    ['id' => 'lesson:synthetic-journey:S-10', 'ar' => 'no title', 'en' => $en],
    ['id' => 'not an id', 'ar' => $ar, 'en' => $en],
]);
ls($added[0]['status'] === 'created' && $added[0]['version'] === 1, 'a valid lesson is added: ' . json_encode($added));
ls($added[1]['status'] === 'refused' && $added[1]['problems'] !== [], 'a lesson with no title/practice is refused with reasons');
ls($added[2]['status'] === 'refused', 'a bad id is refused');
ls(pilotAddLessons($db, $sp, [['id' => 'lesson:synthetic-journey:S-09', 'ar' => $ar, 'en' => $en]])[0]['status'] === 'unchanged', 'the same words change nothing');
$edited = pilotAddLessons($db, $sp, [['id' => 'lesson:synthetic-journey:S-09', 'ar' => lsMarkup('ar', ' more'), 'en' => $en]]);
ls($edited[0]['status'] === 'created' && $edited[0]['version'] === 2, 'changed words are a new version');
$ids = array_column(pilotPayload($db, $lp = $sp)['lessons'], 'id');
ls(in_array('lesson:synthetic-journey:S-09', $ids, true), 'a new lesson reaches every reviewer at once');
ls(lessonPublishedVersion($db, 'lesson:synthetic-journey:S-09') === null, 'an added lesson is never published');

// A revoked key stops working at once.
pilotKeyRevoke($db, $language['id']);
ls(pilotAuthenticate($db, $language['key']) === null, 'a revoked key is refused');
ls(pilotAuthenticate($db, $scholar['key']) !== null, 'other keys keep working');

echo "pilot review tests passed\n";
