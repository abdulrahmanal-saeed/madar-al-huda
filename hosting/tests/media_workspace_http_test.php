<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M5-02 over real HTTP, only through the forms the owner sees: upload in parts, another cover in one place and back, hold and restore. */
function ma(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$site = new M4Site('media-workspace');
$www = "{$site->tmp}/site";
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$new = $png . 'another picture';
mkdir("$www/journey-media/ramadan-v2", 0700, true);
mkdir("$www/uploads", 0700, true);
mkdir("$www/Prophet Stories");
file_put_contents("$www/journey-media/ramadan-v2/cover.png", $png);
file_put_contents("$www/uploads/lonely.png", $png . 'x');
$db = $site->db();
$body = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$season = static fn (int $n): array => ['id' => "season-$n", 'title' => ['ar' => "الموسم $n", 'en' => "Season $n"], 'cover' => 'https://quran.abdulrahmanalsaeed.com/journey-media/ramadan-v2/cover.png', 'episodes' => []];
$body['appearance']['sections'][] = ['id' => 'ramadan', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'دروس <رمضان>', 'en' => 'Ramadan'], 'items' => [], 'seasons' => [$season(1), $season(5)]];
$db->prepare('UPDATE library SET draft = ?')->execute([json_encode($body, JSON_UNESCAPED_UNICODE)]);
$covers = static fn (): array => array_column(array_slice(json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true)['appearance']['sections'], -1)[0]['seasons'], 'cover');

$page = $site->get('section=media_center');
$form = M4Site::form($page, 'value="media_scan"');
do $answer = json_decode($site->send($form[0], $form[1], ['Accept: application/json']), true); while (($answer['status'] ?? '') === 'running');
ma($answer['status'] === 'complete', 'the scan completes');
$csrf = M4Site::csrf($page);

// Upload, as the script does it.
$call = static function (array $fields, ?string $chunk = null) use ($site, $csrf): array { return $site->multipart('section=media_center', ['csrf' => $csrf] + $fields, $chunk); };
$refused = $call(['action' => 'media_upload_start', 'name' => 'x.php', 'bytes' => 100, 'sha256' => str_repeat('0', 64)]);
ma($site->status >= 400 && $refused['ok'] === false && str_contains($refused['message'], 'النوع'), 'a refused type answers in words');
$open = $call(['action' => 'media_upload_start', 'name' => 'غلاف جديد.png', 'bytes' => strlen($new), 'sha256' => hash('sha256', $new)]);
ma($open['received'] === 0, 'an upload opens');
ma($call(['action' => 'media_upload_chunk', 'uploadId' => $open['uploadId'], 'offset' => 0], substr($new, 0, 40))['received'] === 40, 'a first part');
$again = $call(['action' => 'media_upload_start', 'name' => 'غلاف جديد.png', 'bytes' => strlen($new), 'sha256' => hash('sha256', $new)]);
ma($again['uploadId'] === $open['uploadId'] && $again['received'] === 40, 'it continues');
$call(['action' => 'media_upload_chunk', 'uploadId' => $open['uploadId'], 'offset' => 40], substr($new, 40));
$uploaded = $call(['action' => 'media_upload_finish', 'uploadId' => $open['uploadId']])['asset'] ?? '';
ma(str_starts_with($uploaded, 'md-'), 'it ends as a file of the index: ' . $site->last);
$site->multipart('section=media_center', ['csrf' => 'wrong', 'action' => 'media_upload_start', 'name' => 'a.png', 'bytes' => 100, 'sha256' => str_repeat('1', 64)], null);
ma($site->status >= 400, 'a forged form is refused');

// Another cover in the fifth season only.
preg_match('#id=(md-[a-f0-9]+)">(?:<bdi>)?cover\.png#', $site->get('section=media_center'), $m);
$old = $m[1];
$asset = $site->get("section=media_center&id=$old");
[$to, $fields] = M4Site::form($asset, 'value="media_replace_preview"');
preg_match_all('#name="places\[\]" value="([^"]+)"#', $asset, $keys);
ma(count($keys[1]) === 2 && str_contains($asset, 'غلاف جديد.png'), 'two places and the new file are offered');
$fields = array_filter($fields, static fn (array $f): bool => $f[0] !== 'places[]');   // every place starts ticked; the owner leaves one
$preview = $site->send($to, [...$fields, ['places[]', html_entity_decode($keys[1][1])], ['new', $uploaded]]);
ma($site->status === 200 && str_contains($preview, 'ما الذي سيتغيّر؟') && str_contains($preview, 'دروس &lt;رمضان&gt;') && !str_contains($preview, '<رمضان>'), 'the preview is shown, escaped');
$before = $covers();
[$to, $fields] = M4Site::form($preview, 'value="media_replace_apply"');
// A use that appears after the preview.
$row = (string) $db->query('SELECT published FROM library')->fetchColumn();
$db->prepare('UPDATE library SET published = ?')->execute([$db->query('SELECT draft FROM library')->fetchColumn()]);
$stopped = $site->send($to, $fields);
ma(str_contains($stopped, 'تغيّر شيء منذ المعاينة') && $covers() === $before, 'a use that appeared stops it: ' . $site->status);
$db->prepare('UPDATE library SET published = ?')->execute([$row]);
$site->send($to, $fields);
ma($site->status === 303, 'it is carried out');
$now = $covers();
ma($now[0] === $before[0] && str_contains($now[1], '/uploads/m3/m-') && is_file($www . parse_url($now[1], PHP_URL_PATH)), 'only the fifth season changed');
$asset = $site->get("section=media_center&id=$old");
[$to, $fields] = M4Site::form($asset, 'value="media_replace_undo"');
$site->send($to, $fields);
ma($covers() === $before, 'and goes back');

// Hold the unused file, then bring it back.
preg_match('#id=(md-[a-f0-9]+)">(?:<bdi>)?lonely\.png#', $site->get('section=media_center&tab=unused'), $m);
[$to, $fields] = M4Site::form($site->get('section=media_center&tab=unused'), 'value="media_hold_preview"', 'lonely.png');
$preview = $site->send($to, [...$fields, ['ids[]', $m[1]], ['ids[]', $old]]);
ma(str_contains($preview, 'هذه الملفات لن تُحجز') && str_contains($preview, 'lonely.png'), 'the used one stays, the unused one is offered');
[$to, $fields] = M4Site::form($preview, 'value="media_hold_apply"');
foreach ($fields as $i => $f) if ($f[0] === 'reason') $fields[$i][1] = 'لم نعد نحتاجها';
$site->send($to, $fields);
clearstatcache();
ma($site->status === 303 && !is_file("$www/uploads/lonely.png"), 'it is held');
$list = $site->get('section=media_center&tab=quarantine');
preg_match('#id=(md-[a-f0-9]+)">(?:<bdi>)?lonely\.png#', $list, $m);
$held = $site->get("section=media_center&id={$m[1]}");
ma(str_contains($held, 'لم نعد نحتاجها'), 'with its reason');
[$to, $fields] = M4Site::form($held, 'value="media_restore"');
$site->send($to, $fields);
clearstatcache();
ma(file_get_contents("$www/uploads/lonely.png") === $png . 'x', 'and restored');

$audit = $db->query('SELECT action FROM audit')->fetchAll(PDO::FETCH_COLUMN);
foreach (['media_upload_finish', 'media_replace_apply', 'media_replace_undo', 'media_hold_apply', 'media_restore'] as $name) ma(in_array($name, $audit, true), "$name is in the audit log");
$db->exec("UPDATE users SET role = 'editor'");
foreach (['media_upload_start', 'media_replace_apply', 'media_hold_apply', 'media_restore', 'media_links'] as $name) {
    $site->send('section=media_center', [['csrf', $csrf], ['action', $name], ['id', $old]], ['Accept: application/json']);
    ma($site->status === 403, "an editor may not $name");
}
$db->exec("UPDATE users SET role = 'owner'");
$en = $site->get('section=media_center&lang=en');
ma($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
echo "media_workspace_http_test passed\n";
