<?php
declare(strict_types=1);
/** @var array $cloudOverview */
/** @var array $cloudJobs */
/** @var array $cloudManifests */
$ov = $cloudOverview;
$fmtBytes = function(int $b): string {
    if ($b >= 1073741824) return number_format($b/1073741824, 2) . ' GB';
    if ($b >= 1048576) return number_format($b/1048576, 1) . ' MB';
    if ($b >= 1024) return number_format($b/1024, 1) . ' KB';
    return $b . ' B';
};
$e = function($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$quota = max(1, (int)($ov['quota_bytes'] ?? (50*1024*1024*1024)));
$usedLocal = (int)($ov['paths']['.madar-admin']['bytes'] ?? 0);
$pct = min(100, round($usedLocal / $quota * 100, 1));
$level = $pct >= 95 ? 'خطر حرج' : ($pct >= 90 ? 'حرج' : ($pct >= 80 ? 'تحذير' : ($pct >= 70 ? 'انتباه' : 'طبيعي')));
?>
<section class="panel">
  <h2>إدارة التخزين والنسخ الاحتياطية</h2>
  <p class="muted">يرفع النظام نسخًا مشفّرة إلى حساب Google Drive الشخصي (OAuth منفصل عن Service Account القديم). لا يتم حذف أي ملف محلي تلقائيًا.</p>
  <div class="grid cards" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
    <div class="card"><strong>الحالة</strong><div><?= $ov['connected'] ? '✅ متصل' : '⚠️ غير متصل' ?></div><div class="muted"><?= $e($ov['account_email'] ?: '?') ?></div></div>
    <div class="card"><strong>الاستخدام المحلي (تقديري)</strong><div><?= $e($fmtBytes($usedLocal)) ?> / <?= $e($fmtBytes($quota)) ?> (<?= $e($pct) ?>%)</div><div class="muted">المستوى: <?= $e($level) ?></div></div>
    <div class="card"><strong>النسخ المُتحقق منها سحابيًا</strong><div><?= $e((int)($ov['manifests']['verified'] ?? 0)) ?></div><div class="muted"><?= $e($fmtBytes((int)$ov['verified_bytes'])) ?></div></div>
    <div class="card"><strong>مهام معلقة/فاشلة</strong><div>queued: <?= $e((int)($ov['jobs']['queued'] ?? 0)) ?> ? retry: <?= $e((int)($ov['jobs']['retry'] ?? 0)) ?> ? failed: <?= $e((int)($ov['jobs']['failed'] ?? 0)) ?></div></div>
  </div>
</section>

<section class="panel">
  <h3>إعدادات الاتصال (Google Drive الشخصي)</h3>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= $e($_SESSION['csrf']) ?>">
    <label>Client ID <input type="text" name="client_id" value="<?= $e((string)($cloudConfig['client_id'] ?? '')) ?>" class="input" autocomplete="off" dir="ltr" spellcheck="false" placeholder="123456789012-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx.apps.googleusercontent.com"></label>
    <label>Client Secret <input type="password" name="client_secret" placeholder="<?= !empty($cloudConfig['client_secret']) ? 'محفوظ (اتركه فارغًا للإبقاء)' : '' ?>" class="input" autocomplete="new-password" dir="ltr" spellcheck="false"></label>
    <label>Redirect URI <input type="text" name="redirect_uri" value="<?= $e((string)($cloudConfig['redirect_uri'] ?? 'https://quran.abdulrahmanalsaeed.com/admin/?cloud_oauth=callback')) ?>" class="input" dir="ltr" spellcheck="false"></label>
    <label>حصة التخزين (GB) <input type="number" step="1" min="1" name="quota_gb" value="<?= $e((string)round($quota/1073741824)) ?>" class="input"></label>
    <label>اسم مجلد Drive الجذر <input type="text" name="folder_root" value="<?= $e((string)($ov['folder_root'] ?? 'Madar Al Huda Cloud Storage')) ?>" class="input"></label>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:4px;">
      <button class="button" type="submit" name="action" value="cloud_save_config">حفظ الإعدادات</button>
      <button class="button primary" type="submit" name="action" value="cloud_connect">حفظ وربط Google Drive</button>
    </div>
  </form>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;align-items:center;">
    <form method="post"><?php controls('cloud_test'); ?><button class="button" type="submit">اختبار الاتصال</button></form>
    <form method="post"><?php controls('cloud_disconnect'); ?><button class="button danger" type="submit" data-confirm="فصل الحساب؟ لن تُحذف النسخ الموجودة على Drive.">فصل الحساب</button></form>
    <?php if (!$ov['configured']): ?><span class="muted">أدخل Client ID و Client Secret ثم اضغط «حفظ وربط Google Drive».</span><?php endif; ?>
  </div>
  <p class="muted" style="margin-top:8px;">Redirect URI المطلوب في Google Cloud: <code dir="ltr"><?= $e((string)($cloudConfig['redirect_uri'] ?? 'https://quran.abdulrahmanalsaeed.com/admin/?cloud_oauth=callback')) ?></code></p>
  <p class="muted" style="margin-top:8px;">بصمة مفتاح التشفير: <code><?= $e($ov['fingerprint'] ?: 'لم يُنشأ بعد') ?></code> ? نسخة استعادة بعبارة مرور: <?= $ov['has_wrap'] ? '✅ محفوظة' : '⚠️ غير محفوظة' ?></p>
  <form method="post" style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;align-items:end;">
    <?php controls('cloud_set_wrap'); ?>
    <label>عبارة مرور استعادة المفتاح (احفظها خارج السيرفر)<input type="password" name="recovery_passphrase" class="input" minlength="12" autocomplete="new-password"></label>
    <button class="button" type="submit">حفظ غلاف الاستعادة</button>
  </form>
</section>

<section class="panel">
  <h3>العمليات</h3>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <form method="post"><?php controls('cloud_backup_now'); ?><button class="button primary" type="submit">نسخ احتياطي الآن (DB)</button></form>
    <form method="post"><?php controls('cloud_run_worker'); ?><button class="button" type="submit">تشغيل عامل الرفع (مهمة واحدة)</button></form>
    <form method="post"><?php controls('cloud_scan_existing'); ?><button class="button" type="submit" data-confirm="سيُضاف حتى 50 ملفًا قديمًا إلى طابور الرفع بدون حذف أي ملف محلي. متابعة؟">فحص وترحيل النسخ القديمة (دفعة)</button></form>
  </div>
  <p class="muted">الترحيل يرفع إلى Drive ثم يتحقق SHA-256 قبل وضع الحالة «verified». لا يوجد حذف تلقائي. التنفيذ الكامل للترحيل يتم عبر عامل الخلفية (cron/CLI) على دفعات.</p>
  <p class="muted">تشغيل العامل على Hostinger (cron كل 5 دقائق؛ يكتشف الملفات المكتملة ويفحص الطابور ويجدول قاعدة البيانات كل 6 ساعات): <code><?= $e('php '. __DIR__ . '/cloud-worker.php 10 180 --schedule --migrate') ?></code></p>
</section>

<section class="panel">
  <h3>تفاصيل المساحة المحلية</h3>
  <div class="table-wrap"><table class="table"><thead><tr><th>المسار</th><th>موجود</th><th>الملفات</th><th>الحجم</th></tr></thead><tbody>
  <?php foreach (($ov['paths'] ?? []) as $label => $pp): ?>
    <tr><td><?= $e($label) ?></td><td><?= $pp['exists']?'نعم':'لا' ?></td><td><?= $e((int)$pp['files']) ?></td><td><?= $e($fmtBytes((int)$pp['bytes'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</section>

<section class="panel">
  <h3>تنظيف مساحة السيرفر — نسخ النشر القديمة</h3>
  <p class="muted">تحتفظ السياسة بآخر ثلاث نسخ من كل نوع وبكل نسخة حديثة (24 ساعة). لا تُحذف النسخ السحابية أو نسخ الأكاديمية أو أرشيف الحلقات أو الوسائط. المعاينة لا تحذف شيئًا. قبل التنفيذ يُعاد تنزيل وفك تشفير وفحص جميع ملفات النسخة، ثم يُحفظ سجل استعادة محلي. أي ملف غير متحقق منه يمنع تنظيف النسخة بالكامل.</p>
  <div class="table-wrap"><table class="table"><thead><tr><th>النسخة</th><th>الحالة</th><th>المساحة المرشحة</th><th>الإجراء</th></tr></thead><tbody>
  <?php foreach (($ov['cleanup'] ?? []) as $candidate): ?>
    <tr><td><code><?= $e($candidate['name']) ?></code></td><td><?= $candidate['eligible'] ? 'جاهزة لإعادة التحقق' : $e($candidate['reason']) ?></td>
    <td><?= $candidate['eligible'] ? $e($fmtBytes($candidate['bytes'])) : '—' ?></td>
    <td><?php if ($candidate['eligible']): ?>
      <form method="post"><?php controls('cloud_cleanup_deploy'); ?>
        <input type="hidden" name="cleanup_group" value="<?= $e($candidate['name']) ?>">
        <input type="hidden" name="cleanup_digest" value="<?= $e($candidate['digest']) ?>">
        <label><input type="checkbox" name="confirm_cleanup" value="yes" required> أوافق على إزالة النسخة المحلية بعد التحقق</label>
        <button class="button danger" type="submit" data-confirm="سيعاد التحقق من كل الملفات السحابية، ثم تزال هذه النسخة المحلية فقط. متابعة؟">جدولة التنظيف</button>
      </form>
    <?php else: ?>محفوظة محليًا<?php endif; ?></td></tr>
  <?php endforeach; if (empty($ov['cleanup'])): ?><tr><td colspan="4">لا توجد نسخ نشر محلية.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>

<section class="panel">
  <h3>أحدث المهام</h3>
  <div class="table-wrap"><table class="table"><thead><tr><th>ID</th><th>النوع</th><th>الحالة</th><th>محاولات</th><th>آخر خطأ</th><th>تحديث</th></tr></thead><tbody>
  <?php foreach ($cloudJobs as $j): ?>
    <tr><td><code><?= $e($j['id']) ?></code></td><td><?= $e($j['kind']) ?></td><td><?= $e($j['status']) ?></td><td><?= $e((int)$j['attempts']) ?>/<?= $e((int)$j['max_attempts']) ?></td><td style="max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= $e($j['last_error']) ?>"><?= $e($j['last_error']) ?></td><td><?= $e(date('Y-m-d H:i', (int)$j['updated_at'])) ?></td></tr>
  <?php endforeach; if (empty($cloudJobs)): ?><tr><td colspan="6" class="muted">لا توجد مهام بعد.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>

<section class="panel">
  <h3>أحدث العناصر (Manifest)</h3>
  <div class="table-wrap"><table class="table"><thead><tr><th>النوع</th><th>الملف</th><th>الحجم</th><th>SHA-256</th><th>الحالة</th><th>Drive ID</th><th>تاريخ</th></tr></thead><tbody>
  <?php foreach ($cloudManifests as $m): ?>
    <tr>
      <td><?= $e($m['kind']) ?></td>
      <td title="<?= $e($m['source_path']) ?>"><?= $e($m['source_name']) ?></td>
      <td><?= $e($fmtBytes((int)$m['size_plain'])) ?></td>
      <td><code title="<?= $e($m['sha256_plain']) ?>"><?= $e((string)$m['sha256_plain']) ?></code></td>
      <td><?= $e($m['status']) ?></td>
      <td><code><?= $e($m['drive_file_id'] ?: '?') ?></code></td>
      <td><?= $e(date('Y-m-d H:i', (int)$m['updated_at'])) ?></td>
    </tr>
  <?php endforeach; if (empty($cloudManifests)): ?><tr><td colspan="7" class="muted">لا يوجد Manifest بعد.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>
