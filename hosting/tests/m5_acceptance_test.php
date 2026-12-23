<?php
declare(strict_types=1);
/* M5-08: the acceptance table tells the truth about itself: the plan's own list, tests and pages that exist, and limits that are said.
   The plan is kept in the records tree: give its path as the first argument to compare with it. Without it the test says that it did not. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/../admin/m5-acceptance.php';
function mv(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$root = dirname(__DIR__, 2);
$index = (string) file_get_contents("$root/hosting/admin/index.php");
$page = static fn (string $p): bool => preg_match("/'" . $p . "' => '|sections\\['" . $p . "'\\]/", $index) === 1;
$tests = static function (string $name, array $files) use ($root): void {
    mv($files !== [] && $files === array_values(array_unique($files)), "$name: tests, each once");
    foreach ($files as $f) mv(is_file("$root/$f"), "$name: $f exists");
};

$matrix = m5AcceptanceMatrix();
mv(array_column($matrix, 'req') === M5_REQUIREMENTS && count(M5_REQUIREMENTS) === 22, 'one row for each of the 22, in the plan\'s order');
$plan = $argv[1] ?? "$root/docs/ADMIN_PANEL_UPGRADE_MASTER_PLAN.md";
mv(!isset($argv[1]) || is_file($plan), 'the plan that was named exists');
if ($compared = is_file($plan)) {
    $text = (string) file_get_contents($plan);
    $from = (int) strpos($text, '### M5 ');
    preg_match_all('/^- \[[ x]\] \*\*(REQ-\d{3})\*\*/m', substr($text, $from, (int) strpos($text, '**GATE-M5**', $from) - $from), $found);
    mv($found[1] === M5_REQUIREMENTS, 'the list is the plan\'s own');
}
$delta = m5AcceptanceDelta();
mv($delta['req'] === 'REQ-142' && !in_array('REQ-142', M5_REQUIREMENTS, true), 'REQ-142 stands apart');
foreach ([...$matrix, $delta] as $r) {
    $name = $r['req'];
    foreach (['title', 'negative', 'undo', 'limits'] as $field) mv(trim($r[$field]) !== '', "$name: $field");
    mv(preg_match('/^0[1-7]$/', $r['batch']) === 1 && in_array($r['build'], M5_BUILDS, true) && in_array($r['result'], M5_VERDICTS, true), "$name: known words");
    mv($page($r['page']), "$name: {$r['page']} is a page of the dashboard");
    $tests($name, $r['tests']);
    mv(array_filter($r['tests'], static fn (string $f): bool => str_starts_with($f, 'hosting/')) !== [], "$name: proved on the server");
    mv($r['build'] !== 7 || array_filter($r['tests'], static fn (string $f): bool => str_starts_with($f, 'apps/')) !== [], "$name: what the coming app shows is proved in the app");
    mv($r['result'] !== 'PASS' && (str_contains($r['limits'], 'NOT_RUN') || $r['result'] === 'DEFERRED'), "$name: no phone and no production yet, and it says so");
}
mv(array_column(array_filter($matrix, static fn (array $r): bool => $r['result'] === 'DEFERRED'), 'req') === ['REQ-121'], 'only the measurement that waits for DEC-04 is deferred');
foreach (m5AcceptanceGate() as $g) $tests('gate: ' . $g['clause'], $g['tests']);
mv(count(m5AcceptanceGate()) === 8, 'every clause of the gate');

$known = [...M5_REQUIREMENTS, 'REQ-142'];
$list = m5AcceptanceOwnerList();
mv(count($list) === count(array_unique(array_column($list, 'ability'))), 'no ability twice');
foreach ($list as $r) mv($page($r['page']) && in_array($r['build'], M5_BUILDS, true) && in_array($r['req'], $known, true), "{$r['ability']}: a page, a version and a requirement");
foreach (['media_center', 'publication', 'campaigns', 'screens', 'app_look', 'm3_release'] as $p) mv(in_array($p, array_column($list, 'page'), true), "$p is on the owner's list");
foreach (m5AcceptanceContracts() as $c) {
    $code = '';
    foreach (glob("$root/hosting/admin/*.php") as $f) $code .= file_get_contents($f);
    mv(is_file("$root/{$c['file']}") && $c['rule'] !== '', $c['name']);
    foreach ($c['functions'] as $f) mv(str_contains($code, "function $f("), "{$c['name']}: $f() exists");
}
echo 'm5_acceptance_test passed', $compared ? ', compared with the plan' : ' (the plan is not in this tree: NOT compared)', "\n";
