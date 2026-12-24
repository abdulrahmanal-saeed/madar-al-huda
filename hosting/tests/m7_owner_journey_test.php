<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/*
 * M7-08: the whole of M7 on ONE store, over real HTTP, with the real worker and only through what the owner can press.
 * The worker stops: the cards grow old and the bell rings. The owner goes from the bell to the event, to the reason and to what to do, and no step asks
 * for the database. A copy is restored apart from the live store. The worker returns: green again, and the event closes by itself.
 * A deployment whose files do not match, and one that was rolled back. A book whose draft changed after its review.
 * At the end every answer is searched for what must never be shown. Made-up data: nothing leaves this computer. The menu and the rights: m7_menu_test.
 */
function m7j(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1', 'MADAR_M7=1'] as $e) putenv($e);
$secrets = ['ENV-KEY-71X', 'JOB-ERROR-72X', 'TICKET-TEXT-73X', 'someone74x@example.test', 'PROOF-75X', 'RUN-NAME-76X'];
putenv("MADAR_M7_SYNTHETIC_KEY={$secrets[0]}");
$site = new M4Site('m7journey');
$site->enrol();
$db = $site->db();
$say = static fn (string $m): string => $m . ': ' . $site->status . ' ' . $site->location() . ' ' . $site->complaints();
$seen = [];   // every monitoring answer, for the search at the end
$open = static function (string $query) use ($site, &$seen, $say): string { $page = $site->get($query); m7j($site->status === 200, $say($query)); return $seen[] = $page; };
$press = static function (string $query, string $button, array $values = []) use ($site, &$seen): string { return $seen[] = $site->submit($query, ['value="' . $button . '"'], $values); };
$worker = static function () use ($site): array { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$site->tmp}/site/admin/publication-worker.php") . ' 2>&1', $out, $code); return [$code, implode("\n", $out)]; };
$bell = static fn (string $page): int => preg_match('/<a class="ops-bell"[^>]*aria-label="[^"]*?(\d+)"/', $page, $m) === 1 ? (int) $m[1] : 0;
$link = static function (string $page, string $needle): string { preg_match_all('/href="\.\/\?([^"]+)"/', $page, $m); foreach ($m[1] as $h) if (str_contains($h, $needle)) return html_entity_decode($h); return ''; };
$live = static fn (): string => hash('sha256', json_encode($db->query('SELECT * FROM library')->fetchAll()) . json_encode($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND (name LIKE 'publication%' OR name LIKE 'notify%') ORDER BY name")->fetchAll()));

// ---- 1. The worker works, then stops
[$code, $out] = $worker(); m7j($code === 0, "the worker runs: $out");
$page = $open('section=ops_health');
m7j(preg_match_all('/<li class="ops-card[^>]*ops-edge-healthy/', $page) >= 2 && !str_contains($page, 'ops-edge-stale'), 'measured, and nothing is old');
m7j(preg_match('/ops-sum-healthy/', $page) !== 1, 'parts that are not known keep the whole from being called healthy');
$before = $live();
$db->exec('UPDATE ops_beats SET started_at = started_at - 90000, finished_at = finished_at - 90000');
$db->exec('UPDATE ops_samples SET at = at - 90000, since = since - 90000');
$db->exec('UPDATE ops_readers SET at = at - 90000');
$page = $open('section=ops_health');
m7j(preg_match_all('/<li class="ops-card[^>]*ops-edge-stale/', $page) >= 5 && !str_contains($page, 'ops-edge-healthy') && str_contains($page, 'ops-edge-down'), 'without the worker no card stays green, and one says why');

// ---- 2. From the bell to the reason, with links only
$home = $open('section=home');
m7j($bell($home) >= 1, 'the bell rings on the first page the owner opens');
$to = $link($home, 'section=ops_inbox'); m7j($to !== '', 'and it is a link');
$inbox = $open($to);
$id = (int) $db->query("SELECT id FROM ops_events WHERE key = 'health:jobs' AND state = 'open'")->fetchColumn();
m7j($id > 0 && str_contains($inbox, "event=$id"), 'the stopped worker is one event of the list');
m7j((int) $db->query("SELECT COUNT(*) FROM ops_events WHERE key = 'readings_old' AND state = 'open'")->fetchColumn() === 0, 'and not one more for every card that grew old because of it');
$event = $open("section=ops_inbox&event=$id");
$part = $link($event, 'section=ops_health&amp;part=jobs') ?: $link($event, 'part=jobs'); m7j($part !== '', 'the event leads to its evidence');
$why = $open($part);
m7j(str_contains($why, 'ما تفعله') && str_contains($why, 'ops-sum-down') && str_contains($why, 'آخر فحص'), 'the reason, what to do and since when, all on one page');
$press("section=ops_inbox&event=$id", 'ops_event_ack');
m7j($db->query("SELECT state FROM ops_events WHERE id = $id")->fetchColumn() !== 'resolved', $say('taking it does not close it'));

// ---- 3. A restore that never touches the live store
$page = $press('section=ops_recovery', 'ops_drill');
m7j($site->status === 200 && str_contains($page, 'نجحت التجربة') && !str_contains($page, '✗'), $say('a copy comes back whole'));
m7j($live() === $before, 'and the live store is as it was');

// ---- 4. The worker returns
[$code, $out] = $worker(); m7j($code === 0, "the worker is back: $out");
$page = $open('section=ops_health');
m7j(!str_contains($page, 'ops-edge-stale') && !str_contains($page, 'ops-edge-down') && str_contains($page, 'ops-edge-healthy'), 'the cards are new again');
$open('section=ops_inbox');
$e = $db->query("SELECT state, resolved_by FROM ops_events WHERE id = $id")->fetch();
m7j($e['state'] === 'resolved' && (int) $e['resolved_by'] === 0, 'the event closed by itself, and says so: ' . json_encode($e));
m7j(str_contains($open("section=ops_inbox&event=$id"), 'ops-'), 'its story stays');

// ---- 5. A deployment that does not match, and one that went back
$folder = "{$site->tmp}/.madar-admin/deploys"; @mkdir($folder);
$admin = "{$site->tmp}/site/admin";
$record = static function (int $run, string $state, int $ago) use ($folder, $admin, $secrets): void {
    $list = ''; foreach (['index.php', 'dashboard.css'] as $n) $list .= hash_file('sha256', "$admin/$n") . "  $n\n";
    file_put_contents("$folder/$run-1.sha256", $list);
    file_put_contents("$folder/$run-1.json", json_encode(['v' => 1, 'component' => 'dashboard', 'commit' => str_repeat(dechex($run % 16), 40), 'run' => $run, 'attempt' => 1, 'started' => time() - $ago - 30, 'ended' => time() - $ago, 'state' => $state, 'files' => 2, 'note' => $secrets[5]]));
};
$record(70, 'deployed', 600);
m7j(str_contains($press('section=ops_deploys', 'ops_deploy_check'), 'الملفات الشغالة تطابق آخر نشر'), $say('what runs is what was deployed'));
$css = (string) file_get_contents("$admin/dashboard.css");
file_put_contents("$admin/dashboard.css", "\n/* by hand */", FILE_APPEND);
m7j(str_contains($press('section=ops_deploys', 'ops_deploy_check'), 'ملفات لا تطابق آخر نشر: 1'), $say('a file changed by hand is seen'));
m7j(str_contains($press('section=ops_inbox', 'ops_inbox_look'), 'event=') && $db->query("SELECT severity FROM ops_events WHERE key = 'deploy:dashboard:files_differ' AND state = 'open'")->fetchColumn() === 'urgent', 'and it is an urgent event');
file_put_contents("$admin/dashboard.css", $css);
$record(71, 'rolled_back', 60);
$page = $press('section=ops_deploys', 'ops_deploy_check');
m7j(!str_contains($page, 'ملفات لا تطابق آخر نشر') && preg_match('/الشغال الآن(?:(?!<\/section>).)*6666666/su', $page) === 1, $say('after a rollback the page names the version that runs'));
$press('section=ops_inbox', 'ops_inbox_look');
$flags = $db->query("SELECT key, state FROM ops_events WHERE key LIKE 'deploy:dashboard:%'")->fetchAll(PDO::FETCH_KEY_PAIR);
m7j(($flags['deploy:dashboard:files_differ'] ?? '') === 'resolved' && ($flags['deploy:dashboard:rolled_back'] ?? '') === 'open', 'the difference is over, and the rollback is told: ' . json_encode($flags));

// ---- 6. What is confirmed is what was reviewed
$site->send(...M4Site::form($open('section=books'), 'value="book_new"'));
preg_match('/id=(bk-[a-f0-9]{12})/', $site->location(), $m); $at = "section=books&id={$m[1]}";
$pdf = "%PDF-1.4\n2 0 obj\n<< /Type /Pages /Count 3 >>\nendobj\n9 0 obj\n<< /Length 40000 >>\nstream\n" . str_repeat('made up ', 5000) . "\nendstream\nendobj\nstartxref\n9\n%%EOF\n";
$token = static fn (): array => ['csrf' => M4Site::csrf($site->get('section=media_center'))];
$up = $site->multipart('section=media_center', $token() + ['action' => 'media_upload_start', 'name' => 'a.pdf', 'bytes' => (string) strlen($pdf), 'sha256' => hash('sha256', $pdf)], null);
$site->multipart('section=media_center', $token() + ['action' => 'media_upload_chunk', 'uploadId' => $up['uploadId'], 'offset' => '0'], $pdf);
$asset = $site->multipart('section=media_center', $token() + ['action' => 'media_upload_finish', 'uploadId' => $up['uploadId']], null)['asset'] ?? '';
$book = ['title_ar' => 'كتاب وهمي', 'title_en' => 'Made up', 'author_ar' => 'لا أحد', 'author_en' => 'Nobody', 'about_ar' => 'وهمي', 'about_en' => 'Made up', 'category' => 'seerah', 'language' => 'ar', 'file' => $asset, 'basis' => 'licence', 'holder' => 'جهة وهمية', 'proof' => $secrets[4], 'until' => ''];
$save = static function (array $with) use ($site, $at, $book): void {
    $form = M4Site::form($site->get($at), 'value="book_save"'); $new = $with + $book;
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $new)) { $f[1] = $new[$f[0]]; unset($new[$f[0]]); } unset($f);
    foreach ($new as $k => $v) $form[1][] = [$k, $v];
    $site->send(...$form);
};
$feed = static fn (): array => json_decode((string) file_get_contents($site->url('feed=books')), true)['books'];
$save([]); m7j($site->status === 303, $say('a draft'));
$review = $site->send(...M4Site::form($site->get($at), 'value="book_publish_preview"'));
$go = M4Site::form($review, 'value="book_publish"'); m7j($go !== null && $feed() === [], $say('reviewed, and nobody can read it'));
$save(['title_en' => 'Changed after the review']);
$site->send(...$go);
m7j($feed() === [], $say('what changed after its review is not published'));
$review = $site->send(...M4Site::form($site->get($at), 'value="book_publish_preview"'));
$site->send(...M4Site::form($review, 'value="book_publish"'));
m7j(count($feed()) === 1 && str_contains(json_encode($feed()), 'Changed after the review') && !str_contains(json_encode($feed()), $secrets[4]), $say('the new review is, and the proof of its rights stays inside'));

// ---- 7. What waits is counted, and never read out
$site->get('section=cloud'); $open('section=reports');
$db->prepare("INSERT INTO cloud_jobs(id, kind, status, payload, last_error, created_at, updated_at) VALUES('x1', 'backup_db', 'failed', '{}', ?, ?, ?)")->execute([$secrets[1], time() - 60, time() - 60]);
$visitor = static fn (array $body): string => (string) file_get_contents($site->url('feed=report'), false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'header' => 'Content-Type: application/json', 'content' => json_encode($body)]]));
$columns = array_column($db->query('PRAGMA table_info(reports)')->fetchAll(), 'name');
m7j(in_array('message', $columns, true), 'the reports table: ' . implode(' ', $columns));
$row = array_intersect_key(['id' => 990, 'created' => time(), 'at' => time(), 'type' => 'problem', 'kind' => 'problem', 'message' => $secrets[2], 'contact' => $secrets[3], 'email' => $secrets[3], 'status' => 'new', 'app' => '9', 'locale' => 'ar'], array_flip($columns));
$db->prepare('INSERT INTO reports(' . implode(',', array_keys($row)) . ') VALUES(' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
$press('section=ops_inbox', 'ops_inbox_look');
m7j(str_contains($open('section=ops_inbox'), 'مهمة تخزين سحابي فشلت'), $say('the failed copy is named'));
foreach ($db->query("SELECT id FROM ops_events")->fetchAll(PDO::FETCH_COLUMN) as $one) $open("section=ops_inbox&event=$one");
foreach (['ops_health', 'ops_recovery', 'ops_deploys', 'ops_inbox&state=all', 'home'] as $s) { $open("section=$s"); $open("section=$s&lang=en"); $open("section=$s&lang=ar"); }
foreach (['site', 'hostinger', 'database', 'accounts', 'supabase', 'quran', 'mushaf', 'academy', 'sync', 'storage', 'jobs', 'backups', 'files', 'links'] as $s) $open("section=ops_health&part=$s");

// ---- 8. Monitoring publishes nothing
$buttons = [];
foreach ($seen as $page) { preg_match_all('/name="action" value="(ops_[a-z_]+)"/', $page, $m); $buttons = array_unique([...$buttons, ...$m[1]]); }
sort($buttons);
m7j(array_diff($buttons, ['ops_check', 'ops_deploy_check', 'ops_drill', 'ops_event_ack', 'ops_event_assign', 'ops_event_read', 'ops_event_reopen', 'ops_event_resolve', 'ops_filter_delete', 'ops_filter_save', 'ops_inbox_look', 'ops_play_save']) === [], 'monitoring has no button that publishes, deploys or replaces the live store: ' . implode(' ', $buttons));

// ---- 9. Nothing private in any monitoring answer
foreach ($seen as $page) foreach ($secrets as $secret) if ($secret !== $secrets[4]) m7j(!str_contains($page, $secret), "«{$secret}» is on a page: " . (preg_match('/<title>(.*?)<\/title>/s', $page, $m) === 1 ? $m[1] : ''));
m7j(count($seen) > 45 && $site->complaints() === '', $say('pages searched: ' . count($seen)));
$db = null; $site->close();
echo 'm7_owner_journey_test passed: ', count($seen), " monitoring answers searched\n";
