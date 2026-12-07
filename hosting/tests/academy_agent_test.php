<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/sections.php';
require __DIR__ . '/../admin/library-media.php';
require __DIR__ . '/../admin/agent.php';
require __DIR__ . '/../admin/storage.php';

/* Academy MCP tools. Synthetic placeholder text only. */
function aca(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acaRejects(callable $f, string $c): void
{
    try { $f(); } catch (AgentError $e) { aca(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$key = ['id' => 7, 'label' => 'synthetic'];
$call = static fn (string $tool, array $args = []): array => academyAgentCall($db, $key, $tool, $args);
$lesson = static fn (string $id, string $t = 'نص'): array => ['kind' => 'lesson', 'body' => ['id' => $id,
    'title' => ['ar' => 'عنوان', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => $t]]]]];
$payload = ['format' => ACADEMY_PACKAGE_FORMAT, 'items' => [$lesson('FND-AQD-01'), $lesson('FND-AQD-02')],
    'media' => [['lessonId' => 'FND-AQD-01', 'language' => 'ar', 'type' => 'audio']]];

// The tool list: names are exactly the allowed set, none can approve or publish.
$names = array_column(academyAgentTools(), 'name');
aca($names === ['academy_contract', 'academy_overview', 'academy_list_items', 'academy_get_item', 'academy_list_revisions', 'academy_validate_package',
    'academy_preview_import', 'academy_commit_import', 'academy_export', 'academy_import_status', 'academy_list_missing_media', 'academy_list_relationships', 'academy_review_queue'], 'tool names');
foreach ($names as $name) aca(!preg_match('/approve|publish|withdraw|delete/', $name), "{$name} must not review or publish");
aca(in_array('academy_preview_import', array_column(agentTools(), 'name'), true), 'registered with the MCP server');
foreach (academyAgentTools() as $tool) {
    aca(($tool['inputSchema']['additionalProperties'] ?? true) === false, $tool['name'] . ' closes its schema');
    aca(isset($tool['annotations']['readOnlyHint']), $tool['name'] . ' declares read-only or not');
}
aca(academyAgentTools()[7]['annotations']['readOnlyHint'] === false && academyAgentTools()[6]['annotations']['readOnlyHint'] === true, 'only commit writes');

// Contract and key checks.
aca($call('academy_contract')['format'] === ACADEMY_PACKAGE_FORMAT, 'contract');
acaRejects(fn() => academyAgentCall($db, ['id' => 0], 'academy_overview', []), 'key');
acaRejects(fn() => $call('academy_overview', ['extra' => 1]), 'arguments');
acaRejects(fn() => $call('academy_get_item', ['kind' => 'lesson']), 'arguments');
acaRejects(fn() => $call('academy_nonsense'), 'Unknown');
acaRejects(fn() => $call('academy_list_items', ['kind' => 'lesson', 'limit' => 99]), 'pagination');

// Validate touches nothing.
$v = $call('academy_validate_package', ['payload' => $payload]);
aca($v['valid'] === true && count($v['records']) === 2, 'valid package');
$bad = $payload; $bad['items'][] = ['kind' => 'lesson', 'body' => ['id' => 'nope']];
$vb = $call('academy_validate_package', ['payload' => $bad]);
aca($vb['valid'] === false && $vb['records'][2]['errors'] !== [], 'invalid record found');
aca((int) $db->query('SELECT COUNT(*) FROM academy_items')->fetchColumn() === 0, 'validate saves nothing');

// Preview gives a token and saves nothing; commit needs it.
$p = $call('academy_preview_import', ['payload' => $payload]);
aca($p['saved'] === false && $p['created'] === 2 && preg_match('/^[a-f0-9]{64}$/', $p['confirmation']) === 1, 'preview');
aca((int) $db->query('SELECT COUNT(*) FROM academy_items')->fetchColumn() === 0, 'preview saves nothing');
acaRejects(fn() => $call('academy_commit_import', ['payload' => $payload, 'confirmation' => $p['confirmation']]), 'arguments');
acaRejects(fn() => $call('academy_commit_import', ['payload' => $payload, 'confirmation' => $p['confirmation'], 'ownerConfirmed' => false]), 'owner');
acaRejects(fn() => $call('academy_commit_import', ['payload' => $payload, 'confirmation' => str_repeat('0', 64), 'ownerConfirmed' => true]), 'stale');
$other = $payload; $other['items'][0] = $lesson('FND-AQD-01', 'مختلف');
acaRejects(fn() => $call('academy_commit_import', ['payload' => $other, 'confirmation' => $p['confirmation'], 'ownerConfirmed' => true]), 'stale');
$c = $call('academy_commit_import', ['payload' => $payload, 'confirmation' => $p['confirmation'], 'ownerConfirmed' => true]);
aca($c['saved'] === true && $c['published'] === false && $c['created'] === 2, 'commit');
aca((int) $db->query("SELECT COUNT(*) FROM academy_items WHERE status <> 'draft'")->fetchColumn() === 0, 'drafts only');

// A token from another key is useless; a token for state that changed is stale.
$otherKey = ['id' => 8, 'label' => 'other'];
$p2 = $call('academy_preview_import', ['payload' => $payload]);
acaRejects(fn() => academyAgentCall($db, $otherKey, 'academy_commit_import', ['payload' => $payload, 'confirmation' => $p2['confirmation'], 'ownerConfirmed' => true]), 'stale');
$p3 = $call('academy_preview_import', ['payload' => $other]);
$db->prepare('UPDATE academy_items SET revision = revision WHERE id = ?')->execute(['FND-AQD-01']);
$call('academy_commit_import', ['payload' => $other, 'confirmation' => $p3['confirmation'], 'ownerConfirmed' => true]);
acaRejects(fn() => $call('academy_commit_import', ['payload' => $other, 'confirmation' => $p3['confirmation'], 'ownerConfirmed' => true]), 'stale');

// Limits on size.
$many = $payload; $many['items'] = array_fill(0, ACADEMY_AGENT_MAX_ITEMS + 1, $lesson('FND-AQD-03'));
acaRejects(fn() => $call('academy_preview_import', ['payload' => $many]), 'Too many');
acaRejects(fn() => $call('academy_preview_import', ['payload' => ['format' => 'x', 'items' => []]]), 'format');

// Reads.
$o = $call('academy_overview');
aca($o['levels']['FND']['lessons'] === 2 && $o['levels']['FND']['planned'] === 80 && $o['levels']['ADV']['planned'] === 159 && $o['missingMedia'] === 1, 'overview');
$l = $call('academy_list_items', ['kind' => 'lesson', 'level' => 'FND']);
aca($l['total'] === 2 && $l['items'][0]['id'] === 'FND-AQD-01' && $l['items'][0]['status'] === 'draft', 'list');
aca($call('academy_list_items', ['kind' => 'lesson', 'level' => 'INT'])['total'] === 0, 'list filter');
$g = $call('academy_get_item', ['kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca($g['revision'] === 2 && $g['record']['id'] === 'FND-AQD-01' && $g['history'] !== [], 'get');
aca(count($call('academy_list_revisions', ['kind' => 'lesson', 'id' => 'FND-AQD-01'])['revisions']) === 2, 'revisions');
acaRejects(fn() => $call('academy_get_item', ['kind' => 'lesson', 'id' => 'FND-AQD-77']), 'not found');
$e = $call('academy_export', ['level' => 'FND', 'limit' => 1]);
aca($e['total'] === 2 && count($e['package']['items']) === 1 && $e['package']['items'][0]['baseRevision'] === 2, 'export with revision tokens');
$status = $call('academy_import_status');
aca(count($status['batches']) >= 1, 'history');
$one = $call('academy_import_status', ['batch' => $status['batches'][0]['id']]);
aca($one['items'] !== [], 'one batch');
aca(count($call('academy_list_missing_media')['missing']) === 1 && $call('academy_list_missing_media', ['level' => 'INT'])['missing'] === [], 'missing media');
aca($call('academy_review_queue')['total'] === 2, 'review queue');

echo "Academy agent tests passed\n";
