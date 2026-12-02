<?php
declare(strict_types=1);

/*
 * A CONSISTENT backup of the admin SQLite database (library.sqlite3), made with SQLite's own snapshot (`VACUUM INTO`), never by copying the live
 * file: a plain file copy can catch a write half-way (or miss the -wal file) and produce a database that looks fine and is not. The snapshot is
 * taken in one read transaction, so it holds exactly the committed state at one instant, whatever else is writing.
 *
 * Usage:   php hosting/tools/library-backup.php <live.sqlite3> <backup.sqlite3>
 * It refuses to overwrite an existing backup, checks the copy with `PRAGMA integrity_check`, counts the rows of every table in the live database
 * (before and after) and in the copy, and exits 0 only when the copy is intact and its counts agree with a live database that did not change
 * during the backup. (The equivalent with the sqlite3 command-line tool is: sqlite3 library.sqlite3 ".backup 'library.backup.sqlite3'".)
 */

/**
 * @return array{ok: bool, integrity: string, tables: array<string, array{before: int, backup: int, after: int}>, concurrentWrites: bool, problems: list<string>}
 */
function libraryBackup(string $live, string $backup): array
{
    $problems = [];
    if (!is_file($live)) throw new InvalidArgumentException('The live database does not exist: ' . $live);
    if (file_exists($backup)) throw new InvalidArgumentException('Refusing to overwrite an existing backup: ' . $backup);
    if (realpath(dirname($backup)) === false || realpath($live) === realpath(dirname($backup)) . '/' . basename($backup)) throw new InvalidArgumentException('The backup must be a different file, in an existing folder.');
    $open = static function (string $path): PDO {
        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 30000');
        return $db;
    };
    $tables = static function (PDO $db): array {
        $counts = [];
        foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $name) {
            // Virtual-table shadow tables are counted like any other.
            $counts[(string) $name] = (int) $db->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', (string) $name) . '"')->fetchColumn();
        }
        return $counts;
    };
    $db = $open($live);
    $before = $tables($db);
    $db->exec('VACUUM INTO ' . $db->quote($backup));
    $after = $tables($db);
    unset($db);
    @chmod($backup, 0600);
    $copy = $open($backup);
    $integrity = (string) $copy->query('PRAGMA integrity_check')->fetchColumn();
    $inBackup = $tables($copy);
    unset($copy);
    $report = [];
    foreach (array_unique([...array_keys($before), ...array_keys($inBackup)]) as $name) {
        $report[$name] = ['before' => $before[$name] ?? -1, 'backup' => $inBackup[$name] ?? -1, 'after' => $after[$name] ?? -1];
    }
    $concurrent = $before !== $after;
    if ($integrity !== 'ok') $problems[] = 'integrity_check of the backup says: ' . $integrity;
    foreach ($report as $name => $c) {
        if (!$concurrent && ($c['backup'] !== $c['before'])) $problems[] = 'table ' . $name . ': live has ' . $c['before'] . ' rows, the backup ' . $c['backup'];
        if ($c['backup'] === -1) $problems[] = 'table ' . $name . ' is missing from the backup';
    }
    return ['ok' => $problems === [], 'integrity' => $integrity, 'tables' => $report, 'concurrentWrites' => $concurrent, 'problems' => $problems];
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    if ($argc !== 3) {
        fwrite(STDERR, "Usage: php library-backup.php <live.sqlite3> <backup.sqlite3>\n");
        exit(2);
    }
    try {
        $result = libraryBackup($argv[1], $argv[2]);
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(2);
    }
    foreach ($result['tables'] as $name => $c) printf("%-40s live(before)=%d backup=%d live(after)=%d\n", $name, $c['before'], $c['backup'], $c['after']);
    echo 'integrity_check: ' . $result['integrity'] . "\n";
    if ($result['concurrentWrites']) echo "NOTE: the live database changed while the backup ran; counts cannot be compared exactly. Re-run in a quiet moment for a verified backup.\n";
    foreach ($result['problems'] as $problem) echo 'PROBLEM: ' . $problem . "\n";
    echo $result['ok'] ? "backup OK\n" : "backup NOT verified\n";
    exit($result['ok'] ? 0 : 1);
}
