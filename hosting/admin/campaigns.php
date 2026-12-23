<?php
declare(strict_types=1);

require_once __DIR__ . '/defaults-resources.php';
require_once __DIR__ . '/campaign-schedule.php';

/*
 * M5-05 (REQ-004, REQ-005, REQ-006, REQ-102): a campaign is data inside the signed configuration. It travels to the device before its season;
 * the device opens and closes it at its own midnight (campaign-schedule.php) and needs no connection for either. Approving or stopping one
 * always makes a new signed release. Builds that read only schema 1 get the same release without campaigns and keep their built-in seasons.
 */

const CAMPAIGN_MAX = 8;
const CAMPAIGN_MAX_BANNERS = 5;
const CAMPAIGN_MAX_PICTURES = 24;
const CAMPAIGN_TEMPLATES = ['ramadan', 'fitr', 'hajj', 'adha', 'custom'];
/** The built-in look a campaign starts from: its colours, garland, background and splash are already in the app. */
const CAMPAIGN_LOOKS = ['regular', 'ramadan', 'eid'];
const CAMPAIGN_SLOTS = ['logoLight', 'logoDark', 'splashLight', 'splashDark', 'garlandLight', 'garlandDark', 'backgroundLight', 'backgroundDark'];
const CAMPAIGN_CROPS = ['center', 'top', 'bottom', 'left', 'right'];
/** The shape of a banner's picture in the app (width / height), and how much of the picture must stay visible in it. */
const CAMPAIGN_BANNER_SHAPE = 16 / 7;
const CAMPAIGN_BANNER_VISIBLE = 0.6;

/** The pictures of the seasons that every build already has; only campaigns may name them. */
function campaignBundled(): array
{
    $out = [];
    foreach (['ramadan', 'eid'] as $look) foreach (['top-garland', 'screen-background'] as $kind) foreach (['light', 'dark'] as $mode) $out[] = "assets/brand/{$look}-{$kind}-{$mode}.png";
    return $out;
}

/** The start of a new campaign. Dates come from the app's own Hijri calendar; nothing here says when a season begins by sighting. */
function campaignTemplate(string $template, string $today): array
{
    [$look, $from, $to, $priority, $name, $greeting] = match ($template) {
        'ramadan' => ['ramadan', '09-01', '09-30', 20, ['ar' => 'رمضان', 'en' => 'Ramadan'], ['ar' => 'رمضان كريم', 'en' => 'Ramadan Kareem']],
        'fitr' => ['eid', '10-01', '10-03', 20, ['ar' => 'عيد الفطر', 'en' => 'Eid al-Fitr'], ['ar' => 'عيد مبارك', 'en' => 'Eid Mubarak']],
        'hajj' => ['regular', '12-01', '12-13', 20, ['ar' => 'الحج', 'en' => 'Hajj'], ['ar' => 'موسم الحج', 'en' => 'Hajj season']],
        'adha' => ['eid', '12-10', '12-13', 30, ['ar' => 'عيد الأضحى', 'en' => 'Eid al-Adha'], ['ar' => 'عيد أضحى مبارك', 'en' => 'Eid al-Adha Mubarak']],
        'custom' => ['regular', '', '', 10, ['ar' => 'حملة جديدة', 'en' => 'New campaign'], ['ar' => '', 'en' => '']],
        default => throw new InvalidArgumentException(m2L('قالب غير معروف.', 'Unknown template.')),
    };
    if ($template === 'custom') $window = ['type' => 'dates', 'from' => $today, 'to' => defaultsAddDays($today, 6)];
    else {
        $window = ['type' => 'hijri', 'from' => $from, 'to' => $to, 'year' => null];
        $span = campaignNext($window, $today);
        $year = $span === null ? null : defaultsHijri($span['from']);
        // The coming season only: pictures and words of this year do not come back by themselves next year unless the owner asks for it.
        $window['year'] = $year['year'] ?? null;
    }
    return ['id' => $template . '-' . bin2hex(random_bytes(4)), 'enabled' => true, 'name' => $name, 'template' => $template, 'look' => $look, 'priority' => $priority, 'window' => $window, 'pairId' => null,
        'artwork' => array_fill_keys(CAMPAIGN_SLOTS, null), 'greeting' => $greeting, 'banners' => [], 'layout' => null];
}

/** The owner's day. A device changes campaigns at its own midnight, so the two may differ by a few hours. */
function campaignToday(?int $now = null): string
{
    return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d');
}

/** The first run of days from [$today] on which the window is open. @return array{from: string, to: string}|null */
function campaignNext(array $window, string $today, int $days = 800, string $hijri = 'defaultsHijri'): ?array
{
    $from = null;
    for ($i = 0; $i < $days; $i++) {
        $open = campaignOpen($window, $day = defaultsAddDays($today, $i), $hijri);
        if ($open && $from === null) $from = $day;
        if (!$open && $from !== null) return ['from' => $from, 'to' => defaultsAddDays($day, -1)];
    }
    return $from === null ? null : ['from' => $from, 'to' => defaultsAddDays($today, $days - 1)];
}

/** Build 7 from Google Play shows campaigns but counts Hijri days with the older calendar. True while such a phone may be among the readers. */
function campaignOlderCalendar(PDO $db, string $target): bool
{
    return $target === 'play/android' && (int) (campaignLive($db, $target)['row']['min_app_build'] ?? 0) < 8;
}

/** One campaign, checked field by field. [$signed] is the shape inside a release: no draft fields, colours already resolved. */
function campaignValidate(mixed $c, ?PDO $db, bool $signed, ?array $withdrawn = null, ?array $routes = null): array
{
    if (!is_array($c)) throw new InvalidArgumentException('Campaign must be an object.');
    m3ExactKeys($c, ['id', 'name', 'template', 'look', 'priority', 'window', 'artwork', 'greeting', 'banners', 'layout', ...($signed ? ['colors'] : ['enabled', 'pairId'])], 'Campaign');
    if (!is_string($c['id']) || preg_match('/^[a-z0-9][a-z0-9-]{2,47}$/D', $c['id']) !== 1) throw new InvalidArgumentException('Campaign id is invalid.');
    if (!in_array($c['template'], CAMPAIGN_TEMPLATES, true) || !in_array($c['look'], CAMPAIGN_LOOKS, true)) throw new InvalidArgumentException('Campaign look is not registered.');
    $greeting = m3Bilingual($c['greeting'], 120, false, 'Campaign greeting');
    if (($greeting['ar'] === '') !== ($greeting['en'] === '')) throw new InvalidArgumentException(m2L('اكتب التحية بالعربية والإنجليزية، أو اتركهما فارغتين.', 'Write the greeting in both languages, or leave both empty.'));
    if (!is_array($c['artwork'])) throw new InvalidArgumentException('Campaign artwork must be an object.');
    m3ExactKeys($c['artwork'], CAMPAIGN_SLOTS, 'Campaign artwork');
    $artwork = [];
    foreach (CAMPAIGN_SLOTS as $slot) $artwork[$slot] = $c['artwork'][$slot] === null ? null : campaignPicture($c['artwork'][$slot], $db, 'Campaign ' . $slot, $withdrawn);
    if (!is_array($c['banners']) || !array_is_list($c['banners']) || count($c['banners']) > CAMPAIGN_MAX_BANNERS) throw new InvalidArgumentException(m2L('الحملة تحمل حتى 5 بنرات.', 'A campaign holds up to 5 banners.'));
    $routes ??= m3RouteRegistry($db);
    $banners = [];
    $seen = [];
    foreach ($c['banners'] as $b) {
        if (!is_array($b)) throw new InvalidArgumentException('Campaign banner must be an object.');
        m3ExactKeys($b, ['id', 'title', 'body', 'asset', 'crop', 'route'], 'Campaign banner');
        if (!is_string($b['id']) || preg_match('/^[a-z0-9-]{1,32}$/D', $b['id']) !== 1 || isset($seen[$b['id']])) throw new InvalidArgumentException('Campaign banner id is invalid or repeated.');
        $seen[$b['id']] = true;
        if (!in_array($b['crop'], CAMPAIGN_CROPS, true)) throw new InvalidArgumentException('Campaign banner crop is not registered.');
        if (!is_string($b['route']) || !m3IsKnownRoute($b['route'], $routes)) throw new InvalidArgumentException(m2L('رابط البنر لا يفتح شاشة معروفة في التطبيق.', 'The banner’s link does not open a known screen of the app.'));
        $body = m3Bilingual($b['body'], 480, false, 'Campaign banner body');
        if (($body['ar'] === '') !== ($body['en'] === '')) throw new InvalidArgumentException(m2L('نص البنر ناقص في إحدى اللغتين.', 'The banner’s text is missing in one language.'));
        $title = m3Bilingual($b['title'], 160, false, 'Campaign banner title');
        if ($title['ar'] === '' || $title['en'] === '') throw new InvalidArgumentException(m2L('عنوان البنر مطلوب بالعربية والإنجليزية.', 'The banner’s title is needed in Arabic and English.'));
        $banners[] = ['id' => $b['id'], 'title' => $title, 'body' => $body, 'asset' => $b['asset'] === null ? null : campaignPicture($b['asset'], $db, 'Campaign banner', $withdrawn), 'crop' => $b['crop'], 'route' => $b['route']];
    }
    $out = ['id' => $c['id'], 'name' => m3Bilingual($c['name'], 120, true, 'Campaign name'), 'template' => $c['template'], 'look' => $c['look'], 'priority' => m3IntIn($c['priority'], 1, 99, 'Campaign priority'),
        'window' => campaignWindow($c['window']), 'artwork' => $artwork, 'greeting' => $greeting, 'banners' => $banners, 'layout' => screenValidate('home', $c['layout'], $db, $withdrawn, $routes)];
    if ($signed) return $out + ['colors' => campaignColors($c['colors'])];
    if (!is_bool($c['enabled'])) throw new InvalidArgumentException('Campaign.enabled must be boolean.');
    if ($c['pairId'] !== null && (!is_string($c['pairId']) || preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $c['pairId']) !== 1)) throw new InvalidArgumentException('Campaign design pair is invalid.');
    if ($db !== null && $c['pairId'] !== null && (($row = m3PairRow($db, $c['pairId'])) === null || $row['status'] === 'deleted')) throw new InvalidArgumentException(m2L('زوج الثيم المختار غير موجود.', 'The chosen theme pair does not exist.'));
    return $out + ['enabled' => $c['enabled'], 'pairId' => $c['pairId']];
}

/** A picture of a campaign: the seasonal ones of the app, or anything the design may use. */
function campaignPicture(mixed $ref, ?PDO $db, string $label, ?array $withdrawn): array
{
    if (is_array($ref) && ($ref['kind'] ?? null) === 'bundled' && in_array($ref['asset'] ?? null, campaignBundled(), true)) {
        m3ExactKeys($ref, ['kind', 'asset'], $label);
        if (m3ArtworkAssetWithdrawn($db, 'bundled:' . $ref['asset'], $withdrawn)) throw new InvalidArgumentException($label . ' references a withdrawn asset.');
        return ['kind' => 'bundled', 'asset' => $ref['asset']];
    }
    return m3ValidateArtworkRef($ref, $db, $label, $withdrawn);
}

/** Both palettes of a campaign, complete and readable, or null for the colours of its look. */
function campaignColors(mixed $colors): ?array
{
    if ($colors === null) return null;
    if (!is_array($colors)) throw new InvalidArgumentException('Campaign colours must be an object.');
    m3ExactKeys($colors, ['light', 'dark'], 'Campaign colours');
    foreach (['light', 'dark'] as $mode) {
        $palette = $colors[$mode];
        if (!is_array($palette) || array_diff(m2ThemeRoles(), array_keys($palette)) !== [] || count($palette) !== count(m2ThemeRoles())) throw new InvalidArgumentException('Campaign palette is incomplete.');
        foreach ($palette as $role => $color) if (!m2ThemeColorValid((string) $role, $color)) throw new InvalidArgumentException('Campaign colour is invalid: ' . $role);
        foreach (paletteChecks($palette) as $check) if (!$check['ok']) throw new InvalidArgumentException(m2L('ألوان الحملة غير مقروءة: ', 'Campaign colours are hard to read: ') . $check['label']);
    }
    return $colors;
}

/** Every campaign of a draft or a release. */
function campaignsValidate(mixed $list, ?PDO $db, bool $signed, ?array $withdrawn = null): array
{
    if (!is_array($list) || !array_is_list($list) || count($list) > CAMPAIGN_MAX) throw new InvalidArgumentException(m2L('الحد 8 حملات محفوظة. احذف حملة قديمة أولًا.', 'Up to 8 campaigns are kept. Remove an old one first.'));
    $routes = $list === [] ? [] : m3RouteRegistry($db);
    $out = array_map(static fn (mixed $c): array => campaignValidate($c, $db, $signed, $withdrawn, $routes), $list);
    if (count(array_unique(array_column($out, 'id'))) !== count($out)) throw new InvalidArgumentException('Campaign id is repeated.');
    if (count(array_filter(campaignPictures($out), static fn (array $p): bool => $p['ref']['kind'] === 'https')) > CAMPAIGN_MAX_PICTURES) throw new InvalidArgumentException(m2L('صور الحملات كلها حدها 24 صورة.', 'All campaigns together hold up to 24 pictures.'));
    if ($signed) foreach ($out as $i => $a) foreach (array_slice($out, $i + 1) as $b) if ($a['priority'] === $b['priority'] && $a['window'] == $b['window']) throw new InvalidArgumentException('Two campaigns share a window and a priority.');
    return $out;
}

/** @return list<array{campaign: string, place: string, ref: array, crop: ?string}> */
function campaignPictures(array $campaigns): array
{
    $out = [];
    foreach ($campaigns as $c) {
        foreach ($c['artwork'] as $slot => $ref) if ($ref !== null) $out[] = ['campaign' => $c['id'], 'place' => $slot, 'ref' => $ref, 'crop' => null];
        foreach ($c['banners'] as $b) if ($b['asset'] !== null) $out[] = ['campaign' => $c['id'], 'place' => 'banner:' . $b['id'], 'ref' => $b['asset'], 'crop' => $b['crop']];
        array_push($out, ...screenPictures($c['id'], $c['layout']));
    }
    return $out;
}

/** The enabled campaigns as they are signed: colours resolved from their theme pair, draft fields gone. */
function campaignsForRelease(PDO $db, array $draft): array
{
    $out = [];
    foreach ($draft as $c) {
        if (!$c['enabled']) continue;
        $colors = null;
        if ($c['pairId'] !== null) {
            $pair = m3PairRow($db, $c['pairId']) ?? throw new InvalidArgumentException('Design pair not found.');
            $themes = m3PairThemeDocuments($db, (string) $pair['light_theme_id'], (string) $pair['dark_theme_id']);
            $colors = ['light' => $themes['light']['palettes'][$themes['light']['baseProfile']], 'dark' => $themes['dark']['palettes'][$themes['dark']['baseProfile']]];
        }
        $out[] = array_diff_key($c, ['enabled' => 1, 'pairId' => 1]) + ['colors' => $colors];
    }
    return $out;
}

/** The local file behind a public design address, or null when it is not on this server. */
function campaignFile(array $ref): ?string
{
    if ($ref['kind'] !== 'https') return null;
    $path = ROOT . (string) parse_url($ref['url'], PHP_URL_PATH);
    return is_file($path) && !is_link($path) ? $path : null;
}

/** How much of a picture the app shows in a banner: 1 is all of it. */
function campaignVisible(int $width, int $height): float
{
    $shape = $width / max(1, $height);
    return min($shape, CAMPAIGN_BANNER_SHAPE) / max($shape, CAMPAIGN_BANNER_SHAPE);
}

/** Pictures that are missing, too large for the app, or cut so far that a logo in them may be hidden. @param list<array> $pictures from campaignPictures @return list<string> */
function campaignPictureProblems(array $pictures): array
{
    $why = [];
    foreach ($pictures as $p) {
        if ($p['ref']['kind'] !== 'https') continue;
        $file = campaignFile($p['ref']);
        if ($file === null || !hash_equals($p['ref']['sha256'], (string) hash_file('sha256', $file))) { $why[] = m2L('صورة ناقصة أو تغيّرت: ', 'A picture is missing or changed: ') . campaignPlaceName($p['place']); continue; }
        $size = @getimagesize($file);
        if ($size === false || filesize($file) > 2097152 || $size[0] * $size[1] > 4194304) $why[] = m2L('صورة أكبر من حد التطبيق (2 ميجابايت و4 ميجابكسل): ', 'A picture is over the app’s limit (2 MB, 4 megapixels): ') . campaignPlaceName($p['place']);
        elseif ($p['crop'] !== null && campaignVisible($size[0], $size[1]) < CAMPAIGN_BANNER_VISIBLE) $why[] = m2L('القص يخفي أكثر من 40% من صورة البنر، وقد يخفي الشعار. استخدم صورة أعرض (16×7 تقريبًا).', 'The crop hides over 40% of the banner’s picture and may hide the logo. Use a wider picture (about 16×7).');
    }
    return $why;
}

/**
 * Why the draft's campaigns may not go to readers yet, by campaign. Asked by the page, by the preview and again by the approval.
 *
 * @return array<string, list<string>>
 */
function campaignProblems(PDO $db, array $campaigns, string $today): array
{
    $out = [];
    $on = array_values(array_filter($campaigns, static fn (array $c): bool => $c['enabled'] ?? true));
    foreach ($on as $i => $c) {
        $why = [];
        // What it opens is asked about its own first day: a journey may open together with it.
        $first = campaignNext($c['window'], $today)['from'] ?? null;
        $journeys = null;
        if ($first === null) $why[] = m2L('انتهى موعد الحملة. غيّر التاريخ أو أوقفها.', 'The campaign’s time is over. Change its dates or turn it off.');
        foreach (array_slice($on, $i + 1) as $other) if (($day = campaignClash($c, $other, $today)) !== null) {
            $why[] = m2L("تتداخل مع «{$other['name']['ar']}» يوم \u{2066}{$day}\u{2069} بنفس الأولوية. أعطِ واحدة رقمًا أعلى.", "It overlaps “{$other['name']['en']}” on {$day} with the same priority. Give one a higher number.");
        }
        array_push($why, ...campaignPictureProblems(campaignPictures([$c])), ...screenProblems($db, $c['layout'], $first));
        foreach ($c['banners'] as $b) {
            if (preg_match('#^/journeys/([^/]+)#', $b['route'], $m) !== 1) continue;
            $journeys ??= screenJourneys($db, $first);
            if (!in_array($m[1], $journeys, true)) $why[] = m2L("البنر «{$b['title']['ar']}» يفتح رحلة متوقفة أو غير منشورة.", "The banner “{$b['title']['en']}” opens a journey that is stopped or not published.");
        }
        if ($why !== []) $out[$c['id']] = array_values(array_unique($why));
    }
    return $out;
}

function campaignPlaceName(string $place): string
{
    if (str_starts_with($place, 'banner:') || str_starts_with($place, 'block:')) return m2L('البنر', 'Banner');
    if (preg_match('/^(backgrounds|pictures):([a-z]+):(light|dark)$/', $place, $m) === 1) return ($m[1] === 'backgrounds' ? m2L('خلفية ', 'Background: ') : m2L('رسمة ', 'Picture: ')) . m2L(...DESIGN_PLACE_NAMES[$m[2]]) . ' (' . ($m[3] === 'dark' ? m2L('داكن', 'dark') : m2L('فاتح', 'light')) . ')';
    if (isset(THEME_ARTWORK[$place])) return m2L(...THEME_ARTWORK[$place]);
    $mode = str_ends_with($place, 'Dark') ? m2L('داكن', 'dark') : m2L('فاتح', 'light');
    return m2L(...['logo' => ['الشعار', 'Logo'], 'splash' => ['شاشة البداية', 'Start screen'], 'garland' => ['الزينة العلوية', 'Top garland'], 'background' => ['خلفية الرئيسية', 'Home background']][preg_replace('/(Light|Dark)$/', '', $place)]) . " ({$mode})";
}

/** What a device with the campaigns of [$campaigns] shows on [$day]: the campaign, else the app's own season, else the ordinary design. @return array{kind: string, id: ?string} */
function campaignShown(array $campaigns, string $day, bool $decorations = true): array
{
    $id = campaignOn(array_values(array_filter($campaigns, static fn (array $c): bool => $c['enabled'] ?? true)), $day);
    if ($id !== null) return ['kind' => 'campaign', 'id' => $id];
    $season = $decorations ? campaignOn(campaignBuiltInSeasons(), $day) : null;
    return $season === null ? ['kind' => 'ordinary', 'id' => null] : ['kind' => 'season', 'id' => $season];
}
