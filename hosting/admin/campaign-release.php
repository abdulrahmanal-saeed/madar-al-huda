<?php
declare(strict_types=1);

require_once __DIR__ . '/m3.php';
require_once __DIR__ . '/m4-preview.php';

/*
 * M5-05: from a campaign in the design draft to readers and back. What is approved is what readers have now plus this one campaign: no other
 * change of the draft goes out with it. The owner opens exactly that release in the private Flutter preview, and only then may confirm it.
 * Stopping takes the campaign out of what readers have, in a new signed release. The device needs neither to start nor to end a season.
 */

const CAMPAIGN_DOMAIN = 'campaign';
const CAMPAIGN_RENDERER = 'campaign-release/1';
const CAMPAIGN_TARGETS = ['play/android', 'web/web', 'dev/android', 'preview/web'];

function campaignTables(PDO $db): void
{
    m3Tables($db);
    m4PreviewMigrate($db);
    $columns = array_column($db->query('PRAGMA table_info(m3_preview_tokens)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach (['campaign' => 'TEXT', 'target' => 'TEXT', 'mode' => 'TEXT', 'fingerprint' => 'TEXT', 'served_at' => 'INTEGER'] as $name => $type) {
        if (!in_array($name, $columns, true)) $db->exec("ALTER TABLE m3_preview_tokens ADD COLUMN $name $type");
    }
}

function campaignTarget(string $target): array
{
    if (!in_array($target, CAMPAIGN_TARGETS, true)) throw new InvalidArgumentException(m2L('اختر وجهة معروفة.', 'Choose a known destination.'));
    return explode('/', $target);
}

/** The campaign of the draft, or the reason it cannot be found. */
function campaignFind(array $body, string $id): array
{
    foreach ($body['campaigns'] ?? [] as $c) if ($c['id'] === $id) return $c;
    throw new InvalidArgumentException(m2L('الحملة غير موجودة في المسودة.', 'The campaign is not in the draft.'));
}

/** What readers of [$target] have: the newest payload of the live release, its row, and its campaigns. @return array{row: ?array, payload: ?array, campaigns: list<array>} */
function campaignLive(PDO $db, string $target): array
{
    [$channel, $platform] = campaignTarget($target);
    m3Tables($db);
    $q = $db->prepare("SELECT * FROM m3_releases WHERE channel = ? AND platform = ? AND status = 'published' AND twin_of IS NULL ORDER BY generation DESC LIMIT 1");
    $q->execute([$channel, $platform]);
    $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($row === null) return ['row' => null, 'payload' => null, 'campaigns' => []];
    $payload = json_decode((string) (m3ReleaseTwin($db, (int) $row['generation']) ?? $row)['payload_json'], true, 64, JSON_THROW_ON_ERROR);
    return ['row' => $row, 'payload' => $payload, 'campaigns' => $payload['campaigns'] ?? []];
}

/** The destinations where readers have this campaign now. @return list<string> */
function campaignTargetsWith(PDO $db, string $id): array
{
    return array_values(array_filter(CAMPAIGN_TARGETS, static fn (string $t): bool => in_array($id, array_column(campaignLive($db, $t)['campaigns'], 'id'), true)));
}

/** The live payload with [$campaigns], and what [$change] names of the screens and tabs, in place of its own; without a live release, the app's built-in design. */
function campaignPayload(PDO $db, array $live, array $campaigns, bool $preview = false, array $change = []): array
{
    $payload = $live['payload'] ?? m3BuildPayload($db, m3DefaultDraft(), 1);
    $newer = [];
    foreach (['campaigns' => $campaigns] + $change + $payload + ['layouts' => screensNone(), 'navigation' => null, 'style' => null, 'words' => null] as $key => $value) if (in_array($key, M3_NEWER_KEYS, true)) $newer[$key] = $value;
    // The theme lives in the part that every build reads.
    $payload = array_replace(array_diff_key($payload, $newer), array_intersect_key($change, ['design' => 1, 'appearance' => 1]));
    // The icon and the widget look of a campaign leave with it. Turning M7 off drops them all with the next release.
    $looks = !opsEnabled() ? [] : array_values(array_filter($change[M3_LOOK_KEY] ?? $payload[M3_LOOK_KEY] ?? [], static fn (array $l): bool => in_array($l['campaign'], array_column($campaigns, 'id'), true)));
    unset($payload[M3_LOOK_KEY]);
    $newer[M3_LOOK_KEY] = $looks;
    $schema = m3PayloadSchema($newer);
    if ($looks === []) unset($newer[M3_LOOK_KEY]);
    $payload['features']['flags'] = m3FeatureFlagsForJson($payload['features']['flags'] ?? []);
    // A preview says so inside what is signed; a release never does.
    $payload = ['schemaVersion' => $schema, 'generation' => $preview ? 0 : 1, 'preview' => $preview] + $payload;
    return $schema === M3_SCHEMA_VERSION ? $payload : $payload + $newer;
}

/**
 * Everything about one approval or one stop, computed again whenever it is asked for: the campaigns before and after, what stops it and the
 * facts its confirmation is bound to.
 */
function campaignPlan(PDO $db, string $id, string $target, string $mode, ?int $now = null): array
{
    if (str_starts_with($id, 'screen:')) return screenPlan($db, $id, $target, $mode, $now);
    $today = campaignToday($now);
    $live = campaignLive($db, $target);
    $before = null;
    foreach ($live['campaigns'] as $c) if ($c['id'] === $id) $before = $c;
    // What is over leaves with the next release; the phone stopped showing it on its own day.
    $others = array_values(array_filter($live['campaigns'], static fn (array $c): bool => $c['id'] !== $id && campaignNext($c['window'], $today) !== null));
    $problems = [];
    $after = null;
    $lookBefore = $before === null ? LOOK_NONE : lookLive($live['payload'], $id);
    $look = LOOK_NONE;
    if ($mode === 'withdraw') {
        if ($before === null) throw new InvalidArgumentException(m2L('الحملة ليست عند المستخدمين الآن.', 'Readers do not have this campaign now.'));
        $name = $before['name'];
        $campaigns = $others;
    } else {
        $draft = campaignFind(m3Draft($db)['body'], $id);
        $name = $draft['name'];
        $after = campaignsForRelease($db, [['enabled' => true] + $draft])[0];
        $campaigns = [...$others, $after];
        $look = lookOf($db, $id);
        if (!$draft['enabled']) $problems[] = m2L('الحملة موقوفة في المسودة. شغّلها أولًا.', 'The campaign is turned off in the draft. Turn it on first.');
        if ($before !== null && m3CanonicalJson($before) === m3CanonicalJson($after) && $look === $lookBefore) $problems[] = m2L('هذه النسخة عند المستخدمين بالفعل.', 'Readers already have this version.');
        $problems = [...$problems, ...array_merge([], ...array_values(campaignProblems($db, $campaigns, $today)))];
        if (count($campaigns) > CAMPAIGN_MAX) $problems[] = m2L('عند المستخدمين 8 حملات. أوقف واحدة أولًا.', 'Readers already have 8 campaigns. Stop one first.');
    }
    $change = [M3_LOOK_KEY => [...array_filter($live['payload'][M3_LOOK_KEY] ?? [], static fn (array $l): bool => $l['campaign'] !== $id), ...($look === LOOK_NONE ? [] : [['campaign' => $id] + $look])]];
    $payload = campaignPayload($db, $live, $campaigns, false, $change);
    try { m3ValidatePayloadForActivation($db, $payload); } catch (InvalidArgumentException $e) { $problems[] = $e->getMessage(); }
    if ($mode === 'publish') array_push($problems, ...m3RouteBuildProblems($payload, campaignTarget($target)[0], (int) ($live['row']['min_app_build'] ?? 0)));
    try { $key = m3ResolveSigner($db)[0]; } catch (Throwable) { $key = ''; $problems[] = m2L('مفتاح التوقيع غير جاهز على الخادم.', 'The signing key is not ready on the server.'); }
    $parts = ['revision' => ['campaign' => hash('sha256', m3CanonicalJson($after ?? ['id' => $id])), 'mode' => $mode] + ($look === LOOK_NONE ? [] : ['look' => $look]), 'assets' => array_map(static fn (array $p): array => [$p['campaign'], $p['place'], $p['ref']['sha256'] ?? $p['ref']['asset']], campaignPictures($campaigns)),
        'dependencies' => ['others' => array_column($others, 'id'), 'key' => $key], 'liveBase' => $live['row'] === null ? 'none' : (string) $live['row']['manifest_sha256'],
        'renderer' => ['id' => CAMPAIGN_RENDERER, 'visualChange' => $mode !== 'withdraw'],
        'audience' => ['target' => $target, 'readers' => ['newer-app'], 'locales' => ['ar', 'en']], 'schedule' => ($after ?? $before)['window']];
    return ['id' => $id, 'name' => $name, 'target' => $target, 'mode' => $mode, 'before' => $before, 'after' => $after, 'others' => $others, 'campaigns' => $campaigns, 'live' => $live, 'payload' => $payload, 'change' => $change, 'looks' => ['before' => $lookBefore, 'after' => $look], 'domain' => CAMPAIGN_DOMAIN,
        'problems' => array_values(array_unique($problems)), 'parts' => $parts, 'subject' => "{$target}:{$id}"];
}

/** Opens the private Flutter preview on exactly what an approval would send. */
function campaignPreviewToken(PDO $db, array $user, string $id, string $target, ?int $now = null): string
{
    m3AssertAllowed($user, 'm3_preview_create');
    return locked($db, static function () use ($db, $user, $id, $target, $now): string {
        m3Prepare($db);
        campaignTables($db);
        $now ??= time();
        $plan = campaignPlan($db, $id, $target, 'publish', $now);
        $token = bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO m3_preview_tokens(token_hash, actor, draft_revision, created_at, expires_at, campaign, target, mode, fingerprint) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([hash('sha256', $token), m3Actor($user), m3Draft($db)['revision'], $now, $now + M3_PREVIEW_TTL, $id, $target, 'publish', m4PreviewFingerprint($plan['domain'], $plan['subject'], 'publish', $plan['parts'])]);
        m3Event($db, m3Actor($user), 'm3.preview.create', 'm3_preview', 'campaign:' . $id, $target, 'success', 0);
        return $token;
    });
}

/** The payload of a campaign preview. It counts as seen only while it is still exactly what the owner asked to see. */
function campaignPreviewPayload(PDO $db, array $row, int $now): array
{
    if (($row['view'] ?? null) !== null) return screenViewPayload($db, $row, $now);
    $plan = campaignPlan($db, (string) $row['campaign'], (string) $row['target'], (string) $row['mode'], $now);
    if (!hash_equals((string) $row['fingerprint'], m4PreviewFingerprint($plan['domain'], $plan['subject'], (string) $row['mode'], $plan['parts']))) throw new InvalidArgumentException('The campaign changed after this preview was opened.');
    $db->prepare('UPDATE m3_preview_tokens SET served_at = COALESCE(served_at, ?) WHERE token_hash = ?')->execute([$now, $row['token_hash']]);
    return campaignPayload($db, $plan['live'], $plan['campaigns'], true, $plan['change']);
}

/** Did this owner open exactly this release in the app's own renderer within the last half hour? */
function campaignSeen(PDO $db, string $actor, string $fingerprint, ?int $now = null): bool
{
    if (!in_array('served_at', array_column($db->query('PRAGMA table_info(m3_preview_tokens)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) return false;
    $q = $db->prepare('SELECT 1 FROM m3_preview_tokens WHERE fingerprint = ? AND actor = ? AND revoked_at IS NULL AND served_at >= CAST(? AS INTEGER)');
    $q->execute([$fingerprint, $actor, ($now ?? time()) - 1800]);
    return $q->fetchColumn() !== false;
}

/** The page in front of an approval or a stop. */
function campaignPreview(PDO $db, array $user, string $id, string $target, string $mode, ?int $now = null): array
{
    m3AssertAllowed($user, 'm3_release_activate');
    m3Prepare($db);
    campaignTables($db);
    $plan = campaignPlan($db, $id, $target, $mode, $now);
    $verdict = m4PreviewVerdict($db, m3Actor($user), $plan['domain'], $plan['subject'], $mode, $plan['parts'], $now);
    $issued = $plan['problems'] === [] && $verdict['allowed'] ? m4PreviewIssue($db, m3Actor($user), $plan['domain'], $plan['subject'], $mode, $plan['parts'], $now) : null;
    return $plan + ['publication' => $verdict, 'confirmation' => $issued];
}

/** Signs and activates what the confirmation describes. @return array the live release */
function campaignConfirm(PDO $db, array $user, string $id, string $target, string $mode, string $token, ?int $now = null): array
{
    m3AssertAllowed($user, 'm3_release_create');
    m3AssertAllowed($user, 'm3_release_activate');
    m3Prepare($db);
    screenTables($db);
    return locked($db, static function () use ($db, $user, $id, $target, $mode, $token, $now): array {
        $plan = campaignPlan($db, $id, $target, $mode, $now);
        if ($plan['problems'] !== []) throw new InvalidArgumentException(implode(' ', $plan['problems']));
        m4PreviewConsume($db, m3Actor($user), $token, $plan['domain'], $plan['subject'], $mode, $plan['parts'], $now);
        [$channel, $platform] = campaignTarget($target);
        $row = $plan['live']['row'];
        $reason = ($mode === 'withdraw' ? 'campaign stop ' : 'campaign ') . $id;
        $screen = $plan['domain'] === SCREEN_DOMAIN ? substr($id, 7) : null;
        if ($screen !== null) $reason = ($mode === 'withdraw' ? 'screen back to original ' : 'screen ') . $screen;
        $staged = m3StageReleaseInTransaction($db, $user, $plan['payload'], $channel, $platform, (int) ($row['min_app_build'] ?? 0), isset($row['max_app_build']) ? (int) $row['max_app_build'] : null, $reason, $row === null ? null : (int) $row['generation'], $mode === 'withdraw');
        $live = m3ActivateReleaseInTransaction($db, $user, (string) $staged['generation'], $reason);
        if ($mode === 'withdraw') {
            // The draft keeps it, turned off, so that the next design release does not bring it back.
            $draft = m3Draft($db);
            $changed = false;
            foreach ($draft['body']['campaigns'] ?? [] as $i => $c) if ($c['id'] === $id && $c['enabled']) { $draft['body']['campaigns'][$i]['enabled'] = false; $changed = true; }
            if ($screen !== null && screenDraft($draft['body'], $screen) !== null) { screenRemember($db, $screen, screenDraft($draft['body'], $screen)); $draft['body'] = screenDraftWith($draft['body'], $screen, null); $changed = true; }
            if ($changed) m3DraftSaveInTransaction($db, $user, $draft['body'], $draft['revision'], $reason);
        }
        return $live;
    });
}

// ---- The draft ------------------------------------------------------------------------------------------------------------------------------

/** Changes the campaigns of the draft and nothing else in it. [$revision] is the draft the owner was looking at. */
function campaignEdit(PDO $db, array $user, int $revision, string $reason, callable $work, ?callable $with = null): array
{
    m3AssertAllowed($user, 'm3_draft_save');
    return m3MutateDraft($db, $user, static function (array $body) use ($db, $revision, $work, $with): array {
        if (m3Draft($db)['revision'] !== $revision) throw new InvalidArgumentException(m2L('تغيّرت المسودة منذ فتحت الصفحة. راجعها ثم أعد الحفظ.', 'The draft changed since you opened the page. Look again, then save.'));
        $body['campaigns'] = array_values($work($body['campaigns'] ?? []));
        // Inside the same transaction: the draft and what goes with it are kept together or not at all.
        if ($with !== null) $with();
        return $body;
    }, $reason);
}

function campaignCreate(PDO $db, array $user, int $revision, string $template, ?string $today = null): string
{
    $new = campaignTemplate($template, $today ?? campaignToday());
    campaignEdit($db, $user, $revision, 'campaign create', static fn (array $all): array => [...$all, $new]);
    return $new['id'];
}

function campaignCopy(PDO $db, array $user, int $revision, string $id): string
{
    $new = null;
    campaignEdit($db, $user, $revision, 'campaign copy', static function (array $all) use ($id, &$new): array {
        $c = campaignFind(['campaigns' => $all], $id);
        // Off until its dates or its priority are changed: two equal copies would show on the same days.
        $new = ['id' => $c['template'] . '-' . bin2hex(random_bytes(4)), 'enabled' => false, 'name' => ['ar' => mb_strimwidth($c['name']['ar'], 0, 50) . ' (نسخة)', 'en' => mb_strimwidth($c['name']['en'], 0, 100) . ' (copy)']] + $c;
        return [...$all, $new];
    }, static function () use ($db, $user, $id, &$new): void { if (($look = lookOf($db, $id)) !== LOOK_NONE) lookKeep($db, $user, $new['id'], $look); });
    return $new['id'];
}

/** Takes a campaign out of the draft. One that readers have is stopped first. */
function campaignRemove(PDO $db, array $user, int $revision, string $id): void
{
    campaignEdit($db, $user, $revision, 'campaign remove', static function (array $all) use ($db, $id): array {
        campaignFind(['campaigns' => $all], $id);
        if (campaignTargetsWith($db, $id) !== []) throw new InvalidArgumentException(m2L('الحملة عند المستخدمين الآن. أوقفها أولًا.', 'Readers have this campaign now. Stop it first.'));
        return array_filter($all, static fn (array $c): bool => $c['id'] !== $id);
    });
}

function campaignSave(PDO $db, array $user, int $revision, array $campaign, ?array $look = null): void
{
    campaignEdit($db, $user, $revision, 'campaign save', static function (array $all) use ($campaign): array {
        campaignFind(['campaigns' => $all], (string) ($campaign['id'] ?? ''));
        return array_map(static fn (array $c): array => $c['id'] === $campaign['id'] ? $campaign : $c, $all);
    }, $look === null ? null : static fn () => lookKeep($db, $user, (string) $campaign['id'], $look));
}

require_once __DIR__ . '/screen-release.php';
