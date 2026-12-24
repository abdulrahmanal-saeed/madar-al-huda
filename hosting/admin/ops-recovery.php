<?php
declare(strict_types=1);

require_once __DIR__ . '/ops.php';

/*
 * M7-02 (REQ-069, GATE-M7): what is copied, where to, and what really comes back. Three different things are kept apart: an attempt, a copy that was
 * verified, and a copy that was restored. A folder copied once is not a folder that is backed up.
 *
 * Restoring happens only inside the laboratory folder of this server, from files made up on the spot with a key made up on the spot. Nothing here
 * can write over the live database or a live folder, reads a recovery key, or speaks to Drive.
 */

/** Every kind of data the project holds: where it lives, where copies go, and how often. 'places' are the media index's names for its folders. */
const OPS_DATA = [
    'database' => ['copies' => 'drive', 'rhythm' => 'periodic', 'kind' => 'backup_db', 'places' => []],
    'snapshots' => ['copies' => 'server', 'rhythm' => 'before_import', 'kind' => 'backup_academy', 'places' => []],
    'stories_archive' => ['copies' => 'drive', 'rhythm' => 'once', 'kind' => 'archive_story', 'places' => ['stories-archive']],
    'academy' => ['copies' => 'none', 'rhythm' => 'never', 'kind' => '', 'places' => ['academy', 'catalog']],
    'library' => ['copies' => 'none', 'rhythm' => 'never', 'kind' => '', 'places' => ['library']],
    'stories' => ['copies' => 'none', 'rhythm' => 'never', 'kind' => '', 'places' => ['stories']],
    'files' => ['copies' => 'none', 'rhythm' => 'never', 'kind' => '', 'places' => ['files', 'site']],
    'quran' => ['copies' => 'none', 'rhythm' => 'never', 'kind' => '', 'places' => ['quran']],
];

function opsRecoveryTables(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS ops_drills(id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, ok INTEGER NOT NULL, ms INTEGER, facts TEXT NOT NULL, cases TEXT NOT NULL)");
}

/** The files of a kind as the last media scan saw them, and how many of them have a verified copy (same content, or the same name and size). */
function opsCovered(PDO $db, array $places): array
{
    $out = ['files' => 0, 'bytes' => 0, 'covered' => 0, 'coveredBytes' => 0, 'lost' => 0];
    if ($places === []) return $out;
    mediaMigrate($db);
    $in = implode(',', array_fill(0, count($places), '?'));
    $q = $db->prepare("SELECT v.location, v.bytes, v.state, EXISTS(SELECT 1 FROM cloud_manifests m WHERE m.status = 'verified' AND ((v.sha256 <> '' AND m.sha256_plain = v.sha256)
            OR (m.source_path = replace(v.location, ':', '/') AND m.size_plain = v.bytes))) AS copied
        FROM media_versions v WHERE substr(v.location, 1, instr(v.location, ':') - 1) IN ($in) AND v.state IN ('present', 'damaged', 'missing')");
    $q->execute($places);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['state'] === 'missing') { $out['lost']++; continue; }
        $out['files']++; $out['bytes'] += (int) $row['bytes'];
        if ((int) $row['copied'] === 1) { $out['covered']++; $out['coveredBytes'] += (int) $row['bytes']; }
    }
    return $out;
}

/** The longest time without a verified copy of the database, in the last 30 days and until now. */
function opsLongestGap(PDO $db, int $now): ?int
{
    $from = $now - 30 * 86400;
    $times = array_map('intval', $db->query("SELECT verified_at FROM cloud_manifests WHERE kind = 'backup_db' AND status = 'verified' AND verified_at > 0 ORDER BY verified_at")->fetchAll(PDO::FETCH_COLUMN));
    if ($times === []) return null;
    $before = array_filter($times, static fn (int $t): bool => $t < $from);
    $times = [...($before === [] ? [] : [$from]), ...array_filter($times, static fn (int $t): bool => $t >= $from && $t <= $now), $now];
    $gap = 0;
    for ($i = 1; $i < count($times); $i++) $gap = max($gap, $times[$i] - $times[$i - 1]);
    return $gap;
}

/** @return array<string, array> for each kind: what there is, what is copied, the last attempt, the last verified copy, the last restore */
function opsRecoveryState(PDO $db, int $now): array
{
    cloudEnsureTables($db);
    opsRecoveryTables($db);
    $out = [];
    foreach (OPS_DATA as $id => $d) {
        $r = ['id' => $id, 'copies' => $d['copies'], 'rhythm' => $d['rhythm'], 'attemptAt' => null, 'attemptOk' => null, 'why' => '', 'okAt' => null, 'n' => 0, 'waiting' => 0, 'twins' => 0, 'gap' => null, 'restoredAt' => null] + opsCovered($db, $d['places']);
        if ($d['kind'] !== '') {
            $q = $db->prepare("SELECT SUM(status = 'verified') AS n, SUM(status <> 'verified') AS waiting, MAX(CASE WHEN status = 'verified' THEN verified_at END) AS ok, MAX(created_at) AS tried,
                SUM(status = 'verified') - COUNT(DISTINCT CASE WHEN status = 'verified' THEN CASE sha256_plain WHEN '' THEN id ELSE sha256_plain END END) AS twins FROM cloud_manifests WHERE kind = ?");
            $q->execute([$d['kind']]);
            $m = $q->fetch(PDO::FETCH_ASSOC);
            $r = ['n' => (int) $m['n'], 'waiting' => (int) $m['waiting'], 'okAt' => (int) $m['ok'] ?: null, 'attemptAt' => (int) $m['tried'] ?: null, 'attemptOk' => (int) $m['ok'] > 0 && (int) $m['waiting'] === 0, 'twins' => max(0, (int) $m['twins'])] + $r;
        }
        if ($id === 'database') {
            $r['files'] = 1;
            $r['bytes'] = (int) @filesize(storage() . '/library.sqlite3');
            // The attempt is the job, whether or not it got as far as making a copy.
            $job = $db->query("SELECT status, updated_at, last_error FROM cloud_jobs WHERE kind = 'backup_db' AND (attempts > 0 OR status IN ('running', 'done', 'failed')) ORDER BY updated_at DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($job !== false && (int) $job['updated_at'] >= (int) $r['attemptAt']) { $r['attemptAt'] = (int) $job['updated_at']; $r['attemptOk'] = $job['status'] === 'done' && $r['waiting'] === 0; $r['why'] = trim((string) $job['last_error']) === '' ? '' : cloudSafeErrorLabel((string) $job['last_error']); }
            $r['covered'] = $r['okAt'] === null ? 0 : 1;
            $r['coveredBytes'] = $r['okAt'] === null ? 0 : (int) $db->query("SELECT size_plain FROM cloud_manifests WHERE kind = 'backup_db' AND status = 'verified' ORDER BY verified_at DESC LIMIT 1")->fetchColumn();
            $r['gap'] = opsLongestGap($db, $now);
        }
        if ($id === 'snapshots') {
            $files = is_dir(storage() . '/academy-backups') ? academyBackupList() : [];
            $r['files'] = $r['covered'] = count($files);
            $r['bytes'] = $r['coveredBytes'] = array_sum(array_column($files, 'bytes'));
            $r['okAt'] = $r['attemptAt'] = $files[0]['at'] ?? null;
            $r['attemptOk'] = $files !== [] ? true : null;
        }
        $out[$id] = $r;
    }
    return $out;
}

/** How a kind stands: covered (all of it, lately) · old · once · partly · none · empty. */
function opsRecoveryVerdict(array $r, int $now): string
{
    if ($r['files'] === 0) return 'empty';
    if ($r['covered'] === 0) return 'none';
    if ($r['copies'] === 'server') return 'server_only';
    if ($r['covered'] < $r['files']) return 'partly';
    if ($r['rhythm'] === 'periodic') return $now - (int) $r['okAt'] > 86400 ? 'old' : 'covered';
    return 'once';
}

// ---- A restore, planned and then carried out in the laboratory --------------------------------------------------------------------------------------

function opsLab(): string
{
    $dir = storage() . '/ops-lab';
    if ((!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('The laboratory folder is unavailable');
    return $dir;
}

/** A path inside a package: plain names only, never upwards, never absolute. */
function opsPackagePath(string $path): string
{
    if ($path === '' || strlen($path) > 300 || preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)*\z#', $path) !== 1 || str_contains($path, '..')) throw new InvalidArgumentException('Unsafe path in the package');
    return $path;
}

/**
 * What a restore would meet, without touching anything. Each item is new · same · newer (what is there was changed after the copy) · differs.
 * @param array{made: int, items: list<array{path: string, bytes: int, sha256: string, part: string}>} $package
 */
function opsRestorePlan(array $package, string $from, string $to): array
{
    $plan = ['items' => [], 'missing' => [], 'new' => 0, 'same' => 0, 'newer' => 0, 'differs' => 0, 'extra' => 0, 'bytes' => 0, 'empty' => !is_dir($to) || count(scandir($to)) === 2];
    $known = [];
    foreach ($package['items'] as $item) {
        $path = opsPackagePath($item['path']);
        $there = "$to/$path";
        $known[$path] = true;
        $state = match (true) { !is_file($there) => 'new', (int) filesize($there) === $item['bytes'] && hash_equals($item['sha256'], (string) hash_file('sha256', $there)) => 'same', (int) filemtime($there) > $package['made'] => 'newer', default => 'differs' };
        $plan[$state]++;
        $plan['items'][] = ['path' => $path, 'state' => $state];
        $plan['bytes'] += $item['bytes'];
        if (!is_file($from . '/' . opsPackagePath($item['part']))) $plan['missing'][] = $path;
    }
    if (!$plan['empty']) foreach (opsLabFiles($to) as $path) if (!isset($known[$path])) $plan['extra']++;
    return $plan;
}

/** @return list<string> */
function opsLabFiles(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) return $out;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile()) $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
    sort($out);
    return $out;
}

/** Removes one folder below the laboratory, and nothing else. */
function opsLabClear(string $dir): void
{
    $lab = realpath(opsLab()); $real = realpath($dir);
    if ($real === false) return;
    if (!str_starts_with($real, $lab . DIRECTORY_SEPARATOR) || is_link($dir)) throw new RuntimeException('Not a laboratory folder');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($real);
}

/**
 * Restores a package into a folder of the laboratory that does not exist yet or is empty. Files are opened beside it («.partial»), each checked against its
 * fingerprint; the folder gets its name only when everything is right, so a half-restored folder never looks finished. A run that stopped goes on
 * from the files that were already right.
 * @return array{ok: bool, code: string, ms: int, files: int, bytes: int, tables: int, rows: int, resumed: int}
 */
function opsRestore(array $package, string $from, string $to, string $key, ?int $stopAfter = null): array
{
    $started = hrtime(true);
    $lab = str_replace('\\', '/', (string) realpath(opsLab()));
    $parent = str_replace('\\', '/', (string) realpath(dirname($to)));
    if ($parent === '' || !str_starts_with("$parent/", "$lab/") || preg_match('/^[a-z0-9-]{1,60}$/D', basename($to)) !== 1) throw new InvalidArgumentException(m2L('الاستعادة تتم داخل المعمل فقط.', 'A restore happens only inside the laboratory.'));
    $out = ['ok' => false, 'code' => '', 'ms' => 0, 'files' => 0, 'bytes' => 0, 'tables' => 0, 'rows' => 0, 'resumed' => 0];
    $end = static function (string $code) use (&$out, $started): array { $out['code'] = $code; $out['ok'] = $code === ''; $out['ms'] = max(1, (int) round((hrtime(true) - $started) / 1e6)); return $out; };
    $plan = opsRestorePlan($package, $from, $to);
    if (!$plan['empty']) return $end($plan['newer'] > 0 ? 'newer_there' : 'occupied');
    if ($plan['missing'] !== []) return $end('part_missing');
    if ((float) @disk_free_space($parent) < $plan['bytes'] * 1.2 + 16777216) return $end('no_room');
    $partial = "$to.partial";
    foreach ($package['items'] as $item) {
        if ($stopAfter !== null && $out['files'] >= $stopAfter) return $end('stopped');
        $target = $partial . '/' . opsPackagePath($item['path']);
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true) && !is_dir(dirname($target))) return $end('no_room');
        if (is_file($target) && (int) filesize($target) === $item['bytes'] && hash_equals($item['sha256'], (string) hash_file('sha256', $target))) $out['resumed']++;
        else {
            try { $got = cloudDecryptFile($from . '/' . $item['part'], $target, $key); } catch (RuntimeException) { @unlink($target); return $end('part_damaged'); }
            if ($got['size_plain'] !== $item['bytes'] || !hash_equals($item['sha256'], $got['sha256_plain'])) { @unlink($target); return $end('part_damaged'); }
        }
        $out['files']++; $out['bytes'] += $item['bytes'];
    }
    // The database opens, is sound, holds the rows it held, and every file it names came back with it.
    $check = opsRestoredDatabase("$partial/{$package['database']}", $package, $partial);
    $out['tables'] = $check['tables']; $out['rows'] = $check['rows'];
    if ($check['code'] !== '') return $end($check['code']);
    if (is_dir($to)) rmdir($to);
    if (!rename($partial, $to)) return $end('occupied');
    return $end('');
}

function opsRestoredDatabase(string $file, array $package, string $folder): array
{
    $seen = academyBackupVerify($file);
    $out = ['code' => '', 'tables' => $seen['tables'], 'rows' => array_sum($seen['rows'])];
    if (!$seen['ok']) return ['code' => 'database_damaged'] + $out;
    if ($seen['rows'] != $package['rows']) return ['code' => 'rows_differ'] + $out;
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    try {
        if ($db->query('PRAGMA foreign_key_check')->fetch() !== false) return ['code' => 'relations_broken'] + $out;
        foreach ($db->query('SELECT file, sha256 FROM media')->fetchAll(PDO::FETCH_NUM) as [$name, $sha]) {
            $path = "$folder/media/" . opsPackagePath((string) $name);
            if (!is_file($path) || !hash_equals((string) $sha, (string) hash_file('sha256', $path))) return ['code' => 'media_missing'] + $out;
        }
    } finally { $db = null; }
    return $out;
}

// ---- The drill ------------------------------------------------------------------------------------------------------------------------------------------

/** A made-up project: a database whose lessons name media files, packed and encrypted with a key that is thrown away. */
function opsDrillPackage(string $dir, string $key, bool $withMedia = true): array
{
    mkdir("$dir/live/media", 0700, true); mkdir("$dir/copy", 0700, true);
    $db = new PDO("sqlite:$dir/live/project.sqlite3", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE media(id INTEGER PRIMARY KEY, file TEXT NOT NULL, sha256 TEXT NOT NULL)');
    $db->exec('CREATE TABLE lessons(id INTEGER PRIMARY KEY, title TEXT NOT NULL, media_id INTEGER NOT NULL REFERENCES media(id))');
    $db->exec('CREATE TABLE progress(lesson_id INTEGER NOT NULL REFERENCES lessons(id), step INTEGER NOT NULL)');
    $names = [];
    for ($i = 1; $i <= 6; $i++) {
        $bytes = "MADAR-LAB-$i\n" . str_repeat(hash('sha256', "synthetic-$i", true), 1500 * $i);
        file_put_contents("$dir/live/media/lesson-$i.bin", $bytes);
        $db->prepare('INSERT INTO media VALUES(?,?,?)')->execute([$i, "lesson-$i.bin", hash('sha256', $bytes)]);
        $names[] = "media/lesson-$i.bin";
    }
    $db->beginTransaction();
    for ($i = 1; $i <= 240; $i++) { $db->prepare('INSERT INTO lessons VALUES(?,?,?)')->execute([$i, "درس تجريبي $i", 1 + $i % 6]); $db->prepare('INSERT INTO progress VALUES(?,?)')->execute([$i, $i % 4]); }
    $db->commit(); $db = null;
    $package = ['made' => time(), 'database' => 'project.sqlite3', 'rows' => ['lessons' => 240, 'media' => 6, 'progress' => 240], 'items' => []];
    foreach (['project.sqlite3', ...($withMedia ? $names : [])] as $n => $path) {
        $part = sprintf('part-%04d.madarbox', $n + 1);
        $meta = cloudEncryptFile("$dir/live/$path", "$dir/copy/$part", $key, 65536);
        $package['items'][] = ['path' => $path, 'bytes' => $meta['size_plain'], 'sha256' => $meta['sha256_plain'], 'part' => $part];
    }
    return $package;
}

/** What each case must end with. The drill passes only when the sound copy comes back and every bad one is refused for its own reason. */
const OPS_DRILL_CASES = ['sound' => '', 'resumed' => '', 'part_damaged' => 'part_damaged', 'part_missing' => 'part_missing', 'media_missing' => 'media_missing', 'newer_there' => 'newer_there', 'occupied' => 'occupied', 'wrong_key' => 'part_damaged'];

/** Runs every case in its own laboratory folder and removes it. @return array{ok: bool, ms: ?int, facts: array, cases: array<string, array{code: string, ok: bool}>} */
function opsDrill(PDO $db, ?int $now = null): array
{
    opsRecoveryTables($db);
    $lab = opsLab();
    $lock = fopen("$lab/drill.lock", 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) throw new InvalidArgumentException(m2L('تجربة استعادة تعمل الآن. انتظر انتهاءها.', 'A restore drill is running now. Wait for it to end.'));
    $dir = $lab . '/run-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);
    $cases = []; $facts = []; $ms = null;
    try {
        $key = random_bytes(32);
        mkdir("$dir/a", 0700); mkdir("$dir/b", 0700);
        $package = opsDrillPackage("$dir/a", $key);
        $from = "$dir/a/copy";
        $part = "$from/" . $package['items'][3]['part'];
        $was = (string) file_get_contents($part);
        foreach (OPS_DRILL_CASES as $case => $want) {
            $to = "$dir/" . str_replace('_', '-', $case);
            $r = match ($case) {
                'sound', 'part_damaged', 'part_missing' => (static function () use ($case, $package, $from, $to, $key, $part, $was): array {
                    if ($case === 'part_damaged') file_put_contents($part, substr_replace($was, chr(ord($was[200]) ^ 1), 200, 1));
                    if ($case === 'part_missing') unlink($part);
                    try { return opsRestore($package, $from, $to, $key); } finally { file_put_contents($part, $was); }
                })(),
                'resumed' => opsRestore($package, $from, $to, $key, 3)['code'] === 'stopped' ? opsRestore($package, $from, $to, $key) : ['ok' => false, 'code' => 'not_stopped'],
                'media_missing' => opsRestore(opsDrillPackage("$dir/b", $key, false), "$dir/b/copy", $to, $key),
                'newer_there', 'occupied' => (static function () use ($case, $package, $from, $to, $key): array {
                    mkdir($to, 0700); $mine = "$to/project.sqlite3";
                    file_put_contents($mine, 'work of today'); touch($mine, $package['made'] + ($case === 'newer_there' ? 600 : -600));
                    $r = opsRestore($package, $from, $to, $key);
                    return file_get_contents($mine) === 'work of today' ? $r : ['ok' => false, 'code' => 'overwritten'];
                })(),
                'wrong_key' => opsRestore($package, $from, $to, random_bytes(32)),
            };
            // A refused restore must leave nothing that looks like a finished one.
            $left = $want !== '' && !in_array($case, ['newer_there', 'occupied'], true) && is_dir($to);
            $cases[$case] = ['code' => $left ? 'left_behind' : $r['code'], 'ok' => !$left && $r['code'] === $want && ($case !== 'resumed' || $r['resumed'] === 3)];
            if ($case === 'sound') { $ms = $r['ms']; $facts = ['files' => $r['files'], 'bytes' => $r['bytes'], 'tables' => $r['tables'], 'rows' => $r['rows']]; }
        }
    } finally {
        try { opsLabClear($dir); } finally { flock($lock, LOCK_UN); fclose($lock); }
    }
    $ok = count(array_filter($cases, static fn (array $c): bool => $c['ok'])) === count(OPS_DRILL_CASES);
    $db->prepare('INSERT INTO ops_drills(at, ok, ms, facts, cases) VALUES(?,?,?,?,?)')->execute([$now ?? time(), (int) $ok, $ms, json_encode((object) $facts, JSON_THROW_ON_ERROR), json_encode($cases, JSON_THROW_ON_ERROR)]);
    $db->exec('DELETE FROM ops_drills WHERE id NOT IN (SELECT id FROM ops_drills ORDER BY id DESC LIMIT 50) AND id <> (SELECT COALESCE(MAX(id), 0) FROM ops_drills WHERE ok = 1)');
    return ['ok' => $ok, 'ms' => $ms, 'facts' => $facts, 'cases' => $cases];
}

function opsDrills(PDO $db, int $limit = 10): array
{
    opsRecoveryTables($db);
    return array_map(static fn (array $r): array => ['at' => (int) $r['at'], 'ok' => (int) $r['ok'] === 1, 'ms' => $r['ms'] === null ? null : (int) $r['ms'], 'facts' => (array) json_decode($r['facts'], true), 'cases' => (array) json_decode($r['cases'], true)],
        $db->query("SELECT * FROM ops_drills ORDER BY id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC));
}

// ---- What going back to a copy would change ------------------------------------------------------------------------------------------------------------

/**
 * Compares a copy with the live database and says what would be lost. Only counts are read. A copy in Drive is encrypted and is not fetched, so for it only the
 * time and size are known, and the answer says so.
 */
function opsCopyPlan(PDO $db, string $id, int $now): ?array
{
    $live = [];
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) $live[(string) $t] = (int) $db->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', (string) $t) . '"')->fetchColumn();
    $file = storage() . '/library.sqlite3';
    $changed = max((int) @filemtime($file), (int) @filemtime("$file-wal"));
    foreach (is_dir(storage() . '/academy-backups') ? academyBackupList() : [] as $s) {
        if ($s['file'] !== $id) continue;
        $seen = academyBackupVerify(academyBackupDirectory() . '/' . $id);
        $lose = [];
        foreach ($live as $t => $n) if (($seen['rows'][$t] ?? null) !== $n) $lose[$t] = ['now' => $n, 'copy' => $seen['rows'][$t] ?? null];
        return ['id' => $id, 'where' => 'server', 'at' => $s['at'], 'bytes' => $s['bytes'], 'sound' => $seen['ok'], 'newer' => $changed > $s['at'], 'behind' => max(0, $now - $s['at']), 'tables' => $lose, 'same' => count($live) - count($lose)];
    }
    $q = $db->prepare("SELECT id, created_at, size_plain, status FROM cloud_manifests WHERE kind = 'backup_db' AND id = ?");
    $q->execute([$id]);
    $m = $q->fetch(PDO::FETCH_ASSOC);
    return $m === false ? null : ['id' => $id, 'where' => 'drive', 'at' => (int) $m['created_at'], 'bytes' => (int) $m['size_plain'], 'sound' => $m['status'] === 'verified', 'newer' => $changed > (int) $m['created_at'], 'behind' => max(0, $now - (int) $m['created_at']), 'tables' => null, 'same' => null];
}

/** @return list<array{id: string, where: string, at: int, bytes: int, sound: bool}> the newest copies of the database, from both places */
function opsCopies(PDO $db, int $limit = 12): array
{
    $out = [];
    foreach ($db->query("SELECT id, created_at, size_plain, status FROM cloud_manifests WHERE kind = 'backup_db' ORDER BY created_at DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC) as $m) $out[] = ['id' => $m['id'], 'where' => 'drive', 'at' => (int) $m['created_at'], 'bytes' => (int) $m['size_plain'], 'sound' => $m['status'] === 'verified'];
    foreach (is_dir(storage() . '/academy-backups') ? academyBackupList() : [] as $s) $out[] = ['id' => $s['file'], 'where' => 'server', 'at' => $s['at'], 'bytes' => $s['bytes'], 'sound' => true];
    usort($out, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
    return array_slice($out, 0, $limit);
}
