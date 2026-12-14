<?php
declare(strict_types=1);

/*
 * Public, read-only view of the PUBLISHED relationships of one content record.
 *
 *   ?feed=related&type=<content type>&id=<original id>
 *
 * Nothing is returned until the owner switches the display on. A relationship
 * is returned only when it is published and current, BOTH ends are published by
 * the store that owns them, and no stored content revision differs from the
 * published one. A content item appears once, however many links reach it. Titles come from published
 * copies only: no draft wording, imported metadata, reviewer, actor, evidence
 * or blocker leaves the server. A content type with no published reader yields
 * nothing.
 *
 * The legacy hadith contract writes verses and ranges both as quran_verse, so
 * legacy ends are described by the shape of their id. A universal relationship
 * whose Quran type does not match its id is left out until it is repaired.
 * Stored rows, ids and the older feeds are not changed.
 */

require_once __DIR__ . '/relationships-v2.php';

const RELATED_PUBLIC_MAX = 200;
const RELATED_PUBLIC_ID = '/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,180}$/D';

/**
 * The end as a client should see it, or null for a universal end that is not
 * written canonically. Only the legacy contract is read by the shape of its id.
 *
 * @return array{type: string, id: string}|null
 */
function relatedPublicEnd(string $type, string $id, bool $legacy = true): ?array
{
    if (!in_array($type, ['quran_verse', 'quran_verse_range'], true)) return ['type' => $type, 'id' => $id];
    $verse = catalogVerseId($id);
    if ($verse === null) return $legacy ? ['type' => $type, 'id' => $id] : null;
    $shape = str_contains($verse, '-') ? 'quran_verse_range' : 'quran_verse';
    return !$legacy && ($shape !== $type || $verse !== $id) ? null : ['type' => $shape, 'id' => $verse];
}

/** The published library payload in both places, as catalogLibrarySource() expects it. */
function relatedPublishedLibrary(PDO $db): array
{
    $published = catalogLibraryPayloads($db)['published'];
    return ['draft' => $published, 'published' => $published];
}

/**
 * A reader of published content: returns ['title' => ...] for a published
 * record and null for anything else. A store that versions its published text
 * also returns that 'revision'; a type with no such number returns none.
 * Sources are read once, when first needed.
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
                return $body === null ? null : $title($body['title'] ?? null) + ['revision' => (int) $revision];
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
                        foreach ($public[$key] ?? [] as $row) {
                            $out[$kind . '|' . ($row['id'] ?? '')] = ['title' => $row['title'] ?? $row['name'] ?? null,
                                'revision' => isset($row['revision']) ? (int) $row['revision'] : null];
                        }
                    }
                    return $out;
                });
                $entry = $fiqh[$type . '|' . $id] ?? null;
                return $entry === null ? null : $title($entry['title']) + ['revision' => $entry['revision']];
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
                    if ($body === null) continue;
                    $item = academyItem($db, $kind, $id);
                    $parent = is_string($item['parent_id'] ?? null) && $item['parent_id'] !== '' ? $item['parent_id'] : null;
                    // A question sits in a quiz or exam; the page to open is that assessment's lesson.
                    if ($kind === 'question' && $parent !== null) {
                        $assessment = academyItem($db, 'quiz', $parent) ?? academyItem($db, 'exam', $parent);
                        $parent = is_string($assessment['parent_id'] ?? null) ? $assessment['parent_id'] : null;
                    }
                    return $title($body['title'] ?? $body['prompt'] ?? null) + ['revision' => (int) $item['published_revision'],
                        'parent' => $type === 'academy_lesson' ? null : $parent, 'variant' => $kind];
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
                return isset($release[$id]) ? $title($release[$id]['title']) + ['revision' => (int) $release[$id]['contentRevision']] : null;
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
                if (array_key_exists($type . '|' . $id, $stories)) {
                    $name = catalogBilingual($stories[$type . '|' . $id]);
                    // An episode has no title of its own: the story's name and its number say which it is.
                    if ($type === 'prophet_episode') {
                        [$series, $number] = explode('/', $id, 2) + [1 => ''];
                        $story = catalogBilingual($stories['prophet_story|' . $series] ?? null);
                        $name = ['ar' => ($story['ar'] ?? $series) . ' — الحلقة ' . $number,
                            'en' => ($story['en'] ?? $series) . ' — Episode ' . $number];
                    }
                    return ['title' => $name];
                }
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

/** The owner's switch for showing universal relationships to users. Off until turned on. */
function relatedPublicEnabled(PDO $db): bool
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'relationship_settings'")->fetchColumn()) return false;
    return $db->query("SELECT value FROM relationship_settings WHERE key = 'public_display'")->fetchColumn() === '1';
}

/** Changes only the switch: no relationship row, legacy store or older feed is touched. */
function relatedPublicSetEnabled(PDO $db, bool $enabled, string $actor): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL)');
    $db->prepare('INSERT OR REPLACE INTO relationship_settings (key, value, updated_at, updated_by) VALUES (\'public_display\', ?, ?, ?)')
        ->execute([$enabled ? '1' : '0', time(), $actor]);
}

/**
 * Whether one stored relationship may be shown, and why not.
 *
 *  non_canonical  a universal Quran end whose type does not match its id
 *  unavailable    an end that is not published, or has no published reader
 *  stale          a stored content revision differs from the published one
 *  ok             shown; `unrecorded` marks an end that has a published
 *                 revision the relationship never stored, so nothing can be compared
 *
 * @return array{status: string, unrecorded: bool, source?: array, target?: array, sourceData?: array, targetData?: array}
 */
function relatedPublicClassify(array $row, Closure $published): array
{
    $legacy = ($row['sourceStore'] ?? 'universal') !== 'universal';
    $out = ['status' => 'ok', 'unrecorded' => false];
    foreach (['source', 'target'] as $side) {
        $end = relatedPublicEnd($row[$side . 'Type'], $row[$side . 'Id'], $legacy);
        if ($end === null) return ['status' => 'non_canonical', 'unrecorded' => false];
        $out[$side] = $end;
    }
    foreach (['source', 'target'] as $side) {
        $data = $published($out[$side]['type'], $out[$side]['id']);
        if ($data === null) return ['status' => 'unavailable', 'unrecorded' => false] + $out;
        $out[$side . 'Data'] = $data;
        $current = $data['revision'] ?? null;
        // Types without a published revision have nothing to compare, whatever was stored.
        if ($current === null) continue;
        $stored = $row[$side . 'Revision'] ?? null;
        if ($stored === null) $out['unrecorded'] = true;
        elseif ((int) $stored !== $current) $out['status'] = 'stale';
    }
    return $out;
}

function relatedPublic(PDO $db, string $type, string $id): array
{
    $asked = relatedPublicEnd($type, $id);
    $empty = ['schemaVersion' => 1, 'enabled' => relatedPublicEnabled($db), 'contentType' => $asked['type'], 'contentId' => $asked['id'],
        'items' => [], 'truncated' => false];
    if (!$empty['enabled']) return $empty;
    $published = relatedPublicResolver($db);
    if ($published($asked['type'], $asked['id']) === null) return $empty;
    $rows = relatedPublicRows($db, $asked['type'], $asked['id']);
    usort($rows, static fn (array $a, array $b): int => [$a['displayOrder'] ?? $a['priority'] ?? PHP_INT_MAX, $a['id']]
        <=> [$b['displayOrder'] ?? $b['priority'] ?? PHP_INT_MAX, $b['id']]);
    $items = [];
    foreach ($rows as $row) {
        $checked = relatedPublicClassify($row, $published);
        if ($checked['status'] !== 'ok') continue;
        $source = $checked['source'];
        $target = $checked['target'];
        if (relatedPublicMatches($source, $asked['type'], $asked['id'])) [$side, $self, $other, $data] = ['outgoing', $source, $target, $checked['targetData']];
        elseif (relatedPublicMatches($target, $asked['type'], $asked['id'])) [$side, $self, $other, $data] = ['incoming', $target, $source, $checked['sourceData']];
        else continue;
        // One entry per content item; the engine keeps every relationship and its evidence.
        $key = $other['type'] . '|' . $other['id'];
        if (!isset($items[$key])) {
            $items[$key] = ['relationshipId' => $row['id'], 'relationshipIds' => [], 'side' => $side, 'relationType' => $row['relationType'],
                'relationTypes' => [], 'type' => $other['type'], 'id' => $other['id'], 'title' => $data['title'],
                'description' => catalogBilingual($row['description']),
                'parent' => $data['parent'] ?? null, 'variant' => $data['variant'] ?? null,
                'via' => $self['id'] === $asked['id'] ? null : $self];
        }
        $items[$key]['relationshipIds'][] = $row['id'];
        if (!in_array($row['relationType'], $items[$key]['relationTypes'], true)) $items[$key]['relationTypes'][] = $row['relationType'];
    }
    $items = array_values($items);
    $empty['truncated'] = count($items) > RELATED_PUBLIC_MAX;
    $empty['items'] = array_slice($items, 0, RELATED_PUBLIC_MAX);
    return $empty;
}

/**
 * The owner's view of what users would and would not see among published
 * relationships, and the pairs that more than one relationship connects.
 */
function relatedPublicReport(PDO $db, int $examples = 20): array
{
    relationshipTables($db);
    $published = relatedPublicResolver($db);
    $counts = ['ok' => 0, 'unrecorded' => 0, 'stale' => 0, 'non_canonical' => 0, 'unavailable' => 0];
    $samples = ['stale' => [], 'non_canonical' => [], 'unavailable' => []];
    $pairs = [];
    $query = $db->query('SELECT * FROM relationship_records WHERE publication_status = \'published\' AND ' . RELATIONSHIP_CURRENT_SQL . ' ORDER BY id');
    while ($raw = $query->fetch(PDO::FETCH_ASSOC)) {
        $row = relationshipFromRow($raw);
        $checked = relatedPublicClassify($row, $published);
        $counts[$checked['status']]++;
        if ($checked['status'] !== 'ok') {
            if (count($samples[$checked['status']]) < $examples) $samples[$checked['status']][] = $row['id'];
            continue;
        }
        if ($checked['unrecorded']) $counts['unrecorded']++;
        $from = $checked['source']['type'] . ':' . $checked['source']['id'];
        $to = $checked['target']['type'] . ':' . $checked['target']['id'];
        $key = strcmp($from, $to) <= 0 ? $from . ' | ' . $to : $to . ' | ' . $from;
        $pairs[$key]['types'][$row['relationType']] = true;
        $pairs[$key]['from'][$from] = true;
        $pairs[$key]['count'] = ($pairs[$key]['count'] ?? 0) + 1;
    }
    $groups = ['manyTypes' => 0, 'bothDirections' => 0, 'examples' => []];
    foreach ($pairs as $pair => $group) {
        if ($group['count'] < 2) continue;
        if (count($group['types']) > 1) $groups['manyTypes']++;
        if (count($group['from']) > 1) $groups['bothDirections']++;
        if (count($groups['examples']) < $examples) {
            $groups['examples'][] = ['pair' => $pair, 'count' => $group['count'], 'types' => array_keys($group['types']),
                'bothDirections' => count($group['from']) > 1];
        }
    }
    return ['counts' => $counts, 'samples' => $samples, 'groups' => $groups];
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
