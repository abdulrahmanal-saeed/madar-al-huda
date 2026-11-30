<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

// --- Validation -------------------------------------------------------------
hcheck(hadithValidate('hadith', hhadith()) === [], 'a valid hadith validates');
hcheck(hadithValidate('hadith', ['stableId' => 'no-namespace']) !== [], 'stable id needs a namespace');
hcheck(str_contains(implode(';', hadithValidate('hadith', hhadith('mh:x', ['status' => 'published']))), 'unknown field'), 'lifecycle fields are not accepted in a record');
hcheck(hadithValidate('hadith', hhadith('mh:x', ['text' => ['ar' => '', 'en' => '']])) !== [], 'text is required');
hcheck(hadithValidate('hadith', hhadith('mh:x', ['references' => [['url' => 'http://insecure.example']]])) !== [], 'https urls only');
hcheck(hadithValidate('hadith', hhadith('mh:x', ['entries' => [
    ['bookId' => 'b', 'number' => '1'], ['bookId' => 'b', 'number' => '1']]])) !== [], 'a number may not repeat in a book');
hcheck(hadithValidate('book', hbook('x', ['visibility' => 'secret'])) !== [], 'visibility values');
hcheck(hadithValidate('source', hsource('x', 'maybe')) !== [], 'redistribution values');

$db = hdb();
hcheck($db->query("SELECT COUNT(*) FROM hadith_migrations")->fetchColumn() === 1, 'migrated once');
hadithMigrate($db);
hcheck($db->query("SELECT COUNT(*) FROM hadith_migrations")->fetchColumn() === 1, 'migration is idempotent');

// --- Revisions and concurrency ---------------------------------------------
hadithSave($db, 'source', hsource(), 0, 'user:1');
$created = hadithSave($db, 'hadith', hhadith(), 0, 'user:1');
hcheck($created['created'] && $created['revision'] === 1, 'create');
hreject(fn () => hadithSave($db, 'hadith', hhadith(), 0, 'user:1'), 'already exists');
hreject(fn () => hadithSave($db, 'hadith', hhadith('mh:none'), 3, 'user:1'), 'does not exist');
$same = hadithSave($db, 'hadith', hhadith(), 1, 'user:1');
hcheck(!$same['changed'] && $same['revision'] === 1, 'identical content saves nothing');
$edited = hadithSave($db, 'hadith', hhadith('mh:test-1', ['title' => ['ar' => 'عنوان جديد', 'en' => '']]), 1, 'user:3');
hcheck($edited['revision'] === 2, 'edit makes revision 2');
hreject(fn () => hadithSave($db, 'hadith', hhadith('mh:test-1', ['isnad' => 'x']), 1, 'user:4'), 'Revision conflict');
hcheck(hadithRevisionBody($db, 'hadith', 'mh:test-1', 1)['title']['ar'] === 'عنوان اختبار', 'old revisions are kept');
hreject(fn () => $db->exec("UPDATE hadith_revisions SET body = '{}'"), 'immutable');
hreject(fn () => $db->exec("DELETE FROM hadith_revisions"), 'immutable');
hreject(fn () => $db->exec("DELETE FROM hadith_events"), 'immutable');

// --- Numbering and ids are never ambiguous ---------------------------------
hreject(fn () => hadithSave($db, 'hadith', hhadith('mh:other'), 0, 'user:1'), 'already belongs to mh:test-1');
$db->exec("SELECT 1");
hcheck(hadithItem($db, 'hadith', 'mh:other') === null, 'a failed save leaves nothing behind');
hadithSave($db, 'hadith', hhadith('mh:test-3', ['legacyId' => '55', 'entries' => [['bookId' => 'test-book', 'number' => '3', 'edition' => '', 'order' => 3]]]), 0, 'user:1');
hreject(fn () => hadithSave($db, 'hadith', hhadith('mh:test-4', ['legacyId' => '55', 'entries' => [['bookId' => 'test-book', 'number' => '4', 'edition' => '', 'order' => 4]]]), 0, 'user:1'), 'legacyId');
// The same number in a different edition or book is fine.
hadithSave($db, 'hadith', hhadith('mh:test-5', ['entries' => [['bookId' => 'test-book', 'number' => '1', 'edition' => 'second', 'order' => 1],
    ['bookId' => 'other-book', 'number' => '1', 'edition' => '', 'order' => 1]]]), 0, 'user:1');
$multi = hadithLatestBody($db, 'hadith', 'mh:test-5');
hcheck(count($multi['entries']) === 2, 'one hadith in two books');

// --- Review workflow --------------------------------------------------------
$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
$editor = huser('editor', 5);
$reviewer = huser('reviewer', 2);
hadithSave($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic']], 0, 'user:1');
hadithSave($db, 'book', hbook(), 0, 'user:1');
hadithSave($db, 'chapter', ['id' => 'test-book-ch1', 'bookId' => 'test-book', 'title' => ['ar' => 'باب', 'en' => '']], 0, 'user:1');
hadithSave($db, 'hadith', hhadith(), 0, 'user:5');
hreject(fn () => hadithTransition($db, $editor, 'hadith', 'mh:test-1', 'approve', 1), 'role');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'approve', 1), 'pending review');
hreject(fn () => hadithTransition($db, ['id' => 'mcp-key:3', 'role' => 'owner'], 'hadith', 'mh:test-1', 'submit', 1), 'signed-in');
hadithTransition($db, $editor, 'hadith', 'mh:test-1', 'submit', 1);
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'submit', 1), 'draft can be sent');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'approve', 9), 'Revision conflict');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'reject', 1), 'note');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'publish', 1), 'approved revision');
hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'approve', 1);
// Publication gates: unpublished book/chapter/topic block it.
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'publish', 1), 'not published');
foreach ([['topic', 'topic-1'], ['book', 'test-book'], ['chapter', 'test-book-ch1']] as [$kind, $id]) {
    $rev = (int) hadithItem($db, $kind, $id)['revision'];
    foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, $kind, $id, $step, $rev);
}
$done = hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'publish', 1);
hcheck($done['status'] === 'published', 'published');
hcheck((int) hadithItem($db, 'hadith', 'mh:test-1')['published_revision'] === 1, 'published revision recorded');

// Editing a published record starts a new draft; the live revision stays until republished.
hadithSave($db, 'hadith', hhadith('mh:test-1', ['editorNote' => ['ar' => 'ملاحظة محرر', 'en' => '']]), 1, 'user:5');
$item = hadithItem($db, 'hadith', 'mh:test-1');
hcheck($item['status'] === 'draft' && (int) $item['published_revision'] === 1 && $item['approved_hash'] === null, 'edit keeps the live revision, drops approval');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'publish', 2), 'approved revision');
// An approval is bound to its exact content.
hadithTransition($db, $editor, 'hadith', 'mh:test-1', 'submit', 2);
hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'approve', 2);
hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'reject', 2, 'needs a second look');
hcheck(hadithItem($db, 'hadith', 'mh:test-1')['status'] === 'rejected', 'reject');
hadithTransition($db, $editor, 'hadith', 'mh:test-1', 'submit', 2);
hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'approve', 2);
hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'publish', 2);

// Rollback publishes an old published revision as a NEW revision; history stays.
$back = hadithRollback($db, $reviewer, 'hadith', 'mh:test-1', 1, 2, 'restore the first wording');
hcheck($back['revision'] === 3 && $back['status'] === 'published', 'rollback is a new published revision');
hcheck(hadithRevisionBody($db, 'hadith', 'mh:test-1', 3)['editorNote']['ar'] === '', 'rolled-back content');
hcheck(count(hadithRevisions($db, 'hadith', 'mh:test-1')) === 3, 'no revision was deleted');
hreject(fn () => hadithRollback($db, $reviewer, 'hadith', 'mh:test-1', 9, 3), 'was published');
hreject(fn () => hadithRollback($db, $editor, 'hadith', 'mh:test-1', 1, 3), 'role');

// Withdrawal keeps the record and its history.
hadithTransition($db, $reviewer, 'hadith', 'mh:test-1', 'archive', 3, 'withdrawn for review');
$item = hadithItem($db, 'hadith', 'mh:test-1');
hcheck($item['status'] === 'archived' && $item['published_revision'] === null, 'archive withdraws');
hcheck(count(hadithEvents($db, 'hadith', 'mh:test-1')) >= 10, 'every step is logged');

// --- Licence and provenance gates -------------------------------------------
$db = hdb();
hadithSave($db, 'source', hsource('closed', 'unknown'), 0, 'user:1');
hadithSave($db, 'source', hsource(), 0, 'user:1');
hadithSave($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => '']], 0, 'user:1');
hadithSave($db, 'book', hbook(), 0, 'user:1');
hadithSave($db, 'chapter', ['id' => 'test-book-ch1', 'bookId' => 'test-book', 'title' => ['ar' => 'باب', 'en' => '']], 0, 'user:1');
foreach ([['topic', 'topic-1'], ['book', 'test-book'], ['chapter', 'test-book-ch1']] as [$kind, $id]) {
    foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, $kind, $id, $step, 1);
}
$blocked = static function (array $extra, string $why) use ($db, $reviewer): void {
    static $n = 0;
    $n++;
    $id = 'mh:gate-' . $n;
    $body = $extra + hhadith($id, ['entries' => [['bookId' => 'test-book', 'number' => 'g' . $n, 'order' => $n, 'edition' => '']]]);
    hadithSave($db, 'hadith', $body, 0, 'user:1');
    foreach (['submit', 'approve'] as $step) hadithTransition($db, $reviewer, 'hadith', $id, $step, 1);
    hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $id, 'publish', 1), $why);
};
$blocked(['sources' => ['text' => 'closed', 'translation' => 'test-source', 'explanation' => 'test-source']], 'not cleared for redistribution');
$blocked(['sources' => ['text' => 'ghost', 'translation' => 'test-source', 'explanation' => 'test-source']], 'unknown source');
$blocked(['sources' => ['text' => null, 'translation' => null, 'explanation' => null]], 'a source is required');
$blocked(['references' => [], 'takhrij' => ['ar' => '', 'en' => '']], 'reference or takhrij');
$blocked(['gradings' => [['grade' => ['ar' => 'درجة', 'en' => '']]]], 'who graded');
$blocked(['topics' => ['unpublished-topic']], 'is not published');

// --- Imported wording that a licence protects -------------------------------
$db = hdb();
hadithSave($db, 'source', hsource(), 0, 'user:1');
hadithSave($db, 'source', hsource('own-notes', 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db, 'hadith', hhadith(), 0, 'user:1');
hreject(fn () => hadithSave($db, 'hadith', hhadith('mh:test-1', ['text' => ['ar' => 'نص معدل', 'en' => 'Test text']]), 1, 'user:5'), 'forbids modification');
hreject(fn () => hadithSave($db, 'hadith', hhadith('mh:test-1', ['text' => ['ar' => 'نص اختبار', 'en' => 'Edited translation']]), 1, 'user:5'), 'translation');
hreject(fn () => hadithSave($db, 'hadith', hhadith('mh:test-1', ['explanation' => ['ar' => 'شرح معدل', 'en' => '']]), 1, 'user:5'), 'explanation');
// Fields that are not protected, and our own notes, can be edited.
hadithSave($db, 'hadith', hhadith('mh:test-1', ['title' => ['ar' => 'عنوان جديد', 'en' => ''], 'editorNote' => ['ar' => 'ملاحظة', 'en' => '']]), 1, 'user:5');
// A newer export of the source may replace its wording.
$replaced = hadithSave($db, 'hadith', hhadith('mh:test-1', ['text' => ['ar' => 'نص معدل', 'en' => 'Test text'], 'sourceVersion' => '2.0.0',
    'title' => ['ar' => 'عنوان جديد', 'en' => ''], 'editorNote' => ['ar' => 'ملاحظة', 'en' => '']]), 2, 'import', ['newSourceVersion' => true]);
hcheck($replaced['revision'] === 3, 'a newer source version may replace its wording');

// --- Coverage ----------------------------------------------------------------
$db = hdb();
hlibrary($db);
$cov = hadithCoverage($db);
hcheck($cov['hadiths'] === 2 && $cov['published'] === 2 && $cov['books'] === 1 && $cov['chapters'] === 1 && $cov['sources'] === 1, 'counts come from stored data');
hcheck($cov['perBook'][0]['complete'] === true && $cov['perBook'][0]['expectedCount'] === 2, 'expected count reached');
hcheck($cov['missingExplanation'] === 0 && $cov['missingTranslation'] === 0, 'no gaps in the fixture');
hadithSave($db, 'hadith', hhadith('mh:test-9', ['text' => ['ar' => 'نص تاسع', 'en' => ''], 'explanation' => ['ar' => '', 'en' => ''],
    'entries' => [['bookId' => 'test-book', 'number' => '9', 'order' => 9, 'edition' => '']]]), 0, 'user:1');
$cov = hadithCoverage($db);
hcheck($cov['perBook'][0]['hadiths'] === 3 && $cov['perBook'][0]['complete'] === false, 'an extra draft breaks completeness');
hcheck($cov['missingTranslation'] === 1 && $cov['drafts'] === 1, 'gaps and drafts are counted');
hcheck(count(hadithList($db, 'hadith', ['status' => 'draft'])['rows']) === 1, 'filter by status');
hcheck(hadithList($db, 'hadith', ['bookId' => 'test-book'])['total'] === 3, 'filter by book');

echo "Hadith storage and workflow checks passed\n";
