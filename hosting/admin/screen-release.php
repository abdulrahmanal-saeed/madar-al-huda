<?php
declare(strict_types=1);

require_once __DIR__ . '/campaign-release.php';

/*
 * M5-06: the draft of a screen or of the main tabs, and its way to readers. Approval works exactly as for a campaign (campaign-release.php):
 * what readers have now plus this one change, seen first in the app itself. "Stop" gives readers the arrangement the app came with.
 */

const SCREEN_DOMAIN = 'screen';
const SCREEN_NAMES = ['home' => ['ar' => 'الرئيسية', 'en' => 'Home'], 'library' => ['ar' => 'المكتبة', 'en' => 'Library'], 'worship' => ['ar' => 'العبادات', 'en' => 'Worship'], 'academy' => ['ar' => 'الأكاديمية', 'en' => 'Academy'], 'navigation' => ['ar' => 'التبويبات', 'en' => 'Main tabs']];
const SCREEN_UNDO_STEPS = 30;

function screenTables(PDO $db): void
{
    campaignTables($db);
    $db->exec('CREATE TABLE IF NOT EXISTS screen_undo(id INTEGER PRIMARY KEY AUTOINCREMENT, place TEXT NOT NULL, body TEXT NOT NULL, made_at INTEGER NOT NULL)');
}

/** What the draft holds at [$place]: a screen, "navigation", or "campaign:<id>" for the Home of one campaign. */
function screenDraft(array $body, string $place): ?array
{
    if ($place === 'navigation') return $body['navigation'] ?? null;
    if (str_starts_with($place, 'campaign:')) return campaignFind($body, substr($place, 9))['layout'];
    if (!in_array($place, SCREENS, true)) throw new InvalidArgumentException(m2L('شاشة غير معروفة.', 'Unknown screen.'));
    return ($body['layouts'] ?? screensNone())[$place];
}

function screenDraftWith(array $body, string $place, ?array $value): array
{
    if ($place === 'navigation') $body['navigation'] = $value;
    elseif (str_starts_with($place, 'campaign:')) foreach ($body['campaigns'] as &$c) { if ($c['id'] === substr($place, 9)) $c['layout'] = $value; }
    else $body['layouts'] = [$place => $value] + ($body['layouts'] ?? screensNone());
    unset($c);
    return $body;
}

/** The screen whose rules [$place] follows. */
function screenOf(string $place): string { return str_starts_with($place, 'campaign:') ? 'home' : $place; }

/** Changes one place of the draft; [$revision] is the draft the owner was looking at. [$work] gets the blocks (or tabs) and the whole draft. */
function screenEdit(PDO $db, array $user, int $revision, string $place, callable $work): void
{
    m3AssertAllowed($user, 'm3_draft_save');
    screenTables($db);
    m3MutateDraft($db, $user, static function (array $body) use ($db, $revision, $place, $work): array {
        if (m3Draft($db)['revision'] !== $revision) throw new InvalidArgumentException(m2L('تغيّرت المسودة منذ فتحت الصفحة. راجعها ثم أعد الحفظ.', 'The draft changed since you opened the page. Look again, then save.'));
        $before = screenDraft($body, $place);
        $after = $work($before, $body);
        if ($after === $before) return $body;
        screenRemember($db, $place, $before);
        return screenDraftWith($body, $place, $after);
    }, 'screen ' . $place);
}

/** Keeps what the draft held, for "undo". */
function screenRemember(PDO $db, string $place, ?array $was): void
{
    $db->prepare('INSERT INTO screen_undo(place, body, made_at) VALUES(?,?,?)')->execute([$place, encode(['was' => $was]), time()]);
    $db->prepare('DELETE FROM screen_undo WHERE place = ? AND id NOT IN (SELECT id FROM screen_undo WHERE place = ? ORDER BY id DESC LIMIT ' . SCREEN_UNDO_STEPS . ')')->execute([$place, $place]);
}

function screenUndoLeft(PDO $db, string $place): int
{
    $q = $db->prepare('SELECT COUNT(*) FROM screen_undo WHERE place = ?');
    $q->execute([$place]);
    return (int) $q->fetchColumn();
}

/** One step back, and the step is gone; the published release is not touched. */
function screenUndo(PDO $db, array $user, int $revision, string $place): void
{
    m3AssertAllowed($user, 'm3_draft_save');
    screenTables($db);
    m3MutateDraft($db, $user, static function (array $body) use ($db, $revision, $place): array {
        if (m3Draft($db)['revision'] !== $revision) throw new InvalidArgumentException(m2L('تغيّرت المسودة منذ فتحت الصفحة. راجعها ثم أعد الحفظ.', 'The draft changed since you opened the page. Look again, then save.'));
        $q = $db->prepare('SELECT id, body FROM screen_undo WHERE place = ? ORDER BY id DESC LIMIT 1');
        $q->execute([$place]);
        $step = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('لا توجد خطوة للتراجع عنها.', 'There is no step to undo.'));
        $db->prepare('DELETE FROM screen_undo WHERE id = ?')->execute([$step['id']]);
        return screenDraftWith($body, $place, json_decode($step['body'], true, 64, JSON_THROW_ON_ERROR)['was']);
    }, 'screen undo ' . $place);
}

/** campaignPlan for "screen:<place>": the same facts, for one screen or for the tabs. */
function screenPlan(PDO $db, string $id, string $target, string $mode, ?int $now = null): array
{
    $place = substr($id, 7);
    if (!isset(SCREEN_NAMES[$place])) throw new InvalidArgumentException(m2L('شاشة غير معروفة.', 'Unknown screen.'));
    $live = campaignLive($db, $target);
    $layouts = $live['payload']['layouts'] ?? screensNone();
    $navigation = $live['payload']['navigation'] ?? null;
    $before = $place === 'navigation' ? $navigation : $layouts[$place];
    $after = $mode === 'publish' ? screenDraft(m3Draft($db)['body'], $place) : null;
    if ($mode === 'withdraw' && $before === null) throw new InvalidArgumentException(m2L('المستخدمون على الترتيب الأصلي بالفعل.', 'Readers already have the original arrangement.'));
    $problems = [];
    if ($mode === 'publish') {
        if ($after === null) $problems[] = m2L('المسودة على الترتيب الأصلي. ابدأ التعديل أولًا.', 'The draft is the original arrangement. Start a change first.');
        elseif ($before !== null && m3CanonicalJson($before) === m3CanonicalJson($after)) $problems[] = m2L('هذه النسخة عند المستخدمين بالفعل.', 'Readers already have this version.');
        if ($place !== 'navigation') array_push($problems, ...screenProblems($db, $after));
    }
    $change = $place === 'navigation' ? ['navigation' => $after] : ['layouts' => [$place => $after] + $layouts];
    $campaigns = array_values(array_filter($live['campaigns'], static fn (array $c): bool => campaignNext($c['window'], campaignToday($now)) !== null));
    $payload = campaignPayload($db, $live, $campaigns, false, $change);
    try { m3ValidatePayloadForActivation($db, $payload); } catch (InvalidArgumentException $e) { $problems[] = $e->getMessage(); }
    try { $key = m3ResolveSigner($db)[0]; } catch (Throwable) { $key = ''; $problems[] = m2L('مفتاح التوقيع غير جاهز على الخادم.', 'The signing key is not ready on the server.'); }
    $parts = ['revision' => ['screen' => hash('sha256', m3CanonicalJson(['is' => $after])), 'mode' => $mode], 'assets' => $place === 'navigation' ? [] : array_map(static fn (array $p): array => [$p['place'], $p['ref']['sha256'] ?? $p['ref']['asset']], screenPictures($place, $after)),
        'dependencies' => ['campaigns' => array_column($campaigns, 'id'), 'key' => $key], 'liveBase' => $live['row'] === null ? 'none' : (string) $live['row']['manifest_sha256'],
        'renderer' => ['id' => 'screen-layout/1', 'visualChange' => $mode !== 'withdraw'], 'audience' => ['target' => $target, 'readers' => ['newer-app'], 'locales' => ['ar', 'en']], 'schedule' => null];
    return ['id' => $id, 'name' => SCREEN_NAMES[$place], 'target' => $target, 'mode' => $mode, 'before' => $before, 'after' => $after, 'others' => [], 'campaigns' => $campaigns, 'live' => $live, 'payload' => $payload, 'change' => $change, 'domain' => SCREEN_DOMAIN,
        'problems' => array_values(array_unique($problems)), 'parts' => $parts, 'subject' => "{$target}:{$id}"];
}
