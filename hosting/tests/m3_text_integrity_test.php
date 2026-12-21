<?php
declare(strict_types=1);

/*
 * Rendered AR/EN text-integrity regression for the M3 owner screen and the
 * M3 documentation. Rejects mojibake (literal question-mark runs / replacement
 * characters) and checks the real Arabic and English preview-only tab-order
 * labels rendered by m3RenderSection.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';
require_once __DIR__ . '/../admin/m3-view.php';

if (!function_exists('e')) {
    function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('controls')) {
    function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
}

function m3ti(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
putenv('MADAR_M3=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$draft = ['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 1, NULL)')->execute([encode($draft)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'user:1');
$_SESSION = ['m3_preview_token' => str_repeat('c', 48)];

$render = static function (string $lang) use ($db, $owner): string {
    if ($lang === 'en') $_GET['lang'] = 'en'; else unset($_GET['lang']);
    ob_start();
    m3RenderSection($db, $owner, 'm3_release');
    $html = (string) ob_get_clean();
    unset($_GET['lang']);
    return $html;
};

$ar = $render('ar');
$en = $render('en');
foreach (['ar' => $ar, 'en' => $en] as $lang => $html) {
    m3ti(!str_contains($html, "\u{FFFD}"), $lang . ' rendered view has no replacement characters');
    m3ti(preg_match('/\?{3,}/u', $html) !== 1, $lang . ' rendered view has no corrupted question-mark runs');
}
m3ti(str_contains($ar, 'ترتيب تبويبات التطبيق'), 'Arabic tab-order heading renders correctly');
m3ti(str_contains($ar, 'المخصص متاح للمعاينة الخاصة فقط في M3'), 'Arabic preview-only tab-order note renders correctly');
m3ti(str_contains($ar, 'قبل M5'), 'Arabic tab-order M5 deferral note renders correctly');
m3ti(str_contains($ar, 'فتح المعاينة في نافذة خاصة'), 'Arabic preview action renders correctly');
m3ti(str_contains($en, 'Bottom tab order'), 'English tab-order heading renders correctly');
m3ti(str_contains($en, 'Custom tab order is available for private preview only in M3'), 'English preview-only tab-order note renders correctly');
m3ti(str_contains($en, 'before M5'), 'English tab-order M5 deferral note renders correctly');
m3ti(str_contains($en, 'Open preview in a private window'), 'English preview action renders correctly');

// Docs and source must carry real Arabic, not mojibake. Scan the M3 records and
// the two files named in M3-R02-09 plus the updated tracking docs.
$root = dirname(__DIR__, 2);
$files = [
    'hosting/admin/m3-view.php',
    'hosting/tests/m3_view_test.php',
    'docs/ADMIN_M3_VALIDATION.md',
    'AI_BRIDGE/ADMIN_UPGRADE_OPENCODE.md',
    'AI_BRIDGE/IMPLEMENTATION.md',
    'AI_BRIDGE/TASKS.md',
];
foreach ($files as $relative) {
    $path = $root . '/' . $relative;
    m3ti(is_file($path), 'text-integrity target exists: ' . $relative);
    $contents = (string) file_get_contents($path);
    m3ti(!str_contains($contents, "\u{FFFD}"), $relative . ' has no replacement characters');
    foreach (preg_split('/\R/u', $contents) ?: [] as $lineNo => $line) {
        if (preg_match('/\?{4,}/u', $line) === 1 || preg_match('/[0-9]\?[0-9]/u', $line) === 1) {
            throw new RuntimeException('FAILED: corrupted Arabic/question-mark text in ' . $relative . ':' . ($lineNo + 1) . ' -> ' . $line);
        }
    }
}
$docs = (string) file_get_contents($root . '/docs/ADMIN_M3_VALIDATION.md');
$handoff = (string) file_get_contents($root . '/AI_BRIDGE/ADMIN_UPGRADE_OPENCODE.md');
foreach (range(1, 9) as $index) {
    $id = sprintf('M3-R02-%02d', $index);
    m3ti(str_contains($docs, $id), 'M3 validation record contains ' . $id);
    m3ti(str_contains($handoff, $id), 'OpenCode handoff contains ' . $id);
}
m3ti(str_contains($docs, 'GATE-M3') && str_contains($docs, 'NOT_VERIFIED'), 'GATE-M3 stays NOT_VERIFIED in validation record');
m3ti(!str_contains($docs, 'GATE-M3 = DONE') && !str_contains($docs, 'GATE-M3: DONE'), 'validation record never self-issues GATE-M3 DONE');
$appIndex = (string) file_get_contents($root . '/apps/mobile/web/index.html');
m3ti(str_contains($appIndex, '<meta name="referrer" content="no-referrer">'), 'Flutter Web entry suppresses Referer globally (preview token never leaks)');
echo "M3 rendered-text and encoding integrity checks passed (AR/EN + docs/source)\n";
