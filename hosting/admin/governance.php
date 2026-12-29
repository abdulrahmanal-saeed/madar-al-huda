<?php
declare(strict_types=1);

/*
 * Who may do what, the scholarly review that fiqh needs before it is
 * published, and a log of every change.
 */

/** Sections only the owner manages. */
const OWNER_SECTIONS = ['appearance', 'app_settings', 'season_dates', 'widget_content', 'library_sections', 'reciters', 'releases', 'users', 'audit', 'reports', 'chatgpt', 'cloud', 'tafsir_journey', 'journeys', 'design_studio', 'm3_release', 'pilot', 'library_catalog', 'media_center', 'publication', 'campaigns', 'screens', 'app_look', 'site', 'notifications', 'ops_health', 'ops_recovery', 'ops_deploys', 'app_errors', 'books', 'quran_catalog', 'defaults_catalog', 'worship_catalog'];

/** Actions and the roles allowed to take them. */
const ACTION_ROLES = [
    'minbar_publish'=>['owner'],
    'minbar_save' => ['owner','reviewer','editor'],
    'minbar_import' => ['owner','reviewer','editor'],
    'minbar_source' => ['owner'],
    'minbar_approve' => ['owner','reviewer'],
    'minbar_archive' => ['owner','reviewer'],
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
    'academy_publish_preview' => ['owner'], 'academy_unpublish_preview' => ['owner'], 'academy_archive_preview' => ['owner'], 'academy_restore_preview' => ['owner'],
    'academy_item_save' => ['owner'],
    'academy_ai_preview' => ['owner', 'reviewer', 'editor'],
    'academy_ai_run' => ['owner'],
    'academy_ai_commit' => ['owner', 'reviewer', 'editor'],
    'academy_editor_save' => ['owner'],
    'academy_editor_restore' => ['owner'],
    'academy_exam_decide' => ['owner'],
    'academy_cat_save' => ['owner'],
    'academy_cat_core_save' => ['owner'],
    'academy_cat_question_add' => ['owner'],
    'academy_cat_bulk' => ['owner'],
    'academy_cat_move' => ['owner'],
    'academy_cat_link' => ['owner'],
    'academy_cat_state' => ['owner'],
    'academy_cat_copy' => ['owner'],
    'academy_cat_revision_restore' => ['owner'],
    'academy_cat_media_start' => ['owner'],
    'academy_cat_media_finish' => ['owner'],
    'academy_cat_media_detach' => ['owner'],
    'academy_cat_publish' => ['owner'],
    'academy_cat_withdraw' => ['owner'],
    'academy_cat_rollback' => ['owner'],
    'academy_curriculum_draft' => ['owner'],
    'academy_curriculum_unit_save' => ['owner'],
    'academy_curriculum_unit_remove' => ['owner'],
    'academy_curriculum_discard' => ['owner'],
    'academy_curriculum_preview' => ['owner'],
    'academy_curriculum_cancel' => ['owner'],
    'academy_curriculum_publish' => ['owner'],
    'academy_curriculum_withdraw' => ['owner'],
    'academy_assessment_passmark' => ['owner'],
    'academy_assessment_rollback' => ['owner'],
    'academy_assessment_publish' => ['owner'],
    'academy_assessment_preview' => ['owner'],
    'academy_preview_cancel' => ['owner'],
    'academy_certificate_draft' => ['owner'],
    'academy_certificate_save' => ['owner'],
    'academy_certificate_discard' => ['owner'],
    'academy_certificate_rollback' => ['owner'],
    'academy_certificate_preview' => ['owner'],
    'academy_certificate_publish' => ['owner'],
    'academy_certificate_withdraw' => ['owner'],
    'media_scan' => ['owner'], 'media_verify' => ['owner'], 'media_folder' => ['owner'], 'media_file' => ['owner'],
    'cmp_create' => ['owner'], 'cmp_copy' => ['owner'], 'cmp_remove' => ['owner'], 'cmp_save' => ['owner'], 'cmp_look' => ['owner'], 'cmp_approve_preview' => ['owner'], 'cmp_approve' => ['owner'], 'cmp_stop_preview' => ['owner'], 'cmp_stop' => ['owner'],
    'dsg_copy' => ['owner'], 'dsg_use' => ['owner'], 'dsg_archive' => ['owner'], 'dsg_restore' => ['owner'], 'dsg_colours' => ['owner'], 'dsg_theme' => ['owner'], 'dsg_style' => ['owner'], 'dsg_words' => ['owner'], 'dsg_reset' => ['owner'], 'dsg_undo' => ['owner'], 'dsg_look' => ['owner'], 'dsg_approve_preview' => ['owner'], 'dsg_approve' => ['owner'], 'dsg_stop_preview' => ['owner'], 'dsg_stop' => ['owner'],
    'scr_start' => ['owner'], 'scr_edit' => ['owner'], 'scr_move' => ['owner'], 'scr_add' => ['owner'], 'scr_save' => ['owner'], 'scr_tabs' => ['owner'], 'scr_undo' => ['owner'], 'scr_look' => ['owner'], 'scr_approve_preview' => ['owner'], 'scr_approve' => ['owner'], 'scr_stop_preview' => ['owner'], 'scr_stop' => ['owner'],
    'scr_redo' => ['owner'], 'scr_compare' => ['owner'], 'scr_view_save' => ['owner'], 'scr_view_delete' => ['owner'], 'dsg_redo' => ['owner'], 'dsg_compare' => ['owner'], 'dsg_view_save' => ['owner'], 'dsg_view_delete' => ['owner'],
    'ntf_new' => ['owner'], 'ntf_save' => ['owner'], 'ntf_template' => ['owner'], 'ntf_delete' => ['owner'], 'ntf_preview' => ['owner'], 'ntf_send' => ['owner'], 'ntf_cancel' => ['owner'], 'ntf_stop' => ['owner'], 'ntf_again' => ['owner'],
    'sup_save' => ['owner'], 'sup_note' => ['owner'], 'sup_draft' => ['owner'], 'sup_send' => ['owner'], 'sup_link' => ['owner'], 'sup_unlink' => ['owner'], 'sup_code' => ['owner'], 'sup_confirm' => ['owner'], 'sup_step' => ['owner'], 'sup_finish' => ['owner'],
    'site_page_new' => ['owner'], 'site_page_delete' => ['owner'], 'site_downloads_save' => ['owner'], 'site_page_save' => ['owner'], 'site_block_add' => ['owner'], 'site_block_save' => ['owner'], 'site_block_do' => ['owner'], 'site_menu_save' => ['owner'], 'site_identity_save' => ['owner'], 'site_help_save' => ['owner'], 'site_question_save' => ['owner'], 'site_question_do' => ['owner'], 'site_contact_save' => ['owner'], 'site_search_page' => ['owner'], 'site_search_articles' => ['owner'], 'site_search_save' => ['owner'], 'site_legal_save' => ['owner'], 'site_legal_approve' => ['owner'], 'site_restore' => ['owner'], 'site_preview' => ['owner'], 'site_publish' => ['owner'], 'site_switch_preview' => ['owner'], 'site_switch' => ['owner'], 'site_rewrite' => ['owner'],
    'ops_check' => ['owner'], 'ops_drill' => ['owner'], 'ops_deploy_check' => ['owner'], 'ops_play_save' => ['owner'], 'ops_error_done' => ['owner'], 'ops_error_open' => ['owner'],
    // The inbox is for everyone who signs in; each event is shown and acted on only by those who may open its place (opsEventSections()).
    'ops_event_read' => ['owner', 'reviewer', 'editor'], 'ops_event_ack' => ['owner', 'reviewer', 'editor'], 'ops_event_resolve' => ['owner', 'reviewer', 'editor'], 'ops_event_reopen' => ['owner', 'reviewer', 'editor'], 'ops_filter_save' => ['owner', 'reviewer', 'editor'], 'ops_filter_delete' => ['owner', 'reviewer', 'editor'], 'ops_event_assign' => ['owner'], 'ops_inbox_look' => ['owner'],
    'book_new' => ['owner'], 'book_save' => ['owner'], 'book_delete' => ['owner'], 'book_publish_preview' => ['owner'], 'book_publish' => ['owner'], 'book_withdraw_preview' => ['owner'], 'book_withdraw' => ['owner'], 'book_rollback_preview' => ['owner'], 'book_rollback' => ['owner'],
    'pub_preview' => ['owner'], 'pub_schedule' => ['owner'], 'pub_cancel' => ['owner'], 'pub_stop_preview' => ['owner'], 'pub_stop' => ['owner'], 'pub_reuse' => ['owner'],
    'media_upload_start' => ['owner'], 'media_upload_chunk' => ['owner'], 'media_upload_finish' => ['owner'], 'media_upload_cancel' => ['owner'], 'media_meta' => ['owner'], 'media_optimize' => ['owner'],
    'media_replace_preview' => ['owner'], 'media_replace_apply' => ['owner'], 'media_replace_undo' => ['owner'], 'media_hold_preview' => ['owner'], 'media_hold_apply' => ['owner'], 'media_restore' => ['owner'], 'media_links' => ['owner'],
    'lib_publish_preview' => ['owner'],
    'lib_cancel' => ['owner', 'reviewer'],
    'lib_article_draft' => ['owner'],
    'lib_article_preview' => ['owner'],
    'lib_article_apply' => ['owner'],
    'lib_story_preview' => ['owner', 'reviewer'],
    'lib_story_apply' => ['owner', 'reviewer'],
    'lib_provider_save' => ['owner'],
    'lib_provider_clear' => ['owner'],
    'qr_publish_preview' => ['owner'],
    'qr_cancel' => ['owner'],
    'qr_edition_toggle' => ['owner'],
    'qr_proposal_save' => ['owner'],
    'qr_proposal_remove' => ['owner'],
    'qr_font_save' => ['owner'],
    'qr_font_remove' => ['owner'],
    'qr_font_assign' => ['owner'],
    'qr_reciter_save' => ['owner'],
    'qr_translation_set' => ['owner'],
    'qr_translation_check' => ['owner'],
    'qr_upload_start' => ['owner'],
    'qr_upload_chunk' => ['owner'],
    'qr_upload_finish' => ['owner'],
    'qr_hosted_build' => ['owner'],
    'qr_hosted_use' => ['owner'],
    'qr_hosted_toggle' => ['owner'],
    'qr_audio_save' => ['owner'],
    'qr_health_probe' => ['owner'],
    'df_publish_preview' => ['owner'],
    'df_cancel' => ['owner'],
    'df_reading_save' => ['owner'],
    'df_memorize_save' => ['owner'],
    'df_playback_save' => ['owner'],
    'df_prayer_set' => ['owner'],
    'df_prayer_remove' => ['owner'],
    'df_qibla_save' => ['owner'], 'df_reminders_save' => ['owner'],
    'df_calendar_save' => ['owner'],
    'df_override_set' => ['owner'],
    'df_override_remove' => ['owner'],
    'df_simulate' => ['owner'],
    'ws_publish_preview' => ['owner'],
    'ws_cancel' => ['owner'],
    'ws_approve' => ['owner'],
    'ws_revoke' => ['owner'],
    'ws_move' => ['owner'],
    'ws_reorder' => ['owner'],
    'ws_hisn_restore' => ['owner'],
    'ws_zakat_save' => ['owner'],
    'ws_defaults_save' => ['owner'],
    'ws_simulate' => ['owner'],
    'jrn_control_draft' => ['owner'],
    'jrn_control_discard' => ['owner'],
    'jrn_control_apply' => ['owner'],
    'jrn_control_only_apply' => ['owner'],
    'jrn_control_restore_apply' => ['owner'],
    'jrn_control_cancel' => ['owner'],
    'jrn_control_preview' => ['owner'],
    'jrn_control_only_preview' => ['owner'],
    'jrn_control_restore_preview' => ['owner'],
    'jrn_release_preview' => ['owner'],
    'jrn_withdraw_preview' => ['owner'],
    'jrn_editor_lesson_save' => ['owner'],
    'jrn_editor_autosave' => ['owner'],
    'jrn_editor_autosave_discard' => ['owner'],
    'jrn_editor_sync_copy' => ['owner'],
    'jrn_editor_schedule' => ['owner'],
    'jrn_editor_prerequisites' => ['owner'],
    'jrn_editor_unlink' => ['owner'],
    'jrn_editor_lesson_apply' => ['owner'],
    'jrn_editor_lesson_preview' => ['owner'],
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
    'm4_publish_cancel' => ['owner', 'reviewer', 'editor'],
    'm4_screen_open' => ['owner'], 'm4_screen_view' => ['owner'], 'm4_screen_cover' => ['owner'], 'm4_screen_confirm' => ['owner'], 'm4_screen_close' => ['owner'],
    'review_selected_preview' => ['owner'],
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
    'minbar_publish'=>'نشر خطبة في التطبيق',
    'minbar_save' => 'حفظ خطبة', 'minbar_import' => 'استيراد مسودة خطبة',
    'minbar_source' => 'تعديل حالة مصدر الخطب', 'minbar_approve' => 'اعتماد خطبة',
    'minbar_archive' => 'أرشفة خطبة',
    'm4_screen_open' => 'فتح معاينة خاصة كما يراها المستخدم', 'm4_screen_view' => 'عرض شاشة في المعاينة الخاصة', 'm4_screen_cover' => 'السماح بصورة خارجية داخل المعاينة الخاصة',
    'm4_screen_confirm' => 'اعتماد شاشة في المعاينة الخاصة', 'm4_screen_close' => 'إغلاق المعاينة الخاصة وحذف نسختها',
    'm4_publish_preview' => 'معاينة إجراء يغيّر ما يراه المستخدمون (لم يُنفذ)', 'm4_publish_cancel' => 'إلغاء معاينة نشر بلا أثر',
    'review_selected' => 'قرار على العناصر المحددة في قائمة المراجعة', 'review_selected_preview' => 'معاينة نشر العناصر المحددة في قائمة المراجعة',
    'cmp_create' => 'إنشاء حملة موسمية في المسودة', 'cmp_copy' => 'نسخ حملة في المسودة', 'cmp_remove' => 'إخراج حملة من المسودة', 'cmp_save' => 'حفظ مسودة حملة', 'cmp_look' => 'تجهيز معاينة خاصة لحملة',
    'cmp_approve_preview' => 'مراجعة اعتماد حملة (لم يُنفذ)', 'cmp_approve' => 'اعتماد حملة ووصولها للمستخدمين', 'cmp_stop_preview' => 'مراجعة إيقاف حملة (لم يُنفذ)', 'cmp_stop' => 'إيقاف حملة عند المستخدمين',
    'dsg_copy' => 'نسخ ثيم إلى ثيم جديد',
    'dsg_use' => 'اختيار ثيم للمسودة',
    'dsg_archive' => 'أرشفة ثيم',
    'dsg_restore' => 'استعادة ثيم من الأرشيف',
    'dsg_colours' => 'تغيير ألوان ثيم',
    'dsg_theme' => 'حفظ مقاسات الثيم وشعاره في المسودة',
    'dsg_style' => 'حفظ شكل المكونات والحركة في المسودة',
    'dsg_words' => 'حفظ نصوص التطبيق في المسودة',
    'dsg_reset' => 'إعادة مسودة الشكل للأصل',
    'dsg_undo' => 'تراجع خطوة في مسودة الشكل',
    'dsg_look' => 'تجهيز معاينة خاصة لشكل التطبيق',
    'dsg_approve_preview' => 'مراجعة اعتماد شكل التطبيق (لم يُنفذ)',
    'dsg_approve' => 'اعتماد شكل التطبيق ووصوله للمستخدمين',
    'dsg_stop_preview' => 'مراجعة العودة للشكل الأصلي (لم يُنفذ)',
    'dsg_stop' => 'العودة للشكل الأصلي عند المستخدمين',
    'scr_start' => 'بدء ترتيب شاشة من قالب في المسودة', 'scr_edit' => 'تعديل قسم في مسودة شاشة', 'scr_move' => 'نقل قسم في مسودة شاشة', 'scr_add' => 'إضافة قسم إلى مسودة شاشة', 'scr_save' => 'حفظ قسم في مسودة شاشة', 'scr_tabs' => 'حفظ مسودة التبويبات الرئيسية',
    'scr_undo' => 'تراجع خطوة في مسودة شاشة', 'scr_look' => 'تجهيز معاينة خاصة لشاشة', 'scr_approve_preview' => 'مراجعة اعتماد ترتيب شاشة (لم يُنفذ)', 'scr_approve' => 'اعتماد ترتيب شاشة ووصوله للمستخدمين',
    'scr_redo' => 'إعادة خطوة في المسودة', 'scr_compare' => 'تجهيز مقارنة الحالي بالجديد', 'scr_view_save' => 'حفظ طريقة عرض', 'scr_view_delete' => 'حذف طريقة عرض', 'dsg_redo' => 'إعادة خطوة في المسودة', 'dsg_compare' => 'تجهيز مقارنة الحالي بالجديد', 'dsg_view_save' => 'حفظ طريقة عرض', 'dsg_view_delete' => 'حذف طريقة عرض',
    'scr_stop_preview' => 'مراجعة العودة للترتيب الأصلي (لم يُنفذ)', 'scr_stop' => 'العودة للترتيب الأصلي عند المستخدمين',
    'site_page_new' => 'إنشاء مسودة صفحة في الموقع', 'site_page_delete' => 'حذف مسودة صفحة لم تُنشر', 'site_downloads_save' => 'حفظ مسودة قنوات التحميل', 'site_page_save' => 'حفظ مسودة صفحة في الموقع', 'site_block_add' => 'إضافة قسم في مسودة الموقع', 'site_block_save' => 'حفظ قسم في مسودة الموقع', 'site_block_do' => 'ترتيب أو إخفاء قسم في مسودة الموقع', 'site_menu_save' => 'حفظ مسودة قوائم الموقع', 'site_identity_save' => 'حفظ مسودة هوية الموقع وصورها', 'site_restore' => 'إرجاع نسخة من الموقع إلى المسودة',
    'site_search_page' => 'حفظ ظهور صفحة في البحث (مسودة)', 'site_search_articles' => 'تأكيد مقالات للويب (مسودة)', 'site_search_save' => 'حفظ إعدادات البحث (مسودة)', 'site_help_save' => 'حفظ مسودة صفحة المساعدة', 'site_question_save' => 'حفظ سؤال في مسودة المساعدة', 'site_question_do' => 'ترتيب أو إخفاء أو حذف سؤال في المسودة', 'site_contact_save' => 'حفظ مسودة وسائل التواصل', 'site_legal_save' => 'حفظ مسودة نص قانوني', 'site_legal_approve' => 'اعتماد نص قانوني أو سحب نسخة منه',
    'ntf_new' => 'إنشاء مسودة إشعار أو نسخها', 'ntf_save' => 'حفظ مسودة إشعار', 'ntf_template' => 'حفظ قالب إشعار', 'ntf_delete' => 'حذف مسودة أو قالب إشعار', 'ntf_preview' => 'معاينة إشعار (لم يُرسل)', 'ntf_send' => 'اعتماد إرسال إشعار أو موعده', 'ntf_cancel' => 'إلغاء موعد إشعار أو سلسلة', 'ntf_stop' => 'إيقاف ظهور إشعار لمن لم يصله', 'ntf_again' => 'إعادة محاولة إرسال إشعار',
    'sup_save' => 'تعديل حالة بلاغ أو أولويته', 'sup_note' => 'ملاحظة داخلية على بلاغ', 'sup_draft' => 'حفظ مسودة رد على بلاغ (لم يُرسل)', 'sup_send' => 'إرسال رد لصاحب بلاغ', 'sup_link' => 'ربط بلاغ بمشكلة', 'sup_unlink' => 'فك بلاغ من مشكلة', 'sup_code' => 'إرسال رمز إثبات الملكية', 'sup_confirm' => 'تسجيل إثبات ملكية حساب', 'sup_step' => 'تسجيل خطوة في طلب خصوصية', 'sup_finish' => 'إنهاء طلب خصوصية',
    'site_preview' => 'معاينة نشر في الموقع (لم يُنفذ)', 'site_publish' => 'نشر أو سحب جزء من الموقع', 'site_switch_preview' => 'مراجعة تشغيل الموقع أو إيقافه (لم يُنفذ)', 'site_switch' => 'تشغيل الموقع أو إيقافه', 'site_rewrite' => 'إعادة كتابة ملف الموقع من المنشور',
    'ops_check' => 'فحص صحة المشروع الآن', 'ops_drill' => 'تجربة استعادة في المعمل', 'ops_deploy_check' => 'مقارنة النسخة الشغالة ببصمتها', 'ops_play_save' => 'تسجيل حالة نسخة في Play',
    'ops_event_read' => 'قراءة تنبيهات', 'ops_event_ack' => 'استلام تنبيه', 'ops_event_assign' => 'إسناد تنبيه', 'ops_event_resolve' => 'إغلاق تنبيه', 'ops_event_reopen' => 'إعادة فتح تنبيه', 'ops_filter_save' => 'حفظ فلتر في الصندوق', 'ops_filter_delete' => 'حذف فلتر من الصندوق', 'ops_inbox_look' => 'مراجعة مصادر الصندوق', 'ops_error_done' => 'إغلاق خطأ من التطبيق', 'ops_error_open' => 'إعادة فتح خطأ من التطبيق',
    'book_new' => 'كتاب جديد في المسودة', 'book_save' => 'حفظ مسودة كتاب', 'book_delete' => 'حذف مسودة كتاب لم يُنشر', 'book_publish_preview' => 'مراجعة نشر كتاب (لم يُنفذ)', 'book_publish' => 'نشر كتاب للمستخدمين',
    'book_withdraw_preview' => 'مراجعة سحب كتاب (لم يُنفذ)', 'book_withdraw' => 'سحب كتاب من المستخدمين', 'book_rollback_preview' => 'مراجعة الرجوع لنسخة كتاب (لم يُنفذ)', 'book_rollback' => 'الرجوع لنسخة سابقة من كتاب',
    'pub_preview' => 'معاينة موعد نشر', 'pub_schedule' => 'تحديد موعد نشر', 'pub_cancel' => 'إلغاء موعد نشر', 'pub_stop_preview' => 'معاينة إيقاف عنصر معروض', 'pub_stop' => 'إيقاف عنصر معروض قبل نهايته', 'pub_reuse' => 'إعادة عنصر من موعد سابق إلى المسودة',
    'media_scan' => 'فحص الوسائط', 'media_verify' => 'فحص بصمات الوسائط', 'media_folder' => 'تغيير مجلد عرض لملف', 'media_file' => 'فتح ملف من مركز الوسائط',
    'media_upload_start' => 'بدء رفع ملف لمركز الوسائط', 'media_upload_chunk' => 'رفع جزء من ملف وسائط', 'media_upload_finish' => 'إنهاء رفع ملف لمركز الوسائط', 'media_upload_cancel' => 'إلغاء رفع ملف وسائط',
    'media_meta' => 'وصف ملف وسائط', 'media_optimize' => 'صنع نسخة مضغوطة من صورة', 'media_replace_preview' => 'معاينة استبدال ملف', 'media_replace_apply' => 'استبدال ملف في المسودات', 'media_replace_undo' => 'رجوع عن استبدال ملف',
    'media_hold_preview' => 'معاينة حجز ملفات', 'media_hold_apply' => 'حجز ملفات غير مستخدمة', 'media_restore' => 'استعادة ملف من الحجر', 'media_links' => 'فحص الروابط الخارجية',
    'lib_publish_preview' => 'معاينة نشر المكتبة', 'lib_cancel' => 'إلغاء معاينة بلا أثر', 'lib_article_draft' => 'حفظ حالة مقال في المسودة', 'lib_article_preview' => 'معاينة سحب أو استعادة مقال', 'lib_article_apply' => 'سحب أو استعادة مقال بعد المعاينة',
    'lib_story_preview' => 'معاينة إخفاء أو إظهار تسجيلات القصص', 'lib_story_apply' => 'إخفاء أو إظهار تسجيلات القصص بعد المعاينة', 'lib_provider_save' => 'حفظ اختيار مزوّد الحديث في المسودة', 'lib_provider_clear' => 'إزالة اختيار مزوّد الحديث من المسودة',
    'qr_publish_preview' => 'معاينة نشر المكتبة (القرآن)', 'qr_cancel' => 'إلغاء معاينة القرآن بلا أثر', 'qr_edition_toggle' => 'إتاحة أو إيقاف طبعة مصحف في المسودة',
    'qr_proposal_save' => 'حفظ مسودة طبعة مصحف', 'qr_proposal_remove' => 'إزالة مسودة طبعة مصحف', 'qr_font_save' => 'تسجيل خط في المسودة', 'qr_font_remove' => 'إزالة خط من المسودة',
    'df_publish_preview' => 'معاينة نشر المكتبة (الإعدادات الافتراضية والتقويم)', 'df_cancel' => 'إلغاء معاينة الإعدادات الافتراضية بلا أثر', 'df_reading_save' => 'حفظ افتراضيات القراءة في المسودة', 'df_memorize_save' => 'حفظ افتراضيات التحفيظ في المسودة',
    'df_reminders_save' => 'حفظ بداية تذكيرات الجهاز في المسودة', 'df_playback_save' => 'حفظ سرعة التشغيل الافتراضية في المسودة', 'df_prayer_set' => 'حفظ إعداد صلاة إقليمي في المسودة', 'df_prayer_remove' => 'إزالة إعداد صلاة إقليمي', 'df_qibla_save' => 'حفظ إرشاد القبلة في المسودة',
    'df_calendar_save' => 'حفظ إزاحة التقويم والمناسبات المخفية في المسودة', 'df_override_set' => 'حفظ تاريخ مناسبة بعد الرؤية في المسودة', 'df_override_remove' => 'إزالة تاريخ مناسبة مخصّص', 'df_simulate' => 'محاكاة الإعدادات الافتراضية ليوم وبلد',
    'ws_publish_preview' => 'معاينة نشر المكتبة (الأذكار والأدعية والأسماء والزكاة)', 'ws_cancel' => 'إلغاء معاينة الأذكار والأسماء بلا أثر', 'ws_approve' => 'اعتماد نص ذكر أو دعاء أو اسم أو فضيلة', 'ws_revoke' => 'إلغاء اعتماد عنصر',
    'ws_move' => 'نقل عنصر في ترتيب الروتين أو الفضائل أو الحصن', 'ws_reorder' => 'إعادة ترتيب قائمة أذكار بمعرّفاتها', 'ws_hisn_restore' => 'استعادة نسخة معتمدة من موضوع حصن للمراجعة',
    'ws_zakat_save' => 'حفظ إعدادات الزكاة ومصدر السعر في المسودة', 'ws_defaults_save' => 'حفظ افتراضيات التسبيح والختمة الجديدة في المسودة', 'ws_simulate' => 'محاكاة الأذكار والزكاة والخطط على أجهزة نموذجية',
    'qr_upload_start' => 'بدء رفع ملف أصلي لمصحف', 'qr_upload_chunk' => 'جزء من ملف مصحف', 'qr_upload_finish' => 'اكتمال رفع ملف مصحف', 'qr_hosted_build' => 'بناء مصحف من ملفاته الأصلية',
    'qr_hosted_use' => 'اختيار نسخة مصحف في المسودة', 'qr_hosted_toggle' => 'إتاحة أو إيقاف مصحف مضاف في المسودة', 'qr_audio_save' => 'ترتيب مصادر الصوت في المسودة', 'qr_health_probe' => 'قياس حالة خدمات القرآن',
    'qr_font_assign' => 'ربط خط صفحات بطبعة', 'qr_reciter_save' => 'حفظ تفاصيل قارئ في المسودة', 'qr_translation_set' => 'تفعيل أو إيقاف ترجمة في المسودة', 'qr_translation_check' => 'فحص خريطة ترجمة',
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
    'academy_cat_save' => 'حفظ سجل في منشئ المناهج',
    'academy_cat_core_save' => 'حفظ أسماء وقواعد المسار الأساسي',
    'academy_cat_question_add' => 'إضافة سؤال إلى امتحان أو درس',
    'academy_cat_bulk' => 'إضافة عناوين دفعة واحدة',
    'academy_cat_move' => 'تغيير ترتيب في المنهج',
    'academy_cat_link' => 'نقل أو فك ارتباط في المنهج',
    'academy_cat_state' => 'تغيير حالة سجل في المنهج',
    'academy_cat_copy' => 'نسخ سجل في المنهج',
    'academy_cat_revision_restore' => 'استعادة نسخة سابقة من سجل',
    'academy_cat_media_start' => 'بدء رفع ملف درس جديد',
    'academy_cat_media_finish' => 'إنهاء رفع ملف درس جديد',
    'academy_cat_media_detach' => 'فك أو إعادة ملف درس جديد',
    'academy_cat_publish' => 'نشر المنهج الجديد بعد المعاينة',
    'academy_cat_withdraw' => 'سحب المنهج الجديد بعد المعاينة',
    'academy_cat_rollback' => 'الرجوع إلى نسخة منهج سابقة بعد المعاينة',
    'academy_curriculum_draft' => 'فتح مسودة المنهج', 'academy_curriculum_unit_save' => 'حفظ وحدة اختيارية في مسودة المنهج', 'academy_curriculum_unit_remove' => 'إزالة وحدة من مسودة المنهج',
    'academy_curriculum_discard' => 'إلغاء مسودة المنهج', 'academy_curriculum_preview' => 'معاينة نشر المنهج', 'academy_curriculum_cancel' => 'إلغاء معاينة المنهج',
    'academy_curriculum_publish' => 'نشر نسخة المنهج', 'academy_curriculum_withdraw' => 'سحب نسخة المنهج',
    'academy_assessment_passmark' => 'حفظ درجة نجاح كمسودة', 'academy_assessment_rollback' => 'مسودة بمحتوى مراجعة سابقة', 'academy_assessment_preview' => 'معاينة نشر إعدادات اختبار',
    'academy_assessment_publish' => 'نشر إعدادات اختبار', 'academy_preview_cancel' => 'إلغاء معاينة',
    'jrn_control_draft' => 'حفظ مسودة إعدادات رحلة', 'jrn_control_discard' => 'إلغاء مسودة إعدادات رحلة', 'jrn_control_apply' => 'تطبيق إعدادات رحلة بعد المعاينة', 'jrn_control_only_apply' => 'تفعيل رحلة وحدها بعد المعاينة', 'jrn_control_restore_apply' => 'استعادة إعدادات رحلة سابقة', 'jrn_control_cancel' => 'إلغاء معاينة رحلة', 'jrn_control_preview' => 'معاينة تطبيق إعدادات رحلة', 'jrn_control_only_preview' => 'معاينة تفعيل رحلة وحدها', 'jrn_control_restore_preview' => 'معاينة استعادة إعدادات رحلة', 'jrn_release_preview' => 'معاينة إصدار رحلة', 'jrn_withdraw_preview' => 'معاينة سحب إصدار رحلة', 'jrn_editor_lesson_save' => 'حفظ نسخة جديدة من درس رحلة', 'jrn_editor_autosave' => 'حفظ مؤقت لدرس رحلة', 'jrn_editor_autosave_discard' => 'إلغاء حفظ مؤقت لدرس', 'jrn_editor_sync_copy' => 'تحديث نسخة الدرس داخل مسودة جلسة', 'jrn_editor_schedule' => 'تعديل موعد جلسة', 'jrn_editor_prerequisites' => 'تعديل متطلبات جلسة', 'jrn_editor_unlink' => 'فك رابط داخل جلسة', 'jrn_editor_lesson_apply' => 'تنفيذ نشر/سحب/استرجاع درس رحلة', 'jrn_editor_lesson_preview' => 'معاينة نشر/سحب/استرجاع درس رحلة',
    'jrn_settings' => 'حفظ مسودة إعدادات رحلة', 'jrn_release' => 'إصدار رحلة بعد المعاينة', 'jrn_withdraw' => 'سحب إصدار رحلة بعد المعاينة',
    'academy_certificate_draft' => 'فتح مسودة قالب الشهادة', 'academy_certificate_save' => 'حفظ قالب الشهادة كمسودة', 'academy_certificate_discard' => 'إلغاء مسودة قالب الشهادة',
    'academy_certificate_rollback' => 'مسودة بصياغة قالب سابق', 'academy_certificate_preview' => 'معاينة نشر قالب الشهادة', 'academy_certificate_publish' => 'نشر قالب الشهادة', 'academy_certificate_withdraw' => 'سحب قالب الشهادة',
    'academy_publish_preview' => 'معاينة نشر محتوى الأكاديمية', 'academy_unpublish_preview' => 'معاينة إلغاء نشر محتوى الأكاديمية', 'academy_archive_preview' => 'معاينة أرشفة محتوى الأكاديمية', 'academy_restore_preview' => 'معاينة إعادة محتوى الأكاديمية من الأرشيف',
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
    if ($action === 'review_selected' || $action === 'review_selected_preview') {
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
