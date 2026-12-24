<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';

/* M7-03: built, uploaded, deployed and running are four facts. No source, no claim. GitHub here is a made-up answer; nothing leaves this machine. */
putenv('MADAR_M7=1'); putenv('MADAR_M7_GITHUB');
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
foreach (['publication-admin', 'releases', 'ops-health-view', 'ops-deploys-view'] as $f) require_once "$mediaTmp/site/admin/$f.php";
$db = mproject(['schemaVersion' => 1, 'version' => 1, 'library' => ['articles' => []], 'appearance' => ['sections' => defaultSections()]]);
$now = 1798000000; $owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$sha = static fn (string $c): string => str_repeat($c, 40);
$part = static fn (?int $at = null): array => opsComponent($db, 'dashboard', $at ?? $GLOBALS['now']);
$steps = static fn (array $p): array => array_map(static fn (array $s): string => $s[0], $p['steps']);
$html = static function () use ($db, $owner, &$now): string { ob_start(); opsDeploysView($db, $owner, $now); return (string) ob_get_clean(); };
$folder = opsDeployFolder(); mkdir($folder, 0700, true);
$record = static function (int $run, int $attempt, string $commit, string $state, int $started, ?int $ended, ?array $files = null) use ($folder): void {
    file_put_contents("$folder/$run-$attempt.json", json_encode(['v' => 1, 'component' => 'dashboard', 'commit' => $commit, 'run' => $run, 'attempt' => $attempt, 'started' => $started, 'ended' => $ended, 'state' => $state, 'files' => count($files ?? [])]));
    if ($files !== null) file_put_contents("$folder/$run-$attempt.sha256", implode("\n", array_map(static fn (string $n, string $h): string => "$h  $n", array_keys($files), $files)) . "\n");
};

// ---- No source: nothing is claimed
opsDeployRead($db, $now);
mcheck(opsReader($db, 'server')['code'] === 'no_record' && array_unique(array_values($steps($part()))) === ['unknown'] && $part()['flags'] === [], 'no record: every fact is unknown');
$page = $html();
mcheck(str_contains($page, 'لا يوجد دليل يكفي بعد') && substr_count($page, 'لم تُسجل') === 4 && str_contains($page, 'مقفولة حتى توافق'), 'the page says so');
preg_match_all('/name="action" value="([a-z_]+)"/', $page, $m); sort($m[1]);
mcheck($m[1] === ['ops_deploy_check', 'ops_play_save'] && !str_contains($page, 'api.github.com'), 'no button that deploys or starts a run');

// ---- A deployment that is under way, one that died, and one that ended well
$record(100, 1, $sha('a'), 'started', $now - 60, null);
opsDeployRead($db, $now);
mcheck($steps($part()) === ['built' => 'yes', 'uploaded' => 'yes', 'deployed' => 'wait', 'available' => 'unknown'], 'under way: ' . json_encode($steps($part())));
mcheck($steps($part($now + 3600))['deployed'] === 'no' && $part($now + 3600)['flags'] === ['interrupted'], 'one that never ended');
$site = "$mediaTmp/running"; mkdir($site); file_put_contents("$site/index.php", 'one'); file_put_contents("$site/site.css", 'two');
$prints = ['site.css' => hash('sha256', 'two'), 'index.php' => hash('sha256', 'one')];
$record(100, 1, $sha('a'), 'deployed', $now - 60, $now - 30, $prints);
opsDeployRead($db, $now);
mcheck($steps($part()) === ['built' => 'yes', 'uploaded' => 'yes', 'deployed' => 'yes', 'available' => 'unknown'], 'deployed is not yet «running»');
mcheck(opsDeployVerify($db, $now, $site) === 0 && $steps($part())['available'] === 'yes' && $part()['flags'] === [] && (int) $part()['live']['files'] === 2, 'the files were compared');
mcheck($steps($part($now + 7201))['available'] === 'unknown', 'an old comparison proves nothing now');
mcheck(strlen($part()['live']['print']) === 64 && str_contains($html(), substr($part()['live']['print'], 0, 12)), 'its fingerprint is shown');
// An older page cannot open an ended deployment again.
opsDeployKeep($db, ['key' => 'server:dashboard:100:1', 'source' => 'server', 'component' => 'dashboard', 'commit' => $sha('a'), 'run' => 100, 'attempt' => 1, 'built' => 1, 'state' => 'started', 'at' => $now - 60], $now);
mcheck($part()['live']['commit_sha'] === $sha('a'), 'an ended deployment stays ended');

// ---- Fingerprints that do not match
file_put_contents("$site/index.php", 'edited by hand');
mcheck(opsDeployVerify($db, $now, $site) === 1 && $steps($part())['available'] === 'no' && $part()['flags'] === ['files_differ'], 'an edited file');
unlink("$site/site.css"); mcheck(opsDeployVerify($db, $now, $site) === 2, 'and a missing one');
file_put_contents("$site/index.php", 'one'); file_put_contents("$site/site.css", 'two');
file_put_contents("$folder/100-1.sha256", str_repeat('a', 64) . "  ../../../etc/passwd\n");
mcheck(opsDeployVerify($db, $now, $site) === null, 'a list that names something else is not used');
$record(100, 1, $sha('a'), 'deployed', $now - 60, $now - 30, $prints); opsDeployVerify($db, $now, $site);

// ---- Two runs at once, and the older record arrives late
$record(102, 1, $sha('c'), 'deployed', $now + 100, $now + 200, $prints); opsDeployRead($db, $now + 300);
$record(101, 1, $sha('b'), 'deployed', $now + 50, $now + 90, $prints); opsDeployRead($db, $now + 400);
mcheck($part($now + 400)['live']['commit_sha'] === $sha('c') && !in_array('older_running', $part($now + 400)['flags'], true), 'a late record of an older run changes nothing');
// The older run is deployed again afterwards: it is what runs, and the page says so.
$record(101, 2, $sha('b'), 'deployed', $now + 500, $now + 600, $prints); opsDeployRead($db, $now + 700);
mcheck($part($now + 700)['live']['commit_sha'] === $sha('b') && in_array('older_running', $part($now + 700)['flags'], true), 'a step back is what runs, and is said');
// ---- A failure that went back
$record(103, 1, $sha('d'), 'rolled_back', $now + 800, $now + 900); opsDeployRead($db, $now + 1000);
$p = $part($now + 1000);
mcheck($p['live']['commit_sha'] === $sha('b') && $p['steps']['deployed'][0] === 'no' && $p['steps']['uploaded'][0] === 'yes' && in_array('rolled_back', $p['flags'], true), 'a rollback leaves the earlier one running');
$record(103, 1, $sha('d'), 'rollback_incomplete', $now + 800, $now + 900); opsDeployRead($db, $now + 1000);
mcheck(in_array('rollback_incomplete', $part($now + 1000)['flags'], true), 'one that did not come back whole');

// ---- Records that are not ours
foreach (['200-1.json' => '{"v":1', '201-1.json' => json_encode(['v' => 1, 'component' => 'dashboard', 'commit' => $sha('e'), 'run' => 999, 'attempt' => 1, 'started' => $now, 'ended' => $now, 'state' => 'deployed']),
    '202-1.json' => json_encode(['v' => 1, 'component' => 'dashboard', 'commit' => '<script>', 'run' => 202, 'attempt' => 1, 'started' => $now, 'ended' => $now, 'state' => 'deployed']),
    '203-1.json' => json_encode(['v' => 1, 'component' => 'dashboard', 'commit' => $sha('e'), 'run' => 203, 'attempt' => 1, 'started' => $now + 90000, 'ended' => $now + 90000, 'state' => 'deployed'])] as $name => $text) file_put_contents("$folder/$name", $text);
$r = opsDeployRead($db, $now + 1000);
mcheck($r['unreadable'] === 4 && $r['read'] === 5 && $db->query('SELECT COUNT(*) FROM ops_deploys WHERE run >= 200')->fetchColumn() == 0, 'cut short, renamed, wrong or from the future: ' . json_encode($r));
array_map('unlink', glob("$folder/20[0-3]-*"));

// ---- GitHub: off, then a made-up answer
$db->exec('DELETE FROM ops_deploys'); array_map('unlink', glob("$folder/*"));
$asked = [];
$run = static fn (int $id, string $c, string $status, ?string $end, int $at, string $file = 'hostinger-admin-deploy.yml'): array => ['id' => $id, 'run_attempt' => 1, 'head_sha' => str_repeat($c, 40), 'status' => $status, 'conclusion' => $end, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $at), 'path' => ".github/workflows/$file@main",
    'display_title' => 'SECRET-TITLE', 'actor' => ['login' => 'SECRET-NAME'], 'logs_url' => 'https://api.github.com/x?token=SECRET-TOKEN'];
$runs = []; $jobs = []; $answer = null;
$hub = static function (string $url, array $headers = []) use (&$asked, &$runs, &$jobs, &$answer): array {
    $asked[] = $url;
    mcheck(!preg_grep('/authorization/i', $headers), 'no key is sent');
    if ($answer !== null) return $answer;
    return [200, json_encode(preg_match('~/runs/(\d+)/~', $url, $m) === 1 ? ($jobs[$m[1]] ?? []) : ['workflow_runs' => $runs]), 5, ''];
};
opsDeployTick($db, $now, $hub);
mcheck($asked === [], 'off: nobody is asked');
putenv('MADAR_M7_GITHUB=1');
opsDeployTick($db, $now); mcheck(opsReader($db, 'github') === null, 'a local copy asks nobody by itself');
$runs = [$run(300, 'a', 'completed', 'success', $now - 500), $run(400, 'f', 'completed', 'success', $now - 400, 'mobile-ci.yml'), $run(500, 'b', 'completed', 'success', $now - 300, 'play-aab.yml')];
opsDeployTick($db, $now, $hub);
$p = $part();
mcheck($p['steps']['built'][0] === 'yes' && $p['steps']['uploaded'][0] === 'unknown' && $p['steps']['deployed'][0] === 'unknown' && $p['flags'] === ['green_but_old'] && $p['live'] === null, 'a green run is not a deployment: ' . json_encode($p['steps']));
mcheck($db->query("SELECT group_concat(run) FROM ops_deploys")->fetchColumn() === '300,500', 'other workflows are not kept');
mcheck(!str_contains(json_encode($db->query('SELECT * FROM ops_deploys')->fetchAll()) . $html(), 'SECRET'), 'no titles, names or addresses are kept');
$n = count($asked); opsDeployTick($db, $now + 600, $hub); mcheck(count($asked) === $n, 'not more than every half hour');
// The server confirms it, and then the next run is green with an old site.
$record(300, 1, $sha('a'), 'deployed', $now - 520, $now - 505, $prints); opsDeployRead($db, $now); opsDeployVerify($db, $now, $site);
mcheck($part()['flags'] === [] && $steps($part()) === ['built' => 'yes', 'uploaded' => 'yes', 'deployed' => 'yes', 'available' => 'yes'], 'both agree');
$runs = [$run(301, 'b', 'completed', 'success', $now - 100)]; opsGithubRead($db, $now, $hub);
mcheck($part()['live']['run'] == 300 && $part()['flags'] === ['green_but_old'], 'the site is old in spite of a green run');
// Built well and failed to deploy; and failed before that.
$runs = [$run(302, 'c', 'completed', 'failure', $now - 90)];
$jobs[302] = ['jobs' => [['steps' => [['name' => 'Prepare and validate code-only update', 'conclusion' => 'success'], ['name' => 'Deploy over verified SSH', 'conclusion' => 'failure']]]]];
opsGithubRead($db, $now, $hub);
$p = $part();
mcheck($p['steps']['built'][0] === 'yes' && $p['steps']['deployed'][0] === 'no' && in_array('deploy_failed', $p['flags'], true), 'built, and the deployment failed: ' . json_encode($p));
$runs = [$run(303, 'd', 'completed', 'failure', $now - 80)];
$jobs[303] = ['jobs' => [['steps' => [['name' => 'Prepare and validate code-only update', 'conclusion' => 'failure'], ['name' => 'Deploy over verified SSH', 'conclusion' => 'skipped']]]]];
opsGithubRead($db, $now, $hub); $p = $part();
mcheck($p['steps']['built'][0] === 'no' && in_array('build_failed', $p['flags'], true), 'the build itself failed');
$n = count($asked); opsGithubRead($db, $now, $hub); mcheck(count($asked) === $n + 1, 'a failure is looked into once');
$runs = [$run(304, 'e', 'in_progress', null, $now - 10)]; opsGithubRead($db, $now, $hub);
mcheck($part()['steps']['built'][0] === 'wait', 'a run that is going on');
$runs = [$run(304, 'e', 'completed', 'cancelled', $now - 5)]; opsGithubRead($db, $now, $hub);
mcheck($part()['steps']['built'][0] === 'unknown', 'a cancelled run proves nothing');
// No permission, a limit, and no answer: what was known stays, and the reader says why.
$before = $db->query('SELECT COUNT(*) FROM ops_deploys')->fetchColumn();
foreach ([[[403, '{"message":"Forbidden"}', 5, ''], 'refused'], [[404, '', 5, ''], 'refused'], [[403, '{"message":"API rate limit exceeded"}', 5, ''], 'limited'], [[0, '', 5, 'timeout'], 'timeout'], [[502, '', 5, ''], 'server_error'], [[200, 'x', 5, ''], 'unreadable'], [[200, '{}', 5, ''], 'unreadable']] as [$answer, $code]) {
    mcheck(opsGithubRead($db, $now + 50, $hub) === $code && opsReader($db, 'github')['code'] === $code && (int) opsReader($db, 'github')['ok_at'] === $now, $code);
}
mcheck($db->query('SELECT COUNT(*) FROM ops_deploys')->fetchColumn() === $before && str_contains($html(), 'آخر قراءة ناجحة'), 'nothing is lost by a failed reading');
$n = count($asked); opsDeployTick($db, $now + 3600, $hub); mcheck(count($asked) === $n, 'after a refusal it waits longer');
$answer = null;

// ---- Google Play: only what the owner wrote
$cairo = static fn (int $at): string => (new DateTimeImmutable("@$at"))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d\TH:i');
$good = ['channel' => 'closed', 'state' => 'in_review', 'version' => '1.2.0', 'build' => '8', 'at' => $cairo($now - 3600)];
foreach ([['channel' => 'beta'], ['state' => 'live'], ['version' => 'v8'], ['build' => '0'], ['build' => '8.5'], ['build' => '9999999999'], ['at' => $cairo($now + 86400)], ['at' => 'yesterday'], ['at' => '2020-01-01T00:00']] as $bad) mrefuse(static fn () => opsPlaySave($db, $owner, $bad + $good, $now));
mrefuse(static fn () => opsPlaySave($db, ['id' => 2, 'role' => 'reviewer'], $good, $now), 'المالك');
mcheck(opsPlayChannels($db)['closed']['last'] === null, 'nothing was written by those');
opsPlaySave($db, $owner, ['state' => 'available', 'version' => '1.1.0', 'build' => '7', 'at' => $cairo($now - 9 * 86400)] + $good, $now);
opsPlaySave($db, $owner, $good, $now);
$c = opsPlayChannels($db);
mcheck($c['closed']['available']['build'] == 7 && $c['closed']['last']['build'] == 8 && $c['closed']['last']['state'] === 'in_review', 'a build in review does not take the older one away, and is not available');
mcheck($c['production']['last'] === null && $c['internal']['last'] === null, 'channels are apart');
$page = $html();
mcheck(str_contains($page, '1.1.0 (7)') && str_contains($page, 'عند Google للمراجعة') && substr_count($page, 'لم تُسجل') === 3, 'the page shows both');
opsPlaySave($db, $owner, ['state' => 'halted', 'version' => '1.1.0', 'build' => '7', 'at' => $cairo($now - 1800)] + $good, $now);
mcheck(opsPlayChannels($db)['closed']['available'] === null, 'a halted build is not available any more');

// ---- Every monitoring page belongs to the owner, and is in the menu's list
mcheck(array_values(array_diff(OPS_SECTIONS, OWNER_SECTIONS)) === ['ops_inbox'] && array_keys(OPS_PAGES) === OPS_SECTIONS, 'a monitoring page that other roles could open: ' . implode(', ', array_diff(OPS_SECTIONS, OWNER_SECTIONS)));

// ---- Names, both languages, and the web app's own version
mcheck(array_keys(OPS_COMPONENT_NAMES) === OPS_COMPONENTS && array_keys(OPS_CHANNEL_NAMES) === OPS_CHANNELS && array_keys(OPS_PLAY_NAMES) === OPS_PLAY_STATES && array_diff([...OPS_DEPLOY_DONE, ...OPS_DEPLOY_OPEN], array_keys(OPS_DEPLOY_NAMES)) === [], 'everything has a name');
file_put_contents("$mediaTmp/version.json", '{"app_name":"madar","version":"0.1.0","build_number":"4"}');
mcheck(opsWebVersion("$mediaTmp/version.json")['build'] === '4' && opsWebVersion("$mediaTmp/none.json") === null, 'the web app says its version');
file_put_contents("$mediaTmp/version.json", '{"version":"<b>"}'); mcheck(opsWebVersion("$mediaTmp/version.json") === null, 'and only a version');
putenv('MADAR_M7'); mcheck(!opsGithubEnabled(), 'M7 off turns the reading off too');
echo "PASS ops deploys\n";
