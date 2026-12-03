<?php
declare(strict_types=1);

require_once __DIR__ . '/hadith-admin.php';

/** Convert only explicitly bilingual, attributable content. The source review remains private. */
function hadithMigrationProposal(PDO $db, array $row, array $sources, array $body): array
{
    $authored = hadithReviewAuthored($row);
    if (in_array($row['status'], ['rejected', 'stale'], true) || !hadithReviewTargetCurrent($db, $row)['current']) {
        return ['archive', 'Rejected, stale or changed review target'];
    }
    if ($row['rights_status'] === 'restricted') return ['restricted', 'Rights were restricted'];
    $source = $row['source_id'];
    $origin = hadithReviewSourceProvenance($source, $sources);
    $usage = null;
    if ($origin !== 'first_party') {
        if ($origin !== 'third_party' || $row['rights_status'] !== 'permitted'
            || $row['rights_basis'] !== hadithReviewRightsBasis($authored, $sources)) {
            return ['restricted', 'Material provenance or redistribution is unverified'];
        }
        $history = $db->prepare("SELECT after FROM hadith_review_history WHERE review_id = ? AND event = 'rights' ORDER BY id DESC LIMIT 1");
        $history->execute([$row['id']]);
        $entry = json_decode((string) $history->fetchColumn(), true);
        $usage = match ($entry['origin'] ?? null) {
            'third_party_verbatim' => 'verbatim', 'third_party_adapted' => 'adapted', default => null,
        };
        if ($usage === null || hadithEditorialMaterialErrors($usage, [$source], $sources) !== []) {
            return ['restricted', 'Third-party usage is unverified or prohibited'];
        }
    }
    if (($sources[$source]['redistribution'] ?? '') !== 'allowed') return ['restricted', 'Material source is unavailable'];
    $pair = array_map('trim', $authored['suggestedText']);
    if ($pair['ar'] === '' || $pair['en'] === '') return ['archive', 'No complete bilingual proposal'];
    $refs = [];
    foreach ($authored['references'] as $ref) {
        $id = $ref['sourceId'] ?? $source;
        if (($sources[$id]['redistribution'] ?? '') !== 'allowed') return ['restricted', 'A cited source is unavailable'];
        $citation = trim(implode(' · ', array_filter([$ref['title'], $ref['locator'], $ref['url']])));
        if ($citation === '' || mb_strlen($citation) > 500) return ['archive', 'Citation needs manual formatting'];
        $value = ['sourceId' => $id, 'citation' => $citation];
        $refs[hadithHash($value)] = $value;
    }
    $refs = array_values($refs);
    if (!in_array($source, array_column($refs, 'sourceId'), true)) return ['archive', 'No citation of the proposed material'];
    $id = 'migrated-' . substr(hash('sha256', $row['id']), 0, 24);
    $issue = $row['issue_type'];
    $category = $row['category'];
    $research = in_array($issue, ['attribution', 'source_verification', 'scholarly_review_required'], true)
        || in_array($category, ['gradings', 'narrator', 'scholarly_context'], true);
    if ($research) {
        if ($origin !== 'first_party') return ['research', 'Scholarly claim requires independent research or authoring'];
        $value = ['id' => $id, 'type' => $category === 'gradings' || $issue === 'scholarly_review_required' ? 'disputed_authenticity' : 'attribution_discrepancy',
            'note' => ['ar' => 'ملاحظة بحثية غير محققة: ' . $pair['ar'], 'en' => 'Unverified research note: ' . $pair['en']], 'references' => $refs];
        return ['convert', 'Unverified; saved as a warning', 'editorialWarnings', $value];
    }
    if ($category === 'words') {
        $term = trim($row['original_excerpt']);
        // Legacy list-level proposals sometimes include the headword as an explicit prefix.
        if ($term === '' && preg_match('/^([^:\n]{1,200}):\s*(.+)$/su', $pair['ar'], $parts) === 1) {
            $term = trim($parts[1]);
            $pair['ar'] = trim($parts[2]);
        }
        if ($origin !== 'first_party' || $term === '' || mb_strlen($term) > 200
            || preg_match('/^[\p{Arabic}\p{M}\s-]+$/u', $term) !== 1) return ['archive', 'No unambiguous original glossary term'];
        return ['convert', '', 'editorialGlossary', ['id' => $id, 'word' => $term, 'meaning' => $pair, 'sourceId' => $source, 'references' => $refs]];
    }
    $type = match ($category) {
        'benefits' => 'benefit', 'explanation' => 'explanation', 'takhrij' => 'takhrij', default => null,
    };
    if ($type === null || !in_array($issue, ['style_improvement', 'terminology', 'grammar', 'punctuation', 'missing_translation', 'incomplete_translation'], true)) {
        return ['archive', 'Possible protected-field correction or ambiguous proposal; retain privately'];
    }
    // A correction to imported third-party wording is never applied to that wording.
    $part = $category === 'explanation' ? 'explanation' : 'text';
    if ($origin !== 'first_party' && $source === ($body['sources'][$part] ?? null)
        && ($sources[$source]['modification'] ?? '') !== 'allowed') return ['restricted', 'Protected field correction'];
    $value = ['id' => $id, 'type' => $type, 'text' => $pair, 'references' => $refs,
        'origin' => $origin === 'first_party' ? 'madar_original' : 'third_party'];
    if ($usage !== null) $value += ['usage' => $usage, 'materialSourceIds' => [$source]];
    return ['convert', '', 'editorialEnrichment', $value];
}

function hadithMigrationDuplicate(string $field, array $value, array $candidate, array $body): ?string
{
    if ($field === 'editorialGlossary') {
        $key = hadithEditorialTermKey($value['word']);
        foreach ($body['words'] ?? [] as $entry) {
            if (hadithEditorialTermKey($entry['word']) === $key) {
                return $entry['meaning'] === $value['meaning'] ? 'duplicate' : 'conflict';
            }
        }
        if (hadithEditorialTermKey($candidate['word'] ?? '') === $key) {
            return $candidate['meaning'] === $value['meaning'] ? 'duplicate' : 'conflict';
        }
    }
    if (($candidate['id'] ?? null) === $value['id']) return $candidate === $value ? 'duplicate' : 'conflict';
    foreach (['type', 'text', 'note'] as $name) {
        if (($candidate[$name] ?? null) !== ($value[$name] ?? null)) return null;
    }
    return isset($value['text']) || isset($value['note']) ? 'duplicate' : null;
}

/** All collections, including orphaned archival records. No historical records are updated by conversion. */
function hadithMigrationPlan(PDO $db): array
{
    $sources = hadithSources($db);
    $report = ['before' => hadithMigrationCounts($db), 'collections' => [], 'observations' => [], 'drafts' => []];
    $read = $db->query('SELECT * FROM hadith_reviews ORDER BY hadith_id, seq');
    while ($row = $read->fetch(PDO::FETCH_ASSOC)) {
        $id = $row['hadith_id'];
        $item = hadithItem($db, 'hadith', $id);
        $original = $item === null ? [] : hadithRevisionBody($db, 'hadith', $id, (int) $item['revision']);
        $body = $report['drafts'][$id]['record'] ?? $original;
        $books = array_values(array_unique(array_column($original['entries'] ?? [], 'bookId'))) ?: ['unassigned'];
        $decision = $item === null ? ['archive', 'Hadith record unavailable'] : hadithMigrationProposal($db, $row, $sources, $original);
        [$status, $reason] = $decision;
        $field = $decision[2] ?? null;
        $annotation = $decision[3] ?? null;
        if ($status === 'convert') {
            $rows = $body[$field] ?? [];
            $duplicate = null;
            if ($field === 'editorialGlossary') $duplicate = hadithMigrationDuplicate($field, $annotation, [], $body);
            foreach ($rows as $candidate) {
                $duplicate ??= hadithMigrationDuplicate($field, $annotation, $candidate, $body);
            }
            // Base fields can already contain this independently managed material.
            if (($annotation['type'] ?? '') === 'explanation' && $body['explanation'] === $annotation['text']) $duplicate ??= 'duplicate';
            if (($annotation['type'] ?? '') === 'benefit') {
                foreach ($body['benefits'] as $benefit) {
                    if ($benefit['text'] === $annotation['text']) $duplicate ??= 'duplicate';
                }
            }
            if ($duplicate !== null) {
                $status = $duplicate;
                $reason = $duplicate === 'conflict' ? 'The destination already has different content' : 'The destination already contains this content';
            } else {
                try {
                    $body[$field][] = $annotation;
                    $normalized = hadithEditorialNormalize($body);
                    $body[$field] = $normalized[$field];
                    $draft = $report['drafts'][$id] ?? ['revision' => (int) $item['revision'], 'reviewIds' => []];
                    $report['drafts'][$id] = array_replace($draft, ['record' => $body, 'reviewIds' => [...$draft['reviewIds'], $row['id']]]);
                } catch (InvalidArgumentException $error) {
                    $status = 'conflict';
                    $reason = $error->getMessage();
                }
            }
        }
        foreach ($books as $book) {
            $totals = $report['collections'][$book] ?? ['observations' => 0, 'convert' => 0, 'archive' => 0, 'duplicate' => 0, 'research' => 0, 'restricted' => 0, 'conflict' => 0];
            $totals['observations']++;
            $totals[$status]++;
            $report['collections'][$book] = $totals;
        }
        $report['observations'][$row['id']] = ['record' => $id, 'reviewRevision' => (int) $row['review_revision'],
            'hadithRevision' => (int) ($item['revision'] ?? 0), 'books' => $books, 'sourceField' => $row['field_path'],
            'proposal' => hadithReviewAuthored($row), 'status' => $status, 'reason' => $reason, 'destinationField' => $field, 'destination' => $annotation];
    }
    $report['expectedAfter'] = $report['before'];
    $report['expectedAfter']['revisions'] += count($report['drafts']);
    $report['expectedAfter']['conversionEvents'] += count($report['drafts']);
    $report['sourceRevisions'] = hadithPublicationSourceVersions($db);
    return $report;
}

function hadithMigrationCounts(PDO $db): array
{
    $counts = [];
    foreach (['reviews' => 'hadith_reviews', 'reviewHistory' => 'hadith_review_history', 'inspections' => 'hadith_review_inspections',
        'revisions' => 'hadith_revisions', 'packages' => 'hadith_packages', 'publishedSnapshots' => 'hadith_items WHERE published_revision IS NOT NULL',
        'conversionEvents' => "hadith_events WHERE event = 'editorial_draft_migrated'"] as $key => $table) {
        $counts[$key] = (int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }
    return $counts;
}

function hadithMigrationRun(PDO $db, ?string $confirmation = null): array
{
    hadithReviewMigrate($db);
    return hadithTx($db, static function () use ($db, $confirmation): array {
        $report = hadithMigrationPlan($db);
        $token = hadithHash($report);
        if ($confirmation === null) throw new HadithRollback($report + ['confirmation' => $token]);
        if (!hash_equals($token, $confirmation)) throw new RuntimeException('Migration preview changed; create a fresh dry run');
        foreach ($report['drafts'] as $id => $draft) {
            $saved = hadithSave($db, 'hadith', $draft['record'], $draft['revision'], 'migration:editorial-drafts');
            hadithEvent($db, 'hadith', $id, $saved['revision'], 'editorial_draft_migrated', 'migration:editorial-drafts', hadithJson($draft['reviewIds']));
        }
        $report['after'] = hadithMigrationCounts($db);
        // Re-anchoring may append history. Existing rows and snapshots remain available.
        unset($report['drafts']);
        return $report;
    });
}
