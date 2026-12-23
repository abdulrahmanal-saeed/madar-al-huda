<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-01 over real HTTP and with the real cron worker: the page, its permissions, and the dashboard without M7. */
function oh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1', 'MADAR_M7=1'] as $e) putenv($e);
$site = new M4Site('ops-health');
$site->enrol();
$worker = static function () use (&$site): array { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$site->tmp}/site/admin/publication-worker.php") . ' 2>&1', $out, $code); return [$code, implode("\n", $out)]; };
$say = static fn (string $m) => $m . ': ' . $site->status . ' ' . $site->complaints();

$page = $site->get('section=ops_health');
oh($site->status === 200 && substr_count($page, '<li class="ops-card') === 13 && str_contains($page, 'لم تصل أي نبضة'), $say('thirteen cards before the first run'));
oh(!str_contains($page, 'ops-edge-healthy'), 'nothing is called healthy before it was measured');
oh(str_contains($page, 'href="ops.css?v=') && str_contains($page, 'المراقبة') && preg_match('/<ul id="admin-search-index".*صحة المشروع/su', $page) === 1, 'it is in the menu and in the search');

[$code, $out] = $worker();
$run = json_decode((string) strrchr("\n$out", "\n"), true);
oh($code === 0 && ($run['ok'] ?? false) === true, "the worker does its own work: $out");
$beat = $site->db()->query("SELECT * FROM ops_beats WHERE worker = 'publication'")->fetch();
oh($beat !== false && (int) $beat['ok'] === 1 && (int) $beat['finished_at'] >= (int) $beat['started_at'], 'and leaves its heartbeat');
$states = $site->db()->query('SELECT source, state, code FROM ops_samples')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
oh(count($states) === 12 && $states['database']['state'] === 'healthy' && $states['site']['code'] === 'not_production', 'its checks are kept, and a copy asks nobody outside: ' . json_encode($states));
$page = $site->get('section=ops_health');
oh(str_contains($page, 'ops-edge-healthy') && !str_contains($page, 'لم تصل أي نبضة'), 'the cards follow');
foreach (array_keys($states + ['jobs' => 1]) as $part) { $one = $site->get('section=ops_health&part=' . $part); oh($site->status === 200 && str_contains($one, 'الدليل'), $say("the part $part")); }

// «افحص الآن» as the page sends it, and its place in the audit log
$site->db()->exec('UPDATE ops_samples SET at = at - 100000, since = since - 100000');
oh(str_contains($site->get('section=ops_health'), 'ops-edge-stale'), 'old readings are shown as old');
$page = $site->submit('section=ops_health', ['value="ops_check"']);
oh($site->status === 200 && !str_contains($page, 'ops-edge-stale') && str_contains($page, 'انتهى الفحص'), $say('checked again'));
oh((int) $site->db()->query("SELECT COUNT(*) FROM audit WHERE action = 'ops_check'")->fetchColumn() === 1, 'and written in the audit log');
$form = M4Site::form($page, 'value="ops_check"');
$site->send('section=ops_health', array_map(static fn (array $f): array => $f[0] === 'csrf' ? ['csrf', 'wrong'] : $f, $form[1]));
oh((int) $site->db()->query("SELECT COUNT(*) FROM audit WHERE action = 'ops_check'")->fetchColumn() === 1, 'a forged request does nothing');

// English
$en = $site->get('section=ops_health&lang=en');
$en = $site->get('section=ops_health');
if (str_contains($en, '<html lang="en"')) oh(str_contains($en, 'Project health') && str_contains($en, 'Check now'), 'the page speaks English');
$site->get('section=ops_health&lang=ar');

// A person who is not the owner, and a visitor
$site->db()->exec("UPDATE users SET role = 'editor' WHERE id = 1");
$page = $site->get('section=ops_health');
oh(!str_contains($page, 'ops-cards') && !str_contains($page, 'صحة المشروع'), $say('an editor neither sees the page nor its name'));
$site->send('section=ops_health', $form[1]);
oh((int) $site->db()->query("SELECT COUNT(*) FROM audit WHERE action = 'ops_check'")->fetchColumn() === 1, 'nor can start a check');
$site->db()->exec("UPDATE users SET role = 'owner' WHERE id = 1");
$kept = $site->signedIn([]);
oh(!str_contains($site->get('section=ops_health'), 'ops-cards'), 'a visitor sees nothing');
foreach (['ops.php', 'ops-health.php', 'ops-health-view.php', 'ops-worker.php', 'ops-admin.php'] as $file) oh(!str_contains($site->get("/admin/$file"), 'Fatal') && trim($site->get("/admin/$file")) === '' || $site->status >= 400, "$file says nothing by itself");
$site->close();

// Without M7 the dashboard is the one of M6
putenv('MADAR_M7');
$site = new M4Site('ops-off');
$site->enrol();
$page = $site->get('section=ops_health');
oh(!str_contains($page, 'ops-card') && !str_contains($page, 'ops.css') && !str_contains($page, 'المراقبة'), 'no page, no style, no menu');
[$code, $out] = $worker();
oh($code === 0 && $site->db()->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'ops_%'")->fetchColumn() == 0, "the worker makes no table: $out");
$site->close();
echo "PASS ops health http\n";
