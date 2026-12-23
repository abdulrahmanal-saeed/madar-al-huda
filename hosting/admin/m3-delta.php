<?php
declare(strict_types=1);

/*
 * M5-03 (REQ-142) — signed differences between two signed configuration releases.
 *
 * A difference saves bytes and decides nothing. It is made and signed when a release goes live, names the exact base and target it
 * belongs to, and the device rebuilds the whole target, checks it against the target's own signature and only then switches. Anything
 * that does not fit (another base, a difference that saves little, no signing key) gets the complete signed release as before.
 */

const M3_DELTA_BASES = 5;
const M3_DELTA_MAX_OPS = 2000;
const M3_DELTA_MAX_BYTES = 131072;
const M3_DELTA_MAX_DEPTH = 16;
const M3_DELTA_CAPABILITY = 'config-delta-v1';

function m3DeltaTables(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS m3_release_deltas (
        target_generation INTEGER NOT NULL,
        base_generation INTEGER NOT NULL,
        base_manifest_sha256 TEXT NOT NULL,
        key_id TEXT NOT NULL,
        manifest_json TEXT NOT NULL,
        ops_json TEXT NOT NULL,
        signature TEXT NOT NULL,
        bytes INTEGER NOT NULL,
        full_bytes INTEGER NOT NULL,
        packed INTEGER NOT NULL,
        full_packed INTEGER NOT NULL,
        created_at INTEGER NOT NULL,
        PRIMARY KEY(target_generation, base_manifest_sha256)
    )');
}

/**
 * The steps from one decoded document to another: ["d", path] removes a member, ["s", path, value] sets one. Objects are compared by
 * member and lists of the same length by position; a list whose length changed is sent whole. Both sides are decoded with objects as
 * stdClass, so an empty object never becomes an empty list.
 *
 * @return list<array>
 */
function m3DeltaOps(mixed $from, mixed $to, array $path = []): array
{
    if ($from instanceof stdClass && $to instanceof stdClass && count($path) < M3_DELTA_MAX_DEPTH) {
        [$a, $b, $ops] = [get_object_vars($from), get_object_vars($to), []];
        foreach (array_keys(array_diff_key($a, $b)) as $key) $ops[] = ['d', [...$path, (string) $key]];
        foreach ($b as $key => $value) $ops = [...$ops, ...(array_key_exists($key, $a) ? m3DeltaOps($a[$key], $value, [...$path, (string) $key]) : [['s', [...$path, (string) $key], $value]])];
        return $ops;
    }
    if (is_array($from) && is_array($to) && count($from) === count($to) && count($path) < M3_DELTA_MAX_DEPTH) {
        $ops = [];
        foreach ($to as $i => $value) $ops = [...$ops, ...m3DeltaOps($from[$i], $value, [...$path, $i])];
        return $ops;
    }
    return m3CanonicalJson($from) === m3CanonicalJson($to) ? [] : [['s', $path, $to]];
}

/** Applies the steps to a copy of the base. The publisher proves every difference this way before it is signed. */
function m3DeltaApply(stdClass $base, array $ops): stdClass
{
    $doc = json_decode(json_encode($base, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    foreach ($ops as $op) {
        [$kind, $path] = $op;
        if (!is_array($path) || count($op) !== (['s' => 3, 'd' => 2][$kind] ?? 0)) throw new InvalidArgumentException('Unknown step.');
        $last = array_pop($path);
        if ($last === null) throw new InvalidArgumentException('A step may not replace the whole document.');
        $at = &$doc;
        foreach ($path as $key) {
            if ($at instanceof stdClass && is_string($key) && property_exists($at, $key)) $at = &$at->{$key};
            elseif (is_array($at) && is_int($key) && array_key_exists($key, $at)) $at = &$at[$key];
            else throw new InvalidArgumentException('A step names a place that is not there.');
        }
        if ($at instanceof stdClass && is_string($last)) {
            if ($kind === 's') $at->{$last} = $op[2];
            elseif (property_exists($at, $last)) unset($at->{$last});
            else throw new InvalidArgumentException('A step removes a member that is not there.');
        } elseif (is_array($at) && is_int($last) && array_key_exists($last, $at) && $kind === 's') $at[$last] = $op[2];
        else throw new InvalidArgumentException('A step does not fit the document.');
        unset($at);
    }
    return $doc;
}

/** The release exactly as the feed sends it, decoded with objects kept apart from lists. */
function m3DeltaDocument(array $row): stdClass
{
    return json_decode(encode(m3ReleaseEnvelope($row)), false, 512, JSON_THROW_ON_ERROR);
}

function m3DeltaBody(string $manifest, string $signature, string $ops, stdClass $target): string
{
    return json_encode(['version' => 1, 'kind' => 'madar-config-delta', 'delta' => json_decode($manifest, false, 64, JSON_THROW_ON_ERROR), 'signature' => $signature,
        'ops' => json_decode($ops, false, 512, JSON_THROW_ON_ERROR), 'target' => ['manifest' => $target->manifest, 'signature' => $target->signature]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * Makes the differences for a release that has just gone live, from the last few releases a device may still hold. A difference that cannot
 * be made is only skipped: the release itself is already complete and signed.
 *
 * @return list<array{base: int, bytes: int, full: int}>
 */
function m3DeltaBuildInTransaction(PDO $db, array $target, ?int $now = null): array
{
    m3DeltaTables($db);
    $made = [];
    try {
        [$keyId, $pem] = m3ResolveSigner($db);
        $key = m3KeyRow($db, $keyId);
        $now ??= time();
        if ($key === null || !m3KeyEligibility($key, (string) $target['channel'], $now, $now)[0]) return [];
        $document = m3DeltaDocument($target);
        $full = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $q = $db->prepare('SELECT * FROM m3_releases WHERE channel = ? AND platform = ? AND renderer = ? AND schema_version = ? AND status = "superseded" AND activated_at IS NOT NULL AND generation < ?
            AND min_app_build <= CAST(COALESCE(?, 2100000000) AS INTEGER) AND COALESCE(max_app_build, 2100000000) >= CAST(? AS INTEGER) ORDER BY generation DESC LIMIT ' . M3_DELTA_BASES);
        $q->execute([$target['channel'], $target['platform'], $target['renderer'], $target['schema_version'], $target['generation'], $target['max_app_build'], $target['min_app_build']]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $base) {
            $from = m3DeltaDocument($base);
            $ops = m3DeltaOps($from->payload, $document->payload);
            $opsJson = m3CanonicalJson($ops);
            if ($ops === [] || count($ops) > M3_DELTA_MAX_OPS || strlen($opsJson) > M3_DELTA_MAX_BYTES) continue;
            if (hash('sha256', m3CanonicalJson(m3DeltaApply($from->payload, json_decode($opsJson, false, 512, JSON_THROW_ON_ERROR)))) !== $target['payload_sha256']) continue;
            $manifest = m3CanonicalJson([
                'schemaVersion' => (int) $target['schema_version'], 'kind' => 'madar-config-delta-manifest', 'capability' => M3_DELTA_CAPABILITY,
                'channel' => (string) $target['channel'], 'platform' => (string) $target['platform'], 'renderer' => (string) $target['renderer'],
                'baseGeneration' => (int) $base['generation'], 'baseManifestSha256' => (string) $base['manifest_sha256'], 'basePayloadSha256' => (string) $base['payload_sha256'],
                'targetGeneration' => (int) $target['generation'], 'targetManifestSha256' => (string) $target['manifest_sha256'], 'targetPayloadSha256' => (string) $target['payload_sha256'],
                'opsSha256' => hash('sha256', $opsJson), 'issuedAt' => $now, 'keyId' => $keyId, 'algorithm' => 'RS256',
            ]);
            $signature = m3SignBytes($manifest, $pem);
            $body = m3DeltaBody($manifest, $signature, $opsJson, $document);
            [$packed, $fullPacked] = [strlen(gzencode($body, 6)), strlen(gzencode($full, 6))];
            // Worth it only when it is clearly smaller, both as it is and compressed on the way.
            if (strlen($body) * 5 > strlen($full) * 4 || $packed * 5 > $fullPacked * 4) continue;
            $db->prepare('INSERT OR REPLACE INTO m3_release_deltas(target_generation, base_generation, base_manifest_sha256, key_id, manifest_json, ops_json, signature, bytes, full_bytes, packed, full_packed, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([(int) $target['generation'], (int) $base['generation'], (string) $base['manifest_sha256'], $keyId, $manifest, $opsJson, $signature, strlen($body), strlen($full), $packed, $fullPacked, $now]);
            $made[] = ['base' => (int) $base['generation'], 'bytes' => strlen($body), 'full' => strlen($full)];
        }
        // Differences to releases that are no longer live cannot be asked for: they are derived rows, made again from the releases at any time.
        $db->prepare('DELETE FROM m3_release_deltas WHERE target_generation IN (SELECT generation FROM m3_releases WHERE channel = ? AND platform = ? AND renderer = ? AND status <> "published")')
            ->execute([$target['channel'], $target['platform'], $target['renderer']]);
    } catch (Throwable $failure) {
        error_log('Madar M3 delta: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
    }
    return $made;
}

/** The difference from the release a device says it holds to the one being served, or null for the complete release. */
function m3DeltaFor(PDO $db, array $target, mixed $base, int $now): ?string
{
    if (!is_string($base) || preg_match('/^[a-f0-9]{64}$/D', $base) !== 1 || $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'm3_release_deltas'")->fetchColumn() === false) return null;
    try {
        $q = $db->prepare('SELECT * FROM m3_release_deltas WHERE target_generation = ? AND base_manifest_sha256 = ?');
        $q->execute([(int) $target['generation'], $base]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $manifest = json_decode((string) $row['manifest_json'], true, 64, JSON_THROW_ON_ERROR);
        $key = m3KeyRow($db, (string) $row['key_id']);
        if ($key === null || ($manifest['targetManifestSha256'] ?? null) !== $target['manifest_sha256'] || ($manifest['opsSha256'] ?? null) !== hash('sha256', (string) $row['ops_json'])
            || !m3KeyEligibility($key, (string) $target['channel'], (int) ($manifest['issuedAt'] ?? 0), $now)[0]
            || !m3VerifyBytes((string) $row['manifest_json'], (string) $row['signature'], is_array($key['jwk'] ?? null) ? $key['jwk'] : [])) return null;
        return m3DeltaBody((string) $row['manifest_json'], (string) $row['signature'], (string) $row['ops_json'], m3DeltaDocument($target));
    } catch (Throwable) {
        return null;
    }
}

/** What the differences of one live release save, for its row on the releases page. @return list<array{base: int, bytes: int, full: int, packed: int, fullPacked: int}> */
function m3DeltaList(PDO $db, int $generation): array
{
    m3DeltaTables($db);
    $q = $db->prepare('SELECT base_generation AS "base", bytes, full_bytes AS "full", packed, full_packed AS "fullPacked" FROM m3_release_deltas WHERE target_generation = ? ORDER BY base_generation DESC');
    $q->execute([$generation]);
    return array_map(static fn (array $r): array => array_map('intval', $r), $q->fetchAll(PDO::FETCH_ASSOC));
}
