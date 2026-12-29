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
// The settings page has no journeys box any more: saving it keeps the choice, and the journeys page changes nothing else.
jswCheck(jswSave(['feature' => ['qibla' => '1']], $hidden)['app']['features']['journeys'] === false && jswSave([], $shown)['app']['features']['journeys'] === true, 'a save of the settings page keeps the journeys choice');
$alone = jswSave(['switch' => 'journeys', 'journeys_present' => '1', 'feature' => ['journeys' => '1']], $hidden + ['library' => ['x' => 1]]);
jswCheck($alone['app']['features'] === ['journeys' => true] + $hidden['app']['features'] || $alone['app']['features'] == array_merge($hidden['app']['features'], ['journeys' => true]), 'its own page changes the one switch');
jswCheck($alone['library'] === ['x' => 1] && array_diff_key($alone['app'], ['features' => 1]) === array_diff_key($hidden['app'], ['features' => 1]), 'and nothing beside it');
jswCheck(jswSave(['switch' => 'journeys', 'journeys_present' => '1'], $shown)['app']['features']['journeys'] === false, 'its own page hides them');
try { jswSave(['switch' => 'radio'], $shown); jswCheck(false, 'no other switch'); } catch (InvalidArgumentException) { }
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
jswCheck(!str_contains($view, 'name="feature[journeys]"') && str_contains($view, 'section=journeys'), 'the settings page sends to the journeys page');
if (!function_exists('e')) { function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } }
if (!function_exists('controls')) { function controls(string $action, int $revision = 0): void { echo $action, $revision; } }
if (!function_exists('m2L')) { function m2L(string $ar, string $en): string { return $ar; } }
foreach ([[$shown, true], [$hidden, false]] as [$draft, $checked]) {
    ob_start(); appSwitchForm($draft, 'journeys', 3); $form = ob_get_clean();
    jswCheck(substr_count($form, 'name="feature[journeys]" value="1"') === 1 && str_contains($form, 'name="journeys_present" value="1"') && str_contains($form, 'name="switch" value="journeys"'), 'one box, its marker and its name');
    jswCheck(str_contains($form, ' checked') === $checked, 'the box says what is saved');
}
jswCheck(str_contains($view, "array_diff_key(APP_FEATURES, ['journeys' => true])"), 'not repeated in the general list');

echo "Journeys switch tests passed\n";
