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

// Keys: every key is a tester; stored as a hash, found by the plain key, revoked at once.
$full = pilotKeyCreate($db, 'Tester One');
$limited = pilotKeyCreate($db, 'Tester Two', 1);
ls($full['label'] === PILOT_LABEL && $full['lessonLimit'] === null && $limited['lessonLimit'] === 1, 'keys are testers with an optional lesson limit');
ls(!str_contains(json_encode($db->query('SELECT * FROM pilot_keys')->fetchAll()), $full['key']), 'the plain key is never stored');
lsThrows(static fn () => pilotKeyCreate($db, 'Bad Limit', 0), 'عدد الدروس');
lsThrows(static fn () => pilotKeyCreate($db, ' ', null), 'اكتب اسم');
ls(pilotAuthenticate($db, 'mpk_' . str_repeat('0', 40)) === null, 'unknown key refused');
ls(pilotAuthenticate($db, 'nonsense') === null, 'malformed key refused');
$fp = pilotAuthenticate($db, $full['key']);
$lmt = pilotAuthenticate($db, $limited['key']);
ls($fp['role'] === 'tester' && $fp['name'] === 'Tester One' && $fp['lessonLimit'] === null, 'keys resolve to their person');
ls($lmt['role'] === 'tester' && $lmt['lessonLimit'] === 1, 'limited key keeps its limit');

// Legacy keys made under the old role names behave as testers too.
$db->prepare('INSERT INTO pilot_keys(name, role, key_hash, created_at) VALUES (?,?,?,?)')
    ->execute(['Old Scholar', 'scholar', hash('sha256', 'mpk_' . str_repeat('a', 40)), time()]);
$legacy = pilotAuthenticate($db, 'mpk_' . str_repeat('a', 40));
ls($legacy !== null && $legacy['role'] === 'tester' && $legacy['lessonLimit'] === null, 'legacy roles become tester');

// A full key sees every lesson; a limited key sees only the first N and cannot review outside its slice.
$payload = pilotPayload($db, $fp);
ls(count($payload['lessons']) === 2 && $payload['stage'] === PILOT_STAGE && $payload['person']['label'] === PILOT_LABEL, 'the full feed lists both lessons');
ls(count(pilotPayload($db, $lmt)['lessons']) === 1 && pilotPayload($db, $lmt)['lessons'][0]['id'] === $id, 'the limited feed lists the first lesson only');
$first = $payload['lessons'][0];
$second = $payload['lessons'][1];
ls($first['ar'] !== '' && $first['en'] !== '' && $first['needsMe'] === false && $first['mine'] === null, 'a lesson carries both texts and no approval state');
ls(lessonPublishedVersion($db, $id) === null, 'nothing is published');
lsThrows(static fn () => pilotRecordReview($db, $lmt, ['lessonId' => $second['id'], 'version' => 1, 'hash' => $second['hash'], 'decision' => 'note', 'notes' => 'outside my slice']), 'not assigned');

// Testers leave notes only; a note is stored under the person's name and changes no stage.
lsThrows(static fn () => pilotRecordReview($db, $fp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'approved']), 'only leave notes');
lsThrows(static fn () => pilotRecordReview($db, $fp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'changes_requested', 'notes' => 'x']), 'only leave notes');
lsThrows(static fn () => pilotRecordReview($db, $fp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'note', 'notes' => '  ']), 'needs its words');
$noted = pilotRecordReview($db, $fp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'note', 'notes' => 'a typo in paragraph 2']);
ls($noted['state'][PILOT_STAGE] === 'not_started' && count($noted['reviews']) === 1 && $noted['reviews'][0]['notes'] === 'a typo in paragraph 2', 'a note is kept and changes no stage');
$stored = lessonReviews($db, $id, 1);
ls(count($stored) === 1 && $stored[0]['reviewer'] === 'Tester One' && $stored[0]['reviewerKind'] === 'human' && $stored[0]['stage'] === PILOT_STAGE && $stored[0]['decision'] === 'note', 'stored under the right name and stage');
lsThrows(static fn () => pilotRecordReview($db, $fp, ['lessonId' => 'lesson:synthetic-journey:NOPE', 'version' => 1, 'hash' => 'x', 'decision' => 'note', 'notes' => 'x']), 'No such lesson');
lsThrows(static fn () => pilotRecordReview($db, $fp, ['lessonId' => $id, 'version' => '1', 'hash' => $first['hash'], 'decision' => 'note', 'notes' => 'x']), 'Malformed');

// Names: a tester sees only their own; the dashboard (no person) sees all.
$seen = pilotPayload($db, $lmt)['lessons'][0]['reviews'];
ls(array_unique(array_column($seen, 'reviewer')) === [PILOT_OTHER_REVIEWER], 'another tester is not named: ' . json_encode($seen, JSON_UNESCAPED_UNICODE));
ls(in_array('Tester One', array_column(pilotPayload($db, $fp)['lessons'][0]['reviews'], 'reviewer'), true), 'a tester sees their own name');
$all = pilotLessonPayload($db, lessonList($db)[0], null)['reviews'];
ls(in_array('Tester One', array_column($all, 'reviewer'), true), 'the owner sees every name');
lsThrows(static fn () => pilotKeyCreate($db, 'Tester One'), 'مستعمل');

// A lesson that changed after the tester read it refuses the old hash; the new version starts clean.
$changed = lessonImportFolder($db, lsFolder(lsLesson('S-01', ' changed')), 'test', 'edit');
ls($changed['status'] === 'updated' || $changed['version'] === 2, 'the edit is version 2: ' . json_encode($changed));
try { pilotRecordReview($db, $fp, ['lessonId' => $id, 'version' => 1, 'hash' => $first['hash'], 'decision' => 'note', 'notes' => 'stale note']); throw new RuntimeException('FAILED: stale accepted'); }
catch (LogicException $e) { ls($e->getMessage() === 'stale', 'a note on the old text is refused'); }
$again = pilotPayload($db, $fp)['lessons'][0];
ls($again['version'] === 2 && $again['reviews'] === [] && $again['state'][PILOT_STAGE] === 'not_started', 'the new text starts with no notes');

// Adding lessons: a separate password, set by the owner and stored as a hash; five wrong tries lock the key.
$adder = pilotKeyCreate($db, 'Adder');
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
ls(pilotCheckAddPassword($db, $fp, 'secret-pass-1') === true, 'another key is not locked');

$ar = lsMarkup('ar');
$en = lsMarkup('en');
$added = pilotAddLessons($db, $fp, [
    ['id' => 'lesson:synthetic-journey:S-09', 'ar' => $ar, 'en' => $en],
    ['id' => 'lesson:synthetic-journey:S-10', 'ar' => 'no title', 'en' => $en],
    ['id' => 'not an id', 'ar' => $ar, 'en' => $en],
]);
ls($added[0]['status'] === 'created' && $added[0]['version'] === 1, 'a valid lesson is added: ' . json_encode($added));
ls($added[1]['status'] === 'refused' && $added[1]['problems'] !== [], 'a lesson with no title/practice is refused with reasons');
ls($added[2]['status'] === 'refused', 'a bad id is refused');
ls(pilotAddLessons($db, $fp, [['id' => 'lesson:synthetic-journey:S-09', 'ar' => $ar, 'en' => $en]])[0]['status'] === 'unchanged', 'the same words change nothing');
$edited = pilotAddLessons($db, $fp, [['id' => 'lesson:synthetic-journey:S-09', 'ar' => lsMarkup('ar', ' more'), 'en' => $en]]);
ls($edited[0]['status'] === 'created' && $edited[0]['version'] === 2, 'changed words are a new version');
$ids = array_column(pilotPayload($db, $fp)['lessons'], 'id');
ls(in_array('lesson:synthetic-journey:S-09', $ids, true), 'a new lesson reaches every reviewer at once');
ls(count(pilotPayload($db, $lmt)['lessons']) === 1, 'a limited key stays inside its count when lessons are added');
ls(lessonPublishedVersion($db, 'lesson:synthetic-journey:S-09') === null, 'an added lesson is never published');

// A revoked key stops working at once.
pilotKeyRevoke($db, $limited['id']);
ls(pilotAuthenticate($db, $limited['key']) === null, 'a revoked key is refused');
ls(pilotAuthenticate($db, $full['key']) !== null, 'other keys keep working');

// An older database gains the lesson_limit column without losing keys.
$old = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$old->exec('CREATE TABLE pilot_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, role TEXT NOT NULL, key_hash TEXT NOT NULL UNIQUE, created_at INTEGER NOT NULL, revoked_at INTEGER, last_seen INTEGER)');
pilotMigrate($old);
$cols = $old->query('PRAGMA table_info(pilot_keys)')->fetchAll(PDO::FETCH_COLUMN, 1);
ls(in_array('lesson_limit', $cols, true), 'old table gains lesson_limit');

// The feed keeps the order lessons were added in, not alphabetical session ids.
$ordDb = lsDb();
foreach (['Z-01', 'A-01'] as $session) {
    $ok = lessonImportFolder($ordDb, lsFolder(lsLesson($session)), 'test', 'import');
    ls($ok['status'] === 'created', 'import order fixture ' . $session);
}
$ordKey = pilotKeyCreate($ordDb, 'Order Tester', 1);
$ordPerson = pilotAuthenticate($ordDb, $ordKey['key']);
$ordIds = array_column(pilotPayload($ordDb, $ordPerson)['lessons'], 'id');
ls($ordIds === ['lesson:synthetic-journey:Z-01'], 'limited key gets the first added lesson: ' . json_encode($ordIds));
$ordFull = pilotKeyCreate($ordDb, 'Order Full');
$ordAll = array_column(pilotPayload($ordDb, pilotAuthenticate($ordDb, $ordFull['key']))['lessons'], 'id');
ls($ordAll === ['lesson:synthetic-journey:Z-01', 'lesson:synthetic-journey:A-01'], 'full feed keeps insertion order: ' . json_encode($ordAll));

echo "pilot review tests passed\n";
