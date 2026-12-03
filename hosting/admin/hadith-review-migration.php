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

/**
 * Actual Dehlawi phase 4/5 reviews used separate language rows and packed lists.
 * Interpret only the known first-party groups, never arbitrary research or third-party wording.
 * Each candidate retains the private originating review IDs in the conversion event.
 */
function hadithMigrationLegacyCandidates(PDO $db, array $row, array $sources): ?array
{
    $group = $row['group_id'];
    $category = $row['category'];
    $source = 'madar-hadith-glossary';
    if ($row['source_id'] !== $source || !in_array($row['hadith_id'], array_map(
        static fn (int $n): string => 'mh:forty-hadith-shah-waliullah-' . $n, range(1, 40)), true)
        || !(($group === 'phase-4-dehlawi' && $category === 'words')
            || ($group === 'phase-5-dehlawi' && in_array($category, ['explanation', 'benefits'], true)))) return null;
    $valid = static fn (array $r): bool => $r['source_id'] === $source
        && $r['rights_status'] !== 'restricted' && !in_array($r['status'], ['rejected', 'stale'], true)
        && $r['issue_type'] === 'style_improvement' && hadithReviewTargetCurrent($db, $r)['current'];
    if (!$valid($row) || hadithReviewSourceProvenance($source, $sources) !== 'first_party'
        || ($sources[$source]['redistribution'] ?? '') !== 'allowed'
        || ($sources[$source]['modification'] ?? '') !== 'allowed') {
        return ['restricted', 'Legacy proposal is not current or its first-party rights are unavailable', null, [], []];
    }
    $ids = [$row['id']];
    $pair = ['ar' => trim($row['suggested_ar']), 'en' => trim($row['suggested_en'])];
    $citation = 'Madar Al-Huda independent editorial draft / مسودة مدار الهدى التحريرية المستقلة — ' . $row['hadith_id'] . ' — ' . $category;
    // This is an authorship citation, not an external scholarly citation. Original external leads stay in the private archive.
    $refs = [['sourceId' => $source, 'citation' => $citation]];
    $base = 'migrated-' . substr(hash('sha256', $row['id']), 0, 24);
    if ($category === 'explanation') {
        $query = $db->prepare("SELECT * FROM hadith_reviews WHERE hadith_id = ? AND group_id = ? AND category = 'explanation' AND field_path IN ('explanation.ar','explanation.en') ORDER BY seq");
        $query->execute([$row['hadith_id'], $group]);
        $peers = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($peers) !== 2 || array_column($peers, 'field_path') !== ['explanation.ar', 'explanation.en']
            || !$valid($peers[0]) || !$valid($peers[1])
            || trim($peers[0]['suggested_ar']) === '' || trim($peers[0]['suggested_en']) !== ''
            || trim($peers[1]['suggested_en']) === '' || trim($peers[1]['suggested_ar']) !== '') {
            return ['archive', 'No unique current Arabic/English explanation pair', null, [], []];
        }
        if ($row['id'] !== $peers[0]['id']) return ['archive', 'Paired explanation evaluated with the Arabic review', null, [], []];
        $ids = array_column($peers, 'id');
        $pair = ['ar' => trim($peers[0]['suggested_ar']), 'en' => trim($peers[1]['suggested_en'])];
        return ['convert', 'Combined independent bilingual explanation; not a scholarly approval', 'editorialEnrichment', [
            ['id' => $base, 'type' => 'explanation', 'text' => $pair, 'origin' => 'madar_original', 'references' => $refs]], $ids];
    }
    if ($category === 'benefits' && $row['field_path'] === 'benefits') {
        $ar = array_map('trim', explode('؛', $pair['ar']));
        $en = array_map('trim', explode(';', $pair['en']));
        if (count($ar) !== 2 || count($en) !== 2 || in_array('', [...$ar, ...$en], true)) {
            return ['archive', 'Packed benefits do not contain two aligned bilingual entries', null, [], []];
        }
        $values = [];
        foreach ($ar as $i => $part) $values[] = ['id' => $base . '-' . ($i + 1), 'type' => 'benefit',
            'text' => ['ar' => $part, 'en' => $en[$i]], 'origin' => 'madar_original', 'references' => $refs];
        return ['convert', 'Split two independent bilingual benefits', 'editorialEnrichment', $values, $ids];
    }
    if ($category === 'words' && $row['field_path'] === 'words') {
        $ar = preg_split('/\R/u', $pair['ar']);
        $en = preg_split('/\R/u', $pair['en']);
        if (count($ar) !== count($en) || count($ar) < 1 || count($ar) > 10) {
            return ['archive', 'Packed glossary lines cannot be aligned', null, [], []];
        }
        $values = [];
        $terms = [];
        foreach ($ar as $i => $line) {
            if (preg_match('/^([^:\n]{1,200}):\s*(.+)$/u', trim($line), $a) !== 1
                || preg_match('/^([^:\n]{1,200}):\s*(.+)$/u', trim($en[$i]), $e) !== 1
                || trim($a[1]) !== trim($e[1]) || preg_match('/^[\p{Arabic}\p{M}\s-]+$/u', trim($a[1])) !== 1
                || trim($a[2]) === '' || trim($e[2]) === '') {
                return ['archive', 'Glossary headwords or meanings are ambiguous', null, [], []];
            }
            $term = trim($a[1]);
            $key = hadithEditorialTermKey($term);
            if (isset($terms[$key])) return ['conflict', 'Repeated glossary headword in the proposal', null, [], []];
            $terms[$key] = true;
            $values[] = ['id' => $base . '-' . ($i + 1), 'word' => $term,
                'meaning' => ['ar' => trim($a[2]), 'en' => trim($e[2])], 'sourceId' => $source, 'references' => $refs];
        }
        return ['convert', 'Split explicitly aligned first-party glossary entries', 'editorialGlossary', $values, $ids];
    }
    return ['archive', 'Unexpected legacy field', null, [], []];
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
        $legacy = $item === null ? null : hadithMigrationLegacyCandidates($db, $row, $sources);
        $decision = $item === null ? ['archive', 'Hadith record unavailable'] : ($legacy ?? hadithMigrationProposal($db, $row, $sources, $original));
        [$status, $reason] = $decision;
        $field = $decision[2] ?? null;
        $annotation = $decision[3] ?? null;
        $candidates = $legacy !== null ? ($annotation ?? []) : ($annotation === null ? [] : [$annotation]);
        $reviewIds = $legacy !== null ? ($decision[4] ?? []) : [$row['id']];
        if ($status === 'convert') {
            $next = $body;
            $added = 0;
            foreach ($candidates as $value) {
                $duplicate = null;
                if ($field === 'editorialGlossary') $duplicate = hadithMigrationDuplicate($field, $value, [], $next);
                foreach ($next[$field] ?? [] as $candidate) $duplicate ??= hadithMigrationDuplicate($field, $value, $candidate, $next);
                if (($value['type'] ?? '') === 'explanation' && $next['explanation'] === $value['text']) $duplicate ??= 'duplicate';
                if (($value['type'] ?? '') === 'benefit') {
                    foreach ($next['benefits'] as $benefit) if ($benefit['text'] === $value['text']) $duplicate ??= 'duplicate';
                }
                if ($duplicate === 'conflict') {
                    $status = 'conflict';
                    $reason = 'The destination already has different content';
                    break;
                }
                if ($duplicate === 'duplicate') continue;
                $next[$field][] = $value;
                $added++;
            }
            if ($status === 'convert' && $added === 0) {
                $status = 'duplicate';
                $reason = 'The destination already contains this content';
            }
            if ($status === 'convert') {
                try {
                    $normalized = hadithEditorialNormalize($next);
                    $next[$field] = $normalized[$field];
                    $draft = $report['drafts'][$id] ?? ['revision' => (int) $item['revision'], 'reviewIds' => []];
                    $report['drafts'][$id] = array_replace($draft, ['record' => $next,
                        'reviewIds' => array_values(array_unique([...$draft['reviewIds'], ...$reviewIds]))]);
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
