<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * Thousands of hadiths over three books, 500 of them in all three, through import, review, package build and
 * the coverage view. Synthetic placeholder text only. Bounds are generous so slow machines do not flake;
 * the measured times are printed and recorded in docs/hadith/QA_REPORT.md.
 */
const OWN = 3000;
const SHARED = 1000;
$books = ['scale-a', 'scale-b', 'scale-c'];

$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
$reviewer = huser();
hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);

$record = static function (string $id, string $book, int $n, string $text): array {
    return hhadith($id, [
        'legacyId' => str_starts_with($id, 'hadeethenc:') ? substr($id, 11) : null,
        'text' => ['ar' => $text, 'en' => 'English ' . md5($text)], 'title' => ['ar' => 'عنوان ' . $text, 'en' => ''],
        'entries' => [['bookId' => $book, 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
};

$t0 = microtime(true);
foreach ($books as $bi => $book) {
    $items = [['kind' => 'book', 'operation' => 'upsert', 'record' => hbook($book, ['expectedCount' => OWN + SHARED, 'sortOrder' => $bi + 1])]];
    for ($i = 0; $i < SHARED; $i++) {
        $items[] = ['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record('hadeethenc:' . (700000 + $i), $book, $i + 1, 'نص مشترك رقم ' . $i)];
    }
    for ($i = 0; $i < OWN; $i++) {
        $items[] = ['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record('mh:' . $book . '-' . $i, $book, SHARED + $i + 1, 'نص ' . $book . ' رقم ' . $i)];
    }
    foreach (array_chunk($items, 200) as $chunk) {
        $payload = ['schemaVersion' => 1, 'items' => $chunk];
        $preview = hadithImportRun($db, $payload, 'user:1');
        hcheck($preview['errors'] === 0, 'preview ' . $book);
        hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
    }
}
$import = microtime(true) - $t0;
$total = SHARED + OWN * count($books);
hcheck((int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith'")->fetchColumn() === $total, 'one record per hadith: ' . $total);
hcheck((int) $db->query('SELECT COUNT(*) FROM hadith_entry_index')->fetchColumn() === (SHARED + OWN) * count($books), 'every link indexed once');
for ($i = 0; $i < SHARED; $i += 125) {
    $links = array_column(hadithLatestBody($db, 'hadith', 'hadeethenc:' . (700000 + $i))['entries'], 'bookId');
    sort($links);
    hcheck($links === $books, 'a shared hadith keeps all three links');
}

$t1 = microtime(true);
foreach ($books as $book) {
    $rev = fn () => (int) hadithItem($db, 'book', $book)['revision'];
    foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'book', $book, $step, $rev());
}
$ids = $db->query("SELECT id FROM hadith_items WHERE kind='hadith' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
foreach ($ids as $id) {
    foreach (['submit', 'approve', 'publish'] as $step) {
        hadithTransition($db, $reviewer, 'hadith', (string) $id, $step, (int) hadithItem($db, 'hadith', (string) $id)['revision']);
    }
}
$review = microtime(true) - $t1;

$t2 = microtime(true);
$built = hadithBuildPackages($db, $reviewer);
$build = microtime(true) - $t2;
hcheck(count($built['built']) === 3 && $built['errors'] === [], 'three packages built');
foreach ($built['built'] as $row) hcheck($row['hadiths'] === SHARED + OWN, 'each package has its own ' . (SHARED + OWN) . ' hadiths');

$t3 = microtime(true);
$coverage = hadithCoverage($db);
$cover = microtime(true) - $t3;
hcheck($coverage['hadiths'] === $total && $coverage['published'] === $total, 'coverage counts every hadith once');
foreach ($coverage['perBook'] as $row) hcheck($row['hadiths'] === SHARED + OWN, 'coverage per book');

$t4 = microtime(true);
$page = hadithList($db, 'hadith', [], 50, 3000);
$list = microtime(true) - $t4;
hcheck(count($page['items'] ?? $page) > 0, 'a deep page can be read');

printf("hadith_scale: %d records in 3 books; import %.1fs, review %.1fs, build 3 packages %.1fs, coverage %.2fs, deep page %.2fs\n",
    $total, $import, $review, $build, $cover, $list);
hcheck($import < 120 && $review < 240 && $build < 120 && $cover < 10 && $list < 10, 'within the time bounds');
echo "hadith_scale_test passed\n";
