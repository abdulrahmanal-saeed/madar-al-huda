<?php
declare(strict_types=1);
// «معالج الاستيراد»: one picker, the same four steps everywhere, and each kind on the module's own preview and save.
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function st(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$visible = [];
$allowed = [];
function canSee(array $user, string $section): bool { return in_array($section, $GLOBALS['visible'], true); }
function allowedAction(array $user, string $action, string $section): bool { return in_array($action, $GLOBALS['allowed'], true); }
require __DIR__ . '/../admin/import-wizard.php';

st(IMPORT_WIZARD_STEPS === ['المصدر', 'التحقق', 'المعاينة', 'الحفظ كمسودات'], 'four steps in order');

// Step states: before the current step done, the current one marked, after it still to come.
$steps = adminImportSteps(3);
st(substr_count($steps, 'import-step-done') === 2 && substr_count($steps, 'import-step-current') === 1 && substr_count($steps, 'import-step-next') === 1, 'step 3 of 4');
st(substr_count($steps, 'aria-current="step"') === 1, 'one current step');
st(str_contains($steps, 'لا يُنشر شيء منه') && str_contains($steps, 'section=import_wizard'), 'drafts-only note and a way back to the picker');
$failed = adminImportSteps(2, true);
st(str_contains($failed, 'import-step-failed') && !str_contains($failed, 'import-step-current'), 'a failed check stops at step 2');
st(str_contains(adminImportSteps(1), '<span class="import-step-number">١</span>'), 'Arabic step numbers');

// Every kind points at a page and a preview action that exist in the dashboard.
$admin = __DIR__ . '/../admin/';
$sources = '';
foreach (glob($admin . '*.php') as $file) $sources .= file_get_contents($file);
foreach (IMPORT_WIZARD_KINDS as $key => $kind) {
    st(str_contains($sources, "'" . $kind['action'] . "'"), "{$key}: preview action {$kind['action']} exists");
    st(preg_match("/'" . preg_quote($kind['section'], '/') . "' =>/", $sources) === 1, "{$key}: section {$kind['section']} exists");
    if (isset($kind['anchor'])) st(str_contains($sources, 'id="' . $kind['anchor'] . '"'), "{$key}: anchor {$kind['anchor']} exists");
}

// Only the kinds the account may open and preview are offered.
$owner = ['id' => 1, 'role' => 'owner'];
st(importWizardKinds($owner) === [], 'nothing visible, nothing offered');
$visible = ['hadith_editor', 'articles', 'fiqh_editor'];
$allowed = ['hadith_import_preview', 'article_preview'];
$kinds = importWizardKinds($owner);
st(array_keys($kinds) === ['hadith', 'articles'], 'visible and allowed only');
st($kinds['hadith']['href'] === './?section=hadith_editor&tab=import', 'hadith link');
st($kinds['articles']['href'] === './?section=articles&import=1#article-import', 'articles link with anchor');

// The wizard page has no form: it only links to each module's own import.
$user = $owner;
$active = true;
ob_start();
require $admin . 'import-wizard-view.php';
$page = ob_get_clean();
st(!str_contains($page, '<form') && substr_count($page, 'class="import-kind"') === 2, 'picker lists two kinds, no form');

// Wired into the dashboard: a section, a nav entry first in «الاستيراد», and steps on each module's import area.
$index = file_get_contents($admin . 'index.php');
st(str_contains($index, "'import_wizard' => 'معالج الاستيراد'") && str_contains($index, "require __DIR__ . '/import-wizard-view.php'"), 'section wired');
st(str_contains(file_get_contents($admin . 'admin-nav.php'), "'import' => ['الاستيراد', 'كل أنواع الاستيراد من باب واحد', ['import_wizard'"), 'first in the import page of the menu');
foreach (['hadith-admin-view.php', 'fiqh-admin-view.php', 'academy-admin-view.php', 'articles-view.php', 'catalog-admin.php'] as $file) {
    st(str_contains(file_get_contents($admin . $file), 'adminImportSteps('), "{$file} shows the steps");
}
echo "admin import wizard tests passed\n";
