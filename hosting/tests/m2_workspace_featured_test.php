<?php
declare(strict_types=1);

// The Featured checkbox is omitted from the POST when unchecked. The workspace form
// carries a hidden marker so an unchecked box persists as false (synthetic input only).
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/governance.php';

function fcCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAILED: ' . $message);
}

$_POST = ['featured_present' => '1', 'order' => '3'];
fcCheck((m2WorkspacePostInput()['featured'] ?? null) === false, 'unchecked box becomes false');
$_POST = ['featured_present' => '1', 'featured' => '1'];
fcCheck((m2WorkspacePostInput()['featured'] ?? null) === true, 'checked box stays true');
$_POST = ['title' => ['ar' => 'x', 'en' => 'y']];
fcCheck(!array_key_exists('featured', m2WorkspacePostInput()), 'partial posts leave featured untouched');

// Pilot owner actions stay allowed when the M1 closed allowlist is enforced.
putenv('MADAR_M1=1');
require_once __DIR__ . '/../admin/m1.php';
foreach (['pilot_key_create', 'pilot_key_revoke', 'pilot_add_password', 'pilot_audio_settings', 'pilot_audio_delete'] as $action) {
    fcCheck(in_array($action, M1_OWNER_ACTIONS, true), "$action registered in the M1 allowlist");
}
echo "m2 workspace featured and M1 pilot allowlist: PASS\n";
