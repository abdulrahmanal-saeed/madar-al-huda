<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

academyMigrate($db);
$tabs = ['overview' => 'نظرة عامة', 'curriculum' => 'شجرة المنهج', 'review' => 'المراجعة والنشر', 'bank' => 'بنك الأسئلة', 'center' => 'مركز المتابعة', 'import' => 'الاستيراد', 'media' => 'الوسائط', 'links' => 'الروابط'];
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'overview';
$aLink = static fn (array $query): string => './?' . http_build_query(['section' => 'academy'] + $query);
$canReview = in_array($user['role'], ACADEMY_REVIEW_ROLES_ALLOWED, true);
$isOwner = $user['role'] === 'owner';
$badge = static fn (string $status): string => '<span class="badge ' . ($status === 'published' ? 'published' : 'warn') . '">' . e(academyStatusLabel($status)) . '</span>';
$levelParam = is_string($_GET['level'] ?? null) && isset(ACADEMY_LEVELS[$_GET['level']]) ? $_GET['level'] : 'FND';
?>
<section class="panel">
  <h2>أكاديمية مدار الهدى للعلوم الشرعية</h2>
  <p>كل ما يُحفظ هنا مسودة. الاعتماد والنشر خطوات بشرية باسم مراجع مسؤول، وتشغيل الأكاديمية في التطبيق من «إعدادات التطبيق».</p>
  <nav class="row" aria-label="أقسام الأكاديمية">
    <?php foreach ($tabs as $key => $label): ?>
      <a class="button <?= $tab === $key ? 'primary' : 'quiet' ?>" href="<?= e($aLink(['tab' => $key])) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
</section>

<?php if ($tab === 'overview'): ?>
<?php
  $counts = academyCounts($db);
  $perLevel = [];
  foreach (ACADEMY_LEVELS as $code => $planned) {
      $have = $db->prepare("SELECT COUNT(*) AS n, SUM(status = 'published') AS p, SUM(status = 'approved') AS a FROM academy_items WHERE kind = 'lesson' AND level = ?");
      $have->execute([$code]);
      $perLevel[$code] = $have->fetch(PDO::FETCH_ASSOC) + ['planned' => $planned];
  }
  $missingMedia = (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE status = 'missing'")->fetchColumn();
  $unresolved = (int) $db->query("SELECT COUNT(*) FROM academy_relationships WHERE status = 'unresolved'")->fetchColumn();
  $waiting = (int) $db->query("SELECT COUNT(*) FROM academy_items WHERE status NOT IN ('approved','published')")->fetchColumn();
  $switch = (appSettings(json_decode(library($db)['draft'], true, 64, JSON_THROW_ON_ERROR))['academy'] ?? false) === true;
?>
<section class="panel">
  <h2>المستويات</h2>
  <?php foreach ($perLevel as $code => $row): ?>
    <div class="row"><span><strong><?= e($code) ?></strong></span>
      <span>دروس محفوظة <bdi><?= e((int) $row['n']) ?> / <?= e($row['planned']) ?></bdi> · معتمدة <bdi><?= e((int) $row['a']) ?></bdi> · منشورة <bdi><?= e((int) $row['p']) ?></bdi></span></div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>الحالة</h2>
  <div class="row"><span>بانتظار مراجعة بشرية</span><strong><?= e($waiting) ?></strong></div>
  <div class="row"><span>وسائط بلا ملف</span><strong><?= e($missingMedia) ?></strong></div>
  <div class="row"><span>روابط داخلية غير محسومة</span><strong><?= e($unresolved) ?></strong></div>
  <div class="row"><span>مفتاح الأكاديمية في التطبيق (مسودة المكتبة)</span><strong><?= $switch ? 'مفعّل' : 'مُطفأ' ?></strong></div>
  <h3>حسب النوع والحالة</h3>
  <?php if (!$counts): ?><p>لم يُستورد شيء بعد.</p><?php endif; ?>
  <?php foreach ($counts as $kind => $byStatus): ?>
    <div class="row"><span><?= e($kind) ?></span><span><?php foreach ($byStatus as $status => $n): ?><?= $badge($status) ?> <bdi><?= e($n) ?></bdi> <?php endforeach; ?></span></div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>آخر عمليات الاستيراد</h2>
  <?php $history = academyImportHistory($db, 10); if (!$history): ?><p>لا توجد عمليات بعد.</p><?php endif; ?>
  <?php foreach ($history as $batch): ?>
    <div class="row"><span><bdi><?= e($batch['id']) ?></bdi> · <?= e($batch['source']) ?></span>
      <span><?= e(date('Y-m-d H:i', (int) $batch['at'])) ?> · جديد <bdi><?= e($batch['created']) ?></bdi> · محدّث <bdi><?= e($batch['updated']) ?></bdi> · دون تغيير <bdi><?= e($batch['unchanged']) ?></bdi> · محجوز <bdi><?= e($batch['quarantined']) ?></bdi></span></div>
  <?php endforeach; ?>
</section>

<?php if ($isOwner): $grants = academyGrantList($db, 20); ?>
<section class="panel">
  <h2>تفويضات الاستيراد من Drive (المالك)</h2>
  <p>تفويض محدد يسمح لمفتاح MCP بالاستيراد كمسودات دون تأكيدك في كل مرة، داخل المجلدات والمستويات والأنواع والمدة التي تحددها فقط. لا يعتمد ولا ينشر ولا يحذف، ولا يكتب فوق تعديلات بشرية، ويُلغى فورًا.</p>
  <?php foreach ($grants as $g): ?>
    <div class="row"><span><strong><?= e($g['label']) ?></strong> <bdi><?= e($g['id']) ?></bdi> — <?= e(implode('/', $g['levels'])) ?> — <?= e(implode('/', $g['kinds'])) ?><?= !empty($g['allow_media']) ? ' — وسائط' : '' ?><?= !empty($g['allow_media_select']) ? ' — اختيار النسخة' : '' ?><?= !empty($g['allow_exams']) ? ' — امتحانات' : '' ?> — حتى <?= e(gmdate('Y-m-d', (int) $g['expires_at'])) ?> — استُخدم <?= e($g['uses']) ?></span>
      <span><span class="badge <?= $g['state'] === 'active' ? 'published' : 'warn' ?>"><?= e(['active' => 'ساري', 'expired' => 'منتهٍ', 'revoked' => 'ملغى'][$g['state']]) ?></span>
      <?php if ($g['state'] === 'active'): ?><form method="post" style="display:inline"><?php controls('academy_grant_revoke'); ?><input type="hidden" name="grant_id" value="<?= e($g['id']) ?>"><button class="quiet">إلغاء فوري</button></form><?php endif; ?></span></div>
  <?php endforeach; ?>
  <form method="post">
    <?php controls('academy_grant_create'); ?>
    <label>الاسم <input name="label" required minlength="3" maxlength="120"></label>
    <label>معرّفات مجلدات Drive (مفصولة بمسافة) <input name="folders" required></label>
    <fieldset><legend>المستويات</legend><?php foreach (ACADEMY_LEVELS as $code => $n): ?><label><input type="checkbox" name="level_<?= e($code) ?>" value="yes"> <?= e($code) ?></label> <?php endforeach; ?></fieldset>
    <fieldset><legend>أنواع المستندات</legend><?php foreach (ACADEMY_GRANT_KINDS as $kindName => $parts): ?><label><input type="checkbox" name="kind_<?= e($kindName) ?>" value="yes" checked> <?= e($kindName) ?></label> <?php endforeach; ?></fieldset>
    <label><input type="checkbox" name="allow_create" value="yes" checked> إنشاء مسودات جديدة</label>
    <label><input type="checkbox" name="allow_update" value="yes"> تحديث مسودات موجودة</label>
    <label><input type="checkbox" name="allow_media" value="yes"> تنزيل الوسائط والترجمات والصور من Drive</label>
    <label><input type="checkbox" name="allow_media_select" value="yes"> اختيار النسخة النشطة من الصوت أو الفيديو أو الترجمة</label>
    <label><input type="checkbox" name="allow_exams" value="yes"> استيراد نماذج الامتحانات كمسودات (المفاتيح تبقى على الخادم)</label>
    <p class="hint">لا يسمح أي تفويض بالاعتماد أو النشر أو تجاوز تعديلات شخص (force).</p>
    <label>رقم مفتاح MCP (اتركه فارغًا لأي مفتاح) <input name="key_id" inputmode="numeric" pattern="[0-9]*"></label>
    <label>أقصى عدد دروس في الاستيراد الواحد <input name="max_lessons" type="number" min="1" max="400" value="50"></label>
    <label>المدة بالأيام (حتى 30) <input name="days" type="number" min="1" max="30" value="7"></label>
    <button class="primary">إنشاء التفويض</button>
  </form>
</section>
<?php endif; ?>
<?php elseif ($tab === 'curriculum'): ?>
<?php $tree = academyCurriculum($db); ?>
<?php foreach (ACADEMY_LEVELS as $code => $planned): ?>
<section class="panel">
  <h2><?= e($code) ?> <small>(<?= e(array_sum(array_map('count', $tree[$code] ?? []))) ?> / <?= e($planned) ?>)</small></h2>
  <?php if (empty($tree[$code])): ?><p>لا دروس محفوظة لهذا المستوى بعد.</p><?php endif; ?>
  <?php foreach ($tree[$code] ?? [] as $track => $lessons): ?>
    <details>
      <summary><strong><?= e($code . '-' . $track) ?></strong> · <bdi><?= e(count($lessons)) ?></bdi> درس</summary>
      <?php foreach ($lessons as $lesson): $body = academyLatestBody($db, 'lesson', $lesson['id']); ?>
        <div class="row"><span><a href="<?= e($aLink(['tab' => 'review', 'kind' => 'lesson', 'id' => $lesson['id']])) ?>"><bdi><?= e($lesson['id']) ?></bdi></a> <?= e($body['title']['ar'] ?? '') ?></span>
          <span><?= $badge($lesson['status']) ?> نسخة <bdi><?= e($lesson['revision']) ?></bdi></span></div>
      <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
</section>
<?php endforeach; ?>

<?php elseif ($tab === 'review'): ?>
<?php
  $kind = is_string($_GET['kind'] ?? null) && in_array($_GET['kind'], ACADEMY_KINDS, true) ? $_GET['kind'] : '';
  $itemId = is_string($_GET['id'] ?? null) && strlen($_GET['id']) <= 64 ? $_GET['id'] : '';
  $item = $kind !== '' && $itemId !== '' ? academyItem($db, $kind, $itemId) : null;
?>
<?php if ($item !== null): $record = academyLatestBody($db, $kind, $itemId) ?? []; $required = academyRequiredRoles($db, $kind, $itemId); $current = academyCurrentReviews($db, $kind, $itemId); $blockers = academyBlockers($db, $kind, $itemId); ?>
<section class="panel">
  <h2><bdi><?= e($itemId) ?></bdi> <?= $badge($item['status']) ?></h2>
  <div class="row"><span>النوع</span><strong><?= e($kind) ?></strong></div>
  <div class="row"><span>النسخة الحالية</span><strong><bdi><?= e($item['revision']) ?></bdi> · <bdi><?= e(substr((string) $item['content_hash'], 0, 12)) ?></bdi></strong></div>
  <div class="row"><span>النسخة المنشورة</span><strong><?= $item['published_revision'] === null ? '—' : '<bdi>' . e($item['published_revision']) . '</bdi>' ?></strong></div>
  <?php if (isset($record['title']['ar']) || isset($record['prompt']['ar'])): ?><p lang="ar" dir="rtl"><?= e($record['title']['ar'] ?? $record['prompt']['ar']) ?></p><?php endif; ?>
  <details><summary>المحتوى المحفوظ (للقراءة)</summary><pre dir="ltr"><?= e(json_encode($record, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre></details>
  <h3>الأدوار المطلوبة لهذه النسخة</h3>
  <?php foreach ($required as $role): $r = $current[$role] ?? null; ?>
    <div class="row"><span><?= e(academyRoleLabel($role)) ?></span>
      <span><?php if ($r === null): ?>لم تُسجَّل<?php else: ?><span class="badge <?= $r['verdict'] === 'approve' ? 'published' : 'warn' ?>"><?= $r['verdict'] === 'approve' ? 'موافقة' : 'طلب تعديل' ?></span> <?= e($r['reviewer_name']) ?><?= $r['qualification'] !== '' ? ' — ' . e($r['qualification']) : '' ?><?php endif; ?></span></div>
  <?php endforeach; ?>
  <?php if ($blockers): ?><p>ما يمنع الاعتماد: <?= e(implode('، ', $blockers)) ?></p><?php endif; ?>
</section>
<?php if ($canReview): ?>
<section class="panel">
  <h2>تسجيل مراجعة</h2>
  <p>تُسجَّل المراجعة باسم الشخص المسؤول عن هذه النسخة بالذات. إن تغيّر المحتوى بعد قراءتك تُرفض المراجعة.</p>
  <form method="post">
    <?php controls('academy_review'); ?>
    <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>">
    <input type="hidden" name="revision" value="<?= e($item['revision']) ?>"><input type="hidden" name="hash" value="<?= e($item['content_hash']) ?>">
    <label>الدور <select name="role"><?php foreach ($required as $role): ?><option value="<?= e($role) ?>"><?= e(academyRoleLabel($role)) ?></option><?php endforeach; ?></select></label>
    <label>القرار <select name="verdict"><option value="approve">موافقة</option><option value="changes_requested">طلب تعديل</option></select></label>
    <label>اسم المراجع المسؤول <input name="reviewer_name" required minlength="3" maxlength="120"></label>
    <label>صفته أو مؤهله (إلزامي للمراجعة الشرعية واللغوية) <input name="qualification" maxlength="300"></label>
    <label>ملاحظة (إلزامية عند طلب التعديل) <textarea name="note" rows="3" maxlength="1000"></textarea></label>
    <button class="primary">تسجيل المراجعة</button>
  </form>
</section>
<?php endif; ?>
<?php if ($isOwner): ?>
<section class="panel">
  <h2>النشر والسحب (المالك)</h2>
  <?php if ($item['status'] === 'approved'): ?>
    <form method="post">
      <?php controls('academy_publish'); ?>
      <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>"><input type="hidden" name="revision" value="<?= e($item['revision']) ?>">
      <label><input type="checkbox" name="academy_confirm" value="yes"> أؤكد نشر هذه النسخة المعتمدة</label>
      <button class="primary">نشر</button>
    </form>
  <?php else: ?><p>النشر متاح للنسخة المعتمدة فقط.</p><?php endif; ?>
  <?php if ($item['published_revision'] !== null): ?>
    <form method="post">
      <?php controls('academy_withdraw'); ?>
      <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>">
      <label>سبب السحب <input name="reason" required minlength="3" maxlength="500"></label>
      <label><input type="checkbox" name="academy_confirm" value="yes"> أؤكد سحبه من النشر فورًا</label>
      <button class="danger">سحب من النشر</button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<section class="panel">
  <h2>السجل</h2>
  <?php foreach (array_slice($db->query('SELECT event, revision, actor, note, at FROM academy_events WHERE kind = ' . $db->quote($kind) . ' AND item_id = ' . $db->quote($itemId) . ' ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC), 0, 30) as $event): ?>
    <div class="row"><span><?= e($event['event']) ?> · نسخة <bdi><?= e($event['revision']) ?></bdi></span><span><?= e($event['actor']) ?> · <?= e(date('Y-m-d H:i', (int) $event['at'])) ?><?= $event['note'] !== '' ? ' · ' . e($event['note']) : '' ?></span></div>
  <?php endforeach; ?>
</section>
<?php else: ?>
<section class="panel">
  <h2>بانتظار المراجعة</h2>
  <?php $queue = academyReviewQueue($db, null, 100); if (!$queue): ?><p>لا شيء بانتظار المراجعة.</p><?php endif; ?>
  <?php foreach ($queue as $entry): ?>
    <div class="row"><span><a href="<?= e($aLink(['tab' => 'review', 'kind' => $entry['kind'], 'id' => $entry['id']])) ?>"><bdi><?= e($entry['id']) ?></bdi></a> <small><?= e($entry['kind']) ?></small></span>
      <span><?= e(implode('، ', $entry['blockers'])) ?></span></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php elseif ($tab === 'bank'): ?>
<?php $coverage = academyQuestionCoverage($db, $levelParam); ?>
<section class="panel">
  <h2>تغطية الأسئلة — <?= e($levelParam) ?></h2>
  <nav class="row"><?php foreach (array_keys(ACADEMY_LEVELS) as $code): ?><a class="button <?= $code === $levelParam ? 'primary' : 'quiet' ?>" href="<?= e($aLink(['tab' => 'bank', 'level' => $code])) ?>"><?= e($code) ?></a><?php endforeach; ?></nav>
  <?php if (!$coverage): ?><p>لا أسئلة محفوظة لهذا المستوى.</p><?php endif; ?>
  <?php foreach ($coverage as $lessonId => $row): ?>
    <div class="row"><span><bdi><?= e($lessonId) ?></bdi></span>
      <span>أسئلة <bdi><?= e($row['questions']) ?></bdi><?php foreach (ACADEMY_ELIGIBLE as $use): ?> · <?= e($use) ?> <bdi><?= e($row[$use] ?? 0) ?></bdi><?php endforeach; ?></span></div>
  <?php endforeach; ?>
</section>

<?php elseif ($tab === 'import'): ?>
<section class="panel">
  <h2>استيراد حزمة كمسودات</h2>
  <p>الصق حزمة <bdi>academy-package/1</bdi> الناتجة عن أداة الاستخراج. المعاينة لا تحفظ شيئًا. الحفظ يضيف مسودات فقط ولا يعتمد ولا ينشر.</p>
  <form method="post">
    <?php controls('academy_import_preview'); ?>
    <label>الحزمة (JSON) <textarea name="import_payload" rows="10" dir="ltr" required><?= e($academyPreview['payload'] ?? '') ?></textarea></label>
    <label><input type="checkbox" name="strict" value="1" <?= !empty($academyPreview['strict']) ? 'checked' : '' ?>> وضع صارم: ارفض الحزمة كلها إن وُجد سجل غير صالح</label>
    <button class="primary">معاينة</button>
  </form>
</section>
<?php if ($academyPreview !== null): $report = $academyPreview['report']; ?>
<section class="panel">
  <h2>نتيجة المعاينة</h2>
  <div class="row"><span>جديد</span><strong><?= e($report['created']) ?></strong></div>
  <div class="row"><span>محدّث (نسخة جديدة)</span><strong><?= e($report['updated']) ?></strong></div>
  <div class="row"><span>دون تغيير</span><strong><?= e($report['unchanged']) ?></strong></div>
  <div class="row"><span>محجوز (لن يُحفظ)</span><strong><?= e($report['quarantined']) ?></strong></div>
  <div class="row"><span>خانات وسائط · روابط</span><strong><?= e($report['media']) ?> · <?= e($report['relationships']) ?></strong></div>
  <?php foreach (array_filter($report['items'], static fn (array $i): bool => $i['outcome'] === 'quarantined') as $bad): ?>
    <div class="row"><span><bdi><?= e($bad['kind'] . ' ' . $bad['id']) ?></bdi></span><span><?= e($bad['detail']) ?></span></div>
  <?php endforeach; ?>
  <form method="post">
    <?php controls('academy_import_commit'); ?>
    <input type="hidden" name="token" value="<?= e($academyPreview['token']) ?>">
    <input type="hidden" name="strict" value="<?= $academyPreview['strict'] ? '1' : '0' ?>">
    <textarea name="import_payload" hidden><?= e($academyPreview['payload']) ?></textarea>
    <button class="primary">حفظ كمسودات</button>
  </form>
</section>
<?php endif; ?>
<section class="panel">
  <h2>السجل</h2>
  <?php foreach (academyImportHistory($db, 30) as $batch): ?>
    <div class="row"><span><bdi><?= e($batch['id']) ?></bdi> · <?= e($batch['actor']) ?></span><span><?= e(date('Y-m-d H:i', (int) $batch['at'])) ?> · +<bdi><?= e($batch['created']) ?></bdi> ~<bdi><?= e($batch['updated']) ?></bdi> =<bdi><?= e($batch['unchanged']) ?></bdi> محجوز <bdi><?= e($batch['quarantined']) ?></bdi></span></div>
  <?php endforeach; ?>
</section>

<?php elseif ($tab === 'links'): ?>
<?php $links = academyRelationList($db, null, 200); ?>
<section class="panel">
  <h2>الروابط من الدروس</h2>
  <p>الرابط لا يظهر للمتعلّم إلا بعد أن تتحقق بنفسك من وجود هدفه في قسمه وتضعه «محلول»، ويظهر فقط مع درس منشور. آيات القرآن تُتحقق صيغتها تلقائيًا (سورة وآية موجودتان).</p>
  <?php foreach ($links as $link): ?>
    <form method="post" class="row">
      <?php controls('academy_relation_set'); ?><input type="hidden" name="id" value="<?= e($link['id']) ?>">
      <span><bdi><?= e($link['from_id']) ?></bdi> → <?= e($link['target_type']) ?> <bdi><?= e($link['target_ref']) ?></bdi> · <?= e($link['status']) ?></span>
      <select name="status"><?php foreach (ACADEMY_RELATION_STATUSES as $st): ?><option value="<?= e($st) ?>" <?= $st === $link['status'] ? 'selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?></select>
      <input name="note" maxlength="300" value="<?= e($link['note']) ?>" placeholder="ملاحظة">
      <button>حفظ</button>
    </form>
  <?php endforeach; ?>
  <?php if (!$links): ?><p>لا روابط مسجَّلة.</p><?php endif; ?>
</section>

<?php elseif ($tab === 'center'): ?>
<?php
  $drive = academyDriveSetupStatus();
  $inventory = academyDriveSummary($db);
  $jobs = academyJobList($db, 10);
  $report = academyReadinessReport($db);
  $mediaStatus = academyMediaStatus($db, null, null, 1, 0);
?>
<section class="panel">
  <h2>مركز المتابعة</h2>
  <p>نظرة واحدة على الاستيراد من Drive والمحتوى والوسائط. للقراءة فقط: لا يعتمد ولا ينشر شيئًا. «مكتمل» تعني أن المكونات كلها موجودة كمسودات، لا أنها صحيحة أو مراجَعة.</p>
</section>
<section class="panel">
  <h2>الاتصال بـ Google Drive</h2>
  <?php if ($drive['configured']): ?>
    <div class="row"><span>الحالة</span><strong>موصول (قراءة فقط)</strong></div>
    <div class="row"><span>شارك المجلد مع</span><bdi><?= e($drive['shareWith']) ?></bdi></div>
    <?php if ($drive['warning'] !== ''): ?><p><?= e($drive['warning']) ?></p><?php endif; ?>
  <?php else: ?>
    <div class="row"><span>الحالة</span><strong>غير موصول</strong></div><p><?= e($drive['reason']) ?></p>
  <?php endif; ?>
  <h3>المستندات التي وُجدت</h3>
  <?php if (!$inventory): ?><p>لم يُفحص أي مجلد بعد.</p><?php endif; ?>
  <?php foreach ($inventory as $part => $byState): ?>
    <div class="row"><span><?= e($part) ?></span><span><?php foreach ($byState as $state => $n): ?><?= e($state) ?> <bdi><?= e($n) ?></bdi> · <?php endforeach; ?></span></div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>آخر المهام</h2>
  <?php if (!$jobs): ?><p>لا مهام بعد.</p><?php endif; ?>
  <?php foreach ($jobs as $job): ?>
    <div class="row"><span><bdi><?= e($job['id']) ?></bdi> · <?= e($job['kind']) ?> · <?= e($job['status']) ?></span>
      <span><?php foreach ($job['counts'] as $k => $n): ?><?= e((string) $k) ?> <bdi><?= e((int) $n) ?></bdi> · <?php endforeach; ?><?= $job['error'] !== '' ? ' ⚠ ' . e($job['error']) : '' ?></span></div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>الجاهزية</h2>
  <?php foreach ($report['levels'] as $code => $row): ?>
    <div class="row"><span><strong><?= e($code) ?></strong></span>
      <span>مخطط <bdi><?= e($row['planned']) ?></bdi> · مستورد <bdi><?= e($row['imported']) ?></bdi> · مكتمل المكونات <bdi><?= e($row['complete']) ?></bdi> · معتمد <bdi><?= e($row['approved']) ?></bdi> · منشور <bdi><?= e($row['published']) ?></bdi></span></div>
  <?php endforeach; ?>
  <h3>مكونات ناقصة (عدد الدروس)</h3>
  <?php foreach ($report['missingComponents'] as $component => $n): ?>
    <div class="row"><span><?= e($component) ?></span><strong><?= e($n) ?></strong></div>
  <?php endforeach; ?>
  <div class="row"><span>مشكلات ترابط</span><strong><?= e($report['referentialProblems']) ?></strong></div>
  <div class="row"><span>روابط تنتظر حسم إنسان</span><strong><?= e($report['unresolvedLinks']) ?></strong></div>
  <div class="row"><span>دروس بانتظار المراجعة البشرية</span><strong><?= e($report['humanReview']['lessonsAwaitingReview']) ?></strong></div>
  <h3>الخطوات التالية</h3>
  <ul><?php foreach ($report['nextSteps'] as $step): ?><li><?= e($step) ?></li><?php endforeach; ?></ul>
  <p><?= e($report['disclaimer']) ?></p>
</section>
<section class="panel">
  <h2>الوسائط</h2>
  <?php foreach ($mediaStatus['counts'] as $row): ?><div class="row"><span><?= e($row['type']) ?> · <?= e($row['status']) ?></span><strong><?= e($row['c']) ?></strong></div><?php endforeach; ?>
  <div class="row"><span>ملفات جاهزة بلا مدة مسجلة</span><strong><?= e($mediaStatus['readyWithoutDuration']) ?></strong></div>
  <div class="row"><span>ملفات غير مطابقة بانتظار قرارك</span><strong><?= e($mediaStatus['unmatched']) ?></strong></div>
</section>
<?php elseif ($tab === 'media'): ?>
<?php $statuses = $db->query('SELECT status, COUNT(*) AS n FROM academy_media GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);
  $missing = $db->query("SELECT id, lesson_id, language, type FROM academy_media WHERE status = 'missing' ORDER BY lesson_id, language, type LIMIT 200")->fetchAll(PDO::FETCH_ASSOC); ?>
<section class="panel">
  <h2>الوسائط</h2>
  <p>الوسائط تُخزَّن على استضافة Hostinger وليس داخل التطبيق أو GitHub، وتُربط بالخانة باسم الملف فقط (مثل <bdi>FND-AQD-01-AR.mp3</bdi>). ضع الملفات في مجلد التجهيز الخاص ثم عاين الربط.</p>
  <?php foreach ($statuses as $row): ?><div class="row"><span><?= e($row['status']) ?></span><strong><?= e($row['n']) ?></strong></div><?php endforeach; ?>
  <?php if (!$statuses): ?><p>لا خانات وسائط مسجَّلة.</p><?php endif; ?>
</section>
<?php $storage = academyMediaStorageReport($db); $unmatched = academyMediaUnmatched($db, 100); ?>
<section class="panel">
  <h2>استيراد من مجلد التجهيز</h2>
  <div class="row"><span>المساحة الحرة</span><strong><bdi><?= e(number_format($storage['freeBytes'] / 1048576, 0)) ?></bdi> MB</strong></div>
  <div class="row"><span>ملفات الأكاديمية على القرص</span><strong><bdi><?= e(number_format($storage['bytes'] / 1048576, 0)) ?></bdi> MB · غير مرتبطة <bdi><?= e(count($storage['orphans'])) ?></bdi></strong></div>
  <form method="post">
    <?php controls('academy_media_scan'); ?>
    <label><input type="checkbox" name="academy_confirm" value="yes"> احفظ الربط (بدون العلامة تكون معاينة فقط)</label>
    <button class="primary">ربط الملفات</button>
  </form>
</section>
<section class="panel">
  <h2>ملفات غير مطابقة</h2>
  <?php foreach ($unmatched as $row): ?>
    <form method="post" class="row">
      <?php controls('academy_media_dismiss'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>">
      <span><bdi><?= e($row['name']) ?></bdi> · <?= e($row['reason']) ?></span><button>إغلاق</button>
    </form>
  <?php endforeach; ?>
  <?php if (!$unmatched): ?><p>لا ملفات تنتظر المطابقة.</p><?php endif; ?>
</section>
<section class="panel">
  <h2>خانات بلا ملف (أول 200)</h2>
  <?php foreach ($missing as $row): ?><div class="row"><span><bdi><?= e($row['id']) ?></bdi></span><span><?= e($row['language']) ?> · <?= e($row['type']) ?></span></div><?php endforeach; ?>
</section>
<?php endif; ?>
