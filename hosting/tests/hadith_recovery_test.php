<?php
declare(strict_types=1);
// Production safety: a consistent SQLite backup with verification, and an idempotent recovery of everything derived (the published index and the
// package membership tables) — including when the tables were dropped while migration 4 stays recorded. Synthetic data only.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-feed.php';
require_once __DIR__ . '/../tools/library-backup.php';

/** A small published library with a built package, on any connection. */
function recoveryFixture(PDO $db): void
{
    $reviewer = huser('reviewer');
    hadithSave($db, 'source', hsource('test-source', 'allowed', 'allowed'), 0, 'user:1');
    hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);
    hpublish($db, 'book', hbook('rec-book', ['expectedCount' => 3]));
    foreach ([1, 2, 3] as $n) {
        hpublish($db, 'hadith', hhadith("mh:rec-$n", ['title' => ['ar' => "عنوان $n", 'en' => "Title $n"], 'text' => ['ar' => "نص $n", 'en' => "Text $n"],
            'entries' => [['bookId' => 'rec-book', 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]));
    }
    $rel = ['sourceHadithId' => 'mh:rec-1', 'targetType' => 'hadith', 'targetId' => 'mh:rec-2', 'relationType' => 'related_narration', 'description' => ['ar' => 'وصف', 'en' => 'D'],
        'evidence' => [['sourceId' => 'test-source', 'reference' => 'Ref', 'note' => ['ar' => '', 'en' => '']]]];
    $rel['id'] = hadithRelationshipId('mh:rec-1', 'hadith', 'mh:rec-2', 'related_narration');
    hpublish($db, 'relationship', $rel);
    hadithBuildPackages($db, $reviewer);
}

/** What users would see, in one comparable value. */
function recoverySnapshot(PDO $db): string
{
    $version = hadithManifest($db)['packages'][0]['version'] ?? '';
    return hadithJson([hadithFeedBooks($db), hadithFeedEntries($db, 'rec-book', null, 0, 50), hadithFeedRecord($db, 'mh:rec-1'), hadithFeedSearch($db, 'Text', null, 0, 20),
        hadithFeedPosition($db, 'rec-book', 'mh:rec-3', null), hadithManifest($db), hadithPackageRow($db, 'rec-book', $version) !== null]);
}
function sourceOfTruth(PDO $db): string
{
    return hash('sha256', json_encode([$db->query('SELECT * FROM hadith_items ORDER BY kind, id')->fetchAll(), $db->query('SELECT * FROM hadith_revisions ORDER BY kind, id, revision')->fetchAll(),
        $db->query('SELECT id, version, sha256, bytes, hex(body) AS body FROM hadith_packages ORDER BY id, version')->fetchAll()]));
}

// 1. Index recovery: the derived tables dropped while migration 4 is still recorded as applied.
$db = hdb();
recoveryFixture($db);
$baseline = recoverySnapshot($db);
hcheck((int) $db->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 4')->fetchColumn() === 1, 'migration 4 is recorded');
$truth = sourceOfTruth($db);
foreach (['hadith_published_index', 'hadith_published_entries', 'hadith_feed_meta'] as $table) $db->exec('DROP TABLE ' . $table);
hcheck((int) $db->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 4')->fetchColumn() === 1, '...and still is after the drop');
hcheck(recoverySnapshot($db) === $baseline, 'with the index tables dropped, the next read recreates and refills them: the feeds answer exactly as before');
hcheck((int) $db->query('SELECT COUNT(*) FROM hadith_published_index WHERE eligible = 1')->fetchColumn() === 3, 'every published hadith is indexed and eligible again');
foreach (['hadith_package_members', 'hadith_package_relationships'] as $table) $db->exec('DROP TABLE ' . $table);
hcheck(recoverySnapshot($db) === $baseline, 'with the package membership tables dropped too, packages are judged from their stored files again: same answers');
hcheck((int) $db->query('SELECT COUNT(*) FROM hadith_package_members')->fetchColumn() === 3 && (int) $db->query('SELECT COUNT(*) FROM hadith_package_relationships')->fetchColumn() === 1, 'members and embedded relationships are back');
hcheck(sourceOfTruth($db) === $truth, 'no hadith, revision, review, source or package file was touched');

// 2. The explicit recovery procedure is idempotent and finishes half-done states.
$first = hadithRebuildDerived($db);
$second = hadithRebuildDerived($db);
hcheck($first === $second && $first === ['index' => 3, 'members' => 3, 'relationships' => 1], 'running it twice gives the same result: ' . json_encode($first));
hcheck(recoverySnapshot($db) === $baseline && sourceOfTruth($db) === $truth, 'and the answers and the records are unchanged');
$db->exec('DELETE FROM hadith_published_index');            // half-finished: rows gone, entries still there
$db->exec("DELETE FROM hadith_feed_meta");
$db->exec('DROP TABLE hadith_package_relationships');       // another table gone
hcheck(hadithRebuildDerived($db) === $first && recoverySnapshot($db) === $baseline, 'a half-finished state is completed by the next run');
// A rights change made while the index is being rebuilt is still honoured.
$rev = (int) hadithItem($db, 'source', 'test-source')['revision'];
hadithSave($db, 'source', hsource('test-source', 'restricted', 'allowed'), $rev, 'user:1');
hadithRebuildDerived($db);
hcheck(hadithFeedBooks($db)['books'] === [] && hadithManifest($db)['packages'] === [] && hadithManifest($db)['withdrawn'][0]['reason'] === 'rights_changed', 'a rebuilt index applies the current rights');

// 3. The same through the command-line tool, on a real file.
$file = tempnam(sys_get_temp_dir(), 'rec');
$fileDb = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hadithMigrate($fileDb);
recoveryFixture($fileDb);
$fileBaseline = recoverySnapshot($fileDb);
foreach (['hadith_published_index', 'hadith_published_entries', 'hadith_feed_meta', 'hadith_package_members', 'hadith_package_relationships'] as $table) $fileDb->exec('DROP TABLE ' . $table);
unset($fileDb);
$run = static function () use ($file): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../tools/hadith-rebuild-derived.php') . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
[$code, $out] = $run();
hcheck($code === 0 && trim($out) === '{"index":3,"members":3,"relationships":1}', 'the tool rebuilds and reports counts: ' . $out);
[$code, $out2] = $run();
hcheck($code === 0 && $out2 === $out, 'and is idempotent when run again');
$check = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hcheck(recoverySnapshot($check) === $fileBaseline, 'the file database answers as before the drop');
unset($check);

// 4. Backup: consistent, verified, refuses to overwrite.
$live = $file;
$backup = $file . '.backup';
$wal = new PDO('sqlite:' . $live, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$wal->exec('PRAGMA journal_mode = WAL');
$result = libraryBackup($live, $backup);
hcheck($result['ok'] && $result['integrity'] === 'ok' && !$result['concurrentWrites'], 'the backup is intact and its counts equal the live counts: ' . implode('; ', $result['problems']));
hcheck($result['tables']['hadith_items']['backup'] === (int) $wal->query('SELECT COUNT(*) FROM hadith_items')->fetchColumn() && $result['tables']['hadith_packages']['backup'] === 1, 'row counts are reported per table');
$restored = new PDO('sqlite:' . $backup, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hcheck(recoverySnapshot($restored) === $fileBaseline, 'a restored backup serves exactly what the live database served');
unset($restored);
hreject(fn () => libraryBackup($live, $backup), 'overwrite');
hreject(fn () => libraryBackup($live, $live), 'overwrite');
hreject(fn () => libraryBackup($file . '.missing', $file . '.other'), 'does not exist');

// A writer holding an UNCOMMITTED transaction (and a committed row in the WAL) while the backup runs: the backup holds exactly the committed state.
$writer = new PDO('sqlite:' . $live, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$writer->exec('PRAGMA busy_timeout = 5000');
$writer->exec("INSERT INTO hadith_events(kind, item_id, revision, event, actor, note, at) VALUES ('hadith', 'mh:rec-1', 1, 'committed_marker', 'test', '', 1)");
$writer->exec('BEGIN');
$writer->exec("INSERT INTO hadith_events(kind, item_id, revision, event, actor, note, at) VALUES ('hadith', 'mh:rec-1', 1, 'uncommitted_marker', 'test', '', 1)");
$backup2 = $file . '.backup2';
$mid = libraryBackup($live, $backup2);
$writer->exec('ROLLBACK');
$copy = new PDO('sqlite:' . $backup2, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hcheck($mid['ok'] && (int) $copy->query("SELECT COUNT(*) FROM hadith_events WHERE event = 'committed_marker'")->fetchColumn() === 1
    && (int) $copy->query("SELECT COUNT(*) FROM hadith_events WHERE event = 'uncommitted_marker'")->fetchColumn() === 0, 'the backup holds what was committed, never a half-written transaction');
unset($copy, $writer, $wal);

// The command-line tool: exit code 0 and a verified report; refuses to overwrite with a non-zero code.
$cli = static function (string ...$args): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../tools/library-backup.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
$backup3 = $file . '.backup3';
[$code, $out] = $cli($live, $backup3);
hcheck($code === 0 && str_contains($out, 'integrity_check: ok') && str_contains($out, 'backup OK') && str_contains($out, 'hadith_items'), 'the tool verifies and exits 0');
[$code, $out] = $cli($live, $backup3);
hcheck($code !== 0 && str_contains($out, 'overwrite'), 'and refuses to overwrite an existing backup');
foreach ([$file, $backup, $backup2, $backup3, $file . '-wal', $file . '-shm'] as $path) @unlink($path);

echo "hadith recovery checks passed\n";
