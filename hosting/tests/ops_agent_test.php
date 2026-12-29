<?php
declare(strict_types=1);
require __DIR__ . '/ops_inbox_test.php';

/* The follow-up tools of the connector: what is broken, one issue whole, and marking it with the owner's yes. Made-up rows in the database of the inbox test. */

function oa(bool $ok, string $what): void { if (!$ok) throw new RuntimeException('FAILED: ' . $what); }
function oaNo(callable $work, string $says): void { try { $work(); } catch (AgentError $e) { oa(str_contains($e->getMessage(), $says), "$says: " . $e->getMessage()); return; } throw new RuntimeException("FAILED, not refused: $says"); }

auditTable($db); agentTables($db); agentLimitsMigrate($db); appErrorTables($db);
agentKeyCreate($db, 'synthetic', ['rate' => 300, 'concurrent' => 2, 'large' => false, 'scope' => 'draft_write']);
$key = $db->query('SELECT * FROM agent_keys')->fetch(PDO::FETCH_ASSOC);
$now = 1799000000;
$call = static fn (string $tool, array $args = [], ?int $at = null): array => opsAgentCall($db, $key, $tool, $args, $at ?? $now);
$db->exec('DELETE FROM ops_events; DELETE FROM app_errors');
$fault = ['type' => 'MissingPluginException', 'message' => 'No implementation found for method plan', 'place' => 'package:madar/a.dart 10', 'stack' => ['one', 'two'], 'build' => 13, 'device' => 'Phone X · API 34'];
appErrorKeep($db, $fault, 'sender', $now - 60);
$db->exec("CREATE TABLE IF NOT EXISTS reports(id INTEGER PRIMARY KEY, message TEXT)");
$look($now, [opsFound('cloud_job:backup_db', 'attention', ['a'], '', 'backup_db')]);
$look($now, [opsFound('tickets', 'urgent', ['1.1'], '3')], 'tickets');
$look($now, [opsFound('app_errors', 'attention', ['k'], '1')], 'app_errors');
$quiet($now);

// The list: parts, events and errors, and the counting event is not repeated beside them.
$list = $call('issues_list');
oa(array_column($list['events'], 'kind') === ['tickets', 'cloud_job'], 'open events, the pressing first: ' . json_encode(array_column($list['events'], 'kind')));
oa(count($list['appErrors']) === 1 && $list['appErrors'][0]['message'] === $fault['message'] && $list['appErrors'][0]['builds'] === ['13'] && !isset($list['appErrors'][0]['stack']), 'the error of the phones, in short');
oa(count($list['parts']) === count(OPS_SOURCES) && in_array($list['overall'], OPS_STATES, true), 'every part of the project');

// One issue whole.
$error = $call('issue_get', ['id' => $list['appErrors'][0]['id']]);
oa($error['stack'] === ['one', 'two'] && $error['phones'] === ['Phone X · API 34'] && str_contains($error['next'], 'Google Play'), 'an error with its stack');
$tickets = $call('issue_get', ['id' => $list['events'][0]['id']]);
oa($tickets['causeStillThere'] && $tickets['times'] === 1 && str_contains($tickets['next'], 'not available'), 'an event, and no words of a message');
foreach (['', 'event:999999', 'error:' . str_repeat('0', 32), 'event:1 OR 1=1', 'x:1'] as $bad) oaNo(static fn () => $call('issue_get', ['id' => $bad]), 'No such issue');

// Marking needs a yes, says who did it, and mends nothing.
$cloud = $list['events'][1]['id'];
oaNo(static fn () => $call('issue_mark', ['id' => $cloud, 'mark' => 'solved']), 'ask first');
oaNo(static fn () => $call('issue_mark', ['id' => $cloud, 'mark' => 'deleted', 'ownerConfirmed' => true]), 'mark is one of');
oaNo(static fn () => $call('issue_mark', ['id' => $cloud, 'mark' => 'reopened', 'ownerConfirmed' => true, 'note' => str_repeat('x', 201)]), 'longer than 200');
$call('issue_mark', ['id' => $cloud, 'mark' => 'taken', 'ownerConfirmed' => true]);
$seen = $call('issue_get', ['id' => $cloud])['times'];
oaNo(static fn () => $call('issue_mark', ['id' => $cloud, 'mark' => 'solved', 'ownerConfirmed' => true]), 'times is needed');
$db->exec('UPDATE ops_events SET n = n + 1 WHERE id = ' . (int) substr($cloud, 6));
oaNo(static fn () => $call('issue_mark', ['id' => $cloud, 'mark' => 'solved', 'times' => $seen, 'ownerConfirmed' => true]), 'happened again');
oa($call('issue_get', ['id' => $cloud])['state'] === 'taken', 'a fault that came again stays open');
$done = $call('issue_mark', ['id' => $cloud, 'mark' => 'solved', 'times' => $seen + 1, 'ownerConfirmed' => true, 'note' => "ربط الحساب\nمن جديد"]);
oa($done['state'] === 'solved' && $done['causeStillThere'] && $event('cloud_job:backup_db')['state'] === 'resolved', 'closed, and honest about the cause');
oa($call('issue_mark', ['id' => $cloud, 'mark' => 'solved', 'ownerConfirmed' => true])['state'] === 'solved', 'twice is once');
oa(str_contains($call('issue_get', ['id' => $cloud])['history'][0]['note'], 'synthetic: ربط الحساب من جديد'), 'the history names the assistant');
oa(str_contains($view($owner, $now + 5, ['event' => substr($cloud, 6)]), 'synthetic: ربط الحساب من جديد'), 'and the page shows it');
oa((int) $db->query("SELECT COUNT(*) FROM audit WHERE detail LIKE '%ربط الحساب%'")->fetchColumn() === 1, 'and the audit log has it once');
oa(array_column($call('issues_list', ['solved' => true])['events'], 'id') === [$cloud], 'the closed ones are asked for');
$call('issue_mark', ['id' => $cloud, 'mark' => 'reopened', 'ownerConfirmed' => true]);
oa($event('cloud_job:backup_db')['state'] === 'open' && $event('cloud_job:backup_db')['episodes'] === 2, 'opened again');

// An error of the app: solved for the builds seen, back with a newer one.
oaNo(static fn () => $call('issue_mark', ['id' => $error['id'], 'mark' => 'solved', 'times' => $error['times'] + 1, 'ownerConfirmed' => true]), 'happened again');
$call('issue_mark', ['id' => $error['id'], 'mark' => 'solved', 'times' => $error['times'], 'ownerConfirmed' => true]);
appErrorKeep($db, $fault, 'sender', $now + 1); oa($call('issue_get', ['id' => $error['id']])['state'] === 'solved', 'an old build does not bring it back');
appErrorKeep($db, ['build' => 14] + $fault, 'sender', $now + 2); oa($call('issue_get', ['id' => $error['id']])['state'] === 'open', 'a newer build does');
oaNo(static fn () => $call('issue_mark', ['id' => $error['id'], 'mark' => 'taken', 'ownerConfirmed' => true]), 'not taken');

// The inbox itself names the errors, and a closed event does not.
$page = $view($owner, $now + 5);
oa(str_contains($page, 'ops-inside') && str_contains($page, 'No implementation found for method plan'), 'the faults are named in the list');
// Through the connector's own door: the tools are offered, and off when the follow-up is off.
$tools = array_column(agentTools('dashboard'), null, 'name');
oa($tools['issues_list']['annotations']['readOnlyHint'] && $tools['issue_get']['annotations']['readOnlyHint'] && !$tools['issue_mark']['annotations']['readOnlyHint'] && in_array('issue_mark', M1_AGENT_WRITES, true), 'two read, one writes');
oa(isset(agentCall($db, $key, 'issues_list', [])['parts']), 'the connector reaches them');
putenv('MADAR_M7=0'); oaNo(static fn () => $call('issues_list'), 'switched off'); putenv('MADAR_M7=1');
echo "ops agent: ok\n";
