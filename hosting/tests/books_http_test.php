<?php
declare(strict_types=1);
/* M7-06 over real HTTP: the owner's forms, the feed as the app reads it, and every door closed to everybody else. */
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M7=1'] as $e) putenv($e);
require __DIR__ . '/m4_http_support.php';
function bh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$site = new M4Site('books');
$site->enrol();
$db = $site->db();
$fill = static function (array $form, array $values): array { foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); } unset($f); foreach ($values as $k => $v) $form[1][] = [$k, $v]; return $form; };
$pdf = static function (int $pages, string $extra = ''): string { return "%PDF-1.4\n2 0 obj\n<< /Type /Pages /Count $pages >>\nendobj\n9 0 obj\n<< /Length 40000 >>\nstream\n" . str_repeat("made up page $pages ", 2500) . "\nendstream\nendobj\n{$extra}startxref\n9\n%%EOF\n"; };
$upload = static function (string $name, string $bytes) use ($site): string {
    $token = static fn (): array => ['csrf' => M4Site::csrf($site->get('section=media_center'))];
    $up = $site->multipart('section=media_center', $token() + ['action' => 'media_upload_start', 'name' => $name, 'bytes' => (string) strlen($bytes), 'sha256' => hash('sha256', $bytes)], null);
    bh(isset($up['uploadId']), 'upload begins: ' . substr($site->last, 0, 200));
    $site->multipart('section=media_center', $token() + ['action' => 'media_upload_chunk', 'uploadId' => $up['uploadId'], 'offset' => '0'], $bytes);
    $done = $site->multipart('section=media_center', $token() + ['action' => 'media_upload_finish', 'uploadId' => $up['uploadId']], null);
    bh(isset($done['asset']), 'upload ends: ' . substr($site->last, 0, 200));
    return $done['asset'];
};
$good = $pdf(8); $sha = hash('sha256', $good);
$asset = $upload('good.pdf', $good);
$chunk = static fn (string $t, string $d): string => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
$art = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 40, 60, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat(chr(90), 40), 60))) . $chunk('IEND', '');
$cover = $upload('cover.png', $art);
$script = $upload('script.pdf', $pdf(2, "5 0 obj\n<< /S /JavaScript /JS (x) >>\nendobj\n"));

$page = $site->get('section=books');
bh($site->status === 200 && str_contains($page, 'لا توجد كتب بعد') && str_contains($page, 'ops.css'), 'the page opens');
bh(str_contains($site->get('section=names'), 'href="./?section=books"') || str_contains($site->get('section=library_catalog'), 'href="./?section=books"'), 'the library menu leads to it');
$site->send(...M4Site::form($page, 'value="book_new"'));
bh($site->status === 303 && preg_match('/id=(bk-[a-f0-9]{12})/', $site->location(), $m) === 1, 'a new book opens its own page');
$id = $m[1]; $at = "section=books&id=$id";
$page = $site->get($at);
bh(str_contains($page, 'حق النشر مطلوب كاملًا') && preg_match('/<button class="primary" disabled>/', $page) === 1, 'an unfinished book says what it lacks, and cannot be reviewed');
$values = ['title_ar' => 'كتاب <b> تجريبي', 'title_en' => 'A test book', 'author_ar' => 'مؤلف وهمي', 'author_en' => 'Nobody Real', 'about_ar' => "سطر\nآخر", 'about_en' => 'Made up', 'category' => 'seerah', 'language' => 'ar', 'file' => $asset, 'cover' => $cover,
    'basis' => 'licence', 'holder' => 'جهة وهمية', 'proof' => 'PRIVATE-PROOF-77', 'until' => ''];
$edit = M4Site::form($page, 'value="book_save"');
$site->send(...$fill($edit, $values));
bh(str_contains($site->last, 'نص عادي فقط'), 'markup is refused with its reason');
$site->send(...$fill($edit, ['title_ar' => 'كتاب "تجريبي" & أول'] + $values));
bh($site->status === 303, 'the draft is saved');
$site->send(...$fill($edit, ['title_ar' => 'قديم'] + $values));
bh(str_contains($site->last, 'تغيّر الكتاب منذ فتحت الصفحة'), 'the same old form does not write twice');
$page = $site->get($at);
bh(str_contains($page, '8 صفحة') && str_contains($page, 'كتاب &quot;تجريبي&quot; &amp; أول') && !str_contains($page, '<button class="primary" disabled>'), 'the page shows the checked file and escapes words');
preg_match('/href="([^"]*media_center[^"]*file=[^"]*)"/', $page, $m);
bh($site->get(html_entity_decode(substr($m[1], 3))) === $good, 'the owner can open the very file');

$feed = static fn (): array => json_decode($site->get('feed=books'), true);
bh($feed() === ['version' => 1, 'categories' => [], 'books' => []], 'before publishing, readers have an empty list');
$review = $site->send(...M4Site::form($site->get($at), 'value="book_publish_preview"'));
bh($site->status === 200 && str_contains($review, 'PRIVATE-PROOF-77') && str_contains($review, $sha) && str_contains($review, 'dir="ltr"') && $feed()['books'] === [], 'the review shows the book in both languages and publishes nothing');
preg_match('/class="book-card".*?<img src="([^"]+)"/s', $review, $m);
bh($site->get(html_entity_decode(substr($m[1] ?? '', 3))) === $art, 'the owner sees the cover in the review');
$go = M4Site::form($review, 'value="book_publish"');
$site->send(...$fill($go, ['m4_token' => str_repeat('a', 48)]));
bh($feed()['books'] === [], 'a made-up confirmation does nothing');
$site->send(...$go);
bh($site->status === 303, 'published from the review: ' . substr(strip_tags($site->last), 0, 300));

// ---- As the app reads it: nobody signed in, no cookies.
$url = $site->url('');
$ask = static function (string $query, array $headers = [], string $method = 'GET') use ($site): array {
    $body = @file_get_contents($site->url($query), false, stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'header' => $headers, 'timeout' => 20, 'follow_location' => 0]]));
    $head = $http_response_header ?? [];
    preg_match('#^HTTP/\S+ (\d+)#', $head[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), (string) $body, implode("\n", $head)];
};
[$code, $body, $head] = $ask('feed=books');
$list = json_decode($body, true);
bh($code === 200 && str_contains($head, 'application/json') && count($list['books']) === 1 && $list['books'][0]['pages'] === 8 && !str_contains($body, 'PRIVATE-PROOF') && !str_contains($head, 'Set-Cookie'), 'the public list');
preg_match('/ETag: (\S+)/i', $head, $m);
bh($ask('feed=books', ["If-None-Match: $m[1]"])[0] === 304 && $ask('feed=books', ["X-If-None-Match: $m[1]"])[0] === 304, 'an unchanged list is not sent again');
[$code, $body, $head] = $ask("feed=book&id=$id&v=$sha");
bh($code === 200 && $body === $good && str_contains($head, 'application/pdf') && str_contains($head, 'attachment') && str_contains($head, 'nosniff') && str_contains($head, 'noindex'), 'the file, as a download and not a page');
[$code, $body, $head] = $ask("feed=book&id=$id&v=$sha", ['Range: bytes=1000-']);
bh($code === 206 && $body === substr($good, 1000) && str_contains($head, 'Content-Range: bytes 1000-'), 'a broken download goes on from where it stopped');
bh($ask("feed=book&id=$id&v=$sha", ['Range: bytes=9999999-'])[0] === 416, 'a part that is not there');
[$code, $body, $head] = $ask("feed=book-cover&id=$id&v=" . $list['books'][0]['cover']);
bh($code === 200 && $body === $art && str_contains($head, 'image/png'), 'the cover, for a reader');
foreach (["feed=book&id=$id&v=" . str_repeat('0', 64), "feed=book&id[]=$id&v=$sha", "feed=book&id=../../x&v=$sha", "feed=book-cover&id=$id&v=" . substr($sha, 0, 16), 'feed=book'] as $q) bh($ask($q)[0] === 404 || $ask($q)[0] === 400, "refused: $q");
bh($ask('feed=books', [], 'POST')[0] !== 200 && $ask('feed=books', [], 'HEAD')[1] === '', 'reading only');
bh(!str_contains($ask($at)[1], 'PRIVATE-PROOF'), 'the page is not for a stranger');

// ---- A file with scripts, then taking the book back.
$site->send(...$fill(M4Site::form($site->get($at), 'value="book_save"'), ['file' => $script]));
bh(str_contains($site->get($at), 'فيه أوامر برمجية') && count($feed()['books']) === 1, 'a file with scripts is refused, and readers keep what they have');
$review = $site->send(...M4Site::form($site->get($at), 'value="book_withdraw_preview"'));
bh(str_contains($review, 'لا يظهر هذا الكتاب') && count($feed()['books']) === 1, 'the withdrawal is reviewed first');
$site->send(...M4Site::form($review, 'value="book_withdraw"'));
bh($feed()['books'] === [] && $ask("feed=book&id=$id&v=$sha")[0] === 404, 'withdrawn: the list and the file at once');
$review = $site->send(...M4Site::form($site->get($at), 'value="book_rollback_preview"'));
$site->send(...M4Site::form($review, 'value="book_rollback"'));
bh($ask("feed=book&id=$id&v=$sha")[1] === $good, 'and back again, the same file');
$log = implode(' ', $db->query('SELECT detail FROM audit')->fetchAll(PDO::FETCH_COLUMN));
bh(str_contains($log, $id) && !str_contains($log, 'PRIVATE-PROOF'), 'the record names the book, never the proof');
bh($site->complaints() === '', 'no warning in the server log: ' . $site->complaints());
$site->close();

// ---- Off: as before M7.
putenv('MADAR_M7=0');
$site = new M4Site('booksoff');
$site->enrol();
bh(!str_contains($site->get('section=library_catalog'), 'section=books'), 'no menu entry while M7 is off');
bh(json_decode($site->get('feed=books'), true) === null, 'and no feed');
$site->close();
echo "books http: all checks passed\n";
