<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-04 over real HTTP: a fault rings the bell on every page, is read, taken, closed and comes back; another role sees only its own; and with M7 off nothing is there. */
function oh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1', 'MADAR_M7=1'] as $e) putenv($e);
$site = new M4Site('ops-inbox');
$site->enrol();
$say = static fn (string $m) => $m . ': ' . $site->status . ' ' . $site->complaints();
$now = time();
$db = $site->db();
$site->get('section=ops_inbox'); oh($site->status === 200, $say('the page opens'));
$fail = static fn (string $id) => $db->prepare("INSERT INTO cloud_jobs(id, kind, status, payload, last_error, created_at, updated_at) VALUES(?, 'backup_db', 'failed', '{}', 'SECRET-ERROR', ?, ?)")->execute([$id, time() - 60, time() - 60]);
$site->get('section=cloud'); $fail('c1');
$page = $site->submit('section=ops_inbox', ['value="ops_inbox_look"']);
oh($site->status === 200 && str_contains($page, 'مهمة تخزين سحابي فشلت') && !str_contains($page, 'SECRET'), $say('the fault is in the list'));
$unread = static function (string $page): int { return preg_match('/<a class="ops-bell"[^>]*aria-label="[^"]*?(\d+)"/', $page, $m) === 1 ? (int) $m[1] : 0; };
$n = $unread($site->get('section=home')); oh($n >= 1 && $unread($site->get('section=articles')) === $n, $say('the bell is on every page'));
$page = $site->get('section=ops_inbox');
// The unread ones are already chosen, so one press reads them all.
$site->submit('section=ops_inbox', ['value="ops_event_read"']);
$page = $site->get('section=ops_inbox');
oh($unread($page) === 0 && str_contains($page, 'مهمة تخزين سحابي فشلت'), $say('all are read and still there'));
$id = (int) $db->query("SELECT id FROM ops_events WHERE key = 'cloud_job:backup_db'")->fetchColumn();
$page = $site->submit("section=ops_inbox&event=$id", ['value="ops_event_ack"']); oh(str_contains($page, 'استلمته. يبقى مفتوحًا'), $say('taken'));
$stale = M4Site::form($page, 'value="ops_event_resolve"');
$fail('c2'); $site->submit('section=ops_inbox', ['value="ops_inbox_look"']);
oh(str_contains($site->send("section=ops_inbox&event=$id", $stale[1]), 'تكرر العطل بعد أن فتحت الصفحة'), $say('an old page cannot close a newer failure'));
$page = $site->submit("section=ops_inbox&event=$id", ['value="ops_event_resolve"'], ['note' => 'أعدت الربط']); oh(str_contains($page, 'أُغلق. لو تكرر') && str_contains($page, 'أعدت الربط'), $say('closed'));
$fail('c3'); $page = $site->submit('section=ops_inbox', ['value="ops_inbox_look"']);
oh($unread($page) === 1 && $db->query("SELECT state || n FROM ops_events WHERE id = $id")->fetchColumn() === 'open3', $say('it came back and rang'));
$page = $site->submit('section=ops_inbox&severity=attention&state=all', ['value="ops_filter_save"'], ['name' => 'متابعة']); oh(str_contains($page, 'حُفظ الفلتر') && str_contains($page, '>متابعة</a>'), $say('a filter is saved'));
oh((int) $db->query("SELECT COUNT(*) FROM audit WHERE action LIKE 'ops_event_%' OR action = 'ops_filter_save'")->fetchColumn() >= 4 && !str_contains((string) json_encode($db->query("SELECT detail FROM audit WHERE action LIKE 'ops_%'")->fetchAll()), 'أعدت'), 'the audit log names the event, not the words');
// The same person as a reviewer, with the saved filter and an old form.
$form = M4Site::form($site->get("section=ops_inbox&event=$id"), 'value="ops_event_ack"');
$db->exec("UPDATE users SET role = 'reviewer' WHERE id = 1");
$page = $site->get('section=ops_inbox&severity=attention&state=all');
oh($site->status === 200 && !str_contains($page, 'مهمة تخزين') && $unread($page) === 0 && str_contains($page, 'ops-bell') && !str_contains($page, 'ops_inbox_look'), $say('a reviewer has a bell and does not see it'));
oh(!str_contains($site->get("section=ops_inbox&event=$id"), 'مهمة تخزين'), 'nor by its address');
$site->send("section=ops_inbox&event=$id", $form[1]);
oh($db->query("SELECT state FROM ops_events WHERE id = $id")->fetchColumn() === 'open', $say('nor can act on it'));
$db->exec("UPDATE users SET role = 'owner' WHERE id = 1");
$db = null; $site->close();
// Off: no bell, no page, and no tables.
putenv('MADAR_M7');
$off = new M4Site('ops-inbox-off'); $off->enrol();
$page = $off->get('section=ops_inbox');
oh(!str_contains($page, 'ops-') && !str_contains($off->get('section=home'), 'ops-bell') && $off->db()->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'ops_%'")->fetchColumn() == 0, 'M7 off leaves no trace');
$off->close();
echo "PASS ops inbox http\n";
