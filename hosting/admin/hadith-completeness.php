<?php
declare(strict_types=1);

const HADITH_COMPLETENESS_MINIMUMS = ['explanations', 'benefits', 'glossary', 'references', 'scopedGrading'];

function hadithCompletenessPolicy(PDO $db, string $bookId): array
{
    $query = $db->prepare("SELECT id, note FROM hadith_events WHERE kind = 'book' AND item_id = ?
        AND event = 'editorial_completeness_policy' ORDER BY id DESC LIMIT 1");
    $query->execute([$bookId]);
    $event = $query->fetch(PDO::FETCH_ASSOC);
    if ($event !== false) {
        $saved = json_decode($event['note'], true, 16, JSON_THROW_ON_ERROR);
        return ['event' => (int) $event['id'], 'rules' => $saved['rules']];
    }
    $pilot = $bookId === HADITH_EDITORIAL_PILOT_BOOK;
    return ['event' => 0, 'rules' => [
        'minimums' => array_combine(HADITH_COMPLETENESS_MINIMUMS, $pilot ? [1, 2, 1, 1, 1] : [0, 0, 0, 0, 0]),
        'warningTriggers' => $pilot ? ['attribution' => 'attribution_discrepancy',
            'mistranslation' => 'translation_discrepancy', 'semantic_mismatch' => 'translation_discrepancy'] : [],
        'requiredWarnings' => [],
    ]];
}

function hadithCompletenessRecordPolicy(PDO $db, array $user, string $bookId, int $revision, int $expectedEvent, array $rules, string $note): void
{
    hadithAssertHuman($user, ['owner']);
    $minimums = $rules['minimums'] ?? null;
    $triggers = $rules['warningTriggers'] ?? [];
    $required = $rules['requiredWarnings'] ?? [];
    if (trim($note) === '' || mb_strlen($note) > 1000 || hadithKeysError($rules, ['minimums', 'warningTriggers', 'requiredWarnings'], 'policy') !== null
        || !is_array($minimums) || array_diff_key($minimums, array_flip(HADITH_COMPLETENESS_MINIMUMS)) !== []
        || count($minimums) !== count(HADITH_COMPLETENESS_MINIMUMS) || !is_array($triggers) || !is_array($required) || count($required) > 200) {
        throw new InvalidArgumentException('Provide every completeness minimum, warning rules and a documented reason');
    }
    foreach ($minimums as $n) {
        if (!is_int($n) || $n < 0 || $n > 100) throw new InvalidArgumentException('Minimum counts must be integers between 0 and 100');
    }
    foreach ($triggers as $issue => $warning) {
        if (!in_array($issue, HADITH_REVIEW_ISSUES, true) || !in_array($warning, HADITH_WARNING_TYPES, true)) throw new InvalidArgumentException('Unknown issue or warning type');
    }
    foreach ($required as $id => $warnings) {
        if (!hadithStableId($id) || !is_array($warnings) || !array_is_list($warnings) || count($warnings) > count(HADITH_WARNING_TYPES)) {
            throw new InvalidArgumentException('Expected a hadith ID and a list of warning types');
        }
        foreach ($warnings as $warning) {
            if (!in_array($warning, HADITH_WARNING_TYPES, true)) throw new InvalidArgumentException('Unknown required warning');
        }
    }
    hadithTx($db, static function () use ($db, $user, $bookId, $revision, $expectedEvent, $rules, $note): void {
        if ((int) (hadithItem($db, 'book', $bookId)['revision'] ?? 0) !== $revision || $revision < 1
            || hadithCompletenessPolicy($db, $bookId)['event'] !== $expectedEvent) {
            throw new InvalidArgumentException('Book revision or completeness policy changed');
        }
        hadithEvent($db, 'book', $bookId, $revision, 'editorial_completeness_policy', hadithActor($user), hadithJson(['rules' => $rules, 'note' => trim($note)]));
    });
}

function hadithCompletenessCheck(PDO $db, string $bookId, string $id, int $revision, array $body, array $issues, array $policy): array
{
    $rules = $policy['rules'];
    $annotations = hadithEditorialFields($body);
    $enrichment = array_count_values(array_column($annotations['editorialEnrichment'] ?? [], 'type'));
    $references = [];
    foreach ($annotations as $rows) {
        foreach ($rows as $row) {
            foreach ($row['references'] ?? $row['sourceReferences'] ?? [] as $ref) $references[hadithHash($ref)] = true;
        }
    }
    // Entry schemas already enforce both locales, registered citation shapes and a scoped attribution for a grading.
    $counts = ['explanations' => $enrichment['explanation'] ?? 0, 'benefits' => $enrichment['benefit'] ?? 0,
        'glossary' => count($annotations['editorialGlossary'] ?? []), 'references' => count($references), 'scopedGrading' => $enrichment['grading'] ?? 0];
    $missing = [];
    foreach ($rules['minimums'] as $field => $minimum) {
        if ($counts[$field] < $minimum) $missing[$field] = $counts[$field] . '/' . $minimum;
    }
    $presentWarnings = array_column($annotations['editorialWarnings'] ?? [], 'type');
    foreach ($rules['requiredWarnings'][$id] ?? [] as $warning) {
        if (!in_array($warning, $presentWarnings, true)) $missing['warning:' . $warning] = ['book policy'];
    }
    foreach ($issues as $issue) {
        $warning = $rules['warningTriggers'][$issue['issue_type']] ?? null;
        if ($warning !== null && !in_array($warning, $presentWarnings, true)) {
            $missing['warning:' . $warning][] = [$issue['id'], (int) $issue['review_revision']];
        }
    }
    $basis = hadithHash([$policy, $missing]);
    $exceptions = [];
    if ($missing !== []) {
        $query = $db->prepare("SELECT note FROM hadith_events WHERE kind = 'hadith' AND item_id = ? AND revision = ?
            AND event = 'editorial_completeness_exception' AND json_extract(note, '$.bookId') = ?
            AND json_extract(note, '$.basis') = ? ORDER BY id DESC");
        $query->execute([$id, $revision, $bookId, $basis]);
        $decided = [];
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $event = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            foreach ($event['fields'] as $field) {
                if (isset($decided[$field])) continue;
                $decided[$field] = true;
                if ($event['allowed']) $exceptions[$field] = $event['note'];
            }
        }
    }
    return compact('basis', 'counts', 'missing', 'exceptions') + ['blocking' => array_diff_key($missing, $exceptions)];
}

function hadithCompletenessRecordException(PDO $db, array $user, string $bookId, string $id, int $revision, string $expectedBasis, array $fields, bool $allowed, string $note): void
{
    hadithAssertHuman($user, HADITH_ROLES_REVIEW);
    if ($fields === [] || count($fields) > 12 || trim($note) === '' || mb_strlen($note) > 1000) {
        throw new InvalidArgumentException('Select missing requirements and provide a documented rationale');
    }
    foreach ($fields as $field) {
        if (!is_string($field)) throw new InvalidArgumentException('Invalid completeness requirement');
    }
    hadithTx($db, static function () use ($db, $user, $bookId, $id, $revision, $expectedBasis, $fields, $allowed, $note): void {
        [, $body] = hadithPublicationSelection($db, $bookId, $id, ['revision' => $revision]);
        $check = hadithCompletenessCheck($db, $bookId, $id, $revision, $body, hadithEditorialBlockers($db, $id), hadithCompletenessPolicy($db, $bookId));
        if (!hash_equals($check['basis'], $expectedBasis) || array_diff($fields, array_keys($check['missing'])) !== []) {
            throw new InvalidArgumentException('Completeness requirements or findings changed');
        }
        hadithEvent($db, 'hadith', $id, $revision, 'editorial_completeness_exception', hadithActor($user),
            hadithJson(['bookId' => $bookId, 'basis' => $expectedBasis, 'fields' => array_values(array_unique($fields)), 'allowed' => $allowed, 'note' => trim($note)]));
    });
}
