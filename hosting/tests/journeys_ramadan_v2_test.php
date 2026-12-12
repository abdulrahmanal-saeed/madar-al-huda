<?php
declare(strict_types=1);

require __DIR__ . '/../admin/journeys-ramadan-v2.php';

// Synthetic fixture only: placeholder words, no religious text.
function rv2Check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function rv2Rejects(callable $call, string $expected): void
{
    try {
        $call();
    } catch (InvalidArgumentException|JsonException $error) {
        rv2Check(str_contains($error->getMessage(), $expected), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected failure containing: $expected");
}

function rv2Session(string $id, string $phase, int $day, ?string $condition, array $relationIds): array
{
    return ['id' => $id, 'phase' => $phase, 'dayIndex' => $day,
        'title' => ['ar' => 'عنوان تجريبي', 'en' => 'Placeholder title'],
        'body' => ['ar' => 'PLACEHOLDER-BODY-AR', 'en' => 'PLACEHOLDER-BODY-EN'],
        'activity' => ['ar' => 'نشاط تجريبي', 'en' => 'Placeholder activity'],
        'estimatedMinutes' => 10, 'status' => 'draft', 'visibility' => 'private', 'condition' => $condition,
        'sourceDocumentId' => 'test-doc', 'relationIds' => $relationIds, 'referenceLookups' => [],
        'privacy' => ['activitySubmission' => false, 'mandatoryWorshipTracking' => false, 'allowPrivateOfflineReflection' => true]];
}

function rv2Edge(string $source, string $type, string $target, int $position): array
{
    return ['key' => "$source|$type|$target", 'sourceType' => 'ramadan_session', 'sourceId' => $source,
        'targetType' => $type, 'targetId' => $target, 'relationType' => 'thematic', 'displayMode' => 'expandable',
        'position' => $position, 'publicationBlocked' => true];
}

function rv2Fixture(?callable $edit = null): array
{
    $head = ['schemaVersion' => 2, 'packageId' => RV2_PACKAGE_ID, 'publishAllowed' => false];
    $edges = [rv2Edge('RAM-BEF-60', 'quran_verse', '1:1', 1), rv2Edge('RAM-BEF-60', 'hisn', 'test-hisn', 2),
        rv2Edge('RAM-DAY-30', 'ramadan_session', 'RAM-BEF-60', 1), rv2Edge('RAM-AFT-01', 'quran_verse', '2:1-3', 1)];
    $pkg = [
        'sessions' => $head + ['sessions' => [
            rv2Session('RAM-BEF-60', 'before', 60, null, [$edges[0]['key'], $edges[1]['key']]),
            rv2Session('RAM-DAY-30', 'during', 30, 'ramadan_length_is_30', [$edges[2]['key']]),
            rv2Session('RAM-AFT-01', 'after', 1, 'confirmed_eid_al_fitr', [$edges[3]['key']]),
        ]],
        'relationships' => $head + ['relationships' => $edges, 'unresolvedLookups' => [[
            'lookupId' => 'RAM-HLOOK-01', 'sessionId' => 'RAM-DAY-30', 'bookId' => 'test-book',
            'referenceNumber' => '12', 'required' => false, 'publicationBlocked' => true]]],
        'content-catalog' => $head + ['targets' => [['type' => 'quran_verse', 'id' => '1:1', 'publication' => 'draft_only_unverified_public'],
            ['type' => 'hisn', 'id' => 'test-hisn'], ['type' => 'ramadan_session', 'id' => 'RAM-BEF-60'],
            ['type' => 'quran_verse', 'id' => '2:1-3']]],
        'editorial-decisions' => $head + ['removedRelationships' => [['key' => 'RAM-BEF-60|episode|TEST-01']]],
    ];
    if ($edit !== null) $pkg = $edit($pkg);
    return array_map(static fn (array $doc): string => json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $pkg);
}

$live = ['checkedOn' => '2026-01-01',
    'sessions' => ['RAM-BEF-60' => 'draft', 'RAM-DAY-30' => 'draft', 'RAM-AFT-01' => 'draft'],
    'targets' => ['quran_verse|1:1' => ['status' => 'published', 'review' => 'approved'],
        'hisn|test-hisn' => ['status' => 'published', 'review' => null],
        'ramadan_session|RAM-BEF-60' => ['status' => 'draft', 'review' => null],
        'quran_verse|2:1-3' => ['status' => 'published', 'review' => 'approved']],
    'lookups' => ['RAM-HLOOK-01' => ['status' => 'pending', 'reasons' => ['book_unpublished']]]];

// A clean package reads with no issues, and a byte-order mark is accepted.
$files = rv2Fixture();
$files['sessions'] = "\xEF\xBB\xBF" . $files['sessions'];
$package = rv2ReadPackage($files);
rv2Check($package['issues'] === [], 'Clean fixture: ' . implode('; ', $package['issues']));

// The definition parses and validates the way the app reads it.
$definition = rv2BuildDefinition($package);
$parsed = jrnParseDefinition($definition);
rv2Check(jrnValidateDefinition($parsed) === [], 'Definition must validate');
$sessions = jrnSessions($parsed);
rv2Check(array_keys($sessions) === ['RAM-BEF-60', 'RAM-DAY-30', 'RAM-AFT-01'], 'Sessions keep phase order');
rv2Check($sessions['RAM-BEF-60']['anchor'] === ['event' => 'ramadan-start', 'offsetDays' => -1], 'Day 60 before is the eve of Ramadan');
rv2Check($sessions['RAM-DAY-30']['anchor'] === ['event' => 'ramadan-start', 'offsetDays' => 29, 'condition' => 'month-has-30-days'], 'Day 30 is conditional');
rv2Check($sessions['RAM-AFT-01']['anchor'] === ['event' => 'eid-al-fitr', 'offsetDays' => 0], 'After day 1 is Eid');
$blocks = $sessions['RAM-BEF-60']['blocks'];
rv2Check($blocks[0] === ['id' => 'body', 'type' => 'overview'], 'Session body is the first block');
rv2Check($blocks[2]['ref'] === ['kind' => 'quran-range', 'id' => '1:1-1'], 'A single verse becomes a one-verse range');
rv2Check(($blocks[2]['required'] ?? true) === false, 'Links are optional');
rv2Check($sessions['RAM-AFT-01']['blocks'][2]['ref']['id'] === '2:1-3', 'A range stays as it is');
rv2Check($sessions['RAM-DAY-30']['blocks'][2]['ref'] === ['kind' => 'journey-session', 'id' => 'RAM-BEF-60'], 'Session links stay inside the journey');
foreach ($sessions as $session) {
    foreach ($session['blocks'] as $block) {
        rv2Check(($block['ref']['kind'] ?? '') !== 'hadith', 'A lookup never becomes a block');
    }
}

// The staging body carries the package's words unchanged.
$body = rv2SessionDraftBody($package['sessions']['RAM-BEF-60']);
rv2Check($body['documents'][0]['plainText'] === 'PLACEHOLDER-BODY-AR', 'Body text is carried, not rewritten');

// Without live checks nothing is claimed.
$offline = rv2Readiness($package, null);
rv2Check($offline['structurallyValid'] && !$offline['readyToStage'] && $offline['sessions']['matched'] === null, 'Offline report claims no match');
rv2Check($offline['references']['byType']['quran_verse']['live'] === ['not_checked' => 2], 'Offline targets read not_checked');

// With live checks: matched, blockers sorted, and never ready to publish.
$report = rv2Readiness($package, $live);
rv2Check($report['sessions']['matched'] === 3 && $report['readyToStage'], 'Live report stages');
rv2Check($report['readyToPublish'] === false && $report['imported'] === false && $report['published'] === false, 'Never publishes');
rv2Check($report['blockers']['internalSessionLinks'] === ['ramadan_session|RAM-BEF-60'], 'Draft sessions are internal links');
rv2Check($report['blockers']['noScientificReview'] === ['hisn|test-hisn'], 'Missing review is listed');
rv2Check($report['lookups']['pending'] === 1 && $report['lookups']['convertedToBlocks'] === 0, 'Lookups stay pending');
rv2Check($report['references']['notShownByApp'] === [], 'The app shows every kind Ramadan V2 uses');
$codes = array_column($report['gaps'], 'code');
rv2Check(!in_array('kinds_not_shown_by_app', $codes, true), 'No gap for kinds the app shows');
rv2Check(in_array('single_verse_as_range', $codes, true), 'Gaps are reported');
rv2Check(!in_array('eid_not_held_until_confirmed', $codes, true) && $report['decisions']['eidFollowsRamadan'] === true,
    'Eid follows Ramadan: after-Eid days need no confirmation');
rv2Check($report['packageFlagsOutOfDate'] === ['targets' => ['quran_verse|1:1'], 'links' => 1],
    'A record the package calls a draft but the site publishes is listed');
$encoded = json_encode($report, JSON_UNESCAPED_UNICODE);
rv2Check(!str_contains($encoded, 'PLACEHOLDER-BODY') && !str_contains($encoded, 'عنوان تجريبي'), 'The report holds no session text');

// A target or session the site lacks blocks staging.
$gone = $live;
unset($gone['targets']['quran_verse|1:1'], $gone['sessions']['RAM-AFT-01']);
$blocked = rv2Readiness($package, $gone);
rv2Check(!$blocked['readyToStage'] && $blocked['blockers']['missing'] === ['quran_verse|1:1']
    && $blocked['sessions']['missing'] === ['RAM-AFT-01'], 'Missing records block staging');

// The envelope must say staging only.
rv2Rejects(fn () => rv2ReadPackage(rv2Fixture(static function (array $p): array {
    $p['sessions']['publishAllowed'] = true;
    return $p;
})), 'publishAllowed false');
rv2Rejects(fn () => rv2ReadPackage(rv2Fixture(static function (array $p): array {
    $p['relationships']['packageId'] = 'other';
    return $p;
})), 'expected schema 2');
rv2Rejects(fn () => rv2ReadPackage(['sessions' => '{}']), 'needs exactly');
rv2Rejects(fn () => rv2ReadPackage(array_merge(rv2Fixture(), ['sessions' => '{bad'])), 'Syntax error');

// Content problems are all listed, never silently fixed.
$issues = static fn (callable $edit): array => rv2ReadPackage(rv2Fixture($edit))['issues'];
$has = static fn (array $list, string $text): bool => array_filter($list, static fn (string $i): bool => str_contains($i, $text)) !== [];
rv2Check($has($issues(static function (array $p): array {
    $p['editorial-decisions']['removedRelationships'][] = ['key' => 'RAM-BEF-60|hisn|test-hisn'];
    return $p;
}), 'was removed by an editorial decision'), 'A removed link still present is reported');
rv2Check($has($issues(static function (array $p): array {
    $p['sessions']['sessions'][0]['relationIds'] = [];
    return $p;
}), 'not listed by its session'), 'An unlisted link is reported');
rv2Check($has($issues(static function (array $p): array {
    $p['sessions']['sessions'][1]['condition'] = 'made_up';
    return $p;
}), 'unknown condition'), 'An unknown condition is reported');
rv2Check($has($issues(static function (array $p): array {
    $p['sessions']['sessions'][0]['privacy']['activitySubmission'] = true;
    return $p;
}), 'privacy must forbid'), 'Activity submission is refused');
rv2Check($has($issues(static function (array $p): array {
    $p['sessions']['sessions'][2]['status'] = 'published';
    return $p;
}), 'private draft'), 'A published session is refused');
rv2Check($has($issues(static function (array $p): array {
    $p['sessions']['sessions'][0]['dayIndex'] = 59;
    return $p;
}), 'phase and day'), 'A day that disagrees with the id is reported');
rv2Check($has($issues(static function (array $p): array {
    $p['relationships']['unresolvedLookups'][0]['required'] = true;
    return $p;
}), 'must be optional'), 'A required lookup is refused');
$broken = rv2ReadPackage(rv2Fixture(static function (array $p): array {
    $p['sessions']['sessions'][0]['status'] = 'published';
    return $p;
}));
rv2Check(!rv2Readiness($broken, $live)['readyToStage'], 'Package issues block staging');

$example = rv2Session('RAM-BEF-51', 'before', 51, null, []);
$example['activityDetails'] = ['id' => 'card-1', 'kind' => 'reuse_existing_card',
    'privacy' => ['submission' => false, 'mandatoryStorage' => false, 'collectSensitiveData' => false, 'score' => false],
    'fields' => [['ar' => 'أ', 'en' => 'A'], ['ar' => 'ب', 'en' => 'B']]];
$draft = rv2SessionDraftBody($example);
rv2Check($draft['documents'][2]['plainText'] === "نشاط تجريبي\n\nأ\n\nب" && $draft['source']['activityId'] === 'card-1', 'all card fields and provenance');
$example['activityDetails'] = ['kind' => 'optional_worksheet', 'content' => ['ar' => 'ورقة', 'en' => 'Sheet'],
    'checks' => [['ar' => 'س', 'en' => 'Q', 'answerAr' => 'ج', 'answerEn' => 'Answer']]] + $example['activityDetails'];
rv2Check(rv2ActivityText($example)['en'] === "Placeholder activity\n\nSheet\n\nQ\n\nAnswer", 'worksheet with answer');
unset($example['activityDetails']['checks'][0]['answerAr']);
rv2Rejects(fn () => rv2SessionDraftBody($example), 'both languages');
$example['activityDetails']['privacy']['submission'] = true;
rv2Rejects(fn () => rv2SessionDraftBody($example), 'disable submission');
echo "Ramadan V2 dry-run tests passed\n";
