<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

academyMigrate($db);
$tabs = ['overview' => 'نظرة عامة', 'curriculum' => 'شجرة المنهج', 'lessons' => 'الدروس والنشر', 'editor' => 'محرر الدروس', 'exams' => 'الامتحانات', 'bank' => 'بنك الأسئلة', 'center' => 'مركز المتابعة', 'drive' => 'الاستيراد من Drive', 'import' => 'الاستيراد', 'media' => 'الوسائط', 'links' => 'الروابط', 'storage' => 'إدارة التخزين'];
$requestedTab = ($_GET['tab'] ?? null) === 'review' ? 'lessons' : ($_GET['tab'] ?? null); // the old "review" links still open the lessons
$tab = is_string($requestedTab) && isset($tabs[$requestedTab]) ? $requestedTab : 'overview';
$driveLink = static fn (string $fileId): string => 'https://drive.google.com/file/d/' . rawurlencode($fileId) . '/view';
$aLink = static fn (array $query): string => './?' . http_build_query(['section' => 'academy'] + $query);
$isOwner = $user['role'] === 'owner';
$badge = static fn (string $status): string => '<span class="badge ' . ($status === 'published' ? 'published' : 'warn') . '">' . e(academyStatusLabel($status)) . '</span>';
$levelParam = is_string($_GET['level'] ?? null) && isset(ACADEMY_LEVELS[$_GET['level']]) ? $_GET['level'] : 'FND';
?>
<section class="panel">
  <h2>أكاديمية مدار الهدى للعلوم الشرعية</h2>
  <p>كل ما يُستورد يبقى مسودة حتى ينشره المالك مباشرة. يمكنك نشر درس واحد أو عدة دروس مع ملحقاتها. تشغيل الأكاديمية في التطبيق من «إعدادات التطبيق».</p>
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
      $have = $db->prepare("SELECT COUNT(*) AS n, SUM(published_revision IS NOT NULL) AS p FROM academy_items WHERE kind = 'lesson' AND level = ?");
      $have->execute([$code]);
      $perLevel[$code] = $have->fetch(PDO::FETCH_ASSOC) + ['planned' => $planned];
  }
  $missingMedia = (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE status = 'missing'")->fetchColumn();
  $unresolved = (int) $db->query("SELECT COUNT(*) FROM academy_relationships WHERE status = 'unresolved'")->fetchColumn();
  $waiting = (int) $db->query("SELECT COUNT(*) FROM academy_items WHERE status <> 'published'")->fetchColumn();
  $switch = (appSettings(json_decode(library($db)['draft'], true, 64, JSON_THROW_ON_ERROR))['academy'] ?? false) === true;
?>
<section class="panel">
  <h2>المستويات</h2>
  <?php foreach ($perLevel as $code => $row): ?>
    <div class="row"><span><strong><?= e($code) ?></strong></span>
      <span>دروس محفوظة <bdi><?= e((int) $row['n']) ?> / <?= e($row['planned']) ?></bdi> · منشورة <bdi><?= e((int) $row['p']) ?></bdi></span></div>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>الحالة</h2>
  <div class="row"><span>بانتظار النشر</span><strong><?= e($waiting) ?></strong></div>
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
  <p>تفويض محدد يسمح لمفتاح MCP بالاستيراد كمسودات دون تأكيدك في كل مرة، داخل المجلدات والمستويات والأنواع والمدة التي تحددها فقط. لا ينشر ولا يحذف، ولا يكتب فوق تعديلات بشرية، ويُلغى فورًا.</p>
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
    <p class="hint">لا يسمح أي تفويض بالنشر أو تجاوز تعديلات شخص (force).</p>
    <label>رقم مفتاح MCP (اتركه فارغًا لأي مفتاح) <input name="key_id" inputmode="numeric" pattern="[0-9]*"></label>
    <label>أقصى عدد دروس في الاستيراد الواحد <input name="max_lessons" type="number" min="1" max="400" value="50"></label>
    <label>المدة بالأيام (حتى 30) <input name="days" type="number" min="1" max="30" value="7"></label>
    <button class="primary">إنشاء التفويض</button>
  </form>
</section>
<?php endif; ?>
<?php elseif ($tab === 'editor'): ?>
<?php require __DIR__ . '/academy-admin-editor-view.php'; ?>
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
        <div class="row"><span><a href="<?= e($aLink(['tab' => 'lessons', 'kind' => 'lesson', 'id' => $lesson['id']])) ?>"><bdi><?= e($lesson['id']) ?></bdi></a> <?= e($body['title']['ar'] ?? '') ?></span>
          <span><?= $badge($lesson['status']) ?> نسخة <bdi><?= e($lesson['revision']) ?></bdi></span></div>
      <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
</section>
<?php endforeach; ?>

<?php elseif ($tab === 'lessons'): ?>
<?php
  $kind = is_string($_GET['kind'] ?? null) && in_array($_GET['kind'], ACADEMY_KINDS, true) ? $_GET['kind'] : '';
  $itemId = is_string($_GET['id'] ?? null) && strlen($_GET['id']) <= 64 ? $_GET['id'] : '';
  $item = $kind !== '' && $itemId !== '' ? academyItem($db, $kind, $itemId) : null;
?>
<?php if ($item !== null): $record = academyLatestBody($db, $kind, $itemId) ?? [];  ?>
<section class="panel">
  <h2><bdi><?= e($itemId) ?></bdi> <?= $badge($item['status']) ?></h2>
  <div class="row"><span>النوع</span><strong><?= e($kind) ?></strong></div>
  <div class="row"><span>النسخة الحالية</span><strong><bdi><?= e($item['revision']) ?></bdi> · <bdi><?= e(substr((string) $item['content_hash'], 0, 12)) ?></bdi></strong></div>
  <div class="row"><span>النسخة المنشورة</span><strong><?= $item['published_revision'] === null ? '—' : '<bdi>' . e($item['published_revision']) . '</bdi>' ?></strong></div>
  <?php if (isset($record['title']['ar']) || isset($record['prompt']['ar'])): ?><p lang="ar" dir="rtl"><?= e($record['title']['ar'] ?? $record['prompt']['ar']) ?></p><?php endif; ?>
  <details><summary>المحتوى المحفوظ (للقراءة)</summary><pre dir="ltr"><?= e(json_encode($record, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre></details>
</section>
<?php $technical = academyTechnicalProblems($db, $kind, $itemId); $warnings = academyContentWarnings($db, $kind, $itemId); ?>
<section class="panel">
  <h2>الحالة الفنية والملاحظات</h2>
  <?php if ($technical === []): ?><p>لا توجد أخطاء فنية تمنع العمل.</p>
  <?php else: ?><p><strong>أخطاء فنية تمنع النشر</strong> (يجب إصلاحها لأن السجل لا يعمل بدونها):</p><ul><?php foreach ($technical as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($warnings !== []): ?><p><strong>ملاحظات للمالك</strong> (لا تمنع النشر، والقرار لك):</p><ul><?php foreach ($warnings as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php foreach ((array) ($record['sourceDocuments'] ?? []) as $part => $src): if (!is_array($src) || !is_string($src['fileId'] ?? null)) continue; ?>
    <div class="row"><span>المصدر: <?= e(academyLabel(ACADEMY_PART_LABELS, (string) $part)) ?></span><a href="<?= e($driveLink($src['fileId'])) ?>" target="_blank" rel="noopener noreferrer">فتح في Drive</a></div>
  <?php endforeach; ?>
</section>
<?php if ($isOwner): ?>
<section class="panel">
  <h2>النشر والحالة (المالك)</h2>
  <?php
  $selection = '';
  $needsPublish = (int) ($item['published_revision'] ?? 0) !== (int) $item['revision'] || $item['status'] !== 'published';
  if ($kind === 'lesson') {
      try {
          $bundle = academyPublicationBundle($db, $itemId);
          foreach ($bundle as $part) if ($part['published'] !== $part['revision']) $needsPublish = true;
          $selection = $itemId . ':' . academyPublicationSnapshot($bundle);
      } catch (InvalidArgumentException $problem) { $selection = ''; }
  }
  ?>
  <?php if ($technical !== []): ?><p>النشر متوقف حتى تُصلح الأخطاء الفنية أعلاه.</p>
  <?php elseif ($kind === 'lesson' && $selection === ''): ?><p>يتعذر النشر: تحقق من ترابط أسئلة الاختبار.</p>
  <?php elseif ($needsPublish): ?>
    <form method="post">
      <?php controls('academy_publish'); ?>
      <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>"><input type="hidden" name="revision" value="<?= e($item['revision']) ?>">
      <?php if ($kind === 'lesson'): ?>
        <input type="hidden" name="selected_lessons[]" value="<?= e($selection) ?>">
      <?php endif; ?>
      <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد نشر النسخة الحالية<?= $kind === 'lesson' ? ' مع ملحقات الدرس' : '' ?></label>
      <button class="primary">نشر</button>
    </form>
  <?php else: ?><p>النسخة الحالية منشورة بالفعل.</p><?php endif; ?>
  <?php if ($item['status'] === 'published'): ?>
    <form method="post">
      <?php controls('academy_unpublish'); ?>
      <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>">
      <label>السبب (اختياري) <input name="reason" maxlength="500"></label>
      <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد إلغاء النشر وإرجاعه مسودة</label>
      <button class="quiet">إلغاء النشر</button>
    </form>
  <?php endif; ?>
  <?php if ($item['status'] === 'archived'): ?>
    <form method="post">
      <?php controls('academy_restore'); ?>
      <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>">
      <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد إعادته مسودة</label>
      <button class="quiet">إعادة من الأرشيف</button>
    </form>
  <?php else: ?>
    <form method="post">
      <?php controls('academy_archive'); ?>
      <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>">
      <label>سبب الأرشفة <input name="reason" required minlength="3" maxlength="500"></label>
      <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد الأرشفة (لا يُحذف شيء)</label>
      <button class="danger">أرشفة</button>
    </form>
  <?php endif; ?>
</section>
<?php if (in_array($kind, ACADEMY_EDITABLE_KINDS, true)): ?>
<section class="panel">
  <h2>تعديل المحتوى (المالك)</h2>
  <p>يُحفظ التعديل كنسخة مسودة جديدة ولا يُنشر إلا بقرارك. المعرّف ثابت لا يتغير. أي استيراد تلقائي لاحق لن يكتب فوق تعديلك دون إعلامك.<?= $kind === 'exam' ? ' أسئلة الامتحان ومفاتيحه تُحسم من صفحة الامتحان.' : '' ?></p>
  <form method="post">
    <?php controls('academy_item_save', (int) $item['revision']); ?>
    <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= e($itemId) ?>">
    <label>المحتوى (JSON)<textarea name="body" rows="18" dir="ltr" spellcheck="false"><?= e(json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) ?></textarea></label>
    <button class="primary">حفظ كمسودة</button>
  </form>
</section>
<?php endif; ?>
<?php endif; ?>
<?php if ($kind === 'lesson' && in_array($user['role'] ?? '', ['owner', 'reviewer', 'editor'], true)): ?>
<?php
  $aiPart = is_string($_GET['ai_part'] ?? null) && isset(ACADEMY_AI_PARTS[$_GET['ai_part']]) ? $_GET['ai_part'] : null;
  $aiPreview = isset($academyPreview['ai']) && $academyPreview['lessonId'] === $itemId ? $academyPreview : null;
  if ($aiPreview !== null) $aiPart = $aiPreview['part'];
  $aiDrive = $aiPreview !== null ? $aiPreview['fromDrive'] : (($_GET['ai_drive'] ?? '') === '1');
  $aiSource = null; $aiError = null;
  if ($aiPart !== null) {
      try { $aiSource = academyAdminAiSource($db, $itemId, $aiPart, $aiDrive); } catch (Throwable $failure) { $aiError = $failure->getMessage(); }
  }
  $aiConfig = academyAiConfigView(academyAiConfig());
  $codes = static fn (array $list): string => implode('، ', array_map(static fn (string $c): string => (ACADEMY_AI_CODE_LABELS[$c] ?? $c) . ' (' . $c . ')', $list));
?>
<section class="panel" id="academy-ai">
  <h2>قراءة بمساعدة الذكاء الاصطناعي (عند تعذّر القراءة الآلية)</h2>
  <p>القارئ الآلي يعمل أولًا دائمًا. استخدم هذا فقط لجزء لم يقرأه. كل نص في الناتج يجب أن يكون منقولًا من المصدر حرفيًا، وأي مفتاح إجابة يحتاج إلى مقتطف من المصدر يذكره. يُحفظ الناتج مسودة ولا يُنشر. <?= $aiConfig['configured'] ? 'المزوّد المضبوط: ' . e($aiConfig['provider'] . ' / ' . $aiConfig['model']) . '.' : 'لا يوجد مزوّد مضبوط على الخادم؛ الوضع اليدوي متاح دائمًا.' ?></p>
  <nav class="row">
    <?php foreach (ACADEMY_AI_PARTS as $p => $_): ?>
      <a class="button <?= $aiPart === $p && !$aiDrive ? 'primary' : 'quiet' ?>" href="<?= e($aLink(['tab' => 'lessons', 'kind' => 'lesson', 'id' => $itemId, 'ai_part' => $p]) . '#academy-ai') ?>"><?= e(academyLabel(ACADEMY_PART_LABELS, $p)) ?></a>
      <a class="button <?= $aiPart === $p && $aiDrive ? 'primary' : 'quiet' ?>" href="<?= e($aLink(['tab' => 'lessons', 'kind' => 'lesson', 'id' => $itemId, 'ai_part' => $p, 'ai_drive' => '1']) . '#academy-ai') ?>"><?= e(academyLabel(ACADEMY_PART_LABELS, $p)) ?> من Drive</a>
    <?php endforeach; ?>
  </nav>
  <?php if ($aiError !== null): ?><p class="error"><?= e($aiError) ?></p><?php endif; ?>
  <?php if ($aiSource !== null && !$aiSource['found']): ?><p>لا يوجد نص مصدر: <?= e($codes($aiSource['diagnostics'])) ?>.</p><?php endif; ?>
  <?php if ($aiSource !== null && $aiSource['found']): $det = $aiSource['deterministic']; $prompt = academyAiPrompt($aiSource); ?>
    <div class="row"><span>القارئ الآلي</span><strong><?= $det['ok'] ? 'يقرأ هذا الجزء (' . e($det['reader'] ?? '') . ') — لا حاجة للذكاء الاصطناعي' : 'تعذّرت القراءة: ' . e($codes($det['diagnostics'])) ?></strong></div>
    <?php if ($det['problems'] !== []): ?><details><summary>أسباب توقف القارئ الآلي</summary><ul><?php foreach (array_slice($det['problems'], 0, 30) as $pr): ?><li><?= e($pr) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
    <div class="row"><span>المصدر</span><strong><?= e($aiSource['origin'] === 'drive' ? 'Drive' : 'محفوظ مع الدرس') ?> · <bdi><?= e((string) $aiSource['sourceRevision']) ?></bdi> · <bdi><?= e(substr($aiSource['sourceHash'], 0, 12)) ?></bdi> · المحلل <bdi><?= e(ACADEMY_PARSER_VERSION) ?></bdi> · المخطط <bdi><?= e(ACADEMY_AI_SCHEMA_VERSION) ?></bdi></strong></div>
    <label>نص المصدر (للقراءة)<textarea rows="8" readonly dir="auto"><?= e($aiSource['text']) ?></textarea></label>
    <label>التعليمات الجاهزة للمساعد (انسخها كما هي)<textarea rows="8" readonly dir="ltr" spellcheck="false"><?= e($prompt['combined']) ?></textarea></label>
    <form method="post">
      <?php controls('academy_ai_preview'); ?>
      <input type="hidden" name="lesson_id" value="<?= e($itemId) ?>"><input type="hidden" name="part" value="<?= e($aiPart) ?>">
      <input type="hidden" name="from_drive" value="<?= $aiDrive ? '1' : '0' ?>"><input type="hidden" name="source_hash" value="<?= e($aiSource['sourceHash']) ?>">
      <label>اسم المساعد (اختياري، يُسجَّل مصدرًا) <input name="assistant" maxlength="60"></label>
      <label>ناتج المساعد (JSON)<textarea name="output" rows="10" dir="ltr" spellcheck="false" required><?= e($aiPreview['output'] ?? '') ?></textarea></label>
      <button class="primary">تحقّق ومعاينة</button>
    </form>
    <?php if ($aiConfig['configured'] && ($user['role'] ?? '') === 'owner' && !$det['ok']): ?>
      <form method="post">
        <?php controls('academy_ai_run'); ?>
        <input type="hidden" name="lesson_id" value="<?= e($itemId) ?>"><input type="hidden" name="part" value="<?= e($aiPart) ?>"><input type="hidden" name="from_drive" value="<?= $aiDrive ? '1' : '0' ?>">
        <button class="quiet">تشغيل المزوّد المضبوط (يُحتسب من الحد اليومي)</button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($aiPreview !== null): $r = $aiPreview['result']; ?>
    <h3>نتيجة التحقق</h3>
    <?php if ($r['diagnostics'] !== []): ?><p><strong>الرموز:</strong> <?= e($codes($r['diagnostics'])) ?></p><?php endif; ?>
    <?php if ($r['errors'] !== []): ?><p><strong>مرفوض</strong> (لا يُحفظ شيء حتى يُصحح الناتج أو المصدر):</p><ul><?php foreach (array_slice($r['errors'], 0, 50) as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if ($r['warnings'] !== []): ?><p><strong>ملاحظات</strong> (تُعرض مع الدرس ولا تمنع الحفظ):</p><ul><?php foreach ($r['warnings'] as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if (isset($r['diff'])): ?>
      <table><thead><tr><th>السجل</th><th>التغيير</th><th>الحقول</th></tr></thead><tbody>
      <?php foreach ($r['diff'] as $d): ?><tr><td><bdi><?= e($d['id']) ?></bdi></td><td><?= e(['new' => 'جديد', 'changed' => 'معدّل', 'unchanged' => 'بلا تغيير'][$d['change']]) ?></td>
        <td><?php foreach ($d['fields'] ?? [] as $f): ?><details><summary><?= e($f['field']) ?></summary><p dir="ltr">قبل: <?= e($f['before']) ?></p><p dir="ltr">بعد: <?= e($f['after']) ?></p></details><?php endforeach; ?></td></tr><?php endforeach; ?>
      </tbody></table>
      <p>جديد <?= e($r['created']) ?> · محدَّث <?= e($r['updated']) ?> · بلا تغيير <?= e($r['unchanged']) ?> · تعارض مع تعديل بشري <?= e($r['conflicts']) ?> (لا يُكتب فوقه).</p>
      <?php if (isset($r['token'])): ?>
        <form method="post">
          <?php controls('academy_ai_commit'); ?>
          <input type="hidden" name="lesson_id" value="<?= e($itemId) ?>"><input type="hidden" name="part" value="<?= e($aiPreview['part']) ?>">
          <input type="hidden" name="from_drive" value="<?= $aiPreview['fromDrive'] ? '1' : '0' ?>"><input type="hidden" name="source_hash" value="<?= e($aiPreview['sourceHash']) ?>">
          <input type="hidden" name="token" value="<?= e($r['token']) ?>">
          <input type="hidden" name="provenance" value="<?= e(json_encode($aiPreview['provenance'], JSON_UNESCAPED_UNICODE)) ?>">
          <textarea name="output" hidden><?= e($aiPreview['output']) ?></textarea>
          <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد حفظ هذه القراءة كمسودات (لا نشر)</label>
          <button class="primary">حفظ كمسودات</button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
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
  <h2>نشر الدروس</h2>
  <p>اختر الدروس التي تريد نشرها. تُنشر المقالات والاختبارات والأسئلة والأنشطة والبطاقات المرتبطة بكل درس معًا. الامتحانات المستقلة لا تُنشر تلقائيًا.</p>
  <?php $tree = academyCurriculum($db); ?>
  <?php if ($isOwner): ?><form method="post"><?php controls('academy_publish'); ?><?php endif; ?>
  <?php foreach (ACADEMY_LEVELS as $code => $planned): ?>
    <details open><summary><?= e($code) ?> — <?= e(array_sum(array_map('count', $tree[$code] ?? []))) ?> درس</summary>
      <?php foreach ($tree[$code] ?? [] as $track => $lessons): ?>
        <details open><summary><?= e($code . '-' . $track) ?></summary>
        <?php foreach ($lessons as $lesson): $body = academyLatestBody($db, 'lesson', $lesson['id']); ?>
          <?php $selection = ''; $needsPublish = false;
          try {
              $bundle = academyPublicationBundle($db, $lesson['id']);
              foreach ($bundle as $part) if ($part['published'] !== $part['revision']) $needsPublish = true;
              $selection = $lesson['id'] . ':' . academyPublicationSnapshot($bundle);
          } catch (InvalidArgumentException $problem) { $needsPublish = false; } ?>
          <div class="row"><span>
            <?php if ($isOwner && $needsPublish && $selection !== ''): ?><label><input type="checkbox" name="selected_lessons[]" value="<?= e($selection) ?>"> تحديد</label><?php endif; ?>
            <a href="<?= e($aLink(['tab' => 'lessons', 'kind' => 'lesson', 'id' => $lesson['id']])) ?>"><bdi><?= e($lesson['id']) ?></bdi> <?= e($body['title']['ar'] ?? '') ?></a>
          </span><span><?= $badge($lesson['status']) ?><?= $selection === '' ? ' — تحقق من ترابط الاختبار' : ($needsPublish ? ' — جاهز للاختيار' : '') ?></span></div>
        <?php endforeach; ?>
        </details>
      <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
  <?php if ($isOwner): ?>
    <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد نشر الدروس المحددة وملحقاتها</label>
    <button class="primary">نشر الدروس المحددة</button>
    </form>
  <?php endif; ?>
  <h3>الامتحانات المستقلة والسجلات الأخرى</h3>
  <?php $queue = $db->query("SELECT kind, id FROM academy_items WHERE kind IN ('exam','source') ORDER BY kind, id")->fetchAll(PDO::FETCH_ASSOC); foreach ($queue as $entry): ?>
    <div class="row"><a href="<?= e($aLink(['tab' => 'lessons', 'kind' => $entry['kind'], 'id' => $entry['id']])) ?>"><bdi><?= e($entry['id']) ?></bdi></a><span><?= e($entry['kind']) ?></span></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php elseif ($tab === 'exams'): ?>
<?php
  $examId = is_string($_GET['exam'] ?? null) && preg_match('/^[A-Z0-9-]{3,40}$/', $_GET['exam']) === 1 ? $_GET['exam'] : '';
  $examItem = $examId !== '' ? academyItem($db, 'exam', $examId) : null;
  $examForm = $examId !== '' ? academyExamLatestForm($db, $examId) : null;
?>
<?php if ($examId !== '' && ($examItem !== null || $examForm !== null)): ?>
<?php
  $blueprint = academyLatestBody($db, 'exam', $examId) ?? [];
  $technical = $examItem !== null ? academyTechnicalProblems($db, 'exam', $examId) : ['the exam has no draft record yet'];
  $warnings = $examItem !== null ? academyContentWarnings($db, 'exam', $examId) : [];
  $formQuestions = $examForm['questions'] ?? [];
  $active = array_filter($formQuestions, static fn (array $q): bool => empty($q['excluded']));
?>
<section class="panel">
  <h2>امتحان <bdi><?= e($examId) ?></bdi> <?= $examItem !== null ? $badge($examItem['status']) : '' ?></h2>
  <div class="row"><span>نسخة السجل</span><strong><?= $examItem === null ? '—' : '<bdi>' . e($examItem['revision']) . '</bdi>' ?> · المنشورة: <?= ($examItem['published_revision'] ?? null) === null ? '—' : '<bdi>' . e($examItem['published_revision']) . '</bdi>' ?></strong></div>
  <div class="row"><span>نسخة النموذج</span><strong><?= $examForm === null ? 'نموذج متغير من بنك الأسئلة' : '<bdi>' . e($examForm['revision']) . '</bdi> · ' . e(count($active)) . ' سؤالًا · النجاح ' . e($examForm['pass_mark']) . '/' . e($examForm['pass_total']) ?></strong></div>
  <?php if ($technical === []): ?><p>لا توجد أخطاء فنية: الامتحان يمكن تقديمه وتصحيحه.</p>
  <?php else: ?><p><strong>أسباب عدم الإتاحة</strong> (أخطاء فنية تمنع النشر والتقديم):</p><ul><?php foreach ($technical as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($warnings !== []): ?><p><strong>ملاحظات</strong> (لا تمنع النشر):</p><ul><?php foreach ($warnings as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php foreach ((array) ($examForm['sources'] ?? $blueprint['sourceDocuments'] ?? []) as $part => $src): if (!is_array($src) || !is_string($src['fileId'] ?? null)) continue; ?>
    <div class="row"><span>المصدر: <?= e(academyLabel(ACADEMY_PART_LABELS, (string) $part)) ?></span><a href="<?= e($driveLink($src['fileId'])) ?>" target="_blank" rel="noopener noreferrer">فتح في Drive</a></div>
  <?php endforeach; ?>
  <?php if ($examItem !== null): ?><p><a class="button quiet" href="<?= e($aLink(['tab' => 'lessons', 'kind' => 'exam', 'id' => $examId])) ?>">النشر وإلغاء النشر والأرشفة والسجل</a> <a class="button quiet" href="<?= e($aLink(['tab' => 'drive'])) ?>">إعادة الاستيراد من Drive</a></p><?php endif; ?>
</section>
<?php if ($isOwner && $examForm !== null): ?>
<?php $selfTest = academyExamSelfTest($db, $examId); ?>
<section class="panel">
  <h2>اختبار التصحيح</h2>
  <?php if ($selfTest['ok']): ?><p>المفتاح كامل يحصل على <bdi><?= e($selfTest['keyScore']) ?></bdi> وينجح، والإجابات الفارغة تحصل على <bdi><?= e($selfTest['blankScore']) ?></bdi> ولا تنجح (درجة النجاح <?= e($selfTest['passMark']) ?>).</p>
  <?php else: ?><p>التصحيح لا يعمل بعد: <?= e(implode('؛ ', $selfTest['problems'] ?: ['تحقق من درجة النجاح'])) ?></p><?php endif; ?>
</section>
<section class="panel">
  <h2>الأسئلة والإجابات (المالك فقط)</h2>
  <p>القرارات هنا تُحفظ في نسخة نموذج جديدة مع سببك، والامتحان يبقى مسودة حتى تنشره. المحاولات السابقة تبقى على نسختها. لا يُستبعد سؤال ولا تتغير درجة النجاح إلا بقرارك الصريح.</p>
  <form method="post">
    <?php controls('academy_exam_decide'); ?>
    <input type="hidden" name="id" value="<?= e($examId) ?>"><input type="hidden" name="form_revision" value="<?= e($examForm['revision']) ?>">
    <table>
      <thead><tr><th>#</th><th>السؤال</th><th>الخيارات</th><th>الإجابة المخزنة</th><th>الحالة</th><th>قرارك</th></tr></thead>
      <tbody>
      <?php foreach ($formQuestions as $n => $q): $qid = (string) ($q['id'] ?? ''); $key = $examForm['keys'][$qid] ?? null; $problem = academyExamKeyProblem($q, $key); ?>
        <tr>
          <td><?= e($n + 1) ?><br><bdi><?= e($qid) ?></bdi><br><small><?= e($q['type'] ?? 'single_choice') ?></small></td>
          <td lang="ar" dir="rtl"><?= e(is_array($q['prompt'] ?? null) ? ($q['prompt']['ar'] ?? $q['prompt']['en'] ?? '') : (string) ($q['prompt'] ?? '')) ?></td>
          <td><?php foreach ((array) ($q['options'] ?? []) as $o): ?><div><bdi><?= e($o['id'] ?? '') ?></bdi>: <?= e(is_array($o['text'] ?? null) ? ($o['text']['ar'] ?? $o['text']['en'] ?? '') : (string) ($o['text'] ?? '')) ?></div><?php endforeach; ?>
            <?php if (($q['matches'] ?? []) !== []): ?><hr><?php foreach ((array) $q['matches'] as $o): ?><div><bdi><?= e($o['id'] ?? '') ?></bdi>: <?= e(is_array($o['text'] ?? null) ? ($o['text']['ar'] ?? $o['text']['en'] ?? '') : '') ?></div><?php endforeach; ?><?php endif; ?></td>
          <td dir="ltr"><bdi><?= e(is_array($key) ? (string) ($key['answer'] ?? '—') : '—') ?></bdi><?= !empty($key['ownerKeyed']) ? '<br><small>بقرار المالك</small>' : '' ?></td>
          <td><?= !empty($q['excluded']) ? 'مستبعد بقرار المالك' : (!empty($q['held']) ? 'معلّق في المصدر حتى تحسمه' : ($problem !== null ? 'المفتاح لا يصلح: ' . e($problem) : 'سليم')) ?>
            <?php foreach ((array) ($q['ownerDecisions'] ?? []) as $d): ?><br><small><?= e(($d['action'] ?? '') . ' · ' . ($d['note'] ?? '') . ' · ' . date('Y-m-d', (int) ($d['at'] ?? 0))) ?></small><?php endforeach; ?></td>
          <td>
            <select name="decision[<?= e($qid) ?>]">
              <option value="">بدون تغيير</option>
              <option value="key">اعتماد/تعديل الإجابة</option>
              <?php if (empty($q['excluded'])): ?><option value="exclude">استبعاد من هذا النموذج</option><?php else: ?><option value="include">إعادة السؤال</option><?php endif; ?>
            </select>
            <input name="answer[<?= e($qid) ?>]" dir="ltr" maxlength="200" placeholder="<?= e(($q['type'] ?? '') === 'matching' ? '1:b,2:a' : (in_array($q['type'] ?? '', ['multiple_select', 'ordering'], true) ? 'a,c' : 'a')) ?>" aria-label="الإجابة">
            <input name="note[<?= e($qid) ?>]" maxlength="500" placeholder="السبب" aria-label="السبب">
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <label>درجة النجاح (مطلوبة إذا تغير عدد الأسئلة) <input name="pass_mark" type="number" min="1" max="<?= e(count($formQuestions)) ?>"></label>
    <label><input type="checkbox" name="academy_confirm" value="yes" required> أؤكد حفظ هذه القرارات كمسودة</label>
    <button class="primary">حفظ القرارات</button>
  </form>
</section>
<?php endif; ?>
<?php else: ?>
<section class="panel">
  <h2>الامتحانات</h2>
  <p>كل امتحان يظهر مع حالته وأسباب عدم إتاحته إن وجدت. افتح الامتحان لحسم الأسئلة المعلقة وتعديل الإجابات والنشر.</p>
  <table>
    <thead><tr><th>الامتحان</th><th>الحالة</th><th>النموذج</th><th>أخطاء فنية</th><th>ملاحظات</th></tr></thead>
    <tbody>
    <?php
      $examIds = array_unique(array_merge(array_column(academyExamStatus($db), 'examId'), $db->query("SELECT id FROM academy_items WHERE kind = 'exam'")->fetchAll(PDO::FETCH_COLUMN)));
      sort($examIds);
      foreach ($examIds as $eid): $ei = academyItem($db, 'exam', $eid); $ef = academyExamLatestForm($db, $eid);
        $tp = $ei !== null ? academyTechnicalProblems($db, 'exam', $eid) : ['لا يوجد سجل مسودة بعد'];
        $wn = $ei !== null ? academyContentWarnings($db, 'exam', $eid) : []; ?>
      <tr>
        <td><a href="<?= e($aLink(['tab' => 'exams', 'exam' => $eid])) ?>"><bdi><?= e($eid) ?></bdi></a></td>
        <td><?= $ei !== null ? $badge($ei['status']) : 'غير مستورد' ?></td>
        <td><?= $ef === null ? '—' : 'نسخة ' . e($ef['revision']) . ' · ' . e($ef['question_count']) . ' سؤالًا' ?></td>
        <td><?= $tp === [] ? 'لا يوجد' : e(count($tp)) . ': ' . e(implode('؛ ', array_slice($tp, 0, 2))) ?></td>
        <td><?= e(count($wn)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($examIds === []): ?><p>لا توجد امتحانات بعد.</p><?php endif; ?>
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
  <p>الصق حزمة <bdi>academy-package/1</bdi> الناتجة عن أداة الاستخراج. المعاينة لا تحفظ شيئًا. الحفظ يضيف مسودات فقط ولا ينشر.</p>
  <form method="post">
    <?php controls('academy_import_preview'); ?>
    <label>الحزمة (JSON) <textarea name="import_payload" rows="10" dir="ltr" required><?= e($academyPreview['payload'] ?? '') ?></textarea></label>
    <label><input type="checkbox" name="strict" value="1" <?= !empty($academyPreview['strict']) ? 'checked' : '' ?>> وضع صارم: ارفض الحزمة كلها إن وُجد سجل غير صالح</label>
    <button class="primary">معاينة</button>
  </form>
</section>
<?php if (isset($academyPreview['report'])): $report = $academyPreview['report']; ?>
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
  <?php $readyCols = ['planned' => 'مخطط', 'imported' => 'مستورد', 'notImported' => 'لم يُستورد', 'complete' => 'مكتمل المكونات', 'incomplete' => 'ناقص مكونات',
      'draft' => 'مسودة', 'published' => 'منشور', 'archived' => 'مؤرشف', 'completeDrafts' => 'مكتمل وما زال مسودة', 'publishedWithChanges' => 'منشور وله تعديلات غير منشورة',
      'withBlockers' => 'أخطاء فنية', 'missingActivities' => 'بلا نشاط', 'missingMedia' => 'وسائط ناقصة', 'unresolvedReferences' => 'مراجع غير محسومة']; ?>
  <div class="table-scroll"><table><thead><tr><th>المستوى</th><?php foreach ($readyCols as $label): ?><th><?= e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach ($report['levels'] as $code => $row): ?>
    <tr><th><?= e($code) ?></th><?php foreach (array_keys($readyCols) as $col): ?><td><bdi><?= e((int) ($row[$col] ?? 0)) ?></bdi></td><?php endforeach; ?></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php $readyLists = ['incomplete' => 'دروس ناقصة المكونات', 'completeDrafts' => 'دروس مكتملة ما زالت مسودات (قرار النشر لك)', 'publishedWithChanges' => 'دروس منشورة لها تعديلات لم تُنشر',
      'withBlockers' => 'دروس فيها أخطاء فنية تمنع النشر', 'missingActivities' => 'دروس بلا نشاط', 'activitiesWaitingKey' => 'دروس فيها نشاط ينتظر مفتاحه من المصدر',
      'missingMedia' => 'دروس وسائطها ناقصة', 'unresolvedReferences' => 'دروس فيها مراجع غير محسومة']; ?>
  <?php foreach ($readyLists as $key => $label): if (($report['lessons'][$key] ?? []) === []) continue; ?>
    <details><summary><?= e($label) ?> (<bdi><?= e(count($report['lessons'][$key])) ?></bdi>)</summary>
      <p><?php foreach ($report['lessons'][$key] as $lid): ?><a href="<?= e($aLink(['tab' => 'editor', 'id' => $lid])) ?>"><bdi><?= e($lid) ?></bdi></a> <?php endforeach; ?></p></details>
  <?php endforeach; ?>
  <h3>مكونات ناقصة (عدد الدروس)</h3>
  <?php foreach ($report['missingComponents'] as $component => $n): ?>
    <div class="row"><span><?= e($component) ?></span><strong><?= e($n) ?></strong></div>
  <?php endforeach; ?>
  <div class="row"><span>مشكلات ترابط</span><strong><?= e($report['referentialProblems']) ?></strong></div>
  <div class="row"><span>روابط تنتظر حسم إنسان</span><strong><?= e($report['unresolvedLinks']) ?></strong></div>
  <div class="row"><span>دروس بانتظار النشر</span><strong><?= e($report['unpublishedLessons']) ?></strong></div>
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
<?php elseif ($tab === 'drive'): ?>
<?php
  $g = static fn (string $k): string => is_string($_GET[$k] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $_GET[$k]) === 1 ? $_GET[$k] : '';
  $filter = array_filter(['level' => $g('level'), 'track' => $g('track'), 'lesson' => $g('lesson'), 'part' => $g('part'), 'state' => $g('state')]);
  if (isset($filter['level']) && !isset(ACADEMY_LEVELS[$filter['level']])) unset($filter['level']);
  $page = max(0, (int) ($_GET['page'] ?? 0));
  $cards = academyDriveStatCards($db);
  $driveSetup = academyDriveSetupStatus();
  $jobs = academyJobList($db, 8);
  $lessonRows = academyDriveLessonRows($db, $filter, 100, $page * 100);
  $category = in_array($g('category'), ACADEMY_ERROR_CATEGORIES, true) ? $g('category') : null;
  $errors = academyErrorReport($db, array_filter(['category' => $category, 'prefix' => $filter['lesson'] ?? ($filter['level'] ?? null)]), 200, 0);
  $choices = array_values(array_filter(academyMediaVariantsList($db, [], 500, 0)['slots'], static fn (array $s): bool => $s['state'] === 'choice_required'));
  $exams = academyExamStatus($db);
  $jobView = $g('job') !== '' ? academyJobGet($db, $g('job')) : null;
  $canChoose = in_array($user['role'], ['owner', 'reviewer'], true);
  $stateClass = static fn (string $s): string => in_array($s, ['imported', 'ready', 'unchanged', 'awaiting_review', 'not_required'], true) ? 'state-ok' : (in_array($s, ['incomplete', 'extract_failed', 'unmatched'], true) ? 'state-bad' : '');
?>
<section class="panel">
  <h2>الاستيراد من Google Drive</h2>
  <p>القراءة من Drive فقط، وكل ما يُستورد مسودة. لا يُعاد صياغة أي نص علمي، ولا تُنقل ملاحظات المراجعين الداخلية إلى المحتوى العام، ولا يُنشر شيء من هنا.</p>
  <div class="stat-grid" role="list">
    <?php foreach ($cards as $key => [$label, $n]): ?><div class="stat" role="listitem" data-key="<?= e($key) ?>"><strong><bdi><?= e(number_format((int) $n)) ?></bdi></strong><span><?= e($label) ?></span></div><?php endforeach; ?>
  </div>
</section>
<section class="panel">
  <h2>الإجراءات</h2>
  <div class="row"><span>Drive</span><strong><?= $driveSetup['configured'] ? 'موصول (قراءة فقط)' : 'غير موصول — ' . e($driveSetup['reason']) ?></strong></div>
  <form method="post" class="filters">
    <?php controls('academy_drive_scan'); ?>
    <label>معرّف مجلد Drive <input name="folder_id" required pattern="[A-Za-z0-9_-]{10,128}"></label>
    <button class="primary">فحص</button>
  </form>
  <div class="row">
    <form method="post"><?php controls('academy_drive_rescan'); ?><button class="quiet">إعادة فحص آخر مجلد</button></form>
    <form method="post"><?php controls('academy_drive_reclassify'); ?><button class="quiet">إعادة التصنيف</button></form>
    <a class="button quiet" href="<?= e($aLink(['tab' => 'drive', 'academy_errors' => 'csv'])) ?>">تنزيل تقرير الأخطاء CSV</a>
    <a class="button quiet" href="<?= e($aLink(['tab' => 'drive', 'academy_errors' => 'json'])) ?>">تنزيل تقرير الأخطاء JSON</a>
  </div>
  <h3>معاينة الاستيراد (لا يُحفظ شيء)</h3>
  <form method="post" class="filters">
    <?php controls('academy_drive_preview'); ?>
    <label>دروس محددة <input name="lessons" placeholder="FND-AQD-01 FND-AQD-02"></label>
    <label>أو بادئة <input name="prefix" placeholder="FND-AQD-"></label>
    <label>النطاق <select name="mode"><option value="changed">الجديد والمعدّل فقط</option><option value="all">كل الدروس</option></select></label>
    <button class="primary">معاينة</button>
  </form>
  <h3>الوسائط من Drive</h3>
  <?php $mediaStorage = academyMediaQuotaStatus($db); ?>
  <p>حصة الأكاديمية المحاسبية: <?= e(number_format($mediaStorage['quotaBytes'] / 1073741824, 2)) ?> GiB · مستخدم: <?= e(number_format($mediaStorage['usedBytes'] / 1073741824, 2)) ?> GiB · متاح: <?= e(number_format($mediaStorage['remainingBytes'] / 1073741824, 2)) ?> GiB. لا تمثل حصة حساب الاستضافة.</p>
  <form method="post" class="filters">
    <?php controls('academy_media_drive'); ?>
    <label>دروس <input name="lessons" placeholder="FND-AQD-01"></label>
    <label>أو بادئة <input name="prefix" placeholder="FND-"></label>
    <label>نوع الوسائط <select name="media_type"><option value="">الكل</option><option value="audio">الصوت</option><option value="subtitle">الترجمة النصية</option><option value="video">الفيديو</option><option value="image">الصور</option><option value="pdf">PDF</option></select></label>
    <label class="check"><input type="checkbox" name="media_retry" value="yes"> إعادة محاولة الملفات المرفوضة</label>
    <label class="check"><input type="checkbox" name="academy_confirm" value="yes"> نزّل فعليًا (بدونها معاينة)</label>
    <button class="primary">استيراد الوسائط</button>
  </form>
</section>
<section class="panel">
  <h2>المهام</h2>
  <?php if (!$jobs): ?><p>لا مهام بعد.</p><?php endif; ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>المهمة</th><th>النوع</th><th>الحالة</th><th>التقدم</th><th>الأعداد</th><th>إجراءات</th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $job): $p = academyJobProgress($job); $isPreview = $job['kind'] === 'import' && !empty($job['scope']['dryRun']); $clean = $job['kind'] !== 'import' || $job['status'] !== 'done' || academyDriveAgentPreviewClean($db, $job); ?>
      <tr>
        <td><a href="<?= e($aLink(['tab' => 'drive', 'job' => $job['id']])) ?>"><bdi><?= e($job['id']) ?></bdi></a></td>
        <td><?= e(academyLabel(ACADEMY_JOB_LABELS, $job['kind'])) ?><?= $isPreview ? ' (معاينة)' : '' ?></td>
        <td><?= e(!$clean ? 'انتهت المعالجة مع مشكلات' : ($isPreview && $job['status'] === 'done' ? 'جاهزة للحفظ (معاينة فقط)' : academyLabel(ACADEMY_JOB_LABELS, $job['status']))) ?><?= $job['error'] !== '' ? ' — ' . e($job['error']) : '' ?></td>
        <td><progress class="job" max="<?= e(max(1, $p['total'])) ?>" value="<?= e($p['done']) ?>"></progress> <bdi><?= e($p['done']) ?>/<?= e($p['total']) ?></bdi> <?= e($p['unit']) ?> (<?= e($p['percent']) ?>%)</td>
        <td><?= $isPreview ? 'أعداد متوقعة، لا حفظ — ' : '' ?><?php foreach ($job['counts'] as $k => $n): ?><?= e(academyLabel(ACADEMY_JOB_LABELS + ['lessons' => 'دروس', 'created' => 'جديد', 'updated' => 'محدَّث', 'unchanged' => 'بلا تغيير', 'quarantined' => 'معزول', 'folders' => 'مجلدات', 'files' => 'ملفات', 'new' => 'جديد', 'changed' => 'معدّل', 'removed' => 'محذوف'], (string) $k)) ?> <bdi><?= e((int) $n) ?></bdi> · <?php endforeach; ?></td>
        <td>
          <?php if ($job['status'] === 'running'): ?>
            <form method="post" style="display:inline"><?php controls('academy_job_step'); ?><input type="hidden" name="job_id" value="<?= e($job['id']) ?>"><button class="quiet">متابعة</button></form>
            <form method="post" style="display:inline"><?php controls('academy_job_pause'); ?><input type="hidden" name="job_id" value="<?= e($job['id']) ?>"><button class="quiet">إيقاف مؤقت</button></form>
          <?php elseif ($job['status'] === 'paused'): ?>
            <form method="post" style="display:inline"><?php controls('academy_job_resume'); ?><input type="hidden" name="job_id" value="<?= e($job['id']) ?>"><button class="quiet">استئناف</button></form>
          <?php endif; ?>
          <?php if ($job['kind'] === 'import' && (int) ($job['counts']['failed'] ?? 0) > 0 && $job['status'] === 'done'): ?>
            <form method="post" style="display:inline"><?php controls('academy_job_retry'); ?><input type="hidden" name="job_id" value="<?= e($job['id']) ?>"><button class="quiet">إعادة المحاولة</button></form>
          <?php endif; ?>
          <?php if ($isPreview && $job['status'] === 'done' && $clean && time() - (int) $job['updated_at'] <= ACADEMY_DRIVE_AGENT_PREVIEW_TTL): ?>
            <form method="post" style="display:inline"><?php controls('academy_drive_commit'); ?><input type="hidden" name="job_id" value="<?= e($job['id']) ?>"><input type="hidden" name="confirmation" value="<?= e(academyDriveAgentToken($db, (string) $job['actor'], $job)) ?>">
              <label class="check"><input type="checkbox" name="academy_confirm" value="yes" required> راجعت المعاينة</label><button class="primary">استيراد كمسودات</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php if ($jobView !== null): ?>
<section class="panel">
  <h2>تفاصيل <bdi><?= e($jobView['id']) ?></bdi></h2>
  <?php if ($jobView['kind'] === 'import'): ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>الدرس</th><th>النتيجة</th><th>قابل للاستيراد</th><th>المكونات والمشكلات</th></tr></thead>
    <tbody>
    <?php foreach (academyDriveImportItems($db, $jobView['id'], null, 200, 0) as $it): $d = json_decode((string) $it['detail'], true) ?: []; ?>
      <tr><td><bdi><?= e($it['lesson']) ?></bdi></td><td><?= e(academyLabel(ACADEMY_JOB_LABELS, $it['state'])) ?><?= $it['error'] !== '' ? '<br><span class="state-bad">' . e($it['error']) . '</span>' : '' ?></td>
        <td><?= isset($d['importable']) ? ($d['importable'] ? 'نعم' : '<span class="state-bad">لا</span>') : '—' ?></td>
        <td><?php foreach ((array) ($d['components'] ?? []) as $part => $c): ?>
          <div><?= e(academyLabel(ACADEMY_PART_LABELS, (string) $part)) ?>: <span class="<?= ($c['state'] ?? '') === 'ok' ? 'state-ok' : 'state-bad' ?>"><?= e(['ok' => 'سليم', 'incomplete' => 'ناقص', 'missing' => !empty($c['required']) ? 'ناقص' : 'غير مطلوب'][$c['state'] ?? ''] ?? '') ?></span>
          <?php foreach ((array) ($c['problems'] ?? []) as $pr): ?><br><small><?= e($pr) ?></small><?php endforeach; ?></div>
        <?php endforeach; ?><?php foreach ((array) ($d['rejectedRecords'] ?? []) as $rejected): ?><div class="state-bad"><bdi><?= e($rejected['id'] ?? '') ?></bdi>: <?= e($rejected['detail'] ?? '') ?></div><?php endforeach; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <h3>السجل</h3>
  <?php foreach (academyJobLogLines($db, $jobView['id'], 0, 200) as $line): ?><div class="row"><span><?= e($line['level']) ?></span><span><?= e($line['message']) ?></span></div><?php endforeach; ?>
</section>
<?php endif; ?>
<section class="panel">
  <h2>الدروس في Drive <small>(<?= e($lessonRows['total']) ?>)</small></h2>
  <form method="get" class="filters">
    <input type="hidden" name="section" value="academy"><input type="hidden" name="tab" value="drive">
    <label>المستوى <select name="level"><option value="">الكل</option><?php foreach (ACADEMY_LEVELS as $code => $_): ?><option <?= ($filter['level'] ?? '') === $code ? 'selected' : '' ?>><?= e($code) ?></option><?php endforeach; ?></select></label>
    <label>المسار <input name="track" value="<?= e($filter['track'] ?? '') ?>" maxlength="3" placeholder="AQD"></label>
    <label>الدرس <input name="lesson" value="<?= e($filter['lesson'] ?? '') ?>" placeholder="FND-AQD-01"></label>
    <label>نوع المستند <select name="part"><option value="">الكل</option><?php foreach (array_merge(ACADEMY_IMPORT_PARTS) as $pt): ?><option value="<?= e($pt) ?>" <?= ($filter['part'] ?? '') === $pt ? 'selected' : '' ?>><?= e(academyLabel(ACADEMY_PART_LABELS, $pt)) ?></option><?php endforeach; ?></select></label>
    <label>الحالة <select name="state"><option value="">الكل</option><?php foreach (ACADEMY_STATE_LABELS as $k => $l): ?><option value="<?= e($k) ?>" <?= ($filter['state'] ?? '') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <button class="quiet">تصفية</button>
  </form>
  <p><?php foreach ($lessonRows['counts'] as $k => $n): ?><?= e(academyLabel(ACADEMY_STATE_LABELS, $k)) ?> <bdi><?= e($n) ?></bdi> · <?php endforeach; ?></p>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>الدرس</th><th>الحالة</th><th>حالة النشر</th><?php foreach (array_merge(ACADEMY_REQUIRED_PARTS, ['review', 'script_ar', 'script_en']) as $pt): ?><th><?= e(academyLabel(ACADEMY_PART_LABELS, $pt)) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($lessonRows['rows'] as $row): ?>
      <tr><td><bdi><?= e($row['lesson']) ?></bdi></td><td class="<?= $stateClass($row['state']) ?>"><?= e(academyLabel(ACADEMY_STATE_LABELS, $row['state'])) ?></td>
        <td><?= $row['review'] === null ? '—' : e(academyStatusLabel($row['review'])) ?></td>
        <?php foreach (array_merge(ACADEMY_REQUIRED_PARTS, ['review', 'script_ar', 'script_en']) as $pt): $cell = $row['parts'][$pt]; ?>
          <td class="<?= $stateClass($cell['state']) ?>" title="<?= e($cell['name'] . ($cell['error'] !== '' ? ' — ' . $cell['error'] : '')) ?>"><?= e(academyLabel(ACADEMY_STATE_LABELS, $cell['state'])) ?></td>
        <?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($lessonRows['total'] > ($page + 1) * 100): ?><a class="button quiet" href="<?= e($aLink(['tab' => 'drive', 'page' => $page + 1] + $filter)) ?>">التالي</a><?php endif; ?>
</section>
<section class="panel">
  <h2>الأخطاء <small>(<?= e($errors['total']) ?>)</small></h2>
  <nav class="row" aria-label="فئات الأخطاء">
    <a class="button <?= $category === null ? 'primary' : 'quiet' ?>" href="<?= e($aLink(['tab' => 'drive'] + $filter)) ?>">الكل</a>
    <?php foreach (ACADEMY_ERROR_LABELS as $k => $l): ?><a class="button <?= $category === $k ? 'primary' : 'quiet' ?>" href="<?= e($aLink(['tab' => 'drive', 'category' => $k] + $filter)) ?>"><?= e($l) ?> (<?= e($errors['counts'][$k]) ?>)</a><?php endforeach; ?>
  </nav>
  <?php if ($errors['rows'] === []): ?><p>لا مشكلات.</p><?php endif; ?>
  <?php foreach ($errors['rows'] as $er): ?>
    <details><summary><?= e(academyLabel(ACADEMY_ERROR_LABELS, $er['category'])) ?> · <bdi><?= e($er['lesson'] ?? '—') ?></bdi> · <bdi><?= e($er['file'] !== '' ? $er['file'] : $er['kind']) ?></bdi></summary>
      <div class="row"><span>المسار</span><bdi><?= e($er['path']) ?></bdi></div>
      <div class="row"><span>النوع</span><span><?= e(academyLabel(ACADEMY_PART_LABELS, $er['kind'])) ?></span></div>
      <div class="row"><span>السبب</span><span><?= e($er['reason']) ?></span></div>
      <div class="row"><span>الإجراء</span><span><?= e($er['action']) ?></span></div>
    </details>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>اختيار نسخة الوسائط <small>(<?= e(count($choices)) ?>)</small></h2>
  <p>لا تُختار نسخة تلقائيًا إذا وُجدت أكثر من نسخة. اختر النسخة التي تُعرض في التطبيق بعد نشر الدرس.</p>
  <?php foreach ($choices as $slot): ?>
    <h3><bdi><?= e($slot['lesson']) ?></bdi> · <?= e($slot['lang']) ?> · <?= e(['audio' => 'صوت', 'video' => 'فيديو', 'subtitle' => 'ترجمة'][$slot['type']] ?? $slot['type']) ?></h3>
    <?php foreach ($slot['candidates'] as $c): ?>
      <div class="row"><span><bdi><?= e($c['original_name']) ?></bdi> — <?= e($c['variant']) ?> v<?= e($c['version']) ?> · <?= e(number_format((int) $c['bytes'] / 1048576, 1)) ?> MB<?= (int) $c['duration_seconds'] > 0 ? ' · ' . e(gmdate('i:s', (int) $c['duration_seconds'])) : '' ?> · <?= e($c['status']) ?></span>
        <?php if ($canChoose && $c['status'] === 'ready'): ?><form method="post"><?php controls('academy_media_select'); ?><input type="hidden" name="media_id" value="<?= e($c['media_id']) ?>"><button class="quiet">اجعلها النشطة</button></form><?php endif; ?></div>
    <?php endforeach; ?>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>الامتحانات</h2>
  <p>تُحفظ نماذج الامتحانات كما كُتبت، وتبقى مفاتيح الإجابات على الخادم ولا تُرسل إلى التطبيق.</p>
  <?php if (!$exams): ?><p>لم يُعثر على مستندات امتحانات بعد.</p><?php endif; ?>
  <?php foreach ($exams as $ex): ?>
    <div class="row"><span><bdi><?= e($ex['examId']) ?></bdi> · المستندات: <?= e(implode('، ', array_map(static fn (string $p): string => academyLabel(ACADEMY_PART_LABELS, $p), $ex['documents']))) ?>
      <?= $ex['stored'] ? ' · مخزن (المراجعة ' . e($ex['revision']) . '، ' . e($ex['questionCount']) . ' سؤال، النجاح ' . e($ex['passMark']) . ')' : ' · غير مخزن' ?></span>
      <?php if ($canChoose): ?><form method="post"><?php controls('academy_exam_import'); ?><input type="hidden" name="exam_id" value="<?= e($ex['examId']) ?>">
        <label class="check"><input type="checkbox" name="academy_confirm" value="yes"> احفظ (بدونها معاينة)</label><button class="quiet">استيراد كمسودة</button></form><?php endif; ?></div>
  <?php endforeach; ?>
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
<?php elseif ($tab === 'storage'): ?>
<?php
  $gc = academyGcStatus($db);
  $gcRuns = academyGcRuns($db, 10);
  $fmtMb = static fn (int $bytes): string => number_format($bytes / 1048576, 1);
?>
<section class="panel">
  <h2>إدارة التخزين</h2>
  <p>هذه الأرقام من القرص نفسه، مع احتساب الملف الواحد مرة واحدة ولو كان له أكثر من مسار (hard link). التنظيف لا يحذف ملفًا مستخدمًا: كل بايت يُنقل إلى مجلد الحجر ويُتحقق منه قبل الاستعادة.</p>
  <div class="row"><span>إجمالي التخزين على القرص</span><strong><bdi><?= e($fmtMb($gc['totals']['physicalBytes'])) ?></bdi> MB</strong></div>
  <div class="row"><span>الملفات النشطة (مخدومة أو مختارة)</span><strong><bdi><?= e($fmtMb($gc['totals']['activeBytes'])) ?></bdi> MB</strong></div>
  <div class="row"><span>النسخ القديمة المحفوظة (غير مختارة)</span><strong><bdi><?= e($fmtMb($gc['totals']['supersededBytes'])) ?></bdi> MB</strong></div>
  <div class="row"><span>الملفات المكررة فعليًا</span><strong><bdi><?= e($fmtMb($gc['totals']['duplicateBytes'])) ?></bdi> MB</strong></div>
  <div class="row"><span>الملفات المؤقتة المتروكة</span><strong><bdi><?= e($fmtMb($gc['totals']['temporaryBytes'])) ?></bdi> MB</strong></div>
  <div class="row"><span>المساحة القابلة للتحرير الآن</span><strong><bdi><?= e($fmtMb($gc['totals']['reclaimableBytes'])) ?></bdi> MB</strong></div>
  <div class="row"><span>ملفات بلا سجل في قاعدة البيانات</span><strong><bdi><?= e($gc['totals']['orphanBytes'] > 0 ? $fmtMb($gc['totals']['orphanBytes']) . ' MB' : 'لا شيء') ?></bdi></strong></div>
  <div class="row"><span>محفوظ في الحجر (قابل للاستعادة)</span><strong><bdi><?= e($fmtMb($gc['totals']['quarantineBytes'])) ?></bdi> MB</strong></div>
  <div class="row"><span>المساحة الحرة على الاستضافة</span><strong><bdi><?= e($fmtMb($gc['freeBytes'])) ?></bdi> MB</strong></div>
  <form method="post"><?php controls('academy_gc_scan'); ?><button class="quiet">فحص التخزين</button></form>
  <form method="post"><?php controls('academy_gc_preview'); ?><button class="quiet">معاينة التنظيف</button></form>
  <?php if ($isOwner): ?>
  <form method="post">
    <?php controls('academy_gc_apply'); ?>
    <label class="check"><input type="checkbox" name="academy_confirm" value="yes"> أؤكد تنظيف التخزين الآمن (لا يُحذف أي محتوى مستخدم)</label>
    <button class="primary">تنظيف آمن</button>
  </form>
  <p class="hint">التنظيف لا يعمل أثناء استيراد أو رفع أو تنزيل جارٍ، ويُوقف نفسه عند أول اختلاف في البصمة.</p>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>سجل عمليات التنظيف</h2>
  <?php if (!$gcRuns): ?><p>لا عمليات تنظيف بعد.</p><?php endif; ?>
  <?php foreach ($gcRuns as $run): ?>
    <div class="row">
      <span><bdi><?= e($run['id']) ?></bdi> · <?= e($run['mode']) ?> · <?= e($run['status']) ?> · <?= e(date('Y-m-d H:i', (int) $run['created_at'])) ?> · <?= e($run['actor']) ?></span>
      <span>عمليات <bdi><?= e($run['actions']) ?></bdi> · حُرر <bdi><?= e($fmtMb((int) $run['bytes_saved'])) ?></bdi> MB<?= $run['restorable'] > 0 ? ' · قابل للاستعادة ' . e($run['restorable']) : '' ?></span>
    </div>
    <?php if ($isOwner && (int) $run['restorable'] > 0): ?>
    <form method="post" class="row">
      <?php controls('academy_gc_restore'); ?><input type="hidden" name="run" value="<?= e($run['id']) ?>">
      <label class="check"><input type="checkbox" name="academy_confirm" value="yes"> استعادة ملفات هذه العملية</label>
      <button class="quiet">استعادة</button>
    </form>
    <?php endif; ?>
  <?php endforeach; ?>
</section>
<?php endif; ?>
