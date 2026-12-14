<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-import.php';
require_once __DIR__ . '/agent-limits.php';
require_once __DIR__ . '/hadith-review.php';

/*
 * MCP tools for the hadith encyclopedia. They read, propose and save DRAFTS.
 * Publication, withdrawal and source licence changes are
 * human steps in the dashboard and have no tool here, so an AI assistant can
 * never approve or publish religious content.
 */

const HADITH_GET_ITEMS_MAX = 50;
const HADITH_GET_ITEMS_DEFAULT_BYTES = 262144;
const HADITH_GET_ITEMS_MAX_BYTES = 1048576;

function hadithAgentTools(): array
{
    $schema = static fn (array $props, array $required): array => [
        'type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $required, 'additionalProperties' => false];
    $read = ['readOnlyHint' => true];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    $id = ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]{0,63}$'];
    $itemId = ['type' => 'string', 'description' => 'Book, chapter and topic ids are slugs; a hadith id is a stable id such as hadeethenc:4 or mh:nawawi-1.', 'maxLength' => 90];
    $kind = ['type' => 'string', 'enum' => HADITH_IMPORT_KINDS];
    $paging = ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0]];
    $payload = ['type' => 'object', 'required' => ['schemaVersion', 'items'], 'additionalProperties' => false, 'properties' => [
        'schemaVersion' => ['type' => 'integer', 'enum' => [1]],
        'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => HADITH_IMPORT_MAX_ITEMS, 'items' => [
            'type' => 'object', 'required' => ['kind', 'operation', 'record'], 'additionalProperties' => false, 'properties' => [
                'kind' => $kind, 'operation' => ['type' => 'string', 'enum' => ['create', 'update', 'upsert', 'patch']],
                'expectedRevision' => ['type' => 'integer', 'minimum' => 0],
                'record' => ['type' => 'object', 'description' => 'Canonical record. Read hadith_import_contract. No status, review or publication fields.'],
            ]]],
    ]];
    $reviewPayload = ['type' => 'object', 'required' => ['schemaVersion', 'items'], 'additionalProperties' => false, 'properties' => [
        'schemaVersion' => ['type' => 'integer', 'enum' => [1]],
        'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => HADITH_REVIEW_MAX_BATCH, 'items' => [
            'type' => 'object', 'required' => ['op'], 'additionalProperties' => false, 'properties' => [
                'op' => ['type' => 'string', 'enum' => HADITH_REVIEW_OPS], 'id' => ['type' => 'string', 'maxLength' => 64], 'expectedReviewRevision' => ['type' => 'integer', 'minimum' => 1],
                'hadithId' => $itemId, 'fieldPath' => ['type' => 'string', 'maxLength' => 60], 'language' => ['type' => 'string', 'enum' => HADITH_REVIEW_LANGUAGES],
                'category' => ['type' => 'string', 'enum' => HADITH_REVIEW_CATEGORIES], 'issueType' => ['type' => 'string', 'enum' => HADITH_REVIEW_ISSUES],
                'severity' => ['type' => 'string', 'enum' => HADITH_REVIEW_SEVERITIES], 'originalExcerpt' => ['type' => 'string', 'maxLength' => HADITH_REVIEW_MAX_EXCERPT],
                'originalHash' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'], 'suggestedText' => ['type' => 'object'], 'reason' => ['type' => 'object'],
                'references' => ['type' => 'array', 'maxItems' => 10], 'sourceId' => $id, 'sourceRevision' => ['type' => 'integer', 'minimum' => 1], 'groupId' => $id,
                'alignment' => ['type' => 'object'], 'rightsStatus' => ['type' => 'string', 'enum' => ['pending', 'restricted']], 'note' => ['type' => 'string', 'maxLength' => 500],
            ]]],
    ]];
    $relRecord = ['type' => 'object', 'description' => 'sourceHadithId, targetType, targetId, relationType, description{ar,en}, evidence[{sourceId, reference, note{ar,en}}]. id is derived and may be left out. No status, review or publication fields.'];
    $relPayload = ['type' => 'object', 'required' => ['schemaVersion', 'relationships'], 'additionalProperties' => false, 'properties' => [
        'schemaVersion' => ['type' => 'integer', 'enum' => [1]],
        'relationships' => ['type' => 'array', 'minItems' => 1, 'maxItems' => HADITH_IMPORT_MAX_ITEMS, 'items' => $relRecord]]];
    return [
        ['name' => 'hadith_import_contract', 'description' => 'Read the hadith import contract: record shapes, operations and rules. Start here.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'hadith_list_books', 'description' => 'List books with status, revision, entry counts and the expected count when set.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'hadith_get_book', 'description' => 'Read one book with its revision, status and counts.',
            'inputSchema' => $schema(['id' => $id], ['id']), 'annotations' => $read],
        ['name' => 'hadith_list_chapters', 'description' => 'List the chapters of a book.',
            'inputSchema' => $schema(['bookId' => $id] + $paging, ['bookId']), 'annotations' => $read],
        ['name' => 'hadith_list_items', 'description' => 'List up to 50 records of one kind with status and revision, optionally by status, book or id prefix.',
            'inputSchema' => $schema(['kind' => $kind, 'status' => ['type' => 'string', 'enum' => HADITH_STATUSES], 'bookId' => $id,
                'query' => ['type' => 'string', 'maxLength' => 64]] + $paging, ['kind']), 'annotations' => $read],
        ['name' => 'hadith_find_hadiths', 'description' => 'Find hadiths by what is inside them: narrator (original or editorial Arabic or English name or stable id), source id, topic id, chapter id, wording, or a missing field (translation, explanation, takhrij, grading, narrator, benefits, words, reference). Up to 50 per page.',
            'inputSchema' => $schema(['narrator' => ['type' => 'string', 'maxLength' => 100], 'source' => $id, 'topic' => $id, 'chapter' => $id,
                'text' => ['type' => 'string', 'maxLength' => 100], 'status' => ['type' => 'string', 'enum' => HADITH_STATUSES], 'bookId' => $id,
                'missing' => ['type' => 'string', 'enum' => ['translation', 'explanation', 'takhrij', 'grading', 'narrator', 'benefits', 'words', 'reference']]] + $paging, []),
            'annotations' => $read],
        ['name' => 'hadith_resolve_number', 'description' => 'Crosswalk a printed hadith number (the book entry number, e.g. the sunnah.com number) to stable ids. The number in a stable id such as mh:sahih-al-bukhari-2449 is the import source record number, not the printed number. Matches lettered (2577a) and combined (1991, 1992) numbers. A number alone is not proof: pass excerpt (a few words of the hadith) and use a candidate only when excerptMatches is true and the narrator agrees.',
            'inputSchema' => $schema(['bookId' => $id, 'number' => ['type' => 'string', 'pattern' => '^[0-9]{1,6}[a-z]?$'],
                'excerpt' => ['type' => 'string', 'maxLength' => 100]], ['bookId', 'number']), 'annotations' => $read],
        ['name' => 'hadith_list_revisions', 'description' => 'The saved revisions of one record (who saved each, when, a short content hash), newest first. Read-only; rolling back is a human step.',
            'inputSchema' => $schema(['kind' => $kind, 'id' => $itemId], ['kind', 'id']), 'annotations' => $read],
        ['name' => 'hadith_get_item', 'description' => 'Read one record with its revision token, status, what blocks its publication, and recent history.',
            'inputSchema' => $schema(['kind' => $kind, 'id' => $itemId], ['kind', 'id']), 'annotations' => $read],
        ['name' => 'hadith_get_items', 'description' => 'Read up to 50 records of one kind in one call (default kind: hadith), each with revision token, status and publication blockers. maxBytes is a hard cap on the whole response (default 262144, max 1048576; the text and structured copies both count). Records that do not fit together are listed in notReturned (ask again); a record that cannot fit alone is listed in tooLarge with requiredMaxBytes, never cut. Unknown ids are listed in missing.',
            'inputSchema' => $schema(['kind' => $kind, 'ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => HADITH_GET_ITEMS_MAX, 'uniqueItems' => true, 'items' => $itemId],
                'maxBytes' => ['type' => 'integer', 'minimum' => 4096, 'maximum' => HADITH_GET_ITEMS_MAX_BYTES]], ['ids']), 'annotations' => $read],
        ['name' => 'hadith_review_contract', 'description' => 'The editorial review contract: allowed fields and paths, issue types, languages, lifecycle, rights rules, limits, and the preview and commit requirements. Start here for reviews.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'hadith_list_reviews', 'description' => 'List editorial reviews (observations about hadith fields), oldest first, up to 50 per page; follow nextCursor. Filters: bookId, hadithId, hadithNumber, category, language, issueType, severity, status, rightsStatus, groupId, query. Also returns counts for the filters. Reviews are staff-only.',
            'inputSchema' => $schema(['bookId' => $id, 'hadithId' => $itemId, 'hadithNumber' => ['type' => 'string', 'maxLength' => 40], 'category' => ['type' => 'string', 'enum' => HADITH_REVIEW_CATEGORIES],
                'language' => ['type' => 'string', 'enum' => HADITH_REVIEW_LANGUAGES], 'issueType' => ['type' => 'string', 'enum' => HADITH_REVIEW_ISSUES],
                'severity' => ['type' => 'string', 'enum' => HADITH_REVIEW_SEVERITIES], 'status' => ['type' => 'string', 'enum' => HADITH_REVIEW_STATUSES],
                'rightsStatus' => ['type' => 'string', 'enum' => HADITH_REVIEW_RIGHTS], 'groupId' => $id, 'query' => ['type' => 'string', 'maxLength' => 100],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => HADITH_REVIEW_LIST_MAX], 'cursor' => ['type' => 'integer', 'minimum' => 0]], []), 'annotations' => $read],
        ['name' => 'hadith_get_review', 'description' => 'One editorial review in full: classification, original excerpt and hash, suggestion, reason, references, rights, alignment, review revision, status, whether it is stale now, and its history.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'pattern' => '^rv-[a-z0-9][a-z0-9-]{2,60}$']], ['id']), 'annotations' => $read],
        ['name' => 'hadith_preview_reviews', 'description' => 'Validate and preview up to 200 review items (create, update, inspect). Nothing is saved. Checks the hadith, the allowed field path, that the excerpt is really in the current text, the content hash, the source, duplicates and review revisions. Returns created/updated/unchanged/duplicate/conflict/error, warnings and a confirmation token. Show the owner the preview before asking for approval.',
            'inputSchema' => $schema(['payload' => $reviewPayload], ['payload']), 'annotations' => $read],
        ['name' => 'hadith_commit_reviews', 'description' => 'Save exactly the previewed batch as DRAFT reviews, all or nothing. Needs the preview token (bound to this key and this payload, valid 15 minutes), the owner\'s explicit approval, and the content to be as previewed. It does not approve, resolve, publish or change any hadith; the owner\'s approval to save is not a scholarly or rights approval.',
            'inputSchema' => $schema(['payload' => $reviewPayload, 'confirmation' => ['type' => 'string', 'pattern' => '^rt1\\.[0-9]{9,11}\\.[a-f0-9]{8}\\.[a-f0-9]{8}\\.[a-f0-9]{64}$'],
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['payload', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'hadith_review_coverage', 'description' => 'How much has been looked at, kept apart: hadiths with and without reviews, reviews by status/category/language/severity, unresolved critical, stale, rights pending, fields inspected, and hadiths with a human-approved review. A hadith with one review is not review-complete.',
            'inputSchema' => $schema(['bookId' => $id], []), 'annotations' => $read],
        ['name' => 'hadith_list_relationships', 'description' => 'List relationship records (links between a hadith and a Quran verse, tafsir, fiqh issue, adhkar, article, lesson, quiz, name of Allah, seerah episode, companion story or another hadith), up to 50 per page, with status and revision. Filters: hadithId, targetType (' . implode(', ', HADITH_REL_TARGETS) . '), targetId, relationType (' . implode(', ', HADITH_REL_TYPES) . '), status. Only published relationships are shown to users.',
            'inputSchema' => $schema(['hadithId' => $itemId, 'targetType' => ['type' => 'string', 'enum' => HADITH_REL_TARGETS], 'targetId' => ['type' => 'string', 'maxLength' => 160],
                'relationType' => ['type' => 'string', 'enum' => HADITH_REL_TYPES], 'status' => ['type' => 'string', 'enum' => HADITH_STATUSES]] + $paging, []), 'annotations' => $read],
        ['name' => 'hadith_validate_relationships', 'description' => 'Check up to 200 relationship drafts without saving: structure, that the hadith and the target exist (a broken link is never saved), the derived id (the same link cannot be saved twice), duplicates in the batch, and what would still block publication (an unpublished target, missing evidence). Target ids: quran_verse "2:255" or "2:255-257"; tafsir "<tafsir-id>:2:255"; hadith a stable id; other types the id of the library record; seerah_episode and companion_story "<section-id>/<episode-id>".',
            'inputSchema' => $schema(['payload' => $relPayload], ['payload']), 'annotations' => $read],
        ['name' => 'hadith_preview_relationships', 'description' => 'Preview saving up to 200 relationship drafts through the real write path (created/updated/unchanged/error) and get a confirmation token. Nothing is saved or published. Check the target and evidence before confirming the draft write.',
            'inputSchema' => $schema(['payload' => $relPayload], ['payload']), 'annotations' => $read],
        ['name' => 'hadith_commit_relationships', 'description' => 'Save exactly the previewed batch as DRAFT relationships, all or nothing. Send the preview token with confirmDraft=true. A human publisher releases eligible relationships from the dashboard.',
            'inputSchema' => $schema(['payload' => $relPayload, 'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'confirmDraft' => ['type' => 'boolean', 'enum' => [true]], 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['payload', 'confirmation']), 'annotations' => $write],
        ['name' => 'hadith_list_sources', 'description' => 'List registered sources with their licence facts. Read-only: licences are set by the owner in the dashboard.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'hadith_preview_import', 'description' => 'Validate and preview a batch of drafts. Nothing is saved. Read the current revision first. Use create or patch for structured hadith enrichment; a patch only changes the supplied fields. Report any validation errors.',
            'inputSchema' => $schema(['payload' => $payload], ['payload']), 'annotations' => $read],
        ['name' => 'hadith_commit_import', 'description' => 'Save exactly the previewed batch as DRAFTS. Send confirmDraft=true with the preview token. Publication is a separate action available to human dashboard publishers.',
            'inputSchema' => $schema(['payload' => $payload, 'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'confirmDraft' => ['type' => 'boolean', 'enum' => [true]], 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['payload', 'confirmation']), 'annotations' => $write],
        ['name' => 'hadith_export_drafts', 'description' => 'Export up to 50 latest records of a kind as a re-importable batch with revision tokens.',
            'inputSchema' => $schema(['kind' => $kind] + $paging, []), 'annotations' => $read],
        ['name' => 'hadith_get_coverage', 'description' => 'Counts and per-book coverage: hadiths by status, missing translations and explanations, expected counts, packages.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
    ];
}

/**
 * Several records in one answer, within a hard size budget. `maxBytes` is the size of the whole JSON-RPC response (the envelope, the text
 * copy and the structured copy of the data all count, with the id of the request being served), measured on the real encoding, not
 * guessed. A record that cannot fit even alone is never cut and never forced in: it is listed in `tooLarge` with the size the caller would
 * need (`requiredMaxBytes`, or null when even the largest budget is too small: read that one with hadith_get_item). Records that fit but
 * not together are listed in `notReturned`, in order, for the next call.
 */
function hadithGetItems(PDO $db, string $kind, array $ids, int $budget): array
{
    $lookup = hadithLookup($db);
    $shell = static fn (array $items, array $missing, array $notReturned, array $tooLarge): array => [
        'kind' => $kind, 'items' => $items, 'missing' => $missing, 'notReturned' => $notReturned, 'tooLarge' => $tooLarge,
        'truncated' => $notReturned !== [] || $tooLarge !== [], 'responseBytes' => 9999999999, 'maxBytes' => $budget];
    $empty = agentToolResponseBytes($shell([], [], [], []));
    $items = $missing = $notReturned = $tooLarge = [];
    $used = $empty;
    $full = false;
    foreach ($ids as $one) {
        $item = hadithItem($db, $kind, $one);
        if ($item === null) { $missing[] = $one; continue; }
        $body = hadithLatestBody($db, $kind, $item['id']);
        $entry = ['id' => $item['id'], 'record' => $body, 'revision' => (int) $item['revision'], 'status' => $item['status'],
            'publishedRevision' => $item['published_revision'] === null ? null : (int) $item['published_revision'],
            'publishBlockers' => hadithPublishErrors($kind, $body, $lookup)];
        $alone = agentToolResponseBytes($shell([$entry], [], [], []));
        if ($alone > $budget) {
            $tooLarge[] = ['id' => $one, 'responseBytes' => $alone, 'requiredMaxBytes' => $alone <= HADITH_GET_ITEMS_MAX_BYTES ? $alone : null];
            continue;
        }
        $cost = $alone - $empty + ($items === [] ? 0 : 2);
        if ($full || $used + $cost > $budget) { $full = true; $notReturned[] = $one; continue; }
        $used += $cost;
        $items[] = $entry;
    }
    // The estimate above is close; the real size decides. Drop from the end until the whole response fits.
    while ($items !== [] && agentToolResponseBytes($shell($items, $missing, $notReturned, $tooLarge)) > $budget) {
        $dropped = array_pop($items);
        array_unshift($notReturned, $dropped['id']);
    }
    $out = $shell($items, $missing, $notReturned, $tooLarge);
    $size = agentToolResponseBytes($out);
    if ($size > $budget) {
        // Even without a single record, the lists of ids (missing, not returned, too large) do not fit. Say so in a few words and lose nothing.
        throw new InvalidArgumentException('maxBytes ' . $budget . ' is too small to list the ' . count($missing) . ' missing, ' . count($notReturned) . ' not returned and '
            . count($tooLarge) . ' too large ids (about ' . $size . ' bytes are needed for that alone). Raise maxBytes (up to ' . HADITH_GET_ITEMS_MAX_BYTES . ') or ask for fewer ids.');
    }
    $out['responseBytes'] = $size;
    return $out;
}

function hadithAgentCall(PDO $db, array $key, string $tool, array $args): array
{
    $keyId = filter_var($key['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($keyId === false) throw new AgentError('Authenticated MCP key required');
    $tools = hadithAgentTools();
    $names = array_column($tools, 'name');
    $index = array_search($tool, $names, true);
    if ($index === false) throw new AgentError('Unknown hadith tool');
    $schema = $tools[$index]['inputSchema'];
    if (array_diff(array_keys($args), array_keys((array) $schema['properties'])) !== []
        || array_diff($schema['required'], array_keys($args)) !== []) {
        throw new AgentError('Unexpected or missing arguments');
    }
    if ($tool === 'hadith_import_contract') return hadithImportContract();
    try {
        hadithMigrate($db);
        $actor = 'mcp-key:' . $keyId;
        $limit = $args['limit'] ?? 50;
        $offset = $args['offset'] ?? 0;
        if (!is_int($limit) || $limit < 1 || $limit > 50 || !is_int($offset) || $offset < 0) throw new InvalidArgumentException('Invalid pagination');
        $summary = static function (PDO $db, array $row): array {
            $body = hadithRevisionBody($db, $row['kind'], $row['id'], (int) $row['revision']) ?? [];
            return ['kind' => $row['kind'], 'id' => $row['id'], 'revision' => (int) $row['revision'], 'status' => $row['status'],
                'publishedRevision' => $row['published_revision'] === null ? null : (int) $row['published_revision'],
                'title' => $body['title'] ?? ($body['text'] ?? null)];
        };
        switch ($tool) {
            case 'hadith_list_books':
                $cov = hadithCoverage($db);
                $rows = [];
                foreach (hadithList($db, 'book', [], 200)['rows'] as $row) {
                    $stats = array_values(array_filter($cov['perBook'], static fn (array $b): bool => $b['id'] === $row['id']))[0] ?? [];
                    $rows[] = $summary($db, $row) + ['hadiths' => $stats['hadiths'] ?? 0, 'published' => $stats['published'] ?? 0,
                        'expectedCount' => $stats['expectedCount'] ?? null];
                }
                return ['books' => $rows];
            case 'hadith_get_book':
                $item = hadithItem($db, 'book', (string) $args['id']) ?? throw new InvalidArgumentException('Book not found');
                return ['book' => hadithLatestBody($db, 'book', $item['id']), 'revision' => (int) $item['revision'], 'status' => $item['status'],
                    'entries' => (int) $db->query("SELECT COUNT(*) FROM hadith_entry_index WHERE book_id = " . $db->quote($item['id']))->fetchColumn()];
            case 'hadith_list_chapters':
                $rows = [];
                foreach ($db->query("SELECT * FROM hadith_items WHERE kind='chapter' ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $body = hadithLatestBody($db, 'chapter', $row['id']);
                    if (($body['bookId'] ?? null) === $args['bookId']) $rows[] = $summary($db, $row) + ['parentId' => $body['parentId'], 'sortOrder' => $body['sortOrder']];
                }
                return ['chapters' => array_slice($rows, $offset, $limit), 'total' => count($rows)];
            case 'hadith_list_items':
                $page = hadithList($db, (string) $args['kind'], ['status' => $args['status'] ?? null, 'bookId' => $args['bookId'] ?? null,
                    'query' => $args['query'] ?? null], $limit, $offset);
                return ['items' => array_map(static fn (array $row): array => $summary($db, $row), $page['rows']), 'total' => $page['total']];
            case 'hadith_find_hadiths':
                $filters = array_intersect_key($args, array_flip(['narrator', 'source', 'topic', 'chapter', 'text', 'status', 'bookId', 'missing']));
                $page = hadithList($db, 'hadith', $filters, $limit, $offset);
                return ['items' => array_map(static fn (array $row): array => $summary($db, $row), $page['rows']), 'total' => $page['total']];
            case 'hadith_resolve_number':
                return hadithResolveNumber($db, $args['bookId'], $args['number'], $args['excerpt'] ?? null);
            case 'hadith_list_revisions':
                $kind = (string) $args['kind'];
                if (!hadithIdValid($kind, $args['id'])) throw new InvalidArgumentException('Invalid id');
                hadithItem($db, $kind, (string) $args['id']) ?? throw new InvalidArgumentException('Record not found');
                return ['revisions' => array_map(static fn (array $r): array => ['revision' => (int) $r['revision'], 'actor' => $r['actor'],
                    'at' => (int) $r['created_at'], 'contentHash' => substr((string) $r['content_hash'], 0, 12)],
                    array_slice(hadithRevisions($db, $kind, (string) $args['id']), 0, 50))];
            case 'hadith_get_item':
                $kind = (string) $args['kind'];
                if (!hadithIdValid($kind, $args['id'])) throw new InvalidArgumentException('Invalid id');
                $item = hadithItem($db, $kind, (string) $args['id']) ?? throw new InvalidArgumentException('Record not found');
                $body = hadithLatestBody($db, $kind, $item['id']);
                return ['record' => $body, 'revision' => (int) $item['revision'], 'status' => $item['status'],
                    'publishedRevision' => $item['published_revision'] === null ? null : (int) $item['published_revision'],
                    'publishBlockers' => hadithPublishErrors($kind, $body, hadithLookup($db)),
                    'history' => array_map(static fn (array $e): array => ['event' => $e['event'], 'revision' => (int) $e['revision'],
                        'actor' => $e['actor'], 'at' => (int) $e['at']], hadithEvents($db, $kind, $item['id'], 10))];
            case 'hadith_get_items':
                $kind = (string) ($args['kind'] ?? 'hadith');
                $ids = $args['ids'];
                if (!in_array($kind, HADITH_IMPORT_KINDS, true)) throw new InvalidArgumentException('Invalid kind');
                if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > HADITH_GET_ITEMS_MAX) {
                    throw new InvalidArgumentException('Between 1 and ' . HADITH_GET_ITEMS_MAX . ' ids are required');
                }
                $budget = $args['maxBytes'] ?? HADITH_GET_ITEMS_DEFAULT_BYTES;
                if (!is_int($budget) || $budget < 4096 || $budget > HADITH_GET_ITEMS_MAX_BYTES) throw new InvalidArgumentException('Invalid maxBytes');
                $seen = [];
                foreach ($ids as $one) {
                    if (!is_string($one) || !hadithIdValid($kind, $one)) throw new InvalidArgumentException('Invalid id');
                    if (isset($seen[$one])) throw new InvalidArgumentException('Duplicate id');
                    $seen[$one] = true;
                }
                return hadithGetItems($db, $kind, $ids, $budget);
            case 'hadith_review_contract':
                return hadithReviewContract();
            case 'hadith_list_reviews':
                $filters = hadithReviewFilters(array_diff_key($args, ['limit' => 1, 'cursor' => 1]));
                $page = hadithReviewList($db, $filters, (int) ($args['limit'] ?? 20), (int) ($args['cursor'] ?? 0));
                $out = ['items' => $page['items'], 'nextCursor' => $page['nextCursor'], 'counts' => hadithReviewStats($db, $filters)];
                if (agentToolResponseBytes($out) > 262144) throw new InvalidArgumentException('This page is too large; ask for a smaller limit');
                return $out;
            case 'hadith_get_review':
                if (!is_string($args['id']) || preg_match('/^rv-[a-z0-9][a-z0-9-]{2,60}$/D', $args['id']) !== 1) throw new InvalidArgumentException('Invalid review id');
                $out = ['review' => hadithReviewDetail($db, (string) $args['id'], 10, false)];
                if (agentToolResponseBytes($out) > 262144) throw new InvalidArgumentException('This review is too large to return at once');
                return $out;
            case 'hadith_review_coverage':
                return hadithReviewCoverage($db, $args['bookId'] ?? null);
            case 'hadith_preview_reviews':
            case 'hadith_commit_reviews':
                if (!is_array($args['payload'])) throw new InvalidArgumentException('Payload object required');
                $secret = (string) ($key['key_hash'] ?? '');
                $context = ['actor' => $actor, 'channel' => 'mcp', 'secret' => $secret, 'ownerConfirmed' => ($args['ownerConfirmed'] ?? null) === true];
                if ($tool === 'hadith_preview_reviews') return hadithReviewRun($db, $args['payload'], $context);
                if (($args['ownerConfirmed'] ?? null) !== true || !is_string($args['confirmation']) || $args['confirmation'] === '') {
                    throw new InvalidArgumentException('Explicit owner confirmation and the preview token are required');
                }
                return hadithReviewRun($db, $args['payload'], $context, $args['confirmation']);
            case 'hadith_list_relationships':
                $page = hadithRelationshipList($db, array_intersect_key($args, array_flip(['hadithId', 'targetType', 'targetId', 'relationType', 'status'])), $limit, $offset);
                return ['relationships' => $page['rows'], 'total' => $page['total']];
            case 'hadith_validate_relationships':
                if (!is_array($args['payload'])) throw new InvalidArgumentException('Payload object required');
                return hadithRelationshipValidateBatch($db, $args['payload']);
            case 'hadith_preview_relationships':
            case 'hadith_commit_relationships':
                if (!is_array($args['payload'])) throw new InvalidArgumentException('Payload object required');
                $confirmation = null;
                if ($tool === 'hadith_commit_relationships') {
                    if ((($args['confirmDraft'] ?? null) !== true && ($args['ownerConfirmed'] ?? null) !== true) || !is_string($args['confirmation']) || $args['confirmation'] === '') {
                        throw new InvalidArgumentException(array_key_exists('ownerConfirmed', $args)
                            ? 'Explicit owner confirmation and the preview token are required'
                            : 'Invalid or missing draft confirmation or preview token');
                    }
                    $confirmation = $args['confirmation'];
                }
                return hadithRelationshipRun($db, $args['payload'], $actor, $confirmation);
            case 'hadith_list_sources':
                $out = [];
                foreach (hadithSources($db) as $id => $source) {
                    $out[] = array_diff_key($source, ['notes' => true]);
                }
                return ['sources' => $out, 'note' => 'Only sources with redistribution "allowed" can back published content.'];
            case 'hadith_preview_import':
            case 'hadith_commit_import':
                if (!is_array($args['payload'])) throw new InvalidArgumentException('Payload object required');
                $confirmation = null;
                if ($tool === 'hadith_commit_import') {
                    if ((($args['confirmDraft'] ?? null) !== true && ($args['ownerConfirmed'] ?? null) !== true)
                        || !is_string($args['confirmation']) || $args['confirmation'] === '') {
                        throw new InvalidArgumentException(array_key_exists('ownerConfirmed', $args)
                            ? 'Explicit owner confirmation and the preview token are required'
                            : 'Invalid or missing draft confirmation or preview token');
                    }
                    $confirmation = $args['confirmation'];
                }
                return hadithImportRun($db, $args['payload'], $actor, $confirmation);
            case 'hadith_export_drafts':
                return hadithExportDrafts($db, (string) ($args['kind'] ?? 'hadith'), $limit, $offset);
            case 'hadith_get_coverage':
                return hadithCoverage($db);
        }
    } catch (InvalidArgumentException | RuntimeException $error) {
        throw new AgentError($error->getMessage());
    }
    throw new AgentError('Unknown hadith tool');
}
