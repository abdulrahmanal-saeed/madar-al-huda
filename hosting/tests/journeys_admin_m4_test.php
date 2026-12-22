<?php
declare(strict_types=1);
require __DIR__ . '/journeys_editor_test.php';
require_once __DIR__ . '/../admin/governance.php';

/*
 * The M4-03 dashboard handlers and views: owner only, registered in the role table, previews write nothing but their
 * confirmation, and no screen carries a script. Placeholder words only; the database is in memory.
 */

function jm(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
function jmRejects(callable $call, string $expected): void { jeRejects($call, $expected); }

putenv('MADAR_JOURNEYS_ADMIN=1');
$ownerUser = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'denied' => []];
$editorUser = ['id' => 2, 'role' => 'editor', 'username' => 'ed', 'denied' => []];

// Every new action is registered as owner-only and has an audit label.
foreach (JRN_M4_ACTIONS as $action) {
    jm((ACTION_ROLES[$action] ?? null) === ['owner'], "$action is registered owner-only");
    jm(isset(AUDIT_ACTIONS[$action]), "$action has an audit label");
}
foreach (['jrn_settings', 'jrn_release', 'jrn_withdraw'] as $legacy) jm(isset(AUDIT_ACTIONS[$legacy]), "$legacy has an audit label");
foreach (JRN_M4_ACTIONS as $action) {
    $_POST = ['journey' => $journey];
    jmRejects(fn () => jrnAdminAction($db, $editorUser, $action), 'لمالك الموقع');
}
foreach (JRN_M4_PREVIEW_ACTIONS as $action) jm(in_array($action, JRN_M4_ACTIONS, true), "$action is a handled action");

jcRelease($db, 1, 'play', 'android', true, false);   // a real, signed release that turns journeys on: "only this journey" needs a proven switch (M4-R05)
// Apply and "only this one" cannot be reached without a preview and its token.
$_POST = ['journey' => $journey, 'owner_confirmed' => 'yes', 'token' => str_repeat('c', 48)];
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_control_apply'), 'لا توجد مسودة');
$_POST = ['journey' => $journey, 'owner_confirmed' => 'yes'];
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_control_only_apply'), 'المعاينة مفقودة');
$_POST = ['journey' => $journey, 'owner_confirmed' => 'yes', 'token' => str_repeat('b', 48)];
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_control_only_apply'), 'غير معروفة');

// A legacy-style form save is a draft; the preview shows what changes; the confirmation applies it.
$live = jrnSettings($db, $journey);
$_POST = ['journey' => $journey, 'enabled' => 'yes', 'home_visible' => '', 'home_priority' => '9', 'offline' => 'yes', 'cover' => '', 'available_from' => '', 'available_until' => '2999-01-31', 'base' => jrnControlRevision($db, $journey), 'draft_token' => ''];
$r = jrnAdminAction($db, $ownerUser, 'jrn_control_draft');
jm($r['saved'] && jrnSettings($db, $journey) === $live, 'draft saved; nothing live changed');
jm(jrnControlDraft($db, $journey)['body']['availableUntil'] === '2999-01-31', 'the window is in the draft');
$_POST = ['journey' => $journey, 'available_until' => '2999-02-30', 'enabled' => 'yes', 'home_priority' => '1', 'base' => jrnControlRevision($db, $journey), 'draft_token' => ''];
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_control_draft'), 'YYYY-MM-DD');
$_POST = ['journey' => $journey, 'draft_token' => jrnControlDraftToken(jrnControlDraft($db, $journey))];
$p = jrnAdminAction($db, $ownerUser, 'jrn_control_preview')['preview'];
jm($p['kind'] === 'control' && $p['confirmation'] !== null && jrnSettings($db, $journey) === $live, 'the preview offers a token and writes no settings');
$_POST = ['journey' => $journey, 'token' => $p['confirmation']['token']];
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_control_apply'), 'علامة التأكيد');
$_POST['owner_confirmed'] = 'yes';
$done = jrnAdminAction($db, $ownerUser, 'jrn_control_apply');
jm(jrnSettings($db, $journey)['homePriority'] === 9 && jrnSettings($db, $journey)['availableUntil'] === '2999-01-31' && jrnSettings($db, $journey)['explicit'] === true && $done['journeyId'] === $journey, 'confirmed: applied');
jm(jrnAdminNotice('jrn_control_apply', $done) !== '' && jrnAdminViewAfter('jrn_control_apply') === 'control', 'notice and tab after');

// A form that does not mention the window leaves it; "only this journey" lists what stops.
$_POST = ['journey' => $journey, 'enabled' => 'yes', 'home_visible' => 'yes', 'home_priority' => '4', 'offline' => 'yes', 'base' => jrnControlRevision($db, $journey), 'draft_token' => jrnControlDraftToken(jrnControlDraft($db, $journey))];
jrnAdminAction($db, $ownerUser, 'jrn_control_draft');
jm(jrnControlDraft($db, $journey)['body']['availableUntil'] === '2999-01-31', 'a form without window fields keeps the window');
$_POST = ['journey' => $journey, 'draft_token' => jrnControlDraftToken(jrnControlDraft($db, $journey))];
jrnAdminAction($db, $ownerUser, 'jrn_control_discard');
jm(jrnControlDraft($db, $journey) === null, 'discard removes the draft');
$only = jrnAdminAction($db, $ownerUser, 'jrn_control_only_preview')['preview'];
jm($only['simulation']['ok'] && $only['confirmation'] !== null, 'only-this-journey preview');
$_POST = ['journey' => $journey, 'token' => $only['confirmation']['token']];
jrnAdminAction($db, $ownerUser, 'jrn_control_cancel');
$_POST['owner_confirmed'] = 'yes';
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_control_only_apply'), 'أُلغيت');

// The release goes through preview + token now; the old one-step form is gone.
$_POST = ['journey' => $journey, 'expected' => (string) jrnDefinition($db, $journey)['revision'], 'owner_confirmed' => 'yes'];
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_withdraw'), 'المعاينة مفقودة');
$wp = jrnAdminAction($db, $ownerUser, 'jrn_withdraw_preview')['preview'];
jm($wp['kind'] === 'release' && $wp['mode'] === 'withdraw' && count($wp['simulation']['diff']['sessions']) >= 1, 'withdraw preview lists the sessions');
$_POST['token'] = $wp['confirmation']['token'];
jrnAdminAction($db, $ownerUser, 'jrn_withdraw');
jm(jrnCurrentRelease($db, $journey) === null, 'withdrawn through the confirmed path');
$_POST = ['journey' => $journey, 'expected' => (string) jrnDefinition($db, $journey)['revision'], 'owner_confirmed' => 'yes'];
$rp = jrnAdminAction($db, $ownerUser, 'jrn_release_preview')['preview'];
$_POST['token'] = $rp['confirmation']['token'];
jrnAdminAction($db, $ownerUser, 'jrn_release');
jm(jrnCurrentRelease($db, $journey) !== null, 'released again through the confirmed path');

// Editor handlers.
$_POST = ['journey' => $journey, 'lesson' => $lessonId, 'base_version' => '2', 'markup_en' => jeMarkup('en', 'Third opening'), 'reason' => 'dashboard edit'];
$saved = jrnAdminAction($db, $ownerUser, 'jrn_editor_lesson_save');
jm($saved['version'] === 3 && jrnAdminNotice('jrn_editor_lesson_save', $saved) !== '' && jrnM4After('jrn_editor_lesson_save', $saved)['lesson'] === $lessonId, 'a dashboard edit saves version 3');
$_POST = ['journey' => $journey, 'lesson' => $lessonId, 'base_version' => '3', 'markup_en' => str_replace('Placeholder verse words', 'Other', jeMarkup('en')), 'reason' => 'x'];
jmRejects(fn () => jrnAdminAction($db, $ownerUser, 'jrn_editor_lesson_save'), 'النص المحمي');
$_POST = ['journey' => $journey, 'lesson' => $lessonId, 'base_version' => '3', 'markup_en' => 'draft in progress'];
jrnAdminAction($db, $ownerUser, 'jrn_editor_autosave');
jm(jrnEditorAutosaveLoad($db, $lessonId)['markup']['en'] === 'draft in progress' && lessonLatestVersion($db, $lessonId)['version'] === 3, 'autosave is not a version');
$_POST = ['journey' => $journey, 'lesson' => $lessonId, 'mode' => 'publish', 'version' => '3'];
$lp = jrnAdminAction($db, $ownerUser, 'jrn_editor_lesson_preview')['preview'];
jm($lp['kind'] === 'lesson' && !$lp['simulation']['ok'], 'an unreviewed version gets no confirmation through the dashboard either');

// Views render, without scripts, and the preview is shown in place.
foreach (['control', 'explorer'] as $view) {
    foreach ([[], ['journey' => $journey], ['journey' => $journey, 'session' => 'E-01', 'q' => 'edit']] as $extra) {
        $_GET = ['view' => $view] + $extra;
        ob_start();
        jrnAdminView($db);
        $html = (string) ob_get_clean();
        jm(!str_contains($html, '<script') && str_contains($html, $view === 'control' ? 'التفعيل والظهور' : 'المستكشف'), "the $view view renders without a script");
    }
}
$_GET = ['view' => 'explorer', 'journey' => $journey, 'session' => 'E-01'];
ob_start();
jrnAdminView($db);
$html = (string) ob_get_clean();
jm(str_contains($html, 'Placeholder title ar'), 'the Arabic copy of the lesson is on the page too');
jm(str_contains($html, 'Edited opening') && str_contains($html, 'draft in progress') && str_contains($html, 'محمية') && str_contains($html, 'data-leave-warning'), 'the whole lesson text, the protected-text notice and the leave warning are on the page');
jm(!str_contains($html, 'composition notes'), 'the private composition record is not on the page');
$_GET = ['journey' => $journey];
foreach ([$p, $wp, $lp] as $preview) {
    ob_start();
    jrnAdminView($db, $preview);
    $page = (string) ob_get_clean();
    jm(str_contains($page, 'معاينة قبل التنفيذ') && !str_contains($page, '<script'), 'a preview renders in place');
}
ob_start();
jrnAdminView($db, $rp);
$page = (string) ob_get_clean();
jm(str_contains($page, 'name="token"') && str_contains($page, 'owner_confirmed'), 'a release preview offers the confirmation form');
echo "journeys admin m4: all checks passed\n";
