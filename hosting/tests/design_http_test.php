<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M5-07 over real HTTP, only through the forms the owner sees. */
function dh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
$pemFile = tempnam(sys_get_temp_dir(), 'dsg');
file_put_contents($pemFile, $pem);
register_shutdown_function(static fn () => @unlink($pemFile));
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', "MADAR_M3_SIGNING_KEY=$pemFile"] as $e) putenv($e);
$site = new M4Site('design');
$site->enrol();
$db = $site->db();
$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); }
    unset($f);
    dh($values === [], 'every filled field is on the page: ' . implode(', ', array_keys($values)));
    return $form;
};
$body = static fn (): array => json_decode((string) $db->query('SELECT body FROM m3_drafts ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
$feed = static function (int $build, int $schema) use ($site): ?array { $r = $site->get("feed=m3-config&channel=play&platform=android&renderer=flutter&build=$build&schema=$schema"); return $site->status === 200 ? json_decode($r, true)['payload'] : null; };
$at = static fn (string $place): string => "section=app_look&place=$place";
$form = static function (string $place, string ...$needles) use ($site, $at): array { $f = M4Site::form($site->get($at($place)), ...$needles); dh($f !== null, "$place has " . implode(' + ', $needles)); return $f; };
$approve = static function (string $place) use ($site, $form, $at): void {
    $said = $site->send(...$form($place, 'value="dsg_approve_preview"')); dh(str_contains($said, 'افتح المعاينة الخاصة'), "$place: no approval before looking: {$site->status} " . mb_substr(preg_replace("/\s+/u", " ", strip_tags(preg_replace("~.*<main~s", "", $said))), 0, 900));
    $site->send(...$form($place, 'value="dsg_look"'));
    dh(preg_match('/<iframe src="[^"]*m3_preview=([a-f0-9]{48})/', $site->get($at($place)), $m) === 1, "$place: the preview is on the page");
    $site->get('feed=m3-preview&token=' . $m[1]);
    dh($site->status === 200, "$place: the app opens it");
    $confirm = M4Site::form($site->send(...$form($place, 'value="dsg_approve_preview"')), 'value="dsg_approve"');
    dh($confirm !== null, "$place: then it is offered");
    $site->send(...$confirm);
    dh($site->status === 303, "$place: approved, not {$site->status}");
    $site->send(...$confirm);
    dh($site->status !== 303, "$place: the confirmation works once");
};

$release = M4Site::form($site->get('section=m3_release'), 'value="m3_key_register"');
$site->send('section=m3_release', $fill($release, ['key_id' => 'design-key-2026', 'public_pem' => (string) openssl_pkey_get_details($key)['key'], 'note' => ''])[1]);
$page = $site->get('section=app_look');
dh($site->status === 200 && str_contains($page, 'design.css') && str_contains($page, 'ثيم التطبيق الأصلي'), 'the page opens on the app’s own theme');
dh(str_contains($site->get(''), 'href="./?section=app_look"'), 'the menu reaches it');
dh(!str_contains($page, 'style="'), 'no style in the page itself: the server forbids it');

// A theme: copy, colours, choose, sizes, approve.
$copy = M4Site::form($page, 'value="dsg_copy"');
$site->send(...$fill($copy, ['name_ar' => 'أخضر <هادئ>', 'name_en' => '']));
dh(str_contains($site->last, 'بالعربية والإنجليزية'), 'one language is refused');
$site->send(...$fill($copy, ['name_ar' => 'أخضر <هادئ>', 'name_en' => 'Calm <green>']));
dh($site->status === 303, 'copied');
$page = $site->get($at('theme'));
dh(str_contains($page, 'أخضر &lt;هادئ&gt;') && !str_contains($page, 'أخضر <هادئ>'), 'a name is shown, not run');
$site->send(...$fill($form('theme', 'value="dsg_colours"', 'name="side" value="light"'), ['primary' => '#0f6a43', 'secondary' => '#8a5a00', 'surface' => '#ffffff']));
dh($site->status === 303, 'the colours are saved');
$copyId = (string) $db->query("SELECT id FROM m3_design_pairs ORDER BY rowid DESC LIMIT 1")->fetchColumn();
$site->send(...$form('theme', 'value="dsg_use"', $copyId));
dh($body()['design']['pairId'] === $copyId, 'chosen');
$site->send(...$fill($form('theme', 'value="dsg_theme"'), ['card' => '99']));
dh($site->status !== 303 && $body()['design']['tokens']['radii']['card'] !== 99, 'a size out of its bounds is refused');
$site->send(...$fill($form('theme', 'value="dsg_theme"'), ['card' => '4', 'cards' => 'elevated']));
dh($site->status === 303 && $body()['design']['tokens']['radii']['card'] === 4 && $body()['design']['tokens']['components']['cardStyle'] === 'elevated', 'the sizes are saved');
$site->send(...$fill($form('theme', 'value="dsg_theme"'), ['cards' => 'huge']));
dh(str_contains($site->last, 'اختيار غير معروف') && $body()['design']['tokens']['components']['cardStyle'] === 'elevated', 'an unknown choice is refused, with its reason');
$approve('theme');
foreach ([[7, 2], [6, 1], [5, 1]] as [$build, $schema]) dh(($feed($build, $schema)['design']['mergedProfiles']['regular-light']['primary'] ?? null) === '#0F6A43', "build $build has the theme");

// The parts.
$style = $form('style', 'value="dsg_style"');
$site->send(...$fill($style, ['depth' => 'raised', 'screens' => 'fade']));
dh($body()['style']['depth'] === 'raised' && $body()['style']['screens'] === 'fade' && $body()['style']['field'] === 'outlined', 'the parts are saved: ' . json_encode($body()['style']));
$site->send(...$fill($style, ['depth' => 'soft']));
dh(str_contains($site->last, 'تغيّرت المسودة') && $body()['style']['depth'] === 'raised', 'an old page does not write over a newer draft');
$site->send(...$fill($form('style', 'value="dsg_style"'), ['depth' => 'huge']));
dh($body()['style']['depth'] === 'raised', 'an unknown choice is refused');
$options = [];
preg_match('/<select name="backgrounds\[library\]\[light\]"[^>]*>(.*?)<\/select>/s', $site->get($at('style')), $list);
preg_match_all('/<option value="([^"]+)"/', $list[1] ?? '', $options);
dh(count($options[1]) > 1, 'there are pictures to choose from');
$site->send(...$fill($form('style', 'value="dsg_style"'), ['backgrounds[library][light]' => $options[1][0]]));
dh(str_contains($site->last, 'اختر صورتين'), 'a picture for one side only is refused, with its reason');
$site->send(...$fill($form('style', 'value="dsg_style"'), ['backgrounds[library][light]' => $options[1][0], 'backgrounds[library][dark]' => $options[1][1], 'backgrounds[library][veil]' => 'medium']));
dh($body()['style']['backgrounds']['library']['veil'] === 'medium' && $body()['style']['backgrounds']['home'] === null, 'a background for one screen');
$approve('style');
dh($feed(7, 2)['style'] === $body()['style'] && !isset($feed(6, 1)['style']) && $feed(6, 1)['design']['pairId'] === $copyId, 'new builds have the parts, older ones keep only the theme');

// The words.
$site->send(...$fill($form('words', 'value="dsg_words"'), ['word[retry][ar]' => 'أعد <b>', 'word[retry][en]' => '']));
dh(str_contains($site->last, 'النص مطلوب بالعربية والإنجليزية') && $body()['words'] === null, 'a word in one language is refused');
$site->send(...$fill($form('words', 'value="dsg_words"'), ['word[retry][ar]' => 'أعد', 'word[retry][en]' => 'Again', 'word[appName][ar]' => 'مدار الهدى', 'word[appName][en]' => 'Madar Al-Huda']));
dh($body()['words'] === ['retry' => ['ar' => 'أعد', 'en' => 'Again']], 'only what differs is kept: ' . json_encode($body()['words']));
$approve('words');
dh($feed(7, 2)['words'] === $body()['words'] && $feed(7, 2)['style'] === $body()['style'], 'the words join the rest');

// Each goes back alone; undo brings the draft back.
foreach (['words', 'style'] as $place) {
    $site->send(...M4Site::form($site->send(...$form($place, 'value="dsg_stop_preview"')), 'value="dsg_stop"'));
    dh($site->status === 303 && $feed(7, 2) !== null && ($feed(7, 2)[$place] ?? null) === null, "$place: the original again");
}
dh($feed(7, 2)['design']['pairId'] === $copyId, 'the theme stayed');
$site->send(...$form('words', 'value="dsg_undo"'));
dh($body()['words'] === ['retry' => ['ar' => 'أعد', 'en' => 'Again']], 'the words came back to the draft');
$site->send(...$form('words', 'value="dsg_reset"'));
dh($body()['words'] === null, 'and the draft goes to the original without touching readers');
$site->get('lang=en&' . $at('style'));
dh(str_contains($site->last, '<h1>App look</h1>') && str_contains($site->last, 'Parts and motion') && str_contains($site->last, 'Save the draft') && preg_match('/<main.*?>.*(?:احفظ المسودة|بروز)/su', $site->last) === 0, 'the page in English');
dh($site->complaints() === '', 'no warnings: ' . $site->complaints());
echo "design_http_test: PASS\n";
