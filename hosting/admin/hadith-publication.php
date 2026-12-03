<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-completeness.php';

const HADITH_EDITORIAL_PILOT_BOOK = 'forty-hadith-shah-waliullah';
const HADITH_EDITORIAL_DECISIONS = ['scholarly', 'language', 'rights'];

/** The pilot and any books explicitly enrolled by the owner use the same release gate. */
function hadithPublicationManaged(PDO $db, array $body): bool
{
    if (!empty($body['editorialEnrichment'])) return true;
    foreach (array_unique(array_column($body['entries'], 'bookId')) as $bookId) {
        if ($bookId === HADITH_EDITORIAL_PILOT_BOOK || hadithPublicationBookEnrolled($db, $bookId)) return true;
    }
    return false;
}

function hadithPublicationBookEnrolled(PDO $db, string $bookId): bool
{
    if ($bookId === HADITH_EDITORIAL_PILOT_BOOK) return true;
    $query = $db->prepare("SELECT 1 FROM hadith_events WHERE kind = 'book' AND item_id = ? AND event = 'editorial_workflow_enrolled' LIMIT 1");
    $query->execute([$bookId]);
    return (bool) $query->fetchColumn();
}

function hadithPublicationEnroll(PDO $db, array $user, string $bookId, int $revision): void
{
    hadithAssertHuman($user, ['owner']);
    hadithTx($db, static function () use ($db, $user, $bookId, $revision): void {
        $book = hadithItem($db, 'book', $bookId);
        if ($book === null || (int) $book['revision'] !== $revision) throw new InvalidArgumentException('Book revision changed');
        if (!hadithPublicationBookEnrolled($db, $bookId)) {
            hadithEvent($db, 'book', $bookId, $revision, 'editorial_workflow_enrolled', hadithActor($user));
        }
    });
}

/** The source revision prevents an earlier clearance from being revived by a later licence edit. */
function hadithPublicationSourceVersions(PDO $db): array
{
    return $db->query("SELECT id, revision FROM hadith_items WHERE kind = 'source'")->fetchAll(PDO::FETCH_KEY_PAIR);
}

function hadithPublicationRightsBasis(array $body, array $sourceVersions): string
{
    $facts = [];
    foreach (hadithRecordSourceIds($body) as $id) $facts[$id] = (int) ($sourceVersions[$id] ?? 0);
    return hadithHash([$body, $facts]);
}

function hadithPublicationRightsErrors(array $body, array $sources): array
{
    $errors = [];
    $required = ['text'];
    if ($body['text']['en'] !== '' || $body['intro']['en'] !== '') $required[] = 'translation';
    if ($body['explanation']['ar'] !== '' || $body['explanation']['en'] !== '') $required[] = 'explanation';
    foreach ($required as $field) {
        if (!isset($body['sources'][$field])) $errors[] = 'Missing source for ' . $field;
    }
    foreach (['benefits', 'words'] as $list) {
        foreach ($body[$list] as $index => $entry) {
            if (!isset($entry['sourceId'])) $errors[] = 'Missing source for ' . $list . '[' . $index . ']';
        }
    }
    foreach (hadithRecordSourceIds($body) as $id) {
        if (($sources[$id]['redistribution'] ?? '') !== 'allowed') $errors[] = 'Source ' . $id . ' lacks redistribution permission';
    }
    foreach ($body['editorialEnrichment'] ?? [] as $row) {
        if ($row['origin'] === 'third_party') {
            $errors = [...$errors, ...hadithEditorialMaterialErrors($row['usage'], $row['materialSourceIds'], $sources)];
        }
    }
    return array_values(array_unique($errors));
}

function hadithPublicationDecision(PDO $db, string $id, int $revision, string $axis, string $basis): array
{
    $query = $db->prepare("SELECT id, note FROM hadith_events WHERE kind = 'hadith' AND item_id = ? AND revision = ? AND event = ? ORDER BY id DESC LIMIT 1");
    $query->execute([$id, $revision, 'editorial_' . $axis]);
    $event = $query->fetch(PDO::FETCH_ASSOC);
    if ($event === false) return ['state' => 'pending', 'event' => 0];
    $decision = json_decode((string) $event['note'], true, 8, JSON_THROW_ON_ERROR);
    return ['state' => $decision['basis'] === $basis ? $decision['decision'] : 'outdated', 'event' => (int) $event['id']];
}

/** Resolve the exact selected revision while preserving the distinction between the two item pointers. */
function hadithPublicationSelection(PDO $db, string $bookId, string $id, array $selection): array
{
    $item = hadithItem($db, 'hadith', $id);
    $revision = $selection['revision'];
    $pointer = match ($selection['target'] ?? 'latest') {
        'latest' => 'revision',
        'published' => 'published_revision',
        default => throw new InvalidArgumentException('Invalid revision target'),
    };
    if ($item === null || (int) $item[$pointer] !== $revision || $revision < 1) {
        throw new InvalidArgumentException('Hadith revision changed: ' . $id);
    }
    $body = hadithRevisionBody($db, 'hadith', $id, $revision);
    if ($body === null || !in_array($bookId, array_column($body['entries'], 'bookId'), true)) {
        throw new InvalidArgumentException('Hadith is outside this book: ' . $id);
    }
    return [['revision' => $revision, 'content_hash' => hadithHash($body)] + $item, $body];
}

function hadithPublicationRecordDecisions(PDO $db, array $user, string $bookId, array $selection, string $axis, string $decision, string $note): void
{
    if (!in_array($axis, HADITH_EDITORIAL_DECISIONS, true) || !in_array($decision, ['approved', 'changes_required'], true)
        || trim($note) === '' || mb_strlen($note) > 1000 || $selection === [] || count($selection) > 50) {
        throw new InvalidArgumentException('Choose up to 50 revisions, a decision and a documented rationale');
    }
    hadithAssertHuman($user, $axis === 'rights' ? ['owner'] : HADITH_ROLES_REVIEW);
    hadithTx($db, static function () use ($db, $user, $bookId, $selection, $axis, $decision, $note): void {
        $sources = $axis === 'rights' ? hadithSources($db) : [];
        $versions = $axis === 'rights' ? hadithPublicationSourceVersions($db) : [];
        $publishedSelections = [];
        foreach ($selection as $id => $selectionRow) {
            [$item, $body] = hadithPublicationSelection($db, $bookId, $id, $selectionRow);
            $revision = $selectionRow['revision'];
            if ($revision === (int) $item['published_revision']) $publishedSelections[$id] = $revision;
            $basis = $axis === 'rights' ? hadithPublicationRightsBasis($body, $versions) : $item['content_hash'];
            if (!hash_equals($basis, $selectionRow['basis'])) throw new InvalidArgumentException('Content or sources changed: ' . $id);
            $current = hadithPublicationDecision($db, $id, $revision, $axis, $basis);
            if ($current['event'] !== $selectionRow['event']) throw new InvalidArgumentException('An editorial decision changed: ' . $id);
            if ($axis === 'rights' && $decision === 'approved' && ($errors = hadithPublicationRightsErrors($body, $sources)) !== []) {
                throw new InvalidArgumentException(implode(' · ', $errors));
            }
            $audit = ['basis' => $basis, 'decision' => $decision, 'note' => trim($note)];
            if ($axis === 'rights') $audit['sourceRevisions'] = array_intersect_key($versions, array_flip(hadithRecordSourceIds($body)));
            hadithEvent($db, 'hadith', $id, $revision, 'editorial_' . $axis, hadithActor($user), hadithJson($audit));
        }
        if ($publishedSelections !== [] && $db->query("SELECT 1 FROM sqlite_master WHERE name = 'hadith_feed_meta'")->fetchColumn()) {
            if ($decision === 'changes_required') {
                // Remove affected rows from public reads in the same transaction as the withdrawal.
                $hide = $db->prepare('UPDATE hadith_published_index SET eligible = 0 WHERE stable_id = ? AND revision = ?');
                foreach ($publishedSelections as $id => $revision) $hide->execute([$id, $revision]);
            }
            $db->exec("DELETE FROM hadith_feed_meta WHERE k = 'rights'");
        }
    });
}

function hadithPublicationDecisions(PDO $db, array $item, array $body, array $versions): array
{
    $result = [];
    foreach (HADITH_EDITORIAL_DECISIONS as $axis) {
        $basis = $axis === 'rights' ? hadithPublicationRightsBasis($body, $versions) : $item['content_hash'];
        $result[$axis] = ['basis' => $basis]
            + hadithPublicationDecision($db, $item['id'], (int) $item['revision'], $axis, $basis);
    }
    return $result;
}

/** For revisions carrying a managed release event, return the manifest withdrawal reason, or null when cleared. */
function hadithPublicationReleaseBlock(PDO $db, string $id, int $revision, array $body, array $versions): ?string
{
    if (hadithPublicationDecision($db, $id, $revision, 'rights', hadithPublicationRightsBasis($body, $versions))['state'] !== 'approved') {
        return 'rights_changed';
    }
    $contentHash = hadithHash($body);
    foreach (['scholarly', 'language'] as $axis) {
        if (hadithPublicationDecision($db, $id, $revision, $axis, $contentHash)['state'] !== 'approved') return 'editorial_clearance_changed';
    }
    return null;
}

/** Validate publication rights and dependencies without requiring an editorial decision. */
function hadithDirectPublicationErrors(PDO $db, string $kind, array $body): array
{
    $errors = hadithPublishErrors($kind, $body, hadithLookup($db));
    if ($kind === 'hadith') {
        foreach ($body['entries'] as $entry) {
            if ($entry['chapterId'] !== null
                && (hadithPublishedBody($db, 'chapter', $entry['chapterId'])['bookId'] ?? null) !== $entry['bookId']) {
                $errors[] = 'Chapter does not belong to book: ' . $entry['chapterId'];
            }
        }
        return array_values(array_unique([...$errors, ...hadithPublicationRightsErrors($body, hadithSources($db))]));
    }
    if ($kind === 'relationship') {
        foreach ($body['evidence'] as $evidence) {
            $id = $evidence['sourceId'] ?? null;
            if ($id !== null && (hadithLatestBody($db, 'source', $id)['redistribution'] ?? '') !== 'allowed') {
                $errors[] = 'Evidence source lacks redistribution permission: ' . $id;
            }
        }
    }
    return $errors;
}

/** The last release type distinguishes historical clearances from direct publication. */
function hadithReleaseEventSql(string $id, string $revision): string
{
    return "(SELECT event FROM hadith_events WHERE kind = 'hadith' AND item_id = $id AND revision = $revision
        AND event IN ('editorial_release', 'direct_release') ORDER BY id DESC LIMIT 1)";
}

function hadithReleaseRestriction(PDO $db, string $event, string $id, int $revision, array $body, array $sources, array $versions): ?string
{
    if ($event === 'direct_release') return hadithPublicationRightsErrors($body, $sources) === [] ? null : 'rights_changed';
    return hadithPublicationReleaseBlock($db, $id, $revision, $body, $versions);
}
