<?php
declare(strict_types=1);

/* M5-05: campaigns inside the signed configuration. Synthetic SQLite, temporary RSA keys and pictures only. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-campaigns-' . bin2hex(random_bytes(5));
mkdir("$root/uploads/m3", 0700, true);
define('ROOT', $root);
register_shutdown_function(static function () use ($root): void {
    foreach ([...(glob("$root/uploads/m3/*") ?: []), ...(glob("$root/*.pem") ?: [])] as $f) @unlink($f);
    foreach (["$root/uploads/m3", "$root/uploads", $root] as $d) @rmdir($d);
});
require __DIR__ . '/hadith_support.php';
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'publication-jobs', 'campaign-release', 'journeys', 'journeys-public'] as $file) if (is_file(__DIR__ . "/../admin/$file.php")) require_once __DIR__ . "/../admin/$file.php";
function ct(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function refused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { ct(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    ct(false, "$m (was accepted)");
}

putenv('MADAR_M1=1'); putenv('MADAR_M2=1'); putenv('MADAR_M3=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode(['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]])]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
file_put_contents("$root/k.pem", $pem);
putenv("MADAR_M3_SIGNING_KEY=$root/k.pem");
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'campaign-key', (string) openssl_pkey_get_details($key)['key']);
campaignTables($db);

$picture = static function (int $w, int $h, int $shade = 90) use ($root): array {
    // Drawn by hand: a server or a test machine without the image library must give the same answers.
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat(chr($shade), $w), $h))) . $chunk('IEND', '');
    $sha = hash('sha256', $png);
    file_put_contents("$root/uploads/m3/m-" . substr($sha, 0, 32) . '.png', $png);
    return ['kind' => 'https', 'url' => 'https://quran.abdulrahmanalsaeed.com/uploads/m3/m-' . substr($sha, 0, 32) . '.png', 'sha256' => $sha];
};
$rev = static fn (): int => m3Draft($db)['revision'];
$get = static fn (string $id): array => campaignFind(m3Draft($db)['body'], $id);
$edit = static function (string $id, array $change) use ($db, $owner, $rev, $get): void { campaignSave($db, $owner, $rev(), array_replace($get($id), $change)); };
$feed = static fn (int $build, int $schema): ?array => ($r = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => $build, 'schema' => $schema, 'capabilities' => m3RequiredCapabilities($schema)]))['status'] === 200 ? json_decode($r['body'], true) : null;
$T = 'play/android';
$look = static function (string $id, string $target = 'play/android') use ($db, $owner): array { return m3PreviewResponse($db, campaignPreviewToken($db, $owner, $id, $target), $owner); };
$approve = static function (string $id) use ($db, $owner, $look, $T): array {
    ct($look($id)['status'] === 200, 'the private preview opens');
    $p = campaignPreview($db, $owner, $id, $T, 'publish');
    ct($p['confirmation'] !== null, 'approval offered: ' . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return campaignConfirm($db, $owner, $id, $T, 'publish', $p['confirmation']['token']);
};

// ---- Templates and dates
$today = '2026-12-22';
$expect = ['ramadan' => ['2027-02-08', '2027-03-08'], 'fitr' => ['2027-03-09', '2027-03-11'], 'hajj' => ['2027-05-07', '2027-05-19'], 'adha' => ['2027-05-16', '2027-05-19']];
foreach ($expect as $t => [$from, $to]) { $c = campaignTemplate($t, $today); ct(campaignNext($c['window'], $today) === ['from' => $from, 'to' => $to], "$t: " . json_encode(campaignNext($c['window'], $today))); ct($c['window']['year'] === 1448, "$t is this season only"); }
ct(campaignNext(campaignTemplate('ramadan', $today)['window'], '2027-03-09') === null, 'a season of one year does not come back');
$hajj = campaignTemplate('hajj', $today); $adha = campaignTemplate('adha', $today);
foreach (['2027-05-15' => $hajj['id'], '2027-05-16' => $adha['id'], '2027-05-19' => $adha['id'], '2027-05-20' => null] as $day => $id) ct(campaignShown([$hajj, $adha], $day)['id'] === $id, "the higher priority shows on $day");
ct(campaignShown([], '2027-02-10') === ['kind' => 'season', 'id' => 'ramadan'], 'no campaign: the built-in season stays');
ct(campaignShown([], '2027-02-10', false) === ['kind' => 'ordinary', 'id' => null], 'decorations off: ordinary');

// Build 7 counts with the older calendar: the owner is told its days, and only when they differ.
error_reporting(E_ALL & ~E_WARNING);   // storage.php names ROOT again; the temporary one above stays
require_once __DIR__ . '/../admin/campaign-admin.php';
error_reporting(E_ALL);
ct(ROOT === $root, 'the temporary folder');
$older = static fn (array $w, string $day = '2026-12-22'): string => (string) campaignOlderNote($w, $day);
ct(str_contains($older(campaignTemplate('ramadan', $today)['window']), '2027-03-09') && str_contains($older(campaignTemplate('fitr', $today)['window']), '2027-03-12'), 'Ramadan and the Eid end a day later on build 7');
ct($older(['type' => 'dates', 'from' => '2027-02-08', 'to' => '2027-03-08']) === '', 'days by date are the same everywhere');
ct($older(['type' => 'hijri', 'from' => '12-01', 'to' => '12-13', 'year' => 1449], '2028-01-01') === '', 'no word when both calendars agree');
ct(campaignOlderCalendar($db, 'play/android') && !campaignOlderCalendar($db, 'web/web'), 'only phones from Google Play may hold build 7');

// ---- The draft
$old = m3Draft($db);
ct(($old['body']['campaigns'] ?? null) === [], 'a new draft has none');
$db->exec("UPDATE m3_drafts SET body = json_remove(body, '$.campaigns')");
ct(m3ValidateDraft(m3Draft($db)['body'], $db)['campaigns'] === [], 'a draft from before M5 still opens');
$r = campaignCreate($db, $owner, $rev(), 'ramadan');
$stale = $rev() - 1;
refused(fn () => campaignCreate($db, $owner, $stale, 'fitr'), 'تغيّرت المسودة', 'an old page cannot overwrite');
refused(fn () => campaignCreate($db, $editor, $rev(), 'fitr'), 'Not allowed', 'an editor cannot');
$known = m3Draft($db)['body']; unset($known['campaigns']);
m3SaveDraft($db, $owner, $known, $rev(), 'json without campaigns');
ct(count(m3Draft($db)['body']['campaigns']) === 1, 'a tool that does not know campaigns does not drop them');
$bad = static fn (array $change, string $needle, string $m) => refused(fn () => $edit($r, $change), $needle, $m);
$bad(['greeting' => ['ar' => 'مرحبًا', 'en' => '']], 'التحية', 'a greeting in one language');
$bad(['priority' => 0], 'priority', 'priority zero');
$bad(['look' => 'christmas'], 'not registered', 'an unknown look');
$bad(['window' => ['type' => 'hijri', 'from' => '09-31', 'to' => '09-30', 'year' => null]], 'Hijri', 'an impossible day');
$bad(['script' => 'x'], '', 'an unknown field');
$banner = static fn (array $more = []): array => $more + ['id' => 'b1', 'title' => ['ar' => 'اقرأ وردك', 'en' => 'Read today'], 'body' => ['ar' => '', 'en' => ''], 'asset' => null, 'crop' => 'center', 'route' => '/quran'];
$bad(['banners' => [$banner(['title' => ['ar' => 'عنوان', 'en' => '']])]], 'بالعربية والإنجليزية', 'a banner title in one language');
$bad(['banners' => [$banner(['body' => ['ar' => 'نص', 'en' => '']])]], 'إحدى اللغتين', 'a banner text in one language');
$bad(['banners' => [$banner(['route' => 'https://example.com'])]], 'شاشة معروفة', 'a banner to another site');
$bad(['banners' => [$banner(['route' => '/quran/../settings'])]], 'شاشة معروفة', 'a crooked path');
$bad(['banners' => array_map(static fn (int $i): array => $banner(['id' => "b$i"]), range(1, 6))], '5', 'six banners');
$bad(['banners' => [$banner(), $banner()]], 'repeated', 'two banners of one name');
$bad(['artwork' => ['logoLight' => ['kind' => 'https', 'url' => 'https://example.com/uploads/m3/a.png', 'sha256' => str_repeat('a', 64)]] + $get($r)['artwork']], '', 'a picture from another site');

$many = [];
foreach (range(1, 5) as $n) $many[] = array_replace(campaignTemplate('ramadan', $today), ['banners' => array_map(static fn (int $i): array => $banner(['id' => "b$i", 'asset' => ['kind' => 'https', 'url' => 'https://quran.abdulrahmanalsaeed.com/uploads/m3/m-' . str_repeat('a', 32) . '.png', 'sha256' => str_repeat('a', 64)]]), range(1, 5))]);
ct(count(campaignsValidate(array_slice($many, 0, 4), null, false)) === 4, 'twenty pictures');
refused(fn () => campaignsValidate($many, null, false), '24', 'more pictures than a phone keeps');

// ---- What stops an approval
$problems = static fn (string $id): string => implode(' ', campaignPlan($db, $id, 'play/android', 'publish')['problems']);
ct($problems($r) === '', 'the template can go out as it is: ' . $problems($r));
$edit($r, ['banners' => [$banner(['asset' => $picture(400, 400)])]]);
ct(str_contains($problems($r), 'القص'), 'a square picture in a wide banner hides the logo');
$wide = $picture(1600, 700);
$edit($r, ['banners' => [$banner(['asset' => $wide])]]);
ct($problems($r) === '', 'a wide picture is fine: ' . $problems($r));
$file = $root . parse_url($wide['url'], PHP_URL_PATH);
$bytes = file_get_contents($file);
file_put_contents($file, $bytes . 'x');
ct(str_contains($problems($r), 'ناقصة أو تغيّرت'), 'a changed file');
unlink($file);
ct(str_contains($problems($r), 'ناقصة أو تغيّرت'), 'a missing file');
file_put_contents($file, $bytes);
$edit($r, ['banners' => [$banner(['asset' => $wide]), $banner(['id' => 'b2', 'route' => '/journeys/ramadan-30'])]]);
ct(str_contains($problems($r), 'رحلة متوقفة'), 'a banner to a journey that is not published');
$edit($r, ['banners' => [$banner(['asset' => $wide])]]);
$edit($r, ['enabled' => false]);
ct(str_contains($problems($r), 'موقوفة'), 'a campaign that is off');
$edit($r, ['enabled' => true]);

// ---- A screen that only newer builds know
$edit($r, ['banners' => [$banner(['route' => '/worship/fajr-alarm'])]]);
ct(str_contains($problems($r), '/worship/fajr-alarm') && str_contains($problems($r), 'من نسخة 8'), 'a banner to a screen that build 7 does not have');
ct(implode(' ', campaignPlan($db, $r, 'web/web', 'publish')['problems']) === '', 'the web app is always the newest');
$look($r);
ct(campaignPreview($db, $owner, $r, $T, 'publish')['confirmation'] === null, 'so it cannot be approved');
refused(fn () => m3CreateRelease($db, $owner, 'play', 'android', 7, null, 'design'), '/worship/fajr-alarm', 'nor signed with the whole design');
ct((int) $db->query('SELECT COUNT(*) FROM m3_releases')->fetchColumn() === 0, 'and nothing is left behind');
$staged = m3CreateRelease($db, $owner, 'play', 'android', 8, null, 'design');
ct((int) $staged['release']['min_app_build'] === 8, 'a release for build 8 and later may open it');
m3RevokeRelease($db, $owner, (int) $staged['release']['generation'], 'test');
$edit($r, ['banners' => [$banner(['asset' => $wide])]]);
$shortcut = ['home' => ['shortcuts' => [['id' => 'x', 'route' => '/tools']]]];
ct(count(m3RouteBuildProblems($shortcut, 'play', 0)) === 1 && m3RouteBuildProblems($shortcut, 'play', 8) === [] && m3RouteBuildProblems($shortcut, 'dev', 0) === [], 'any link of the design is looked at');
ct(m3RouteBuildProblems(['a' => '/worship', 'b' => '/tools/x', 'c' => 7], 'play', 0) === [], 'and only the new ones');

// ---- Approval: seen first, exact, once
$p = campaignPreview($db, $owner, $r, $T, 'publish');
ct($p['confirmation'] === null && $p['publication']['visual'] === true, 'not before the private preview was opened');
$token = campaignPreviewToken($db, $owner, $r, $T);
ct(campaignPreview($db, $owner, $r, $T, 'publish')['confirmation'] === null, 'making the link is not looking');
ct(m3PreviewResponse($db, $token, $editor)['status'] === 403 && campaignPreview($db, $owner, $r, $T, 'publish')['confirmation'] === null, 'someone else opening it does not count');
$shown = m3PreviewResponse($db, $token, $owner);
$envelope = json_decode($shown['body'], true);
ct($shown['status'] === 200 && $envelope['preview'] === true && $envelope['payload']['schemaVersion'] === 2 && array_column($envelope['payload']['campaigns'], 'id') === [$r], 'the preview carries the campaign');
$p = campaignPreview($db, $owner, $r, $T, 'publish');
ct($p['confirmation'] !== null, 'then it may be confirmed');
ct(campaignPreview($db, $owner, $r, $T, 'publish', time() + 1801)['confirmation'] === null, 'a look from more than half an hour ago does not count');
ct(campaignPreview($db, ['id' => 3, 'username' => 'second'] + $owner, $r, $T, 'publish')['confirmation'] === null, 'nor does the look of another owner');
// The picture disappears between the confirmation page and the button: nothing the confirmation is bound to has changed.
unlink($file);
refused(fn () => campaignConfirm($db, $owner, $r, $T, 'publish', $p['confirmation']['token']), 'ناقصة أو تغيّرت', 'a picture that went missing at the last moment');
file_put_contents($file, $bytes);
$edit($r, ['greeting' => ['ar' => 'رمضان مبارك', 'en' => 'Ramadan Mubarak']]);
refused(fn () => campaignConfirm($db, $owner, $r, $T, 'publish', $p['confirmation']['token']), '', 'an edit after the preview voids it');
ct(campaignPreview($db, $owner, $r, $T, 'publish')['confirmation'] === null, 'and the new words are looked at first');
ct(m3PreviewResponse($db, $token, $owner)['status'] === 404, 'and the old preview no longer opens');
ct($feed(7, 2) === null, 'nothing reached readers');
$look($r);
$p = campaignPreview($db, $owner, $r, $T, 'publish');
$draftOnly = m3Draft($db)['body']; $draftOnly['design']['tokens']['baseTextScale'] = 120;
m3SaveDraft($db, $owner, $draftOnly, $rev(), 'an unapproved change');
$live = campaignConfirm($db, $owner, $r, $T, 'publish', $p['confirmation']['token']);
refused(fn () => campaignConfirm($db, $owner, $r, $T, 'publish', $p['confirmation']['token']), '', 'once only');
$new = $feed(7, 2); $older = $feed(6, 1);
ct($new['payload']['campaigns'][0]['greeting']['en'] === 'Ramadan Mubarak' && !isset($new['payload']['campaigns'][0]['enabled']), 'a new build gets the campaign, without draft fields');
ct($older['payload']['schemaVersion'] === 1 && !isset($older['payload']['campaigns']) && $older['manifest']['schemaVersion'] === 1, 'an older build gets the same release without it');
ct($new['payload']['generation'] === $older['payload']['generation'] + 1 && (int) $live['generation'] === $older['payload']['generation'], 'the newer one is numbered later');
ct($new['payload']['design']['tokens']['baseTextScale'] !== 120, 'no other change of the draft went out');
$same = static function (array $a, array $b): bool { foreach (['schemaVersion', 'generation', 'campaigns', 'layouts', 'navigation', 'style', 'words', 'preview'] as $k) unset($a['payload'][$k], $b['payload'][$k]); return $a['payload'] == $b['payload']; };
ct($same($new, $older), 'and the two are otherwise equal');
ct($same($envelope, $new), 'what was seen is what went out');
ct(m3VerifyBytes(m3CanonicalJson($new['manifest']), $new['signature'], m3KeyRow($db, 'campaign-key')['jwk']), 'it is signed');
ct(str_contains($problems($r), 'بالفعل'), 'the same version is not sent twice');

// ---- Two seasons, equal priority, order of approval
$h = campaignCreate($db, $owner, $rev(), 'hajj');
$a = campaignCreate($db, $owner, $rev(), 'adha');
$approve($h);
$edit($a, ['priority' => 20]);
ct(str_contains($problems($a), 'بنفس الأولوية'), 'equal priority on the same days is refused');
$edit($a, ['priority' => 30]);
$approve($a);
ct(array_column($feed(7, 2)['payload']['campaigns'], 'id') === [$r, $h, $a], 'all three travel together');
$april = strtotime('2027-04-01 12:00 UTC');
ct(array_column(campaignPlan($db, $a, $T, 'withdraw', $april)['campaigns'], 'id') === [$h], 'one that is over leaves with the next release');

// ---- An ordinary design release obeys the same rules
$edit($a, ['enabled' => false]);
ct(array_column(m3BuildPayload($db, m3Draft($db)['body'], 1, false, 2)['campaigns'], 'id') === [$r, $h], 'one that is off is not signed');
$edit($a, ['enabled' => true, 'priority' => 20]);
refused(fn () => m3CreateRelease($db, $owner, 'play', 'android', 0, null, 'design'), 'بنفس الأولوية', 'a design release with two equal campaigns');
$edit($a, ['priority' => 30]);

// ---- Publication centre: one row per release, live is the pair
ct(publicationLiveRelease($db, $T)['generation'] === (int) campaignLive($db, $T)['row']['generation'], 'a scheduled design is compared with the pair');
$staged = m3CreateRelease($db, $owner, 'play', 'android', 0, null, 'design');
ct(m3ReleaseTwin($db, (int) $staged['release']['generation']) !== null, 'a design release carries the campaigns of the draft');
ct(count(array_filter(publicationCandidates($db), static fn (array $c): bool => $c['kind'] === 'release')) === 1, 'and is offered once');
m3RevokeRelease($db, $owner, (int) m3ReleaseTwin($db, (int) $staged['release']['generation'])['generation'], 'by its other half');
ct((int) $db->query("SELECT COUNT(*) FROM m3_releases WHERE status = 'staged'")->fetchColumn() === 0, 'revoking either half revokes both');

// ---- Stop, copy, remove, roll back
$copy = campaignCopy($db, $owner, $rev(), $h);
ct($get($copy)['enabled'] === false && $get($copy)['window'] === $get($h)['window'], 'a copy starts turned off');
campaignRemove($db, $owner, $rev(), $copy);
refused(fn () => campaignRemove($db, $owner, $rev(), $h), 'أوقفها أولًا', 'one that readers have is stopped first');
$before = (int) campaignLive($db, $T)['row']['generation'];
$s = campaignPreview($db, $owner, $h, $T, 'withdraw');
ct($s['confirmation'] !== null, 'a stop does not wait for a screen: ' . implode(' ', $s['problems']));
campaignConfirm($db, $owner, $h, $T, 'withdraw', $s['confirmation']['token']);
ct(array_column($feed(7, 2)['payload']['campaigns'], 'id') === [$r, $a] && $get($h)['enabled'] === false, 'only that one left, and it is off in the draft');
ct($feed(7, 2)['payload']['design']['tokens']['baseTextScale'] !== 120, 'a stop does not send the draft either');
m3RollbackTo($db, $owner, $before, 'back');
ct(array_column($feed(7, 2)['payload']['campaigns'], 'id') === [$r, $h, $a] && $feed(6, 1)['payload']['schemaVersion'] === 1, 'a rollback brings the pair back');
foreach ([$r, $h, $a] as $id) { $s = campaignPreview($db, $owner, $id, $T, 'withdraw'); campaignConfirm($db, $owner, $id, $T, 'withdraw', $s['confirmation']['token']); }
$none = $feed(7, 2);
ct($none['payload']['schemaVersion'] === 1 && !isset($none['payload']['campaigns']), 'without campaigns one release serves everyone');
ct($none['payload']['generation'] > $before, 'and it is newer than what the phone holds');

// ---- Colours come from a readable theme pair; a season already over leaves with the next release
$payload = campaignPayload($db, ['payload' => null], []);
$palettes = ['light' => $payload['design']['light']['palettes'][$payload['design']['light']['baseProfile']], 'dark' => $payload['design']['dark']['palettes'][$payload['design']['dark']['baseProfile']]];
ct(campaignColors($palettes) === $palettes, 'the palettes of a theme are accepted');
$faint = $palettes; foreach ($faint['light'] as $role => $c) $faint['light'][$role] = strlen($c) === 7 ? '#888888' : $c;
refused(fn () => campaignColors($faint), 'غير مقروءة', 'unreadable colours');
unset($faint['light'][array_key_first($faint['light'])]);
refused(fn () => campaignColors($faint), 'incomplete', 'a missing colour');
echo "campaigns_test passed\n";
