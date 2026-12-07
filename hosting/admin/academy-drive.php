<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';

/*
 * Google Drive source for the Academy (CMP-05). Read-only.
 *
 *  - Access is a Google service account with the single scope drive.readonly. The owner shares the Academy
 *    folder with the service account's e-mail address ("Viewer"). The key file is uploaded to the host by the
 *    owner (outside the web root, mode 0600); it never enters the repository, a chat, the database or a log.
 *  - Only fixed Google hosts are ever called; file and folder ids are validated before they enter a URL.
 *  - A scan mirrors the folder tree into academy_drive_files (id, name, path, revision markers). It never
 *    changes content. Jobs are resumable: the cursor lives in the database and each run has a time/call budget.
 *  - Transient failures (429, 5xx, network) retry with exponential backoff; everything else fails once and is
 *    recorded against the file so it can be retried on purpose.
 */

const ACADEMY_DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.readonly';
const ACADEMY_DRIVE_FOLDER_MIME = 'application/vnd.google-apps.folder';
const ACADEMY_DRIVE_DOC_MIME = 'application/vnd.google-apps.document';
const ACADEMY_DRIVE_MAX_ATTEMPTS = 5;
const ACADEMY_DRIVE_MAX_DEPTH = 8;
const ACADEMY_DRIVE_MAX_FILES = 20000;
const ACADEMY_DRIVE_MAX_DOC_BYTES = 8 * 1024 * 1024;

function academyDriveId(string $id): bool
{
    return preg_match('/^[A-Za-z0-9_-]{10,128}$/', $id) === 1;
}

/** Where the owner puts the service-account key: a constant, an environment variable, or next to the database. */
function academyDriveCredentialsPath(?string $dbDir = null): string
{
    if (defined('ACADEMY_DRIVE_CREDENTIALS')) return (string) constant('ACADEMY_DRIVE_CREDENTIALS');
    $env = getenv('MADAR_DRIVE_CREDENTIALS');
    if (is_string($env) && $env !== '') return $env;
    // Next to library.sqlite3: the private folder outside the web root (storage()). Never inside the web root.
    $dir = $dbDir ?? (function_exists('storage') ? storage() : (defined('DB_DIR') ? (string) constant('DB_DIR') : __DIR__));
    return rtrim($dir, '/') . '/drive-service-account.json';
}

/** What the dashboard may say about the setup without revealing anything secret. */
function academyDriveSetupStatus(?string $path = null): array
{
    $path ??= academyDriveCredentialsPath();
    if (!is_file($path)) return ['configured' => false, 'reason' => 'no key file at the expected place on the host'];
    clearstatcache(true, $path);
    $perms = @fileperms($path);
    $warn = $perms !== false && ($perms & 0o077) !== 0 ? 'the key file is readable by other users; set it to 0600' : '';
    $json = json_decode((string) @file_get_contents($path), true);
    if (!is_array($json) || ($json['type'] ?? '') !== 'service_account' || !isset($json['client_email'], $json['private_key'])) {
        return ['configured' => false, 'reason' => 'the key file is not a service-account key'];
    }
    return ['configured' => true, 'shareWith' => (string) $json['client_email'], 'scope' => ACADEMY_DRIVE_SCOPE, 'warning' => $warn];
}

/** Source of Drive data. The real one talks to Google; tests use academyFakeDrive. */
interface AcademyDriveClient
{
    /** @return array{files: list<array<string, mixed>>, next: ?string} one page of a folder's children */
    public function listFolder(string $folderId, ?string $pageToken): array;
    /** @return array<string, mixed> the Google Docs API document JSON */
    public function exportDocument(string $fileId): array;
    /** Streams a binary file to $path; returns the byte count. Refuses to exceed $maxBytes. */
    public function downloadTo(string $fileId, string $path, int $maxBytes): int;
}

/** Calls $work, retrying transient failures with exponential backoff (and jitter). */
function academyDriveRetry(callable $work, ?callable $sleep = null, int $attempts = ACADEMY_DRIVE_MAX_ATTEMPTS): mixed
{
    $sleep ??= static function (float $s): void { usleep((int) ($s * 1_000_000)); };
    for ($try = 1;; $try++) {
        try {
            return $work();
        } catch (AcademyDriveTransient $e) {
            if ($try >= $attempts) throw new RuntimeException('Drive kept failing after ' . $try . ' attempts: ' . $e->getMessage());
            $sleep(min(30.0, 0.5 * (2 ** ($try - 1))) + mt_rand(0, 250) / 1000);
        }
    }
}

final class AcademyDriveTransient extends RuntimeException {}

/** Production client: service-account JWT, REST calls over curl. $http is injectable for tests. */
final class AcademyGoogleDrive implements AcademyDriveClient
{
    private ?string $token = null;
    private int $tokenUntil = 0;
    /** @var callable */
    private $http;
    /** @var callable */
    private $sleep;

    public function __construct(private readonly array $key, ?callable $http = null, ?callable $sleep = null)
    {
        $this->http = $http ?? [self::class, 'curl'];
        $this->sleep = $sleep ?? static function (float $s): void { usleep((int) ($s * 1_000_000)); };
    }

    public static function fromFile(string $path, ?callable $http = null): self
    {
        $key = json_decode((string) @file_get_contents($path), true);
        if (!is_array($key) || ($key['type'] ?? '') !== 'service_account') throw new RuntimeException('Drive is not configured');
        return new self($key, $http);
    }

    /** Signed JWT assertion for the token endpoint (RS256). Exposed for tests. */
    public function assertion(int $now): string
    {
        $b64 = static fn(string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
        $claims = $b64(json_encode(['iss' => $this->key['client_email'], 'scope' => ACADEMY_DRIVE_SCOPE,
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600], JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!openssl_sign("{$head}.{$claims}", $signature, (string) $this->key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Drive key could not sign');
        }
        return "{$head}.{$claims}." . $b64($signature);
    }

    private function accessToken(): string
    {
        if ($this->token !== null && time() < $this->tokenUntil - 60) return $this->token;
        $body = http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $this->assertion(time())]);
        [$status, $raw] = ($this->http)('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], $body, null);
        $json = json_decode((string) $raw, true);
        if ($status !== 200 || !is_array($json) || !isset($json['access_token'])) throw new RuntimeException("Drive sign-in failed (HTTP {$status})");
        $this->token = (string) $json['access_token'];
        $this->tokenUntil = time() + (int) ($json['expires_in'] ?? 3000);
        return $this->token;
    }

    /** @return array{0:int,1:string} */
    private function call(string $url, ?string $sinkPath = null): array
    {
        if (preg_match('#^https://(www\.googleapis\.com|docs\.googleapis\.com)/#', $url) !== 1) throw new RuntimeException('Refusing to call a host that is not Google');
        return academyDriveRetry(function () use ($url, $sinkPath): array {
            [$status, $raw] = ($this->http)('GET', $url, ['Authorization: Bearer ' . $this->accessToken()], null, $sinkPath);
            if ($status === 429 || $status >= 500 || $status === 0) throw new AcademyDriveTransient("HTTP {$status}");
            if ($status === 401) { $this->token = null; throw new AcademyDriveTransient('HTTP 401'); }
            if ($status >= 400) throw new RuntimeException("Drive refused the request (HTTP {$status})");
            return [$status, (string) $raw];
        }, $this->sleep);
    }

    public function listFolder(string $folderId, ?string $pageToken): array
    {
        if (!academyDriveId($folderId)) throw new InvalidArgumentException('invalid folder id');
        $query = ['q' => "'{$folderId}' in parents and trashed = false", 'pageSize' => 100, 'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true', 'orderBy' => 'name',
            'fields' => 'nextPageToken,files(id,name,mimeType,modifiedTime,version,md5Checksum,size)'];
        if ($pageToken !== null && $pageToken !== '') $query['pageToken'] = $pageToken;
        [, $raw] = $this->call('https://www.googleapis.com/drive/v3/files?' . http_build_query($query));
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException('Drive answered with something that is not JSON');
        return ['files' => (array) ($json['files'] ?? []), 'next' => $json['nextPageToken'] ?? null];
    }

    public function exportDocument(string $fileId): array
    {
        if (!academyDriveId($fileId)) throw new InvalidArgumentException('invalid file id');
        [, $raw] = $this->call('https://docs.googleapis.com/v1/documents/' . rawurlencode($fileId) . '?includeTabsContent=true');
        if (strlen($raw) > ACADEMY_DRIVE_MAX_DOC_BYTES) throw new RuntimeException('document is larger than the import limit');
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException('Docs answered with something that is not JSON');
        return $json;
    }

    public function downloadTo(string $fileId, string $path, int $maxBytes): int
    {
        if (!academyDriveId($fileId)) throw new InvalidArgumentException('invalid file id');
        $this->call('https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '?alt=media&supportsAllDrives=true', $path);
        $size = (int) @filesize($path);
        if ($size > $maxBytes) { @unlink($path); throw new RuntimeException('file is larger than the allowed size'); }
        return $size;
    }

    /** Default transport. A sink path streams the body to disk instead of memory. @return array{0:int,1:string} */
    public static function curl(string $method, string $url, array $headers, ?string $body, ?string $sink): array
    {
        $ch = curl_init($url);
        $out = $sink !== null ? fopen($sink, 'wb') : null;
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => $out === null]);
        if ($out !== null) curl_setopt($ch, CURLOPT_FILE, $out);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (is_resource($out)) fclose($out);
        return [$status, $out === null ? (is_string($raw) ? $raw : '') : ''];
    }
}

/** In-memory Drive for tests: $tree maps folder id => list of file rows; $docs maps id => Docs JSON; $blobs id => bytes. */
final class AcademyFakeDrive implements AcademyDriveClient
{
    public int $calls = 0;
    /** @var array<string, int> failures to inject: key "list:<id>" or "doc:<id>", value = how many times to throw first */
    public array $fail = [];

    public function __construct(public array $tree = [], public array $docs = [], public array $blobs = [], public int $pageSize = 100) {}

    private function maybeFail(string $key): void
    {
        if (($this->fail[$key] ?? 0) > 0) { $this->fail[$key]--; throw new AcademyDriveTransient('injected'); }
    }

    public function listFolder(string $folderId, ?string $pageToken): array
    {
        $this->calls++;
        $this->maybeFail("list:{$folderId}");
        $all = $this->tree[$folderId] ?? [];
        $offset = $pageToken === null || $pageToken === '' ? 0 : (int) $pageToken;
        $page = array_slice($all, $offset, $this->pageSize);
        $next = $offset + $this->pageSize < count($all) ? (string) ($offset + $this->pageSize) : null;
        return ['files' => $page, 'next' => $next];
    }

    public function exportDocument(string $fileId): array
    {
        $this->calls++;
        $this->maybeFail("doc:{$fileId}");
        if (!isset($this->docs[$fileId])) throw new RuntimeException('Drive refused the request (HTTP 404)');
        return $this->docs[$fileId];
    }

    public function downloadTo(string $fileId, string $path, int $maxBytes): int
    {
        $this->calls++;
        $this->maybeFail("blob:{$fileId}");
        if (!isset($this->blobs[$fileId])) throw new RuntimeException('Drive refused the request (HTTP 404)');
        if (strlen($this->blobs[$fileId]) > $maxBytes) throw new RuntimeException('file is larger than the allowed size');
        file_put_contents($path, $this->blobs[$fileId]);
        return strlen($this->blobs[$fileId]);
    }
}

/** (lesson id, part) from a Drive file name. Parts: article_ar/en, script_ar/en, activity, quiz, flashcards, evidence, review, media, group_source, other. */
function academyDriveClassify(string $name, string $mime): array
{
    $lesson = preg_match('/\b((?:FND|INT|ADV)-(?:AQD|PUR|SAL|FST|ZAK|HAD|HAJ|ETH|QUR|USL)-\d{2})\b/u', $name, $m) === 1 ? $m[1] : null;
    if (preg_match('/\.(mp3|mp4|png|jpe?g|webp|pdf)$/i', $name) === 1) return [$lesson, 'media'];
    $n = mb_strtolower($name);
    if (str_starts_with($name, 'REL-ACADEMY-EVIDENCE') || str_contains($n, 'json source')) return [null, 'group_source'];
    $part = 'other';
    if (preg_match('/voiceover[\s-]*ar|نص التسجيل العربي/u', $n)) $part = 'script_ar';
    elseif (preg_match('/voiceover[\s-]*en|recording script/u', $n)) $part = 'script_en';
    elseif (preg_match('/lesson[\s-]*ar|المقال العربي/u', $n)) $part = 'article_ar';
    elseif (preg_match('/lesson[\s-]*en|english article/u', $n)) $part = 'article_en';
    elseif (str_contains($n, 'activity') || str_contains($n, 'نشاط')) $part = 'activity';
    elseif (str_contains($n, 'quiz') || str_contains($n, 'اختبار')) $part = 'quiz';
    elseif (str_contains($n, 'flashcard') || str_contains($n, 'بطاقات')) $part = 'flashcards';
    elseif (str_contains($n, 'evidence') || str_contains($n, 'الأدلة')) $part = 'evidence';
    elseif (str_contains($n, 'review') && $mime === ACADEMY_DRIVE_DOC_MIME) $part = 'review';
    return [$lesson, $part];
}

// ---------- jobs ----------

function academyJobLog(PDO $db, string $jobId, string $level, string $message, string $fileId = ''): void
{
    $db->prepare('INSERT INTO academy_import_log(job_id, level, message, file_id, at) VALUES (?,?,?,?,?)')
        ->execute([$jobId, $level, mb_substr($message, 0, 500), $fileId, time()]);
}

function academyJobCreate(PDO $db, string $kind, array $scope, string $actor): string
{
    $id = 'job-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $now = time();
    $db->prepare('INSERT INTO academy_import_jobs(id, kind, scope, status, actor, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$id, $kind, json_encode($scope, JSON_UNESCAPED_UNICODE), 'queued', $actor, $now, $now]);
    academyJobLog($db, $id, 'info', "created {$kind} job");
    return $id;
}

function academyJobGet(PDO $db, string $id): ?array
{
    $row = $db->prepare('SELECT * FROM academy_import_jobs WHERE id = ?');
    $row->execute([$id]);
    $job = $row->fetch(PDO::FETCH_ASSOC);
    if (!is_array($job)) return null;
    foreach (['scope', 'cursor', 'counts'] as $field) $job[$field] = json_decode((string) $job[$field], true) ?: [];
    return $job;
}

function academyJobSave(PDO $db, string $id, string $status, array $cursor, array $counts, string $error = ''): void
{
    $done = in_array($status, ['done', 'failed'], true);
    $db->prepare('UPDATE academy_import_jobs SET status=?, cursor=?, counts=?, error=?, updated_at=?, finished_at=? WHERE id=?')
        ->execute([$status, json_encode($cursor), json_encode($counts), mb_substr($error, 0, 500), time(), $done ? time() : null, $id]);
}

/** @return list<array<string, mixed>> newest first; pageable. */
function academyJobList(PDO $db, int $limit = 20, int $offset = 0, ?string $kind = null): array
{
    $sql = 'SELECT id, kind, status, counts, actor, created_at, updated_at, finished_at, error FROM academy_import_jobs'
        . ($kind !== null ? ' WHERE kind = ?' : '') . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?';
    $stmt = $db->prepare($sql);
    $stmt->execute($kind !== null ? [$kind, max(1, min(100, $limit)), max(0, $offset)] : [max(1, min(100, $limit)), max(0, $offset)]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) $row['counts'] = json_decode((string) $row['counts'], true) ?: [];
    return $rows;
}

function academyJobLogLines(PDO $db, string $jobId, int $after = 0, int $limit = 200): array
{
    $stmt = $db->prepare('SELECT id, level, message, file_id, at FROM academy_import_log WHERE job_id = ? AND id > ? ORDER BY id LIMIT ?');
    $stmt->execute([$jobId, $after, max(1, min(500, $limit))]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------- scan ----------

/** Starts a scan of one Drive folder tree. The job is resumable; run it with academyDriveScanStep. */
function academyDriveScanStart(PDO $db, string $rootId, string $actor): string
{
    if (!academyDriveId($rootId)) throw new InvalidArgumentException('invalid folder id');
    $id = academyJobCreate($db, 'scan', ['root' => $rootId], $actor);
    academyJobSave($db, $id, 'running', ['queue' => [['id' => $rootId, 'path' => '', 'depth' => 0]], 'page' => null, 'started' => time()],
        ['folders' => 0, 'files' => 0, 'new' => 0, 'changed' => 0, 'unchanged' => 0, 'removed' => 0]);
    return $id;
}

/**
 * Advances a scan until the call or time budget is spent. Safe to call repeatedly (resume) and after a crash:
 * the cursor is saved after every page. Returns the job.
 */
function academyDriveScanStep(PDO $db, AcademyDriveClient $drive, string $jobId, int $maxCalls = 40, float $maxSeconds = 20.0): array
{
    $job = academyJobGet($db, $jobId);
    if ($job === null || $job['kind'] !== 'scan') throw new InvalidArgumentException('unknown scan job');
    if ($job['status'] !== 'running' && $job['status'] !== 'paused') return $job;
    $root = (string) $job['scope']['root'];
    $cursor = $job['cursor'];
    $counts = $job['counts'];
    $started = microtime(true);
    $calls = 0;
    while ($cursor['queue'] !== [] && $calls < $maxCalls && (microtime(true) - $started) < $maxSeconds) {
        $folder = $cursor['queue'][0];
        try {
            $page = $drive->listFolder((string) $folder['id'], $cursor['page'] ?? null);
        } catch (Throwable $e) {
            academyJobLog($db, $jobId, 'error', 'listing ' . $folder['path'] . ' failed: ' . $e->getMessage(), (string) $folder['id']);
            academyJobSave($db, $jobId, 'failed', $cursor, $counts, $e->getMessage());
            return academyJobGet($db, $jobId) ?? $job;
        }
        $calls++;
        academyTx($db, function () use ($db, $jobId, $page, $folder, $root, &$counts, &$cursor): void {
            foreach ($page['files'] as $file) {
                $mime = (string) ($file['mimeType'] ?? '');
                $name = (string) ($file['name'] ?? '');
                $fid = (string) ($file['id'] ?? '');
                if (!academyDriveId($fid) || $name === '') continue;
                $path = ($folder['path'] === '' ? '' : $folder['path'] . '/') . $name;
                if ($mime === ACADEMY_DRIVE_FOLDER_MIME) {
                    $counts['folders']++;
                    if ($folder['depth'] < ACADEMY_DRIVE_MAX_DEPTH) $cursor['queue'][] = ['id' => $fid, 'path' => $path, 'depth' => $folder['depth'] + 1];
                    continue;
                }
                if ($counts['files'] >= ACADEMY_DRIVE_MAX_FILES) continue;
                $counts['files']++;
                [$lesson, $part] = academyDriveClassify($name, $mime);
                $state = academyDriveUpsert($db, $jobId, $root, (string) $folder['id'], $fid, $name, $path, $mime, $file, $lesson, $part);
                $counts[$state]++;
            }
        });
        if ($page['next'] !== null) {
            $cursor['page'] = $page['next'];
        } else {
            array_shift($cursor['queue']);
            $cursor['page'] = null;
        }
        academyJobSave($db, $jobId, 'running', $cursor, $counts);
    }
    if ($cursor['queue'] === []) {
        $gone = $db->prepare('UPDATE academy_drive_files SET removed = 1, state = \'removed\' WHERE root_id = ? AND seen_job != ? AND removed = 0');
        $gone->execute([$root, $jobId]);
        $counts['removed'] = $gone->rowCount();
        academyJobLog($db, $jobId, 'info', sprintf('scan finished: %d files, %d new, %d changed, %d removed', $counts['files'], $counts['new'], $counts['changed'], $counts['removed']));
        academyJobSave($db, $jobId, 'done', $cursor, $counts);
    }
    return academyJobGet($db, $jobId) ?? $job;
}

/** Inserts or refreshes one file row and returns its change state: new | changed | unchanged. */
function academyDriveUpsert(PDO $db, string $jobId, string $root, string $parent, string $fid, string $name, string $path, string $mime, array $file, ?string $lesson, string $part): string
{
    $now = time();
    $fields = [(string) ($file['modifiedTime'] ?? ''), (string) ($file['version'] ?? ''), (string) ($file['md5Checksum'] ?? ''), (int) ($file['size'] ?? 0)];
    $row = $db->prepare('SELECT modified_time, version, md5, imported_modified FROM academy_drive_files WHERE file_id = ?');
    $row->execute([$fid]);
    $old = $row->fetch(PDO::FETCH_ASSOC);
    if (!is_array($old)) {
        $db->prepare('INSERT INTO academy_drive_files(file_id, root_id, parent_id, name, path, mime, modified_time, version, md5, size, lesson_id, part, state, first_seen, last_seen, seen_job)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$fid, $root, $parent, $name, $path, $mime, ...$fields, $lesson, $part, 'new', $now, $now, $jobId]);
        return 'new';
    }
    $changed = $old['modified_time'] !== $fields[0] || $old['version'] !== $fields[1] || $old['md5'] !== $fields[2];
    // A file that was imported and is unchanged since stays "unchanged"; one never imported keeps its "new" state.
    $imported = $old['imported_modified'] !== null;
    $state = $changed ? 'changed' : ($imported ? 'unchanged' : 'new');
    $db->prepare('UPDATE academy_drive_files SET root_id=?, parent_id=?, name=?, path=?, mime=?, modified_time=?, version=?, md5=?, size=?, lesson_id=?, part=?, state=?, last_seen=?, seen_job=?, removed=0 WHERE file_id=?')
        ->execute([$root, $parent, $name, $path, $mime, ...$fields, $lesson, $part, $state, $now, $jobId, $fid]);
    return $changed ? 'changed' : ($imported ? 'unchanged' : 'new');
}

/** Inventory page: filters by lesson, part, state. Pageable. */
function academyDriveInventory(PDO $db, array $filter = [], int $limit = 100, int $offset = 0): array
{
    $where = ['removed = 0'];
    $args = [];
    foreach (['lesson_id' => 'lesson', 'part' => 'part', 'state' => 'state', 'root_id' => 'root'] as $column => $key) {
        if (isset($filter[$key]) && $filter[$key] !== '') { $where[] = "{$column} = ?"; $args[] = (string) $filter[$key]; }
    }
    if (isset($filter['prefix']) && $filter['prefix'] !== '') { $where[] = 'lesson_id LIKE ?'; $args[] = preg_replace('/[^A-Z0-9-]/', '', (string) $filter['prefix']) . '%'; }
    $limit = max(1, min(500, $limit));
    $stmt = $db->prepare('SELECT file_id, name, path, mime, modified_time, md5, size, lesson_id, part, state, imported_modified FROM academy_drive_files WHERE '
        . implode(' AND ', $where) . ' ORDER BY path LIMIT ? OFFSET ?');
    $stmt->execute([...$args, $limit, max(0, $offset)]);
    $total = $db->prepare('SELECT COUNT(*) FROM academy_drive_files WHERE ' . implode(' AND ', $where));
    $total->execute($args);
    return ['total' => (int) $total->fetchColumn(), 'items' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/** Counts by part and state for the dashboard and the readiness report. */
function academyDriveSummary(PDO $db): array
{
    $rows = $db->query('SELECT part, state, COUNT(*) c FROM academy_drive_files WHERE removed = 0 GROUP BY part, state')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) $out[$r['part']][$r['state']] = (int) $r['c'];
    return $out;
}
