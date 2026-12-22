<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M5-01: the media center over real HTTP: the owner scans, reads where a file is used, files it under a label and downloads it. */
function ma(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$site = new M4Site('media-center');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
mkdir("{$site->tmp}/site/journey-media/ramadan-v2", 0700, true);
mkdir("{$site->tmp}/site/uploads", 0700, true);
file_put_contents("{$site->tmp}/site/journey-media/ramadan-v2/cover.png", $png);
mkdir("{$site->tmp}/site/Prophet Stories");
file_put_contents("{$site->tmp}/site/uploads/lonely.png", $png . 'x');
$db = $site->db();
$body = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$body['appearance']['sections'][] = ['id' => 'ramadan', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'دروس <رمضان>', 'en' => 'Ramadan'], 'items' => [], 'seasons' => [['id' => 'season-5', 'title' => ['ar' => 'الخامس', 'en' => 'Fifth'], 'cover' => 'https://quran.abdulrahmanalsaeed.com/journey-media/ramadan-v2/cover.png', 'episodes' => []]]];
$db->prepare('UPDATE library SET draft = ?')->execute([json_encode($body, JSON_UNESCAPED_UNICODE)]);

$page = $site->get('section=media_center');
ma($site->status === 200 && str_contains($page, 'لم يُفحص شيء بعد') && str_contains($page, 'media.css') && str_contains($page, 'media.js'), 'the page opens before any scan');
ma(str_contains($page, 'href="./?section=media_center"'), 'the menu reaches it');

// The script's way: one JSON answer after another until it ends.
$form = M4Site::form($page, 'value="media_scan"');
$steps = 0;
do {
    $answer = json_decode($site->send($form[0], $form[1], ['Accept: application/json']), true);
    ma($site->status === 200 && isset($answer['status']), 'a step answers in JSON: ' . $site->last);
} while ($answer['status'] === 'running' && ++$steps < 60);
ma($answer['status'] === 'complete', 'the scan of the assembled dashboard completes: ' . json_encode($answer, JSON_UNESCAPED_UNICODE));

$page = $site->get('section=media_center');
preg_match('#href="([^"]*)">(?:<bdi>)?(?:cover\.png|journey-media/ramadan-v2/cover\.png)#', $page, $m);
ma($m !== [], 'the cover is listed');
$link = html_entity_decode(substr($m[1], 3));
$asset = $site->get($link);
ma(str_contains($asset, 'دروس &lt;رمضان&gt;') && !str_contains($asset, '<رمضان>'), 'the place is named, escaped');
ma(str_contains($asset, 'section=library_sections') && str_contains($asset, 'لا، للأسباب التالية'), 'it links to the place and refuses removal');

// Without the script.
$after = $site->submit('section=media_center', ['value="media_verify"']);
ma(str_contains($after, 'فُحصت بصمة'), 'the digests are proven from a plain form');
$after = $site->submit($link, ['value="media_folder"'], ['folder' => 'banners']);
ma(str_contains($after, 'تغيّر مجلد العرض') && str_contains($site->at, 'id=md-'), 'filing returns to the file');
ma(is_file("{$site->tmp}/site/journey-media/ramadan-v2/cover.png"), 'and the file stayed');

// The file itself: a picture inside, a download with ranges, nothing for a stranger or a made-up version.
preg_match('/file=(md-[a-f0-9]+)(?:&amp;|&)v=(\d+)/', $asset, $v);
$file = "section=media_center&file={$v[1]}&v={$v[2]}";
ma($site->get($file) === $png && in_array('Content-Type: image/png', $site->headers, true), 'the picture');
ma($site->get($file . '&download=1', ['Range: bytes=0-3']) === "\x89PNG" && $site->status === 206 && in_array('Content-Type: application/octet-stream', $site->headers, true), 'a resumable download');
$site->get("section=media_center&file={$v[1]}&v=999999");
ma($site->status === 404, 'another version');
$site->get($file, ['Range: bytes=900000-']);
ma($site->status === 416, 'an impossible range');
$was = $site->signedIn([]);
$site->get($file);
ma($site->status === 403, 'a stranger gets no file');
$site->signedIn($was);

// An editor neither sees nor calls it.
$db->exec("UPDATE users SET role = 'editor'");
ma(!str_contains($site->get(''), 'section=media_center'), 'an editor has no link');
$site->send($form[0], $form[1], ['Accept: application/json']);
ma($site->status === 403, 'an editor may not scan: ' . $site->status);
$site->get($file);
ma($site->status === 403, 'nor read a file');
$db->exec("UPDATE users SET role = 'owner'");

// English.
$en = $site->get('section=media_center&lang=en');
ma($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
echo "media_center_http_test passed\n";
