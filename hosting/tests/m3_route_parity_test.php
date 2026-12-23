<?php
declare(strict_types=1);

/*
 * Route registry parity: the PHP publisher and Flutter client must agree on
 * every exact route/feature entry, including canonical Adhkar sub-routes and
 * legacy shared-link aliases.
 */

require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
putenv('MADAR_M3=1');

function m3rp(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$dart = file_get_contents(__DIR__ . '/../../apps/mobile/lib/core/config/m3_config.dart');
if (!is_string($dart)) throw new RuntimeException('Dart config is unreadable');
$start = strpos($dart, 'const m3RouteFeatures = <String, String>{');
$end = $start === false ? false : strpos($dart, '};', $start);
m3rp($start !== false && $end !== false, 'Dart route registry block found');
$block = substr($dart, $start, $end - $start);
preg_match_all("/'([^']+)':\s*'([a-z]+)'/", $block, $matches, PREG_SET_ORDER);
$dartRoutes = [];
foreach ($matches as $match) $dartRoutes[$match[1]] = $match[2];
$phpRoutes = m3RouteRegistry();
ksort($dartRoutes);
ksort($phpRoutes);
m3rp($dartRoutes === $phpRoutes, 'PHP and Dart exact route registries match: ' . json_encode([
    'onlyDart' => array_diff_key($dartRoutes, $phpRoutes),
    'onlyPhp' => array_diff_key($phpRoutes, $dartRoutes),
]));
m3rp(($phpRoutes['/worship/adhkar/morning'] ?? null) === 'adhkar'
    && ($phpRoutes['/worship/adhkar/listen'] ?? null) === 'adhkar'
    && ($phpRoutes['/worship/adhkar/quran-duas'] ?? null) === 'adhkar',
    'canonical Adhkar sub-routes are /worship/adhkar/...');
m3rp(($phpRoutes['/adhkar/morning'] ?? null) === 'adhkar', 'legacy Adhkar routes remain recognized for redirect/guard');
// Build 7 on Google Play knows exactly these. A screen added later must say its first build in M3_ROUTES_SINCE, or phones with an older build refuse the design.
$known = array_keys(array_diff_key($phpRoutes, M3_ROUTES_SINCE));
m3rp(array_diff_key(M3_ROUTES_SINCE, $phpRoutes) === [], 'every numbered screen exists');
m3rp(count($known) === 41 && hash('sha256', implode("\n", $known)) === 'faa5e0c7a549f4a46f526c59a055e2a7e024dbd5aca9212c2626fe8d04ba369f', 'a new screen names its first build in M3_ROUTES_SINCE');
foreach ([
    '/academy/level/1', '/academy/track/1/hifz', '/academy/lesson/lesson-1',
    '/academy/quiz/lesson-1', '/academy/exam/exam-1',
    '/worship/adhkar/group/evening', '/library/s/custom-1',
    '/journeys/ramadan/plan', '/journeys/ramadan/session/1',
] as $dynamic) {
    m3rp(m3IsKnownRoute($dynamic, $phpRoutes), 'dynamic route recognized: ' . $dynamic);
}
foreach (['/admin', '/adhkar/evil', '/academy/level/../../x', '/journeys/..'] as $bad) {
    m3rp(!m3IsKnownRoute($bad, $phpRoutes), 'unsafe route rejected: ' . $bad);
}
echo "M3 route parity checks passed (" . count($phpRoutes) . " exact routes)\n";
