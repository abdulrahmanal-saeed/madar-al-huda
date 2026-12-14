<?php
declare(strict_types=1);
require_once __DIR__ . '/relationships-v2.php';

/*
 * Resumable, verifiable export of the relationship graph.
 *
 * Two ways to read it:
 *  - live keyset pages: no state on the server; records changed while paging may
 *    be seen in their old or new form, and the answer says so;
 *  - an export session ("snapshot"): every matching record of every store is
 *    copied, inside one write transaction, into the export tables. All three
 *    stores live in the same SQLite file, so the copy is one point in time.
 *
 * Only the two relationship_export_* tables are ever written or deleted here.
 * Relationships, their revisions and the legacy stores are read, never changed.
 */

const RELATIONSHIP_EXPORT_FORMAT = 1;
const RELATIONSHIP_EXPORT_TTL = 86400;          // a session can be resumed for 24 hours
const RELATIONSHIP_EXPORT_TOMBSTONE = 604800;   // then its header says "expired" for 7 days
const RELATIONSHIP_EXPORT_MAX_ACTIVE = 4;
const RELATIONSHIP_EXPORT_MAX_PAGE = 2000;
const RELATIONSHIP_EXPORT_SORT = 'id ASC (binary; id is unique)';
const RELATIONSHIP_EXPORT_COMPACT = ['id', 'sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'direction',
    'origin', 'editorialStatus', 'scientificReviewStatus', 'publicationStatus', 'runtimeVerificationStatus', 'revision',
    'readOnly', 'sourceStore',
    'superseded', 'supersededByRelationshipId', 'replacementState'];

function relationshipExportTables(PDO $db): void
{
    relationshipTables($db);
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_export_sessions (
        id TEXT PRIMARY KEY, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL,
        items_deleted INTEGER NOT NULL DEFAULT 0, manifest TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_export_items (
        snapshot_id TEXT NOT NULL, seq INTEGER NOT NULL, body BLOB NOT NULL,
        PRIMARY KEY(snapshot_id, seq)
    )');
}

function relationshipExportFail(string $code, string $message): never
{
    throw new InvalidArgumentException($code . ': ' . $message);
}

function relationshipFilterHash(array $filters): string
{
    $filters = relationshipFilters($filters);
    ksort($filters);
    return substr(hash('sha256', catalogJson((object) $filters)), 0, 16);
}

/** An opaque position, bound to the filters and to the snapshot (or "live") it was issued for. */
function relationshipCursor(array $filters, string $snapshotId, string|int $after): string
{
    $payload = rtrim(strtr(base64_encode(catalogJson(['f' => relationshipFilterHash($filters), 's' => $snapshotId, 'a' => $after])), '+/', '-_'), '=');
    return 'rc1.' . $payload . '.' . substr(hash('sha256', 'rc1|' . $payload), 0, 16);
}

/** @return array{f: string, s: string, a: string|int} */
function relationshipCursorRead(string $cursor): array
{
    if (preg_match('/^rc1\.([A-Za-z0-9_-]{8,400})\.([a-f0-9]{16})$/D', $cursor, $match) !== 1
        || !hash_equals(substr(hash('sha256', 'rc1|' . $match[1]), 0, 16), $match[2])) {
        relationshipExportFail('CURSOR_INVALID', 'The cursor is malformed or was altered');
    }
    $data = json_decode((string) base64_decode(strtr($match[1], '-_', '+/'), true), true);
    if (!is_array($data) || !is_string($data['f'] ?? null) || !is_string($data['s'] ?? null)
        || !(is_string($data['a'] ?? null) || is_int($data['a'] ?? null))) {
        relationshipExportFail('CURSOR_INVALID', 'The cursor is malformed');
    }
    return $data;
}

/** Drops the copied records of expired sessions, and their headers a week later. */
function relationshipExportPurge(PDO $db, ?int $now = null): void
{
    relationshipExportTables($db);
    $now ??= time();
    $expired = $db->prepare('SELECT id FROM relationship_export_sessions WHERE expires_at <= ? AND items_deleted = 0');
    $expired->execute([$now]);
    foreach ($expired->fetchAll(PDO::FETCH_COLUMN) as $id) relationshipExportDrop($db, (string) $id);
    $db->prepare('DELETE FROM relationship_export_sessions WHERE expires_at <= ?')->execute([$now - RELATIONSHIP_EXPORT_TOMBSTONE]);
}

function relationshipExportDrop(PDO $db, string $id): void
{
    $db->prepare('DELETE FROM relationship_export_items WHERE snapshot_id = ?')->execute([$id]);
    $db->prepare('UPDATE relationship_export_sessions SET items_deleted = 1 WHERE id = ?')->execute([$id]);
}

/** Freeze every matching record; returns the session manifest. */
function relationshipExportCreate(PDO $db, array $filters, ?int $now = null): array
{
    relationshipExportTables($db);
    $now ??= time();
    $filters = relationshipFilters($filters);
    relationshipExportPurge($db, $now);
    $snapshotId = 'rxs-' . bin2hex(random_bytes(12));
    // IMMEDIATE: no other writer can change any store until the copy is complete.
    $db->exec('BEGIN IMMEDIATE');
    try {
        $active = $db->prepare('SELECT COUNT(*) FROM relationship_export_sessions WHERE items_deleted = 0 AND expires_at > ?');
        $active->execute([$now]);
        if ((int) $active->fetchColumn() >= RELATIONSHIP_EXPORT_MAX_ACTIVE) {
            relationshipExportFail('SNAPSHOT_LIMIT', 'At most ' . RELATIONSHIP_EXPORT_MAX_ACTIVE
                . ' export sessions may be open; release one (snapshotId + release=true) or wait for it to expire');
        }
        $insert = $db->prepare('INSERT INTO relationship_export_items (snapshot_id, seq, body) VALUES (?, ?, ?)');
        $ids = hash_init('sha256');
        $records = hash_init('sha256');
        $compact = hash_init('sha256');
        $counts = ['byOrigin' => [], 'byRelationType' => [], 'byPublicationStatus' => [], 'sourceStores' => []];
        $seen = [];
        $duplicates = [];
        $total = 0;
        foreach (relationshipScan($db, $filters) as $row) {
            $line = catalogJson($row);
            $insert->bindValue(1, $snapshotId);
            $insert->bindValue(2, ++$total, PDO::PARAM_INT);
            $insert->bindValue(3, gzencode($line, 6), PDO::PARAM_LOB);
            $insert->execute();
            hash_update($ids, $row['id'] . "\n");
            hash_update($records, $line . "\n");
            hash_update($compact, catalogJson(relationshipExportCompact($row)) . "\n");
            if (isset($seen[$row['id']])) $duplicates[] = $row['id'];
            $seen[$row['id']] = true;
            foreach (['byOrigin' => 'origin', 'byRelationType' => 'relationType', 'byPublicationStatus' => 'publicationStatus',
                'sourceStores' => 'sourceStore'] as $group => $field) {
                $counts[$group][$row[$field]] = ($counts[$group][$row[$field]] ?? 0) + 1;
            }
        }
        foreach ($counts as &$group) { ksort($group); $group = (object) $group; }
        unset($group);
        $manifest = ['snapshotId' => $snapshotId, 'exportFormatVersion' => RELATIONSHIP_EXPORT_FORMAT,
            'relationshipSchemaVersion' => RELATIONSHIP_SCHEMA_VERSION, 'generatedAt' => $now,
            'expiresAt' => $now + RELATIONSHIP_EXPORT_TTL, 'filters' => (object) $filters, 'sortOrder' => RELATIONSHIP_EXPORT_SORT,
            'totalMatchingRecords' => $total, 'recordCounts' => relationshipRecordCounts($db, $filters), 'snapshotConsistency' => 'atomic_materialized_copy',
            'idsSha256' => hash_final($ids), 'recordsSha256' => hash_final($records), 'compactRecordsSha256' => hash_final($compact),
            'duplicateIds' => $duplicates] + $counts;
        $db->prepare('INSERT INTO relationship_export_sessions (id, created_at, expires_at, manifest) VALUES (?, ?, ?, ?)')
            ->execute([$snapshotId, $now, $now + RELATIONSHIP_EXPORT_TTL, catalogJson($manifest)]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    return relationshipExportSession($db, $snapshotId, $now);
}

/** The manifest of an open session. Objects stay objects, so it re-encodes unchanged. */
function relationshipExportSession(PDO $db, string $id, ?int $now = null): array
{
    relationshipExportTables($db);
    $now ??= time();
    $query = $db->prepare('SELECT * FROM relationship_export_sessions WHERE id = ?');
    $query->execute([$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    if ($row === false) relationshipExportFail('SNAPSHOT_NOT_FOUND', 'No export session has this snapshotId');
    if ((int) $row['expires_at'] <= $now) relationshipExportFail('SNAPSHOT_EXPIRED', 'The export session expired; start a new one');
    if ((int) $row['items_deleted'] === 1) relationshipExportFail('SNAPSHOT_NOT_FOUND', 'The export session was released');
    return (array) json_decode((string) $row['manifest'], false, 64, JSON_THROW_ON_ERROR);
}

function relationshipExportCompact(array|object $row): array
{
    return array_intersect_key((array) $row, array_flip(RELATIONSHIP_EXPORT_COMPACT));
}

/**
 * One page of an export. `$args`: filters, snapshot, snapshotId, cursor,
 * pageSize (or limit), mode (full|compact), release.
 * The caller may return fewer records than given here (response size) and must
 * then call relationshipExportFinish with the number it actually sends.
 */
function relationshipExportPage(PDO $db, array $args, ?int $now = null): array
{
    relationshipExportTables($db);
    $now ??= time();
    if (isset($args['relationshipType']) && $args['relationshipType'] !== '') {
        if (isset($args['relationType']) && $args['relationType'] !== '' && $args['relationType'] !== $args['relationshipType']) {
            relationshipExportFail('INVALID_FILTER', 'relationType and relationshipType disagree');
        }
        $args['relationType'] = $args['relationshipType'];
    }
    $filters = relationshipFilters($args);
    $snapshotId = is_string($args['snapshotId'] ?? null) ? $args['snapshotId'] : '';
    if (($args['release'] ?? false) === true) {
        if ($snapshotId === '') relationshipExportFail('SNAPSHOT_NOT_FOUND', 'release needs a snapshotId');
        relationshipExportSession($db, $snapshotId, $now);
        relationshipExportDrop($db, $snapshotId);
        return ['released' => true, 'snapshotId' => $snapshotId];
    }
    $mode = ($args['mode'] ?? 'full') === 'compact' ? 'compact' : 'full';
    $size = (int) ($args['pageSize'] ?? $args['limit'] ?? RELATIONSHIP_EXPORT_MAX_PAGE);
    $size = max(1, min(RELATIONSHIP_EXPORT_MAX_PAGE, $size));
    $cursor = is_string($args['cursor'] ?? null) && $args['cursor'] !== '' ? relationshipCursorRead($args['cursor']) : null;

    $session = null;
    if ($snapshotId !== '') {
        $session = relationshipExportSession($db, $snapshotId, $now);
        if ($filters !== [] && relationshipFilterHash($filters) !== relationshipFilterHash((array) $session['filters'])) {
            relationshipExportFail('CURSOR_FILTER_MISMATCH', 'These filters are not the ones the export session was created with');
        }
        $filters = relationshipFilters((array) $session['filters']);
    } elseif (($args['snapshot'] ?? false) === true) {
        if ($cursor !== null) relationshipExportFail('CURSOR_INVALID', 'Continue a session with its snapshotId, not snapshot=true');
        $session = relationshipExportCreate($db, $filters, $now);
        $snapshotId = $session['snapshotId'];
    }
    $scope = $snapshotId !== '' ? $snapshotId : 'live';
    if ($cursor !== null) {
        if ($cursor['s'] !== $scope) relationshipExportFail('CURSOR_INVALID', 'This cursor belongs to another export session or listing');
        if ($cursor['f'] !== relationshipFilterHash($filters)) {
            relationshipExportFail('CURSOR_FILTER_MISMATCH', 'This cursor was issued for different filters');
        }
    }

    if ($session !== null) {
        $after = $cursor !== null ? (int) $cursor['a'] : 0;
        $query = $db->prepare('SELECT seq, body FROM relationship_export_items WHERE snapshot_id = ? AND seq > ? ORDER BY seq LIMIT ' . ($size + 1));
        $query->execute([$snapshotId, $after]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $items = [];
        $positions = [];
        foreach ($rows as $row) {
            $record = json_decode((string) gzdecode((string) $row['body']), false, 64, JSON_THROW_ON_ERROR);
            $items[] = $mode === 'compact' ? relationshipExportCompact($record) : $record;
            $positions[] = (int) $row['seq'];
        }
        $meta = $session;
    } else {
        $page = relationshipPage($db, $filters, $size, 0, $cursor !== null ? (string) $cursor['a'] : null);
        $more = $page['hasMore'];
        $items = $mode === 'compact' ? array_map('relationshipExportCompact', $page['items']) : $page['items'];
        $positions = array_column($page['items'], 'id');
        $meta = ['snapshotId' => null, 'exportFormatVersion' => RELATIONSHIP_EXPORT_FORMAT,
            'relationshipSchemaVersion' => RELATIONSHIP_SCHEMA_VERSION, 'generatedAt' => $now, 'filters' => (object) $filters,
            'sortOrder' => RELATIONSHIP_EXPORT_SORT, 'totalMatchingRecords' => $page['total'],
            'recordCounts' => relationshipRecordCounts($db, $filters),
            'snapshotConsistency' => 'live_keyset_no_snapshot'];
    }
    return ['meta' => $meta, 'items' => $items, 'positions' => $positions, 'more' => $more, 'filters' => $filters,
        'scope' => $scope, 'pageSize' => $size, 'mode' => $mode];
}

/** The answer for the first `$count` records of a page. */
function relationshipExportFinish(array $page, int $count): array
{
    $items = array_slice($page['items'], 0, $count);
    $truncated = $count < count($page['items']);
    $more = $page['more'] || $truncated;
    return $page['meta'] + [
        'mode' => $page['mode'], 'relationships' => $items, 'total' => $page['meta']['totalMatchingRecords'],
        'returnedCount' => count($items), 'pageSize' => $page['pageSize'], 'hasMore' => $more, 'truncatedBySize' => $truncated,
        'nextCursor' => $more && $count > 0 ? relationshipCursor($page['filters'], $page['scope'], $page['positions'][$count - 1]) : null,
    ];
}
