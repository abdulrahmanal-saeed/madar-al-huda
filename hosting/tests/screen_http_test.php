<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M5-06 over real HTTP, only through the forms the owner sees. Dragging posts the same form as #scr-move. */
function sh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
$pemFile = tempnam(sys_get_temp_dir(), 'scr');
file_put_contents($pemFile, $pem);
register_shutdown_function(static fn () => @unlink($pemFile));
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', "MADAR_M3_SIGNING_KEY=$pemFile"] as $e) putenv($e);
$site = new M4Site('screens');
$site->enrol();
$db = $site->db();
$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); }
    unset($f);
    foreach ($values as $k => $v) $form[1][] = [$k, $v];
    return $form;
};
$draft = static fn (): array => json_decode((string) $db->query('SELECT body FROM m3_drafts ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
$home = static fn (): array => $draft()['layouts']['home'];
$feed = static function (int $schema) use ($site): ?array { $r = $site->get("feed=m3-config&channel=play&platform=android&renderer=flutter&build=7&schema=$schema"); return $site->status === 200 ? json_decode($r, true) : null; };
$at = 'section=screens&place=home';

$release = M4Site::form($site->get('section=m3_release'), 'value="m3_key_register"');
$site->send('section=m3_release', $fill($release, ['key_id' => 'screen-key-2026', 'public_pem' => (string) openssl_pkey_get_details($key)['key'], 'note' => ''])[1]);
$page = $site->get('section=screens');
sh($site->status === 200 && str_contains($page, 'screens.css') && str_contains($page, 'screens.js') && str_contains($page, 'الترتيب الأصلي'), 'the page opens on the original arrangement');
sh(str_contains($site->get(''), 'href="./?section=screens"'), 'the menu reaches it');

$start = M4Site::form($page, 'value="ordinary"');
$site->send(...$start);
sh($site->status === 303 && $home()[0]['type'] === 'header', 'it starts from what the app shows today: ' . $site->status . ' ' . substr(strip_tags($site->last), 0, 300));
$site->send(...$start);
sh(str_contains($site->last, 'تغيّرت المسودة'), 'the same form twice is refused, with its reason');
$page = $site->get($at);
sh(substr_count($page, 'class="scr-grip"') === count($home()) && str_contains($page, 'data-accepts="'), 'every section has its handle');
sh(preg_match('/name="do" value="(?:hide|remove|copy):' . preg_quote($home()[0]['id'], '/') . '"/', $page) === 0, 'the greeting has no button to hide or remove it');
// The buttons: they stand outside their form and name it, as a browser sends them.
$press = static function (string $do) use ($site, $at, $fill): void { $site->send(...$fill(M4Site::form($site->get($at), 'value="scr_edit"'), ['do' => $do])); };
$ids = static fn (): array => array_column($home(), 'id');
$before = $ids();
$press('down:' . $before[2]);
sh($ids() === [$before[0], $before[1], $before[3], $before[2], ...array_slice($before, 4)], 'down');
$press('up:' . $before[2]);
sh($ids() === $before, 'up');
$press('hide:' . $before[3]);
sh($home()[3]['visible'] === false && str_contains($site->get($at), 'مخفي'), 'hidden, and the page says so');
$press('show:' . $before[3]);
$press('remove:' . $before[3]);
sh(!in_array($before[3], $ids(), true), 'taken off');
$site->send(...M4Site::form($site->get($at), 'value="scr_undo"'));
sh($ids() === $before, 'and back with undo');
$press('remove:' . $before[0]);
sh(str_contains($site->last, 'قسم الترحيب') && $ids() === $before, 'the greeting cannot be removed by a made-up request either');

// Adding a row with a button in it, and its form.
$add = static function (string $type, string $parent = '') use ($site, $at, $fill): string {
    $site->send(...$fill(M4Site::form($site->get($at), 'id="scr-add-' . $parent . '"'), ['type' => $type]));
    return $site->status . ' ' . strip_tags(substr($site->last, 0, 200));
};
$said = $add('row');
$row = $ids()[count($ids()) - 1];
sh(str_starts_with($row, 'row-'), 'a row at the end: ' . $said);
$add('link', $row);
$button = end($home()[array_key_last($home())]['items'])['id'];
$edit = M4Site::form($site->get("$at&block=$button"), 'value="scr_save"');
sh($edit !== null, 'its form opens inside the list');
$site->send(...$fill($edit, ['title_ar' => 'اقرأ <الآن>', 'title_en' => '', 'target_route' => '/quran', 'icon' => 'menu_book', 'surface' => 'accent']));
sh(str_contains($site->last, 'بالعربية والإنجليزية'), 'one language is refused');
$site->send(...$fill($edit, ['title_ar' => 'اقرأ <الآن>', 'title_en' => 'Read <now>', 'target_route' => '/quran', 'icon' => 'menu_book', 'surface' => 'accent', 'season' => 'ramadan', 'days[]' => '5', 'from' => '18:00', 'to' => '19:30']));
$saved = end($home()[array_key_last($home())]['items']);
sh($saved['title']['en'] === 'Read <now>' && $saved['surface'] === 'accent' && $saved['when'] === ['season' => 'ramadan', 'weekdays' => [5], 'from' => '18:00', 'to' => '19:30'], 'the form saves: ' . json_encode($saved, JSON_UNESCAPED_UNICODE));
$page = $site->get($at);
sh(str_contains($page, 'اقرأ &lt;الآن&gt;') && !str_contains($page, 'اقرأ <الآن>'), 'text is shown, not run');
// A drop.
$move = M4Site::form($page, 'id="scr-move"');
$site->send(...$fill($move, ['block' => $button, 'parent' => '', 'at' => '1']));
sh($ids()[1] === $button && end($home())['items'] === [], 'dropped out of the row to the second place');
$site->send(...$fill(M4Site::form($site->get($at), 'id="scr-move"'), ['block' => $row, 'parent' => $row, 'at' => '0']));
sh(in_array($row, $ids(), true), 'a row dropped in itself stays');

// Approval: an empty row stops it, then the look, then the release.
$review = static fn (): string => $site->send(...M4Site::form($site->get($at), 'value="scr_approve_preview"'));
$shown = $review();
sh(str_contains($shown, 'قسم فارغ') && M4Site::form($shown, 'value="scr_approve"') === null, 'an empty section is named');
$press('remove:' . $row);
sh(str_contains($review(), 'افتح المعاينة الخاصة'), 'no approval before looking');
$site->send(...M4Site::form($site->get($at), 'value="scr_look"'));
$page = $site->get($at);
sh(preg_match('/<iframe src="[^"]*m3_preview=([a-f0-9]{48})/', $page, $m) === 1 && str_contains($page, 'm3_time=21%3A00'), 'the preview is on the page, for other days and hours too');
$site->get('feed=m3-preview&token=' . $m[1]);
sh($site->status === 200, 'the app opens it');
$confirm = M4Site::form($review(), 'value="scr_approve"');
sh($confirm !== null, 'then it is offered');
$site->send(...$confirm);
sh($site->status === 303 && ($feed(2)['payload']['layouts']['home'] ?? null) === $home() && !isset($feed(1)['payload']['layouts']), 'readers of the new version have it, older ones do not: ' . $site->status);
$site->send(...$confirm);
sh($site->status !== 303, 'the confirmation works once');

// The tabs.
$tabs = 'section=screens&place=navigation';
$site->send(...M4Site::form($site->get($tabs), 'value="ordinary"'));
$form = M4Site::form($site->get($tabs), 'value="scr_tabs"');
$without = static fn (array $form, string $name): array => [$form[0], array_values(array_filter($form[1], static fn (array $f): bool => $f[0] !== $name)), ...array_slice($form, 2)];
$site->send(...$fill($without($form, 'tab[academy][on]'), ['tab[quran][order]' => '9', 'tab[home][ar]' => 'بيتي', 'tab[home][en]' => 'My home', 'current' => 'outlined']));
$n = $draft()['navigation'];
sh(array_column($n['tabs'], 'id') === ['home', 'adhkar', 'library', 'quran'] && $n['tabs'][0]['label']['en'] === 'My home' && $n['current'] === 'outlined', 'the tabs: ' . json_encode($n, JSON_UNESCAPED_UNICODE));
$few = $form;
foreach (['academy', 'library', 'adhkar'] as $id) $few = $without($few, "tab[$id][on]");
$few = $fill($few, ['draft' => (string) $db->query('SELECT revision FROM m3_drafts ORDER BY rowid DESC LIMIT 1')->fetchColumn()]);
$site->send(...$few);
sh(str_contains($site->last, 'من 3 إلى 5'), 'two tabs are too few');

// Back to the original, and what was drafted is one undo away.
$stop = M4Site::form($site->send(...M4Site::form($site->get($at), 'value="scr_stop_preview"')), 'value="scr_stop"');
$site->send(...$stop);
sh(($feed(2)['payload']['layouts']['home'] ?? null) === null && $draft()['layouts']['home'] === null, 'the original again');
$site->send(...M4Site::form($site->get($at), 'value="scr_undo"'));
sh($home()[1]['id'] === $button, 'the work came back');
// A session signed in long ago may arrange a draft, not approve.
$site->get('lang=en&' . $at);
sh(str_contains($site->last, '<h1>Screen order</h1>') && str_contains($site->last, 'Move up') && preg_match('/<main.*?>.*(?:أضف قسمًا|انقله)/su', $site->last) === 0, 'the page in English');
sh($site->complaints() === '', 'no warnings: ' . $site->complaints());
echo "screen_http_test: PASS\n";
