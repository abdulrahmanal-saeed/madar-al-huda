<?php
declare(strict_types=1);
// A collection larger than 5,000 entries can be read to the very end through the online feeds: every page is reachable, the position of any
// hadith is known without loading the ones before it, and a chapter pages the same way. Synthetic records, written straight as published
// rows (no review workflow is needed to test paging).
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-feed.php';

const TOTAL = 5120;
$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);
hpublish($db, 'book', hbook('big-book', ['expectedCount' => TOTAL]));
hpublish($db, 'chapter', ['id' => 'big-book-k1', 'bookId' => 'big-book', 'parentId' => null, 'title' => ['ar' => 'باب', 'en' => 'Chapter'], 'sortOrder' => 1]);
hadithTx($db, function () use ($db): void {
    for ($n = 1; $n <= TOTAL; $n++) {
        hadithSave($db, 'hadith', hhadith("mh:big-$n", ['legacyId' => null, 'title' => ['ar' => "حديث $n", 'en' => "Hadith $n"], 'text' => ['ar' => "نص $n", 'en' => "Text $n"],
            'entries' => [['bookId' => 'big-book', 'chapterId' => $n % 2 === 0 ? 'big-book-k1' : null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]), 0, 'user:1');
    }
    // Published as a batch (the review steps are covered elsewhere): the published revision is the saved one.
    $db->exec("UPDATE hadith_items SET status = 'published', published_revision = revision WHERE kind = 'hadith'");
});

hcheck(hadithFeedBooks($db)['books'][0]['hadithCount'] === TOTAL, 'the catalogue counts every published hadith');
$seen = [];
for ($offset = 0; $offset < TOTAL; $offset += HADITH_FEED_MAX_PAGE) {
    $page = hadithFeedEntries($db, 'big-book', null, $offset, HADITH_FEED_MAX_PAGE);
    hcheck($page['total'] === TOTAL, 'every page reports the whole size');
    foreach ($page['entries'] as $e) $seen[$e['number']] = true;
}
hcheck(count($seen) === TOTAL && isset($seen['1']) && isset($seen[(string) TOTAL]), 'paging reaches every entry including the last (' . count($seen) . ')');
$last = hadithFeedEntries($db, 'big-book', null, 5100, 100);
hcheck(count($last['entries']) === 20 && $last['entries'][19]['number'] === (string) TOTAL, 'the last page is short and ends at the last entry');
hcheck(hadithFeedEntries($db, 'big-book', null, TOTAL, 100)['entries'] === [], 'past the end is empty, not an error');
$chapter = hadithFeedEntries($db, 'big-book', 'big-book-k1', 2550, 100);
hcheck($chapter['total'] === TOTAL / 2 && count($chapter['entries']) === 10, 'a chapter pages the same way');

// Position: any hadith can be opened by index without loading the list before it.
$p = hadithFeedPosition($db, 'big-book', 'mh:big-5000', null);
hcheck($p['index'] === 4999 && $p['total'] === TOTAL, 'the position of hadith 5000 is index 4999');
$p = hadithFeedPosition($db, 'big-book', 'mh:big-' . TOTAL, null);
hcheck($p['index'] === TOTAL - 1, 'the last hadith is the last index');
$p = hadithFeedPosition($db, 'big-book', 'mh:big-4000', 'big-book-k1');
hcheck($p['index'] === 1999 && $p['total'] === TOTAL / 2, 'inside a chapter the index is within the chapter');
hcheck(hadithFeedPosition($db, 'big-book', 'mh:big-3', 'big-book-k1') === null, 'a hadith outside the chapter has no position there');
hcheck(hadithFeedPosition($db, 'big-book', 'mh:nope-1', null) === null, 'an unknown hadith has none');
$at = hadithFeedEntries($db, 'big-book', null, 4999, 1)['entries'][0];
hcheck($at['hadithId'] === 'mh:big-5000', 'the index and the page agree');
hcheck(hadithFeedSearch($db, 'Text 5120', 'big-book', 0, 5)['hits'][0]['stableId'] === 'mh:big-5120', 'search reaches entries beyond 5,000');

echo "hadith paging checks passed\n";
