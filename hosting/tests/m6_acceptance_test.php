<?php
declare(strict_types=1);
/* M6-08: the acceptance table tells the truth about itself: the plan's own list, tests and pages that exist, tables and columns that exist, and limits
   that are said. The plan is kept in the records tree: give its path as the first argument to compare with it. Without it the test says that it did not. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/../admin/m6-acceptance.php';
function av(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$root = dirname(__DIR__, 2);
$index = (string) file_get_contents("$root/hosting/admin/index.php");
$code = '';
foreach (glob("$root/hosting/admin/*.php") as $f) $code .= file_get_contents($f);
$page = static fn (string $p): bool => preg_match("/'" . $p . "' => '|sections\\['" . $p . "'\\]/", $index) === 1;
$tests = static function (string $name, array $files) use ($root): void {
    av($files !== [] && $files === array_values(array_unique($files)), "$name: tests, each once");
    foreach ($files as $f) av(is_file("$root/$f"), "$name: $f exists");
};

$matrix = m6AcceptanceMatrix();
av(array_column($matrix, 'req') === M6_REQUIREMENTS && count(M6_REQUIREMENTS) === 9, 'one row for each of the 9, in the plan\'s order');
$plan = $argv[1] ?? "$root/docs/ADMIN_PANEL_UPGRADE_MASTER_PLAN.md";
av(!isset($argv[1]) || is_file($plan), 'the plan that was named exists');
if ($compared = is_file($plan)) {
    $text = (string) file_get_contents($plan);
    $from = (int) strpos($text, '### M6 ');
    preg_match_all('/^- \[[ x]\] \*\*(REQ-\d{3})\*\*/m', substr($text, $from, (int) strpos($text, '**GATE-M6**', $from) - $from), $found);
    av($found[1] === M6_REQUIREMENTS, 'the list is the plan\'s own');
}
foreach ($matrix as $r) {
    $name = $r['req'];
    foreach (['title', 'negative', 'undo', 'limits'] as $field) av(trim($r[$field]) !== '', "$name: $field");
    av(preg_match('/^0[1-7]$/', $r['batch']) === 1 && in_array($r['build'], M6_BUILDS, true) && in_array($r['result'], M6_VERDICTS, true), "$name: known words");
    av($page($r['page']), "$name: {$r['page']} is a page of the dashboard");
    $tests($name, $r['tests']);
    av(in_array('hosting/tests/m6_owner_journey_test.php', $r['tests'], true), "$name: part of the owner's one journey");
    av($r['build'] !== 9 || array_filter($r['tests'], static fn (string $f): bool => str_starts_with($f, 'apps/')) !== [], "$name: what the coming app shows is proved in the app");
    av($r['result'] !== 'PASS' && str_contains($r['limits'], 'NOT_RUN'), "$name: no production yet, and it says so");
}
av(str_contains(M6_REACH, '111/115') && str_contains(M6_REACH, 'تقدير'), 'the reach is an estimate');
foreach (m6AcceptanceGate() as $g) $tests('gate: ' . $g['clause'], $g['tests']);
av(count(m6AcceptanceGate()) === 8, 'every clause of the gate');

$list = m6AcceptanceOwnerList();
av(count($list) === count(array_unique(array_column($list, 'ability'))), 'no ability twice');
foreach ($list as $r) av($page($r['page']) && in_array($r['build'], M6_BUILDS, true) && in_array($r['req'], M6_REQUIREMENTS, true), "{$r['ability']}: a page, a version and a requirement");
av(array_diff(M6_REQUIREMENTS, array_column($list, 'req')) === [], 'the owner\'s list reaches every requirement');

$steps = m6AcceptanceActivation();
foreach ($steps as $s) av($s['now'] === 'مقفول' && $s['needs'] !== '' && $s['privacy'] !== '', "{$s['ability']}: closed today, and what it needs");
foreach (['DEC-06', 'DEC-08', 'Firebase', 'Data safety', 'cron'] as $word) av(str_contains((string) json_encode($steps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $word), "$word is named");
foreach (['MADAR_M6', 'MADAR_NEWS_LIVE', 'MADAR_SUPPORT_RETENTION'] as $switch) av(preg_match_all("/getenv\\('$switch'\\)( ?[!=]== ?'1')?/", $code, $m) > 0 && !in_array('', $m[1], true), "$switch is closed unless it is exactly 1, everywhere it is read");

foreach (m6AcceptanceContracts() as $c) {
    av(is_file("$root/{$c['file']}") && $c['rule'] !== '', $c['name']);
    foreach ($c['functions'] as $f) av(str_contains((string) file_get_contents("$root/{$c['file']}"), "function $f("), "{$c['name']}: $f() exists");
}
foreach (m6AcceptanceEvents() as $e) {
    av(preg_match('/CREATE TABLE IF NOT EXISTS ' . $e['table'] . ' ?\((.*)/', $code, $m) === 1 && $e['never'] !== '', "{$e['event']}: a table that exists, and what to leave out");
    foreach ($e['count'] as $column) av(preg_match('/\b' . $column . ' (?:TEXT|INTEGER)/', $m[1]) === 1, "{$e['table']}.$column exists");
    av(array_intersect($e['count'], ['contact', 'email', 'code', 'ref', 'actor', 'owner', 'approved_by', 'verified_how', 'reference', 'note']) === [], "{$e['event']}: nothing about a person");
}
echo 'm6_acceptance_test passed', $compared ? ', compared with the plan' : ' (the plan is not in this tree: NOT compared)', "\n";
