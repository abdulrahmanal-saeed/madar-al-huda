<?php
declare(strict_types=1);

/*
 * M2 — Unified CMS and Design Studio drafts.
 *
 * Everything added here is disabled by default with MADAR_M2=1. The module
 * adds additive SQLite tables and draft-only commands over the existing
 * library, catalog, relationship, article and appearance systems. It never
 * publishes, never edits repository assets and never repairs or rewrites
 * existing records.
 */

require_once __DIR__ . '/content.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/governance.php';
require_once __DIR__ . '/sections.php';
require_once __DIR__ . '/articles-model.php';
require_once __DIR__ . '/appearance.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/relationships-v2.php';
require_once __DIR__ . '/topics.php';
require_once __DIR__ . '/graph-analysis.php';
require_once __DIR__ . '/m1.php';
require_once __DIR__ . '/m2-design-defaults.php';
require_once __DIR__ . '/m2-recovery.php';
require_once __DIR__ . '/m2-exchange.php';
if (is_file(__DIR__ . '/m2-brand-assets.php')) require_once __DIR__ . '/m2-brand-assets.php';
require_once __DIR__ . '/m2-design-assets.php';
require_once __DIR__ . '/m2-design.php';

const M2_SCHEMA_VERSION = 1;
const M2_THEME_IMPORT_MAX_BYTES = 262144;
const M2_THEME_REVISION_LIMIT = 50;
const M2_BULK_MAX_ITEMS = 100;
const M2_LAYOUT_IMPORT_MAX_BYTES = 1048576;
const M2_CONTENT_IMPORT_MAX_BYTES = 1048576;

function m2Enabled(): bool
{
    return getenv('MADAR_M2') === '1';
}

/** Current administration language, including during POST actions before index.php sets adminLang. */
function m2CurrentAdminLang(): string
{
    $global = $GLOBALS['adminLang'] ?? null;
    if ($global === 'en' || $global === 'ar') return $global;
    if (($_GET['lang'] ?? '') === 'en' || ($_COOKIE['madar_admin_lang'] ?? '') === 'en') return 'en';
    return 'ar';
}

/** M2 bilingual administration label helper (default Arabic; English LTR when selected). */
function m2L(string $ar, string $en): string
{
    return m2CurrentAdminLang() === 'en' ? $en : $ar;
}

function m2Number(string $value): string
{
    return m2CurrentAdminLang() === 'en' ? $value : arabicDigits($value);
}

function m2PaletteProfileLabel(string $id): string
{
    $labels = [
        'regular-light' => ['العادي · فاتح', 'Regular · Light'],
        'regular-dark' => ['العادي · داكن', 'Regular · Dark'],
        'ramadan-light' => ['رمضان · فاتح', 'Ramadan · Light'],
        'ramadan-dark' => ['رمضان · داكن', 'Ramadan · Dark'],
        'eid-light' => ['العيد · فاتح', 'Eid · Light'],
        'eid-dark' => ['العيد · داكن', 'Eid · Dark'],
    ];
    if (isset($labels[$id])) return m2L($labels[$id][0], $labels[$id][1]);
    return PALETTE_PROFILES[$id] ?? $id;
}

function m2PaletteGroupLabel(string $group): string
{
    $labels = [
        'الأزرار والعناصر المميزة' => 'Buttons & accents',
        'الخلفيات والنصوص' => 'Surfaces & text',
        'واجهة اليوم والافتتاح' => 'Today & launch',
        'الحالات والتأثيرات' => 'States & effects',
    ];
    return m2CurrentAdminLang() === 'en' && isset($labels[$group]) ? $labels[$group] : $group;
}

function m2PaletteRoleLabel(string $role, string $fallback = ''): string
{
    $labels = [
        'primary' => 'Primary', 'onPrimary' => 'On primary', 'primaryContainer' => 'Primary container',
        'onPrimaryContainer' => 'On primary container', 'secondary' => 'Secondary', 'onSecondary' => 'On secondary',
        'secondaryContainer' => 'Secondary container', 'onSecondaryContainer' => 'On secondary container',
        'tertiary' => 'Tertiary', 'onTertiary' => 'On tertiary', 'tertiaryContainer' => 'Tertiary container',
        'onTertiaryContainer' => 'On tertiary container', 'surface' => 'Surface', 'onSurface' => 'On surface',
        'onSurfaceVariant' => 'On surface variant', 'surfaceDim' => 'Dim surface', 'surfaceBright' => 'Bright surface',
        'surfaceContainerLowest' => 'Lowest container', 'surfaceContainerLow' => 'Card background',
        'surfaceContainer' => 'Standard container', 'surfaceContainerHigh' => 'Elevated container',
        'surfaceContainerHighest' => 'Highest container', 'outline' => 'Outline', 'outlineVariant' => 'Dividers',
        'inverseSurface' => 'Inverse surface', 'onInverseSurface' => 'On inverse surface',
        'inversePrimary' => 'Primary on inverse', 'heroStart' => 'Reading card gradient start',
        'heroEnd' => 'Gradient end', 'heroInk' => 'Reading card text', 'splash' => 'Launch image surround',
        'error' => 'Error color', 'onError' => 'On error', 'errorContainer' => 'Error message background',
        'onErrorContainer' => 'Error message text', 'shadow' => 'Shadow', 'scrim' => 'Scrim',
        'surfaceTint' => 'Surface tint',
    ];
    if (m2CurrentAdminLang() === 'en' && isset($labels[$role])) return $labels[$role];
    return $fallback !== '' ? $fallback : $role;
}

function m2Protected(): bool
{
    return function_exists('m1Enabled') && m1Enabled() && function_exists('m1Boot');
}

function m2RequireEnabled(): void
{
    if (!m2Enabled()) {
        throw new InvalidArgumentException('ميزات M2 معطلة. فعّل MADAR_M2=1 في بيئة الاختبار أو الاعتماد.');
    }
}

/**
 * M2 is an additive layer over M1. Its writes, downloads and audit trail depend
 * on M1 being enabled so permissions, step-up, denials and append-only audit
 * cannot be bypassed by switching only MADAR_M2 on.
 */
function m2RequireProtected(): void
{
    m2RequireEnabled();
    if (!m2Protected()) {
        throw new InvalidArgumentException('يتطلب M2 تفعيل حماية M1 (MADAR_M1=1) قبل أي كتابة أو تصدير.');
    }
}

function m2EnsureColumn(PDO $db, string $table, string $column, string $definition): void
{
    $columns = array_column($db->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array($column, $columns, true)) {
        $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
    }
}

function m2Tables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec('CREATE TABLE IF NOT EXISTS m2_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, actor TEXT NOT NULL,
        action TEXT NOT NULL, object_type TEXT NOT NULL, object_id TEXT NOT NULL, detail TEXT NOT NULL DEFAULT "",
        outcome TEXT NOT NULL DEFAULT "success", revision INTEGER NOT NULL DEFAULT 0 )');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_workspace_autosaves (
        editor TEXT NOT NULL, content_type TEXT NOT NULL, record_id TEXT NOT NULL,
        base_revision INTEGER NOT NULL, base_hash TEXT NOT NULL, body TEXT NOT NULL, updated_at INTEGER NOT NULL,
        PRIMARY KEY(editor, content_type, record_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_workspace_recoveries (
        id INTEGER PRIMARY KEY AUTOINCREMENT, editor TEXT NOT NULL, content_type TEXT NOT NULL, record_id TEXT NOT NULL,
        draft_id TEXT NOT NULL, client_generation INTEGER NOT NULL DEFAULT 0,
        base_revision INTEGER NOT NULL, base_hash TEXT NOT NULL, body TEXT NOT NULL,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        UNIQUE(editor, content_type, record_id, draft_id))');
    $db->exec('CREATE INDEX IF NOT EXISTS m2_workspace_recovery_lookup ON m2_workspace_recoveries(editor, content_type, record_id, updated_at)');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_workspace_revisions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, content_type TEXT NOT NULL, record_id TEXT NOT NULL,
        revision INTEGER NOT NULL, body TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL,
        reason TEXT NOT NULL DEFAULT "", UNIQUE(content_type, record_id, revision))');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_bulk_jobs (
        id TEXT PRIMARY KEY, kind TEXT NOT NULL, action TEXT NOT NULL, actor TEXT NOT NULL,
        status TEXT NOT NULL, library_revision INTEGER NOT NULL, preview_revision INTEGER NOT NULL DEFAULT 0, payload TEXT NOT NULL,
        token_hash TEXT NOT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_bulk_items (
        job_id TEXT NOT NULL, item_key TEXT NOT NULL, status TEXT NOT NULL, detail TEXT NOT NULL DEFAULT "",
        before_hash TEXT NOT NULL DEFAULT "", after_hash TEXT NOT NULL DEFAULT "", result_json TEXT NOT NULL DEFAULT "{}",
        operation_mode TEXT NOT NULL DEFAULT "", item_revision INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY(job_id, item_key))');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_recycle_bin (
        id INTEGER PRIMARY KEY AUTOINCREMENT, content_type TEXT NOT NULL, record_id TEXT NOT NULL,
        snapshot TEXT NOT NULL, position INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT "archived",
        archived_at INTEGER NOT NULL, archived_by TEXT NOT NULL, restored_at INTEGER, restored_by TEXT,
        purged_at INTEGER, purged_by TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_theme_documents (
        id TEXT PRIMARY KEY, name_ar TEXT NOT NULL, name_en TEXT NOT NULL, base_profile TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "draft", body TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, created_by TEXT NOT NULL, updated_by TEXT NOT NULL,
        deleted_at INTEGER)');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_theme_revisions (
        theme_id TEXT NOT NULL, revision INTEGER NOT NULL, body TEXT NOT NULL, actor TEXT NOT NULL,
        at INTEGER NOT NULL, reason TEXT NOT NULL DEFAULT "", PRIMARY KEY(theme_id, revision))');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_theme_imports (
        id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, actor TEXT NOT NULL, theme_id TEXT NOT NULL,
        payload_hash TEXT NOT NULL, result TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_rights_clearances (
        content_type TEXT NOT NULL, record_id TEXT NOT NULL, status TEXT NOT NULL,
        expires_at INTEGER, note TEXT NOT NULL DEFAULT "", updated_by TEXT NOT NULL, updated_at INTEGER NOT NULL,
        PRIMARY KEY(content_type, record_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_legacy_appearance_snapshots (
        id TEXT PRIMARY KEY, body TEXT NOT NULL, digest TEXT NOT NULL, created_at INTEGER NOT NULL, created_by TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS m2_saved_filters (
        user_id TEXT NOT NULL, name TEXT NOT NULL, filters TEXT NOT NULL,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, PRIMARY KEY(user_id, name))');
    // Upgrade databases created by M2-R01 without rewriting any existing rows.
    m2EnsureColumn($db, 'm2_events', 'outcome', 'TEXT NOT NULL DEFAULT "success"');
    m2EnsureColumn($db, 'm2_events', 'revision', 'INTEGER NOT NULL DEFAULT 0');
    m2EnsureColumn($db, 'm2_bulk_items', 'operation_mode', 'TEXT NOT NULL DEFAULT ""');
    m2EnsureColumn($db, 'm2_bulk_items', 'item_revision', 'INTEGER NOT NULL DEFAULT 0');
    m2EnsureColumn($db, 'm2_bulk_jobs', 'preview_revision', 'INTEGER NOT NULL DEFAULT 0');
    m2RecoveriesMigrate($db);
    $done[$db] = true;
}

function m2Prepare(PDO $db): void
{
    m2RequireProtected();
    m2Tables($db);
    m1Boot($db);
    m1AttachAudit($db);
}

/**
 * Mandatory M2 audit event. Never swallowed: callers run inside a transaction,
 * so an audit failure rolls the write back (fail closed).
 */
function m2Event(PDO $db, string $actor, string $action, string $objectType, string $objectId, string $detail = '', string $outcome = 'success', int $revision = 0): void
{
    m2Tables($db);
    $statement = $db->prepare('INSERT INTO m2_events(at, actor, action, object_type, object_id, detail, outcome, revision) VALUES(?,?,?,?,?,?,?,?)');
    $statement->execute([time(), mb_substr($actor, 0, 80), mb_substr($action, 0, 80), mb_substr($objectType, 0, 80),
        mb_substr($objectId, 0, 120), mb_substr($detail, 0, 300), mb_substr($outcome, 0, 40), $revision]);
}

function m2Actor(array $user): string
{
    return 'user:' . (int) ($user['id'] ?? 0);
}

function m2AssertAllowed(array $user, string $action, string $section): void
{
    m2RequireProtected();
    if (function_exists('allowedAction') && !allowedAction($user, $action, $section)) {
        throw new InvalidArgumentException('صلاحيات حسابك لا تسمح بهذا الإجراء.');
    }
}

/**
 * Owner decision (recorded in docs/ADMIN_M2_VALIDATION.md and
 * docs/ADMIN_M2_SOURCE_OWNERSHIP.md): the project owner is the sole
 * administrative owner/overseer of all eight registered sources and all
 * registered content types. Administrative ownership is deliberately separate
 * from M2 content editability and never overrides source/right/review limits.
 */
const M2_ADMIN_OWNER_NAME = 'مالك المشروع — المسؤول الإداري الوحيد';
const M2_ADMIN_OWNER_EVIDENCE = 'قرار المالك الموثق في M2-R02: المالك هو المسؤول الإداري/المشرف الوحيد على المصادر الثمانية المسجلة وكل أنواع المحتوى المسجلة؛ الملكية الإدارية لا تمنح تعديل النصوص الدينية المثبتة ولا تتجاوز الموافقات أو الحقوق.';
const M2_EDITABLE_SOURCE_TYPES = ['article', 'library_sections'];

function m2SourceMatrix(): array
{
    return [
        'quran' => ['label' => ['ar' => 'مصدر القرآن المثبت', 'en' => 'Pinned Quran source'], 'store' => 'pinned Mushaf / quran text assets'],
        'tafsir' => ['label' => ['ar' => 'مصدر التفاسير والإصدارات', 'en' => 'Tafsir releases'], 'store' => 'tafsir tables + QUL releases'],
        'hadith' => ['label' => ['ar' => 'مصدر الحديث', 'en' => 'Hadith store'], 'store' => 'hadith tables'],
        'fiqh' => ['label' => ['ar' => 'مصدر الفقه', 'en' => 'Fiqh store'], 'store' => 'fiqh tables'],
        'library' => ['label' => ['ar' => 'مصادر مكتبة اللوحة', 'en' => 'Dashboard library stores'], 'store' => 'library draft/published + lessons tables'],
        'academy' => ['label' => ['ar' => 'مصدر الأكاديمية', 'en' => 'Academy store'], 'store' => 'academy tables'],
        'package' => ['label' => ['ar' => 'أنواع الحزم القابلة للتوسعة', 'en' => 'Extensible package types'], 'store' => 'catalog_metadata overlay'],
        'lesson-store' => ['label' => ['ar' => 'مخزن دروس الرحلات', 'en' => 'Journey lesson store'], 'store' => 'lesson_items / lesson_versions'],
    ];
}

function m2SpecializedAdminDomain(string $type): array
{
    $map = [
        'quran_surah' => 'tafsir', 'quran_verse' => 'tafsir', 'quran_verse_range' => 'tafsir', 'tafsir' => 'tafsir',
        'hadith_book' => 'hadith_editor', 'hadith_chapter' => 'hadith_editor', 'hadith' => 'hadith_editor',
        'fiqh_category' => 'fiqh_editor', 'fiqh_issue' => 'fiqh_editor',
        'adhkar' => 'daily', 'hisn' => 'hisn', 'dua' => 'daily_duas', 'merit' => 'merits', 'name_of_allah' => 'names',
        'article' => 'articles', 'lesson' => 'journeys', 'quiz' => 'journeys',
        'prophet_story' => 'stories', 'prophet_episode' => 'stories',
        'seerah_season' => 'library_sections', 'seerah_episode' => 'library_sections',
        'companion_story' => 'library_sections', 'companion_episode' => 'library_sections',
        'library_series' => 'library_sections', 'library_episode' => 'library_sections',
        'academy_level' => 'academy', 'academy_track' => 'academy', 'academy_lesson' => 'academy',
        'academy_activity' => 'academy', 'academy_flashcard' => 'academy', 'academy_assessment' => 'academy',
        'academy_question' => 'academy',
        'ramadan_session' => 'catalog', 'tafsir_journey_unit' => 'tafsir_journey',
        'tafsir_media_episode' => 'tafsir_journey', 'future_journey_session' => 'journeys', 'journey_lesson' => 'journeys',
    ];
    return ['section' => $map[$type] ?? 'catalog', 'label' => $map[$type] ?? 'catalog'];
}

/** Administrative source owner + separate M2 editability for every registered type. */
function m2SourceOwner(string $contentType): array
{
    $matrix = m2SourceMatrix();
    // Recycle operations use the singular object type name for the layout policy.
    $policyType = $contentType === 'library_section' ? 'library_sections' : $contentType;
    $special = [
        'library_sections' => ['source' => 'library', 'store' => 'library.appearance.sections'],
        'article' => ['source' => 'library', 'store' => 'library.articles'],
    ];
    if (isset($special[$policyType])) {
        $sourceKey = $special[$policyType]['source'];
        $store = $special[$policyType]['store'];
    } else {
        $definition = catalogType($policyType);
        if ($definition === null) {
            return ['source_store' => 'unknown', 'source_key' => 'unknown', 'source_name' => null,
                'owner_name' => null, 'owner_evidence' => 'نوع غير مسجل', 'status' => 'unsupported',
                'administrative_owner' => false, 'editable' => false, 'content_editable' => false,
                'editability_reason' => 'نوع غير مسجل في الکتالوج.', 'admin_section' => null, 'admin_label' => null];
        }
        $sourceKey = (string) ($definition['source'] ?? 'unknown');
        $store = (string) ($definition['source'] ?? 'unknown');
    }
    if (!isset($matrix[$sourceKey])) {
        return ['source_store' => $store, 'source_key' => $sourceKey, 'source_name' => null,
            'owner_name' => null, 'owner_evidence' => 'مصدر غير مدرج ضمن المصادر الثمانية', 'status' => 'unsupported',
            'administrative_owner' => false, 'editable' => false, 'content_editable' => false,
            'editability_reason' => 'مصدر غير مدرج ضمن المصفوفة المعتمدة.', 'admin_section' => null, 'admin_label' => null];
    }
    $editable = in_array($policyType, M2_EDITABLE_SOURCE_TYPES, true);
    $domain = m2SpecializedAdminDomain($policyType);
    return [
        'source_store' => $store,
        'source_key' => $sourceKey,
        'source_name' => $matrix[$sourceKey]['label'],
        'owner_name' => M2_ADMIN_OWNER_NAME,
        'owner_evidence' => M2_ADMIN_OWNER_EVIDENCE,
        'status' => 'verified_owner',
        'administrative_status' => 'verified_owner',
        'administrative_owner' => true,
        'editable' => $editable,
        'content_editable' => $editable,
        'editability_reason' => $editable
            ? 'مسودة تحرير M2 متاحة حسب صلاحية الدور؛ النشر يبقى خارج M2.'
            : 'المالك هو المسؤول الإداري للمصدر، لكن تحرير هذا النوع غير ممكّن داخل M2 (حدود مصدر/حقوق/مراجعة أو مجال متخصص خارج نطاق M2).',
        'admin_section' => $domain['section'],
        'admin_label' => $domain['label'],
    ];
}

function m2Can(array $user, string $action, string $section): bool
{
    return m2Protected() && m2Enabled() && function_exists('allowedAction') && allowedAction($user, $action, $section);
}

/**
 * Original-type authorization used alongside route/action authorization for
 * archive, restore, purge, bulk and import. Route roles alone are never enough.
 */
function m2TypeAuthorized(array $user, string $type, string $operation = ''): void
{
    $owner = m2SourceOwner($type);
    if (!($owner['administrative_owner'] ?? false)) {
        throw new InvalidArgumentException('نوع غير مدرج في مصفوفة المسؤولية المعتمدة.');
    }
    if (!($owner['editable'] ?? false)) {
        throw new InvalidArgumentException('تحرير النوع ' . $type . ' غير ممكّن في M2: ' . ($owner['editability_reason'] ?? ''));
    }
    if (in_array($type, ['library_sections', 'library_section'], true)) {
        if (($user['role'] ?? '') !== 'owner') {
            throw new InvalidArgumentException('صلاحيات هذا الدور لا تسمح بإدارة أقسام المكتبة (المالك فقط).');
        }
        return;
    }
    if ($type === 'article') {
        if (!in_array($user['role'] ?? '', ['owner', 'reviewer', 'editor'], true)) {
            throw new InvalidArgumentException('صلاحيات هذا الدور لا تسمح بتحرير المقالات.');
        }
        $actionForDenial = match ($operation) {
            'archive' => 'm2_recycle_archive',
            'restore' => 'm2_recycle_restore',
            'purge' => 'm2_recycle_purge',
            default => 'm2_workspace_save',
        };
        if (in_array($actionForDenial, $user['denied'] ?? [], true)) {
            throw new InvalidArgumentException('صلاحية هذا الإجراء مسحوبة من الحساب.');
        }
        return;
    }
    throw new InvalidArgumentException('نوع غير مدعوم.');
}

function m2TypeCapabilities(PDO $db, string $type, array $user): array
{
    $owner = m2SourceOwner($type);
    $definition = catalogType($type);
    $domain = ['section' => $owner['admin_section'] ?? 'catalog', 'label' => $owner['admin_label'] ?? 'catalog'];
    $actions = ['view' => true, 'edit' => false, 'autosave' => false, 'compare' => false, 'undo' => false, 'archive' => false, 'export' => false, 'layout_import' => false];
    if ($type === 'article' && $owner['editable']) {
        $actions['edit'] = m2Can($user, 'm2_workspace_save', 'workspace');
        $actions['autosave'] = m2Can($user, 'm2_workspace_autosave', 'workspace');
        $actions['compare'] = m2Can($user, 'm2_workspace_save', 'workspace');
        $actions['undo'] = m2Can($user, 'm2_workspace_undo', 'workspace');
        $actions['archive'] = m2Can($user, 'm2_recycle_archive', 'recycle_bin');
        $actions['export'] = m2Can($user, 'm2_bulk_export', 'bulk_center');
    } elseif ($type === 'library_sections' && $owner['editable']) {
        $actions['layout_import'] = m2Can($user, 'm2_layout_import', 'library_sections');
        $actions['archive'] = ($user['role'] ?? '') === 'owner' && m2Can($user, 'm2_recycle_archive', 'recycle_bin');
    }
    $blocked = [];
    foreach (['edit', 'autosave', 'archive', 'export', 'layout_import'] as $action) {
        if (empty($actions[$action])) {
            $blocked[$action] = $type === 'library_sections' && $action === 'edit'
                ? 'تعديل الأقسام يتم عبر استيراد التخطيط فقط؛ تحرير المحتوى العام غير مفعّل.'
                : ($owner['editability_reason'] ?? 'غير مصرّح لهذا الدور أو خارج نطاق M2.');
            if ($owner['editable'] && in_array($action, ['edit','archive','export'], true) && $actions['view']) {
                // Editable type but this role lacks the specific action permission.
                $blocked[$action] = 'صلاحية الدور الحالي لا تشمل هذا الإجراء.';
            }
        }
    }
    return [
        'contentType' => $type,
        'definition' => $definition,
        'owner' => $owner,
        'administrativeOwner' => $owner,
        'contentEditable' => $owner['editable'],
        'editabilityReason' => $owner['editability_reason'],
        'specializedAdmin' => $domain,
        'publicationState' => 'source-owned',
        'actions' => $actions,
        'blocked' => $blocked,
        'labels' => ['edit' => 'تحرير مسودة', 'archive' => 'أرشفة', 'export' => 'تصدير', 'compare' => 'مقارنة', 'undo' => 'تراجع', 'layout_import' => 'استيراد تخطيط'],
    ];
}

/* -------------------------------------------------------------------------
 * REQ-031 — Library section ordering, visibility and custom links
 * ---------------------------------------------------------------------- */

function m2ValidateLinkUrl(string $url): string
{
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
        throw new InvalidArgumentException('رابط غير صالح.');
    }
    $parts = parse_url($url);
    if ($parts === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('الرابط يجب أن يكون HTTPS بدون بيانات دخول.');
    }
    $host = strtolower(trim((string) $parts['host'], '[]'));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') ||
        $host === '::1' || str_starts_with($host, 'fc') || str_starts_with($host, 'fd') || str_starts_with($host, 'fe80:')) {
        throw new InvalidArgumentException('وجهة الرابط المحلية أو الخاصة غير مسموحة.');
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $private = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        if ($private) throw new InvalidArgumentException('عنوان الشبكة الخاصة غير مسموح.');
    }
    return $url;
}

function m2SectionsSnapshot(PDO $db): array
{
    m2RequireEnabled();
    $state = library($db);
    $draft = json_decode((string) $state['draft'], true, 64, JSON_THROW_ON_ERROR);
    return ['schemaVersion' => 1, 'revision' => (int) $state['revision'], 'sections' => currentSections($draft)];
}

function m2SectionPair(mixed $pair, int $maxBytes, bool $required, string $label): array
{
    if (!is_array($pair) || array_is_list($pair) || array_diff(array_keys($pair), ['ar','en']) !== []) {
        throw new InvalidArgumentException($label . ' يجب أن يحتوي العربية والإنجليزية فقط.');
    }
    $out = [];
    foreach (['ar','en'] as $lang) {
        $value = $pair[$lang] ?? null;
        if (!is_string($value) || strlen($value) > $maxBytes || ($required && trim($value) === '')) {
            throw new InvalidArgumentException($label . ' ثنائي اللغة غير صالح.');
        }
        $out[$lang] = $value;
    }
    return $out;
}

/** Strict schema for library seasons/episodes/media; mirrors library-media.php contracts. */
function m2ValidateSectionSeasons(mixed $seasons, string $sectionId, ?array &$seenGlobalMedia = null): array
{
    if (!is_array($seasons) || !array_is_list($seasons)) throw new InvalidArgumentException('مواسم القسم غير صالحة.');
    if (count($seasons) > MAX_LIBRARY_SEASONS) throw new InvalidArgumentException('عدد مواسم القسم يتجاوز الحد.');
    $out = [];
    $seenSeasons = [];
    $seenEpisodes = [];
    $seenMedia = $seenGlobalMedia ?? [];
    foreach ($seasons as $season) {
        if (!is_array($season) || array_is_list($season)) throw new InvalidArgumentException('موسم غير صالح.');
        if (array_diff(array_keys($season), ['id','title','episodes']) !== [] || array_diff(['id','title','episodes'], array_keys($season)) !== []) {
            throw new InvalidArgumentException('حقول الموسم غير صالحة أو غير مكتملة.');
        }
        $sid = $season['id'] ?? null;
        if (!is_string($sid) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $sid) !== 1 || isset($seenSeasons[$sid])) {
            throw new InvalidArgumentException('معرّف موسم غير صالح أو مكرر.');
        }
        $seenSeasons[$sid] = true;
        $stitle = m2SectionPair($season['title'] ?? null, 300, true, 'عنوان الموسم');
        $episodes = $season['episodes'] ?? null;
        if (!is_array($episodes) || !array_is_list($episodes) || count($episodes) > MAX_SEASON_EPISODES) {
            throw new InvalidArgumentException('حلقات الموسم غير صالحة.');
        }
        $cleanEpisodes = [];
        $seenNumbers = [];
        foreach ($episodes as $episode) {
            if (!is_array($episode) || array_is_list($episode)) throw new InvalidArgumentException('حلقة غير صالحة.');
            if (array_diff(array_keys($episode), ['id','number','title','media']) !== [] ||
                array_diff(['id','number','title','media'], array_keys($episode)) !== []) {
                throw new InvalidArgumentException('حقول الحلقة غير صالحة أو غير مكتملة.');
            }
            $eid = $episode['id'] ?? null;
            if (!is_string($eid) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $eid) !== 1 || isset($seenEpisodes[$eid])) {
                throw new InvalidArgumentException('معرّف حلقة غير صالح أو مكرر.');
            }
            $seenEpisodes[$eid] = true;
            $number = $episode['number'] ?? null;
            if (!is_int($number) || $number < 1 || $number > 999999 || isset($seenNumbers[$number])) {
                throw new InvalidArgumentException('رقم الحلقة غير صالح أو مكرر داخل الموسم.');
            }
            $seenNumbers[$number] = true;
            $etitle = m2SectionPair($episode['title'] ?? null, 300, true, 'عنوان الحلقة');
            $media = $episode['media'] ?? null;
            if (!is_array($media) || array_is_list($media) || array_diff(array_keys($media), ['audio','video']) !== []) {
                throw new InvalidArgumentException('بيانات وسائط الحلقة غير صالحة.');
            }
            $cleanMedia = [];
            foreach ($media as $format => $descriptor) {
                if (!is_array($descriptor) || array_is_list($descriptor)) throw new InvalidArgumentException('وصف وسائط الحلقة غير صالح.');
                if (array_diff(array_keys($descriptor), ['file','bytes','sha256']) !== [] ||
                    array_diff(['file','bytes'], array_keys($descriptor)) !== []) {
                    throw new InvalidArgumentException('حقول وسائط الحلقة غير صالحة أو غير مكتملة.');
                }
                $file = $descriptor['file'] ?? null;
                $expectedExt = $format === 'audio' ? '.mp3' : '.mp4';
                if (!is_string($file) || strlen($file) > 200 || str_contains($file, '..') ||
                    preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D', $file) !== 1 ||
                    !str_ends_with(strtolower($file), $expectedExt)) {
                    throw new InvalidArgumentException('اسم ملف الوسائط غير صالح أو لا يطابق الصيغة.');
                }
                if (isset($seenMedia[$file])) throw new InvalidArgumentException('ملف الوسائط مكرر المرجع بين الحلقات: ' . $file);
                $seenMedia[$file] = true;
                $bytes = $descriptor['bytes'] ?? null;
                if (!is_int($bytes) || $bytes < 1 || $bytes > 2147483648) throw new InvalidArgumentException('حجم ملف الوسائط غير صالح.');
                $cleanDescriptor = ['file' => $file, 'bytes' => $bytes];
                if (array_key_exists('sha256', $descriptor)) {
                    $sha = $descriptor['sha256'];
                    if (!is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1) {
                        throw new InvalidArgumentException('بصمة ملف الوسائط غير صالحة.');
                    }
                    $cleanDescriptor['sha256'] = $sha;
                }
                $cleanMedia[$format] = $cleanDescriptor;
            }
            $cleanEpisodes[] = ['id' => $eid, 'number' => $number, 'title' => $etitle, 'media' => $cleanMedia];
        }
        $out[] = ['id' => $sid, 'title' => $stitle, 'episodes' => $cleanEpisodes];
    }
    if ($seenGlobalMedia !== null) $seenGlobalMedia = $seenMedia;
    return $out;
}

function m2SectionsValidate(array $layout, array $current): array
{
    if (!is_array($layout) || !array_is_list($layout)) throw new InvalidArgumentException('تنسيق أقسام المكتبة غير صالح.');
    if (count($layout) > count(BUILTIN_SECTIONS) + MAX_CUSTOM_SECTIONS) throw new InvalidArgumentException('عدد الأقسام يتجاوز الحد.');
    $allowedKeys = ['id','kind','visible','title','subtitle','contentType','items','seasons'];
    $out = [];
    $seen = [];
    $seenGlobalMedia = [];
    $currentById = [];
    foreach ($current as $section) {
        if (is_array($section) && is_string($section['id'] ?? null)) $currentById[$section['id']] = $section;
    }
    foreach ($layout as $section) {
        if (!is_array($section) || array_is_list($section)) throw new InvalidArgumentException('قسم غير صالح.');
        if (array_diff(array_keys($section), $allowedKeys) !== []) throw new InvalidArgumentException('حقول قسم غير مسموحة.');
        $id = $section['id'] ?? null;
        $kind = $section['kind'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1 || isset($seen[$id])) {
            throw new InvalidArgumentException('معرّف قسم غير صالح أو مكرر.');
        }
        $seen[$id] = true;
        if (!in_array($kind, ['builtin', 'links'], true)) throw new InvalidArgumentException('نوع القسم غير معروف.');
        if ($kind === 'builtin') {
            if (!isset(BUILTIN_SECTIONS[$id])) throw new InvalidArgumentException('قسم أساسي غير معروف.');
            if (array_diff(array_keys($section), ['id','kind','visible']) !== []) throw new InvalidArgumentException('لا يمكن تعديل بيانات قسم أساسي.');
            $out[] = ['id' => $id, 'kind' => 'builtin', 'visible' => ($section['visible'] ?? true) === true];
            continue;
        }
        if (isset(BUILTIN_SECTIONS[$id])) throw new InvalidArgumentException('معرّف قسم أساسي لا يستخدم لقسم إضافي.');
        if (!is_bool($section['visible'] ?? null)) throw new InvalidArgumentException('حالة الظهور غير صالحة.');
        $title = m2SectionPair($section['title'] ?? null, 300, true, 'عنوان القسم');
        $clean = ['id' => $id, 'kind' => 'links', 'visible' => $section['visible'], 'title' => $title];
        if (array_key_exists('subtitle', $section)) {
            $clean['subtitle'] = m2SectionPair($section['subtitle'], 300, false, 'وصف القسم');
        }
        if (array_key_exists('contentType', $section)) {
            if (!in_array($section['contentType'], ['', 'seerah', 'companions'], true)) throw new InvalidArgumentException('نوع محتوى القسم غير صالح.');
            if ($section['contentType'] !== '') {
                if (isset(HADITH_LIBRARY_SECTION_TYPES[$id]) && HADITH_LIBRARY_SECTION_TYPES[$id] !== $section['contentType']) {
                    throw new InvalidArgumentException('نوع محتوى القسم يتعارض مع الربط الداخلي المثبت.');
                }
                $clean['contentType'] = $section['contentType'];
            }
        }
        $items = $section['items'] ?? [];
        if (!is_array($items) || !array_is_list($items) || count($items) > MAX_SECTION_ITEMS) throw new InvalidArgumentException('قائمة روابط القسم غير صالحة.');
        $clean['items'] = [];
        foreach ($items as $item) {
            if (!is_array($item) || array_is_list($item) || array_diff(array_keys($item), ['title','url']) !== []) throw new InvalidArgumentException('رابط غير صالح في القسم.');
            $it = m2SectionPair($item['title'] ?? null, 300, true, 'عنوان الرابط');
            if (!is_string($item['url'] ?? null)) throw new InvalidArgumentException('رابط غير صالح.');
            $clean['items'][] = ['title' => $it, 'url' => m2ValidateLinkUrl($item['url'])];
        }
        $currentSection = $currentById[$id] ?? null;
        $hasIncomingSeasons = array_key_exists('seasons', $section);
        $incomingSeasons = [];
        if ($currentSection !== null) {
            if (($currentSection['kind'] ?? '') !== 'links') throw new InvalidArgumentException('لا يمكن تحويل قسم أساسي إلى قسم روابط.');
            if ($hasIncomingSeasons) {
                $incomingSeenGlobal = $seenGlobalMedia;
                $incomingSeasons = m2ValidateSectionSeasons($section['seasons'], $id, $incomingSeenGlobal);
            }
            $serverSeasons = m2ValidateSectionSeasons($currentSection['seasons'] ?? [], $id, $seenGlobalMedia);
            if ($hasIncomingSeasons && encode($incomingSeasons) !== encode($serverSeasons)) {
                throw new InvalidArgumentException('المواسم والحلقات والوسائط مملوكة للخادم؛ لا يمكن تعديلها عبر استيراد تخطيط M2.');
            }
            if (array_key_exists('seasons', $currentSection)) $clean['seasons'] = $serverSeasons;
        } else {
            if ($hasIncomingSeasons) $incomingSeasons = m2ValidateSectionSeasons($section['seasons'], $id, $seenGlobalMedia);
            if ($incomingSeasons !== []) throw new InvalidArgumentException('لا يمكن إنشاء مواسم عبر استيراد تخطيط M2؛ أنشئ القسم ثم أضف المواسم من مسارها.');
            if ($hasIncomingSeasons) $clean['seasons'] = [];
        }
        $out[] = $clean;
    }
    foreach (array_keys(BUILTIN_SECTIONS) as $builtin) {
        if (!isset($seen[$builtin])) throw new InvalidArgumentException('يجب الحفاظ على جميع أقسام المكتبة الأساسية: ' . $builtin);
    }
    foreach ($currentById as $id => $section) {
        if (($section['kind'] ?? '') === 'links' && !isset(BUILTIN_SECTIONS[$id]) && !isset($seen[$id])) {
            throw new InvalidArgumentException('لا يمكن إسقاط قسم إضافي موجود أثناء استيراد التخطيط: ' . $id);
        }
    }
    return $out;
}

function m2SectionsDiff(array $before, array $after): array
{
    $old = []; $new = [];
    foreach ($before as $index => $section) if (is_array($section) && is_string($section['id'] ?? null)) $old[$section['id']] = ['index' => $index, 'section' => $section];
    foreach ($after as $index => $section) if (is_array($section) && is_string($section['id'] ?? null)) $new[$section['id']] = ['index' => $index, 'section' => $section];
    $changes = [];
    foreach ($new as $id => $entry) {
        $section = $entry['section'];
        if (!isset($old[$id])) {
            $changes[] = ['id' => $id, 'type' => 'added', 'order' => $entry['index'], 'kind' => $section['kind'] ?? ''];
            continue;
        }
        $prev = $old[$id];
        $oldSection = $prev['section'];
        $fields = [];
        if ($prev['index'] !== $entry['index']) $fields['order'] = ['before' => $prev['index'], 'after' => $entry['index']];
        foreach (['visible','title','subtitle','contentType'] as $field) {
            $a = $oldSection[$field] ?? null; $b = $section[$field] ?? null;
            if ($a !== $b) $fields[$field] = ['before' => $a, 'after' => $b];
        }
        $oldItems = $oldSection['items'] ?? []; $newItems = $section['items'] ?? [];
        if ($oldItems !== $newItems) $fields['items'] = ['before' => count($oldItems), 'after' => count($newItems)];
        $oldSeasons = $oldSection['seasons'] ?? []; $newSeasons = $section['seasons'] ?? [];
        if ($oldSeasons !== $newSeasons) $fields['seasons'] = ['before' => count($oldSeasons), 'after' => count($newSeasons)];
        if ($fields !== []) $changes[] = ['id' => $id, 'type' => 'changed', 'fields' => $fields];
    }
    foreach ($old as $id => $entry) {
        if (!isset($new[$id])) $changes[] = ['id' => $id, 'type' => 'removed', 'order' => $entry['index'], 'kind' => $entry['section']['kind'] ?? ''];
    }
    return ['changes' => $changes, 'removed' => array_values(array_map(static fn ($c) => $c['id'], array_filter($changes, static fn ($c) => $c['type'] === 'removed'))),
        'added' => array_values(array_map(static fn ($c) => $c['id'], array_filter($changes, static fn ($c) => $c['type'] === 'added')))];
}

function m2SectionsPreview(PDO $db, array $user, array $layout, int $expectedRevision): array
{
    m2AssertAllowed($user, 'm2_layout_import', 'library_sections');
    m2TypeAuthorized($user, 'library_sections', 'import');
    m2Tables($db);
    $row = library($db);
    if ((int) $row['revision'] !== $expectedRevision) throw new M2ConflictException('تعارض: تغيّرت مسودة المكتبة. أعد التحميل قبل المعاينة.', ['revision' => (int) $row['revision']]);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $current = currentSections($draft);
    $validated = m2SectionsValidate($layout, $current);
    $diff = m2SectionsDiff($current, $validated);
    $dependencies = [];
    foreach ($validated as $section) {
        if (($section['kind'] ?? '') !== 'links') continue;
        $items = count($section['items'] ?? []);
        $seasons = $section['seasons'] ?? [];
        $episodes = 0; $media = 0;
        foreach ($seasons as $season) {
            $episodes += count($season['episodes'] ?? []);
            foreach ($season['episodes'] ?? [] as $episode) $media += count($episode['media'] ?? []);
        }
        $dependencies[] = ['id' => $section['id'], 'items' => $items, 'seasons' => count($seasons), 'episodes' => $episodes, 'media' => $media, 'serverOwnedSeasons' => true];
    }
    return ['libraryRevision' => (int) $row['revision'], 'diff' => $diff, 'dependencies' => $dependencies,
        'counts' => ['before' => count($current), 'after' => count($validated), 'changed' => count($diff['changes'])],
        'destructive' => $diff['removed'] !== [] || count(array_filter($diff['changes'], static fn ($c) => $c['type'] === 'changed')) > 0];
}

function m2SectionsApply(PDO $db, array $user, array $layout, int $expectedRevision): array
{
    m2AssertAllowed($user, 'm2_layout_import', 'library_sections');
    m2TypeAuthorized($user, 'library_sections', 'import');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $layout, $expectedRevision): array {
        m2AssertAllowed($user, 'm2_layout_import', 'library_sections');
        m2TypeAuthorized($user, 'library_sections', 'import');
        $row = library($db);
        if ((int) $row['revision'] !== $expectedRevision) {
            throw new InvalidArgumentException('تعارض: تغيّرت مسودة المكتبة. أعد تحميل ترتيب الأقسام ثم أعد المحاولة.');
        }
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        $current = currentSections($draft);
        $sections = m2SectionsValidate($layout, $current);
        $diff = m2SectionsDiff($current, $sections);
        $draft['appearance']['sections'] = $sections;
        $body = encode($draft);
        if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException('تجاوزت مسودة المكتبة حد الحجم؛ أُلغيت الكتابة.');
        $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([$body]);
        $newRevision = $expectedRevision + 1;
        m2Event($db, m2Actor($user), 'm2.layout.import', 'library_sections', 'sections',
            'revision=' . $newRevision . ';sections=' . count($sections) . ';changes=' . count($diff['changes']), 'success', $newRevision);
        return ['revision' => $newRevision, 'sections' => $sections, 'diff' => $diff];
    });
}

/* -------------------------------------------------------------------------
 * REQ-202 — Editing workspace (articles in the shared library draft)
 * ---------------------------------------------------------------------- */

class M2ConflictException extends RuntimeException
{
    public function __construct(string $message, public readonly array $current = [])
    {
        parent::__construct($message);
    }
}

function m2ArticleHash(array $record): string
{
    return hash('sha256', encode($record));
}

function m2ArticleBaseRecord(array $article): array
{
    $defaults = [
        'categoryId' => null, 'title' => ['ar' => '', 'en' => ''], 'description' => ['ar' => '', 'en' => ''],
        'body' => ['ar' => '', 'en' => ''], 'references' => ['ar' => '', 'en' => ''],
        'tags' => ['ar' => [], 'en' => []], 'relatedIds' => [], 'source' => null, 'coverImage' => null,
        'order' => 0, 'featured' => false,
    ];
    $out = [];
    foreach ($defaults as $key => $default) $out[$key] = $article[$key] ?? $default;
    foreach (['title','description','body','references'] as $pair) {
        if (!is_array($out[$pair])) $out[$pair] = ['ar' => '', 'en' => ''];
        foreach (['ar','en'] as $lang) if (!is_string($out[$pair][$lang] ?? null)) $out[$pair][$lang] = '';
    }
    foreach (['ar','en'] as $lang) if (!is_array($out['tags'][$lang] ?? null)) $out['tags'][$lang] = [];
    if (!is_array($out['relatedIds'])) $out['relatedIds'] = [];
    return $out;
}

function m2WorkspaceState(PDO $db, string $recordId): ?array
{
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $record = null;
    foreach ($draft['library']['articles'] ?? [] as $article) {
        if (($article['id'] ?? null) === $recordId) { $record = $article; break; }
    }
    if ($record === null) return null;
    $published = null;
    $pubPayload = json_decode((string) ($row['published'] ?? 'null'), true, 64, JSON_THROW_ON_ERROR);
    foreach ($pubPayload['library']['articles'] ?? [] as $article) {
        if (($article['id'] ?? null) === $recordId) { $published = $article; break; }
    }
    return ['record' => $record, 'hash' => m2ArticleHash($record), 'libraryRevision' => (int) $row['revision'],
        'published' => $published !== null && $published === $record, 'categories' => articleCategories($draft)];
}

function m2WorkspaceList(PDO $db): array
{
    m2RequireEnabled();
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $pubPayload = json_decode((string) ($row['published'] ?? 'null'), true, 64, JSON_THROW_ON_ERROR);
    $pub = array_column($pubPayload['library']['articles'] ?? [], null, 'id');
    $out = [];
    foreach ($draft['library']['articles'] ?? [] as $article) {
        if (!is_array($article) || !is_string($article['id'] ?? null)) continue;
        $id = $article['id'];
        $out[] = [
            'id' => $id, 'title' => $article['title'] ?? ['ar' => $id, 'en' => $id],
            'categoryId' => $article['categoryId'] ?? null, 'hash' => m2ArticleHash($article),
            'updatedAt' => isset($article['updatedAt']) ? (int) $article['updatedAt'] : null,
            'published' => isset($pub[$id]) && $pub[$id] === $article,
            'missingRequired' => m2ArticleProblems($article, articleCategories($draft)),
        ];
    }
    return $out;
}

function m2ArticleProblems(array $candidate, array $categories): array
{
    $problems = [];
    try { articleValidate($candidate, $categories, true); }
    catch (InvalidArgumentException $failure) { $problems[] = $failure->getMessage(); }
    return $problems;
}

function m2WorkspaceInput(string $id, array $input, array $categories, array $base): array
{
    if (!articleId($id) || $id !== (string) ($base['id'] ?? $id)) throw new InvalidArgumentException('معرّف المقال غير صالح أو لا يمكن تغييره.');
    $allowed = ['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'];
    if (array_diff(array_keys($input), $allowed) !== []) throw new InvalidArgumentException('حقول محرر غير معروفة.');
    $next = m2ArticleBaseRecord($base + ['id' => $id]);
    $next['id'] = $id;
    if (array_key_exists('categoryId', $input)) {
        $cat = $input['categoryId'];
        if ($cat !== null && (!is_string($cat) || !articleId($cat))) throw new InvalidArgumentException('التصنيف غير صالح.');
        $next['categoryId'] = $cat === '' ? null : $cat;
    }
    foreach (['title','description','body','references'] as $pair) {
        if (!array_key_exists($pair, $input)) continue;
        $v = $input[$pair];
        if (!is_array($v) || array_diff(array_keys($v), ['ar','en']) !== [] || !is_string($v['ar'] ?? null) || !is_string($v['en'] ?? null)) {
            throw new InvalidArgumentException('الحقل ' . $pair . ' يجب أن يحتوي العربية والإنجليزية.');
        }
        $next[$pair] = ['ar' => $v['ar'], 'en' => $v['en']];
    }
    if (array_key_exists('tags', $input)) {
        $v = $input['tags'];
        if (!is_array($v) || array_diff(array_keys($v), ['ar','en']) !== []) throw new InvalidArgumentException('الوسوم غير صالحة.');
        $tags = [];
        foreach (['ar','en'] as $lang) {
            $list = $v[$lang] ?? [];
            if (!is_array($list) || !array_is_list($list) || count($list) > 40) throw new InvalidArgumentException('قائمة الوسوم غير صالحة.');
            $tags[$lang] = [];
            foreach ($list as $tag) {
                if (!is_string($tag) || trim($tag) === '' || strlen($tag) > 200) throw new InvalidArgumentException('وسم غير صالح.');
                $tags[$lang][] = trim($tag);
            }
        }
        $next['tags'] = $tags;
    }
    if (array_key_exists('relatedIds', $input)) {
        $ids = $input['relatedIds'];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 50) throw new InvalidArgumentException('المقالات المرتبطة غير صالحة.');
        $clean = [];
        foreach ($ids as $rid) {
            if (!is_string($rid) || !articleId($rid) || $rid === $id || in_array($rid, $clean, true)) throw new InvalidArgumentException('معرّف مقال مرتبط غير صالح.');
            $clean[] = $rid;
        }
        $next['relatedIds'] = $clean;
    }
    foreach (['source','coverImage'] as $field) {
        if (!array_key_exists($field, $input)) continue;
        $url = $input[$field];
        if ($url === '' || $url === null) { $next[$field] = null; continue; }
        if (!is_string($url) || !articleUrl($url)) throw new InvalidArgumentException('رابط HTTPS غير صالح في ' . $field . '.');
        $next[$field] = $url;
    }
    if (array_key_exists('order', $input)) {
        if (!is_int($input['order']) || $input['order'] < 0) throw new InvalidArgumentException('الترتيب غير صالح.');
        $next['order'] = $input['order'];
    }
    if (array_key_exists('featured', $input)) {
        if (!is_bool($input['featured'])) throw new InvalidArgumentException('قيمة featured غير صالحة.');
        $next['featured'] = $input['featured'];
    }
    $candidate = array_replace($base, $next);
    $candidate['id'] = $id;
    foreach (['createdAt','updatedAt'] as $dateKey) {
        if (isset($candidate[$dateKey]) && (!is_int($candidate[$dateKey]) || $candidate[$dateKey] < 0)) unset($candidate[$dateKey]);
    }
    articleValidate($candidate, $categories, false);
    return $next;
}

function m2WorkspaceRevisions(PDO $db, string $id, int $limit = 20): array
{
    m2RequireEnabled();
    m2Prepare($db);
    $limit = max(1, min(M2_THEME_REVISION_LIMIT, $limit));
    $q = $db->prepare("SELECT * FROM m2_workspace_revisions WHERE content_type='article' AND record_id=? ORDER BY revision DESC LIMIT ?");
    $q->execute([$id, $limit]);
    return array_map(static function (array $row): array {
        $body = json_decode((string) $row['body'], true);
        return ['id' => (int) $row['id'], 'revision' => (int) $row['revision'], 'actor' => $row['actor'],
            'at' => (int) $row['at'], 'reason' => $row['reason'], 'body' => is_array($body) ? $body : []];
    }, $q->fetchAll(PDO::FETCH_ASSOC));
}

function m2WorkspaceUndo(PDO $db, array $user, string $id, int $historyId, int $expectedRevision): array
{
    m2AssertAllowed($user, 'm2_workspace_undo', 'workspace');
    m2TypeAuthorized($user, 'article', 'save');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $id, $historyId, $expectedRevision): array {
        $row = library($db);
        if ((int) $row['revision'] !== $expectedRevision) {
            throw new M2ConflictException('تعارض: تغيّرت المسودة قبل التراجع. أعد التحميل ثم حاول.', ['revision' => (int) $row['revision']]);
        }
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        $current = null;
        foreach ($draft['library']['articles'] ?? [] as $article) if (($article['id'] ?? null) === $id) { $current = $article; break; }
        if ($current === null) throw new InvalidArgumentException('المقال غير موجود في المسودة.');
        $q = $db->prepare("SELECT * FROM m2_workspace_revisions WHERE id=? AND content_type='article' AND record_id=?");
        $q->execute([$historyId, $id]);
        $target = $q->fetch(PDO::FETCH_ASSOC);
        if ($target === false) throw new InvalidArgumentException('نسخة المقال غير موجودة.');
        $targetBody = json_decode((string) $target['body'], true);
        if (!is_array($targetBody)) throw new InvalidArgumentException('نسخة المقال تالفة.');
        $next = m2WorkspaceInput($id, array_intersect_key($targetBody, array_flip(['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'])), articleCategories($draft), $current);
        $updated = articleApply($draft, [['kind' => 'article', 'operation' => 'update', 'record' => $next]], time());
        $newRevision = $expectedRevision + 1;
        $db->prepare('UPDATE library SET draft = ?, revision = ? WHERE id = 1')->execute([encode($updated), $newRevision]);
        $saved = null;
        foreach ($updated['library']['articles'] ?? [] as $article) if (($article['id'] ?? null) === $id) { $saved = $article; break; }
        $history = (int) $db->query("SELECT COALESCE(MAX(revision),0) FROM m2_workspace_revisions WHERE content_type='article' AND record_id=" . $db->quote($id))->fetchColumn() + 1;
        $db->prepare('INSERT INTO m2_workspace_revisions(content_type, record_id, revision, body, actor, at, reason) VALUES(?,?,?,?,?,?,?)')
            ->execute(['article', $id, $history, encode($saved), m2Actor($user), time(), 'undo to history #' . (int) $target['revision']]);
        m2Event($db, m2Actor($user), 'm2.workspace.undo', 'article', $id, 'history=' . (int) $target['revision'] . ';revision=' . $newRevision, 'success', $newRevision);
        return ['revision' => $newRevision, 'hash' => m2ArticleHash($saved), 'record' => $saved, 'historyRevision' => $history];
    });
}

function m2FieldDiff(array $before, array $after): array
{
    $out = [];
    foreach (['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'] as $field) {
        $a = $before[$field] ?? null; $b = $after[$field] ?? null;
        if ($a !== $b) $out[$field] = ['before' => $a, 'after' => $b];
    }
    return $out;
}

/* -------------------------------------------------------------------------
 * REQ-203 — Bulk operations, import/export, rights-filtered export
 * ---------------------------------------------------------------------- */

function m2RightsState(PDO $db, string $type, string $id, array $record): array
{
    m2Tables($db);
    $clearance = null;
    $q = $db->prepare('SELECT * FROM m2_rights_clearances WHERE content_type=? AND record_id=?');
    $q->execute([$type, $id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row !== false) $clearance = $row;
    $source = $record['source'] ?? null;
    if (($source === null || $source === '') && ($clearance === null || $clearance['status'] === 'own_editorial')) {
        return ['cleared' => true, 'state' => 'own_editorial', 'reason' => 'محتوى تحريري خاص باللوحة بلا مصدر خارجي', 'expires_at' => null];
    }
    if ($clearance === null) return ['cleared' => false, 'state' => 'unverified_external', 'reason' => 'مصدر خارجي بلا إثبات ترخيص', 'expires_at' => null];
    $expired = $clearance['expires_at'] !== null && (int) $clearance['expires_at'] <= time();
    if ($clearance['status'] !== 'cleared') return ['cleared' => false, 'state' => (string) $clearance['status'], 'reason' => 'الترخيص غير سارٍ', 'expires_at' => $clearance['expires_at'] !== null ? (int) $clearance['expires_at'] : null];
    if ($expired) return ['cleared' => false, 'state' => 'expired', 'reason' => 'انتهى الترخيص', 'expires_at' => (int) $clearance['expires_at']];
    return ['cleared' => true, 'state' => 'cleared', 'reason' => 'ترخيص مسجل ساري', 'expires_at' => isset($clearance['expires_at']) && $clearance['expires_at'] !== null ? (int) $clearance['expires_at'] : null];
}

function m2SetRights(PDO $db, array $user, string $type, string $id, string $status, ?int $expiresAt, string $note = ''): array
{
    m2AssertAllowed($user, 'm2_rights_set', 'bulk_center');
    m2TypeAuthorized($user, $type, 'rights');
    if ($type !== 'article' || !articleId($id)) throw new InvalidArgumentException('نوع أو معرّف غير صالح.');
    if (!in_array($status, ['cleared','own_editorial','pending','revoked','expired'], true)) throw new InvalidArgumentException('حالة ترخيص غير معروفة.');
    if ($expiresAt !== null && $expiresAt <= 0) throw new InvalidArgumentException('تاريخ انتهاء غير صالح.');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $type, $id, $status, $expiresAt, $note): array {
        $db->prepare('INSERT INTO m2_rights_clearances(content_type, record_id, status, expires_at, note, updated_by, updated_at)
            VALUES(?,?,?,?,?,?,?) ON CONFLICT(content_type, record_id) DO UPDATE SET status=excluded.status,
            expires_at=excluded.expires_at, note=excluded.note, updated_by=excluded.updated_by, updated_at=excluded.updated_at')
            ->execute([$type, $id, $status, $expiresAt, mb_substr($note, 0, 300), m2Actor($user), time()]);
        m2Event($db, m2Actor($user), 'm2.rights.set', $type, $id, $status . ($expiresAt ? ';expires=' . $expiresAt : ''), 'success', 0);
        return ['content_type' => $type, 'record_id' => $id, 'status' => $status, 'expires_at' => $expiresAt];
    });
}

function m2ArticleExportRecord(array $article): array
{
    $out = [];
    foreach (['id','categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'] as $field) {
        if (array_key_exists($field, $article)) $out[$field] = $article[$field];
    }
    return $out;
}

function m2ValidBulkAction(string $action): bool
{
    return in_array($action, ['article_archive','article_set_category','article_add_tag','article_update','article_import'], true);
}

function m2BulkActionAuthorized(array $user, string $action): void
{
    m2TypeAuthorized($user, 'article', $action);
    $needed = match ($action) {
        'article_archive' => ['m2_recycle_archive', 'recycle_bin'],
        'article_set_category', 'article_add_tag', 'article_update', 'article_import' => ['m2_workspace_save', 'workspace'],
        default => throw new InvalidArgumentException('عملية دفعات غير معروفة.'),
    };
    if (!m2Can($user, $needed[0], $needed[1])) throw new InvalidArgumentException('صلاحيات حسابك لا تسمح بعملية الدفعة الأصلية.');
    if (in_array($needed[0], $user['denied'] ?? [], true)) throw new InvalidArgumentException('صلاحية العملية الأصلية مسحوبة من الحساب.');
}

function m2BulkPreview(PDO $db, array $user, string $action, array $items, array $options = []): array
{
    m2AssertAllowed($user, 'm2_bulk_preview', 'bulk_center');
    if (!m2ValidBulkAction($action)) throw new InvalidArgumentException('عملية دفعات غير معروفة.');
    m2BulkActionAuthorized($user, $action);
    $isImportAction = $action === 'article_import';
    $maxItems = $isImportAction ? M2_EXCHANGE_MAX_ITEMS : M2_BULK_MAX_ITEMS;
    if ($isImportAction ? count($items) > $maxItems : ($items === [] || count($items) > $maxItems)) {
        throw new InvalidArgumentException($isImportAction
            ? 'حزمة الاستيراد تتجاوز الحد المدعوم (' . M2_EXCHANGE_MAX_ITEMS . ' عنصرًا).'
            : 'حدّد من 1 إلى ' . M2_BULK_MAX_ITEMS . ' عنصرًا.');
    }
    m2Prepare($db);
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $revision = (int) $row['revision'];
    $articles = [];
    foreach ($draft['library']['articles'] ?? [] as $article) if (is_array($article) && is_string($article['id'] ?? null)) $articles[$article['id']] = $article;
    $categories = array_column(articleCategories($draft), null, 'id');
    $jobId = 'b-' . bin2hex(random_bytes(8));
    $token = bin2hex(random_bytes(32));
    $normalizedPayload = [];
    foreach ($items as $index => $item) {
        $key = is_array($item) ? (string) ($item['key'] ?? ('item-' . $index)) : (string) $item;
        if ($key === '' || strlen($key) > 120 || preg_match('/[^A-Za-z0-9_.:-]/', $key) === 1) {
            throw new InvalidArgumentException('مفتاح عنصر غير صالح.');
        }
        $normalizedPayload[] = $item;
    }
    $plannedNew = [];
    $categoryPlan = null;
    $categoryPreview = null;
    $effectiveCategories = articleCategories($draft);
    $categoryIssues = [];
    if ($isImportAction) {
        foreach ($normalizedPayload as $index => $item) {
            $k = is_array($item) ? (string) ($item['key'] ?? ('item-' . $index)) : (string) $item;
            if (!isset($articles[$k])) $plannedNew[$k] = true;
        }
        $options['categories'] = array_key_exists('categories', $options) ? m2ExchangeValidateCategoryList($options['categories']) : [];
        $options['category_policy'] = (string) ($options['category_policy'] ?? 'block');
        if (!in_array($options['category_policy'], ['block','keep','update'], true)) {
            throw new InvalidArgumentException(m2L('سياسة حل تعارض التصنيفات غير معروفة.', 'Unknown category conflict resolution policy.'));
        }
        $categoryPlan = m2ExchangeCategoryPlan($draft, $options['categories'], $options['category_policy'], m2ExchangeReferencedCategoryIds($normalizedPayload));
        $categoryPreview = m2ExchangeCategoryPreview($categoryPlan);
        $options['category_plan'] = $categoryPreview['items'];
        $effectiveCategories = $categoryPlan['effectiveCategories'];
        $categoryIssues = $categoryPlan['issues'];
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('INSERT INTO m2_bulk_jobs(id, kind, action, actor, status, library_revision, preview_revision, payload, token_hash, created_at, updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$jobId, 'article_bulk', $action, m2Actor($user), 'previewed', $revision, $revision,
            encode(['options' => $options, 'items' => $normalizedPayload]), hash('sha256', $token), time(), time()]);
        $preview = [];
        $ins = $db->prepare('INSERT INTO m2_bulk_items(job_id, item_key, status, detail, before_hash, operation_mode, item_revision) VALUES(?,?,?,?,?,?,?)');
        foreach ($normalizedPayload as $index => $item) {
            $key = is_array($item) ? (string) ($item['key'] ?? ('item-' . $index)) : (string) $item;
            $recordInput = is_array($item) ? ($item['record'] ?? null) : null;
            $detail = '';
            $status = 'ready';
            $beforeHash = '';
            $mode = $action;
            $current = $articles[$key] ?? null;
            try {
                if ($action === 'article_update' || $action === 'article_import') {
                    if (!is_array($recordInput)) throw new InvalidArgumentException('سجل العنصر مفقود.');
                    $id = (string) ($recordInput['id'] ?? $key);
                    if ($id !== $key) throw new InvalidArgumentException('لا يمكن تغيير المعرّف.');
                    $extraFields = array_diff(array_keys($recordInput), ['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured','id']);
                    if ($extraFields !== []) throw new InvalidArgumentException(m2L('حقول سجل غير معروفة: ', 'Unknown record fields: ') . implode(', ', array_slice($extraFields, 0, 5)));
                    $nextInput = array_intersect_key($recordInput, array_flip(['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured','id']));
                    unset($nextInput['id']);
                    $itemCategoryId = $nextInput['categoryId'] ?? null;
                    if (is_string($itemCategoryId) && $itemCategoryId !== '' && isset($categoryIssues[$itemCategoryId])) {
                        throw new InvalidArgumentException($categoryIssues[$itemCategoryId]);
                    }
                    if ($action === 'article_update') {
                        if ($current === null) throw new InvalidArgumentException(m2L('المقال غير موجود.', 'Article not found.'));
                        m2WorkspaceInput($key, $nextInput, $effectiveCategories, $current);
                        $beforeHash = m2ArticleHash($current);
                        $mode = 'update';
                    } elseif ($current !== null) {
                        m2WorkspaceInput($key, $nextInput, $effectiveCategories, $current);
                        $beforeHash = m2ArticleHash($current);
                        $mode = 'update';
                    } else {
                        // Create path: validate against effective server categories while preserving id/languages/relations.
                        $base = m2ArticleBaseRecord(['id' => $key]);
                        m2WorkspaceInput($key, $nextInput, $effectiveCategories, $base);
                        $beforeHash = '';
                        $mode = 'create';
                    }
                    if ($isImportAction) {
                        $relatedInput = $nextInput['relatedIds'] ?? [];
                        if (is_array($relatedInput)) {
                            foreach ($relatedInput as $relatedId) {
                                if (is_string($relatedId) && !isset($articles[$relatedId]) && !isset($plannedNew[$relatedId])) {
                                    throw new InvalidArgumentException('مرجع مقال غير موجود: ' . $relatedId);
                                }
                            }
                        }
                    }
                } elseif ($current === null) {
                    throw new InvalidArgumentException('المقال غير موجود.');
                } elseif ($action === 'article_set_category') {
                    $cat = (string) ($options['categoryId'] ?? '');
                    if ($cat === '' || !isset($categories[$cat])) throw new InvalidArgumentException('التصنيف غير موجود.');
                    $beforeHash = m2ArticleHash($current);
                    if (($current['categoryId'] ?? null) === $cat) { $status = 'unchanged'; $detail = 'التصنيف مطبق بالفعل.'; }
                } elseif ($action === 'article_add_tag') {
                    $tag = trim((string) ($options['tag'] ?? ''));
                    if ($tag === '' || strlen($tag) > 200) throw new InvalidArgumentException('الوسم غير صالح.');
                    $beforeHash = m2ArticleHash($current);
                    if (in_array($tag, $current['tags']['ar'] ?? [], true) && in_array($tag, $current['tags']['en'] ?? [], true)) { $status = 'unchanged'; $detail = 'الوسم موجود بالفعل.'; }
                } elseif ($action === 'article_archive') {
                    $beforeHash = m2ArticleHash($current);
                }
            } catch (InvalidArgumentException $failure) {
                $status = 'invalid'; $detail = $failure->getMessage();
            }
            $ins->execute([$jobId, $key, $status, $detail, $beforeHash, $mode, $revision]);
            $preview[] = ['key' => $key, 'status' => $status, 'detail' => $detail, 'mode' => $mode,
                'beforeHash' => $beforeHash, 'revision' => $revision];
        }
        $statusByKeyPreview = [];
        foreach ($preview as $previewRow) $statusByKeyPreview[$previewRow['key']] = $previewRow['status'];
        $previewBatches = m2ExchangeBatchSummary(is_array($options['chunks'] ?? null) ? $options['chunks'] : [], $statusByKeyPreview);
        m2Event($db, m2Actor($user), 'm2.bulk.preview', 'bulk_job', $jobId,
            'action=' . $action . ';items=' . count($preview) . ';revision=' . $revision, 'success', $revision);
        $db->exec('COMMIT');
    } catch (Throwable $failure) {
        try { $db->exec('ROLLBACK'); } catch (Throwable) {}
        throw $failure;
    }
    $counts = array_count_values(array_column($preview, 'status'));
    return ['jobId' => $jobId, 'token' => $token, 'action' => $action, 'items' => $preview,
        'counts' => ['total' => count($preview), 'ready' => $counts['ready'] ?? 0, 'invalid' => $counts['invalid'] ?? 0, 'unchanged' => $counts['unchanged'] ?? 0],
        'categories' => $categoryPreview,
        'totalRecords' => count($preview), 'batches' => $previewBatches ?? [], 'format' => $options['format'] ?? null,
        'expiresIn' => 1800, 'libraryRevision' => $revision];
}

function m2BulkJob(PDO $db, string $jobId): ?array
{
    m2Tables($db);
    $q = $db->prepare('SELECT * FROM m2_bulk_jobs WHERE id=?');
    $q->execute([$jobId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $q2 = $db->prepare('SELECT * FROM m2_bulk_items WHERE job_id=? ORDER BY item_key');
    $q2->execute([$jobId]);
    $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
    $row['items'] = $q2->fetchAll(PDO::FETCH_ASSOC);
    return $row;
}

function m2BulkCommit(PDO $db, array $user, string $jobId, string $token): array
{
    m2AssertAllowed($user, 'm2_bulk_commit', 'bulk_center');
    m2Prepare($db);
    if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) throw new InvalidArgumentException('رمز تأكيد الدفعة غير صالح.');
    return m2BulkExecute($db, $user, $jobId, $token);
}

function m2BulkRetry(PDO $db, array $user, string $jobId): array
{
    m2AssertAllowed($user, 'm2_bulk_retry', 'bulk_center');
    m2Prepare($db);
    return m2BulkExecute($db, $user, $jobId, null);
}

function m2BulkExecute(PDO $db, array $user, string $jobId, ?string $token): array
{
    return locked($db, function () use ($db, $user, $jobId, $token): array {
        // Recheck actor permissions and original-type policy inside the transaction.
        m2AssertAllowed($user, $token !== null ? 'm2_bulk_commit' : 'm2_bulk_retry', 'bulk_center');
        $job = m2BulkJob($db, $jobId);
        if ($job === null) throw new InvalidArgumentException('دفعة غير موجودة.');
        if (!hash_equals((string) $job['actor'], m2Actor($user))) {
            throw new InvalidArgumentException('الدفعة مرتبطة بحساب آخر؛ لا يمكن تنفيذها من هذا الحساب.');
        }
        $action = (string) $job['action'];
        if (!m2ValidBulkAction($action)) throw new InvalidArgumentException('عملية دفعات غير معروفة.');
        m2BulkActionAuthorized($user, $action);
        if ($token !== null) {
            if ($job['status'] !== 'previewed' || time() - (int) $job['created_at'] > 1800) throw new InvalidArgumentException('انتهت صلاحية المعاينة أو تم تأكيدها مسبقًا.');
            if (!hash_equals((string) $job['token_hash'], hash('sha256', $token))) throw new InvalidArgumentException('رمز تأكيد الدفعة لا يطابق المعاينة.');
        } else {
            if (!in_array($job['status'], ['partial','failed'], true)) throw new InvalidArgumentException('إعادة المحاولة متاحة للدفعات الجزئية أو الفاشلة فقط.');
        }
        $payload = $job['payload'];
        $items = $payload['items'] ?? [];
        $options = $payload['options'] ?? [];
        $row = library($db);
        $currentLibraryRevision = (int) $row['revision'];
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        $articles = [];
        foreach ($draft['library']['articles'] ?? [] as $article) if (is_array($article) && is_string($article['id'] ?? null)) $articles[$article['id']] = $article;
        $categories = array_column(articleCategories($draft), null, 'id');
        $changed = false;
        $now = time();
        $itemRows = [];
        $importCategoryResults = [];
        foreach ($job['items'] as $itemRow) $itemRows[$itemRow['item_key']] = $itemRow;
        if ($action === 'article_import') {
            $batchResult = m2ExchangeApplyImportBatch($db, $user, $job, $items, $itemRows, $draft, $currentLibraryRevision);
            $changed = $batchResult['changed'];
            $importCategoryResults = $batchResult['categories'] ?? [];
            foreach ($batchResult['updates'] as $updKey => $upd) {
                $db->prepare('UPDATE m2_bulk_items SET status=?, detail=?, after_hash=?, result_json=? WHERE job_id=? AND item_key=?')
                    ->execute([$upd['status'], mb_substr((string) $upd['detail'], 0, 300), (string) $upd['afterHash'],
                        encode(['revision' => $currentLibraryRevision]), $jobId, $updKey]);
            }
        } else {
        foreach ($items as $index => $item) {
            $key = is_array($item) ? (string) ($item['key'] ?? ('item-' . $index)) : (string) $item;
            $existing = $itemRows[$key] ?? null;
            if ($existing === null) continue;
            if (in_array($existing['status'], ['applied','invalid','unchanged','skipped'], true)) continue;
            $status = 'failed';
            $detail = '';
            $afterHash = '';
            $draftBefore = $draft;
            $articlesBefore = $articles;
            $changedBefore = $changed;
            $savepoint = false;
            try {
                $previewRevision = (int) ($job['preview_revision'] ?? 0) ?: (int) $job['library_revision'];
                if ((int) $existing['item_revision'] !== $previewRevision) {
                    throw new InvalidArgumentException('تعارض: ربط العنصر بمراجعة معاينة غير متطابق.');
                }
                $db->exec('SAVEPOINT m2_bulk_item');
                $savepoint = true;
                $current = $articles[$key] ?? null;
                $expectedHash = (string) $existing['before_hash'];
                $mode = (string) ($existing['operation_mode'] ?? '');
                if ($mode === '') $mode = $action;
                if ($action === 'article_import') {
                    $recordInput = is_array($item) ? ($item['record'] ?? null) : null;
                    if (!is_array($recordInput)) throw new InvalidArgumentException('سجل العنصر مفقود.');
                    $nextInput = array_intersect_key($recordInput, array_flip(['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured']));
                    if ($mode === 'create') {
                        if ($current !== null || $expectedHash !== '') throw new InvalidArgumentException('تعارض: أُنشئ مقال بالمعرّف نفسه بعد المعاينة؛ لم يُستبدل.');
                        $base = m2ArticleBaseRecord(['id' => $key]);
                        $next = m2WorkspaceInput($key, $nextInput, articleCategories($draft), $base);
                        $updated = articleApply($draft, [['kind' => 'article', 'operation' => 'create', 'record' => $next]], $now);
                    } else {
                        if ($current === null) throw new InvalidArgumentException('تعارض: لم يعد المقال موجودًا بعد المعاينة.');
                        if (preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1 || !hash_equals($expectedHash, m2ArticleHash($current))) {
                            throw new InvalidArgumentException('تعارض: عُدّل المقال منذ معاينة الاستيراد؛ لم تُكتب النسخة القديمة.');
                        }
                        $next = m2WorkspaceInput($key, $nextInput, articleCategories($draft), $current);
                        $updated = articleApply($draft, [['kind' => 'article', 'operation' => 'update', 'record' => $next]], $now);
                    }
                    $draft = $updated;
                    $articles = [];
                    foreach ($draft['library']['articles'] ?? [] as $article) if (is_array($article) && is_string($article['id'] ?? null)) $articles[$article['id']] = $article;
                    $current = $articles[$key] ?? null;
                    if ($current === null) throw new RuntimeException('تعذر قراءة المقال بعد الاستيراد.');
                    $changed = true; $status = 'applied';
                    $detail = $mode === 'create' ? 'أُنشئت مسودة مقال جديدة.' : 'حُدّثت مسودة المقال.';
                } else {
                    if ($current === null) throw new InvalidArgumentException($action === 'article_archive' ? 'المقال غير موجود.' : 'المقال غير موجود.');
                    if (preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1 || !hash_equals($expectedHash, m2ArticleHash($current))) {
                        throw new InvalidArgumentException('تعارض: عُدّل المقال منذ المعاينة؛ لم تُكتب العملية القديمة.');
                    }
                    if ($action === 'article_archive') {
                        $snap = $current;
                        $existingBin = $db->prepare("SELECT id FROM m2_recycle_bin WHERE content_type='article' AND record_id=? AND status='archived'");
                        $existingBin->execute([$key]);
                        if ($existingBin->fetchColumn() !== false) throw new InvalidArgumentException('العنصر مؤرشف بالفعل.');
                        $foundIndex = null;
                        foreach ($draft['library']['articles'] ?? [] as $ai => $article) if (($article['id'] ?? null) === $key) { $foundIndex = $ai; break; }
                        if ($foundIndex === null) throw new InvalidArgumentException('المقال غير موجود.');
                        unset($draft['library']['articles'][$foundIndex]);
                        $draft['library']['articles'] = array_values($draft['library']['articles']);
                        $db->prepare("INSERT INTO m2_recycle_bin(content_type, record_id, snapshot, position, status, archived_at, archived_by) VALUES('article',?,?,?,?,?,?)")
                            ->execute([$key, encode($snap), (int) ($snap['order'] ?? 0), 'archived', $now, m2Actor($user)]);
                        unset($articles[$key]);
                        $changed = true;
                        $status = 'applied'; $detail = 'أُرشف إلى سلة المحذوفات.';
                    } elseif ($action === 'article_set_category') {
                        $cat = (string) ($options['categoryId'] ?? '');
                        if (!isset($categories[$cat])) throw new InvalidArgumentException('التصنيف غير موجود.');
                        if (($current['categoryId'] ?? null) === $cat) { $status = 'unchanged'; $detail = 'التصنيف مطبق بالفعل.'; }
                        else {
                            $draft = articleApply($draft, [['kind' => 'article', 'operation' => 'update', 'record' => ['id' => $key, 'categoryId' => $cat]]], $now);
                            $articles = [];
                            foreach ($draft['library']['articles'] ?? [] as $article) if (is_array($article) && is_string($article['id'] ?? null)) $articles[$article['id']] = $article;
                            $current = $articles[$key];
                            $changed = true; $status = 'applied'; $detail = 'تم تحديث التصنيف في المسودة.';
                        }
                    } elseif ($action === 'article_add_tag') {
                        $tag = trim((string) ($options['tag'] ?? ''));
                        if ($tag === '' || strlen($tag) > 200) throw new InvalidArgumentException('الوسم غير صالح.');
                        $tags = $current['tags'] ?? ['ar' => [], 'en' => []];
                        foreach (['ar','en'] as $lang) if (!in_array($tag, $tags[$lang] ?? [], true)) $tags[$lang][] = $tag;
                        if ($tags === ($current['tags'] ?? ['ar' => [], 'en' => []])) { $status = 'unchanged'; $detail = 'الوسم موجود بالفعل.'; }
                        else {
                            $draft = articleApply($draft, [['kind' => 'article', 'operation' => 'update', 'record' => ['id' => $key, 'tags' => $tags]]], $now);
                            $articles = [];
                            foreach ($draft['library']['articles'] ?? [] as $article) if (is_array($article) && is_string($article['id'] ?? null)) $articles[$article['id']] = $article;
                            $current = $articles[$key];
                            $changed = true; $status = 'applied'; $detail = 'أُضيف الوسم إلى المسودة.';
                        }
                    } elseif ($action === 'article_update') {
                        $recordInput = is_array($item) ? ($item['record'] ?? null) : null;
                        if (!is_array($recordInput)) throw new InvalidArgumentException('سجل العنصر مفقود.');
                        $nextInput = array_intersect_key($recordInput, array_flip(['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured','id']));
                        unset($nextInput['id']);
                        $next = m2WorkspaceInput($key, $nextInput, articleCategories($draft), $current);
                        $draft = articleApply($draft, [['kind' => 'article', 'operation' => 'update', 'record' => $next]], $now);
                        $articles = [];
                        foreach ($draft['library']['articles'] ?? [] as $article) if (is_array($article) && is_string($article['id'] ?? null)) $articles[$article['id']] = $article;
                        $current = $articles[$key];
                        $changed = true; $status = 'applied'; $detail = 'حُدّثت المسودة.';
                    }
                    $afterHash = $action === 'article_archive' ? '' : m2ArticleHash($current);
                }
                if ($savepoint) { $db->exec('RELEASE SAVEPOINT m2_bulk_item'); $savepoint = false; }
            } catch (Throwable $failure) {
                if ($savepoint) { try { $db->exec('ROLLBACK TO SAVEPOINT m2_bulk_item'); $db->exec('RELEASE SAVEPOINT m2_bulk_item'); } catch (Throwable) {} }
                $draft = $draftBefore; $articles = $articlesBefore; $changed = $changedBefore;
                $detail = $failure instanceof InvalidArgumentException ? $failure->getMessage() : ('فشل: ' . get_class($failure));
                $status = 'failed';
            }
            $db->prepare('UPDATE m2_bulk_items SET status=?, detail=?, after_hash=?, result_json=? WHERE job_id=? AND item_key=?')
                ->execute([$status, mb_substr($detail, 0, 300), $afterHash, encode(['revision' => $currentLibraryRevision]), $jobId, $key]);
        }
        }
        $newRevision = $currentLibraryRevision;
        if ($changed) {
            $body = encode($draft);
            if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException('تجاوزت المكتبة حد الحجم؛ أُلغيت الدفعة.');
            $newRevision++;
            $db->prepare('UPDATE library SET draft=?, revision=? WHERE id=1')->execute([$body, $newRevision]);
        }
        $db->prepare('UPDATE m2_bulk_items SET status="skipped" WHERE job_id=? AND status="ready"')->execute([$jobId]);
        $freshRows = $db->prepare('SELECT item_key, status, detail FROM m2_bulk_items WHERE job_id=? ORDER BY item_key');
        $freshRows->execute([$jobId]);
        $fresh = $freshRows->fetchAll(PDO::FETCH_ASSOC);
        $applied = count(array_filter($fresh, static fn ($r) => $r['status'] === 'applied'));
        $failed = count(array_filter($fresh, static fn ($r) => $r['status'] === 'failed'));
        $final = $failed > 0 ? ($applied > 0 ? 'partial' : 'failed') : 'committed';
        $jobPayload = $job['payload'];
        if ($importCategoryResults !== []) $jobPayload['options']['category_results'] = $importCategoryResults;
        $db->prepare('UPDATE m2_bulk_jobs SET status=?, library_revision=?, token_hash="", updated_at=?, payload=? WHERE id=?')
            ->execute([$final, $newRevision, $now, encode($jobPayload), $jobId]);
        $statusByKeyFinal = [];
        foreach ($fresh as $freshRow) $statusByKeyFinal[$freshRow['item_key']] = $freshRow['status'];
        $finalBatches = m2ExchangeBatchSummary(is_array($options['chunks'] ?? null) ? $options['chunks'] : [], $statusByKeyFinal);
        m2Event($db, m2Actor($user), $token === null ? 'm2.bulk.retry' : 'm2.bulk.commit', 'bulk_job', $jobId,
            'status=' . $final . ';applied=' . $applied . ';failed=' . $failed, $final, $newRevision);
        return ['jobId' => $jobId, 'status' => $final, 'revision' => $newRevision,
            'counts' => ['applied' => $applied, 'failed' => $failed, 'total' => count($fresh)],
            'categories' => $importCategoryResults,
            'batches' => $finalBatches,
            'items' => array_map(static fn (array $row): array => ['key' => $row['item_key'], 'status' => $row['status'], 'detail' => $row['detail']], $fresh)];
    });
}

/* -------------------------------------------------------------------------
 * REQ-206 — Archive and recycle bin
 * ---------------------------------------------------------------------- */

/** Collect media files referenced by library sections (draft or published). */
function m2SectionMediaFiles(array $sections): array
{
    $files = [];
    foreach ($sections as $section) {
        if (!is_array($section)) continue;
        foreach ($section['seasons'] ?? [] as $season) {
            foreach ($season['episodes'] ?? [] as $episode) {
                foreach (['audio','video'] as $format) {
                    $file = $episode['media'][$format]['file'] ?? null;
                    if (is_string($file) && $file !== '') $files[$file][] = (string) ($section['id'] ?? '');
                }
            }
        }
    }
    return $files;
}

function m2RecycleDependencies(PDO $db, string $type, string $id, ?array $snapshot = null): array
{
    $out = [];
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $published = json_decode((string) ($row['published'] ?? 'null'), true, 64, JSON_THROW_ON_ERROR);
    $tableExists = static function (string $name) use ($db): bool {
        try {
            $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $q->execute([$name]);
            return $q->fetchColumn() !== false;
        } catch (Throwable $failure) {
            throw new RuntimeException('تعذر التحقق من توفر جدول التبعيات: ' . $name);
        }
    };
    $count = static function (string $sql, array $args, string $label) use ($db, &$out): void {
        try {
            $q = $db->prepare($sql);
            $q->execute($args);
            $n = (int) $q->fetchColumn();
            if ($n > 0) $out[] = $label . ' (' . $n . ')';
        } catch (Throwable $failure) {
            // Fail closed: an unavailable dependency check must never look like "no references".
            throw new RuntimeException('تعذر التحقق من التبعيات (' . $label . ')؛ رُفض الحذف النهائي.');
        }
    };
    if ($type === 'article') {
        foreach ($draft['library']['articles'] ?? [] as $article) {
            if (($article['id'] ?? null) !== $id && in_array($id, $article['relatedIds'] ?? [], true)) {
                $out[] = 'مرتبط بمقال آخر في المسودة: ' . $article['id'];
            }
        }
        foreach ($published['library']['articles'] ?? [] as $article) {
            if (($article['id'] ?? null) === $id) { $out[] = 'المقال منشور حاليًا في المكتبة'; }
            if (($article['id'] ?? null) !== $id && in_array($id, $article['relatedIds'] ?? [], true)) {
                $out[] = 'مرتبط بمقال منشور آخر: ' . $article['id'];
            }
        }
        if ($tableExists('content_topic_map')) {
            $count('SELECT COUNT(*) FROM content_topic_map WHERE content_type=? AND original_id=?', ['article', $id], 'مرتبط بتصنيف موضوعي');
        }
        if ($tableExists('relationship_records')) {
            $count("SELECT COUNT(*) FROM relationship_records WHERE publication_status<>'superseded' AND ((source_type=? AND source_id=?) OR (target_type=? AND target_id=?))", ['article', $id, 'article', $id], 'مرتبط بعلاقات معرفية');
        }
        if ($tableExists('catalog_aliases')) {
            $count('SELECT COUNT(*) FROM catalog_aliases WHERE content_type=? AND original_id=?', ['article', $id], 'مرتبط بأسماء بديلة');
        }
        if ($tableExists('academy_relationships')) {
            $cols = array_column($db->query('PRAGMA table_info(academy_relationships)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            if (in_array('target_type', $cols, true) && in_array('target_id', $cols, true)) {
                $count('SELECT COUNT(*) FROM academy_relationships WHERE target_type=? AND target_id=?', ['article', $id], 'مرتبط بمرجع أكاديمي');
            }
            if (in_array('source_type', $cols, true) && in_array('source_id', $cols, true)) {
                $count('SELECT COUNT(*) FROM academy_relationships WHERE source_type=? AND source_id=?', ['article', $id], 'مرتبط بمرجع أكاديمي');
            }
        }
        // Any other registered content/media reference table keyed by content_type + id column is checked too.
        $known = ['content_topic_map','relationship_records','catalog_aliases','academy_relationships','m2_events','m2_rights_clearances',
            'm2_workspace_autosaves','m2_workspace_revisions','m2_bulk_items','m2_bulk_jobs','m2_recycle_bin','m2_theme_documents','m2_theme_revisions','m2_theme_imports'];
        try {
            $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                if (in_array($table, $known, true)) continue;
                $cols = array_column($db->query('PRAGMA table_info("' . str_replace('"', '', $table) . '")')->fetchAll(PDO::FETCH_ASSOC), 'name');
                if (!in_array('content_type', $cols, true)) continue;
                $idColumn = in_array('record_id', $cols, true) ? 'record_id' : (in_array('content_id', $cols, true) ? 'content_id' : (in_array('original_id', $cols, true) ? 'original_id' : null));
                if ($idColumn === null) continue;
                if (in_array($table, ['catalog_import_items'], true)) continue;
                $count('SELECT COUNT(*) FROM "' . str_replace('"', '', $table) . '" WHERE content_type=? AND ' . $idColumn . '=?', ['article', $id], 'مرتبط بمرجع وسائط/محتوى: ' . $table);
            }
        } catch (RuntimeException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new RuntimeException('تعذر التحقق من مراجع الوسائط/المحتوى؛ رُفض الحذف النهائي.');
        }
        if ($snapshot !== null) {
            $snapMedia = [];
            if (is_string($snapshot['coverImage'] ?? null) && $snapshot['coverImage'] !== '') $snapMedia[] = $snapshot['coverImage'];
            foreach ($draft['library']['articles'] ?? [] as $article) {
                if (($article['id'] ?? null) === $id) continue;
                if (is_string($article['coverImage'] ?? null) && in_array($article['coverImage'], $snapMedia, true)) $out[] = 'مرجع وسائط مشترك: ' . $article['id'];
            }
            foreach ($published['library']['articles'] ?? [] as $article) {
                if (($article['id'] ?? null) === $id) continue;
                if (is_string($article['coverImage'] ?? null) && in_array($article['coverImage'], $snapMedia, true)) $out[] = 'مرجع وسائط منشور مشترك: ' . $article['id'];
            }
        }
        return array_values(array_unique($out));
    }
    if ($type === 'library_section') {
        $draftSections = currentSections($draft);
        foreach ($draftSections as $section) if (($section['id'] ?? null) === $id) $out[] = 'القسم موجود في المسودة الحالية';
        $pubSections = $published['appearance']['sections'] ?? (is_array($published) ? currentSections($published) : []);
        foreach ($pubSections as $section) if (($section['id'] ?? null) === $id) $out[] = 'القسم موجود في النسخة المنشورة';
        $snapshotFiles = [];
        if (is_array($snapshot)) {
            foreach (m2SectionMediaFiles([$snapshot]) as $file => $owners) $snapshotFiles[$file] = true;
        }
        if ($snapshotFiles !== []) {
            foreach (['المسودة' => $draftSections, 'المنشورة' => $pubSections] as $side => $sections) {
                foreach (m2SectionMediaFiles(is_array($sections) ? $sections : []) as $file => $owners) {
                    if (!isset($snapshotFiles[$file])) continue;
                    foreach ($owners as $owner) {
                        if ($owner !== $id) $out[] = 'ملف وسائط مشترك في ' . $side . ': ' . $file . ' (' . $owner . ')';
                    }
                }
            }
        }
        return array_values(array_unique($out));
    }
    throw new InvalidArgumentException('نوع غير مدعوم في سلة المحذوفات.');
}

function m2RecycleArchive(PDO $db, array $user, string $type, string $id, string $reason = ''): array
{
    if (!in_array($type, ['article','library_section'], true)) throw new InvalidArgumentException('نوع غير مدعوم للأرشفة.');
    m2AssertAllowed($user, 'm2_recycle_archive', 'recycle_bin');
    m2TypeAuthorized($user, $type, 'archive');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $type, $id, $reason): array {
        m2AssertAllowed($user, 'm2_recycle_archive', 'recycle_bin');
        m2TypeAuthorized($user, $type, 'archive');
        $row = library($db);
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        $now = time();
        $snapshot = null; $position = 0;
        if ($type === 'article') {
            if (!articleId($id)) throw new InvalidArgumentException('معرّف مقال غير صالح.');
            $found = null;
            foreach ($draft['library']['articles'] ?? [] as $index => $article) if (($article['id'] ?? null) === $id) { $found = $index; $snapshot = $article; break; }
            if ($found === null) throw new InvalidArgumentException('المقال غير موجود في المسودة.');
            $position = (int) ($snapshot['order'] ?? $found);
            unset($draft['library']['articles'][$found]);
            $draft['library']['articles'] = array_values($draft['library']['articles']);
        } else {
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) || isset(BUILTIN_SECTIONS[$id])) throw new InvalidArgumentException('قسم أساسي أو معرّف غير صالح.');
            $sections = currentSections($draft);
            $found = null;
            foreach ($sections as $index => $section) if (($section['id'] ?? null) === $id) { $found = $index; $snapshot = $section; break; }
            if ($found === null || ($snapshot['kind'] ?? '') !== 'links') throw new InvalidArgumentException('القسم الإضافي غير موجود.');
            $position = $found;
            array_splice($sections, $found, 1);
            $draft['appearance']['sections'] = array_values($sections);
        }
        $dup = $db->prepare("SELECT id FROM m2_recycle_bin WHERE content_type=? AND record_id=? AND status='archived'");
        $dup->execute([$type, $id]);
        if ($dup->fetchColumn() !== false) throw new InvalidArgumentException('العنصر مؤرشف بالفعل.');
        $newRevision = (int) $row['revision'] + 1;
        $body = encode($draft);
        if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException('تجاوزت مسودة المكتبة حد الحجم.');
        $db->prepare('UPDATE library SET draft=?, revision=? WHERE id=1')->execute([$body, $newRevision]);
        $db->prepare("INSERT INTO m2_recycle_bin(content_type, record_id, snapshot, position, status, archived_at, archived_by) VALUES(?,?,?,?, 'archived', ?, ?)")
            ->execute([$type, $id, encode($snapshot), $position, $now, m2Actor($user)]);
        $binId = (int) $db->lastInsertId();
        m2Event($db, m2Actor($user), 'm2.recycle.archive', $type, $id, 'bin=' . $binId . ';revision=' . $newRevision . ';' . $reason, 'success', $newRevision);
        return ['binId' => $binId, 'revision' => $newRevision, 'content_type' => $type, 'record_id' => $id];
    });
}

function m2RecycleRestore(PDO $db, array $user, int $binId, int $expectedRevision): array
{
    m2AssertAllowed($user, 'm2_recycle_restore', 'recycle_bin');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $binId, $expectedRevision): array {
        m2AssertAllowed($user, 'm2_recycle_restore', 'recycle_bin');
        $row = library($db);
        if ((int) $row['revision'] !== $expectedRevision) throw new M2ConflictException('تعارض: تغيّرت المسودة قبل الاستعادة.');
        $q = $db->prepare('SELECT * FROM m2_recycle_bin WHERE id=?');
        $q->execute([$binId]);
        $bin = $q->fetch(PDO::FETCH_ASSOC);
        if ($bin === false || $bin['status'] !== 'archived') throw new InvalidArgumentException('العنصر غير متاح في سلة المحذوفات.');
        $type = (string) $bin['content_type']; $id = (string) $bin['record_id'];
        m2TypeAuthorized($user, $type, 'restore');
        $snapshot = json_decode((string) $bin['snapshot'], true);
        if (!is_array($snapshot)) throw new InvalidArgumentException('لقطة العنصر تالفة.');
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        if ($type === 'article') {
            foreach ($draft['library']['articles'] ?? [] as $article) if (($article['id'] ?? null) === $id) throw new InvalidArgumentException('تعارض: يوجد مقال حالي بالمعرّف نفسه؛ لم يُستبدل.');
            $record = array_intersect_key($snapshot, array_flip(['id','categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured']));
            $record['id'] = $id;
            $draft = articleApply($draft, [['kind' => 'article', 'operation' => 'create', 'record' => $record]], time());
        } elseif ($type === 'library_section') {
            if (isset(BUILTIN_SECTIONS[$id]) || ($snapshot['kind'] ?? '') !== 'links') throw new InvalidArgumentException('لا يمكن استعادة قسم أساسي هنا.');
            $sections = currentSections($draft);
            foreach ($sections as $section) if (($section['id'] ?? null) === $id) throw new InvalidArgumentException('تعارض: يوجد قسم حالي بالمعرّف نفسه؛ لم يُستبدل.');
            $tempCurrent = [...$sections, $snapshot];
            $validated = m2SectionsValidate([...$sections, $snapshot], $tempCurrent);
            $restored = array_pop($validated);
            $pos = max(0, min(count($sections), (int) $bin['position']));
            array_splice($sections, $pos, 0, [$restored]);
            $draft['appearance']['sections'] = array_values($sections);
        } else {
            throw new InvalidArgumentException('نوع غير مدعوم للاستعادة.');
        }
        $newRevision = $expectedRevision + 1;
        $body = encode($draft);
        if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException('تجاوزت مسودة المكتبة حد الحجم.');
        $db->prepare('UPDATE library SET draft=?, revision=? WHERE id=1')->execute([$body, $newRevision]);
        $db->prepare("UPDATE m2_recycle_bin SET status='restored', restored_at=?, restored_by=? WHERE id=?")
            ->execute([time(), m2Actor($user), $binId]);
        m2Event($db, m2Actor($user), 'm2.recycle.restore', $type, $id, 'bin=' . $binId . ';revision=' . $newRevision, 'success', $newRevision);
        return ['revision' => $newRevision, 'content_type' => $type, 'record_id' => $id, 'draftOnly' => true];
    });
}

function m2RecyclePurge(PDO $db, array $user, int $binId, bool $confirmed = false): array
{
    m2AssertAllowed($user, 'm2_recycle_purge', 'recycle_bin');
    if (!$confirmed) throw new InvalidArgumentException('تأكيد الحذف النهائي الواضح مطلوب قبل الإتلاف.');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $binId, $confirmed): array {
        m2AssertAllowed($user, 'm2_recycle_purge', 'recycle_bin');
        if (!$confirmed) throw new InvalidArgumentException('تأكيد الحذف النهائي الواضح مطلوب قبل الإتلاف.');
        $q = $db->prepare('SELECT * FROM m2_recycle_bin WHERE id=?');
        $q->execute([$binId]);
        $bin = $q->fetch(PDO::FETCH_ASSOC);
        if ($bin === false || $bin['status'] !== 'archived') throw new InvalidArgumentException('لا يمكن حذف عنصر غير مؤرشف.');
        $type = (string) $bin['content_type']; $id = (string) $bin['record_id'];
        m2TypeAuthorized($user, $type, 'purge');
        $snapshot = json_decode((string) $bin['snapshot'], true);
        if (!is_array($snapshot)) throw new InvalidArgumentException('لقطة العنصر تالفة؛ لا يمكن التحقق من المراجع.');
        try { $deps = m2RecycleDependencies($db, $type, $id, $snapshot); }
        catch (RuntimeException $failure) { throw new InvalidArgumentException($failure->getMessage()); }
        if ($deps !== []) throw new InvalidArgumentException('لا يمكن الحذف النهائي: العنصر ما زال مرتبطًا — ' . implode('، ', $deps));
        $db->prepare("UPDATE m2_recycle_bin SET status='purged', purged_at=?, purged_by=?, snapshot='{}' WHERE id=?")
            ->execute([time(), m2Actor($user), $binId]);
        $rev = (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn();
        m2Event($db, m2Actor($user), 'm2.recycle.purge', $type, $id, 'bin=' . $binId, 'success', $rev);
        return ['binId' => $binId, 'purged' => true];
    });
}

function m2RecycleList(PDO $db, bool $includeClosed = false): array
{
    m2RequireEnabled();
    m2Prepare($db);
    $sql = 'SELECT * FROM m2_recycle_bin' . ($includeClosed ? '' : " WHERE status='archived'") . ' ORDER BY id DESC LIMIT 100';
    $rows = [];
    foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $snapshot = json_decode((string) $row['snapshot'], true);
        $row['snapshotData'] = is_array($snapshot) ? $snapshot : [];
        $row['dependenciesError'] = null;
        if ($row['status'] === 'archived') {
            try {
                $row['dependencies'] = m2RecycleDependencies($db, (string) $row['content_type'], (string) $row['record_id'], $row['snapshotData']);
            } catch (Throwable $failure) {
                // Surfaced as unavailable; purge stays disabled rather than assuming no references.
                $row['dependencies'] = [];
                $row['dependenciesError'] = 'تعذر التحقق من المراجع؛ الحذف النهائي معطّل.';
            }
        } else {
            $row['dependencies'] = [];
        }
        $rows[] = $row;
    }
    return $rows;
}

/* -------------------------------------------------------------------------
 * REQ-132 / REQ-135 — Design Studio theme lifecycle and import/export
 * ---------------------------------------------------------------------- */

function m2DesignDefaults(): array
{
    $t = m2DesignTokens();
    return [
        'schemaVersion' => 1,
        'name' => ['ar' => (string) ($t['name_ar'] ?? 'مدار الهدى'), 'en' => (string) ($t['name_en'] ?? 'Madar Al-Huda')],
        'tagline' => ['ar' => (string) ($t['tagline_ar'] ?? ''), 'en' => (string) ($t['tagline_en'] ?? '')],
        'baseProfile' => 'regular-light',
        'radius' => 16,
        'textScale' => 100,
        'colors' => $t['colors'] ?? [],
        'typography' => $t['typography'] ?? [],
        'icon' => $t['icon'] ?? [],
        'approvals' => $t['approvals'] ?? [],
        'palettes' => $t['palettes'] ?? [],
        'paletteContrastPairs' => $t['paletteContrastPairs'] ?? [],
        'readingPapers' => $t['readingPapers'] ?? [],
        'assets' => [
            'icon-master.svg' => ['role' => 'primary-mark', 'mode' => 'light'],
            'icon-monochrome.svg' => ['role' => 'themed-mark', 'mode' => 'monochrome'],
            'wordmark-ar.svg' => ['role' => 'wordmark', 'locale' => 'ar'],
            'wordmark-en.svg' => ['role' => 'wordmark', 'locale' => 'en'],
        ],
        'provenance' => ['tokensSha256' => M2_DESIGN_TOKENS_SHA256, 'immutableLegacyImport' => true],
        'rights' => ['status' => 'internal_draft', 'expiresAt' => null, 'note' => 'Repository brand assets; no new redistribution right is granted.'],
    ];
}

function m2LegacyProjectionFromAppearance(array $theme, array $palettes): array
{
    return [
        'primary' => (string) ($theme['primary'] ?? ''),
        'gold' => (string) ($theme['gold'] ?? ''),
        'background' => (string) ($theme['background'] ?? ''),
        'ink' => (string) ($theme['ink'] ?? ''),
        'radius' => (int) ($theme['radius'] ?? 16),
        'textScale' => (int) ($theme['textScale'] ?? 100),
        'regularLightPrimary' => (string) ($palettes['regular-light']['primary'] ?? ''),
        'regularDarkSurface' => (string) ($palettes['regular-dark']['surface'] ?? ''),
    ];
}

/** Projection of the current library draft appearance, or of a theme document without touching the library. */
function m2LegacyProjection(PDO $db, ?array $themeDocument = null): array
{
    if ($themeDocument === null) {
        $row = library($db);
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        return m2LegacyProjectionFromAppearance(currentTheme($draft), currentPalettes($draft));
    }
    $doc = m2ValidateDesignDocument($themeDocument);
    $palette = $doc['palettes']['regular-light'];
    $theme = ['primary' => $palette['primary'], 'gold' => $palette['secondary'], 'background' => $palette['surface'],
        'ink' => $palette['onSurface'], 'radius' => (int) $doc['radius'], 'textScale' => (int) $doc['textScale']];
    return m2LegacyProjectionFromAppearance($theme, $doc['palettes']);
}

/**
 * Immutable first-capture snapshot of the actual library draft appearance
 * (legacy theme colors, palettes, radius, textScale and supported assets).
 * Later edits to the library draft never rewrite this row.
 */
function m2LegacyAppearanceSnapshot(PDO $db, string $actor = 'system'): array
{
    m2RequireProtected();
    m2Tables($db);
    $id = 'legacy-library-appearance';
    $read = static function () use ($db, $id): ?array {
        $q = $db->prepare('SELECT * FROM m2_legacy_appearance_snapshots WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $body = json_decode((string) $row['body'], true);
        if (!is_array($body)) throw new RuntimeException('لقطة المظهر القديم تالفة.');
        return ['id' => $id, 'digest' => (string) $row['digest'], 'createdAt' => (int) $row['created_at'],
            'createdBy' => $row['created_by'], 'body' => $body];
    };
    $existing = $read();
    if ($existing !== null) return $existing;
    return locked($db, function () use ($db, $actor, $id, $read): array {
        $existing = $read();
        if ($existing !== null) return $existing;
        $row = library($db);
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        $theme = currentTheme($draft);
        $palettes = currentPalettes($draft);
        $assets = [];
        foreach (m2ThemeSupportedAssets() as $asset => $info) {
            $defaults = m2DesignDefaults()['assets'][$asset] ?? [];
            $assets[$asset] = [
                'reference' => $defaults,
                'available' => $info['exists'],
                'safe' => $info['safe'],
                'bytes' => $info['bytes'],
                'sha256' => $info['sha256'],
            ];
        }
        $body = [
            'schemaVersion' => 1,
            'source' => 'library.draft.appearance',
            'capturedLibraryRevision' => (int) $row['revision'],
            'legacyTheme' => $theme,
            'colors' => ['primary' => (string) $theme['primary'], 'gold' => (string) $theme['gold'],
                'background' => (string) $theme['background'], 'ink' => (string) $theme['ink']],
            'radius' => (int) $theme['radius'],
            'textScale' => (int) $theme['textScale'],
            'palettes' => $palettes,
            'assets' => $assets,
            'legacyProjection' => m2LegacyProjectionFromAppearance($theme, $palettes),
        ];
        $digest = hash('sha256', encode($body));
        $now = time();
        $db->prepare('INSERT INTO m2_legacy_appearance_snapshots(id, body, digest, created_at, created_by) VALUES(?,?,?,?,?)')
            ->execute([$id, encode($body), $digest, $now, mb_substr($actor, 0, 80)]);
        $rev = (int) $row['revision'];
        m2Event($db, mb_substr($actor, 0, 80), 'm2.legacy.snapshot', 'library_appearance', $id, 'digest=' . $digest . ';revision=' . $rev, 'success', $rev);
        return ['id' => $id, 'digest' => $digest, 'createdAt' => $now, 'createdBy' => mb_substr($actor, 0, 80), 'body' => $body];
    });
}

function m2ThemeRoles(): array
{
    return array_map('strval', array_keys(m2DesignTokens()['palettes']['regular-light'] ?? []));
}

function m2ThemeColorValid(string $role, mixed $color): bool
{
    return is_string($color) && preg_match(paletteAlpha($role) ? '/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/D' : '/^#[0-9A-Fa-f]{6}$/D', $color) === 1;
}

function m2ValidateDesignDocument(mixed $doc, bool $strict = true): array
{
    $keys = ['schemaVersion','name','tagline','baseProfile','radius','textScale','colors','typography','icon','approvals','palettes','paletteContrastPairs','readingPapers','assets','provenance','rights'];
    if (!is_array($doc) || array_is_list($doc)) throw new InvalidArgumentException('مستند التصميم غير صالح.');
    if ($strict && array_diff(array_keys($doc), $keys) !== []) throw new InvalidArgumentException('حقول تصميم غير معروفة.');
    if (array_diff($keys, array_keys($doc)) !== []) throw new InvalidArgumentException('مستند التصميم ناقص الحقول المطلوبة.');
    if (($doc['schemaVersion'] ?? null) !== 1) throw new InvalidArgumentException('إصدار مستند التصميم غير مدعوم.');
    if (!m2BilingualPair($doc['name'] ?? null, 120) || !m2BilingualPair($doc['tagline'] ?? null, 300, false)) throw new InvalidArgumentException('اسم/شعار التصميم ثنائي اللغة غير صالح.');
    if (!is_int($doc['radius'] ?? null) || $doc['radius'] < 4 || $doc['radius'] > 32) throw new InvalidArgumentException('استدارة الزوايا يجب أن تكون 4–32.');
    if (!is_int($doc['textScale'] ?? null) || $doc['textScale'] < 90 || $doc['textScale'] > 125) throw new InvalidArgumentException('مقياس الخط يجب أن يكون 90–125.');
    $tokens = m2DesignTokens();
    $profiles = $tokens['palettes'] ?? [];
    if (!is_array($doc['palettes'] ?? null) || array_is_list($doc['palettes']) || array_keys($doc['palettes']) !== array_keys($profiles)) throw new InvalidArgumentException('يجب أن يحتوي التصميم على البروفايلات الستة كاملة.');
    if (!is_string($doc['baseProfile'] ?? null) || !in_array($doc['baseProfile'], array_keys($profiles), true)) throw new InvalidArgumentException('بروفايل الأساس غير معروف.');
    $roles = m2ThemeRoles();
    $contrastPairs = $tokens['paletteContrastPairs'] ?? [];
    if (($doc['paletteContrastPairs'] ?? null) !== $contrastPairs) throw new InvalidArgumentException('أزواج التباين المرجعية غير قابلة للتعديل في مستند التصميم.');
    foreach ($profiles as $profile => $defaults) {
        $colors = $doc['palettes'][$profile] ?? null;
        if (!is_array($colors) || array_is_list($colors) || array_keys($colors) !== array_keys($defaults)) throw new InvalidArgumentException('أدوار البروفايل ' . $profile . ' غير مكتملة.');
        foreach ($roles as $role) {
            if (!m2ThemeColorValid($role, $colors[$role] ?? null)) throw new InvalidArgumentException('لون غير صالح في ' . $profile . ' / ' . $role . '.');
        }
        $checks = paletteChecks($colors);
        foreach ($checks as $check) if (!$check['ok']) throw new InvalidArgumentException('فشل تباين في ' . $profile . ': ' . $check['label'] . '.');
    }
    $papers = $tokens['readingPapers'] ?? [];
    if (!is_array($doc['readingPapers'] ?? null) || array_is_list($doc['readingPapers']) || array_keys($doc['readingPapers']) !== array_keys($papers)) throw new InvalidArgumentException('أوراق القراءة الأربع مطلوبة.');
    foreach ($papers as $paper => $values) {
        $got = $doc['readingPapers'][$paper] ?? null;
        if (!is_array($got) || array_is_list($got) || array_keys($got) !== array_keys($values)) throw new InvalidArgumentException('ورقة القراءة غير صالحة: ' . $paper);
        foreach ($values as $role => $_) {
            if (!is_string($got[$role] ?? null) || preg_match('/^#[0-9A-Fa-f]{6}$/D', $got[$role]) !== 1) throw new InvalidArgumentException('لون ورقة قراءة غير صالح.');
        }
        if (contrastRatio($got['ink'], $got['paper']) < 4.5) throw new InvalidArgumentException('فشل تباين ورقة القراءة: ' . $paper);
    }
    $allowedFonts = ['IBM Plex Sans Arabic', 'Reem Kufi', 'Amiri Quran', 'Amiri'];
    $typo = $doc['typography'] ?? null;
    if (!is_array($typo) || array_is_list($typo) || array_keys($typo) !== ['uiArabic','uiEnglish','license','wordmark','headings','quran','hadith','dedication']) throw new InvalidArgumentException('حقول الخطوط غير صالحة.');
    foreach (['uiArabic','uiEnglish','wordmark','headings','quran','hadith','dedication'] as $fontKey) if (!is_string($typo[$fontKey] ?? null) || !in_array($typo[$fontKey], $allowedFonts, true)) throw new InvalidArgumentException('خط غير مسموح: ' . $fontKey);
    if (($typo['license'] ?? null) !== 'OFL-1.1') throw new InvalidArgumentException('ترخيص الخط غير مسموح.');
    $colors = $doc['colors'] ?? null;
    if (!is_array($colors) || array_is_list($colors) || array_keys($colors) !== array_keys($tokens['colors'] ?? [])) throw new InvalidArgumentException('ألوان الهوية الأساسية غير مكتملة.');
    foreach ($colors as $role => $color) if (!is_string($color) || preg_match('/^#[0-9A-Fa-f]{6}$/D', $color) !== 1) throw new InvalidArgumentException('لون هوية غير صالح: ' . $role);
    $assetSchema = m2ThemeAssetSchema();
    $assets = $doc['assets'] ?? null;
    if (!is_array($assets) || array_is_list($assets) || array_keys($assets) !== array_keys($assetSchema)) throw new InvalidArgumentException('أصول التصميم يجب أن تكون ملفات الهوية المعتمدة الأربعة فقط.');
    foreach ($assets as $asset => $meta) {
        $schema = $assetSchema[$asset];
        if (!is_array($meta) || array_is_list($meta)) throw new InvalidArgumentException('بيانات أصل غير صالحة: ' . $asset);
        $metaKeys = array_keys($meta);
        $expectedKeys = $schema['keys'];
        sort($metaKeys); sort($expectedKeys);
        if ($metaKeys !== $expectedKeys) throw new InvalidArgumentException('حقول أصل غير صالحة أو غير مكتملة: ' . $asset);
        if (($meta['role'] ?? null) !== $schema['role']) throw new InvalidArgumentException('دور أصل غير صالح: ' . $asset);
        if (in_array('mode', $schema['keys'], true) && (!is_string($meta['mode'] ?? null) || !in_array($meta['mode'], $schema['mode'], true))) throw new InvalidArgumentException('نمط أصل غير صالح: ' . $asset);
        if (in_array('locale', $schema['keys'], true) && ($meta['locale'] ?? null) !== $schema['locale']) throw new InvalidArgumentException('لغة أصل غير صالحة: ' . $asset);
    }
    $allowedAssets = array_keys($assetSchema);
    $icon = $doc['icon'] ?? null;
    if (!is_array($icon) || array_is_list($icon) || array_keys($icon) !== ['source','androidAdaptiveArtboardDp','androidSafeZoneDiameterDp']) throw new InvalidArgumentException('بيانات الأيقونة غير صالحة.');
    if (!is_string($icon['source'] ?? null) || !in_array($icon['source'], $allowedAssets, true) ||
        !in_array($icon['source'], ['icon-master.svg','icon-monochrome.svg'], true) ||
        !is_int($icon['androidAdaptiveArtboardDp'] ?? null) || $icon['androidAdaptiveArtboardDp'] !== 108 ||
        !is_int($icon['androidSafeZoneDiameterDp'] ?? null) || $icon['androidSafeZoneDiameterDp'] !== 66) throw new InvalidArgumentException('أبعاد أو مصدر الأيقونة غير صالح.');
    $approvals = $doc['approvals'] ?? null;
    if (!is_array($approvals) || array_is_list($approvals) || array_keys($approvals) !== ['creative','trademark','androidId']) throw new InvalidArgumentException('بيانات الاعتماد أو المصدر غير صالحة.');
    foreach ($approvals as $approval => $value) if (!is_string($value) || trim($value) === '' || strlen($value) > 120) throw new InvalidArgumentException('بيانات الاعتماد أو المصدر غير صالحة.');
    $provenance = $doc['provenance'] ?? null;
    $provenanceKeys = ['tokensSha256','immutableLegacyImport','importedFrom','compiledDefault'];
    if (!is_array($provenance) || array_is_list($provenance) || array_diff(array_keys($provenance), $provenanceKeys) !== [] ||
        !array_key_exists('tokensSha256', $provenance) || ($provenance['tokensSha256'] ?? null) !== M2_DESIGN_TOKENS_SHA256) {
        throw new InvalidArgumentException('بيانات الاعتماد أو المصدر غير صالحة (حقول مصدر غير معروفة أو بصمة لقطة غير صالحة).');
    }
    foreach (['immutableLegacyImport','compiledDefault'] as $boolKey) {
        if (array_key_exists($boolKey, $provenance) && !is_bool($provenance[$boolKey])) throw new InvalidArgumentException('بيانات الاعتماد أو المصدر غير صالحة.');
    }
    if (array_key_exists('importedFrom', $provenance) && $provenance['importedFrom'] !== 'madar-design-theme/1') throw new InvalidArgumentException('بيانات الاعتماد أو المصدر غير صالحة.');
    $rights = $doc['rights'] ?? null;
    if (!is_array($rights) || array_is_list($rights) || array_keys($rights) !== ['status','expiresAt','note']) throw new InvalidArgumentException('حقول الحقوق غير صالحة.');
    if (!in_array($rights['status'] ?? null, ['internal_draft','cleared','pending'], true)) throw new InvalidArgumentException('حالة الحقوق غير مسموحة.');
    if ($rights['expiresAt'] !== null && (!is_int($rights['expiresAt']) || $rights['expiresAt'] <= time())) throw new InvalidArgumentException('ترخيص الاختبار منتهي أو تاريخ الانتهاء غير صالح.');
    if (!is_string($rights['note'] ?? null) || strlen($rights['note']) > 300) throw new InvalidArgumentException('ملاحظة الحقوق غير صالحة.');
    return $doc;
}

function m2BilingualPair(mixed $pair, int $limit, bool $required = true): bool
{
    if (!is_array($pair) || array_diff(array_keys($pair), ['ar','en']) !== []) return false;
    foreach (['ar','en'] as $lang) {
        $text = $pair[$lang] ?? '';
        if (!is_string($text) || strlen($text) > $limit) return false;
        if ($required && trim($text) === '') return false;
    }
    return true;
}

function m2ThemeNormalize(array $doc, string $nameAr, string $nameEn, string $baseProfile, int $radius, int $textScale, array $paletteOverrides = []): array
{
    $doc['name'] = ['ar' => trim($nameAr), 'en' => trim($nameEn)];
    $doc['baseProfile'] = $baseProfile;
    $doc['radius'] = $radius;
    $doc['textScale'] = $textScale;
    if ($paletteOverrides !== []) {
        if (!isset($doc['palettes'][$baseProfile])) throw new InvalidArgumentException('بروفايل الأساس غير موجود.');
        foreach ($paletteOverrides as $role => $color) {
            if (!array_key_exists($role, $doc['palettes'][$baseProfile])) throw new InvalidArgumentException('دور لون غير معروف: ' . $role);
            if (!m2ThemeColorValid($role, $color)) throw new InvalidArgumentException('لون غير صالح للدور: ' . $role);
            $doc['palettes'][$baseProfile][$role] = strtoupper($color);
        }
    }
    return m2ValidateDesignDocument($doc);
}

function m2ThemeEnsureDefaults(PDO $db, string $actor = 'system'): void
{
    m2Prepare($db);
    $defaults = m2DesignDefaults();
    $profiles = array_keys(m2DesignTokens()['palettes'] ?? []);
    foreach ($profiles as $profile) {
        $id = 'compiled-' . $profile;
        $exists = $db->prepare('SELECT 1 FROM m2_theme_documents WHERE id=?');
        $exists->execute([$id]);
        if ($exists->fetchColumn() !== false) continue;
        $doc = $defaults;
        $doc['baseProfile'] = $profile;
        $doc['name'] = ['ar' => 'الافتراضي المجمّع — ' . (PALETTE_PROFILES[$profile] ?? $profile), 'en' => 'Compiled default — ' . $profile];
        $doc['provenance']['compiledDefault'] = true;
        $body = encode($doc);
        $db->prepare("INSERT INTO m2_theme_documents(id,name_ar,name_en,base_profile,status,body,revision,created_at,updated_at,created_by,updated_by)
            VALUES(?,?,?,?, 'compiled', ?,1,?,?,?,?)")->execute([$id, $doc['name']['ar'], $doc['name']['en'], $profile, $body, time(), time(), $actor, $actor]);
        $db->prepare('INSERT OR IGNORE INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,1,?,?,?,?)')
            ->execute([$id, $body, $actor, time(), 'immutable compiled snapshot']);
    }
}

function m2ThemeRow(PDO $db, string $id): ?array
{
    m2RequireEnabled();
    m2ThemeEnsureDefaults($db);
    $q = $db->prepare('SELECT * FROM m2_theme_documents WHERE id=?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $row['bodyRaw'] = (string) $row['body'];
    $decoded = json_decode((string) $row['body'], true);
    $row['body'] = is_array($decoded) ? $decoded : null;
    return $row;
}

function m2ThemeList(PDO $db, bool $includeDeleted = false): array
{
    m2RequireEnabled();
    m2ThemeEnsureDefaults($db);
    $sql = 'SELECT id,name_ar,name_en,base_profile,status,revision,created_at,updated_at,deleted_at FROM m2_theme_documents' .
        ($includeDeleted ? '' : " WHERE status <> 'deleted'") . ' ORDER BY (status = \'compiled\') DESC, updated_at DESC, id';
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function m2ThemeCreate(PDO $db, array $user, string $nameAr, string $nameEn, string $baseProfile, int $radius = 16, int $textScale = 100, array $paletteOverrides = []): array
{
    m2RequireEnabled();
    m2AssertAllowed($user, 'm2_theme_create', 'design_studio');
    if (!isset(PALETTE_PROFILES[$baseProfile])) throw new InvalidArgumentException('بروفايل غير معروف.');
    m2Prepare($db);
    m2ThemeEnsureDefaults($db, m2Actor($user));
    $doc = m2ThemeNormalize(m2DesignDefaults(), $nameAr, $nameEn, $baseProfile, $radius, $textScale, $paletteOverrides);
    $id = 'th-' . bin2hex(random_bytes(6));
    $body = encode($doc);
    $now = time();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("INSERT INTO m2_theme_documents(id,name_ar,name_en,base_profile,status,body,revision,created_at,updated_at,created_by,updated_by)
            VALUES(?,?,?,?, 'draft', ?,1,?,?,?,?)")->execute([$id, $doc['name']['ar'], $doc['name']['en'], $baseProfile, $body, $now, $now, m2Actor($user), m2Actor($user)]);
        $db->prepare('INSERT INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,1,?,?,?,?)')
            ->execute([$id, $body, m2Actor($user), $now, 'create draft']);
        m2Event($db, m2Actor($user), 'm2.theme.create', 'design_theme', $id, 'profile=' . $baseProfile, 'success', 1);
        $db->exec('COMMIT');
    } catch (Throwable $failure) { try { $db->exec('ROLLBACK'); } catch (Throwable) {} throw $failure; }
    return ['id' => $id, 'revision' => 1, 'body' => $doc];
}

function m2ThemeUpdate(PDO $db, array $user, string $id, array $input, int $expectedRevision, string $reason = ''): array
{
    m2AssertAllowed($user, 'm2_theme_update', 'design_studio');
    return locked($db, function () use ($db, $user, $id, $input, $expectedRevision, $reason): array {
        $row = m2ThemeRow($db, $id);
        if ($row === null) throw new InvalidArgumentException('الثيم غير موجود.');
        if (str_starts_with($id, 'compiled-') || in_array($row['status'], ['compiled','default','archived','deleted'], true) ||
            !empty($row['body']['provenance']['compiledDefault'])) {
            throw new InvalidArgumentException('لا يمكن تعديل ثيم افتراضي/مرتبط أو مؤرشف أو محذوف.');
        }
        if ((int) $row['revision'] !== $expectedRevision) throw new M2ConflictException('تعارض: تغيّر الثيم من محرر آخر.', ['revision' => (int) $row['revision']]);
        $allowed = ['nameAr','nameEn','taglineAr','taglineEn','iconSource','assets','baseProfile','radius','textScale','palette'];
        if (array_diff(array_keys($input), $allowed) !== []) throw new InvalidArgumentException('حقول تعديل ثيم غير معروفة.');
        $doc = m2ValidateDesignDocument($row['body']);
        $nameAr = array_key_exists('nameAr', $input) ? $input['nameAr'] : $doc['name']['ar'];
        $nameEn = array_key_exists('nameEn', $input) ? $input['nameEn'] : $doc['name']['en'];
        if (!is_string($nameAr) || !is_string($nameEn)) throw new InvalidArgumentException('اسم الثيم ثنائي اللغة غير صالح.');
        foreach (['taglineAr','taglineEn'] as $key) {
            if (array_key_exists($key, $input) && !is_string($input[$key])) throw new InvalidArgumentException('شعار الثيم غير صالح.');
            if (array_key_exists($key, $input) && strlen($input[$key]) > 300) throw new InvalidArgumentException('شعار الثيم أطول من الحد.');
        }
        $base = array_key_exists('baseProfile', $input) ? $input['baseProfile'] : $doc['baseProfile'];
        if (!is_string($base) || !isset(PALETTE_PROFILES[$base])) throw new InvalidArgumentException('بروفايل غير معروف.');
        $radius = array_key_exists('radius', $input) ? $input['radius'] : $doc['radius'];
        if (!is_int($radius)) throw new InvalidArgumentException('استدارة الزوايا يجب أن تكون عددًا صحيحًا 4–32.');
        $scale = array_key_exists('textScale', $input) ? $input['textScale'] : $doc['textScale'];
        if (!is_int($scale)) throw new InvalidArgumentException('مقياس الخط يجب أن يكون عددًا صحيحًا 90–125.');
        $palette = [];
        if (array_key_exists('palette', $input)) {
            if (!is_array($input['palette']) || array_is_list($input['palette'])) throw new InvalidArgumentException('لوحة الألوان غير صالحة.');
            $palette = $input['palette'];
        }
        $doc = m2ThemeNormalize($doc, $nameAr, $nameEn, $base, $radius, $scale, $palette);
        if (array_key_exists('taglineAr', $input)) $doc['tagline']['ar'] = $input['taglineAr'];
        if (array_key_exists('taglineEn', $input)) $doc['tagline']['en'] = $input['taglineEn'];
        if (array_key_exists('iconSource', $input)) {
            if (!is_string($input['iconSource']) || !in_array($input['iconSource'], ['icon-master.svg','icon-monochrome.svg'], true)) {
                throw new InvalidArgumentException('مصدر الأيقونة المرجعية غير مسموح.');
            }
            $doc['icon']['source'] = $input['iconSource'];
        }
        if (array_key_exists('assets', $input)) {
            if (!is_array($input['assets']) || array_is_list($input['assets'])) throw new InvalidArgumentException('بيانات الشعارات المرجعية غير صالحة.');
            $schema = m2ThemeAssetSchema();
            foreach ($input['assets'] as $asset => $meta) {
                if (!isset($schema[$asset])) throw new InvalidArgumentException('أصل شعار غير معروف: ' . $asset);
                if (!is_array($meta) || array_is_list($meta)) throw new InvalidArgumentException('بيانات أصل غير صالحة: ' . $asset);
                foreach ($meta as $metaKey => $_) {
                    if (!in_array($metaKey, $schema[$asset]['keys'], true)) throw new InvalidArgumentException('حقل أصل غير معروف: ' . $asset . '.' . $metaKey);
                }
                $doc['assets'][$asset] = array_replace($doc['assets'][$asset], $meta);
            }
        }
        $doc = m2ValidateDesignDocument($doc);
        $newRevision = $expectedRevision + 1;
        $now = time();
        $body = encode($doc);
        if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException('مستند الثيم يتجاوز الحد.');
        $db->prepare("UPDATE m2_theme_documents SET name_ar=?, name_en=?, base_profile=?, body=?, revision=?, updated_at=?, updated_by=? WHERE id=?")
            ->execute([$doc['name']['ar'], $doc['name']['en'], $base, $body, $newRevision, $now, m2Actor($user), $id]);
        $db->prepare('INSERT INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,?,?,?,?,?)')
            ->execute([$id, $newRevision, $body, m2Actor($user), $now, mb_substr($reason, 0, 200)]);
        m2Event($db, m2Actor($user), 'm2.theme.update', 'design_theme', $id, 'revision=' . $newRevision, 'success', $newRevision);
        return ['id' => $id, 'revision' => $newRevision, 'body' => $doc];
    });
}

function m2ThemeDuplicate(PDO $db, array $user, string $sourceId, string $nameAr, string $nameEn): array
{
    m2RequireEnabled();
    m2AssertAllowed($user, 'm2_theme_duplicate', 'design_studio');
    return locked($db, function () use ($db, $user, $sourceId, $nameAr, $nameEn): array {
        $source = m2ThemeRow($db, $sourceId);
        if ($source === null) throw new InvalidArgumentException('الثيم المصدر غير موجود.');
        if (!m2BilingualPair(['ar' => $nameAr, 'en' => $nameEn], 120)) throw new InvalidArgumentException('اسم الثيم ثنائي اللغة مطلوب.');
        $doc = m2ValidateDesignDocument($source['body']);
        $doc['name'] = ['ar' => trim($nameAr), 'en' => trim($nameEn)];
        $doc['rights']['status'] = 'internal_draft';
        $doc['rights']['expiresAt'] = null;
        // Duplication never promotes imported approvals/provenance to trusted state.
        $doc['approvals'] = m2DesignDefaults()['approvals'];
        $doc['provenance'] = ['tokensSha256' => M2_DESIGN_TOKENS_SHA256];
        $doc = m2ValidateDesignDocument($doc);
        $id = 'th-' . bin2hex(random_bytes(6));
        $now = time();
        $db->prepare("INSERT INTO m2_theme_documents(id,name_ar,name_en,base_profile,status,body,revision,created_at,updated_at,created_by,updated_by)
            VALUES(?,?,?,?, 'draft', ?,1,?,?,?,?)")->execute([$id, $doc['name']['ar'], $doc['name']['en'], $doc['baseProfile'], encode($doc), $now, $now, m2Actor($user), m2Actor($user)]);
        $db->prepare('INSERT INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,1,?,?,?,?)')
            ->execute([$id, encode($doc), m2Actor($user), $now, 'duplicate of ' . $sourceId]);
        m2Event($db, m2Actor($user), 'm2.theme.duplicate', 'design_theme', $id, 'source=' . $sourceId, 'success', 1);
        return ['id' => $id, 'revision' => 1, 'body' => $doc];
    });
}

function m2ThemeSetLifecycle(PDO $db, array $user, string $id, string $status): array
{
    m2RequireEnabled();
    $action = match ($status) {
        'archived' => 'm2_theme_archive',
        'deleted' => 'm2_theme_delete',
        'draft' => 'm2_theme_restore',
        default => throw new InvalidArgumentException('حالة ثيم غير صالحة.'),
    };
    m2AssertAllowed($user, $action, 'design_studio');
    return locked($db, function () use ($db, $user, $id, $status): array {
        $row = m2ThemeRow($db, $id);
        if ($row === null) throw new InvalidArgumentException('الثيم غير موجود.');
        if (str_starts_with($id, 'compiled-') || in_array($row['status'], ['compiled','default'], true) ||
            !empty($row['body']['provenance']['compiledDefault'])) {
            throw new InvalidArgumentException('الافتراضيات المجمّعة/النشطة والثيمات المرتبطة بها محمية ولا يمكن أرشفتها أو حذفها.');
        }
        $now = time();
        if ($status === 'draft') {
            if (!in_array($row['status'], ['archived','deleted'], true)) throw new InvalidArgumentException('لا توجد حالة مؤرشفة أو محذوفة للاستعادة.');
            $db->prepare("UPDATE m2_theme_documents SET status='draft', deleted_at=NULL, updated_at=?, updated_by=? WHERE id=?")
                ->execute([$now, m2Actor($user), $id]);
        } elseif ($status === 'archived') {
            if ($row['status'] !== 'draft') throw new InvalidArgumentException('لا يمكن أرشفة إلا مسودة ثيم.');
            $db->prepare("UPDATE m2_theme_documents SET status='archived', updated_at=?, updated_by=? WHERE id=?")->execute([$now, m2Actor($user), $id]);
        } else {
            if ($row['status'] === 'deleted') throw new InvalidArgumentException('الثيم محذوف بالفعل.');
            $db->prepare("UPDATE m2_theme_documents SET status='deleted', deleted_at=?, updated_at=?, updated_by=? WHERE id=?")->execute([$now, $now, m2Actor($user), $id]);
        }
        m2Event($db, m2Actor($user), 'm2.theme.' . $status, 'design_theme', $id, 'from=' . $row['status'], 'success', (int) $row['revision']);
        return ['id' => $id, 'status' => $status, 'revision' => (int) $row['revision']];
    });
}

function m2ThemeExport(PDO $db, array $user, string $id): array
{
    m2RequireEnabled();
    m2AssertAllowed($user, 'm2_theme_export', 'design_studio');
    $row = m2ThemeRow($db, $id);
    if ($row === null) throw new InvalidArgumentException('الثيم غير موجود.');
    if ($row['status'] === 'deleted') throw new InvalidArgumentException('الثيم المحذوف لا يُصدَّر.');
    $doc = m2ValidateDesignDocument($row['body']);
    $bundle = [
        'schemaVersion' => 1, 'kind' => 'madar-design-theme/1',
        'theme' => $doc,
        'digest' => hash('sha256', encode($doc)),
    ];
    return $bundle;
}

function m2ThemeExportJson(PDO $db, array $user, string $id): string
{
    return json_encode(m2ThemeExport($db, $user, $id), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
}

function m2ThemeRejectExecutableKeys(mixed $value, string $path = 'root'): void
{
    if (!is_array($value)) {
        if (is_object($value)) throw new InvalidArgumentException('كائنات غير مسموحة في JSON.');
        return;
    }
    foreach ($value as $key => $child) {
        $lower = strtolower((string) $key);
        if (preg_match('/(script|php|eval|callback|handler|template|expression|javascript|shell|sql|html)/', $lower) === 1) {
            throw new InvalidArgumentException('حقل تنفيذي غير مسموح في التصميم: ' . $path . '.' . $key);
        }
        if (is_string($child) && preg_match('/(<\?php|<script|javascript:|data:text\/html|eval\s*\()/i', $child) === 1) {
            throw new InvalidArgumentException('قيمة تنفيذية غير مسموحة في التصميم.');
        }
        m2ThemeRejectExecutableKeys($child, $path . '.' . (is_int($key) ? '#' : $key));
    }
}

function m2ThemeImportValidate(string $json): array
{
    if (strlen($json) > M2_THEME_IMPORT_MAX_BYTES) throw new InvalidArgumentException('ملف الثيم يتجاوز الحد الأقصى (256 KiB).');
    try {
        $bundle = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('JSON غير صالح.');
    }
    if (!is_array($bundle) || array_is_list($bundle)) throw new InvalidArgumentException('حزمة الثيم غير صالحة.');
    m2ThemeRejectExecutableKeys($bundle);
    if (array_diff(array_keys($bundle), ['schemaVersion','kind','theme','digest']) !== []) throw new InvalidArgumentException('حقول حزمة ثيم غير معروفة.');
    if (($bundle['schemaVersion'] ?? null) !== 1 || ($bundle['kind'] ?? null) !== 'madar-design-theme/1') throw new InvalidArgumentException('إصدار/نوع حزمة الثيم غير مدعوم.');
    $doc = m2ValidateDesignDocument($bundle['theme'] ?? null);
    $digest = $bundle['digest'] ?? null;
    if (!is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
        throw new InvalidArgumentException('بصمة حزمة الثيم مفقودة أو غير صالحة.');
    }
    if (!hash_equals($digest, hash('sha256', encode($doc)))) {
        throw new InvalidArgumentException('بصمة حزمة الثيم لا تطابق المحتوى.');
    }
    return $doc;
}

function m2ThemeImport(PDO $db, array $user, string $json): array
{
    m2AssertAllowed($user, 'm2_theme_import', 'design_studio');
    $doc = m2ThemeImportValidate($json);
    // Imported approvals/provenance are untrusted metadata: never promoted.
    $doc['approvals'] = m2DesignDefaults()['approvals'];
    $doc['provenance'] = ['tokensSha256' => M2_DESIGN_TOKENS_SHA256, 'importedFrom' => 'madar-design-theme/1'];
    $doc['rights'] = ['status' => 'internal_draft', 'expiresAt' => null,
        'note' => 'Imported draft theme; repository brand assets only; no new redistribution right granted.'];
    $doc = m2ValidateDesignDocument($doc);
    m2Prepare($db);
    m2ThemeEnsureDefaults($db, m2Actor($user));
    $projectionBefore = m2LegacyProjection($db);
    $snapshotBefore = m2LegacyAppearanceSnapshot($db, m2Actor($user));
    $libraryBefore = library($db);
    $id = 'th-' . bin2hex(random_bytes(6));
    $now = time();
    $hash = hash('sha256', encode($doc));
    return locked($db, function () use ($db, $user, $id, $doc, $hash, $now, $projectionBefore, $snapshotBefore, $libraryBefore): array {
        $db->prepare("INSERT INTO m2_theme_documents(id,name_ar,name_en,base_profile,status,body,revision,created_at,updated_at,created_by,updated_by)
            VALUES(?,?,?,?, 'draft', ?,1,?,?,?,?)")->execute([$id, $doc['name']['ar'], $doc['name']['en'], $doc['baseProfile'], encode($doc), $now, $now, m2Actor($user), m2Actor($user)]);
        $db->prepare('INSERT INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,1,?,?,?,?)')
            ->execute([$id, encode($doc), m2Actor($user), $now, 'import validated bundle']);
        $db->prepare('INSERT INTO m2_theme_imports(at, actor, theme_id, payload_hash, result) VALUES(?,?,?,?,?)')
            ->execute([$now, m2Actor($user), $id, $hash, 'draft_created']);
        m2Event($db, m2Actor($user), 'm2.theme.import', 'design_theme', $id, 'hash=' . $hash, 'success', 1);
        // Import is draft-only: compare the legacy library projection before/after and roll back on any drift.
        $projectionAfter = m2LegacyProjection($db);
        $libraryAfter = library($db);
        if (encode($projectionBefore) !== encode($projectionAfter) ||
            (string) $libraryAfter['draft'] !== (string) $libraryBefore['draft'] ||
            (int) $libraryAfter['revision'] !== (int) $libraryBefore['revision'] ||
            ($libraryAfter['published'] ?? null) !== ($libraryBefore['published'] ?? null)) {
            throw new RuntimeException('تغيّر الإسقاط القديم للمكتبة أثناء الاستيراد؛ أُلغي الاستيراد.');
        }
        $snapshotQuery = $db->prepare('SELECT digest FROM m2_legacy_appearance_snapshots WHERE id=?');
        $snapshotQuery->execute(['legacy-library-appearance']);
        $snapshotNowDigest = (string) $snapshotQuery->fetchColumn();
        if (!hash_equals((string) $snapshotBefore['digest'], $snapshotNowDigest)) {
            throw new RuntimeException('لقطة المظهر القديم غير ثابتة؛ أُلغي الاستيراد.');
        }
        return ['id' => $id, 'revision' => 1, 'body' => $doc, 'digest' => $hash,
            'legacyProjectionBefore' => $projectionBefore, 'legacyProjectionAfter' => $projectionAfter,
            'legacyProjectionUnchanged' => true, 'legacySnapshotDigest' => $snapshotBefore['digest'],
            'importedApprovalsTrusted' => false, 'importedProvenanceTrusted' => false];
    });
}

function m2ThemeRecover(PDO $db, array $user, string $id): array
{
    m2AssertAllowed($user, 'm2_theme_recover', 'design_studio');
    return locked($db, function () use ($db, $user, $id): array {
        $row = m2ThemeRow($db, $id);
        if ($row === null) throw new InvalidArgumentException('الثيم غير موجود.');
        if (str_starts_with($id, 'compiled-') || in_array($row['status'], ['compiled','default'], true)) {
            throw new InvalidArgumentException('الافتراضيات المجمّعة محمية ولا تُستبدل.');
        }
        $valid = true;
        try { m2ValidateDesignDocument($row['body']); }
        catch (Throwable) { $valid = false; }
        if ($valid) throw new InvalidArgumentException('مستند الثيم صالح ولا يحتاج استعادة.');
        $profile = isset(PALETTE_PROFILES[(string) $row['base_profile']]) ? (string) $row['base_profile'] : 'regular-light';
        $doc = m2DesignDefaults();
        $doc['baseProfile'] = $profile;
        $nameAr = is_string($row['name_ar']) && trim($row['name_ar']) !== '' ? mb_substr($row['name_ar'], 0, 120) : $doc['name']['ar'];
        $nameEn = is_string($row['name_en']) && trim($row['name_en']) !== '' ? mb_substr($row['name_en'], 0, 120) : $doc['name']['en'];
        $doc['name'] = ['ar' => $nameAr, 'en' => $nameEn];
        $doc['approvals'] = m2DesignDefaults()['approvals'];
        $doc['provenance'] = ['tokensSha256' => M2_DESIGN_TOKENS_SHA256];
        $doc = m2ValidateDesignDocument($doc);
        $newRevision = (int) $row['revision'] + 1;
        $now = time();
        $body = encode($doc);
        $db->prepare("UPDATE m2_theme_documents SET name_ar=?, name_en=?, base_profile=?, status='draft', body=?, revision=?, updated_at=?, updated_by=?, deleted_at=NULL WHERE id=?")
            ->execute([$doc['name']['ar'], $doc['name']['en'], $profile, $body, $newRevision, $now, m2Actor($user), $id]);
        $db->prepare('INSERT INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,?,?,?,?,?)')
            ->execute([$id, $newRevision, $body, m2Actor($user), $now, 'recover corrupted theme with compiled snapshot']);
        m2Event($db, m2Actor($user), 'm2.theme.recover', 'design_theme', $id, 'revision=' . $newRevision, 'success', $newRevision);
        return ['id' => $id, 'revision' => $newRevision, 'body' => $doc, 'recovered' => true];
    });
}

function m2ThemePreviewCss(?array $doc, string $profile = 'regular-light', string $lang = 'ar', string $mode = 'light'): string
{
    if (!isset(PALETTE_PROFILES[$profile])) $profile = 'regular-light';
    $tokens = m2DesignTokens();
    $fallback = false;
    if ($doc === null) {
        $doc = m2DesignDefaults();
        $fallback = true;
    } else {
        try { $doc = m2ValidateDesignDocument($doc); }
        catch (Throwable) { $doc = m2DesignDefaults(); $fallback = true; }
    }
    $colors = $doc['palettes'][$profile] ?? $tokens['palettes'][$profile];
    $radius = $doc['radius']; $scale = $doc['textScale'] / 100;
    $css = '/* Design Studio isolated specimen preview' . ($fallback ? ' (fallback: invalid/unknown theme)' : '') . " */\n";
    $css .= '.m2-specimen[data-profile="' . $profile . '"]{' . "\n";
    $map = [
        'primary' => 'primary', 'onPrimary' => 'on-primary', 'secondary' => 'secondary', 'onSecondary' => 'on-secondary',
        'surface' => 'surface', 'onSurface' => 'on-surface', 'onSurfaceVariant' => 'on-surface-variant',
        'surfaceContainerLow' => 'card', 'outline' => 'border', 'heroStart' => 'hero-start', 'heroEnd' => 'hero-end',
        'heroInk' => 'hero-ink', 'error' => 'error', 'onError' => 'on-error', 'splash' => 'splash',
    ];
    foreach ($map as $role => $var) $css .= '--m2-' . $var . ':' . $colors[$role] . ';';
    $css .= '--m2-radius:' . $radius . 'px;--m2-radius-sm:' . max(6, $radius - 6) . 'px;--m2-scale:' . $scale . ';' . "\n}\n";
    $css .= '.m2-specimen{font-size:calc(1rem * var(--m2-scale));background:var(--m2-surface);color:var(--m2-on-surface);border-radius:var(--m2-radius);padding:1rem;direction:' . ($lang === 'en' ? 'ltr' : 'rtl') . ";}\n";
    $css .= '.m2-specimen .m2-chip{background:var(--m2-card);color:var(--m2-on-surface-variant);border:1px solid var(--m2-border);border-radius:999px;padding:.25rem .7rem;}' . "\n";
    $css .= '.m2-specimen .m2-hero{background:linear-gradient(125deg,var(--m2-hero-start),var(--m2-hero-end));color:var(--m2-hero-ink);border-radius:var(--m2-radius);padding:1rem;}' . "\n";
    $css .= '.m2-specimen .m2-btn{background:var(--m2-primary);color:var(--m2-on-primary);border:0;border-radius:var(--m2-radius-sm);padding:.55rem .9rem;min-height:2.5rem;}' . "\n";
    $css .= '.m2-specimen .m2-btn.secondary{background:var(--m2-secondary);color:var(--m2-on-secondary);}' . "\n";
    $css .= '.m2-specimen .m2-btn.error{background:var(--m2-error);color:var(--m2-on-error);}' . "\n";
    $css .= '.m2-specimen .m2-card{background:var(--m2-card);border:1px solid var(--m2-border);border-radius:var(--m2-radius-sm);padding:.8rem;}' . "\n";
    $css .= '.m2-specimen .m2-splash{background:var(--m2-splash);border-radius:var(--m2-radius-sm);min-height:5rem;display:grid;place-items:center;}' . "\n";
    // M2-R03-04 phone specimen uses its own isolated custom properties (never admin :root).
    $phoneMap = [
        'primary' => 'primary', 'onPrimary' => 'on-primary', 'secondary' => 'secondary', 'onSecondary' => 'on-secondary',
        'secondaryContainer' => 'secondary-container', 'onSecondaryContainer' => 'on-secondary-container',
        'surface' => 'surface', 'surfaceDim' => 'surface-dim', 'onSurface' => 'on-surface', 'onSurfaceVariant' => 'on-surface-variant',
        'surfaceContainerLow' => 'card', 'surfaceContainerHigh' => 'card-high', 'outline' => 'border',
        'heroStart' => 'hero-start', 'heroEnd' => 'hero-end', 'heroInk' => 'hero-ink',
        'error' => 'error', 'onError' => 'on-error', 'splash' => 'splash', 'primaryContainer' => 'primary-container',
        'onPrimaryContainer' => 'on-primary-container', 'tertiary' => 'tertiary', 'onTertiary' => 'on-tertiary',
    ];
    $css .= '.m2-phone-preview[data-profile="' . $profile . '"]{' . "\n";
    foreach ($phoneMap as $role => $var) if (isset($colors[$role])) $css .= '--m2p-' . $var . ':' . $colors[$role] . ';';
    $paperKey = str_ends_with($profile, '-dark') ? 'night' : 'light';
    $paper = $doc['readingPapers'][$paperKey] ?? ($tokens['readingPapers'][$paperKey] ?? []);
    foreach (['paper' => 'paper', 'ink' => 'paper-ink', 'border' => 'paper-border', 'banner' => 'paper-banner'] as $source => $var) {
        if (isset($paper[$source])) $css .= '--m2p-' . $var . ':' . $paper[$source] . ';';
    }
    $css .= '--m2p-radius:' . $radius . 'px;--m2p-radius-sm:' . max(6, $radius - 6) . 'px;--m2p-scale:' . $scale . ';' . "\n}\n";
    return $css;
}

/* -------------------------------------------------------------------------
 * REQ-075 — Unified administrative registry over the existing catalog
 * ---------------------------------------------------------------------- */

function m2RegistryAliasCounts(PDO $db): array
{
    $out = [];
    try {
        foreach ($db->query('SELECT content_type, COUNT(*) AS n FROM catalog_aliases GROUP BY content_type')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['content_type']] = (int) $row['n'];
        }
    } catch (Throwable) { /* aliases table optional in minimal fixtures */ }
    return $out;
}

function m2RegistryAliasesForKeys(PDO $db, array $keys): array
{
    $out = [];
    if ($keys === []) return $out;
    $byType = [];
    foreach ($keys as $key) {
        $parts = explode(':', (string) $key, 2);
        if (count($parts) !== 2) continue;
        $byType[$parts[0]][$parts[1]] = true;
    }
    foreach ($byType as $type => $ids) {
        $idList = array_keys($ids);
        $placeholders = implode(',', array_fill(0, count($idList), '?'));
        $q = $db->prepare('SELECT alias, content_type, original_id, source FROM catalog_aliases WHERE content_type=? AND original_id IN (' . $placeholders . ') ORDER BY original_id, alias');
        $q->execute([$type, ...$idList]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['content_type'] . ':' . $row['original_id']][] = ['alias' => $row['alias'], 'source' => $row['source']];
        }
    }
    return $out;
}

function m2RegistrySavedFilters(PDO $db, array $user): array
{
    if (!m2Protected()) return [];
    $exists = $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='m2_saved_filters'")->fetchColumn();
    if ($exists === false) return [];
    $q = $db->prepare('SELECT name, filters, created_at, updated_at FROM m2_saved_filters WHERE user_id=? ORDER BY name');
    $q->execute([m2Actor($user)]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $filters = json_decode((string) $row['filters'], true);
        $out[] = ['name' => (string) $row['name'], 'filters' => is_array($filters) ? $filters : [],
            'createdAt' => (int) $row['created_at'], 'updatedAt' => (int) $row['updated_at']];
    }
    return $out;
}

function m2RegistryFilterClean(array $filters): array
{
    $allowed = ['q','type','status','review','orphan','queue','media','language','section'];
    $clean = [];
    foreach ($allowed as $key) {
        if (!array_key_exists($key, $filters)) continue;
        if ($key === 'orphan') { $clean[$key] = !empty($filters[$key]); continue; }
        if (!is_scalar($filters[$key])) continue;
        $value = trim((string) $filters[$key]);
        if (strlen($value) > 160) $value = mb_substr($value, 0, 160);
        if ($value !== '') $clean[$key] = $value;
    }
    return $clean;
}

function m2RegistryFilterSave(PDO $db, array $user, string $name, array $filters): array
{
    m2AssertAllowed($user, 'm2_registry_filter_save', 'cms_registry');
    $name = trim($name);
    if ($name === '' || strlen($name) > 60 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
        throw new InvalidArgumentException('اسم الفلتر المحفوظ غير صالح (1–60 حرفًا).');
    }
    $clean = m2RegistryFilterClean($filters);
    if ($clean === []) throw new InvalidArgumentException('لا توجد فلاتر قابلة للحفظ.');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $name, $clean): array {
        $now = time();
        $db->prepare('INSERT INTO m2_saved_filters(user_id, name, filters, created_at, updated_at) VALUES(?,?,?,?,?)
            ON CONFLICT(user_id, name) DO UPDATE SET filters=excluded.filters, updated_at=excluded.updated_at')
            ->execute([m2Actor($user), $name, encode($clean), $now, $now]);
        m2Event($db, m2Actor($user), 'm2.registry.filter.save', 'saved_filter', $name, 'filters=' . implode(',', array_keys($clean)), 'success', 0);
        return ['name' => $name, 'filters' => $clean, 'updatedAt' => $now];
    });
}

function m2RegistryFilterDelete(PDO $db, array $user, string $name): array
{
    m2AssertAllowed($user, 'm2_registry_filter_delete', 'cms_registry');
    $name = trim($name);
    if ($name === '' || strlen($name) > 60) throw new InvalidArgumentException('اسم الفلتر المحفوظ غير صالح.');
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $name): array {
        $q = $db->prepare('DELETE FROM m2_saved_filters WHERE user_id=? AND name=?');
        $q->execute([m2Actor($user), $name]);
        if ($q->rowCount() < 1) throw new InvalidArgumentException('الفلتر المحفوظ غير موجود.');
        m2Event($db, m2Actor($user), 'm2.registry.filter.delete', 'saved_filter', $name, 'deleted=1', 'success', 0);
        return ['name' => $name, 'deleted' => true];
    });
}

/** Media registry summary over existing stores; never copies source text. */
function m2RegistryMediaOverview(PDO $db, array $overviewTypes): array
{
    $sources = [];
    $total = 0;
    $withMedia = 0;
    foreach ($overviewTypes as $type => $row) {
        $n = (int) ($row['withMedia'] ?? 0);
        if ($n > 0) { $sources['catalog:' . $type] = ['kind' => 'catalog', 'recordsWithMedia' => $n, 'byType' => [$type => $n]]; $withMedia += $n; }
    }
    $safeCount = static function (string $table, string $sql, array $args = []) use ($db): ?int {
        try {
            $exists = $db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $exists->execute([$table]);
            if ($exists->fetchColumn() === false) return null;
            $q = $db->prepare($sql); $q->execute($args);
            return (int) $q->fetchColumn();
        } catch (Throwable) { return null; }
    };
    $academy = $safeCount('academy_media', 'SELECT COUNT(*) FROM academy_media');
    if ($academy !== null) $sources['academy_media'] = ['kind' => 'academy', 'references' => $academy, 'available' => true];
    $journey = $safeCount('journey_media', 'SELECT COUNT(*) FROM journey_media');
    if ($journey !== null) $sources['journey_media'] = ['kind' => 'journeys', 'references' => $journey, 'available' => true];
    try {
        $row = library($db);
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        $sectionFiles = m2SectionMediaFiles(currentSections($draft));
        $coverRefs = 0;
        foreach ($draft['library']['articles'] ?? [] as $article) if (is_string($article['coverImage'] ?? null) && $article['coverImage'] !== '') $coverRefs++;
        $sources['library_sections_media'] = ['kind' => 'library_media', 'references' => array_sum(array_map('count', $sectionFiles)),
            'uniqueFiles' => count($sectionFiles), 'available' => true, 'duplicateReferences' => count(array_filter($sectionFiles, static fn ($owners) => count($owners) > 1))];
        $sources['article_cover_references'] = ['kind' => 'library_media', 'references' => $coverRefs, 'available' => true];
        $total += array_sum(array_map('count', $sectionFiles)) + $coverRefs;
    } catch (Throwable $failure) {
        return ['available' => false, 'reason' => 'تعذر بناء سجل الوسائط من مسودة المكتبة.', 'sources' => $sources,
            'catalogRecordsWithMedia' => $withMedia, 'totalLibraryReferences' => null];
    }
    foreach ($sources as $source) $total += (int) ($source['references'] ?? 0);
    return ['available' => true, 'sources' => $sources, 'catalogRecordsWithMedia' => $withMedia,
        'totalLibraryReferences' => $total, 'recordsWithCatalogMedia' => $withMedia];
}

function m2RegistryOverview(PDO $db, array $user): array
{
    m2RequireEnabled();
    catalogTables($db);
    $overview = catalogOverview($db);
    $overviewTypes = array_column($overview['types'] ?? [], null, 'contentType');
    $aliasCounts = m2RegistryAliasCounts($db);
    $relationshipAvailable = true;
    $edges = ['outgoing' => [], 'incoming' => []];
    $unresolvedByType = [];
    try {
        $index = graphIndex($db);
        foreach ($index['byContent'] as $key => $rels) {
            foreach ($rels as $rel) {
                if (($rel['sourceType'] . ':' . $rel['sourceId']) === $key) {
                    $type = (string) $rel['sourceType']; $edges['outgoing'][$type] = ($edges['outgoing'][$type] ?? 0) + 1;
                } else {
                    $type = (string) $rel['targetType']; $edges['incoming'][$type] = ($edges['incoming'][$type] ?? 0) + 1;
                }
            }
        }
        foreach ($index['unresolved'] as $key => $_) {
            $type = explode(':', (string) $key, 2)[0];
            $unresolvedByType[$type] = ($unresolvedByType[$type] ?? 0) + 1;
        }
    } catch (Throwable) { $relationshipAvailable = false; }
    $mediaRegistry = m2RegistryMediaOverview($db, $overviewTypes);
    $types = [];
    foreach (catalogTypes() as $type => $definition) {
        $ov = $overviewTypes[$type] ?? null;
        $cap = m2TypeCapabilities($db, $type, $user);
        $owner = $cap['owner'];
        $types[$type] = [
            'contentType' => $type, 'label' => $definition['label'], 'section' => $definition['section'],
            'source' => $definition['source'], 'total' => (int) ($ov['total'] ?? 0),
            'published' => (int) ($ov['published'] ?? 0), 'draft' => (int) ($ov['draft'] ?? 0),
            'statuses' => ['published' => (int) ($ov['published'] ?? 0), 'draft' => (int) ($ov['draft'] ?? 0)],
            'reviews' => [], 'reviewed' => (int) ($ov['reviewed'] ?? 0),
            'aliases' => $aliasCounts[$type] ?? 0, 'media' => (int) ($ov['withMedia'] ?? 0),
            'outgoing' => $relationshipAvailable ? (int) ($edges['outgoing'][$type] ?? 0) : null,
            'incoming' => $relationshipAvailable ? (int) ($edges['incoming'][$type] ?? 0) : null,
            'orphans' => null, 'orphanState' => $relationshipAvailable ? 'computed_in_list' : 'relationship_store_unavailable',
            'dependencies' => $relationshipAvailable ? (int) ($unresolvedByType[$type] ?? 0) : null,
            'relationshipState' => $relationshipAvailable ? 'available' : 'unavailable',
            'owner' => $owner, 'administrativeOwner' => $owner, 'contentEditable' => $cap['contentEditable'],
            'editabilityReason' => $cap['editabilityReason'], 'specializedAdmin' => $cap['specializedAdmin'],
            'allowedActions' => $cap['actions'], 'blockedActions' => $cap['blocked'],
            'adminSection' => $owner['admin_section'] ?? null, 'adminLabel' => $owner['admin_label'] ?? null,
            'mediaRegistry' => $mediaRegistry,
            'overview' => $ov,
        ];
    }
    $lib = library($db);
    $pubCount = (int) $db->query('SELECT COUNT(*) FROM publications')->fetchColumn();
    $lastPub = $db->query('SELECT MAX(published_at) FROM publications')->fetchColumn();
    return ['types' => $types, 'libraryRevision' => (int) $lib['revision'], 'publicationCount' => $pubCount,
        'lastPublishedAt' => $lastPub !== null ? (int) $lastPub : null, 'relationshipState' => $relationshipAvailable ? 'available' : 'unavailable',
        'mediaRegistry' => $mediaRegistry, 'sourceMatrix' => m2SourceMatrix(),
        'counts' => ['totalRecords' => (int) ($overview['total'] ?? 0), 'types' => count($types), 'aliases' => array_sum($aliasCounts)]];
}

function m2RegistryOverlayStream(PDO $db, string $type): Generator
{
    $offset = 0;
    $chunk = 500;
    while (true) {
        $q = $db->prepare('SELECT original_id, body, revision, updated_at FROM catalog_metadata WHERE content_type=? ORDER BY original_id LIMIT ? OFFSET ?');
        $q->execute([$type, $chunk, $offset]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) break;
        foreach ($rows as $row) {
            $body = json_decode((string) $row['body'], true);
            $record = catalogApplyOverlay(catalogBlankRecord($type, (string) $row['original_id']),
                ['body' => is_array($body) ? $body : [], 'revision' => (int) $row['revision'], 'updatedAt' => (int) $row['updated_at']]);
            if ($record['publicationStatus'] === null) $record['publicationStatus'] = 'draft';
            yield $record;
        }
        $offset += count($rows);
        if (count($rows) < $chunk) break;
    }
}

/** Stream records type-by-type so a limited page never materialises the whole catalog. */
function m2RegistryRecordStream(PDO $db, array $types): Generator
{
    foreach ($types as $type) {
        $definition = catalogType($type);
        if ($definition === null) continue;
        if (($definition['source'] === 'package' || !empty($definition['extensible'])) && $type !== 'ramadan_session') {
            yield from m2RegistryOverlayStream($db, $type);
        } else {
            foreach (catalogRecords($db, [$type]) as $record) yield $record;
        }
    }
}

function m2RegistryList(PDO $db, array $user, array $filters = [], int $limit = 50, int $offset = 0): array
{
    m2RequireEnabled();
    $limit = max(1, min(50, $limit));
    $offset = max(0, $offset);
    $filters = m2RegistryFilterClean($filters);
    $q = (string) ($filters['q'] ?? '');
    $type = (string) ($filters['type'] ?? '');
    $status = (string) ($filters['status'] ?? '');
    $review = (string) ($filters['review'] ?? '');
    $orphanOnly = !empty($filters['orphan']);
    $queue = ($filters['queue'] ?? '') === 'review';
    $media = (string) ($filters['media'] ?? '');
    $language = (string) ($filters['language'] ?? '');
    $section = (string) ($filters['section'] ?? '');
    catalogTables($db);
    $relationshipAvailable = true;
    $index = ['byContent' => [], 'unresolved' => []];
    try { $index = graphIndex($db); } catch (Throwable) { $relationshipAvailable = false; }
    if ($orphanOnly && !$relationshipAvailable) {
        return ['items' => [], 'total' => 0, 'shown' => 0, 'hasMore' => false, 'offset' => $offset, 'limit' => $limit,
            'filters' => $filters, 'relationshipState' => 'unavailable', 'orphanFilterRefused' => true];
    }
    $types = $type !== '' && catalogType($type) !== null ? [$type] : array_keys(catalogTypes());
    $catalogFilters = [];
    if ($status !== '') $catalogFilters['publicationStatus'] = $status;
    if ($review !== '') $catalogFilters['scientificReviewStatus'] = $review;
    if ($media !== '') $catalogFilters['media'] = $media;
    if ($language !== '') $catalogFilters['language'] = $language;
    if ($section !== '') $catalogFilters['sectionId'] = $section;
    if ($q !== '') $catalogFilters['query'] = $q;
    $pageRecords = [];
    $seenIndex = 0;
    $hasMore = false;
    $capCache = [];
    foreach (m2RegistryRecordStream($db, $types) as $record) {
        if ($catalogFilters !== [] && !catalogMatches($record, $catalogFilters)) continue;
        $key = $record['contentType'] . ':' . $record['originalId'];
        if ($queue && !in_array((string) ($record['scientificReviewStatus'] ?? 'not_reviewed'), ['not_reviewed','pending','in_review','changes_requested'], true)) continue;
        if ($orphanOnly) {
            $rels = $index['byContent'][$key] ?? [];
            if ($rels !== []) continue;
        }
        if ($seenIndex < $offset) { $seenIndex++; continue; }
        if (count($pageRecords) >= $limit) { $hasMore = true; break; }
        $pageRecords[] = $record;
        $seenIndex++;
    }
    $keys = [];
    foreach ($pageRecords as $record) $keys[] = $record['contentType'] . ':' . $record['originalId'];
    $aliases = m2RegistryAliasesForKeys($db, $keys);
    $items = [];
    foreach ($pageRecords as $record) {
        $typeName = (string) $record['contentType'];
        $key = $typeName . ':' . $record['originalId'];
        $summary = catalogSummary($record);
        if (!isset($capCache[$typeName])) $capCache[$typeName] = m2TypeCapabilities($db, $typeName, $user);
        $cap = $capCache[$typeName];
        if ($relationshipAvailable) {
            $rels = $index['byContent'][$key] ?? [];
            $outgoing = 0; $incoming = 0;
            foreach ($rels as $rel) {
                if (($rel['sourceType'] . ':' . $rel['sourceId']) === $key) $outgoing++; else $incoming++;
            }
            $relation = ['outgoing' => $outgoing, 'incoming' => $incoming, 'orphan' => $rels === [],
                'relationshipState' => 'available', 'unresolved' => isset($index['unresolved'][$key])];
        } else {
            // Distinguish "no relationships" (true orphan) from an unavailable relationship store.
            $relation = ['outgoing' => null, 'incoming' => null, 'orphan' => null,
                'relationshipState' => 'unavailable', 'unresolved' => null];
        }
        $mediaRefs = [
            'available' => true,
            'summary' => $summary['mediaSummary'] ?? null,
            'availableMedia' => $record['availableMedia'] ?? [],
            'coverImage' => is_string($record['coverImage'] ?? null) && $record['coverImage'] !== '' ? $record['coverImage'] : null,
            'hasMedia' => ($record['availableMedia'] ?? []) !== [] || !empty($record['mediaDetails']) || (is_string($record['coverImage'] ?? null) && $record['coverImage'] !== ''),
        ];
        $items[] = $summary + $relation + [
            'aliases' => array_values(array_unique(array_column($aliases[$key] ?? [], 'alias'))),
            'owner' => $cap['owner'], 'administrativeOwner' => $cap['administrativeOwner'],
            'contentEditable' => $cap['contentEditable'], 'editabilityReason' => $cap['editabilityReason'],
            'specializedAdmin' => $cap['specializedAdmin'], 'adminSection' => $cap['owner']['admin_section'] ?? null,
            'actions' => $cap['actions'], 'blockedActions' => $cap['blocked'],
            'mediaReferences' => $mediaRefs,
        ];
    }
    return ['items' => $items, 'total' => $hasMore ? null : $offset + count($items), 'shown' => count($items),
        'hasMore' => $hasMore, 'offset' => $offset, 'limit' => $limit, 'filters' => $filters,
        'relationshipState' => $relationshipAvailable ? 'available' : 'unavailable'];
}

/* -------------------------------------------------------------------------
 * Action dispatcher for index.php (POST)
 * ---------------------------------------------------------------------- */

function m2AdminAction(PDO $db, array $user, string $section, string $action): array
{
    m2RequireProtected();
    $sectionMap = [
        'm2_theme_' => 'design_studio', 'm2_layout_' => 'library_sections', 'm2_workspace_' => 'workspace',
        'm2_bulk_' => 'bulk_center', 'm2_recycle_' => 'recycle_bin', 'm2_rights_' => 'bulk_center',
        'm2_registry_' => 'cms_registry',
    ];
    $expected = null;
    foreach ($sectionMap as $prefix => $allowedSection) if (str_starts_with($action, $prefix)) { $expected = $allowedSection; break; }
    if ($expected === null || $section !== $expected) throw new InvalidArgumentException('إجراء M2 من القسم الخطأ.');
    if ($action === 'm2_theme_create') {
        $res = m2ThemeCreate($db, $user, field('name_ar'), field('name_en'), field('base_profile'), integer(field('radius'), 4, 32), integer(field('text_scale'), 90, 125));
        return ['notice' => m2L('أُنشئ ثيم مسودة جديد دون تفعيل أو نشر.', 'New theme draft created without activation or publishing.'), 'query' => ['theme' => $res['id']]];
    }
    if ($action === 'm2_theme_update') {
        $input = ['nameAr' => field('name_ar'), 'nameEn' => field('name_en'), 'baseProfile' => field('base_profile'),
            'radius' => integer(field('radius'), 4, 32), 'textScale' => integer(field('text_scale'), 90, 125)];
        foreach (['tagline_ar' => 'taglineAr', 'tagline_en' => 'taglineEn'] as $postKey => $inputKey) {
            if (array_key_exists($postKey, $_POST)) $input[$inputKey] = is_string($_POST[$postKey]) ? trim($_POST[$postKey]) : $_POST[$postKey];
        }
        if (array_key_exists('icon_source', $_POST)) $input['iconSource'] = $_POST['icon_source'];
        if (isset($_POST['assets']) && is_array($_POST['assets'])) {
            $assetsInput = [];
            foreach (['icon-master.svg','icon-monochrome.svg','wordmark-ar.svg','wordmark-en.svg'] as $assetKey) {
                if (!isset($_POST['assets'][$assetKey]) || !is_array($_POST['assets'][$assetKey])) continue;
                $rowInput = [];
                foreach (['role','mode','locale'] as $metaKey) {
                    if (array_key_exists($metaKey, $_POST['assets'][$assetKey])) $rowInput[$metaKey] = $_POST['assets'][$assetKey][$metaKey];
                }
                if ($rowInput !== []) $assetsInput[$assetKey] = $rowInput;
            }
            if ($assetsInput !== []) $input['assets'] = $assetsInput;
        }
        $palette = $_POST['palette'] ?? null;
        if (is_array($palette) && $palette !== []) $input['palette'] = $palette;
        $res = m2ThemeUpdate($db, $user, field('theme_id'), $input, integer(field('revision'), 1, PHP_INT_MAX), field('reason'));
        return ['notice' => m2L('حُفظ تعديل الثيم كمسودة (إصدار ' . $res['revision'] . '). لا تفعيل تلقائي.', 'Theme draft changes saved (revision ' . $res['revision'] . '). No automatic activation.'), 'query' => ['theme' => $res['id']]];
    }
    if ($action === 'm2_theme_recover') {
        if (field('confirm') !== 'yes') throw new InvalidArgumentException(m2L('أكد استعادة المسودة التالفة من اللقطة المجمّعة.', 'Confirm recovering the damaged draft from the compiled snapshot.'));
        $res = m2ThemeRecover($db, $user, field('theme_id'));
        return ['notice' => m2L('استُعيد الثيم التالف كمسودة من اللقطة المجمّعة دون تفعيل.', 'Damaged theme recovered as a draft from the compiled snapshot without activation.'), 'query' => ['theme' => $res['id']]];
    }
    if ($action === 'm2_theme_restore_revision') {
        if (field('confirm') !== 'yes') throw new InvalidArgumentException(m2L('أكد استعادة المراجعة المطلوبة كمسودة جديدة.', 'Confirm restoring the requested revision as a new draft.'));
        $res = m2ThemeRestoreRevision($db, $user, field('theme_id'), integer(field('target_revision'), 1, M2_THEME_REVISION_LIMIT),
            integer(field('revision'), 1, PHP_INT_MAX), field('reason'));
        return ['notice' => m2L('استُعيدت المراجعة v' . $res['restoredFrom'] . ' كمسودة جديدة (إصدار ' . $res['revision'] . '). لا تفعيل تلقائي.', 'Revision v' . $res['restoredFrom'] . ' restored as a new draft (revision ' . $res['revision'] . '). No automatic activation.'), 'query' => ['theme' => $res['id']]];
    }
    if ($action === 'm2_theme_reset') {
        $scope = field('scope');
        $profile = field('profile');
        $confirmed = field('confirm') === 'yes';
        $res = m2ThemeReset($db, $user, field('theme_id'), integer(field('revision'), 1, PHP_INT_MAX), $scope, $profile, $confirmed, field('reason'));
        return ['notice' => !empty($res['unchanged'])
            ? m2L('القيم المطلوبة مطابقة بالفعل للقيم المدعومة؛ لم تُنشأ مراجعة جديدة.', 'Requested values already match supported defaults; no new revision was created.')
            : m2L('أُعيد ضبط القيم المدعومة المحددة (' . $scope . ') كمسودة جديدة (إصدار ' . $res['revision'] . '). لا تفعيل تلقائي.', 'Selected supported values (' . $scope . ') reset as a new draft (revision ' . $res['revision'] . '). No automatic activation.'), 'query' => ['theme' => $res['id']]];
    }
    if ($action === 'm2_theme_duplicate') {
        $res = m2ThemeDuplicate($db, $user, field('theme_id'), field('name_ar'), field('name_en'));
        return ['notice' => m2L('نُسخ الثيم كمسودة جديدة.', 'Theme duplicated as a new draft.'), 'query' => ['theme' => $res['id']]];
    }
    if (in_array($action, ['m2_theme_archive','m2_theme_delete','m2_theme_restore'], true)) {
        $status = match ($action) { 'm2_theme_archive' => 'archived', 'm2_theme_delete' => 'deleted', default => 'draft' };
        $res = m2ThemeSetLifecycle($db, $user, field('theme_id'), $status);
        return ['notice' => match ($status) { 'archived' => m2L('أُرشف الثيم.', 'Theme archived.'), 'deleted' => m2L('حُذف الثيم حذفًا ناعمًا.', 'Theme soft-deleted.'), default => m2L('استُعيد الثيم كمسودة.', 'Theme restored as a draft.') }, 'query' => ['theme' => $res['id']]];
    }
    if ($action === 'm2_theme_import_preview') {
        $raw = (string) ($_POST['theme_json'] ?? '');
        $doc = m2ThemeImportValidate($raw);
        return ['stay' => true, 'data' => ['import_preview' => ['name' => $doc['name'], 'baseProfile' => $doc['baseProfile'], 'digest' => hash('sha256', encode($doc)), 'raw' => $raw,
            'rights' => $doc['rights'], 'untrustedApprovalsIgnored' => true, 'effectiveApprovals' => m2DesignDefaults()['approvals'],
            'untrustedProvenanceIgnored' => true]]];
    }
    if ($action === 'm2_theme_import') {
        if (field('confirm') !== 'yes') throw new InvalidArgumentException(m2L('أكد حفظ الثيم المستورد كمسودة أولًا.', 'Confirm saving the imported theme as a draft first.'));
        $res = m2ThemeImport($db, $user, (string) ($_POST['theme_json'] ?? ''));
        return ['notice' => m2L('استُورد الثيم كمسودة جديدة دون تفعيل، مع تجاهل الموافقات/المصدر غير الموثوقين.', 'Theme imported as a new draft without activation; untrusted approvals/provenance ignored.'), 'query' => ['theme' => $res['id']]];
    }
    if ($action === 'm2_workspace_autosave') {
        $input = m2WorkspacePostInput();
        $draftId = field('draft_id');
        if ($draftId === '') $draftId = M2_RECOVERY_LEGACY_DRAFT;
        $generation = field('client_generation') === '' ? 0 : integer(field('client_generation'), 0, intdiv(PHP_INT_MAX, 1000));
        $res = m2WorkspaceAutosave($db, $user, field('id'), $input, integer(field('revision'), 1, PHP_INT_MAX), field('base_hash'), $draftId, $generation);
        return ['json' => ['ok' => true, 'saved_at' => $res['saved_at'], 'stale' => $res['stale'],
            'draft_id' => $res['draft_id'], 'client_generation' => $res['client_generation'],
            'server_generation' => $res['server_generation'], 'superseded' => $res['superseded']]];
    }
    if ($action === 'm2_workspace_save') {
        $input = m2WorkspacePostInput();
        $draftId = field('draft_id');
        $draftId = $draftId === '' ? null : $draftId;
        $res = m2WorkspaceSave($db, $user, field('id'), $input, integer(field('revision'), 1, PHP_INT_MAX), field('base_hash'), field('reason'), $draftId);
        if ($draftId !== null) {
            $_SESSION['m2_saved_recovery'] = ['actor' => m2Actor($user), 'record' => field('id'), 'draftId' => $draftId];
        }
        return ['notice' => m2L('حُفظ المقال في مسودة المكتبة (مراجعة المكتبة ' . $res['revision'] . '). لم يُنشر شيء.', 'Article saved to the library draft (library revision ' . $res['revision'] . '). Nothing was published.'), 'query' => ['edit' => field('id')]];
    }
    if ($action === 'm2_workspace_recovery_discard') {
        if (field('confirm') !== 'yes') throw new InvalidArgumentException(m2L('أكد تجاهل نسخة الاستعادة المحددة.', 'Confirm discarding the selected recovery copy.'));
        $res = m2WorkspaceRecoveryDiscard($db, $user, field('id'), field('draft_id'));
        return ['notice' => m2L('حُذفت نسخة الاستعادة المحددة لهذا التبويب/الجلسة.', 'Selected recovery copy for this tab/session was discarded.'), 'query' => ['edit' => field('id')]];
    }
    if ($action === 'm2_workspace_undo') {
        $res = m2WorkspaceUndo($db, $user, field('id'), integer(field('history_id'), 1, PHP_INT_MAX), integer(field('revision'), 1, PHP_INT_MAX));
        return ['notice' => m2L('أُعيدت نسخة سابقة كمسودة جديدة (مراجعة ' . $res['revision'] . '). لم يُنشر شيء.', 'Previous revision restored as a new draft (revision ' . $res['revision'] . '). Nothing was published.'), 'query' => ['edit' => field('id')]];
    }
    if ($action === 'm2_layout_preview' || $action === 'm2_layout_import') {
        $raw = (string) ($_POST['layout_json'] ?? '');
        $layout = m2DecodeLayoutJson($raw);
        $expectedRevision = integer(field('library_revision'), 1, PHP_INT_MAX);
        if ($action === 'm2_layout_preview') {
            $preview = m2SectionsPreview($db, $user, $layout, $expectedRevision);
            return ['stay' => true, 'data' => ['layout_preview' => $preview, 'layout_raw' => $raw,
                'layout_revision' => $expectedRevision]];
        }
        if (field('confirm') !== 'yes') throw new InvalidArgumentException(m2L('أكد حفظ ترتيب الأقسام في المسودة.', 'Confirm saving the section layout to the draft.'));
        $res = m2SectionsApply($db, $user, $layout, $expectedRevision);
        return ['notice' => m2L('حُفظ ترتيب الأقسام والروابط في المسودة (مراجعة ' . $res['revision'] . '). لم يُنشر شيء.', 'Section order and links saved to the draft (revision ' . $res['revision'] . '). Nothing was published.'), 'query' => []];
    }
    if ($action === 'm2_bulk_preview') {
        $mode = field('bulk_mode') ?: 'articles';
        if ($mode === 'import') {
            $raw = (string) ($_POST['bulk_json'] ?? '');
            $bundle = m2ImportBundleValidate($raw);
            $categoryPolicy = field('category_policy');
            if (!in_array($categoryPolicy, ['block','keep','update'], true)) $categoryPolicy = 'block';
            $res = m2BulkPreview($db, $user, 'article_import', $bundle['items'], [
                'chunks' => $bundle['chunks'] ?? [], 'format' => $bundle['format'] ?? 'single',
                'totalChunks' => $bundle['totalChunks'] ?? 0,
                'categories' => $bundle['categories'] ?? [], 'category_policy' => $categoryPolicy,
            ]);
        } else {
            $act = field('bulk_action');
            $actionMap = ['archive' => 'article_archive', 'category' => 'article_set_category', 'tag' => 'article_add_tag'];
            if (!isset($actionMap[$act])) throw new InvalidArgumentException('اختر عملية.');
            $keys = $_POST['selected'] ?? [];
            if (!is_array($keys) || !array_is_list($keys)) throw new InvalidArgumentException('التحديد غير صالح.');
            $options = [];
            if ($act === 'category') $options['categoryId'] = field('category_id');
            if ($act === 'tag') $options['tag'] = field('tag');
            $res = m2BulkPreview($db, $user, $actionMap[$act], $keys, $options);
        }
        return ['stay' => true, 'data' => ['bulk_preview' => $res]];
    }
    if ($action === 'm2_bulk_commit') {
        if (field('confirm') !== 'yes') throw new InvalidArgumentException(m2L('أكد تنفيذ الدفعة.', 'Confirm committing the batch.'));
        $res = m2BulkCommit($db, $user, field('job_id'), field('bulk_token'));
        return ['notice' => m2L('الدفعة: ' . $res['status'] . ' — نُفّذ ' . $res['counts']['applied'] . ' وفشل ' . $res['counts']['failed'] . '.', 'Batch: ' . $res['status'] . ' — applied ' . $res['counts']['applied'] . ', failed ' . $res['counts']['failed'] . '.'), 'query' => ['job' => $res['jobId']]];
    }
    if ($action === 'm2_bulk_retry') {
        $res = m2BulkRetry($db, $user, field('job_id'));
        return ['notice' => m2L('إعادة المحاولة: ' . $res['status'] . ' — نُفّذ ' . $res['counts']['applied'] . ' وفشل ' . $res['counts']['failed'] . '.', 'Retry: ' . $res['status'] . ' — applied ' . $res['counts']['applied'] . ', failed ' . $res['counts']['failed'] . '.'), 'query' => ['job' => $res['jobId']]];
    }
    if ($action === 'm2_rights_set') {
        $expires = field('expires_at') !== '' ? integer(field('expires_at'), 1, PHP_INT_MAX) : null;
        m2SetRights($db, $user, 'article', field('record_id'), field('rights_status'), $expires, field('note'));
        return ['notice' => m2L('حُدّثت حالة الحقوق للمقال.', 'Article rights status updated.')];
    }
    if ($action === 'm2_recycle_archive') {
        $res = m2RecycleArchive($db, $user, field('content_type'), field('record_id'), field('reason'));
        return ['notice' => m2L('نُقل العنصر إلى سلة المحذوفات في المسودة (مراجعة ' . $res['revision'] . ').', 'Item moved to the draft recycle bin (revision ' . $res['revision'] . ').'), 'query' => []];
    }
    if ($action === 'm2_recycle_restore') {
        $res = m2RecycleRestore($db, $user, integer(field('bin_id'), 1, PHP_INT_MAX), integer(field('library_revision'), 1, PHP_INT_MAX));
        return ['notice' => m2L('استُعيد العنصر إلى المسودة فقط (مراجعة ' . $res['revision'] . ').', 'Item restored to draft only (revision ' . $res['revision'] . ').'), 'query' => []];
    }
    if ($action === 'm2_recycle_purge') {
        if (field('confirm') !== 'yes') throw new InvalidArgumentException(m2L('أكد الحذف النهائي بوضوح قبل الإتلاف.', 'Explicitly confirm permanent purge before deleting.'));
        m2RecyclePurge($db, $user, integer(field('bin_id'), 1, PHP_INT_MAX), true);
        return ['notice' => m2L('حُذف العنصر نهائيًا من سلة المحذوفات بعد التحقق من عدم وجود مراجع.', 'Item permanently purged from the recycle bin after verifying no references.'), 'query' => []];
    }
    if ($action === 'm2_registry_filter_save') {
        $filters = [];
        foreach (['q','type','status','review','orphan','queue','media','language','section'] as $filterKey) {
            if (array_key_exists($filterKey, $_POST)) $filters[$filterKey] = $_POST[$filterKey];
        }
        m2RegistryFilterSave($db, $user, is_string($_POST['filter_name'] ?? null) ? $_POST['filter_name'] : '', $filters);
        return ['notice' => 'حُفظ الفلتر الحالي لهذا الحساب.', 'query' => []];
    }
    if ($action === 'm2_registry_filter_delete') {
        m2RegistryFilterDelete($db, $user, is_string($_POST['filter_name'] ?? null) ? $_POST['filter_name'] : '');
        return ['notice' => 'حُذف الفلتر المحفوظ.', 'query' => []];
    }
    throw new InvalidArgumentException('إجراء M2 غير معروف.');
}

function m2DecodeLayoutJson(string $raw): array
{
    if (strlen($raw) > M2_LAYOUT_IMPORT_MAX_BYTES) throw new InvalidArgumentException('ملف تخطيط الأقسام يتجاوز الحد الأقصى (1 MiB).');
    try { $layout = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new InvalidArgumentException('JSON تخطيط الأقسام غير صالح.'); }
    if (!is_array($layout)) throw new InvalidArgumentException('تنسيق الأقسام غير صالح.');
    if (isset($layout['sections'])) {
        $allowedWrapper = ['schemaVersion','revision','sections'];
        if (array_diff(array_keys($layout), $allowedWrapper) !== []) throw new InvalidArgumentException('حقول غلاف تخطيط الأقسام غير معروفة.');
        $layout = $layout['sections'];
    }
    if (!is_array($layout) || !array_is_list($layout)) throw new InvalidArgumentException('تنسيق الأقسام غير صالح.');
    return $layout;
}

function m2WorkspacePostInput(): array
{
    $input = [];
    foreach (['title','description','body','references'] as $pair) {
        $v = $_POST[$pair] ?? null;
        if (is_array($v)) $input[$pair] = ['ar' => (string) ($v['ar'] ?? ''), 'en' => (string) ($v['en'] ?? '')];
    }
    if (array_key_exists('tags_ar', $_POST) || array_key_exists('tags_en', $_POST)) {
        $split = static fn (mixed $v): array => is_string($v) ? array_values(array_filter(array_map('trim', preg_split('/\R/u', $v) ?: []), static fn ($x) => $x !== '')) : [];
        $input['tags'] = ['ar' => $split($_POST['tags_ar'] ?? ''), 'en' => $split($_POST['tags_en'] ?? '')];
    }
    if (array_key_exists('related_ids', $_POST)) {
        $raw = $_POST['related_ids'];
        $input['relatedIds'] = is_string($raw) ? array_values(array_filter(array_map('trim', preg_split('/[\s,،]+/u', $raw) ?: []), static fn ($x) => $x !== '')) : [];
    }
    foreach (['categoryId','source','coverImage'] as $field) {
        if (array_key_exists($field, $_POST)) $input[$field] = $_POST[$field] === '' ? null : (string) $_POST[$field];
    }
    if (array_key_exists('order', $_POST)) $input['order'] = (int) $_POST['order'];
    // An unchecked checkbox is absent from the POST; the hidden marker tells us the form was submitted.
    if (array_key_exists('featured', $_POST) || array_key_exists('featured_present', $_POST)) $input['featured'] = ($_POST['featured'] ?? '') === '1';
    return $input;
}
