<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/relationships-v2.php';

/*
 * Topics and semantic classification (MCP V2).
 *
 * The taxonomy is data, not fiqh: it organizes content and never issues a
 * ruling. This module ships only the topic names the owner listed in the MCP
 * V2 brief, marked "proposed"; the approved taxonomy is imported from the
 * Content Relationships project and replaces them by id.
 *
 * Arabic search folds tashkeel and letter variants for matching only. The
 * stored Arabic text is never changed.
 */

const TOPICS_SCHEMA_VERSION = 1;
const TOPICS_MAX_BATCH = 200;
const TOPICS_MAX_MAPPINGS = 500;
const TOPICS_REVIEW_STATUSES = ['proposed', 'pending', 'approved', 'rejected', 'deprecated'];

/** The only bootstrap topics: exactly the examples in the brief, marked proposed. */
function topicsBootstrap(): array
{
    return [
        ['iman', 'الإيمان', 'Faith'], ['tawhid', 'التوحيد', 'Tawhid'], ['ikhlas', 'الإخلاص', 'Sincerity'],
        ['tawbah', 'التوبة', 'Repentance'], ['sabr', 'الصبر', 'Patience'], ['shukr', 'الشكر', 'Gratitude'],
        ['tawakkul', 'التوكل', 'Reliance on Allah'], ['rahmah', 'الرحمة', 'Mercy'], ['salah', 'الصلاة', 'Prayer'],
        ['sawm', 'الصيام', 'Fasting'], ['zakah', 'الزكاة', 'Zakah'], ['hajj', 'الحج', 'Hajj'],
        ['akhlaq', 'الأخلاق', 'Character'], ['usrah', 'الأسرة', 'Family'], ['muamalat', 'المعاملات', 'Transactions'],
        ['ilm', 'طلب العلم', 'Seeking knowledge'], ['quran', 'القرآن', 'The Quran'], ['seerah', 'السيرة', 'Seerah'],
        ['sahabah', 'الصحابة', 'Companions'], ['qasas_al_anbiya', 'قصص الأنبياء', 'Prophet stories'],
        ['dua', 'الدعاء', 'Supplication'], ['dhikr', 'الذكر', 'Remembrance'], ['tazkiyah', 'تزكية النفس والآخرة', 'Purification and the Hereafter'],
    ];
}

function topicsTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    catalogTables($db);
    $db->exec('CREATE TABLE IF NOT EXISTS topics (
        id TEXT PRIMARY KEY, title_ar TEXT NOT NULL, title_en TEXT NOT NULL,
        description_ar TEXT NOT NULL DEFAULT \'\', description_en TEXT NOT NULL DEFAULT \'\',
        parent_topic_id TEXT, synonyms TEXT NOT NULL DEFAULT \'[]\', related_topics TEXT NOT NULL DEFAULT \'[]\',
        classification_rules TEXT NOT NULL DEFAULT \'[]\', revision INTEGER NOT NULL DEFAULT 1,
        review_status TEXT NOT NULL DEFAULT \'proposed\', origin TEXT NOT NULL DEFAULT \'bootstrap_examples\',
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS topics_parent ON topics(parent_topic_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS content_topic_map (
        content_type TEXT NOT NULL, original_id TEXT NOT NULL, topic_id TEXT NOT NULL,
        confidence TEXT NOT NULL DEFAULT \'\', origin TEXT NOT NULL DEFAULT \'import\', created_at INTEGER NOT NULL,
        PRIMARY KEY(content_type, original_id, topic_id)
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS content_topic_topic ON content_topic_map(topic_id)');
    // Seed only when the taxonomy has never been written: an imported, approved
    // taxonomy is never mixed with the proposed examples.
    $count = (int) $db->query('SELECT COUNT(*) FROM topics')->fetchColumn();
    if ($count === 0) {
        $now = time();
        foreach (topicsBootstrap() as [$id, $ar, $en]) {
            $db->prepare('INSERT INTO topics (id, title_ar, title_en, revision, review_status, origin, created_at, updated_at, updated_by) VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?)')
                ->execute([$id, $ar, $en, 'proposed', 'bootstrap_examples', $now, $now, 'system:bootstrap']);
        }
    }
    $done[$db] = true;
}

function topicRow(array $row): array
{
    return ['id' => (string) $row['id'], 'title' => ['ar' => (string) $row['title_ar'], 'en' => (string) $row['title_en']],
        'description' => ['ar' => (string) $row['description_ar'], 'en' => (string) $row['description_en']],
        'parentTopicId' => $row['parent_topic_id'], 'synonyms' => json_decode((string) $row['synonyms'], true) ?: [],
        'relatedTopics' => json_decode((string) $row['related_topics'], true) ?: [],
        'classificationRules' => json_decode((string) $row['classification_rules'], true) ?: [],
        'revision' => (int) $row['revision'], 'reviewStatus' => (string) $row['review_status'],
        'origin' => (string) $row['origin'], 'updatedAt' => (int) $row['updated_at'], 'updatedBy' => (string) $row['updated_by']];
}

function topicGet(PDO $db, string $id): ?array
{
    topicsTables($db);
    $row = $db->prepare('SELECT * FROM topics WHERE id = ?');
    $row->execute([$id]);
    $found = $row->fetch(PDO::FETCH_ASSOC);
    return $found === false ? null : topicRow($found);
}

function topicsList(PDO $db, array $filters = []): array
{
    topicsTables($db);
    $rows = array_map('topicRow', $db->query('SELECT * FROM topics ORDER BY title_ar')->fetchAll(PDO::FETCH_ASSOC));
    return array_values(array_filter($rows, static function (array $topic) use ($filters): bool {
        if (isset($filters['parentTopicId']) && $filters['parentTopicId'] !== '' && $topic['parentTopicId'] !== $filters['parentTopicId']) return false;
        if (isset($filters['reviewStatus']) && $filters['reviewStatus'] !== '' && $topic['reviewStatus'] !== $filters['reviewStatus']) return false;
        if (isset($filters['query']) && trim((string) $filters['query']) !== '') {
            $needle = catalogFold((string) $filters['query']);
            $haystack = catalogFold(implode(' ', array_merge([$topic['id'], $topic['title']['ar'], $topic['title']['en'],
                $topic['description']['ar'], $topic['description']['en']], $topic['synonyms'], $topic['relatedTopics'])));
            if (!str_contains($haystack, $needle)) return false;
        }
        return true;
    }));
}

function topicsChildren(PDO $db, string $id): array
{
    return topicsList($db, ['parentTopicId' => $id]);
}

function topicsRelated(PDO $db, string $id): array
{
    $topic = topicGet($db, $id);
    if ($topic === null) return [];
    $out = [];
    foreach ($topic['relatedTopics'] as $related) {
        $found = topicGet($db, (string) $related);
        if ($found !== null) $out[] = $found;
    }
    return $out;
}

function topicsContent(PDO $db, string $id, int $limit = 20, int $offset = 0): array
{
    topicsTables($db);
    $rows = $db->prepare('SELECT content_type, original_id, confidence FROM content_topic_map WHERE topic_id = ? ORDER BY content_type, original_id LIMIT ? OFFSET ?');
    $rows->execute([$id, max(1, min(50, $limit)), max(0, $offset)]);
    $items = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $result = catalogResolveOne($db, (string) $row['original_id'], (string) $row['content_type']);
        $items[] = ['contentType' => $row['content_type'], 'originalId' => $row['original_id'], 'confidence' => $row['confidence'],
            'resolved' => $result['success'], 'code' => $result['success'] ? null : $result['code'],
            'record' => $result['success'] ? catalogSummary($result['record']) : null];
    }
    return ['items' => $items];
}

function topicsCoverage(PDO $db): array
{
    topicsTables($db);
    $topics = topicsList($db);
    $counts = [];
    foreach ($db->query('SELECT topic_id, COUNT(*) AS n FROM content_topic_map GROUP BY topic_id')->fetchAll(PDO::FETCH_ASSOC) as $row) $counts[(string) $row['topic_id']] = (int) $row['n'];
    $total = 0;
    foreach ($counts as $n) $total += $n;
    $records = catalogRecords($db);
    $mappedKeys = [];
    foreach ($db->query('SELECT content_type, original_id FROM content_topic_map')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mappedKeys[$row['content_type'] . ':' . $row['original_id']] = true;
    }
    $mappedRecords = count(array_filter($records, static fn (array $r): bool => isset($mappedKeys[$r['contentType'] . ':' . $r['originalId']])));
    return ['topics' => count($topics), 'mappedContent' => $total,
        'perTopic' => array_map(static fn (array $t): array => ['id' => $t['id'], 'title' => $t['title'], 'content' => $counts[$t['id']] ?? 0], $topics),
        'coverage' => ['numerator' => $mappedRecords, 'denominator' => count($records),
            'value' => count($records) === 0 ? null : round($mappedRecords / count($records), 4),
            'calculation' => 'records with at least one topic mapping / all catalog records'],
        'calculation' => 'perTopic.content = COUNT(content_topic_map rows with topic_id); mappedContent = number of catalog records with at least one topic'];
}

/** Content with no topic mapping at all, optionally per type. */
function topicsUnclassified(PDO $db, ?string $type = null, int $limit = 50): array
{
    topicsTables($db);
    $mapped = [];
    foreach ($db->query('SELECT content_type, original_id FROM content_topic_map')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mapped[$row['content_type'] . ':' . $row['original_id']] = true;
    }
    $out = [];
    foreach (catalogRecords($db, $type !== null ? [$type] : null) as $record) {
        if (!isset($mapped[$record['contentType'] . ':' . $record['originalId']])) $out[] = catalogSummary($record);
        if (count($out) >= $limit) break;
    }
    return ['items' => $out, 'total' => count($out), 'note' => 'A record with no topic is unclassified; it does not need one by default.'];
}

function topicValidate(array $record, string $scope = 'topic'): array
{
    $errors = [];
    $id = $record['id'] ?? null;
    if (!is_string($id) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $id) !== 1) $errors[] = 'id: lowercase letters, digits, dash/underscore, max 64';
    $title = $record['title'] ?? null;
    if (!is_array($title) || !is_string($title['ar'] ?? null) || trim($title['ar']) === '') $errors[] = 'title.ar: required';
    if (!is_array($title) || !is_string($title['en'] ?? null) || trim($title['en']) === '') $errors[] = 'title.en: required';
    foreach (['synonyms', 'relatedTopics', 'classificationRules'] as $field) {
        if (isset($record[$field]) && (!is_array($record[$field]) || !array_is_list($record[$field]))) $errors[] = $field . ': list';
    }
    if (isset($record['reviewStatus']) && !in_array($record['reviewStatus'], TOPICS_REVIEW_STATUSES, true)) $errors[] = 'reviewStatus: one of ' . implode(', ', TOPICS_REVIEW_STATUSES);
    if (isset($record['description']) && (!is_array($record['description']) || !is_string($record['description']['ar'] ?? null))) $errors[] = 'description: {ar,en}';
    return $errors;
}

/** @return list<array{index:int,id:?string,outcome:string,errors:list<string>,record:array}> */
function topicsValidateBatch(PDO $db, array $payload): array
{
    topicsTables($db);
    $records = $payload['topics'] ?? null;
    if (!is_array($records) || !array_is_list($records) || $records === [] || count($records) > TOPICS_MAX_BATCH) {
        throw new InvalidArgumentException('topics: 1-' . TOPICS_MAX_BATCH . ' items');
    }
    $seen = [];
    $out = [];
    foreach ($records as $index => $record) {
        if (!is_array($record) || array_is_list($record)) { $out[] = ['index' => $index, 'id' => null, 'outcome' => 'invalid', 'errors' => ['object required'], 'record' => []]; continue; }
        $errors = topicValidate($record);
        $id = is_string($record['id'] ?? null) ? $record['id'] : null;
        if ($id !== null && isset($seen[$id])) $errors[] = 'duplicate of topics[' . $seen[$id] . ']';
        if ($id !== null) $seen[$id] ??= $index;
        if ($id !== null && isset($record['parentTopicId']) && $record['parentTopicId'] !== null) {
            if (!is_string($record['parentTopicId']) || topicGet($db, $record['parentTopicId']) === null) $errors[] = 'parentTopicId: unknown topic';
            if ($record['parentTopicId'] === $id) $errors[] = 'parentTopicId: a topic cannot be its own parent';
        }
        if ($id !== null && isset($record['relatedTopics']) && is_array($record['relatedTopics'])) {
            foreach ($record['relatedTopics'] as $related) if (!is_string($related) || topicGet($db, $related) === null) $errors[] = 'relatedTopics: unknown topic ' . (is_string($related) ? $related : '?');
        }
        $existing = $id !== null ? topicGet($db, $id) : null;
        $expected = $record['expectedRevision'] ?? null;
        if ($existing !== null && is_int($expected) && $expected !== $existing['revision']) $errors[] = 'expectedRevision: the topic is at revision ' . $existing['revision'];
        $outcome = 'created';
        if ($existing !== null) {
            $same = topicComparable($record) === topicComparable($existing);
            if ($same) $outcome = 'unchanged';
            elseif (!is_int($expected) && ($existing['origin'] ?? '') === 'bootstrap_examples') $outcome = 'updated';
            elseif (!is_int($expected)) {
                $errors[] = 'expectedRevision: required to change an existing topic (current revision ' . $existing['revision'] . ')';
                $outcome = 'invalid';
            } elseif ($expected !== $existing['revision']) $outcome = 'conflict';
            else $outcome = 'updated';
        }
        if ($errors !== []) $outcome = 'invalid';
        $out[] = ['index' => $index, 'id' => $id, 'outcome' => $outcome, 'errors' => $errors, 'record' => $record, 'currentRevision' => $existing['revision'] ?? null];
    }
    return $out;
}

/** The fields whose change requires a revision. */
function topicComparable(array $record): array
{
    $out = ['title' => catalogBilingual($record['title'] ?? null),
        'description' => catalogBilingual($record['description'] ?? null),
        'parentTopicId' => $record['parentTopicId'] ?? null,
        'synonyms' => $record['synonyms'] ?? [], 'relatedTopics' => $record['relatedTopics'] ?? [],
        'classificationRules' => $record['classificationRules'] ?? [], 'reviewStatus' => $record['reviewStatus'] ?? 'proposed'];
    if (isset($out['title']['ar'])) $out['title']['ar'] = trim((string) $out['title']['ar']);
    if (isset($out['title']['en'])) $out['title']['en'] = trim((string) $out['title']['en']);
    return $out;
}

function topicsCommit(PDO $db, array $payload, string $actor, bool $atomic = true): array
{
    $results = topicsValidateBatch($db, $payload);
    $invalid = array_values(array_filter($results, static fn (array $r): bool => $r['errors'] !== []));
    if ($invalid !== []) throw new InvalidArgumentException('The topic batch is not valid; nothing was saved.');
    if ($atomic) $db->exec('BEGIN IMMEDIATE');
    try {
        $created = 0; $updated = 0; $unchanged = 0;
        foreach ($results as $result) {
            if ($result['outcome'] === 'unchanged') { $unchanged++; continue; }
            $record = $result['record'];
            $id = (string) $record['id'];
            $existing = topicGet($db, $id);
            $revision = $existing === null ? 1 : $existing['revision'] + 1;
            $title = $record['title']; $description = $record['description'] ?? ['ar' => '', 'en' => ''];
            $db->prepare('INSERT INTO topics (id, title_ar, title_en, description_ar, description_en, parent_topic_id, synonyms, related_topics,
                classification_rules, revision, review_status, origin, created_at, updated_at, updated_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(id) DO UPDATE SET title_ar = excluded.title_ar, title_en = excluded.title_en,
                    description_ar = excluded.description_ar, description_en = excluded.description_en,
                    parent_topic_id = excluded.parent_topic_id, synonyms = excluded.synonyms, related_topics = excluded.related_topics,
                    classification_rules = excluded.classification_rules, revision = excluded.revision,
                    review_status = excluded.review_status, updated_at = excluded.updated_at, updated_by = excluded.updated_by')
                ->execute([$id, trim((string) $title['ar']), trim((string) $title['en']), (string) ($description['ar'] ?? ''), (string) ($description['en'] ?? ''),
                    $record['parentTopicId'] ?? null, catalogJson($record['synonyms'] ?? []), catalogJson($record['relatedTopics'] ?? []),
                    catalogJson($record['classificationRules'] ?? []), $revision, $record['reviewStatus'] ?? 'proposed',
                    $record['origin'] ?? 'import', $existing['updatedAt'] ?? time(), time(), $actor]);
            if ($existing === null) $created++; else $updated++;
        }
        if ($atomic) $db->exec('COMMIT');
    } catch (Throwable $error) {
        if ($atomic) catalogRollback($db);
        throw $error;
    }
    return ['success' => true, 'saved' => true, 'created' => $created, 'updated' => $updated, 'unchanged' => $unchanged,
        'note' => 'Topics saved. Review status is not a scholarly approval unless it is explicitly approved.'];
}

function topicMappingsValidateBatch(PDO $db, array $payload): array
{
    $mappings = $payload['mappings'] ?? null;
    if (!is_array($mappings) || !array_is_list($mappings) || $mappings === [] || count($mappings) > TOPICS_MAX_MAPPINGS) {
        throw new InvalidArgumentException('mappings: 1-' . TOPICS_MAX_MAPPINGS . ' items');
    }
    $out = [];
    foreach ($mappings as $index => $mapping) {
        $errors = [];
        if (!is_array($mapping) || array_is_list($mapping)) { $out[] = ['index' => $index, 'outcome' => 'invalid', 'errors' => ['object required']]; continue; }
        $type = $mapping['contentType'] ?? null; $id = $mapping['originalId'] ?? null; $topic = $mapping['topicId'] ?? null;
        if (!is_string($type) || catalogType($type) === null) $errors[] = 'contentType: unsupported';
        if (!is_string($id) || $id === '') $errors[] = 'originalId: required';
        if (!is_string($topic) || topicGet($db, $topic) === null) $errors[] = 'topicId: unknown topic';
        if ($errors === [] && !catalogResolveOne($db, $id, $type)['success']) $errors[] = 'content: not found in the catalog';
        $out[] = ['index' => $index, 'outcome' => $errors === [] ? 'mapped' : 'invalid', 'errors' => $errors, 'mapping' => $mapping];
    }
    return $out;
}

function topicMappingsCommit(PDO $db, array $payload, string $actor, bool $atomic = true): array
{
    $results = topicMappingsValidateBatch($db, $payload);
    if (array_filter($results, static fn (array $r): bool => $r['errors'] !== []) !== []) {
        throw new InvalidArgumentException('The mapping batch is not valid; nothing was saved.');
    }
    if ($atomic) $db->exec('BEGIN IMMEDIATE');
    try {
        $saved = 0;
        foreach ($results as $result) {
            $mapping = $result['mapping'];
            $db->prepare('INSERT INTO content_topic_map (content_type, original_id, topic_id, confidence, origin, created_at) VALUES (?, ?, ?, ?, ?, ?)
                ON CONFLICT(content_type, original_id, topic_id) DO UPDATE SET confidence = excluded.confidence, origin = excluded.origin')
                ->execute([$mapping['contentType'], $mapping['originalId'], $mapping['topicId'], (string) ($mapping['confidence'] ?? ''),
                    (string) ($mapping['origin'] ?? 'import'), time()]);
            $saved++;
        }
        if ($atomic) $db->exec('COMMIT');
    } catch (Throwable $error) {
        if ($atomic) catalogRollback($db);
        throw $error;
    }
    return ['success' => true, 'saved' => true, 'mapped' => $saved];
}

/** A human review decision on a topic. MCP has no equivalent tool. */
function topicSetReview(PDO $db, string $id, string $status, string $actor): array
{
    topicsTables($db);
    if (!in_array($status, ['approved', 'rejected', 'deprecated'], true)) {
        throw new InvalidArgumentException('review status must be approved, rejected or deprecated');
    }
    $topic = topicGet($db, $id);
    if ($topic === null) throw new InvalidArgumentException('topic not found');
    $db->prepare('UPDATE topics SET review_status = ?, revision = revision + 1, updated_at = ?, updated_by = ? WHERE id = ?')
        ->execute([$status, time(), $actor, $id]);
    if (function_exists('audit')) audit($db, $actor, 'topic_review_' . $status, 'topics', $id);
    return ['id' => $id, 'status' => $status, 'revision' => $topic['revision'] + 1];
}

function topicsDuplicates(PDO $db): array
{
    $topics = topicsList($db);
    $groups = [];
    foreach ($topics as $topic) {
        foreach (array_merge([$topic['title']['ar'], $topic['title']['en']], $topic['synonyms']) as $label) {
            if (!is_string($label) || trim($label) === '') continue;
            $groups[catalogFold($label)][] = $topic['id'];
        }
    }
    $out = [];
    foreach ($groups as $label => $ids) {
        $ids = array_values(array_unique($ids));
        if (count($ids) > 1) $out[] = ['label' => $label, 'topics' => $ids];
    }
    return $out;
}

function topicsExport(PDO $db): array
{
    topicsTables($db);
    return ['schemaVersion' => TOPICS_SCHEMA_VERSION, 'topics' => topicsList($db),
        'mappings' => array_map(static fn (array $r): array => ['contentType' => $r['content_type'], 'originalId' => $r['original_id'],
            'topicId' => $r['topic_id'], 'confidence' => $r['confidence'], 'origin' => $r['origin']],
            $db->query('SELECT * FROM content_topic_map ORDER BY topic_id, content_type, original_id')->fetchAll(PDO::FETCH_ASSOC))];
}
