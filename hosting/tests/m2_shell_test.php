<?php
declare(strict_types=1);

/*
 * M2 shell and admin checks: REQ-201 plus rendering of all M2 pages and
 * fallback behaviour under a damaged consumer theme.
 */

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/admin-nav.php';
require_once __DIR__ . '/../admin/m2-view.php';

if (!function_exists('e')) {
    function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('controls')) {
    function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
}
if (!function_exists('route')) {
    function route(string $section, string $topic = '', string $item = ''): string { return './?section=' . rawurlencode($section) . ($item !== '' ? '&edit=' . rawurlencode($item) : ''); }
}

function m2s(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

// Language, navigation and role visibility.
m2s(adminLanguage([], []) === 'ar', 'Arabic RTL is default');
m2s(adminLanguage([], ['lang' => 'en']) === 'en', 'query lang=en switches to English LTR');
m2s(adminLanguage(['madar_admin_lang' => 'en'], []) === 'en', 'language cookie remembered');
m2s(adminLanguage(['madar_admin_lang' => 'xx'], []) === 'ar', 'unknown language falls back to Arabic');
m2s(adminTranslateLabel('الرئيسية', 'en') === 'Home' && adminTranslateLabel('الرئيسية', 'ar') === 'الرئيسية', 'label translation map');

$allSections = [
    'home' => 'الرئيسية', 'review' => 'قائمة المراجعة', 'chatgpt' => 'ChatGPT و Claude', 'journeys' => 'مراجعة الرحلات', 'history' => 'سجل النشر',
    'daily' => 'أذكار اليوم', 'adhkar_groups' => 'مجموعات الأذكار', 'daily_duas' => 'دعاء اليوم', 'merits' => 'فضائل الذكر', 'hisn' => 'حصن المسلم', 'duas' => 'الأدعية القرآنية', 'widget_content' => 'محتوى الويدجت',
    'reciters' => 'القراء', 'tafsir' => 'إدارة التفاسير', 'library_sections' => 'أقسام المكتبة', 'library_promo' => 'بطاقات المكتبة', 'stories' => 'قصص الأنبياء', 'names' => 'أسماء الله الحسنى', 'hadith_editor' => 'موسوعة الحديث النبوي', 'fiqh_editor' => 'إدارة الفقه المقارن', 'articles' => 'المقالات', 'story_titles' => 'عناوين القصص', 'episode_texts' => 'نصوص الحلقات',
    'journeys' => 'مراجعة الرحلات', 'tafsir_journey' => 'ختمة التفسير', 'academy' => 'الأكاديمية', 'catalog' => 'كتالوج المحتوى', 'relationships' => 'مدير العلاقات', 'topics' => 'الموضوعات والتصنيف', 'graph' => 'مستكشف الشبكة المعرفية',
    'import_wizard' => 'معالج الاستيراد', 'import_center' => 'مركز الاستيراد', 'appearance' => 'الثيم والألوان', 'app_settings' => 'إعدادات التطبيق', 'releases' => 'إصدارات التطبيق',
    'reports' => 'البلاغات والاقتراحات', 'users' => 'المستخدمون', 'audit' => 'سجل التعديلات', 'cloud' => 'التخزين السحابي', 'account' => 'حسابي',
    'cms_registry' => 'سجل المحتوى الموحد', 'design_studio' => 'استوديو التصميم', 'workspace' => 'مساحة التحرير', 'bulk_center' => 'العمليات الجماعية', 'recycle_bin' => 'الأرشيف وسلة المحذوفات',
];
$librarySections = defaultSections();
$navEn = adminNavigation($allSections, $librarySections, static fn (string $s): bool => true, [], 'en');
$linksEn = adminNavLinks($navEn);
$bySection = array_column($linksEn, null, 'section');
m2s(($navEn['home']['label'] ?? '') === 'Home' && ($navEn['content']['label'] ?? '') === 'Content' && ($navEn['look']['label'] ?? '') === 'App look', 'English area labels');
m2s(($bySection['design_studio']['label'] ?? '') === 'Design Studio', 'English M2 Design Studio label');
m2s(in_array('workspace', array_keys($bySection), true) && in_array('bulk_center', array_keys($bySection), true) && in_array('recycle_bin', array_keys($bySection), true) && in_array('cms_registry', array_keys($bySection), true), 'M2 pages reachable in navigation');
m2s(adminSearch($linksEn, 'Design Studio') !== [] && adminSearch($linksEn, 'Editing workspace') !== [], 'English navigation searchable');
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'o', 'disabled' => 0];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'e', 'disabled' => 0];
$editorNav = adminNavigation($allSections, $librarySections, static fn (string $s): bool => canSee($editor, $s), [], 'en');
$editorLinks = array_column(adminNavLinks($editorNav), 'section');
m2s(!in_array('design_studio', $editorLinks, true), 'editor cannot see owner-only Design Studio');
m2s(in_array('workspace', $editorLinks, true) && in_array('recycle_bin', $editorLinks, true), 'editor sees workspace and recycle bin');
m2s(!allowedAction($editor, 'm2_theme_create', 'design_studio') && !allowedAction($editor, 'm2_theme_import', 'design_studio'), 'editor denied Design Studio writes');
m2s(allowedAction($editor, 'm2_workspace_save', 'workspace') && allowedAction($editor, 'm2_workspace_autosave', 'workspace'), 'editor allowed draft workspace writes');
m2s(allowedAction($owner, 'm2_theme_create', 'design_studio') && allowedAction($owner, 'm2_recycle_purge', 'recycle_bin'), 'owner allowed M2 owner actions');

// Shell source and responsive/keyboard/appearance wiring.
$index = (string) file_get_contents(__DIR__ . '/../admin/index.php');
m2s(str_contains($index, 'adminLanguage') && str_contains($index, '$adminLang === \'en\' ? \'ltr\' : \'rtl\'') && str_contains($index, 'm2-lang-switch'), 'shell supports Arabic RTL / English LTR switch');
m2s(str_contains($index, 'm2RenderSection') && str_contains($index, 'm2.js'), 'M2 pages and script wired conditionally');
$js = (string) file_get_contents(__DIR__ . '/../admin/admin.js');
m2s(str_contains($js, "event.key === '/'") && str_contains($js, "key === 'm'") && str_contains($js, "key === 't'") && str_contains($js, "key === 'l'"), 'keyboard commands /, Alt+M, Alt+T, Alt+L');
m2s(str_contains($js, 'event.ctrlKey') && str_contains($js, "event.code === 'KeyK'"), 'Ctrl+K command remains');
$m2js = (string) file_get_contents(__DIR__ . '/../admin/m2.js');
m2s(str_contains($m2js, 'localStorage') && str_contains($m2js, 'beforeunload') && str_contains($m2js, 'm2_workspace_autosave') && str_contains($m2js, 'fetch('), 'autosave script persists local recovery and warns on unload');
m2s(!str_contains($m2js, 'innerHTML') && !str_contains($m2js, 'eval('), 'autosave script avoids HTML injection/eval');
m2s(str_contains($m2js, 'EDITABLE_FIELDS') && str_contains($m2js, 'generationAtStart') && str_contains($m2js, 'savedGeneration')
    && str_contains($m2js, 'generation === generationAtStart') && str_contains($m2js, "window.addEventListener('online'")
    && str_contains($m2js, 'navigator.onLine') && str_contains($m2js, 'result.stale') && str_contains($m2js, 'event.newValue === null'),
    'autosave handles edit generation, slower responses, reconnect, stale conflicts and two tabs');
m2s(str_contains($m2js, 'encodeURIComponent(user)') && str_contains($m2js, 'encodeURIComponent(record)')
    && str_contains($m2js, 'encodeURIComponent(baseRevision)') && str_contains($m2js, 'never restore hidden/security/review fields'),
    'local recovery keys separate user/record/revision and restore only allowlisted draft fields');
$css = (string) file_get_contents(__DIR__ . '/../admin/dashboard.css');
m2s(str_contains($css, '@media (max-width: 68rem)') && str_contains($css, '@media (max-width: 43rem)') && str_contains($css, '.m2-studio-grid') && str_contains($css, '.m2-workspace-grid'), 'responsive shell and M2 layouts exist');
m2s(str_contains($css, ':root[data-theme="dark"]') && str_contains($css, '@media (prefers-color-scheme: dark)'), 'admin light/dark appearance kept independent');
m2s(str_contains((string) file_get_contents(__DIR__ . '/../admin/m2-design-defaults.php'), 'M2_DESIGN_TOKENS_SHA256') && preg_match('/file_put_contents|fopen\\(|unlink\\(/', (string) file_get_contents(__DIR__ . '/../admin/m2.php')) === 0, 'design assets remain compiled and Studio writes no repository files');

// Render every M2 page against synthetic data; a damaged theme must not break the admin panel.
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$article = [
    'id' => 'art-shell', 'categoryId' => 'repentance',
    'title' => ['ar' => 'مقال تجريبي', 'en' => 'Synthetic article'],
    'description' => ['ar' => 'وصف', 'en' => 'Description'],
    'body' => ['ar' => 'نص المقال', 'en' => 'Body text'],
    'references' => ['ar' => '', 'en' => ''], 'tags' => ['ar' => [], 'en' => []], 'relatedIds' => [],
    'source' => null, 'coverImage' => null, 'order' => 0, 'featured' => false, 'createdAt' => 1, 'updatedAt' => 1,
];
$draft = ['schemaVersion' => 1, 'library' => ['articles' => [$article], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1]];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 3, NULL)')->execute([encode($draft)]);
m2Tables($db);
m2ThemeEnsureDefaults($db, 'user:1');
// Insert a deliberately damaged theme row.
$db->prepare("INSERT INTO m2_theme_documents(id,name_ar,name_en,base_profile,status,body,revision,created_at,updated_at,created_by,updated_by) VALUES('th-broken','مكسور','Broken','regular-light','draft','{\"schemaVersion\":1}',1,1,1,'test','test')")->execute();
$validTheme = m2ThemeCreate($db, $owner, 'ثيم صالح', 'Valid theme', 'regular-light');
$stubDb = $db;
// Archive bin sample (without removing art-shell) so restore/purge UI renders.
$db->prepare("INSERT INTO m2_recycle_bin(content_type, record_id, snapshot, position, status, archived_at, archived_by) VALUES('article','art-archived-sample',?,0,'archived',?,?)")
    ->execute([encode($article + ['id' => 'art-archived-sample']), time(), 'user:1']);
$pages = [
    'cms_registry' => [],
    'workspace' => ['edit' => 'art-shell'],
    'bulk_center' => [],
    'recycle_bin' => [],
    'design_studio' => ['theme' => 'th-broken', 'profile' => 'ramadan-dark', 'plang' => 'en', 'pmode' => 'dark'],
];
foreach ($pages as $section => $gets) {
    $_GET = ['section' => $section] + $gets;
    ob_start();
    m2RenderSection($stubDb, $owner, $section, 3, []);
    $html = (string) ob_get_clean();
    m2s(strlen($html) > 150, $section . ' renders substantial HTML');
    m2s(!preg_match('/Fatal error|Uncaught|Warning:|Notice:/', $html), $section . ' renders without PHP errors');
    if ($section === 'workspace') m2s(str_contains($html, 'data-m2-autosave') && str_contains($html, 'name="title[ar]"') && str_contains($html, 'name="title[en]"') && str_contains($html, 'm2_workspace_save')
        && str_contains($html, 'data-m2-user="user:1"') && str_contains($html, 'data-m2-privacy="editable-draft-fields-only"') && str_contains($html, 'سياسة النسخة المحلية'),
        'workspace renders bilingual editor, autosave hook and local privacy policy');
    if ($section === 'design_studio') m2s(str_contains($html, 'data-profile="ramadan-dark"') && str_contains($html, 'th-broken') && str_contains($html, 'مستند الثيم تالف'), 'damaged theme renders warning and isolated preview fallback');
    if ($section === 'design_studio') m2s(str_contains($html, 'لقطة المظهر الفعلي للمكتبة') && str_contains($html, 'm2_asset=icon-master.svg') && str_contains($html, 'icon-master.svg'), 'studio shows immutable legacy snapshot and actual supported SVG asset preview');
    if ($section === 'design_studio') m2s(str_contains($html, 'm2_theme_recover'), 'corrupted-theme recovery control renders without assuming a draft editor');
    if ($section === 'bulk_center') m2s(str_contains($html, 'm2_bulk_export=rights') && str_contains($html, 'm2_bulk_preview') && str_contains($html, 'm2_bulk_export=all'), 'bulk page renders preview/export controls for owner');
    if ($section === 'recycle_bin') m2s(str_contains($html, 'm2_recycle_restore') && str_contains($html, 'm2_recycle_archive') && str_contains($html, 'name="confirm" value="yes" required') && str_contains($html, 'حذف نهائي مؤكد'), 'recycle page renders archive/restore and explicit purge confirmation');
    if ($section === 'cms_registry') m2s(str_contains($html, 'article') && str_contains($html, 'المسؤول') && str_contains($html, 'سجل الوسائط') && str_contains($html, 'مجال متخصص') && str_contains($html, 'حفظ الفلاتر الحالية') && str_contains($html, 'تحرير M2'), 'registry renders types, ownership/editability, media, specialized domains and saved filters');
}
// Valid draft theme renders identity/logo editing fields.
$_GET = ['section' => 'design_studio', 'theme' => $validTheme['id'], 'plang' => 'en'];
$designDraftHtml = (function () use ($stubDb, $owner): string {
    ob_start(); m2RenderSection($stubDb, $owner, 'design_studio', 3, []); return (string) ob_get_clean();
})();
m2s(str_contains($designDraftHtml, 'name="tagline_ar"') && str_contains($designDraftHtml, 'name="icon_source"')
    && str_contains($designDraftHtml, 'assets[icon-master.svg][mode]') && str_contains($designDraftHtml, 'name="tagline_en"'),
    'valid draft theme renders identity/reference-logo editing as drafts');
m2s(!preg_match('/Fatal error|Uncaught|Warning:|Notice:/', $designDraftHtml), 'valid draft theme view renders without PHP errors');
// Preview CSS for the damaged theme stays in the fallback and never changes admin variables.
$brokenRow = m2ThemeRow($db, 'th-broken');
$fallbackCss = m2ThemePreviewCss($brokenRow['body'] ?? null, 'ramadan-dark', 'en', 'dark');
m2s(str_contains($fallbackCss, '(fallback: invalid/unknown theme)') && str_contains($fallbackCss, '.m2-specimen[data-profile="ramadan-dark"]'), 'broken consumer theme preview falls back to compiled snapshot');
m2s(!str_contains($fallbackCss, ':root'), 'broken theme CSS does not affect admin root variables');

// Editor view hides owner-only export-all and library-section archive option; purge has no form without owner role.
$_GET = ['section' => 'bulk_center'];
$bulkEditorHtml = (function () use ($stubDb, $editor): string {
    ob_start(); m2RenderSection($stubDb, $editor, 'bulk_center', 3, []); return (string) ob_get_clean();
})();
m2s(!str_contains($bulkEditorHtml, 'm2_bulk_export=all') && str_contains($bulkEditorHtml, 'مقصور على المالك'), 'editor is not offered unfiltered export-all');
$_GET = ['section' => 'recycle_bin'];
$recycleEditorHtml = (function () use ($stubDb, $editor): string {
    ob_start(); m2RenderSection($stubDb, $editor, 'recycle_bin', 3, []); return (string) ob_get_clean();
})();
m2s(!str_contains($recycleEditorHtml, '<option value="library_section">') && !str_contains($recycleEditorHtml, 'm2_recycle_purge'), 'editor recycle view hides section option and owner-only purge');

echo "M2 shell and views checks passed (REQ-201 + M2-R02 UI evidence)\n";
