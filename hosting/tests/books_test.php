<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';
putenv('MADAR_M7=1');
require_once "$mediaTmp/site/admin/books-public.php";
require_once "$mediaTmp/site/admin/books-admin.php";

/* M7-06: books from a draft to a reader and back, with made-up PDF files only. */

/** A small real PDF. [$extra] is written as another object; [$packed] puts it inside a packed object list, where it cannot be seen from outside. */
function bpdf(int $pages = 3, string $extra = '', bool $packed = false, string $seed = ''): string
{
    $kids = implode(' ', array_map(static fn (int $i): string => (10 + $i) . ' 0 R', range(1, $pages)));
    $out = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [$kids] /Count $pages >>\nendobj\n";
    for ($i = 1; $i <= $pages; $i++) {
        $text = "BT /F1 24 Tf 40 700 Td (Page $i $seed) Tj ET /JS is only text in here /Encrypt";   // words inside a page's own drawing are not commands
        $out .= (10 + $i) . " 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents " . (100 + $i) . " 0 R >>\nendobj\n" . (100 + $i) . " 0 obj\n<< /Length " . strlen($text) . " >>\nstream\n$text\nendstream\nendobj\n";
    }
    if ($extra !== '' && !$packed) $out .= "500 0 obj\n$extra\nendobj\n";
    if ($extra !== '' && $packed) { $z = gzcompress("500 0 $extra"); $out .= "501 0 obj\n<< /Type /ObjStm /N 1 /First 6 /Filter /FlateDecode /Length " . strlen($z) . " >>\nstream\r\n$z\r\nendstream\nendobj\n"; }
    return $out . "trailer\n<< /Root 1 0 R >>\nstartxref\n9\n%%EOF\n";
}
function bfile(string $bytes): string { $p = tempnam(sys_get_temp_dir(), 'bk'); file_put_contents($p, $bytes); return $p; }
/** Uploads bytes the way the owner's page does. */
function bupload(PDO $db, array $owner, string $name, string $bytes): string
{
    $up = mediaUploadStart($db, $owner, $name, strlen($bytes), hash('sha256', $bytes));
    if (isset($up['duplicate'])) return $up['duplicate'];
    for ($at = 0; $at < strlen($bytes); $at += $up['chunkBytes']) mediaUploadPart($db, $owner, $up['uploadId'], $at, substr($bytes, $at, $up['chunkBytes']));
    return mediaUploadFinish($db, $owner, $up['uploadId'])['asset'];
}

// ---- The PDF itself.
$facts = static function (string $bytes): array { $p = bfile($bytes); try { return bookPdfFacts($p); } finally { unlink($p); } };
mcheck($facts(bpdf(7)) === ['pages' => 7, 'problem' => ''], 'a sound file, and words inside a page are only words');
mcheck($facts(bpdf(3, '<< /Type /Annots >>', true))['problem'] === '', 'a packed list with nothing in it that runs');
foreach (['Encrypt' => '<< /Encrypt 9 0 R >>', 'JavaScript' => '<< /S /JavaScript /JS (app.alert(1)) >>', 'Launch' => '<< /S /Launch /F (cmd.exe) >>', 'EmbeddedFile' => '<< /Type /EmbeddedFile >>', 'RichMedia' => '<< /Subtype /RichMedia >>',
    'XFA' => '<< /XFA 4 0 R >>', 'SubmitForm' => '<< /S /SubmitForm >>', 'JS' => '<< /JS(x) >>'] as $why => $object) {
    mcheck($facts(bpdf(2, $object))['problem'] === $why, "refused: $why");
    mcheck($facts(bpdf(2, $object, true))['problem'] === $why, "refused when packed away: $why");
}
mcheck($facts(bpdf(2, '<< /S /J#61va#53cript >>'))['problem'] === 'JavaScript', 'a name written with codes is still that name');
mcheck($facts(bpdf(2, '<< /JSX 1 /Encrypted false >>'))['problem'] === '', 'a longer name is another name');
$sound = bpdf(5);
mcheck($facts(substr($sound, 0, (int) (strlen($sound) * .6)))['problem'] === 'cut', 'a file cut short');
mcheck($facts(str_replace("endstream", 'endstre_m', $sound))['problem'] === 'cut', 'a stream that never ends');
mcheck($facts('<html>' . $sound)['problem'] === 'type' && $facts(str_repeat('x', 5000))['problem'] === 'type', 'not a PDF');
mcheck($facts("%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\nstartxref\n9\n%%EOF\n")['problem'] === 'empty', 'no pages');
$odd = str_replace('/Filter /FlateDecode', '/Filter /LZWDecode', bpdf(2, '<< /Type /Annots >>', true));
mcheck($facts($odd)['problem'] === 'packed', 'what cannot be unpacked is not called clean');
mcheck($facts(bpdf(1, '<< /Count 9999 >>'))['problem'] === 'large', 'too many pages');
// A name lying across two reads of a megabyte is still seen.
foreach ([-7, -3, 0] as $shift) {
    $head = "%PDF-1.4\n2 0 obj\n<< /Type /Pages /Count 1 >>\nendobj\n";
    $pad = str_repeat("9 0 obj\n<< /A 1 >>\nendobj\n", 41000);
    $edge = $head . substr($pad, 0, 1048576 - strlen($head) + $shift - 4) . "\n<< /JavaScript 1 >>\nendobj\n" . str_repeat("9 0 obj\n<< /A 1 >>\nendobj\n", 50) . "startxref\n9\n%%EOF\n";
    mcheck($facts($edge)['problem'] === 'JavaScript', "across two reads ($shift)");
}
$big = "%PDF-1.4\n2 0 obj\n<< /Type /Pages /Count 4 >>\nendobj\n9 0 obj\n<< /Length 1 >>\nstream\n" . random_bytes(3 * 1048576) . "\nendstream\nendobj\nstartxref\n9\n%%EOF\n";
mcheck($facts($big) === ['pages' => 4, 'problem' => ''], 'chance bytes in a picture are not commands');

// ---- From the draft to a reader.
$db = mproject([]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$now = strtotime('2027-01-10 09:00 UTC');
$pdf = bupload($db, $owner, 'first.pdf', bpdf(12, '', false, 'one'));
$pdf2 = bupload($db, $owner, 'second.pdf', bpdf(20, '', false, 'two'));
$bad = bupload($db, $owner, 'locked.pdf', bpdf(2, '<< /Encrypt 9 0 R >>'));
$cover = bupload($db, $owner, 'cover.png', mpng(5, 40));
$draft = ['title' => ['ar' => 'كتاب تجريبي', 'en' => 'A test book'], 'author' => ['ar' => 'مؤلف وهمي', 'en' => 'Nobody Real'], 'about' => ['ar' => 'وصف للتجربة', 'en' => 'Made up for the test'], 'category' => 'fiqh', 'language' => 'ar', 'file' => $pdf, 'cover' => $cover,
    'rights' => ['basis' => 'permission', 'holder' => 'دار وهمية', 'proof' => 'letter 12 / SECRET-PROOF', 'until' => '2027-03-31']];
$id = bookCreate($db, $owner);
mcheck(preg_match('/^bk-[a-f0-9]{12}$/', $id) === 1 && booksPayload($db, $now)['books'] === [], 'a new book is a draft only');
mcheck(count(bookProblems($db, bookRow($db, $id)['draft'], $now)) === 5, 'an empty draft names all it lacks: three texts, the file and the right');
mrefuse(static fn () => bookCreate($db, ['id' => 2, 'role' => 'editor']), 'للمالك');
bookSave($db, $owner, $id, 1, $draft);
mrefuse(static fn () => bookSave($db, $owner, $id, 1, $draft), 'تغيّر الكتاب');
mcheck(bookRow($db, $id)['revision'] === 2, 'an old page does not write over a newer draft');
foreach ([[['category' => 'novels'], 'التصنيف'], [['language' => 'fr'], 'لغة'], [['title' => ['ar' => str_repeat('ا', 151), 'en' => 'x']], '150'], [['about' => ['ar' => '<script>x', 'en' => '']], 'نص عادي'], [['file' => $cover], 'PDF'], [['file' => 'nope'], ''], [['cover' => $pdf], ''],
    [['rights' => ['until' => '2027-02-30'] + $draft['rights']], 'تاريخ'], [['rights' => ['basis' => 'found it'] + $draft['rights']], 'سند']] as [$change, $why]) mrefuse(static fn () => bookSave($db, $owner, $id, 2, $change + $draft), $why);
mcheck(bookRow($db, $id)['revision'] === 2, 'a refused save changes nothing');

$publish = static function (string $mode = 'publish', int $version = 0) use ($db, $owner, $id, $now): array { $p = bookPreview($db, $owner, $id, $mode, $version, $now); return bookConfirm($db, $owner, $id, $mode, $p['confirmation']['token'], $version, $now); };
// No right, no book: each part of it is needed.
foreach (['basis', 'holder', 'proof'] as $part) {
    bookSave($db, $owner, $id, bookRow($db, $id)['revision'], ['rights' => [$part => ''] + $draft['rights']] + $draft);
    $p = bookPreview($db, $owner, $id, 'publish', 0, $now);
    mcheck($p['confirmation'] === null && str_contains(implode(' ', $p['problems']), 'حق النشر'), "without the $part there is nothing to confirm");
}
bookSave($db, $owner, $id, bookRow($db, $id)['revision'], ['file' => $bad] + $draft);
mcheck(str_contains(implode(' ', bookPreview($db, $owner, $id, 'publish', 0, $now)['problems']), 'مشفّر'), 'a locked file is refused with its reason');
bookSave($db, $owner, $id, bookRow($db, $id)['revision'], $draft);

$p = bookPreview($db, $owner, $id, 'publish', 0, $now);
mcheck($p['problems'] === [] && $p['confirmation'] !== null && booksPayload($db, $now)['books'] === [], 'the review itself publishes nothing');
$token = $p['confirmation']['token'];
bookSave($db, $owner, $id, bookRow($db, $id)['revision'], ['title' => ['ar' => 'عنوان آخر', 'en' => 'Another']] + $draft);
mrefuse(static fn () => bookConfirm($db, $owner, $id, 'publish', $token, 0, $now));
mcheck(booksPayload($db, $now)['books'] === [], 'an edit after the review ends its confirmation');
bookSave($db, $owner, $id, bookRow($db, $id)['revision'], $draft);
mrefuse(static fn () => bookConfirm($db, ['id' => 7, 'role' => 'owner'], $id, 'publish', bookPreview($db, $owner, $id, 'publish', 0, $now)['confirmation']['token'], 0, $now));
$p = bookPreview($db, $owner, $id, 'publish', 0, $now);
bookConfirm($db, $owner, $id, 'publish', $p['confirmation']['token'], 0, $now);
mrefuse(static fn () => bookConfirm($db, $owner, $id, 'publish', $p['confirmation']['token'], 0, $now));
$one = booksPayload($db, $now)['books'][0];
mcheck($one['id'] === $id && $one['pages'] === 12 && $one['sha256'] === hash('sha256', bpdf(12, '', false, 'one')) && $one['rights'] === ['basis' => 'permission', 'holder' => 'دار وهمية'] && $one['added'] === '2027-01-10', 'readers get the book as reviewed');
mcheck(json_encode(booksPayload($db, $now)) === json_encode($p['payload']), 'and exactly the list the review promised');
$text = booksPublicBody($db, $now);
foreach (['SECRET-PROOF', 'proof', 'asset', '2027-03-31', 'user:'] as $private) mcheck(!str_contains($text, $private), "the feed does not hold: $private");
mcheck(array_keys(json_decode($text, true)['categories']) === ['fiqh'], 'only the categories in use');
mcheck(bookPreview($db, $owner, $id, 'publish', 0, $now)['confirmation'] === null, 'the same version is not published twice');

// ---- The file, for a reader.
$v1 = $one['sha256'];
mcheck(booksPublicFile($db, 'book', $id, $v1, $now)['type'] === 'application/pdf' && booksPublicFile($db, 'book-cover', $id, $one['cover'], $now)['type'] === 'image/png', 'the file and the cover');
foreach ([['book', $id, hash('sha256', 'x')], ['book', 'bk-000000000000', $v1], ['book', "$id/../x", $v1], ['book', $id, substr($v1, 0, 16)], ['book-cover', $id, substr($v1, 0, 16)], ['book', $id, ''], ['book', $id, hash('sha256', bpdf(2, '<< /Encrypt 9 0 R >>'))]] as [$f, $i, $v]) mcheck(booksPublicFile($db, $f, $i, $v, $now) === null, "not given: $f $i $v");
$last = strtotime('2027-03-31 20:00 UTC');   // 22:00 in Cairo, still the last day
mcheck(booksPublicFile($db, 'book', $id, $v1, $last) !== null && count(booksPayload($db, $last)['books']) === 1, 'the last day of the permission counts');
$after = strtotime('2027-03-31 22:30 UTC');   // half past midnight in Cairo
mcheck(booksPublicFile($db, 'book', $id, $v1, $after) === null && booksPayload($db, $after)['books'] === [], 'the day after, the list and the file end by themselves');
mcheck(bookPreview($db, $owner, $id, 'publish', 0, $after)['confirmation'] === null, 'and it cannot be published again without a new permission');
foreach ([['bytes=0-99', 1000, [0, 99]], ['bytes=900-', 1000, [900, 999]], ['bytes=-100', 1000, [900, 999]], ['bytes=5-5000', 1000, [5, 999]], ['bytes=1000-', 1000, false], ['bytes=9-3', 1000, false], ['bytes=-', 1000, null], ['', 1000, null], ['bytes=0-1,5-6', 1000, null]] as [$h, $size, $want]) mcheck(booksRange($h, $size) === $want, "range: $h");

// ---- A newer version, then back.
$first = bookVersions($db, $id)[0]['id'];
bookSave($db, $owner, $id, bookRow($db, $id)['revision'], ['file' => $pdf2] + $draft);
mcheck(booksPayload($db, $now)['books'][0]['pages'] === 12, 'a saved draft does not reach readers');
$publish();
mcheck(booksPayload($db, $now)['books'][0]['pages'] === 20 && booksPublicFile($db, 'book', $id, $v1, $now) === null, 'the new file, and the old one is no longer given');
$publish('rollback', $first);
mcheck(booksPayload($db, $now)['books'][0]['sha256'] === $v1 && count(bookVersions($db, $id)) === 2 && booksPublicFile($db, 'book', $id, $v1, $now) !== null, 'the earlier version comes back with its own file');
mrefuse(static fn () => bookPreview($db, $owner, $id, 'rollback', 9999, $now), 'غير موجودة');

// ---- A file in use cannot be put away; the media centre knows by itself.
$refs = booksMediaRefs($db);
$key = basename(mediaCurrentFile($db, $pdf)[0]);
mcheck(in_array('published', array_column(array_filter($refs, static fn (array $r): bool => $r['key'] === $key), 'state'), true) && isset(mediaReferenceSources()['books']), 'the media centre names the book that uses the file');

// ---- Taking it back.
mrefuse(static fn () => bookDelete($db, $owner, $id, bookRow($db, $id)['revision']), 'سجله يبقى');
$publish('withdraw');
mcheck(booksPayload($db, $now)['books'] === [] && booksPublicFile($db, 'book', $id, $v1, $now) === null && booksPublicFile($db, 'book-cover', $id, $one['cover'], $now) === null, 'withdrawn: the list, the file and the cover stop at once');
mcheck(count(bookVersions($db, $id)) === 2 && bookPreview($db, $owner, $id, 'withdraw', 0, $now)['confirmation'] === null, 'its record stays, and it is not withdrawn twice');
$publish('rollback', $first);
mcheck(booksPayload($db, $now)['books'][0]['added'] === '2027-01-10', 'it can come back');
// A stored file that changed on the disk is not given out and cannot be published.
$path = mediaCurrentFile($db, $pdf)[0];
@chmod($path, 0600);
file_put_contents($path, 'x', FILE_APPEND);
mcheck(booksPublicFile($db, 'book', $id, $v1, $now) === null, 'a file of another size is not given');
$publish('withdraw');
mcheck(bookPreview($db, $owner, $id, 'rollback', $first, $now)['confirmation'] === null, 'and does not come back');
$other = bookCreate($db, $owner);
bookDelete($db, $owner, $other, 1);
mcheck(count(booksAll($db)) === 1, 'a draft nobody ever had can be deleted');

// ---- Off means off.
putenv('MADAR_M7=0');
mrefuse(static fn () => bookCreate($db, $owner), 'غير مفعّلة');
mcheck((opsEnabled() ? M7_PAGES : []) === [], 'no page while M7 is off');
putenv('MADAR_M7=1');
echo "books: all checks passed\n";
