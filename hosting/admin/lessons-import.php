<?php
declare(strict_types=1);

/*
 * Import one composed lesson folder into the lesson store. The folder is the
 * authoring output (for example a lesson folder on Drive, downloaded): the
 * importer reads it, never rewrites it, and never authors text.
 *
 * Required files:
 *   lesson.json             the lesson in madar.lesson/1 (both languages)
 *   lesson-ar.md            Arabic reading copy
 *   lesson-en.md            English reading copy
 *   composition-record.json how the lesson was composed (private)
 *   sources.json            every source the lesson cites
 *   proposed-relations.json relations proposed while composing (inputs only)
 *   review-report.md        the composer's own review notes
 *   validation-report.json  the validation run
 *
 * Importing the same folder twice changes nothing: the newest version is
 * compared by content hash, so no duplicate lesson or version is made.
 */

require_once __DIR__ . '/lessons-model.php';

const LESSON_FOLDER_FILES = ['lesson.json', 'lesson-ar.md', 'lesson-en.md', 'composition-record.json', 'sources.json',
    'proposed-relations.json', 'review-report.md', 'validation-report.json'];

/** Lines of the markup a reader would see, without directives, markers or emphasis. */
function lessonReadingLines(string $markup): array
{
    $out = [];
    $lines = preg_split('/\R/u', $markup);
    for ($i = 0, $n = count($lines); $i < $n; $i++) {
        $line = trim($lines[$i]);
        if ($line === '' || str_starts_with($line, '::') || preg_match('/^\[\^\d{1,3}\]: /u', $line)) continue;
        $line = preg_replace('/^(@title|@subtitle|##|-|\d+\.)\s+/u', '', $line);
        $line = trim(str_replace('**', '', preg_replace('/\[\^\d{1,3}\]/', '', $line)));
        if ($line !== '') $out[] = $line;
    }
    return $out;
}

/**
 * Read a lesson folder. Returns the raw lesson for lessonNormalize, the
 * problems found, and a digest of every file so a re-import is traceable.
 *
 * @return array{raw: ?array, problems: list<string>, digest: ?string, files: array<string, string>}
 */
function lessonReadFolder(string $dir): array
{
    $problems = [];
    $files = [];
    foreach (LESSON_FOLDER_FILES as $name) {
        $path = rtrim($dir, '/') . '/' . $name;
        if (!is_file($path)) { $problems[] = "missing $name"; continue; }
        $bytes = file_get_contents($path);
        if ($bytes === false) { $problems[] = "unreadable $name"; continue; }
        $files[$name] = $bytes;
    }
    if ($problems !== []) return ['raw' => null, 'problems' => $problems, 'digest' => null, 'files' => []];
    $json = static function (string $name) use ($files, &$problems): ?array {
        $value = json_decode($files[$name], true);
        if (!is_array($value)) { $problems[] = "$name is not valid JSON"; return null; }
        return $value;
    };
    $lesson = $json('lesson.json');
    $composition = $json('composition-record.json');
    $sources = $json('sources.json');
    $json('proposed-relations.json');
    $validation = $json('validation-report.json');
    if ($lesson === null || $composition === null || $sources === null) return ['raw' => null, 'problems' => $problems, 'digest' => null, 'files' => []];
    $id = $lesson['lessonId'] ?? null;
    if (($sources['lessonId'] ?? $id) !== $id) $problems[] = 'sources.json belongs to another lesson';
    if (($composition['lessonId'] ?? null) !== $id) $problems[] = 'composition-record.json belongs to another lesson';
    if (($lesson['compositionRecord'] ?? 'composition-record.json') !== 'composition-record.json') $problems[] = 'lesson.json names another composition record';
    if (is_array($validation) && ($validation['lessonId'] ?? $id) !== $id) $problems[] = 'validation-report.json belongs to another lesson';
    // The reading copies must carry the same words as the markup.
    foreach (LESSON_LANGUAGES as $language) {
        $markup = $lesson['content'][$language]['markup'] ?? null;
        if (!is_string($markup)) continue;
        $copy = str_replace(['**', '«', '»', '﴿', '﴾'], '', preg_replace('/\[\^\d{1,3}\]/', '', $files["lesson-$language.md"]));
        foreach (lessonReadingLines($markup) as $line) {
            $plain = str_replace(['«', '»', '﴿', '﴾'], '', $line);
            if (!str_contains($copy, $plain)) { $problems[] = "lesson-$language.md does not match the lesson text at: " . mb_substr($plain, 0, 60); break; }
        }
    }
    ksort($files);
    $digest = hash('sha256', implode("\n", array_map(static fn (string $n, string $b): string => $n . ':' . hash('sha256', $b), array_keys($files), $files)));
    $raw = $lesson;
    unset($raw['compositionRecord'], $raw['review'], $raw['createdAt'], $raw['version']);
    $raw['composition'] = $composition;
    $raw['sources'] = is_array($sources['sources'] ?? null) ? $sources['sources'] : [];
    $raw['objectives'] = $composition['objective'] ?? null;
    return ['raw' => $raw, 'problems' => $problems, 'digest' => $digest, 'files' => array_map(static fn (string $b): string => hash('sha256', $b), $files)];
}

/**
 * Import one folder into the store. A folder with any problem saves nothing.
 *
 * @return array{status: string, lessonId: ?string, version: ?int, problems: list<string>, digest: ?string}
 */
function lessonImportFolder(PDO $db, string $dir, string $actor, string $changeReason): array
{
    $read = lessonReadFolder($dir);
    if ($read['raw'] === null || $read['problems'] !== []) {
        return ['status' => 'refused', 'lessonId' => $read['raw']['lessonId'] ?? null, 'version' => null, 'problems' => $read['problems'], 'digest' => $read['digest']];
    }
    $check = lessonNormalize($read['raw']);
    if ($check['problems'] !== []) {
        return ['status' => 'refused', 'lessonId' => $read['raw']['lessonId'] ?? null, 'version' => null, 'problems' => $check['problems'], 'digest' => $read['digest']];
    }
    $saved = lessonSaveVersion($db, $check['body'], $changeReason, $actor, $read['digest']);
    return ['status' => $saved['status'], 'lessonId' => $saved['lessonId'], 'version' => $saved['version'], 'problems' => [], 'digest' => $read['digest'],
        'contentHash' => $saved['contentHash']];
}
