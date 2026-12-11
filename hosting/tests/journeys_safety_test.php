<?php
declare(strict_types=1);

/*
 * The limits the journeys work promised, checked in one place so a later
 * change cannot quietly drop one: a new journey arrives as data only and is
 * saved as a draft, MCP can read, validate and save drafts but never approve,
 * publish, import or delete, the dashboard is off by default and owner-only,
 * and no AI service is called. The app's side is in
 * apps/mobile/test/features/journeys/journeys_safety_test.dart.
 * Every fixture is synthetic and holds no religious text.
 */

require __DIR__ . '/../admin/catalog-agent.php';
require __DIR__ . '/../admin/journeys-agent.php';

function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function field(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; }

require __DIR__ . '/../admin/journeys-admin.php';

function js(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function jsRejects(callable $call, string $expected): void
{
    try {
        $call();
    } catch (InvalidArgumentException|JsonException $error) {
        js(str_contains($error->getMessage(), $expected), "expected '$expected', got: " . $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected a failure containing: $expected");
}

foreach (['MADAR_JOURNEYS_MCP_KEY_IDS', 'MADAR_JOURNEYS_ADMIN'] as $name) {
    putenv($name);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
qtjMigrate($db);
jrnMigrate($db);

// A third journey, added as data only, reads the same here as in the app.
$third = file_get_contents(__DIR__ . '/../../apps/mobile/test/fixtures/third_journey.json');
$payload = jrnDefinitionPayload($third);
js($payload['issues'] === [] && count(jrnSessions($payload['definition'])) === 6, 'the third journey is valid on the server');
js($payload['definition']['category'] === 'character' && $payload['definition']['publication'] === 'draft', 'it keeps its category and draft state');

// A definition can be saved as a draft or for review, never as published or withdrawn.
foreach (['published', 'withdrawn'] as $state) {
    $raw = json_decode($third, true);
    $raw['publication'] = $state;
    $blocked = jrnDefinitionPayload(json_encode($raw));
    js($blocked['issues'] !== [] && !isset(jrnPreviewDefinition($db, $blocked, 7, null)['confirmation']), "a $state definition gets no token");
    jsRejects(fn () => jrnSaveDefinition($db, $blocked, 7, 'test', null, 'any', true), 'blocked');
}
$review = json_decode($third, true);
$review['publication'] = 'in-review';
js(jrnDefinitionPayload(json_encode($review))['issues'] === [], 'in-review is a draft state');

// MCP: hidden without a grant, and with one it can only read, check and save drafts.
js(jrnAgentTools() === [], 'no journey tools without a grant');
jsRejects(fn () => jrnAgentCall($db, ['id' => 7], 'journeys_list', []), 'PERMISSION_DENIED');
putenv('MADAR_JOURNEYS_MCP_KEY_IDS=7');
$tools = jrnAgentTools();
js($tools !== [], 'a granted key sees the journey tools');
foreach ($tools as $tool) {
    $name = $tool['name'];
    js(preg_match('/publish|approve|withdraw|import|delete|commit|release|grant|rollback/', $name) !== 1, "$name is not a publishing tool");
    js($tool['annotations']['destructiveHint'] === false, "$name destroys nothing");
    if (!$tool['annotations']['readOnlyHint']) {
        js(preg_match('/^journeys_(preview|save)_[a-z]+_draft$/', $name) === 1, "$name only previews or saves a draft");
    }
    if (str_starts_with($name, 'journeys_save_')) {
        foreach (['confirmation', 'ownerConfirmed'] as $required) {
            js(in_array($required, $tool['inputSchema']['required'], true), "$name needs $required");
        }
    }
}
foreach (['journeys_publish', 'journeys_approve', 'journeys_approve_session', 'journeys_import', 'journeys_delete',
    'journeys_withdraw', 'journeys_publish_definition', 'journeys_record_decision'] as $missing) {
    jsRejects(fn () => jrnAgentCall($db, ['id' => 7], $missing, []), 'Unknown journeys tool');
}

// A save needs the preview's token and the owner's explicit true; nothing else counts.
$preview = jrnAgentCall($db, ['id' => 7], 'journeys_preview_definition_draft', ['definition' => $third]);
js(isset($preview['confirmation']) && jrnDefinition($db, 'third-test-journey') === null, 'a preview saves nothing');
foreach ([[], ['ownerConfirmed' => false], ['ownerConfirmed' => 'true'], ['ownerConfirmed' => 1]] as $owner) {
    jsRejects(fn () => jrnAgentCall($db, ['id' => 7], 'journeys_save_definition_draft',
        ['definition' => $third, 'confirmation' => $preview['confirmation']] + $owner), 'blocked');
}
jsRejects(fn () => jrnAgentCall($db, ['id' => 7], 'journeys_save_definition_draft',
    ['definition' => $third, 'confirmation' => 'forged', 'ownerConfirmed' => true]), 'TOKEN');
$saved = jrnAgentCall($db, ['id' => 7], 'journeys_save_definition_draft',
    ['definition' => $third, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true]);
js($saved['saved'] === true && $saved['publication'] === 'draft', 'the owner-confirmed save stores a draft');
js(jrnReadiness($db, 'third-test-journey')['published'] === false, 'a saved journey is not published');
$references = jrnAgentCall($db, ['id' => 7], 'journeys_validate_references', ['journeyId' => 'third-test-journey'])['references'];
js(count($references) === 4 && !in_array('ok', array_column($references, 'status'), true), 'placeholder references are reported, not filled in');
putenv('MADAR_JOURNEYS_MCP_KEY_IDS');

// Nothing stored is published.
foreach ($db->query('SELECT body FROM journey_definition_revisions')->fetchAll(PDO::FETCH_COLUMN) as $body) {
    js(in_array(json_decode($body, true)['publication'], JRN_DRAFT_STATES, true), 'every stored definition is a draft');
}

// Dashboard: off by default, owner-only, and only its listed actions exist.
$_POST = ['owner_confirmed' => 'yes'];
jsRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_review'), 'لمالك الموقع');
putenv('MADAR_JOURNEYS_ADMIN=1');
foreach (['editor', 'reviewer', 'admin', null] as $role) {
    jsRejects(fn () => jrnAdminAction($db, ['id' => 2, 'role' => $role], 'jrn_review'), 'لمالك الموقع');
}
foreach (['jrn_publish', 'jrn_import', 'jrn_delete', 'jrn_deploy', 'jrn_edit', 'jrn_approve_all'] as $action) {
    jsRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], $action), 'إجراء غير صالح');
}
$_POST = [];
jsRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_review'), 'أكّد');
putenv('MADAR_JOURNEYS_ADMIN');
$_POST = [];

// No AI service is called from the journeys code, so nothing explains or
// writes tafsir on the fly.
$ai = '/openai|anthropic|gemini|generativelanguage|chat\/completions|huggingface|ollama|langchain|\bllm\b/i';
$files = array_merge(glob(__DIR__ . '/../admin/journeys*.php'), glob(__DIR__ . '/../admin/tafsir-journey*.php'),
    glob(__DIR__ . '/../tools/journeys*.php'), glob(__DIR__ . '/../tools/tafsir-journey*.php'));
js(count($files) >= 5, 'the journeys files were found');
foreach ($files as $file) {
    js(preg_match($ai, (string) file_get_contents($file)) !== 1, basename($file) . ' calls no AI service');
}

echo "journeys safety tests passed\n";
