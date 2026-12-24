<?php
declare(strict_types=1);
/* M7-08: the last table tells the truth about itself: the plan's own lists, files and pages that exist, no family twice, a delay never counted as a success, and switches that are closed.
   The plan is kept in the records tree: give its path as the first argument to compare with it. Without it the test says that it did not. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/../admin/ops-acceptance.php';
function av(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$root = dirname(__DIR__, 2);
$code = '';
foreach (glob("$root/hosting/admin/*.php") as $f) $code .= file_get_contents($f);
$page = static fn (string $p): bool => preg_match("/'" . $p . "' => '|sections\\['" . $p . "'\\]/", $code) === 1;
$tests = static function (string $name, array $files) use ($root): void { av($files !== [] && $files === array_values(array_unique($files)), "$name: tests, each once"); foreach ($files as $f) av(is_file("$root/$f"), "$name: $f exists"); };

$matrix = opsAcceptanceMatrix();
av(array_column($matrix, 'req') === M7_REQUIREMENTS, 'one row for each of the 7, in the plan\'s order');
foreach ($matrix as $r) {
    foreach (['title', 'negative', 'undo', 'limits'] as $field) av(trim($r[$field]) !== '', "{$r['req']}: $field");
    av(preg_match('/^0[1-7]$/', $r['batch']) === 1 && in_array($r['result'], M7_VERDICTS, true), "{$r['req']}: known words");
    if ($r['result'] === 'DEFERRED') { av($r['tests'] === [] && $r['page'] === '' && str_contains($r['limits'], 'قرار'), "{$r['req']}: nothing is claimed for it"); continue; }
    av($page($r['page']), "{$r['req']}: a page of the dashboard");
    $tests($r['req'], $r['tests']);
    av($r['result'] !== 'PASS' && str_contains($r['limits'], 'NOT_RUN'), "{$r['req']}: neither production nor a phone yet, and it says so");
}
av(array_column(array_filter($matrix, static fn (array $r): bool => $r['optional']), 'req') === ['REQ-039', 'REQ-070', 'REQ-107', 'REQ-143'], 'the four options stand apart from the three that are the milestone');
av(!is_file("$root/hosting/admin/analytics.php") && preg_match('/google-analytics|gtag\(|firebase_analytics/i', $code) === 0, 'and no analytics was built');
foreach (opsAcceptanceGate() as $g) { $tests('gate: ' . $g['clause'], $g['tests']); av(in_array($g['result'], M7_VERDICTS, true) && ($g['result'] === 'PASS' || $g['note'] !== ''), "gate: {$g['clause']}: a limit is said"); }
av(count(opsAcceptanceGate()) === 8, 'every clause of the gate');

$list = opsAcceptanceOwnerList();
av(count($list) === count(array_unique(array_column($list, 'ability'))) && array_diff(M7_REQUIREMENTS, array_column($list, 'req')) === [], 'the owner\'s list: nothing twice, every requirement reached');
foreach ($list as $r) av(in_array($r['reach'], M7_REACH, true) && ($r['page'] === '' ? $r['reach'] === 'decision' : $page($r['page'])), "{$r['ability']}: a page, and how it reaches people");
foreach (opsAcceptanceActivation() as $s) av($s['now'] === 'مقفول' && $s['needs'] !== '' && $s['cost'] !== '', "{$s['ability']}: closed today, what it needs and what it costs");
foreach (['MADAR_M7', 'MADAR_M7_GITHUB'] as $switch) {
    av(str_contains((string) json_encode(opsAcceptanceActivation(), JSON_UNESCAPED_UNICODE), $switch), "$switch is named");
    av(preg_match_all("/getenv\\('$switch'\\)( ?[!=]== ?'1')?/", $code, $m) > 0 && !in_array('', $m[1], true), "$switch is closed unless it is exactly 1, everywhere it is read");
}

// The whole plan
$review = opsPlatformReview(); $c = opsPlatformCoverage();
av($c['families'] === 127 && $c['boundaries'] === 12 && $c['eligible'] === 115 && array_diff(OPS_BOUNDARIES, array_keys($review)) === [], 'the plan\'s own arithmetic: 127 less 12 is 115');
av(array_count_values(array_column($review, 0)) == ['M1' => 28, 'M2' => 8, 'M3' => 24, 'M4' => 29, 'M5' => 22, 'M6' => 9, 'M7' => 7], 'as many families in each phase as the plan has');
av($c['deferred'] === ['REQ-070', 'REQ-121', 'REQ-204'] && array_sum($c['verdicts']) === 127, 'three wait for a decision: ' . implode(' ', $c['deferred']));
av([$c['controlled'], $c['served'], $c['accepted']] === [114, 111, 112], 'the counts: ' . json_encode($c));
av(str_contains(OPS_TARGET, 'هدف مشروط'), 'a target is not a result');
foreach (opsOpenGaps() as $g) av(preg_match('/^M[1-6]$/', $g['phase']) === 1 && $g['gap'] !== '' && $g['needs'] !== '', 'a gap has a phase and what it needs');

$plan = $argv[1] ?? "$root/docs/ADMIN_PANEL_UPGRADE_MASTER_PLAN.md";
av(!isset($argv[1]) || is_file($plan), 'the plan that was named exists');
if ($compared = is_file($plan)) {
    $text = (string) file_get_contents($plan);
    foreach (range(1, 7) as $n) {
        $from = (int) strpos($text, "### M$n ");
        preg_match_all('/^- \[[ x]\] \*\*(REQ-\d{3})\*\*/m', substr($text, $from, (int) strpos($text, "**GATE-M$n**", $from) - $from), $found);
        $mine = array_keys(array_filter($review, static fn (array $r): bool => $r[0] === "M$n"));
        av(array_diff($found[1], $mine) === [] && array_diff($mine, $found[1]) === [], "M$n: the plan's own families");
    }
    preg_match_all('/^\| (REQ-\d{3}).*? · \*\*([FPNX])\/[HD]\*\*/m', $text, $rows);
    $state = array_combine($rows[1], $rows[2]);
    av(count($state) === 127, 'the matrix of the plan was read: ' . count($state));
    av(array_keys($state, 'N', true) === array_map(static fn (string $n): string => "REQ-$n", explode(' ', OPS_NOT_CONTROLLED_THEN)) && array_keys($state, 'X', true) === OPS_BOUNDARIES, 'what was not controlled then, and the boundaries, are the plan\'s');
}
echo 'ops_acceptance_test passed', $compared ? ', compared with the plan' : ' (the plan is not in this tree: NOT compared)', "\n";
