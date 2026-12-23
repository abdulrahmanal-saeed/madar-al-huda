<?php
declare(strict_types=1);

/* M5-03 (REQ-142): signed differences between releases. Synthetic SQLite and a temporary RSA key only. */
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';

function dcheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
function drefuse(callable $work, string $message): void { try { $work(); } catch (InvalidArgumentException) { return; } throw new RuntimeException('FAILED: ' . $message); }
/** The device's rebuild: base payload + steps, or a refusal. */
function drebuild(array $baseEnvelopeRow, string $body): string
{
    $d = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
    return m3CanonicalJson(m3DeltaApply(m3DeltaDocument($baseEnvelopeRow)->payload, $d->ops));
}

// ---- The steps themselves.
$j = static fn (string $s): mixed => json_decode($s, false, 64, JSON_THROW_ON_ERROR);
foreach ([
    ['{"a":1,"b":{"c":[1,2,3],"d":"x"}}', '{"a":1,"b":{"c":[1,5,3],"d":"x"}}', 1],
    ['{"a":1,"gone":{"x":1}}', '{"a":1}', 1],
    ['{"a":{}}', '{"a":[]}', 1],
    ['{"a":[]}', '{"a":{}}', 1],
    ['{"a":[1,2]}', '{"a":[1,2,3]}', 1],
    ['{"a":null}', '{"a":false}', 1],
    ['{"a":null}', '{}', 1],
    ['{"list":[{"id":"x","v":true},{"id":"y","v":true}]}', '{"list":[{"id":"y","v":true},{"id":"x","v":false}]}', 3],
    ['{"x7":{"ع/~":1}}', '{"x7":{"ع/~":2},"n":3}', 2],
    ['{"a":1}', '{"a":1}', 0],
    ['{"a":1.0}', '{"a":1}', 0],
] as [$from, $to, $count]) {
    $ops = m3DeltaOps($j($from), $j($to));
    dcheck(count($ops) === $count, "$from to $to takes $count steps: " . json_encode($ops));
    dcheck(m3CanonicalJson(m3DeltaApply($j($from), $j(m3CanonicalJson($ops)))) === m3CanonicalJson($j($to)), "$from becomes $to");
}
$deep = str_repeat('{"k":', 20) . '1' . str_repeat('}', 20);
dcheck(m3CanonicalJson(m3DeltaApply($j($deep), m3DeltaOps($j($deep), $j(str_replace('1', '2', $deep))))) === m3CanonicalJson($j(str_replace('1', '2', $deep))), 'a very deep change is still exact');
$doc = $j('{"a":{"b":1},"l":[1]}');
foreach ([[['s', [], 1]], [['d', ['x']]], [['s', ['a', 'z', 'q'], 1]], [['s', ['l', 4], 1]], [['d', ['l', 0]]], [['s', ['l', '0'], 1]], [['x', ['a'], 1]]] as $bad) drefuse(static fn () => m3DeltaApply($doc, $bad), 'refuses ' . json_encode($bad));
dcheck(m3CanonicalJson($doc) === '{"a":{"b":1},"l":[1]}', 'the base is never written to');

// ---- Releases.
putenv('MADAR_M1=1'); putenv('MADAR_M2=1'); putenv('MADAR_M3=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode(['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]])]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$dir = sys_get_temp_dir() . '/madar-m3-delta-' . bin2hex(random_bytes(5));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void { array_map('unlink', glob($dir . '/*') ?: []); @rmdir($dir); });
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
file_put_contents("$dir/k.pem", $pem);
putenv("MADAR_M3_SIGNING_KEY=$dir/k.pem");
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'delta-key', (string) openssl_pkey_get_details($key)['key']);

$publish = static function (?callable $change = null, string $channel = 'play', int $min = 1, ?int $max = null) use ($db, $owner): array {
    $draft = m3Draft($db);
    $body = $draft['body'];
    if ($change !== null) { $change($body); m3SaveDraft($db, $owner, $body, $draft['revision'], 'test'); }
    $made = m3CreateRelease($db, $owner, $channel, 'android', $min, $max, 'test');
    return m3ActivateRelease($db, $owner, (int) $made['release']['generation'])['release'];
};
$ask = static fn (array $extra = [], ?string $tag = null, array $over = []): array => m3ConfigResponse($db, $over + ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 7, 'schema' => 1] + $extra, $tag);
$from = static fn (array $row): array => ['delta' => true, 'base' => $row['manifest_sha256']];

$one = $publish(static function (array &$b): void { $b['home']['enabled'] = true; $b['home']['sections'][0]['title'] = ['ar' => 'مرحبًا', 'en' => 'Welcome']; $b['features']['flags'] = ['search' => true]; });
$old = $ask();
dcheck($old['status'] === 200 && !isset($old['delta']) && $ask($from($one))['body'] === $old['body'], 'a first release has no difference');
// One value of the owner's: the corner of the buttons.
$two = $publish(static function (array &$b): void { $b['design']['tokens']['baseTextScale'] = 105; $b['features']['flags'] = []; });
$full = $ask();
$diff = $ask($from($one));
dcheck(($diff['delta'] ?? false) === true && strlen($diff['body']) * 4 < strlen($full['body']), 'one changed value is a small answer: ' . strlen($diff['body']) . ' of ' . strlen($full['body']));
dcheck($diff['headers']['Cache-Control'] === 'private, no-store' && $diff['headers']['ETag'] === $full['headers']['ETag'], 'no cache keeps it, and it carries the target’s tag');
dcheck(hash('sha256', drebuild($one, $diff['body'])) === $two['payload_sha256'], 'the rebuilt target is the signed one, with the flags that were removed');
$d = json_decode($diff['body'], true);
dcheck($d['kind'] === 'madar-config-delta' && $d['delta']['baseGeneration'] === (int) $one['generation'] && $d['delta']['targetGeneration'] === (int) $two['generation'] && $d['delta']['channel'] === 'play' && m3CanonicalJson($d['target']['manifest']) === $two['manifest_json'], 'it names its base, target and channel');
dcheck(m3VerifyBytes(m3CanonicalJson($d['delta']), $d['signature'], m3KeyRow($db, 'delta-key')['jwk']), 'it is signed');
// Whoever does not ask, or asks from elsewhere, gets the complete release.
foreach ([[], ['delta' => false, 'base' => $one['manifest_sha256']], ['delta' => true], ['delta' => true, 'base' => str_repeat('0', 64)], ['delta' => true, 'base' => "x' OR 1"], ['delta' => '1', 'base' => $one['manifest_sha256']], $from($two)] as $case) dcheck($ask($case)['body'] === $full['body'], 'the complete release for ' . json_encode($case));
dcheck($ask($from($one), $full['headers']['ETag'])['status'] === 304, 'nothing new is still nothing');
dcheck($ask($from($one), null, ['channel' => 'dev'])['status'] === 404, 'another channel gets nothing');

// A device that missed several releases, and one that missed too many.
$rows = [$one, $two];
for ($i = 0; $i < 5; $i++) $rows[] = $publish(static function (array &$b) use ($i): void { $b['home']['sections'][0]['title'] = ['ar' => "نسخة $i", 'en' => "Version $i"]; });
$last = end($rows);
dcheck(($ask($from($one))['delta'] ?? false) === false, 'seven releases behind gets the complete one');
foreach (array_slice($rows, 1, 5) as $row) dcheck(hash('sha256', drebuild($row, $ask($from($row))['body'])) === $last['payload_sha256'], 'from generation ' . $row['generation']);
dcheck((int) $db->query('SELECT COUNT(DISTINCT target_generation) FROM m3_release_deltas')->fetchColumn() === 1, 'only differences to the live release are kept');
dcheck(count(m3DeltaList($db, (int) $last['generation'])) === 5 && m3DeltaList($db, (int) $last['generation'])[0]['bytes'] < m3DeltaList($db, (int) $last['generation'])[0]['full'], 'the page can say what they save');

// Going back is a higher generation, and has its difference too.
$back = m3RollbackTo($db, $owner, (int) $two['generation'])['release'];
dcheck((int) $back['generation'] > (int) $last['generation'] && hash('sha256', drebuild($last, $ask($from($last))['body'])) === $back['payload_sha256'], 'a rollback');

// Another channel never supplies a base, and neither does a revoked release or another build window.
$dev = $publish(null, 'dev');
dcheck($db->query('SELECT COUNT(*) FROM m3_release_deltas WHERE target_generation = ' . (int) $dev['generation'])->fetchColumn() == 0, 'no difference across channels');
$next = $publish(static function (array &$b): void { $b['design']['tokens']['baseTextScale'] = 100; }, 'play', 8);
dcheck(($ask($from($back), null, ['build' => 8])['delta'] ?? false) === true && $ask($from($back), null, ['build' => 7])['status'] === 404, 'the build window decides first');

// Steps that do not lead to the signed target are never signed (here the stored target names another payload).
$wrong = ['payload_sha256' => str_repeat('0', 64)] + m3ReleaseRow($db, (int) $next['generation']);
dcheck(m3DeltaBuildInTransaction($db, $wrong) === [], 'every difference is proven before it is signed');
// A damaged row, and a key that is no longer good: the complete release, not an error.
$whole = $ask([], null, ['build' => 8])['body'];
$db->exec("UPDATE m3_release_deltas SET ops_json = '[]'");
dcheck($ask($from($back), null, ['build' => 8])['body'] === $whole, 'damaged steps are not sent');
m3DeltaBuildInTransaction($db, m3ReleaseRow($db, (int) $next['generation']));
dcheck(($ask($from($back), null, ['build' => 8])['delta'] ?? false) === true, 'they can be made again');
$db->exec("UPDATE m3_release_deltas SET signature = 'AAAA'");
dcheck($ask($from($back), null, ['build' => 8])['body'] === $whole, 'nor a wrong signature');
// No key on the server when the release goes live: the release still goes out.
$made = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'test');
putenv('MADAR_M3_SIGNING_KEY');
$noKey = m3ActivateRelease($db, $owner, (int) $made['release']['generation'])['release'];
dcheck($noKey['status'] === 'published' && $ask($from($next))['status'] === 200 && !isset($ask($from($next))['delta']), 'without the key the complete release is served');
putenv("MADAR_M3_SIGNING_KEY=$dir/k.pem");

// A change so wide that a difference saves nothing.
$wide = $publish(static function (array &$b): void {
    $section = $b['home']['sections'][0];
    foreach (range(0, count($b['home']['shortcuts']) - 1) as $i) $b['home']['shortcuts'][$i]['label'] = ['ar' => bin2hex(random_bytes(30)), 'en' => bin2hex(random_bytes(30))];
    $b['search']['hiddenIds'] = array_map(static fn (int $n): string => 'x-' . bin2hex(random_bytes(30)), range(1, 400));
});
dcheck(!isset($ask($from($noKey))['delta']) && strlen($ask($from($noKey))['body']) > 25000, 'a difference that saves nothing is not made');
echo "m3_delta_test passed\n";
