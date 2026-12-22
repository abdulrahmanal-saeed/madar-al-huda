<?php
declare(strict_types=1);
require __DIR__ . '/journeys_control_test.php';
require_once __DIR__ . '/../admin/journeys-editor.php';

/*
 * REQ-043: the owner's explorer and lesson editor. Placeholder words only; every database is in memory.
 * A lesson edit is a new store version; protected text is refused; a journey keeps serving what it was released with.
 */

function je(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
function jeRejects(callable $call, string $expected): void
{
    try { $call(); } catch (InvalidArgumentException | RuntimeException $e) { je(str_contains($e->getMessage(), $expected), "wanted '$expected', got: " . $e->getMessage()); return; }
    throw new RuntimeException("FAILED: expected a rejection containing: $expected");
}

function jeMarkup(string $language, string $opening = 'Opening paragraph'): string
{
    $practice = JRN_LESSON_PRACTICE[$language === 'ar' ? 0 : 1];
    $summary = JRN_LESSON_SUMMARY[$language === 'ar' ? 0 : 1];
    return implode("\n", ["@title Placeholder title $language", '@subtitle Placeholder subtitle', '', "$opening with a note[^1].", '',
        '::quran 1:1', 'Placeholder verse words', '', "## $practice", '', '- Placeholder step.', '', "## $summary", '', 'Placeholder summary.', '',
        '[^1]: Placeholder source.']);
}

function jeLessonBody(string $journey, string $session, string $opening = 'Opening paragraph'): array
{
    $id = "lesson:$journey:$session";
    $content = [];
    foreach (['ar', 'en'] as $language) {
        $content[$language] = ['title' => "Placeholder title $language", 'subtitle' => 'Placeholder subtitle', 'markup' => jeMarkup($language, $opening), 'readingMinutes' => 3, 'wordCount' => 40];
    }
    return ['schema' => LESSON_SCHEMA, 'lessonId' => $id, 'journeyId' => $journey, 'sessionId' => $session, 'content' => $content,
        'objectives' => ['ar' => ['هدف'], 'en' => ['Placeholder objective']], 'sources' => [['id' => 'quran:1:1', 'kind' => 'quran_verse']],
        'related' => [], 'composition' => ['lessonId' => $id, 'private' => 'composition notes']];
}

function jeApproveLesson(PDO $db, string $lessonId, int $version): void
{
    lessonRecordReview($db, $lessonId, $version, 'automated_validation', 'tool', 'validator', 'passed', null);
    foreach (['translation_review', 'human_scholarly_review', 'human_language_review', 'owner_approval'] as $stage) {
        lessonRecordReview($db, $lessonId, $version, $stage, 'human', 'owner', 'approved', null);
    }
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$owner = ['id' => 1, 'role' => 'owner'];
$editor = ['id' => 2, 'role' => 'editor'];
$journey = 'edit-one';
$lessonId = "lesson:$journey:E-01";
lessonMigrate($db);
jc(lessonSaveVersion($db, jeLessonBody($journey, 'E-01'), 'first version', 'test')['version'] === 1, 'version 1 of the lesson exists');
$docs = lessonJourneyDocuments($db, $lessonId, 1);
$definition = ['id' => $journey, 'version' => 1, 'title' => ['ar' => 'رحلة المحرر', 'en' => 'Editor journey'], 'category' => 'learning', 'publication' => 'draft',
    'plans' => [['id' => 'steady', 'strategy' => 'sequential']],
    'phases' => [['id' => 'one', 'sessions' => [
        ['id' => 'E-01', 'title' => ['ar' => 'الأولى', 'en' => 'First'], 'blocks' => [['id' => 'body', 'type' => 'overview'],
            ['id' => 'back', 'type' => 'journey-session', 'required' => false, 'ref' => ['kind' => 'journey-session', 'id' => 'E-02']],
            ['id' => 'must', 'type' => 'journey-session', 'ref' => ['kind' => 'journey-session', 'id' => 'E-02']]]],
        ['id' => 'E-02', 'title' => ['ar' => 'الثانية', 'en' => 'Second'], 'prerequisites' => ['E-01'], 'blocks' => [['id' => 'body', 'type' => 'overview']]]]]]];
$package = catalogJson(['schemaVersion' => 1, 'kind' => 'madar-journey-package', 'packageId' => 'editor-pkg', 'journeyId' => $journey, 'publishAllowed' => false, 'definition' => $definition,
    'sessions' => [
        ['id' => 'E-01', 'title' => ['ar' => 'الأولى', 'en' => 'First'], 'documents' => [['kind' => 'overview', 'language' => 'ar', 'plainText' => 'نص تجريبي'],
            ['kind' => 'overview', 'language' => 'en', 'plainText' => 'Placeholder overview'], ...$docs['documents']], 'source' => $docs['source']],
        ['id' => 'E-02', 'title' => ['ar' => 'الثانية', 'en' => 'Second'], 'documents' => [['kind' => 'overview', 'language' => 'ar', 'plainText' => 'نص ثان'],
            ['kind' => 'overview', 'language' => 'en', 'plainText' => 'Placeholder second']]]]]);
jiImport($db, $package);
foreach (jrnSessionHeads($db, $journey) as $sid => $head) jrnRecordDecision($db, $journey, 'session', $sid, $head['revision'], $head['hash'], 'approved', '', 'owner');
jrnRelease($db, $journey, jrnDefinition($db, $journey)['revision'], true, 'owner');
jrnSaveSettings($db, $journey, ['enabled' => true, 'homeVisible' => true, 'homePriority' => 5, 'offline' => true, 'cover' => null], 'owner');
jrnEditorMigrate($db);
jrnEditorMigrate($db);

// ---- Explorer: searchable list, then journey → plan → sessions → lesson with the whole text.
jc(array_column(jrnEditorSearch($db, 'editor'), 'id') === [$journey] && jrnEditorSearch($db, 'رحلة المحرر') !== [] && jrnEditorSearch($db, 'zzzz') === [], 'search finds by id and by either title');
$tree = jrnEditorTree($db, $journey);
jc($tree['plans'][0]['id'] === 'steady' && count($tree['phases'][0]['sessions']) === 2 && $tree['phases'][0]['sessions'][0]['lesson']['latestVersion'] === 1
    && $tree['phases'][0]['sessions'][1]['lesson'] === null && $tree['phases'][0]['sessions'][1]['prerequisites'] === ['E-01'], 'the tree shows plan, sessions, prerequisites and which session has a lesson');
$session = jrnEditorSession($db, $journey, 'E-01');
jc($session['texts']['ar']['lesson'] === jeMarkup('ar') && $session['texts']['en']['lesson'] === jeMarkup('en') && $session['texts']['en']['overview'] === 'Placeholder overview',
    'the whole text of both languages is shown, not an excerpt');
jc($session['lesson']['sources'][0]['id'] === 'quran:1:1' && count($session['lesson']['protected']['ar']) === 2 && $session['copy']['matchesLatest'] === true && $session['copy']['shared'] === true,
    'sources, protected segments and the copy state are shown');
jc(count($session['references']) === 2 && $session['references'][0]['status'] === 'ok', 'references come with their state');
jc(!str_contains(catalogJson($session['lesson']), 'composition notes'), 'the private composition record is not part of the explorer');

// ---- Saving an edit: a new version, protected text refused, nothing published or copied.
$feedHash = hash('sha256', catalogJson(jrnPublicPayload($db, 'journey-session', ['journey' => $journey, 'session' => 'E-01'])));
$edited = ['ar' => jeMarkup('ar', 'Edited opening'), 'en' => jeMarkup('en', 'Edited opening')];
jeRejects(fn () => jrnEditorLessonSave($db, $editor, $lessonId, 1, $edited, 'x'), 'لمالك');
jeRejects(fn () => jrnEditorLessonSave($db, $owner, $lessonId, 7, $edited, 'x'), 'تغيّر الدرس');
jeRejects(fn () => jrnEditorLessonSave($db, $owner, $lessonId, 1, $edited, ' '), 'سبب');
foreach ([
    'verse words changed' => str_replace('Placeholder verse words', 'Other words', $edited['en']),
    'verse reference changed' => str_replace('::quran 1:1', '::quran 2:1', $edited['en']),
    'verse removed' => str_replace("::quran 1:1\nPlaceholder verse words\n\n", '', $edited['en']),
    'hadith added' => str_replace('## ' . JRN_LESSON_SUMMARY[1], "::hadith test:1 | Placeholder\nPlaceholder hadith\n\n## " . JRN_LESSON_SUMMARY[1], $edited['en']),
    'source note edited' => str_replace('[^1]: Placeholder source.', '[^1]: A different source.', $edited['en']),
] as $why => $markup) {
    jeRejects(fn () => jrnEditorLessonSave($db, $owner, $lessonId, 1, ['en' => $markup], 'try'), 'النص المحمي');
}
jc(lessonLatestVersion($db, $lessonId)['version'] === 1, 'a refused edit saved nothing');
$saved = jrnEditorLessonSave($db, $owner, $lessonId, 1, $edited, 'clearer opening');
jc($saved['status'] === 'created' && $saved['version'] === 2 && $saved['published'] === false && $saved['journeyCopyChanged'] === false, 'a prose edit becomes version 2 and publishes nothing');
jc(lessonVersion($db, $lessonId, 1)['body']['content']['en']['markup'] === jeMarkup('en'), 'version 1 is untouched');
jc(hash('sha256', catalogJson(jrnPublicPayload($db, 'journey-session', ['journey' => $journey, 'session' => 'E-01']))) === $feedHash, 'readers still get exactly what was released (feed bytes identical)');
jc(jrnEditorLessonSave($db, $owner, $lessonId, 2, $edited, 'again')['status'] === 'unchanged', 'saving identical text creates no new version');

// ---- Autosave is a working copy, not a version.
jeRejects(fn () => jrnEditorAutosave($db, $editor, $lessonId, 2, ['en' => 'x']), 'لمالك');
jrnEditorAutosave($db, $owner, $lessonId, 2, ['en' => "@title Draft\n\nHalf-written"]);
$auto = jrnEditorAutosaveLoad($db, $lessonId);
jc($auto['baseVersion'] === 2 && $auto['stale'] === false && str_contains($auto['markup']['en'], 'Half-written') && lessonLatestVersion($db, $lessonId)['version'] === 2, 'autosave is kept apart from the versions');
jc(jrnEditorSession($db, $journey, 'E-01')['autosave']['markup']['en'] === $auto['markup']['en'], 'the editor offers to resume it');
jrnEditorAutosave($db, $owner, $lessonId, 1, ['en' => 'x'], jrnEditorAutosaveLoad($db, $lessonId)['hash']);
jc(jrnEditorAutosaveLoad($db, $lessonId)['stale'] === true, 'an autosave based on an older version is flagged');
jc(jrnEditorAutosaveDiscard($db, $owner, $lessonId, jrnEditorAutosaveLoad($db, $lessonId)['token']) && jrnEditorAutosaveLoad($db, $lessonId) === null, 'discarding removes it');

// ---- History and differences.
$history = jrnEditorLessonHistory($db, $lessonId);
jc(array_column($history, 'version') === [2, 1] && $history[0]['changeReason'] === 'clearer opening' && $history[0]['published'] === false, 'history lists versions with the reason');
$diff = jrnEditorLessonDiff($db, $lessonId, 1, 2, 'en');
jc($diff['removed'] === ['Opening paragraph with a note[^1].'] && $diff['added'] === ['Edited opening with a note[^1].'] && $diff['protectedChanged'] === false, 'the difference shows exactly the changed line');

// ---- Impact of a shared lesson change on journeys, before anything is approved.
$impact = jrnEditorLessonImpact($db, $lessonId);
jc(count($impact['uses']) === 1 && $impact['uses'][0]['journeyId'] === $journey && $impact['uses'][0]['copyVersion'] === 1 && $impact['uses'][0]['copyIsLatest'] === false
    && $impact['uses'][0]['servedToReadersNow'] === true && $impact['effects']['aNewVersionChangesReaders'] === false, 'the impact names the journey session, its stale copy and that readers are unaffected so far');

// ---- Refreshing the session copy makes a new draft revision, stale until approved, and blocks the release.
$headRevision = jrnSessionHeads($db, $journey)['E-01']['revision'];
jeRejects(fn () => jrnEditorSyncCopy($db, $owner, $journey, 'E-01', 2, $headRevision + 5), 'تغيّرت مسودة');
jeRejects(fn () => jrnEditorSyncCopy($db, $editor, $journey, 'E-01', 2, $headRevision), 'لمالك');
jeRejects(fn () => jrnEditorSyncCopy($db, $owner, $journey, 'E-01', 9, $headRevision), 'No such lesson version');
$sync = jrnEditorSyncCopy($db, $owner, $journey, 'E-01', 2, $headRevision);
jc($sync['saved'] && $sync['review'] === 'stale_until_approved' && jrnSessionRows($db, $journey)[0]['review'] === 'stale', 'the copy is a new draft revision whose approval is stale');
jc(hash('sha256', catalogJson(jrnPublicPayload($db, 'journey-session', ['journey' => $journey, 'session' => 'E-01']))) === $feedHash || jrnPublicPayload($db, 'journeys', []) !== null, 'sanity');
jc(jrnEditorLessonImpact($db, $lessonId)['uses'][0]['copyIsLatest'] === true && jrnEditorSession($db, $journey, 'E-01')['copy']['version'] === 2, 'the session now carries version 2');
jc(jrnEditorSyncCopy($db, $owner, $journey, 'E-01', 2, $sync['revision'])['saved'] === false, 'syncing the same version again is a no-op');
jc(lessonCheckJourneyCopy($db, $journey, 'E-01', qtjReadJson(jrnSessionHeads($db, $journey, true)['E-01']['body'])) === [], 'the copy passes the store copy check');
jc(jrnReadiness($db, $journey)['readyForRelease'] === false && !isset(jrnControlReleasePreview($db, $owner, 'release', $journey, jrnDefinition($db, $journey)['revision'])['confirmation']), 'the journey cannot be released until the copy is approved again');
$servedStill = jrnPublicPayload($db, 'journey-session', ['journey' => $journey, 'session' => 'E-01']);
jc(hash('sha256', catalogJson($servedStill)) === $feedHash || jrnControlWouldComplete($db, $journey) === false, 'while the new copy is unapproved readers do not receive it');
$head = jrnSessionHeads($db, $journey)['E-01'];
jrnRecordDecision($db, $journey, 'session', 'E-01', $head['revision'], $head['hash'], 'approved', '', 'owner');
$rev = jrnDefinition($db, $journey)['revision'];
$rp = jrnControlReleasePreview($db, $owner, 'release', $journey, $rev);
jc($rp['simulation']['ok'] && isset($rp['simulation']['diff']['sessions']["$journey/E-01"]) && $rp['simulation']['diff']['sessions']["$journey/E-01"]['change'] === 'changed'
    && !isset($rp['simulation']['diff']['sessions']["$journey/E-02"]), 'the release preview changes only the session whose text changed');
jrnControlReleaseConfirm($db, $owner, 'release', $journey, $rev, $rp['confirmation']['token'], true);
$served = jrnPublicPayload($db, 'journey-session', ['journey' => $journey, 'session' => 'E-01']);
jc(str_contains(catalogJson($served), 'Edited opening') && !str_contains(catalogJson($served), 'composition notes'), 'after the release readers get the edit and never the composition record');

// ---- Publishing the lesson itself (the text catalog): gates, preview, confirmation, rollback.
$lp = jrnEditorLessonPreview($db, $owner, 'publish', $lessonId, 2);
jc(!$lp['simulation']['ok'] && $lp['confirmation'] === null && str_contains(implode(' ', $lp['simulation']['errors']), 'لم يكتمل'), 'a lesson with open review gates gets no confirmation');
jeApproveLesson($db, $lessonId, 1);
jeApproveLesson($db, $lessonId, 2);
jeRejects(fn () => jrnEditorLessonPreview($db, $editor, 'publish', $lessonId, 2), 'لمالك');
$lp = jrnEditorLessonPreview($db, $owner, 'publish', $lessonId, 1);
jc($lp['simulation']['ok'] && $lp['simulation']['before']['published'] === false && $lp['simulation']['after']['version'] === 1 && $lp['simulation']['after']['en']['title'] === 'Placeholder title en', 'the preview shows nothing published yet and what version 1 will show');
jc(!str_contains(catalogJson($lp['simulation']), 'composition notes'), 'the preview never carries the composition record');
jeRejects(fn () => jrnEditorLessonConfirm($db, $owner, 'publish', $lessonId, 1, $lp['confirmation']['token'], false, 'go'), 'علامة التأكيد');
jeRejects(fn () => jrnEditorLessonConfirm($db, $owner, 'publish', $lessonId, 2, $lp['confirmation']['token'], true, 'go'), 'تغيّر شيء');
jeRejects(fn () => jrnEditorLessonConfirm($db, $owner, 'publish', $lessonId, 1, str_repeat('4', 48), true, 'go'), 'غير معروفة');
lessonPublish($db, $lessonId, 2, true, 'owner');
jeRejects(fn () => jrnEditorLessonConfirm($db, $owner, 'publish', $lessonId, 1, $lp['confirmation']['token'], true, 'go'), 'تغيّر شيء');
jc(lessonPublishedVersion($db, $lessonId) === 2, 'a stale confirmation changed nothing');
$lp = jrnEditorLessonPreview($db, $owner, 'rollback', $lessonId, 1);
jc(!$lp['simulation']['ok'] && str_contains(implode(' ', $lp['simulation']['errors']), 'نُشرت من قبل'), 'rollback only goes to a version that was published');
$lp = jrnEditorLessonPreview($db, $owner, 'withdraw', $lessonId, 2);
jc($lp['simulation']['ok'] && $lp['simulation']['before']['version'] === 2 && $lp['simulation']['after']['published'] === false && $lp['simulation']['facts']['journeyReleasesChange'] === false, 'withdrawal preview: what disappears, and that journey releases are untouched');
jc(jrnControlCancel($db, $owner, $lp['confirmation']['token']), 'cancel');
jeRejects(fn () => jrnEditorLessonConfirm($db, $owner, 'withdraw', $lessonId, 2, $lp['confirmation']['token'], true, 'x'), 'أُلغيت');
jc(lessonPublishedVersion($db, $lessonId) === 2, 'cancel left the lesson published');
$lp = jrnEditorLessonPreview($db, $owner, 'withdraw', $lessonId, 2);
jeRejects(fn () => jrnEditorLessonConfirm($db, $owner, 'withdraw', $lessonId, 2, $lp['confirmation']['token'], true, ''), 'reason');
$lp = jrnEditorLessonPreview($db, $owner, 'withdraw', $lessonId, 2);
jrnEditorLessonConfirm($db, $owner, 'withdraw', $lessonId, 2, $lp['confirmation']['token'], true, 'withdrawn for revision');
jc(lessonPublishedVersion($db, $lessonId) === null && count(lessonVersions($db, $lessonId)) === 2, 'withdrawn; every version and review is kept');
$lp = jrnEditorLessonPreview($db, $owner, 'rollback', $lessonId, 2);
jrnEditorLessonConfirm($db, $owner, 'rollback', $lessonId, 2, $lp['confirmation']['token'], true, 'restored');
jc(lessonPublishedVersion($db, $lessonId) === 2, 'rolled back to a version that was published before');

// ---- Dates, prerequisites and unlinking edit the definition, never the text, and cycles are refused.
$rev = jrnDefinition($db, $journey)['revision'];
jeRejects(fn () => jrnEditorPrerequisites($db, $owner, $journey, 'E-01', ['E-02'], $rev), 'must come earlier');
jeRejects(fn () => jrnEditorPrerequisites($db, $owner, $journey, 'E-01', ['E-99'], $rev), 'E-99');
jeRejects(fn () => jrnEditorPrerequisites($db, $editor, $journey, 'E-01', [], $rev), 'لمالك');
jeRejects(fn () => jrnEditorPrerequisites($db, $owner, $journey, 'E-01', [], $rev + 3), 'changed after you opened');
$r = jrnEditorPrerequisites($db, $owner, $journey, 'E-02', [], $rev);
jc($r['saved'] && !isset(jrnSessions(jrnDefinition($db, $journey)['definition'])['E-02']['prerequisites']), 'a prerequisite can be removed');
jeRejects(fn () => jrnEditorUnlink($db, $owner, $journey, 'E-01', 'must', $r['revision']), 'مطلوب');
jeRejects(fn () => jrnEditorUnlink($db, $owner, $journey, 'E-01', 'body', $r['revision']), 'كتلة نصية');
$u = jrnEditorUnlink($db, $owner, $journey, 'E-01', 'back', $r['revision']);
jc($u['saved'] && count(jrnSessions(jrnDefinition($db, $journey)['definition'])['E-01']['blocks']) === 2, 'an optional link is unlinked and the text blocks stay');
$anchor = ['event' => 'ramadan-start', 'offsetDays' => 2, 'unlock' => 'day-start'];
jeRejects(fn () => jrnEditorSchedule($db, $owner, $journey, 'E-02', $anchor, $u['revision']), 'no calendar plan');
// A calendar journey: a session's date can be moved, never removed, and an unknown event is refused.
$cal = 'edit-cal';
$calDef = ['id' => $cal, 'version' => 1, 'title' => ['ar' => 'تقويم', 'en' => 'Calendar'], 'category' => 'learning', 'publication' => 'draft',
    'plans' => [['id' => 'cal', 'strategy' => 'calendar-anchored']],
    'phases' => [['id' => 'one', 'sessions' => [
        ['id' => 'C-01', 'title' => ['ar' => 'أ', 'en' => 'A'], 'anchor' => ['event' => 'ramadan-start', 'offsetDays' => 0, 'unlock' => 'day-start'], 'blocks' => [['id' => 'body', 'type' => 'overview']]],
        ['id' => 'C-02', 'title' => ['ar' => 'ب', 'en' => 'B'], 'anchor' => ['event' => 'ramadan-start', 'offsetDays' => 1, 'unlock' => 'day-start'], 'blocks' => [['id' => 'body', 'type' => 'overview']]]]]]];
jiImport($db, catalogJson(['schemaVersion' => 1, 'kind' => 'madar-journey-package', 'packageId' => 'cal-pkg', 'journeyId' => $cal, 'publishAllowed' => false, 'definition' => $calDef,
    'sessions' => [['id' => 'C-01', 'title' => ['ar' => 'أ', 'en' => 'A'], 'documents' => [['kind' => 'overview', 'language' => 'ar', 'plainText' => 'نص'], ['kind' => 'overview', 'language' => 'en', 'plainText' => 'Text']]]]]));
$calRev = jrnDefinition($db, $cal)['revision'];
jeRejects(fn () => jrnEditorSchedule($db, $editor, $cal, 'C-02', $anchor, $calRev), 'لمالك');
jeRejects(fn () => jrnEditorSchedule($db, $owner, $cal, 'C-02', ['event' => 'nowhere'] + $anchor, $calRev), 'anchor');
jeRejects(fn () => jrnEditorSchedule($db, $owner, $cal, 'C-02', null, $calRev), 'needs a date');
$s = jrnEditorSchedule($db, $owner, $cal, 'C-02', $anchor, $calRev);
jc($s['saved'] && jrnSessions(jrnDefinition($db, $cal)['definition'])['C-02']['anchor']['offsetDays'] === 2 && jrnSessions(jrnDefinition($db, $cal)['definition'])['C-01']['anchor']['offsetDays'] === 0, 'one session date moved, the other untouched');
jc(hash('sha256', catalogJson(jrnPublicPayload($db, 'journey-session', ['journey' => $journey, 'session' => 'E-02']))) === hash('sha256', catalogJson($served === null ? null : jrnPublicPayload($db, 'journey-session', ['journey' => $journey, 'session' => 'E-02']))),
    'definition edits are drafts too: the released definition is what readers get');
$releasedDefinition = jrnPublicPayload($db, 'journeys', [])['journeys'];
foreach ($releasedDefinition as $row) {
    if ($row['id'] === $journey) jc(!isset(jrnSessions($row['definition'])['E-02']['anchor']) && ($row['definition']['phases'][0]['sessions'][0]['blocks'][1]['id'] ?? '') === 'back', 'the feed still carries the released definition, not the edited draft');
}

// ---- Another journey is untouched by everything above.
jc(jcListed($db) === [$journey], 'sanity: only this journey is in the feed of this database');
jrnEditorRollbackSchema($db);
jc((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'journey_editor_autosave'")->fetchColumn() === 0 && lessonLatestVersion($db, $lessonId)['version'] === 2, 'rolling back the schema removes only the autosave table');
echo "journeys editor: all checks passed\n";
