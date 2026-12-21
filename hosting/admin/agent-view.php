<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
agentTables($db);
$newUrl = $_SESSION['agent_url'] ?? null;
unset($_SESSION['agent_url']);
$pending = $db->query("SELECT * FROM publish_requests WHERE status = 'pending' ORDER BY id DESC LIMIT 1")->fetch();
$keys = $db->query('SELECT * FROM agent_keys ORDER BY id DESC')->fetchAll();
$activity = $db->query('SELECT l.*, k.label FROM agent_log l LEFT JOIN agent_keys k ON k.id = l.key_id ORDER BY l.id DESC LIMIT 40')->fetchAll();
?>
<?php if ($pending): ?>
  <section class="panel">
    <h2>طلب نشر من ChatGPT</h2>
    <p><bdi><?= e($pending['label']) ?></bdi> · <?= e(publishedLabel((int) $pending['at'])) ?></p>
    <?php if ($pending['note'] !== ''): ?><p class="alert"><?= nl2br(e($pending['note'])) ?></p><?php endif; ?>
    <?php if ((int) $pending['revision'] !== $revision): ?>
      <p class="alert warn">تغيّرت المسودة بعد إرسال الطلب. راجع التغييرات أدناه، فهي ما سيُنشر.</p>
    <?php endif; ?>
    <?php $changes = libraryDiff($publishedPayload,$publishableDraft); ?>
    <h3>ما سيتغيّر في التطبيق (<?= e(arabicDigits((string) count($changes))) ?>)</h3>
    <?php require __DIR__ . '/diff-view.php'; ?>
    <div class="row">
      <?php if (m1Enabled()): ?>
        <a href="<?= e(route('daily')) ?>">فتح النسخة الحالية في المكتبة لمراجعتها</a>
      <?php else: ?>
      <form method="post"><?php controls('agent_publish_approve'); ?>
        <input type="hidden" name="request" value="<?= e($pending['id']) ?>">
        <button class="primary">موافقة ونشر للتطبيق</button>
      </form>
      <?php endif; ?>
      <form method="post"><?php controls('agent_publish_reject'); ?>
        <input type="hidden" name="request" value="<?= e($pending['id']) ?>">
        <button class="quiet danger">رفض</button>
      </form>
    </div>
  </section>
<?php endif; ?>
<section class="panel">
  <h2>ربط ChatGPT أو Claude بلوحة الإدارة</h2>
  <?php if (m1Enabled()): ?>
    <p>الاتصال الحالي للمسودات والقراءة حسب الصلاحيات. لا يمكن للموصل اعتماد نسخة أو نشرها أو استخراج مفاتيح. إدارة الأسرار خارج اللوحة.</p>
  <?php else: ?>
  <p>يستطيع ChatGPT أو Claude من خلال هذا الرابط قراءة المحتوى وإضافته وتعديله وحذفه في المسودة، ثم النشر بالطريقة المختارة أدناه. ولا يصل إلى المستخدمين أو كلمات المرور أو الإصدارات.</p>
  <form method="post" class="editor">
    <?php controls('agent_publish_mode'); ?>
    <fieldset>
      <legend>النشر من ChatGPT</legend>
      <label class="check"><input type="radio" name="mode" value="chat" <?= agentPublishMode($db) === 'chat' ? 'checked' : '' ?>> ينشر بعد أن يسألك في المحادثة كل مرة (اترك أداة <bdi>publish</bdi> على <bdi>Always ask</bdi> في ChatGPT)</label>
      <label class="check"><input type="radio" name="mode" value="dashboard" <?= agentPublishMode($db) === 'dashboard' ? 'checked' : '' ?>> يرسل طلب نشر فقط، وتوافق أنت من هذه الصفحة</label>
    </fieldset>
    <button class="quiet">حفظ</button>
  </form>
  <?php if (is_string($newUrl)): ?>
    <div class="alert">
      <p><strong>انسخ هذا الرابط الآن، فلن يظهر مرة أخرى:</strong></p>
      <p dir="ltr"><code class="secret-url"><?= e($newUrl) ?></code></p>
    </div>
  <?php endif; ?>
  <form method="post" class="inline">
    <?php controls('agent_key_create'); ?>
    <label>اسم الرابط<input name="label" maxlength="60" placeholder="ChatGPT" value="ChatGPT"></label>
    <label>الطلبات في الساعة <input name="rate" type="number" min="<?= AGENT_RATE_MIN ?>" max="<?= AGENT_RATE_MAX ?>" value="<?= AGENT_SUGGESTED_RATE ?>" dir="ltr"></label>
    <label>طلبات متزامنة <input name="concurrent" type="number" min="1" max="<?= AGENT_CONCURRENCY_MAX ?>" value="<?= AGENT_DEFAULT_CONCURRENCY ?>" dir="ltr"></label>
    <label><input type="checkbox" name="large" value="1" checked> السماح بطلبات كبيرة (حتى 4 ميغابايت) لاستيراد الأحاديث</label>
    <label>الصلاحية
      <select name="scope" dir="rtl">
        <option value="draft_write" selected>قراءة وكتابة مسودات</option>
        <option value="read_only">قراءة فقط</option>
      </select>
    </label>
    <button class="primary">إنشاء رابط جديد</button>
  </form>
  <details>
    <summary>طريقة الإضافة في ChatGPT</summary>
    <ol class="help-steps">
      <li>في ChatGPT: <strong>Settings → Apps &amp; Connectors → Advanced settings</strong> وفعّل <strong>Developer mode</strong>.</li>
      <li>اضغط <strong>Create</strong> (أو Add custom connector)، واكتب الاسم «مدار الهدى»، والصق الرابط في <strong>MCP Server URL</strong>.</li>
      <li>في <strong>Authentication</strong> اختر <strong>No authentication</strong>، ثم وافق وأنشئ.</li>
      <li>في أي محادثة: اضغط <strong>+</strong> واختر «مدار الهدى» لتفعيله فيها، ثم اطلب مثلًا: «ضيف ذكر جديد لأذكار الصباح».</li>
      <li>أول مرة يطلب النشر، يسألك ChatGPT عن الإذن: اختر <strong>Always ask</strong> (اسأل دائمًا) وليس «Always allow»، فيسألك قبل كل نشر.</li>
    </ol>
    <p class="hint">الرابط هو كلمة السر: لا تشاركه. إن شككت أنه تسرّب، ألغِه من القائمة أدناه وأنشئ غيره.</p>
  </details>
  <details>
    <summary>طريقة الإضافة في Claude</summary>
    <p>الرابط نفسه يعمل مع Claude. يُفضّل إنشاء رابط منفصل باسم «Claude» حتى يظهر نشاطه وحده ويمكن إلغاؤه وحده.</p>
    <ol class="help-steps">
      <li>في Claude (الموقع أو تطبيق الكمبيوتر): <strong>Settings → Connectors → Add custom connector</strong>.</li>
      <li>اكتب الاسم «مدار الهدى»، والصق الرابط في <strong>Remote MCP server URL</strong>، واترك إعدادات OAuth فارغة، ثم <strong>Add</strong>.</li>
      <li>في أي محادثة: من زر الأدوات فعّل «مدار الهدى»، ثم اطلب مثلًا: «اكتب نص الحلقة الأولى من قصة آدم».</li>
      <li>عند أول استخدام لكل أداة يسألك Claude عن الإذن: اختر السماح مرة واحدة لأدوات الكتابة والنشر، حتى يسألك في كل مرة.</li>
      <li>في Claude Code: <bdi dir="ltr">claude mcp add --transport http madar &lt;الرابط&gt;</bdi></li>
    </ol>
  </details>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>الروابط</h2>
  <?php if ($keys === []): ?><p>لا توجد روابط بعد.</p><?php endif; ?>
  <?php foreach ($keys as $key): ?>
    <div class="row">
      <span>
        <strong><?= e($key['label']) ?></strong>
        <?= $key['revoked_at'] ? ' · <span class="badge muted">ملغي</span>' : '' ?>
        <br><small>أُنشئ <?= e(publishedLabel((int) $key['created_at'])) ?> · استُخدم <?= e(arabicDigits((string) $key['use_count'])) ?> مرة<?= $key['last_used_at'] ? ' · آخر مرة ' . e(publishedLabel((int) $key['last_used_at'])) : '' ?></small>
      </span>
      <?php if (!$key['revoked_at']): ?>
        <?php $limits = agentKeyLimits($key); $usage = agentRateStatus($db, $key); ?>
        <div class="agent-usage">
          <small dir="rtl">الاستهلاك في آخر ساعة: <strong><?= e(arabicDigits((string) $usage['used'])) ?></strong> من <?= e(arabicDigits((string) $usage['limit'])) ?>
            · المتبقي <strong><?= e(arabicDigits((string) $usage['remaining'])) ?></strong>
            · <?= $usage['remaining'] > 0 ? 'الطلب التالي متاح الآن' : 'الطلب التالي متاح ' . e(publishedLabel($usage['resetAt'])) ?>
            · أكبر طلب <?= e(agentBytesLabel($limits['bytes'])) ?> · متزامن <?= e(arabicDigits((string) $limits['concurrent'])) ?>
            · <?= $limits['scope'] === 'read_only' ? 'قراءة فقط' : 'كتابة مسودات' ?></small>
          <form method="post" class="inline"><?php controls('agent_key_limits'); ?>
            <input type="hidden" name="key" value="<?= e($key['id']) ?>">
            <label>في الساعة <input name="rate" type="number" min="<?= AGENT_RATE_MIN ?>" max="<?= AGENT_RATE_MAX ?>" value="<?= e($limits['rate']) ?>" dir="ltr"></label>
            <label>متزامن <input name="concurrent" type="number" min="1" max="<?= AGENT_CONCURRENCY_MAX ?>" value="<?= e($limits['concurrent']) ?>" dir="ltr"></label>
            <label><input type="checkbox" name="large" value="1" <?= $limits['large'] ? 'checked' : '' ?>> طلبات كبيرة (حتى 4 ميغابايت)</label>
            <label>الصلاحية <select name="scope" dir="rtl">
              <option value="draft_write" <?= $limits['scope'] === 'draft_write' ? 'selected' : '' ?>>قراءة وكتابة مسودات</option>
              <option value="read_only" <?= $limits['scope'] === 'read_only' ? 'selected' : '' ?>>قراءة فقط</option>
            </select></label>
            <button class="quiet">حفظ الحدود</button>
          </form>
        </div>
        <form method="post"><?php controls('agent_key_revoke'); ?>
          <input type="hidden" name="key" value="<?= e($key['id']) ?>">
          <button class="quiet danger">إلغاء</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>آخر ما فعله ChatGPT</h2>
  <?php if ($activity === []): ?><p>لا يوجد نشاط بعد.</p><?php endif; ?>
  <?php foreach ($activity as $line): ?>
    <div class="row">
      <span><?= $line['ok'] ? '' : '<span class="badge warn">خطأ</span> ' ?><bdi dir="ltr"><?= e($line['tool']) ?></bdi> <small dir="ltr"><?= e($line['detail']) ?></small></span>
      <small><?= e(publishedLabel((int) $line['at'])) ?></small>
    </div>
  <?php endforeach; ?>
</section>
