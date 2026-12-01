<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * How an import is merged into hadiths that already exist: links to books and chapters are merged by identity,
 * documented data is never blanked or silently replaced, conflicts are shown in the preview, and removing a
 * link needs a human. Synthetic placeholder text only.
 */

$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
hadithSave($db, 'source', hsource('open-source', 'allowed', 'allowed'), 0, 'user:1');
hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);
hpublish($db, 'topic', ['id' => 'topic-2', 'title' => ['ar' => 'موضوع ثان', 'en' => 'Topic 2'], 'sortOrder' => 2]);
foreach (['one', 'two'] as $i => $book) {
    hpublish($db, 'book', hbook('book-' . $book, ['sortOrder' => $i + 1]));
    foreach (['a', 'b'] as $j => $c) {
        hpublish($db, 'chapter', ['id' => 'book-' . $book . '-ch-' . $c, 'bookId' => 'book-' . $book, 'title' => ['ar' => 'باب ' . $c, 'en' => ''], 'sortOrder' => $j + 1]);
    }
}
$reviewer = huser();
$entry = static fn (string $book, string $chapter, string $number, int $order, string $text = ''): array => ['bookId' => 'book-' . $book,
    'chapterId' => 'book-' . $book . '-ch-' . $chapter, 'number' => $number, 'order' => $order, 'edition' => 'ed1', 'text' => ['ar' => $text, 'en' => '']];
$rec = static fn (array $entries, array $extra = []): array => hhadith('hadeethenc:900', $extra + ['legacyId' => '900', 'entries' => $entries]);
$run = static function (array $record, string $op = 'upsert', array $options = [], ?int $rev = null, array $remove = []) use ($db): array {
    $item = ['kind' => 'hadith', 'operation' => $op, 'record' => $record] + ($rev === null ? [] : ['expectedRevision' => $rev])
        + ($remove === [] ? [] : ['removeEntries' => $remove]);
    $payload = ['schemaVersion' => 1, 'items' => [$item]];
    $preview = hadithImportRun($db, $payload, 'user:1', null, $options);
    if ($preview['confirmation'] === null) return $preview;
    return hadithImportRun($db, $payload, 'user:1', $preview['confirmation'], $options) + ['preview' => $preview];
};
$latest = static fn (): array => hadithLatestBody($db, 'hadith', 'hadeethenc:900');
$keys = static fn (): array => array_map(fn (array $e): string => substr($e['bookId'], 5) . '-' . $e['chapterId'][-1] . '-' . $e['number'], $latest()['entries']);

// --- The same hadith repeated in two chapters of one book, imported in separate batches ---------------------------
$r = $run($rec([$entry('one', 'a', '10', 10, 'نص الرواية الأولى')]));
hcheck($r['summary']['created'] === 1, 'first batch creates the hadith');
$r = $run($rec([$entry('one', 'b', '55', 55, 'نص الرواية الثانية')]));
hcheck($r['summary']['updated'] === 1 && $keys() === ['one-a-10', 'one-b-55'], 'a second batch adds the second appearance: ' . implode(',', $keys()));
hcheck($latest()['entries'][0]['text']['ar'] === 'نص الرواية الأولى' && $latest()['entries'][1]['text']['ar'] === 'نص الرواية الثانية', 'each appearance keeps its own wording');
$r = $run($rec([$entry('two', 'a', '3', 3)]));
hcheck($keys() === ['one-a-10', 'one-b-55', 'two-a-3'], 'another book adds its link without touching the book already there');
// Same identity: updated in place, order kept, neighbours kept.
$r = $run($rec([$entry('one', 'b', '10', 10, 'نص الرواية الأولى')]));
hcheck($r['errors'] === 0, 'moving an appearance to another chapter is one update: ' . json_encode($r['results'][0]['errors'] ?? []));
hcheck($keys() === ['one-b-10', 'one-b-55', 'two-a-3'], 'matching identity updates in place; others stay: ' . implode(',', $keys()));
$before = (int) hadithItem($db, 'hadith', 'hadeethenc:900')['revision'];
$r = $run($rec([$entry('one', 'b', '10', 10, 'نص الرواية الأولى'), $entry('one', 'b', '55', 55, 'نص الرواية الثانية')]));
hcheck($r['summary']['unchanged'] === 1 && (int) hadithItem($db, 'hadith', 'hadeethenc:900')['revision'] === $before, 'repeating an import saves nothing');
$r = $run($rec([$entry('one', 'a', '55', 56)]), 'upsert');
hcheck($r['errors'] === 0 && $keys() === ['one-b-10', 'one-a-55', 'two-a-3'], 'a changed chapter of an existing number is an update: ' . implode(',', $keys()));
// Numbering: a number in a book belongs to one hadith.
$clash = hhadith('mh:other', ['entries' => [$entry('two', 'a', '3', 3)], 'text' => ['ar' => 'نص آخر', 'en' => '']]);
$r = hadithImportRun($db, ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'record' => $clash]]], 'user:1');
hcheck($r['errors'] === 1 && str_contains($r['results'][0]['errors'][0], 'already belongs to'), 'a used number is a conflict');

// --- Links are removed only by an explicit, authorised request ------------------------------------------------------
$rev = (int) hadithItem($db, 'hadith', 'hadeethenc:900')['revision'];
$gone = [['bookId' => 'book-two', 'edition' => 'ed1', 'number' => '3']];
$r = hadithImportRun($db, ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => $rev,
    'record' => $rec([$entry('one', 'b', '10', 10)]), 'removeEntries' => $gone]]], 'user:1');
hcheck($r['errors'] === 1 && str_contains($r['results'][0]['errors'][0], 'owner or reviewer'), 'a channel without authority cannot remove a link');
hreject(fn () => hadithImportItems(['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'record' => $rec([$entry('one', 'a', '1', 1)]), 'removeEntries' => $gone]]]), 'removeEntries');
hcheck($keys() === ['one-b-10', 'one-a-55', 'two-a-3'], 'nothing was removed');
$r = $run($rec([$entry('one', 'b', '10', 10)]), 'update', ['allowRemovals' => true], $rev, $gone);
hcheck($r['errors'] === 0 && $keys() === ['one-b-10', 'one-a-55'], 'an authorised removal removes exactly that link: ' . implode(',', $keys()));
hcheck(str_contains(implode(' ', $r['preview']['results'][0]['warnings']), 'removes 1'), 'and the preview says so');

// --- Documented data is never blanked or silently replaced ----------------------------------------------------------
$documented = hhadith('hadeethenc:901', ['legacyId' => '901',
    'narrator' => ['id' => 'narrator:abu-hurayra', 'ar' => 'أبو هريرة', 'en' => 'Abu Hurayra'], 'isnad' => 'إسناد موثق',
    'explanation' => ['ar' => 'شرح موثق', 'en' => 'Documented explanation'], 'takhrij' => ['ar' => 'تخريج موثق', 'en' => 'Documented takhrij'],
    'editorNote' => ['ar' => 'ملاحظة محرر', 'en' => 'Editor note'],
    'gradings' => [['grade' => ['ar' => 'صحيح', 'en' => 'Authentic'], 'scholar' => ['ar' => 'عالم', 'en' => 'Scholar'], 'sourceId' => 'test-source']],
    'references' => [['book' => ['ar' => 'كتاب', 'en' => 'Book'], 'number' => '5']],
    'benefits' => [['text' => ['ar' => 'فائدة موثقة', 'en' => 'Documented benefit'], 'sourceId' => 'test-source']],
    'words' => [['word' => 'كلمة', 'meaning' => ['ar' => 'معنى موثق', 'en' => ''], 'sourceId' => 'test-source']],
    'topics' => ['topic-1'], 'entries' => [$entry('one', 'a', '20', 20)]]);
hadithSave($db, 'hadith', $documented, 0, 'user:1');
$body = hadithLatestBody($db, 'hadith', 'hadeethenc:901');
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'hadith', 'hadeethenc:901', $step, (int) hadithItem($db, 'hadith', 'hadeethenc:901')['revision']);
$published = hadithPublishedBody($db, 'hadith', 'hadeethenc:901');
$importHadith = static function (array $record, string $op = 'upsert') use ($db): array {
    $payload = ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => $op, 'record' => $record] + ($op === 'update' ? ['expectedRevision' => (int) hadithItem($db, 'hadith', 'hadeethenc:901')['revision']] : [])]];
    $preview = hadithImportRun($db, $payload, 'user:1');
    return $preview['confirmation'] === null ? $preview : hadithImportRun($db, $payload, 'user:1', $preview['confirmation']) + ['preview' => $preview];
};
// A second book sends the same hadith with every optional field empty.
$bare = hhadith('hadeethenc:901', ['legacyId' => '901', 'narrator' => ['id' => null, 'ar' => '', 'en' => ''], 'isnad' => '',
    'explanation' => ['ar' => '', 'en' => ''], 'takhrij' => ['ar' => '', 'en' => ''], 'editorNote' => ['ar' => '', 'en' => ''],
    'gradings' => [], 'references' => [], 'benefits' => [], 'words' => [], 'topics' => [], 'title' => ['ar' => '', 'en' => ''],
    'sources' => ['text' => 'test-source', 'translation' => null, 'explanation' => null], 'entries' => [$entry('two', 'b', '30', 30)]]);
$r = $importHadith($bare);
hcheck($r['errors'] === 0, 'an almost empty record is accepted: ' . json_encode($r['results'][0]['errors'] ?? []));
$now = hadithLatestBody($db, 'hadith', 'hadeethenc:901');
foreach (['narrator', 'isnad', 'explanation', 'takhrij', 'editorNote', 'gradings', 'references', 'benefits', 'words', 'topics', 'title'] as $field) {
    hcheck($now[$field] === $body[$field], 'documented ' . $field . ' is kept, not blanked');
}
hcheck(array_map(fn (array $e): string => $e['number'], $now['entries']) === ['20', '30'], 'and the new book is linked');
hcheck(hadithPublishedBody($db, 'hadith', 'hadeethenc:901') === $published, 'what users receive is unchanged until a new review');

// New data from the second book is added; conflicting data is kept and shown in the preview.
$richer = $documented;
$richer['entries'] = [$entry('two', 'b', '30', 30)];
$richer['gradings'] = [
    ['grade' => ['ar' => 'ضعيف', 'en' => 'Weak'], 'scholar' => ['ar' => 'عالم', 'en' => 'Scholar'], 'sourceId' => 'test-source'], // same scholar, different grade
    ['grade' => ['ar' => 'حسن', 'en' => 'Good'], 'scholar' => ['ar' => 'عالم آخر', 'en' => 'Another'], 'sourceId' => 'test-source'], // a new grading
];
$richer['references'][] = ['book' => ['ar' => 'كتاب آخر', 'en' => 'Other book'], 'number' => '9'];
$richer['benefits'][] = ['text' => ['ar' => 'فائدة من مصدر آخر', 'en' => ''], 'sourceId' => 'open-source']; // a source that allows additions
$richer['benefits'][] = ['text' => ['ar' => 'فائدة زائدة من مصدر محمي', 'en' => ''], 'sourceId' => 'test-source']; // a protected source
$richer['topics'] = ['topic-2'];
$richer['explanation'] = ['ar' => 'شرح مختلف', 'en' => 'Documented explanation']; // same source, not a newer version
$richer['editorNote'] = ['ar' => 'ملاحظة من الملف', 'en' => ''];
$r = $importHadith($richer);
hcheck($r['errors'] === 0, 'conflicts do not block: ' . json_encode($r['results'][0]['errors'] ?? []));
$conflicts = $r['preview']['results'][0]['conflicts'];
hcheck(count(array_filter($conflicts, fn (string $c): bool => str_starts_with($c, 'gradings'))) === 1, 'a different grade by the same scholar is shown as a conflict');
hcheck(count(array_filter($conflicts, fn (string $c): bool => str_starts_with($c, 'explanation.ar'))) === 1, 'a different explanation from the same source version is a conflict');
$now = hadithLatestBody($db, 'hadith', 'hadeethenc:901');
hcheck($now['gradings'][0]['grade']['ar'] === 'صحيح' && count($now['gradings']) === 2 && $now['gradings'][1]['grade']['ar'] === 'حسن', 'the stored grade stays and the new grading is added');
hcheck($now['explanation']['ar'] === 'شرح موثق', 'the stored explanation stays');
hcheck(count($now['references']) === 2 && $now['topics'] === ['topic-1', 'topic-2'], 'new references and topics are added');
hcheck(count($now['benefits']) === 2 && $now['benefits'][1]['sourceId'] === 'open-source', 'a benefit from a source that allows additions is added; one from a protected source is not');
hcheck(count(array_filter($conflicts, fn (string $c): bool => str_starts_with($c, 'benefits'))) === 1, 'and the preview says so');
hcheck($now['editorNote'] === $body['editorNote'], 'the editorial note is never touched by an import');
$again = $importHadith($richer);
hcheck($again['summary']['unchanged'] === 1, 'repeating that import changes nothing');

// --- Different wording under the same id is a different narration: blocked --------------------------------------------
$other = $documented;
$other['text'] = ['ar' => 'نص مغاير تماما', 'en' => $documented['text']['en']];
$other['entries'] = [$entry('two', 'b', '31', 31)];
$r = $importHadith($other);
hcheck($r['errors'] === 1 && str_contains($r['results'][0]['errors'][0], 'different narration'), 'a different wording under the same id is refused');
hcheck(hadithLatestBody($db, 'hadith', 'hadeethenc:901')['text']['ar'] === $body['text']['ar'], 'and the stored wording is unchanged');

// --- A different source for a part is a conflict, not a swap ------------------------------------------------------------
$swap = $documented;
$swap['sources'] = ['text' => 'test-source', 'translation' => 'open-source', 'explanation' => 'open-source'];
$swap['entries'] = [$entry('two', 'b', '30', 30)];
$r = $importHadith($swap);
hcheck($r['errors'] === 0 && count(array_filter($r['preview']['results'][0]['conflicts'], fn (string $c): bool => str_starts_with($c, 'sources.explanation'))) === 1, 'a different explanation source is reported');
hcheck(hadithLatestBody($db, 'hadith', 'hadeethenc:901')['sources']['explanation'] === 'test-source', 'the stored source stays');

// --- A newer version from the same source may restate its own wording --------------------------------------------------
$newer = $documented;
$newer['sourceVersion'] = '2.0.0';
$newer['explanation'] = ['ar' => 'شرح محدّث من المصدر', 'en' => ''];
$newer['entries'] = [$entry('two', 'b', '30', 30)];
$r = $importHadith($newer);
hcheck($r['errors'] === 0, 'a newer source version is accepted: ' . json_encode($r['results'][0]['errors'] ?? []));
$now = hadithLatestBody($db, 'hadith', 'hadeethenc:901');
hcheck($now['explanation']['ar'] === 'شرح محدّث من المصدر' && $now['explanation']['en'] === 'Documented explanation', 'the newer wording replaces the old, and a blank language is not blanked');
hcheck($now['sourceVersion'] === '2.0.0', 'the new source version is recorded');

// --- An explicit update may change a value, but still never blanks one -------------------------------------------------
$edit = $documented;
$edit['title'] = ['ar' => 'عنوان معدل', 'en' => ''];
$edit['entries'] = [$entry('two', 'b', '30', 30)];
$r = $importHadith($edit, 'update');
hcheck($r['errors'] === 0, 'explicit update: ' . json_encode($r['results'][0]['errors'] ?? []));
$now = hadithLatestBody($db, 'hadith', 'hadeethenc:901');
hcheck($now['title']['ar'] === 'عنوان معدل' && $now['title']['en'] === $body['title']['en'], 'an update changes a value and keeps the other language');

// --- Several sources: every value keeps the right attribution ---------------------------------------------------------
hadithSave($db, 'source', hsource('source-a', 'allowed', 'forbidden'), 0, 'user:1');
hadithSave($db, 'source', hsource('source-b', 'allowed', 'forbidden'), 0, 'user:1');
$multi = static fn (array $extra = []): array => hhadith('mh:multi-1', $extra + ['entries' => [$entry('one', 'a', '700', 700)],
    'sources' => ['text' => 'source-a', 'translation' => 'source-a', 'explanation' => 'source-a'], 'sourceVersion' => 'ar 1.8.0 · en 1.25.0',
    'explanation' => ['ar' => 'شرح المصدر أ', 'en' => ''], 'text' => ['ar' => 'نص متعدد المصادر', 'en' => 'Translation by A']]);
$importMulti = static function (array $record, string $op = 'upsert') use ($db): array {
    $item = ['kind' => 'hadith', 'operation' => $op, 'record' => $record];
    if ($op === 'update') $item['expectedRevision'] = (int) hadithItem($db, 'hadith', 'mh:multi-1')['revision'];
    $payload = ['schemaVersion' => 1, 'items' => [$item]];
    $preview = hadithImportRun($db, $payload, 'user:1');
    return $preview['confirmation'] === null ? $preview : hadithImportRun($db, $payload, 'user:1', $preview['confirmation']) + ['preview' => $preview];
};
$r = $importMulti($multi());
hcheck($r['summary']['created'] === 1, 'the multi-source hadith is created from source A');

// B offers the English explanation that A did not give. It is NOT added under A's name, and the preview says so.
$fromB = $multi(['sources' => ['text' => 'source-a', 'translation' => 'source-a', 'explanation' => 'source-b'], 'explanation' => ['ar' => '', 'en' => 'Explanation by B']]);
$r = $importMulti($fromB);
$stored = hadithLatestBody($db, 'hadith', 'mh:multi-1');
hcheck($stored['explanation']['en'] === '' && $stored['sources']['explanation'] === 'source-a', 'a value from source B is not mixed into an explanation attributed to source A');
hcheck(count(array_filter($r['preview']['results'][0]['conflicts'] ?? [], fn (string $c): bool => str_starts_with($c, 'explanation.en'))) === 1, 'and the import preview shows the conflict');

// A part that nothing wrote yet passes to the source that fills it, and its label follows.
$bare = $multi(['sources' => ['text' => 'source-a', 'translation' => 'source-a', 'explanation' => null], 'explanation' => ['ar' => '', 'en' => ''], 'entries' => [$entry('one', 'a', '701', 701)]]);
hadithSave($db, 'hadith', ['stableId' => 'mh:multi-2'] + hhadith('mh:multi-2', ['text' => ['ar' => 'نص ثان متعدد', 'en' => ''], 'explanation' => ['ar' => '', 'en' => ''],
    'sources' => ['text' => 'source-a', 'translation' => null, 'explanation' => null], 'entries' => [$entry('one', 'a', '702', 702)], 'gradings' => [], 'benefits' => [], 'words' => []]), 0, 'user:1');
$second = hhadith('mh:multi-2', ['text' => ['ar' => 'نص ثان متعدد', 'en' => 'Translation by B'], 'explanation' => ['ar' => 'شرح من ب', 'en' => ''],
    'sources' => ['text' => 'source-a', 'translation' => 'source-b', 'explanation' => 'source-b'], 'entries' => [$entry('one', 'a', '702', 702)], 'gradings' => [], 'benefits' => [], 'words' => []]);
$payload = ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'record' => $second]]];
$preview = hadithImportRun($db, $payload, 'user:1');
hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
$stored2 = hadithLatestBody($db, 'hadith', 'mh:multi-2');
hcheck($stored2['text']['en'] === 'Translation by B' && $stored2['sources']['translation'] === 'source-b' && $stored2['sources']['text'] === 'source-a', 'an empty translation filled by source B is attributed to B, the Arabic text stays A\'s');
hcheck($stored2['explanation']['ar'] === 'شرح من ب' && $stored2['sources']['explanation'] === 'source-b', 'and so is an explanation nobody had written');

// A different translation from another source is kept out (even through an explicit update, because source A forbids modification).
$otherTranslation = $multi(['sources' => ['text' => 'source-a', 'translation' => 'source-b', 'explanation' => 'source-a'], 'text' => ['ar' => 'نص متعدد المصادر', 'en' => 'Translation by B']]);
foreach (['upsert', 'update'] as $op) {
    $importMulti($otherTranslation, $op);
    $stored = hadithLatestBody($db, 'hadith', 'mh:multi-1');
    hcheck($stored['text']['en'] === 'Translation by A' && $stored['sources']['translation'] === 'source-a', 'protected data of source A is not replaced by source B (' . $op . ')');
}

// --- Source versions: only a provably newer one restates wording ----------------------------------------------------
$versions = static function (string $label, string $explanation) use ($multi, $importMulti, $db): array {
    $r = $importMulti($multi(['sourceVersion' => $label, 'explanation' => ['ar' => $explanation, 'en' => '']]));
    return [hadithLatestBody($db, 'hadith', 'mh:multi-1'), $r];
};
[$s1, ] = $versions('ar 1.7.0 · en 1.25.0', 'شرح من إصدار أقدم');
hcheck($s1['explanation']['ar'] === 'شرح المصدر أ' && $s1['sourceVersion'] === 'ar 1.8.0 · en 1.25.0', 'an older version never replaces stored wording or the recorded version');
[$s2, $r2] = $versions('snapshot-december', 'شرح من وسم لا يقارن');
hcheck($s2['explanation']['ar'] === 'شرح المصدر أ' && $s2['sourceVersion'] === 'ar 1.8.0 · en 1.25.0', 'a different label is not proof of a newer version');
hcheck(count(array_filter($r2['preview']['results'][0]['conflicts'] ?? [], fn (string $c): bool => str_starts_with($c, 'explanation.ar'))) === 1, 'and the difference is shown as a conflict');
[$s3, ] = $versions('ar 1.9.0 · en 1.25.0', 'شرح من إصدار أحدث');
hcheck($s3['explanation']['ar'] === 'شرح من إصدار أحدث' && $s3['sourceVersion'] === 'ar 1.9.0 · en 1.25.0', 'a provably newer version of the same source restates its wording');
[$s4, ] = $versions('ar 1.10.0 · en 1.2.0', 'شرح من إصدار مختلط الاتجاه');
hcheck($s4['explanation']['ar'] === 'شرح من إصدار أحدث', 'versions that move in opposite directions are not comparable, so nothing is restated');
hcheck(hadithVersionOrder('1.9.0', '1.10.0') === 'newer' && hadithVersionOrder('2026-12-01', '2026-11-30') === 'older' && hadithVersionOrder('a', 'b') === 'unknown' && hadithVersionOrder('1.0', '1.0') === 'same', 'version order is numeric, not alphabetical');

// --- The wording of one edition's appearance is protected ---------------------------------------------------------------
$edText = static fn (string $text): array => $multi(['sourceVersion' => 'ar 1.9.0 · en 1.25.0', 'explanation' => ['ar' => 'شرح من إصدار أحدث', 'en' => ''],
    'entries' => [['bookId' => 'book-one', 'chapterId' => 'book-one-ch-a', 'number' => '700', 'order' => 700, 'edition' => 'ed1', 'text' => ['ar' => $text, 'en' => '']]]]);
$importMulti($edText('صيغة هذه الطبعة'));
$r = $importMulti($edText('صيغة أخرى للطبعة نفسها'));
$stored = hadithLatestBody($db, 'hadith', 'mh:multi-1');
hcheck($stored['entries'][0]['text']['ar'] === 'صيغة هذه الطبعة', 'a different wording of the same edition\'s appearance is not accepted by an import');
hcheck(count(array_filter($r['preview']['results'][0]['conflicts'] ?? [], fn (string $c): bool => str_starts_with($c, 'entries 700'))) === 1, 'and the preview shows it');
$importMulti($edText('صيغة أخرى للطبعة نفسها'), 'update');
hcheck(hadithLatestBody($db, 'hadith', 'mh:multi-1')['entries'][0]['text']['ar'] === 'صيغة أخرى للطبعة نفسها', 'a person\'s explicit update may change it');

// --- Final integrity: a part is judged by ITS OWN source; versions belong to the text source -----------------------------------
hadithSave($db, 'source', hsource('source-c', 'allowed', 'allowed'), 0, 'user:1');      // allows changes: it supplies a translation
$rev3 = static fn (string $id): int => (int) hadithItem($db, 'hadith', $id)['revision'];
$mk = static fn (string $version, string $translation, string $translationSource, string $explanation = 'شرح أ') => hhadith('mh:multi-3', [
    'entries' => [$entry('one', 'a', '800', 800)], 'sourceVersion' => $version,
    'sources' => ['text' => 'source-a', 'translation' => $translationSource, 'explanation' => 'source-a'],
    'text' => ['ar' => 'نص الاختبار النهائي', 'en' => $translation], 'explanation' => ['ar' => $explanation, 'en' => '']]);
$imp3 = static function (array $record, string $op = 'upsert') use ($db, $rev3): array {
    $item = ['kind' => 'hadith', 'operation' => $op, 'record' => $record] + ($op === 'update' ? ['expectedRevision' => $rev3('mh:multi-3')] : []);
    $payload = ['schemaVersion' => 1, 'items' => [$item]];
    $preview = hadithImportRun($db, $payload, 'user:1');
    return $preview['confirmation'] === null ? $preview : hadithImportRun($db, $payload, 'user:1', $preview['confirmation']) + ['preview' => $preview];
};
$now3 = static fn (): array => hadithLatestBody($db, 'hadith', 'mh:multi-3');
$imp3($mk('ar 1.8.0', 'Translation by C', 'source-c'));
hcheck($now3()['text']['en'] === 'Translation by C' && $now3()['sources']['translation'] === 'source-c', 'the translation is created from its own source');

// A newer version of the TEXT source (A) does not let A's import replace the translation that source C wrote.
$imp3($mk('ar 1.9.0', 'Translation by A', 'source-a'));
hcheck($now3()['text']['en'] === 'Translation by C' && $now3()['sources']['translation'] === 'source-c', 'a newer text version never replaces a translation from another source');
hcheck($now3()['sourceVersion'] === 'ar 1.9.0', 'while the text source\'s own version is recorded');

// The translation's own source (C, which allows changes) may restate it, whatever the text version label says.
$r = $imp3($mk('ar 1.9.0', 'Translation by C, revised', 'source-c'));
hcheck($now3()['text']['en'] === 'Translation by C, revised', 'the translation\'s own source restates its translation');

// An OLDER text version never replaces newer data, even though source C allows modification and the part is C's.
$imp3($mk('ar 1.2.0', 'Translation by C, from an old file', 'source-c', 'شرح قديم'));
hcheck($now3()['explanation']['ar'] === 'شرح أ' && $now3()['sourceVersion'] === 'ar 1.9.0', 'an older version does not replace the newer explanation or lower the recorded version');
$r = $imp3($mk('ar 1.2.0', 'Translation by C, from an old file', 'source-c', 'شرح قديم'));
hcheck(count(array_filter($r['preview']['results'][0]['conflicts'] ?? [], fn (string $c): bool => str_starts_with($c, 'explanation.ar'))) === 1, 'and the preview shows the difference as a conflict');

// A download date is not a scientific edition: a later snapshot proves nothing.
hadithSave($db, 'source', hsource('source-s', 'allowed', 'forbidden'), 0, 'user:1');
$snap = static fn (string $label, string $explanation) => hhadith('mh:multi-4', ['entries' => [$entry('one', 'a', '810', 810)], 'sourceVersion' => $label,
    'sources' => ['text' => 'source-s', 'translation' => 'source-s', 'explanation' => 'source-s'], 'text' => ['ar' => 'نص لقطة', 'en' => 'Snapshot text'],
    'explanation' => ['ar' => $explanation, 'en' => '']]);
$run4 = static function (array $record) use ($db): void {
    $payload = ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record]]];
    $preview = hadithImportRun($db, $payload, 'user:1');
    if ($preview['confirmation'] !== null) hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
};
$run4($snap('API snapshot 2026-12-01; 100 records', 'شرح اللقطة الأولى'));
$run4($snap('API snapshot 2027-01-15; 100 records', 'شرح اللقطة الثانية'));
hcheck(hadithLatestBody($db, 'hadith', 'mh:multi-4')['explanation']['ar'] === 'شرح اللقطة الأولى', 'a later download date is not proof of a newer edition');
hcheck(hadithVersionOrder('API snapshot 2026-12-01', 'API snapshot 2027-01-15') === 'unknown' && hadithVersionOrder('ar 1.8.0', 'ar 1.9.0') === 'newer', 'snapshot labels are incomparable, release numbers are not');

// An explicit update by a person may change a value of the part's own source, but never take a part over from another source.
$imp3($mk('ar 1.9.0', 'Translation by C, edited by a person', 'source-c'), 'update');
hcheck($now3()['text']['en'] === 'Translation by C, edited by a person', 'an explicit update changes the translation of its own source');
$imp3($mk('ar 1.9.0', 'Translation by A over C', 'source-a'), 'update');
hcheck($now3()['text']['en'] === 'Translation by C, edited by a person' && $now3()['sources']['translation'] === 'source-c', 'even an explicit update does not hand C\'s translation to source A');

echo "hadith_merge_test passed\n";
