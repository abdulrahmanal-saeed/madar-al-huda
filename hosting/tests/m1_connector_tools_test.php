<?php
declare(strict_types=1);
/*
 * The restricted connector (M1): which write tools it offers, that a tool nobody reviewed stays hidden, and that the
 * offered ones prepare drafts only. In-memory SQLite and synthetic content.
 */
require __DIR__ . '/hadith_support.php';
foreach (['account', 'governance', 'manage', 'appearance', 'm1-publish-specs'] as $name) require_once __DIR__ . '/../admin/' . $name . '.php';

function ct(bool $ok, string $what): void { if (!$ok) throw new RuntimeException('FAILED: ' . $what); }
function ctNo(callable $work, string $contains, string $what): void
{
    try { $work(); } catch (AgentError $e) { ct(str_contains($e->getMessage(), $contains), $what . ' — wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED, not refused: ' . $what);
}

// 1. The table is complete: every write tool of the connector is either offered or withheld, by name, and never both.
putenv('MADAR_M1=0');
$all = array_column(array_merge(agentTools('chat'), agentTools('dashboard')), null, 'name');
$writes = array_keys(array_filter($all, static fn (array $t): bool => ($t['annotations']['readOnlyHint'] ?? false) !== true));
$known = array_merge(M1_AGENT_WRITES, array_keys(M1_AGENT_WITHHELD));
ct(count($known) === count(array_unique($known)), 'no tool is listed twice');
sort($writes); sort($known);
ct($writes === $known, 'every write tool has a decision; without one: ' . implode(', ', array_diff($writes, $known)) . ' / no such tool: ' . implode(', ', array_diff($known, $writes)));

putenv('MADAR_M1=1');
$offered = array_column(agentTools('chat'), 'name');
ct(array_diff(M1_AGENT_WRITES, array_column(agentTools('dashboard'), 'name')) === [], 'every reviewed tool is offered');
foreach (['publish', 'delete_item', 'relationships_commit_archive', 'relationships_commit_rollback', 'academy_ai_run', 'approve', 'agent_publish_approve'] as $name) {
    ct(!in_array($name, $offered, true) && !m1AgentTool(['name' => $name, 'annotations' => ['readOnlyHint' => true]]), $name . ' stays closed, whatever its annotation says');
}
ct(!m1AgentTool(['name' => 'some_new_commit', 'annotations' => ['readOnlyHint' => false]]) && !m1AgentTool(['name' => 'some_new_commit']), 'a new write tool is hidden until reviewed');
ct(preg_grep('/delete|approve|withdraw|purge/', array_diff($offered, ['request_publish'])) === [], 'nothing offered is named after deleting or approving');

// 2. A published hadith, a published relationship and a published lesson: what readers have.
putenv('MADAR_M1=0');
$db = hdb();
$db->exec('CREATE TABLE IF NOT EXISTS admin(id INTEGER PRIMARY KEY, password TEXT); CREATE TABLE IF NOT EXISTS auth_attempts(bucket TEXT PRIMARY KEY, started INTEGER, count INTEGER);
    CREATE TABLE library(id INTEGER PRIMARY KEY, draft TEXT, revision INTEGER, published TEXT); INSERT INTO library VALUES (1, \'{}\', 1, \'{}\')');
hlibrary($db);
usersTable($db); auditTable($db); agentTables($db); agentLimitsMigrate($db); academyMigrate($db);
relationshipTables($db); topicsTables($db); catalogTables($db);
agentKeyCreate($db, 'synthetic', ['rate' => 300, 'concurrent' => 2, 'large' => false, 'scope' => 'draft_write']);
$own = ['ownerConfirmed' => true];
$rel = static fn (string $verse, array $x = []): array => $x + ['sourceType' => 'hadith', 'sourceId' => 'hadeethenc:9001', 'targetType' => 'quran_verse', 'targetId' => $verse,
    'relationType' => 'thematic', 'direction' => 'directed', 'description' => ['ar' => 'وصف اختبار', 'en' => 'Test description'],
    'evidence' => [['sourceId' => 'test-source', 'reference' => 'entry 1', 'note' => ['ar' => 'سبب', 'en' => 'Why']]], 'references' => ['ref-1'], 'topics' => ['topic-1']];
$batch = static fn (array ...$r): array => ['payload' => ['schemaVersion' => 2, 'relationships' => $r]];

putenv('MADAR_M1=1');
$_SESSION = [];
m1Boot($db);
$key = $db->query('SELECT * FROM agent_keys')->fetch();
$call = static fn (string $tool, array $args = []): array => agentCall($db, $key, $tool, $args);
/** Preview, then commit with its token, as an assistant does. */
$go = static function (string $family, string $kind, array $args) use ($call, $own): array {
    $p = $call("{$family}_preview_{$kind}", $args);
    return $call("{$family}_commit_{$kind}", $args + $own + ['confirmation' => (string) ($p['confirmation'] ?? '')]);
};

$made = $go('relationships', 'create', $batch($rel('2:255'), $rel('2:153')));
[$live, $draft] = $made['relationships'];
ct($live['publicationStatus'] === 'draft' && $live['scientificReviewStatus'] === 'not_reviewed', 'a new relationship is an unreviewed draft');
$db->prepare("UPDATE relationship_records SET publication_status='published', editorial_status='published' WHERE id=?")->execute([$live['id']]);
relationshipCacheClear($db);
$published = static fn (): string => hash('sha256', json_encode([
    $db->query("SELECT * FROM relationship_records WHERE publication_status='published' ORDER BY id")->fetchAll(),
    $db->query('SELECT kind, id, published_revision FROM hadith_items ORDER BY kind, id')->fetchAll(),
    $db->query('SELECT published FROM library')->fetchAll()]));
$before = $published();

// 3. Relationships: drafts change; a published one is refused even with a confirmation and a claimed authority.
$go('relationships', 'update', $batch($rel('2:153', ['id' => $draft['id'], 'expectedRevision' => 1, 'description' => ['ar' => 'وصف آخر', 'en' => 'Other']])));
ct(relationshipRow($db, $draft['id'])['description']['ar'] === 'وصف آخر', 'a draft is updated');
$bad = $batch($rel('2:255', ['id' => $live['id'], 'expectedRevision' => 1, 'description' => ['ar' => 'تغيير منشور', 'en' => 'Changed']]));
$p = $call('relationships_preview_update', $bad);
ct($p['valid'] === false, 'a published relationship cannot be updated');
$retire = ['type' => 'RETIRE_RELATIONSHIP', 'relationshipId' => $live['id'], 'expectedRevision' => 1, 'reason' => 'x', 'acknowledgeContentRemoval' => true];
$p = $call('relationships_preview_remediation', ['request' => $retire]);
ct($p['authorizationRequired'] === 'owner' && !$p['committable'] && $p['confirmation'] === null, 'retiring a published relationship needs the owner');
ctNo(static fn () => $call('relationships_commit_remediation', $own + ['request' => $retire, 'confirmation' => str_repeat('a', 64), 'idempotencyKey' => 'ct-key-0001']), '', 'and cannot be committed');
$request = ['type' => 'RETIRE_RELATIONSHIP', 'relationshipId' => $draft['id'], 'expectedRevision' => 2, 'reason' => 'duplicate'];
$p = $call('relationships_preview_remediation', ['request' => $request]);
$done = $call('relationships_commit_remediation', $own + ['request' => $request, 'confirmation' => $p['confirmation'], 'idempotencyKey' => 'ct-key-0002']);
$undo = $call('relationships_preview_remediation_rollback', ['operationId' => $done['operationId']]);
$call('relationships_commit_remediation_rollback', $own + ['operationId' => $done['operationId'], 'reason' => 'undo', 'confirmation' => $undo['confirmation'], 'idempotencyKey' => 'ct-key-0003']);
ct(relationshipRow($db, $draft['id'])['publicationStatus'] === 'draft', 'a retired draft comes back');
foreach (['relationships_commit_archive', 'relationships_commit_rollback', 'delete_item', 'publish', 'academy_ai_run'] as $name) ctNo(static fn () => $call($name, $own), 'unavailable', $name . ' is refused at the call too');

// 4. Metadata, topics and packages describe; a decision inside them is refused, at the preview and again at the commit.
$meta = ['contentType' => 'hadith', 'originalId' => 'hadeethenc:9001', 'keywords' => ['x']];
$go('catalog', 'metadata_updates', ['updates' => [$meta + ['scientificReviewStatus' => 'pending']]]);
$rows = static fn (): array => [$db->query('SELECT COUNT(*) FROM catalog_metadata')->fetchColumn(), $db->query('SELECT COUNT(*) FROM topics')->fetchColumn(), $db->query('SELECT COUNT(*) FROM relationship_imports')->fetchColumn()];
$count = $rows();
$token = static fn (string $scope, string $operation, array $payload): string => relationshipToken($db, (int) $key['id'], $scope, $operation, catalogPayloadHash($payload));
foreach (['scientificReviewStatus' => ['approved', 'rejected', 'changes_requested'], 'publicationStatus' => ['published', 'approved', 'withdrawn'],
    'rightsStatus' => ['cleared'], 'linguisticReviewStatus' => ['approved']] as $field => $values) foreach ($values as $value) {
    $updates = [$meta + ['expectedRevision' => 1, $field => $value]];
    ctNo(static fn () => $call('catalog_preview_metadata_updates', ['updates' => $updates]), $field, "$field=$value in a preview");
    ctNo(static fn () => $call('catalog_commit_metadata_updates', $own + ['updates' => $updates, 'confirmation' => $token('catalog_metadata', 'update', ['schemaVersion' => CATALOG_SCHEMA_VERSION, 'updates' => $updates])]), 'DECISION_NOT_ALLOWED', "$field=$value in a commit");
    foreach (['contentCatalog', 'eghtanem-waqtak-eligibility'] as $part) {
        if ($part !== 'contentCatalog' && in_array($field, ['scientificReviewStatus', 'publicationStatus'], true)) continue;   // these files cannot carry it
        $package = ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2], $part => [$updates[0]]];
        foreach (['catalog', 'relationships'] as $family) {
            ctNo(static fn () => $call($family . '_preview_import', ['package' => $package]), 'DECISION_NOT_ALLOWED', "$field=$value in a package ($part)");
            ctNo(static fn () => $call($family . '_commit_import', $own + ['package' => $package, 'confirmation' => str_repeat('b', 64)]), 'DECISION_NOT_ALLOWED', 'and in its commit');
        }
    }
}
$topic = ['id' => 'ct-topic', 'title' => ['ar' => 'موضوع', 'en' => 'Topic']];
$go('topics', 'upsert', ['topics' => [$topic]]);
$count[1]++;
foreach (['approved', 'rejected', 'deprecated'] as $value) foreach ([['id' => 'ct-other'], ['expectedRevision' => 1]] as $change) {
    $topics = [$change + ['reviewStatus' => $value] + $topic];
    ctNo(static fn () => $call('topics_preview_upsert', ['topics' => $topics]), 'reviewStatus', "a $value topic");
    ctNo(static fn () => $call('topics_commit_upsert', $own + ['topics' => $topics, 'confirmation' => $token('topics', 'upsert', ['topics' => $topics])]), 'DECISION_NOT_ALLOWED', 'and its commit');
    ctNo(static fn () => $call('catalog_preview_import', ['package' => ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2], 'topics' => $topics]]), 'DECISION_NOT_ALLOWED', 'and in a package');
}
ct($rows() === $count, 'the refused requests wrote nothing');
topicSetReview($db, 'ct-topic', 'approved', 'owner');
ct($call('topics_preview_upsert', ['topics' => [['reviewStatus' => 'approved'] + $topic]])['results'][0]['outcome'] === 'unchanged', 'repeating an approved topic exactly is not a decision');
ctNo(static fn () => $call('topics_preview_upsert', ['topics' => [['reviewStatus' => 'approved', 'expectedRevision' => 2, 'title' => ['ar' => 'اسم آخر', 'en' => 'Renamed']] + $topic]]), 'DECISION_NOT_ALLOWED', 'an approval does not carry over to new wording');
$go('topics', 'content_mapping', ['mappings' => [['contentType' => 'hadith', 'originalId' => 'hadeethenc:9001', 'topicId' => 'ct-topic']]]);
$go('catalog', 'import', ['package' => ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2], 'relationships' => [$rel('94:5')]]]);
$go('relationships', 'broken_queue', []);

// 5. Media: a lesson learners have keeps its file; a lesson still in preparation takes the chosen version.
$tmp = sys_get_temp_dir() . '/ct-' . bin2hex(random_bytes(4));
mkdir($tmp . '/variants', 0700, true);
define('ACADEMY_MEDIA_DIR', $tmp);
file_put_contents($tmp . '/variants/V-new.mp4', 'synthetic');
foreach (['FND-AQD-01' => 1, 'FND-AQD-02' => null] as $lesson => $revision) {
    $db->prepare("INSERT INTO academy_items(kind, id, status, revision, published_revision, content_hash, updated_at, updated_by) VALUES ('lesson', ?, ?, 1, ?, 'x', ?, 'test')")->execute([$lesson, $revision ? 'published' : 'draft', $revision, time()]);
    $db->prepare("INSERT INTO academy_media_variants(media_id, lesson_id, lang, type, variant, version, ext, original_name, drive_file_id, path, sha256, mime, bytes, status, created_at, updated_at) VALUES (?, ?, 'AR', 'video', 'plain', 1, 'mp4', 'a.mp4', ?, 'variants/V-new.mp4', ?, 'video/mp4', 9, 'ready', 1, ?)")
        ->execute([$lesson . '.AR.video.plain.v1', $lesson, 'DRIVE-' . $lesson, hash('sha256', 'synthetic'), time()]);
}
$media = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE status = 'ready'")->fetchColumn();
ctNo(static fn () => $call('academy_media_select_active', $own + ['mediaId' => 'FND-AQD-01.AR.video.plain.v1']), 'منشور', 'the media of a published lesson');
ct($media() === 0 && (int) $db->query('SELECT COUNT(*) FROM academy_media_variants WHERE is_active = 1')->fetchColumn() === 0, 'nothing of it was kept');
$pick = $call('academy_media_select_active', $own + ['mediaId' => 'FND-AQD-02.AR.video.plain.v1']);
ct($pick['active'] === true && $pick['published'] === false && $media() === 1, 'a lesson in preparation takes it');
$call('academy_storage_health');

// 5b. The order of a daily group: the draft only, with adhkar that exist, and the old order handed back. Saving needs the seed.php
// a deployment is built with; without it the refusals before that are checked, and adhkar_prayers_test has the change itself.
$built = is_file(__DIR__ . '/../admin/seed.php');
$dhikr = static fn (string $id): array => ['id' => $id, 'title' => ['ar' => $id, 'en' => $id], 'wording' => ['ar' => 'نص تجريبي']];
$db->prepare('UPDATE library SET draft = ?')->execute([json_encode(['adhkar' => ['daily' => ['entries' => [$dhikr('one'), $dhikr('two'), $dhikr('three')],
    'groups' => [['id' => 'after-prayer', 'title' => ['ar' => 'بعد', 'en' => 'After'], 'entries' => ['one', 'two']]]], 'merits' => []]])]);
$daily = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true)['adhkar']['daily'];
if ($built) $order = $call('order_adhkar_group', ['group' => 'after-prayer', 'entries' => ['three', 'one']]);
if ($built) ct($order['before'] === ['one', 'two'] && $daily()['groups'][0]['entries'] === ['three', 'one'], 'the order is set in the draft');
ct(array_column($daily()['entries'], 'id') === ['one', 'two', 'three'], 'a dhikr left out of the group stays in the section');
foreach ([...($built ? [['group' => 'after-prayer', 'entries' => ['one', 'missing']]] : []), ['group' => 'missing', 'entries' => ['one']], ['group' => 'after-prayer', 'entries' => ["one\ntwo"]], ['group' => 'after-prayer', 'entries' => 'one']] as $bad) {
    ctNo(static fn () => $call('order_adhkar_group', $bad), '', 'an order the section cannot hold');
}
ct($daily()['groups'][0]['entries'] === ($built ? ['three', 'one'] : ['one', 'two']), 'a refused order changes nothing');

// 6. Nothing published moved, and every write names the key in the audit log.
ct($published() === $before, 'what readers have is byte for byte the same');
$row = relationshipRow($db, $live['id']);
ct($row['publicationStatus'] === 'published' && $row['revision'] === 1 && $row['description']['ar'] === 'وصف اختبار', 'the published relationship is as it was');
$log = $db->query("SELECT event, COUNT(*) FROM m1_log WHERE event LIKE 'connector.%' AND reference = '{$key['id']}' GROUP BY event")->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ([...($built ? ['order_adhkar_group'] : []), 'relationships_commit_create', 'catalog_commit_metadata_updates', 'topics_commit_upsert', 'academy_media_select_active'] as $name) ct(($log['connector.' . $name] ?? 0) > 0, $name . ' is in the audit log');

// 7. A reading key writes with none of them; with the switch off nothing changed: the tools and the statuses they accept are today's.
$db->exec("UPDATE agent_keys SET scope = 'read_only'");
foreach (M1_AGENT_WRITES as $name) ctNo(static fn () => $call($name, $own), 'permission', $name . ' with a reading key');
$db->exec("UPDATE agent_keys SET scope = 'draft_write'");
putenv('MADAR_M1=0');
ct($call('catalog_preview_metadata_updates', ['updates' => [$meta + ['expectedRevision' => 1, 'scientificReviewStatus' => 'approved']]])['valid'] === true, 'switched off, the connector behaves as before');
array_map('unlink', glob($tmp . '/variants/*')); rmdir($tmp . '/variants'); foreach (glob($tmp . '/*') as $d) is_dir($d) ? @rmdir($d) : @unlink($d); @rmdir($tmp);
echo count(M1_AGENT_WRITES) . ' write tools offered, ' . count(M1_AGENT_WITHHELD) . " withheld: connector tools PASS\n";
