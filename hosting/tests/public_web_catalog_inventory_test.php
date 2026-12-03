<?php
declare(strict_types=1);

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$tool = __DIR__ . '/../tools/catalog-approval-inventory.php';
$dbFile = tempnam(sys_get_temp_dir(), 'madar-inventory-');
$mapFile = tempnam(sys_get_temp_dir(), 'madar-names-map-');
if ($dbFile === false || $mapFile === false) {
    throw new RuntimeException('Could not create inventory fixture');
}
try {
    $db = new PDO('sqlite:' . $dbFile);
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, published TEXT, draft TEXT NOT NULL)');
    $record = static fn (string $id): array => [
        'id' => $id,
        'title' => ['ar' => 'عنوان تجريبي'],
        'wording' => ['ar' => 'نص تجريبي خاص بصيغة الاختبار'],
        'source' => ['ar' => 'مصدر تجريبي'],
    ];
    $name = [
        'id' => 'fixture-name',
        'title' => ['ar' => 'اسم تجريبي', 'en' => 'Fixture name'],
        'body' => ['ar' => 'معنى تجريبي', 'en' => 'Fixture meaning'],
        'evidence' => ['ar' => 'مرجع تجريبي', 'en' => 'Fixture citation'],
    ];
    $stale = array_replace($name, ['id' => 'stale-name', 'evidence' => ['ar' => 'مرجع تجريبي', 'en' => 'Changed']]);
    $snapshot = static fn (string $id): string => json_encode([
        'adhkar' => ['daily' => ['entries' => [$record($id)]]],
        'library' => ['names' => [$name, $stale]],
    ], JSON_THROW_ON_ERROR);
    $insert = $db->prepare('INSERT INTO library (id, published, draft) VALUES (1, ?, ?)');
    $insert->execute([$snapshot('published-test'), $snapshot('private-draft-test')]);
    unset($insert, $db);

    $evidenceHash = hash('sha256', json_encode(
        array_values($name['evidence']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ));
    $reference = ['sourceUrl' => 'https://example.org/reference', 'evidenceSha256' => $evidenceHash];
    file_put_contents($mapFile, json_encode([
        'kind' => 'madar-names-source-mapping',
        'schemaVersion' => 1,
        'entries' => [['id' => $name['id']] + $reference, ['id' => $stale['id']] + $reference],
    ], JSON_THROW_ON_ERROR));
    $command = [PHP_BINARY, $tool, '--library-db=' . $dbFile, '--names-source-map=' . $mapFile];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start inventory CLI');
    }
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $errors === '', 'Inventory CLI failed');
    $inventory = json_decode($output, true, 64, JSON_THROW_ON_ERROR);
    verify($inventory['kind'] === 'madar-catalog-review-candidates', 'Unclear inventory purpose');
    verify($inventory['counts'] === ['quran' => 114, 'adhkar' => 1, 'names-of-allah' => 2], 'Unexpected inventory counts');
    verify(array_column(array_slice($inventory['entries'], 115), 'id') === [$name['id'], $name['id']],
        'Names source map accepted a stale link or omitted a current one');
    $record = $inventory['entries'][114];
    verify(array_keys($record) === ['feature', 'id', 'locale', 'path', 'sha256'], 'Unexpected data in inventory');
    verify($record['id'] === 'published-test' && $record['locale'] === 'ar'
        && preg_match('/\A[a-f0-9]{64}\z/', $record['sha256']) === 1, 'Published review candidate has invalid identity');
    verify(!str_contains($output, 'private-draft-test') && !str_contains($output, 'نص تجريبي') && !str_contains($output, 'reviewReference'),
        'The inventory leaked a draft, text, or a review decision');
} finally {
    unlink($dbFile);
    unlink($mapFile);
}

echo "read-only catalog approval inventory passed\n";
