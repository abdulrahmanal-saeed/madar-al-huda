<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-import.php';
require_once __DIR__ . '/academy-extract.php';
require_once __DIR__ . '/academy-backup.php';

/*
 * Activity backfill: gives already-imported lessons the activities that were kept only as internal text (the
 * importer's "deferred" activity), using the original lines stored on the lesson (internal.activityRaw) or, when
 * asked, the lesson's documents read again from Drive (read-only). Structured readers first; when they cannot read
 * the activity, the generic open reader keeps it as written and ungraded. Nothing is invented and nothing published.
 *
 * Safety: a dry run first (the real writes rolled back) returns a token; the commit must send it back and is refused
 * when the result would differ. Records go through the package importer, so a record a person edited in the
 * dashboard is a conflict, never overwritten; identical content is "unchanged" (idempotent); new records are drafts;
 * the lesson itself, its publication state and learners' progress are not touched. missingOnly (default) leaves
 * lessons that already have an activity alone.
 */

const ACADEMY_BACKFILL_MAX_LESSONS = 100;

/** Imported lessons in scope, in id order. */
function academyBackfillLessons(PDO $db, array $scope): array
{
    if (!empty($scope['lessons'])) {
        $ids = array_values(array_unique(array_map('strval', (array) $scope['lessons'])));
        foreach ($ids as $id) if (!academyIdValid('lesson', $id)) throw new InvalidArgumentException("Invalid lesson id {$id}");
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("SELECT id FROM academy_items WHERE kind = 'lesson' AND id IN ({$in}) ORDER BY id");
        $stmt->execute($ids);
    } else {
        $prefix = (string) ($scope['prefix'] ?? '');
        if (preg_match('/^(FND|INT|ADV)-(?:[A-Z]{3}-?)?$/', $prefix) !== 1) throw new InvalidArgumentException('Give lessons or a prefix such as ADV- or ADV-AQD-');
        $stmt = $db->prepare("SELECT id FROM academy_items WHERE kind = 'lesson' AND id LIKE ? ORDER BY id");
        $stmt->execute([$prefix . '%']);
    }
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) > ACADEMY_BACKFILL_MAX_LESSONS) throw new InvalidArgumentException('At most ' . ACADEMY_BACKFILL_MAX_LESSONS . ' lessons per call; narrow the prefix');
    return array_map('strval', $ids);
}

/**
 * Reads the activities for one lesson from its stored lines.
 * @return array{state: string, code?: string, reader?: string, activities: list<array>, warnings: list<string>}
 */
function academyBackfillRead(string $lessonId, ?array $raw): array
{
    if (!is_array($raw) || $raw === []) {
        return ['state' => 'no_source', 'code' => 'SOURCE_NOT_FOUND', 'activities' => [], 'warnings' => ['no stored activity lines on the lesson']];
    }
    $lines = array_values(array_filter($raw, static fn ($l): bool => is_array($l) && count($l) >= 2 && is_string($l[1])));
    [$activity, $unparsed, $problems] = academyParseActivity($lines, $lessonId);
    if ($activity !== null && $problems === [] && $unparsed === []) {
        return ['state' => 'read', 'reader' => 'structured', 'activities' => [$activity], 'warnings' => []];
    }
    [$open, $warnings] = axGenericActivities($lines, $lessonId);
    foreach ($problems as $p) array_unshift($warnings, "structured reading stopped ({$p})");
    if ($open === []) return ['state' => 'unreadable', 'code' => 'PARTIAL_EXTRACTION', 'activities' => [], 'warnings' => $warnings];
    return ['state' => 'read', 'reader' => 'generic-open', 'activities' => $open, 'warnings' => $warnings];
}

/**
 * @param array{lessons?: list<string>, prefix?: string, missingOnly?: bool, fromDrive?: bool} $scope
 * @param null|callable(string): array{0: list<array>, 1: list<string>} $driveExtract activities and warnings read from Drive
 * @return array{lessons: list<array>, package: array}
 */
function academyBackfillPlan(PDO $db, array $scope, ?callable $driveExtract = null): array
{
    $missingOnly = ($scope['missingOnly'] ?? true) !== false;
    $rows = [];
    $items = [];
    $has = $db->prepare("SELECT id FROM academy_items WHERE kind = 'activity' AND (parent_id = ? OR id LIKE ?) ORDER BY id");
    foreach (academyBackfillLessons($db, $scope) as $lessonId) {
        $has->execute([$lessonId, $lessonId . '-A%']);
        $existing = $has->fetchAll(PDO::FETCH_COLUMN);
        $row = ['lesson' => $lessonId, 'existing' => $existing];
        if ($missingOnly && $existing !== []) { $rows[] = $row + ['state' => 'has_activity']; continue; }
        $body = academyLatestBody($db, 'lesson', $lessonId) ?? [];
        $raw = $body['internal']['activityRaw'] ?? null;
        $source = 'stored';
        if ((!is_array($raw) || $raw === []) && !empty($scope['fromDrive']) && $driveExtract !== null) {
            // The lesson's documents read again from Drive: the importer's own extraction, activities only.
            [$acts, $warnings] = $driveExtract($lessonId);
            $read = $acts === [] ? ['state' => 'no_source', 'code' => 'SOURCE_NOT_FOUND', 'activities' => [], 'warnings' => $warnings]
                : ['state' => 'read', 'reader' => 'drive-extract', 'activities' => $acts, 'warnings' => $warnings];
            $source = 'drive';
        } else {
            $read = academyBackfillRead($lessonId, is_array($raw) ? $raw : null);
        }
        $row += ['source' => $source] + $read;
        foreach ($read['activities'] as $act) {
            $errors = academyValidate('activity', $act);
            if ($errors !== []) { $row['warnings'][] = $act['id'] . ': ' . implode('; ', $errors); continue; }
            $items[] = ['kind' => 'activity', 'body' => $act];
        }
        $row['activities'] = array_map(static fn (array $a): array => ['id' => $a['id'], 'type' => $a['type'] ?? null,
            'gradingMode' => $a['gradingMode'] ?? (empty($a['key']) ? 'ungraded' : 'automatic'), 'prompts' => count($a['prompts'] ?? []),
            'items' => count($a['items'] ?? []), 'modelAnswer' => isset($a['modelAnswer'])], $read['activities']);
        $rows[] = $row;
    }
    return ['lessons' => $rows, 'package' => ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'activity-backfill', 'items' => $items]];
}

/**
 * Dry run (commit=false) or commit (commit=true, with the dry run's token).
 * @return array{dryRun: bool, lessons: list<array>, created: int, updated: int, unchanged: int, conflicts: int, token?: string}
 */
function academyActivityBackfill(PDO $db, array $scope, string $actor, bool $commit, ?string $token = null, ?callable $driveExtract = null): array
{
    $plan = academyBackfillPlan($db, $scope, $driveExtract);
    $summary = static function (array $report) use ($plan): array {
        $byLesson = [];
        foreach ($report['items'] as $r) $byLesson[preg_replace('/-A\d{2}$/', '', (string) $r['id'])][] = $r;
        $lessons = array_map(static function (array $row) use ($byLesson): array {
            $results = $byLesson[$row['lesson']] ?? [];
            if ($results !== []) $row['results'] = array_map(static fn (array $r): array => array_filter(
                ['id' => $r['id'], 'outcome' => $r['outcome'] === 'quarantined' && str_contains($r['detail'], 'conflict') ? 'conflict' : $r['outcome'],
                    'detail' => $r['detail']], static fn ($v): bool => $v !== ''), $results);
            return $row;
        }, $plan['lessons']);
        $conflicts = count(array_filter($report['items'], static fn (array $r): bool => $r['outcome'] === 'quarantined' && str_contains($r['detail'], 'conflict')));
        return ['lessons' => $lessons, 'created' => $report['created'], 'updated' => $report['updated'], 'unchanged' => $report['unchanged'],
            'conflicts' => $conflicts, 'refused' => $report['quarantined'] - $conflicts];
    };
    if ($plan['package']['items'] === []) return ['dryRun' => !$commit, 'saved' => false, 'published' => false] + $summary(['items' => [], 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'quarantined' => 0]);
    $preview = academyImport($db, $plan['package'], $actor, false);
    $expect = academyImportToken($actor, $preview);
    if (!$commit) return ['dryRun' => true, 'saved' => false, 'published' => false, 'token' => $expect] + $summary($preview);
    if ($token === null || !hash_equals($expect, $token)) throw new InvalidArgumentException('The backfill changed since its dry run (or the token is wrong); run the dry run again');
    // As with an import: a verified snapshot first; if none can be taken nothing is written.
    $backup = academyBackupBeforeImport($db, 'activity-backfill');
    $report = academyImport($db, $plan['package'], $actor, true);
    return ['dryRun' => false, 'saved' => true, 'published' => false, 'batch' => $report['batch'], 'backup' => $backup] + $summary($report);
}
