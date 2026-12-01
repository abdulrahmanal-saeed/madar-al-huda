<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/* Quran references in a chapter introduction: the verse may not exceed the surah's length. Synthetic data only. */

hcheck(count(HADITH_VERSE_COUNTS) === 114 && array_sum(HADITH_VERSE_COUNTS) === 6236, 'the table is the whole Quran');
$chapter = static fn (array $refs): array => ['id' => 'ch-q', 'bookId' => 'book-q', 'title' => ['ar' => 'باب', 'en' => ''], 'sortOrder' => 1, 'quranRefs' => $refs];
foreach ([[['surah' => 1, 'from' => 1, 'to' => 7]], [['surah' => 2, 'from' => 286]], [['surah' => 114, 'from' => 6]], [['surah' => 9, 'from' => 129, 'to' => 129]]] as $ok) {
    hcheck(hadithValidate('chapter', $chapter($ok)) === [], 'valid: ' . json_encode($ok));
}
foreach ([[['surah' => 1, 'from' => 8]], [['surah' => 1, 'from' => 1, 'to' => 8]], [['surah' => 114, 'from' => 7]], [['surah' => 2, 'from' => 287]],
          [['surah' => 0, 'from' => 1]], [['surah' => 115, 'from' => 1]], [['surah' => 2, 'from' => 10, 'to' => 9]]] as $bad) {
    $errors = hadithValidate('chapter', $chapter($bad));
    hcheck(count($errors) === 1, 'refused: ' . json_encode($bad) . ' -> ' . json_encode($errors));
}
echo "hadith_quran_test passed\n";
