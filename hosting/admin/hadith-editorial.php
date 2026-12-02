<?php
declare(strict_types=1);

/** Structured annotations on a hadith revision, independent of imported fields and private reviews. */
const HADITH_EDITORIAL_FIELDS = ['editorialNarrators', 'editorialGlossary', 'editorialWarnings'];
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
    return $result;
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
