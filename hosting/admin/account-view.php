<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
?><section class="panel">
  <h2>تغيير كلمة المرور</h2>
  <form method="post" class="editor">
    <?php controls('password_change'); ?>
    <label>كلمة المرور الحالية<input type="password" name="current_password" required autocomplete="current-password"></label>
    <label>كلمة المرور الجديدة (١٢ حرفًا على الأقل)<input type="password" name="new_password" required minlength="12" maxlength="72" autocomplete="new-password"></label>
    <label>تأكيد كلمة المرور الجديدة<input type="password" name="confirm_password" required minlength="12" maxlength="72" autocomplete="new-password"></label>
    <button class="primary">تغيير كلمة المرور</button>
  </form>
</section>
