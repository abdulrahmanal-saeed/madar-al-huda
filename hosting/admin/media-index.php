<?php
declare(strict_types=1);

require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-media-gc.php';
require_once __DIR__ . '/academy-catalog.php';
require_once __DIR__ . '/library-media.php';
require_once __DIR__ . '/stories.php';
require_once __DIR__ . '/quran-editions.php';

/*
 * M5-01 (REQ-053): one index of every media file the project keeps, in whichever store it lives.
 *
 * - Identity: a file is an asset with a permanent id made from its store and its own key (a lesson media id, a library file name, a
 *   story episode name, a site path). Where the bytes sit, which version they are and what was derived from them are kept apart, so
 *   moving, hiding or replacing a file never changes who it is. Losing the index loses nothing: the same scan gives the same ids.
 * - The scan reads. It moves, renames and deletes nothing, publishes nothing and contacts no other server.
 * - It fails closed. A store that cannot be read is «not checked», never «missing»; a scan with one unread store or source is
 *   «partial», and nothing may be judged removable from a partial, stale or absent scan (mediaRemovalVerdict).
 * - References are read from drafts, the live copy, scheduled work and the copies kept for going back, plus a sweep of every other
 *   table: a table nobody described here still protects the files it names.
 *
 * All tables are additive.
 */

const MEDIA_SCAN_FRESH = 86400;
const MEDIA_WALK_LIMIT = 200000;
const MEDIA_STORES = [
    'files' => 'ملفات مركز الوسائط', 'academy' => 'الأكاديمية', 'library' => 'المكتبة (سلاسل وأدعية)', 'stories' => 'قصص الأنبياء', 'site' => 'ملفات الموقع والتصميم',
    'quran' => 'مصاحف مضافة', 'pilot' => 'مراجعات صوتية خاصة', 'quarantine' => 'الحجر', 'bundled' => 'مدمج داخل التطبيق', 'external' => 'روابط خارجية',
];
/** The logical folders of the media centre. Folders are labels: no file moves when its folder changes. */
const MEDIA_FOLDERS = [
    'app-images' => 'صور التطبيق', 'logos' => 'الشعارات', 'banners' => 'البنرات', 'covers' => 'الأغلفة', 'academy' => 'الأكاديمية', 'stories' => 'قصص الأنبياء',
    'seerah' => 'السيرة النبوية', 'series' => 'سلاسل المكتبة', 'journeys' => 'الرحلات', 'quran' => 'القرآن', 'audio' => 'الصوتيات', 'video' => 'الفيديوهات',
    'documents' => 'المستندات', 'quarantine' => 'الملفات المحجوزة للاستعادة',
];
/** Folders the owner may put a file in by hand; the others follow from what the file is. */
const MEDIA_FOLDERS_MANUAL = ['app-images', 'logos', 'banners', 'covers', 'academy', 'stories', 'seerah', 'series', 'journeys', 'documents'];
const MEDIA_REF_STATES = ['published' => 'منشور', 'draft' => 'مسودة', 'scheduled' => 'مجدول', 'retained' => 'نسخة محفوظة للرجوع'];
const MEDIA_EXTENSIONS = ['png' => 'image', 'jpg' => 'image', 'jpeg' => 'image', 'webp' => 'image', 'gif' => 'image', 'svg' => 'image', 'mp3' => 'audio', 'm4a' => 'audio',
    'mp4' => 'video', 'pdf' => 'document', 'vtt' => 'document', 'srt' => 'document', 'ttf' => 'document', 'otf' => 'document', 'woff2' => 'document'];
/** Public folders whose files belong to the owner. The deployed app itself (madar-web) is only looked up when something names it. */
const MEDIA_SITE_FOLDERS = ['uploads', 'journey-media', 'tafsir-journey-media'];
const MEDIA_SITE_HOST = 'quran.abdulrahmanalsaeed.com';
/** Tables that name files without using them: this index, the stores' own rows (read by their store), logs, secrets and private user data. */
const MEDIA_SWEEP_SKIP = '/^(?:sqlite_|media_|academy_media|academy_catalog_media|academy_drive_files|academy_import_|academy_rate_|academy_grant_log|academy_feed_cache|academy_catalog_attempts|academy_exam_attempts'
    . '|audit$|m1_|m2_events|m3_signing|m3_preview|m4_|cloud_|admin$|admin_settings$|auth_|users$|reports$|report_images$|agent_|oauth_|quran_edition_uploads|pilot_audio|library$|publications$|site_|notify_|content_news$|m3_drafts$|m3_draft_revisions$|m3_releases$'
    . '|journey_media$|journey_settings$|journey_setting_drafts$|journey_releases$|journey_events$|journey_imports$)/';

class MediaStoreUnavailable extends RuntimeException {}

function mediaMigrate(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec("CREATE TABLE IF NOT EXISTS media_assets(
        id TEXT PRIMARY KEY, store TEXT NOT NULL, asset_key TEXT NOT NULL, kind TEXT NOT NULL, title TEXT NOT NULL DEFAULT '',
        folder TEXT NOT NULL DEFAULT '', place TEXT NOT NULL DEFAULT '', protected INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '',
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, UNIQUE(store, asset_key))");
    $db->exec("CREATE TABLE IF NOT EXISTS media_versions(
        id INTEGER PRIMARY KEY AUTOINCREMENT, asset_id TEXT NOT NULL, version INTEGER NOT NULL, role TEXT NOT NULL, location TEXT NOT NULL,
        bytes INTEGER NOT NULL DEFAULT 0, disk INTEGER NOT NULL DEFAULT 0, inode TEXT NOT NULL DEFAULT '', mtime INTEGER NOT NULL DEFAULT 0,
        sha256 TEXT NOT NULL DEFAULT '', declared TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', width INTEGER, height INTEGER,
        state TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '', checked_at INTEGER, first_seen INTEGER NOT NULL, last_scan INTEGER NOT NULL)");
    $db->exec('CREATE INDEX IF NOT EXISTS media_versions_asset ON media_versions(asset_id, state)');
    $db->exec('CREATE INDEX IF NOT EXISTS media_versions_sha ON media_versions(sha256)');
    $db->exec("CREATE TABLE IF NOT EXISTS media_references(
        scan_id INTEGER NOT NULL, asset_id TEXT NOT NULL, domain TEXT NOT NULL, state TEXT NOT NULL, label TEXT NOT NULL,
        link TEXT NOT NULL DEFAULT '', uses INTEGER NOT NULL DEFAULT 1, PRIMARY KEY(scan_id, asset_id, domain, state, label))");
    $db->exec("CREATE TABLE IF NOT EXISTS media_scans(
        id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL, steps TEXT NOT NULL, actor TEXT NOT NULL,
        started_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, finished_at INTEGER)");
    // M5-02: files uploaded to the centre itself, what the owner wrote about any file, and what the last look at an outside link said.
    $db->exec("CREATE TABLE IF NOT EXISTS media_files(
        file_key TEXT PRIMARY KEY, sha256 TEXT NOT NULL, bytes INTEGER NOT NULL, kind TEXT NOT NULL, width INTEGER, height INTEGER,
        name TEXT NOT NULL, parent TEXT NOT NULL DEFAULT '', recipe TEXT NOT NULL DEFAULT '', actor TEXT NOT NULL, created_at INTEGER NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS media_meta(
        asset_id TEXT PRIMARY KEY, title_ar TEXT NOT NULL DEFAULT '', title_en TEXT NOT NULL DEFAULT '', alt_ar TEXT NOT NULL DEFAULT '', alt_en TEXT NOT NULL DEFAULT '',
        tags TEXT NOT NULL DEFAULT '', credit TEXT NOT NULL DEFAULT '', actor TEXT NOT NULL, updated_at INTEGER NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS media_links(asset_id TEXT PRIMARY KEY, status TEXT NOT NULL, code INTEGER NOT NULL, checked_at INTEGER NOT NULL)");
    $done[$db] = true;
}

// ---- Identity and places --------------------------------------------------------------------------------------------------------------------

function mediaAssetId(string $store, string $key): string
{
    return 'md-' . substr(hash('sha256', $store . "\n" . $key), 0, 20);
}

function mediaTableExists(PDO $db, string $table): bool
{
    $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
    $q->execute([$table]);
    return $q->fetchColumn() !== false;
}

/** The folder on disk behind a place name. A folder that is not there is «unavailable» for the stores that must have one. */
function mediaRoot(string $place): string
{
    $private = static fn (string $name): string => storage() . '/' . $name;
    return match ($place) {
        'files' => $private('media-files'),
        'academy' => defined('ACADEMY_MEDIA_DIR') ? ACADEMY_MEDIA_DIR : $private('academy-media'),
        'catalog' => defined('ACADEMY_CATALOG_MEDIA_DIR') ? ACADEMY_CATALOG_MEDIA_DIR : dirname(mediaRoot('academy')) . '/academy-catalog-media',
        'library' => $private('library-media'),
        'stories' => ROOT . '/Prophet Stories',
        'stories-archive' => $private('stories-archive'),
        'site' => ROOT,
        'quran' => defined('QURAN_EDITIONS_DIR') ? QURAN_EDITIONS_DIR : $private('quran-editions'),
        'pilot' => defined('PILOT_AUDIO_DIR') ? (string) constant('PILOT_AUDIO_DIR') : $private('pilot-audio'),
        'gc-quarantine' => academyGcStorageRoot() . '/' . ACADEMY_GC_QUARANTINE,
        'quarantine' => $private('media-quarantine'),
        default => throw new InvalidArgumentException('Unknown media place'),
    };
}

/** The file behind a location («library:Library-….mp3»), or null when the location is not a file of ours. Never follows «..» or a link. */
function mediaPath(string $location): ?string
{
    if (preg_match('/^([a-z-]+):(.+)$/Ds', $location, $m) !== 1 || in_array($m[1], ['external', 'bundled', 'drive'], true)) return null;
    if (str_contains($m[2], "\0") || preg_match('#(^|/)\.\.?(/|$)#', str_replace('\\', '/', $m[2])) === 1 || str_starts_with($m[2], '/')) return null;
    return mediaRoot($m[1]) . '/' . $m[2];
}

/**
 * Every file below a folder, or a refusal. Unlike a listing for display, a folder that cannot be opened, a link or a list that is too
 * long stops the store: an index with a hole in it must not look complete.
 *
 * @return array<string, array{bytes:int, disk:int, inode:string, mtime:int}> by relative path
 */
function mediaWalk(string $dir, bool $required = false, array $only = []): array
{
    clearstatcache();
    if (is_link($dir)) throw new MediaStoreUnavailable('المجلد رابط رمزي ولا يُقرأ.');
    if (!is_dir($dir)) {
        if ($required || file_exists($dir)) throw new MediaStoreUnavailable('المجلد غير موجود أو غير متاح.');
        return [];
    }
    $out = [];
    $stack = $only === [] ? [''] : array_values(array_filter($only, static fn (string $sub): bool => is_dir($dir . '/' . $sub) || is_link($dir . '/' . $sub)));
    while ($stack !== []) {
        $rel = array_pop($stack);
        if ($rel !== '' && is_link($dir . '/' . $rel)) throw new MediaStoreUnavailable('مجلد داخلي رابط رمزي: ' . basename($rel));
        $names = @scandir($rel === '' ? $dir : $dir . '/' . $rel);
        if ($names === false) throw new MediaStoreUnavailable('تعذّر فتح مجلد داخل المخزن.');
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            $child = $rel === '' ? $name : $rel . '/' . $name;
            $path = $dir . '/' . $child;
            if (is_link($path)) throw new MediaStoreUnavailable('المخزن يحتوي رابطًا رمزيًا: ' . $name);
            if (is_dir($path)) { $stack[] = $child; continue; }
            $stat = @stat($path);
            if ($stat === false) throw new MediaStoreUnavailable('تعذّرت قراءة ملف داخل المخزن.');
            if (count($out) >= MEDIA_WALK_LIMIT) throw new MediaStoreUnavailable('عدد الملفات أكبر من حد الفحص.');
            $out[$child] = ['bytes' => (int) $stat['size'], 'disk' => academyGcDiskBytes($stat),
                'inode' => (int) $stat['ino'] > 0 ? $stat['dev'] . ':' . $stat['ino'] : '', 'mtime' => (int) $stat['mtime']];
        }
    }
    ksort($out, SORT_STRING);
    return $out;
}

/** The files of one place. A folder that vanished while files were expected in it is unavailable (a disk not mounted), not empty. */
function mediaWalkPlace(PDO $db, string $place, bool $expected = false, array $only = []): array
{
    $dir = mediaRoot($place);
    if (!is_dir($dir) && !$expected) {
        $q = $db->prepare("SELECT 1 FROM media_versions WHERE state IN ('present', 'damaged', 'quarantined') AND substr(location, 1, ?) = ? LIMIT 1");
        $q->execute([strlen($place) + 1, $place . ':']);
        $expected = $q->fetchColumn() !== false;
    }
    // The same for a folder inside the place: files were seen in it, so its absence is not proof that they are gone.
    foreach ($only as $sub) {
        if (is_dir($dir . '/' . $sub)) continue;
        $q = $db->prepare("SELECT 1 FROM media_versions WHERE state IN ('present', 'damaged', 'quarantined') AND substr(location, 1, ?) = ? LIMIT 1");
        $q->execute([strlen("$place:$sub/"), "$place:$sub/"]);
        if ($q->fetchColumn() !== false) throw new MediaStoreUnavailable('مجلد «' . $sub . '» غير متاح. إن أُزيل عن قصد فأنشئه فارغًا ثم أعد الفحص.');
    }
    return mediaWalk($dir, $expected, $only);
}

function mediaKind(string $name): string
{
    return MEDIA_EXTENSIONS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'other';
}

/** The logical folders an asset appears in: where it belongs (chosen by the owner, or from what it is) and its type. */
function mediaFoldersOf(array $asset): array
{
    if ($asset['store'] === 'quarantine') return ['quarantine'];
    $place = $asset['folder'] !== '' ? $asset['folder'] : $asset['place'];
    $type = ['audio' => 'audio', 'video' => 'video', 'document' => 'documents'][$asset['kind']] ?? '';
    return array_values(array_unique(array_filter([$place, $type])));
}

// ---- Stores: what is on disk and what each store's own rows say about it ---------------------------------------------------------------------

/** One file record. [$facts] come from mediaWalk(), or null for a file a row names that is not on disk. */
function mediaFile(string $key, string $role, string $location, ?array $facts, array $more = []): array
{
    return $more + ['key' => $key, 'role' => $role, 'location' => $location, 'kind' => mediaKind($location), 'title' => '', 'place' => '', 'protected' => false, 'note' => '',
        'sha256' => '', 'expect' => null, 'detail' => '', 'state' => $facts === null ? 'missing' : 'present'] + ($facts ?? ['bytes' => 0, 'disk' => 0, 'inode' => '', 'mtime' => 0]);
}

/** @return array<string, array{title: string, published: bool}> */
function mediaAcademyLessons(PDO $db): array
{
    $out = [];
    if (!mediaTableExists($db, 'academy_items')) return $out;
    foreach ($db->query("SELECT i.id, i.published_revision, json_extract(r.body, '$.title.ar') AS title FROM academy_items i
        LEFT JOIN academy_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.revision WHERE i.kind = 'lesson'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string) $row['id']] = ['title' => (string) ($row['title'] ?? ''), 'published' => $row['published_revision'] !== null];
    }
    return $out;
}

/** @return array{files: list<array>, refs: list<array>, notes: array} */
function mediaStoreAcademy(PDO $db): array
{
    $files = $refs = $notes = [];
    $has = static fn (string $table): bool => mediaTableExists($db, $table) && $db->query("SELECT 1 FROM $table WHERE file IS NOT NULL LIMIT 1")->fetchColumn() !== false;
    $disk = mediaWalkPlace($db, 'academy', $has('academy_media'));
    $lessons = mediaAcademyLessons($db);
    $label = static fn (string $lesson): string => 'درس ' . $lesson . (($lessons[$lesson]['title'] ?? '') !== '' ? ' — ' . $lessons[$lesson]['title'] : '');
    $link = static fn (string $lesson): string => 'section=academy&tab=lessons&kind=lesson&id=' . rawurlencode($lesson);
    $names = ['audio' => 'صوت', 'video' => 'فيديو', 'subtitle' => 'ترجمة نصية', 'image' => 'صورة', 'pdf' => 'PDF'];
    $seen = $byPath = $active = [];
    if (mediaTableExists($db, 'academy_media_variants')) {
        $grants = !mediaTableExists($db, 'academy_import_grants') ? false
            : (bool) $db->query('SELECT 1 FROM academy_import_grants WHERE allow_media = 1 AND revoked_at IS NULL AND expires_at > ' . time() . ' LIMIT 1')->fetchColumn();
        $remote = 0;
        foreach ($db->query('SELECT * FROM academy_media_variants ORDER BY media_id')->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $key = 'variant:' . $v['media_id'];
            $title = $label((string) $v['lesson_id']) . ' · ' . ($names[$v['type']] ?? $v['type']) . ($v['lang'] !== '' ? ' ' . strtoupper((string) $v['lang']) : '') . ' · ' . $v['variant'] . ' v' . $v['version'];
            if ((int) $v['is_active'] === 1) $active[$v['lesson_id'] . '|' . $v['lang'] . '|' . $v['type']] = $v + ['key' => $key];
            if ($v['path'] === '') {
                // Known from the owner's Drive but not copied here. Fetching it needs a current import grant; what is already here does not.
                $remote++;
                $files[] = mediaFile($key, 'original', 'drive:' . $v['media_id'], null, ['kind' => MEDIA_EXTENSIONS[strtolower((string) $v['ext'])] ?? 'other', 'title' => $title, 'place' => 'academy', 'state' => 'remote',
                    'detail' => $grants ? 'في Drive ولم يُنزَّل بعد.' : 'في Drive ولم يُنزَّل، ولا توجد منحة استيراد سارية (انتهت أو أُلغيت).']);
                continue;
            }
            $seen[$v['path']] = true;
            $byPath[$v['path']] = $key;
            $files[] = mediaFile($key, 'original', 'academy:' . $v['path'], $disk[$v['path']] ?? null, ['title' => $title, 'place' => 'academy', 'sha256' => (string) $v['sha256'], 'expect' => (int) $v['bytes'] ?: null]);
            $refs[] = ['store' => 'academy', 'key' => $key, 'domain' => 'academy', 'label' => $label((string) $v['lesson_id']), 'link' => $link((string) $v['lesson_id']),
                'state' => (int) $v['is_active'] !== 1 ? 'retained' : (($lessons[$v['lesson_id']]['published'] ?? false) ? 'published' : 'draft')];
        }
        if ($remote > 0) $notes[] = $remote . ' نسخة معروفة في Drive ولم تُنزَّل' . ($grants ? '.' : '؛ لا توجد منحة استيراد سارية.');
    }
    if (mediaTableExists($db, 'academy_media')) {
        foreach ($db->query('SELECT * FROM academy_media WHERE file IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $state = ($lessons[$m['lesson_id']]['published'] ?? false) ? 'published' : 'draft';
            $twin = $active[$m['lesson_id'] . '|' . $m['language'] . '|' . $m['type']] ?? null;
            $key = $byPath[$m['file']] ?? ($twin !== null && $twin['sha256'] !== '' && $twin['sha256'] === $m['sha256'] ? $twin['key'] : 'slot:' . $m['id']);
            if (!isset($seen[$m['file']])) {
                // The copy the app is served. The same bytes as the chosen version: one asset, two physical places.
                $files[] = mediaFile($key, str_starts_with($key, 'slot:') ? 'original' : 'served', 'academy:' . $m['file'], $disk[$m['file']] ?? null,
                    ['title' => $label((string) $m['lesson_id']) . ' · ' . ($names[$m['type']] ?? $m['type']) . ' ' . strtoupper((string) $m['language']), 'place' => 'academy', 'sha256' => (string) $m['sha256'], 'expect' => (int) $m['bytes'] ?: null]);
            }
            $seen[$m['file']] = true;
            $refs[] = ['store' => 'academy', 'key' => $key, 'domain' => 'academy', 'label' => $label((string) $m['lesson_id']), 'link' => $link((string) $m['lesson_id']), 'state' => $state];
        }
    }
    $uploads = [];
    if (mediaTableExists($db, 'academy_media_uploads')) foreach ($db->query('SELECT id FROM academy_media_uploads')->fetchAll(PDO::FETCH_COLUMN) as $id) $uploads['upload-' . $id . '.part'] = true;
    foreach ($disk as $rel => $facts) {
        if (isset($seen[$rel])) continue;
        $part = str_ends_with($rel, '.part') || isset($uploads[$rel]);
        $files[] = mediaFile('file:' . $rel, 'original', 'academy:' . $rel, $facts, ['title' => basename($rel), 'place' => 'academy', 'protected' => $part, 'kind' => $part ? 'other' : mediaKind($rel),
            'note' => $part ? 'رفع أو تنزيل لم يكتمل' : '']);
    }
    // Files of lessons made in the dashboard (M4-10): published versions pin the exact file, and versions kept for going back still do.
    $disk = mediaWalkPlace($db, 'catalog', $has('academy_catalog_media'));
    $seen = [];
    if (mediaTableExists($db, 'academy_catalog_media')) {
        $titles = [];
        foreach ($db->query("SELECT id, json_extract(body, '$.title.ar') AS title FROM academy_catalog_items")->fetchAll(PDO::FETCH_ASSOC) as $row) $titles[$row['id']] = (string) ($row['title'] ?? '');
        $pins = [];
        foreach ($db->query('SELECT version, status, withdrawn_at, pins FROM academy_catalog_versions')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $state = $row['status'] === 'published' ? 'published' : 'retained';
            foreach (json_decode((string) $row['pins'], true, 64, JSON_THROW_ON_ERROR)['media'] ?? [] as $id => $_) $pins[$id][$state] = true;
        }
        foreach ($db->query('SELECT * FROM academy_catalog_media WHERE file IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $key = 'catalog:' . $m['id'];
            $seen[$m['file']] = true;
            $name = 'درس ' . (($titles[$m['lesson_id']] ?? '') !== '' ? $titles[$m['lesson_id']] : $m['lesson_id']);
            $files[] = mediaFile($key, 'original', 'catalog:' . $m['file'], $disk[$m['file']] ?? null, ['title' => $name . ' · ' . ($names[$m['type']] ?? $m['type']) . ' ' . strtoupper((string) $m['language']), 'place' => 'academy',
                'sha256' => (string) $m['sha256'], 'expect' => (int) $m['bytes'] ?: null]);
            $states = $pins[$m['id']] ?? [];
            if ($m['detached_at'] === null) $states += ['draft' => true];
            foreach (array_keys($states) as $state) $refs[] = ['store' => 'academy', 'key' => $key, 'domain' => 'academy', 'label' => $name, 'link' => 'section=academy&tab=builder&id=' . rawurlencode((string) $m['lesson_id']), 'state' => $state];
        }
    }
    foreach ($disk as $rel => $facts) {
        if (isset($seen[$rel])) continue;
        $files[] = mediaFile('catalog-file:' . $rel, 'original', 'catalog:' . $rel, $facts, ['title' => basename($rel), 'place' => 'academy', 'protected' => str_ends_with($rel, '.part')]);
    }
    return ['files' => $files, 'refs' => $refs, 'notes' => $notes];
}

/** Where an uploaded file is shown until the owner chooses a folder; sound and films have a folder of their own by type. */
function mediaFilesPlace(string $kind): string
{
    return $kind === 'image' ? 'app-images' : '';
}

/** Files uploaded to the media centre. They are private: a file is only public where a copy of it was put. */
function mediaStoreFiles(PDO $db): array
{
    $files = [];
    $rows = $db->query('SELECT * FROM media_files ORDER BY file_key')->fetchAll(PDO::FETCH_ASSOC);
    $disk = mediaWalkPlace($db, 'files', $rows !== []);
    foreach ($rows as $row) {
        $files[] = mediaFile($row['file_key'], $row['parent'] === '' ? 'original' : 'derivative', 'files:' . $row['file_key'], $disk[$row['file_key']] ?? null,
            ['title' => $row['name'], 'place' => mediaFilesPlace($row['kind']), 'sha256' => $row['sha256'], 'expect' => (int) $row['bytes']]);
        unset($disk[$row['file_key']]);
    }
    foreach ($disk as $rel => $facts) $files[] = mediaFile($rel, 'original', 'files:' . $rel, $facts, ['title' => basename($rel), 'place' => mediaFilesPlace(mediaKind($rel))]);
    return ['files' => $files, 'refs' => [], 'notes' => []];
}

function mediaStoreLibrary(PDO $db): array
{
    $files = [];
    $named = mediaTableExists($db, 'library') && $db->query("SELECT 1 FROM library WHERE draft LIKE '%Library-%' OR published LIKE '%Library-%'")->fetchColumn() !== false;
    foreach (mediaWalkPlace($db, 'library', $named) as $rel => $facts) {
        $files[] = mediaFile($rel, 'original', 'library:' . $rel, $facts, ['title' => $rel, 'place' => 'series', 'protected' => preg_match('/^Library-[a-f0-9]{32}\.(mp3|mp4)$/D', $rel) !== 1]);
    }
    return ['files' => $files, 'refs' => [], 'notes' => []];
}

function mediaStoryTitle(string $name): string
{
    if (preg_match('/\AMadar-([A-Za-z][A-Za-z-]*)-([0-9]{1,6})\.(mp3|mp4)\z/', $name, $m) !== 1) return $name;
    return 'قصة ' . str_replace('-', ' ', $m[1]) . ' · الحلقة ' . (int) $m[2] . ($m[3] === 'mp3' ? ' · صوت' : ' · فيديو');
}

function mediaStoreStories(PDO $db): array
{
    $files = $refs = [];
    foreach (mediaWalkPlace($db, 'stories', true) as $rel => $facts) {
        if (preg_match('/\AMadar-[A-Za-z][A-Za-z-]*-[0-9]{1,6}\.(mp3|mp4)\z/', $rel) !== 1) continue;   // the folder also holds its own page
        $files[] = mediaFile($rel, 'original', 'stories:' . $rel, $facts, ['title' => mediaStoryTitle($rel), 'place' => 'stories']);
        $refs[] = ['store' => 'stories', 'key' => $rel, 'domain' => 'stories', 'label' => mediaStoryTitle($rel), 'link' => 'section=stories', 'state' => 'published'];
    }
    foreach (mediaWalkPlace($db, 'stories-archive') as $rel => $facts) {
        $hidden = preg_match('/\A[a-f0-9]{16}--(Madar-[A-Za-z][A-Za-z-]*-[0-9]{1,6}\.(?:mp3|mp4))\z/', $rel, $m) === 1;
        $key = $hidden ? $m[1] : 'waiting:' . $rel;
        $files[] = mediaFile($key, $hidden ? 'hidden' : 'original', 'stories-archive:' . $rel, $facts, ['title' => $hidden ? mediaStoryTitle($m[1]) : 'رفع لم يكتمل', 'place' => 'stories', 'protected' => !$hidden, 'kind' => $hidden ? mediaKind($m[1]) : 'other']);
        if ($hidden) $refs[] = ['store' => 'stories', 'key' => $key, 'domain' => 'stories', 'label' => mediaStoryTitle($m[1]) . ' (مخفية)', 'link' => 'section=stories', 'state' => 'retained'];
    }
    return ['files' => $files, 'refs' => $refs, 'notes' => []];
}

/** Where a public file belongs, from its path. */
function mediaSitePlace(string $rel): string
{
    return match (true) {
        str_starts_with($rel, 'journey-media/'), str_starts_with($rel, 'tafsir-journey-media/') => mediaKind($rel) === 'image' ? 'covers' : 'journeys',
        default => 'app-images',
    };
}

function mediaStoreSite(PDO $db): array
{
    if (!is_dir(ROOT)) throw new MediaStoreUnavailable('مجلد الموقع غير متاح.');
    $files = [];
    foreach (mediaWalkPlace($db, 'site', true, MEDIA_SITE_FOLDERS) as $rel => $facts) {
        $known = mediaKind($rel) !== 'other';
        $files[] = mediaFile($rel, 'original', 'site:' . $rel, $facts, ['title' => basename($rel), 'place' => mediaSitePlace($rel), 'protected' => !$known, 'note' => $known ? '' : 'ليس ملف وسائط']);
    }
    return ['files' => $files, 'refs' => [], 'notes' => []];
}

/** A Mushaf edition is one asset: its pages and fonts only make sense together and are never offered for changing here. */
function mediaStoreQuran(PDO $db): array
{
    $sets = [];
    $files = [];
    foreach (mediaWalkPlace($db, 'quran') as $rel => $facts) {
        if (preg_match('#^([^/]+)/v([0-9]+)/#', $rel, $m) === 1) {
            $set = &$sets[$m[1] . '/v' . $m[2]];
            $set ??= ['bytes' => 0, 'disk' => 0, 'inode' => '', 'mtime' => 0, 'count' => 0];
            foreach (['bytes', 'disk'] as $field) $set[$field] += $facts[$field];
            $set['mtime'] = max($set['mtime'], $facts['mtime']);
            $set['count']++;
            unset($set);
            continue;
        }
        $files[] = mediaFile('file:' . $rel, 'original', 'quran:' . $rel, $facts, ['title' => 'رفع مصحف لم يكتمل', 'place' => 'quran', 'protected' => true, 'kind' => 'other']);
    }
    foreach ($sets as $key => $set) {
        $files[] = mediaFile($key, 'original', 'quran:' . $key . '/manifest.json', $set, ['title' => 'مصحف ' . $key . ' (' . $set['count'] . ' ملف)', 'kind' => 'document', 'place' => 'quran', 'protected' => true, 'note' => 'صفحات مصحف محمية: للعرض فقط']);
    }
    return ['files' => $files, 'refs' => [], 'notes' => []];
}

/** Private review recordings are counted for space only: they are not content and are never offered for reuse. */
function mediaStorePilot(PDO $db): array
{
    $files = [];
    foreach (mediaWalkPlace($db, 'pilot') as $rel => $facts) {
        $files[] = mediaFile($rel, 'original', 'pilot:' . $rel, $facts, ['title' => 'تسجيل مراجعة خاص', 'kind' => 'audio', 'place' => '', 'protected' => true, 'note' => 'تسجيل خاص بالمراجعين، يُدار من صفحته']);
    }
    return ['files' => $files, 'refs' => [], 'notes' => []];
}

function mediaStoreQuarantine(PDO $db): array
{
    $files = [];
    $titles = mediaTableExists($db, 'media_quarantine') ? $db->query('SELECT held, title FROM media_quarantine')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    foreach (['gc-quarantine', 'quarantine'] as $place) {
        foreach (mediaWalkPlace($db, $place) as $rel => $facts) {
            $files[] = mediaFile($place . '/' . $rel, 'quarantine', $place . ':' . $rel, $facts, ['title' => ($place === 'quarantine' ? $titles[$rel] ?? '' : '') ?: basename($rel), 'place' => 'quarantine', 'state' => 'quarantined']);
        }
    }
    return ['files' => $files, 'refs' => [], 'notes' => []];
}

// ---- References ----------------------------------------------------------------------------------------------------------------------------

/** The files a text names: library files, our own public paths, images inside the app and links to other sites. @return array<string, array{store: string, key: string}> */
function mediaTokens(string $text): array
{
    $out = [];
    $text = str_replace('\\/', '/', $text);
    $ext = implode('|', array_keys(MEDIA_EXTENSIONS));
    if (preg_match_all('/Library-[a-f0-9]{32}\.(?:mp3|mp4)/', $text, $m) > 0) foreach ($m[0] as $name) $out['library ' . $name] = ['store' => 'library', 'key' => $name];
    if (preg_match_all('/\bMadar-[A-Za-z][A-Za-z-]*-[0-9]{1,6}\.(?:mp3|mp4)\b/', $text, $m) > 0) foreach ($m[0] as $name) $out['stories ' . $name] = ['store' => 'stories', 'key' => $name];
    if (preg_match_all('#\bassets/(?:brand|images|icons)/[A-Za-z0-9._/-]+\.(?:' . $ext . ')\b#', $text, $m) > 0) foreach ($m[0] as $name) $out['bundled ' . $name] = ['store' => 'bundled', 'key' => $name];
    if (preg_match_all('#https?://[^\s"\'<>\\\\)]+?\.(?:' . $ext . ')(?![A-Za-z0-9])#i', $text, $m) > 0) {
        foreach ($m[0] as $url) {
            $parts = parse_url($url);
            if (!is_array($parts)) continue;
            $path = ltrim(rawurldecode((string) ($parts['path'] ?? '')), '/');
            if (strtolower((string) ($parts['host'] ?? '')) !== MEDIA_SITE_HOST) { $out['external ' . $url] = ['store' => 'external', 'key' => $url]; continue; }
            $name = basename($path);
            if (str_starts_with($path, 'Prophet Stories/') && mediaStoryTitle($name) !== $name) $out['stories ' . $name] = ['store' => 'stories', 'key' => $name];
            else $out['site ' . $path] = ['store' => 'site', 'key' => $path];
        }
    }
    // A path of this site written without its host (a journey cover).
    if (preg_match_all('#(?<![A-Za-z0-9._~%/-])/((?:' . implode('|', MEDIA_SITE_FOLDERS) . '|madar-web)/[A-Za-z0-9][A-Za-z0-9._/%-]*\.(?:' . $ext . '))(?![A-Za-z0-9])#i', $text, $m) > 0) {
        foreach ($m[1] as $path) $out['site ' . $path] = ['store' => 'site', 'key' => $path];
    }
    return $out;
}

/** Every string of a document with the chain of keys that leads to it. */
function mediaStrings(mixed $value, array $path = []): Generator
{
    if (is_string($value)) { yield $path => $value; return; }
    if (is_array($value)) foreach ($value as $key => $child) yield from mediaStrings($child, [...$path, $key]);
}

/** Reads one document: [$describe] turns a path into [domain, label, link]. */
function mediaDocumentRefs(array $document, string $state, callable $describe): array
{
    $refs = [];
    foreach (mediaStrings($document) as $path => $text) {
        if (strlen($text) < 5 || !str_contains($text, '.')) continue;
        foreach (mediaTokens($text) as $token) {
            [$domain, $label, $link] = $describe($path);
            $refs[] = $token + ['domain' => $domain, 'state' => $state, 'label' => $label, 'link' => $link];
        }
    }
    return $refs;
}

/** Arabic title of a row, or its id. */
function mediaRowTitle(mixed $row): string
{
    if (!is_array($row)) return '';
    $title = $row['title'] ?? $row['name'] ?? $row['ar'] ?? null;
    if (is_array($title)) $title = $title['ar'] ?? $title['en'] ?? null;
    return is_string($title) && trim($title) !== '' ? mb_substr(trim($title), 0, 120) : (is_string($row['id'] ?? null) ? $row['id'] : '');
}

/** What a place in the library document is, in the owner's words. */
function mediaLibraryPlace(array $doc, array $path): array
{
    $at = static function (int $depth) use ($doc, $path): mixed {
        $value = $doc;
        foreach (array_slice($path, 0, $depth) as $key) $value = is_array($value) ? ($value[$key] ?? null) : null;
        return $value;
    };
    if (($path[0] ?? '') === 'appearance' && ($path[1] ?? '') === 'sections') {
        $section = $at(3);
        $label = 'سلسلة «' . mediaRowTitle($section) . '»';
        if (($path[3] ?? '') === 'cover') $label = 'غلاف ' . $label;
        if (($path[3] ?? '') === 'seasons') {
            $label .= ' · ' . mediaRowTitle($at(5));
            if (($path[5] ?? '') === 'cover') $label = 'غلاف ' . $label;
            if (($path[5] ?? '') === 'episodes') $label .= ' · ' . mediaRowTitle($at(7));
        }
        return ['library', $label, 'section=library_sections&edit=' . rawurlencode((string) ($section['id'] ?? ''))];
    }
    if (($path[0] ?? '') === 'library' && ($path[1] ?? '') === 'articles') {
        return ['articles', (($path[3] ?? '') === 'coverImage' ? 'غلاف مقال «' : 'مقال «') . mediaRowTitle($at(3)) . '»', 'section=articles&edit=' . rawurlencode((string) ($at(3)['id'] ?? ''))];
    }
    if (($path[0] ?? '') === 'dailyDuas') return ['daily_duas', 'دعاء اليوم «' . mediaRowTitle($at(2)) . '»', 'section=daily_duas&edit=' . rawurlencode((string) ($at(2)['id'] ?? ''))];
    if (($path[0] ?? '') === 'reciters' || ($path[0] ?? '') === 'quranResources') return ['quran', 'القرّاء وموارد القرآن', 'section=quran_catalog'];
    if (($path[0] ?? '') === 'app') return ['app', 'الصفحة الرئيسية وإعدادات التطبيق', 'section=' . (($path[1] ?? '') === 'promo' ? 'library_promo' : 'app_settings')];
    return ['library', 'محتوى المكتبة (' . implode('/', array_slice(array_filter($path, 'is_string'), 0, 3)) . ')', 'section=home'];
}

function mediaLibraryDocument(string $json, string $state, ?string $as = null, string $link = ''): array
{
    $doc = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($doc)) return [];
    $refs = mediaDocumentRefs($doc, $state, $as === null ? static fn (array $path): array => mediaLibraryPlace($doc, $path) : static fn (array $path): array => ['library', $as, $link]);
    // A series the owner filed as Seerah belongs to that folder of the media centre.
    foreach ($doc['appearance']['sections'] ?? [] as $i => $section) {
        if (($section['contentType'] ?? '') !== 'seerah' && ($section['id'] ?? '') !== 'seerah') continue;
        $mine = json_encode($section['seasons'] ?? [], JSON_THROW_ON_ERROR);
        foreach ($refs as $n => $ref) if ($ref['store'] === 'library' && str_contains($mine, $ref['key'])) $refs[$n]['place'] = 'seerah';
    }
    foreach ($doc['quranResources']['hosted'] ?? [] as $row) {
        if (is_array($row) && isset($row['key'], $row['version'])) $refs[] = ['store' => 'quran', 'key' => $row['key'] . '/v' . $row['version'], 'domain' => 'quran', 'state' => $state, 'label' => $as ?? 'مصحف مضاف «' . ($row['name'] ?? $row['key']) . '»', 'link' => 'section=quran_catalog'];
    }
    return $refs;
}

function mediaRefsLibrary(PDO $db): array
{
    if (!mediaTableExists($db, 'library')) return [];
    $refs = [];
    $row = $db->query('SELECT draft, published FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    if (is_string($row['draft'] ?? null)) $refs = mediaLibraryDocument($row['draft'], 'draft');
    if (is_string($row['published'] ?? null)) $refs = [...$refs, ...mediaLibraryDocument($row['published'], 'published')];
    foreach ($db->query('SELECT revision FROM publications ORDER BY revision')->fetchAll(PDO::FETCH_COLUMN) as $revision) {
        $q = $db->prepare('SELECT body FROM publications WHERE revision = ?');
        $q->execute([$revision]);
        // One line for all kept copies: naming each would drown the places that matter.
        $refs = [...$refs, ...mediaUniqueRefs(mediaLibraryDocument((string) $q->fetchColumn(), 'retained', 'نسخ نشر سابقة للمكتبة', 'section=history'))];
    }
    return $refs;
}

/** One reference per file and place, so a copy counts once however often it repeats the name. */
function mediaUniqueRefs(array $refs): array
{
    $out = [];
    foreach ($refs as $ref) $out[$ref['store'] . "\n" . $ref['key'] . "\n" . $ref['label'] . "\n" . $ref['state']] = $ref;
    return array_values($out);
}

const MEDIA_ARTWORK_SLOTS = ['logoLight' => 'الشعار (فاتح)', 'logoDark' => 'الشعار (داكن)', 'wordmarkLight' => 'اسم التطبيق (فاتح)', 'wordmarkDark' => 'اسم التطبيق (داكن)', 'splashLight' => 'شاشة البداية (فاتح)',
    'splashDark' => 'شاشة البداية (داكن)', 'ayahLight' => 'آية البداية (فاتح)', 'ayahDark' => 'آية البداية (داكن)', 'emblem' => 'رمز التحميل', 'orbit' => 'حلقة التحميل'];

function mediaRefsDesign(PDO $db): array
{
    $refs = [];
    $slots = MEDIA_ARTWORK_SLOTS;
    $describe = static function (array $path) use ($slots): array {
        foreach ($path as $key) {
            if (is_string($key) && isset($slots[$key])) return ['design', 'تصميم التطبيق: ' . $slots[$key], 'section=m3_release'];
            if ($key === 'layouts') return ['design', 'ترتيب شاشة', 'section=screens'];
            if ($key === 'home') return ['design', 'الصفحة الرئيسية', 'section=m3_release'];
            if ($key === 'campaigns') return ['design', 'حملة موسمية', 'section=m3_release'];
        }
        return ['design', 'تصميم التطبيق', 'section=m3_release'];
    };
    $read = static fn (string $json, string $state): array => is_array($doc = json_decode($json, true, 64, JSON_THROW_ON_ERROR)) ? mediaUniqueRefs(mediaDocumentRefs($doc, $state, $describe)) : [];
    if (mediaTableExists($db, 'm3_drafts')) foreach ($db->query('SELECT body FROM m3_drafts')->fetchAll(PDO::FETCH_COLUMN) as $body) $refs = [...$refs, ...$read((string) $body, 'draft')];
    if (mediaTableExists($db, 'm3_draft_revisions')) foreach ($db->query('SELECT body FROM m3_draft_revisions') as $row) $refs = [...$refs, ...$read((string) $row['body'], 'retained')];
    if (mediaTableExists($db, 'm3_releases')) foreach ($db->query('SELECT status, payload_json FROM m3_releases') as $row) {
        $refs = [...$refs, ...$read((string) $row['payload_json'], ['published' => 'published', 'staged' => 'draft'][$row['status']] ?? 'retained')];
    }
    return $refs;
}

function mediaRefsJourneys(PDO $db): array
{
    $refs = [];
    $title = static function (string $id) use ($db): string {
        static $names = [];
        if (isset($names[$id])) return $names[$id];
        $q = $db->prepare('SELECT r.body FROM journey_definition_heads h JOIN journey_definition_revisions r ON r.journey_id = h.journey_id AND r.revision = h.revision WHERE h.journey_id = ?');
        $q->execute([$id]);
        $body = json_decode((string) ($q->fetchColumn() ?: 'null'), true);
        return $names[$id] = 'رحلة «' . (mediaRowTitle($body) ?: $id) . '»';
    };
    $link = static fn (string $id, string $view): string => 'section=journeys&journey=' . rawurlencode($id) . '&view=' . $view;
    if (mediaTableExists($db, 'journey_settings')) foreach ($db->query('SELECT journey_id, body FROM journey_settings')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $body = json_decode((string) $row['body'], true, 64, JSON_THROW_ON_ERROR);
        $refs = [...$refs, ...mediaDocumentRefs($body, ($body['enabled'] ?? false) === true ? 'published' : 'draft', static fn (array $p): array => ['journeys', 'غلاف ' . $title($row['journey_id']), $link($row['journey_id'], 'settings')])];
    }
    if (mediaTableExists($db, 'journey_setting_drafts')) foreach ($db->query('SELECT journey_id, body FROM journey_setting_drafts')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $refs = [...$refs, ...mediaDocumentRefs(json_decode((string) $row['body'], true, 64, JSON_THROW_ON_ERROR), 'draft', static fn (array $p): array => ['journeys', 'غلاف ' . $title($row['journey_id']), $link($row['journey_id'], 'settings')])];
    }
    $live = [];
    if (mediaTableExists($db, 'journey_releases')) {
        $last = $db->query('SELECT journey_id, MAX(id) FROM journey_releases GROUP BY journey_id')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($db->query('SELECT id, journey_id, action, snapshot FROM journey_releases') as $row) {
            $now = (int) $last[$row['journey_id']] === (int) $row['id'] && $row['action'] === 'release';
            if ($now) $live[$row['journey_id']] = (string) $row['snapshot'];
            $refs = [...$refs, ...mediaUniqueRefs(mediaDocumentRefs((array) json_decode((string) $row['snapshot'], true, 64, JSON_THROW_ON_ERROR), $now ? 'published' : 'retained',
                static fn (array $p): array => ['journeys', $title($row['journey_id']) . ($now ? '' : ' (إصدار سابق)'), $link($row['journey_id'], 'review')]))];
        }
    }
    if (mediaTableExists($db, 'journey_media')) foreach ($db->query('SELECT journey_id, media_id, session_id, body FROM journey_media')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $body = json_decode((string) $row['body'], true, 64, JSON_THROW_ON_ERROR);
        // The feed names a journey's media by id; a released journey may be serving it.
        $state = isset($live[$row['journey_id']]) ? 'published' : 'draft';
        $refs = [...$refs, ...mediaUniqueRefs(mediaDocumentRefs($body, $state, static fn (array $p): array => ['journeys', $title($row['journey_id']) . ' · جلسة ' . $row['session_id'] . ' · ' . mediaRowTitle($body), $link($row['journey_id'], 'media')]))];
    }
    return $refs;
}

/** Every other table that names a file. Unknown tables protect what they mention, under their own name. */
function mediaRefsSweep(PDO $db): array
{
    $known = ['academy_revisions' => ['academy', 'محتوى الأكاديمية', 'section=academy'], 'academy_catalog_items' => ['academy', 'دروس من لوحة التحكم', 'section=academy&tab=builder'], 'academy_catalog_blobs' => ['academy', 'نسخ منشورة من دروس اللوحة', 'section=academy&tab=builder'],
        'hadith_revisions' => ['hadith', 'موسوعة الحديث', 'section=hadith_editor'], 'm2_workspace_autosaves' => ['workspace', 'حفظ تلقائي في مساحة التحرير', 'section=workspace'], 'm2_workspace_recoveries' => ['workspace', 'نسخ استعادة في مساحة التحرير', 'section=workspace'],
        'm2_workspace_revisions' => ['workspace', 'نسخ سابقة في مساحة التحرير', 'section=workspace'], 'm2_recycle_bin' => ['workspace', 'سلة المحذوفات', 'section=recycle_bin'], 'm2_bulk_jobs' => ['workspace', 'عملية جماعية', 'section=bulk_center'],
        'm2_theme_documents' => ['design', 'ثيم', 'section=design_studio'], 'm2_theme_revisions' => ['design', 'نسخة سابقة من ثيم', 'section=design_studio'], 'pilot_revisions' => ['pilot', 'درس تجريبي', 'section=pilot']];
    $draft = ['academy_catalog_items', 'm2_workspace_autosaves', 'm2_bulk_jobs', 'm2_theme_documents'];
    $refs = [];
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (preg_match(MEDIA_SWEEP_SKIP, $table) === 1) continue;
        $quoted = '"' . str_replace('"', '""', $table) . '"';
        [$domain, $label, $link] = $known[$table] ?? ['other', 'جدول ' . $table, ''];
        foreach ($db->query("PRAGMA table_info($quoted)")->fetchAll(PDO::FETCH_ASSOC) as $column) {
            if (!in_array(strtoupper((string) $column['type']), ['TEXT', ''], true)) continue;
            $name = '"' . str_replace('"', '""', (string) $column['name']) . '"';
            $like = implode(' OR ', array_map(static fn (string $ext): string => "$name LIKE '%.$ext%'", array_keys(MEDIA_EXTENSIONS)));
            $rows = $db->query("SELECT $name AS body FROM $quoted WHERE $name IS NOT NULL AND ($like)");
            while (($body = $rows->fetchColumn()) !== false) {
                foreach (mediaTokens((string) $body) as $token) $refs[] = $token + ['domain' => $domain, 'state' => in_array($table, $draft, true) ? 'draft' : 'retained', 'label' => $label, 'link' => $link];
            }
        }
    }
    return $refs;
}

/** Whatever else knows about media (scheduled work, campaigns) registers a step here: name => callable(PDO): list of refs. */
function mediaReferenceSources(): array
{
    $sources = ['library' => mediaRefsLibrary(...), 'design' => mediaRefsDesign(...), 'journeys' => mediaRefsJourneys(...), 'sweep' => mediaRefsSweep(...)];
    foreach (['publicationMediaRefs' => 'schedule', 'campaignMediaRefs' => 'campaigns', 'siteMediaRefs' => 'website', 'notifyMediaRefs' => 'notifications', 'booksMediaRefs' => 'books'] as $function => $name) if (function_exists($function)) $sources[$name] = $function(...);
    return $sources;
}

function mediaStoreReaders(): array
{
    return ['files' => mediaStoreFiles(...), 'academy' => mediaStoreAcademy(...), 'library' => mediaStoreLibrary(...), 'stories' => mediaStoreStories(...), 'site' => mediaStoreSite(...),
        'quran' => mediaStoreQuran(...), 'pilot' => mediaStorePilot(...), 'quarantine' => mediaStoreQuarantine(...)];
}

// ---- The scan ------------------------------------------------------------------------------------------------------------------------------

/** All steps in order: the stores first, so a reference to a file nobody has is seen as such. */
function mediaScanSteps(): array
{
    return [...array_map(static fn (string $s): string => 'store:' . $s, array_keys(mediaStoreReaders())), ...array_map(static fn (string $s): string => 'refs:' . $s, array_keys(mediaReferenceSources()))];
}

/** Starts a scan, or returns the one that is still open: an interrupted scan is continued, never doubled. */
function mediaScanStart(PDO $db, string $actor, ?int $now = null): int
{
    mediaMigrate($db);
    $now ??= time();
    return locked($db, static function () use ($db, $actor, $now): int {
        $open = $db->query("SELECT id FROM media_scans WHERE status = 'running' ORDER BY id DESC LIMIT 1")->fetchColumn();
        if ($open !== false) return (int) $open;
        $db->prepare("INSERT INTO media_scans(status, steps, actor, started_at, updated_at) VALUES('running', ?, ?, ?, ?)")
            ->execute([json_encode(array_fill_keys(mediaScanSteps(), ['state' => 'pending']), JSON_THROW_ON_ERROR), $actor, $now, $now]);
        return (int) $db->lastInsertId();
    });
}

function mediaScan(PDO $db, int $id): ?array
{
    $q = $db->prepare('SELECT * FROM media_scans WHERE id = ?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $row['steps'] = json_decode((string) $row['steps'], true, 16, JSON_THROW_ON_ERROR);
    return $row;
}

/** Writes one store's files. Called inside the transaction of its step. */
function mediaApplyFiles(PDO $db, int $scan, string $store, array $files, int $now): array
{
    $asset = $db->prepare('INSERT INTO media_assets(id, store, asset_key, kind, title, place, protected, note, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)
        ON CONFLICT(id) DO UPDATE SET kind = excluded.kind, title = excluded.title, place = CASE WHEN media_assets.place = \'seerah\' THEN media_assets.place ELSE excluded.place END,
        protected = excluded.protected, note = excluded.note, updated_at = excluded.updated_at');
    $find = $db->prepare('SELECT * FROM media_versions WHERE asset_id = ? AND role = ? ORDER BY version DESC, id DESC');
    $next = $db->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM media_versions WHERE asset_id = ?');
    $insert = $db->prepare('INSERT INTO media_versions(asset_id, version, role, location, bytes, disk, inode, mtime, sha256, declared, state, detail, first_seen, last_scan) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $update = $db->prepare('UPDATE media_versions SET location = ?, bytes = ?, disk = ?, inode = ?, mtime = ?, sha256 = ?, declared = ?, state = ?, detail = ?, checked_at = ?, last_scan = ? WHERE id = ?');
    $count = ['files' => 0, 'missing' => 0];
    foreach ($files as $f) {
        $id = mediaAssetId($store, $f['key']);
        $asset->execute([$id, $store, $f['key'], $f['kind'], mb_substr($f['title'], 0, 300), $f['place'], $f['protected'] ? 1 : 0, $f['note'], $now, $now]);
        [$state, $detail] = [$f['state'], $f['detail']];
        if ($state === 'present' && $f['expect'] !== null && $f['bytes'] !== $f['expect']) [$state, $detail] = ['damaged', 'الحجم على القرص يختلف عن المسجَّل.'];
        if ($state === 'present' && $f['bytes'] === 0) [$state, $detail] = ['damaged', 'الملف فارغ.'];
        if ($state === 'missing') { $count['missing']++; $detail = 'مسجَّل في قاعدة البيانات وغير موجود على القرص.'; } elseif ($state !== 'remote') $count['files']++;
        $find->execute([$id, $f['role']]);
        $match = null;
        foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $old) {
            if ((int) $old['last_scan'] === $scan) continue;   // already another file of this scan
            $same = (int) $old['bytes'] === $f['bytes'] && (int) $old['mtime'] === $f['mtime'];
            if ($f['state'] === 'missing' || $f['state'] === 'remote' ? $old['location'] === $f['location'] : $same) { $match = $old; break; }
        }
        if ($match === null) {
            $next->execute([$id]);
            $insert->execute([$id, (int) $next->fetchColumn(), $f['role'], $f['location'], $f['bytes'], $f['disk'], $f['inode'], $f['mtime'], $f['sha256'], $f['sha256'], $state, $detail, $now, $scan]);
            continue;
        }
        // The same bytes as last time (perhaps in a new place): what was proven about them still holds, unless the store now declares another digest.
        $kept = $f['sha256'] === '' || $f['sha256'] === $match['declared'];
        $verified = $kept && $match['checked_at'] !== null && $f['state'] !== 'missing';
        if ($verified && $match['state'] === 'damaged' && $state === 'present') [$state, $detail] = ['damaged', $match['detail']];
        $facts = $f['state'] === 'missing' ? $match : $f;   // keep what the file was when it was last seen
        $update->execute([$f['location'], $facts['bytes'], $f['disk'], $f['inode'], $facts['mtime'], $verified || $f['sha256'] === '' ? $match['sha256'] : $f['sha256'], $f['sha256'], $state, $detail, $verified ? $match['checked_at'] : null, $scan, $match['id']]);
    }
    // The store was read to the end, so what it no longer holds is really gone. (A store that could not be read never gets here.)
    $gone = $db->prepare("UPDATE media_versions SET state = 'missing', disk = 0, inode = '', detail = 'كان موجودًا في فحص سابق ولم يعد على القرص.', last_scan = ?
        WHERE last_scan < ? AND state NOT IN ('missing', 'replaced', 'held') AND asset_id IN (SELECT id FROM media_assets WHERE store = ?)");
    $gone->execute([$scan, $scan, $store]);
    return $count + ['gone' => $gone->rowCount()];
}

/** Writes references. A file that is named but unknown to its store becomes an asset of its own, so the owner sees the broken place. */
function mediaApplyRefs(PDO $db, int $scan, array $refs, array $steps, int $now): array
{
    $exists = $db->prepare('SELECT 1 FROM media_assets WHERE id = ?');
    $asset = $db->prepare('INSERT INTO media_assets(id, store, asset_key, kind, title, place, protected, note, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $version = $db->prepare('INSERT INTO media_versions(asset_id, version, role, location, bytes, disk, inode, mtime, state, detail, first_seen, last_scan) VALUES(?, 1, \'original\', ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $touch = $db->prepare('UPDATE media_versions SET last_scan = ?, state = ?, detail = ?, bytes = ?, disk = ?, inode = ?, mtime = ?, checked_at = CASE WHEN bytes = ? AND mtime = ? THEN checked_at ELSE NULL END WHERE asset_id = ?');
    $place = $db->prepare('UPDATE media_assets SET place = ? WHERE id = ?');
    $save = $db->prepare('INSERT INTO media_references(scan_id, asset_id, domain, state, label, link) VALUES(?,?,?,?,?,?)
        ON CONFLICT(scan_id, asset_id, domain, state, label) DO UPDATE SET uses = uses + 1');
    $handled = [];
    foreach ($refs as $ref) {
        $id = mediaAssetId($ref['store'], $ref['key']);
        if (!isset($handled[$id])) {
            $handled[$id] = true;
            // Files outside the walked folders are looked at one by one, on every scan.
            $loose = in_array($ref['store'], ['external', 'bundled'], true) || ($ref['store'] === 'site' && !in_array(explode('/', $ref['key'])[0], MEDIA_SITE_FOLDERS, true));
            $exists->execute([$id]);
            $known = $exists->fetchColumn() !== false;
            if (!$known || $loose) {
                $facts = ['bytes' => 0, 'disk' => 0, 'inode' => '', 'mtime' => 0];
                $location = ($ref['store'] === 'quran' ? 'quran:' . $ref['key'] . '/manifest.json' : $ref['store'] . ':' . $ref['key']);
                if ($ref['store'] === 'external') [$state, $detail] = ['external', 'على موقع آخر.'];
                elseif ($ref['store'] === 'bundled') [$state, $detail] = ['bundled', 'صورة داخل التطبيق نفسه.'];
                elseif (($steps['store:' . $ref['store']]['state'] ?? '') !== 'ok') [$state, $detail] = ['unknown', 'لم يُفحص مخزنه بعد.'];
                else {
                    [$state, $detail] = ['missing', 'مذكور في المحتوى وغير موجود على القرص.'];
                    $path = $loose ? mediaPath($location) : null;
                    if ($path !== null && is_file($path) && !is_link($path) && ($stat = @stat($path)) !== false) {
                        [$state, $detail] = ['present', ''];
                        $facts = ['bytes' => (int) $stat['size'], 'disk' => academyGcDiskBytes($stat), 'inode' => (int) $stat['ino'] > 0 ? $stat['dev'] . ':' . $stat['ino'] : '', 'mtime' => (int) $stat['mtime']];
                    }
                }
                if (!$known) {
                    $bundled = $ref['store'] === 'bundled';
                    $asset->execute([$id, $ref['store'], $ref['key'], mediaKind((string) parse_url($ref['key'], PHP_URL_PATH) ?: $ref['key']), mb_substr(basename($ref['key']), 0, 300),
                        $bundled ? (preg_match('/logo|wordmark/', $ref['key']) === 1 ? 'logos' : 'app-images') : ($ref['store'] === 'site' ? mediaSitePlace($ref['key']) : ($ref['store'] === 'external' ? 'covers' : ($ref['store'] === 'library' ? 'series' : $ref['store']))),
                        $loose ? 1 : 0, $bundled ? 'جزء من نسخة التطبيق، يتغيّر مع إصدار جديد' : '', $now, $now]);
                    $version->execute([$id, $location, $facts['bytes'], $facts['disk'], $facts['inode'], $facts['mtime'], $state, $detail, $now, $scan]);
                } else $touch->execute([$scan, $state, $detail, $facts['bytes'], $facts['disk'], $facts['inode'], $facts['mtime'], $facts['bytes'], $facts['mtime'], $id]);
            }
        }
        if (isset($ref['place'])) $place->execute([$ref['place'], $id]);
        if (!isset(MEDIA_REF_STATES[$ref['state']])) throw new LogicException('Unknown reference state');
        $save->execute([$scan, $id, $ref['domain'], $ref['state'], mb_substr($ref['label'], 0, 300), $ref['link']]);
    }
    return ['refs' => count($refs)];
}

/**
 * Runs the next step of a scan. The reading happens outside the write lock; the result and the step's mark are written together, so a
 * step that dies half-way leaves no trace and is simply done again. Returns the scan after the step.
 */
function mediaScanStep(PDO $db, int $id, ?array $readers = null, ?array $sources = null, ?int $now = null): array
{
    $scan = mediaScan($db, $id) ?? throw new InvalidArgumentException('الفحص غير موجود.');
    if ($scan['status'] !== 'running') return $scan;
    $readers ??= mediaStoreReaders();
    $sources ??= mediaReferenceSources();
    $step = null;
    foreach ($scan['steps'] as $name => $facts) if ($facts['state'] === 'pending') { $step = $name; break; }
    if ($step !== null) {
        [$type, $name] = explode(':', $step, 2);
        $result = null;
        $error = '';
        try {
            $reader = ($type === 'store' ? $readers : $sources)[$name] ?? throw new MediaStoreUnavailable('مصدر غير معروف.');
            $result = $reader($db);
        } catch (Throwable $failure) {
            // Only our own wording is shown: other messages may carry private paths or values.
            $error = $failure instanceof MediaStoreUnavailable ? $failure->getMessage() : 'تعذّرت القراءة (' . (new ReflectionClass($failure))->getShortName() . ').';
            error_log('Madar media scan: ' . $step . ' ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
        }
    }
    return locked($db, static function () use ($db, $id, $step, $result, $error, $now): array {
        $now ??= time();
        $scan = mediaScan($db, $id);
        if ($scan['status'] !== 'running') return $scan;
        if ($step !== null && ($scan['steps'][$step]['state'] ?? '') === 'pending') {
            [$type, $name] = explode(':', $step, 2);
            if ($result === null) $scan['steps'][$step] = ['state' => 'unavailable', 'error' => $error];
            elseif ($type === 'store') {
                $count = mediaApplyFiles($db, $id, $name, $result['files'], $now);
                $count += mediaApplyRefs($db, $id, $result['refs'], $scan['steps'], $now);
                $scan['steps'][$step] = ['state' => 'ok', 'notes' => $result['notes']] + $count;
            } else $scan['steps'][$step] = ['state' => 'ok'] + mediaApplyRefs($db, $id, $result, $scan['steps'], $now);
        }
        $states = array_column($scan['steps'], 'state');
        if (!in_array('pending', $states, true)) {
            $scan['status'] = in_array('unavailable', $states, true) ? 'partial' : 'complete';
            $scan['finished_at'] = $now;
            $db->prepare('DELETE FROM media_references WHERE scan_id < ?')->execute([$id]);
            // An asset that only existed because something named it, and nothing does any more, was never a file of ours.
            if ($scan['status'] === 'complete') {
                $db->prepare("DELETE FROM media_versions WHERE state IN ('external', 'bundled', 'missing', 'unknown') AND asset_id IN (SELECT a.id FROM media_assets a
                    WHERE a.folder = '' AND a.store IN ('external', 'bundled') AND NOT EXISTS(SELECT 1 FROM media_references r WHERE r.scan_id = ? AND r.asset_id = a.id))")->execute([$id]);
                $db->exec("DELETE FROM media_assets WHERE store IN ('external', 'bundled') AND folder = '' AND NOT EXISTS(SELECT 1 FROM media_versions v WHERE v.asset_id = media_assets.id)");
            }
        }
        $db->prepare('UPDATE media_scans SET status = ?, steps = ?, updated_at = ?, finished_at = ? WHERE id = ?')
            ->execute([$scan['status'], json_encode($scan['steps'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $now, $scan['finished_at'], $id]);
        return $scan;
    });
}

/** Works through a scan for at most [$seconds]; the page or the worker calls again until it is finished. */
function mediaScanRun(PDO $db, string $actor, float $seconds = 20.0): array
{
    $id = mediaScanStart($db, $actor);
    $until = microtime(true) + $seconds;
    do $scan = mediaScanStep($db, $id); while ($scan['status'] === 'running' && microtime(true) < $until);
    return $scan;
}

/** The last scan that reached its end (complete or partial), or null. */
function mediaLatestScan(PDO $db): ?array
{
    mediaMigrate($db);
    $id = $db->query("SELECT id FROM media_scans WHERE status <> 'running' ORDER BY id DESC LIMIT 1")->fetchColumn();
    return $id === false ? null : mediaScan($db, (int) $id);
}

function mediaOpenScan(PDO $db): ?array
{
    mediaMigrate($db);
    $id = $db->query("SELECT id FROM media_scans WHERE status = 'running' ORDER BY id DESC LIMIT 1")->fetchColumn();
    return $id === false ? null : mediaScan($db, (int) $id);
}

// ---- Proving the bytes ----------------------------------------------------------------------------------------------------------------------

/** What is wrong with a readable file, or ''. Images are decoded; the content must be the type its name says. */
function mediaInspect(string $path, string $name): array
{
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $kind = mediaKind($name);
    $facts = ['mime' => $mime, 'width' => null, 'height' => null, 'problem' => ''];
    if ($kind === 'image' && !str_ends_with(strtolower($name), '.svg')) {
        $size = @getimagesize($path);
        if ($size === false || $size[0] < 1 || $size[1] < 1) return ['problem' => 'الصورة تالفة أو ليست صورة.'] + $facts;
        [$facts['width'], $facts['height']] = [$size[0], $size[1]];
    }
    $good = match ($kind) {
        'image' => str_starts_with($mime, 'image/'),
        'audio' => str_starts_with($mime, 'audio/') || $mime === 'video/mp4' || $mime === 'application/octet-stream',
        'video' => str_starts_with($mime, 'video/') || $mime === 'application/mp4' || $mime === 'application/octet-stream',
        default => !str_ends_with(strtolower($name), '.pdf') || $mime === 'application/pdf',
    };
    if (!$good) $facts['problem'] = 'محتوى الملف لا يطابق امتداده.';
    return $facts;
}

/** Hashes files that were never proven, smallest first, until the time or size budget ends. @return array{checked: int, damaged: int, left: int} */
function mediaVerify(PDO $db, float $seconds = 15.0, int $maxBytes = 2147483648, ?string $asset = null): array
{
    mediaMigrate($db);
    $until = microtime(true) + $seconds;
    $done = ['checked' => 0, 'damaged' => 0];
    $where = "v.state = 'present' AND v.checked_at IS NULL AND a.store NOT IN ('quran', 'pilot', 'external', 'bundled')" . ($asset === null ? '' : ' AND v.asset_id = ?');
    $q = $db->prepare("SELECT v.* FROM media_versions v JOIN media_assets a ON a.id = v.asset_id WHERE $where ORDER BY v.bytes, v.id LIMIT 500");
    $q->execute($asset === null ? [] : [$asset]);
    $save = $db->prepare('UPDATE media_versions SET sha256 = ?, mime = ?, width = ?, height = ?, state = ?, detail = ?, checked_at = ? WHERE id = ? AND bytes = ? AND mtime = ? AND state = \'present\'');
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (microtime(true) >= $until || ($maxBytes -= (int) $row['bytes']) < 0) break;
        $path = mediaPath($row['location']);
        clearstatcache(true, (string) $path);
        $stat = $path === null || is_link($path) ? false : @stat($path);
        if ($stat === false || $stat['size'] !== (int) $row['bytes'] || $stat['mtime'] !== (int) $row['mtime']) continue;   // moved or changed since the scan: the next scan decides
        $sha = @hash_file('sha256', $path);
        if (!is_string($sha)) continue;
        $facts = mediaInspect($path, $row['location']);
        $problem = $row['declared'] !== '' && !hash_equals($row['declared'], $sha) ? 'البصمة تختلف عن المسجَّلة: تغيّر محتوى الملف.' : $facts['problem'];
        $save->execute([$sha, $facts['mime'], $facts['width'], $facts['height'], $problem === '' ? 'present' : 'damaged', $problem, time(), $row['id'], $row['bytes'], $row['mtime']]);
        $done['checked']++;
        if ($problem !== '') $done['damaged']++;
    }
    $left = $db->prepare("SELECT COUNT(*) FROM media_versions v JOIN media_assets a ON a.id = v.asset_id WHERE $where");
    $left->execute($asset === null ? [] : [$asset]);
    return $done + ['left' => (int) $left->fetchColumn()];
}

// ---- Reading the index ----------------------------------------------------------------------------------------------------------------------

function mediaAsset(PDO $db, string $id): ?array
{
    mediaMigrate($db);
    $q = $db->prepare('SELECT * FROM media_assets WHERE id = ?');
    $q->execute([$id]);
    $asset = $q->fetch(PDO::FETCH_ASSOC);
    if ($asset === false) return null;
    $q = $db->prepare('SELECT * FROM media_versions WHERE asset_id = ? ORDER BY version DESC, id DESC');
    $q->execute([$id]);
    return $asset + ['versions' => $q->fetchAll(PDO::FETCH_ASSOC)];
}

/** Assets holding exactly the same bytes (by proven or declared digest). @return list<string> ids without [$id] */
function mediaTwins(PDO $db, string $id): array
{
    $q = $db->prepare("SELECT DISTINCT o.asset_id FROM media_versions m JOIN media_versions o ON o.sha256 = m.sha256 AND o.asset_id <> m.asset_id
        WHERE m.asset_id = ? AND m.sha256 <> '' AND m.state = 'present' AND o.state = 'present' ORDER BY o.asset_id");
    $q->execute([$id]);
    return $q->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * «Where is it used?»: the places that name this file, then the places that use an identical copy of it. Draft and live mentions of one
 * place are one place with two states.
 *
 * @return list<array{domain: string, label: string, link: string, states: list<string>, uses: int, copy: ?string}>
 */
function mediaUsage(PDO $db, string $id, bool $withCopies = true): array
{
    $scan = mediaLatestScan($db);
    if ($scan === null) return [];
    $out = [];
    foreach ([$id, ...($withCopies ? mediaTwins($db, $id) : [])] as $asset) {
        $q = $db->prepare('SELECT * FROM media_references WHERE scan_id = ? AND asset_id = ? ORDER BY domain, label, state');
        $q->execute([$scan['id'], $asset]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = $asset . "\n" . $r['domain'] . "\n" . $r['label'];
            $out[$key] ??= ['domain' => $r['domain'], 'label' => $r['label'], 'link' => $r['link'], 'states' => [], 'uses' => 0, 'copy' => $asset === $id ? null : $asset];
            $out[$key]['states'][] = $r['state'];
            $out[$key]['uses'] += (int) $r['uses'];
        }
    }
    $rank = array_flip(array_keys(MEDIA_REF_STATES));
    foreach ($out as &$row) usort($row['states'], static fn (string $a, string $b): int => $rank[$a] <=> $rank[$b]);
    unset($row);
    return array_values($out);
}

/**
 * May this file leave its place? Only an answer; nothing here removes anything. Every doubt is a no, with the reason.
 *
 * @return array{allowed: bool, reasons: list<string>, places: list<array>}
 */
function mediaRemovalVerdict(PDO $db, string $id, ?int $now = null): array
{
    $now ??= time();
    $asset = mediaAsset($db, $id) ?? throw new InvalidArgumentException('الملف غير موجود في الفهرس.');
    $usage = mediaUsage($db, $id);
    $places = array_values(array_filter($usage, static fn (array $p): bool => $p['copy'] === null));
    // A place that only a copy kept for going back still names is told apart: it blocks as well, but there is nothing to edit there.
    $active = count(array_filter($places, static fn (array $p): bool => $p['states'] !== ['retained']));
    $copies = count($usage) - count($places);
    $reasons = [];
    $scan = mediaLatestScan($db);
    if ($scan === null) $reasons[] = mediaL('لم يُفحص شيء بعد. شغّل الفحص أولًا.', 'Nothing has been scanned yet. Run the scan first.');
    else {
        foreach ($scan['steps'] as $name => $step) if ($step['state'] !== 'ok') $reasons[] = mediaL('الفحص ناقص: تعذّرت قراءة «' . mediaStepLabel($name) . '». لا يُحكم على أي ملف قبل اكتمال الفحص.', 'The scan is incomplete: «' . mediaStepLabel($name) . '» could not be read. No file is judged before the scan completes.');
        if ((int) $scan['finished_at'] < $now - MEDIA_SCAN_FRESH) $reasons[] = mediaL('آخر فحص أقدم من يوم. أعد الفحص أولًا.', 'The last scan is over a day old. Scan again first.');
    }
    if ($active > 0) $reasons[] = mediaL('مستخدم في ' . mediaPlaces($active) . ($copies > 0 ? '، ونسخة مطابقة منه في ' . mediaPlaces($copies) : '') . '. عالج الارتباطات أولًا.', 'Used in ' . mediaPlacesEn($active) . ($copies > 0 ? ', and an identical copy in ' . mediaPlacesEn($copies) : '') . '. Change those places first.');
    if (count($places) > $active) $reasons[] = mediaL('تحتاجه نسخة محفوظة للرجوع.', 'A copy kept for going back needs it.');
    if ((int) $asset['protected'] === 1) $reasons[] = $asset['note'] !== '' ? mediaL('ملف محمي: ', 'Protected file: ') . $asset['note'] . '.' : mediaL('ملف محمي لا يُدار من هنا.', 'A protected file, not managed from here.');
    if ($asset['store'] === 'quarantine') $reasons[] = mediaL('الملف محجوز بالفعل.', 'It is already held.');
    elseif (array_filter($asset['versions'], static fn (array $v): bool => in_array($v['state'], ['present', 'damaged'], true)) === []) $reasons[] = mediaL('لا يوجد ملف على القرص لإزالته.', 'There is no file on the disk to remove.');
    return ['allowed' => $reasons === [], 'reasons' => array_values(array_unique($reasons)), 'places' => $places];
}

function mediaPlacesEn(int $n): string
{
    return $n === 1 ? 'one place' : $n . ' places';
}

/** The dashboard's language; the index also runs where the dashboard's own helpers are not loaded. */
function mediaL(string $ar, string $en): string
{
    return function_exists('m2L') ? m2L($ar, $en) : $ar;
}

function mediaPlaces(int $n): string
{
    return match (true) { $n === 1 => 'مكان واحد', $n === 2 => 'مكانين', $n <= 10 => $n . ' أماكن', default => $n . ' مكانًا' };
}

function mediaStepLabel(string $step): string
{
    [$type, $name] = explode(':', $step, 2);
    if ($type === 'store') return MEDIA_STORES[$name] ?? $name;
    return ['library' => 'مراجع المكتبة ونسخها', 'design' => 'مراجع التصميم', 'journeys' => 'مراجع الرحلات', 'sweep' => 'مراجع باقي الجداول', 'schedule' => 'مراجع النشر المجدول', 'campaigns' => 'مراجع الحملات'][$name] ?? $name;
}

/** One word for the state the owner sees. «unchecked» is a file that is there and was never proven; it is not the same as missing. */
function mediaStateOf(array $version, ?array $scan = null, string $store = ''): string
{
    if ($scan !== null && $store !== '' && isset($scan['steps']['store:' . $store]) && $scan['steps']['store:' . $store]['state'] !== 'ok') return 'unknown';
    if ($version['state'] === 'present') return $version['checked_at'] === null ? 'unchecked' : 'verified';
    return $version['state'];
}

const MEDIA_STATE_LABELS = ['verified' => 'سليم (بصمته مطابقة)', 'unchecked' => 'موجود ولم تُفحص بصمته', 'damaged' => 'تالف', 'missing' => 'مفقود', 'unknown' => 'لم يُفحص (المخزن غير متاح)',
    'remote' => 'في Drive ولم يُنزَّل', 'external' => 'على موقع آخر', 'bundled' => 'داخل التطبيق', 'quarantined' => 'محجوز للاستعادة', 'held' => 'نُقل إلى الحجر', 'broken' => 'رابط معطل', 'works' => 'رابط يعمل', 'unsure' => 'لم يُعرف حال الرابط', 'replaced' => 'نسخة سابقة'];

/**
 * The list behind every tab. [$filter]: folder, store, kind, state, tab (all|unused|duplicate|damaged|missing|links|quarantine), q, page.
 *
 * @return array{rows: list<array>, total: int, page: int, pages: int}
 */
function mediaList(PDO $db, array $filter = [], int $size = 50): array
{
    $scan = mediaLatestScan($db);
    $id = (int) ($scan['id'] ?? 0);
    $where = ['1 = 1'];
    $args = [];
    $live = "('present', 'damaged')";
    $folder = $filter['folder'] ?? '';
    if ($folder !== '') {
        if (!isset(MEDIA_FOLDERS[$folder])) throw new InvalidArgumentException('مجلد غير معروف.');
        $type = ['audio' => 'audio', 'video' => 'video', 'documents' => 'document'][$folder] ?? null;
        $where[] = $folder === 'quarantine' ? "a.store = 'quarantine'" : "a.store <> 'quarantine' AND ((CASE WHEN a.folder <> '' THEN a.folder ELSE a.place END) = ?" . ($type === null ? ')' : ' OR a.kind = ?)');
        if ($folder !== 'quarantine') array_push($args, $folder, ...($type === null ? [] : [$type]));
    }
    foreach (['store', 'kind'] as $field) if (($filter[$field] ?? '') !== '') { $where[] = "a.$field = ?"; $args[] = $filter[$field]; }
    if (($filter['q'] ?? '') !== '') {
        $like = '%' . addcslashes((string) $filter['q'], '%_\\') . '%';
        $where[] = "(a.title LIKE ? ESCAPE '\\' OR a.asset_key LIKE ? ESCAPE '\\' OR EXISTS(SELECT 1 FROM media_meta m WHERE m.asset_id = a.id AND m.title_ar || ' ' || m.title_en || ' ' || m.tags LIKE ? ESCAPE '\\') OR EXISTS(SELECT 1 FROM media_references r WHERE r.scan_id = $id AND r.asset_id = a.id AND r.label LIKE ? ESCAPE '\\'))";
        array_push($args, $like, $like, $like, $like);
    }
    $used = "EXISTS(SELECT 1 FROM media_references r WHERE r.scan_id = $id AND r.asset_id = a.id)";
    $has = static fn (string $states): string => "EXISTS(SELECT 1 FROM media_versions v WHERE v.asset_id = a.id AND v.state IN $states)";
    $where[] = match ($filter['tab'] ?? 'all') {
        'all' => '1 = 1',
        // A file is called unused only when everything that could use it was read.
        'unused' => ($scan['status'] ?? '') === 'complete' ? "a.protected = 0 AND a.store <> 'quarantine' AND NOT $used AND " . $has($live) : '0 = 1',
        'duplicate' => "a.store <> 'quarantine' AND EXISTS(SELECT 1 FROM media_versions v JOIN media_versions o ON o.sha256 = v.sha256 AND o.id <> v.id AND (o.inode = '' OR o.inode <> v.inode) JOIN media_assets oa ON oa.id = o.asset_id AND oa.store <> 'quarantine'
            WHERE v.asset_id = a.id AND v.sha256 <> '' AND v.state = 'present' AND o.state = 'present')",
        'damaged' => $has("('damaged')"),
        // An old version that is gone is history; a file is missing when nothing of it is left, or when something still needs it.
        'missing' => "a.store NOT IN ('external', 'bundled') AND " . $has("('missing')") . " AND NOT " . $has("('present', 'damaged', 'quarantined', 'remote')"),
        'links' => "a.store = 'external'",
        'broken' => "a.store = 'external' AND EXISTS(SELECT 1 FROM media_links l WHERE l.asset_id = a.id AND l.status = 'broken')",
        'quarantine' => "a.store = 'quarantine'",
        default => throw new InvalidArgumentException('تبويب غير معروف.'),
    };
    $sql = ' FROM media_assets a WHERE ' . implode(' AND ', array_map(static fn (string $w): string => "($w)", $where));
    $q = $db->prepare('SELECT COUNT(*)' . $sql);
    $q->execute($args);
    $total = (int) $q->fetchColumn();
    $pages = max(1, (int) ceil($total / $size));
    $page = min($pages, max(1, (int) ($filter['page'] ?? 1)));
    $order = ($filter['sort'] ?? '') === 'size' ? '(SELECT COALESCE(SUM(v.bytes), 0) FROM media_versions v WHERE v.asset_id = a.id AND v.state IN ' . $live . ') DESC, a.id' : 'a.store, a.title, a.id';
    $q = $db->prepare("SELECT a.*, (SELECT COUNT(DISTINCT r.domain || r.label) FROM media_references r WHERE r.scan_id = $id AND r.asset_id = a.id) AS places $sql ORDER BY $order LIMIT $size OFFSET " . ($page - 1) * $size);
    $q->execute($args);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $versions = $db->prepare("SELECT * FROM media_versions WHERE asset_id = ? ORDER BY CASE state WHEN 'missing' THEN 1 WHEN 'replaced' THEN 1 ELSE 0 END, version DESC, id DESC");
    $links = $db->query('SELECT asset_id, status FROM media_links')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($rows as &$row) {
        $versions->execute([$row['id']]);
        $all = $versions->fetchAll(PDO::FETCH_ASSOC);
        $row['current'] = $all[0] ?? null;
        $row['physical'] = count(array_filter($all, static fn (array $v): bool => in_array($v['state'], ['present', 'damaged'], true)));
        $row['shown'] = $all === [] ? 'unknown' : mediaStateOf($all[0], $scan, $row['store']);
        if ($row['store'] === 'external') $row['shown'] = $links[$row['id']] ?? $row['shown'];
        $row['folders'] = mediaFoldersOf($row);
    }
    unset($row);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** Space: what the files add up to, what they really take (one file reached by two names counts once), and what kind of copy it is. */
function mediaSpace(PDO $db): array
{
    mediaMigrate($db);
    $out = ['logical' => 0, 'physical' => 0, 'files' => 0, 'roles' => ['original' => 0, 'served' => 0, 'derivative' => 0, 'quarantine' => 0], 'stores' => []];
    $inodes = [];
    foreach ($db->query("SELECT a.store, v.role, v.bytes, v.disk, v.inode FROM media_versions v JOIN media_assets a ON a.id = v.asset_id WHERE v.state IN ('present', 'damaged', 'quarantined') AND a.store NOT IN ('external', 'bundled')") as $v) {
        $s = &$out['stores'][$v['store']];
        $s ??= ['files' => 0, 'logical' => 0, 'physical' => 0];
        $disk = $v['inode'] !== '' && isset($inodes[$v['inode']]) ? 0 : (int) $v['disk'];
        if ($v['inode'] !== '') $inodes[$v['inode']] = true;
        $s['files']++; $s['logical'] += (int) $v['bytes']; $s['physical'] += $disk;
        $out['files']++; $out['logical'] += (int) $v['bytes']; $out['physical'] += $disk;
        $out['roles'][$v['role'] === 'hidden' ? 'original' : $v['role']] += (int) $v['bytes'];
        unset($s);
    }
    $free = @disk_free_space(storage());
    return $out + ['quota' => academyMediaQuota(), 'free' => $free === false ? null : (int) $free];
}

/** Files per folder and per tab, for the tree. */
function mediaCounts(PDO $db): array
{
    $out = ['folders' => array_fill_keys(array_keys(MEDIA_FOLDERS), 0), 'tabs' => []];
    foreach ($db->query('SELECT store, folder, place, kind, COUNT(*) AS n FROM media_assets GROUP BY store, folder, place, kind')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        foreach (mediaFoldersOf($row) as $folder) if (isset($out['folders'][$folder])) $out['folders'][$folder] += (int) $row['n'];
    }
    foreach (['all', 'unused', 'duplicate', 'damaged', 'missing', 'links', 'broken', 'quarantine'] as $tab) $out['tabs'][$tab] = mediaList($db, ['tab' => $tab], 1)['total'];
    return $out;
}

/** Files the asset under another folder of the tree. The file, its address and its uses do not change. */
function mediaSetFolder(PDO $db, string $id, string $folder): void
{
    if ($folder !== '' && !in_array($folder, MEDIA_FOLDERS_MANUAL, true)) throw new InvalidArgumentException('اختر مجلدًا من القائمة.');
    $asset = mediaAsset($db, $id) ?? throw new InvalidArgumentException('الملف غير موجود في الفهرس.');
    if ($asset['store'] === 'quarantine') throw new InvalidArgumentException('الملف المحجوز يبقى في مجلد الحجر.');
    $db->prepare('UPDATE media_assets SET folder = ?, updated_at = ? WHERE id = ?')->execute([$folder, time(), $id]);
}
