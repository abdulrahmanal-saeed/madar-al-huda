<?php
declare(strict_types=1);

/*
 * Public, read-only view of the PUBLISHED relationships of one content record.
 *
 *   ?feed=related&type=<content type>&id=<original id>
 *
 * A relationship is returned only when it is published and current and BOTH
 * ends are published by the store that owns them. Titles come from published
 * copies only: no draft wording, imported metadata, reviewer, actor, evidence
 * or blocker leaves the server. A content type with no published reader yields
 * nothing.
 *
 * Quran ends are described by the shape of their id ("2:255" is a verse,
 * "2:183-185" a range) because the legacy hadith contract writes both as
 * quran_verse. Stored rows, ids and the older feeds are not changed.
 */

require_once __DIR__ . '/relationships-v2.php';

const RELATED_PUBLIC_MAX = 200;
const RELATED_PUBLIC_ID = '/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,180}$/D';

/** @return array{type: string, id: string} the end as a client should see it */
function relatedPublicEnd(string $type, string $id): array
{
    if (in_array($type, ['quran_verse', 'quran_verse_range'], true)) {
        $verse = catalogVerseId($id);
        if ($verse !== null) return ['type' => str_contains($verse, '-') ? 'quran_verse_range' : 'quran_verse', 'id' => $verse];
    }
    return ['type' => $type, 'id' => $id];
}

/** The published library payload in both places, as catalogLibrarySource() expects it. */
function relatedPublishedLibrary(PDO $db): array
{
    $published = catalogLibraryPayloads($db)['published'];
    return ['draft' => $published, 'published' => $published];
}

/**
 * A reader of published content: returns ['title' => ...] for a published
 * record and null for anything else. Sources are read once, when first needed.
 */
function relatedPublicResolver(PDO $db): Closure
{
    $cache = [];
    $once = static function (string $key, callable $read) use (&$cache): array {
        return $cache[$key] ??= $read();
    };
    $title = static fn (mixed $value): array => ['title' => catalogBilingual($value)];
    $table = static fn (string $name): bool => (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $db->quote($name))->fetchColumn();

    return static function (string $type, string $id) use ($db, $once, $title, $table): ?array {
        switch ($type) {
            case 'quran_surah':
                return preg_match('/^[1-9]\d{0,2}$/D', $id) === 1 && (int) $id <= 114 ? $title(catalogVerseSurahRecord((int) $id)['title']) : null;
            case 'quran_verse':
            case 'quran_verse_range':
                return catalogVerseId($id) === $id ? $title(catalogVerseRecord($id, $type)['title']) : null;
            case 'tafsir':
                return catalogTafsirId($id) !== null ? $title(catalogTafsirRecord($id)['title']) : null;
            case 'hadith':
            case 'hadith_book':
            case 'hadith_chapter':
                if (!$table('hadith_items')) return null;
                $kind = ['hadith' => 'hadith', 'hadith_book' => 'book', 'hadith_chapter' => 'chapter'][$type];
                $query = $db->prepare('SELECT published_revision FROM hadith_items WHERE kind = ? AND id = ?');
                $query->execute([$kind, $id]);
                $revision = $query->fetchColumn();
                if ($revision === false || $revision === null) return null;
                $body = hadithRevisionBody($db, $kind, $id, (int) $revision);
                return $body === null ? null : $title($body['title'] ?? null);
            case 'fiqh_issue':
            case 'fiqh_category':
                $fiqh = $once('fiqh', static function () use ($db): array {
                    try {
                        $public = fiqhPublicCatalog($db);
                    } catch (Throwable) {
                        return [];
                    }
                    $out = [];
                    foreach (['fiqh_issue' => 'issues', 'fiqh_category' => 'categories'] as $kind => $key) {
                        foreach ($public[$key] ?? [] as $row) $out[$kind . '|' . ($row['id'] ?? '')] = $row['title'] ?? $row['name'] ?? null;
                    }
                    return $out;
                });
                return array_key_exists($type . '|' . $id, $fiqh) ? $title($fiqh[$type . '|' . $id]) : null;
            case 'academy_lesson':
            case 'academy_activity':
            case 'academy_flashcard':
            case 'academy_assessment':
            case 'academy_question':
                if (!$table('academy_items')) return null;
                $kinds = ['academy_lesson' => ['lesson'], 'academy_activity' => ['activity'], 'academy_flashcard' => ['flashcard'],
                    'academy_assessment' => ['quiz', 'exam'], 'academy_question' => ['question']][$type];
                foreach ($kinds as $kind) {
                    $body = academyPublishedBody($db, $kind, $id);
                    if ($body !== null) return $title($body['title'] ?? null);
                }
                return null;
            case 'academy_level':
            case 'academy_track':
                if (!$table('academy_items')) return null;
                $column = $type === 'academy_level' ? 'level' : 'track';
                $query = $db->prepare("SELECT 1 FROM academy_items WHERE $column = ? AND published_revision IS NOT NULL LIMIT 1");
                $query->execute([$id]);
                return $query->fetchColumn() ? $title(null) : null;
            case 'ramadan_session':
                $release = $once('ramadan', static fn (): array => catalogRamadanRelease($db));
                return isset($release[$id]) ? $title($release[$id]['title']) : null;
            case 'tafsir_journey_unit':
                $units = $once('units', static function () use ($db, $table): array {
                    if (!$table('journey_releases')) return [];
                    require_once __DIR__ . '/journeys-public.php';
                    try {
                        $files = jrnStageBundle($db)['files'];
                    } catch (Throwable) {
                        return [];
                    }
                    $out = [];
                    foreach ($files as $path => $file) {
                        if (!str_contains((string) $path, '/sessions/')) continue;
                        $data = json_decode((string) $file, true, 64);
                        array_walk_recursive($data, static function (mixed $value) use (&$out): void {
                            if (is_string($value) && str_starts_with($value, 'QTJ-')) $out[$value] = true;
                        });
                    }
                    return $out;
                });
                return isset($units[$id]) ? $title(null) : null;
            case 'prophet_story':
            case 'prophet_episode':
                $stories = $once('prophets', static function () use ($db): array {
                    $out = [];
                    foreach (catalogProphetSource($db, relatedPublishedLibrary($db)) as $record) {
                        $out[$record['contentType'] . '|' . $record['originalId']] = $record['title'];
                    }
                    return $out;
                });
                if (array_key_exists($type . '|' . $id, $stories)) return $title($stories[$type . '|' . $id]);
                // A prophets section of the library uses the same type names.
        }
        $library = $once('library', static function () use ($db): array {
            $out = [];
            $payloads = relatedPublishedLibrary($db);
            foreach (catalogLibrarySource($db, $payloads) as $kind => $rows) {
                foreach ($rows as $entry) {
                    if (!catalogLibraryVisible($entry['row'])) continue;
                    $out[$kind . '|' . $entry['row']['id']] = $entry['row']['title'] ?? $entry['row']['name'] ?? null;
                }
            }
            return $out;
        });
        return array_key_exists($type . '|' . $id, $library) ? $title($library[$type . '|' . $id]) : null;
    };
}

/** Published universal rows and legacy rows that may touch this content, before visibility checks. */
function relatedPublicRows(PDO $db, string $type, string $id): array
{
    relationshipTables($db);
    $verse = $type === 'quran_verse' || $type === 'quran_verse_range';
    // A verse is also reached through a range that contains it, and either Quran type may hold either shape.
    $where = static function (string $side) use ($verse): string {
        return $verse ? "({$side}_type IN ('quran_verse', 'quran_verse_range') AND {$side}_id LIKE ?)" : "({$side}_type = ? AND {$side}_id = ?)";
    };
    $args = $verse ? [strstr($id, ':', true) . ':%'] : [$type, $id];
    $query = $db->prepare('SELECT * FROM relationship_records WHERE publication_status = \'published\' AND ' . RELATIONSHIP_CURRENT_SQL
        . ' AND (' . $where('source') . ' OR ' . $where('target') . ') ORDER BY id');
    $query->execute([...$args, ...$args]);
    $rows = array_map('relationshipFromRow', $query->fetchAll(PDO::FETCH_ASSOC));
    foreach (relationshipLegacyHadith($db) as $row) {
        if ($row['publicationStatus'] === 'published') $rows[] = $row;
    }
    // Academy references have no publication step of their own: a resolved one is what the academy feed already shows.
    foreach (relationshipLegacyAcademy($db) as $row) {
        if ($row['editorialStatus'] === 'resolved') $rows[] = $row;
    }
    return $rows;
}

/** Whether an end is the asked content: the same record, or a range that contains the asked verse. */
function relatedPublicMatches(array $end, string $type, string $id): bool
{
    if ($end['type'] === $type && $end['id'] === $id) return true;
    if ($type !== 'quran_verse' || $end['type'] !== 'quran_verse_range') return false;
    [$surah, $ayah] = explode(':', $id);
    return preg_match('/^(\d+):(\d+)-(\d+)$/D', $end['id'], $m) === 1 && $m[1] === $surah && (int) $ayah >= (int) $m[2] && (int) $ayah <= (int) $m[3];
}

function relatedPublic(PDO $db, string $type, string $id): array
{
    $asked = relatedPublicEnd($type, $id);
    $empty = ['schemaVersion' => 1, 'contentType' => $asked['type'], 'contentId' => $asked['id'], 'items' => [], 'truncated' => false];
    $published = relatedPublicResolver($db);
    if ($published($asked['type'], $asked['id']) === null) return $empty;
    $items = [];
    foreach (relatedPublicRows($db, $asked['type'], $asked['id']) as $row) {
        $source = relatedPublicEnd($row['sourceType'], $row['sourceId']);
        $target = relatedPublicEnd($row['targetType'], $row['targetId']);
        if (relatedPublicMatches($source, $asked['type'], $asked['id'])) [$side, $self, $other] = ['outgoing', $source, $target];
        elseif (relatedPublicMatches($target, $asked['type'], $asked['id'])) [$side, $self, $other] = ['incoming', $target, $source];
        else continue;
        $key = $side . '|' . $row['relationType'] . '|' . $other['type'] . '|' . $other['id'];
        if (isset($items[$key])) continue;
        // The range that was matched must itself be valid, and so must the neighbour.
        if ($published($self['type'], $self['id']) === null) continue;
        $neighbour = $published($other['type'], $other['id']);
        if ($neighbour === null) continue;
        $items[$key] = ['relationshipId' => $row['id'], 'side' => $side, 'relationType' => $row['relationType'],
            'type' => $other['type'], 'id' => $other['id'], 'title' => $neighbour['title'],
            'description' => catalogBilingual($row['description']),
            'via' => $self['id'] === $asked['id'] ? null : $self,
            'order' => $row['displayOrder'] ?? $row['priority']];
    }
    $items = array_values($items);
    usort($items, static fn (array $a, array $b): int => [$a['order'] ?? PHP_INT_MAX, $a['type'], $a['relationshipId']]
        <=> [$b['order'] ?? PHP_INT_MAX, $b['type'], $b['relationshipId']]);
    $empty['truncated'] = count($items) > RELATED_PUBLIC_MAX;
    $empty['items'] = array_map(static function (array $item): array {
        unset($item['order']);
        return $item;
    }, array_slice($items, 0, RELATED_PUBLIC_MAX));
    return $empty;
}

function serveRelatedFeed(PDO $db, array $query): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    $type = $query['type'] ?? null;
    $id = $query['id'] ?? null;
    if (!is_string($type) || !is_string($id) || catalogType($type) === null || preg_match(RELATED_PUBLIC_ID, $id) !== 1) {
        http_response_code(400);
        exit;
    }
    try {
        $body = catalogJson(relatedPublic($db, $type, $id));
    } catch (Throwable $error) {
        error_log('Madar related feed: ' . $error->getMessage());
        http_response_code(503);
        exit;
    }
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    if ($method === 'GET') echo $body;
    exit;
}
