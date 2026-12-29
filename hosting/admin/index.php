<?php
declare(strict_types=1);

const MADAR_ADMIN = true;
const MADAR_JOURNEYS_DASHBOARD = true;

ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if (($_GET['privacy'] ?? '') === '1') {
    require __DIR__ . '/privacy-public.php';
}
if (($_GET['feed'] ?? '') === 'privacy') {
    require __DIR__ . '/privacy-feed.php';
}
require __DIR__ . '/content.php';
require __DIR__ . '/bulk.php';
require_once __DIR__ . '/content-news.php';
require __DIR__ . '/advanced.php';
require __DIR__ . '/appearance.php';
require __DIR__ . '/sections.php';
require __DIR__ . '/library-media.php';
require __DIR__ . '/storage.php';
require __DIR__ . '/stories.php';
require __DIR__ . '/apk-signature.php';
require __DIR__ . '/releases.php';
require __DIR__ . '/account.php';
require_once __DIR__ . '/diff.php';
require __DIR__ . '/manage.php';
require __DIR__ . '/governance.php';
require __DIR__ . '/reports.php';
require __DIR__ . '/agent.php';
require __DIR__ . '/catalog-admin.php';
require __DIR__ . '/fiqh-admin.php';
require __DIR__ . '/fiqh-public.php';
require_once __DIR__ . '/minbar.php';
require __DIR__ . '/articles-public.php';
require __DIR__ . '/fiqh-web.php';
require __DIR__ . '/hadith-admin.php';
require __DIR__ . '/academy-admin.php';
require __DIR__ . '/cloud-admin.php';
require __DIR__ . '/tafsir-admin.php';
require_once __DIR__ . '/tafsir-journey-admin.php';
require_once __DIR__ . '/journeys-admin.php';
require_once __DIR__ . '/library-m4-admin.php';
require_once __DIR__ . '/media-admin.php';
require_once __DIR__ . '/publication-admin.php';
require_once __DIR__ . '/campaign-admin.php';
require_once __DIR__ . '/screen-admin.php';
require_once __DIR__ . '/design-admin.php';
require_once __DIR__ . '/site-admin.php';
require_once __DIR__ . '/news-admin.php';
require_once __DIR__ . '/support-admin.php';
require_once __DIR__ . '/books-admin.php';
require_once __DIR__ . '/books-public.php';
require_once __DIR__ . '/ops-admin.php';
require_once __DIR__ . '/quran-m4-admin.php';
require_once __DIR__ . '/defaults-m4-admin.php';
require_once __DIR__ . '/worship-m4-admin.php';
require_once __DIR__ . '/journeys-public.php';
require_once __DIR__ . '/pilot-review.php';
require_once __DIR__ . '/tafsir-public.php';
require_once __DIR__ . '/hadith-feed.php';
require_once __DIR__ . '/academy-feed.php';
require_once __DIR__ . '/academy-feed-v3.php';
require_once __DIR__ . '/episode-texts.php';
require_once __DIR__ . '/admin-nav.php';
require_once __DIR__ . '/season-dates.php';
require_once __DIR__ . '/home.php';
require_once __DIR__ . '/status-ui.php';
require_once __DIR__ . '/import-wizard.php';
require_once __DIR__ . '/m2.php';
require_once __DIR__ . '/m3.php';
require_once __DIR__ . '/admin-session.php';
require_once __DIR__ . '/m4-screen.php';

try {
    $db = database();
    // The private screen preview: its page and files end here; its feeds go on below with a private copy of the store.
    if (m4ScreenPath() !== null) $db = m4ScreenServe($db);
    if (isset($_GET['fiqh_page'])) serveFiqhWeb($db,$_GET['fiqh_page'],$_GET['fiqh_slug'] ?? '');
    if (isset($_GET['library_media'])) {
        serveLibraryMedia($db, $_GET['library_media']);
    }

    // OAuth callback is handled after session_start() so state/PKCE can be verified safely.
    if (($_GET['feed'] ?? '') === 'content-news') serveContentNews($db);
    if (in_array($_GET['feed'] ?? '', ['pilot-lessons', 'pilot-review', 'pilot-add'], true)) servePilot($db, (string) $_GET['feed']);
    if (($_GET['feed'] ?? '') === 'pilot-audio') servePilotAudioUpload($db);
    if (($_GET['feed'] ?? '') === 'pilot-audio-play') servePilotReviewerAudio($db, $_GET);
    if (($_GET['feed'] ?? '') === 'tafsir-manifest') tafsirServeManifest($db);
    if (($_GET['feed'] ?? '') === 'tafsir') tafsirServeAyah($db);
    if (($_GET['feed'] ?? '') === 'tafsir-search') tafsirServeSearch($db);
    if (($_GET['feed'] ?? '') === 'fiqh') serveFiqhFeed($db);
    if (($_GET['feed'] ?? '') === 'articles') serveArticleFeed($db, null, ($_GET['reader'] ?? '') === '2' ? 2 : 1);
    if (opsEnabled() && in_array($_GET['feed'] ?? '', BOOK_FEEDS, true)) serveBooksFeed($db, (string) $_GET['feed'], $_GET);
    if (in_array($_GET['feed'] ?? '', ['journeys', 'journey-session'], true)) serveJourneysFeed($db, (string) $_GET['feed'], $_GET);
    if (($_GET['feed'] ?? '') === 'hadith-manifest') serveHadithManifest($db);
    if (($_GET['feed'] ?? '') === 'hadith-package') serveHadithPackage($db);
    if (in_array($_GET['feed'] ?? '', ['hadith-books', 'hadith-daily-ids', 'hadith-book', 'hadith-entries', 'hadith-record', 'hadith-position', 'hadith-search'], true)) {
        serveHadithFeed($db, $_GET['feed'], $_GET, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_SERVER['HTTP_IF_NONE_MATCH'] ?? null);
    }
    if (in_array($_GET['feed'] ?? '', ['academy-manifest', 'academy-part', 'academy-exam', 'academy-grade', 'academy-track', 'academy-lesson'], true)) {
        // Protocol 3 delivers one track page or one lesson at a time; protocol 2 stays for the clients that shipped.
        $feed = (string) $_GET['feed'];
        if (in_array($feed, ['academy-track', 'academy-lesson'], true) || ($feed === 'academy-manifest' && (string) ($_GET['v'] ?? '') === '3')) {
            serveAcademyV3($db, $feed, $_GET, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_SERVER['HTTP_IF_NONE_MATCH'] ?? null);
        }
        serveAcademyFeed($db, $feed, $_GET, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_SERVER['HTTP_IF_NONE_MATCH'] ?? null,
            ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? (string) file_get_contents('php://input', false, null, 0, 65537) : null);
    }
    if (in_array($_GET['feed'] ?? '', ACADEMY_CATALOG_FEEDS, true)) {
        serveAcademyCatalog($db, (string) $_GET['feed'], $_GET, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_SERVER['HTTP_IF_NONE_MATCH'] ?? null,
            ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? (string) file_get_contents('php://input', false, null, 0, 65537) : null);
    }
    if (in_array($_GET['feed'] ?? '', ['quran-edition', 'quran-edition-file'], true)) {
        serveQuranEdition($db, (string) $_GET['feed'], $_GET, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_SERVER['HTTP_IF_NONE_MATCH'] ?? null);
    }
    if (($_GET['feed'] ?? '') === 'academy-media') serveAcademyMedia($db, $_GET['id'] ?? null);
    if (in_array($_GET['feed'] ?? '', ['episode-texts', 'episode-text'], true)) serveEpisodeTexts($db, $_GET['feed']);
    if (isset($_GET['article'])) serveArticlePage($db,$_GET['article'],$_GET['lang']??'ar');
    if (in_array($_GET['feed'] ?? '', ['library-manifest', 'library-part'], true)) serveLibraryV2($db);
    if (($_GET['feed'] ?? '') === 'library') {
        serveFeed($db);
    }
    if (($_GET['feed'] ?? '') === 'm3-config') {
        $m3Build = filter_var($_GET['build'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2100000000]]);
        $m3Schema = filter_var($_GET['schema'] ?? M3_SCHEMA_VERSION, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        m3ServeConfigFeed($db, [
            'channel' => is_string($_GET['channel'] ?? null) ? $_GET['channel'] : '',
            'platform' => is_string($_GET['platform'] ?? null) ? $_GET['platform'] : '',
            'renderer' => is_string($_GET['renderer'] ?? null) ? $_GET['renderer'] : 'flutter',
            'build' => $m3Build === false ? -1 : $m3Build,
            'schema' => $m3Schema === false ? 0 : $m3Schema,
            'delta' => ($_GET['delta'] ?? null) === '1',
            'base' => is_string($_GET['base'] ?? null) ? $_GET['base'] : '',
        ], (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_SERVER['HTTP_IF_NONE_MATCH'] ?? null, $_SERVER['HTTP_X_IF_NONE_MATCH'] ?? null);
    }
    // The ChatGPT connector (/admin/mcp/<secret>, see .htaccess).
    if (is_string($_GET['mcp'] ?? null)) {
        m1Boot($db);
        serveMcp($db, $_GET['mcp']);
    }
    if (isset($_GET['report'])) {
        reportsTable($db);
        receiveReport($db);
    }
    if (isset($_GET['client_error']) && opsEnabled()) receiveAppError($db);
    // M6-07: a sender follows their own report with its number and code.
    if (isset($_GET['ticket']) && !isset($_GET['section']) && supportEnabled()) serveSupport($db);
    if (isset($_GET['support']) && supportEnabled()) require __DIR__ . '/support-public.php';
    if (($_GET['ci'] ?? '') === 'release') {
        releaseTable($db);
        receiveCiRelease($db);
    }
    if (($_GET['feed'] ?? '') === 'updates' || isset($_GET['apk']) || isset($_GET['updates'])) {
        releaseTable($db);
        if (($_GET['feed'] ?? '') === 'updates') {
            serveReleaseFeed($db, $_GET['channel'] ?? 'dev');
        }
        if (isset($_GET['apk'])) {
            serveApk($db, $_GET['apk']);
        }
        require __DIR__ . '/release-public.php';
    }
    if (m4ScreenPath() !== null) { http_response_code(404); exit; }
} catch (Throwable $error) {
    error_log('Madar admin storage: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'تعذّر فتح مخزن الإدارة.';
    exit;
}

header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; media-src 'self'; font-src 'self'; connect-src 'self'; frame-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('Strict-Transport-Security: max-age=31536000');
adminSessionStart();

function e(string|int $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function route(string $section, string $topic = '', string $item = ''): string
{
    // Only the Quranic duas section is split by topic.
    if ($section !== 'duas') {
        $topic = '';
    }
    return './?' . http_build_query(array_filter([
        'section' => $section, 'topic' => $topic, 'edit' => $item,
        'profile' => $section === 'appearance' && isset($_GET['profile'])
            ? paletteProfile($_GET['profile']) : '',
    ], fn ($value) => $value !== ''));
}

function controls(string $action, ?int $revision = null): void
{
    echo '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
    echo '<input type="hidden" name="action" value="' . e($action) . '">';
    if ($revision !== null) {
        echo '<input type="hidden" name="revision" value="' . e($revision) . '">';
    }
}

/** Downloads are explicit actions under M1: deny cleanly without exposing a stack trace. */
function m1AdminDownloadAuthorized(PDO $db, string $action, string $section): void
{
    if (!m1Enabled()) return;
    try {
        m1Authorize($db, $action, $section);
    } catch (InvalidArgumentException) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'غير مصرّح بهذا التنزيل.';
        exit;
    }
}

/** Requests from the upload page's script expect JSON, not a page. */
function wantsJson(): bool
{
    return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
}

function fieldValue(mixed $value): string
{
    return is_array($value) && $value !== [] ? encode($value) : '';
}

$sections = [
    'minbar' => 'منبر الجمعة',
    'home' => 'الرئيسية', 'review' => 'قائمة المراجعة', 'import_wizard' => 'معالج الاستيراد',
    'daily' => 'أذكار اليوم', 'daily_duas' => 'دعاء اليوم', 'merits' => 'فضائل الذكر',
    'hisn' => 'حصن المسلم', 'duas' => 'الأدعية القرآنية',
    'stories' => 'قصص الأنبياء', 'history' => 'سجل النشر',
    'fiqh' => 'الفقه المقارن', 'fiqh_editor' => 'إدارة الفقه المقارن', 'hadith_editor' => 'موسوعة الحديث النبوي', 'academy' => 'الأكاديمية', 'articles' => 'المقالات',
    'names' => 'أسماء الله الحسنى', 'reciters' => 'القراء',
    'appearance' => 'الثيم والألوان', 'library_sections' => 'أقسام المكتبة',
    'releases' => 'إصدارات التطبيق', 'app_settings' => 'إعدادات التطبيق', 'season_dates' => 'مواعيد رمضان والعيد', 'widget_content' => 'محتوى الويدجت', 'library_promo' => 'بطاقات المكتبة',
    'story_titles' => 'عناوين القصص', 'episode_texts' => 'نصوص الحلقات', 'adhkar_groups' => 'مجموعات الأذكار',
    'reports' => 'البلاغات والاقتراحات', 'chatgpt' => 'ChatGPT و Claude',
    'users' => 'المستخدمون', 'audit' => 'سجل التعديلات', 'account' => 'حسابي', 'cloud' => 'التخزين السحابي',
    'catalog' => 'كتالوج المحتوى', 'relationships' => 'مدير العلاقات', 'topics' => 'الموضوعات والتصنيف',
    'graph' => 'مستكشف الشبكة المعرفية', 'import_center' => 'مركز الاستيراد',
    'tafsir' => 'إدارة التفاسير', 'pilot' => 'مراجعة الدروس التجريبية',
];
if (qtjAdminEnabled()) $sections['tafsir_journey'] = 'ختمة التفسير';
if (jrnAdminEnabled()) $sections['journeys'] = 'مراجعة الرحلات';
$sections['library_catalog'] = 'المكتبة: السلاسل والمقالات والحديث';
$sections['media_center'] = 'مركز الوسائط';
$sections['publication'] = 'مواعيد النشر';
$sections['campaigns'] = 'المواسم والحملات';
$sections['screens'] = 'محرر الشاشات';
$sections['app_look'] = 'شكل التطبيق';
$sections['site'] = 'الموقع';
$sections['notifications'] = 'الإشعارات';
if (supportEnabled()) $sections['reports'] = 'الدعم والبلاغات';
$sections += opsPages() + (opsEnabled() ? M7_PAGES : []);
$sections['quran_catalog'] = 'القرآن: المصاحف والقراء والترجمات والخدمة';
$sections['defaults_catalog'] = 'الإعدادات الافتراضية والتقويم';
$sections['worship_catalog'] = 'الأذكار والأدعية والحصن والأسماء والزكاة';
if (m2Enabled()) {
    $sections['cms_registry'] = 'سجل المحتوى الموحد';
    $sections['design_studio'] = 'استوديو التصميم';
    $sections['workspace'] = 'مساحة التحرير';
    $sections['bulk_center'] = 'العمليات الجماعية';
    $sections['recycle_bin'] = 'الأرشيف وسلة المحذوفات';
}
if (m3Enabled()) {
    $sections['m3_release'] = 'إصدار وتكوين Google Play';
}
$section = $_GET['section'] ?? 'home';
if (!is_string($section) || !isset($sections[$section])) {
    $section = 'home';
}
$topic = $_GET['topic'] ?? 'forgiveness';
if (!is_string($topic) || !isset(topics()[$topic])) {
    $topic = 'forgiveness';
}
usersTable($db);
auditTable($db);
m1Boot($db);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$active = adminSessionActive();
if ($active && m1Enabled() && !m1Session($db)) {
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
    $active = false;
}
if ($active && m1Enabled() && empty($_SESSION['mfa_at']) &&
    ($section !== 'account' || array_diff(array_keys($_GET), ['section']))) {
    header('Location: ' . route('account'), true, 303);
    exit;
}
if ($active) {
    $_SESSION['seen_at'] = time();
    if (is_string($_GET['job'] ?? null)) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            $file = driveJobFile($_GET['job']);
            echo is_file($file) ? (string) file_get_contents($file) : encode(['state' => 'waiting']);
        } catch (Throwable) {
            http_response_code(400);
            echo encode(['state' => 'failed']);
        }
        exit;
    }
    if (isset($_GET['preview_css'])) {
        servePreviewCss(json_decode(library($db)['draft'], true, 64, JSON_THROW_ON_ERROR));
    }
}
$setup = accountPassword($db) === false;
$user = $active ? (m1Enabled() ? m1Session($db) : userById($db, (int) ($_SESSION['user'] ?? 1))) : null;
if ($active && $user === null) {
    // The account was disabled or removed: end this session.
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
    $active = false;
}
if (($_GET['feed'] ?? '') === 'm3-preview') {
    m3ServePreviewResponse(m3PreviewResponse($db, is_string($_GET['token'] ?? null) ? $_GET['token'] : '', $user));
}
if (isset($_GET['quran_edition_preview'])) {
    if (!$active || $user === null || ($user['role'] ?? null) !== 'owner') { http_response_code(403); exit; }
    serveQuranEditionPreview((string) (is_string($_GET['quran_edition_preview']) ? $_GET['quran_edition_preview'] : ''), is_string($_GET['key'] ?? null) ? $_GET['key'] : '', (int) (is_string($_GET['version'] ?? null) ? $_GET['version'] : 0), (int) (is_string($_GET['page'] ?? null) ? $_GET['page'] : 0));
}
if (($_GET['section'] ?? '') === 'media_center' && is_string($_GET['file'] ?? null)) {
    if (!$active || $user === null || ($user['role'] ?? null) !== 'owner') { http_response_code(403); exit; }
    m1AdminDownloadAuthorized($db, 'media_file', 'media_center');
    mediaServe($db, $_GET['file'], (int) (is_string($_GET['v'] ?? null) ? $_GET['v'] : ''), isset($_GET['download']));
}
// M7-07: a small drawing of an icon or a widget look, for the campaign page.
if (is_string($_GET['look_art'] ?? null)) {
    $png = $active && $user !== null && ($user['role'] ?? null) === 'owner' && opsEnabled() ? lookArt($_GET['look_art']) : null;
    if ($png === null) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: private, max-age=86400');
    exit($png);
}
// M6: a page of the website drawn from a draft, for the owner who opened the preview.
if (is_string($_GET['site_view'] ?? null)) {
    if (!$active || $user === null || ($user['role'] ?? null) !== 'owner') { http_response_code(403); exit; }
    siteServeView($db, $user, $_GET['site_view'], is_string($_GET['path'] ?? null) ? $_GET['path'] : '/ar/', ($_GET['look'] ?? '') === 'dark');
}
if (($_GET['feed'] ?? '') === 'pilot-audio-owner') {
    if (!$active || $user === null || ($user['role'] ?? null) !== 'owner') { http_response_code(403); exit; }
    servePilotOwnerAudio($db, $user, $_GET);
}
// OAuth requires an authenticated owner and a persisted session. A same-origin
// POST/303/GET separates the form submission from the external navigation,
// keeping the restrictive form-action CSP intact.
if (in_array($_GET['cloud_oauth'] ?? '', ['authorize', 'callback'], true)) {
    if (!$active || $user === null || !allowedAction($user, 'cloud_connect', 'cloud')) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'سجّل الدخول بحساب المالك ثم أعد محاولة الربط.';
        exit;
    }
    if (m1Enabled() && (empty($user['totp_secret']) || ($_SESSION['mfa_at'] ?? 0) < time()-600)) {
        http_response_code(403);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    if ($_GET['cloud_oauth'] === 'authorize') {
        try {
            $authorizationUrl = cloudPendingAuthorizationUrl($user);
        } catch (Throwable $failure) {
            $_SESSION['notice'] = cloudOauthDiagnostic('AUTHORIZE', $failure);
            header('Location: /admin/?section=cloud', true, 303);
            exit;
        }
        session_write_close();
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ربط Google Drive</title><link rel="stylesheet" href="dashboard.css"><main class="panel"><h1>متابعة ربط Google Drive</h1><p>اختر حساب Google الشخصي الذي تريد استخدامه للنسخ الاحتياطية.</p><p><a class="button primary" rel="noreferrer" href="' . e($authorizationUrl) . '">المتابعة إلى Google</a></p><p><a href="/admin/?section=cloud">العودة إلى إعدادات التخزين</a></p></main></html>';
        exit;
    }
    $_SESSION['notice'] = cloudHandleOauthCallback($db, $user) ?? 'تعذّر إتمام تفويض Google.';
    header('Location: /admin/?section=cloud', true, 303);
    exit;
}
if (isset($_GET['report_image'])) {
    if ($user === null || !canSee($user, 'reports')) {
        http_response_code(404);
        exit;
    }
    if ($active) m1AdminDownloadAuthorized($db, 'report_image', 'reports');
    serveReportImage($db, $_GET['report_image']);
}
if ($user !== null && !canSee($user, $section)) {
    $section = 'home';
}
if ($active && $user !== null && $section === 'design_studio' && isset($_GET['m2_theme_export'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); exit; }
    m1AdminDownloadAuthorized($db, 'm2_theme_export', $section);
    $exportId = (string) $_GET['m2_theme_export'];
    $bundle = m2ThemeExportJson($db, $user, $exportId);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="madar-theme-' . preg_replace('/[^A-Za-z0-9_.-]/', '', $exportId) . '.json"');
    echo $bundle;
    exit;
}
if ($active && $user !== null && $section === 'design_studio' && isset($_GET['m2_asset'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); exit; }
    if (!m2Protected() || !allowedAction($user, 'm2_theme_export', $section)) { http_response_code(403); exit; }
    try {
        $assetSvg = m2ThemeAssetSvg(is_string($_GET['m2_asset']) ? $_GET['m2_asset'] : '');
    } catch (Throwable) {
        http_response_code(404); exit;
    }
    header('Content-Type: image/svg+xml; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo $assetSvg;
    exit;
}
if ($active && $user !== null && $section === 'design_studio' && isset($_GET['m2_preview_css'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); exit; }
    $previewTheme = is_string($_GET['theme'] ?? null) ? $_GET['theme'] : '';
    $doc = null;
    if ($previewTheme !== '') {
        try { $row = m2ThemeRow($db, $previewTheme); $doc = $row['body'] ?? null; } catch (Throwable) { $doc = null; }
    }
    header('Content-Type: text/css; charset=utf-8');
    header('Cache-Control: no-store');
    echo m2ThemePreviewCss(is_array($doc) ? $doc : null, (string) ($_GET['profile'] ?? 'regular-light'), (string) ($_GET['lang'] ?? 'ar'), (string) ($_GET['mode'] ?? 'light'));
    exit;
}
if ($active && $user !== null && $section === 'bulk_center' && isset($_GET['m2_bulk_export'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); exit; }
    $mode = (string) $_GET['m2_bulk_export'];
    if (!in_array($mode, ['rights', 'all'], true)) { http_response_code(400); exit; }
    $exportAction = $mode === 'all' ? 'm2_bulk_export_all' : 'm2_bulk_export';
    if (!allowedAction($user, $exportAction, $section)) { http_response_code(403); exit; }
    m1AdminDownloadAuthorized($db, $exportAction, $section);
    $filtered = $mode !== 'all';
    try {
        $bundle = m2ExportBundle($db, $user, 'article', $filtered);
        $download = m2ExchangePrettyJson($bundle);
    } catch (InvalidArgumentException $failure) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        echo $failure instanceof M2CategoryLimitExceeded ? $failure->getMessage()
            : m2L('تعذّر تجهيز ملف صالح للاستيراد. راجع بيانات المقالات وحدود الحزمة.',
                'Cannot prepare an importable file. Check article data and bundle limits.');
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="madar-articles-' . ($filtered ? 'rights-filtered' : 'all') . '.json"');
    echo $download;
    exit;
}
if ($active && $user !== null && $section === 'fiqh_editor' && isset($_GET['fiqh_export'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !fiqhAdminReady($db)) {
        http_response_code(404); exit;
    }
    m1AdminDownloadAuthorized($db, 'fiqh_export', $section);
    $format=$_GET['fiqh_export'];
    $offset=filter_var($_GET['offset'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if (!in_array($format,['json','csv'],true)||$offset===false) { http_response_code(400); exit; }
    if ($format==='json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="fiqh-drafts.json"');
        echo fiqhJson(fiqhExportDrafts($db,50,$offset));
    } else {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fiqh-metadata.csv"');
        echo fiqhExportMetadataCsv($db,50,$offset);
    }
    exit;
}
if ($active && $user !== null && $section === 'academy' && isset($_GET['academy_errors'])) {
    // Error report download (read-only): CSV for spreadsheets, JSON for tools.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); exit; }
    m1AdminDownloadAuthorized($db, 'academy_errors', $section);
    $format = $_GET['academy_errors'];
    $filter = [];
    if (is_string($_GET['category'] ?? null) && in_array($_GET['category'], ACADEMY_ERROR_CATEGORIES, true)) $filter['category'] = $_GET['category'];
    if (is_string($_GET['prefix'] ?? null) && preg_match('/^[A-Z0-9-]{1,20}$/D', $_GET['prefix']) === 1) $filter['prefix'] = $_GET['prefix'];
    if (!in_array($format, ['csv', 'json'], true)) { http_response_code(400); exit; }
    header('Cache-Control: no-store');
    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="academy-errors.csv"');
        echo academyErrorReportCsv($db, $filter);
    } else {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="academy-errors.json"');
        echo json_encode(academyErrorReport($db, $filter, 5000, 0), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
    exit;
}
if ($active && $user !== null && $section === 'hadith_editor' && isset($_GET['hadith_review_export'])) {
    m1AdminDownloadAuthorized($db, 'hadith_review_export', $section);
    hadithMigrate($db);
    hadithReviewMigrate($db);
    hadithReviewServeExport($db, $user);
}
if ($active && $user !== null && $section === 'hadith_editor' && isset($_GET['hadith_export'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); exit; }
    m1AdminDownloadAuthorized($db, 'hadith_export', $section);
    hadithMigrate($db);
    $format = $_GET['hadith_export'];
    $exportKind = is_string($_GET['kind'] ?? null) ? $_GET['kind'] : 'hadith';
    if (!in_array($format, ['json', 'csv'], true) || !in_array($exportKind, HADITH_IMPORT_KINDS, true)) { http_response_code(400); exit; }
    header('Cache-Control: no-store');
    if ($format === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="hadith-' . $exportKind . '-drafts.json"');
        echo hadithJson(hadithExportDrafts($db, $exportKind, 50, 0), true);
    } else {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="hadith-drafts.csv"');
        echo hadithExportCsv($db, 200, 0);
    }
    exit;
}
if ($active && $user!==null && $section==='articles' && isset($_GET['article_export'])) {
    if (($_SERVER['REQUEST_METHOD']??'')!=='GET') { http_response_code(405);exit; }
    m1AdminDownloadAuthorized($db, 'article_export', $section);
    $state=library($db);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="articles-drafts.json"');
    echo json_encode(articleExport(json_decode($state['draft'],true,64,JSON_THROW_ON_ERROR),(int)$state['revision']),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}
$signedIn = null;
$error = null;
$fiqhImportPreview = null;
$hadithImportPreview = null;
$hadithEditorialPreview = null;
$hadithReviewBatchPreview = null;
$hadithWorkspacePreview = null;
$hadithRelease = null;
$academyPreview = null;
$reviewQueuePreview = null;
$libResult = null;   // a preview or a check of the library, Quran, defaults and worship pages: shown in place, never lost to a redirect
$articleImportPreview = null;
$catalogPackagePreview = null;
$m2ViewData = null;
$qtjPreview = null;
$jrnPreview = null;
$m1PublishPreview = null;
$libraryPublishPreview = null;
$confirming = null;
const CONFIRMATIONS = [
    'delete' => 'سيُحذف هذا العنصر من المسودة. هل تريد المتابعة؟',
    'restore' => 'ستُستبدل المسودة الحالية بالإصدار المختار، وتضيع أي تغييرات لم تُنشر. هل تريد المتابعة؟',
    'archive_story' => 'سيُخفى هذا التسجيل من التطبيق وينتقل إلى الأرشيف. هل تريد المتابعة؟',
    'archive_stories' => 'ستُخفى الحلقات المحددة من التطبيق وتنتقل إلى الأرشيف. هل تريد المتابعة؟',
    'release_publish' => 'سيصبح هذا الإصدار متاحًا للتنزيل لكل مستخدمي القناة. هل تريد المتابعة؟',
    'release_notify' => 'سيظهر إشعار التحديث على أجهزة المستخدمين. هل تريد المتابعة؟',
    'release_required' => 'سيتغيّر نوع هذا الإصدار. الإصدار الإجباري يمنع الأجهزة الأقدم من استخدام التطبيق حتى تُحدِّث. هل تريد المتابعة؟',
    'release_play_minimum' => 'نسخ Google Play الأقدم من الرقم المحدد لن تفتح حتى تُحدِّث من المتجر. هل تريد المتابعة؟',
    'release_withdraw' => 'سيُسحب هذا الإصدار ويعود الإصدار السابق هو المتاح للتنزيل. الأجهزة التي حدّثت بالفعل لن تعود للإصدار السابق. هل تريد المتابعة؟',
    'totp_disable' => 'سيُوقف التحقق بخطوتين، ويكفي بعدها كلمة المرور للدخول. هل تريد المتابعة؟',
    'report_delete' => 'سيُحذف هذا البلاغ نهائيًا. هل تريد المتابعة؟',
];
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = field('action');
        if (!hash_equals($_SESSION['csrf'], field('csrf'))) {
            // A second click on «دخول», or a login page left open in another
            // tab, arrives after the token was renewed: the user is already in.
            if ($active && in_array($action, ['login', 'setup'], true)) {
                header('Location: ' . route($section, $topic), true, 303);
                exit;
            }
            http_response_code(403);
            throw new InvalidArgumentException($active
                ? 'انتهت صلاحية هذه الصفحة. حدّث الصفحة ثم أعد المحاولة.'
                : 'انتهت صلاحية صفحة الدخول. أدخل كلمة المرور مرة أخرى.');
        }
        if (m1Enabled() && $active && !in_array($action, ['setup','login'], true)) {
            m1Authorize($db, $action, $section);
        }
        if ($action === 'setup' || $action === 'login') {
            if ($action === 'setup') {
                if (!authorize($db, $action, require __DIR__ . '/seed.php')) {
                    throw new InvalidArgumentException('بيانات الدخول غير صالحة أو تجاوزت عدد المحاولات.');
                }
                usersTable($db);
                $signedIn = userById($db, 1);
            } else {
                $signedIn = signIn($db);
            }
            if (m1Enabled()) {
                $loginTrace = bin2hex(random_bytes(12));
                m1Log($db, (int) ($signedIn['id'] ?? 0), $signedIn ? 'login.ok' : 'login.failed', $loginTrace);
            }
            if ($signedIn === null) {
                throw new InvalidArgumentException('بيانات الدخول أو رمز التحقق غير صحيحة، أو تجاوزت عدد المحاولات.');
            }
            session_regenerate_id(true);
            if (m1Enabled()) {
                $_SESSION = ['m1_trace' => $loginTrace, 'generation' => $signedIn['generation'] ?? 0, 'mfa_at' => $signedIn['totp_secret'] ? time() : 0];
            }
            $_SESSION['user'] = (int) $signedIn['id'];
            $_SESSION['signed_at'] = time();
            $_SESSION['seen_at'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        } elseif (!$active) {
            http_response_code(403);
            throw new InvalidArgumentException('سجّل الدخول لإدارة المكتبة.');
        } elseif (!allowedAction($user, $action, $section)) {
            http_response_code(403);
            throw new InvalidArgumentException('صلاحيات حسابك لا تسمح بهذا الإجراء. اطلبه من المالك.');
        } elseif (str_starts_with($action, 'm4_screen_')) {
            header('Location: ' . m4ScreenAction($db, $user, $action), true, 303);
            exit;
        } elseif ($action === 'm4_publish_cancel') {
            $_SESSION['notice'] = m1PublishCancel($db, $user, field('m4_token'));
        } elseif (($section === 'fiqh_editor' && !in_array($action, ['fiqh_draft_save', 'fiqh_metadata_save', 'fiqh_sources_bulk', 'fiqh_publish', 'fiqh_publish_bulk', 'fiqh_archive', 'fiqh_import_preview', 'fiqh_import_commit', 'fiqh_autosave', 'logout'], true))
            || ($section !== 'fiqh_editor' && in_array($action, ['fiqh_draft_save', 'fiqh_metadata_save', 'fiqh_sources_bulk', 'fiqh_publish', 'fiqh_publish_bulk', 'fiqh_archive', 'fiqh_import_preview', 'fiqh_import_commit', 'fiqh_autosave'], true))) {
            throw new InvalidArgumentException('Invalid fiqh editor action');
        } elseif (str_starts_with($action, 'hadith_') !== ($section === 'hadith_editor' && !in_array($action, ['logout', 'password_change', 'totp_enable', 'totp_disable'], true))) {
            throw new InvalidArgumentException('Invalid hadith action');
        } elseif (str_starts_with($action, 'academy_') !== ($section === 'academy' && !in_array($action, ['logout', 'password_change', 'totp_enable', 'totp_disable'], true))) {
            throw new InvalidArgumentException('Invalid academy action');
        } elseif (str_starts_with($action, 'tafsir_') !== ($section === 'tafsir' && !in_array($action, ['logout', 'password_change', 'totp_enable', 'totp_disable'], true))) {
            throw new InvalidArgumentException('Invalid tafsir action');
        } elseif (str_starts_with($action, 'qtj_')) {
            if ($section !== 'tafsir_journey') throw new InvalidArgumentException('Invalid Tafsir Journey section');
            $result = qtjAdminAction($db, $user, $action);
            if ($action === 'qtj_preview') {
                $qtjPreview = $result;
            } else {
                $_SESSION['notice'] = $action === 'qtj_commit' ? 'حُفظت المسودات الخاصة.' : 'استُعيدت المسودات السابقة.';
                header('Location: ' . route($section, $topic), true, 303);
                exit;
            }
        } elseif ($section === 'minbar' && !str_starts_with($action, 'minbar_') && !in_array($action, ['logout','password_change','totp_enable','totp_disable'], true)) {
            throw new InvalidArgumentException('الإجراء غير متاح في منبر الجمعة.');
        } elseif (str_starts_with($action, 'minbar_')) {
            if ($section !== 'minbar') throw new InvalidArgumentException('افتح منبر الجمعة أولًا.');
            minbarSchema($db);
            $input = $_POST;
            if ($action === 'minbar_import' && ($_FILES['minbar_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $upload = $_FILES['minbar_file'];
                if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 1000000 || !is_uploaded_file($upload['tmp_name']) || field('record') !== '') {
                    throw new InvalidArgumentException('اختر ملف JSON واحدًا حتى ١ ميجابايت أو الصق البيانات، وليس الاثنين.');
                }
                $input['record'] = file_get_contents($upload['tmp_name']);
            }
            $target = minbarChange($db, $user, $action, $input);
            $_SESSION['notice'] = 'حُفظ التغيير في لوحة التحكم.';
            header('Location: ' . route('minbar', '', $target), true, 303);
            exit;
        } elseif ($action === 'review_selected_preview') {
            if ($section !== 'review') throw new InvalidArgumentException('افتح قائمة المراجعة أولًا.');
            require_once __DIR__ . '/review-selection.php';
            require_once __DIR__ . '/review-queue-m4.php';
            $reviewQueuePreview = reviewQueuePreview($db, $user, $_POST);
        } elseif ($action === 'review_selected') {
            if ($section !== 'review') throw new InvalidArgumentException('افتح قائمة المراجعة أولًا.');
            require_once __DIR__ . '/review-selection.php';
            $_SESSION['notice'] = reviewSelection($db, $user, $_POST);
        } elseif (str_starts_with($action, 'pilot_')) {
            if ($section !== 'pilot') throw new InvalidArgumentException('افتح صفحة مراجعة الدروس التجريبية أولًا.');
            $result = pilotAdminAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, 'pilot', (string) $result['detail']);
            header('Location: ' . route($section, $topic), true, 303);
            exit;
        } elseif (str_starts_with($action, 'jrn_')) {
            if ($section !== 'journeys') throw new InvalidArgumentException('Invalid journeys section');
            $result = jrnAdminAction($db, $user, $action);
            if ($action === 'jrn_import_preview') {
                $jrnPreview = $result;
            } elseif (in_array($action, JRN_M4_PREVIEW_ACTIONS, true)) {
                // Previews write nothing but the single-use confirmation; the page shows them in place.
                audit($db, (string) $user['username'], $action, 'journeys', (string) ($result['journeyId'] ?? field('journey')));
                $jrnPreview = $result['preview'];
            } else {
                audit($db, (string) $user['username'], $action, 'journeys', (string) ($result['journeyId'] ?? field('journey')));
                $_SESSION['notice'] = jrnAdminNotice($action, $result);
                header('Location: ' . route($section, $topic) . '&' . http_build_query(['journey' => $result['journeyId'] ?? field('journey'),
                    'view' => jrnAdminViewAfter($action)] + (isset($result['lesson']) && is_string($result['lesson']) ? ['lesson' => $result['lesson']] : [])), true, 303);
                exit;
            }
        } elseif (mediaAdminHandles($action)) {
            // M5: the media center. A step answers the page's script in JSON; without the script the same form returns to the page.
            if ($section !== 'media_center') throw new InvalidArgumentException('افتح مركز الوسائط أولًا.');
            if (in_array($action, MEDIA_ADMIN_JSON, true)) session_write_close();
            $mediaResult = mediaAdminAction($db, $user, $action);
            if (!in_array($action, MEDIA_ADMIN_JSON, true) || ($mediaResult['audit'] ?? false)) audit($db, (string) $user['username'], $action, $section, field('id'));
            if (wantsJson() && isset($mediaResult['json'])) {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                echo json_encode($mediaResult['json'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                exit;
            }
            if (isset($mediaResult['notice'])) {
                if (session_status() !== PHP_SESSION_ACTIVE) session_start();
                $_SESSION['notice'] = $mediaResult['notice'];
                header('Location: ' . mediaLink($mediaResult['to'] ?? []), true, 303);
                exit;
            }
        } elseif (publicationHandles($action)) {
            // M5-04: one approved item at a chosen time. Previews are shown in place; everything else returns to the page.
            if ($section !== 'publication') throw new InvalidArgumentException('افتح صفحة مواعيد النشر أولًا.');
            $publicationResult = publicationAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, field('id') !== '' ? field('id') : field('ref'));
            if (isset($publicationResult['notice'])) {
                $_SESSION['notice'] = $publicationResult['notice'];
                header('Location: ' . publicationLink(), true, 303);
                exit;
            }
        } elseif (campaignHandles($action)) {
            // M5-05: seasons and campaigns. Only cmp_approve and cmp_stop change what readers have, each from its own previewed confirmation.
            if ($section !== 'campaigns') throw new InvalidArgumentException('افتح صفحة المواسم والحملات أولًا.');
            $campaignResult = campaignAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, field('id') !== '' ? field('id') : field('template'));
            if (isset($campaignResult['notice'])) {
                $_SESSION['notice'] = $campaignResult['notice'];
                header('Location: ' . campaignLink($campaignResult['to'] ?? []) . (isset($campaignResult['at']) ? '#' . $campaignResult['at'] : ''), true, 303);
                exit;
            }
        } elseif (screenHandles($action)) {
            // M5-06: screens and tabs. Only scr_approve and scr_stop change what readers have, each from its own previewed confirmation.
            if ($section !== 'screens') throw new InvalidArgumentException('افتح صفحة محرر الشاشات أولًا.');
            $screenResult = screenAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, trim(field('place') . ' ' . (field('do') !== '' ? field('do') : field('block'))));
            if (isset($screenResult['notice'])) {
                $_SESSION['notice'] = $screenResult['notice'];
                header('Location: ' . screenLink($screenResult['to'] ?? []) . (isset($screenResult['at']) ? '#' . $screenResult['at'] : ''), true, 303);
                exit;
            }
        } elseif (designHandles($action)) {
            // M5-07: the look of the app. Only dsg_approve and dsg_stop change what readers have, each from its own previewed confirmation.
            if ($section !== 'app_look') throw new InvalidArgumentException('افتح صفحة شكل التطبيق أولًا.');
            $designResult = designAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, trim(field('place') . ' ' . field('theme') . ' ' . field('side')));
            if (isset($designResult['notice'])) {
                $_SESSION['notice'] = $designResult['notice'];
                header('Location: ' . designLink($designResult['to'] ?? []) . (isset($designResult['at']) ? '#' . $designResult['at'] : ''), true, 303);
                exit;
            }
        } elseif (notifyHandles($action)) {
            // M6-06: notifications. Only ntf_send lets one go out, from its own previewed confirmation.
            if ($section !== 'notifications') throw new InvalidArgumentException('افتح صفحة الإشعارات أولًا.');
            $notifyResult = notifyAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, trim(field('message') . ' ' . field('series') . ' ' . field('run')));
            if (isset($notifyResult['notice'])) {
                $_SESSION['notice'] = $notifyResult['notice'];
                header('Location: ' . notifyLink($notifyResult['to'] ?? []) . (isset($notifyResult['at']) ? '#' . $notifyResult['at'] : ''), true, 303);
                exit;
            }
        } elseif (supportHandles($action)) {
            // M6-07: support. The record names the ticket, never what a person wrote.
            if ($section !== 'reports') throw new InvalidArgumentException('افتح صفحة الدعم أولًا.');
            $supportResult = supportAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, trim(field('ticket') . ' ' . field('step') . ' ' . field('status')));
            $_SESSION['notice'] = $supportResult['notice'];
            header('Location: ' . supportUrl($supportResult['to']) . (isset($supportResult['at']) ? '#' . $supportResult['at'] : ''), true, 303);
            exit;
        } elseif (opsHandles($action)) {
            // M7: monitoring. Nothing here publishes, deploys or restores; the record names the event or part, never its text.
            if (!in_array($section, OPS_SECTIONS, true)) throw new InvalidArgumentException('افتح صفحات المراقبة أولًا.');
            $opsResult = opsAction($db, $user, $action, $section);
            audit($db, (string) $user['username'], $action, $section, trim(field('event') . ' ' . field('kind') . ' ' . field('component')));
            $_SESSION['notice'] = $opsResult['notice'];
            header('Location: ' . $opsResult['to'], true, 303);
            exit;
        } elseif (booksHandles($action)) {
            // M7-06: books. Only book_publish, book_withdraw and book_rollback change what readers have, each from its own previewed confirmation.
            if ($section !== 'books') throw new InvalidArgumentException('افتح صفحة الكتب أولًا.');
            $bookResult = booksAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, trim(field('id') . ' ' . field('version')));
            if (isset($bookResult['notice'])) {
                $_SESSION['notice'] = $bookResult['notice'];
                header('Location: ' . booksLink($bookResult['to']), true, 303);
                exit;
            }
        } elseif (siteHandles($action)) {
            // M6: the website. Only site_publish and site_switch change what visitors have, each from its own previewed confirmation.
            if ($section !== 'site') throw new InvalidArgumentException('افتح صفحة الموقع أولًا.');
            $siteResult = siteAction($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, trim(field('record') . ' ' . field('block') . ' ' . field('do') . field('mode')));
            if (isset($siteResult['notice'])) {
                $_SESSION['notice'] = $siteResult['notice'];
                header('Location: ' . siteLink($siteResult['to'] ?? []) . (isset($siteResult['at']) ? '#' . $siteResult['at'] : ''), true, 303);
                exit;
            }
        } elseif (libM4Handles($action)) {
            // M4-04: library publication, article withdrawal and story hiding/showing run only from a previewed confirmation.
            if (!in_array($section, in_array($action, array_merge(LIB_M4_STORY_LEGACY, ['lib_story_preview', 'lib_story_apply', 'lib_cancel']), true) ? ['stories', 'library_catalog'] : ['library_catalog'], true)) throw new InvalidArgumentException('افتح صفحة المكتبة أولًا.');
            require_once __DIR__ . '/bulk-view.php';
            $libResult = libM4Action($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, field('id') !== '' ? field('id') : field('mode'));
            if (isset($libResult['notice'])) {
                $_SESSION['notice'] = $libResult['notice'];
                header('Location: ' . route($section, $topic), true, 303);
                exit;
            }
        } elseif (in_array($action, QR_M4_UPLOADS, true)) {
            if (!wantsJson()) throw new InvalidArgumentException('JSON response required');
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(qrM4Upload($db, $user, $action), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        } elseif (qrM4Handles($action)) {
            // M4-05: Quran settings are private drafts; publishing them is the library's previewed publication.
            if ($section !== 'quran_catalog') throw new InvalidArgumentException('افتح صفحة القرآن أولًا.');
            require_once __DIR__ . '/bulk-view.php';
            $libResult = qrM4Action($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, field('key') !== '' ? field('key') : field('id'));
            if (isset($libResult['notice'])) {
                $_SESSION['notice'] = $libResult['notice'];
                header('Location: ' . route($section, $topic), true, 303);
                exit;
            }
        } elseif (dfM4Handles($action)) {
            // M4-06: defaults and calendar are private drafts; publishing them is the library's previewed publication.
            if ($section !== 'defaults_catalog') throw new InvalidArgumentException('افتح صفحة الإعدادات الافتراضية أولًا.');
            require_once __DIR__ . '/bulk-view.php';
            $libResult = dfM4Action($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, field('country') !== '' ? field('country') : field('occasion'));
            if (isset($libResult['notice'])) {
                $_SESSION['notice'] = $libResult['notice'];
                header('Location: ' . route($section, $topic), true, 303);
                exit;
            }
        } elseif (wsM4Handles($action)) {
            // M4-07: worship content review, order, zakat and defaults are private drafts; publishing is the library's previewed publication.
            if ($section !== 'worship_catalog') throw new InvalidArgumentException('افتح صفحة الأذكار والأسماء والزكاة أولًا.');
            require_once __DIR__ . '/bulk-view.php';
            $libResult = wsM4Action($db, $user, $action);
            audit($db, (string) $user['username'], $action, $section, field('key') !== '' ? field('key') : field('scope'));
            if (isset($libResult['notice'])) {
                $_SESSION['notice'] = $libResult['notice'];
                header('Location: ' . route($section, $topic), true, 303);
                exit;
            }
        } elseif (in_array($action, ['publish', 'agent_publish_approve'], true) && field('m4_token') === '') {
            // The library goes live only from its preview, whichever page the button was on.
            $request = null;
            if ($action === 'agent_publish_approve') {
                agentTables($db);
                $request = integer(field('request'), 1, PHP_INT_MAX);
                $open = $db->prepare("SELECT 1 FROM publish_requests WHERE id = ? AND status = 'pending'");
                $open->execute([$request]);
                if (!$open->fetchColumn()) throw new InvalidArgumentException('الطلب غير موجود أو انتهى.');
            }
            $libraryPublishPreview = libM4PublishPreview($db, $user, $request);
            if (wantsJson()) {
                // A script gets a refusal it can read, not a page: nothing was published.
                http_response_code(409);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                echo encode(['ok' => false, 'preview' => true, 'message' => 'هذا النشر يغيّر ما يراه المستخدمون. راجع المعاينة وأكّدها أولًا. لم يتغير شيء.', 'm4_token' => $libraryPublishPreview['confirmation']['token'] ?? null]);
                exit;
            }
        } elseif (isset(CONFIRMATIONS[$action]) && $action !== 'publish' && field('confirmed') !== 'yes') {
            // Irreversible actions show a confirmation page first; the CSP
            // blocks scripts, so the check happens on the server.
            require_once __DIR__ . '/bulk-view.php';
            $selectedCount = count(bulkSelection($action === 'archive_stories' ? 'episodes' : 'selected'));
            if (field('multi') === '1' && $selectedCount === 0) throw new InvalidArgumentException('حدّد عنصرًا واحدًا على الأقل.');
            $confirming = ['action' => $action, 'message' => match (true) {
                bulkConfirmMessage($section, $action, field('op'), $selectedCount) !== null
                    => bulkConfirmMessage($section, $action, field('op'), $selectedCount),
                $section === 'appearance' && $action === 'delete'
                    => 'سترجع ألوان اللوحة المختارة إلى الهوية الأصلية في المسودة. هل تريد المتابعة؟',
                $section === 'library_sections' && $action === 'delete'
                    => 'سيُحذف هذا القسم وكل روابطه من المسودة. هل تريد المتابعة؟',
                default => CONFIRMATIONS[$action],
            }];
        } elseif ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
        } elseif ($action === 'catalog_import_preview_dashboard' || str_starts_with($action, 'relationship_') || str_starts_with($action, 'topics_') || str_starts_with($action, 'catalog_')) {
            if (!in_array($section, ['catalog', 'relationships', 'topics', 'graph', 'import_center'], true)) {
                throw new InvalidArgumentException('إجراء الكتالوج من القسم الخطأ.');
            }
            if ($action === 'catalog_import_preview_dashboard') {
                $catalogPackagePreview = catalogAdminPreviewPackage($db);
            } else {
                $_SESSION['notice'] = catalogAdminChange($db, $user, $section, $action);
                header('Location: ' . route($section, $topic), true, 303);
                exit;
            }
        } elseif (in_array($action,['article_preview','article_commit'],true)) {
            if ($section!=='articles') throw new InvalidArgumentException('Invalid article action');
            if (field('article_category_form')==='1') {
                $ops=[['kind'=>'category','operation'=>field('category_operation'),'record'=>[
                    'id'=>field('category_id'),'title'=>['ar'=>field('category_ar'),'en'=>field('category_en')],
                    'order'=>integer(field('category_order'),0,PHP_INT_MAX),'visible'=>field('category_visible')==='1']]];
                $auto=articleBatch($db,$ops,integer(field('revision'),1,PHP_INT_MAX),null,'user:'.$user['id']);
                $articleImportPreview=articleBatch($db,$ops,$auto['revision'],$auto['confirmation'],'user:'.$user['id']);
                $_SESSION['notice']='حُفظ التصنيف في المسودة فقط.';
            } else {
            $raw=field('article_operations');
            if (strlen($raw)>1024*1024) throw new InvalidArgumentException('Article JSON exceeds 1 MiB');
            $ops=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            if (isset($ops['operations'])&&is_array($ops['operations'])) $ops=$ops['operations'];
            if (!is_array($ops)) throw new InvalidArgumentException('Invalid article JSON');
            $token=$action==='article_commit'?field('article_token'):null;
            if ($action==='article_commit'&&($token===''||field('article_confirm')!=='yes')) throw new InvalidArgumentException('Confirm preview');
            $articleImportPreview=articleBatch($db,$ops,integer(field('revision'),1,PHP_INT_MAX),$token,'user:'.$user['id']);
            if ($token!==null) $_SESSION['notice']='حُفظت المقالات والتصنيفات في المسودة فقط.';
            }
        } elseif ($action === 'm1_access' && $section === 'users') {
            m1Manage($db, (int) field('user'), field('permission'), field('decision') === 'deny');
            $_SESSION['notice'] = 'أُلغيت جلسات الحساب وحُدّثت صلاحياته.';
        } elseif ($action === 'm1_review') {
            locked($db, fn() => m1Review($db, $section, field('candidate'), false));
            $_SESSION['notice'] = 'اعتمدت النسخة المحددة. يتطلب النشر حسابًا مخوّلًا آخر.';
        } elseif ($action === 'm1_text_restore' && $section === 'episode_texts') {
            m1RestoreText($db, field('series'), (int) field('episode'), (int) field('history_id'), (int) field('latest'));
            $_SESSION['notice'] = 'استُعيد النص إلى المسودة فقط.';
        } elseif (str_starts_with($action, 'm3_')) {
            if (!m3Enabled()) throw new InvalidArgumentException('M3 is disabled.');
            $_SESSION['notice'] = m3AdminAction($db, $user, $section, $action);
        } elseif (str_starts_with($action, 'm2_')) {
            if (!m2Enabled()) throw new InvalidArgumentException('ميزات M2 معطلة.');
            $m2Result = m2AdminAction($db, $user, $section, $action);
            $m2Audit = static function () use ($db, $user, $action, $section): void {
                audit($db, (string) ($user['username'] ?? '?'), $action, $section, m1Enabled() ? '' : auditDetail($action));
            };
            if (isset($m2Result['json'])) {
                $m2Audit();
                header('Content-Type: application/json; charset=utf-8');
                echo encode($m2Result['json']);
                exit;
            }
            if (!empty($m2Result['stay'])) {
                $m2ViewData = $m2Result['data'] ?? null;
            } else {
                $m2Audit();
                $_SESSION['notice'] = $m2Result['notice'] ?? 'تم.';
                $q = $m2Result['query'] ?? [];
                $keepEdit = is_string($q['edit'] ?? null) ? $q['edit'] : '';
                unset($q['edit']);
                $target = route($m2Result['section'] ?? $section, $topic, $keepEdit);
                if ($q !== []) $target .= '&' . http_build_query($q);
                header('Location: ' . $target, true, 303);
                exit;
            }
        } elseif ($action === 'episode_text_save') {
            if ($section !== 'episode_texts') throw new InvalidArgumentException('Invalid episode text action');
            $saved = episodeTextSave($db, field('series'), (int) field('episode'),
                (string) ($_POST['text_ar'] ?? ''), (string) ($_POST['text_en'] ?? ''), 'user:' . $user['id']);
            $_SESSION['notice'] = $saved['chars'] === 0
                ? 'سيُحذف نص الحلقة عند النشر.'
                : 'حُفظ نص الحلقة في المسودة (' . $saved['chars'] . ' حرف). انشر المسودة ليظهر في التطبيق.';
            header('Location: ' . route($section, $topic) . '&series=' . rawurlencode($saved['series']) . '#episode-' . $saved['episode'], true, 303);
            exit;
        } elseif ($action === 'hadith_release_preview') {
            $hadithRelease = hadithAdminReleasePreview($db, $user);
        } elseif ($action === 'hadith_release_commit') {
            $hadithRelease = hadithAdminReleaseCommit($db, $user);
        } elseif ($action === 'hadith_review_batch_preview') {
            $hadithReviewBatchPreview = hadithAdminReviewBatchPreview($db, $user);
        } elseif ($action === 'hadith_workspace_preview') {
            $hadithWorkspacePreview = hadithAdminWorkspacePreview($db, $user);
        } elseif ($action === 'hadith_editorial_preview') {
            $hadithEditorialPreview = hadithAdminEditorialPreview($db, $user);
        } elseif ($action === 'hadith_import_preview') {
            $hadithImportPreview = hadithAdminImportPreview($db, $user);
        } elseif ($action === 'hadith_import_commit') {
            $_SESSION['notice'] = hadithAdminCommit($db, $user);
        } elseif ($action === 'academy_import_preview') {
            $academyPreview = academyAdminImportPreview($db, $user);
        } elseif ($action === 'academy_curriculum_preview') {
            $academyPreview = academyAdminCurriculumPreview($db, $user);
        } elseif (in_array($action, ACADEMY_ASSESSMENT_PREVIEW_ACTIONS, true)) {
            $academyPreview = academyAdminAssessmentPreview($db, $user, $action);
        } elseif (in_array($action, ACADEMY_LIFECYCLE_PREVIEW_ACTIONS, true)) {
            $academyPreview = academyAdminLifecyclePreview($db, $user, $action);
        } elseif ($action === 'academy_editor_save') {
            $editorResult = academyAdminEditorSave($db, $user);
            if ($editorResult['saved']) {
                $_SESSION['notice'] = $editorResult['changed'] === [] ? 'لا تغيير؛ لم تُنشأ نسخة جديدة.' : 'حُفظ كمسودة: ' . implode('، ', $editorResult['changed']) . '. لم يُنشر شيء.';
            } else {
                $academyPreview = $editorResult;
            }
        } elseif ($action === 'academy_ai_preview' || $action === 'academy_ai_run') {
            $academyPreview = academyAdminAiPreview($db, $user, $action === 'academy_ai_run');
        } elseif (in_array($action, ['academy_media_start', 'academy_media_chunk', 'academy_media_finish', 'academy_cat_media_start', 'academy_cat_media_finish'], true)) {
            if (!wantsJson()) throw new InvalidArgumentException('JSON response required');
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(academyAdminMediaUpload($db, $user, $action), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        } elseif (str_starts_with($action, 'cloud_')) {
            try {
                $cloudResult = cloudHandleAction($db, $action, $user ?? []);
            } catch (InvalidArgumentException $failure) {
                if (in_array($action, ['cloud_connect', 'cloud_save_config', 'cloud_test'], true)) {
                    throw new InvalidArgumentException(cloudOauthDiagnostic($action, $failure));
                }
                throw new InvalidArgumentException(cloudSafeErrorLabel($failure->getMessage()));
            } catch (Throwable $failure) {
                if (in_array($action, ['cloud_connect', 'cloud_save_config', 'cloud_test'], true)) {
                    throw new InvalidArgumentException(cloudOauthDiagnostic($action, $failure));
                }
                throw new InvalidArgumentException(cloudSafeErrorLabel($failure->getMessage()));
            }
            if (!empty($cloudResult['redirect'])) {
                if ($cloudResult['redirect'] !== '/admin/?section=cloud&cloud_oauth=authorize') {
                    throw new LogicException('Unexpected cloud redirect');
                }
                if (!session_write_close()) {
                    throw new InvalidArgumentException('تعذّر حفظ جلسة التفويض (OAUTH_SESSION). أعد تسجيل الدخول.');
                }
                header('Location: ' . $cloudResult['redirect'], true, 303);
                exit;
            }
            $_SESSION['notice'] = (string)($cloudResult['message'] ?? 'تم.');
        } elseif (str_starts_with($action, 'academy_')) {
            $_SESSION['notice'] = academyAdminChange($db, $user, $action);
        } elseif (str_starts_with($action, 'tafsir_')) {
            set_time_limit(300);
            $_SESSION['notice'] = tafsirAdminChange($db, $user, $action);
        } elseif (str_starts_with($action, 'hadith_')) {
            $_SESSION['notice'] = hadithAdminChange($db, $user, $action);
        } elseif ($action === 'fiqh_autosave') {
            if (!wantsJson()) throw new InvalidArgumentException('JSON response required');
            $result=fiqhAdminAutosave($db,$user,$_POST);
            header('Content-Type: application/json; charset=utf-8');
            echo encode(['ok'=>true,'id'=>$result['id'],'revision'=>$result['revision'],'changed'=>$result['changed']]);
            exit;
        } elseif ($action === 'fiqh_import_preview') {
            $fiqhImportPreview = fiqhAdminImportPreview($db,$user,field('import_payload'),field('import_format'));
        } elseif (in_array($action, ['fiqh_draft_save', 'fiqh_metadata_save', 'fiqh_sources_bulk', 'fiqh_publish', 'fiqh_publish_bulk', 'fiqh_archive', 'fiqh_import_commit'], true)) {
            $_SESSION['notice'] = fiqhAdminChange($db, $user, $action);
        } elseif (in_array($action, ['save', 'delete', 'publish', 'restore', 'review_approve'], true)) {
            $seed = require __DIR__ . '/seed.php';
            $isDuaDrive = $action === 'save' && $section === 'daily_duas' && field('op') === 'drive_dua_audio';
            if ($isDuaDrive) {
                $revision = integer(field('revision'), 1, PHP_INT_MAX);
                $id = field('original');
                $link = field('drive_url');
                set_time_limit(120);
                session_write_close();
                try {
                    importDailyDuaAudio($db, $seed, $revision, $id, $link, $user, function () use ($db, $user): array {
                        $current = userById($db, (int) $user['id']);
                        if ($current === null || !allowedAction($current, 'save', 'daily_duas')) {
                            throw new InvalidArgumentException('لم تعد صلاحية التعديل متاحة.');
                        }
                        return $current;
                    });
                } finally {
                    session_start();
                }
            } elseif ($action === 'save' && $section === 'library_sections' && field('op') === 'bulk_drive') {
                set_time_limit(0);
                session_write_close();
                try {
                    importDriveFile(field('link'), field('name'), field('job'), function ($staged, $filename) use ($db, $action, $seed, $section, $topic, $user): void {
                        $current = userById($db, (int) $user['id']);
                        if ($current === null || !allowedAction($current, 'save', 'library_sections')) {
                            throw new InvalidArgumentException('لم تعد صلاحية التعديل متاحة.');
                        }
                        updateLibrary($db, $action, $seed, $section, $topic, $current, $staged, $filename);
                    });
                } finally {
                    session_start();
                }
            } else {
                updateLibrary($db, $action, $seed, $section, $topic, $user);
            }
            $bulkCount = $action === 'delete' ? count(bulkSelection()) : 0;
            // A switch saved from the page it belongs to goes back to that page.
            if ($action === 'save' && $section === 'app_settings' && in_array(field('switch'), ['academy', 'journeys'], true)) $section = field('switch');
            $_SESSION['notice'] = match ($action) {
                'publish' => 'تم نشر تحديث المكتبة.',
                'restore' => 'استُعيد الإصدار إلى المسودة.',
                'delete' => $bulkCount > 0 ? 'حُذف ' . arabicDigits((string) $bulkCount) . ' من المسودة.' : 'حُذف العنصر من المسودة.',
                'review_approve' => 'اعتُمدت المسألة شرعيًا ويمكن نشرها.',
                default => $isDuaDrive ? 'تم جلب التسجيل من Google Drive وحفظه في المسودة.' : 'حُفظت المسودة.',
            };
        } elseif ($action === 'news_publish') {
            $id = m1NewsPublish($db, $user);
            $_SESSION['notice'] = deliverContentNews($db, $id) ? 'أُرسل إشعار المحتوى.' : 'حُفظ الإشعار، ويمكن إعادة إرسال الدفع من السجل.';
        } elseif ($action === 'news_retry') {
            $id = integer(field('news_id'), 1, PHP_INT_MAX);
            $_SESSION['notice'] = deliverContentNews($db, $id) ? 'أُرسل إشعار المحتوى.' : 'الإشعار لم يُرسل. راجع حالة الإرسال.';
        } elseif ($action === 'drive_import') {
            // The download can take minutes; release the session so the
            // page can keep polling the progress meanwhile.
            set_time_limit(0);
            ignore_user_abort(true);
            session_write_close();
            // The page's script sends one link at a time with a job id for
            // progress; without scripts, every line of the box is imported.
            $lines = field('link') !== ''
                ? [[field('link'), field('name'), field('job')]]
                : array_map(
                    fn (string $line) => [...array_pad(preg_split('/\s+/', trim($line), 2), 2, ''), bin2hex(random_bytes(8))],
                    array_values(array_filter(preg_split('/\R/', field('links')), fn ($line) => trim($line) !== '')),
                );
            if ($lines === [] || count($lines) > 50) {
                throw new InvalidArgumentException('الصق من رابط واحد إلى ٥٠ رابطًا.');
            }
            $names = [];
            foreach ($lines as [$link, $name, $job]) {
                $names[] = importDriveFile($link, trim($name), $job, null, MAX_STORY_BYTES, true);
            }
            session_start();
            $_SESSION['notice'] = 'نُقل من Google Drive: ' . implode('، ', $names) . '.';
        } elseif (in_array($action, ['upload_story', 'archive_story', 'restore_story', 'archive_stories', 'restore_stories'], true)) {
            $episodeCount = in_array($action, ['archive_stories', 'restore_stories'], true) ? count(bulkSelection('episodes')) : 0;
            locked($db, fn () => changeStory($action));
            $_SESSION['notice'] = match ($action) {
                'upload_story' => 'رُفع التسجيل وبقي مخفيًا. أظهره من «المكتبة: السلاسل والمقالات والحديث» بعد معاينة الإظهار.',
                'archive_story' => 'أُرشف التسجيل وأُخفي من الفهرس.',
                'archive_stories' => 'أُرشفت ' . arabicDigits((string) $episodeCount) . ' حلقة وأُخفيت من الفهرس.',
                'restore_stories' => 'استُعيدت ' . arabicDigits((string) $episodeCount) . ' حلقة إلى الفهرس.',
                default => 'استُعيد التسجيل إلى الفهرس.',
            };
        } elseif (in_array($action, ['user_add', 'user_role', 'user_disable', 'user_enable', 'user_reset'], true)) {
            $_SESSION['notice'] = changeUsers($db, $user, $action);
        } elseif (in_array($action, ['password_change', 'totp_enable', 'totp_disable'], true)) {
            $_SESSION['notice'] = changeAccount($db, $user, $action);
        } elseif (in_array($action, ['agent_key_create', 'agent_key_limits', 'agent_key_revoke', 'agent_publish_approve', 'agent_publish_reject', 'agent_publish_mode'], true)) {
            $_SESSION['notice'] = changeAgent($db, $user, $action);
        } elseif (in_array($action, ['report_settings', 'report_done', 'report_open', 'report_delete'], true)) {
            $_SESSION['notice'] = changeReports($db, $action);
        } elseif (in_array($action, ['release_upload', 'release_publish', 'release_notify', 'release_withdraw', 'release_required', 'release_play_minimum'], true)) {
            releaseTable($db);
            $_SESSION['notice'] = changeRelease($db, $action);
        } else {
            throw new InvalidArgumentException('الإجراء غير متاح.');
        }
        if ($action === 'publish' && $libraryPublishPreview === null && field('send_content_news') === '1') {
            // The content is out; its notification is the next live step, with a preview of its own.
            unset($_POST['m4_token']);
            try {
                m1NewsPublish($db, $user);
            } catch (M1PublishPreview $needs) {
                $m1PublishPreview = $needs->preview;
                $notice = 'تم نشر المحتوى. بقي تأكيد الإشعار.';
            } catch (InvalidArgumentException $failure) {
                $_SESSION['notice'] = 'تم نشر المحتوى. لم يُحفظ الإشعار: ' . $failure->getMessage();
            }
            if ($m1PublishPreview !== null) unset($_SESSION['notice']);
        }
        if (!isset($mediaResult['view']) && !isset($publicationResult['request']) && !isset($publicationResult['stop']) && !isset($campaignResult['preview']) && !isset($screenResult['preview']) && !isset($designResult['preview']) && !isset($siteResult) && !isset($bookResult) && !isset($notifyResult) && $confirming === null && $libraryPublishPreview === null && $action !== 'setup') {
            $who = $signedIn['username'] ?? $user['username'] ?? '?';
            audit($db, $who, $action, $section, m1Enabled() ? '' : auditDetail($action));
        }
        if (!isset($mediaResult['view']) && !isset($publicationResult['request']) && !isset($publicationResult['stop']) && !isset($campaignResult['preview']) && !isset($screenResult['preview']) && !isset($designResult['preview']) && !isset($siteResult) && !isset($bookResult) && !isset($notifyResult) && $confirming === null && $libraryPublishPreview === null && $m1PublishPreview === null && wantsJson() && $m2ViewData === null && $fiqhImportPreview === null && $hadithReviewBatchPreview === null && $hadithWorkspacePreview === null && $hadithRelease === null && ($articleImportPreview===null||$articleImportPreview['saved'])) {
            header('Content-Type: application/json; charset=utf-8');
            $response = ['ok' => true, 'message' => $_SESSION['notice'] ?? ''];
            if ($action === 'save' && $section === 'library_sections') {
                $response['revision'] = (int) field('revision') + 1;
            }
            echo encode($response);
            unset($_SESSION['notice']);
            exit;
        }
        if (!isset($mediaResult['view']) && !isset($publicationResult['request']) && !isset($publicationResult['stop']) && !isset($campaignResult['preview']) && !isset($screenResult['preview']) && !isset($designResult['preview']) && !isset($siteResult) && !isset($bookResult) && !isset($notifyResult) && $confirming === null && $libraryPublishPreview === null && $libResult === null && $m1PublishPreview === null && $m2ViewData === null && $qtjPreview === null && $jrnPreview === null && $fiqhImportPreview === null && $hadithImportPreview === null && $hadithEditorialPreview === null && $hadithReviewBatchPreview === null && $hadithWorkspacePreview === null && $hadithRelease === null && $academyPreview === null && $reviewQueuePreview === null && ($articleImportPreview===null||$articleImportPreview['saved'])) {
            $keepDua = in_array($section, ['daily_duas', 'articles'], true) && $action !== 'delete' && ($_GET['edit'] ?? '') !== 'new';
            $keep = ($section === 'library_sections' || $keepDua) && is_string($_GET['edit'] ?? null)
                ? $_GET['edit'] : '';
            $target = route($section, $topic, $keep);
            if ($section === 'fiqh_editor' && in_array($action, ['fiqh_draft_save','fiqh_publish','fiqh_archive'], true)) {
                $target .= '&issue=' . rawurlencode(field('id')) . '#fiqh-issue';
            }
            if ($section === 'hadith_editor') {
                // Stay on the same tab and record after an action.
                foreach (['tab', 'id', 'chapter', 'status', 'book', 'q', 'page', 'after', 'hadith', 'number', 'category', 'language', 'issue', 'severity', 'rights', 'group', 'source', 'review', 'scope'] as $keepKey) {
                    if (is_string($_GET[$keepKey] ?? null) && preg_match('/^[A-Za-z0-9:_.-]{1,90}$/D', $_GET[$keepKey]) === 1) {
                        $target .= '&' . $keepKey . '=' . rawurlencode($_GET[$keepKey]);
                    }
                }
            }
            if ($section === 'academy') {
                foreach (['tab', 'kind', 'id', 'level', 'track', 'lesson', 'part', 'state', 'category', 'job', 'ed'] as $keepKey) {
                    if (is_string($_GET[$keepKey] ?? null) && preg_match('/^[A-Za-z0-9:_.-]{1,90}$/D', $_GET[$keepKey]) === 1) {
                        $target .= '&' . $keepKey . '=' . rawurlencode($_GET[$keepKey]);
                    }
                }
            }
            header('Location: ' . $target, true, 303);
            exit;
        }
    } catch (M1PublishPreview $needs) {
        // Nothing was written: the action would change what readers see, so its before/after is shown with a confirmation.
        $m1PublishPreview = $needs->preview;
        audit($db, (string) ($user['username'] ?? '?'), 'm4_publish_preview', $section, m1Enabled() ? '' : $m1PublishPreview['name']);
        if (wantsJson()) {
            http_response_code(409);
            header('Content-Type: application/json; charset=utf-8');
            echo encode(['ok' => false, 'preview' => true, 'message' => $needs->getMessage(), 'counts' => $m1PublishPreview['counts'],
                'blocked' => $m1PublishPreview['publication']['reason'], 'm4_token' => $m1PublishPreview['token'], 'm4_promise' => $m1PublishPreview['promise']]);
            exit;
        }
    } catch (M2ConflictException $failure) {
        $error = $failure->getMessage();
        if (wantsJson()) {
            http_response_code(409);
            header('Content-Type: application/json; charset=utf-8');
            echo encode(['ok' => false, 'message' => $error, 'conflict' => true]);
            exit;
        }
    } catch (InvalidArgumentException $failure) {
        $error = $failure->getMessage();
        if (wantsJson()) {
            http_response_code(http_response_code() === 200 ? 422 : http_response_code());
            header('Content-Type: application/json; charset=utf-8');
            echo encode(['ok' => false, 'message' => $error]);
            exit;
        }
    } catch (JsonException) {
        $error = 'راجع تنسيق المراجع أو التكرار.';
    } catch (Throwable $failure) {
        error_log('Madar admin: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
        $error = 'تعذّر إتمام العملية. حاول مرة أخرى.';
        if (wantsJson()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo encode(['ok' => false, 'message' => $error]);
            exit;
        }
    }
}

if ($active) {
    $state = library($db);
    $draft = json_decode($state['draft'], true, 64, JSON_THROW_ON_ERROR);
    $revision = (int) $state['revision'];
    $publishedPayload = json_decode($state['published'] ?? 'null',true,64,JSON_THROW_ON_ERROR);
    $publishableDraft = fiqhGeneralPublication($draft,$publishedPayload);
    $dirty = fiqhGeneralChanged($draft,$publishedPayload) || episodeTextsDirty($db);
    $edit = $_GET['edit'] ?? '';
    if (!is_string($edit)) {
        $edit = '';
    }
    $rows = in_array($section, BOOK_SECTIONS, true)
        ? ($draft['library'][$section] ?? [])
        : (in_array($section, ['home', 'review', 'minbar', 'import_wizard', 'stories', 'history', 'reciters', 'releases', 'appearance', 'library_sections', 'account', 'app_settings', 'season_dates', 'widget_content', 'library_promo', 'story_titles', 'episode_texts', 'adhkar_groups', 'users', 'audit', 'reports', 'chatgpt', 'cloud', 'fiqh_editor', 'hadith_editor', 'academy', 'catalog', 'relationships', 'topics', 'graph', 'import_center', 'tafsir', 'tafsir_journey', 'journeys', 'design_studio', 'workspace', 'bulk_center', 'recycle_bin', 'cms_registry', 'm3_release', 'pilot', 'media_center', 'publication', 'campaigns', 'screens', 'app_look', 'site', 'notifications', ...OPS_SECTIONS, 'books', 'library_catalog', 'quran_catalog', 'defaults_catalog', 'worship_catalog'], true)
            ? [] : contentRows($draft, $section, $topic));
    $current = null;
    foreach ($rows as $index => $row) {
        $id = $row['id'] ?? (string) $index;
        if ($id === $edit) {
            $current = $row;
            break;
        }
    }
}
$adminTheme = adminTheme($_COOKIE);
$adminLang = m2Enabled() ? adminLanguage($_COOKIE, $_GET) : 'ar';
if (m2Enabled() && in_array($_GET['lang'] ?? '', ['ar', 'en'], true)) {
    setcookie('madar_admin_lang', (string) $_GET['lang'], ['expires' => time() + 31536000, 'path' => '/admin/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}
$adminText = static fn (string $label): string => adminTranslateLabel($label, $adminLang);
?><!doctype html>
<html lang="<?= e($adminLang) ?>" dir="<?= $adminLang === 'en' ? 'ltr' : 'rtl' ?>"<?= $adminTheme !== '' ? ' data-theme="' . e($adminTheme) . '"' : '' ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="color-scheme" content="light dark">
  <meta name="theme-color" content="#161123">
  <meta name="robots" content="noindex, nofollow">
  <title>إدارة المكتبة · مدار الهدى</title>
  <link rel="icon" href="/madar-web/mark.png" type="image/png">
  <link rel="stylesheet" href="/madar-web/brand.css">
  <link rel="stylesheet" href="dashboard.css?v=<?= e((string) @filemtime(__DIR__ . '/dashboard.css')) ?>">
<?php if (in_array($section, ['publication', 'campaigns', 'screens', 'app_look', 'site', 'notifications', 'reports', ...OPS_SECTIONS, 'books'], true)): ?><link rel="stylesheet" href="publication.css?v=<?= e((string) @filemtime(__DIR__ . '/publication.css')) ?>"><?php endif; ?>
<?php if ($section === 'widget_content'): ?><link rel="stylesheet" href="widget-preview.css?v=<?= e((string) @filemtime(__DIR__ . '/widget-preview.css')) ?>"><?php endif; ?>
<?php if (in_array($section, ['campaigns', 'screens', 'app_look'], true)): ?><link rel="stylesheet" href="campaign.css?v=<?= e((string) @filemtime(__DIR__ . '/campaign.css')) ?>"><?php endif; ?>
<?php if (in_array($section, ['screens', 'app_look'], true)): ?><link rel="stylesheet" href="screens.css?v=<?= e((string) @filemtime(__DIR__ . '/screens.css')) ?>"><?php endif; ?>
<?php if ($section === 'app_look'): ?><link rel="stylesheet" href="design.css?v=<?= e((string) @filemtime(__DIR__ . '/design.css')) ?>"><?php endif; ?>
<?php if (in_array($section, ['site', 'notifications', 'reports', ...OPS_SECTIONS], true)): ?><link rel="stylesheet" href="site.css?v=<?= e((string) @filemtime(__DIR__ . '/site.css')) ?>"><?php endif; ?>
<?php if (opsEnabled()): ?><link rel="stylesheet" href="ops.css?v=<?= e((string) @filemtime(__DIR__ . '/ops.css')) ?>"><?php endif; ?>
<?php if ($section === 'media_center'): ?><link rel="stylesheet" href="media.css?v=<?= e((string) @filemtime(__DIR__ . '/media.css')) ?>"><?php endif; ?>
<?php if (m2Enabled()): ?><link rel="stylesheet" href="m2-r03.css?v=<?= e((string) @filemtime(__DIR__ . '/m2-r03.css')) ?>"><?php endif; ?>
<?php if (m2Enabled() && $section === 'design_studio'): ?><link rel="stylesheet" href="m2-design.css?v=<?= e((string) @filemtime(__DIR__ . '/m2-design.css')) ?>"><?php endif; ?>
<?php if (m3Enabled() && $section === 'm3_release'): ?><link rel="stylesheet" href="m3.css?v=<?= e((string) @filemtime(__DIR__ . '/m3.css')) ?>"><?php endif; ?>
</head>
<body>
<?php if (!$active): ?>
<main class="auth-wrap">
  <section class="panel auth">
    <a class="brand" href="/"><img src="/madar-web/mark.png" width="44" height="44" alt="">مدار الهدى</a>
    <h1><?= $setup ? 'إعداد لوحة الإدارة' : 'الدخول إلى لوحة الإدارة' ?></h1>
    <?php if ($error): ?><p class="alert error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post">
      <?php controls($setup ? 'setup' : 'login'); ?>
      <?php if ($setup): ?>
        <label>مفتاح الإعداد<input type="password" name="setup_code" required autocomplete="off"></label>
      <?php endif; ?>
      <?php if (!$setup): ?>
        <label>اسم المستخدم<input name="username" dir="ltr" autocomplete="username" placeholder="owner"></label>
      <?php endif; ?>
      <label>كلمة المرور<input type="password" name="password" required <?= $setup ? 'minlength="12" autocomplete="new-password"' : 'autocomplete="current-password"' ?>></label>
      <?php if (!$setup): ?>
        <label>رمز التحقق (إن فعّلته)<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" dir="ltr"></label>
      <?php endif; ?>
      <?php if ($setup): ?>
        <label>تأكيد كلمة المرور<input type="password" name="confirm_password" required minlength="12" autocomplete="new-password"></label>
      <?php endif; ?>
      <button class="primary"><?= $setup ? 'حفظ وإدارة المكتبة' : 'دخول' ?></button>
    </form>
  </section>
</main>
<?php else: ?>
<a class="skip-link" href="#admin-content"><?= e($adminText('انتقل إلى المحتوى')) ?></a>
<?php
  $adminNav = adminNavigation(
      $sections,
      currentSections($draft),
      static fn (string $key): bool => canSee($user, $key),
      ACADEMY_ADMIN_TABS,
      $adminLang,
  );
  $adminLinks = adminNavLinks($adminNav);
  $adminCurrent = adminCurrentId($section, $_GET);
  $adminArea = adminCurrentArea($adminNav, $adminCurrent, $section) ?? 'home';
  // A page that names what an area holds; an area this user cannot see opens the home page.
  $adminHub = str_starts_with($adminCurrent, 'area:') && isset($adminNav[substr($adminCurrent, 5)]) ? $adminNav[$adminArea] : null;
  $adminLink = str_starts_with($adminCurrent, 'area:') ? null : adminCurrentLink($adminNav, $adminCurrent, $section);
  $adminPage = $adminLink['page'] ?? ($adminHub === null ? 'home' : '');
  $adminPageLinks = $adminHub === null ? $adminNav[$adminArea]['pages'][$adminPage]['links'] ?? [] : [];
  $adminPending = canSee($user, 'chatgpt') ? agentPendingCount($db) : 0;
  $isHome = $section === 'home' && $adminHub === null;
?>
<header class="top">
  <div class="top-inner">
    <div class="top-identity">
      <img src="/madar-web/mark.png" width="40" height="40" alt="">
      <strong class="brand">مدار الهدى</strong>
    </div>
    <form class="admin-search" role="search" method="get" action="./" data-admin-search>
      <input type="hidden" name="section" value="home">
      <label class="visually-hidden" for="admin-search-input"><?= e($adminLang === 'en' ? 'Search dashboard sections' : 'ابحث في أقسام لوحة الإدارة') ?></label>
      <input id="admin-search-input" type="search" name="q" autocomplete="off" placeholder="<?= e($adminLang === 'en' ? 'Search sections…' : 'ابحث في الأقسام…') ?>"
        value="<?= e(is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>"
        role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="admin-search-results" aria-describedby="admin-search-hint">
      <kbd id="admin-search-hint" aria-label="<?= e($adminLang === 'en' ? 'Search shortcut Ctrl K' : 'اختصار البحث Ctrl K') ?>">Ctrl K</kbd>
      <ul id="admin-search-results" class="admin-search-results" role="listbox" aria-label="<?= e($adminLang === 'en' ? 'Search results' : 'نتائج البحث') ?>" hidden></ul>
    </form>
    <div class="top-actions">
      <button class="quiet menu-toggle" type="button" aria-expanded="false" aria-controls="admin-sidebar" hidden>
        <span class="menu-glyph" aria-hidden="true"></span><?= e($adminLang === 'en' ? 'Sections' : 'الأقسام') ?>
      </button>
      <div class="theme-switch" role="group" aria-label="<?= e($adminLang === 'en' ? 'Appearance' : 'وضع العرض') ?>" data-theme-switch hidden>
        <button type="button" data-theme-choice="light" aria-pressed="false"><?= e($adminLang === 'en' ? 'Light' : 'فاتح') ?></button>
        <button type="button" data-theme-choice="dark" aria-pressed="false"><?= e($adminLang === 'en' ? 'Dark' : 'داكن') ?></button>
        <button type="button" data-theme-choice="" aria-pressed="false"><?= e($adminLang === 'en' ? 'Auto' : 'تلقائي') ?></button>
      </div>
      <?= opsBell($db, $user) ?>
      <details class="top-menu">
        <summary class="top-user"><?= e($adminText('حسابي')) ?></summary>
        <div class="top-menu-list">
          <p><bdi><?= e($user['username']) ?></bdi> · <?= e(adminTranslateLabel(ROLES[$user['role']] ?? $user['role'], $adminLang)) ?></p>
          <?php foreach ($adminNav['account']['pages']['account']['links'] ?? [] as $link): ?>
            <a href="<?= e($link['href']) ?>"<?= $link['id'] === $adminCurrent ? ' aria-current="page"' : '' ?>><?= e($link['id'] === 'account' ? ($adminLang === 'en' ? 'Password & two-step sign-in' : 'كلمة المرور والتحقق بخطوتين') : $link['label']) ?></a>
          <?php endforeach; ?>
          <a class="site-link" href="/"><?= e($adminLang === 'en' ? 'Open the website' : 'افتح الموقع') ?></a>
          <?php if (m2Enabled()): ?>
          <div class="m2-lang-switch" role="group" aria-label="Language / اللغة">
            <a href="./?<?= e(http_build_query(['lang' => 'ar'] + $_GET)) ?>" <?= $adminLang === 'ar' ? 'aria-current="true"' : '' ?>>العربية</a>
            <a href="./?<?= e(http_build_query(['lang' => 'en'] + $_GET)) ?>" <?= $adminLang === 'en' ? 'aria-current="true"' : '' ?>>English</a>
          </div>
          <?php endif; ?>
          <form method="post"><?php controls('logout'); ?><button class="quiet"><?= e($adminLang === 'en' ? 'Log out' : 'خروج') ?></button></form>
        </div>
      </details>
    </div>
  </div>
</header>
<ul id="admin-search-index" hidden>
  <?php foreach ($adminLinks as $link): ?>
    <li><a href="<?= e($link['href']) ?>" data-place="<?= e(adminNavPlace($link)) ?>" data-page="<?= e($link['first'] ? $link['page_label'] : '') ?>" data-words="<?= e($link['words'] . ' ' . $link['page_label'] . ' ' . $link['area_label']) ?>"><?= e($link['label']) ?></a></li>
  <?php endforeach; ?>
</ul>
<div class="layout">
  <nav class="sidebar" id="admin-sidebar" aria-label="أقسام الإدارة">
    <ul class="rail">
      <?php foreach ($adminNav as $areaKey => $area): if ($areaKey === 'account') continue; ?>
        <li<?= $areaKey === 'advanced' ? ' class="rail-last"' : '' ?>><a href="<?= e($area['href']) ?>" <?= $adminArea === $areaKey ? 'aria-current="true"' : '' ?>>
          <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="<?= e($area['icon']) ?>"/></svg>
          <span><?= e($area['label']) ?></span>
          <?php if ($areaKey === 'home' && $adminPending > 0): ?><span class="rail-dot"><span class="visually-hidden"><?= e($adminLang === 'en' ? 'Publish requests are waiting' : 'طلبات نشر تنتظر') ?></span></span><?php endif; ?>
        </a>
        <?php if ($adminArea === $areaKey && count($area['pages']) > 1): ?>
          <ul class="subnav" id="admin-pages">
            <?php foreach ($area['pages'] as $pageKey => $page): ?>
              <li><a href="<?= e($page['href']) ?>"<?= $adminPage === (string) $pageKey ? ' aria-current="page"' : '' ?>><?= e($page['label']) ?><?php if ($page['hidden']): ?> <span class="badge muted"><?= e($adminLang === 'en' ? 'Hidden' : 'مخفي') ?></span><?php endif; ?></a></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
  </nav>
  <main id="admin-content" tabindex="-1">
    <?php if (count($adminPageLinks) > 1): ?>
      <nav class="page-tabs" aria-label="<?= e($adminNav[$adminArea]['pages'][$adminPage]['label']) ?>">
        <?php foreach ($adminPageLinks as $link): ?>
          <a href="<?= e($link['href']) ?>"<?= $link['id'] === $adminCurrent ? ' aria-current="page"' : '' ?>><?= e($link['label']) ?><?php if ($link['hidden']): ?> <span class="badge muted"><?= e($adminLang === 'en' ? 'Hidden' : 'مخفي') ?></span><?php endif; ?><?php if ($link['id'] === 'chatgpt' && $adminPending > 0): ?> <span class="badge warn"><?= e(arabicDigits((string) $adminPending)) ?></span><?php endif; ?></a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
    <?php if ($dirty && $adminHub === null) $changes = array_merge(libraryDiff($publishedPayload, $publishableDraft), episodeTextChanges($db)); ?>
    <header class="section-head">
      <div><h1><?= e($isHome ? ($adminLang === 'en' ? 'What needs you today' : 'ما يحتاجك اليوم') : ($adminHub['label'] ?? $adminLink['label'] ?? $adminText($sections[$section]))) ?></h1>
        <?php if ($adminHub !== null && $adminHub['note'] !== ''): ?><p><?= e($adminHub['note']) ?></p><?php endif; ?>
        <?php if ($isHome): ?><p><?= e(homeStateLine($db, $user, $dirty ? count($changes) : 0, $adminLang)) ?></p><?php endif; ?>
        <?php if (!in_array($section, ['home', 'review', 'minbar', 'import_wizard', 'stories', 'releases', 'reports', 'chatgpt', 'cloud', 'fiqh_editor', 'hadith_editor', 'academy', 'catalog', 'relationships', 'topics', 'graph', 'import_center', 'tafsir_journey', 'journeys', 'design_studio', 'workspace', 'bulk_center', 'recycle_bin', 'cms_registry', 'm3_release', 'pilot', 'media_center', 'publication', 'campaigns', 'screens', 'app_look', 'site', 'notifications', ...OPS_SECTIONS, 'books', 'library_catalog', 'quran_catalog', 'defaults_catalog', 'worship_catalog'], true)): ?>
          <div class="section-meta">
            <span class="badge <?= $dirty ? 'warn' : 'published' ?>"><?= $dirty ? 'مسودة غير منشورة' : 'المكتبة محدثة' ?></span>
            <span>حجم المسودة <?= e(feedSizeLabel(strlen($state['draft']))) ?></span>
          </div>
        <?php endif; ?>
      </div>
      <?php if ($dirty && $adminHub === null && !in_array($section, ['review', 'minbar', 'import_wizard', 'stories', 'releases', 'reports', 'chatgpt', 'cloud', 'fiqh_editor', 'hadith_editor', 'academy', 'catalog', 'relationships', 'topics', 'graph', 'import_center', 'tafsir_journey', 'journeys', 'design_studio', 'workspace', 'bulk_center', 'recycle_bin', 'cms_registry', 'm3_release', 'pilot', 'media_center', 'publication', 'campaigns', 'screens', 'app_look', 'site', 'notifications', ...OPS_SECTIONS, 'books', 'library_catalog', 'quran_catalog', 'defaults_catalog', 'worship_catalog'], true)): ?>
        <?php if (allowedAction($user, 'publish', $section)): ?>
        <form method="post" action="<?= e(route($section, $topic, $edit)) ?>#confirm-action">
          <?php if (m1Enabled()): ?>
            <input type="hidden" name="candidate" value="<?= e(m1Digest($db, $state)) ?>">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="revision" value="<?= e($revision) ?>">
            <?php if (m1DualReview() && allowedAction($user, 'm1_review', $section)): ?>
              <button name="action" value="m1_review">اعتماد هذه النسخة للمراجعة التقنية</button>
            <?php endif; ?>
            <button class="primary" name="action" value="publish"><?= m1DualReview() ? 'نشر النسخة المعتمدة بحساب آخر' : m2L('راجع وانشر', 'Review and publish') ?></button>
          <?php else: ?>
          <?php controls('publish', $revision); ?><button class="primary"><?= e(m2L('راجع وانشر', 'Review and publish')) ?></button>
          <?php endif; ?>
        </form>
        <?php else: ?><p>النشر للمراجع الشرعي أو المالك.</p><?php endif; ?>
        <details class="changes">
          <summary><?= e(m2L('عرض التغييرات قبل النشر (' . arabicDigits((string) count($changes)) . ')', 'See the changes first (' . count($changes) . ')')) ?></summary>
          <?php require __DIR__ . '/diff-view.php'; ?>
        </details>
      <?php endif; ?>
    </header>
    <?php if ($notice): ?><p class="alert" role="status"><?= e($notice) ?></p><?php endif; ?>
    <?php if (!in_array($section, ['stories', 'releases', 'catalog', 'relationships', 'topics', 'graph', 'import_center', 'tafsir_journey', 'journeys', 'design_studio', 'workspace', 'bulk_center', 'recycle_bin', 'cms_registry', 'm3_release'], true) && strlen($state['draft']) > ($section === 'home' ? FEED_MAX_BYTES : FEED_LEGACY_BYTES)): ?>
      <p class="alert warn" role="status"><?= strlen($state['draft']) > libraryPublishLimit()
          ? 'حجم المسودة تجاوز حد النشر الحالي؛ راجع إعداد المزامنة وحجم المحتوى.'
          : (strlen($state['draft']) > FEED_MAX_BYTES
            ? 'حجم المكتبة تجاوز ٤ ميغابايت: يلزم إصدار يدعم المزامنة المجزأة لاستقبال هذا التحديث.'
            : 'حجم المكتبة تجاوز ١ ميغابايت: نسخ التطبيق القديمة لن تستقبل هذا التحديث حتى يحدّثها المستخدم.') ?></p>
    <?php endif; ?>
    <?php if ($error): ?><p class="alert error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <?php m4ScreenViewer($user); m4ScreenSectionButton($section); ?>
    <?php if ($m1PublishPreview !== null) m1PublishView($m1PublishPreview); ?>
    <?php if ($libraryPublishPreview !== null) libM4PreviewView('publish', $libraryPublishPreview); ?>

    <?php if ($confirming !== null): ?>
      <section class="panel confirm" id="confirm-action" aria-labelledby="confirm-title" tabindex="-1">
        <h2 id="confirm-title">تأكيد الإجراء</h2>
        <p><?= e($confirming['message']) ?></p>
        <div class="row">
          <form method="post">
            <?php foreach ($_POST as $name => $value): ?>
              <?php if (is_string($name) && is_string($value) && !in_array($name, ['csrf', 'confirmed'], true)): ?>
                <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
              <?php elseif (is_string($name) && is_array($value) && in_array($name, ['selected', 'episodes'], true)): ?>
                <?php foreach ($value as $one): ?><?php if (is_string($one)): ?><input type="hidden" name="<?= e($name) ?>[]" value="<?= e($one) ?>"><?php endif; ?><?php endforeach; ?>
              <?php endif; ?>
            <?php endforeach; ?>
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="confirmed" value="yes">
            <button class="primary<?= in_array($confirming['action'], ['delete', 'archive_story', 'archive_stories'], true) ? ' danger' : '' ?>">نعم، تابع</button>
          </form>
          <a class="button quiet" href="<?= e(route($section, $topic, is_string($_GET['edit'] ?? null) ? $_GET['edit'] : '')) ?>">إلغاء</a>
        </div>
      </section>
    <?php endif; ?>

    <?php if ($section === 'history' && allowedAction($user, 'news_publish', $section)): ?>
      <section class="panel">
        <h2>إشعارات المحتوى المنشور</h2>
        <?php if (siteEnabled()): ?><p><a href="./?section=notifications"><?= e(m2L('الإشعارات الجديدة تُكتب وتُجدول من صفحة الإشعارات', 'New notifications are written and scheduled on the Notifications page')) ?></a></p>
        <?php elseif (is_string($state['published'])): ?>
          <form method="post">
            <?php controls('news_publish'); ?>
            <?php $optionalNews = false; $newsContent = json_decode($state['published'], true); require __DIR__ . '/content-news-fields.php'; ?>
            <button class="primary">إرسال الإعلان</button>
          </form>
        <?php endif; ?>
        <?php contentNewsTable($db); ?>
        <?php foreach ($db->query("SELECT * FROM content_news WHERE digest NOT LIKE 'm6:%' ORDER BY id DESC LIMIT 25")->fetchAll() as $news): ?>
          <div class="row">
            <span><?= e($news['title']) ?> · <?= e($news['channel'] === 'dev' ? 'اختبار' : 'عام') ?> · <?= e(match ($news['state']) {
                'sent' => 'قُبل لدى خدمة الإرسال',
                'failed' => 'تعذر الإرسال',
                'sending' => 'جارٍ الإرسال',
                default => 'بانتظار الإرسال',
            }) ?></span>
            <?php if ($news['state'] !== 'sent'): ?>
              <form method="post">
                <?php controls('news_retry'); ?>
                <input type="hidden" name="news_id" value="<?= e($news['id']) ?>">
                <button class="quiet">إعادة المحاولة</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>

    <?php if ($adminHub !== null): ?>
      <ul class="hub"><?php foreach ($adminHub['pages'] as $page): ?><li><a href="<?= e($page['href']) ?>"><strong><?= e($page['label']) ?></strong><span><?= e($page['note']) ?></span><?php if ($page['hidden']): ?><span class="badge muted"><?= e($adminLang === 'en' ? 'Hidden' : 'مخفي') ?></span><?php endif; ?></a></li><?php endforeach; ?></ul>
    <?php elseif ($section === 'home'): ?>
      <?php require __DIR__ . '/home-view.php'; ?>
    <?php endif; ?>
    <?php if ($section === 'review'): ?>
      <?php require __DIR__ . '/review-view.php'; ?>
    <?php endif; ?>
    <?php if ($section === 'import_wizard'): ?>
      <?php require __DIR__ . '/import-wizard-view.php'; ?>
    <?php endif; ?>
    <?php if ($section === 'account'): ?>
      <?php require __DIR__ . '/account-view.php'; ?>
    <?php endif; ?>
    <?php if ($section === 'season_dates') require __DIR__ . '/season-dates-view.php'; ?>
    <?php if (in_array($section, ['app_settings', 'widget_content', 'library_promo', 'story_titles', 'adhkar_groups'], true)): ?>
      <?php require __DIR__ . '/manage-view.php'; ?>
    <?php endif; ?>
    <?php if (in_array($section, ['users', 'audit'], true)): ?>
      <?php require __DIR__ . '/governance-view.php'; ?>
    <?php endif; ?>
    <?php if ($section === 'reports'): ?>
      <?php if (supportEnabled()) supportAdminView($db, $user); else require __DIR__ . '/reports-view.php'; ?>
    <?php endif; ?>
    <?php if ($section === 'cloud'): ?>
      <?php
        $cloudOverview = cloudAdminOverview($db);
        $cloudJobs = cloudJobsList($db, 25);
        $cloudManifests = cloudManifestsList($db, 25);
        $cloudConfig = cloudConfig();
      ?>
      <?php require __DIR__ . '/cloud-admin-view.php'; ?>
    <?php elseif ($section === 'chatgpt'): ?>
      <?php require __DIR__ . '/agent-view.php'; ?>
    <?php endif; ?>
    <?php if ($section === 'stories'): ?>
      <?php if (isset($libResult['preview'])) libM4PreviewView($libResult['kind'], $libResult['preview']); ?>
      <section class="panel">
        <h2>رفع تسجيلات</h2>
        <p>اختر ملفًا أو أكثر بأسماء مثل <bdi>Madar-Idris-007.mp3</bdi> أو <bdi>Madar-Idris-007.mp4</bdi>. تُرفع واحدًا بعد الآخر ويظهر تقدّم كل ملف، وتظهر في الفهرس بعد الرفع.</p>
        <form method="post" enctype="multipart/form-data" class="inline" id="upload-form">
          <?php controls('upload_story'); ?>
          <input type="file" name="recording" accept=".mp3,.mp4" multiple required aria-label="ملفات صوت أو فيديو">
          <button class="primary">رفع</button>
        </form>
        <div id="upload-progress" class="uploads" hidden></div>
      </section>
      <section class="panel">
        <h2>نقل من Google Drive</h2>
        <p>الصق رابط ملف أو أكثر، كل رابط في سطر. اجعل المشاركة «أي شخص لديه الرابط». يُنزَّل الملف على الموقع مباشرة. يُستخدم اسم الملف على Drive، أو اكتب الاسم بعد الرابط بمسافة: <bdi>https://drive.google.com/file/d/… Madar-Idris-007.mp4</bdi></p>
        <form method="post" id="drive-form">
          <?php controls('drive_import'); ?>
          <textarea name="links" rows="4" required dir="ltr" placeholder="https://drive.google.com/file/d/…"></textarea>
          <button class="primary">نقل من Drive</button>
        </form>
        <div id="drive-progress" class="uploads" hidden></div>
      </section>
      <?php require_once __DIR__ . '/bulk-view.php'; ?>
      <?php foreach (['archive_story' => ['التسجيلات الحالية', ROOT . '/Prophet Stories', 'أرشفة'], 'restore_story' => ['الأرشيف', storage() . '/stories-archive', 'استعادة']] as $action => [$heading, $folder, $verb]): ?>
        <section class="panel">
          <h2><?= e($heading) ?></h2>
          <?php $recordings = listStoryFiles($folder, $action === 'restore_story'); ?>
          <?php if ($recordings === []): ?><p>لا توجد تسجيلات.</p><?php endif; ?>
          <?php $bulkId = $action === 'restore_story' ? 'bulk-stories-archive' : 'bulk-stories'; ?>
          <?php if ($recordings !== []): ?>
            <?php bulkForm($bulkId, $action === 'restore_story' ? 'restore_stories' : 'archive_stories', null, [], $action === 'restore_story' ? 'استعادة المحدد' : 'أرشفة المحدد (تُخفى من التطبيق)', 'تحديد كل الحلقات', $action === 'restore_story' ? 'quiet' : 'quiet danger'); ?>
          <?php endif; ?>
          <?php foreach (groupStoryFiles($recordings, $action === 'restore_story') as $episode): ?>
            <div class="row">
              <span class="section-name">
                <?php bulkCheckbox($bulkId, $episode['key'], 'تحديد ' . $episode['label'], 'episodes'); ?>
                <strong><?= e($episode['label']) ?></strong>
                <?php foreach ($episode['files'] as $format => $recording): ?><span class="badge"><?= $format === 'mp3' ? 'صوت' : 'فيديو' ?></span><?php endforeach; ?>
              </span>
              <span class="section-actions">
                <?php foreach ($episode['files'] as $format => $recording): ?>
                  <form method="post"><?php controls($action); ?><input type="hidden" name="file" value="<?= e($recording) ?>"><button class="quiet"><?= e($verb . ' ' . ($format === 'mp3' ? 'الصوت' : 'الفيديو')) ?></button></form>
                <?php endforeach; ?>
              </span>
            </div>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    <?php elseif ($section === 'releases'): ?>
      <?php releaseTable($db); require __DIR__ . '/release-view.php'; ?>
    <?php elseif ($section === 'library_sections'): ?>
      <?php require __DIR__ . '/sections-view.php'; ?>
    <?php elseif ($section === 'appearance'): ?>
      <?php require __DIR__ . '/appearance-view.php'; ?>
    <?php elseif ($section === 'history'): ?>
      <section class="panel">
        <h2>الإصدارات المنشورة</h2>
        <?php $publications = $db->query('SELECT revision, published_at FROM publications ORDER BY revision DESC LIMIT 20')->fetchAll(); ?>
        <?php if ($publications === []): ?><p>لا توجد إصدارات منشورة بعد.</p><?php endif; ?>
        <?php foreach ($publications as $publication): ?>
          <div class="row">
            <span>الإصدار <?= e(arabicDigits((string) $publication['revision'])) ?><?php if ($publication['published_at'] !== null): ?> · <bdi><?= e(publishedLabel((int) $publication['published_at'])) ?></bdi><?php endif; ?></span>
            <form method="post"><?php controls('restore', $revision); ?><input type="hidden" name="publication" value="<?= e($publication['revision']) ?>"><button class="quiet">استعادة إلى المسودة</button></form>
          </div>
        <?php endforeach; ?>
      </section>
    <?php elseif ($section === 'fiqh'): ?>
      <section class="panel"><h2>الفقه المقارن — المسائل المنشورة</h2>
        <p>هذه القائمة تعرض المسائل المنشورة فقط من إدارة الفقه المقارن. تظهر في تغذية المكتبة تلقائيًا عند النشر وتختفي عند السحب، دون نسخ المسودات أو إعادة نشر المكتبة.</p>
        <p><a href="<?= e(route('fiqh_editor')) ?>">إدارة المسودات والنشر</a></p>
        <?php $publishedIssues=fiqhPublicEnabled($db)?fiqhPublicCatalog($db)['issues']:[]; ?>
        <p>عدد المسائل المنشورة الظاهرة: <?= e(count($publishedIssues)) ?></p>
        <?php if (!$publishedIssues): ?><p>لا توجد مسائل منشورة ظاهرة حاليًا.</p><?php endif; ?>
        <?php foreach ($publishedIssues as $publishedIssue): ?>
          <details><summary><?= e($publishedIssue['title']['ar']) ?> · <bdi><?= e($publishedIssue['number']) ?> · v<?= e($publishedIssue['revision']) ?></bdi></summary>
            <p><?= e($publishedIssue['summary']['ar']) ?></p>
            <p><a href="<?= e(fiqhWebPath('ar',$publishedIssue['slug'])) ?>">عرض المنشور</a> · <a href="<?= e(route('fiqh_editor').'&issue='.rawurlencode($publishedIssue['id'])) ?>">فتح الإدارة</a></p>
          </details>
        <?php endforeach; ?>
      </section>
    <?php elseif ($section === 'fiqh_editor'): ?>
      <?php require __DIR__ . '/fiqh-admin-view.php'; ?>
    <?php elseif ($section === 'hadith_editor'): ?>
      <?php require __DIR__ . '/hadith-admin-view.php'; ?>
    <?php elseif ($section === 'academy'): ?>
      <?php require __DIR__ . '/academy-admin-view.php'; ?>
    <?php elseif ($section === 'tafsir_journey'): ?>
      <?php qtjAdminView($db, $qtjPreview); ?>
    <?php elseif ($section === 'journeys'): ?>
      <?php if ($jrnPreview === null && $user['role'] === 'owner') appSwitchForm($draft, 'journeys', (int) $revision); ?>
      <div class="journeys"><?php jrnAdminView($db, $jrnPreview); ?></div>
    <?php elseif ($section === 'media_center'): ?>
      <?php mediaAdminView($db, $user, $mediaResult ?? null); ?>
    <?php elseif ($section === 'campaigns'): ?>
      <?php campaignAdminView($db, $user, $campaignResult ?? null); ?>
    <?php elseif ($section === 'screens'): ?>
      <?php screenAdminView($db, $user, $screenResult ?? null); ?>
    <?php elseif ($section === 'app_look'): ?>
      <?php designAdminView($db, $user, $designResult ?? null); ?>
    <?php elseif (in_array($section, OPS_SECTIONS, true)): ?>
      <?php opsView($db, $user, $section); ?>
    <?php elseif ($section === 'books'): ?>
      <?php booksAdminView($db, $user, $bookResult ?? null); ?>
    <?php elseif ($section === 'notifications'): ?>
      <?php notifyAdminView($db, $user, $notifyResult ?? null); ?>
    <?php elseif ($section === 'site'): ?>
      <?php siteAdminView($db, $user, $siteResult ?? null); ?>
    <?php elseif ($section === 'publication'): ?>
      <?php publicationAdminView($db, $user, $publicationResult ?? null); ?>
    <?php elseif ($section === 'library_catalog'): ?>
      <?php libM4View($db, $user, $libResult ?? null); ?>
    <?php elseif ($section === 'quran_catalog'): ?>
      <?php qrM4View($db, $user, $libResult ?? null); ?>
    <?php elseif ($section === 'defaults_catalog'): ?>
      <?php dfM4View($db, $user, $libResult ?? null); ?>
    <?php elseif ($section === 'worship_catalog'): ?>
      <?php wsM4View($db, $user, $libResult ?? null); ?>
    <?php elseif ($section === 'pilot'): ?>
      <?php pilotAdminView($db); ?>
    <?php elseif ($section === 'tafsir'): ?>
      <?php require __DIR__ . '/tafsir-admin-view.php'; ?>
    <?php elseif ($section === 'catalog' || $section === 'relationships' || $section === 'topics' || $section === 'graph' || $section === 'import_center'): ?>
      <?php catalogAdminView($db, $user, $section, $catalogPackagePreview); ?>
    <?php elseif ($section === 'm3_release'): ?>
      <?php require_once __DIR__ . '/m3-view.php'; m3RenderSection($db, $user, $section); ?>
    <?php elseif (in_array($section, ['design_studio', 'workspace', 'bulk_center', 'recycle_bin', 'cms_registry', 'm3_release'], true)): ?>
      <?php require_once __DIR__ . '/m2-view.php'; m2RenderSection($db, $user, $section, $revision, $m2ViewData ?? []); ?>
    <?php elseif ($section === 'minbar'): ?>
      <?php require __DIR__.'/minbar-view.php'; ?>
    <?php elseif ($section === 'articles'): ?>
      <?php require __DIR__.'/articles-view.php'; ?>
    <?php elseif ($section === 'episode_texts'): ?>
      <?php require __DIR__ . '/episode-texts-view.php'; ?>
    <?php elseif (in_array($section, BOOK_SECTIONS, true) || $section === 'reciters'): ?>
      <?php require __DIR__ . '/advanced-view.php'; ?>
    <?php elseif (in_array($section, ['home', 'review', 'import_wizard', 'account', 'app_settings', 'season_dates', 'widget_content', 'library_promo', 'story_titles', 'adhkar_groups', 'users', 'audit', 'reports', 'chatgpt'], true)): ?>
      <?php /* Drawn above. */ ?>
    <?php else: ?>
      <?php if ($section === 'duas'): ?>
        <nav class="topics" aria-label="موضوعات الدعاء">
          <?php foreach (topics() as $key => $name): ?><a href="<?= e(route($section, $key)) ?>" <?= $topic === $key ? 'aria-current="page"' : '' ?>><?= e($name) ?></a><?php endforeach; ?>
        </nav>
      <?php endif; ?>
      <details class="panel help">
        <summary>كيف أضيف أو أحذف؟</summary>
        <?php if ($section === 'duas'): ?>
          <ol>
            <li>اختر الموضوع من الشريط أعلاه، ثم اضغط «إضافة».</li>
            <li>اختر السورة واكتب رقم أول آية وآخر آية، ثم «حفظ في المسودة».</li>
            <li>للحذف: افتح الدعاء من القائمة، ثم «حذف من المسودة».</li>
            <li>لا يظهر شيء في التطبيق حتى تضغط «راجع وانشر» أعلى الصفحة.</li>
          </ol>
        <?php elseif ($section === 'daily_duas'): ?>
          <p>هذه قائمة مستقلة للشاشة الرئيسية. اكتب نص الدعاء فقط، ومعناه ومصدره باللغتين. تحفظ التعديلات في المسودة حتى النشر.</p>
        <?php elseif ($section === 'hisn'): ?>
          <ol>
            <li>اضغط «إضافة» لموضوع جديد، أو افتح موضوعًا موجودًا.</li>
            <li>اكتب أذكارك في مربع «أذكار وأدعية خاصة»: كل ذكر فقرة، وبين كل ذكرين سطر فيه <bdi>---</bdi>. يمكنك إضافة «العنوان:» و«المصدر:» في أول أو آخر الفقرة.</li>
            <li>أرقام الأبواب والأحاديث اختيارية؛ امسح أي رقم منها لحذف ما جاء من المصدر.</li>
            <li>لحذف موضوع كامل: افتحه ثم «حذف من المسودة». ثم «راجع وانشر».</li>
          </ol>
        <?php else: ?>
          <ol>
            <li>اضغط «إضافة»، واكتب العنوان بالعربية والإنجليزية ومعرّفًا بحروف إنجليزية صغيرة (مثل <bdi>my-dua-1</bdi>).</li>
            <li>اكتب <strong>نص الذكر بالعربية</strong> بنفسك، والمعنى بالإنجليزية والمصدر إن أردت، واترك رقم الحديث فارغًا. أو اكتب رقم حديث من HadeethEnc ليُجلب نصه تلقائيًا.</li>
            <?php if ($section === 'daily'): ?><li>اختر مجموعة واحدة على الأقل (الصباح، المساء…) ليظهر فيها الذكر.</li><?php endif; ?>
            <li>كل عنصر في القائمة يمكن حذفه، سواء أضفته أنت أو جاء من المصدر: افتحه ثم «حذف من المسودة».</li>
            <li>لا يتغيّر التطبيق حتى تضغط «راجع وانشر» أعلى الصفحة. وتظهر الأذكار التي كتبتها بنفسك في نسخ التطبيق الحديثة فقط.</li>
          </ol>
        <?php endif; ?>
      </details>
      <div class="editor-grid content-grid<?= $current !== null || $edit === 'new' ? ' has-editor' : '' ?>">
        <section class="panel" id="content-items" data-content-items tabindex="-1">
          <div class="row head"><h2>العناصر <span class="item-count"><?= e(arabicDigits((string) count($rows))) ?></span></h2><a class="button quiet" href="<?= e(route($section, $topic, 'new')) ?>#entry-editor">إضافة عنصر</a></div>
          <?php if ($rows === []): ?><p>لا توجد عناصر في هذا القسم.</p><?php endif; ?>
          <?php if (count($rows) > 5): ?>
            <label class="entry-filter" hidden>البحث في العناصر
              <input type="search" data-entry-filter autocomplete="off" placeholder="ابحث بالعنوان">
            </label>
            <p data-entry-empty role="status" hidden>لا توجد عناصر تطابق البحث.</p>
          <?php endif; ?>
          <?php require_once __DIR__ . '/bulk-view.php'; $selectable = $rows !== [] && bulkSectionListable($section) && allowedAction($user, 'delete', $section); ?>
          <?php if ($selectable): bulkForm('bulk-items', 'delete', $revision, [], 'حذف المحدد من المسودة'); endif; ?>
          <div class="entry-list">
          <?php foreach ($rows as $index => $row): ?>
          <?php $key = $row['id'] ?? (string) $index; ?>
          <div class="entry-row" data-entry-row>
          <?php if ($selectable) bulkCheckbox('bulk-items', $key, 'تحديد ' . ($section === 'duas' ? verseRangeLabel($row) : $row['title']['ar'])); ?>
          <a class="entry" href="<?= e(route($section, $topic, $key)) ?>#entry-editor" <?= $key === $edit ? 'aria-current="true"' : '' ?>>
            <strong><?= $section === 'duas' ? e(verseRangeLabel($row)) : e($row['title']['ar']) ?></strong>
            <?php if ($section !== 'duas'): ?><span lang="en" dir="ltr"><?= e($row['title']['en']) ?></span><?php endif; ?>
          </a>
          </div>
          <?php endforeach; ?>
          </div>
        </section>
        <?php if ($current !== null || $edit === 'new'): ?>
        <section class="panel" id="entry-editor" tabindex="-1">
          <div class="row head">
            <h2><?= $current !== null ? 'تعديل العنصر' : 'إضافة عنصر' ?></h2>
            <a class="text-link" href="#content-items">العناصر</a>
          </div>
          <form method="post" enctype="multipart/form-data">
            <?php controls('save', $revision); ?>
            <input type="hidden" name="original" value="<?= $current !== null ? e($edit) : '' ?>">
            <?php if ($section === 'duas'): ?>
              <label>السورة
                <select name="surah" required>
                  <?php foreach ((require __DIR__ . '/quran-surahs.php') as $index => [$surahName, $verseCount]): ?>
                    <option value="<?= e($index + 1) ?>" <?= (int) ($current[0] ?? 0) === $index + 1 ? 'selected' : '' ?>><?= e(arabicDigits((string) ($index + 1)) . ' · ' . $surahName . ' (' . arabicDigits((string) $verseCount) . ' آية)') ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <div class="fields">
                <label>أول آية<input name="first" type="number" min="1" value="<?= e($current[1] ?? '') ?>" required></label>
                <label>آخر آية<input name="last" type="number" min="1" value="<?= e($current[2] ?? '') ?>" required></label>
              </div>
            <?php else: ?>
              <label>العنوان بالعربية<input name="ar" value="<?= e($current['title']['ar'] ?? '') ?>" required></label>
              <label>العنوان بالإنجليزية<input name="en" dir="ltr" value="<?= e($current['title']['en'] ?? '') ?>" required></label>
              <?php if ($section === 'hisn'): ?>
                <label>أذكار وأدعية خاصة بهذا الموضوع
                  <textarea name="own_items" rows="10" placeholder="العنوان: دعاء الكرب&#10;لا إله إلا الله العظيم الحليم...&#10;المصدر: متفق عليه&#10;---&#10;النص التالي..."><?= e(hisnOwnText($current['entries'] ?? [])) ?></textarea>
                </label>
                <p class="hint">افصل بين كل ذكر والذي يليه بسطر فيه <bdi>---</bdi>. السطور التي تبدأ بـ «العنوان:» و«المصدر:» و<bdi>Title:</bdi> و<bdi>Source:</bdi> و<bdi>English:</bdi> اختيارية، وكل سطر غيرها هو نص الذكر. احذف الفقرة لحذف الذكر.</p>
                <label>أرقام أبواب حصن المسلم (اختياري)<input name="chapters" dir="ltr" value="<?= e(implode(', ', $current['chapterIds'] ?? [])) ?>"></label>
                <label>أرقام أحاديث HadeethEnc (اختياري)<input name="hadiths" dir="ltr" value="<?= e(implode(', ', $current['hadiths'] ?? [])) ?>"></label>
              <?php else: ?>
                <?php if ($current === null): ?><label>معرّف الذكر بالإنجليزية<input name="id" dir="ltr" pattern="[a-z0-9][a-z0-9-]{0,63}" required></label><?php endif; ?>
                <label><?= $section === 'daily_duas' ? 'نص الدعاء بالعربية' : 'نص الذكر بالعربية' ?><textarea name="wording" rows="5" <?= $section === 'daily_duas' ? 'required' : '' ?>><?= e($current['wording']['ar'] ?? '') ?></textarea></label>
                <label>المعنى بالإنجليزية<textarea name="meaning" dir="ltr" rows="3" <?= $section === 'daily_duas' ? 'required' : '' ?>><?= e($current['wording']['en'] ?? $current['wording']['draftMeaningEn'] ?? '') ?></textarea></label>
                <div class="fields">
                  <label>المصدر<input <?= $section === 'daily_duas' ? 'required' : '' ?> name="source_ar" value="<?= e($current['source']['ar'] ?? '') ?>" placeholder="رواه مسلم"></label>
                  <label>Source<input <?= $section === 'daily_duas' ? 'required' : '' ?> name="source_en" dir="ltr" value="<?= e($current['source']['en'] ?? '') ?>" placeholder="Muslim"></label>
                </div>
                <?php if ($section !== 'daily_duas'): ?>
                <label>رقم الحديث في HadeethEnc (اتركه فارغًا إن كتبت النص بنفسك)<input name="hadith" type="number" min="1" value="<?= e($current['hadith'] ?? '') ?>"></label>
                <?php if ($section === 'daily'): ?>
                  <fieldset><legend>مجموعات الذكر</legend>
                  <?php foreach ($draft['adhkar']['daily']['groups'] as $group): ?>
                    <label class="check"><input type="checkbox" name="groups[]" value="<?= e($group['id']) ?>" <?= $current !== null && in_array($edit, $group['entries'], true) ? 'checked' : '' ?>><?= e($group['title']['ar']) ?></label>
                  <?php endforeach; ?>
                  </fieldset>
                  <fieldset><legend>بعد أي صلاة؟ (لمجموعة «أذكار بعد الصلاة» فقط)</legend>
                  <input type="hidden" name="prayers[]" value="">
                  <?php foreach (DHIKR_PRAYERS as $prayer => $prayerName): ?>
                    <label class="check"><input type="checkbox" name="prayers[]" value="<?= e($prayer) ?>" <?= in_array($prayer, $current['prayers'] ?? [], true) ? 'checked' : '' ?>><?= e($prayerName) ?></label>
                  <?php endforeach; ?>
                  <p class="hint">اتركها فارغة ليظهر بعد الصلوات الخمس. نسخ التطبيق الأقدم تعرضه بعد كل صلاة.</p>
                  </fieldset>
                <?php endif; ?>
                <details>
                  <summary>المراجع والصيغ البديلة</summary>
                  <label>مراجع الآيات <span dir="ltr">[[2,255,255]]</span><textarea name="quran" dir="ltr"><?= e(fieldValue($current['quran'] ?? [])) ?></textarea></label>
                  <label>صيغ بديلة للذكر <span dir="ltr">[{"hadith":5490}]</span><textarea name="variants" dir="ltr"><?= e(fieldValue($current['variants'] ?? [])) ?></textarea></label>
                </details>
                <?php
                require_once __DIR__ . '/repeat-view.php';
                if (!empty($current['variants'])) {
                    foreach ($current['variants'] as $variant) {
                        repeatEditor('variant-' . $variant['hadith'], $variant['repeat'] ?? [], 'عدد التكرارات لصيغة الحديث ' . $variant['hadith']);
                    }
                } else {
                    repeatEditor('main', $current['repeat'] ?? [], 'عدد التكرارات');
                }
                ?>
                <?php endif; ?>
              <?php endif; ?>
            <?php endif; ?>
            <?php if (in_array($section, ['daily', 'merits', 'daily_duas', 'hisn'], true)): ?>
              <fieldset>
                <legend>التسجيلات الصوتية MP3</legend>
                <?php
                $recordings = [];
                if ($section === 'hisn') {
                    foreach ($current['entries'] ?? [] as $entry) {
                        $recordings[$entry['id']] = [$entry['title']['ar'], $entry['recording'] ?? null];
                    }
                } elseif (!empty($current['variants'])) {
                    foreach ($current['variants'] as $variant) {
                        $id = $variant['hadith'];
                        $recordings['main-' . $id] = ['صيغة الحديث ' . $id, $variant['recording'] ?? null];
                    }
                } else {
                    $recordings['main'] = ['تسجيل العنصر', $current['recording'] ?? null];
                }
                ?>
                <?php foreach ($recordings as $slot => [$label, $audio]): ?>
                  <label><?= e($label) ?><input type="file" name="devotional[<?= e($slot) ?>]" accept="audio/mpeg,.mp3"></label>
                  <?php if ($audio !== null): ?>
                    <p class="hint">تسجيل محفوظ. اختَر ملف MP3 جديدًا لاستبداله.</p>
                    <label class="check"><input type="checkbox" name="remove_devotional[<?= e($slot) ?>]" value="1">حذف التسجيل الحالي</label>
                  <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($section === 'hisn' || $section === 'daily' || $section === 'merits'): ?>
                  <p class="hint">احفظ الصيغ الجديدة أولًا ثم أرفق تسجيل كل صيغة من هنا.</p>
                <?php endif; ?>
              </fieldset>
            <?php endif; ?>
            <button class="primary">حفظ في المسودة</button>
          </form>
          <?php if ($current !== null): ?>
            <?php if ($section === 'daily_duas' && allowedAction($user, 'save', $section)): ?>
              <form method="post" data-dua-drive>
                <?php controls('save', $revision); ?>
                <input type="hidden" name="op" value="drive_dua_audio">
                <input type="hidden" name="original" value="<?= e($edit) ?>">
                <label>استيراد MP3 من Google Drive
                  <input type="url" name="drive_url" dir="ltr" placeholder="https://drive.google.com/file/d/…/view" maxlength="2048" required>
                </label>
                <p class="hint">الصق رابط الملف الذي يمكن تنزيله بواسطة «أي شخص لديه الرابط». الاستيراد يستبدل تسجيل هذا الدعاء في المسودة.</p>
                <button class="quiet" data-dua-drive-button>جلب التسجيل وحفظه</button>
                <p class="hint" role="status" data-dua-drive-status hidden></p>
              </form>
            <?php endif; ?>
            <form method="post" class="delete-form">
              <?php controls('delete', $revision); ?>
              <input type="hidden" name="original" value="<?= e($edit) ?>">
              <button class="quiet danger">حذف من المسودة</button>
            </form>
            <?php require __DIR__ . '/preview-view.php'; ?>
          <?php endif; ?>
        </section>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </main>
</div>
<?php endif; ?>
<script src="admin.js?v=<?= e((string) @filemtime(__DIR__ . '/admin.js')) ?>" defer></script>
<script src="academy-editor.js?v=<?= e((string) @filemtime(__DIR__ . '/academy-editor.js')) ?>" defer></script>
<script src="academy-builder.js?v=<?= e((string) @filemtime(__DIR__ . '/academy-builder.js')) ?>" defer></script>
<script src="bulk-select.js?v=<?= e((string) @filemtime(__DIR__ . '/bulk-select.js')) ?>" defer></script>
<?php if ($section === 'screens'): ?><script src="screens.js?v=<?= e((string) @filemtime(__DIR__ . '/screens.js')) ?>" defer></script><?php endif; ?>
<?php if ($section === 'media_center'): ?><script src="media.js?v=<?= e((string) @filemtime(__DIR__ . '/media.js')) ?>" defer></script><?php endif; ?>
<?php if (m2Enabled()): ?><script src="m2.js?v=<?= e((string) @filemtime(__DIR__ . '/m2.js')) ?>" defer></script><?php endif; ?>
<?php if (m2Enabled() && $section === 'design_studio'): ?><script src="m2-design.js?v=<?= e((string) @filemtime(__DIR__ . '/m2-design.js')) ?>" defer></script><?php endif; ?>
</body>
</html>
