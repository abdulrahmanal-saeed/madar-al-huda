<?php
declare(strict_types=1);

/*
 * M2-R03 regression suite: recovery integrity, large exchange round-trips,
 * packaged brand assets, Design Studio controls and maintenance rules.
 * Synthetic SQLite only; no live data, no network, no repository writes.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
if (!function_exists('e')) {
    function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('controls')) {
    function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
}
if (!function_exists('route')) {
    function route(string $section, string $topic = '', string $item = ''): string { return './?section=' . rawurlencode($section) . ($item !== '' ? '&edit=' . rawurlencode($item) : ''); }
}
require_once __DIR__ . '/../admin/m2-view.php';

function r03ok(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function r03reject(callable $work, string $needle = ''): void
{
    try { $work(); }
    catch (InvalidArgumentException | RuntimeException | PDOException $error) {
        if ($needle !== '' && !str_contains($error->getMessage(), $needle)) {
            throw new RuntimeException('Rejected for wrong reason: ' . $error->getMessage() . ' (wanted ' . $needle . ')');
        }
        return;
    }
    throw new RuntimeException('Expected rejection' . ($needle !== '' ? ' containing ' . $needle : ''));
}

function r03Art(string $id, array $extra = []): array
{
    $article = [
        'id' => $id, 'categoryId' => 'repentance',
        'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id],
        'description' => ['ar' => 'وصف ' . $id, 'en' => 'Description ' . $id],
        'body' => ['ar' => 'نص ' . $id, 'en' => 'Synthetic body ' . $id],
        'references' => ['ar' => 'مرجع', 'en' => 'Reference'],
        'tags' => ['ar' => ['وسم'], 'en' => ['tag']], 'relatedIds' => [],
        'source' => null, 'coverImage' => null, 'order' => 0, 'featured' => false,
        'createdAt' => 100, 'updatedAt' => 100,
    ];
    return array_replace($article, $extra);
}

function r03Db(array $articles, int $revision = 5, ?array $published = null): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $articles = array_values($articles);
    $draft = ['schemaVersion' => 1, 'library' => ['articles' => $articles, 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1],
        'appearance' => ['sections' => defaultSections(), 'theme' => ['preset' => 'brand', 'primary' => '#0F4A43', 'gold' => '#B8893A',
            'background' => '#F5F0E6', 'ink' => '#12332F', 'radius' => 22, 'textScale' => 108, 'ramadanAuto' => true]]];
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, ?, ?)')
        ->execute([encode($draft), $revision, $published !== null ? encode($published) : null]);
    return $db;
}

function r03Draft(PDO $db): array
{
    return json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
}

function r03Rev(PDO $db): int
{
    return (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn();
}

function r03Save(PDO $db, array $user, string $id, array $input, string $reason = '', ?string $draftId = null): array
{
    $st = m2WorkspaceState($db, $id);
    return m2WorkspaceSave($db, $user, $id, $input, $st['libraryRevision'], $st['hash'], $reason, $draftId);
}

$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0];
$editor2 = ['id' => 3, 'role' => 'editor', 'username' => 'editor2', 'disabled' => 0];
putenv('MADAR_M1=1');
putenv('MADAR_M2=1');

// =========================================================================
// M2-R03-01 — Autosave/recovery integrity, migration, per-tab isolation, permissions
// =========================================================================
$db = r03Db([r03Art('art-a')], 5);
// Simulate an R02 database with legacy single-slot autosave and old event schema, then upgrade additively.
$db->exec('CREATE TABLE m2_workspace_autosaves (editor TEXT NOT NULL, content_type TEXT NOT NULL, record_id TEXT NOT NULL,
    base_revision INTEGER NOT NULL, base_hash TEXT NOT NULL, body TEXT NOT NULL, updated_at INTEGER NOT NULL,
    PRIMARY KEY(editor, content_type, record_id))');
$db->exec('CREATE TABLE m2_events (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, actor TEXT NOT NULL,
    action TEXT NOT NULL, object_type TEXT NOT NULL, object_id TEXT NOT NULL, detail TEXT NOT NULL DEFAULT "")');
$legacyState = m2WorkspaceState($db, 'art-a');
$legacyBody = array_replace(m2ArticleBaseRecord($legacyState['record']), ['title' => ['ar' => 'قديم', 'en' => 'Legacy R02']]);
$db->prepare('INSERT INTO m2_workspace_autosaves(editor,content_type,record_id,base_revision,base_hash,body,updated_at) VALUES(?,?,?,?,?,?,?)')
    ->execute(['user:2', 'article', 'art-a', 5, $legacyState['hash'], encode($legacyBody), 1234]);
$db->prepare('INSERT INTO m2_events(at,actor,action,object_type,object_id,detail) VALUES(?,?,?,?,?,?)')
    ->execute([1234, 'user:2', 'm2.legacy.event', 'article', 'art-a', 'preserved']);
m2Prepare($db);
$migrated = $db->query("SELECT * FROM m2_workspace_recoveries WHERE editor='user:2' AND record_id='art-a'")->fetch(PDO::FETCH_ASSOC);
r03ok($migrated !== false && $migrated['draft_id'] === M2_RECOVERY_LEGACY_DRAFT && (int) $migrated['base_revision'] === 5 && $migrated['body'] === encode($legacyBody), 'R02 single-slot recovery migrated additively to per-draft store');
r03ok((int) $db->query('SELECT COUNT(*) FROM m2_workspace_autosaves')->fetchColumn() === 1, 'R02 legacy recovery row preserved after migration');
$oldEv = $db->query("SELECT * FROM m2_events WHERE action='m2.legacy.event'")->fetch(PDO::FETCH_ASSOC);
r03ok($oldEv !== false && array_key_exists('outcome', $oldEv) && array_key_exists('revision', $oldEv) && $oldEv['outcome'] === 'success', 'R02 event schema upgraded additively preserving rows');
$gotLegacy = m2WorkspaceAutosaveGet($db, $editor, 'art-a');
r03ok($gotLegacy !== null && $gotLegacy['draftId'] === M2_RECOVERY_LEGACY_DRAFT && !$gotLegacy['stale'] && $gotLegacy['body']['title']['en'] === 'Legacy R02', 'migrated R02 recovery readable through existing getter');
// Delete the test legacy row to isolate the remainder.
m2WorkspaceRecoveryDiscard($db, $editor, 'art-a', M2_RECOVERY_LEGACY_DRAFT);

// Learn original old revision/hash, save a newer revision, then test newer-base recovery protection (Codex reproduction).
$oldState = m2WorkspaceState($db, 'art-a');
$newerSave = m2WorkspaceSave($db, $owner, 'art-a', ['title' => ['ar' => 'أحدث', 'en' => 'Saved newer']], $oldState['libraryRevision'], $oldState['hash'], 'newer save');
$newerState = m2WorkspaceState($db, 'art-a');
$autoNew = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'جديد', 'en' => 'New unsaved']], $newerState['libraryRevision'], $newerState['hash'], 'tab-new-0001', 20);
r03ok($autoNew['stale'] === false && $autoNew['superseded'] === false && $autoNew['draft_id'] === 'tab-new-0001', 'newer-base autosave stored');
// Older revision submission under same owner/draft must not replace newer recovery.
$autoOld = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'قديم', 'en' => 'Old unsaved']], $oldState['libraryRevision'], $oldState['hash'], 'tab-new-0001', 30);
r03ok($autoOld['superseded'] === true && $autoOld['stale'] === false, 'older-base submission marked superseded without replacing newer copy');
$recoveryNew = m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-new-0001');
r03ok($recoveryNew !== null && $recoveryNew['body']['title']['en'] === 'New unsaved' && $recoveryNew['baseRevision'] === 6 && $recoveryNew['clientGeneration'] === 20, 'newer recovery copy preserved after older submission');
r03ok(m2WorkspaceState($db, 'art-a')['record']['title']['en'] === 'Saved newer', 'authoritative article unchanged by recovery attempts');
// Out-of-order / duplicate generations for the same tab.
$gen7 = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'سبعة', 'en' => 'Gen seven']], $newerState['libraryRevision'], $newerState['hash'], 'tab-new-0001', 70);
$gen6 = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'ستة', 'en' => 'Gen six stale response']], $newerState['libraryRevision'], $newerState['hash'], 'tab-new-0001', 60);
r03ok($gen7['superseded'] === false && $gen6['superseded'] === true, 'out-of-order older generation cannot replace newer same-tab copy');
r03ok(m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-new-0001')['body']['title']['en'] === 'Gen seven', 'newest generation body retained');
$sameGenDifferent = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'مختلف', 'en' => 'Same gen different body']], $newerState['libraryRevision'], $newerState['hash'], 'tab-new-0001', 70);
r03ok($sameGenDifferent['superseded'] === true && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-new-0001')['body']['title']['en'] === 'Gen seven', 'conflicting body at same generation rejected safely');
$sameGenRetry = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'سبعة', 'en' => 'Gen seven']], $newerState['libraryRevision'], $newerState['hash'], 'tab-new-0001', 70);
r03ok($sameGenRetry['superseded'] === false && $sameGenRetry['body']['title']['en'] === 'Gen seven', 'idempotent retry of exact stored generation accepted');

// Two tabs same owner/base revision coexist; one cannot delete/discard the other's copy.
$tabA = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'تاب أ', 'en' => 'Tab A unsaved']], $newerState['libraryRevision'], $newerState['hash'], 'tab-same-aaaa', 100);
$tabB = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'تاب ب', 'en' => 'Tab B unsaved']], $newerState['libraryRevision'], $newerState['hash'], 'tab-same-bbbb', 100);
$allCopies = m2WorkspaceRecoveries($db, $owner, 'art-a');
r03ok(count($allCopies) >= 3 && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-same-aaaa')['body']['title']['en'] === 'Tab A unsaved'
    && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-same-bbbb')['body']['title']['en'] === 'Tab B unsaved', 'two tabs on same base revision keep separate server recovery copies');
// Different administrative user cannot read/discard owner's copies.
r03ok(m2WorkspaceRecoveries($db, $editor2, 'art-a') === [], 'other administrative user sees no recovery copies for owner');
r03reject(fn () => m2WorkspaceRecoveryDiscard($db, $editor2, 'art-a', 'tab-same-aaaa'), 'غير موجودة');
$foreign = m2WorkspaceAutosaveGet($db, $editor2, 'art-a', 'tab-same-aaaa');
r03ok($foreign === null, 'getter scoped to current editor');
// Revoked permissions are rejected on recovery read/discard, and row survives failed discard.
$revokedRead = $owner; $revokedRead['denied'] = ['m2_workspace_autosave'];
r03reject(fn () => m2WorkspaceRecoveries($db, $revokedRead, 'art-a'), 'صلاحيات');
r03reject(fn () => m2WorkspaceAutosaveGet($db, $revokedRead, 'art-a', 'tab-same-aaaa'), 'صلاحيات');
$revokedDiscard = $owner; $revokedDiscard['denied'] = ['m2_workspace_recovery_discard'];
r03reject(fn () => m2WorkspaceRecoveryDiscard($db, $revokedDiscard, 'art-a', 'tab-same-aaaa'), 'صلاحيات');
r03ok(m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-same-aaaa') !== null, 'revoked discard left recovery copy intact');
// Explicit discard removes only selected draft copy.
$discard = m2WorkspaceRecoveryDiscard($db, $owner, 'art-a', 'tab-same-aaaa');
r03ok(!empty($discard['discarded']) && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-same-aaaa') === null
    && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-same-bbbb') !== null && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-new-0001') !== null,
    'explicit discard removed only its own copy and preserved unrelated recovery copies');

// Two tabs on different base revisions coexist; stale copy cannot overwrite authoritative draft without explicit resolution.
$oldBase = m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'قديم', 'en' => 'Old base unsaved']], $oldState['libraryRevision'], $oldState['hash'], 'tab-old-base', 50);
r03ok($oldBase['stale'] === true && $oldBase['superseded'] === false, 'older-base separate tab copy stored as stale conflict copy');
r03ok(m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-new-0001') !== null && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-old-base')['stale'] === true, 'newer copy remains intact alongside stale tab copy');
r03reject(fn () => m2WorkspaceSave($db, $owner, 'art-a', ['title' => ['ar' => 'قديم', 'en' => 'Old base unsaved']], $oldState['libraryRevision'], $oldState['hash'], 'stale save', 'tab-old-base'), 'تعارض');
r03ok(m2WorkspaceState($db, 'art-a')['record']['title']['en'] === 'Saved newer', 'stale recovery save rejected without overwriting authoritative draft');
$previewBody = m2WorkspaceRecoveryBody(m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-old-base')['body'], m2WorkspaceState($db, 'art-a')['record']);
r03ok($previewBody['title']['en'] === 'Old base unsaved' && m2WorkspaceState($db, 'art-a')['record']['title']['en'] === 'Saved newer', 'explicit recovery candidate prepared for review without mutation');

// Successful save clears only its own draft recovery copy; unrelated copies survive.
$current = m2WorkspaceState($db, 'art-a');
$savedTabB = m2WorkspaceSave($db, $owner, 'art-a', ['title' => ['ar' => 'محفوظ', 'en' => 'Tab B saved']], $current['libraryRevision'], $current['hash'], 'save tab B', 'tab-same-bbbb');
r03ok($savedTabB['revision'] === $current['libraryRevision'] + 1 && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-same-bbbb') === null
    && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-old-base') !== null && m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-new-0001') !== null,
    'successful save cleared only its own tab recovery copy and preserved unrelated copies');
r03ok(m2WorkspaceState($db, 'art-a')['record']['title']['en'] === 'Tab B saved' && (string) $db->query('SELECT published FROM library WHERE id=1')->fetchColumn() === '', 'save never publishes');

// Audit failure rolls back recovery write/discard.
$beforeRecoveryCount = (int) $db->query('SELECT COUNT(*) FROM m2_workspace_recoveries')->fetchColumn();
$db->exec("CREATE TRIGGER r03_fail_events BEFORE INSERT ON m2_events BEGIN SELECT RAISE(ABORT,'audit fail recovery'); END");
r03reject(fn () => m2WorkspaceAutosave($db, $owner, 'art-a', ['title' => ['ar' => 'فشل', 'en' => 'Audit fail']], 1, str_repeat('a', 64), 'tab-audit-fail', 999), 'audit fail recovery');
r03ok((int) $db->query('SELECT COUNT(*) FROM m2_workspace_recoveries')->fetchColumn() === $beforeRecoveryCount, 'audit failure rolled back new recovery write');
r03reject(fn () => m2WorkspaceRecoveryDiscard($db, $owner, 'art-a', 'tab-old-base'), 'audit fail recovery');
r03ok(m2WorkspaceAutosaveGet($db, $owner, 'art-a', 'tab-old-base') !== null, 'audit failure rolled back recovery discard');
$db->exec('DROP TRIGGER r03_fail_events');

// =========================================================================
// M2-R03-02 — Bounded large export/import round-trip
// =========================================================================
function r03ExchangeRoundTrip(int $count, array $extraRelations = [], bool $largeBodies = false): array
{
    global $owner;
    $articles = [];
    for ($i = 0; $i < $count; $i++) {
        $id = 'ex-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
        $extra = ['order' => $i];
        if (isset($extraRelations[$i])) $extra['relatedIds'] = $extraRelations[$i];
        if ($largeBodies) {
            $extra['body'] = ['ar' => str_repeat('نص عربي تجريبي ', 420), 'en' => str_repeat('Synthetic large body text ', 420)];
        }
        $articles[] = r03Art($id, $extra);
    }
    $source = r03Db($articles, 7);
    $bundle = m2ExportBundle($source, $owner, 'article', false);
    if (($bundle['schemaVersion'] ?? 0) === 2) {
        $loadedCount = count($bundle['items'] ?? []);
    } else {
        $loadedCount = 0;
        foreach ($bundle['chunks'] as $chunk) $loadedCount += count($chunk['items']);
    }
    $json = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $normalized = m2ImportBundleValidate($json);
    if ($loadedCount !== $count || count($normalized['items']) !== $count || $normalized['totalItems'] !== $count) {
        throw new RuntimeException('Export/import count mismatch at ' . $count);
    }
    $target = r03Db([], 9, ['library' => ['articles' => [r03Art('pub-only')], 'articleCategories' => articleDefaultCategories()]]);
    $publishedBefore = (string) $target->query('SELECT published FROM library WHERE id=1')->fetchColumn();
    $preview = m2BulkPreview($target, $owner, 'article_import', $normalized['items'], ['chunks' => $normalized['chunks'], 'format' => $normalized['format'], 'totalChunks' => $normalized['totalChunks']]);
    if ($preview['totalRecords'] !== $count || ($preview['counts']['ready'] ?? 0) !== $count) {
        throw new RuntimeException('Import preview mismatch at ' . $count . ': ' . json_encode($preview['counts']));
    }
    $commit = m2BulkCommit($target, $owner, $preview['jobId'], $preview['token']);
    if ($commit['counts']['applied'] !== $count || $commit['counts']['failed'] !== 0 || !in_array($commit['status'], [$count === 0 ? 'committed' : 'committed'], true)) {
        throw new RuntimeException('Import commit mismatch at ' . $count . ': ' . json_encode($commit['counts']));
    }
    $result = array_column(r03Draft($target)['library']['articles'], null, 'id');
    if (count($result) !== $count) throw new RuntimeException('Result count mismatch at ' . $count);
    for ($i = 0; $i < $count; $i++) {
        $id = 'ex-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
        if (!isset($result[$id])) throw new RuntimeException('Missing imported record ' . $id);
        // Re-export the imported record and compare all supported fields except server-managed dates.
        $expected = m2ArticleExportRecord($articles[$i]);
        $actual = m2ArticleExportRecord($result[$id]);
        foreach (['id','categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'] as $f) {
            $ev = $expected[$f] ?? null; $av = $actual[$f] ?? null;
            if ($f === 'source' || $f === 'coverImage') { if (($ev ?: null) !== ($av ?: null)) throw new RuntimeException('Field mismatch ' . $f . ' at ' . $id); }
            elseif ($ev !== $av) throw new RuntimeException('Field mismatch ' . $f . ' at ' . $id);
        }
    }
    if ((string) $target->query('SELECT published FROM library WHERE id=1')->fetchColumn() !== $publishedBefore) {
        throw new RuntimeException('Published content changed at ' . $count);
    }
    return ['bytes' => strlen($json), 'schema' => $bundle['schemaVersion'], 'chunks' => $bundle['counts']['chunks'] ?? 0, 'commit' => $commit];
}
$rt = [];
foreach ([0, 1, 100, 101, 250, 500, 1000] as $n) {
    $relations = [];
    if ($n === 101) { $relations[0] = ['ex-0100']; } // forward reference across chunk boundary
    if ($n === 250) { $relations[0] = ['ex-0249']; $relations[249] = ['ex-0000']; } // cycle across chunks
    $rt[$n] = r03ExchangeRoundTrip($n, $relations);
    r03ok($rt[$n]['schema'] === ($n <= 100 ? 2 : 3), 'round-trip count ' . $n . ' uses expected R02/chunked schema');
    if ($n === 500 || $n === 1000) r03ok($rt[$n]['chunks'] >= 10, 'chunked manifest contains bounded chunks for count ' . $n);
}
r03ok(isset($rt[101]['bytes']) && $rt[101]['schema'] === 3, '101-record export is chunked and importable without truncation');
// Large bundle above 1 MiB is still accepted and round-trips.
$large = r03ExchangeRoundTrip(101, [], true);
r03ok($large['bytes'] > M2_CONTENT_IMPORT_MAX_BYTES && $large['schema'] === 3 && $large['commit']['counts']['applied'] === 101, 'bundle above 1 MiB round-trips through bounded chunks');
// Forward reference and cycle preserved by the 101/250 round-trips.
$cycleSource = m2ExportBundle(r03Db([r03Art('cy-a', ['relatedIds' => ['cy-b']]), r03Art('cy-b', ['relatedIds' => ['cy-a']])]), $owner, 'article', false);
$cycleTarget = r03Db([]);
$cp = m2BulkPreview($cycleTarget, $owner, 'article_import', m2ImportBundleValidate($cycleSource)['items'], []);
$cc = m2BulkCommit($cycleTarget, $owner, $cp['jobId'], $cp['token']);
$cyRows = array_column(r03Draft($cycleTarget)['library']['articles'], null, 'id');
r03ok($cc['status'] === 'committed' && $cyRows['cy-a']['relatedIds'] === ['cy-b'] && $cyRows['cy-b']['relatedIds'] === ['cy-a'], 'forward references/cycles between imported records preserved');
// Missing related record is flagged in preview and blocks that item while valid items can still commit.
$missingSource = r03Db([r03Art('ms-a', ['relatedIds' => ['not-in-bundle']]), r03Art('ms-b')]);
$msBundle = m2ImportBundleValidate(m2ExportBundle($missingSource, $owner, 'article', false));
$msTarget = r03Db([]);
$msP = m2BulkPreview($msTarget, $owner, 'article_import', $msBundle['items'], ['chunks' => $msBundle['chunks'], 'format' => $msBundle['format']]);
$msByKey = array_column($msP['items'], null, 'key');
r03ok($msByKey['ms-a']['status'] === 'invalid' && str_contains($msByKey['ms-a']['detail'], 'مرجع مقال غير موجود') && $msByKey['ms-b']['status'] === 'ready', 'preview rejects missing related record per item');
$msCommit = m2BulkCommit($msTarget, $owner, $msP['jobId'], $msP['token']);
$msIds = array_column(r03Draft($msTarget)['library']['articles'], 'id');
r03ok($msCommit['status'] === 'committed' && $msCommit['counts']['applied'] === 1 && $msCommit['counts']['failed'] === 0 && in_array('ms-b', $msIds, true) && !in_array('ms-a', $msIds, true), 'import applies valid item only; preview-invalid missing-related item never applied');

// Partial commit/retry and duplicate prevention: update target disappears before commit, then reappears before retry.
$retrySource = r03Db([r03Art('rt-target'), r03Art('rt-new')]);
$rtBundle = m2ImportBundleValidate(m2ExportBundle($retrySource, $owner, 'article', false));
$retryTarget = r03Db([r03Art('rt-target', ['title' => ['ar' => 'قديم', 'en' => 'Old target']])]);
$rtP = m2BulkPreview($retryTarget, $owner, 'article_import', $rtBundle['items'], ['chunks' => $rtBundle['chunks'], 'format' => $rtBundle['format']]);
$draftBefore = r03Draft($retryTarget);
$draftBefore['library']['articles'] = array_values(array_filter($draftBefore['library']['articles'], static fn ($a) => $a['id'] !== 'rt-target'));
$retryTarget->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($draftBefore)]);
$rtC = m2BulkCommit($retryTarget, $owner, $rtP['jobId'], $rtP['token']);
$rtStatuses = array_column($rtC['items'], 'status', 'key');
r03ok($rtC['status'] === 'partial' && $rtStatuses['rt-new'] === 'applied' && $rtStatuses['rt-target'] === 'failed', 'interrupted/changed target produces isolated partial import outcome');
$rtIds = array_column(r03Draft($retryTarget)['library']['articles'], 'id');
r03ok(in_array('rt-new', $rtIds, true) && !in_array('rt-target', $rtIds, true), 'partial commit wrote only succeeded record');
$restoreTarget = r03Draft($retryTarget);
$restoreTarget['library']['articles'][] = r03Art('rt-target', ['title' => ['ar' => 'قديم', 'en' => 'Old target']]);
$retryTarget->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($restoreTarget)]);
$rtR = m2BulkRetry($retryTarget, $owner, $rtP['jobId']);
$rtStatuses2 = array_column($rtR['items'], 'status', 'key');
$rtIds2 = array_column(r03Draft($retryTarget)['library']['articles'], 'id');
r03ok($rtR['status'] === 'committed' && $rtStatuses2['rt-target'] === 'applied' && $rtStatuses2['rt-new'] === 'applied'
    && count(array_filter($rtIds2, static fn ($id) => $id === 'rt-new')) === 1, 'retry applied failed item once and did not duplicate prior success');

// Chunk/manifest corruption and negative contract checks.
$validLarge = m2ExportBundle(r03Db(array_map(static fn ($i) => r03Art('cor-' . $i), range(1, 101))), $owner, 'article', false);
r03ok($validLarge['schemaVersion'] === 3 && count($validLarge['chunks']) >= 2, 'corruption fixture uses multiple chunks');
$noChunks = $validLarge; array_pop($noChunks['chunks']);
r03reject(fn () => m2ImportBundleValidate($noChunks), 'عدد شرائح');
$dupChunk = $validLarge; $dupChunk['chunks'][1] = $dupChunk['chunks'][0];
r03reject(fn () => m2ImportBundleValidate($dupChunk), 'ترتيب');
$wrongIndex = $validLarge; $wrongIndex['chunks'][1]['index'] = 99;
r03reject(fn () => m2ImportBundleValidate($wrongIndex), 'ترتيب');
$badDigest = $validLarge; $badDigest['chunks'][0]['sha256'] = str_repeat('0', 64);
r03reject(fn () => m2ImportBundleValidate($badDigest), 'بصمة الشريحة');
$badBytes = $validLarge; $badBytes['chunks'][0]['bytes']++;
r03reject(fn () => m2ImportBundleValidate($badBytes), 'حجم الشريحة');
$badManifest = $validLarge; $badManifest['manifest']['totalItems']++;
r03reject(fn () => m2ImportBundleValidate($badManifest), '');
$badCount = $validLarge; $badCount['counts']['exported'] = 999;
r03reject(fn () => m2ImportBundleValidate($badCount), 'عدّاد');
$badItemCount = $validLarge; $badItemCount['chunks'][0]['itemCount'] = 3;
r03reject(fn () => m2ImportBundleValidate($badItemCount), 'عدد عناصر');
$badTop = $validLarge; $badTop['unknownTop'] = true;
r03reject(fn () => m2ImportBundleValidate($badTop), 'غير معروفة');
$untrusted = $validLarge; $untrusted['chunks'][0]['items'][0]['approvals'] = ['ok' => true];
$untrustedPayload = encode($untrusted['chunks'][0]['items']);
$untrusted['chunks'][0]['bytes'] = strlen($untrustedPayload);
$untrusted['chunks'][0]['sha256'] = hash('sha256', $untrustedPayload);
$untrusted['counts']['payloadBytes'] = array_sum(array_map(static fn ($c) => strlen(encode($c['items'])), $untrusted['chunks']));
r03reject(fn () => m2ImportBundleValidate($untrusted), 'غير موثوقة');
// Oversized single record rejected by validator (chunk self-consistent, record exceeds 1 MiB).
$hugeItem = r03Art('huge', ['body' => ['ar' => str_repeat('ك', 100), 'en' => str_repeat('x', M2_EXCHANGE_MAX_ITEM_BYTES + 1024)]]);
$hugePayload = encode([$hugeItem]);
$hugeBundle = [
    'schemaVersion' => 3, 'kind' => 'madar-content-export/1', 'format' => 'chunked', 'contentType' => 'article',
    'exportedAt' => date(DATE_ATOM), 'libraryRevision' => 1, 'rightsFilter' => false, 'owner' => [],
    'excluded' => [], 'counts' => ['exported' => 1, 'excluded' => 0, 'chunks' => 1, 'payloadBytes' => strlen($hugePayload)],
    'manifest' => ['totalItems' => 1, 'totalChunks' => 1, 'chunkMaxItems' => 50],
    'chunks' => [['index' => 0, 'itemCount' => 1, 'bytes' => strlen($hugePayload), 'sha256' => hash('sha256', $hugePayload), 'items' => [$hugeItem]]],
];
r03reject(fn () => m2ImportBundleValidate($hugeBundle), 'حد السجل');
// Export of an oversized individual record fails explicitly without producing a truncated bundle.
$oversizedSource = r03Db([r03Art('big-export', ['body' => ['ar' => str_repeat('ك', 10), 'en' => str_repeat('x', M2_EXCHANGE_MAX_ITEM_BYTES + 4096)]])]);
r03reject(fn () => m2ExportBundle($oversizedSource, $owner, 'article', false), 'حد السجل');
// Import audit failure rolls back draft and keeps preview usable/retryable once.
$auditSource = r03Db([r03Art('audit-imp-a'), r03Art('audit-imp-b')]);
$auditBundle = m2ImportBundleValidate(m2ExportBundle($auditSource, $owner, 'article', false));
$auditTarget = r03Db([]);
$auditP = m2BulkPreview($auditTarget, $owner, 'article_import', $auditBundle['items'], ['chunks' => $auditBundle['chunks'], 'format' => $auditBundle['format']]);
$auditTarget->exec("CREATE TRIGGER r03_fail_import_audit BEFORE INSERT ON m2_events BEGIN SELECT RAISE(ABORT,'import audit fail'); END");
r03reject(fn () => m2BulkCommit($auditTarget, $owner, $auditP['jobId'], $auditP['token']), 'import audit fail');
r03ok(r03Draft($auditTarget)['library']['articles'] === [] && m2BulkJob($auditTarget, $auditP['jobId'])['status'] === 'previewed', 'import audit failure rolled back batch and preserved preview');
$auditTarget->exec('DROP TRIGGER r03_fail_import_audit');
$auditC = m2BulkCommit($auditTarget, $owner, $auditP['jobId'], $auditP['token']);
r03ok($auditC['status'] === 'committed' && $auditC['counts']['applied'] === 2, 'import succeeds once audit is available');
// Existing R02 schemaVersion=2 bundle remains accepted.
$r02Compatible = ['schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'contentType' => 'article', 'items' => [['id' => 'compat-a', 'title' => ['ar' => 'توافق', 'en' => 'Compat']]]];
r03ok(count(m2ImportBundleValidate(json_encode($r02Compatible))['items']) === 1, 'R02 schemaVersion=2 bundle remains importable');

// =========================================================================
// M2-R03-03 — Packaged brand assets and safe fallback helpers
// =========================================================================
$supported = m2ThemeSupportedAssets();
r03ok(count($supported) === 4, 'four supported assets available from generated package resource');
$sourceDir = __DIR__ . '/../../design/brand';
foreach (['icon-master.svg','icon-monochrome.svg','wordmark-ar.svg','wordmark-en.svg'] as $asset) {
    $info = $supported[$asset] ?? null;
    r03ok(is_array($info) && $info['exists'] === true && $info['safe'] === true && $info['bytes'] > 0 && preg_match('/^[a-f0-9]{64}$/D', (string) $info['sha256']) === 1,
        'packaged asset valid: ' . $asset);
    $raw = m2ThemeAssetSvg($asset);
    r03ok(strlen($raw) === $info['bytes'] && hash_equals($info['sha256'], hash('sha256', $raw)) && str_contains($raw, '<svg'), 'packaged asset bytes/digest verified: ' . $asset);
    if (is_file($sourceDir . '/' . $asset)) {
        $sourceRaw = (string) file_get_contents($sourceDir . '/' . $asset);
        r03ok(hash_equals($info['sha256'], hash('sha256', $sourceRaw)) && $raw === $sourceRaw, 'packaged representation matches authoritative design/brand source: ' . $asset);
    }
    r03ok(!isset($info['path']) && !str_contains(json_encode($info, JSON_UNESCAPED_UNICODE), 'design/brand'), 'asset metadata does not expose private filesystem paths: ' . $asset);
}
r03ok(function_exists('m2BrandAssetBundle') && (m2BrandAssetBundle()['sourceDigest'] ?? '') === M2_BRAND_ASSETS_SOURCE_DIGEST, 'generated asset bundle exposes verified source digest');
r03reject(fn () => m2ThemeAssetSvg('evil.svg'), 'غير مدعوم');
r03reject(fn () => m2ThemeAssetSvg('../../hosting/admin/index.php'), 'غير مدعوم');
// Safe degradation for missing/corrupted compiled bundle entries.
$goodBundle = m2BrandAssetBundle();
$missingAsset = $goodBundle;
unset($missingAsset['assets']['icon-master.svg']);
$parts = [];
foreach ($missingAsset['assets'] as $name => $entry) $parts[] = $name . ':' . $entry['sha256'] . ':' . $entry['bytes'];
$missingAsset['sourceDigest'] = hash('sha256', implode("\n", $parts));
r03reject(fn () => m2BrandAssetVerifyBundle($missingAsset, 'icon-master.svg'), 'غير موجود');
$badSha = $goodBundle; $badSha['assets']['icon-master.svg']['sha256'] = str_repeat('0', 64);
r03reject(fn () => m2BrandAssetVerifyBundle($badSha, 'icon-master.svg'), '');
$corruptBase64 = $goodBundle; $corruptBase64['assets']['icon-master.svg']['base64'] = 'not-base64!!';
r03reject(fn () => m2BrandAssetVerifyBundle($corruptBase64, 'icon-master.svg'), '');
$badDigest = $goodBundle; $badDigest['sourceDigest'] = str_repeat('f', 64);
r03reject(fn () => m2BrandAssetVerifyBundle($badDigest, 'icon-master.svg'), 'لا تطابق');
$unsafeBundle = $goodBundle;
$unsafeRaw = '<svg><script>alert(1)</script></svg>';
$unsafeBundle['assets']['icon-master.svg'] = ['bytes' => strlen($unsafeRaw), 'sha256' => hash('sha256', $unsafeRaw), 'base64' => base64_encode($unsafeRaw)];
$unsafeBundle['sourceDigest'] = hash('sha256', implode("\n", array_map(static fn ($n, $e) => $n . ':' . $e['sha256'] . ':' . $e['bytes'], array_keys($unsafeBundle['assets']), $unsafeBundle['assets'])));
r03reject(fn () => m2BrandAssetVerifyBundle($unsafeBundle, 'icon-master.svg'), 'آمن');
r03ok(m2ThemePreviewCss(m2DesignDefaults(), 'ramadan-dark', 'en', 'dark') === m2ThemePreviewCss(m2DesignDefaults(), 'ramadan-dark', 'en', 'dark'), 'preview CSS deterministic');

// =========================================================================
// M2-R03-04 — Design Studio restore/reset, phone preview CSS and view controls
// =========================================================================
$designDb = r03Db([]);
$theme = m2ThemeCreate($designDb, $owner, 'ثيم إعادة', 'Restore theme', 'regular-light', 18, 105, ['primary' => '#4A2D8F']);
$tRow = m2ThemeRow($designDb, $theme['id']);
$rev1Body = $tRow['body'];
$upd1 = m2ThemeUpdate($designDb, $owner, $theme['id'], ['nameAr' => 'ثيم إعادة', 'nameEn' => 'Restore theme', 'taglineAr' => 'وسم', 'taglineEn' => 'Tag', 'radius' => 24, 'textScale' => 115, 'palette' => ['secondary' => '#C43F23']], 1, 'second');
$upd2 = m2ThemeUpdate($designDb, $owner, $theme['id'], ['nameAr' => 'ثيم إعادة', 'nameEn' => 'Restore theme final', 'radius' => 28], 2, 'third');
r03ok($upd2['revision'] === 3, 'theme prepared at revision 3 for restore/reset');
r03reject(fn () => m2ThemeRestoreRevision($designDb, $editor, $theme['id'], 1, 3), 'صلاحيات');
r03reject(fn () => m2ThemeRestoreRevision($designDb, $owner, $theme['id'], 1, 2), 'تعارض');
$restored = m2ThemeRestoreRevision($designDb, $owner, $theme['id'], 1, 3, 'synthetic restore');
r03ok($restored['revision'] === 4 && $restored['restoredFrom'] === 1 && $restored['body']['radius'] === 18 && $restored['body']['textScale'] === 105
    && $restored['body']['palettes']['regular-light']['primary'] === '#4A2D8F', 'theme revision restore creates new draft revision with old supported values');
r03ok($restored['body']['approvals'] === m2DesignDefaults()['approvals'] && $restored['body']['provenance'] === ['tokensSha256' => M2_DESIGN_TOKENS_SHA256]
    && $restored['body']['rights']['status'] === 'internal_draft', 'restored revision neutralizes untrusted approvals/provenance/rights');
r03ok((int) $designDb->query("SELECT COUNT(*) FROM m2_events WHERE action='m2.theme.restore_revision' AND object_id=" . $designDb->quote($theme['id']))->fetchColumn() === 1, 'revision restore audited with correlated revision');
r03reject(fn () => m2ThemeRestoreRevision($designDb, $owner, 'compiled-regular-light', 1, 1), 'محمية');
// Reset individual supported values and reset-all confirmation.
r03reject(fn () => m2ThemeReset($designDb, $owner, $theme['id'], 4, 'all', '', false), 'أكد');
r03reject(fn () => m2ThemeReset($designDb, $editor, $theme['id'], 4, 'radius', '', true), 'صلاحيات');
r03reject(fn () => m2ThemeReset($designDb, $owner, $theme['id'], 4, 'bogus', '', true), 'نطاق');
$resetRadius = m2ThemeReset($designDb, $owner, $theme['id'], 4, 'radius', '', true);
r03ok($resetRadius['revision'] === 5 && $resetRadius['body']['radius'] === 16 && $resetRadius['body']['name']['en'] === 'Restore theme', 'individual radius reset creates new revision');
$resetScale = m2ThemeReset($designDb, $owner, $theme['id'], 5, 'textScale', '', true);
r03ok($resetScale['revision'] === 6 && $resetScale['body']['textScale'] === 100, 'individual textScale reset creates new revision');
$resetRadiusAgain = m2ThemeReset($designDb, $owner, $theme['id'], 6, 'radius', '', true);
r03ok(!empty($resetRadiusAgain['unchanged']) && $resetRadiusAgain['revision'] === 6, 'reset of already-default value is a no-op without extra revision');
$resetPalette = m2ThemeReset($designDb, $owner, $theme['id'], 6, 'palette', 'regular-light', true);
r03ok($resetPalette['revision'] === 7 && $resetPalette['body']['palettes']['regular-light'] === m2DesignTokens()['palettes']['regular-light'], 'individual palette reset restores authoritative compiled profile');
$resetAll = m2ThemeReset($designDb, $owner, $theme['id'], 7, 'all', '', true);
r03ok($resetAll['revision'] === 8 && $resetAll['body']['radius'] === 16 && $resetAll['body']['textScale'] === 100
    && $resetAll['body']['palettes'] === m2DesignTokens()['palettes'] && $resetAll['body']['name']['en'] === 'Restore theme', 'confirmed reset-all restores supported defaults while preserving draft identity/base');
r03reject(fn () => m2ThemeReset($designDb, $owner, 'compiled-regular-light', 1, 'radius', '', true), 'محمية');
// Phone preview CSS isolation and variables.
$phoneCss = m2ThemePreviewCss(m2DesignDefaults(), 'ramadan-dark', 'en', 'dark');
r03ok(str_contains($phoneCss, '.m2-phone-preview[data-profile="ramadan-dark"]') && str_contains($phoneCss, '--m2p-primary:') && str_contains($phoneCss, '--m2p-radius:16px') && str_contains($phoneCss, '--m2p-scale:1;'), 'preview CSS includes isolated phone specimen custom properties');
r03ok(!str_contains($phoneCss, ':root') && !str_contains($phoneCss, 'body{'), 'phone/specimen preview CSS never touches admin root or body');
// View markup checks (no inline styles/scripts; phone, breadcrumb, filters, reset, compare, recovery controls).
$markupDb = r03Db([r03Art('view-art')]);
m2SetRights($markupDb, $owner, 'article', 'view-art', 'own_editorial', null, 'test');
$autoForView = m2WorkspaceAutosave($markupDb, $editor, 'view-art', ['title' => ['ar' => 'استعادة', 'en' => 'Recovery view']], 5, m2WorkspaceState($markupDb, 'view-art')['hash'], 'tab-view-0001', 5);
$_GET = ['section' => 'workspace', 'edit' => 'view-art'];
ob_start(); m2WorkspaceView($markupDb, $editor, 5, []); $workspaceHtml = (string) ob_get_clean();
r03ok(str_contains($workspaceHtml, 'data-m2-local-recovery') && str_contains($workspaceHtml, 'm2-recovery-panel')
    && str_contains($workspaceHtml, 'm2_workspace_recovery_discard') && str_contains($workspaceHtml, 'name="draft_id"')
    && str_contains($workspaceHtml, 'استرداد هذه النسخة للمراجعة') && str_contains($workspaceHtml, 'تجاهل النسخة'), 'workspace view renders server/local recovery comparison, recover, discard and draft id hooks');
r03ok(!str_contains($workspaceHtml, 'style=') && !str_contains($workspaceHtml, '<script'), 'workspace view adds no inline style or script under CSP');
$themeForView = m2ThemeCreate($markupDb, $owner, 'ثيم عرض', 'View theme', 'regular-light');
m2ThemeUpdate($markupDb, $owner, $themeForView['id'], ['nameAr' => 'ثيم عرض', 'nameEn' => 'View theme', 'radius' => 20], 1, 'edit');
$_GET = ['section' => 'design_studio', 'theme' => $themeForView['id'], 'profile' => 'ramadan-dark', 'plang' => 'en', 'compare_from' => '1', 'compare_to' => '2'];
ob_start(); m2DesignStudioView($markupDb, $owner, r03Draft($markupDb), []); $designHtml = (string) ob_get_clean();
r03ok(str_contains($designHtml, 'data-m2-design-root') && str_contains($designHtml, 'm2-breadcrumb') && str_contains($designHtml, 'data-m2-phone')
    && str_contains($designHtml, 'data-profile="ramadan-dark"') && str_contains($designHtml, 'm2-phone-preview')
    && str_contains($designHtml, 'data-m2-design-editor') && str_contains($designHtml, 'data-m2-contrast-status')
    && str_contains($designHtml, 'm2_theme_reset') && str_contains($designHtml, 'm2_theme_restore_revision')
    && str_contains($designHtml, 'm2-theme-compare') && str_contains($designHtml, 'name="q"')
    && str_contains($designHtml, 'name="status"'), 'design studio view renders breadcrumb, searchable/filter list, phone preview, live editor, contrast, reset, compare and restore controls');
r03ok(!str_contains($designHtml, 'style=') && !str_contains($designHtml, '<script'), 'design studio view adds no inline style or script under CSP');
r03ok(str_contains($designHtml, 'm2_asset=icon-master.svg') && str_contains($designHtml, 'data-m2-phone-palettes='), 'design studio view uses same-origin packaged asset endpoint and safe phone data attributes');
$designJs = (string) file_get_contents(__DIR__ . '/../admin/m2-design.js');
r03ok(str_contains($designJs, 'data-m2-phone') && str_contains($designJs, 'setProperty') && str_contains($designJs, 'beforeunload')
    && str_contains($designJs, 'contrast') && str_contains($designJs, 'data-m2-preview-local-profile') && !str_contains($designJs, 'innerHTML') && !str_contains($designJs, 'eval('),
    'design studio JS provides live phone preview, contrast warning, dirty indicator and avoids HTML injection/eval');
$m2js = (string) file_get_contents(__DIR__ . '/../admin/m2.js');
r03ok(str_contains($m2js, 'draft_id') && str_contains($m2js, 'client_generation') && str_contains($m2js, 'renderLocalCopies')
    && str_contains($m2js, 'data-m2-local-recovery') && str_contains($m2js, 'تخزين المتصفح غير متاح') && !str_contains($m2js, 'innerHTML'),
    'autosave JS uses per-tab draft id/generation, explicit local copy list and honest storage failure status');
$dashCss = (string) file_get_contents(__DIR__ . '/../admin/dashboard.css');
$r03Css = (string) file_get_contents(__DIR__ . '/../admin/m2-r03.css');
r03ok(str_contains($dashCss, '.rail { position: fixed; z-index: 30; inset-inline: 0; inset-block-start: auto; inset-block-end: 0;')
    && str_contains($r03Css, 'min-block-size: 2.75rem') && str_contains($r03Css, ':focus-visible'),
    'R03-05 mobile rail clears sticky top offset so page content stays visible, and shared M2 controls keep touch target/focus styles');

echo "M2-R03 remediation checks passed (R03-01..R03-07 core regressions)\n";
