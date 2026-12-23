<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M5-05 over real HTTP, only through the forms the owner sees. */
function gh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
$pemFile = tempnam(sys_get_temp_dir(), 'cmp');
file_put_contents($pemFile, $pem);
register_shutdown_function(static fn () => @unlink($pemFile));
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', "MADAR_M3_SIGNING_KEY=$pemFile"] as $e) putenv($e);
$site = new M4Site('campaigns');
$site->enrol();
$db = $site->db();
$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); }
    unset($f);
    foreach ($values as $k => $v) $form[1][] = [$k, $v];
    return $form;
};
$without = static fn (array $form, string $name): array => [$form[0], array_values(array_filter($form[1], static fn (array $f): bool => $f[0] !== $name)), ...array_slice($form, 2)];
$feed = static function (int $schema) use ($site): ?array { $r = $site->get("feed=m3-config&channel=play&platform=android&renderer=flutter&build=7&schema=$schema"); return $site->status === 200 ? json_decode($r, true) : null; };
$draft = static fn (): array => json_decode((string) $db->query('SELECT body FROM m3_drafts ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true)['campaigns'];

$page = $site->get('section=campaigns');
gh($site->status === 200 && str_contains($page, 'campaign.css') && str_contains($page, 'لا توجد حملات بعد') && str_contains($page, 'مظهر رمضان المدمج'), 'the page opens and says what phones will show');
gh(str_contains($site->get(''), 'href="./?section=campaigns"'), 'the menu reaches it');
// The key is registered on the release page, as the owner does it.
$release = M4Site::form($site->get('section=m3_release'), 'value="m3_key_register"');
$site->send('section=m3_release', $fill($release, ['key_id' => 'http-key-2026', 'public_pem' => (string) openssl_pkey_get_details($key)['key'], 'note' => ''])[1]);
gh((int) $db->query('SELECT COUNT(*) FROM m3_signing_keys WHERE status = "active"')->fetchColumn() === 1, 'the signing key is registered');

$create = M4Site::form($page, 'value="ramadan"');
$site->send(...$create);
gh($site->status === 303, 'a campaign from the Ramadan template');
$id = $draft()[0]['id'];
$site->send(...$create);
gh(str_contains($site->last, 'تغيّرت المسودة') && count($draft()) === 1, 'the same form twice does not make two');
$open = "section=campaigns&id=$id";
$page = $site->get($open);
$edit = M4Site::form($page, 'value="cmp_save"');
gh($edit !== null && str_contains($page, 'رمضان كريم'), 'the editor opens');
gh(str_contains($page, 'name="date_from" value="2027-02-08"') && str_contains($page, 'name="date_to" value="2027-03-08"'), 'the same days by date are ready to choose');
gh(preg_match('#cmp-older">[^<]*<bdi class="cmp-date">2027-02-08</bdi>[^<]*<bdi class="cmp-date">2027-03-09</bdi>#u', $page) === 1, 'and the days of build 7 are written out');
gh(str_contains($page, 'value="/worship/fajr-alarm" label="من نسخة 8"') && str_contains($page, 'value="/worship">'), 'a new screen says from which build');
$site->send(...$fill($edit, ['greeting_ar' => 'رمضان <مبارك>', 'greeting_en' => '']));
gh(str_contains($site->last, 'التحية بالعربية والإنجليزية'), 'a greeting in one language is refused, with its reason');
$site->send(...$fill($edit, ['greeting_ar' => 'رمضان <مبارك>', 'greeting_en' => 'Ramadan Mubarak', 'banner[0][title_ar]' => 'اقرأ وردك', 'banner[0][title_en]' => 'Read today', 'banner[0][route]' => '/quran', 'art[garlandLight]' => 'bundled:assets/brand/eid-top-garland-light.png']));
gh($site->status === 303, 'the form saves: ' . $site->status);
$c = $draft()[0];
gh($c['greeting']['ar'] === 'رمضان <مبارك>' && $c['banners'][0]['route'] === '/quran' && $c['artwork']['garlandLight']['asset'] === 'assets/brand/eid-top-garland-light.png' && $c['window'] === ['type' => 'hijri', 'from' => '09-01', 'to' => '09-30', 'year' => 1448], 'everything arrived: ' . json_encode($c, JSON_UNESCAPED_UNICODE));
$page = $site->get($open);
gh(str_contains($page, 'رمضان &lt;مبارك&gt;') && !str_contains($page, 'رمضان <مبارك>'), 'text is shown, not run');
// Home during the campaign is arranged in the screen editor (screen_http_test.php); saving this form keeps it.
$site->send(...$fill(M4Site::form($site->get('section=screens&place=campaign:' . $id), 'value="simple"'), []));
gh(is_array($draft()[0]['layout']) && str_contains($site->get($open), 'section=screens&amp;place=campaign%3A' . $id), 'the campaign has a Home of its own, and its page leads to it');
$home = $draft()[0]['layout'];
$site->send(...M4Site::form($site->get($open), 'value="cmp_save"'));
gh($draft()[0]['layout'] === $home && $draft()[0]['banners'][0]['id'] === $c['banners'][0]['id'], 'the form keeps it, and the banner keeps its name');
$site->send(...$fill(M4Site::form($site->get($open), 'value="cmp_save"'), ['art[logoLight]' => 'media:nothing']));
gh(str_contains($site->last, 'لم تعد في القائمة'), 'a picture outside the list is refused');

// Approval: only after the private preview was really opened.
$approve = M4Site::form($site->get($open), 'value="cmp_approve_preview"');
$shown = $site->send(...$approve);
gh($site->status === 200 && M4Site::form($shown, 'value="cmp_approve"') === null && str_contains($shown, 'افتح المعاينة الخاصة'), 'no approval before looking');
$site->send(...M4Site::form($site->get($open), 'value="cmp_look"'));
$page = $site->get($open);
gh(preg_match_all('/m3_preview=([a-f0-9]{48})&amp;m3_day=(\d{4}-\d\d-\d\d)/', $page, $m) === 4 && $m[2] === ['2027-02-08', '2027-03-08', '2027-03-09', '2027-02-08'] && str_contains($page, 'm3_season=off'), 'the preview offers the first, last and next day, and decorations off: ' . json_encode($m[2] ?? []));
gh(M4Site::form($site->send(...$approve), 'value="cmp_approve"') === null, 'a link that was made but not opened is not looking');
$preview = json_decode($site->get('feed=m3-preview&token=' . $m[1][0]), true);
gh($site->status === 200 && ($preview['payload']['campaigns'][0]['id'] ?? null) === $id, 'the private preview carries the campaign');
gh($feed(2) === null, 'readers have nothing yet');
$shown = $site->send(...$approve);
$confirm = M4Site::form($shown, 'value="cmp_approve"');
gh(str_contains($shown, 'cmp-older'), 'the confirmation repeats the days of build 7');
gh($confirm !== null && str_contains($shown, 'لا توجد هذه الحملة عند المستخدمين') && str_contains($shown, 'Read today'), 'now it shows before and after, and asks');
$site->send(...$fill($confirm, ['target' => 'web/web']));
gh($site->status === 200 && $feed(2) === null, 'the confirmation is for one destination');
$site->send(...M4Site::form($site->send(...$approve), 'value="cmp_approve"'));
gh($site->status === 303 && ($feed(2)['payload']['campaigns'][0]['banners'][0]['title']['en'] ?? '') === 'Read today', 'approved: new readers have it');
gh(($old = $feed(1)) !== null && !isset($old['payload']['campaigns']) && $old['payload']['schemaVersion'] === 1, 'older readers get the release without it');
$list = $site->get('section=campaigns');
gh(str_contains($list, 'معتمدة وتنتظر يومها') && preg_match('#2027-02-08</bdi></time> <strong>رمضان</strong>#', $list) === 1, 'the list and the calendar of the phone say so');
gh(M4Site::form($site->get($open), 'value="cmp_remove"') === null, 'it cannot be dropped while readers have it');

// Stopping.
$stop = $site->send(...M4Site::form($site->get($open), 'value="cmp_stop_preview"'));
gh(str_contains($stop, 'بعد الإيقاف') && $feed(2)['payload']['campaigns'] !== [], 'stopping is reviewed first');
$site->send(...M4Site::form($stop, 'value="cmp_stop"'));
gh($site->status === 303 && !isset($feed(2)['payload']['campaigns']) && $draft()[0]['enabled'] === false, 'stopped for everyone, and off in the draft');
$copy = M4Site::form($site->get('section=campaigns'), 'value="cmp_copy"');
$site->send(...$copy);
gh(count($draft()) === 2 && $draft()[1]['enabled'] === false, 'a copy starts off');
$site->send(...M4Site::form($site->get($open), 'value="cmp_remove"'));
gh(count($draft()) === 1, 'removed from the draft');

$site->send('section=media_center', $copy[1]);
gh(str_contains($site->last, 'افتح صفحة المواسم والحملات'), 'not from another page');
$db->exec("UPDATE users SET role = 'editor'");
gh(!str_contains($site->get(''), 'section=campaigns'), 'an editor has no link');
$site->send('section=campaigns', $copy[1]);
gh(str_contains($site->last, 'تغيّرت الصلاحيات') && count($draft()) === 1, 'nor the action');
gh($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
echo "campaign_http_test passed\n";
