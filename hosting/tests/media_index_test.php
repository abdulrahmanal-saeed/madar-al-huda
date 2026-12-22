<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';

/*
 * M5-01 (REQ-053): one index over every media store. Shared files, old copies, an expired grant, a store that cannot be read and a scan
 * that stopped half-way; «missing» is not «not checked», and nothing is judged removable while the index has a hole.
 */
$site = "$mediaTmp/site";
$cover = mpng(1);
$lib = static fn (string $c, string $ext = 'mp3'): string => 'Library-' . str_repeat($c, 32) . ".$ext";
$coverUrl = 'https://' . MEDIA_SITE_HOST . '/journey-media/ramadan-v2/cover.png';
$designUrl = 'https://' . MEDIA_SITE_HOST . '/uploads/m3/home.png';
mput("$site/journey-media/ramadan-v2/cover.png", $cover);
mput("$site/uploads/m3/home.png", $cover);                  // the same picture, copied for the design contract
mput("$site/uploads/unused.png", mpng(2));
mput("$site/Prophet Stories/index.php", '<?php');
mput("$site/Prophet Stories/Madar-Idris-007.mp3", mmp3(7));
$private = "$mediaTmp/.madar-admin";
mput("$private/stories-archive/0123456789abcdef--Madar-Idris-008.mp3", mmp3(8));
$audio = mmp3(1);
mput("$private/library-media/" . $lib('a'), $audio);
mput("$private/library-media/" . $lib('b'), mmp3(2));       // only an older publication names it
mput("$private/library-media/" . $lib('c'), mmp3(3));       // nobody names it
mput("$private/library-media/" . $lib('f'), mmp3(4));

$episode = static fn (int $n, string $c, string $bytes): array => ['id' => "ep-$n", 'number' => $n, 'title' => ['ar' => "الحلقة $n", 'en' => "Episode $n"], 'media' => ['audio' => ['file' => 'Library-' . str_repeat($c, 32) . '.mp3', 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]]];
$season = static fn (int $n, array $episodes, array $more = []): array => $more + ['id' => "season-$n", 'title' => ['ar' => $n === 5 ? 'الدرس الخامس' : "الموسم $n", 'en' => "Season $n"], 'episodes' => $episodes];
$body = ['library' => ['articles' => [['id' => 'first', 'title' => ['ar' => 'مقال', 'en' => 'Article'], 'coverImage' => 'https://pictures.example.org/a/b.jpg?x=1']]],
    'appearance' => ['sections' => [
        ['id' => 'lessons', 'kind' => 'links', 'title' => ['ar' => 'دروس رمضانية', 'en' => 'Ramadan'], 'seasons' => [$season(5, [$episode(1, 'a', $audio)], ['cover' => $coverUrl])]],
        ['id' => 'seerah', 'kind' => 'links', 'contentType' => 'seerah', 'title' => ['ar' => 'السيرة', 'en' => 'Seerah'], 'seasons' => [$season(1, [$episode(2, 'f', mmp3(4)), $episode(3, 'd', 'gone')])]],
    ]]];
$db = mproject($body);
$old = $body;
$old['appearance']['sections'][0]['seasons'][0]['episodes'][] = $episode(9, 'b', mmp3(2));
$db->prepare('INSERT INTO publications(revision, body, published_at) VALUES(4, ?, 1)')->execute([encode($old)]);

// A journey whose card shows the cover, and the home design that shows the copy.
jrnMigrate($db);
$db->prepare('INSERT INTO journey_definition_revisions VALUES(?, 1, 0, ?, ?, ?, 1)')->execute(['ramadan-v2', json_encode(['title' => ['ar' => 'رحلة إلى رمضان']]), str_repeat('0', 64), 'test']);
$db->exec("INSERT INTO journey_definition_heads VALUES('ramadan-v2', 1, 1)");
$db->prepare('INSERT INTO journey_settings VALUES(?, ?, ?, 1)')->execute(['ramadan-v2', json_encode(['enabled' => true, 'homeVisible' => true, 'homePriority' => 1, 'offline' => true, 'cover' => '/journey-media/ramadan-v2/cover.png']), 'test']);
m3Tables($db);
$db->prepare('INSERT INTO m3_drafts VALUES(1, 1, ?, 1, ?)')->execute([json_encode(['design' => ['artwork' => ['logoLight' => ['kind' => 'bundled', 'asset' => 'assets/brand/logo-light.png']]], 'home' => ['banner' => ['kind' => 'https', 'url' => $designUrl, 'sha256' => hash('sha256', $cover)]]]), 'test']);

// Lessons: the chosen version, an older one kept beside it, the served copy, one still only in Drive, and a grant that ran out.
academyMigrate($db);
$media = "$private/academy-media";
$lesson = ['v1' => mmp3(11), 'v2' => mmp3(12)];
mput("$media/variants/V-1.mp3", $lesson['v1']);
mput("$media/variants/V-2.mp3", $lesson['v2']);
mput("$media/Academy-1.mp3", $lesson['v2']);
mput("$media/left-over.mp3", mmp3(13));
$variant = $db->prepare("INSERT INTO academy_media_variants(media_id, lesson_id, lang, type, variant, version, ext, original_name, path, sha256, bytes, status, is_active, created_at, updated_at) VALUES(?, 'FND-AQD-01', 'ar', 'audio', 'plain', ?, 'mp3', 'x', ?, ?, ?, ?, ?, 1, 1)");
$variant->execute(['FND-AQD-01.AR.audio.plain.v1', 1, 'variants/V-1.mp3', hash('sha256', $lesson['v1']), strlen($lesson['v1']), 'ready', 0]);
$variant->execute(['FND-AQD-01.AR.audio.plain.v2', 2, 'variants/V-2.mp3', hash('sha256', $lesson['v2']), strlen($lesson['v2']), 'ready', 1]);
$variant->execute(['FND-AQD-01.AR.audio.plain.v3', 3, '', '', 0, 'discovered', 0]);
$db->prepare("INSERT INTO academy_media VALUES('FND-AQD-01-AR.mp3', 'FND-AQD-01', 'ar', 'audio', 'Academy-1.mp3', ?, ?, 10, 'ready', 1)")->execute([hash('sha256', $lesson['v2']), strlen($lesson['v2'])]);
$db->exec("INSERT INTO academy_import_grants(id, label, folders, levels, kinds, allow_media, max_lessons, expires_at, created_by, created_at) VALUES('gr-1', 'old', '[]', '[]', '[]', 1, 5, 100, 'test', 1)");
$db->exec("INSERT INTO academy_items(kind, id, revision, status, published_revision, content_hash, updated_at, updated_by) VALUES('lesson', 'FND-AQD-01', 1, 'published', 1, '', 1, 'test')");
$db->prepare("INSERT INTO academy_revisions VALUES('lesson', 'FND-AQD-01', 1, ?, '', 'test', 1)")->execute([json_encode(['title' => ['ar' => 'معنى التوحيد']], JSON_UNESCAPED_UNICODE)]);
// A table this index was never told about still protects what it names.
$db->exec('CREATE TABLE future_feature(id INTEGER PRIMARY KEY, body TEXT)');

$asset = static fn (string $store, string $key): ?array => mediaAsset($db, mediaAssetId($store, $key));
$state = static fn (string $store, string $key): string => mediaStateOf($asset($store, $key)['versions'][0]);
$coverId = mediaAssetId('site', 'journey-media/ramadan-v2/cover.png');
$bytesBefore = static function () use ($mediaTmp): array {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mediaTmp, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile() && !str_contains($f->getPathname(), '.sqlite3')) $out[$f->getPathname()] = hash_file('sha256', $f->getPathname());
    ksort($out);
    return $out;
};
$before = $bytesBefore();

// Before any scan nothing may be judged.
mediaMigrate($db);
mcheck(mediaLatestScan($db) === null, 'there is no scan yet');

$scan = mscan($db);
mcheck($scan['status'] === 'complete', 'the scan completed: ' . json_encode($scan['steps'], JSON_UNESCAPED_UNICODE));
mediaVerify($db, 30);

// 1. One cover, three places by name, state and link.
$usage = array_values(array_filter(mediaUsage($db, $coverId), static fn (array $p): bool => $p['states'] !== ['retained']));
$labels = array_column($usage, null, 'label');
mcheck(count($usage) === 3, 'three places: ' . implode(' | ', array_keys($labels)));
mcheck(isset($labels['غلاف رحلة «رحلة إلى رمضان»']) && $labels['غلاف رحلة «رحلة إلى رمضان»']['states'] === ['published'] && str_contains($labels['غلاف رحلة «رحلة إلى رمضان»']['link'], 'journey=ramadan-v2'), 'the journey, live, with its link');
mcheck(isset($labels['غلاف سلسلة «دروس رمضانية» · الدرس الخامس']) && $labels['غلاف سلسلة «دروس رمضانية» · الدرس الخامس']['states'] === ['published', 'draft'], 'the fifth lesson, live and draft as one place');
mcheck(($labels['الصفحة الرئيسية']['copy'] ?? null) === mediaAssetId('site', 'uploads/m3/home.png') && $labels['الصفحة الرئيسية']['states'] === ['draft'], 'the home page, through its identical copy');
$verdict = mediaRemovalVerdict($db, $coverId);
mcheck(!$verdict['allowed'] && str_contains($verdict['reasons'][0], 'مستخدم في مكانين، ونسخة مطابقة منه في مكان واحد') && str_contains($verdict['reasons'][1], 'نسخة محفوظة للرجوع'), 'the cover may not be removed and the reason names the places: ' . implode(' ', $verdict['reasons']));
mcheck(!mediaRemovalVerdict($db, mediaAssetId('site', 'uploads/m3/home.png'))['allowed'], 'neither may its copy');

// 2. Old copies protect, unused files are the ones nobody names.
mcheck(mediaUsage($db, mediaAssetId('library', $lib('b')))[0]['states'] === ['retained'] && !mediaRemovalVerdict($db, mediaAssetId('library', $lib('b')))['allowed'], 'a file only an older publication names is still held');
$unused = array_column(mediaList($db, ['tab' => 'unused'])['rows'], 'asset_key');
sort($unused);
mcheck($unused === [$lib('c'), 'file:left-over.mp3', 'uploads/unused.png'], 'unused: ' . implode(', ', $unused));
mcheck(mediaRemovalVerdict($db, mediaAssetId('library', $lib('c')))['allowed'], 'an unused, checked file may leave');

// 3. Missing is a finding; not checked is not.
mcheck($state('library', $lib('d')) === 'missing' && array_column(mediaList($db, ['tab' => 'missing'])['rows'], 'asset_key') === [$lib('d')], 'the episode whose file is gone is missing');
mcheck(in_array('seerah', mediaFoldersOf($asset('library', $lib('d'))), true) && mediaFoldersOf($asset('library', $lib('f'))) === ['seerah', 'audio'], 'the Seerah recordings sit in their folder and with the audio');

// 4. The Academy: versions, the served copy, Drive without a grant.
$v2 = $asset('academy', 'variant:FND-AQD-01.AR.audio.plain.v2');
$v1 = mediaUsage($db, mediaAssetId('academy', 'variant:FND-AQD-01.AR.audio.plain.v1'));
mcheck(array_column($v2['versions'], 'role') === ['served', 'original'] || array_column($v2['versions'], 'role') === ['original', 'served'], 'the chosen version is one asset with its original and its served copy');
mcheck($v1[0]['states'] === ['retained'] && str_contains($v1[0]['label'], 'معنى التوحيد'), 'the older version of the lesson is kept and named');
$drive = $asset('academy', 'variant:FND-AQD-01.AR.audio.plain.v3');
mcheck($drive['versions'][0]['state'] === 'remote' && str_contains($drive['versions'][0]['detail'], 'لا توجد منحة'), 'a file still in Drive is neither missing nor here, and the expired grant is said');
mcheck($state('academy', 'variant:FND-AQD-01.AR.audio.plain.v1') === 'verified', 'what an expired grant already brought stays good');

// 5. Stories, outside links, pictures inside the app.
mcheck(mediaUsage($db, mediaAssetId('stories', 'Madar-Idris-007.mp3'))[0]['states'] === ['published'] && mediaUsage($db, mediaAssetId('stories', 'Madar-Idris-008.mp3'))[0]['states'] === ['retained'], 'a shown story and a hidden one');
mcheck($state('external', 'https://pictures.example.org/a/b.jpg') === 'external' && $state('bundled', 'assets/brand/logo-light.png') === 'bundled', 'other sites and the app\'s own pictures are told apart');

// 6. Space counts one file once.
$space = mediaSpace($db);
mcheck($space['logical'] > 0 && $space['roles']['served'] === strlen($lesson['v2']) && $space['quota'] === academyMediaQuota(), 'originals, served copies and the quota are separate');
mcheck(count(mediaList($db, ['tab' => 'duplicate'])['rows']) === 3, 'duplicates: the two covers and the lesson with two physical copies');

// 7. The scan is a reader.
mcheck($bytesBefore() === $before, 'no file changed, moved or appeared');

// 8. Identity outlives a move; changed bytes become a new version that nobody has proven yet.
$ids = array_column($db->query('SELECT id FROM media_assets ORDER BY id')->fetchAll(), 'id');
rename("$site/Prophet Stories/Madar-Idris-007.mp3", "$private/stories-archive/fedcba9876543210--Madar-Idris-007.mp3");
mput("$site/uploads/unused.png", mpng(3, 5));
mscan($db);
mcheck(array_column($db->query('SELECT id FROM media_assets ORDER BY id')->fetchAll(), 'id') === $ids, 'the same files keep the same ids');
$hidden = array_values(array_filter($asset('stories', 'Madar-Idris-007.mp3')['versions'], static fn (array $v): bool => $v['state'] === 'present'));
mcheck(count($hidden) === 1 && $hidden[0]['role'] === 'hidden' && mediaUsage($db, mediaAssetId('stories', 'Madar-Idris-007.mp3'))[0]['states'] === ['retained'], 'the hidden story is the same asset in another place');
$picture = $asset('site', 'uploads/unused.png')['versions'];
mcheck((int) $picture[0]['version'] === 2 && $picture[0]['checked_at'] === null && $picture[1]['state'] === 'missing', 'new bytes are a new, unproven version: ' . json_encode($picture));

// 9. A store that cannot be read: not checked, never missing, and no removal anywhere.
$readers = mediaStoreReaders();
$readers['library'] = static fn (PDO $db): array => throw new MediaStoreUnavailable('المجلد غير متاح.');
$partial = mscan($db, $readers);
mcheck($partial['status'] === 'partial', 'the scan says it is partial');
mcheck(mediaStateOf($asset('library', $lib('a'))['versions'][0], $partial, 'library') === 'unknown' && $asset('library', $lib('a'))['versions'][0]['state'] === 'present', 'its files are «not checked»');
$verdict = mediaRemovalVerdict($db, mediaAssetId('site', 'uploads/unused.png'));
mcheck(!$verdict['allowed'] && str_contains($verdict['reasons'][0], 'المكتبة'), 'an unused file of another store is held too, naming the hole');
mcheck(mediaList($db, ['tab' => 'unused'])['total'] === 0, 'nothing is called unused');
// The disk itself is away: the folder is not there although files were seen in it.
rename("$private/library-media", "$private/library-away");
$away = mscan($db);
mcheck($away['status'] === 'partial' && $away['steps']['store:library']['state'] === 'unavailable', 'a vanished folder is unavailable, not empty');
rename("$private/library-away", "$private/library-media");
rename("$site/uploads", "$site/uploads-away");
$away = mscan($db);
mcheck($away['steps']['store:site']['state'] === 'unavailable' && $asset('site', 'uploads/unused.png')['versions'][0]['state'] === 'present', 'an optional folder that held files and vanished is unavailable too');
rename("$site/uploads-away", "$site/uploads");
rename("$private/stories-archive", "$private/archive-away");
$away = mscan($db);
mcheck($away['steps']['store:stories']['state'] === 'unavailable', 'and so is a whole private folder');
rename("$private/archive-away", "$private/stories-archive");
$broken = mediaReferenceSources();
$broken['design'] = static fn (PDO $db): array => throw new RuntimeException('secret /private/path');
$partial = mscan($db, null, $broken);
mcheck($partial['status'] === 'partial' && !str_contains($partial['steps']['refs:design']['error'], 'secret'), 'a source of references that fails makes the scan partial without leaking its message');

// 10. A scan that stops is continued, and until it ends the last answer stands.
$first = mediaScanStart($db, 'test');
while (mediaScan($db, $first)['steps']['store:academy']['state'] === 'pending') mediaScanStep($db, $first);
mcheck(mediaScanStart($db, 'other window') === $first, 'the open scan is continued, not doubled');
mcheck((int) mediaLatestScan($db)['id'] < $first && mediaOpenScan($db)['id'] == $first, 'an unfinished scan answers nothing');
$dies = mediaStoreReaders();
$dies['library'] = static function (PDO $db): array { throw new Error('killed'); };
$step = mediaScanStep($db, $first, $dies);
mcheck($step['steps']['store:library']['state'] === 'unavailable', 'a step that dies is marked, not skipped');
do $step = mediaScanStep($db, $first); while ($step['status'] === 'running');
$again = mscan($db);
mcheck($again['status'] === 'complete' && (int) $db->query('SELECT COUNT(DISTINCT scan_id) FROM media_references')->fetchColumn() === 1, 'the next scan heals and only its references remain');

// 11. A mention in a table nobody described, and one that lost its age.
$db->prepare('INSERT INTO future_feature(body) VALUES(?)')->execute([json_encode(['icon' => 'https://' . MEDIA_SITE_HOST . '/uploads/unused.png'])]);
mcheck(mediaRemovalVerdict($db, mediaAssetId('site', 'uploads/unused.png'))['allowed'], 'before the next scan the index does not know');
mscan($db);
$verdict = mediaRemovalVerdict($db, mediaAssetId('site', 'uploads/unused.png'));
mcheck(!$verdict['allowed'] && $verdict['places'][0]['label'] === 'جدول future_feature', 'an unknown table protects the file it names');
mcheck(!mediaRemovalVerdict($db, mediaAssetId('library', $lib('c')), time() + 2 * MEDIA_SCAN_FRESH)['allowed'], 'an old scan decides nothing');

// 12. Damage: a wrong size at once, wrong bytes when they are proven, a picture that is not one.
$target = "$private/library-media/" . $lib('a');
$time = filemtime($target);
file_put_contents($target, substr($audio, 0, -1) . 'X');
touch($target, $time + 5);
file_put_contents("$private/library-media/" . $lib('c'), '');
mput("$site/uploads/fake.png", str_repeat('not a picture ', 20));
mput("$media/variants/V-1.mp3", $lesson['v1'] . 'more');
mscan($db);
mcheck($state('library', $lib('c')) === 'damaged' && $state('academy', 'variant:FND-AQD-01.AR.audio.plain.v1') === 'damaged', 'an empty file and a changed size are seen by the scan');
mcheck($state('library', $lib('a')) === 'unchecked', 'changed bytes of the same size lose their proof');
$checked = mediaVerify($db, 30);
mcheck($checked['left'] === 0 && $state('site', 'uploads/fake.png') === 'damaged', 'a file that is not the picture it says it is');

// 13. Folders are labels.
mediaSetFolder($db, $coverId, 'banners');
mcheck(array_column(mediaList($db, ['folder' => 'banners'])['rows'], 'id') === [$coverId] && is_file("$site/journey-media/ramadan-v2/cover.png"), 'the cover is filed under banners and stays at its address');
mscan($db);
mcheck($asset('site', 'journey-media/ramadan-v2/cover.png')['folder'] === 'banners', 'a scan keeps the owner\'s folder');
mrefuse(static fn () => mediaSetFolder($db, $coverId, 'quarantine'), 'القائمة');
mcheck(mediaList($db, ['q' => 'الدرس الخامس'])['total'] >= 1, 'a file is found by the place that uses it');

// 14. Places on disk cannot be escaped.
foreach (['library:../library.sqlite3', 'site:uploads/../admin/m1.php', 'site:/etc/passwd', 'external:https://a/b.png', "site:a\0b"] as $bad) mcheck(mediaPath($bad) === null, 'refused: ' . $bad);
if (@symlink("$site/uploads", "$site/journey-media/link")) {
    $linked = mscan($db);
    mcheck($linked['steps']['store:site']['state'] === 'unavailable', 'a link inside a store stops it');
}
echo "media_index_test passed\n";
