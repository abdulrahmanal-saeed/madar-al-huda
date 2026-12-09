<?php
declare(strict_types=1);

/**
 * Tests for local tafsir management: inspection, import, versions, publish,
 * manifest, first-party read, edits, rollback, removal and permissions.
 *
 * The fixture is synthetic placeholder text with the full 6236-ayah shape; it
 * never contains real tafsir and never touches the published data.
 */

require __DIR__ . '/../admin/tafsir-admin.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/account.php';

function tcheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function treject(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) {
            throw new RuntimeException('Rejected for the wrong reason: ' . $error->getMessage()
                . ' (wanted "' . $contains . '")');
        }
        return;
    }
    throw new RuntimeException('Expected a rejection' . ($contains !== '' ? ' containing "'
        . $contains . '"' : ''));
}

function tdb(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    tafsirMigrate($db);
    return $db;
}

function tuser(string $role = 'owner', int $id = 1): array
{
    return ['id' => $id, 'role' => $role, 'username' => 'test-' . $role];
}

/** Writes a complete synthetic source database. */
function tsynthetic(string $path, string $suffix = '', array $options = []): void
{
    @unlink($path);
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE tafsir (ayah_key TEXT, group_ayah_key TEXT, from_ayah TEXT,
        to_ayah TEXT, ayah_keys TEXT, text TEXT)');
    $insert = $db->prepare('INSERT INTO tafsir VALUES (?, ?, ?, ?, ?, ?)');
    $db->exec('BEGIN');
    $previous = '';
    foreach (tafsirSurahs() as $index => [$name, $count]) {
        $surah = $index + 1;
        for ($ayah = 1; $ayah <= $count; $ayah++) {
            $key = "$surah:$ayah";
            if ($ayah % 2 === 1) {
                $members = [$key];
                if ($ayah + 1 <= $count) {
                    $members[] = "$surah:" . ($ayah + 1);
                }
                $text = '<div class="ar" lang="ar"><p>نص تجريبي ' . $suffix . ' ' . $key
                    . '</p><h3>عنوان</h3></div>';
                if (($options['unsafe'] ?? false) && $surah === 1 && $ayah === 1) {
                    $text .= '<script>alert(1)</script>';
                }
                $insert->execute([$key, $key, $members[0], $members[count($members) - 1],
                    implode(',', $members), $text]);
            } else {
                $insert->execute([$key, $previous, '', '', '', '']);
            }
            $previous = $ayah % 2 === 1 ? $key : $previous;
        }
    }
    if (($options['drop'] ?? '') !== '') {
        $db->exec("DELETE FROM tafsir WHERE ayah_key = '{$options['drop']}'");
    }
    if (($options['duplicate'] ?? false)) {
        $db->exec("INSERT INTO tafsir SELECT * FROM tafsir WHERE ayah_key = '1:1'");
    }
    $db->exec('COMMIT');
    $db = null;
}

function ttemp(string $name): string
{
    $path = sys_get_temp_dir() . '/madar-tafsir-' . $name . '-' . bin2hex(random_bytes(4));
    if (!mkdir($path, 0700, true)) {
        throw new RuntimeException('Cannot create ' . $path);
    }
    return $path;
}

$root = ttemp('storage');
$public = ttemp('public');
$work = ttemp('work');
// The read and manifest paths resolve the same folders without passing them.
putenv('MADAR_TAFSIR_ROOT=' . $root);
putenv('MADAR_TAFSIR_PUBLIC_ROOT=' . $public);
$db = tdb();

try {
    // ------------------------------------------------------------- inspection
    $good = "$work/good.db";
    tsynthetic($good);
    [$coverage, $problems] = tafsirInspect($good);
    tcheck($coverage['ayahs'] === 6236, 'inspection counts 6236 ayahs');
    tcheck($coverage['surahs'] === 114, 'inspection counts 114 surahs');
    tcheck($problems === [], 'a complete file has no problems: '
        . json_encode($problems, JSON_UNESCAPED_UNICODE));
    tcheck($coverage['text_entries'] > 0 && $coverage['reference_entries'] > 0,
        'text and shared entries are both counted');

    $missing = "$work/missing.db";
    tsynthetic($missing, '', ['drop' => '2:255']);
    [$c, $p] = tafsirInspect($missing);
    tcheck(in_array('missing_ayahs', array_column($p, 0), true), 'a missing ayah is reported');
    $missingProblem = array_values(array_filter($p, fn (array $x): bool => $x[0] === 'missing_ayahs'))[0];
    tcheck(in_array('2:255', $missingProblem[2], true), 'the missing key is named');

    $duplicate = "$work/duplicate.db";
    tsynthetic($duplicate, '', ['duplicate' => true]);
    [$c, $p] = tafsirInspect($duplicate);
    tcheck(in_array('duplicate_keys', array_column($p, 0), true), 'a duplicate ayah is reported');

    $unsafe = "$work/unsafe.db";
    tsynthetic($unsafe, '', ['unsafe' => true]);
    [$c, $p] = tafsirInspect($unsafe);
    tcheck(in_array('unsafe_html', array_column($p, 0), true), 'unsafe HTML is reported');

    $notSqlite = "$work/not.db";
    file_put_contents($notSqlite, 'this is not a database');
    treject(fn () => tafsirInspect($notSqlite));

    // ------------------------------------------------------------- catalog
    $owner = tuser('owner');
    $editor = tuser('editor', 3);
    $bookId = tafsirBookSave($db, $owner, [
        'book_id' => 'test-tafsir', 'name' => 'تفسير اختبار', 'name_en' => 'Test Tafsir',
        'author' => 'مؤلف', 'language' => 'ar', 'source' => 'QUL',
        'source_url' => 'https://qul.tarteel.ai/resources/tafsir/1', 'sort_order' => '1',
        'enabled' => '1',
    ]);
    tcheck($bookId === 'test-tafsir', 'a book is created');
    treject(fn () => tafsirBookSave($db, $owner, ['book_id' => '!!', 'name' => 'x',
        'language' => 'ar']), 'المعرّف');
    treject(fn () => tafsirBookSave($db, $owner, ['book_id' => 'x', 'name' => 'x',
        'language' => 'fr']), 'اللغة');
    treject(fn () => tafsirBookSave($db, $owner, ['book_id' => 'x', 'name' => 'x',
        'language' => 'ar', 'source_url' => 'http://insecure.example']), 'https');
    tafsirBookSave($db, $owner, ['book_id' => 'second', 'name' => 'ثانٍ', 'language' => 'en',
        'sort_order' => '2', 'enabled' => '1']);

    // ------------------------------------------------------------- import
    $first = "$work/first.db";
    copy($good, $first);
    $version = tafsirImport($db, $editor, 'test-tafsir', '1.0.0', $first, null, 'first import', $root);
    tcheck($version['status'] === 'draft', 'an import is a draft');
    tcheck((int) $version['coverage_ayahs'] === 6236, 'the draft records coverage');
    tcheck(is_file($version['source_db']), 'the source is stored privately');
    tcheck(str_starts_with($version['source_db'], $root), 'the source is inside the private root');

    // Re-import of the same bytes is idempotent.
    $again = "$work/first-again.db";
    copy($good, $again);
    $repeat = tafsirImport($db, $editor, 'test-tafsir', '1.0.0', $again, null, '', $root);
    tcheck(($repeat['unchanged'] ?? false) === true, 'identical re-import is recognised');
    tcheck((int) $db->query('SELECT COUNT(*) FROM tafsir_versions')->fetchColumn() === 1,
        're-import creates no duplicate row');

    // Same version, different bytes: refused.
    $changed = "$work/changed.db";
    tsynthetic($changed, 'changed');
    treject(fn () => tafsirImport($db, $editor, 'test-tafsir', '1.0.0', $changed, null, '', $root),
        'محتوى مختلف');

    // A broken file is refused before anything is stored.
    $broken = "$work/broken.db";
    tsynthetic($broken, '', ['drop' => '1:7']);
    treject(fn () => tafsirImport($db, $editor, 'test-tafsir', '0.9.9', $broken, null, '', $root),
        'الفحص');
    tcheck(tafsirVersion($db, 'test-tafsir', '0.9.9') === null, 'a rejected import leaves nothing');

    // ------------------------------------------------------------- states
    treject(fn () => tafsirPublish($db, $owner, 'test-tafsir', '0.0.1', $root, $public));
    // A draft cannot be published before review.
    treject(fn () => tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public), 'اعتمد');
    tafsirSetState($db, $editor, 'test-tafsir', '1.0.0', 'review');
    tcheck(tafsirVersion($db, 'test-tafsir', '1.0.0')['status'] === 'review', 'sent for review');
    $published = tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    tcheck($published['status'] === 'published', 'the version is published');
    tcheck($published['artifact_sha256'] !== null, 'the artifact hash is recorded');

    $artifact = "$public/test-tafsir/1.0.0/tafsir.db.gz";
    tcheck(is_file($artifact), 'the gzip artifact is in the public folder');
    tcheck(hash_file('sha256', $artifact) === $published['artifact_sha256'], 'the hash matches the file');
    $gunzipped = gzdecode((string) file_get_contents($artifact));
    tcheck($gunzipped !== false, 'the artifact decompresses');
    tcheck(hash('sha256', $gunzipped) === $published['source_db_sha256'],
        'the artifact is the untouched source');
    tcheck(substr_count($gunzipped, "\x00") >= 0 && substr($gunzipped, 0, 16) === "SQLite format 3\0",
        'the artifact is a SQLite database');

    $manifestPath = "$public/manifest.json";
    tcheck(is_file($manifestPath), 'the manifest is written');
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck($manifest['schema_version'] === TAFSIR_SCHEMA, 'manifest schema');
    tcheck(count($manifest['books']) === 1, 'only published books are listed');
    $entry = $manifest['books'][0];
    tcheck($entry['id'] === 'test-tafsir' && $entry['version'] === '1.0.0', 'manifest entry identity');
    tcheck($entry['artifact']['sha256'] === $published['artifact_sha256'], 'manifest carries the hash');
    tcheck(str_ends_with($entry['download_url'], '/test-tafsir/1.0.0/tafsir.db.gz'), 'download URL');
    tcheck(str_starts_with($entry['download_url'], 'https://'), 'download URL is HTTPS');
    tcheck(is_file($public . '/' . $entry['artifact']['path']), 'every manifest path exists');
    tcheck(is_file("$public/test-tafsir/1.0.0/metadata.json"), 'metadata.json is published');
    tcheck(is_file("$public/.htaccess"), 'the server rules are published with the data');
    $rules = (string) file_get_contents("$public/.htaccess");
    tcheck(str_contains($rules, 'Header unset Content-Encoding'), 'a .gz is never re-encoded');
    tcheck(str_contains($rules, 'application/gzip'), 'the gzip media type is declared');
    tcheck(str_contains($rules, 'immutable'), 'versioned files are cached');
    tcheck(!is_dir("$public/imports") && !is_file("$public/source.db"), 'no private import in the public tree');

    // ------------------------------------------------------------- read API
    $verse = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($verse !== null, 'the first ayah is readable');
    tcheck(str_contains($verse['text'], '1:1'), 'the reader returns the stored text');
    tcheck($verse['direction'] === 'rtl' && $verse['language'] === 'ar', 'direction and language');
    $shared = tafsirRead($db, 'test-tafsir', '1:2');
    tcheck($shared !== null && $shared['group'] === '1:1', 'a shared ayah resolves to its passage head');
    tcheck($shared['ayahs'] === ['1:1', '1:2'], 'the passage lists its ayahs');
    tcheck(tafsirRead($db, 'test-tafsir', '2:255') !== null, 'a long-verse index is readable');
    tcheck(tafsirRead($db, 'test-tafsir', '114:6') !== null, 'the last ayah is readable');
    tcheck(tafsirRead($db, 'missing-book', '1:1') === null, 'an unknown book returns nothing');
    treject(fn () => tafsirRead($db, 'test-tafsir', '1:999'), 'غير صحيح');

    $search = tafsirSearch($db, 'test-tafsir', 'تجريبي');
    tcheck($search['total'] > 0 && $search['hits'] !== [], 'search finds stored text');
    tcheck(strlen($search['hits'][0]['excerpt']) > 0, 'search returns an excerpt');
    treject(fn () => tafsirSearch($db, 'test-tafsir', 'ت'), 'حرفين');

    // ------------------------------------------------------------- edits
    $edit = tafsirEditSave($db, $owner, 'test-tafsir', '1:1',
        '<p>نص معدّل بيد المالك</p>', 'تصحيح إملائي');
    tcheck(str_contains($edit['original_text'], '1:1'), 'the original text is kept');
    $edited = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($edited['edited'] === true && str_contains($edited['text'], 'معدّل'),
        'the reader applies the owner edit');
    $headOnly = tafsirRead($db, 'test-tafsir', '1:2');
    tcheck(str_contains($headOnly['text'], 'معدّل'), 'a shared ayah sees the edited passage');
    tcheck(count($db->query('SELECT * FROM tafsir_edits')->fetchAll()) === 1, 'one edit row');
    treject(fn () => tafsirEditSave($db, $owner, 'test-tafsir', '1:1',
        '<script>alert(1)</script>'), 'غير مسموحة');
    tafsirEditSave($db, $owner, 'test-tafsir', '1:1', '<p>نص ثانٍ</p>', 'ثانٍ');
    tcheck((int) $db->query('SELECT COUNT(*) FROM tafsir_edits WHERE reverted_at IS NULL')->fetchColumn() === 1,
        'only one active edit per ayah');
    tafsirEditRevert($db, $owner, 'test-tafsir', '1:1');
    $reverted = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($reverted['edited'] === false && str_contains($reverted['text'], '1:1'),
        'reverting restores the original text');
    tcheck(count($db->query('SELECT * FROM tafsir_edits')->fetchAll()) === 2,
        'the edit history is kept after revert');

    // Re-publishing writes the overrides file only when an edit is active.
    tafsirEditSave($db, $owner, 'test-tafsir', '1:1', '<p>نص ثالث</p>', 'ثالث');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $overrides = "$public/test-tafsir/1.0.0/edits.json";
    tcheck(is_file($overrides), 'an active edit is published as edits.json');
    $payload = json_decode((string) file_get_contents($overrides), true, 64, JSON_THROW_ON_ERROR);
    tcheck($payload['edits'][0]['ayah_key'] === '1:1', 'edits.json names the ayah');
    tcheck($payload['base_sha256'] === $published['source_db_sha256'], 'edits.json names its base');
    tafsirEditRevert($db, $owner, 'test-tafsir', '1:1');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    tcheck(!is_file($overrides), 'edits.json is removed when nothing is edited');

    // ------------------------------------------------------------- rollback
    $second = "$work/second.db";
    tsynthetic($second, 'second');
    tafsirImport($db, $editor, 'test-tafsir', '1.1.0', $second, null, '', $root);
    tafsirSetState($db, $editor, 'test-tafsir', '1.1.0', 'review');
    tafsirPublish($db, $owner, 'test-tafsir', '1.1.0', $root, $public);
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck($manifest['books'][0]['version'] === '1.1.0', 'the newest publish wins');
    // Roll back by publishing the older, already-reviewed version again.
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck($manifest['books'][0]['version'] === '1.0.0', 'publishing an older version rolls back');
    tcheck(is_file($public . '/' . $manifest['books'][0]['artifact']['path']),
        'the rolled-back artifact exists');

    // ------------------------------------------------------------- rebuild
    tcheck(tafsirRebuildAll($db, $owner, $root, $public) === 1, 'rebuild handles published books');
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck(is_file($public . '/' . $manifest['books'][0]['artifact']['path']), 'rebuild keeps the manifest valid');

    // ------------------------------------------------------------- unpublish
    treject(fn () => tafsirBookDelete($db, $owner, 'test-tafsir'), 'قبل حذفه');
    tafsirUnpublish($db, $owner, 'test-tafsir', $public);
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck($manifest['books'] === [], 'an unpublished book leaves the manifest');
    tcheck(tafsirRead($db, 'test-tafsir', '1:1') === null, 'an unpublished book is not readable');
    treject(fn () => tafsirUnpublish($db, $owner, 'test-tafsir', $public), 'غير منشور');
    // A book that was never published can be deleted with its private files.
    tafsirBookDelete($db, $owner, 'second', $root);
    tcheck(tafsirBook($db, 'second') === null, 'an unpublished book can be deleted');
    tcheck(!is_dir($root . '/imports/second'), 'its private folder is removed');

    // Republishing after an unpublish restores it.
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck(count($manifest['books']) === 1, 'republishing restores the entry');

    // Disabling a book hides it without deleting anything.
    tafsirBookSave($db, $owner, ['book_id' => 'test-tafsir', 'name' => 'تفسير اختبار',
        'language' => 'ar', 'enabled' => '0']);
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck($manifest['books'] === [], 'a disabled book is hidden from the manifest');

    // ------------------------------------------------------------- bulk import
    $bundleDir = ttemp('bundle');
    $bundleDb = "$bundleDir/one.db";
    $bundleDb2 = "$bundleDir/two.db";
    tsynthetic($bundleDb);
    tsynthetic($bundleDb2, 'second');
    $bundleGz = "$bundleDir/two.db.gz";
    file_put_contents($bundleGz, gzencode((string) file_get_contents($bundleDb2)));
    $bundleZip = "$bundleDir/pairs.zip";
    $zip = new ZipArchive();
    tcheck($zip->open($bundleZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true,
        'the test zip opens');
    $zip->addFile($bundleDb, 'test-tafsir/1.2.0/tafsir.db');
    $zip->addFile($bundleGz, 'test-tafsir/1.3.0/tafsir.db.gz');
    $zip->addFromString('not-a-book/1.0.0/tafsir.db', 'x');
    $zip->addFromString('notes.txt', 'ignored');
    $zip->close();
    $bundle = tafsirImportBundle($db, $owner, $bundleZip, $bundleDir);
    $byVersion = [];
    foreach ($bundle as $row) {
        $byVersion[$row['version']] = $row;
    }
    tcheck(isset($byVersion['1.2.0']) && $byVersion['1.2.0']['error'] === null,
        'a plain db in a bundle is imported');
    tcheck(isset($byVersion['1.3.0']) && $byVersion['1.3.0']['error'] === null,
        'a gzipped db in a bundle is imported');
    tcheck(isset($byVersion['1.0.0']) && $byVersion['1.0.0']['error'] !== null,
        'an unknown book is reported, not created');
    tcheck(!tafsirBook($db, 'not-a-book'), 'bulk import never invents a book');
    tcheck(tafsirVersion($db, 'test-tafsir', '1.2.0') !== null, 'the draft exists');

    // ------------------------------------------------------------- deletes
    treject(fn () => tafsirAdminDeleteVersion($db, $owner, 'test-tafsir', '1.0.0'), 'قبل حذفه');
    tafsirAdminDeleteVersion($db, $owner, 'test-tafsir', '1.1.0');
    tcheck(tafsirVersion($db, 'test-tafsir', '1.1.0') === null, 'an unpublished version can be deleted');

    // ------------------------------------------------------------- permissions
    tcheck(allowedAction($owner, 'tafsir_publish', 'tafsir'), 'the owner can publish');
    tcheck(!allowedAction($editor, 'tafsir_publish', 'tafsir'), 'an editor cannot publish');
    tcheck(!allowedAction($editor, 'tafsir_upload', 'tafsir'), 'an editor cannot upload');
    tcheck(allowedAction(tuser('reviewer', 2), 'tafsir_upload', 'tafsir'), 'a reviewer can upload');
    tcheck(allowedAction($editor, 'tafsir_book_save', 'tafsir'), 'an editor can edit metadata');
    tcheck(!allowedAction($editor, 'tafsir_publish', 'daily'), 'a tafsir role check holds off the section too');

    // ------------------------------------------------------------- sanitizer
    $safe = tafsirSafeHtml('<p onclick="x()">نص <b>غامق</b><script>bad()</script></p>', 'rtl');
    tcheck(!str_contains($safe, '<script'), 'the sanitizer drops script');
    tcheck(!str_contains($safe, 'onclick'), 'the sanitizer drops event handlers');
    tcheck(str_contains($safe, '<b>غامق</b>'), 'the sanitizer keeps allowed markup');
    tcheck(str_contains($safe, 'نص'), 'the sanitizer keeps text');
    tcheck(str_contains(tafsirSafeHtml('<p>x</p>', 'ltr'), 'dir="ltr"'), 'direction is honoured');

    // ------------------------------------------------------------- plain text
    $plain = tafsirPlainText('<div><p>سطر <b>أول</b></p><p>سطر ثانٍ &amp; ثالث</p></div>');
    tcheck(str_contains($plain, 'سطر أول') && str_contains($plain, '&'), 'plain text keeps words and decodes entities');
    tcheck(!str_contains($plain, '<'), 'plain text has no tags');

    echo "tafsir tests: OK\n";
} finally {
    tafsirRemoveTree($root);
    tafsirRemoveTree($public);
    tafsirRemoveTree($work);
}
