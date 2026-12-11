<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';

/*
 * The Ramadan journey's dates in app settings («رحلة رمضان»): empty keeps
 * the app's own calculation, a real day is published as written, and a bad
 * or reversed one is refused. Synthetic settings only.
 */
function rdCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rdSave(array $post, array $content = []): array
{
    $_POST = $post + [
        'radio_url' => '', 'prayer_verses' => '', 'link' => '', 'until' => '',
        'announcement_ar' => '', 'announcement_en' => '', 'min_app_version' => '0',
        'ramadan_start' => '', 'ramadan_show_from' => '', 'ramadan_show_until' => '',
    ];
    return changeAppSettings($content, []);
}

function rdRefused(array $post): bool
{
    try {
        rdSave($post);
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
}

// Reading: nothing set reads as three empty fields.
rdCheck(appSettings([])['ramadan'] === ['start' => '', 'show_from' => '', 'show_until' => ''], 'empty draft reads empty');
rdCheck(appSettings(['app' => ['ramadan' => ['start' => '2027-02-08', 'show_from' => 'x']]])['ramadan']['start'] === '2027-02-08', 'a saved day reads back');
rdCheck(appSettings(['app' => ['ramadan' => ['show_from' => 'x']]])['ramadan']['show_from'] === '', 'a bad saved value reads empty');

// Saving: empty fields leave no key, so the app keeps its calculation.
rdCheck(!array_key_exists('ramadan', rdSave([])['app'] ?? []), 'no dates, no key');
$saved = rdSave(['ramadan_start' => '2027-02-08', 'ramadan_show_from' => '2026-12-11']);
rdCheck($saved['app']['ramadan'] === ['start' => '2027-02-08', 'show_from' => '2026-12-11'], 'only the set days are published');
rdCheck(json_decode(json_encode($saved), true)['app']['ramadan']['start'] === '2027-02-08', 'published JSON carries the day');

// Refused: not a day, an impossible day, and a window that ends before it starts.
rdCheck(rdRefused(['ramadan_start' => '8/2/2027']), 'wrong format refused');
rdCheck(rdRefused(['ramadan_start' => '2027-02-30']), 'impossible day refused');
rdCheck(rdRefused(['ramadan_show_from' => '2027-04-01', 'ramadan_show_until' => '2027-03-01']), 'reversed window refused');

// The form posts the names the code reads.
$view = file_get_contents(__DIR__ . '/../admin/manage-view.php');
foreach (['ramadan_start', 'ramadan_show_from', 'ramadan_show_until'] as $name) {
    rdCheck(substr_count($view, 'name="' . $name . '"') === 1, "one {$name} field");
}

echo "ramadan dates: ok\n";
