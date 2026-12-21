<?php
declare(strict_types=1);

// Exercise the download format with synthetic, in-memory libraries only.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
putenv('MADAR_M1=1');
putenv('MADAR_M2=1');

function r05Check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function r05Library(int $count, bool $filterLast = false, bool $shared = false): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('CREATE TABLE library(id INTEGER PRIMARY KEY, draft TEXT, revision INTEGER, published TEXT)');
    $categories = $articles = [];
    // Always keep more than 500 definitions, even for an empty export.
    for ($i = 0; $i < 505; ++$i) {
        $categories[] = ['id' => "cat-$i", 'order' => $i, 'visible' => $i !== 0,
            'title' => ['ar' => "تصنيف $i", 'en' => "Category $i"]];
    }
    for ($i = 0; $i < $count; ++$i) {
        $articles[] = ['id' => "art-$i", 'categoryId' => $shared ? 'cat-0' : "cat-$i",
            'title' => ['ar' => "مقال $i", 'en' => "Article $i"],
            'body' => ['ar' => 'اختبار', 'en' => 'Fixture'],
            'source' => $filterLast && $i === $count - 1 ? 'https://example.invalid/item' : null];
    }
    $draft = ['library' => ['articleCategories' => $categories, 'articles' => $articles]];
    $db->prepare('INSERT INTO library VALUES(1,?,7,?)')->execute([encode($draft), '{"unchanged":true}']);
    return $db;
}

$owner = ['role' => 'owner', 'id' => 1, 'username' => 'owner'];
$editor = ['role' => 'editor', 'id' => 2, 'username' => 'editor'];
foreach ([0, 1, 499, 500] as $n) {
    $db = r05Library($n);
    $before = library($db);
    $bundle = m2ExportBundle($db, $owner);
    $parsed = m2ImportBundleValidate(m2ExchangePrettyJson($bundle));
    r05Check(count($parsed['items']) === $n && count($parsed['categories']) === $n, "Count mismatch at $n");
    foreach ($parsed['categories'] as $i => $category) {
        r05Check($category['id'] === "cat-$i" && $category['visible'] === ($i !== 0)
            && $category['title'] === ['ar' => "تصنيف $i", 'en' => "Category $i"], "Category changed at $i");
    }
    r05Check(library($db) === $before, 'Export changed source library');
}
$db = r05Library(501, true);
$before = library($db);
$filtered = m2ImportBundleValidate(m2ExchangePrettyJson(m2ExportBundle($db, $editor)));
r05Check(count($filtered['items']) === 500 && count($filtered['categories']) === 500
    && !in_array('cat-500', array_column($filtered['categories'], 'id'), true), 'Filtering must precede dependency checks');
foreach (['ar' => 'تصنيف', 'en' => 'categor'] as $adminLang => $word) {
    try {
        m2ExportBundle($db, $owner, 'article', false);
        throw new RuntimeException('Export allowed 501 referenced categories');
    } catch (InvalidArgumentException $failure) {
        r05Check(str_contains($failure->getMessage(), '500') && str_contains($failure->getMessage(), $word),
            'Missing localized category limit');
    }
}
try {
    m2ExportBundle($db, $editor, 'article', false);
    throw new RuntimeException('Editor received owner-only export');
} catch (InvalidArgumentException $failure) {
    r05Check(!str_contains($failure->getMessage(), '500'), 'Authorization must precede category validation');
}
r05Check(library($db) === $before, 'Failed download changed source draft, revision or publication');
$shared = m2ImportBundleValidate(m2ExchangePrettyJson(m2ExportBundle(r05Library(501, false, true), $owner)));
r05Check(count($shared['items']) === 501 && count($shared['categories']) === 1, 'Shared reference counted more than once');
foreach (['art-0', 'invalid id', null] as $badId) {
    $db = r05Library(2);
    $draft = json_decode(library($db)['draft'], true, 64, JSON_THROW_ON_ERROR);
    $draft['library']['articles'][1]['id'] = $badId;
    $db->prepare('UPDATE library SET draft=?')->execute([encode($draft)]);
    try {
        m2ExportBundle($db, $owner);
        throw new RuntimeException('Export skipped or accepted an invalid or duplicate ID');
    } catch (InvalidArgumentException) {
        // Invalid input must not produce a successful, incomplete download.
    }
}
echo "M2 R05 category boundaries, filtering, authorization and preservation passed\n";
