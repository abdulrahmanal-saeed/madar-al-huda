<?php
declare(strict_types=1);

/*
 * M3 admin view renders owner-only controls without leaking private material.
 * Synthetic SQLite only.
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

function m3v(bool $ok, string $message): void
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
m3PairCreate($db, $owner, 'زوج تجريبي', 'Test pair', 'compiled-regular-light', 'compiled-regular-dark');
$_SESSION = ['m3_preview_token' => str_repeat('a', 48)];
$now = time();
$insertRelease = $db->prepare('INSERT INTO m3_releases(generation, channel, platform, renderer, schema_version, min_app_build, key_id, manifest_json, payload_json, payload_sha256, manifest_sha256, signature, status, created_at, created_by, activated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$insertRelease->execute([1, 'play', 'android', 'flutter', 1, 0, 'test-key', '{}', '{}', str_repeat('a', 64), str_repeat('b', 64), 'sig', 'staged', $now, 'user:1', null]);
$insertRelease->execute([2, 'play', 'android', 'flutter', 1, 0, 'test-key', '{}', '{}', str_repeat('c', 64), str_repeat('d', 64), 'sig', 'published', $now, 'user:1', $now]);

ob_start();
m3RenderSection($db, $owner, 'm3_release');
$html = (string) ob_get_clean();
m3v(str_contains($html, 'm3_home_move') && str_contains($html, 'm3_home_duplicate') && str_contains($html, 'm3_home_title'), 'Home editor controls rendered');
m3v(str_contains($html, 'm3_release_create') && str_contains($html, 'm3_release_activate') && str_contains($html, 'm3_release_rollback'), 'signed release controls rendered');
m3v(str_contains($html, 'm3_key_register') && str_contains($html, 'm3_key_rotate') && str_contains($html, 'm3_pair_activate'), 'key rotation and paired theme controls rendered');
m3v(str_contains($html, 'm3_features_save') && str_contains($html, 'm3_update_policy_save') && str_contains($html, 'm3_search_save'), 'feature, maintenance, update and search controls rendered');
m3v(str_contains($html, 'm3-preview-frame') && str_contains($html, 'src="/?m3_preview=' . str_repeat('a', 48)), 'private preview frame points at the real Flutter Web root with the token');
m3v(!str_contains($html, 'src="/app/'), 'private preview never targets the shared-link /app/ landing page');
m3v(str_contains($html, 'src="/?m3_preview=') && str_contains($html, 'referrerpolicy="no-referrer"'), 'preview iframe uses same-origin root and suppresses referrer');
m3v(str_contains($html, 'ترتيب التبويبات المخصص متاح للمعاينة الخاصة فقط في M3') && str_contains($html, 'قبل M5'), 'Arabic preview-only tab-order deferral note renders intact');
m3v(preg_match('/\?{3,}/', $html) !== 1, 'Arabic/English owner view has no corrupted question-mark text');
m3v(str_contains($html, '?feed=m3-config') && str_contains($html, 'channel=play'), 'public signed feed selector documented');
m3v(!str_contains($html, 'PRIVATE KEY') && !str_contains($html, 'MADAR_M3_SIGNING_KEY='), 'view never prints private key material or env value');
m3v(str_contains($html, 'm3_draft_save'), 'full draft save available');

// Broken consumer theme does not break the M3 owner controls.
$db->prepare("INSERT INTO m2_theme_documents(id,name_ar,name_en,base_profile,status,body,revision,created_at,updated_at,created_by,updated_by) VALUES('th-broken','x','Broken','regular-light','draft','{\"schemaVersion\":1}',1,1,1,'test','test')")->execute();
ob_start();
m3RenderSection($db, $owner, 'm3_release');
$html2 = (string) ob_get_clean();
m3v(str_contains($html2, 'm3_release_create'), 'M3 view remains usable after a damaged consumer theme');

// An accidental /app/ environment value is normalized back to the real web root.
putenv('MADAR_M3_WEB_URL=/app/');
ob_start();
m3RenderSection($db, $owner, 'm3_release');
$htmlApp = (string) ob_get_clean();
m3v(str_contains($htmlApp, 'src="/?m3_preview=' . str_repeat('a', 48)) && !str_contains($htmlApp, 'src="/app/'), 'legacy /app/ override cannot replace the real Flutter Web preview route');
putenv('MADAR_M3_WEB_URL');

// Real English render stays intact and carries the same deferral note.
$_GET['lang'] = 'en';
ob_start();
m3RenderSection($db, $owner, 'm3_release');
$htmlEn = (string) ob_get_clean();
unset($_GET['lang']);
m3v(str_contains($htmlEn, 'Bottom tab order') && str_contains($htmlEn, 'Custom tab order is available for private preview only in M3'), 'English tab-order deferral note renders intact');
m3v(str_contains($htmlEn, 'Private Flutter preview') && preg_match('/\?{3,}/', $htmlEn) !== 1, 'English rendered text has no corrupted question-mark runs');

putenv('MADAR_M3=0');
ob_start();
m3RenderSection($db, $owner, 'm3_release');
$disabled = (string) ob_get_clean();
m3v(str_contains($disabled, 'غير مفعّلة') || str_contains(strtolower($disabled), 'not enabled'), 'disabled M3 view refuses controls');
echo "M3 view checks passed\n";
