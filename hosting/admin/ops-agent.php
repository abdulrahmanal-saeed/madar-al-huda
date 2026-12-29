<?php
declare(strict_types=1);

require_once __DIR__ . '/ops-inbox-view.php';
require_once __DIR__ . '/app-errors-view.php';

/*
 * What is wrong with the project, for a connected assistant (Claude or ChatGPT): the parts of the project, the open events of the inbox and the errors
 * of people's phones. Reading gives what the dashboard shows the owner, and never a support message, who wrote it, or anything about a person. The one
 * thing it may write is that an issue was dealt with, taken or opened again, after the owner said yes. It mends nothing by itself.
 */

const OPS_AGENT_MARKS = ['taken', 'solved', 'reopened'];

/** Kind => where an assistant can go on from. */
const OPS_AGENT_NEXT = [
    'app_errors' => 'The fault is in the source code of the mobile app. A fix reaches people with a new Google Play version, which the owner releases.',
    'lesson_file' => 'academy_list_missing_media names the files; academy_media_import_from_drive brings one for a lesson that is not published. The owner uploads the others.',
    'review_agent' => 'The owner decides on the page ChatGPT and Claude.', 'review_fiqh' => 'fiqh_list_drafts shows them. The owner publishes.',
    'tickets' => 'The owner reads and answers them in the dashboard. Their words are not available here.', 'deploy' => 'Look at the last GitHub run and at the files on the page of releases.',
    'cloud_job' => 'The owner checks the connection and the free space of Google Drive.', 'health' => 'See the facts of this part. For the academy: academy_error_report and academy_validate_relationships.',
];

function opsAgentTools(): array
{
    return [
        ['name' => 'issues_list', 'description' => 'What is wrong with the project now: the state of each part (site, database, accounts, academy, files, backups, jobs), the open events of the follow-up inbox, and the errors that happened on users’ phones. Start here when the owner asks what is broken. Then call issue_get for one of them.',
            'inputSchema' => ['type' => 'object', 'properties' => ['solved' => ['type' => 'boolean', 'description' => 'true: the closed ones instead of the open ones.']], 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'issue_get', 'description' => 'Everything known about one issue from issues_list: for an app error its type, message, place in the code, stack, builds and phone models; for an event its history, facts and the next step.',
            'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'maxLength' => 60]], 'required' => ['id'], 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'issue_mark', 'description' => 'Record that an issue was taken, solved or opened again. It mends nothing: mark it solved only after the cause was really dealt with, and only after the owner said yes. Write in the note what was done. A solved app error comes back by itself if a newer build has it; an event comes back if its cause is still there after a day.',
            'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'maxLength' => 60], 'mark' => ['type' => 'string', 'enum' => OPS_AGENT_MARKS], 'times' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Needed for solved: the number of times issue_get gave, so that a fault that came again since is not closed unseen.'], 'note' => ['type' => 'string', 'maxLength' => 200], 'ownerConfirmed' => ['type' => 'boolean']],
                'required' => ['id', 'mark', 'ownerConfirmed'], 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true]],
    ];
}

function opsAgentTime(mixed $at): ?string { return $at === null || (int) $at <= 0 ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $at); }

function opsAgentError(array $r, bool $whole = false): array
{
    $lines = static fn (string $v): array => $v === '' ? [] : explode("\n", $v);
    return ['id' => 'error:' . $r['key'], 'kind' => 'app_error', 'state' => $r['done_at'] === null ? 'open' : 'solved', 'type' => $r['type'], 'message' => $r['message'], 'place' => $r['place'], 'times' => (int) $r['n'], 'builds' => $lines($r['builds']), 'lastAt' => opsAgentTime($r['last_at'])]
        + ($whole ? ['firstAt' => opsAgentTime($r['first_at']), 'phones' => $lines($r['devices']), 'stack' => $lines($r['stack']), 'solvedAt' => opsAgentTime($r['done_at']), 'next' => OPS_AGENT_NEXT['app_errors']] : []);
}

function opsAgentEvent(array $e): array
{
    [$title, $means, $step] = opsEventText($e);
    return ['id' => 'event:' . $e['id'], 'kind' => $e['kind'], 'state' => ['open' => 'open', 'acked' => 'taken', 'resolved' => 'solved', 'notice' => 'news'][$e['state']], 'severity' => $e['severity'], 'title' => $title, 'means' => trim($means), 'nextStep' => $step, 'times' => $e['n'], 'lastAt' => opsAgentTime($e['last_at'])];
}

function opsAgentPart(array $c, string $part): array
{
    $facts = [];
    foreach ($c['facts'] ?? [] as $k => $v) if (isset(OPS_FACTS[$k])) $facts[$k] = OPS_FACTS[$k][2] === 't' ? opsAgentTime($v) : $v;
    return ['part' => $part, 'name' => m2L(...(OPS_SOURCE_NAMES[$part][0] ?? [$part, $part])), 'state' => $c['state'], 'reason' => opsReason((string) $c['code']), 'readAt' => opsAgentTime($c['at'] ?? null), 'facts' => $facts];
}

function opsAgentCall(PDO $db, array $key, string $tool, array $args, ?int $now = null): array
{
    if (!opsEnabled()) throw new AgentError('Project follow-up is switched off on this server.');
    $now ??= time();
    // The connector belongs to the owner, so it sees the places the owner sees. 0: no person took part.
    $viewer = ['id' => 0, 'role' => 'owner', 'username' => agentActor($key), 'denied' => []];
    opsTables($db); opsInboxTables($db); appErrorTables($db);
    if ($tool === 'issues_list') {
        $solved = ($args['solved'] ?? false) === true;
        opsInboxFresh($db, $now);
        $errors = $db->query('SELECT * FROM app_errors WHERE done_at IS ' . ($solved ? 'NOT ' : '') . 'NULL ORDER BY last_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
        // The errors of phones are told one by one, so the event that counts them would only repeat them.
        $events = array_values(array_filter(opsEvents($db, $viewer, ['state' => $solved ? 'resolved' : 'needs'] + opsFilterClean([]), $now, null, 100), static fn (array $e): bool => $e['kind'] !== 'app_errors'));
        $cards = opsCards($db, $now);
        $parts = [];
        foreach ($cards as $part => $c) $parts[] = opsAgentPart($c, $part);
        return ['overall' => opsOverall($cards), 'events' => array_map(opsAgentEvent(...), $events), 'appErrors' => array_map(static fn (array $r): array => opsAgentError($r), $errors), 'parts' => $parts];
    }
    [$what, $id] = [...explode(':', is_string($args['id'] ?? null) ? $args['id'] : '', 2), ''];
    $error = null; $event = null;
    if ($what === 'error' && preg_match('/^[0-9a-f]{32}$/D', $id) === 1) {
        $q = $db->prepare('SELECT * FROM app_errors WHERE key = ?'); $q->execute([$id]);
        $error = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($what === 'event' && preg_match('/^[1-9]\d{0,15}$/D', $id) === 1) $event = opsEvent($db, $viewer, (int) $id);
    if ($error === null && $event === null) throw new AgentError('No such issue. Use an id from issues_list.');

    if ($tool === 'issue_get') {
        if ($error !== null) return opsAgentError($error, true);
        $q = $db->prepare('SELECT at, did, detail FROM ops_event_log WHERE event = ? ORDER BY id DESC LIMIT 20'); $q->execute([$event['id']]);
        $out = opsAgentEvent($event) + ['firstAt' => opsAgentTime($event['first_at']), 'causeStillThere' => $event['cause'] === 1, 'next' => OPS_AGENT_NEXT[$event['kind']] ?? null,
            'history' => array_map(static fn (array $l): array => ['at' => opsAgentTime($l['at']), 'did' => $l['did'], 'note' => $l['did'] === 'resolved' ? $l['detail'] : ''], $q->fetchAll(PDO::FETCH_ASSOC))];
        if ($event['kind'] === 'health' && isset(OPS_SOURCES[$event['subject']])) $out['part'] = opsAgentPart(opsCards($db, $now)[$event['subject']], $event['subject']);
        if ($event['kind'] === 'app_errors') $out['appErrors'] = array_map(static fn (array $r): array => opsAgentError($r), $db->query('SELECT * FROM app_errors WHERE done_at IS NULL ORDER BY last_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC));
        return $out;
    }

    if (($args['ownerConfirmed'] ?? false) !== true) throw new AgentError('Tell the owner which issue and what was done, and ask first.');
    $mark = $args['mark'] ?? null;
    if (!in_array($mark, OPS_AGENT_MARKS, true)) throw new AgentError('mark is one of: ' . implode(', ', OPS_AGENT_MARKS) . '.');
    $note = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', is_string($args['note'] ?? null) ? $args['note'] : ''));
    if (mb_strlen($note) > 200) throw new AgentError('The note is longer than 200 characters.');
    if ($mark === 'solved' && ($error === null ? $event['state'] !== 'resolved' : $error['done_at'] === null)) {
        if (!is_int($args['times'] ?? null)) throw new AgentError('times is needed: the number issue_get gave.');
        if ($args['times'] !== (int) ($error ?? $event)['n']) throw new AgentError('It happened again since you read it. Call issue_get, tell the owner, and ask again.');
    }
    if ($error !== null) {
        if ($mark === 'taken') throw new AgentError('An app error is solved or reopened; it is not taken.');
        $done = $mark === 'solved';
        if (($error['done_at'] !== null) !== $done) {
            $db->prepare('UPDATE app_errors SET done_at = ?, done_build = ? WHERE key = ?')->execute([$done ? $now : null, $done ? max(array_map('intval', explode("\n", (string) $error['builds']))) : (int) $error['done_build'], $id]);
            audit($db, agentActor($key), $done ? 'ops_error_done' : 'ops_error_open', 'app_errors', $error['type'] . ($note === '' ? '' : ' · ' . $note));
        }
        return ['id' => $args['id'], 'state' => $done ? 'solved' : 'open'];
    }
    [$from, $to, $did, $action] = ['taken' => [['open'], 'acked', 'acked', 'ops_event_ack'], 'solved' => [['open', 'acked'], 'resolved', 'resolved', 'ops_event_resolve'], 'reopened' => [['resolved'], 'open', 'reopened', 'ops_event_reopen']][$mark];
    if ($event['state'] !== $to) {
        if (!in_array($event['state'], $from, true)) throw new AgentError('This issue is ' . opsAgentEvent($event)['state'] . ' now.');
        $db->prepare('UPDATE ops_events SET state = ?, resolved_at = ?, resolved_by = ?, episodes = episodes + ? WHERE id = ?')->execute([$to, $mark === 'solved' ? $now : null, $mark === 'solved' ? 0 : null, $mark === 'reopened' ? 1 : 0, $event['id']]);
        // The history names the assistant, as nobody signed in did this.
        opsEventLog($db, $event['id'], 0, $did, $now, mb_substr(agentActor($key) . ($note === '' ? '' : ': ' . $note), 0, 300));
        audit($db, agentActor($key), $action, 'ops_inbox', 'event ' . $event['id'] . ($note === '' ? '' : ' · ' . $note));
    }
    return ['id' => $args['id'], 'state' => $mark === 'reopened' ? 'open' : $mark, 'causeStillThere' => $event['cause'] === 1];
}
