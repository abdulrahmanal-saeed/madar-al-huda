<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-07 over real HTTP: the icon and the widget look of a campaign, only through the forms the owner sees. */
function gh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
$pemFile = tempnam(sys_get_temp_dir(), 'lok');
file_put_contents($pemFile, $pem);
register_shutdown_function(static fn () => @unlink($pemFile));
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M7=1', "MADAR_M3_SIGNING_KEY=$pemFile"] as $e) putenv($e);
$site = new M4Site('looks');
$site->enrol();
$db = $site->db();
$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); }
    unset($f);
    foreach ($values as $k => $v) $form[1][] = [$k, $v];
    return $form;
};
$feed = static function (int $schema) use ($site): ?array { $r = $site->get("feed=m3-config&channel=play&platform=android&renderer=flutter&build=9&schema=$schema"); return $site->status === 200 ? json_decode($r, true)['payload'] : null; };
$site->send('section=m3_release', $fill(M4Site::form($site->get('section=m3_release'), 'value="m3_key_register"'), ['key_id' => 'http-key-2026', 'public_pem' => (string) openssl_pkey_get_details($key)['key'], 'note' => ''])[1]);
$site->send(...M4Site::form($site->get('section=campaigns'), 'value="ramadan"'));
$id = json_decode((string) $db->query('SELECT body FROM m3_drafts ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true)['campaigns'][0]['id'];
$open = "section=campaigns&id=$id";

$page = $site->get($open);
$edit = M4Site::form($page, 'value="cmp_save"');
$names = array_column($edit[1], 1, 0);
gh(($names['look_icon'] ?? '') === 'original' && ($names['look_widgets'] ?? '') === 'original', 'the original until the owner chooses');
gh(str_contains($page, 'أيقونة التطبيق والودجات') && !str_contains($page, 'style="'), 'the lists are on the campaign page, with nothing the page rules forbid');
preg_match_all('#src="\./\?(look_art=[a-z-]+)"#', $page, $art);
gh(count($art[1]) >= 8, 'every choice has its drawing');
foreach (array_unique($art[1]) as $one) gh(str_starts_with($site->get($one), "\x89PNG") && $site->status === 200, "$one opens");
$site->get('look_art=../m3'); gh($site->status === 404, 'no other name');

$site->send(...$fill($edit, ['look_icon' => 'spring']));
gh(str_contains($site->last, 'غير موجود داخل التطبيق'), 'an icon that is not inside the app is refused, with its reason');
$site->send(...$fill($edit, ['look_icon' => 'ramadan', 'look_widgets' => 'ramadan']));
gh($site->status === 303 && $db->query('SELECT icon FROM campaign_looks')->fetchColumn() === 'ramadan', 'the choice is saved');
$site->send(...M4Site::form($site->get($open), 'value="cmp_look"'));
preg_match('/m3_preview=([a-f0-9]{48})/', $site->get($open), $m);
gh((json_decode($site->get('feed=m3-preview&token=' . $m[1]), true)['payload']['looks'][0]['icon'] ?? '') === 'ramadan', 'the private preview says what the app would be told');
$shown = $site->send(...M4Site::form($site->get($open), 'value="cmp_approve_preview"'));
gh(str_contains($shown, 'قد يحرّك اختصار التطبيق') && str_contains($shown, 'النسختان 7 و8') && $feed(3) === null, 'the review warns, and nothing went out yet');
$site->send(...M4Site::form($shown, 'value="cmp_approve"'));
gh($site->status === 303 && $feed(3)['looks'] === [['campaign' => $id, 'icon' => 'ramadan', 'widgets' => 'ramadan']], 'approved: the new app has it');
gh($feed(2)['schemaVersion'] === 2 && !isset($feed(2)['looks']) && $feed(1)['schemaVersion'] === 1, 'versions 8 and 6 get their own');
gh(preg_match('/ومعه حملات للنسخ الجديدة: (\\d+) \\+ (\\d+)/u', $site->get('section=m3_release'), $m) === 1 && [(int) $m[1], (int) $m[2]] === [$feed(2)['generation'], $feed(3)['generation']], 'the release page shows the three as one');
$stop = $site->send(...M4Site::form($site->get($open), 'value="cmp_stop_preview"'));
gh(str_contains($stop, 'أول فتح للتطبيق بإنترنت'), 'a stop says when it reaches a phone');
$site->send(...M4Site::form($stop, 'value="cmp_stop"'));
gh(!isset($feed(3)['looks']), 'stopped: the original for everyone');

$db->exec("UPDATE users SET role = 'editor'");
$site->get('look_art=icon-eid'); gh($site->status === 404, 'only the owner opens the drawings');
gh($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
echo "season_looks_http_test passed\n";
