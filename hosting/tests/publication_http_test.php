<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M5-04 over real HTTP, only through the forms the owner sees, with the worker run as cron runs it. */
function ph(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$site = new M4Site('publication');
$db = $site->db();
$draft = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$live = static fn (): array => json_decode((string) $db->query('SELECT published FROM library')->fetchColumn(), true);
$edit = static function (callable $change) use ($db, $draft): void { $d = $draft(); $change($d); $db->prepare('UPDATE library SET draft = ?, revision = revision + 1')->execute([json_encode($d, JSON_UNESCAPED_UNICODE)]); };
$worker = static function () use ($site): array { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$site->tmp}/site/admin/publication-worker.php") . ' 2>&1', $out, $code); return [$code, implode("\n", $out)]; };
$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (isset($values[$f[0]])) $f[1] = $values[$f[0]];
    return $form;
};
// Moves a schedule into the past instead of waiting for it.
$arrive = static function (string $column) use ($db): void { $db->exec("UPDATE publication_jobs SET $column = " . (time() - 60) . " WHERE status IN ('scheduled', 'live')"); };

$page = $site->get('section=publication');
ph($site->status === 200 && str_contains($page, 'publication.css') && str_contains($page, 'لم يعمل بعد') && str_contains($page, 'لا يوجد عنصر معتمد'), 'the page opens with nothing to schedule and says that the runner never ran');
ph(str_contains($site->get(''), 'href="./?section=publication"'), 'the menu reaches it');
$edit(function (array &$d): void { $d['app']['announcement'] = ['ar' => 'درس <الليلة>', 'en' => 'Lesson tonight', 'link' => '', 'until' => '']; });
$form = M4Site::form($site->get('section=publication'), 'value="pub_preview"');
$soon = (new DateTimeImmutable('+2 days 09:00', new DateTimeZone('Africa/Cairo')));
$when = ['start' => $soon->format('Y-m-d\TH:i'), 'end' => $soon->modify('+7 days')->format('Y-m-d\TH:i')];
$shown = $site->send(...$fill($form, $when));
ph($site->status === 200 && str_contains($shown, 'درس &lt;الليلة&gt;') && !str_contains($shown, 'درس <الليلة>') && str_contains($shown, 'Lesson tonight') && str_contains($shown, gmdate('H:i', $soon->getTimestamp()) . ' UTC'), 'the preview shows both languages and the time in Cairo and UTC');
ph(M4Site::form($shown, 'value="m4_screen_open"') !== null, 'and offers the app itself');
$confirm = M4Site::form($shown, 'value="pub_schedule"');
$late = $fill($confirm, ['end' => $soon->modify('+9 days')->format('Y-m-d\TH:i')]);
$site->send(...$late);
ph((int) $db->query('SELECT COUNT(*) FROM publication_jobs')->fetchColumn() === 0, 'another end than the previewed one is refused');
$site->send(...$confirm);
ph($site->status === 303, 'the previewed one is accepted');
$page = $site->get('section=publication&month=' . $soon->format('Y-m'));
ph(str_contains($page, 'حُدد الموعد') && preg_match('/<a href="#pj-[a-f0-9]{16}" data-status="scheduled">/', $page) === 1 && M4Site::form($page, 'value="pub_cancel"') !== null, 'it is in the calendar and in the list');
ph(!isset($live()['app']['announcement']), 'readers have nothing yet');
// A new time through its own preview.
preg_match('/move=(pj-[a-f0-9]+)#/', $page, $m);
$move = M4Site::form($site->get("section=publication&move={$m[1]}"), 'value="pub_preview"', $m[1]);
$shown = $site->send(...$fill($move, ['start' => $soon->modify('+1 hour')->format('Y-m-d\TH:i')]));
$site->send(...M4Site::form($shown, 'value="pub_schedule"'));
ph($db->query('SELECT group_concat(status) FROM (SELECT status FROM publication_jobs ORDER BY created_at, status)')->fetchColumn() === 'cancelled,scheduled', 'the old time is replaced');

[$code, $said] = $worker();
ph($code === 0 && str_contains($said, '"done":0') && !isset($live()['app']['announcement']), "the runner does nothing before the time: $said");
ph(!str_contains($site->get('section=publication'), 'لم يعمل بعد'), 'the page knows that it runs');
$arrive('start_at');
[$code, $said] = $worker();
ph($code === 0 && ($live()['app']['announcement']['en'] ?? '') === 'Lesson tonight', "the runner publishes it: $said");
$at = $db->query('SELECT revision FROM library')->fetchColumn();
$worker();
ph($db->query('SELECT revision FROM library')->fetchColumn() === $at, 'and once');
// The library is published while it shows; then the owner stops it.
$page = $site->get('section=publication&status=live');
$stop = $site->send(...M4Site::form($page, 'value="pub_stop_preview"'));
ph(str_contains($stop, 'بعد الإيقاف') && isset($live()['app']['announcement']), 'stopping is previewed first');
$site->send(...M4Site::form($stop, 'value="pub_stop"'));
ph($site->status === 303 && !isset($live()['app']['announcement']) && !isset($draft()['app']['announcement']), 'what was before is back at once');
$site->send(...M4Site::form($site->get('section=publication&status=ended'), 'value="pub_reuse"'));
ph($draft()['app']['announcement']['ar'] === 'درس <الليلة>', 'and can be used again');
// From now, without an end, then a cancelled one.
$now = $site->send(...$fill(M4Site::form($site->get('section=publication'), 'value="pub_preview"'), ['start' => '', 'end' => '']));
$site->send(...M4Site::form($now, 'value="pub_schedule"'));
ph($site->status === 303, 'an empty start is the next minute');
$cancel = M4Site::form($site->get('section=publication'), 'value="pub_cancel"');
$site->send(...$cancel);
$arrive('start_at');
$worker();
ph(!isset($live()['app']['announcement']), 'a cancelled item never goes out');
$site->send(...$cancel);
ph($site->status === 200 && str_contains($site->last, 'أوقف الآن'), 'cancelling twice says why it cannot');
// An hour that does not exist is explained on the page.
$gap = $site->send(...$fill(M4Site::form($site->get('section=publication'), 'value="pub_preview"'), ['start' => '2027-04-30T00:30']));
ph(str_contains($gap, 'التوقيت الصيفي يبدأ فيها'), 'the missing hour of summer time is refused with its reason');

// A new cover waits for the owner to see it in the app; the private copy is what readers will have at that time.
$edit(function (array &$d): void { $d['library']['articles'][] = ['id' => 'friday', 'categoryId' => $d['library']['articleCategories'][0]['id'], 'title' => ['ar' => 'مقال الجمعة', 'en' => 'Friday'], 'description' => ['ar' => 'و', 'en' => 'd'],
    'body' => ['ar' => 'ن', 'en' => 'b'], 'references' => ['ar' => 'م', 'en' => 'r'], 'coverImage' => 'https://covers.example.org/friday.webp', 'lifecycle' => ['state' => 'approved']]; });
$shown = $site->send(...$fill(M4Site::form($site->get('section=publication'), 'value="pub_preview"'), ['ref' => 'article:friday'] + $when));
ph(str_contains($shown, 'مقال الجمعة') && M4Site::form($shown, 'value="pub_schedule"') === null && str_contains($shown, 'تغيير بصري'), 'an article with a new cover cannot be scheduled before its screens are accepted');
$site->send(...M4Site::form($shown, 'value="m4_screen_open"'));
$copies = [];
foreach (glob("{$site->tmp}/.madar-admin/screen/*/*.sqlite") as $file) $copies[basename($file, '.sqlite')] = str_contains((string) (new PDO("sqlite:$file"))->query('SELECT published FROM library')->fetchColumn(), 'friday.webp');
ph($copies === ['after' => true, 'before' => false] && !str_contains((string) $db->query('SELECT published FROM library')->fetchColumn(), 'friday.webp'), 'the private copy shows the library after its time: ' . json_encode($copies));

// Its own page only, owners only, and never over the web.
$site->send('section=media_center', $cancel[1]);
ph(str_contains($site->last, 'افتح صفحة مواعيد النشر'), 'not from another page');
$site->get('/admin/publication-worker.php');
ph($site->status === 403, 'the runner has no address on the site');
$db->exec("UPDATE users SET role = 'editor'");
ph(!str_contains($site->get(''), 'section=publication'), 'an editor has no link');
$site->send(...$cancel);
ph($site->status === 403, 'nor the action');
$db->exec("UPDATE users SET role = 'owner'");

ph($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
echo "publication_http_test passed\n";
