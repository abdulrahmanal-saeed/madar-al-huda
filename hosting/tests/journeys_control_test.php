<?php
declare(strict_types=1);
require_once __DIR__ . '/m4_m3_support.php';   // real M3 first: the global switch is judged by the feed's own eligibility rules
require __DIR__ . '/journeys_import_test.php';
require_once __DIR__ . '/../admin/review-selection.php';
require_once __DIR__ . '/../admin/review-queue-m4.php';
require_once __DIR__ . '/../admin/journeys-control.php';

/*
 * M4-J1 / M4-J2: availability control. Synthetic journeys only; every database is in memory. Covers the four cases
 * the batch names (Ramadan with two others, one journey alone, all off, hidden from Home only), the global pause and
 * its return, the window, upgrade bytes, publishing after an explicit choice, and the M4-PRE gates.
 */

function jc(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
function jcRejects(callable $call, string $expected): void
{
    try { $call(); } catch (InvalidArgumentException | RuntimeException $e) { jc(str_contains($e->getMessage(), $expected), "wanted '$expected', got: " . $e->getMessage()); return; }
    throw new RuntimeException("FAILED: expected a rejection containing: $expected");
}

/** A released, approved journey with [$id]'s sessions; it is switched on only when [$enable] is true. */
function jcJourney(PDO $db, string $id, bool $enable = true, bool $home = true, int $priority = 100): void
{
    $package = str_replace(['synthetic-third', 'S-0'], [$id, strtoupper(substr($id, 0, 3)) . '-0'], jiPackage(['S-01' => 'a', 'S-02' => 'b', 'S-03' => 'c']));
    jiImport($db, $package);
    foreach (jrnSessionHeads($db, $id) as $sid => $head) jrnRecordDecision($db, $id, 'session', $sid, $head['revision'], $head['hash'], 'approved', '', 'owner');
    jrnRelease($db, $id, jrnDefinition($db, $id)['revision'], true, 'owner');
    jrnSaveSettings($db, $id, ['enabled' => $enable, 'homeVisible' => $home, 'homePriority' => $priority, 'offline' => true, 'cover' => null], 'owner');
}
function jcBody(PDO $db, string $id): ?string
{
    $q = $db->prepare('SELECT body FROM journey_settings WHERE journey_id = ?');
    $q->execute([$id]);
    $v = $q->fetchColumn();
    return $v === false ? null : $v;
}
function jcListed(PDO $db, ?int $now = null): array
{
    $ids = array_column(jrnPublicPayload($db, 'journeys', [], $now)['journeys'], 'id');
    sort($ids);
    return $ids;
}
function jcState(array $status, string $id): string
{
    foreach ($status['journeys'] as $row) if ($row['id'] === $id) return $row['state'];
    throw new RuntimeException("no status row for $id");
}

function jcSave(PDO $db, array $user, string $id, array $raw): array
{
    return jrnControlDraftSave($db, $user, $id, $raw, jrnControlRevision($db, $id), jrnControlDraftToken(jrnControlDraft($db, $id)));
}

$owner = ['id' => 1, 'role' => 'owner'];
$editor = ['id' => 2, 'role' => 'editor'];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['ramadan-v2' => 10, 'alpha-two' => 20, 'beta-three' => 30] as $id => $priority) jcJourney($db, $id, true, true, $priority);
jcJourney($db, 'gamma-four', false, true, 40);
jcJourney($db, 'delta-five', true, true, 50);

// ---- Upgrade: nothing that existed changes, so the stored bytes of every settings row are the legacy ones.
$legacy = ['ramadan-v2' => jcBody($db, 'ramadan-v2'), 'alpha-two' => jcBody($db, 'alpha-two'), 'beta-three' => jcBody($db, 'beta-three')];
jc(!str_contains($legacy['ramadan-v2'], 'explicit') && !str_contains($legacy['ramadan-v2'], 'availableFrom'), 'a journey nobody changed stores no new keys');
jrnControlMigrate($db);
jrnControlMigrate($db);
jc(jcBody($db, 'alpha-two') === $legacy['alpha-two'], 'running the migration twice changes no settings row');
$feedBefore = catalogJson(jrnPublicPayload($db, 'journeys', []));
jc(jcListed($db) === ['alpha-two', 'beta-three', 'delta-five', 'ramadan-v2'], 'the feed lists the journeys that are on');

// ---- Status: every journey has its real state and the reason.
$status = jrnControlStatus($db);
jc(jcState($status, 'ramadan-v2') === 'live' && jcState($status, 'gamma-four') === 'off' && jcState($status, JRN_TAFSIR_ID) === 'independent', 'live, off and independent are told apart');

// ---- M4-R04 (2): the global switch is the PUBLISHED M3 state per channel/platform/build; the draft is shown apart.
/** Per-database bookkeeping for the real-M3 helpers: the owner user and the real generation behind each test label. */
function jcState3(PDO $db): object
{
    static $map = null;
    $map ??= new WeakMap();
    return $map[$db] ??= (object) ['owner' => m4m3Prepare($db), 'gen' => []];
}
/** The real generation of the release published for test label [$n] (real M3 numbers its own releases). */
function jcG(PDO $db, int $n): int { return jcState3($db)->gen[$n] ?? throw new RuntimeException("no release $n"); }
function jcGs(PDO $db, array $labels): string { return implode(',', array_map(fn ($n) => jcG($db, $n), $labels)); }
/**
 * Publishes a REAL signed M3 release (the code the owner's M3 page runs) saying [$flag] for journeys, then leaves the M3 draft
 * exactly as it was before (publishing must not move the draft the tests are asserting about). [$tamper] flips the stored
 * payload after signing; [$expires] re-signs the manifest with an expiry. Test numbers are only labels.
 */
function jcRelease(PDO $db, int $n, string $channel, string $platform, ?bool $flag, bool $emergency, string $status = 'published', int $min = 0, ?int $max = null, ?int $expires = null, bool $tamper = false): void
{
    $s = jcState3($db);
    $had = (int) $db->query('SELECT COUNT(*) FROM m3_drafts')->fetchColumn() > 0;
    $before = $had ? m3Draft($db) : null;
    $g = m4m3Publish($db, $s->owner, $channel, $platform, $flag, $emergency, $min, $max, $expires);
    $s->gen[$n] = $g;
    if ($had) m3SaveDraft($db, $s->owner, $before['body'], (int) m3Draft($db)['revision'], 'restore');
    if ($tamper) {
        $row = (string) $db->query("SELECT payload_json FROM m3_releases WHERE generation = $g")->fetchColumn();
        $flipped = str_replace('"journeys":true', '"journeys":false', $row);
        if ($flipped === $row) $flipped = str_replace('"journeys":false', '"journeys":true', $row);
        $db->prepare('UPDATE m3_releases SET payload_json = ? WHERE generation = ?')->execute([$flipped, $g]);
    }
    if ($status !== 'published') $db->prepare('UPDATE m3_releases SET status = ? WHERE generation = ?')->execute([$status, $g]);
}
/** Saves the M3 DRAFT through the real M3 code: only an intention, never a release. */
function jcDraftM3(PDO $db, ?bool $flag, bool $emergency = false): void
{
    $s = jcState3($db);
    $cur = m3Draft($db);
    $body = $cur['body'];
    if ($flag === null) unset($body['features']['flags']['journeys']); else $body['features']['flags']['journeys'] = $flag;
    $body['features']['emergencyDisabled'] = $emergency ? ['journeys'] : [];
    m3SaveDraft($db, $s->owner, $body, (int) $cur['revision'], 'draft');
}
$global = jrnControlGlobal($db);
jc($global['overall'] === 'unknown' && $global['on'] === null && $global['known'] === false && $global['targets'] === [] && $global['reason'] !== '', 'with no published M3 release the switch is UNKNOWN, never assumed on');
jc(jcState(jrnControlStatus($db), 'ramadan-v2') === 'live', 'unknown does not pause anything');
jcDraftM3($db, false);
$global = jrnControlGlobal($db);
jc($global['overall'] === 'unknown' && $global['draft']['present'] && $global['draft']['on'] === false, 'a draft that turns journeys off is shown as a draft only; the live state stays unknown');
$before = array_map(fn ($i) => jcBody($db, $i), ['ramadan-v2', 'alpha-two', 'beta-three', 'gamma-four', 'delta-five']);
jc(jcState(jrnControlStatus($db), 'ramadan-v2') === 'live', 'saving an M3 draft is not a change to live: no journey is paused by it');
jcRelease($db, 1, 'play', 'android', true, false);
jcRelease($db, 2, 'dev', 'android', true, false);
$global = jrnControlGlobal($db);
jc($global['overall'] === 'on' && $global['on'] === true && count($global['targets']) === 2 && $global['draft']['differs'] === true, 'published on, while the unpublished draft says off: the page can say they differ');
// Publishing the off state for one channel only: mixed, nothing is paused, the owner is told.
jcRelease($db, 3, 'play', 'android', false, false, 'published', 100, null);
$db->exec("UPDATE m3_releases SET status = 'superseded' WHERE generation = " . jcG($db, 1));
$global = jrnControlGlobal($db);
jc($global['overall'] === 'mixed' && $global['on'] === null, 'off in one channel and on in another reads as mixed');
$mixedRow = array_values(array_filter(jrnControlStatus($db)['journeys'], fn ($r) => $r['id'] === 'ramadan-v2'))[0];
jc($mixedRow['state'] === 'live' && str_contains($mixedRow['reason'], 'بعض القنوات'), 'a mixed switch pauses nothing but tells the owner');
// Off everywhere (published), including an emergency disable.
$db->exec("UPDATE m3_releases SET status = 'superseded' WHERE generation = " . jcG($db, 2));
jcRelease($db, 4, 'dev', 'android', true, true);
$global = jrnControlGlobal($db);
jc($global['overall'] === 'off' && $global['targets'][0]['source'] === 'emergency' || $global['targets'][1]['source'] === 'emergency', 'an emergency disable inside a published release reads as off');
$paused = jrnControlStatus($db);
jc(jcState($paused, 'ramadan-v2') === 'paused_global' && jcState($paused, 'gamma-four') === 'off', 'published off pauses what was live and leaves the rest as chosen');
jc(array_map(fn ($i) => jcBody($db, $i), ['ramadan-v2', 'alpha-two', 'beta-three', 'gamma-four', 'delta-five']) === $before, 'the pause rewrites no journey setting');
// The draft changing does not matter; a published rollback does.
jcDraftM3($db, true);
jc(jcState(jrnControlStatus($db), 'ramadan-v2') === 'paused_global', 'a draft that turns journeys back on does not unpause anything until it is published');
$db->exec("UPDATE m3_releases SET status = 'revoked' WHERE generation IN (" . jcGs($db, [3, 4]) . ")");
jcRelease($db, 5, 'play', 'android', true, false, 'published', 100);
jcRelease($db, 6, 'dev', 'android', true, false);
jc(jrnControlGlobal($db)['overall'] === 'on' && jcState(jrnControlStatus($db), 'ramadan-v2') === 'live', 'a published rollback (older releases revoked, new ones on) restores exactly the chosen ones');
jc(jcState(jrnControlStatus($db), 'delta-five') === 'live' && jcState(jrnControlStatus($db), 'gamma-four') === 'off', 'only the chosen journeys came back');
// Untrustworthy evidence reads as unknown: tampered payload, expired manifest.
$db->exec("UPDATE m3_releases SET status = 'superseded' WHERE generation IN (" . jcGs($db, [5, 6]) . ")");
jcRelease($db, 7, 'play', 'android', true, false, 'published', 0, null, null, true);
jc(jrnControlGlobal($db)['overall'] === 'unknown' && jrnControlGlobal($db)['targets'][0]['source'] === 'integrity', 'a published release whose payload no longer matches its hash is not trusted');
$db->exec("UPDATE m3_releases SET status = 'revoked' WHERE generation = " . jcG($db, 7));
jcRelease($db, 8, 'play', 'android', false, false, 'published', 0, null, time() + 600);
$later = time() + 3600;
jc(jrnControlGlobal($db, $later)['overall'] === 'unknown' && jrnControlGlobal($db, $later)['targets'][0]['source'] === 'expired', 'an expired release is unknown, not off');
jc(jrnControlGlobal($db, $later)['overall'] === 'unknown' && jcState(jrnControlStatus($db, $later), 'ramadan-v2') === 'live', 'unknown never pauses');
// Different builds of one channel: the latest published generation per channel/platform decides.
$db->exec("UPDATE m3_releases SET status = 'revoked' WHERE generation = " . jcG($db, 8));
jcRelease($db, 9, 'play', 'android', true, false, 'published', 0, 99);
jcRelease($db, 10, 'play', 'web', false, false, 'published', 0, null);
$global = jrnControlGlobal($db);
jc($global['overall'] === 'mixed' && count($global['targets']) === 2 && $global['targets'][0]['maxBuild'] === 99, 'the build range of each published release is reported');
$db->exec("UPDATE m3_releases SET status = 'revoked' WHERE generation IN (" . jcGs($db, [9, 10]) . ")");
jcRelease($db, 11, 'play', 'android', true, false);
jcRelease($db, 12, 'play', 'web', true, false);
jc(jrnControlGlobal($db)['overall'] === 'on', 'back to on for the rest of the tests');
$db->exec("DELETE FROM m3_drafts");

// ---- Draft: private, validated, owner only, stale-safe.
$live = jrnSettings($db, 'beta-three');
jcRejects(fn () => jrnControlDraftSave($db, $editor, 'beta-three', ['enabled' => false] + $live, jrnControlRevision($db, 'beta-three')), 'لمالك');
jcRejects(fn () => jrnControlDraftSave($db, $owner, JRN_TAFSIR_ID, ['enabled' => false] + $live, '0:default'), 'مفاتيحها المستقلة');
jcRejects(fn () => jrnControlDraftSave($db, $owner, 'no-such', ['enabled' => false] + $live, '0:default'), 'غير معروفة');
jcRejects(fn () => jrnControlDraftSave($db, $owner, 'beta-three', ['enabled' => false] + $live, '99999:deadbeef'), 'تغيّرت إعدادات');
jcRejects(fn () => jrnControlDraftSave($db, $owner, 'beta-three', ['availableFrom' => '2027-02-30'] + $live, jrnControlRevision($db, 'beta-three')), 'real day');
jcRejects(fn () => jrnControlDraftSave($db, $owner, 'beta-three', ['availableFrom' => '2027-05-01', 'availableUntil' => '2027-04-01'] + $live, jrnControlRevision($db, 'beta-three')), 'before availableFrom');
jcRejects(fn () => jrnControlDraftSave($db, $owner, 'beta-three', ['homePriority' => 1000] + $live, jrnControlRevision($db, 'beta-three')), '0 to 999');
jc(jcBody($db, 'beta-three') === $before[2], 'refused drafts changed nothing');
jcSave($db, $owner, 'beta-three', ['homeVisible' => false] + $live);
jc(jcBody($db, 'beta-three') === $before[2] && jcListed($db) === ['alpha-two', 'beta-three', 'delta-five', 'ramadan-v2'] && catalogJson(jrnPublicPayload($db, 'journeys', [])) === $feedBefore,
    'saving a draft changes neither the stored settings nor the feed (feed bytes identical)');
jc(array_values(array_filter(jrnControlStatus($db)['journeys'], fn ($r) => $r['id'] === 'beta-three'))[0]['draft'] === true, 'status shows that a draft is waiting');

// ---- Hide from Home only: still listed, only the Home flag moves, nobody else changes.
$preview = jrnControlPreview($db, $owner, 'apply', 'beta-three', null);
jc($preview['confirmation'] !== null && $preview['simulation']['simulation']['diff']['beta-three']['change'] === 'changes_home_or_order'
    && count($preview['simulation']['simulation']['diff']) === 1, 'the preview names exactly one change: Home visibility of that journey');
jc($preview['simulation']['facts']['downloadsDeleted'] === false && $preview['simulation']['facts']['progressDeleted'] === false, 'the preview states that downloads and progress are kept');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'apply', 'beta-three', $preview['confirmation']['token'], false), 'علامة التأكيد');
jcRejects(fn () => jrnControlConfirm($db, $editor, 'apply', 'beta-three', $preview['confirmation']['token'], true), 'لمالك');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'apply', 'beta-three', str_repeat('3', 48), true), 'غير معروفة');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'apply', 'alpha-two', $preview['confirmation']['token'], true), 'لا توجد مسودة');
jcRejects(fn () => jrnControlConfirm($db, ['id' => 9, 'role' => 'owner'], 'apply', 'beta-three', $preview['confirmation']['token'], true), 'مستخدمًا آخر');
jc(jcBody($db, 'beta-three') === $before[2], 'every refused confirmation left the settings alone');
$applied = jrnControlConfirm($db, $owner, 'apply', 'beta-three', $preview['confirmation']['token'], true);
jc($applied['applied'] === ['beta-three'] && jrnSettings($db, 'beta-three')['homeVisible'] === false && jrnSettings($db, 'beta-three')['enabled'] === true, 'only the Home flag moved');
jc(jcBody($db, 'alpha-two') === $legacy['alpha-two'] && jcBody($db, 'ramadan-v2') === $legacy['ramadan-v2'], 'the other journeys stayed byte-identical');
jc(jcListed($db) === ['alpha-two', 'beta-three', 'delta-five', 'ramadan-v2'], 'it is still in the journeys list');
$row = array_values(array_filter(jrnControlStatus($db)['journeys'], fn ($r) => $r['id'] === 'beta-three'))[0];
jc($row['listed'] === true && $row['homeListed'] === false && $row['draft'] === false, 'listed in the journeys pages, not on Home');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'apply', 'beta-three', $preview['confirmation']['token'], true), 'لا توجد مسودة');

// ---- Stale: a change after the preview kills the confirmation.
$live = jrnSettings($db, 'alpha-two');
jcSave($db, $owner, 'alpha-two', ['enabled' => false] + $live);
$stale = jrnControlPreview($db, $owner, 'apply', 'alpha-two');
jrnSaveSettings($db, 'alpha-two', ['homePriority' => 21] + jrnSettings($db, 'alpha-two'), 'owner');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'apply', 'alpha-two', $stale['confirmation']['token'], true), 'تغيّر');
$live = jrnSettings($db, 'alpha-two');
jcSave($db, $owner, 'alpha-two', ['enabled' => false] + $live);
$stale = jrnControlPreview($db, $owner, 'apply', 'alpha-two');
jrnWithdraw($db, 'alpha-two', true, 'owner');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'apply', 'alpha-two', $stale['confirmation']['token'], true), 'تغيّر شيء');
jc(jrnSettings($db, 'alpha-two')['enabled'] === true, 'a stale confirmation changed nothing');

// ---- Only this journey: Ramadan with two others on. The list of what stops is shown before, confirmed after.
$onlyPreview = jrnControlPreview($db, $owner, 'only', 'ramadan-v2');
$sim = $onlyPreview['simulation'];
jc($sim['ok'] && $sim['stops'] === ['beta-three', 'delta-five'] && $sim['simulation']['diff']['beta-three']['change'] === 'stops_listing' && !isset($sim['simulation']['diff']['alpha-two'])
    && !isset($sim['simulation']['diff']['ramadan-v2']), 'the preview lists exactly the journeys that will stop and nothing for Ramadan itself');
$beforeOnly = array_map(fn ($i) => jcBody($db, $i), ['ramadan-v2', 'alpha-two', 'beta-three', 'gamma-four', 'delta-five']);
$onlyApplied = jrnControlConfirm($db, $owner, 'only', 'ramadan-v2', $onlyPreview['confirmation']['token'], true);
jc($onlyApplied['stopped'] === ['beta-three', 'delta-five'] && $onlyApplied['downloadsDeleted'] === false && $onlyApplied['progressDeleted'] === false, 'the result lists what stopped and keeps downloads and progress');
jc(jcListed($db) === ['ramadan-v2'], 'after the confirmation only Ramadan is listed');
jc(jrnSettings($db, 'beta-three')['homePriority'] === 30 && jrnSettings($db, 'beta-three')['enabled'] === false && jrnSettings($db, 'beta-three')['homeVisible'] === false, 'stopped journeys keep every other choice');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'only', 'ramadan-v2', $onlyPreview['confirmation']['token'], true), 'استُخدم هذا التأكيد');
jcRejects(fn () => jrnControlPreview($db, $editor, 'only', 'beta-three'), 'لمالك');
$noRelease = jrnControlPreview($db, $owner, 'only', 'no-such');
jc(!$noRelease['simulation']['ok'] && $noRelease['confirmation'] === null, 'a journey that cannot be switched on gets no confirmation');
jc(!jrnControlPreview($db, $owner, 'only', 'alpha-two')['simulation']['ok'], 'a withdrawn journey cannot be switched on alone');

// Restore: the earlier state comes back, byte for byte, and it too needs a preview and a confirmation.
$history = jrnControlHistory($db, 'beta-three');
jc($history !== [] && $history[0]['action'] === 'control_only', 'the stop is in the history with what it replaced');
jc(jcBody($db, 'beta-three') !== $beforeOnly[2], 'beta-three is now stopped');
$restore = jrnControlPreview($db, $owner, 'restore', 'beta-three', $history[0]['event']);
jc($restore['simulation']['ok'] && $restore['simulation']['simulation']['diff']['beta-three']['change'] === 'starts_listing', 'the restore preview says the journey comes back');
$restoreSim = jrnControlPreview($db, $owner, 'restore', 'beta-three', 999999);
jc(!$restoreSim['simulation']['ok'] && str_contains(implode(' ', $restoreSim['simulation']['errors']), 'لا توجد حالة سابقة') && $restoreSim['confirmation'] === null, 'an unknown history entry gets no confirmation');
jrnControlConfirm($db, $owner, 'restore', 'beta-three', $restore['confirmation']['token'], true, $history[0]['event']);
jc(jcBody($db, 'beta-three') === $beforeOnly[2], 'the rollback reproduced the earlier stored settings byte for byte');
jc(in_array('beta-three', jcListed($db), true), 'and the journey is listed again');

// ---- All off, then back: no journey is deleted and the pages are simply empty.
foreach (['ramadan-v2', 'beta-three', 'delta-five'] as $id) {
    $live = jrnSettings($db, $id);
    jcSave($db, $owner, $id, ['enabled' => false] + $live);
    $p = jrnControlPreview($db, $owner, 'apply', $id);
    jrnControlConfirm($db, $owner, 'apply', $id, $p['confirmation']['token'], true);
}
jc(jcListed($db) === [] && jrnPublicPayload($db, 'journeys', [])['journeys'] === [], 'with every journey off the feed is empty');
jc(jrnPublicPayload($db, 'journey-session', ['journey' => 'ramadan-v2', 'session' => 'RAM-01']) === null, 'a stopped journey serves no session either');
jc(count(jrnList($db)) === 6 && jrnDefinition($db, 'ramadan-v2') !== null && jrnCurrentRelease($db, 'ramadan-v2') !== null, 'definitions and releases are all still there');

// ---- Window: a journey on, inside or outside its dates; legacy readers never read it.
$day = static fn (string $d): int => (int) strtotime($d . ' 12:00:00 UTC');
$live = jrnSettings($db, 'ramadan-v2');
jcSave($db, $owner, 'ramadan-v2', ['enabled' => true, 'availableFrom' => '2027-02-01', 'availableUntil' => '2027-03-30'] + $live);
$p = jrnControlPreview($db, $owner, 'apply', 'ramadan-v2', null, $day('2027-01-15'));
jc($p['simulation']['simulation']['diff'] === [], 'on today but outside its window: the preview says nothing changes yet');
jrnControlConfirm($db, $owner, 'apply', 'ramadan-v2', $p['confirmation']['token'], true, null, $day('2027-01-15'));
jc(jcListed($db, $day('2027-01-31')) === [] && jcListed($db, $day('2027-02-01')) === ['ramadan-v2'] && jcListed($db, $day('2027-03-30')) === ['ramadan-v2']
    && jcListed($db, $day('2027-03-31')) === [], 'the window includes both end days');
jc(jcState(jrnControlStatus($db, $day('2027-01-31')), 'ramadan-v2') === 'outside_window' && jcState(jrnControlStatus($db, $day('2027-02-10')), 'ramadan-v2') === 'live', 'status tells outside from inside');
jc(jrnPublicPayload($db, 'journeys', [], $day('2027-02-10'))['journeys'][0]['definition']['id'] === 'ramadan-v2', 'inside the window the feed row is the normal one');
jc(!str_contains(catalogJson(jrnPublicPayload($db, 'journeys', [], $day('2027-02-10'))), 'availableFrom'), 'the window never reaches a reader: the server decides');

// ---- Publishing after an explicit choice leaves the choice; before it, the older behaviour stays.
$id = 'zeta-seven';
jiImport($db, str_replace(['synthetic-third', 'S-0'], [$id, 'ZET-0'], jiPackage(['S-01' => 'a', 'S-02' => 'b', 'S-03' => 'c'])));
putenv('MADAR_JOURNEYS_ADMIN=1');
$pick = ['ZET-01', 'ZET-02', 'ZET-03'];
$qp = reviewQueuePreview($db, $owner, ['kind' => 'journey', 'journey' => $id, 'stamp' => reviewJourneyStamp($db, $id), 'picked' => $pick, 'note' => 'test', 'confirmed' => 'yes']);
jc($qp['confirmation'] !== null, 'queue preview ok: ' . implode(' ', $qp['simulation']['errors']));
reviewSelection($db, $owner, ['kind' => 'journey', 'journey' => $id, 'stamp' => reviewJourneyStamp($db, $id), 'picked' => $pick, 'note' => 'test', 'decision' => 'publish', 'confirmed' => 'yes', 'm4_token' => $qp['confirmation']['token']]);
jc(jrnSettings($db, $id)['enabled'] === true && jrnSettings($db, $id)['homeVisible'] === true && !str_contains((string) jcBody($db, $id), 'explicit'), 'before any explicit choice, publishing still switches the journey on, as before');
$live = jrnSettings($db, $id);
jcSave($db, $owner, $id, ['enabled' => false] + $live);
$p = jrnControlPreview($db, $owner, 'apply', $id);
jrnControlConfirm($db, $owner, 'apply', $id, $p['confirmation']['token'], true);
$qp = reviewQueuePreview($db, $owner, ['kind' => 'journey', 'journey' => $id, 'stamp' => reviewJourneyStamp($db, $id), 'picked' => [], 'note' => 'again', 'confirmed' => 'yes']);
jc($qp['confirmation'] !== null, 'second queue preview ok: ' . implode(' ', $qp['simulation']['errors']));
$msg = reviewSelection($db, $owner, ['kind' => 'journey', 'journey' => $id, 'stamp' => reviewJourneyStamp($db, $id), 'picked' => [], 'note' => 'again', 'decision' => 'publish', 'confirmed' => 'yes', 'm4_token' => $qp['confirmation']['token']]);
jc(jrnSettings($db, $id)['enabled'] === false && str_contains($msg, 'بقيت خيارات'), 'after an explicit choice, publishing again leaves the journey off');
putenv('MADAR_JOURNEYS_ADMIN');

// ---- Cover: must be a real approved media item of that journey.
$live = jrnSettings($db, 'ramadan-v2');
jcSave($db, $owner, 'ramadan-v2', ['cover' => '/journey-media/ramadan-v2/missing.webp'] + $live);
$bad = jrnControlPreview($db, $owner, 'apply', 'ramadan-v2', null, $day('2027-02-10'));
jc(!$bad['simulation']['ok'] && $bad['confirmation'] === null && str_contains(implode(' ', $bad['simulation']['errors']), 'الغلاف'), 'an asset that cannot load blocks the confirmation');
jrnControlDraftDiscard($db, $owner, 'ramadan-v2', jrnControlDraftToken(jrnControlDraft($db, 'ramadan-v2')));
$cancelPreview = jrnControlPreview($db, $owner, 'only', 'delta-five');
jc(jrnControlCancel($db, $owner, $cancelPreview['confirmation']['token']) === true, 'cancel');
jcRejects(fn () => jrnControlConfirm($db, $owner, 'only', 'delta-five', $cancelPreview['confirmation']['token'], true), 'أُلغيت');

// ---- Tafsir keeps its own switches; the schema addition is repeatable and drops cleanly.
$tafsirPreview = jrnControlPreview($db, $owner, 'only', JRN_TAFSIR_ID);
jc(!$tafsirPreview['simulation']['ok'] && $tafsirPreview['confirmation'] === null, 'the Tafsir Journey cannot be switched from here');
jrnControlRollbackSchema($db);
jc((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'journey_setting_drafts'")->fetchColumn() === 0, 'rolling back the schema removes only the draft table');
jrnControlMigrate($db);
jc(jrnDefinition($db, 'ramadan-v2') !== null && jrnSettings($db, 'ramadan-v2')['availableFrom'] === '2027-02-01', 'and the journeys and their settings are untouched by it');
// ---- Release and withdrawal go through the same preview; the trial writes nothing and shows both readers by id.
$id = 'eta-eight';
jiImport($db, str_replace(['synthetic-third', 'S-0'], [$id, 'ETA-0'], jiPackage(['S-01' => 'a', 'S-02' => 'b', 'S-03' => 'c'])));
jrnSaveSettings($db, $id, ['enabled' => true, 'homeVisible' => true, 'homePriority' => 60, 'offline' => true, 'cover' => null], 'owner');
foreach (jrnSessionHeads($db, $id) as $sid => $head) jrnRecordDecision($db, $id, 'session', $sid, $head['revision'], $head['hash'], 'approved', '', 'owner');
$revision = jrnDefinition($db, $id)['revision'];
$snapshotBefore = jrnControlFeedSnapshot($db);
$releaseBefore = (int) $db->query('SELECT COUNT(*) FROM journey_releases')->fetchColumn();
$eventsBefore = (int) $db->query('SELECT COUNT(*) FROM journey_events')->fetchColumn();
$rp = jrnControlReleasePreview($db, $owner, 'release', $id, $revision);
jc($rp['simulation']['ok'] && $rp['simulation']['diff']['journeys'][$id]['change'] === 'starts_listing'
    && array_keys($rp['simulation']['diff']['sessions']) === ["$id/ETA-01", "$id/ETA-02", "$id/ETA-03"], 'the release preview shows the journey and its three sessions appearing, by id');
jc($rp['simulation']['diff']['sessions']["$id/ETA-01"]['oldReader']['after']['ar'] === ['overview'] && $rp['simulation']['diff']['sessions']["$id/ETA-01"]['newReader']['after']['en'] === ['overview'],
    'each session says what an older and a newer reader will read');
jc((int) $db->query('SELECT COUNT(*) FROM journey_releases')->fetchColumn() === $releaseBefore && (int) $db->query('SELECT COUNT(*) FROM journey_events')->fetchColumn() === $eventsBefore
    && jrnControlFeedSnapshot($db) === $snapshotBefore && !$db->inTransaction(), 'previewing a release wrote nothing and left no open transaction');
jcRejects(fn () => jrnControlReleaseConfirm($db, $owner, 'release', $id, $revision, $rp['confirmation']['token'], false), 'علامة التأكيد');
jcRejects(fn () => jrnControlReleaseConfirm($db, $owner, 'withdraw', $id, $revision, $rp['confirmation']['token'], true), 'تخص تغييرًا آخر');
jcRejects(fn () => jrnControlReleaseConfirm($db, $owner, 'release', $id, $revision, str_repeat('9', 48), true), 'غير معروفة');
// A review decision after the preview is a change in what the owner saw.
$head = jrnSessionHeads($db, $id)['ETA-01'];
jrnRecordDecision($db, $id, 'session', 'ETA-01', $head['revision'], $head['hash'], 'changes_requested', 'x', 'owner');
jcRejects(fn () => jrnControlReleaseConfirm($db, $owner, 'release', $id, $revision, $rp['confirmation']['token'], true), 'تغيّر شيء');
$blocked = jrnControlReleasePreview($db, $owner, 'release', $id, $revision);
jc(!$blocked['simulation']['ok'] && $blocked['confirmation'] === null && str_contains(implode(' ', $blocked['simulation']['errors']), 'Not ready'), 'a journey with an open item gets no confirmation');
jrnRecordDecision($db, $id, 'session', 'ETA-01', $head['revision'], $head['hash'], 'approved', '', 'owner');
$rp = jrnControlReleasePreview($db, $owner, 'release', $id, $revision);
$done = jrnControlReleaseConfirm($db, $owner, 'release', $id, $revision, $rp['confirmation']['token'], true);
jc($done['released'] === true && in_array($id, jcListed($db), true) && $done['deployed'] === false, 'the confirmed release goes live and deploys nothing else');
jcRejects(fn () => jrnControlReleaseConfirm($db, $owner, 'release', $id, $revision, $rp['confirmation']['token'], true), 'استُخدم هذا التأكيد');
$wp = jrnControlReleasePreview($db, $owner, 'withdraw', $id, $revision);
jc($wp['simulation']['diff']['journeys'][$id]['change'] === 'stops_listing' && count($wp['simulation']['diff']['sessions']) === 3, 'the withdrawal preview shows exactly what disappears');
jc(jrnControlCancel($db, $owner, $wp['confirmation']['token']), 'cancelled');
jcRejects(fn () => jrnControlReleaseConfirm($db, $owner, 'withdraw', $id, $revision, $wp['confirmation']['token'], true), 'أُلغيت');
jc(in_array($id, jcListed($db), true), 'cancel left the journey listed');
$wp = jrnControlReleasePreview($db, $owner, 'withdraw', $id, $revision);
jrnControlReleaseConfirm($db, $owner, 'withdraw', $id, $revision, $wp['confirmation']['token'], true);
jc(!in_array($id, jcListed($db), true) && jrnSettings($db, $id)['enabled'] === true && jrnDefinition($db, $id) !== null, 'withdrawn: not listed, and its choices and drafts are kept');
// The diff reports a lesson only the newer reader reads.
$before = ['journeys' => [], 'sessions' => ['j/S' => ['hash' => 'a', 'oldReaderKinds' => ['ar' => ['overview'], 'en' => []], 'newReaderKinds' => ['ar' => ['overview'], 'en' => []]]]];
$after = ['journeys' => [], 'sessions' => ['j/S' => ['hash' => 'b', 'oldReaderKinds' => ['ar' => ['overview'], 'en' => []], 'newReaderKinds' => ['ar' => ['overview', 'lesson'], 'en' => []]]]];
$d = jrnControlSnapshotDiff($before, $after)['sessions']['j/S'];
jc($d['change'] === 'changed' && $d['oldReader']['before'] === $d['oldReader']['after'] && $d['newReader']['after']['ar'] === ['overview', 'lesson'], 'a lesson shows as a change only for the newer reader');

echo "journeys control: all checks passed\n";
