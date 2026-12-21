<?php
declare(strict_types=1);

/*
 * Who may do what, the scholarly review that fiqh needs before it is
 * published, and a log of every change.
 */

/** Sections only the owner manages. */
const OWNER_SECTIONS = ['appearance', 'app_settings', 'widget_content', 'library_sections', 'reciters', 'releases', 'users', 'audit', 'reports', 'chatgpt', 'cloud', 'tafsir_journey', 'journeys', 'design_studio', 'm3_release', 'pilot'];

/** Actions and the roles allowed to take them. */
const ACTION_ROLES = [
    'm1_access' => ['owner'],
    'm1_review' => ['owner','reviewer'],
    'm1_text_restore' => ['owner','reviewer','editor'],
    'fiqh_draft_save' => ['owner', 'reviewer', 'editor'],
    'fiqh_autosave' => ['owner', 'reviewer', 'editor'],
    'fiqh_metadata_save' => ['owner', 'reviewer', 'editor'],
    'fiqh_sources_bulk' => ['owner', 'reviewer', 'editor'],
    'fiqh_import_preview' => ['owner','reviewer','editor'],
    'fiqh_import_commit' => ['owner','reviewer','editor'],
    'fiqh_publish' => ['owner', 'reviewer'],
    'fiqh_publish_bulk' => ['owner', 'reviewer'],
    'fiqh_archive' => ['owner', 'reviewer'],
    'article_preview' => ['owner','reviewer','editor'],
    'article_commit' => ['owner','reviewer','editor'],
    'save' => ['owner', 'reviewer', 'editor'],
    'episode_text_save' => ['owner', 'reviewer', 'editor'],
    'delete' => ['owner', 'reviewer', 'editor'],
    'upload_story' => ['owner', 'reviewer', 'editor'],
    'drive_import' => ['owner', 'reviewer', 'editor'],
    'archive_story' => ['owner', 'reviewer'],
    'restore_story' => ['owner', 'reviewer'],
    'archive_stories' => ['owner', 'reviewer'],
    'restore_stories' => ['owner', 'reviewer'],
    'publish' => ['owner', 'reviewer'],
    'restore' => ['owner', 'reviewer'],
    'review_approve' => ['owner', 'reviewer'],
    'release_upload' => ['owner'],
    'release_publish' => ['owner'],
    'release_notify' => ['owner'],
    'release_withdraw' => ['owner'],
    'release_required' => ['owner'],
    'release_play_minimum' => ['owner'],
    'user_add' => ['owner'],
    'user_role' => ['owner'],
    'user_disable' => ['owner'],
    'user_enable' => ['owner'],
    'user_reset' => ['owner'],
    'password_change' => ['owner', 'reviewer', 'editor'],
    'totp_enable' => ['owner', 'reviewer', 'editor'],
    'totp_disable' => ['owner', 'reviewer', 'editor'],
    'logout' => ['owner', 'reviewer', 'editor'],
    'report_settings' => ['owner'],
    'report_done' => ['owner'],
    'report_open' => ['owner'],
    'report_delete' => ['owner'],
    'agent_key_create' => ['owner'],
    'agent_key_limits' => ['owner'],
    'agent_key_revoke' => ['owner'],
    'agent_publish_approve' => ['owner'],
    'agent_publish_reject' => ['owner'],
    'agent_publish_mode' => ['owner'],
    'hadith_save' => ['owner', 'reviewer', 'editor'],
    'hadith_release_preview' => ['owner', 'reviewer'],
    'hadith_release_commit' => ['owner', 'reviewer'],
    'hadith_save_form' => ['owner', 'reviewer', 'editor'],
    'hadith_import_preview' => ['owner', 'reviewer', 'editor'],
    'hadith_import_commit' => ['owner', 'reviewer', 'editor'],
    'hadith_rollback' => ['owner', 'reviewer'],
    'hadith_source_save' => ['owner', 'reviewer'],
    'hadith_package_build' => ['owner', 'reviewer'],
    'academy_import_preview' => ['owner', 'reviewer', 'editor'],
    'academy_import_commit' => ['owner', 'reviewer', 'editor'],
    'academy_media_start' => ['owner', 'reviewer', 'editor'],
    'academy_media_chunk' => ['owner', 'reviewer', 'editor'],
    'academy_media_finish' => ['owner', 'reviewer', 'editor'],
    'academy_media_scan' => ['owner', 'reviewer', 'editor'],
    'academy_media_dismiss' => ['owner', 'reviewer', 'editor'],
    'academy_relation_set' => ['owner', 'reviewer', 'editor'],
    'academy_publish' => ['owner'],
    'academy_withdraw' => ['owner'],
    'academy_unpublish' => ['owner'],
    'academy_archive' => ['owner'],
    'academy_restore' => ['owner'],
    'academy_item_save' => ['owner'],
    'academy_ai_preview' => ['owner', 'reviewer', 'editor'],
    'academy_ai_run' => ['owner'],
    'academy_ai_commit' => ['owner', 'reviewer', 'editor'],
    'academy_editor_save' => ['owner'],
    'academy_editor_restore' => ['owner'],
    'academy_exam_decide' => ['owner'],
    'academy_grant_create' => ['owner'],
    'academy_grant_revoke' => ['owner'],
    'academy_drive_scan' => ['owner', 'reviewer', 'editor'],
    'academy_drive_rescan' => ['owner', 'reviewer', 'editor'],
    'academy_drive_reclassify' => ['owner', 'reviewer', 'editor'],
    'academy_drive_preview' => ['owner', 'reviewer', 'editor'],
    'academy_drive_commit' => ['owner', 'reviewer', 'editor'],
    'academy_job_step' => ['owner', 'reviewer', 'editor'],
    'academy_job_pause' => ['owner', 'reviewer', 'editor'],
    'academy_job_resume' => ['owner', 'reviewer', 'editor'],
    'academy_job_retry' => ['owner', 'reviewer', 'editor'],
    'academy_media_drive' => ['owner', 'reviewer', 'editor'],
    'academy_media_select' => ['owner', 'reviewer'],
    'academy_exam_import' => ['owner', 'reviewer'],
    'catalog_metadata_save' => ['owner', 'reviewer', 'editor'],
    'relationship_draft_save' => ['owner', 'reviewer', 'editor'],
    'relationship_archive' => ['owner', 'reviewer', 'editor'],
    'relationship_review' => ['owner', 'reviewer'],
    'relationship_bulk_publish' => ['owner'],
    'review_selected' => ['owner'],
    'topics_upsert' => ['owner', 'reviewer', 'editor'],
    'topics_review' => ['owner', 'reviewer'],
    'catalog_import_preview_dashboard' => ['owner', 'reviewer', 'editor'],
    'catalog_import_commit' => ['owner', 'reviewer', 'editor'],
    'catalog_unresolved_set' => ['owner', 'reviewer', 'editor'],
    'catalog_import_rollback' => ['owner', 'reviewer'],
    'relationship_queue_broken' => ['owner', 'reviewer', 'editor'],
    'cloud_save_config' => ['owner'],
    'cloud_connect' => ['owner'],
    'cloud_disconnect' => ['owner'],
    'cloud_test' => ['owner'],
    'cloud_backup_now' => ['owner'],
    'cloud_run_worker' => ['owner'],
    'cloud_scan_existing' => ['owner'],
    'cloud_set_wrap' => ['owner'],
    'tafsir_book_save' => ['owner', 'reviewer', 'editor'],
    'tafsir_book_delete' => ['owner'],
    'tafsir_upload' => ['owner', 'reviewer'],
    'tafsir_bundle' => ['owner', 'reviewer', 'editor'],
    'tafsir_review' => ['owner', 'reviewer', 'editor'],
    'tafsir_back_to_draft' => ['owner', 'reviewer'],
    'tafsir_publish' => ['owner'],
    'tafsir_unpublish' => ['owner'],
    'tafsir_version_delete' => ['owner'],
    'tafsir_rebuild' => ['owner'],
    'tafsir_edit_save' => ['owner', 'reviewer'],
    'tafsir_edit_revert' => ['owner', 'reviewer'],
    'tafsir_export' => ['owner'],
    // Read-only downloads are explicit actions under M1 so per-account denials and step-up apply.
    'fiqh_export' => ['owner', 'reviewer', 'editor'],
    'academy_errors' => ['owner', 'reviewer', 'editor'],
    'hadith_review_export' => ['owner', 'reviewer'],
    'hadith_export' => ['owner', 'reviewer', 'editor'],
    'article_export' => ['owner', 'reviewer', 'editor'],
    'report_image' => ['owner'],
    // M2 draft-only administrative workspace, registry, bulk, recycle bin and Design Studio.
    'm2_layout_import' => ['owner'],
    'm2_layout_preview' => ['owner'],
    'm2_workspace_save' => ['owner', 'reviewer', 'editor'],
    'm2_workspace_autosave' => ['owner', 'reviewer', 'editor'],
    'm2_workspace_undo' => ['owner', 'reviewer', 'editor'],
    'm2_workspace_recovery_discard' => ['owner', 'reviewer', 'editor'],
    'm2_bulk_preview' => ['owner', 'reviewer', 'editor'],
    'm2_bulk_commit' => ['owner', 'reviewer', 'editor'],
    'm2_bulk_retry' => ['owner', 'reviewer', 'editor'],
    'm2_bulk_export' => ['owner', 'reviewer', 'editor'],
    'm2_bulk_export_all' => ['owner'],
    'm2_rights_set' => ['owner'],
    'm2_registry_filter_save' => ['owner', 'reviewer', 'editor'],
    'm2_registry_filter_delete' => ['owner', 'reviewer', 'editor'],
    'm2_recycle_archive' => ['owner', 'reviewer', 'editor'],
    'm2_recycle_restore' => ['owner', 'reviewer', 'editor'],
    'm2_recycle_purge' => ['owner'],
    'm2_theme_create' => ['owner'],
    'm2_theme_update' => ['owner'],
    'm2_theme_duplicate' => ['owner'],
    'm2_theme_archive' => ['owner'],
    'm2_theme_delete' => ['owner'],
    'm2_theme_restore' => ['owner'],
    'm2_theme_import' => ['owner'],
    'm2_theme_import_preview' => ['owner'],
    'm2_theme_export' => ['owner'],
    'm2_theme_recover' => ['owner'],
    'm2_theme_restore_revision' => ['owner'],
    'm2_theme_reset' => ['owner'],
    // M3 owner-only signed configuration, private preview and activation.
    'm3_draft_save' => ['owner'],
    'm3_preview_create' => ['owner'],
    'm3_preview_view' => ['owner'],
    'm3_key_register' => ['owner'],
    'm3_key_status' => ['owner'],
    'm3_key_rotate' => ['owner'],
    'm3_pair_create' => ['owner'],
    'm3_pair_activate' => ['owner'],
    'm3_pair_deactivate' => ['owner'],
    'm3_release_create' => ['owner'],
    'm3_release_activate' => ['owner'],
    'm3_release_rollback' => ['owner'],
    'm3_release_revoke' => ['owner'],
    'm3_asset_withdraw' => ['owner'],
    'm3_home_move' => ['owner'],
    'm3_home_toggle' => ['owner'],
    'm3_home_duplicate' => ['owner'],
    'm3_home_title' => ['owner'],
    'm3_home_reset' => ['owner'],
    'm3_home_list_save' => ['owner'],
    'm3_home_enable' => ['owner'],
    'm3_home_disable' => ['owner'],
    'm3_design_tokens_save' => ['owner'],
    'm3_design_artwork_save' => ['owner'],
    'm3_design_splash_save' => ['owner'],
    'm3_features_save' => ['owner'],
    'm3_update_policy_save' => ['owner'],
    'm3_search_save' => ['owner'],
    'm3_rollout_save' => ['owner'],
    'm3_preview_revoke' => ['owner'],
];

function canSee(array $user, string $section): bool
{
    if ($user['role'] === 'owner') {
        return true;
    }
    if ($section === 'audit') {
        return $user['role'] === 'reviewer';
    }
    return !in_array($section, OWNER_SECTIONS, true);
}

function allowedAction(array $user, string $action, string $section): bool
{
    if ((str_starts_with($action, 'hadith_') || str_starts_with($action, 'academy_')) && !isset(ACTION_ROLES[$action])) return false;
    if (str_starts_with($action, 'm1_') && (!function_exists('m1Enabled') || !m1Enabled())) return false;
    if (str_starts_with($action, 'm2_') && (!function_exists('m2Enabled') || !m2Enabled())) return false;
    if (str_starts_with($action, 'm3_') && (!function_exists('m3Enabled') || !m3Enabled())) return false;
    if (function_exists('m1Enabled') && m1Enabled() && !isset(ACTION_ROLES[$action]) &&
        !in_array($action, M1_OWNER_ACTIONS, true)) return false;
    if (in_array($action, $user['denied'] ?? [], true)) return false;
    $roles = ACTION_ROLES[$action] ?? ['owner'];
    // Account actions work from any page; the rest need the page too.
    $anywhere = in_array($action, ['logout', 'password_change', 'totp_enable', 'totp_disable'], true);
    return in_array($user['role'], $roles, true) && ($anywhere || canSee($user, $section));
}

function auditTable(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS audit (
        id INTEGER PRIMARY KEY, at INTEGER NOT NULL, user TEXT NOT NULL,
        action TEXT NOT NULL, section TEXT NOT NULL, detail TEXT NOT NULL
    )');
}

function audit(PDO $db, string $user, string $action, string $section, string $detail = ''): void
{
    try {
        $db->prepare('INSERT INTO audit (at, user, action, section, detail) VALUES (?, ?, ?, ?, ?)')
            ->execute([time(), $user, $action, $section, mb_substr($detail, 0, 300)]);
    } catch (Throwable $failure) {
        // Never copy exception text (which may contain values from the query) into a log.
        error_log('Madar audit: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
    }
}

const AUDIT_ACTIONS = [
    'review_selected' => 'قرار على العناصر المحددة في قائمة المراجعة',
    'login' => 'دخول', 'logout' => 'خروج', 'save' => 'حفظ في المسودة', 'delete' => 'حذف من المسودة',
    'publish' => 'نشر', 'restore' => 'استعادة إصدار', 'review_approve' => 'اعتماد شرعي',
    'upload_story' => 'رفع تسجيل', 'drive_import' => 'نقل من Drive', 'archive_story' => 'أرشفة تسجيل',
    'restore_story' => 'استعادة تسجيل', 'archive_stories' => 'أرشفة حلقات محددة', 'restore_stories' => 'استعادة حلقات محددة', 'release_upload' => 'رفع APK', 'release_publish' => 'نشر إصدار',
    'release_notify' => 'إشعار تحديث', 'release_withdraw' => 'سحب إصدار', 'release_required' => 'تحديث إجباري', 'release_play_minimum' => 'أقل إصدار على Google Play', 'user_add' => 'إضافة مستخدم',
    'user_role' => 'تغيير دور', 'user_disable' => 'إيقاف مستخدم', 'user_enable' => 'تفعيل مستخدم',
    'user_reset' => 'إعادة تعيين كلمة مرور', 'password_change' => 'تغيير كلمة المرور',
    'totp_enable' => 'تفعيل التحقق بخطوتين', 'totp_disable' => 'إيقاف التحقق بخطوتين',
    'report_settings' => 'بريد البلاغات', 'report_done' => 'إنهاء بلاغ', 'report_open' => 'إعادة فتح بلاغ',
    'report_delete' => 'حذف بلاغ',
    'agent_key_create' => 'إنشاء رابط ChatGPT', 'agent_key_limits' => 'حدود رابط ChatGPT', 'agent_key_revoke' => 'إلغاء رابط ChatGPT',
    'agent_publish_approve' => 'موافقة على نشر من ChatGPT', 'agent_publish_reject' => 'رفض نشر من ChatGPT',
    'agent_publish_mode' => 'طريقة النشر من ChatGPT',
    'academy_import_preview' => 'معاينة استيراد الأكاديمية', 'academy_import_commit' => 'استيراد الأكاديمية كمسودات', 'academy_review' => 'مراجعة محتوى الأكاديمية',
    'academy_media_start' => 'بدء رفع وسائط الأكاديمية', 'academy_media_chunk' => 'رفع جزء من وسائط الأكاديمية', 'academy_media_finish' => 'إنهاء رفع وسائط الأكاديمية',
    'academy_media_scan' => 'استيراد وسائط الأكاديمية من مجلد التجهيز', 'academy_media_dismiss' => 'إغلاق ملف غير مطابق',
    'academy_relation_set' => 'تحديث حالة رابط في الأكاديمية',
    'academy_publish' => 'نشر محتوى الأكاديمية', 'academy_withdraw' => 'أرشفة محتوى الأكاديمية', 'academy_unpublish' => 'إلغاء نشر محتوى الأكاديمية', 'academy_archive' => 'أرشفة محتوى الأكاديمية', 'academy_restore' => 'إعادة محتوى مؤرشف إلى مسودة', 'academy_item_save' => 'تعديل محتوى الأكاديمية', 'academy_ai_preview' => 'معاينة قراءة بالذكاء الاصطناعي', 'academy_ai_run' => 'تشغيل مزوّد الذكاء الاصطناعي', 'academy_ai_commit' => 'حفظ قراءة بالذكاء الاصطناعي كمسودات', 'academy_editor_save' => 'حفظ من محرر الدروس كمسودة', 'academy_editor_restore' => 'استعادة نسخة درس كمسودة', 'academy_exam_decide' => 'قرار المالك في سؤال امتحان', 'academy_grant_create' => 'إنشاء تفويض استيراد للأكاديمية', 'academy_grant_revoke' => 'إلغاء تفويض استيراد للأكاديمية',
    'academy_drive_scan' => 'فحص مجلد Drive للأكاديمية', 'academy_drive_rescan' => 'إعادة فحص مجلد Drive', 'academy_drive_reclassify' => 'إعادة تصنيف ملفات Drive',
    'academy_drive_preview' => 'معاينة الاستيراد من Drive', 'academy_drive_commit' => 'الاستيراد من Drive كمسودات', 'academy_job_step' => 'متابعة مهمة استيراد',
    'academy_job_pause' => 'إيقاف مهمة مؤقتًا', 'academy_job_resume' => 'استئناف مهمة', 'academy_job_retry' => 'إعادة محاولة الدروس الفاشلة',
    'academy_media_drive' => 'استيراد وسائط من Drive', 'academy_media_select' => 'اختيار النسخة النشطة من الوسائط', 'academy_exam_import' => 'استيراد نموذج امتحان كمسودة',
    'hadith_save' => 'حفظ مسودة حديث', 'hadith_save_form' => 'حفظ مسودة من النموذج', 'hadith_source_save' => 'حفظ مصدر حديث', 'hadith_submit' => 'إرسال حديث للمراجعة',
    'hadith_approve' => 'اعتماد حديث', 'hadith_reject' => 'رفض حديث', 'hadith_publish' => 'نشر حديث', 'hadith_archive' => 'سحب حديث من النشر',
    'hadith_bulk_submit' => 'إرسال جماعي للمراجعة', 'hadith_bulk_approve' => 'اعتماد جماعي', 'hadith_bulk_publish' => 'نشر جماعي',
    'hadith_release_preview' => 'معاينة نشر أو سحب أحاديث', 'hadith_release_commit' => 'تنفيذ نشر أو سحب أحاديث',
    'hadith_rollback' => 'استعادة إصدار حديث', 'hadith_import_preview' => 'معاينة استيراد أحاديث',
    'hadith_import_commit' => 'استيراد أحاديث كمسودات', 'hadith_package_build' => 'بناء حزم الأحاديث',
    'hadith_review_save' => 'حفظ مراجعة تحريرية', 'hadith_review_submit' => 'إرسال مراجعة تحريرية للمراجعة', 'hadith_review_approve' => 'اعتماد مراجعة تحريرية',
    'hadith_review_changes' => 'طلب تعديل مراجعة تحريرية', 'hadith_review_reject' => 'رفض مراجعة تحريرية', 'hadith_review_resolve' => 'إنهاء معالجة مراجعة تحريرية',
    'hadith_review_reopen' => 'إعادة فتح مراجعة تحريرية', 'hadith_review_batch_preview' => 'معاينة قرارات مراجعات تحريرية', 'hadith_review_batch_commit' => 'تسجيل قرارات مراجعات تحريرية',
    'hadith_workspace_commit' => 'اعتماد إصدارات تحريرية', 'hadith_workspace_enroll' => 'تفعيل مسار اعتماد الكتاب',
    'hadith_workspace_policy' => 'تعديل متطلبات اكتمال الكتاب', 'hadith_workspace_exception' => 'تسجيل استثناء من متطلبات الاكتمال',
    'tafsir_book_save' => 'حفظ بيان تفسير', 'tafsir_book_delete' => 'حذف تفسير',
    'tafsir_upload' => 'رفع إصدار تفسير', 'tafsir_bundle' => 'استيراد جماعي للتفاسير', 'tafsir_review' => 'اعتماد إصدار تفسير للمراجعة',    'tafsir_back_to_draft' => 'إرجاع إصدار تفسير إلى المسودة', 'tafsir_publish' => 'نشر إصدار تفسير',
    'tafsir_unpublish' => 'إيقاف نشر تفسير', 'tafsir_version_delete' => 'حذف إصدار تفسير',
    'tafsir_rebuild' => 'إعادة بناء ملفات التفاسير', 'tafsir_edit_save' => 'تعديل نص تفسير آية',
    'tafsir_edit_revert' => 'إعادة النص الأصلي لتفسير آية', 'tafsir_export' => 'تصدير نسخة التفاسير',
];

/** What the audit line says about a request, without secrets. */
function auditDetail(string $action): string
{
    $parts = [];
    $keys = ['original', 'story', 'group', 'reader', 'file', 'name', 'link', 'item', 'channel', 'code', 'username', 'role'];
    if ($action === 'review_selected') {
        $keys = ['kind', 'decision', 'journey'];
        $parts[] = 'selected=' . count((array) ($_POST['picked'] ?? []));
    }
    if (str_starts_with($action, 'hadith_')) $keys = ['kind', 'id', 'revision', 'to_revision'];
    foreach ($keys as $key) {
        $value = $_POST[$key] ?? null;
        if (is_string($value) && $value !== '' && !in_array($action, ['login', 'password_change', 'totp_enable', 'totp_disable'], true)) {
            $parts[] = "$key=" . mb_substr($value, 0, 80);
        }
    }
    // The Academy switch is a release decision, so every save of its form says which way it went.
    if (($_POST['academy_present'] ?? '') === '1') {
        $parts[] = 'academy=' . (($_POST['academy_enabled'] ?? '') === '1' ? 'on' : 'off');
    }
    // So is the faith journeys switch: the log says whether they were shown or hidden.
    if (($_POST['journeys_present'] ?? '') === '1') {
        $parts[] = 'journeys=' . (isset($_POST['feature']['journeys']) ? 'on' : 'off');
    }
    foreach (['selected', 'episodes'] as $name) {
        if (is_array($_POST[$name] ?? null) && $_POST[$name] !== []) $parts[] = $name . '=' . count($_POST[$name]);
    }
    if ($action === 'upload_story' && is_string($_FILES['recording']['name'] ?? null)) {
        $parts[] = 'file=' . $_FILES['recording']['name'];
    }
    return implode(' · ', $parts);
}

/** The hash a scholarly approval is bound to: the item without its review. */
function reviewHash(array $item): string
{
    unset($item['review']);
    return hash('sha256', encode($item));
}

function reviewCurrent(array $item): bool
{
    return is_array($item['review'] ?? null) && ($item['review']['hash'] ?? '') === reviewHash($item);
}

/** Fiqh items that changed after their approval, or were never approved. */
function unreviewedFiqh(array $content): array
{
    return array_values(array_filter(
        $content['library']['fiqh'] ?? [],
        fn ($item) => is_array($item) && !reviewCurrent($item),
    ));
}

function approveFiqh(array $content, array $user): array
{
    $id = field('item');
    foreach ($content['library']['fiqh'] ?? [] as $index => $item) {
        if (($item['id'] ?? null) === $id) {
            $content['library']['fiqh'][$index]['review'] = [
                'by' => $user['username'], 'at' => time(), 'hash' => reviewHash($item),
            ];
            return $content;
        }
    }
    throw new InvalidArgumentException('المسألة غير موجودة في المسودة.');
}

/** Owner actions on accounts; returns the notice. */
function changeUsers(PDO $db, array $owner, string $action): string
{
    if ($action === 'user_add') {
        $username = strtolower(field('username'));
        if (!preg_match('/\A[a-z][a-z0-9._-]{2,31}\z/', $username)) {
            throw new InvalidArgumentException('اسم المستخدم: حروف إنجليزية صغيرة وأرقام (٣ إلى ٣٢ حرفًا) يبدأ بحرف.');
        }
        $role = field('role');
        if (!isset(ROLES[$role])) {
            throw new InvalidArgumentException('اختر دورًا صالحًا.');
        }
        $password = $_POST['password'] ?? '';
        if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
            throw new InvalidArgumentException('كلمة المرور المؤقتة ١٢ حرفًا على الأقل.');
        }
        try {
            $db->prepare('INSERT INTO users (username, password, role, created) VALUES (?, ?, ?, ?)')
                ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role, time()]);
        } catch (PDOException) {
            throw new InvalidArgumentException('اسم المستخدم مستخدم بالفعل.');
        }
        return "أُضيف $username بدور " . ROLES[$role] . '. أعطه كلمة المرور المؤقتة ليغيّرها من «حسابي».';
    }
    $id = integer(field('user'), 1, PHP_INT_MAX);
    if ($id === (int) $owner['id']) {
        throw new InvalidArgumentException('لا يمكنك تغيير دور حسابك أو إيقافه من هنا.');
    }
    $target = $db->prepare('SELECT * FROM users WHERE id = ?');
    $target->execute([$id]);
    $row = $target->fetch();
    if ($row === false) {
        throw new InvalidArgumentException('المستخدم غير موجود.');
    }
    switch ($action) {
        case 'user_role':
            $role = field('role');
            if (!isset(ROLES[$role])) {
                throw new InvalidArgumentException('اختر دورًا صالحًا.');
            }
            $db->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
            return 'تغيّر دور ' . $row['username'] . ' إلى ' . ROLES[$role] . '.';
        case 'user_disable':
            $db->prepare('UPDATE users SET disabled = 1 WHERE id = ?')->execute([$id]);
            return 'أُوقف حساب ' . $row['username'] . '.';
        case 'user_enable':
            $db->prepare('UPDATE users SET disabled = 0 WHERE id = ?')->execute([$id]);
            return 'فُعّل حساب ' . $row['username'] . '.';
        case 'user_reset':
            $password = $_POST['password'] ?? '';
            if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
                throw new InvalidArgumentException('كلمة المرور المؤقتة ١٢ حرفًا على الأقل.');
            }
            // A reset also removes the lost phone's two-step setup.
            $db->prepare('UPDATE users SET password = ?, totp_secret = NULL, totp_last = 0 WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
            return 'أُعيد تعيين كلمة مرور ' . $row['username'] . ' وأُوقف تحققه بخطوتين.';
    }
    throw new InvalidArgumentException('الإجراء غير متاح.');
}
