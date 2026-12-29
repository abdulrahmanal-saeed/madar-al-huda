<?php
if (!defined('MADAR_ADMIN')) { http_response_code(404); exit; }
$today = campaignToday();
$dates = seasonDates($draft, $today);
$days = $dates['days'];
$own = static fn (string $id): string => $days[$id]['date'] === $days[$id]['calculated'] ? '' : $days[$id]['date'];
$journey = ramadanDates($draft['app']['ramadan'] ?? null);
$late = $publishedPayload === null ? null : seasonDatesLate($publishedPayload, $today);
$near = seasonDatesShift($dates, $today);
$range = static fn (string $id): string => 'min="' . e(defaultsAddDays($days[$id]['calculated'], -DEFAULTS_OVERRIDE_DAYS)) . '" max="' . e(defaultsAddDays($days[$id]['calculated'], DEFAULTS_OVERRIDE_DAYS)) . '"';
$rows = [
    'ramadan-start' => m2L('أول رمضان', 'First of Ramadan'), 'eid-al-fitr' => m2L('عيد الفطر', 'Eid al-Fitr'), 'dhul-hijjah-start' => m2L('أول ذي الحجة', 'First of Dhu al-Hijjah'),
    'arafah' => m2L('يوم عرفة', 'Day of Arafah'), 'eid-al-adha' => m2L('عيد الأضحى', 'Eid al-Adha'),
];
?>
<?php if ($late !== null): ?><p class="alert warn" role="status"><?= e(m2L('التاريخ الهجري في التطبيق يحتاج أن يتغيّر الآن ليطابق المواعيد. اضغط «حفظ في المسودة»، ثم «راجع وانشر».', 'The Hijri date in the app has to change now to follow these days. Save to the draft, then review and publish.')) ?></p><?php endif; ?>
<section class="panel" id="season-now">
  <h2><?= e(m2L('مواعيد سنة ', 'Days of ') . $dates['year'] . m2L(' هـ', ' AH')) ?></h2>
  <ul class="facts">
    <?php foreach ($rows as $id => $label): ?>
      <li><span><?= e($label) ?></span><strong><?= e(seasonDatesDay($days[$id]['date'])) ?></strong><?php if ($days[$id]['date'] !== $days[$id]['calculated']): ?> <span class="badge warn"><?= e(m2L('عدّلته أنت', 'Set by you')) ?></span><?php endif; ?></li>
    <?php endforeach; ?>
    <li><span><?= e(m2L('عدد أيام رمضان', 'Days of Ramadan')) ?></span><strong><?= e((string) $dates['length']) ?></strong></li>
  </ul>
</section>
<section class="panel" id="season-edit">
  <h2><?= e(m2L('عدّل بعد رؤية الهلال', 'Change after the moon is sighted')) ?></h2>
  <p><?= e(m2L('اترك الخانة فارغة ليبقى حساب أم القرى. العيد وعرفة يُحسبان وحدهما من البداية وعدد الأيام.', 'Leave a box empty to keep the Umm al-Qura calculation. Eid and Arafah follow from the start and the number of days.')) ?></p>
  <form method="post" class="editor">
    <?php controls('save', $revision); ?>
    <input type="hidden" name="hijri_year" value="<?= e((string) $dates['year']) ?>">
    <label><?= e(m2L('أول يوم في رمضان', 'First day of Ramadan')) ?> <small><?= e(m2L('الحساب: ', 'Calculated: ') . seasonDatesDay($days['ramadan-start']['calculated'])) ?></small>
      <input type="date" name="ramadan_start" <?= $range('ramadan-start') ?> value="<?= e($own('ramadan-start')) ?>"></label>
    <label><?= e(m2L('رمضان كم يومًا؟', 'How many days has Ramadan?')) ?>
      <select name="ramadan_days">
        <option value=""><?= e(m2L('حسب الحساب: ', 'As calculated: ') . $dates['calculatedLength']) ?></option>
        <?php foreach ([29, 30] as $n): ?><option value="<?= $n ?>"<?= $dates['length'] === $n && $n !== $dates['calculatedLength'] ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?>
      </select></label>
    <label><?= e(m2L('أول يوم في ذي الحجة', 'First day of Dhu al-Hijjah')) ?> <small><?= e(m2L('الحساب: ', 'Calculated: ') . seasonDatesDay($days['dhul-hijjah-start']['calculated'])) ?></small>
      <input type="date" name="hajj_start" <?= $range('dhul-hijjah-start') ?> value="<?= e($own('dhul-hijjah-start')) ?>"></label>
    <label><?= e(m2L('التاريخ الهجري اليوم في التطبيق', 'Today’s Hijri date in the app')) ?>
      <select name="hijri_adjust">
        <option value="auto"><?= e(m2L('يتبع المواعيد أعلاه وحده', 'Follows the days above')) ?></option>
        <?php foreach ([-2, -1, 0, 1, 2] as $n): ?><option value="<?= $n ?>"<?= $n === $dates['adjust'] && $n !== 0 && $near === null ? ' selected' : '' ?>><?= e(seasonDatesHijri($today, $n)) ?></option><?php endforeach; ?>
      </select></label>
    <p class="hint"><?= e(m2L('المعروض الآن: ', 'Shown now: ') . seasonDatesHijri($today, $dates['adjust']) . m2L('. لو عدّلت الموعد قبل وقته بكثير، يبقى تاريخ اليوم كما هو، وتنبّهك الرئيسية قبل الشهر بيوم لتحفظ وتنشر.', '. If you set a day long before it comes, today’s date stays as it is and the home page reminds you the day before to save and publish.')) ?></p>
    <details>
      <summary><?= e(m2L('متى تظهر رحلة رمضان؟', 'When does the Ramadan journey show?')) ?></summary>
      <label><?= e(m2L('تظهر من (فارغ = أول رجب)', 'Shows from (empty: 1 Rajab)')) ?><input type="date" name="ramadan_show_from" value="<?= e($journey['show_from']) ?>"></label>
      <label><?= e(m2L('تختفي بعد (فارغ = أسبوع بعد العيد)', 'Hides after (empty: a week after Eid)')) ?><input type="date" name="ramadan_show_until" value="<?= e($journey['show_until']) ?>"></label>
    </details>
    <button class="primary"><?= e(m2L('حفظ في المسودة', 'Save to the draft')) ?></button>
  </form>
  <p class="hint"><?= e(m2L('يتبع هذه المواعيد: التاريخ الهجري، وشاشة رمضان والإمساكية، وتذكيرات الصيام، وقائمة المناسبات، وبداية رحلة رمضان. ألوان رمضان والعيد وزينتهما ما زالت تتبع الحساب في النسخ الموجودة على الهواتف الآن.', 'These follow: the Hijri date, the Ramadan screen and its timetable, fasting reminders, the list of occasions, and the start of the Ramadan journey. The Ramadan and Eid colours and decorations still follow the calculation in the versions now on phones.')) ?></p>
</section>
