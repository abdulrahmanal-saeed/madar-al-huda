<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * End to end: a synthetic edition goes through docs/content/hadith/collections/match_book.py, and the files it
 * writes go through the REAL import (preview, commit), review, package build. All text is invented placeholder
 * wording and everything lives in a temporary folder outside the repository.
 */
$tool = realpath(__DIR__ . '/../../docs/content/hadith/collections/match_book.py');
hcheck($tool !== false, 'the tool exists');
$tmp = sys_get_temp_dir() . '/hadith-e2e-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
register_shutdown_function(static function () use ($tmp): void {
    exec('rm -rf ' . escapeshellarg($tmp));
});

// --- Synthetic inputs ----------------------------------------------------------------------------------
$csv = static function (string $path, array $columns, array $rows): void {
    $h = fopen($path, 'w');
    fputcsv($h, ["# Translated Prophetic Hadiths (hadeethenc.com)\n# Last update: 2026-01-01 00:00:00 (v9.9.9)"], ',', '"', '');
    fputcsv($h, $columns, ',', '"', '');
    foreach ($rows as $row) fputcsv($h, $row, ',', '"', '');
    fclose($h);
};
$shared = 'نص مشترك مع كتاب سابق يكفي للمقارنة';
$csv("$tmp/ar.csv", ['id', 'title', 'hadith_text', 'explanation', 'word_meanings', 'benefits', 'grade', 'takhrij', 'link'],
    [['1', 't', $shared, 'شرح من الناشر', 'كلمة : معنى', "فائدة\nفائدة ثانية", 'صحيح', 'متفق عليه', '']]);
$csv("$tmp/en.csv", ['id', 'title', 'hadith_text', 'explanation', 'benefits', 'grade', 'takhrij'],
    [['1', 'T', 'Shared English text', 'English explanation', 'One benefit', 'Authentic', 'Agreed upon']]);
$prov = static fn (string $id, string $mod = 'forbidden'): array => ['sourceId' => $id, 'author' => 'مؤلف', 'editor' => 'محقق', 'publisher' => 'ناشر',
    'edition' => 'الأولى', 'year' => '2020', 'numbering' => 'ترقيم', 'url' => 'https://example.test/' . $id, 'licence' => 'test licence',
    'dataVersion' => '1.0.0', 'sha256' => str_repeat('b', 64), 'extractedAt' => '2026-12-01', 'redistribution' => 'allowed',
    'modification' => $mod, 'name' => ['ar' => 'مصدر ' . $id, 'en' => 'Source ' . $id]];
$entries = [];
for ($i = 1; $i <= 230; $i++) {
    $entries[] = ['number' => (string) $i, 'chapterId' => $i % 2 === 0 ? 'ch-b1' : 'ch-a', 'order' => $i,
        'text' => "نص تجريبي رقم $i " . str_repeat('كلمة ', 8), 'narrator' => ['ar' => 'راو'], 'takhrij' => ['ar' => 'تخريج تجريبي']];
}
$entries[0]['text'] = $shared;                        // the same narration as the record from the earlier book
unset($entries[0]['narrator'], $entries[0]['takhrij']);                       // the edition names none, so there is nothing that could differ
$entries[1] = array_merge($entries[1], ['text' => $entries[4]['text']]); // 2 repeats 5: same narration, another chapter
$edition = [
    'provenance' => ['text' => $prov('e2e-edition'), 'structure' => $prov('e2e-edition')],
    'book' => ['id' => 'e2e-book', 'title' => ['ar' => 'كتاب', 'en' => 'Book'], 'author' => ['ar' => 'مؤلف', 'en' => 'Author'],
        'edition' => 'طبعة الاختبار', 'sortOrder' => 5],
    'chapters' => [
        ['id' => 'ch-a', 'title' => ['ar' => 'باب أ', 'en' => 'A'], 'sortOrder' => 1, 'intro' => ['ar' => 'مقدمة الباب', 'en' => ''],
            'quranRefs' => [['surah' => 2, 'from' => 255, 'to' => 255], ['surah' => 1, 'from' => 1, 'to' => 7]]],
        ['id' => 'ch-b', 'title' => ['ar' => 'باب ب', 'en' => 'B'], 'sortOrder' => 2],
        ['id' => 'ch-b1', 'title' => ['ar' => 'فرع ب', 'en' => 'B1'], 'sortOrder' => 1, 'parentId' => 'ch-b'],
    ],
    'entries' => $entries,
];
file_put_contents("$tmp/ed.json", json_encode($edition, JSON_UNESCAPED_UNICODE));
$python = static function (string $args) use ($tool): array {
    exec('python3 -I ' . escapeshellarg($tool) . ' ' . $args . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};

// --- The database already has a hadith in an earlier book ------------------------------------------------
$db = hdb();
hadithSave($db, 'source', hsource('hadeethenc', 'allowed', 'forbidden'), 0, 'user:1');
hadithSave($db, 'source', hsource('earlier-source', 'allowed', 'forbidden'), 0, 'user:1');
$reviewer = huser();
hpublish($db, 'book', hbook('earlier', ['sortOrder' => 1]));
hpublish($db, 'hadith', hhadith('hadeethenc:1', ['legacyId' => '1', 'text' => ['ar' => $shared, 'en' => 'Shared English text'],
    'sources' => ['text' => 'hadeethenc', 'translation' => 'hadeethenc', 'explanation' => 'hadeethenc'],
    'explanation' => ['ar' => 'شرح من الناشر', 'en' => 'English explanation'], 'takhrij' => ['ar' => 'متفق عليه', 'en' => 'Agreed upon'],
    'topics' => [], 'benefits' => [], 'words' => [], 'gradings' => [], 'references' => [], 'entries' => [['bookId' => 'earlier', 'chapterId' => null, 'number' => '1', 'order' => 1, 'edition' => '']]]));

// --- Build ---------------------------------------------------------------------------------------------------
[$code, $log] = $python('build --edition ' . escapeshellarg("$tmp/ed.json") . ' --ar ' . escapeshellarg("$tmp/ar.csv") . ' --en ' . escapeshellarg("$tmp/en.csv")
    . ' --private-dir ' . escapeshellarg("$tmp/private") . ' --report-dir ' . escapeshellarg("$tmp/report"));
hcheck($code === 0, 'the tool builds: ' . $log);
$runs = glob("$tmp/private/e2e-book/*", GLOB_ONLYDIR);
hcheck(count($runs) === 1, 'one run folder');
$run = $runs[0];
$manifest = json_decode((string) file_get_contents("$run/manifest.json"), true, 16, JSON_THROW_ON_ERROR);
hcheck(count($manifest['importOrder']) === 2, 'about 235 items need two files: ' . count($manifest['importOrder']));
[$code, $log] = $python('verify --run-dir ' . escapeshellarg($run) . ' --edition ' . escapeshellarg("$tmp/ed.json")
    . ' --ar ' . escapeshellarg("$tmp/ar.csv") . ' --en ' . escapeshellarg("$tmp/en.csv"));
hcheck($code === 0, 'verify passes: ' . $log);
foreach ($manifest['importOrder'] as $name) {
    hcheck(filesize("$run/$name") <= HADITH_IMPORT_MAX_BYTES, "$name is within 4 MiB");
}

// --- Register the sources the tool lists, then import file by file, exactly like the dashboard --------------------
foreach (json_decode((string) file_get_contents("$run/" . $manifest['sources']), true, 32, JSON_THROW_ON_ERROR) as $source) {
    hadithSave($db, 'source', $source, 0, 'user:1');
}
$totals = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
$conflicts = [];
foreach ($manifest['importOrder'] as $name) {
    $payload = json_decode((string) file_get_contents("$run/$name"), true, 64, JSON_THROW_ON_ERROR);
    hcheck(count($payload['items']) <= HADITH_IMPORT_MAX_ITEMS, "$name has at most 200 items");
    $preview = hadithImportRun($db, $payload, 'user:1');
    hcheck($preview['errors'] === 0, "$name previews without errors: " . json_encode(array_filter($preview['results'], fn ($r) => $r['errors'] !== []), JSON_UNESCAPED_UNICODE));
    foreach ($preview['results'] as $r) $conflicts = array_merge($conflicts, $r['conflicts'] ?? []);
    $done = hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
    foreach (['created', 'updated', 'unchanged'] as $k) $totals[$k] += $done['summary'][$k];
}
hcheck($totals['created'] === 1 + 3 + 228 && $totals['updated'] === 1, 'one book, three chapters, 228 new hadiths, and the earlier hadith updated: ' . json_encode($totals));

// --- What was stored ---------------------------------------------------------------------------------------------
$chapters = $db->query("SELECT id FROM hadith_items WHERE kind = 'chapter' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
hcheck($chapters === ['ch-a', 'ch-b', 'ch-b1'], 'three chapters');
$a = hadithLatestBody($db, 'chapter', 'ch-a');
hcheck($a['intro']['ar'] === 'مقدمة الباب' && $a['quranRefs'] === [['surah' => 2, 'from' => 255, 'to' => 255], ['surah' => 1, 'from' => 1, 'to' => 7]], 'introduction and Quran references kept in order');
hcheck(hadithLatestBody($db, 'chapter', 'ch-b1')['parentId'] === 'ch-b', 'nested chapter');
$byNumber = $db->query("SELECT number, stable_id FROM hadith_entry_index WHERE book_id = 'e2e-book'")->fetchAll(PDO::FETCH_KEY_PAIR);
hcheck(count($byNumber) === 230 && $byNumber['2'] === $byNumber['5'] && $byNumber['1'] === 'hadeethenc:1', 'every appearance is indexed; 2 and 5 are the same record; 1 is the earlier hadith');
$twice = hadithLatestBody($db, 'hadith', $byNumber['5']);
hcheck(array_column($twice['entries'], 'number') === ['2', '5'] || array_column($twice['entries'], 'number') === ['5', '2'], 'the repeated hadith has both entries');
hcheck(count($db->query("SELECT id FROM hadith_items WHERE kind='hadith'")->fetchAll()) === 229, 'no hadith was written twice: ' . count($db->query("SELECT id FROM hadith_items WHERE kind='hadith'")->fetchAll()));
$kept = hadithLatestBody($db, 'hadith', 'hadeethenc:1');
hcheck(array_column($kept['entries'], 'bookId') === ['earlier', 'e2e-book'], 'the earlier book\'s link is kept and the new one added');
hcheck($kept['sources']['text'] === 'hadeethenc' && $kept['explanation']['ar'] === 'شرح من الناشر', 'its documented source and explanation are kept');
hcheck(array_filter($conflicts, fn (string $c): bool => str_starts_with($c, 'sources.text')) !== [], 'the different text source was shown as a conflict, not swapped');
hcheck(hadithItem($db, 'hadith', 'hadeethenc:1')['published_revision'] !== null && hadithPublishedBody($db, 'hadith', 'hadeethenc:1')['entries'][0]['bookId'] === 'earlier'
    && count(hadithPublishedBody($db, 'hadith', 'hadeethenc:1')['entries']) === 1, 'users still get the reviewed revision');

// --- Repeating every file changes nothing ----------------------------------------------------------------------------
foreach ($manifest['importOrder'] as $name) {
    $payload = json_decode((string) file_get_contents("$run/$name"), true, 64, JSON_THROW_ON_ERROR);
    $again = hadithImportRun($db, $payload, 'user:1');
    hcheck($again['errors'] === 0 && $again['summary']['created'] === 0 && $again['summary']['updated'] === 0, "$name again changes nothing: " . json_encode($again['summary']));
}

// --- Review, publish in order and build the package ---------------------------------------------------------------------
$step = static function (string $kind, string $id) use ($db, $reviewer): void {
    $status = hadithItem($db, $kind, $id)['status'];
    foreach (['draft' => ['submit', 'approve', 'publish'], 'pending_review' => ['approve', 'publish'], 'approved' => ['publish'], 'rejected' => ['submit', 'approve', 'publish']][$status] ?? [] as $a) {
        hadithTransition($db, $reviewer, $kind, $id, $a, (int) hadithItem($db, $kind, $id)['revision']);
    }
};
$step('book', 'e2e-book');
foreach (['ch-a', 'ch-b', 'ch-b1'] as $id) $step('chapter', $id);
foreach ($db->query("SELECT id FROM hadith_items WHERE kind='hadith' AND id <> 'mh:never'")->fetchAll(PDO::FETCH_COLUMN) as $id) $step('hadith', (string) $id);
$assembled = hadithAssemble($db, 'e2e-book');
hcheck($assembled['errors'] === [], 'the package has no errors: ' . implode('; ', $assembled['errors']));
hcheck(count($assembled['package']['entries']) === 230 && count($assembled['package']['chapters']) === 3, '230 appearances and 3 chapters in the package');
hcheck(array_column($assembled['package']['chapters'], 'quranRefs', 'id')['ch-a'][0]['surah'] === 2, 'Quran references reach the package');

echo "hadith_matcher_e2e_test passed\n";
