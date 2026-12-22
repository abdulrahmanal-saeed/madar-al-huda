<?php
declare(strict_types=1);

/*
 * M4-13: "preview as the user sees it". The owner opens the app's own web build (the same Flutter code, widgets, adapters and fonts
 * that ship) on a private copy of the store, once as it is live and once with the change applied to the copy.
 *
 *  - A session belongs to one signed-in owner, lives M4_SCREEN_TTL seconds and is one at a time. Its two copies are private files next
 *    to the store; they are made with the real preview and the real confirmation of the change, lose every account, key, log and
 *    report, and are deleted when the session ends.
 *  - The app reads the copy from /admin/index.php/screen/feed/<view>, never from a public feed address, with no caching and only with
 *    the owner's cookie. Only the feeds in M4_SCREEN_FEEDS answer there. Nothing the app does reaches the live store.
 *  - The app files come from private storage (screen-app/<build>), checked against the hashes of their manifest when served.
 *  - A layout proof is decided here: four required looks, each reported by the measured screen, compared with what this server really
 *    sent to that view, then accepted by the owner one by one. It is bound to the fingerprint of the change, to the owner and to the
 *    build, and it expires. A word from the browser alone proves nothing, and nothing here turns a claim of m4-targets.php "proven".
 */

require_once __DIR__ . '/m4-screen-apply.php';
require_once __DIR__ . '/m4-screen-view.php';

const M4_SCREEN_TTL = 1800;
const M4_SCREEN_PROOF_TTL = 1800;
const M4_SCREEN_VIEWS = 60;
const M4_SCREEN_REPORT_BYTES = 262144;
const M4_SCREEN_FEEDS = ['library', 'library-manifest', 'library-part', 'articles', 'fiqh', 'journeys', 'journey-session', 'hadith-manifest', 'hadith-package',
    'hadith-books', 'hadith-daily-ids', 'hadith-book', 'hadith-entries', 'hadith-record', 'hadith-position', 'hadith-search', 'academy-manifest', 'academy-part',
    'academy-exam', 'academy-grade', 'academy-track', 'academy-lesson', 'academy-catalog', 'academy-catalog-lesson', 'academy-catalog-exam', 'academy-catalog-grade',
    'quran-edition', 'quran-edition-file', 'episode-texts', 'episode-text', 'tafsir-manifest', 'tafsir', 'tafsir-search', 'm3-config'];

/** The looks a visual change must be seen in before it can be published. */
const M4_SCREEN_SCENARIOS = [
    'ar-light' => ['label' => 'عربي · فاتح · 360 · خط عادي', 'language' => 'ar', 'theme' => 'light', 'width' => 360, 'height' => 720, 'scale' => 1.0],
    'ar-dark' => ['label' => 'عربي · داكن · 320 · خط كبير', 'language' => 'ar', 'theme' => 'dark', 'width' => 320, 'height' => 640, 'scale' => 1.3],
    'en-light' => ['label' => 'إنجليزي · فاتح · 320 · خط كبير', 'language' => 'en', 'theme' => 'light', 'width' => 320, 'height' => 640, 'scale' => 1.3],
    'en-dark' => ['label' => 'إنجليزي · داكن · 360 · خط عادي', 'language' => 'en', 'theme' => 'dark', 'width' => 360, 'height' => 720, 'scale' => 1.0],
];

/** What follows /index.php/screen, or null when the request is for something else. */
function m4ScreenPath(): ?string
{
    $path = $_SERVER['PATH_INFO'] ?? '';
    return is_string($path) && preg_match('#^/screen(/.*)?$#Ds', $path, $m) === 1 ? ($m[1] ?? '/') : null;
}

function m4ScreenBase(): string
{
    return rtrim((string) ($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'), '/') . '/screen/';
}

function m4ScreenMigrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS m4_screen_sessions(
        id TEXT PRIMARY KEY, actor TEXT NOT NULL, change TEXT NOT NULL, label TEXT NOT NULL, start TEXT NOT NULL,
        domain TEXT, subject TEXT, action TEXT, fingerprint TEXT, visual INTEGER NOT NULL DEFAULT 0, needs TEXT NOT NULL DEFAULT \'[]\',
        allowed TEXT NOT NULL DEFAULT \'[]\', problem TEXT, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, ended_at INTEGER)');
    $db->exec('CREATE TABLE IF NOT EXISTS m4_screen_views(
        id TEXT PRIMARY KEY, session TEXT NOT NULL, moment TEXT NOT NULL, scenario TEXT, settings TEXT NOT NULL, build TEXT NOT NULL,
        report_key TEXT NOT NULL, report TEXT, reported_at INTEGER, accepted_at INTEGER, created_at INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS m4_screen_sent(view TEXT NOT NULL, request TEXT NOT NULL, sha256 TEXT NOT NULL, status INTEGER NOT NULL, at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS m4_screen_sent_view ON m4_screen_sent(view)');
    $db->exec('CREATE TABLE IF NOT EXISTS m4_screen_proofs(
        fingerprint TEXT NOT NULL, actor TEXT NOT NULL, build TEXT NOT NULL, domain TEXT NOT NULL, subject TEXT NOT NULL, session TEXT NOT NULL,
        created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, PRIMARY KEY(fingerprint, actor, build))');
}

// ---- The app builds -----------------------------------------------------------------------------------------------------------

function m4ScreenBuildRoot(): string
{
    if (defined('M4_SCREEN_BUILDS')) return (string) constant('M4_SCREEN_BUILDS');
    // Without the private store there is no build, so nothing is proven.
    return function_exists('storage') ? storage() . '/screen-app' : '';
}

/** The fingerprint of a build: its files and what they were made from. A changed file or a made-up origin gives another id. */
function m4ScreenBuildId(array $manifest): string
{
    unset($manifest['id']);
    return substr(hash('sha256', m4PreviewCanonical($manifest)), 0, 32);
}

function m4ScreenBuild(string $id): ?array
{
    if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) return null;
    $file = m4ScreenBuildRoot() . "/{$id}/build.json";
    if (!is_file($file) || is_link($file)) return null;
    $m = json_decode((string) file_get_contents($file), true);
    if (!is_array($m) || ($m['schema'] ?? null) !== 1 || !is_array($m['files'] ?? null) || !in_array($m['kind'] ?? null, ['next', 'shipped'], true)
        || !is_int($m['createdAt'] ?? null) || !is_string($m['label'] ?? null) || !is_string($m['source'] ?? null)) return null;
    return hash_equals(m4ScreenBuildId($m), $id) ? ['id' => $id] + $m : null;
}

/** @return list<array> newest first */
function m4ScreenBuilds(): array
{
    $out = [];
    foreach (is_dir(m4ScreenBuildRoot()) ? (scandir(m4ScreenBuildRoot()) ?: []) : [] as $name) {
        $build = m4ScreenBuild($name);
        if ($build !== null) $out[] = $build;
    }
    usort($out, static fn (array $a, array $b): int => [$b['createdAt'], $b['id']] <=> [$a['createdAt'], $a['id']]);
    return $out;
}

/** The build a proof is made with: the newest one of the coming reader that can measure its own screen. */
function m4ScreenProofBuild(): ?array
{
    foreach (m4ScreenBuilds() as $build) if ($build['kind'] === 'next' && ($build['probe'] ?? false) === true) return $build;
    return null;
}

// ---- The private copies -------------------------------------------------------------------------------------------------------

function m4ScreenRoot(): string
{
    return storage() . '/screen';
}

function m4ScreenCopyFile(string $session, string $moment): string
{
    if (preg_match('/^[a-f0-9]{32}$/D', $session) !== 1 || !in_array($moment, ['before', 'after'], true)) throw new InvalidArgumentException('Invalid copy');
    return m4ScreenRoot() . "/{$session}/{$moment}.sqlite";
}

function m4ScreenOpenCopy(string $file): PDO
{
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 10000');
    if (function_exists('m1Enabled') && m1Enabled()) m1Boot($db);
    return $db;
}

/** Deletes the copies of sessions that ended, and any left behind. Only names this file makes, only inside its own folder. */
function m4ScreenSweep(PDO $db, ?int $now = null): void
{
    $now ??= time();
    $root = m4ScreenRoot();
    if (!is_dir($root) || is_link($root)) return;
    $q = $db->prepare('SELECT id FROM m4_screen_sessions WHERE ended_at IS NULL AND expires_at >= ?');
    $q->execute([$now]);
    $alive = $q->fetchAll(PDO::FETCH_COLUMN);
    foreach (scandir($root) ?: [] as $name) {
        if (preg_match('/^[a-f0-9]{32}$/D', $name) !== 1 || in_array($name, $alive, true) || is_link("{$root}/{$name}")) continue;
        foreach (['before', 'after'] as $moment) foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
            $file = "{$root}/{$name}/{$moment}.sqlite{$suffix}";
            if (is_file($file)) @unlink($file);
        }
        @rmdir("{$root}/{$name}");
    }
    $old = $now - 86400;
    $db->prepare('DELETE FROM m4_screen_sent WHERE at < ?')->execute([$old]);
    $db->prepare('DELETE FROM m4_screen_views WHERE created_at < ?')->execute([$old]);
    $db->prepare('DELETE FROM m4_screen_sessions WHERE created_at < ?')->execute([$old]);
    $db->prepare('DELETE FROM m4_screen_proofs WHERE expires_at < ?')->execute([$old]);
}

/** What a copy never keeps: accounts, keys, sessions, logs, reports, confirmations. */
function m4ScreenStrip(PDO $copy): void
{
    $tables = $copy->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($copy->query("SELECT name FROM sqlite_master WHERE type = 'trigger'")->fetchAll(PDO::FETCH_COLUMN) as $trigger) $copy->exec('DROP TRIGGER "' . str_replace('"', '""', $trigger) . '"');
    foreach ($tables as $name) {
        if (preg_match('/^(admin|users|auth_attempts|audit|reports|report_images|publish_requests|agent_.*|cloud_.*|pilot_.*|m1_.*|m4_preview_confirmations|m4_screen_.*|m3_preview_tokens|academy_grant_log|academy_import_grants|fiqh_publish_grants|academy_drive_files)$/D', $name) === 1) {
            $copy->exec('DELETE FROM "' . $name . '"');
        }
    }
    // An exam attempt started in a preview must not be a valid attempt anywhere else.
    if (in_array('academy_settings', $tables, true)) $copy->prepare("UPDATE academy_settings SET value = ? WHERE key = 'exam_attempt_secret'")->execute([bin2hex(random_bytes(32))]);
    $copy->exec('VACUUM');
}

// ---- Sessions ----------------------------------------------------------------------------------------------------------------

function m4ScreenOwner(?array $user): string
{
    if (($user['role'] ?? null) !== 'owner') throw new InvalidArgumentException('المعاينة كما يراها المستخدم متاحة لمالك الموقع فقط.');
    return 'user:' . (int) $user['id'];
}

/** The owner's open session, or null when there is none, it expired or it was ended. */
function m4ScreenSession(PDO $db, string $actor, ?int $now = null): ?array
{
    m4ScreenMigrate($db);
    $q = $db->prepare('SELECT * FROM m4_screen_sessions WHERE actor = ? AND ended_at IS NULL AND expires_at >= ? ORDER BY created_at DESC LIMIT 1');
    $q->execute([$actor, $now ?? time()]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    foreach (['change', 'needs', 'allowed'] as $key) $row[$key] = json_decode((string) $row[$key], true);
    return $row;
}

function m4ScreenEnd(PDO $db, string $actor, ?int $now = null): void
{
    m4ScreenMigrate($db);
    $db->prepare('UPDATE m4_screen_sessions SET ended_at = ? WHERE actor = ? AND ended_at IS NULL')->execute([$now ?? time(), $actor]);
    m4ScreenSweep($db, $now);
}

/** Opens a session: copies the store twice, applies the change to one copy, strips both. The live store is only read. */
function m4ScreenOpen(PDO $db, array $user, array $change, ?int $now = null): array
{
    $now ??= time();
    $actor = m4ScreenOwner($user);
    $change = m4ScreenChange($change);
    m4ScreenMigrate($db);
    m4ScreenEnd($db, $actor, $now);
    $live = (string) ($db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'] ?? '');
    $free = @disk_free_space(storage());
    if ($live !== '' && is_float($free) && $free < 4 * filesize($live) + 50 * 1048576) throw new InvalidArgumentException('المساحة المتبقية على الخادم لا تكفي لنسخة المعاينة الخاصة. لم يتغير شيء.');
    set_time_limit(180);
    $id = bin2hex(random_bytes(16));
    $root = m4ScreenRoot();
    if (is_link($root) || (!is_dir($root) && !mkdir($root, 0700, true)) || !mkdir("{$root}/{$id}", 0700)) throw new RuntimeException('The preview folder could not be made');
    $row = ['id' => $id, 'problem' => null, 'fingerprint' => null, 'domain' => null, 'subject' => null, 'action' => null, 'visual' => 0, 'needs' => []];
    try {
        $before = m4ScreenCopyFile($id, 'before');
        $after = m4ScreenCopyFile($id, 'after');
        $db->exec('VACUUM INTO ' . $db->quote($before));
        if (!copy($before, $after)) throw new RuntimeException('The preview copy could not be made');
        $copy = m4ScreenOpenCopy($after);
        $issued = new ArrayObject();
        m4PreviewSandbox($copy, $issued);
        try {
            m4ScreenApply($copy, $user, $change);
        } catch (InvalidArgumentException | JsonException | LengthException $refused) {
            // The change cannot be shown because the change itself is not ready; the owner reads why and sees the live app only.
            $row['problem'] = $refused->getMessage();
        }
        if ($row['problem'] === null && $change['kind'] !== 'live') {
            $shown = $issued->getArrayCopy();
            $last = end($shown);
            if ($last !== false) foreach (['fingerprint', 'domain', 'subject', 'action'] as $key) $row[$key] = $last[$key];
            $row['visual'] = $last !== false && $last['visual'] ? 1 : 0;
        }
        $was = m4ScreenOpenCopy($before);
        $row['needs'] = $row['problem'] === null ? m4ScreenNeeds($was, $copy) : [];
        m4ScreenStrip($was);
        m4ScreenStrip($copy);
    } catch (Throwable $error) {
        $was = $copy = null;
        m4ScreenSweep($db, $now);
        throw $error;
    }
    $start = m4ScreenStart($change, $row['needs']);
    $db->prepare('INSERT INTO m4_screen_sessions(id, actor, change, label, start, domain, subject, action, fingerprint, visual, needs, problem, created_at, expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id, $actor, m4PreviewCanonical($change), m4ScreenLabel($change), $start, $row['domain'], $row['subject'], $row['action'], $row['fingerprint'], $row['visual'],
            json_encode($row['needs'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $row['problem'], $now, $now + M4_SCREEN_TTL]);
    return m4ScreenSession($db, $actor, $now) ?? throw new RuntimeException('The preview session was not saved');
}

/** The settings of a view, reduced to what is offered. */
function m4ScreenSettings(array $in, array $session): array
{
    $pick = static fn (string $key, array $list, string $default): string => is_string($in[$key] ?? null) && in_array($in[$key], $list, true) ? $in[$key] : $default;
    $int = static fn (string $key, int $min, int $max, int $default): int => is_string($in[$key] ?? null) && ctype_digit($in[$key]) ? max($min, min($max, (int) $in[$key])) : $default;
    $start = is_string($in['start'] ?? null) && preg_match('#^/[A-Za-z0-9/_:.%?=&-]{0,200}$#D', $in['start']) === 1 && !str_contains($in['start'], '..') && !str_starts_with($in['start'], '//') ? $in['start'] : $session['start'];
    $date = is_string($in['date'] ?? null) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $in['date'], $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $in['date'] : '';
    return ['platform' => $pick('platform', ['android', 'ios', 'web'], 'android'), 'language' => $pick('language', ['ar', 'en'], 'ar'), 'theme' => $pick('theme', ['light', 'dark'], 'light'),
        'width' => $int('width', 280, 1600, 360), 'height' => $int('height', 400, 1200, 720), 'scale' => $int('scale', 100, 200, 100) / 100, 'date' => $date,
        'region' => $pick('region', array_keys(m4ScreenRegions()), 'none'), 'learner' => $pick('learner', ['new', 'half', 'done'], 'new'), 'start' => $start];
}

/** Synthetic places: enough to try a regional default without anyone's location. */
function m4ScreenRegions(): array
{
    return ['none' => null,
        'EG' => ['label' => 'القاهرة، مصر', 'place' => ['lat' => 30.0444, 'lng' => 31.2357, 'tz' => 'Africa/Cairo', 'cc' => 'EG', 'name' => 'Cairo', 'ar' => 'القاهرة']],
        'SA' => ['label' => 'الرياض، السعودية', 'place' => ['lat' => 24.7136, 'lng' => 46.6753, 'tz' => 'Asia/Riyadh', 'cc' => 'SA', 'name' => 'Riyadh', 'ar' => 'الرياض']],
        'AE' => ['label' => 'أبوظبي، الإمارات', 'place' => ['lat' => 24.4539, 'lng' => 54.3773, 'tz' => 'Asia/Dubai', 'cc' => 'AE', 'name' => 'Abu Dhabi', 'ar' => 'أبوظبي']],
        'TR' => ['label' => 'إسطنبول، تركيا', 'place' => ['lat' => 41.0082, 'lng' => 28.9784, 'tz' => 'Europe/Istanbul', 'cc' => 'TR', 'name' => 'Istanbul', 'ar' => 'إسطنبول']],
        'GB' => ['label' => 'لندن، بريطانيا', 'place' => ['lat' => 51.5074, 'lng' => -0.1278, 'tz' => 'Europe/London', 'cc' => 'GB', 'name' => 'London', 'ar' => 'لندن']]];
}

/** Makes one view. The report key is returned once, inside the page of the view itself. */
function m4ScreenView(PDO $db, array $session, string $moment, array $settings, string $build, ?string $scenario = null, ?int $now = null): string
{
    $count = $db->prepare('SELECT count(*) FROM m4_screen_views WHERE session = ?');
    $count->execute([$session['id']]);
    if ((int) $count->fetchColumn() >= M4_SCREEN_VIEWS) throw new InvalidArgumentException('وصلت هذه الجلسة إلى أقصى عدد من الشاشات. ابدأ معاينة جديدة.');
    if (m4ScreenBuild($build) === null) throw new InvalidArgumentException('نسخة التطبيق المطلوبة للمعاينة غير موجودة على الخادم.');
    $id = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO m4_screen_views(id, session, moment, scenario, settings, build, report_key, created_at) VALUES(?,?,?,?,?,?,?,?)')
        ->execute([$id, $session['id'], $moment, $scenario, m4PreviewCanonical($settings), $build, '', $now ?? time()]);
    return $id;
}

function m4ScreenViewRow(PDO $db, array $session, string $id): ?array
{
    if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) return null;
    $q = $db->prepare('SELECT * FROM m4_screen_views WHERE id = ? AND session = ?');
    $q->execute([$id, $session['id']]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $row['settings'] = json_decode((string) $row['settings'], true);
    $row['report'] = $row['report'] === null ? null : json_decode((string) $row['report'], true);
    return $row;
}

// ---- Reports and the proof ----------------------------------------------------------------------------------------------------

/** Keeps what the screen measured, merged over the life of the view. Nothing is concluded here. */
function m4ScreenReport(PDO $db, array $view, string $body, ?int $now = null): void
{
    if (strlen($body) > M4_SCREEN_REPORT_BYTES) throw new InvalidArgumentException('Report too large');
    $in = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
    $num = static fn (mixed $v): float => is_int($v) || is_float($v) ? round((float) $v, 3) : -1.0;
    $list = static fn (mixed $v, int $length, int $max): array => array_slice(array_values(array_unique(array_filter(is_array($v) ? $v : [], static fn (mixed $x): bool => is_string($x) && $x !== '' && strlen($x) <= $length))), 0, $max);
    $was = $view['report'] ?? ['images' => [], 'broken' => [], 'overflow' => [], 'routes' => [], 'received' => [], 'frames' => 0];
    $merge = static fn (string $key, int $length, int $max): array => array_slice(array_values(array_unique([...$was[$key], ...$list($in[$key] ?? null, $length, $max)])), 0, $max);
    $report = ['width' => $num($in['width'] ?? null), 'height' => $num($in['height'] ?? null), 'scale' => $num($in['scale'] ?? null),
        'language' => ($in['language'] ?? '') === 'en' ? 'en' : (($in['language'] ?? '') === 'ar' ? 'ar' : ''), 'direction' => ($in['direction'] ?? '') === 'ltr' ? 'ltr' : 'rtl',
        'theme' => ($in['theme'] ?? '') === 'dark' ? 'dark' : (($in['theme'] ?? '') === 'light' ? 'light' : ''),
        'images' => $merge('images', 2048, 400), 'broken' => $merge('broken', 2048, 100), 'overflow' => $merge('overflow', 400, 100), 'routes' => $merge('routes', 300, 100),
        'received' => $merge('received', 64, 2000), 'frames' => $was['frames'] + 1];
    $db->prepare('UPDATE m4_screen_views SET report = ?, reported_at = ? WHERE id = ?')
        ->execute([json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $now ?? time(), $view['id']]);
}

/** Why a view does not show its scenario properly yet; empty when what it measured agrees with what this server sent. */
function m4ScreenViewProblems(PDO $db, array $session, array $view): array
{
    $out = [];
    $want = $view['settings'];
    $got = $view['report'];
    $proof = m4ScreenProofBuild();
    if ($proof === null || $view['build'] !== $proof['id']) $out[] = 'هذه الشاشة ليست من نسخة التطبيق التي يُثبت بها التخطيط.';
    if ($got === null) return [...$out, 'لم تصل قياسات من الشاشة بعد. انتظر اكتمال فتحها.'];
    if (abs($got['width'] - $want['width']) > 1 || abs($got['height'] - $want['height']) > 1) $out[] = 'مقاس الشاشة الفعلي ليس المقاس المطلوب.';
    if (abs($got['scale'] - $want['scale']) > 0.011) $out[] = 'حجم الخط الفعلي ليس الحجم المطلوب.';
    if ($got['language'] !== $want['language'] || $got['direction'] !== ($want['language'] === 'ar' ? 'rtl' : 'ltr')) $out[] = 'لغة الشاشة أو اتجاهها ليسا المطلوبين.';
    if ($got['theme'] !== $want['theme']) $out[] = 'ثيم الشاشة ليس المطلوب.';
    $q = $db->prepare('SELECT DISTINCT sha256 FROM m4_screen_sent WHERE view = ? AND status = 200');
    $q->execute([$view['id']]);
    $sent = $q->fetchAll(PDO::FETCH_COLUMN);
    if ($got['received'] === [] || array_diff($got['received'], $sent) !== []) $out[] = 'ما عرضته الشاشة لا يطابق ما أرسله الخادم لها.';
    foreach ($got['overflow'] as $where) $out[] = 'نص أو عنصر مقصوص: ' . $where;
    return $out;
}

/**
 * The state of one scenario over every view of it in this session: which changed pictures were really drawn in it, what is
 * still wrong, and whether the owner accepted it.
 */
function m4ScreenScenario(PDO $db, array $session, string $scenario): array
{
    $q = $db->prepare("SELECT id FROM m4_screen_views WHERE session = ? AND scenario = ? AND moment = 'after' ORDER BY created_at, id");
    $q->execute([$session['id'], $scenario]);
    $views = array_map(static fn (string $id): array => m4ScreenViewRow($db, $session, $id), $q->fetchAll(PDO::FETCH_COLUMN));
    // A look at a build that has been replaced says nothing about this one, and a frame closed before it drew showed nothing. What
    // any other frame of this look measured stays, also when a later one is clean.
    $build = m4ScreenProofBuild()['id'] ?? '';
    $views = array_values(array_filter($views, static fn (array $view): bool => $view['build'] === $build));
    $drawn = array_values(array_filter($views, static fn (array $view): bool => $view['report'] !== null));
    if ($drawn !== []) $views = $drawn;
    if ($views === []) return ['views' => [], 'problems' => ['لم تُفتح بعد.'], 'accepted' => false, 'missing' => $session['needs']];
    $problems = [];
    $seen = [];
    foreach ($views as $view) {
        foreach (m4ScreenViewProblems($db, $session, $view) as $problem) $problems[$problem] = true;
        foreach ($view['report']['images'] ?? [] as $url) $seen[$url] = true;
    }
    $missing = array_values(array_filter($session['needs'], static fn (array $need): bool => !isset($seen[$need['url']])));
    foreach ($missing as $need) $problems['صورة جديدة لم تظهر على الشاشة بعد: ' . $need['label']] = true;
    return ['views' => array_column($views, 'id'), 'problems' => array_keys($problems), 'missing' => $missing,
        'accepted' => $problems === [] && array_filter($views, static fn (array $v): bool => $v['accepted_at'] === null) === []];
}

/** The owner says "this look is right". Refused while anything measured disagrees. The last one writes the proof. */
function m4ScreenAccept(PDO $db, array $user, string $scenario, ?int $now = null): bool
{
    $now ??= time();
    $actor = m4ScreenOwner($user);
    $session = m4ScreenSession($db, $actor, $now) ?? throw new InvalidArgumentException('انتهت جلسة المعاينة. افتحها من جديد.');
    if (!isset(M4_SCREEN_SCENARIOS[$scenario])) throw new InvalidArgumentException('شاشة غير معروفة.');
    if ($session['fingerprint'] === null || $session['problem'] !== null) throw new InvalidArgumentException('هذه الجلسة لا تعرض تغييرًا يمكن إثباته.');
    return m4ScreenTx($db, static function () use ($db, $session, $scenario, $actor, $now): bool {
        $state = m4ScreenScenario($db, $session, $scenario);
        if ($state['problems'] !== []) throw new InvalidArgumentException('لا يمكن اعتماد هذه الشاشة بعد: ' . $state['problems'][0]);
        $mark = $db->prepare('UPDATE m4_screen_views SET accepted_at = ? WHERE id = ? AND session = ?');
        foreach ($state['views'] as $id) $mark->execute([$now, $id, $session['id']]);
        foreach (array_keys(M4_SCREEN_SCENARIOS) as $one) if (!m4ScreenScenario($db, $session, $one)['accepted']) return false;
        $build = m4ScreenProofBuild();
        $db->prepare('INSERT OR REPLACE INTO m4_screen_proofs(fingerprint, actor, build, domain, subject, session, created_at, expires_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$session['fingerprint'], $actor, $build['id'], $session['domain'], $session['subject'], $session['id'], $now, $now + M4_SCREEN_PROOF_TTL]);
        return true;
    });
}

function m4ScreenTx(PDO $db, callable $work): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $out = $work();
        $db->exec('COMMIT');
        return $out;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

/**
 * Whether [$actor] saw exactly this change ([$fingerprint] of m4-preview.php) in every required look, with the build that is still
 * the current one, a short while ago. Asked again at the moment of execution.
 */
function m4ScreenProven(PDO $db, string $actor, string $fingerprint, ?int $now = null): bool
{
    $build = m4ScreenProofBuild();
    if ($build === null || !$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'm4_screen_proofs'")->fetchColumn()) return false;
    $q = $db->prepare('SELECT 1 FROM m4_screen_proofs WHERE fingerprint = ? AND actor = ? AND build = ? AND expires_at >= ?');
    $q->execute([$fingerprint, $actor, $build['id'], $now ?? time()]);
    return (bool) $q->fetchColumn();
}

/** True when this owner proved another version of the same change: the page then says that something moved since. */
function m4ScreenProofMoved(PDO $db, string $actor, string $domain, string $subject, string $fingerprint, ?int $now = null): bool
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'm4_screen_proofs'")->fetchColumn()) return false;
    $q = $db->prepare('SELECT 1 FROM m4_screen_proofs WHERE domain = ? AND subject = ? AND actor = ? AND fingerprint <> ? AND expires_at >= ?');
    $q->execute([$domain, $subject, $actor, $fingerprint, $now ?? time()]);
    return (bool) $q->fetchColumn();
}

// ---- Requests ----------------------------------------------------------------------------------------------------------------

/**
 * Answers everything under /index.php/screen. Pages, files, reports and states end here; a feed returns the private copy, which the
 * caller hands to the very same feed code that serves the app.
 */
function m4ScreenServe(PDO $db): PDO
{
    $path = (string) m4ScreenPath();
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: private, no-store');
    adminSessionStart(true);
    $user = adminSessionActive() ? (m1Enabled() ? (empty($_SESSION['mfa_at']) ? null : m1Session($db)) : userById($db, (int) ($_SESSION['user'] ?? 0))) : null;
    if (($user['role'] ?? null) !== 'owner') m4ScreenStop(403, 'سجّل الدخول من لوحة الإدارة أولًا.');
    $actor = m4ScreenOwner($user);
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (preg_match('#^/build/([a-f0-9]{32})/(.+)$#Ds', $path, $m) === 1) m4ScreenServeFile($m[1], $m[2]);
    $session = m4ScreenSession($db, $actor);
    if ($path === '/' || $path === '') { m4ScreenPage($db, $user, $session); exit; }
    if (preg_match('#^/(view|feed|report|state)/([a-f0-9]{32})(/.*)?$#Ds', $path, $m) !== 1) m4ScreenStop(404, 'غير موجود.');
    $view = $session === null ? null : m4ScreenViewRow($db, $session, $m[2]);
    if ($view === null) m4ScreenStop(410, 'انتهت جلسة المعاينة أو أُلغيت. ارجع إلى لوحة الإدارة وافتحها من جديد.');
    if ($m[1] === 'view') { m4ScreenFrame($db, $session, $view); exit; }
    if ($m[1] === 'state') m4ScreenJson(['problems' => m4ScreenViewProblems($db, $session, $view), 'report' => $view['report'] === null ? null : array_diff_key($view['report'], ['received' => 1]), 'expires' => (int) $session['expires_at']]);
    if ($m[1] === 'report') {
        if ($method !== 'POST' || $view['report_key'] === '' || !hash_equals($view['report_key'], hash('sha256', (string) ($_SERVER['HTTP_X_MADAR_SCREEN'] ?? '')))) m4ScreenStop(403, 'Report refused');
        try {
            m4ScreenReport($db, $view, (string) file_get_contents('php://input', false, null, 0, M4_SCREEN_REPORT_BYTES + 1));
        } catch (InvalidArgumentException | JsonException) {
            m4ScreenStop(422, 'Report refused');
        }
        m4ScreenJson(['ok' => true]);
    }
    if ($m[1] !== 'feed') m4ScreenStop(404, 'غير موجود.');
    $feed = $_GET['feed'] ?? null;
    $media = $feed === null && is_string($_GET['library_media'] ?? null);
    if ((!$media && (!is_string($feed) || !in_array($feed, M4_SCREEN_FEEDS, true))) || !in_array($method, ['GET', 'HEAD', 'POST'], true)) m4ScreenStop(404, 'غير متاح في المعاينة.');
    foreach (['HTTP_IF_NONE_MATCH', 'HTTP_X_IF_NONE_MATCH', 'HTTP_IF_MODIFIED_SINCE'] as $header) unset($_SERVER[$header]);
    $_GET = array_intersect_key($_GET, array_flip(array_diff(array_keys($_GET), ['report', 'ci', 'apk', 'updates', 'mcp', 'article', 'fiqh_page', ...($media ? [] : ['library_media'])])));
    header_register_callback(static function (): void {
        header('Cache-Control: private, no-store');
        foreach (['ETag', 'Last-Modified', 'Access-Control-Allow-Origin', 'Expires', 'Pragma'] as $name) header_remove($name);
    });
    // What this view was sent is written down by hash, so a report can be compared with it. Never the content itself.
    $hash = hash_init('sha256');
    $request = substr((string) ($_SERVER['QUERY_STRING'] ?? ''), 0, 300);
    ob_start(static function (string $chunk, int $phase) use ($db, $hash, $view, $request): string {
        hash_update($hash, $chunk);
        if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
            try {
                $db->prepare('INSERT INTO m4_screen_sent(view, request, sha256, status, at) VALUES(?,?,?,?,?)')->execute([$view['id'], $request, hash_final($hash), (int) (http_response_code() ?: 200), time()]);
            } catch (Throwable) {
                // An unrecorded answer can only make a proof harder, never easier.
            }
        }
        return $chunk;
    }, 0, PHP_OUTPUT_HANDLER_STDFLAGS);
    return m4ScreenOpenCopy(m4ScreenCopyFile($session['id'], $view['moment']));
}

function m4ScreenStop(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

function m4ScreenJson(array $body): never
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

const M4_SCREEN_TYPES = ['js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8', 'wasm' => 'application/wasm', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
    'woff2' => 'font/woff2', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'txt' => 'text/plain; charset=utf-8',
    'bin' => 'application/octet-stream', 'frag' => 'application/octet-stream', 'html' => 'text/plain; charset=utf-8', 'css' => 'text/css; charset=utf-8'];

/** One file of an installed build, only when its bytes are the ones the manifest names. */
function m4ScreenServeFile(string $build, string $file): never
{
    $manifest = m4ScreenBuild($build);
    $entry = $manifest['files'][$file] ?? null;
    if (!is_array($entry) || str_contains($file, '..') || str_contains($file, "\0")) m4ScreenStop(404, 'غير موجود.');
    $path = m4ScreenBuildRoot() . "/{$build}/app/{$file}";
    if (!is_file($path) || is_link($path) || !hash_equals((string) $entry['sha256'], (string) hash_file('sha256', $path))) {
        error_log('Madar screen preview: a build file does not match its manifest: ' . basename($file));
        m4ScreenStop(409, 'ملف من نسخة المعاينة لا يطابق بصمته، فتوقفت المعاينة.');
    }
    header('Content-Type: ' . (M4_SCREEN_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    header('Cache-Control: private, max-age=3600, immutable');
    header('Content-Length: ' . filesize($path));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($path);
    exit;
}

/** The dashboard's buttons (POST, CSRF and permission already checked). Returns where to go next. */
function m4ScreenAction(PDO $db, array $user, string $action): string
{
    $actor = m4ScreenOwner($user);
    $panel = m4ScreenBase();
    unset($_SESSION['m4_screen_notice']);
    if ($action === 'm4_screen_close') {
        m4ScreenEnd($db, $actor);
        $_SESSION['notice'] = 'أُغلقت المعاينة وحُذفت نسختها الخاصة.';
        return './?section=home';
    }
    if ($action === 'm4_screen_open') {
        $change = json_decode(field('change'), true, 32);
        if (!is_array($change)) throw new InvalidArgumentException('طلب المعاينة غير مفهوم.');
        m4ScreenOpen($db, $user, $change);
        audit($db, (string) $user['username'], $action, 'home', m1Enabled() ? '' : $change['kind'] ?? '');
        return $panel;
    }
    try {
        return m4ScreenStep($db, $user, $action, $actor, $panel);
    } catch (InvalidArgumentException $refused) {
        $_SESSION['m4_screen_notice'] = $refused->getMessage();
        return $panel;
    }
}

/** A step inside an open session; a refusal is shown on the panel. */
function m4ScreenStep(PDO $db, array $user, string $action, string $actor, string $panel): string
{
    $session = m4ScreenSession($db, $actor) ?? throw new InvalidArgumentException('انتهت جلسة المعاينة. افتحها من جديد.');
    if ($action === 'm4_screen_view') {
        $scenario = field('scenario');
        if ($scenario !== '') {
            $look = M4_SCREEN_SCENARIOS[$scenario] ?? throw new InvalidArgumentException('شاشة غير معروفة.');
            $build = m4ScreenProofBuild() ?? throw new InvalidArgumentException('لا توجد نسخة تطبيق مجهزة للمعاينة على هذا الخادم.');
            $settings = m4ScreenSettings(['platform' => 'android', 'language' => $look['language'], 'theme' => $look['theme'], 'width' => (string) $look['width'], 'height' => (string) $look['height'],
                'scale' => (string) (int) round($look['scale'] * 100), 'start' => field('start')], $session);
            return $panel . '?v=' . m4ScreenView($db, $session, 'after', $settings, $build['id'], $scenario);
        }
        $settings = m4ScreenSettings($_POST, $session);
        $moments = match (field('moment')) { 'before' => ['before'], 'both' => ['before', 'after'], default => ['after'] };
        return $panel . '?v=' . implode(',', array_map(static fn (string $moment): string => m4ScreenView($db, $session, $moment, $settings, field('build')), $moments));
    }
    if ($action === 'm4_screen_confirm') {
        $done = m4ScreenAccept($db, $user, field('scenario'));
        audit($db, (string) $user['username'], $action, 'home', m1Enabled() ? '' : field('scenario'));
        $_SESSION['m4_screen_notice'] = $done ? 'اكتملت الشاشات الأربع. ارجع إلى صفحة التغيير واعرض معاينته؛ سيظهر زر التأكيد إن لم يتغير شيء.' : 'سُجّلت موافقتك على هذه الشاشة.';
        return $panel;
    }
    if ($action === 'm4_screen_cover') {
        $url = field('url');
        if (!in_array($url, array_column($session['needs'], 'url'), true)) throw new InvalidArgumentException('هذا الرابط ليس من هذا التغيير.');
        $db->prepare('UPDATE m4_screen_sessions SET allowed = ? WHERE id = ?')->execute([json_encode(array_values(array_unique([...$session['allowed'], $url])), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $session['id']]);
        $_SESSION['m4_screen_notice'] = 'سيُسمح لمتصفحك بفتح هذه الصورة من موقعها داخل المعاينة فقط.';
        return $panel;
    }
    throw new InvalidArgumentException('إجراء غير معروف.');
}
