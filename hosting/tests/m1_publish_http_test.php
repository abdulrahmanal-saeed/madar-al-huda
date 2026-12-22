<?php
declare(strict_types=1);

/*
 * M4-09 over real HTTP: the assembled dashboard, a synthetic owner signed in with a form, the real router, CSRF and pages.
 * Checks that posting a publication changes nothing until the page's own confirmation form is posted back.
 */
function h(bool $ok, string $what): void { static $n = 0; if (!$ok) { fwrite(STDERR, "FAILED: $what\n"); exit(1); } $n++; if ($what === 'done') echo "M1 publish over HTTP: {$n} checks passed\n"; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/madar-m1http-' . bin2hex(random_bytes(4));
mkdir("$tmp/site", 0700, true);
exec('python3 ' . escapeshellarg("$root/hosting/prepare_admin.py") . ' ' . escapeshellarg("$tmp/site/admin") . ' ' . escapeshellarg("$tmp/code.txt") . ' 2>&1', $out, $code);
h($code === 0, 'the dashboard is assembled: ' . implode("\n", $out));
$password = 'Synthetic-' . bin2hex(random_bytes(6));
file_put_contents("$tmp/seed.php", '<?php
foreach (["hadith-package","hadith-agent","content","sections","library-media","storage","account","governance","fiqh-admin","fiqh-web"] as $f) require_once $argv[1] . "/$f.php";
$db = database();
usersTable($db);
$hash = password_hash($argv[2], PASSWORD_DEFAULT);
$db->prepare("INSERT OR REPLACE INTO admin(id, password) VALUES(1, ?)")->execute([$hash]);
$db->exec("DELETE FROM users");
$db->prepare("INSERT INTO users(id, username, password, role, totp_secret, totp_last, disabled, created) VALUES(1, \'owner\', ?, \'owner\', NULL, 0, 0, ?)")->execute([$hash, time()]);
$body = ["schemaVersion" => 1, "library" => ["articles" => [], "articleCategories" => articleDefaultCategories(), "articleSchemaVersion" => 1], "appearance" => ["sections" => defaultSections()]];
$db->prepare("INSERT OR REPLACE INTO library(id, draft, revision, published) VALUES(1, ?, 7, ?)")->execute([encode($body + ["note" => "new"]), encode($body + ["note" => "old"])]);
$seed = json_decode(file_get_contents($argv[3]), true, 64, JSON_THROW_ON_ERROR);
fiqhMigration($db, $seed); fiqhMetadataMigration($db); fiqhReviewMigration($db); fiqhPermissionMigration($db); fiqhDirectMigration($db);
$bi = ["ar" => "اختبار اصطناعي", "en" => "Synthetic"];
fiqhSaveDraft($db, ["id" => "one", "number" => "FIQH-901", "slug" => "one", "categoryId" => "taharah", "title" => $bi, "summary" => $bi, "introduction" => $bi, "scope" => $bi, "scholarlySummary" => $bi], 0, "user:2");
');
exec(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', ["$tmp/seed.php", "$tmp/site/admin", $password, "$root/docs/content/fiqh/seed.json"])) . ' 2>&1', $seeded, $code);
h($code === 0, 'the store is seeded: ' . implode("\n", $seeded));
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/server.log", 'w'], ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(static function () use ($server, $tmp): void {
    proc_terminate($server); proc_close($server);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($tmp);
});
for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
if ($c) fclose($c);
$cookies = [];
$http = static function (string $query, ?array $post = null, array $headers = []) use ($port, &$cookies): array {
    $head = array_merge(['Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($cookies), $cookies))], $headers);
    if ($post !== null) $head[] = 'Content-Type: application/x-www-form-urlencoded';
    $body = file_get_contents("http://127.0.0.1:$port/admin/index.php?$query", false, stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'header' => $head,
        'content' => $post === null ? '' : http_build_query($post), 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 60]]));
    preg_match('/ (\d{3})/', $http_response_header[0], $status);
    foreach ($http_response_header as $line) if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $m)) $cookies[$m[1]] = $m[2];
    return [(int) $status[1], (string) $body];
};
$csrf = static function (string $html): string { preg_match('/name="csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; };
/** The fields of the form on the page that holds [$needle]. */
$form = static function (string $html, string $needle): array {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    foreach ($dom->getElementsByTagName('form') as $f) {
        if (!str_contains($dom->saveHTML($f), $needle)) continue;
        $fields = [];
        foreach ((new DOMXPath($dom))->query('.//input|.//select|.//textarea', $f) as $in) {
            $name = $in->getAttribute('name');
            if ($name === '' || in_array($in->getAttribute('type'), ['submit', 'button'], true)) continue;
            if (in_array($in->getAttribute('type'), ['checkbox', 'radio'], true) && !$in->hasAttribute('checked') && $name !== 'm4_confirmed') continue;
            $fields[$name] = $in->nodeName === 'input' ? $in->getAttribute('value') : $in->textContent;
        }
        return $fields;
    }
    return [];
};
$db = new PDO('sqlite:' . $tmp . '/.madar-admin/library.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
$live = static fn (): array => [$db->query('SELECT published FROM library')->fetchColumn(), $db->query('SELECT * FROM fiqh_published')->fetchAll(PDO::FETCH_NUM)];

[$status, $page] = $http('');
[$status] = $http('', ['action' => 'login', 'csrf' => $csrf($page), 'username' => 'owner', 'password' => $password]);
h($status === 303, 'the owner signs in: ' . $status);

// The library: the publish button alone shows the preview page.
$before = $live();
[$status, $page] = $http('section=home');
h($status === 200 && $csrf($page) !== '', 'the dashboard opens');
[$status, $page] = $http('section=home', ['action' => 'publish', 'csrf' => $csrf($page), 'revision' => '7']);
h($live() === $before, 'publish without the preview changed nothing');
$fields = $form($page, 'name="m4_token"');
h(($fields['m4_token'] ?? '') !== '' && ($fields['action'] ?? '') === 'publish', 'the page answers with the preview and its confirmation form (' . $status . ')');
[$status, $page2] = $http('section=home', ['m4_token' => str_repeat('0', 48)] + $fields);
h($live() === $before, 'a made-up confirmation changed nothing');
// The right confirmation from a page that is not ours: another session's key, and none at all.
$held = $live();
foreach (['wrong' => ['csrf' => str_repeat('0', 64)] + $fields, 'missing' => array_diff_key($fields, ['csrf' => 1])] as $name => $forged) {
    [$status] = $http('section=home', $forged);
    h($status === 403 && $live() === $held, "a $name csrf key publishes nothing ($status)");
}
[$status] = $http('section=home', $fields);
h($status === 303 && json_decode($live()[0], true)['note'] === 'new', 'the confirmation form of the page publishes (' . $status . ')');

// Fiqh: the same, through the shared panel, then cancel from the page.
$before = $live();
[, $page] = $http('section=fiqh_editor');
$post = ['action' => 'fiqh_publish', 'csrf' => $csrf($page), 'id' => 'one', 'fiqh_revision' => '1', 'fiqh_review_event' => '0', 'fiqh_confirm' => 'yes'];
[$status, $page] = $http('section=fiqh_editor', $post);
h($live() === $before, 'fiqh: nothing goes live from the button alone');
$fields = $form($page, 'name="m4_promise"');
h(($fields['m4_token'] ?? '') !== '' && ($fields['m4_promise'] ?? '') !== '', 'fiqh: the page shows the preview (' . $status . ')');
$cancel = $form($page, 'm4_publish_cancel');
[$status] = $http('section=fiqh_editor', $cancel);
[$status, $page] = $http('section=fiqh_editor', $fields);
h($live() === $before && !str_contains($page, 'Fatal error'), 'fiqh: a cancelled preview cannot be confirmed');
[$status, $json] = $http('section=fiqh_editor', $post, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
h($live() === $before, 'fiqh: a script posting the same request gets no further (' . $status . ')');
[, $page] = $http('section=fiqh_editor', $post);
$fields = $form($page, 'name="m4_promise"');
[$status] = $http('section=fiqh_editor', ['csrf' => str_repeat('0', 64)] + $fields);
h($status === 403 && $live() === $before, 'fiqh: a wrong csrf key publishes nothing (' . $status . ')');
[$status] = $http('section=fiqh_editor', $fields);
h($status === 303 && count($live()[1]) === 1, 'fiqh: confirmed from the page, published once (' . $status . ')');
foreach (explode("\n", (string) file_get_contents("$tmp/server.log")) as $line) h(!preg_match('/PHP (Fatal|Parse|Warning)/', $line), 'server log: ' . $line);
$db = null;
h(true, 'done');
