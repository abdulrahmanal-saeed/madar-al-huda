<?php
declare(strict_types=1);

/*
 * Inputs for the Forty-hadith tests. By default they are SYNTHETIC: the same shape as the real draft import
 * (ids, numbering 1–42, fields, source versions) with invented placeholder wording, so CI never needs the
 * real religious content. To run the same tests on the real private files, set MADAR_PRIVATE_HADITH_DIR to a
 * folder holding nawawi40.import.json and nawawi40.source.json (kept outside the public repository).
 *
 * @return array{payload: array, source: array, real: bool}
 */
function hadithFortyInputs(): array
{
    $dir = getenv('MADAR_PRIVATE_HADITH_DIR');
    if (is_string($dir) && $dir !== '' && is_file($dir . '/nawawi40.import.json') && is_file($dir . '/nawawi40.source.json')) {
        return ['payload' => json_decode((string) file_get_contents($dir . '/nawawi40.import.json'), true, 64, JSON_THROW_ON_ERROR),
            'source' => json_decode((string) file_get_contents($dir . '/nawawi40.source.json'), true, 64, JSON_THROW_ON_ERROR), 'real' => true];
    }
    // HadeethEnc ids by number: identifiers, not content (see docs/content/hadith/nawawi40/build_payload.py).
    $ids = [66511, 4563, 66512, 66513, 66514, 66515, 66516, 4211, 66517, 66518, 66519, 65255, 66520, 4714, 5437, 4709, 66521, 4302, 66522,
        66523, 66524, 66525, 66526, 4810, 4558, 66527, 66540, 66529, 66530, 66510, 4307, 66531, 66532, 65001, 4706, 4801, 66533, 66534, 4216,
        4704, 66535, 5456];
    $items = [['kind' => 'book', 'operation' => 'upsert', 'record' => ['id' => 'nawawi-40', 'slug' => 'nawawi-40',
        'title' => ['ar' => 'الأربعون النووية', 'en' => "Al-Nawawi's Forty Hadith"], 'author' => ['ar' => 'الإمام النووي', 'en' => 'Imam al-Nawawi'],
        'description' => ['ar' => '', 'en' => ''], 'edition' => 'الترتيب المتداول (42 حديثًا)', 'sortOrder' => 1, 'expectedCount' => 42,
        'visibility' => 'visible']]];
    foreach ($ids as $i => $id) {
        $n = $i + 1;
        $items[] = ['kind' => 'hadith', 'operation' => 'upsert', 'record' => [
            'stableId' => 'hadeethenc:' . $id, 'legacyId' => (string) $id,
            'title' => ['ar' => "عنوان اختبار $n", 'en' => "Placeholder title $n"], 'text' => ['ar' => "نص اختبار رقم $n كلمة$n", 'en' => "Placeholder text $n item$n"],
            'explanation' => ['ar' => "شرح اختبار $n", 'en' => "Placeholder explanation $n"], 'takhrij' => ['ar' => "تخريج اختبار $n", 'en' => "Placeholder takhrij $n"],
            'sources' => ['text' => 'hadeethenc', 'translation' => 'hadeethenc', 'explanation' => 'hadeethenc'],
            'sourceVersion' => 'ar 1.8.0 · en 1.25.0', 'references' => [],
            'gradings' => [['grade' => ['ar' => 'صحيح', 'en' => 'Authentic'], 'sourceId' => 'hadeethenc']],
            'benefits' => [['text' => ['ar' => "فائدة اختبار $n", 'en' => ''], 'sourceId' => 'hadeethenc'], ['text' => ['ar' => '', 'en' => "Placeholder benefit $n"], 'sourceId' => 'hadeethenc']],
            'words' => $n === 1 ? [['word' => 'كلمة', 'meaning' => ['ar' => 'معنى اختبار', 'en' => ''], 'sourceId' => 'hadeethenc']] : [],
            'topics' => [], 'entries' => [['bookId' => 'nawawi-40', 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]];
    }
    $source = ['id' => 'hadeethenc', 'name' => ['ar' => 'مصدر اختبار', 'en' => 'Synthetic source'], 'publisher' => 'Synthetic', 'url' => 'https://example.test',
        'license' => 'synthetic test source', 'version' => 'ar 1.8.0 · en 1.25.0', 'redistribution' => 'allowed', 'modification' => 'forbidden',
        'credit' => ['ar' => 'مصدر اختبار', 'en' => 'Synthetic source'], 'notes' => ''];
    return ['payload' => ['schemaVersion' => 1, 'items' => $items], 'source' => $source, 'real' => false];
}
