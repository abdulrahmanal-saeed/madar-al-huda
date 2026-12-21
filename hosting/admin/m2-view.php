<?php
declare(strict_types=1);
require_once __DIR__ . '/m2-design-view.php';
require_once __DIR__ . '/m2-workspace-view.php';

/*
 * M2 administration pages. All pages are rendered only when MADAR_M2=1 and
 * only show draft actions. No control here publishes or activates a theme.
 */

function m2ViewDate(?int $at): string
{
    return $at ? date('Y-m-d H:i', $at) : '—';
}

function m2RegistryView(PDO $db, array $user): void
{
    $overview = m2RegistryOverview($db, $user);
    $savedList = m2RegistrySavedFilters($db, $user);
    $savedName = is_string($_GET['saved'] ?? null) ? $_GET['saved'] : '';
    $savedFilters = [];
    foreach ($savedList as $saved) if ($saved['name'] === $savedName) { $savedFilters = $saved['filters']; break; }
    $filters = [
        'q' => $savedFilters['q'] ?? '',
        'type' => $savedFilters['type'] ?? '',
        'status' => $savedFilters['status'] ?? '',
        'review' => $savedFilters['review'] ?? '',
        'orphan' => !empty($savedFilters['orphan']),
        'queue' => $savedFilters['queue'] ?? '',
        'media' => $savedFilters['media'] ?? '',
        'language' => $savedFilters['language'] ?? '',
        'section' => $savedFilters['section'] ?? '',
    ];
    foreach (['q','type','status','review','queue','media','language'] as $key) {
        if (is_string($_GET[$key] ?? null) && $_GET[$key] !== '') $filters[$key] = trim($_GET[$key]);
    }
    if (is_string($_GET['content_section'] ?? null) && $_GET['content_section'] !== '') $filters['section'] = trim($_GET['content_section']);
    if (array_key_exists('orphan', $_GET)) $filters['orphan'] = !empty($_GET['orphan']);
    $offset = is_scalar($_GET['offset'] ?? null) ? max(0, (int) $_GET['offset']) : 0;
    $list = m2RegistryList($db, $user, $filters, 50, $offset);
    $fmt = static fn ($value): string => $value === null ? '—' : m2Number((string) $value);
    $queryBase = ['section' => 'cms_registry'] + array_filter($filters, static fn ($v): bool => $v !== '' && $v !== false);
    ?>
    <section class="panel m2-registry">
      <h2><?= e(m2L('السجل الإداري الموحد', 'Unified administrative registry')) ?></h2>
      <p><?= e(m2L('فهرس مركزي فوق المصادر القائمة؛ لا ينسخ النصوص ولا يغيّر حالة النشر. ملكية المصادر إدارية فقط، والتحرير داخل M2 يظل منفصلًا عنها.', 'A central index over existing stores; it never copies source text or changes publication state. Source ownership is administrative only; M2 editability stays separate.')) ?></p>
      <div class="m2-stats">
        <div><strong><?= e(m2Number((string) $overview['counts']['totalRecords'])) ?></strong><span><?= e(m2L('سجلًا', 'records')) ?></span></div>
        <div><strong><?= e(m2Number((string) $overview['counts']['types'])) ?></strong><span><?= e(m2L('نوعًا مسجلًا', 'registered types')) ?></span></div>
        <div><strong><?= e(m2Number((string) $overview['counts']['aliases'])) ?></strong><span><?= e(m2L('اسمًا بديلًا', 'aliases')) ?></span></div>
        <div><strong><?= e(m2Number((string) $overview['libraryRevision'])) ?></strong><span><?= e(m2L('مراجعة المكتبة', 'library revision')) ?></span></div>
        <div><strong><?= e(m2Number((string) $overview['publicationCount'])) ?></strong><span><?= e(m2L('نسخة منشورة محفوظة', 'published revisions')) ?></span></div>
      </div>
      <?php if (($overview['relationshipState'] ?? 'available') !== 'available'): ?>
        <p class="alert warn" role="alert"><?= e(m2L('مخزن العلاقات غير متاح حاليًا؛ لا تُحسب العناصر اليتيمة ولا يُسمح بفلتر اليتامى حتى يعود التحميل.', 'Relationship store unavailable: orphans are not computed and the orphan filter is refused until loading succeeds.')) ?></p>
      <?php endif; ?>
      <?php $mr = $overview['mediaRegistry'] ?? []; ?>
      <p class="hint"><?= e(m2L('سجل الوسائط', 'Media registry')) ?>:
        <?php if (!empty($mr['available'])): ?>
          <?= e(m2L('سجلات بوسائط', 'records with media')) ?>: <?= e($fmt($mr['catalogRecordsWithMedia'] ?? 0)) ?> ·
          <?= e(m2L('مراجع وسائط المكتبة', 'library media references')) ?>: <?= e($fmt($mr['totalLibraryReferences'] ?? 0)) ?> ·
          <?= e(implode(' · ', array_keys($mr['sources'] ?? []))) ?>
        <?php else: ?><?= e($mr['reason'] ?? m2L('سجل الوسائط غير متاح.', 'Media registry unavailable.')) ?><?php endif; ?>
      </p>
      <p><a class="button quiet" href="./?section=cms_registry&amp;queue=review"><?= e(m2L('طابور المراجعة', 'Review queue')) ?></a></p>
    </section>
    <section class="panel">
      <h2><?= e(m2L('الأنواع والمسؤولون والتبعيات', 'Types, owners and dependencies')) ?></h2>
      <div class="m2-table-wrap">
      <table class="m2-table">
        <thead><tr>
          <th><?= e(m2L('النوع', 'Type')) ?></th><th><?= e(m2L('المصدر/الملكية الإدارية/التحرير', 'Source / administrative owner / editability')) ?></th>
          <th><?= e(m2L('النشر', 'Publication')) ?></th><th><?= e(m2L('المراجعة', 'Review')) ?></th>
          <th><?= e(m2L('أسماء بديلة', 'Aliases')) ?></th><th><?= e(m2L('وسائط', 'Media')) ?></th>
          <th><?= e(m2L('اتجاه العلاقات', 'Relationship direction')) ?></th><th><?= e(m2L('معلّقة', 'Unresolved')) ?></th>
          <th><?= e(m2L('مجال متخصص', 'Specialized admin')) ?></th><th><?= e(m2L('الإجراءات المسموحة/الممنوعة', 'Allowed / blocked actions')) ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($overview['types'] as $t): $owner = $t['owner']; ?>
          <tr>
            <td><a href="./?section=cms_registry&amp;type=<?= e($t['contentType']) ?>"><strong><?= e($t['label']['ar'] ?? $t['contentType']) ?></strong></a><br><bdi><?= e($t['contentType']) ?></bdi></td>
            <td><?= e($t['source']) ?><br><span class="badge <?= ($owner['status'] ?? '') === 'verified_owner' ? 'published' : 'warn' ?>"><?= e($owner['status'] ?? 'unknown') ?></span>
              <br><small><?= e($owner['owner_name'] ?? m2L('المسؤول غير موثق', 'Owner unverified')) ?></small>
              <br><span class="badge <?= !empty($t['contentEditable']) ? 'published' : 'muted' ?>"><?= e(!empty($t['contentEditable']) ? m2L('تحرير M2 متاح', 'M2 editable') : m2L('تحرير M2 معطّل', 'M2 read only')) ?></span>
              <br><small><?= e($t['editabilityReason'] ?? '') ?></small></td>
            <td><?= e(m2Number((string) $t['published'])) ?> / <?= e(m2Number((string) $t['total'])) ?><br><small><?= e(m2L('مسودة', 'draft')) ?>: <?= e(m2Number((string) $t['draft'])) ?></small></td>
            <td><?= e(m2Number((string) $t['reviewed'])) ?> / <?= e(m2Number((string) $t['total'])) ?></td>
            <td><?= e(m2Number((string) $t['aliases'])) ?></td>
            <td><?= e(m2Number((string) $t['media'])) ?></td>
            <td><?= $t['outgoing'] === null ? e(m2L('غير متاح', 'unavailable')) : e(m2L('صادر', 'out')) . ': ' . e(m2Number((string) $t['outgoing'])) . ' · ' . e(m2L('وارد', 'in')) . ': ' . e(m2Number((string) $t['incoming'])) ?></td>
            <td><?= e($fmt($t['dependencies'] ?? null)) ?></td>
            <td><a href="./?section=<?= e((string) ($t['adminSection'] ?? 'catalog')) ?>"><?= e((string) ($t['adminSection'] ?? 'catalog')) ?></a></td>
            <td>
              <?php foreach (($t['blockedActions'] ?? []) as $blockedAction => $reason): ?>
                <span class="badge muted" title="<?= e((string) $reason) ?>"><?= e($blockedAction) ?>: <?= e(m2L('ممنوع', 'blocked')) ?></span>
              <?php endforeach; ?>
              <?php if ($t['allowedActions']['edit']): ?><a class="badge published" href="./?section=workspace"><?= e(m2L('تحرير', 'edit')) ?></a><?php endif; ?>
              <?php if ($t['allowedActions']['layout_import']): ?><a class="badge published" href="./?section=library_sections"><?= e(m2L('تخطيط', 'layout')) ?></a><?php endif; ?>
              <?php if ($t['allowedActions']['archive']): ?><span class="badge"><?= e(m2L('أرشفة', 'archive')) ?></span><?php endif; ?>
              <?php if ($t['allowedActions']['export']): ?><span class="badge"><?= e(m2L('تصدير', 'export')) ?></span><?php endif; ?>
              <?php if (!$t['allowedActions']['edit'] && empty($t['blockedActions'])): ?><span class="badge muted"><?= e(m2L('للقراءة فقط', 'read only')) ?></span><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </section>
    <section class="panel">
      <h2><?= e(m2L('بحث وتصفية وفلاتر محفوظة', 'Search, filters and saved filters')) ?></h2>
      <form method="get" action="./" class="m2-filters">
        <input type="hidden" name="section" value="cms_registry">
        <label><?= e(m2L('بحث', 'Search')) ?><input type="search" name="q" value="<?= e((string) $filters['q']) ?>"></label>
        <label><?= e(m2L('النوع', 'Type')) ?><select name="type"><option value=""><?= e(m2L('الكل', 'All')) ?></option>
          <?php foreach (catalogTypes() as $type => $def): ?><option value="<?= e($type) ?>" <?= $filters['type'] === $type ? 'selected' : '' ?>><?= e($def['label']['ar'] ?? $type) ?></option><?php endforeach; ?>
        </select></label>
        <label><?= e(m2L('حالة النشر', 'Publication')) ?><select name="status"><option value=""><?= e(m2L('الكل', 'All')) ?></option>
          <?php foreach (CATALOG_PUBLICATION_STATUSES as $s): ?><option value="<?= e($s) ?>" <?= $filters['status'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
        </select></label>
        <label><?= e(m2L('المراجعة', 'Review')) ?><select name="review"><option value=""><?= e(m2L('الكل', 'All')) ?></option>
          <?php foreach (CATALOG_REVIEW_STATUSES as $s): ?><option value="<?= e($s) ?>" <?= $filters['review'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
        </select></label>
        <label><?= e(m2L('الوسائط', 'Media')) ?><select name="media"><option value=""><?= e(m2L('الكل', 'All')) ?></option>
          <?php foreach (['audio','video','text'] as $m): ?><option value="<?= e($m) ?>" <?= $filters['media'] === $m ? 'selected' : '' ?>><?= e($m) ?></option><?php endforeach; ?>
        </select></label>
        <label><?= e(m2L('اللغة', 'Language')) ?><select name="language"><option value=""><?= e(m2L('الكل', 'All')) ?></option>
          <?php foreach (['ar','en'] as $l): ?><option value="<?= e($l) ?>" <?= $filters['language'] === $l ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
        </select></label>
        <label><?= e(m2L('قسم المحتوى', 'Content section')) ?><input name="content_section" value="<?= e((string) ($filters['section'] ?? '')) ?>" dir="ltr"></label>
        <label class="check"><input type="checkbox" name="orphan" value="1" <?= $filters['orphan'] ? 'checked' : '' ?>><?= e(m2L('بدون علاقات فقط', 'Orphans only')) ?></label>
        <?php if ($filters['queue'] === 'review'): ?><input type="hidden" name="queue" value="review"><?php endif; ?>
        <button class="primary"><?= e(m2L('تصفية', 'Filter')) ?></button>
      </form>
      <form method="post" class="m2-form-grid">
        <?php controls('m2_registry_filter_save'); ?>
        <input type="hidden" name="q" value="<?= e((string) $filters['q']) ?>">
        <input type="hidden" name="type" value="<?= e((string) $filters['type']) ?>">
        <input type="hidden" name="status" value="<?= e((string) $filters['status']) ?>">
        <input type="hidden" name="review" value="<?= e((string) $filters['review']) ?>">
        <input type="hidden" name="queue" value="<?= e((string) $filters['queue']) ?>">
        <input type="hidden" name="media" value="<?= e((string) $filters['media']) ?>">
        <input type="hidden" name="language" value="<?= e((string) $filters['language']) ?>">
        <input type="hidden" name="section" value="<?= e((string) $filters['section']) ?>">
        <?php if ($filters['orphan']): ?><input type="hidden" name="orphan" value="1"><?php endif; ?>
        <label><?= e(m2L('اسم الفلتر المحفوظ', 'Saved filter name')) ?><input name="filter_name" maxlength="60" required></label>
        <button class="quiet"><?= e(m2L('حفظ الفلاتر الحالية', 'Save current filters')) ?></button>
      </form>
      <?php if ($savedList !== []): ?>
        <div class="m2-saved-filters">
          <?php foreach ($savedList as $saved): ?>
            <a class="button quiet" href="./?section=cms_registry&amp;saved=<?= e(rawurlencode($saved['name'])) ?>"><?= e($saved['name']) ?></a>
            <form method="post" class="inline"><?php controls('m2_registry_filter_delete'); ?><input type="hidden" name="filter_name" value="<?= e($saved['name']) ?>"><button class="quiet danger"><?= e(m2L('حذف', 'Delete')) ?></button></form>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <p><?= e(m2L('المعروض', 'Shown')) ?>: <?= e(m2Number((string) ($list['shown'] ?? count($list['items'])))) ?>
        <?php if ($list['total'] !== null): ?> · <?= e(m2L('الإجمالي', 'Total')) ?>: <?= e(m2Number((string) $list['total'])) ?><?php else: ?> · <?= e(m2L('توجد نتائج إضافية', 'More results available')) ?><?php endif; ?>
        <?php if ($filters['queue'] === 'review'): ?> · <?= e(m2L('طابور المراجعة', 'review queue')) ?><?php endif; ?>
      </p>
      <?php if (($list['relationshipState'] ?? 'available') !== 'available'): ?>
        <p class="alert warn" role="alert"><?= e(m2L('تحميل العلاقات غير متاح: حالة اليتيم غير معروفة وليست «يتيمًا».', 'Relationship load unavailable: orphan state is unknown, not a true orphan.')) ?></p>
      <?php endif; ?>
      <div class="m2-table-wrap">
      <table class="m2-table">
        <thead><tr><th><?= e(m2L('العنوان', 'Title')) ?></th><th><?= e(m2L('النوع', 'Type')) ?></th><th><?= e(m2L('النشر', 'Publication')) ?></th><th><?= e(m2L('المراجعة', 'Review')) ?></th><th><?= e(m2L('أسماء بديلة', 'Aliases')) ?></th><th><?= e(m2L('اتجاه', 'Direction')) ?></th><th><?= e(m2L('وسائط/تبعيات', 'Media / dependencies')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($list['items'] as $item): ?>
          <tr>
            <td><strong><?= e($item['title']['ar'] ?? $item['canonicalId']) ?></strong><br><bdi><?= e($item['canonicalId']) ?></bdi></td>
            <td><?= e($item['contentType']) ?><br><small><?= e($item['owner']['owner_name'] ?? '') ?></small></td>
            <td><span class="badge <?= ($item['publicationStatus'] ?? '') === 'published' ? 'published' : 'warn' ?>"><?= e((string) ($item['publicationStatus'] ?? 'unknown')) ?></span></td>
            <td><?= e((string) ($item['scientificReviewStatus'] ?? 'not_reviewed')) ?></td>
            <td><?= $item['aliases'] === [] ? '—' : e(implode('، ', $item['aliases'])) ?></td>
            <td><?php if ($item['relationshipState'] === 'available'): ?><?= e(m2L('صادر', 'out')) ?>: <?= e(m2Number((string) $item['outgoing'])) ?> · <?= e(m2L('وارد', 'in')) ?>: <?= e(m2Number((string) $item['incoming'])) ?>
                <?= $item['orphan'] === true ? '<span class="badge">' . e(m2L('يتيم', 'orphan')) . '</span>' : '' ?><?php else: ?><span class="badge warn"><?= e(m2L('تحميل العلاقات غير متاح', 'relationship load unavailable')) ?></span><?php endif; ?></td>
            <td><?php $mref = $item['mediaReferences'] ?? []; ?>
              <?= e(m2L('وسائط', 'media')) ?>: <?= !empty($mref['hasMedia']) ? e(implode('، ', array_map('strval', $mref['availableMedia'] ?? [])) ?: m2L('مرجع', 'reference')) : '—' ?>
              <?php if ($item['unresolved'] === true): ?><br><span class="badge warn"><?= e(m2L('مرجع معلّق', 'unresolved')) ?></span><?php endif; ?>
              <?php if (($item['actions']['edit'] ?? false) === false): ?><br><small><?= e($item['editabilityReason'] ?? '') ?></small><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <p>
        <?php if ($offset > 0): ?><a class="button quiet" href="./?<?= e(http_build_query($queryBase + ['offset' => max(0, $offset - 50)])) ?>"><?= e(m2L('السابق', 'Previous')) ?></a><?php endif; ?>
        <?php if (!empty($list['hasMore'])): ?><a class="button quiet" href="./?<?= e(http_build_query($queryBase + ['offset' => $offset + 50])) ?>"><?= e(m2L('التالي', 'Next')) ?></a><?php endif; ?>
      </p>
      <?php if ($list['items'] === []): ?><p><?= e(m2L('لا نتائج.', 'No results.')) ?></p><?php endif; ?>
    </section>
    <?php
}

function m2BulkView(PDO $db, array $user, array $viewData = []): void
{
    $articles = m2WorkspaceList($db);
    $categories = articleCategories(json_decode((string) library($db)['draft'], true, 64, JSON_THROW_ON_ERROR));
    $preview = $viewData['bulk_preview'] ?? null;
    m2Tables($db);
    $jobs = $db->query('SELECT * FROM m2_bulk_jobs ORDER BY created_at DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <section class="panel">
      <h2><?= e(m2L('العمليات الجماعية والاستيراد والتصدير', 'Bulk operations, import and export')) ?></h2>
      <p><?= e(m2L('كل عملية لها معاينة قبل التنفيذ ونتيجة مستقلة لكل عنصر وإعادة محاولة للفاشل فقط دون إعادة تطبيق الناجح. لا تُنشر أي مسودة.', 'Every batch is previewed first, reports per-item outcomes and retries failed items only without re-applying successes. Nothing is published.')) ?></p>
      <p>
        <a class="button quiet" href="./?section=bulk_center&amp;m2_bulk_export=rights"><?= e(m2L('تصدير JSON مع تصفية الحقوق', 'Rights-filtered JSON export')) ?></a>
        <?php if (allowedAction($user, 'm2_bulk_export_all', 'bulk_center')): ?>
          <a class="button quiet" href="./?section=bulk_center&amp;m2_bulk_export=all"><?= e(m2L('تصدير كل المسودات (المالك فقط)', 'Export all drafts (owner only)')) ?></a>
        <?php else: ?><span class="badge muted"><?= e(m2L('تصدير كل المسودات مقصور على المالك', 'Export all drafts is owner-only')) ?></span><?php endif; ?>
      </p>
    </section>
    <section class="panel">
      <h2><?= e(m2L('معاينة دفعة مقالات', 'Preview article batch')) ?></h2>
      <form method="post">
        <?php controls('m2_bulk_preview'); ?>
        <input type="hidden" name="bulk_mode" value="articles">
        <div class="m2-bulk-list">
          <?php foreach ($articles as $article): ?>
            <label class="check"><input type="checkbox" name="selected[]" value="<?= e($article['id']) ?>"> <?= e($article['title']['ar'] ?? $article['id']) ?> <bdi dir="ltr">(<?= e($article['id']) ?>)</bdi></label>
          <?php endforeach; ?>
        </div>
        <div class="m2-form-grid">
          <label><?= e(m2L('العملية', 'Action')) ?><select name="bulk_action">
            <option value="archive"><?= e(m2L('أرشفة إلى سلة المحذوفات', 'Archive to recycle bin')) ?></option>
            <option value="category"><?= e(m2L('تعيين التصنيف', 'Set category')) ?></option>
            <option value="tag"><?= e(m2L('إضافة وسم', 'Add tag')) ?></option>
          </select></label>
          <label><?= e(m2L('التصنيف', 'Category')) ?><select name="category_id"><option value="">—</option><?php foreach ($categories as $cat): $catTitle = m2CurrentAdminLang() === 'en' ? ($cat['title']['en'] ?? $cat['id']) : ($cat['title']['ar'] ?? $cat['id']); ?><option value="<?= e($cat['id']) ?>"><?= e($catTitle) ?></option><?php endforeach; ?></select></label>
          <label><?= e(m2L('الوسم', 'Tag')) ?><input name="tag" dir="auto" maxlength="200"></label>
        </div>
        <button class="primary"><?= e(m2L('فحص الدفعة (Dry Run)', 'Dry-run preview')) ?></button>
      </form>
    </section>
    <section class="panel">
      <h2><?= e(m2L('استيراد تحديثات مقالات', 'Import article updates')) ?></h2>
      <form method="post">
        <?php controls('m2_bulk_preview'); ?>
        <input type="hidden" name="bulk_mode" value="import">
        <label><?= e(m2L('حزمة madar-content-export/1 من نفس زر التصدير؛ إنشاء أو تحديث لكل عنصر مع معاينة مستقلة.', 'madar-content-export/1 bundle from the same export button; create or update classified per item with independent preview.')) ?><textarea name="bulk_json" dir="ltr" rows="8" placeholder='{"schemaVersion":2,"kind":"madar-content-export/1","contentType":"article","categories":[{"id":"category-id","title":{"ar":"…","en":"…"},"order":0,"visible":true}],"items":[{"id":"article-id","categoryId":"category-id","title":{"ar":"…","en":"…"}}]}'></textarea></label>
        <label><?= e(m2L('حل تعارض التصنيفات الموجود ببيانات مختلفة', 'Category conflict resolution for an existing ID with different metadata')) ?><select name="category_policy">
          <option value="block"><?= e(m2L('إيقاف حتى اختيار حل صريح (الافتراضي الآمن)', 'Block until an explicit resolution is chosen (safe default)')) ?></option>
          <option value="keep"><?= e(m2L('الإبقاء على التصنيف الحالي دون كتابة فوقه', 'Keep the existing category without overwrite')) ?></option>
          <option value="update"><?= e(m2L('استخدام بيانات التصنيف المستوردة وتحديث الحالي', 'Use imported category metadata and update existing')) ?></option>
        </select></label>
        <button class="primary"><?= e(m2L('معاينة الاستيراد', 'Preview import')) ?></button>
      </form>
    </section>
    <?php if ($preview !== null): $job = m2BulkJob($db, (string) $preview['jobId']); ?>
    <section class="panel">
      <h2><?= e(m2L('نتيجة المعاينة', 'Preview result')) ?> · <bdi><?= e($preview['jobId']) ?></bdi></h2>
      <p class="m2-bulk-preview-total">
        <span class="badge"><?= e(m2L('إجمالي السجلات', 'Total records')) ?>: <?= e(m2Number((string) ($preview['totalRecords'] ?? count($preview['items'])))) ?></span>
        <span class="badge"><?= e(m2L('عدد الدفعات/الشرائح', 'Batches/chunks')) ?>: <?= e(m2Number((string) count($preview['batches'] ?? []))) ?></span>
        <?php if (!empty($preview['format'])): ?><span class="badge muted"><?= e((string) $preview['format']) ?></span><?php endif; ?>
      </p>
      <p><?= e(m2L('جاهز', 'ready')) ?>: <?= e((string) $preview['counts']['ready']) ?> · <?= e(m2L('غير صالح', 'invalid')) ?>: <?= e((string) $preview['counts']['invalid']) ?> · <?= e(m2L('بلا تغيير', 'unchanged')) ?>: <?= e((string) $preview['counts']['unchanged']) ?></p>
      <?php if (is_array($preview['categories'] ?? null)): $catCounts = $preview['categories']['counts']; $catLabels = ['new' => m2L('جديد','new'), 'existing' => m2L('موجود','existing'), 'unchanged' => m2L('بلا تغيير','unchanged'), 'conflicting' => m2L('متعارض','conflicting'), 'invalid' => m2L('غير صالح','invalid')]; ?>
      <div class="m2-category-preview">
        <h3><?= e(m2L('تبعيات التصنيفات', 'Category dependencies')) ?> · <?= e(m2L('السياسة', 'policy')) ?>: <bdi><?= e((string) $preview['categories']['policy']) ?></bdi></h3>
        <p class="m2-category-counts">
          <?php foreach ($catLabels as $key => $label): ?><span class="badge <?= in_array($key, ['conflicting','invalid'], true) && ($catCounts[$key] ?? 0) > 0 ? 'warn' : 'muted' ?>"><?= e($label) ?>: <?= e(m2Number((string) ($catCounts[$key] ?? 0))) ?></span><?php endforeach; ?>
        </p>
        <?php if (!empty($preview['categories']['items'])): ?>
        <div class="m2-table-wrap"><table class="m2-table"><thead><tr><th><?= e(m2L('التصنيف', 'Category')) ?></th><th><?= e(m2L('الحالة', 'Status')) ?></th><th><?= e(m2L('الإجراء', 'Action')) ?></th><th><?= e(m2L('التفصيل', 'Detail')) ?></th></tr></thead><tbody>
        <?php foreach ($preview['categories']['items'] as $cat): ?><tr><td><bdi><?= e((string) $cat['id']) ?></bdi></td><td><span class="badge <?= in_array($cat['status'], ['conflicting','invalid'], true) ? 'warn' : 'muted' ?>"><?= e($catLabels[$cat['status']] ?? (string) $cat['status']) ?></span></td><td><bdi><?= e((string) $cat['action']) ?></bdi></td><td><?= e((string) $cat['detail']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php else: ?><p class="empty-state"><?= e(m2L('لا توجد تبعيات تصنيف في الحزمة.', 'No category dependencies in this bundle.')) ?></p><?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if (!empty($preview['batches'])): ?>
      <div class="m2-batch-summary m2-table-wrap"><table class="m2-table"><thead><tr><th><?= e(m2L('الدفعة', 'Batch')) ?></th><th><?= e(m2L('العناصر', 'Items')) ?></th><th><?= e(m2L('جاهز', 'Ready')) ?></th><th><?= e(m2L('غير صالح', 'Invalid')) ?></th><th><?= e(m2L('بلا تغيير', 'Unchanged')) ?></th></tr></thead><tbody>
      <?php foreach ($preview['batches'] as $batch): ?><tr><td><bdi><?= e((string) (($batch['index'] ?? 0) + 1)) ?></bdi></td><td><?= e(m2Number((string) ($batch['itemCount'] ?? 0))) ?></td><td><?= e(m2Number((string) ($batch['ready'] ?? 0))) ?></td><td><?= e(m2Number((string) ($batch['invalid'] ?? 0))) ?></td><td><?= e(m2Number((string) ($batch['unchanged'] ?? 0))) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
      <details class="m2-bulk-preview-items" <?= count($preview['items']) <= 100 ? 'open' : '' ?>><summary><?= e(m2L('عرض نتائج العناصر', 'Show item results')) ?> (<?= e(m2Number((string) count($preview['items']))) ?>)</summary>
      <div class="m2-table-wrap"><table class="m2-table"><thead><tr><th><?= e(m2L('العنصر', 'Item')) ?></th><th><?= e(m2L('الوضع', 'Mode')) ?></th><th><?= e(m2L('الحالة', 'Status')) ?></th><th><?= e(m2L('التفصيل', 'Detail')) ?></th></tr></thead><tbody>
      <?php foreach ($preview['items'] as $it): ?><tr><td><bdi><?= e($it['key']) ?></bdi></td><td><?= e((string) ($it['mode'] ?? '')) ?></td><td><?= e($it['status']) ?></td><td><?= e($it['detail']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div></details>
      <p class="hint"><?= e(m2L('إعادة المحاولة تعيد العناصر الفاشلة فقط، وتتحقق من بصمة/مراجعة كل عنصر؛ لا تُطبَّق النسخ المتقادمة ولا تتكرر النجاحات.', 'Retry revalidates each failed item revision/hash only; stale work is refused and applied successes are never duplicated.')) ?></p>
      <?php if (m2Can($user, 'm2_bulk_commit', 'bulk_center') && $preview['counts']['ready'] > 0): ?>
      <form method="post">
        <?php controls('m2_bulk_commit'); ?>
        <input type="hidden" name="job_id" value="<?= e($preview['jobId']) ?>"><input type="hidden" name="bulk_token" value="<?= e($preview['token']) ?>">
        <label class="check"><input type="checkbox" name="confirm" value="yes" required> <?= e(m2L('أؤكد تنفيذ العناصر الصالحة فقط في المسودة.', 'I confirm applying only ready items to the draft.')) ?></label>
        <button class="primary"><?= e(m2L('تنفيذ الدفعة', 'Commit batch')) ?></button>
      </form>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="panel">
      <h2><?= e(m2L('سجل الدفعات', 'Batch jobs')) ?></h2>
      <?php foreach ($jobs as $jobRow): ?>
        <div class="row"><bdi><?= e($jobRow['id']) ?></bdi><span><?= e($jobRow['action']) ?></span>
          <span class="badge <?= in_array($jobRow['status'], ['committed'], true) ? 'published' : 'warn' ?>"><?= e($jobRow['status']) ?></span>
          <span><small><?= e(m2ViewDate((int) $jobRow['created_at'])) ?></small></span>
          <?php if (in_array($jobRow['status'], ['partial','failed'], true) && m2Can($user, 'm2_bulk_retry', 'bulk_center')): ?>
            <form method="post"><?php controls('m2_bulk_retry'); ?><input type="hidden" name="job_id" value="<?= e($jobRow['id']) ?>"><button class="quiet"><?= e(m2L('إعادة محاولة الفاشل فقط', 'Retry failed only')) ?></button></form>
          <?php endif; ?>
          <a class="button quiet" href="./?section=bulk_center&amp;job=<?= e($jobRow['id']) ?>"><?= e(m2L('نتائج العناصر', 'Item results')) ?></a>
        </div>
      <?php endforeach; ?>
      <?php if (is_string($_GET['job'] ?? null)): $job = m2BulkJob($db, $_GET['job']); if ($job !== null):
        $jobStatusByKey = []; foreach ($job['items'] as $it) $jobStatusByKey[$it['item_key']] = $it['status'];
        $jobBatches = m2ExchangeBatchSummary(is_array($job['payload']['options']['chunks'] ?? null) ? $job['payload']['options']['chunks'] : [], $jobStatusByKey); ?>
        <details open><summary><?= e($job['id']) ?> — <?= e($job['status']) ?> · <?= e(m2Number((string) count($job['items']))) ?> <?= e(m2L('عنصرًا', 'items')) ?><?= $jobBatches !== [] ? ' · ' . e(m2Number((string) count($jobBatches))) . ' ' . e(m2L('دفعة', 'batches')) : '' ?></summary>
          <?php if ($jobBatches !== []): ?>
          <div class="m2-table-wrap"><table class="m2-table"><thead><tr><th><?= e(m2L('الدفعة', 'Batch')) ?></th><th><?= e(m2L('العناصر', 'Items')) ?></th><th><?= e(m2L('نُفّذ', 'Applied')) ?></th><th><?= e(m2L('فشل', 'Failed')) ?></th><th><?= e(m2L('الحالة', 'Statuses')) ?></th></tr></thead><tbody>
          <?php foreach ($jobBatches as $batch): ?><tr><td><bdi><?= e((string) (($batch['index'] ?? 0) + 1)) ?></bdi></td><td><?= e(m2Number((string) ($batch['itemCount'] ?? 0))) ?></td><td><?= e(m2Number((string) ($batch['applied'] ?? 0))) ?></td><td><?= e(m2Number((string) ($batch['failed'] ?? 0))) ?></td><td><bdi dir="ltr"><?= e(json_encode($batch['counts'] ?? [], JSON_UNESCAPED_UNICODE)) ?></bdi></td></tr><?php endforeach; ?>
          </tbody></table></div>
          <?php endif; ?>
          <?php $jobCategoryResults = is_array($job['payload']['options']['category_results'] ?? null) ? $job['payload']['options']['category_results'] : []; ?>
          <?php if ($jobCategoryResults !== []): ?>
          <div class="m2-category-results">
            <h3><?= e(m2L('نتائج تبعيات التصنيفات', 'Category dependency results')) ?></h3>
            <div class="m2-table-wrap"><table class="m2-table"><thead><tr><th><?= e(m2L('التصنيف', 'Category')) ?></th><th><?= e(m2L('الحالة', 'Status')) ?></th><th><?= e(m2L('النتيجة', 'Outcome')) ?></th><th><?= e(m2L('التفصيل', 'Detail')) ?></th></tr></thead><tbody>
            <?php foreach ($jobCategoryResults as $cat): ?><tr><td><bdi><?= e((string) $cat['id']) ?></bdi></td><td><bdi><?= e((string) $cat['status']) ?></bdi></td><td><span class="badge <?= in_array($cat['outcome'], ['failed','blocked'], true) ? 'warn' : 'muted' ?>"><bdi><?= e((string) $cat['outcome']) ?></bdi></span></td><td><?= e((string) $cat['detail']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
          </div>
          <?php endif; ?>
          <details class="m2-bulk-preview-items" <?= count($job['items']) <= 100 ? 'open' : '' ?>><summary><?= e(m2L('نتائج العناصر', 'Item results')) ?></summary><div class="m2-table-wrap">
          <table class="m2-table"><thead><tr><th><?= e(m2L('العنصر', 'Item')) ?></th><th><?= e(m2L('الحالة', 'Status')) ?></th><th><?= e(m2L('التفصيل', 'Detail')) ?></th></tr></thead><tbody>
          <?php foreach ($job['items'] as $it): ?><tr><td><bdi><?= e($it['item_key']) ?></bdi></td><td><?= e($it['status']) ?></td><td><?= e($it['detail']) ?></td></tr><?php endforeach; ?>
          </tbody></table></div></details>
        </details>
      <?php endif; endif; ?>
    </section>
    <section class="panel">
      <h2><?= e(m2L('تسجيل حالة ترخيص/حقوق لمقال', 'Record article rights/clearance')) ?></h2>
      <form method="post" class="m2-form-grid">
        <?php controls('m2_rights_set'); ?>
        <label><?= e(m2L('معرّف المقال', 'Article ID')) ?><input name="record_id" dir="ltr" required></label>
        <label><?= e(m2L('الحالة', 'Status')) ?><select name="rights_status"><option value="cleared">cleared</option><option value="own_editorial">own_editorial</option><option value="pending">pending</option><option value="revoked">revoked</option><option value="expired">expired</option></select></label>
        <label><?= e(m2L('ينتهي عند (Unix، اختياري)', 'Expires at (Unix, optional)')) ?><input name="expires_at" dir="ltr" inputmode="numeric"></label>
        <label><?= e(m2L('ملاحظة', 'Note')) ?><input name="note" maxlength="300"></label>
        <button class="quiet"><?= e(m2L('تسجيل', 'Record')) ?></button>
      </form>
      <p class="hint"><?= e(m2L('التصدير المصفى يستبعد أي مقال بمصدر خارجي بلا ترخيص سارٍ.', 'Rights-filtered export excludes any externally sourced article without an active clearance.')) ?></p>
    </section>
    <?php
}

function m2RecycleView(PDO $db, array $user, int $revision): void
{
    $rows = m2RecycleList($db, true);
    ?>
    <section class="panel">
      <h2><?= e(m2L('الأرشيف وسلة المحذوفات', 'Archive and recycle bin')) ?></h2>
      <p><?= e(m2L('الأرشفة تنقل العنصر من المسودة إلى السلة. الاستعادة تعيده إلى المسودة فقط. الحذف النهائي مرفوض ما دام مرتبطًا بمرجع.', 'Archiving removes an item from the draft into the bin. Restore returns it to draft only. Purge is refused while referenced.')) ?></p>
    </section>
    <section class="panel">
      <h2><?= e(m2L('أرشفة عنصر', 'Archive an item')) ?></h2>
      <form method="post" class="m2-form-grid">
        <?php controls('m2_recycle_archive'); ?>
        <label><?= e(m2L('النوع', 'Type')) ?><select name="content_type"><option value="article">article</option><?php if (($user['role'] ?? '') === 'owner'): ?><option value="library_section">library_section</option><?php endif; ?></select></label>
        <label><?= e(m2L('المعرّف', 'ID')) ?><input name="record_id" dir="ltr" required></label>
        <label><?= e(m2L('السبب', 'Reason')) ?><input name="reason" maxlength="200"></label>
        <button class="primary"><?= e(m2L('نقل إلى السلة', 'Move to recycle bin')) ?></button>
      </form>
    </section>
    <section class="panel">
      <h2><?= e(m2L('العناصر', 'Items')) ?></h2>
      <div class="m2-table-wrap"><table class="m2-table">
        <thead><tr><th><?= e(m2L('العنصر', 'Item')) ?></th><th><?= e(m2L('الحالة', 'Status')) ?></th><th><?= e(m2L('تاريخ', 'Date')) ?></th><th><?= e(m2L('المراجع', 'Dependencies')) ?></th><th><?= e(m2L('إجراء', 'Action')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): $snap = $row['snapshotData']; $title = $snap['title']['ar'] ?? ($snap['title'] ?? '') ?: $row['record_id']; ?>
          <tr>
            <td><strong><?= e((string) $title) ?></strong><br><bdi><?= e($row['content_type'] . ':' . $row['record_id']) ?></bdi></td>
            <td><span class="badge <?= $row['status'] === 'archived' ? 'warn' : ($row['status'] === 'restored' ? 'published' : 'muted') ?>"><?= e($row['status']) ?></span></td>
            <td><?= e(m2ViewDate((int) $row['archived_at'])) ?></td>
            <td><?php if (!empty($row['dependenciesError'])): ?><span class="badge warn" role="alert"><?= e($row['dependenciesError']) ?></span><?php else: ?><?= $row['dependencies'] === [] ? e(m2L('لا مراجع (تم التحقق)', 'No references (verified)')) : e(implode(' · ', $row['dependencies'])) ?><?php endif; ?></td>
            <td>
              <?php if ($row['status'] === 'archived'): ?>
                <?php if (m2Can($user, 'm2_recycle_restore', 'recycle_bin')): ?>
                <form method="post" class="inline"><?php controls('m2_recycle_restore', $revision); ?><input type="hidden" name="bin_id" value="<?= e((string) $row['id']) ?>"><input type="hidden" name="library_revision" value="<?= e((string) $revision) ?>"><button class="quiet"><?= e(m2L('استعادة إلى مسودة', 'Restore to draft')) ?></button></form>
                <?php endif; ?>
                <?php if (m2Can($user, 'm2_recycle_purge', 'recycle_bin') && $row['dependencies'] === [] && empty($row['dependenciesError'])): ?>
                <form method="post" class="inline"><?php controls('m2_recycle_purge'); ?><input type="hidden" name="bin_id" value="<?= e((string) $row['id']) ?>">
                  <label class="check"><input type="checkbox" name="confirm" value="yes" required> <?= e(m2L('أؤكد الحذف النهائي لهذا العنصر ولا يمكن التراجع عنه.', 'I confirm permanent purge of this item; it cannot be undone.')) ?></label>
                  <button class="quiet danger"><?= e(m2L('حذف نهائي مؤكد', 'Confirmed purge')) ?></button></form>
                <?php elseif (m2Can($user, 'm2_recycle_purge', 'recycle_bin')): ?>
                  <span class="badge muted" title="<?= e((string) ($row['dependenciesError'] ?? implode(' · ', $row['dependencies']))) ?>"><?= e(m2L('الحذف النهائي معطّل لوجود مراجع/تعذر الفحص', 'Purge blocked by references/unavailable check')) ?></span>
                <?php endif; ?>
              <?php else: ?>—<?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if ($rows === []): ?><p><?= e(m2L('السلة فارغة.', 'Recycle bin is empty.')) ?></p><?php endif; ?>
    </section>
    <?php
}

function m2RenderSection(PDO $db, array $user, string $section, int $revision, array $viewData = []): void
{
    if (!m2Enabled()) {
        echo '<section class="panel"><p>M2 معطلة افتراضيًا.</p></section>';
        return;
    }
    switch ($section) {
        case 'cms_registry': m2RegistryView($db, $user); break;
        case 'design_studio': m2DesignStudioView($db, $user, json_decode((string) (library($db)['draft'] ?? '[]'), true) ?: [], $viewData); break;
        case 'workspace': m2WorkspaceView($db, $user, $revision, $viewData); break;
        case 'bulk_center': m2BulkView($db, $user, $viewData); break;
        case 'recycle_bin': m2RecycleView($db, $user, $revision); break;
        default: echo '<section class="panel"><p>قسم M2 غير معروف.</p></section>';
    }
}
