<?php
declare(strict_types=1);

/*
 * M7: what the monitoring pages share. Everything here is off until MADAR_M7=1, for the dashboard and for cron alike. The tables are only added,
 * and nothing in these pages publishes, deploys or restores: they read, measure and record.
 */

/** Every monitoring page. A page is in the menu only while M7 is on (opsPages()). */
const OPS_PAGES = ['ops_health' => 'صحة المشروع', 'ops_recovery' => 'النسخ والاستعادة', 'ops_deploys' => 'الإصدارات والنشر', 'ops_inbox' => 'صندوق المتابعة', 'app_errors' => 'أخطاء التطبيق'];
const OPS_SECTIONS = ['ops_health', 'ops_recovery', 'ops_deploys', 'ops_inbox', 'app_errors'];

const OPS_SITE = 'https://quran.abdulrahmanalsaeed.com';
/** How long a worker may be silent before it counts as stopped: three turns of a five-minute cron. */
const OPS_WORKER_LATE = 900;

/** Pages that come with M7 and are not about monitoring. */
const M7_PAGES = ['books' => 'مكتبة الكتب'];

function opsEnabled(): bool { return getenv('MADAR_M7') === '1'; }

/** Only the folder Hostinger serves is production. Anywhere else (a copy, a test) nothing outside this machine is asked. */
function opsProduction(): bool
{
    return str_contains(str_replace('\\', '/', __DIR__), '/domains/quran.abdulrahmanalsaeed.com/public_html');
}

function opsEnvironment(): string { return opsProduction() ? 'production' : 'local'; }

function opsTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    // One row while a source stays in the same state; a new one when it changes. So a change is never lost and the table stays small.
    $db->exec("CREATE TABLE IF NOT EXISTS ops_samples(id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, since INTEGER NOT NULL, at INTEGER NOT NULL, state TEXT NOT NULL,
        code TEXT NOT NULL DEFAULT '', ms INTEGER, facts TEXT NOT NULL DEFAULT '{}', n INTEGER NOT NULL DEFAULT 1)");
    $db->exec('CREATE INDEX IF NOT EXISTS ops_samples_source ON ops_samples(source, id)');
    $db->exec("CREATE TABLE IF NOT EXISTS ops_beats(worker TEXT PRIMARY KEY, started_at INTEGER NOT NULL, finished_at INTEGER, ok INTEGER, code TEXT NOT NULL DEFAULT '', runs INTEGER NOT NULL DEFAULT 0, failures INTEGER NOT NULL DEFAULT 0)");
    $done[$db] = true;
}

/** A worker says it began. A run that never says it ended is a run that died. */
function opsBeatStart(PDO $db, string $worker, ?int $now = null): void
{
    opsTables($db);
    $db->prepare('INSERT INTO ops_beats(worker, started_at, runs) VALUES(?, ?, 1) ON CONFLICT(worker) DO UPDATE SET started_at = excluded.started_at, runs = runs + 1')->execute([$worker, $now ?? time()]);
}

function opsBeatEnd(PDO $db, string $worker, bool $ok, string $code = '', ?int $now = null): void
{
    opsTables($db);
    $db->prepare('UPDATE ops_beats SET finished_at = ?, ok = ?, code = ?, failures = ' . ($ok ? '0' : 'failures + 1') . ' WHERE worker = ?')->execute([$now ?? time(), (int) $ok, $code, $worker]);
}

function opsBeat(PDO $db, string $worker): ?array
{
    opsTables($db);
    $q = $db->prepare('SELECT * FROM ops_beats WHERE worker = ?');
    $q->execute([$worker]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $row);
}

/** never | running | died | late | failed | ok */
function opsBeatState(?array $beat, int $now, int $late = OPS_WORKER_LATE): string
{
    if ($beat === null) return 'never';
    $finished = $beat['finished_at'];
    if ($finished === null || $finished < $beat['started_at']) return $now - $beat['started_at'] > $late ? 'died' : ($finished === null ? 'running' : ($beat['ok'] === 0 ? 'failed' : 'ok'));
    if ($now - $finished > $late) return 'late';
    return $beat['ok'] === 0 ? 'failed' : 'ok';
}

/**
 * One GET to an https address of our own or of a service we use: [status or 0, body, milliseconds, reason of a failure].
 * The name is resolved once and pinned to a public address, redirects are not followed, and at most 512 KB is kept.
 * @return array{0: int, 1: string, 2: int, 3: string}
 */
function opsFetch(string $url, array $headers = [], int $seconds = 8): array
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    if (parse_url($url, PHP_URL_SCHEME) !== 'https' || $host === '' || !function_exists('curl_init')) return [0, '', 0, 'no_answer'];
    $ip = gethostbyname($host);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return [0, '', 0, 'no_name'];
    $body = '';
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $seconds, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RESOLVE => ["$host:443:$ip"], CURLOPT_USERAGENT => 'MadarHealth/1', CURLOPT_ENCODING => '',
        CURLOPT_WRITEFUNCTION => static function ($_, string $part) use (&$body): int { $body .= $part; return strlen($body) > 524288 ? 0 : strlen($part); }]);
    $ok = curl_exec($curl);
    $error = curl_errno($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $ms = (int) round(1000 * (float) curl_getinfo($curl, CURLINFO_TOTAL_TIME));
    curl_close($curl);
    if ($ok === false && $error !== CURLE_WRITE_ERROR) return [0, '', $ms, $error === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'no_answer'];
    return [$status, $body, $ms, ''];
}

/** "منذ 5 دقائق" — always beside the exact time, never instead of it. */
function opsAge(int $seconds): string
{
    if ($seconds < 60) return m2L('الآن', 'just now');
    [$n, $ar, $en] = match (true) { $seconds < 3600 => [intdiv($seconds, 60), ['دقيقة', 'دقيقتين', 'دقائق'], 'min'], $seconds < 172800 => [intdiv($seconds, 3600), ['ساعة', 'ساعتين', 'ساعات'], 'h'], default => [intdiv($seconds, 86400), ['يوم', 'يومين', 'أيام'], 'days'] };
    return m2L('قبل ' . match (true) { $n === 1 => $ar[0], $n === 2 => $ar[1], $n <= 10 => "$n $ar[2]", default => "$n $ar[0]" }, "$n $en ago");
}

/** A size in the page's own language; feedSizeLabel() speaks Arabic only. */
function opsSize(int $bytes): string
{
    foreach ([[1073741824, 'جيجابايت', 'GB'], [1048576, 'ميجابايت', 'MB'], [1024, 'كيلوبايت', 'KB']] as [$unit, $ar, $en]) if ($bytes >= $unit) return rtrim(rtrim(number_format($bytes / $unit, 1, '.', ''), '0'), '.') . ' ' . m2L($ar, $en);
    return $bytes . ' ' . m2L('بايت', 'bytes');
}

function opsLink(string $section, array $query = []): string
{
    return './?' . http_build_query(['section' => $section] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}
