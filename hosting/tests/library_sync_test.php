<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/library-sync.php';

function check(bool $value, string $message): void {
    if (!$value) throw new RuntimeException($message);
}

$payload = [
    'version' => 1, 'schemaVersion' => 2,
    'library' => ['articles' => [['text' => str_repeat('عربي', 100000)]], 'fiqh' => []],
    'adhkar' => ['daily' => ['entries' => [1, 2, 3]]],
    'appearance' => ['theme' => ['color' => '#fff']],
];
$manifest = libraryV2Manifest($payload);
check($manifest['protocol'] === 2, 'protocol');
check($manifest['bytes'] > LIBRARY_V2_PART_BYTES, 'large section fixture');
$rebuilt = [];
foreach ($manifest['sections'] as $section) {
    $body = '';
    foreach ($section['parts'] as $i => $hash) {
        $chunk = libraryV2Part($payload, $section['id'], $i, $hash);
        check(is_string($chunk) && strlen($chunk) <= LIBRARY_V2_PART_BYTES, 'part bound');
        check(hash('sha256', $chunk) === $hash, 'part checksum');
        $body .= $chunk;
    }
    check(strlen($body) === $section['bytes'] && hash('sha256', $body) === $section['hash'], 'section checksum');
    $value = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    $path = $section['path'];
    if (count($path) === 1) $rebuilt[$path[0]] = $value;
    else $rebuilt[$path[0]][$path[1]] = $value;
}
check($payload === $rebuilt, 'exact bilingual round trip');
$updated = $payload;
$updated['library']['articles'][0]['text'] .= 'updated';
$next = libraryV2Manifest($updated);
$byId = array_column($next['sections'], null, 'id');
foreach ($manifest['sections'] as $section) {
    if ($section['path'] === ['library', 'articles']) {
        check($section['hash'] !== $byId[$section['id']]['hash'], 'changed section');
        $last = count($section['parts']) - 1;
        check(libraryV2Part($updated, $section['id'], $last, $section['parts'][$last]) === null, 'stale part rejected');
    } else {
        check($section === $byId[$section['id']], 'unchanged section stable');
    }
}
check(libraryV2Part($payload, str_repeat('a', 64), 0, str_repeat('b', 64)) === null, 'unknown part rejected');
try {
    libraryV2Manifest(['large' => str_repeat('x', LIBRARY_V2_MAX_BYTES)]);
    throw new RuntimeException('oversized payload accepted');
} catch (LengthException $expected) {}
echo "Library sync tests passed\n";
