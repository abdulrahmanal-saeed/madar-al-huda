<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * Editorial reviews at volume: 20,000 hadiths in 17 books, 100,000 reviews and 40,000 inspections (synthetic rows written directly), then the
 * operations people and the connector use: filtered and searched lists, deep pages, statistics, coverage, one review, an export page, previewing
 * and saving a batch of 200, and saving a hadith that has reviews. Every call is timed (median of three) and must stay within a generous bound;
 * the figures are printed so a regression is visible. No religious text: placeholder words only.
 */
const SCALE_HADITHS = 20000;
const SCALE_REVIEWS = 100000;
const SCALE_INSPECTIONS = 40000;
const SCALE_BOOKS = 17;
mt_srand(20261201);
$file = tempnam(sys_get_temp_dir(), 'rvscale') ?: throw new RuntimeException('tempnam');
register_shutdown_function(static function () use ($file): void { @unlink($file); });
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout = 20000');
hadithReviewMigrate($db);
hadithSave($db, 'source', hsource(), 0, 'user:1');
hadithSave($db, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');

$template = hadithNormalize('hadith', hhadith('mh:sc-0', ['legacyId' => null, 'sources' => ['text' => 'open-source', 'translation' => 'open-source', 'explanation' => 'open-source']]));
$t0 = microtime(true);
$db->exec('BEGIN');
$item = $db->prepare("INSERT INTO hadith_items(kind,id,revision,status,content_hash,legacy_id,text_key,sort_order,updated_at,updated_by) VALUES ('hadith',?,1,'draft',?,NULL,NULL,?,?, 'seed')");
$rev = $db->prepare("INSERT INTO hadith_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES ('hadith',?,1,?,?,'seed',?)");
$entry = $db->prepare('INSERT INTO hadith_entry_index(book_id, edition, number, stable_id) VALUES (?,?,?,?)');
for ($b = 0; $b < SCALE_BOOKS; $b++) {
    $db->prepare("INSERT INTO hadith_items(kind,id,revision,status,content_hash,sort_order,updated_at,updated_by) VALUES ('book',?,1,'draft','x',?,?,'seed')")->execute(['sc-book-' . $b, $b, time()]);
}
for ($n = 1; $n <= SCALE_HADITHS; $n++) {
    $id = 'mh:sc-' . $n;
    $body = $template;
    $body['stableId'] = $id;
    $body['text'] = ['ar' => 'نص تجريبي ' . $n, 'en' => 'Placeholder sentence ' . $n . ' with brotherhood and bidding.'];
    $body['entries'] = [['bookId' => 'sc-book-' . ($n % SCALE_BOOKS), 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']];
    if ($n % 20 === 0) $body['entries'][] = ['bookId' => 'sc-book-' . ($n % SCALE_BOOKS), 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => 'second'];
    $json = hadithJson($body);
    $hash = hash('sha256', $json);
    $item->execute([$id, $hash, $n, time()]);
    $rev->execute([$id, $json, $hash, time()]);
    foreach ($body['entries'] as $e) $entry->execute([$e['bookId'], $e['edition'], $e['number'], $id]);
}
$statuses = ['draft', 'draft', 'draft', 'draft', 'draft', 'in_review', 'approved', 'approved', 'rejected', 'resolved'];
$paths = [['text.en', 'text', 'en'], ['text.ar', 'text', 'ar'], ['takhrij.en', 'takhrij', 'en'], ['explanation.ar', 'explanation', 'ar'], ['benefits', 'benefits', 'both'], ['words', 'words', 'both'], ['title.en', 'title', 'en']];
$issues = HADITH_REVIEW_ISSUES;
$sev = ['low', 'low', 'medium', 'medium', 'medium', 'high', 'critical'];
$ins = $db->prepare("INSERT INTO hadith_reviews(id, hadith_id, field_path, language, category, issue_type, severity, original_excerpt, original_hash, suggested_ar, suggested_en, reason_ar, reason_en, refs,
    source_revision, review_revision, status, rights_status, dedupe_key, target_current, checked_revision, created_at, updated_at, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, '[]', 1, 1, ?, ?, ?, 1, 1, ?, ?, 'mcp-key:7')");
$hist = $db->prepare("INSERT INTO hadith_review_history(review_id, review_revision, event, actor, at, from_status, to_status, before, after, note) VALUES (?,1,'created','mcp-key:7',?,NULL,'draft',NULL,'{}','')");
for ($i = 1; $i <= SCALE_REVIEWS; $i++) {
    [$path, $cat, $lang] = $paths[$i % count($paths)];
    $h = mt_rand(1, SCALE_HADITHS);
    $status = $i % 20 === 0 ? 'stale' : $statuses[$i % count($statuses)];
    $id = 'rv-' . substr(md5((string) $i), 0, 20);
    $ins->execute([$id, 'mh:sc-' . $h, $path, $lang, $cat, $issues[$i % count($issues)], $sev[$i % count($sev)], 'excerpt ' . $i, hash('sha256', 'h' . $i), '', 'suggestion number ' . $i . ' wording',
        'سبب', 'reason ' . $i, $status, $i % 9 === 0 ? 'restricted' : ($i % 7 === 0 ? 'permitted' : 'pending'), md5('d' . $i), time() - $i, time() - $i]);
    if ($i % 4 === 0) $hist->execute([$id, time() - $i]);
}
$inspect = $db->prepare('INSERT OR IGNORE INTO hadith_review_inspections(hadith_id, field_path, content_hash, hadith_revision, checked_by, checked_at, note, current) VALUES (?,?,?,1,?,?,?,?)');
for ($i = 1; $i <= SCALE_INSPECTIONS; $i++) $inspect->execute(['mh:sc-' . mt_rand(1, SCALE_HADITHS), $paths[$i % count($paths)][0], hash('sha256', 'c' . $i), 'mcp-key:7', time(), '', $i % 11 === 0 ? 0 : 1]);
$db->exec('COMMIT');
$loaded = (microtime(true) - $t0);
$sizeMb = round(filesize($file) / 1048576, 1);
echo sprintf("data: %d hadiths, %d reviews, %d inspections written in %.1fs; database %s MB\n", SCALE_HADITHS, SCALE_REVIEWS, SCALE_INSPECTIONS, $loaded, $sizeMb);

$report = [];
/** Median of three runs in milliseconds; fails if over [$limit]. */
$time = static function (string $label, callable $work, float $limit = 3000.0) use (&$report): mixed {
    $runs = [];
    $result = null;
    for ($i = 0; $i < 3; $i++) {
        $t = microtime(true);
        $result = $work();
        $runs[] = (microtime(true) - $t) * 1000;
    }
    sort($runs);
    $report[] = [$label, $runs[1]];
    hcheck($runs[1] <= $limit, $label . ' took ' . round($runs[1]) . ' ms (bound ' . $limit . ')');
    return $result;
};
$ctx = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => hash('sha256', 'k')];

$page = $time('list: first page (all)', fn () => hadithReviewList($db, [], 50, 0));
hcheck(count($page['items']) === 50 && $page['nextCursor'] !== null, 'a first page');
$time('list: deep page (cursor 90,000)', fn () => hadithReviewList($db, [], 50, 90000));
$time('list: status = approved', fn () => hadithReviewList($db, ['status' => 'approved'], 50, 0));
$time('list: status = stale, deep page', fn () => hadithReviewList($db, ['status' => 'stale'], 50, 60000));
$time('list: one hadith', fn () => hadithReviewList($db, ['hadithId' => 'mh:sc-777'], 50, 0));
$time('list: one book', fn () => hadithReviewList($db, ['bookId' => 'sc-book-3'], 50, 0));
$time('list: one book, deep page', fn () => hadithReviewList($db, ['bookId' => 'sc-book-3'], 50, 80000));
$time('list: book + hadith number', fn () => hadithReviewList($db, ['bookId' => 'sc-book-3', 'hadithNumber' => '20'], 50, 0));
$time('list: category + severity + status', fn () => hadithReviewList($db, ['category' => 'text', 'severity' => 'critical', 'status' => 'draft'], 50, 0));
$time('list: language + issue type', fn () => hadithReviewList($db, ['language' => 'en', 'issueType' => 'mistranslation'], 50, 0));
$time('list: rights = pending', fn () => hadithReviewList($db, ['rightsStatus' => 'pending'], 50, 0));
$found = $time('search: text in excerpt or suggestion', fn () => hadithReviewList($db, ['query' => 'suggestion number 77777'], 50, 0));
hcheck(count($found['items']) >= 1, 'the search finds it');
$time('search: a word that matches many (page 1)', fn () => hadithReviewList($db, ['query' => 'wording'], 50, 0));
$time('search: nothing matches (full scan)', fn () => hadithReviewList($db, ['query' => 'no such phrase anywhere'], 50, 0), 4000.0);
$time('statistics: no filter (6 groupings)', fn () => hadithReviewStats($db, []));
$time('statistics: one book', fn () => hadithReviewStats($db, ['bookId' => 'sc-book-3']));
$cov = $time('coverage: everything (with per-book)', fn () => hadithReviewCoverage($db), 4000.0);
hcheck($cov['hadiths']['total'] === SCALE_HADITHS && $cov['observations']['reviews'] === SCALE_REVIEWS && count($cov['perBook']) === SCALE_BOOKS, 'coverage adds up');
$covBook = $time('coverage: one book', fn () => hadithReviewCoverage($db, 'sc-book-3'));
hcheck($covBook['hadiths']['total'] === (int) $db->query("SELECT COUNT(DISTINCT stable_id) FROM hadith_entry_index WHERE book_id = 'sc-book-3'")->fetchColumn(), 'a book scope adds up, counting a hadith in two editions once');
$time('detail: one review with history', fn () => hadithReviewDetail($db, $page['items'][0]['id']));
$time('export: a page of 1000', fn () => hadithReviewExportPage($db, [], 50000, 1000));
$time('export: a page of 1000 for one book', fn () => hadithReviewExportPage($db, ['bookId' => 'sc-book-3'], 0, 1000));

$items = [];
for ($i = 1; $i <= 200; $i++) {
    $n = 100 + $i * 37;
    $items[] = ['op' => 'create', 'hadithId' => 'mh:sc-' . $n, 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'terminology', 'severity' => 'low', 'originalExcerpt' => 'brotherhood',
        'suggestedText' => ['ar' => '', 'en' => 'A new suggestion ' . $i], 'reason' => ['ar' => '', 'en' => 'Scale test.']];
}
$payload = ['schemaVersion' => 1, 'items' => $items];
$preview = $time('batch: preview 200 reviews', fn () => hadithReviewRun($db, $payload, $ctx), 5000.0);
hcheck($preview['summary']['created'] === 200 && $preview['confirmation'] !== null, 'the batch previews as 200 creations: ' . json_encode($preview['summary']));
$t = microtime(true);
$saved = hadithReviewRun($db, $payload, $ctx + ['ownerConfirmed' => true], $preview['confirmation']);
$commitMs = (microtime(true) - $t) * 1000;
$report[] = ['batch: commit 200 reviews', $commitMs];
hcheck($saved['saved'] === true && $commitMs <= 8000, 'the batch commits in ' . round($commitMs) . ' ms');
$again = $time('batch: the same 200 again (all duplicates)', fn () => hadithReviewRun($db, $payload, $ctx), 5000.0);
hcheck($again['summary']['duplicate'] === 200, 'and are duplicates');
$n = 0;
$time('hadith save with reviews (stale detector)', function () use ($db, &$n): array {
    $id = 'mh:sc-' . (100 + 37);
    $body = hadithLatestBody($db, 'hadith', $id);
    $body['takhrij']['en'] = 'Takhrij edit ' . (++$n);
    return hadithSave($db, 'hadith', $body, (int) hadithItem($db, 'hadith', $id)['revision'], 'user:5');
}, 1000.0);
hcheck(hadithItem($db, 'hadith', 'mh:sc-137')['revision'] >= 4, 'the hadith was saved with its reviews in place');

echo "\n" . str_pad('operation', 52) . "median ms\n" . str_repeat('-', 64) . "\n";
foreach ($report as [$label, $ms]) echo str_pad($label, 52) . str_pad((string) round($ms, 1), 10, ' ', STR_PAD_LEFT) . "\n";
echo "\nhadith_review_scale_test passed\n";
