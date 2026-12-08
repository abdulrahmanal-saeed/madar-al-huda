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

const ACADEMY_IMPORT_PARTS = ['article_ar', 'article_en', 'quiz', 'flashcards', 'activity', 'evidence', 'review', 'script_ar', 'script_en'];
/** Components every lesson needs before it is importable; the lesson card and the recording scripts are optional. */
const ACADEMY_REQUIRED_PARTS = ['article_ar', 'article_en', 'quiz', 'flashcards', 'activity', 'evidence'];
/**
 * Required parts whose absence does not hold the lesson back (owner's brief 2026-12-08: import everything as drafts, record
 * what is missing, invent nothing). The app does not show activities yet; an activity the extractor cannot read is kept as
 * written on the lesson (internal), reported as a warning, and its document is not marked imported so a later extraction
 * completes it.
 */
const ACADEMY_DEFERRABLE_PARTS = ['activity'];
/** Lesson-card fields copied onto the lesson record (learner-facing). */
const ACADEMY_CARD_FIELDS = ['description', 'objective', 'indicators', 'duration', 'level', 'track', 'unit', 'trackOrder', 'trackSize',
    'levelOrder', 'levelSize', 'prerequisites', 'prerequisitesText'];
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
    if (!empty($scope['requireComplete'])) $clean['requireComplete'] = true;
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
    $row->closeCursor();
    return $actor === false ? null : (string) $actor;
}

/** Runs one lesson. Returns [state, detail, counts]. Throws for transport or conflict failures. */
/**
 * Reads every document of one lesson and turns it into draft records, without saving. Shared by the import and by
 * academy_drive_extract so both report the same thing. Each component is ok, incomplete (with its problems) or
 * missing; the lesson is importable only when every required component is ok and every cited evidence id exists.
 */
/**
 * Split the combined assessment document ("Activity, Quiz & Flashcards") without inventing sections or ids. The quiz
 * starts at its header (`QUIZ | <lesson>-QUIZ`, `<lesson>-QUIZ —`, `Quiz …`) or, with no header, at its first
 * question; the cards start at their header (`FLASHCARDS |`, `Flashcards |`, `بطاقات المراجعة`) or at the first card.
 * Sections only move forward. A later revision appended at the end (`Q09` after the cards, `A01-9` after them) goes
 * back to the section its id belongs to; a line without an id stays with the line before it. Null when the
 * document has no quiz or no cards.
 */
function academyDriveSplitAssessment(array $lines, string $lessonId): ?array
{
    $L = preg_quote($lessonId, '/');
    $parts = ['activity' => [], 'quiz' => [], 'flashcards' => []];
    $order = ['activity' => 0, 'quiz' => 1, 'flashcards' => 2];
    $part = 'activity';
    $seen = ['activity' => true];
    foreach ($lines as [$style, $text]) {
        $t = trim(str_replace('\\_', '_', $text));
        $to = null;
        if (preg_match("/^(?:QUIZ\\s*\\|\\s*{$L}-QUIZ\\b|{$L}-QUIZ\\b|Quiz\\b)/iu", $t) === 1) $to = 'quiz';
        elseif (preg_match('/^(?:FLASHCARDS|Flashcards|بطاقات المراجعة)\b/u', $t) === 1) $to = 'flashcards';
        elseif (!isset($seen['quiz']) && preg_match("/^(?:{$L}-)?Q01(?![0-9])/u", $t) === 1) $to = 'quiz';
        elseif (isset($seen['quiz']) && !isset($seen['flashcards']) && preg_match("/^(?:{$L}-)?R01(?![0-9])/u", $t) === 1) $to = 'flashcards';
        if ($to !== null && !isset($seen[$to])) {
            if ($order[$to] < $order[$part]) return null;
            $part = $to;
            $seen[$to] = true;
        } elseif ($to !== null && $to !== $part) {
            return null; // a second header for a section already passed is not an appended revision
        } elseif (isset($seen['flashcards'])) {
            if (preg_match("/^(?:{$L}-)?Q\\d{2}(?![0-9])/u", $t) === 1) $part = 'quiz';
            elseif (preg_match("/^(?:{$L}-)?R\\d{2}(?![0-9])/u", $t) === 1) $part = 'flashcards';
            elseif (preg_match("/^(?:{$L}-)?A\\d{2}(?:-\\d+)?(?![0-9])/u", $t) === 1) $part = 'activity';
        }
        $parts[$part][] = [$style, $text];
    }
    if (!isset($seen['quiz'], $seen['flashcards']) || count($parts['activity']) < 2 || count($parts['quiz']) < 2 || count($parts['flashcards']) < 2) return null;
    return $parts;
}

/**
 * The lesson's source documents read from Drive (read-only, no transaction held): lines per part, after splitting a
 * combined assessment or bilingual article document, with each part's document row and content hash.
 * @return array{byPart: array<string, array>, lines: array<string, list<array>>, hashes: array<string, string>, warnings: list<string>}
 */
function academyDriveLessonSources(PDO $db, AcademyDriveClient $drive, string $lessonId, ?callable $sleep = null): array
{
    $files = $db->prepare('SELECT * FROM academy_drive_files WHERE lesson_id = ? AND removed = 0 AND part IN (' . implode(',', array_fill(0, count(ACADEMY_IMPORT_PARTS), '?')) . ') ORDER BY modified_time DESC, file_id');
    $files->execute([$lessonId, ...ACADEMY_IMPORT_PARTS]);
    $byPart = [];
    $warnings = [];
    foreach ($files->fetchAll(PDO::FETCH_ASSOC) as $file) {
        if (isset($byPart[$file['part']])) {
            $warnings[] = "more than one {$file['part']} document ({$file['name']}); using the most recently modified";
            continue;
        }
        $byPart[$file['part']] = $file;
    }
    $lines = $hashes = [];
    foreach ($byPart as $part => $file) {
        $doc = academyDriveRetry(fn(): array => $drive->exportDocument($file['file_id']), $sleep);
        $lines[$part] = academyDocLines($doc);
        $hashes[$part] = hash('sha256', json_encode($lines[$part], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    if (isset($byPart['activity'], $lines['activity']) &&
        preg_match('/activit(?:y|ies).*quiz.*flashcards/iu', $byPart['activity']['name']) === 1) {
        $bundle = academyDriveSplitAssessment($lines['activity'], $lessonId);
        if ($bundle !== null) {
            $lines['activity'] = $bundle['activity'];
            foreach (['quiz', 'flashcards'] as $part) {
                if (isset($byPart[$part])) { $warnings[] = "combined assessment and separate {$part} document; retaining separate document"; continue; }
                $byPart[$part] = $byPart['activity'];
                $lines[$part] = $bundle[$part];
                // Hash the full shared document, not individual virtual parts.
                $hashes[$part] = $hashes['activity'];
            }
        } else $warnings[] = 'combined assessment document has no unambiguous section boundaries';
    }
    // One document holding both articles: split at the second lesson id line when the other article is missing.
    foreach ([['article_ar', 'article_en'], ['article_en', 'article_ar']] as [$have, $other]) {
        if (!isset($lines[$have]) || isset($byPart[$other])) continue;
        $split = academySplitBilingualArticle($lines[$have], $lessonId);
        if ($split === null) continue;
        $byPart[$other] = $byPart[$have];
        $lines['article_ar'] = $split['ar'];
        $lines['article_en'] = $split['en'];
        $hashes[$other] = $hashes[$have];
        $warnings[] = 'one document holds both articles; read as Arabic and English parts';
        break;
    }
    return ['byPart' => $byPart, 'lines' => $lines, 'hashes' => $hashes, 'warnings' => $warnings];
}

function academyDriveLessonExtract(PDO $db, AcademyDriveClient $drive, string $lessonId, ?string $jobId = null, ?callable $sleep = null): array
{
    ['byPart' => $byPart, 'lines' => $lines, 'hashes' => $hashes, 'warnings' => $warnings] = academyDriveLessonSources($db, $drive, $lessonId, $sleep);
    $components = [];
    foreach (array_merge(ACADEMY_REQUIRED_PARTS, ['review', 'script_ar', 'script_en']) as $part) {
        $components[$part] = isset($byPart[$part])
            ? ['state' => 'ok', 'document' => $byPart[$part]['name'], 'fileId' => $byPart[$part]['file_id'], 'problems' => []]
            : ['state' => 'missing', 'required' => in_array($part, ACADEMY_REQUIRED_PARTS, true)];
    }
    $fail = static function (string $part, array $problems) use (&$components): void {
        if ($problems === []) return;
        $components[$part]['state'] = 'incomplete';
        array_push($components[$part]['problems'], ...$problems);
    };

    $titles = ['ar' => '', 'en' => ''];
    $blocks = [];
    foreach (['article_ar' => 'ar', 'article_en' => 'en'] as $part => $lang) {
        if (!isset($lines[$part])) continue;
        [$title, $article] = academyParseArticle($lines[$part], $lang, $lessonId);
        $titles[$lang] = $title;
        array_push($blocks, ...$article);
        $components[$part]['blocks'] = count($article);
        if ($article === []) $fail($part, ['no text blocks found']);
    }
    $sources = [];
    foreach ($byPart as $part => $file) $sources[$part] = ['fileId' => $file['file_id'], 'modified' => $file['modified_time'], 'sha256' => $hashes[$part]];
    $lesson = ['id' => $lessonId, 'title' => $titles, 'blocks' => $blocks, 'sourceDocuments' => $sources];
    $items = [];
    $cited = [];
    $cite = static function (string $from, mixed $ids) use (&$cited, $lessonId): void {
        foreach ((array) $ids as $e) {
            if (!is_string($e)) continue;
            if (preg_match('/^E\d{2}$/', $e) === 1) $e = "{$lessonId}-{$e}";
            $cited[$e][] = $from;
        }
    };

    if (isset($lines['review'])) {
        [$card, $problems] = academyParseReviewLog($lines['review'], $lessonId);
        $fail('review', $problems);
        foreach (ACADEMY_CARD_FIELDS as $f) if (isset($card[$f])) $lesson[$f] = $card[$f];
        foreach (['ar', 'en'] as $lang) if ($lesson['title'][$lang] === '' && ($card['title'][$lang] ?? '') !== '') $lesson['title'][$lang] = $card['title'][$lang];
        // Reviewer and recording notes are internal: the learner feed drops `internal`.
        $lesson['internal'] = ['card' => array_intersect_key($card, array_flip(['version', 'status', 'assets'])), 'recording' => $card['internal']['recording'],
            'review' => $card['internal']['review']];
        // Review notes are optional internal metadata, not a publication or content-import requirement.
        // Preserve the full original card when its administrative prose could not be placed.
        if ($problems !== []) {
            $lesson['internal']['reviewRaw'] = $lines['review'];
            $warnings[] = 'optional lesson card has unplaced metadata; full original paragraphs preserved internally';
        }
    }
    foreach (['script_ar' => 'ar', 'script_en' => 'en'] as $part => $lang) {
        if (!isset($lines[$part])) continue;
        [, $script] = academyParseArticle($lines[$part], $lang);
        $lesson['scripts'][$lang] = $script; // recording scripts: dashboard and recording only, never in the feed
        $components[$part]['blocks'] = count($script);
        if ($script === []) $fail($part, ['no text blocks found']);
    }
    if (isset($lines['quiz'])) {
        [$quiz, $questions, $problems] = academyParseQuiz($lines['quiz'], $lessonId);
        $fail('quiz', $problems);
        $components['quiz']['questions'] = count($questions);
        if ($problems === []) {
            $items[] = ['kind' => 'quiz', 'body' => $quiz];
            foreach ($questions as $q) { $items[] = ['kind' => 'question', 'body' => $q]; $cite($q['id'], $q['evidence'] ?? []); }
        }
    }
    if (isset($lines['activity'])) {
        [$activity, $unparsed, $problems] = academyParseActivity($lines['activity'], $lessonId);
        foreach ($unparsed as $u) $problems[] = 'line not placed: ' . mb_substr($u, 0, 120);
        // No structured reading (items, options, a key): keep the activity as written and show it, ungraded.
        $open = $problems !== [] ? axGenericActivities($lines['activity'], $lessonId) : [[], []];
        if ($open[0] !== []) {
            foreach ($problems as $p) $warnings[] = "activity: structured reading stopped ({$p})";
            foreach ($open[1] as $w) $warnings[] = "activity: {$w}";
            $warnings[] = 'activity: read as ' . count($open[0]) . ' open activity(ies) as written; nothing is graded automatically';
            $components['activity']['reader'] = 'generic-open';
            $components['activity']['found'] = true;
            $components['activity']['items'] = array_sum(array_map(static fn(array $a): int => count($a['prompts'] ?? []), $open[0]));
            $components['activity']['keyed'] = 0;
            foreach ($open[0] as $act) $items[] = ['kind' => 'activity', 'body' => $act];
            $activity = null;
            $problems = [];
        }
        $fail('activity', $problems);
        if (!isset($components['activity']['reader'])) $components['activity']['found'] = $activity !== null;
        if ($activity !== null) {
            $components['activity']['items'] = count($activity['items'] ?? []);
            $components['activity']['keyed'] = count($activity['key'] ?? []);
        }
        if ($activity !== null && $problems === []) {
            $items[] = ['kind' => 'activity', 'body' => $activity];
            foreach ((array) ($activity['itemEvidence'] ?? []) as $ids) $cite($activity['id'], $ids);
            $cite($activity['id'], $activity['evidence'] ?? []);
        }
    }
    if (isset($lines['flashcards'])) {
        [$cards, $problems] = academyParseFlashcards($lines['flashcards'], $lessonId);
        $fail('flashcards', $problems);
        $components['flashcards']['cards'] = count($cards);
        foreach ($cards as $card) { $items[] = ['kind' => 'flashcard', 'body' => $card]; $cite($card['id'], $card['evidence'] ?? []); }
    }
    // The same record checks as the import: an extracted record that would be quarantined makes its part
    // incomplete here, so academy_drive_extract never reports "importable" for a record the import would refuse.
    $partOf = ['quiz' => 'quiz', 'question' => 'quiz', 'activity' => 'activity', 'flashcard' => 'flashcards'];
    $refused = [];
    foreach ($items as $item) {
        $part = $partOf[$item['kind']] ?? null;
        if ($part === null) continue;
        $errors = academyValidate($item['kind'], $item['body']);
        if ($errors === []) continue;
        $fail($part, array_map(static fn(string $e): string => ($item['body']['id'] ?? $item['kind']) . ': ' . $e, $errors));
        $refused[$part] = true;
    }
    if ($refused !== []) {
        $items = array_values(array_filter($items, static fn(array $i): bool => !isset($refused[$partOf[$i['kind']] ?? ''])));
    }
    $defined = [];
    if (isset($lines['evidence'])) {
        [$evidence, $unparsed, $problems] = academyParseEvidence($lines['evidence'], $lessonId);
        foreach ($unparsed as $u) $problems[] = 'line not placed: ' . mb_substr($u, 0, 120);
        $fail('evidence', $problems);
        $defined = array_column($evidence['entries'], 'id');
        $components['evidence']['entries'] = count($defined);
        $components['evidence']['ids'] = $defined;
        $lesson['evidence'] = $evidence;
    }
    $citations = [];
    if (isset($lines['evidence'])) {
        foreach ($cited as $e => $from) {
            if (!in_array($e, $defined, true)) $citations[] = "{$e} is cited by " . implode(', ', array_unique($from)) . ' but not defined in the evidence document';
        }
    }
    $importable = $citations === [];
    $problems = [];
    $deferred = [];
    foreach ($components as $part => $c) {
        $deferrable = in_array($part, ACADEMY_DEFERRABLE_PARTS, true);
        if ($c['state'] === 'missing' && !empty($c['required'])) {
            if ($deferrable) { $deferred[] = $part; $warnings[] = "{$part}: no document in Drive; the lesson imports without it"; continue; }
            $importable = false; $problems[] = "{$part}: no document in Drive";
        }
        if ($c['state'] === 'incomplete') {
            if ($deferrable) {
                $deferred[] = $part;
                foreach ($c['problems'] as $p) $warnings[] = "{$part}: {$p}";
                $warnings[] = "{$part}: not read as structured items; kept as written on the lesson (internal) and not shown in the app";
                if (isset($lines[$part])) $lesson['internal'][$part . 'Raw'] = $lines[$part];
                continue;
            }
            if (in_array($part, ACADEMY_REQUIRED_PARTS, true)) $importable = false;
            foreach ($c['problems'] as $p) $problems[] = "{$part}: {$p}";
        }
    }
    foreach ($citations as $c) $problems[] = "citations: {$c}";
    $skipped = array_keys(array_filter($components, static fn(array $c, string $part): bool => $c['state'] === 'incomplete' && $part !== 'review'
        && !in_array($part, ACADEMY_DEFERRABLE_PARTS, true), ARRAY_FILTER_USE_BOTH));
    // Kept on the inventory row so the error report and the dashboard can say why a document did not import.
    $note = $db->prepare('UPDATE academy_drive_files SET extract_error = ? WHERE file_id = ?');
    $fileProblems = [];
    foreach ($components as $c) if (!empty($c['fileId'])) {
        $id = (string) $c['fileId'];
        $fileProblems[$id] = array_merge($fileProblems[$id] ?? [], $c['problems'] ?? []);
    }
    foreach ($fileProblems as $id => $messages) $note->execute([mb_substr(implode(' | ', array_unique($messages)), 0, 2000), $id]);
    return ['lessonId' => $lessonId, 'byPart' => $byPart, 'hashes' => $hashes, 'lesson' => $lesson, 'items' => $items, 'components' => $components,
        'citations' => $citations, 'problems' => $problems, 'warnings' => $warnings, 'skipped' => $skipped, 'deferred' => $deferred, 'importable' => $importable];
}

/** Latest actor of any record of a lesson (lesson, quiz, questions, cards, activities) that a person edited after an import. */
function academyLessonEditedByPerson(PDO $db, string $lessonId, array $items): ?string
{
    $check = [['lesson', $lessonId]];
    foreach ($items as $i) $check[] = [$i['kind'], (string) $i['body']['id']];
    foreach ($check as [$kind, $id]) {
        if (academyRecordOrigin($db, $kind, $id) !== 'person') continue;
        return "{$kind} {$id} was last written by " . academyLatestRevisionActor($db, $kind, $id);
    }
    return null;
}

/*
 * Who a draft belongs to, for an import from Drive:
 *  - "person": its latest revision was written in the dashboard (not by an import): never touched without force.
 *  - "package": it was created or changed by an owner-confirmed MCP package (actor mcp-key:N) at any revision.
 *    Drive only completes it: existing values, questions, cards and activities are kept as they are; Drive adds
 *    what is missing. The earlier revisions stay in history.
 *  - null: unknown record, published record, or one that only Drive imports ever wrote (a normal update).
 */
const ACADEMY_PACKAGE_ACTOR_PREFIX = 'mcp-key:';

function academyRecordOrigin(PDO $db, string $kind, string $id): ?string
{
    $item = academyItem($db, $kind, $id);
    if ($item === null || $item['published_revision'] !== null) return null;
    $last = academyLatestRevisionActor($db, $kind, $id);
    if ($last !== null && !str_starts_with($last, ACADEMY_IMPORT_ACTOR_PREFIX) && !str_starts_with($last, ACADEMY_PACKAGE_ACTOR_PREFIX)) return 'person';
    $stmt = $db->prepare('SELECT COUNT(*) FROM academy_revisions WHERE kind = ? AND id = ? AND actor LIKE ?');
    $stmt->execute([$kind, $id, ACADEMY_PACKAGE_ACTOR_PREFIX . '%']);
    $n = (int) $stmt->fetchColumn();
    $stmt->closeCursor();
    return $n > 0 ? 'package' : null;
}

function academyIsEmptyValue(mixed $v): bool
{
    return $v === null || $v === '' || $v === [];
}

/**
 * Keeps every non-empty value of the existing draft and fills only what is missing from Drive. Lists (blocks,
 * options, items) are whole values: an existing list is never merged or reordered. Returns [merged, added, differs].
 * @return array{0: array, 1: list<string>, 2: list<string>}
 */
function academyCompleteBody(array $existing, array $fromDrive, string $path = ''): array
{
    $added = [];
    $differs = [];
    foreach ($fromDrive as $key => $value) {
        $here = $path === '' ? (string) $key : $path . '.' . $key;
        if (!array_key_exists($key, $existing) || academyIsEmptyValue($existing[$key])) {
            if (academyIsEmptyValue($value)) continue;
            $existing[$key] = $value;
            $added[] = $here;
        } elseif (is_array($existing[$key]) && is_array($value) && !array_is_list($existing[$key]) && !array_is_list($value)) {
            [$existing[$key], $a, $d] = academyCompleteBody($existing[$key], $value, $here);
            array_push($added, ...$a);
            array_push($differs, ...$d);
        } elseif (academyCanonicalJson($existing[$key]) !== academyCanonicalJson($value)) {
            $differs[] = $here;
        }
    }
    return [$existing, $added, $differs];
}

function academyCanonicalJson(mixed $v): string
{
    $sort = static function (mixed $x) use (&$sort): mixed {
        if (!is_array($x)) return $x;
        if (!array_is_list($x)) ksort($x);
        return array_map($sort, $x);
    };
    return (string) json_encode($sort($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function academyDriveImportLesson(PDO $db, AcademyDriveClient $drive, string $jobId, string $lessonId, array $scope, string $actor, ?callable $sleep): array
{
    $x = academyDriveLessonExtract($db, $drive, $lessonId, $jobId, $sleep);
    $byPart = $x['byPart'];
    foreach ($x['warnings'] as $w) academyJobLog($db, $jobId, 'warn', "{$lessonId}: {$w}");
    if (!isset($byPart['article_ar']) && !isset($byPart['article_en'])) throw new RuntimeException('no lesson article document found in Drive for ' . $lessonId);
    $mode = (string) ($scope['mode'] ?? 'changed');
    $same = $mode !== 'all';
    foreach ($byPart as $part => $file) $same = $same && $file['imported_sha256'] === $x['hashes'][$part];
    if ($same) return ['skipped', 'content identical to the last import', []];

    // A person's edits are never overwritten silently: the lesson and every child record are checked.
    if (empty($scope['force'])) {
        $who = academyLessonEditedByPerson($db, $lessonId, $x['items']);
        if ($who !== null) throw new RuntimeException("revision conflict: {$who}, not by a Drive import; resolve it in the dashboard");
    }
    if ($x['lesson']['blocks'] === []) throw new RuntimeException('the lesson article documents have no text');
    foreach ($x['components'] as $part => $c) {
        foreach ($c['problems'] ?? [] as $p) academyJobLog($db, $jobId, 'warn', "{$lessonId} {$part}: {$p}", $c['fileId'] ?? null);
    }
    foreach ($x['citations'] as $c) academyJobLog($db, $jobId, 'warn', "{$lessonId}: {$c}");

    // The new revision keeps whatever the last draft had that this import does not produce (nothing is lost).
    $lesson = $x['lesson'];
    $previous = academyLatestBody($db, 'lesson', $lessonId);
    $completion = null;
    $force = !empty($scope['force']);
    if (is_array($previous) && !$force && academyRecordOrigin($db, 'lesson', $lessonId) === 'package') {
        // A draft saved from an owner-confirmed MCP package is completed, not replaced.
        [$lesson, $added, $differs] = academyCompleteBody($previous, $lesson);
        $completion = ['mode' => 'complete', 'lessonAdded' => $added, 'lessonKept' => $differs, 'itemsKept' => [], 'itemsKeptDiffer' => []];
    } elseif (is_array($previous)) {
        $lesson = array_replace($previous, $lesson);
    }
    $items = [];
    foreach ($x['items'] as $i) {
        $kind = (string) $i['kind'];
        $id = (string) $i['body']['id'];
        if (!$force && academyRecordOrigin($db, $kind, $id) === 'package') {
            // Existing questions, cards, activities and quizzes from the package are kept exactly; never duplicated.
            $completion ??= ['mode' => 'complete', 'lessonAdded' => [], 'lessonKept' => [], 'itemsKept' => [], 'itemsKeptDiffer' => []];
            $same = academyCanonicalJson(academyLatestBody($db, $kind, $id)) === academyCanonicalJson($i['body']);
            $completion[$same ? 'itemsKept' : 'itemsKeptDiffer'][] = "{$kind} {$id}";
            if (!$same) academyJobLog($db, $jobId, 'warn', "{$lessonId}: kept the existing draft of {$kind} {$id}; Drive differs (a person decides in the dashboard)");
            continue;
        }
        $items[] = $i;
    }
    if ($completion !== null && $completion['lessonKept'] !== []) {
        academyJobLog($db, $jobId, 'warn', "{$lessonId}: kept the existing draft for " . implode(', ', $completion['lessonKept']) . '; Drive differs (a person decides in the dashboard)');
    }
    array_unshift($items, ['kind' => 'lesson', 'body' => $lesson]);
    if ($force) {
        // A forced re-import is the person's explicit decision: it names the revision it replaces.
        $items = array_map(static fn (array $i): array => $i + ['baseRevision' => (int) (academyItem($db, (string) $i['kind'], (string) $i['body']['id'])['revision'] ?? 0)], $items);
    }
    $package = ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'drive ' . $jobId, 'items' => $items];
    $dry = !empty($scope['dryRun']);
    // A confirmed MCP preview must never commit a partial lesson.
    if (!$dry && !empty($scope['requireComplete']) && (!$x['importable'] || $x['skipped'] !== [])) {
        throw new RuntimeException('lesson extraction is incomplete; run a new preview');
    }
    $report = academyImport($db, $package, ACADEMY_IMPORT_ACTOR_PREFIX . $actor, !$dry, !$dry && !empty($scope['requireComplete']));
    $rejected = array_values(array_filter($report['items'], static fn(array $i): bool => $i['outcome'] === 'quarantined'));
    foreach ($rejected as $i) academyJobLog($db, $jobId, 'warn', $lessonId . ' ' . $i['kind'] . ' ' . $i['id'] . ': ' . $i['detail']);
    $skipped = $x['skipped'];
    if (!$dry) {
        $mark = $db->prepare("UPDATE academy_drive_files SET imported_modified = modified_time, imported_sha256 = ?, state = 'unchanged' WHERE file_id = ?");
        $blockedFiles = [];
        foreach ($byPart as $part => $file) if (in_array($part, $skipped, true) || in_array($part, $x['deferred'] ?? [], true)) $blockedFiles[$file['file_id']] = true;
        $marked = [];
        foreach ($byPart as $part => $file) {
            $id = $file['file_id'];
            if ($rejected !== [] || isset($blockedFiles[$id]) || isset($marked[$id])) continue;
            $mark->execute([$x['hashes'][$part], $id]); $marked[$id] = true;
        }
    }
    $counts = ['created' => $report['created'], 'updated' => $report['updated'], 'unchanged' => $report['unchanged'], 'quarantined' => $report['quarantined']];
    $components = array_map(static fn(array $c): array => array_diff_key($c, ['fileId' => 1, 'ids' => 1]), $x['components']);
    $detail = json_encode(['counts' => $counts, 'skippedParts' => $skipped, 'deferredParts' => $x['deferred'] ?? [], 'importable' => $x['importable'] && $rejected === [] && $skipped === [], 'components' => $components, 'rejectedRecords' => $rejected, 'dryRun' => $dry]
        + ($completion === null ? [] : ['completion' => $completion]),
        JSON_UNESCAPED_UNICODE);
    return ['done', (string) $detail, $counts];
}

/** Advances an import job within a lesson/time budget. Safe to call repeatedly. */
function academyDriveImportStep(PDO $db, AcademyDriveClient $drive, string $jobId, int $maxLessons = 5, float $maxSeconds = 20.0, ?callable $sleep = null): array
{
    return academyJobWithLease($db, $jobId, static fn (): array => academyDriveImportStepLeased($db, $drive, $jobId, $maxLessons, $maxSeconds, $sleep));
}

function academyDriveImportStepLeased(PDO $db, AcademyDriveClient $drive, string $jobId, int $maxLessons, float $maxSeconds, ?callable $sleep): array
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
