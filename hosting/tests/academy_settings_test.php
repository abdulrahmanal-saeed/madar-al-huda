<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';

/*
 * The owner's Academy switch («تشغيل الأكاديمية»): off unless a literal true,
 * owner-only, kept apart from the hide-only feature switches, and audited with
 * its direction. Synthetic settings only.
 */
function acaCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function acaSave(array $post, array $content = []): array
{
    $_POST = $post + [
        'radio_url' => '', 'prayer_verses' => '', 'link' => '', 'until' => '',
        'announcement_ar' => '', 'announcement_en' => '', 'min_app_version' => '0',
    ];
    return changeAppSettings($content, []);
}

// Reading: absent, false and every non-boolean value show as off.
acaCheck(appSettings([])['academy'] === false, 'off for an empty draft');
acaCheck(appSettings(['app' => ['features' => ['academy' => true]]])['academy'] === true, 'true reads as on');
foreach ([false, 'true', 1, 'yes', [], null] as $index => $value) {
    acaCheck(appSettings(['app' => ['features' => ['academy' => $value]]])['academy'] === false, "non-true value {$index} reads as off");
}
acaCheck(!array_key_exists('academy', APP_FEATURES), 'the Academy is not a hide-only switch');

// Saving: only the form value "1" turns it on.
$on = acaSave(['academy_enabled' => '1']);
acaCheck($on['app']['features']['academy'] === true, 'checked box saves true');
foreach ([[], ['academy_enabled' => ''], ['academy_enabled' => 'on'], ['academy_enabled' => 'true'], ['academy_enabled' => '0']] as $index => $post) {
    $off = acaSave($post, $on);
    acaCheck($off['app']['features']['academy'] === false, "form value {$index} saves false");
}
acaCheck(json_decode(json_encode($on), true)['app']['features']['academy'] === true, 'published JSON carries a real boolean');

// Hide-only switches keep their own rules next to it.
$mixed = acaSave(['academy_enabled' => '1', 'feature' => ['qibla' => '1']]);
acaCheck($mixed['app']['features']['qibla'] === true && $mixed['app']['features']['radio'] === false, 'other switches follow their boxes');
acaCheck($mixed['app']['features']['academy'] === true, 'academy saved with them');
acaCheck(array_values(array_diff(array_keys($mixed['app']['features']), array_keys(APP_FEATURES))) === ['academy'], 'academy is the only extra key');

// The library cards are untouched by the switch.
$promo = ['enabled' => true, 'seconds' => 4];
$kept = acaSave(['academy_enabled' => '1'], ['app' => ['promo' => $promo]]);
acaCheck(($kept['app']['promo'] ?? null) === $promo, 'library cards kept');

// Only the owner reaches the form and may save it.
$owner = ['role' => 'owner'];
acaCheck(allowedAction($owner, 'save', 'app_settings'), 'owner may save app settings');
foreach (['reviewer', 'editor'] as $role) {
    acaCheck(!allowedAction(['role' => $role], 'save', 'app_settings'), "{$role} may not save app settings");
    acaCheck(!canSee(['role' => $role], 'app_settings'), "{$role} may not see app settings");
}
acaCheck(!allowedAction(['role' => 'guest'], 'save', 'app_settings'), 'unknown roles are refused');

// The audit line says which way the switch went, and only when the form carried it.
$_POST = ['academy_present' => '1', 'academy_enabled' => '1'];
acaCheck(str_contains(auditDetail('save'), 'academy=on'), 'audit records on');
$_POST = ['academy_present' => '1'];
acaCheck(str_contains(auditDetail('save'), 'academy=off'), 'audit records off');
$_POST = ['academy_present' => '1', 'academy_enabled' => 'on'];
acaCheck(str_contains(auditDetail('save'), 'academy=off'), 'audit agrees with the save rule');
$_POST = ['academy_enabled' => '1'];
acaCheck(!str_contains(auditDetail('save'), 'academy='), 'no marker, no academy line in other saves');

// The settings form posts the marker and the box under the names the code reads.
$view = file_get_contents(__DIR__ . '/../admin/manage-view.php');
acaCheck(str_contains($view, 'name="academy_present" value="1"') && str_contains($view, 'name="academy_enabled" value="1"'), 'form field names match');

echo "Academy settings tests passed\n";
