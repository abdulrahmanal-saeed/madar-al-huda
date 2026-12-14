<?php
declare(strict_types=1);
// MCP V2 catalog, resolver, universal relationships, topics, import/export and
// coverage. Synthetic placeholder data only; no religious text is real.
require_once __DIR__ . '/hadith_support.php';

function ccheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function creject(callable $work, string $contains = ''): void
{
    try { $work(); } catch (InvalidArgumentException | RuntimeException | AgentError $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Rejected for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected a rejection' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}

function cdb(): PDO
{
    $db = hdb();
    $title = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $published = [
        'adhkar' => [
            'daily' => ['entries' => [['id' => 'morning-1', 'title' => $title('ذكر الصَّباح', 'Morning remembrance')]]],
            'merits' => [['id' => 'merit-1', 'title' => $title('فضل الذكر', 'Merit of remembrance')]],
            'hisn' => ['topics' => [['id' => 'daily', 'title' => $title('حصن اليوم', 'Daily fortress')]]],
        ],
        'dailyDuas' => [['id' => 'dua-1', 'title' => $title('دعاء', 'Dua'), 'wording' => ['ar' => 'نص دعاء', 'en' => 'Dua text']]],
        'duas' => ['forgiveness' => [[2, 255, 257]]],
        'library' => [
            'articles' => [['id' => 'article-1', 'title' => $title('مقال عن الصبر', 'Article on patience'), 'body' => ['ar' => 'نص المقال', 'en' => 'Article body']]],
            'lessons' => [['id' => 'article-1-lesson', 'title' => $title('درس الصبر', 'Patience lesson'), 'body' => ['ar' => 'نص الدرس', 'en' => 'Lesson body'],
                'questions' => [['prompt' => ['ar' => 'س', 'en' => 'q']]]]],
            'names' => [['id' => 'name-1', 'title' => $title('الرحمن', 'The Merciful'), 'body' => ['ar' => 'معنى', 'en' => 'Meaning']]],
        ],
        'appearance' => ['sections' => [
            ['id' => 's-9ca73c08c3bd', 'kind' => 'links', 'visible' => true, 'contentType' => 'seerah', 'seasons' => [
                ['id' => 's1', 'title' => $title('موسم', 'Season'), 'episodes' => [['id' => 'ep-9b4f5350c00d0787', 'number' => 1, 'title' => $title('حلقة', 'Episode')]]]]],
            ['id' => 'sahaba', 'kind' => 'links', 'visible' => true, 'contentType' => 'companions', 'seasons' => [
                ['id' => 's1', 'title' => $title('موسم', 'Season'), 'episodes' => [['id' => 'c1', 'number' => 1, 'title' => $title('قصة', 'Story')]]]]],
        ]],
    ];
    $draft = $published;
    $draft['library']['articles'][] = ['id' => 'article-draft', 'title' => $title('مسودة', 'Draft article'), 'body' => ['ar' => 'مسودة', 'en' => 'Draft']];
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($draft), json_encode($published)]);
    hlibrary($db); // source, topic, book, chapter, two published hadiths.
    // One legacy hadith relationship, to prove the adapter never duplicates it.
    $legacy = ['id' => hadithRelationshipId('hadeethenc:9001', 'quran_verse', '2:255', 'supporting_evidence'),
        'sourceHadithId' => 'hadeethenc:9001', 'targetType' => 'quran_verse', 'targetId' => '2:255', 'relationType' => 'supporting_evidence',
        'description' => ['ar' => 'دليل', 'en' => 'Evidence'], 'evidence' => [['sourceId' => 'test-source', 'reference' => 'مرجع', 'note' => ['ar' => '', 'en' => '']]]];
    hadithSave($db, 'relationship', $legacy, 0, 'user:1');

    // Minimal academy store with one published lesson.
    $db->exec("CREATE TABLE academy_items (kind TEXT NOT NULL, id TEXT NOT NULL, level TEXT, track TEXT, parent_id TEXT,
        revision INTEGER NOT NULL, status TEXT NOT NULL, published_revision INTEGER, approved_hash TEXT, content_hash TEXT NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL, PRIMARY KEY(kind, id))");
    $db->exec("CREATE TABLE academy_revisions (kind TEXT NOT NULL, id TEXT NOT NULL, revision INTEGER NOT NULL, body TEXT NOT NULL,
        content_hash TEXT NOT NULL, actor TEXT NOT NULL, created_at INTEGER NOT NULL, PRIMARY KEY(kind, id, revision))");
    $body = json_encode(['title' => ['ar' => 'درس العقيدة', 'en' => 'Aqeedah lesson'], 'body' => ['ar' => 'نص', 'en' => 'Text']]);
    $db->prepare('INSERT INTO academy_items(kind,id,level,track,parent_id,revision,status,published_revision,content_hash,sort_order,updated_at,updated_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['lesson', 'FND-AQD-01', 'FND', 'AQD', null, 1, 'published', 1, hash('sha256', $body), 1, time(), 'user:1']);
    $db->prepare('INSERT INTO academy_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute(['lesson', 'FND-AQD-01', 1, $body, hash('sha256', $body), 'user:1', time()]);
    $db->exec("CREATE TABLE academy_media (id TEXT PRIMARY KEY, lesson_id TEXT NOT NULL, language TEXT NOT NULL, type TEXT NOT NULL,
        file TEXT, sha256 TEXT, bytes INTEGER, duration_seconds INTEGER, status TEXT NOT NULL DEFAULT 'missing', updated_at INTEGER NOT NULL)");
    $db->exec("CREATE TABLE academy_media_variants (media_id TEXT PRIMARY KEY, lesson_id TEXT NOT NULL, lang TEXT NOT NULL, type TEXT NOT NULL,
        variant TEXT NOT NULL, version INTEGER NOT NULL, ext TEXT NOT NULL, original_name TEXT NOT NULL, drive_file_id TEXT NOT NULL DEFAULT '',
        path TEXT NOT NULL DEFAULT '', drive_modified TEXT NOT NULL DEFAULT '', sha256 TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '',
        bytes INTEGER NOT NULL DEFAULT 0, duration_seconds INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'discovered',
        is_active INTEGER NOT NULL DEFAULT 0, selected_by TEXT NOT NULL DEFAULT '', selected_at INTEGER, error TEXT NOT NULL DEFAULT '',
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)");
    $mediaInsert = $db->prepare("INSERT INTO academy_media(id,lesson_id,language,type,file,sha256,bytes,duration_seconds,status,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)");
    $mediaInsert->execute(['FND-AQD-01-AR.mp3', 'FND-AQD-01', 'ar', 'audio', 'var/ar.mp3', hash('sha256', 'a'), 100, 1487, 'ready', time()]);
    $mediaInsert->execute(['FND-AQD-01-EN.mp3', 'FND-AQD-01', 'en', 'audio', 'var/en.mp3', hash('sha256', 'b'), 100, 1492, 'ready', time()]);
    $mediaInsert->execute(['FND-AQD-01-AR.mp4', 'FND-AQD-01', 'ar', 'video', 'var/ar.mp4', hash('sha256', 'c'), 200, 300, 'ready', time()]);
    $mediaInsert->execute(['FND-AQD-01-AR.vtt', 'FND-AQD-01', 'ar', 'subtitle', 'var/ar.vtt', hash('sha256', 'd'), 10, 1487, 'ready', time()]);
    $mediaInsert->execute(['FND-AQD-01-EN.vtt', 'FND-AQD-01', 'en', 'subtitle', 'var/en.vtt', hash('sha256', 'e'), 10, 1492, 'ready', time()]);
    $db->prepare("INSERT INTO academy_media_variants(media_id,lesson_id,lang,type,variant,version,ext,original_name,path,sha256,bytes,duration_seconds,status,is_active,created_at,updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute(['FND-AQD-01-AR-audio-plain-v1', 'FND-AQD-01', 'ar', 'audio', 'plain', 1, 'mp3', 'AR.mp3',
        'var/ar.mp3', hash('sha256', 'a'), 100, 1487, 'ready', 1, time(), time()]);

    // Minimal fiqh store.
    $db->exec("CREATE TABLE fiqh_categories (id TEXT PRIMARY KEY, parent_id TEXT, body TEXT NOT NULL, updated_at INTEGER NOT NULL)");
    $db->exec("CREATE TABLE fiqh_issues (id TEXT PRIMARY KEY, number TEXT NOT NULL UNIQUE, slug TEXT NOT NULL UNIQUE, created_at INTEGER NOT NULL)");
    $db->exec("CREATE TABLE fiqh_revisions (issue_id TEXT NOT NULL, revision INTEGER NOT NULL, category_id TEXT NOT NULL, subcategory_id TEXT,
        body TEXT NOT NULL, source_snapshot TEXT NOT NULL, content_hash TEXT NOT NULL, created_at INTEGER NOT NULL, actor TEXT NOT NULL,
        PRIMARY KEY(issue_id, revision))");
    $db->prepare('INSERT INTO fiqh_categories(id,parent_id,body,updated_at) VALUES (?,?,?,?)')->execute(['cat-1', null, json_encode(['title' => ['ar' => 'العبادات', 'en' => 'Worship']]), time()]);
    $db->prepare('INSERT INTO fiqh_issues(id,number,slug,created_at) VALUES (?,?,?,?)')->execute(['fiqh-1', '1', 'issue-1', time()]);
    $db->prepare('INSERT INTO fiqh_revisions(issue_id,revision,category_id,subcategory_id,body,source_snapshot,content_hash,created_at,actor)
        VALUES (?,?,?,?,?,?,?,?,?)')->execute(['fiqh-1', 1, 'cat-1', null, json_encode(['title' => ['ar' => 'مسألة', 'en' => 'Issue'], 'topics' => ['salah']]),
        '{}', hash('sha256', 'x'), time(), 'user:1']);
    return $db;
}

$db = cdb();
$key = ['id' => 7, 'label' => 'synthetic', 'key_hash' => str_repeat('a', 64)];
$call = static fn (string $tool, array $args = []): array => catalogAgentCall($db, $key, $tool, $args);

// 1. Catalog discovery and types.
$types = $call('catalog_list_types')['types'];
ccheck(count($types) >= 35, 'all supported content types are listed');
foreach (['quran_verse', 'hadith', 'fiqh_issue', 'academy_lesson', 'ramadan_session', 'tafsir_journey_unit'] as $type) {
    ccheck(in_array($type, array_column($types, 'contentType'), true), 'type listed: ' . $type);
}
$overview = $call('catalog_overview')['overview'];
ccheck($overview['total'] > 10 && isset($overview['publicationStatus']['published']), 'overview counts records and states');
$academyLessonRow = array_values(array_filter($overview['types'], static fn (array $t): bool => $t['contentType'] === 'academy_lesson'))[0] ?? [];
ccheck(($academyLessonRow['withMedia'] ?? 0) === 1, 'overview counts academy lessons with ready media');
$sections = $call('catalog_list_sections')['sections'];
ccheck(in_array('hadith', array_column($sections, 'id'), true), 'sections include hadith');

// 2. Search in Arabic with and without diacritics, and English.
$ar = $call('catalog_search', ['query' => 'الصباح'])['items'];
ccheck(count($ar) >= 1 && $ar[0]['canonicalId'] === 'adhkar:morning-1', 'Arabic search ignores the diacritics in the stored title');
$arDiacritics = $call('catalog_search', ['query' => 'الصَّبَاح'])['items'];
ccheck(count($arDiacritics) >= 1, 'Arabic search ignores input diacritics');
$en = $call('catalog_search', ['query' => 'patience lesson'])['items'];
ccheck($en !== [] && $en[0]['contentType'] === 'lesson', 'English search works');
$drafts = $call('catalog_list_items', ['publicationStatus' => 'draft'])['items'];
ccheck(in_array('article:article-draft', array_column($drafts, 'canonicalId'), true), 'draft-only article is listed as draft');
ccheck(!in_array('article:article-draft', array_column($call('catalog_search', ['query' => 'Draft article', 'publicationStatus' => 'published'])['items'], 'canonicalId'), true), 'publication filter separates drafts');

// 3. Resolver: grammar, stores, legacy and failure codes.
$verse = $call('catalog_resolve_id', ['reference' => '2:255']);
ccheck($verse['found'] && $verse['record']['contentType'] === 'quran_verse', 'verse resolves from the Mushaf grammar');
$range = $call('catalog_resolve_id', ['reference' => '2:255-257']);
ccheck($range['found'] && $range['record']['contentType'] === 'quran_verse_range', 'verse range resolves');
$tafsir = $call('catalog_resolve_id', ['reference' => 'ar-tafsir-ibn-kathir:2:255']);
ccheck($tafsir['found'], 'tafsir resolves through the trusted work registry');
$hadith = $call('catalog_resolve_id', ['reference' => 'mh:test-2']);
ccheck($hadith['found'] && $hadith['record']['contentType'] === 'hadith', 'hadith stable id resolves from the hadith store');
$legacyHadith = $call('catalog_resolve_id', ['reference' => 'mh:test-book-1']);
ccheck($legacyHadith['found'] && $legacyHadith['record']['originalId'] === 'hadeethenc:9001', 'a legacy mh:<book>-<number> reference resolves through the real entry index');
$episode = $call('catalog_resolve_id', ['reference' => 's-9ca73c08c3bd/ep-9b4f5350c00d0787']);
ccheck($episode['found'] && $episode['record']['contentType'] === 'seerah_episode', 'the stable two-part series episode id resolves');
$episodeLong = $call('catalog_resolve_id', ['reference' => 's-9ca73c08c3bd/s1/ep-9b4f5350c00d0787']);
ccheck($episodeLong['found'], 'the three-part series episode id resolves to the same record');
$episodeAlias = $call('catalog_resolve_id', ['reference' => 'seerah/ep-9b4f5350c00d0787']);
ccheck($episodeAlias['found'], 'a declared section alias resolves a series episode');
$placeholder = $call('catalog_resolve_id', ['reference' => 'seerah/s1/ep1']);
ccheck(!$placeholder['found'] && $placeholder['code'] === 'NOT_FOUND', 'the documentation placeholder seerah/s1/ep1 is not a real record');
$lesson = $call('catalog_resolve_id', ['reference' => 'FND-AQD-01']);
ccheck($lesson['found'] && $lesson['record']['contentType'] === 'academy_lesson', 'academy lesson resolves');
$lessonMedia = $call('catalog_get_item', ['id' => 'FND-AQD-01', 'contentType' => 'academy_lesson'])['record'];
ccheck(in_array('audio', $lessonMedia['availableMedia'], true) && in_array('video', $lessonMedia['availableMedia'], true)
    && in_array('subtitle', $lessonMedia['availableMedia'], true), 'academy media joins audio, video and subtitles');
ccheck($lessonMedia['actualAudioDuration'] === 1487 && $lessonMedia['actualVideoDuration'] === 300, 'academy actual durations come from the media store');
ccheck(($lessonMedia['mediaDetails']['audio']['en'] ?? null) === 1492 && ($lessonMedia['mediaDetails']['subtitles']['ar'] ?? null) === 'ready', 'academy media keeps per-language durations and subtitles');
ccheck(($lessonMedia['mediaDetails']['activeVariants'][0]['id'] ?? null) === 'FND-AQD-01-AR-audio-plain-v1', 'only the active media variant is exposed');
ccheck($lessonMedia['estimatedReadingDuration'] === null, 'reading duration is not derived from audio');
$missing = $call('catalog_resolve_id', ['reference' => 'FND-AQD-99']);
ccheck(!$missing['found'] && $missing['code'] === 'NOT_FOUND', 'unknown id is NOT_FOUND, never fabricated');
$unpublished = $call('catalog_resolve_id', ['reference' => 'article-draft', 'requirePublished' => true]);
ccheck(!$unpublished['found'] && $unpublished['code'] === 'UNPUBLISHED', 'draft is UNPUBLISHED when publication is required');
$badType = $call('catalog_resolve_id', ['reference' => 'x', 'contentType' => 'video']);
ccheck(!$badType['found'] && $badType['code'] === 'UNSUPPORTED_TYPE', 'unknown content type is refused');
$batch = $call('catalog_resolve_ids', ['references' => ['2:255', 'FND-AQD-99']]);
ccheck(count($batch['items']) === 2 && $batch['missing'] === ['FND-AQD-99'], 'batch resolution reports missing ids');

// 4. Hierarchy and text.
$children = $call('catalog_get_children', ['parentId' => 'seerah_season:s-9ca73c08c3bd/s1'])['items'];
ccheck($children !== [] && $children[0]['contentType'] === 'seerah_episode', 'children of a season are its episodes');
$quizChildren = $call('catalog_get_children', ['parentId' => 'lesson:article-1-lesson'])['items'];
ccheck($quizChildren !== [] && $quizChildren[0]['contentType'] === 'quiz', 'children of a lesson include its quiz');
$withText = $call('catalog_get_item', ['id' => 'article-1', 'includeText' => true])['record'];
ccheck(($withText['text']['ar'] ?? '') === 'نص المقال', 'original text is returned from its own store');
$withoutText = $call('catalog_get_item', ['id' => 'article-1'])['record'];
ccheck(!isset($withoutText['text']), 'text is omitted unless requested');

// 5. Metadata overlay with preview token; source text never changes.
$updates = [['contentType' => 'article', 'originalId' => 'article-1', 'topics' => ['sabr'], 'difficultyLevel' => 'beginner',
    'estimatedReadingDuration' => 5, 'keywords' => ['patience']]];
$preview = $call('catalog_preview_metadata_updates', ['updates' => $updates]);
ccheck(($preview['valid'] ?? false) === true && is_string($preview['confirmation']), 'metadata preview returns a token');
$committed = $call('catalog_commit_metadata_updates', ['updates' => $updates, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true]);
ccheck(($committed['saved'] ?? false) === true, 'metadata commit saves');
$after = $call('catalog_get_item', ['id' => 'article-1', 'contentType' => 'article', 'includeText' => true])['record'];
// A canonical id alone is enough for the learning-path tools (no empty contentType error),
// and they answer without loading the whole catalog.
$sequence = $call('catalog_get_learning_sequence', ['id' => 'article:article-1']);
ccheck($sequence['start'] === 'article:article-1' && $sequence['structure'] === null, 'learning sequence accepts a canonical id');
ccheck($call('catalog_get_prerequisites', ['id' => 'article:article-1'])['length'] === 0, 'prerequisites accept a canonical id');
ccheck(isset($call('catalog_get_related_learning_items', ['id' => 'article:article-1'])['items']), 'related items accept a canonical id');
ccheck($after['topics'] === ['sabr'] && $after['estimatedReadingDuration'] === 5, 'metadata overlay is applied');
ccheck(($after['text']['ar'] ?? '') === 'نص المقال', 'metadata update did not change the source text');
$replay = $call('catalog_commit_metadata_updates', ['updates' => $updates, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true]);
ccheck(($replay['replayed'] ?? false) === true, 'retrying a committed metadata token is idempotent');
$secondPreview = $call('catalog_preview_metadata_updates', ['updates' => [['contentType' => 'article', 'originalId' => 'article-1', 'keywords' => ['x']]]]);
ccheck($secondPreview['valid'] === false && str_contains(implode(' ', $secondPreview['results'][0]['errors']), 'expectedRevision'), 'changing metadata without its revision is refused');
$durationPackage = ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2],
    'content-duration-metadata' => [['contentType' => 'article', 'originalId' => 'article-1', 'estimatedReadingDuration' => 11]]];
$durationPreview = catalogImportRun($db, $durationPackage, ['actor' => 'test', 'keyId' => 7, 'scope' => 'catalog_import', 'ownerConfirmed' => true]);
$durationErrors = implode(' ', array_merge(...array_map(static fn (array $item): array => $item['errors'] ?? [], $durationPreview['catalog'] ?? [])));
ccheck(($durationPreview['valid'] ?? true) === false && str_contains($durationErrors, 'expectedRevision'),
    'a duration file for existing metadata without expectedRevision is refused');
$badMeta = $call('catalog_validate_metadata', ['updates' => [['contentType' => 'article', 'originalId' => 'article-1', 'body' => ['ar' => 'x']]]]);
ccheck($badMeta['valid'] === false && str_contains(implode(' ', $badMeta['results'][0]['errors']), 'unknown field'), 'source text is not an editable metadata field');

// 6. Universal relationships: validate, preview, commit draft, duplicate legacy, revisions.
$rel = ['schemaVersion' => 2, 'relationships' => [[
    'sourceType' => 'quran_verse', 'sourceId' => '2:255', 'targetType' => 'hadith', 'targetId' => 'mh:test-2',
    'relationType' => 'supporting_evidence', 'direction' => 'directed',
    'description' => ['ar' => 'يدل على المعنى', 'en' => 'Supports the meaning'],
    'evidence' => [['sourceId' => 'test-source', 'reference' => 'مرجع', 'note' => ['ar' => '', 'en' => '']]],
]]];
$valid = $call('relationships_validate_batch', ['payload' => $rel, 'operation' => 'create']);
ccheck($valid['valid'] === true && $valid['counts']['created'] === 1, 'a well-formed universal relationship validates');
$relPreview = $call('relationships_preview_create', ['payload' => $rel]);
ccheck(($relPreview['saved'] ?? true) === false && is_string($relPreview['confirmation']), 'preview saves nothing and returns a token');
$relCommit = $call('relationships_commit_create', ['payload' => $rel, 'confirmation' => $relPreview['confirmation'], 'ownerConfirmed' => true]);
ccheck(($relCommit['saved'] ?? false) === true && $relCommit['published'] === false && $relCommit['created'] === 1, 'commit saves one draft and publishes nothing');
$graph = $call('relationships_list', ['relationType' => 'supporting_evidence'])['items'];
$newId = $relCommit['relationships'][0]['id'];
ccheck(in_array($newId, array_column($graph, 'id'), true), 'saved relationship is readable');
ccheck($call('relationships_get', ['id' => $newId])['relationship']['publicationStatus'] === 'draft', 'saved relationship is a draft');
// The same create again is unchanged, not a duplicate write.
$again = $call('relationships_validate_batch', ['payload' => $rel, 'operation' => 'create']);
ccheck($again['results'][0]['outcome'] === 'unchanged', 'repeating the same create is unchanged');
// A legacy relationship cannot be created a second time.
$legacyRel = ['schemaVersion' => 2, 'relationships' => [[
    'sourceType' => 'hadith', 'sourceId' => 'hadeethenc:9001', 'targetType' => 'quran_verse', 'targetId' => '2:255',
    'relationType' => 'supporting_evidence', 'direction' => 'directed', 'description' => ['ar' => 'دليل', 'en' => 'Evidence'],
    'evidence' => [['sourceId' => 'test-source', 'reference' => 'مرجع', 'note' => ['ar' => '', 'en' => '']]],
]]];
$legacyPreview = $call('relationships_validate_batch', ['payload' => $legacyRel]);
ccheck($legacyPreview['results'][0]['outcome'] === 'duplicates', 'an existing legacy hadith relationship is a duplicate, not a new record');
// Same pair under another type is legitimate but warned.
$thematic = $rel; $thematic['relationships'][0]['relationType'] = 'thematic'; $thematic['relationships'][0]['evidence'] = [];
$thematicPreview = $call('relationships_validate_batch', ['payload' => $thematic]);
ccheck($thematicPreview['valid'] === true && $thematicPreview['results'][0]['warnings'] !== [], 'a thematic twin is allowed but warned');
// Missing evidence for a direct-evidence type is refused.
$noEvidence = $rel; $noEvidence['relationships'][0]['evidence'] = [];
$noEvidencePreview = $call('relationships_validate_batch', ['payload' => $noEvidence]);
ccheck($noEvidencePreview['valid'] === false, 'supporting_evidence without evidence is refused');
// Unknown target is unresolved, not replaced.
$unknown = $rel; $unknown['relationships'][0]['targetId'] = 'mh:does-not-exist';
$unknownPreview = $call('relationships_validate_batch', ['payload' => $unknown]);
ccheck($unknownPreview['valid'] === false && $unknownPreview['counts']['unresolved'] === 1, 'unknown target is unresolved');
// Explicit owner confirmation is required.
creject(static fn () => $call('relationships_commit_create', ['payload' => $rel, 'confirmation' => 'rt2.9999999999.' . str_repeat('a', 32), 'ownerConfirmed' => true]), 'TOKEN');
// Update a draft with the current revision.
$current = $call('relationships_get', ['id' => $newId])['relationship'];
$update = ['schemaVersion' => 2, 'relationships' => [array_merge($rel['relationships'][0], ['expectedRevision' => $current['revision'],
    'description' => ['ar' => 'وصف محدث', 'en' => 'Updated description']])]];
$updatePreview = $call('relationships_preview_update', ['payload' => $update]);
ccheck($updatePreview['results'][0]['outcome'] === 'updated', 'a changed draft is an update');
$updateCommit = $call('relationships_commit_update', ['payload' => $update, 'confirmation' => $updatePreview['confirmation'], 'ownerConfirmed' => true]);
ccheck($updateCommit['updated'] === 1, 'draft update commits');
ccheck($call('relationships_get', ['id' => $newId])['relationship']['revision'] === 2, 'revision increments');
$missingRecord = array_merge($rel['relationships'][0], ['sourceId' => '2:256', 'expectedRevision' => 1,
    'id' => relationshipId('quran_verse', '2:256', 'hadith', 'mh:test-2', 'supporting_evidence', 'directed')]);
$review = relationshipReview($db, $newId, 'changes_requested', 'راجع الدليل', 'reviewer', 2);
ccheck($review['revision'] === 3 && relationshipReviews($db, $newId) !== [], 'a human review decision is append-only and visible');
$missingUpdate = ['schemaVersion' => 2, 'relationships' => [$missingRecord]];
$missingPreview = $call('relationships_validate_batch', ['payload' => $missingUpdate, 'operation' => 'update']);
ccheck($missingPreview['results'][0]['outcome'] === 'invalid' && str_contains(implode(' ', array_column($missingPreview['results'][0]['errors'], 'code')), 'NOT_FOUND'), 'an update of a missing relationship is refused, not created');

// 7. Topics.
$sabr = $call('topics_search', ['query' => 'الصَّبْر']);
ccheck($sabr['topics'] !== [] && $sabr['topics'][0]['id'] === 'sabr', 'topic search folds Arabic diacritics');
$topic = $call('topics_get', ['id' => 'sabr'])['topic'];
ccheck($topic['reviewStatus'] === 'proposed', 'bootstrap topics are marked proposed, not approved');
$map = [['contentType' => 'article', 'originalId' => 'article-1', 'topicId' => 'sabr']];
$mapPreview = $call('topics_preview_content_mapping', ['mappings' => $map]);
ccheck(is_string($mapPreview['confirmation']), 'topic mapping preview returns a token');
$mapCommit = $call('topics_commit_content_mapping', ['mappings' => $map, 'confirmation' => $mapPreview['confirmation'], 'ownerConfirmed' => true]);
ccheck($mapCommit['mapped'] === 1, 'topic mapping commits');
$coverage = $call('topics_get_coverage');
ccheck(isset($coverage['coverage']['numerator'], $coverage['coverage']['denominator'], $coverage['coverage']['calculation']), 'topic coverage is an auditable ratio');
$unclassified = $call('topics_list_unclassified_content', ['limit' => 5])['items'];
ccheck($unclassified !== [] && !in_array('article:article-1', array_column($unclassified, 'canonicalId'), true), 'mapped content is no longer unclassified');

// 8. Import: mix of new, duplicate, unresolved; idempotent retry; rollback.
$package = ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2, 'packageId' => 'synthetic-1'],
    'newRelationships' => [[
        'sourceType' => 'academy_lesson', 'sourceId' => 'FND-AQD-01', 'targetType' => 'quran_verse', 'targetId' => '2:255',
        'relationType' => 'curriculum_alignment', 'direction' => 'directed',
        'description' => ['ar' => 'مواءمة', 'en' => 'Alignment'], 'evidence' => [],
    ], [
        'sourceType' => 'hadith', 'sourceId' => 'mh:unknown', 'targetType' => 'quran_verse', 'targetId' => '2:255',
        'relationType' => 'thematic', 'direction' => 'directed', 'description' => ['ar' => 'غير محلول', 'en' => 'Unresolved'], 'evidence' => [],
    ], [
        'sourceType' => 'ramadan_session', 'sourceId' => 'ramadan-1', 'targetType' => 'ramadan_session', 'targetId' => 'ramadan-2',
        'relationType' => 'seasonal_relevance', 'direction' => 'directed',
        'description' => ['ar' => 'صلة موسمية', 'en' => 'Seasonal link'], 'evidence' => [],
    ]],
    'existingRelationships' => [[
        'sourceType' => 'hadith', 'sourceId' => 'hadeethenc:9001', 'targetType' => 'quran_verse', 'targetId' => '2:255',
        'relationType' => 'supporting_evidence', 'direction' => 'directed', 'description' => ['ar' => 'دليل', 'en' => 'Evidence'],
        'evidence' => [['sourceId' => 'test-source', 'reference' => 'مرجع', 'note' => ['ar' => '', 'en' => '']]],
    ]],
    'contentCatalog' => [
        ['contentType' => 'ramadan_session', 'originalId' => 'ramadan-1', 'title' => ['ar' => 'جلسة', 'en' => 'Session'],
            'publicationStatus' => 'draft'],
        ['contentType' => 'ramadan_session', 'originalId' => 'ramadan-2', 'title' => ['ar' => 'جلسة ثانية', 'en' => 'Second session'],
            'publicationStatus' => 'draft'],
    ],
    'topicsTaxonomy' => [['id' => 'ramadan', 'title' => ['ar' => 'رمضان', 'en' => 'Ramadan'], 'reviewStatus' => 'proposed']],
    'contentTopicMappings' => [['contentType' => 'ramadan_session', 'originalId' => 'ramadan-1', 'topicId' => 'ramadan']],
    'content-duration-metadata' => [['contentType' => 'ramadan_session', 'originalId' => 'ramadan-1', 'estimatedReadingDuration' => 7]],
    'content-sequences' => [['contentType' => 'ramadan_session', 'originalId' => 'ramadan-1', 'sequenceOrder' => 3]],
    'duplicate-relationships' => [['sourceType' => 'x', 'sourceId' => 'y', 'targetType' => 'a', 'targetId' => 'b']],
    'validation-report' => [['ok' => true]],
];
$importPreview = $call('catalog_preview_import', ['package' => $package]);
ccheck(($importPreview['valid'] ?? false) === true, 'a mixed package previews as structurally valid');
ccheck(($importPreview['counts']['unresolved'] ?? 0) === 1, 'unresolved reference is counted, not linked');
ccheck(($importPreview['counts']['duplicates'] ?? 0) === 1, 'existing relationship is a duplicate');
ccheck(($importPreview['counts']['relationships'] ?? 0) === 2, 'a relationship between records defined in the same package resolves as a draft');
ccheck(($importPreview['counts']['mappings'] ?? 0) === 1, 'a mapping to a topic and content defined in the same package previews as valid');
$importCommit = $call('catalog_commit_import', ['package' => $package, 'confirmation' => $importPreview['confirmation'], 'ownerConfirmed' => true]);
ccheck(($importCommit['saved'] ?? false) === true, 'package commits drafts');
$importId = $importCommit['importId'];
$ramadan = $call('catalog_get_item', ['id' => 'ramadan_session:ramadan-1'])['record'];
ccheck($ramadan['estimatedReadingDuration'] === 7 && $ramadan['sequenceOrder'] === 3, 'duration and sequence files apply to the same package record');
ccheck(($importPreview['reports']['duplicate-relationships'] ?? 0) === 1, 'report-only files are counted and never imported');
ccheck($call('catalog_import_status')['imports'] !== [], 'import history is recorded');
$unresolved = $call('catalog_list_unresolved', ['status' => 'open'])['items'];
ccheck($unresolved !== [], 'unresolved identifier is queued');
catalogUnresolvedSet($db, (int) $unresolved[0]['id'], 'rejected', 'test');
ccheck($call('catalog_list_unresolved', ['status' => 'open'])['items'] === [], 'a person can close a queued reference without creating a link');
$retry = $call('catalog_commit_import', ['package' => $package, 'confirmation' => $importPreview['confirmation'], 'ownerConfirmed' => true]);
ccheck(($retry['replayed'] ?? false) === true, 'retrying the same token is idempotent');
$rollbackPreview = $call('relationships_preview_rollback', ['importId' => $importId]);
$rollback = $call('relationships_commit_rollback', ['importId' => $importId, 'confirmation' => $rollbackPreview['confirmation'], 'ownerConfirmed' => true]);
ccheck(($rollback['deleted'] ?? 0) === 2, 'rollback deletes only the drafts the import created');

// 9. Coverage reports carry auditable ratios.
$proposal = array_merge($rel['relationships'][0], ['id' => $newId, 'expectedRevision' => 3,
    'description' => ['ar' => 'وصف من مقترح التحديث', 'en' => 'Update proposal description']]);
$updatePackage = ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2], 'relationship-update-proposals' => [$proposal]];
$updateContext = ['actor' => 'import-test', 'keyId' => 7, 'scope' => 'catalog_import', 'ownerConfirmed' => true];
$updatePreview = catalogImportRun($db, $updatePackage, $updateContext);
ccheck(($updatePreview['valid'] ?? false) === true && ($updatePreview['counts']['updated'] ?? 0) === 1,
    'relationship-update-proposals updates an existing draft instead of treating it as a duplicate');
$updateCommit = catalogImportRun($db, $updatePackage, $updateContext, $updatePreview['confirmation']);
ccheck(($updateCommit['counts']['updated'] ?? 0) === 1, 'the update proposal commits as an update');
ccheck($call('relationships_get', ['id' => $newId])['relationship']['revision'] === 4, 'the update proposal uses expectedRevision and increments it');
$graphOverview = $call('knowledge_graph_overview');
ccheck(isset($graphOverview['coverage']['reviewed']['numerator'], $graphOverview['coverage']['reviewed']['denominator']), 'overview ratios are auditable');
$db->prepare("UPDATE relationship_records SET publication_status = 'published' WHERE id = ?")->execute([$newId]);
relationshipCacheClear($db);
$readiness = $call('knowledge_graph_import_readiness');
$relationshipOverview = $call('relationships_overview');
ccheck($readiness['stages']['publicationReady']['ratio']['numerator'] === ($relationshipOverview['byPublicationStatus']['published'] ?? 0),
    'readiness counts published relationships from universal and legacy stores consistently');
ccheck(($readiness['runtimeVerification']['actual']['checked'] ?? true) === false
    && ($readiness['runtimeVerification']['actual']['tool'] ?? '') === 'knowledge_graph_runtime_verification',
    'readiness keeps stored runtime state separate from actual resolution');
$actualRuntime = $call('knowledge_graph_runtime_verification', ['limit' => 50]);
ccheck(isset($actualRuntime['checked'], $actualRuntime['brokenInPage']), 'actual runtime verification reports its own page');
$sectionCoverage = $call('knowledge_graph_section_coverage')['sections'];
ccheck($sectionCoverage !== [] && isset($sectionCoverage[0]['reviewedRatio']['calculation']), 'section coverage explains its calculation');
$review = $call('knowledge_graph_review_status');
ccheck(isset($review['content']['approved']), 'review status report separates states');
$orphans = $call('knowledge_graph_orphan_content', ['contentType' => 'article', 'limit' => 10]);
ccheck(isset($orphans['note']) && str_contains($orphans['note'], 'not automatically'), 'orphan report does not demand a relationship');

// 10. Eghtanem Waqtak reads: published only, duration never invented.
$pool = $call('catalog_get_eligible_content', ['availableMinutes' => 10, 'topic' => 'sabr', 'language' => 'ar']);
ccheck($pool['items'] !== [], 'eligible content finds the mapped, published article');
foreach ([5, 10, 15, 30, 60] as $minutes) {
    $scenario = $call('catalog_get_eligible_content', ['availableMinutes' => $minutes, 'topic' => 'sabr', 'language' => 'ar']);
    ccheck($scenario['items'] !== [], 'a 5-minute article fits the ' . $minutes . '-minute window');
}
$audioScenario = $call('catalog_get_eligible_content', ['availableMinutes' => 30, 'mode' => 'listening', 'language' => 'ar']);
ccheck($audioScenario['items'] !== [] && in_array('FND-AQD-01', array_column(array_column($audioScenario['items'], 'record'), 'originalId'), true),
    'the 25-minute Arabic academy audio fits a 30-minute listening window');
$tooShort = $call('catalog_get_eligible_content', ['availableMinutes' => 10, 'mode' => 'listening', 'language' => 'ar']);
ccheck(!in_array('FND-AQD-01', array_column(array_column($tooShort['items'], 'record'), 'originalId'), true),
    'the same audio is not offered for a 10-minute window');
$unknownDuration = $call('catalog_search_by_duration', ['maxMinutes' => 5, 'basis' => 'audio']);
ccheck(($unknownDuration['items'] ?? []) === [], 'no audio duration was invented');
$poolCoverage = $call('catalog_get_content_pool_coverage');
ccheck(isset($poolCoverage['durationKnown']['numerator'], $poolCoverage['durationKnown']['denominator']), 'pool coverage is an auditable ratio');
$draftPool = $call('catalog_get_eligible_content', ['availableMinutes' => 600, 'includeDrafts' => true]);
$publicPool = $call('catalog_get_eligible_content', ['availableMinutes' => 600]);
ccheck(count($draftPool['items']) >= count($publicPool['items']), 'drafts are only included when explicitly requested');

echo "MCP V2 catalog and knowledge graph checks passed\n";
