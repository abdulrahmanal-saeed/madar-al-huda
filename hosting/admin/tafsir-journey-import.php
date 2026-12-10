<?php
declare(strict_types=1);

require_once __DIR__ . '/tafsir-journey-model.php';
require_once __DIR__ . '/relationships-v2.php';

const QTJ_IMPORT_MAX_BYTES = 40 * 1024 * 1024;

function qtjReadJson(string $raw): array
{
    $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($value) || array_is_list($value)) {
        throw new InvalidArgumentException('A Journey JSON object was expected.');
    }
    return $value;
}

/** Validate the envelope before inspecting drafts. Input files remain untrusted data. */
function qtjReadImport(string $manifestJson, string $draftsJson, string $auditJson): array
{
    if (strlen($manifestJson) + strlen($draftsJson) + strlen($auditJson) > QTJ_IMPORT_MAX_BYTES) {
        throw new InvalidArgumentException('Journey package exceeds the size limit.');
    }
    $manifest = qtjReadJson($manifestJson);
    $scope = $manifest['unitIds'] ?? null;
    $importAllowed = $manifest['importAllowed'] ?? null;
    $hashes = $manifest['checksums'] ?? [];
    if (($manifest['schemaVersion'] ?? null) !== 1
        || !is_string($manifest['packageId'] ?? null)
        || preg_match('/^[a-z0-9][a-z0-9.-]{0,79}$/iD', $manifest['packageId']) !== 1
        || ($manifest['visibility'] ?? null) !== 'private_staging'
        || ($manifest['publishAllowed'] ?? null) !== false || !is_bool($importAllowed)
        || !is_array($scope) || !array_is_list($scope) || $scope === []
        || count($scope) > QTJ_TOTAL_UNITS || !is_array($hashes) || count($hashes) !== 2) {
        throw new InvalidArgumentException('Invalid Journey package manifest.');
    }
    $previous = '';
    foreach ($scope as $id) {
        if (!is_string($id) || !isset(qtjMushaf()['units'][$id]) || strcmp($previous, $id) >= 0) {
            throw new InvalidArgumentException('Journey scope must be a unique ordered list of canonical ids.');
        }
        $previous = $id;
    }
    foreach (['drafts.json' => $draftsJson, 'source-audit.json' => $auditJson] as $name => $json) {
        if (!is_string($hashes[$name] ?? null) || !hash_equals($hashes[$name], hash('sha256', $json))) {
            throw new InvalidArgumentException("Journey package checksum failed for $name.");
        }
    }
    $drafts = qtjReadJson($draftsJson)['units'] ?? null;
    $audit = qtjReadJson($auditJson);
    if (!is_array($drafts) || !array_is_list($drafts) || count($drafts) !== count($scope)
        || ($audit['packageId'] ?? null) !== $manifest['packageId']
        || ($audit['visibility'] ?? null) !== 'private_staging'
        || ($audit['publishAllowed'] ?? null) !== false) {
        throw new InvalidArgumentException('Journey package scope or audit identity mismatch.');
    }
    $coverage = qtjCoverage(array_map(static fn ($row) => is_array($row) ? $row['unit'] ?? null : null, $drafts), $scope);
    $invalid = $coverage['errors'];
    $rows = [];
    $documentIds = [];
    foreach ($drafts as $index => $draft) {
        $id = $scope[$index];
        $title = $draft['unit']['title'] ?? null;
        $docs = $draft['documents'] ?? null;
        $expected = $draft['baseRevision'] ?? null;
        if (!is_array($title) || !is_string($title['ar'] ?? null) || !is_string($title['en'] ?? null)
            || trim($title['ar']) === '' || trim($title['en']) === ''
            || !is_array($docs) || !array_is_list($docs)
            || !($expected === null || is_int($expected) && $expected > 0)) {
            $invalid[] = ['unitId' => $id, 'code' => 'INVALID_UNIT'];
            continue;
        }
        $docsByKind = [];
        foreach ($docs as $doc) {
            $kind = $doc['kind'] ?? null;
            $documentId = $doc['documentId'] ?? null;
            if (!is_array($doc) || !is_int($kind) || $kind < 1 || $kind > 7 || isset($docsByKind[$kind])
                || !is_string($documentId) || isset($documentIds[$documentId])
                || preg_match('/^[a-z0-9_-]{15,120}$/iD', $documentId) !== 1
                || !is_string($doc['revisionId'] ?? null) || $doc['revisionId'] === ''
                || !is_string($doc['sourceSha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $doc['sourceSha256']) !== 1
                || !is_string($doc['plainText'] ?? null) || trim($doc['plainText']) === ''
                || !is_array($doc['sections'] ?? null) || $doc['sections'] === []) {
                $invalid[] = ['unitId' => $id, 'code' => 'INVALID_OR_DUPLICATE_ORIGINAL'];
                continue;
            }
            $docsByKind[$kind] = $doc;
            $documentIds[$documentId] = true;
        }
        if (count($docsByKind) !== 7) {
            $invalid[] = ['unitId' => $id, 'code' => 'MISSING_ORIGINALS'];
        }
        ksort($docsByKind);
        // Primary keys and ranges come from the canonical model. Source-only
        // status, relationships and evidence remain in private source documents.
        $body = ['title' => ['ar' => $title['ar'], 'en' => $title['en']], 'documents' => array_values($docsByKind)];
        $bodyJson = catalogJson($body);
        $rows[] = ['id' => $id, 'baseRevision' => $expected, 'body' => $bodyJson, 'hash' => hash('sha256', $bodyJson)];
    }
    return [
        'packageId' => $manifest['packageId'], 'digest' => hash('sha256', $manifestJson),
        'importAllowed' => $importAllowed, 'coverage' => $coverage['coverage'], 'rows' => $rows,
        'invalid' => $invalid, 'warnings' => [
            'sourceWarnings' => (int) ($audit['openSourceWarnings'] ?? 0),
            'unresolvedLookups' => (int) ($audit['openLookups'] ?? 0),
            'unresolvedResources' => (int) ($audit['openResourceLookups'] ?? 0),
        ],
    ];
}

/** Additive Journey migration. Draft histories survive rollbacks. */
function qtjMigrate(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS qtj_imports (
        digest TEXT PRIMARY KEY, package_id TEXT NOT NULL, actor TEXT NOT NULL,
        committed_at INTEGER NOT NULL, rolled_back_at INTEGER, rolled_back_by TEXT, result TEXT NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS qtj_unit_heads (
        id TEXT PRIMARY KEY, revision INTEGER NOT NULL, last_revision INTEGER NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS qtj_unit_revisions (
        id TEXT NOT NULL, revision INTEGER NOT NULL, previous_revision INTEGER NOT NULL,
        import_digest TEXT NOT NULL REFERENCES qtj_imports(digest),
        body TEXT NOT NULL, body_hash TEXT NOT NULL, PRIMARY KEY(id, revision)
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS qtj_revision_batch ON qtj_unit_revisions(import_digest)');
}

function qtjStoredHeads(PDO $db): array
{
    $query = $db->query('SELECT h.id, h.revision, h.last_revision, r.body_hash
        FROM qtj_unit_heads h
        LEFT JOIN qtj_unit_revisions r ON r.id = h.id AND r.revision = h.revision');
    return $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

function qtjPreviewRows(PDO $db, array $package): array
{
    $heads = qtjStoredHeads($db);
    $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflicts' => 0];
    $rows = [];
    foreach ($package['rows'] as $row) {
        $head = $heads[$row['id']] ?? [];
        $current = (int) ($head['revision'] ?? 0);
        $last = (int) ($head['last_revision'] ?? 0);
        $outcome = match (true) {
            ($head['body_hash'] ?? null) === $row['hash'] => 'unchanged',
            ($row['baseRevision'] ?? 0) !== $current => 'conflicts',
            $current === 0 => 'created',
            default => 'updated',
        };
        $counts[$outcome]++;
        $rows[] = ['id' => $row['id'], 'revision' => $current, 'lastRevision' => $last, 'outcome' => $outcome];
    }
    return ['rows' => $rows, 'counts' => $counts];
}

function qtjPreviewImport(PDO $db, array $package, int $keyId, ?string $approvedDigest): array
{
    qtjMigrate($db);
    $result = qtjPreviewRows($db, $package);
    $allowed = $package['importAllowed']
        && $approvedDigest !== null && hash_equals($approvedDigest, $package['digest']);
    $report = ['packageId' => $package['packageId'], 'digest' => $package['digest'],
        'coverage' => $package['coverage'], 'invalid' => $package['invalid'], 'warnings' => $package['warnings'],
        'blocked' => !$allowed, 'saved' => false];
    if ($allowed && $package['invalid'] === [] && $result['counts']['conflicts'] === 0) {
        $report['confirmation'] = relationshipToken($db, $keyId, 'tafsir_journey', 'import',
            qtjPreviewHash($package, $result));
    }
    return $report + $result;
}

function qtjPreviewHash(array $package, array $preview): string
{
    return hash('sha256', catalogJson([$package['digest'], $preview['rows']]));
}

function qtjCommitImport(PDO $db, array $package, int $keyId, string $actor, ?string $approvedDigest,
    string $confirmation, bool $ownerConfirmed): array
{
    if (!$ownerConfirmed || !$package['importAllowed'] || $package['invalid'] !== []
        || $approvedDigest === null || !hash_equals($approvedDigest, $package['digest'])) {
        throw new InvalidArgumentException('This Journey package is blocked from import.');
    }
    qtjMigrate($db);
    relationshipTables($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $prior = $db->prepare('SELECT result, rolled_back_at FROM qtj_imports WHERE digest = ?');
        $prior->execute([$package['digest']]);
        $previous = $prior->fetch(PDO::FETCH_ASSOC);
        if ($previous !== false) {
            if ($previous['rolled_back_at'] !== null) {
                throw new InvalidArgumentException('This former import was rolled back. Prepare a new reviewed package.');
            }
            // Only the original authorized actor and payload can replay a commit.
            $lookup = $db->prepare('SELECT payload_hash, used_at, result FROM relationship_confirmations WHERE token_hash = ?');
            $lookup->execute([hash('sha256', $confirmation)]);
            $saved = $lookup->fetch(PDO::FETCH_ASSOC);
            if ($saved === false || $saved['used_at'] === null || $saved['result'] !== $previous['result']) {
                throw new InvalidArgumentException('This exact package has already been imported.');
            }
            $replay = relationshipTokenCheck($db, $confirmation, $keyId, 'tafsir_journey', 'import', $saved['payload_hash']);
            if (!$replay['ok'] || !$replay['replayed']) {
                throw new InvalidArgumentException($replay['code']);
            }
            $db->exec('COMMIT');
            return qtjReadJson($previous['result']) + ['replayed' => true];
        }
        $preview = qtjPreviewRows($db, $package);
        $token = relationshipTokenCheck($db, $confirmation, $keyId, 'tafsir_journey', 'import',
            qtjPreviewHash($package, $preview));
        if (!$token['ok'] || $token['replayed'] || $preview['counts']['conflicts'] > 0) {
            throw new InvalidArgumentException($preview['counts']['conflicts'] > 0 ? 'REVISION_CONFLICT' : $token['code']);
        }
        $result = ['saved' => true, 'digest' => $package['digest'], 'counts' => $preview['counts']];
        $db->prepare('INSERT INTO qtj_imports(digest, package_id, actor, committed_at, result) VALUES (?, ?, ?, ?, ?)')
            ->execute([$package['digest'], $package['packageId'], $actor, time(), catalogJson($result)]);
        $revision = $db->prepare('INSERT INTO qtj_unit_revisions(id, revision, previous_revision, import_digest, body, body_hash)
            VALUES (?, ?, ?, ?, ?, ?)');
        $head = $db->prepare('INSERT INTO qtj_unit_heads(id, revision, last_revision) VALUES (?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET revision = excluded.revision, last_revision = excluded.last_revision');
        foreach ($package['rows'] as $i => $row) {
            $plan = $preview['rows'][$i];
            if ($plan['outcome'] === 'unchanged') {
                continue;
            }
            $next = $plan['lastRevision'] + 1;
            $revision->execute([$row['id'], $next, $plan['revision'], $package['digest'], $row['body'], $row['hash']]);
            $head->execute([$row['id'], $next, $next]);
        }
        relationshipTokenUse($db, $confirmation, $result);
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/** Restore previous draft heads only while every affected head still matches the import. */
function qtjRollbackImport(PDO $db, string $digest, string $actor): int
{
    qtjMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $batch = $db->prepare('UPDATE qtj_imports SET rolled_back_at = ?, rolled_back_by = ?
            WHERE digest = ? AND rolled_back_at IS NULL');
        $batch->execute([time(), $actor, $digest]);
        if ($batch->rowCount() !== 1) {
            throw new InvalidArgumentException('No active Journey import with that digest.');
        }
        $query = $db->prepare('SELECT id, revision, previous_revision FROM qtj_unit_revisions WHERE import_digest = ?');
        $query->execute([$digest]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $head = $db->prepare('UPDATE qtj_unit_heads SET revision = ? WHERE id = ? AND revision = ?');
        foreach ($rows as $row) {
            $head->execute([$row['previous_revision'], $row['id'], $row['revision']]);
            if ($head->rowCount() !== 1) {
                throw new InvalidArgumentException('A later Journey draft blocks rollback.');
            }
        }
        $db->exec('COMMIT');
        return count($rows);
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}
