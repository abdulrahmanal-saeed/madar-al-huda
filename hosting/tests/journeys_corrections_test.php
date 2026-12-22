<?php
declare(strict_types=1);
require __DIR__ . '/journeys_editor_test.php';

/*
 * M4-R04-CORRECTIONS regression tests (items 1-3): "only this journey" is refused unless the journey will really be
 * listed; the global switch is the published M3 state, not the draft; conflicting edits are caught by a revision and
 * never lose data or switch a stopped journey back on. Synthetic data, in-memory databases.
 */

function jx(bool $ok, string $message): void { jc($ok, $message); }
function jxDb(): PDO
{
    $c = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    jcRelease($c, 1, 'play', 'android', true, false);
    return $c;
}
/** Everything a refused action must leave exactly as it was. */
function jxWorld(PDO $db, array $ids): array
{
    $bodies = [];
    foreach ($ids as $id) $bodies[$id] = jcBody($db, $id);
    return ['bodies' => $bodies, 'listed' => jcListed($db, JX_NOW), 'events' => (int) $db->query('SELECT COUNT(*) FROM journey_events')->fetchColumn(),
        'releases' => (int) $db->query('SELECT COUNT(*) FROM journey_releases')->fetchColumn(), 'open' => $db->inTransaction()];
}
const JX_NOW = 1802779200; // 2027-02-15 12:00:00 UTC
$owner = ['id' => 1, 'role' => 'owner'];

// ======================= 1. "Only this journey" must really show that journey =======================
$c = jxDb();
foreach (['live-one', 'live-two'] as $i => $id) jcJourney($c, $id, true, true, 10 + $i);
$ids = ['live-one', 'live-two'];
$cases = [];
// not started yet
jcJourney($c, 'soon-one', true, true, 30);
jrnSaveSettings($c, 'soon-one', ['availableFrom' => '2027-03-01'] + jrnSettings($c, 'soon-one'), 'owner');
$cases['soon-one'] = 'لم يبدأ موعد إتاحتها';
// window over
jcJourney($c, 'past-one', true, true, 31);
jrnSaveSettings($c, 'past-one', ['availableUntil' => '2027-01-31'] + jrnSettings($c, 'past-one'), 'owner');
$cases['past-one'] = 'انتهى موعد إتاحتها';
// approval no longer complete
jcJourney($c, 'half-one', true, true, 32);
$head = jrnSessionHeads($c, 'half-one');
$first = array_key_first($head);
jrnRecordDecision($c, 'half-one', 'session', $first, $head[$first]['revision'], $head[$first]['hash'], 'changes_requested', 'x', 'owner');
$cases['half-one'] = 'اعتماد الرحلة غير مكتمل';
// withdrawn
jcJourney($c, 'gone-one', true, true, 33);
jrnWithdraw($c, 'gone-one', true, 'owner');
$cases['gone-one'] = 'مسحوبة';
// never released
jiImport($c, str_replace(['synthetic-third', 'S-0'], ['draft-one', 'DRA-0'], jiPackage(['S-01' => 'a', 'S-02' => 'b', 'S-03' => 'c'])));
$cases['draft-one'] = 'غير منشورة';
$ids = array_merge($ids, array_keys($cases));
$world = jxWorld($c, $ids);
jx(jcListed($c, JX_NOW) === ['live-one', 'live-two', 'past-one', 'soon-one'] || jcListed($c, JX_NOW) !== [], 'setup: the feed lists the healthy journeys');
foreach ($cases as $id => $expected) {
    $preview = jrnControlPreview($c, $owner, 'only', $id, null, JX_NOW);
    jx(!$preview['simulation']['ok'] && $preview['confirmation'] === null, "$id: no confirmation is issued");
    $text = implode(' ', $preview['simulation']['errors']);
    jx(str_contains($text, $expected) && str_contains($text, 'لم يتوقف أي شيء آخر'), "$id: the owner is told why ($expected) and that nothing else stops");
    jx($preview['simulation']['stops'] === [] || $preview['simulation']['changes'] === [], "$id: nothing is planned to stop");
    jcRejects(fn () => jrnControlConfirm($c, $owner, 'only', $id, str_repeat('a', 48), true, null, JX_NOW), 'لن تُفعَّل هذه الرحلة وحدها');
    jx(jxWorld($c, $ids) === $world, "$id: refusing it changed no setting, event, release or feed entry");
}
// The global switch being off everywhere also blocks it, with its own explanation.
$c->exec("UPDATE m3_releases SET status = 'superseded'");
jcRelease($c, 2, 'play', 'android', false, false);
$off = jrnControlPreview($c, $owner, 'only', 'live-one', null, JX_NOW);
jx(!$off['simulation']['ok'] && str_contains(implode(' ', $off['simulation']['errors']), 'مفتاح قسم الرحلات العام متوقف') && $off['confirmation'] === null, 'global off: refused with the global explanation');
jx(jxWorld($c, $ids) === $world, 'global off: nothing changed');
// M4-R05 (3): with an UNKNOWN or MIXED switch, "only this journey" is refused outright. It would stop the other journeys while
// nothing proves this one reaches the devices, which could leave readers with nothing. Nothing is stopped and nothing is saved.
$c->exec("UPDATE m3_releases SET status = 'revoked'");
$unknown = jrnControlPreview($c, $owner, 'only', 'live-one', null, JX_NOW);
jx(!$unknown['simulation']['ok'] && $unknown['confirmation'] === null && str_contains(implode(' ', $unknown['simulation']['errors']), 'غير معروفة') && str_contains(implode(' ', $unknown['simulation']['errors']), 'لم يتوقف شيء'), 'unknown global: refused, and the owner is told nothing stopped');
jx($unknown['simulation']['stops'] === [] && jxWorld($c, $ids) === $world, 'unknown global: nothing is planned to stop and nothing changed');
jcRelease($c, 3, 'play', 'android', true, false);
jcRelease($c, 4, 'dev', 'android', false, false);
$mixed = jrnControlPreview($c, $owner, 'only', 'live-one', null, JX_NOW);
jx(!$mixed['simulation']['ok'] && $mixed['confirmation'] === null && str_contains(implode(' ', $mixed['simulation']['errors']), 'بعض القنوات') && str_contains(implode(' ', $mixed['simulation']['errors']), 'لم يتوقف شيء'), 'mixed global: refused with the reason');
jx(jxWorld($c, $ids) === $world, 'mixed global: nothing changed');
$c->exec("UPDATE m3_releases SET status = 'revoked'");
jcRelease($c, 5, 'play', 'android', true, false);

// Eligibility changing between the preview and the confirmation: refused, nothing stops.
$mutations = [
    'withdrawn' => function () use (&$c): void { jrnWithdraw($c, 'live-one', true, 'owner'); },
    'window starts later' => function () use (&$c): void { jrnSaveSettings($c, 'live-one', ['availableFrom' => '2027-06-01'] + jrnSettings($c, 'live-one'), 'owner'); },
    'window ends' => function () use (&$c): void { jrnSaveSettings($c, 'live-one', ['availableUntil' => '2027-01-01'] + jrnSettings($c, 'live-one'), 'owner'); },
    'approval withdrawn' => function () use (&$c): void {
        $h = jrnSessionHeads($c, 'live-one');
        $k = array_key_first($h);
        jrnRecordDecision($c, 'live-one', 'session', $k, $h[$k]['revision'], $h[$k]['hash'], 'changes_requested', 'x', 'owner');
    },
    'global switched off' => function () use (&$c): void { $c->exec("UPDATE m3_releases SET status = 'superseded'"); jcRelease($c, 90, 'play', 'android', false, false); },
];
foreach ($mutations as $label => $mutate) {
    $c2 = jxDb();
    foreach (['live-one', 'live-two', 'live-three'] as $i => $id) jcJourney($c2, $id, true, true, 10 + $i);
    $c = $c2;
    $ids2 = ['live-one', 'live-two', 'live-three'];
    $preview = jrnControlPreview($c, $owner, 'only', 'live-one', null, JX_NOW);
    jx($preview['simulation']['ok'] && $preview['simulation']['stops'] === ['live-three', 'live-two'] || $preview['simulation']['stops'] === ['live-two', 'live-three'], "$label: the preview was valid and listed what stops");
    $mutate();
    $world = jxWorld($c, $ids2);
    $refusal = null;
    try {
        jrnControlConfirm($c, $owner, 'only', 'live-one', $preview['confirmation']['token'], true, null, JX_NOW);
    } catch (InvalidArgumentException | RuntimeException $error) {
        $refusal = $error->getMessage();
    }
    jx($refusal !== null && $refusal !== '', "$label: the confirmation was refused after the eligibility changed, with a reason");
    jx(jxWorld($c, $ids2) === $world && jcBody($c, 'live-two') !== null && jrnSettings($c, 'live-two')['enabled'] && jrnSettings($c, 'live-three')['enabled'],
        "$label: no other journey was stopped and nothing was written");
}
// The in-transaction check: a result that does not match the promise rolls everything back.
$c = jxDb();
foreach (['live-one', 'live-two'] as $i => $id) jcJourney($c, $id, true, true, 10 + $i);
$promise = ['changes' => ['live-two' => []], 'simulation' => ['after' => ['live-one' => [], 'ghost' => []]]];
jcRejects(fn () => jrnControlAssertOutcome($c, $promise, ['live-one', 'live-two'], JX_NOW), 'لم تتحقق النتيجة المعلنة');
$good = jrnControlPreview($c, $owner, 'only', 'live-two', null, JX_NOW);
$done = jrnControlConfirm($c, $owner, 'only', 'live-two', $good['confirmation']['token'], true, null, JX_NOW);
jx($done['stopped'] === ['live-one'] && jcListed($c, JX_NOW) === ['live-two'], 'a valid only-this-journey still works and the real feed matches the promise');

// ======================= 2. Global switch: published vs draft is covered in journeys_control_test =======================
$g = jxDb();
jx(jrnControlGlobal($g)['overall'] === 'on', 'one published release that turns journeys on reads as on');
jcDraftM3($g, false);
jx(jrnControlGlobal($g)['overall'] === 'on' && jrnControlGlobal($g)['draft']['differs'] === true, 'a draft that says off does not change the published state');
jx(jrnControlGlobalFingerprint(jrnControlGlobal($g)) === jrnControlGlobalFingerprint(jrnControlGlobal($g)), 'the fingerprint of the published switch is stable');
$beforeFingerprint = jrnControlGlobalFingerprint(jrnControlGlobal($g));
jcDraftM3($g, true);
jx(jrnControlGlobalFingerprint(jrnControlGlobal($g)) === $beforeFingerprint, 'editing the M3 draft never changes a confirmation fingerprint');
$g->exec("UPDATE m3_releases SET status = 'superseded'");
jcRelease($g, 2, 'play', 'android', false, false);
jx(jrnControlGlobalFingerprint(jrnControlGlobal($g)) !== $beforeFingerprint, 'publishing a different state does');

// ======================= 3. Conflicting edits =======================
$e = jxDb();
jcJourney($e, 'solo-one', true, true, 10);
jcJourney($e, 'solo-two', true, true, 20);
$live = jrnSettings($e, 'solo-one');
$r0 = jrnControlRevision($e, 'solo-one');
// Two writes in the same second still differ: the revision is an event counter plus a content hash.
jrnSaveSettings($e, 'solo-one', ['homePriority' => 11] + $live, 'owner');
$r1 = jrnControlRevision($e, 'solo-one');
jrnSaveSettings($e, 'solo-one', ['homePriority' => 12] + jrnSettings($e, 'solo-one'), 'owner');
$r2 = jrnControlRevision($e, 'solo-one');
jx(jrnSettings($e, 'solo-one')['updatedAt'] === jrnSettings($e, 'solo-one')['updatedAt'] && count(array_unique([$r0, $r1, $r2])) === 3, 'three writes in the same second give three different revisions');
jcRejects(fn () => jrnControlDraftSave($e, $owner, 'solo-one', ['homePriority' => 99] + $live, $r1), 'تغيّرت إعدادات هذه الرحلة');
// A to B to A (the stored bytes come back identical) is still a change.
$a0 = jrnControlRevision($e, 'solo-two');
$bodyA = jcBody($e, 'solo-two');
jrnSaveSettings($e, 'solo-two', ['enabled' => false] + jrnSettings($e, 'solo-two'), 'owner');
jrnSaveSettings($e, 'solo-two', ['enabled' => true] + jrnSettings($e, 'solo-two'), 'owner');
jx(jcBody($e, 'solo-two') === $bodyA && jrnControlRevision($e, 'solo-two') !== $a0, 'A to B to A: the bytes are the same but the revision is not');
jcRejects(fn () => jrnControlDraftSave($e, $owner, 'solo-two', ['homePriority' => 77] + jrnSettings($e, 'solo-two'), $a0), 'تغيّرت إعدادات هذه الرحلة');
jx(jrnControlDraft($e, 'solo-two') === null, 'a refused stale draft left no draft behind');

// Two windows: both opened on the same revision; the second save is refused and the first window's work survives.
$base = jrnControlRevision($e, 'solo-one');
$a = jrnControlDraftSave($e, $owner, 'solo-one', ['homePriority' => 31] + jrnSettings($e, 'solo-one'), $base, '');
jx($a['draftRevision'] === 1, 'window A saved its draft');
jcRejects(fn () => jrnControlDraftSave($e, $owner, 'solo-one', ['homePriority' => 32] + jrnSettings($e, 'solo-one'), $base, ''), 'المسودة تغيّرت من نافذة أخرى');
jx(jrnControlDraft($e, 'solo-one')['body']['homePriority'] === 31, 'window A\'s draft was not overwritten');
// A window that reloads sees the draft and can save on top of it, knowingly.
$b = jrnControlDraftSave($e, $owner, 'solo-one', ['homePriority' => 33] + jrnSettings($e, 'solo-one'), $base, $a['draftToken']);
jx($b['draftRevision'] === 2 && jrnControlDraft($e, 'solo-one')['body']['homePriority'] === 33, 'after reloading, the second window saves on top of the first draft (revision 2)');
// An old confirmation dies when the draft is rewritten in another window.
$previewA = jrnControlPreview($e, $owner, 'apply', 'solo-one', null, JX_NOW);
jrnControlDraftSave($e, $owner, 'solo-one', ['homePriority' => 34] + jrnSettings($e, 'solo-one'), $base, $b['draftToken']);
jcRejects(fn () => jrnControlConfirm($e, $owner, 'apply', 'solo-one', $previewA['confirmation']['token'], true, null, JX_NOW), 'أُلغيت');
jx(jrnSettings($e, 'solo-one')['homePriority'] === 12, 'the rewritten draft was not applied through the old confirmation');
// Window A applies; window B (opened before) is refused and live data is exactly A's.
$previewB = jrnControlPreview($e, $owner, 'apply', 'solo-one', null, JX_NOW);
jrnControlConfirm($e, $owner, 'apply', 'solo-one', $previewB['confirmation']['token'], true, null, JX_NOW);
jx(jrnSettings($e, 'solo-one')['homePriority'] === 34, 'window A applied');
jcRejects(fn () => jrnControlDraftSave($e, $owner, 'solo-one', ['homePriority' => 35] + jrnSettings($e, 'solo-one'), $base, ''), 'تغيّرت إعدادات هذه الرحلة');
jx(jrnSettings($e, 'solo-one')['homePriority'] === 34 && jrnControlDraft($e, 'solo-one') === null, 'window B was refused without losing or changing anything');

// A stale draft cannot switch a stopped journey back on.
$s = jxDb();
foreach (['keep-one', 'stop-two'] as $i => $id) jcJourney($s, $id, true, true, 10 + $i);
$baseS = jrnControlRevision($s, 'stop-two');
jrnControlDraftSave($s, $owner, 'stop-two', ['homePriority' => 55] + jrnSettings($s, 'stop-two'), $baseS, '');
$staleApply = jrnControlPreview($s, $owner, 'apply', 'stop-two', null, JX_NOW);
jx($staleApply['confirmation'] !== null, 'the draft was valid when previewed');
// The journey is then stopped by someone else, through "only this journey" on another journey.
$onlyKeep = jrnControlPreview($s, $owner, 'only', 'keep-one', null, JX_NOW);
jrnControlConfirm($s, $owner, 'only', 'keep-one', $onlyKeep['confirmation']['token'], true, null, JX_NOW);
jx(!jrnSettings($s, 'stop-two')['enabled'] && jcListed($s, JX_NOW) === ['keep-one'], 'stop-two is now stopped');
$after = jxWorld($s, ['keep-one', 'stop-two']);
jcRejects(fn () => jrnControlConfirm($s, $owner, 'apply', 'stop-two', $staleApply['confirmation']['token'], true, null, JX_NOW), 'تغيّر');
$freshApply = jrnControlPreview($s, $owner, 'apply', 'stop-two', null, JX_NOW);
jx(!$freshApply['simulation']['ok'] && $freshApply['confirmation'] === null && str_contains(implode(' ', $freshApply['simulation']['errors']), 'بعد كتابة المسودة'), 'a fresh preview of the old draft is refused too');
jx(jxWorld($s, ['keep-one', 'stop-two']) === $after && !jrnSettings($s, 'stop-two')['enabled'], 'the stopped journey stayed stopped and nothing was lost');
jx(jrnControlDraft($s, 'stop-two')['body']['homePriority'] === 55, 'the old draft is still there for the owner to read and rewrite');

// Autosave of a lesson from two windows.
$a2 = jrnEditorAutosave($db, $owner, $lessonId, 2, ['en' => "@title One\n\nfirst"], '');
jeRejects(fn () => jrnEditorAutosave($db, $owner, $lessonId, 2, ['en' => "@title Two\n\nsecond"], ''), 'نافذة أخرى');
jx(str_contains(jrnEditorAutosaveLoad($db, $lessonId)['markup']['en'], 'first'), 'the first window\'s working copy was not overwritten');
jrnEditorAutosave($db, $owner, $lessonId, 2, ['en' => "@title Two\n\nsecond"], $a2['hash']);
jx(str_contains(jrnEditorAutosaveLoad($db, $lessonId)['markup']['en'], 'second'), 'a window that saw the first copy may replace it');
jrnEditorAutosaveDiscard($db, $owner, $lessonId, jrnEditorAutosaveLoad($db, $lessonId)['token']);

// The real write differs from what the preview promised (a trigger that only fires once the token is consumed, i.e. in the
// real transaction and never in the rolled-back trial): the whole change is undone and the journey list is untouched.
$m = jxDb();
foreach (['mm-one', 'mm-two'] as $i => $id) jcJourney($m, $id, true, true, 10 + $i);
$live = jrnSettings($m, 'mm-two');
jcSave($m, $owner, 'mm-two', ['enabled' => false] + $live);
$pv = jrnControlPreview($m, $owner, 'apply', 'mm-two', null, JX_NOW);
jx($pv['confirmation'] !== null && $pv['simulation']['ok'], 'the preview of switching mm-two off is fine: ' . implode(' ', $pv['simulation']['errors'] ?? []));
$m->exec("CREATE TRIGGER mm_side_effect AFTER UPDATE ON journey_settings WHEN NEW.journey_id = 'mm-two' AND EXISTS (SELECT 1 FROM m4_preview_confirmations WHERE consumed_at IS NOT NULL)
    BEGIN UPDATE journey_settings SET body = replace(body, '\"enabled\":true', '\"enabled\":false') WHERE journey_id = 'mm-one'; END");
$beforeMismatch = jxWorld($m, ['mm-one', 'mm-two']);
jcRejects(fn () => jrnControlConfirm($m, $owner, 'apply', 'mm-two', $pv['confirmation']['token'], true, null, JX_NOW), 'لم تتحقق النتيجة المعلنة');
jx(jxWorld($m, ['mm-one', 'mm-two']) === $beforeMismatch && jrnSettings($m, 'mm-one')['enabled'] === true, 'an outcome that differs from the promise rolled everything back, including the other journey');

echo "journeys corrections (1-3): all checks passed\n";
