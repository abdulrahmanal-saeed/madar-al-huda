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

require_once __DIR__ . '/hadith-merge.php';

const HADITH_IMPORT_KINDS = ['hadith', 'book', 'chapter', 'topic', 'relationship'];
const HADITH_IMPORT_MAX_ITEMS = 200;
const HADITH_IMPORT_MAX_BYTES = 4 * 1024 * 1024;

function hadithImportContract(): array
{
    return [
        'schemaVersion' => 1,
        'maxItems' => HADITH_IMPORT_MAX_ITEMS,
        'kinds' => HADITH_IMPORT_KINDS,
        'operations' => ['create' => 'expectedRevision must be 0 (or omitted)', 'update' => 'needs the exact latest revision',
            'upsert' => 'additive source import by stable ID; identical content saves nothing',
            'patch' => 'update the exact revision with only the supplied fields; bilingual members merge and supplied lists replace'],
        'envelope' => ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'expectedRevision' => 0, 'record' => '{…}']]],
        'hadithFields' => ['stableId (namespace:id)', 'legacyId', 'title{ar,en}', 'text{ar,en}', 'intro', 'narrator{id,ar,en}', 'isnad',
            'explanation', 'editorNote', 'takhrij', 'sources{text,translation,explanation}', 'sourceVersion', 'references[]',
            'gradings[{grade, scholar, reference, notes, reviewedAt, sourceId}]', 'benefits[]', 'words[]', 'topics[ids]',
            'entries[{bookId, chapterId, number, order, edition, text}]'],
        'editorialMetadata' => [
            'fields' => HADITH_EDITORIAL_FIELDS,
            'workflow' => 'Send structured fields directly with create or patch. Registered source references are required. Declare authorship for enrichment.',
            'notes' => 'editorNote remains an independent bilingual revision field with the import behavior below.',
        ],
        'bookFields' => ['id', 'slug', 'title', 'author', 'description', 'edition', 'coverUrl', 'sortOrder', 'expectedCount', 'visibility'],
        'chapterFields' => ['id', 'bookId', 'parentId', 'title', 'description', 'intro', 'sortOrder', 'quranRefs[{surah, from, to}]'],
        'topicFields' => ['id', 'parentId', 'title', 'sortOrder'],
        'relationshipFields' => ['id (rel-<24 hex>, derived from hadith, target and relation type; the relationship tools fill it in)', 'sourceHadithId', 'targetType', 'targetId', 'relationType', 'description{ar,en}', 'evidence[{sourceId, reference, note}]'],
        'rules' => [
            'Preview then commit to save actual drafts. Only a signed-in dashboard publisher can publish.',
            'Never invent hadith text, numbers, takhrij or gradings. Leave a field empty when the source does not give it.',
            'Imported wording from a source that forbids modification is kept verbatim; it can change only by importing the source\'s newer sourceVersion.',
            'A hadith may appear in several books through entries; each entry keeps that book\'s own number and wording. Similar wording is never merged.',
            'Relationships (kind relationship) link a hadith to a verse, tafsir, fiqh issue, adhkar, article, lesson, quiz, name of Allah, seerah episode, companion story or another hadith. They need evidence, are saved as drafts only, and a target must exist. Never link records because their wording is similar.',
            'Sources and licences are managed by the owner in the dashboard; reference them by id in sources.* and sourceId.',
            'Editorial notes (editorNote.ar / editorNote.en): an explicit update, with expectedRevision, fills an EMPTY note only; a stored note is never replaced or deleted, and a general upsert never writes one. What is not applied is listed in the preview (warnings, ignored), never reported as plain unchanged.',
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
        if (!is_array($row) || array_diff(array_keys($row), ['kind', 'operation', 'expectedRevision', 'record', 'removeEntries']) !== []
            || !in_array($row['kind'] ?? '', HADITH_IMPORT_KINDS, true) || !is_array($row['record'] ?? null)
            || !in_array($row['operation'] ?? '', ['create', 'update', 'upsert', 'patch'], true)) {
            throw new InvalidArgumentException('Invalid ' . $where . ' (kind, operation and record are required; sources are not importable)');
        }
        if ($row['kind'] === 'hadith' && hadithEditorialFields($row['record']) !== []
            && !in_array($row['operation'], ['create', 'patch'], true)) {
            throw new InvalidArgumentException('Use create or a revision-bound patch for structured enrichment');
        }
        $expected = $row['expectedRevision'] ?? null;
        if ($expected !== null && (!is_int($expected) || $expected < 0)) throw new InvalidArgumentException('Invalid expectedRevision at ' . $where);
        if ($row['operation'] === 'create' && ($expected ?? 0) !== 0) throw new InvalidArgumentException('create needs expectedRevision 0 at ' . $where);
        if (in_array($row['operation'], ['update', 'patch'], true) && ($expected === null || $expected < 1)) {
            throw new InvalidArgumentException('update needs the exact latest revision at ' . $where);
        }
        $removals = $row['removeEntries'] ?? [];
        if ($removals !== []) {
            if ($row['kind'] !== 'hadith' || $row['operation'] !== 'update' || !is_array($removals) || !array_is_list($removals)
                || count($removals) > 50) {
                throw new InvalidArgumentException('removeEntries is only for a hadith with operation "update" (at most 50) at ' . $where);
            }
            foreach ($removals as $removal) {
                if (!is_array($removal) || array_diff(array_keys($removal), ['bookId', 'edition', 'number']) !== []
                    || !hadithId($removal['bookId'] ?? null) || trim((string) ($removal['number'] ?? '')) === '') {
                    throw new InvalidArgumentException('Invalid removeEntries at ' . $where . ' (bookId, edition, number)');
                }
            }
        }
        $id = hadithItemId($row['kind'], $row['record']);
        if ($id === null || !hadithIdValid($row['kind'], $id)) throw new InvalidArgumentException('Missing or invalid id at ' . $where);
        if (isset($seen[$row['kind'] . "\0" . $id])) throw new InvalidArgumentException('Duplicate ' . $row['kind'] . ' "' . $id . '" in the batch');
        $seen[$row['kind'] . "\0" . $id] = true;
        $items[] = ['kind' => $row['kind'], 'operation' => $row['operation'], 'expectedRevision' => $expected, 'record' => $row['record'],
            'removeEntries' => $removals];
    }
    return $items;
}

/**
 * Previews ([$confirmation] null) or commits one batch. Both run the real
 * write path; a preview rolls back. The token binds a commit to the batch,
 * the actor and the results the preview showed.
 */
function hadithImportRun(PDO $db, array $payload, string $actor, ?string $confirmation = null, array $options = []): array
{
    $items = hadithImportItems($payload);
    if (trim($actor) === '' || ($confirmation !== null && preg_match('/^[a-f0-9]{64}$/D', $confirmation) !== 1)) {
        throw new InvalidArgumentException('Invalid import actor or confirmation');
    }
    $allowRemovals = (bool) ($options['allowRemovals'] ?? false);
    return hadithTx($db, function () use ($db, $items, $payload, $actor, $confirmation, $allowRemovals): array {
        $results = [];
        foreach ($items as $i => $row) {
            $kind = $row['kind'];
            $id = (string) hadithItemId($kind, $row['record']);
            $result = ['kind' => $kind, 'id' => $id, 'operation' => $row['operation'], 'status' => 'error', 'revision' => null,
                'errors' => [], 'warnings' => [], 'conflicts' => []];
            try {
                $existing = hadithItem($db, $kind, $id);
                $expected = $row['expectedRevision'];
                if ($row['operation'] === 'upsert') {
                    $expected = $existing === null ? 0 : ($expected ?? (int) $existing['revision']);
                } elseif ($row['operation'] === 'create') {
                    $expected = 0;
                }
                $record = $row['record'];
                $newVersion = false;
                // A chapter id belongs to ONE book: a book importing a chapter with an id another book already uses would silently move the
                // other book's chapter (and every hadith filed in it). Chapter ids must carry their book (for example "<book>-k1").
                if ($row['operation'] === 'patch') {
                    $old = hadithLatestBody($db, $kind, $id) ?? throw new InvalidArgumentException('Cannot patch a missing record');
                    if ($kind === 'hadith') {
                        // Entry/edition changes and source version upgrades use the existing source-import path.
                        if (array_intersect_key($record, array_flip(['legacyId', 'entries', 'sourceVersion', 'text'])) !== []) {
                            throw new InvalidArgumentException('Use source import for original wording, version and collection entries');
                        }
                    }
                    foreach (['title', 'author', 'description', 'narrator', 'intro', 'explanation', 'editorNote', 'takhrij', 'sources'] as $field) {
                        if (is_array($record[$field] ?? null) && is_array($old[$field] ?? null)) {
                            $record[$field] = array_replace($old[$field], $record[$field]);
                        }
                    }
                    $record += $old;
                }
                if ($kind === 'chapter' && $existing !== null) {
                    $oldChapter = hadithLatestBody($db, 'chapter', $id) ?? [];
                    if (($oldChapter['bookId'] ?? null) !== null && ($record['bookId'] ?? null) !== $oldChapter['bookId']) {
                        throw new InvalidArgumentException('Chapter "' . $id . '" already belongs to book "' . $oldChapter['bookId'] . '"; a chapter id may not be reused by another book');
                    }
                }
                if ($kind === 'hadith' && $existing !== null && $row['operation'] !== 'patch') {
                    $old = hadithLatestBody($db, 'hadith', $id) ?? [];
                    $invalid = hadithValidate('hadith', $record);
                    if ($invalid === []) {
                        $incoming = hadithNormalize('hadith', $record);
                        if ($row['operation'] !== 'create') {
                            // Additive merge: nothing documented is blanked, dropped or silently replaced.
                            $merge = hadithMergeRecord($old, $incoming, hadithSources($db), $row['operation']);
                            if ($row['removeEntries'] !== []) {
                                if (!$allowRemovals) throw new InvalidArgumentException('Removing a link to a book needs a signed-in owner or reviewer; this channel cannot do it');
                                $merge['record']['entries'] = hadithRemoveEntries($merge['record']['entries'], $row['removeEntries']);
                                $result['warnings'][] = 'removes ' . count($row['removeEntries']) . ' link(s) to books';
                            }
                            if ($merge['blocking'] !== []) throw new InvalidArgumentException(implode('; ', $merge['blocking']));
                            $record = $merge['record'];
                            $result['conflicts'] = $merge['conflicts'];
                            foreach ($merge['conflicts'] as $conflict) $result['warnings'][] = 'conflict: ' . $conflict;
                            foreach ($merge['notes'] as $note) $result['warnings'][] = $note;
                            // Edits that were NOT applied (an editorial note an import may not write) are named, so they are never mistaken for "unchanged".
                            if ($merge['ignored'] !== []) $result['ignored'] = $merge['ignored'];
                        }
                        // Only the same source speaking again with a newer version may change protected wording.
                        $newVersion = ($old['sources']['text'] ?? null) !== null && ($old['sources']['text'] ?? null) === ($incoming['sources']['text'] ?? null)
                            && (string) ($incoming['sourceVersion'] ?? '') !== ''
                            && hadithVersionOrder((string) ($old['sourceVersion'] ?? ''), (string) $incoming['sourceVersion']) === 'newer';
                    }
                }
                if ($kind === 'hadith' && in_array($row['operation'], ['create', 'patch'], true)) {
                    $invalid = hadithValidate('hadith', $record);
                    if ($invalid !== []) throw new InvalidArgumentException(implode('; ', array_slice($invalid, 0, 8)));
                    $known = hadithPublicationSourceVersions($db);
                    $result['sourceRevisions'] = [];
                    foreach (hadithRecordSourceIds(hadithNormalize('hadith', $record)) as $sourceId) {
                        if (!isset($known[$sourceId])) throw new InvalidArgumentException('Unregistered source: ' . $sourceId);
                        $result['sourceRevisions'][$sourceId] = $known[$sourceId];
                    }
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
                    foreach (hadithValidateEntryCoverage($db, $record) as $warning) $result['warnings'][] = $warning;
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
