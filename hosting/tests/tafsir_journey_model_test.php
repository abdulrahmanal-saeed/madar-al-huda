<?php
declare(strict_types=1);

require __DIR__ . '/../admin/tafsir-journey-model.php';

function checkJourney(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$units = array_values(qtjMushaf()['units']);
$report = qtjCoverage($units);
checkJourney($report['valid'], 'The complete canonical index should pass');
checkJourney($report['coverage'] === [
    'units' => 120, 'juz' => 30, 'surahs' => 114, 'primaryVerses' => 6236,
    'firstVerse' => '1:1', 'lastVerse' => '114:6',
], 'Complete canonical coverage');
checkJourney($units[0]['ranges'] === [
    ['surah' => 1, 'from' => 1, 'to' => 7], ['surah' => 2, 'from' => 1, 'to' => 43],
], 'The pilot crosses a surah boundary');
checkJourney(qtjCoverage(array_slice($units, 0, 4), ['QTJ-001', 'QTJ-002', 'QTJ-003', 'QTJ-004'])
    ['coverage']['primaryVerses'] === 148, 'First juz without non-numbered Basmala');
foreach ([
    ['verseKeys', ['1:0', ...array_slice($units[0]['verseKeys'], 1)]],
    ['verseKeys', ['1:1', ...array_slice($units[0]['verseKeys'], 0, -1)]],
    ['verseKeys', array_slice($units[0]['verseKeys'], 1)],
    ['ranges', [['surah' => 1, 'from' => 1, 'to' => 50]]],
    ['verseRange', '1:1–2:44'],
    ['hizbQuarterNumbers', [1, 3]],
    ['juz', 2],
    ['id', 'QTJ-002'],
] as [$field, $value]) {
    $changed = $units;
    $changed[0][$field] = $value;
    checkJourney(!qtjCoverage($changed)['valid'], "Rejected invalid $field");
}
checkJourney(!qtjCoverage(array_reverse($units))['valid'], 'Reordered units are rejected');
checkJourney(!qtjCoverage(array_slice($units, 1))['valid'], 'Partial package rejected without explicit scope');

foreach (['QTJ-30-DAY' => 30, 'QTJ-60-DAY' => 60, 'QTJ-120-DAY' => 120] as $id => $days) {
    $plan = qtjPlanSchedule($id);
    checkJourney($plan['days'] === $days, "Correct duration for $id");
    checkJourney(array_merge(...array_column($plan['daysSchedule'], 'unitIds')) === array_column($units, 'id'),
        'Schedule preserves unit identity and order');
}
checkJourney(qtjPlanSchedule('QTJ-FLEX')['unitIds'] === array_column($units, 'id'), 'Unscheduled flexible plan');
checkJourney(qtjPlanSchedule('QTJ-FLEX', 7)['days'] === 18, 'Flexible pacing rounds up');
echo "tafsir_journey_model_test passed\n";
