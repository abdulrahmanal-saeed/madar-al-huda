<?php
declare(strict_types=1);
/*
 * Owner tool: download the relationship graph as JSONL through the connector,
 * resume after any interruption, verify the file and write its manifest.
 * It only reads; it never changes a relationship.
 *
 *   MADAR_MCP_URL = the connector address from the dashboard (it holds the key:
 *                   keep it in the environment, never in a file or a command line)
 *
 *   php hosting/tools/relationships-export.php --out=DIR
 *       [--filter=name=value ...] [--mode=full|compact] [--page-size=100]
 *       [--restart] [--keep-snapshot] [--verify]
 */

const EXPORT_TOOL_VERSION = 1;
const EXPORT_MAX_ATTEMPTS = 6;

/** The call failed for a passing reason; the same call may be sent again. */
final class ExportRetry extends RuntimeException
{
    public function __construct(public readonly string $kind, string $message, public readonly int $retryAfter = 0)
    {
        parent::__construct($kind . ': ' . $message);
    }
}

/** The call was refused; sending it again would not help. */
final class ExportRefused extends RuntimeException
{
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($kind . ': ' . $message);
    }
}

/** Turns one HTTP exchange into the tool's answer, or into a named failure. */
function exportReadResponse(int $status, array $headers, string $body, int $curlError = 0): object
{
    if ($curlError !== 0) {
        throw new ExportRetry($curlError === 28 ? 'TIMEOUT' : 'NETWORK', function_exists('curl_strerror') ? (string) curl_strerror($curlError) : 'request failed');
    }
    $retryAfter = max(0, (int) ($headers['retry-after'] ?? 0));
    $decoded = json_decode($body);
    $message = is_object($decoded) && is_string($decoded->error->message ?? null) ? $decoded->error->message : 'HTTP ' . $status;
    if ($status === 429) throw new ExportRetry('RATE_LIMIT', $message, max(1, $retryAfter));
    if ($status === 408 || $status === 504) throw new ExportRetry('TIMEOUT', $message, $retryAfter);
    if ($status >= 500) throw new ExportRetry('SERVER', $message, $retryAfter);
    if ($status === 404) throw new ExportRefused('CONNECTOR_NOT_FOUND', 'the connector address is wrong or its key was revoked');
    if ($status !== 200 || !is_object($decoded)) throw new ExportRefused('HTTP_' . $status, $message);
    if (isset($decoded->error)) throw new ExportRefused('RPC', $message);
    $result = $decoded->result ?? null;
    if (!is_object($result)) throw new ExportRetry('SERVER', 'the answer had no result');
    if (($result->isError ?? false) === true) {
        $text = (string) ($result->content[0]->text ?? 'tool error');
        $code = preg_match('/^([A-Z_]{4,40}):/', $text, $match) === 1 ? $match[1] : 'TOOL_ERROR';
        $text = preg_replace('/^[A-Z_]{4,40}:\s*/', '', $text);
        if ($code === 'TIMEOUT' || $code === 'RATE_LIMITED') throw new ExportRetry($code, $text, $retryAfter);
        throw new ExportRefused($code, $text);
    }
    if (!is_object($result->structuredContent ?? null)) throw new ExportRetry('SERVER', 'the answer had no content');
    return $result->structuredContent;
}

/** @return callable(array): object one relationships_export call */
function exportHttpTransport(string $url): callable
{
    $parts = parse_url($url);
    $local = in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true);
    if (($parts['scheme'] ?? '') !== 'https' && !$local) throw new ExportRefused('CONFIG', 'MADAR_MCP_URL must be an https address');
    if (!function_exists('curl_init')) throw new ExportRefused('CONFIG', 'the PHP curl extension is required');
    return static function (array $arguments) use ($url): object {
        static $id = 0;
        $headers = [];
        $request = curl_init($url);
        curl_setopt_array($request, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180, CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_USERAGENT => 'madar-relationship-export/' . EXPORT_TOOL_VERSION,
            CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'tools/call',
                'params' => ['name' => 'relationships_export', 'arguments' => $arguments]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                $pair = explode(':', $line, 2);
                if (count($pair) === 2) $headers[strtolower(trim($pair[0]))] = trim($pair[1]);
                return strlen($line);
            },
        ]);
        $body = curl_exec($request);
        $error = curl_errno($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);
        return exportReadResponse($status, $headers, is_string($body) ? $body : '', $error);
    };
}

/** Every call here is a read of a frozen copy, so repeating it is safe. */
function exportCall(callable $transport, array $arguments, callable $wait, callable $say): object
{
    $attempt = 0;
    while (true) {
        try {
            return $transport($arguments);
        } catch (ExportRetry $retry) {
            // A rate limit is an instruction to wait, not a failed attempt.
            $limited = $retry->kind === 'RATE_LIMIT' || $retry->kind === 'RATE_LIMITED';
            if (!$limited && ++$attempt >= EXPORT_MAX_ATTEMPTS) throw $retry;
            $seconds = $retry->retryAfter > 0 ? $retry->retryAfter : min(60, 2 ** $attempt);
            $say($retry->kind . ': waiting ' . $seconds . ' s, then repeating the same page');
            $wait($seconds);
        }
    }
}

function exportLine(mixed $record): string
{
    return json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

function exportWriteJson(string $path, array $data): void
{
    $temporary = $path . '.tmp';
    if (file_put_contents($temporary, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n") === false
        || !rename($temporary, $path)) {
        throw new ExportRefused('DISK', 'could not write ' . basename($path));
    }
}

/** Reads the saved file back and counts what is really in it. */
function exportInspect(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) throw new ExportRefused('DISK', 'could not read ' . basename($path));
    $ids = hash_init('sha256');
    $seen = [];
    $duplicates = [];
    $groups = ['byOrigin' => [], 'byRelationType' => [], 'byPublicationStatus' => [], 'sourceStores' => []];
    $count = 0;
    while (($line = fgets($handle)) !== false) {
        $record = json_decode($line);
        if (!is_object($record) || !is_string($record->id ?? null) || !str_ends_with($line, "\n")) {
            throw new ExportRefused('CORRUPT_FILE', 'line ' . ($count + 1) . ' is not a complete record');
        }
        $count++;
        hash_update($ids, $record->id . "\n");
        if (isset($seen[$record->id])) $duplicates[$record->id] = true;
        $seen[$record->id] = true;
        foreach (['byOrigin' => 'origin', 'byRelationType' => 'relationType', 'byPublicationStatus' => 'publicationStatus',
            'sourceStores' => 'sourceStore'] as $group => $field) {
            $value = (string) ($record->$field ?? '');
            $groups[$group][$value] = ($groups[$group][$value] ?? 0) + 1;
        }
    }
    fclose($handle);
    foreach ($groups as &$group) ksort($group);
    unset($group);
    return ['records' => $count, 'uniqueCount' => count($seen), 'duplicateIds' => array_keys($duplicates), 'ids' => $seen,
        'idsSha256' => hash_final($ids), 'fileSize' => (int) filesize($path), 'sha256' => (string) hash_file('sha256', $path)] + $groups;
}

/** The manifest of a finished (or unfinished) download, judged from the file itself. */
function exportManifest(array $state, array $found, array $missing, bool $finished): array
{
    $server = $state['session'];
    $expected = (int) $server['totalMatchingRecords'];
    $checks = [
        'allPagesRead' => $finished,
        'uniqueCountEqualsTotal' => $found['uniqueCount'] === $expected,
        'recordCountEqualsTotal' => $found['records'] === $expected,
        'noDuplicateIds' => $found['duplicateIds'] === [],
        'idsMatchServer' => $found['idsSha256'] === $server['idsSha256'],
        'fileMatchesServerSha256' => $found['sha256'] === $server[$state['mode'] === 'compact' ? 'compactRecordsSha256' : 'recordsSha256'],
    ];
    $complete = !in_array(false, $checks, true);
    return [
        'manifestVersion' => EXPORT_TOOL_VERSION, 'snapshotId' => $server['snapshotId'],
        'schemaVersion' => $server['relationshipSchemaVersion'], 'generatedAt' => $server['generatedAt'],
        'filters' => (object) $state['filters'], 'sortOrder' => $server['sortOrder'], 'snapshotConsistency' => $server['snapshotConsistency'],
        'sourceStores' => (object) $found['sourceStores'], 'mode' => $state['mode'],
        'totalMatchingRecords' => $expected, 'totalRecords' => $found['records'], 'uniqueCount' => $found['uniqueCount'],
        'duplicateIds' => $found['duplicateIds'], 'missingIds' => $missing,
        'totalPages' => $finished ? $state['completedPages'] : null, 'completedPages' => $state['completedPages'],
        'pageSize' => $state['pageSize'], 'firstCursor' => $state['firstCursor'], 'lastCursor' => $state['lastCursor'],
        'byOrigin' => (object) $found['byOrigin'], 'byRelationType' => (object) $found['byRelationType'],
        'byPublicationStatus' => (object) $found['byPublicationStatus'],
        'fileSize' => $found['fileSize'], 'SHA256' => $found['sha256'], 'idsSha256' => $found['idsSha256'],
        'startedAt' => $state['startedAt'], 'completedAt' => $complete ? gmdate('c') : null,
        'completionStatus' => $complete ? 'complete' : ($finished ? 'failed_verification' : 'incomplete'),
        'checks' => $checks,
    ];
}

/**
 * Downloads into `$directory`, continuing where an earlier run stopped.
 * `$options`: filters, mode, pageSize, restart, keepSnapshot.
 * @return array the manifest
 */
function exportDownload(callable $transport, string $directory, array $options = [], ?callable $say = null, ?callable $wait = null): array
{
    $say ??= static function (string $line): void {};
    $wait ??= static function (int $seconds): void { sleep($seconds); };
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new ExportRefused('DISK', 'could not create the output folder');
    $statePath = $directory . '/state.json';
    $partPath = $directory . '/relationships.jsonl.part';
    $donePath = $directory . '/relationships.jsonl';
    $manifestPath = $directory . '/manifest.json';
    if (($options['restart'] ?? false) === true) {
        foreach ([$statePath, $partPath, $donePath, $manifestPath] as $path) if (is_file($path) && !unlink($path)) throw new ExportRefused('DISK', 'could not remove ' . basename($path));
    }
    $filters = $options['filters'] ?? [];
    ksort($filters);
    $state = is_file($statePath) ? json_decode((string) file_get_contents($statePath), true) : null;
    if ($state === null) {
        if (is_file($partPath) || is_file($donePath)) throw new ExportRefused('STATE', 'the folder holds a file without its state; use another folder or --restart');
    } else {
        $asked = ($options['filtersGiven'] ?? $filters !== []) ? $filters : $state['filters'];
        if ($asked !== $state['filters'] || (isset($options['mode']) && $options['mode'] !== $state['mode'])) {
            throw new ExportRefused('CURSOR_FILTER_MISMATCH', 'this folder holds an export with other filters or mode; use another folder or --restart');
        }
    }

    if (is_file($donePath)) {
        $manifest = exportManifest($state, exportInspect($donePath), [], true);
        exportWriteJson($manifestPath, $manifest);
        return $manifest;
    }

    $append = static function (array &$state, object $page) use ($partPath, $statePath): void {
        $lines = '';
        foreach ($page->relationships as $record) $lines .= exportLine($record);
        $handle = fopen($partPath, $state['bytes'] === 0 ? 'wb' : 'ab');
        if ($handle === false || fwrite($handle, $lines) !== strlen($lines) || !fflush($handle)) throw new ExportRefused('DISK', 'could not write the records');
        fclose($handle);
        // The state moves only after the records are on disk.
        $state['bytes'] += strlen($lines);
        $state['records'] += count($page->relationships);
        $state['completedPages']++;
        $state['cursor'] = $page->nextCursor;
        $state['lastCursor'] = $page->nextCursor ?? $state['lastCursor'];
        $state['firstCursor'] ??= $page->nextCursor;
        $state['done'] = !$page->hasMore;
        if (!$state['done'] && ($page->nextCursor === null || count($page->relationships) === 0)) throw new ExportRefused('SERVER', 'more records were announced without a way to read them');
        exportWriteJson($statePath, $state);
    };

    if ($state === null) {
        $mode = $options['mode'] ?? 'full';
        $pageSize = (int) ($options['pageSize'] ?? 100);
        $page = exportCall($transport, ['snapshot' => true, 'mode' => $mode, 'pageSize' => $pageSize] + $filters, $wait, $say);
        $session = array_intersect_key((array) $page, array_flip(['snapshotId', 'relationshipSchemaVersion', 'generatedAt', 'expiresAt',
            'sortOrder', 'snapshotConsistency', 'totalMatchingRecords', 'idsSha256', 'recordsSha256', 'compactRecordsSha256']));
        $state = ['filters' => $filters, 'mode' => $mode, 'pageSize' => $pageSize, 'session' => $session, 'cursor' => null,
            'firstCursor' => null, 'lastCursor' => null, 'completedPages' => 0, 'records' => 0, 'bytes' => 0, 'done' => false, 'startedAt' => gmdate('c')];
        $append($state, $page);
        $say('session ' . $session['snapshotId'] . ': ' . $session['totalMatchingRecords'] . ' records');
    } else {
        // A page that was half written when the run stopped is cut off and read again.
        $size = is_file($partPath) ? (int) filesize($partPath) : 0;
        if ($size < $state['bytes']) throw new ExportRefused('CORRUPT_FILE', 'saved pages are missing from the file; use --restart');
        $handle = fopen($partPath, 'cb');
        if ($handle === false || !ftruncate($handle, $state['bytes'])) throw new ExportRefused('DISK', 'could not reopen the file');
        fclose($handle);
        $say('resuming after page ' . $state['completedPages'] . ' (' . $state['records'] . ' records)');
    }
    $snapshotId = $state['session']['snapshotId'];
    while (!$state['done']) {
        $page = exportCall($transport, ['snapshotId' => $snapshotId, 'cursor' => $state['cursor'], 'mode' => $state['mode'],
            'pageSize' => $state['pageSize']] + $state['filters'], $wait, $say);
        $append($state, $page);
        $say('page ' . $state['completedPages'] . ': ' . $state['records'] . ' / ' . $state['session']['totalMatchingRecords']);
    }

    $found = exportInspect($partPath);
    $missing = [];
    if ($found['idsSha256'] !== $state['session']['idsSha256']) {
        // Name what is missing while the frozen copy can still tell us.
        $cursor = null;
        do {
            $arguments = ['snapshotId' => $snapshotId, 'mode' => 'compact', 'pageSize' => 500] + ($cursor === null ? [] : ['cursor' => $cursor]);
            $page = exportCall($transport, $arguments, $wait, $say);
            foreach ($page->relationships as $record) if (!isset($found['ids'][$record->id])) $missing[] = $record->id;
            $cursor = $page->nextCursor;
        } while ($page->hasMore);
    }
    $manifest = exportManifest($state, $found, $missing, true);
    if ($manifest['completionStatus'] === 'complete') {
        if (!rename($partPath, $donePath)) throw new ExportRefused('DISK', 'could not finish the file');
        if (($options['keepSnapshot'] ?? false) !== true) {
            try {
                exportCall($transport, ['snapshotId' => $snapshotId, 'release' => true], $wait, $say);
            } catch (RuntimeException) {
                $say('the session could not be released; it expires by itself');
            }
        }
    }
    exportWriteJson($manifestPath, $manifest);
    return $manifest;
}

function exportMain(array $argv): int
{
    $options = ['filters' => []];
    $out = null;
    $verifyOnly = false;
    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--out=(.+)$/', $argument, $m) === 1) $out = rtrim($m[1], '/\\');
        elseif (preg_match('/^--filter=([A-Za-z]+)=(.*)$/s', $argument, $m) === 1) {
            if (!in_array($m[1], ['sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'publicationStatus', 'origin', 'contentType', 'contentId', 'query'], true)) {
                fwrite(STDERR, "Unknown filter: {$m[1]}\n");
                return 2;
            }
            $options['filters'][$m[1]] = $m[2];
            $options['filtersGiven'] = true;
        } elseif (preg_match('/^--mode=(full|compact)$/', $argument, $m) === 1) $options['mode'] = $m[1];
        elseif (preg_match('/^--page-size=(\d{1,4})$/', $argument, $m) === 1) $options['pageSize'] = max(1, min(2000, (int) $m[1]));
        elseif ($argument === '--restart') $options['restart'] = true;
        elseif ($argument === '--keep-snapshot') $options['keepSnapshot'] = true;
        elseif ($argument === '--verify') $verifyOnly = true;
        else {
            fwrite(STDERR, "Unknown argument\n");
            return 2;
        }
    }
    if ($out === null) {
        fwrite(STDERR, "Usage: php hosting/tools/relationships-export.php --out=DIR [--filter=name=value] [--mode=full|compact] [--page-size=100] [--restart] [--keep-snapshot] [--verify]\n");
        return 2;
    }
    $say = static function (string $line): void { fwrite(STDERR, $line . "\n"); };
    try {
        if ($verifyOnly) {
            $state = is_file($out . '/state.json') ? json_decode((string) file_get_contents($out . '/state.json'), true) : null;
            $file = is_file($out . '/relationships.jsonl') ? $out . '/relationships.jsonl' : $out . '/relationships.jsonl.part';
            if ($state === null || !is_file($file)) throw new ExportRefused('STATE', 'nothing to verify in this folder');
            $manifest = exportManifest($state, exportInspect($file), [], (bool) $state['done']);
        } else {
            $url = getenv('MADAR_MCP_URL');
            if (!is_string($url) || $url === '') throw new ExportRefused('CONFIG', 'set the MADAR_MCP_URL environment variable');
            $manifest = exportDownload(exportHttpTransport($url), $out, $options, $say);
        }
    } catch (RuntimeException | JsonException $failure) {
        $say($failure->getMessage());
        $say('Nothing is lost: run the same command again to continue.');
        return 1;
    }
    $say($manifest['completionStatus'] . ': ' . $manifest['uniqueCount'] . ' unique of ' . $manifest['totalMatchingRecords'] . ', SHA256 ' . $manifest['SHA256']);
    return $manifest['completionStatus'] === 'complete' ? 0 : 1;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) exit(exportMain($argv));
