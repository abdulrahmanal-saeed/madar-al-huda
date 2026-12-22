<?php
declare(strict_types=1);

/**
 * Local tafsir management: catalog, imports, validation, versions, drafts,
 * edits, publication and the first-party read API.
 *
 * The uploaded source database is never edited. Published artifacts are a
 * gzip of that source, and owner edits live in a separate overrides file so
 * the original text always stays recoverable. See docs/tafsir/ARCHITECTURE.md.
 */

require_once __DIR__ . '/storage.php';

const TAFSIR_SCHEMA = 1;
const TAFSIR_DATASET_VERSION = '1.0.0';
const TAFSIR_MAX_UPLOAD_BYTES = 256 * 1024 * 1024;
const TAFSIR_MAX_UNPACKED_BYTES = 512 * 1024 * 1024;
const TAFSIR_ALLOWED_LANGUAGES = ['ar', 'en'];
const TAFSIR_STATES = ['draft', 'review', 'published', 'archived'];
const TAFSIR_ALLOWED_TAGS = ['p', 'div', 'span', 'br', 'b', 'strong', 'i', 'em', 'u', 's',
    'sup', 'sub', 'small', 'blockquote', 'ul', 'ol', 'li', 'hr', 'h1', 'h2', 'h3', 'h4',
    'h5', 'h6', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'a'];
const TAFSIR_FORBIDDEN_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'form',
    'input', 'button', 'link', 'meta', 'base', 'svg', 'math', 'video', 'audio', 'source',
    'canvas', 'template', 'noscript', 'img'];

/** Absolute path of the private tafsir storage (outside the web root). */
function tafsirStorage(?string $root = null): string
{
    if ($root === null) {
        // CLI tests point this at a temporary folder; the web server never can.
        $override = getenv('MADAR_TAFSIR_ROOT');
        $root = PHP_SAPI === 'cli' && is_string($override) && $override !== ''
            ? $override
            : storage() . '/tafsir';
    }
    foreach ([$root, "$root/imports", "$root/builds"] as $directory) {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('تعذّر تجهيز مساحة التفاسير الخاصة.');
        }
        if (is_link($directory) || !is_writable($directory)) {
            throw new RuntimeException('مساحة التفاسير الخاصة غير صالحة.');
        }
    }
    return $root;
}

/** The public folder the app downloads from (public_html/tafsir-data). */
function tafsirPublicRoot(?string $root = null): string
{
    if ($root === null) {
        $override = getenv('MADAR_TAFSIR_PUBLIC_ROOT');
        $root = PHP_SAPI === 'cli' && is_string($override) && $override !== ''
            ? $override
            : ROOT . '/tafsir-data';
    }
    return rtrim($root, '/\\');
}

function tafsirMigrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS tafsir_books (
        id TEXT PRIMARY KEY,
        name_ar TEXT NOT NULL,
        name_en TEXT NOT NULL,
        author_ar TEXT NOT NULL DEFAULT \'\',
        author_en TEXT NOT NULL DEFAULT \'\',
        language TEXT NOT NULL,
        description_ar TEXT NOT NULL DEFAULT \'\',
        description_en TEXT NOT NULL DEFAULT \'\',
        source TEXT NOT NULL DEFAULT \'\',
        source_url TEXT NOT NULL DEFAULT \'\',
        licence TEXT NOT NULL DEFAULT \'\',
        sort_order INTEGER NOT NULL DEFAULT 0,
        enabled INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS tafsir_versions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        book_id TEXT NOT NULL,
        version TEXT NOT NULL,
        status TEXT NOT NULL,
        source_db TEXT NOT NULL,
        source_db_sha256 TEXT NOT NULL,
        source_db_bytes INTEGER NOT NULL,
        source_json TEXT,
        source_json_sha256 TEXT,
        source_json_bytes INTEGER,
        artifact_sha256 TEXT,
        artifact_bytes INTEGER,
        uncompressed_sha256 TEXT,
        uncompressed_bytes INTEGER,
        coverage_surahs INTEGER NOT NULL DEFAULT 0,
        coverage_ayahs INTEGER NOT NULL DEFAULT 0,
        text_entries INTEGER NOT NULL DEFAULT 0,
        reference_entries INTEGER NOT NULL DEFAULT 0,
        problems TEXT NOT NULL DEFAULT \'[]\',
        notes TEXT NOT NULL DEFAULT \'\',
        created_at INTEGER NOT NULL,
        created_by INTEGER,
        reviewed_at INTEGER,
        reviewed_by INTEGER,
        published_at INTEGER,
        UNIQUE(book_id, version)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS tafsir_edits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        book_id TEXT NOT NULL,
        ayah_key TEXT NOT NULL,
        original_text TEXT NOT NULL,
        text TEXT NOT NULL,
        note TEXT NOT NULL DEFAULT \'\',
        created_at INTEGER NOT NULL,
        created_by INTEGER,
        reverted_at INTEGER
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS tafsir_edits_book ON tafsir_edits(book_id, ayah_key)');
    $db->exec('CREATE TABLE IF NOT EXISTS tafsir_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        at INTEGER NOT NULL,
        user_id INTEGER,
        action TEXT NOT NULL,
        book_id TEXT,
        version TEXT,
        detail TEXT NOT NULL DEFAULT \'\'
    )');
}

function tafsirEvent(PDO $db, array $user, string $action, ?string $bookId = null,
    ?string $version = null, string $detail = ''): void
{
    $db->prepare('INSERT INTO tafsir_events (at, user_id, action, book_id, version, detail)
        VALUES (?, ?, ?, ?, ?, ?)')->execute([
        time(), (int) ($user['id'] ?? 0), $action, $bookId, $version, mb_substr($detail, 0, 500),
    ]);
}

// ------------------------------------------------------------------- catalog

function tafsirBook(PDO $db, string $id): ?array
{
    $query = $db->prepare('SELECT * FROM tafsir_books WHERE id = ?');
    $query->execute([$id]);
    $row = $query->fetch();
    return $row === false ? null : $row;
}

function tafsirBooks(PDO $db, bool $onlyEnabled = false): array
{
    $sql = 'SELECT * FROM tafsir_books' . ($onlyEnabled ? ' WHERE enabled = 1' : '')
        . ' ORDER BY sort_order, id';
    return $db->query($sql)->fetchAll();
}

function tafsirVersion(PDO $db, string $bookId, string $version): ?array
{
    $query = $db->prepare('SELECT * FROM tafsir_versions WHERE book_id = ? AND version = ?');
    $query->execute([$bookId, $version]);
    $row = $query->fetch();
    return $row === false ? null : $row;
}

/** Every version of a book, newest publication first. */
function tafsirVersions(PDO $db, ?string $bookId = null): array
{
    $sql = 'SELECT * FROM tafsir_versions' . ($bookId === null ? '' : ' WHERE book_id = ?')
        . ' ORDER BY book_id, COALESCE(published_at, 0) DESC, created_at DESC';
    $query = $db->prepare($sql);
    $query->execute($bookId === null ? [] : [$bookId]);
    return $query->fetchAll();
}

/** The version the app and the site read: the last one published. */
function tafsirCurrentVersion(PDO $db, string $bookId): ?array
{
    $query = $db->prepare("SELECT * FROM tafsir_versions WHERE book_id = ? AND status = 'published'
        ORDER BY published_at DESC, id DESC LIMIT 1");
    $query->execute([$bookId]);
    $row = $query->fetch();
    return $row === false ? null : $row;
}

function tafsirSlug(string $value): string
{
    $slug = strtolower(trim($value));
    $slug = preg_replace('/[^a-z0-9-]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    if ($slug === '' || strlen($slug) > 48 || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)) {
        throw new InvalidArgumentException('المعرّف بحروف إنجليزية صغيرة وأرقام وشرطات فقط (مثال: ar-ibn-kathir).');
    }
    return $slug;
}

function tafsirVersionLabel(string $value): string
{
    $value = trim($value);
    if (!preg_match('/^\d+\.\d+\.\d+(?:-[a-z0-9.]+)?$/', $value)) {
        throw new InvalidArgumentException('رقم الإصدار بالشكل 1.0.0.');
    }
    return $value;
}

function tafsirBookSave(PDO $db, array $user, array $input): string
{
    $id = tafsirSlug((string) ($input['book_id'] ?? ''));
    $existing = tafsirBook($db, $id);
    $language = (string) ($input['language'] ?? 'ar');
    if (!in_array($language, TAFSIR_ALLOWED_LANGUAGES, true)) {
        throw new InvalidArgumentException('اللغة يجب أن تكون ar أو en.');
    }
    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) {
        throw new InvalidArgumentException('اكتب اسم التفسير (حتى 120 حرفًا).');
    }
    $nameEn = trim((string) ($input['name_en'] ?? ''));
    if ($nameEn === '') {
        $nameEn = $name;
    }
    $url = trim((string) ($input['source_url'] ?? ''));
    if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://'))) {
        throw new InvalidArgumentException('رابط المصدر يجب أن يبدأ بـ https://.');
    }
    $now = time();
    $values = [
        $name, $nameEn,
        trim((string) ($input['author'] ?? '')),
        trim((string) ($input['author_en'] ?? '')),
        $language,
        trim((string) ($input['description'] ?? '')),
        trim((string) ($input['description_en'] ?? '')),
        trim((string) ($input['source'] ?? '')),
        $url,
        trim((string) ($input['licence'] ?? '')),
        max(0, (int) ($input['sort_order'] ?? 0)),
        (string) ($input['enabled'] ?? '1') === '1' ? 1 : 0,
        $now,
    ];
    if ($existing === null) {
        $db->prepare('INSERT INTO tafsir_books (id, name_ar, name_en, author_ar, author_en,
            language, description_ar, description_en, source, source_url, licence,
            sort_order, enabled, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(array_merge([$id], $values, [$now]));
        tafsirEvent($db, $user, 'tafsir_book_create', $id, null, $name);
        return $id;
    }
    $db->prepare('UPDATE tafsir_books SET name_ar = ?, name_en = ?, author_ar = ?,
        author_en = ?, language = ?, description_ar = ?, description_en = ?, source = ?,
        source_url = ?, licence = ?, sort_order = ?, enabled = ?, updated_at = ?
        WHERE id = ?')
        ->execute(array_merge($values, [$id]));
    tafsirEvent($db, $user, 'tafsir_book_save', $id, null, $name);
    tafsirRefreshManifestIfPublished($db);
    return $id;
}

/**
 * Keeps the published manifest in step with a metadata change (a disabled or
 * renamed book), without making metadata saving depend on the web root: if no
 * manifest has ever been written there is nothing to update.
 */
function tafsirRefreshManifestIfPublished(PDO $db): void
{
    // A preview runs this save and rolls it back: the served manifest must not move with it.
    if (function_exists('m1PublishIsTrial') && m1PublishIsTrial()) return;
    try {
        if (!is_file(tafsirPublicRoot() . '/manifest.json')) {
            return;
        }
        tafsirWithLock(fn (): array => tafsirWriteManifest($db));
    } catch (Throwable $failure) {
        error_log('Madar tafsir manifest refresh: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
    }
}

function tafsirBookDelete(PDO $db, array $user, string $id, ?string $root = null): void
{
    if (tafsirBook($db, $id) === null) {
        throw new InvalidArgumentException('لا يوجد تفسير بهذا المعرّف.');
    }
    if (tafsirCurrentVersion($db, $id) !== null) {
        throw new InvalidArgumentException('أوقف نشر هذا التفسير أولًا قبل حذفه.');
    }
    $db->prepare('DELETE FROM tafsir_versions WHERE book_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM tafsir_edits WHERE book_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM tafsir_books WHERE id = ?')->execute([$id]);
    tafsirEvent($db, $user, 'tafsir_book_delete', $id);
    tafsirRemoveTree(tafsirStorage($root) . '/imports/' . $id);
}

function tafsirRemoveTree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $target = $path . '/' . $entry;
        is_dir($target) && !is_link($target) ? tafsirRemoveTree($target) : @unlink($target);
    }
    @rmdir($path);
}

/** Surah names and verse counts, from the app's own metadata. */
function tafsirSurahs(): array
{
    static $surahs = null;
    $surahs ??= require __DIR__ . '/quran-surahs.php';
    return $surahs;
}

function tafsirAllKeys(): array
{
    $keys = [];
    foreach (tafsirSurahs() as $index => [$name, $count]) {
        for ($ayah = 1; $ayah <= $count; $ayah++) {
            $keys[] = ($index + 1) . ':' . $ayah;
        }
    }
    return $keys;
}

function tafsirValidAyah(string $key): bool
{
    if (!preg_match('/^(\d{1,3}):(\d{1,3})$/', $key, $match)) {
        return false;
    }
    $surah = (int) $match[1];
    $ayah = (int) $match[2];
    $surahs = tafsirSurahs();
    return $surah >= 1 && $surah <= count($surahs) && $ayah >= 1 && $ayah <= $surahs[$surah - 1][1];
}

// ------------------------------------------------------------------ inspect

/**
 * Opens a tafsir SQLite file read-only and reports coverage and problems.
 * Returns [coverage, problems, rows] where problems are [code, message, sample].
 */
function tafsirInspect(string $path, bool $deep = true): array
{
    if (!is_file($path) || is_link($path)) {
        throw new InvalidArgumentException('ملف التفسير غير موجود.');
    }
    $size = filesize($path);
    if ($size === false || $size <= 0) {
        throw new InvalidArgumentException('ملف التفسير فارغ.');
    }
    if ($size > TAFSIR_MAX_UNPACKED_BYTES) {
        throw new InvalidArgumentException('ملف التفسير أكبر من الحد المسموح.');
    }
    $connection = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $problems = [];
    $coverage = ['surahs' => 0, 'ayahs' => 0, 'text_entries' => 0, 'reference_entries' => 0];
    try {
        $integrity = (string) $connection->query('PRAGMA integrity_check')->fetchColumn();
        if ($integrity !== 'ok') {
            $problems[] = ['integrity', 'فحص سلامة SQLite لم ينجح: ' . $integrity, []];
            return [$coverage, $problems, []];
        }
        $table = $connection->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'tafsir'")->fetchColumn();
        if ($table === false) {
            $problems[] = ['schema', 'لا يوجد جدول tafsir في الملف.', []];
            return [$coverage, $problems, []];
        }
        $columns = array_column($connection->query('PRAGMA table_info(tafsir)')->fetchAll(), 'name');
        $expected = ['ayah_key', 'group_ayah_key', 'from_ayah', 'to_ayah', 'ayah_keys', 'text'];
        if ($columns !== $expected) {
            $problems[] = ['schema', 'أعمدة الجدول لا تطابق الصيغة: ' . implode(', ', $columns), []];
            return [$coverage, $problems, []];
        }

        $rows = (int) $connection->query('SELECT COUNT(*) FROM tafsir')->fetchColumn();
        $distinct = (int) $connection->query('SELECT COUNT(DISTINCT ayah_key) FROM tafsir')->fetchColumn();
        $coverage['ayahs'] = $distinct;
        if ($rows !== $distinct) {
            $problems[] = ['duplicate_keys', 'عدد الصفوف ' . $rows . ' والمفاتيح المختلفة ' . $distinct
                . '؛ توجد آيات مكررة.', []];
        }
        $coverage['surahs'] = (int) $connection->query(
            "SELECT COUNT(DISTINCT CAST(substr(ayah_key, 1, instr(ayah_key, ':') - 1) AS INTEGER)) FROM tafsir"
        )->fetchColumn();
        $coverage['text_entries'] = (int) $connection->query(
            "SELECT COUNT(*) FROM tafsir WHERE trim(COALESCE(text, '')) <> ''"
        )->fetchColumn();
        $coverage['reference_entries'] = $distinct - $coverage['text_entries'];

        if ($distinct !== 6236) {
            $problems[] = ['ayah_count', 'عدد الآيات ' . $distinct . ' بدل 6236.', []];
        }
        if ($coverage['surahs'] !== 114) {
            $problems[] = ['surah_count', 'عدد السور ' . $coverage['surahs'] . ' بدل 114.', []];
        }

        // Missing keys: compare with the app's Kufi numbering.
        $present = [];
        foreach ($connection->query('SELECT ayah_key FROM tafsir') as $row) {
            $present[(string) $row['ayah_key']] = true;
        }
        $missing = [];
        foreach (tafsirAllKeys() as $key) {
            if (!isset($present[$key])) {
                $missing[] = $key;
            }
        }
        if ($missing !== []) {
            $problems[] = ['missing_ayahs', 'آيات مفقودة: ' . count($missing),
                array_slice($missing, 0, 40)];
        }
        $unknown = [];
        foreach ($present as $key => $_) {
            if (!tafsirValidAyah($key)) {
                $unknown[] = $key;
            }
        }
        if ($unknown !== []) {
            $problems[] = ['unknown_ayahs', 'مفاتيح غير معروفة: ' . count($unknown),
                array_slice($unknown, 0, 40)];
        }

        // Every empty text must point at a row that holds text.
        $orphans = (int) $connection->query(
            "SELECT COUNT(*) FROM tafsir t WHERE trim(COALESCE(t.text, '')) = '' AND NOT EXISTS (
                SELECT 1 FROM tafsir h WHERE h.ayah_key = t.group_ayah_key
                    AND trim(COALESCE(h.text, '')) <> '')"
        )->fetchColumn();
        if ($orphans > 0) {
            $problems[] = ['unresolved_references',
                'آيات بلا نص ولا إحالة صالحة: ' . $orphans, []];
        }
        $selfPointing = (int) $connection->query(
            "SELECT COUNT(*) FROM tafsir WHERE trim(COALESCE(text, '')) <> ''
                AND group_ayah_key <> ayah_key"
        )->fetchColumn();
        if ($selfPointing > 0) {
            $problems[] = ['group_heads', 'مقاطع لا تشير إلى نفسها: ' . $selfPointing, []];
        }

        if ($deep) {
            // Forbidden markup and attributes: reported, never "fixed".
            $unsafe = [];
            $unsafeCount = 0;
            $statement = $connection->query(
                "SELECT ayah_key, text FROM tafsir WHERE trim(COALESCE(text, '')) <> ''"
            );
            $forbidden = implode('|', array_map('preg_quote', TAFSIR_FORBIDDEN_TAGS));
            while ($row = $statement->fetch()) {
                $text = (string) $row['text'];
                if (preg_match('/<\s*\/?\s*(' . $forbidden . ')\b/i', $text)
                    || preg_match('/\son[a-z]+\s*=/i', $text)
                    || preg_match('/javascript\s*:/i', $text)) {
                    $unsafeCount++;
                    if (count($unsafe) < 20) {
                        $unsafe[] = (string) $row['ayah_key'];
                    }
                }
            }
            unset($statement);
            if ($unsafeCount > 0) {
                $problems[] = ['unsafe_html', 'نصوص فيها وسوم أو سمات غير آمنة: ' . $unsafeCount,
                    $unsafe];
            }
        }
    } finally {
        $connection = null;
    }
    return [$coverage, $problems, $rows];
}

// ------------------------------------------------------------------- import

function tafsirStagedName(string $name): string
{
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    if ($name === '' || str_starts_with($name, '.') || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', $name)) {
        throw new InvalidArgumentException('اسم الملف غير مقبول.');
    }
    return $name;
}

/**
 * Stores one uploaded pair for a book as a draft version after validating it.
 * Re-importing identical bytes returns the existing version and writes nothing.
 */
function tafsirImport(PDO $db, array $user, string $bookId, string $version,
    string $dbTemporary, ?string $jsonTemporary = null, string $notes = '',
    ?string $root = null): array
{
    $book = tafsirBook($db, $bookId);
    if ($book === null) {
        throw new InvalidArgumentException('أضف التفسير أولًا ثم ارفع ملفاته.');
    }
    $version = tafsirVersionLabel($version);
    if (!is_file($dbTemporary) || is_link($dbTemporary)) {
        throw new InvalidArgumentException('ملف SQLite غير موجود.');
    }
    $dbBytes = filesize($dbTemporary);
    if ($dbBytes === false || $dbBytes <= 0 || $dbBytes > TAFSIR_MAX_UPLOAD_BYTES) {
        throw new InvalidArgumentException('حجم ملف SQLite غير مقبول.');
    }
    $dbHash = hash_file('sha256', $dbTemporary);
    if ($dbHash === false) {
        throw new InvalidArgumentException('تعذّرت قراءة ملف SQLite.');
    }

    $existing = tafsirVersion($db, $bookId, $version);
    if ($existing !== null) {
        if ($existing['source_db_sha256'] === $dbHash) {
            return $existing + ['unchanged' => true];
        }
        throw new InvalidArgumentException(
            'يوجد إصدار ' . $version . ' بهذا الرقم بمحتوى مختلف. استخدم رقم إصدار جديدًا.'
        );
    }

    [$coverage, $problems] = tafsirInspect($dbTemporary);
    $fatal = array_values(array_filter($problems, fn (array $problem): bool =>
        in_array($problem[0], ['integrity', 'schema', 'ayah_count', 'surah_count', 'duplicate_keys',
            'missing_ayahs', 'unresolved_references'], true)));
    if ($fatal !== []) {
        throw new InvalidArgumentException('الملف لم يجتز الفحص: ' . $fatal[0][1]);
    }

    $root = tafsirStorage($root);
    $folder = "$root/imports/$bookId/$version";
    if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
        throw new RuntimeException('تعذّر تجهيز مجلد الاستيراد.');
    }
    $dbPath = "$folder/source.db";
    if (!@rename($dbTemporary, $dbPath)) {
        if (!@copy($dbTemporary, $dbPath)) {
            throw new RuntimeException('تعذّر حفظ ملف SQLite في المساحة الخاصة.');
        }
        @unlink($dbTemporary);
    }
    $jsonPath = null;
    $jsonHash = null;
    $jsonBytes = null;
    if ($jsonTemporary !== null) {
        if (!is_file($jsonTemporary) || is_link($jsonTemporary)) {
            throw new InvalidArgumentException('ملف JSON غير موجود.');
        }
        $jsonBytes = filesize($jsonTemporary) ?: 0;
        $jsonHash = hash_file('sha256', $jsonTemporary) ?: '';
        $jsonPath = "$folder/source.json";
        if (!@rename($jsonTemporary, $jsonPath)) {
            if (!@copy($jsonTemporary, $jsonPath)) {
                throw new RuntimeException('تعذّر حفظ ملف JSON في المساحة الخاصة.');
            }
            @unlink($jsonTemporary);
        }
    }

    $db->prepare('INSERT INTO tafsir_versions (book_id, version, status, source_db,
        source_db_sha256, source_db_bytes, source_json, source_json_sha256, source_json_bytes,
        coverage_surahs, coverage_ayahs, text_entries, reference_entries, problems, notes,
        created_at, created_by) VALUES (?, ?, \'draft\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$bookId, $version, $dbPath, $dbHash, $dbBytes, $jsonPath, $jsonHash, $jsonBytes,
            $coverage['surahs'], $coverage['ayahs'], $coverage['text_entries'],
            $coverage['reference_entries'], encode($problems), $notes, time(), (int) ($user['id'] ?? 0)]);
    tafsirEvent($db, $user, 'tafsir_import', $bookId, $version,
        $coverage['ayahs'] . ' آية، ' . count($problems) . ' ملاحظة');
    return tafsirVersion($db, $bookId, $version) ?? throw new RuntimeException('تعذّر إنشاء الإصدار.');
}

/** A readable label for an upload problem. */
function tafsirProblemLabel(string $code): string
{
    return [
        'integrity' => 'سلامة SQLite',
        'schema' => 'بنية الجدول',
        'ayah_count' => 'عدد الآيات',
        'surah_count' => 'عدد السور',
        'duplicate_keys' => 'آيات مكررة',
        'missing_ayahs' => 'آيات مفقودة',
        'unknown_ayahs' => 'آيات خارج الترقيم',
        'unresolved_references' => 'إحالات غير محلولة',
        'group_heads' => 'رأس المقطع',
        'unsafe_html' => 'HTML غير آمن',
    ][$code] ?? $code;
}

function tafsirSetState(PDO $db, array $user, string $bookId, string $version, string $state): void
{
    if (!in_array($state, TAFSIR_STATES, true)) {
        throw new InvalidArgumentException('حالة غير معروفة.');
    }
    $row = tafsirVersion($db, $bookId, $version);
    if ($row === null) {
        throw new InvalidArgumentException('الإصدار غير موجود.');
    }
    if ($state === 'review') {
        $db->prepare("UPDATE tafsir_versions SET status = 'review', reviewed_at = ?, reviewed_by = ?
            WHERE book_id = ? AND version = ? AND status = 'draft'")
            ->execute([time(), (int) ($user['id'] ?? 0), $bookId, $version]);
    } elseif ($state === 'draft') {
        $db->prepare("UPDATE tafsir_versions SET status = 'draft', reviewed_at = NULL, reviewed_by = NULL
            WHERE book_id = ? AND version = ? AND status IN ('review', 'archived')")
            ->execute([$bookId, $version]);
    } else {
        throw new InvalidArgumentException('تُنشر النسخة من زر النشر.');
    }
    tafsirEvent($db, $user, 'tafsir_' . $state, $bookId, $version);
}

// ------------------------------------------------------------------- publish

function tafsirEdits(PDO $db, string $bookId): array
{
    $query = $db->prepare('SELECT ayah_key, original_text, text, note, created_at
        FROM tafsir_edits WHERE book_id = ? AND reverted_at IS NULL ORDER BY ayah_key');
    $query->execute([$bookId]);
    return $query->fetchAll();
}

function tafsirEditSave(PDO $db, array $user, string $bookId, string $ayahKey,
    string $text, string $note = ''): array
{
    if (!tafsirValidAyah($ayahKey)) {
        throw new InvalidArgumentException('رقم الآية غير صحيح.');
    }
    $text = trim($text);
    if ($text === '' || mb_strlen($text) > 200000) {
        throw new InvalidArgumentException('نص التفسير مطلوب.');
    }
    if (preg_match('/<\s*\/?\s*(script|style|iframe|object|embed|form|img|svg)\b/i', $text)
        || preg_match('/\son[a-z]+\s*=/i', $text)) {
        throw new InvalidArgumentException('النص يحتوي وسومًا أو سمات غير مسموحة.');
    }
    $current = tafsirCurrentVersion($db, $bookId);
    if ($current === null) {
        throw new InvalidArgumentException('انشر التفسير أولًا ثم عدّل آية.');
    }
    $original = tafsirSourceText($current, $ayahKey);
    if ($original === null) {
        throw new InvalidArgumentException('لا يوجد نص منشور لهذه الآية.');
    }
    $db->prepare('UPDATE tafsir_edits SET reverted_at = ? WHERE book_id = ? AND ayah_key = ?
        AND reverted_at IS NULL')->execute([time(), $bookId, $ayahKey]);
    $db->prepare('INSERT INTO tafsir_edits (book_id, ayah_key, original_text, text, note,
        created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$bookId, $ayahKey, $original, $text, mb_substr($note, 0, 300), time(),
            (int) ($user['id'] ?? 0)]);
    tafsirEvent($db, $user, 'tafsir_edit', $bookId, $current['version'], $ayahKey);
    return ['ayah_key' => $ayahKey, 'original_text' => $original, 'text' => $text];
}

function tafsirEditRevert(PDO $db, array $user, string $bookId, string $ayahKey): void
{
    if (!tafsirValidAyah($ayahKey)) {
        throw new InvalidArgumentException('رقم الآية غير صحيح.');
    }
    $db->prepare('UPDATE tafsir_edits SET reverted_at = ? WHERE book_id = ? AND ayah_key = ?
        AND reverted_at IS NULL')->execute([time(), $bookId, $ayahKey]);
    tafsirEvent($db, $user, 'tafsir_edit_revert', $bookId, null, $ayahKey);
}

function tafsirSourceText(array $version, string $ayahKey): ?string
{
    $connection = tafsirOpen($version['source_db']);
    try {
        $query = $connection->prepare('SELECT text, group_ayah_key FROM tafsir WHERE ayah_key = ?');
        $query->execute([$ayahKey]);
        $row = $query->fetch();
        if ($row === false) {
            return null;
        }
        if (trim((string) $row['text']) !== '') {
            return (string) $row['text'];
        }
        $head = $connection->prepare('SELECT text FROM tafsir WHERE ayah_key = ?');
        $head->execute([(string) $row['group_ayah_key']]);
        $text = $head->fetchColumn();
        return is_string($text) && trim($text) !== '' ? $text : null;
    } finally {
        $connection = null;
    }
}

function tafsirOpen(string $path): PDO
{
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException('ملف التفسير غير متاح.');
    }
    $connection = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $connection->exec('PRAGMA busy_timeout = 5000');
    $connection->exec('PRAGMA query_only = 1');
    return $connection;
}

/**
 * Names for the immutable public files. The content hash is part of the name,
 * so republishing the same version can never change what an existing URL
 * serves: a changed dataset or edit set gets a new file name and a new URL.
 */
function tafsirArtifactName(string $sha256): string
{
    return 'tafsir-' . substr($sha256, 0, 12) . '.db.gz';
}

function tafsirEditsName(string $sha256): string
{
    return 'edits-' . substr($sha256, 0, 12) . '.json';
}

/**
 * Builds the downloadable artifact for a version: gzip of the untouched
 * source database, its metadata, a private indexed copy for the web reader
 * and the owner's overrides. Writes staging files and returns their paths.
 */
function tafsirBuildArtifacts(PDO $db, array $version, array $book, string $staging,
    string $datasetVersion = TAFSIR_DATASET_VERSION): array
{
    $source = $version['source_db'];
    if (!is_file($source)) {
        throw new RuntimeException('ملف المصدر الخاص بهذا الإصدار مفقود.');
    }
    if (!is_dir($staging) && !@mkdir($staging, 0700, true) && !is_dir($staging)) {
        throw new RuntimeException('تعذّر تجهيز مجلد البناء.');
    }
    $artifact = "$staging/tafsir.db.gz";
    $handle = gzopen($artifact, 'wb9');
    if ($handle === false) {
        throw new RuntimeException('تعذّر ضغط قاعدة التفسير.');
    }
    $digest = hash_init('sha256');
    $bytes = 0;
    $reader = fopen($source, 'rb');
    if ($reader === false) {
        throw new RuntimeException('تعذّرت قراءة قاعدة التفسير.');
    }
    while (!feof($reader)) {
        $chunk = fread($reader, 1024 * 1024);
        if ($chunk === false) {
            break;
        }
        $bytes += strlen($chunk);
        hash_update($digest, $chunk);
        gzwrite($handle, $chunk);
    }
    fclose($reader);
    gzclose($handle);
    $uncompressedSha = hash_final($digest);
    if ($uncompressedSha !== $version['source_db_sha256']) {
        throw new RuntimeException('تغيّر ملف المصدر أثناء البناء؛ أُعيد الاستيراد مطلوب.');
    }
    $artifactSha = (string) hash_file('sha256', $artifact);
    $artifactName = tafsirArtifactName($artifactSha);

    // A private copy with an index: the site reads by ayah key.
    $readerPath = "$staging/read.db";
    if (!copy($source, $readerPath)) {
        throw new RuntimeException('تعذّر تجهيز نسخة القراءة.');
    }
    $read = new PDO('sqlite:' . $readerPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $read->exec('CREATE INDEX IF NOT EXISTS tafsir_ayah_key ON tafsir(ayah_key)');
    $read = null;

    $edits = tafsirEdits($db, (string) $book['id']);
    $overrides = null;
    $overridesName = null;
    $overridesSha = null;
    $overridesPayload = null;
    if ($edits !== []) {
        $payload = ['schema_version' => 1, 'book_id' => $book['id'],
            'base_sha256' => $version['source_db_sha256'], 'edits' => array_map(
                fn (array $edit): array => [
                    'ayah_key' => $edit['ayah_key'],
                    'text' => $edit['text'],
                    'note' => $edit['note'],
                    'base_text_sha256' => hash('sha256', $edit['original_text']),
                    'updated_at' => gmdate('c', (int) $edit['created_at']),
                ],
                $edits)];
        $overrides = "$staging/edits.json";
        file_put_contents($overrides, encode($payload) . "\n");
        $overridesSha = (string) hash_file('sha256', $overrides);
        $overridesName = tafsirEditsName($overridesSha);
    }

    $metadata = [
        'schema_version' => TAFSIR_SCHEMA,
        'dataset_version' => $datasetVersion,
        'id' => $book['id'],
        'name_ar' => $book['name_ar'],
        'name_en' => $book['name_en'],
        'author_ar' => $book['author_ar'],
        'author_en' => $book['author_en'],
        'language' => $book['language'],
        'direction' => $book['language'] === 'ar' ? 'rtl' : 'ltr',
        'description_ar' => $book['description_ar'],
        'description_en' => $book['description_en'],
        'source' => $book['source'],
        'source_url' => $book['source_url'],
        'licence' => $book['licence'],
        'verse_numbering' => 'kufi-6236',
        'surah_count' => 114,
        'ayah_count' => 6236,
        'coverage' => [
            'surahs' => (int) $version['coverage_surahs'],
            'ayahs' => (int) $version['coverage_ayahs'],
            'text_entries' => (int) $version['text_entries'],
            'reference_entries' => (int) $version['reference_entries'],
        ],
        'artifact' => [
            'path' => $book['id'] . '/' . $version['version'] . '/' . $artifactName,
            'compression' => 'gzip',
            'bytes' => filesize($artifact),
            'sha256' => $artifactSha,
            'uncompressed_bytes' => $bytes,
            'uncompressed_sha256' => $uncompressedSha,
        ],
        'overrides' => $overrides === null ? null : [
            'path' => $book['id'] . '/' . $version['version'] . '/' . $overridesName,
            'sha256' => $overridesSha,
            'count' => count($edits),
        ],
    ];
    file_put_contents("$staging/metadata.json", json_encode($metadata,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    return ['artifact' => $artifact, 'artifact_name' => $artifactName,
        'metadata' => "$staging/metadata.json", 'overrides' => $overrides,
        'overrides_name' => $overridesName, 'reader' => $readerPath,
        'info' => $metadata];
}

/**
 * A cross-process lock around publishing. Two publishes, or a publish and a
 * rebuild, must never rewrite the manifest or the artifact folder together.
 */
function tafsirLock(?string $root = null): array
{
    $directory = tafsirStorage($root) . '/locks';
    tafsirMakeDirectory($directory);
    $path = $directory . '/publish.lock';
    $handle = fopen($path, 'c');
    if ($handle === false) {
        throw new RuntimeException('تعذّر فتح قفل النشر.');
    }
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        throw new InvalidArgumentException('عملية نشر أخرى قيد التنفيذ. أعد المحاولة بعد قليل.');
    }
    return [$handle, $path];
}

function tafsirUnlock(array $lock): void
{
    if (is_resource($lock[0])) {
        flock($lock[0], LOCK_UN);
        fclose($lock[0]);
    }
}

/**
 * Installs an immutable file. If the same name already exists its bytes must
 * be identical; a different file under the same name is a hard error.
 */
function tafsirInstallImmutable(string $name, string $source, string $targetDirectory): void
{
    $target = rtrim($targetDirectory, '/') . '/' . $name;
    if (is_file($target)) {
        if (filesize($target) !== filesize($source) || hash_file('sha256', $target) !== hash_file('sha256', $source)) {
            throw new RuntimeException('ملف منشور بنفس الاسم بمحتوى مختلف: ' . $name);
        }
        return;
    }
    tafsirInstall($name, $source, $targetDirectory);
}

/** The bytes of a file, or null when it does not exist. */
function tafsirFileSnapshot(string $path): ?string
{
    return is_file($path) ? (string) file_get_contents($path) : null;
}

/** Restores a file atomically, or removes it when the snapshot is null. */
function tafsirRestoreFile(string $path, ?string $contents): void
{
    if ($contents === null) {
        if (is_file($path)) {
            @chmod($path, 0666);
            @unlink($path);
        }
        return;
    }
    if (is_dir($path)) {
        tafsirRemoveTree($path);
    } elseif (is_file($path)) {
        @chmod($path, 0666);
    }
    $staging = $path . '.restore-' . bin2hex(random_bytes(4));
    file_put_contents($staging, $contents);
    @chmod($staging, 0644);
    if (!@rename($staging, $path)) {
        @unlink($staging);
    }
}

/** Every version row of a book, for a publish rollback. */
function tafsirVersionSnapshot(PDO $db, string $bookId): array
{
    $query = $db->prepare('SELECT version, status, published_at, artifact_sha256,
        artifact_bytes, uncompressed_sha256, uncompressed_bytes
        FROM tafsir_versions WHERE book_id = ?');
    $query->execute([$bookId]);
    return $query->fetchAll();
}

function tafsirRestoreVersions(PDO $db, string $bookId, array $rows): void
{
    $update = $db->prepare('UPDATE tafsir_versions SET status = ?, published_at = ?,
        artifact_sha256 = ?, artifact_bytes = ?, uncompressed_sha256 = ?, uncompressed_bytes = ?
        WHERE book_id = ? AND version = ?');
    foreach ($rows as $saved) {
        $update->execute([$saved['status'], $saved['published_at'],
            $saved['artifact_sha256'], $saved['artifact_bytes'],
            $saved['uncompressed_sha256'], $saved['uncompressed_bytes'],
            $bookId, $saved['version']]);
    }
}

/** Publishes a validated version: builds, copies into the web root, rewrites the manifest. */
function tafsirPublish(PDO $db, array $user, string $bookId, string $version,
    ?string $root = null, ?string $publicRoot = null, ?callable $manifestWriter = null): array
{
    $book = tafsirBook($db, $bookId);
    $row = tafsirVersion($db, $bookId, $version);
    if ($book === null || $row === null) {
        throw new InvalidArgumentException('التفسير أو الإصدار غير موجود.');
    }
    if ((int) $book['enabled'] !== 1) {
        throw new InvalidArgumentException('فعّل التفسير قبل نشره.');
    }
    if (!in_array($row['status'], ['review', 'published', 'archived'], true)) {
        throw new InvalidArgumentException('اعتمد الإصدار للمراجعة قبل النشر.');
    }
    $fatal = array_values(array_filter(json_decode((string) $row['problems'], true) ?: [],
        fn (array $problem): bool => in_array($problem[0] ?? '', ['integrity', 'schema', 'ayah_count',
            'surah_count', 'duplicate_keys', 'missing_ayahs', 'unresolved_references'], true)));
    if ($fatal !== []) {
        throw new InvalidArgumentException('لا يمكن نشر إصدار فيه مشكلات حاجزة: ' . $fatal[0][1]);
    }

    $lock = tafsirLock($root);
    $storage = tafsirStorage($root);
    $staging = "$storage/builds/.$bookId-$version-" . bin2hex(random_bytes(4));
    $public = tafsirPublicRoot($publicRoot) . '/' . $bookId . '/' . $version;
    $installed = "$storage/builds/$bookId/$version";
    $manifestPath = tafsirPublicRoot($publicRoot) . '/manifest.json';
    // Everything a failure must put back: every version row of this book, the
    // served manifest, and both copies of this version's metadata.
    $rowsBefore = tafsirVersionSnapshot($db, $bookId);
    $manifestBefore = tafsirFileSnapshot($manifestPath);
    $publicMetadataBefore = tafsirFileSnapshot("$public/metadata.json");
    $privateMetadataBefore = tafsirFileSnapshot("$installed/metadata.json");
    $privateEditsBefore = tafsirFileSnapshot("$installed/edits.json");
    try {
        $built = tafsirBuildArtifacts($db, $row, $book, $staging);
        tafsirMakeDirectory($public, 0755);
        // Intermediate folders created with the same umask need the public
        // mode too, or the web server cannot traverse to the artifact.
        @chmod($public, 0755);
        @chmod(dirname($public), 0755);
        @chmod(tafsirPublicRoot($publicRoot), 0755);
        tafsirInstallImmutable($built['artifact_name'], $built['artifact'], $public);
        tafsirInstall('metadata.json', $built['metadata'], $public);
        if ($built['overrides'] !== null) {
            tafsirInstallImmutable($built['overrides_name'], $built['overrides'], $public);
        }
        tafsirMakeDirectory($installed);
        if (!is_file("$installed/read.db")) {
            tafsirInstall('read.db', $built['reader'], $installed);
        }
        tafsirInstall('metadata.json', $built['metadata'], $installed);
        // The exact overrides the reader and the website serve are snapshotted
        // privately at publish time. Draft edits live only in tafsir_edits and
        // are not visible until a publish writes this snapshot.
        if ($built['overrides'] !== null) {
            tafsirInstall('edits.json', $built['overrides'], $installed);
        } else {
            @unlink("$installed/edits.json");
        }

        // Only one version of a book is public at a time; the older one stays on
        // disk and can be published again (a rollback).
        $db->prepare("UPDATE tafsir_versions SET status = 'archived'
            WHERE book_id = ? AND status = 'published' AND version <> ?")
            ->execute([$bookId, $version]);
        // A rollback republishes an older version: make its stamp strictly newer
        // than every published stamp so the current version is unambiguous even
        // when two publishes happen within the same second.
        $latest = (int) $db->query('SELECT COALESCE(MAX(published_at), 0) FROM tafsir_versions')
            ->fetchColumn();
        $publishedAt = max(time(), $latest + 1);
        $db->prepare("UPDATE tafsir_versions SET status = 'published', published_at = ?,
            artifact_sha256 = ?, artifact_bytes = ?, uncompressed_sha256 = ?, uncompressed_bytes = ?
            WHERE book_id = ? AND version = ?")
            ->execute([$publishedAt, $built['info']['artifact']['sha256'],
                (int) $built['info']['artifact']['bytes'], $built['info']['artifact']['uncompressed_sha256'],
                (int) $built['info']['artifact']['uncompressed_bytes'], $bookId, $version]);
        try {
            // Tests inject a failing writer to exercise the rollback below;
            // production always writes the real manifest.
            if ($manifestWriter !== null) {
                $manifestWriter();
            } else {
                tafsirWriteManifest($db, $publicRoot, $root);
            }
        } catch (Throwable $failure) {
            // Restore every affected row (the previous published version was
            // archived above), the manifest, and the metadata snapshots.
            tafsirRestoreVersions($db, $bookId, $rowsBefore);
            tafsirRestoreFile($manifestPath, $manifestBefore);
            tafsirRestoreFile("$public/metadata.json", $publicMetadataBefore);
            tafsirRestoreFile("$installed/metadata.json", $privateMetadataBefore);
            // The private edits snapshot is what the website reads; a failed
            // publish must not leave the new (unpublished) edits there.
            tafsirRestoreFile("$installed/edits.json", $privateEditsBefore);
            throw $failure;
        }
        tafsirEvent($db, $user, 'tafsir_publish', $bookId, $version,
            $built['info']['artifact']['sha256']);
    } finally {
        tafsirRemoveTree($staging);
        tafsirUnlock($lock);
    }
    return tafsirVersion($db, $bookId, $version) ?? [];
}

function tafsirMakeDirectory(string $path, int $mode = 0700): void
{
    if (is_link($path) || (file_exists($path) && !is_dir($path))) {
        throw new RuntimeException('مسار النشر غير صالح: ' . $path);
    }
    if (!is_dir($path)) {
        // The server umask can be 077, which would hide a public folder from
        // the web server, so set the intended mode explicitly.
        if (!@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException('تعذّر إنشاء مجلد النشر.');
        }
        @chmod($path, $mode);
    }
}

/** Writes through a sibling temporary name, then renames (atomic on one volume). */
function tafsirInstall(string $name, string $source, string $targetDirectory): void
{
    $target = rtrim($targetDirectory, '/') . '/' . $name;
    $staging = $target . '.tmp-' . bin2hex(random_bytes(4));
    if (!@copy($source, $staging)) {
        throw new RuntimeException('تعذّر نسخ ملف البناء إلى مسار النشر.');
    }
    @chmod($staging, 0644);
    if (!@rename($staging, $target)) {
        @unlink($staging);
        throw new RuntimeException('تعذّر تثبيت ملف النشر.');
    }
}

/** Runs [work] under the publish lock. */
function tafsirWithLock(callable $work, ?string $root = null): mixed
{
    $lock = tafsirLock($root);
    try {
        return $work();
    } finally {
        tafsirUnlock($lock);
    }
}

function tafsirUnpublish(PDO $db, array $user, string $bookId, ?string $publicRoot = null,
    ?string $root = null): void
{
    tafsirWithLock(function () use ($db, $user, $bookId, $publicRoot, $root): void {
        $current = tafsirCurrentVersion($db, $bookId);
        if ($current === null) {
            throw new InvalidArgumentException('هذا التفسير غير منشور.');
        }
        $db->prepare("UPDATE tafsir_versions SET status = 'archived' WHERE book_id = ? AND version = ?")
            ->execute([$bookId, $current['version']]);
        try {
            tafsirWriteManifest($db, $publicRoot, $root);
        } catch (Throwable $failure) {
            $db->prepare("UPDATE tafsir_versions SET status = 'published' WHERE book_id = ? AND version = ?")
                ->execute([$bookId, $current['version']]);
            throw $failure;
        }
        tafsirEvent($db, $user, 'tafsir_unpublish', $bookId, $current['version']);
    }, $root);
}

/** Rebuilds every published artifact (for example after changing the manifest rules). */
function tafsirRebuildAll(PDO $db, array $user, ?string $root = null, ?string $publicRoot = null): int
{
    $count = 0;
    foreach (tafsirBooks($db) as $book) {
        $current = tafsirCurrentVersion($db, (string) $book['id']);
        if ($current === null) {
            continue;
        }
        tafsirPublish($db, $user, (string) $book['id'], (string) $current['version'], $root, $publicRoot);
        $count++;
    }
    tafsirWithLock(fn (): array => tafsirWriteManifest($db, $publicRoot, $root), $root);
    return $count;
}

/**
 * The rules that keep the published artifacts byte-exact: Apache must not add
 * a Content-Encoding (which would double-gzip a .gz file), and a versioned file
 * can be cached for a year.
 */
function tafsirPublicHtaccess(): string
{
    return <<<'HTACCESS'
# Managed by the Madar tafsir publisher (hosting/admin/tafsir-model.php).
# Artifacts are gzip files that must be served as-is, never re-compressed.
<IfModule mod_mime.c>
    AddType application/gzip .gz
</IfModule>
<IfModule mod_headers.c>
    <FilesMatch "\.db\.gz$">
        Header set Content-Type "application/gzip"
        Header unset Content-Encoding
        Header set Cache-Control "public, max-age=31536000, immutable"
        Header set X-Content-Type-Options "nosniff"
    </FilesMatch>
    <FilesMatch "manifest\.json$">
        Header set Cache-Control "public, max-age=60"
        Header set X-Content-Type-Options "nosniff"
    </FilesMatch>
    <FilesMatch "edits-[0-9a-f]+\.json$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>
</IfModule>
Options -Indexes
HTACCESS;
}

/**
 * Rewrites tafsir-data/manifest.json from what is actually published. Books
 * without a current version are left out, so the manifest never points at a
 * file that does not exist.
 */
function tafsirWriteManifest(PDO $db, ?string $publicRoot = null, ?string $root = null): array
{
    $data = tafsirPublicRoot($publicRoot);
    $manifest = tafsirManifest($db, null, $root);
    tafsirMakeDirectory($data, 0755);
    $rules = $data . '/.htaccess';
    $staging = $rules . '.tmp-' . bin2hex(random_bytes(4));
    file_put_contents($staging, tafsirPublicHtaccess() . "\n");
    @chmod($staging, 0644);
    if (!@rename($staging, $rules)) {
        @unlink($staging);
        throw new RuntimeException('تعذّر تثبيت قواعد الخادم لملفات التفاسير.');
    }
    $target = $data . '/manifest.json';
    $staging = $target . '.tmp-' . bin2hex(random_bytes(4));
    file_put_contents($staging, json_encode($manifest,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    @chmod($staging, 0644);
    if (!@rename($staging, $target)) {
        @unlink($staging);
        throw new RuntimeException('تعذّر تحديث manifest.json.');
    }
    return $manifest;
}

function tafsirManifestUrl(string $bookId, string $version, string $fileName, ?string $base = null): string
{
    $base ??= 'https://quran.abdulrahmanalsaeed.com/tafsir-data';
    return rtrim($base, '/') . '/' . $bookId . '/' . $version . '/' . $fileName;
}

function tafsirManifest(PDO $db, ?string $base = null, ?string $root = null): array
{
    $books = [];
    foreach (tafsirBooks($db, true) as $book) {
        $current = tafsirCurrentVersion($db, (string) $book['id']);
        if ($current === null || $current['artifact_sha256'] === null) {
            continue;
        }
        $metadata = tafsirStoredMetadata($book, $current, $root);
        $artifactName = tafsirArtifactName((string) $current['artifact_sha256']);
        $books[] = [
            'id' => $book['id'],
            'name_ar' => $book['name_ar'],
            'name_en' => $book['name_en'],
            'author_ar' => $book['author_ar'],
            'author_en' => $book['author_en'],
            'language' => $book['language'],
            'direction' => $book['language'] === 'ar' ? 'rtl' : 'ltr',
            'version' => $current['version'],
            'metadata_path' => $book['id'] . '/' . $current['version'] . '/metadata.json',
            'download_url' => tafsirManifestUrl((string) $book['id'], (string) $current['version'], $artifactName, $base),
            'artifact' => [
                'path' => $book['id'] . '/' . $current['version'] . '/' . $artifactName,
                'compression' => 'gzip',
                'download_url' => tafsirManifestUrl((string) $book['id'], (string) $current['version'], $artifactName, $base),
                'bytes' => (int) $current['artifact_bytes'],
                'sha256' => (string) $current['artifact_sha256'],
                'uncompressed_bytes' => (int) $current['uncompressed_bytes'],
                'uncompressed_sha256' => (string) $current['uncompressed_sha256'],
            ],
            'coverage' => [
                'surahs' => (int) $current['coverage_surahs'],
                'ayahs' => (int) $current['coverage_ayahs'],
                'text_entries' => (int) $current['text_entries'],
                'reference_entries' => (int) $current['reference_entries'],
            ],
            'overrides' => $metadata['overrides'] ?? null,
            'order' => (int) $book['sort_order'],
            'enabled' => true,
        ];
    }
    return [
        'schema_version' => TAFSIR_SCHEMA,
        'dataset_version' => TAFSIR_DATASET_VERSION,
        'generated_at' => gmdate('c'),
        'verse_numbering' => 'kufi-6236',
        'surah_count' => 114,
        'ayah_count' => 6236,
        'compression' => 'gzip',
        'books' => $books,
    ];
}

function tafsirStoredMetadata(array $book, array $version, ?string $root = null): array
{
    $path = tafsirStorage($root) . '/builds/' . $book['id'] . '/' . $version['version'] . '/metadata.json';
    if (is_file($path)) {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return [
        'overrides' => null,
        'coverage' => [
            'surahs' => (int) $version['coverage_surahs'],
            'ayahs' => (int) $version['coverage_ayahs'],
            'text_entries' => (int) $version['text_entries'],
            'reference_entries' => (int) $version['reference_entries'],
        ],
    ];
}

function tafsirArtifactPath(PDO $db, string $bookId, ?string $root = null): ?string
{
    $current = tafsirCurrentVersion($db, $bookId);
    if ($current === null) {
        return null;
    }
    $path = tafsirStorage($root) . '/builds/' . $bookId . '/' . $current['version'] . '/read.db';
    return is_file($path) ? $path : null;
}

/**
 * The owner edits that belong to the *published* version. The published
 * `metadata.json` is the source of truth: it names the overrides file and its
 * digest. A private snapshot is used only when it matches that digest;
 * otherwise the exact public file is used after the same check. Draft edits in
 * `tafsir_edits` never appear here, so neither the website nor the app can
 * show an unpublished edit.
 */
function tafsirPublishedEdits(array $version, ?string $root = null): array
{
    $folder = tafsirStorage($root) . '/builds/' . $version['book_id'] . '/'
        . $version['version'];
    $metadataPath = $folder . '/metadata.json';
    if (!is_file($metadataPath)) {
        return [];
    }
    $metadata = json_decode((string) file_get_contents($metadataPath), true);
    $sha = is_array($metadata) ? ($metadata['overrides']['sha256'] ?? null) : null;
    if (!is_string($sha) || $sha === '') {
        // The published release explicitly has no overrides; ignore any stale
        // private file left by an interrupted publish.
        return [];
    }
    $paths = [$folder . '/edits.json'];
    $relative = is_array($metadata) ? ($metadata['overrides']['path'] ?? null) : null;
    if (is_string($relative) && !str_contains($relative, '..')
        && !str_starts_with($relative, '/')) {
        $paths[] = tafsirPublicRoot() . '/' . $relative;
    }
    foreach ($paths as $path) {
        if (!is_file($path) || hash_file('sha256', $path) !== $sha) {
            continue;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || !is_array($decoded['edits'] ?? null)) {
            continue;
        }
        $map = [];
        foreach ($decoded['edits'] as $edit) {
            if (is_array($edit) && is_string($edit['ayah_key'] ?? null)
                && is_string($edit['text'] ?? null)) {
                $map[$edit['ayah_key']] = $edit['text'];
            }
        }
        return $map;
    }
    // A missing or mismatched snapshot means the published metadata cannot be
    // honoured; serve the immutable base text rather than unverified edits.
    return [];
}

// --------------------------------------------------------------- read (web)

/** One ayah's tafsir, resolving a shared passage and applying owner edits. */
function tafsirRead(PDO $db, string $bookId, string $ayahKey, ?string $root = null): ?array
{
    if (!tafsirValidAyah($ayahKey)) {
        throw new InvalidArgumentException('رقم الآية غير صحيح.');
    }
    $book = tafsirBook($db, $bookId);
    $current = tafsirCurrentVersion($db, $bookId);
    if ($book === null || $current === null || (int) $book['enabled'] !== 1) {
        return null;
    }
    $path = tafsirArtifactPath($db, $bookId, $root);
    if ($path === null) {
        return null;
    }
    $connection = tafsirOpen($path);
    try {
        $query = $connection->prepare('SELECT ayah_key, group_ayah_key, from_ayah, to_ayah,
            ayah_keys, text FROM tafsir WHERE ayah_key = ?');
        $query->execute([$ayahKey]);
        $row = $query->fetch();
        if ($row === false) {
            return null;
        }
        $head = $row;
        if (trim((string) $row['text']) === '') {
            $lookup = $connection->prepare('SELECT ayah_key, group_ayah_key, from_ayah, to_ayah,
                ayah_keys, text FROM tafsir WHERE ayah_key = ?');
            $lookup->execute([(string) $row['group_ayah_key']]);
            $head = $lookup->fetch();
            if ($head === false || trim((string) $head['text']) === '') {
                return null;
            }
        }
    } finally {
        $connection = null;
    }

    $text = (string) $head['text'];
    $edited = false;
    $publishedEdits = tafsirPublishedEdits($current, $root);
    if (isset($publishedEdits[(string) $head['ayah_key']])) {
        $text = $publishedEdits[(string) $head['ayah_key']];
        $edited = true;
    }
    $members = array_values(array_filter(array_map('trim',
        explode(',', (string) $head['ayah_keys']))));
    return [
        'book' => $bookId,
        'ayah' => $ayahKey,
        'group' => (string) $head['ayah_key'],
        'from' => (string) ($head['from_ayah'] ?: ($members[0] ?? $ayahKey)),
        'to' => (string) ($head['to_ayah'] ?: ($members[count($members) - 1] ?? $ayahKey)),
        'ayahs' => $members === [] ? [$ayahKey] : $members,
        'text' => $text,
        'edited' => $edited,
        'version' => (string) $current['version'],
        'language' => (string) $book['language'],
        'direction' => $book['language'] === 'ar' ? 'rtl' : 'ltr',
        'name' => ['ar' => (string) $book['name_ar'], 'en' => (string) $book['name_en']],
        'author' => ['ar' => (string) $book['author_ar'], 'en' => (string) $book['author_en']],
        'source' => (string) $book['source'],
        'source_url' => (string) $book['source_url'],
        'licence' => (string) $book['licence'],
    ];
}

/** Grouping metadata for one book: from, to and member ayahs of a passage. */
function tafsirSearch(PDO $db, string $bookId, string $term, int $limit = 30, ?string $root = null): array
{
    $term = trim($term);
    if (mb_strlen($term) < 2) {
        throw new InvalidArgumentException('اكتب حرفين على الأقل للبحث.');
    }
    if (mb_strlen($term) > 80) {
        throw new InvalidArgumentException('حد البحث 80 حرفًا.');
    }
    $limit = max(1, min(50, $limit));
    $current = tafsirCurrentVersion($db, $bookId);
    $path = tafsirArtifactPath($db, $bookId, $root);
    if ($current === null || $path === null) {
        return ['book' => $bookId, 'term' => $term, 'total' => 0, 'hits' => []];
    }
    $connection = tafsirOpen($path);
    $edits = tafsirPublishedEdits($current, $root);
    try {
        $pattern = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';
        $count = $connection->prepare("SELECT COUNT(*) FROM tafsir
            WHERE trim(COALESCE(text, '')) <> '' AND text LIKE ? ESCAPE '\\'");
        $count->execute([$pattern]);
        $total = (int) $count->fetchColumn();
        $query = $connection->prepare("SELECT ayah_key, from_ayah, to_ayah, ayah_keys, text
            FROM tafsir WHERE trim(COALESCE(text, '')) <> '' AND text LIKE ? ESCAPE '\\'
            ORDER BY ayah_key LIMIT $limit");
        $query->execute([$pattern]);
        $hits = [];
        $seen = [];
        foreach ($query->fetchAll() as $row) {
            $key = (string) $row['ayah_key'];
            if (isset($edits[$key])) {
                // The stored text is not what readers see; the published edit
                // decides whether this passage matches at all.
                continue;
            }
            $plain = tafsirPlainText((string) $row['text']);
            $position = mb_stripos($plain, $term);
            $start = $position === false ? 0 : max(0, $position - 80);
            $hits[] = [
                'ayah' => $key,
                'from' => (string) $row['from_ayah'],
                'to' => (string) $row['to_ayah'],
                'ayahs' => (string) $row['ayah_keys'],
                'excerpt' => mb_substr($plain, $start, 260),
            ];
            $seen[$key] = true;
        }
        if ($edits !== []) {
            $wasMatched = $connection->prepare("SELECT COUNT(*) FROM tafsir
                WHERE ayah_key = ? AND trim(COALESCE(text, '')) <> ''
                AND text LIKE ? ESCAPE '\\'");
            $meta = $connection->prepare('SELECT from_ayah, to_ayah, ayah_keys FROM tafsir WHERE ayah_key = ?');
            foreach ($edits as $key => $html) {
                $wasMatched->execute([$key, $pattern]);
                if ((int) $wasMatched->fetchColumn() > 0) {
                    $total--;
                }
                $plain = tafsirPlainText($html);
                $position = mb_stripos($plain, $term);
                if ($position === false) {
                    continue;
                }
                $total++;
                if (count($hits) >= $limit || isset($seen[$key])) {
                    continue;
                }
                $meta->execute([$key]);
                $row = $meta->fetch() ?: ['from_ayah' => $key, 'to_ayah' => $key, 'ayah_keys' => $key];
                $start = max(0, $position - 80);
                $hits[] = [
                    'ayah' => $key,
                    'from' => (string) $row['from_ayah'],
                    'to' => (string) $row['to_ayah'],
                    'ayahs' => (string) $row['ayah_keys'],
                    'excerpt' => mb_substr($plain, $start, 260),
                ];
            }
            $total = max(0, $total);
        }
    } finally {
        $connection = null;
    }
    return ['book' => $bookId, 'term' => $term, 'total' => $total, 'hits' => $hits];
}

/**
 * Renders source HTML with a strict allow-list. Anything outside the list is
 * dropped as a tag (its text survives escaped), so no script, style, event
 * handler or unsafe URL can ever execute in the dashboard preview.
 */
function tafsirEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tafsirSafeHtml(string $html, string $direction = 'rtl'): string
{
    $allowed = array_fill_keys(array_merge(TAFSIR_ALLOWED_TAGS, ['div', 'span']), true);
    $output = '';
    $offset = 0;
    preg_match_all('/<[^>]{0,400}>/u', $html, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as [$tag, $position]) {
        $output .= tafsirEscape(substr($html, $offset, $position - $offset));
        $offset = $position + strlen($tag);
        if (!preg_match('/^<\s*\/?\s*([a-zA-Z0-9]+)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>$/u', $tag, $parts)) {
            continue;
        }
        $name = strtolower($parts[1]);
        if (!isset($allowed[$name]) || in_array($name, TAFSIR_FORBIDDEN_TAGS, true)) {
            continue;
        }
        $closing = str_starts_with(ltrim($tag), '</');
        if ($closing) {
            if (!in_array($name, ['br', 'hr'], true)) {
                $output .= '</' . $name . '>';
            }
            continue;
        }
        $attributes = '';
        preg_match_all('/([a-zA-Z:-]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/u',
            $parts[2], $found, PREG_SET_ORDER);
        foreach ($found as $attribute) {
            $key = strtolower($attribute[1]);
            if (!in_array($key, ['class', 'lang', 'dir', 'title'], true)) {
                continue;
            }
            $value = $attribute[3] !== '' ? $attribute[3]
                : ($attribute[4] !== '' ? $attribute[4] : $attribute[5]);
            if (preg_match('/[\x00-\x1f]/', $value) || strlen($value) > 200) {
                continue;
            }
            $attributes .= ' ' . $key . '="' . tafsirEscape($value) . '"';
        }
        if ($name === 'br' || $name === 'hr') {
            $output .= '<' . $name . '>';
        } else {
            $output .= '<' . $name . $attributes . '>';
        }
    }
    $output .= tafsirEscape(substr($html, $offset));
    return '<div class="tafsir-html" dir="' . tafsirEscape($direction === 'ltr' ? 'ltr' : 'rtl') . '">'
        . $output . '</div>';
}

/**
 * Registers a release tree that was built elsewhere (`tool/tafsir build`):
 * the artifacts are verified against the manifest, recorded in the dashboard
 * database, decompressed into private storage, given a private `read.db`, and
 * published through the same path as a dashboard upload. Copying files into
 * `public_html` alone leaves the site without a readable database, so this is
 * the only supported way to use a prebuilt tree.
 */
function tafsirRegisterRelease(PDO $db, array $user, string $releaseRoot,
    ?string $root = null, ?string $publicRoot = null): array
{
    $releaseRoot = rtrim($releaseRoot, '/\\');
    $candidates = [$releaseRoot . '/public_html/tafsir-data', $releaseRoot];
    $data = null;
    foreach ($candidates as $candidate) {
        if (is_file($candidate . '/manifest.json')) {
            $data = $candidate;
            break;
        }
    }
    if ($data === null) {
        throw new InvalidArgumentException('لم أجد manifest.json في الحزمة.');
    }
    $manifest = json_decode((string) file_get_contents($data . '/manifest.json'), true);
    if (!is_array($manifest) || !isset($manifest['books']) || (int) ($manifest['schema_version'] ?? 0) !== TAFSIR_SCHEMA) {
        throw new InvalidArgumentException('manifest الحزمة غير صالح أو بإصدار مختلف.');
    }
    $results = [];
    foreach ($manifest['books'] as $entry) {
        if (!is_array($entry) || !isset($entry['id'], $entry['version'])) {
            continue;
        }
        $id = (string) $entry['id'];
        $version = (string) $entry['version'];
        try {
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', $id)) {
                throw new InvalidArgumentException('معرّف غير صالح: ' . $id);
            }
            $artifactRel = (string) ($entry['artifact']['path'] ?? '');
            if ($artifactRel === '' || str_contains($artifactRel, '..') || str_starts_with($artifactRel, '/')) {
                throw new InvalidArgumentException('مسار الملف غير صالح.');
            }
            $artifactPath = $data . '/' . $artifactRel;
            if (!is_file($artifactPath)) {
                throw new InvalidArgumentException('الملف المضغوط غير موجود: ' . $artifactRel);
            }
            $bytes = (int) ($entry['artifact']['bytes'] ?? 0);
            $sha = (string) ($entry['artifact']['sha256'] ?? '');
            if ($bytes <= 0 || filesize($artifactPath) !== $bytes || hash_file('sha256', $artifactPath) !== $sha) {
                throw new InvalidArgumentException('بصمة الملف المضغوط لا تطابق manifest.');
            }
            $metadataPath = $data . '/' . (string) ($entry['metadata_path'] ?? '');
            $metadata = is_file($metadataPath)
                ? json_decode((string) file_get_contents($metadataPath), true)
                : null;
            // The generated release metadata names the book but not the
            // version; a version, when present, must still agree with the
            // manifest row.
            if (is_array($metadata) && (($metadata['id'] ?? null) !== $id
                || (isset($metadata['version']) && (string) $metadata['version'] !== $version))) {
                throw new InvalidArgumentException('metadata لا تطابق الإصدار.');
            }
            $book = tafsirBook($db, $id);
            if ($book === null) {
                tafsirBookSave($db, $user, [
                    'book_id' => $id,
                    'name' => (string) ($entry['name_ar'] ?? $id),
                    'name_en' => (string) ($entry['name_en'] ?? ''),
                    'author' => (string) ($entry['author_ar'] ?? ''),
                    'author_en' => (string) ($entry['author_en'] ?? ''),
                    'language' => ($entry['language'] ?? 'ar') === 'en' ? 'en' : 'ar',
                    'source' => (string) ($metadata['source'] ?? ''),
                    'source_url' => (string) ($metadata['source_url'] ?? ''),
                    'licence' => (string) ($metadata['licence'] ?? ''),
                    'sort_order' => (string) ($entry['order'] ?? 0),
                    'enabled' => '1',
                ]);
            }

            $folder = tafsirStorage($root) . '/staging/' . bin2hex(random_bytes(8));
            tafsirMakeDirectory($folder);
            try {
                $source = tafsirGunzipTo($artifactPath, $folder . '/source.db');
                $expectedSource = (string) ($entry['artifact']['uncompressed_sha256'] ?? '');
                if ($expectedSource === '' || hash_file('sha256', $source) !== $expectedSource) {
                    throw new InvalidArgumentException('بصمة قاعدة البيانات بعد فك الضغط لا تطابق manifest.');
                }
                [$coverage, $problems] = tafsirInspect($source);
                $fatal = array_values(array_filter($problems, fn (array $problem): bool =>
                    in_array($problem[0], ['integrity', 'schema', 'ayah_count', 'surah_count',
                        'duplicate_keys', 'missing_ayahs', 'unresolved_references'], true)));
                if ($fatal !== []) {
                    throw new InvalidArgumentException('قاعدة البيانات لم تجتز الفحص: ' . $fatal[0][1]);
                }
                $row = tafsirVersion($db, $id, $version);
                if ($row === null) {
                    $row = tafsirImport($db, $user, $id, $version, $source, null,
                        'سُجّل من حزمة جاهزة', $root);
                } elseif ($row['source_db_sha256'] !== $expectedSource) {
                    throw new InvalidArgumentException('الإصدار موجود بمحتوى مختلف؛ استخدم رقم إصدار جديدًا.');
                }
                if (in_array($row['status'], ['draft'], true)) {
                    tafsirSetState($db, $user, $id, $version, 'review');
                }
                $published = tafsirPublish($db, $user, $id, $version, $root, $publicRoot);
                $results[] = ['book' => $id, 'version' => $version, 'ayahs' => $coverage['ayahs'],
                    'error' => null, 'sha256' => (string) $published['artifact_sha256']];
            } finally {
                tafsirRemoveTree($folder);
            }
        } catch (Throwable $failure) {
            $results[] = ['book' => $id, 'version' => $version, 'ayahs' => 0,
                'error' => $failure->getMessage(), 'sha256' => null];
        }
    }
    if ($results === []) {
        throw new InvalidArgumentException('الحزمة لا تحتوي أي تفسير.');
    }
    return $results;
}

/** Gzip to a new file with the same size cap as a plain upload. */
function tafsirGunzipTo(string $source, string $target): string
{
    $in = gzopen($source, 'rb');
    if ($in === false) {
        throw new InvalidArgumentException('ملف GZIP تالف.');
    }
    $out = fopen($target, 'wb');
    if ($out === false) {
        gzclose($in);
        throw new RuntimeException('تعذّر كتابة الملف بعد فك الضغط.');
    }
    $total = 0;
    while (!gzeof($in)) {
        $chunk = gzread($in, 1024 * 1024);
        if ($chunk === false) {
            break;
        }
        $total += strlen($chunk);
        if ($total > TAFSIR_MAX_UNPACKED_BYTES) {
            fclose($out);
            gzclose($in);
            @unlink($target);
            throw new InvalidArgumentException('الملف بعد فك الضغط أكبر من الحد.');
        }
        fwrite($out, $chunk);
    }
    fclose($out);
    gzclose($in);
    return $target;
}

/** Safe plain text for search excerpts and share text: no tags, entities decoded. */
function tafsirPlainText(string $html): string
{
    $text = preg_replace('/<\s*(script|style)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', ' ', $html) ?? $html;
    $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $text) ?? $text;
    $text = preg_replace('/<\s*\/\s*(p|div|h[1-6]|li|blockquote)\s*>/i', "\n", $text) ?? $text;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
    return trim($text);
}
