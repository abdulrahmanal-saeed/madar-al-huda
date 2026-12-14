<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

$db = hdb();
$key = ['id' => 7, 'label' => 'synthetic'];
hadithSave($db, 'source', hsource(), 0, 'user:1');
hadithSave($db, 'source', hsource('closed', 'unknown'), 0, 'user:1');
$call = static fn (string $tool, array $args = []): array => hadithAgentCall($db, $key, $tool, $args);

// --- The tool list is exactly the allowed set --------------------------------
$names = array_column(hadithAgentTools(), 'name');
sort($names);
hcheck($names === ['hadith_commit_import', 'hadith_commit_relationships', 'hadith_commit_reviews', 'hadith_export_drafts', 'hadith_find_hadiths', 'hadith_get_book', 'hadith_get_coverage', 'hadith_get_item', 'hadith_get_items',
    'hadith_get_review', 'hadith_import_contract', 'hadith_list_books', 'hadith_list_chapters', 'hadith_list_items', 'hadith_list_relationships', 'hadith_list_reviews', 'hadith_list_revisions', 'hadith_list_sources',
    'hadith_preview_import', 'hadith_preview_relationships', 'hadith_preview_reviews', 'hadith_resolve_number', 'hadith_review_contract', 'hadith_review_coverage', 'hadith_validate_relationships'], 'the tool set');
// The editorial review tools read or save DRAFT reviews; the word "review" in them names the subject, not an action. Nothing else may carry it.
$reviewTools = ['hadith_commit_reviews', 'hadith_get_review', 'hadith_list_reviews', 'hadith_preview_reviews', 'hadith_review_contract', 'hadith_review_coverage'];
foreach ($names as $name) {
    $pattern = in_array($name, $reviewTools, true) ? '/(^|_)(approve|publish|reject|archive|rollback|build|create|save|delete|resolve|rights|transition)(_|$)/'
        : '/(^|_)(approve|publish|review|reject|archive|rollback|build|create|save|delete)(_|$)/';
    hcheck(!preg_match($pattern, $name), $name . ' must not review or publish');
}
hcheck(in_array('hadith_get_coverage', array_column(agentTools('chat'), 'name'), true), 'registered with the connector');
// The connector's own dispatcher (what tools/call reaches) routes all 25 tools to the hadith module and nothing else can reach it.
$connector = array_values(array_filter(array_column(agentTools('chat'), 'name'), fn (string $n): bool => str_starts_with($n, 'hadith_')));
sort($connector);
hcheck($connector === $names, 'the connector lists exactly the 25 hadith tools: ' . count($connector));
hcheck(isset(agentCall($db, $key, 'hadith_get_coverage', [])['hadiths']), 'agentCall reaches the hadith module');
hcheck(isset(agentCall($db, $key, 'hadith_import_contract', [])['schemaVersion']), 'and the contract');
hcheck(in_array('hadith_preview_import', array_column(agentTools('dashboard'), 'name'), true), 'registered in dashboard mode too');
foreach (['hadith_approve', 'hadith_publish', 'hadith_review', 'hadith_create_source', 'hadith_build_packages', 'hadith_rollback'] as $tool) {
    hreject(fn () => $call($tool), 'Unknown hadith tool');
}

// --- Keys and arguments -------------------------------------------------------
hreject(fn () => hadithAgentCall($db, ['id' => 0], 'hadith_get_coverage', []), 'key');
hreject(fn () => $call('hadith_get_coverage', ['surprise' => 1]), 'Unexpected');
hreject(fn () => $call('hadith_get_item', ['kind' => 'hadith']), 'missing');
hreject(fn () => $call('hadith_list_items', ['kind' => 'hadith', 'limit' => 500]), 'pagination');
hcheck($call('hadith_import_contract')['schemaVersion'] === 1, 'contract is readable');

// --- Preview, approval flag, commit -------------------------------------------
$payload = ['schemaVersion' => 1, 'items' => [
    ['kind' => 'book', 'operation' => 'upsert', 'record' => hbook()],
    ['kind' => 'hadith', 'operation' => 'upsert', 'record' => hhadith()],
]];
$preview = $call('hadith_preview_import', ['payload' => $payload]);
hcheck($preview['saved'] === false && $preview['published'] === false, 'preview saves nothing');
hcheck(hadithItem($db, 'hadith', 'mh:test-1') === null, 'nothing was written');
$args = ['payload' => $payload, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true];
hreject(fn () => $call('hadith_commit_import', array_replace($args, ['ownerConfirmed' => false])), 'confirmation');
hreject(fn () => hadithAgentCall($db, ['id' => 8], 'hadith_commit_import', $args), 'stale');
hreject(fn () => $call('hadith_commit_import', $args + ['publish' => true]), 'Unexpected');
$saved = $call('hadith_commit_import', $args);
hcheck($saved['saved'] === true && $saved['published'] === false, 'commit saves a draft');
$item = hadithItem($db, 'hadith', 'mh:test-1');
hcheck($item['status'] === 'draft' && $item['published_revision'] === null && $item['updated_by'] === 'mcp-key:7', 'an AI actor leaves a draft under its own key');
hcheck(hadithItem($db, 'book', 'test-book')['status'] === 'draft', 'books arrive as drafts too');

// A payload cannot smuggle in lifecycle fields.
$sneaky = ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert',
    'record' => hhadith('mh:sneaky', ['reviewStatus' => 'published'])]]];
$r = $call('hadith_preview_import', ['payload' => $sneaky]);
hcheck($r['errors'] === 1 && $r['confirmation'] === null && str_contains($r['results'][0]['errors'][0], 'unknown field'), 'status fields are refused');
hreject(fn () => $call('hadith_preview_import', ['payload' => ['schemaVersion' => 1, 'items' => [['kind' => 'source', 'operation' => 'upsert', 'record' => hsource('x', 'allowed')]]]]), 'sources are not importable');

// --- Reading -------------------------------------------------------------------
$books = $call('hadith_list_books')['books'];
hcheck($books[0]['id'] === 'test-book' && $books[0]['hadiths'] === 1 && $books[0]['expectedCount'] === 2, 'books with counts');
$get = $call('hadith_get_item', ['kind' => 'hadith', 'id' => 'mh:test-1']);
hcheck($get['revision'] === 1 && $get['status'] === 'draft' && $get['record']['stableId'] === 'mh:test-1', 'item with its revision token');
hcheck($get['publishBlockers'] !== [], 'blockers are listed (the book is not published yet)');
hcheck($get['history'][0]['actor'] === 'mcp-key:7', 'history');
hcheck($call('hadith_get_book', ['id' => 'test-book'])['entries'] === 1, 'book entries');

// The number crosswalk reads the book entry index and verifies wording; it never guesses.
$number = (string) hadithLatestBody($db, 'hadith', 'mh:test-1')['entries'][0]['number'];
$word = mb_substr((string) hadithLatestBody($db, 'hadith', 'mh:test-1')['text']['en'], 0, 12);
$hit = $call('hadith_resolve_number', ['bookId' => 'test-book', 'number' => $number, 'excerpt' => $word]);
hcheck($hit['candidates'][0]['stableId'] === 'mh:test-1' && $hit['candidates'][0]['excerptMatches'] === true, 'printed number resolves to the stable id');
$wrong = $call('hadith_resolve_number', ['bookId' => 'test-book', 'number' => $number, 'excerpt' => 'words that are not there']);
hcheck($wrong['candidates'][0]['excerptMatches'] === false, 'a number alone is not a match');
hcheck($call('hadith_resolve_number', ['bookId' => 'test-book', 'number' => '999999'])['candidates'] === [], 'an unknown number gives nothing');
hreject(fn () => $call('hadith_resolve_number', ['bookId' => 'test-book', 'number' => '1%']), 'Invalid number');
hcheck($call('hadith_list_items', ['kind' => 'hadith', 'status' => 'draft'])['total'] === 1, 'list by status');
hcheck($call('hadith_list_items', ['kind' => 'hadith', 'bookId' => 'test-book'])['total'] === 1, 'list by book');
hreject(fn () => $call('hadith_get_item', ['kind' => 'hadith', 'id' => 'mh:none']), 'not found');

// --- hadith_get_items: batch read with a response budget ------------------------
$batch = $call('hadith_get_items', ['ids' => ['mh:test-1', 'mh:none']]);
hcheck($batch['kind'] === 'hadith' && count($batch['items']) === 1 && $batch['items'][0]['id'] === 'mh:test-1'
    && $batch['items'][0]['revision'] === 1 && $batch['items'][0]['status'] === 'draft' && $batch['items'][0]['record']['stableId'] === 'mh:test-1', 'batch read returns the record with its revision token');
hcheck($batch['missing'] === ['mh:none'] && $batch['notReturned'] === [] && $batch['truncated'] === false, 'unknown ids are reported, not fatal');
hcheck($batch['items'][0]['record'] === $get['record'] && $batch['items'][0]['publishBlockers'] === $get['publishBlockers'], 'same content as hadith_get_item');
hreject(fn () => $call('hadith_get_items', ['ids' => []]), 'ids');
hreject(fn () => $call('hadith_get_items', ['ids' => array_map(static fn (int $i): string => 'mh:x-' . $i, range(1, 51))]), 'ids');
hreject(fn () => $call('hadith_get_items', ['ids' => ['mh:test-1', 'mh:test-1']]), 'Duplicate');
hreject(fn () => $call('hadith_get_items', ['ids' => ['bad id!']]), 'Invalid id');
hreject(fn () => $call('hadith_get_items', ['ids' => ['mh:test-1'], 'maxBytes' => 10]), 'maxBytes');
hreject(fn () => $call('hadith_get_items', ['ids' => ['mh:test-1'], 'maxBytes' => 2000000]), 'maxBytes');
hreject(fn () => $call('hadith_get_items', ['ids' => ['mh:test-1'], 'kind' => 'bogus']), 'kind');
hreject(fn () => $call('hadith_get_items', ['ids' => ['mh:test-1'], 'surprise' => 1]), 'Unexpected');
hreject(fn () => $call('hadith_get_items', []), 'missing');
// Budget: records that do not fit are listed, never cut; the first record is always returned.
$one = strlen((string) json_encode($batch['items'][0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$bulkDb = hdb();
$bulkCall = static fn (string $tool, array $args = []): array => hadithAgentCall($bulkDb, $key, $tool, $args);
hadithSave($bulkDb, 'source', hsource(), 0, 'user:1');
$ids = [];
for ($i = 1; $i <= 6; $i++) {
    $ids[] = 'mh:bulk-' . $i;
    hadithSave($bulkDb, 'hadith', hhadith('mh:bulk-' . $i, ['entries' => [['bookId' => 'test-book', 'chapterId' => 'test-book-ch1', 'number' => (string) $i, 'order' => $i, 'edition' => '']]]), 0, 'user:1');
}
$all = $bulkCall('hadith_get_items', ['ids' => $ids]);
hcheck(count($all['items']) === 6 && $all['truncated'] === false && array_column($all['items'], 'id') === $ids, 'six records come back in the requested order');
// maxBytes is a hard cap on the WHOLE JSON-RPC response (envelope, text copy and structured copy), measured on the real encoding.
$sizeOf = static fn (array $out): int => agentToolResponseBytes($out);
hcheck($sizeOf($all) <= 262144 && $all['responseBytes'] >= $sizeOf($all) && $all['responseBytes'] - $sizeOf($all) < 64, 'responseBytes is an upper bound within a few bytes of the real size');
$oneBytes = $bulkCall('hadith_get_items', ['ids' => [$ids[0]]])['responseBytes'];
hcheck($oneBytes > 4096, 'one record, both copies counted, is larger than the smallest budget: ' . $oneBytes);
$tooSmall = $bulkCall('hadith_get_items', ['ids' => $ids, 'maxBytes' => 4096]);
hcheck($tooSmall['items'] === [] && count($tooSmall['tooLarge']) === 6 && $tooSmall['truncated'] === true && $sizeOf($tooSmall) <= 4096, 'a record that cannot fit alone is never forced in');
hcheck($tooSmall['tooLarge'][0]['id'] === $ids[0] && $tooSmall['tooLarge'][0]['requiredMaxBytes'] > 4096 && $tooSmall['tooLarge'][0]['requiredMaxBytes'] <= 1048576, 'and says what budget it needs');
$need = $tooSmall['tooLarge'][0]['requiredMaxBytes'];
$retry = $bulkCall('hadith_get_items', ['ids' => [$ids[0]], 'maxBytes' => max(4096, $need)]);
hcheck(count($retry['items']) === 1 && $retry['tooLarge'] === [] && $sizeOf($retry) <= $need, 'asking again with that budget returns it, within the budget: ' . json_encode([$need, $sizeOf($retry), $retry['tooLarge'], count($retry['items'])]));
// A budget for about two and a half records: whole records, in order, the rest listed; the real size never exceeds the cap.
$cap = (int) ($oneBytes * 2.5);
$part = $bulkCall('hadith_get_items', ['ids' => $ids, 'maxBytes' => $cap]);
hcheck($part['truncated'] === true && count($part['items']) >= 1 && count($part['items']) < 6 && $part['tooLarge'] === []
    && array_merge(array_column($part['items'], 'id'), $part['notReturned']) === $ids && $sizeOf($part) <= $cap, 'records that fit together are returned whole, the rest are listed, and the response is within the cap');
for ($n = 1; $n <= 6; $n++) {
    $cap = 4096 + $n * 997;
    $r = $bulkCall('hadith_get_items', ['ids' => $ids, 'maxBytes' => $cap]);
    hcheck($sizeOf($r) <= $cap, 'never over the cap (' . $cap . '): ' . $sizeOf($r));
}
// A genuinely large record (a long explanation) is handled the same way, and a small one after it still comes back.
$long = hhadith('mh:long', ['entries' => [['bookId' => 'test-book', 'chapterId' => 'test-book-ch1', 'number' => '90', 'order' => 90, 'edition' => '']],
    'explanation' => ['ar' => str_repeat('شرح طويل ', 20000), 'en' => '']]);
hadithSave($bulkDb, 'hadith', $long, 0, 'user:1');
$mixed = $bulkCall('hadith_get_items', ['ids' => ['mh:long', $ids[0]], 'maxBytes' => 65536]);
hcheck(array_column($mixed['tooLarge'], 'id') === ['mh:long'] && array_column($mixed['items'], 'id') === [$ids[0]] && $sizeOf($mixed) <= 65536, 'a large record is reported, not forced in, and does not block the others');
$whole = $bulkCall('hadith_get_items', ['ids' => ['mh:long'], 'maxBytes' => 1048576]);
hcheck(count($whole['items']) === 1 && $sizeOf($whole) <= 1048576, 'and it can be read whole with a larger budget');
hcheck($bulkCall('hadith_get_item', ['kind' => 'hadith', 'id' => 'mh:long'])['record']['explanation']['ar'] === $long['explanation']['ar'], 'hadith_get_item still reads one record without a cap');
// The lists of ids alone can exceed a small cap: a small clear error, never a silent loss and never an over-cap answer.
$manyMissing = array_map(static fn (int $i): string => 'mh:' . str_pad((string) $i, 64, 'z', STR_PAD_LEFT), range(1, 50));
hreject(fn () => $call('hadith_get_items', ['ids' => $manyMissing, 'maxBytes' => 4096]), 'maxBytes 4096 is too small');
$fits = $call('hadith_get_items', ['ids' => $manyMissing, 'maxBytes' => 65536]);
hcheck($fits['missing'] === $manyMissing && $fits['items'] === [] && agentToolResponseBytes($fits) <= 65536, 'with room, all fifty ids are reported as missing');
hcheck(agentToolResponseBytes($fits) > 4096, 'and they really do not fit in 4096 bytes: ' . agentToolResponseBytes($fits));
// The request id of the call is counted in the size (a short one leaves more room than the longest allowed one).
$withDefault = agentToolResponseBytes($fits);
agentRequestId(7);
$withShort = agentToolResponseBytes($fits);
agentRequestId(null);
hcheck($withShort < $withDefault && $withDefault - $withShort >= 100, 'the size uses the real request id when one is set (' . $withShort . ' < ' . $withDefault . ')');
hcheck(agentRequestIdValid(1) && agentRequestIdValid('a') && agentRequestIdValid(null) && agentRequestIdValid(str_repeat('a', 126))
    && !agentRequestIdValid(str_repeat('a', 127)) && !agentRequestIdValid([1]) && !agentRequestIdValid(1.5) && !agentRequestIdValid(true), 'request id validity');
hcheck($call('hadith_get_items', ['kind' => 'book', 'ids' => ['test-book']])['items'][0]['record']['id'] === 'test-book', 'other kinds work too');
$sources = $call('hadith_list_sources')['sources'];
hcheck(count($sources) === 2 && !isset($sources[0]['notes']), 'sources are listed with their licence facts');
hcheck($call('hadith_get_coverage')['drafts'] === 1, 'coverage');

// --- Revision tokens stop an AI from overwriting a newer edit ------------------
$update = static fn (int $rev, string $title): array => ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'update',
    'expectedRevision' => $rev, 'record' => hhadith('mh:test-1', ['title' => ['ar' => $title, 'en' => '']])]]];
$p = $call('hadith_preview_import', ['payload' => $update(1, 'عنوان ١')]);
hadithSave($db, 'hadith', hhadith('mh:test-1', ['title' => ['ar' => 'تعديل بشري', 'en' => '']]), 1, 'user:5');
hreject(fn () => $call('hadith_commit_import', ['payload' => $update(1, 'عنوان ١'), 'confirmation' => $p['confirmation'], 'ownerConfirmed' => true]), 'errors');
hcheck(hadithLatestBody($db, 'hadith', 'mh:test-1')['title']['ar'] === 'تعديل بشري', 'the newer human edit survived');
$stale = $call('hadith_preview_import', ['payload' => $update(1, 'عنوان ٢')]);
hcheck($stale['results'][0]['status'] === 'conflict', 'an old revision token is a conflict');

// --- Even an approved, human-reviewed record cannot be changed state by tools --
$reviewer = huser();
hlibrary($db2 = hdb());
$before = hadithItem($db2, 'hadith', 'hadeethenc:9001');
$rev = (int) $before['revision'];
$mut = hadithImportRun($db2, ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => $rev,
    'record' => hhadith('hadeethenc:9001', ['legacyId' => '9001', 'title' => ['ar' => 'عنوان آخر', 'en' => '']])]]], 'mcp-key:7');
$after = hadithItem($db2, 'hadith', 'hadeethenc:9001');
hcheck($mut['saved'] === false, 'a preview alone changes nothing');
hcheck($after['status'] === 'published' && (int) $after['revision'] === $rev, 'a preview leaves published content alone');
hadithImportRun($db2, ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => $rev,
    'record' => hhadith('hadeethenc:9001', ['legacyId' => '9001', 'title' => ['ar' => 'عنوان آخر', 'en' => '']])]]], 'mcp-key:7', $mut['confirmation']);
$after = hadithItem($db2, 'hadith', 'hadeethenc:9001');
hcheck($after['status'] === 'draft' && (int) $after['published_revision'] === $rev, 'an AI edit becomes an unapproved draft; the live revision stays');
hcheck(hadithPublishedBody($db2, 'hadith', 'hadeethenc:9001')['title']['ar'] === 'عنوان اختبار', 'users still get the reviewed wording');

// --- Finding records by what is inside them, and reading their history --------------------------------
$found = $call('hadith_find_hadiths', ['missing' => 'translation']);
hcheck(isset($found['total'], $found['items']), 'find by a missing field');
$found = $call('hadith_find_hadiths', ['source' => 'test-source']);
hcheck($found['total'] >= 1 && $found['items'][0]['kind'] === 'hadith', 'find by source');
hcheck($call('hadith_find_hadiths', ['topic' => 'topic-1', 'limit' => 1])['items'] !== null, 'find by topic with paging');
hcheck($call('hadith_find_hadiths', ['missing' => 'nonsense'])['total'] === 0, 'an unknown field name matches nothing');
hreject(fn () => $call('hadith_find_hadiths', ['surprise' => 'x']), 'Unexpected');
$history = $call('hadith_list_revisions', ['kind' => 'hadith', 'id' => 'mh:test-1']);
hcheck(count($history['revisions']) >= 1 && $history['revisions'][0]['actor'] !== '' && in_array('mcp-key:7', array_column($history['revisions'], 'actor'), true) && strlen($history['revisions'][0]['contentHash']) === 12, 'revision history lists who saved each revision');
hreject(fn () => $call('hadith_list_revisions', ['kind' => 'hadith', 'id' => 'mh:none']), 'not found');
// An AI cannot ask for a link to be removed: the batch schema does not allow it, and the importer refuses it.
$removal = $call('hadith_preview_import', ['payload' => ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => (int) hadithItem($db, 'hadith', 'mh:test-1')['revision'],
    'record' => hhadith('mh:test-1'), 'removeEntries' => [['bookId' => 'test-book', 'edition' => '', 'number' => '1']]]]]]);
hcheck($removal['errors'] === 1 && $removal['confirmation'] === null && str_contains($removal['results'][0]['errors'][0], 'owner or reviewer'), 'a connector cannot remove a link to a book');

echo "Hadith MCP checks passed\n";
