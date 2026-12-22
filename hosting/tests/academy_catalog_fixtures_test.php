<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-catalog.php';

/*
 * M4-10: docs/academy/catalog-fixtures.json, the examples the PHP rules and the app's rules are both held to.
 * php academy_catalog_fixtures_test.php --write   writes the file; without it the file must match what the rules say today.
 */
function cf(string $code, string $tail): string { return 'X-' . $code . '-' . str_pad($tail, 8, '0', STR_PAD_LEFT); }
$t = static fn (string $ar, string $en): array => ['title' => ['ar' => $ar, 'en' => $en], 'description' => ['ar' => '', 'en' => '']];
$lesson = static fn (string $id, string $name, array $more = []): array => $more + ['type' => 'lesson', 'id' => cf('LS', $id)] + $t($name, "Lesson {$id}") + ['minutes' => 5, 'rev' => str_repeat('a', 32), 'completion' => 'read', 'requires' => [], 'quiz' => null, 'media' => []];
$exam = static fn (string $id, string $name, array $more = []): array => $more + ['type' => 'exam', 'id' => cf('EX', $id)] + $t($name, "Exam {$id}") + ['rev' => str_repeat('b', 32), 'questionCount' => 4, 'passMark' => 3, 'required' => true, 'requires' => [], 'maxAttempts' => 0, 'cooldownHours' => 0, 'durationMinutes' => 0];
$box = static fn (string $code, string $id, string $name, array $more): array => $more + ['id' => cf($code, $id)] + $t($name, "{$code} {$id}") + ['requires' => [], 'ordered' => true];
$unitMore = ['optional' => false, 'minLessons' => 0];
$outline = ['schema' => 1, 'minReader' => 1, 'core' => academyCatalogCoreDefault(), 'certificate' => null,
    'attached' => ['FND' => [$box('SB', '9', 'مادة داخل التأسيس', ['requires' => ['FND-AQD'], 'certificate' => false, 'exams' => [], 'units' => [$box('UN', '9', 'وحدة مفتوحة', ['ordered' => false, 'items' => [$lesson('91', 'درس حر أول'), $lesson('92', 'درس حر ثان')]] + $unitMore)]])]],
    'levels' => [$box('LV', '1', 'المستوى الأول', ['certificate' => true, 'exams' => [$exam('5', 'امتحان المستوى')], 'subjects' => [
        $box('SB', '1', 'المادة الأولى', ['certificate' => false, 'exams' => [$exam('4', 'امتحان المادة', ['maxAttempts' => 2, 'cooldownHours' => 24, 'durationMinutes' => 30])], 'units' => [
            $box('UN', '1', 'الوحدة الأولى', ['items' => [$lesson('1', 'الدرس الأول'), $exam('1', 'امتحان وسط الوحدة'), $lesson('2', 'الدرس الثاني', ['completion' => 'quiz', 'quiz' => ['count' => 2, 'passMark' => 1]]), $exam('2', 'تدريب اختياري', ['required' => false]), $lesson('3', 'الدرس الثالث')]] + $unitMore),
            $box('UN', '2', 'وحدة اختيارية', ['optional' => true, 'items' => [$lesson('4', 'درس اختياري')]] + $unitMore),
            $box('UN', '3', 'وحدة يكفي منها درسان', ['minLessons' => 2, 'ordered' => false, 'items' => [$lesson('5', 'درس أ'), $lesson('6', 'درس ب'), $lesson('7', 'درس ج')]] + $unitMore)]]),
        $box('SB', '2', 'المادة الثانية', ['certificate' => false, 'exams' => [], 'units' => [$box('UN', '4', 'وحدة أخيرة', ['items' => [$lesson('8', 'الدرس الأخير', ['requires' => [cf('LS', '4')]])]] + $unitMore)]])]])]];
$ls = static fn (string ...$n): array => array_map(static fn (string $i): string => cf('LS', $i), $n);
$ex = static fn (string ...$n): array => array_map(static fn (string $i): string => cf('EX', $i), $n);
$cases = [];
foreach ([
    'nobody has started' => [],
    'read the first lesson' => ['read' => $ls('1')],
    'passed the exam in the middle' => ['read' => $ls('1'), 'passed' => $ex('1')],
    'reading is not enough where the quiz is asked for' => ['read' => $ls('1', '2'), 'passed' => $ex('1')],
    'passed the quiz; the optional exam holds nothing back' => ['read' => $ls('1'), 'passed' => [...$ex('1'), ...$ls('2')]],
    'the first unit is finished; the optional one does not hold back the third' => ['read' => $ls('1', '3'), 'passed' => [...$ex('1'), ...$ls('2')]],
    'two of three lessons are enough' => ['read' => $ls('1', '3', '5', '7'), 'passed' => [...$ex('1'), ...$ls('2')]],
    'the subject is finished; a condition from another unit still waits' => ['read' => $ls('1', '3', '5', '7'), 'passed' => [...$ex('1', '4'), ...$ls('2')]],
    'the condition is met' => ['read' => $ls('1', '3', '4', '5', '7'), 'passed' => [...$ex('1', '4'), ...$ls('2')]],
    'everything' => ['read' => $ls('1', '3', '4', '5', '6', '7', '8'), 'passed' => [...$ex('1', '4', '5'), ...$ls('2')]],
    'the core subject opens the attached one' => ['core' => ['FND-AQD']],
    'opened before stays open' => ['touched' => $ls('3')],
    'finished before a new version stays finished, and what is new is open' => ['kept' => [cf('LV', '1'), cf('SB', '1'), cf('UN', '1')], 'read' => $ls('1')],
    'ids this version does not have are ignored' => ['read' => ['X-LS-ZZZZZZZZ', 'FND-AQD-01'], 'passed' => ['X-EX-ZZZZZZZZ']],
] as $name => $progress) {
    $progress += ['read' => [], 'passed' => [], 'touched' => [], 'kept' => [], 'core' => []];
    $cases[] = ['name' => $name, 'progress' => $progress, 'expect' => academyCatalogStanding($outline, $progress)];
}
$attempts = [];
foreach ([[0, 0, [], 100], [0, 0, [1, 2, 3], 100], [2, 24, [], 100], [2, 24, [100], 200], [2, 24, [100, 200], 300], [2, 24, [100, 200], 86599], [2, 24, [100, 200], 86600], [2, 24, [100, 200, 86700], 86800], [2, 24, [100, 200, 86700, 86800], 86900], [2, 24, [5000, 100], 90000], [1, 1, [100], -50]] as [$max, $wait, $starts, $now]) {
    $attempts[] = ['maxAttempts' => $max, 'cooldownHours' => $wait, 'starts' => $starts, 'now' => $now, 'expect' => academyCatalogAttempts(['maxAttempts' => $max, 'cooldownHours' => $wait], $starts, $now)];
}
$maps = static function (array $o): array {   // empty maps stay maps
    $o['attached'] = (object) $o['attached'];
    foreach (['levels', 'subjects'] as $m) $o['core'][$m] = (object) $o['core'][$m];
    return $o;
};
if (academyCatalogRuleErrors($outline, ['FND' => ['AQD' => [['id' => 'FND-AQD-01', 'revision' => 1]]]]) !== []) throw new RuntimeException('FAILED: the shared outline is publishable');
$file = __DIR__ . '/../../docs/academy/catalog-fixtures.json';
$json = json_encode(['about' => 'Written by hosting/tests/academy_catalog_fixtures_test.php --write; read by PHP and Dart tests. Synthetic.', 'outline' => $maps($outline),
    'standing' => array_map(static fn (array $c): array => ['expect' => ['status' => (object) $c['expect']['status'], 'blockers' => (object) $c['expect']['blockers'], 'next' => $c['expect']['next']]] + $c, $cases), 'attempts' => $attempts],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
if (in_array('--write', $argv, true)) file_put_contents($file, $json);
if (str_replace("\r\n", "\n", (string) @file_get_contents($file)) !== $json) throw new RuntimeException('FAILED: docs/academy/catalog-fixtures.json is not what the rules say; check the change, then run with --write');
// The expectations that matter, written by hand so a wrong rule cannot approve itself.
$status = static fn (int $case, string $id): string => $cases[$case]['expect']['status'][$id];
foreach ([[0, cf('LS', '1'), 'open'], [0, cf('LS', '2'), 'locked'], [0, cf('SB', '9'), 'locked'], [1, cf('EX', '1'), 'open'], [1, cf('LS', '2'), 'locked'], [2, cf('LS', '2'), 'open'], [3, cf('LS', '2'), 'open'], [4, cf('LS', '3'), 'open'], [4, cf('EX', '2'), 'open'],
    [5, cf('UN', '1'), 'done'], [5, cf('UN', '3'), 'open'], [6, cf('UN', '3'), 'done'], [6, cf('EX', '4'), 'open'], [6, cf('SB', '2'), 'locked'], [7, cf('SB', '1'), 'done'], [7, cf('LS', '8'), 'locked'], [8, cf('LS', '8'), 'open'], [9, cf('LV', '1'), 'done'],
    [10, cf('SB', '9'), 'open'], [10, cf('LS', '92'), 'open'], [11, cf('LS', '3'), 'open'], [11, cf('LS', '2'), 'locked'], [12, cf('LV', '1'), 'done'], [12, cf('LS', '2'), 'open'], [13, cf('LS', '1'), 'open']] as [$case, $id, $want]) {
    if ($status($case, $id) !== $want) throw new RuntimeException("FAILED: {$cases[$case]['name']}: {$id} is {$status($case, $id)}, not {$want}");
}
echo 'academy catalog fixtures: ' . count($cases) . ' learners and ' . count($attempts) . " attempt histories agree\n";
