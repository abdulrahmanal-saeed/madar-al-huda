<?php
declare(strict_types=1);
require __DIR__ . '/journeys_editor_test.php';
require_once __DIR__ . '/../admin/journeys-conformance.php';

/*
 * REQ-040/041: the conformance report compares a journey with the reference list and never accepts a count of
 * sessions as proof; the identity report keeps the three kinds of "lesson" apart. Synthetic placeholders only.
 */

function jq(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }

function jqLesson(string $language, int $paragraphs): string
{
    $arabic = ['نص', 'تجريبي', 'لاختبار', 'الطول', 'والمطابقة', 'فقط'];
    $words = $language === 'ar' ? implode(' ', $arabic) : 'placeholder words for length and conformance only';
    $practice = JRN_LESSON_PRACTICE[$language === 'ar' ? 0 : 1];
    $summary = JRN_LESSON_SUMMARY[$language === 'ar' ? 0 : 1];
    $body = [];
    for ($i = 0; $i < $paragraphs; $i++) $body[] = "$words $words $words.";
    return implode("\n", array_merge(["@title " . ($language === 'ar' ? 'عنوان' : 'Title'), '', ...array_map(static fn (string $p): string => $p . "\n", $body),
        "## $practice", '', '- ' . $words, '', "## $summary", '', $words]));
}

function jqPackage(array $sessions): string
{
    $defs = [];
    $rows = [];
    foreach ($sessions as $id => [$titleAr, $titleEn, $docs]) {
        $defs[] = ['id' => $id, 'title' => ['ar' => $titleAr, 'en' => $titleEn], 'anchor' => ['event' => 'ramadan-start', 'offsetDays' => count($defs) - 60, 'unlock' => 'day-start'],
            'blocks' => [['id' => 'body', 'type' => 'overview']]];
        $rows[] = ['id' => $id, 'title' => ['ar' => $titleAr, 'en' => $titleEn], 'documents' => $docs];
    }
    return catalogJson(['schemaVersion' => 1, 'kind' => 'madar-journey-package', 'packageId' => 'conf-pkg', 'journeyId' => 'conf-ram', 'publishAllowed' => false,
        'definition' => ['id' => 'conf-ram', 'version' => 1, 'title' => ['ar' => 'رمضان تجريبي', 'en' => 'Ramadan synthetic'], 'category' => 'season', 'publication' => 'draft',
            'plans' => [['id' => 'cal', 'strategy' => 'calendar-anchored']], 'phases' => [['id' => 'before', 'sessions' => $defs]]], 'sessions' => $rows]);
}

$overview = static fn (string $ar = 'ملخص قصير', string $en = 'Short summary'): array => [['kind' => 'overview', 'language' => 'ar', 'plainText' => $ar], ['kind' => 'overview', 'language' => 'en', 'plainText' => $en]];
$full = [...$overview(), ['kind' => 'lesson', 'language' => 'ar', 'plainText' => jqLesson('ar', 25)], ['kind' => 'lesson', 'language' => 'en', 'plainText' => jqLesson('en', 12)]];
$short = [...$overview(), ['kind' => 'lesson', 'language' => 'ar', 'plainText' => jqLesson('ar', 1)], ['kind' => 'lesson', 'language' => 'en', 'plainText' => jqLesson('en', 1)]];
$swapped = [...$overview(), ['kind' => 'lesson', 'language' => 'ar', 'plainText' => jqLesson('en', 12)], ['kind' => 'lesson', 'language' => 'en', 'plainText' => jqLesson('ar', 25)]];
jq(mb_strlen(jqLesson('ar', 25)) >= JRN_CONFORM_MIN_LESSON_CHARS && mb_strlen(jqLesson('en', 12)) >= JRN_CONFORM_MIN_LESSON_CHARS, 'fixture lessons are long enough');

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
jiImport($db, jqPackage([
    'RAM-BEF-01' => ['أولى', 'First', $full], 'RAM-BEF-02' => ['ثانية', 'Second', $overview()], 'RAM-BEF-03' => ['ثالثة', 'Third', $short],
    'RAM-BEF-04' => ['رابعة', 'Fourth', $swapped], 'RAM-BEF-09' => ['زائدة', 'Extra', $full]]));
foreach (jrnSessionHeads($db, 'conf-ram') as $sid => $head) jrnRecordDecision($db, 'conf-ram', 'session', $sid, $head['revision'], $head['hash'], 'approved', '', 'owner');

$csv = "\xEF\xBB\xBFمعرّف الجلسة,العنوان,English title,العربية,الإنجليزية,بدون اتصال بعد التحميل,الملاحظات\r\n"
    . "RAM-BEF-01,أولى,First,,,,\r\nRAM-BEF-02,ثانية,Second,,,,\r\nRAM-BEF-03,ثالثة,Third,,,,\r\nRAM-BEF-04,رابعة,Fourth,,,,\r\nRAM-BEF-05,خامسة,Fifth,,,,\r\nRAM-BEF-02,ثانية,Second,,,,\r\nbad id,x,y\r\n";
$reference = jrnConformanceReadReference($csv);
jq(count($reference['rows']) === 5 && $reference['duplicates'] === ['RAM-BEF-02'] && count($reference['invalid']) === 1, 'the reference is read with its duplicates and invalid rows reported');

$draft = jrnConformanceReport($db, 'conf-ram', $reference, 'draft');
jq($draft['referenceCount'] === 5 && $draft['definitionCount'] === 5 && $draft['countsMatch'] === true && $draft['conforms'] === false, 'five against five is not conformance');
jq($draft['missingFromJourney'] === ['RAM-BEF-05'] && $draft['extraInJourney'] === ['RAM-BEF-09'] && $draft['referenceDuplicates'] === ['RAM-BEF-02'], 'the missing, extra and duplicate ids are named');
$by = array_column($draft['sessions'], null, 'id');
jq($by['RAM-BEF-01']['overall'] === 'complete' && $by['RAM-BEF-01']['titleMatches'] === true, 'a whole lesson in both languages is complete');
jq($by['RAM-BEF-02']['overall'] === 'overview_only' && $by['RAM-BEF-02']['languages']['ar']['state'] === 'overview_only', 'a summary without a lesson is not counted as a lesson');
jq($by['RAM-BEF-03']['overall'] === 'partial' && $by['RAM-BEF-03']['languages']['en']['state'] === 'short', 'an excerpt is short, not complete');
jq($by['RAM-BEF-04']['languages']['ar']['state'] === 'wrong_language' && $by['RAM-BEF-04']['languages']['en']['state'] === 'wrong_language', 'swapped languages are caught');
jq($by['RAM-BEF-04']['overall'] === 'wrong_language' && $by['RAM-BEF-05']['overall'] === 'missing' && $by['RAM-BEF-05']['inDefinition'] === false, 'a session the journey lacks is missing');
jq($draft['overall'] === ['complete' => 1, 'partial' => 1, 'overview_only' => 1, 'wrong_language' => 1, 'missing' => 1], 'counts by state: ' . json_encode($draft['overall']));
jq(!str_contains(json_encode($draft, JSON_UNESCAPED_UNICODE), 'placeholder words'), 'the report holds no lesson text');

// What readers get is judged from the release, not from the draft.
$released = jrnConformanceReport($db, 'conf-ram', $reference, 'released');
jq($released['sessionsWithBody'] === 0 && $released['overall']['complete'] === 0 && $released['conforms'] === false, 'nothing is released, so readers get nothing');
jrnRelease($db, 'conf-ram', jrnDefinition($db, 'conf-ram')['revision'], true, 'owner');
$released = jrnConformanceReport($db, 'conf-ram', $reference, 'released');
jq($released['sessionsWithBody'] === 5 && $released['overall']['complete'] === 1, 'after the release the same facts hold for readers');
// An all-complete journey with the exact reference conforms; any title difference breaks it.
$exact = jrnConformanceReadReference("h\r\nRAM-BEF-01,أولى,First\r\n");
$db2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
jiImport($db2, jqPackage(['RAM-BEF-01' => ['أولى', 'First', $full]]));
jq(jrnConformanceReport($db2, 'conf-ram', $exact, 'draft')['conforms'] === true, 'one complete session against the matching reference conforms');
$bad = jrnConformanceReadReference("h\r\nRAM-BEF-01,أولى,Firsts\r\n");
$r = jrnConformanceReport($db2, 'conf-ram', $bad, 'draft');
jq($r['conforms'] === false && $r['titleMismatches'] === ['RAM-BEF-01'], 'a different English title is reported');

// Identity: three kinds, never merged, and a collision is found.
$identity = jrnIdentityReport($db);
jq($identity['unified'] === false && $identity['journeyLessons']['catalogType'] === 'journey_lesson' && $identity['generalLessons']['count'] === 0 && $identity['collisions'] === [], 'three separate id spaces, no collision');
lessonMigrate($db);
catalogTables($db);
$db->prepare('INSERT INTO catalog_metadata(content_type, original_id, canonical_id, section_id, parent_id, body, revision, updated_at, updated_by) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute(['lesson', 'conf-ram:RAM-BEF-01', 'lesson:conf-ram:RAM-BEF-01', 'lessons', null, '{}', 1, time(), 'test']);
$body = jeLessonBody('conf-ram', 'RAM-BEF-01');
lessonSaveVersion($db, $body, 'first', 'test');
$identity = jrnIdentityReport($db);
jq($identity['generalLessons']['count'] === 1 && count($identity['collisions']) === 1 && $identity['collisions'][0]['id'] === 'lesson:conf-ram:RAM-BEF-01', 'a general lesson that borrows a journey lesson id is reported as a collision');
echo "journeys conformance: all checks passed\n";
