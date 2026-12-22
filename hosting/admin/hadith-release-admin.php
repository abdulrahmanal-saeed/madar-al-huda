<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-feed.php';

/** One filter definition for the paged editor and the across-page selection. */
function hadithAdminFilters(array $input): array
{
    $map = ['status' => 'status', 'book' => 'bookId', 'q' => 'query', 'narrator' => 'narrator', 'source' => 'source',
        'topic' => 'topic', 'chapter' => 'chapter', 'text' => 'text', 'missing' => 'missing'];
    $filters = [];
    foreach ($map as $key => $field) {
        $filters[$field] = is_string($input[$key] ?? null) ? mb_substr($input[$key], 0, 100) : null;
    }
    if ($filters['status'] === 'draft') $filters['lifecycle'] = 'draft';
    return $filters;
}

/** Freeze the exact revisions when the owner requests a preview. */
function hadithReleaseSelection(PDO $db, array $request, string $operation): array
{
    $scope = $request['release_scope'] ?? '';
    $items = [];
    $add = static function (array $row) use (&$items, $operation): void {
        if ($operation === 'withdraw' ? $row['published_revision'] === null
            : ($row['status'] === 'archived' || (int) $row['published_revision'] === (int) $row['revision'])) return;
        $items[] = ['kind' => $row['kind'], 'id' => $row['id'], 'revision' => (int) $row['revision']];
    };
    if ($scope === 'filtered') {
        foreach (hadithList($db, 'hadith', hadithAdminFilters(is_array($request['release_filter'] ?? null) ? $request['release_filter'] : []), 0)['rows'] as $row) $add($row);
    } elseif ($scope === 'books' && $operation === 'publish') {
        $books = hadithAdminBulkItems($request['items'] ?? null);
        $ids = [];
        foreach ($books as $book) {
            $row = $book['kind'] === 'book' ? hadithItem($db, 'book', $book['id']) : null;
            if ($row === null || (int) $row['revision'] !== $book['revision']) throw new RuntimeException('A selected book changed');
            if ($row['status'] === 'archived') throw new InvalidArgumentException('Restore the withdrawn book individually first: ' . $book['id']);
            $ids[] = $book['id'];
            $add($row);
        }
        if ($ids === []) throw new InvalidArgumentException('اختر كتابًا أولًا.');
        foreach (hadithList($db, 'chapter', [], 0)['rows'] as $chapter) {
            $body = hadithRevisionBody($db, 'chapter', $chapter['id'], (int) $chapter['revision']);
            if (in_array($body['bookId'], $ids, true)) $add($chapter);
        }
        // Keep already-published hadiths in this scope so their new eligible relationships can be selected as well.
        foreach (hadithList($db, 'hadith', ['bookIds' => $ids], 0)['rows'] as $row) {
            if ($row['status'] !== 'archived') $items[] = ['kind' => 'hadith', 'id' => $row['id'], 'revision' => (int) $row['revision']];
        }
    } else {
        $items = hadithAdminBulkItems($request['items'] ?? null);
    }
    if ($scope === 'filtered' && $operation === 'publish' && ($request['include_relationships'] ?? '') === 'yes') {
        $items = [];
        foreach (hadithList($db, 'hadith', hadithAdminFilters(is_array($request['release_filter'] ?? null) ? $request['release_filter'] : []), 0)['rows'] as $row) {
            if ($row['status'] !== 'archived') $items[] = ['kind' => 'hadith', 'id' => $row['id'], 'revision' => (int) $row['revision']];
        }
    }
    if ($operation === 'publish' && ($request['include_relationships'] ?? '') === 'yes') {
        $ids = [];
        foreach ($items as $item) if ($item['kind'] === 'hadith') $ids[$item['id']] = true;
        foreach (hadithList($db, 'relationship', [], 0)['rows'] as $row) {
            if ($row['status'] === 'archived' || (int) $row['published_revision'] === (int) $row['revision']) continue;
            $body = hadithRevisionBody($db, 'relationship', $row['id'], (int) $row['revision']);
            if (isset($ids[$body['sourceHadithId']])) $add($row);
        }
    }
    $unique = [];
    foreach ($items as $row) {
        $key = $row['kind'] . ':' . $row['id'];
        if (isset($unique[$key]) && $unique[$key] !== $row) throw new InvalidArgumentException('Conflicting selected revisions');
        $unique[$key] = $row;
    }
    $items = array_values($unique);
    $order = ['book' => 0, 'chapter' => 1, 'topic' => 2, 'hadith' => 3, 'relationship' => 4];
    usort($items, static fn (array $left, array $right): int => [$order[$left['kind']], $left['id']] <=> [$order[$right['kind']], $right['id']]);
    return $items;
}

/** Preview runs the very same transitions in a rolled-back transaction. */
function hadithReleaseRun(PDO $db, array $user, array $items, string $operation, ?string $confirmation = null): array
{
    hadithAssertHuman($user, HADITH_ROLES_REVIEW);
    if (!in_array($operation, ['publish', 'withdraw'], true)) throw new InvalidArgumentException('Unknown publication action');
    hadithReviewMigrate($db);
    hadithFeedMigrate($db);
    return hadithTx($db, static function () use ($db, $user, $items, $operation, $confirmation): array {
        $report = ['operation' => $operation, 'changed' => [], 'blocked' => [], 'warnings' => [], 'unchanged' => 0];
        $sources = hadithPublicationSourceVersions($db);
        $readable = null;
        foreach ($items as $item) {
            ['kind' => $kind, 'id' => $id, 'revision' => $revision] = $item;
            $key = $kind . ':' . $id;
            $row = hadithItem($db, $kind, $id);
            if ($row === null || (int) $row['revision'] !== $revision) {
                $report['blocked'][$key] = ['Revision changed; refresh the selection'];
                continue;
            }
            if ($operation === 'publish' && (int) $row['published_revision'] === $revision) {
                $report['unchanged']++;
                continue;
            }
            if ($operation === 'publish' && $kind === 'hadith') {
                $body = hadithRevisionBody($db, $kind, $id, $revision);
                $missing = [];
                foreach (['narrator', 'explanation', 'benefits', 'grading'] as $field) {
                    if (hadithMatchesAdvanced($body, ['missing' => $field])) $missing[] = $field;
                }
                $warnings = [];
                if ($missing !== []) $warnings[] = ['text' => 'Optional fields missing: ' . implode(', ', $missing), 'material' => false];
                foreach (hadithEditorialBlockers($db, $id) as $issue) {
                    $warnings[] = ['text' => implode(' · ', [$issue['severity'], $issue['issue_type'], $issue['field_path'], $issue['id']]), 'material' => true];
                }
                foreach ($body['editorialWarnings'] ?? [] as $warning) {
                    $warnings[] = ['text' => $warning['note']['ar'] . ' / ' . $warning['note']['en'], 'material' => true];
                }
                if ($warnings !== []) $report['warnings'][$key] = $warnings;
            }
            if ($operation === 'publish' && $kind === 'relationship') {
                if ($readable === null) {
                    hadithPublishedSync($db);
                    $readable = hadithRelationshipReadableHadiths($db);
                }
                $relationship = hadithRevisionBody($db, $kind, $id, $revision);
                if (!isset($readable[$relationship['sourceHadithId']])
                    || ($relationship['targetType'] === 'hadith' && !isset($readable[$relationship['targetId']]))) {
                    $report['blocked'][$key] = ['Relationship source or target hadith is unavailable in the public library'];
                    continue;
                }
            }
            try {
                hadithTransition($db, $user, $kind, $id, $operation === 'publish' ? 'publish_direct' : 'archive', $revision);
                $report['changed'][$key] = ['revision' => $revision, 'previous' => $row['published_revision'], 'status' => $row['status']];
            } catch (InvalidArgumentException $error) {
                $report['blocked'][$key] = explode(' · ', $error->getMessage());
            }
        }
        $token = hadithHash([hadithActor($user), $items, $sources, $report]);
        if ($confirmation === null) throw new HadithRollback($report + ['confirmation' => $token]);
        if (!hash_equals($token, $confirmation)) throw new InvalidArgumentException('تغيّرت نتيجة المعاينة. راجع الاختيار مرة أخرى.');
        if ($report['changed'] !== []) {
            hadithPublishedSync($db);
            // Other books can embed links to these records. The builder versions only packages whose contents changed.
            $report['packages'] = hadithBuildPackages($db, $user);
        }
        return $report;
    });
}

/** The release as the publication gate runs it: the frozen selection of the session, through the very same function. */
function hadithReleaseGate(array $user, array $frozen): array
{
    return m1HadithSpec('hadith_release_commit', $frozen['operation'] === 'withdraw' ? 'withdraw' : 'bulk', $frozen['token'], $frozen['items'],
        static fn (PDO $db): array => hadithReleaseRun($db, $user, $frozen['items'], $frozen['operation'], $frozen['confirmation']),
        ['request' => [$frozen['items'], $frozen['operation'], $frozen['confirmation']], 'form' => ['action' => 'hadith_release_commit', 'release_token' => $frozen['token']], 'always' => true]);
}

function hadithAdminReleasePreview(PDO $db, array $user): array
{
    hadithAssertHuman($user, HADITH_ROLES_REVIEW);
    unset($_SESSION['hadith_release_preview']);
    $operation = field('release_operation') === 'withdraw' || field('withdraw_selection') === 'yes' ? 'withdraw' : 'publish';
    $items = hadithReleaseSelection($db, $_POST, $operation);
    $preview = hadithReleaseRun($db, $user, $items, $operation);
    $token = bin2hex(random_bytes(24));
    $_SESSION['hadith_release_preview'] = ['token' => $token, 'actor' => hadithActor($user),
        'expires' => time() + 900, 'items' => $items, 'operation' => $operation, 'confirmation' => $preview['confirmation']];
    unset($preview['confirmation']);
    // The before/after of the feed and the single-use confirmation; nothing to confirm when nothing would change.
    $gate = $preview['changed'] === [] ? null : m1PublishPrepare($db, $user, hadithReleaseGate($user, $_SESSION['hadith_release_preview']));
    return $preview + ['token' => $token, 'm4' => $gate];
}

function hadithAdminReleaseCommit(PDO $db, array $user): array
{
    $preview = $_SESSION['hadith_release_preview'] ?? [];
    if (($preview['actor'] ?? null) !== hadithActor($user) || $preview['expires'] < time()
        || !hash_equals($preview['token'], field('release_token'))) throw new InvalidArgumentException('أعد معاينة النشر.');
    $report = m1PublishRun($db, $user, hadithReleaseGate($user, $preview));
    unset($_SESSION['hadith_release_preview']);
    return $report;
}
