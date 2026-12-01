<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * Protected wording (a source that forbids modification) is judged FIELD BY FIELD: a field that is still empty may be completed with
 * documented data (a narrator, an isnad, an English line, an explanation line) while the Arabic text stays untouched, but a value that
 * exists is never changed or blanked. Checked at the storage rule, through the importer and through the MCP connector.
 */
$locked = ['locked-src' => ['id' => 'locked-src', 'modification' => 'forbidden', 'redistribution' => 'allowed'], 'open-src' => ['id' => 'open-src', 'modification' => 'allowed', 'redistribution' => 'allowed']];
$base = static fn (array $over = []): array => $over + [
    'text' => ['ar' => 'نص أصلي محمي', 'en' => ''], 'intro' => ['ar' => '', 'en' => ''], 'narrator' => ['id' => null, 'ar' => '', 'en' => ''], 'isnad' => '',
    'explanation' => ['ar' => '', 'en' => ''], 'sources' => ['text' => 'locked-src', 'translation' => 'locked-src', 'explanation' => 'locked-src'],
    'benefits' => [], 'words' => []];
$errors = static fn (array $old, array $new) => hadithProtectedChanges($old, $new, $locked, false);

// --- The storage rule ---------------------------------------------------------------------------------------------------------
$old = $base();
foreach ([
    'a narrator in Arabic' => ['narrator' => ['id' => null, 'ar' => 'أبو هريرة', 'en' => '']],
    'a narrator in English' => ['narrator' => ['id' => null, 'ar' => '', 'en' => 'Abu Hurayra']],
    'a narrator id' => ['narrator' => ['id' => 'narrator:abu-hurayra', 'ar' => '', 'en' => '']],
    'all three narrator fields' => ['narrator' => ['id' => 'narrator:abu-hurayra', 'ar' => 'أبو هريرة', 'en' => 'Abu Hurayra']],
    'an isnad' => ['isnad' => 'حدثنا فلان عن فلان'],
    'an English translation' => ['text' => ['ar' => 'نص أصلي محمي', 'en' => 'Protected text']],
    'an explanation' => ['explanation' => ['ar' => 'شرح موثق', 'en' => '']],
    'an introduction' => ['intro' => ['ar' => 'مقدمة', 'en' => '']],
] as $what => $change) {
    hcheck($errors($old, $change + $old) === [], "completing an empty field is allowed: $what");
}
// One field at a time, even when its neighbours are filled.
$full = $base(['narrator' => ['id' => null, 'ar' => 'أبو هريرة', 'en' => ''], 'explanation' => ['ar' => 'شرح', 'en' => ''], 'text' => ['ar' => 'نص أصلي محمي', 'en' => 'Protected text']]);
hcheck($errors($full, ['narrator' => ['id' => null, 'ar' => 'أبو هريرة', 'en' => 'Abu Hurayra']] + $full) === [], 'the English narrator may be added next to an existing Arabic one');
hcheck($errors($full, ['explanation' => ['ar' => 'شرح', 'en' => 'Explanation']] + $full) === [], 'the English explanation may be added next to an existing Arabic one');
hcheck($errors($full, ['narrator' => ['id' => 'narrator:abu-hurayra', 'ar' => 'أبو هريرة', 'en' => '']] + $full) === [], 'a narrator id may be added next to the stored name');
hcheck($errors($full, ['isnad' => 'إسناد جديد'] + $full) === [], 'an isnad may be added to a record that has its text and narrator');

foreach ([
    'the Arabic text' => ['text' => ['ar' => 'نص مختلف', 'en' => 'Protected text']],
    'the Arabic text, blanked' => ['text' => ['ar' => '', 'en' => 'Protected text']],
    'the translation' => ['text' => ['ar' => 'نص أصلي محمي', 'en' => 'Another translation']],
    'the translation, blanked' => ['text' => ['ar' => 'نص أصلي محمي', 'en' => '']],
    'a stored narrator' => ['narrator' => ['id' => null, 'ar' => 'راو آخر', 'en' => '']],
    'a stored narrator, blanked' => ['narrator' => ['id' => null, 'ar' => '', 'en' => '']],
    'a stored explanation' => ['explanation' => ['ar' => 'شرح مختلف', 'en' => '']],
] as $what => $change) {
    $e = $errors($full, $change + $full);
    hcheck(count($e) >= 1 && str_contains($e[0], 'forbids modification'), "still refused: changing $what");
}
$withIsnad = $base(['isnad' => 'إسناد موثق']);
hcheck($errors($withIsnad, ['isnad' => 'إسناد آخر'] + $withIsnad) !== [], 'still refused: changing a stored isnad');
hcheck($errors($withIsnad, ['isnad' => ''] + $withIsnad) !== [], 'still refused: blanking a stored isnad');
hcheck(hadithProtectedChanges($full, ['text' => ['ar' => 'نص مختلف', 'en' => 'Protected text']] + $full, $locked, true) === [], 'a newer version of the same source still replaces its own wording');
$open = ['sources' => ['text' => 'open-src', 'translation' => 'open-src', 'explanation' => 'open-src']];
hcheck(hadithProtectedChanges($open + $full, ['text' => ['ar' => 'تعديل', 'en' => 'Protected text']] + $open + $full, $locked, false) === [], 'a source that allows modification is not protected');
// A mixed record: the text is protected, the translation belongs to a source that allows changes.
$mixed = ['sources' => ['text' => 'locked-src', 'translation' => 'open-src', 'explanation' => 'open-src']] + $full;
hcheck(hadithProtectedChanges($mixed, ['text' => ['ar' => 'نص أصلي محمي', 'en' => 'Edited translation']] + $mixed, $locked, false) === [], 'the translation of an open source may change while the protected text stays');
hcheck(hadithProtectedChanges($mixed, ['text' => ['ar' => 'نص مختلف', 'en' => 'Protected text']] + $mixed, $locked, false) !== [], 'and the protected text still may not');


// --- Whitespace is wording: spaces and line breaks at the start or end of protected text count as changes -------------------------------
$spaced = $base(['text' => ['ar' => 'نص أصلي محمي', 'en' => 'Protected text'], 'narrator' => ['id' => null, 'ar' => 'أبو هريرة', 'en' => 'Abu Hurayra'], 'isnad' => 'إسناد موثق',
    'explanation' => ['ar' => 'شرح موثق', 'en' => 'Explanation'], 'intro' => ['ar' => 'مقدمة', 'en' => 'Introduction']]);
foreach (["  ", "\n", " \n", "\t", "\r\n"] as $space) {
    foreach (['text.ar' => ['text', 'ar'], 'text.en' => ['text', 'en'], 'narrator.ar' => ['narrator', 'ar'], 'narrator.en' => ['narrator', 'en'],
              'explanation.ar' => ['explanation', 'ar'], 'explanation.en' => ['explanation', 'en'], 'intro.ar' => ['intro', 'ar'], 'intro.en' => ['intro', 'en']] as $label => [$group, $key]) {
        foreach ([$space . $spaced[$group][$key], $spaced[$group][$key] . $space] as $changed) {
            $new = $spaced;
            $new[$group][$key] = $changed;
            $e = $errors($spaced, $new);
            hcheck(count($e) >= 1 && str_contains($e[0], 'forbids modification'), "refused: whitespace added to $label (" . json_encode($space) . ')');
        }
    }
    foreach ([$space . $spaced['isnad'], $spaced['isnad'] . $space] as $changed) {
        hcheck($errors($spaced, ['isnad' => $changed] + $spaced) !== [], 'refused: whitespace added to the isnad (' . json_encode($space) . ')');
    }
    // Removing whitespace that was part of the stored value is a change too.
    $stored = $spaced;
    $stored['text']['ar'] = $space . 'نص أصلي محمي' . $space;
    hcheck($errors($stored, ['text' => ['ar' => 'نص أصلي محمي', 'en' => 'Protected text']] + $stored) !== [], 'refused: whitespace removed from the Arabic text (' . json_encode($space) . ')');
    $stored = ['isnad' => $space . 'إسناد موثق' . $space] + $spaced;
    hcheck($errors($stored, ['isnad' => 'إسناد موثق'] + $stored) !== [], 'refused: whitespace removed from the isnad');
}
hcheck($errors($spaced, $spaced) === [], 'an identical record changes nothing');
// A field holding nothing but whitespace counts as empty and may be completed; the text beside it stays untouched.
$blanks = $base(['narrator' => ['id' => null, 'ar' => '  ', 'en' => "\n"], 'isnad' => " \n ", 'explanation' => ['ar' => "\t", 'en' => '']]);
hcheck($errors($blanks, ['narrator' => ['id' => null, 'ar' => 'أبو هريرة', 'en' => 'Abu Hurayra'], 'isnad' => 'إسناد موثق', 'explanation' => ['ar' => 'شرح موثق', 'en' => '']] + $blanks) === [],
    'a field with only whitespace may be completed with the narrator, the isnad and the explanation');
hcheck($errors($blanks, ['text' => ['ar' => "نص أصلي محمي\n", 'en' => '']] + $blanks) !== [], 'while a trailing line break on the Arabic text is still a change');
// The old text stays exactly as stored even when the narrator is completed in the same save.
hcheck($errors($base(), ['narrator' => ['id' => null, 'ar' => 'أبو هريرة', 'en' => ''], 'text' => ['ar' => ' نص أصلي محمي', 'en' => '']] + $base()) !== [],
    'completing the narrator does not allow a space to slip into the text in the same save');

// --- Through the importer and the MCP connector -------------------------------------------------------------------------------
$db = hdb();
hadithSave($db, 'source', hsource('locked-src', 'allowed', 'forbidden'), 0, 'owner:dashboard');
$entry = ['bookId' => 'book-p', 'chapterId' => null, 'number' => '1', 'order' => 1, 'edition' => ''];
$record = static fn (array $over = []): array => $over + hhadith('mh:protected-1', ['sources' => ['text' => 'locked-src', 'translation' => 'locked-src', 'explanation' => null],
    'text' => ['ar' => 'نص أصلي محمي من الاستيراد', 'en' => 'Protected translation'], 'narrator' => ['id' => null, 'ar' => '', 'en' => ''], 'isnad' => '',
    'explanation' => ['ar' => '', 'en' => ''], 'benefits' => [], 'words' => [], 'gradings' => [], 'entries' => [$entry]]);
$key = ['id' => 7];
$call = static fn (string $tool, array $args = []): array => hadithAgentCall($db, $key, $tool, $args);
$viaMcp = static function (array $item) use ($call): array {
    $payload = ['schemaVersion' => 1, 'items' => [$item]];
    $preview = $call('hadith_preview_import', ['payload' => $payload]);
    if ($preview['confirmation'] === null) return $preview;
    return $call('hadith_commit_import', ['payload' => $payload, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true]) + ['preview' => $preview];
};
hcheck($viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record()])['summary']['created'] === 1, 'the protected record is created (through MCP)');

// References alone, as before.
$r = $viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record(['references' => [['book' => ['ar' => 'مرجع', 'en' => 'Ref'], 'number' => '5']]])]);
hcheck($r['summary']['updated'] === 1, 'adding references still works');

// ChatGPT's case: the narrator (and isnad) added to the empty fields, the text exactly as imported.
$r = $viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record(['narrator' => ['id' => 'narrator:abu-hurayra', 'ar' => 'أبو هريرة', 'en' => 'Abu Hurayra'], 'isnad' => 'عن أبي هريرة رضي الله عنه',
    'references' => [['book' => ['ar' => 'مرجع', 'en' => 'Ref'], 'number' => '5']]])]);
hcheck(($r['summary']['error'] ?? 1) === 0 && ($r['summary']['updated'] ?? 0) === 1, 'the narrator is accepted: ' . json_encode($r['results'][0]['errors'] ?? []));
$stored = hadithLatestBody($db, 'hadith', 'mh:protected-1');
hcheck($stored['narrator']['ar'] === 'أبو هريرة' && $stored['narrator']['id'] === 'narrator:abu-hurayra' && $stored['isnad'] === 'عن أبي هريرة رضي الله عنه', 'the narrator and isnad were completed');
hcheck($stored['text']['ar'] === 'نص أصلي محمي من الاستيراد' && $stored['text']['en'] === 'Protected translation', 'while the text and the translation are exactly as imported');
hcheck($stored['sources']['text'] === 'locked-src', 'and the source of the text is unchanged');
hcheck(hadithItem($db, 'hadith', 'mh:protected-1')['status'] === 'draft', 'the result is a draft');

// The English explanation line and an introduction are completed one by one.
$r = $viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record(['narrator' => $stored['narrator'], 'isnad' => $stored['isnad'], 'references' => $stored['references'],
    'sources' => ['text' => 'locked-src', 'translation' => 'locked-src', 'explanation' => 'locked-src'], 'explanation' => ['ar' => 'شرح موثق', 'en' => '']])]);
hcheck(($r['summary']['error'] ?? 0) === 0 && hadithLatestBody($db, 'hadith', 'mh:protected-1')['explanation']['ar'] === 'شرح موثق', 'an explanation is completed');

// What stays forbidden, through the same door.
$wrongText = $viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record(['text' => ['ar' => 'نص آخر تمامًا', 'en' => 'Protected translation']])]);
hcheck(($wrongText['summary']['error'] ?? 0) === 1 && str_contains($wrongText['results'][0]['errors'][0], 'different narration'), 'a different Arabic text is refused');
$otherNarrator = $viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record(['narrator' => ['id' => 'narrator:other', 'ar' => 'راو آخر', 'en' => 'Another'], 'isnad' => 'إسناد آخر'])]);
$stored2 = hadithLatestBody($db, 'hadith', 'mh:protected-1');
hcheck($stored2['narrator']['ar'] === 'أبو هريرة' && $stored2['isnad'] === 'عن أبي هريرة رضي الله عنه', 'a different narrator or isnad does not replace the stored ones');
hcheck(count($otherNarrator['results'][0]['conflicts'] ?? []) >= 1, 'and the preview shows the conflict');
$revision = (int) hadithItem($db, 'hadith', 'mh:protected-1')['revision'];
$explicit = $viaMcp(['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => $revision, 'record' => $record(['narrator' => ['id' => 'narrator:other', 'ar' => 'راو آخر', 'en' => 'Another'], 'isnad' => $stored['isnad'],
    'references' => $stored['references']])]);
$stored3 = hadithLatestBody($db, 'hadith', 'mh:protected-1');
hcheck($stored3['narrator']['ar'] === 'أبو هريرة' || ($explicit['summary']['error'] ?? 0) === 1, 'even an explicit update through MCP does not replace a protected narrator');
hcheck($stored3['text']['ar'] === 'نص أصلي محمي من الاستيراد', 'the Arabic text is still exactly as imported');

// Whitespace through the same door: a trailing line break on the text is a different wording, a padded narrator does not replace the stored one.
$padded = $viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record(['text' => ['ar' => "نص أصلي محمي من الاستيراد\n", 'en' => 'Protected translation']])]);
hcheck(($padded['summary']['error'] ?? 0) === 1, 'a trailing line break on the Arabic text is refused through MCP');
$paddedNarrator = $viaMcp(['kind' => 'hadith', 'operation' => 'upsert', 'record' => $record(['narrator' => ['id' => 'narrator:abu-hurayra', 'ar' => 'أبو هريرة ', 'en' => 'Abu Hurayra'], 'isnad' => $stored['isnad'], 'references' => $stored['references'],
    'sources' => ['text' => 'locked-src', 'translation' => 'locked-src', 'explanation' => 'locked-src'], 'explanation' => ['ar' => 'شرح موثق', 'en' => '']])]);
hcheck(hadithLatestBody($db, 'hadith', 'mh:protected-1')['narrator']['ar'] === 'أبو هريرة', 'a narrator padded with a space does not replace the stored one');

// Through the dashboard's own save path (a person's edit): completing is allowed, changing is not.
$body = hadithLatestBody($db, 'hadith', 'mh:protected-1');
$rev = (int) hadithItem($db, 'hadith', 'mh:protected-1')['revision'];
$bare = hhadith('mh:protected-2', ['sources' => ['text' => 'locked-src', 'translation' => null, 'explanation' => null], 'text' => ['ar' => 'نص محمي ثان', 'en' => ''],
    'narrator' => ['id' => null, 'ar' => '', 'en' => ''], 'isnad' => '', 'explanation' => ['ar' => '', 'en' => ''], 'benefits' => [], 'words' => [], 'entries' => [array_replace($entry, ['number' => '2'])]]);
hadithSave($db, 'hadith', $bare, 0, 'owner:dashboard');
$edited = $bare;
$edited['narrator'] = ['id' => null, 'ar' => 'عمر بن الخطاب', 'en' => ''];
hadithSave($db, 'hadith', $edited, (int) hadithItem($db, 'hadith', 'mh:protected-2')['revision'], 'reviewer:dashboard');
hcheck(hadithLatestBody($db, 'hadith', 'mh:protected-2')['narrator']['ar'] === 'عمر بن الخطاب', 'a person completing the narrator in the dashboard works');
$changed = $edited;
$changed['text']['ar'] = 'تعديل يدوي للنص';
hreject(fn () => hadithSave($db, 'hadith', $changed, (int) hadithItem($db, 'hadith', 'mh:protected-2')['revision'], 'reviewer:dashboard'), 'forbids modification');
echo "hadith_protected_fields_test passed\n";
