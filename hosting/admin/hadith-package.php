<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-storage.php';

/*
 * Builds the offline data packages the app installs, from PUBLISHED
 * revisions only, and serves them. One package per published, visible book.
 * The app validates every rule again before installing
 * (apps/mobile/lib/features/hadith/data/packages). See docs/hadith/OFFLINE_PACKAGES.md.
 */

const HADITH_PACKAGE_SCHEMA = 1;
/** A package must hold at least this many published hadiths and entries to be built, listed, served or installed. */
const HADITH_PACKAGE_MIN_HADITHS = 1;

/**
 * Adds the columns that make a package's size checkable without opening it (entry and chapter counts), and finds the packages that were
 * built EMPTY before the builder refused them: a published book whose hadiths were still drafts produced a ~300-byte package with no
 * hadiths, listed in the manifest with `hadithCount: 0`. Those rows are kept (versions are immutable) but marked invalid, so they are
 * never listed, served or counted as downloadable. Safe when several processes arrive together.
 */
function hadithPackageMigrate(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) {
        // The derived membership tables can be dropped for a rebuild while this process lives: they are checked every time (one cheap query).
        hadithPackageEnsureMembers($db);
        return;
    }
    hadithMigrate($db);
    $has = static fn (): bool => (bool) $db->query('SELECT 1 FROM hadith_migrations WHERE version = 3')->fetchColumn();
    if (!$has()) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            if (!$has()) {
                $columns = array_column($db->query('PRAGMA table_info(hadith_packages)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                foreach (['entry_count' => 'INTEGER NOT NULL DEFAULT 0', 'chapter_count' => 'INTEGER NOT NULL DEFAULT 0', 'valid' => 'INTEGER NOT NULL DEFAULT 1'] as $name => $type) {
                    if (!in_array($name, $columns, true)) $db->exec("ALTER TABLE hadith_packages ADD COLUMN $name $type");
                }
                // Backfill from the stored files themselves (the one source of truth), and invalidate what is empty or unreadable.
                $rows = $db->query('SELECT rowid, id, version, body FROM hadith_packages')->fetchAll(PDO::FETCH_ASSOC);
                $update = $db->prepare('UPDATE hadith_packages SET entry_count = ?, chapter_count = ?, hadith_count = ?, valid = ? WHERE rowid = ?');
                foreach ($rows as $row) {
                    $counts = hadithPackageCounts((string) $row['body']);
                    $update->execute([$counts['entries'] ?? 0, $counts['chapters'] ?? 0, $counts['hadiths'] ?? 0,
                        $counts !== null && $counts['hadiths'] >= HADITH_PACKAGE_MIN_HADITHS && $counts['entries'] >= HADITH_PACKAGE_MIN_HADITHS ? 1 : 0, $row['rowid']]);
                }
                $db->prepare('INSERT INTO hadith_migrations(version, applied_at) VALUES (3, ?)')->execute([time()]);
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->exec('ROLLBACK');
            throw $error;
        }
    }
    $done[$db] = true;
    hadithPackageEnsureMembers($db);
}

/**
 * Which hadiths (and which sources) each stored package holds, so a package can be checked against what is published NOW: a package whose
 * hadith was withdrawn, whose book is no longer visible or whose source stopped allowing redistribution must not be listed or served.
 * Old rows are filled from their stored files once. Safe when several processes arrive together.
 */
function hadithPackageEnsureMembers(PDO $db): void
{
    // Derived tables can be dropped (recovery) while their flags still say "ready": the real tables decide, not the flags.
    $tableExists = static fn (string $name): bool => (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $db->quote($name))->fetchColumn();
    $ready = static function () use ($db, $tableExists): bool {
        $columns = array_column($db->query('PRAGMA table_info(hadith_packages)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        return in_array('members_ready', $columns, true) && in_array('rels_ready', $columns, true) && in_array('reader_hash', $columns, true) && $tableExists('hadith_package_members') && $tableExists('hadith_package_relationships')
            && (int) $db->query('SELECT COUNT(*) FROM hadith_packages WHERE members_ready = 0 OR rels_ready = 0')->fetchColumn() === 0;
    };
    if ($ready()) return;
    $db->exec('BEGIN IMMEDIATE');
    try {
        $columns = array_column($db->query('PRAGMA table_info(hadith_packages)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['source_ids' => "TEXT NOT NULL DEFAULT '[]'", 'members_ready' => 'INTEGER NOT NULL DEFAULT 0', 'rel_source_ids' => "TEXT NOT NULL DEFAULT '[]'", 'rels_ready' => 'INTEGER NOT NULL DEFAULT 0', 'reader_hash' => "TEXT NOT NULL DEFAULT ''"] as $name => $type) {
            if (!in_array($name, $columns, true)) $db->exec("ALTER TABLE hadith_packages ADD COLUMN $name $type");
        }
        // A table that was dropped means every package must be read again from its stored file.
        if (!$tableExists('hadith_package_members')) $db->exec('UPDATE hadith_packages SET members_ready = 0');
        if (!$tableExists('hadith_package_relationships')) $db->exec('UPDATE hadith_packages SET rels_ready = 0');
        $db->exec('CREATE TABLE IF NOT EXISTS hadith_package_members(package_id TEXT NOT NULL, version TEXT NOT NULL, stable_id TEXT NOT NULL, revision INTEGER NOT NULL,
            PRIMARY KEY(package_id, version, stable_id))');
        $db->exec('CREATE INDEX IF NOT EXISTS hadith_package_members_hadith ON hadith_package_members(stable_id)');
        $db->exec('CREATE TABLE IF NOT EXISTS hadith_package_relationships(package_id TEXT NOT NULL, version TEXT NOT NULL, relationship_id TEXT NOT NULL, revision INTEGER NOT NULL,
            PRIMARY KEY(package_id, version, relationship_id))');
        $insert = $db->prepare('INSERT OR REPLACE INTO hadith_package_members(package_id, version, stable_id, revision) VALUES (?,?,?,?)');
        $insertRel = $db->prepare('INSERT OR REPLACE INTO hadith_package_relationships(package_id, version, relationship_id, revision) VALUES (?,?,?,?)');
        $update = $db->prepare('UPDATE hadith_packages SET source_ids = ?, rel_source_ids = ?, members_ready = 1, rels_ready = 1 WHERE id = ? AND version = ?');
        foreach ($db->query('SELECT id, version, body FROM hadith_packages WHERE members_ready = 0 OR rels_ready = 0')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $json = @gzdecode((string) $row['body']);
            $package = $json === false ? null : json_decode($json, true);
            $sources = [];
            $relSources = [];
            $db->prepare('DELETE FROM hadith_package_members WHERE package_id = ? AND version = ?')->execute([$row['id'], $row['version']]);
            $db->prepare('DELETE FROM hadith_package_relationships WHERE package_id = ? AND version = ?')->execute([$row['id'], $row['version']]);
            if (is_array($package)) {
                foreach ($package['hadiths'] ?? [] as $h) if (is_array($h) && isset($h['stableId'])) $insert->execute([$row['id'], $row['version'], $h['stableId'], (int) ($h['revision'] ?? 0)]);
                foreach ($package['sources'] ?? [] as $src) if (is_array($src) && isset($src['id'])) $sources[] = $src['id'];
                foreach ($package['relationships'] ?? [] as $rel) {
                    if (!is_array($rel) || !isset($rel['id'])) continue;
                    $insertRel->execute([$row['id'], $row['version'], $rel['id'], (int) ($rel['revision'] ?? 0)]);
                    foreach ($rel['evidence'] ?? [] as $e) if (is_array($e) && is_string($e['sourceId'] ?? null)) $relSources[] = $e['sourceId'];
                }
            }
            $update->execute([json_encode(array_values(array_unique($sources))), json_encode(array_values(array_unique($relSources))), $row['id'], $row['version']]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->exec('ROLLBACK');
        throw $error;
    }
}

/**
 * Why a stored package must no longer be listed or served, or null when it is still fully eligible:
 *   book_unavailable - its book is no longer published and visible;
 *   hadith_withdrawn - a hadith it holds is no longer published (unpublished, archived);
 *   rights_changed   - a source it relies on no longer allows redistribution or its rights clearance lapsed;
 *   editorial_clearance_changed - scholarly or language clearance for an embedded revision is missing;
 *   relationship_withdrawn - a relationship written into it (or its evidence, or its target) is no longer publishable.
 * A package is judged by what is published now, never by what was published when it was built.
 */
function hadithPackageWithdrawal(PDO $db, array $row): ?string
{
    $book = hadithPublishedBody($db, 'book', (string) $row['id']);
    if ($book === null || ($book['visibility'] ?? 'visible') !== 'visible') return 'book_unavailable';
    $gone = $db->prepare("SELECT COUNT(*) FROM hadith_package_members m LEFT JOIN hadith_items i ON i.kind = 'hadith' AND i.id = m.stable_id
        WHERE m.package_id = ? AND m.version = ? AND i.published_revision IS NULL");
    $gone->execute([$row['id'], $row['version']]);
    if ((int) $gone->fetchColumn() > 0) return 'hadith_withdrawn';
    $ids = json_decode((string) ($row['source_ids'] ?? '[]'), true);
    foreach (is_array($ids) ? $ids : [] as $sourceId) {
        $source = is_string($sourceId) ? hadithLatestBody($db, 'source', $sourceId) : null;
        if ($source === null || ($source['redistribution'] ?? 'unknown') !== 'allowed') return 'rights_changed';
    }
    $releaseEvent = hadithReleaseEventSql('m.stable_id', 'm.revision');
    $release = $db->prepare("SELECT m.stable_id, m.revision, $releaseEvent AS release_event FROM hadith_package_members m
        WHERE m.package_id = ? AND m.version = ? AND release_event IS NOT NULL");
    $release->execute([$row['id'], $row['version']]);
    $members = $release->fetchAll(PDO::FETCH_ASSOC);
    if ($members !== []) {
        $versions = hadithPublicationSourceVersions($db);
        $sources = hadithSources($db);
        foreach ($members as $member) {
            $revision = (int) $member['revision'];
            $body = hadithRevisionBody($db, 'hadith', $member['stable_id'], $revision);
            if ($body === null) return 'hadith_withdrawn';
            $block = hadithReleaseRestriction($db, $member['release_event'], $member['stable_id'], $revision, $body, $sources, $versions);
            if ($block !== null) return $block;
        }
    }
    // The relationships written into the file, and the sources their evidence cites, are judged the same way: one that is no longer published,
    // whose hadith or target is no longer eligible, or whose evidence source no longer allows redistribution, withdraws the package.
    $rels = $db->prepare('SELECT relationship_id FROM hadith_package_relationships WHERE package_id = ? AND version = ?');
    $rels->execute([$row['id'], $row['version']]);
    $embedded = $rels->fetchAll(PDO::FETCH_COLUMN);
    if ($embedded !== []) {
        $members = $db->prepare('SELECT stable_id FROM hadith_package_members WHERE package_id = ? AND version = ?');
        $members->execute([$row['id'], $row['version']]);
        $valid = [];
        foreach (hadithPublishedRelationships($db, $members->fetchAll(PDO::FETCH_COLUMN)) as $list) foreach ($list as $one) $valid[$one['id']] = true;
        foreach ($embedded as $relationshipId) if (!isset($valid[$relationshipId])) return 'relationship_withdrawn';
    }
    return null;
}

/**
 * The real counts inside a package file (gzip JSON), or null when it cannot be read as a hadith package.
 *
 * @return array{hadiths: int, entries: int, chapters: int, books: int, id: string}|null
 */
function hadithPackageCounts(string $gz): ?array
{
    $json = @gzdecode($gz);
    if ($json === false) return null;
    try {
        $package = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (!is_array($package) || ($package['kind'] ?? null) !== 'hadith_package' || !is_array($package['package'] ?? null)) return null;
    return ['hadiths' => count($package['hadiths'] ?? []), 'entries' => count($package['entries'] ?? []), 'chapters' => count($package['chapters'] ?? []),
        'books' => count($package['books'] ?? []), 'id' => (string) ($package['package']['id'] ?? '')];
}

function hadithIso(int $time): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $time);
}

/** One record projection shared by online reading, offline packages and the staff preview. */
function hadithPublicRecordFields(array $body, int $revision, int $createdAt): array
{
    return ['stableId' => $body['stableId'], 'legacyId' => $body['legacyId'], 'revision' => $revision,
        'reviewStatus' => 'published', 'updatedAt' => hadithIso($createdAt), 'title' => $body['title'],
        'text' => $body['text'], 'intro' => $body['intro'], 'narrator' => $body['narrator'], 'isnad' => $body['isnad'],
        'explanation' => $body['explanation'], 'editorNote' => $body['editorNote'], 'takhrij' => $body['takhrij'],
        'sources' => $body['sources'], 'sourceVersion' => $body['sourceVersion'], 'references' => $body['references'],
        'gradings' => $body['gradings'], 'benefits' => $body['benefits'], 'words' => $body['words'], 'topics' => $body['topics']]
        + hadithEditorialFields($body);
}

/**
 * The package array of one book, or errors that stop it from being built.
 *
 * @return array{package: ?array, errors: string[]}
 */
function hadithAssemble(PDO $db, string $bookId, string $version = '0.0.0'): array
{
    $book = hadithPublishedBody($db, 'book', $bookId);
    if ($book === null || ($book['visibility'] ?? 'visible') !== 'visible') return ['package' => null, 'errors' => ['book is not published and visible']];
    $errors = [];
    $sourcesAll = hadithSources($db);
    $usedSources = [];
    $versions = hadithPublicationSourceVersions($db);
    $chapters = [];
    foreach ($db->query("SELECT id FROM hadith_items WHERE kind='chapter' AND published_revision IS NOT NULL ORDER BY sort_order, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $body = hadithPublishedBody($db, 'chapter', (string) $id);
        if ($body !== null && $body['bookId'] === $bookId) $chapters[$body['id']] = $body;
    }
    foreach ($chapters as $chapter) {
        if ($chapter['parentId'] !== null && !isset($chapters[$chapter['parentId']])) {
            $errors[] = 'chapter "' . $chapter['id'] . '": parent "' . $chapter['parentId'] . '" is not published';
        }
    }
    $hadiths = [];
    $entries = [];
    $topicIds = [];
    $releaseEvent = hadithReleaseEventSql('i.id', 'i.published_revision');
    $ordered = $db->query("SELECT i.id, i.published_revision, r.created_at, $releaseEvent AS release_event
        FROM hadith_items i
        JOIN hadith_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.published_revision
        WHERE i.kind='hadith' AND i.published_revision IS NOT NULL ORDER BY i.id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($ordered as $row) {
        $body = hadithRevisionBody($db, 'hadith', (string) $row['id'], (int) $row['published_revision']);
        $mine = array_values(array_filter($body['entries'], static fn (array $e): bool => $e['bookId'] === $bookId));
        if ($mine === []) continue;
        if ($row['release_event'] !== null && hadithReleaseRestriction($db, $row['release_event'], $row['id'],
            (int) $row['published_revision'], $body, $sourcesAll, $versions) !== null) {
            $errors[] = $row['id'] . ': current release restrictions prevent packaging';
            continue;
        }
        foreach ($mine as $entry) {
            if ($entry['chapterId'] !== null && !isset($chapters[$entry['chapterId']])) {
                $errors[] = $body['stableId'] . ': chapter "' . $entry['chapterId'] . '" is not published in this book';
            }
            $entries[] = ['id' => $bookId . ':' . ($entry['edition'] !== '' ? $entry['edition'] . ':' : '') . $entry['number'],
                'hadithId' => $body['stableId'], 'bookId' => $bookId, 'chapterId' => $entry['chapterId'], 'number' => $entry['number'],
                'order' => $entry['order'], 'edition' => $entry['edition'], 'text' => $entry['text']];
        }
        foreach (['text', 'translation', 'explanation'] as $part) {
            if (($body['sources'][$part] ?? null) !== null) $usedSources[$body['sources'][$part]] = true;
        }
        foreach (['benefits', 'words', 'gradings'] as $list) {
            foreach ($body[$list] as $item) {
                if (($item['sourceId'] ?? null) !== null) $usedSources[$item['sourceId']] = true;
            }
        }
        foreach (hadithEditorialSources($body) as $id) $usedSources[$id] = true;
        foreach ($body['topics'] as $topic) $topicIds[$topic] = true;
        $hadiths[] = hadithPublicRecordFields($body, (int) $row['published_revision'], (int) $row['created_at']);
    }
    $sources = [];
    foreach (array_keys($usedSources) as $id) {
        $source = $sourcesAll[$id] ?? null;
        if ($source === null) { $errors[] = 'source "' . $id . '" does not exist'; continue; }
        if ($source['redistribution'] !== 'allowed') { $errors[] = 'source "' . $id . '" is not cleared for redistribution'; continue; }
        $sources[] = array_diff_key($source, ['notes' => true]);
    }
    $topics = [];
    $pending = array_keys($topicIds);
    while ($pending !== []) {
        $id = array_shift($pending);
        if (isset($topics[$id])) continue;
        $topic = hadithPublishedBody($db, 'topic', (string) $id);
        if ($topic === null) { $errors[] = 'topic "' . $id . '" is not published'; continue; }
        $topics[$id] = $topic;
        if ($topic['parentId'] !== null) $pending[] = $topic['parentId'];
    }
    $seen = [];
    foreach ($entries as $entry) {
        $key = $entry['edition'] . "\0" . $entry['number'];
        if (isset($seen[$key])) $errors[] = 'number ' . $entry['number'] . ' repeats in this book';
        $seen[$key] = true;
    }
    // A book record alone is not a book the app can read: with no published hadith there is nothing to package, list or install.
    if (count($hadiths) < HADITH_PACKAGE_MIN_HADITHS || $entries === []) {
        $errors[] = 'the book has no published hadiths yet; publish hadiths of this book before building its package';
    }
    usort($entries, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
    ksort($topics, SORT_STRING);
    // Approved and published relationships of these hadiths whose target is also published: nothing a person has not approved.
    $relationships = [];
    foreach (hadithPublishedRelationships($db, array_column($hadiths, 'stableId')) as $hadithId => $list) {
        foreach ($list as $one) $relationships[] = ['hadithId' => $hadithId] + $one;
    }
    usort($relationships, static fn (array $a, array $b): int => [$a['hadithId'], $a['id']] <=> [$b['hadithId'], $b['id']]);
    $package = ['schemaVersion' => HADITH_PACKAGE_SCHEMA, 'kind' => 'hadith_package',
        'package' => ['id' => $bookId, 'version' => $version, 'kind' => 'full', 'titles' => $book['title'],
            'counts' => ['hadiths' => count($hadiths), 'entries' => count($entries), 'chapters' => count($chapters), 'relationships' => count($relationships)]],
        'sources' => $sources,
        'books' => [array_diff_key($book, ['expectedCount' => true, 'visibility' => true])],
        'chapters' => array_values($chapters),
        'topics' => array_values($topics),
        'hadiths' => $hadiths, 'entries' => $entries, 'relationships' => $relationships];
    return ['package' => $package, 'errors' => $errors];
}

/** What makes two builds of a book the same: its content, never its version or build time. */
function hadithPackageContentHash(array $package): string
{
    return hadithHash(['hadiths' => $package['hadiths'], 'chapters' => $package['chapters'], 'entries' => $package['entries'], 'sources' => $package['sources'],
        'topics' => $package['topics'], 'books' => $package['books'], 'titles' => $package['package']['titles'], 'relationships' => $package['relationships'] ?? []]);
}

/**
 * The same content without the moment its revisions were written. Going back to an older text writes a new revision, so the
 * preview and the confirmed run differ in that moment alone; the revision numbers, which are in the content, tell real changes.
 */
function hadithPackageReaderHash(array $package): string
{
    foreach ($package['hadiths'] as &$hadith) unset($hadith['updatedAt']);
    unset($hadith);
    return hadithPackageContentHash($package);
}

function hadithNextVersion(?string $last): string
{
    if ($last === null) return '1.0.0';
    [$major, $minor, $patch] = array_map('intval', explode('.', $last)) + [0, 0, 0];
    return $major . '.' . $minor . '.' . ($patch + 1);
}

/**
 * Builds a new package version for every published, visible book whose
 * content changed. Versions are immutable once built.
 *
 * @return array{built: array, unchanged: string[], errors: array<string, string[]>}
 */
function hadithBuildPackages(PDO $db, array $user): array
{
    hadithAssertHuman($user, HADITH_ROLES_REVIEW);
    hadithPackageMigrate($db);
    $actor = hadithActor($user);
    $built = [];
    $unchanged = [];
    $errors = [];
    $books = $db->query("SELECT id FROM hadith_items WHERE kind='book' AND published_revision IS NOT NULL ORDER BY sort_order, id")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($books as $bookId) {
        $bookId = (string) $bookId;
        $draft = hadithAssemble($db, $bookId);
        if ($draft['package'] === null) continue;
        if ($draft['errors'] !== []) { $errors[$bookId] = $draft['errors']; continue; }
        $contentHash = hadithPackageContentHash($draft['package']);
        $last = $db->prepare('SELECT version, content_hash FROM hadith_packages WHERE id = ? ORDER BY built_at DESC, rowid DESC LIMIT 1');
        $last->execute([$bookId]);
        $previous = $last->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($previous !== null && $previous['content_hash'] === $contentHash) { $unchanged[] = $bookId; continue; }
        $version = hadithNextVersion($previous['version'] ?? null);
        $draft['package']['package']['version'] = $version;
        $json = hadithJson($draft['package']);
        $body = gzencode($json, 9);
        if ($body === false || strlen($body) > 64 * 1024 * 1024) { $errors[$bookId] = ['package is empty or larger than 64 MiB']; continue; }
        // The file is read back before it is stored: what the app will download must really hold what the manifest will say.
        $counts = hadithPackageCounts($body);
        if ($counts === null || $counts['hadiths'] !== count($draft['package']['hadiths']) || $counts['entries'] !== count($draft['package']['entries']) || $counts['id'] !== $bookId
            || $counts['hadiths'] < HADITH_PACKAGE_MIN_HADITHS) {
            $errors[$bookId] = ['the built package did not pass its own check; nothing was stored'];
            continue;
        }
        $relSources = [];
        foreach ($draft['package']['relationships'] ?? [] as $rel) foreach ($rel['evidence'] as $e) if (($e['sourceId'] ?? null) !== null) $relSources[$e['sourceId']] = true;
        $db->prepare('INSERT INTO hadith_packages(id,version,sha256,bytes,body,content_hash,hadith_count,entry_count,chapter_count,valid,built_by,built_at,source_ids,members_ready,rel_source_ids,rels_ready,reader_hash) VALUES (?,?,?,?,?,?,?,?,?,1,?,?,?,1,?,1,?)')
            ->execute([$bookId, $version, hash('sha256', $body), strlen($body), $body, $contentHash, $counts['hadiths'], $counts['entries'], $counts['chapters'], $actor, time(),
                json_encode(array_column($draft['package']['sources'], 'id')), json_encode(array_keys($relSources)), hadithPackageReaderHash($draft['package'])]);
        $memberRel = $db->prepare('INSERT INTO hadith_package_relationships(package_id, version, relationship_id, revision) VALUES (?,?,?,?)');
        foreach ($draft['package']['relationships'] ?? [] as $rel) $memberRel->execute([$bookId, $version, $rel['id'], $rel['revision']]);
        $member = $db->prepare('INSERT INTO hadith_package_members(package_id, version, stable_id, revision) VALUES (?,?,?,?)');
        foreach ($draft['package']['hadiths'] as $h) $member->execute([$bookId, $version, $h['stableId'], $h['revision']]);
        hadithEvent($db, 'book', $bookId, (int) hadithItem($db, 'book', $bookId)['revision'], 'package_built', $actor, $version);
        $built[] = ['id' => $bookId, 'version' => $version, 'bytes' => strlen($body), 'hadiths' => $counts['hadiths'], 'entries' => $counts['entries']];
    }
    return ['built' => $built, 'unchanged' => $unchanged, 'errors' => $errors];
}

/**
 * Latest package of every book that is still eligible: published and visible, every hadith in it still published, every source still allowing
 * redistribution. A book whose latest valid package no longer qualifies is listed under `withdrawn` (with the reason), so an app that has it
 * installed can remove it; nothing in `packages` ever bypasses the current publication and rights state.
 */
function hadithManifest(PDO $db): array
{
    hadithPackageMigrate($db);
    $packages = [];
    $withdrawn = [];
    $offered = [];
    // EVERY valid stored version is judged (newest first), not only the latest: a device may still hold an older one. The newest version that is
    // still eligible is offered; every version that is not is listed as withdrawn, even when a newer eligible one exists (a replacement).
    // A package built empty (or unreadable) is never listed, so it cannot be offered or installed.
    foreach ($db->query('SELECT id, version, sha256, bytes, hadith_count, entry_count, chapter_count, source_ids FROM hadith_packages
        WHERE valid = 1 AND hadith_count >= ' . HADITH_PACKAGE_MIN_HADITHS . ' AND entry_count >= ' . HADITH_PACKAGE_MIN_HADITHS . ' ORDER BY id, rowid DESC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $reason = hadithPackageWithdrawal($db, $row);
        if ($reason !== null) {
            $withdrawn[] = ['id' => $row['id'], 'version' => $row['version'], 'reason' => $reason];
            continue;
        }
        if (isset($offered[$row['id']])) continue;
        $offered[$row['id']] = true;
        $book = hadithPublishedBody($db, 'book', $row['id']);
        $packages[] = ['id' => $row['id'], 'version' => $row['version'], 'kind' => 'full', 'bytes' => (int) $row['bytes'],
            'sha256' => $row['sha256'], 'url' => '/admin/?' . http_build_query(['feed' => 'hadith-package', 'id' => $row['id'], 'version' => $row['version']]),
            'minSchema' => 1, 'hadithCount' => (int) $row['hadith_count'], 'entryCount' => (int) $row['entry_count'], 'chapterCount' => (int) $row['chapter_count'],
            'titles' => $book['title']];
    }
    usort($withdrawn, static fn (array $a, array $b): int => [$a['id'], $a['version']] <=> [$b['id'], $b['version']]);
    return ['schemaVersion' => 1, 'kind' => 'hadith_packages', 'packages' => $packages, 'withdrawn' => $withdrawn];
}

/**
 * The HTTP answer for one package file, with single-range support so a
 * download that was cut off resumes. Pure function: easy to test.
 *
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function hadithPackageResponse(?array $row, ?string $range): array
{
    if ($row === null) return ['status' => 404, 'headers' => ['Content-Type' => 'text/plain; charset=utf-8'], 'body' => 'Not found'];
    $body = (string) $row['body'];
    $size = strlen($body);
    $headers = ['Content-Type' => 'application/octet-stream', 'Accept-Ranges' => 'bytes', 'ETag' => '"' . $row['sha256'] . '"',
        // The file never changes, but it can be withdrawn: caches must ask again.
        'Cache-Control' => 'private, no-cache', 'X-Content-Type-Options' => 'nosniff'];
    if ($range === null || $range === '') return ['status' => 200, 'headers' => $headers + ['Content-Length' => (string) $size], 'body' => $body];
    if (preg_match('/^bytes=(\d+)-(\d*)$/D', $range, $m) !== 1) {
        return ['status' => 416, 'headers' => ['Content-Range' => 'bytes */' . $size], 'body' => ''];
    }
    $start = (int) $m[1];
    $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
    if ($start >= $size || $start > $end) return ['status' => 416, 'headers' => ['Content-Range' => 'bytes */' . $size], 'body' => ''];
    $part = substr($body, $start, $end - $start + 1);
    return ['status' => 206, 'headers' => $headers + ['Content-Range' => 'bytes ' . $start . '-' . $end . '/' . $size,
        'Content-Length' => (string) strlen($part)], 'body' => $part];
}

function hadithPackageRow(PDO $db, string $id, string $version): ?array
{
    if (!hadithId($id) || preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) return null;
    hadithPackageMigrate($db);
    $row = $db->prepare('SELECT * FROM hadith_packages WHERE id = ? AND version = ? AND valid = 1 AND hadith_count >= ' . HADITH_PACKAGE_MIN_HADITHS);
    $row->execute([$id, $version]);
    $found = $row->fetch(PDO::FETCH_ASSOC) ?: null;
    // Any version, old or new, is judged by what is published now.
    return $found === null || hadithPackageWithdrawal($db, $found) !== null ? null : $found;
}

/** `?feed=hadith-manifest`: 404 until a package is built, like the app expects. */
function serveHadithManifest(PDO $db): never
{
    hadithPackageMigrate($db);
    $manifest = hadithManifest($db);
    if ($manifest['packages'] === [] && $manifest['withdrawn'] === []) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"No hadith packages are published"}';
        exit;
    }
    $json = hadithJson($manifest);
    $etag = '"' . hash('sha256', $json) . '"';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    echo $json;
    exit;
}

/** `?feed=hadith-package&id=&version=` with `Range` support. */
function serveHadithPackage(PDO $db): never
{
    hadithPackageMigrate($db);
    $row = hadithPackageRow($db, (string) ($_GET['id'] ?? ''), (string) ($_GET['version'] ?? ''));
    $answer = hadithPackageResponse($row, $_SERVER['HTTP_RANGE'] ?? null);
    http_response_code($answer['status']);
    foreach ($answer['headers'] as $name => $value) header($name . ': ' . $value);
    echo $answer['body'];
    exit;
}

// The published index (eligibility by current rights) is shared by the feeds, the relationships and the packages.
require_once __DIR__ . '/hadith-feed.php';
