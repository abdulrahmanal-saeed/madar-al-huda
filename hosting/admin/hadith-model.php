<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-editorial.php';

require_once __DIR__ . '/hadith-quran.php';
require_once __DIR__ . '/hisn-ids.php';
require_once __DIR__ . '/hadith-relationship.php';

/*
 * Hadith encyclopedia: the canonical records, their validation and the
 * publication gates. Nothing here invents content: a missing field stays
 * empty, and an imported field keeps its source's wording.
 * See docs/hadith/DATA_SCHEMA.md and docs/hadith/REVIEW_POLICY.md.
 */

const HADITH_KINDS = ['hadith', 'book', 'chapter', 'topic', 'source', 'relationship'];
/** Kinds that go through review and publication. Sources hold licence facts. */
const HADITH_REVIEWED_KINDS = ['hadith', 'book', 'chapter', 'topic', 'relationship'];
const HADITH_STATUSES = ['draft', 'pending_review', 'approved', 'published', 'rejected', 'archived'];
const HADITH_REDISTRIBUTION = ['allowed', 'restricted', 'unknown'];
const HADITH_MODIFICATION = ['allowed', 'forbidden', 'unknown'];
const HADITH_MAX_TEXT = 200000;

function hadithJson(mixed $value, bool $pretty = false): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | ($pretty ? JSON_PRETTY_PRINT : 0));
}

/** Keys sorted recursively so equal content always hashes the same. */
function hadithCanonical(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    if (array_is_list($value)) return array_map('hadithCanonical', $value);
    ksort($value, SORT_STRING);
    return array_map('hadithCanonical', $value);
}

function hadithHash(mixed $value): string
{
    return hash('sha256', hadithJson(hadithCanonical($value)));
}

function hadithId(mixed $value): bool
{
    return is_string($value) && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $value) === 1;
}

/** `namespace:id`, e.g. `hadeethenc:4` or `mh:nawawi-1`. */
function hadithStableId(mixed $value): bool
{
    return is_string($value) && preg_match('/^[a-z][a-z0-9]{1,15}:[A-Za-z0-9_.-]{1,64}$/D', $value) === 1;
}

function hadithItemId(string $kind, array $body): ?string
{
    $id = $kind === 'hadith' ? ($body['stableId'] ?? null) : ($body['id'] ?? null);
    return is_string($id) ? $id : null;
}

function hadithIdValid(string $kind, mixed $id): bool
{
    return $kind === 'hadith' ? hadithStableId($id) : hadithId($id);
}

/** A `{ar, en}` object whose values are strings. */
function hadithBilingualError(mixed $value, string $path, bool $required = false): ?string
{
    if ($value === null || $value === []) return $required ? $path . ': Arabic or English text required' : null;
    if (!is_array($value) || array_is_list($value) || array_diff(array_keys($value), ['ar', 'en']) !== []) {
        return $path . ': expected {ar, en}';
    }
    $any = false;
    foreach (['ar', 'en'] as $language) {
        $text = $value[$language] ?? '';
        if (!is_string($text) || mb_strlen($text) > HADITH_MAX_TEXT) return $path . '.' . $language . ': text';
        $any = $any || trim($text) !== '';
    }
    return $required && !$any ? $path . ': Arabic or English text required' : null;
}

function hadithText(mixed $value, string $language): string
{
    return is_array($value) && is_string($value[$language] ?? null) ? trim($value[$language]) : '';
}

/** Every key must be in [$allowed]; returns an error for the first stray key. */
function hadithKeysError(array $body, array $allowed, string $path): ?string
{
    $extra = array_diff(array_keys($body), $allowed);
    return $extra === [] ? null : $path . ': unknown field "' . (string) reset($extra) . '"';
}

/** Structural errors for a record. An empty list means it can be saved as a draft. */
function hadithValidate(string $kind, array $body): array
{
    $errors = [];
    $add = static function (?string $error) use (&$errors): void {
        if ($error !== null) $errors[] = $error;
    };
    $string = static function (mixed $value, string $path, int $max = 2048) use ($add): void {
        if ($value !== null && (!is_string($value) || mb_strlen($value) > $max)) $add($path . ': text');
    };
    $int = static function (mixed $value, string $path) use ($add): void {
        if ($value !== null && (!is_int($value) || $value < 0 || $value > 1000000)) $add($path . ': non-negative integer');
    };
    $id = hadithItemId($kind, $body);
    if ($id === null || !hadithIdValid($kind, $id)) {
        return [($kind === 'hadith' ? 'stableId' : 'id') . ': invalid or missing'];
    }
    switch ($kind) {
        case 'source':
            $add(hadithKeysError($body, ['id', 'name', 'publisher', 'url', 'license', 'version', 'redistribution',
                'modification', 'credit', 'notes'], 'source'));
            $add(hadithBilingualError($body['name'] ?? null, 'name', true));
            $add(hadithBilingualError($body['credit'] ?? null, 'credit'));
            foreach (['publisher', 'url', 'license', 'version', 'notes'] as $key) $string($body[$key] ?? null, $key);
            if (($body['url'] ?? '') !== '' && !hadithHttpsUrl($body['url'])) $errors[] = 'url: https required';
            if (!in_array($body['redistribution'] ?? 'unknown', HADITH_REDISTRIBUTION, true)) $errors[] = 'redistribution: invalid';
            if (!in_array($body['modification'] ?? 'unknown', HADITH_MODIFICATION, true)) $errors[] = 'modification: invalid';
            break;
        case 'book':
            $add(hadithKeysError($body, ['id', 'slug', 'title', 'author', 'description', 'edition', 'coverUrl',
                'sortOrder', 'expectedCount', 'visibility'], 'book'));
            $add(hadithBilingualError($body['title'] ?? null, 'title', true));
            $add(hadithBilingualError($body['author'] ?? null, 'author'));
            $add(hadithBilingualError($body['description'] ?? null, 'description'));
            foreach (['slug', 'edition'] as $key) $string($body[$key] ?? null, $key, 200);
            $int($body['sortOrder'] ?? null, 'sortOrder');
            $int($body['expectedCount'] ?? null, 'expectedCount');
            if (($body['coverUrl'] ?? '') !== '' && !hadithHttpsUrl($body['coverUrl'])) $errors[] = 'coverUrl: https required';
            if (!in_array($body['visibility'] ?? 'visible', ['visible', 'hidden'], true)) $errors[] = 'visibility: invalid';
            break;
        case 'chapter':
            $add(hadithKeysError($body, ['id', 'bookId', 'parentId', 'title', 'description', 'intro', 'sortOrder', 'quranRefs'], 'chapter'));
            if (!hadithId($body['bookId'] ?? null)) $errors[] = 'bookId: invalid or missing';
            if (($body['parentId'] ?? null) !== null && !hadithId($body['parentId'])) $errors[] = 'parentId: invalid';
            $add(hadithBilingualError($body['title'] ?? null, 'title', true));
            $add(hadithBilingualError($body['description'] ?? null, 'description'));
            $add(hadithBilingualError($body['intro'] ?? null, 'intro'));
            $int($body['sortOrder'] ?? null, 'sortOrder');
            // Verses a chapter's introduction refers to: [{surah 1–114, from, to}].
            if (isset($body['quranRefs'])) {
                if (!is_array($body['quranRefs']) || !array_is_list($body['quranRefs']) || count($body['quranRefs']) > 50) {
                    $errors[] = 'quranRefs: a list of at most 50 verse ranges';
                } else {
                    foreach ($body['quranRefs'] as $i => $ref) {
                        $ok = is_array($ref) && array_diff(array_keys($ref), ['surah', 'from', 'to']) === [] && is_int($ref['surah'] ?? null)
                            && is_int($ref['from'] ?? null) && ($ref['surah'] >= 1 && $ref['surah'] <= 114) && $ref['from'] >= 1
                            && (!isset($ref['to']) || (is_int($ref['to']) && $ref['to'] >= $ref['from']));
                        if (!$ok) $errors[] = 'quranRefs[' . $i . ']: {surah 1–114, from, to} with whole numbers';
                        elseif (($ref['to'] ?? $ref['from']) > hadithVerseCount($ref['surah'])) {
                            $errors[] = 'quranRefs[' . $i . ']: surah ' . $ref['surah'] . ' has ' . hadithVerseCount($ref['surah']) . ' verses, not ' . ($ref['to'] ?? $ref['from']);
                        }
                    }
                }
            }
            break;
        case 'topic':
            $add(hadithKeysError($body, ['id', 'parentId', 'title', 'sortOrder'], 'topic'));
            if (($body['parentId'] ?? null) !== null && !hadithId($body['parentId'])) $errors[] = 'parentId: invalid';
            $add(hadithBilingualError($body['title'] ?? null, 'title', true));
            $int($body['sortOrder'] ?? null, 'sortOrder');
            break;
        case 'hadith':
            $errors = [...$errors, ...hadithValidateHadith($body)];
            break;
        case 'relationship':
            $errors = [...$errors, ...hadithRelationshipValidate($body)];
            break;
        default:
            $errors[] = 'kind: unknown';
    }
    return $errors;
}

function hadithHttpsUrl(mixed $value): bool
{
    if (!is_string($value) || strlen($value) > 2048) return false;
    $parts = parse_url($value);
    return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '';
}

function hadithValidateHadith(array $body): array
{
    $errors = [];
    $add = static function (?string $error) use (&$errors): void {
        if ($error !== null) $errors[] = $error;
    };
    $add(hadithKeysError($body, ['stableId', 'legacyId', 'title', 'text', 'intro', 'narrator', 'isnad', 'explanation',
        'editorNote', 'takhrij', 'sources', 'sourceVersion', 'references', 'gradings', 'benefits', 'words',
        'topics', 'entries', ...HADITH_EDITORIAL_FIELDS], 'hadith'));
    try { hadithEditorialNormalize($body); } catch (InvalidArgumentException $error) { $errors[] = $error->getMessage(); }
    if (($body['legacyId'] ?? null) !== null
        && (!is_string($body['legacyId']) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $body['legacyId']) !== 1)) {
        $errors[] = 'legacyId: invalid';
    }
    foreach (['title', 'intro', 'explanation', 'editorNote', 'takhrij'] as $key) {
        $add(hadithBilingualError($body[$key] ?? null, $key));
    }
    $add(hadithBilingualError($body['text'] ?? null, 'text', true));
    foreach (['isnad', 'sourceVersion'] as $key) {
        if (isset($body[$key]) && (!is_string($body[$key]) || mb_strlen($body[$key]) > HADITH_MAX_TEXT)) $errors[] = $key . ': text';
    }
    if (isset($body['narrator'])) {
        $narrator = $body['narrator'];
        if (!is_array($narrator) || array_is_list($narrator) && $narrator !== []) {
            $errors[] = 'narrator: object';
        } else {
            $add(hadithKeysError($narrator, ['id', 'ar', 'en'], 'narrator'));
            if (($narrator['id'] ?? null) !== null && !hadithStableId($narrator['id']) && !hadithId($narrator['id'])) {
                $errors[] = 'narrator.id: invalid';
            }
            foreach (['ar', 'en'] as $language) {
                if (isset($narrator[$language]) && !is_string($narrator[$language])) $errors[] = 'narrator.' . $language . ': text';
            }
        }
    }
    if (isset($body['sources'])) {
        if (!is_array($body['sources']) || ($body['sources'] !== [] && array_is_list($body['sources']))) {
            $errors[] = 'sources: object';
        } else {
            $add(hadithKeysError($body['sources'], ['text', 'translation', 'explanation'], 'sources'));
            foreach ($body['sources'] as $key => $source) {
                if ($source !== null && !hadithId($source)) $errors[] = 'sources.' . $key . ': invalid id';
            }
        }
    }
    $list = static function (string $key, int $max) use ($body, &$errors): array {
        $rows = $body[$key] ?? [];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > $max) {
            $errors[] = $key . ': list of at most ' . $max;
            return [];
        }
        return $rows;
    };
    foreach ($list('references', 20) as $i => $ref) {
        $path = 'references[' . $i . ']';
        if (!is_array($ref)) { $errors[] = $path . ': object'; continue; }
        $add(hadithKeysError($ref, ['book', 'author', 'chapter', 'number', 'volume', 'page', 'edition', 'url'], $path));
        $add(hadithBilingualError($ref['book'] ?? null, $path . '.book'));
        $add(hadithBilingualError($ref['author'] ?? null, $path . '.author'));
        foreach (['chapter', 'number', 'volume', 'page', 'edition', 'url'] as $key) {
            if (isset($ref[$key]) && (!is_string($ref[$key]) || mb_strlen($ref[$key]) > 2048)) $errors[] = $path . '.' . $key . ': text';
        }
        if (($ref['url'] ?? '') !== '' && !hadithHttpsUrl($ref['url'])) $errors[] = $path . '.url: https required';
    }
    foreach ($list('gradings', 20) as $i => $grading) {
        $path = 'gradings[' . $i . ']';
        if (!is_array($grading)) { $errors[] = $path . ': object'; continue; }
        $add(hadithKeysError($grading, ['grade', 'scholar', 'reference', 'notes', 'reviewedAt', 'sourceId'], $path));
        $add(hadithBilingualError($grading['grade'] ?? null, $path . '.grade', true));
        $add(hadithBilingualError($grading['scholar'] ?? null, $path . '.scholar'));
        foreach (['reference', 'notes', 'reviewedAt'] as $key) {
            if (isset($grading[$key]) && !is_string($grading[$key])) $errors[] = $path . '.' . $key . ': text';
        }
        if (($grading['sourceId'] ?? null) !== null && !hadithId($grading['sourceId'])) $errors[] = $path . '.sourceId: invalid id';
    }
    foreach ($list('benefits', 100) as $i => $benefit) {
        $path = 'benefits[' . $i . ']';
        if (!is_array($benefit)) { $errors[] = $path . ': object'; continue; }
        $add(hadithKeysError($benefit, ['text', 'sourceId'], $path));
        $add(hadithBilingualError($benefit['text'] ?? null, $path . '.text', true));
        if (($benefit['sourceId'] ?? null) !== null && !hadithId($benefit['sourceId'])) $errors[] = $path . '.sourceId: invalid id';
    }
    foreach ($list('words', 300) as $i => $word) {
        $path = 'words[' . $i . ']';
        if (!is_array($word)) { $errors[] = $path . ': object'; continue; }
        $add(hadithKeysError($word, ['word', 'meaning', 'sourceId'], $path));
        if (!is_string($word['word'] ?? null) || trim($word['word']) === '') $errors[] = $path . '.word: required';
        $add(hadithBilingualError($word['meaning'] ?? null, $path . '.meaning'));
        if (($word['sourceId'] ?? null) !== null && !hadithId($word['sourceId'])) $errors[] = $path . '.sourceId: invalid id';
    }
    foreach ($list('topics', 50) as $i => $topic) {
        if (!hadithId($topic)) $errors[] = 'topics[' . $i . ']: invalid id';
    }
    $seen = [];
    foreach ($list('entries', 20) as $i => $entry) {
        $path = 'entries[' . $i . ']';
        if (!is_array($entry)) { $errors[] = $path . ': object'; continue; }
        $add(hadithKeysError($entry, ['bookId', 'chapterId', 'number', 'order', 'edition', 'text'], $path));
        if (!hadithId($entry['bookId'] ?? null)) $errors[] = $path . '.bookId: invalid or missing';
        if (($entry['chapterId'] ?? null) !== null && !hadithId($entry['chapterId'])) $errors[] = $path . '.chapterId: invalid';
        if (!is_string($entry['number'] ?? null) || trim($entry['number']) === '' || mb_strlen($entry['number']) > 40) {
            $errors[] = $path . '.number: required (the edition\'s own numbering, as text)';
        }
        if (isset($entry['order']) && (!is_int($entry['order']) || $entry['order'] < 0 || $entry['order'] > 10000000)) {
            $errors[] = $path . '.order: non-negative integer';
        }
        if (isset($entry['edition']) && (!is_string($entry['edition']) || mb_strlen($entry['edition']) > 200)) $errors[] = $path . '.edition: text';
        $add(hadithBilingualError($entry['text'] ?? null, $path . '.text'));
        $key = ($entry['bookId'] ?? '') . "\0" . ($entry['edition'] ?? '') . "\0" . ($entry['number'] ?? '');
        if (isset($seen[$key])) $errors[] = $path . ': number repeats for this book and edition';
        $seen[$key] = true;
    }
    return $errors;
}

/** Fills optional fields with their empty form so equal content hashes the same. */
function hadithNormalize(string $kind, array $body): array
{
    $bilingual = static fn (mixed $value): array => [
        'ar' => is_array($value) && is_string($value['ar'] ?? null) ? $value['ar'] : '',
        'en' => is_array($value) && is_string($value['en'] ?? null) ? $value['en'] : '',
    ];
    switch ($kind) {
        case 'source':
            return ['id' => $body['id'], 'name' => $bilingual($body['name'] ?? null),
                'publisher' => (string) ($body['publisher'] ?? ''), 'url' => (string) ($body['url'] ?? ''),
                'license' => (string) ($body['license'] ?? ''), 'version' => (string) ($body['version'] ?? ''),
                'redistribution' => $body['redistribution'] ?? 'unknown', 'modification' => $body['modification'] ?? 'unknown',
                'credit' => $bilingual($body['credit'] ?? null), 'notes' => (string) ($body['notes'] ?? '')];
        case 'book':
            return ['id' => $body['id'], 'slug' => (string) ($body['slug'] ?? ''), 'title' => $bilingual($body['title'] ?? null),
                'author' => $bilingual($body['author'] ?? null), 'description' => $bilingual($body['description'] ?? null),
                'edition' => (string) ($body['edition'] ?? ''), 'coverUrl' => (string) ($body['coverUrl'] ?? ''),
                'sortOrder' => (int) ($body['sortOrder'] ?? 0), 'expectedCount' => $body['expectedCount'] ?? null,
                'visibility' => $body['visibility'] ?? 'visible'];
        case 'chapter':
            return ['id' => $body['id'], 'bookId' => $body['bookId'], 'parentId' => $body['parentId'] ?? null,
                'title' => $bilingual($body['title'] ?? null), 'description' => $bilingual($body['description'] ?? null),
                'intro' => $bilingual($body['intro'] ?? null), 'sortOrder' => (int) ($body['sortOrder'] ?? 0),
                'quranRefs' => array_map(static fn (array $r): array => ['surah' => $r['surah'], 'from' => $r['from'], 'to' => $r['to'] ?? $r['from']],
                    $body['quranRefs'] ?? [])];
        case 'topic':
            return ['id' => $body['id'], 'parentId' => $body['parentId'] ?? null, 'title' => $bilingual($body['title'] ?? null),
                'sortOrder' => (int) ($body['sortOrder'] ?? 0)];
        case 'relationship':
            return hadithRelationshipNormalize($body);
    }
    $narrator = is_array($body['narrator'] ?? null) ? $body['narrator'] : [];
    $sources = is_array($body['sources'] ?? null) ? $body['sources'] : [];
    return [
        'stableId' => $body['stableId'],
        'legacyId' => $body['legacyId'] ?? null,
        'title' => $bilingual($body['title'] ?? null),
        'text' => $bilingual($body['text'] ?? null),
        'intro' => $bilingual($body['intro'] ?? null),
        'narrator' => ['id' => $narrator['id'] ?? null, 'ar' => (string) ($narrator['ar'] ?? ''), 'en' => (string) ($narrator['en'] ?? '')],
        'isnad' => (string) ($body['isnad'] ?? ''),
        'explanation' => $bilingual($body['explanation'] ?? null),
        'editorNote' => $bilingual($body['editorNote'] ?? null),
        'takhrij' => $bilingual($body['takhrij'] ?? null),
        'sources' => ['text' => $sources['text'] ?? null, 'translation' => $sources['translation'] ?? null,
            'explanation' => $sources['explanation'] ?? null],
        'sourceVersion' => (string) ($body['sourceVersion'] ?? ''),
        'references' => array_map(static fn (array $r): array => [
            'book' => $bilingual($r['book'] ?? null), 'author' => $bilingual($r['author'] ?? null),
            'chapter' => (string) ($r['chapter'] ?? ''), 'number' => (string) ($r['number'] ?? ''),
            'volume' => (string) ($r['volume'] ?? ''), 'page' => (string) ($r['page'] ?? ''),
            'edition' => (string) ($r['edition'] ?? ''), 'url' => (string) ($r['url'] ?? '')], $body['references'] ?? []),
        'gradings' => array_map(static fn (array $g): array => [
            'grade' => $bilingual($g['grade'] ?? null), 'scholar' => $bilingual($g['scholar'] ?? null),
            'reference' => (string) ($g['reference'] ?? ''), 'notes' => (string) ($g['notes'] ?? ''),
            'reviewedAt' => (string) ($g['reviewedAt'] ?? ''), 'sourceId' => $g['sourceId'] ?? null], $body['gradings'] ?? []),
        'benefits' => array_map(static fn (array $b): array => [
            'text' => $bilingual($b['text'] ?? null), 'sourceId' => $b['sourceId'] ?? null], $body['benefits'] ?? []),
        'words' => array_map(static fn (array $w): array => [
            'word' => trim((string) ($w['word'] ?? '')), 'meaning' => $bilingual($w['meaning'] ?? null),
            'sourceId' => $w['sourceId'] ?? null], $body['words'] ?? []),
        'topics' => array_values(array_unique($body['topics'] ?? [])),
        'entries' => array_map(static fn (array $e): array => [
            'bookId' => $e['bookId'], 'chapterId' => $e['chapterId'] ?? null, 'number' => trim((string) $e['number']),
            'order' => (int) ($e['order'] ?? 0), 'edition' => (string) ($e['edition'] ?? ''),
            'text' => $bilingual($e['text'] ?? null)], $body['entries'] ?? []),
    ] + hadithEditorialNormalize($body);
}

/**
 * Source ids a hadith relies on, by what they cover. A hadith's source
 * decides whether its wording may be changed (see hadithProtectedChanges).
 */
function hadithFieldSources(array $hadith): array
{
    $sources = $hadith['sources'] ?? [];
    return [
        'text' => $sources['text'] ?? null,
        'translation' => $sources['translation'] ?? null,
        'explanation' => $sources['explanation'] ?? null,
    ];
}

/**
 * Imported wording whose licence forbids modification must not be edited by
 * hand. [$sources] maps source id → normalised source record. A change is
 * allowed when [$newSourceVersion] is true (a re-import of a newer export),
 * because the publisher's own newer wording replaces the old.
 *
 * @return string[] errors
 */
function hadithProtectedChanges(array $old, array $new, array $sources, bool $newSourceVersion): array
{
    $locked = static fn (?string $sourceId): bool => $sourceId !== null
        && ($sources[$sourceId]['modification'] ?? 'unknown') === 'forbidden';
    $oldSources = hadithFieldSources($old);
    $newSources = hadithFieldSources($new);
    $errors = [];
    // Filling in what is still empty completes a record; it does not modify anything the source published.
    $check = static function (string $label, ?string $oldSource, ?string $newSource, bool $same, bool $oldEmpty = false) use ($locked, $newSourceVersion, &$errors): void {
        if ($same || $oldEmpty) return;
        if ($locked($oldSource) || $locked($newSource)) {
            if (!$newSourceVersion) $errors[] = $label . ' is imported from a source that forbids modification; change it only by importing the source\'s newer version';
        }
    };
    foreach (['text', 'translation', 'explanation'] as $part) {
        if ($locked($oldSources[$part]) && $oldSources[$part] !== $newSources[$part]) {
            $errors[] = $part . ' provenance is protected by the imported source';
        }
    }
    // Every independent field is judged on its own, against the source that stands behind it: a protected value that exists must not change
    // (and must not be blanked), but a field that is still empty may be completed, whatever its neighbours hold. Adding a narrator or an isnad
    // to a record whose Arabic text is already there is completing it, not modifying the text.
    // Values are compared LITERALLY (===): a leading or trailing space or line break in protected wording is a change like any other.
    // trim() only decides whether the OLD field counts as empty (so a field holding nothing but whitespace may be completed).
    $text = static fn (array $record, string $group, string $key): string => (string) (($record[$group] ?? [])[$key] ?? '');
    $independent = [
        ['text', 'text.ar', 'text', 'ar'], ['text', 'intro.ar', 'intro', 'ar'],
        ['text', 'narrator.ar', 'narrator', 'ar'], ['text', 'narrator.en', 'narrator', 'en'], ['text', 'narrator.id', 'narrator', 'id'],
        ['translation', 'text.en', 'text', 'en'], ['translation', 'intro.en', 'intro', 'en'],
        ['explanation', 'explanation.ar', 'explanation', 'ar'], ['explanation', 'explanation.en', 'explanation', 'en'],
    ];
    foreach ($independent as [$part, , $group, $key]) {
        $before = $text($old, $group, $key);
        $after = $text($new, $group, $key);
        $check($part, $oldSources[$part], $newSources[$part], $before === $after, trim($before) === '');
    }
    $check('text', $oldSources['text'], $newSources['text'], (string) ($old['isnad'] ?? '') === (string) ($new['isnad'] ?? ''), trim((string) ($old['isnad'] ?? '')) === '');
    foreach (['benefits' => 'benefits', 'words' => 'word meanings'] as $key => $label) {
        $oldRows = $old[$key] ?? [];
        $newRows = $new[$key] ?? [];
        if ($oldRows === $newRows || $oldRows === []) continue;
        $sourceIds = array_unique(array_filter([...array_column($oldRows, 'sourceId'), ...array_column($newRows, 'sourceId')]));
        foreach ($sourceIds as $sourceId) {
            if (!$locked($sourceId) || $newSourceVersion) continue;
            // Only the protected source's own items count: other sources may add theirs.
            $ofSource = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $r): bool => ($r['sourceId'] ?? null) === $sourceId));
            $before = $ofSource($oldRows);
            if ($before === [] || $before === $ofSource($newRows)) continue;
            $errors[] = $label . ' come from a source that forbids modification; change them only by importing the source\'s newer version';
            break;
        }
    }
    return array_values(array_unique($errors));
}

/**
 * Gates for publication of a reviewed record. [$lookup] gives:
 * `source(id)` → normalised source or null; `published(kind, id)` → bool.
 *
 * @return string[] errors; empty means it may be published
 */
function hadithPublishErrors(string $kind, array $body, callable $lookup): array
{
    $errors = [];
    switch ($kind) {
        case 'hadith':
            $needSource = static function (?string $id, string $label) use ($lookup, &$errors): void {
                if ($id === null) { $errors[] = $label . ': a source is required'; return; }
                $source = $lookup('source', $id);
                if ($source === null) $errors[] = $label . ': unknown source "' . $id . '"';
                elseif (($source['redistribution'] ?? 'unknown') !== 'allowed') {
                    $errors[] = $label . ': source "' . $id . '" is not cleared for redistribution';
                }
            };
            $sources = $body['sources'] ?? [];
            $needSource($sources['text'] ?? null, 'text');
            if (hadithText($body['text'], 'en') !== '' || hadithText($body['intro'], 'en') !== '') {
                $needSource($sources['translation'] ?? null, 'translation');
            }
            if (hadithText($body['explanation'], 'ar') !== '' || hadithText($body['explanation'], 'en') !== '') {
                $needSource($sources['explanation'] ?? null, 'explanation');
            }
            foreach (['benefits', 'words'] as $key) {
                foreach ($body[$key] ?? [] as $i => $row) {
                    $needSource($row['sourceId'] ?? null, $key . '[' . $i . ']');
                }
            }
            foreach (hadithEditorialSources($body) as $id) $needSource($id, 'editorial source');
            $hasReference = false;
            foreach ($body['references'] ?? [] as $ref) {
                if (trim($ref['number'] . $ref['chapter'] . hadithText($ref['book'], 'ar') . hadithText($ref['book'], 'en')) !== '') {
                    $hasReference = true;
                }
            }
            if (!$hasReference && hadithText($body['takhrij'], 'ar') === '' && hadithText($body['takhrij'], 'en') === '') {
                $errors[] = 'a reference or takhrij is required';
            }
            foreach ($body['gradings'] ?? [] as $i => $grading) {
                if (hadithText($grading['scholar'], 'ar') === '' && hadithText($grading['scholar'], 'en') === ''
                    && ($grading['sourceId'] ?? null) === null) {
                    $errors[] = 'gradings[' . $i . ']: say who graded it (scholar or source)';
                }
                if (($grading['sourceId'] ?? null) !== null) $needSource($grading['sourceId'], 'gradings[' . $i . ']');
            }
            foreach ($body['entries'] ?? [] as $i => $entry) {
                if (!$lookup('published', 'book:' . $entry['bookId'])) $errors[] = 'entries[' . $i . ']: book "' . $entry['bookId'] . '" is not published';
                if (($entry['chapterId'] ?? null) !== null && !$lookup('published', 'chapter:' . $entry['chapterId'])) {
                    $errors[] = 'entries[' . $i . ']: chapter "' . $entry['chapterId'] . '" is not published';
                }
            }
            foreach ($body['topics'] ?? [] as $topicId) {
                if (!$lookup('published', 'topic:' . $topicId)) $errors[] = 'topic "' . $topicId . '" is not published';
            }
            break;
        case 'chapter':
            if (!$lookup('exists', 'book:' . $body['bookId'])) $errors[] = 'book "' . $body['bookId'] . '" does not exist';
            if (($body['parentId'] ?? null) !== null && !$lookup('exists', 'chapter:' . $body['parentId'])) {
                $errors[] = 'parent chapter "' . $body['parentId'] . '" does not exist';
            }
            break;
        case 'topic':
            if (($body['parentId'] ?? null) !== null && !$lookup('exists', 'topic:' . $body['parentId'])) {
                $errors[] = 'parent topic "' . $body['parentId'] . '" does not exist';
            }
            break;
        case 'relationship':
            $errors = [...$errors, ...hadithRelationshipPublishErrors($body, $lookup)];
            break;
    }
    return $errors;
}

/** The sources a published hadith relies on (the ones its record cites), as the record feed and the publication gate see them. */
function hadithRecordSourceIds(array $body): array
{
    $ids = [];
    foreach (['text', 'translation', 'explanation'] as $part) if (($body['sources'][$part] ?? null) !== null) $ids[$body['sources'][$part]] = true;
    foreach (['benefits', 'words', 'gradings'] as $list) foreach ($body[$list] ?? [] as $item) if (($item['sourceId'] ?? null) !== null) $ids[$item['sourceId']] = true;
    return array_values(array_unique([...array_keys($ids), ...hadithEditorialSources($body)]));
}
