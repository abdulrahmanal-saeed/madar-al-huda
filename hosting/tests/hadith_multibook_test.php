<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * Several books through the import, review and package pipeline, with hadiths that belong to more than one
 * of them (as Nawawi's Forty and the later collections will). All text is synthetic placeholder wording.
 */

$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
$reviewer = huser();
hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);

$item = static fn (string $kind, array $record, string $op = 'upsert'): array => ['kind' => $kind, 'operation' => $op, 'record' => $record];
$h = static fn (string $id, string $book, int $n, string $text, array $extra = []): array => hhadith($id, $extra + [
    'legacyId' => str_starts_with($id, 'hadeethenc:') ? substr($id, 11) : null,
    'text' => ['ar' => $text, 'en' => 'English of ' . substr(md5($text), 0, 6)], 'title' => ['ar' => 'عنوان ' . $text, 'en' => ''],
    'entries' => [['bookId' => $book, 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
$envelope = static fn (string $book, array $hadiths): array => ['schemaVersion' => 1, 'items' => array_merge(
    [$item('book', hbook($book, ['expectedCount' => 99]))], array_map(fn (array $r): array => $item('hadith', $r), $hadiths))];
$run = static function (array $payload, string $actor = 'user:1') use ($db): array {
    $preview = hadithImportRun($db, $payload, $actor);
    hcheck($preview['errors'] === 0, 'preview has no errors: ' . json_encode($preview['results'], JSON_UNESCAPED_UNICODE));
    return hadithImportRun($db, $payload, $actor, $preview['confirmation']);
};
$publish = static function (string $kind, string $id) use ($db, $reviewer): void {
    $item = hadithItem($db, $kind, $id);
    $steps = ['draft' => ['submit', 'approve', 'publish'], 'rejected' => ['submit', 'approve', 'publish'],
        'pending_review' => ['approve', 'publish'], 'approved' => ['publish']][$item['status']] ?? [];
    foreach ($steps as $step) hadithTransition($db, $reviewer, $kind, $id, $step, (int) hadithItem($db, $kind, $id)['revision']);
};
$entriesOf = static function (string $id) use ($db): array {
    $list = array_map(fn (array $e): string => $e['bookId'] . ':' . $e['number'], hadithLatestBody($db, 'hadith', $id)['entries']);
    sort($list);
    return $list;
};
$count = static fn (string $kind): int => (int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind = '" . $kind . "'")->fetchColumn();

// --- Book A: the first collection ------------------------------------------------------------------
$sharedA = [$h('hadeethenc:501', 'forty', 1, 'نص مشترك أول'), $h('hadeethenc:502', 'forty', 2, 'نص مشترك ثان')];
$ownA = [$h('mh:forty-3', 'forty', 3, 'نص خاص بالأول')];
$a = $run($envelope('forty', array_merge($sharedA, $ownA)));
hcheck($a['saved'] && !$a['published'], 'book A saved as drafts');
foreach (['forty'] as $id) $publish('book', $id);
foreach (['hadeethenc:501', 'hadeethenc:502', 'mh:forty-3'] as $id) $publish('hadith', $id);
$built = hadithBuildPackages($db, $reviewer);
hcheck(array_column($built['built'], 'id') === ['forty'], 'book A packaged');
$packageA = $db->query("SELECT sha256, version FROM hadith_packages WHERE id = 'forty'")->fetch();
$publishedBefore = hadithPublishedBody($db, 'hadith', 'hadeethenc:501');
hcheck(count($publishedBefore['entries']) === 1, 'the published hadith belongs to book A only');

// --- Book B imports the same hadiths: links are added, none removed ---------------------------------
$beforeCount = $count('hadith');
$b = $run($envelope('second', [$h('hadeethenc:501', 'second', 10, 'نص مشترك أول'), $h('hadeethenc:502', 'second', 11, 'نص مشترك ثان'),
    $h('mh:second-12', 'second', 12, 'نص خاص بالثاني')]));
hcheck($count('hadith') === $beforeCount + 1, 'only the new hadith was added; none removed or duplicated');
hcheck($entriesOf('hadeethenc:501') === ['forty:1', 'second:10'], 'the shared hadith keeps book A and gains book B: ' . implode(',', $entriesOf('hadeethenc:501')));
hcheck($entriesOf('hadeethenc:502') === ['forty:2', 'second:11'], 'both shared hadiths keep both links');
$index = $db->query("SELECT book_id || ':' || number AS k, stable_id FROM hadith_entry_index ORDER BY book_id, number")->fetchAll(PDO::FETCH_KEY_PAIR);
hcheck($index === ['forty:1' => 'hadeethenc:501', 'forty:2' => 'hadeethenc:502', 'forty:3' => 'mh:forty-3',
    'second:10' => 'hadeethenc:501', 'second:11' => 'hadeethenc:502', 'second:12' => 'mh:second-12'], 'numbering is indexed once per book');
hcheck((int) $db->query("SELECT COUNT(*) FROM (SELECT id FROM hadith_items WHERE kind='hadith' GROUP BY id HAVING COUNT(*) > 1)")->fetchColumn() === 0, 'no duplicate ids');

// --- Approved content is not changed without a new review -------------------------------------------
hcheck(hadithPublishedBody($db, 'hadith', 'hadeethenc:501') === $publishedBefore, 'what users receive is the old, reviewed revision');
hcheck(hadithItem($db, 'hadith', 'hadeethenc:501')['status'] === 'draft', 'the new revision is a draft awaiting review');
$still = hadithBuildPackages($db, $reviewer);
hcheck($still['built'] === [] && in_array('forty', $still['unchanged'], true), 'book A\'s package does not change');
hcheck($db->query("SELECT sha256 FROM hadith_packages WHERE id = 'forty'")->fetchColumn() === $packageA['sha256'], 'book A\'s package file is byte-identical');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'hadeethenc:501', 'publish', (int) hadithItem($db, 'hadith', 'hadeethenc:501')['revision']), 'approved');

// --- Review and publication need a human reviewer ---------------------------------------------------
$rev = (int) hadithItem($db, 'hadith', 'hadeethenc:501')['revision'];
foreach (['approve', 'publish'] as $step) hreject(fn () => hadithTransition($db, huser('editor', 9), 'hadith', 'hadeethenc:501', $step, $rev), 'role');
hreject(fn () => hadithTransition($db, ['id' => 0, 'role' => 'reviewer', 'name' => 'x'], 'hadith', 'hadeethenc:501', 'approve', $rev), '');
hreject(fn () => hadithBuildPackages($db, huser('editor', 9)), 'role');

// --- Review of book B, then its package ------------------------------------------------------------------------
hcheck(hadithBuildPackages($db, $reviewer)['built'] === [], 'nothing changes while book B is only a draft');
$publish('book', 'second');
foreach (['hadeethenc:501', 'hadeethenc:502', 'mh:second-12'] as $id) $publish('hadith', $id);
$built = hadithBuildPackages($db, $reviewer);
$ids = array_column($built['built'], 'id');
sort($ids);
hcheck($ids === ['forty', 'second'], 'both books\' packages are built: ' . implode(',', $ids));
$package = hadithAssemble($db, 'second')['package'];
$numbers = array_column($package['entries'], 'number', 'hadithId');
hcheck($numbers === ['hadeethenc:501' => '10', 'hadeethenc:502' => '11', 'mh:second-12' => '12'], 'book B\'s package numbers come from book B');
$packageA2 = hadithAssemble($db, 'forty')['package'];
hcheck(array_column($packageA2['entries'], 'bookId') === ['forty', 'forty', 'forty'], 'book A\'s package never carries book B\'s entries');
hcheck(count($packageA2['hadiths']) === 3, 'book A still has its three hadiths');


// --- Repeating either import changes nothing and keeps every link ------------------------------------
$againA = hadithImportRun($db, $envelope('forty', array_merge($sharedA, $ownA)), 'user:1');
hcheck($againA['summary']['created'] === 0 && $againA['summary']['updated'] === 0, 'repeating book A\'s import changes nothing: ' . json_encode($againA['summary']));
hcheck($entriesOf('hadeethenc:501') === ['forty:1', 'second:10'], 'book B\'s link is still there after book A is imported again');
$againB = hadithImportRun($db, $envelope('second', [$h('hadeethenc:501', 'second', 10, 'نص مشترك أول')]), 'user:1');
hcheck($againB['summary']['updated'] === 0 && $againB['summary']['created'] === 0, 'repeating book B changes nothing');

// --- A later collection also keeps both -----------------------------------------------------------------
$run($envelope('third', [$h('hadeethenc:501', 'third', 100, 'نص مشترك أول')]));
hcheck($entriesOf('hadeethenc:501') === ['forty:1', 'second:10', 'third:100'], 'three books, one record');
// An explicit update (with the revision) keeps links to books it does not name, too.
$latest = hadithLatestBody($db, 'hadith', 'hadeethenc:501');
$rev = (int) hadithItem($db, 'hadith', 'hadeethenc:501')['revision'];
$edit = $h('hadeethenc:501', 'second', 10, 'نص مشترك أول');
$edit['entries'][0]['order'] = 10;
$done = $run(['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => $rev, 'record' => $edit]]]);
hcheck($done['summary']['unchanged'] === 1, 'an update naming one book changes nothing else');

$builtAgain = hadithBuildPackages($db, $reviewer);
hcheck($builtAgain['built'] === [], 'importing more books leaves the built packages as they are');

// --- Numbers and narrations are never merged ---------------------------------------------------------------
$clash = $envelope('second', [$h('mh:intruder', 'second', 10, 'نص آخر تماما')]);
$r = hadithImportRun($db, $clash, 'user:1');
hcheck($r['errors'] === 1 && str_contains($r['results'][1]['errors'][0], 'already belongs to'), 'a number already used in a book is refused');
$twin = hadithImportRun($db, $envelope('second', [$h('mh:twin', 'second', 40, 'نص مشترك أول')]), 'user:1');
hcheck($twin['results'][1]['status'] === 'created' && str_contains(implode(' ', $twin['results'][1]['warnings']), 'never merged'), 'same wording elsewhere is a separate record, with a warning');

// --- Protected wording is not changed by a second book -----------------------------------------------------
$changed = $h('hadeethenc:502', 'second', 11, 'نص مشترك ثان معدل');
hreject(fn () => hadithImportRun($db, $envelope('second', [$changed]), 'user:1', hadithImportRun($db, $envelope('second', [$changed]), 'user:1')['confirmation'] ?? str_repeat('a', 64)), '');
hcheck(hadithLatestBody($db, 'hadith', 'hadeethenc:502')['text']['ar'] === 'نص مشترك ثان', 'imported wording is unchanged');

// --- The AI connector can add a book's links, but only as drafts ----------------------------------------------
$key = ['id' => 7, 'label' => 'synthetic'];
$payload = $envelope('fourth', [$h('hadeethenc:502', 'fourth', 5, 'نص مشترك ثان')]);
$preview = hadithAgentCall($db, $key, 'hadith_preview_import', ['payload' => $payload]);
hadithAgentCall($db, $key, 'hadith_commit_import', ['payload' => $payload, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true]);
hcheck($entriesOf('hadeethenc:502') === ['forty:2', 'fourth:5', 'second:11'], 'an AI import keeps earlier links');
hcheck(hadithItem($db, 'hadith', 'hadeethenc:502')['status'] === 'draft' && hadithItem($db, 'book', 'fourth')['status'] === 'draft', 'and leaves drafts');

echo "hadith_multibook_test passed\n";
