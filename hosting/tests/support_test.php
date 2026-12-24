<?php
declare(strict_types=1);

/* M6-07: reports as tickets, problems with several reports, the sender's page, deletion requests, and how long things are kept. Synthetic SQLite only: no mail and no account service. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-support-' . bin2hex(random_bytes(5));
mkdir("$root/public/uploads/m3", 0700, true);
mkdir("$root/.madar-admin", 0700, true);
define('ROOT', "$root/public");
register_shutdown_function(static function () use ($root): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($root);
});
require __DIR__ . '/hadith_support.php';
error_reporting(E_ALL & ~E_WARNING);
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'reports', 'support', 'publication-jobs', 'publication-admin', 'site-admin', 'site-content'] as $file) require_once __DIR__ . "/../admin/$file.php";
putenv('MADAR_M6=1');
error_reporting(E_ALL);
function sq(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function sqRefused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { sq(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    sq(false, "$m (was accepted)");
}
$db = hdb();
$db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER NOT NULL DEFAULT 0)");
$db->exec("INSERT OR REPLACE INTO users(id, username, role, disabled) VALUES(1, 'owner', 'owner', 0), (2, 'editor', 'editor', 0), (3, 'gone', 'owner', 1)");
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0];
$day = 86400;

// ---- Reports that were there before M6 ----------------------------------------------------------------------------------------------------------
reportsTable($db);
$add = static function (string $message, string $kind = 'problem', string $contact = '', ?int $at = null, bool $image = false) use ($db): int {
    $db->prepare('INSERT INTO reports(at, kind, message, contact, app, sender) VALUES(?, ?, ?, ?, ?, ?)')->execute([$at ?? time(), $kind, $message, $contact, 'build 8', 'hash']);
    $id = (int) $db->lastInsertId();
    if ($image) $db->prepare("INSERT INTO report_images(report, mime, data) VALUES(?, 'image/png', 'MARKPICTURE')")->execute([$id]);
    return $id;
};
$old = $add('بلاغ قديم مفتوح', 'problem', 'old@example.com', 1700000000);
$done = $add('بلاغ قديم منتهٍ', 'problem', '', 1700000100);
$db->exec("UPDATE reports SET done = 1 WHERE id = $done");
supportTables($db);
supportTables($db);
$row = static fn (int $id): array => $db->query("SELECT * FROM support_tickets WHERE report = $id")->fetch(PDO::FETCH_ASSOC);
sq($row($old)['status'] === 'new' && $row($done)['status'] === 'closed', 'old reports keep whether they were done');
sq((int) $row($done)['closed_at'] >= time() - 5, 'an old closed report starts its time now, since nobody knows when it was closed');
sq($row($old)['code'] === '' && (int) $db->query('SELECT COUNT(*) FROM support_tickets')->fetchColumn() === 2, 'no code that nobody has, and one ticket each');
sq($db->query("SELECT message FROM reports WHERE id = $old")->fetchColumn() === 'بلاغ قديم مفتوح', 'the report itself is as it was');

// ---- A number that tells nothing ------------------------------------------------------------------------------------------------------------------
$open = static function (string $message, string $kind = 'problem', string $contact = '', bool $image = false) use ($db, $add): array { $id = $add($message, $kind, $contact, null, $image); return ['id' => $id] + supportOpen($db, $id, $message, true, 'new', (int) $db->query("SELECT at FROM reports WHERE id = $id")->fetchColumn()); };
$a = $open('الصوت بيقف في سورة البقرة MARKMESSAGE', 'problem', 'MARKCONTACT@example.com', true);
$b = $open('التلاوة بتقطع', 'problem');
$c = $open('ياريت وضع قراءة أكبر', 'suggestion');
sq(preg_match('/^MD[2-9A-HJKMNP-TV-Z]{8}$/D', $a['ref']) === 1 && strlen($a['code']) === 12 && !str_contains($a['ref'], (string) $a['id'] . $b['id']), 'the number is random');
sq(!str_contains(encode($db->query('SELECT * FROM support_tickets')->fetchAll(PDO::FETCH_ASSOC)), $a['code']), 'the code is not kept');
$follow = static fn (array $data, string $sender = 'S1', ?int $now = null): array => supportFollow($db, $data, $sender, $now);
[$status, $seen] = $follow(['ref' => $a['ref'], 'code' => $a['code']]);
sq($status === 200 && $seen['ticket']['ref'] === supportRef($a['ref']) && $seen['ticket']['status'] === 'new' && array_column($seen['ticket']['lines'], 'kind') === ['opened'], 'the sender follows it');
$short = strtolower(substr($a['ref'], 0, 2) . '-' . substr($a['ref'], 2, 4) . ' ' . substr($a['ref'], 6));
sq($follow(['ref' => $short, 'code' => ' ' . strtolower($a['code'])])[0] === 200, 'spaces, dashes and small letters do not matter');
$wrongCode = $follow(['ref' => $a['ref'], 'code' => str_repeat('2', 12)]);
$wrongRef = $follow(['ref' => 'MD22222222', 'code' => $a['code']]);
$noCode = $follow(['ref' => $row($old)['ref'], 'code' => '']);
sq($wrongCode === $wrongRef && $wrongRef === $noCode && $wrongCode[0] === 404, 'a wrong number, a wrong code and a report without a code get one answer');
sq($follow(['ref' => ['x'], 'code' => null])[0] === 404, 'nor anything that is not text');
for ($i = 0; $i < SUPPORT_TRIES; $i++) $follow(['ref' => 'MD22222222', 'code' => 'x'], 'S2');
sq($follow(['ref' => $a['ref'], 'code' => $a['code']], 'S2')[0] === 429, 'after many wrong tries even the right one waits');
sq($follow(['ref' => $a['ref'], 'code' => $a['code']], 'S2', time() + 3700)[0] === 200, 'for an hour');

// ---- Work on it: private inside, chosen words outside ------------------------------------------------------------------------------------------------
$rev = static fn (array $x): int => (int) $row($x['id'])['revision'];
$save = static fn (array $x, array $in = [], ?array $user = null): mixed => supportSave($db, $user ?? $owner, $x['ref'], $rev($x), $in + ['status' => 'checking', 'priority' => 'high', 'category' => 'audio', 'owner' => 1]);
sqRefused(fn () => $save($a, [], $editor), 'صلاحيتك', 'only the owner');
sqRefused(fn () => $save($a, ['owner' => 2]), 'المالك', 'an editor cannot have it, since they cannot open it');
sqRefused(fn () => $save($a, ['owner' => 3]), 'المالك', 'nor a closed account');
sqRefused(fn () => $save($a, ['status' => 'done']), 'القوائم', 'only the known states');
$was = $rev($a);
$save($a);
sqRefused(fn () => supportSave($db, $owner, $a['ref'], $was, ['status' => 'new', 'priority' => 'low', 'category' => '']), 'نافذة أخرى', 'an old window does not overwrite');
supportNote($db, $owner, $a['ref'], $rev($a), 'MARKNOTE صاحب البلاغ مزعج');
$out = static fn (array $x): string => encode($follow(['ref' => $x['ref'], 'code' => $x['code']])[1]);
foreach (['MARKNOTE', 'MARKMESSAGE', 'MARKCONTACT', 'MARKPICTURE', 'owner', 'high', 'audio', '"note"', 'priority'] as $private) sq(!str_contains($out($a), $private), "$private does not reach the sender");
supportDraft($db, $owner, $a['ref'], $rev($a), "وجدنا السبب.\nجرّب النسخة 9.");
sq(!str_contains($out($a), 'وجدنا'), 'a draft reply does not either');
$t = supportTicket($db, $a['ref']);
sq(end(supportPublic($db, $t, $t['draft'])['lines'])['text'] === $t['draft'], 'the preview shows it in its place');
$fingerprint = hash('sha256', $t['draft']);
supportDraft($db, $owner, $a['ref'], $rev($a), 'نص آخر');
sqRefused(fn () => supportSend($db, $owner, $a['ref'], $rev($a), $fingerprint, true), 'بعد المعاينة', 'what was not previewed is not sent');
sqRefused(fn () => $follow(['ref' => $a['ref'], 'code' => $a['code'], 'answer' => str_repeat('a', SUPPORT_TEXT + 1)]), 'أطول', 'a very long answer');
sq($follow(['ref' => $a['ref'], 'code' => $a['code'], 'answer' => 'لم يُطلب'])[0] === 422, 'the sender writes only when asked');
supportSend($db, $owner, $a['ref'], $rev($a), hash('sha256', 'نص آخر'), true);
sq($row($a['id'])['status'] === 'waiting' && str_contains($out($a), 'نص آخر'), 'sent, and waiting for the sender');
sq($follow(['ref' => $a['ref'], 'code' => $a['code'], 'answer' => 'نسخة 8 <b>'])[1]['ticket']['status'] === 'checking', 'their answer brings it back');
sqRefused(fn () => supportDraft($db, $owner, $row($old)['ref'], (int) $row($old)['revision'], 'رد'), 'رقم متابعة', 'no reply where nobody can read it');

sq($db->query("SELECT COUNT(*) FROM support_events WHERE shown = 1 AND kind NOT IN ('opened','status','reply','answer','finished')")->fetchColumn() == 0, 'what is private is marked private where it is written');
supportLog($db, $a['id'], 'owner', 'reply', 'MARKHIDDEN');
sq(!str_contains(encode(supportPublic($db, supportTicket($db, $a['ref']))), 'MARKHIDDEN'), 'and a line marked private stays inside, whatever its kind');

// ---- Finishing and opening again ---------------------------------------------------------------------------------------------------------------------
sqRefused(fn () => $save($a, ['status' => 'solved']), 'تقرر', 'a finished report says what was decided');
$save($a, ['status' => 'solved', 'decision' => 'fixed']);
sq((int) $row($a['id'])['closed_at'] > 0 && (int) $db->query("SELECT done FROM reports WHERE id = {$a['id']}")->fetchColumn() === 1, 'finished, on the old screen too');
sq(!str_contains($out($a), 'fixed'), 'the decision is inside');
$save($a);
sq($row($a['id'])['closed_at'] === null && (int) $row($a['id'])['reopened'] === 1 && $row($a['id'])['decision'] === '' && (int) $db->query("SELECT done FROM reports WHERE id = {$a['id']}")->fetchColumn() === 0, 'opened again');
sq(in_array('decision', array_column(supportEvents($db, $a['id']), 'kind'), true), 'what was decided before stays in the record');

// ---- Two reports of one problem, and another suggestion -----------------------------------------------------------------------------------------------
$before = $db->query('SELECT * FROM reports ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$n = static fn (array $f = []): array => supportNumbers($db, $f)['total'];
$start = $n(['kind' => 'problem', 'status' => 'open']);
$issue = supportLink($db, $owner, $a['ref'], $rev($a), 0, 'التلاوة تتوقف');
supportLink($db, $owner, $b['ref'], $rev($b), $issue);
sqRefused(fn () => supportLink($db, $owner, $c['ref'], $rev($c), $issue), 'لا يجتمعان', 'a suggestion is not a report of that problem');
$now = $n(['kind' => 'problem', 'status' => 'open']);
sq((int) $now['reports'] === (int) $start['reports'] && (int) $now['problems'] === (int) $start['problems'] - 1, 'as many reports, one problem less');
$s = supportNumbers($db, []);
sq($s['top'][0]['title'] === 'التلاوة تتوقف' && (int) $s['top'][0]['reports'] === 2, 'the most repeated first');
foreach (['MARKMESSAGE', 'MARKNOTE', 'MARKCONTACT', 'MARKPICTURE', 'نص آخر'] as $private) sq(!str_contains(encode($s), $private), "$private is not in the numbers");
sq((int) $n(['days' => 30, 'now' => time() + 100 * $day])['reports'] === 0 && (int) $n(['days' => 30])['reports'] === 3, 'the period counts');
supportUnlink($db, $owner, $b['ref'], $rev($b));
sq((int) $n(['kind' => 'problem', 'status' => 'open'])['problems'] === (int) $start['problems'] && $row($b['id'])['issue'] === null, 'taken out, it counts on its own again');
sq($db->query('SELECT * FROM reports ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $before, 'and no report was changed by any of it');
sq(array_column(supportList($db, ['find' => 'MARKMESSAGE']), 'ref') === [$a['ref']] && array_column(supportList($db, ['find' => $short]), 'ref') === [$a['ref']] && supportList($db, ['find' => '%']) === [], 'found by words or by number; a sign is only a sign');
sq(array_column(supportList($db, ['issue' => $issue]), 'ref') === [$a['ref']], 'and by its problem');

// ---- A privacy request -----------------------------------------------------------------------------------------------------------------------------------
$ask = static fn (string $kind, string $contact): array => $open("[Privacy request: $kind]\nاحذفوا بياناتي MARKDETAIL", 'problem', $contact);
$p = $ask('account deletion', 'person@example.com');
$same = $ask('account deletion', 'nobody@example.com');
$shape = static fn (array $x): string => str_replace(supportRef($x['ref']), '', (string) preg_replace('/"at":\d+/', '', $out($x)));
sq($shape($p) === $shape($same), 'with an account or without one the visitor gets the same words');
sq(array_filter(supportList($db, []), static fn (array $x): bool => (int) $x['private'] === 1) === [] && count(supportList($db, ['private' => true])) === 2, 'kept apart from the other reports');
sqRefused(fn () => supportLink($db, $owner, $p['ref'], $rev($p), $issue), 'الخصوصية', 'and in no problem');
sqRefused(fn () => $save($p, ['status' => 'closed', 'category' => '']), 'خطواته', 'and does not end by a menu');
$step = static fn (array $x, string $name, string $state = 'done', string $note = '', string $email = '', ?callable $erase = null): array => privacyStep($db, $owner, $x['ref'], $rev($x), $name, $state, $note, $email, $erase);
sqRefused(fn () => $step($p, 'account'), 'ملكية', 'nothing is deleted before the owner of the account is known');
sqRefused(fn () => privacyFinish($db, $owner, $p['ref'], $rev($p)), 'ملكية', 'nor finished');
$mail = [];
$post = static function (string $to, string $code) use (&$mail): bool { $mail[] = [$to, $code]; return $to !== 'broken@example.com'; };
sqRefused(fn () => privacySendCode($db, $editor, $p['ref'], $rev($p), 'person@example.com', $post), 'صلاحيتك', 'only the owner sends the code');
sq(privacySendCode($db, $owner, $p['ref'], $rev($p), 'broken@example.com', $post) === false && (int) privacyCase($db, $p['id'])['codes'] === 0, 'a code that was not sent is not counted');
sq(privacySendCode($db, $owner, $p['ref'], $rev($p), 'person@example.com', $post) && !str_contains(encode($db->query('SELECT * FROM privacy_cases')->fetchAll(PDO::FETCH_ASSOC)), end($mail)[1]), 'the code goes to the account’s address and is not kept');
$verify = static fn (array $x, string $code, ?int $at = null): int => $follow(['ref' => $x['ref'], 'code' => $x['code'], 'verify' => $code], 'V', $at)[0];
sq($follow(['ref' => $p['ref'], 'code' => $p['code']])[1]['ticket']['verify'] === true, 'the page asks for it');
sq($verify($p, 'AAAAAAAA') === 422 && $verify($same, end($mail)[1]) === 422, 'a wrong code, or the code of another request');
sq($verify($p, end($mail)[1], time() + 2 * $day) === 422, 'or one a day old');
for ($i = 0; $i < 5; $i++) $verify($p, 'BBBBBBBB');
sq($verify($p, end($mail)[1]) === 422, 'or the right one after five wrong');
privacySendCode($db, $owner, $p['ref'], $rev($p), 'person@example.com', $post);
sq($verify($p, end($mail)[1]) === 200 && privacyCase($db, $p['id'])['verified_how'] === 'code', 'a new one works');
sqRefused(fn () => privacySendCode($db, $owner, $p['ref'], $rev($p), 'person@example.com', $post), 'ثبتت', 'and no more are sent');

// Their other reports: one fails, the others go, and trying again takes the rest.
$r1 = $open('بلاغ سابق', 'problem', 'Person@example.com ', true); $r2 = $open('بلاغ آخر', 'suggestion', 'person@example.com');
sq(privacyReports($db, 'person@example.com', $p['id']) === [$r1['id'], $r2['id']], 'their reports are found by the address');
sqRefused(fn () => $step($p, 'progress'), 'بعد الحساب', 'progress is deleted after the account');
sqRefused(fn () => $step($p, 'account', 'failed'), 'سبب', 'a failure says why');
$step($p, 'account', 'failed', 'Firebase لم يرد');
sqRefused(fn () => privacyFinish($db, $owner, $p['ref'], $rev($p)), 'بقيت خطوات', 'a failed step holds it open');
$half = $step($p, 'reports', 'done', '', 'person@example.com', static function (PDO $db, int $id) use ($r2): void { $db->exec("DELETE FROM reports WHERE id = $id"); if ($id === $r2['id']) throw new RuntimeException('disk'); supportErase($db, $id); });
sq($half['state'] === 'failed' && $half['count'] === 1 && $db->query("SELECT COUNT(*) FROM reports WHERE id = {$r1['id']}")->fetchColumn() == 0 && $db->query("SELECT message FROM reports WHERE id = {$r2['id']}")->fetchColumn() === 'بلاغ آخر', 'one gone, one whole');
$again = $step($p, 'reports', 'done', '', 'person@example.com');
sq($again['state'] === 'done' && $again['count'] === 2 && privacyReports($db, 'person@example.com', $p['id']) === [], 'the second try takes the rest');
sq($db->query("SELECT COUNT(*) FROM report_images WHERE report = {$r1['id']}")->fetchColumn() == 0 && $db->query("SELECT COUNT(*) FROM support_events WHERE report IN ({$r1['id']}, {$r2['id']})")->fetchColumn() == 0, 'with their pictures and records');
$step($p, 'account'); $step($p, 'progress');
mkdir(storage() . '/backups/admin-ci.test', 0700, true);
$b4 = $step($p, 'backups');
sq($b4['state'] === 'later' && $b4['count'] === 1 && is_dir(storage() . '/backups/admin-ci.test'), 'copies are counted and left, never called deleted');
$proof = privacyFinish($db, $owner, $p['ref'], $rev($p));
$kept = encode([$proof, $db->query("SELECT * FROM reports WHERE id = {$p['id']}")->fetch(PDO::FETCH_ASSOC), $row($p['id']), privacyCase($db, $p['id']), supportEvents($db, $p['id'])]);
foreach (['person@example.com', 'MARKDETAIL', 'Firebase'] as $private) sq(!str_contains($kept, $private), "$private is gone from what is kept");
$body = $proof; unset($body['sha256']);
sq($proof['sha256'] === hash('sha256', encode($body)) && $proof['steps']['backups']['state'] === 'later', 'a proof that can be checked, and says that copies remain');
$last = $follow(['ref' => $p['ref'], 'code' => $p['code']])[1]['ticket'];
sq($last['status'] === 'closed' && in_array('finished', array_column($last['lines'], 'kind'), true), 'the person sees that it ended');
sqRefused(fn () => privacyFinish($db, $owner, $p['ref'], $rev($p)), 'بالفعل', 'once');
sqRefused(fn () => privacyConfirm($db, $owner, $same['ref'], $rev($same), 'لا'), 'كيف', 'ownership confirmed another way says how');
$q = $ask('privacy inquiry', 'q@example.com');
sq(privacyFinish($db, $owner, $q['ref'], $rev($q))['steps'] === [], 'a question has no steps');

// ---- How long it is kept ------------------------------------------------------------------------------------------------------------------------------------
$save($a, ['status' => 'closed', 'decision' => 'answered']);
$at = (int) $row($a['id'])['closed_at'];
sq(!in_array($a['id'], supportExpired($db, $at + 89 * $day)['private'], true) && in_array($a['id'], supportExpired($db, $at + 90 * $day)['private'], true), 'pictures and contact: 90 days');
sq(!in_array($a['id'], supportExpired($db, $at + 364 * $day)['text'], true) && in_array($a['id'], supportExpired($db, $at + 365 * $day)['text'], true), 'the text: a year');
sq(!in_array($b['id'], supportExpired($db, $at + 5000 * $day)['text'], true), 'an open report is never past its time');
$far = $at + 91 * $day;
$whole = encode($db->query('SELECT * FROM reports')->fetchAll(PDO::FETCH_ASSOC));
sq(supportRetention($db, $far)['on'] === false && encode($db->query('SELECT * FROM reports')->fetchAll(PDO::FETCH_ASSOC)) === $whole, 'nothing is deleted by itself');
putenv('MADAR_SUPPORT_RETENTION=1');
sq(supportRetentionOn($db) === false, 'the switch alone is not enough');
siteTables($db);
$policy = static function (string $effective, string $ar, string $en) use ($db): void { siteLegalPut($db, 'legal-privacy', ['effective' => $effective, 'reference' => 'x', 'title' => ['ar' => 'سياسة', 'en' => 'Policy'], 'text' => ['ar' => $ar, 'en' => $en]], 'owner', time(), 1); };
$policy('2020-01-01', 'سياسة لا تذكر مددًا.', 'A policy without times.');
sq(supportRetentionOn($db) === false, 'nor a policy in force that does not say how long');
$policy('2020-01-02', 'الصورة ووسيلة التواصل ٩٠ يومًا، والنص ١٢ شهرًا.', 'Kept for a while.');
sq(supportRetentionOn($db) === false, 'nor one that says it in one language');
$policy('2999-01-01', 'الصورة ٩٠ يومًا والنص ١٢ شهرًا.', 'Picture 90 days, text 12 months.');
sq(supportRetentionOn($db) === false, 'nor a policy that is not in force yet');
$policy('2020-01-03', 'الصورة ٩٠ يومًا والنص ١٢ شهرًا.', 'Picture 90 days, text 12 months.');
putenv('MADAR_SUPPORT_RETENTION');
sq(supportRetentionOn($db) === false && supportRetention($db, $far)['on'] === false, 'nor such a policy without the switch');
putenv('MADAR_SUPPORT_RETENTION=1');
$ran = supportRetention($db, $far);
$left = $db->query("SELECT * FROM reports WHERE id = {$a['id']}")->fetch(PDO::FETCH_ASSOC);
sq($ran['on'] && $ran['private'] >= 1 && $left['contact'] === '' && $left['sender'] === '' && str_contains($left['message'], 'MARKMESSAGE') && $db->query("SELECT COUNT(*) FROM report_images WHERE report = {$a['id']}")->fetchColumn() == 0, 'then contact and picture go, and the text stays');
supportRetention($db, $at + 366 * $day);
sq(!str_contains(encode([$db->query("SELECT * FROM reports WHERE id = {$a['id']}")->fetch(PDO::FETCH_ASSOC), supportEvents($db, $a['id'])]), 'MARK') && $row($a['id'])['ref'] === $a['ref'], 'a year later the text and notes go, and the number and dates stay');
putenv('MADAR_SUPPORT_RETENTION');

// ---- A deleted report’s id given to the next one ------------------------------------------------------------------------------------------------------------------
$x = $open('سيُحذف', 'problem');
supportNote($db, $owner, $x['ref'], $rev($x), 'ملاحظة عن غيره');
$db->exec("DELETE FROM reports WHERE id = {$x['id']}");
$y = $add('بلاغ جديد', 'problem', '', time() + 50);
sq($y === $x['id'], 'the database gives the same id again');
supportTables($db);
sq($row($y)['ref'] !== $x['ref'] && array_column(supportEvents($db, $y), 'kind') === ['opened'], 'and the new report starts clean');
echo "Support tests passed.\n";
