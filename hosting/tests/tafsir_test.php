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

    $artifact = "$public/test-tafsir/1.0.0/" . tafsirArtifactName((string) $published['artifact_sha256']);
    tcheck(is_file($artifact), 'the gzip artifact is in the public folder');
    tcheck(preg_match('/tafsir-[0-9a-f]{12}\.db\.gz$/', $artifact) === 1,
        'the artifact name carries the content hash');
    tcheck(hash_file('sha256', $artifact) === $published['artifact_sha256'], 'the hash matches the file');
    $gunzipped = gzdecode((string) file_get_contents($artifact));
    tcheck($gunzipped !== false, 'the artifact decompresses');
    tcheck(hash('sha256', $gunzipped) === $published['source_db_sha256'],
        'the artifact is the untouched source');
    tcheck(substr_count($gunzipped, "\x00") >= 0 && substr($gunzipped, 0, 16) === "SQLite format 3\0",
        'the artifact is a SQLite database');

    // ------------------------------------------------------------- catalog text (MCP)
    // catalog_get_item includeText reads the published tafsir through the same
    // first-party read, with its version, source and licence.
    require_once __DIR__ . '/../admin/catalog-text.php';
    $previousRoot = getenv('MADAR_TAFSIR_ROOT');
    putenv('MADAR_TAFSIR_ROOT=' . $root);
    $catalogText = catalogItemText($db, ['contentType' => 'tafsir', 'originalId' => 'ar-tafsir-test-tafsir:2:255'], false);
    $direct = tafsirRead($db, 'test-tafsir', '2:255', $root);
    tcheck($direct !== null && $catalogText['text']['ar'] === $direct['text'], 'MCP returns the stored tafsir text');
    $bookSource = $catalogText['textSource']['books'][0];
    tcheck($bookSource['bookId'] === 'test-tafsir' && $bookSource['version'] === '1.0.0' && $bookSource['licence'] !== null,
        'MCP tafsir text carries the book, version and licence');
    tcheck(catalogItemText($db, ['contentType' => 'tafsir', 'originalId' => 'ar-tafsir-unknown-book:2:255'], false)['text'] === null,
        'an unknown tafsir work returns no text, never a guess');
    putenv($previousRoot === false ? 'MADAR_TAFSIR_ROOT' : 'MADAR_TAFSIR_ROOT=' . $previousRoot);

    $manifestPath = "$public/manifest.json";
    tcheck(is_file($manifestPath), 'the manifest is written');
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck($manifest['schema_version'] === TAFSIR_SCHEMA, 'manifest schema');
    tcheck(count($manifest['books']) === 1, 'only published books are listed');
    $entry = $manifest['books'][0];
    tcheck($entry['id'] === 'test-tafsir' && $entry['version'] === '1.0.0', 'manifest entry identity');
    tcheck($entry['artifact']['sha256'] === $published['artifact_sha256'], 'manifest carries the hash');
    tcheck(str_ends_with($entry['download_url'], '/test-tafsir/1.0.0/'
        . tafsirArtifactName((string) $published['artifact_sha256'])), 'download URL');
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
    // The website and the app parse exactly these keys from the feed.
    foreach (['book', 'ayah', 'group', 'from', 'to', 'ayahs', 'text', 'edited',
        'version', 'language', 'direction', 'name', 'author', 'source', 'source_url',
        'licence'] as $key) {
        tcheck(array_key_exists($key, $verse), 'the read response carries ' . $key);
    }
    tcheck(is_array($verse['name']) && array_key_exists('ar', $verse['name'])
        && array_key_exists('en', $verse['name']), 'the read response names the book in both languages');
    tcheck(is_array($verse['author']) && array_key_exists('ar', $verse['author']),
        'the read response names the author');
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
    // A draft edit is not public: the website and the app still read the
    // published snapshot until a publish writes a new one.
    $beforePublish = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($beforePublish['edited'] === false && str_contains($beforePublish['text'], '1:1'),
        'a draft edit is invisible to readers');
    tcheck(tafsirSearch($db, 'test-tafsir', 'معدّل')['total'] === 0,
        'a draft edit is invisible to search');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $edited = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($edited['edited'] === true && str_contains($edited['text'], 'معدّل'),
        'the reader applies the published owner edit');
    tcheck(tafsirSearch($db, 'test-tafsir', 'معدّل')['total'] > 0,
        'search reads the published edit, not the stored text');
    $headOnly = tafsirRead($db, 'test-tafsir', '1:2');
    tcheck(str_contains($headOnly['text'], 'معدّل'), 'a shared ayah sees the edited passage');
    tcheck(count($db->query('SELECT * FROM tafsir_edits')->fetchAll()) === 1, 'one edit row');
    treject(fn () => tafsirEditSave($db, $owner, 'test-tafsir', '1:1',
        '<script>alert(1)</script>'), 'غير مسموحة');
    tafsirEditSave($db, $owner, 'test-tafsir', '1:1', '<p>نص ثانٍ</p>', 'ثانٍ');
    tcheck((int) $db->query('SELECT COUNT(*) FROM tafsir_edits WHERE reverted_at IS NULL')->fetchColumn() === 1,
        'only one active edit per ayah');
    // Reverting is also a draft change until it is published.
    tafsirEditRevert($db, $owner, 'test-tafsir', '1:1');
    $stillPublished = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($stillPublished['edited'] === true, 'a draft revert does not change the published text');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $reverted = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($reverted['edited'] === false && str_contains($reverted['text'], '1:1'),
        'publishing the revert restores the original text');
    tcheck(count($db->query('SELECT * FROM tafsir_edits')->fetchAll()) === 2,
        'the edit history is kept after revert');

    // Re-publishing writes the overrides file only when an edit is active, and
    // never rewrites an existing artifact.
    $artifactBytes = (string) file_get_contents($artifact);
    tafsirEditSave($db, $owner, 'test-tafsir', '1:1', '<p>نص ثالث</p>', 'ثالث');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    tcheck((string) file_get_contents($artifact) === $artifactBytes,
        'republishing never rewrites the existing artifact bytes');
    $manifestAfterEdit = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    $overridesRel = (string) ($manifestAfterEdit['books'][0]['overrides']['path'] ?? '');
    tcheck(preg_match('#/edits-[0-9a-f]{12}\.json$#', $overridesRel) === 1,
        'the overrides file name carries its content hash');
    $overrides = $public . '/' . $overridesRel;
    tcheck(is_file($overrides), 'an active edit is published');
    $payload = json_decode((string) file_get_contents($overrides), true, 64, JSON_THROW_ON_ERROR);
    tcheck($payload['edits'][0]['ayah_key'] === '1:1', 'the overrides file names the ayah');
    tcheck($payload['base_sha256'] === $published['source_db_sha256'], 'the overrides file names its base');

    tafsirEditSave($db, $owner, 'test-tafsir', '1:1', '<p>نص رابع</p>', 'رابع');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $manifestAfterSecondEdit = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    $secondOverridesRel = (string) ($manifestAfterSecondEdit['books'][0]['overrides']['path'] ?? '');
    tcheck($secondOverridesRel !== $overridesRel,
        'a new edit set gets a new immutable file instead of rewriting the old one');
    tcheck(is_file($overrides), 'the earlier overrides file is kept');

    tafsirEditRevert($db, $owner, 'test-tafsir', '1:1');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $manifestAfterRevert = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    tcheck(($manifestAfterRevert['books'][0]['overrides'] ?? null) === null,
        'no overrides file is referenced when nothing is edited');

    // ------------------------- failed publish restores the served edit snapshot
    tafsirEditSave($db, $owner, 'test-tafsir', '1:1', '<p>نسخة ألف</p>', 'ألف');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $editA = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($editA['edited'] === true && str_contains($editA['text'], 'ألف'),
        'the first edit is published');
    tcheck(tafsirSearch($db, 'test-tafsir', 'ألف')['total'] > 0, 'search sees the first edit');
    $manifestA = (string) file_get_contents($manifestPath);
    $manifestDataA = json_decode($manifestA, true, 64, JSON_THROW_ON_ERROR);
    $overridesShaA = (string) ($manifestDataA['books'][0]['overrides']['sha256'] ?? '');
    tcheck($overridesShaA !== '', 'the manifest records the edit digest');
    $privateEdits = $root . '/builds/test-tafsir/1.0.0/edits.json';
    tcheck(hash_file('sha256', $privateEdits) === $overridesShaA,
        'the private snapshot matches the published digest');

    // A draft edit that fails to publish must leave the published edit A in
    // place, for both the website reader and search.
    tafsirEditSave($db, $owner, 'test-tafsir', '1:1', '<p>نسخة باء</p>', 'باء');
    treject(fn () => tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public,
        function (): void {
            throw new RuntimeException('injected manifest failure');
        }));
    $stillA = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($stillA['edited'] === true, 'the old edit is still published after a failed publish');
    tcheck(str_contains($stillA['text'], 'ألف') && !str_contains($stillA['text'], 'باء'),
        'the failed edit is not served by the reader');
    tcheck(tafsirSearch($db, 'test-tafsir', 'ألف')['total'] > 0,
        'search still finds the published edit after a failed publish');
    tcheck(tafsirSearch($db, 'test-tafsir', 'باء')['total'] === 0,
        'search never exposes the failed edit');
    tcheck((string) file_get_contents($manifestPath) === $manifestA,
        'the failed publish restores the old manifest');
    tcheck(hash_file('sha256', $privateEdits) === $overridesShaA,
        'the failed publish restores the old private edit snapshot');
    $privateMeta = json_decode((string) file_get_contents($root . '/builds/test-tafsir/1.0.0/metadata.json'),
        true, 64, JSON_THROW_ON_ERROR);
    tcheck($privateMeta['overrides']['sha256'] === $overridesShaA,
        'the restored metadata matches the restored snapshot');

    // The same for a draft removal of the edit: the published A stays.
    tafsirEditRevert($db, $owner, 'test-tafsir', '1:1');
    treject(fn () => tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public,
        function (): void {
            throw new RuntimeException('injected manifest failure');
        }));
    $stillA = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($stillA['edited'] === true && str_contains($stillA['text'], 'ألف'),
        'a failed removal keeps the published edit');
    tcheck(tafsirSearch($db, 'test-tafsir', 'ألف')['total'] > 0,
        'search keeps the published edit after a failed removal');
    // The successful publish of the removal drops it.
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);
    $removed = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($removed['edited'] === false, 'publishing the removal drops the edit');
    tcheck(tafsirSearch($db, 'test-tafsir', 'ألف')['total'] === 0,
        'search drops the edit after its removal is published');
    // A stale private file must be ignored when the published metadata says
    // the release has no overrides.
    file_put_contents($privateEdits, '{"edits":[{"ayah_key":"1:1","text":"<p>باء</p>"}]}');
    $stale = tafsirRead($db, 'test-tafsir', '1:1');
    tcheck($stale['edited'] === false && !str_contains($stale['text'], 'باء'),
        'a stale private snapshot is ignored after a published removal');
    tcheck(tafsirSearch($db, 'test-tafsir', 'باء')['total'] === 0,
        'search ignores a stale private snapshot');

    // ------------------------------------------------------- concurrency lock
    $lock = tafsirLock($root);
    try {
        treject(fn () => tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public),
            'قيد التنفيذ');
    } finally {
        tafsirUnlock($lock);
    }
    tcheck(tafsirVersion($db, 'test-tafsir', '1.0.0')['status'] === 'published',
        'a refused concurrent publish changes nothing');

    // ------------------------------------------- failed manifest write rollback
    $manifestBefore = (string) file_get_contents($manifestPath);
    $v1Before = tafsirVersion($db, 'test-tafsir', '1.0.0');
    $second = "$work/rollback.db";
    tsynthetic($second, 'rollback');
    tafsirImport($db, $editor, 'test-tafsir', '2.0.0', $second, null, '', $root);
    tafsirSetState($db, $editor, 'test-tafsir', '2.0.0', 'review');
    tcheck(tafsirVersion($db, 'test-tafsir', '2.0.0')['status'] === 'review', 'the new version is in review');
    // A failing manifest writer exercises the rollback path deterministically
    // on every platform.
    treject(fn () => tafsirPublish($db, $owner, 'test-tafsir', '2.0.0', $root, $public,
        function (): void {
            throw new RuntimeException('injected manifest failure');
        }));
    $v1After = tafsirVersion($db, 'test-tafsir', '1.0.0');
    tcheck(tafsirVersion($db, 'test-tafsir', '2.0.0')['status'] === 'review',
        'a failed publish restores the new version row');
    tcheck($v1After['status'] === 'published'
        && (int) $v1After['published_at'] === (int) $v1Before['published_at'],
        'a failed publish restores the previously published version, not just the target row');
    tcheck((string) file_get_contents($manifestPath) === $manifestBefore,
        'the previous manifest is restored byte for byte');
    tcheck(tafsirRead($db, 'test-tafsir', '1:1') !== null,
        'the previous version is still readable through the API after a failed publish');
    tcheck(is_file("$public/test-tafsir/1.0.0/metadata.json"),
        'the previous metadata is present after a failed publish');
    // The restored manifest is writable again, so the retry succeeds.
    tafsirPublish($db, $owner, 'test-tafsir', '2.0.0', $root, $public);
    tcheck(tafsirVersion($db, 'test-tafsir', '2.0.0')['status'] === 'published',
        'the retry publishes normally');
    // Publish 1.0.0 again for the remaining checks.
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);

    // A failure while republishing the same version must restore its own row.
    $sameBefore = tafsirVersion($db, 'test-tafsir', '1.0.0');
    $manifestSame = (string) file_get_contents($manifestPath);
    treject(fn () => tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public,
        function (): void {
            throw new RuntimeException('injected manifest failure');
        }));
    $sameAfter = tafsirVersion($db, 'test-tafsir', '1.0.0');
    tcheck($sameAfter['status'] === 'published'
        && (int) $sameAfter['published_at'] === (int) $sameBefore['published_at'],
        'a failed same-version republish keeps the published row');
    tcheck((string) file_get_contents($manifestPath) === $manifestSame,
        'a failed same-version republish restores the manifest');
    tafsirPublish($db, $owner, 'test-tafsir', '1.0.0', $root, $public);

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

    // ---------------------------------------------------- register a release
    $registerDb = tdb();
    $registerPublic = ttemp('public-register');
    $release = ttemp('release');
    $releaseDb = "$work/release.db";
    tsynthetic($releaseDb, 'release');
    $releaseData = "$release/public_html/tafsir-data";
    $releaseTarget = "$releaseData/bundle-book/9.0.0";
    mkdir($releaseTarget, 0777, true);
    $rawDb = (string) file_get_contents($releaseDb);
    $compressed = gzencode($rawDb);
    $artifactSha = hash('sha256', $compressed);
    $artifactName = 'tafsir-' . substr($artifactSha, 0, 12) . '.db.gz';
    file_put_contents("$releaseTarget/$artifactName", $compressed);
    $releaseMeta = [
        'schema_version' => TAFSIR_SCHEMA,
        'dataset_version' => '1.0.0',
        'id' => 'bundle-book',
        'name_ar' => 'تفسير الحزمة',
        'name_en' => 'Bundle Tafsir',
        'author_ar' => 'مؤلف',
        'author_en' => 'Author',
        'language' => 'ar',
        'source' => 'QUL',
        'source_url' => 'https://qul.tarteel.ai/resources/tafsir/22',
        'licence' => 'test licence',
        'artifact' => ['path' => "bundle-book/9.0.0/$artifactName", 'sha256' => $artifactSha],
    ];
    file_put_contents("$releaseTarget/metadata.json", json_encode($releaseMeta, JSON_UNESCAPED_UNICODE));
    $releaseManifest = [
        'schema_version' => TAFSIR_SCHEMA,
        'dataset_version' => '1.0.0',
        'books' => [[
            'id' => 'bundle-book',
            'name_ar' => 'تفسير الحزمة',
            'name_en' => 'Bundle Tafsir',
            'author_ar' => 'مؤلف',
            'author_en' => 'Author',
            'language' => 'ar',
            'direction' => 'rtl',
            'version' => '9.0.0',
            'metadata_path' => 'bundle-book/9.0.0/metadata.json',
            'artifact' => [
                'path' => "bundle-book/9.0.0/$artifactName",
                'compression' => 'gzip',
                'bytes' => strlen($compressed),
                'sha256' => $artifactSha,
                'uncompressed_bytes' => strlen($rawDb),
                'uncompressed_sha256' => hash('sha256', $rawDb),
            ],
            'order' => 9,
        ]],
    ];
    file_put_contents("$releaseData/manifest.json", json_encode($releaseManifest, JSON_UNESCAPED_UNICODE));

    // Hostinger's CLI umask is 077; the public tree must still be readable.
    $savedUmask = umask(0077);
    $registered = tafsirRegisterRelease($registerDb, $owner, $release, $root, $registerPublic);
    tcheck(count($registered) === 1 && $registered[0]['error'] === null,
        'a built release is registered: ' . json_encode($registered, JSON_UNESCAPED_UNICODE));
    tcheck(tafsirBook($registerDb, 'bundle-book') !== null, 'registration creates the book record');
    $bundleRow = tafsirVersion($registerDb, 'bundle-book', '9.0.0');
    tcheck($bundleRow !== null && $bundleRow['status'] === 'published',
        'registration publishes the version');
    tcheck(is_file($root . '/builds/bundle-book/9.0.0/read.db'),
        'registration creates the private read.db');
    tcheck(tafsirRead($registerDb, 'bundle-book', '1:1') !== null,
        'the registered book is readable through the site API');
    $registerManifestPath = "$registerPublic/manifest.json";
    $manifestRegistered = json_decode((string) file_get_contents($registerManifestPath), true, 64, JSON_THROW_ON_ERROR);
    $registeredIds = array_column($manifestRegistered['books'], 'id');
    tcheck($registeredIds === ['bundle-book'],
        'the registration manifest lists exactly the registered book');
    $registeredEntry = $manifestRegistered['books'][0];
    tcheck(is_file($registerPublic . '/' . $registeredEntry['artifact']['path']),
        'the registered artifact is in the public tree at the manifest path');
    if (DIRECTORY_SEPARATOR === '/') {
        $bookDir = dirname($registerPublic . '/' . $registeredEntry['artifact']['path']);
        tcheck((fileperms($registerPublic) & 0777) === 0755
            && (fileperms($bookDir) & 0777) === 0755,
            'the public release folders are world-readable despite a 077 umask');
    }
    umask($savedUmask);

    // The generated release metadata has no version; when a version is present
    // it must still match the manifest row.
    $releaseMeta['version'] = '8.0.0';
    file_put_contents("$releaseTarget/metadata.json", json_encode($releaseMeta, JSON_UNESCAPED_UNICODE));
    $mismatched = tafsirRegisterRelease($registerDb, $owner, $release, $root, $registerPublic);
    tcheck(($mismatched[0]['error'] ?? null) !== null,
        'metadata naming a different version is refused');
    unset($releaseMeta['version']);
    file_put_contents("$releaseTarget/metadata.json", json_encode($releaseMeta, JSON_UNESCAPED_UNICODE));

    // A tampered artifact is refused before it reaches the database.
    $tampered = ttemp('release-tampered');
    $tamperedData = "$tampered/public_html/tafsir-data";
    mkdir($tamperedData . '/bundle-book/9.1.0', 0777, true);
    copy("$releaseTarget/$artifactName", "$tamperedData/bundle-book/9.1.0/$artifactName");
    file_put_contents("$tamperedData/bundle-book/9.1.0/$artifactName", 'broken', FILE_APPEND);
    $tamperedManifest = $releaseManifest;
    $tamperedManifest['books'][0]['version'] = '9.1.0';
    $tamperedManifest['books'][0]['artifact']['path'] = "bundle-book/9.1.0/$artifactName";
    file_put_contents("$tamperedData/manifest.json", json_encode($tamperedManifest, JSON_UNESCAPED_UNICODE));
    $tamperedResult = tafsirRegisterRelease($registerDb, $owner, $tampered, $root, $registerPublic);
    tcheck(($tamperedResult[0]['error'] ?? null) !== null, 'a tampered artifact is refused');
    tcheck(tafsirVersion($registerDb, 'bundle-book', '9.1.0') === null,
        'nothing is recorded for a tampered release');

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
