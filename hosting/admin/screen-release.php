<?php
declare(strict_types=1);

require_once __DIR__ . '/campaign-release.php';

/*
 * M5-06: the draft of a screen or of the main tabs, and its way to readers. Approval works exactly as for a campaign (campaign-release.php):
 * what readers have now plus this one change, seen first in the app itself. "Stop" gives readers the arrangement the app came with.
 */

const SCREEN_DOMAIN = 'screen';
const SCREENS_BY_NAME = ['home' => 1, 'library' => 1, 'worship' => 1, 'academy' => 1];
const SCREEN_NAMES = ['home' => ['ar' => 'الرئيسية', 'en' => 'Home'], 'library' => ['ar' => 'المكتبة', 'en' => 'Library'], 'worship' => ['ar' => 'العبادات', 'en' => 'Worship'], 'academy' => ['ar' => 'الأكاديمية', 'en' => 'Academy'], 'navigation' => ['ar' => 'التبويبات', 'en' => 'Main tabs']];
/** M5-07: the parts of the design studio go to readers in the same way. */
const DESIGN_NAMES = ['theme' => ['ar' => 'الثيم', 'en' => 'Theme'], 'style' => ['ar' => 'شكل المكونات والحركة', 'en' => 'Parts and motion'], 'words' => ['ar' => 'النصوص والبداية', 'en' => 'Words and start']];
const SCREEN_UNDO_STEPS = 30;

function screenTables(PDO $db): void
{
    campaignTables($db);
    $db->exec('CREATE TABLE IF NOT EXISTS screen_undo(id INTEGER PRIMARY KEY AUTOINCREMENT, place TEXT NOT NULL, body TEXT NOT NULL, made_at INTEGER NOT NULL)');
}

/** What the draft holds at [$place]: a screen, "navigation", or "campaign:<id>" for the Home of one campaign. */
function screenDraft(array $body, string $place): ?array
{
    if (in_array($place, ['navigation', 'style', 'words'], true)) return $body[$place] ?? null;
    if ($place === 'theme') return $body['design'];
    if (str_starts_with($place, 'campaign:')) return campaignFind($body, substr($place, 9))['layout'];
    if (!in_array($place, SCREENS, true)) throw new InvalidArgumentException(m2L('شاشة غير معروفة.', 'Unknown screen.'));
    return ($body['layouts'] ?? screensNone())[$place];
}

function screenDraftWith(array $body, string $place, ?array $value): array
{
    if (in_array($place, ['navigation', 'style', 'words'], true)) $body[$place] = $value;
    elseif ($place === 'theme') $body['design'] = $value ?? m3DefaultDraft()['design'];
    elseif (str_starts_with($place, 'campaign:')) foreach ($body['campaigns'] as &$c) { if ($c['id'] === substr($place, 9)) $c['layout'] = $value; }
    else $body['layouts'] = [$place => $value] + ($body['layouts'] ?? screensNone());
    unset($c);
    return $body;
}

/** The screen whose rules [$place] follows. */
function screenOf(string $place): string { return str_starts_with($place, 'campaign:') ? 'home' : $place; }

/** The first day the arrangement at [$place] shows: a campaign's own first day, or null for now. */
function screenFirstDay(array $body, string $place): ?string
{
    return str_starts_with($place, 'campaign:') ? campaignNext(campaignFind($body, substr($place, 9))['window'], campaignToday())['from'] ?? null : null;
}

/** Refuses work on a draft that is no longer the one on the page; with M7 it names what the other page changed. */
function screenSameRevision(PDO $db, int $revision, string $place): void
{
    if (m3Draft($db)['revision'] === $revision) return;
    $what = opsEnabled() ? screenConflict($db, $revision, $place) : [];
    throw new InvalidArgumentException(m2L('تغيّرت المسودة منذ فتحت الصفحة. راجعها ثم أعد الحفظ.', 'The draft changed since you opened the page. Look again, then save.') . ($what === [] ? '' : ' ' . m2L('الذي تغيّر: ', 'What changed: ') . implode(' | ', $what)));
}

/** Changes one place of the draft; [$revision] is the draft the owner was looking at. [$work] gets the blocks (or tabs) and the whole draft. */
function screenEdit(PDO $db, array $user, int $revision, string $place, callable $work): void
{
    m3AssertAllowed($user, 'm3_draft_save');
    screenTables($db);
    m3MutateDraft($db, $user, static function (array $body) use ($db, $revision, $place, $work): array {
        screenSameRevision($db, $revision, $place);
        $before = screenDraft($body, $place);
        $after = $work($before, $body);
        if ($after === $before) return $body;
        screenRemember($db, $place, $before);
        return screenDraftWith($body, $place, $after);
    }, 'screen ' . $place);
}

/** Keeps what the draft held, for "undo". A [$fresh] change leaves nothing to do again. */
function screenRemember(PDO $db, string $place, ?array $was, bool $fresh = true): void
{
    if ($fresh && opsEnabled()) { screenCompareTables($db); $db->prepare('DELETE FROM screen_redo WHERE place = ?')->execute([$place]); }
    $db->prepare('INSERT INTO screen_undo(place, body, made_at) VALUES(?,?,?)')->execute([$place, encode(['was' => $was]), time()]);
    $db->prepare('DELETE FROM screen_undo WHERE place = ? AND id NOT IN (SELECT id FROM screen_undo WHERE place = ? ORDER BY id DESC LIMIT ' . SCREEN_UNDO_STEPS . ')')->execute([$place, $place]);
}

function screenUndoLeft(PDO $db, string $place): int
{
    $q = $db->prepare('SELECT COUNT(*) FROM screen_undo WHERE place = ?');
    $q->execute([$place]);
    return (int) $q->fetchColumn();
}

/** One step back; with M7 it can be taken again (screenRedo); the published release is not touched. */
function screenUndo(PDO $db, array $user, int $revision, string $place): void
{
    m3AssertAllowed($user, 'm3_draft_save');
    screenTables($db);
    m3MutateDraft($db, $user, static function (array $body) use ($db, $revision, $place): array {
        screenSameRevision($db, $revision, $place);
        $q = $db->prepare('SELECT id, body FROM screen_undo WHERE place = ? ORDER BY id DESC LIMIT 1');
        $q->execute([$place]);
        $step = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('لا توجد خطوة للتراجع عنها.', 'There is no step to undo.'));
        $db->prepare('DELETE FROM screen_undo WHERE id = ?')->execute([$step['id']]);
        $was = json_decode($step['body'], true, 64, JSON_THROW_ON_ERROR)['was'];
        if (opsEnabled()) { screenCompareTables($db); screenRedoKeep($db, $place, screenDraft($body, $place), $was); }
        return screenDraftWith($body, $place, $was);
    }, 'screen undo ' . $place);
}

/** What readers have at [$place], and null where the app is as it came. */
function screenLive(array $live, string $place): ?array
{
    $payload = $live['payload'] ?? [];
    if ($place === 'theme') return ($payload['design']['enabled'] ?? false) === true ? array_intersect_key($payload, ['design' => 1, 'appearance' => 1]) : null;
    return isset(SCREENS_BY_NAME[$place]) ? ($payload['layouts'][$place] ?? null) : ($payload[$place] ?? null);
}

/** The draft at [$place] as a release would carry it; the theme with every colour of its pair. */
function screenReady(PDO $db, array $body, string $place): ?array
{
    if ($place !== 'theme') return screenDraft($body, $place);
    return array_intersect_key(m3BuildPayload($db, ['design' => ['enabled' => true] + $body['design']] + m3DefaultDraft(), 1), ['design' => 1, 'appearance' => 1]);
}

/** campaignPlan for "screen:<place>": the same facts, for one screen or for the tabs. */
function screenPlan(PDO $db, string $id, string $target, string $mode, ?int $now = null): array
{
    $place = substr($id, 7);
    $name = (SCREEN_NAMES + DESIGN_NAMES)[$place] ?? throw new InvalidArgumentException(m2L('شاشة غير معروفة.', 'Unknown screen.'));
    $screen = isset(SCREENS_BY_NAME[$place]);
    $live = campaignLive($db, $target);
    $before = screenLive($live, $place);
    $after = $mode === 'publish' ? screenReady($db, m3Draft($db)['body'], $place) : null;
    if ($mode === 'withdraw' && $before === null) throw new InvalidArgumentException(m2L('المستخدمون على الأصل بالفعل.', 'Readers already have the original.'));
    $pictures = match (true) { $screen => screenPictures($place, $after), $after === null => [], $place === 'style' => stylePictures($after), $place === 'theme' => themePictures($after['design']), default => [] };
    $problems = [];
    if ($mode === 'publish') {
        if ($after === null) $problems[] = m2L('المسودة على الأصل. ابدأ التعديل أولًا.', 'The draft is the original. Start a change first.');
        elseif ($before !== null && m3CanonicalJson($before) === m3CanonicalJson($after)) $problems[] = m2L('هذه النسخة عند المستخدمين بالفعل.', 'Readers already have this version.');
        array_push($problems, ...($screen ? screenProblems($db, $after) : campaignPictureProblems($pictures)));
    }
    $change = match (true) {
        $screen => ['layouts' => [$place => $after] + ($live['payload']['layouts'] ?? screensNone())],
        $place === 'theme' => $after ?? array_intersect_key(m3BuildPayload($db, m3DefaultDraft(), 1), ['design' => 1, 'appearance' => 1]),
        default => [$place => $after],
    };
    $campaigns = array_values(array_filter($live['campaigns'], static fn (array $c): bool => campaignNext($c['window'], campaignToday($now)) !== null));
    $payload = campaignPayload($db, $live, $campaigns, false, $change);
    try { m3ValidatePayloadForActivation($db, $payload); } catch (InvalidArgumentException $e) { $problems[] = $e->getMessage(); }
    if ($mode === 'publish') array_push($problems, ...m3RouteBuildProblems($payload, campaignTarget($target)[0], (int) ($live['row']['min_app_build'] ?? 0)));
    try { $key = m3ResolveSigner($db)[0]; } catch (Throwable) { $key = ''; $problems[] = m2L('مفتاح التوقيع غير جاهز على الخادم.', 'The signing key is not ready on the server.'); }
    $parts = ['revision' => ['screen' => hash('sha256', m3CanonicalJson(['is' => $after])), 'mode' => $mode], 'assets' => array_map(static fn (array $p): array => [$p['place'], $p['ref']['sha256'] ?? $p['ref']['asset']], $pictures),
        'dependencies' => ['campaigns' => array_column($campaigns, 'id'), 'key' => $key], 'liveBase' => $live['row'] === null ? 'none' : (string) $live['row']['manifest_sha256'],
        'renderer' => ['id' => 'screen-layout/1', 'visualChange' => $mode !== 'withdraw'], 'audience' => ['target' => $target, 'readers' => $place === 'theme' ? ['every-app'] : ['newer-app'], 'locales' => ['ar', 'en']], 'schedule' => null];
    return ['id' => $id, 'name' => $name, 'target' => $target, 'mode' => $mode, 'before' => $before, 'after' => $after, 'others' => [], 'campaigns' => $campaigns, 'live' => $live, 'payload' => $payload, 'change' => $change, 'domain' => SCREEN_DOMAIN,
        'problems' => array_values(array_unique($problems)), 'parts' => $parts, 'subject' => "{$target}:{$id}"];
}

require_once __DIR__ . '/screen-compare.php';
