<?php
declare(strict_types=1);

/*
 * Errors the app caught on people's phones, one line for each kind of error. The app sends the type of the error, the place in its code, its build and
 * the phone's model, and never a name, an address, a place or anything typed (the words are cleaned again here). No address is kept: only a hash of it
 * that changes every day, to limit how much one sender can add, and that hash leaves the next day.
 */

const APP_ERROR_BODY_MAX = 8192;
const APP_ERROR_DAILY_SENDER = 40;
const APP_ERROR_DAILY_TOTAL = 2000;
const APP_ERROR_KINDS_MAX = 500;
const APP_ERROR_KEEP = 90 * 86400;
const APP_ERROR_LIST_MAX = 8;
const APP_ERROR_ACTIONS = ['ops_error_done', 'ops_error_open'];

function appErrorTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec("CREATE TABLE IF NOT EXISTS app_errors(key TEXT PRIMARY KEY, type TEXT NOT NULL, message TEXT NOT NULL, place TEXT NOT NULL DEFAULT '', stack TEXT NOT NULL DEFAULT '',
        first_at INTEGER NOT NULL, last_at INTEGER NOT NULL, n INTEGER NOT NULL DEFAULT 1, builds TEXT NOT NULL DEFAULT '', devices TEXT NOT NULL DEFAULT '', done_at INTEGER, done_build INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS app_errors_last ON app_errors(done_at, last_at)');
    $db->exec('CREATE TABLE IF NOT EXISTS app_error_hits(day TEXT NOT NULL, sender TEXT NOT NULL, n INTEGER NOT NULL, PRIMARY KEY(day, sender)) WITHOUT ROWID');
    $done[$db] = true;
}

/** One line of words, with anything that could name a person taken out. */
function appErrorText(mixed $value, int $max): string
{
    if (!is_string($value)) return '';
    $text = (string) preg_replace('/[\p{C}\s]+/u', ' ', $value);
    $text = (string) preg_replace(['/[^\s@]+@[^\s@]+/u', '/\d{6,}/', '/\p{Arabic}+/u'], ['…', '…', '…'], $text);
    return mb_substr(trim($text), 0, $max);
}

/** @return ?array{type: string, message: string, place: string, stack: list<string>, build: int, device: string} */
function appErrorClean(mixed $data): ?array
{
    if (!is_array($data)) return null;
    $type = appErrorText($data['type'] ?? null, 80);
    if ($type === '') return null;
    $stack = [];
    foreach (array_slice(is_array($data['stack'] ?? null) ? array_values($data['stack']) : [], 0, 8) as $line) {
        $line = appErrorText($line, 240);
        if ($line !== '') $stack[] = $line;
    }
    $build = is_int($data['build'] ?? null) && $data['build'] >= 0 && $data['build'] <= 2100000000 ? $data['build'] : 0;
    $android = is_int($data['android'] ?? null) ? $data['android'] : 0;
    $device = appErrorText($data['device'] ?? null, 60);
    if ($device !== '' && $android > 0 && $android < 100) $device .= " · API $android";
    return ['type' => $type, 'message' => appErrorText($data['message'] ?? null, 300), 'place' => appErrorText($data['where'] ?? null, 160), 'stack' => $stack, 'build' => $build, 'device' => $device];
}

/** The newest of up to APP_ERROR_LIST_MAX different words, kept one on a line. */
function appErrorList(string $have, string $new): string
{
    if ($new === '') return $have;
    $all = array_values(array_filter(explode("\n", $have), static fn (string $v): bool => $v !== '' && $v !== $new));
    $all[] = $new;
    return implode("\n", array_slice($all, -APP_ERROR_LIST_MAX));
}

/** Adds one report. False when this sender or everyone together has sent enough for today. */
function appErrorKeep(PDO $db, array $error, string $sender, int $now): bool
{
    appErrorTables($db);
    $day = gmdate('Y-m-d', $now);
    return locked($db, static function () use ($db, $error, $sender, $now, $day): bool {
        $db->prepare('DELETE FROM app_error_hits WHERE day < ?')->execute([$day]);
        $db->prepare('DELETE FROM app_errors WHERE last_at < ?')->execute([$now - APP_ERROR_KEEP]);
        $q = $db->prepare('SELECT COALESCE(SUM(CASE WHEN sender = ? THEN n END), 0), COALESCE(SUM(n), 0) FROM app_error_hits WHERE day = ?');
        $q->execute([$sender, $day]);
        [$mine, $all] = $q->fetch(PDO::FETCH_NUM);
        if ((int) $mine >= APP_ERROR_DAILY_SENDER || (int) $all >= APP_ERROR_DAILY_TOTAL) return false;
        $db->prepare('INSERT INTO app_error_hits(day, sender, n) VALUES(?,?,1) ON CONFLICT(day, sender) DO UPDATE SET n = n + 1')->execute([$day, $sender]);
        // The same error: the same type at the same place with the same top of the stack. Its words may differ.
        $key = substr(hash('sha256', implode('|', [$error['type'], $error['place'], ...array_slice($error['stack'], 0, 3)])), 0, 32);
        $q = $db->prepare('SELECT builds, devices, done_at, done_build FROM app_errors WHERE key = ?');
        $q->execute([$key]);
        $have = $q->fetch(PDO::FETCH_ASSOC);
        $build = $error['build'] > 0 ? (string) $error['build'] : '';
        if ($have === false) {
            if ((int) $db->query('SELECT COUNT(*) FROM app_errors')->fetchColumn() >= APP_ERROR_KINDS_MAX) return true;
            $db->prepare('INSERT INTO app_errors(key, type, message, place, stack, first_at, last_at, builds, devices) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$key, $error['type'], $error['message'], $error['place'], implode("\n", $error['stack']), $now, $now, $build, $error['device']]);
            return true;
        }
        // A solved one comes back only from a newer build: older phones still have the old fault.
        $back = $have['done_at'] !== null && $error['build'] > (int) $have['done_build'];
        $db->prepare('UPDATE app_errors SET n = n + 1, last_at = ?, message = ?, builds = ?, devices = ?, done_at = ? WHERE key = ?')
            ->execute([$now, $error['message'], appErrorList((string) $have['builds'], $build), appErrorList((string) $have['devices'], $error['device']), $back ? null : $have['done_at'], $key]);
        return true;
    });
}

/** POST ?client_error=1 with JSON {type, message, where?, stack?, build, device, android}. */
function receiveAppError(PDO $db): never
{
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        exit;
    }
    $raw = file_get_contents('php://input', false, null, 0, APP_ERROR_BODY_MAX + 1);
    if (!is_string($raw) || strlen($raw) > APP_ERROR_BODY_MAX) {
        http_response_code(413);
        exit;
    }
    $error = appErrorClean(json_decode($raw, true, 8));
    if ($error === null) {
        http_response_code(422);
        exit;
    }
    $sender = substr(hash('sha256', reportSender() . '|' . gmdate('Y-m-d')), 0, 24);
    http_response_code(appErrorKeep($db, $error, $sender, time()) ? 204 : 429);
    exit;
}

/** How many wait, for the inbox. @return list<string> */
function appErrorsOpen(PDO $db, ?int $now = null): array
{
    // What is old leaves here too, so that it goes even when nothing new arrives.
    $now ??= time();
    $db->prepare('DELETE FROM app_errors WHERE last_at < ?')->execute([$now - APP_ERROR_KEEP]);
    $db->prepare('DELETE FROM app_error_hits WHERE day < ?')->execute([gmdate('Y-m-d', $now)]);
    return $db->query('SELECT key FROM app_errors WHERE done_at IS NULL ORDER BY last_at DESC LIMIT 500')->fetchAll(PDO::FETCH_COLUMN);
}
