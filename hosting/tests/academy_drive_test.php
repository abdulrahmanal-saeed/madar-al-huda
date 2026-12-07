<?php
declare(strict_types=1);
if (!function_exists('storage')) { function storage(): string { return sys_get_temp_dir() . '/.madar-admin-test'; } } // stands in for the private folder
require_once __DIR__ . '/../admin/academy-drive.php';

/* Drive source: inventory, change detection, resume, retry, credentials. Fake Drive only; synthetic names. */
function acd(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
acd((int) $db->query('SELECT MAX(version) FROM academy_migrations')->fetchColumn() === ACADEMY_SCHEMA_VERSION && ACADEMY_SCHEMA_VERSION >= 4 && (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'academy_drive_files'")->fetchColumn() === 1, 'schema has the drive tables');

$root = 'ROOTFOLDER0001';
$sub = 'SUBFOLDER00001';
$doc = static fn(string $id, string $name, string $mod = '2026-12-03T00:00:00Z'): array =>
    ['id' => $id, 'name' => $name, 'mimeType' => ACADEMY_DRIVE_DOC_MIME, 'modifiedTime' => $mod, 'version' => '1'];
$tree = [
    $root => [
        ['id' => $sub, 'name' => 'INT-AQD-01', 'mimeType' => ACADEMY_DRIVE_FOLDER_MIME],
        $doc('REL0000000001', 'REL-ACADEMY-EVIDENCE-029 — Intermediate creed evidence INT-AQD-01–03 (JSON source)'),
        ['id' => 'BADID', 'name' => 'x', 'mimeType' => 'text/plain'], // invalid id: skipped, never trusted
    ],
    $sub => [
        $doc('DOC0000000001', 'INT-AQD-01 - 01 - Lesson AR'), $doc('DOC0000000002', 'INT-AQD-01 - 02 - Lesson EN'),
        $doc('DOC0000000003', 'INT-AQD-01 - 03 - Voiceover AR'), $doc('DOC0000000004', 'INT-AQD-01 - 04 - Voiceover EN'),
        $doc('DOC0000000005', 'INT-AQD-01 - 05 - Activity'), $doc('DOC0000000006', 'INT-AQD-01 - 06 - Quiz'),
        $doc('DOC0000000007', 'INT-AQD-01 - 07 - Flashcards'), $doc('DOC0000000008', 'INT-AQD-01 - 08 - Evidence & Sources'),
        $doc('DOC0000000010', 'INT-AQD-01 - 10 - Review'),
        ['id' => 'MEDIA00000001', 'name' => 'INT-AQD-01-AR.mp3', 'mimeType' => 'audio/mpeg', 'size' => '4096', 'md5Checksum' => 'abc'],
        $doc('FND0000000001', 'FND-AQD-04 — 05 - Activity — v1.0'),
        $doc('FND0000000002', 'FND-AQD-04 — الأدلة والمصادر والربط الداخلي — v1.0'),
    ],
];
$drive = new AcademyFakeDrive($tree, [], [], 4); // 4 per page forces pagination

// Classification of real-shaped names.
foreach ([
    ['INT-AQD-01 - 01 - Lesson AR', 'INT-AQD-01', 'article_ar'], ['INT-AQD-01 - 04 - Voiceover EN', 'INT-AQD-01', 'script_en'],
    ['ADV-AQD-01 - Voiceover-AR', 'ADV-AQD-01', 'script_ar'], ['ADV-AQD-01 - 08 - Evidence & Sources', 'ADV-AQD-01', 'evidence'],
    ['FND-AQD-04 — 05 - Activity — v1.0', 'FND-AQD-04', 'activity'], ['FND-AQD-04 — الأدلة والمصادر والربط الداخلي — v1.0', 'FND-AQD-04', 'evidence'],
    ['INT-AQD-01 - 10 - Review', 'INT-AQD-01', 'review'], ['FND-AQD-01-EN.mp4', 'FND-AQD-01', 'media'],
] as [$name, $lesson, $part]) {
    [$l, $p] = academyDriveClassify($name, ACADEMY_DRIVE_DOC_MIME);
    acd($l === $lesson && $p === $part, "classify {$name}: got " . json_encode([$l, $p]));
}
// Path-aware classification of the real FND layout (one folder per part, names without part words) and the flat
// INT/ADV layout; media with "_" after the id; subtitles; images. File names are never required to change.
foreach ([
    ['FND-AQD-01 — ما الإسلام؟ وما غاية وجود الإنسان؟ — v1.0', '01 - Lesson AR/FND-AQD-01 — ما الإسلام؟ وما غاية وجود الإنسان؟ — v1.0', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'article_ar'],
    ['FND-AQD-01 — What Is Islam and the Purpose of Life? — v1.0', '02 - Lesson EN/FND-AQD-01 — What Is Islam and the Purpose of Life? — v1.0', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'article_en'],
    ['FND-AQD-01 — نص التسجيل العربي — v1.0', '03 - Voiceover AR/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'script_ar'],
    ['FND-AQD-01 — English recording script — v1.0', '04 - Voiceover EN/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'script_en'],
    ['FND-AQD-01 — نشاط التصنيف | Classification — v1.0', '05 - Activity/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'activity'],
    ['FND-AQD-01 — الاختبار ومفتاح الإجابة | Quiz — v1.0', '06 - Quiz/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'quiz'],
    ['FND-AQD-01 — بطاقات المراجعة | Flashcards — v1.0', '07 - Flashcards/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'flashcards'],
    ['FND-AQD-01 — سجل الأدلة والمصادر والربط الداخلي — v1.0', '08 - Evidence & Sources/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'evidence'],
    ['FND-AQD-02 — الخريطة التعليمية والنص البديل — v1.0', '09 - Media Production/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-02', 'visual'],
    ['FND-AQD-01 — بطاقة الدرس وسجل المراجعة — v1.0', '10 - Review/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'review'],
    ['FND-AQD-01 — بطاقة الدرس وسجل المراجعة — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'review'],
    ['FND-AQD-01 — بطاقات المراجعة | Flashcards — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'flashcards'],
    ['FND-AQD-02 — المقال العربي — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-02', 'article_ar'],
    ['FND-AQD-02 — English article — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-02', 'article_en'],
    ['ADV-AQD-01 - Voiceover-EN', 'ADV-AQD-01/ADV-AQD-01 - Voiceover-EN', ACADEMY_DRIVE_DOC_MIME, 'ADV-AQD-01', 'script_en'],
    ['INT-AQD-01 - 02 - Lesson EN', 'INT-AQD-01/INT-AQD-01 - 02 - Lesson EN', ACADEMY_DRIVE_DOC_MIME, 'INT-AQD-01', 'article_en'],
    ['Lesson notes', 'INT-AQD-03/06 - Quiz/Lesson notes', ACADEMY_DRIVE_DOC_MIME, 'INT-AQD-03', 'quiz'],
    ['FND-AQD-01_AR.mp3', '03 - Voiceover AR/FND-AQD-01_AR.mp3', 'audio/mpeg', 'FND-AQD-01', 'media'],
    ['FND-AQD-01_EN_illustrated_v3.mp4', '04 - Voiceover EN/FND-AQD-01_EN_illustrated_v3.mp4', 'video/mp4', 'FND-AQD-01', 'media'],
    ['FND-AQD-01_AR.srt', '03 - Voiceover AR/FND-AQD-01_AR.srt', 'application/octet-stream', 'FND-AQD-01', 'subtitle'],
    ['INT-AQD-01_EN.vtt', '', 'text/vtt', 'INT-AQD-01', 'subtitle'],
    ['FND-AQD-02-map-EN.png', '09 - Media Production/FND-AQD-02-map-EN.png', 'image/png', 'FND-AQD-02', 'image'],
    ['FND-AQD-01 notes.docx', '', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'FND-AQD-01', 'other'],
] as [$name, $path, $mime, $lesson, $part]) {
    [$l, $p, $why] = academyDriveClassify($name, $mime, $path);
    acd($l === $lesson && $p === $part && $why !== '', "path classify {$path}|{$name}: got " . json_encode([$l, $p, $why], JSON_UNESCAPED_UNICODE));
}
foreach (['FND-AQD-01_AR.mp3' => 'FND-AQD-01', 'fnd-aqd-01-en.mp4' => 'FND-AQD-01', 'x_INT-HAD-12_EN' => 'INT-HAD-12', 'FND-AQD-012' => null, 'FND-XYZ-01' => null] as $text => $want) {
    acd(academyDriveLessonId($text) === $want, "lesson id from {$text}");
}
$names = ['FND-AQD-01_AR.mp3' => ['AR', 'audio', 'plain', 1], 'FND-AQD-01_EN.mp4' => ['EN', 'video', 'plain', 1],
    'FND-AQD-01_AR_illustrated.mp4' => ['AR', 'video', 'illustrated', 1], 'FND-AQD-01_EN_illustrated_v2.mp4' => ['EN', 'video', 'illustrated', 2],
    'FND-AQD-01_AR_illustrated_v3.mp4' => ['AR', 'video', 'illustrated', 3], 'FND-AQD-01-AR.mp3' => ['AR', 'audio', 'plain', 1],
    'FND-AQD-01_EN.srt' => ['EN', 'subtitle', 'plain', 1], 'FND-AQD-02-map-AR.png' => ['AR', 'image', 'map', 1]];
foreach ($names as $name => [$lang, $type, $variant, $version]) {
    $m = academyMediaParseName($name);
    acd($m !== null && [$m['lang'], $m['type'], $m['variant'], $m['version']] === [$lang, $type, $variant, $version], "media name {$name}: " . json_encode($m));
}
acd(academyMediaParseName('FND-AQD-01.mp3', 'FND-AQD-01/04 - Voiceover EN')['lang'] === 'EN', 'language from the voiceover folder');
[, $p, $why] = academyDriveClassify('random.docx', 'application/msword', 'a/random.docx');
acd($p === 'other' && str_contains($why, 'Google Doc') && str_contains($why, 'no lesson id'), 'other explains itself: ' . $why);

[$l, $p] = academyDriveClassify('REL-ACADEMY-EVIDENCE-029 — Intermediate creed evidence INT-AQD-01–03 (JSON source)', ACADEMY_DRIVE_DOC_MIME);
acd($p === 'group_source', 'group evidence source is not attached to one lesson');

// Scan with a tiny call budget: it must resume across calls and finish.
$job = academyDriveScanStart($db, $root, 'user:1');
$steps = 0;
do {
    $j = academyDriveScanStep($db, $drive, $job, 1);
    $steps++;
} while ($j['status'] === 'running' && $steps < 20);
acd($j['status'] === 'done' && $steps > 2, "scan resumed over {$steps} calls");
acd($j['counts']['files'] === 13 && $j['counts']['new'] === 13 && $j['counts']['folders'] === 1, 'counts ' . json_encode($j['counts']));
$inv = academyDriveInventory($db, ['lesson' => 'INT-AQD-01', 'part' => 'quiz']);
acd($inv['total'] === 1 && $inv['items'][0]['file_id'] === 'DOC0000000006' && $inv['items'][0]['path'] === 'INT-AQD-01/INT-AQD-01 - 06 - Quiz', 'inventory path');
acd(academyDriveInventory($db, ['prefix' => 'FND'], 1)['total'] === 2, 'prefix filter and pagination total');
acd(academyDriveInventory($db, [], 3, 3)['items'] !== [] && count(academyDriveInventory($db, [], 3, 3)['items']) === 3, 'paging');
acd(academyDriveSummary($db)['quiz']['new'] === 1, 'summary');

// Re-scan with nothing changed: still "new" until imported; mark one as imported and one changed.
$db->prepare("UPDATE academy_drive_files SET imported_modified = modified_time, state = 'unchanged' WHERE file_id IN ('DOC0000000005','DOC0000000006')")->execute();
$drive->tree[$sub][5] = $doc('DOC0000000006', 'INT-AQD-01 - 06 - Quiz', '2026-12-09T00:00:00Z'); // edited upstream
unset($drive->tree[$sub][4]);                                                                      // quiz sibling deleted upstream
$drive->tree[$sub] = array_values($drive->tree[$sub]);
$job2 = academyDriveScanStart($db, $root, 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job2, 50); } while ($j['status'] === 'running');
$state = static fn(string $id): array => $db->query("SELECT state, removed FROM academy_drive_files WHERE file_id = '{$id}'")->fetch();
acd($state('DOC0000000006')['state'] === 'changed', 'edited upstream is detected as changed');
acd($state('DOC0000000005')['removed'] === 1, 'deleted upstream is marked removed');
acd($j['counts']['removed'] === 1 && $j['counts']['changed'] === 1, 'second scan counts ' . json_encode($j['counts']));

// Transient errors retry with backoff; a hard failure fails the job and is logged.
$flaky = new AcademyFakeDrive($tree);
$flaky->fail["list:{$root}"] = 2;
$sleeps = [];
$tries = 0;
$out = academyDriveRetry(function () use ($flaky, $root, &$tries) { $tries++; return $flaky->listFolder($root, null); }, function (float $s) use (&$sleeps): void { $sleeps[] = $s; });
acd($tries === 3 && count($sleeps) === 2 && $sleeps[1] > $sleeps[0], 'exponential backoff: ' . json_encode($sleeps));
$never = new AcademyFakeDrive($tree);
$never->fail["list:{$root}"] = 99;
try { academyDriveRetry(fn() => $never->listFolder($root, null), fn(float $s) => null); acd(false, 'must give up'); } catch (RuntimeException $e) { acd(str_contains($e->getMessage(), '5 attempts'), 'gives up after 5'); }
$broken = new AcademyFakeDrive([]);
$brokenDrive = new class($broken) implements AcademyDriveClient {
    public function __construct(private AcademyFakeDrive $inner) {}
    public function listFolder(string $folderId, ?string $pageToken): array { throw new RuntimeException('Drive refused the request (HTTP 403)'); }
    public function exportDocument(string $fileId): array { return []; }
    public function downloadTo(string $fileId, string $path, int $maxBytes): int { return 0; }
    public function downloadRange(string $fileId, string $path, int $offset, int $length): int { return 0; }
};
$job3 = academyDriveScanStart($db, $root, 'user:1');
$j = academyDriveScanStep($db, $brokenDrive, $job3);
acd($j['status'] === 'failed' && str_contains($j['error'], '403'), 'hard failure recorded');
acd(count(array_filter(academyJobLogLines($db, $job3), fn($l) => $l['level'] === 'error')) === 1, 'failure logged per job');

// Jobs are listed, pageable and independent logs.
acd(count(academyJobList($db, 2)) === 2 && count(academyJobList($db, 10, 0, 'scan')) === 3, 'job list');
acd(academyJobLogLines($db, $job)[0]['message'] === 'created scan job', 'per-job log');

// Invalid ids never reach a URL.
try { academyDriveScanStart($db, "x'; drop", 'u'); acd(false, 'bad id'); } catch (InvalidArgumentException $e) { acd(true, 'ok'); }
$g = new AcademyGoogleDrive(['type' => 'service_account', 'client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => 'k'], fn() => [200, '{}']);
try { $g->listFolder("a' or '1'='1", null); acd(false, 'bad folder id'); } catch (InvalidArgumentException $e) { acd(true, 'ok'); }

// Google client: signs a real RS256 assertion with the least-privilege scope, calls only Google hosts, caches the token.
$res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($res, $pem);
$public = openssl_pkey_get_details($res)['key'];
$requests = [];
$http = function (string $method, string $url, array $headers, ?string $body, ?string $sink) use (&$requests, $root): array {
    $requests[] = [$method, $url, $headers, $body];
    if (str_contains($url, 'oauth2.googleapis.com')) return [200, json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
    return [200, json_encode(['files' => [['id' => 'DOC0000000001', 'name' => 'n', 'mimeType' => 'text/plain']], 'nextPageToken' => null])];
};
$real = new AcademyGoogleDrive(['type' => 'service_account', 'client_email' => 'svc@x.iam.gserviceaccount.com', 'private_key' => $pem], $http);
$assertion = $real->assertion(1_800_000_000);
[$h, $c, $sig] = explode('.', $assertion);
$claims = json_decode(base64_decode(strtr($c, '-_', '+/')), true);
acd($claims['scope'] === ACADEMY_DRIVE_SCOPE && $claims['aud'] === 'https://oauth2.googleapis.com/token' && $claims['exp'] - $claims['iat'] === 3600, 'claims');
acd(openssl_verify("{$h}.{$c}", base64_decode(strtr($sig, '-_', '+/')), $public, OPENSSL_ALGO_SHA256) === 1, 'signature verifies');
$real->listFolder($root, null);
$real->listFolder($root, null);
$tokenCalls = count(array_filter($requests, fn($r) => str_contains($r[1], 'oauth2')));
acd($tokenCalls === 1, 'token cached');
acd(str_contains($requests[1][1], 'supportsAllDrives=true') && in_array('Authorization: Bearer tok', $requests[1][2], true), 'bearer on list');
acd(strpos(json_encode($requests), 'BEGIN PRIVATE KEY') === false, 'key never sent anywhere');

// Setup status says what is missing without revealing secrets.
// The default key place is the private folder next to library.sqlite3, never the web root.
if (function_exists('storage') && getenv('MADAR_DRIVE_CREDENTIALS') === false && !defined('ACADEMY_DRIVE_CREDENTIALS')) {
    acd(academyDriveCredentialsPath() === rtrim(storage(), '/') . '/drive-service-account.json', 'default key path is the private storage folder');
}
$none = academyDriveSetupStatus('/nonexistent/key.json');
acd($none['configured'] === false, 'not configured');
$keyFile = tempnam(sys_get_temp_dir(), 'dk');
file_put_contents($keyFile, json_encode(['type' => 'service_account', 'client_email' => 'svc@x.iam.gserviceaccount.com', 'private_key' => $pem]));
chmod($keyFile, 0644);
$ok = academyDriveSetupStatus($keyFile);
acd($ok['configured'] === true && $ok['shareWith'] === 'svc@x.iam.gserviceaccount.com' && $ok['warning'] !== '' && !str_contains(json_encode($ok), 'PRIVATE'), 'setup status, no secrets, warns on perms');
chmod($keyFile, 0600);
acd(academyDriveSetupStatus($keyFile)['warning'] === '', 'no warning at 0600');
unlink($keyFile);
echo "Academy drive tests passed\n";
