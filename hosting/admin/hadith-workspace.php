<?php
declare(strict_types=1);

const HADITH_WORKSPACE_PAGE = 50;

// Target identities verified in the public library catalogue. These are review candidates only.
const HADITH_PILOT_EPISODE_CANDIDATES = [
    4 => ['seerah_episode', 's-9ca73c08c3bd/ep-8bfe17e323d8bd40', 'season-b5c528af89346d65', 45],
    10 => ['seerah_episode', 's-9ca73c08c3bd/ep-9b4f5350c00d0787', 'season-b5c528af89346d65', 49],
    34 => ['companion_story', 's-01a2e7096093/ep-d0126a374bd79de3', 'season-93bcac7be6300da8', 20],
];

function hadithWorkspaceBook(PDO $db, string $bookId, int $offset, bool $published = false): array
{
    hadithReviewMigrate($db);
    $book = hadithLatestBody($db, 'book', $bookId) ?? throw new InvalidArgumentException('Book not found: ' . $bookId);
    hadithPublishedSync($db);
    $membership = $published ? 'hadith_published_entries' : 'hadith_entry_index';
    $publishedBook = hadithPublishedBody($db, 'book', $bookId);
    $visible = $publishedBook !== null && ($publishedBook['visibility'] ?? 'visible') === 'visible';
    $counts = $db->prepare('SELECT COUNT(DISTINCT e.stable_id) AS published, COUNT(DISTINCT CASE WHEN p.eligible = 1 THEN e.stable_id END) AS readable
        FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id WHERE e.book_id = ?');
    $counts->execute([$bookId]);
    $delivery = $counts->fetch(PDO::FETCH_ASSOC);
    if (!$visible) $delivery['readable'] = 0;
    $q = $db->prepare("SELECT i.*, MIN(CASE WHEN e.edition = '' THEN e.number END) AS default_number, MIN(e.number) AS first_number,
        MAX(COALESCE(p.eligible, 0)) AS online_eligible, MAX(p.revision) AS published_in_book
        FROM $membership e JOIN hadith_items i ON i.kind = 'hadith' AND i.id = e.stable_id
        LEFT JOIN hadith_published_index p ON p.stable_id = i.id AND p.revision = i.published_revision
            AND EXISTS (SELECT 1 FROM hadith_published_entries pe WHERE pe.book_id = e.book_id AND pe.stable_id = e.stable_id)
        WHERE e.book_id = ?
        GROUP BY i.id ORDER BY CAST(COALESCE(default_number, first_number) AS INTEGER), COALESCE(default_number, first_number), i.id
        LIMIT " . HADITH_WORKSPACE_PAGE . " OFFSET " . max(0, $offset));
    $q->execute([$bookId]);
    $items = $q->fetchAll(PDO::FETCH_ASSOC);
    $sources = hadithSources($db);
    $versions = hadithPublicationSourceVersions($db);
    $look = hadithLookup($db);
    $resolve = hadithRelationshipResolver($db);
    $lookup = static function (string $kind, string $key) use ($look, $resolve): mixed {
        if ($kind !== 'target') return $look($kind, $key);
        return $resolve(...explode('|', $key, 2));
    };
    $ids = array_column($items, 'id');
    $relationships = [];
    if ($ids !== []) {
        $rel = $db->prepare("SELECT i.revision, i.status, i.published_revision, r.body FROM hadith_items i
            JOIN hadith_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.revision
            WHERE i.kind = 'relationship' AND json_extract(r.body, '$.sourceHadithId') IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $rel->execute($ids);
        foreach ($rel->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $body = json_decode($row['body'], true, 64, JSON_THROW_ON_ERROR);
            unset($row['body']);
            $target = $resolve($body['targetType'], $body['targetId']);
            $errors = hadithRelationshipPublishErrors($body, $lookup);
            foreach ($body['evidence'] as $evidence) {
                $sourceId = $evidence['sourceId'];
                if ($sourceId !== null && ($sources[$sourceId]['redistribution'] ?? '') !== 'allowed') $errors[] = 'Evidence source lacks redistribution permission: ' . $sourceId;
            }
            $relationships[$body['sourceHadithId']][] = $row + ['id' => $body['id'], 'type' => $body['targetType'],
                'target' => $body['targetId'], 'targetState' => $target, 'errors' => $errors];
        }
    }
    $inspections = $db->prepare('SELECT field_path, current, hadith_revision FROM hadith_review_inspections WHERE hadith_id = ? ORDER BY field_path');
    $rows = [];
    $policy = hadithCompletenessPolicy($db, $bookId);
    $policies = [$bookId => $policy];
    $totals = ['prepared' => 0, 'reviewed' => 0, 'rights' => 0, 'scholarly' => 0, 'language' => 0, 'structured' => 0,
        'readerStructured' => 0, 'relationshipBlocks' => 0, 'eligible' => 0, 'published' => 0];
    foreach ($items as $item) {
        $id = $item['id'];
        $revision = (int) $item[$published ? 'published_revision' : 'revision'];
        $body = hadithRevisionBody($db, 'hadith', $id, $revision) ?? throw new RuntimeException('Missing revision: ' . $id);
        if ($published) $item = ['revision' => $revision, 'content_hash' => hadithHash($body)] + $item;
        $number = $item['default_number'] ?? $item['first_number'];
        $inspections->execute([$id]);
        $inspected = [];
        foreach ($inspections->fetchAll(PDO::FETCH_ASSOC) as $field) {
            if ((int) $field['current'] === 1 && (int) $field['hadith_revision'] === $revision) $inspected[$field['field_path']] = true;
        }
        $entryReviews = hadithReviewStats($db, ['hadithId' => $id]);
        $issues = hadithEditorialBlockers($db, $id);
        $materialReady = hadithEditorialReady($db, $id, $revision, $issues);
        $decisions = hadithPublicationDecisions($db, $item, $body, $versions);
        $managed = hadithPublicationManaged($db, $body);
        $rightsErrors = hadithPublicationRightsErrors($body, $sources);
        $errors = hadithPublishErrors('hadith', $body, $lookup);
        $checks = [];
        foreach (array_unique(array_column($body['entries'], 'bookId')) as $memberBook) {
            $memberPolicy = $policies[$memberBook] ??= hadithCompletenessPolicy($db, $memberBook);
            $checks[$memberBook] = hadithCompletenessCheck($db, $memberBook, $id, $revision, $body, $issues, $memberPolicy);
        }
        $completeness = $checks[$bookId];
        $missing = array_filter(array_column($checks, 'missing'));
        $blocking = array_filter(array_column($checks, 'blocking'));
        $outside = array_filter(array_diff_key($checks, [$bookId => true]), static fn (array $check): bool => $check['blocking'] !== []);
        foreach (array_keys($outside) as $memberBook) $errors[] = 'Editorial completeness for ' . $memberBook;
        $prepared = $missing === [];
        $reviewed = $decisions['scholarly']['state'] === 'approved' && $decisions['language']['state'] === 'approved';
        $recordApproved = $item['status'] === 'approved' && $item['approved_hash'] === $item['content_hash'];
        $eligible = $recordApproved && $blocking === [] && $errors === [] && $materialReady && (!$managed
            || ($rightsErrors === [] && $reviewed && $decisions['rights']['state'] === 'approved'));
        $readable = $visible && (int) $item['online_eligible'] === 1;
        $readerBody = $readable ? ((int) $item['published_revision'] === $revision ? $body : hadithPublishedBody($db, 'hadith', $id)) : null;
        $readerStructured = $readerBody === null ? [] : hadithEditorialFields($readerBody);
        $links = $relationships[$id] ?? [];
        if ($bookId === HADITH_EDITORIAL_PILOT_BOOK && ctype_digit((string) $number) && isset(HADITH_PILOT_EPISODE_CANDIDATES[(int) $number])) {
            [$type, $target, $season, $episode] = HADITH_PILOT_EPISODE_CANDIDATES[(int) $number];
            if (!in_array($target, array_column($links, 'target'), true)) {
                $state = $resolve($type, $target);
                $links[] = ['id' => null, 'status' => 'candidate', 'type' => $type, 'target' => $target, 'targetState' => $state,
                    'candidateLocator' => ['season' => $season, 'episode' => $episode],
                    'errors' => !$state['exists'] ? ['Target requires an explicitly typed library section']
                        : (!$state['published'] ? ['Target is available to drafts only'] : [])];
            }
        }
        $structured = [];
        foreach (hadithEditorialFields($body) as $field => $entries) {
            if ($field === 'editorialEnrichment') {
                foreach ($entries as $entry) $structured[$entry['type']] = ($structured[$entry['type']] ?? 0) + 1;
            } else {
                $structured[$field] = count($entries);
            }
        }
        foreach (['prepared' => $prepared, 'reviewed' => $reviewed, 'readerStructured' => $readerStructured !== [], 'rights' => $decisions['rights']['state'] === 'approved' && $rightsErrors === [],
            'scholarly' => $decisions['scholarly']['state'] === 'approved', 'language' => $decisions['language']['state'] === 'approved',
            'structured' => $structured !== [], 'eligible' => $eligible, 'published' => $item['published_in_book'] !== null] as $key => $yes) {
            $totals[$key] += (int) $yes;
        }
        $totals['relationshipBlocks'] += count(array_filter($links, static fn (array $link): bool => $link['errors'] !== []));
        $rows[$id] = compact('item', 'number', 'body', 'inspected', 'entryReviews', 'issues', 'materialReady', 'decisions', 'managed',
            'rightsErrors', 'errors', 'prepared', 'reviewed', 'eligible', 'links', 'structured', 'completeness', 'readable', 'readerStructured');
    }
    return compact('book', 'rows', 'totals', 'sources', 'policy', 'delivery') + ['coverage' => hadithReviewCoverage($db, $bookId), 'enrolled' => hadithPublicationBookEnrolled($db, $bookId)];
}

function hadithWorkspaceSelection(mixed $posted, string $axis): array
{
    if (!is_array($posted) || $posted === [] || count($posted) > HADITH_WORKSPACE_PAGE) throw new InvalidArgumentException('Select up to 50 hadiths');
    $index = array_search($axis, HADITH_EDITORIAL_DECISIONS, true);
    if ($index === false) throw new InvalidArgumentException('Unknown decision');
    $items = [];
    foreach ($posted as $value) {
        if (!is_string($value) || preg_match('/^([a-zA-Z0-9:_.-]{1,90})\|([1-9]\d{0,8})\|([a-f0-9]{64})\|(\d{1,12})\|(\d{1,12})\|(\d{1,12})\|([a-f0-9]{64})\|(latest|published)$/D', $value, $m) !== 1
            || !hadithStableId($m[1]) || isset($items[$m[1]])) {
            throw new InvalidArgumentException('Invalid or duplicate hadith selection');
        }
        $items[$m[1]] = ['revision' => (int) $m[2], 'basis' => $axis === 'rights' ? $m[7] : $m[3], 'event' => (int) $m[4 + $index], 'target' => $m[8]];
    }
    return $items;
}

function hadithWorkspaceOffline(PDO $db, string $bookId): ?array
{
    hadithPackageMigrate($db);
    $query = $db->prepare("SELECT version FROM hadith_packages WHERE id = ? AND valid = 1 ORDER BY rowid DESC");
    $query->execute([$bookId]);
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $version) {
        $row = hadithPackageRow($db, $bookId, $version);
        if ($row !== null) return json_decode(gzdecode($row['body']), true, 64, JSON_THROW_ON_ERROR);
    }
    return null;
}

function hadithAdminWorkspacePreview(PDO $db, array $user): array
{
    unset($_SESSION['hadith_workspace_preview']);
    $axis = field('axis');
    hadithAssertHuman($user, $axis === 'rights' ? ['owner'] : HADITH_ROLES_REVIEW);
    $items = hadithWorkspaceSelection($_POST['workspace_items'] ?? null, $axis);
    $bookId = field('book');
    $decision = field('decision');
    $note = field('note');
    if (!hadithId($bookId) || !in_array($decision, ['approved', 'changes_required'], true) || trim($note) === '' || mb_strlen($note) > 1000) {
        throw new InvalidArgumentException('Select a decision and give a documented rationale');
    }
    $rows = [];
    $sources = hadithSources($db);
    $versions = hadithPublicationSourceVersions($db);
    foreach ($items as $id => $selected) {
        [$item, $body] = hadithPublicationSelection($db, $bookId, $id, $selected);
        $current = hadithPublicationDecisions($db, $item, $body, $versions)[$axis];
        if ($current['event'] !== $selected['event'] || !hash_equals($current['basis'], $selected['basis'])) {
            throw new InvalidArgumentException('Revision, decision or source rights changed: ' . $id);
        }
        $rows[$id] = ['body' => $body, 'revision' => $selected['revision'], 'status' => $current['state'], 'target' => $selected['target'],
            'sources' => array_intersect_key($sources, array_flip(hadithRecordSourceIds($body))),
            'rightsErrors' => hadithPublicationRightsErrors($body, $sources)];
    }
    $token = bin2hex(random_bytes(24));
    $_SESSION['hadith_workspace_preview'] = compact('bookId', 'items', 'axis', 'decision', 'note', 'token')
        + ['actor' => hadithActor($user), 'expires' => time() + 900];
    return compact('rows', 'axis', 'decision', 'note', 'token');
}
