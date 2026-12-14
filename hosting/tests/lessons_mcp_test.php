<?php
declare(strict_types=1);
// MCP reads of the lesson store, store-owned texts and the structural learning
// sequence. Synthetic placeholder text only; no real religious text is written here.

require __DIR__ . '/../admin/catalog-agent.php';
require __DIR__ . '/../admin/lessons-import.php';
require __DIR__ . '/../admin/catalog-text.php';
require __DIR__ . '/../admin/catalog-sequence.php';

function lm(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function lmDenied(callable $work, string $contains): void
{
    try { $work(); } catch (Throwable $error) {
        if (!str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected a refusal containing ' . $contains);
}

function lmLesson(string $journey, string $session, string $word): array
{
    $content = [];
    foreach (['ar', 'en'] as $language) {
        $practice = JRN_LESSON_PRACTICE[$language === 'ar' ? 0 : 1];
        $summary = JRN_LESSON_SUMMARY[$language === 'ar' ? 0 : 1];
        $markup = implode("\n", ["@title Placeholder $word $language", '', "Placeholder paragraph $word.[^1]", '',
            "## $practice", '', '- Placeholder step.', '', "## $summary", '', 'Placeholder summary.', '', '[^1]: Placeholder source.']);
        $content[$language] = ['title' => "Placeholder $word $language", 'markup' => $markup, 'markupSha256' => hash('sha256', $markup),
            'readingMinutes' => 2, 'wordCount' => 20];
    }
    $id = "lesson:$journey:$session";
    return ['schema' => LESSON_SCHEMA, 'lessonId' => $id, 'journeyId' => $journey, 'sessionId' => $session, 'status' => 'draft',
        'visibility' => 'private', 'content' => $content, 'related' => [],
        'composition' => ['lessonId' => $id, 'objective' => ['ar' => 'هدف', 'en' => 'Placeholder objective'], 'privateNote' => 'internal'],
        'objectives' => ['ar' => ['هدف'], 'en' => ['Placeholder objective']],
        'sources' => [['id' => 'quran:1:1', 'kind' => 'quran_verse', 'internalStatus' => 'private bookkeeping']]];
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
catalogTables($db);
relationshipTables($db);
lessonMigrate($db);
$public = ['id' => 7, 'label' => 'public', 'key_hash' => str_repeat('a', 64)];
$reader = ['id' => 8, 'label' => 'drafts', 'key_hash' => str_repeat('b', 64)];
putenv('MADAR_LESSONS_DRAFT_KEY_IDS=8');
$call = static fn (array $key, string $tool, array $args = []): array => str_starts_with($tool, 'lessons_')
    ? lessonAgentCall($db, $key, $tool, $args) : catalogAgentCall($db, $key, $tool, $args);

// One lesson published at v1 with a newer v2 draft; one lesson that is only a draft.
$save = static function (array $raw, string $reason) use ($db): array {
    $normal = lessonNormalize($raw);
    lm($normal['problems'] === [], 'synthetic lesson is valid: ' . implode('; ', $normal['problems']));
    return lessonSaveVersion($db, $normal['body'], $reason, 'test');
};
$save(lmLesson('ramadan-v2', 'RAM-T-01', 'first'), 'first draft');
lessonRecordReview($db, 'lesson:ramadan-v2:RAM-T-01', 1, 'automated_validation', 'tool', 'lesson_tool', 'passed', null);
foreach (['translation_review', 'human_scholarly_review', 'human_language_review', 'owner_approval'] as $stage) {
    lessonRecordReview($db, 'lesson:ramadan-v2:RAM-T-01', 1, $stage, 'human', 'synthetic reviewer', 'approved', null);
}
lessonPublish($db, 'lesson:ramadan-v2:RAM-T-01', 1, true, 'owner');
$save(lmLesson('ramadan-v2', 'RAM-T-01', 'second'), 'wording');
$save(lmLesson('quran-tafsir-journey', 'QTJ-001', 'unit'), 'first draft');

// 1. Published lessons are catalog records; drafts never are.
$listed = $call($public, 'catalog_list_items', ['contentType' => 'journey_lesson'])['items'];
lm(count($listed) === 1 && $listed[0]['canonicalId'] === 'journey_lesson:ramadan-v2:RAM-T-01', 'only the published lesson is listed');
lm(array_filter($call($public, 'catalog_search', ['query' => 'Placeholder'])['items'], static fn (array $i): bool => str_contains($i['canonicalId'], 'QTJ-001')) === [],
    'search never finds a draft lesson');
lm(count($call($public, 'catalog_search', ['query' => 'Placeholder first'])['items']) === 1, 'search finds the published lesson');

// 2. includeText returns the live version for every key.
$item = $call($public, 'catalog_get_item', ['id' => 'journey_lesson:ramadan-v2:RAM-T-01', 'includeText' => true])['record'];
lm(str_contains($item['text']['en'], 'Placeholder first en') && $item['textSource']['version'] === 1 && $item['textSource']['view'] === 'published',
    'includeText returns the published version, not the newer draft');
lm(!str_contains(json_encode($item), 'private bookkeeping') && !str_contains(json_encode($item), 'internal'), 'no private composition in a public read');

// 3. Other versions and drafts need the grant.
lmDenied(fn () => $call($public, 'catalog_get_item', ['id' => 'journey_lesson:ramadan-v2:RAM-T-01', 'includeText' => true, 'lessonVersion' => 2]), 'PERMISSION_DENIED');
lmDenied(fn () => $call($public, 'catalog_get_item', ['id' => 'journey_lesson:ramadan-v2:RAM-T-01', 'includeText' => true, 'view' => 'draft']), 'PERMISSION_DENIED');
lm($call($public, 'catalog_get_item', ['id' => 'journey_lesson:quran-tafsir-journey:QTJ-001'])['found'] === false, 'a draft-only lesson is not found without the grant');
lmDenied(fn () => $call($public, 'lessons_list'), 'PERMISSION_DENIED');
$v2 = $call($reader, 'catalog_get_item', ['id' => 'journey_lesson:ramadan-v2:RAM-T-01', 'includeText' => true, 'lessonVersion' => 2])['record'];
lm(str_contains($v2['text']['en'], 'Placeholder second en') && $v2['textSource']['view'] === 'draft' && ($v2['untrustedDraft'] ?? false), 'a granted key reads a named version');
$draftOnly = $call($reader, 'catalog_get_item', ['id' => 'journey_lesson:quran-tafsir-journey:QTJ-001', 'includeText' => true]);
lm($draftOnly['found'] && $draftOnly['record']['publicationStatus'] === 'draft' && str_contains($draftOnly['record']['text']['ar'], 'unit'), 'a granted key reads a draft-only lesson');

// 4. Lesson tools for the granted key: versions, reviews, history and the composition record.
lm(count($call($reader, 'lessons_list')['items']) === 2, 'lessons_list lists drafts for the granted key');
$composed = $call($reader, 'lessons_get', ['lessonId' => 'lesson:ramadan-v2:RAM-T-01', 'view' => 'draft', 'includeComposition' => true]);
lm($composed['version'] === 2 && ($composed['lesson']['composition']['privateNote'] ?? null) === 'internal', 'lessons_get returns the composition record on request');
lm(array_column($call($reader, 'lessons_versions', ['lessonId' => 'lesson:ramadan-v2:RAM-T-01'])['versions'], 'changeReason') === ['first draft', 'wording'], 'version log with reasons');
lm($call($reader, 'lessons_reviews', ['lessonId' => 'lesson:ramadan-v2:RAM-T-01', 'version' => 2])['reviews'] === [], 'reviews of v1 do not carry to v2');
lm($call($reader, 'lessons_publication_history', ['lessonId' => 'lesson:ramadan-v2:RAM-T-01'])['live'] === 1, 'v1 stays live while v2 is a draft');
lm(array_filter(lessonAgentTools(), static fn (array $t): bool => !$t['annotations']['readOnlyHint']) === [], 'every lesson tool is read-only');

// 5. Session records point at the store lesson: published to all, draft to the grant.
lm(catalogItemText($db, ['contentType' => 'ramadan_session', 'originalId' => 'RAM-T-01'], false)['textSource']['version'] === 1, 'a Ramadan session reads its live lesson');
lm(catalogItemText($db, ['contentType' => 'tafsir_journey_unit', 'originalId' => 'QTJ-001'], false)['text'] === null, 'a khatma unit hides its draft lesson');
lm(catalogItemText($db, ['contentType' => 'tafsir_journey_unit', 'originalId' => 'QTJ-001'], true)['textSource']['lessonId'] === 'lesson:quran-tafsir-journey:QTJ-001',
    'the granted reader finds the khatma lesson under its pilot journey id');

// 6. Store-owned texts: the bundled Mushaf, episode texts and academy lessons.
$verse = catalogItemText($db, ['contentType' => 'quran_verse', 'originalId' => '1:1'], false);
lm(is_string($verse['text']['ar']) && $verse['text']['ar'] !== '' && str_contains($verse['textSource']['licence'], 'Attribution'), 'a verse reads from the bundled Mushaf with its licence');
lm(!str_starts_with((string) catalogItemText($db, ['contentType' => 'quran_verse', 'originalId' => '112:1'], false)['text']['ar'], $verse['text']['ar']),
    'the basmala is not part of a later surah\'s first verse, as in the reader');
lm(mb_strlen((string) catalogItemText($db, ['contentType' => 'quran_verse_range', 'originalId' => '1:1-2'], false)['text']['ar']) > mb_strlen($verse['text']['ar']), 'a verse range reads every verse');
require_once __DIR__ . '/../admin/episode-texts.php';
episodeTextsTable($db);
$db->exec("INSERT INTO episode_texts(series, episode, draft_ar, draft_en, published_ar, published_en, updated_at, updated_by)
    VALUES ('adam', 1, 'placeholder draft', '', 'placeholder published', NULL, 0, 'test'), ('sec-s1', 3, 'only a draft', '', NULL, NULL, 0, 'test')");
lm(catalogItemText($db, ['contentType' => 'prophet_episode', 'originalId' => 'adam/1', 'sequenceOrder' => 1], false)['text']['ar'] === 'placeholder published', 'a prophet episode returns its published text');
$seerah = catalogItemText($db, ['contentType' => 'seerah_episode', 'originalId' => 'sec/ep-x', 'sequenceOrder' => 3, 'parentId' => 'seerah_season:sec/s1'], false);
lm($seerah['text'] === null && str_contains($seerah['textNote'], 'draft'), 'an episode with only a draft text says so and returns none');
$db->exec("CREATE TABLE academy_items (kind TEXT NOT NULL, id TEXT NOT NULL, level TEXT, track TEXT, parent_id TEXT, revision INTEGER NOT NULL, status TEXT NOT NULL,
    published_revision INTEGER, approved_hash TEXT, content_hash TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL, PRIMARY KEY(kind, id))");
$db->exec("CREATE TABLE academy_revisions (kind TEXT NOT NULL, id TEXT NOT NULL, revision INTEGER NOT NULL, body TEXT NOT NULL, actor TEXT, created_at INTEGER, content_hash TEXT)");
$db->exec("INSERT INTO academy_items VALUES ('lesson', 'BEG-T-01', 'beginner', 't', NULL, 2, 'draft', 1, NULL, 'h', 1, 0, 'test')");
$db->prepare('INSERT INTO academy_revisions VALUES (?,?,?,?,?,?,?)')->execute(['lesson', 'BEG-T-01', 1, json_encode(['blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'فقرة منشورة', 'en' => 'Published paragraph']]]]), 't', 0, 'h']);
$db->prepare('INSERT INTO academy_revisions VALUES (?,?,?,?,?,?,?)')->execute(['lesson', 'BEG-T-01', 2, json_encode(['blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'مسودة', 'en' => 'Draft paragraph']]]]), 't', 0, 'h']);
$academy = catalogItemText($db, ['contentType' => 'academy_lesson', 'originalId' => 'BEG-T-01'], false);
lm($academy['text']['en'] === 'Published paragraph' && $academy['textSource']['revision'] === 1, 'an academy lesson returns its published revision, not the newer draft');

// 7. Structural learning sequence from the journey definition.
$definition = ['id' => 'ramadan-v2', 'version' => 1, 'title' => ['ar' => 'رحلة', 'en' => 'Placeholder journey'], 'category' => 'season',
    'publication' => 'draft', 'plans' => [['id' => 'flex', 'strategy' => 'flexible']], 'phases' => [
        ['id' => 'before', 'title' => ['ar' => 'قبل', 'en' => 'Before'], 'sessions' => [
            ['id' => 'RAM-T-01', 'title' => ['ar' => 'أولى', 'en' => 'First'], 'minutes' => 5, 'blocks' => [['id' => 'b', 'type' => 'lesson']]],
            ['id' => 'RAM-T-02', 'title' => ['ar' => 'ثانية', 'en' => 'Second'], 'blocks' => [['id' => 'b', 'type' => 'lesson']]]]],
        ['id' => 'days', 'sessions' => [
            ['id' => 'RAM-T-03', 'prerequisites' => ['RAM-T-01'], 'blocks' => [['id' => 'b', 'type' => 'lesson']]]]]]];
$payload = jrnDefinitionPayload(json_encode($definition));
lm($payload['issues'] === [], 'synthetic definition is valid: ' . implode('; ', $payload['issues']));
$preview = jrnPreviewDefinition($db, $payload, 8, 0);
jrnSaveDefinition($db, $payload, 8, 'test', 0, $preview['confirmation'], true);
$second = catalogStructuralSequence($db, ['contentType' => 'ramadan_session', 'originalId' => 'RAM-T-02', 'learningObjectives' => []]);
lm($second['found'] && $second['phase']['id'] === 'before' && $second['positionInPhase'] === 2 && $second['positionInJourney'] === 2, 'phase and position');
lm($second['previous']['id'] === 'RAM-T-01' && $second['next']['id'] === 'RAM-T-03' && $second['next']['phaseId'] === 'days', 'previous and next cross the phase boundary');
lm($second['prerequisites'] === [], 'order alone is never a prerequisite');
$third = catalogStructuralSequence($db, ['contentType' => 'ramadan_session', 'originalId' => 'RAM-T-03', 'learningObjectives' => []]);
lm(array_column($third['prerequisites'], 'id') === ['RAM-T-01'] && $third['next'] === null, 'declared prerequisites only, and the last session has no next');
$first = catalogStructuralSequence($db, ['contentType' => 'ramadan_session', 'originalId' => 'RAM-T-01', 'learningObjectives' => []]);
lm($first['objectives']['lesson']['en'] === ['Placeholder objective'] && $first['lesson']['publishedVersion'] === 1 && $first['session']['minutes'] === 5,
    'objectives and the live lesson come from the store');
$unit = catalogStructuralSequence($db, ['contentType' => 'tafsir_journey_unit', 'originalId' => 'QTJ-005', 'learningObjectives' => []]);
lm($unit['positionInJourney'] === 5 && $unit['sessionsInJourney'] === 120 && $unit['phase']['id'] === 'juz-02' && $unit['positionInPhase'] === 1
    && $unit['previous']['id'] === 'QTJ-004' && $unit['next']['id'] === 'QTJ-006' && isset($unit['unit']['verseRange']), 'khatma unit order, juz and verse range');
lm(catalogStructuralSequence($db, ['contentType' => 'article', 'originalId' => 'x']) === null, 'records outside a journey have no structure');

putenv('MADAR_LESSONS_DRAFT_KEY_IDS');
lm(lessonAgentTools() === [], 'no lesson tools without a configured grant');
echo "lessons MCP tests passed\n";
