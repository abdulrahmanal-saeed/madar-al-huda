<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';
require_once "$mediaTmp/site/admin/journeys-control.php";
require_once "$mediaTmp/site/admin/media-workspace.php";

/*
 * M5-02 (REQ-207): uploading with resume, a lighter copy, putting another file in one place and going back, a use that appears after the
 * preview, and the quarantine with a name that was taken meanwhile. All bytes are made up; no network.
 */
$site = "$mediaTmp/site";
$private = "$mediaTmp/.madar-admin";
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$host = 'https://' . MEDIA_SITE_HOST;
$cover = mpng(1);
mput("$site/Prophet Stories/index.php", '<?php');
mput("$site/journey-media/ramadan-v2/cover.png", $cover);
mput("$site/uploads/unused.png", mpng(2));
$rec = 'Library-' . str_repeat('a', 32) . '.mp3';
mput("$private/library-media/$rec", mmp3(1));
$episode = ['id' => 'ep-1', 'number' => 1, 'title' => ['ar' => 'الأولى', 'en' => 'One'], 'media' => ['audio' => ['file' => $rec, 'bytes' => strlen(mmp3(1)), 'sha256' => hash('sha256', mmp3(1))]]];
$season = static fn (int $n, array $episodes = []): array => ['id' => "season-$n", 'title' => ['ar' => "الموسم $n", 'en' => "Season $n"], 'cover' => "$host/journey-media/ramadan-v2/cover.png", 'episodes' => $episodes];
$db = mproject(['library' => ['articles' => []], 'appearance' => ['sections' => [['id' => 'lessons', 'kind' => 'links', 'title' => ['ar' => 'دروس', 'en' => 'Lessons'], 'seasons' => [$season(1, [$episode]), $season(5)]]]]]);
jrnMigrate($db);
$db->prepare('INSERT INTO journey_definition_revisions VALUES(?, 1, 0, ?, ?, ?, 1)')->execute(['ramadan-v2', json_encode(['title' => ['ar' => 'رحلة إلى رمضان']]), str_repeat('0', 64), 'test']);
$db->exec("INSERT INTO journey_definition_heads VALUES('ramadan-v2', 1, 1)");
$db->prepare('INSERT INTO journey_settings VALUES(?, ?, ?, 1)')->execute(['ramadan-v2', json_encode(['enabled' => true, 'homeVisible' => true, 'homePriority' => 1, 'offline' => true, 'cover' => '/journey-media/ramadan-v2/cover.png']), 'test']);
m3Draft($db);
$draft = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$published = (string) $db->query('SELECT published FROM library')->fetchColumn();
mediaWorkspaceMigrate($db);

/** Uploads bytes in parts the way the page does. */
$send = static function (string $name, string $bytes, int $part = 700) use ($db, $owner): array {
    $open = mediaUploadStart($db, $owner, $name, strlen($bytes), hash('sha256', $bytes));
    if (isset($open['duplicate'])) return $open;
    for ($at = $open['received']; $at < strlen($bytes);) $at = mediaUploadPart($db, $owner, $open['uploadId'], $at, substr($bytes, $at, $part))['received'];
    return mediaUploadFinish($db, $owner, $open['uploadId']);
};

// ---- Uploading.
mrefuse(static fn () => mediaUploadStart($db, ['id' => 2, 'role' => 'editor'], 'a.png', 100, str_repeat('0', 64)), 'للمالك فقط');
foreach (['a.svg', 'a.php', 'noext', '..', 'a.png.exe'] as $bad) mrefuse(static fn () => mediaUploadStart($db, $owner, $bad, 100, str_repeat('0', 64)));
mrefuse(static fn () => mediaUploadStart($db, $owner, 'a.png', MEDIA_UPLOAD_MAX + 1, str_repeat('0', 64)), 'حجم');
$big = mmp3(5, 30);
$sha = hash('sha256', $big);
$open = mediaUploadStart($db, $owner, 'C:\\music\\درس.mp3', strlen($big), $sha);
mcheck($open['received'] === 0 && $open['chunkBytes'] >= 65536 && $open['chunkBytes'] <= MEDIA_UPLOAD_CHUNK, 'a new upload');
$id = $open['uploadId'];
mcheck(mediaUploadPart($db, $owner, $id, 0, substr($big, 0, 1000))['received'] === 1000, 'the first part');
mcheck(mediaUploadPart($db, $owner, $id, 0, substr($big, 0, 1000))['received'] === 1000, 'a part sent twice counts once');
mrefuse(static fn () => mediaUploadPart($db, $owner, $id, 5000, 'x'), '1000');
mrefuse(static fn () => mediaUploadPart($db, $owner, $id, 1000, str_repeat('x', strlen($big))), 'غير مقبول');
mrefuse(static fn () => mediaUploadFinish($db, $owner, $id), 'غير مكتمل');
mrefuse(static fn () => mediaUploadPart($db, ['id' => 9, 'role' => 'owner'], $id, 1000, 'x'), 'غير موجود');
$again = mediaUploadStart($db, $owner, 'درس.mp3', strlen($big), $sha);
mcheck($again['uploadId'] === $id && $again['received'] === 1000, 'the same file goes on from where it stopped');
mcheck((int) $db->query('SELECT COUNT(*) FROM media_uploads')->fetchColumn() === 1, 'and is one upload');
mediaUploadPart($db, $owner, $id, 1000, substr($big, 1000));
$lesson = mediaUploadFinish($db, $owner, $id)['asset'];
$a = mediaAsset($db, $lesson);
mcheck($a['store'] === 'files' && $a['title'] === 'درس.mp3' && $a['kind'] === 'audio' && $a['versions'][0]['sha256'] === $sha && $a['versions'][0]['checked_at'] !== null, 'the file is in the index at once, proven');
mcheck(is_file("$private/media-files/$sha.mp3") && glob("$private/media-uploads/*") === [], 'stored under its digest, nothing left over');
mcheck($send('other name.mp3', $big) === ['duplicate' => $lesson], 'the same bytes under another name are not stored twice');
// Damaged on the way, or not what the name says: this file fails alone and leaves nothing.
$open = mediaUploadStart($db, $owner, 'x.mp3', strlen($big), hash('sha256', 'other'));
mediaUploadPart($db, $owner, $open['uploadId'], 0, $big);
mrefuse(static fn () => mediaUploadFinish($db, $owner, $open['uploadId']), 'بصمة ما وصل');
mrefuse(static fn () => $send('page.png', str_repeat('<?php echo 1; ?>', 20)), 'ليس PNG');
mrefuse(static fn () => $send('song.mp3', mpng(40, 40)), 'ليس MP3');
mrefuse(static fn () => $send('broken.png', substr(mpng(3, 16), 0, 20) . str_repeat("\0", 60)), '');
mcheck(glob("$private/media-uploads/*") === [] && count(glob("$private/media-files/*")) === 1 && (int) $db->query('SELECT COUNT(*) FROM media_uploads')->fetchColumn() === 0, 'refused files leave no trace');
// Full quota: refused before a byte is taken, counting uploads that are still open.
putenv('MADAR_MEDIA_QUOTA_BYTES=' . (strlen($big) + 3000));
$first = mediaUploadStart($db, $owner, 'q1.mp3', 2000, hash('sha256', 'q1'));
mrefuse(static fn () => mediaUploadStart($db, $owner, 'q2.mp3', 2000, hash('sha256', 'q2')), 'ممتلئة');
mediaUploadCancel($db, $owner, $first['uploadId']);
mcheck(isset(mediaUploadStart($db, $owner, 'q2.mp3', 2000, hash('sha256', 'q2'))['uploadId']), 'cancelling gives the space back');
putenv('MADAR_MEDIA_QUOTA_BYTES');
mcheck(isset(mediaUploadStart($db, $owner, 'q3.mp3', 2000, hash('sha256', 'q3'), '', time() + MEDIA_UPLOAD_TTL + 10)['uploadId']) && (int) $db->query('SELECT COUNT(*) FROM media_uploads')->fetchColumn() === 1, 'an upload nobody continued is dropped');
$db->exec('DELETE FROM media_uploads');
array_map('unlink', glob("$private/media-uploads/*"));

// ---- The scan sees the same files under the same identity.
$scan = mscan($db);
mcheck($scan['status'] === 'complete', 'the scan completes: ' . json_encode($scan['steps'], JSON_UNESCAPED_UNICODE));
mcheck(mediaAsset($db, $lesson)['title'] === 'درس.mp3' && count(mediaAsset($db, $lesson)['versions']) === 1 && mediaAsset($db, $lesson)['versions'][0]['checked_at'] !== null, 'the scan keeps the uploaded file as it was');
mcheck(mediaRemovalVerdict($db, $lesson)['allowed'], 'an uploaded file nobody uses');

// ---- Words about a file.
mediaMetaSave($db, $owner, $lesson, ['title_ar' => ' تلاوة <b> ', 'alt_en' => 'A lesson', 'tags' => 'رمضان، درس']);
mcheck(mediaMeta($db, $lesson)['title_ar'] === 'تلاوة <b>' && mediaList($db, ['q' => 'رمضان، درس'])['total'] === 1, 'the description is kept and searched');
mrefuse(static fn () => mediaMetaSave($db, $owner, $lesson, ['title_ar' => str_repeat('ا', 151)]), 'أطول');

// ---- A lighter copy.
if (function_exists('imagewebp')) {
    $make = static function (int $w, int $h, callable $draw, string $type) use ($mediaTmp): string {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false); imagesavealpha($im, true);
        $draw($im);
        $type === 'png' ? imagepng($im, "$mediaTmp/t") : imagejpeg($im, "$mediaTmp/t", 95);
        return (string) file_get_contents("$mediaTmp/t");
    };
    $noise = static function (GdImage $im): void { mt_srand(7); for ($y = 0; $y < imagesy($im); $y += 4) for ($x = 0; $x < imagesx($im); $x += 4) imagefilledrectangle($im, $x, $y, $x + 3, $y + 3, imagecolorallocate($im, ($x + mt_rand(0, 30)) % 256, ($y + mt_rand(0, 30)) % 256, 90)); };
    $photo = $make(1200, 800, $noise, 'png');
    $big = $send('photo.png', $photo)['asset'];
    $r = mediaOptimize($db, $owner, $big, 720, 'webp', 80);
    $copy = mediaAsset($db, $r['asset']);
    mcheck($r['after']['width'] === 720 && $r['after']['height'] === 480 && $r['saved'] > 0 && $r['likeness'] > 90 && $copy['versions'][0]['role'] === 'derivative' && $copy['versions'][0]['width'] === 720, 'a smaller copy with its numbers: ' . json_encode($r));
    mcheck(hash_file('sha256', mediaPath(mediaAsset($db, $big)['versions'][0]['location'])) === hash('sha256', $photo), 'the original is the same');
    $files = count(glob("$private/media-files/*"));
    $r = mediaOptimize($db, $owner, $copy['id'], 0, 'png', 90);
    mcheck($r['asset'] === null && count(glob("$private/media-files/*")) === $files && glob("$private/media-uploads/*") === [], 'a copy that is not smaller is not kept');
    $clear = $send('clear.png', $make(300, 300, static function (GdImage $im) use ($noise): void { $noise($im); imagefilledrectangle($im, 50, 50, 200, 200, imagecolorallocatealpha($im, 0, 0, 0, 127)); }, 'png'))['asset'];
    mrefuse(static fn () => mediaOptimize($db, $owner, $clear, 0, 'jpg', 80), 'شفافية');
    $r = mediaOptimize($db, $owner, $clear, 0, 'webp', 80);
    mcheck((imagecolorat(imagecreatefromwebp(mediaPath(mediaAsset($db, $r['asset'])['versions'][0]['location'])), 100, 100) >> 24 & 0x7f) === 127, 'transparency survives');
    // The tool fails half-way: the original stays, nothing new appears.
    file_put_contents("$private/media-files/" . hash('sha256', $photo) . '.png', substr($photo, 0, 4000));
    mrefuse(static fn () => mediaOptimize($db, $owner, $big, 512, 'webp', 80), 'تغيّر أو تلف');
    file_put_contents("$private/media-files/" . hash('sha256', $photo) . '.png', $photo);
    mrefuse(static fn () => mediaOptimize($db, $owner, $lesson, 512, 'webp', 80), 'للصور فقط');
    mrefuse(static fn () => mediaOptimize($db, $owner, $big, 100, 'webp', 80), 'غير مقبول');
    $limit = ini_get('memory_limit');
    $cut = "\x89PNG\r\n\x1a\n" . substr($photo, 8, 2000);
    $half = $send('half.png', $cut)['asset'];
    $before = count(glob("$private/media-files/*"));
    mrefuse(static fn () => @mediaOptimize($db, $owner, $half, 512, 'webp', 80), 'الأصل كما هو');
    mcheck(count(glob("$private/media-files/*")) === $before && glob("$private/media-uploads/*") === [], 'a failed copy leaves nothing');
} else echo "GD is not here: the copy tests are NOT_RUN\n";

// ---- Another cover in one of the three places, then back.
$old = mediaAssetId('site', 'journey-media/ramadan-v2/cover.png');
$new = $send('new-cover.png', mpng(9, 8))['asset'];
$places = array_filter(mediaEditable($db), static fn (array $p): bool => mediaAssetId($p['store'], $p['key']) === $old);
mcheck(count($places) === 3 && array_column($places, 'writer') === ['library', 'library', 'journey'], 'two seasons and the journey: ' . json_encode(array_keys($places)));
$fifth = array_keys($places)[1];
mcheck(str_contains($places[$fifth]['label'], 'الموسم 5'), 'the fifth lesson’s cover');
$was = $draft();
$view = mediaReplacePreview($db, $owner, $old, $new, [$fifth]);
mcheck($draft() === $was && !is_dir("$site/uploads/m3"), 'the preview writes nothing');
mcheck(count(array_filter($view['kept'], static fn (array $u): bool => $u['state'] === 'published')) === 3 && count(array_filter($view['kept'], static fn (array $u): bool => $u['state'] === 'draft')) === 1, 'it names what keeps the old cover: ' . json_encode($view['kept'], JSON_UNESCAPED_UNICODE));
mrefuse(static fn () => mediaReplaceApply($db, $owner, $old, $new, [array_keys($places)[0]], $view['confirmation']['token']), 'تغيّر شيء');
$done = mediaReplaceApply($db, $owner, $old, $new, [$fifth], $view['confirmation']['token']);
$now = $draft();
$url = $now['appearance']['sections'][0]['seasons'][1]['cover'];
mcheck(str_starts_with($url, "$host/uploads/m3/m-") && file_get_contents($site . parse_url($url, PHP_URL_PATH)) === mpng(9, 8), 'the fifth lesson names a public copy of the new file: ' . $url);
$was['appearance']['sections'][0]['seasons'][1]['cover'] = $url;
mcheck($now === $was, 'and nothing else in the draft changed');
mcheck((string) $db->query('SELECT published FROM library')->fetchColumn() === $published && file_get_contents("$site/journey-media/ramadan-v2/cover.png") === $cover, 'readers see the old cover at its old address');
mcheck((int) $db->query('SELECT revision FROM library')->fetchColumn() === 6, 'the draft has a new revision, so an open editor cannot write over it');
mrefuse(static fn () => mediaReplaceApply($db, $owner, $old, $new, [$fifth], $view['confirmation']['token']));
$undo = mediaReplaceUndo($db, $owner, $done['id']);
mcheck($draft()['appearance']['sections'][0]['seasons'][1]['cover'] === "$host/journey-media/ramadan-v2/cover.png" && $undo['old'] === $old, 'going back');
mrefuse(static fn () => mediaReplaceUndo($db, $owner, $done['id']), 'من قبل');

// A use that appears after the preview stops the whole operation.
$view = mediaReplacePreview($db, $owner, $old, $new, [$fifth]);
$body = $draft();
$body['appearance']['sections'][0]['cover'] = "$host/journey-media/ramadan-v2/cover.png";
$db->prepare('UPDATE library SET published = ?')->execute([encode($body)]);   // even one that is not in the draft we change
$before = $draft();
mrefuse(static fn () => mediaReplaceApply($db, $owner, $old, $new, [$fifth], $view['confirmation']['token']), 'تغيّر شيء');
mcheck($draft() === $before && (int) $db->query('SELECT COUNT(*) FROM media_replacements WHERE undone_at IS NULL')->fetchColumn() === 0, 'nothing was written');
$db->prepare('UPDATE library SET published = ?')->execute([$published]);
// Someone else's confirmation, and a source that cannot be read.
$view = mediaReplacePreview($db, $owner, $old, $new, [$fifth]);
mrefuse(static fn () => mediaReplaceApply($db, ['id' => 7, 'role' => 'owner'], $old, $new, [$fifth], $view['confirmation']['token']), 'مستخدمًا آخر');
$db->exec('ALTER TABLE journey_media RENAME TO journey_media_off');
$db->exec('CREATE VIEW journey_media AS SELECT 1 AS broken');
$db->exec('DROP VIEW journey_media');
$db->exec('CREATE TABLE journey_media(broken TEXT)');
mrefuse(static fn () => mediaReplacePreview($db, $owner, $old, $new, [$fifth]), 'تعذّرت قراءة');
$db->exec('DROP TABLE journey_media');
$db->exec('ALTER TABLE journey_media_off RENAME TO journey_media');

// All places at once, with the design and a recording; and an undo after someone changed one of them.
$view = mediaReplacePreview($db, $owner, $old, $new, array_keys($places));
$all = mediaReplaceApply($db, $owner, $old, $new, array_keys($places), $view['confirmation']['token']);
$journey = jrnControlDraft($db, 'ramadan-v2')['body'];
mcheck(preg_match('#^/journey-media/ramadan-v2/m-[a-f0-9]{32}\.png$#D', $journey['cover']) === 1 && is_file($site . $journey['cover']) && $journey['enabled'] === true && $journey['homePriority'] === 1, 'the journey draft has the new cover and its other settings: ' . json_encode($journey));
mcheck(jrnSettings($db, 'ramadan-v2')['cover'] === '/journey-media/ramadan-v2/cover.png', 'the live journey is as it was');
$body = $draft();
$body['appearance']['sections'][0]['seasons'][0]['cover'] = "$host/uploads/m3/else.png";
$db->prepare('UPDATE library SET draft = ?, revision = revision + 1')->execute([encode($body)]);
mrefuse(static fn () => mediaReplaceUndo($db, $owner, $all['id']), 'تغيّر بعد الاستبدال');
mcheck($draft() === $body && jrnControlDraft($db, 'ramadan-v2')['body']['cover'] === $journey['cover'], 'and nothing went back half-way');

$slots = array_filter(mediaEditable($db), static fn (array $p): bool => $p['writer'] === 'design' && end($p['path']) === 'logoLight');
$logo = array_values($slots)[0];
$bundled = mediaAssetId($logo['store'], $logo['key']);
mscan($db);
$view = mediaReplacePreview($db, $owner, $bundled, $new, [array_keys($slots)[0]]);
mcheck($view['warnings'] !== [], 'a design that is off is said');
$r = mediaReplaceApply($db, $owner, $bundled, $new, [array_keys($slots)[0]], $view['confirmation']['token']);
$ref = m3Draft($db)['body']['design']['artwork']['logoLight'];
mcheck($ref['kind'] === 'https' && $ref['sha256'] === hash('sha256', mpng(9, 8)) && str_starts_with($ref['url'], "$host/uploads/m3/"), 'the logo slot holds an address and a digest the design contract accepts');
mediaReplaceUndo($db, $owner, $r['id']);
mcheck(m3Draft($db)['body']['design']['artwork']['logoLight']['kind'] === 'bundled', 'and goes back to the bundled one');
if (function_exists('imagecreatetruecolor')) {
    ob_start();
    imagepng(imagecreatetruecolor(2300, 1800));
    $wide = $send('wide.png', (string) ob_get_clean(), 60000)['asset'];
    mrefuse(static fn () => mediaReplacePreview($db, $owner, $bundled, $wide, [array_keys($slots)[0]]), 'حدها 2 ميجابايت');
}

$place = array_filter(mediaEditable($db), static fn (array $p): bool => $p['kind'] === 'audio');
mcheck(count($place) === 1, 'the episode’s recording');
mrefuse(static fn () => mediaReplacePreview($db, $owner, mediaAssetId('library', $rec), $new, array_keys($place)), 'نوع الملف');
mrefuse(static fn () => mediaReplacePreview($db, $owner, $old, $new, [$fifth, 'library|not/there']), 'أماكن الاستخدام تغيّرت');
$view = mediaReplacePreview($db, $owner, mediaAssetId('library', $rec), $lesson, array_keys($place));
$r = mediaReplaceApply($db, $owner, mediaAssetId('library', $rec), $lesson, array_keys($place), $view['confirmation']['token']);
$audio = $draft()['appearance']['sections'][0]['seasons'][0]['episodes'][0];
mcheck($audio['id'] === 'ep-1' && $audio['number'] === 1 && $audio['media']['audio']['sha256'] === $sha && is_file("$private/library-media/" . $audio['media']['audio']['file']) && is_file("$private/library-media/$rec"), 'the episode keeps its number and id; the old recording stays');
mediaReplaceUndo($db, $owner, $r['id']);

// ---- Quarantine.
$unused = mediaAssetId('site', 'uploads/unused.png');
$view = mediaHoldPreview($db, $owner, [$unused, $old, $lesson]);
mcheck(array_keys($view['ok']) === [$unused, $lesson] && str_contains(implode($view['blocked'][$old]['reasons']), 'مستخدم في'), 'only what nothing uses: ' . json_encode(array_map(static fn (array $c): array => $c['reasons'], $view['blocked']), JSON_UNESCAPED_UNICODE));
mrefuse(static fn () => mediaHoldApply($db, $owner, $view['ids'], '', $view['confirmation']['token']), 'سبب');
mrefuse(static fn () => mediaHoldApply($db, $owner, [$unused, $old], 'x', $view['confirmation']['token']), 'مستخدم في');
$body = $draft();
$body['appearance']['sections'][0]['cover'] = "$host/uploads/unused.png";
$db->prepare('UPDATE library SET draft = ?')->execute([encode($body)]);
mrefuse(static fn () => mediaHoldApply($db, $owner, $view['ids'], 'x', $view['confirmation']['token']), 'مستخدم في');
unset($body['appearance']['sections'][0]['cover']);
$db->prepare('UPDATE library SET draft = ?')->execute([encode($body)]);
mcheck(is_file("$site/uploads/unused.png") && mediaHeld($db) === [] && glob("$private/media-quarantine/*") === [], 'a use that appeared stops it and nothing moved');
// A use that appears while the copy is being made: the file stays.
$view = mediaHoldPreview($db, $owner, [$unused]);
$body['appearance']['sections'][0]['cover'] = "$host/uploads/unused.png";
$db->exec("CREATE TEMP TRIGGER late AFTER UPDATE ON media_quarantine WHEN NEW.state = 'copied' BEGIN UPDATE library SET draft = " . $db->quote(encode($body)) . '; END');
mrefuse(static fn () => mediaHoldApply($db, $owner, $view['ids'], 'x', $view['confirmation']['token']), 'أثناء الحجز');
$db->exec('DROP TRIGGER late');
clearstatcache();
mcheck(is_file("$site/uploads/unused.png") && mediaHeld($db) === [], 'a use that appears while copying keeps the file in its place');
unset($body['appearance']['sections'][0]['cover']);
$db->prepare('UPDATE library SET draft = ?')->execute([encode($body)]);
$view = mediaHoldPreview($db, $owner, [$unused, $lesson]);
$held = mediaHoldApply($db, $owner, $view['ids'], 'صورة قديمة', $view['confirmation']['token']);
clearstatcache();
mcheck(!is_file("$site/uploads/unused.png") && !is_file("$private/media-files/$sha.mp3") && count(mediaHeld($db)) === 2, 'the files left their places');
$rows = mediaHeld($db);
foreach ($rows as $row) mcheck(hash_file('sha256', "$private/media-quarantine/" . $row['held']) === $row['sha256'] && $row['reason'] === 'صورة قديمة' && $row['actor'] === 'user:1', 'a proven copy, the reason and who');
mcheck(mediaList($db, ['tab' => 'quarantine'])['total'] === 2 && array_column(mediaList($db, ['tab' => 'missing'])['rows'], 'asset_key') === ['uploads/m3/else.png'], 'they are held, not missing: ' . json_encode([array_column(mediaList($db, ['tab' => 'quarantine'])['rows'], 'asset_key'), array_column(mediaList($db, ['tab' => 'missing'])['rows'], 'asset_key')]));
mscan($db);
mcheck(mediaList($db, ['tab' => 'quarantine'])['total'] === 2 && mediaList($db, ['tab' => 'missing'])['total'] === 1 && in_array('درس.mp3', array_column(mediaList($db, ['tab' => 'quarantine'])['rows'], 'title'), true), 'also after a scan, under their names');
$byStore = array_column($rows, 'id', 'store');
$back = mediaHoldRestore($db, $owner, (int) $byStore['files']);
mcheck($back['asset'] === $lesson && !$back['renamed'] && hash_file('sha256', "$private/media-files/$sha.mp3") === $sha && (int) $db->query("SELECT COUNT(*) FROM media_files WHERE sha256 = '$sha'")->fetchColumn() === 1, 'the upload is back with its record');
// Another file took the name meanwhile.
mput("$site/uploads/unused.png", mpng(77));
$back = mediaHoldRestore($db, $owner, (int) $byStore['site']);
mcheck($back['renamed'] && $back['location'] === 'site:uploads/unused-restored-' . $byStore['site'] . '.png', 'a taken name is not written over: ' . $back['location']);
mcheck(file_get_contents("$site/uploads/unused.png") === mpng(77) && file_get_contents("$site/" . substr($back['location'], 5)) === mpng(2), 'both files are whole');
mrefuse(static fn () => mediaHoldRestore($db, $owner, (int) $byStore['site']), 'من قبل');
$scan = mscan($db);
mcheck($scan['status'] === 'complete' && mediaList($db, ['tab' => 'quarantine'])['total'] === 0 && mediaList($db, ['tab' => 'missing'])['total'] === 1, 'the index agrees with the disk');
// A held copy that rotted is not brought back.
$view = mediaHoldPreview($db, $owner, [$lesson]);
[$row] = mediaHoldApply($db, $owner, $view['ids'], 'x', $view['confirmation']['token']);
$path = "$private/media-quarantine/" . mediaHeld($db)[0]['held'];
$bytes = file_get_contents($path);
file_put_contents($path, 'rot');
mrefuse(static fn () => mediaHoldRestore($db, $owner, $row), 'تالفة');
mcheck(!is_file("$private/media-files/$sha.mp3") && is_file($path), 'nothing was moved');
file_put_contents($path, $bytes);
mediaHoldRestore($db, $owner, $row);
// The original changes between the preview and the move.
mput("$site/uploads/late.png", mpng(50));
mscan($db);
$late = mediaAssetId('site', 'uploads/late.png');
$view = mediaHoldPreview($db, $owner, [$late]);
mput("$site/uploads/late.png", mpng(51));
mrefuse(static fn () => mediaHoldApply($db, $owner, [$late], 'x', $view['confirmation']['token']), 'تغيّر شيء');
mcheck(file_get_contents("$site/uploads/late.png") === mpng(51) && mediaHeld($db) === [], 'another picture is not held in its name');
// The quarantine cannot be written: everything stays.
$view = mediaHoldPreview($db, $owner, [$late]);
foreach (array_reverse(glob("$private/media-quarantine/*") ?: []) as $f) @rmdir($f);
rmdir("$private/media-quarantine");
file_put_contents("$private/media-quarantine", 'not a folder');
mrefuse(static fn () => mediaHoldApply($db, $owner, [$late], 'x', $view['confirmation']['token']));
unlink("$private/media-quarantine");
mcheck(is_file("$site/uploads/late.png") && mediaHeld($db) === [], 'a quarantine that cannot be written moves nothing');

// ---- Outside links: only a clear «not there» is broken.
$body = $draft();
foreach (['ok.jpg', 'gone.jpg', 'slow.jpg'] as $n => $name) $body['library']['articles'][] = ['id' => "a$n", 'title' => ['ar' => "مقال $n", 'en' => "A $n"], 'coverImage' => "https://pictures.example.org/$name"];
$db->prepare('UPDATE library SET draft = ?')->execute([encode($body)]);
mscan($db);
$r = mediaCheckLinks($db, $owner, 5.0, static fn (string $url): int => ['ok.jpg' => 200, 'gone.jpg' => 404, 'slow.jpg' => 0][basename($url)]);
$broken = mediaList($db, ['tab' => 'broken'])['rows'];
mcheck($r === ['checked' => 3, 'broken' => 1, 'left' => 0] && count($broken) === 1 && $broken[0]['shown'] === 'broken' && str_ends_with($broken[0]['asset_key'], 'gone.jpg'), 'one broken link');
mcheck(mediaCheckLinks($db, $owner, 5.0, static fn (string $url): int => throw new RuntimeException('asked twice'))['checked'] === 0, 'not asked again within the hour');
foreach (['http://pictures.example.org/a.jpg', 'https://127.0.0.1/a.jpg', 'https://10.0.0.5/a.jpg', 'https://169.254.169.254/a.jpg', 'https://user@example.org/a.jpg', 'https://127.0.0.1:8443/a.jpg'] as $url) mcheck(mediaProbe($url) === 0, 'never asked: ' . $url);

echo "media_workspace_test passed\n";
