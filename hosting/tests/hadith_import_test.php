<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
$item = static fn (string $kind, array $record, string $op = 'upsert', ?int $rev = null): array => ['kind' => $kind, 'operation' => $op,
    'record' => $record] + ($rev === null ? [] : ['expectedRevision' => $rev]);
$payload = ['schemaVersion' => 1, 'items' => [
    $item('topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic']]),
    $item('book', hbook()),
    $item('hadith', hhadith('mh:test-1')),
    $item('hadith', hhadith('mh:test-2', ['entries' => [['bookId' => 'test-book', 'number' => '2', 'order' => 2, 'edition' => '']]])),
]];

// --- Preview writes nothing and offers a token -------------------------------
$preview = hadithImportRun($db, $payload, 'user:1');
hcheck($preview['saved'] === false && $preview['published'] === false && is_string($preview['confirmation']), 'preview');
hcheck($preview['summary']['created'] === 4, 'four records would be created');
hcheck($db->query("SELECT COUNT(*) FROM hadith_items WHERE kind <> 'source'")->fetchColumn() === 0, 'a preview writes nothing');
hcheck($db->query("SELECT COUNT(*) FROM hadith_entry_index")->fetchColumn() === 0, 'a preview indexes nothing');

// --- Commit needs the exact token and actor ----------------------------------
hreject(fn () => hadithImportRun($db, $payload, 'user:1', str_repeat('a', 64)), 'stale');
hreject(fn () => hadithImportRun($db, $payload, 'user:2', $preview['confirmation']), 'stale');
$changed = $payload;
$changed['items'][2]['record']['title']['en'] = 'Another title';
hreject(fn () => hadithImportRun($db, $changed, 'user:1', $preview['confirmation']), 'stale');
hreject(fn () => hadithImportRun($db, $payload, 'user:1', 'not-a-token'), 'confirmation');
hcheck($db->query("SELECT COUNT(*) FROM hadith_items WHERE kind <> 'source'")->fetchColumn() === 0, 'refused commits wrote nothing');
$saved = hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
hcheck($saved['saved'] && $saved['published'] === false, 'commit');
hcheck(hadithItem($db, 'hadith', 'mh:test-1')['status'] === 'draft', 'import only writes drafts');
hcheck($db->query("SELECT COUNT(*) FROM hadith_items WHERE published_revision IS NOT NULL")->fetchColumn() === 0, 'nothing is published by import');

// --- Repeating the import creates no duplicates ------------------------------
$again = hadithImportRun($db, $payload, 'user:1');
hcheck($again['summary'] === ['created' => 0, 'updated' => 0, 'unchanged' => 4, 'conflict' => 0, 'error' => 0], 'a repeat changes nothing');
hcheck($db->query("SELECT COUNT(*) FROM hadith_items WHERE kind = 'hadith'")->fetchColumn() === 2, 'no duplicate records');
hcheck(hadithItem($db, 'hadith', 'mh:test-1')['revision'] === 1, 'no new revision for identical content');
hadithImportRun($db, $payload, 'user:1', $again['confirmation']);
hcheck((int) hadithItem($db, 'hadith', 'mh:test-1')['revision'] === 1, 'committing the repeat keeps revision 1');

// --- Operations and revision tokens -----------------------------------------
$update = ['schemaVersion' => 1, 'items' => [$item('hadith', hhadith('mh:test-1', ['title' => ['ar' => 'عنوان آخر', 'en' => '']]), 'update', 1)]];
$r = hadithImportRun($db, $update, 'user:1');
hcheck($r['results'][0]['status'] === 'updated' && $r['results'][0]['revision'] === 2, 'update preview');
hadithImportRun($db, $update, 'user:1', $r['confirmation']);
$stale = hadithImportRun($db, $update, 'user:1');
hcheck($stale['results'][0]['status'] === 'conflict' && $stale['confirmation'] === null && $stale['errors'] === 1, 'a stale revision is a conflict with no token');
hreject(fn () => hadithImportRun($db, $update, 'user:1', str_repeat('b', 64)), 'errors');
$create = ['schemaVersion' => 1, 'items' => [$item('hadith', hhadith('mh:test-1'), 'create', 0)]];
$r = hadithImportRun($db, $create, 'user:1');
hcheck($r['results'][0]['status'] === 'error' && str_contains($r['results'][0]['errors'][0], 'already exists'), 'create refuses an existing id');
hreject(fn () => hadithImportItems(['schemaVersion' => 1, 'items' => [$item('hadith', hhadith(), 'update')]]), 'exact latest revision');
hreject(fn () => hadithImportItems(['schemaVersion' => 1, 'items' => [$item('source', hsource())]]), 'sources are not importable');
hreject(fn () => hadithImportItems(['schemaVersion' => 1, 'items' => [$item('hadith', hhadith()), $item('hadith', hhadith())]]), 'Duplicate');
hreject(fn () => hadithImportItems(['schemaVersion' => 1, 'items' => [], 'extra' => 1]), 'envelope');
hreject(fn () => hadithImportItems(['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'record' => hhadith(), 'status' => 'published']]]), 'Invalid item');

// --- Duplicates and conflicts are shown, never merged ------------------------
$dup = ['schemaVersion' => 1, 'items' => [$item('hadith', hhadith('mh:twin', ['entries' => [['bookId' => 'test-book', 'number' => '30', 'order' => 30, 'edition' => '']]]))]];
$r = hadithImportRun($db, $dup, 'user:1');
hcheck($r['results'][0]['status'] === 'created', 'a hadith with the same wording is a separate record');
hcheck(str_contains(implode(' ', $r['results'][0]['warnings']), 'never merged'), 'same wording is reported');
$clash = ['schemaVersion' => 1, 'items' => [$item('hadith', hhadith('mh:clash', ['text' => ['ar' => 'نص مختلف', 'en' => '']]))]];
$r = hadithImportRun($db, $clash, 'user:1');
hcheck($r['results'][0]['status'] === 'error' && str_contains($r['results'][0]['errors'][0], 'already belongs to'), 'a repeated number is an error');
$missing = ['schemaVersion' => 1, 'items' => [$item('hadith', hhadith('mh:orphan', ['text' => ['ar' => 'نص ثالث', 'en' => ''],
    'sources' => ['text' => 'not-registered'], 'entries' => [['bookId' => 'no-such-book', 'number' => '1', 'order' => 1, 'edition' => '']]]))]];
$r = hadithImportRun($db, $missing, 'user:1');
hcheck(count($r['results'][0]['warnings']) >= 2, 'missing books and sources are warnings');

// --- Protected wording needs a newer source version --------------------------
$reword = ['schemaVersion' => 1, 'items' => [$item('hadith', hhadith('mh:test-2', ['text' => ['ar' => 'نص أحدث', 'en' => 'Test text'],
    'entries' => [['bookId' => 'test-book', 'number' => '2', 'order' => 2, 'edition' => '']]]))]];
$r = hadithImportRun($db, $reword, 'user:1');
hcheck($r['results'][0]['status'] === 'error' && str_contains($r['results'][0]['errors'][0], 'forbids modification'), 'same source version cannot change protected wording');
$reword['items'][0]['record']['sourceVersion'] = '2.0.0';
$r = hadithImportRun($db, $reword, 'user:1');
hcheck($r['results'][0]['status'] === 'updated', 'a newer source version can');

// --- CSV ----------------------------------------------------------------------
$csv = "stableId,legacyId,bookId,number,order,title_ar,title_en,text_ar,text_en,grade_ar,grade_en,grader_ar,textSource,sourceVersion,topics\n"
    . "mh:csv-1,,test-book,41,41,عنوان,Title,\"نص\nبسطرين\",Text,درجة,Grade,عالم,test-source,1.0.0,topic-1;topic-2\n"
    . "mh:csv-1,,other-book,5,5,,,,,,,,,,\n"
    . "mh:csv-2,,test-book,42,42,عنوان ٢,,نص ٢,,,,,test-source,1.0.0,\n";
$payloadCsv = hadithParseImport("\xEF\xBB\xBF" . $csv, 'csv');
hcheck(count($payloadCsv['items']) === 2, 'rows of one stable id merge');
$first = $payloadCsv['items'][0]['record'];
hcheck(count($first['entries']) === 2 && $first['topics'] === ['topic-1', 'topic-2'] && str_contains($first['text']['ar'], "\n"), 'multi-book entries, topics and quoted newlines');
hcheck($payloadCsv['items'][0]['operation'] === 'upsert', 'CSV rows are upserts');
$r = hadithImportRun($db, $payloadCsv, 'user:1');
hcheck($r['summary']['created'] === 2 && $r['errors'] === 0, 'CSV import previews');
hadithImportRun($db, $payloadCsv, 'user:1', $r['confirmation']);
hreject(fn () => hadithParseImport("stableId,surprise\nmh:x,1", 'csv'), 'header');
hreject(fn () => hadithParseImport("title_ar\nx", 'csv'), 'header');
hreject(fn () => hadithParseImport("stableId,title_ar\nmh:x", 'csv'), 'columns');

// --- ZIP ----------------------------------------------------------------------
$zipPath = tempnam(sys_get_temp_dir(), 'hz');
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::OVERWRITE);
$zip->addFromString('books.json', hadithJson([hbook('zip-book')]));
$zip->addFromString('hadiths.csv', $csv);
$zip->close();
$fromZip = hadithParseImport((string) file_get_contents($zipPath), 'zip');
hcheck(array_column($fromZip['items'], 'kind') === ['book', 'hadith', 'hadith'], 'ZIP: books then hadiths');
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::OVERWRITE);
$zip->addFromString('../escape.php', '<?php');
$zip->close();
hreject(fn () => hadithParseImport((string) file_get_contents($zipPath), 'zip'), 'Unexpected file');
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::OVERWRITE);
$zip->addFromString('payload.json', hadithJson($payload));
$zip->close();
hcheck(hadithParseImport((string) file_get_contents($zipPath), 'zip') === $payload, 'ZIP with payload.json');
unlink($zipPath);
hreject(fn () => hadithParseImport('not a zip', 'zip'), 'ZIP');
hreject(fn () => hadithParseImport('{}', 'xml'), 'format');

// --- Export round trip --------------------------------------------------------
$export = hadithExportDrafts($db, 'hadith', 50, 0);
$r = hadithImportRun($db, ['schemaVersion' => 1, 'items' => $export['items']], 'user:1');
hcheck($r['summary']['unchanged'] === count($export['items']) && $r['errors'] === 0, 'an export re-imports unchanged');
hcheck(str_contains(hadithExportCsv($db), 'mh:csv-1'), 'CSV export');
hcheck(count(hadithParseImport(hadithExportCsv($db), 'csv')['items']) === count($export['items']), 'CSV export re-imports');

// A chapter id belongs to one book: a second book may not take it over.
$chapterOwner = ['kind' => 'chapter', 'operation' => 'upsert', 'record' => ['id' => 'shared-k1', 'bookId' => 'book-one', 'title' => ['ar' => 'باب', 'en' => 'One'], 'sortOrder' => 1]];
$run = static function (array $item) use ($db): array {
    $payload = ['schemaVersion' => 1, 'items' => [$item]];
    $preview = hadithImportRun($db, $payload, 'user:1');
    return $preview['confirmation'] === null ? $preview : hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
};
hcheck($run($chapterOwner)['summary']['created'] === 1, 'a chapter is created for the first book');
$taken = $run(['kind' => 'chapter', 'operation' => 'upsert', 'record' => ['bookId' => 'book-two'] + $chapterOwner['record']]);
hcheck($taken['summary']['error'] === 1 && str_contains($taken['results'][0]['errors'][0], 'already belongs to book "book-one"'), 'another book may not take a chapter id over');
hcheck(hadithLatestBody($db, 'chapter', 'shared-k1')['bookId'] === 'book-one', 'and the chapter stays with its book');
hcheck($run($chapterOwner)['summary']['unchanged'] === 1, 'the owner can import it again unchanged');
echo "Hadith import and export checks passed\n";
