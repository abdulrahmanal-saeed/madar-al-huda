<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/*
 * M5-08: the owner's whole season on ONE store, over real HTTP and only through the forms the owner sees. A picture that is uploaded twice, its
 * lighter version, a Ramadan campaign that uses it, another card and button colour, another Home, the preview, the approval, an item with an hour,
 * the end, and the files that history still protects.
 *
 * With a folder as its argument it leaves there what the phone receives, for apps/mobile/test/app/m5_owner_journey_test.dart (run both with
 * m5_owner_journey_test.py). Synthetic data, a key made here, nothing leaves this computer.
 */
function jo(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$out = isset($argv[1]) ? rtrim($argv[1], "/\\") : null;
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
$pemFile = tempnam(sys_get_temp_dir(), 'jrn');
file_put_contents($pemFile, $pem);
register_shutdown_function(static fn () => @unlink($pemFile));
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', "MADAR_M3_SIGNING_KEY=$pemFile"] as $e) putenv($e);
$site = new M4Site('journey');
$site->enrol();
$www = "{$site->tmp}/site";
$db = $site->db();
mkdir("$www/uploads", 0700, true);
mkdir("$www/Prophet Stories");

$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); }
    unset($f);
    foreach ($values as $k => $v) $form[1][] = [$k, $v];
    return $form;
};
$form = static function (string $at, string ...$needles) use ($site): array {
    $f = M4Site::form($site->get($at), ...$needles);
    jo($f !== null, "$at has no form with " . implode(' + ', $needles));
    return [$f[0] !== '' ? $f[0] : $at, $f[1]];   // a form without an address posts to its own page
};
$words = static fn (): string => mb_substr((string) preg_replace('/\s+/u', ' ', strip_tags((string) preg_replace('~.*<main~s', '', $site->last))), 0, 400);
$post = static function (array $form, string $what) use ($site, $words): void { $site->send(...$form); jo($site->status === 303, "$what: {$site->status} " . $words()); };
$draft = static fn (): array => json_decode((string) $db->query('SELECT body FROM m3_drafts ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
$feed = static function (int $build, string $more = '') use ($site): string { $r = $site->get("feed=m3-config&channel=play&platform=android&renderer=flutter&build=$build&schema=" . ($build >= 7 ? 2 : 1) . $more); return $site->status === 200 ? $r : ''; };
$payload = static fn (string $envelope): ?array => $envelope === '' ? null : json_decode($envelope, true)['payload'];
/** Approves one page of the editors: look first, then confirm. */
$approve = static function (string $at, string $prefix) use ($site, $form, $post): void {
    jo(M4Site::form($site->send(...$form($at, "value=\"{$prefix}_approve_preview\"")), "value=\"{$prefix}_approve\"") === null, "$at: nothing is offered before looking");
    $post($form($at, "value=\"{$prefix}_look\""), "$at: a private preview");
    jo(preg_match('/m3_preview=([a-f0-9]{48})/', $site->get($at), $m) === 1, "$at: the preview is on the page");
    $site->get('feed=m3-preview&token=' . $m[1]);
    jo($site->status === 200, "$at: the app opens it");
    $confirm = M4Site::form($site->send(...$form($at, "value=\"{$prefix}_approve_preview\"")), "value=\"{$prefix}_approve\"");
    jo($confirm !== null, "$at: then it is offered");
    $post($confirm, "$at: approved");
};
$scan = static function () use ($site, $form): void {
    $f = $form('section=media_center', 'value="media_scan"');
    do $answer = json_decode($site->send($f[0], $f[1], ['Accept: application/json']), true); while (($answer['status'] ?? '') === 'running');
    jo($answer['status'] === 'complete', 'the scan completes: ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
};
$assets = static fn (): array => $db->query("SELECT id, title FROM media_assets WHERE store IN ('files', 'library', 'site') ORDER BY rowid")->fetchAll(PDO::FETCH_KEY_PAIR);

$post($fill($form('section=m3_release', 'value="m3_key_register"'), ['key_id' => 'journey-key-2026', 'public_pem' => (string) openssl_pkey_get_details($key)['key'], 'note' => '']), 'the signing key');

// 1. The same picture twice, then its lighter version. A wide picture with fine detail, so there is something to save.
$png = (static function (): string {
    mt_srand(1448);
    $rows = '';
    for ($y = 0; $y < 420; $y++) { $rows .= "\0"; for ($x = 0; $x < 960; $x++) $rows .= chr(10 + mt_rand(0, 14)) . chr(80 + intdiv($x, 12) + mt_rand(0, 14)) . chr(70 + intdiv($y, 6) + mt_rand(0, 14)); }
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 960, 420, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress($rows, 6)) . $chunk('IEND', '');
})();
$scan();
$csrf = M4Site::csrf($site->get('section=media_center'));
$upload = static function (string $name) use ($site, $csrf, $png): array {
    $call = static fn (array $f, ?string $chunk = null): array => $site->multipart('section=media_center', ['csrf' => $csrf] + $f, $chunk);
    $open = $call(['action' => 'media_upload_start', 'name' => $name, 'bytes' => strlen($png), 'sha256' => hash('sha256', $png)]);
    if (($open['uploadId'] ?? null) === null) return $open;
    $call(['action' => 'media_upload_chunk', 'uploadId' => $open['uploadId'], 'offset' => 0], $png);
    return $call(['action' => 'media_upload_finish', 'uploadId' => $open['uploadId']]);
};
$original = $upload('بنر رمضان.png')['asset'] ?? '';
jo(str_starts_with($original, 'md-'), 'the picture is kept: ' . $site->last);
$count = count($assets());
jo($count === 1, "one picture, $count");
$twice = $upload('نسخة من البنر.png');
jo(($twice['duplicate'] ?? '') === $original && count($assets()) === $count, 'the same picture under another name is recognised, not kept twice: ' . $site->last);
$picture = $original;
$gd = function_exists('imagewebp');
if ($gd) {
    $site->send(...$fill($form("section=media_center&id=$original", 'value="media_optimize"'), ['format' => 'webp', 'edge' => '0']));
    $picture = (string) $db->query('SELECT id FROM media_assets ORDER BY rowid DESC LIMIT 1')->fetchColumn();
    jo($picture !== $original && count($assets()) === $count + 1, 'a lighter version beside the original: ' . $site->status . ' ' . $site->target() . ' ' . json_encode($assets(), JSON_UNESCAPED_UNICODE));
}
$bytesOf = static fn (string $id): int => (int) $db->query("SELECT bytes FROM media_versions WHERE asset_id = '$id' ORDER BY rowid DESC LIMIT 1")->fetchColumn();

// 2. What readers have on an ordinary day: another card and button, then another Home.
$post($fill($form('section=app_look&place=theme', 'value="dsg_copy"'), ['name_ar' => 'هادئ', 'name_en' => 'Calm']), 'a copy of the theme');
$post($fill($form('section=app_look&place=theme', 'value="dsg_colours"', 'name="side" value="light"'), ['primary' => '#0f6a43', 'secondary' => '#8a5a00', 'surface' => '#ffffff']), 'its colours');
$pair = (string) $db->query('SELECT id FROM m3_design_pairs ORDER BY rowid DESC LIMIT 1')->fetchColumn();
$post($form('section=app_look&place=theme', 'value="dsg_use"', $pair), 'chosen');
jo($feed(7) === '', 'readers have nothing before the first approval');
$approve('section=app_look&place=theme', 'dsg');
$ordinary = $feed(7);
$base = json_decode($ordinary, true)['manifest'];
$post($fill($form('section=app_look&place=theme', 'value="dsg_theme"'), ['card' => '6', 'button' => '20']), 'the corners of cards and buttons');
$approve('section=app_look&place=theme', 'dsg');
$changed = $feed(7);
$delta = $feed(7, '&delta=1&base=' . hash('sha256', '') );
jo(($payload($delta)['design'] ?? null) === $payload($changed)['design'], 'a device whose release the server does not know gets the complete one');
$row = $db->query('SELECT manifest_sha256 FROM m3_releases ORDER BY generation')->fetchAll(PDO::FETCH_COLUMN);
$delta = '';
foreach ($row as $sha) if (($r = $feed(7, "&delta=1&base=$sha")) !== '' && !isset(json_decode($r, true)['payload'])) { $delta = $r; break; }
jo($delta !== '' && strlen($delta) * 4 < strlen($changed), 'a device that has the release before gets the difference alone: ' . strlen($delta) . ' of ' . strlen($changed));

$post($form('section=screens&place=home', 'value="simple"'), 'a shorter Home');
$approve('section=screens&place=home', 'scr');
$now = $payload($feed(7));
jo(count($now['layouts']['home']) > 2 && ($now['campaigns'] ?? []) === [], 'the ordinary Home, and no campaign yet: ' . json_encode([array_column($now['layouts']['home'], 'type'), $now['campaigns'] ?? null]));
$post($form('section=screens&place=navigation', 'value="ordinary"'), 'the tabs');
$post($fill($form('section=screens&place=navigation', 'value="scr_tabs"'), ['tab[quran][order]' => '9', 'tab[library][ar]' => 'كتبي', 'tab[library][en]' => 'My books']), 'their order and names');
$approve('section=screens&place=navigation', 'scr');
$normal = $feed(7);

// 3. The Ramadan campaign with that picture, colours of its own and a Home of its own.
$post($form('section=campaigns', 'value="ramadan"'), 'a campaign from the template');
$id = $draft()['campaigns'][0]['id'];
$open = "section=campaigns&id=$id";
$post($fill($form($open, 'value="cmp_save"'), ['banner[0][title_ar]' => 'ختمة رمضان', 'banner[0][title_en]' => 'Ramadan khatma', 'banner[0][route]' => '/quran', 'banner[0][asset]' => "media:$picture"]), 'its banner with the picture');
$post($fill($form("section=screens&place=campaign:$id", 'value="ramadan"'), []), 'a Home for the season');
// The lists of pictures: what was uploaded is a choice in each of them, and what the campaign already holds is not listed a second time.
foreach (['section=app_look&place=theme', 'section=app_look&place=style'] as $at) jo(str_contains($site->get($at), "value=\"media:$picture\""), "$at offers the uploaded picture");
$page = $site->get($open);
jo(!str_contains($page, "value=\"media:$picture\"") && preg_match('/value="url:[0-9a-f]{64}" selected/', $page) === 1, 'a picture in use is one choice, not two');
$c = $draft()['campaigns'][0];
jo(($c['banners'][0]['asset']['kind'] ?? '') === 'https' && is_array($c['layout']), 'the campaign holds the picture and its Home: ' . json_encode($c['banners'], JSON_UNESCAPED_UNICODE));
$file = $www . parse_url($c['banners'][0]['asset']['url'], PHP_URL_PATH);
jo(is_file($file) && hash_file('sha256', $file) === $c['banners'][0]['asset']['sha256'], 'the copy phones read is whole');
$approve($open, 'cmp');
$season = $feed(7);
jo($payload($season)['campaigns'][0]['banners'][0]['asset']['sha256'] === $c['banners'][0]['asset']['sha256'], 'the season travels before its day');
foreach ([6, 5] as $build) { $old = $payload($feed($build)); jo($old['schemaVersion'] === 1 && array_intersect(['campaigns', 'layouts', 'navigation', 'style', 'words'], array_keys($old)) === [] && $old['design']['pairId'] === $pair, "build $build keeps its theme and is told nothing it cannot read"); }
$twin = $feed(6);

// 4. The three places of one picture, and why it cannot leave.
$scan();
$page = $site->get("section=media_center&id=$picture");
// The file the owner keeps, and the copy with a fixed address that phones read.
foreach (['منشور', 'مسودة'] as $state) jo(str_contains($page, $state), "the page of the picture says where it is used: $state");
// A page without the button is not trusted alone: the request itself is made by hand.
$held = static fn (string $what): ?array => M4Site::form($site->send("section=media_center&id=$what", [['csrf', M4Site::csrf($site->get('section=media_center'))], ['action', 'media_hold_preview'], ['id', $what], ['ids', $what]]), 'value="media_hold_apply"');
$copyId = (string) $db->query("SELECT asset_id FROM media_versions WHERE sha256 = '{$c['banners'][0]['asset']['sha256']}' AND location LIKE '%uploads/m3/%' LIMIT 1")->fetchColumn();
jo($copyId !== '' && $held($copyId) === null && str_contains($site->last, 'مستخدم في'), 'a used picture is not offered for holding: ' . $words());

// 5. An item with an hour of its own, once, and one that is cancelled.
$body = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$body['app']['announcement'] = ['ar' => 'درس الليلة', 'en' => 'Lesson tonight', 'link' => '', 'until' => ''];
$db->prepare('UPDATE library SET draft = ?, revision = revision + 1')->execute([json_encode($body, JSON_UNESCAPED_UNICODE)]);
$live = static fn (): string => (string) $db->query('SELECT published FROM library')->fetchColumn();
$worker = static function () use ($site): string { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$site->tmp}/site/admin/publication-worker.php") . ' 2>&1', $said, $code); jo($code === 0, 'the runner: ' . implode("\n", $said)); return implode("\n", $said); };
$start = new DateTimeImmutable('+1 day 09:00', new DateTimeZone('Africa/Cairo'));
$plan = static function () use ($site, $form, $fill, $post, $start): void {
    $shown = $site->send(...$fill($form('section=publication', 'value="pub_preview"'), ['start' => $start->format('Y-m-d\TH:i'), 'end' => $start->modify('+7 days')->format('Y-m-d\TH:i')]));
    $post(M4Site::form($shown, 'value="pub_schedule"') ?? ['', []], 'an hour for the announcement');
};
$plan();
$post($form('section=publication', 'value="pub_cancel"'), 'cancelled');
$db->exec('UPDATE publication_jobs SET start_at = ' . (time() - 60));
$worker();
jo(!str_contains($live(), 'Lesson tonight'), 'a cancelled item never goes out');
$plan();
$db->exec("UPDATE publication_jobs SET start_at = " . (time() - 60) . " WHERE status = 'scheduled'");
$worker();
$at = $db->query('SELECT revision FROM library')->fetchColumn();
$worker();
jo(str_contains($live(), 'Lesson tonight') && $db->query('SELECT revision FROM library')->fetchColumn() === $at, 'the other goes out, once');
jo($payload($feed(7)) === $payload($season), 'and the app settings did not move');
$db->exec("UPDATE publication_jobs SET end_at = " . (time() - 60) . " WHERE status = 'live'");
$worker();
jo(!str_contains($live(), 'Lesson tonight'), 'and it leaves at its end');
$jobs = $db->query('SELECT status FROM publication_jobs ORDER BY created_at, rowid')->fetchAll(PDO::FETCH_COLUMN);
sort($jobs);
jo($jobs === ['cancelled', 'ended'], 'both are written down: ' . implode(', ', $jobs));

// 6. The campaign stops. Nothing uses its picture now but the releases that could come back, and that is enough to keep it.
$post(M4Site::form($site->send(...$form($open, 'value="cmp_stop_preview"')), 'value="cmp_stop"') ?? ['', []], 'stopped');
$post($form($open, 'value="cmp_remove"'), 'and out of the draft');
$stopped = $feed(7);
jo(($payload($stopped)['campaigns'] ?? []) === [] && $payload($stopped)['layouts'] == $payload($normal)['layouts'] && $payload($stopped)['navigation'] == $payload($normal)['navigation'], 'the ordinary app is back, whole');
$scan();
jo($copyId !== '' && $held($copyId) === null && str_contains($site->last, 'مستخدم في'), 'an old release still protects the picture: ' . $words());
$page = $site->get("section=media_center&id=$copyId");
jo(str_contains($page, 'نسخة محفوظة للرجوع') && !str_contains($page, 'منشور</'), 'and its page says that it is history');

// 7. A file nobody uses: held, then back with the same bytes and the same address.
file_put_contents("$www/uploads/lonely.png", $png . 'x');
$scan();
preg_match('#id=(md-[a-f0-9]+)">(?:<bdi>)?lonely\.png#', $site->get('section=media_center&tab=unused'), $m);
$hold = $held($m[1] ?? '');
jo($hold !== null, 'an unused file is offered');
$post($fill($hold, ['reason' => 'تجربة القبول']), 'held');
clearstatcache();
jo(!is_file("$www/uploads/lonely.png"), 'it left its place');
$page = $site->get('section=media_center');
jo(str_contains($page, 'محجوز') || str_contains($page, 'المحجوز'), 'the page counts held files apart');
preg_match('#id=(md-[a-f0-9]+)">(?:<bdi>)?lonely\.png#', $site->get('section=media_center&tab=quarantine'), $m);
$post($form("section=media_center&id={$m[1]}", 'value="media_restore"'), 'restored');
clearstatcache();
jo(is_file("$www/uploads/lonely.png") && file_get_contents("$www/uploads/lonely.png") === $png . 'x', 'the same bytes in the same place');
$scan();
$sizes = $db->query("SELECT role, SUM(bytes) FROM media_versions WHERE state = 'present' GROUP BY role")->fetchAll(PDO::FETCH_KEY_PAIR);
$disk = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$www/uploads", FilesystemIterator::SKIP_DOTS)) as $f) $disk += $f->isFile() ? 1 : 0;
$indexed = (int) $db->query("SELECT COUNT(*) FROM media_versions v JOIN media_assets a ON a.id = v.asset_id WHERE v.state = 'present' AND v.location LIKE '%uploads/%' AND a.store = 'site'")->fetchColumn();
jo($indexed === $disk, "the index knows every file of the folder: $indexed of $disk");
jo($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());

if ($out !== null) {
    if (!is_dir($out)) mkdir($out, 0700, true);
    $jwk = json_decode((string) $db->query('SELECT public_jwk FROM m3_signing_keys')->fetchColumn(), true);
    $files = ['ordinary.json' => $ordinary, 'changed.json' => $changed, 'delta.json' => $delta, 'normal.json' => $normal, 'season.json' => $season, 'stopped.json' => $stopped, 'twin.json' => $twin, 'banner' => (string) file_get_contents($file),
        'public_keys.json' => json_encode([['kid' => 'journey-key-2026', 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'n' => $jwk['n'], 'e' => $jwk['e'], 'channels' => ['play']]], JSON_UNESCAPED_SLASHES),
        'meta.json' => json_encode(['campaign' => $id, 'banner' => $c['banners'][0]['asset'], 'pair' => $pair])];
    foreach ($files as $name => $contents) file_put_contents("$out/$name", $contents);
}
printf("complete release %d bytes (gzip %d), difference %d (gzip %d), older build %d; picture %d -> %d bytes%s; stored by role %s\n", strlen($changed), strlen((string) gzencode($changed)), strlen($delta), strlen((string) gzencode($delta)), strlen($twin),
    strlen($png), $bytesOf($picture), $gd ? '' : ' (no GD here, the original was used)', json_encode($sizes));
echo "m5_owner_journey_test passed\n";
