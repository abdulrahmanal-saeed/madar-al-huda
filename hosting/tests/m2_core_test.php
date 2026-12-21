<?php
declare(strict_types=1);

/*
 * M2 core checks: REQ-031, REQ-075, REQ-202, REQ-203, REQ-206.
 * Synthetic SQLite only; no live data, no network, no repository writes.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';

function m2c(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function m2cReject(callable $work, string $needle = ''): void
{
    try { $work(); }
    catch (InvalidArgumentException | RuntimeException $error) {
        if ($needle !== '' && !str_contains($error->getMessage(), $needle)) {
            throw new RuntimeException('Rejected for wrong reason: ' . $error->getMessage());
        }
        return;
    }
    throw new RuntimeException('Expected rejection' . ($needle !== '' ? ' containing ' . $needle : ''));
}

function m2Article(string $id, array $extra = []): array
{
    $article = [
        'id' => $id, 'categoryId' => 'repentance',
        'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id],
        'description' => ['ar' => 'وصف', 'en' => 'Description'],
        'body' => ['ar' => 'نص تجريبي ' . $id, 'en' => 'Synthetic body ' . $id],
        'references' => ['ar' => '', 'en' => ''],
        'tags' => ['ar' => [], 'en' => []], 'relatedIds' => [],
        'source' => null, 'coverImage' => null, 'order' => 0, 'featured' => false,
        'createdAt' => 100, 'updatedAt' => 100,
    ];
    return array_replace($article, $extra);
}

function m2Fixture(): array
{
    $db = hdb();
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $sections = defaultSections();
    $sections[] = ['id' => 's-custom123456', 'kind' => 'links', 'visible' => true,
        'title' => ['ar' => 'سلسلة', 'en' => 'Series'], 'items' => [
            ['title' => ['ar' => 'حلقة', 'en' => 'Episode'], 'url' => 'https://example.org/ep']]];
    $draft = [
        'schemaVersion' => 1,
        'library' => [
            'articles' => [
                m2Article('art-a', ['relatedIds' => ['art-b']]),
                m2Article('art-b', ['source' => 'https://external.example/source']),
                m2Article('art-c', ['categoryId' => 'patience', 'order' => 2]),
            ],
            'articleCategories' => articleDefaultCategories(),
            'articleSchemaVersion' => 1,
        ],
        'appearance' => ['sections' => $sections],
    ];
    $body = encode($draft);
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 5, NULL)')->execute([$body]);
    $owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0];
    $editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0];
    $editor2 = ['id' => 3, 'role' => 'editor', 'username' => 'editor2', 'disabled' => 0];
    return [$db, $owner, $editor, $editor2];
}

putenv('MADAR_M1=1');
putenv('MADAR_M2=0');
m2c(!m2Enabled(), 'M2 is disabled by default');
m2c(!allowedAction(['id' => 1, 'role' => 'owner', 'username' => 'o'], 'm2_theme_create', 'design_studio'), 'disabled M2 action denied');
[$db, $owner, $editor, $editor2] = m2Fixture();
putenv('MADAR_M2=1');
m2c(m2Enabled(), 'M2 enabled through MADAR_M2=1');
m2Tables($db);

// -------------------------------------------------------------------------
// REQ-031 — Library section ordering, visibility, legacy links and destinations
// -------------------------------------------------------------------------
$snapshot = m2SectionsSnapshot($db);
m2c($snapshot['revision'] === 5 && count($snapshot['sections']) === count(defaultSections()) + 1, 'snapshot includes all builtins and the custom section');
$layout = $snapshot['sections'];
// Move custom section first, hide one built-in, keep all old ids and legacy order data.
$custom = array_pop($layout);
array_unshift($layout, $custom);
foreach ($layout as &$section) if (($section['id'] ?? '') === 'radio') $section['visible'] = false;
unset($section);
$saved = m2SectionsApply($db, $owner, $layout, 5);
m2c($saved['revision'] === 6, 'layout saved as a new draft revision');
$after = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
m2c($after['appearance']['sections'][0]['id'] === 's-custom123456', 'custom order round-tripped');
m2c($after['appearance']['sections'][0]['items'][0]['url'] === 'https://example.org/ep', 'legacy custom link preserved');
m2c($db->query('SELECT published FROM library WHERE id=1')->fetchColumn() === null, 'layout import never publishes');
$bad = $after['appearance']['sections'];
$bad[0]['items'][0]['url'] = 'javascript:alert(1)';
m2cReject(fn () => m2SectionsApply($db, $owner, $bad, 6), 'HTTPS');
$bad[0]['items'][0]['url'] = 'https://user:pass@example.org/x';
m2cReject(fn () => m2SectionsApply($db, $owner, $bad, 6), 'بيانات دخول');
$bad[0]['items'][0]['url'] = 'https://127.0.0.1/private';
m2cReject(fn () => m2SectionsApply($db, $owner, $bad, 6), 'خاصة');
$missing = array_values(array_filter($after['appearance']['sections'], fn ($s) => ($s['id'] ?? '') !== 'duas'));
m2cReject(fn () => m2SectionsApply($db, $owner, $missing, 6), 'الأساسية');
m2cReject(fn () => m2SectionsApply($db, $editor, $after['appearance']['sections'], 6), 'صلاحيات');
m2cReject(fn () => m2SectionsApply($db, $owner, $after['appearance']['sections'], 5), 'تعارض');
m2c((int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn() === 6, 'stale layout write did not change the draft');

// -------------------------------------------------------------------------
// REQ-075 — Registry, aliases, direction, orphans, owner verification and permissions
// -------------------------------------------------------------------------
catalogTables($db);
topicsTables($db);
relationshipTables($db);
$db->prepare('INSERT INTO catalog_aliases(alias, content_type, original_id, source, created_at) VALUES(?,?,?,?,?)')
    ->execute(['old-art-a', 'article', 'art-a', 'legacy', time()]);
$registry = m2RegistryOverview($db, $owner);
m2c(isset($registry['types']['article']), 'registered article type appears in registry');
m2c($registry['types']['article']['total'] === 3 && $registry['types']['article']['aliases'] === 1, 'article totals and alias count reconcile');
m2c($registry['types']['article']['owner']['status'] === 'verified_owner', 'article source administrative owner verified');
m2c($registry['types']['article']['allowedActions']['edit'] === true, 'owner can edit article M2 draft');
m2c($registry['types']['tafsir']['owner']['status'] === 'verified_owner' && $registry['types']['tafsir']['owner']['administrative_owner'] === true && $registry['types']['tafsir']['allowedActions']['edit'] === false, 'administrative ownership verified while tafsir M2 editing stays disabled');
m2c($registry['types']['journey_lesson']['owner']['owner_name'] !== null && $registry['types']['journey_lesson']['owner']['editable'] === false, 'lesson owner administratively registered while M2 editing disabled');
m2c(count($registry['types']) === 37 && count($registry['sourceMatrix']) === 8, 'registry covers all 37 types across eight sources');
$filtered = m2RegistryList($db, $owner, ['type' => 'article', 'q' => 'art-a'], 20);
m2c($filtered['total'] === 1 && $filtered['items'][0]['canonicalId'] === 'article:art-a', 'search finds exact article');
m2c($filtered['items'][0]['aliases'] === ['old-art-a'], 'alias reported');
$editorCaps = m2TypeCapabilities($db, 'article', $editor);
m2c($editorCaps['actions']['edit'] === true, 'editor may edit article draft');
m2c(!allowedAction($editor, 'm2_theme_create', 'design_studio'), 'editor cannot manage Design Studio');
m2c(!allowedAction($editor, 'm2_recycle_purge', 'recycle_bin'), 'editor cannot purge');
m2c(!allowedAction($editor, 'm2_rights_set', 'bulk_center'), 'editor cannot set rights');

// -------------------------------------------------------------------------
// REQ-202 — Editing workspace: autosave recovery, conflicts, undo, no publish
// -------------------------------------------------------------------------
$stateA = m2WorkspaceState($db, 'art-a');
m2c($stateA !== null && $stateA['libraryRevision'] === 6, 'workspace reads current revision');
$baseHash = $stateA['hash'];
$baseRev = $stateA['libraryRevision'];
$editA = ['title' => ['ar' => 'عنوان محرر', 'en' => 'Edited title'], 'body' => ['ar' => 'نص محرر', 'en' => 'Edited body']];
$auto = m2WorkspaceAutosave($db, $editor, 'art-a', $editA, $baseRev, $baseHash);
m2c($auto['stale'] === false && $auto['saved_at'] > 0, 'autosave stored against exact base');
$recovered = m2WorkspaceAutosaveGet($db, $editor, 'art-a');
m2c($recovered !== null && $recovered['body']['title']['en'] === 'Edited title' && !$recovered['stale'], 'autosave recovered');
$save1 = m2WorkspaceSave($db, $editor, 'art-a', $editA, $baseRev, $baseHash, 'first editor');
m2c($save1['revision'] === 7 && $save1['record']['title']['en'] === 'Edited title', 'first editor saved new draft');
m2c($db->query('SELECT published FROM library WHERE id=1')->fetchColumn() === null, 'workspace save does not publish');
m2c(m2WorkspaceAutosaveGet($db, $editor, 'art-a') === null, 'own autosave cleared after save');
$stale = m2WorkspaceAutosaveGet($db, $editor2, 'art-a');
// Editor 2 loaded the old revision and gets a conflict on write.
m2cReject(fn () => m2WorkspaceSave($db, $editor2, 'art-a', ['title' => ['ar' => 'قديم', 'en' => 'Stale']], $baseRev, $baseHash), 'تعارض');
$currentNow = m2WorkspaceState($db, 'art-a');
m2c($currentNow['record']['title']['en'] === 'Edited title' && $currentNow['libraryRevision'] === 7, 'stale editor write did not overwrite or lose first save');
$auto2 = m2WorkspaceAutosave($db, $editor2, 'art-a', ['title' => ['ar' => 'مسودة محرر ٢', 'en' => 'Editor 2 draft']], $baseRev, $baseHash);
m2c($auto2['stale'] === true, 'second editor autosave is flagged stale');
$conflict = m2WorkspaceAutosaveGet($db, $editor2, 'art-a');
m2c($conflict !== null && $conflict['stale'] === true, 'conflicting autosave remains recoverable for comparison');
$save2 = m2WorkspaceSave($db, $editor2, 'art-a', ['body' => ['ar' => 'إضافة ثانية', 'en' => 'Second change']], 7, $currentNow['hash'], 'second change');
m2c($save2['revision'] === 8, 'fresh editor saved on latest revision');
$history = m2WorkspaceRevisions($db, 'art-a');
m2c(count($history) === 2 && $history[0]['revision'] === 2 && $history[1]['revision'] === 1, 'workspace history stores both saves');
$undoTarget = $history[1]; // previous saved version (edited title, original body)
$undo = m2WorkspaceUndo($db, $editor, 'art-a', $undoTarget['id'], 8);
m2c($undo['revision'] === 9 && $undo['record']['body']['en'] === 'Edited body', 'undo restores previous revision as a new draft');
m2c($db->query('SELECT published FROM library WHERE id=1')->fetchColumn() === null, 'undo never publishes');
m2cReject(fn () => m2WorkspaceSave($db, $editor, 'art-a', ['unknown_key' => 1], 9, m2WorkspaceState($db, 'art-a')['hash']), 'غير معروفة');
m2cReject(fn () => m2WorkspaceSave($db, $editor, 'art-a', ['source' => 'javascript:alert(1)'], 9, m2WorkspaceState($db, 'art-a')['hash']), 'HTTPS');

// -------------------------------------------------------------------------
// REQ-203 — Bulk preview, partial failure, retry, import preview, rights export
// -------------------------------------------------------------------------
$preview = m2BulkPreview($db, $owner, 'article_set_category', ['art-a', 'art-c', 'missing-id'], ['categoryId' => 'patience']);
m2c($preview['counts']['ready'] === 1 && $preview['counts']['unchanged'] === 1 && $preview['counts']['invalid'] === 1, 'bulk preview reports ready/unchanged/invalid per item');
$beforePreview = $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn();
m2c((int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn() === 9, 'preview changes no draft');
m2cReject(fn () => m2BulkCommit($db, $owner, $preview['jobId'], str_repeat('0', 64)), 'رمز');
$commit = m2BulkCommit($db, $owner, $preview['jobId'], $preview['token']);
m2c($commit['counts']['applied'] === 1 && $commit['status'] === 'committed', 'bulk commit applied ready item only: ' . json_encode($commit, JSON_UNESCAPED_UNICODE));
$afterCommit = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
$artA = array_column($afterCommit['library']['articles'], null, 'id')['art-a'];
m2c($artA['categoryId'] === 'patience', 'category applied in draft');
m2cReject(fn () => m2BulkCommit($db, $owner, $preview['jobId'], $preview['token']), 'تأكيد');
// Partial failure: preview two archives, remove one target before commit -> one applied, one failed.
$preview2 = m2BulkPreview($db, $owner, 'article_archive', ['art-b', 'art-c']);
m2c($preview2['counts']['ready'] === 2, 'archive preview ready for two items');
$draftNow = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
$draftNow['library']['articles'] = array_values(array_filter($draftNow['library']['articles'], fn ($a) => $a['id'] !== 'art-c'));
$db->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($draftNow)]);
$partial = m2BulkCommit($db, $owner, $preview2['jobId'], $preview2['token']);
m2c($partial['status'] === 'partial' && $partial['counts']['applied'] === 1 && $partial['counts']['failed'] === 1, 'partial batch failure reported per item');
$draftAfterPartial = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
m2c(!in_array('art-b', array_column($draftAfterPartial['library']['articles'], 'id'), true), 'successful item committed in partial batch');
$binsAfterPartial = (int) $db->query("SELECT COUNT(*) FROM m2_recycle_bin WHERE record_id='art-b'")->fetchColumn();
m2c($binsAfterPartial === 1, 'archive side effect recorded once');
$retry = m2BulkRetry($db, $owner, $preview2['jobId']);
m2c($retry['status'] === 'partial' && $retry['counts']['applied'] === 1 && $retry['counts']['failed'] === 1, 'retry keeps prior success and reports remaining failure');
m2c((int) $db->query("SELECT COUNT(*) FROM m2_recycle_bin WHERE record_id='art-b'")->fetchColumn() === 1, 'retry is idempotent for applied items');
// Referenced purge is checked while art-b is archived and still referenced by art-a.
$binB = (int) $db->query("SELECT id FROM m2_recycle_bin WHERE record_id='art-b' AND status='archived'")->fetchColumn();
m2c($binB > 0, 'archived article in recycle bin');
$bins = m2RecycleList($db, true);
$binRow = array_values(array_filter($bins, fn ($r) => (int) $r['id'] === $binB))[0];
m2c($binRow['dependencies'] !== [] && str_contains(implode(' ', $binRow['dependencies']), 'art-a'), 'referenced archived item reports dependency');
m2cReject(fn () => m2RecyclePurge($db, $owner, $binB, true), 'مرتبط');
// Import preview per item. Clear art-a relation to the archived art-b in the imported draft.
$importItems = [
    ['key' => 'art-a', 'record' => ['id' => 'art-a', 'title' => ['ar' => 'استيراد', 'en' => 'Imported'], 'relatedIds' => []]],
    ['key' => 'art-a2', 'record' => ['id' => 'art-a2', 'title' => ['ar' => 'غير موجود', 'en' => 'Missing']]],
];
$imp = m2BulkPreview($db, $owner, 'article_update', $importItems);
m2c($imp['counts']['ready'] === 1 && $imp['counts']['invalid'] === 1, 'import preview validates per item');
$impCommit = m2BulkCommit($db, $owner, $imp['jobId'], $imp['token']);
m2c($impCommit['counts']['applied'] === 1 && $impCommit['counts']['failed'] === 0, 'import commit updates ready item only');
$draftImport = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
$artA = array_column($draftImport['library']['articles'], null, 'id')['art-a'];
m2c($artA['title']['en'] === 'Imported', 'imported title saved in draft');
// Rights-filtered export.
$all = m2ExportBundle($db, $owner, 'article', false);
$filteredExport = m2ExportBundle($db, $owner, 'article', true);
m2c($all['counts']['exported'] === 1 && $filteredExport['counts']['exported'] === 1, 'own article exported; archived/missing items excluded');
m2c($filteredExport['excluded'] === [], 'own editorial article is cleared');
// Add an externally sourced article and verify filtering, expiry and clearing.
$draftExport = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
$draftExport['library']['articles'][] = m2Article('art-ext', ['source' => 'https://external.example/doc']);
$db->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($draftExport)]);
$filtered2 = m2ExportBundle($db, $owner, 'article', true);
m2c($filtered2['counts']['exported'] === 1 && $filtered2['counts']['excluded'] === 1, 'external source excluded without clearance');
m2SetRights($db, $owner, 'article', 'art-ext', 'cleared', time() + 3600, 'synthetic test clearance');
$filtered3 = m2ExportBundle($db, $owner, 'article', true);
m2c($filtered3['counts']['exported'] === 2, 'cleared external source included');
m2SetRights($db, $owner, 'article', 'art-ext', 'cleared', time() - 10, 'expired synthetic test clearance');
$filtered4 = m2ExportBundle($db, $owner, 'article', true);
m2c($filtered4['counts']['exported'] === 1 && $filtered4['counts']['excluded'] === 1, 'expired clearance excluded');
$filtered4All = m2ExportBundle($db, $owner, 'article', false);
m2c($filtered4All['counts']['exported'] === 2, 'unfiltered export includes uncleared draft');

// -------------------------------------------------------------------------
// REQ-206 — Recycle bin: restore to draft only, referenced purge refused
// -------------------------------------------------------------------------
$revNow = (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn();
$publishedBefore = $db->query('SELECT published FROM library WHERE id=1')->fetchColumn();
$restored = m2RecycleRestore($db, $editor, $binB, $revNow);
m2c($restored['revision'] === $revNow + 1 && $restored['draftOnly'] === true, 'restore returns archived article to draft only');
m2c($db->query('SELECT published FROM library WHERE id=1')->fetchColumn() === $publishedBefore, 'restore does not publish');
$draftRestored = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
m2c(in_array('art-b', array_column($draftRestored['library']['articles'], 'id'), true), 'restored article is back in draft');
m2cReject(fn () => m2RecycleRestore($db, $editor, $binB, (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn()), 'غير متاح');
// Archive a fresh unreferenced article and purge it.
$revBeforeC = (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn();
$archC = m2RecycleArchive($db, $editor, 'article', 'art-ext', 'synthetic archive');
$binC = $archC['binId'];
$binsC = array_values(array_filter(m2RecycleList($db, true), fn ($r) => (int) $r['id'] === $binC))[0];
// art-ext has no references.
m2c($binsC['dependencies'] === [], 'unreferenced archived item has no blockers');
m2cReject(fn () => m2RecyclePurge($db, $owner, $binC), 'تأكيد');
m2cReject(fn () => m2RecyclePurge($db, $editor, $binC, true), 'صلاحيات');
$purged = m2RecyclePurge($db, $owner, $binC, true);
m2c($purged['purged'] === true, 'unreferenced archived item purged by owner with explicit confirmation');
$tomb = $db->prepare("SELECT COUNT(*) FROM m2_recycle_bin WHERE id=? AND status='purged'");
$tomb->execute([$binC]);
m2c((int) $tomb->fetchColumn() === 1, 'purge leaves tombstone row');
m2cReject(fn () => m2RecyclePurge($db, $owner, $binC, true), 'غير مؤرشف');
// Archive a custom library section: editor must be denied by original-type policy; owner succeeds.
$revBeforeSec = (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn();
m2cReject(fn () => m2RecycleArchive($db, $editor, 'library_section', 's-custom123456', 'editor attempt'), 'صلاحيات');
m2cReject(fn () => m2RecycleArchive($db, ['id' => 4, 'role' => 'reviewer', 'username' => 'r', 'disabled' => 0], 'library_section', 's-custom123456', 'reviewer attempt'), 'صلاحيات');
m2c((int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn() === $revBeforeSec, 'unauthorized section archive left draft untouched');
$archSec = m2RecycleArchive($db, $owner, 'library_section', 's-custom123456', 'section archive');
$draftNoSec = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
m2c(!in_array('s-custom123456', array_column($draftNoSec['appearance']['sections'], 'id'), true), 'custom section archived from draft by owner');
m2cReject(fn () => m2RecycleRestore($db, $editor, $archSec['binId'], (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn()), 'صلاحيات');
$restSec = m2RecycleRestore($db, $owner, $archSec['binId'], (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn());
$draftYesSec = json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true);
m2c(in_array('s-custom123456', array_column($draftYesSec['appearance']['sections'], 'id'), true), 'custom section restored to draft by owner');
m2c($db->query('SELECT published FROM library WHERE id=1')->fetchColumn() === $publishedBefore, 'all recycle operations left publication untouched');

echo "M2 core checks passed (REQ-031/075/202/203/206)\n";
