<?php
declare(strict_types=1);

/*
 * M2-R04 regression suite:
 * - M2-R04-01 exact serialized chunk byte accounting and outer bounds.
 * - M2-R04-02 custom category dependency round-trip, preview and conflict handling.
 * - M2-R04-03 bilingual administration helpers/static checks.
 * Synthetic SQLite only; no live data, no network, no repository writes.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
if (!function_exists('e')) {
    function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('controls')) {
    function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
}
if (!function_exists('route')) {
    function route(string $section, string $topic = '', string $item = ''): string { return './?section=' . rawurlencode($section) . ($item !== '' ? '&edit=' . rawurlencode($item) : ''); }
}
require_once __DIR__ . '/../admin/m2-view.php';

function r04ok(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function r04reject(callable $work, string $needle = ''): void
{
    try { $work(); }
    catch (InvalidArgumentException | RuntimeException | PDOException $error) {
        if ($needle !== '' && !str_contains($error->getMessage(), $needle)) {
            throw new RuntimeException('Rejected for wrong reason: ' . $error->getMessage() . ' (wanted ' . $needle . ')');
        }
        return;
    }
    throw new RuntimeException('Expected rejection' . ($needle !== '' ? ' containing ' . $needle : ''));
}

function r04Art(string $id, array $extra = []): array
{
    $article = [
        'id' => $id, 'categoryId' => 'repentance',
        'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id],
        'description' => ['ar' => 'وصف ' . $id, 'en' => 'Description ' . $id],
        'body' => ['ar' => 'نص ' . $id, 'en' => 'Synthetic body ' . $id],
        'references' => ['ar' => 'مرجع', 'en' => 'Reference'],
        'tags' => ['ar' => ['وسم'], 'en' => ['tag']], 'relatedIds' => [],
        'source' => null, 'coverImage' => null, 'order' => 0, 'featured' => false,
        'createdAt' => 100, 'updatedAt' => 100,
    ];
    return array_replace($article, $extra);
}

function r04Db(array $articles, int $revision = 5, ?array $published = null, ?array $categories = null): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $categories ??= articleDefaultCategories();
    $draft = ['schemaVersion' => 1, 'library' => ['articles' => array_values($articles), 'articleCategories' => array_values($categories), 'articleSchemaVersion' => 1],
        'appearance' => ['sections' => defaultSections(), 'theme' => ['preset' => 'brand', 'primary' => '#0F4A43', 'gold' => '#B8893A',
            'background' => '#F5F0E6', 'ink' => '#12332F', 'radius' => 22, 'textScale' => 108, 'ramadanAuto' => true]]];
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, ?, ?)')
        ->execute([encode($draft), $revision, $published !== null ? encode($published) : null]);
    return $db;
}

function r04Draft(PDO $db): array
{
    return json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
}

function r04Published(PDO $db): ?string
{
    $value = $db->query('SELECT published FROM library WHERE id=1')->fetchColumn();
    return $value === false || $value === null ? null : (string) $value;
}

function r04Cat(string $id, string $ar, string $en, int $order, bool $visible = true): array
{
    return ['id' => $id, 'title' => ['ar' => $ar, 'en' => $en], 'order' => $order, 'visible' => $visible];
}

function r04SizedRecord(string $id, int $targetBytes, string $seed = '', array $extra = []): array
{
    $base = r04Art($id, array_replace(['body' => ['ar' => 'نص عربي', 'en' => $seed]], $extra));
    $base['body']['en'] = $seed;
    $encoded = strlen(encode(m2ArticleExportRecord($base)));
    if ($encoded > $targetBytes) throw new RuntimeException('Seed too large for target bytes at ' . $id . ': ' . $encoded . ' > ' . $targetBytes);
    $base['body']['en'] = $seed . str_repeat('x', $targetBytes - $encoded);
    if (strlen(encode(m2ArticleExportRecord($base))) !== $targetBytes) throw new RuntimeException('Exact record sizing failed at ' . $id);
    return $base;
}

/** Build a valid article record (raw field caps respected) whose serialized JSON hits exact targetBytes. */
function r04SizedValidRecord(string $id, int $targetBytes): array
{
    $base = r04Art($id, ['body' => ['ar' => 'نص', 'en' => '']]);
    $baseSize = strlen(encode(m2ArticleExportRecord($base)));
    $remaining = $targetBytes - $baseSize;
    if ($remaining < 1) throw new RuntimeException('Target too small for valid record: ' . $id);
    $ctrl = min(180000, intdiv($remaining, 6));
    $pad = $remaining - 6 * $ctrl;
    if ($ctrl + $pad > 180000) throw new RuntimeException('Target requires body beyond article raw cap: ' . $id);
    $base['body']['en'] = str_repeat("\x01", $ctrl) . str_repeat('x', $pad);
    if (strlen($base['body']['en']) > 180000 || strlen(encode(m2ArticleExportRecord($base))) !== $targetBytes) {
        throw new RuntimeException('Exact valid record sizing failed at ' . $id);
    }
    return $base;
}

function r04ValidateBundleString(string $json): array
{
    return m2ImportBundleValidate($json);
}

function r04PreviewCommit(PDO $target, array $normalized, string $policy = 'block', array $chunks = [], string $format = 'single'): array
{
    global $owner;
    $preview = m2BulkPreview($target, $owner, 'article_import', $normalized['items'], [
        'chunks' => $chunks !== [] ? $chunks : ($normalized['chunks'] ?? []),
        'format' => $normalized['format'] ?? $format,
        'categories' => $normalized['categories'] ?? [],
        'category_policy' => $policy,
    ]);
    $commit = null;
    if (($preview['counts']['ready'] ?? 0) > 0) {
        $commit = m2BulkCommit($target, $owner, $preview['jobId'], $preview['token']);
    }
    return [$preview, $commit];
}

function r04AssertSupportedFields(array $expected, array $actual, string $context): void
{
    foreach (['id','categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'] as $field) {
        $ev = $expected[$field] ?? null; $av = $actual[$field] ?? null;
        if (in_array($field, ['source','coverImage'], true)) { if (($ev ?: null) !== ($av ?: null)) throw new RuntimeException('Field mismatch ' . $field . ' at ' . $context); }
        elseif ($ev !== $av) throw new RuntimeException('Field mismatch ' . $field . ' at ' . $context);
    }
}

function r04CatCanonical(array $category): array
{
    return m2ExchangeCategoryComparable($category);
}

function r04FlatItems(array $bundle): array
{
    if (($bundle['schemaVersion'] ?? 0) === 2) return array_values($bundle['items'] ?? []);
    $items = [];
    foreach ($bundle['chunks'] ?? [] as $chunk) foreach ($chunk['items'] ?? [] as $item) $items[] = $item;
    return $items;
}

$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0];
$reviewer = ['id' => 3, 'role' => 'reviewer', 'username' => 'reviewer', 'disabled' => 0];
putenv('MADAR_M1=1');
putenv('MADAR_M2=1');

// =========================================================================
// M2-R04-01 — exact serialized chunk size accounting
// =========================================================================
// Codex reproduction: 101 articles, first four serialized records exactly 131072 bytes.
$reproArticles = [];
for ($i = 0; $i < 4; $i++) $reproArticles[] = r04SizedRecord('repro-' . $i, 131072, "نص عربي \"اقتباس\" \\ وسطر\nEnglish / ");
for ($i = 4; $i < 101; $i++) $reproArticles[] = r04Art('repro-' . $i, ['order' => $i]);
$reproSource = r04Db($reproArticles, 7);
$reproBundle = m2ExportBundle($reproSource, $owner, 'article', false);
r04ok(($reproBundle['schemaVersion'] ?? 0) === 3 && count($reproBundle['chunks']) >= 2, 'Codex 101-record reproduction exports chunked schemaVersion=3');
$reproFirst = $reproBundle['chunks'][0];
r04ok($reproFirst['itemCount'] === 3 && $reproFirst['bytes'] === 393220 && $reproFirst['bytes'] === strlen(encode($reproFirst['items'])),
    'Codex reproduction accounts brackets/separators: first chunk has 3 records = 393220 serialized bytes (got ' . $reproFirst['itemCount'] . ' / ' . $reproFirst['bytes'] . '; record sizes ' . implode(',', array_map(static fn ($r) => strlen(encode($r)), array_slice($reproArticles, 0, 4))) . ')');
foreach ($reproBundle['chunks'] as $chunk) {
    r04ok($chunk['bytes'] === strlen(encode($chunk['items'])), 'every exported chunk bytes equals exact compact JSON array length');
    if ($chunk['itemCount'] > 1) r04ok($chunk['bytes'] <= M2_EXCHANGE_CHUNK_MAX_BYTES, 'every multi-record chunk fits 524288 serialized bytes');
    if ($chunk['itemCount'] === 1) r04ok($chunk['bytes'] <= M2_EXCHANGE_MAX_ITEM_BYTES + 2, 'single-record chunk fits individual-record bound plus array brackets');
}
$reproJson = json_encode($reproBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
$reproNorm = m2ImportBundleValidate($reproJson);
$reproCompact = m2ImportBundleValidate(json_encode($reproBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
r04ok(count($reproNorm['items']) === 101 && count($reproCompact['items']) === 101, 'Codex reproduction accepts both pretty-printed and compact supported JSON');
$reproPublished = ['schemaVersion' => 1, 'library' => ['articles' => [r04Art('pub-only')], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1]];
$reproTarget = r04Db([], 9, $reproPublished);
$publishedBefore = r04Published($reproTarget);
$reproPreview = m2BulkPreview($reproTarget, $owner, 'article_import', $reproNorm['items'], [
    'chunks' => $reproNorm['chunks'], 'format' => $reproNorm['format'], 'categories' => $reproNorm['categories'], 'category_policy' => 'block']);
r04ok($reproPreview['counts']['total'] === 101 && $reproPreview['counts']['ready'] === 101 && count($reproPreview['batches']) === count($reproBundle['chunks']),
    'Codex reproduction preview 101 ready and reports chunk batches');
$reproCommit = m2BulkCommit($reproTarget, $owner, $reproPreview['jobId'], $reproPreview['token']);
$reproDraft = array_column(r04Draft($reproTarget)['library']['articles'], null, 'id');
r04ok($reproCommit['counts']['applied'] === 101 && count($reproDraft) === 101, 'Codex reproduction commits all 101 records to fresh synthetic DB');
for ($i = 0; $i < 101; $i++) r04AssertSupportedFields(m2ArticleExportRecord($reproArticles[$i]), m2ArticleExportRecord($reproDraft['repro-' . $i]), 'repro-' . $i);
r04ok(r04Published($reproTarget) === $publishedBefore, 'Codex reproduction leaves published payload unchanged');

// Exact boundary: 524287, 524288, 524289 candidate serialized multi-record chunk bytes.
function r04BoundaryBundle(int $candidateBytes): array
{
    global $owner;
    // Three-record serialized array size = 2 + item1 + 1 + item2 + 1 + item3 = candidateBytes.
    // Each serialized record stays below the article body model limit (~180k) while the
    // three-record chunk straddles the 512 KiB chunk limit exactly.
    $a = 174760; $b = 174760; $c = $candidateBytes - 4 - $a - $b;
    $articles = [r04SizedRecord('bound-a', $a, 'مزج Arabic/English "quote" \\ '),
        r04SizedRecord('bound-b', $b, 'English عربي / ' . "\n"),
        r04SizedRecord('bound-c', $c, 'سطر عربي "x" \\ English')];
    for ($i = 0; $i < 98; $i++) $articles[] = r04Art('bound-small-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), ['order' => $i]);
    $source = r04Db($articles, 3);
    $bundle = m2ExportBundle($source, $owner, 'article', false);
    return [$bundle, $articles, $a, $b, $c];
}
foreach ([524287, 524288, 524289] as $candidate) {
    [$bundle, $articles, $a, $b, $c] = r04BoundaryBundle($candidate);
    r04ok($bundle['schemaVersion'] === 3, 'boundary candidate ' . $candidate . ' exports chunked bundle');
    $first = $bundle['chunks'][0];
    $firstThree = array_map('m2ArticleExportRecord', array_slice($articles, 0, 3));
    $mergedBytes = strlen(encode($firstThree));
    r04ok($mergedBytes === $candidate, 'boundary fixture exact candidate bytes ' . $candidate . ' verified (' . $mergedBytes . ')');
    if ($candidate <= M2_EXCHANGE_CHUNK_MAX_BYTES) {
        r04ok($first['itemCount'] === 3 && $first['bytes'] === $candidate,
            'boundary ' . $candidate . ' allows first multi-record chunk and preserves exact serialized bytes');
    } else {
        $allChunkSafe = true;
        foreach ($bundle['chunks'] as $ck) if ($ck['itemCount'] > 1 && $ck['bytes'] > M2_EXCHANGE_CHUNK_MAX_BYTES) $allChunkSafe = false;
        r04ok($first['itemCount'] === 2 && $first['bytes'] === $a + $b + 3 && $first['bytes'] <= M2_EXCHANGE_CHUNK_MAX_BYTES
            && $allChunkSafe && $bundle['chunks'][1]['items'][0]['id'] === 'bound-c',
            'boundary 524289 splits before third record instead of emitting oversized multi-record chunk');
    }
    $json = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $norm = r04ValidateBundleString($json);
    $normCompact = m2ImportBundleValidate(json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    r04ok(count($norm['items']) === 101 && count($normCompact['items']) === 101, 'boundary ' . $candidate . ' validates pretty and compact');
    [$preview, $commit] = r04PreviewCommit(r04Db([]), $norm);
    r04ok($preview['counts']['ready'] === 101 && $commit['counts']['applied'] === 101, 'boundary ' . $candidate . ' previews/commits 101 records (preview ' . json_encode($preview['counts']) . ', commit ' . json_encode($commit['counts'] ?? null) . ', invalid sample ' . json_encode(array_slice(array_values(array_filter($preview['items'], static fn ($it) => $it['status'] !== 'ready')), 0, 2)) . ')');
    if ($candidate === 524289) {
        // Mutate the 524287 export's second record by +2 padding, then recompute its chunk
        // digest/bytes/counts: importer must reject the resulting 524289 multi-record chunk.
        [$mutBundle] = r04BoundaryBundle(524287);
        $chunk = &$mutBundle['chunks'][0];
        $chunk['items'][2]['body']['en'] .= 'xx';
        $payload = encode($chunk['items']);
        r04ok(strlen($payload) === 524289, 'mutated chunk payload reaches 524289 bytes');
        $chunk['bytes'] = strlen($payload);
        $chunk['sha256'] = hash('sha256', $payload);
        unset($chunk);
        $mutBundle['counts']['payloadBytes'] = array_sum(array_column($mutBundle['chunks'], 'bytes'));
        r04reject(fn () => m2ImportBundleValidate($mutBundle), 'حجم الشريحة');
    }
}

// Multiple equally sized records near the limit + mixed content and all fields.
$equal = [];
for ($i = 0; $i < 7; $i++) $equal[] = r04SizedRecord('eq-' . $i, 131072, "عربي \"escaped\" \\ mixed / English\n", ['order' => $i, 'featured' => $i % 2 === 0]);
for ($i = 7; $i < 101; $i++) $equal[] = r04Art('eq-' . $i, ['order' => $i]);
$eqBundle = m2ExportBundle(r04Db($equal, 4), $owner, 'article', false);
$eqFirst = $eqBundle['chunks'][0];
r04ok($eqBundle['schemaVersion'] === 3 && $eqFirst['itemCount'] === 3 && $eqFirst['bytes'] === 393220, 'multiple equally-sized 131072 records pack exactly 3 per chunk');
foreach ($eqBundle['chunks'] as $chunk) if ($chunk['itemCount'] > 1) r04ok($chunk['bytes'] <= M2_EXCHANGE_CHUNK_MAX_BYTES, 'equally-sized export multi chunks respect serialized limit');
$eqNorm = m2ImportBundleValidate(json_encode($eqBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$eqTarget = r04Db([]);
[$eqPreview, $eqCommit] = r04PreviewCommit($eqTarget, $eqNorm);
r04ok($eqPreview['counts']['ready'] === 101 && $eqCommit['counts']['applied'] === 101, 'equally-sized mixed/escaped records round-trip 101/101');
$eqDraft = array_column(r04Draft($eqTarget)['library']['articles'], null, 'id');
foreach ([0, 1, 6, 50, 100] as $idx) r04AssertSupportedFields(m2ArticleExportRecord($equal[$idx]), m2ArticleExportRecord($eqDraft['eq-' . $idx]), 'eq-' . $idx);

// Single record larger than normal chunk limit but within supported individual record limit.
$bigWithin = [];
$bigWithin[] = r04SizedValidRecord('big-within', 600000);
for ($i = 1; $i <= 100; $i++) $bigWithin[] = r04Art('big-small-' . $i);
$bigBundle = m2ExportBundle(r04Db($bigWithin, 2), $owner, 'article', false);
r04ok($bigBundle['schemaVersion'] === 3 && $bigBundle['chunks'][0]['itemCount'] === 1 && $bigBundle['chunks'][0]['bytes'] === 600002
    && $bigBundle['chunks'][0]['bytes'] > M2_EXCHANGE_CHUNK_MAX_BYTES, 'single record >512KiB but <=1MiB gets its own single-record chunk with array brackets accounted');
$bigNorm = m2ImportBundleValidate(json_encode($bigBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$bigTarget = r04Db([]);
[$bigPreview, $bigCommit] = r04PreviewCommit($bigTarget, $bigNorm);
r04ok($bigPreview['counts']['ready'] === 101 && $bigCommit['counts']['applied'] === 101, 'single oversized-within-limit chunk imports and commits');
r04AssertSupportedFields(m2ArticleExportRecord($bigWithin[0]), m2ArticleExportRecord(array_column(r04Draft($bigTarget)['library']['articles'], null, 'id')['big-within']), 'big-within');

// Exact individual-record maximum is accepted with +2 array brackets; exceeding by one byte is refused.
$maxRecord = r04SizedValidRecord('max-record', M2_EXCHANGE_MAX_ITEM_BYTES);
$maxBundle = m2ExportBundle(r04Db([$maxRecord], 2), $owner, 'article', false);
$maxNorm = m2ImportBundleValidate(json_encode($maxBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
r04ok(count($maxNorm['items']) === 1 && strlen(encode($maxNorm['items'][0]['record'])) === M2_EXCHANGE_MAX_ITEM_BYTES, 'exact 1MiB single record validates with array brackets excluded from record bound');
$tooBigRecord = r04Art('too-big', ['body' => ['ar' => 'ك', 'en' => str_repeat('x', M2_EXCHANGE_MAX_ITEM_BYTES + 10)]]);
$biggerSource = r04Db(array_merge([$tooBigRecord], array_map(static fn ($i) => r04Art('tb-' . $i), range(1, 100))), 2);
r04reject(fn () => m2ExportBundle($biggerSource, $owner, 'article', false), 'حد السجل');

// Outer import bound must reject completed pretty export above 16 MiB instead of returning unimportable export.
$many = [];
for ($i = 0; $i < 75; $i++) $many[] = r04SizedRecord('outer-' . $i, 235000, 'سعة ');
r04reject(fn () => m2ExportBundle(r04Db($many, 2), $owner, 'article', false), 'الحد الخارجي');

// =========================================================================
// M2-R04-02 — custom category dependency round-trip and conflict handling
// =========================================================================
$custom = r04Cat('custom-cat', 'تجربة', 'Sample', 7);
$custom2 = r04Cat('custom-two', 'تصنيف ثانٍ', 'Second category', 8, true);
$hidden = r04Cat('custom-hidden', 'مخفي', 'Hidden', 9, false);
$publishedPayload = ['schemaVersion' => 1, 'library' => ['articles' => [r04Art('pub-only')], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1],
    'appearance' => ['sections' => defaultSections(), 'theme' => ['preset' => 'brand', 'primary' => '#0F4A43', 'gold' => '#B8893A', 'background' => '#F5F0E6', 'ink' => '#12332F', 'radius' => 22, 'textScale' => 108, 'ramadanAuto' => true]]];

// 1. One custom category and one article into a fresh target database.
$source = r04Db([r04Art('cat-art', ['categoryId' => 'custom-cat'])], 6, $publishedPayload, array_merge(articleDefaultCategories(), [$custom]));
$export = m2ExportBundle($source, $owner, 'article', false);
r04ok($export['schemaVersion'] === 2 && count($export['categories'] ?? []) === 1 && $export['categories'][0]['id'] === 'custom-cat'
    && $export['categories'][0]['title']['ar'] === 'تجربة' && $export['categories'][0]['title']['en'] === 'Sample',
    'export carries referenced custom category definition in source order with bilingual title');
$json = json_encode($export, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
$norm = m2ImportBundleValidate($json);
$target = r04Db([], 11, $publishedPayload);
$publishedBefore = r04Published($target);
$preview = m2BulkPreview($target, $owner, 'article_import', $norm['items'], ['categories' => $norm['categories'], 'category_policy' => 'block', 'chunks' => $norm['chunks'], 'format' => $norm['format']]);
r04ok($preview['counts']['total'] === 1 && $preview['counts']['ready'] === 1 && $preview['counts']['invalid'] === 0, 'custom category article preview ready in fresh target');
r04ok($preview['categories']['counts']['new'] === 1 && $preview['categories']['items'][0]['id'] === 'custom-cat' && $preview['categories']['items'][0]['status'] === 'new',
    'preview reports new custom category distinctly');
$commit = m2BulkCommit($target, $owner, $preview['jobId'], $preview['token']);
$targetDraft = r04Draft($target);
$created = array_values(array_filter($targetDraft['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat'));
$article = array_column($targetDraft['library']['articles'], null, 'id')['cat-art'];
r04ok($commit['status'] === 'committed' && count($created) === 1 && r04CatCanonical($created[0]) === $custom && $article['categoryId'] === 'custom-cat',
    'custom category created exactly with preserved id/titles/order/visibility and article relationship');
r04ok(r04Published($target) === $publishedBefore, 'custom category import leaves published payload unchanged');

// 2. Multiple custom categories + 3. mixed default and custom.
$multiCats = array_merge(articleDefaultCategories(), [$custom, $custom2]);
$multiArticles = [r04Art('m-a', ['categoryId' => 'repentance']), r04Art('m-b', ['categoryId' => 'custom-cat']), r04Art('m-c', ['categoryId' => 'custom-two'])];
$multiExport = m2ExportBundle(r04Db($multiArticles, 4, null, $multiCats), $owner, 'article', false);
$multiNorm = m2ImportBundleValidate(json_encode($multiExport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
r04ok(array_column($multiExport['categories'], 'id') === ['repentance','custom-cat','custom-two'], 'export preserves mixed default/custom category source order');
$multiTarget = r04Db([]);
$mp = m2BulkPreview($multiTarget, $owner, 'article_import', $multiNorm['items'], ['categories' => $multiNorm['categories'], 'category_policy' => 'block']);
$mc = m2BulkCommit($multiTarget, $owner, $mp['jobId'], $mp['token']);
r04ok($mp['categories']['counts']['unchanged'] === 1 && $mp['categories']['counts']['new'] === 2 && $mp['counts']['ready'] === 3 && $mc['status'] === 'committed',
    'mixed preview distinguishes unchanged default and new custom categories');
r04ok(array_map('r04CatCanonical', r04Draft($multiTarget)['library']['articleCategories']) === array_map('r04CatCanonical', $multiCats), 'multiple custom categories and unchanged defaults preserved without duplicates');

// 4. Fifty articles sharing one custom category.
$fifty = [];
for ($i = 0; $i < 50; $i++) $fifty[] = r04Art('fifty-' . $i, ['categoryId' => 'custom-cat']);
$fiftyExport = m2ExportBundle(r04Db($fifty, 5, null, array_merge(articleDefaultCategories(), [$custom])), $owner, 'article', false);
r04ok(count($fiftyExport['categories']) === 1 && count($fiftyExport['items']) === 50, '50 shared-category articles export one category definition');
$fiftyNorm = m2ImportBundleValidate(json_encode($fiftyExport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$fiftyTarget = r04Db([]);
[$fp, $fc] = r04PreviewCommit($fiftyTarget, $fiftyNorm);
$fiftyDraft = r04Draft($fiftyTarget);
r04ok($fp['categories']['counts']['new'] === 1 && $fc['counts']['applied'] === 50 && count(array_filter($fiftyDraft['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat')) === 1
    && count(array_filter($fiftyDraft['library']['articles'], static fn ($a) => $a['categoryId'] === 'custom-cat')) === 50,
    '50 articles sharing custom category commit with one category and all relationships');

// 5. Categories referenced across different chunks (schema3).
$chunkCats = array_merge(articleDefaultCategories(), [$custom, $custom2]);
$chunkArticles = [];
for ($i = 0; $i < 101; $i++) $chunkArticles[] = r04Art('chunk-cat-' . $i, ['categoryId' => $i % 2 === 0 ? 'custom-cat' : 'custom-two', 'order' => $i]);
$chunkExport = m2ExportBundle(r04Db($chunkArticles, 8, null, $chunkCats), $owner, 'article', false);
r04ok($chunkExport['schemaVersion'] === 3 && array_column($chunkExport['categories'], 'id') === ['custom-cat','custom-two'], 'chunked export carries categories once at top-level');
$chunkNorm = m2ImportBundleValidate(json_encode($chunkExport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$chunkTarget = r04Db([]);
[$cp, $cc] = r04PreviewCommit($chunkTarget, $chunkNorm);
$chunkDraft = r04Draft($chunkTarget);
r04ok($cp['categories']['counts']['new'] === 2 && $cc['counts']['applied'] === 101 && count(array_filter($chunkDraft['library']['articleCategories'], static fn ($c) => in_array($c['id'], ['custom-cat','custom-two'], true))) === 2
    && count(array_filter($chunkDraft['library']['articles'], static fn ($a) => in_array($a['categoryId'], ['custom-cat','custom-two'], true))) === 101,
    'categories referenced across chunks import once and preserve all 101 article dependencies');

// 6. Existing matching category -> unchanged, no duplicate/no overwrite.
$matchingTarget = r04Db([], 10, null, array_merge(articleDefaultCategories(), [$custom]));
$ma = r04ValidateBundleString($json);
$mp2 = m2BulkPreview($matchingTarget, $owner, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => 'block']);
r04ok($mp2['categories']['counts']['unchanged'] === 1 && $mp2['categories']['items'][0]['status'] === 'unchanged' && $mp2['counts']['ready'] === 1,
    'existing matching category shown unchanged and article ready');
$mc2 = m2BulkCommit($matchingTarget, $owner, $mp2['jobId'], $mp2['token']);
r04ok($mc2['status'] === 'committed' && count(array_filter(r04Draft($matchingTarget)['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat')) === 1,
    'existing matching category stays single and unmodified');

// 7. Existing conflicting category: default block, explicit keep, explicit update.
$conflictCat = r04Cat('custom-cat', 'قديم مختلف', 'Old different', 3, true);
$baseConflictCats = array_merge(articleDefaultCategories(), [$conflictCat]);
foreach (['block','keep','update'] as $policy) {
    $ct = r04Db([], 10, null, $baseConflictCats);
    $cpv = m2BulkPreview($ct, $owner, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => $policy]);
    r04ok($cpv['categories']['counts']['conflicting'] === 1 && $cpv['categories']['items'][0]['status'] === 'conflicting', 'conflict policy ' . $policy . ' reports conflicting category distinctly');
    if ($policy === 'block') {
        r04ok($cpv['counts']['ready'] === 0 && $cpv['counts']['invalid'] === 1 && str_contains($cpv['items'][0]['detail'], 'تعارض'),
            'unresolved conflict blocks dependent article by default');
    } else {
        r04ok($cpv['counts']['ready'] === 1, 'explicit ' . $policy . ' conflict resolution makes dependent article ready');
        $ccv = m2BulkCommit($ct, $owner, $cpv['jobId'], $cpv['token']);
        $catsAfter = array_values(array_filter(r04Draft($ct)['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat'))[0];
        $artAfter = array_column(r04Draft($ct)['library']['articles'], null, 'id')['cat-art'];
        if ($policy === 'keep') r04ok($ccv['status'] === 'committed' && r04CatCanonical($catsAfter) === $conflictCat, 'explicit keep preserves existing conflicting category metadata');
        else r04ok($ccv['status'] === 'committed' && r04CatCanonical($catsAfter) === $custom, 'explicit update applies imported category metadata');
        r04ok($artAfter['categoryId'] === 'custom-cat', 'conflict resolution preserves article category relationship');
    }
}

// 8. Missing category in an older export format (categories key absent): never inferred.
$legacyBundle = $export;
unset($legacyBundle['categories']);
$legacyNorm = m2ImportBundleValidate(json_encode($legacyBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$legacyTarget = r04Db([]);
$lp = m2BulkPreview($legacyTarget, $owner, 'article_import', $legacyNorm['items'], ['categories' => $legacyNorm['categories'] ?? [], 'category_policy' => 'block']);
r04ok($lp['categories']['counts']['invalid'] === 1 && $lp['counts']['invalid'] === 1 && $lp['items'][0]['status'] === 'invalid'
    && count(array_filter(r04Draft($legacyTarget)['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat')) === 0,
    'older bundle without custom category definition is flagged invalid and no category/article is created');
$legacyDefault = m2ArticleExportRecord(r04Art('legacy-default', ['categoryId' => 'repentance']));
$oldDefault = ['schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'contentType' => 'article', 'items' => [$legacyDefault]];
$odNorm = m2ImportBundleValidate($oldDefault);
$odTarget = r04Db([]);
$odp = m2BulkPreview($odTarget, $owner, 'article_import', $odNorm['items'], ['categories' => [], 'category_policy' => 'block']);
r04ok($odp['categories']['items'][0]['status'] === 'existing' && $odp['counts']['ready'] === 1, 'older bundle using existing target category shows dependency status existing');

// 9/10/11. Invalid category ID, invalid metadata, Arabic/English metadata; malformed input never creates categories.
$invalidIdCategory = r04Cat('Bad ID!', 'سيئ', 'Bad', 1);
$invBundle = ['schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'contentType' => 'article', 'categories' => [$invalidIdCategory], 'items' => [m2ArticleExportRecord(r04Art('badcat-art', ['categoryId' => 'Bad ID!']))]];
$invNorm = m2ImportBundleValidate($invBundle);
r04ok(count($invNorm['categories']) === 1, 'structurally string category id passes bundle parse for preview diagnosis');
$invTarget = r04Db([]);
$ip = m2BulkPreview($invTarget, $owner, 'article_import', $invNorm['items'], ['categories' => $invNorm['categories'], 'category_policy' => 'block']);
r04ok($ip['categories']['counts']['invalid'] === 1 && $ip['categories']['items'][0]['status'] === 'invalid' && $ip['counts']['invalid'] === 1,
    'invalid category id is shown invalid and dependent article invalid');
$invalidMeta = ['id' => 'bad-meta', 'title' => ['ar' => '', 'en' => 'Missing Arabic'], 'order' => -2, 'visible' => 'yes'];
$imTarget = r04Db([]);
$imp = m2BulkPreview($imTarget, $owner, 'article_import', [['key' => 'badmeta-art', 'record' => m2ArticleExportRecord(r04Art('badmeta-art', ['categoryId' => 'bad-meta']))]], ['categories' => [$invalidMeta], 'category_policy' => 'block']);
r04ok($imp['categories']['items'][0]['status'] === 'invalid' && $imp['counts']['invalid'] === 1
    && count(r04Draft($imTarget)['library']['articleCategories']) === count(articleDefaultCategories()),
    'invalid category metadata is shown invalid; no unintended category created');
$badCatIdBundle = ['schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'contentType' => 'article', 'categories' => [['id' => 5]], 'items' => []];
r04reject(fn () => m2ImportBundleValidate($badCatIdBundle), 'معرّف');
$badCatField = ['schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'contentType' => 'article', 'categories' => [array_merge($custom, ['approved' => true])], 'items' => []];
r04reject(fn () => m2ImportBundleValidate($badCatField), 'غير معروفة');
$bilingualCat = r04Cat('bilingual-cat', 'عنوان عربي خاص', 'English custom title', 12, true);
$bilingualTarget = r04Db([]);
[$bp, $bc] = r04PreviewCommit($bilingualTarget, m2ImportBundleValidate(['schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'contentType' => 'article',
    'categories' => [$bilingualCat], 'items' => [m2ArticleExportRecord(r04Art('bilingual-art', ['categoryId' => 'bilingual-cat']))]]));
$bCats = array_values(array_filter(r04Draft($bilingualTarget)['library']['articleCategories'], static fn ($c) => $c['id'] === 'bilingual-cat'));
r04ok($bc['status'] === 'committed' && count($bCats) === 1 && r04CatCanonical($bCats[0]) === $bilingualCat, 'Arabic and English category metadata preserve exactly');

// 12. Hidden category preserved.
$hiddenTarget = r04Db([]);
$hiddenBundle = m2ImportBundleValidate(m2ExportBundle(r04Db([r04Art('hidden-art', ['categoryId' => 'custom-hidden'])], 4, null, array_merge(articleDefaultCategories(), [$hidden])), $owner, 'article', false));
[$hp, $hc] = r04PreviewCommit($hiddenTarget, $hiddenBundle);
$hCats = array_values(array_filter(r04Draft($hiddenTarget)['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-hidden'));
$hArt = array_column(r04Draft($hiddenTarget)['library']['articles'], null, 'id')['hidden-art'];
r04ok($hc['status'] === 'committed' && count($hCats) === 1 && r04CatCanonical($hCats[0]) === $hidden && $hCats[0]['visible'] === false && $hArt['categoryId'] === 'custom-hidden',
    'hidden category visibility false preserved with article relationship');

// 13. Category changed after preview: creation conflict at commit, isolated, retry once state restored.
$changeTarget = r04Db([]);
$chp = m2BulkPreview($changeTarget, $owner, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => 'block']);
$mut = r04Draft($changeTarget);
$mut['library']['articleCategories'][] = r04Cat('custom-cat', 'ظهر بعد المعاينة', 'Appeared after preview', 2, true);
$changeTarget->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($mut)]);
$chc = m2BulkCommit($changeTarget, $owner, $chp['jobId'], $chp['token']);
r04ok($chc['status'] === 'failed' && $chc['counts']['applied'] === 0 && $chc['counts']['failed'] === 1 && str_contains($chc['items'][0]['detail'], 'تعارض')
    && r04CatCanonical(array_values(array_filter(r04Draft($changeTarget)['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat'))[0]) === r04CatCanonical($mut['library']['articleCategories'][count($mut['library']['articleCategories']) - 1]),
    'category changed after preview fails safely without overwrite');
$rm = r04Draft($changeTarget);
$rm['library']['articleCategories'] = array_values(array_filter($rm['library']['articleCategories'], static fn ($c) => $c['id'] !== 'custom-cat'));
$changeTarget->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($rm)]);
$chRetry = m2BulkRetry($changeTarget, $owner, $chp['jobId']);
$retryDraft = r04Draft($changeTarget);
r04ok($chRetry['status'] === 'committed' && $chRetry['counts']['applied'] === 1 && count(array_filter($retryDraft['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat')) === 1
    && count(array_filter($retryDraft['library']['articles'], static fn ($a) => $a['id'] === 'cat-art')) === 1,
    'retry after restoring category state applies once without duplicate category/article');

// 14. Unauthorized category modification / revoked permission.
$authTarget = r04Db([]);
$ap = m2BulkPreview($authTarget, $editor, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => 'block']);
$revoked = $editor; $revoked['denied'] = ['m2_workspace_save'];
r04reject(fn () => m2BulkPreview($authTarget, $revoked, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => 'block']), 'مسحوبة');
$before = encode(r04Draft($authTarget));
r04reject(fn () => m2BulkCommit($authTarget, $revoked, $ap['jobId'], $ap['token']), 'مسحوبة');
r04ok(encode(r04Draft($authTarget)) === $before && m2BulkJob($authTarget, $ap['jobId'])['status'] === 'previewed',
    'revoked permission denies category modification before mutation and preserves preview');
$editorCommit = m2BulkCommit($authTarget, $editor, $ap['jobId'], $ap['token']);
r04ok($editorCommit['status'] === 'committed', 'authorized editor commits preserved preview after denied attempt');

// 15. Failed category creation during import isolated as partial; unrelated article applies.
$failTarget = r04Db([r04Art('base-art')]);
$failBundleData = ['schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'contentType' => 'article',
    'categories' => [r04Cat('fail-cat', 'فشل', 'Fail', 20)],
    'items' => [m2ArticleExportRecord(r04Art('fail-art', ['categoryId' => 'fail-cat'])), m2ArticleExportRecord(r04Art('ok-art', ['categoryId' => 'repentance']))]];
$failNorm = m2ImportBundleValidate($failBundleData);
$fpv = m2BulkPreview($failTarget, $owner, 'article_import', $failNorm['items'], ['categories' => $failNorm['categories'], 'category_policy' => 'block']);
$fd = r04Draft($failTarget);
$fd['library']['articleCategories'][] = r04Cat('fail-cat', 'متعارض', 'Conflicting', 21);
$failTarget->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($fd)]);
$fcv = m2BulkCommit($failTarget, $owner, $fpv['jobId'], $fpv['token']);
$failIds = array_column(r04Draft($failTarget)['library']['articles'], 'id');
$failByKey = array_column($fcv['items'], 'status', 'key');
r04ok($fcv['status'] === 'partial' && $failByKey['fail-art'] === 'failed' && $failByKey['ok-art'] === 'applied'
    && !in_array('fail-art', $failIds, true) && in_array('ok-art', $failIds, true)
    && $fcv['categories'][0]['outcome'] === 'failed', 'failed category creation blocks dependent article only while unrelated article commits');

// 16. Audit failure rollback, then successful commit once.
$auditTarget = r04Db([]);
$ap2 = m2BulkPreview($auditTarget, $owner, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => 'block']);
$auditTarget->exec("CREATE TRIGGER r04_fail_audit BEFORE INSERT ON m2_events BEGIN SELECT RAISE(ABORT,'r04 audit fail'); END");
r04reject(fn () => m2BulkCommit($auditTarget, $owner, $ap2['jobId'], $ap2['token']), 'r04 audit fail');
r04ok(r04Draft($auditTarget)['library']['articleCategories'] === articleDefaultCategories()
    && r04Draft($auditTarget)['library']['articles'] === [] && m2BulkJob($auditTarget, $ap2['jobId'])['status'] === 'previewed',
    'audit failure rolls back category creation, article creation and job/token');
$auditTarget->exec('DROP TRIGGER r04_fail_audit');
$ac2 = m2BulkCommit($auditTarget, $owner, $ap2['jobId'], $ap2['token']);
r04ok($ac2['status'] === 'committed' && count(array_filter(r04Draft($auditTarget)['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat')) === 1,
    'audit restored allows one successful category/article commit');

// 17. Repeated import of same real export without duplicate categories.
$repeatTarget = r04Db([]);
$rp1 = m2BulkPreview($repeatTarget, $owner, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => 'block']);
m2BulkCommit($repeatTarget, $owner, $rp1['jobId'], $rp1['token']);
$rp2 = m2BulkPreview($repeatTarget, $owner, 'article_import', $ma['items'], ['categories' => $ma['categories'], 'category_policy' => 'block']);
$rc2 = m2BulkCommit($repeatTarget, $owner, $rp2['jobId'], $rp2['token']);
$repeatCats = array_values(array_filter(r04Draft($repeatTarget)['library']['articleCategories'], static fn ($c) => $c['id'] === 'custom-cat'));
r04ok($rp2['categories']['counts']['unchanged'] === 1 && $rc2['status'] === 'committed' && count($repeatCats) === 1 && r04CatCanonical($repeatCats[0]) === $custom,
    'repeated import recognizes unchanged category and never duplicates it');

// Restricted export does not leak excluded articles or their category metadata.
$restrictedCats = array_merge(articleDefaultCategories(), [$custom, r04Cat('excluded-cat', 'مستبعد', 'Excluded', 30)]);
$restrictedSource = r04Db([
    r04Art('own-art', ['categoryId' => 'custom-cat']),
    r04Art('external-art', ['categoryId' => 'excluded-cat', 'source' => 'https://external.example/doc']),
], 5, null, $restrictedCats);
$restricted = m2ExportBundle($restrictedSource, $editor, 'article', true);
$restrictedIds = array_column($restricted['items'], 'id');
$restrictedCatIds = array_column($restricted['categories'], 'id');
r04ok($restrictedIds === ['own-art'] && $restrictedCatIds === ['custom-cat'] && !in_array('excluded-cat', $restrictedCatIds, true)
    && $restricted['counts']['excluded'] === 1, 'rights-filtered export excludes external article and its category metadata');

// 18. Fresh source -> fresh target comprehensive round-trip with all supported fields/relationships.
$fullCats = array_merge(articleDefaultCategories(), [$custom, $custom2, $hidden]);
$fullArticles = [];
for ($i = 0; $i < 101; $i++) {
    $id = 'full-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
    $cat = $i < 40 ? 'custom-cat' : ($i < 75 ? 'custom-two' : 'custom-hidden');
    $extra = [
        'categoryId' => $cat,
        'title' => ['ar' => 'عنوان عربي ' . $i, 'en' => 'English title ' . $i],
        'description' => ['ar' => 'وصف ' . $i, 'en' => 'Description ' . $i],
        'body' => ['ar' => "نص عربي \"{$i}\" \\ سطر\nثانٍ", 'en' => "English body {$i} / quotes \"x\" \\ and newline\n"],
        'references' => ['ar' => 'مرجع عربي ' . $i, 'en' => 'English reference ' . $i],
        'tags' => ['ar' => ['وسم-' . $i, 'مشترك'], 'en' => ['tag-' . $i, 'shared']],
        'relatedIds' => $i === 0 ? ['full-100'] : ($i === 100 ? ['full-000'] : ($i % 10 === 0 ? ['full-' . str_pad((string) ($i - 1), 3, '0', STR_PAD_LEFT)] : [])),
        'source' => $i % 7 === 0 ? 'https://example.org/source/' . $i : null,
        'coverImage' => $i % 11 === 0 ? 'https://example.org/cover/' . $i . '.jpg' : null,
        'order' => $i,
        'featured' => $i % 3 === 0,
    ];
    $fullArticles[] = r04Art($id, $extra);
}
$fullSource = r04Db($fullArticles, 12, null, $fullCats);
$fullExport = m2ExportBundle($fullSource, $owner, 'article', false);
r04ok($fullExport['schemaVersion'] === 3 && array_column($fullExport['categories'], 'id') === ['custom-cat','custom-two','custom-hidden'],
    'comprehensive chunked export carries all referenced custom dependencies in source order');
$fullJson = json_encode($fullExport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
$fullNorm = m2ImportBundleValidate($fullJson);
$fullTarget = r04Db([], 17, $publishedPayload);
$fullPublished = r04Published($fullTarget);
$fullPreview = m2BulkPreview($fullTarget, $owner, 'article_import', $fullNorm['items'], [
    'chunks' => $fullNorm['chunks'], 'format' => $fullNorm['format'], 'categories' => $fullNorm['categories'], 'category_policy' => 'block']);
r04ok($fullPreview['counts']['ready'] === 101 && $fullPreview['categories']['counts']['new'] === 3 && $fullPreview['categories']['counts']['conflicting'] === 0,
    'comprehensive preview ready 101 with three new custom categories');
$fullCommit = m2BulkCommit($fullTarget, $owner, $fullPreview['jobId'], $fullPreview['token']);
$fullDraft = r04Draft($fullTarget);
$fullById = array_column($fullDraft['library']['articles'], null, 'id');
r04ok($fullCommit['status'] === 'committed' && $fullCommit['counts']['applied'] === 101 && count($fullDraft['library']['articles']) === 101, 'comprehensive fresh-target import commits 101 records');
foreach ($fullCats as $cat) {
    $got = array_values(array_filter($fullDraft['library']['articleCategories'], static fn ($c) => $c['id'] === $cat['id']));
    r04ok(count($got) === 1 && r04CatCanonical($got[0]) === $cat, 'comprehensive category preserved once: ' . $cat['id']);
}
for ($i = 0; $i < 101; $i++) {
    $id = 'full-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
    r04AssertSupportedFields(m2ArticleExportRecord($fullArticles[$i]), m2ArticleExportRecord($fullById[$id]), $id);
}
r04ok($fullById['full-000']['relatedIds'] === ['full-100'] && $fullById['full-100']['relatedIds'] === ['full-000'],
    'comprehensive export preserves forward reference and cycle across chunks');
r04ok(r04Published($fullTarget) === $fullPublished, 'comprehensive import leaves published payload unchanged');

// =========================================================================
// M2-R04-03 — bilingual administration helpers/static consistency checks
// =========================================================================
putenv('MADAR_M1=1');
$GLOBALS['adminLang'] = 'en';
$_GET['lang'] = 'en';
$designUiDb = r04Db([], 5, null, articleDefaultCategories());
$designUiTheme = m2ThemeCreate($designUiDb, $owner, 'واجهة اختبار', 'UI test theme', 'regular-light');
$_GET = ['section' => 'design_studio', 'theme' => $designUiTheme['id'], 'lang' => 'en'];
ob_start();
m2DesignStudioView($designUiDb, $owner, r04Draft($designUiDb), []);
$enDesignHtml = (string) ob_get_clean();
$enProfileOptions = '<option value="regular-light" selected>Regular · Light</option>';
$enProfileChecks = true;
foreach (['regular-light' => 'Regular · Light', 'regular-dark' => 'Regular · Dark', 'ramadan-light' => 'Ramadan · Light',
    'ramadan-dark' => 'Ramadan · Dark', 'eid-light' => 'Eid · Light', 'eid-dark' => 'Eid · Dark'] as $profileId => $profileLabel) {
    if (!str_contains($enDesignHtml, '<option value="' . $profileId . '">' . $profileLabel . '</option>')) $enProfileChecks = false;
    if (preg_match('/<option value="' . preg_quote($profileId, '/') . '"[^>]*>[^<]*[\x{0600}-\x{06FF}][^<]*<\/option>/u', $enDesignHtml)) $enProfileChecks = false;
}
r04ok($enProfileChecks && str_contains($enDesignHtml, 'data-m2-phone-lang="ar"'),
    'English Design Studio uses English palette profile display names in admin options while preserving independently selected Arabic preview locale');
r04ok(str_contains($enDesignHtml, 'data-m2-admin-lang="en"') && str_contains($enDesignHtml, 'Live contrast check: 17/17 pass'),
    'English Design Studio declares admin language and localized static contrast status');
r04ok(str_contains($enDesignHtml, 'Buttons &amp; accents') && str_contains($enDesignHtml, 'Primary') && !str_contains($enDesignHtml, 'اللون الأساسي'),
    'English palette group and role labels localized while technical identifiers remain');
$arDesignHtml = '';
$GLOBALS['adminLang'] = 'ar';
$_GET = ['section' => 'design_studio', 'theme' => $designUiTheme['id'], 'lang' => 'ar'];
ob_start();
m2DesignStudioView($designUiDb, $owner, r04Draft($designUiDb), []);
$arDesignHtml = (string) ob_get_clean();
r04ok(str_contains($arDesignHtml, 'العادي · فاتح') && str_contains($arDesignHtml, 'فحص التباين الحي: 17/17 ناجح')
    && str_contains($arDesignHtml, 'data-m2-admin-lang="ar"'),
    'Arabic Design Studio retains Arabic profile labels and contrast status');
$GLOBALS['adminLang'] = 'en';
$_GET['lang'] = 'en';
$designJs = (string) file_get_contents(__DIR__ . '/../admin/m2-design.js');
$m2js = (string) file_get_contents(__DIR__ . '/../admin/m2.js');
r04ok(str_contains($designJs, 'Live contrast check: ') && str_contains($designJs, 'Local contrast warning (')
    && str_contains($designJs, 'saving rejects non-compliant values.') && str_contains($designJs, 'm2AdminLang')
    && !str_contains($designJs, 'innerHTML'),
    'Design Studio JS dynamic contrast messages are bilingual with admin language source and no HTML injection');
r04ok(str_contains($m2js, 'Browser storage is unavailable') && str_contains($m2js, 'Restore this local copy')
    && str_contains($m2js, 'Discard local copy') && str_contains($m2js, 'Autosaved to the server draft at ')
    && str_contains($m2js, 'Conflict: the draft changed after autosave started') && str_contains($m2js, 'm2Lang'),
    'autosave JS dynamic recovery/conflict messages are bilingual and driven by selected admin language');
$GLOBALS['adminLang'] = 'ar';
$_GET = ['lang' => 'ar'];
r04ok(function_exists('m2L') && m2L('عربي', 'English') === 'عربي' && m2PaletteProfileLabel('regular-dark') === 'العادي · داكن', 'default Arabic administration helpers unchanged');
unset($_GET['lang']);
$GLOBALS['adminLang'] = 'en';
r04ok(m2L('عربي', 'English') === 'English' && m2PaletteProfileLabel('regular-dark') === 'Regular · Dark' && m2PaletteRoleLabel('primary', 'اللون الأساسي') === 'Primary'
    && m2Number('17') === '17',
    'English administration helpers map profile/role labels, numerals and localized messages');
unset($GLOBALS['adminLang']);
putenv('MADAR_M1=1');

echo "M2-R04 remediation checks passed (M2-R04-01..03 core regressions)\n";
