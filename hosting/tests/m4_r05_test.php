<?php
declare(strict_types=1);
require __DIR__ . '/journeys_corrections_test.php';
require_once __DIR__ . '/../admin/academy-curriculum.php';

/*
 * M4-R05-FINAL-CORRECTIONS regression tests, items 1-3 (the independent review's findings):
 *  1. A draft has its own permanent identity; an old window can neither delete nor overwrite a newer draft.
 *  2. A preview confirmation dies with the draft it was issued for, even if the same content is written again.
 *  3. The global switch is read through the app feed's own eligibility rules; "only this journey" needs a proven switch.
 * Synthetic data; every database is in memory; the signing key is a throw-away RSA key made for the test.
 */

function r5(bool $ok, string $message): void { jc($ok, $message); }
function r5Draft(PDO $db, array $owner, string $journey, int $priority, string $expected): array
{
    return jrnControlDraftSave($db, $owner, $journey, ['homePriority' => $priority] + jrnSettings($db, $journey), jrnControlRevision($db, $journey), $expected);
}
function r5Tail(string $token): string { return explode(':', $token)[1] ?? ''; }

// ======================= 1. Draft identity =======================
$d = jxDb();
jcJourney($d, 'solo-one', true, true, 10);
jcJourney($d, 'solo-two', true, true, 20);
$a1 = r5Draft($d, $owner, 'solo-one', 31, '');
r5($a1['draftRevision'] === 1 && preg_match('/^[a-f0-9]{16}:1$/D', $a1['draftToken']) === 1, 'a new draft has a 16-hex identity and starts at revision 1');
$windowB = $a1['draftToken'];   // window B opened the page while this draft existed
// Window A discards and writes a draft with exactly the same content: revision restarts at 1 but the identity is new.
jrnControlDraftDiscard($d, $owner, 'solo-one', $a1['draftToken']);
$a2 = r5Draft($d, $owner, 'solo-one', 31, '');
r5($a2['draftRevision'] === 1 && $a1['draftRevision'] === 1, 'the recreated draft reuses revision number 1 ...');
r5($a2['draftToken'] !== $windowB && explode(':', $a2['draftToken'])[0] !== explode(':', $windowB)[0], '... but not the identity, so the token is different');
// The old window can do nothing to the new draft.
jcRejects(fn () => jrnControlDraftDiscard($d, $owner, 'solo-one', $windowB), 'تغيّرت أو حُذفت');
r5(jrnControlDraft($d, 'solo-one')['draftId'] === explode(':', $a2['draftToken'])[0], 'the stale discard deleted nothing');
jcRejects(fn () => r5Draft($d, $owner, 'solo-one', 99, $windowB), 'المسودة تغيّرت');
r5(jrnControlDraft($d, 'solo-one')['body']['homePriority'] === 31, 'the stale save replaced nothing');
jcRejects(fn () => jrnControlPreview($d, $owner, 'apply', 'solo-one', null, JX_NOW, $windowB), 'بعد أن فتحتها');
// A window that never saw any draft ("") cannot write over an existing one either.
jcRejects(fn () => r5Draft($d, $owner, 'solo-one', 98, ''), 'المسودة تغيّرت');
// The lifecycle is recorded, ended draft ids are never reused.
$ended = $d->query('SELECT draft_id, ended_reason FROM journey_draft_lifecycles WHERE ended_at IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
r5(($ended[explode(':', $a1['draftToken'])[0]] ?? null) === 'discard', 'the discarded draft is recorded as ended (discard)');
r5(count(array_unique($d->query('SELECT draft_id FROM journey_draft_lifecycles')->fetchAll(PDO::FETCH_COLUMN))) === 2, 'two lifecycles exist, with two different ids');
// Revision still guards edits inside one lifecycle (the same window saving twice, another window saving in between).
$b = r5Draft($d, $owner, 'solo-one', 32, $a2['draftToken']);
r5($b['draftRevision'] === 2 && explode(':', $b['draftToken'])[0] === explode(':', $a2['draftToken'])[0], 'a save inside one lifecycle raises the revision and keeps the identity');
jcRejects(fn () => r5Draft($d, $owner, 'solo-one', 33, $a2['draftToken']), 'المسودة تغيّرت');

// ======================= 2. Old previews die with their draft =======================
foreach (['the same content' => 41, 'different content' => 42] as $label => $second) {
    $p = jxDb();
    jcJourney($p, 'solo-one', true, true, 10);
    jcJourney($p, 'solo-two', true, true, 20);
    $first = r5Draft($p, $owner, 'solo-one', 41, '');
    $old = jrnControlPreview($p, $owner, 'apply', 'solo-one', null, JX_NOW, $first['draftToken']);
    r5($old['confirmation'] !== null, "$label: the first preview is valid when it is issued");
    jrnControlDraftDiscard($p, $owner, 'solo-one', $first['draftToken']);
    $revoked = (int) $p->query('SELECT COUNT(*) FROM m4_preview_confirmations WHERE revoked_at IS NOT NULL')->fetchColumn();
    r5($revoked === 1, "$label: discarding the draft revoked its unused confirmation");
    $again = r5Draft($p, $owner, 'solo-one', $second, '');
    jcRejects(fn () => jrnControlConfirm($p, $owner, 'apply', 'solo-one', $old['confirmation']['token'], true, null, JX_NOW), 'أُلغيت');
    r5(jrnSettings($p, 'solo-one')['homePriority'] === 10 && jrnControlDraft($p, 'solo-one') !== null, "$label: the old token applied nothing and the new draft is intact");
    // The fresh draft needs its own preview, and that one works.
    $fresh = jrnControlPreview($p, $owner, 'apply', 'solo-one', null, JX_NOW, $again['draftToken']);
    jrnControlConfirm($p, $owner, 'apply', 'solo-one', $fresh['confirmation']['token'], true, null, JX_NOW);
    r5(jrnSettings($p, 'solo-one')['homePriority'] === $second, "$label: the new draft's own preview applies exactly the new draft");
    r5(jrnControlDraft($p, 'solo-one') === null, "$label: applying ends the draft's life");
    jcRejects(fn () => jrnControlConfirm($p, $owner, 'apply', 'solo-one', $old['confirmation']['token'], true, null, JX_NOW), 'لا توجد مسودة');
}
// Two windows: A previews, B discards and recreates identical content, A confirms with the old token: refused.
$w = jxDb();
jcJourney($w, 'solo-one', true, true, 10);
$base = r5Draft($w, $owner, 'solo-one', 51, '');
$previewA = jrnControlPreview($w, $owner, 'apply', 'solo-one', null, JX_NOW, $base['draftToken']);
jrnControlDraftDiscard($w, $owner, 'solo-one', $base['draftToken']);
$recreated = r5Draft($w, $owner, 'solo-one', 51, '');
jcRejects(fn () => jrnControlConfirm($w, $owner, 'apply', 'solo-one', $previewA['confirmation']['token'], true, null, JX_NOW), 'أُلغيت');
// Concurrent apply and discard: the apply wins, the late discard (old token) deletes nothing and the setting is exactly the draft.
$fresh = jrnControlPreview($w, $owner, 'apply', 'solo-one', null, JX_NOW, $recreated['draftToken']);
jrnControlConfirm($w, $owner, 'apply', 'solo-one', $fresh['confirmation']['token'], true, null, JX_NOW);
jcRejects(fn () => jrnControlDraftDiscard($w, $owner, 'solo-one', $recreated['draftToken']), 'تغيّرت أو حُذفت');
r5(jrnSettings($w, 'solo-one')['homePriority'] === 51, 'a discard that lost the race to an apply changed nothing');
$reasons = $w->query('SELECT ended_reason FROM journey_draft_lifecycles ORDER BY created_at, draft_id')->fetchAll(PDO::FETCH_COLUMN);
r5(in_array('apply', $reasons, true) && in_array('discard', $reasons, true), 'the lifecycle table records both how drafts ended: apply and discard');
// A legacy draft (written before R05, no identity) gets one at migration and keeps working.
$l = jxDb();
jcJourney($l, 'solo-one', true, true, 10);
$legacy = r5Draft($l, $owner, 'solo-one', 61, '');
$l->exec("UPDATE journey_setting_drafts SET draft_id = ''");
jrnControlMigrate($l);
$token = jrnControlDraftToken(jrnControlDraft($l, 'solo-one'));
r5(preg_match('/^[a-f0-9]{16}:1$/D', $token) === 1 && $token !== $legacy['draftToken'], 'a legacy draft receives an identity when the schema is migrated');
jrnControlMigrate($l);
r5(jrnControlDraftToken(jrnControlDraft($l, 'solo-one')) === $token, 'migrating again does not change it');

// ---- Working copies of the lesson editor (autosave): the same protection.
$x = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
lessonMigrate($x);
$lesson = 'lesson:r05-one:E-01';
lessonSaveVersion($x, jeLessonBody('r05-one', 'E-01'), 'first version', 'test');
$c1 = jrnEditorAutosave($x, $owner, $lesson, 1, ['en' => 'first words']);
r5(preg_match('/^[a-f0-9]{16}:[a-f0-9]{64}$/D', $c1['hash']) === 1, 'a working copy has its own identity in its token');
jrnEditorAutosaveDiscard($x, $owner, $lesson, $c1['hash']);
$c2 = jrnEditorAutosave($x, $owner, $lesson, 1, ['en' => 'first words']);   // the same words again
r5($c2['hash'] !== $c1['hash'], 'the same text in a new working copy has a different token');
jcRejects(fn () => jrnEditorAutosaveDiscard($x, $owner, $lesson, $c1['hash']), 'تغيّرت أو حُذفت');
jcRejects(fn () => jrnEditorAutosave($x, $owner, $lesson, 1, ['en' => 'overwrite'], $c1['hash']), 'تغيّرت');
r5(jrnEditorAutosaveLoad($x, $lesson)['markup']['en'] === 'first words', 'the old window deleted and replaced nothing');
jrnEditorLessonSave($x, $owner, $lesson, 1, ['en' => jeMarkup('en', 'Brand new opening')], 'edit', $c1['hash']);   // saving as a version with the OLD token
r5(jrnEditorAutosaveLoad($x, $lesson) !== null, 'saving a version from an old window does not delete the newer working copy');
jrnEditorLessonSave($x, $owner, $lesson, 2, ['en' => jeMarkup('en', 'Another opening')], 'edit', jrnEditorAutosaveLoad($x, $lesson)['token']);
r5(jrnEditorAutosaveLoad($x, $lesson) === null, 'saving with the token the window held removes that copy');

// (Curriculum and certificate discards are exercised in academy_curriculum_test.php and academy_certificates_test.php.)

// ======================= 3. The global switch is judged by the feed's own rules =======================
$ids = ['live-one', 'live-two', 'live-three'];
function r5World(): PDO
{
    $c = jxDb();   // one real, signed, healthy release for play/android that turns journeys on
    foreach (['live-one', 'live-two', 'live-three'] as $i => $id) jcJourney($c, $id, true, true, 10 + $i);
    return $c;
}
function r5Targets(PDO $c): array { return array_column(jrnControlGlobal($c)['targets'], null, 'channel'); }
$h = r5World();
r5(jrnControlGlobal($h)['overall'] === 'on' && jrnControlGlobal($h)['targets'][0]['source'] === 'flag', 'healthy: a real signed release that turns journeys on reads as on');
$live = fn (PDO $c, string $id): string => jcState(jrnControlStatus($c), $id);

// A manifest damaged while payload_json and payload_sha256 still match each other: the old code trusted it.
$row = $h->query('SELECT manifest_json FROM m3_releases')->fetchColumn();
$h->prepare('UPDATE m3_releases SET manifest_json = ?')->execute([$row . ' ']);   // not canonical any more
$g = jrnControlGlobal($h);
r5($g['overall'] === 'unknown' && $g['targets'][0]['source'] === 'manifest' && $g['on'] === null, 'corrupted manifest (payload and its hash intact): unknown, never on');
$h->prepare('UPDATE m3_releases SET manifest_json = ?')->execute(['{"expiresAt":null}']);   // a manifest with the wrong shape
r5(jrnControlGlobal($h)['overall'] === 'unknown', 'a manifest with the wrong shape: unknown');
$h->prepare('UPDATE m3_releases SET manifest_json = ?')->execute([$row]);
r5(jrnControlGlobal($h)['overall'] === 'on', 'restoring the exact manifest makes it readable again');
foreach ([
    ['min_app_build', 7, 'the build range in the row disagrees with the signed manifest'],
    ['channel', 'dev', 'the row targets another channel than its manifest'],
    ['payload_sha256', str_repeat('0', 64), 'the recorded payload hash disagrees with the manifest'],
    ['manifest_sha256', str_repeat('0', 64), 'the recorded manifest hash is wrong'],
    ['signature', 'AAAA', 'the signature does not verify'],
    ['key_id', 'unknown-key', 'the signing key is unknown'],
] as [$column, $value, $why]) {
    $x = r5World();
    $x->prepare("UPDATE m3_releases SET $column = ?")->execute([$value]);
    $g = jrnControlGlobal($x);
    r5($g['overall'] === 'unknown' && $g['on'] === null && $g['targets'][0]['state'] === 'unknown', "conflict ($why): unknown");
    r5($live($x, 'live-one') === 'live', "conflict ($why): unknown pauses nothing");
}
// The payload flipped after signing (the dangerous tamper): unknown, not off.
$x = r5World();
$p = (string) $x->query('SELECT payload_json FROM m3_releases')->fetchColumn();
$x->prepare('UPDATE m3_releases SET payload_json = ?')->execute([str_replace('"journeys":true', '"journeys":false', $p)]);
r5(jrnControlGlobal($x)['overall'] === 'unknown' && jrnControlGlobal($x)['targets'][0]['source'] === 'integrity' && $live($x, 'live-one') === 'live', 'a payload changed after signing is unknown and pauses nothing');
// Revoked signing key: the feed would not serve it, so it is not evidence either.
$x = r5World();
m3KeySetStatus($x, jcState3($x)->owner, 'm4-key', 'revoked');
r5(jrnControlGlobal($x)['overall'] === 'unknown', 'a release signed by a revoked key is unknown');

// Expired / not yet expired.
$x = jxDb();
jcJourney($x, 'live-one', true, true, 10);
$x->exec("UPDATE m3_releases SET status = 'revoked'");
jcRelease($x, 2, 'play', 'android', false, false, 'published', 0, null, time() + 600);
r5(jrnControlGlobal($x)['overall'] === 'off', 'a published OFF release inside its validity is off');
r5(jrnControlGlobal($x, time() + 3600)['overall'] === 'unknown' && jrnControlGlobal($x, time() + 3600)['targets'][0]['source'] === 'expired', 'the same release after its expiry is unknown, not off');

// Withdrawn (revoked) releases are not evidence; a real rollback restores the earlier state.
$x = jxDb();
jcJourney($x, 'live-one', true, true, 10);
jcRelease($x, 2, 'play', 'android', false, false);
r5(jrnControlGlobal($x)['overall'] === 'off' && $live($x, 'live-one') === 'paused_global', 'a newer published off release pauses (without touching any setting)');
$bodyBefore = jcBody($x, 'live-one');
m3RollbackTo($x, jcState3($x)->owner, jcG($x, 1), 'back');
r5(jrnControlGlobal($x)['overall'] === 'on' && $live($x, 'live-one') === 'live' && jcBody($x, 'live-one') === $bodyBefore, 'a real M3 rollback to the on release brings the journey back; its stored setting never changed');
$x->exec("UPDATE m3_releases SET status = 'revoked'");
r5(jrnControlGlobal($x)['overall'] === 'unknown' && $live($x, 'live-one') === 'live', 'every release revoked: no evidence, unknown, nothing paused');

// Different channels, platforms and builds.
$x = jxDb();
jcJourney($x, 'live-one', true, true, 10);
jcJourney($x, 'live-two', true, true, 20);
jcRelease($x, 2, 'play', 'web', false, false, 'published', 5, 99);
jcRelease($x, 3, 'dev', 'android', true, true, 'published', 100, null);
$g = jrnControlGlobal($x);
$by = [];
foreach ($g['targets'] as $t) $by[$t['channel'] . '/' . $t['platform']] = $t;
r5($g['overall'] === 'mixed' && $by['play/android']['state'] === 'on' && $by['play/web']['state'] === 'off' && $by['dev/android']['source'] === 'emergency', 'play/android on, play/web off, dev/android emergency-off: mixed');
r5($by['play/web']['minBuild'] === 5 && $by['play/web']['maxBuild'] === 99 && $by['dev/android']['minBuild'] === 100 && $by['dev/android']['maxBuild'] === null, 'each target reports the build range it was proven for');
r5($live($x, 'live-one') === 'live', 'a mixed switch pauses nothing');
// "Only this journey" with a mixed or unknown switch is refused, at the preview AND at the confirmation.
$ids2 = ['live-one', 'live-two'];
$w0 = jxWorld($x, $ids2);
$mixedPreview = jrnControlPreview($x, $owner, 'only', 'live-one', null, JX_NOW);
r5(!$mixedPreview['simulation']['ok'] && $mixedPreview['confirmation'] === null && $mixedPreview['simulation']['stops'] === [], 'mixed: the preview refuses and stops nothing');
r5(jxWorld($x, $ids2) === $w0, 'mixed: nothing changed');
// A confirmation issued while the switch was proven on dies if the switch becomes mixed before it is used.
$y = jxDb();
jcJourney($y, 'live-one', true, true, 10);
jcJourney($y, 'live-two', true, true, 20);
$okPreview = jrnControlPreview($y, $owner, 'only', 'live-one', null, JX_NOW);
r5($okPreview['simulation']['ok'] && $okPreview['simulation']['stops'] === ['live-two'], 'proven on everywhere: "only" is offered and names what it stops');
jcRelease($y, 2, 'dev', 'android', false, false);   // another channel publishes OFF: now mixed
$w1 = jxWorld($y, ['live-one', 'live-two']);
jcRejects(fn () => jrnControlConfirm($y, $owner, 'only', 'live-one', $okPreview['confirmation']['token'], true, null, JX_NOW), 'لن يُنفَّذ');
r5(jxWorld($y, ['live-one', 'live-two']) === $w1 && $live($y, 'live-two') === 'live', 'the late confirmation stopped nothing');

// ======================= 4. A visual change waits for a layout proof; everything else is untouched =======================
$v = jxDb();
jcJourney($v, 'solo-one', true, true, 10);
jcJourney($v, 'solo-two', true, true, 20);
$v->prepare('INSERT INTO journey_media(journey_id, media_id, session_id, body, body_hash, actor, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute(['solo-one', 'COVER-1', 'S-01', json_encode(['url' => '/journey-media/solo-one/cover.webp']), hash('sha256', 'cover'), 'owner', 1]);
$cover = '/journey-media/solo-one/cover.webp';
// Saving a draft with a new cover and simulating it are allowed: only the FINAL publication waits.
$coverDraft = jrnControlDraftSave($v, $owner, 'solo-one', ['cover' => $cover] + jrnSettings($v, 'solo-one'), jrnControlRevision($v, 'solo-one'), '');
r5($coverDraft['draftRevision'] === 1, 'a draft with a new cover can be saved');
$preview = jrnControlPreview($v, $owner, 'apply', 'solo-one', null, JX_NOW, $coverDraft['draftToken']);
r5($preview['simulation']['ok'] === true, 'the local simulation of a cover change still runs and shows the owner the effect');
r5($preview['confirmation'] === null && $preview['publication']['allowed'] === false && $preview['publication']['visual'] === true && $preview['publication']['missing'] === ['layout'], 'a cover change gets no final-publication token: the layout is not proven');
r5(str_contains((string) $preview['publication']['reason'], 'تغيير بصري') && str_contains((string) $preview['publication']['reason'], 'مسودة'), 'the owner is told why, and that the draft and simulation remain available');
jcRejects(fn () => jrnControlConfirm($v, $owner, 'apply', 'solo-one', str_repeat('a', 48), true, null, JX_NOW), 'تغيير بصري');
r5(jrnSettings($v, 'solo-one')['cover'] === null && jrnControlDraft($v, 'solo-one') !== null, 'nothing was published and the draft is still there');
// The same draft without the cover change publishes normally.
$plainDraft = r5Draft($v, $owner, 'solo-one', 77, $coverDraft['draftToken']);
$noCover = jrnControlSimulate($v, 'apply', 'solo-one', null, JX_NOW);
r5($noCover['parts']['renderer']['visualChange'] === false, 'the replacement draft carries no cover, so it is not a visual change');
$clean = jrnControlDraftSave($v, $owner, 'solo-one', ['cover' => null, 'homePriority' => 78] + jrnSettings($v, 'solo-one'), jrnControlRevision($v, 'solo-one'), $plainDraft['draftToken']);
$ok = jrnControlPreview($v, $owner, 'apply', 'solo-one', null, JX_NOW, $clean['draftToken']);
r5($ok['confirmation'] !== null && $ok['publication']['allowed'] === true && $ok['publication']['visual'] === false, 'a non-visual change publishes through the same path');
jrnControlConfirm($v, $owner, 'apply', 'solo-one', $ok['confirmation']['token'], true, null, JX_NOW);
r5(jrnSettings($v, 'solo-one')['homePriority'] === 78, 'and is applied');
// A restore (rollback) that changes the cover back is a reversion, never blocked by the layout rule.
$rest = jrnControlSimulate($v, 'restore', 'solo-one', (int) $v->query("SELECT MAX(id) FROM journey_events WHERE journey_id = 'solo-one' AND action = 'settings'")->fetchColumn(), JX_NOW);
r5(m4PreviewPublication(JRN_CONTROL_DOMAIN, jrnControlAction('restore'), $rest['parts'])['allowed'], 'a rollback is allowed whatever it changes');
// The table the owner reads: every domain, with the same facts the gate uses.
$table = m4PreviewActionTable();
$byKey = [];
foreach ($table as $row) $byKey[$row['domain'] . '|' . $row['action']] = $row;
r5(count($table) === count(m4PreviewPolicy()) && count($table) === 50 && isset($byKey['books|publish'], $byKey['books|withdraw'], $byKey['books|rollback']) && isset($byKey['news.campaign|publish']) && $byKey['library.content|publish']['visual'] === 'declared' && $byKey['journeys.control|publish']['visual'] === 'declared' && $byKey['journeys.control|rollback']['visual'] === 'revert' && $byKey['academy.curriculum|publish']['release'] !== '', 'the action table lists 50 actions (44 of M4 and M5, 2 of the website, M6-01, the notification, M6-06, and 3 of the books, M7-06), the visual gate and the releases that are needed');
echo "m4 r05 (1-4: draft identity, preview invalidation, global switch integrity, visual-change gate): all checks passed\n";
