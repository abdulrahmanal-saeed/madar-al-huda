<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';
require_once __DIR__ . '/m1-publish-m4.php';

/*
 * Academy package import. A package is plain JSON:
 *   {"format":"academy-package/1","source":"...","items":[{"kind":"lesson","body":{...},"baseRevision":2?}],
 *    "media":[{"lessonId","language","type"}], "relationships":[{"from","targetType","targetRef"}]}
 * Every item lands as a draft. Bad records are quarantined (reported, not
 * saved) while good ones go in, unless strict mode refuses the whole package.
 * Re-sending a package changes nothing: identical content is "unchanged".
 * A preview runs the real writes and rolls them back.
 */

const ACADEMY_PACKAGE_FORMAT = 'academy-package/1';
const ACADEMY_PACKAGE_MAX_ITEMS = 5000;
const ACADEMY_RELATION_TARGETS = ['quran_verse', 'hadith', 'fiqh_issue', 'adhkar', 'article', 'seerah_episode'];
const ACADEMY_MEDIA_TYPES = ['audio', 'video'];

/** Structural problems of the package envelope itself; empty means readable. */
function academyPackageProblems(mixed $package): array
{
    if (!is_array($package)) return ['package must be a JSON object'];
    if (($package['format'] ?? null) !== ACADEMY_PACKAGE_FORMAT) return ['format must be ' . ACADEMY_PACKAGE_FORMAT];
    $problems = [];
    if (!is_array($package['items'] ?? null)) $problems[] = 'items must be a list';
    elseif (count($package['items']) > ACADEMY_PACKAGE_MAX_ITEMS) $problems[] = 'too many items (max ' . ACADEMY_PACKAGE_MAX_ITEMS . ')';
    foreach (['media', 'relationships'] as $key) {
        if (isset($package[$key]) && !is_array($package[$key])) $problems[] = "{$key} must be a list";
    }
    return $problems;
}

/**
 * @return array{batch: string, packageHash: string, committed: bool, created: int, updated: int, unchanged: int,
 *   quarantined: int, items: list<array>, media: int, relationships: int}
 */
function academyImport(PDO $db, mixed $package, string $actor, bool $commit, bool $strict = false): array
{
    $problems = academyPackageProblems($package);
    if ($problems !== []) throw new InvalidArgumentException(implode('; ', $problems));
    $packageHash = hash('sha256', academyCanonical($package));
    $batch = 'b-' . substr($packageHash, 0, 10) . '-' . bin2hex(random_bytes(3));
    $run = function () use ($db, $package, $actor, $commit, $strict, $packageHash, $batch): array {
        $report = ['batch' => $batch, 'packageHash' => $packageHash, 'committed' => $commit, 'created' => 0, 'updated' => 0,
            'unchanged' => 0, 'quarantined' => 0, 'items' => [], 'media' => 0, 'relationships' => 0];
        $seen = [];
        foreach ($package['items'] as $index => $entry) {
            $kind = is_array($entry) ? (string) ($entry['kind'] ?? '') : '';
            $body = is_array($entry) && is_array($entry['body'] ?? null) ? $entry['body'] : null;
            $id = $body === null ? "#{$index}" : (string) ($body['id'] ?? "#{$index}");
            $outcome = 'quarantined';
            $detail = '';
            try {
                if ($body === null) throw new InvalidArgumentException('entry needs kind and body');
                if (isset($seen[$kind . '|' . $id])) throw new InvalidArgumentException('duplicate id in package');
                $seen[$kind . '|' . $id] = true;
                $item = academyItem($db, $kind, $id);
                $base = $entry['baseRevision'] ?? null;
                if ($base !== null && (!is_int($base) || $base !== (int) ($item['revision'] ?? 0))) {
                    throw new RuntimeException('revision conflict: package is based on ' . json_encode($base) . ', record is at ' . (int) ($item['revision'] ?? 0));
                }
                // A person's edit in the dashboard is never replaced by an automatic import: the import must name that
                // exact revision as its base (a deliberate re-import), otherwise it is reported as a conflict.
                if ($item !== null && $base === null && !str_starts_with($actor, 'user:') && academyLatestActorIsPerson($db, $kind, (string) $item['id'], (int) $item['revision'])) {
                    throw new RuntimeException('conflict: revision ' . $item['revision'] . ' was edited by a person in the dashboard; re-import with baseRevision ' . $item['revision'] . ' to replace it');
                }
                $saved = academyTx($db, fn() => academySave($db, $kind, $body, (int) ($item['revision'] ?? 0), $actor));
                $outcome = !$saved['changed'] ? 'unchanged' : ($saved['created'] ? 'created' : 'updated');
            } catch (InvalidArgumentException | RuntimeException $error) {
                $detail = mb_substr($error->getMessage(), 0, 300);
            }
            $report[$outcome]++;
            $report['items'][] = ['kind' => $kind, 'id' => $id, 'outcome' => $outcome, 'detail' => $detail];
        }
        foreach ((array) ($package['media'] ?? []) as $media) {
            $lesson = (string) ($media['lessonId'] ?? '');
            $language = (string) ($media['language'] ?? '');
            $type = (string) ($media['type'] ?? '');
            if (!academyIdValid('lesson', $lesson) || !in_array($language, ACADEMY_LANGUAGES, true) || !in_array($type, ACADEMY_MEDIA_TYPES, true)) {
                $report['quarantined']++;
                $report['items'][] = ['kind' => 'media', 'id' => $lesson, 'outcome' => 'quarantined', 'detail' => 'invalid media slot'];
                continue;
            }
            $slot = "{$lesson}-" . strtoupper($language) . ($type === 'audio' ? '.mp3' : '.mp4');
            $db->prepare("INSERT OR IGNORE INTO academy_media(id, lesson_id, language, type, status, updated_at) VALUES (?,?,?,?, 'missing', ?)")
                ->execute([$slot, $lesson, $language, $type, time()]);
            $report['media']++;
        }
        foreach ((array) ($package['relationships'] ?? []) as $link) {
            $from = (string) ($link['from'] ?? '');
            $target = (string) ($link['targetType'] ?? '');
            $ref = academyRelationRef($target, (string) ($link['targetRef'] ?? ''));
            if (academyKindOf($from) === null || !in_array($target, ACADEMY_RELATION_TARGETS, true) || $ref === null) {
                $report['quarantined']++;
                $report['items'][] = ['kind' => 'relationship', 'id' => $from, 'outcome' => 'quarantined', 'detail' => 'invalid relationship'];
                continue;
            }
            $db->prepare('INSERT OR IGNORE INTO academy_relationships(from_id, target_type, target_ref, status) VALUES (?,?,?,?)')
                ->execute([$from, $target, $ref, m1AttachmentIsLive($db, $from) ? 'unresolved' : academyRelationInitialStatus($target)]);   // a link of a live lesson waits for the owner
            $report['relationships']++;
        }
        $report['assessmentProblems'] = academyAssessmentPackageProblems($db, $report['items']);
        if ($strict && $report['quarantined'] > 0) {
            throw new InvalidArgumentException('Strict import refused: ' . $report['quarantined'] . ' record(s) were quarantined');
        }
        if ($strict && $report['assessmentProblems'] !== []) {
            throw new InvalidArgumentException('Strict import refused: ' . count($report['assessmentProblems']) . ' assessment reference problem(s): ' . implode('; ', array_slice($report['assessmentProblems'], 0, 3)));
        }
        if ($commit) {
            $db->prepare('INSERT INTO academy_import_batches(id, package_hash, source, actor, created, updated, unchanged, quarantined, at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$batch, $packageHash, mb_substr((string) ($package['source'] ?? ''), 0, 200), $actor,
                    $report['created'], $report['updated'], $report['unchanged'], $report['quarantined'], time()]);
            $row = $db->prepare('INSERT INTO academy_import_items(batch_id, kind, item_id, outcome, detail) VALUES (?,?,?,?,?)');
            foreach ($report['items'] as $item) {
                $row->execute([$batch, $item['kind'], $item['id'], $item['outcome'], $item['detail']]);
            }
        }
        if (!$commit) throw new AcademyRollback($report);
        return $report;
    };
    return academyTx($db, $run);
}

/**
 * Reference problems of the quizzes this import saved (M4-02 / REQ-046), read after the records are written so questions
 * that arrive in the same package count. Specific lines for the owner's report; a strict import refuses on any.
 *
 * @param list<array{kind: string, id: string, outcome: string}> $items the import report's items
 * @return list<string>
 */
function academyAssessmentPackageProblems(PDO $db, array $items): array
{
    $problems = [];
    foreach ($items as $entry) {
        if (($entry['kind'] ?? '') !== 'quiz' || ($entry['outcome'] ?? 'quarantined') === 'quarantined') continue;
        $id = (string) $entry['id'];
        $body = academyLatestBody($db, 'quiz', $id);
        if ($body === null) continue;
        $ids = array_map('strval', (array) ($body['questionIds'] ?? []));
        if ($ids === []) $problems[] = "{$id}: the quiz has no questions";
        if (count($ids) !== count(array_unique($ids))) $problems[] = "{$id}: a question is listed twice";
        foreach ($ids as $qid) {
            if (academyItem($db, 'question', $qid) === null) $problems[] = "{$id}: names a missing question {$qid}";
        }
        if (isset($body['questionCount']) && (int) $body['questionCount'] !== count($ids)) $problems[] = "{$id}: questionCount says " . (int) $body['questionCount'] . ' but ' . count($ids) . ' questions are listed';
        if (isset($body['passMark']) && (!is_int($body['passMark']) || $body['passMark'] < 1 || $body['passMark'] > max(1, count($ids)))) {
            $problems[] = "{$id}: passMark must be a whole number between 1 and " . count($ids);
        }
    }
    return array_values(array_unique($problems));
}

/** Whether [revision] of a record was written by a signed-in person (an owner edit), not by an import. */
function academyLatestActorIsPerson(PDO $db, string $kind, string $id, int $revision): bool
{
    $row = $db->prepare('SELECT actor FROM academy_revisions WHERE kind = ? AND id = ? AND revision = ?');
    $row->execute([$kind, $id, $revision]);
    return str_starts_with((string) $row->fetchColumn(), 'user:');
}

/** Import history, newest first. */
function academyImportHistory(PDO $db, int $limit = 50): array
{
    $rows = $db->prepare('SELECT * FROM academy_import_batches ORDER BY at DESC, rowid DESC LIMIT ?');
    $rows->bindValue(1, max(1, min(200, $limit)), PDO::PARAM_INT);
    $rows->execute();
    return $rows->fetchAll(PDO::FETCH_ASSOC);
}

/** The latest draft of every item as a package: what an import of it would reproduce.
 * With revisions, entries carry baseRevision so a re-import detects edits made since. */
function academyExport(PDO $db, ?string $level = null, bool $withRevisions = false): array
{
    $sql = 'SELECT kind, id FROM academy_items' . ($level === null ? '' : ' WHERE level = ?') . ' ORDER BY kind, level, track, sort_order, id';
    $rows = $db->prepare($sql);
    $rows->execute($level === null ? [] : [$level]);
    $items = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $item = academyItem($db, $row['kind'], $row['id']);
        $entry = ['kind' => $row['kind'], 'body' => academyLatestBody($db, $row['kind'], $row['id'])];
        if ($withRevisions) $entry['baseRevision'] = (int) $item['revision'];
        $items[] = $entry;
    }
    return ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'export', 'items' => $items];
}

/** Binds a commit to the previewed package, actor and outcome; stale when any of them changes. */
function academyImportToken(string $actor, array $report): string
{
    return academyHash(['actor' => $actor, 'package' => $report['packageHash'], 'results' => array_map(
        static fn (array $r): array => [$r['kind'], $r['id'], $r['outcome'], $r['detail']], $report['items'])]);
}
require_once __DIR__ . '/academy-relations.php';
