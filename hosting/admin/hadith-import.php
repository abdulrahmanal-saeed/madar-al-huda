<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-storage.php';

/*
 * Bulk import and export of hadith records (JSON, CSV, ZIP).
 *
 * Import only ever writes DRAFTS. A preview runs the real write path inside
 * a savepoint and rolls back; a commit must present the preview's token, so
 * what is saved is exactly what was shown. Import can be repeated: records
 * are matched by stable id, and unchanged content saves nothing.
 */

const HADITH_IMPORT_KINDS = ['hadith', 'book', 'chapter', 'topic'];
const HADITH_IMPORT_MAX_ITEMS = 200;
const HADITH_IMPORT_MAX_BYTES = 4 * 1024 * 1024;

function hadithImportContract(): array
{
    return [
        'schemaVersion' => 1,
        'maxItems' => HADITH_IMPORT_MAX_ITEMS,
        'kinds' => HADITH_IMPORT_KINDS,
        'operations' => ['create' => 'expectedRevision must be 0 (or omitted)', 'update' => 'needs the exact latest revision',
            'upsert' => 'creates, or updates by stable id; expectedRevision optional, checked when given; identical content saves nothing'],
        'envelope' => ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'expectedRevision' => 0, 'record' => '{…}']]],
        'hadithFields' => ['stableId (namespace:id)', 'legacyId', 'title{ar,en}', 'text{ar,en}', 'intro', 'narrator{id,ar,en}', 'isnad',
            'explanation', 'editorNote', 'takhrij', 'sources{text,translation,explanation}', 'sourceVersion', 'references[]',
            'gradings[{grade, scholar, reference, notes, reviewedAt, sourceId}]', 'benefits[]', 'words[]', 'topics[ids]',
            'entries[{bookId, chapterId, number, order, edition, text}]'],
        'bookFields' => ['id', 'slug', 'title', 'author', 'description', 'edition', 'coverUrl', 'sortOrder', 'expectedCount', 'visibility'],
        'chapterFields' => ['id', 'bookId', 'parentId', 'title', 'description', 'intro', 'sortOrder'],
        'topicFields' => ['id', 'parentId', 'title', 'sortOrder'],
        'rules' => [
            'Drafts only. Review, approval and publication are separate human steps in the dashboard.',
            'Never invent hadith text, numbers, takhrij or gradings. Leave a field empty when the source does not give it.',
            'Imported wording from a source that forbids modification is kept verbatim; it can change only by importing the source\'s newer sourceVersion.',
            'A hadith may appear in several books through entries; each entry keeps that book\'s own number and wording. Similar wording is never merged.',
            'Sources and licences are managed by the owner in the dashboard; reference them by id in sources.* and sourceId.',
        ],
    ];
}

/** @return list<array{kind: string, operation: string, expectedRevision: ?int, record: array}> */
function hadithImportItems(array $payload): array
{
    if (array_diff(array_keys($payload), ['schemaVersion', 'items']) !== [] || ($payload['schemaVersion'] ?? null) !== 1
        || !is_array($payload['items'] ?? null) || !array_is_list($payload['items'])
        || count($payload['items']) < 1 || count($payload['items']) > HADITH_IMPORT_MAX_ITEMS
        || strlen(hadithJson($payload)) > HADITH_IMPORT_MAX_BYTES) {
        throw new InvalidArgumentException('Invalid import envelope (schemaVersion 1, 1–' . HADITH_IMPORT_MAX_ITEMS . ' items, max 4 MiB)');
    }
    $items = [];
    $seen = [];
    foreach ($payload['items'] as $i => $row) {
        $where = 'item ' . ($i + 1);
        if (!is_array($row) || array_diff(array_keys($row), ['kind', 'operation', 'expectedRevision', 'record']) !== []
            || !in_array($row['kind'] ?? '', HADITH_IMPORT_KINDS, true) || !is_array($row['record'] ?? null)
            || !in_array($row['operation'] ?? '', ['create', 'update', 'upsert'], true)) {
            throw new InvalidArgumentException('Invalid ' . $where . ' (kind, operation and record are required; sources are not importable)');
        }
        $expected = $row['expectedRevision'] ?? null;
        if ($expected !== null && (!is_int($expected) || $expected < 0)) throw new InvalidArgumentException('Invalid expectedRevision at ' . $where);
        if ($row['operation'] === 'create' && ($expected ?? 0) !== 0) throw new InvalidArgumentException('create needs expectedRevision 0 at ' . $where);
        if ($row['operation'] === 'update' && ($expected === null || $expected < 1)) {
            throw new InvalidArgumentException('update needs the exact latest revision at ' . $where);
        }
        $id = hadithItemId($row['kind'], $row['record']);
        if ($id === null || !hadithIdValid($row['kind'], $id)) throw new InvalidArgumentException('Missing or invalid id at ' . $where);
        if (isset($seen[$row['kind'] . "\0" . $id])) throw new InvalidArgumentException('Duplicate ' . $row['kind'] . ' "' . $id . '" in the batch');
        $seen[$row['kind'] . "\0" . $id] = true;
        $items[] = ['kind' => $row['kind'], 'operation' => $row['operation'], 'expectedRevision' => $expected, 'record' => $row['record']];
    }
    return $items;
}

/**
 * Previews ([$confirmation] null) or commits one batch. Both run the real
 * write path; a preview rolls back. The token binds a commit to the batch,
 * the actor and the results the preview showed.
 */
function hadithImportRun(PDO $db, array $payload, string $actor, ?string $confirmation = null): array
{
    $items = hadithImportItems($payload);
    if (trim($actor) === '' || ($confirmation !== null && preg_match('/^[a-f0-9]{64}$/D', $confirmation) !== 1)) {
        throw new InvalidArgumentException('Invalid import actor or confirmation');
    }
    return hadithTx($db, function () use ($db, $items, $payload, $actor, $confirmation): array {
        $results = [];
        foreach ($items as $i => $row) {
            $kind = $row['kind'];
            $id = (string) hadithItemId($kind, $row['record']);
            $result = ['kind' => $kind, 'id' => $id, 'operation' => $row['operation'], 'status' => 'error', 'revision' => null,
                'errors' => [], 'warnings' => []];
            try {
                $existing = hadithItem($db, $kind, $id);
                $expected = $row['expectedRevision'];
                if ($row['operation'] === 'upsert') {
                    $expected = $existing === null ? 0 : ($expected ?? (int) $existing['revision']);
                } elseif ($row['operation'] === 'create') {
                    $expected = 0;
                }
                $newVersion = false;
                if ($kind === 'hadith' && $existing !== null) {
                    $old = hadithLatestBody($db, 'hadith', $id);
                    $incoming = (string) ($row['record']['sourceVersion'] ?? '');
                    $newVersion = $incoming !== '' && $incoming !== ($old['sourceVersion'] ?? '');
                }
                $record = $row['record'];
                if ($kind === 'hadith' && $existing !== null && $row['operation'] !== 'create') {
                    // An import adds or updates the links of the books it names and never drops a link to another book:
                    // a hadith already in Nawawi's Forty stays there when another collection imports it.
                    $record['entries'] = hadithMergeEntries(hadithLatestBody($db, 'hadith', $id) ?? [], $record['entries'] ?? []);
                }
                $saved = hadithSave($db, $kind, $record, (int) $expected, $actor, ['newSourceVersion' => $newVersion]);
                $result['status'] = !$saved['changed'] ? 'unchanged' : ($saved['created'] ? 'created' : 'updated');
                $result['revision'] = $saved['revision'];
                if ($kind === 'hadith') {
                    $key = hadithItem($db, 'hadith', $id)['text_key'] ?? null;
                    if ($key !== null) {
                        $twin = $db->prepare("SELECT id FROM hadith_items WHERE kind='hadith' AND text_key = ? AND id <> ? LIMIT 3");
                        $twin->execute([$key, $id]);
                        foreach ($twin->fetchAll(PDO::FETCH_COLUMN) as $other) {
                            $result['warnings'][] = 'same Arabic wording as ' . $other . ' (kept separate: different narrations are never merged automatically)';
                        }
                    }
                    foreach (hadithValidateEntryCoverage($db, $row['record']) as $warning) $result['warnings'][] = $warning;
                }
            } catch (RuntimeException $conflict) {
                $result['errors'][] = $conflict->getMessage();
                $result['status'] = 'conflict';
            } catch (InvalidArgumentException $invalid) {
                $result['errors'][] = $invalid->getMessage();
            }
            $results[] = $result;
        }
        $failed = array_filter($results, static fn (array $r): bool => $r['errors'] !== []);
        $token = hadithHash(['actor' => $actor, 'payload' => $payload, 'results' => $results]);
        if ($confirmation === null) {
            throw new HadithRollback(['saved' => false, 'published' => false, 'confirmation' => $failed === [] ? $token : null,
                'errors' => count($failed), 'results' => $results, 'summary' => hadithImportSummary($results)]);
        }
        if ($failed !== []) throw new InvalidArgumentException('The batch has errors; nothing was saved');
        if (!hash_equals($token, $confirmation)) throw new InvalidArgumentException('The preview is stale; preview the batch again');
        return ['saved' => true, 'published' => false, 'confirmation' => null, 'errors' => 0, 'results' => $results,
            'summary' => hadithImportSummary($results)];
    });
}

/**
 * Entries after an import: the incoming entries of the books it names, and every existing entry of a book it
 * does not mention. Existing order is kept, so repeating an import gives identical content ("unchanged").
 *
 * @param array<string, mixed> $old the latest body of the hadith
 * @param list<array<string, mixed>> $incoming
 * @return list<array<string, mixed>>
 */
function hadithMergeEntries(array $old, array $incoming): array
{
    $byBook = [];
    foreach ($incoming as $entry) $byBook[(string) ($entry['bookId'] ?? '')][] = $entry;
    $merged = [];
    $emitted = [];
    foreach ($old['entries'] ?? [] as $entry) {
        $book = (string) ($entry['bookId'] ?? '');
        if (!isset($byBook[$book])) {
            $merged[] = $entry;
        } elseif (!isset($emitted[$book])) {
            foreach ($byBook[$book] as $replacement) $merged[] = $replacement;
            $emitted[$book] = true;
        }
    }
    foreach ($byBook as $book => $entries) {
        if (!isset($emitted[$book])) foreach ($entries as $entry) $merged[] = $entry;
    }
    return $merged;
}

function hadithImportSummary(array $results): array
{
    $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflict' => 0, 'error' => 0];
    foreach ($results as $result) $summary[$result['status']]++;
    return $summary;
}

/** Warnings that do not block a draft but will block publication. */
function hadithValidateEntryCoverage(PDO $db, array $record): array
{
    $warnings = [];
    foreach ($record['entries'] ?? [] as $entry) {
        if (hadithItem($db, 'book', (string) ($entry['bookId'] ?? '')) === null) {
            $warnings[] = 'book "' . $entry['bookId'] . '" does not exist yet (import or create it before publishing)';
        }
    }
    foreach ($record['sources'] ?? [] as $key => $sourceId) {
        if ($sourceId !== null && hadithItem($db, 'source', (string) $sourceId) === null) {
            $warnings[] = 'source "' . $sourceId . '" (sources.' . $key . ') is not registered';
        }
    }
    return $warnings;
}

/** Parses an uploaded file or pasted text into an import payload. */
function hadithParseImport(string $content, string $format): array
{
    if ($content === '' || strlen($content) > HADITH_IMPORT_MAX_BYTES * 2) throw new InvalidArgumentException('Empty or oversized import file');
    return match ($format) {
        'json' => hadithParseJson($content),
        'csv' => hadithCsvPayload($content),
        'zip' => hadithParseZip($content),
        default => throw new InvalidArgumentException('Unknown import format'),
    };
}

function hadithParseJson(string $content): array
{
    try {
        $value = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Invalid JSON');
    }
    if (!is_array($value)) throw new InvalidArgumentException('JSON must be an object');
    return $value;
}

const HADITH_CSV_COLUMNS = ['stableId', 'legacyId', 'bookId', 'number', 'order', 'edition', 'chapterId', 'title_ar', 'title_en',
    'text_ar', 'text_en', 'narrator_ar', 'narrator_en', 'explanation_ar', 'explanation_en', 'takhrij_ar', 'takhrij_en',
    'grade_ar', 'grade_en', 'grader_ar', 'grader_en', 'textSource', 'translationSource', 'explanationSource',
    'sourceVersion', 'reference_book_ar', 'reference_book_en', 'reference_number', 'topics'];

/** One row per hadith per book; rows of the same stableId merge their entries. Always upsert drafts. */
function hadithCsvPayload(string $csv): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $csv);
    rewind($stream);
    $header = fgetcsv($stream, 0, ',', '"', '');
    if (!is_array($header) || !in_array('stableId', $header, true) || array_diff($header, HADITH_CSV_COLUMNS) !== []
        || count($header) !== count(array_unique($header))) {
        throw new InvalidArgumentException('CSV header must use only: ' . implode(', ', HADITH_CSV_COLUMNS) . ' (stableId required)');
    }
    $records = [];
    $line = 1;
    while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
        $line++;
        if ($row === [null]) continue;
        if (count($row) !== count($header)) throw new InvalidArgumentException('CSV line ' . $line . ': wrong number of columns');
        $cell = array_combine($header, $row);
        $id = trim($cell['stableId']);
        if ($id === '') throw new InvalidArgumentException('CSV line ' . $line . ': stableId required');
        $pair = static fn (string $key): array => ['ar' => $cell[$key . '_ar'] ?? '', 'en' => $cell[$key . '_en'] ?? ''];
        $record = $records[$id] ?? ['stableId' => $id];
        $record['legacyId'] = ($cell['legacyId'] ?? '') !== '' ? $cell['legacyId'] : ($record['legacyId'] ?? null);
        foreach (['title', 'text', 'explanation', 'takhrij'] as $key) {
            $value = $pair($key);
            if ($value['ar'] !== '' || $value['en'] !== '' || !isset($record[$key])) $record[$key] = $value;
        }
        $narrator = $pair('narrator');
        if ($narrator['ar'] !== '' || $narrator['en'] !== '') $record['narrator'] = $narrator;
        $sources = $record['sources'] ?? [];
        foreach (['text' => 'textSource', 'translation' => 'translationSource', 'explanation' => 'explanationSource'] as $to => $from) {
            if (($cell[$from] ?? '') !== '') $sources[$to] = $cell[$from];
        }
        if ($sources !== []) $record['sources'] = $sources;
        if (($cell['sourceVersion'] ?? '') !== '') $record['sourceVersion'] = $cell['sourceVersion'];
        if (($cell['grade_ar'] ?? '') !== '' || ($cell['grade_en'] ?? '') !== '') {
            $grading = ['grade' => $pair('grade'), 'scholar' => $pair('grader')];
            if (!in_array($grading, $record['gradings'] ?? [], true)) $record['gradings'][] = $grading;
        }
        if (($cell['reference_number'] ?? '') !== '' || ($cell['reference_book_ar'] ?? '') !== '' || ($cell['reference_book_en'] ?? '') !== '') {
            $ref = ['book' => $pair('reference_book'), 'number' => $cell['reference_number'] ?? ''];
            if (!in_array($ref, $record['references'] ?? [], true)) $record['references'][] = $ref;
        }
        if (($cell['topics'] ?? '') !== '') {
            $record['topics'] = array_values(array_unique([...($record['topics'] ?? []), ...array_map('trim', explode(';', $cell['topics']))]));
        }
        if (($cell['bookId'] ?? '') !== '' || ($cell['number'] ?? '') !== '') {
            $record['entries'][] = ['bookId' => $cell['bookId'] ?? '', 'chapterId' => ($cell['chapterId'] ?? '') !== '' ? $cell['chapterId'] : null,
                'number' => $cell['number'] ?? '', 'order' => (int) ($cell['order'] ?? 0), 'edition' => $cell['edition'] ?? ''];
        }
        $records[$id] = $record;
    }
    fclose($stream);
    if ($records === []) throw new InvalidArgumentException('The CSV has no rows');
    return ['schemaVersion' => 1, 'items' => array_map(static fn (array $record): array => [
        'kind' => 'hadith', 'operation' => 'upsert', 'record' => $record], array_values($records))];
}

/**
 * A ZIP data package: `payload.json` (a full import envelope), or any of
 * `topics.json`, `books.json`, `chapters.json` (lists of records) and
 * `hadiths.json` / `hadiths.csv`. Read in memory; nothing is extracted to disk.
 */
function hadithParseZip(string $bytes): array
{
    if (!class_exists(ZipArchive::class)) throw new InvalidArgumentException('ZIP is not available on this server');
    $path = tempnam(sys_get_temp_dir(), 'hadith');
    if ($path === false) throw new RuntimeException('Cannot read the file');
    try {
        file_put_contents($path, $bytes);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('Invalid ZIP file');
        if ($zip->numFiles < 1 || $zip->numFiles > 8) throw new InvalidArgumentException('A data package holds 1–8 files');
        $files = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) ($stat['name'] ?? '');
            if (!in_array($name, ['payload.json', 'topics.json', 'books.json', 'chapters.json', 'hadiths.json', 'hadiths.csv'], true)) {
                throw new InvalidArgumentException('Unexpected file in the package: ' . mb_substr($name, 0, 60));
            }
            $total += (int) $stat['size'];
            if ((int) $stat['size'] > HADITH_IMPORT_MAX_BYTES || $total > HADITH_IMPORT_MAX_BYTES * 2) {
                throw new InvalidArgumentException('The package is too large');
            }
            $files[$name] = (string) $zip->getFromIndex($i, HADITH_IMPORT_MAX_BYTES + 1);
        }
        $zip->close();
    } finally {
        @unlink($path);
    }
    if (isset($files['payload.json'])) return hadithParseJson($files['payload.json']);
    $items = [];
    foreach (['topic' => 'topics.json', 'book' => 'books.json', 'chapter' => 'chapters.json', 'hadith' => 'hadiths.json'] as $kind => $name) {
        if (!isset($files[$name])) continue;
        $list = hadithParseJson($files[$name]);
        if (!array_is_list($list)) throw new InvalidArgumentException($name . ' must be a list of records');
        foreach ($list as $record) {
            $items[] = ['kind' => $kind, 'operation' => 'upsert', 'record' => $record];
        }
    }
    if (isset($files['hadiths.csv'])) array_push($items, ...hadithCsvPayload($files['hadiths.csv'])['items']);
    return ['schemaVersion' => 1, 'items' => $items];
}

/** Latest records as a round-trippable import envelope. */
function hadithExportDrafts(PDO $db, string $kind = 'hadith', int $limit = 50, int $offset = 0): array
{
    if (!in_array($kind, HADITH_IMPORT_KINDS, true)) throw new InvalidArgumentException('Unknown kind');
    $page = hadithList($db, $kind, [], $limit, $offset);
    $items = [];
    foreach ($page['rows'] as $row) {
        $items[] = ['kind' => $kind, 'operation' => 'update', 'expectedRevision' => (int) $row['revision'],
            'record' => hadithRevisionBody($db, $kind, $row['id'], (int) $row['revision'])];
    }
    return ['schemaVersion' => 1, 'items' => $items, 'total' => $page['total'], 'offset' => $offset];
}

/** Hadith entries as CSV, one row per book entry, matching the import columns. */
function hadithExportCsv(PDO $db, int $limit = 200, int $offset = 0): string
{
    $out = fopen('php://memory', 'w+');
    fputcsv($out, HADITH_CSV_COLUMNS, ',', '"', '');
    foreach (hadithList($db, 'hadith', [], $limit, $offset)['rows'] as $row) {
        $h = hadithRevisionBody($db, 'hadith', $row['id'], (int) $row['revision']);
        $grading = $h['gradings'][0] ?? null;
        $ref = $h['references'][0] ?? null;
        foreach ($h['entries'] ?: [null] as $entry) {
            fputcsv($out, [$h['stableId'], $h['legacyId'] ?? '', $entry['bookId'] ?? '', $entry['number'] ?? '', $entry['order'] ?? '',
                $entry['edition'] ?? '', $entry['chapterId'] ?? '', $h['title']['ar'], $h['title']['en'], $h['text']['ar'], $h['text']['en'],
                $h['narrator']['ar'], $h['narrator']['en'], $h['explanation']['ar'], $h['explanation']['en'], $h['takhrij']['ar'], $h['takhrij']['en'],
                $grading['grade']['ar'] ?? '', $grading['grade']['en'] ?? '', $grading['scholar']['ar'] ?? '', $grading['scholar']['en'] ?? '',
                $h['sources']['text'] ?? '', $h['sources']['translation'] ?? '', $h['sources']['explanation'] ?? '', $h['sourceVersion'],
                $ref['book']['ar'] ?? '', $ref['book']['en'] ?? '', $ref['number'] ?? '', implode(';', $h['topics'])], ',', '"', '');
        }
    }
    rewind($out);
    $csv = (string) stream_get_contents($out);
    fclose($out);
    return $csv;
}
