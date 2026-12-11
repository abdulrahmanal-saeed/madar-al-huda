<?php
declare(strict_types=1);

/*
 * Journeys on the server: additive storage and rollback, the definition
 * contract shared with the app, draft saves, per-session review, the media
 * manifest, MCP tool limits and the dashboard preview. All fixtures are
 * synthetic and hold no religious text.
 */

require __DIR__ . '/../admin/catalog-agent.php';
require __DIR__ . '/../admin/journeys-agent.php';

function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function field(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; }

require __DIR__ . '/../admin/journeys-admin.php';

function jt(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function jtRejects(callable $call, string $expected): void
{
    try {
        $call();
    } catch (InvalidArgumentException|JsonException $error) {
        jt(str_contains($error->getMessage(), $expected), "expected '$expected', got: " . $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected a failure containing: $expected");
}

function jtTafsirPackage(string $id, string $text, ?int $base): array
{
    $unit = qtjMushaf()['units']['QTJ-001'] + ['title' => ['ar' => 'اختبار', 'en' => 'Test']];
    $docs = [];
    foreach (range(1, 7) as $kind) {
        $docs[] = ['kind' => $kind, 'title' => "Document $kind", 'documentId' => sprintf('jt_document_%02d_%s', $kind, $id),
            'revisionId' => 'r', 'sourceSha256' => hash('sha256', $text), 'plainText' => $text, 'sections' => [['blocks' => []]]];
    }
    $drafts = catalogJson(['units' => [['unit' => $unit, 'baseRevision' => $base, 'documents' => $docs]]]);
    $audit = catalogJson(['packageId' => $id, 'visibility' => 'private_staging', 'publishAllowed' => false]);
    $manifest = catalogJson(['schemaVersion' => 1, 'packageId' => $id, 'unitIds' => ['QTJ-001'],
        'visibility' => 'private_staging', 'importAllowed' => true, 'publishAllowed' => false,
        'checksums' => ['drafts.json' => hash('sha256', $drafts), 'source-audit.json' => hash('sha256', $audit)]]);
    return qtjReadImport($manifest, $drafts, $audit);
}

function jtImport(PDO $db, array $package): void
{
    $preview = qtjPreviewImport($db, $package, 7, $package['digest']);
    qtjCommitImport($db, $package, 7, 'test', $package['digest'], $preview['confirmation'], true);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// Storage is additive: existing tables and rows stay exactly as they were.
$db->exec('CREATE TABLE unrelated (id INTEGER PRIMARY KEY, value TEXT)');
$db->exec("INSERT INTO unrelated(value) VALUES ('kept')");
qtjMigrate($db);
$before = $db->query("SELECT name, sql FROM sqlite_master WHERE name NOT LIKE 'journey%' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
jrnMigrate($db);
jrnMigrate($db);
$after = $db->query("SELECT name, sql FROM sqlite_master WHERE name NOT LIKE 'journey%' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
// SQLite adds its own sqlite_sequence for the append-only review ids; nothing that existed changes.
$existing = array_column($before, 'name');
jt($before === array_values(array_filter($after, static fn (array $row): bool => in_array($row['name'], $existing, true))),
    'the migration changes no existing table');
foreach (array_diff(array_column($after, 'name'), $existing) as $added) {
    jt(str_starts_with($added, 'sqlite_'), 'only SQLite bookkeeping is added outside journey tables');
}
jt(!in_array(null, jrnTableCounts($db), true), 'every journey table exists');
jt((int) $db->query('SELECT COUNT(*) FROM journey_schema')->fetchColumn() === 1, 'migrating twice records one schema version');

// The definition contract matches the app's.
$synthetic = file_get_contents(__DIR__ . '/../../apps/mobile/test/fixtures/synthetic_journey.json');
$parsed = jrnDefinitionPayload($synthetic);
jt($parsed['issues'] === [] && count(jrnSessions($parsed['definition'])) === 8, 'the app\'s synthetic journey is valid here too');
jtRejects(fn () => jrnDefinitionPayload('{"id":"x"}'), 'Malformed journey definition');
jtRejects(fn () => jrnDefinitionPayload('{bad'), 'Syntax error');
$tafsir = jrnTafsirDefinition();
jt(jrnValidateDefinition($tafsir) === [] && count($tafsir['phases']) === 30 && count(jrnSessions($tafsir)) === 120,
    'the Tafsir Journey is 30 juz and 120 units, as in the app');
$calendar = json_decode($synthetic, true);
$calendar['plans'] = [['id' => 'R', 'strategy' => 'calendar-anchored', 'hijriYear' => 1448], ['id' => 'S', 'strategy' => 'flexible']];
$calendar['phases'][0]['sessions'][0]['anchor'] = ['event' => 'ramadan-start', 'offsetDays' => 29, 'unlock' => 'maghrib', 'condition' => 'month-has-30-days'];
$issues = jrnValidateDefinition(jrnParseDefinition($calendar));
foreach (['plans: calendar and self-paced plans cannot be mixed', 'session TEST-02: a calendar journey needs a date',
    'plans: conditional sessions need a conditional-calendar plan'] as $expected) {
    jt(in_array($expected, $issues, true), "calendar issue: $expected");
}
$badAnchor = $calendar;
$badAnchor['phases'][0]['sessions'][0]['anchor']['offsetDays'] = 121;
jtRejects(fn () => jrnParseDefinition($badAnchor), 'anchor');
$reserved = json_decode($synthetic, true);
$reserved['id'] = JRN_TAFSIR_ID;
jt(in_array('id: quran-tafsir is built in and cannot be replaced', jrnDefinitionPayload(json_encode($reserved))['issues'], true),
    'the Tafsir id is reserved');
$published = json_decode($synthetic, true);
$published['publication'] = 'published';
$blocked = jrnDefinitionPayload(json_encode($published));
jt($blocked['issues'] !== [] && !isset(jrnPreviewDefinition($db, $blocked, 7, null)['confirmation']), 'a published definition cannot be saved');

// Definition drafts need a preview token and the owner's confirmation.
$preview = jrnPreviewDefinition($db, $parsed, 7, null);
jt($preview['outcome'] === 'created' && isset($preview['confirmation']) && jrnDefinition($db, 'synthetic-test-journey') === null,
    'preview saves nothing');
jtRejects(fn () => jrnSaveDefinition($db, $parsed, 7, 'test', null, $preview['confirmation'], false), 'blocked');
jtRejects(fn () => jrnSaveDefinition($db, $parsed, 8, 'test', null, $preview['confirmation'], true), 'TOKEN_MISMATCH');
$saved = jrnSaveDefinition($db, $parsed, 7, 'test', null, $preview['confirmation'], true);
jt($saved['saved'] && $saved['revision'] === 1 && $saved['publication'] === 'draft', 'the definition is saved as a draft');
jt(jrnSaveDefinition($db, $parsed, 7, 'test', null, $preview['confirmation'], true)['replayed'] ?? false, 'a retry replays');
jt(jrnPreviewDefinition($db, $parsed, 7, 1)['outcome'] === 'unchanged', 'the same definition is unchanged');
$changed = json_decode($synthetic, true);
$changed['version'] = 2;
$changedPayload = jrnDefinitionPayload(json_encode($changed));
jt(jrnPreviewDefinition($db, $changedPayload, 7, null)['outcome'] === 'conflict', 'a stale base revision conflicts');
jt(array_column(jrnList($db), 'id') === [JRN_TAFSIR_ID, 'synthetic-test-journey'], 'the list holds the built-in and saved journeys');

// Per-session review of the Tafsir Journey reads its existing drafts.
$rows = jrnSessionRows($db, JRN_TAFSIR_ID);
jt(count($rows) === 120 && $rows[0]['review'] === 'no_draft', 'units without drafts have nothing to review');
jtImport($db, jtTafsirPackage('jt-one', "First synthetic draft <script>alert(1)</script>", null));
$draft = jrnSessionDraft($db, JRN_TAFSIR_ID, 'QTJ-001');
jt($draft['review'] === 'pending' && $draft['draftRevision'] === 1 && count($draft['documents']) === 7, 'the imported draft waits for review');
jtRejects(fn () => jrnRecordDecision($db, JRN_TAFSIR_ID, 'session', 'QTJ-001', 1, str_repeat('0', 64), 'approved', '', 'user:1'), 'changed after it was opened');
jtRejects(fn () => jrnRecordDecision($db, JRN_TAFSIR_ID, 'session', 'QTJ-001', 1, $draft['hash'], 'changes_requested', ' ', 'user:1'), 'needs a short note');
jtRejects(fn () => jrnRecordDecision($db, JRN_TAFSIR_ID, 'session', 'QTJ-001', 1, $draft['hash'], 'published', '', 'user:1'), 'Unknown review decision');
$decision = jrnRecordDecision($db, JRN_TAFSIR_ID, 'session', 'QTJ-001', 1, $draft['hash'], 'approved', '', 'user:1');
jt($decision['published'] === false && jrnSessionDraft($db, JRN_TAFSIR_ID, 'QTJ-001')['review'] === 'approved', 'approval publishes nothing');
jtImport($db, jtTafsirPackage('jt-two', 'Second synthetic draft', 1));
jt(jrnSessionDraft($db, JRN_TAFSIR_ID, 'QTJ-001')['review'] === 'stale', 'a later draft makes the approval stale');
jt((int) $db->query('SELECT COUNT(*) FROM journey_reviews')->fetchColumn() === 1, 'decisions are kept as history');

// Media drafts and the manifest.
$media = ['mediaId' => 'TEST-AUDIO-1', 'sessionId' => 'QTJ-001', 'title' => 'Synthetic audio',
    'url' => 'https://' . JRN_MEDIA_HOST . '/tafsir-journey-media/test_audio.mp3', 'format' => 'audio',
    'language' => 'ar', 'bytes' => 1024, 'sha256' => str_repeat('a', 64), 'rights' => 'cleared', 'offlineLicensed' => true];
$bad = [['url' => 'https://example.com/tafsir-journey-media/a.mp3'] + $media,
    ['mediaId' => 'TEST-VIDEO-1', 'format' => 'video'] + $media,
    ['mediaId' => 'TEST-AUDIO-2', 'sessionId' => 'QTJ-999'] + $media,
    ['mediaId' => 'TEST-AUDIO-3', 'url' => 'https://' . JRN_MEDIA_HOST . '/tafsir-journey-media/a.mp3?x=1'] + $media];
[, $problems] = jrnValidateMedia($db, JRN_TAFSIR_ID, $bad);
jt(array_column($problems, 'code') === ['URL', 'URL', 'UNKNOWN_SESSION', 'URL'], 'media outside the first-party folder are refused');
$mediaPreview = jrnPreviewMedia($db, JRN_TAFSIR_ID, [$media], 7);
jt($mediaPreview['counts']['created'] === 1 && isset($mediaPreview['confirmation']), 'media preview');
jtRejects(fn () => jrnSaveMedia($db, JRN_TAFSIR_ID, [$media], 7, 'test', $mediaPreview['confirmation'], false), 'blocked');
jrnSaveMedia($db, JRN_TAFSIR_ID, [$media], 7, 'test', $mediaPreview['confirmation'], true);
$manifest = jrnMediaManifest($db, JRN_TAFSIR_ID);
jt($manifest['items'][0]['editorial'] === 'pending' && $manifest['items'][0]['publicationStatus'] === 'unpublished', 'saved media wait for review');
$mediaHash = jrnMediaRows($db, JRN_TAFSIR_ID)['TEST-AUDIO-1']['hash'];
jrnRecordDecision($db, JRN_TAFSIR_ID, 'media', 'TEST-AUDIO-1', 0, $mediaHash, 'approved', '', 'user:1');
$manifest = jrnMediaManifest($db, JRN_TAFSIR_ID);
jt($manifest['items'][0]['editorial'] === 'approved' && $manifest['items'][0]['publicationStatus'] === 'unpublished',
    'approved media stay unpublished');
$larger = ['bytes' => 2048] + $media;
$again = jrnPreviewMedia($db, JRN_TAFSIR_ID, [$larger], 7);
jrnSaveMedia($db, JRN_TAFSIR_ID, [$larger], 7, 'test', $again['confirmation'], true);
jt(jrnMediaManifest($db, JRN_TAFSIR_ID)['items'][0]['review'] === 'stale', 'a changed media item needs review again');

// References are reported, never guessed.
$references = jrnReferences($db, 'synthetic-test-journey');
jt(count($references) === 2 && !in_array('ok', array_column($references, 'status'), true), 'unknown records do not resolve');
$tafsirRefs = array_column(jrnReferences($db, JRN_TAFSIR_ID), 'status', 'id');
jt($tafsirRefs['QTJ-001'] === 'draft' && $tafsirRefs['QTJ-002'] === 'no_draft', 'Tafsir units resolve to their drafts');
$readiness = jrnReadiness($db, JRN_TAFSIR_ID);
jt(!$readiness['readyForRelease'] && $readiness['published'] === false && $readiness['reviews']['no_draft'] === 119, 'readiness report');

// MCP: read, validate and draft only.
putenv('MADAR_JOURNEYS_MCP_KEY_IDS');
jt(jrnAgentTools() === [], 'journey tools are hidden without a grant');
putenv('MADAR_JOURNEYS_MCP_KEY_IDS=7');
$tools = jrnAgentTools();
jt(count($tools) === 22, 'twenty-two journey tools');
foreach ($tools as $tool) {
    jt(preg_match('/publish|approve|withdraw|import|delete/', $tool['name']) !== 1, "no publishing tool: {$tool['name']}");
    if (!$tool['annotations']['readOnlyHint'] && str_starts_with($tool['name'], 'journeys_save_')) {
        jt(in_array('ownerConfirmed', $tool['inputSchema']['required'], true), "{$tool['name']} needs the owner's confirmation");
    }
}
jtRejects(fn () => jrnAgentCall($db, ['id' => 8], 'journeys_list', []), 'PERMISSION_DENIED');
jt(count(jrnAgentCall($db, ['id' => 7], 'journeys_list', [])['journeys']) === 2, 'MCP lists journeys');
$queue = jrnAgentCall($db, ['id' => 7], 'journeys_review_queue', ['journeyId' => JRN_TAFSIR_ID]);
jt(count($queue['sessions']) === 1 && $queue['sessions'][0]['review'] === 'stale' && count($queue['media']) === 1, 'MCP reads the review queue');
jtRejects(fn () => jrnAgentCall($db, ['id' => 7], 'journeys_validate_definition', ['definition' => '{']), 'not valid JSON');
jtRejects(fn () => jrnAgentCall($db, ['id' => 7], 'journeys_get_session', ['journeyId' => '../x', 'sessionId' => 'QTJ-001']), 'INVALID_ARGUMENT');
jtRejects(fn () => jrnAgentCall($db, ['id' => 7], 'journeys_publish', []), 'Unknown journeys tool');
putenv('MADAR_JOURNEYS_MCP_KEY_IDS');

// Dashboard: owner only, preview escaped, no editor and no publishing control.
putenv('MADAR_JOURNEYS_ADMIN=1');
$_GET = ['section' => 'journeys', 'journey' => JRN_TAFSIR_ID, 'review' => 'stale'];
ob_start();
jrnAdminView($db);
$html = ob_get_clean();
jt(str_contains($html, 'Second synthetic draft') && str_contains($html, 'name="decision" value="approved"'), 'the queue previews the draft');
jt(!str_contains($html, '<textarea name="body"') && !str_contains($html, 'value="publish"'), 'no text editor and no publish control');
// A newer draft after an approval stays in the 'changed after approval' list.
jtImport($db, jtTafsirPackage('jt-three', 'Third <script>alert(1)</script>', 2));
ob_start();
jrnAdminView($db);
$html = ob_get_clean();
jt(!str_contains($html, '<script>alert(1)</script>') && str_contains($html, '&lt;script&gt;'), 'draft text is escaped');
$_POST = ['owner_confirmed' => 'yes', 'journey' => JRN_TAFSIR_ID, 'target' => 'session', 'target_id' => 'QTJ-001',
    'revision' => '3', 'hash' => jrnSessionDraft($db, JRN_TAFSIR_ID, 'QTJ-001')['hash'], 'decision' => 'approved', 'note' => ''];
jtRejects(fn () => jrnAdminAction($db, ['id' => 2, 'role' => 'editor'], 'jrn_review'), 'لمالك الموقع');
jt(jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_review')['decision'] === 'approved', 'the owner approves one revision');
putenv('MADAR_JOURNEYS_ADMIN');
jtRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_review'), 'لمالك الموقع');

// Rollback drops only the journey tables, and only after an export.
$qtjBefore = (int) $db->query('SELECT COUNT(*) FROM qtj_unit_revisions')->fetchColumn();
jtRejects(fn () => jrnRollbackSchema($db, false), 'Export them before rolling back');
$export = jrnExport($db);
jt(count($export['tables']['journey_reviews']) === 3, 'the export holds every decision');
$dropped = jrnRollbackSchema($db, true);
jt(count($dropped) === count(JRN_TABLES) && array_filter(jrnTableCounts($db)) === [], 'every journey table is dropped');
jt((int) $db->query('SELECT COUNT(*) FROM qtj_unit_revisions')->fetchColumn() === $qtjBefore
    && $db->query('SELECT value FROM unrelated')->fetchColumn() === 'kept', 'Tafsir drafts and other tables are untouched');
$fresh = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
jrnMigrate($fresh);
jt(count(jrnRollbackSchema($fresh, false)) === count(JRN_TABLES), 'an empty store rolls back without an export');

echo "journeys_test passed\n";
