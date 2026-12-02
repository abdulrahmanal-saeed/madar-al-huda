<?php
declare(strict_types=1);

/** Structured annotations on a hadith revision, independent of imported fields and private reviews. */
const HADITH_EDITORIAL_FIELDS = ['editorialNarrators', 'editorialGlossary', 'editorialWarnings', 'editorialEnrichment'];
const HADITH_ENRICHMENT_TYPES = ['explanation', 'benefit', 'parallel_narration', 'takhrij', 'grading', 'translation_clarification'];
const HADITH_NARRATOR_ROLES = ['companion', 'transmitter'];
const HADITH_WARNING_TYPES = ['disputed_authenticity', 'attribution_discrepancy', 'translation_discrepancy', 'qudsi_classification_unverified'];

function hadithEditorialFields(array $body): array
{
    return array_intersect_key($body, array_flip(HADITH_EDITORIAL_FIELDS));
}

function hadithEditorialTermKey(string $word): string
{
    $key = mb_strtolower(trim($word), 'UTF-8');
    $key = preg_replace('/[\p{M}\x{0640}]/u', '', $key) ?? $key;
    return preg_replace('/\s+/u', ' ', $key) ?? $key;
}

/** Return a validated canonical payload. Empty optional lists are omitted for old revision hashes. */
function hadithEditorialNormalize(array $body): array
{
    $result = [];
    $text = static function (mixed $value, string $path, int $max): string {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max) throw new InvalidArgumentException($path . ': required text, maximum ' . $max);
        return trim($value);
    };
    $pair = static function (mixed $value, string $path) use ($text): array {
        if (!is_array($value) || hadithKeysError($value, ['ar', 'en'], $path) !== null) throw new InvalidArgumentException($path . ': bilingual object required');
        return ['ar' => $text($value['ar'] ?? null, $path . '.ar', 4000), 'en' => $text($value['en'] ?? null, $path . '.en', 4000)];
    };
    $refs = static function (mixed $value, string $path) use ($text): array {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > 20) throw new InvalidArgumentException($path . ': provide one to twenty references');
        $out = [];
        foreach ($value as $ref) {
            if (!is_array($ref) || hadithKeysError($ref, ['sourceId', 'citation'], $path) !== null || !hadithId($ref['sourceId'] ?? null)) {
                throw new InvalidArgumentException($path . ': reference requires a registered source ID and citation');
            }
            $out[] = ['sourceId' => $ref['sourceId'], 'citation' => $text($ref['citation'] ?? null, $path . '.citation', 500)];
        }
        return $out;
    };
    foreach (HADITH_EDITORIAL_FIELDS as $field) {
        if (!array_key_exists($field, $body)) continue;
        $rows = $body[$field];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) throw new InvalidArgumentException($field . ': list of at most 100 entries');
        $seen = [];
        $terms = [];
        foreach ($rows as $i => $row) {
            $path = $field . '[' . $i . ']';
            $keys = match ($field) {
                'editorialNarrators' => ['id', 'name', 'role', 'variantId', 'sourceReferences'],
                'editorialGlossary' => ['id', 'word', 'meaning', 'references', 'sourceId'],
                'editorialEnrichment' => ['id', 'type', 'text', 'references', 'origin', 'usage', 'materialSourceIds', 'scope', 'parallelId', 'scholar', 'narrators'],
                default => ['id', 'type', 'note', 'references'],
            };
            if (!is_array($row) || hadithKeysError($row, $keys, $path) !== null || (!hadithId($row['id'] ?? null) && !($field === 'editorialNarrators' && hadithStableId($row['id'] ?? null)))) {
                throw new InvalidArgumentException($path . ': invalid structure or stable ID');
            }
            $id = $row['id'];
            if ($field === 'editorialNarrators') {
                $role = $row['role'] ?? null;
                $variant = $row['variantId'] ?? null;
                if (!in_array($role, HADITH_NARRATOR_ROLES, true) || ($variant !== null && !hadithId($variant) && !hadithStableId($variant))) throw new InvalidArgumentException($path . ': invalid role or variant ID');
                $key = $id . '|' . ($variant ?? '');
                $value = ['id' => $id, 'name' => $pair($row['name'] ?? null, $path . '.name'), 'role' => $role, 'variantId' => $variant,
                    'sourceReferences' => $refs($row['sourceReferences'] ?? null, $path . '.sourceReferences')];
            } elseif ($field === 'editorialGlossary') {
                $key = $id;
                $word = $text($row['word'] ?? null, $path . '.word', 200);
                $term = hadithEditorialTermKey($word);
                if ($term === '' || isset($terms[$term])) throw new InvalidArgumentException($path . ': duplicate or empty glossary term');
                $terms[$term] = true;
                if (!hadithId($row['sourceId'] ?? null)) throw new InvalidArgumentException($path . '.sourceId: invalid');
                $value = ['id' => $id, 'word' => $word, 'meaning' => $pair($row['meaning'] ?? null, $path . '.meaning'),
                    'references' => $refs($row['references'] ?? null, $path . '.references'), 'sourceId' => $row['sourceId']];
            } elseif ($field === 'editorialEnrichment') {
                $key = $id;
                $type = $row['type'] ?? null;
                if (!in_array($type, HADITH_ENRICHMENT_TYPES, true)) throw new InvalidArgumentException($path . '.type: invalid enrichment');
                $references = $refs($row['references'] ?? null, $path . '.references');
                $origin = $row['origin'] ?? null;
                $usage = $row['usage'] ?? null;
                $material = $row['materialSourceIds'] ?? [];
                if (!is_array($material) || !array_is_list($material) || count($material) > 20) throw new InvalidArgumentException($path . '.materialSourceIds: invalid list');
                foreach ($material as $sourceId) {
                    if (!in_array($sourceId, array_column($references, 'sourceId'), true)) throw new InvalidArgumentException($path . ': material sources must be cited');
                }
                if (!in_array($origin, ['madar_original', 'third_party'], true)
                    || ($origin === 'madar_original' && ($usage !== null || $material !== []))
                    || ($origin === 'third_party' && ($material === [] || !in_array($usage, ['verbatim', 'adapted'], true)))) {
                    throw new InvalidArgumentException($path . ': declare original Madar authorship or identify the third-party material and its usage');
                }
                $value = ['id' => $id, 'type' => $type, 'text' => $pair($row['text'] ?? null, $path . '.text'),
                    'origin' => $origin, 'references' => $references];
                if ($origin === 'third_party') $value += ['usage' => $usage, 'materialSourceIds' => array_values(array_unique($material))];
                $scope = $row['scope'] ?? null;
                $parallel = $row['parallelId'] ?? null;
                if ($type === 'grading') {
                    if (!(($scope === 'collection_chain' && $parallel === null) || ($scope === 'parallel_narration' && hadithId($parallel)))) {
                        throw new InvalidArgumentException($path . ': a grading must identify the collection chain or a specific parallel narration');
                    }
                    $value += ['scope' => $scope, 'scholar' => $pair($row['scholar'] ?? null, $path . '.scholar')];
                    if ($parallel !== null) $value['parallelId'] = $parallel;
                } elseif ($scope !== null || $parallel !== null || isset($row['scholar'])) {
                    throw new InvalidArgumentException($path . ': grading fields require a grading');
                }
                if (isset($row['narrators'])) {
                    if ($type !== 'parallel_narration' || !is_array($row['narrators']) || !array_is_list($row['narrators']) || count($row['narrators']) > 20) {
                        throw new InvalidArgumentException($path . ': parallel narrator list is invalid');
                    }
                    if ($row['narrators'] !== []) {
                        $value['narrators'] = array_map(static fn (mixed $n): array => $pair($n, $path . '.narrators'), $row['narrators']);
                    }
                }
            } else {
                $key = $id;
                if (!in_array($row['type'] ?? null, HADITH_WARNING_TYPES, true)) throw new InvalidArgumentException($path . '.type: invalid warning');
                $value = ['id' => $id, 'type' => $row['type'], 'note' => $pair($row['note'] ?? null, $path . '.note'),
                    'references' => $refs($row['references'] ?? null, $path . '.references')];
            }
            if (isset($seen[$key])) throw new InvalidArgumentException($path . ': duplicate stable ID');
            $seen[$key] = true;
            $result[$field][] = $value;
        }
    }
    $parallelIds = array_column(array_filter($result['editorialEnrichment'] ?? [],
        static fn (array $row): bool => $row['type'] === 'parallel_narration'), 'id');
    foreach ($result['editorialEnrichment'] ?? [] as $row) {
        if (isset($row['parallelId']) && !in_array($row['parallelId'], $parallelIds, true)) {
            throw new InvalidArgumentException('Unresolved parallel narration: ' . $row['parallelId']);
        }
    }
    return $result;
}

function hadithEditorialMaterialErrors(string $usage, array $ids, array $sources): array
{
    $errors = [];
    foreach ($ids as $id) {
        $source = $sources[$id] ?? [];
        if (($source['redistribution'] ?? '') !== 'allowed') $errors[] = 'Third-party source ' . $id . ' lacks redistribution permission';
        if ($usage === 'adapted' && ($source['modification'] ?? '') !== 'allowed') $errors[] = 'Third-party source ' . $id . ' lacks modification permission';
    }
    return $errors;
}

function hadithEditorialSearchText(array $body): string
{
    $parts = [];
    foreach ($body['editorialEnrichment'] ?? [] as $row) {
        array_push($parts, $row['text']['ar'], $row['text']['en']);
    }
    return implode(' ', $parts);
}

function hadithEditorialSources(array $body): array
{
    $ids = [];
    foreach (hadithEditorialFields($body) as $rows) {
        foreach ($rows as $row) {
            if (isset($row['sourceId'])) $ids[$row['sourceId']] = true;
            foreach ($row['references'] ?? $row['sourceReferences'] ?? [] as $ref) $ids[$ref['sourceId']] = true;
        }
    }
    return array_keys($ids);
}

function hadithEditorialNarratorText(array $body): string
{
    $names = [$body['narrator']['id'] ?? '', $body['narrator']['ar'] ?? '', $body['narrator']['en'] ?? ''];
    foreach ($body['editorialNarrators'] ?? [] as $row) array_push($names, $row['id'], $row['name']['ar'], $row['name']['en']);
    return implode(' ', $names);
}
