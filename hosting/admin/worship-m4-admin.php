<?php
declare(strict_types=1);

require_once __DIR__ . '/library-m4-admin.php';
require_once __DIR__ . '/worship-m4.php';

/*
 * M4-07: the dashboard page «الأذكار والأدعية والحصن والأسماء والزكاة» (section worship_catalog) and its actions (ws_*). Owner only.
 * The texts themselves are still edited where they always were (daily, merits, hisn, duas, names pages); this page adds what batch 07
 * is about: the review queue (source and approval of each changed item), the order of the routine, Hisn restore through review,
 * zakat presets and the new-plan tasbih/khatma defaults. Every action changes the PRIVATE draft only (or shows a preview).
 * Publishing is the library's publication, which for this content runs only with its previewed, single-use confirmation.
 */

const WS_M4_ACTIONS = ['ws_publish_preview', 'ws_cancel', 'ws_approve', 'ws_revoke', 'ws_move', 'ws_reorder', 'ws_hisn_restore', 'ws_zakat_save', 'ws_defaults_save', 'ws_simulate'];

function wsM4Handles(string $action): bool
{
    return in_array($action, WS_M4_ACTIONS, true);
}

/** Runs one ws_* action. Returns ['notice' => string] when finished, or ['kind' => ...] for a result shown in place. */
function wsM4Action(PDO $db, array $user, string $action): array
{
    if (!wsM4Handles($action)) throw new InvalidArgumentException('Unknown worship action');
    $revision = static fn (): int => integer(field('revision'), 1, PHP_INT_MAX);
    $draft = static fn (callable $change) => quranM4Draft($db, $revision(), $change);
    $saved = 'حُفظ في المسودة؛ لا يراه أحد قبل نشر المكتبة بعد معاينتها.';
    switch ($action) {
        case 'ws_publish_preview':
            return ['kind' => 'publish', 'preview' => libraryM4Preview($db, $user)];
        case 'ws_cancel':
            m4PreviewRevoke($db, libraryM4Actor($user), field('token'));
            return ['notice' => 'أُلغيت المعاينة. لم يتغيّر شيء.'];
        case 'ws_approve':
            $key = field('key');
            $by = (string) ($user['username'] ?? '');
            $draft(static fn (array $p): array => worshipApprove($p, $key, $by, time()));
            return ['notice' => 'اعتُمد هذا النص بعينه؛ أي تعديل بعده يلغي الاعتماد. الاعتماد لا ينشر شيئًا.'];
        case 'ws_revoke':
            $key = field('key');
            $draft(static fn (array $p): array => worshipRevoke($p, $key));
            return ['notice' => 'أُلغي الاعتماد؛ لا ينشر العنصر حتى يُعتمد من جديد.'];
        case 'ws_move':
            $scope = field('scope');
            $id = field('id');
            $dir = field('dir');
            if (!in_array($dir, ['up', 'down'], true)) throw new InvalidArgumentException('اتجاه غير صالح.');
            $draft(static function (array $p) use ($scope, $id, $dir): array {
                $ids = wsM4Order($p, $scope);
                $at = array_search($id, $ids, true);
                if ($at === false) throw new InvalidArgumentException('العنصر ليس في هذه القائمة.');
                $to = $dir === 'up' ? $at - 1 : $at + 1;
                if ($to < 0 || $to >= count($ids)) throw new InvalidArgumentException('العنصر في آخر القائمة بالفعل.');
                [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
                return worshipReorder($p, $scope, $ids);
            });
            return ['notice' => 'أُعيد الترتيب في المسودة. المعرّفات كما هي فتبقى عدّادات الأجهزة.'];
        case 'ws_reorder':
            $scope = field('scope');
            $ordered = array_values(array_filter(array_map('trim', explode(',', field('order'))), static fn (string $v): bool => $v !== ''));
            $draft(static fn (array $p): array => worshipReorder($p, $scope, $ordered));
            return ['notice' => 'أُعيد الترتيب في المسودة. المعرّفات كما هي فتبقى عدّادات الأجهزة.'];
        case 'ws_hisn_restore':
            $id = field('id');
            $fp = field('fp');
            $draft(static fn (array $p): array => worshipHisnRestore($p, $id, $fp));
            return ['notice' => 'استُعيدت النسخة في المسودة تحت المعرّف نفسه، وهي بانتظار الاعتماد قبل أن تُنشر.'];
        case 'ws_zakat_save':
            $row = static fn (string $m): array => ['currency' => field($m . '_currency'), 'perGram' => field($m . '_price'), 'unit' => field($m . '_unit') ?: 'gram', 'source' => field($m . '_source'),
                'sourceUrl' => field($m . '_url'), 'asOf' => field($m . '_asof'), 'maxAgeDays' => field($m . '_age') ?: '7'];
            $input = ['basis' => field('basis'), 'gold' => $row('gold'), 'silver' => $row('silver')];
            $draft(static fn (array $p): array => worshipZakatSet($p, $input));
            return ['notice' => $saved . ' المعادلة ثابتة في التطبيق ولا تُدخل من هنا، ولا يُحفظ أي مبلغ شخصي.'];
        case 'ws_defaults_save':
            $input = ['tasbih' => ['phrase' => field('tasbih_phrase'), 'goal' => field('tasbih_goal')], 'khatma' => ['pagesPerSession' => field('khatma_pages')]];
            $draft(static fn (array $p): array => worshipDefaultsSet($p, $input));
            return ['notice' => $saved . ' لا يمسّ عدّادًا جاريًا ولا ختمة جارية على أي جهاز.'];
        default:
            $row = library($db);
            $draftPayload = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
            $published = is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null;
            $today = defaultsRealDay(field('today')) ?? gmdate('Y-m-d');
            return ['kind' => 'simulation', 'today' => $today, 'changes' => worshipM4Changes($draftPayload, $published, $today)];
    }
}

/** The current ids of a reorderable list (the list worshipReorder() takes). */
function wsM4Order(array $payload, string $scope): array
{
    if (str_starts_with($scope, 'group:')) {
        foreach (worshipGroups($payload) as $g) if ($g['id'] === substr($scope, 6)) return array_values(array_map('strval', (array) $g['entries']));
        throw new InvalidArgumentException('المجموعة غير موجودة.');
    }
    return match ($scope) {
        'merits' => array_values(array_map('strval', array_column((array) ($payload['adhkar']['merits'] ?? []), 'id'))),
        'hisn' => array_values(array_map('worshipHisnId', array_filter((array) ($payload['adhkar']['hisn']['topics'] ?? []), 'is_array'))),
        default => throw new InvalidArgumentException('لا يمكن ترتيب هذا القسم من هنا.'),
    };
}

// ---- The page -------------------------------------------------------------------------------------------------------------------------------

function wsM4MoveForms(string $scope, array $ids, array $labels, string $rev): void
{
    ?>
    <ol>
      <?php foreach ($ids as $n => $id): ?>
        <li><bdi><?= e($labels[$id] ?? $id) ?></bdi> <small dir="ltr">(<?= e($id) ?>)</small>
          <?php foreach (['up' => ['▲', 'أعلى'], 'down' => ['▼', 'أسفل']] as $dir => [$sign, $word]): ?>
            <?php if (($dir === 'up' && $n > 0) || ($dir === 'down' && $n < count($ids) - 1)): ?>
              <form method="post" class="inline"><?php controls('ws_move'); echo $rev; ?><input type="hidden" name="scope" value="<?= e($scope) ?>"><input type="hidden" name="id" value="<?= e($id) ?>"><input type="hidden" name="dir" value="<?= e($dir) ?>"><button class="quiet" aria-label="نقل <?= e($word) ?>"><?= $sign ?></button></form>
            <?php endif; ?>
          <?php endforeach; ?></li>
      <?php endforeach; ?>
    </ol>
    <?php
}

function wsM4View(PDO $db, array $user, ?array $result): void
{
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $published = is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null;
    $revision = (int) $row['revision'];
    $store = worshipStore($draft);
    $lim = worshipLimits();
    $areas = libraryM4Areas($draft, $published);
    $problems = in_array('worship', $areas, true) ? worshipProblems($draft, $published) : [];
    $changed = worshipChangedItems($draft, $published);
    $kinds = ['dhikr' => 'ذكر', 'merit' => 'فضيلة', 'hisn' => 'موضوع حصن', 'dua' => 'دعاء قرآني', 'dailyDua' => 'دعاء يومي', 'name' => 'اسم'];
    $reviews = ['approved' => 'معتمد', 'stale' => 'عُدِّل بعد اعتماده', 'pending' => 'غير معتمد'];
    if ($result !== null && ($result['kind'] ?? '') === 'publish') libM4PreviewView('publish', $result['preview']);
    $rev = '<input type="hidden" name="revision" value="' . $revision . '">';
    $entryLabels = [];
    foreach ((array) ($draft['adhkar']['daily']['entries'] ?? []) as $e) if (is_array($e) && isset($e['id'])) $entryLabels[(string) $e['id']] = (string) ($e['title']['ar'] ?? $e['id']);
    $meritLabels = [];
    foreach ((array) ($draft['adhkar']['merits'] ?? []) as $e) if (is_array($e) && isset($e['id'])) $meritLabels[(string) $e['id']] = (string) ($e['title']['ar'] ?? $e['id']);
    $hisnLabels = [];
    foreach ((array) ($draft['adhkar']['hisn']['topics'] ?? []) as $t) if (is_array($t)) $hisnLabels[worshipHisnId($t)] = (string) ($t['title']['ar'] ?? '');
    ?>
    <section class="panel">
      <h2>النشر</h2>
      <p>تُنشر هذه الأمور مع المكتبة. الفروق الآن: <?= in_array('worship', $areas, true) ? 'الأذكار والأدعية والحصن والأسماء والزكاة' : '— لا شيء هنا' ?>.</p>
      <?php foreach ($problems as $problem): ?><p class="alert warn" role="alert"><?= e($problem) ?></p><?php endforeach; ?>
      <form method="post" class="inline"><?php controls('ws_publish_preview'); ?><button class="primary">معاينة نشر المكتبة (تشمل الأذكار والأدعية والأسماء والزكاة)</button></form>
      <p><small>نصوص الأذكار والأدعية والأسماء تُحرَّر في صفحاتها المعتادة؛ هنا المصدر والاعتماد والترتيب والزكاة. لا يُنشر عنصر مُعدَّل بلا مصدر واعتماد لنصه الحالي. الاعتماد قرار المالك وحده ولا ينشر شيئًا.</small></p>
    </section>
    <section class="panel">
      <h2>مراجعة العناصر المتغيّرة (<?= e(arabicDigits((string) count($changed))) ?>)</h2>
      <?php if ($changed === []): ?><p>لا عنصر متغيّر عن النسخة المنشورة.</p><?php endif; ?>
      <?php foreach ($changed as $key => $item): $state = worshipReviewState($draft, $key); $own = worshipItemProblems($item['kind'], $item['item']); ?>
        <div><strong><bdi><?= e($kinds[$item['kind']]) ?> «<?= e($item['label']) ?>»</bdi></strong> — <?= e($reviews[$state['state']] ?? $state['state']) ?><?= worshipEligibility($draft, $key)['eligible'] ? ' — مؤهَّل للنشر المجدول لاحقًا' : '' ?>
          <?php foreach ($own as $line): ?><br><span class="alert warn"><?= e($line) ?></span><?php endforeach; ?>
          <?php if ($state['state'] !== 'approved' && $own === []): ?>
            <form method="post" class="inline"><?php controls('ws_approve'); echo $rev; ?><input type="hidden" name="key" value="<?= e($key) ?>"><button>اعتماد هذا النص</button></form>
          <?php elseif ($state['state'] === 'approved'): ?>
            <form method="post" class="inline"><?php controls('ws_revoke'); echo $rev; ?><input type="hidden" name="key" value="<?= e($key) ?>"><button class="quiet danger">إلغاء الاعتماد</button></form>
          <?php endif; ?></div>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <h2>ترتيب الروتين والفضائل والحصن</h2>
      <p>الترتيب موضع في قائمة فقط؛ كل عنصر معروف بمعرّفه، وعدّادات الأجهزة والمفضلة محفوظة بهذه المعرّفات فلا يغيّرها الترتيب. إعادة الترتيب لا تضيف ولا تحذف.</p>
      <?php foreach (worshipGroups($draft) as $g): ?><h3><bdi><?= e((string) $g['id']) ?></bdi></h3><?php wsM4MoveForms('group:' . $g['id'], array_values(array_map('strval', (array) $g['entries'])), $entryLabels, $rev); endforeach; ?>
      <h3>الفضائل</h3><?php wsM4MoveForms('merits', wsM4Order($draft, 'merits'), $meritLabels, $rev); ?>
      <h3>مواضيع الحصن</h3><?php wsM4MoveForms('hisn', wsM4Order($draft, 'hisn'), $hisnLabels, $rev); ?>
    </section>
    <section class="panel">
      <h2>حصن المسلم: النسخ المعتمدة</h2>
      <p>تُحفظ آخر <?= e(arabicDigits((string) WORSHIP_KEEP_VERSIONS)) ?> نسخ معتمدة لكل موضوع. الاستعادة تضع النسخة في المسودة تحت المعرّف نفسه <strong>وهي غير معتمدة</strong>؛ لا تُنشر حتى تُعتمد.</p>
      <?php $any = false; foreach ($hisnLabels as $id => $label): $history = worshipHisnHistory($draft, $id); if (count($history) < 1) continue; $any = true; ?>
        <h3><bdi><?= e($label) ?></bdi></h3>
        <?php $current = worshipItems($draft)["hisn:$id"]['item'] ?? null; foreach ($history as $h): $isNow = $current !== null && worshipFingerprint($current) === $h['fp']; ?>
          <div><bdi dir="ltr"><?= e(gmdate('Y-m-d H:i', (int) $h['at'])) ?></bdi> — <?= e((string) $h['by']) ?> — <bdi dir="ltr"><?= e($h['fp']) ?></bdi><?= $isNow ? ' (الحالية)' : '' ?>
            <?php if (!$isNow): ?><form method="post" class="inline"><?php controls('ws_hisn_restore'); echo $rev; ?><input type="hidden" name="id" value="<?= e($id) ?>"><input type="hidden" name="fp" value="<?= e($h['fp']) ?>"><button>استعادة للمراجعة</button></form><?php endif; ?></div>
        <?php endforeach; ?>
      <?php endforeach; if (!$any): ?><p>لا نسخ معتمدة محفوظة بعد؛ تُحفظ عند اعتماد موضوع.</p><?php endif; ?>
    </section>
    <section class="panel">
      <h2>الزكاة: الإعدادات المسبقة ومصدر السعر</h2>
      <p>المعادلة ثابتة في التطبيق (٢٫٥٪، نصاب <?= e(arabicDigits((string) (int) WORSHIP_NISAB_GOLD)) ?> جم ذهب أو <?= e(arabicDigits((string) (int) WORSHIP_NISAB_SILVER)) ?> جم فضة) ولا تُدخل ولا تُعدَّل من الخادم. هنا فقط أساس النصاب وسعر مرجعي بمصدره وعملته وتاريخه ومدة صلاحيته (الوحدة الجرام). لا يُحفظ أي مبلغ شخصي.</p>
      <form method="post"><?php controls('ws_zakat_save'); echo $rev; ?>
        <label>أساس النصاب <select name="basis"><option value="">— افتراضي التطبيق (ذهب)</option><?php foreach ($lim['zakat']['bases'] as $b): ?><option<?= ($store['zakat']['basis'] ?? '') === $b ? ' selected' : '' ?>><?= e($b) ?></option><?php endforeach; ?></select></label>
        <?php foreach (['gold' => 'الذهب (جرام ٢٤)', 'silver' => 'الفضة (جرام نقي)'] as $m => $name): $p = $store['zakat'][$m] ?? []; $st = worshipZakatStatus($p ?: null, gmdate('Y-m-d')); ?>
          <fieldset><legend>سعر <?= e($name) ?> — <?= ['missing' => 'لا سعر', 'fresh' => 'حديث', 'stale' => 'متقادم'][$st['status']] ?></legend>
            <label>العملة <select name="<?= $m ?>_currency"><option value="">—</option><?php foreach (WORSHIP_CURRENCIES as $c): ?><option<?= ($p['currency'] ?? '') === $c ? ' selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></label>
            <label>سعر الجرام <input name="<?= $m ?>_price" dir="ltr" size="10" value="<?= e((string) ($p['perGram'] ?? '')) ?>"></label>
            <label>المصدر <input name="<?= $m ?>_source" maxlength="<?= WORSHIP_SOURCE_MAX ?>" value="<?= e((string) ($p['source'] ?? '')) ?>"></label>
            <label>رابط المصدر (اختياري) <input name="<?= $m ?>_url" dir="ltr" value="<?= e((string) ($p['sourceUrl'] ?? '')) ?>"></label>
            <label>تاريخ السعر <input name="<?= $m ?>_asof" dir="ltr" placeholder="YYYY-MM-DD" value="<?= e((string) ($p['asOf'] ?? '')) ?>"></label>
            <label>صالح لـ (أيام) <input name="<?= $m ?>_age" dir="ltr" size="3" value="<?= e((string) ($p['maxAgeDays'] ?? '7')) ?>"></label>
          </fieldset>
        <?php endforeach; ?>
        <button>حفظ في المسودة</button></form>
    </section>
    <section class="panel">
      <h2>التسبيح والختمة: افتراضيات الخطط الجديدة</h2>
      <p>تخصّ من لا عدّاد ولا خطة عنده فقط. عدّاد جارٍ أو ختمة جارية على جهاز تبقى كما هي؛ وما يخزّنه الجهاز يُعدّ اختيارًا لصاحبه.</p>
      <form method="post"><?php controls('ws_defaults_save'); echo $rev; ?>
        <label>عبارة التسبيح (٠–<?= e((string) ($lim['tasbih']['phrases'] - 1)) ?>) <input name="tasbih_phrase" dir="ltr" size="3" value="<?= e((string) ($store['defaults']['tasbih']['phrase'] ?? '')) ?>"></label>
        <label>هدف التسبيح <select name="tasbih_goal"><option value="">— افتراضي التطبيق (٣٣)</option><?php foreach ($lim['tasbih']['goals'] as $g): ?><option<?= ($store['defaults']['tasbih']['goal'] ?? null) === $g ? ' selected' : '' ?>><?= e((string) $g) ?></option><?php endforeach; ?></select></label>
        <label>صفحات جلسة الختمة (<?= e((string) $lim['khatma']['pages']['min']) ?>–<?= e((string) $lim['khatma']['pages']['max']) ?>) <input name="khatma_pages" dir="ltr" size="4" value="<?= e((string) ($store['defaults']['khatma']['pagesPerSession'] ?? '')) ?>"></label>
        <button>حفظ في المسودة</button></form>
    </section>
    <section class="panel">
      <h2>محاكاة (أجهزة نموذجية ومثال زكاة مخترع)</h2>
      <form method="post"><?php controls('ws_simulate'); echo $rev; ?><label>اليوم <input name="today" dir="ltr" value="<?= e(gmdate('Y-m-d')) ?>"></label> <button>محاكاة</button></form>
      <?php if ($result !== null && ($result['kind'] ?? '') === 'simulation'): $c = $result['changes']; $ex = $c['zakat']['example']; ?>
        <h3>مثال الزكاة (أرقام مخترعة: نقد <?= e(arabicDigits((string) $ex['inputs']['cash'])) ?>، ذهب ٢٤ <?= e(arabicDigits((string) $ex['inputs']['gold24'])) ?> جم، دين <?= e(arabicDigits((string) $ex['inputs']['debts'])) ?>)</h3>
        <p>الأساس <bdi><?= e((string) $ex['basis']) ?></bdi><?= $ex['demoPrices'] ? ' — أسعار توضيحية' : '' ?>: الثروة <bdi><?= e(dfM4Value($ex['result']['wealth'])) ?></bdi> · النصاب <bdi><?= e(dfM4Value($ex['result']['nisab'])) ?></bdi> · المستحق <bdi><?= e(dfM4Value($ex['result']['due'])) ?></bdi></p>
        <?php foreach (worshipPersonas() as $persona): ?>
          <details><summary><?= e($persona['label']) ?></summary><ul><?php foreach (worshipDefaultsEffective($c['defaults']['after'], $persona['device']) as $setting => $r): ?><li><bdi><?= e($setting) ?></bdi>: <?= e(dfM4Value($r['value'])) ?> — <?= e(dfM4SourceLabel($r['source'] === 'device' ? 'user' : $r['source'])) ?></li><?php endforeach; ?></ul></details>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
    <?php
}
