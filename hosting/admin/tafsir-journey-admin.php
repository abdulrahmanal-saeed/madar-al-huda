<?php
declare(strict_types=1);

require_once __DIR__ . '/tafsir-journey-import.php';

function qtjAdminEnabled(): bool
{
    return getenv('MADAR_TAFSIR_JOURNEY_ADMIN') === '1';
}

function qtjUploadedPackage(array $files): array
{
    $payload = [];
    $bytes = 0;
    foreach (['qtj_manifest', 'qtj_drafts', 'qtj_audit'] as $field) {
        $upload = $files[$field] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
            throw new InvalidArgumentException('ارفع ملف JSON صالحًا لكل حقل.');
        }
        $size = filesize($upload['tmp_name']);
        if ($size === false || $size > QTJ_IMPORT_MAX_BYTES - $bytes) {
            throw new InvalidArgumentException('تجاوزت الحزمة الحجم المسموح.');
        }
        $content = file_get_contents($upload['tmp_name']);
        if ($content === false) {
            throw new InvalidArgumentException('تعذّرت قراءة ملف الحزمة.');
        }
        $bytes += $size;
        $payload[] = $content;
    }
    return qtjReadImport(...$payload);
}

function qtjAdminAction(PDO $db, array $user, string $action): array
{
    if (!qtjAdminEnabled() || ($user['role'] ?? null) !== 'owner') {
        throw new InvalidArgumentException('هذا الإجراء متاح لمالك الموقع في المعاينة فقط.');
    }
    $actor = 'user:' . (int) $user['id'];
    if ($action === 'qtj_rollback') {
        if (field('owner_confirmed') !== 'yes' || preg_match('/^[a-f0-9]{64}$/D', field('digest')) !== 1) {
            throw new InvalidArgumentException('يتطلب التراجع تأكيد المالك وبصمة الاستيراد.');
        }
        return ['restored' => qtjRollbackImport($db, field('digest'), $actor)];
    }
    if (!in_array($action, ['qtj_preview', 'qtj_commit'], true)) {
        throw new InvalidArgumentException('إجراء غير صالح لختمة التفسير.');
    }
    $package = qtjUploadedPackage($_FILES);
    $approved = getenv('MADAR_TAFSIR_JOURNEY_IMPORT_SHA256') ?: null;
    // Human dashboard accounts and MCP keys have separate confirmation namespaces.
    $confirmationOwner = -(int) $user['id'];
    if ($action === 'qtj_commit') {
        return qtjCommitImport($db, $package, $confirmationOwner, $actor, $approved,
            field('confirmation'), field('owner_confirmed') === 'yes');
    }
    $preview = qtjPreviewImport($db, $package, $confirmationOwner, $approved);
    $sample = $package['rows'][0] ?? null;
    if ($sample !== null && $package['invalid'] === []) {
        $preview['sample'] = ['id' => $sample['id'],
            'documents' => array_values(array_filter(qtjReadJson($sample['body'])['documents'],
                static fn (array $doc): bool => in_array($doc['kind'], [2, 3, 5], true)))];
    }
    return $preview;
}

function qtjAdminView(PDO $db, ?array $preview): void
{
    qtjMigrate($db);
    $heads = qtjStoredHeads($db);
    $drafts = count(array_filter($heads, static fn (array $head): bool => (int) $head['revision'] > 0));
    $imports = $db->query('SELECT package_id, digest, actor, committed_at, rolled_back_at
        FROM qtj_imports ORDER BY committed_at DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    $mushaf = qtjMushaf();
    ?>
    <h2>رحلة مع القرآن — ختمة التفسير</h2>
    <p><?= QTJ_TOTAL_UNITS ?> وحدة · <?= QTJ_TOTAL_JUZ ?> جزءًا · <?= QTJ_TOTAL_VERSES ?> آية · <?= $drafts ?> مسودة خاصة</p>
    <h3>فهرس الوحدات</h3>
    <?php foreach (array_chunk($mushaf['units'], 4) as $index => $juz): ?>
      <details>
        <summary>الجزء <?= $index + 1 ?></summary>
        <ul>
          <?php foreach ($juz as $row): ?>
            <li><bdi><?= e($row['id']) ?></bdi>
              <?php foreach ($row['ranges'] as $range): ?>
                <span><?= e($mushaf['surahs'][$range['surah']]['ar']) ?>
                  <bdi><?= $range['from'] ?>–<?= $range['to'] ?></bdi></span>
              <?php endforeach ?>
            </li>
          <?php endforeach ?>
        </ul>
      </details>
    <?php endforeach ?>
    <h3>معاينة حزمة الاستيراد</h3>
    <form method="post" enctype="multipart/form-data">
      <?php controls('qtj_preview'); ?>
      <label>ملف البيان <input type="file" name="qtj_manifest" accept=".json,application/json" required></label>
      <label>ملف الوحدات <input type="file" name="qtj_drafts" accept=".json,application/json" required></label>
      <label>تقرير المصادر <input type="file" name="qtj_audit" accept=".json,application/json" required></label>
      <button>فحص الحزمة</button>
    </form>
    <?php if (isset($preview['digest'])): ?>
      <h4>نتيجة المعاينة</h4>
      <p><bdi><?= e($preview['digest']) ?></bdi></p>
      <p>إنشاء <?= $preview['counts']['created'] ?> · تحديث <?= $preview['counts']['updated'] ?>
        · بلا تغيير <?= $preview['counts']['unchanged'] ?> · تعارض <?= $preview['counts']['conflicts'] ?>
        · أخطاء <?= count($preview['invalid']) ?></p>
      <p>إحالات معلّقة <?= $preview['warnings']['unresolvedLookups'] ?>
        · موارد معلّقة <?= $preview['warnings']['unresolvedResources'] ?>
        · تحذيرات المصادر <?= $preview['warnings']['sourceWarnings'] ?></p>
      <?php if ($preview['blocked']): ?><p role="status">استيراد هذه الحزمة محجوب.</p><?php endif ?>
      <?php if ($preview['invalid'] !== []): ?>
        <ul>
          <?php foreach ($preview['invalid'] as $item): ?>
            <li><bdi><?= e(($item['unitId'] ?? '') . ' ' . $item['code']) ?></bdi></li>
          <?php endforeach ?>
        </ul>
      <?php endif ?>
      <?php if (isset($preview['sample'])): ?>
        <h4>عينة النصوص الأصلية <bdi><?= e($preview['sample']['id']) ?></bdi></h4>
        <?php foreach ($preview['sample']['documents'] as $doc): ?>
          <details>
            <summary><?= e($doc['title']) ?></summary>
            <div dir="auto" class="tafsir-journey-original"><?= nl2br(e($doc['plainText']), false) ?></div>
          </details>
        <?php endforeach ?>
      <?php endif ?>
      <?php if (isset($preview['confirmation'])): ?>
        <form method="post" enctype="multipart/form-data">
          <?php controls('qtj_commit'); ?>
          <input type="hidden" name="confirmation" value="<?= e($preview['confirmation']) ?>">
          <label>ملف البيان <input type="file" name="qtj_manifest" accept=".json,application/json" required></label>
          <label>ملف الوحدات <input type="file" name="qtj_drafts" accept=".json,application/json" required></label>
          <label>تقرير المصادر <input type="file" name="qtj_audit" accept=".json,application/json" required></label>
          <label><input type="checkbox" name="owner_confirmed" value="yes" required> أؤكد حفظ هذه النسخة كمسودة خاصة</label>
          <button>حفظ المسودة</button>
        </form>
      <?php endif ?>
    <?php endif ?>
    <?php if ($imports !== []): ?>
      <h3>سجل الاستيراد</h3>
      <ul>
        <?php foreach ($imports as $import): ?>
          <li>
            <bdi><?= e($import['package_id']) ?></bdi> ·
            <time datetime="<?= gmdate(DATE_ATOM, (int) $import['committed_at']) ?>"><?= gmdate('Y-m-d H:i', (int) $import['committed_at']) ?> UTC</time>
            <?php if ($import['rolled_back_at'] === null): ?>
              <form method="post">
                <?php controls('qtj_rollback'); ?>
                <input type="hidden" name="digest" value="<?= e($import['digest']) ?>">
                <label><input type="checkbox" name="owner_confirmed" value="yes" required> أؤكد استعادة المسودات السابقة</label>
                <button>تراجع عن الاستيراد</button>
              </form>
            <?php else: ?>
              <span>تم التراجع</span>
            <?php endif ?>
          </li>
        <?php endforeach ?>
      </ul>
    <?php endif ?>
    <?php
}
