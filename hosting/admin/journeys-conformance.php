<?php
declare(strict_types=1);

require_once __DIR__ . '/journeys-model.php';
require_once __DIR__ . '/journeys-imports.php';
require_once __DIR__ . '/lessons-model.php';

/*
 * Conformance and identity reports for journeys (M4-03 / REQ-040, REQ-041). Both only read.
 *
 * The conformance report compares one journey with a reference list of sessions (the owner's list of the 97 Ramadan
 * sessions: id, Arabic title, English title) and says, per session and per language, whether the reader gets the
 * whole lesson or only an overview. A count of sessions is never taken as proof: a journey with 97 sessions where
 * every text is an excerpt reports 97 sessions and 0 complete lessons.
 *
 * The reports hold ids, counts, hashes and lengths only; no lesson text is copied into them.
 */

const JRN_CONFORM_MIN_LESSON_CHARS = 400;

/**
 * Parse the reference list. The file has a header row; the columns are session id, Arabic title, English title and
 * then free columns (content, notes) that are ignored here.
 *
 * @return array{rows: list<array{id: string, titleAr: string, titleEn: string}>, duplicates: list<string>, invalid: list<string>}
 */
function jrnConformanceReadReference(string $csv): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
    $lines = preg_split('/\R/u', trim($csv)) ?: [];
    $rows = [];
    $seen = [];
    $duplicates = [];
    $invalid = [];
    foreach (array_slice($lines, 1) as $i => $line) {
        if (trim($line) === '') continue;
        $cells = str_getcsv($line, ',', '"', '');
        $id = trim((string) ($cells[0] ?? ''));
        if (preg_match('/^RAM-(?:BEF|DAY|AFT)-\d{2}$/D', $id) !== 1 && !jrnIsId($id)) {
            $invalid[] = 'line ' . ($i + 2) . ': id';
            continue;
        }
        if (isset($seen[$id])) {
            $duplicates[] = $id;
            continue;
        }
        $seen[$id] = true;
        $rows[] = ['id' => $id, 'titleAr' => trim((string) ($cells[1] ?? '')), 'titleEn' => trim((string) ($cells[2] ?? ''))];
    }
    return ['rows' => $rows, 'duplicates' => $duplicates, 'invalid' => $invalid];
}

/** Share of letters in the script of the language: Arabic letters for "ar", Latin letters for "en". */
function jrnConformanceScriptShare(string $text, string $language): float
{
    $pattern = $language === 'ar' ? '/\p{Arabic}/u' : '/[A-Za-z]/';
    $other = $language === 'ar' ? '/[A-Za-z]/' : '/\p{Arabic}/u';
    $a = (int) preg_match_all($pattern, $text);
    $b = (int) preg_match_all($other, $text);
    return $a + $b === 0 ? 0.0 : $a / ($a + $b);
}

/**
 * What a reader of one session gets, per language, from the released snapshot (or the draft when [$source] is
 * "draft"): which document kinds exist, the length of the lesson text and its script.
 *
 * @return array{ar: array, en: array}
 */
function jrnConformanceSessionFacts(array $body): array
{
    $out = ['ar' => ['kinds' => [], 'lessonChars' => 0, 'overviewChars' => 0, 'script' => null], 'en' => ['kinds' => [], 'lessonChars' => 0, 'overviewChars' => 0, 'script' => null]];
    foreach ($body['documents'] ?? [] as $doc) {
        if (!is_array($doc) || !isset($out[$doc['language'] ?? ''], $doc['kind'], $doc['plainText'])) continue;
        $language = $doc['language'];
        $out[$language]['kinds'][] = $doc['kind'];
        $length = mb_strlen((string) $doc['plainText']);
        if ($doc['kind'] === 'lesson') {
            $out[$language]['lessonChars'] += $length;
            $out[$language]['script'] = jrnConformanceScriptShare((string) $doc['plainText'], $language);
        } elseif ($doc['kind'] === 'overview') {
            $out[$language]['overviewChars'] += $length;
            $out[$language]['script'] ??= jrnConformanceScriptShare((string) $doc['plainText'], $language);
        }
    }
    return $out;
}

/**
 * Compare a journey with the reference. "source" is "released" (what readers get) or "draft" (what the owner has
 * saved). Per session: missing, extra, title mismatch, and per language one of
 * complete (a lesson document of real length in the right script), short (a lesson that is only an excerpt),
 * overview_only (the old format: the reader has a summary but no lesson), wrong_language, or missing.
 */
function jrnConformanceReport(PDO $db, string $journeyId, array $reference, string $source = 'released'): array
{
    jrnMigrate($db);
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    $sessions = jrnSessions($entry['definition']);
    $bodies = [];
    if ($source === 'released') {
        $release = jrnCurrentRelease($db, $journeyId);
        foreach ($release['sessions'] ?? [] as $id => $snap) {
            $query = $db->prepare('SELECT body FROM journey_session_revisions WHERE journey_id = ? AND session_id = ? AND revision = ?');
            $query->execute([$journeyId, $id, $snap['revision']]);
            $body = $query->fetchColumn();
            if (is_string($body)) $bodies[$id] = qtjReadJson($body);
        }
    } else {
        foreach (jrnSessionHeads($db, $journeyId, true) as $id => $head) $bodies[$id] = qtjReadJson($head['body']);
    }
    $refById = [];
    foreach ($reference['rows'] as $row) $refById[$row['id']] = $row;
    $rows = [];
    $counts = ['complete' => 0, 'partial' => 0, 'overview_only' => 0, 'wrong_language' => 0, 'missing' => 0];
    foreach ($refById as $id => $ref) {
        $session = $sessions[$id] ?? null;
        $facts = isset($bodies[$id]) ? jrnConformanceSessionFacts($bodies[$id]) : null;
        $titleOk = $session !== null && isset($session['title']) && trim($session['title']['ar']) === $ref['titleAr'] && trim($session['title']['en']) === $ref['titleEn'];
        $languages = [];
        foreach (['ar', 'en'] as $language) {
            $f = $facts[$language] ?? null;
            $state = 'missing';
            if ($f !== null) {
                if ($f['lessonChars'] === 0) $state = $f['overviewChars'] > 0 ? 'overview_only' : 'missing';
                elseif (($f['script'] ?? 0.0) < 0.6) $state = 'wrong_language';
                elseif ($f['lessonChars'] < JRN_CONFORM_MIN_LESSON_CHARS) $state = 'short';
                else $state = 'complete';
            }
            $languages[$language] = ['state' => $state, 'kinds' => $f['kinds'] ?? [], 'lessonChars' => $f['lessonChars'] ?? 0, 'overviewChars' => $f['overviewChars'] ?? 0];
        }
        $states = [$languages['ar']['state'], $languages['en']['state']];
        $overall = !isset($bodies[$id]) ? 'missing' : (in_array('wrong_language', $states, true) ? 'wrong_language' : ($languages['ar']['state'] === 'complete' && $languages['en']['state'] === 'complete' ? 'complete'
            : (in_array('complete', [$languages['ar']['state'], $languages['en']['state']], true) || in_array('short', [$languages['ar']['state'], $languages['en']['state']], true) ? 'partial' : 'overview_only')));
        $counts[$overall]++;
        $rows[] = ['id' => $id, 'inDefinition' => $session !== null, 'hasBody' => isset($bodies[$id]), 'titleMatches' => $titleOk, 'overall' => $overall, 'languages' => $languages,
            'bodyHash' => isset($bodies[$id]) ? hash('sha256', catalogJson($bodies[$id])) : null];
    }
    $extra = array_values(array_diff(array_keys($sessions), array_keys($refById)));
    $missingFromJourney = array_values(array_diff(array_keys($refById), array_keys($sessions)));
    $titleMismatch = array_values(array_map(static fn (array $r): string => $r['id'], array_filter($rows, static fn (array $r): bool => $r['inDefinition'] && !$r['titleMatches'])));
    $conforms = $missingFromJourney === [] && $extra === [] && $titleMismatch === [] && $reference['duplicates'] === [] && $reference['invalid'] === []
        && $counts['complete'] === count($refById) && $refById !== [];
    return ['journeyId' => $journeyId, 'source' => $source, 'referenceCount' => count($refById), 'definitionCount' => count($sessions),
        'countsMatch' => count($refById) === count($sessions), 'referenceDuplicates' => $reference['duplicates'], 'referenceInvalid' => $reference['invalid'],
        'missingFromJourney' => $missingFromJourney, 'extraInJourney' => $extra, 'titleMismatches' => $titleMismatch,
        'sessionsWithBody' => count($bodies), 'overall' => $counts, 'conforms' => $conforms,
        'note' => 'عدد الجلسات وحده ليس دليلًا: المطابقة تعني درسًا كاملًا بكل لغة، لا ملخصًا.', 'sessions' => $rows];
}

/**
 * The three things called "lesson", with their id spaces, and whether any id appears in more than one.
 * General lessons (catalog type "lesson", the library's Lessons section), journey lessons (the lesson store,
 * lesson:<journey>:<session>, projected into the catalog as type journey_lesson) and Academy lessons (academy_items,
 * kind lesson). None of them is converted into another.
 */
function jrnIdentityReport(PDO $db): array
{
    $has = static fn (string $table): bool => (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $db->quote($table))->fetchColumn();
    $general = [];
    if ($has('catalog_metadata')) {
        $query = $db->query("SELECT canonical_id FROM catalog_metadata WHERE content_type = 'lesson' ORDER BY canonical_id");
        $general = array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }
    $store = $has('lesson_items') ? array_column(lessonList($db), 'lessonId') : [];
    $academy = [];
    if ($has('academy_items')) {
        $query = $db->query("SELECT id FROM academy_items WHERE kind = 'lesson' ORDER BY id");
        $academy = array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }
    $sessionCopies = [];
    foreach (jrnList($db) as $journey) {
        if ($journey['builtIn']) continue;
        foreach (jrnSessionHeads($db, $journey['id'], true) as $sessionId => $head) {
            $source = qtjReadJson($head['body'])['source'] ?? [];
            if (isset($source['lessonId'])) $sessionCopies[$journey['id'] . '/' . $sessionId] = (string) $source['lessonId'];
        }
    }
    $collisions = [];
    foreach ($store as $id) {
        if (in_array($id, $general, true)) $collisions[] = ['id' => $id, 'between' => ['general', 'journey']];
    }
    foreach ($academy as $id) {
        if (in_array($id, $general, true) || in_array($id, $store, true)) $collisions[] = ['id' => $id, 'between' => ['academy', 'other']];
    }
    $badCopies = array_keys(array_filter($sessionCopies, static fn (string $id, string $key): bool => $id !== 'lesson:' . str_replace('/', ':', $key), ARRAY_FILTER_USE_BOTH));
    $unknownCopies = array_keys(array_filter($sessionCopies, static fn (string $id): bool => !in_array($id, $store, true)));
    return ['generalLessons' => ['catalogType' => 'lesson', 'count' => count($general), 'idShape' => 'lesson:<original id>'],
        'journeyLessons' => ['catalogType' => 'journey_lesson', 'storeCount' => count($store), 'idShape' => 'lesson:<journey>:<session> (store) / journey_lesson:<journey>:<session> (catalog)', 'sessionCopies' => count($sessionCopies)],
        'academyLessons' => ['catalogType' => 'academy_lesson', 'count' => count($academy), 'idShape' => 'FND-/INT-/ADV-… (academy)'],
        'collisions' => $collisions, 'sessionCopiesWithDifferentId' => $badCopies, 'sessionCopiesWithoutStoreLesson' => $unknownCopies,
        'unified' => false, 'note' => 'ثلاثة أنواع بمعرّفات مختلفة؛ لا يُدمج أيٌّ منها في الآخر.'];
}
