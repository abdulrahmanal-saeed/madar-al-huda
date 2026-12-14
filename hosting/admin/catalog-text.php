<?php
declare(strict_types=1);

/*
 * Full text for catalog_get_item includeText=true, read from the store that
 * owns each kind of record. Every text comes with where it came from, its
 * version and its licence where the store keeps one. No text is written
 * here: a record whose store holds no text returns null with the reason.
 *
 * Drafts stay private: a draft text is returned only when the caller has a
 * draft grant, and never through list or search.
 */

require_once __DIR__ . '/lessons-model.php';
require_once __DIR__ . '/tafsir-model.php';

/** The catalog id of a store lesson is "<journey>:<session>"; the store id is "lesson:<journey>:<session>". */
function catalogLessonStoreId(string $originalId): ?string
{
    $id = 'lesson:' . $originalId;
    return lessonIsId($id) ? $id : null;
}

/**
 * Journey ids that may hold the store lesson of an engine session. The
 * Tafsir Journey engine id is "quran-tafsir"; the pilot lesson files call it
 * "quran-tafsir-journey". Both are read; neither id is renamed.
 */
const CATALOG_LESSON_JOURNEY_ALIASES = [
    'ramadan_session' => ['ramadan-v2'],
    'tafsir_journey_unit' => ['quran-tafsir', 'quran-tafsir-journey'],
];

/** The published store lessons as catalog records. Drafts are never listed. */
function catalogJourneyLessonRecords(PDO $db, bool $withText): array
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='lesson_versions'")->fetchColumn()) return [];
    $out = [];
    foreach (lessonList($db) as $item) {
        if ($item['publishedVersion'] === null) continue;
        $read = lessonRead($db, $item['lessonId'], 'published');
        if ($read === null) continue;
        $out[] = catalogJourneyLessonRecord($read, $withText);
    }
    return $out;
}

function catalogJourneyLessonRecord(array $read, bool $withText): array
{
    $lesson = $read['lesson'];
    $record = catalogBlankRecord('journey_lesson', $lesson['journeyId'] . ':' . $lesson['sessionId']);
    foreach (['ar', 'en'] as $language) {
        $content = $lesson['content'][$language] ?? null;
        if ($content === null) continue;
        $record['title'][$language] = $content['title'];
        $record['description'][$language] = $content['subtitle'] ?? null;
        $record['availableLanguages'][] = $language;
    }
    $record['learningObjectives'] = array_values(array_merge($lesson['objectives']['ar'] ?? [], $lesson['objectives']['en'] ?? []));
    $record['estimatedReadingDuration'] = $lesson['content']['ar']['readingMinutes'] ?? $lesson['content']['en']['readingMinutes'] ?? null;
    $record['sourceReferences'] = array_values(array_map(static fn (array $s): string => $s['kind'] . ':' . $s['id'], $lesson['sources']));
    $record['contentRevision'] = $read['version'];
    $record['publicationStatus'] = $read['view'] === 'published' ? 'published' : 'draft';
    $record['sourceLocation'] = 'lesson-store';
    $record['parentId'] = match ($lesson['journeyId']) {
        'ramadan-v2' => catalogCanonicalId('ramadan_session', $lesson['sessionId']),
        'quran-tafsir', 'quran-tafsir-journey' => catalogCanonicalId('tafsir_journey_unit', $lesson['sessionId']),
        default => null,
    };
    if ($withText) $record['text'] = array_map(static fn (array $c): string => $c['markup'], $lesson['content']);
    return $record;
}

/** The store lesson behind an engine session, if any: published, or the latest draft for a draft reader. */
function catalogSessionLesson(PDO $db, string $type, string $sessionId, bool $draftAccess): ?array
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='lesson_versions'")->fetchColumn()) return null;
    foreach (CATALOG_LESSON_JOURNEY_ALIASES[$type] ?? [] as $journey) {
        $id = lessonIdFor($journey, $sessionId);
        $read = lessonRead($db, $id, 'published') ?? ($draftAccess ? lessonRead($db, $id, 'draft') : null);
        if ($read !== null) return ['lessonId' => $id] + $read;
    }
    return null;
}

/** Catalog work id ("ar-tafsir-ibn-kathir") to the tafsir books that hold it ("ar-ibn-kathir", "en-ibn-kathir"). */
function catalogTafsirBooksFor(PDO $db, string $work): array
{
    $slug = preg_replace('/^[a-z]{2}-tafsir-/', '', $work);
    $out = [];
    foreach (tafsirBooks($db, true) as $book) {
        $bookSlug = preg_replace('/^[a-z]{2}-/', '', (string) $book['id']);
        if ($bookSlug === $slug || $book['id'] === $work) $out[] = $book;
    }
    return $out;
}

/** Tafsir works the server can actually read: the fixed registry plus every enabled book. */
function catalogTafsirAvailableWorks(PDO $db): array
{
    $works = [];
    foreach (catalogTafsirWorks() as $id => $label) $works[$id] = ['label' => $label, 'books' => array_column(catalogTafsirBooksFor($db, $id), 'id')];
    return $works;
}

/** The text of one verse from the bundled Tanzil Uthmani Mushaf, or null where the server has no copy. */
function catalogQuranText(string $verse): ?string
{
    static $verses = null;
    if ($verses === null) {
        $verses = [];
        $packaged = __DIR__ . '/quran-uthmani.php';
        $raw = is_file($packaged) ? require $packaged : @file_get_contents(dirname(__DIR__, 2) . '/apps/mobile/assets/quran/uthmani.txt');
        if (!is_string($raw)) return null;
        foreach (explode("\n", $raw) as $line) {
            if ($line === '' || $line[0] === '#') continue;
            $parts = explode('|', rtrim($line, "\r"), 3);
            if (count($parts) === 3) $verses[$parts[0] . ':' . $parts[1]] = $parts[2];
        }
        // This text opens each surah's first verse with the basmala; the reader strips it the same way.
        $basmala = $verses['1:1'] ?? null;
        foreach ($verses as $key => $text) {
            if ($basmala !== null && str_ends_with($key, ':1') && $key !== '1:1' && str_starts_with($text, $basmala . ' ')) {
                $verses[$key] = substr($text, strlen($basmala) + 1);
            }
        }
    }
    if (!preg_match('/^(\d{1,3}):(\d{1,3})(?:-(\d{1,3}))?$/D', $verse, $m)) return null;
    $to = isset($m[3]) ? (int) $m[3] : (int) $m[2];
    $lines = [];
    for ($ayah = (int) $m[2]; $ayah <= $to; $ayah++) {
        $text = $verses[$m[1] . ':' . $ayah] ?? null;
        if ($text === null) return null;
        $lines[] = $text;
    }
    return implode(' ', $lines);
}

/** Flatten academy lesson blocks to plain text per language. */
function catalogAcademyBlocksText(array $blocks): array
{
    $out = ['ar' => [], 'en' => []];
    foreach ($blocks as $block) {
        if (!is_array($block)) continue;
        $text = $block['text'] ?? $block['body'] ?? null;
        if (is_string($text) && trim($text) !== '') $out['ar'][] = $text;
        if (is_array($text)) foreach (['ar', 'en'] as $language) {
            if (is_string($text[$language] ?? null) && trim($text[$language]) !== '') $out[$language][] = $text[$language];
        }
    }
    return array_map(static fn (array $lines): ?string => $lines === [] ? null : implode("\n\n", $lines), $out);
}

/**
 * Text for one resolved record.
 *
 * @return array{text: ?array, textSource: ?array, textNote: ?string}
 */
function catalogItemText(PDO $db, array $record, bool $draftAccess): array
{
    $type = $record['contentType'];
    $id = $record['originalId'];
    $none = static fn (string $note): array => ['text' => null, 'textSource' => null, 'textNote' => $note];
    switch ($type) {
        case 'quran_verse':
        case 'quran_verse_range':
            $text = catalogQuranText($id);
            return $text === null ? $none('The server has no packaged Mushaf text for this verse.')
                : ['text' => ['ar' => $text, 'en' => null], 'textSource' => ['store' => 'quran', 'edition' => 'Tanzil Quran Text (Uthmani, Version 1.1)',
                    'licence' => 'Creative Commons Attribution 3.0; verbatim, source must be indicated'], 'textNote' => null];
        case 'tafsir':
            [$work, $surah, $ayah] = explode(':', $id);
            $text = ['ar' => null, 'en' => null];
            $sources = [];
            foreach (catalogTafsirBooksFor($db, $work) as $book) {
                $read = tafsirRead($db, (string) $book['id'], $surah . ':' . $ayah);
                if ($read === null) continue;
                $language = in_array($book['language'] ?? null, ['ar', 'en'], true) ? $book['language'] : 'ar';
                if ($text[$language] !== null) continue;
                $text[$language] = $read['text'];
                $sources[] = ['store' => 'tafsir', 'bookId' => $book['id'], 'language' => $language, 'name' => $read['name'] ?? null,
                    'author' => $read['author'] ?? null, 'version' => $read['version'] ?? null, 'source' => $read['source'] ?? null,
                    'sourceUrl' => $read['source_url'] ?? null, 'licence' => $read['licence'] ?? null,
                    'group' => $read['group'] ?? null, 'from' => $read['from'] ?? null, 'to' => $read['to'] ?? null, 'edited' => $read['edited'] ?? false];
            }
            return $sources === [] ? $none('No enabled tafsir book with a published version holds this verse.')
                : ['text' => $text, 'textSource' => ['books' => $sources], 'textNote' => null];
        case 'prophet_episode':
        case 'seerah_episode':
        case 'library_episode':
            require_once __DIR__ . '/episode-texts.php';
            $number = $record['sequenceOrder'];
            $series = $type === 'prophet_episode' ? explode('/', $id)[0]
                : (is_string($record['parentId'] ?? null) && str_contains($record['parentId'], '/')
                    ? str_replace('/', '-', substr($record['parentId'], strpos($record['parentId'], ':') + 1)) : null);
            if (!is_int($number) || $series === null) return $none('This episode has no number or series the text store can address.');
            try {
                $row = episodeTextGet($db, $series, $number);
            } catch (InvalidArgumentException) {
                $row = null;
            }
            $published = ['ar' => $row['published_ar'] ?? null, 'en' => $row['published_en'] ?? null];
            if ($published['ar'] === null && $published['en'] === null) {
                $hasDraft = ($row['draft_ar'] ?? '') !== '' || ($row['draft_en'] ?? '') !== '';
                return $none($hasDraft ? 'Only a draft text exists; read it with get_episode_text.' : 'No readable text is stored for this episode.');
            }
            return ['text' => catalogBilingual($published), 'textSource' => ['store' => 'episode_texts', 'series' => $series, 'episode' => $number, 'view' => 'published'], 'textNote' => null];
        case 'academy_lesson':
            require_once __DIR__ . '/academy-storage.php';
            $item = academyItem($db, 'lesson', $id);
            $revision = $item['published_revision'] ?? null;
            if ($revision === null && $draftAccess && $item !== null) $revision = $item['revision'];
            if ($revision === null) return $none('The academy lesson has no published revision.');
            $body = academyRevisionBody($db, 'lesson', (string) $item['id'], (int) $revision);
            $text = catalogAcademyBlocksText(is_array($body['blocks'] ?? null) ? $body['blocks'] : []);
            return $text['ar'] === null && $text['en'] === null ? $none('The lesson revision has no text blocks.')
                : ['text' => $text, 'textSource' => ['store' => 'academy', 'revision' => (int) $revision,
                    'view' => (int) $revision === (int) ($item['published_revision'] ?? -1) ? 'published' : 'draft'], 'textNote' => null];
        case 'journey_lesson':
            $lessonId = catalogLessonStoreId($id);
            $read = $lessonId === null ? null : ($record['publicationStatus'] === 'published' ? lessonRead($db, $lessonId, 'published')
                : ($draftAccess ? lessonRead($db, $lessonId, 'draft') : null));
            if ($read === null) return $none('No readable version for this key.');
            return ['text' => array_map(static fn (array $c): string => $c['markup'], $read['lesson']['content']),
                'textSource' => ['store' => 'lesson-store', 'lessonId' => $lessonId, 'version' => $read['version'], 'contentHash' => $read['contentHash'],
                    'view' => $read['view'], 'format' => LESSON_SCHEMA], 'textNote' => null];
        case 'ramadan_session':
        case 'tafsir_journey_unit':
            $lesson = catalogSessionLesson($db, $type, $id, $draftAccess);
            if ($lesson !== null) {
                return ['text' => array_map(static fn (array $c): string => $c['markup'], $lesson['lesson']['content']),
                    'textSource' => ['store' => 'lesson-store', 'lessonId' => $lesson['lessonId'], 'version' => $lesson['version'],
                        'contentHash' => $lesson['contentHash'], 'view' => $lesson['view'], 'format' => LESSON_SCHEMA], 'textNote' => null];
            }
            return ['text' => $record['text'] ?? null, 'textSource' => isset($record['text']) ? ['store' => 'journey-release'] : null,
                'textNote' => isset($record['text']) ? null : 'No composed lesson in the store for this session yet.'];
    }
    return ['text' => $record['text'] ?? null, 'textSource' => null, 'textNote' => isset($record['text']) ? null : 'This kind of record holds no text.'];
}
