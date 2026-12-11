<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';

/*
 * The owner's faith journeys switch («إظهار الرحلات الإيمانية»): shown until
 * the owner hides it, owner-only, and audited with its direction. Synthetic
 * settings only.
 */
function jswCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function jswSave(array $post, array $content = []): array
{
    $_POST = $post + [
        'radio_url' => '', 'prayer_verses' => '', 'link' => '', 'until' => '',
        'announcement_ar' => '', 'announcement_en' => '', 'min_app_version' => '0',
    ];
    return changeAppSettings($content, []);
}

// Reading: an empty draft or an old library without the key shows them.
jswCheck(array_key_exists('journeys', APP_FEATURES), 'journeys is a dashboard switch');
jswCheck(appSettings([])['features']['journeys'] === true, 'shown for an empty draft');
jswCheck(appSettings(['app' => ['features' => ['qibla' => false]]])['features']['journeys'] === true, 'shown when an older library has no key');
jswCheck(appSettings(['app' => ['features' => ['journeys' => false]]])['features']['journeys'] === false, 'false reads as hidden');

// Saving: the box decides, and the published JSON carries a real boolean.
$shown = jswSave(['journeys_present' => '1', 'feature' => ['journeys' => '1']]);
jswCheck($shown['app']['features']['journeys'] === true, 'checked box saves shown');
$hidden = jswSave(['journeys_present' => '1', 'feature' => ['qibla' => '1']], $shown);
jswCheck($hidden['app']['features']['journeys'] === false, 'cleared box saves hidden');
jswCheck($hidden['app']['features']['qibla'] === true, 'other switches keep their own boxes');
jswCheck(json_decode(json_encode($hidden), true)['app']['features']['journeys'] === false, 'published JSON says false');

// Only the owner reaches the form and may save it.
jswCheck(allowedAction(['role' => 'owner'], 'save', 'app_settings'), 'owner may save app settings');
foreach (['reviewer', 'editor', 'guest'] as $role) {
    jswCheck(!allowedAction(['role' => $role], 'save', 'app_settings'), "{$role} may not save app settings");
}

// The audit line says which way the switch went, and only when the form carried it.
$_POST = ['journeys_present' => '1', 'feature' => ['journeys' => '1']];
jswCheck(str_contains(auditDetail('save'), 'journeys=on'), 'audit records on');
$_POST = ['journeys_present' => '1'];
jswCheck(str_contains(auditDetail('save'), 'journeys=off'), 'audit records off');
$_POST = ['feature' => ['journeys' => '1']];
jswCheck(!str_contains(auditDetail('save'), 'journeys='), 'no marker, no journeys line');

// The form shows the switch once, in its own box, under the names the code reads.
$view = file_get_contents(__DIR__ . '/../admin/manage-view.php');
jswCheck(substr_count($view, 'name="feature[journeys]"') === 1, 'one journeys box');
jswCheck(str_contains($view, 'name="journeys_present" value="1"'), 'marker posted');
jswCheck(str_contains($view, "array_diff_key(APP_FEATURES, ['journeys' => true])"), 'not repeated in the general list');

echo "Journeys switch tests passed\n";
