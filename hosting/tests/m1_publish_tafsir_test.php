<?php
declare(strict_types=1);

/* M4-09, tafsir: the database, the private builds and the served files move together, only after a confirmed preview. Synthetic text. */
require_once __DIR__ . '/m1_publish_support.php';
require_once __DIR__ . '/../admin/content.php';
require_once __DIR__ . '/../admin/tafsir-admin.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/account.php';
require_once __DIR__ . '/../admin/review-selection.php';

/** Writes a complete synthetic source database (same shape as in tafsir_test.php). */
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
putenv('MADAR_TAFSIR_ROOT=' . $root);
putenv('MADAR_TAFSIR_PUBLIC_ROOT=' . $public);
$_SESSION = ['csrf' => 'x', 'user' => 1];
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$second = ['id' => 5, 'role' => 'owner', 'username' => 'second'];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
tafsirMigrate($db);
$tree = static function (string $dir): array {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $path = str_replace('\\', '/', substr($f->getPathname(), strlen($dir)));
        $out[$path] = hash_file('sha256', $f->getPathname());
    }
    ksort($out);
    return $out;
};
$served = static fn (): array => array_diff_key((is_file("$public/manifest.json") ? json_decode((string) file_get_contents("$public/manifest.json"), true) : null) ?? ['books' => []], ['generated_at' => 1]);
$live = static fn (): array => [$served(), $db->query("SELECT book_id, version FROM tafsir_versions WHERE status = 'published' ORDER BY 1")->fetchAll()];
// Everything persistent: rows, served files, and the private builds. Files a failed run built under a new name are allowed
// to stay only when nothing points at them, so they are not part of "the world"; the served manifest and metadata are.
$world = static fn (): array => [$db->query('SELECT * FROM tafsir_versions ORDER BY 1, 2')->fetchAll(), $db->query('SELECT * FROM tafsir_books ORDER BY 1')->fetchAll(), $served(),
    array_filter($tree($public), static fn (string $p): bool => str_ends_with($p, '.json'), ARRAY_FILTER_USE_KEY)];
$act = static fn (string $action): Closure => static fn (): string => tafsirAdminChange($db, $owner, $action);
$other = static fn (string $action): Closure => static fn (): string => tafsirAdminChange($db, $second, $action);

$book = ['book_id' => 'test-tafsir', 'name' => 'تفسير تجريبي', 'name_en' => 'Test', 'author' => 'مؤلف', 'author_en' => 'A', 'language' => 'ar', 'description' => 'و', 'description_en' => 'd', 'source' => 's',
    'source_url' => 'https://example.test/', 'licence' => 'l', 'sort_order' => '1', 'enabled' => '1'];
$_POST = $book;
$act('tafsir_book_save')();   // nothing is published yet: readers see no difference, so no confirmation is asked
g($live()[0]['books'] === [], 'a book record alone reaches nobody');
foreach (['1.0.0' => 'أ', '2.0.0' => 'ب'] as $version => $text) {
    tsynthetic("$work/$version.db", $text);
    tafsirImport($db, $owner, 'test-tafsir', $version, "$work/$version.db", null, '', $root);
    tafsirSetState($db, $owner, 'test-tafsir', $version, 'review');
}
$before = $tree($root);
$preview = gDomain($db, 'tafsir publish', ['book_id' => 'test-tafsir', 'version' => '1.0.0', 'confirmed' => 'yes'], $act('tafsir_publish'), $live, $world, $other('tafsir_publish'));
g($preview['counts']['starts'] === 1 && !is_dir("$root/staging") || (glob("$root/staging/*") ?: []) === [], 'tafsir: the trial folder is gone');
g(tafsirRead($db, 'test-tafsir', '1:1') !== null, 'tafsir: published and readable');
// Replacing the published version, and going back to the first one: each is its own confirmation.
gDomain($db, 'tafsir new version', ['book_id' => 'test-tafsir', 'version' => '2.0.0', 'confirmed' => 'yes'], $act('tafsir_publish'), $live, $world, $other('tafsir_publish'));
// The book's name is what readers see in the list, so changing it on a published book is live.
gDomain($db, 'tafsir book details', ['name' => 'اسم جديد'] + $book, $act('tafsir_book_save'), $live, $world, $other('tafsir_book_save'));
// A failure while the served file is written (the folder of the manifest refuses it): rows and files stay as they were.
$_POST = $post = ['book_id' => 'test-tafsir'];
$preview = m1gPreview($post, $act('tafsir_unpublish'));
$db->exec("CREATE TRIGGER g_event BEFORE INSERT ON tafsir_events WHEN NEW.action = 'tafsir_unpublish' BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
$was = [$live(), $world()];
gNo(function () use ($post, $preview, $act): void { $_POST = m1gFields($post, $preview); $act('tafsir_unpublish')(); }, '', 'tafsir: a failure after the manifest was written');
g([$live(), $world()] === $was, 'tafsir: the manifest on the disk was put back too');
$db->exec('DROP TRIGGER g_event');
$preview = gDomain($db, 'tafsir withdraw', $post, $act('tafsir_unpublish'), $live, $world, $other('tafsir_unpublish'));
g($preview['counts']['stops'] === 1 && $served()['books'] === [], 'tafsir: withdrawn from the served list');

// ---- The SSH command ------------------------------------------------------------------------------------------------------
// It runs from a copy of the admin folder, so its database and private folder are the copy's own.
$site = ttemp('site');
mkdir("$site/public_html/admin", 0700, true);
foreach (glob(dirname(__DIR__) . '/admin/*.php') as $file) if (!in_array(basename($file), ['setup-config.php', 'seed.php'], true)) copy($file, "$site/public_html/admin/" . basename($file));
$cliPublic = "$site/served";
mkdir($cliPublic);
$release = "$site/release/public_html/tafsir-data";
mkdir("$release/bundle-book/9.0.0", 0777, true);
tsynthetic("$work/release.db", 'release');
$raw = (string) file_get_contents("$work/release.db");
$zipped = (string) gzencode($raw);
$sha = hash('sha256', $zipped);
$name = 'tafsir-' . substr($sha, 0, 12) . '.db.gz';
file_put_contents("$release/bundle-book/9.0.0/$name", $zipped);
$meta = ['id' => 'bundle-book', 'name_ar' => 'تفسير الحزمة', 'name_en' => 'Bundle', 'author_ar' => 'مؤلف', 'author_en' => 'Author', 'language' => 'ar'];
file_put_contents("$release/bundle-book/9.0.0/metadata.json", json_encode(['schema_version' => TAFSIR_SCHEMA, 'dataset_version' => '1.0.0'] + $meta
    + ['source' => 's', 'source_url' => 'https://example.test/', 'licence' => 'l', 'artifact' => ['path' => "bundle-book/9.0.0/$name", 'sha256' => $sha]], JSON_UNESCAPED_UNICODE));
file_put_contents("$release/manifest.json", json_encode(['schema_version' => TAFSIR_SCHEMA, 'dataset_version' => '1.0.0', 'books' => [$meta + ['direction' => 'rtl', 'version' => '9.0.0', 'metadata_path' => 'bundle-book/9.0.0/metadata.json',
    'artifact' => ['path' => "bundle-book/9.0.0/$name", 'compression' => 'gzip', 'bytes' => strlen($zipped), 'sha256' => $sha, 'uncompressed_bytes' => strlen($raw), 'uncompressed_sha256' => hash('sha256', $raw)], 'order' => 9]]], JSON_UNESCAPED_UNICODE));
$cli = static function (string ...$more) use ($site, $cliPublic): array {
    $process = proc_open([PHP_BINARY, "$site/public_html/admin/tafsir-register-cli.php", "--release=$site/release", "--public=$cliPublic", "--storage=$site/private", ...$more], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_diff_key(getenv(), ['MADAR_TAFSIR_ROOT' => 1, 'MADAR_TAFSIR_PUBLIC_ROOT' => 1]));
    $text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($process), $text];
};
mkdir("$site/private", 0700);
[$exit, $text] = $cli();
g($exit === 0 && str_contains($text, 'WOULD PUBLISH bundle-book 9.0.0 (now: not published)') && $tree($cliPublic) === [], 'command: without a code it only says what it would publish: ' . $text);
g(preg_match('/--confirm=([a-f0-9]{16})/', $text, $code) === 1, 'command: it prints the code');
[$exit, $text] = $cli('--confirm=0000000000000000');
g($exit === 1 && str_contains($text, 'nothing was changed') && $tree($cliPublic) === [], 'command: a wrong code is refused');
[$exit, $text] = $cli("--confirm={$code[1]}");
g($exit === 0 && str_contains($text, 'OK   bundle-book 9.0.0') && is_file("$cliPublic/manifest.json"), 'command: the right code publishes: ' . $text);
$after = $tree($cliPublic);
[$exit] = $cli("--confirm={$code[1]}");
g($exit === 1 && $tree($cliPublic) === $after, 'command: the same code does not work once what is published has changed');

$wipe = static function (string $path) use (&$wipe): void { foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $f) is_dir("$path/$f") ? $wipe("$path/$f") : unlink("$path/$f"); @rmdir($path); };
$db = null;
gc_collect_cycles();
foreach ([$root, $public, $work, $site] as $dir) $wipe($dir);
echo 'M1 publish gate, tafsir: ' . gCount() . " checks passed\n";
