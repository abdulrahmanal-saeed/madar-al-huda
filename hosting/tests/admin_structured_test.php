<?php
declare(strict_types=1);
// Structured editors: the JSON fields of the hadith, fiqh and article pages are marked for the
// form view (admin.js), and the whole-record JSON sits behind a button where a form exists.
function sx(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$admin = __DIR__ . '/../admin/';
$hadith = (string) file_get_contents($admin . 'hadith-admin-view.php');
$fiqh = (string) file_get_contents($admin . 'fiqh-admin-view.php');
$articles = (string) file_get_contents($admin . 'articles-view.php');
$js = (string) file_get_contents($admin . 'admin.js');

sx(substr_count($hadith, 'data-structured') >= 8, 'hadith JSON fields use the form view');
sx(substr_count($hadith, '<details class="json-raw"') === 2, 'book and hadith records keep their JSON behind a button');
sx(str_contains($hadith, 'data-structured data-structured-empty="[]"'), 'hadith list fields use the form view');
sx(substr_count($fiqh, 'data-structured') >= 5, 'fiqh JSON fields use the form view');
sx(!str_contains($fiqh, '(JSON)<textarea') && !str_contains($fiqh, '<label>JSON<textarea'), 'fiqh fields are named in Arabic');
sx(str_contains($articles, 'name="article_operations" dir="ltr" rows="10" required data-structured'), 'article batch uses the form view');
// Import and bulk fields stay plain JSON: they are the import wizard's work.
foreach ([$hadith, $fiqh] as $page) sx(!preg_match('/name="import_payload"[^>]*data-structured/', $page), 'import payloads stay plain');
// The script rewrites a field only after an edit, never saves, and keeps identifiers fixed.
sx(str_contains($js, "textarea[data-structured]") && str_contains($js, 'input.readOnly = true'), 'identifiers are read-only in the form');
sx(!preg_match('/fetch\(|XMLHttpRequest|\.submit\(\)/', substr($js, (int) strpos($js, '// Structured editors'))), 'the form view sends nothing');
echo "admin structured editor checks passed\n";
