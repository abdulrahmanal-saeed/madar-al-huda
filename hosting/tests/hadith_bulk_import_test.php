<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * hosting/hadith-bulk-import.php (command line only) on a small invented pack and a temporary database:
 * it needs a backup, a rehearsal of THIS pack and the owner's name before it saves; it saves drafts only; a changed file is refused;
 * it never touches the live database during a rehearsal; a second import changes nothing; sources must be registered by the owner first.
 */
$dir = sys_get_temp_dir() . '/bulk-test-' . bin2hex(random_bytes(4));
mkdir($dir . '/pack/files/001-bulk-book', 0700, true);
register_shutdown_function(static function () use ($dir): void { exec('rm -rf ' . escapeshellarg($dir)); });
$dbPath = $dir . '/library.sqlite3';
$db = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hadithMigrate($db);

$items = [['kind' => 'book', 'operation' => 'upsert', 'record' => hbook('bulk-book', ['expectedCount' => 3])],
          ['kind' => 'chapter', 'operation' => 'upsert', 'record' => ['id' => 'bulk-book-k1', 'bookId' => 'bulk-book', 'title' => ['ar' => 'باب', 'en' => 'K'], 'sortOrder' => 1]]];
for ($i = 1; $i <= 3; $i++) {
    $items[] = ['kind' => 'hadith', 'operation' => 'upsert', 'record' => hhadith('mh:bulk-book-' . $i, ['sources' => ['text' => 'bulk-src', 'translation' => 'bulk-src', 'explanation' => null],
        'text' => ['ar' => 'نص اختبار الاستيراد رقم ' . $i, 'en' => 'Bulk ' . $i], 'entries' => [['bookId' => 'bulk-book', 'chapterId' => 'bulk-book-k1', 'number' => (string) $i, 'order' => $i, 'edition' => '']]])];
}
$file = $dir . '/pack/files/001-bulk-book/bulk-book.import.001.json';
file_put_contents($file, json_encode(['schemaVersion' => 1, 'items' => $items], JSON_UNESCAPED_UNICODE));
$plan = ['format' => 1, 'files' => [['order' => 1, 'book' => 'bulk-book', 'path' => 'files/001-bulk-book/bulk-book.import.001.json', 'sha256' => hash_file('sha256', $file), 'items' => 5, 'kinds' => []]],
         'sources' => ['bulk-src' => ['redistribution' => 'allowed', 'modification' => 'forbidden', 'version' => '1']],
         'expected' => ['hadithRecords' => 3, 'books' => ['bulk-book' => ['appearances' => 3, 'chapters' => 1]]]];
file_put_contents($dir . '/pack/plan.json', json_encode($plan));

$run = static function (string ...$args) use ($dbPath): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../hadith-bulk-import.php') . ' ' . implode(' ', array_map('escapeshellarg', $args))
        . ' --db ' . escapeshellarg($dbPath) . ' --admin ' . escapeshellarg(__DIR__ . '/../admin') . ' 2>&1';
    exec($cmd, $out, $code);
    return ['code' => $code, 'out' => implode("\n", $out)];
};
$pack = ['--pack', $dir . '/pack'];

// Sources are the owner's to register: without them the tool says so and stops.
$r = $run('sources', '--pack', $dir . '/pack');
hcheck($r['code'] === 1 && str_contains($r['out'], 'not registered'), 'an unregistered source is reported');
hadithSave($db, 'source', hsource('bulk-src', 'allowed', 'forbidden'), 0, 'owner:dashboard');
hcheck($run('sources', '--pack', $dir . '/pack')['code'] === 0, 'registered sources with the expected rights pass');
hadithSave($db, 'source', hsource('bulk-src', 'allowed', 'allowed'), (int) hadithItem($db, 'source', 'bulk-src')['revision'], 'owner:dashboard');
hcheck($run('sources', '--pack', $dir . '/pack')['code'] === 1, 'a source whose rights differ from the pack is reported');
hadithSave($db, 'source', hsource('bulk-src', 'allowed', 'forbidden'), (int) hadithItem($db, 'source', 'bulk-src')['revision'], 'owner:dashboard');

$r = $run('check');
hcheck($r['code'] === 0 && str_contains($r['out'], '"integrity": "ok"'), 'check reports integrity');

// A rehearsal works on a copy.
$before = hash_file('sha256', $dbPath);
$r = $run('rehearse', '--pack', $dir . '/pack', '--report', $dir . '/rehearsal.json');
hcheck($r['code'] === 0, 'the rehearsal passes: ' . substr($r['out'], 0, 400));
$report = json_decode((string) file_get_contents($dir . '/rehearsal.json'), true);
hcheck($report['ok'] && $report['secondPassUnchanged'] && $report['after']['hadithRecords'] === 3 && $report['liveDatabaseTouched'] === false, 'it imports, finds the counts and a second pass changes nothing');
hcheck((int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith'")->fetchColumn() === 0, 'and the live database has no hadith yet');

// Commit needs the owner's name, a verified backup and a rehearsal of this pack.
hcheck(str_contains($run('commit', '--pack', $dir . '/pack')['out'], 'approved-by'), 'no commit without the owner\'s name');
$b = $run('backup', '--backup-dir', $dir . '/backups');
hcheck($b['code'] === 0, 'backup: ' . substr($b['out'], 0, 200));
$backup = json_decode($b['out'], true)['backup'];
hcheck(str_contains($run('commit', '--pack', $dir . '/pack', '--approved-by', 'Owner', '--rehearsal', $dir . '/rehearsal.json')['out'], '--backup'), 'no commit without a backup');
$noRehearsal = $run('commit', '--pack', $dir . '/pack', '--approved-by', 'Owner', '--backup', $backup)['out'];
hcheck(str_contains($noRehearsal, 'rehearsal'), 'no commit without a rehearsal: ' . $noRehearsal);
file_put_contents($backup, 'damaged');
hcheck(str_contains($run('commit', '--pack', $dir . '/pack', '--approved-by', 'Owner', '--backup', $backup, '--rehearsal', $dir . '/rehearsal.json')['out'], 'SHA-256'), 'a damaged backup is refused');
$b = $run('backup', '--backup-dir', $dir . '/backups2');
$backup = json_decode($b['out'], true)['backup'];

// A changed import file is refused, before anything is saved.
file_put_contents($file, file_get_contents($file) . ' ');
hcheck(str_contains($run('rehearse', '--pack', $dir . '/pack')['out'], 'SHA-256 mismatch'), 'a changed import file is refused');
file_put_contents($file, rtrim(file_get_contents($file)));
hcheck($run('rehearse', '--pack', $dir . '/pack')['code'] === 0, 'and the original passes again');

$r = $run('commit', '--pack', $dir . '/pack', '--approved-by', 'Owner', '--backup', $backup, '--rehearsal', $dir . '/rehearsal.json', '--report', $dir . '/commit.json');
hcheck($r['code'] === 0, 'commit: ' . substr($r['out'], 0, 600));
$commit = json_decode((string) file_get_contents($dir . '/commit.json'), true);
hcheck($commit['ok'] && $commit['savedAs'] === 'drafts' && $commit['after']['published'] === 0 && $commit['after']['notDraft'] === 0, 'saved as drafts only, nothing published');
hcheck(hadithItem($db, 'hadith', 'mh:bulk-book-1')['status'] === 'draft' && str_starts_with((string) hadithItem($db, 'hadith', 'mh:bulk-book-1')['updated_by'], 'owner-cli:Owner'), 'each draft names the owner who approved it');
$v = $run('verify', '--pack', $dir . '/pack');
hcheck($v['code'] === 0 && str_contains($v['out'], '"created": 0'), 'verify: counts match and a second import changes nothing');
hcheck($run('commit', '--pack', $dir . '/pack', '--approved-by', 'Owner', '--backup', $backup, '--rehearsal', $dir . '/rehearsal.json')['code'] === 0, 'importing again is harmless');
hcheck((int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith'")->fetchColumn() === 3, 'still three hadiths: nothing duplicated');

// A book that is not in the plan, or Hisn al-Muslim, fails the verification.
hadithSave($db, 'book', hbook('hisn-al-muslim'), 0, 'x');
$db->exec("INSERT INTO hadith_entry_index(book_id, edition, number, stable_id) VALUES ('hisn-al-muslim', '', '1', 'mh:bulk-book-1')");
hcheck(str_contains($run('verify', '--pack', $dir . '/pack')['out'], 'Hisn al-Muslim must not be imported'), 'Hisn al-Muslim is flagged if it ever appears');
echo "hadith_bulk_import_test passed\n";
