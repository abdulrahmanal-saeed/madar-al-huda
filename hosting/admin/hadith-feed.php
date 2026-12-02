<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-package.php';

/*
 * The online, read-only view of PUBLISHED hadith books: list, one book with its chapters, a page of its entries, one record, and a search.
 * It lets the app browse and read a book without installing it. Only published revisions of published, visible books are ever served;
 * drafts, pending or approved-but-unpublished revisions, editorial reviews and unpublished relationships are not reachable from here.
 *
 * It reads from a small index of the published revisions (hadith_published_index / hadith_published_entries) that keeps itself in step: each
 * request first brings it up to date (a cheap anti-join when nothing changed), so publishing, archiving and rolling back need no extra step.
 * See docs/hadith/ONLINE_READING.md.
 */

const HADITH_FEED_MAX_PAGE = 100;
const HADITH_FEED_SYNC_BATCH = 1500;
const HADITH_FEED_SCHEMA = 1;

/** The derived tables of the online feed: a copy of the published revisions, always rebuildable from the records themselves. */
const HADITH_FEED_TABLES = ['hadith_published_index', 'hadith_published_entries', 'hadith_feed_meta'];

/**
 * Makes sure the derived feed tables exist, with the columns this code reads. It trusts what is really in the database, never the migration
 * record: if the tables were dropped (to rebuild the index) while migration 4 stays recorded, they are created again here and the next sync
 * fills them. Cheap to call (one catalogue query when everything is there) and safe when several processes arrive together.
 */
function hadithFeedMigrate(PDO $db): void
{
    hadithPackageMigrate($db);
    $present = static fn (): array => $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('" . implode("','", HADITH_FEED_TABLES) . "')")->fetchAll(PDO::FETCH_COLUMN);
    $columns = static fn (): array => array_column($db->query('PRAGMA table_info(hadith_published_index)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $complete = static fn (): bool => count($present()) === count(HADITH_FEED_TABLES)
        && array_diff(['eligible', 'source_ids', 'narrator_norm'], $columns()) === []
        && (bool) $db->query('SELECT 1 FROM hadith_migrations WHERE version = 6')->fetchColumn();
    if ($complete()) return;
    $db->exec('BEGIN IMMEDIATE');
    try {
        if (!$complete()) {
            $db->exec('CREATE TABLE IF NOT EXISTS hadith_published_index(stable_id TEXT PRIMARY KEY, revision INTEGER NOT NULL, legacy_id TEXT, title_ar TEXT NOT NULL, title_en TEXT NOT NULL,
                preview_ar TEXT NOT NULL, preview_en TEXT NOT NULL, norm TEXT NOT NULL, source_ids TEXT NOT NULL DEFAULT \'[]\', eligible INTEGER NOT NULL DEFAULT 0)');
            $db->exec('CREATE TABLE IF NOT EXISTS hadith_feed_meta(k TEXT PRIMARY KEY, v TEXT NOT NULL)');
            $db->exec('CREATE TABLE IF NOT EXISTS hadith_published_entries(book_id TEXT NOT NULL, edition TEXT NOT NULL, number TEXT NOT NULL, stable_id TEXT NOT NULL, chapter_id TEXT,
                ord INTEGER NOT NULL, PRIMARY KEY(book_id, edition, number))');
            if (!in_array('eligible', $columns(), true) || !in_array('source_ids', $columns(), true)) {
                // An index made before eligibility existed: it is only a copy, so it is emptied and rebuilt rather than patched.
                $db->exec('DROP TABLE hadith_published_index');
                $db->exec('DROP TABLE IF EXISTS hadith_published_entries');
                $db->exec('DELETE FROM hadith_feed_meta');
                $db->exec('CREATE TABLE hadith_published_index(stable_id TEXT PRIMARY KEY, revision INTEGER NOT NULL, legacy_id TEXT, title_ar TEXT NOT NULL, title_en TEXT NOT NULL,
                    preview_ar TEXT NOT NULL, preview_en TEXT NOT NULL, norm TEXT NOT NULL, source_ids TEXT NOT NULL DEFAULT \'[]\', eligible INTEGER NOT NULL DEFAULT 0)');
                $db->exec('CREATE TABLE hadith_published_entries(book_id TEXT NOT NULL, edition TEXT NOT NULL, number TEXT NOT NULL, stable_id TEXT NOT NULL, chapter_id TEXT,
                    ord INTEGER NOT NULL, PRIMARY KEY(book_id, edition, number))');
            }
            if (!in_array('narrator_norm', $columns(), true)) {
                $db->exec("ALTER TABLE hadith_published_index ADD COLUMN narrator_norm TEXT NOT NULL DEFAULT ''");
            }
            $db->exec('DELETE FROM hadith_published_index');
            $db->exec('DELETE FROM hadith_published_entries');
            $db->exec('CREATE INDEX IF NOT EXISTS hadith_published_entries_order ON hadith_published_entries(book_id, ord, number)');
            $db->exec('CREATE INDEX IF NOT EXISTS hadith_published_entries_hadith ON hadith_published_entries(stable_id)');
            $db->exec('CREATE INDEX IF NOT EXISTS hadith_published_entries_chapter ON hadith_published_entries(book_id, chapter_id, ord)');
            // A rebuilt index starts empty: the rights fingerprint is cleared too so eligibility is worked out for every row.
            $db->exec("DELETE FROM hadith_feed_meta WHERE k = 'rights'");
            $db->exec('INSERT OR IGNORE INTO hadith_migrations(version, applied_at) VALUES (4, ' . time() . '), (5, ' . time() . '), (6, ' . time() . ')');
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->exec('ROLLBACK');
        throw $error;
    }
}

/**
 * Recovery procedure for everything DERIVED from the records (the published index and the package membership tables): drops it, creates it
 * again and fills it from the source of truth (the hadith revisions and the stored package files). Idempotent: it can be run at any time, any
 * number of times, and a half-finished run is finished by the next one. It never touches a hadith, a revision, a review, a source or a package file.
 *
 * @return array{index: int, members: int, relationships: int}
 */
function hadithRebuildDerived(PDO $db): array
{
    hadithPackageMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach (HADITH_FEED_TABLES as $table) $db->exec('DROP TABLE IF EXISTS ' . $table);
        $db->exec('DROP TABLE IF EXISTS hadith_package_members');
        $db->exec('DROP TABLE IF EXISTS hadith_package_relationships');
        $db->exec('UPDATE hadith_packages SET members_ready = 0, rels_ready = 0');
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->exec('ROLLBACK');
        throw $error;
    }
    hadithFeedMigrate($db);
    hadithPackageEnsureMembers($db);
    hadithPublishedSync($db);
    return ['index' => (int) $db->query('SELECT COUNT(*) FROM hadith_published_index')->fetchColumn(),
        'members' => (int) $db->query('SELECT COUNT(*) FROM hadith_package_members')->fetchColumn(),
        'relationships' => (int) $db->query('SELECT COUNT(*) FROM hadith_package_relationships')->fetchColumn()];
}

/** Search form of a text: no marks or tatweel, one form of alef, ya and ta marbuta, lower case, single spaces. */
function hadithSearchNormalize(string $text): string
{
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[\p{Mn}\x{0640}]/u', '', $text) ?? $text;
    $text = preg_replace('/[أإآٱ]/u', 'ا', $text) ?? $text;
    $text = str_replace(['ى', 'ة', 'ؤ', 'ئ', 'ی', 'ک'], ['ي', 'ه', 'و', 'ي', 'ي', 'ك'], $text);
    $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

function hadithFeedPreview(string $text): string
{
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    return mb_strlen($text) > 160 ? mb_substr($text, 0, 160) . '…' : $text;
}

/** A fingerprint of every source's redistribution right: when it changes, eligibility is worked out again. */
function hadithFeedRightsSignature(array $sourceVersions): string
{
    // An earlier build cached eligibility using only rights clearance.
    return hadithHash(['release-approvals-v1', $sourceVersions]);
}

/**
 * Brings the published index in step with the published revisions, clearance decisions and source rights: rows for hadiths that are no longer
 * published are removed, new or changed ones are read, and `eligible` (every source the hadith relies on allows redistribution) is refreshed
 * for all rows when a published clearance or a source licence changes. Every public feed reads only eligible rows. Works in batches until nothing is left
 * (at most [$maxBatches] per call) and returns how many are still to do.
 */
function hadithPublishedSync(PDO $db, int $limit = HADITH_FEED_SYNC_BATCH, int $maxBatches = 200): int
{
    hadithFeedMigrate($db);
    $pending = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM hadith_items i LEFT JOIN hadith_published_index p ON p.stable_id = i.id
        WHERE i.kind = 'hadith' AND i.published_revision IS NOT NULL AND (p.stable_id IS NULL OR p.revision <> i.published_revision)")->fetchColumn();
    $gone = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM hadith_published_index p LEFT JOIN hadith_items i ON i.kind = 'hadith' AND i.id = p.stable_id
        WHERE i.id IS NULL OR i.published_revision IS NULL")->fetchColumn();
    $signature = hadithFeedRightsSignature(hadithPublicationSourceVersions($db));
    $meta = $db->query("SELECT v FROM hadith_feed_meta WHERE k = 'rights'")->fetchColumn();
    if ($pending() === 0 && $gone() === 0 && $meta === $signature) return 0;
    $remaining = 0;
    for ($batch = 0; $batch < $maxBatches; $batch++) {
        $remaining = hadithTx($db, function () use ($db, $limit, $pending): int {
            $sources = hadithSources($db);
            $versions = hadithPublicationSourceVersions($db);
            $signature = hadithFeedRightsSignature($versions);
            $released = $db->query("SELECT e.item_id, e.revision FROM hadith_events e JOIN hadith_items i
                ON i.kind = 'hadith' AND i.id = e.item_id AND i.published_revision = e.revision
                WHERE e.kind = 'hadith' AND e.event = 'editorial_release'")->fetchAll(PDO::FETCH_KEY_PAIR);
            $releaseAllowed = static function (string $id, int $revision, ?array $body = null) use ($db, $released, $versions): bool {
                if (!isset($released[$id])) return true;
                $body ??= hadithRevisionBody($db, 'hadith', $id, $revision);
                return $body !== null && hadithPublicationReleaseBlock($db, $id, $revision, $body, $versions) === null;
            };
            $allowed = static function (array $ids) use ($sources): bool {
                foreach ($ids as $id) if (($sources[$id]['redistribution'] ?? 'unknown') !== 'allowed') return false;
                return $ids !== [];
            };
            $db->exec("DELETE FROM hadith_published_entries WHERE stable_id IN (SELECT p.stable_id FROM hadith_published_index p LEFT JOIN hadith_items i ON i.kind = 'hadith' AND i.id = p.stable_id
                WHERE i.id IS NULL OR i.published_revision IS NULL)");
            $db->exec("DELETE FROM hadith_published_index WHERE stable_id IN (SELECT p.stable_id FROM hadith_published_index p LEFT JOIN hadith_items i ON i.kind = 'hadith' AND i.id = p.stable_id
                WHERE i.id IS NULL OR i.published_revision IS NULL)");
            $rows = $db->query("SELECT i.id, i.published_revision FROM hadith_items i LEFT JOIN hadith_published_index p ON p.stable_id = i.id
                WHERE i.kind = 'hadith' AND i.published_revision IS NOT NULL AND (p.stable_id IS NULL OR p.revision <> i.published_revision) ORDER BY i.id LIMIT " . $limit)->fetchAll(PDO::FETCH_ASSOC);
            $upsert = $db->prepare('INSERT INTO hadith_published_index(stable_id, revision, legacy_id, title_ar, title_en, preview_ar, preview_en, norm, narrator_norm, source_ids, eligible) VALUES (?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT(stable_id) DO UPDATE SET revision = excluded.revision, legacy_id = excluded.legacy_id, title_ar = excluded.title_ar, title_en = excluded.title_en,
                preview_ar = excluded.preview_ar, preview_en = excluded.preview_en, norm = excluded.norm, narrator_norm = excluded.narrator_norm, source_ids = excluded.source_ids, eligible = excluded.eligible');
            $dropEntries = $db->prepare('DELETE FROM hadith_published_entries WHERE stable_id = ?');
            $addEntry = $db->prepare('INSERT OR REPLACE INTO hadith_published_entries(book_id, edition, number, stable_id, chapter_id, ord) VALUES (?,?,?,?,?,?)');
            foreach ($rows as $row) {
                $body = hadithRevisionBody($db, 'hadith', (string) $row['id'], (int) $row['published_revision']);
                if ($body === null) continue;
                $norm = hadithSearchNormalize(implode(' ', [$body['title']['ar'], $body['title']['en'], $body['text']['ar'], $body['text']['en'], hadithEditorialNarratorText($body),
                    $body['stableId'], implode(' ', array_column($body['entries'], 'number')), hadithEditorialSearchText($body),
                    ...array_map(static fn (array $entry): string => implode(' ', $entry['text']), $body['entries'])]));
                $ids = hadithRecordSourceIds($body);
                $upsert->execute([$body['stableId'], (int) $row['published_revision'], $body['legacyId'], $body['title']['ar'], $body['title']['en'],
                    hadithFeedPreview($body['text']['ar']), hadithFeedPreview($body['text']['en']), $norm, hadithSearchNormalize(hadithEditorialNarratorText($body)), json_encode($ids), $allowed($ids) && $releaseAllowed($body['stableId'], (int) $row['published_revision'], $body) ? 1 : 0]);
                $dropEntries->execute([$body['stableId']]);
                foreach ($body['entries'] as $e) $addEntry->execute([$e['bookId'], $e['edition'], $e['number'], $body['stableId'], $e['chapterId'], $e['order']]);
            }
            $left = $pending();
            if ($left === 0) {
                // A source's right can change without any hadith changing: every row's eligibility is worked out again from the sources it cites.
                $meta = $db->query("SELECT v FROM hadith_feed_meta WHERE k = 'rights'")->fetchColumn();
                if ($meta !== $signature) {
                    $set = $db->prepare('UPDATE hadith_published_index SET eligible = ? WHERE stable_id = ?');
                    foreach ($db->query('SELECT stable_id, revision, source_ids, eligible FROM hadith_published_index')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $now = $allowed(json_decode((string) $r['source_ids'], true) ?: [])
                            && $releaseAllowed($r['stable_id'], (int) $r['revision']) ? 1 : 0;
                        if ($now !== (int) $r['eligible']) $set->execute([$now, $r['stable_id']]);
                    }
                    $db->prepare("INSERT INTO hadith_feed_meta(k, v) VALUES ('rights', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v")->execute([$signature]);
                }
            }
            return $left;
        });
        if ($remaining === 0) break;
    }
    return $remaining;
}

/** When the PUBLISHED revision was saved (never the time of a later draft edit). */
function hadithRevisionTime(PDO $db, string $stableId, int $revision): int
{
    $q = $db->prepare("SELECT created_at FROM hadith_revisions WHERE kind = 'hadith' AND id = ? AND revision = ?");
    $q->execute([$stableId, $revision]);
    return (int) $q->fetchColumn();
}

/** Whether users may receive this hadith now: it is published and every source it cites allows redistribution. */
function hadithFeedEligible(PDO $db, string $stableId): bool
{
    hadithPublishedSync($db);
    $q = $db->prepare('SELECT eligible FROM hadith_published_index WHERE stable_id = ?');
    $q->execute([$stableId]);
    return (int) $q->fetchColumn() === 1;
}

/** Published, visible books in catalogue order. */
function hadithFeedVisibleBooks(PDO $db): iterable
{
    foreach ($db->query("SELECT id FROM hadith_items WHERE kind = 'book' AND published_revision IS NOT NULL ORDER BY sort_order, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $book = hadithPublishedBody($db, 'book', (string) $id);
        if ($book !== null && ($book['visibility'] ?? 'visible') === 'visible') yield $id => $book;
    }
}

/** Books users can read: published, visible, and holding at least one published hadith. */
function hadithFeedBooks(PDO $db): array
{
    hadithPublishedSync($db);
    $counts = [];
    foreach ($db->query('SELECT e.book_id, COUNT(DISTINCT e.stable_id) AS n FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id
        WHERE p.eligible = 1 GROUP BY e.book_id')->fetchAll(PDO::FETCH_ASSOC) as $row) $counts[$row['book_id']] = (int) $row['n'];
    $manifest = [];
    foreach (hadithManifest($db)['packages'] as $p) $manifest[$p['id']] = $p;
    $out = [];
    foreach (hadithFeedVisibleBooks($db) as $id => $book) {
        if (($counts[$id] ?? 0) < 1) continue;
        $chapters = 0;
        foreach ($db->query("SELECT id FROM hadith_items WHERE kind = 'chapter' AND published_revision IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            if ((hadithPublishedBody($db, 'chapter', (string) $cid)['bookId'] ?? null) === $id) $chapters++;
        }
        $p = $manifest[$id] ?? null;
        $out[] = ['id' => $id, 'slug' => $book['slug'], 'title' => $book['title'], 'author' => $book['author'], 'description' => $book['description'], 'edition' => $book['edition'],
            'coverUrl' => $book['coverUrl'], 'sortOrder' => $book['sortOrder'], 'hadithCount' => $counts[$id], 'chapterCount' => $chapters,
            'package' => $p === null ? null : ['version' => $p['version'], 'bytes' => $p['bytes'], 'sha256' => $p['sha256'], 'hadithCount' => $p['hadithCount'], 'url' => $p['url']]];
    }
    return ['schemaVersion' => HADITH_FEED_SCHEMA, 'kind' => 'hadith_books', 'books' => $out];
}

/** One stable ID per readable hadith, including books without a download package. */
function hadithFeedDailyIds(PDO $db): array
{
    hadithPublishedSync($db);
    $books = array_keys(iterator_to_array(hadithFeedVisibleBooks($db)));
    $ids = [];
    if ($books !== []) {
        $placeholders = implode(',', array_fill(0, count($books), '?'));
        $q = $db->prepare("SELECT DISTINCT e.stable_id FROM hadith_published_entries e
            JOIN hadith_published_index p ON p.stable_id = e.stable_id
            WHERE p.eligible = 1 AND e.book_id IN ($placeholders) ORDER BY e.stable_id");
        $q->execute($books);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    }
    return ['schemaVersion' => HADITH_FEED_SCHEMA, 'kind' => 'hadith_daily_ids', 'ids' => $ids];
}

/** One published book with its published chapters and how many published hadiths each holds. */
function hadithFeedBook(PDO $db, string $bookId): ?array
{
    if (!hadithId($bookId)) return null;
    foreach (hadithFeedBooks($db)['books'] as $book) {
        if ($book['id'] !== $bookId) continue;
        $perChapter = [];
        $q = $db->prepare('SELECT e.chapter_id AS chapter_id, COUNT(*) AS n FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id
            WHERE e.book_id = ? AND p.eligible = 1 GROUP BY e.chapter_id');
        $q->execute([$bookId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $perChapter[(string) ($row['chapter_id'] ?? '')] = (int) $row['n'];
        $chapters = [];
        foreach ($db->query("SELECT id FROM hadith_items WHERE kind = 'chapter' AND published_revision IS NOT NULL ORDER BY sort_order, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $c = hadithPublishedBody($db, 'chapter', (string) $id);
            if ($c === null || $c['bookId'] !== $bookId) continue;
            $chapters[] = ['id' => $c['id'], 'parentId' => $c['parentId'], 'title' => $c['title'], 'description' => $c['description'], 'intro' => $c['intro'], 'sortOrder' => $c['sortOrder'],
                'quranRefs' => $c['quranRefs'], 'hadithCount' => $perChapter[$c['id']] ?? 0];
        }
        return ['schemaVersion' => HADITH_FEED_SCHEMA, 'kind' => 'hadith_book', 'book' => $book, 'chapters' => $chapters, 'unfiledCount' => $perChapter[''] ?? 0];
    }
    return null;
}

/**
 * A page of a published book's entries in the edition's order, whole book or one chapter.
 *
 * @return array{schemaVersion: int, kind: string, total: int, offset: int, entries: list<array<string, mixed>>}|null
 */
function hadithFeedEntries(PDO $db, string $bookId, ?string $chapterId, int $offset, int $limit): ?array
{
    if (!hadithId($bookId) || ($chapterId !== null && !hadithId($chapterId)) || $offset < 0 || $limit < 1 || $limit > HADITH_FEED_MAX_PAGE) return null;
    hadithPublishedSync($db);
    if (!in_array($bookId, array_column(hadithFeedBooks($db)['books'], 'id'), true)) return null;
    $where = 'e.book_id = ?' . ($chapterId === null ? '' : ' AND e.chapter_id = ?');
    $args = $chapterId === null ? [$bookId] : [$bookId, $chapterId];
    $total = $db->prepare('SELECT COUNT(*) FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id WHERE p.eligible = 1 AND ' . $where);
    $total->execute($args);
    $q = $db->prepare('SELECT e.edition, e.number, e.stable_id, e.chapter_id, e.ord, p.title_ar, p.title_en, p.preview_ar, p.preview_en FROM hadith_published_entries e
        JOIN hadith_published_index p ON p.stable_id = e.stable_id WHERE p.eligible = 1 AND ' . $where . ' ORDER BY e.ord, e.number LIMIT ' . $limit . ' OFFSET ' . $offset);
    $q->execute($args);
    $entries = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $entries[] = ['id' => $bookId . ':' . ($r['edition'] !== '' ? $r['edition'] . ':' : '') . $r['number'], 'hadithId' => $r['stable_id'], 'bookId' => $bookId, 'chapterId' => $r['chapter_id'],
            'number' => $r['number'], 'order' => (int) $r['ord'], 'edition' => $r['edition'], 'title' => ['ar' => $r['title_ar'], 'en' => $r['title_en']],
            'preview' => ['ar' => $r['preview_ar'], 'en' => $r['preview_en']]];
    }
    return ['schemaVersion' => HADITH_FEED_SCHEMA, 'kind' => 'hadith_entries', 'total' => (int) $total->fetchColumn(), 'offset' => $offset, 'entries' => $entries];
}

/**
 * Where a hadith stands in a book's list (whole book or one chapter): its zero-based index and the list's total, so a reader can open any
 * entry of a very large collection without loading the ones before it. Null when it is not in that list (or not eligible).
 */
function hadithFeedPosition(PDO $db, string $bookId, string $stableId, ?string $chapterId): ?array
{
    if (!hadithId($bookId) || !hadithStableId($stableId) || ($chapterId !== null && !hadithId($chapterId))) return null;
    hadithPublishedSync($db);
    if (!in_array($bookId, array_column(hadithFeedBooks($db)['books'], 'id'), true)) return null;
    $scope = 'e.book_id = ?' . ($chapterId === null ? '' : ' AND e.chapter_id = ?');
    $args = $chapterId === null ? [$bookId] : [$bookId, $chapterId];
    $me = $db->prepare('SELECT e.ord, e.number FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id WHERE p.eligible = 1 AND e.stable_id = ? AND ' . $scope);
    $me->execute([$stableId, ...$args]);
    $row = $me->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $before = $db->prepare('SELECT COUNT(*) FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id
        WHERE p.eligible = 1 AND ' . $scope . ' AND (e.ord < ? OR (e.ord = ? AND e.number < ?))');
    $before->execute([...$args, $row['ord'], $row['ord'], $row['number']]);
    $total = $db->prepare('SELECT COUNT(*) FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id WHERE p.eligible = 1 AND ' . $scope);
    $total->execute($args);
    return ['schemaVersion' => HADITH_FEED_SCHEMA, 'kind' => 'hadith_position', 'index' => (int) $before->fetchColumn(), 'total' => (int) $total->fetchColumn()];
}

/**
 * One published hadith as a small package document (the same shape the app parses for an installed book): the record, its entries in
 * every published book, those books and chapters, its sources and topics. Null unless it is published and in at least one readable book.
 */
function hadithFeedRecord(PDO $db, string $stableId): ?array
{
    if (!hadithStableId($stableId)) return null;
    hadithPublishedSync($db);
    $q = $db->prepare('SELECT 1 FROM hadith_published_index WHERE stable_id = ? AND eligible = 1');
    $q->execute([$stableId]);
    if ($q->fetchColumn() === false) return null;
    $item = hadithItem($db, 'hadith', $stableId);
    $body = $item === null || $item['published_revision'] === null ? null : hadithRevisionBody($db, 'hadith', $stableId, (int) $item['published_revision']);
    if ($body === null) return null;
    $readable = array_column(hadithFeedBooks($db)['books'], 'id');
    $mine = array_values(array_filter($body['entries'], static fn (array $e): bool => in_array($e['bookId'], $readable, true)));
    if ($mine === []) return null;
    $sourcesAll = hadithSources($db);
    $sources = [];
    foreach (hadithRecordSourceIds($body) as $id) {
        $source = $sourcesAll[$id] ?? null;
        // A record whose wording rests on a source that is not cleared for redistribution is not served.
        if ($source === null || $source['redistribution'] !== 'allowed') return null;
        $sources[] = array_diff_key($source, ['notes' => true]);
    }
    $books = [];
    $chapters = [];
    $entries = [];
    foreach ($mine as $e) {
        $book = hadithPublishedBody($db, 'book', $e['bookId']);
        $books[$e['bookId']] = array_diff_key($book, ['expectedCount' => true, 'visibility' => true]);
        if ($e['chapterId'] !== null && ($c = hadithPublishedBody($db, 'chapter', $e['chapterId'])) !== null && $c['bookId'] === $e['bookId']) $chapters[$c['id']] = $c;
        $entries[] = ['id' => $e['bookId'] . ':' . ($e['edition'] !== '' ? $e['edition'] . ':' : '') . $e['number'], 'hadithId' => $stableId, 'bookId' => $e['bookId'],
            'chapterId' => isset($chapters[$e['chapterId'] ?? '']) ? $e['chapterId'] : null, 'number' => $e['number'], 'order' => $e['order'], 'edition' => $e['edition'], 'text' => $e['text']];
    }
    $topics = [];
    foreach ($body['topics'] as $topicId) {
        for ($id = $topicId; $id !== null && !isset($topics[$id]);) {
            $t = hadithPublishedBody($db, 'topic', (string) $id);
            if ($t === null) break;
            $topics[$id] = $t;
            $id = $t['parentId'];
        }
    }
    $body['topics'] = array_values(array_filter($body['topics'], static fn (string $t): bool => isset($topics[$t])));
    $firstBook = $mine[0]['bookId'];
    return ['schemaVersion' => HADITH_PACKAGE_SCHEMA, 'kind' => 'hadith_package', 'package' => ['id' => $firstBook, 'version' => '0.0.0', 'kind' => 'full', 'titles' => $books[$firstBook]['title']],
        'sources' => $sources, 'books' => array_values($books), 'chapters' => array_values($chapters), 'topics' => array_values($topics),
        'hadiths' => [hadithPublicRecordFields($body, (int) $item['published_revision'], hadithRevisionTime($db, $stableId, (int) $item['published_revision']))],
        'entries' => $entries,
        'relationships' => array_map(static fn (array $r): array => ['hadithId' => $stableId] + $r, hadithPublishedRelationships($db, [$stableId])[$stableId] ?? [])];
}

/**
 * Search of published hadiths: every word must appear (marks, alef/ya/ta forms and case ignored) in the title, text, narrator, id or number;
 * a number alone also finds the hadith with that number. Optionally inside one book.
 *
 * @return array{schemaVersion: int, kind: string, total: int, offset: int, hits: list<array<string, mixed>>}|null
 */
function hadithFeedSearch(PDO $db, string $query, ?string $bookId, int $offset, int $limit, bool $narratorOnly = false): ?array
{
    if (($bookId !== null && !hadithId($bookId)) || $offset < 0 || $limit < 1 || $limit > 50 || mb_strlen($query) > 100) return null;
    hadithPublishedSync($db);
    $readable = array_column(hadithFeedBooks($db)['books'], 'id');
    if ($bookId !== null && !in_array($bookId, $readable, true)) return null;
    $norm = hadithSearchNormalize($query);
    if ($norm === '') return ['schemaVersion' => HADITH_FEED_SCHEMA, 'kind' => 'hadith_search', 'total' => 0, 'offset' => $offset, 'hits' => []];
    $where = [];
    $args = [];
    $column = $narratorOnly ? 'p.narrator_norm' : 'p.norm';
    foreach (array_slice(explode(' ', $norm), 0, 8) as $term) {
        $where[] = "$column LIKE ? ESCAPE '\\'";
        $args[] = '%' . strtr($term, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
    }
    $numberHit = '';
    if (!$narratorOnly && preg_match('/^\d{1,9}$/', $norm) === 1) {
        $numberHit = ' OR p.stable_id IN (SELECT stable_id FROM hadith_published_entries WHERE number = ?' . ($bookId !== null ? ' AND book_id = ?' : '') . ')';
        $args[] = $norm;
        if ($bookId !== null) $args[] = $bookId;
    }
    $scope = '';
    if ($bookId !== null) {
        $scope = ' AND p.stable_id IN (SELECT stable_id FROM hadith_published_entries WHERE book_id = ?)';
    } else {
        $scope = ' AND p.stable_id IN (SELECT stable_id FROM hadith_published_entries WHERE book_id IN (' . implode(',', array_map(static fn (string $b) => $db->quote($b), $readable ?: ['-'])) . '))';
    }
    $cond = 'p.eligible = 1 AND ((' . implode(' AND ', $where) . ')' . $numberHit . ')' . $scope;
    if ($bookId !== null) $args[] = $bookId;
    $total = $db->prepare('SELECT COUNT(*) FROM hadith_published_index p WHERE ' . $cond);
    $total->execute($args);
    $q = $db->prepare('SELECT p.stable_id, p.title_ar, p.title_en, p.preview_ar, p.preview_en, p.norm FROM hadith_published_index p WHERE ' . $cond . ' ORDER BY p.stable_id LIMIT ' . $limit . ' OFFSET ' . $offset);
    $q->execute($args);
    $hits = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $books = $db->prepare('SELECT DISTINCT book_id FROM hadith_published_entries WHERE stable_id = ? ORDER BY book_id');
        $books->execute([$r['stable_id']]);
        $titleNorm = hadithSearchNormalize($r['title_ar'] . ' ' . $r['title_en']);
        $score = str_contains($titleNorm, $norm) ? 2.0 : 1.0;
        $hits[] = ['stableId' => $r['stable_id'], 'title' => ['ar' => $r['title_ar'], 'en' => $r['title_en']], 'snippet' => ['ar' => $r['preview_ar'], 'en' => $r['preview_en']],
            'score' => $score, 'bookIds' => array_values(array_intersect($books->fetchAll(PDO::FETCH_COLUMN), $readable))];
    }
    usort($hits, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
    return ['schemaVersion' => HADITH_FEED_SCHEMA, 'kind' => 'hadith_search', 'total' => (int) $total->fetchColumn(), 'offset' => $offset, 'hits' => $hits];
}

/** The HTTP answer for a feed value (null = not found), with an ETag. Pure, so it can be tested. */
function hadithFeedResponse(?array $value, ?string $ifNoneMatch): array
{
    if ($value === null) return ['status' => 404, 'headers' => ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], 'body' => '{"error":"Not found"}'];
    $json = hadithJson($value);
    $etag = '"' . hash('sha256', $json) . '"';
    $headers = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'public, max-age=60', 'ETag' => $etag, 'X-Content-Type-Options' => 'nosniff'];
    if ($ifNoneMatch !== null && trim($ifNoneMatch) === $etag) return ['status' => 304, 'headers' => $headers, 'body' => ''];
    return ['status' => 200, 'headers' => $headers, 'body' => $json];
}

/** Public hadith feeds are read-only and include published content only. */
function serveHadithFeed(PDO $db, string $feed, array $get, string $method, ?string $ifNoneMatch): never
{
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }
    $string = static fn (string $k): ?string => isset($get[$k]) && is_string($get[$k]) && $get[$k] !== '' ? $get[$k] : null;
    $int = static fn (string $k, int $default): int => isset($get[$k]) && is_string($get[$k]) && preg_match('/^\d{1,7}$/', $get[$k]) === 1 ? (int) $get[$k] : $default;
    $value = match ($feed) {
        'hadith-books' => hadithFeedBooks($db),
        'hadith-daily-ids' => hadithFeedDailyIds($db),
        'hadith-book' => hadithFeedBook($db, (string) $string('id')),
        'hadith-entries' => hadithFeedEntries($db, (string) $string('book'), $string('chapter'), $int('offset', 0), $int('limit', 50)),
        'hadith-record' => hadithFeedRecord($db, (string) $string('id')),
        'hadith-position' => hadithFeedPosition($db, (string) $string('book'), (string) $string('id'), $string('chapter')),
        'hadith-search' => hadithFeedSearch($db, (string) $string('q'), $string('book'), $int('offset', 0), $int('limit', 30), $string('field') === 'narrator'),
        default => null,
    };
    $answer = hadithFeedResponse($value, $ifNoneMatch);
    http_response_code($answer['status']);
    foreach ($answer['headers'] as $name => $header) header($name . ': ' . $header);
    if ($method !== 'HEAD') echo $answer['body'];
    exit;
}
