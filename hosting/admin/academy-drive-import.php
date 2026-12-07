<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-drive.php';
require_once __DIR__ . '/academy-extract.php';
require_once __DIR__ . '/academy-import.php';
require_once __DIR__ . '/academy-backup.php';

/*
 * Drive -> draft records. One job imports a set of lessons; each lesson is one unit of work, so a failure
 * affects only that lesson and the job can be resumed or retried.
 *
 *  - Source documents come from the Drive inventory (academy-drive.php) and are read through the extractor.
 *  - Content is hashed (SHA-256 of the extracted lines) next to Drive's own modified time, so an unchanged
 *    document is skipped even when Drive reports it as touched.
 *  - Everything lands as a draft through academyImport; nothing is approved, reviewed or published here.
 *  - A draft that a person edited after the last import is never overwritten silently: the lesson is reported
 *    as a revision conflict unless the job was started with force.
 *  - A document whose quiz or activity has structural problems is not imported (no half-read question sets);
 *    the problems are logged against the job with the document id so they can be fixed at the source.
 */

const ACADEMY_IMPORT_PARTS = ['article_ar', 'article_en', 'quiz', 'flashcards', 'activity', 'evidence'];
const ACADEMY_IMPORT_ACTOR_PREFIX = 'drive:';
const ACADEMY_IMPORT_MAX_ATTEMPTS = 3;

/**
 * @param array{lessons?: list<string>, prefix?: string, mode?: string, dryRun?: bool, force?: bool} $scope
 * mode "changed" (default) takes lessons with a new or changed document; "all" takes every lesson in the inventory.
 */
/** Lesson ids a scope selects from the inventory (same rules as starting a job). @return list<string> */
function academyDriveImportSelection(PDO $db, array $scope): array
{
    $mode = ($scope['mode'] ?? 'changed') === 'all' ? 'all' : 'changed';
    $where = ['removed = 0', 'lesson_id IS NOT NULL', 'part IN (' . implode(',', array_fill(0, count(ACADEMY_IMPORT_PARTS), '?')) . ')'];
    $args = ACADEMY_IMPORT_PARTS;
    if (!empty($scope['lessons'])) {
        $lessons = array_values(array_filter((array) $scope['lessons'], static fn($l): bool => is_string($l) && academyIdValid('lesson', $l)));
        if ($lessons === []) throw new InvalidArgumentException('no valid lesson ids in scope');
        $where[] = 'lesson_id IN (' . implode(',', array_fill(0, count($lessons), '?')) . ')';
        array_push($args, ...$lessons);
    }
    if (!empty($scope['prefix'])) {
        $prefix = preg_replace('/[^A-Z0-9-]/', '', (string) $scope['prefix']);
        if ($prefix === '') throw new InvalidArgumentException('invalid prefix');
        $where[] = 'lesson_id LIKE ?';
        $args[] = $prefix . '%';
    }
    if ($mode === 'changed') $where[] = "state IN ('new','changed')";
    $stmt = $db->prepare('SELECT DISTINCT lesson_id FROM academy_drive_files WHERE ' . implode(' AND ', $where) . ' ORDER BY lesson_id');
    $stmt->execute($args);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** A fingerprint of the source files a selection would read: it changes when Drive changes after a preview. */
function academyDriveImportSnapshot(PDO $db, array $lessons): string
{
    if ($lessons === []) return hash('sha256', '[]');
    $stmt = $db->prepare('SELECT file_id, modified_time, version, md5, state FROM academy_drive_files WHERE removed = 0 AND lesson_id IN ('
        . implode(',', array_fill(0, count($lessons), '?')) . ') ORDER BY file_id');
    $stmt->execute($lessons);
    return hash('sha256', json_encode($stmt->fetchAll(PDO::FETCH_NUM)));
}

/**
 * @param array{lessons?: list<string>, prefix?: string, mode?: string, dryRun?: bool, force?: bool} $scope
 * mode "changed" (default) takes lessons with a new or changed document; "all" takes every lesson in the inventory.
 */
function academyDriveImportStart(PDO $db, string $actor, array $scope): string
{
    $mode = ($scope['mode'] ?? 'changed') === 'all' ? 'all' : 'changed';
    $lessons = academyDriveImportSelection($db, $scope);
    $clean = ['mode' => $mode, 'dryRun' => !empty($scope['dryRun']), 'force' => !empty($scope['force']),
        'lessons' => $scope['lessons'] ?? null, 'prefix' => $scope['prefix'] ?? null];
    if (isset($scope['token'])) $clean['token'] = $scope['token'];
    // A real import is preceded by a snapshot; if none can be taken nothing starts.
    $backup = $clean['dryRun'] || $lessons === [] ? null : academyBackupBeforeImport($db, 'import');
    $id = academyJobCreate($db, 'import', $clean, $actor);
    if ($backup !== null) academyJobLog($db, $id, 'info', 'database snapshot taken before the import: ' . $backup);
    $ins = $db->prepare('INSERT INTO academy_import_job_items(job_id, file_id, state, updated_at) VALUES (?,?,?,?)');
    foreach ($lessons as $lesson) $ins->execute([$id, $lesson, 'queued', time()]);
    academyJobLog($db, $id, 'info', count($lessons) . ' lesson(s) queued (mode ' . $mode . ($clean['dryRun'] ? ', dry run' : '') . ')');
    academyJobSave($db, $id, $lessons === [] ? 'done' : 'running', [], ['lessons' => count($lessons), 'done' => 0, 'skipped' => 0, 'failed' => 0,
        'created' => 0, 'updated' => 0, 'unchanged' => 0, 'quarantined' => 0]);
    return $id;
}

function academyLatestRevisionActor(PDO $db, string $kind, string $id): ?string
{
    $row = $db->prepare('SELECT actor FROM academy_revisions WHERE kind = ? AND id = ? ORDER BY revision DESC LIMIT 1');
    $row->execute([$kind, $id]);
    $actor = $row->fetchColumn();
    return $actor === false ? null : (string) $actor;
}

/** Runs one lesson. Returns [state, detail, counts]. Throws for transport or conflict failures. */
function academyDriveImportLesson(PDO $db, AcademyDriveClient $drive, string $jobId, string $lessonId, array $scope, string $actor, ?callable $sleep): array
{
    $files = $db->prepare('SELECT * FROM academy_drive_files WHERE lesson_id = ? AND removed = 0 AND part IN (' . implode(',', array_fill(0, count(ACADEMY_IMPORT_PARTS), '?')) . ') ORDER BY modified_time DESC, file_id');
    $files->execute([$lessonId, ...ACADEMY_IMPORT_PARTS]);
    $byPart = [];
    foreach ($files->fetchAll(PDO::FETCH_ASSOC) as $file) {
        if (isset($byPart[$file['part']])) {
            academyJobLog($db, $jobId, 'warn', "{$lessonId}: more than one {$file['part']} document; using the most recently modified", $file['file_id']);
            continue;
        }
        $byPart[$file['part']] = $file;
    }
    if (!isset($byPart['article_ar']) && !isset($byPart['article_en'])) throw new RuntimeException('no lesson article document found in Drive for ' . $lessonId);

    $lines = [];
    $hashes = [];
    foreach ($byPart as $part => $file) {
        $doc = academyDriveRetry(fn(): array => $drive->exportDocument($file['file_id']), $sleep);
        $lines[$part] = academyDocLines($doc);
        $hashes[$part] = hash('sha256', json_encode($lines[$part], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $mode = (string) ($scope['mode'] ?? 'changed');
    $same = $mode !== 'all';
    foreach ($byPart as $part => $file) $same = $same && $file['imported_sha256'] === $hashes[$part];
    if ($same) return ['skipped', 'content identical to the last import', []];

    // A person's edits are never overwritten silently.
    $existing = academyItem($db, 'lesson', $lessonId);
    if ($existing !== null && empty($scope['force'])) {
        $last = academyLatestRevisionActor($db, 'lesson', $lessonId);
        if ($last !== null && !str_starts_with($last, ACADEMY_IMPORT_ACTOR_PREFIX) && $existing['published_revision'] === null) {
            throw new RuntimeException("revision conflict: the draft of {$lessonId} was last written by {$last}, not by a Drive import; resolve it in the dashboard or re-run with force");
        }
    }

    $items = [];
    $titles = ['ar' => '', 'en' => ''];
    $blocks = [];
    foreach (['article_ar' => 'ar', 'article_en' => 'en'] as $part => $lang) {
        if (!isset($lines[$part])) continue;
        [$title, $article] = academyParseArticle($lines[$part], $lang);
        $titles[$lang] = $title;
        array_push($blocks, ...$article);
    }
    $sources = [];
    foreach ($byPart as $part => $file) $sources[$part] = ['fileId' => $file['file_id'], 'modified' => $file['modified_time'], 'sha256' => $hashes[$part]];
    $lesson = ['id' => $lessonId, 'title' => $titles, 'blocks' => $blocks, 'sourceDocuments' => $sources];
    $notes = [];
    if ($blocks === []) throw new RuntimeException('the lesson article documents have no text');

    $skipped = [];
    if (isset($lines['quiz'])) {
        [$quiz, $questions, $problems] = academyParseQuiz($lines['quiz'], $lessonId);
        if ($problems !== []) {
            $skipped[] = 'quiz';
            foreach ($problems as $p) academyJobLog($db, $jobId, 'warn', "{$lessonId} quiz not imported: {$p}", $byPart['quiz']['file_id']);
        } else {
            $items[] = ['kind' => 'quiz', 'body' => $quiz];
            foreach ($questions as $q) $items[] = ['kind' => 'question', 'body' => $q];
        }
    }
    if (isset($lines['activity'])) {
        [$activity, $unparsed, $problems] = academyParseActivity($lines['activity'], $lessonId);
        foreach ($unparsed as $u) academyJobLog($db, $jobId, 'warn', "{$lessonId} activity line not placed: " . mb_substr($u, 0, 120), $byPart['activity']['file_id']);
        if ($activity === null || $problems !== []) {
            $skipped[] = 'activity';
            foreach ($problems as $p) academyJobLog($db, $jobId, 'warn', "{$lessonId} activity not imported: {$p}", $byPart['activity']['file_id']);
        } else {
            $items[] = ['kind' => 'activity', 'body' => $activity];
        }
    }
    if (isset($lines['flashcards'])) {
        [$cards, $problems] = academyParseFlashcards($lines['flashcards'], $lessonId);
        foreach ($problems as $p) academyJobLog($db, $jobId, 'warn', "{$lessonId} flashcards: {$p}", $byPart['flashcards']['file_id']);
        foreach ($cards as $card) $items[] = ['kind' => 'flashcard', 'body' => $card];
    }
    if (isset($lines['evidence'])) {
        [$evidence, $unparsed, $problems] = academyParseEvidence($lines['evidence'], $lessonId);
        foreach ($problems as $p) academyJobLog($db, $jobId, 'warn', "{$lessonId} evidence: {$p}", $byPart['evidence']['file_id']);
        foreach ($unparsed as $u) academyJobLog($db, $jobId, 'warn', "{$lessonId} evidence line not placed: " . mb_substr($u, 0, 120), $byPart['evidence']['file_id']);
        $lesson['evidence'] = $evidence;
    }
    array_unshift($items, ['kind' => 'lesson', 'body' => $lesson]);

    $package = ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'drive ' . $jobId, 'items' => $items];
    $dry = !empty($scope['dryRun']);
    $report = academyImport($db, $package, ACADEMY_IMPORT_ACTOR_PREFIX . $actor, !$dry);
    if (!$dry) {
        $mark = $db->prepare("UPDATE academy_drive_files SET imported_modified = modified_time, imported_sha256 = ?, state = 'unchanged' WHERE file_id = ?");
        foreach ($byPart as $part => $file) {
            if (in_array($part, $skipped, true)) continue; // a part that was not imported stays "changed" so the next run retries it
            $mark->execute([$hashes[$part], $file['file_id']]);
        }
    }
    $counts = ['created' => $report['created'], 'updated' => $report['updated'], 'unchanged' => $report['unchanged'], 'quarantined' => $report['quarantined']];
    $detail = json_encode(['counts' => $counts, 'skippedParts' => $skipped, 'dryRun' => $dry]);
    return ['done', (string) $detail, $counts];
}

/** Advances an import job within a lesson/time budget. Safe to call repeatedly. */
function academyDriveImportStep(PDO $db, AcademyDriveClient $drive, string $jobId, int $maxLessons = 5, float $maxSeconds = 20.0, ?callable $sleep = null): array
{
    $job = academyJobGet($db, $jobId);
    if ($job === null || $job['kind'] !== 'import') throw new InvalidArgumentException('unknown import job');
    if ($job['status'] !== 'running') return $job;
    $counts = $job['counts'];
    $started = microtime(true);
    $done = 0;
    while ($done < $maxLessons && (microtime(true) - $started) < $maxSeconds) {
        $next = $db->prepare("SELECT id, file_id, attempts FROM academy_import_job_items WHERE job_id = ? AND state = 'queued' ORDER BY id LIMIT 1");
        $next->execute([$jobId]);
        $item = $next->fetch(PDO::FETCH_ASSOC);
        if ($item === false) break;
        $lesson = (string) $item['file_id'];
        try {
            [$state, $detail, $c] = academyDriveImportLesson($db, $drive, $jobId, $lesson, $job['scope'], $job['actor'], $sleep);
            $db->prepare('UPDATE academy_import_job_items SET state = ?, attempts = attempts + 1, detail = ?, error = \'\', updated_at = ? WHERE id = ?')
                ->execute([$state, $detail, time(), $item['id']]);
            $counts[$state === 'skipped' ? 'skipped' : 'done']++;
            foreach ($c as $k => $v) $counts[$k] = ($counts[$k] ?? 0) + $v;
            academyJobLog($db, $jobId, 'info', "{$lesson}: {$state}" . ($state === 'done' ? ' ' . $detail : ''), $lesson);
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 400);
            $db->prepare("UPDATE academy_import_job_items SET state = 'failed', attempts = attempts + 1, error = ?, updated_at = ? WHERE id = ?")
                ->execute([$message, time(), $item['id']]);
            $counts['failed']++;
            academyJobLog($db, $jobId, 'error', "{$lesson}: {$message}", $lesson);
        }
        $done++;
        academyJobSave($db, $jobId, 'running', [], $counts);
    }
    $left = $db->prepare("SELECT COUNT(*) FROM academy_import_job_items WHERE job_id = ? AND state = 'queued'");
    $left->execute([$jobId]);
    if ((int) $left->fetchColumn() === 0) {
        academyJobLog($db, $jobId, 'info', sprintf('import finished: %d done, %d skipped, %d failed', $counts['done'], $counts['skipped'], $counts['failed']));
        academyJobSave($db, $jobId, 'done', [], $counts);
    }
    return academyJobGet($db, $jobId) ?? $job;
}

/** Puts failed lessons (with attempts left) back in the queue and resumes the job. Returns how many were re-queued. */
function academyDriveImportRetry(PDO $db, string $jobId): int
{
    $job = academyJobGet($db, $jobId);
    if ($job === null || $job['kind'] !== 'import') throw new InvalidArgumentException('unknown import job');
    $stmt = $db->prepare("UPDATE academy_import_job_items SET state = 'queued' WHERE job_id = ? AND state = 'failed' AND attempts < ?");
    $stmt->execute([$jobId, ACADEMY_IMPORT_MAX_ATTEMPTS]);
    $n = $stmt->rowCount();
    if ($n > 0) {
        $counts = $job['counts'];
        $counts['failed'] = max(0, (int) ($counts['failed'] ?? 0) - $n);
        academyJobLog($db, $jobId, 'info', "{$n} failed lesson(s) queued again");
        academyJobSave($db, $jobId, 'running', [], $counts);
    }
    return $n;
}

function academyDriveImportItems(PDO $db, string $jobId, ?string $state = null, int $limit = 100, int $offset = 0): array
{
    $stmt = $db->prepare('SELECT file_id AS lesson, state, attempts, error, detail, updated_at FROM academy_import_job_items WHERE job_id = ?'
        . ($state !== null ? ' AND state = ?' : '') . ' ORDER BY id LIMIT ? OFFSET ?');
    $stmt->execute($state !== null ? [$jobId, $state, max(1, min(500, $limit)), max(0, $offset)] : [$jobId, max(1, min(500, $limit)), max(0, $offset)]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
