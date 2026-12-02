<?php
declare(strict_types=1);

const HADITH_PRIVATE_DECISIONS = ['in_review', 'approved', 'needs_changes', 'rejected', 'resolved'];
const HADITH_REVIEW_MATERIAL = ['madar_original', 'third_party_verbatim', 'third_party_adapted'];

// Ownership is registered by exact source ID, independent of licences or display names.
const HADITH_REVIEW_FIRST_PARTY_SOURCES = ['madar-hadith-glossary'];

function hadithReviewSourceProvenance(?string $id, array $sources): string
{
    if ($id === null) return 'unattributed';
    if (!isset($sources[$id])) return 'unregistered';
    return in_array($id, HADITH_REVIEW_FIRST_PARTY_SOURCES, true) ? 'first_party' : 'third_party';
}

function hadithReviewBatchSelection(mixed $posted): array
{
    if (!is_array($posted) || $posted === [] || count($posted) > 50) throw new InvalidArgumentException('Select one to fifty private reviews');
    $items = [];
    foreach ($posted as $value) {
        if (!is_string($value) || preg_match('/^(rv-[a-z0-9][a-z0-9-]{2,60})\|([1-9]\d{0,8})$/D', $value, $match) !== 1 || isset($items[$match[1]])) {
            throw new InvalidArgumentException('Invalid or duplicate review selection');
        }
        $items[$match[1]] = (int) $match[2];
    }
    return $items;
}

function hadithReviewBatchPlan(PDO $db, array $user, array $items, string $operation, string $decision, string $origin, string $note): array
{
    hadithReviewMigrate($db);
    if ($operation === 'rights') {
        hadithAssertHuman($user, ['owner']);
        if (!in_array($decision, HADITH_REVIEW_RIGHTS, true) || !in_array($origin, HADITH_REVIEW_MATERIAL, true)) {
            throw new InvalidArgumentException('Select a rights decision and the provenance of the proposed wording');
        }
    } elseif ($operation === 'review' && in_array($decision, HADITH_PRIVATE_DECISIONS, true)) {
        hadithAssertHuman($user, HADITH_REVIEW_STEP_ROLES[$decision]);
    } else {
        throw new InvalidArgumentException('Invalid review decision');
    }
    if ($items === [] || count($items) > 50 || trim($note) === '' || mb_strlen($note) > 1000) {
        throw new InvalidArgumentException('Select up to 50 reviews and provide a documented basis');
    }
    $sources = hadithSources($db);
    $versions = hadithPublicationSourceVersions($db);
    $plan = [];
    foreach ($items as $id => $revision) {
        $row = hadithReviewRow($db, $id);
        if ($row === null || (int) $row['review_revision'] !== $revision) throw new InvalidArgumentException('Review revision changed: ' . $id);
        $review = hadithReviewAuthored($row);
        $target = hadithReviewTargetCurrent($db, $row);
        $body = hadithLatestBody($db, 'hadith', $row['hadith_id']) ?? [];
        $ids = array_unique(array_filter([...hadithRecordSourceIds($body), $review['sourceId'], ...array_column($review['references'], 'sourceId')]));
        $facts = [];
        foreach ($ids as $sourceId) {
            $facts[$sourceId] = ['revision' => $versions[$sourceId] ?? null, 'record' => $sources[$sourceId] ?? null,
                'provenance' => hadithReviewSourceProvenance($sourceId, $sources)];
        }
        $materialId = $review['sourceId'];
        $materialProvenance = hadithReviewSourceProvenance($materialId, $sources);
        if ($operation === 'rights' && $decision === 'permitted') {
            if (!$target['current'] || in_array($row['status'], ['stale', 'rejected'], true)) {
                throw new InvalidArgumentException('Review is no longer current and usable: ' . $id);
            }
            $accepted = $origin === 'madar_original'
                ? in_array($materialProvenance, ['unattributed', 'first_party'], true) : $materialProvenance === 'third_party';
            if (!$accepted) {
                throw new InvalidArgumentException('The proposed wording’s source does not match the declared provenance: ' . $id);
            }
            if ($materialId !== null) {
                $usage = $origin === 'third_party_adapted' ? 'adapted' : 'verbatim';
                $errors = hadithEditorialMaterialErrors($usage, [$materialId], $sources);
                if ($errors !== []) throw new InvalidArgumentException($id . ': ' . implode(' · ', $errors));
            }
        }
        if ($operation === 'review') {
            if (!in_array($decision, HADITH_REVIEW_TRANSITIONS[$row['status']] ?? [], true)) {
                throw new InvalidArgumentException('Review is not in a state that allows this decision: ' . $id);
            }
            if (in_array($decision, ['approved', 'resolved'], true) && $row['rights_status'] === 'restricted') {
                throw new InvalidArgumentException('The proposed wording has restricted rights: ' . $id);
            }
            if (in_array($decision, ['approved', 'resolved', 'in_review'], true) && !$target['current']) {
                throw new InvalidArgumentException('Review target is no longer current: ' . $id);
            }
        }
        $plan[$id] = ['revision' => $revision, 'hadithRevision' => (int) (hadithItem($db, 'hadith', $row['hadith_id'])['revision'] ?? 0), 'review' => $review, 'status' => $row['status'],
            'current' => $target['resolved']['value'] ?? null, 'sources' => $facts, 'materialProvenance' => $materialProvenance];
    }
    return $plan;
}

function hadithReviewBatchCommit(PDO $db, array $user, array $preview): void
{
    hadithReviewMigrate($db);
    hadithTx($db, static function () use ($db, $user, $preview): void {
        ['items' => $items, 'operation' => $op, 'decision' => $decision, 'origin' => $origin, 'note' => $note, 'hash' => $hash] = $preview;
        $plan = hadithReviewBatchPlan($db, $user, $items, $op, $decision, $origin, $note);
        if (!hash_equals($hash, hadithHash($plan))) throw new InvalidArgumentException('Reviews, underlying content or source permissions changed; preview the selection again');
        foreach ($items as $id => $revision) {
            if ($op === 'rights') {
                hadithReviewSetRights($db, $user, $id, $decision, $revision, $note, ['origin' => $origin, 'materialProvenance' => $plan[$id]['materialProvenance'],
                    'sources' => array_map(static fn (array $source): ?int => $source['revision'], $plan[$id]['sources'])]);
            } else {
                $result = hadithReviewTransition($db, $user, $id, $decision, $revision, $note);
                if (($result['stale'] ?? false) === true) throw new InvalidArgumentException('Review became stale: ' . $id);
            }
        }
    });
}

function hadithAdminReviewBatchPreview(PDO $db, array $user): array
{
    unset($_SESSION['hadith_review_batch']);
    $items = hadithReviewBatchSelection($_POST['review_items'] ?? null);
    $operation = field('review_operation');
    $decision = field($operation === 'rights' ? 'rights' : 'review_decision');
    $origin = field('origin');
    $note = field('note');
    $plan = hadithReviewBatchPlan($db, $user, $items, $operation, $decision, $origin, $note);
    $token = bin2hex(random_bytes(24));
    $_SESSION['hadith_review_batch'] = compact('items', 'operation', 'decision', 'origin', 'note', 'token')
        + ['hash' => hadithHash($plan), 'actor' => hadithActor($user), 'expires' => time() + 900];
    return compact('operation', 'decision', 'origin', 'note', 'plan', 'token');
}
