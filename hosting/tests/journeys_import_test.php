<?php
declare(strict_types=1);

/*
 * Journey packages, availability, history and releases on the server, with
 * a synthetic third journey. Fixtures hold placeholder words only, never
 * religious text, and every database is in memory.
 */

require_once __DIR__ . '/../admin/catalog-agent.php';
require_once __DIR__ . '/../admin/journeys-agent.php';

if (!function_exists('e')) { function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } }
if (!function_exists('controls')) { function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; } }
if (!function_exists('field')) { function field(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; } }

require_once __DIR__ . '/../admin/journeys-admin.php';
require_once __DIR__ . '/../admin/journeys-public.php';

function ji(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function jiRejects(callable $call, string $expected): void
{
    try {
        $call();
    } catch (InvalidArgumentException|JsonException|AgentError $error) {
        ji(str_contains($error->getMessage(), $expected), "expected '$expected', got: " . $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected a failure containing: $expected");
}

/** A synthetic self-paced journey of three sessions; the third links back to the first. */
function jiDefinition(string $title = 'Synthetic'): array
{
    $session = static fn (string $id, array $extra = []): array => $extra + ['id' => $id, 'title' => ['ar' => "عنوان $id", 'en' => "Title $id"],
        'blocks' => [['id' => 'body', 'type' => 'overview']]];
    return ['id' => 'synthetic-third', 'version' => 1, 'title' => ['ar' => 'رحلة تجريبية', 'en' => $title],
        'category' => 'learning', 'publication' => 'draft',
        'plans' => [['id' => 'steady', 'strategy' => 'sequential']],
        'phases' => [['id' => 'one', 'sessions' => [$session('S-01'), $session('S-02', ['prerequisites' => ['S-01']]),
            $session('S-03', ['blocks' => [['id' => 'body', 'type' => 'overview'],
                ['id' => 'back', 'type' => 'journey-session', 'required' => false, 'ref' => ['kind' => 'journey-session', 'id' => 'S-01']]]])]]]];
}

function jiPackage(array $texts, array $extra = [], ?array $definition = null): string
{
    $sessions = [];
    foreach ($texts as $id => $text) {
        $sessions[] = ['id' => $id, 'title' => ['ar' => "عنوان $id", 'en' => "Title $id"],
            'documents' => [['kind' => 'overview', 'language' => 'ar', 'plainText' => "نص تجريبي $text"],
                ['kind' => 'overview', 'language' => 'en', 'plainText' => "Placeholder $text"]],
            'source' => ['documentId' => "doc-$id"]];
    }
    return catalogJson($extra + ['schemaVersion' => 1, 'kind' => 'madar-journey-package', 'packageId' => 'synthetic-pkg',
        'journeyId' => 'synthetic-third', 'publishAllowed' => false, 'definition' => $definition ?? jiDefinition(),
        'sessions' => $sessions]);
}

function jiImport(PDO $db, string $json, int $key = 5): array
{
    $package = jrnReadPackage($json);
    $preview = jrnPreviewImport($db, $package, $key);
    ji(isset($preview['confirmation']), 'the preview offers a token: ' . ($preview['blocked'] ?? ''));
    return jrnCommitImport($db, $package, $key, 'test', $preview['confirmation'], true);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$all = ['S-01' => 'a', 'S-02' => 'b', 'S-03' => 'c'];

// Reading: the file is untrusted, never published, and must match its definition.
jiRejects(fn () => jrnReadPackage(jiPackage($all, ['publishAllowed' => true])), 'publishAllowed: false');
jiRejects(fn () => jrnReadPackage(jiPackage($all, ['kind' => 'other'])), 'not a journey package');
jiRejects(fn () => jrnReadPackage('{"schemaVersion":1'), 'Syntax');
$published = jiDefinition();
$published['publication'] = 'published';
ji(in_array('definition: publication: a saved definition stays draft or in-review; publishing is a separate owner step',
    jrnReadPackage(jiPackage($all, [], $published))['invalid'], true), 'a package cannot carry a published definition');
$stray = jrnReadPackage(jiPackage($all + ['S-99' => 'x']));
ji(in_array('session S-99: not in the definition', $stray['invalid'], true), 'a draft for an unknown session is a problem');
$preview = jrnPreviewImport($db, $stray, 5);
ji($preview['blocked'] === 'invalid' && !isset($preview['confirmation']), 'a package with problems gets no token');
$partial = jrnReadPackage(jiPackage(['S-01' => 'a']));
ji($partial['invalid'] === [] && count($partial['warnings']) === 2, 'sessions without drafts are warnings');
$empty = jrnReadPackage(str_replace('Placeholder a', '   ', jiPackage(['S-01' => 'a'])));
ji($empty['invalid'] !== [], 'an empty text is a problem');

// Preview and commit.
$package = jrnReadPackage(jiPackage($all));
ji(jrnReadPackage(jiPackage($all))['digest'] === $package['digest'], 'the digest is stable');
$preview = jrnPreviewImport($db, $package, 5);
ji($preview['counts'] === ['created' => 3, 'updated' => 0, 'unchanged' => 0, 'conflicts' => 0], 'three drafts would be created');
ji($preview['definition']['outcome'] === 'created' && $preview['saved'] === false && $preview['published'] === false, 'the preview saves nothing');
ji($preview['references']['counts'] === ['ok' => 1], 'a link to another session of the package resolves');
ji(jrnList($db) === array_slice(jrnList($db), 0, 1), 'nothing is stored by a preview');
jiRejects(fn () => jrnCommitImport($db, $package, 5, 'test', $preview['confirmation'], false), 'blocked');
jiRejects(fn () => jrnCommitImport($db, $package, 6, 'test', $preview['confirmation'], true), 'TOKEN_MISMATCH');
$first = jrnCommitImport($db, $package, 5, 'test', $preview['confirmation'], true);
ji($first['saved'] && !$first['published'] && $first['definition'] === ['from' => 0, 'to' => 1], 'the package is saved as drafts');
ji(count(jrnSessionHeads($db, 'synthetic-third')) === 3, 'three session drafts exist');
ji(jrnDefinition($db, 'synthetic-third')['definition']['publication'] === 'draft', 'the definition stays a draft');
$replay = jrnCommitImport($db, $package, 5, 'test', $preview['confirmation'], true);
ji(!empty($replay['replayed']) && $replay['digest'] === $first['digest'], 'the same confirmed commit replays');
ji(count(jrnImportHistory($db, 'synthetic-third')) === 1, 'one import is listed');
$again = jrnPreviewImport($db, jrnReadPackage(jiPackage($all)), 5);
ji($again['blocked'] === 'nothing_to_save' && $again['counts']['unchanged'] === 3
    && $again['definition']['outcome'] === 'unchanged', 'importing the same package again changes nothing');
ji(jrnSessionDraft($db, 'synthetic-third', 'S-02')['documents'][1]['plainText'] === 'Placeholder b', 'the text is stored as given');

// An update touches only what changed; a stale base revision is a conflict.
$changed = ['S-01' => 'a', 'S-02' => 'b2', 'S-03' => 'c'];
$p2 = jrnReadPackage(jiPackage($changed));
$preview2 = jrnPreviewImport($db, $p2, 5);
ji($preview2['counts'] === ['created' => 0, 'updated' => 1, 'unchanged' => 2, 'conflicts' => 0], 'one session is updated');
$stale = jrnReadPackage(str_replace('"id":"S-02",', '"id":"S-02","baseRevision":4,', jiPackage($changed)));
$conflict = jrnPreviewImport($db, $stale, 5);
ji($conflict['counts']['conflicts'] === 1 && $conflict['blocked'] === 'conflicts', 'a stale base revision is held as a conflict');
// A draft saved between preview and commit makes the token invalid.
$other = jrnReadPackage(jiPackage(['S-01' => 'a', 'S-02' => 'b3', 'S-03' => 'c'], ['packageId' => 'synthetic-other']));
jiImport($db, catalogJson(json_decode(jiPackage(['S-01' => 'a', 'S-02' => 'b3', 'S-03' => 'c'], ['packageId' => 'synthetic-other']), true)));
jiRejects(fn () => jrnCommitImport($db, $p2, 5, 'test', $preview2['confirmation'], true), 'TOKEN_PAYLOAD_MISMATCH');
$second = jiImport($db, jiPackage($changed));
ji($second['counts']['updated'] === 1 && $second['definition']['to'] === null, 'the second import updates one draft');
ji(jrnSessionHeads($db, 'synthetic-third')['S-02']['revision'] === 3, 'S-02 is at its third revision');

// Rollback restores the previous drafts and refuses when newer drafts sit on top.
jiRejects(fn () => jrnRollbackImport($db, $first['digest'], 'test'), 'later session draft');
ji(jrnSessionHeads($db, 'synthetic-third')['S-02']['revision'] === 3, 'a refused rollback changes nothing');
$undo = jrnRollbackImport($db, $second['digest'], 'test');
ji($undo['sessions'] === 1 && jrnSessionHeads($db, 'synthetic-third')['S-02']['revision'] === 2, 'the second import is undone');
jiRejects(fn () => jrnRollbackImport($db, $second['digest'], 'test'), 'No active');
$blocked = jrnPreviewImport($db, jrnReadPackage(jiPackage($changed)), 5);
ji($blocked['blocked'] === 'rolled_back' && $blocked['previouslyImported']['rolledBack'] === true, 'a rolled-back package is not imported again as is');
jrnRollbackImport($db, $other['digest'], 'test');
$undoFirst = jrnRollbackImport($db, $first['digest'], 'test');
ji($undoFirst['definitionRestored'] && jrnDefinition($db, 'synthetic-third') === null && jrnSessionHeads($db, 'synthetic-third') === [],
    'undoing the first import removes the journey drafts');
ji((int) $db->query('SELECT COUNT(*) FROM journey_session_revisions')->fetchColumn() === 5, 'revisions stay in history');
ji(array_column(jrnEvents($db, 'synthetic-third'), 'action') === ['import_rollback', 'import_rollback', 'import_rollback',
    'import', 'import', 'import'], 'every import and rollback is in the history');

// Import again under a new package id to continue.
$fresh = static fn (array $texts, string $pkg): string => jiPackage($texts, ['packageId' => $pkg]);
jiImport($db, $fresh($all, 'synthetic-v3'));
$entry = jrnDefinition($db, 'synthetic-third');
ji($entry['revision'] === 2, 'a new definition revision is written');

// Owner edits make new definition revisions and check what was opened.
jiRejects(fn () => jrnMoveSession($db, 'synthetic-third', 'S-01', -1, 2, 'owner'), 'edge');
jiRejects(fn () => jrnMoveSession($db, 'synthetic-third', 'S-02', -1, 1, 'owner'), 'changed after');
jiRejects(fn () => jrnMoveSession($db, 'synthetic-third', 'S-02', -1, 2, 'owner'), 'prerequisite');
$moved = jrnMoveSession($db, 'synthetic-third', 'S-03', -1, 2, 'owner');
ji($moved['revision'] === 3 && array_keys(jrnSessions(jrnDefinition($db, 'synthetic-third')['definition'])) === ['S-01', 'S-03', 'S-02'],
    'a session moves within its phase');
$details = jrnUpdateDetails($db, 'synthetic-third', ['title' => ['ar' => 'اسم جديد', 'en' => 'New name'],
    'description' => ['ar' => 'وصف', 'en' => 'Description'], 'category' => 'worship', 'icon' => 'explore'], 3, 'owner');
ji($details['revision'] === 4 && jrnDefinition($db, 'synthetic-third')['definition']['category'] === 'worship', 'labels change');
jiRejects(fn () => jrnUpdateDetails($db, 'synthetic-third', ['title' => ['ar' => 'x'], 'category' => 'worship'], 4, 'owner'), 'Arabic and English');
$revert = jrnRevertDefinition($db, 'synthetic-third', 2, 4, 'owner');
ji($revert['revision'] === 5 && jrnDefinition($db, 'synthetic-third')['definition']['title']['en'] === 'Synthetic', 'an earlier revision comes back as a new one');
ji(count(jrnDefinitionRevisions($db, 'synthetic-third')) === 5, 'definition history is kept');
jiRejects(fn () => jrnMoveSession($db, JRN_TAFSIR_ID, 'QTJ-002', -1, 0, 'owner'), 'built in');

// Availability settings: checked, recorded, and they release nothing.
jiRejects(fn () => jrnSaveSettings($db, 'synthetic-third', ['enabled' => true, 'homeVisible' => true, 'homePriority' => 5,
    'offline' => true, 'cover' => 'https://elsewhere.example/c.png'], 'owner'), 'cover');
jiRejects(fn () => jrnSaveSettings($db, 'synthetic-third', ['enabled' => true, 'homeVisible' => true, 'homePriority' => 5,
    'offline' => true, 'cover' => '/journey-media/other-journey/cover.webp'], 'owner'), 'cover');
jiRejects(fn () => jrnSaveSettings($db, JRN_TAFSIR_ID, JRN_SETTINGS_DEFAULT, 'owner'), 'own switches');
jiRejects(fn () => jrnSaveSettings($db, 'synthetic-third', ['enabled' => 'yes'] + JRN_SETTINGS_DEFAULT, 'owner'), 'true or false');
ji(jrnSettings($db, 'synthetic-third')['enabled'] === false, 'a journey is off by default');
$saved = jrnSaveSettings($db, 'synthetic-third', ['enabled' => false, 'homeVisible' => true, 'homePriority' => 5,
    'offline' => true, 'cover' => '/journey-media/synthetic-third/cover.webp'], 'owner');
ji($saved['published'] === false && jrnSettings($db, 'synthetic-third')['homePriority'] === 5, 'settings are saved');

// Release: only when nothing is open, as an exact snapshot; staging follows the snapshot.
jiRejects(fn () => jrnRelease($db, 'synthetic-third', 5, true, 'owner'), 'Not ready');
jiRejects(fn () => jrnRelease($db, 'synthetic-third', 5, false, 'owner'), 'explicit confirmation');
foreach (jrnSessionHeads($db, 'synthetic-third') as $id => $head) {
    jrnRecordDecision($db, 'synthetic-third', 'session', $id, $head['revision'], $head['hash'], 'approved', '', 'owner');
}
ji(jrnReadiness($db, 'synthetic-third')['readyForRelease'] === true, 'approved sessions make the journey ready');
jiRejects(fn () => jrnRelease($db, 'synthetic-third', 4, true, 'owner'), 'changed after');
$bundle = jrnStageBundle($db);
ji(json_decode($bundle['files']['catalog.json'], true)['journeys'] === [] && count($bundle['files']) === 1, 'nothing is staged before a release');
$release = jrnRelease($db, 'synthetic-third', 5, true, 'owner');
ji($release['released'] && !$release['deployed'] && count($release['sessions']) === 3, 'the release records three approved sessions');
ji(count(jrnStageBundle($db)['files']) === 1, 'a released journey that is not enabled is not staged');
jrnSaveSettings($db, 'synthetic-third', ['enabled' => true] + jrnSettings($db, 'synthetic-third'), 'owner');
$bundle = jrnStageBundle($db);
$catalog = json_decode($bundle['files']['catalog.json'], true)['journeys'];
ji(count($catalog) === 1 && $catalog[0]['id'] === 'synthetic-third' && $catalog[0]['staged'] === 3
    && $catalog[0]['cover'] === '/journey-media/synthetic-third/cover.webp', 'the catalog lists the released journey');
ji(json_decode($bundle['files']['synthetic-third/definition.json'], true)['publication'] === 'published', 'the staged definition reads published');
ji(json_decode($bundle['files']['synthetic-third/sessions/S-02.json'], true)['documents'][1]['plainText'] === 'Placeholder b',
    'the staged session is the released text');
ji(!isset(json_decode($bundle['files']['synthetic-third/sessions/S-02.json'], true)['source']), 'source ids stay private');
// The public feeds the app reads serve exactly the staged release.
$public = jrnPublicPayload($db, 'journeys', []);
ji(count($public['journeys']) === 1 && $public['journeys'][0]['id'] === 'synthetic-third'
    && $public['journeys'][0]['definition']['publication'] === 'published' && !isset($public['journeys'][0]['staged']),
    'the public catalog carries the released definition');
$one = jrnPublicPayload($db, 'journey-session', ['journey' => 'synthetic-third', 'session' => 'S-02']);
ji($one['documents'][1]['plainText'] === 'Placeholder b' && !isset($one['source']), 'the public session is the released text');
ji(jrnPublicPayload($db, 'journey-session', ['journey' => 'synthetic-third', 'session' => '../S-02']) === null
    && jrnPublicPayload($db, 'journey-session', ['journey' => 'synthetic-third', 'session' => 'S-99']) === null
    && jrnPublicPayload($db, 'journey-session', ['journey' => 'other', 'session' => 'S-02']) === null
    && jrnPublicPayload($db, 'journey-session', ['journey' => ['x'], 'session' => 'S-02']) === null
    && jrnPublicPayload($db, 'other', []) === null, 'unknown or malformed requests get nothing');
// A newer draft does not reach the public files until it is reviewed and released again.
jiImport($db, $fresh(['S-01' => 'a', 'S-02' => 'b-new', 'S-03' => 'c'], 'synthetic-v4'));
$bundle = jrnStageBundle($db);
ji(json_decode($bundle['files']['synthetic-third/sessions/S-02.json'], true)['documents'][1]['plainText'] === 'Placeholder b',
    'an unreviewed newer draft is not staged');
$head = jrnSessionHeads($db, 'synthetic-third')['S-02'];
jrnRecordDecision($db, 'synthetic-third', 'session', 'S-02', $head['revision'], $head['hash'], 'approved', '', 'owner');
ji(jrnPublicPayload($db, 'journey-session', ['journey' => 'synthetic-third', 'session' => 'S-02']) === $one,
    'approving another version leaves the released words live and the new ones private');
jrnRecordDecision($db, 'synthetic-third', 'session', 'S-02', $head['revision'], $head['hash'], 'changes_requested', 'Fix', 'owner');
$bundle = jrnStageBundle($db);
ji(!isset($bundle['files']['synthetic-third/sessions/S-02.json']) && $bundle['held'][0]['sessionId'] === 'S-02',
    'a session without a standing approval is held back');
ji(jrnPublicPayload($db, 'journeys', [])['journeys'] === []
    && jrnPublicPayload($db, 'journey-session', ['journey' => 'synthetic-third', 'session' => 'S-01']) === null,
    'a journey with a held session is withheld whole from the public feeds');
jrnRecordDecision($db, 'synthetic-third', 'session', 'S-02', $head['revision'], $head['hash'], 'approved', '', 'owner');
ji(jrnPublicPayload($db, 'journeys', [])['journeys'] === [],
    'approving different text cannot restore a held release');
$withdrawn = jrnWithdraw($db, 'synthetic-third', true, 'owner');
ji($withdrawn['withdrawn'] && jrnCurrentRelease($db, 'synthetic-third') === null, 'the release is withdrawn');
ji(json_decode(jrnStageBundle($db)['files']['catalog.json'], true)['journeys'] === [], 'a withdrawn journey leaves the catalog');
jiRejects(fn () => jrnWithdraw($db, 'synthetic-third', true, 'owner'), 'no release');

// Calendar editions follow the app's Umm al-Qura calendar and corrections.
$calendar = ['id' => 'synthetic-season', 'version' => 1, 'title' => ['ar' => 'موسم', 'en' => 'Season'], 'category' => 'season',
    'publication' => 'draft', 'plans' => [['id' => 'year', 'strategy' => 'conditional-calendar']], 'phases' => [
        ['id' => 'before', 'sessions' => [['id' => 'B-01', 'anchor' => ['event' => 'ramadan-start', 'offsetDays' => -1]]]],
        ['id' => 'during', 'sessions' => [['id' => 'D-01', 'anchor' => ['event' => 'ramadan-start', 'offsetDays' => 0]],
            ['id' => 'D-30', 'anchor' => ['event' => 'ramadan-start', 'offsetDays' => 29, 'condition' => 'month-has-30-days']]]],
        ['id' => 'after', 'sessions' => [['id' => 'A-01', 'anchor' => ['event' => 'eid-al-fitr', 'offsetDays' => 0, 'unlock' => 'eve']]]]]];
$calendar = jrnParseDefinition($calendar);
ji(jrnValidateDefinition($calendar) === [], 'the synthetic calendar journey is valid');
$edition = jrnCalendarEdition($calendar, 1447);
$dates = array_column($edition['sessions'], 'date', 'id');
ji($edition['months']['1447-09']['start'] === '2026-02-18' && $dates['B-01'] === '2026-02-17' && $dates['D-01'] === '2026-02-18',
    'Ramadan 1447 starts on the Umm al-Qura date');
ji($edition['months']['1447-09']['length'] === 30 && $dates['A-01'] === '2026-03-20', 'Eid follows a 30-day month');
$byId = array_column($edition['sessions'], null, 'id');
ji($byId['D-30']['applies'] && $byId['D-30']['mayNotApply'] && $byId['A-01']['onEidDay'], 'the 30th day may not apply until confirmed');
ji($byId['A-01']['opens'] === 'maghrib of 2026-03-19', 'an eve session opens the evening before');
$short = jrnCalendarEdition($calendar, 1447, ['1447-09' => ['shift' => 1, 'length' => 29]]);
$byId = array_column($short['sessions'], null, 'id');
ji($byId['D-01']['date'] === '2026-02-19' && !$byId['D-30']['applies'] && !$byId['D-30']['mayNotApply']
    && $byId['A-01']['date'] === '2026-03-20' && $short['sessionsByPhase']['during'] === 1, 'a confirmed 29-day month skips day 30');
jiRejects(fn () => jrnCalendarEdition($calendar, 1448, ['1448-09' => ['shift' => 2]]), 'shift');
jiRejects(fn () => jrnCalendarEdition(jiDefinition(), 1448), 'not calendar-based');

// MCP: the granted key previews and saves drafts with the owner's confirmation, and reads the rest.
putenv('MADAR_JOURNEYS_MCP_KEY_IDS=9');
$json = $fresh(['S-01' => 'a', 'S-02' => 'b-mcp', 'S-03' => 'c'], 'synthetic-mcp');
$valid = jrnAgentCall($db, ['id' => 9], 'journeys_validate_package', ['package' => $json])['data'] ?? null;
$call = static fn (string $tool, array $args) => jrnAgentCall($db, ['id' => 9], $tool, $args);
$out = $call('journeys_preview_package_draft', ['package' => $json]);
$preview = $out['structuredContent'] ?? $out;
$token = $preview['confirmation'] ?? ($preview['data']['confirmation'] ?? null);
ji(is_string($token), 'the MCP preview returns a token');
jiRejects(fn () => $call('journeys_save_package_draft', ['package' => $json, 'confirmation' => $token, 'ownerConfirmed' => false]), 'blocked');
$call('journeys_save_package_draft', ['package' => $json, 'confirmation' => $token, 'ownerConfirmed' => true]);
ji(jrnSessionDraft($db, 'synthetic-third', 'S-02')['documents'][1]['plainText'] === 'Placeholder b-mcp', 'the MCP save stored a draft');
foreach (['journeys_package_history' => ['journeyId' => 'synthetic-third'], 'journeys_missing_references' => ['journeyId' => 'synthetic-third'],
    'journeys_media_availability' => ['journeyId' => 'synthetic-third'], 'journeys_availability' => ['journeyId' => 'synthetic-third'],
    'journeys_preview_calendar_edition' => ['journeyId' => JRN_TAFSIR_ID, 'hijriYear' => 1448]] as $tool => $args) {
    if ($tool === 'journeys_preview_calendar_edition') {
        jiRejects(fn () => $call($tool, $args), 'not calendar-based');
        continue;
    }
    $call($tool, $args);
}
jiRejects(fn () => $call('journeys_search_references', ['query' => 'x']), 'query');
jiRejects(fn () => $call('journeys_search_references', ['query' => 'test', 'kind' => 'media']), 'kind');
putenv('MADAR_JOURNEYS_MCP_KEY_IDS');

// Dashboard: owner-only actions with their own confirmations, and the views render.
$_POST = ['journey' => 'synthetic-third', 'owner_confirmed' => 'yes'];
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_release'), 'لمالك الموقع');
putenv('MADAR_JOURNEYS_ADMIN=1');
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'editor'], 'jrn_settings'), 'لمالك الموقع');
$_POST = ['journey' => 'synthetic-third'];
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_withdraw'), 'افتح الصفحة من جديد');
$_POST = ['journey' => 'synthetic-third', 'expected' => '1', 'token' => str_repeat('a', 48)];
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_withdraw'), 'علامة التأكيد');
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_release'), 'علامة التأكيد');
$_POST = ['journey' => 'synthetic-third'];
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_import_rollback'), 'تأكيدك');
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_import_preview'), 'ارفع');
$_POST = ['journey' => 'synthetic-third', 'enabled' => 'yes', 'home_visible' => 'yes', 'home_priority' => '7', 'offline' => 'yes', 'cover' => '', 'base' => jrnControlRevision($db, 'synthetic-third'), 'draft_token' => ''];
$liveBefore = jrnSettings($db, 'synthetic-third');
$result = jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_settings');
ji($result['draft'] === true && jrnSettings($db, 'synthetic-third') === $liveBefore && jrnControlDraft($db, 'synthetic-third')['body']['homePriority'] === 7
    && jrnAdminNotice('jrn_settings', $result) !== '', 'the settings form saves a private draft and changes nothing live');
$_POST = ['journey' => 'synthetic-third', 'expected' => '1', 'session' => 'S-02', 'step' => 'up'];
jiRejects(fn () => jrnAdminAction($db, ['id' => 1, 'role' => 'owner'], 'jrn_move'), 'changed after');
$_POST = [];
foreach (['review', 'manage', 'import'] as $view) {
    $_GET = ['journey' => 'synthetic-third', 'view' => $view];
    ob_start();
    jrnAdminView($db);
    $html = (string) ob_get_clean();
    ji(str_contains($html, 'synthetic-third') || str_contains($html, 'رحلة تجريبية'), "the $view view renders");
    ji(!str_contains($html, '<script'), "the $view view has no script");
}
ob_start();
jrnAdminView($db, jrnPreviewImport($db, jrnReadPackage($fresh(['S-01' => '<b>x</b>'], 'synthetic-html')), -1));
$html = (string) ob_get_clean();
ji(str_contains($html, 'حفظ المسودات') && !str_contains($html, '<b>x</b>'), 'the import preview renders and escapes');
putenv('MADAR_JOURNEYS_ADMIN');
$_GET = [];

// The added tables are part of the export and the schema rollback.
$tables = array_keys(jrnExport($db)['tables']);
foreach (['journey_imports', 'journey_settings', 'journey_releases', 'journey_events'] as $table) {
    ji(in_array($table, $tables, true), "$table is exported");
}
ji(count(jrnRollbackSchema($db, true)) === count(JRN_TABLES), 'the schema rollback drops the added tables too');

echo "journeys import tests passed\n";
