<?php
declare(strict_types=1);

require_once __DIR__ . '/screen-release.php';
require_once __DIR__ . '/ops.php';

/*
 * M7-05 (GATE-M7, REQ-140): what the screen editor adds behind MADAR_M7. A step taken back can be taken again; what readers have stands beside
 * the draft, as two versions of the app and two sizes would show it; every difference and every conflict has its exact path. Only the pane that
 * shows what an approval would send, in the newest reader, counts as having been looked at.
 */

/** Versions of the app on Google Play and what each can read: the schema of the configuration, and from which build its screens are known. */
const SCREEN_READERS = ['8' => ['schema' => 2, 'name' => ['نسخة 8 (الأحدث)', 'Version 8 (newest)']], '7' => ['schema' => 2, 'name' => ['نسخة 7', 'Version 7']], '6' => ['schema' => 1, 'name' => ['نسخة 6 وأقدم', 'Version 6 and older']]];
const SCREEN_SIZES = ['390' => ['هاتف', 'Phone'], '320' => ['هاتف صغير', 'Small phone'], '820' => ['جهاز لوحي', 'Tablet']];
/** What a comparison may be asked for; the first value of each is the ordinary one. */
const SCREEN_VIEW_ASKS = ['lang' => ['ar' => ['عربي', 'Arabic'], 'en' => ['إنجليزي', 'English']], 'mode' => ['light' => ['فاتح', 'Light'], 'dark' => ['داكن', 'Dark']], 'text' => ['1' => ['عادي', 'Ordinary'], '1.5' => ['كبير 150%', 'Large 150%'], '2' => ['كبير جدًا 200%', 'Very large 200%']],
    'day' => ['' => ['اليوم', 'Today'], 'ramadan' => ['أول رمضان', 'First day of Ramadan'], 'eid' => ['يوم العيد', 'Eid']], 'pictures' => ['on' => ['موجودة', 'There'], 'off' => ['لم تصل للجهاز', 'Did not reach the device']]];
const SCREEN_VIEWS_MAX = 12;

function screenCompareTables(PDO $db): void
{
    screenTables($db);
    $db->exec('CREATE TABLE IF NOT EXISTS screen_redo(id INTEGER PRIMARY KEY AUTOINCREMENT, place TEXT NOT NULL, body TEXT NOT NULL, after_sha TEXT NOT NULL, made_at INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS screen_views(actor TEXT NOT NULL, name TEXT NOT NULL, body TEXT NOT NULL, saved_at INTEGER NOT NULL, PRIMARY KEY(actor, name))');
    if (!in_array('view', array_column($db->query('PRAGMA table_info(m3_preview_tokens)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) $db->exec('ALTER TABLE m3_preview_tokens ADD COLUMN view TEXT');
}

function screenSha(?array $value): string { return hash('sha256', m3CanonicalJson(['is' => $value])); }

// ---- A step taken back, and taken again ----------------------------------------------------------------------------------------------------

/** The step that "again" would bring: only while the draft is still what the undo left. */
function screenRedoStep(PDO $db, string $place, ?array $now): ?array
{
    $q = $db->prepare('SELECT id, body, after_sha FROM screen_redo WHERE place = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$place]);
    $step = $q->fetch(PDO::FETCH_ASSOC);
    return $step !== false && hash_equals($step['after_sha'], screenSha($now)) ? $step : null;
}

/** Called inside the undo: what is left behind can be brought again. */
function screenRedoKeep(PDO $db, string $place, ?array $left, ?array $now): void
{
    $db->prepare('INSERT INTO screen_redo(place, body, after_sha, made_at) VALUES(?,?,?,?)')->execute([$place, encode(['was' => $left]), screenSha($now), time()]);
}

function screenRedo(PDO $db, array $user, int $revision, string $place): void
{
    m3AssertAllowed($user, 'm3_draft_save');
    screenCompareTables($db);
    m3MutateDraft($db, $user, static function (array $body) use ($db, $revision, $place): array {
        screenSameRevision($db, $revision, $place);
        $now = screenDraft($body, $place);
        $step = screenRedoStep($db, $place, $now) ?? throw new InvalidArgumentException(m2L('لا توجد خطوة لإعادتها.', 'There is no step to do again.'));
        $db->prepare('DELETE FROM screen_redo WHERE id = ?')->execute([$step['id']]);
        $next = json_decode($step['body'], true, 64, JSON_THROW_ON_ERROR)['was'];
        screenRemember($db, $place, $now, false);
        // The step before it, if any, waits for exactly what this one brings.
        return screenDraftWith($body, $place, $next);
    }, 'screen redo ' . $place);
}

// ---- Two people, or two tabs, on one draft --------------------------------------------------------------------------------------------------

/** The change the other page made, with its paths: at most [$max] lines. @return list<string> */
function screenConflict(PDO $db, int $revision, string $place, int $max = 4): array
{
    $was = m3DraftRevisionBody($db, $revision);
    $now = m3Draft($db)['body'];
    if ($was === null) return [];
    $places = [$place, ...array_diff([...array_keys(SCREEN_NAMES + DESIGN_NAMES)], [$place])];
    $out = [];
    foreach ($places as $p) {
        try { $diff = screenDiff($p, screenDraft($was, $p), screenDraft($now, $p)); } catch (InvalidArgumentException) { continue; }
        foreach ($diff as $d) $out[] = screenDiffLine($d);
    }
    return count($out) > $max ? [...array_slice($out, 0, $max), m2L('و' . (count($out) - $max) . ' غيرها', 'and ' . (count($out) - $max) . ' more')] : $out;
}

// ---- What changed, with its path ------------------------------------------------------------------------------------------------------------

const SCREEN_FIELD_NAMES = ['title' => ['العنوان', 'Title'], 'body' => ['النص', 'Text'], 'ar' => ['بالعربية', 'in Arabic'], 'en' => ['بالإنجليزية', 'in English'], 'icon' => ['الأيقونة', 'Symbol'], 'surface' => ['الخلفية', 'Background'], 'columns' => ['الأعمدة', 'Columns'], 'when' => ['وقت الظهور', 'When it shows'],
    'target' => ['يفتح', 'Opens'], 'asset' => ['الصورة', 'Picture'], 'crop' => ['القص', 'Crop'], 'visible' => ['الظهور', 'Shown'], 'label' => ['الاسم', 'Name'], 'wide' => ['الشاشة العريضة', 'Wide screen'], 'current' => ['أيقونة التبويب المفتوح', 'Symbol of the open tab'], 'type' => ['النوع', 'Kind'],
    'light' => ['الفاتح', 'Light side'], 'dark' => ['الداكن', 'Dark side'], 'artwork' => ['الصور', 'Pictures'], 'tokens' => ['المقاسات', 'Measures'], 'splash' => ['شاشة البداية', 'Start screen'], 'loader' => ['التحميل', 'Loader']];
/** Read as one value, not field by field. */
const SCREEN_WHOLE = ['when', 'asset'];

function screenPathRoot(string $place): string { return isset(SCREENS_BY_NAME[$place]) ? "layouts.$place" : (str_starts_with($place, 'campaign:') ? 'campaigns[' . substr($place, 9) . '].layout' : ($place === 'theme' ? 'design' : $place)); }

/** @return list<array{kind: string, path: string, where: list<string>, was: mixed, now: mixed, key: string}> added, removed, moved, changed */
function screenDiff(string $place, ?array $before, ?array $after): array
{
    if ($before === $after) return [];
    $out = [];
    $named = static fn (mixed $list): bool => is_array($list) && array_is_list($list) && $list !== [] && array_filter($list, static fn (mixed $i): bool => !is_array($i) || !is_string($i['id'] ?? null)) === [];
    $call = static fn (array $item): string => isset($item['type'], SCREEN_TYPE_NAMES[$item['type']]) ? screenBlockName($item) : screenCalled('SCREEN_TAB_NAMES', (string) $item['id']);
    $walk = static function (mixed $a, mixed $b, string $path, array $where, string $key) use (&$walk, &$out, $named, $call): void {
        if ($a === $b) return;
        if (($named($a) || $a === []) && ($named($b) || $b === [])) {
            $old = array_column($a, null, 'id'); $new = array_column($b, null, 'id');
            $at = array_flip(array_column($a, 'id'));
            // Of the ones in both lists, the longest run still in its order stayed; the others moved.
            $stay = array_fill_keys(screenRun(array_values(array_filter(array_column($b, 'id'), static fn (string $id): bool => isset($old[$id]))), $at), true);
            foreach ($a as $i => $item) if (!isset($new[$item['id']])) $out[] = ['kind' => 'removed', 'path' => "{$path}[$i]", 'where' => [...$where, $call($item)], 'was' => $item, 'now' => null, 'key' => $item['id'], 'at' => $i];
            foreach ($b as $i => $item) {
                $here = [...$where, $call($item)];
                if (!isset($old[$item['id']])) { $out[] = ['kind' => 'added', 'path' => "{$path}[$i]", 'where' => $here, 'was' => null, 'now' => $item, 'key' => $item['id'], 'at' => $i]; continue; }
                if (!isset($stay[$item['id']])) $out[] = ['kind' => 'moved', 'path' => "{$path}[$i]", 'where' => $here, 'was' => $at[$item['id']] + 1, 'now' => $i + 1, 'key' => $item['id'], 'at' => $i];
                $walk($old[$item['id']], $item, "{$path}[$i]", $here, '');
            }
            return;
        }
        if (is_array($a) && is_array($b) && !in_array($key, SCREEN_WHOLE, true) && !($a !== [] && array_is_list($a)) && !($b !== [] && array_is_list($b))) {
            foreach (array_keys($a + $b) as $k) $walk($a[$k] ?? null, $b[$k] ?? null, "$path.$k", $k === 'items' || $k === 'tabs' ? $where : [...$where, isset(SCREEN_FIELD_NAMES[$k]) ? m2L(...SCREEN_FIELD_NAMES[$k]) : (string) $k], (string) $k);
            return;
        }
        $out[] = ['kind' => 'changed', 'path' => $path, 'where' => $where, 'was' => $a, 'now' => $b, 'key' => $key, 'at' => 0];
    };
    $walk($before ?? [], $after ?? [], screenPathRoot($place), [m2L(...array_values((SCREEN_NAMES + DESIGN_NAMES)[$place] ?? ['ar' => 'رئيسية الحملة', 'en' => 'Home of the campaign']))], '');
    if (in_array($place, ['navigation', 'theme', 'style', 'words'], true)) return $out;
    // A block that left one section and is in another is one move, also when the section around it is new or gone.
    $index = static function (?array $blocks, string $path, array $where) use (&$index, $call): array {
        $all = [];
        foreach ($blocks ?? [] as $i => $b) $all += [$b['id'] => ['block' => $b, 'path' => "{$path}[$i]", 'where' => [...$where, $call($b)]]] + $index($b['items'], "{$path}[$i].items", [...$where, $call($b)]);
        return $all;
    };
    $old = $index($before, screenPathRoot($place), []);
    $new = $index($after, screenPathRoot($place), []);
    $told = [];
    for ($i = 0; $i < count($out); $i++) {
        $d = $out[$i];
        if (!in_array($d['kind'], ['added', 'removed'], true) || !isset($old[$d['key']], $new[$d['key']])) continue;
        $out[$i]['kind'] = '';
        if (isset($told[$d['key']])) continue;
        $told[$d['key']] = true;
        [$from, $to] = [$old[$d['key']], $new[$d['key']]];
        $out[] = ['kind' => 'moved', 'path' => $to['path'], 'where' => $to['where'], 'was' => implode(' ← ', $from['where']), 'now' => implode(' ← ', $to['where']), 'key' => $d['key'], 'at' => 0];
        $walk($from['block'], $to['block'], $to['path'], $to['where'], '');
    }
    return array_values(array_filter($out, static fn (array $d): bool => $d['kind'] !== ''));
}

/** The longest part of [$ids] that rises by [$at]. @return list<string> */
function screenRun(array $ids, array $at): array
{
    $best = [];
    foreach ($ids as $i => $id) {
        $best[$i] = [$id];
        for ($j = 0; $j < $i; $j++) if ($at[$ids[$j]] < $at[$id] && count($best[$j]) >= count($best[$i])) $best[$i] = [...$best[$j], $id];
    }
    usort($best, static fn (array $a, array $b): int => count($b) <=> count($a));
    return $best[0] ?? [];
}

/** The name a page gives to a value; where the pages are not loaded, the value itself. */
function screenCalled(string $names, string $value): string { return defined($names) && isset(constant($names)[$value]) ? m2L(...constant($names)[$value]) : $value; }

/** One value in words. Nothing raw longer than a line. */
function screenValueWords(string $key, mixed $v): string
{
    if ($key === 'visible') return $v === true ? m2L('ظاهر', 'shown') : m2L('مخفي', 'hidden');
    if ($v === null || $v === '' || $v === []) return m2L('فارغ', 'empty');
    if ($key === 'when' && is_array($v) && function_exists('screenWhenWords')) return screenWhenWords($v);
    if ($key === 'icon' && is_string($v)) return screenCalled('SCREEN_ICON_NAMES', $v);
    if ($key === 'surface' && is_string($v)) return screenCalled('SCREEN_SURFACE_NAMES', $v);
    if (is_bool($v)) return $v ? m2L('نعم', 'yes') : m2L('لا', 'no');
    if (is_array($v)) return isset($v['asset']) || isset($v['key']) || isset($v['sha256']) ? m2L('صورة ', 'picture ') . mb_strimwidth((string) ($v['key'] ?? $v['asset'] ?? $v['sha256']), 0, 40, '…') : mb_strimwidth(m3CanonicalJson($v), 0, 80, '…');
    return mb_strimwidth((string) $v, 0, 120, '…');
}

function screenDiffLine(array $d): string
{
    $where = implode(' ← ', $d['where']);
    return match ($d['kind']) {
        'added' => m2L('أُضيف: ', 'Added: ') . $where,
        'removed' => m2L('خرج: ', 'Taken out: ') . $where,
        'moved' => m2L('انتقل: ', 'Moved: ') . $where . ' · ' . (is_int($d['was']) ? m2L("من المكان {$d['was']} إلى {$d['now']}", "from place {$d['was']} to {$d['now']}") : m2L('كان في: ', 'it was in: ') . $d['was']),
        default => m2L('تغيّر: ', 'Changed: ') . $where . ' · ' . m2L('كان', 'was') . ' «' . screenValueWords($d['key'], $d['was']) . '» ' . m2L('وصار', 'and is') . ' «' . screenValueWords($d['key'], $d['now']) . '»',
    };
}

/** What readers have at [$place], to compare with: the approved arrangement, or the one the app came with. */
function screenBase(array $live, string $place): ?array
{
    $now = screenLive($live, $place);
    if ($now !== null || in_array($place, ['theme', 'style', 'words'], true)) return $now;
    return $place === 'navigation' ? screenNavigationStart() : screenStart(screenOf($place), ['home' => $live['payload']['home'] ?? m3DefaultDraft()['home']]);
}

// ---- Two versions of the app ----------------------------------------------------------------------------------------------------------------

/**
 * What one version of the app does with a release: `ignored` parts it never receives, `refused` parts for which it drops the whole release and
 * keeps the one it has. Each with its path. @return array{ignored: list<string>, refused: list<array{path: string, route: string, since: int}>}
 */
function screenReaderSees(array $payload, string $reader): array
{
    $out = ['ignored' => [], 'refused' => []];
    $kept = SCREEN_READERS[$reader]['schema'] >= 2 ? M3_NEWER_KEYS : [];
    foreach (array_diff(M3_NEWER_KEYS, $kept) as $key) foreach (is_array($payload[$key] ?? null) ? $payload[$key] : [] as $k => $v) {
        if ($v === null || $v === [] || $v === '') continue;
        $path = $key . (array_is_list($payload[$key]) ? "[$k]" : ".$k");
        if (in_array($key, ['navigation', 'style', 'words'], true)) $path = $key;
        $out['ignored'][$path] = $path;
    }
    if (SCREEN_READERS[$reader]['schema'] < 3) foreach ($payload[M3_LOOK_KEY] ?? [] as $k => $v) $out['ignored'][] = M3_LOOK_KEY . "[$k]";
    $out['ignored'] = array_values($out['ignored']);
    $walk = static function (mixed $v, string $path) use (&$walk, &$out, $reader): void {
        if (is_string($v) && (M3_ROUTES_SINCE[$v] ?? 0) > (int) $reader) $out['refused'][] = ['path' => $path, 'route' => $v, 'since' => M3_ROUTES_SINCE[$v]];
        if (is_array($v)) foreach ($v as $k => $i) $walk($i, is_int($k) ? "{$path}[$k]" : ltrim("$path.$k", '.'));
    };
    $walk(array_diff_key($payload, array_flip([...array_diff(M3_NEWER_KEYS, $kept), M3_LOOK_KEY])), '');
    return $out;
}

/** The release as [$reader] would show it. One that it refuses leaves it with [$before]. */
function screenReaderPayload(array $payload, array $before, string $reader): array
{
    if (screenReaderSees($payload, $reader)['refused'] !== []) $payload = $before;
    return SCREEN_READERS[$reader]['schema'] >= 2 ? m3PayloadForOlder($payload, 2) : m3PayloadForOlder($payload);
}

// ---- The comparison -------------------------------------------------------------------------------------------------------------------------

/** What was asked for, and nothing else. @return array{readers: list<string>, sizes: list<string>, lang: string, mode: string, text: string, day: string, pictures: string} */
function screenViewClean(array $in): array
{
    $two = static function (mixed $v, array $known): array {
        $v = array_values(array_unique(array_filter(is_array($v) ? array_map(static fn (mixed $x): string => is_string($x) || is_int($x) ? (string) $x : '', $v) : [], static fn (string $x): bool => isset($known[$x]))));
        foreach (array_keys($known) as $k) if (count($v) < 2 && !in_array((string) $k, $v, true)) $v[] = (string) $k;
        return array_slice($v, 0, 2);
    };
    $out = ['readers' => $two($in['readers'] ?? ['8', '6'], SCREEN_READERS), 'sizes' => $two($in['sizes'] ?? ['390', '320'], SCREEN_SIZES)];
    foreach (SCREEN_VIEW_ASKS as $k => $values) $out[$k] = is_string($in[$k] ?? null) && isset($values[$in[$k]]) ? $in[$k] : (string) array_key_first($values);
    return $out;
}

/** The four cases of a comparison: each version at each size. @return list<array{reader: string, size: string}> */
function screenCases(array $view): array
{
    $out = [];
    foreach ($view['readers'] as $r) foreach ($view['sizes'] as $s) $out[] = ['reader' => $r, 'size' => $s];
    return $out;
}

/** Private previews of both sides of every case. @return array{of: string, view: array, at: int, panes: list<array{live: string, new: string}>} */
function screenCompareMake(PDO $db, array $user, string $id, string $target, array $view, ?int $now = null): array
{
    m3AssertAllowed($user, 'm3_preview_create');
    return locked($db, static function () use ($db, $user, $id, $target, $view, $now): array {
        m3Prepare($db);
        screenCompareTables($db);
        $now ??= time();
        $plan = campaignPlan($db, $id, $target, 'publish', $now);
        $of = m4PreviewFingerprint($plan['domain'], $plan['subject'], 'publish', $plan['parts']);
        $newest = (string) array_key_first(SCREEN_READERS);
        $add = $db->prepare('INSERT INTO m3_preview_tokens(token_hash, actor, draft_revision, created_at, expires_at, campaign, target, mode, fingerprint, view) VALUES(?,?,?,?,?,?,?,?,?,?)');
        $revision = m3Draft($db)['revision'];
        $panes = [];
        foreach (screenCases($view) as $i => $case) foreach (['live', 'new'] as $side) {
            $asks = m3CanonicalJson(['of' => $of, 'side' => $side] + $case + array_diff_key($view, ['readers' => 1, 'sizes' => 1]));
            $token = bin2hex(random_bytes(24));
            // Only the new side in the newest version is what an approval sends; no other pane can stand for it.
            $add->execute([hash('sha256', $token), m3Actor($user), $revision, $now, $now + M3_PREVIEW_TTL, $id, $target, 'publish', $side === 'new' && $case['reader'] === $newest ? $of : hash('sha256', "$of\n$asks"), $asks]);
            $panes[$i][$side] = $token;
        }
        m3Event($db, m3Actor($user), 'm3.preview.create', 'm3_preview', 'compare:' . $id, $target, 'success', 0);
        return ['of' => $of, 'view' => $view, 'at' => $now, 'panes' => $panes];
    });
}

/** The payload of one pane, or a refusal when anything moved since the comparison was made. */
function screenViewPayload(PDO $db, array $row, int $now): array
{
    $asks = json_decode((string) $row['view'], true, 8, JSON_THROW_ON_ERROR);
    $plan = campaignPlan($db, (string) $row['campaign'], (string) $row['target'], 'publish', $now);
    if (!hash_equals((string) $asks['of'], m4PreviewFingerprint($plan['domain'], $plan['subject'], 'publish', $plan['parts']))) throw new InvalidArgumentException('The draft or what readers have changed after this comparison was made.');
    $db->prepare('UPDATE m3_preview_tokens SET served_at = COALESCE(served_at, ?) WHERE token_hash = ?')->execute([$now, $row['token_hash']]);
    $live = campaignPayload($db, $plan['live'], $plan['live']['campaigns'], true);
    if ($asks['side'] === 'live') return screenReaderPayload($live, $live, $asks['reader']);
    return screenReaderPayload(campaignPayload($db, $plan['live'], $plan['campaigns'], true, $plan['change']), $live, $asks['reader']);
}

/**
 * Which conditions of exactly this version were opened, and by which reader of the design. Opening is what the server can know; whether both
 * sides look right is for the eye. The phone's own row is never filled from here. @return list<array{reader: string, size: string, asks: array, live: ?int, new: ?int}>
 */
function screenParity(PDO $db, string $actor, string $of): array
{
    $q = $db->prepare('SELECT view, served_at FROM m3_preview_tokens WHERE actor = ? AND view IS NOT NULL AND served_at IS NOT NULL AND revoked_at IS NULL ORDER BY served_at');
    $q->execute([$actor]);
    $rows = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $a = json_decode((string) $r['view'], true, 8, JSON_THROW_ON_ERROR);
        if (!hash_equals($of, (string) $a['of'])) continue;
        $asks = array_diff_key($a, ['of' => 1, 'side' => 1]);
        $rows[m3CanonicalJson($asks)] ??= ['reader' => $a['reader'], 'size' => $a['size'], 'asks' => $asks, 'live' => null, 'new' => null];
        $rows[m3CanonicalJson($asks)][$a['side']] = (int) $r['served_at'];
    }
    return array_values($rows);
}

// ---- Ways of looking, kept for each person --------------------------------------------------------------------------------------------------

/** @return array<string, array> */
function screenViews(PDO $db, string $actor): array
{
    $q = $db->prepare('SELECT name, body FROM screen_views WHERE actor = ? ORDER BY saved_at DESC');
    $q->execute([$actor]);
    return array_map(static fn (string $b): array => screenViewClean(json_decode($b, true) ?: []), $q->fetchAll(PDO::FETCH_KEY_PAIR));
}

function screenViewSave(PDO $db, string $actor, string $name, array $view): void
{
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));
    if ($name === '' || mb_strlen($name) > 40) throw new InvalidArgumentException(m2L('اكتب اسمًا حتى 40 حرفًا.', 'Give a name of up to 40 letters.'));
    $all = screenViews($db, $actor);
    if (!isset($all[$name]) && count($all) >= SCREEN_VIEWS_MAX) throw new InvalidArgumentException(m2L('الحد 12 طريقة عرض. احذف واحدة أولًا.', 'Up to 12 views. Delete one first.'));
    $db->prepare('INSERT OR REPLACE INTO screen_views(actor, name, body, saved_at) VALUES(?,?,?,?)')->execute([$actor, $name, encode(screenViewClean($view)), time()]);
}

function screenViewDelete(PDO $db, string $actor, string $name): void
{
    $q = $db->prepare('DELETE FROM screen_views WHERE actor = ? AND name = ?');
    $q->execute([$actor, $name]);
    if ($q->rowCount() !== 1) throw new InvalidArgumentException(m2L('طريقة العرض غير موجودة.', 'That view does not exist.'));
}
