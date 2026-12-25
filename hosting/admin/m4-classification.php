<?php
declare(strict_types=1);

/*
 * M4-09: what every dashboard action can do to readers. hosting/tests/m4_classification_test.php fails when an action is
 * registered (or routed) without a class here, so a new publish button cannot appear without deciding how it is guarded.
 *
 *   gated     goes through m1-publish-m4.php: whatever changes for readers is previewed and confirmed first
 *   bound     has its own M4-PRE preview and single-use confirmation (batches 01 to 08)
 *   contract  publishes something else than content (app builds, signed configuration, relationship repair) under its own
 *             preview, signature or confirmation
 *   draft     writes private drafts, versions, notes, reviews or files that readers cannot reach
 *   protect   stops something quickly (session, key, preview, account); never waits for a preview
 *   none      is not reader content (accounts, exports, backups, tools, settings of the dashboard)
 */
function m4ActionClasses(): array
{
    $list = [
        'gated' => 'fiqh_publish fiqh_publish_bulk fiqh_archive fiqh_metadata_save
            hadith_publish hadith_archive hadith_bulk_publish hadith_rollback hadith_package_build hadith_source_save hadith_release_commit
            hadith_workspace_commit hadith_workspace_policy hadith_workspace_exception hadith_workspace_enroll hadith_editorial_ready hadith_editorial_commit
            hadith_submit hadith_approve hadith_reject hadith_bulk_submit hadith_bulk_approve
            tafsir_publish tafsir_unpublish tafsir_rebuild tafsir_book_save relationship_bulk_publish review_selected
            academy_media_finish academy_media_select academy_relation_set news_publish academy_cat_publish academy_cat_withdraw academy_cat_rollback',
        'bound' => 'publish agent_publish_approve lib_article_apply lib_story_apply archive_story restore_story archive_stories restore_stories
            academy_publish academy_withdraw academy_unpublish academy_archive academy_restore academy_curriculum_publish academy_curriculum_withdraw
            academy_assessment_publish academy_certificate_publish academy_certificate_withdraw
            jrn_control_apply jrn_control_only_apply jrn_control_restore_apply jrn_editor_lesson_apply jrn_release jrn_withdraw
            media_replace_apply media_hold_apply pub_schedule pub_stop cmp_approve cmp_stop scr_approve scr_stop dsg_approve dsg_stop
            site_publish site_legal_approve site_switch ntf_send book_publish book_withdraw book_rollback',
        'contract' => 'release_upload release_publish release_notify release_withdraw release_required release_play_minimum
            m3_key_register m3_key_status m3_key_rotate m3_pair_create m3_pair_activate m3_pair_deactivate m3_release_create m3_release_activate
            m3_release_rollback m3_release_revoke m3_asset_withdraw news_retry ntf_again
            relationship_remediation_batch_close relationship_remediation_batch_commit relationship_remediation_batch_load relationship_remediation_batch_preview
            relationship_remediation_batch_skip relationship_remediation_close relationship_remediation_commit relationship_remediation_preview
            relationship_remediation_rollback relationship_remediation_rollback_preview',
        'draft' => 'save delete restore review_approve episode_text_save article_preview article_commit upload_story drive_import m1_review m1_text_restore
            fiqh_draft_save fiqh_autosave fiqh_sources_bulk fiqh_import_preview fiqh_import_commit
            hadith_save hadith_save_form hadith_import_preview hadith_import_commit hadith_release_preview hadith_editorial_preview hadith_workspace_preview hadith_review_batch_preview
            academy_cat_save academy_cat_core_save academy_cat_question_add academy_cat_bulk academy_cat_move academy_cat_link academy_cat_state academy_cat_copy academy_cat_revision_restore academy_cat_media_start academy_cat_media_finish academy_cat_media_detach
            academy_import_preview academy_import_commit academy_media_start academy_media_chunk academy_media_scan academy_media_dismiss
            academy_publish_preview academy_unpublish_preview academy_archive_preview academy_restore_preview academy_item_save academy_ai_preview academy_ai_run
            academy_ai_commit academy_editor_save academy_editor_restore academy_exam_decide academy_curriculum_draft academy_curriculum_unit_save
            academy_curriculum_unit_remove academy_curriculum_discard academy_curriculum_preview academy_assessment_passmark academy_assessment_rollback
            academy_assessment_preview academy_certificate_draft academy_certificate_save academy_certificate_discard academy_certificate_rollback
            academy_certificate_preview academy_drive_scan academy_drive_rescan academy_drive_reclassify academy_drive_preview academy_drive_commit
            academy_job_step academy_job_pause academy_job_resume academy_job_retry academy_media_drive academy_exam_import
            lib_publish_preview lib_article_draft lib_article_preview lib_story_preview lib_provider_save lib_provider_clear
            qr_publish_preview qr_edition_toggle qr_proposal_save qr_proposal_remove qr_font_save qr_font_remove qr_font_assign qr_reciter_save
            qr_translation_set qr_translation_check qr_upload_start qr_upload_chunk qr_upload_finish qr_hosted_build qr_hosted_use qr_hosted_toggle
            qr_audio_save qr_health_probe df_publish_preview df_reading_save df_memorize_save df_playback_save df_prayer_set df_prayer_remove
            df_qibla_save df_calendar_save df_reminders_save df_override_set df_override_remove df_simulate ws_publish_preview ws_approve ws_revoke ws_move ws_reorder
            ws_hisn_restore ws_zakat_save ws_defaults_save ws_simulate
            jrn_control_draft jrn_control_discard jrn_control_preview jrn_control_only_preview jrn_control_restore_preview jrn_release_preview
            jrn_withdraw_preview jrn_editor_lesson_save jrn_editor_autosave jrn_editor_autosave_discard jrn_editor_sync_copy jrn_editor_schedule
            jrn_editor_prerequisites jrn_editor_unlink jrn_editor_lesson_preview jrn_details jrn_import_commit jrn_import_preview jrn_import_rollback jrn_review jrn_settings jrn_move jrn_revert
            catalog_metadata_save relationship_draft_save relationship_archive relationship_review relationship_queue_broken review_selected_preview
            topics_upsert topics_review catalog_import_preview_dashboard catalog_import_commit catalog_unresolved_set catalog_import_rollback
            tafsir_book_delete tafsir_upload tafsir_bundle tafsir_review tafsir_back_to_draft tafsir_version_delete tafsir_edit_save tafsir_edit_revert
            qtj_commit qtj_preview qtj_rollback
            m2_layout_import m2_layout_preview m2_workspace_save m2_workspace_autosave m2_workspace_undo m2_workspace_recovery_discard m2_bulk_preview
            m2_bulk_commit m2_bulk_retry m2_rights_set m2_recycle_archive m2_recycle_restore m2_recycle_purge
            m2_theme_create m2_theme_update m2_theme_duplicate m2_theme_archive m2_theme_delete m2_theme_restore m2_theme_import m2_theme_import_preview
            m2_theme_recover m2_theme_restore_revision m2_theme_reset
            m3_draft_save m3_preview_create m3_preview_view m3_home_move m3_home_toggle m3_home_duplicate m3_home_title m3_home_reset m3_home_list_save
            m3_home_enable m3_home_disable m3_design_tokens_save m3_design_artwork_save m3_design_splash_save m3_features_save m3_update_policy_save
            m3_search_save m3_rollout_save m4_screen_open m4_screen_view m4_screen_cover m4_screen_confirm
            media_upload_start media_upload_chunk media_upload_finish media_upload_cancel media_meta media_optimize media_replace_preview media_replace_undo media_hold_preview media_restore
            pub_preview pub_stop_preview pub_reuse cmp_create cmp_copy cmp_remove cmp_save cmp_look cmp_approve_preview cmp_stop_preview
            scr_start scr_edit scr_move scr_add scr_save scr_tabs scr_undo scr_look scr_approve_preview scr_stop_preview
            dsg_copy dsg_use dsg_archive dsg_restore dsg_colours dsg_theme dsg_style dsg_words dsg_reset dsg_undo dsg_look dsg_approve_preview dsg_stop_preview
            site_page_new site_page_delete site_downloads_save site_page_save site_block_add site_block_save site_block_do site_menu_save site_identity_save site_help_save site_question_save site_question_do site_contact_save site_search_page site_search_articles site_search_save site_legal_save site_restore site_preview site_switch_preview ntf_new ntf_save ntf_template ntf_delete ntf_preview
            book_new book_save book_delete book_publish_preview book_withdraw_preview book_rollback_preview',
        'protect' => 'logout totp_enable totp_disable password_change user_disable agent_key_revoke agent_publish_reject academy_grant_revoke
            m4_publish_cancel m4_screen_close lib_cancel pub_cancel qr_cancel df_cancel ws_cancel academy_curriculum_cancel academy_preview_cancel jrn_control_cancel m3_preview_revoke pilot_key_revoke
            site_rewrite ntf_cancel ntf_stop',
        'none' => 'm1_access user_add user_role user_enable user_reset report_settings report_done report_open report_delete
            sup_save sup_note sup_draft sup_send sup_link sup_unlink sup_code sup_confirm sup_step sup_finish
            ops_check ops_drill ops_deploy_check ops_play_save ops_event_read ops_event_ack ops_event_assign ops_event_resolve ops_event_reopen ops_filter_save ops_filter_delete ops_inbox_look ops_error_done ops_error_open
            scr_redo scr_compare scr_view_save scr_view_delete dsg_redo dsg_compare dsg_view_save dsg_view_delete
            agent_key_create agent_key_limits agent_publish_mode academy_grant_create academy_errors
            cloud_save_config cloud_connect cloud_disconnect cloud_test cloud_backup_now cloud_run_worker cloud_scan_existing cloud_set_wrap
            tafsir_export fiqh_export hadith_review_export hadith_export article_export report_image
            media_scan media_verify media_folder media_file media_links
            m2_bulk_export m2_bulk_export_all m2_registry_filter_save m2_registry_filter_delete m2_theme_export
            pilot_key_create pilot_add_password pilot_audio_settings pilot_audio_delete',
    ];
    $out = [];
    foreach ($list as $class => $names) foreach (preg_split('/\s+/', trim($names)) as $name) {
        if (isset($out[$name])) throw new LogicException('Action classified twice: ' . $name);
        $out[$name] = $class;
    }
    return $out;
}
