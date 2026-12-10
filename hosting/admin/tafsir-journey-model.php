<?php
declare(strict_types=1);

const QTJ_TOTAL_UNITS = 120;
const QTJ_TOTAL_VERSES = 6236;
const QTJ_TOTAL_JUZ = 30;
const QTJ_PLAN_TARGETS = ['QTJ-30-DAY' => 4, 'QTJ-60-DAY' => 2, 'QTJ-120-DAY' => 1, 'QTJ-FLEX' => null];

/** The same Tanzil metadata shipped by the reader, packaged by prepare_admin.py. */
function qtjMushaf(): array
{
    static $index;
    if ($index !== null) {
        return $index;
    }
    $packaged = __DIR__ . '/tafsir-journey-metadata.php';
    $xml = is_file($packaged)
        ? require $packaged
        : file_get_contents(dirname(__DIR__, 2) . '/apps/mobile/assets/quran/metadata.xml');
    $metadata = is_string($xml) ? simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET) : false;
    if ($metadata === false) {
        throw new RuntimeException('The bundled Mushaf metadata is unavailable.');
    }

    $verses = $positions = $surahs = [];
    foreach ($metadata->suras->sura as $row) {
        $surah = (int) $row['index'];
        $length = (int) $row['ayas'];
        if ($surah !== count($surahs) + 1 || $length < 1 || (int) $row['start'] !== count($verses)) {
            throw new RuntimeException('Invalid bundled Mushaf surah metadata.');
        }
        $surahs[$surah] = ['ar' => (string) $row['name'], 'en' => (string) $row['tname']];
        for ($ayah = 1; $ayah <= $length; $ayah++) {
            $key = "$surah:$ayah";
            $positions[$key] = count($verses);
            $verses[] = $key;
        }
    }
    if (count($surahs) !== 114 || count($verses) !== QTJ_TOTAL_VERSES) {
        throw new RuntimeException('Unexpected Mushaf numbering.');
    }

    $readStarts = static function (iterable $rows, int $count) use ($positions): array {
        $starts = [];
        $previous = -1;
        foreach ($rows as $row) {
            $key = (string) $row['sura'] . ':' . (string) $row['aya'];
            $offset = $positions[$key] ?? -1;
            if ((int) $row['index'] !== count($starts) + 1 || $offset <= $previous) {
                throw new RuntimeException('Invalid bundled Mushaf partition metadata.');
            }
            $starts[] = $previous = $offset;
        }
        if (count($starts) !== $count || $starts[0] !== 0) {
            throw new RuntimeException('Incorrect Mushaf partition count.');
        }
        return $starts;
    };
    $juzStarts = $readStarts($metadata->juzs->juz, QTJ_TOTAL_JUZ);
    $quarterStarts = $readStarts($metadata->hizbs->quarter, QTJ_TOTAL_UNITS * 2);
    $quarterStarts[] = count($verses);
    $units = [];
    for ($i = 0; $i < QTJ_TOTAL_UNITS; $i++) {
        $juz = intdiv($i, 4) + 1;
        $quarterOffset = $i * 2;
        $from = $quarterStarts[$quarterOffset];
        $until = $quarterStarts[$quarterOffset + 2];
        if ($i % 4 === 0 && $from !== $juzStarts[$juz - 1]) {
            throw new RuntimeException('Mushaf quarter boundaries do not match the juz.');
        }
        $keys = array_slice($verses, $from, $until - $from);
        $ranges = [];
        foreach ($keys as $key) {
            [$surah, $ayah] = array_map('intval', explode(':', $key));
            if (!isset($ranges[$surah])) {
                $ranges[$surah] = ['surah' => $surah, 'from' => $ayah, 'to' => $ayah];
            }
            $ranges[$surah]['to'] = $ayah;
        }
        $id = sprintf('QTJ-%03d', $i + 1);
        $units[$id] = [
            'id' => $id, 'order' => $i + 1, 'juz' => $juz, 'unitInJuz' => $i % 4 + 1,
            'hizbQuarterNumbers' => [$quarterOffset + 1, $quarterOffset + 2],
            'verseRange' => $keys[0] . '–' . $keys[count($keys) - 1],
            'verseKeys' => $keys, 'verseCount' => count($keys), 'ranges' => array_values($ranges),
        ];
    }
    return $index = ['units' => $units, 'surahs' => $surahs];
}

/** Validate the full index or an explicit, ordered subset for isolated previews. */
function qtjCoverage(array $units, ?array $scope = null): array
{
    $canonical = qtjMushaf()['units'];
    $scope ??= array_keys($canonical);
    $errors = [];
    if (!array_is_list($units) || $scope === [] || count($units) !== count($scope)) {
        $errors[] = ['code' => 'UNIT_COUNT', 'expected' => count($scope), 'actual' => count($units)];
    }
    $juz = $surahs = $keys = $ids = [];
    $fields = ['id', 'order', 'juz', 'unitInJuz', 'hizbQuarterNumbers', 'verseRange', 'verseKeys', 'verseCount'];
    foreach ($units as $i => $unit) {
        $id = $scope[$i] ?? null;
        $reference = $id === null ? null : ($canonical[$id] ?? null);
        if ($reference === null || !is_array($unit) || isset($ids[$id])) {
            $errors[] = ['code' => 'UNIT_SCOPE', 'index' => $i];
            continue;
        }
        $ids[$id] = true;
        $mismatched = [];
        foreach ($fields as $field) {
            if (($unit[$field] ?? null) !== $reference[$field]) {
                $mismatched[] = $field;
            }
        }
        if (isset($unit['ranges']) && $unit['ranges'] !== $reference['ranges']) {
            $mismatched[] = 'ranges';
        }
        if ($mismatched !== []) {
            $errors[] = ['code' => 'CANONICAL_MISMATCH', 'unitId' => $id, 'fields' => $mismatched];
            continue;
        }
        $juz[$reference['juz']] = true;
        foreach ($reference['ranges'] as $range) {
            $surahs[$range['surah']] = true;
        }
        foreach ($reference['verseKeys'] as $key) {
            $keys[$key] = true;
        }
    }
    return [
        'valid' => $errors === [],
        'errors' => $errors,
        'coverage' => ['units' => count($ids), 'juz' => count($juz), 'surahs' => count($surahs),
            'primaryVerses' => count($keys), 'firstVerse' => array_key_first($keys), 'lastVerse' => array_key_last($keys)],
    ];
}

/** All schedules are projections of the same ordered unit ids. */
function qtjPlanSchedule(string $id, ?int $flexibleTarget = null): array
{
    if (!array_key_exists($id, QTJ_PLAN_TARGETS)) {
        throw new InvalidArgumentException('Unknown Tafsir Journey plan.');
    }
    $target = QTJ_PLAN_TARGETS[$id] ?? $flexibleTarget;
    $ids = array_keys(qtjMushaf()['units']);
    if ($target === null) {
        return ['id' => $id, 'days' => null, 'unitsPerDay' => null, 'unitIds' => $ids];
    }
    if ($target < 1 || $target > QTJ_TOTAL_UNITS) {
        throw new InvalidArgumentException('Invalid Tafsir Journey daily target.');
    }
    $groups = array_chunk($ids, $target);
    $schedule = [];
    foreach ($groups as $i => $group) {
        $schedule[] = ['day' => $i + 1, 'unitIds' => $group];
    }
    return ['id' => $id, 'days' => count($schedule), 'unitsPerDay' => $target, 'daysSchedule' => $schedule];
}
