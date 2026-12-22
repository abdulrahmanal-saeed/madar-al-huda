<?php
declare(strict_types=1);

/*
 * Progression rules (M4-02 / REQ-048): prerequisite graphs and what a rule change may never do to a learner.
 *
 * The installed readers compute the required path on the device from the published lessons (academy_path.dart) and
 * keep what a learner already earned: a passing attempt stays passing (the verdict is stored with the attempt), and a
 * track remembered as cleared stays cleared. This file holds only the server-side checks an owner's change must pass.
 */

/**
 * The first prerequisite cycle in a graph, as the list of keys around it (first key repeated at the end), or null.
 * A key that requires itself is a cycle of length one. Keys that are not nodes are ignored here: unknown references
 * are reported by the caller, which knows what the nodes are.
 *
 * @param array<string, list<string>> $graph key => keys it requires
 * @return ?list<string>
 */
function academyPrerequisiteCycle(array $graph): ?array
{
    $state = [];
    $path = [];
    $found = null;
    $visit = static function (string $key) use (&$visit, &$state, &$path, &$found, $graph): void {
        if ($found !== null || ($state[$key] ?? 0) === 2) return;
        if (($state[$key] ?? 0) === 1) {
            $found = array_merge(array_slice($path, (int) array_search($key, $path, true)), [$key]);
            return;
        }
        $state[$key] = 1;
        $path[] = $key;
        foreach ($graph[$key] ?? [] as $need) if (array_key_exists($need, $graph)) $visit((string) $need);
        array_pop($path);
        $state[$key] = 2;
    };
    foreach (array_keys($graph) as $key) $visit((string) $key);
    return $found;
}

/** "a → b → a" for an error message. */
function academyPrerequisiteCycleText(array $cycle): string
{
    return implode(' → ', $cycle);
}

/**
 * What a new pass mark does, for the owner's preview and for the tests: the verdict of every possible score before
 * and after, which scores change, and the facts about learners that a pass-mark change must not touch.
 *
 * @return array{live: ?int, draft: int, total: int, scores: list<array{score:int, live:?bool, draft:bool}>, changed: list<int>, direction: string}
 */
function academyPassMarkEffect(?int $live, int $draft, int $total): array
{
    $scores = [];
    $changed = [];
    for ($score = 0; $score <= $total; $score++) {
        $before = $live === null ? null : $score >= $live;
        $after = $score >= $draft;
        $scores[] = ['score' => $score, 'live' => $before, 'draft' => $after];
        if ($before !== null && $before !== $after) $changed[] = $score;
    }
    $direction = $live === null ? 'new' : ($draft > $live ? 'stricter' : ($draft < $live ? 'easier' : 'same'));
    return ['live' => $live, 'draft' => $draft, 'total' => $total, 'scores' => $scores, 'changed' => $changed, 'direction' => $direction];
}
