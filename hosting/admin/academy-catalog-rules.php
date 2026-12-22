<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-model.php';
require_once __DIR__ . '/academy-progression.php';

/*
 * M4-10: the rules of the new curriculum. Pure functions over a published outline and what a learner did; the app computes
 * the same thing on the device (batch 12), and both are held to the same examples (docs/academy/catalog-fixtures.json).
 *
 * Opening
 *   level     its conditions are met.
 *   subject   its level is open, its conditions are met and, in an ordered level, the subjects before it are complete.
 *   unit      the same inside its subject; an optional unit never holds back the one after it.
 *   lesson    its unit is open, its conditions are met and, in an ordered unit, everything before it is done.
 *   exam      in a unit: the lessons before it (and required exams before it) are done. After the units of a subject or the
 *             subjects of a level: all of the required ones are complete.
 * Finishing
 *   lesson    read, or its short quiz passed, whichever it asks for (passing the quiz always counts).
 *   exam      passed once. A later failure does not take it back.
 *   unit      its lessons (or the smaller number it asks for) and its required exams.
 *   subject, level   every required child and required exam.
 * Keeping
 *   What a learner opened stays open and what they finished stays finished, whatever a later version asks for. New content
 *   appears open to them, never as a lost completion.
 * Core path
 *   The existing levels keep their own computation. The CORE record only chooses between rules, and its defaults are exactly
 *   what installed apps do today.
 */

const ACADEMY_CATALOG_CORE_RULES = [
    'lessonsInOrder' => [true, false], 'tracksInOrder' => [true, false], 'levelsInOrder' => [true, false],
    'trackDone' => ['lessons_or_exam', 'lessons', 'lessons_and_exam'], 'levelDone' => ['tracks', 'tracks_and_final'],
];

function academyCatalogCoreDefault(): array
{
    return ['levels' => [], 'subjects' => [], 'levelOrder' => array_keys(ACADEMY_LEVELS), 'subjectOrder' => ACADEMY_SUBJECTS,
        'rules' => array_map(static fn (array $choices): mixed => $choices[0], ACADEMY_CATALOG_CORE_RULES)];
}

/** A core level (FND) or a core subject inside a level (FND-AQD). */
function academyCatalogCoreRef(string $ref): bool
{
    [$level, $subject] = explode('-', $ref) + [1 => null];
    return isset(ACADEMY_LEVELS[$level]) && ($ref === $level || ($ref === "{$level}-{$subject}" && in_array($subject, ACADEMY_SUBJECTS, true)));
}

/** Names, order, visibility and rules of what exists. Ids cannot be added, removed or changed here. */
function academyCatalogCoreBody(array $in): array
{
    $overlay = static function (mixed $given, array $codes, string $label): array {
        $out = [];
        foreach ($codes as $code) {
            $row = is_array($given) && is_array($given[$code] ?? null) ? $given[$code] : [];
            $title = academyCatalogPair($row['title'] ?? null, "{$label} {$code}", 160, false, false);
            if (($title['ar'] === '') !== ($title['en'] === '')) throw new InvalidArgumentException("{$label} {$code}: اكتب الاسم باللغتين أو اتركه كما هو.");
            $description = academyCatalogPair($row['description'] ?? null, "وصف {$label} {$code}", 1200, false, false, true);
            $entry = ($title['ar'] === '' ? [] : ['title' => $title]) + ($description === ['ar' => '', 'en' => ''] ? [] : ['description' => $description])
                + (in_array($row['hidden'] ?? false, [true, '1'], true) ? ['hidden' => true] : []);
            if ($entry !== []) $out[$code] = $entry;
        }
        return $out;
    };
    $order = static function (mixed $given, array $codes, string $label): array {
        if (!is_array($given) || $given === []) return $codes;
        $given = array_values($given);
        $sorted = $given;
        $want = $codes;
        sort($sorted);
        sort($want);
        if ($sorted !== $want) throw new InvalidArgumentException("ترتيب {$label}: يجب أن يضم كل الموجود مرة واحدة.");
        return $given;
    };
    $rules = [];
    foreach (ACADEMY_CATALOG_CORE_RULES as $name => $choices) {
        $value = $in['rules'][$name] ?? $choices[0];
        if (is_bool($choices[0]) && is_string($value)) $value = ['1' => true, '0' => false][$value] ?? null;
        if (!in_array($value, $choices, true)) throw new InvalidArgumentException("قاعدة {$name}: قيمة غير معروفة.");
        $rules[$name] = $value;
    }
    $levels = $overlay($in['levels'] ?? null, array_keys(ACADEMY_LEVELS), 'المستوى');
    if (count(array_filter((array) $levels, static fn (array $l): bool => isset($l['hidden']))) === count(ACADEMY_LEVELS)) throw new InvalidArgumentException('لا يمكن إخفاء كل المستويات.');
    return ['levels' => $levels, 'subjects' => $overlay($in['subjects'] ?? null, ACADEMY_SUBJECTS, 'المادة'), 'levelOrder' => $order($in['levelOrder'] ?? null, array_keys(ACADEMY_LEVELS), 'المستويات'),
        'subjectOrder' => $order($in['subjectOrder'] ?? null, ACADEMY_SUBJECTS, 'المواد'), 'rules' => $rules];
}

/** Every node of an outline by id: the node itself plus its kind, parent and readable path. Core parents are level codes. */
function academyCatalogNodes(array $outline): array
{
    $out = [];
    $add = static function (array $node, string $kind, string $parent, string $path) use (&$add, &$out): void {
        $path = ($path === '' ? '' : $path . ' ← ') . $node['title']['ar'];
        $out[$node['id']] = $node + ['kind' => $kind, 'parent' => $parent, 'path' => $path];
        foreach ($node['subjects'] ?? [] as $child) $add($child, 'subject', $node['id'], $path);
        foreach ($node['units'] ?? [] as $child) $add($child, 'unit', $node['id'], $path);
        foreach ($node['items'] ?? [] as $child) $add($child, $child['type'], $node['id'], $path);
        foreach ($node['exams'] ?? [] as $child) $add($child, 'exam', $node['id'], $path);
    };
    foreach ((array) ($outline['attached'] ?? []) as $code => $subjects) foreach ($subjects as $subject) $add($subject, 'subject', (string) $code, (string) $code);
    foreach ($outline['levels'] ?? [] as $level) $add($level, 'level', '', '');
    return $out;
}

/** What has to be finished before [$id] opens, beyond its parent being open. Derived from its place and its conditions. */
function academyCatalogNeeds(array $nodes, array $outline, string $id): array
{
    $node = $nodes[$id];
    $needs = $node['requires'] ?? [];
    $parent = $nodes[$node['parent']] ?? null;
    if ($node['kind'] === 'lesson' || ($node['kind'] === 'exam' && ($parent['kind'] ?? '') === 'unit')) {
        foreach ($parent['items'] as $before) {
            if ($before['id'] === $id) break;
            if ($node['kind'] === 'lesson' && !$parent['ordered']) break;
            if ($before['type'] === 'lesson' || $before['required']) $needs[] = $before['id'];
        }
    } elseif ($node['kind'] === 'exam') {
        foreach ($parent['units'] ?? $parent['subjects'] ?? [] as $child) if (!($child['optional'] ?? false)) $needs[] = $child['id'];
    } elseif ($parent !== null && $parent['ordered']) {
        foreach ($parent['units'] ?? $parent['subjects'] ?? [] as $before) {
            if ($before['id'] === $id) break;
            if (!($before['optional'] ?? false)) $needs[] = $before['id'];
        }
    }
    return array_values(array_unique($needs));
}

/** What a container needs to be complete. */
function academyCatalogParts(array $node): array
{
    $parts = [];
    foreach ([...($node['subjects'] ?? []), ...($node['units'] ?? [])] as $child) if (!($child['optional'] ?? false)) $parts[] = $child['id'];
    foreach ([...($node['items'] ?? []), ...($node['exams'] ?? [])] as $child) if ($child['type'] === 'lesson' || $child['required']) $parts[] = $child['id'];
    return $parts;
}

/** Why an outline could not work: missing references, circles and conditions nobody could meet. [$core] = published core lessons. */
function academyCatalogRuleErrors(array $outline, array $core): array
{
    $nodes = academyCatalogNodes($outline);
    $errors = [];
    $label = static fn (string $id): string => isset($nodes[$id]) ? ACADEMY_CATALOG_KINDS[$nodes[$id]['kind']] . ' «' . $nodes[$id]['title']['ar'] . '»' : $id;
    $graph = [];
    foreach ($nodes as $id => $node) {
        foreach ($node['requires'] ?? [] as $ref) {
            if (isset($nodes[$ref])) continue;
            if (academyCatalogCoreRef($ref)) {
                [$level, $track] = explode('-', $ref) + [1 => null];
                if (isset($outline['core']['levels'][$level]['hidden']) || ($track !== null && isset($outline['core']['subjects'][$track]['hidden']))) $errors[] = $label($id) . ": يشترط {$ref} وهو مخفي في المسار الأساسي.";
                elseif (($track === null ? ($core[$level] ?? []) : ($core[$level][$track] ?? [])) === []) $errors[] = $label($id) . ": يشترط {$ref} وليس فيه دروس منشورة، فلن يُفتح أبدًا.";
            } else {
                $errors[] = $label($id) . ": يشترط {$ref} وهو غير موجود في هذه النسخة.";
            }
        }
        // open:X waits for its parent and its needs; done:X waits for itself to open and for its parts.
        $graph["open:{$id}"] = array_map(static fn (string $n): string => "done:{$n}", array_values(array_filter(academyCatalogNeeds($nodes, $outline, $id), static fn (string $n): bool => isset($nodes[$n]))));
        if (isset($nodes[$node['parent']])) $graph["open:{$id}"][] = 'open:' . $node['parent'];
        $graph["done:{$id}"] = ["open:{$id}", ...array_map(static fn (string $n): string => "done:{$n}", academyCatalogParts($node))];
    }
    $cycle = academyPrerequisiteCycle($graph);
    if ($cycle !== null) {
        $ids = [];
        foreach ($cycle as $step) if (end($ids) !== ($id = substr($step, 5))) $ids[] = $id;
        $errors[] = 'شرط مستحيل، كل عنصر ينتظر الآخر: ' . implode(' ← ', array_map($label, $ids)) . '.';
    }
    return $errors;
}

/**
 * Where a learner stands. [$progress]: read (lesson ids), passed (exam ids, and lesson ids whose quiz was passed), touched
 * (anything opened before), kept (containers finished before), core (core levels and level-subject codes finished).
 * @return array{status: array<string, string>, blockers: array<string, list<string>>, next: ?string}  status: locked | open | done
 */
function academyCatalogStanding(array $outline, array $progress): array
{
    $nodes = academyCatalogNodes($outline);
    $set = static fn (string $k): array => array_fill_keys($progress[$k] ?? [], true);
    [$read, $passed, $touched, $kept, $coreDone] = [$set('read'), $set('passed'), $set('touched'), $set('kept'), $set('core')];
    $done = [];
    $isDone = static function (string $id) use (&$isDone, &$done, $nodes, $read, $passed, $kept, $coreDone): bool {
        if (isset($done[$id])) return $done[$id];
        $node = $nodes[$id] ?? null;
        if ($node === null) return $done[$id] = isset($coreDone[$id]);
        if (isset($kept[$id]) || isset($passed[$id])) return $done[$id] = true;
        if ($node['kind'] === 'lesson') return $done[$id] = $node['completion'] === 'read' && isset($read[$id]);
        if ($node['kind'] === 'exam') return $done[$id] = false;
        $parts = academyCatalogParts($node);
        $least = $node['kind'] === 'unit' ? $node['minLessons'] : 0;
        $lessons = $least > 0 ? array_filter($parts, static fn (string $p): bool => $nodes[$p]['kind'] === 'lesson') : [];
        if ($least > 0) {
            if (count(array_filter($lessons, $isDone)) < $least) return $done[$id] = false;
            $parts = array_diff($parts, $lessons);
        }
        foreach ($parts as $part) if (!$isDone($part)) return $done[$id] = false;
        return $done[$id] = $parts !== [] || $lessons !== [];
    };
    // Anything reached keeps itself and everything around it open.
    $reached = [];
    foreach (array_keys($read + $passed + $touched + $kept) as $id) for ($at = (string) $id; isset($nodes[$at]); $at = $nodes[$at]['parent']) $reached[$at] = true;
    $status = $blockers = [];
    $next = null;
    foreach ($nodes as $id => $node) {   // parents come before their children
        $needs = array_values(array_filter(academyCatalogNeeds($nodes, $outline, $id), static fn (string $n): bool => !$isDone($n)));
        $parentOpen = !isset($nodes[$node['parent']]) || $status[$node['parent']] !== 'locked';
        $open = isset($reached[$id]) || ($parentOpen && ($needs === [] || (isset($nodes[$node['parent']]) && $isDone($node['parent']))));
        $status[$id] = $isDone($id) ? 'done' : ($open ? 'open' : 'locked');
        if ($status[$id] === 'locked') $blockers[$id] = $parentOpen ? $needs : [$node['parent']];
        if ($next === null && $status[$id] === 'open' && ($node['kind'] === 'lesson' || ($node['kind'] === 'exam' && $node['required']))) $next = $id;
    }
    return ['status' => $status, 'blockers' => $blockers, 'next' => $next];
}

/**
 * Whether an exam may be taken now. [$attempts]: the start times (seconds) of this learner's attempts since the last pass,
 * oldest first. After maxAttempts the learner waits cooldownHours and the count starts again, so nobody is locked out for good.
 * A clock set back does not shorten the wait. The learner has no account: the count lives on the device, and a new device or
 * erased data starts it again. That limit is stated, not hidden.
 */
function academyCatalogAttempts(array $exam, array $attempts, int $now): array
{
    $max = (int) $exam['maxAttempts'];
    if ($max === 0) return ['allowed' => true, 'left' => null, 'retryAt' => null];
    $wait = (int) $exam['cooldownHours'] * 3600;
    $used = 0;
    $last = 0;
    foreach ($attempts as $at) {
        if ($used >= $max) $used = 0;   // it was started, so the wait before it was over
        $used++;
        $last = max($last, (int) $at);
    }
    if ($used < $max) return ['allowed' => true, 'left' => $max - $used, 'retryAt' => null];
    return $now >= $last + $wait ? ['allowed' => true, 'left' => $max, 'retryAt' => null] : ['allowed' => false, 'left' => 0, 'retryAt' => $last + $wait];
}

/**
 * Three invented learners, before and after a change: one who has not started, one half way through what is live, and one who
 * finished all of it. [lost] names anything they had reached that would close or stop counting; it must be empty.
 */
function academyCatalogLearners(?array $live, array $next): array
{
    $before = $live ?? ['attached' => [], 'levels' => []];
    $old = academyCatalogNodes($before);
    $steps = array_keys(array_filter($old, static fn (array $n): bool => in_array($n['kind'], ['lesson', 'exam'], true)));
    $all = [...array_keys(ACADEMY_LEVELS)];
    foreach (array_keys(ACADEMY_LEVELS) as $level) foreach (ACADEMY_SUBJECTS as $track) $all[] = "{$level}-{$track}";
    $new = academyCatalogNodes($next);
    $out = [];
    foreach (['جديد' => 0, 'متقدم' => intdiv(count($steps) + 1, 2), 'متخرج' => count($steps)] as $who => $n) {
        $did = array_slice($steps, 0, $n);
        $progress = ['read' => $did, 'passed' => $did, 'touched' => $did, 'kept' => [], 'core' => $who === 'جديد' ? [] : $all];
        $was = academyCatalogStanding($before, $progress);
        $progress['kept'] = array_keys(array_filter($was['status'], static fn (string $s, string $id): bool => $s === 'done' && !in_array($old[$id]['kind'], ['lesson', 'exam'], true), ARRAY_FILTER_USE_BOTH));
        $will = academyCatalogStanding($next, $progress);
        $lost = [];
        foreach ($was['status'] as $id => $status) {
            if (!isset($will['status'][$id]) || !(in_array($id, $did, true) || $status === 'done')) continue;
            if ($will['status'][$id] !== $status) $lost[] = $old[$id]['title']['ar'];
        }
        $count = static fn (array $s): array => array_count_values($s['status']) + ['done' => 0, 'open' => 0, 'locked' => 0];
        $out[$who] = ['before' => $count($was), 'after' => $count($will), 'next' => $will['next'] === null ? null : $new[$will['next']]['path'], 'lost' => $lost,
            'gone' => count(array_diff(array_keys($old), array_keys($new)))];
    }
    return $out;
}

/** "مستوى 1، مادة 1، وحدة 3، درس 30، امتحان 5" */
function academyCatalogCountText(array $outline): string
{
    $n = array_count_values(array_column(academyCatalogNodes($outline), 'kind'));
    $out = [];
    foreach (['level', 'subject', 'unit', 'lesson', 'exam'] as $kind) if (isset($n[$kind])) $out[] = ACADEMY_CATALOG_KINDS[$kind] . ' ' . $n[$kind];
    return $out === [] ? 'أسماء وقواعد المسار الأساسي فقط' : implode('، ', $out);
}
