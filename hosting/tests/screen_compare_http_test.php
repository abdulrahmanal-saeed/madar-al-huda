<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-05 over real HTTP, only through the forms and links the owner sees: the tree, in and out, redo, two pages on one draft, and the comparison before an approval. */
function sh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
$pemFile = tempnam(sys_get_temp_dir(), 'cmp');
file_put_contents($pemFile, $pem);
register_shutdown_function(static fn () => @unlink($pemFile));
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M7=1', "MADAR_M3_SIGNING_KEY=$pemFile"] as $e) putenv($e);
$site = new M4Site('compare');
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
$site->send(...M4Site::form($site->get('section=screens'), 'value="ordinary"'));
$press = static function (string $do) use ($site, $at, $fill): void { $site->send(...$fill(M4Site::form($site->get($at), 'value="scr_edit"'), ['do' => $do])); };
$ids = static fn (): array => array_column($home(), 'id');
$add = static function (string $type, string $parent = '') use ($site, $at, $fill): void { $site->send(...$fill(M4Site::form($site->get($at), 'id="scr-add-' . $parent . '"'), ['type' => $type])); };

// ---- The tree and its search, without scripts
$page = $site->get($at);
sh(str_contains($page, 'id="scr-tree"') && substr_count($page, '#b-' . $home()[1]['id'] . '"') >= 1 && !str_contains($page, 'target="scr-preview"'), 'the tree, and no way to a preview that is not there');
sh(preg_match('/<[^>]+ (?:style|onclick)=/', $page) === 0, 'nothing the page rules forbid');
$leaves = static fn (string $page): int => substr_count($page, 'class="scr-leaf"');
$found = $site->get($at . '&find=' . rawurlencode($home()[2]['id']));
sh($leaves($found) === 1 && $leaves($page) === count($home()) && substr_count($found, 'class="scr-grip"') === count($home()), 'the search narrows the tree and leaves the list');
sh(str_contains($site->get($at . '&find=' . rawurlencode('"><script>alert(1)</script>')), 'لا يوجد عنصر') && !str_contains($site->last, '<script>alert'), 'nothing found, and what was typed stays text');

// ---- In and out with buttons
$add('row'); $row = $ids()[count($ids()) - 1]; $add('link'); $link = $ids()[count($ids()) - 1];
$press('into:' . $link);
sh($ids()[count($ids()) - 1] === $row && $home()[count($home()) - 1]['items'][0]['id'] === $link, 'into the row before it');
sh(str_contains($site->get($at), 'value="out:' . $link . '"') && !str_contains($site->last, 'value="into:' . $link . '"'), 'the way out is offered, and not a way in');
$press('out:' . $link);
sh($ids()[count($ids()) - 1] === $link && $home()[count($home()) - 2]['items'] === [], 'and out again');
$press('out:' . $link); sh($ids()[count($ids()) - 1] === $link && str_contains($site->last, 'ليس داخل'), 'a made-up way out is refused');
$press('into:' . $home()[0]['id']); sh(str_contains($site->last, 'لا يوجد قسم قبله'), 'and in, for the first');

// ---- Undo, redo
$three = $home(); $press('remove:' . $row); $four = $home();
sh(M4Site::form($site->get($at), 'value="scr_redo"') === null, 'nothing to do again yet');
$site->send(...M4Site::form($site->get($at), 'value="scr_undo"')); sh($home() === $three, 'undo');
$redo = M4Site::form($site->get($at), 'value="scr_redo"');
$site->send(...$redo); sh($site->status === 303 && $home() === $four, 'redo');
$site->send(...$redo); sh($home() === $four && $site->status !== 303, 'the same form again is refused');

// ---- Two pages on one draft
$first = M4Site::form($site->get($at), 'value="scr_edit"');
$press('hide:' . $home()[2]['id']);
$kept = $home();
$site->send(...$fill($first, ['do' => 'hide:' . $home()[3]['id']]));
sh($site->status !== 303 && $home() === $kept && str_contains($site->last, 'الذي تغيّر') && str_contains($site->last, 'layouts.home[2].visible'), 'the older page is refused and told what the other changed, by its path');

// ---- The comparison, and an approval of exactly what was seen
$review = static fn (): string => $site->send(...M4Site::form($site->get($at), 'value="scr_approve_preview"'));
$page = $site->get($at);
sh(str_contains($page, 'id="scr-compare"') && str_contains($page, 'layouts.home') && !str_contains($page, 'class="scr-pair"'), 'the differences are there before any preview');
$compare = static fn (array $more = []): string => $site->send(...$fill(M4Site::form($site->get($at), 'value="scr_compare"'), $more));
$compare(['v[readers][0]' => '8', 'v[readers][1]' => '6', 'v[sizes][0]' => '320', 'v[sizes][1]' => '820', 'v[lang]' => 'en', 'v[mode]' => 'dark', 'v[text]' => '2', 'v[pictures]' => 'off']);
sh($site->status === 303, 'prepared: ' . $site->status . ' ' . substr(strip_tags($site->last), 0, 200));
$page = $site->get($at);
$frames = static function (string $page): array { preg_match_all('/<iframe class="scr-w(\d+)" src="([^"]*m3_preview=([a-f0-9]{48})[^"]*)"/', $page, $m, PREG_SET_ORDER); return $m; };
$pair = $frames($page);
sh(count($pair) === 2 && $pair[0][1] === '320', 'two frames beside each other');
foreach (['m3_lang=en', 'm3_mode=dark', 'm3_text=2', 'm3_pictures=off'] as $asked) sh(str_contains($pair[1][2], $asked), 'asked of the app: ' . $asked);
$open = static function (string $token) use ($site): ?array { $r = $site->get('feed=m3-preview&token=' . $token); return $site->status === 200 ? json_decode($r, true)['payload'] : null; };
$open($pair[0][3]);
sh(M4Site::form($review(), 'value="scr_approve"') === null, 'the present side alone is not a look at the new one');
$older = $frames($site->get($at . '&case=2'));
sh($older[0][3] !== $pair[0][3] && !isset($open($older[1][3])['layouts']), 'version 6 gets what it can read');
sh(M4Site::form($review(), 'value="scr_approve"') === null, 'nor is an older version');
sh($open($pair[1][3])['layouts']['home'] === $home(), 'the new side');
$page = $site->get($at);
sh(substr_count($page, 'NOT_RUN') === 2 && str_contains($page, '>فُتح<') && str_contains($page, 'لم يُفتح'), 'what was opened and what was not, and the phone not claimed');
$shown = $review(); $confirm = M4Site::form($shown, 'value="scr_approve"');
sh($confirm !== null && preg_match('#<h3>الفرق</h3>\s*<ul class="scr-diff">#u', $shown) === 1, 'offered, with the differences beside it');
$press('show:' . $home()[2]['id']);
sh($open($pair[1][3]) === null && $site->status === 404, 'after a change the old comparison does not open');
sh(str_contains($site->get($at), 'تغيّرت المسودة أو ما عند المستخدمين بعد هذه المقارنة') && $frames($site->last) === [], 'and the page says why');
$site->send(...$confirm); sh($site->status !== 303 && $feed(2) === null, 'the confirmation of what was seen does not send what was not');
$compare(); $open($frames($site->get($at))[1][3]);
$site->send(...M4Site::form($review(), 'value="scr_approve"'));
sh($site->status === 303 && $feed(2)['payload']['layouts']['home'] === $home(), 'seen again, and out');

// ---- Saved views
$press('hide:' . $home()[2]['id']);
$site->send(...$fill(M4Site::form($site->get($at . '&v[lang]=en&v[text]=2'), 'value="scr_view_save"'), ['name' => 'عرض <كبير>']));
$page = $site->get($at);
sh(str_contains($page, 'عرض &lt;كبير&gt;') && !str_contains($page, 'عرض <كبير>'), 'kept, and its name stays text');
$site->send(...M4Site::form($page, 'value="scr_view_delete"')); sh(!str_contains($site->get($at), 'عرض &lt;كبير&gt;'), 'and gone');
// The look of the app has the same ways.
$look = $site->get('section=app_look');
sh($site->status === 200 && preg_match('/<[^>]+ (?:style|onclick)=/', $look) === 0, 'the look page opens');

$site->get('lang=en&' . $at);
sh(str_contains($site->last, 'Tree of parts') && str_contains($site->last, 'What each version of the app does') && preg_match('/id="scr-(?:tree|compare)".*?(?:شجرة العناصر|الفرق والمقارنة)/su', $site->last) === 0, 'in English');
sh($site->complaints() === '', 'no warnings: ' . $site->complaints());
$site->close();

// ---- Off: the page as it was
putenv('MADAR_M7');
$site = new M4Site('compareoff'); $site->enrol();
$site->send(...M4Site::form($site->get('section=screens'), 'value="ordinary"'));
$site->send(...$fill(M4Site::form($site->get($at), 'id="scr-add-"'), ['type' => 'row'])); $site->send(...$fill(M4Site::form($site->get($at), 'id="scr-add-"'), ['type' => 'link']));
$page = $site->get($at); sh(str_contains($page, 'value="up:link-'), 'a link after a row');
foreach (['scr-tree', 'scr-compare', 'scr-keys', 'value="into:', 'scr_redo'] as $new) sh(!str_contains($page, $new), 'not there: ' . $new);
sh(str_contains($page, 'class="scr-grip"') && $site->complaints() === '', 'and the rest is');
echo "PASS screen compare http\n";
