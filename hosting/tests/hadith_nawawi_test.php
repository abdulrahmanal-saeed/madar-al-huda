<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * The real draft import of «الأربعون النووية» (docs/content/hadith/nawawi40),
 * run through the whole pipeline in an in-memory database. The review and
 * publication steps below are performed by a test account only to prove that
 * packages can be built; nothing here approves or publishes real content.
 */
const NAWAWI_DIR = __DIR__ . '/../../docs/content/hadith/nawawi40';
$payload = json_decode((string) file_get_contents(NAWAWI_DIR . '/nawawi40.import.json'), true, 64, JSON_THROW_ON_ERROR);
$source = json_decode((string) file_get_contents(NAWAWI_DIR . '/nawawi40.source.json'), true, 64, JSON_THROW_ON_ERROR);
$report = json_decode((string) file_get_contents(NAWAWI_DIR . '/coverage_report.json'), true, 64, JSON_THROW_ON_ERROR);

// --- The file itself ---------------------------------------------------------
hcheck(count($payload['items']) === 43 && $payload['items'][0]['kind'] === 'book', 'one book and 42 hadiths');
$hadiths = array_slice($payload['items'], 1);
hcheck(count(array_unique(array_column(array_column($hadiths, 'record'), 'stableId'))) === 42, '42 distinct hadiths');
foreach ($hadiths as $i => $item) {
    $r = $item['record'];
    hcheck($item['kind'] === 'hadith' && $item['operation'] === 'upsert', 'drafts as upserts');
    hcheck($r['entries'][0]['number'] === (string) ($i + 1) && $r['entries'][0]['order'] === $i + 1, 'numbering ' . ($i + 1));
    hcheck($r['stableId'] === 'hadeethenc:' . $r['legacyId'], 'stable id keeps the HadeethEnc id');
    hcheck($r['text']['ar'] !== '' && $r['text']['en'] !== '', 'text in both languages: ' . $r['stableId']);
    hcheck($r['sources']['text'] === 'hadeethenc' && str_contains($r['sourceVersion'], 'ar 1.8.0') && str_contains($r['sourceVersion'], 'en 1.25.0'), 'source and versions recorded');
    hcheck(!isset($r['status']) && !isset($r['reviewStatus']), 'no review state in an import');
    // Placeholders the source uses for "nothing here" are not content.
    foreach ($r['words'] as $w) hcheck(!in_array(trim($w['meaning']['ar']), ['...', '---', '-', ''], true), 'no placeholder meanings');
}
hcheck($report['summary']['hadiths'] === 42 && $report['summary']['englishText'] === 42, 'report agrees with the file');
hcheck($source['redistribution'] === 'allowed' && $source['modification'] === 'forbidden', 'source facts');

// --- Import ---------------------------------------------------------------------
$db = hdb();
hadithSave($db, 'source', $source, 0, 'user:1');
$preview = hadithImportRun($db, $payload, 'user:1');
hcheck($preview['errors'] === 0 && $preview['summary']['created'] === 43, 'preview: 43 new drafts, no errors');
hcheck($db->query("SELECT COUNT(*) FROM hadith_items WHERE kind <> 'source'")->fetchColumn() === 0, 'preview writes nothing');
$done = hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
hcheck($done['saved'] && !$done['published'], 'saved as drafts');
$cov = hadithCoverage($db);
hcheck($cov['hadiths'] === 42 && $cov['drafts'] === 42 && $cov['published'] === 0 && $cov['missingTranslation'] === 0 && $cov['missingExplanation'] === 0, 'coverage from stored data');
hcheck($cov['perBook'][0]['expectedCount'] === 42 && $cov['perBook'][0]['hadiths'] === 42 && $cov['perBook'][0]['complete'] === false, 'all 42 present, none published yet');
$again = hadithImportRun($db, $payload, 'user:1');
hcheck($again['summary']['unchanged'] === 43 && $again['summary']['created'] === 0, 'importing again changes nothing');

// --- Imported wording is protected ------------------------------------------------
$body = hadithLatestBody($db, 'hadith', 'hadeethenc:66511');
$edit = $body;
$edit['text']['ar'] .= ' ';
$edit['text']['ar'] = str_replace('إِنَّمَا', 'إنما', $edit['text']['ar']);
hreject(fn () => hadithSave($db, 'hadith', $edit, 1, 'user:5'), 'forbids modification');
$edit = $body;
$edit['explanation']['en'] = 'My own explanation';
hreject(fn () => hadithSave($db, 'hadith', $edit, 1, 'user:5'), 'forbids modification');
$edit = $body;
$edit['editorNote']['ar'] = 'ملاحظة تحريرية';
hadithSave($db, 'hadith', $edit, 1, 'user:5');

// --- Nothing reaches users without the human steps ------------------------------------
hcheck(hadithManifest($db)['packages'] === [], 'no package before a build');
$reviewer = huser();
hreject(fn () => hadithBuildPackages($db, huser('editor', 9)), 'role');
hcheck(hadithBuildPackages($db, $reviewer)['built'] === [], 'drafts are not packaged');
// A hadith cannot be published before its book, or without its source being cleared.
$rev = (int) hadithItem($db, 'hadith', 'hadeethenc:66512')['revision'];
foreach (['submit', 'approve'] as $step) hadithTransition($db, $reviewer, 'hadith', 'hadeethenc:66512', $step, $rev);
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'hadeethenc:66512', 'publish', $rev), 'book "nawawi-40" is not published');

// --- A package, as the reviewers' sign-off would produce it (test account) -------
foreach (['book' => 'nawawi-40'] + array_combine(array_map(fn ($r) => 'h' . $r['record']['stableId'], $hadiths), array_column(array_column($hadiths, 'record'), 'stableId')) as $label => $id) {
    $kind = $label === 'book' ? 'book' : 'hadith';
    $revision = (int) hadithItem($db, $kind, $id)['revision'];
    $status = hadithItem($db, $kind, $id)['status'];
    foreach (['draft' => ['submit', 'approve', 'publish'], 'rejected' => ['submit', 'approve', 'publish'],
        'pending_review' => ['approve', 'publish'], 'approved' => ['publish']][$status] as $step) {
        hadithTransition($db, $reviewer, $kind, $id, $step, $revision);
    }
}
$built = hadithBuildPackages($db, $reviewer);
hcheck($built['errors'] === [] && count($built['built']) === 1 && $built['built'][0]['hadiths'] === 42, 'one package with 42 hadiths');
$package = json_decode((string) gzdecode(hadithPackageRow($db, 'nawawi-40', '1.0.0')['body']), true, 64, JSON_THROW_ON_ERROR);
hcheck(count($package['entries']) === 42 && array_column($package['entries'], 'number') === array_map('strval', range(1, 42)), 'the numbering 1–42 is kept in order');
hcheck(count($package['sources']) === 1 && $package['sources'][0]['version'] === 'ar 1.8.0 · en 1.25.0', 'the source and its versions travel with the package');
hcheck(!isset($package['books'][0]['expectedCount']), 'server-only fields are not shipped');
// Verbatim: every field the source gave arrives unchanged.
$byId = [];
foreach ($package['hadiths'] as $h) $byId[$h['stableId']] = $h;
foreach ($hadiths as $item) {
    $in = $item['record'];
    $out = $byId[$in['stableId']];
    foreach (['title', 'text', 'explanation', 'takhrij'] as $field) hcheck($out[$field] === $in[$field], $in['stableId'] . ' ' . $field . ' is verbatim');
    hcheck($out['gradings'][0]['grade'] === $in['gradings'][0]['grade'], $in['stableId'] . ' grade is verbatim');
    hcheck(array_column($out['benefits'], 'text') === array_column($in['benefits'], 'text'), $in['stableId'] . ' benefits are verbatim');
    hcheck($out['reviewStatus'] === 'published', 'only published records are packaged');
}
$wordsIn = array_sum(array_map(fn ($i) => count($i['record']['words']), $hadiths));
hcheck($wordsIn === array_sum(array_map(fn ($h) => count($h['words']), $package['hadiths'])) && $wordsIn >= 1, 'word meanings are kept, and exist only where the source gave them');

// --- Without the source cleared, it cannot be published ---------------------------
$db2 = hdb();
hadithSave($db2, 'source', ['redistribution' => 'unknown'] + $source, 0, 'user:1');
hadithImportRun($db2, $payload, 'user:1', hadithImportRun($db2, $payload, 'user:1')['confirmation']);
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db2, $reviewer, 'book', 'nawawi-40', $step, 1);
foreach (['submit', 'approve'] as $step) hadithTransition($db2, $reviewer, 'hadith', 'hadeethenc:66511', $step, 1);
hreject(fn () => hadithTransition($db2, $reviewer, 'hadith', 'hadeethenc:66511', 'publish', 1), 'not cleared for redistribution');

echo "Nawawi's Forty import and packaging checks passed\n";
