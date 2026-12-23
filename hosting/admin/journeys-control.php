<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';

/*
 * Journey availability control (M4-03 / M4-J1, M4-J2).
 *
 * What exists today, and where each switch lives:
 *  - Global: the "journeys" feature flag of the signed M3 release (features.flags.journeys, or an emergency disable).
 *    It is read by the app (AppFeature.journeys) and hides every journey; this server never rewrites it here.
 *  - Per journey: journey_settings (enabled, homeVisible, homePriority, offline, cover), read by jrnStageBundle(),
 *    which is the only source of the public feed. A journey is listed only when it has a standing release, is
 *    enabled, every session is still approved, and (new) today is inside its optional availability window.
 *  - The Tafsir Journey has its own switches in the app build and its own admin section; nothing here changes it.
 *  - Bulk activation, found before the fix: reviewJourneySelection() with "publish" writes enabled=true and
 *    homeVisible=true for the journey it publishes. It never touched other journeys. It keeps doing that until the
 *    owner makes the first explicit availability choice (settings.explicit), after which publishing leaves them alone.
 *
 * Everything below works on a private draft. Applying it, switching "only this journey" and restoring an earlier
 * state each need the M4-PRE preview and a single-use confirmation. No journey, download or progress is deleted by
 * any of it: the app keeps downloads and progress locally, and a stopped journey only stops being listed.
 */

const JRN_CONTROL_DOMAIN = 'journeys.control';
const JRN_CONTROL_RENDERER = 'journeys-control/1';
const JRN_CONTROL_ACTIONS = ['jrn_control_draft', 'jrn_control_discard', 'jrn_control_apply', 'jrn_control_only_apply',
    'jrn_control_restore_apply', 'jrn_control_cancel'];
const JRN_CONTROL_PREVIEW_ACTIONS = ['jrn_control_preview', 'jrn_control_only_preview', 'jrn_control_restore_preview'];

function jrnControlMigrate(PDO $db): void
{
    jrnMigrate($db);
    $db->exec('CREATE TABLE IF NOT EXISTS journey_setting_drafts (
        journey_id TEXT PRIMARY KEY,
        body TEXT NOT NULL,
        base_updated_at INTEGER NOT NULL,
        actor TEXT NOT NULL,
        updated_at INTEGER NOT NULL
    )');
    // M4-R04: a draft is checked against the exact settings revision it was written from (never a second-resolution
    // clock) and carries its own revision, so two windows cannot overwrite each other's draft unseen.
    $columns = array_column($db->query('PRAGMA table_info(journey_setting_drafts)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('base_revision', $columns, true)) $db->exec("ALTER TABLE journey_setting_drafts ADD COLUMN base_revision TEXT NOT NULL DEFAULT ''");
    if (!in_array('revision', $columns, true)) $db->exec('ALTER TABLE journey_setting_drafts ADD COLUMN revision INTEGER NOT NULL DEFAULT 1');
    // M4-R05: every draft has a permanent identity of its own (one per lifecycle: created, saved, then discarded or applied).
    // The revision counts saves inside one lifecycle; the identity is never reused, so a window holding an old draft can
    // neither delete nor overwrite a newer draft that happens to sit at the same revision number.
    if (!in_array('draft_id', $columns, true)) $db->exec("ALTER TABLE journey_setting_drafts ADD COLUMN draft_id TEXT NOT NULL DEFAULT ''");
    $db->exec('CREATE TABLE IF NOT EXISTS journey_draft_lifecycles (
        draft_id TEXT PRIMARY KEY,
        journey_id TEXT NOT NULL,
        created_by TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        ended_at INTEGER,
        ended_by TEXT,
        ended_reason TEXT
    )');
    $orphans = $db->query("SELECT journey_id, actor, updated_at FROM journey_setting_drafts WHERE draft_id = ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($orphans as $row) {
        $id = bin2hex(random_bytes(8));
        $db->prepare('UPDATE journey_setting_drafts SET draft_id = ? WHERE journey_id = ? AND draft_id = ?')->execute([$id, $row['journey_id'], '']);
        $db->prepare('INSERT INTO journey_draft_lifecycles(draft_id, journey_id, created_by, created_at) VALUES (?,?,?,?)')->execute([$id, $row['journey_id'], $row['actor'], (int) $row['updated_at']]);
    }
}

/**
 * The exact revision of one journey's saved settings: the id of the last settings write in the append-only event
 * log (strictly increasing, so two writes in the same second still differ and A to B to A is still a change) plus a
 * hash of the stored bytes. "0:default" means the journey has never been written.
 */
function jrnControlRevision(PDO $db, string $journeyId): string
{
    jrnMigrate($db);
    $event = $db->prepare("SELECT COALESCE(MAX(id), 0) FROM journey_events WHERE journey_id = ? AND action = 'settings'");
    $event->execute([$journeyId]);
    $stored = $db->prepare('SELECT body FROM journey_settings WHERE journey_id = ?');
    $stored->execute([$journeyId]);
    $body = $stored->fetchColumn();
    return (int) $event->fetchColumn() . ':' . ($body === false ? 'default' : substr(hash('sha256', (string) $body), 0, 16));
}

/** The drop for the isolated-database rollback test: only what M4-J1/J2 added. */
function jrnControlRollbackSchema(PDO $db): void
{
    $db->exec('DROP TABLE IF EXISTS journey_setting_drafts');
    $db->exec('DROP TABLE IF EXISTS journey_draft_lifecycles');
}

/**
 * What a published M3 release says about the journeys switch, or "unknown" when it cannot be trusted. The evidence is
 * the signed release itself, and it is judged by the SAME rules the app feed applies (m3ReleaseEligibility: exact
 * manifest, manifest hash, canonical form, target and build range, payload hash, signing key and signature, expiry,
 * payload validation). A release that the feed would refuse to serve is never evidence, whatever else it contains;
 * it is checked at both ends of its build range, so a manifest whose range disagrees with the row is caught too.
 *
 * @return array{state: string, source: string, channel: string, platform: string, renderer: string, generation: int, minBuild: int, maxBuild: ?int}
 */
function jrnControlReleaseSwitch(PDO $db, array $row, int $now): array
{
    $target = ['channel' => (string) $row['channel'], 'platform' => (string) $row['platform'], 'renderer' => (string) $row['renderer'],
        'generation' => (int) $row['generation'], 'minBuild' => (int) $row['min_app_build'],
        'maxBuild' => $row['max_app_build'] === null ? null : (int) $row['max_app_build']];
    $unknown = static fn (string $why): array => ['state' => 'unknown', 'source' => $why] + $target;
    $payloadJson = (string) $row['payload_json'];
    // The rules live in m3.php, which the admin entry loads. Without them nothing can be proven, so nothing is claimed.
    if (!function_exists('m3ReleaseEligibility')) return $unknown('no_rules');
    $edges = [$target['minBuild']] + ($target['maxBuild'] === null ? [] : [1 => $target['maxBuild']]);
    foreach ($edges as $build) {
        try {
            $verdict = m3ReleaseEligibility($db, $row, ['channel' => $target['channel'], 'platform' => $target['platform'], 'renderer' => $target['renderer'],
                'build' => $build, 'schema' => (int) ($row['schema_version'] ?? 1)], $now);
        } catch (Throwable) {
            $verdict = ['eligible' => false, 'reason' => 'invalid'];
        }
        if (($verdict['eligible'] ?? false) !== true) {
            $reason = (string) ($verdict['reason'] ?? 'invalid');
            $source = match (true) {
                $reason === 'expired' => 'expired',
                in_array($reason, ['payload_hash', 'payload_integrity', 'payload'], true) => 'integrity',
                str_starts_with($reason, 'manifest') => 'manifest',
                default => 'ineligible',
            };
            return ['m3Reason' => $reason] + $unknown($source);
        }
    }
    $payload = json_decode($payloadJson, true);
    $features = is_array($payload) ? ($payload['features'] ?? null) : null;
    if (!is_array($features) || !is_array($features['flags'] ?? null) || !is_array($features['emergencyDisabled'] ?? null)) return $unknown('unreadable');
    if (in_array('journeys', $features['emergencyDisabled'], true)) return ['state' => 'off', 'source' => 'emergency'] + $target;
    if (!array_key_exists('journeys', $features['flags']) || !is_bool($features['flags']['journeys'])) return $unknown('no_flag');
    return ['state' => $features['flags']['journeys'] ? 'on' : 'off', 'source' => 'flag'] + $target;
}

/**
 * The global journeys switch as readers actually get it: one entry per channel, platform and compatible build range
 * of the published M3 releases, kept apart from the M3 draft (which is only an intention until it is published).
 * Nothing published, or nothing trustworthy, reads as "unknown" and never as "on".
 *
 * @return array{overall: string, on: ?bool, known: bool, targets: list<array>, draft: array, reason: string}
 */
function jrnControlGlobal(PDO $db, ?int $now = null): array
{
    $now ??= time();
    $targets = [];
    $reason = '';
    try {
        $rows = $db->query("SELECT * FROM m3_releases WHERE status = 'published' ORDER BY channel, platform, renderer, generation DESC")->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['channel'] . '/' . $row['platform'] . '/' . $row['renderer'];
            if (isset($seen[$key])) continue;   // the latest published generation of a target is the one in force
            $seen[$key] = true;
            $targets[] = jrnControlReleaseSwitch($db, $row, $now);
        }
        if ($targets === []) $reason = 'لا يوجد إصدار M3 منشور؛ لا دليل موثوقًا على حالة المفتاح العام.';
    } catch (Throwable) {
        $reason = 'تعذّرت قراءة إصدارات M3 المنشورة؛ حالة المفتاح العام غير معروفة.';
    }
    $states = array_unique(array_column($targets, 'state'));
    if ($targets === [] || in_array('unknown', $states, true)) $overall = 'unknown';
    elseif ($states === ['on']) $overall = 'on';
    elseif ($states === ['off']) $overall = 'off';
    else $overall = 'mixed';
    if ($overall === 'unknown' && $reason === '') $reason = 'إصدار منشور واحد على الأقل لا يمكن الوثوق بقراءته (منتهي أو تالف).';
    if ($overall === 'mixed') $reason = 'المفتاح متوقف في بعض القنوات أو الإصدارات وليس في غيرها.';
    return ['overall' => $overall, 'on' => $overall === 'on' ? true : ($overall === 'off' ? false : null), 'known' => $overall !== 'unknown',
        'targets' => $targets, 'draft' => jrnControlGlobalDraft($db, $overall), 'reason' => $reason];
}

/**
 * The M3 draft's intention for the journeys switch, never the live state. [differs] says the draft would change
 * what is published once someone publishes it (null when either side is unknown).
 *
 * @return array{present: bool, revision: ?int, on: ?bool, source: string, differs: ?bool}
 */
function jrnControlGlobalDraft(PDO $db, string $published): array
{
    $none = ['present' => false, 'revision' => null, 'on' => null, 'source' => 'none', 'differs' => null];
    try {
        $row = $db->query('SELECT revision, body FROM m3_drafts WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return $none;
    }
    if ($row === false) return $none;
    $body = json_decode((string) $row['body'], true);
    $features = is_array($body) ? ($body['features'] ?? null) : null;
    if (!is_array($features)) return ['present' => true, 'revision' => (int) $row['revision']] + $none;
    $flags = is_array($features['flags'] ?? null) ? $features['flags'] : [];
    $emergency = is_array($features['emergencyDisabled'] ?? null) ? $features['emergencyDisabled'] : [];
    if (in_array('journeys', $emergency, true)) { $on = false; $source = 'emergency'; }
    elseif (array_key_exists('journeys', $flags) && is_bool($flags['journeys'])) { $on = $flags['journeys']; $source = 'flag'; }
    else { $on = null; $source = 'default'; }
    $differs = $on === null || !in_array($published, ['on', 'off'], true) ? null : ($on !== ($published === 'on'));
    return ['present' => true, 'revision' => (int) $row['revision'], 'on' => $on, 'source' => $source, 'differs' => $differs];
}

/** A compact, comparable summary of the published switch, used in the M4-PRE fingerprint. The draft is not part of it. */
function jrnControlGlobalFingerprint(array $global): array
{
    return ['overall' => $global['overall'], 'targets' => array_map(static fn (array $t): array => [$t['channel'], $t['platform'], $t['renderer'],
        $t['generation'], $t['state'], $t['source']], $global['targets'])];
}

/** The effective state of every journey and, when it is not live, the reason. Reads only. */
function jrnControlStatus(PDO $db, ?int $now = null): array
{
    jrnControlMigrate($db);
    $global = jrnControlGlobal($db, $now);
    $feed = [];
    // The public feed code is loaded on first use: pages that never preview anything do not need it.
    if (!function_exists('jrnPublicPayload')) require_once __DIR__ . '/journeys-public.php';
    foreach (jrnPublicPayload($db, 'journeys', [], $now)['journeys'] as $row) $feed[$row['id']] = $row;
    $bundle = jrnStageBundle($db, $now);
    $held = [];
    foreach ($bundle['held'] as $item) $held[$item['journeyId']] = ($held[$item['journeyId']] ?? 0) + 1;
    $rows = [];
    foreach (jrnList($db) as $journey) {
        $id = $journey['id'];
        if ($id === JRN_TAFSIR_ID) {
            $rows[] = ['id' => $id, 'title' => $journey['title'], 'kind' => 'tafsir', 'state' => 'independent',
                'reason' => 'رحلة التفسير لها مفاتيحها وقسمها المستقل ولا تتأثر بهذه الإعدادات.', 'listed' => false, 'homeListed' => false,
                'settings' => null, 'draft' => false];
            continue;
        }
        $settings = jrnSettings($db, $id);
        $release = jrnCurrentRelease($db, $id);
        $state = 'live';
        $reason = 'تظهر في قائمة الرحلات' . ($settings['homeVisible'] ? ' وفي الرئيسية.' : ' ولا تظهر في الرئيسية.');
        if ($release === null) { $state = 'not_released'; $reason = 'لم تُنشر بعد، أو سُحبت.'; }
        elseif (!$settings['enabled']) { $state = 'off'; $reason = 'موقوفة بقرارك.'; }
        elseif (!jrnWithinWindow($settings, $now)) { $state = 'outside_window'; $reason = 'خارج فترة الإتاحة التي حددتها.'; }
        elseif (!isset($feed[$id])) {
            $state = 'held';
            $reason = ($held[$id] ?? 0) > 0 ? 'جلسة أو أكثر لم تعد معتمدة فحُجبت الرحلة كلها.' : 'لا تُعرض الآن لأن الخلاصة لا تحتوي كل جلساتها.';
        }
        if ($global['overall'] === 'off' && $state === 'live') {
            $state = 'paused_global';
            $reason = 'المفتاح العام للرحلات متوقف في كل الإصدارات المنشورة. اختياراتك محفوظة وتعود كما هي عند تشغيله.';
        } elseif ($global['overall'] === 'mixed' && $state === 'live') {
            $reason .= ' (المفتاح العام متوقف في بعض القنوات أو الإصدارات فلن تصل إليها.)';
        } elseif ($global['overall'] === 'unknown' && $state === 'live') {
            $reason .= ' (حالة المفتاح العام غير معروفة: لا يوجد إصدار منشور موثوق.)';
        }
        $rows[] = ['id' => $id, 'title' => $journey['title'], 'kind' => 'remote', 'state' => $state, 'reason' => $reason,
            'listed' => isset($feed[$id]), 'homeListed' => isset($feed[$id]) && $settings['homeVisible'] && $global['overall'] !== 'off',
            'settings' => $settings, 'draft' => jrnControlDraft($db, $id) !== null];
    }
    return ['global' => $global, 'journeys' => $rows];
}

/** @return array{body: array, draftId: string, baseRevision: string, revision: int, actor: string, updatedAt: int}|null */
function jrnControlDraft(PDO $db, string $journeyId): ?array
{
    jrnControlMigrate($db);
    $query = $db->prepare('SELECT body, draft_id, base_revision, revision, actor, updated_at FROM journey_setting_drafts WHERE journey_id = ?');
    $query->execute([$journeyId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ['body' => qtjReadJson($row['body']), 'draftId' => (string) $row['draft_id'], 'baseRevision' => (string) $row['base_revision'],
        'revision' => (int) $row['revision'], 'actor' => $row['actor'], 'updatedAt' => (int) $row['updated_at']];
}

/**
 * What a window must hand back to save, discard or apply the draft it was looking at: the draft's permanent identity and
 * its revision, or '' when it saw no draft. A draft that was discarded and written again has a new identity, so the old
 * token never matches it, whatever its content or revision number.
 */
function jrnControlDraftToken(?array $draft): string
{
    return $draft === null ? '' : $draft['draftId'] . ':' . $draft['revision'];
}

/** Ends a draft's lifecycle (discarded or applied) and kills every confirmation issued for it. Call inside the write transaction. */
function jrnControlDraftEnd(PDO $db, string $journeyId, string $draftId, string $actor, string $reason, ?int $now = null): void
{
    $db->prepare('UPDATE journey_draft_lifecycles SET ended_at = ?, ended_by = ?, ended_reason = ? WHERE draft_id = ? AND ended_at IS NULL')
        ->execute([$now ?? time(), $actor, $reason, $draftId]);
    $db->prepare('DELETE FROM journey_setting_drafts WHERE journey_id = ? AND draft_id = ?')->execute([$journeyId, $draftId]);
    m4PreviewRevokeSubject($db, JRN_CONTROL_DOMAIN, jrnControlSubject('apply', $journeyId), $now);
}

function jrnControlOwner(array $user): string
{
    if (($user['role'] ?? null) !== 'owner') throw new InvalidArgumentException('هذا الإجراء متاح لمالك الموقع فقط.');
    return 'user:' . (int) ($user['id'] ?? 0);
}

function jrnControlRemote(PDO $db, string $journeyId): void
{
    if ($journeyId === JRN_TAFSIR_ID) throw new InvalidArgumentException('رحلة التفسير لها مفاتيحها المستقلة ولا تُدار من هنا.');
    if (jrnDefinition($db, $journeyId) === null) throw new InvalidArgumentException('رحلة غير معروفة.');
}

/**
 * Save the proposed settings of one journey as a private draft. Nothing live changes. The draft remembers which
 * saved settings it was written against, so a change made by someone else in between is refused later.
 */
function jrnControlDraftSave(PDO $db, array $user, string $journeyId, array $raw, string $baseRevision, string $expectedDraft = ''): array
{
    jrnControlOwner($user);
    jrnControlMigrate($db);
    jrnControlRemote($db, $journeyId);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $saved = jrnControlDraftWrite($db, $user, $journeyId, $raw, $baseRevision, $expectedDraft);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    return $saved;
}

/** The writing itself, for a caller that already holds the write transaction (the media centre changes several drafts at once). */
function jrnControlDraftWrite(PDO $db, array $user, string $journeyId, array $raw, string $baseRevision, string $expectedDraft): array
{
    $actor = jrnControlOwner($user);
    jrnControlRemote($db, $journeyId);
    $live = jrnSettings($db, $journeyId);
    if (!hash_equals(jrnControlRevision($db, $journeyId), $baseRevision)) {
        throw new InvalidArgumentException('تغيّرت إعدادات هذه الرحلة وأنت تعدّل (من نافذة أخرى أو من إجراء آخر). أعد فتح الصفحة؛ لم يُحفظ شيء.');
    }
    $existing = jrnControlDraft($db, $journeyId);
    if (jrnControlDraftToken($existing) !== $expectedDraft) {
        throw new InvalidArgumentException('المسودة تغيّرت من نافذة أخرى بعد أن فتحتها. أعد فتح الصفحة لترى مسودتها قبل أن تكتب فوقها؛ لم يُحفظ شيء.');
    }
    // A form that does not carry the window leaves the window as it is; one that carries it empty clears it.
    $carry = array_intersect_key($live, ['availableFrom' => 1, 'availableUntil' => 1]);
    $body = jrnSettingsBody($journeyId, ['explicit' => true] + $raw + $carry);
    $revision = ($existing['revision'] ?? 0) + 1;
    if ($existing === null) {
        // A new lifecycle: a new permanent identity, never one that was used before.
        $draftId = bin2hex(random_bytes(8));
        $db->prepare('INSERT INTO journey_draft_lifecycles(draft_id, journey_id, created_by, created_at) VALUES (?,?,?,?)')->execute([$draftId, $journeyId, $actor, time()]);
        $db->prepare('INSERT INTO journey_setting_drafts(journey_id, body, base_updated_at, base_revision, revision, draft_id, actor, updated_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$journeyId, catalogJson($body), (int) ($live['updatedAt'] ?? 0), $baseRevision, $revision, $draftId, $actor, time()]);
    } else {
        $draftId = $existing['draftId'];
        $changed = $db->prepare('UPDATE journey_setting_drafts SET body = ?, base_updated_at = ?, base_revision = ?, revision = ?, actor = ?, updated_at = ? WHERE journey_id = ? AND draft_id = ? AND revision = ?');
        $changed->execute([catalogJson($body), (int) ($live['updatedAt'] ?? 0), $baseRevision, $revision, $actor, time(), $journeyId, $draftId, $existing['revision']]);
        if ($changed->rowCount() !== 1) throw new InvalidArgumentException('المسودة تغيّرت أثناء الحفظ. أعد فتح الصفحة؛ لم يُحفظ شيء.');
    }
    // Confirmations issued for an older state of this draft cannot be used any more.
    m4PreviewRevokeSubject($db, JRN_CONTROL_DOMAIN, jrnControlSubject('apply', $journeyId));
    return ['journeyId' => $journeyId, 'draft' => $body, 'draftRevision' => $revision, 'draftId' => $draftId, 'draftToken' => $draftId . ':' . $revision, 'live' => false];
}

/**
 * Throws a draft away. [$expectedDraft] is the token of the draft the window was looking at: a window that holds an older
 * draft (or none) cannot delete a newer one. Returns false when there was nothing to discard and the window expected nothing.
 */
function jrnControlDraftDiscard(PDO $db, array $user, string $journeyId, string $expectedDraft): bool
{
    $actor = jrnControlOwner($user);
    jrnControlMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $existing = jrnControlDraft($db, $journeyId);
        if (jrnControlDraftToken($existing) !== $expectedDraft) {
            throw new InvalidArgumentException('المسودة تغيّرت أو حُذفت من نافذة أخرى بعد أن فتحتها. أعد فتح الصفحة؛ لم يُحذف شيء.');
        }
        if ($existing !== null) jrnControlDraftEnd($db, $journeyId, $existing['draftId'], $actor, 'discard');
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    return $existing !== null;
}

/** The settings as the app reads them, reduced to what changes what a reader sees. */
function jrnControlReaderView(array $settings): array
{
    return ['enabled' => (bool) $settings['enabled'], 'homeVisible' => (bool) $settings['homeVisible'],
        'homePriority' => (int) $settings['homePriority'], 'offline' => (bool) $settings['offline'], 'cover' => $settings['cover'],
        'availableFrom' => $settings['availableFrom'] ?? null, 'availableUntil' => $settings['availableUntil'] ?? null];
}

/** Whether a journey's cover is an approved media item of that journey (an asset that can actually load). */
function jrnControlCoverUsable(PDO $db, string $journeyId, ?string $cover): bool
{
    if ($cover === null) return true;
    foreach (jrnMediaRows($db, $journeyId) as $row) {
        $url = (string) ($row['item']['url'] ?? '');
        if ($url !== '' && str_ends_with($url, $cover)) return true;
    }
    return false;
}

/**
 * What the feed lists for each journey if [$changes] (journey id => settings body) were saved, compared with now.
 * The feed is one document read by every app version, so an old and a new reader see the same list; the difference
 * between them is only that an older build ignores what it does not know (it never reads the window).
 *
 * @param array<string, array> $changes
 */
function jrnControlSimulateFeed(PDO $db, array $changes, ?int $now = null): array
{
    $before = [];
    $after = [];
    $listing = static function (array $settings, bool $complete) use ($now): ?array {
        return $complete && $settings['enabled'] && jrnWithinWindow($settings, $now)
            ? ['homeVisible' => (bool) $settings['homeVisible'], 'homePriority' => (int) $settings['homePriority']] : null;
    };
    foreach (jrnList($db) as $journey) {
        $id = $journey['id'];
        if ($id === JRN_TAFSIR_ID) continue;
        $complete = jrnCurrentRelease($db, $id) !== null && jrnControlWouldComplete($db, $id);
        $was = $listing(jrnSettings($db, $id), $complete);
        $will = $listing($changes[$id] ?? jrnSettings($db, $id), $complete);
        if ($was !== null) $before[$id] = $was;
        if ($will !== null) $after[$id] = $will;
    }
    ksort($before);
    ksort($after);
    $diff = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $id) {
        $was = $before[$id] ?? null;
        $will = $after[$id] ?? null;
        if ($was === $will) continue;
        $diff[$id] = ['before' => $was, 'after' => $will,
            'change' => $was === null ? 'starts_listing' : ($will === null ? 'stops_listing' : 'changes_home_or_order')];
    }
    ksort($diff);
    return ['before' => $before, 'after' => $after, 'diff' => $diff];
}

/** Whether every session of a released journey is still approved at its released revision (the feed's own rule). */
function jrnControlWouldComplete(PDO $db, string $journeyId): bool
{
    $release = jrnCurrentRelease($db, $journeyId);
    if ($release === null) return false;
    $stmt = $db->prepare('SELECT s.body_hash,
        (SELECT r.decision FROM journey_reviews r WHERE r.journey_id = s.journey_id AND r.target = \'session\' AND r.target_id = s.session_id
           AND (r.body_hash = s.body_hash OR r.decision = \'changes_requested\') ORDER BY r.id DESC LIMIT 1) AS release_decision
        FROM journey_session_revisions s WHERE s.journey_id = ? AND s.session_id = ? AND s.revision = ?');
    foreach ($release['sessions'] as $sessionId => $snap) {
        $stmt->execute([$journeyId, $sessionId, $snap['revision']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !hash_equals($snap['hash'], $row['body_hash']) || $row['release_decision'] !== 'approved') return false;
    }
    return true;
}

/**
 * Every reason a journey would NOT be listed to readers if [$settings] were saved, in words the owner can act on.
 * An empty list means the feed would list it. "enabled" is not a reason here: the caller decides what it saves.
 *
 * @return list<string>
 */
function jrnControlBlockers(PDO $db, string $journeyId, array $settings, array $global, ?int $now = null): array
{
    $reasons = [];
    $release = jrnCurrentRelease($db, $journeyId);
    if ($release === null) {
        $last = $db->prepare('SELECT action FROM journey_releases WHERE journey_id = ? ORDER BY id DESC LIMIT 1');
        $last->execute([$journeyId]);
        $action = $last->fetchColumn();
        $reasons[] = $action === 'withdraw'
            ? 'الرحلة مسحوبة من النشر؛ أعد إصدارها من تبويب الإدارة (بمعاينة) قبل تفعيلها.'
            : 'الرحلة غير منشورة؛ أصدرها من تبويب الإدارة (بمعاينة) قبل تفعيلها.';
    } elseif (!jrnControlWouldComplete($db, $journeyId)) {
        $sessions = [];
        foreach (jrnStageBundle($db, $now)['held'] as $item) {
            if ($item['journeyId'] === $journeyId) $sessions[] = $item['sessionId'] ?? $item['reason'];
        }
        $reasons[] = 'اعتماد الرحلة غير مكتمل: جلسة أو أكثر لم تعد معتمدة بنسختها المُصدرة' . ($sessions === [] ? '' : ' (' . implode('، ', array_slice($sessions, 0, 5)) . ')')
            . '. اعتمدها ثم أعد الإصدار.';
    }
    $today = gmdate('Y-m-d', $now ?? time());
    $from = $settings['availableFrom'] ?? null;
    $until = $settings['availableUntil'] ?? null;
    if ($from !== null && $today < $from) $reasons[] = "لم يبدأ موعد إتاحتها بعد (يبدأ $from بتوقيت UTC).";
    if ($until !== null && $today > $until) $reasons[] = "انتهى موعد إتاحتها ($until بتوقيت UTC). غيّر النافذة أولًا.";
    if ($global['overall'] === 'off') $reasons[] = 'مفتاح قسم الرحلات العام متوقف في كل الإصدارات المنشورة؛ لن تظهر أي رحلة حتى يُنشر إصدار M3 يشغّله.';
    return $reasons;
}

/** Facts that hold for every availability change, stated once so the preview never has to claim them loosely. */
function jrnControlLearnerFacts(): array
{
    return ['downloadsDeleted' => false, 'progressDeleted' => false, 'enrollmentsDeleted' => false,
        'stoppedJourneyStaysOnDevicesUntilNextSync' => true, 'offlineDevicesKeepTheirLastList' => true,
        'oldReadersIgnoreTheWindow' => true, 'windowIsEvaluatedByTheServer' => true];
}

/**
 * Everything the owner is shown before confirming one change set. [$mode] is "apply" (this journey's draft),
 * "only" (switch only this journey on) or "restore" (an earlier saved state).
 *
 * @return array{ok: bool, errors: list<string>, changes: array<string, array>, simulation: array, stops: list<string>, facts: array, parts: array}
 */
function jrnControlSimulate(PDO $db, string $mode, string $journeyId, ?int $restoreEvent = null, ?int $now = null): array
{
    jrnControlMigrate($db);
    $errors = [];
    $changes = [];
    $stops = [];
    $warnings = [];
    $globalNow = jrnControlGlobal($db, $now);
    try {
        jrnControlRemote($db, $journeyId);
        $live = jrnSettings($db, $journeyId);
        if ($mode === 'apply') {
            $draft = jrnControlDraft($db, $journeyId);
            if ($draft === null) throw new InvalidArgumentException('لا توجد مسودة إعدادات لهذه الرحلة.');
            if (!hash_equals($draft['baseRevision'], jrnControlRevision($db, $journeyId))) throw new InvalidArgumentException('تغيّرت إعدادات الرحلة بعد كتابة المسودة. أعد كتابتها.');
            $changes[$journeyId] = $draft['body'] + JRN_SETTINGS_DEFAULT + JRN_CONTROL_EXTRA;
        } elseif ($mode === 'only') {
            $changes[$journeyId] = ['enabled' => true, 'explicit' => true] + $live;
            // The only safe promise is the one that holds: if the journey would not really be listed afterwards, nothing is
            // stopped and nothing is saved. Each reason is told to the owner.
            $blockers = jrnControlBlockers($db, $journeyId, $changes[$journeyId], $globalNow, $now);
            if ($blockers !== []) {
                throw new InvalidArgumentException('لن تُفعَّل هذه الرحلة وحدها لأنها لن تظهر فعليًا للمستخدمين: ' . implode(' ', $blockers) . ' لم يتوقف أي شيء آخر ولم يُحفظ شيء.');
            }
            // "Only" stops every other journey. It is allowed only when the global switch is proven ON everywhere: with an unknown
            // or mixed switch the target journey may not reach some or all devices while the others have already been stopped,
            // which would leave readers with nothing. Nothing is stopped and nothing is saved in that case.
            if ($globalNow['overall'] === 'mixed') {
                throw new InvalidArgumentException('لن يُنفَّذ «هذه الرحلة وحدها»: المفتاح العام متوقف في بعض القنوات أو الإصدارات، فقد تتوقف الرحلات الأخرى بينما لا تظهر هذه هناك. لم يتوقف شيء. وحّد المفتاح العام من M3 أولًا أو فعّل الرحلة وحدها دون إيقاف غيرها.');
            }
            if ($globalNow['overall'] === 'unknown') {
                throw new InvalidArgumentException('لن يُنفَّذ «هذه الرحلة وحدها»: حالة المفتاح العام غير معروفة (لا دليل موثوقًا في إصدارات M3 المنشورة)، ولا يمكن إثبات أن هذه الرحلة ستظهر بعد إيقاف غيرها. لم يتوقف شيء.');
            }
            foreach (jrnList($db) as $other) {
                if ($other['id'] === JRN_TAFSIR_ID || $other['id'] === $journeyId) continue;
                $otherSettings = jrnSettings($db, $other['id']);
                if ($otherSettings['enabled']) {
                    // Every journey that is switched on is switched off; the list the owner sees is the ones readers
                    // actually lose (a switched-on journey that is withdrawn or held was not listed anyway).
                    if (jrnCurrentRelease($db, $other['id']) !== null && jrnControlWouldComplete($db, $other['id']) && jrnWithinWindow($otherSettings, $now)) $stops[] = $other['id'];
                    $changes[$other['id']] = ['enabled' => false, 'explicit' => true] + $otherSettings;
                }
            }
        } elseif ($mode === 'restore') {
            $changes[$journeyId] = jrnControlRestoreBody($db, $journeyId, (int) $restoreEvent) + JRN_SETTINGS_DEFAULT + JRN_CONTROL_EXTRA;
        } else {
            throw new InvalidArgumentException('نوع التغيير غير معروف.');
        }
        foreach ($changes as $id => $settings) {
            $body = jrnSettingsBody($id, $settings);
            $changes[$id] = $body + JRN_SETTINGS_DEFAULT + JRN_CONTROL_EXTRA;
            if (!jrnControlCoverUsable($db, $id, $body['cover'])) {
                $errors[] = "الغلاف $id لا يطابق وسيطًا معتمدًا من وسائط الرحلة، فلن يُحمَّل.";
            }
        }
    } catch (InvalidArgumentException $error) {
        $errors[] = $error->getMessage();
    }
    $simulation = $errors === [] ? jrnControlSimulateFeed($db, $changes, $now) : ['before' => [], 'after' => [], 'diff' => []];
    $draft = $mode === 'apply' ? jrnControlDraft($db, $journeyId) : null;
    // The list can stay the same while a journey's picture changes, and the owner has to read that too.
    $covers = [];
    foreach ($errors === [] ? $changes : [] as $id => $settings) {
        $was = jrnSettings($db, $id)['cover'] ?? null;
        if (($settings['cover'] ?? null) !== $was) $covers[$id] = ['before' => $was, 'after' => $settings['cover'] ?? null];
    }
    return ['ok' => $errors === [], 'errors' => $errors, 'warnings' => $warnings, 'changes' => $changes, 'simulation' => $simulation, 'covers' => $covers, 'stops' => $stops,
        'facts' => jrnControlLearnerFacts(), 'global' => $globalNow, 'parts' => jrnControlParts($db, $mode, $journeyId, $changes, $now, $draft === null ? null : jrnControlDraftToken($draft))];
}

/** The M4-PRE fingerprint parts, recomputed from live state each time they are needed. */
function jrnControlParts(PDO $db, string $mode, string $journeyId, array $changes, ?int $now = null, ?string $draftToken = null): array
{
    $touched = array_keys($changes);
    sort($touched);
    $liveBase = [];
    $dependencies = [];
    $assets = [];
    foreach ($touched as $id) {
        $live = jrnSettings($db, $id);
        $liveBase[$id] = ['settings' => jrnControlReaderView($live), 'revision' => jrnControlRevision($db, $id)];
        $release = jrnCurrentRelease($db, $id);
        $dependencies[$id] = ['release' => $release['id'] ?? null, 'definitionHash' => $release['definitionHash'] ?? null,
            'sessionsComplete' => jrnControlWouldComplete($db, $id)];
        $assets[$id] = ['cover' => $changes[$id]['cover'] ?? null, 'usable' => jrnControlCoverUsable($db, $id, $changes[$id]['cover'] ?? null)];
    }
    $window = [];
    foreach ($changes as $id => $settings) $window[$id] = [$settings['availableFrom'] ?? null, $settings['availableUntil'] ?? null];
    ksort($window);
    $global = jrnControlGlobal($db, $now);
    // A cover image changes what the learner SEES. The server cannot show a device's layout, so such a change is declared
    // visual here, from the data itself (never from the request), and its final publication waits for a layout proof (m4-screen.php).
    $visual = false;
    foreach ($changes as $id => $settings) if (($settings['cover'] ?? null) !== (jrnSettings($db, $id)['cover'] ?? null)) $visual = true;
    return ['revision' => hash('sha256', m4PreviewCanonical([array_map(static fn (array $s): array => jrnControlReaderView($s) + ['explicit' => true], $changes), $draftToken])),
        'assets' => $assets, 'dependencies' => $dependencies, 'liveBase' => $liveBase, 'renderer' => ['id' => JRN_CONTROL_RENDERER, 'visualChange' => $visual],
        'audience' => ['feed' => 'journeys', 'readers' => 'all', 'global' => jrnControlGlobalFingerprint($global), 'mode' => $mode],
        'schedule' => $window];
}

function jrnControlSubject(string $mode, string $journeyId): string
{
    return $mode . ':' . $journeyId;
}

/** The preview step. Issues a confirmation only when the simulation has no error. Writes nothing to the content. */
function jrnControlPreview(PDO $db, array $user, string $mode, string $journeyId, ?int $restoreEvent = null, ?int $now = null, ?string $expectedDraft = null): array
{
    $actor = jrnControlOwner($user);
    // The draft the owner clicked "preview" on must be the draft that is previewed, not one written in another window since.
    if ($mode === 'apply' && $expectedDraft !== null && jrnControlDraftToken(jrnControlDraft($db, $journeyId)) !== $expectedDraft) {
        throw new InvalidArgumentException('المسودة تغيّرت أو حُذفت من نافذة أخرى بعد أن فتحتها. أعد فتح الصفحة قبل المعاينة.');
    }
    $simulation = jrnControlSimulate($db, $mode, $journeyId, $restoreEvent, $now);
    $confirmation = null;
    $publication = $simulation['ok'] ? m4PreviewVerdict($db, $actor, JRN_CONTROL_DOMAIN, jrnControlSubject($mode, $journeyId), jrnControlAction($mode), $simulation['parts'], $now) : null;
    if ($publication !== null && $publication['allowed']) {
        $confirmation = m4PreviewIssue($db, $actor, JRN_CONTROL_DOMAIN, jrnControlSubject($mode, $journeyId), jrnControlAction($mode), $simulation['parts'], $now);
    }
    return ['mode' => $mode, 'journeyId' => $journeyId, 'restoreEvent' => $restoreEvent, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

function jrnControlAction(string $mode): string
{
    return $mode === 'restore' ? 'rollback' : ($mode === 'only' ? 'bulk' : 'publish');
}

/**
 * The only way the new controls reach the live feed. The confirmation is consumed inside the same transaction,
 * against parts recomputed now, so a change made after the preview (to the settings, the release, the cover or
 * the global switch) refuses it.
 */
function jrnControlConfirm(PDO $db, array $user, string $mode, string $journeyId, string $token, bool $confirmed, ?int $restoreEvent = null, ?int $now = null): array
{
    $actor = jrnControlOwner($user);
    if (!$confirmed) throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة المعاينة.');
    jrnControlMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $simulation = jrnControlSimulate($db, $mode, $journeyId, $restoreEvent, $now);
        if (!$simulation['ok']) throw new InvalidArgumentException(implode(' ', $simulation['errors']));
        m4PreviewConsume($db, $actor, $token, JRN_CONTROL_DOMAIN, jrnControlSubject($mode, $journeyId), jrnControlAction($mode), $simulation['parts'], $now);
        $listedBefore = jrnControlListedIds($db, $now);
        $previous = [];
        foreach ($simulation['changes'] as $id => $settings) {
            $previous[$id] = jrnControlReaderView(jrnSettings($db, $id)) + ['explicit' => jrnSettings($db, $id)['explicit']];
            jrnWriteSettingsLocked($db, $id, jrnSettingsBody($id, $settings), $actor);
            jrnEvent($db, $id, 'control_' . $mode, ['previous' => $previous[$id], 'stoppedBecauseOf' => $mode === 'only' && $id !== $journeyId ? $journeyId : null], $actor);
        }
        if ($mode === 'apply') {
            $applied = jrnControlDraft($db, $journeyId);
            if ($applied !== null) jrnControlDraftEnd($db, $journeyId, $applied['draftId'], $actor, 'apply', $now);
        }
        jrnControlAssertOutcome($db, $simulation, $listedBefore, $now);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    return ['mode' => $mode, 'journeyId' => $journeyId, 'applied' => array_keys($simulation['changes']), 'stopped' => $simulation['stops'],
        'downloadsDeleted' => false, 'progressDeleted' => false];
}

/** The ids the public journeys feed lists right now. */
function jrnControlListedIds(PDO $db, ?int $now = null): array
{
    if (!function_exists('jrnPublicPayload')) require_once __DIR__ . '/journeys-public.php';
    $ids = array_column(jrnPublicPayload($db, 'journeys', [], $now)['journeys'], 'id');
    sort($ids);
    return $ids;
}

/**
 * The check on the real result, made inside the transaction after the writes: the feed must list exactly what the
 * simulation promised, so a promise that does not hold (a journey that would not appear, or any journey stopped that
 * was not announced) rolls everything back instead of leaving the owner with a half-true result.
 */
function jrnControlAssertOutcome(PDO $db, array $simulation, array $listedBefore, ?int $now = null): void
{
    $expected = array_values(array_unique(array_merge(
        array_diff($listedBefore, array_keys($simulation['changes'])),
        array_keys($simulation['simulation']['after']))));
    sort($expected);
    $actual = jrnControlListedIds($db, $now);
    if ($actual !== $expected) {
        $missing = array_diff($expected, $actual);
        $extra = array_diff($actual, $expected);
        throw new RuntimeException('لم تتحقق النتيجة المعلنة داخل المعاملة فأُلغي التغيير كله ولم يتغير شيء'
            . ($missing === [] ? '' : ' (لا تظهر: ' . implode('، ', $missing) . ')') . ($extra === [] ? '' : ' (تظهر دون إعلان: ' . implode('، ', $extra) . ')') . '.');
    }
}

/** The owner pressed cancel: the confirmation dies, nothing else changes. */
function jrnControlCancel(PDO $db, array $user, string $token): bool
{
    $actor = jrnControlOwner($user);
    return m4PreviewRevoke($db, $actor, $token);
}

/**
 * Earlier saved states of one journey's settings, newest first, taken from its history. Each applied change
 * recorded what it replaced, so "restore" can go back past any of them.
 *
 * @return list<array{event: int, action: string, at: int, actor: string, settings: array}>
 */
function jrnControlHistory(PDO $db, string $journeyId, int $limit = 20): array
{
    $out = [];
    foreach (jrnEvents($db, $journeyId, 200) as $event) {
        if (!str_starts_with($event['action'], 'control_') || !is_array($event['detail']['previous'] ?? null)) continue;
        $out[] = ['event' => $event['id'], 'action' => $event['action'], 'at' => $event['at'], 'actor' => $event['actor'],
            'settings' => $event['detail']['previous']];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/** The settings body an earlier control event replaced, ready to be checked like any other. */
function jrnControlRestoreBody(PDO $db, string $journeyId, int $eventId): array
{
    foreach (jrnControlHistory($db, $journeyId, 200) as $entry) {
        if ($entry['event'] === $eventId) return $entry['settings'] + ['explicit' => true];
    }
    throw new InvalidArgumentException('لا توجد حالة سابقة بهذا الرقم لهذه الرحلة.');
}

/* ---------- Release and withdrawal, through the same preview ---------- */

const JRN_CONTROL_RELEASE_PREVIEW_ACTIONS = ['jrn_release_preview', 'jrn_withdraw_preview'];
const JRN_CONTROL_READER_KINDS_OLD = ['overview', 'detailed', 'reflection', 'note', 'vocabulary'];

/**
 * What the public feed carries right now, reduced to comparable facts: one row per journey and, per session, the hash
 * of its served file and the document kinds an older reader (which skips `lesson`) and a newer one will read.
 */
function jrnControlFeedSnapshot(PDO $db, ?int $now = null): array
{
    $bundle = jrnStageBundle($db, $now);
    $journeys = [];
    $sessions = [];
    foreach (json_decode($bundle['files']['catalog.json'], true, 64, JSON_THROW_ON_ERROR)['journeys'] as $row) {
        $journeys[$row['id']] = ['title' => $row['title'], 'sessions' => $row['sessions'], 'staged' => $row['staged'], 'release' => $row['release'],
            'homeVisible' => $row['homeVisible'], 'homePriority' => $row['homePriority'], 'cover' => $row['cover'], 'complete' => $row['staged'] === $row['sessions']];
    }
    foreach ($bundle['files'] as $path => $body) {
        if (preg_match('#^([^/]+)/sessions/([^/]+)\.json$#D', $path, $m) !== 1) continue;
        $doc = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $kinds = ['ar' => [], 'en' => []];
        foreach ($doc['documents'] ?? [] as $item) $kinds[$item['language']][] = $item['kind'];
        $oldKinds = array_map(static fn (array $list): array => array_values(array_intersect($list, JRN_CONTROL_READER_KINDS_OLD)), $kinds);
        $sessions[$m[1] . '/' . $m[2]] = ['hash' => hash('sha256', $body), 'newReaderKinds' => $kinds, 'oldReaderKinds' => $oldKinds];
    }
    ksort($journeys);
    ksort($sessions);
    return ['journeys' => $journeys, 'sessions' => $sessions];
}

/** The by-id difference between two snapshots: exactly what each reader gains, loses or sees changed. */
function jrnControlSnapshotDiff(array $before, array $after): array
{
    $journeys = [];
    foreach (array_unique(array_merge(array_keys($before['journeys']), array_keys($after['journeys']))) as $id) {
        $was = $before['journeys'][$id] ?? null;
        $will = $after['journeys'][$id] ?? null;
        if ($was !== $will) $journeys[$id] = ['before' => $was, 'after' => $will, 'change' => $was === null ? 'starts_listing' : ($will === null ? 'stops_listing' : 'changes')];
    }
    $sessions = [];
    foreach (array_unique(array_merge(array_keys($before['sessions']), array_keys($after['sessions']))) as $key) {
        $was = $before['sessions'][$key] ?? null;
        $will = $after['sessions'][$key] ?? null;
        if ($was === $will) continue;
        $sessions[$key] = ['change' => $was === null ? 'added' : ($will === null ? 'removed' : 'changed'),
            'oldReader' => ['before' => $was['oldReaderKinds'] ?? null, 'after' => $will['oldReaderKinds'] ?? null],
            'newReader' => ['before' => $was['newReaderKinds'] ?? null, 'after' => $will['newReaderKinds'] ?? null]];
    }
    ksort($journeys);
    ksort($sessions);
    return ['journeys' => $journeys, 'sessions' => $sessions];
}

/**
 * Run [$change] inside a transaction that is always rolled back and return the snapshot it would leave. This is how
 * the preview shows the exact result of a release or a withdrawal without writing anything.
 *
 * @return array{0: ?array, 1: ?Throwable}
 */
function jrnControlTrial(PDO $db, callable $change, ?int $now = null): array
{
    $db->exec('BEGIN IMMEDIATE');
    $snapshot = null;
    $failure = null;
    try {
        $change();
        $snapshot = jrnControlFeedSnapshot($db, $now);
    } catch (Throwable $error) {
        $failure = $error;
    }
    $db->exec('ROLLBACK');
    if (function_exists('catalogCacheClear')) catalogCacheClear($db);
    return [$snapshot, $failure];
}

function jrnControlReleaseParts(PDO $db, string $mode, string $journeyId, int $expected, ?int $now = null): array
{
    $entry = jrnDefinition($db, $journeyId);
    $heads = [];
    foreach (jrnSessionHeads($db, $journeyId) as $id => $head) $heads[$id] = [$head['revision'], $head['hash']];
    $media = [];
    foreach (jrnMediaRows($db, $journeyId) as $id => $row) $media[$id] = $row['hash'];
    $current = jrnCurrentRelease($db, $journeyId);
    $settings = jrnSettings($db, $journeyId);
    $decisions = array_map(static fn (array $d): array => [$d['decision'] ?? null, $d['body_hash'] ?? ($d['hash'] ?? null)], jrnLatestDecisions($db, $journeyId, 'session'));
    $readiness = jrnReadiness($db, $journeyId);
    return ['revision' => hash('sha256', m4PreviewCanonical([$mode, $expected, $entry === null ? null : hash('sha256', catalogJson($entry['definition'])), $heads])),
        'assets' => $media,
        'dependencies' => ['ready' => $readiness['readyForRelease'], 'reviews' => $readiness['reviews'], 'decisions' => $decisions,
            'references' => $readiness['references'], 'media' => $readiness['media']],
        'liveBase' => ['release' => $current['id'] ?? null, 'settings' => jrnControlReaderView($settings), 'revision' => jrnControlRevision($db, $journeyId)],
        'renderer' => JRN_CONTROL_RENDERER,
        'audience' => ['feed' => 'journeys', 'readers' => 'all', 'global' => jrnControlGlobalFingerprint(jrnControlGlobal($db, $now))],
        'schedule' => [$settings['availableFrom'] ?? null, $settings['availableUntil'] ?? null]];
}

/** The simulation of a release or a withdrawal: exact feed before and after, by id, for the older and the newer reader. */
function jrnControlReleaseSimulate(PDO $db, string $mode, string $journeyId, int $expected, ?int $now = null): array
{
    jrnControlMigrate($db);
    $errors = [];
    $diff = ['journeys' => [], 'sessions' => []];
    $parts = null;
    try {
        jrnControlRemote($db, $journeyId);
        if (!in_array($mode, ['release', 'withdraw'], true)) throw new InvalidArgumentException('نوع التغيير غير معروف.');
        $before = jrnControlFeedSnapshot($db, $now);
        [$after, $failure] = jrnControlTrial($db, function () use ($db, $mode, $journeyId, $expected): void {
            if ($mode === 'release') jrnReleaseLocked($db, $journeyId, $expected, 'preview');
            else {
                if (jrnCurrentRelease($db, $journeyId) === null) throw new InvalidArgumentException('لا يوجد إصدار منشور لسحبه.');
                $db->prepare("INSERT INTO journey_releases(journey_id, action, snapshot, actor, decided_at) VALUES (?, 'withdraw', '{}', 'preview', ?)")
                    ->execute([$journeyId, time()]);
            }
        }, $now);
        if ($failure !== null) throw new InvalidArgumentException($failure->getMessage());
        $diff = jrnControlSnapshotDiff($before, $after);
        $parts = jrnControlReleaseParts($db, $mode, $journeyId, $expected, $now);
    } catch (InvalidArgumentException $error) {
        $errors[] = $error->getMessage();
    }
    return ['ok' => $errors === [], 'errors' => $errors, 'diff' => $diff, 'facts' => jrnControlLearnerFacts(), 'parts' => $parts,
        'settings' => jrnControlReaderView(jrnSettings($db, $journeyId)),
        'willBeListed' => $errors === [] && $mode === 'release' && isset(jrnControlSettingsListing($db, $journeyId, $now)['willList'])];
}

/** Whether a release now would reach readers right away, which depends on the settings, not on the release. */
function jrnControlSettingsListing(PDO $db, string $journeyId, ?int $now): array
{
    $settings = jrnSettings($db, $journeyId);
    return $settings['enabled'] && jrnWithinWindow($settings, $now) ? ['willList' => true] : [];
}

function jrnControlReleasePreview(PDO $db, array $user, string $mode, string $journeyId, int $expected, ?int $now = null): array
{
    $actor = jrnControlOwner($user);
    $simulation = jrnControlReleaseSimulate($db, $mode, $journeyId, $expected, $now);
    $publication = $simulation['ok'] ? m4PreviewPublication(JRN_CONTROL_DOMAIN, $mode === 'release' ? 'publish' : 'withdraw', $simulation['parts']) : null;
    $confirmation = $publication !== null && $publication['allowed']
        ? m4PreviewIssue($db, $actor, JRN_CONTROL_DOMAIN, 'release:' . $mode . ':' . $journeyId, $mode === 'release' ? 'publish' : 'withdraw', $simulation['parts'], $now) : null;
    return ['mode' => $mode, 'journeyId' => $journeyId, 'expected' => $expected, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

/** Release or withdraw for real, only against a confirmation that still matches everything the owner saw. */
function jrnControlReleaseConfirm(PDO $db, array $user, string $mode, string $journeyId, int $expected, string $token, bool $confirmed, ?int $now = null): array
{
    $actor = jrnControlOwner($user);
    if (!$confirmed) throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة المعاينة.');
    jrnControlMigrate($db);
    jrnControlRemote($db, $journeyId);
    if (!in_array($mode, ['release', 'withdraw'], true)) throw new InvalidArgumentException('نوع التغيير غير معروف.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        m4PreviewConsume($db, $actor, $token, JRN_CONTROL_DOMAIN, 'release:' . $mode . ':' . $journeyId, $mode === 'release' ? 'publish' : 'withdraw',
            jrnControlReleaseParts($db, $mode, $journeyId, $expected, $now), $now);
        if ($mode === 'release') {
            $snapshot = jrnReleaseLocked($db, $journeyId, $expected, $actor);
            $result = ['journeyId' => $journeyId, 'released' => true, 'deployed' => false, 'sessions' => count($snapshot['sessions'])];
        } else {
            if (jrnCurrentRelease($db, $journeyId) === null) throw new InvalidArgumentException('لا يوجد إصدار منشور لسحبه.');
            $db->prepare("INSERT INTO journey_releases(journey_id, action, snapshot, actor, decided_at) VALUES (?, 'withdraw', '{}', ?, ?)")->execute([$journeyId, $actor, time()]);
            jrnEvent($db, $journeyId, 'withdraw', [], $actor);
            $result = ['journeyId' => $journeyId, 'withdrawn' => true];
        }
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
}
