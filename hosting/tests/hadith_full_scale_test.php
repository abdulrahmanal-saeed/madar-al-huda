<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * The whole encyclopedia at its real size, in an ISOLATED database (a temporary file, never the live one):
 *   - Al-Nawawi's Forty (42) and Riyad as-Salihin (1,892) are already there, some published;
 *   - 15 new books with the real counts and a real-shaped hierarchy (book > chapter > hadith) are imported through preview and commit;
 *   - nothing already stored is lost, no book is duplicated, narrations are not mixed, ids are stable, a re-import changes nothing.
 * With MADAR_PRIVATE_IMPORT_DIR (a folder of match_book run folders, one per book) the same checks run on the REAL import files; without it
 * the content is invented placeholder text with the same shape. Run it by hand: it is slow and is not part of CI.
 *
 *   php hosting/tests/hadith_full_scale_test.php
 *   MADAR_PRIVATE_IMPORT_DIR=<private>/ss-import php hosting/tests/hadith_full_scale_test.php
 */
$real = getenv('MADAR_PRIVATE_IMPORT_DIR') ?: '';
$file = tempnam(sys_get_temp_dir(), 'hadith-full-');
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hadithMigrate($db);
register_shutdown_function(static function () use ($file): void { @unlink($file); });
$reviewer = huser();
$t = microtime(true);
$lap = static function () use (&$t): float { $d = microtime(true) - $t; $t = microtime(true); return $d; };

$sourceSet = ['sunnahsource', 'hadeethenc', 'riyad-islamenc'];
$saveSource = static function (array $source) use ($db): void {
    if (hadithItem($db, 'source', (string) $source['id']) === null) hadithSave($db, 'source', $source, 0, 'user:1');
};
if (!($real !== '' || getenv('MADAR_PRIVATE_RIYAD_RUN'))) foreach ($sourceSet as $id) $saveSource(hsource($id, 'allowed', 'forbidden'));

/** Imports payload items in chunks of 200 (the limit) through preview and commit. Returns the summed summaries. */
$importAll = static function (array $items) use ($db): array {
    $sum = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflict' => 0, 'error' => 0];
    $errors = [];
    foreach (array_chunk($items, 200) as $chunk) {
        $payload = ['schemaVersion' => 1, 'items' => $chunk];
        $preview = hadithImportRun($db, $payload, 'user:1');
        foreach ($preview['results'] as $row) if ($row['errors'] !== []) $errors[$row['id']] = $row['errors'][0];
        foreach ($sum as $k => $_) $sum[$k] += $preview['summary'][$k] ?? 0;
        if ($preview['confirmation'] !== null) hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
    }
    return ['summary' => $sum, 'errors' => $errors];
};
$hadith = static function (string $stable, string $book, string $chapter, string $number, int $order, string $ar, string $en, string $text = 'sunnahsource') use ($sourceSet): array {
    return hhadith($stable, ['legacyId' => str_starts_with($stable, 'hadeethenc:') ? substr($stable, 11) : null, 'title' => ['ar' => '', 'en' => ''],
        'text' => ['ar' => $ar, 'en' => $en], 'narrator' => ['id' => null, 'ar' => '', 'en' => ''], 'explanation' => ['ar' => '', 'en' => ''],
        'sources' => ['text' => $text, 'translation' => $text, 'explanation' => null], 'sourceVersion' => 'API snapshot 2026-12-01', 'gradings' => [],
        'benefits' => [], 'words' => [], 'topics' => [],
        'entries' => [['bookId' => $book, 'chapterId' => $chapter, 'number' => $number, 'order' => $order, 'edition' => '']]]);
};

// ---- What is already there ---------------------------------------------------------------------------------------------------
// With MADAR_PRIVATE_RIYAD_RUN (a match_book run folder) the REAL drafts of Riyad as-Salihin and of Al-Nawawi's Forty (from the repository) are
// loaded first; otherwise invented ones of the same size.
$riyadRun = getenv('MADAR_PRIVATE_RIYAD_RUN') ?: '';
$realExisting = $riyadRun !== '';
$publishItem = static function (string $kind, string $id) use ($db, $reviewer): void {
    foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, $kind, $id, $step, (int) hadithItem($db, $kind, $id)['revision']);
};
if ($realExisting) {
    $existing = [];
    $nawawi = json_decode((string) file_get_contents(__DIR__ . '/../../docs/content/hadith/nawawi40/nawawi40.import.json'), true);
    $saveSource(json_decode((string) file_get_contents(__DIR__ . '/../../docs/content/hadith/nawawi40/nawawi40.source.json'), true));
    $existing = array_merge($existing, $nawawi['items']);
    $info = json_decode((string) file_get_contents($riyadRun . '/manifest.json'), true);
    foreach (json_decode((string) file_get_contents($riyadRun . '/' . $info['sources']), true) as $source) $saveSource($source);
    foreach ($info['importOrder'] as $name) $existing = array_merge($existing, json_decode((string) file_get_contents($riyadRun . '/' . $name), true)['items']);
    $r = $importAll($existing);
    hcheck($r['errors'] === [], 'the real existing drafts import: ' . json_encode(array_slice($r['errors'], 0, 2), JSON_UNESCAPED_UNICODE));
    hcheck(count(array_filter($existing, fn ($i) => $i['kind'] === 'book')) === 2, 'two existing books');
    $publishedBefore = 0;
} else {
    $existing = [['kind' => 'book', 'operation' => 'upsert', 'record' => hbook('nawawi-40', ['sortOrder' => 1, 'expectedCount' => 42])],
                 ['kind' => 'chapter', 'operation' => 'upsert', 'record' => ['id' => 'nawawi-all', 'bookId' => 'nawawi-40', 'title' => ['ar' => 'الكل', 'en' => 'All'], 'sortOrder' => 1]],
                 ['kind' => 'book', 'operation' => 'upsert', 'record' => hbook('riyad-as-salihin', ['sortOrder' => 2, 'expectedCount' => 1896])],
                 ['kind' => 'chapter', 'operation' => 'upsert', 'record' => ['id' => 'riyad-all', 'bookId' => 'riyad-as-salihin', 'title' => ['ar' => 'الكل', 'en' => 'All'], 'sortOrder' => 1]]];
    for ($i = 1; $i <= 42; $i++) $existing[] = ['kind' => 'hadith', 'operation' => 'upsert', 'record' => $hadith('hadeethenc:' . (66510 + $i), 'nawawi-40', 'nawawi-all', (string) $i, $i, 'نص نووي ' . $i, 'Nawawi ' . $i, 'hadeethenc')];
    for ($i = 1; $i <= 1896; $i++) {
        if (in_array($i, [1208, 1569, 1613, 1793], true)) continue;                       // absent from the encyclopedia, as in reality
        $existing[] = ['kind' => 'hadith', 'operation' => 'upsert', 'record' => $hadith('mh:riyad-' . $i, 'riyad-as-salihin', 'riyad-all', (string) $i, $i, 'نص رياض ' . $i, 'Riyad ' . $i, 'riyad-islamenc')];
    }
    $r = $importAll($existing);
    hcheck($r['errors'] === [], 'the existing books import');
    foreach (['nawawi-40', 'riyad-as-salihin'] as $b) $publishItem('book', $b);
    foreach (['nawawi-all', 'riyad-all'] as $c) $publishItem('chapter', $c);
}
$ids0 = $db->query("SELECT id FROM hadith_items WHERE kind='hadith' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
if (!$realExisting) foreach (array_slice($ids0, 0, 400) as $id) $publishItem('hadith', (string) $id);
$before = [];
foreach ($ids0 as $id) $before[$id] = hash('sha256', json_encode(hadithLatestBody($db, 'hadith', (string) $id), JSON_UNESCAPED_UNICODE));
$publishedBefore = (int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith' AND status='published'")->fetchColumn();
$setup = $lap();

// ---- The new books --------------------------------------------------------------------------------------------------------------
// book => [records, kitabs, babs (0 = hadiths sit directly under their book), records without Arabic text (not imported)]
$plan = ['sahih-al-bukhari' => [7278, 97, 3853, 1], 'sahih-muslim' => [7459, 57, 1339, 0], 'sunan-abi-dawud' => [5276, 43, 1884, 0], 'jami-at-tirmidhi' => [4053, 49, 2238, 0],
         'sunan-an-nasai' => [5768, 52, 2507, 0], 'sunan-ibn-majah' => [4345, 38, 1536, 0], 'muwatta-malik' => [1985, 61, 0, 125], 'musnad-ahmad' => [1374, 8, 0, 0],
         'al-adab-al-mufrad' => [1326, 57, 575, 0], 'bulugh-al-maram' => [1767, 16, 19, 0], 'mishkat-al-masabih' => [5319, 29, 713, 0], 'ash-shamail-al-muhammadiyah' => [402, 57, 0, 0],
         'forty-hadith-qudsi' => [40, 1, 0, 0], 'forty-hadith-shah-waliullah' => [40, 1, 0, 0], 'virtues-of-quran-chapters' => [93, 1, 64, 0]];
$perBook = [];
$all = [];
$expectedHadiths = [];
$shared = [];   // hadeethenc ids that appear in several books (exact same wording): they gain links, never change
$bookIndex = 0;
foreach ($plan as $book => [$count, $kitabs, $babs, $skipped]) {
    $bookIndex++;
    $items = [['kind' => 'book', 'operation' => 'upsert', 'record' => hbook($book, ['sortOrder' => 100 + $bookIndex, 'expectedCount' => $count])]];
    $chapters = [];
    for ($k = 1; $k <= $kitabs; $k++) $chapters[] = ['id' => "$book-k$k", 'bookId' => $book, 'parentId' => null, 'title' => ['ar' => "كتاب $k", 'en' => "Book $k"], 'sortOrder' => $k];
    for ($b = 1; $b <= $babs; $b++) $chapters[] = ['id' => "$book-b$b", 'bookId' => $book, 'parentId' => "$book-k" . (1 + ($b - 1) % $kitabs), 'title' => ['ar' => "باب $b", 'en' => "Chapter $b"], 'sortOrder' => $b];
    foreach ($chapters as $c) $items[] = ['kind' => 'chapter', 'operation' => 'upsert', 'record' => $c];
    $present = $count - $skipped;
    for ($i = 1; $i <= $present; $i++) {
        $chapter = $babs > 0 && $i % 5 !== 0 ? "$book-b" . (1 + ($i - 1) % $babs) : "$book-k" . (1 + ($i - 1) % $kitabs);
        $stable = "mh:$book-$i";
        $ar = "نص $book رقم $i";
        $number = $i % 17 === 0 ? "$i · Book 1, Hadith $i" : (string) $i;           // a label made unique, as the adapter does
        // 600 hadiths of Bukhari and Muslim are the same narration as a Riyad hadith: the same HadeethEnc id and the same wording.
        if (in_array($book, ['sahih-al-bukhari', 'sahih-muslim'], true) && $i <= 300) {
            $stable = 'hadeethenc:' . (800000 + $i);
            $ar = 'نص مشترك رقم ' . $i;
            $shared[$stable] = true;
        }
        $items[] = ['kind' => 'hadith', 'operation' => 'upsert', 'record' => $hadith($stable, $book, $chapter, $number, $i, $ar, "English $book $i")];
    }
    $perBook[$book] = ['items' => $items, 'hadiths' => $present, 'entries' => $present, 'chapters' => count($chapters), 'declared' => $count];
}
if ($real !== '') {
    // The real files: every run folder in the private import folder, in the order the manifests give.
    $perBook = [];
    // The latest valid run of each book (a run folder is named by its UTC time; older runs of the same book are ignored).
    $latest = [];
    foreach (glob($real . '/*/*/manifest.json') as $manifest) {
        $latest[basename(dirname($manifest, 2))] = $manifest;      // glob returns them sorted, so the last one of a book wins
    }
    foreach ($latest as $manifest) {
        $run = dirname($manifest);
        $info = json_decode((string) file_get_contents($manifest), true);
        $items = [];
        foreach ($info['importOrder'] as $name) $items = array_merge($items, json_decode((string) file_get_contents($run . '/' . $name), true)['items']);
        foreach (json_decode((string) file_get_contents($run . '/' . $info['sources']), true) as $source) $saveSource($source);
        $perBook[$info['book']] = ['items' => $items, 'hadiths' => count(array_filter($items, fn ($i) => $i['kind'] === 'hadith')),
                                   'entries' => array_sum(array_map(fn ($i) => $i['kind'] === 'hadith' ? count($i['record']['entries']) : 0, $items)), 'chapters' => count(array_filter($items, fn ($i) => $i['kind'] === 'chapter')),
                                   'declared' => null];
    }
    hcheck($perBook !== [], 'real import files found in ' . $real);
}

$importSeconds = 0.0;
$totalNew = 0;
foreach ($perBook as $book => $info) {
    $lap();
    $r = $importAll($info['items']);
    $seconds = $lap();
    $importSeconds += $seconds;
    hcheck($r['errors'] === [], $book . ' has no import errors: ' . json_encode(array_slice($r['errors'], 0, 2), JSON_UNESCAPED_UNICODE));
    $linked = (int) $db->query("SELECT COUNT(*) FROM hadith_entry_index WHERE book_id=" . $db->quote($book))->fetchColumn();
    $chapters = (int) $db->query("SELECT COUNT(*) FROM hadith_items i JOIN hadith_revisions r ON r.kind=i.kind AND r.id=i.id AND r.revision=i.revision WHERE i.kind='chapter' AND json_extract(r.body, '$.bookId')=" . $db->quote($book))->fetchColumn();
    hcheck($linked === $info['entries'], "$book: every appearance is linked once ($linked of {$info['entries']}; {$info['hadiths']} records, a repeated narration is one record)");
    hcheck($chapters === $info['chapters'], "$book: every chapter was imported ($chapters of {$info['chapters']})");
    $totalNew += $info['hadiths'];
    $perBook[$book]['seconds'] = round($seconds, 1);
}

// ---- Nothing was lost, nothing duplicated, nothing mixed ----------------------------------------------------------------------------
$changed = [];
foreach ($before as $id => $hash) {
    $now = hash('sha256', json_encode(hadithLatestBody($db, 'hadith', (string) $id), JSON_UNESCAPED_UNICODE));
    if ($now !== $hash) $changed[] = $id;
}
hcheck($changed === [], 'no stored hadith of Nawawi or Riyad changed (' . count($changed) . ' did)');
hcheck((int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith' AND status='published'")->fetchColumn() === $publishedBefore, 'what was published is still published');
$bookIds = $db->query("SELECT id FROM hadith_items WHERE kind='book' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
hcheck(count($bookIds) === count(array_unique($bookIds)) && count($bookIds) === 2 + count($perBook), 'no book is duplicated: ' . count($bookIds) . ' books (' . implode(', ', $bookIds) . ')');
hcheck(count(array_filter($bookIds, fn ($b) => str_contains((string) $b, 'nawawi') || str_contains((string) $b, 'riyad'))) === 2, 'one Nawawi and one Riyad book');
foreach ($real === '' ? array_keys($shared) : [] as $id) {
    $books = array_unique(array_column(hadithLatestBody($db, 'hadith', $id)['entries'], 'bookId'));
    hcheck(count(array_filter($books, fn ($b) => in_array($b, ['sahih-al-bukhari', 'sahih-muslim'], true))) >= 1, 'a shared narration keeps the links of the books that share it');
}
if ($real === '') {
    hcheck(count($shared) === 300, 'the shared narrations are one record each');
    // A different wording under the stable id of a stored narration is a different narration: refused, never merged.
    $clash = $hadith('hadeethenc:' . (800000 + 1), 'musnad-ahmad', 'musnad-ahmad-k1', 'clash-1', 999999, 'نص مغاير تماما', 'Different', 'sunnahsource');
    $r = hadithImportRun($db, ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'record' => $clash]]], 'user:1');
    hcheck($r['errors'] === 1 && str_contains($r['results'][0]['errors'][0], 'different narration'), 'different wording under a used stable id is refused');
}

// ---- Coverage: the gaps show ------------------------------------------------------------------------------------------------------
$coverage = hadithCoverage($db);
$rows = array_column($coverage['perBook'], null, 'id');
if ($real === '') {
    hcheck($rows['muwatta-malik']['hadiths'] === 1860 && ($rows['muwatta-malik']['expectedCount'] ?? 1985) === 1985, 'Malik shows 1,860 of the 1,985 the source reports: the 125 without Arabic stay missing');
    hcheck($rows['musnad-ahmad']['hadiths'] === 1374, 'Ahmad is what the source serves, not the complete Musnad');
    hcheck(!isset($rows['hisn-al-muslim']), 'Hisn al-Muslim is not imported');
    hcheck($rows['riyad-as-salihin']['hadiths'] === 1892, 'Riyad keeps its 1,892 hadiths');
}

// ---- Re-import: no unintended change -------------------------------------------------------------------------------------------------
$lap();
$again = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflict' => 0, 'error' => 0];
foreach ($perBook as $book => $info) {
    $r = $importAll($info['items']);
    foreach ($again as $k => $_) $again[$k] += $r['summary'][$k];
}
$reimport = $lap();
hcheck($again['created'] === 0 && $again['updated'] === 0 && $again['conflict'] === 0 && $again['error'] === 0, 're-importing changes nothing: ' . json_encode($again));
$idsAfter = $db->query("SELECT id FROM hadith_items WHERE kind='hadith' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
hcheck($idsAfter === array_values(array_unique($idsAfter)) && count($idsAfter) === count($ids0) + $totalNew - count($shared) + 0 || $real !== '', 'stable ids are the same after the re-import');

// ---- Review, publication and packages at the real size -----------------------------------------------------------------------------------
$lap();
$biggest = 'sahih-al-bukhari';
$publish = 0;
if ($real === '') {
    $publishItem('book', $biggest);
    foreach ($db->query("SELECT id FROM hadith_items WHERE kind='chapter' AND id LIKE " . $db->quote($biggest . '-%'))->fetchAll(PDO::FETCH_COLUMN) as $c) $publishItem('chapter', (string) $c);
    foreach ($db->query("SELECT stable_id FROM hadith_entry_index WHERE book_id=" . $db->quote($biggest) . " AND stable_id LIKE 'mh:%' LIMIT 2000")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if ((hadithItem($db, 'hadith', (string) $id)['status'] ?? '') === 'published') continue;
        $publishItem('hadith', (string) $id);
        $publish++;
    }
}
$review = $lap();
$built = hadithBuildPackages($db, $reviewer);
$build = $lap();
$coverageTime = (function () use ($db, $lap): float { $lap(); hadithCoverage($db); return $lap(); })();
$total = (int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith'")->fetchColumn();
$size = filesize($file);
printf("hadith_full_scale: %d hadiths in %d books (%s)\n  setup %.1fs; new books import %.1fs (%.2f ms per hadith); re-import %.1fs; review of %d %.1fs; packages built %d in %.1fs; coverage %.2fs; database file %.1f MB\n",
    $total, count($bookIds), $real !== '' ? 'REAL files' : 'invented text', $setup, $importSeconds, 1000 * $importSeconds / max(1, $totalNew), $reimport, $publish, $review, count($built['built'] ?? []), $build, $coverageTime, $size / 1048576);
foreach ($perBook as $book => $info) printf("  %-30s %5d hadiths %5d chapters  %5.1fs\n", $book, $info['hadiths'], $info['chapters'], $info['seconds']);
hcheck($importSeconds < 900 && $reimport < 900 && $coverageTime < 30, 'within the time bounds');
echo "hadith_full_scale_test passed\n";
