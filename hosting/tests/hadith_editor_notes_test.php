<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

/*
 * Editorial notes (editorNote.ar / editorNote.en) in imports and over MCP. Synthetic text only.
 *  - an explicit `update` may fill an EMPTY note, per language;
 *  - a stored note is never replaced or deleted, by any import;
 *  - a general `upsert` never writes a note, and says so (warning + `ignored`) instead of reporting "unchanged" silently;
 *  - expectedRevision, the preview, the token and the owner's confirmation work as for any other change.
 */
$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
$reviewer = huser('reviewer', 2);
$noNote = ['ar' => '', 'en' => ''];
$base = static fn (string $id, array $note = ['ar' => '', 'en' => '']): array => hhadith($id, ['editorNote' => $note, 'legacyId' => null,
    'entries' => [['bookId' => 'test-book', 'chapterId' => null, 'number' => substr($id, -2) . '1', 'order' => 1, 'edition' => '']]]);
$revision = static fn (string $id): int => (int) hadithItem($db, 'hadith', $id)['revision'];
$note = static fn (string $id): array => hadithLatestBody($db, 'hadith', $id)['editorNote'];
/** Warnings about the editorial notes (other warnings, such as a book not created yet in this small test, are not the subject). */
$noteWarnings = static fn (array $result): array => array_values(array_filter($result['warnings'], static fn (string $w): bool => str_contains($w, 'editorNote')));
/** Previews, then (when there is nothing to fix) commits exactly that batch. */
$send = static function (array $record, string $operation, ?int $expected = null, bool $commit = true) use ($db): array {
    $item = ['kind' => 'hadith', 'operation' => $operation, 'record' => $record] + ($expected !== null ? ['expectedRevision' => $expected] : []);
    $payload = ['schemaVersion' => 1, 'items' => [$item]];
    $preview = hadithImportRun($db, $payload, 'user:1');
    if (!$commit || $preview['confirmation'] === null) return ['preview' => $preview, 'result' => $preview['results'][0], 'saved' => false];
    $saved = hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
    return ['preview' => $preview, 'result' => $saved['results'][0], 'saved' => true];
};

// --- 1. The reported case: 16 hadiths with empty notes, notes sent by explicit update ------------------------------
$ids = [];
for ($i = 1; $i <= 16; $i++) {
    $ids[] = $id = 'mh:nw-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
    hadithSave($db, 'hadith', $base($id), 0, 'user:1');
}
$batch = [];
foreach ($ids as $id) {
    $batch[] = ['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => $revision($id),
        'record' => $base($id, ['ar' => 'قورن بطبعة دار المنهاج: ' . $id, 'en' => 'Compared with the Dar al-Minhaj edition: ' . $id])];
}
$before = array_map(static fn (string $id): array => hadithLatestBody($db, 'hadith', $id), $ids);
$payload = ['schemaVersion' => 1, 'items' => $batch];
$preview = hadithImportRun($db, $payload, 'user:1');
hcheck($preview['errors'] === 0 && $preview['summary']['updated'] === 16 && $preview['summary']['unchanged'] === 0 && $preview['saved'] === false, 'the preview shows 16 updates, not "unchanged": ' . json_encode($preview['summary']));
hcheck(array_map(static fn (string $id): array => hadithLatestBody($db, 'hadith', $id)['editorNote'], $ids) === array_map(static fn (array $b): array => $b['editorNote'], $before), 'the preview saved nothing');
hreject(fn () => hadithImportRun($db, $payload, 'user:1', str_repeat('0', 64)), 'stale');
$saved = hadithImportRun($db, $payload, 'user:1', $preview['confirmation']);
hcheck($saved['saved'] === true && $saved['published'] === false && $saved['summary']['updated'] === 16, 'the confirmed batch is saved as drafts');
foreach ($ids as $k => $id) {
    $after = hadithLatestBody($db, 'hadith', $id);
    hcheck($after['editorNote']['ar'] === 'قورن بطبعة دار المنهاج: ' . $id && str_starts_with($after['editorNote']['en'], 'Compared with'), $id . ' got both notes');
    $expected = $before[$k];
    unset($expected['editorNote'], $after['editorNote']);
    hcheck($after === $expected, $id . ': nothing but the notes changed (wording, grades, narrator, sources, entries)');
    hcheck(hadithItem($db, 'hadith', $id)['status'] === 'draft', $id . ' is still a draft');
}

// --- 2. A stored note is never replaced or deleted -------------------------------------------------------------------
$id = $ids[0];
$stored = $note($id);
$r = $send($base($id, ['ar' => 'ملاحظة مختلفة', 'en' => 'A different note']), 'update', $revision($id));
hcheck($r['result']['status'] === 'unchanged' && $note($id) === $stored, 'an update offering other text does not replace the stored notes');
hcheck($r['result']['ignored'] === ['editorNote.ar', 'editorNote.en'], 'and says what was not applied: ' . json_encode($r['result']['ignored'] ?? null));
hcheck(count(array_filter($r['result']['conflicts'], static fn (string $c): bool => str_starts_with($c, 'editorNote.ar'))) === 1
    && count(array_filter($r['result']['warnings'], static fn (string $w): bool => str_starts_with($w, 'conflict: editorNote.en'))) === 1, 'as a conflict and a warning in the preview');
$r = $send($base($id, $noNote), 'update', $revision($id));
hcheck($r['result']['status'] === 'unchanged' && $note($id) === $stored && !isset($r['result']['ignored']) && $noteWarnings($r['result']) === [], 'blank notes in an update never delete a stored note, and need no warning');
$r = $send($base($id, $stored), 'update', $revision($id));
hcheck($r['result']['status'] === 'unchanged' && !isset($r['result']['ignored']) && $noteWarnings($r['result']) === [], 'the same note again is simply unchanged');
$r = $send($base($id, ['ar' => 'ملاحظة مختلفة', 'en' => '']), 'upsert');
hcheck($r['result']['status'] === 'unchanged' && $note($id) === $stored, 'a general upsert does not replace a stored note either');

// --- 3. Per language: fill what is empty, keep what is there --------------------------------------------------------
$id = 'mh:nw-half';
hadithSave($db, 'hadith', $base($id, ['ar' => 'ملاحظة عربية قائمة', 'en' => '']), 0, 'user:1');
$r = $send($base($id, ['ar' => 'ملاحظة عربية أخرى', 'en' => 'English note added']), 'update', $revision($id));
hcheck($r['result']['status'] === 'updated' && $note($id) === ['ar' => 'ملاحظة عربية قائمة', 'en' => 'English note added'], 'the empty English note is filled and the stored Arabic note kept');
hcheck($r['result']['ignored'] === ['editorNote.ar'], 'only the Arabic one is reported as not applied');
$id = 'mh:nw-white';
hadithSave($db, 'hadith', $base($id, ['ar' => "  \n ", 'en' => '']), 0, 'user:1');
$r = $send($base($id, ['ar' => 'ملاحظة', 'en' => '']), 'update', $revision($id));
hcheck($r['result']['status'] === 'updated' && $note($id)['ar'] === 'ملاحظة', 'a note that is only whitespace counts as empty');

// --- 4. A general upsert never writes a note, and says so -------------------------------------------------------------
$id = 'mh:nw-up';
hadithSave($db, 'hadith', $base($id), 0, 'user:1');
$r = $send($base($id, ['ar' => 'ملاحظة من الاستيراد العام', 'en' => 'From the general import']), 'upsert');
hcheck($r['result']['status'] === 'unchanged' && $note($id) === $noNote, 'upsert leaves an empty note empty');
hcheck($r['result']['ignored'] === ['editorNote.ar', 'editorNote.en'] && count(array_filter($r['result']['warnings'], static fn (string $w): bool => str_contains($w, 'ignored') && str_contains($w, 'update'))) === 2, 'it is not "unchanged" in silence: the preview names the ignored notes and the way to fill them');
// The same import carrying a real change still saves the change, keeps the note out and says so.
$withChange = $base($id, ['ar' => 'ملاحظة', 'en' => '']);
$withChange['isnad'] = 'إسناد مضاف من الاستيراد';
$r = $send($withChange, 'upsert');
hcheck($r['result']['status'] === 'updated' && hadithLatestBody($db, 'hadith', $id)['isnad'] === 'إسناد مضاف من الاستيراد' && $note($id) === $noNote && $r['result']['ignored'] === ['editorNote.ar'], 'other fields are still merged; only the note is left out, with a report');
// A brand-new record has nothing to overwrite: it is created as sent (unchanged behaviour).
$r = $send($base('mh:nw-new', ['ar' => 'ملاحظة سجل جديد', 'en' => '']), 'upsert');
hcheck($r['result']['status'] === 'created' && $note('mh:nw-new')['ar'] === 'ملاحظة سجل جديد', 'a new record keeps the note it is created with');

// --- 5. expectedRevision, protected wording and publication --------------------------------------------------------
$id = 'mh:nw-rev';
hadithSave($db, 'hadith', $base($id), 0, 'user:1');
$stale = $revision($id);
hadithSave($db, 'hadith', array_replace($base($id), ['title' => ['ar' => 'عنوان آخر', 'en' => '']]), $stale, 'user:1');
$r = $send($base($id, ['ar' => 'ملاحظة', 'en' => '']), 'update', $stale);
hcheck($r['result']['status'] === 'conflict' && $note($id) === $noNote, 'an update against an older revision is refused and writes nothing');
hreject(fn () => $send($base($id, ['ar' => 'ملاحظة', 'en' => '']), 'update', null, false), 'exact latest revision');
hcheck($note($id) === $noNote, 'an update without expectedRevision is refused, nothing written');
$id = 'mh:nw-pub';
hadithSave($db, 'hadith', $base($id), 0, 'user:1');
$changedWording = array_replace($base($id, ['ar' => 'ملاحظة', 'en' => '']), ['text' => ['ar' => 'نص مختلف تماما', 'en' => 'Different']]);
$r = $send($changedWording, 'update', $revision($id));
hcheck($r['result']['status'] === 'error' || $r['result']['status'] === 'conflict' || $r['result']['errors'] !== [], 'an update that also changes the wording is judged on the wording as before');
hcheck($note($id) === $noNote, 'and nothing is written');

// --- 6. Over MCP: the same rules, drafts only, preview + owner confirmation -----------------------------------------
$key = ['id' => 7, 'label' => 'synthetic'];
$call = static fn (string $tool, array $args): array => hadithAgentCall($db, $key, $tool, $args);
$id = 'mh:nw-mcp';
hadithSave($db, 'hadith', $base($id), 0, 'user:1');
$payload = ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'update', 'expectedRevision' => $revision($id), 'record' => $base($id, ['ar' => 'ملاحظة عبر MCP', 'en' => 'Note over MCP'])]]];
$p = $call('hadith_preview_import', ['payload' => $payload]);
hcheck($p['summary']['updated'] === 1 && $p['confirmation'] !== null && $note($id) === $noNote, 'MCP preview: one update, nothing saved yet');
hreject(fn () => $call('hadith_commit_import', ['payload' => $payload, 'confirmation' => $p['confirmation']]), 'missing');
hreject(fn () => $call('hadith_commit_import', ['payload' => $payload, 'confirmation' => $p['confirmation'], 'ownerConfirmed' => false]), 'Explicit owner confirmation');
$c = $call('hadith_commit_import', ['payload' => $payload, 'confirmation' => $p['confirmation'], 'ownerConfirmed' => true]);
hcheck($c['saved'] === true && $c['published'] === false && $note($id) === ['ar' => 'ملاحظة عبر MCP', 'en' => 'Note over MCP'], 'MCP commit with the token and the owner\'s approval fills the notes');
hcheck(hadithItem($db, 'hadith', $id)['status'] === 'draft', 'as a draft');
$up = $call('hadith_preview_import', ['payload' => ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'upsert', 'record' => $base($id, ['ar' => 'استبدال', 'en' => 'Replace'])]]]]);
hcheck($up['summary']['unchanged'] === 1 && $up['results'][0]['ignored'] === ['editorNote.ar', 'editorNote.en'], 'MCP upsert over a stored note: unchanged, with the ignored notes named');

// --- 7. The dashboard's own editing is unchanged (a person may edit a note) -----------------------------------------
$edited = hadithLatestBody($db, 'hadith', $id);
$edited['editorNote'] = ['ar' => 'عدّلها محرر بشري', 'en' => ''];
hadithSave($db, 'hadith', $edited, $revision($id), 'user:5');
hcheck($note($id)['ar'] === 'عدّلها محرر بشري', 'a signed-in editor can still change a note in the dashboard');

echo "hadith_editor_notes_test passed\n";
