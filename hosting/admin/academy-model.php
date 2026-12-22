<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-activity.php';

/*
 * Academy model: the stable-ID grammar and structural validation.
 * IDs come from the production files and are never renumbered or renamed
 * (docs/academy/ID_GRAMMAR.md). Only the shape is checked here; whether the
 * content is right is a human review (academy-review).
 */

const ACADEMY_LEVELS = ['FND' => 80, 'INT' => 121, 'ADV' => 159];
const ACADEMY_SUBJECTS = ['AQD', 'PUR', 'SAL', 'FST', 'ZAK', 'HAJ', 'ETH', 'QUR', 'HAD', 'USL'];
/** Item kinds kept as immutable revisions. */
const ACADEMY_KINDS = ['lesson', 'quiz', 'question', 'activity', 'flashcard', 'source', 'exam'];
/** The only content states (owner decision 2026-12-08): no review or approval stages. */
const ACADEMY_STATUSES = ['draft', 'published', 'archived'];
/** States written before schema v10; migrated to draft (review stages) or archived (withdrawn), and kept in academy_legacy_statuses. */
const ACADEMY_LEGACY_STATUSES = ['source_verified' => 'draft', 'scholarly_reviewed' => 'draft', 'language_reviewed' => 'draft', 'approved' => 'draft', 'withdrawn' => 'archived'];
const ACADEMY_QUESTION_TYPES = ['multiple_choice', 'true_false', 'scenario', 'matching', 'ordering', 'short_answer'];
const ACADEMY_ELIGIBLE = ['lesson_quiz', 'course_exam', 'final_exam', 'placement', 'review'];
const ACADEMY_LANGUAGES = ['ar', 'en'];

const ACADEMY_ID_PATTERNS = [
    'lesson' => '/^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}$/',
    'quiz' => '/^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}-QUIZ$/',
    'question' => '/^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}-Q\d{2}(?:-T)?$/',
    'evidence' => '/^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}-E\d{2}$/',
    'activity' => '/^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}-A\d{2}$/',
    // Production review cards are -R<nn>; -F<nn> is a legacy alias accepted on input and stored as -R<nn>.
    'flashcard' => '/^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}-[RF]\d{2}$/',
    // Foundation: O01/T/F. Intermediate and Advanced production files use word codes (SUMMARY, mean), local to a question.
    'option' => '/^(O\d{2}|T|F|[A-Za-z]|[A-Za-z][A-Za-z0-9_]{1,31})$/',
    'track_exam' => '/^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-EXAM$/',
    'level_final' => '/^(FND|INT|ADV)-FINAL$/',
    'academy_final' => '/^ACADEMY-FINAL$/',
];

/** The stored form of an id: legacy review-card ids (-F<nn>) become the production form (-R<nn>). */
function academyCanonicalId(string $kind, string $id): string
{
    if ($kind === 'flashcard' && preg_match('/^(.*-\d{2,3})-F(\d{2})$/', $id, $m) === 1) return "{$m[1]}-R{$m[2]}";
    return $id;
}

/** Every spelling an id may already be stored under (canonical first). */
function academyIdAliases(string $kind, string $id): array
{
    $canonical = academyCanonicalId($kind, $id);
    if ($kind === 'flashcard' && preg_match('/^(.*-\d{2,3})-R(\d{2})$/', $canonical, $m) === 1) return [$canonical, "{$m[1]}-F{$m[2]}"];
    return [$canonical];
}

function academyIdValid(string $type, string $id): bool
{
    return isset(ACADEMY_ID_PATTERNS[$type]) && preg_match(ACADEMY_ID_PATTERNS[$type], $id) === 1;
}

/** The kind an item id belongs to, or null when it matches no grammar. */
function academyKindOf(string $id): ?string
{
    foreach (['lesson', 'quiz', 'question', 'activity', 'flashcard'] as $kind) {
        if (academyIdValid($kind, $id)) return $kind;
    }
    if (academyIdValid('track_exam', $id) || academyIdValid('level_final', $id) || academyIdValid('academy_final', $id)) return 'exam';
    return null;
}

/** [level, subject, number] parsed from a lesson-shaped id prefix, or nulls. */
function academyParts(string $id): array
{
    if (preg_match('/^(FND|INT|ADV)(?:-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL))?(?:-(\d{2,3}))?/', $id, $m) !== 1) return [null, null, null];
    return [$m[1], $m[2] ?? null, isset($m[3]) ? (int) $m[3] : null];
}

function academyLocalized(mixed $value, string $field, array &$errors, bool $requireArabic = true): void
{
    if (!is_array($value)) {
        $errors[] = "{$field} must be an object with ar and en";
        return;
    }
    foreach (array_keys($value) as $language) {
        if (!in_array($language, ACADEMY_LANGUAGES, true)) $errors[] = "{$field} has unknown language {$language}";
    }
    foreach (ACADEMY_LANGUAGES as $language) {
        if (isset($value[$language]) && !is_string($value[$language])) $errors[] = "{$field}.{$language} must be text";
    }
    if ($requireArabic && trim((string) ($value['ar'] ?? '')) === '') $errors[] = "{$field}.ar is required";
}

/** Structural problems of a record body; an empty list means it may be saved as a draft. */
function academyValidate(string $kind, array $body): array
{
    $errors = [];
    if (!in_array($kind, ACADEMY_KINDS, true)) return ["unknown kind {$kind}"];
    $id = (string) ($body['id'] ?? '');
    $expect = ['lesson' => ['lesson'], 'quiz' => ['quiz'], 'question' => ['question'], 'activity' => ['activity'],
        'flashcard' => ['flashcard'], 'exam' => ['track_exam', 'level_final', 'academy_final'], 'source' => []];
    if ($kind === 'source') {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $id) !== 1) $errors[] = 'source id must be lowercase letters, digits, dot, dash or underscore';
    } else {
        $ok = false;
        foreach ($expect[$kind] as $type) $ok = $ok || academyIdValid($type, $id);
        if (!$ok) $errors[] = "id \"{$id}\" does not follow the {$kind} id grammar";
    }
    if ($errors !== []) return $errors;

    if ($kind === 'lesson') {
        academyLocalized($body['title'] ?? null, 'title', $errors);
        if (!is_array($body['blocks'] ?? null) || $body['blocks'] === []) $errors[] = 'blocks must be a non-empty list';
        foreach ((array) ($body['blocks'] ?? []) as $index => $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null) || $block['type'] === '') $errors[] = "block {$index} needs a type";
        }
    } elseif ($kind === 'question') {
        $type = $body['type'] ?? '';
        if (!in_array($type, ACADEMY_QUESTION_TYPES, true)) $errors[] = 'unknown question type';
        academyLocalized($body['prompt'] ?? null, 'prompt', $errors);
        foreach ((array) ($body['eligibleFor'] ?? []) as $use) {
            if (!in_array($use, ACADEMY_ELIGIBLE, true)) $errors[] = "unknown eligible_for {$use}";
        }
        if (in_array($type, ['multiple_choice', 'true_false', 'scenario'], true)) {
            $options = $body['options'] ?? null;
            $ids = [];
            if (!is_array($options) || count($options) < 2) {
                $errors[] = 'a choice question needs at least two options';
            } else {
                foreach ($options as $option) {
                    $oid = (string) ($option['id'] ?? '');
                    if (!academyIdValid('option', $oid)) $errors[] = "option id \"{$oid}\" is invalid";
                    if (in_array($oid, $ids, true)) $errors[] = "option id {$oid} repeated";
                    $ids[] = $oid;
                    academyLocalized($option['text'] ?? null, "option {$oid}", $errors);
                }
            }
            $key = $body['answer'] ?? null;
            if (!is_string($key) || !in_array($key, $ids, true)) $errors[] = 'answer must be one of the option ids';
        }
    } elseif ($kind === 'exam') {
        if (!is_int($body['questionCount'] ?? null) || $body['questionCount'] < 1) $errors[] = 'questionCount must be a positive integer';
        if (!is_int($body['passMark'] ?? null) || $body['passMark'] < 1 || ($body['passMark'] > ($body['questionCount'] ?? 0))) $errors[] = 'passMark must be between 1 and questionCount';
        if (isset($body['distribution'])) {
            $sum = 0;
            foreach ((array) $body['distribution'] as $rule) {
                $count = is_array($rule) ? ($rule['count'] ?? null) : null;
                $level = is_array($rule) ? ($rule['level'] ?? null) : null;
                $track = is_array($rule) ? ($rule['track'] ?? null) : null;
                if (!is_int($count) || $count < 1 || ($level === null && $track === null)
                    || ($level !== null && !isset(ACADEMY_LEVELS[$level])) || ($track !== null && !in_array($track, ACADEMY_SUBJECTS, true))) {
                    $errors[] = 'distribution rules need a count and a level and/or track';
                    break;
                }
                $sum += $count;
            }
            if ($errors === [] && $sum !== ($body['questionCount'] ?? 0)) $errors[] = 'distribution counts must add up to questionCount';
        }
    } elseif ($kind === 'source') {
        academyLocalized($body['title'] ?? null, 'title', $errors);
    } elseif ($kind === 'activity') {
        array_push($errors, ...academyValidateActivity($body));
    }
    return $errors;
}

/** Canonical JSON so equal content always hashes equal. */
function academyCanonical(mixed $value): string
{
    $sort = static function (mixed $v) use (&$sort): mixed {
        if (!is_array($v)) return $v;
        if (array_is_list($v)) return array_map($sort, $v);
        ksort($v, SORT_STRING);
        return array_map($sort, $v);
    };
    return json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function academyHash(array $body): string
{
    return hash('sha256', academyCanonical($body));
}

// ---- Optional curriculum units (M4-01). Kept here so the legacy publish paths can refuse them without a circular include.
/** The lesson an academy record id belongs to ("FND-AQD-101-Q01" -> "FND-AQD-101"), or null. */
function academyLessonOfRecord(string $id): ?string
{
    return preg_match('/^((?:FND|INT|ADV)-(?:AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3})(?:-|$)/D', $id, $m) === 1 ? $m[1] : null;
}

/** @return array<string, string> lesson id => unit key, for every unit in an open draft or the published version */
function academyCurriculumReservedLessons(PDO $db): array
{
    if (!academyCurriculumTablesExist($db)) return [];
    $reserved = [];
    foreach ($db->query("SELECT units FROM academy_curriculum_versions WHERE status IN ('draft','published') ORDER BY version")->fetchAll(PDO::FETCH_COLUMN) as $json) {
        foreach ((array) json_decode((string) $json, true) as $unit) {
            foreach ((array) ($unit['lessons'] ?? []) as $lesson) $reserved[(string) $lesson['id']] = (string) $unit['key'];
        }
    }
    return $reserved;
}

function academyCurriculumTablesExist(PDO $db): bool
{
    return (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'academy_curriculum_versions'")->fetchColumn();
}

/** The legacy publish paths call this: a lesson (or any of its records) that belongs to an optional unit is not published the old way. */
function academyAssertNotOptionalUnit(PDO $db, string $id): void
{
    $lesson = academyLessonOfRecord($id);
    if ($lesson === null) return;
    $unit = academyCurriculumReservedLessons($db)[$lesson] ?? null;
    if ($unit !== null) {
        throw new InvalidArgumentException("{$id} belongs to the optional unit {$unit}. It is published only through the curriculum version, so the required path stays unchanged.");
    }
}
