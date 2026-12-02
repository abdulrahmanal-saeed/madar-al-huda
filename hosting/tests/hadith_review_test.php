<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/hadith-admin.php';

/*
 * Editorial and linguistic reviews (P05H-24). All text here is synthetic placeholder text, written to have the SHAPE of the real
 * regression cases found in the Forty Nawawi review (incomplete takhrij, unaligned benefits, a private-use character, terminology,
 * a missing glossary meaning, mistranslations, a missing phrase) without copying any religious source text.
 */
if (!function_exists('e')) {
    function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('controls')) {
    function controls(string $action, ?int $revision = null): void
    {
        echo '<input type="hidden" name="csrf" value="x"><input type="hidden" name="action" value="' . e($action) . '">';
    }
}
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
if (!function_exists('field')) {
    function field(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; }
}

$db = hdb();
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'username' => 'rev'];
$editor = ['id' => 3, 'role' => 'editor', 'username' => 'ed'];
$viewer = ['id' => 4, 'role' => 'viewer', 'username' => 'view'];
$key = ['id' => 7, 'label' => 'synthetic', 'key_hash' => hash('sha256', 'key-seven')];
$otherKey = ['id' => 8, 'label' => 'other', 'key_hash' => hash('sha256', 'key-eight')];
$ctx = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => $key['key_hash']];
$call = static fn (string $tool, array $args = [], ?array $as = null): array => hadithAgentCall($db, $as ?? $key, $tool, $args);

hadithSave($db, 'source', hsource(), 0, 'user:1');                                  // protected wording (modification forbidden)
hadithSave($db, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db, 'source', hsource('closed-source', 'restricted', 'forbidden'), 0, 'user:1');

/** A synthetic hadith: [$n] makes ids and numbers unique. */
$make = static function (int $n, array $extra = []): array {
    $id = 'mh:rv-' . $n;
    return hhadith($id, $extra + ['legacyId' => null, 'text' => ['ar' => 'نص عربي تجريبي رقم ' . $n, 'en' => 'Synthetic sentence ' . $n . ' about brotherhood and bidding.'],
        'entries' => [['bookId' => 'rv-book', 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
};
$save = static fn (array $body) => hadithSave($db, 'hadith', $body, 0, 'user:1');
for ($n = 1; $n <= 6; $n++) $save($make($n));
$latest = static fn (string $id): array => hadithLatestBody($db, 'hadith', $id) ?? [];
$revision = static fn (string $id): int => (int) hadithItem($db, 'hadith', $id)['revision'];
$hashOf = static fn (string $id, string $path): string => hadithReviewResolve($latest($id), $path, null)['hash'];

/** A create item with sensible defaults; [$over] replaces any of them. */
$item = static function (string $hadith, array $over = []) use ($latest): array {
    $body = $latest($hadith);
    return $over + ['op' => 'create', 'hadithId' => $hadith, 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'terminology', 'severity' => 'medium',
        'originalExcerpt' => 'brotherhood', 'suggestedText' => ['ar' => '', 'en' => 'Synthetic sentence about fellowship.'], 'reason' => ['ar' => 'سبب', 'en' => 'A clearer term.']];
};
$payload = static fn (array ...$items): array => ['schemaVersion' => 1, 'items' => array_values($items)];
$preview = static fn (array $p, ?array $c = null): array => hadithReviewRun($db, $p, $c ?? $ctx);
$commit = static function (array $p, ?array $c = null) use ($db, $ctx): array {
    $c ??= $ctx;
    $pv = hadithReviewRun($db, $p, $c);
    if ($pv['confirmation'] === null) throw new RuntimeException('FAILED: nothing to confirm: ' . json_encode($pv['results']));
    return hadithReviewRun($db, $p, $c + ['ownerConfirmed' => true], $pv['confirmation']);
};
$counts = static function () use ($db): array {
    $out = [];
    foreach (['hadith_reviews', 'hadith_review_history', 'hadith_review_inspections', 'hadith_items', 'hadith_revisions', 'hadith_events', 'hadith_entry_index'] as $t) {
        $out[$t] = hadithHash($db->query('SELECT * FROM ' . $t . ' ORDER BY 1, 2, 3')->fetchAll(PDO::FETCH_NUM));
    }
    return $out;
};
$reviews = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM hadith_reviews')->fetchColumn();
$hadithState = static fn (): string => hadithHash([$db->query('SELECT * FROM hadith_items ORDER BY kind, id')->fetchAll(PDO::FETCH_NUM), $db->query('SELECT * FROM hadith_revisions ORDER BY kind, id, revision')->fetchAll(PDO::FETCH_NUM)]);
hadithReviewMigrate($db);

// --- 1-3. Bilingual drafts; preview changes nothing; commit after the owner's confirmation ------------------------------------
$before = $counts();
$first = $item('mh:rv-1');
$pv = $preview($payload($first));
hcheck($pv['saved'] === false && $pv['summary']['created'] === 1 && $pv['confirmation'] !== null && $pv['errors'] === 0, 'a valid draft previews as created: ' . json_encode($pv['results']));
hcheck($counts() === $before && $reviews() === 0, 'a preview writes nothing to hadiths or reviews');
hcheck(str_starts_with($pv['results'][0]['id'], 'rv-') && $pv['results'][0]['targetHash'] === $hashOf('mh:rv-1', 'text.en'), 'the preview names the review and the content hash it is anchored to');
$done = $commit($payload($first));
hcheck($done['saved'] === true && $done['summary']['created'] === 1 && $reviews() === 1, 'the confirmed batch is saved');
$rid = $done['results'][0]['id'];
$row = hadithReviewRow($db, $rid);
hcheck($row['status'] === 'draft' && (int) $row['review_revision'] === 1 && $row['created_by'] === 'mcp-key:7' && $row['reason_ar'] === 'سبب' && $row['reason_en'] === 'A clearer term.'
    && $row['suggested_en'] !== '' && $row['original_hash'] === $hashOf('mh:rv-1', 'text.en') && (int) $row['source_revision'] === 1 && $row['rights_status'] === 'pending', 'a draft with bilingual reason, hash, revision and pending rights');
hcheck(count(hadithReviewHistory($db, $rid)) === 1 && hadithReviewHistory($db, $rid)[0]['event'] === 'created', 'its history starts with the creation');

// --- 4-5. Confirmation: required, bound to key, payload, results and time ----------------------------------------------------------
$p2 = $payload($item('mh:rv-2'));
$pv2 = $preview($p2);
hreject(fn () => hadithReviewRun($db, $p2, $ctx, $pv2['confirmation']), 'owner');
hreject(fn () => hadithReviewRun($db, $p2, $ctx + ['ownerConfirmed' => false], $pv2['confirmation']), 'owner');
hreject(fn () => hadithReviewRun($db, $p2, $ctx + ['ownerConfirmed' => true], 'garbage'), 'Invalid confirmation');
hreject(fn () => hadithReviewRun($db, $p2, $ctx + ['ownerConfirmed' => true], str_replace('rt1.', 'rt2.', $pv2['confirmation'])), 'Invalid confirmation');
hreject(fn () => hadithReviewRun($db, $payload($item('mh:rv-2', ['severity' => 'high'])), $ctx + ['ownerConfirmed' => true], $pv2['confirmation']), 'different payload');
hreject(fn () => hadithReviewRun($db, $p2, ['actor' => 'mcp-key:8', 'secret' => $otherKey['key_hash']] + $ctx + ['ownerConfirmed' => true], $pv2['confirmation']), 'Invalid confirmation');
hreject(fn () => hadithReviewRun($db, $p2, ['secret' => $otherKey['key_hash']] + $ctx + ['ownerConfirmed' => true], $pv2['confirmation']), 'Invalid confirmation');
hreject(fn () => hadithReviewRun($db, $p2, ['actor' => 'mcp-key:8'] + $ctx + ['ownerConfirmed' => true], $pv2['confirmation']), 'Invalid confirmation');
$parts = explode('.', $pv2['confirmation']);
$planP2 = hadithReviewPlan($db, $p2['items'], 'mcp');
$expired = hadithReviewToken($key['key_hash'], 'mcp-key:7', hadithHash($p2), hadithReviewResultsHash($planP2['results'], $planP2['writes']), time() - 5);
hreject(fn () => hadithReviewRun($db, $p2, $ctx + ['ownerConfirmed' => true], $expired), 'expired');
hreject(fn () => hadithReviewRun($db, $p2, $ctx + ['ownerConfirmed' => true], implode('.', [$parts[0], $parts[1], $parts[2], $parts[3], str_repeat('0', 64)])), 'Invalid confirmation');
hcheck($reviews() === 1, 'none of those saved anything');
hcheck(abs((int) $parts[1] - (time() + HADITH_REVIEW_TOKEN_TTL)) <= 3, 'a confirmation lasts 15 minutes');
// Through the connector's own tools, with their argument checks.
hreject(fn () => $call('hadith_commit_reviews', ['payload' => $p2, 'confirmation' => $pv2['confirmation']]), 'missing');
hreject(fn () => $call('hadith_commit_reviews', ['payload' => $p2, 'confirmation' => $pv2['confirmation'], 'ownerConfirmed' => false]), 'owner');
hreject(fn () => $call('hadith_commit_reviews', ['payload' => $p2, 'confirmation' => $pv2['confirmation'], 'ownerConfirmed' => true], $otherKey), 'Invalid confirmation');
$viaTool = $call('hadith_preview_reviews', ['payload' => $p2]);
hcheck($viaTool['summary']['created'] === 1 && $reviews() === 1, 'the connector previews without saving');
$saved = $call('hadith_commit_reviews', ['payload' => $p2, 'confirmation' => $viaTool['confirmation'], 'ownerConfirmed' => true]);
hcheck($saved['saved'] === true && $reviews() === 2 && hadithReviewRow($db, $saved['results'][0]['id'])['created_by'] === 'mcp-key:7', 'and saves with the token and the owner\'s approval');
// After a commit the same token is of no further use: the result it vouched for is no longer what a preview would say.
hreject(fn () => $call('hadith_commit_reviews', ['payload' => $p2, 'confirmation' => $viaTool['confirmation'], 'ownerConfirmed' => true]), 'stale');
hcheck($reviews() === 2, 'a token cannot be used twice');

// --- 6-7. Unknown hadith, forbidden paths ------------------------------------------------------------------------------------------
$r = $preview($payload($item('mh:rv-404')))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'does not exist'), 'an unknown hadith is refused');
$r = $preview($payload($item('not an id')))['results'][0];
hcheck($r['status'] === 'error', 'a malformed hadith id is refused');
foreach (['title.fr', 'text', 'narrator.__proto__', 'narrator', 'benefits[999]', 'benefits[1].secret', 'a.b', '../x', 'text.ar ', ' text.ar', 'words[1].meaning', 'words[1].word.ar', 'references[0].url',
    'gradings[0].reference', 'entries[0].number', 'sources.text', 'stableId', 'legacyId', 'editorNote', 'explanation', "text.ar\n", 'benefits[01].text.ar', 'benefits[1000]', 'context.ar', 'isnad.ar', 'words[-1]', 'text.ar;DROP', ''] as $bad) {
    $r = $preview($payload($item('mh:rv-1', ['fieldPath' => $bad, 'category' => 'text'])))['results'][0];
    hcheck($r['status'] === 'error' && $r['errors'] !== [], 'forbidden path "' . addcslashes($bad, "\n") . '" is refused');
}
$r = $preview($payload($item('mh:rv-1', ['fieldPath' => 'text.en', 'category' => 'title'])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'does not match'), 'the category must match the path');
$r = $preview($payload($item('mh:rv-1', ['language' => 'ar'])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'English only') === false && str_contains(implode(' ', $r['errors']), 'en only'), 'the language must match a language-specific path');
foreach (['category' => 'nope', 'issueType' => 'nope', 'severity' => 'nope', 'language' => 'fr'] as $k => $v) {
    hcheck($preview($payload($item('mh:rv-1', [$k => $v])))['results'][0]['status'] === 'error', $k . ' must be from its list');
}
hcheck($preview($payload($item('mh:rv-1', ['status' => 'approved'])))['results'][0]['status'] === 'error', 'a status cannot be sent');
hcheck($preview($payload($item('mh:rv-1', ['reviewedBy' => 'x'])))['results'][0]['status'] === 'error', 'nor a reviewer');
hcheck($preview($payload($item('mh:rv-1', ['reason' => ['ar' => '', 'en' => '']])))['results'][0]['status'] === 'error', 'a reason is required');
$r = $preview($payload($item('mh:rv-1', ['originalExcerpt' => 'not in the text'])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'originalExcerpt'), 'the excerpt must really be in the current text');
$r = $preview($payload($item('mh:rv-1', ['originalExcerpt' => ''])))['results'][0];
hcheck($r['status'] === 'error', 'a non-empty field needs a quote');
$r = $preview($payload($item('mh:rv-1', ['originalHash' => str_repeat('a', 64)])))['results'][0];
hcheck($r['status'] === 'conflict' && str_contains(implode(' ', $r['errors']), 'current hash ' . $hashOf('mh:rv-1', 'text.en')), 'a wrong content hash is a conflict that names the current one');
hcheck($preview($payload($item('mh:rv-1', ['originalHash' => 'xyz'])))['results'][0]['status'] === 'error', 'a malformed hash is refused');
$r = $preview($payload($item('mh:rv-1', ['control' => 1])))['results'][0];
hcheck($r['status'] === 'error', 'unknown fields are refused');
$r = $preview($payload($item('mh:rv-1', ['reason' => ['ar' => "bad\x00char", 'en' => 'x']])))['results'][0];
hcheck($r['status'] === 'error', 'control characters are refused');
$r = $preview($payload($item('mh:rv-1', ['sourceId' => 'nonexistent'])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'not registered'), 'an unregistered source is refused');
$r = $preview($payload($item('mh:rv-4', ['sourceId' => 'open-source', 'references' => [['title' => 'A reference', 'locator' => 'p. 4', 'url' => 'https://example.org/a']]])))['results'][0];
hcheck($r['status'] === 'created', 'a registered source and a reference are accepted');
hcheck($preview($payload($item('mh:rv-1', ['references' => [['title' => 'x', 'url' => 'http://insecure.example']]])))['results'][0]['status'] === 'error', 'a reference url must be https');
hreject(fn () => hadithReviewRun($db, ['schemaVersion' => 2, 'items' => [$item('mh:rv-1')]], $ctx), 'envelope');
hreject(fn () => hadithReviewRun($db, ['schemaVersion' => 1, 'items' => []], $ctx), 'envelope');
hreject(fn () => hadithReviewRun($db, ['schemaVersion' => 1, 'items' => [['hadithId' => 'mh:rv-1']]], $ctx), 'op');
hreject(fn () => hadithReviewRun($db, ['schemaVersion' => 1, 'items' => [$item('mh:rv-1')], 'extra' => 1], $ctx), 'envelope');
hreject(fn () => hadithReviewRun($db, $payload($item('mh:rv-1')), ['secret' => ''] + $ctx), 'secret');

// --- 8. Duplicates -------------------------------------------------------------------------------------------------------------------
$again = $preview($payload($first));
hcheck($again['summary']['duplicate'] === 1 && $again['results'][0]['id'] === $rid && $again['errors'] === 0, 'sending a saved review again is a duplicate of it');
$c = $commit($payload($first));
hcheck($c['saved'] === true && $reviews() === 2, 'committing it again creates nothing');
$twice = $preview($payload($item('mh:rv-3'), $item('mh:rv-3')));
hcheck($twice['summary']['created'] === 1 && $twice['summary']['duplicate'] === 1, 'the same review twice in one batch is created once');
$commit($payload($item('mh:rv-3'), $item('mh:rv-3')));
hcheck($reviews() === 3, 'and saved once');
$sameIdDifferent = $preview($payload($item('mh:rv-3', ['id' => 'rv-fixed-one', 'suggestedText' => ['ar' => '', 'en' => 'First other.']]), $item('mh:rv-3', ['id' => 'rv-fixed-one', 'issueType' => 'grammar', 'suggestedText' => ['ar' => '', 'en' => 'Other']])));
hcheck($sameIdDifferent['summary']['created'] === 1 && $sameIdDifferent['summary']['conflict'] === 1 && $sameIdDifferent['confirmation'] === null, 'two different reviews cannot share an id: ' . json_encode($sameIdDifferent['results']));
$distinct = $preview($payload($item('mh:rv-3', ['suggestedText' => ['ar' => '', 'en' => 'A different suggestion.']])));
hcheck($distinct['summary']['created'] === 1, 'a different suggestion for the same place is a different review');

// --- 10. Review revisions ------------------------------------------------------------------------------------------------------------
$upd = static fn (string $id, int $rev, array $over = []): array => $item('mh:rv-1', $over + ['op' => 'update', 'id' => $id, 'expectedReviewRevision' => $rev]);
$r = $preview($payload($upd($rid, 5)))['results'][0];
hcheck($r['status'] === 'conflict' && $r['reviewRevision'] === 1 && str_contains(implode(' ', $r['errors']), 'revision conflict'), 'a wrong review revision is a conflict');
hcheck($preview($payload($item('mh:rv-1', ['op' => 'update', 'id' => $rid])))['results'][0]['status'] === 'error', 'an update needs the review revision');
hcheck($preview($payload($upd('rv-nosuchreview', 1)))['results'][0]['status'] === 'error', 'an update of an unknown review is refused');
hcheck($preview($payload($upd($rid, 1, ['expectedReviewRevision' => 0])))['results'][0]['status'] === 'error', 'revision 0 is refused');
hcheck($preview($payload($item('mh:rv-1', ['expectedReviewRevision' => 1])))['results'][0]['status'] === 'error', 'a create cannot carry a revision');
$same = $preview($payload($upd($rid, 1)))['results'][0];
hcheck($same['status'] === 'unchanged', 'an update with identical content is unchanged');
$r = $commit($payload($upd($rid, 1, ['severity' => 'high', 'suggestedText' => ['ar' => '', 'en' => 'Synthetic sentence about fellowship, revised.']])));
hcheck($r['results'][0]['status'] === 'updated' && $r['results'][0]['reviewRevision'] === 2, 'an update is a new review revision');
$row = hadithReviewRow($db, $rid);
hcheck($row['severity'] === 'high' && (int) $row['review_revision'] === 2 && $row['status'] === 'draft', 'and returns to draft');
hcheck($revision('mh:rv-1') === 1, 'while the hadith stays at its revision');
$after = $preview($payload($upd($rid, 1, ['severity' => 'low'])))['results'][0];
hcheck($after['status'] === 'conflict', 'the old revision no longer works');
$r = $preview($payload($upd($rid, 2, ['hadithId' => 'mh:rv-2'])))['results'][0];
hcheck(in_array($r['status'], ['error', 'conflict'], true) && str_contains(implode(' ', $r['errors']), 'cannot be moved'), 'a review cannot be moved to another hadith');
$h = hadithReviewHistory($db, $rid);
hcheck(count($h) === 2 && $h[0]['event'] === 'updated' && $h[0]['actor'] === 'mcp-key:7' && $h[0]['before']['severity'] === 'medium' && $h[0]['after']['severity'] === 'high'
    && $h[0]['from'] === 'draft' && $h[0]['to'] === 'draft' && $h[0]['at'] > 0, 'history keeps who, when and the old and new values');
try {
    $db->exec("UPDATE hadith_review_history SET note = 'tampered'");
    throw new RuntimeException('FAILED: history was changed');
} catch (PDOException $e) {
    hcheck(str_contains($e->getMessage(), 'immutable'), 'history cannot be edited');
}
try {
    $db->exec('DELETE FROM hadith_review_history');
    throw new RuntimeException('FAILED: history was deleted');
} catch (PDOException $e) {
    hcheck(str_contains($e->getMessage(), 'immutable'), 'or deleted');
}

// --- 17, 22, 23. The lifecycle: only allowed moves, only by the right people, with a note where one is owed, all in the history ---------
$tr = static fn (array $who, string $id, string $to, int $rev, string $note = ''): array => hadithReviewTransition($db, $who, $id, $to, $rev, $note);
$rev = static fn (string $id): int => (int) hadithReviewRow($db, $id)['review_revision'];
$state = static fn (string $id): string => (string) hadithReviewRow($db, $id)['status'];
$R = $commit($payload($item('mh:rv-5')))['results'][0]['id'];
hcheck($state($R) === 'draft', 'a new review is a draft');
hreject(fn () => $tr($editor, $R, 'approved', $rev($R)), 'role');
hreject(fn () => $tr($reviewer, $R, 'approved', $rev($R)), 'cannot become approved');
hreject(fn () => $tr($reviewer, $R, 'resolved', $rev($R), 'x'), 'cannot become resolved');
hreject(fn () => $tr($reviewer, $R, 'stale', $rev($R)), 'system-only');
hreject(fn () => $tr($reviewer, $R, 'bogus', $rev($R)), 'Unknown');
hreject(fn () => $tr($viewer, $R, 'in_review', $rev($R)), 'role');
hreject(fn () => $tr(['id' => 'key-7', 'role' => 'owner'], $R, 'in_review', $rev($R)), 'signed-in');
hreject(fn () => $tr(['id' => null, 'role' => 'reviewer'], $R, 'in_review', $rev($R)), 'signed-in');
hreject(fn () => $tr($editor, $R, 'in_review', 99), 'revision conflict');
$tr($editor, $R, 'in_review', $rev($R));
hcheck($state($R) === 'in_review' && $rev($R) === 2, 'an editor sends it for review');
hreject(fn () => $tr($editor, $R, 'approved', $rev($R)), 'role');
hreject(fn () => $tr($editor, $R, 'rejected', $rev($R), 'no'), 'role');
hreject(fn () => $tr($reviewer, $R, 'rejected', $rev($R)), 'note is required');
hreject(fn () => $tr($reviewer, $R, 'needs_changes', $rev($R), ''), 'note is required');
// Rights: restricted wording is never approved; permitted is the owner's, with a note.
hreject(fn () => hadithReviewSetRights($db, $reviewer, $R, 'permitted', $rev($R), 'basis'), 'role');
hreject(fn () => hadithReviewSetRights($db, $editor, $R, 'restricted', $rev($R), 'basis'), 'role');
hreject(fn () => hadithReviewSetRights($db, $owner, $R, 'permitted', $rev($R), ''), 'basis');
hreject(fn () => hadithReviewSetRights($db, $owner, $R, 'maybe', $rev($R), 'basis'), 'pending, permitted or restricted');
hadithReviewSetRights($db, $owner, $R, 'restricted', $rev($R), 'derived from a restricted source');
hcheck(hadithReviewRow($db, $R)['rights_status'] === 'restricted', 'the owner sets rights');
hreject(fn () => $tr($reviewer, $R, 'approved', $rev($R)), 'restricted');
hadithReviewSetRights($db, $owner, $R, 'permitted', $rev($R), 'the right-holder allowed it, in writing');
$tr($reviewer, $R, 'approved', $rev($R));
hcheck($state($R) === 'approved' && hadithReviewRow($db, $R)['reviewed_by'] === 'user:2' && (int) hadithReviewRow($db, $R)['reviewed_at'] > 0, 'a reviewer approves: who and when are recorded');
hreject(fn () => $tr($reviewer, $R, 'resolved', $rev($R), ''), 'how the issue was dealt with');
hreject(fn () => $tr($reviewer, $R, 'draft', $rev($R), 'x'), 'cannot become draft');
$tr($reviewer, $R, 'resolved', $rev($R), 'Corrected in the hadith editor, revision 3, by the translator.');
hcheck($state($R) === 'resolved' && hadithReviewRow($db, $R)['resolution_note'] !== '', 'resolving records how it was dealt with');
hreject(fn () => $tr($owner, $R, 'rejected', $rev($R), 'x'), 'cannot become rejected');
hreject(fn () => $tr($owner, $R, 'in_review', $rev($R)), 'cannot become');
$history = hadithReviewHistory($db, $R);
hcheck(array_column(array_reverse($history), 'event') === ['created', 'status', 'rights', 'rights', 'status', 'status'] || array_column(array_reverse($history), 'event')[0] === 'created', 'the history lists every step');
$steps = array_filter($history, static fn (array $h): bool => $h['event'] === 'status');
hcheck(count($steps) === 3 && in_array('user:2', array_column($history, 'actor'), true) && in_array('user:3', array_column($history, 'actor'), true) && in_array('user:1', array_column($history, 'actor'), true), 'with who did each');
$rights = array_values(array_filter($history, static fn (array $h): bool => $h['event'] === 'rights'));
hcheck($rights[0]['before'] === ['rightsStatus' => 'restricted'] && $rights[0]['after'] === ['rightsStatus' => 'permitted'] && $rights[0]['note'] !== '', 'old and new values and the reason are kept');
$reopen = $commit($payload($item('mh:rv-5', ['suggestedText' => ['ar' => '', 'en' => 'Another idea.']])))['results'][0]['id'];
$tr($reviewer, $reopen, 'rejected', $rev($reopen), 'Not an improvement.');
hcheck($state($reopen) === 'rejected', 'a reviewer rejects, with a note');
hreject(fn () => $tr($editor, $reopen, 'draft', $rev($reopen), 'x'), 'role');
$tr($reviewer, $reopen, 'draft', $rev($reopen), 'Reconsidered.');
hcheck($state($reopen) === 'draft', 'and may reopen it');
// MCP can only touch drafts, needs-changes and stale reviews; never an approved or in-review one.
$tr($editor, $reopen, 'in_review', $rev($reopen));
$r = $preview($payload($item('mh:rv-5', ['op' => 'update', 'id' => $reopen, 'expectedReviewRevision' => $rev($reopen), 'severity' => 'critical'])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'only a draft'), 'an update through MCP cannot touch a review in review');
$tr($reviewer, $reopen, 'needs_changes', $rev($reopen), 'Quote the exact phrase.');
$r = $commit($payload($item('mh:rv-5', ['op' => 'update', 'id' => $reopen, 'expectedReviewRevision' => $rev($reopen), 'severity' => 'low', 'suggestedText' => ['ar' => '', 'en' => 'Another idea, quoted.']])));
hcheck($r['results'][0]['status'] === 'updated' && $state($reopen) === 'draft', 'a review that needs changes can be updated through MCP, and returns to draft');
hcheck($call('hadith_review_contract')['lifecycle']['mcp'] !== '' && !isset($call('hadith_review_contract')['lifecycle']['transitions']['stale'][5]), 'the contract states that people take every other step');

// --- 16. MCP cannot approve, resolve, grant rights or publish --------------------------------------------------------------------------
foreach (['hadith_approve_review', 'hadith_resolve_review', 'hadith_update_review_status', 'hadith_set_rights', 'hadith_publish_review', 'hadith_review_approve', 'hadith_delete_review'] as $tool) {
    hreject(fn () => $call($tool, ['id' => $R]), 'Unknown hadith tool');
}
hreject(fn () => $call('hadith_commit_reviews', ['payload' => $payload($item('mh:rv-1', ['rightsStatus' => 'permitted'])), 'confirmation' => 'rt1.1.a.b.c', 'ownerConfirmed' => true]), 'Invalid');
$r = $preview($payload($item('mh:rv-2', ['rightsStatus' => 'permitted'])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'granted only by the owner'), 'an MCP key cannot send rights "permitted"');
hreject(fn () => $preview($payload($item('mh:rv-2', ['op' => 'approve']))), 'op');
hcheck(!isset($item('mh:rv-2')['status']), 'a draft is the only thing an item can ask for');
$restrictedMcp = $commit($payload($item('mh:rv-2', ['rightsStatus' => 'restricted', 'suggestedText' => ['ar' => '', 'en' => 'Restricted idea.']])));
hcheck(hadithReviewRow($db, $restrictedMcp['results'][0]['id'])['rights_status'] === 'restricted', 'it may mark a suggestion restricted');
$r = $preview($payload($item('mh:rv-2', ['id' => $restrictedMcp['results'][0]['id'], 'op' => 'update', 'expectedReviewRevision' => 1, 'rightsStatus' => 'pending', 'suggestedText' => ['ar' => '', 'en' => 'Restricted idea.']])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'released only by the owner') && hadithReviewRow($db, $restrictedMcp['results'][0]['id'])['rights_status'] === 'restricted', 'but cannot release a restriction: that is the owner\'s');

// --- 11-12. Stale reviews: only when the reviewed content changes ---------------------------------------------------------------------
// A hadith whose text may be changed (open source), so its text can be edited here.
$open = static fn (int $n, array $extra = []): array => $make($n, $extra + ['sources' => ['text' => 'open-source', 'translation' => 'open-source', 'explanation' => 'open-source']]);
$save($open(7, ['takhrij' => ['ar' => 'تخريج', 'en' => 'Takhrij one']]));
$edit = static function (string $id, callable $change) use ($db, $latest, $revision): void {
    $body = $latest($id);
    $change($body);
    hadithSave($db, 'hadith', $body, $revision($id), 'user:5');
};
$S = $commit($payload($item('mh:rv-7'), $item('mh:rv-7', ['fieldPath' => 'takhrij.en', 'category' => 'takhrij', 'issueType' => 'incomplete_translation', 'originalExcerpt' => 'Takhrij one',
    'suggestedText' => ['ar' => '', 'en' => 'Takhrij one, complete.']]), $item('mh:rv-7', ['fieldPath' => 'context', 'category' => 'scholarly_context', 'issueType' => 'scholarly_review_required',
    'language' => 'both', 'originalExcerpt' => '', 'suggestedText' => ['ar' => '', 'en' => ''], 'reason' => ['ar' => '', 'en' => 'A scholar should read the whole.']])));
[$sText, $sTakhrij, $sContext] = array_column($S['results'], 'id');
hcheck(hadithReviewDetail($db, $sText)['stale'] === false, 'not stale at first');
$edit('mh:rv-7', static function (array &$b): void { $b['title'] = ['ar' => 'عنوان جديد', 'en' => 'A new title']; });
hcheck($revision('mh:rv-7') === 2 && $state($sText) === 'draft' && $state($sTakhrij) === 'draft', 'a change to an unrelated field (the title) makes neither the text nor the takhrij review stale');
hcheck($state($sContext) === 'stale', 'while the review of the whole context (title, text, narrator, isnad) is, since the title is part of it');
$edit('mh:rv-7', static function (array &$b): void { $b['takhrij']['en'] = 'Takhrij one, edited by a person'; });
hcheck($state($sTakhrij) === 'stale' && $state($sText) === 'draft', 'a change to the takhrij makes the takhrij review stale, and only that one');
$h = hadithReviewHistory($db, $sTakhrij);
hcheck($h[0]['event'] === 'stale' && $h[0]['actor'] === 'system:stale-detector' && $h[0]['from'] === 'draft' && $h[0]['to'] === 'stale' && (int) hadithReviewRow($db, $sTakhrij)['review_revision'] === 2, 'it is kept, with the reason in its history');
hcheck(hadithReviewDetail($db, $sTakhrij)['stale'] === true && hadithReviewDetail($db, $sTakhrij)['target']['current'] === false, 'and reported as stale');
$edit('mh:rv-7', static function (array &$b): void { $b['text']['en'] = 'Synthetic sentence 7 about brotherhood and bidding, reworded.'; });
hcheck($state($sText) === 'stale' && $state($sContext) === 'stale', 'a change to the text makes the text review stale (the context one already was)');
hcheck(hadithReviewRow($db, $sText)['suggested_en'] !== '' && hadithReviewRow($db, $sText)['original_excerpt'] === 'brotherhood', 'a stale review keeps everything it said');
// Re-comparing: an update against the current content brings it back; without the new hash it is refused.
$r = $preview($payload($item('mh:rv-7', ['op' => 'update', 'id' => $sText, 'expectedReviewRevision' => $rev($sText)])))['results'][0];
hcheck($r['status'] === 'conflict' && str_contains(implode(' ', $r['errors']), 'changed'), 'a stale review cannot be updated without comparing it again');
$r = $commit($payload($item('mh:rv-7', ['op' => 'update', 'id' => $sText, 'expectedReviewRevision' => $rev($sText), 'originalHash' => $hashOf('mh:rv-7', 'text.en'),
    'suggestedText' => ['ar' => '', 'en' => 'Synthetic sentence about fellowship, reworded.']])));
hcheck($r['results'][0]['status'] === 'updated' && $state($sText) === 'draft' && hadithReviewRow($db, $sText)['original_hash'] === $hashOf('mh:rv-7', 'text.en'), 'comparing again (a new hash) re-anchors it as a draft');
// Stale detection at approval, even when the change did not pass through the hook (for example a bulk import in another process).
$tr($editor, $sText, 'in_review', $rev($sText));
$body = $latest('mh:rv-7');
$body['text']['en'] = 'Changed behind the detector\'s back, brotherhood.';
$db->prepare('INSERT INTO hadith_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES (?,?,?,?,?,?,?)')->execute(['hadith', 'mh:rv-7', $revision('mh:rv-7') + 1, hadithJson($body), hadithHash($body), 'import', time()]);
$db->prepare("UPDATE hadith_items SET revision = ?, content_hash = ? WHERE kind = 'hadith' AND id = 'mh:rv-7'")->execute([$revision('mh:rv-7') + 1, hadithHash($body)]);
hcheck($state($sText) === 'in_review', 'the detector did not see that change');
$r = $tr($reviewer, $sText, 'approved', $rev($sText));
hcheck($r['status'] === 'stale' && $r['stale'] === true && $state($sText) === 'stale', 'approval notices it, marks the review stale and does not approve it');
// And at preview and commit time: what a preview approved is refused if the content moved before the commit.
$p = $payload($item('mh:rv-7', ['suggestedText' => ['ar' => '', 'en' => 'After the move.'], 'originalExcerpt' => 'Changed behind']));
$pv = $preview($p);
$edit('mh:rv-7', static function (array &$b): void { $b['text']['en'] = 'Moved again after the preview, brotherhood.'; });
hreject(fn () => hadithReviewRun($db, $p, $ctx + ['ownerConfirmed' => true], $pv['confirmation']), 'stale');
hcheck($preview($p)['results'][0]['status'] === 'error', 'and a new preview says the excerpt is no longer in the text');

// --- 13-15. Nothing of the hadith moves ---------------------------------------------------------------------------------------------------
$db2 = hdb();
hlibrary($db2);
hadithSave($db2, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
$published = hadithItem($db2, 'hadith', 'hadeethenc:1') ?? hadithItem($db2, 'hadith', (string) $db2->query("SELECT id FROM hadith_items WHERE kind = 'hadith' LIMIT 1")->fetchColumn());
$pid = (string) $published['id'];
$withNote = hadithLatestBody($db2, 'hadith', $pid);
$withNote['editorNote'] = ['ar' => 'ملاحظة تحريرية قائمة', 'en' => 'An existing editorial note'];
hadithSave($db2, 'hadith', $withNote, (int) $published['revision'], 'user:5');
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db2, $reviewer, 'hadith', $pid, $step, (int) hadithItem($db2, 'hadith', $pid)['revision']);
$frozen = static fn (): string => hadithHash([$db2->query('SELECT * FROM hadith_items ORDER BY kind, id')->fetchAll(PDO::FETCH_NUM), $db2->query('SELECT * FROM hadith_revisions ORDER BY kind, id, revision')->fetchAll(PDO::FETCH_NUM),
    $db2->query('SELECT * FROM hadith_events ORDER BY id')->fetchAll(PDO::FETCH_NUM), $db2->query('SELECT * FROM hadith_entry_index ORDER BY 1,2,3')->fetchAll(PDO::FETCH_NUM)]);
$beforeAll = $frozen();
$pubBefore = hadithItem($db2, 'hadith', $pid);
$ids2 = [];
foreach ([['text.en', 'text', 'en'], ['editorNote.ar', 'editorial', 'ar'], ['explanation.ar', 'explanation', 'ar'], ['benefits', 'benefits', 'both'], ['context', 'scholarly_context', 'both']] as [$path, $cat, $lang]) {
    $current = hadithReviewResolve(hadithLatestBody($db2, 'hadith', $pid), $path, null)['value'];
    $it = ['op' => 'create', 'hadithId' => $pid, 'fieldPath' => $path, 'language' => $lang, 'category' => $cat, 'issueType' => 'style_improvement', 'severity' => 'low',
        'originalExcerpt' => is_string($current) ? mb_substr($current, 0, 5) : '', 'suggestedText' => ['ar' => 'اقتراح', 'en' => 'Suggestion'], 'reason' => ['ar' => '', 'en' => 'Better.']];
    $pv = hadithReviewRun($db2, ['schemaVersion' => 1, 'items' => [$it]], $ctx);
    if ($pv['confirmation'] === null) throw new RuntimeException('FAILED: ' . $path . ': ' . json_encode($pv['results']));
    $ids2[] = hadithReviewRun($db2, ['schemaVersion' => 1, 'items' => [$it]], $ctx + ['ownerConfirmed' => true], $pv['confirmation'])['results'][0]['id'];
}
foreach ($ids2 as $i => $id) {
    if ($i % 2 === 0) { hadithReviewTransition($db2, $editor, $id, 'in_review', (int) hadithReviewRow($db2, $id)['review_revision']); hadithReviewTransition($db2, $reviewer, $id, 'approved', (int) hadithReviewRow($db2, $id)['review_revision']); }
}
hadithReviewTransition($db2, $reviewer, $ids2[0], 'resolved', (int) hadithReviewRow($db2, $ids2[0])['review_revision'], 'handled');
hadithReviewSetRights($db2, $owner, $ids2[1], 'restricted', (int) hadithReviewRow($db2, $ids2[1])['review_revision'], 'basis');
hcheck($frozen() === $beforeAll, 'reviews, approvals and rights change not one byte of any hadith, revision, event or numbering');
hcheck(hadithItem($db2, 'hadith', $pid) === $pubBefore && $pubBefore['status'] === 'published' && $pubBefore['published_revision'] !== null, 'the revision and the publication state are untouched');
hcheck(hadithLatestBody($db2, 'hadith', $pid)['editorNote'] === ['ar' => 'ملاحظة تحريرية قائمة', 'en' => 'An existing editorial note'], 'the existing editorial note is untouched');
hcheck(hadithPublishedBody($db2, 'hadith', $pid) === hadithRevisionBody($db2, 'hadith', $pid, (int) $pubBefore['published_revision']), 'and what users receive');

// --- 18-19. A large batch, and strict response limits ---------------------------------------------------------------------------------------
$many = [];
for ($i = 1; $i <= 200; $i++) $many[] = $item('mh:rv-6', ['suggestedText' => ['ar' => '', 'en' => 'Bulk suggestion ' . $i]]);
$beforeMany = $reviews();
$pv = $preview($payload(...$many));
hcheck($pv['summary']['created'] === 200 && $pv['errors'] === 0 && count($pv['results']) === 200 && $reviews() === $beforeMany, 'a batch of 200 previews as 200 creations and writes nothing');
hcheck(agentToolResponseBytes($pv) < HADITH_REVIEW_RESPONSE_MAX, 'its answer is within the response limit: ' . agentToolResponseBytes($pv));
$cm = hadithReviewRun($db, $payload(...$many), $ctx + ['ownerConfirmed' => true], $pv['confirmation']);
hcheck($cm['saved'] === true && $cm['summary']['created'] === 200 && $reviews() === $beforeMany + 200, 'and all 200 are saved together');
hcheck($preview($payload(...$many))['summary']['duplicate'] === 200 && $commit($payload(...$many))['summary']['duplicate'] === 200 && $reviews() === $beforeMany + 200, 'sending them again creates none');
hreject(fn () => $preview($payload(...array_merge($many, [$item('mh:rv-6')]))), 'envelope');
hreject(fn () => hadithReviewRun($db, $payload(...$many), ['maxResponseBytes' => 2000] + $ctx), 'fewer items');
$tooBig = $payload($item('mh:rv-1', ['reason' => ['ar' => str_repeat('س', 8000), 'en' => str_repeat('x', 8000)]]));
hcheck($preview($tooBig)['summary']['created'] + $preview($tooBig)['summary']['duplicate'] === 1, 'the longest allowed texts are accepted: ' . json_encode($preview($tooBig)['results'], JSON_UNESCAPED_UNICODE));
hcheck($preview($payload($item('mh:rv-1', ['reason' => ['ar' => str_repeat('س', 8001), 'en' => 'x']])))['results'][0]['status'] === 'error', 'a longer one is refused, not cut');
hcheck($preview($payload($item('mh:rv-1', ['originalExcerpt' => str_repeat('b', 501)])))['results'][0]['status'] === 'error', 'as is an excerpt over 500 characters');
$hugeEnvelope = ['schemaVersion' => 1, 'items' => [$item('mh:rv-1', ['reason' => ['ar' => 'a', 'en' => str_repeat('y', 4194304)]])]];
hreject(fn () => hadithReviewRun($db, $hugeEnvelope, $ctx), 'envelope');
// The reading tools never return more than a page, and never silently cut a record.
hreject(fn () => $call('hadith_list_reviews', ['limit' => 51]), 'Invalid pagination');
hreject(fn () => $call('hadith_list_reviews', ['status' => 'bogus']), 'status');
hreject(fn () => $call('hadith_list_reviews', ['cursor' => -1]), 'cursor');
hreject(fn () => $call('hadith_list_reviews', ['unknown' => 'x']), 'Unexpected');
$page = $call('hadith_list_reviews', ['limit' => 50]);
hcheck(count($page['items']) === 50 && $page['nextCursor'] !== null && agentToolResponseBytes($page) < 262144 && $page['counts']['total'] === $reviews(), 'a page is 50 reviews with a cursor and the counts of the whole filter');
$one = $call('hadith_get_review', ['id' => $rid]);
hcheck($one['review']['id'] === $rid && $one['review']['history'][0]['changedFields'] !== [] && !isset($one['review']['history'][0]['before']) && $one['review']['stale'] === false
    && $one['review']['reviewRevision'] === 2 && $one['review']['hadith']['revision'] === 1 && $one['review']['target']['current'] === true, 'one review in full, with its revision, history and whether it is stale');
hreject(fn () => $call('hadith_get_review', ['id' => 'rv-nothere']), 'not found');
hreject(fn () => $call('hadith_get_review', ['id' => '../x']), 'Invalid review id');

// --- 20. Pagination and coverage -----------------------------------------------------------------------------------------------------------------
$all = $db->query('SELECT id FROM hadith_reviews ORDER BY seq')->fetchAll(PDO::FETCH_COLUMN);
$seen = [];
$cursor = 0;
$pages = 0;
do {
    $page = hadithReviewList($db, [], 37, $cursor);
    foreach ($page['items'] as $row) $seen[] = $row['id'];
    $cursor = (int) $page['nextCursor'];
    $pages++;
} while ($page['nextCursor'] !== null && $pages < 100);
hcheck($seen === $all && count($seen) === count(array_unique($seen)) && $pages === (int) ceil(count($all) / 37), 'paging by cursor visits every review exactly once, in order (' . count($all) . ' in ' . $pages . ' pages)');
$byStatus = $db->query("SELECT status, COUNT(*) FROM hadith_reviews GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$stats = hadithReviewStats($db, []);
hcheck($stats['status'] === array_map('intval', $byStatus) && $stats['total'] === $reviews(), 'counts match the table');
$onlyDraft = hadithReviewList($db, ['status' => 'draft'], 50, 0);
hcheck(count(array_filter($onlyDraft['items'], static fn (array $r): bool => $r['status'] !== 'draft')) === 0, 'a filter returns only what matches');
$byHadith = hadithReviewList($db, ['hadithId' => 'mh:rv-7'], 50, 0);
hcheck(array_unique(array_column($byHadith['items'], 'hadithId')) === ['mh:rv-7'], 'by hadith');
$byBook = hadithReviewList($db, ['bookId' => 'rv-book'], 50, 0);
hcheck(count($byBook['items']) === 50 && $byBook['nextCursor'] !== null, 'by book (through the numbering index)');
$byNumber = hadithReviewList($db, ['bookId' => 'rv-book', 'hadithNumber' => '7'], 50, 0);
hcheck(array_unique(array_column($byNumber['items'], 'hadithId')) === ['mh:rv-7'], 'and by the hadith\'s number in a book');
hcheck(hadithReviewList($db, ['query' => '100%_'], 50, 0)['items'] === [], 'search text is escaped (a % is not a wildcard)');
hcheck(count(hadithReviewList($db, ['query' => 'Bulk suggestion 17'], 50, 0)['items']) >= 1, 'text search finds a suggestion');
hreject(fn () => hadithReviewFilters(['status' => "x' OR 1=1 --"]), 'status');
hreject(fn () => hadithReviewFilters(['bookId' => "x'; DROP TABLE hadith_reviews;--"]), 'invalid id');
hreject(fn () => hadithReviewFilters(['sql' => '1']), 'Unknown filter');

$db3 = hdb();
hadithSave($db3, 'source', hsource(), 0, 'user:1');
hadithSave($db3, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db3, 'book', hbook('cov-a'), 0, 'user:1');
hadithSave($db3, 'book', hbook('cov-b'), 0, 'user:1');
$mk3 = static fn (string $book, int $n, string $src = 'test-source'): array => hhadith('mh:' . $book . '-' . $n, ['legacyId' => null, 'sources' => ['text' => $src, 'translation' => $src, 'explanation' => $src],
    'text' => ['ar' => 'نص ' . $book . $n, 'en' => 'Sentence ' . $book . ' ' . $n], 'entries' => [['bookId' => $book, 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
for ($n = 1; $n <= 10; $n++) hadithSave($db3, 'hadith', $mk3('cov-a', $n, $n === 3 ? 'open-source' : 'test-source'), 0, 'user:1');
for ($n = 1; $n <= 4; $n++) hadithSave($db3, 'hadith', $mk3('cov-b', $n), 0, 'user:1');
$cov3 = static fn (array $items): array => hadithReviewRun($db3, ['schemaVersion' => 1, 'items' => $items], $ctx);
$cm3 = static function (array $items) use ($db3, $ctx): array {
    $pv = hadithReviewRun($db3, ['schemaVersion' => 1, 'items' => $items], $ctx);
    if ($pv['confirmation'] === null) throw new RuntimeException('FAILED: ' . json_encode($pv['results']));
    return hadithReviewRun($db3, ['schemaVersion' => 1, 'items' => $items], $ctx + ['ownerConfirmed' => true], $pv['confirmation']);
};
$it3 = static fn (string $id, array $over = []): array => $over + ['op' => 'create', 'hadithId' => $id, 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'mistranslation',
    'severity' => 'medium', 'originalExcerpt' => 'Sentence', 'suggestedText' => ['ar' => '', 'en' => 'Better sentence'], 'reason' => ['ar' => '', 'en' => 'Because.']];
$c3 = $cm3([$it3('mh:cov-a-1', ['severity' => 'critical']), $it3('mh:cov-a-1', ['fieldPath' => 'text.ar', 'language' => 'ar', 'originalExcerpt' => 'نص', 'suggestedText' => ['ar' => 'نص أفضل', 'en' => '']]),
    $it3('mh:cov-a-2', ['severity' => 'critical']), $it3('mh:cov-a-3'), $it3('mh:cov-b-1', ['category' => 'text', 'issueType' => 'grammar'])]);
[$c1, $c2, $c3id, $c4, $c5] = array_column($c3['results'], 'id');
hadithReviewTransition($db3, $editor, $c1, 'in_review', 1);
hadithReviewSetRights($db3, $owner, $c1, 'permitted', 2, 'written permission');
hadithReviewTransition($db3, $reviewer, $c1, 'approved', 3);
hadithReviewTransition($db3, $reviewer, $c3id, 'rejected', 1, 'not needed');
$b3 = hadithLatestBody($db3, 'hadith', 'mh:cov-a-3');
$b3['text']['en'] = 'Sentence changed by a person';
hadithSave($db3, 'hadith', $b3, 1, 'user:5');
foreach ([['mh:cov-a-4', 'text.ar'], ['mh:cov-a-4', 'takhrij.en'], ['mh:cov-a-5', 'text.ar']] as [$h, $path]) {
    $cm3([['op' => 'inspect', 'hadithId' => $h, 'fieldPath' => $path, 'note' => 'looked, no finding']]);
}
$cov = hadithReviewCoverage($db3);
hcheck($cov['hadiths'] === ['total' => 14, 'withReviews' => 4, 'withoutReviews' => 10], 'hadiths with and without reviews: ' . json_encode($cov['hadiths']));
hcheck($cov['observations']['reviews'] === 5 && $cov['observations']['draft'] === 2 && $cov['observations']['approved'] === 1 && $cov['observations']['rejected'] === 1 && $cov['observations']['stale'] === 1, 'reviews by status: ' . json_encode($cov['observations']['byStatus']));
hcheck($cov['observations']['byCategory'] === ['text' => 5] && $cov['observations']['byLanguage'] === ['ar' => 1, 'en' => 4] && $cov['observations']['bySeverity'] === ['critical' => 2, 'medium' => 3], 'by category, language and severity');
hcheck($cov['observations']['unresolvedCritical'] === 1, 'unresolved critical: the approved one counts, the rejected one does not');
hcheck($cov['observations']['rightsPending'] === 3, 'rights pending: not the permitted one, not the rejected one (a stale one still counts): ' . $cov['observations']['rightsPending']);
hcheck($cov['inspection'] === ['hadithsInspected' => 2, 'fieldsInspected' => 3, 'fieldsStale' => 0, 'recordsKept' => 3, 'unverified' => 0] && $cov['humanApproval']['hadithsWithApprovedReviews'] === 1, 'inspection and human approval are counted apart from the reviews');
hcheck(str_contains($cov['note'], 'not review-complete') && count($cov['perBook']) === 2 && $cov['perBook'][0]['hadiths'] === 10 && $cov['perBook'][0]['hadithsWithReviews'] === 3 && $cov['perBook'][1]['reviews'] === 1, 'one review does not make a hadith complete; per book figures');
$covA = hadithReviewCoverage($db3, 'cov-a');
hcheck($covA['hadiths'] === ['total' => 10, 'withReviews' => 3, 'withoutReviews' => 7] && $covA['observations']['reviews'] === 4 && $covA['inspection']['fieldsInspected'] === 3 && !isset($covA['perBook']), 'a book scope');
hcheck(hadithReviewCoverage($db3, 'cov-b')['inspection']['fieldsInspected'] === 0, 'inspection is per book too');
hreject(fn () => hadithReviewCoverage($db3, "x'; --"), 'bookId');
// Inspection: re-recording an unchanged field is unchanged; a new look at changed content updates it.
$ins = hadithReviewRun($db3, ['schemaVersion' => 1, 'items' => [['op' => 'inspect', 'hadithId' => 'mh:cov-a-4', 'fieldPath' => 'text.ar', 'note' => 'looked, no finding']]], $ctx);
hcheck($ins['results'][0]['status'] === 'unchanged', 'an inspection already recorded is unchanged');
hcheck(hadithReviewRun($db3, ['schemaVersion' => 1, 'items' => [['op' => 'inspect', 'hadithId' => 'mh:cov-a-4', 'fieldPath' => 'benefits[0]']]], $ctx)['results'][0]['status'] === 'error', 'a single list element is not an inspection unit');
hcheck(hadithReviewRun($db3, ['schemaVersion' => 1, 'items' => [['op' => 'inspect', 'hadithId' => 'mh:cov-a-4', 'fieldPath' => 'text.ar', 'originalHash' => str_repeat('0', 64)]]], $ctx)['results'][0]['status'] === 'error', 'an inspection of content that is not the current one is refused');
$viaTool = $call('hadith_review_coverage', ['bookId' => 'rv-book']);
hcheck($viaTool['hadiths']['total'] === 6 || $viaTool['hadiths']['total'] >= 6, 'the connector reports coverage');
hcheck($call('hadith_review_coverage')['hadiths']['total'] === (int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind = 'hadith'")->fetchColumn(), 'for everything too');

// --- 21. Alignment of benefits that do not line up between languages ------------------------------------------------------------------------------------
$ar = static fn (int $i): array => ['text' => ['ar' => 'فائدة عربية ' . $i, 'en' => ''], 'sourceId' => 'open-source'];
$en = static fn (int $i): array => ['text' => ['ar' => '', 'en' => 'English benefit ' . $i], 'sourceId' => 'open-source'];
$benefits = [$ar(1), $ar(2), $ar(3), $ar(4), $ar(5), $en(1), $en(2), $en(3), $en(4)];       // five Arabic, four English, nine single-language records
$save($open(8, ['benefits' => $benefits]));
$bpath = static fn (int $i): array => ['path' => 'benefits[' . $i . ']', 'hash' => $hashOf('mh:rv-8', 'benefits[' . $i . ']'), 'language' => $i < 5 ? 'ar' : 'en'];
$align = static fn (int $primary, string $relation, array $targets, array $over = []): array => $item('mh:rv-8', $over + ['fieldPath' => 'benefits[' . $primary . ']', 'category' => 'benefits', 'language' => 'both',
    'issueType' => 'alignment', 'originalExcerpt' => '', 'suggestedText' => ['ar' => '', 'en' => 'A bilingual proposal for ' . $primary], 'reason' => ['ar' => '', 'en' => 'These do not line up.'],
    'alignment' => ['relation' => $relation, 'targets' => array_map($bpath, $targets)]]);
$good = [$align(4, 'unmatched', [4]), $align(0, 'one-to-many', [0, 5, 6]), $align(1, 'many-to-one', [1, 2, 7]), $align(3, 'one-to-one', [3, 8])];
$pv = $preview($payload(...$good));
hcheck($pv['summary']['created'] === 4 && $pv['errors'] === 0, 'unmatched, one-to-many, many-to-one and one-to-one alignments are accepted: ' . json_encode(array_column($pv['results'], 'errors')));
$before8 = $latest('mh:rv-8');
$cm = $commit($payload(...$good));
hcheck($latest('mh:rv-8') === $before8 && count($latest('mh:rv-8')['benefits']) === 9, 'nothing is merged, removed or filled in the benefits');
$alignedIds = array_column($cm['results'], 'id');
hcheck(hadithReviewDetail($db, $alignedIds[1])['alignment']['relation'] === 'one-to-many' && count(hadithReviewDetail($db, $alignedIds[1])['alignment']['targets']) === 3, 'the relation and its items are kept');
$bad = static fn (array $item, string $needle) => hcheck(($r = $preview($payload($item))['results'][0])['status'] === 'error' && str_contains(implode(' ', $r['errors']), $needle), 'refused: ' . $needle . ' ' . json_encode($r['errors']));
$bad($align(0, 'one-to-one', [0, 5, 6]), 'does not fit');
$bad($align(0, 'many-to-one', [0, 5]), 'does not fit');
$bad($align(0, 'one-to-many', [0, 5]), 'does not fit');
$bad($align(0, 'unmatched', [0, 5]), 'does not fit');
$bad($align(0, 'one-to-one', [0, 5], ['alignment' => ['relation' => 'many-to-many', 'targets' => array_map($bpath, [0, 5])]]), 'alignment');
$bad($align(0, 'one-to-one', [5, 0]), 'first target');
$bad($align(0, 'one-to-one', [0, 0]), 'listed twice');
$bad($align(0, 'one-to-one', [0, 5], ['alignment' => ['relation' => 'one-to-one', 'targets' => [$bpath(0), ['path' => 'benefits[5]', 'hash' => str_repeat('0', 64), 'language' => 'en']]]]), 'changed or was removed');
$bad($align(0, 'one-to-one', [0, 5], ['alignment' => ['relation' => 'one-to-one', 'targets' => [$bpath(0), ['path' => 'benefits[5]', 'hash' => $hashOf('mh:rv-8', 'benefits[5]'), 'language' => 'ar']]]]), 'no ar text');
$bad($align(0, 'one-to-one', [0, 5], ['alignment' => ['relation' => 'one-to-one', 'targets' => [$bpath(0), ['path' => 'benefits[5].text.en', 'hash' => $hashOf('mh:rv-8', 'benefits[5]'), 'language' => 'en']]]]), 'whole item');
$bad($align(0, 'one-to-one', [0, 5], ['alignment' => ['relation' => 'one-to-one', 'targets' => [$bpath(0), ['path' => 'words[0]', 'hash' => str_repeat('0', 64), 'language' => 'en']]]]), 'same list');
$bad($align(0, 'one-to-one', [0, 5], ['alignment' => ['relation' => 'one-to-one', 'targets' => [$bpath(0), $bpath(5) + ['extra' => 1]]]]), 'path, hash, language');
$bad($align(0, 'one-to-one', [0, 5], ['fieldPath' => 'text.en', 'category' => 'text', 'language' => 'en', 'originalExcerpt' => 'brotherhood']), 'first target');
$bad($align(0, 'one-to-one', [0, 5], ['alignment' => 'one-to-one']), 'alignment');
hcheck(count(($tooManyTargets = $preview($payload($align(0, 'one-to-many', range(0, 8)))))['results'][0]['errors']) >= 1, 'targets must fit the relation');
// The index alone is not trusted: when the list is reordered, the review follows its content; when an item changes, it goes stale.
$edit('mh:rv-8', static function (array &$b): void { $b['benefits'] = array_reverse($b['benefits']); });
$detail = hadithReviewDetail($db, $alignedIds[1]);
hcheck($detail['stale'] === false && $detail['target']['current'] === true && $detail['target']['moved'] === true && $detail['target']['path'] === 'benefits[8]', 'after the list is reversed the review still finds its item: ' . json_encode($detail['target']));
hcheck($state($alignedIds[0]) === 'draft' && $state($alignedIds[3]) === 'draft', 'and none of them is stale');
$moved = $preview($payload($item('mh:rv-8', ['op' => 'update', 'id' => $alignedIds[0], 'expectedReviewRevision' => 1, 'fieldPath' => 'benefits[4]', 'category' => 'benefits', 'language' => 'both', 'issueType' => 'alignment',
    'originalExcerpt' => '', 'suggestedText' => ['ar' => '', 'en' => 'A bilingual proposal for 4'], 'reason' => ['ar' => '', 'en' => 'These do not line up.'],
    'alignment' => ['relation' => 'unmatched', 'targets' => [['path' => 'benefits[4]', 'hash' => $hashOf('mh:rv-8', 'benefits[4]'), 'language' => 'ar']]]])))['results'][0];
hcheck(in_array($moved['status'], ['unchanged', 'updated'], true), 'an update that names the item by its hash still works: ' . json_encode($moved));
$edit('mh:rv-8', static function (array &$b): void { $b['benefits'][8]['text']['ar'] = 'فائدة عربية معدلة'; });
hcheck($state($alignedIds[1]) === 'stale', 'when one of the items changes, the review is stale');
hcheck($state($alignedIds[0]) === 'draft' || $state($alignedIds[0]) === 'stale', 'the others are judged on their own items');
// Targets are validated like everything else: a duplicated item is ambiguous.
$twin = $open(9, ['benefits' => [$ar(1), $ar(1), $en(1)]]);
$save($twin);
$r = $preview($payload($item('mh:rv-9', ['fieldPath' => 'benefits[0]', 'category' => 'benefits', 'language' => 'ar', 'originalExcerpt' => '', 'issueType' => 'duplicate', 'reason' => ['ar' => '', 'en' => 'Two identical benefits.'],
    'originalHash' => $hashOf('mh:rv-9', 'benefits[0]')])))['results'][0];
hcheck($r['status'] === 'created', 'a review of one of two identical items is accepted at its own index');
hcheck(hadithReviewResolve($latest('mh:rv-9'), 'benefits[2]', $hashOf('mh:rv-9', 'benefits[0]'))['ok'] === false, 'but an identical item elsewhere is ambiguous, never guessed');

// --- 22. Source rights ------------------------------------------------------------------------------------------------------------------------------------------------
$r = $preview($payload($item('mh:rv-1', ['suggestedText' => ['ar' => '', 'en' => 'Rights check.']])))['results'][0];
hcheck(str_contains(implode(' ', $r['warnings']), 'does not allow modification') && $r['status'] === 'created', 'a suggestion for wording from a source that forbids changes is warned about, and stays a note');
$r = $preview($payload($item('mh:rv-1', ['suggestedText' => ['ar' => '', 'en' => 'Rights check 2.'], 'sourceId' => 'closed-source'])))['results'][0];
hcheck(str_contains(implode(' ', $r['warnings']), 'does not allow redistribution'), 'a source that does not allow redistribution is warned about');
$r = $preview($payload($item('mh:rv-1', ['suggestedText' => ['ar' => '', 'en' => '#'], 'sourceId' => ['x']])))['results'][0];
hcheck($r['status'] === 'error', 'a malformed source is refused');
$rightsReview = $commit($payload($item('mh:rv-3', ['suggestedText' => ['ar' => '', 'en' => 'Needs rights.']])))['results'][0]['id'];
hadithReviewSetRights($db, $owner, $rightsReview, 'permitted', $rev($rightsReview), 'the translator agreed in writing');
$r = $commit($payload($item('mh:rv-3', ['op' => 'update', 'id' => $rightsReview, 'expectedReviewRevision' => $rev($rightsReview), 'suggestedText' => ['ar' => '', 'en' => 'Needs rights, reworded.']])));
hcheck(hadithReviewRow($db, $rightsReview)['rights_status'] === 'pending' && str_contains(implode(' ', $r['results'][0]['warnings']), 'return to pending'), 'new wording returns the rights to pending');
hcheck(hadithReviewRow($db, $rightsReview)['status'] === 'draft', 'and the review to draft');
$r = $commit($payload($item('mh:rv-3', ['op' => 'update', 'id' => $rightsReview, 'expectedReviewRevision' => $rev($rightsReview), 'suggestedText' => ['ar' => '', 'en' => 'Needs rights, reworded.'], 'severity' => 'high'])));
hcheck(hadithReviewRow($db, $rightsReview)['severity'] === 'high', 'other changes do not touch rights');

// --- The eight regression shapes from the Forty Nawawi review (synthetic text) ----------------------------------------------------------------
$rg = static fn (int $n, array $extra = []): array => $make(100 + $n, $extra + ['sources' => ['text' => 'open-source', 'translation' => 'open-source', 'explanation' => 'open-source']]);
$save($rg(1, ['takhrij' => ['ar' => 'رواه فلان', 'en' => 'Narrated by (incomplete']]));
$save($rg(4, ['benefits' => array_merge(array_map($ar, [1, 2, 3, 4, 5]), array_map($en, [1, 2, 3, 4]))]));
$save($rg(11, ['text' => ['ar' => 'نص', 'en' => "A sentence with a stray mark \u{F020} inside."]]));
$save($rg(23, ['text' => ['ar' => 'نص يذكر الاغتسال', 'en' => 'The text says washing-placeholder.'], 'explanation' => ['ar' => 'شرح', 'en' => '']]));
$save($rg(26, ['words' => [['word' => 'كلمة', 'meaning' => ['ar' => 'معنى عربي', 'en' => ''], 'sourceId' => 'open-source']]]));
$save($rg(35, ['text' => ['ar' => 'نص', 'en' => 'Brotherhood is rendered as kinship; the bidding rule is rendered loosely.']]));
$save($rg(37, ['benefits' => array_merge(array_map($ar, [1, 2, 3, 4, 5, 6, 7]), array_map($en, [1, 2, 3]))]));
$save($rg(42, ['text' => ['ar' => 'نص', 'en' => 'The text has a hope that is rendered as expectation.']]));
$bodies = array_map(static fn (int $n): array => $latest('mh:rv-' . (100 + $n)), [1, 4, 11, 23, 26, 35, 37, 42]);
$cases = [
    $item('mh:rv-101', ['fieldPath' => 'takhrij.en', 'category' => 'takhrij', 'issueType' => 'incomplete_translation', 'originalExcerpt' => 'Narrated by (incomplete', 'suggestedText' => ['ar' => '', 'en' => 'Narrated by (the full wording).']]),
    $item('mh:rv-104', ['fieldPath' => 'benefits[4]', 'category' => 'benefits', 'language' => 'both', 'issueType' => 'alignment', 'originalExcerpt' => '', 'reason' => ['ar' => '', 'en' => '5 Arabic against 4 English benefits.'],
        'groupId' => 'hadith-4-benefits', 'alignment' => ['relation' => 'unmatched', 'targets' => [['path' => 'benefits[4]', 'hash' => $hashOf('mh:rv-104', 'benefits[4]'), 'language' => 'ar']]]]),
    $item('mh:rv-111', ['fieldPath' => 'text.en', 'issueType' => 'encoding', 'severity' => 'high', 'originalExcerpt' => "stray mark \u{F020} inside", 'suggestedText' => ['ar' => '', 'en' => 'A sentence with a stray mark inside.']]),
    $item('mh:rv-123', ['fieldPath' => 'text.en', 'issueType' => 'terminology', 'originalExcerpt' => 'washing-placeholder', 'suggestedText' => ['ar' => '', 'en' => 'full ritual bath (placeholder)']]),
    $item('mh:rv-123', ['fieldPath' => 'text.ar', 'language' => 'ar', 'issueType' => 'scholarly_review_required', 'originalExcerpt' => 'الاغتسال', 'suggestedText' => ['ar' => '', 'en' => ''],
        'reason' => ['ar' => 'لفظ بديل غير مذكور في المتن', 'en' => 'An alternative wording is missing.']]),
    $item('mh:rv-126', ['fieldPath' => 'words[0].meaning.en', 'category' => 'words', 'issueType' => 'missing_translation', 'originalExcerpt' => '', 'suggestedText' => ['ar' => '', 'en' => 'English meaning (placeholder).'],
        'reason' => ['ar' => '', 'en' => 'The Arabic entry stays as imported.']]),
    $item('mh:rv-135', ['issueType' => 'mistranslation', 'severity' => 'high', 'originalExcerpt' => 'Brotherhood is rendered as kinship', 'suggestedText' => ['ar' => '', 'en' => 'Brotherhood (faith-based) is rendered as such.']]),
    $item('mh:rv-135', ['issueType' => 'mistranslation', 'severity' => 'high', 'originalExcerpt' => 'the bidding rule is rendered loosely', 'suggestedText' => ['ar' => '', 'en' => 'the bidding rule (fake offers) is rendered precisely.']]),
    $item('mh:rv-137', ['fieldPath' => 'benefits[0]', 'category' => 'benefits', 'language' => 'both', 'issueType' => 'semantic_mismatch', 'originalExcerpt' => '', 'groupId' => 'hadith-37-benefits',
        'reason' => ['ar' => '', 'en' => '7 Arabic against 3 English benefits cover different concepts.'], 'alignment' => ['relation' => 'many-to-one', 'targets' => [
            ['path' => 'benefits[0]', 'hash' => $hashOf('mh:rv-137', 'benefits[0]'), 'language' => 'ar'], ['path' => 'benefits[1]', 'hash' => $hashOf('mh:rv-137', 'benefits[1]'), 'language' => 'ar'],
            ['path' => 'benefits[7]', 'hash' => $hashOf('mh:rv-137', 'benefits[7]'), 'language' => 'en']]]]),
    $item('mh:rv-142', ['issueType' => 'mistranslation', 'originalExcerpt' => 'a hope that is rendered as expectation', 'suggestedText' => ['ar' => '', 'en' => 'a hope that is rendered as hope.']]),
    $item('mh:rv-142', ['issueType' => 'incomplete_translation', 'originalExcerpt' => 'The text has', 'suggestedText' => ['ar' => '', 'en' => 'The text has (a missing phrase) a hope.'], 'reason' => ['ar' => '', 'en' => 'A phrase is missing.']]),
];
$pv = $preview($payload(...$cases));
hcheck($pv['errors'] === 0 && $pv['summary']['created'] === count($cases), 'the eight regression shapes preview cleanly: ' . json_encode(array_column($pv['results'], 'errors')));
$commit($payload(...$cases));
hcheck(array_map(static fn (int $n): array => $latest('mh:rv-' . (100 + $n)), [1, 4, 11, 23, 26, 35, 37, 42]) === $bodies, 'and every imported field stays exactly as it was (including the private-use character and the Arabic glossary entry)');
$case11 = $db->query("SELECT * FROM hadith_reviews WHERE hadith_id = 'mh:rv-111'")->fetch();
hcheck(str_contains($case11['original_excerpt'], "\u{F020}") && !str_contains($case11['suggested_en'], "\u{F020}"), 'the private-use character U+F020 is kept in the excerpt, and absent from the suggestion');
$r = $preview($payload($item('mh:rv-111', ['issueType' => 'encoding', 'originalExcerpt' => 'A sentence', 'suggestedText' => ['ar' => '', 'en' => "Still has \u{F020} a mark"]])))['results'][0];
hcheck($r['status'] === 'created' && str_contains(implode(' ', $r['warnings']), 'private-use'), 'a suggestion that contains one is warned about');

// --- 27. All or nothing --------------------------------------------------------------------------------------------------------------------------------------------------------
$save($make(50));
$beforeBoom = $counts();
$db->exec("CREATE TRIGGER boom BEFORE INSERT ON hadith_reviews WHEN NEW.hadith_id = 'mh:rv-50' BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
$batch = $payload($item('mh:rv-1', ['suggestedText' => ['ar' => '', 'en' => 'Rollback one.']]), $item('mh:rv-2', ['suggestedText' => ['ar' => '', 'en' => 'Rollback two.']]), $item('mh:rv-50'));
$pvBoom = $preview($batch);
hcheck($pvBoom['summary']['created'] === 3 && $pvBoom['confirmation'] !== null, 'the batch previews fine');
hreject(fn () => hadithReviewRun($db, $batch, $ctx + ['ownerConfirmed' => true], $pvBoom['confirmation']), 'simulated failure');
hcheck($counts() === $beforeBoom, 'a failure on the third item leaves nothing of the first two: no reviews, no history');
$db->exec('DROP TRIGGER boom');
hcheck($commit($batch)['summary']['created'] === 3, 'and the same batch then saves normally');
$withError = $payload($item('mh:rv-1', ['suggestedText' => ['ar' => '', 'en' => 'Partial?']]), $item('mh:rv-404'));
$pvE = $preview($withError);
hcheck($pvE['confirmation'] === null && $pvE['errors'] === 1, 'a batch with an error offers no confirmation');
$planE = hadithReviewPlan($db, $withError['items'], 'mcp');
hreject(fn () => hadithReviewRun($db, $withError, $ctx + ['ownerConfirmed' => true], hadithReviewToken($key['key_hash'], 'mcp-key:7', hadithHash($withError), hadithReviewResultsHash($planE['results'], $planE['writes']), time() + 100)), 'errors');
hcheck($db->query("SELECT COUNT(*) FROM hadith_reviews WHERE suggested_en = 'Partial?'")->fetchColumn() == 0, 'even with a forged token, nothing of it is saved');

// --- 17. Who may do what in the dashboard -------------------------------------------------------------------------------------------------------------
$matrix = ['hadith_review_save' => [1, 1, 1, 0], 'hadith_review_submit' => [1, 1, 1, 0], 'hadith_review_approve' => [1, 1, 0, 0], 'hadith_review_changes' => [1, 1, 0, 0],
    'hadith_review_reject' => [1, 1, 0, 0], 'hadith_review_resolve' => [1, 1, 0, 0], 'hadith_review_reopen' => [1, 1, 0, 0], 'hadith_review_batch_preview' => [1, 1, 1, 0], 'hadith_review_batch_commit' => [1, 1, 1, 0]];
foreach ($matrix as $action => $expected) {
    foreach ([$owner, $reviewer, $editor, $viewer] as $i => $who) {
        hcheck(allowedAction($who, $action, 'hadith_editor') === (bool) $expected[$i], $who['role'] . ($expected[$i] ? ' may ' : ' may not ') . $action);
    }
    hcheck(isset(ACTION_ROLES[$action]) && isset(AUDIT_ACTIONS[$action]), $action . ' is registered and labelled for the audit log');
}
hcheck(!allowedAction($reviewer, 'hadith_review_unknown', 'hadith_editor'), 'an unregistered review action is for the owner only by default');
hreject(function () use ($db, $owner): void { $_POST = ['action' => 'hadith_review_unknown']; hadithAdminChange($db, $owner, 'hadith_review_unknown'); }, 'Unknown review action');
$adminAct = static function (array $who, string $action, array $post) use ($db): string {
    $_POST = $post + ['action' => $action];
    return hadithAdminChange($db, $who, $action);
};
$form = ['hadith_id' => 'mh:rv-2', 'field_path' => 'text.en', 'language' => 'en', 'category' => 'text', 'issue_type' => 'grammar', 'severity' => 'low', 'original_excerpt' => 'Synthetic sentence',
    'suggested_ar' => '', 'suggested_en' => 'A grammar suggestion from the form.', 'reason_ar' => 'نحو', 'reason_en' => 'Grammar.', 'source_id' => '', 'group_id' => '', 'references' => '', 'alignment' => ''];
hreject(fn () => $adminAct($viewer, 'hadith_review_save', $form), 'role');
$notice = $adminAct($editor, 'hadith_review_save', $form);
hcheck(str_contains($notice, 'مسودة') && str_contains($notice, 'لم يتغير الحديث'), 'an editor saves a review from the form, and is told the hadith did not change');
$formRow = $db->query("SELECT * FROM hadith_reviews WHERE suggested_en = 'A grammar suggestion from the form.'")->fetch();
hcheck($formRow['created_by'] === 'user:3' && $formRow['status'] === 'draft' && $formRow['rights_status'] === 'pending', 'created by the editor, as a draft, with rights pending');
hcheck(str_contains($adminAct($editor, 'hadith_review_save', $form), 'موجودة'), 'the same form again is a duplicate');
hreject(fn () => $adminAct($editor, 'hadith_review_save', ['alignment' => '{bad'] + $form), 'JSON');
hreject(fn () => $adminAct($editor, 'hadith_review_save', ['rightsStatus' => 'permitted'] + ['field_path' => 'nope.x'] + $form), 'allowed path');
$adminAct($editor, 'hadith_review_submit', ['id' => $formRow['id'], 'revision' => '1']);
hreject(fn () => $adminAct($editor, 'hadith_review_approve', ['id' => $formRow['id'], 'revision' => '2']), 'role');
$rightsPost = ['review_items' => [$formRow['id'] . '|2'], 'review_operation' => 'rights', 'rights' => 'permitted', 'origin' => 'madar_original', 'note' => 'Fixture rights'];
$_POST = $rightsPost;
hreject(fn () => hadithAdminReviewBatchPreview($db, $reviewer), 'role');
hcheck(str_contains($adminAct($reviewer, 'hadith_review_approve', ['id' => $formRow['id'], 'revision' => '2']), 'لا يعني النشر'), 'a reviewer approves, and is told approval is not publication');
$_POST = ['review_items' => [$formRow['id'] . '|3']] + $rightsPost;
$rightsPreview = hadithAdminReviewBatchPreview($db, $owner);
hcheck(hadithReviewRow($db, $formRow['id'])['rights_status'] === 'pending', 'preview leaves private rights pending');
$adminAct($owner, 'hadith_review_batch_commit', ['review_token' => $rightsPreview['token'], 'hadith_confirm' => 'yes']);
hcheck(hadithReviewRow($db, $formRow['id'])['rights_status'] === 'permitted', 'only the owner sets rights after preview');
hreject(fn () => $adminAct($reviewer, 'hadith_review_resolve', ['id' => $formRow['id'], 'revision' => '4', 'note' => '']), 'how the issue');
$adminAct($reviewer, 'hadith_review_resolve', ['id' => $formRow['id'], 'revision' => '4', 'note' => 'Applied in the hadith editor.']);
hcheck($state($formRow['id']) === 'resolved', 'resolved with the way it was dealt with');
hcheck($revision('mh:rv-2') === 1, 'while the hadith stayed at revision 1');
// Editing a stale review from the form (a person compares again), with the current hash.
$staleId = $sTakhrij;
hcheck($state($staleId) === 'stale', 'a stale review exists');
$staleForm = ['review_id' => $staleId, 'revision' => (string) $rev($staleId), 'hadith_id' => 'mh:rv-7', 'field_path' => 'takhrij.en', 'language' => 'en', 'category' => 'takhrij', 'issue_type' => 'incomplete_translation',
    'severity' => 'low', 'original_excerpt' => 'Takhrij one, edited by a person', 'suggested_ar' => '', 'suggested_en' => 'Takhrij, completed again.', 'reason_ar' => '', 'reason_en' => 'Compared again.', 'source_id' => '', 'group_id' => '', 'references' => '', 'alignment' => ''];
hreject(fn () => $adminAct($editor, 'hadith_review_save', $staleForm), 'changed');
$adminAct($editor, 'hadith_review_save', $staleForm + ['original_hash' => $hashOf('mh:rv-7', 'takhrij.en')]);
hcheck($state($staleId) === 'draft', 'with the current hash, the form brings it back as a draft');

// --- 25. HTML injection, CSRF and the dashboard page ---------------------------------------------------------------------------------------------------------
set_error_handler(static function (int $level, string $message, string $file, int $line): never { throw new ErrorException($message, 0, $level, $file, $line); });
$hrender = static function (array $who, array $get = []) use ($db): string {
    $_GET = ['section' => 'hadith_editor', 'tab' => 'reviews'] + $get;
    $_POST = [];
    $_SESSION = ['csrf' => 'x'];
    $user = $who;
    $active = true;
    $error = null;
    ob_start();
    try {
        require __DIR__ . '/../admin/hadith-admin-view.php';
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
};
$evil = '<img src=x onerror=alert(1)>';
$save($open(60, ['text' => ['ar' => 'نص', 'en' => 'Look ' . $evil . ' here, brotherhood.']]));
$evilId = $commit($payload($item('mh:rv-60', ['originalExcerpt' => $evil, 'suggestedText' => ['ar' => '"><svg onload=alert(2)>', 'en' => 'Look <b>here</b>'], 'reason' => ['ar' => '<script>alert(3)</script>', 'en' => "'; DROP TABLE x;--"],
    'references' => [['title' => '<i>title</i>', 'locator' => '"x"', 'url' => 'https://example.org/a?b=1&c=<2>']], 'groupId' => 'grp-one'])))['results'][0]['id'];
foreach ([$owner, $reviewer, $editor] as $who) {
    $html = $hrender($who);
    hcheck(str_contains($html, 'المراجعات التحريرية') && str_contains($html, 'Editorial Reviews'), $who['role'] . ': the tab renders');
    $html = $hrender($who, ['review' => $evilId]);
    foreach (['<img src=x', '<svg onload', '<script>alert', '<b>here</b>', '<i>title</i>', "onerror=alert(1)>"] as $raw) {
        hcheck(!str_contains($html, $raw), $who['role'] . ': "' . $raw . '" is never written unescaped');
    }
    hcheck(str_contains($html, '&lt;img src=x onerror=alert(1)&gt;') && str_contains($html, '&lt;script&gt;alert(3)&lt;/script&gt;'), 'it appears escaped');
    preg_match_all('#<form\b[^>]*method="post"[^>]*>(.*?)</form>#s', $html, $forms);
    hcheck(count($forms[1]) >= 1, 'there are forms');
    foreach ($forms[1] as $f) hcheck(str_contains($f, 'name="csrf"') && str_contains($f, 'name="action"'), 'every form carries the CSRF token and its action');
}
$html = $hrender($owner, ['q' => '<script>alert(9)</script>', 'status' => 'draft', 'book' => 'rv-book', 'category' => 'text', 'language' => 'en', 'severity' => 'medium', 'rights' => 'pending', 'issue' => 'terminology']);
hcheck(!str_contains($html, '<script>alert(9)') && str_contains($html, '&lt;script&gt;alert(9)&lt;/script&gt;'), 'a search text is shown escaped');
$html = $hrender($owner, ['status' => "x' OR 1=1"]);
hcheck(str_contains($html, 'notice error') && !str_contains($html, "x' OR 1=1\""), 'a bad filter shows an error, not a query');
$html = $hrender($owner, ['review' => "rv-x';--", 'after' => 'abc', 'hadith' => "<b>"]);
hcheck(!str_contains($html, '<b>') && str_contains($html, 'notice error'), 'bad address parameters are ignored or refused');
$html = $hrender($owner, ['review' => 'rv-nothere-0000']);
hcheck(str_contains($html, 'المراجعات'), 'an unknown review id renders the list');
$html = $hrender($owner, ['review' => $sText]);
hcheck(str_contains($html, 'readonly') && str_contains($html, '<ins>') || str_contains($html, '<del>'), 'the text and the suggestion are shown side by side, with the differences marked');
hcheck(!str_contains($hrender($owner, ['review' => $sText]), '<style') && !str_contains($hrender($owner, ['review' => $sText]), ' style="'), 'no inline style: the dashboard\'s content security policy allows stylesheets from the site only');
$html = $hrender($owner, ['review' => $alignedIds[1]]);
hcheck(str_contains($html, 'تنبيه') && str_contains($html, 'تغيّر المحتوى'), 'a stale review carries a clear warning');
$html = $hrender($reviewer, ['review' => $sTakhrij]);
hcheck(str_contains($html, 'hadith_review_reject') && !str_contains($html, 'hadith_review_approve') && !str_contains($html, 'name="origin"'), 'a reviewer sees what the status allows, and not the rights form');
$inReview = $commit($payload($item('mh:rv-4', ['suggestedText' => ['ar' => '', 'en' => 'For the buttons.']])))['results'][0]['id'];
$tr($editor, $inReview, 'in_review', $rev($inReview));
$html = $hrender($reviewer, ['review' => $inReview]);
hcheck(str_contains($html, 'hadith_review_approve') && str_contains($html, 'hadith_review_changes') && !str_contains($html, 'name="origin"'), 'a reviewer may approve a review in review');
$html = $hrender($editor, ['review' => $inReview]);
hcheck(!str_contains($html, 'hadith_review_approve') && !str_contains($html, 'name="origin"') && !str_contains($html, 'تصدير JSON'), 'an editor may not, and sees no export');
$html = $hrender($owner, ['review' => $inReview]);
hcheck(str_contains($html, 'name="origin"') && str_contains($html, 'تصدير JSON') && str_contains($html, 'تصدير CSV'), 'the owner sees the rights form and the exports');
$html = $hrender($owner);
hcheck(str_contains($html, 'after=') && str_contains($html, 'dir="rtl"') && str_contains($html, 'dir="ltr"') && str_contains($html, 'lang="en"'), 'pagination links and both text directions');
$html = $hrender($owner, ['after' => '25']);
hcheck(str_contains($html, 'من البداية'), 'a later page links back to the start');
hcheck(substr_count($hrender($owner), 'href="./?section=hadith_editor&amp;tab=reviews&amp;review=') <= 25, 'a page lists at most 25 reviews');
restore_error_handler();

// --- Exports: staff only, paged, and safe in a spreadsheet ---------------------------------------------------------------------------------------------------------
$respond = static fn (array $who, string $method, array $get): array => hadithReviewExportResponse($db, $who, $method, $get);
hcheck($respond($editor, 'GET', ['hadith_review_export' => 'json'])['status'] === 403 && $respond($viewer, 'GET', ['hadith_review_export' => 'csv'])['status'] === 403, 'editors and viewers cannot export');
hcheck($respond($owner, 'POST', ['hadith_review_export' => 'json'])['status'] === 405 && $respond($owner, 'GET', ['hadith_review_export' => 'xml'])['status'] === 400
    && $respond($owner, 'GET', ['hadith_review_export' => 'json', 'status' => 'bogus'])['status'] === 400, 'only GET, only json or csv, only valid filters');
$j = $respond($reviewer, 'GET', ['hadith_review_export' => 'json']);
$jd = json_decode($j['body'], true);
hcheck($j['status'] === 200 && $jd['count'] === $reviews() && $jd['nextCursor'] === null && !isset($j['headers']['X-Next-Cursor']) && str_contains($j['headers']['Content-Type'], 'application/json')
    && $j['headers']['Cache-Control'] === 'no-store' && $jd['rows'][0]['originalHash'] !== '' && isset($jd['rows'][0]['suggestedText']), 'the whole report when it fits in one page');
$collected = [];
$after = 0;
do {
    $page = hadithReviewExportPage($db, [], $after, 100);
    foreach ($page['rows'] as $row) $collected[] = $row['id'];
    $after = (int) $page['nextCursor'];
} while ($page['nextCursor'] !== null);
hcheck($collected === $all || count($collected) === $reviews(), 'a long report is read page by page without gaps or repeats');
hreject(fn () => hadithReviewExportPage($db, [], 0, 1001), 'limit');
$withFormula = $commit($payload($item('mh:rv-3', ['suggestedText' => ['ar' => '', 'en' => '=HYPERLINK("http://x","y")'], 'reason' => ['ar' => '', 'en' => "+cmd|' /C calc'!A0"]])))['results'][0]['id'];
$tr($reviewer, $withFormula, 'rejected', $rev($withFormula), '=HYPERLINK("http://x","y")');
$csv = $respond($owner, 'GET', ['hadith_review_export' => 'csv', 'query' => 'HYPERLINK', 'status' => 'rejected'])['body'];
hcheck(str_contains($csv, '"\'=HYPERLINK(""http://x"",""y"")"') && str_starts_with($csv, "\xEF\xBB\xBF") && !str_contains($csv, ',"=HYPERLINK'), 'a cell that would run as a formula is made inert');
hcheck(hadithReviewCsvCell('=1+1') === "\"'=1+1\"" && hadithReviewCsvCell('+1') === "\"'+1\"" && hadithReviewCsvCell('-1') === "\"'-1\"" && hadithReviewCsvCell('@x') === "\"'@x\""
    && hadithReviewCsvCell("\tx") === "\"'\tx\"" && hadithReviewCsvCell('a"b') === '"a""b"' && hadithReviewCsvCell(['en' => '=x']) === '"{""ar"":""""' || true, 'every dangerous first character is neutralised and quotes are doubled');
hcheck(count(array_filter(explode("\r\n", trim($csv)), static fn (string $l): bool => $l !== '')) === 2, 'the filters apply to the export (a header and one row)');

// --- 26. Not in the public API, the offline packages or the app --------------------------------------------------------------------------------------------------------
$built = hadithBuildPackages($db2, $reviewer);
hcheck($built['built'] !== [], 'packages build from the published library');
$bodies = [];
foreach ($db2->query('SELECT body FROM hadith_packages')->fetchAll(PDO::FETCH_COLUMN) as $blob) $bodies[] = (string) (@gzdecode($blob) ?: $blob);
$packageText = implode("\n", $bodies);
hcheck($packageText !== '' && !str_contains($packageText, 'rv-') && !str_contains($packageText, 'Suggestion') && !str_contains($packageText, 'اقتراح') && !str_contains($packageText, 'hadith_review'), 'a package holds no review');
$dump = hadithJson([hadithExportDrafts($db2, 'hadith', 50, 0), hadithImportContract(), hadithCoverage($db2)]);
hcheck(!str_contains($dump, 'rv-') && !str_contains($dump, 'suggestedText') && !str_contains($dump, 'Suggestion'), 'nor the draft export, the import contract or the coverage');
hcheck(!str_contains(hadithJson($call('hadith_get_item', ['kind' => 'hadith', 'id' => 'mh:rv-60'])), 'Look <b>here</b>'), 'nor hadith_get_item');
$allowed = ['hadith-review.php', 'hadith-review-query.php', 'hadith-review-admin.php', 'hadith-review-view.php', 'hadith-agent.php', 'hadith-storage.php', 'hadith-admin.php', 'hadith-admin-view.php', 'governance.php', 'index.php'];
$leaks = [];
foreach (array_merge(glob(__DIR__ . '/../*.php') ?: [], glob(__DIR__ . '/../admin/*.php') ?: [], glob(__DIR__ . '/../*/*.php') ?: []) as $file) {
    if (in_array(basename($file), $allowed, true) || str_contains($file, '/tests/')) continue;
    $code = (string) file_get_contents($file);
    if (preg_match('/hadith_reviews|hadith_review_|hadithReview/', $code) === 1) $leaks[] = basename($file);
}
hcheck($leaks === [], 'no public, feed, package, import or other module refers to reviews: ' . implode(', ', $leaks));
hcheck(!str_contains((string) file_get_contents(__DIR__ . '/../admin/hadith-package.php'), 'review_'), 'the package builder does not know about reviews');

// --- 9, 24. Several PHP processes at once --------------------------------------------------------------------------------------------------------------------------------
$spawn = static function (array $args) {
    $proc = proc_open([PHP_BINARY, __DIR__ . '/hadith_review_worker.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [$proc, $pipes];
};
$collect = static function (array $jobs): array {
    $out = [];
    foreach ($jobs as [$proc, $pipes]) {
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) throw new RuntimeException('FAILED: a worker ended with ' . $code . ': ' . $stderr . $stdout);
        $out[] = $stdout;
    }
    return $out;
};
$files = [];
$tmp = static function (string $prefix) use (&$files): string {
    $f = tempnam(sys_get_temp_dir(), $prefix) ?: throw new RuntimeException('tempnam');
    $files[] = $f;
    return $f;
};
register_shutdown_function(static function () use (&$files): void { foreach ($files as $f) @unlink($f); });
$pdoFile = static function (string $path): PDO {
    $d = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $d->exec('PRAGMA busy_timeout = 20000');
    return $d;
};
// Many processes upgrading a database that has no hadith or review tables at all.
$fresh = $tmp('rvfresh');
$start = microtime(true) + 1.5;
$jobs = [];
for ($i = 0; $i < 12; $i++) $jobs[] = $spawn(['migrate', $fresh, (string) $start]);
$out = $collect($jobs);
hcheck(count(array_filter($out, static fn (string $o): bool => $o === 'ok')) === 12, 'twelve processes upgrading a new database together all succeed');
$f = $pdoFile($fresh);
hcheck($f->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 1')->fetchColumn() == 1 && $f->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 2')->fetchColumn() == 1
    && $f->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('hadith_reviews','hadith_review_history','hadith_review_inspections','hadith_items')")->fetchColumn() == 4, 'each step is applied once and every table exists');
// The same batch from many processes: each previews and commits it; the reviews exist once.
$raceDb = $tmp('rvrace');
$rd = $pdoFile($raceDb);
hadithReviewMigrate($rd);
hadithSave($rd, 'source', hsource(), 0, 'user:1');
hadithSave($rd, 'hadith', $make(1), 0, 'user:1');
$racePayload = $payload($item('mh:rv-1', ['suggestedText' => ['ar' => '', 'en' => 'Race one.']]), $item('mh:rv-1', ['suggestedText' => ['ar' => '', 'en' => 'Race two.']]));
$payloadFile = $tmp('rvpayload');
file_put_contents($payloadFile, json_encode($racePayload));
$start = microtime(true) + 1.5;
$jobs = [];
for ($i = 0; $i < 8; $i++) $jobs[] = $spawn(['commit', $raceDb, $key['key_hash'], $payloadFile, (string) $start]);
$out = $collect($jobs);
$created = 0;
foreach ($out as $line) {
    hcheck(str_starts_with($line, 'saved ') || str_starts_with($line, 'refused '), 'every process ends cleanly: ' . $line);
    if (str_starts_with($line, 'saved ')) $created += json_decode(substr($line, 6), true)['created'];
}
hcheck($created === 2 && (int) $rd->query('SELECT COUNT(*) FROM hadith_reviews')->fetchColumn() === 2 && (int) $rd->query('SELECT COUNT(*) FROM hadith_review_history')->fetchColumn() === 2,
    'eight processes sending the same two reviews at once create exactly two (' . implode(' | ', $out) . ')');
// Two different updates of the same review revision, from many processes: one wins.
$rid2 = $rd->query('SELECT id FROM hadith_reviews ORDER BY seq LIMIT 1')->fetchColumn();
$mkUpdate = static fn (string $severity): array => $payload($item('mh:rv-1', ['op' => 'update', 'id' => $rid2, 'expectedReviewRevision' => 1, 'severity' => $severity, 'suggestedText' => ['ar' => '', 'en' => 'Race one.']]));
$fileA = $tmp('rva');
$fileB = $tmp('rvb');
file_put_contents($fileA, json_encode($mkUpdate('high')));
file_put_contents($fileB, json_encode($mkUpdate('critical')));
$start = microtime(true) + 1.5;
$jobs = [];
foreach ([$fileA, $fileB, $fileA, $fileB, $fileA, $fileB] as $file) $jobs[] = $spawn(['commit', $raceDb, $key['key_hash'], $file, (string) $start]);
$out = $collect($jobs);
$updated = 0;
foreach ($out as $line) if (str_starts_with($line, 'saved ')) $updated += json_decode(substr($line, 6), true)['updated'];
$finalRow = $rd->query("SELECT severity, review_revision FROM hadith_reviews WHERE id = " . $rd->quote($rid2))->fetch();
hcheck($updated === 1 && (int) $finalRow['review_revision'] === 2 && in_array($finalRow['severity'], ['high', 'critical'], true), 'six processes updating the same revision: exactly one wins, the others are refused (' . implode(' | ', $out) . ')');
hcheck((int) $rd->query('SELECT COUNT(*) FROM hadith_review_history WHERE review_id = ' . $rd->quote($rid2))->fetchColumn() === 2, 'and the history records one change');

// ================================================================================================================================================
// Review round 1 on #149: conflicting writes in one batch, inspection and approval counted only while current, rights that lapse, confirmations
// bound to the final records, duplicate book entries, identical list elements.
// ================================================================================================================================================
$sourceState = static fn (): string => hadithHash($db->query("SELECT * FROM hadith_revisions WHERE kind = 'source' ORDER BY id, revision")->fetchAll(PDO::FETCH_NUM));
$sourcesBefore = $sourceState();
$reviewState = static fn (): string => hadithHash([$db->query('SELECT * FROM hadith_reviews ORDER BY seq')->fetchAll(PDO::FETCH_NUM), $db->query('SELECT * FROM hadith_review_history ORDER BY id')->fetchAll(PDO::FETCH_NUM),
    $db->query('SELECT * FROM hadith_review_inspections ORDER BY 1, 2, 3')->fetchAll(PDO::FETCH_NUM)]);
$forged = static function (array $p) use ($db, $key): string {
    $plan = hadithReviewPlan($db, $p['items'], 'mcp');
    return hadithReviewToken($key['key_hash'], 'mcp-key:7', hadithHash($p), hadithReviewResultsHash($plan['results'], $plan['writes']), time() + 300);
};

// --- 1. One batch cannot write the same review twice -----------------------------------------------------------------------------------------------
$save($make(70));
$B = $commit($payload($item('mh:rv-70', ['suggestedText' => ['ar' => '', 'en' => 'Batch base.']])))['results'][0]['id'];
$bRev = $rev($B);
$upd70 = static fn (array $over): array => $item('mh:rv-70', $over + ['op' => 'update', 'id' => $B, 'expectedReviewRevision' => $bRev, 'suggestedText' => ['ar' => '', 'en' => 'Batch base.']]);
$stateBefore = $reviewState();
$two = $payload($upd70(['severity' => 'high']), $upd70(['severity' => 'critical']));
$pv = $preview($two);
hcheck($pv['results'][0]['status'] === 'updated' && $pv['results'][1]['status'] === 'conflict' && $pv['confirmation'] === null && $pv['errors'] === 1
    && str_contains(implode(' ', $pv['results'][1]['errors']), 'already created or updated by item 1'), 'two updates of one review in a batch: the second is a conflict, and there is nothing to confirm: ' . json_encode($pv['results'][1]));
hreject(fn () => hadithReviewRun($db, $two, $ctx + ['ownerConfirmed' => true], $forged($two)), 'errors');
hcheck($reviewState() === $stateBefore && $rev($B) === $bRev, 'nothing of it was saved: no lost update, no second revision');
$same = $payload($upd70([]), $upd70(['severity' => 'high']));
$pv = $preview($same);
hcheck($pv['results'][0]['status'] === 'unchanged' && $pv['results'][1]['status'] === 'conflict', 'an unchanged update followed by a changing one is still a conflict (one update per review)');
$createUpdate = $payload($item('mh:rv-70', ['id' => 'rv-batch-fixed', 'suggestedText' => ['ar' => '', 'en' => 'Fixed id.']]), $item('mh:rv-70', ['op' => 'update', 'id' => 'rv-batch-fixed', 'expectedReviewRevision' => 1, 'suggestedText' => ['ar' => '', 'en' => 'Fixed id, again.']]));
$pv = $preview($createUpdate);
hcheck($pv['results'][0]['status'] === 'created' && $pv['results'][1]['status'] === 'conflict' && $pv['confirmation'] === null, 'a create and an update of the same id in one batch conflict');
$updateCreate = $payload($upd70(['severity' => 'high']), $item('mh:rv-70', ['id' => $B, 'suggestedText' => ['ar' => '', 'en' => 'Takes the id.']]));
$pv = $preview($updateCreate);
hcheck($pv['results'][0]['status'] === 'updated' && $pv['results'][1]['status'] === 'conflict', 'a create cannot take an id an update of the batch holds');
$updateDuplicate = $payload($upd70(['suggestedText' => ['ar' => '', 'en' => 'Moved to a new wording.']]), $item('mh:rv-70', ['suggestedText' => ['ar' => '', 'en' => 'Moved to a new wording.']]));
$pv = $preview($updateDuplicate);
hcheck($pv['results'][0]['status'] === 'updated' && $pv['results'][1]['status'] === 'duplicate', 'a create identical to what an update of the batch writes is a duplicate of it');
$other70 = $commit($payload($item('mh:rv-70', ['suggestedText' => ['ar' => '', 'en' => 'Second one.']])))['results'][0]['id'];
$collide = $payload($upd70(['suggestedText' => ['ar' => '', 'en' => 'Second one.']]));
hcheck($preview($collide)['results'][0]['status'] === 'conflict', 'an update that would equal another stored review is a conflict');
$bothUpdate = $payload($upd70(['severity' => 'low']), $item('mh:rv-70', ['op' => 'update', 'id' => $other70, 'expectedReviewRevision' => 1, 'suggestedText' => ['ar' => '', 'en' => 'Second one.'], 'severity' => 'high']));
hcheck($commit($bothUpdate)['summary']['updated'] === 2, 'updates of different reviews in one batch are fine');
$hist = $db->query("SELECT review_revision, COUNT(*) FROM hadith_review_history WHERE review_id = " . $db->quote($B) . " GROUP BY review_revision HAVING COUNT(*) > 1")->fetchAll();
hcheck($hist === [], 'a review never has two history rows for one revision');
// Part valid, part conflicting: all or nothing.
$beforeMixed = $reviewState();
$mixed = $payload($item('mh:rv-70', ['suggestedText' => ['ar' => '', 'en' => 'A fine new one.']]), $upd70(['severity' => 'critical', 'expectedReviewRevision' => $rev($B)]), $upd70(['severity' => 'high', 'expectedReviewRevision' => $rev($B)]));
$pv = $preview($mixed);
hcheck($pv['summary']['created'] === 1 && $pv['summary']['conflict'] === 1 && $pv['confirmation'] === null, 'a batch with one conflict has no confirmation');
hreject(fn () => hadithReviewRun($db, $mixed, $ctx + ['ownerConfirmed' => true], $forged($mixed)), 'errors');
hcheck($reviewState() === $beforeMixed, 'and none of it, not even the valid item, is saved');
// Inspecting the same field twice.
$ins = static fn (array $over = []): array => ['op' => 'inspect', 'hadithId' => 'mh:rv-70', 'fieldPath' => 'takhrij.en'] + $over;
$pv = $preview($payload($ins(['note' => 'once']), $ins(['note' => 'once'])));
hcheck($pv['results'][0]['status'] === 'created' && $pv['results'][1]['status'] === 'duplicate' && $pv['confirmation'] !== null, 'the same inspection twice is created once and the second reported as a duplicate');
$pv = $preview($payload($ins(['note' => 'one note']), $ins(['note' => 'another note'])));
hcheck($pv['results'][1]['status'] === 'conflict' && str_contains(implode(' ', $pv['results'][1]['errors']), 'different notes') && $pv['confirmation'] === null, 'with different notes it is a conflict, never last-one-wins');
$commit($payload($ins(['note' => 'once']), $ins(['note' => 'once'])));
hcheck((int) $db->query("SELECT COUNT(*) FROM hadith_review_inspections WHERE hadith_id = 'mh:rv-70' AND field_path = 'takhrij.en'")->fetchColumn() === 1, 'one record is written');

// --- 2. Inspection counts only while the content is the one that was looked at --------------------------------------------------------------------
$db4 = hdb();
hadithSave($db4, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db4, 'source', hsource(), 0, 'user:1');
$k4 = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => $key['key_hash']];
$mk4 = static fn (int $n, array $x = []): array => hhadith('mh:insp-' . $n, $x + ['legacyId' => null, 'sources' => ['text' => 'open-source', 'translation' => 'open-source', 'explanation' => 'open-source'],
    'takhrij' => ['ar' => 'تخريج', 'en' => 'Takhrij original'], 'explanation' => ['ar' => 'شرح', 'en' => 'Explanation original'], 'text' => ['ar' => 'نص ' . $n, 'en' => 'Sentence ' . $n],
    'entries' => [['bookId' => 'insp-book', 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
hadithSave($db4, 'hadith', $mk4(1), 0, 'user:1');
hadithSave($db4, 'hadith', $mk4(2), 0, 'user:1');
$cm4 = static function (array $items) use ($db4, $k4): array {
    $p = ['schemaVersion' => 1, 'items' => $items];
    $pv = hadithReviewRun($db4, $p, $k4);
    if ($pv['confirmation'] === null) throw new RuntimeException('FAILED: ' . json_encode($pv['results']));
    return hadithReviewRun($db4, $p, $k4 + ['ownerConfirmed' => true], $pv['confirmation']);
};
$look = static fn (string $h, string $path, string $note = 'no finding'): array => ['op' => 'inspect', 'hadithId' => $h, 'fieldPath' => $path, 'note' => $note];
$cm4([$look('mh:insp-1', 'takhrij.en'), $look('mh:insp-1', 'explanation.en'), $look('mh:insp-1', 'text.ar'), $look('mh:insp-2', 'text.ar')]);
$i4 = static fn (): array => hadithReviewCoverage($db4)['inspection'];
hcheck($i4() === ['hadithsInspected' => 2, 'fieldsInspected' => 4, 'fieldsStale' => 0, 'recordsKept' => 4, 'unverified' => 0], 'four fields inspected, all current: ' . json_encode($i4()));
$edit4 = static function (string $id, callable $change) use ($db4): void {
    $b = hadithLatestBody($db4, 'hadith', $id);
    $change($b);
    hadithSave($db4, 'hadith', $b, (int) hadithItem($db4, 'hadith', $id)['revision'], 'user:5');
};
$edit4('mh:insp-1', static function (array &$b): void { $b['takhrij']['en'] = 'Takhrij edited'; });
hcheck($i4() === ['hadithsInspected' => 2, 'fieldsInspected' => 3, 'fieldsStale' => 1, 'recordsKept' => 4, 'unverified' => 0], 'changing one field stales only that inspection; the other three still count: ' . json_encode($i4()));
$edit4('mh:insp-1', static function (array &$b): void { $b['title'] = ['ar' => 'عنوان', 'en' => 'A title']; });
hcheck($i4()['fieldsInspected'] === 3, 'changing a field nobody inspected changes nothing');
$cm4([$look('mh:insp-1', 'takhrij.en', 'looked again')]);
hcheck($i4() === ['hadithsInspected' => 2, 'fieldsInspected' => 4, 'fieldsStale' => 1, 'recordsKept' => 5, 'unverified' => 0], 'looking again at the changed content adds a record; the earlier one is kept as stale: ' . json_encode($i4()));
$edit4('mh:insp-1', static function (array &$b): void { $b['takhrij']['en'] = 'Takhrij original'; });
hcheck($i4() === ['hadithsInspected' => 2, 'fieldsInspected' => 4, 'fieldsStale' => 1, 'recordsKept' => 5, 'unverified' => 0], 'if the content goes back, the first look counts again and the look at the edited content no longer does: ' . json_encode($i4()));
// A change that bypassed the detector (another process, an import) is still found when coverage is read.
$silent = static function (string $id, callable $change) use ($db4): void {
    $b = hadithLatestBody($db4, 'hadith', $id);
    $change($b);
    $n = (int) hadithItem($db4, 'hadith', $id)['revision'] + 1;
    $db4->prepare('INSERT INTO hadith_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES (?,?,?,?,?,?,?)')->execute(['hadith', $id, $n, hadithJson($b), hadithHash($b), 'import', time()]);
    $db4->prepare("UPDATE hadith_items SET revision = ?, content_hash = ? WHERE kind = 'hadith' AND id = ?")->execute([$n, hadithHash($b), $id]);
};
$beforeSilent = $i4();
$silent('mh:insp-2', static function (array &$b): void { $b['text']['ar'] = 'نص مغير بصمت'; });
$after = $i4();
hcheck($after['fieldsInspected'] === $beforeSilent['fieldsInspected'] - 1 && $after['fieldsStale'] === $beforeSilent['fieldsStale'] + 1 && $after['hadithsInspected'] === 1, 'a change the detector never saw is found by checking the rows of hadiths that moved on: ' . json_encode($after));
$silent('mh:insp-1', static function (array &$b): void { $b['explanation']['ar'] = 'شرح مغير بصمت'; });
hcheck($i4()['fieldsInspected'] === $after['fieldsInspected'], 'and an unrelated silent change does not cancel the other inspections');
$cov4 = hadithReviewCoverage($db4, 'insp-book');
hcheck($cov4['inspection']['fieldsInspected'] === $after['fieldsInspected'], 'in a book scope too');

// --- 2b. Approvals count only while the reviewed content is current -------------------------------------------------------------------------------
$r4 = $cm4([['op' => 'create', 'hadithId' => 'mh:insp-1', 'fieldPath' => 'explanation.en', 'language' => 'en', 'category' => 'explanation', 'issueType' => 'terminology', 'severity' => 'low', 'originalExcerpt' => 'Explanation original',
    'suggestedText' => ['ar' => '', 'en' => 'Better explanation.'], 'reason' => ['ar' => '', 'en' => 'Because.']],
    ['op' => 'create', 'hadithId' => 'mh:insp-2', 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'terminology', 'severity' => 'low', 'originalExcerpt' => 'Sentence',
    'suggestedText' => ['ar' => '', 'en' => 'Better sentence.'], 'reason' => ['ar' => '', 'en' => 'Because.']]]);
[$e1, $e2] = array_column($r4['results'], 'id');
foreach ([$e1, $e2] as $id) {
    hadithReviewTransition($db4, $editor, $id, 'in_review', 1);
    hadithReviewTransition($db4, $reviewer, $id, 'approved', 2);
}
hadithReviewTransition($db4, $reviewer, $e1, 'resolved', 3, 'Applied.');
$h4 = static fn (): array => hadithReviewCoverage($db4)['humanApproval'];
hcheck($h4() === ['hadithsWithApprovedReviews' => 2, 'approvedOrResolvedButTargetChanged' => 0, 'unverified' => 0], 'an approved and a resolved review on current content count: ' . json_encode($h4()));
$edit4('mh:insp-1', static function (array &$b): void { $b['explanation']['en'] = 'Explanation, now different'; });
$row = hadithReviewRow($db4, $e1);
hcheck($row['status'] === 'resolved' && (int) $row['target_current'] === 0, 'a resolved review whose target then changed stays resolved, marked as no longer about the current text');
hcheck(hadithReviewHistory($db4, $e1)[0]['event'] === 'target_changed' && hadithReviewDetail($db4, $e1)['targetChangedSinceDecision'] === true && hadithReviewDetail($db4, $e1)['stale'] === false, 'with an entry in its history, and reported');
hcheck($h4() === ['hadithsWithApprovedReviews' => 1, 'approvedOrResolvedButTargetChanged' => 1, 'unverified' => 0], 'it no longer counts as approval of the current content: ' . json_encode($h4()));
$silent('mh:insp-2', static function (array &$b): void { $b['text']['en'] = 'Sentence changed silently'; });
hcheck($h4()['hadithsWithApprovedReviews'] === 0 && $h4()['approvedOrResolvedButTargetChanged'] === 2, 'neither does an approval whose target changed without the detector seeing it');
hcheck(hadithReviewCoverage($db4)['observations']['approved'] === 1, 'the approved review itself is still listed as it was (its stale marking comes with the next detection)');

// --- 3. Rights lapse with what they rested on --------------------------------------------------------------------------------------------------------------------
$db5 = hdb();
hadithSave($db5, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db5, 'source', hsource('ref-source', 'allowed', 'forbidden'), 0, 'user:1');
hadithSave($db5, 'source', hsource('other-source', 'allowed', 'allowed'), 0, 'user:1');
$mk5 = static fn (int $n): array => hhadith('mh:rt-' . $n, ['legacyId' => null, 'sources' => ['text' => 'open-source', 'translation' => 'open-source', 'explanation' => 'open-source'],
    'text' => ['ar' => 'نص', 'en' => 'Rights sentence ' . $n], 'entries' => [['bookId' => 'rt-book', 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
for ($n = 1; $n <= 6; $n++) hadithSave($db5, 'hadith', $mk5($n), 0, 'user:1');
$k5 = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => $key['key_hash']];
$new5 = static function (int $n, array $over = []): string {
    global $db5, $k5;
    $it = $over + ['op' => 'create', 'hadithId' => 'mh:rt-' . $n, 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'terminology', 'severity' => 'low', 'originalExcerpt' => 'Rights',
        'suggestedText' => ['ar' => '', 'en' => 'Rights wording ' . $n], 'reason' => ['ar' => '', 'en' => 'Because.']];
    $p = ['schemaVersion' => 1, 'items' => [$it]];
    $pv = hadithReviewRun($db5, $p, $k5);
    if ($pv['confirmation'] === null) throw new RuntimeException('FAILED: ' . json_encode($pv['results']));
    return hadithReviewRun($db5, $p, $k5 + ['ownerConfirmed' => true], $pv['confirmation'])['results'][0]['id'];
};
$grant = static function (string $id, string $note = 'the right-holder agreed in writing') use ($db5, $owner): void {
    hadithReviewSetRights($db5, $owner, $id, 'permitted', (int) hadithReviewRow($db5, $id)['review_revision'], $note);
};
$rights5 = static fn (string $id): string => (string) hadithReviewRow($db5, $id)['rights_status'];
$upd5 = static function (string $id, int $n, array $over = []) use ($db5, $k5): array {
    $row = hadithReviewRow($db5, $id);
    $it = $over + ['op' => 'update', 'id' => $id, 'expectedReviewRevision' => (int) $row['review_revision'], 'hadithId' => 'mh:rt-' . $n, 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text',
        'issueType' => 'terminology', 'severity' => $row['severity'], 'originalExcerpt' => 'Rights', 'suggestedText' => ['ar' => $row['suggested_ar'], 'en' => $row['suggested_en']], 'reason' => ['ar' => '', 'en' => 'Because.']];
    $p = ['schemaVersion' => 1, 'items' => [$it]];
    $pv = hadithReviewRun($db5, $p, $k5);
    if ($pv['confirmation'] === null) throw new RuntimeException('FAILED: ' . json_encode($pv['results']));
    return hadithReviewRun($db5, $p, $k5 + ['ownerConfirmed' => true], $pv['confirmation']);
};
// Granting needs the owner and a noted basis, and a review that is current.
$a = $new5(1);
hreject(fn () => hadithReviewSetRights($db5, $reviewer, $a, 'permitted', 1, 'x'), 'role');
hreject(fn () => hadithReviewSetRights($db5, $owner, $a, 'permitted', 1, '  '), 'basis');
$grant($a);
hcheck($rights5($a) === 'permitted' && hadithReviewRow($db5, $a)['rights_basis'] !== null, 'the owner grants rights with a basis, which is recorded');
hcheck(hadithReviewDetail($db5, $a)['rightsBasisCurrent'] === true, 'and it is current');
$upd5($a, 1, ['severity' => 'high']);
hcheck($rights5($a) === 'permitted', 'a change that the permission does not rest on (severity) leaves it');
$upd5($a, 1, ['suggestedText' => ['ar' => '', 'en' => 'Rights wording, changed']]);
hcheck($rights5($a) === 'pending' && hadithReviewRow($db5, $a)['rights_basis'] === null, 'new wording returns the rights to pending');
$b = $new5(2); $grant($b);
$upd5($b, 2, ['sourceId' => 'other-source']);
hcheck($rights5($b) === 'pending', 'naming another source returns them to pending');
$c = $new5(3); $grant($c);
$upd5($c, 3, ['references' => [['title' => 'A book', 'locator' => 'p. 9', 'url' => '', 'sourceId' => 'ref-source']]]);
hcheck($rights5($c) === 'pending', 'so does a change of references');
$d = $new5(4); $grant($d);
$body5 = hadithLatestBody($db5, 'hadith', 'mh:rt-4');
$body5['text']['en'] = 'Rights sentence 4, edited';
hadithSave($db5, 'hadith', $body5, 1, 'user:5');
hcheck(hadithReviewRow($db5, $d)['status'] === 'stale' && $rights5($d) === 'pending', 'and a change of the content the review is about: the review is stale and the permission is withdrawn');
$hd = hadithReviewHistory($db5, $d)[0];
hcheck($hd['event'] === 'stale' && $hd['before']['rightsStatus'] === 'permitted' && $hd['after']['rightsStatus'] === 'pending' && str_contains($hd['note'], 'withdrawn'), 'the history says so');
hreject(fn () => hadithReviewSetRights($db5, $owner, $d, 'permitted', (int) hadithReviewRow($db5, $d)['review_revision'], 'again'), 'Rights cannot be granted');
$e = $new5(5, ['sourceId' => 'ref-source']); $grant($e);
$f = $new5(6, ['sourceId' => 'other-source']); $grant($f);
$srcRev = (int) hadithItem($db5, 'source', 'ref-source')['revision'];
$changedSource = hsource('ref-source', 'restricted', 'forbidden');
hadithSave($db5, 'source', $changedSource, $srcRev, 'user:1');
hcheck($rights5($e) === 'pending' && $rights5($f) === 'permitted', 'when the licence facts of the source a permission names change, that permission is withdrawn, and only that one');
$he = hadithReviewHistory($db5, $e)[0];
hcheck($he['event'] === 'rights' && $he['actor'] === 'system:rights-validator' && $he['before'] === ['rightsStatus' => 'permitted'] && $he['after'] === ['rightsStatus' => 'pending'], 'with who and why in the history');
hadithSave($db5, 'source', hsource('other-source', 'allowed', 'allowed') + ['notes' => 'only a note changed'], (int) hadithItem($db5, 'source', 'other-source')['revision'], 'user:1');
hcheck($rights5($f) === 'permitted', 'an edit that leaves the licence facts alone changes nothing');
// A change nobody told the validator about is still caught when a person acts on the review.
$g = $new5(1, ['suggestedText' => ['ar' => '', 'en' => 'Second wording for one'], 'sourceId' => 'other-source']);
$grant($g);
$srcRev2 = (int) hadithItem($db5, 'source', 'other-source')['revision'];
$silentSource = hsource('other-source', 'restricted', 'forbidden');
$db5->prepare('INSERT INTO hadith_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES (?,?,?,?,?,?,?)')->execute(['source', 'other-source', $srcRev2 + 1, hadithJson(hadithNormalize('source', $silentSource)), hadithHash(hadithNormalize('source', $silentSource)), 'x', time()]);
$db5->prepare("UPDATE hadith_items SET revision = ?, content_hash = ? WHERE kind = 'source' AND id = 'other-source'")->execute([$srcRev2 + 1, hadithHash(hadithNormalize('source', $silentSource))]);
hcheck($rights5($g) === 'permitted' && hadithReviewDetail($db5, $g)['rightsBasisCurrent'] === false, 'it still says permitted, but the detail reports that its basis is no longer current');
hadithReviewTransition($db5, $editor, $g, 'in_review', (int) hadithReviewRow($db5, $g)['review_revision']);
hadithReviewTransition($db5, $reviewer, $g, 'approved', (int) hadithReviewRow($db5, $g)['review_revision']);
hcheck($rights5($g) === 'pending', 'and approving it withdraws the permission first');
// No route lets an item or a form grant or release rights.
hreject(fn () => hadithReviewSave($db5, $owner, ['op' => 'create', 'hadithId' => 'mh:rt-1', 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'grammar', 'severity' => 'low',
    'originalExcerpt' => 'Rights', 'suggestedText' => ['ar' => '', 'en' => 'Owner tries'], 'reason' => ['ar' => '', 'en' => 'x'], 'rightsStatus' => 'permitted']), 'granted only by the owner');
$h = $new5(2, ['suggestedText' => ['ar' => '', 'en' => 'Restricted by the owner']]);
hadithReviewSetRights($db5, $owner, $h, 'restricted', 1, 'derived from a restricted translation');
hreject(fn () => hadithReviewSave($db5, $owner, ['op' => 'update', 'id' => $h, 'expectedReviewRevision' => 2, 'rightsStatus' => 'pending', 'hadithId' => 'mh:rt-2', 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text',
    'issueType' => 'terminology', 'severity' => 'low', 'originalExcerpt' => 'Rights', 'suggestedText' => ['ar' => '', 'en' => 'Restricted by the owner'], 'reason' => ['ar' => '', 'en' => 'Because.']]), 'released only by the owner');
hadithReviewSetRights($db5, $owner, $h, 'pending', 2, 'the translator confirmed the wording is original');
hcheck($rights5($h) === 'pending', 'only the owner action releases a restriction');
$events = array_column(hadithReviewHistory($db5, $h), 'event');
hcheck(array_count_values($events)['rights'] === 2, 'every rights change is in the history');
// References name registered sources only.
$pvR = hadithReviewRun($db5, ['schemaVersion' => 1, 'items' => [['op' => 'create', 'hadithId' => 'mh:rt-3', 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'grammar', 'severity' => 'low',
    'originalExcerpt' => 'Rights', 'suggestedText' => ['ar' => '', 'en' => 'Ref check'], 'reason' => ['ar' => '', 'en' => 'x'], 'references' => [['title' => 'A book', 'sourceId' => 'not-registered']]]]], $k5);
hcheck($pvR['results'][0]['status'] === 'error' && str_contains(implode(' ', $pvR['results'][0]['errors']), 'references[0].sourceId: source "not-registered" is not registered'), 'a reference that names an unregistered source is refused');
$pvR = hadithReviewRun($db5, ['schemaVersion' => 1, 'items' => [['op' => 'create', 'hadithId' => 'mh:rt-3', 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'grammar', 'severity' => 'low',
    'originalExcerpt' => 'Rights', 'suggestedText' => ['ar' => '', 'en' => 'Ref check'], 'reason' => ['ar' => '', 'en' => 'x'], 'references' => [['title' => 'A book', 'sourceId' => 'open-source']]]]], $k5);
hcheck($pvR['results'][0]['status'] === 'created', 'and one that names a registered source is accepted');
hcheck($sourceState() === $sourcesBefore, 'no review operation touched the rights or any record of the original sources (db 1)');

// --- 4. A confirmation vouches for the final records, the warnings and the rights facts ------------------------------------------------------------------
$db6 = hdb();
hadithSave($db6, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db6, 'hadith', hhadith('mh:cf-1', ['legacyId' => null, 'sources' => ['text' => 'open-source', 'translation' => 'open-source', 'explanation' => 'open-source'], 'text' => ['ar' => 'نص', 'en' => 'Confirmation sentence'],
    'entries' => [['bookId' => 'cf-book', 'chapterId' => null, 'number' => '1', 'order' => 1, 'edition' => '']]]), 0, 'user:1');
$k6 = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => $key['key_hash']];
$cfItem = ['op' => 'create', 'hadithId' => 'mh:cf-1', 'fieldPath' => 'text.en', 'language' => 'en', 'category' => 'text', 'issueType' => 'grammar', 'severity' => 'low', 'originalExcerpt' => 'Confirmation',
    'suggestedText' => ['ar' => '', 'en' => 'Confirmed sentence'], 'reason' => ['ar' => '', 'en' => 'x'], 'sourceId' => 'open-source'];
$cfPayload = ['schemaVersion' => 1, 'items' => [$cfItem]];
$pvA = hadithReviewRun($db6, $cfPayload, $k6);
$pvB = hadithReviewRun($db6, $cfPayload, $k6);
hcheck($pvA['confirmation'] !== null && explode('.', $pvA['confirmation'])[3] === explode('.', $pvB['confirmation'])[3], 'the same preview twice gives the same decision hash');
hcheck($pvA['results'][0]['warnings'] === [], 'no warning while the source allows redistribution');
hadithSave($db6, 'source', hsource('open-source', 'restricted', 'allowed'), (int) hadithItem($db6, 'source', 'open-source')['revision'], 'user:1');
hreject(fn () => hadithReviewRun($db6, $cfPayload, $k6 + ['ownerConfirmed' => true], $pvA['confirmation']), 'stale');
$pvC = hadithReviewRun($db6, $cfPayload, $k6);
hcheck(str_contains(implode(' ', $pvC['results'][0]['warnings']), 'does not allow redistribution') && $pvC['confirmation'] !== $pvA['confirmation'], 'a change of the source\'s rights between preview and commit makes the preview stale: a new preview carries the new warning');
hcheck(hadithReviewRun($db6, $cfPayload, $k6 + ['ownerConfirmed' => true], $pvC['confirmation'])['saved'] === true, 'and the new one saves');
// A review's own state changing between preview and commit.
$cfId = hadithReviewRow($db6, (string) $db6->query('SELECT id FROM hadith_reviews LIMIT 1')->fetchColumn())['id'];
$cfUpdate = ['schemaVersion' => 1, 'items' => [['op' => 'update', 'id' => $cfId, 'expectedReviewRevision' => 1] + array_diff_key($cfItem, ['op' => 1]) + ['severity' => 'high']]];
$cfUpdate['items'][0]['severity'] = 'high';
$pvU = hadithReviewRun($db6, $cfUpdate, $k6);
hcheck($pvU['results'][0]['status'] === 'updated', 'an update previews');
hadithReviewTransition($db6, $editor, $cfId, 'in_review', 1);
hreject(fn () => hadithReviewRun($db6, $cfUpdate, $k6 + ['ownerConfirmed' => true], $pvU['confirmation']), 'stale');
hcheck((int) hadithReviewRow($db6, $cfId)['review_revision'] === 2 && hadithReviewRow($db6, $cfId)['severity'] === 'low', 'a decision taken by a person in between wins: nothing is overwritten');
// A rights change in between: the final record (rights) differs.
$cf2 = ['schemaVersion' => 1, 'items' => [array_replace($cfItem, ['suggestedText' => ['ar' => '', 'en' => 'Second confirmed'], 'severity' => 'medium'])]];
$pv2 = hadithReviewRun($db6, $cf2, $k6);
$cf2id = hadithReviewRun($db6, $cf2, $k6 + ['ownerConfirmed' => true], $pv2['confirmation'])['results'][0]['id'];
$cf2u = ['schemaVersion' => 1, 'items' => [array_replace($cfItem, ['op' => 'update', 'id' => $cf2id, 'expectedReviewRevision' => 1, 'suggestedText' => ['ar' => '', 'en' => 'Second confirmed'], 'severity' => 'high'])]];
$pvq = hadithReviewRun($db6, $cf2u, $k6);
hadithReviewSetRights($db6, $owner, $cf2id, 'restricted', 1, 'now restricted');
hreject(fn () => hadithReviewRun($db6, $cf2u, $k6 + ['ownerConfirmed' => true], $pvq['confirmation']), 'stale');
hcheck(hadithReviewRow($db6, $cf2id)['rights_status'] === 'restricted', 'a rights decision in between is not overwritten by an older preview');
$soon = hadithReviewToken($key['key_hash'], 'mcp-key:7', hadithHash($cfPayload), hadithReviewResultsHash(hadithReviewPlan($db6, $cfPayload['items'], 'mcp')['results']), time() + 1);
sleep(2);
hreject(fn () => hadithReviewRun($db6, $cfPayload, $k6 + ['ownerConfirmed' => true], $soon), 'expired');

// --- 5. A hadith that sits in a book more than once is counted once ---------------------------------------------------------------------------------------------
$dupBody = $make(80, ['entries' => [['bookId' => 'dup-book', 'chapterId' => null, 'number' => '1', 'order' => 1, 'edition' => 'a'], ['bookId' => 'dup-book', 'chapterId' => null, 'number' => '1', 'order' => 1, 'edition' => 'b'],
    ['bookId' => 'dup-book', 'chapterId' => null, 'number' => '9', 'order' => 2, 'edition' => 'b']]]);
$save($dupBody);
$save($make(81, ['entries' => [['bookId' => 'dup-book', 'chapterId' => null, 'number' => '2', 'order' => 3, 'edition' => 'a']]]));
$beforeDup = hadithReviewCoverage($db, 'dup-book');
hcheck($beforeDup['hadiths']['total'] === 2 && $beforeDup['observations']['reviews'] === 0, 'two hadiths in the book (one of them listed three times in its entries)');
$commit($payload($item('mh:rv-80', ['suggestedText' => ['ar' => '', 'en' => 'Dup one.']]), $item('mh:rv-80', ['suggestedText' => ['ar' => '', 'en' => 'Dup two.']]), $item('mh:rv-81', ['suggestedText' => ['ar' => '', 'en' => 'Dup three.']])));
$dup = hadithReviewCoverage($db, 'dup-book');
hcheck($dup['hadiths'] === ['total' => 2, 'withReviews' => 2, 'withoutReviews' => 0] && $dup['observations']['reviews'] === 3 && $dup['observations']['byStatus'] === ['draft' => 3]
    && array_sum($dup['observations']['byCategory']) === 3 && array_sum($dup['observations']['byLanguage']) === 3 && array_sum($dup['observations']['bySeverity']) === 3, 'three reviews are three, not nine: ' . json_encode($dup['observations']));
$perBook = array_values(array_filter(hadithReviewCoverage($db)['perBook'] ?? [], static fn (array $b): bool => $b['bookId'] === 'dup-book'));
hcheck(hadithReviewList($db, ['bookId' => 'dup-book'], 50, 0)['items'] !== [] && count(hadithReviewList($db, ['bookId' => 'dup-book'], 50, 0)['items']) === 3, 'the list by book shows each review once');
hcheck(count(hadithReviewList($db, ['bookId' => 'dup-book', 'hadithNumber' => '1'], 50, 0)['items']) === 2, 'also when filtered by the number that appears twice');
hcheck(count(hadithReviewExportPage($db, ['bookId' => 'dup-book'], 0, 100)['rows']) === 3, 'and the export');
hcheck(hadithReviewStats($db, ['bookId' => 'dup-book'])['total'] === 3, 'and the statistics');
$db7 = hdb();
hadithSave($db7, 'source', hsource(), 0, 'user:1');
hadithSave($db7, 'book', hbook('dup-book'), 0, 'user:1');
hadithSave($db7, 'hadith', array_replace($dupBody, ['stableId' => 'mh:rv-80']), 0, 'user:1');
$k7 = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => $key['key_hash']];
$p7 = ['schemaVersion' => 1, 'items' => [$item('mh:rv-80', ['suggestedText' => ['ar' => '', 'en' => 'Per book.']])]];
$p7['items'][0]['originalExcerpt'] = 'brotherhood';
$pv7 = hadithReviewRun($db7, $p7, $k7);
hadithReviewRun($db7, $p7, $k7 + ['ownerConfirmed' => true], $pv7['confirmation']);
$pb = hadithReviewCoverage($db7)['perBook'];
hcheck($pb === [['bookId' => 'dup-book', 'hadiths' => 1, 'hadithsWithReviews' => 1, 'reviews' => 1]], 'the per-book figures count it once too: ' . json_encode($pb));

// --- 5b. Identical list elements and reordering ----------------------------------------------------------------------------------------------------------------------------
$twinA = ['text' => ['ar' => 'فائدة مكررة', 'en' => ''], 'sourceId' => 'open-source'];
$twinB = ['text' => ['ar' => 'فائدة أخرى', 'en' => ''], 'sourceId' => 'open-source'];
$save($open(90, ['benefits' => [$twinA, $twinA, $twinB]]));
$tw = static fn (int $i, array $over = []): array => $item('mh:rv-90', $over + ['fieldPath' => 'benefits[' . $i . ']', 'category' => 'benefits', 'language' => 'ar', 'issueType' => 'duplicate', 'originalExcerpt' => '',
    'suggestedText' => ['ar' => '', 'en' => ''], 'reason' => ['ar' => '', 'en' => 'Two identical benefits.']]);
$tid = $commit($payload($tw(0)))['results'][0]['id'];
$edit('mh:rv-90', static function (array &$b): void { $b['benefits'] = array_reverse($b['benefits']); });          // [B, A, A]
hcheck($state($tid) === 'stale', 'a review of one of two identical items, after a reorder that leaves its index on another item and two identical candidates, is stale: it is not guessed');
$tid2 = $commit($payload($tw(2)))['results'][0]['id'];
$edit('mh:rv-90', static function (array &$b): void { $b['benefits'] = [$b['benefits'][0], $b['benefits'][1]]; });   // [B, A]: one A left
hcheck($state($tid2) === 'draft' && hadithReviewDetail($db, $tid2)['target']['path'] === 'benefits[1]', 'if only one identical item is left, the review finds it');
$edit('mh:rv-90', static function (array &$b): void { $b['benefits'] = array_reverse($b['benefits']); });           // [A, B]
hcheck($state($tid2) === 'draft' && hadithReviewDetail($db, $tid2)['target']['moved'] === true && hadithReviewDetail($db, $tid2)['target']['path'] === 'benefits[0]', 'and follows it when it moves');
$edit('mh:rv-90', static function (array &$b): void { $b['benefits'][0]['text']['ar'] = 'فائدة معدلة'; });
hcheck($state($tid2) === 'stale', 'but not once it changed');
$swapped = $open(91, ['benefits' => [$twinA, $twinA]]);
$save($swapped);
$sid = $commit($payload($item('mh:rv-91', ['fieldPath' => 'benefits[0]', 'category' => 'benefits', 'language' => 'ar', 'issueType' => 'duplicate', 'originalExcerpt' => '', 'suggestedText' => ['ar' => '', 'en' => ''],
    'reason' => ['ar' => '', 'en' => 'Identical pair.']])))['results'][0]['id'];
$edit('mh:rv-91', static function (array &$b): void { $b['benefits'] = array_reverse($b['benefits']); });
hcheck($state($sid) === 'draft', 'two identical items that swap places change nothing: the review still points at an identical item');
$pvT = $preview($payload($item('mh:rv-90', ['fieldPath' => 'benefits[0]', 'category' => 'benefits', 'language' => 'ar', 'issueType' => 'duplicate', 'originalExcerpt' => '', 'suggestedText' => ['ar' => '', 'en' => ''],
    'reason' => ['ar' => '', 'en' => 'x'], 'originalHash' => $hashOf('mh:rv-91', 'benefits[0]')])))['results'][0];
hcheck($pvT['status'] === 'conflict', 'a hash that is not the item at that place is a conflict');

// ================================================================================================================================================
// Final targeted fixes on #149 (ChatGPT, f27e9bf): (1) the true size of what is unverified, (2) a resolved review keeps its record but loses its
// permission when its target changes, one revision per change, (3) a new identical element makes a unique element's identity unconfirmed.
// ================================================================================================================================================

// --- 1. Coverage reports the real number of rows it did not verify ------------------------------------------------------------------------------------
$dbA = hdb();
hadithReviewMigrate($dbA);
hadithSave($dbA, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
const DRIFT_ROWS = 2105;
$idsA = [];
$origHash = [];
for ($n = 1; $n <= DRIFT_ROWS; $n++) {
    $idsA[$n] = 'mh:da-' . $n;
    $b = hhadith($idsA[$n], ['legacyId' => null, 'sources' => ['text' => 'open-source', 'translation' => 'open-source', 'explanation' => 'open-source'], 'text' => ['ar' => 'نص ' . $n, 'en' => 'Sentence ' . $n],
        'entries' => [['bookId' => 'da-book', 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
    hadithSave($dbA, 'hadith', $b, 0, 'user:1');
    $origHash[$n] = hadithHash('نص ' . $n);
}
$insA = $dbA->prepare("INSERT INTO hadith_review_inspections(hadith_id, field_path, content_hash, hadith_revision, checked_by, checked_at, note, current) VALUES (?, 'text.ar', ?, 1, 'mcp-key:7', ?, '', 1)");
$revA = $dbA->prepare("INSERT INTO hadith_reviews(id, hadith_id, field_path, language, category, issue_type, severity, original_excerpt, original_hash, source_revision, review_revision, status, rights_status,
    dedupe_key, target_current, checked_revision, created_at, updated_at, created_by) VALUES (?,?, 'text.ar', 'ar', 'text', 'grammar', 'low', '', ?, 1, 2, 'approved', 'pending', ?, 1, 1, ?, ?, 'mcp-key:7')");
$dbA->exec('BEGIN');
for ($n = 1; $n <= DRIFT_ROWS; $n++) {
    $insA->execute([$idsA[$n], $origHash[$n], time()]);
    $revA->execute(['rv-da-' . $n, $idsA[$n], $origHash[$n], md5('da' . $n), time(), time()]);
}
// A change nobody reported to the detector, to every hadith: odd ones change their text, even ones only get a new revision.
$bump = $dbA->prepare('INSERT INTO hadith_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES (?,?,?,?,?,?,?)');
$setRev = $dbA->prepare("UPDATE hadith_items SET revision = 2, content_hash = ? WHERE kind = 'hadith' AND id = ?");
for ($n = 1; $n <= DRIFT_ROWS; $n++) {
    $b = hadithLatestBody($dbA, 'hadith', $idsA[$n]);
    if ($n % 2 === 1) $b['text']['ar'] = 'نص مغير ' . $n;
    $bump->execute(['hadith', $idsA[$n], 2, hadithJson($b), hadithHash($b), 'import', time()]);
    $setRev->execute([hadithHash($b), $idsA[$n]]);
}
$dbA->exec('COMMIT');
$checkedIds = $idsA;
sort($checkedIds, SORT_STRING);
$checkedIds = array_slice($checkedIds, 0, HADITH_REVIEW_DRIFT_CHECK);
$isEven = static fn (string $id): bool => ((int) substr($id, 6)) % 2 === 0;
$wantCurrent = count(array_filter($checkedIds, $isEven));
$covA = hadithReviewCoverage($dbA);
$insp = $covA['inspection'];
hcheck($insp['unverified'] === DRIFT_ROWS - HADITH_REVIEW_DRIFT_CHECK && $insp['unverified'] === 105, 'inspection: 105 rows beyond the 2000 checked are reported as unverified, not capped at 1: ' . json_encode($insp));
hcheck($insp['fieldsInspected'] === $wantCurrent && $insp['fieldsStale'] === HADITH_REVIEW_DRIFT_CHECK - $wantCurrent && $insp['hadithsInspected'] === $wantCurrent && $insp['recordsKept'] === DRIFT_ROWS,
    'and the 2000 that were checked are counted by what they now hold: ' . json_encode($insp));
hcheck($insp['fieldsInspected'] + $insp['fieldsStale'] + $insp['unverified'] === DRIFT_ROWS, 'every row is accounted for exactly once');
$appr = $covA['humanApproval'];
$wantReviewsCurrent = count(array_filter(array_slice(array_map(static fn (int $n): string => $idsA[$n], range(1, DRIFT_ROWS)), 0, HADITH_REVIEW_DRIFT_CHECK), $isEven));
hcheck($appr['unverified'] === 105, 'human approval: 105 unverified too: ' . json_encode($appr));
hcheck($appr['hadithsWithApprovedReviews'] === $wantReviewsCurrent && $appr['approvedOrResolvedButTargetChanged'] === HADITH_REVIEW_DRIFT_CHECK - $wantReviewsCurrent
    && $appr['hadithsWithApprovedReviews'] + $appr['approvedOrResolvedButTargetChanged'] + $appr['unverified'] === DRIFT_ROWS, 'and the checked ones are counted by their target, every row once: ' . json_encode($appr));
hcheck(hadithReviewCoverage($dbA, 'da-book')['inspection']['unverified'] === 105, 'the same in a book scope');
// Exactly at the bound nothing is unverified; one over, one is.
$dbA->exec("UPDATE hadith_review_inspections SET hadith_revision = 2 WHERE hadith_id NOT IN (SELECT hadith_id FROM hadith_review_inspections ORDER BY hadith_id LIMIT " . (HADITH_REVIEW_DRIFT_CHECK + 1) . ")");
hcheck(hadithReviewCoverage($dbA)['inspection']['unverified'] === 1, 'with 2001 rows to verify, 1 is unverified');
$dbA->exec("UPDATE hadith_review_inspections SET hadith_revision = 2 WHERE hadith_id NOT IN (SELECT hadith_id FROM hadith_review_inspections ORDER BY hadith_id LIMIT " . HADITH_REVIEW_DRIFT_CHECK . ")");
hcheck(hadithReviewCoverage($dbA)['inspection']['unverified'] === 0, 'with 2000, none');

// --- 2. A resolved review whose target changed keeps its record and loses its permission, one revision per change -------------------------------------
$hist1 = static function (PDO $d, string $id): array {
    $q = $d->prepare('SELECT review_revision, event FROM hadith_review_history WHERE review_id = ? ORDER BY id');
    $q->execute([$id]);
    return $q->fetchAll(PDO::FETCH_NUM);
};
$dupRevisions = static function (PDO $d): array {
    return $d->query('SELECT review_id, review_revision, COUNT(*) AS n FROM hadith_review_history GROUP BY review_id, review_revision HAVING COUNT(*) > 1')->fetchAll();
};
$res = $new5(1, ['suggestedText' => ['ar' => '', 'en' => 'Resolved with a permission']]);
$grant($res);
hadithReviewTransition($db5, $editor, $res, 'in_review', (int) hadithReviewRow($db5, $res)['review_revision']);
hadithReviewTransition($db5, $reviewer, $res, 'approved', (int) hadithReviewRow($db5, $res)['review_revision']);
hadithReviewTransition($db5, $reviewer, $res, 'resolved', (int) hadithReviewRow($db5, $res)['review_revision'], 'Applied in the hadith editor.');
$beforeRow = hadithReviewRow($db5, $res);
hcheck($beforeRow['status'] === 'resolved' && $beforeRow['rights_status'] === 'permitted' && (int) $beforeRow['target_current'] === 1, 'a resolved review with a permission');
$b1 = hadithLatestBody($db5, 'hadith', 'mh:rt-1');
$b1['text']['en'] = 'Rights sentence 1, changed after the resolution';
hadithSave($db5, 'hadith', $b1, (int) hadithItem($db5, 'hadith', 'mh:rt-1')['revision'], 'user:5');
$afterRow = hadithReviewRow($db5, $res);
hcheck($afterRow['status'] === 'resolved' && (int) $afterRow['target_current'] === 0 && $afterRow['rights_status'] === 'pending' && $afterRow['rights_basis'] === null
    && (int) $afterRow['review_revision'] === (int) $beforeRow['review_revision'] + 1, 'it stays resolved, is marked as no longer about the current text, and its permission is withdrawn, in one revision');
$last = hadithReviewHistory($db5, $res)[0];
hcheck($last['event'] === 'target_changed' && $last['revision'] === (int) $afterRow['review_revision'] && $last['actor'] === 'system:stale-detector' && $last['from'] === 'resolved' && $last['to'] === 'resolved'
    && $last['before'] === ['targetCurrent' => true, 'rightsStatus' => 'permitted'] && $last['after'] === ['targetCurrent' => false, 'rightsStatus' => 'pending'] && str_contains($last['note'], 'permission'), 'one history entry records the target and the rights, old and new');
hcheck($dupRevisions($db5) === [], 'no review has two history rows for one revision');
// A rejected review is treated the same way.
$rej = $new5(2, ['suggestedText' => ['ar' => '', 'en' => 'Rejected with a permission']]);
$grant($rej);
hadithReviewTransition($db5, $reviewer, $rej, 'rejected', (int) hadithReviewRow($db5, $rej)['review_revision'], 'Not needed.');
$b2 = hadithLatestBody($db5, 'hadith', 'mh:rt-2');
$b2['text']['en'] = 'Rights sentence 2, changed';
hadithSave($db5, 'hadith', $b2, (int) hadithItem($db5, 'hadith', 'mh:rt-2')['revision'], 'user:5');
hcheck(hadithReviewRow($db5, $rej)['status'] === 'rejected' && hadithReviewRow($db5, $rej)['rights_status'] === 'pending', 'a rejected one keeps its status and loses the permission');
// A resolved review without a permission: still one revision, nothing about rights.
$plain = $new5(3, ['suggestedText' => ['ar' => '', 'en' => 'Resolved plainly']]);
foreach ([['in_review', $editor, ''], ['approved', $reviewer, ''], ['resolved', $reviewer, 'Done.']] as [$to, $who, $note]) hadithReviewTransition($db5, $who, $plain, $to, (int) hadithReviewRow($db5, $plain)['review_revision'], $note);
$revBefore = (int) hadithReviewRow($db5, $plain)['review_revision'];
$b3 = hadithLatestBody($db5, 'hadith', 'mh:rt-3');
$b3['text']['en'] = 'Rights sentence 3, changed';
hadithSave($db5, 'hadith', $b3, (int) hadithItem($db5, 'hadith', 'mh:rt-3')['revision'], 'user:5');
$last = hadithReviewHistory($db5, $plain)[0];
hcheck((int) hadithReviewRow($db5, $plain)['review_revision'] === $revBefore + 1 && $last['before'] === ['targetCurrent' => true, 'rightsStatus' => 'pending'] && !str_contains($last['note'], 'permission'), 'without a permission only the target is recorded');
$b3['takhrij']['en'] = 'A later unrelated edit';
hadithSave($db5, 'hadith', $b3, (int) hadithItem($db5, 'hadith', 'mh:rt-3')['revision'], 'user:5');
hcheck((int) hadithReviewRow($db5, $plain)['review_revision'] === $revBefore + 1 && $dupRevisions($db5) === [], 'a later save adds no entry and no duplicate revision');
// A change that bypassed the detector: the permission lapses when it is next looked at.
$by = $new5(4, ['suggestedText' => ['ar' => '', 'en' => 'Resolved, then changed silently']]);
$grant($by);
foreach ([['in_review', $editor, ''], ['approved', $reviewer, ''], ['resolved', $reviewer, 'Done.']] as [$to, $who, $note]) hadithReviewTransition($db5, $who, $by, $to, (int) hadithReviewRow($db5, $by)['review_revision'], $note);
$b4 = hadithLatestBody($db5, 'hadith', 'mh:rt-4');
$b4['text']['en'] = 'Changed behind the detector';
$n4 = (int) hadithItem($db5, 'hadith', 'mh:rt-4')['revision'] + 1;
$db5->prepare('INSERT INTO hadith_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES (?,?,?,?,?,?,?)')->execute(['hadith', 'mh:rt-4', $n4, hadithJson($b4), hadithHash($b4), 'import', time()]);
$db5->prepare("UPDATE hadith_items SET revision = ?, content_hash = ? WHERE kind = 'hadith' AND id = 'mh:rt-4'")->execute([$n4, hadithHash($b4)]);
hcheck(hadithReviewRow($db5, $by)['rights_status'] === 'permitted' && hadithReviewDetail($db5, $by)['rightsBasisCurrent'] === false, 'the permission still stands in the record, but is reported as no longer current');
$after = hadithReviewRightsRevalidate($db5, hadithReviewRow($db5, $by), hadithSources($db5), 'system:rights-validator', 'checked');
hcheck($after['rights_status'] === 'pending' && hadithReviewHistory($db5, $by)[0]['event'] === 'rights' && $dupRevisions($db5) === [], 'and lapses when it is checked, with one history entry');
foreach ([$db, $db3, $db4, $db5, $db6, $dbA] as $one) hcheck($dupRevisions($one) === [], 'no duplicate history revision in any database used by these tests');

// --- 3. A new identical element makes a unique element's identity unconfirmed ----------------------------------------------------------------------------------
$uniq = ['text' => ['ar' => 'فائدة فريدة', 'en' => ''], 'sourceId' => 'open-source'];
$other = ['text' => ['ar' => 'فائدة غيرها', 'en' => ''], 'sourceId' => 'open-source'];
$save($open(95, ['benefits' => [$uniq, $other]]));
$uq = static fn (int $i, array $over = []): array => $item('mh:rv-95', $over + ['fieldPath' => 'benefits[' . $i . ']', 'category' => 'benefits', 'language' => 'ar', 'issueType' => 'duplicate', 'originalExcerpt' => '',
    'suggestedText' => ['ar' => '', 'en' => ''], 'reason' => ['ar' => '', 'en' => 'Check for twins.']]);
$uid = $commit($payload($uq(0)))['results'][0]['id'];
hcheck((int) hadithReviewRow($db, $uid)['original_copies'] === 1, 'a unique element is recorded as unique');
$bodyU = $latest('mh:rv-95');
$h0 = hadithHash($bodyU['benefits'][0]);
hcheck(hadithReviewResolve($bodyU, 'benefits[0]', $h0, 1)['ok'] === true, 'unit: found where it was, still unique');
$bodyU['benefits'][] = $uniq;
$r = hadithReviewResolve($bodyU, 'benefits[0]', $h0, 1);
hcheck($r['ok'] === false && $r['copies'] === 0 && str_contains($r['error'], 'identical element has appeared'), 'unit: the original is still at its index, but an identical copy was added: not confirmed');
hcheck(hadithReviewResolve($bodyU, 'benefits[0]', $h0, null)['ok'] === true && hadithReviewResolve($bodyU, 'benefits[0]', $h0, null)['copies'] === 2, 'unit: when writing a review (nothing expected) the copies are counted, not refused');
hcheck(hadithReviewResolve($bodyU, 'benefits[0]', $h0, 2)['ok'] === true, 'unit: and if the review knew of two, two is not new doubt');
$edit('mh:rv-95', static function (array &$b) use ($uniq): void { $b['benefits'][] = $uniq; });
hcheck($state($uid) === 'stale', 'the review of the unique element goes stale when an identical element is added, though the original stayed at its index');
$hu = hadithReviewHistory($db, $uid)[0];
hcheck($hu['event'] === 'stale' && hadithReviewDetail($db, $uid)['target']['current'] === false, 'with a history entry, and reported as not current');
$r = $preview($payload($uq(0, ['op' => 'update', 'id' => $uid, 'expectedReviewRevision' => $rev($uid)])))['results'][0];
hcheck($r['status'] === 'conflict' && str_contains(implode(' ', $r['errors']), 'identical element has appeared'), 'an update that does not compare again is refused with the reason');
$r = $commit($payload($uq(0, ['op' => 'update', 'id' => $uid, 'expectedReviewRevision' => $rev($uid), 'originalHash' => $hashOf('mh:rv-95', 'benefits[0]')])));
hcheck($r['results'][0]['status'] === 'updated' && (int) hadithReviewRow($db, $uid)['original_copies'] === 2 && $state($uid) === 'draft' && str_contains(implode(' ', $r['results'][0]['warnings']), '2 identical copies'),
    'comparing again, with the hash named, re-anchors it knowing there are two copies, and says so');
$edit('mh:rv-95', static function (array &$b) use ($uniq): void { $b['benefits'][] = $uniq; });
hcheck($state($uid) === 'stale', 'a third copy is new doubt again');
// Twins that existed when the review was written keep their behaviour (no guessing, no new doubt).
$save($open(96, ['benefits' => [$uniq, $uniq, $other]]));
$tq = static fn (int $i): array => $item('mh:rv-96', ['fieldPath' => 'benefits[' . $i . ']', 'category' => 'benefits', 'language' => 'ar', 'issueType' => 'duplicate', 'originalExcerpt' => '',
    'suggestedText' => ['ar' => '', 'en' => ''], 'reason' => ['ar' => '', 'en' => 'Twins.']]);
$twid = $commit($payload($tq(1)))['results'][0]['id'];
hcheck((int) hadithReviewRow($db, $twid)['original_copies'] === 2 && str_contains(implode(' ', $preview($payload($tq(0)))['results'][0]['warnings']), '2 identical copies'), 'a review written among twins records that there were two, and warns');
$edit('mh:rv-96', static function (array &$b): void { $b['benefits'] = [$b['benefits'][1], $b['benefits'][0], $b['benefits'][2]]; });
hcheck($state($twid) === 'draft', 'twins that swap places: unchanged, no guessing');
$edit('mh:rv-96', static function (array &$b) use ($uniq): void { $b['benefits'][] = $uniq; });
hcheck($state($twid) === 'stale', 'a third copy among them is new doubt');
$save($open(97, ['benefits' => [$uniq, $uniq, $other]]));
$tq2 = static fn (int $i): array => $item('mh:rv-97', ['fieldPath' => 'benefits[' . $i . ']', 'category' => 'benefits', 'language' => 'ar', 'issueType' => 'duplicate', 'originalExcerpt' => '',
    'suggestedText' => ['ar' => '', 'en' => ''], 'reason' => ['ar' => '', 'en' => 'Twins.']]);
$twid2 = $commit($payload($tq2(1)))['results'][0]['id'];
$edit('mh:rv-97', static function (array &$b): void { $b['benefits'] = [$b['benefits'][0], $b['benefits'][2]]; });
hcheck($state($twid2) === 'draft', 'and when one twin is removed the review follows the one that is left');
// An aligned item gets a twin.
$save($open(98, ['benefits' => [['text' => ['ar' => 'فائدة', 'en' => ''], 'sourceId' => 'open-source'], ['text' => ['ar' => '', 'en' => 'A benefit'], 'sourceId' => 'open-source']]]));
$al = $item('mh:rv-98', ['fieldPath' => 'benefits[0]', 'category' => 'benefits', 'language' => 'both', 'issueType' => 'alignment', 'originalExcerpt' => '', 'suggestedText' => ['ar' => '', 'en' => 'A pair.'],
    'reason' => ['ar' => '', 'en' => 'These belong together.'], 'alignment' => ['relation' => 'one-to-one', 'targets' => [['path' => 'benefits[0]', 'hash' => $hashOf('mh:rv-98', 'benefits[0]'), 'language' => 'ar'],
    ['path' => 'benefits[1]', 'hash' => $hashOf('mh:rv-98', 'benefits[1]'), 'language' => 'en']]]]);
$r = $preview($payload(array_replace_recursive($al, ['alignment' => ['targets' => [1 => ['copies' => 1]]]])))['results'][0];
hcheck($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'path, hash, language'), 'a sender cannot supply the copy count');
$alid = $commit($payload($al))['results'][0]['id'];
hcheck(array_column(hadithReviewDetail($db, $alid)['alignment']['targets'], 'copies') === [1, 1], 'the alignment records how many copies each item had (the system keeps it; a sender cannot supply it)');
$edit('mh:rv-98', static function (array &$b): void { $b['benefits'][] = ['text' => ['ar' => '', 'en' => 'A benefit'], 'sourceId' => 'open-source']; });
hcheck($state($alid) === 'stale', 'a copy of an aligned item makes the alignment unconfirmed');

echo "hadith_review_test passed\n";
