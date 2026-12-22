<?php
declare(strict_types=1);

require_once __DIR__ . '/status-ui.php';

require_once __DIR__ . '/tafsir-model.php';
require_once __DIR__ . '/m1-publish-m4.php';

/** Saving a book's details is live when the book is published: the manifest and the site read them at once. */
const TAFSIR_GATED_ACTIONS = ['tafsir_publish', 'tafsir_unpublish', 'tafsir_rebuild', 'tafsir_book_save'];

/** What the publication gate needs to know about one tafsir action. The action itself stays in tafsirAdminChange. */
function tafsirAdminGate(array $user, string $action): array
{
    $versions = match ($action) {
        'tafsir_publish' => [[field('book_id'), field('version')]],
        default => null,
    };
    return m1TafsirSpec($action, $action === 'tafsir_unpublish' ? 'withdraw' : 'publish', [field('book_id'), field('version')], $versions,
        static fn (PDO $db): string => tafsirAdminChange($db, $user, $action), $action !== 'tafsir_book_save');
}

/** Handles one posted tafsir action and returns the notice to show. */
function tafsirAdminChange(PDO $db, array $user, string $action): string
{
    tafsirMigrate($db);
    if (in_array($action, TAFSIR_GATED_ACTIONS, true) && !m1PublishActive('tafsir.publication')) {
        return m1PublishRun($db, $user, tafsirAdminGate($user, $action));
    }
    // A trial builds in its own folder; otherwise both are null and the real folders are used.
    [$root, $publicRoot] = m1TafsirRoots();
    switch ($action) {
        case 'tafsir_book_save':
            $id = tafsirBookSave($db, $user, [
                'book_id' => field('book_id'),
                'name' => field('name'),
                'name_en' => field('name_en'),
                'author' => field('author'),
                'author_en' => field('author_en'),
                'language' => field('language'),
                'description' => field('description'),
                'description_en' => field('description_en'),
                'source' => field('source'),
                'source_url' => field('source_url'),
                'licence' => field('licence'),
                'sort_order' => field('sort_order'),
                'enabled' => field('enabled') === '1' ? '1' : '0',
            ]);
            return 'حُفظ بيان التفسير «' . $id . '». الرفع والنشر خطوتان منفصلتان.';

        case 'tafsir_book_delete':
            tafsirBookDelete($db, $user, field('book_id'));
            return 'حُذف التفسير وملفاته الخاصة.';

        case 'tafsir_upload':
            return tafsirAdminUpload($db, $user);

        case 'tafsir_bundle':
            return tafsirAdminBundle($db, $user);

        case 'tafsir_review':
            tafsirSetState($db, $user, field('book_id'), field('version'), 'review');
            return 'أُرسل الإصدار للمراجعة.';

        case 'tafsir_back_to_draft':
            tafsirSetState($db, $user, field('book_id'), field('version'), 'draft');
            return 'أُعيد الإصدار إلى المسودة.';

        case 'tafsir_publish':
            $version = field('version');
            if (field('confirmed') !== 'yes') {
                throw new InvalidArgumentException('أكّد النشر أولًا.');
            }
            tafsirPublish($db, $user, field('book_id'), $version, $root, $publicRoot);
            return 'نُشر الإصدار ' . $version . ' وأُعيد بناء manifest والملفات المضغوطة.';

        case 'tafsir_unpublish':
            tafsirUnpublish($db, $user, field('book_id'), $publicRoot, $root);
            return 'أوقف نشر التفسير وأُزيل من manifest.';

        case 'tafsir_version_delete':
            tafsirAdminDeleteVersion($db, $user, field('book_id'), field('version'));
            return 'حُذف الإصدار غير المنشور.';

        case 'tafsir_rebuild':
            $count = tafsirRebuildAll($db, $user, $root, $publicRoot);
            return 'أُعيد بناء ' . $count . ' تفسير منشور وmanifest.';

        case 'tafsir_edit_save':
            $edit = tafsirEditSave($db, $user, field('book_id'), field('ayah_key'),
                (string) ($_POST['text'] ?? ''), field('note'));
            return 'حُفظ تعديل تفسير الآية ' . $edit['ayah_key'] . '؛ النص الأصلي محفوظ في السجل.';

        case 'tafsir_edit_revert':
            tafsirEditRevert($db, $user, field('book_id'), field('ayah_key'));
            return 'أُعيد النص الأصلي للآية ' . field('ayah_key') . '.';

        case 'tafsir_export':
            tafsirAdminExport($db);

        default:
            throw new InvalidArgumentException('إجراء التفاسير غير معروف.');
    }
}

/** Reads $_FILES, unpacks what it can, and stores one draft version per pair. */
function tafsirAdminUpload(PDO $db, array $user): string
{
    $bookId = field('book_id');
    $version = tafsirVersionLabel(field('version'));
    $files = $_FILES['tafsir_files'] ?? null;
    if (!is_array($files) || !isset($files['tmp_name'])) {
        throw new InvalidArgumentException('اختر ملف التفاسير (SQLite أو GZIP أو ZIP أو JSON).');
    }
    $names = (array) $files['name'];
    $temporary = (array) $files['tmp_name'];
    $errors = (array) $files['error'];
    $sizes = (array) $files['size'];
    if (count($names) === 0) {
        throw new InvalidArgumentException('لم يصل أي ملف.');
    }
    if (count($names) > 4) {
        throw new InvalidArgumentException('أربعة ملفات كحد أقصى في المرة.');
    }

    $folder = tafsirStorage() . '/staging/' . bin2hex(random_bytes(8));
    tafsirMakeDirectory($folder);
    $dbFile = null;
    $jsonFile = null;
    $imported = [];
    try {
        foreach ($names as $index => $name) {
            $error = (int) ($errors[$index] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('الملف أكبر من حد الخادم. ارفع نسخة .db.gz أو ارفع عبر SSH.');
            }
            if ($error !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('لم يكتمل رفع الملف: ' . (string) $name);
            }
            $size = (int) ($sizes[$index] ?? 0);
            if ($size <= 0 || $size > TAFSIR_MAX_UPLOAD_BYTES) {
                throw new InvalidArgumentException('حجم الملف غير مقبول: ' . (string) $name);
            }
            $safe = tafsirStagedName((string) $name);
            $path = "$folder/$safe";
            if (!move_uploaded_file((string) $temporary[$index], $path)) {
                throw new RuntimeException('تعذّر نقل الملف المرفوع.');
            }
            foreach (tafsirUnpack($path, $folder) as $produced) {
                [$kind, $file] = $produced;
                if ($kind === 'db') {
                    if ($dbFile !== null) {
                        throw new InvalidArgumentException('أكثر من ملف SQLite في الرفعة الواحدة.');
                    }
                    $dbFile = $file;
                } else {
                    if ($jsonFile !== null) {
                        throw new InvalidArgumentException('أكثر من ملف JSON في الرفعة الواحدة.');
                    }
                    $jsonFile = $file;
                }
            }
        }
        if ($dbFile === null) {
            throw new InvalidArgumentException('لم أجد ملف SQLite داخل ما رُفع.');
        }
        $saved = tafsirImport($db, $user, $bookId, $version, $dbFile, $jsonFile, field('notes'));
        $problems = json_decode((string) $saved['problems'], true) ?: [];
        $message = 'حُفظ الإصدار ' . $version . ' كمسودة: ' . (int) $saved['coverage_ayahs']
            . ' آية، ' . (int) $saved['text_entries'] . ' نص مقطع.';
        if (($saved['unchanged'] ?? false) === true) {
            $message = 'هذا الملف مستورد سابقًا بنفس البصمة؛ لم يُكرَّر شيء.';
        }
        if ($problems !== []) {
            $message .= ' ملاحظات: ' . implode('، ', array_map(
                fn (array $problem): string => tafsirProblemLabel((string) $problem[0]),
                $problems
            )) . '. راجع المعاينة قبل الاعتماد.';
        }
        return $message;
    } finally {
        tafsirRemoveTree($folder);
    }
}

/**
 * Expands .zip and .gz uploads into raw files. Returns [kind, path] pairs,
 * where kind is 'db' or 'json'. Names are reduced to their base name and
 * nothing is written outside $folder.
 */
function tafsirUnpack(string $path, string $folder): array
{
    $head = (string) file_get_contents($path, false, null, 0, 4);
    $produced = [];
    if (str_starts_with($head, "PK\x03\x04")) {
        if (!class_exists('ZipArchive')) {
            throw new InvalidArgumentException('فك ZIP يحتاج إضافة ZipArchive على الخادم. ارفع .db.gz مباشرة.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('ملف ZIP تالف.');
        }
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    continue;
                }
                $name = tafsirStagedName((string) $stat['name']);
                if (!preg_match('/\.(db|sqlite|sqlite3|json)$/i', $name)) {
                    continue;
                }
                $target = "$folder/unzipped-" . bin2hex(random_bytes(4)) . '-' . $name;
                $size = (int) $stat['size'];
                if ($size <= 0 || $size > TAFSIR_MAX_UNPACKED_BYTES) {
                    throw new InvalidArgumentException('حجم الملف داخل ZIP غير مقبول.');
                }
                $stream = $zip->getStream((string) $stat['name']);
                if ($stream === false) {
                    throw new InvalidArgumentException('تعذّر قراءة ملف داخل ZIP.');
                }
                $out = fopen($target, 'wb');
                $written = stream_copy_to_stream($stream, $out, TAFSIR_MAX_UNPACKED_BYTES + 1);
                fclose($stream);
                fclose($out);
                if ($written === false || $written > TAFSIR_MAX_UNPACKED_BYTES) {
                    @unlink($target);
                    throw new InvalidArgumentException('ملف داخل ZIP أكبر من الحد.');
                }
                $produced[] = [tafsirGuessKind($target), $target];
            }
        } finally {
            $zip->close();
        }
        unlink($path);
        return $produced;
    }
    if (str_starts_with($head, "\x1f\x8b")) {
        $target = "$folder/gunzipped-" . bin2hex(random_bytes(4)) . '.raw';
        $in = gzopen($path, 'rb');
        if ($in === false) {
            throw new InvalidArgumentException('ملف GZIP تالف.');
        }
        $out = fopen($target, 'wb');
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
        unlink($path);
        return [[tafsirGuessKind($target), $target]];
    }
    return [[tafsirGuessKind($path), $path]];
}

function tafsirGuessKind(string $path): string
{
    $head = (string) file_get_contents($path, false, null, 0, 32);
    if (str_starts_with($head, "SQLite format 3\0")) {
        return 'db';
    }
    $trimmed = ltrim($head, " \t\r\n");
    if (str_starts_with($trimmed, '{')) {
        return 'json';
    }
    // A .db name without a SQLite header is almost certainly the wrong file.
    if (preg_match('/\.(db|sqlite|sqlite3)$/i', $path)) {
        return 'db';
    }
    throw new InvalidArgumentException('الملف ليس SQLite ولا JSON.');
}

function tafsirAdminDeleteVersion(PDO $db, array $user, string $bookId, string $version): void
{
    $row = tafsirVersion($db, $bookId, $version);
    if ($row === null) {
        throw new InvalidArgumentException('الإصدار غير موجود.');
    }
    if ($row['status'] === 'published') {
        throw new InvalidArgumentException('أوقف نشر الإصدار قبل حذفه.');
    }
    $db->prepare('DELETE FROM tafsir_versions WHERE book_id = ? AND version = ?')
        ->execute([$bookId, $version]);
    tafsirEvent($db, $user, 'tafsir_version_delete', $bookId, $version);
    tafsirRemoveTree(tafsirStorage() . '/imports/' . $bookId . '/' . $version);
    tafsirRemoveTree(tafsirStorage() . '/builds/' . $bookId . '/' . $version);
}

/** Downloads the catalog, versions and edits as one JSON backup. */
function tafsirAdminExport(PDO $db): never
{
    $payload = [
        'exported_at' => gmdate('c'),
        'schema_version' => TAFSIR_SCHEMA,
        'books' => tafsirBooks($db),
        'versions' => array_map(function (array $row): array {
            $row['problems'] = json_decode((string) $row['problems'], true);
            $row['source_db'] = basename(dirname((string) $row['source_db']));
            $row['source_json'] = $row['source_json'] === null ? null : 'source.json';
            return $row;
        }, tafsirVersions($db)),
        'edits' => [],
    ];
    $edits = $db->query('SELECT book_id, ayah_key, original_text, text, note, created_at,
        reverted_at FROM tafsir_edits ORDER BY book_id, ayah_key, id')->fetchAll();
    $payload['edits'] = $edits;
    $name = 'madar-tafsir-backup-' . gmdate('Ymd-His') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/**
 * Bulk import: one ZIP laid out as <book-id>/<version>/{tafsir.db[.gz],tafsir.json[.gz]}.
 * Each pair is validated and stored as its own draft; the returned list says
 * what happened to each.
 */
function tafsirAdminBundle(PDO $db, array $user): string
{
    $file = $_FILES['bundle'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('اختر ملف ZIP للاستيراد الجماعي.');
    }
    if ((int) $file['size'] <= 0 || (int) $file['size'] > TAFSIR_MAX_UPLOAD_BYTES) {
        throw new InvalidArgumentException('حجم ملف ZIP غير مقبول.');
    }
    $folder = tafsirStorage() . '/staging/' . bin2hex(random_bytes(8));
    tafsirMakeDirectory($folder);
    try {
        $zipPath = "$folder/bundle.zip";
        if (!move_uploaded_file((string) $file['tmp_name'], $zipPath)) {
            throw new RuntimeException('تعذّر نقل ملف ZIP.');
        }
        $results = tafsirImportBundle($db, $user, $zipPath, $folder);
        $lines = [];
        $failed = 0;
        foreach ($results as $result) {
            if (($result['error'] ?? null) !== null) {
                $failed++;
                $lines[] = $result['book'] . ' ' . $result['version'] . ': ' . $result['error'];
            } else {
                $lines[] = $result['book'] . ' ' . $result['version'] . ': '
                    . $result['ayahs'] . ' آية' . ($result['unchanged'] ? ' (موجود)' : '');
            }
        }
        $message = 'الاستيراد الجماعي: ' . count($results) . ' ملف، ' . $failed . ' فشل. '
            . implode('؛ ', $lines);
        return mb_substr($message, 0, 900);
    } finally {
        tafsirRemoveTree($folder);
    }
}

/**
 * Imports every pair in [zipPath]. Returns one row per pair:
 * book, version, ayahs, unchanged, error.
 */
function tafsirImportBundle(PDO $db, array $user, string $zipPath, string $folder): array
{
    if (!class_exists('ZipArchive')) {
        throw new InvalidArgumentException('فك ZIP يحتاج إضافة ZipArchive على الخادم.');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new InvalidArgumentException('ملف ZIP تالف.');
    }
    $results = [];
    try {
        $pairs = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (!preg_match('#^([a-z0-9][a-z0-9-]{0,47})/(\d+\.\d+\.\d+)/([A-Za-z0-9][A-Za-z0-9._-]{0,60})$#', $name, $match)) {
                continue;
            }
            $kind = match (true) {
                preg_match('/^tafsir\.(db|sqlite|sqlite3)$/i', $match[3]) === 1 => 'db',
                preg_match('/^tafsir\.(db|sqlite|sqlite3)\.gz$/i', $match[3]) === 1 => 'dbgz',
                preg_match('/^(source|tafsir)\.json$/i', $match[3]) === 1 => 'json',
                preg_match('/^(source|tafsir)\.json\.gz$/i', $match[3]) === 1 => 'jsongz',
                default => null,
            };
            if ($kind === null || (int) $stat['size'] > TAFSIR_MAX_UNPACKED_BYTES) {
                continue;
            }
            $target = "$folder/" . bin2hex(random_bytes(5)) . '-' . $match[3];
            $stream = $zip->getStream((string) $stat['name']);
            if ($stream === false) {
                continue;
            }
            $out = fopen($target, 'wb');
            $written = stream_copy_to_stream($stream, $out, TAFSIR_MAX_UNPACKED_BYTES + 1);
            fclose($stream);
            fclose($out);
            if ($written === false || $written > TAFSIR_MAX_UNPACKED_BYTES) {
                @unlink($target);
                continue;
            }
            if ($kind === 'dbgz' || $kind === 'jsongz') {
                $plain = tafsirGunzip($target, "$folder/" . bin2hex(random_bytes(5)) . '.raw');
                @unlink($target);
                $target = $plain;
                $kind = $kind === 'dbgz' ? 'db' : 'json';
            }
            $pairs[$match[1] . '|' . $match[2]][$kind] = $target;
        }
        if ($pairs === []) {
            throw new InvalidArgumentException('لم أجد أي مجلد بالشكل <المعرّف>/<الإصدار>/tafsir.db في ZIP.');
        }
        foreach ($pairs as $key => $files) {
            [$bookId, $version] = explode('|', $key, 2);
            if (!isset($files['db'])) {
                $results[] = ['book' => $bookId, 'version' => $version, 'ayahs' => 0,
                    'unchanged' => false, 'error' => 'لا يوجد tafsir.db'];
                continue;
            }
            if (tafsirBook($db, $bookId) === null) {
                $results[] = ['book' => $bookId, 'version' => $version, 'ayahs' => 0,
                    'unchanged' => false, 'error' => 'أضف التفسير أولًا'];
                continue;
            }
            try {
                $saved = tafsirImport($db, $user, $bookId, $version, $files['db'],
                    $files['json'] ?? null, 'استيراد جماعي', null);
                $results[] = ['book' => $bookId, 'version' => $version,
                    'ayahs' => (int) $saved['coverage_ayahs'],
                    'unchanged' => ($saved['unchanged'] ?? false) === true,
                    'error' => null];
            } catch (InvalidArgumentException $failure) {
                $results[] = ['book' => $bookId, 'version' => $version, 'ayahs' => 0,
                    'unchanged' => false, 'error' => $failure->getMessage()];
            }
        }
    } finally {
        $zip->close();
    }
    return $results;
}

/** Gzip to a new file with the same size cap as a plain upload. */
function tafsirGunzip(string $source, string $target): string
{
    $in = gzopen($source, 'rb');
    if ($in === false) {
        throw new InvalidArgumentException('ملف GZIP تالف داخل ZIP.');
    }
    $out = fopen($target, 'wb');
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
            throw new InvalidArgumentException('ملف داخل ZIP أكبر من الحد.');
        }
        fwrite($out, $chunk);
    }
    fclose($out);
    gzclose($in);
    return $target;
}

/** Seed the three known books once, so the section is usable on first open. */
function tafsirAdminSeed(PDO $db): void
{
    tafsirMigrate($db);
    try {
        if ((int) $db->query('SELECT COUNT(*) FROM tafsir_books')->fetchColumn() > 0) {
            return;
        }
    } catch (Throwable) {
        return;
    }
    $seed = [
        ['ar-ibn-kathir', 'تفسير ابن كثير', 'Tafsir Ibn Kathir (Arabic)', 'ar',
            'إسماعيل بن عمر بن كثير (ت 774هـ)', "Isma'il ibn 'Umar ibn Kathir (d. 774 AH)", 1,
            'https://qul.tarteel.ai/resources/tafsir/22'],
        ['ar-al-tabari', 'تفسير الطبري', 'Tafsir al-Tabari (Arabic)', 'ar',
            'محمد بن جرير الطبري (ت 310هـ)', 'Muhammad ibn Jarir al-Tabari (d. 310 AH)', 2,
            'https://qul.tarteel.ai/resources/tafsir/tafsir-al-tabari'],
        ['en-ibn-kathir', 'تفسير ابن كثير (بالإنجليزية)', 'Tafsir Ibn Kathir (English)', 'en',
            'إسماعيل بن عمر بن كثير (ت 774هـ)', "Isma'il ibn 'Umar ibn Kathir (d. 774 AH)", 3,
            'https://qul.tarteel.ai/resources/tafsir/tafsir-ibn-kathir-english'],
    ];
    $insert = $db->prepare('INSERT OR IGNORE INTO tafsir_books (id, name_ar, name_en, author_ar,
        author_en, language, source, source_url, licence, sort_order, enabled, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)');
    $now = time();
    foreach ($seed as [$id, $name, $nameEn, $language, $author, $authorEn, $order, $url]) {
        $insert->execute([$id, $name, $nameEn, $author, $authorEn, $language,
            'Quranic Universal Library (QUL)', $url,
            'QUL resource licence not yet confirmed; the project owner approved use and redistribution.',
            $order, $now, $now]);
    }
}
