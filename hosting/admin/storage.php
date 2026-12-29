<?php
declare(strict_types=1);
require_once __DIR__ . '/m1.php';
require_once __DIR__ . '/bulk.php';
require_once __DIR__ . '/fiqh-legacy.php';
require_once __DIR__ . '/articles-model.php';
require_once __DIR__ . '/library-sync.php';
require_once __DIR__ . '/hisn-ids.php';
require_once __DIR__ . '/library-catalog.php';
require_once __DIR__ . '/library-m4.php';

const ROOT = __DIR__ . '/..';
// The app refuses a library feed above this size (HostedFeed.maxBytes).
const FEED_MAX_BYTES = 4 * 1024 * 1024;
// App builds released before the limit was raised stop at 1 MB.
const FEED_LEGACY_BYTES = 1024 * 1024;
// Raise only when the feed changes in a way older apps cannot read; the app
// accepts this version or lower (ManagedFeedVersion.schema).
const FEED_SCHEMA_VERSION = 1;
// Dashboard-written adhkar (no HadeethEnc number, or Hisn own items) need
// shape 2; older apps keep their last library instead of failing on them.
const FEED_SCHEMA_OWN_ADHKAR = 2;

function arabicDigits(string $text): string
{
    return strtr($text, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤',
        '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);
}

/** «آل عمران ١٦» or «الأعراف ١٥٥–١٥٦» for a [surah, first, last] range. */
function verseRangeLabel(array $range): string
{
    static $surahs = null;
    $surahs ??= require __DIR__ . '/quran-surahs.php';
    [$surah, $first, $last] = $range;
    $name = $surahs[$surah - 1][0] ?? ('سورة ' . $surah);
    return $name . ' ' . arabicDigits($first === $last ? (string) $first : "{$first}–{$last}");
}

/** The publish time of a history entry, in the owner's time zone. */
function publishedLabel(?int $timestamp): string
{
    if ($timestamp === null) {
        return '';
    }
    $date = new DateTimeImmutable('@' . $timestamp);
    return arabicDigits($date->setTimezone(new DateTimeZone('Asia/Dubai'))->format('Y-m-d H:i'));
}

function feedSizeLabel(int $bytes): string
{
    $digits = static fn (string $text): string => strtr($text, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩', '.' => '٫']);
    return $bytes >= 1024 * 1024
        ? $digits(number_format($bytes / 1048576, 1)) . ' ميغابايت'
        : $digits((string) max(1, (int) round($bytes / 1024))) . ' كيلوبايت';
}

function encode(array $data): string
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function storage(): string
{
    $web = realpath(ROOT);
    if ($web === false) {
        throw new RuntimeException('Document root is unavailable');
    }
    $directory = dirname($web) . DIRECTORY_SEPARATOR . '.madar-admin';
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Private storage is unavailable');
    }
    if (is_link($directory) || !is_writable($directory)) {
        throw new RuntimeException('Private storage is invalid');
    }
    return $directory;
}

function database(): PDO
{
    umask(0077);
    $db = new PDO('sqlite:' . storage() . '/library.sqlite3', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // Writers wait up to 10 s for another writer; with WAL, readers (the app feed, the dashboard) never block a writer
    // and a writer never blocks them. WAL is kept by the file once set; a file system without shared memory keeps the
    // rollback journal, which still works (only with more waiting). Backups use VACUUM INTO, which reads WAL correctly.
    $db->exec('PRAGMA busy_timeout = 10000');
    sqliteUseWal($db);
    $db->exec('CREATE TABLE IF NOT EXISTS admin (id INTEGER PRIMARY KEY, password TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS auth_attempts (bucket TEXT PRIMARY KEY, started INTEGER NOT NULL, count INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL)');
    $columns = array_column($db->query('PRAGMA table_info(publications)')->fetchAll(), 'name');
    if (!in_array('published_at', $columns, true)) {
        $db->exec('ALTER TABLE publications ADD COLUMN published_at INTEGER');
    }
    // Hisn al-Muslim topics keep a stable id; the stored library is completed once (idempotent).
    hisnIdsMigrate($db);
    // Every connection using database() gets the connection-local audit guards while M1 is enabled.
    if (function_exists('m1Enabled') && m1Enabled()) m1Boot($db);
    return $db;
}

/** Switches the file to WAL once (a no-op when it already is, or when the file system cannot). */
function sqliteUseWal(PDO $db): string
{
    try {
        $mode = strtolower((string) $db->query('PRAGMA journal_mode')->fetchColumn());
        if ($mode !== 'wal' && $mode !== 'memory') $mode = strtolower((string) $db->query('PRAGMA journal_mode = WAL')->fetchColumn());
        if ($mode === 'wal') $db->exec('PRAGMA synchronous = NORMAL');
        return $mode;
    } catch (Throwable) {
        return 'unknown';
    }
}

function locked(PDO $db, callable $work): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function accountPassword(PDO $db): string|false
{
    return $db->query('SELECT password FROM admin WHERE id = 1')->fetchColumn();
}

function authorize(PDO $db, string $action, array $seed): bool
{
    $password = $_POST['password'] ?? '';
    if (!is_string($password) || strlen($password) > 72) {
        return false;
    }
    $bucket = hash('sha256', $action . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'local'));
    $now = time();
    return locked($db, function () use ($db, $action, $password, $seed, $bucket, $now): bool {
        $query = $db->prepare('SELECT started, count FROM auth_attempts WHERE bucket = ?');
        $query->execute([$bucket]);
        $previous = $query->fetch();
        $recent = $previous !== false && $now - (int) $previous['started'] < 600;
        if ($recent && (int) $previous['count'] >= 8) {
            return false;
        }
        $hash = accountPassword($db);
        $ok = false;
        if ($action === 'setup' && $hash === false) {
            $config = __DIR__ . '/setup-config.php';
            $expected = is_file($config) ? require $config : null;
            $provided = field('setup_code');
            $confirmation = $_POST['confirm_password'] ?? '';
            if (is_string($expected) && strlen($password) >= 12 &&
                $password === $confirmation &&
                hash_equals($expected, hash('sha256', $provided))) {
                $insert = $db->prepare('INSERT INTO admin (id, password) VALUES (1, ?)');
                $insert->execute([password_hash($password, PASSWORD_DEFAULT)]);
                $initialize = $db->prepare(
                    'INSERT INTO library (id, draft, revision, published) VALUES (1, ?, 1, NULL)',
                );
                $initialize->execute([encode($seed['library'])]);
                // The one-time setup code is no longer needed once an owner exists.
                @unlink($config);
                $ok = true;
            }
        } elseif ($action === 'login' && $hash !== false) {
            $ok = password_verify($password, $hash);
        }
        if ($ok) {
            $clear = $db->prepare('DELETE FROM auth_attempts WHERE bucket = ?');
            $clear->execute([$bucket]);
        } else {
            $insert = $db->prepare(
                'INSERT INTO auth_attempts (bucket, started, count) VALUES (?, ?, ?) '
                . 'ON CONFLICT(bucket) DO UPDATE SET started = excluded.started, count = excluded.count',
            );
            $insert->execute([
                $bucket,
                $recent ? (int) $previous['started'] : $now,
                $recent ? (int) $previous['count'] + 1 : 1,
            ]);
        }
        return $ok;
    });
}

function library(PDO $db): array
{
    $row = $db->query('SELECT draft, revision, published FROM library WHERE id = 1')->fetch();
    if ($row === false) {
        throw new RuntimeException('Library is not initialized');
    }
    return $row;
}

function updateLibrary(PDO $db, string $action, array $seed, string $section, string $topic, ?array $user = null, ?string $staged = null, ?string $filename = null): ?int
{
    fiqhLegacyAssertAction($section,$action);
    $revision = integer(field('revision'), 1, PHP_INT_MAX);
    return locked($db, function () use ($db, $revision, $action, $seed, $section, $topic, $user, $staged, $filename): ?int {
        $row = library($db);
        if ((int) $row['revision'] !== $revision) {
            throw new InvalidArgumentException('تغيّرت المسودة. أعِد فتح العنصر ثم احفظ التعديل.');
        }
        $draft = $row['draft'];
        if ($action === 'publish') {
            $payload = json_decode($draft, true, 64, JSON_THROW_ON_ERROR);
            if (m1Enabled()) m1Review($db, $section, field('candidate'), true);
            assertReadableTheme($payload);
            // M4-04: a published episode keeps the number its progress and text hang on, and no old name may lead to two series.
            $livePayload = json_decode($row['published'] ?? 'null', true, 64, JSON_THROW_ON_ERROR);
            // M5-04: an item with a schedule waits for its own time; this publication leaves it as readers have it.
            require_once __DIR__ . '/publication-jobs.php';
            $payload = publicationHold($db, $payload, $livePayload);
            libraryAssertPlaybackStable($payload, $livePayload);
            if (($collisions = libraryAliasCollisions($payload)) !== []) {
                throw new InvalidArgumentException('تعارض في أسماء السلاسل القديمة: «' . $collisions[0]['name'] . '». عالج التعارض قبل النشر.');
            }
            articleValidatePublication($payload,$livePayload);
            if (isset($payload['library']['hadithProvider'])) hadithProviderValidate($payload['library']['hadithProvider']);
            // M4-04: a publication that changes series, articles or the Hadith provider only runs with its previewed confirmation.
            $m4Gated = libraryM4Areas($payload, $livePayload, $db) !== [];
            if (in_array('quran', libraryM4Areas($payload, $livePayload), true)) quranResourcesValidate($payload);
            if (in_array('defaults', libraryM4Areas($payload, $livePayload), true)) defaultsValidate($payload);
            if (in_array('worship', libraryM4Areas($payload, $livePayload), true)) worshipValidate($payload, $livePayload);
            libraryM4Gate($db, $user, field('m4_token'), $payload, $livePayload, $revision);
            // Freeze legacy fiqh at its already-published value; new structured fiqh is separate.
            $payload = fiqhGeneralPublication($payload,json_decode($row['published'] ?? 'null',true,64,JSON_THROW_ON_ERROR));
            $payload = hisnTopicsEnsureIds($payload);
            $draft = encode($payload);
            if (strlen($draft) > libraryPublishLimit()) {
                throw new InvalidArgumentException('حجم المكتبة ' . feedSizeLabel(strlen($draft)) .
                    ' ويتجاوز الحد الذي يقبله التطبيق (' . feedSizeLabel(libraryPublishLimit()) . '). راجع إعدادات المزامنة وحجم المحتوى قبل النشر.');
            }
            $current = $db->prepare('UPDATE library SET published = ? WHERE id = 1');
            $current->execute([$draft]);
            // Episode texts are published together with the library.
            episodeTextsPublish($db);
            if ($m4Gated) libraryM4Finish($db);
            $history = $db->prepare('INSERT OR IGNORE INTO publications (revision, body, published_at) VALUES (?, ?, ?)');
            $history->execute([$revision, $draft, time()]);
            // A notification is a separate live action with its own preview (m1NewsPublish), after the content is out.
            return null;
        }
        if ($action === 'restore') {
            $old = $db->prepare('SELECT body FROM publications WHERE revision = ?');
            $old->execute([integer(field('publication'), 1, PHP_INT_MAX)]);
            $draft = $old->fetchColumn();
            if ($draft === false) {
                throw new InvalidArgumentException('الإصدار غير موجود.');
            }
            // Restoring unrelated content must not replace the legacy fiqh draft.
            $draft = encode(fiqhPreserveLegacy(json_decode($draft,true,64,JSON_THROW_ON_ERROR),
                json_decode($row['draft'],true,64,JSON_THROW_ON_ERROR)));
        } else {
            $content = json_decode($draft, true, 64, JSON_THROW_ON_ERROR);
            $delete = $action === 'delete';
            $selected = $delete ? bulkSelection() : [];
            $apply = static fn (array $content): array => match (true) {
                $action === 'review_approve' => approveFiqh($content, $user ?? []),
                $section === 'reciters' => changeReaders($content, $delete),
                $section === 'appearance' => changeAppearance($content, $delete),
                $section === 'app_settings' => changeAppSettings($content, $seed['ayahCounts']),
                $section === 'season_dates' => changeSeasonDates($content, campaignToday()),
                $section === 'widget_content' => changeWidgetContent($content),
                $section === 'library_promo' => changeLibraryPromo($content),
                $section === 'story_titles' => changeStoryTitles($content),
                $section === 'adhkar_groups' => changeAdhkarGroups($content),
                $section === 'library_sections' => changeSections($content, $delete, $staged, $filename),
                $section === 'daily_duas' && $action === 'save' && $staged !== null
                    => attachDailyDuaRecording($content, field('original'), $staged),
                in_array($section, BOOK_SECTIONS, true) => changeBook($content, $section, $delete),
                default => changeContent($content, $seed['ayahCounts'], $section, $topic, $delete),
            };
            if ($selected !== [] && $section !== 'library_sections') {
                // Several items of one list, deleted together: each by the same single-item rules, saved as one revision or not at all.
                $field = bulkDeleteField($section) ?? throw new InvalidArgumentException('الحذف المتعدد غير متاح في هذا القسم.');
                $content = bulkApply($content, $field, $selected, $apply);
            } else {
                $content = $apply($content);
            }
            if ($section === 'library_sections') libraryAssertPlaybackStable($content, json_decode($row['published'] ?? 'null', true, 64, JSON_THROW_ON_ERROR));
            // A topic added or imported without an id gets one now; existing ids never change.
            $draft = encode(hisnTopicsEnsureIds($content));
        }
        $save = $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1');
        $save->execute([$draft]);
        return null;
    });
}

/** Apply the same visibility and compatibility projections to both protocols. */
function libraryPublicPayload(PDO $db, array $payload): array
{
    $schema = hasOwnAdhkar($payload['library'] ?? $payload) ? FEED_SCHEMA_OWN_ADHKAR : FEED_SCHEMA_VERSION;
    $payload = ['schemaVersion' => $schema] + $payload;
    require_once __DIR__ . '/fiqh-public.php';
    require_once __DIR__ . '/minbar.php';
    $payload = minbarProjection($db,$payload);
    return articleVisiblePayload(worshipProject(defaultsProject(quranResourcesProject(hadithProviderProject(fiqhLibraryFeedProjection($db, $payload))))));
}

function serveFeed(PDO $db): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    $body = $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn();
    if (!is_string($body)) {
        http_response_code(404);
        if ($method === 'GET') {
            echo '{"error":"no_publication"}';
        }
        exit;
    }
    // Every feed states its shape, so an app that cannot read a later shape
    // keeps the last feed it could (see FEED_SCHEMA_VERSION).
    $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    $payload = libraryPublicPayload($db, $payload);
    $body = encode($payload);
    // Keep the shared library within the existing client limit. If full
    // compatibility bodies are too large, retain genuine published titles
    // and links; the dedicated fiqh feed remains the complete reader.
    if (strlen($body)>FEED_MAX_BYTES && fiqhPublicEnabled($db)) {
        foreach ($payload['library']['fiqh']??[] as &$row) {
            unset($row['body']);
            $row['positions']=[];
        }
        unset($row);
        $body=encode($payload);
    }
    if (strlen($body) > FEED_MAX_BYTES) {
        // Old builds must retain their last compatible cache, not a partial library.
        http_response_code(413);
        exit;
    }
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    if ($method === 'GET') {
        echo $body;
    }
    exit;
}
