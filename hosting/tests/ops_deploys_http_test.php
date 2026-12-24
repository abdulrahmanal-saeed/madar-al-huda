<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-03 over real HTTP: a record left by a deployment, the comparison from the page, and a state of Play written by the owner only. */
function oh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1', 'MADAR_M7=1'] as $e) putenv($e);
$site = new M4Site('ops-deploys');
$site->enrol();
$say = static fn (string $m) => $m . ': ' . $site->status . ' ' . $site->complaints();
$page = $site->get('section=ops_deploys');
oh($site->status === 200 && substr_count($page, '<li class="ops-card') === 4 && str_contains($page, 'لا يوجد دليل يكفي بعد'), $say('nothing is claimed'));
$folder = "{$site->tmp}/.madar-admin/deploys"; mkdir($folder);
$admin = glob("{$site->tmp}/*/admin/index.php")[0] ?? null; oh($admin !== null, 'the site under test'); $admin = dirname($admin);
$list = ''; foreach (['index.php', 'dashboard.css'] as $n) $list .= hash_file('sha256', "$admin/$n") . "  $n\n";
file_put_contents("$folder/77-1.sha256", $list);
file_put_contents("$folder/77-1.json", json_encode(['v' => 1, 'component' => 'dashboard', 'commit' => str_repeat('ab', 20), 'run' => 77, 'attempt' => 1, 'started' => time() - 90, 'ended' => time() - 60, 'state' => 'deployed', 'files' => 2]));
$page = $site->submit('section=ops_deploys', ['value="ops_deploy_check"']);
oh($site->status === 200 && str_contains($page, 'الملفات الشغالة تطابق آخر نشر') && str_contains($page, 'abababa') && str_contains($page, 'الشغال على الخادم هو آخر ما نُشر'), $say('the running files match'));
file_put_contents("$admin/dashboard.css", "\n/* by hand */", FILE_APPEND);
$page = $site->submit('section=ops_deploys', ['value="ops_deploy_check"']);
oh(str_contains($page, 'ملفات لا تطابق آخر نشر: 1') && str_contains($page, 'يوجد ما لا يتطابق'), $say('an edited file is seen'));
$at = (new DateTimeImmutable('-1 hour', new DateTimeZone('Africa/Cairo')))->format('Y-m-d\TH:i');
$page = $site->submit('section=ops_deploys', ['value="ops_play_save"'], ['channel' => 'closed', 'state' => 'in_review', 'version' => '1.2.0', 'build' => '8', 'at' => $at]);
oh($site->status === 200 && str_contains($page, 'سُجلت حالة Play') && str_contains($page, '1.2.0 (8)'), $say('Play is written down'));
oh((int) $site->db()->query("SELECT COUNT(*) FROM audit WHERE action IN ('ops_play_save', 'ops_deploy_check')")->fetchColumn() === 3, 'all of it is in the audit log');
$form = M4Site::form($page, 'value="ops_play_save"');
$site->db()->exec("UPDATE users SET role = 'reviewer' WHERE id = 1");
oh(!str_contains($site->get('section=ops_deploys'), 'ops-card'), $say('another role does not see it'));
$site->send('section=ops_deploys', $form[1]);
oh((int) $site->db()->query("SELECT COUNT(*) FROM ops_deploys WHERE source = 'owner'")->fetchColumn() === 1, 'nor can it write');
$site->close();
echo "PASS ops deploys http\n";
