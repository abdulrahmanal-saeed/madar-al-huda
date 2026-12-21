<?php
declare(strict_types=1);
/*
 * Import composed lesson folders into the lesson store of ONE database file.
 * Meant for a test or staging copy; it refuses a path that looks like the
 * live admin database unless --allow-live is given, and this phase never
 * gives it. Publishing is not possible from here.
 *
 *   php hosting/tools/lessons-import.php <database.sqlite> <reason> <lesson-folder>... [--dry-run]
 *
 * --dry-run checks every folder and saves nothing.
 */
require __DIR__ . '/../admin/catalog.php';
require __DIR__ . '/../admin/lessons-import.php';

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "Command line only.\n"); exit(2); }
$args = array_slice($argv, 1);
$dry = in_array('--dry-run', $args, true);
$allowLive = in_array('--allow-live', $args, true);
$args = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '--')));
if (count($args) < 3) {
    fwrite(STDERR, "Usage: php hosting/tools/lessons-import.php <database.sqlite> <reason> <lesson-folder>... [--dry-run]\n");
    exit(2);
}
[$file, $reason] = $args;
if (!$allowLive && preg_match('#(^|/)(data|private)/[^/]*\.(sqlite|db)$#', $file) === 1) {
    fwrite(STDERR, "Refusing a path that looks like the live database. Use a test copy.\n");
    exit(2);
}
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
if (!$dry && getenv('MADAR_M1') === '1') {
    require_once __DIR__ . '/../admin/m1.php';
    m1CliWriter($db, 'lessons.import');
    lessonMigrate($db);
    m1AttachAudit($db);
}
$failed = 0;
$report = [];
foreach (array_slice($args, 2) as $dir) {
    if ($dry) {
        $read = lessonReadFolder($dir);
        $problems = $read['problems'];
        if ($read['raw'] !== null && $problems === []) $problems = lessonNormalize($read['raw'])['problems'];
        $result = ['folder' => basename($dir), 'status' => $problems === [] ? 'ok' : 'refused', 'lessonId' => $read['raw']['lessonId'] ?? null,
            'digest' => $read['digest'], 'files' => $read['files'], 'problems' => $problems];
    } else {
        $result = ['folder' => basename($dir)] + lessonImportFolder($db, $dir, 'lessons-import-cli', $reason);
    }
    if ($result['status'] === 'refused') $failed++;
    $report[] = $result;
}
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit($failed === 0 ? 0 : 1);
