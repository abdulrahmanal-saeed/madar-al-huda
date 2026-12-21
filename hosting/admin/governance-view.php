<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
?><?php if ($section === 'users'): ?>
  <section class="panel">
    <h2>إضافة مستخدم</h2>
    <p><strong>المحرر</strong> يعدّل المحتوى في المسودة فقط. <strong>المراجع الشرعي</strong> يراجع ويعتمد مسائل الفقه وينشر. <strong>المالك</strong> يدير كل شيء.</p>
    <form method="post" class="editor">
      <?php controls('user_add'); ?>
      <label>اسم المستخدم<input name="username" dir="ltr" required pattern="[a-z][a-z0-9._-]{2,31}" autocomplete="off"></label>
      <label>الدور<select name="role"><?php foreach (ROLES as $key => $name): ?><option value="<?= e($key) ?>" <?= $key === 'editor' ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select></label>
      <label>كلمة مرور مؤقتة (١٢ حرفًا على الأقل)<input type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password"></label>
      <button class="primary">إضافة</button>
    </form>
  </section>
  <section class="panel">
    <h2>المستخدمون</h2>
    <?php foreach ($db->query('SELECT * FROM users ORDER BY id') as $account): ?>
      <div class="row">
        <span>
          <strong dir="ltr"><?= e($account['username']) ?></strong> · <?= e(ROLES[$account['role']] ?? $account['role']) ?>
          <?= $account['totp_secret'] ? ' · <span class="badge">تحقق بخطوتين</span>' : '' ?>
          <?= $account['disabled'] ? ' · <span class="badge">موقوف</span>' : '' ?>
        </span>
        <?php if ((int) $account['id'] !== (int) $user['id']): ?>
          <span class="section-actions">
            <?php if (function_exists('m1Enabled') && m1Enabled() && !$account['disabled']):
                $restrictions = m1Identity($db, (int) $account['id'])['denied'] ?? []; ?>
              <form method="post" class="inline">
                <?php controls('m1_access'); ?>
                <input type="hidden" name="user" value="<?= e($account['id']) ?>">
                <select name="permission" aria-label="صلاحية الحساب">
                  <option value="">إلغاء الجلسات فقط</option>
                  <?php foreach (ACTION_ROLES as $permission => $roles):
                      if (!in_array($account['role'], $roles, true) || in_array($permission, ['logout','totp_enable'], true)) continue; ?>
                    <option value="<?= e($permission) ?>"><?= e($permission) ?><?= in_array($permission, $restrictions, true) ? ' (محظور)' : '' ?></option>
                  <?php endforeach; ?>
                </select>
                <button name="decision" value="deny">حظر وإلغاء الجلسات</button>
                <button name="decision" value="reset">العودة لصلاحيات الدور</button>
              </form>
            <?php endif; ?>
            <form method="post" class="inline"><?php controls('user_role'); ?>
              <input type="hidden" name="user" value="<?= e($account['id']) ?>">
              <select name="role" aria-label="الدور"><?php foreach (ROLES as $key => $name): ?><option value="<?= e($key) ?>" <?= $key === $account['role'] ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select>
              <button class="quiet">تغيير الدور</button>
            </form>
            <form method="post" class="inline"><?php controls('user_reset'); ?>
              <input type="hidden" name="user" value="<?= e($account['id']) ?>">
              <input type="password" name="password" minlength="12" maxlength="72" required placeholder="كلمة مرور مؤقتة" autocomplete="new-password" aria-label="كلمة مرور مؤقتة">
              <button class="quiet">إعادة تعيين</button>
            </form>
            <form method="post"><?php controls($account['disabled'] ? 'user_enable' : 'user_disable'); ?>
              <input type="hidden" name="user" value="<?= e($account['id']) ?>">
              <button class="quiet<?= $account['disabled'] ? '' : ' danger' ?>"><?= $account['disabled'] ? 'تفعيل' : 'إيقاف' ?></button>
            </form>
          </span>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </section>
<?php elseif ($section === 'audit'): ?>
  <?php if (function_exists('m1Enabled') && m1Enabled() && $user['role'] === 'owner'): ?>
    <section class="panel">
      <h2>توافق الكود المجهّز للاستضافة</h2>
      <p>هذه بيانات ملفات المشروع عند التجهيز. لا تصف إصدارًا مثبتًا أو منشورًا على المتجر.</p>
      <?php try { $inventory = m1Inventory(); } catch (Throwable) { $inventory = null; } ?>
      <?php if (!$inventory): ?><p class="alert error">تعذّر التحقق من سلامة الحزمة.</p>
      <?php else: ?>
        <p>مخطط المكتبة <?= e($inventory['library']) ?> · الأكاديمية <?= e($inventory['academy']) ?> · لا يوجد محرّر للتطبيق الأصلي</p>
        <?php foreach (['uthmani.txt','metadata.xml'] as $asset): ?>
          <p><bdi><?= e($asset) ?> · <?= e($inventory[$asset]) ?></bdi></p>
        <?php endforeach; ?>
      <?php endif; ?>
      <h2>مراجع الوسائط</h2>
      <p>هذه أعداد المراجع وليست ملفات فريدة. قد يستغرق فحص سجل النشر وقتًا. غياب مرجع لا يجيز حذف الملف.</p>
      <?php if (($_GET['dependencies'] ?? '') === '1'): ?>
        <?php try { $counts = m1DependencyCounts($db); } catch (Throwable) { $counts = null; } ?>
        <?php if ($counts === null): ?><p class="alert error">تعذّر إكمال الفحص. يبقى الحذف موقوفًا.</p>
        <?php else: ?>
          <p>المسودة <?= e($counts['draft']) ?> · المنشور <?= e($counts['published']) ?> · سجل النشر <?= e($counts['retained']) ?> · ملفات الدروس <?= e($counts['slots']) ?> · نسخ الأكاديمية <?= e($counts['variants']) ?></p>
        <?php endif; ?>
      <?php else: ?><a href="./?section=audit&amp;dependencies=1">فحص المراجع</a><?php endif; ?>
      <h2>سجل الأمان · آخر ٣٠٠ حدث</h2>
      <p>تعبّر attempt عن بدء المحاولة فقط. يربط معرّف التتبع أحداث الجلسة بسجل الدخول.</p>
      <?php foreach ($db->query('SELECT * FROM m1_log ORDER BY id DESC LIMIT 300') as $event): ?>
        <div class="row audit-row">
          <bdi><?= e($event['event']) ?> · #<?= e($event['actor']) ?></bdi>
          <small><bdi><?= e($event['trace']) ?> <?= e($event['reference']) ?></bdi></small>
          <small><?= e(publishedLabel((int) $event['at'])) ?></small>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>
  <section class="panel">
    <h2>سجل التعديلات</h2>
    <label>ابحث<input type="search" data-filter-list=".audit-row" placeholder="مستخدم أو إجراء أو قسم"></label>
    <?php $lines = $db->query('SELECT * FROM audit ORDER BY id DESC LIMIT 300')->fetchAll(); ?>
    <?php if ($lines === []): ?><p>لا توجد تعديلات مسجلة بعد.</p><?php endif; ?>
    <?php foreach ($lines as $line): ?>
      <div class="row audit-row">
        <span>
          <strong><?= e(AUDIT_ACTIONS[$line['action']] ?? $line['action']) ?></strong>
          · <?= e($sections[$line['section']] ?? $line['section']) ?>
          · <bdi dir="ltr"><?= e($line['user']) ?></bdi>
          <?php if ($line['detail'] !== ''): ?><br><small dir="ltr"><?= e($line['detail']) ?></small><?php endif; ?>
        </span>
        <small><?= e(publishedLabel((int) $line['at'])) ?></small>
      </div>
    <?php endforeach; ?>
  </section>
<?php endif; ?>
