<?php
declare(strict_types=1);

/*
 * Academy media storage collector, command line.
 *
 *   php hosting/tools/academy-media-gc.php --mode=scan                     (default: read-only)
 *   php hosting/tools/academy-media-gc.php --mode=preview
 *   php hosting/tools/academy-media-gc.php --mode=apply --confirm=yes
 *   php hosting/tools/academy-media-gc.php --mode=verify
 *   php hosting/tools/academy-media-gc.php --mode=restore --run=12 --confirm=yes
 *
 * Options: --db=/path/library.sqlite3  --media=/path/academy-media  --storage=/path/.madar-admin
 *          --actions=temp,repoint_slot  --include-superseded  --actor=cli  --json
 *
 * Nothing is deleted unless --mode=apply --confirm=yes is given. The owner's dashboard button does the same work.
 */

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/\A--([a-z-]+)(?:=(.*))?\z/', $argument, $match) !== 1) {
        fwrite(STDERR, "unexpected argument: {$argument}\n");
        exit(2);
    }
    $options[$match[1]] = $match[2] ?? 'yes';
}

$mode = $options['mode'] ?? 'scan';
if (!in_array($mode, ['scan', 'preview', 'apply', 'verify', 'restore'], true)) {
    fwrite(STDERR, "unknown mode: {$mode}\n");
    exit(2);
}

$dbPath = $options['db'] ?? (getenv('ACADEMY_DB') ?: '');
$mediaDir = $options['media'] ?? (getenv('ACADEMY_MEDIA') ?: '');
$storageDir = $options['storage'] ?? (getenv('ACADEMY_STORAGE') ?: '');
if ($mediaDir === '') {
    fwrite(STDERR, "--media is required (the academy-media folder)\n");
    exit(2);
}
$mediaDir = rtrim($mediaDir, '/');
if ($storageDir === '') $storageDir = dirname($mediaDir);
if ($dbPath === '') $dbPath = $storageDir . '/library.sqlite3';
if (!is_dir($mediaDir)) { fwrite(STDERR, "media folder not found: {$mediaDir}\n"); exit(2); }
if (!is_file($dbPath)) { fwrite(STDERR, "database not found: {$dbPath}\n"); exit(2); }

define('ACADEMY_MEDIA_DIR', $mediaDir);
define('ACADEMY_GC_STORAGE', $storageDir);

$adminDir = rtrim((string) ($options['admin-dir'] ?? ''), '/');
if ($adminDir === '') $adminDir = dirname(__DIR__) . '/admin';
if (!is_file($adminDir . '/academy-media-gc.php')) {
    fwrite(STDERR, "academy-media-gc.php not found under {$adminDir} (pass --admin-dir)\n");
    exit(2);
}
require_once $adminDir . '/academy-media-gc.php';

$db = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout = 10000');
$auditWrites = getenv('MADAR_M1') === '1' && in_array($mode, ['apply', 'restore'], true);
if ($auditWrites) {
    require_once $adminDir . '/m1.php';
    m1CliWriter($db, 'academy.gc.' . $mode);
}
academyMigrate($db);
if ($auditWrites) m1AttachAudit($db);
$actor = (string) ($options['actor'] ?? 'cli');

$json = isset($options['json']);
$say = static function (string $line) use ($json): void { if (!$json) echo $line, "\n"; };

if ($mode === 'scan') {
    $scan = academyGcScan($db);
    $result = $scan;
    $say('files: ' . $scan['totals']['files']);
    $say('logical MB: ' . number_format($scan['totals']['logicalBytes'] / 1048576, 1));
    $say('physical MB: ' . number_format($scan['totals']['physicalBytes'] / 1048576, 1));
    $say('active MB: ' . number_format($scan['totals']['activeBytes'] / 1048576, 1));
    $say('superseded MB: ' . number_format($scan['totals']['supersededBytes'] / 1048576, 1));
    $say('duplicate MB: ' . number_format($scan['totals']['duplicateBytes'] / 1048576, 1));
    $say('temporary MB: ' . number_format($scan['totals']['temporaryBytes'] / 1048576, 1));
    $say('reclaimable MB: ' . number_format($scan['totals']['reclaimableBytes'] / 1048576, 1));
} elseif ($mode === 'preview') {
    $result = academyGcRun($db, ['apply' => false, 'actor' => $actor,
        'actions' => array_values(array_filter(explode(',', (string) ($options['actions'] ?? 'temp,repoint_slot')))),
        'includeSuperseded' => isset($options['include-superseded'])]);
    $say('planned: ' . $result['planned']);
} elseif ($mode === 'apply') {
    if (($options['confirm'] ?? '') !== 'yes') {
        fwrite(STDERR, "apply needs --confirm=yes (run --mode=preview first)\n");
        exit(3);
    }
    $result = academyGcRun($db, ['apply' => true, 'actor' => $actor,
        'actions' => array_values(array_filter(explode(',', (string) ($options['actions'] ?? 'temp,repoint_slot')))),
        'includeSuperseded' => isset($options['include-superseded'])]);
    $say('done: ' . $result['done'] . ', skipped: ' . $result['skipped'] . ', failed: ' . $result['failed']);
    $say('saved MB: ' . number_format($result['bytesSaved'] / 1048576, 1));
} elseif ($mode === 'restore') {
    if (($options['confirm'] ?? '') !== 'yes' || !isset($options['run'])) {
        fwrite(STDERR, "restore needs --run=<id> --confirm=yes\n");
        exit(3);
    }
    $result = academyGcRestore($db, $actor, (int) $options['run']);
    $say('restored: ' . $result['restored'] . ', failed: ' . $result['failed']);
} else {
    // verify: every served slot and selected variant exists, has the recorded size, and matches its checksum.
    $problems = [];
    $checked = 0;
    foreach ($db->query("SELECT id, file, sha256, bytes, lesson_id, language, type FROM academy_media WHERE status = 'ready'")->fetchAll(PDO::FETCH_ASSOC) as $slot) {
        $path = academyMediaStoredPath((string) $slot['file']);
        $checked++;
        if ($path === null || !is_file($path)) { $problems[] = $slot['id'] . ': file missing'; continue; }
        clearstatcache(true, $path);
        if ((int) filesize($path) !== (int) $slot['bytes']) { $problems[] = $slot['id'] . ': size differs'; continue; }
        if ($slot['sha256'] !== '' && hash_file('sha256', $path) !== $slot['sha256']) $problems[] = $slot['id'] . ': checksum differs';
    }
    foreach ($db->query("SELECT media_id, path, sha256, bytes FROM academy_media_variants WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $variant) {
        $path = $mediaDir . '/' . $variant['path'];
        $checked++;
        if (!is_file($path)) { $problems[] = $variant['media_id'] . ': file missing'; continue; }
        clearstatcache(true, $path);
        if ((int) filesize($path) !== (int) $variant['bytes']) { $problems[] = $variant['media_id'] . ': size differs'; continue; }
        if ($variant['sha256'] !== '' && hash_file('sha256', $path) !== $variant['sha256']) $problems[] = $variant['media_id'] . ': checksum differs';
    }
    $result = ['checked' => $checked, 'problems' => $problems, 'ok' => $problems === []];
    $say('checked: ' . $checked . ', problems: ' . count($problems));
    foreach (array_slice($problems, 0, 20) as $problem) $say('  - ' . $problem);
}

if ($json) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
}
exit(($result['problems'] ?? []) === [] ? 0 : 1);
