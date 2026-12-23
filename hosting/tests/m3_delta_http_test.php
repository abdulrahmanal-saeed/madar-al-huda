<?php
declare(strict_types=1);

/*
 * M5-03 (REQ-142) over real HTTP: the owner changes the corner of the buttons, and three devices ask — one that knows differences, one
 * that does not, and one that is up to date. With M5_MEASURE=<file> the requests, bytes and time are written there as a table.
 * Synthetic content and a temporary key; the requests carry no person, account or device identity.
 */
require_once __DIR__ . '/m4_http_support.php';
require_once __DIR__ . '/m4_m3_support.php';


m4m3Boot();
putenv('MADAR_M3_SIGNING_KEY=' . $GLOBALS['m4m3Key']['file']);
putenv('MADAR_M3_SIGNING_KEY_ID=m4-key');
$site = new M4Site('m3-delta');
$db = $site->db();
$owner = m4m3Prepare($db);
$change = static function (callable $work) use ($db, $owner): array {
    $draft = m3Draft($db);
    $body = $draft['body'];
    $work($body);
    m3SaveDraft($db, $owner, $body, $draft['revision'], 'http');
    $made = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'http');
    return m3ActivateRelease($db, $owner, (int) $made['release']['generation'])['release'];
};
$one = $change(static function (array &$b): void { $b['home']['enabled'] = true; });
$two = $change(static function (array &$b): void { $b['design']['tokens']['radii']['button'] = $b['design']['tokens']['radii']['button'] === 20 ? 12 : 20; });

$old = 'feed=m3-config&channel=play&platform=android&renderer=flutter&build=7&schema=1';
$new = $old . '&delta=1&base=' . $one['manifest_sha256'];
$ask = static function (string $query, array $headers = []) use ($site): array {
    $start = hrtime(true);
    $body = $site->get($query, $headers);
    return ['status' => $site->status, 'body' => $body, 'ms' => (hrtime(true) - $start) / 1e6, 'head' => implode("\n", $site->headers)];
};
$site->signedIn();
$full = $ask($old);
$delta = $ask($new);
preg_match('/^ETag: (.+)$/mi', $full['head'], $tag);
$same = $ask($new, ['If-None-Match: ' . trim($tag[1])]);
hcheck([$full['status'], $delta['status'], $same['status']] === [200, 200, 304], 'the three answers');
$document = json_decode($delta['body'], false, 512, JSON_THROW_ON_ERROR);
hcheck($document->kind === 'madar-config-delta' && $same['body'] === '', 'a difference, and nothing');
hcheck(hash('sha256', m3CanonicalJson(m3DeltaApply(m3DeltaDocument($one)->payload, $document->ops))) === $two['payload_sha256'], 'the rebuilt release is the live one');
hcheck(m3CanonicalJson(json_decode($full['body'], false)->payload) === m3CanonicalJson(m3DeltaDocument($two)->payload), 'as the complete answer is');
hcheck(str_contains($delta['head'], 'no-store') && str_contains($delta['head'], trim($tag[1])), 'not kept by a cache, same tag');
hcheck(strlen($delta['body']) * 5 < strlen($full['body']), 'a small answer');
// The query must be exactly a device's: anything else is the complete release.
foreach (['&delta=1', '&delta=1&base[]=x', '&delta=true&base=' . $one['manifest_sha256'], '&base=' . $one['manifest_sha256'], '&delta=1&base=' . strtoupper($one['manifest_sha256'])] as $odd) hcheck($ask($old . $odd)['body'] === $full['body'], $odd);
// A server put back to the version before knows neither field: the same request is answered with the complete release.
$db->exec('DROP TABLE m3_release_deltas');
hcheck($ask($new)['body'] === $full['body'], 'no differences on the server');
m3DeltaBuildInTransaction($db, m3ReleaseRow($db, (int) $two['generation']));
hcheck($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());

if (($to = (string) getenv('M5_MEASURE')) !== '') {
    $median = static function (string $query, array $headers = []) use ($ask): float {
        $all = [];
        for ($i = 0; $i < 25; $i++) $all[] = $ask($query, $headers)['ms'];
        sort($all);
        return $all[12];
    };
    $rows = [['answer', 'requests', 'bytes', 'gzip bytes', 'median ms (25, localhost)']];
    foreach ([['difference', $new, [], $delta], ['complete', $old, [], $full], ['304', $new, ['If-None-Match: ' . trim($tag[1])], $same]] as [$name, $query, $headers, $got]) {
        $rows[] = [$name, 1, strlen($got['body']), $got['body'] === '' ? 0 : strlen(gzencode($got['body'], 6)), number_format($median($query, $headers), 1)];
    }
    file_put_contents($to, implode("\n", array_map(static fn (array $r): string => implode("\t", $r), $rows)) . "\n");
}
$site->close();
echo "m3_delta_http_test passed\n";
