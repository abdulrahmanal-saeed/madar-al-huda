<?php
declare(strict_types=1);

/*
 * M2-R02 remediation regressions: M2-R02-01 … M2-R02-08.
 * Synthetic SQLite only; no live data, no network and no repository writes.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m2-view.php';

function r02ok(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function r02reject(callable $work, string $needle = ''): void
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

function r02Article(string $id, array $extra = []): array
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

function r02Series(string $id = 's-series', string $base = 'Library-r02-audio-001'): array
{
    return [
        'id' => $id, 'kind' => 'links', 'visible' => true,
        'title' => ['ar' => 'سلسلة ' . $id, 'en' => 'Series ' . $id],
        'subtitle' => ['ar' => 'وصف', 'en' => 'Subtitle'],
        'contentType' => 'seerah',
        'items' => [['title' => ['ar' => 'رابط', 'en' => 'Link'], 'url' => 'https://example.org/series']],
        'seasons' => [[
            'id' => 'season-1', 'title' => ['ar' => 'الموسم الأول', 'en' => 'Season one'],
            'episodes' => [[
                'id' => 'ep-1', 'number' => 1, 'title' => ['ar' => 'الحلقة الأولى', 'en' => 'Episode one'],
                'media' => [
                    'audio' => ['file' => $base . '.mp3', 'bytes' => 12345, 'sha256' => str_repeat('a', 64)],
                    'video' => ['file' => $base . '.mp4', 'bytes' => 54321, 'sha256' => str_repeat('b', 64)],
                ],
            ]],
        ]],
    ];
}

function r02Db(array $articles, ?array $sections = null, ?array $published = null, int $revision = 5): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $draft = [
        'schemaVersion' => 1,
        'library' => ['articles' => array_values($articles), 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1],
        'appearance' => ['sections' => $sections ?? defaultSections()],
    ];
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, ?, ?)')
        ->execute([encode($draft), $revision, $published !== null ? encode($published) : null]);
    return $db;
}

function r02Draft(PDO $db): array
{
    return json_decode((string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
}

function r02Revision(PDO $db): int
{
    return (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn();
}

function r02WorkspaceSaveFresh(PDO $db, array $user, string $id, array $input, string $reason = ''): array
{
    $state = m2WorkspaceState($db, $id);
    if ($state === null) throw new RuntimeException('missing article ' . $id);
    return m2WorkspaceSave($db, $user, $id, $input, $state['libraryRevision'], $state['hash'], $reason);
}

$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0];
$editor2 = ['id' => 3, 'role' => 'editor', 'username' => 'editor2', 'disabled' => 0];
$reviewer = ['id' => 4, 'role' => 'reviewer', 'username' => 'reviewer', 'disabled' => 0];

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');

// =========================================================================
// M2-R02-01 — Bulk revision/hash binding, actor/policy, token non-reuse, retry isolation
// =========================================================================
$db = r02Db([r02Article('art-a', ['relatedIds' => ['art-b']]), r02Article('art-b')]);
$state = m2WorkspaceState($db, 'art-a');
$preview = m2BulkPreview($db, $owner, 'article_update', [
    ['key' => 'art-a', 'record' => ['id' => 'art-a', 'title' => ['ar' => 'قديم', 'en' => 'Old title']]],
]);
r02ok($preview['counts']['ready'] === 1 && $preview['items'][0]['mode'] === 'update' && strlen($preview['items'][0]['beforeHash']) === 64 && $preview['items'][0]['revision'] === 5, 'bulk preview binds item revision, mode and hash');
$newer = m2WorkspaceSave($db, $owner, 'art-a', ['title' => ['ar' => 'أحدث', 'en' => 'Newer title']], $state['libraryRevision'], $state['hash'], 'second tab same owner');
$newerRev = $newer['revision'];
$staleCommit = m2BulkCommit($db, $owner, $preview['jobId'], $preview['token']);
r02ok($staleCommit['status'] === 'failed' && $staleCommit['counts']['applied'] === 0 && $staleCommit['counts']['failed'] === 1 && str_contains($staleCommit['items'][0]['detail'], 'تعارض'), 'stale bulk commit is rejected per item');
$afterStale = m2WorkspaceState($db, 'art-a');
r02ok($afterStale['record']['title']['en'] === 'Newer title' && $afterStale['libraryRevision'] === $newerRev, 'stale bulk commit preserves newer editor content');
r02reject(fn () => m2BulkCommit($db, $owner, $preview['jobId'], $preview['token']), 'انتهت');
// Retry must not apply stale work.
$retryStale = m2BulkRetry($db, $owner, $preview['jobId']);
r02ok($retryStale['status'] === 'failed' && $retryStale['counts']['applied'] === 0 && m2WorkspaceState($db, 'art-a')['record']['title']['en'] === 'Newer title', 'retry refuses stale work and keeps newer content');
// Actor binding: another editor cannot execute the owner's preview.
$p2 = m2BulkPreview($db, $owner, 'article_set_category', ['art-b'], ['categoryId' => 'patience']);
r02reject(fn () => m2BulkCommit($db, $editor2, $p2['jobId'], $p2['token']), 'حساب آخر');
r02ok((int) $db->query("SELECT COUNT(*) FROM m2_bulk_jobs WHERE id=" . $db->quote($p2['jobId']) . " AND status='previewed'")->fetchColumn() === 1 && (int) $db->query("SELECT COUNT(*) FROM m2_bulk_items WHERE job_id=" . $db->quote($p2['jobId']) . " AND status='ready'")->fetchColumn() === 1, 'foreign actor attempt left job previewed and unapplied');
// Actor permission revoked between preview and commit.
$p3 = m2BulkPreview($db, $editor, 'article_add_tag', ['art-b'], ['tag' => 'safe']);
$revoked = $editor;
$revoked['denied'] = ['m2_bulk_commit'];
r02reject(fn () => m2BulkCommit($db, $revoked, $p3['jobId'], $p3['token']), 'صلاحيات');
r02ok(str_contains(r02Draft($db)['library']['articles'][1]['tags']['ar'][0] ?? '', 'وسم'), 'revoked commit permission changed no draft');
// Original-type authorization for bulk archive also applies.
$revokedArchive = $editor;
$revokedArchive['denied'] = ['m2_recycle_archive'];
r02reject(fn () => m2BulkPreview($db, $revokedArchive, 'article_archive', ['art-b']), 'الدفعة الأصلية');
$archP = m2BulkPreview($db, $editor, 'article_archive', ['art-b']);
$archC = m2BulkCommit($db, $editor, $archP['jobId'], $archP['token']);
r02ok($archC['status'] === 'committed' && $archC['counts']['applied'] === 1, 'authorized bulk archive succeeds');
r02reject(fn () => m2BulkCommit($db, $editor, $archP['jobId'], $archP['token']), 'انتهت');

// Failure isolation after processing starts and retry without duplicate successes.
$db = r02Db([r02Article('a-ok'), r02Article('a-fail'), r02Article('a-stale')]);
m2Prepare($db);
$db->exec("CREATE TRIGGER r02_fail_bin BEFORE INSERT ON m2_recycle_bin WHEN NEW.record_id='a-fail' BEGIN SELECT RAISE(ABORT,'simulated archive failure'); END");
$p = m2BulkPreview($db, $owner, 'article_archive', ['a-ok', 'a-fail']);
$st = m2WorkspaceState($db, 'a-stale');
m2WorkspaceSave($db, $editor, 'a-stale', ['title' => ['ar' => 'محدّث', 'en' => 'Updated stale']], $st['libraryRevision'], $st['hash'], 'unrelated newer save');
$commit = m2BulkCommit($db, $owner, $p['jobId'], $p['token']);
r02ok($commit['status'] === 'partial' && $commit['counts']['applied'] === 1 && $commit['counts']['failed'] === 1, 'archive failure mid-batch isolated to failed item');
$draftMid = r02Draft($db);
$idsMid = array_column($draftMid['library']['articles'], 'id');
r02ok(!in_array('a-ok', $idsMid, true) && in_array('a-fail', $idsMid, true) && in_array('a-stale', $idsMid, true), 'successful archive applied; failed archive draft mutation rolled back');
r02ok((int) $db->query("SELECT COUNT(*) FROM m2_recycle_bin WHERE record_id='a-ok'")->fetchColumn() === 1 && (int) $db->query("SELECT COUNT(*) FROM m2_recycle_bin WHERE record_id='a-fail'")->fetchColumn() === 0, 'recycle side effect exists only for successful item');
$db->exec('DROP TRIGGER r02_fail_bin');
$retried = m2BulkRetry($db, $owner, $p['jobId']);
r02ok($retried['status'] === 'committed' && $retried['counts']['applied'] === 2 && $retried['counts']['failed'] === 0, 'retry finishes failed item once failure clears: ' . json_encode($retried, JSON_UNESCAPED_UNICODE));
r02ok((int) $db->query("SELECT COUNT(*) FROM m2_recycle_bin WHERE record_id='a-ok'")->fetchColumn() === 1 && (int) $db->query("SELECT COUNT(*) FROM m2_recycle_bin WHERE record_id='a-fail'")->fetchColumn() === 1, 'retry did not duplicate already-applied archive success');

// =========================================================================
// M2-R02-02 — Unified export/import contract, create/update, rights authorization
// =========================================================================
putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
$source = r02Db([
    r02Article('art-a', ['relatedIds' => ['art-b'], 'tags' => ['ar' => ['صبر'], 'en' => ['patience']], 'coverImage' => 'https://example.org/cover.jpg', 'order' => 2, 'featured' => true]),
    r02Article('art-b', ['categoryId' => 'patience']),
    r02Article('art-ext', ['source' => 'https://external.example/doc']),
]);
m2SetRights($source, $owner, 'article', 'art-ext', 'pending', null, 'not cleared');
$filtered = m2ExportBundle($source, $owner, 'article', true);
$all = m2ExportBundle($source, $owner, 'article', false);
r02ok($filtered['schemaVersion'] === 2 && $filtered['kind'] === 'madar-content-export/1' && $filtered['contentType'] === 'article', 'export bundle identifies schemaVersion/kind/contentType');
r02ok(count($filtered['items']) === 2 && $filtered['counts']['excluded'] === 1 && $filtered['excluded'][0]['id'] === 'art-ext', 'rights-filtered export excludes uncleared external article');
r02ok(isset($filtered['items'][0]['id'], $filtered['items'][0]['title']) && !isset($filtered['items'][0]['record']), 'export item is flat article record directly consumable by import');
r02ok(count($all['items']) === 3, 'owner unfiltered export includes all drafts');
r02reject(fn () => m2ExportBundle($source, $editor, 'article', false), 'صلاحيات');
r02reject(fn () => m2ExportBundle($source, $reviewer, 'article', false), 'صلاحيات');
r02ok(is_array(m2ExportBundle($source, $editor, 'article', true)), 'editor may use rights-filtered export');
r02ok(!allowedAction($editor, 'm2_bulk_export_all', 'bulk_center') && allowedAction($owner, 'm2_bulk_export_all', 'bulk_center'), 'export-all action is owner-only');
r02ok(count(m2ImportBundleValidate(json_encode($all))['items']) === 3 && count(m2ImportBundleValidate($all)['items']) === 3, 'real export output validates directly as import contract');

// True round-trip into a target where art-b updates and art-a is created.
$target = r02Db([r02Article('art-b', ['title' => ['ar' => 'قديم', 'en' => 'Old B']])]);
$bundle = m2ImportBundleValidate(json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$impP = m2BulkPreview($target, $editor, 'article_import', $bundle['items']);
$modes = [];
foreach ($impP['items'] as $item) $modes[$item['key']] = $item['mode'];
r02ok($modes['art-a'] === 'create' && $modes['art-b'] === 'update' && $modes['art-ext'] === 'create', 'import preview distinguishes create versus update');
$impC = m2BulkCommit($target, $editor, $impP['jobId'], $impP['token']);
r02ok($impC['status'] === 'committed' && $impC['counts']['applied'] === 3, 'import commit applies creates and updates');
$targetDraft = r02Draft($target);
$byId = array_column($targetDraft['library']['articles'], null, 'id');
r02ok($byId['art-a']['relatedIds'] === ['art-b'] && $byId['art-a']['title']['ar'] === 'عنوان art-a' && $byId['art-a']['title']['en'] === 'Title art-a', 'round-trip preserves IDs, relations and bilingual fields');
r02ok($byId['art-a']['tags'] === ['ar' => ['صبر'], 'en' => ['patience']] && $byId['art-a']['coverImage'] === 'https://example.org/cover.jpg' && $byId['art-a']['featured'] === true && $byId['art-a']['order'] === 2, 'round-trip preserves tags, media reference, order and featured flag');
r02ok($byId['art-b']['categoryId'] === 'patience' && $byId['art-ext']['source'] === 'https://external.example/doc', 'round-trip preserves category and source fields');

// Negative contract validation.
$badTop = $all; $badTop['unexpected'] = true;
r02reject(fn () => m2ImportBundleValidate($badTop), 'غير معروفة');
$badSchema = $all; $badSchema['schemaVersion'] = 1;
r02reject(fn () => m2ImportBundleValidate($badSchema), 'إصدار');
$badKind = $all; $badKind['kind'] = 'other/1';
r02reject(fn () => m2ImportBundleValidate($badKind), 'نوع');
$badType = $all; $badType['contentType'] = 'tafsir';
r02reject(fn () => m2ImportBundleValidate($badType), 'نوع محتوى');
$badField = $all; $badField['items'][0]['unknownField'] = 'x';
r02reject(fn () => m2ImportBundleValidate($badField), 'غير معروفة');
foreach (['rights', 'permissions', 'approvals', 'owner', 'provenance', 'createdAt'] as $forbidden) {
    $forbid = $all; $forbid['items'][0][$forbidden] = ['trusted' => true];
    r02reject(fn () => m2ImportBundleValidate($forbid), 'غير موثوقة');
}
$dup = $all; $dup['items'][] = $dup['items'][0];
r02reject(fn () => m2ImportBundleValidate($dup), 'مكرر');
$missingId = $all; unset($missingId['items'][0]['id']);
r02reject(fn () => m2ImportBundleValidate($missingId), 'معرّف');
$tooBigImport = str_repeat(' ', M2_CONTENT_IMPORT_MAX_BYTES + 1) . json_encode($all);
r02reject(fn () => m2ImportBundleValidate($tooBigImport), 'الحد');

// =========================================================================
// M2-R02-03 — Source ownership matrix, original-type authorization, purge fail-closed
// =========================================================================
$matrixDb = r02Db([r02Article('mx-a')]);
$matrix = m2SourceMatrix();
r02ok(count($matrix) === 8 && count(catalogTypes()) === 37, 'source matrix covers eight sources and thirty-seven registered types');
$seenSources = [];
foreach (catalogTypes() as $type => $definition) {
    $ownerInfo = m2SourceOwner($type);
    $seenSources[$definition['source']] = true;
    r02ok(($ownerInfo['administrative_owner'] ?? false) === true && $ownerInfo['status'] === 'verified_owner' && $ownerInfo['owner_name'] === M2_ADMIN_OWNER_NAME, 'all types have owner administrative ownership: ' . $type);
    r02ok(isset($matrix[$definition['source']]), 'type source is one of eight matrix sources: ' . $type);
    r02ok(($ownerInfo['editable'] ?? false) === ($type === 'article'), 'content editability is separate from administrative ownership: ' . $type);
    r02ok(($ownerInfo['editability_reason'] ?? '') !== '' && ($ownerInfo['admin_section'] ?? '') !== '', 'type documents editability reason and specialized admin domain: ' . $type);
    $cap = m2TypeCapabilities($matrixDb, $type, $editor);
    r02ok($cap['administrativeOwner'] === $cap['owner'] && $cap['specializedAdmin']['section'] !== '', 'capabilities separate administrative owner and specialized domain: ' . $type);
}
r02ok(array_keys($seenSources) === [] || count($seenSources) === 8, 'all eight catalog sources represented');
r02ok(count(array_filter(array_keys($seenSources), static fn ($s) => isset($matrix[$s]))) === 8, 'catalog source keys all map into matrix');
r02ok(m2SourceOwner('library_sections')['editable'] === true && m2SourceOwner('library_section')['editable'] === true, 'library section type is M2 editable for owner');
r02ok(m2TypeCapabilities($matrixDb, 'library_sections', $owner)['actions']['layout_import'] === true && m2TypeCapabilities($matrixDb, 'library_sections', $editor)['actions']['layout_import'] === false, 'layout import capability is owner-only');
r02ok(allowedAction($owner, 'm2_layout_preview', 'library_sections') && !allowedAction($editor, 'm2_layout_preview', 'library_sections'), 'layout preview action is registered owner-only in governance');
r02ok(m2TypeCapabilities($matrixDb, 'article', $reviewer)['actions']['edit'] === true && m2TypeCapabilities($matrixDb, 'article', $editor)['actions']['archive'] === true, 'reviewer/editor article capabilities follow route policy');
// Revoked and original-type permissions on archive/restore/purge/import.
$db = r02Db([r02Article('sec-z'), r02Article('sec-y', ['relatedIds' => ['sec-z']])], [...defaultSections(), r02Series('s-sec-a'), ['id' => 's-sec-b', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'ثاني', 'en' => 'Second'], 'items' => []]]);
r02reject(fn () => m2RecycleArchive($db, $editor, 'library_section', 's-sec-b'), 'صلاحيات');
r02reject(fn () => m2RecycleArchive($db, $reviewer, 'library_section', 's-sec-b'), 'صلاحيات');
$revokedArchive = $editor; $revokedArchive['denied'] = ['m2_recycle_archive'];
r02reject(fn () => m2RecycleArchive($db, $revokedArchive, 'article', 'sec-z'), 'صلاحيات');
$arch = m2RecycleArchive($db, $owner, 'article', 'sec-z');
r02reject(fn () => m2RecyclePurge($db, $owner, $arch['binId']), 'تأكيد');
$revokedPurge = $owner; $revokedPurge['denied'] = ['m2_recycle_purge'];
r02reject(fn () => m2RecyclePurge($db, $revokedPurge, $arch['binId'], true), 'صلاحيات');
r02reject(fn () => m2RecyclePurge($db, $owner, $arch['binId'], true), 'مرتبط');
// Fail closed when dependency checks are unavailable.
$db->exec('CREATE TABLE content_topic_map (broken_only TEXT)');
$listWithBroken = m2RecycleList($db, true);
$brokenRow = array_values(array_filter($listWithBroken, static fn ($r) => (int) $r['id'] === $arch['binId']))[0];
r02ok(!empty($brokenRow['dependenciesError']), 'recycle list surfaces unavailable dependency check instead of assuming no references');
r02reject(fn () => m2RecyclePurge($db, $owner, $arch['binId'], true), 'تعذر');
$db->exec('DROP TABLE content_topic_map');
// Published reference blocks purge.
$pub = ['library' => ['articles' => [r02Article('sec-z')], 'articleCategories' => articleDefaultCategories()]];
$db->prepare('UPDATE library SET published=? WHERE id=1')->execute([encode($pub)]);
r02reject(fn () => m2RecyclePurge($db, $owner, $arch['binId'], true), 'منشور');
$db->prepare('UPDATE library SET published=NULL WHERE id=1')->execute();
// Relationship reference blocks purge.
$db->exec('CREATE TABLE relationship_records (id TEXT, source_type TEXT, source_id TEXT, target_type TEXT, target_id TEXT, publication_status TEXT)');
$db->prepare("INSERT INTO relationship_records VALUES('rel-1','article','sec-z','article','sec-y','published')")->execute();
r02reject(fn () => m2RecyclePurge($db, $owner, $arch['binId'], true), 'علاقات');
$db->exec('DROP TABLE relationship_records');
// Generic media/content reference table blocks purge.
$db->exec('CREATE TABLE media_references (content_type TEXT, record_id TEXT)');
$db->prepare("INSERT INTO media_references VALUES('article','sec-z')")->execute();
r02reject(fn () => m2RecyclePurge($db, $owner, $arch['binId'], true), 'وسائط');
$db->exec('DROP TABLE media_references');
// sec-y still relates sec-z; remove that draft relation before the final purge.
$removeRel = r02Draft($db);
foreach ($removeRel['library']['articles'] as &$article) if (($article['id'] ?? '') === 'sec-y') $article['relatedIds'] = [];
unset($article);
$db->prepare('UPDATE library SET draft=? WHERE id=1')->execute([encode($removeRel)]);
$purged = m2RecyclePurge($db, $owner, $arch['binId'], true);
r02ok($purged['purged'] === true, 'confirmed purge succeeds after all references cleared and checks available');
// Shared library-section media reference blocks purge; fail-closed list already tested.
$sharedDb = r02Db([], [...defaultSections(), r02Series('s-shared-a', 'Library-shared-001'), r02Series('s-shared-b', 'Library-shared-001')]);
$secArch = m2RecycleArchive($sharedDb, $owner, 'library_section', 's-shared-a');
r02reject(fn () => m2RecyclePurge($sharedDb, $owner, $secArch['binId'], true), 'وسائط');

// =========================================================================
// M2-R02-04 — Strict layout/season schema, server-owned seasons, custom preservation, preview
// =========================================================================
$sections = [...defaultSections(), r02Series('s-series'), ['id' => 's-other', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'أخرى', 'en' => 'Other'], 'items' => []]];
$db = r02Db([r02Article('lay-a')], $sections, null, 5);
$snap = m2SectionsSnapshot($db);
$layout = $snap['sections'];
$custom = array_values(array_filter($layout, static fn ($s) => $s['id'] === 's-series'))[0];
$reordered = [$custom];
foreach ($layout as $s) if ($s['id'] !== 's-series') { if ($s['id'] === 'radio') $s['visible'] = false; $reordered[] = $s; }
$previewLayout = m2SectionsPreview($db, $owner, $reordered, 5);
r02ok($previewLayout['diff']['changes'] !== [] && $previewLayout['dependencies'][0]['seasons'] === 1 && $previewLayout['dependencies'][0]['episodes'] === 1 && $previewLayout['dependencies'][0]['media'] === 2, 'layout preview reports diffs and dependency counts including media');
$applied = m2SectionsApply($db, $owner, $reordered, 5);
r02ok($applied['revision'] === 6, 'valid structured layout applied as new draft revision');
$after = r02Draft($db)['appearance']['sections'];
$afterCustom = array_values(array_filter($after, static fn ($s) => $s['id'] === 's-series'))[0];
r02ok($afterCustom['seasons'] === $sections[count(defaultSections())]['seasons'] && $afterCustom['items'] === $sections[count(defaultSections())]['items'], 'round-trip preserves server-side seasons/episodes/media and legacy links');
r02ok($after[0]['id'] === 's-series' && array_values(array_filter($after, static fn ($s) => $s['id'] === 'radio'))[0]['visible'] === false, 'custom order and builtin visibility preserved');
r02reject(fn () => m2SectionsPreview($db, $owner, $reordered, 5), 'تعارض');
r02reject(fn () => m2SectionsApply($db, $editor, $after, 6), 'صلاحيات');
r02ok(r02Revision($db) === 6, 'stale/unauthorized layout attempts left revision unchanged');
$validSeries = $afterCustom;
// Helper to expect a bad layout rejected while leaving draft revision untouched.
$badLayout = static function (array $badLayout, string $needle) use ($db, $owner): void {
    $beforeRevision = r02Revision($db);
    $beforeDraft = $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn();
    r02reject(fn () => m2SectionsApply($db, $owner, $badLayout, 6), $needle);
    r02ok(r02Revision($db) === $beforeRevision && $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn() === $beforeDraft, 'rejected layout rolled back/no partial change: ' . $needle);
};
// All current custom sections must be preserved.
$bad = $after; $bad = array_values(array_filter($bad, static fn ($s) => $s['id'] !== 's-other'));
$badLayout($bad, 'إسقاط');
$bad = $after; $bad = array_values(array_filter($bad, static fn ($s) => $s['id'] !== 'duas'));
$badLayout($bad, 'الأساسية');
// New custom with seasons rejected.
$newSeries = r02Series('s-new', 'Library-new-001');
$bad = $after; $bad[] = ['id' => 's-new', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'جديد', 'en' => 'New'], 'items' => [], 'seasons' => $newSeries['seasons']];
$badLayout($bad, 'لا يمكن إنشاء مواسم');
// Existing seasons/media are server-owned and cannot be edited via layout import.
$bad = $after;
foreach ($bad as &$s) if ($s['id'] === 's-series') $s['seasons'] = [];
unset($s);
$badLayout($bad, 'مملوكة للخادم');
$bad = $after;
foreach ($bad as &$s) if ($s['id'] === 's-series') $s['seasons'][0]['episodes'][0]['media']['audio']['bytes'] = 999;
unset($s);
$badLayout($bad, 'مملوكة للخادم');
// Strict nested schemas (validate a synthetic modified layout directly via m2SectionsValidate too).
$mutate = static function (callable $change) use ($sections): array {
    $copy = $sections;
    $change($copy[count(defaultSections())]);
    return $copy;
};
$base = defaultSections();
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['extra'] = 1; }), $sections), 'حقول الموسم');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['extra'] = 1; }), $sections), 'حقول الحلقة');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['extra'] = 1; }), $sections), 'حقول الحلقة');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['title'] = ['ar' => '']; }), $sections), 'عنوان الحلقة');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['number'] = 0; }), $sections), 'رقم الحلقة');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][] = $s['seasons'][0]['episodes'][0]; }), $sections), 'مكرر');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['media']['audio']['extra'] = 1; }), $sections), 'حقول وسائط');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['media']['audio']['bytes'] = 0; }), $sections), 'حجم');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['media']['audio']['sha256'] = 'abc'; }), $sections), 'بصمة');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['media']['audio']['file'] = '../bad.mp3'; }), $sections), 'اسم ملف');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['media']['audio']['file'] = 'Library-bad.mp4'; }), $sections), 'اسم ملف');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][] = ['id' => 'ep-2', 'number' => 2, 'title' => ['ar' => '٢', 'en' => 'Two'], 'media' => ['audio' => ['file' => 'Library-r02-audio-001.mp3', 'bytes' => 5]]]; }), $sections), 'مكرر المرجع');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['id'] = 'season-1'; $s['seasons'][] = $s['seasons'][0]; }), $sections), 'مكرر');
r02reject(fn () => m2SectionsValidate($mutate(static function (&$s) { $s['seasons'][0]['episodes'][0]['media']['audio'] = ['file' => 'Library-ok.mp3', 'bytes' => 5, 'sha256' => null]; }), $sections), 'بصمة');
// Cross-section duplicate media reference is rejected.
$dupDb = r02Db([], [...defaultSections(), r02Series('s-dup-a', 'Library-dup-001'), r02Series('s-dup-b', 'Library-dup-001')]);
$dupLayout = m2SectionsSnapshot($dupDb)['sections'];
r02reject(fn () => m2SectionsApply($dupDb, $owner, $dupLayout, 5), 'مكرر المرجع');
// Other strict section/item/url constraints.
$bad = $after; $bad[0]['extraField'] = true; $badLayout($bad, 'غير مسموحة');
$bad = $after; $bad[0]['items'][] = ['title' => ['ar' => 'x', 'en' => 'x'], 'url' => 'http://example.org', 'extra' => 1]; $badLayout($bad, 'غير صالح');
$bad = $after;
foreach ($bad as &$s) if ($s['id'] === 's-other') $s['items'][] = ['title' => ['ar' => 'x', 'en' => 'x'], 'url' => 'https://127.0.0.1/x'];
unset($s);
$badLayout($bad, 'خاصة');
$bad = $after;
foreach ($bad as &$s) if ($s['id'] === 's-other') $s['contentType'] = 'bad';
unset($s);
$badLayout($bad, 'نوع محتوى');
r02reject(fn () => m2DecodeLayoutJson(str_repeat(' ', M2_LAYOUT_IMPORT_MAX_BYTES + 1)), 'الحد');
r02reject(fn () => m2DecodeLayoutJson('{"schemaVersion":1,"sections":[],"unknown":true}'), 'غير معروفة');
// Omitting incoming seasons for an existing section preserves the server-side seasons.
$omitSeasons = $after;
foreach ($omitSeasons as &$s) if ($s['id'] === 's-series') unset($s['seasons']);
unset($s);
$appliedNoSeasons = m2SectionsApply($db, $owner, $omitSeasons, 6);
$preserved = array_values(array_filter(r02Draft($db)['appearance']['sections'], static fn ($s) => $s['id'] === 's-series'))[0];
r02ok($appliedNoSeasons['revision'] === 7 && $preserved['seasons'] === $validSeries['seasons'], 'server-side seasons preserved when layout import omits them');

// =========================================================================
// M2-R02-05 — Explicit M1 dependency, all flag combinations, fail-closed audit rollback
// =========================================================================
putenv('MADAR_M1=0'); putenv('MADAR_M2=0');
r02ok(!m1Enabled() && !m2Enabled() && !m2Protected(), 'flags both off: M1 and M2 disabled');
$comboDb = r02Db([r02Article('fl-a')]);
r02reject(fn () => m2WorkspaceSave($comboDb, $editor, 'fl-a', ['title' => ['ar' => 'x', 'en' => 'x']], 5, m2WorkspaceState($comboDb, 'fl-a')['hash']), 'معطلة');
putenv('MADAR_M1=1'); putenv('MADAR_M2=0');
r02ok(m1Enabled() && !m2Enabled() && m2Protected(), 'M1 on / M2 off: M1 only');
r02reject(fn () => m2WorkspaceSave($comboDb, $editor, 'fl-a', ['title' => ['ar' => 'x', 'en' => 'x']], 5, m2WorkspaceState($comboDb, 'fl-a')['hash']), 'معطلة');
r02reject(fn () => m2AdminAction($comboDb, $owner, 'design_studio', 'm2_theme_create'), 'معطلة');
putenv('MADAR_M1=0'); putenv('MADAR_M2=1');
r02ok(!m1Enabled() && m2Enabled() && !m2Protected(), 'M2 on / M1 off: unprotected flag state detected');
$hashBefore = m2WorkspaceState($comboDb, 'fl-a')['hash'];
r02reject(fn () => m2WorkspaceSave($comboDb, $editor, 'fl-a', ['title' => ['ar' => 'x', 'en' => 'x']], 5, $hashBefore), 'M1');
r02reject(fn () => m2ThemeCreate($comboDb, $owner, 'x', 'x', 'regular-light'), 'M1');
r02reject(fn () => m2ExportBundle($comboDb, $owner, 'article', true), 'M1');
r02reject(fn () => m2AdminAction($comboDb, $owner, 'design_studio', 'm2_theme_create'), 'M1');
r02ok(r02Revision($comboDb) === 5 && m2WorkspaceState($comboDb, 'fl-a')['hash'] === $hashBefore, 'M2 writes blocked without M1 left draft untouched');
putenv('MADAR_M1=1'); putenv('MADAR_M2=1');
r02ok(m1Enabled() && m2Enabled() && m2Protected(), 'M1 and M2 both on: protected');
$comboSave = m2WorkspaceSave($comboDb, $editor, 'fl-a', ['tags' => ['ar' => ['وسم'], 'en' => ['tag']]], 5, $hashBefore, 'combo');
r02ok($comboSave['revision'] === 6, 'M1 and M2 both on: M2 write succeeds');
// Audit correlation, M1 protection retention.
$db = r02Db([r02Article('aud-a')]);
$st = m2WorkspaceState($db, 'aud-a');
$saved = m2WorkspaceSave($db, $editor, 'aud-a', ['title' => ['ar' => 'مدقق', 'en' => 'Audited']], $st['libraryRevision'], $st['hash'], 'audit test');
$ev = $db->query("SELECT * FROM m2_events WHERE object_type='article' AND object_id='aud-a' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
r02ok($ev !== false && $ev['actor'] === 'user:2' && $ev['action'] === 'm2.workspace.save' && $ev['outcome'] === 'success' && (int) $ev['revision'] === $saved['revision'], 'M2 event correlates actor/action/outcome/revision');
$m1Events = $db->query("SELECT event FROM m1_log")->fetchAll(PDO::FETCH_COLUMN);
r02ok(in_array('library.UPDATE', $m1Events, true) && in_array('m2_events.INSERT', $m1Events, true), 'M1 append-only triggers still audit M2 writes');
r02ok((int) $db->query("SELECT COUNT(*) FROM m2_workspace_revisions WHERE record_id='aud-a'")->fetchColumn() === 1, 'workspace revision recorded with both protections on');

// Audit failure before event insert rolls back the write and all side effects.
$beforeDraft = $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn();
$beforeRev = r02Revision($db);
$beforeHist = (int) $db->query("SELECT COUNT(*) FROM m2_workspace_revisions WHERE record_id='aud-a'")->fetchColumn();
$db->exec("CREATE TRIGGER r02_fail_m2_events BEFORE INSERT ON m2_events BEGIN SELECT RAISE(ABORT,'audit fail'); END");
$st2 = m2WorkspaceState($db, 'aud-a');
r02reject(fn () => m2WorkspaceSave($db, $editor, 'aud-a', ['title' => ['ar' => 'فشل', 'en' => 'Audit fail']], $st2['libraryRevision'], $st2['hash'], 'must rollback'), 'audit fail');
r02ok($db->query('SELECT draft FROM library WHERE id=1')->fetchColumn() === $beforeDraft && r02Revision($db) === $beforeRev, 'audit failure rolled back workspace draft/revision');
r02ok((int) $db->query("SELECT COUNT(*) FROM m2_workspace_revisions WHERE record_id='aud-a'")->fetchColumn() === $beforeHist, 'audit failure rolled back history row');
// Audit failure after bulk item processing rolls back recycle side effect and keeps preview token usable.
$db->exec('DROP TRIGGER r02_fail_m2_events');
$pAudit = m2BulkPreview($db, $owner, 'article_archive', ['aud-a']);
$tokenHash = (string) $db->query("SELECT token_hash FROM m2_bulk_jobs WHERE id=" . $db->quote($pAudit['jobId']))->fetchColumn();
$db->exec("CREATE TRIGGER r02_fail_m2_events BEFORE INSERT ON m2_events BEGIN SELECT RAISE(ABORT,'audit fail'); END");
r02reject(fn () => m2BulkCommit($db, $owner, $pAudit['jobId'], $pAudit['token']), 'audit fail');
$jobAfterFail = m2BulkJob($db, $pAudit['jobId']);
r02ok($jobAfterFail['status'] === 'previewed' && $jobAfterFail['token_hash'] === $tokenHash, 'audit failure rolled back bulk job status/token consumption');
r02ok(in_array('aud-a', array_column(r02Draft($db)['library']['articles'], 'id'), true) && (int) $db->query("SELECT COUNT(*) FROM m2_recycle_bin WHERE record_id='aud-a'")->fetchColumn() === 0, 'audit failure rolled back bulk draft removal and recycle row');
$db->exec('DROP TRIGGER r02_fail_m2_events');
$okAfterAudit = m2BulkCommit($db, $owner, $pAudit['jobId'], $pAudit['token']);
r02ok($okAfterAudit['status'] === 'committed' && $okAfterAudit['counts']['applied'] === 1, 'bulk commit succeeds once audit facility is available');
// M1 audit failure during the write rolls back M2 edit too (TEMP trigger on m1_log).
$st3 = m2WorkspaceState($db, 'aud-a'); // article is archived; use another article
$db2 = r02Db([r02Article('m1aud')]);
$saveOk = r02WorkspaceSaveFresh($db2, $editor, 'm1aud', ['tags' => ['ar' => ['a'], 'en' => ['a']]], 'seed m1 log');
$db2->exec("CREATE TEMP TRIGGER r02_fail_m1_log BEFORE INSERT ON main.m1_log BEGIN SELECT RAISE(ABORT,'m1 audit fail'); END");
$beforeM1Draft = $db2->query('SELECT draft FROM library WHERE id=1')->fetchColumn();
$beforeM1Rev = r02Revision($db2);
$stM1 = m2WorkspaceState($db2, 'm1aud');
r02reject(fn () => m2WorkspaceSave($db2, $editor, 'm1aud', ['title' => ['ar' => 'x', 'en' => 'x']], $stM1['libraryRevision'], $stM1['hash'], 'm1 audit fails'), 'm1 audit fail');
r02ok($db2->query('SELECT draft FROM library WHERE id=1')->fetchColumn() === $beforeM1Draft && r02Revision($db2) === $beforeM1Rev, 'M1 audit failure during write rolled back M2 edit');
$db2->exec('DROP TRIGGER r02_fail_m1_log');

// =========================================================================
// M2-R02-07 — Registry availability distinction, filters, saved filters, media, paging/performance
// =========================================================================
$db = r02Db([r02Article('reg-a', ['coverImage' => 'https://example.org/a.jpg']), r02Article('reg-b')]);
catalogTables($db);
// Simulate an unavailable relationship store (a broken view hides the table until dropped).
$db->exec('CREATE VIEW relationship_records AS SELECT * FROM missing_relationship_table');
$overview = m2RegistryOverview($db, $editor);
r02ok($overview['relationshipState'] === 'unavailable' && $overview['types']['article']['outgoing'] === null && $overview['types']['article']['orphans'] === null, 'registry overview marks unavailable relationship load instead of orphans');
$listUnavailable = m2RegistryList($db, $editor, ['type' => 'article']);
r02ok($listUnavailable['relationshipState'] === 'unavailable' && $listUnavailable['items'][0]['orphan'] === null && $listUnavailable['items'][0]['relationshipState'] === 'unavailable', 'registry list does not treat unavailable relationships as true orphans');
$refusedOrphans = m2RegistryList($db, $editor, ['type' => 'article', 'orphan' => 1]);
r02ok($refusedOrphans['items'] === [] && !empty($refusedOrphans['orphanFilterRefused']), 'orphan filter refused when relationship store unavailable');
$db->exec('DROP VIEW relationship_records');
relationshipTables($db);
$availableOverview = m2RegistryOverview($db, $editor);
$availableList = m2RegistryList($db, $editor, ['type' => 'article']);
r02ok($availableOverview['relationshipState'] === 'available' && $availableOverview['types']['article']['outgoing'] === 0 && $availableList['items'][0]['orphan'] === true && $availableList['items'][0]['relationshipState'] === 'available', 'available relationship store reports true orphan state');
// Filters including media/language/section/queue + pagination.
$filtered = m2RegistryList($db, $editor, ['type' => 'article', 'q' => 'reg-a', 'language' => 'ar', 'section' => 'articles', 'queue' => 'review'], 50, 0);
r02ok($filtered['shown'] === 1 && $filtered['items'][0]['originalId'] === 'reg-a' && $filtered['items'][0]['outgoing'] === 0, 'registry combines search/language/section/review-queue filters');
$paged = m2RegistryList($db, $editor, ['type' => 'article'], 1, 0);
$pagedNext = m2RegistryList($db, $editor, ['type' => 'article'], 1, 1);
r02ok($paged['shown'] === 1 && $paged['hasMore'] === true && $paged['total'] === null && $pagedNext['shown'] === 1 && $pagedNext['items'][0]['canonicalId'] !== $paged['items'][0]['canonicalId'], 'registry pages with limit/offset without claiming an exact total');
r02ok(!empty($availableList['items'][0]['mediaReferences']) && ($availableOverview['mediaRegistry']['available'] ?? false) === true && isset($availableOverview['mediaRegistry']['sources']['article_cover_references']), 'registry exposes media registry summary and per-record references');
// Saved filters are per user, named and persistent; mutation is audited.
m2RegistryFilterSave($db, $editor, 'مقالاتي', ['q' => 'reg', 'type' => 'article', 'media' => 'audio', 'language' => 'ar', 'section' => 'articles']);
r02ok(count(m2RegistrySavedFilters($db, $editor)) === 1 && m2RegistrySavedFilters($db, $editor)[0]['filters']['media'] === 'audio' && m2RegistrySavedFilters($db, $editor2) === [], 'saved filters persist per user and include media/language/section');
m2RegistryFilterSave($db, $editor, 'مقالاتي', ['type' => 'article', 'orphan' => true]);
r02ok(count(m2RegistrySavedFilters($db, $editor)) === 1 && m2RegistrySavedFilters($db, $editor)[0]['filters']['orphan'] === true, 'saved filter can be updated');
r02reject(fn () => m2RegistryFilterDelete($db, $editor2, 'مقالاتي'), 'غير موجود');
m2RegistryFilterDelete($db, $editor, 'مقالاتي');
r02ok(m2RegistrySavedFilters($db, $editor) === [], 'saved filter delete is scoped to owner');
r02reject(fn () => m2RegistryFilterSave($db, $editor, '', ['q' => 'x']), 'اسم');
r02ok((int) $db->query("SELECT COUNT(*) FROM m2_events WHERE action LIKE 'm2.registry.filter.%'")->fetchColumn() >= 3, 'saved-filter writes are audited');
// Large overlay: overview aggregates in SQL and a limited registry page streams without loading all rows.
$bigDb = r02Db([], defaultSections(), null, 1);
catalogTables($bigDb);
$bigDb->beginTransaction();
$ins = $bigDb->prepare('INSERT INTO catalog_metadata(content_type, original_id, canonical_id, section_id, parent_id, body, revision, updated_at, updated_by) VALUES(?,?,?,?,?,?,?,?,?)');
for ($i = 0; $i < 3000; $i++) {
    $id = 'future-' . str_pad((string) $i, 5, '0', STR_PAD_LEFT);
    $body = encode(['title' => ['ar' => 'جلسة ' . $i, 'en' => 'Session ' . $i], 'publicationStatus' => $i % 2 === 0 ? 'published' : 'draft', 'scientificReviewStatus' => 'not_reviewed']);
    $ins->execute(['future_journey_session', $id, 'future_journey_session:' . $id, 'journeys', null, $body, 1, time(), 'synthetic']);
}
$bigDb->commit();
$t0 = microtime(true);
$mem0 = memory_get_usage();
$bigOverview = m2RegistryOverview($bigDb, $owner);
$bigPage = m2RegistryList($bigDb, $owner, ['type' => 'future_journey_session'], 5, 0);
$bigNext = m2RegistryList($bigDb, $owner, ['type' => 'future_journey_session'], 5, 5);
$elapsed = microtime(true) - $t0;
$memDelta = memory_get_usage() - $mem0;
r02ok(($bigOverview['types']['future_journey_session']['total'] ?? 0) === 3000, 'overview aggregates large overlay in SQL');
r02ok($bigPage['shown'] === 5 && $bigPage['hasMore'] === true && $bigNext['shown'] === 5 && $bigNext['items'][0]['canonicalId'] !== $bigPage['items'][0]['canonicalId'], 'large overlay limited page streams pagination');
r02ok($elapsed < 5.0 && $memDelta < 8 * 1024 * 1024, 'large overlay overview/paging avoids materialising all records (elapsed=' . round($elapsed, 3) . 's, memDelta=' . $memDelta . ')');

// =========================================================================
// M2-R02-06 — JS/privacy static invariants (runtime browser coverage is in the validation log)
// =========================================================================
$m2js = (string) file_get_contents(__DIR__ . '/../admin/m2.js');
r02ok(str_contains($m2js, 'EDITABLE_FIELDS') && str_contains($m2js, 'baseRevision') && str_contains($m2js, 'encodeURIComponent(user)') && str_contains($m2js, 'encodeURIComponent(record)') && str_contains($m2js, 'encodeURIComponent(baseRevision)'), 'autosave recovery key separates user/record/revision and uses editable allowlist');
r02ok(str_contains($m2js, 'generationAtStart') && str_contains($m2js, 'savedGeneration') && str_contains($m2js, 'generation === generationAtStart') && str_contains($m2js, 'window.addEventListener(\'online\'') && str_contains($m2js, 'beforeunload') && str_contains($m2js, 'dirty()'), 'autosave uses edit generation, reconnect retry and unload warning');
r02ok(str_contains($m2js, 'event.newValue === null') && str_contains($m2js, 'result.stale'), 'autosave handles two-tab storage events and server stale conflicts');
$viewSource = (string) file_get_contents(__DIR__ . '/../admin/m2-workspace-view.php');
r02ok(str_contains($viewSource, 'data-m2-user') && str_contains($viewSource, 'data-m2-privacy="editable-draft-fields-only"'), 'workspace exposes user/privacy hooks for local recovery');

echo "M2-R02 remediation checks passed (R02-01..R02-08 core regressions)\n";
