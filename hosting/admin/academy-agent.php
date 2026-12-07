<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-import.php';
require_once __DIR__ . '/agent-limits.php';

/*
 * MCP tools for the Academy. They read, validate, preview and save DRAFTS.
 * Review, approval, publication and withdrawal are human steps in the
 * dashboard and have no tool here, so an AI assistant can never approve or
 * publish religious content. Nothing here writes lesson text by itself: the
 * assistant only moves what the owner's documents already contain.
 */

const ACADEMY_AGENT_MAX_ITEMS = 100;
const ACADEMY_AGENT_MAX_BYTES = 1048576;
const ACADEMY_AGENT_PAGE_BYTES = 262144;

function academyAgentTools(): array
{
    $schema = static fn (array $props, array $required): array => [
        'type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $required, 'additionalProperties' => false];
    $read = ['readOnlyHint' => true];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    $kind = ['type' => 'string', 'enum' => ACADEMY_KINDS];
    $level = ['type' => 'string', 'enum' => array_keys(ACADEMY_LEVELS)];
    $paging = ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0]];
    $payload = ['type' => 'object', 'required' => ['format', 'items'], 'additionalProperties' => false, 'properties' => [
        'format' => ['type' => 'string', 'enum' => [ACADEMY_PACKAGE_FORMAT]],
        'source' => ['type' => 'string', 'maxLength' => 200],
        'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => ACADEMY_AGENT_MAX_ITEMS, 'items' => [
            'type' => 'object', 'required' => ['kind', 'body'], 'additionalProperties' => false, 'properties' => [
                'kind' => $kind, 'baseRevision' => ['type' => 'integer', 'minimum' => 0],
                'body' => ['type' => 'object', 'description' => 'The record exactly as the source documents give it. Stable ids are never renamed. No status, review or publication fields.']]]],
        'media' => ['type' => 'array', 'maxItems' => 400, 'items' => ['type' => 'object']],
        'relationships' => ['type' => 'array', 'maxItems' => 400, 'items' => ['type' => 'object']],
    ]];
    return [
        ['name' => 'academy_contract', 'description' => 'Read the Academy import contract: package format, kinds, id grammar, limits and what MCP can and cannot do. Start here.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'academy_overview', 'description' => 'Counts of Academy records by kind and status, lessons per level against the planned 80/121/159, missing media, unresolved links and the last imports.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'academy_list_items', 'description' => 'List up to 50 records with status and revision, optionally by kind, level, track or status.',
            'inputSchema' => $schema(['kind' => $kind, 'level' => $level, 'track' => ['type' => 'string', 'enum' => ACADEMY_SUBJECTS],
                'status' => ['type' => 'string', 'enum' => ACADEMY_STATUSES]] + $paging, ['kind']), 'annotations' => $read],
        ['name' => 'academy_get_item', 'description' => 'Read one record with its revision token, status and recent history.',
            'inputSchema' => $schema(['kind' => $kind, 'id' => ['type' => 'string', 'maxLength' => 64]], ['kind', 'id']), 'annotations' => $read],
        ['name' => 'academy_list_revisions', 'description' => 'The saved revisions of one record (who, when, short content hash), newest first. Rolling back is a human step.',
            'inputSchema' => $schema(['kind' => $kind, 'id' => ['type' => 'string', 'maxLength' => 64]], ['kind', 'id']), 'annotations' => $read],
        ['name' => 'academy_validate_package', 'description' => 'Check a package against the grammar and structure rules without touching the database.',
            'inputSchema' => $schema(['payload' => $payload], ['payload']), 'annotations' => $read],
        ['name' => 'academy_preview_import', 'description' => 'Run the real import in a rolled-back transaction: created/updated/unchanged/quarantined per record, plus a confirmation token. Nothing is saved. Show the owner this preview before asking for approval.',
            'inputSchema' => $schema(['payload' => $payload], ['payload']), 'annotations' => $read],
        ['name' => 'academy_commit_import', 'description' => 'Save exactly the previewed package as DRAFTS. Needs the preview token (bound to this key and this payload, valid while nothing it touches has changed) and ownerConfirmed=true. Does not approve or publish anything; the owner\'s approval to save is not a scholarly approval. Bad records are quarantined, never saved.',
            'inputSchema' => $schema(['payload' => $payload, 'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['payload', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'academy_export', 'description' => 'Export up to 50 latest drafts as a re-importable package with revision tokens (baseRevision), optionally for one level.',
            'inputSchema' => $schema(['level' => $level] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_import_status', 'description' => 'Recent import batches, or one batch with its per-record outcomes.',
            'inputSchema' => $schema(['batch' => ['type' => 'string', 'pattern' => '^b-[a-f0-9]{10}-[a-f0-9]{6}$']], []), 'annotations' => $read],
        ['name' => 'academy_list_missing_media', 'description' => 'Lesson media slots still without a file, up to 50 per page.',
            'inputSchema' => $schema(['level' => $level] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_list_relationships', 'description' => 'References from lessons to Quran verses, hadith, fiqh issues, remembrance groups, articles and story episodes, by status. Read-only: a person marks a reference resolved in the dashboard.',
            'inputSchema' => $schema(['status' => ['type' => 'string', 'enum' => ACADEMY_RELATION_STATUSES]], []), 'annotations' => $read],
        ['name' => 'academy_review_queue', 'description' => 'Records waiting for a human: drafts and anything past draft but not approved, by level. Read-only; review is done in the dashboard.',
            'inputSchema' => $schema(['level' => $level] + $paging, []), 'annotations' => $read],
    ];
}

function academyAgentContract(): array
{
    return [
        'format' => ACADEMY_PACKAGE_FORMAT, 'kinds' => ACADEMY_KINDS, 'maxItemsPerCall' => ACADEMY_AGENT_MAX_ITEMS,
        'maxPayloadBytes' => ACADEMY_AGENT_MAX_BYTES, 'questionTypes' => ACADEMY_QUESTION_TYPES, 'eligibleFor' => ACADEMY_ELIGIBLE,
        'relationshipTargets' => ACADEMY_RELATION_TARGETS, 'mediaTypes' => ACADEMY_MEDIA_TYPES,
        'idGrammar' => array_map(static fn (string $pattern): string => trim($pattern, '/'), ACADEMY_ID_PATTERNS),
        'rules' => [
            'Every save is a draft. There is no tool to approve, publish or withdraw.',
            'Stable ids are permanent: never renumber, rename or reorder. A different wording needs a different record.',
            'Send an existing record with baseRevision to be sure nobody changed it since you read it.',
            'Never write or rewrite lesson, question or source text: carry what the owner\'s documents contain, unchanged.',
            'Preview first, show the owner, then commit with the preview token and ownerConfirmed=true.',
            'A save that changes a record returns it to draft and drops an earlier approval.',
        ],
    ];
}

function academyAgentCall(PDO $db, array $key, string $tool, array $args): array
{
    $keyId = filter_var($key['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($keyId === false) throw new AgentError('Authenticated MCP key required');
    $tools = academyAgentTools();
    $index = array_search($tool, array_column($tools, 'name'), true);
    if ($index === false) throw new AgentError('Unknown academy tool');
    $schema = $tools[$index]['inputSchema'];
    if (array_diff(array_keys($args), array_keys((array) $schema['properties'])) !== []
        || array_diff($schema['required'], array_keys($args)) !== []) {
        throw new AgentError('Unexpected or missing arguments');
    }
    if ($tool === 'academy_contract') return academyAgentContract();
    try {
        academyMigrate($db);
        $actor = 'mcp-key:' . $keyId;
        $limit = $args['limit'] ?? 50;
        $offset = $args['offset'] ?? 0;
        if (!is_int($limit) || $limit < 1 || $limit > 50 || !is_int($offset) || $offset < 0) throw new InvalidArgumentException('Invalid pagination');
        $level = $args['level'] ?? null;
        if ($level !== null && !isset(ACADEMY_LEVELS[$level])) throw new InvalidArgumentException('Invalid level');
        $summary = static fn (array $row): array => ['kind' => $row['kind'], 'id' => $row['id'], 'level' => $row['level'], 'track' => $row['track'],
            'revision' => (int) $row['revision'], 'status' => $row['status'],
            'publishedRevision' => $row['published_revision'] === null ? null : (int) $row['published_revision']];
        $page = static function (PDO $db, string $where, array $params, int $limit, int $offset) use ($summary): array {
            $total = $db->prepare("SELECT COUNT(*) FROM academy_items {$where}");
            $total->execute($params);
            $rows = $db->prepare("SELECT * FROM academy_items {$where} ORDER BY kind, level, track, sort_order, id LIMIT ? OFFSET ?");
            foreach (array_values($params) as $i => $value) $rows->bindValue($i + 1, $value);
            $rows->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
            $rows->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
            $rows->execute();
            return ['items' => array_map($summary, $rows->fetchAll(PDO::FETCH_ASSOC)), 'total' => (int) $total->fetchColumn()];
        };
        switch ($tool) {
            case 'academy_overview':
                $perLevel = [];
                foreach (ACADEMY_LEVELS as $code => $planned) {
                    $have = $db->prepare("SELECT COUNT(*) FROM academy_items WHERE kind = 'lesson' AND level = ?");
                    $have->execute([$code]);
                    $perLevel[$code] = ['lessons' => (int) $have->fetchColumn(), 'planned' => $planned];
                }
                return ['counts' => academyCounts($db), 'levels' => $perLevel,
                    'missingMedia' => (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE status = 'missing'")->fetchColumn(),
                    'unresolvedLinks' => (int) $db->query("SELECT COUNT(*) FROM academy_relationships WHERE status = 'unresolved'")->fetchColumn(),
                    'recentImports' => academyImportHistory($db, 5)];
            case 'academy_list_items':
                $where = ['kind = ?'];
                $params = [(string) $args['kind']];
                foreach (['level' => 'level', 'track' => 'track', 'status' => 'status'] as $arg => $column) {
                    if (isset($args[$arg])) { $where[] = "{$column} = ?"; $params[] = (string) $args[$arg]; }
                }
                return $page($db, 'WHERE ' . implode(' AND ', $where), $params, $limit, $offset);
            case 'academy_get_item':
            case 'academy_list_revisions':
                $kind = (string) $args['kind'];
                $id = (string) $args['id'];
                if (!in_array($kind, ACADEMY_KINDS, true)) throw new InvalidArgumentException('Invalid kind');
                $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
                if ($tool === 'academy_list_revisions') {
                    $rows = $db->prepare('SELECT revision, actor, created_at, content_hash FROM academy_revisions WHERE kind = ? AND id = ? ORDER BY revision DESC LIMIT 50');
                    $rows->execute([$kind, $id]);
                    return ['revisions' => array_map(static fn (array $r): array => ['revision' => (int) $r['revision'], 'actor' => $r['actor'],
                        'at' => (int) $r['created_at'], 'contentHash' => substr((string) $r['content_hash'], 0, 12)], $rows->fetchAll(PDO::FETCH_ASSOC))];
                }
                $events = $db->prepare('SELECT event, revision, actor, at FROM academy_events WHERE kind = ? AND item_id = ? ORDER BY id DESC LIMIT 10');
                $events->execute([$kind, $id]);
                $out = $summary($item) + ['record' => academyLatestBody($db, $kind, $id), 'history' => $events->fetchAll(PDO::FETCH_ASSOC)];
                if (agentToolResponseBytes($out) > ACADEMY_AGENT_PAGE_BYTES) throw new InvalidArgumentException('This record is too large to return at once');
                return $out;
            case 'academy_validate_package':
            case 'academy_preview_import':
            case 'academy_commit_import':
                $payload = $args['payload'];
                if (!is_array($payload)) throw new InvalidArgumentException('Payload object required');
                if (strlen(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '') > ACADEMY_AGENT_MAX_BYTES) throw new InvalidArgumentException('Payload too large; send fewer records per call');
                if (count($payload['items'] ?? []) > ACADEMY_AGENT_MAX_ITEMS) throw new InvalidArgumentException('Too many items; at most ' . ACADEMY_AGENT_MAX_ITEMS . ' per call');
                if ($tool === 'academy_validate_package') {
                    $problems = academyPackageProblems($payload);
                    $records = [];
                    foreach (($problems === [] ? $payload['items'] : []) as $i => $entry) {
                        $kind = is_array($entry) ? (string) ($entry['kind'] ?? '') : '';
                        $body = is_array($entry) && is_array($entry['body'] ?? null) ? $entry['body'] : [];
                        $errors = academyValidate($kind, $body);
                        $records[] = ['index' => $i, 'kind' => $kind, 'id' => (string) ($body['id'] ?? ''), 'errors' => $errors];
                    }
                    return ['valid' => $problems === [] && array_filter($records, static fn (array $r): bool => $r['errors'] !== []) === [],
                        'problems' => $problems, 'records' => $records];
                }
                $report = academyImport($db, $payload, $actor, false);
                $token = academyImportToken($actor, $report);
                if ($tool === 'academy_preview_import') {
                    return ['saved' => false, 'published' => false, 'confirmation' => $token] + array_diff_key($report, ['batch' => 1, 'committed' => 1]);
                }
                if (($args['ownerConfirmed'] ?? null) !== true || !is_string($args['confirmation']) || $args['confirmation'] === '') {
                    throw new InvalidArgumentException('Explicit owner confirmation and the preview token are required');
                }
                if (!hash_equals($token, $args['confirmation'])) throw new InvalidArgumentException('The preview is stale; preview the package again');
                $done = academyImport($db, $payload, $actor, true);
                return ['saved' => true, 'published' => false] + array_diff_key($done, ['committed' => 1]);
            case 'academy_export':
                $package = academyExport($db, $level);
                $total = count($package['items']);
                $package['items'] = array_slice($package['items'], $offset, $limit);
                foreach ($package['items'] as &$entry) {
                    $entry['baseRevision'] = (int) academyItem($db, $entry['kind'], (string) $entry['body']['id'])['revision'];
                }
                unset($entry);
                $out = ['package' => $package, 'total' => $total];
                if (agentToolResponseBytes($out) > ACADEMY_AGENT_PAGE_BYTES) throw new InvalidArgumentException('This page is too large; ask for a smaller limit');
                return $out;
            case 'academy_import_status':
                if (isset($args['batch'])) {
                    $batch = $db->prepare('SELECT * FROM academy_import_batches WHERE id = ?');
                    $batch->execute([$args['batch']]);
                    $row = $batch->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('Batch not found');
                    $items = $db->prepare('SELECT kind, item_id, outcome, detail FROM academy_import_items WHERE batch_id = ? ORDER BY id LIMIT 500');
                    $items->execute([$args['batch']]);
                    return ['batch' => $row, 'items' => $items->fetchAll(PDO::FETCH_ASSOC)];
                }
                return ['batches' => academyImportHistory($db, 20)];
            case 'academy_list_missing_media':
                $rows = $db->prepare("SELECT id, lesson_id, language, type FROM academy_media WHERE status = 'missing'" . ($level === null ? '' : ' AND lesson_id LIKE ?') . ' ORDER BY lesson_id, language, type LIMIT ? OFFSET ?');
                $n = 1;
                if ($level !== null) $rows->bindValue($n++, $level . '-%');
                $rows->bindValue($n++, $limit, PDO::PARAM_INT);
                $rows->bindValue($n, $offset, PDO::PARAM_INT);
                $rows->execute();
                return ['missing' => $rows->fetchAll(PDO::FETCH_ASSOC)];
            case 'academy_list_relationships':
                return ['relationships' => academyRelationList($db, isset($args['status']) ? (string) $args['status'] : null, 100)];
            case 'academy_review_queue':
                return $page($db, "WHERE status <> 'approved' AND status <> 'published'" . ($level === null ? '' : ' AND level = ?'), $level === null ? [] : [$level], $limit, $offset);
        }
    } catch (InvalidArgumentException | RuntimeException $error) {
        throw new AgentError($error->getMessage());
    }
    throw new AgentError('Unknown academy tool');
}
