<?php
declare(strict_types=1);

require_once __DIR__ . '/library-m4-admin.php';
require_once __DIR__ . '/defaults-m4.php';

/*
 * M4-06: the dashboard page «الإعدادات الافتراضية والتقويم» (section defaults_catalog) and its actions (df_*). Owner only.
 * Every action here changes the PRIVATE draft only (or shows a preview / a simulation). Publishing is the library's publication, which
 * for these settings runs only with its previewed, single-use confirmation (library-m4.php). The Ramadan journey dates stay on the app
 * settings page («رحلة رمضان»), and are shown and checked here because they belong to the same calendar.
 */

const DF_M4_ACTIONS = ['df_publish_preview', 'df_cancel', 'df_reading_save', 'df_memorize_save', 'df_playback_save', 'df_prayer_set', 'df_prayer_remove',
    'df_qibla_save', 'df_calendar_save', 'df_reminders_save', 'df_override_set', 'df_override_remove', 'df_simulate'];

function dfM4Handles(string $action): bool
{
    return in_array($action, DF_M4_ACTIONS, true);
}

/** Checked values of a multi-checkbox field, as clean strings. */
function dfM4List(string $name): array
{
    $raw = $_POST[$name] ?? [];
    return is_array($raw) ? array_values(array_filter(array_map('strval', $raw), static fn (string $v): bool => $v !== '')) : [];
}

/**
 * Runs one df_* action. Returns ['notice' => string] when it finished, or ['kind' => ...] for a result shown in place
 * (a publication preview or a simulation).
 */
function dfM4Action(PDO $db, array $user, string $action): array
{
    if (!dfM4Handles($action)) throw new InvalidArgumentException('Unknown defaults action');
    $revision = static fn (): int => integer(field('revision'), 1, PHP_INT_MAX);
    $draft = static fn (callable $change) => quranM4Draft($db, $revision(), $change);
    $saved = 'حُفظ في المسودة؛ لا يراه أحد قبل نشر المكتبة بعد معاينتها، ولا يقرؤه التطبيق الحالي قبل إصدار أحدث.';
    switch ($action) {
        case 'df_publish_preview':
            return ['kind' => 'publish', 'preview' => libraryM4Preview($db, $user)];
        case 'df_cancel':
            m4PreviewRevoke($db, libraryM4Actor($user), field('token'));
            return ['notice' => 'أُلغيت المعاينة. لم يتغيّر شيء.'];
        case 'df_reading_save':
            $values = defaultsReadingValidate(['fontSize' => field('font_size'), 'paper' => field('paper'), 'mode' => field('mode')]);
            $draft(static fn (array $p): array => defaultsSetSimple($p, 'reading', $values));
            return ['notice' => $saved];
        case 'df_memorize_save':
            $values = defaultsMemorizeValidate(['target' => field('target'), 'view' => field('view')]);
            $draft(static fn (array $p): array => defaultsSetSimple($p, 'memorize', $values));
            return ['notice' => $saved];
        case 'df_playback_save':
            $values = defaultsPlaybackValidate(['speed' => field('speed')]);
            $draft(static fn (array $p): array => defaultsSetSimple($p, 'playback', $values));
            return ['notice' => $saved . ' الصوت الجاري لا يتغيّر في أي حال.'];
        case 'df_prayer_set':
            $input = ['country' => field('country'), 'method' => field('method'), 'hanafiAsr' => field('hanafi'),
                'iqama' => ['fajr' => field('iqama_fajr'), 'dhuhr' => field('iqama_dhuhr'), 'asr' => field('iqama_asr'), 'maghrib' => field('iqama_maghrib'), 'isha' => field('iqama_isha')]];
            $draft(static fn (array $p): array => defaultsPrayerSet($p, $input));
            return ['notice' => $saved . ' الإعداد الإقليمي يخصّ من لم يختر طريقته بنفسه، ولا يرفع موقع أحد.'];
        case 'df_prayer_remove':
            $draft(static fn (array $p): array => defaultsPrayerRemove($p, field('country')));
            return ['notice' => 'أُزيل الإعداد الإقليمي؛ تعود الدولة لطريقة التطبيق نفسه.'];
        case 'df_qibla_save':
            $values = defaultsQiblaValidate(['guidanceAr' => field('guidance_ar'), 'guidanceEn' => field('guidance_en')]);
            $draft(static fn (array $p): array => defaultsSetSimple($p, 'qibla', $values));
            return ['notice' => $saved . ' اتجاه القبلة لا يتغيّر.'];
        case 'df_reminders_save':
            if (getenv('MADAR_M6') !== '1') throw new InvalidArgumentException('بداية التذكيرات غير مفعّلة على هذا الخادم بعد.');
            $times = $texts = [];
            foreach (array_keys(DEFAULTS_REMINDER_TIMES) as $k) $times[$k] = field('time_' . $k);
            foreach (array_keys(DEFAULTS_REMINDER_TEXTS) as $k) $texts[$k] = ['ar' => field("text_{$k}_ar"), 'en' => field("text_{$k}_en")];
            $values = defaultsRemindersValidate(['times' => $times, 'texts' => $texts]);
            $draft(static fn (array $p): array => defaultsSetSimple($p, 'reminders', $values));
            return ['notice' => $saved . ' لا يشغّل هذا أي تذكير على أي هاتف.'];
        case 'df_calendar_save':
            $adjust = field('hijri_adjust');
            $hidden = dfM4List('hidden');
            $draft(static function (array $p) use ($adjust, $hidden): array {
                $current = defaultsStoreOf($p)['calendar'];
                return defaultsCalendarSet($p, ['hijriAdjust' => $adjust, 'hidden' => $hidden, 'overrides' => $current['overrides']]);
            });
            return ['notice' => $saved . ' التقويم منفصل عن ثيم رمضان وعن الإشعارات.'];
        case 'df_override_set':
            $row = ['id' => field('occasion'), 'hijriYear' => field('hijri_year'), 'gregorian' => field('gregorian')];
            $draft(static function (array $p) use ($row): array {
                $current = defaultsStoreOf($p)['calendar'];
                $clean = defaultsOverrideValidate($row);
                $overrides = array_values(array_filter($current['overrides'], static fn (array $o): bool => !($o['id'] === $clean['id'] && $o['hijriYear'] === $clean['hijriYear'])));
                $overrides[] = $clean;
                return defaultsCalendarSet($p, ['hijriAdjust' => $current['hijriAdjust'], 'hidden' => $current['hidden'], 'overrides' => $overrides]);
            });
            return ['notice' => 'حُفظ تاريخ المناسبة في المسودة ضمن الحد المراجَع (يومان).'];
        case 'df_override_remove':
            $id = field('occasion');
            $year = field('hijri_year');
            $draft(static function (array $p) use ($id, $year): array {
                $current = defaultsStoreOf($p)['calendar'];
                $overrides = array_values(array_filter($current['overrides'], static fn (array $o): bool => !($o['id'] === $id && (string) $o['hijriYear'] === $year)));
                return defaultsCalendarSet($p, ['hijriAdjust' => $current['hijriAdjust'], 'hidden' => $current['hidden'], 'overrides' => $overrides]);
            });
            return ['notice' => 'أُزيل التاريخ المخصّص؛ تعود المناسبة لحساب أم القرى.'];
        default:
            $row = library($db);
            $draftPayload = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
            $published = is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null;
            $today = defaultsRealDay(field('today')) ?? gmdate('Y-m-d');
            $country = strtoupper(field('country'));
            if ($country !== '' && !in_array($country, defaultsCountries(), true)) throw new InvalidArgumentException('الدولة غير موجودة في القائمة المعتمدة.');
            return ['kind' => 'simulation', 'today' => $today, 'country' => $country === '' ? 'EG' : $country,
                'changes' => defaultsM4Changes($draftPayload, $published, $today),
                'effective' => array_map(static fn (array $persona): array => defaultsEffective($draftPayload, $persona['explicit'], $country === '' ? 'EG' : $country), defaultsPersonas(defaultsStoreOf($published ?? []))),
                'hijri' => defaultsM4Today($draftPayload, $published, $today), 'occasions' => defaultsOccasionDates($draftPayload, $today),
                'prayer' => defaultsPrayerFor($draftPayload, $country === '' ? 'EG' : $country)];
    }
}

/** M6-06: where the reminders on the phone begin. The user turns each one on; nothing here can. */
function dfM4Reminders(array $mine, string $rev): void
{
    ?>
    <section class="panel" id="df-reminders">
      <h2><?= e(m2L('بداية تذكيرات الجهاز', 'Starting points of the phone’s reminders')) ?></h2>
      <p><?= e(m2L('كل التذكيرات مقفولة حتى يشغّلها المستخدم على هاتفه، ولا يستطيع أحد تشغيلها من هنا. الأوقات تصل لمن لم يحفظ إعدادات تذكيراته بعد، ومن حفظها تبقى له. تقرؤها نسخة 9 وما بعدها.', 'Every reminder is off until the user turns it on, and nobody can turn one on from here. The times reach those who have not saved their reminder settings; those who did keep theirs. Read from version 9 on.')) ?></p>
      <form method="post"><?php controls('df_reminders_save'); echo $rev; ?>
        <?php foreach (DEFAULTS_REMINDER_TIMES as $k => $rule): $now = $mine['times'][$k] ?? null; $clock = $rule['max'] === 1439; ?><label><?= e(m2L(...DEFAULTS_REMINDER_NAMES[$k])) ?> <input type="<?= $clock ? 'time' : 'number' ?>" name="time_<?= e($k) ?>" dir="ltr"<?= $clock ? '' : ' min="' . $rule['min'] . '" max="' . $rule['max'] . '"' ?> value="<?= e((string) (is_int($now) ? ($clock ? defaultsClock($now) : $now) : '')) ?>"> <small><?= e(m2L('في التطبيق: ', 'In the app: ')) ?><bdi dir="ltr"><?= e((string) ($clock ? defaultsClock($rule['default']) : $rule['default'])) ?></bdi></small></label><?php endforeach; ?>
        <h3><?= e(m2L('السطر الثاني في الإشعار', 'The notification’s second line')) ?></h3>
        <p><small><?= e(m2L('كلام التطبيق فقط. الأدعية والآيات والأحاديث تأتي من مصادرها المراجعة ولا تُكتب هنا. الفارغ يستخدم نص التطبيق.', 'The app’s own wording only. Supplications, verses and hadith come from their reviewed sources and are not written here. Empty uses the app’s text.')) ?></small></p>
        <?php foreach (DEFAULTS_REMINDER_TEXTS as $k => $shipped): foreach (['ar' => ['عربي', 'Arabic', 'rtl'], 'en' => ['إنجليزي', 'English', 'ltr']] as $l => $n): ?><label><?= e(m2L(...DEFAULTS_REMINDER_NAMES[$k]) . ' — ' . m2L($n[0], $n[1])) ?> <input name="text_<?= e($k) ?>_<?= $l ?>" dir="<?= $n[2] ?>" lang="<?= $l ?>" maxlength="<?= DEFAULTS_REMINDER_TEXT_MAX ?>" placeholder="<?= e($shipped[$l === 'ar' ? 0 : 1]) ?>" value="<?= e((string) ($mine['texts'][$k][$l] ?? '')) ?>"></label><?php endforeach; endforeach; ?>
        <button><?= e(m2L('حفظ في المسودة', 'Save to the draft')) ?></button></form>
    </section>
    <?php
}

// ---- The page -------------------------------------------------------------------------------------------------------------------------------

function dfM4View(PDO $db, array $user, ?array $result): void
{
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $published = is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null;
    $revision = (int) $row['revision'];
    $store = defaultsStoreOf($draft);
    $lim = defaultsLimits();
    $areas = libraryM4Areas($draft, $published);
    $problems = defaultsProblems($draft);
    $ramadan = ramadanDates($draft['app']['ramadan'] ?? null);
    if ($result !== null && ($result['kind'] ?? '') === 'publish') libM4PreviewView('publish', $result['preview']);
    $rev = '<input type="hidden" name="revision" value="' . $revision . '">';
    ?>
    <section class="panel">
      <h2>النشر</h2>
      <p>تُنشر هذه الإعدادات مع المكتبة. الفروق الآن: <?= in_array('defaults', $areas, true) ? 'الإعدادات الافتراضية والتقويم' : '— لا شيء هنا' ?>.</p>
      <?php foreach ($problems as $problem): ?><p class="alert warn" role="alert"><?= e($problem) ?></p><?php endforeach; ?>
      <form method="post" class="inline"><?php controls('df_publish_preview'); ?><button class="primary">معاينة نشر المكتبة (تشمل الإعدادات الافتراضية والتقويم)</button></form>
      <p><small>القيمة الافتراضية لا تغيّر ما اختاره المستخدم بنفسه ولا الصوت الجاري ولا تقدّم الحفظ. أي حفظ هنا مسودة خاصة؛ والتطبيق الحالي لا يقرأ هذه الإعدادات قبل إصدار أحدث، عدا تواريخ رحلة رمضان.</small></p>
    </section>
    <section class="panel">
      <h2>القراءة</h2>
      <p>افتراضيات التطبيق: حجم الخط <?= e((string) $lim['reading']['fontSize']['default']) ?> (من <?= e((string) $lim['reading']['fontSize']['min']) ?> إلى <?= e((string) $lim['reading']['fontSize']['max']) ?>)، الخلفية تلقائية، التصفح صفحة كاملة من غير تمرير (والتطبيق المثبّت الأقدم: تمرير). اترك الحقل فارغًا ليبقى افتراضي التطبيق.</p>
      <form method="post"><?php controls('df_reading_save'); echo $rev; ?>
        <label>حجم الخط <input name="font_size" dir="ltr" value="<?= e((string) ($store['reading']['fontSize'] ?? '')) ?>"></label>
        <label>خلفية الصفحة <select name="paper"><option value="">— افتراضي التطبيق</option><?php foreach ($lim['reading']['paper'] as $p): ?><option<?= ($store['reading']['paper'] ?? '') === $p ? ' selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?></select></label>
        <label>نمط التصفح <select name="mode"><option value="">— افتراضي التطبيق</option><?php foreach ($lim['reading']['mode'] as $m): ?><option value="<?= e($m) ?>"<?= ($store['reading']['mode'] ?? '') === $m ? ' selected' : '' ?>><?= e(['page' => 'صفحة كاملة', 'scroll' => 'تمرير', 'swipe' => 'سحب', 'flip' => 'تقليب'][$m] ?? $m) ?></option><?php endforeach; ?></select></label>
        <button>حفظ في المسودة</button></form>
    </section>
    <section class="panel">
      <h2>التحفيظ والتشغيل</h2>
      <p>تمارين التحفيظ المدعومة: الآية كاملة، أول كلمة، مخفية. الافتراضي يبدأ به كل جلسة جديدة فقط ولا يمسّ خطة الحفظ ولا ما حُفظ. سرعة التشغيل الافتراضية من سرعات التطبيق ولا تغيّر صوتًا يعمل الآن.</p>
      <form method="post"><?php controls('df_memorize_save'); echo $rev; ?>
        <label>عدد التكرار <input name="target" dir="ltr" value="<?= e((string) ($store['memorize']['target'] ?? '')) ?>"></label>
        <label>نمط العرض <select name="view"><option value="">— افتراضي التطبيق</option><?php foreach ($lim['memorize']['view'] as $v): ?><option<?= ($store['memorize']['view'] ?? '') === $v ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
        <button>حفظ في المسودة</button></form>
      <form method="post"><?php controls('df_playback_save'); echo $rev; ?>
        <label>سرعة التشغيل <select name="speed"><option value="">— افتراضي التطبيق</option><?php foreach ($lim['playback']['speeds'] as $s): ?><option value="<?= e(dfM4Value($s)) ?>"<?= ($store['playback']['speed'] ?? null) === $s ? ' selected' : '' ?>><?= e(dfM4Value($s)) ?>×</option><?php endforeach; ?></select></label>
        <button>حفظ في المسودة</button></form>
    </section>
    <section class="panel">
      <h2>الصلاة والإقامة حسب الدولة</h2>
      <p>تُختار الدولة من القائمة المعتمدة (لا موقع يُرفع). الطريقة من طرق التطبيق المعروفة: طريقة جهة الدولة أو إحدى الطريقتين العامّتين. تُقارن بالزوايا المثبّتة في <bdi>tests/fixtures/prayer-method-fixtures.json</bdi>. من اختار طريقته بنفسه لا يتغيّر.</p>
      <?php foreach ($store['prayer'] as $country => $mine): $p = defaultsPrayerFor($draft, (string) $country); ?>
        <form method="post" class="inline"><?php controls('df_prayer_remove'); echo $rev; ?><input type="hidden" name="country" value="<?= e((string) $country) ?>">
          <strong><bdi><?= e((string) $country) ?></bdi></strong> — <bdi><?= e($p['method']) ?></bdi> (فجر <?= e(dfM4Value($p['fixture']['fajr'])) ?>°) — الإقامة <bdi><?= e(implode('/', $p['iqama'])) ?></bdi> — عصر الحنفية: <?= e(dfM4Value($p['hanafiAsr'])) ?> <button class="quiet danger">إزالة</button></form>
      <?php endforeach; ?>
      <form method="post"><?php controls('df_prayer_set'); echo $rev; ?>
        <label>الدولة <select name="country"><?php foreach (defaultsCountries() as $c): ?><option><?= e($c) ?></option><?php endforeach; ?></select></label>
        <label>الطريقة <select name="method"><option value="">— طريقة الدولة في التطبيق</option><?php foreach (array_keys(defaultsMethods()) as $m): ?><option><?= e($m) ?></option><?php endforeach; ?></select></label>
        <?php foreach (DEFAULTS_IQAMA_SLOTS as $slot): ?><label>إقامة <?= e($slot) ?> (دقائق) <input name="iqama_<?= e($slot) ?>" dir="ltr" size="3"></label><?php endforeach; ?>
        <label>عصر الحنفية <select name="hanafi"><option value="">— لا</option><option value="1">نعم</option></select></label>
        <button>حفظ في المسودة</button></form>
    </section>
    <section class="panel">
      <h2>القبلة</h2>
      <p>إرشاد فقط: سطر نصي قصير. اتجاه القبلة وقراءة البوصلة وطلب الموقع لا تُعدَّل من هنا، ويبقى المفتاح العام لشاشة القبلة في «إعدادات التطبيق».</p>
      <form method="post"><?php controls('df_qibla_save'); echo $rev; ?>
        <label>إرشاد بالعربية <input name="guidance_ar" maxlength="<?= DEFAULTS_GUIDANCE_MAX ?>" value="<?= e((string) ($store['qibla']['guidanceAr'] ?? '')) ?>"></label>
        <label>إرشاد بالإنجليزية <input name="guidance_en" dir="ltr" maxlength="<?= DEFAULTS_GUIDANCE_MAX ?>" value="<?= e((string) ($store['qibla']['guidanceEn'] ?? '')) ?>"></label>
        <button>حفظ في المسودة</button></form>
    </section>
    <?php if (getenv('MADAR_M6') === '1') dfM4Reminders($store['reminders'], $rev); ?>
    <section class="panel">
      <h2>التقويم الهجري والمناسبات</h2>
      <p>التقويم هو تقويم أم القرى. يمكنك إزاحة التاريخ يومًا أو يومين، وإخفاء مناسبة، وتحديد تاريخ مناسبة لسنة بعينها بعد الرؤية (ضمن يومين من الحساب). شهر المناسبة ويومها ثابتان. هذا منفصل عن ثيم رمضان وعن الإشعارات.</p>
      <p>تواريخ رحلة رمضان (يقرؤها التطبيق الحالي، وتُضبط في <a href="./?section=season_dates">مواعيد رمضان والعيد</a>): بداية <bdi><?= e($ramadan['start'] ?: '—') ?></bdi> · ظهور من <bdi><?= e($ramadan['show_from'] ?: '—') ?></bdi> · اختفاء <bdi><?= e($ramadan['show_until'] ?: '—') ?></bdi></p>
      <form method="post"><?php controls('df_calendar_save'); echo $rev; ?>
        <label>إزاحة التاريخ الهجري (أيام) <input name="hijri_adjust" dir="ltr" size="3" value="<?= e((string) $store['calendar']['hijriAdjust']) ?>"></label>
        <fieldset><legend>مناسبات مخفية</legend><?php foreach (defaultsOccasions() as $id => $o): ?><label><input type="checkbox" name="hidden[]" value="<?= e($id) ?>"<?= in_array($id, $store['calendar']['hidden'], true) ? ' checked' : '' ?>> <?= e($o['ar']) ?></label> <?php endforeach; ?></fieldset>
        <button>حفظ في المسودة</button></form>
      <?php foreach ($store['calendar']['overrides'] as $o): ?>
        <form method="post" class="inline"><?php controls('df_override_remove'); echo $rev; ?><input type="hidden" name="occasion" value="<?= e($o['id']) ?>"><input type="hidden" name="hijri_year" value="<?= e((string) $o['hijriYear']) ?>">
          <?= e(defaultsOccasions()[$o['id']]['ar'] ?? $o['id']) ?> <bdi><?= e((string) $o['hijriYear']) ?> هـ</bdi> ← <bdi><?= e($o['gregorian']) ?></bdi> <button class="quiet danger">إزالة</button></form>
      <?php endforeach; ?>
      <form method="post"><?php controls('df_override_set'); echo $rev; ?>
        <label>المناسبة <select name="occasion"><?php foreach (defaultsOccasions() as $id => $o): ?><option value="<?= e($id) ?>"><?= e($o['ar']) ?></option><?php endforeach; ?></select></label>
        <label>السنة الهجرية <input name="hijri_year" dir="ltr" size="5"></label> <label>التاريخ الميلادي <input name="gregorian" dir="ltr" placeholder="2027-02-08"></label>
        <button>حفظ التاريخ في المسودة</button></form>
    </section>
    <section class="panel">
      <h2>محاكاة يوم وبلد</h2>
      <p>تعرض ما يحدث لمستخدم جديد ولمن اختار قبل ولمن اختار القيمة نفسها صراحةً ولمن كتب له إصدار قديم كل الحقول، في يوم وبلد تختارهما.</p>
      <form method="post"><?php controls('df_simulate'); echo $rev; ?>
        <label>اليوم <input name="today" dir="ltr" value="<?= e(gmdate('Y-m-d')) ?>"></label>
        <label>الدولة <select name="country"><?php foreach (defaultsCountries() as $c): ?><option<?= $c === 'EG' ? ' selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></label>
        <button>محاكاة</button></form>
      <?php if ($result !== null && ($result['kind'] ?? '') === 'simulation'): ?>
        <h3>النتيجة لـ <bdi><?= e($result['country']) ?></bdi> في <bdi><?= e($result['today']) ?></bdi></h3>
        <p>التاريخ الهجري: <bdi><?= e((string) ($result['hijri']['after'] ?? '—')) ?></bdi> — الطريقة <bdi><?= e($result['prayer']['method']) ?></bdi> — الإقامة <bdi><?= e(implode('/', $result['prayer']['iqama'])) ?></bdi></p>
        <?php foreach (defaultsPersonas(defaultsStoreOf($published ?? [])) as $id => $persona): ?>
          <details><summary><?= e($persona['label']) ?></summary><ul><?php foreach ($result['effective'][$id] as $setting => $r): ?><li><bdi><?= e($setting) ?></bdi>: <?= e(dfM4Value($r['value'])) ?> — <?= e(dfM4SourceLabel($r['source'])) ?></li><?php endforeach; ?></ul></details>
        <?php endforeach; ?>
        <?php if ($result['occasions'] !== []): ?><ul><?php foreach ($result['occasions'] as $o): ?><li><bdi><?= e($o['id']) ?></bdi> — <bdi><?= e($o['date']) ?></bdi> (<?= e(['tabular' => 'أم القرى', 'shifted' => 'بإزاحة', 'owner-date' => 'تاريخ مخصّص'][$o['source']] ?? $o['source']) ?>)<?= $o['hidden'] ? ' — مخفية' : '' ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}
