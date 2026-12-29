<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M6-07 over real HTTP: a report leaves the public form, the owner works on it through the page's own forms, and its sender follows it from a browser that is signed in nowhere. */
function hh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1'] as $e) putenv($e);
/* What the server hands to its mail program lands in a folder here and goes nowhere. */
$mailbox = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-mail-' . bin2hex(random_bytes(5));
mkdir($mailbox, 0700);
register_shutdown_function(static function () use ($mailbox): void { array_map('unlink', glob("$mailbox/*")); @rmdir($mailbox); });
file_put_contents("$mailbox/keep.php", '<?php file_put_contents(__DIR__ . "/" . hrtime(true) . ".eml", stream_get_contents(STDIN));');
file_put_contents("$mailbox/mail.ini", 'sendmail_path = \'"' . str_replace('\\', '/', PHP_BINARY) . '" "' . $mailbox . "/keep.php\"'\n");
putenv('PHP_INI_SCAN_DIR=' . PATH_SEPARATOR . $mailbox);
/** The text of every message since the last call, joined. */
$mails = static function () use ($mailbox): array {
    $out = [];
    foreach (glob("$mailbox/*.eml") as $f) { [$head, $body] = explode("\n\n", str_replace("\r", '', (string) file_get_contents($f)), 2); $out[] = $head . "\n\n" . base64_decode($body); unlink($f); }
    return $out;
};
$site = new M4Site('support');
$site->get('section=support');

$site->db()->exec("INSERT OR REPLACE INTO admin_settings(key, value) VALUES('report_email', 'box@example.com')");
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
/** As a stranger: no cookies. Everything a stranger is ever answered is kept, and searched at the end. */
$answers = [];
$stranger = static function (string $query, ?array $json = null) use (&$site, &$answers): array {
    $owner = $site->signedIn();
    $body = $site->request($query, $json === null ? null : json_encode($json, JSON_UNESCAPED_UNICODE), $json === null ? [] : ['Content-Type: application/json']);
    $out = [$site->status, $body, implode("\n", $site->headers)];
    $site->signedIn($owner);
    $answers[] = $body . $out[2];
    return $out;
};
$tell = static fn (array $data): array => (array) json_decode($stranger('report=1', $data + ['kind' => 'problem', 'app' => 'build 9'])[1], true);
$follow = static function (array $t, array $more = []) use ($stranger): array { $r = $stranger('ticket=1', ['ref' => $t['ref'], 'code' => $t['code']] + $more); return [$r[0], (array) json_decode($r[1], true)]; };

// ---- Sending, and what comes back
$a = $tell(['message' => 'MARK-MESSAGE الصوت يتوقف', 'contact' => 'mark-contact@example.com', 'image' => $png]);
hh($site->status === 201 && $a['image'] === true && preg_match('/^MD-[0-9A-Z]{4}-[0-9A-Z]{4}$/', $a['ref']) === 1 && strlen($a['code']) === 12, 'a report is answered with its number and code');
$sent = $mails();
hh(count($sent) === 1 && str_contains($sent[0], 'box@example.com') && str_contains($sent[0], $a['ref']) && str_contains($sent[0], '/admin/?section=reports&ticket=' . str_replace('-', '', $a['ref'])), 'the owner gets one notice, with the number and the link: ' . json_encode($sent, JSON_UNESCAPED_UNICODE));
foreach (['MARK-MESSAGE', 'الصوت يتوقف', 'mark-contact', 'build 9', $a['code'], str_replace('-', '', $a['code'])] as $private) hh(!str_contains($sent[0], $private), "the notice does not carry «{$private}»");
$b = $tell(['message' => 'التلاوة تنقطع وحدها']);
$c = $tell(['kind' => 'suggestion', 'message' => 'وضع قراءة بخط أكبر']);
$p = $tell(['message' => "[Privacy request: account deletion]\nاحذفوا حسابي", 'contact' => 'person@example.com', 'app' => 'Privacy website']);
$before = (int) $site->db()->query('SELECT COUNT(*) FROM reports')->fetchColumn();
$stranger('report=1', ['kind' => 'problem', 'message' => 'صورة ليست صورة', 'image' => base64_encode('<?php echo 1;')]);
hh($site->status === 422 && (int) $site->db()->query('SELECT COUNT(*) FROM reports')->fetchColumn() === $before, 'a file that is not a picture is refused, and leaves nothing');
$stored = json_encode($site->db()->query('SELECT * FROM support_tickets')->fetchAll());
hh(!str_contains($stored, $a['code']), 'the code itself is not stored');

// ---- The owner's work, through the forms of the page
$open = static fn (array $t): string => 'section=reports&ticket=' . str_replace('-', '', $t['ref']);
$say = static fn (string $m) => $m . ': ' . $site->status . ' ' . $site->complaints();
$list = $site->get('section=reports');
hh($site->status === 200 && str_contains($list, $a['ref']) && !str_contains($list, $p['ref']) && str_contains($site->get('section=reports&tab=privacy'), $p['ref']), $say('reports and privacy requests are two lists'));
$site->submit($open($a), ['value="sup_save"'], ['status' => 'checking', 'priority' => 'high', 'category' => 'audio']);
hh($site->status === 200 && $follow($a)[1]['ticket']['status'] === 'checking', $say('the state reaches the sender'));
$stale = $site->get($open($a));
$site->submit($open($a), ['value="sup_note"'], ['note' => 'MARK-NOTE داخلية']);
$site->submit($open($a), ['name="title"', 'value="sup_link"'], ['title' => 'MARK-ISSUE الصوت']);
$form = M4Site::form($stale, 'value="sup_note"');
$site->send($form[0] ?: $open($a), M4Site::fill($form[1], ['note' => 'MARK-LATE'], $stale));
hh(!str_contains(json_encode($site->db()->query('SELECT detail FROM support_events')->fetchAll()), 'MARK-LATE'), 'an older window does not write over newer work');
$page = $site->submit($open($a), ['value="sup_draft"'], ['reply' => 'MARK-REPLY وجدنا السبب']);
hh(str_contains($page, 'MARK-REPLY') && !str_contains(json_encode($follow($a)[1], JSON_UNESCAPED_UNICODE), 'MARK-REPLY'), 'a reply that was only saved is not shown to the sender');
$site->submit($open($a), ['value="sup_send"'], ['wait' => '1']);
$seen = $follow($a);
hh($seen[0] === 200 && $seen[1]['ticket']['status'] === 'waiting' && str_contains(json_encode($seen[1], JSON_UNESCAPED_UNICODE), 'MARK-REPLY'), 'the sent reply is shown');
hh($follow($a, ['answer' => 'نعم، مع إغلاق الشاشة'])[1]['ticket']['status'] === 'checking' && $follow($a, ['answer' => 'مرة ثانية'])[0] === 422, 'an answer is taken once, when it is asked for');
$issue = (string) $site->db()->query('SELECT id FROM support_issues')->fetchColumn();
$numbers = static fn (): string => preg_replace('/\s+/', ' ', strip_tags($site->get('section=reports&tab=numbers')));
$apart = $numbers();
$site->submit($open($b), ['name="issue"', 'value="sup_link"'], ['issue' => $issue]);
hh($site->status === 200 && $numbers() !== $apart && str_contains($numbers(), 'MARK-ISSUE'), $say('two reports of one problem change the numbers'));
$site->submit($open($b), ['value="sup_unlink"']);
hh(json_encode($site->db()->query("SELECT message FROM reports WHERE message LIKE 'التلاوة%'")->fetchAll()) !== '[]', 'unlinking keeps the report');

// ---- A deletion request: nothing before ownership, a failure that goes on, and a proof without the person
$site->submit($open($p), ['name="why"'], ['why' => 'رد من بريد الحساب نفسه']);
$step = static function (string $name, string $state, array $more = []) use ($site, $open, $p): void {
    $page = $site->get($open($p));
    $form = M4Site::form($page, 'value="sup_step"', 'value="' . $name . '"') ?? throw new RuntimeException('FAILED: no step ' . $name . $site->complaints());
    $fields = array_values(array_filter($form[1], static fn (array $f): bool => !isset($more[$f[0]]) && $f[0] !== 'state'));
    foreach ($more + ['state' => $state] as $k => $v) $fields[] = [$k, $v];
    $site->send($form[0] ?: $open($p), $fields);
};
$step('account', 'failed', ['note' => 'لم يستجب']);
hh(!str_contains($site->get($open($p)), 'value="sup_finish"') || $follow($p)[1]['ticket']['status'] !== 'solved', 'a failed step does not finish the request');
$step('account', 'done');
$step('progress', 'done');
$step('reports', 'done', ['email' => 'person@example.com']);
$step('backups', 'done');
$site->submit($open($p), ['value="sup_finish"']);
$case = $site->db()->query('SELECT * FROM privacy_cases')->fetch();
hh($case['finished_at'] !== null && !str_contains(json_encode([$case, $site->db()->query("SELECT * FROM reports WHERE id = {$case['report']}")->fetch()], JSON_UNESCAPED_UNICODE), 'person@example.com'), $say('the finished request keeps no address'));
hh(str_contains(html_entity_decode($site->get($open($p))), '"later"'), 'copies that still hold the data are written as remaining, not as deleted');

hh(str_contains($site->get('section=reports&ticket=MDAAAAAAAA'), 'هذا البلاغ غير موجود') && str_contains($site->last, $a['ref']), $say('the address of a deleted report says so, over the list'));

// ---- Strangers
$page = $stranger('support=1');
$english = $stranger('support=1&lang=en');
hh($page[0] === 200 && str_contains($page[1], 'dir="rtl"') && $english[0] === 200 && str_contains($english[1], 'Follow your report') && stripos($page[2], 'X-Robots-Tag: noindex') !== false, 'the follow-up page, in two languages, out of search');
foreach ([$open($a), 'section=reports', 'report_image=1', 'section=reports&tab=privacy'] as $query) {
    $r = $stranger($query);
    hh(!str_contains($r[1], $a['ref']) && stripos($r[2], 'Content-Type: image') === false, "a stranger opens nothing at $query");
}
$wrong = $stranger('ticket=1', ['ref' => $a['ref'], 'code' => 'AAAAAAAAAAAA']);
$none = $stranger('ticket=1', ['ref' => 'MD-AAAA-AAAA', 'code' => 'AAAAAAAAAAAA']);
hh($wrong[0] === 404 && $none[0] === 404 && $wrong[1] === $none[1], 'a wrong code and an unknown number get one answer');
hh($stranger('ticket=1')[0] === 405 && $stranger('ticket=1', ['ref' => ['x'], 'code' => 5])[0] === 404, 'other shapes are refused');
for ($i = 0; $i < 12; $i++) $last = $stranger('ticket=1', ['ref' => 'MD-AAAA-' . str_pad((string) $i, 4, 'A'), 'code' => 'BBBBBBBBBBBB']);
hh($last[0] === 429, 'guessing is stopped');
$all = implode("\n", $answers);
foreach (['MARK-NOTE', 'MARK-ISSUE', 'MARK-MESSAGE', 'mark-contact', 'MARK-LATE', 'person@example.com', $png] as $mark) hh(!str_contains($all, $mark), "nothing a stranger was ever answered holds $mark");
hh($site->complaints() === '', 'no complaint: ' . $site->complaints());
$site->close();

// ---- Before M6 is turned on, everything is as it was
putenv('MADAR_M6=0');
$site = new M4Site('support-off');
$site->get('section=reports');

$site->db()->exec("INSERT OR REPLACE INTO admin_settings(key, value) VALUES('report_email', 'box@example.com')");
$mails();
$old = $tell(['message' => 'بلاغ والمركز متوقف', 'contact' => 'mark-contact@example.com']);
$sent = $mails();
hh(count($sent) === 1 && str_ends_with(trim($sent[0]), '/admin/?section=reports') && !str_contains($sent[0], 'والمركز متوقف') && !str_contains($sent[0], 'mark-contact'), 'off: the notice has the link and nothing the sender wrote');
hh(($old['ok'] ?? false) === true && !isset($old['ref'], $old['code']), 'off: the answer has no number');
hh(!str_contains($stranger('support=1')[1], 'follow-ref') && !str_contains($stranger('ticket=1', ['ref' => 'x', 'code' => 'y'])[1], 'not_found'), 'off: no follow-up page');
$page = $site->get('section=reports');
hh($site->status === 200 && str_contains($page, 'بلاغ والمركز متوقف') && !str_contains($page, 'sup_'), 'off: the page of before M6');
hh($site->complaints() === '', 'off: no complaint: ' . $site->complaints());
echo "Support over HTTP passed.\n";
