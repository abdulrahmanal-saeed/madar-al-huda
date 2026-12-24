<?php
declare(strict_types=1);

require_once __DIR__ . '/campaign-release.php';
require_once __DIR__ . '/media-workspace.php';
require_once __DIR__ . '/m3-view.php';

/* M5-05: the page «المواسم والحملات». It works without scripts. campaigns.php holds the rules, campaign-release.php takes a campaign to readers. */

const CAMPAIGN_ACTIONS = ['cmp_create', 'cmp_copy', 'cmp_remove', 'cmp_save', 'cmp_look', 'cmp_approve_preview', 'cmp_approve', 'cmp_stop_preview', 'cmp_stop'];
const CAMPAIGN_TEMPLATE_NAMES = ['ramadan' => ['رمضان', 'Ramadan'], 'fitr' => ['عيد الفطر', 'Eid al-Fitr'], 'hajj' => ['الحج', 'Hajj'], 'adha' => ['عيد الأضحى', 'Eid al-Adha'], 'custom' => ['حملة بتاريخ تختاره', 'Your own dates']];
const CAMPAIGN_LOOK_NAMES = ['regular' => ['التصميم العادي', 'Ordinary design'], 'ramadan' => ['مظهر رمضان المدمج', 'Built-in Ramadan look'], 'eid' => ['مظهر العيد المدمج', 'Built-in Eid look']];
const CAMPAIGN_TARGET_NAMES = ['play/android' => ['تطبيق أندرويد (Google Play)', 'Android app (Google Play)'], 'web/web' => ['نسخة الويب', 'Web app'], 'dev/android' => ['نسخة أندرويد التجريبية', 'Android test build'], 'preview/web' => ['ويب تجريبي', 'Test web build']];
const CAMPAIGN_CROP_NAMES = ['center' => ['المنتصف', 'Centre'], 'top' => ['الأعلى', 'Top'], 'bottom' => ['الأسفل', 'Bottom'], 'left' => ['اليسار', 'Left'], 'right' => ['اليمين', 'Right']];
const CAMPAIGN_MONTHS = [['محرم', 'Muharram'], ['صفر', 'Safar'], ['ربيع الأول', 'Rabi I'], ['ربيع الآخر', 'Rabi II'], ['جمادى الأولى', 'Jumada I'], ['جمادى الآخرة', 'Jumada II'], ['رجب', 'Rajab'], ['شعبان', 'Shaban'], ['رمضان', 'Ramadan'], ['شوال', 'Shawwal'], ['ذو القعدة', 'Dhul Qadah'], ['ذو الحجة', 'Dhul Hijjah']];

function campaignHandles(string $action): bool { return in_array($action, CAMPAIGN_ACTIONS, true); }

function campaignLink(array $query = []): string
{
    return './?' . http_build_query(['section' => 'campaigns'] + array_filter($query, static fn (mixed $v): bool => $v !== '' && $v !== null));
}

/** @return array{notice?: string, to?: array, preview?: array} */
function campaignAction(PDO $db, array $user, string $action): array
{
    if (!m3Enabled() || !m3Protected()) throw new InvalidArgumentException(m2L('تصميم التطبيق عن بُعد غير مفعّل على هذا الخادم.', 'Remote design is not turned on on this server.'));
    campaignTables($db);
    $id = field('id');
    $target = field('target');
    $draft = static fn (): int => integer(field('draft'), 1, 2100000000);
    switch ($action) {
        case 'cmp_create': return ['notice' => m2L('أُنشئت الحملة في المسودة. راجعها ثم عاينها.', 'The campaign is in the draft. Check it, then preview it.'), 'to' => ['id' => campaignCreate($db, $user, $draft(), field('template'))]];
        case 'cmp_copy': return ['notice' => m2L('نُسخت الحملة، وهي موقوفة حتى تغيّر تاريخها أو أولويتها.', 'Copied. The copy is off until you change its dates or priority.'), 'to' => ['id' => campaignCopy($db, $user, $draft(), $id)]];
        case 'cmp_remove':
            campaignRemove($db, $user, $draft(), $id);
            return ['notice' => m2L('خرجت الحملة من المسودة.', 'The campaign left the draft.')];
        case 'cmp_save':
            campaignSave($db, $user, $draft(), campaignPosted($db, campaignFind(m3Draft($db)['body'], $id)), opsEnabled() ? ['icon' => field('look_icon'), 'widgets' => field('look_widgets')] : null);
            return ['notice' => m2L('حُفظت المسودة. لم يصل شيء للمستخدمين.', 'Draft saved. Nothing reached readers.'), 'to' => ['id' => $id]];
        case 'cmp_look':
            $_SESSION['cmp_look'] = ['id' => $id, 'target' => $target, 'token' => campaignPreviewToken($db, $user, $id, $target)];
            return ['notice' => m2L('المعاينة جاهزة لمدة 15 دقيقة.', 'The preview is ready for 15 minutes.'), 'to' => ['id' => $id, 'target' => $target], 'at' => 'cmp-publish'];
        case 'cmp_approve_preview': return ['preview' => campaignPreview($db, $user, $id, $target, 'publish')];
        case 'cmp_stop_preview': return ['preview' => campaignPreview($db, $user, $id, $target, 'withdraw')];
        case 'cmp_approve':
            campaignConfirm($db, $user, $id, $target, 'publish', field('m4_token'));
            unset($_SESSION['cmp_look']);
            return ['notice' => m2L('اعتُمدت الحملة في إصدار موقّع. تصل للأجهزة عند أول مزامنة، وتبدأ وحدها في يومها.', 'Approved in a signed release. Devices get it at their next sync, and it starts by itself on its day.'), 'to' => ['id' => $id, 'target' => $target]];
        default:
            campaignConfirm($db, $user, $id, $target, 'withdraw', field('m4_token'));
            return ['notice' => m2L('توقفت الحملة في إصدار موقّع جديد. تختفي من كل جهاز عند أول مزامنة له.', 'Stopped in a new signed release. It leaves each device at its next sync.'), 'to' => ['id' => $id, 'target' => $target]];
    }
}

/** The posted form on top of the saved campaign. Every rule is checked again by campaignValidate when the draft is saved. */
function campaignPosted(PDO $db, array $saved): array
{
    $text = static fn (mixed $v): string => is_string($v) ? trim(str_replace("\r\n", "\n", $v)) : '';
    $rows = static fn (string $name): array => is_array($_POST[$name] ?? null) ? $_POST[$name] : [];
    $pair = static fn (string $name): array => ['ar' => field($name . '_ar'), 'en' => field($name . '_en')];
    if (field('window') === 'dates') $window = ['type' => 'dates', 'from' => field('date_from'), 'to' => field('date_to')];
    else {
        $at = static fn (string $side): string => sprintf('%02d-%02d', integer(field($side . '_month'), 1, 12), integer(field($side . '_day'), 1, 30));
        $window = ['type' => 'hijri', 'from' => $at('from'), 'to' => $at('to'), 'year' => field('year') === '' ? null : integer(field('year'), 1400, 1600)];
    }
    $known = campaignPictureChoices($db, campaignPictures([$saved]), m2L('في هذه الحملة', 'In this campaign'));
    $picture = static fn (mixed $value): ?array => campaignPictureFrom($db, $text($value), $known);
    $artwork = [];
    foreach (CAMPAIGN_SLOTS as $slot) $artwork[$slot] = $picture($rows('art')[$slot] ?? '');
    $banners = [];
    foreach (array_slice(array_values($rows('banner')), 0, CAMPAIGN_MAX_BANNERS) as $i => $b) {
        if (!is_array($b) || ($b['drop'] ?? '') !== '') continue;
        [$ar, $en, $bodyAr, $bodyEn] = array_map($text, [$b['title_ar'] ?? '', $b['title_en'] ?? '', $b['body_ar'] ?? '', $b['body_en'] ?? '']);
        $asset = $picture($b['asset'] ?? '');
        // The empty row at the end is only an invitation.
        if ($ar . $en . $bodyAr . $bodyEn === '' && $asset === null) continue;
        $key = $text($b['id'] ?? '');
        $banners[] = ['order' => (int) $text($b['order'] ?? '') ?: $i + 1, 'row' => ['id' => $key !== '' ? $key : 'b-' . bin2hex(random_bytes(4)), 'title' => ['ar' => $ar, 'en' => $en], 'body' => ['ar' => $bodyAr, 'en' => $bodyEn],
            'asset' => $asset, 'crop' => $text($b['crop'] ?? 'center'), 'route' => $text($b['route'] ?? '')]];
    }
    usort($banners, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
    return ['enabled' => field('enabled') !== '', 'name' => $pair('name'), 'look' => field('look'), 'priority' => integer(field('priority'), 1, 99), 'window' => $window, 'pairId' => field('pair') === '' ? null : field('pair'),
        'artwork' => $artwork, 'greeting' => $pair('greeting'), 'banners' => array_column($banners, 'row')] + $saved;
}

/** The picture a form chose. One of the media centre gets its public, fixed address when it is first used. */
function campaignPictureFrom(PDO $db, string $value, array $known): ?array
{
    if ($value === '') return null;
    if (!isset($known[$value])) throw new InvalidArgumentException(m2L('الصورة المختارة لم تعد في القائمة.', 'The chosen picture is no longer in the list.'));
    if (str_starts_with($value, 'media:')) { $copy = mediaPublish($db, substr($value, 6), 'uploads/m3', true); return ['kind' => 'https', 'url' => $copy['url'], 'sha256' => $copy['sha256']]; }
    return $known[$value]['ref'];
}

/**
 * Every picture a campaign or a screen may use: the seasonal ones inside the app, those in [$now], and the images of the media centre.
 *
 * @return array<string, array{label: string, group: string, ref: ?array}>
 */
function campaignPictureChoices(PDO $db, array $now, string $where): array
{
    $out = [];
    $kinds = ['top-garland' => ['زينة علوية', 'Top garland'], 'screen-background' => ['خلفية', 'Background'], 'logo' => ['شعار', 'Logo'], 'splash' => ['شاشة بداية', 'Start screen']];
    foreach ([...campaignBundled(), ...m3ArtworkBundledAllowList()] as $asset) {
        if (preg_match('#/(ramadan|eid)-(top-garland|screen-background|logo|splash)-(light|dark)\.png$#', $asset, $m) !== 1) continue;
        $out['bundled:' . $asset] = ['label' => m2L(...$kinds[$m[2]]) . ' — ' . ($m[1] === 'ramadan' ? m2L('رمضان', 'Ramadan') : m2L('العيد', 'Eid')) . ' — ' . ($m[3] === 'dark' ? m2L('داكن', 'dark') : m2L('فاتح', 'light')), 'group' => m2L('داخل التطبيق', 'Inside the app'), 'ref' => ['kind' => 'bundled', 'asset' => $asset]];
    }
    $used = [];
    foreach ($now as $p) if ($p['ref']['kind'] === 'https') {
        $used[$p['ref']['sha256']] = true;
        $out['url:' . $p['ref']['sha256']] = ['label' => m2L('المستخدمة الآن: ', 'In use now: ') . campaignPlaceName($p['place']) . ' (' . substr($p['ref']['sha256'], 0, 8) . ')', 'group' => $where, 'ref' => $p['ref']];
    }
    mediaMigrate($db);
    foreach ($db->query("SELECT a.id, a.title, v.bytes, v.width, v.height, v.sha256 FROM media_assets a JOIN media_versions v ON v.asset_id = a.id AND v.state = 'present' AND (v.role = 'original' OR a.store = 'files')
        WHERE a.kind = 'image' AND a.store IN ('files', 'library', 'site') AND v.bytes <= 2097152 AND lower(v.location) NOT LIKE '%.svg' AND lower(v.location) NOT LIKE '%.gif' ORDER BY a.store = 'files' DESC, a.folder IN ('banners', 'logos', 'app-images') DESC, a.updated_at DESC LIMIT 300") as $a) {
        if ((string) $a['sha256'] !== '' && isset($used[$a['sha256']])) continue;
        if ((string) $a['sha256'] !== '') $used[$a['sha256']] = true;   // the same picture in two places is one choice; without a digest yet it cannot be known
        $out['media:' . $a['id']] = ['label' => mb_strimwidth($a['title'] !== '' ? $a['title'] : $a['id'], 0, 60, '…') . ($a['width'] === null ? '' : " — {$a['width']}×{$a['height']}"), 'group' => m2L('مركز الوسائط', 'Media centre'), 'ref' => null];
    }
    return $out;
}

function campaignChoiceOf(?array $ref): string { return $ref === null ? '' : ($ref['kind'] === 'bundled' ? 'bundled:' . $ref['asset'] : 'url:' . $ref['sha256']); }

function campaignPictureSelect(string $name, ?array $now, array $choices, string $none, string $form = ''): void
{
    $groups = [];
    foreach ($choices as $value => $c) $groups[$c['group']][$value] = $c['label'];
    ?><select name="<?= e($name) ?>" <?= $form === '' ? '' : 'form="' . e($form) . '"' ?>><option value=""><?= e($none) ?></option><?php foreach ($groups as $group => $rows): ?><optgroup label="<?= e($group) ?>"><?php foreach ($rows as $value => $label): ?><option value="<?= e((string) $value) ?>" <?= campaignChoiceOf($now) === (string) $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select><?php
    if ($now !== null && $now['kind'] === 'https' && campaignFile($now) !== null) { ?><img class="cmp-thumb" loading="lazy" alt="" src="<?= e((string) parse_url($now['url'], PHP_URL_PATH)) ?>"><?php }
}

/** "من 2027-02-08 إلى 2027-03-09" */
function campaignSpan(?array $span): string
{
    return $span === null ? m2L('انتهى موعدها', 'Its time is over') : m2L('من', 'From') . " \u{2066}{$span['from']}\u{2069} " . m2L('إلى', 'to') . " \u{2066}{$span['to']}\u{2069}";
}

/** Words with each date kept whole on one line. */
function campaignDatesHtml(string $words): string { return (string) preg_replace('/\x{2066}([0-9-]+)\x{2069}/u', '<bdi class="cmp-date">$1</bdi>', e($words)); }

function campaignSpanHtml(?array $span): string { return campaignDatesHtml(campaignSpan($span)); }

/** What to tell the owner when build 7 shows [$window] on other days, or null when the days are the same. */
function campaignOlderNote(array $window, string $today): ?string
{
    if ($window['type'] !== 'hijri' || ($then = campaignNext($window, $today, 800, 'hijriTabular')) === campaignNext($window, $today)) return null;
    $span = campaignSpan($then);
    return m2L("نسخة التطبيق 7 تحسب الأيام الهجرية بتقويم أقدم، فموعد الحملة عليها: {$span}. لتظهر في نفس الأيام عند الجميع اختر «أيام ميلادية».",
        "Build 7 of the app counts Hijri days with an older calendar, so there the campaign runs: {$span}. To show it on the same days for everyone, choose “Calendar days”.");
}

/** The days on phones with the older calendar, when they are not the days shown here. */
function campaignOlderView(PDO $db, array $window, string $target, string $today): void
{
    if (!campaignOlderCalendar($db, $target) || ($note = campaignOlderNote($window, $today)) === null) return;
    ?><p class="alert warn cmp-older"><?= campaignDatesHtml($note) ?></p><?php
}

function campaignTargetName(string $target): string { return m2L(...CAMPAIGN_TARGET_NAMES[$target]); }

/** What will be on a phone, one line for each change of look in the coming year. */
function campaignCalendarView(PDO $db, string $target, string $today): void
{
    $live = campaignLive($db, $target)['campaigns'];
    $names = array_column($live, 'name', 'id');
    $rows = [];
    $last = null;
    for ($i = 0; $i < 400; $i++) {
        $shown = campaignShown($live, $day = defaultsAddDays($today, $i));
        if ($shown === $last) continue;
        $rows[] = [$day, $last = $shown];
    }
    ?>
    <section class="panel" aria-label="<?= e(m2L('ما سيظهر على الهاتف', 'What a phone will show')) ?>">
      <h2><?= e(m2L('ما سيظهر على الهاتف', 'What a phone will show')) ?></h2>
      <p class="muted"><?= e(campaignTargetName($target)) ?>. <?= e(m2L('التبديل عند منتصف الليل بتوقيت كل جهاز، ويعمل بلا إنترنت. من أغلق «الزينة الموسمية» يبقى على التصميم العادي وتظهر له البنرات والتنبيهات.', 'The change is at midnight on each device and needs no connection. A reader who turned “Seasonal decorations” off keeps the ordinary design and still gets the banners.')) ?></p>
      <?php if (campaignOlderCalendar($db, $target)): ?><p class="muted cmp-older"><?= e(m2L('الأيام هنا بحساب نسخة 8. نسخة 7 قد تبدأ الموسم الهجري أو تنهيه بفرق يوم، والحملة بأيام ميلادية واحدة على الاثنتين.', 'The days here are those of build 8. Build 7 may start or end a Hijri season a day apart; a campaign with calendar days is the same on both.')) ?></p><?php endif; ?>
      <ol class="cmp-days"><?php foreach ($rows as [$day, $shown]): ?><li><time datetime="<?= e($day) ?>"><bdi><?= e($day) ?></bdi></time> <?php
        if ($shown['kind'] === 'campaign'): ?><strong><?= e(m2L(...array_values($names[$shown['id']]))) ?></strong> <span class="badge published"><?= e(m2L('حملة', 'Campaign')) ?></span><?php
        elseif ($shown['kind'] === 'season'): ?><?= e(m2L(...CAMPAIGN_LOOK_NAMES[$shown['id']])) ?><?php
        else: ?><?= e(m2L('التصميم العادي', 'Ordinary design')) ?><?php endif; ?></li><?php endforeach; ?></ol>
    </section>
    <?php
}

/** One campaign in words, as readers would have it. */
function campaignFactsView(?array $c, string $today, ?array $look = null): void
{
    if ($c === null) { ?><p class="muted"><?= e(m2L('لا توجد هذه الحملة عند المستخدمين.', 'Readers do not have this campaign.')) ?></p><?php return; }
    ?><ul class="cmp-facts">
      <li><strong><?= e(m2L('الموعد', 'When')) ?></strong> <?= campaignSpanHtml(campaignNext($c['window'], $today)) ?></li>
      <li><strong><?= e(m2L('الأولوية', 'Priority')) ?></strong> <?= e((string) $c['priority']) ?></li>
      <li><strong><?= e(m2L('المظهر', 'Look')) ?></strong> <?= e(m2L(...CAMPAIGN_LOOK_NAMES[$c['look']])) ?><?= ($c['colors'] ?? null) === null ? '' : ' + ' . e(m2L('ألوان خاصة', 'its own colours')) ?></li>
      <?php if ($c['greeting']['ar'] !== ''): ?><li><strong><?= e(m2L('التحية', 'Greeting')) ?></strong> <bdi lang="ar"><?= e($c['greeting']['ar']) ?></bdi> · <bdi lang="en"><?= e($c['greeting']['en']) ?></bdi></li><?php endif; ?>
      <li><strong><?= e(m2L('الصور', 'Pictures')) ?></strong> <?= e((string) count(campaignPictures([$c]))) ?></li>
      <?php foreach ($c['banners'] as $b): ?><li><strong><?= e(m2L('بنر', 'Banner')) ?></strong> <bdi lang="ar"><?= e($b['title']['ar']) ?></bdi> · <bdi lang="en"><?= e($b['title']['en']) ?></bdi> ← <bdi class="media-key"><?= e($b['route']) ?></bdi></li><?php endforeach; ?>
      <?php if ($c['layout'] !== null): ?><li><strong><?= e(m2L('الرئيسية أثناءها', 'Home during it')) ?></strong> <?= e(screenWords($c['layout'])) ?></li><?php endif; ?>
      <?php if ($look !== null) lookFactsView($look); ?>
    </ul><?php
}

function campaignConfirmView(PDO $db, array $p, string $today): void
{
    $stop = $p['mode'] === 'withdraw';
    ?>
    <section class="panel cmp-confirm" id="confirm-action" aria-label="<?= e(m2L('مراجعة قبل التنفيذ', 'Review before it happens')) ?>">
      <h2><?= e($stop ? m2L('إيقاف', 'Stop') : m2L('اعتماد', 'Approve')) ?>: <bdi><?= e(m2L(...array_values($p['name']))) ?></bdi></h2>
      <p><?= e(campaignTargetName($p['target'])) ?></p>
      <div class="media-compare">
        <div><h3><?= e(m2L('عند المستخدمين الآن', 'Readers have now')) ?></h3><?php campaignFactsView($p['before'], $today, opsEnabled() ? $p['looks']['before'] : null); ?></div>
        <div><h3><?= e($stop ? m2L('بعد الإيقاف', 'After stopping') : m2L('بعد الاعتماد', 'After approval')) ?></h3><?php campaignFactsView($p['after'], $today, opsEnabled() ? $p['looks']['after'] : null); ?></div>
      </div>
      <p class="muted"><?= e($stop ? m2L('يخرج إصدار موقّع بدون هذه الحملة وحدها. الجهاز المقفول أو بلا إنترنت يوقفها عند أول اتصال.', 'A signed release goes out without this one campaign. A device that is off or offline drops it at its next connection.')
          : m2L('يخرج إصدار موقّع فيه ما عند المستخدمين الآن مع هذه الحملة وحدها. باقي تعديلات المسودة لا تخرج معها. يحتاج التطبيق نسخة 7 أو أحدث؛ النسخ الأقدم تبقى على مواسمها المدمجة.', 'A signed release goes out with what readers have now plus this one campaign. Nothing else of the draft goes with it. It needs app build 7 or later; older builds keep their built-in seasons.')) ?></p>
      <?php if ($p['others'] !== []): ?><p><?= e(m2L('تبقى معها: ', 'These stay: ')) ?><?= e(implode('، ', array_map(static fn (array $c): string => m2L(...array_values($c['name'])), $p['others']))) ?></p><?php endif; ?>
      <?php if (!$stop) campaignOlderView($db, $p['after']['window'], $p['target'], $today); ?>
      <?php lookWarningView($p['looks']['before'], $p['looks']['after']); ?>
      <?php if ($p['problems'] !== []): ?><div class="alert warn" role="alert"><strong><?= e(m2L('لا يمكن التنفيذ:', 'It cannot be done:')) ?></strong><ul><?php foreach ($p['problems'] as $why): ?><li><?= e($why) ?></li><?php endforeach; ?></ul></div>
      <?php elseif ($p['confirmation'] === null): ?><p class="alert warn" role="alert"><?= e(m2L('افتح المعاينة الخاصة لهذه النسخة أولًا، ثم ارجع واعتمدها. أي تعديل بعد المعاينة يحتاج معاينة جديدة.', 'Open the private preview of this version first, then come back and approve it. Any later edit needs a new preview.')) ?></p>
      <?php else: ?><form method="post" class="row" action="<?= e(campaignLink(['id' => $p['id'], 'target' => $p['target']])) ?>"><?php controls($stop ? 'cmp_stop' : 'cmp_approve'); ?><input type="hidden" name="id" value="<?= e($p['id']) ?>"><input type="hidden" name="target" value="<?= e($p['target']) ?>"><input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
        <button class="primary"><?= e($stop ? m2L('أوقفها الآن', 'Stop it now') : m2L('اعتمد الحملة', 'Approve the campaign')) ?></button> <a class="button quiet" href="<?= e(campaignLink(['id' => $p['id'], 'target' => $p['target']])) ?>"><?= e(m2L('إلغاء', 'Cancel')) ?></a></form><?php endif; ?>
    </section>
    <?php
}

function campaignListView(PDO $db, array $campaigns, int $revision, string $today): void
{
    $problems = campaignProblems($db, $campaigns, $today);
    ?>
    <section class="panel" aria-label="<?= e(m2L('الحملات', 'Campaigns')) ?>">
      <h2><?= e(m2L('الحملات', 'Campaigns')) ?></h2>
      <?php if ($campaigns === []): ?><p><?= e(m2L('لا توجد حملات بعد. زينة رمضان والعيد المدمجة تعمل وحدها كما هي.', 'No campaigns yet. The built-in Ramadan and Eid look goes on by itself.')) ?></p><?php endif; ?>
      <ul class="pub-list"><?php foreach ($campaigns as $c): $with = campaignTargetsWith($db, $c['id']); $span = campaignNext($c['window'], $today); ?><li>
        <div><p><strong><bdi><?= e(m2L(...array_values($c['name']))) ?></bdi></strong>
            <?php if ($with !== []): ?><span class="badge published"><?= e($span !== null && $span['from'] <= $today ? m2L('تُعرض الآن', 'Showing now') : m2L('معتمدة وتنتظر يومها', 'Approved, waiting for its day')) ?></span><?php else: ?><span class="badge"><?= e(m2L('مسودة', 'Draft')) ?></span><?php endif; ?>
            <?php if (!$c['enabled']): ?><span class="badge warn"><?= e(m2L('موقوفة', 'Off')) ?></span><?php endif; ?></p>
          <p><?= campaignSpanHtml($span) ?> · <?= e(m2L('الأولوية', 'Priority')) ?> <?= e((string) $c['priority']) ?></p>
          <?php campaignOlderView($db, $c['window'], 'play/android', $today); ?>
          <?php foreach ($problems[$c['id']] ?? [] as $why): ?><p class="alert warn"><?= e($why) ?></p><?php endforeach; ?></div>
        <div class="pub-buttons"><a class="button quiet" href="<?= e(campaignLink(['id' => $c['id']])) ?>"><?= e(m2L('افتح', 'Open')) ?></a>
          <form method="post" action="<?= e(campaignLink()) ?>"><?php controls('cmp_copy'); ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="id" value="<?= e($c['id']) ?>"><button class="quiet"><?= e(m2L('انسخ', 'Copy')) ?></button></form></div>
      </li><?php endforeach; ?></ul>
      <h3><?= e(m2L('حملة جديدة من قالب', 'New campaign from a template')) ?></h3>
      <div class="pub-buttons"><?php foreach (CAMPAIGN_TEMPLATE_NAMES as $id => $name): ?><form method="post" action="<?= e(campaignLink()) ?>"><?php controls('cmp_create'); ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="template" value="<?= e($id) ?>"><button class="quiet"><?= e(m2L(...$name)) ?></button></form><?php endforeach; ?></div>
      <p class="muted"><?= e(m2L('تواريخ القوالب محسوبة بالتقويم الهجري الموجود في التطبيق، ولا تحدد بداية الشهر شرعًا. لو اختلفت الرؤية يومًا، غيّر اليوم أو أوقف الحملة بيدك.', 'Template dates come from the Hijri calendar inside the app and do not decide when a month begins. If the sighting differs by a day, change the day or stop the campaign yourself.')) ?></p>
    </section>
    <?php
}

function campaignEditorView(PDO $db, array $c, array $body, int $revision): void
{
    $choices = campaignPictureChoices($db, campaignPictures([$c]), m2L('في هذه الحملة', 'In this campaign'));
    $routes = array_keys(m3RouteRegistry($db));
    $w = $c['window'];
    $hijri = $w['type'] === 'hijri';
    // The same days by date, ready for an owner who changes to them.
    $dates = $hijri ? campaignNext($w, campaignToday()) : $w;
    [$fromMonth, $fromDay] = $hijri ? array_map('intval', explode('-', $w['from'])) : [9, 1];
    [$toMonth, $toDay] = $hijri ? array_map('intval', explode('-', $w['to'])) : [9, 30];
    $blank = ['id' => '', 'title' => ['ar' => '', 'en' => ''], 'body' => ['ar' => '', 'en' => ''], 'asset' => null, 'crop' => 'center', 'route' => '/home'];
    $both = static function (string $name, string $label, array $v, int $max, string $tag = 'input'): void {
        foreach (['ar' => ['rtl', m2L('بالعربية', 'in Arabic')], 'en' => ['ltr', m2L('بالإنجليزية', 'in English')]] as $lang => [$dir, $which]) {
            $attr = 'name="' . e(sprintf($name, $lang)) . '" lang="' . $lang . '" dir="' . $dir . '" maxlength="' . $max . '"';
            ?><label><?= e("$label $which") ?> <?php if ($tag === 'input'): ?><input type="text" <?= $attr ?> value="<?= e($v[$lang]) ?>"><?php else: ?><textarea <?= $attr ?> rows="2"><?= e($v[$lang]) ?></textarea><?php endif; ?></label><?php
        }
    };
    $months = static function (string $name, int $now): void { ?><select name="<?= e($name) ?>"><?php foreach (CAMPAIGN_MONTHS as $i => $m): ?><option value="<?= $i + 1 ?>" <?= $i + 1 === $now ? 'selected' : '' ?>><?= e(m2L(...$m)) ?></option><?php endforeach; ?></select><?php };
    ?>
    <section class="panel" aria-label="<?= e(m2L('تعديل الحملة', 'Edit the campaign')) ?>">
      <div class="row head"><h2><bdi><?= e(m2L(...array_values($c['name']))) ?></bdi></h2><a class="button quiet" href="<?= e(campaignLink()) ?>"><?= e(m2L('كل الحملات', 'All campaigns')) ?></a></div>
      <form method="post" action="<?= e(campaignLink(['id' => $c['id']])) ?>"><?php controls('cmp_save'); ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="id" value="<?= e($c['id']) ?>">
        <fieldset class="pub-form"><legend><?= e(m2L('الاسم والأولوية', 'Name and priority')) ?></legend>
          <?php $both('name_%s', m2L('الاسم', 'Name'), $c['name'], 60); ?>
          <label><?= e(m2L('الأولوية', 'Priority')) ?> <input type="number" name="priority" min="1" max="99" required value="<?= e((string) $c['priority']) ?>"> <small><?= e(m2L('الأعلى يظهر عند التداخل. رقمان متساويان في نفس اليوم مرفوضان.', 'The higher shows when two overlap. Two equal numbers on one day are refused.')) ?></small></label>
          <label class="check"><input type="checkbox" name="enabled" value="1" <?= $c['enabled'] ? 'checked' : '' ?>> <?= e(m2L('الحملة مشغّلة', 'The campaign is on')) ?></label></fieldset>
        <fieldset class="pub-form"><legend><?= e(m2L('متى؟', 'When?')) ?></legend>
          <label class="check cmp-option"><input type="radio" name="window" value="hijri" <?= $hijri ? 'checked' : '' ?>> <?= e(m2L('أيام هجرية', 'Hijri days')) ?></label>
          <span class="cmp-pair"><label><?= e(m2L('من يوم', 'From day')) ?> <input type="number" name="from_day" min="1" max="30" value="<?= $fromDay ?>"></label> <label><?= e(m2L('شهر', 'month')) ?> <?php $months('from_month', $fromMonth); ?></label></span>
          <span class="cmp-pair"><label><?= e(m2L('إلى يوم', 'To day')) ?> <input type="number" name="to_day" min="1" max="30" value="<?= $toDay ?>"></label> <label><?= e(m2L('شهر', 'month')) ?> <?php $months('to_month', $toMonth); ?></label></span>
          <label><?= e(m2L('سنة هجرية واحدة', 'One Hijri year')) ?> <input type="number" name="year" min="1400" max="1600" value="<?= e((string) ($w['year'] ?? '')) ?>"> <small><?= e(m2L('فارغ: كل سنة', 'Empty: every year')) ?></small></label>
          <label class="check cmp-option"><input type="radio" name="window" value="dates" <?= $hijri ? '' : 'checked' ?>> <?= e(m2L('أيام ميلادية', 'Calendar days')) ?></label>
          <label><?= e(m2L('من', 'From')) ?> <input type="date" name="date_from" value="<?= e($dates['from'] ?? '') ?>"></label>
          <label><?= e(m2L('إلى', 'To')) ?> <input type="date" name="date_to" value="<?= e($dates['to'] ?? '') ?>"></label>
          <?php campaignOlderView($db, $w, 'play/android', campaignToday()); ?></fieldset>
        <fieldset class="pub-form"><legend><?= e(m2L('المظهر', 'Look')) ?></legend>
          <label><?= e(m2L('يبدأ من', 'Starts from')) ?> <select name="look"><?php foreach (CAMPAIGN_LOOK_NAMES as $id => $n): ?><option value="<?= e($id) ?>" <?= $c['look'] === $id ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select> <small><?= e(m2L('ما تتركه فارغًا بالأسفل يأتي من هنا', 'Whatever you leave empty below comes from here')) ?></small></label>
          <label><?= e(m2L('الألوان', 'Colours')) ?> <select name="pair"><option value=""><?= e(m2L('ألوان المظهر نفسه', 'The colours of that look')) ?></option><?php foreach (m3PairList($db) as $p): ?><option value="<?= e($p['id']) ?>" <?= $c['pairId'] === $p['id'] ? 'selected' : '' ?>><?= e(m2L($p['name_ar'], $p['name_en'])) ?></option><?php endforeach; ?></select> <small><?= e(m2L('زوج فاتح وداكن من استوديو التصميم', 'A light and dark pair from the design studio')) ?></small></label>
          <?php $both('greeting_%s', m2L('التحية أعلى الرئيسية', 'Greeting on Home'), $c['greeting'], 60); ?></fieldset>
        <?php lookEditorView($db, $c['id']); ?>
        <fieldset class="pub-form"><legend><?= e(m2L('الصور', 'Pictures')) ?></legend>
          <?php foreach (CAMPAIGN_SLOTS as $slot): ?><label><?= e(campaignPlaceName($slot)) ?> <?php campaignPictureSelect("art[$slot]", $c['artwork'][$slot], $choices, m2L('من المظهر', 'From the look')); ?></label><?php endforeach; ?>
          <p class="muted"><?= e(m2L('ارفع الصور من', 'Upload pictures in the')) ?> <a href="./?section=media_center"><?= e(m2L('مركز الوسائط', 'media centre')) ?></a>. <?= e(m2L('الحد 2 ميجابايت للصورة. الصورة المختارة تأخذ عنوانًا عامًا ثابتًا عند الحفظ.', 'Up to 2 MB each. A chosen picture gets a fixed public address when you save.')) ?></p></fieldset>
        <fieldset><legend><?= e(m2L('البنرات', 'Banners')) ?></legend>
          <?php foreach (array_slice([...$c['banners'], $blank], 0, CAMPAIGN_MAX_BANNERS) as $i => $b): ?><details class="cmp-banner" <?= $b['id'] === '' ? '' : 'open' ?>><summary><?= $b['id'] === '' ? e(m2L('أضف بنرًا', 'Add a banner')) : '<bdi>' . e(m2L(...array_values($b['title']))) . '</bdi>' ?></summary>
            <div class="pub-form"><input type="hidden" name="banner[<?= $i ?>][id]" value="<?= e($b['id']) ?>">
              <?php $both("banner[$i][title_%s]", m2L('العنوان', 'Title'), $b['title'], 80); $both("banner[$i][body_%s]", m2L('النص', 'Text'), $b['body'], 200, 'textarea'); ?>
              <label><?= e(m2L('الصورة', 'Picture')) ?> <?php campaignPictureSelect("banner[$i][asset]", $b['asset'], $choices, m2L('بدون صورة', 'No picture')); ?> <small><?= e(m2L('عريضة، 16×7 تقريبًا', 'Wide, about 16×7')) ?></small></label>
              <label><?= e(m2L('الجزء الظاهر عند القص', 'Part kept when cropped')) ?> <select name="banner[<?= $i ?>][crop]"><?php foreach (CAMPAIGN_CROP_NAMES as $id => $n): ?><option value="<?= e($id) ?>" <?= $b['crop'] === $id ? 'selected' : '' ?>><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label>
              <label><?= e(m2L('يفتح شاشة', 'Opens')) ?> <input type="text" name="banner[<?= $i ?>][route]" dir="ltr" list="cmp-routes" value="<?= e($b['route']) ?>"></label>
              <label><?= e(m2L('الترتيب', 'Order')) ?> <input type="number" name="banner[<?= $i ?>][order]" min="1" max="9" value="<?= $i + 1 ?>"></label>
              <?php if ($b['id'] !== ''): ?><label class="check"><input type="checkbox" name="banner[<?= $i ?>][drop]" value="1"> <?= e(m2L('احذف هذا البنر', 'Remove this banner')) ?></label><?php endif; ?></div></details><?php endforeach; ?>
          <datalist id="cmp-routes"><?php foreach ($routes as $route): ?><option value="<?= e((string) $route) ?>"<?= m3RouteSinceLabel((string) $route) ?>><?php endforeach; ?></datalist></fieldset>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button>
      </form>
      <p><strong><?= e(m2L('الرئيسية أثناء الحملة', 'Home during the campaign')) ?></strong>: <?= e($c['layout'] === null ? m2L('كما هي في الأيام العادية', 'As on ordinary days') : screenWords($c['layout'])) ?>
        <a class="button quiet" href="./?<?= e(http_build_query(['section' => 'screens', 'place' => 'campaign:' . $c['id']])) ?>"><?= e(m2L('رتّبها في محرر الشاشات', 'Arrange it in the screen editor')) ?></a></p>
    </section>
    <?php
}

/** Look first, then approve; or stop. */
function campaignPublishView(PDO $db, array $c, string $target, int $revision, string $today): void
{
    $look = $_SESSION['cmp_look'] ?? null;
    $links = [];
    if (is_array($look) && $look['id'] === $c['id'] && $look['target'] === $target && ($span = campaignNext($c['window'], $today)) !== null) {
        $url = static fn (array $more): string => m3PreviewWebUrl($look['token'], $more);
        $links = [[m2L('أول يوم', 'First day'), $url(['m3_day' => $span['from']])], [m2L('آخر يوم', 'Last day'), $url(['m3_day' => $span['to']])], [m2L('اليوم الذي بعدها', 'The day after'), $url(['m3_day' => defaultsAddDays($span['to'], 1)])],
            [m2L('من أغلق الزينة', 'Decorations off'), $url(['m3_day' => $span['from'], 'm3_season' => 'off'])]];
    }
    $live = in_array($target, campaignTargetsWith($db, $c['id']), true);
    $hidden = static function () use ($c, $target): void { ?><input type="hidden" name="id" value="<?= e($c['id']) ?>"><input type="hidden" name="target" value="<?= e($target) ?>"><?php };
    $here = campaignLink(['id' => $c['id'], 'target' => $target]);
    ?>
    <section class="panel" id="cmp-publish" aria-label="<?= e(m2L('المعاينة والاعتماد', 'Preview and approval')) ?>">
      <h2><?= e(m2L('المعاينة والاعتماد', 'Preview and approval')) ?></h2>
      <form method="get" class="row"><input type="hidden" name="section" value="campaigns"><input type="hidden" name="id" value="<?= e($c['id']) ?>">
        <label><?= e(m2L('الوجهة', 'Destination')) ?> <select name="target"><?php foreach (CAMPAIGN_TARGETS as $t): ?><option value="<?= e($t) ?>" <?= $t === $target ? 'selected' : '' ?>><?= e(campaignTargetName($t)) ?></option><?php endforeach; ?></select></label> <button class="quiet"><?= e(m2L('اختر', 'Choose')) ?></button></form>
      <p><?= e($live ? m2L('الحملة موجودة عند مستخدمي هذه الوجهة.', 'Readers of this destination have the campaign.') : m2L('الحملة ليست عند مستخدمي هذه الوجهة.', 'Readers of this destination do not have the campaign.')) ?></p>
      <ol class="cmp-steps">
        <li><form method="post" action="<?= e($here) ?>#cmp-publish"><?php controls('cmp_look'); $hidden(); ?><button class="quiet"><?= e(m2L('جهّز المعاينة الخاصة', 'Prepare the private preview')) ?></button></form>
          <?php if ($links !== []): ?><p><?= e(m2L('افتح كل حالة في تبويب:', 'Open each case in a tab:')) ?></p><p class="pub-buttons"><?php foreach ($links as [$name, $href]): ?><a class="button quiet" href="<?= e($href) ?>" target="_blank" rel="noopener noreferrer"><?= e($name) ?></a><?php endforeach; ?></p><?php endif; ?></li>
        <li><form method="post" action="<?= e($here) ?>#confirm-action"><?php controls('cmp_approve_preview'); $hidden(); ?><button class="primary"><?= e(m2L('راجع واعتمد', 'Review and approve')) ?></button></form></li></ol>
      <?php if ($live): ?><form method="post" action="<?= e($here) ?>#confirm-action"><?php controls('cmp_stop_preview'); $hidden(); ?><button class="quiet"><?= e(m2L('أوقف الحملة عند المستخدمين', 'Stop it for readers')) ?></button></form>
      <?php elseif (campaignTargetsWith($db, $c['id']) === []): ?><details><summary><?= e(m2L('احذف من المسودة', 'Remove from the draft')) ?></summary><form method="post" action="<?= e(campaignLink()) ?>"><?php controls('cmp_remove'); ?><input type="hidden" name="draft" value="<?= $revision ?>"><input type="hidden" name="id" value="<?= e($c['id']) ?>"><p><?= e(m2L('تخرج الحملة من المسودة، وتبقى صورها في مركز الوسائط.', 'The campaign leaves the draft; its pictures stay in the media centre.')) ?></p><button class="quiet"><?= e(m2L('نعم، احذفها', 'Yes, remove it')) ?></button></form></details><?php endif; ?>
    </section>
    <?php
}

function campaignAdminView(PDO $db, array $user, ?array $result = null): void
{
    if (!m3Enabled() || !m3Protected()) { ?><section class="panel"><p><?= e(m2L('تصميم التطبيق عن بُعد غير مفعّل على هذا الخادم بعد، لذلك لا تصل أي حملة. زينة رمضان والعيد المدمجة تعمل كما هي.', 'Remote design is not turned on on this server yet, so no campaign can go out. The built-in Ramadan and Eid look works as it is.')) ?></p></section><?php return; }
    m3Prepare($db);
    campaignTables($db);
    $get = static fn (string $name): string => is_string($_GET[$name] ?? null) ? substr($_GET[$name], 0, 60) : '';
    $today = campaignToday();
    $draft = m3Draft($db);
    $campaigns = $draft['body']['campaigns'] ?? [];
    $target = in_array($get('target'), CAMPAIGN_TARGETS, true) ? $get('target') : ($result['preview']['target'] ?? CAMPAIGN_TARGETS[0]);
    if (isset($result['preview'])) campaignConfirmView($db, $result['preview'], $today);
    $open = array_values(array_filter($campaigns, static fn (array $c): bool => $c['id'] === $get('id')))[0] ?? null;
    if ($open !== null) {
        campaignPublishView($db, $open, $target, $draft['revision'], $today);
        campaignEditorView($db, $open, $draft['body'], $draft['revision']);
        return;
    }
    campaignListView($db, $campaigns, $draft['revision'], $today);
    // One that readers have and the draft lost can still be stopped.
    $lost = [];
    foreach (CAMPAIGN_TARGETS as $t) foreach (campaignLive($db, $t)['campaigns'] as $c) if (!in_array($c['id'], array_column($campaigns, 'id'), true)) $lost[] = [$t, $c];
    foreach ($lost as [$t, $c]) { ?><section class="panel"><p class="alert warn"><?= e(m2L('حملة عند المستخدمين وليست في المسودة: ', 'Readers have a campaign that is not in the draft: ') . m2L(...array_values($c['name'])) . ' — ' . campaignTargetName($t)) ?></p>
      <form method="post" action="<?= e(campaignLink()) ?>#confirm-action"><?php controls('cmp_stop_preview'); ?><input type="hidden" name="id" value="<?= e($c['id']) ?>"><input type="hidden" name="target" value="<?= e($t) ?>"><button class="quiet"><?= e(m2L('أوقفها', 'Stop it')) ?></button></form></section><?php }
    campaignCalendarView($db, $target, $today);
}
