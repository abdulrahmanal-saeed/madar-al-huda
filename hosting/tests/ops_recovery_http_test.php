<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-02 over real HTTP: the owner runs the drill from the page, and the live store is the same file afterwards. */
function oh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1', 'MADAR_M7=1'] as $e) putenv($e);
$site = new M4Site('ops-recovery');
$site->enrol();
$say = static fn (string $m) => $m . ': ' . $site->status . ' ' . $site->complaints();
$page = $site->get('section=ops_recovery');
oh($site->status === 200 && substr_count($page, '<li class="ops-card') === 8 && str_contains($page, 'لا شيء مؤكد') && str_contains($page, 'لم تُجرَ أي تجربة'), $say('nothing is copied and nothing was tried'));
oh(str_contains($page, 'النسخة تُحذف بعد 90 يومًا') && str_contains($page, 'تبقى آخر 5 فقط'), 'the page says how long a copy is kept');
oh(preg_match_all('/name="action" value="(ops_[a-z_]+)"/', $page, $m) === 1 && $m[1] === ['ops_drill'], 'the only button is the drill');
$library = $site->db()->query('SELECT * FROM library')->fetchAll();
$page = $site->submit('section=ops_recovery', ['value="ops_drill"']);
oh($site->status === 200 && str_contains($page, 'نجحت التجربة') && substr_count($page, '✓') === 8 && !str_contains($page, '✗'), $say('the drill passes'));
oh($site->db()->query('SELECT * FROM library')->fetchAll() === $library, 'the live library was not touched');
oh((int) $site->db()->query("SELECT COUNT(*) FROM audit WHERE action = 'ops_drill'")->fetchColumn() === 1 && array_diff(scandir("{$site->tmp}/.madar-admin/ops-lab"), ['.', '..', 'drill.lock']) === [], 'it is in the audit log and left nothing');
$form = M4Site::form($page, 'value="ops_drill"');
$site->db()->exec("UPDATE users SET role = 'reviewer' WHERE id = 1");
oh(!str_contains($site->get('section=ops_recovery'), 'ops-card'), $say('another role does not see it'));
$site->send('section=ops_recovery', $form[1]);
oh((int) $site->db()->query('SELECT COUNT(*) FROM ops_drills')->fetchColumn() === 1, 'nor can it run a drill');
$site->close();
echo "PASS ops recovery http\n";
