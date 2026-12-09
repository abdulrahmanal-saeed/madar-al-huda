<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-review.php';
require_once __DIR__ . '/academy-relations.php';
require_once __DIR__ . '/academy-media.php';

/*
 * Read-only reports on how complete the imported Academy is. Nothing here changes data, approves or publishes.
 * "Complete" means every expected component is present as a draft; it says nothing about scholarly correctness,
 * which only the named human reviewers can establish.
 */

const ACADEMY_COMPONENTS = ['article_ar', 'article_en', 'quiz', 'questions', 'flashcards', 'activity', 'evidence'];

function academyLessonPrefix(string $id): ?string
{
    return preg_match('/\A((?:FND|INT|ADV)-[A-Z]{3}-\d{2,3})-/', $id, $m) === 1 ? $m[1] : null;
}

/** Whether a localized value (or any block text) carries text in a language. */
function academyHasLanguage(array $lesson, string $lang): bool
{
    if (trim((string) ($lesson['title'][$lang] ?? '')) !== '') return true;
    foreach ((array) ($lesson['blocks'] ?? []) as $block) {
        if (is_array($block) && is_array($block['text'] ?? null) && trim((string) ($block['text'][$lang] ?? '')) !== '') return true;
    }
    return false;
}

/**
 * Per lesson: which components exist. @return array<string, array{level: string, track: string, status: string, have: array<string, int>,
 *   missing: list<string>, media: array{ready: int, missing: int}, unresolvedLinks: int, blockers: int}>
 */
function academyLessonCompleteness(PDO $db, ?string $level = null): array
{
    $lessons = [];
    $rows = $db->prepare("SELECT id, level, track, status, revision, published_revision FROM academy_items WHERE kind = 'lesson'" . ($level === null ? '' : ' AND level = ?') . ' ORDER BY level, track, sort_order, id');
    $rows->execute($level === null ? [] : [$level]);
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $body = academyLatestBody($db, 'lesson', $r['id']) ?? [];
        $lessons[$r['id']] = ['level' => (string) $r['level'], 'track' => (string) $r['track'], 'status' => (string) $r['status'],
            'pendingChanges' => $r['published_revision'] !== null && (int) $r['revision'] > (int) $r['published_revision'],
            'have' => ['article_ar' => academyHasLanguage($body, 'ar') ? 1 : 0, 'article_en' => academyHasLanguage($body, 'en') ? 1 : 0,
                'quiz' => 0, 'questions' => 0, 'flashcards' => 0, 'activity' => 0, 'evidence' => count((array) ($body['evidence'] ?? []))]];
    }
    $kinds = $db->query("SELECT kind, id FROM academy_items WHERE kind IN ('quiz','question','flashcard','activity')");
    $waitingKey = [];
    foreach ($kinds->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $lesson = academyLessonPrefix($r['id']);
        if ($lesson === null || !isset($lessons[$lesson])) continue;
        $key = ['quiz' => 'quiz', 'question' => 'questions', 'flashcard' => 'flashcards', 'activity' => 'activity'][$r['kind']];
        $lessons[$lesson]['have'][$key]++;
        // An activity the source calls graded but that has no key in the source stays open until the key is added.
        if ($r['kind'] === 'activity' && !empty((academyLatestBody($db, 'activity', $r['id']) ?? [])['declaredType'])) $waitingKey[$lesson] = ($waitingKey[$lesson] ?? 0) + 1;
    }
    $media = [];
    foreach ($db->query('SELECT lesson_id, status, COUNT(*) c FROM academy_media GROUP BY lesson_id, status')->fetchAll(PDO::FETCH_ASSOC) as $m) $media[$m['lesson_id']][$m['status']] = (int) $m['c'];
    $links = [];
    foreach ($db->query("SELECT from_id, COUNT(*) c FROM academy_relationships WHERE status = 'unresolved' GROUP BY from_id")->fetchAll(PDO::FETCH_ASSOC) as $l) $links[$l['from_id']] = (int) $l['c'];
    foreach ($lessons as $id => &$l) {
        $l['missing'] = array_values(array_filter(ACADEMY_COMPONENTS, static fn (string $c): bool => $l['have'][$c] === 0));
        $l['media'] = ['ready' => $media[$id]['ready'] ?? 0, 'missing' => $media[$id]['missing'] ?? 0];
        $l['unresolvedLinks'] = $links[$id] ?? 0;
        $l['activitiesWaitingKey'] = $waitingKey[$id] ?? 0;
        $l['blockers'] = count(academyTechnicalProblems($db, 'lesson', $id));
    }
    return $lessons;
}

/** @return array{total: int, lessons: list<array<string, mixed>>} lessons missing something, optionally one component */
function academyMissingContent(PDO $db, ?string $level, ?string $component, int $limit, int $offset): array
{
    $all = academyLessonCompleteness($db, $level);
    $out = [];
    foreach ($all as $id => $l) {
        $missing = $component === null ? $l['missing'] : array_values(array_intersect($l['missing'], [$component]));
        if ($missing === []) continue;
        $out[] = ['lessonId' => $id, 'level' => $l['level'], 'track' => $l['track'], 'missing' => $missing];
    }
    return ['total' => count($out), 'lessons' => array_slice($out, $offset, $limit)];
}

/** Referential checks across the whole Academy. Lists at most 100 problems and says how many there are. */
function academyValidateRelationships(PDO $db): array
{
    $problems = [];
    $add = static function (string $check, string $id, string $why) use (&$problems): void { $problems[] = ['check' => $check, 'id' => $id, 'problem' => $why]; };
    $exists = [];
    foreach ($db->query('SELECT kind, id FROM academy_items')->fetchAll(PDO::FETCH_ASSOC) as $r) $exists[$r['kind']][$r['id']] = true;
    foreach ($exists['quiz'] ?? [] as $id => $_) {
        $lesson = academyLessonPrefix($id . '-');
        if ($lesson === null || !isset($exists['lesson'][$lesson])) $add('orphan', $id, 'quiz without its lesson');
    }
    foreach (['question' => 'quiz', 'flashcard' => 'lesson', 'activity' => 'lesson'] as $kind => $parentKind) {
        foreach ($exists[$kind] ?? [] as $id => $_) {
            $lesson = academyLessonPrefix($id);
            if ($lesson === null || !isset($exists['lesson'][$lesson])) { $add('orphan', $id, "{$kind} without its lesson"); continue; }
            if ($parentKind === 'quiz' && !isset($exists['quiz'][$lesson . '-QUIZ'])) $add('orphan', $id, 'question without its quiz');
        }
    }
    foreach ($db->query('SELECT id, from_id, target_type, target_ref, status FROM academy_relationships')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (academyKindOf($r['from_id']) === null || !isset($exists[academyKindOf($r['from_id'])][$r['from_id']])) $add('relationship', $r['from_id'], "link {$r['id']} starts at a record that does not exist");
        if (!in_array($r['target_type'], ACADEMY_RELATION_TARGETS, true) || academyRelationRef($r['target_type'], $r['target_ref']) === null) {
            $add('relationship', $r['from_id'], "link {$r['id']} has an invalid target {$r['target_type']} {$r['target_ref']}");
        }
    }
    foreach ($db->query("SELECT id, from_id, target_type, target_ref, status FROM academy_relationships")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (academyRelationTargetExists($db, $r['target_type'], $r['target_ref']) === false) {
            $add('relationship', $r['from_id'], "link {$r['id']} points to {$r['target_type']} {$r['target_ref']}, which does not exist on this server" . ($r['status'] === 'resolved' ? ' (marked resolved)' : ''));
        }
    }
    foreach ($db->query("SELECT id, lesson_id FROM academy_media")->fetchAll(PDO::FETCH_ASSOC) as $m) {
        if (!isset($exists['lesson'][$m['lesson_id']])) $add('media', $m['id'], 'slot for a lesson that does not exist');
    }
    $unresolved = (int) $db->query("SELECT COUNT(*) FROM academy_relationships WHERE status = 'unresolved'")->fetchColumn();
    return ['ok' => $problems === [], 'problemCount' => count($problems), 'problems' => array_slice($problems, 0, 100),
        'unresolvedLinks' => $unresolved, 'note' => 'unresolved links are not errors; a person marks each resolved or rejected in the dashboard'];
}

/** Whole-Academy summary for the owner and for ChatGPT. Never states that anything is approved or publishable. */
function academyReadinessReport(PDO $db): array
{
    $lessons = academyLessonCompleteness($db);
    $levels = [];
    foreach (ACADEMY_LEVELS as $code => $planned) $levels[$code] = ['planned' => $planned, 'imported' => 0, 'notImported' => $planned, 'complete' => 0, 'incomplete' => 0,
        'draft' => 0, 'published' => 0, 'archived' => 0, 'completeDrafts' => 0, 'publishedWithChanges' => 0, 'withBlockers' => 0,
        'missingActivities' => 0, 'missingMedia' => 0, 'unresolvedReferences' => 0];
    $missing = array_fill_keys(ACADEMY_COMPONENTS, 0);
    $lists = ['incomplete' => [], 'completeDrafts' => [], 'publishedWithChanges' => [], 'withBlockers' => [], 'missingActivities' => [], 'activitiesWaitingKey' => [],
        'missingMedia' => [], 'unresolvedReferences' => []];
    foreach ($lessons as $id => $l) {
        if (!isset($levels[$l['level']])) continue;
        $lv = &$levels[$l['level']];
        $lv['imported']++;
        $lv['notImported'] = max(0, $lv['planned'] - $lv['imported']);
        $state = in_array($l['status'], ['published', 'archived'], true) ? $l['status'] : 'draft';
        $lv[$state]++;
        $flags = ['incomplete' => $l['missing'] !== [], 'completeDrafts' => $l['missing'] === [] && $state === 'draft', 'publishedWithChanges' => $l['pendingChanges'],
            'withBlockers' => $l['blockers'] > 0, 'missingActivities' => $l['have']['activity'] === 0, 'activitiesWaitingKey' => $l['activitiesWaitingKey'] > 0,
            'missingMedia' => $l['media']['missing'] > 0, 'unresolvedReferences' => $l['unresolvedLinks'] > 0];
        if ($l['missing'] === []) $lv['complete']++;
        foreach ($flags as $f => $on) {
            if (!$on) continue;
            if (isset($lv[$f])) $lv[$f]++;
            if (count($lists[$f]) < 200) $lists[$f][] = $id;
        }
        unset($lv);
        foreach ($l['missing'] as $c) $missing[$c]++;
    }
    $media = $db->query("SELECT status, COUNT(*) c FROM academy_media GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    $validation = academyValidateRelationships($db);
    $totalImported = array_sum(array_column($levels, 'imported'));
    $next = [];
    if ($totalImported < array_sum(ACADEMY_LEVELS)) $next[] = 'import the remaining lessons from Drive (' . (array_sum(ACADEMY_LEVELS) - $totalImported) . ' of ' . array_sum(ACADEMY_LEVELS) . ' are not in the Academy yet)';
    foreach ($missing as $c => $n) if ($n > 0) $next[] = "{$n} imported lesson(s) have no {$c}";
    if (($media['missing'] ?? 0) > 0) $next[] = ($media['missing']) . ' media slot(s) have no file';
    if ($validation['unresolvedLinks'] > 0) $next[] = $validation['unresolvedLinks'] . ' link(s) wait for a person to resolve them';
    if ($lists['withBlockers'] !== []) $next[] = count($lists['withBlockers']) . ' lesson(s) have technical errors that stop publishing';
    if ($lists['activitiesWaitingKey'] !== []) $next[] = count($lists['activitiesWaitingKey']) . ' lesson(s) have an activity the source calls graded but gives no key for; it stays open until the key is added in the source';
    if ($lists['publishedWithChanges'] !== []) $next[] = count($lists['publishedWithChanges']) . ' published lesson(s) have draft changes the app does not show yet';
    if (!$validation['ok']) $next[] = $validation['problemCount'] . ' referential problem(s); see academy_validate_relationships';
    $next[] = 'The owner can publish selected lesson bundles directly from the dashboard.';
    return ['levels' => $levels, 'missingComponents' => $missing, 'media' => $media + ['ready' => 0, 'missing' => 0],
        'itemsByKind' => academyCounts($db), 'referentialProblems' => $validation['problemCount'], 'unresolvedLinks' => $validation['unresolvedLinks'],
        'unpublishedLessons' => count(array_filter($lessons, static fn (array $l): bool => $l['status'] !== 'published')),
        'lessons' => $lists,
        'nextSteps' => $next,
        'disclaimer' => 'Complete means every expected component exists. It does not mean correct. States are draft, published and archived only; the owner decides what to publish, and publishing is not a scholarly approval.'];
}
