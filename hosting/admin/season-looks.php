<?php
declare(strict_types=1);

require_once __DIR__ . '/ops.php';

/*
 * M7-07: which launcher icon and which widget look go with a campaign. Both are drawings inside the app: the dashboard names one of them and
 * never sends a picture. The choice is kept beside the draft, not in it, so an older dashboard still reads the draft; readers get it as one
 * extra field of a schema 3 release, and builds 7 and 8 get the same release without it.
 */

/** The names the app knows, from the first build that has them. The app shows «original» for a name it does not know. */
const LOOK_NAMES = ['original' => ['الأصلية', 'Original'], 'ramadan' => ['رمضان', 'Ramadan'], 'eid' => ['العيد', 'Eid'], 'hajj' => ['الحج', 'Hajj']];
const LOOK_NONE = ['icon' => 'original', 'widgets' => 'original'];

function lookTables(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS campaign_looks (campaign TEXT PRIMARY KEY, icon TEXT NOT NULL, widgets TEXT NOT NULL, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL)');
}

/** The choice for one campaign of the draft. @return array{icon: string, widgets: string} */
function lookOf(PDO $db, string $campaign): array
{
    if (!opsEnabled()) return LOOK_NONE;
    lookTables($db);
    $q = $db->prepare('SELECT icon, widgets FROM campaign_looks WHERE campaign = ?');
    $q->execute([$campaign]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: LOOK_NONE;
}

/** Only what differs from the original goes to readers. @param list<string> $campaigns @return list<array{campaign: string, icon: string, widgets: string}> */
function looksOf(PDO $db, array $campaigns): array
{
    $out = [];
    foreach ($campaigns as $id) if (($look = lookOf($db, $id)) !== LOOK_NONE) $out[] = ['campaign' => $id] + $look;
    return $out;
}

/** What readers of this payload have for one campaign. */
function lookLive(?array $payload, string $campaign): array
{
    foreach ($payload['looks'] ?? [] as $look) if ($look['campaign'] === $campaign) return ['icon' => $look['icon'], 'widgets' => $look['widgets']];
    return LOOK_NONE;
}

/** The looks of a release: strict, because it is signed. @param list<string> $campaigns the campaigns of the same release */
function looksValidate(mixed $looks, array $campaigns): array
{
    if (!is_array($looks) || !array_is_list($looks) || $looks === []) throw new InvalidArgumentException('Season looks must be a list with something in it.');
    $seen = [];
    foreach ($looks as $look) {
        if (!is_array($look)) throw new InvalidArgumentException('Season look must be an object.');
        m3ExactKeys($look, ['campaign', 'icon', 'widgets'], 'Season look');
        if (!is_string($look['campaign']) || !in_array($look['campaign'], $campaigns, true) || isset($seen[$look['campaign']])) throw new InvalidArgumentException('Season look names no campaign of this release, or one twice.');
        $seen[$look['campaign']] = true;
        foreach (['icon', 'widgets'] as $part) if (!is_string($look[$part]) || !isset(LOOK_NAMES[$look[$part]])) throw new InvalidArgumentException('Season look is not one of those inside the app.');
        if ($look['icon'] === 'original' && $look['widgets'] === 'original') throw new InvalidArgumentException('Season look changes nothing.');
    }
    return $looks;
}

/** Keeps the choice for a campaign. Runs inside the transaction that saves the draft, so both are kept or neither. */
function lookKeep(PDO $db, array $user, string $campaign, array $look, ?int $now = null): void
{
    if (!opsEnabled()) return;
    foreach (['icon', 'widgets'] as $part) if (!is_string($look[$part] ?? null) || !isset(LOOK_NAMES[$look[$part]])) throw new InvalidArgumentException(m2L('الأيقونة أو مظهر الودجات غير موجود داخل التطبيق.', 'This icon or widget look is not inside the app.'));
    lookTables($db);
    $db->prepare('INSERT INTO campaign_looks(campaign, icon, widgets, updated_at, updated_by) VALUES(?,?,?,?,?) ON CONFLICT(campaign) DO UPDATE SET icon = excluded.icon, widgets = excluded.widgets, updated_at = excluded.updated_at, updated_by = excluded.updated_by')
        ->execute([$campaign, $look['icon'], $look['widgets'], $now ?? time(), m3Actor($user)]);
}

/** The words of one choice, with its drawing. */
function lookFactsView(array $look): void
{
    foreach (['icon' => ['أيقونة التطبيق', 'App icon'], 'widgets' => ['مظهر الودجات', 'Widget look']] as $part => $label) {
        ?><li class="look-fact"><strong><?= e(m2L(...$label)) ?></strong> <?= e(m2L(...LOOK_NAMES[$look[$part]])) ?> <img class="look-art" src="./?look_art=<?= $part === 'icon' ? 'icon' : 'widget' ?>-<?= e($look[$part]) ?>" alt="" height="48"></li><?php
    }
}

/** A small drawing of an icon or a widget, as `design/brand/season_looks.py` made it from the app's own files; null for any other name. */
function lookArt(string $name): ?string
{
    static $art = null;
    $art ??= require __DIR__ . '/look-art.php';
    return isset($art[$name]) ? (string) base64_decode($art[$name], true) : null;
}

/** What changing the launcher icon does to a phone, before the owner confirms it. */
function lookWarningView(array $before, array $after): void
{
    if ($before['icon'] === $after['icon'] && $before['widgets'] === $after['widgets']) return;
    ?><div class="alert warn" role="note"><strong><?= e(m2L('قبل ما تعتمد:', 'Before you approve:')) ?></strong><ul>
      <?php if ($before['icon'] !== $after['icon']): ?><li><?= e(m2L('تغيير الأيقونة قد يحرّك اختصار التطبيق أو يخفيه من الشاشة الرئيسية في بعض الهواتف. التطبيق نفسه يبقى في قائمة التطبيقات، والمستخدم يعيد الاختصار بيده.', 'On some phones a new icon moves the shortcut or takes it off the home screen. The app stays in the list of apps, and the reader puts the shortcut back by hand.')) ?></li>
      <li><?= e(m2L('تتبدّل الأيقونة والتطبيق مقفول أو في الخلفية، وقد تتأخر قليلًا. تعود الأصلية وحدها بعد آخر يوم.', 'The icon changes while the app is closed or behind, sometimes a little late. The original comes back by itself after the last day.')) ?></li><?php endif; ?>
      <li><?= e(m2L('يعمل في نسخة تطبيق أحدث من 8 على أندرويد. النسختان 7 و8 تأخذان الحملة نفسها بلا أيقونة ولا مظهر ودجات.', 'It works in app versions after 8, on Android. Versions 7 and 8 get the same campaign without an icon or a widget look.')) ?></li>
      <li><?= e(m2L('الإيقاف يصل إلى الهاتف عند أول فتح للتطبيق بإنترنت.', 'A stop reaches a phone the next time the app is opened online.')) ?></li></ul></div><?php
}

/** The two lists of the campaign editor. */
function lookEditorView(PDO $db, string $campaign): void
{
    if (!opsEnabled()) return;
    $now = lookOf($db, $campaign);
    ?><fieldset class="pub-form"><legend><?= e(m2L('أيقونة التطبيق والودجات', 'App icon and widgets')) ?></legend>
      <?php foreach (['icon' => ['أيقونة التطبيق', 'App icon'], 'widgets' => ['مظهر الودجات', 'Widget look']] as $part => $label): ?><label><?= e(m2L(...$label)) ?> <select name="look_<?= $part ?>"><?php foreach (LOOK_NAMES as $id => $name): ?><option value="<?= e($id) ?>" <?= $now[$part] === $id ? 'selected' : '' ?>><?= e(m2L(...$name)) ?></option><?php endforeach; ?></select></label><?php endforeach; ?>
      <p class="muted look-help"><?= e(m2L('بنفس أيام الحملة. الرسومات داخل نسخة التطبيق، فأي رسمة جديدة تحتاج نسخة Play جديدة. من اختار مظهر الودجات بنفسه يبقى على اختياره، ومن أغلق زينة المناسبات يبقى على الأصلية.', 'On the days of the campaign. The drawings are inside the app, so a new one needs a new Play version. A reader who chose a widget style keeps it, and one who turned seasonal decorations off keeps the original.')) ?></p>
      <ul class="look-samples" aria-hidden="true"><?php foreach (LOOK_NAMES as $id => $name): ?><li><img class="look-art" src="./?look_art=icon-<?= e($id) ?>" alt="" height="64" loading="lazy"><img class="look-art" src="./?look_art=widget-<?= e($id) ?>" alt="" height="64" loading="lazy"><span><?= e(m2L(...$name)) ?></span></li><?php endforeach; ?></ul></fieldset><?php
}
