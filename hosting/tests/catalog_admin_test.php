<?php
declare(strict_types=1);
// The five new dashboard pages must render against a real (synthetic) database.
// The view helpers normally come from index.php; minimal stubs keep this a unit test.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/catalog-admin.php';

if (!function_exists('e')) { function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('controls')) { function controls(string $action, int $revision = 0): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; } }
if (!function_exists('route')) { function route(string $section, string $topic = '', string $item = ''): string { return '/admin/?section=' . rawurlencode($section); } }

function cacheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute(['{}', '{}']);
$user = ['id' => 1, 'role' => 'owner', 'username' => 'test'];
foreach (['catalog' => 'كتالوج المحتوى', 'relationships' => 'مدير العلاقات', 'topics' => 'الموضوعات',
    'graph' => 'مستكشف الشبكة المعرفية', 'import_center' => 'مركز الاستيراد'] as $section => $needle) {
    ob_start();
    catalogAdminView($db, $user, $section, null);
    $html = (string) ob_get_clean();
    cacheck(strlen($html) > 200, $section . ' page renders');
    cacheck(str_contains($html, $needle) || str_contains($html, 'panel'), $section . ' page has its content');
    cacheck(!preg_match('/Fatal error|Uncaught|Warning:/', $html), $section . ' page has no PHP error output');
}
echo "MCP V2 admin page checks passed\n";
