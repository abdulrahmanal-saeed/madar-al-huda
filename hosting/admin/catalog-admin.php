<?php
declare(strict_types=1);

require_once __DIR__ . '/import-wizard.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/relationships-v2.php';
require_once __DIR__ . '/topics.php';
require_once __DIR__ . '/catalog-import.php';
require_once __DIR__ . '/graph-analysis.php';
require_once __DIR__ . '/relationship-remediation-admin.php';
require_once __DIR__ . '/relationships-public-admin.php';

/*
 * Dashboard pages for the universal catalog, relationship manager, topic
 * taxonomy, graph explorer and import center.
 *
 * They use the SAME service functions as MCP. A dashboard save is still a
 * draft: there is no publish action here for relationships or catalog
 * metadata, and the source text is never editable from these pages.
 */

function catalogAdminChange(PDO $db, array $user, string $section, string $action): string
{
    $actor = 'user:' . (int) $user['id'];
    if (str_starts_with($action, 'relationship_remediation_')) {
        if ($section !== 'relationships') throw new InvalidArgumentException('إجراء إصلاح العلاقات من القسم الخطأ.');
        return relationshipRemediationAdminAction($db, $user, $action);
    }
    if ($action === 'relationship_public_display') {
        if ($section !== 'relationships' || ($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException('تشغيل عرض العلاقات للمستخدم متاح للمالك من مدير العلاقات. / Owner only.');
        $enabled = field('enabled') === '1';
        relatedPublicSetEnabled($db, $enabled, $actor);
        if (function_exists('audit')) audit($db, $actor, 'relationship_public_display', 'relationships', $enabled ? 'on' : 'off');
        return $enabled ? 'العلاقات المنشورة تظهر للمستخدمين الآن.' : 'أُوقف عرض العلاقات العامة للمستخدمين. العلاقات القديمة لم تتغير.';
    }
    switch ($action) {
        case 'catalog_metadata_save':
            $record = ['contentType' => field('contentType'), 'originalId' => field('originalId'),
                'topics' => array_values(array_filter(array_map('trim', preg_split('/[\s,،]+/u', field('topics')) ?: []))),
                'keywords' => array_values(array_filter(array_map('trim', preg_split('/[\s,،]+/u', field('keywords')) ?: []))),
                'difficultyLevel' => field('difficulty') !== '' ? field('difficulty') : null,
                'estimatedReadingDuration' => field('reading_minutes') !== '' ? (int) field('reading_minutes') : null];
            $errors = catalogValidateMetadata($record);
            if ($errors !== []) throw new InvalidArgumentException(implode(' · ', $errors));
            $resolved = catalogResolveOne($db, (string) $record['originalId'], (string) $record['contentType']);
            if (!$resolved['success'] && !(catalogType((string) $record['contentType'])['extensible'] ?? false)) {
                throw new InvalidArgumentException('المحتوى غير موجود في مصدره؛ لا يمكن للكتالوج إنشاء محتوى.');
            }
            $result = catalogSaveMetadata($db, $actor, $record);
            if (($result['saved'] ?? false) !== true) throw new InvalidArgumentException(implode(' · ', $result['errors'] ?? ['failed']));
            return 'حُفظت البيانات الوصفية كمسودة مراجعة (إصدار ' . $result['revision'] . '). النص الأصلي لم يتغير.';
        case 'relationship_draft_save':
            $record = ['sourceType' => field('sourceType'), 'sourceId' => field('sourceId'), 'targetType' => field('targetType'),
                'targetId' => field('targetId'), 'relationType' => field('relationType'), 'direction' => field('direction') ?: 'directed',
                'description' => ['ar' => field('description_ar'), 'en' => field('description_en')],
                'evidence' => field('evidence_reference') !== '' || field('evidence_source') !== '' ? [[
                    'sourceId' => field('evidence_source') !== '' ? field('evidence_source') : null,
                    'reference' => field('evidence_reference'), 'note' => ['ar' => field('evidence_note'), 'en' => '']]] : [],
                'topics' => []];
            $check = relationshipCheck($db, $record);
            if ($check['errors'] !== []) throw new InvalidArgumentException(implode(' · ', array_column($check['errors'], 'message')));
            $record = $check['record'];
            $record['id'] = relationshipExpectedId($record);
            if (relationshipRow($db, $record['id']) !== null) throw new InvalidArgumentException('هذه العلاقة موجودة بالفعل؛ استخدم الأدوات لمراجعتها.');
            relationshipStore($db, $record, $actor, false);
            return 'حُفظت العلاقة كمسودة (دون نشر).' . ($check['blockers'] !== [] ? ' توجد موانع نشر: ' . implode('، ', $check['blockers']) : '');
        case 'relationship_review':
            $result = relationshipReview($db, field('id'), field('decision'), field('note'), $actor, (int) field('revision'));
            return 'سُجل قرار المراجعة ' . $result['decision'] . ' عند الإصدار ' . $result['revision'] . '. لم يُنشر شيء.';
        case 'relationship_bulk_publish':
            if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException('النشر الجماعي متاح للمالك فقط.');
            if (field('confirm_override') !== '1') throw new InvalidArgumentException('أكّد تجاوز المراجعة الفردية أولًا.');
            $targets = [];
            $skipped = ['readonly' => 0, 'published' => 0, 'blocked' => 0, 'other' => 0, 'examples' => []];
            foreach (relationshipAll($db) as $row) {
                if ($row['readOnly']) { $skipped['readonly']++; continue; }
                if ($row['publicationStatus'] === 'published') { $skipped['published']++; continue; }
                if ($row['publicationStatus'] !== 'draft') { $skipped['other']++; continue; }
                // Publishing a staged replacement here would show it next to the record it replaces.
                if (relationshipRemediationLock($db, (string) $row['id']) !== null) { $skipped['other']++; continue; }
                $source = catalogResolveOne($db, (string) $row['sourceId'], (string) $row['sourceType']);
                $target = catalogResolveOne($db, (string) $row['targetId'], (string) $row['targetType']);
                $reasons = $row['blockers'];
                $isPublished = static function (array $resolved, string $type): bool {
                    if (($resolved['success'] ?? false) !== true) return false;
                    if (in_array($type, ['quran_surah', 'quran_verse', 'quran_verse_range'], true)) return true;
                    return (string) ($resolved['record']['publicationStatus'] ?? '') === 'published';
                };
                if (!$source['success']) $reasons[] = 'المصدر غير موجود';
                elseif (!$isPublished($source, (string) $row['sourceType'])) $reasons[] = 'المصدر غير منشور';
                if (!$target['success']) $reasons[] = 'الهدف غير موجود';
                elseif (!$isPublished($target, (string) $row['targetType'])) $reasons[] = 'الهدف غير منشور';
                if ($reasons !== []) {
                    $skipped['blocked']++;
                    if (count($skipped['examples']) < 5) $skipped['examples'][] = $row['id'] . ': ' . implode('، ', array_unique($reasons));
                    continue;
                }
                $targets[] = $row;
            }
            if ($targets === []) {
                return 'لم يُنشر شيء: لا توجد مسودات قابلة للنشر. موانع: ' . $skipped['blocked']
                    . '، قراءة فقط: ' . $skipped['readonly'] . '، منشورة سابقًا: ' . $skipped['published'] . '.';
            }
            $now = time();
            $done = 0;
            $db->exec('BEGIN IMMEDIATE');
            try {
                $update = $db->prepare("UPDATE relationship_records SET publication_status = 'published', editorial_status = 'published', revision = revision + 1, updated_at = ?, updated_by = ? WHERE id = ? AND revision = ? AND publication_status = 'draft'");
                $revision = $db->prepare('INSERT INTO relationship_revisions (relationship_id, revision, body, actor, at, reason) VALUES (?, ?, ?, ?, ?, ?)');
                $review = $db->prepare('INSERT INTO relationship_reviews (relationship_id, revision, decision, note, reviewer, at) VALUES (?, ?, ?, ?, ?, ?)');
                foreach ($targets as $row) {
                    $update->execute([$now, $actor, $row['id'], $row['revision']]);
                    if ($update->rowCount() !== 1) continue;
                    $body = catalogJson(['publicationStatus' => 'published'] + $row);
                    $revision->execute([$row['id'], $row['revision'] + 1, $body, $actor, $now, 'bulk publish: owner override without individual scholarly review']);
                    $review->execute([$row['id'], $row['revision'] + 1, 'owner_override', 'نشر جماعي بتجاوز المالك دون مراجعة شرعية فردية', $actor, $now]);
                    if (function_exists('audit')) audit($db, $actor, 'relationship_bulk_publish_override', 'relationships', $row['id']);
                    $done++;
                }
                $db->exec('COMMIT');
            } catch (Throwable $error) {
                catalogRollback($db);
                throw $error;
            }
            relationshipCacheClear($db);
            return 'نُشر ' . $done . ' علاقة بتجاوز المالك. لم تُنشر ' . $skipped['blocked'] . ' لوجود موانع، و'
                . $skipped['readonly'] . ' قراءة فقط، و' . $skipped['published'] . ' منشورة سابقًا.'
                . ($skipped['examples'] !== [] ? ' أمثلة الموانع: ' . implode(' | ', $skipped['examples']) : '');
        case 'relationship_queue_broken':
            $context = ['actor' => $actor, 'keyId' => 0, 'scope' => 'relationships', 'ownerConfirmed' => true];
            $preview = relationshipBrokenQueue($db, $context);
            $result = relationshipBrokenQueue($db, $context, (string) $preview['confirmation']);
            return 'سُجّل ' . $result['queued'] . ' هدفًا مكسورًا في قائمة المراجع المعلّقة؛ لم تُعدّل العلاقات.';
        case 'relationship_archive':
            $id = field('id');
            $row = relationshipRow($db, $id);
            if ($row === null) throw new InvalidArgumentException('العلاقة غير موجودة.');
            if ($row['readOnly']) throw new InvalidArgumentException('علاقات الحديث والأكاديمية تُؤرشف من قسمها الأصلي.');
            if ($row['publicationStatus'] === 'published') throw new InvalidArgumentException('سحب علاقة منشورة إجراء بشري من مسار النشر، وليس من هنا.');
            if ((int) field('revision') !== $row['revision']) throw new InvalidArgumentException('تغيرت العلاقة؛ حدّث الصفحة.');
            if (relationshipRemediationLock($db, $id) !== null) throw new InvalidArgumentException('هذه العلاقة جزء من عملية استبدال. استخدم شاشة إصلاح العلاقة أو التراجع عن العملية.');
            $db->exec('BEGIN IMMEDIATE');
            try {
                $db->prepare("UPDATE relationship_records SET publication_status = 'archived', editorial_status = 'archived', revision = revision + 1, updated_at = ?, updated_by = ? WHERE id = ?")
                    ->execute([time(), $actor, $id]);
                $db->prepare('INSERT INTO relationship_revisions (relationship_id, revision, body, actor, at, reason) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$id, $row['revision'] + 1, catalogJson(['publicationStatus' => 'archived'] + $row), $actor, time(), 'archive draft (dashboard)']);
                $db->exec('COMMIT');
            } catch (Throwable $error) {
                catalogRollback($db);
                throw $error;
            }
            return 'أُرشفت المسودة. لم يُحذف أي سجل منشور.';
        case 'topics_review':
            $result = topicSetReview($db, field('topic_id'), field('review_status'), $actor);
            return 'حُدّثت حالة مراجعة الموضوع إلى ' . $result['status'] . ' (إصدار ' . $result['revision'] . '). لا يُعتمد المحتوى تلقائيًا.';
        case 'topics_upsert':
            $record = ['id' => field('topic_id'), 'title' => ['ar' => field('title_ar'), 'en' => field('title_en')],
                'description' => ['ar' => field('description_ar'), 'en' => field('description_en')],
                'parentTopicId' => field('parent_id') !== '' ? field('parent_id') : null,
                'synonyms' => array_values(array_filter(array_map('trim', preg_split('/[\s,،]+/u', field('synonyms')) ?: []))),
                'relatedTopics' => [], 'reviewStatus' => field('review_status') ?: 'proposed'];
            $existing = topicGet($db, (string) $record['id']);
            if ($existing !== null) $record['expectedRevision'] = $existing['revision'];
            $result = topicsCommit($db, ['topics' => [$record]], $actor);
            return 'حُفظ الموضوع (' . $result['created'] . ' جديد، ' . $result['updated'] . ' محدث).';
        case 'catalog_unresolved_set':
            $result = catalogUnresolvedSet($db, (int) field('id'), field('status'), $actor);
            return 'أُغلق المرجع المعلّق (' . $result['status'] . '). لم تُنشأ علاقة تلقائيًا.';
        case 'catalog_import_rollback':
            $importId = field('import_id');
            $context = ['actor' => $actor, 'keyId' => 0, 'scope' => 'dashboard', 'ownerConfirmed' => true];
            $preview = catalogImportRollback($db, $importId, $context);
            $result = catalogImportRollback($db, $importId, $context, (string) $preview['confirmation']);
            return 'أُتراجعت الدفعة: ' . $result['deleted'] . ' مسودة، والمنشور لم يُمس.';
        case 'catalog_import_commit':
            $raw = field('package_json');
            if (strlen($raw) > CATALOG_IMPORT_MAX_BYTES) throw new InvalidArgumentException('الحزمة أكبر من الحد.');
            $package = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
            if (!is_array($package)) throw new InvalidArgumentException('JSON غير صالح.');
            $validation = catalogImportValidate($db, $package);
            if (!$validation['valid']) throw new InvalidArgumentException('الحزمة غير صالحة: ' . implode(' · ', array_slice($validation['errors'], 0, 5)));
            $context = ['actor' => $actor, 'keyId' => 0, 'scope' => 'dashboard', 'ownerConfirmed' => true];
            $token = relationshipToken($db, 0, 'catalog_import', 'import', $validation['packageHash']);
            $result = catalogImportRun($db, $package, $context, $token);
            return 'استُوردت الحزمة كمسودات: ' . json_encode($result['counts'] ?? [], JSON_UNESCAPED_UNICODE) . '. لم يُنشر شيء.';
    }
    throw new InvalidArgumentException('إجراء كتالوج غير معروف.');
}

function catalogAdminPreviewPackage(PDO $db): ?array
{
    $raw = field('package_json');
    if ($raw === '') return null;
    if (strlen($raw) > CATALOG_IMPORT_MAX_BYTES) throw new InvalidArgumentException('الحزمة أكبر من الحد.');
    $package = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
    if (!is_array($package)) throw new InvalidArgumentException('JSON غير صالح.');
    return catalogImportValidate($db, $package);
}

function catalogAdminView(PDO $db, array $user, string $section, ?array $packagePreview = null): void
{
    $base = '/admin/?section=';
    if ($section === 'catalog') {
        [$limit, $offset] = [50, 0];
        $filters = [];
        foreach (['query' => 'q', 'contentType' => 'type', 'publicationStatus' => 'status', 'scientificReviewStatus' => 'review'] as $key => $param) {
            if (is_string($_GET[$param] ?? null) && $_GET[$param] !== '') $filters[$key] = $_GET[$param];
        }
        $page = catalogSearch($db, $filters, $limit, 0);
        $overview = catalogOverview($db);
        ?>
        <section class="panel">
          <h2>ملخص الكتالوج</h2>
          <p><strong><?= e(arabicDigits((string) $overview['total'])) ?></strong> عنصرًا في الفهرس. لا تُنسخ النصوص هنا؛ كل سجل يُقرأ من مصدره.</p>
          <p><?php foreach ($overview['publicationStatus'] as $state => $count): ?><span class="badge"><?= e($state) ?>: <?= e(arabicDigits((string) $count)) ?></span> <?php endforeach; ?></p>
          <div class="row"><span>النوع</span><span>الحالة</span><span>المراجعة</span><span>اللغة</span><span>المدة</span></div>
          <?php foreach ($overview['types'] as $type): ?>
            <div class="row"><strong><?= e($type['contentType']) ?></strong><span><?= e($type['published'] . ' / ' . $type['total']) ?></span><span><?= e((string) $type['reviewed']) ?></span><span><?= e((string) $type['withMedia']) ?></span><span></span></div>
          <?php endforeach; ?>
        </section>
        <section class="panel">
          <h2>بحث موحد</h2>
          <form method="get" action="<?= e($base . 'catalog') ?>" class="inline">
            <input type="hidden" name="section" value="catalog">
            <input name="q" value="<?= e((string) ($_GET['q'] ?? '')) ?>" placeholder="عنوان أو موضوع أو كلمة" aria-label="بحث">
            <select name="type" aria-label="النوع"><option value="">كل الأنواع</option><?php foreach (catalogTypes() as $type => $definition): ?><option value="<?= e($type) ?>" <?= ($_GET['type'] ?? '') === $type ? 'selected' : '' ?>><?= e($type) ?></option><?php endforeach; ?></select>
            <select name="status" aria-label="النشر"><option value="">كل حالات النشر</option><?php foreach (CATALOG_PUBLICATION_STATUSES as $state): ?><option value="<?= e($state) ?>" <?= ($_GET['status'] ?? '') === $state ? 'selected' : '' ?>><?= e($state) ?></option><?php endforeach; ?></select>
            <button class="primary">بحث</button>
          </form>
          <p>النتائج: <?= e(arabicDigits((string) $page['total'])) ?><?php if ($page['nextCursor'] !== null): ?> — توجد نتائج أخرى، ضيّق البحث.<?php endif; ?></p>
          <?php foreach ($page['items'] as $item): ?>
            <div class="row">
              <span class="section-name"><strong><?= e($item['title']['ar'] ?? $item['canonicalId']) ?></strong><br><bdi><?= e($item['canonicalId']) ?></bdi></span>
              <span class="badge"><?= e($item['canonicalId'] !== null ? $item['contentType'] : '') ?></span>
              <span class="badge <?= $item['publicationStatus'] === 'published' ? 'published' : 'warn' ?>"><?= e((string) $item['publicationStatus']) ?></span>
              <span><?= e((string) $item['scientificReviewStatus']) ?></span>
            </div>
          <?php endforeach; ?>
          <?php if ($page['items'] === []): ?><p>لا نتائج.</p><?php endif; ?>
        </section>
        <section class="panel">
          <h2>البيانات الوصفية (لا تغيّر النص)</h2>
          <form method="post" class="inline">
            <?php controls('catalog_metadata_save'); ?>
            <input name="contentType" placeholder="النوع" required aria-label="النوع">
            <input name="originalId" placeholder="المعرّف الأصلي" required aria-label="المعرّف">
            <input name="topics" placeholder="الموضوعات مفصولة بفاصلة" aria-label="الموضوعات">
            <input name="keywords" placeholder="كلمات مفتاحية" aria-label="الكلمات">
            <select name="difficulty" aria-label="الصعوبة"><option value="">—</option><?php foreach (CATALOG_DIFFICULTY_LEVELS as $level): ?><option value="<?= e($level) ?>"><?= e($level) ?></option><?php endforeach; ?></select>
            <input name="reading_minutes" inputmode="numeric" placeholder="دقائق القراءة" aria-label="دقائق القراءة">
            <button class="primary">حفظ وصفي</button>
          </form>
          <p>الوصف والتصنيفات والمدد التقديرية فقط. لا يمكن من هنا تعديل النص الشرعي الأصلي ولا حالة النشر.</p>
        </section>
        <?php
        return;
    }
    if ($section === 'relationships') {
        relatedPublicAdminView($db, $user);
        relationshipRemediationAdminView($db, $user);
        $filters = [];
        foreach (['relationType' => 'type', 'publicationStatus' => 'status', 'origin' => 'origin', 'query' => 'q'] as $key => $param) {
            if (is_string($_GET[$param] ?? null) && $_GET[$param] !== '') $filters[$key] = $_GET[$param];
        }
        $page = relationshipList($db, $filters, 50, 0);
        $overview = ['counts' => relationshipRecordCounts($db), 'types' => relationshipTypes()];
        ?>
        <section class="panel">
          <h2>مدير العلاقات</h2>
          <p>العلاقات الحالية: <?= e(arabicDigits((string) $overview['counts']['currentRecords'])) ?> (منها مؤرشفة <?= e(arabicDigits((string) $overview['counts']['currentArchived'])) ?>) · مستبدَلة محفوظة في السجل: <?= e(arabicDigits((string) $overview['counts']['supersededRecords'])) ?> · إجمالي السجلات: <?= e(arabicDigits((string) $overview['counts']['totalRecords'])) ?>. العلاقات من مخزن الحديث والأكاديمية تظهر للقراءة فقط بمعرّفاتها الأصلية.</p>
          <form method="get" action="<?= e($base . 'relationships') ?>" class="inline">
            <input type="hidden" name="section" value="relationships">
            <input name="q" value="<?= e((string) ($_GET['q'] ?? '')) ?>" placeholder="بحث في الوصف والمعرّفات" aria-label="بحث">
            <select name="type" aria-label="نوع العلاقة"><option value="">كل الأنواع</option><?php foreach ($overview['types'] as $code => $definition): ?><option value="<?= e($code) ?>" <?= ($_GET['type'] ?? '') === $code ? 'selected' : '' ?>><?= e($code) ?></option><?php endforeach; ?></select>
            <select name="status" aria-label="الحالة"><option value="">كل الحالات</option><?php foreach (CATALOG_PUBLICATION_STATUSES as $state): ?><option value="<?= e($state) ?>" <?= ($_GET['status'] ?? '') === $state ? 'selected' : '' ?>><?= e($state) ?></option><?php endforeach; ?></select>
            <button class="primary">تصفية</button>
          </form>
          <p>المعروض: <?= e(arabicDigits((string) $page['total'])) ?></p>
          <?php if (($user['role'] ?? '') === 'owner'): ?>
            <section class="panel">
              <h2>نشر جماعي — تجاوز المالك</h2>
              <p>ينشر كل المسودات القابلة للنشر دفعة واحدة (طرفا العلاقة منشوران). تُستبعد تلقائيًا العلاقات ذات الموانع، والتي طرفها غير منشور، وقراءة فقط، والمنشورة سابقًا. يُسجَّل في التدقيق أن النشر تم دون مراجعة شرعية فردية.</p>
              <form method="post">
                <?php controls('relationship_bulk_publish'); ?>
                <label><input type="checkbox" name="confirm_override" value="1" required> أؤكد النشر دون مراجعة شرعية فردية</label>
                <button class="primary danger">نشر كل المسودات القابلة للنشر</button>
              </form>
            </section>
          <?php endif; ?>
          <?php foreach ($page['items'] as $row): ?>
            <div class="row">
              <span class="section-name"><strong><?= e($row['sourceType'] . ':' . $row['sourceId']) ?></strong> ← <bdi><?= e($row['targetType'] . ':' . $row['targetId']) ?></bdi><br><small><?= e($row['description']['ar'] ?? '') ?></small></span>
              <span class="badge"><?= e($row['relationType']) ?></span>
              <span class="badge <?= $row['publicationStatus'] === 'published' ? 'published' : 'warn' ?>"><?= e($row['publicationStatus']) ?></span>
              <span><?= e($row['origin']) ?><?php if ($row['readOnly']): ?> · قراءة فقط<?php endif; ?></span>
              <?php if ($row['superseded'] ?? false): ?><span class="badge warn">مستبدَلة</span><?php endif; ?>
              <?php if (($user['role'] ?? '') === 'owner'): ?><a href="<?= e($base . 'relationships&remediate=' . rawurlencode($row['id'])) ?>">إصلاح / Remediate</a><?php endif; ?>
              <?php if (!$row['readOnly'] && $row['publicationStatus'] !== 'published'): ?>
                <form method="post"><?php controls('relationship_archive'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>"><input type="hidden" name="revision" value="<?= e((string) $row['revision']) ?>"><button class="quiet">أرشفة المسودة</button></form>
                <?php if (in_array($user['role'], ['owner', 'reviewer'], true)): ?>
                  <form method="post" class="inline"><?php controls('relationship_review'); ?>
                    <input type="hidden" name="id" value="<?= e($row['id']) ?>"><input type="hidden" name="revision" value="<?= e((string) $row['revision']) ?>">
                    <input name="note" maxlength="2000" placeholder="ملاحظة المراجعة" aria-label="ملاحظة المراجعة">
                    <select name="decision" aria-label="قرار المراجعة"><option value="approved">اعتماد علمي</option><option value="changes_requested">تعديلات مطلوبة</option><option value="rejected">رفض</option></select>
                    <button class="quiet">تسجيل القرار</button>
                  </form>
                <?php endif; ?>
                <?php if ($row['blockers'] !== []): ?><span class="badge warn">موانع: <?= e(implode(' · ', $row['blockers'])) ?></span><?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </section>
        <section class="panel">
          <h2>علاقة مسودة جديدة</h2>
          <form method="post">
            <?php controls('relationship_draft_save'); ?>
            <div class="row">
              <input name="sourceType" placeholder="نوع المصدر" required aria-label="نوع المصدر">
              <input name="sourceId" placeholder="معرّف المصدر" required aria-label="معرّف المصدر">
              <input name="targetType" placeholder="نوع الهدف" required aria-label="نوع الهدف">
              <input name="targetId" placeholder="معرّف الهدف" required aria-label="معرّف الهدف">
              <select name="relationType" aria-label="نوع العلاقة"><?php foreach ($overview['types'] as $code => $definition): ?><option value="<?= e($code) ?>"><?= e($code) ?></option><?php endforeach; ?></select>
            </div>
            <div class="row"><input name="description_ar" placeholder="الوصف بالعربية" required aria-label="الوصف"><input name="description_en" placeholder="English description" aria-label="English description"></div>
            <div class="row"><input name="evidence_source" placeholder="معرّف المصدر في الدليل" aria-label="مصدر الدليل"><input name="evidence_reference" placeholder="المرجع" aria-label="المرجع"><input name="evidence_note" placeholder="ملاحظة الدليل" aria-label="ملاحظة الدليل"></div>
            <button class="primary">حفظ كمسودة</button>
          </form>
          <p>لا يوجد نشر تلقائي عند الحفظ. العلاقة تُحفظ مسودة، ويكمل الاعتماد الشرعي والنشر في مسارهما البشري. للمالك فقط يوجد إجراء «نشر جماعي — تجاوز المالك» أعلاه، ويُسجَّل في التدقيق.</p>
        </section>
        <?php
        return;
    }
    if ($section === 'topics') {
        $topics = topicsList($db);
        $coverage = topicsCoverage($db);
        ?>
        <section class="panel">
          <h2>الموضوعات</h2>
          <p><?= e(arabicDigits((string) $coverage['topics'])) ?> موضوعًا. المغطى: <?= e(arabicDigits((string) $coverage['coverage']['numerator'])) ?> / <?= e(arabicDigits((string) $coverage['coverage']['denominator'])) ?> — <?= e($coverage['coverage']['calculation']) ?>.</p>
          <?php foreach ($topics as $topic): ?>
            <div class="row"><strong><?= e($topic['title']['ar']) ?></strong><span><bdi><?= e($topic['id']) ?></bdi></span><span class="badge <?= $topic['reviewStatus'] === 'approved' ? 'published' : 'warn' ?>"><?= e($topic['reviewStatus']) ?></span>
              <?php if ($topic['reviewStatus'] !== 'approved'): ?>
                <form method="post"><?php controls('topics_review'); ?><input type="hidden" name="topic_id" value="<?= e($topic['id']) ?>"><input type="hidden" name="review_status" value="approved"><button class="quiet">اعتماد الموضوع</button></form>
              <?php endif; ?>
              <?php if ($topic['reviewStatus'] === 'proposed'): ?>
                <form method="post"><?php controls('topics_review'); ?><input type="hidden" name="topic_id" value="<?= e($topic['id']) ?>"><input type="hidden" name="review_status" value="rejected"><button class="quiet danger">رفض</button></form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </section>
        <section class="panel">
          <h2>إضافة/تحديث موضوع</h2>
          <form method="post" class="inline">
            <?php controls('topics_upsert'); ?>
            <input name="topic_id" placeholder="المعرّف" required aria-label="المعرّف">
            <input name="title_ar" placeholder="العنوان العربي" required aria-label="العنوان العربي">
            <input name="title_en" placeholder="English title" required aria-label="English title">
            <input name="parent_id" placeholder="الموضوع الأب (اختياري)" aria-label="الموضوع الأب">
            <input name="synonyms" placeholder="مرادفات مفصولة بفاصلة" aria-label="المرادفات">
            <select name="review_status" aria-label="المراجعة"><?php foreach (TOPICS_REVIEW_STATUSES as $state): ?><option value="<?= e($state) ?>" <?= $state === 'proposed' ? 'selected' : '' ?>><?= e($state) ?></option><?php endforeach; ?></select>
            <button class="primary">حفظ</button>
          </form>
          <p>«معتمد» قرار مراجعة بشرية، وليس نتيجة حفظ.</p>
        </section>
        <?php
        return;
    }
    if ($section === 'graph') {
        $overview = knowledgeGraphOverview($db);
        $sections = knowledgeGraphSectionCoverage($db)['sections'];
        $unresolved = knowledgeGraphUnresolved($db);
        ?>
        <section class="panel">
          <h2>مستكشف الشبكة المعرفية</h2>
          <p>المحتوى: <?= e(arabicDigits((string) $overview['content']['total'])) ?> · العلاقات: <?= e(arabicDigits((string) $overview['relationships']['total'])) ?> (منشورة <?= e(arabicDigits((string) $overview['relationships']['published'])) ?>، مسودات <?= e(arabicDigits((string) $overview['relationships']['draft'])) ?>).</p>
          <p>تغطية المراجعة: <?= e(arabicDigits((string) $overview['coverage']['reviewed']['numerator'])) ?> / <?= e(arabicDigits((string) $overview['coverage']['reviewed']['denominator'])) ?> — <?= e($overview['coverage']['reviewed']['calculation']) ?>.</p>
          <p>هذه الصفحة تقارير مجمعة فقط؛ لا تُحمَّل الشبكة كاملة في المتصفح. اعرض جوار سجل واحد بحدود عمق وعقد.</p>
          <form method="get" action="<?= e($base . 'graph') ?>" class="inline">
            <input type="hidden" name="section" value="graph">
            <input name="gtype" value="<?= e((string) ($_GET['gtype'] ?? '')) ?>" placeholder="نوع السجل (مثل quran_verse)" aria-label="نوع السجل">
            <input name="gid" value="<?= e((string) ($_GET['gid'] ?? '')) ?>" placeholder="المعرّف (مثل 2:255)" aria-label="المعرّف">
            <select name="depth" aria-label="العمق"><option value="1">1</option><option value="2" selected>2</option><option value="3">3</option></select>
            <button class="primary">عرض الجوار</button>
          </form>
          <?php
          $gType = is_string($_GET['gtype'] ?? null) ? $_GET['gtype'] : '';
          $gId = is_string($_GET['gid'] ?? null) ? $_GET['gid'] : '';
          $graph = null;
          if ($gType !== '' && $gId !== '' && catalogType($gType) !== null) {
              $graph = relationshipGraph($db, $gType, $gId, (int) ($_GET['depth'] ?? 2), 60, 120);
          }
          ?>
          <?php if ($graph !== null): ?>
            <?php
            $nodes = $graph['nodes'];
            $positions = [];
            $count = max(1, count($nodes));
            foreach ($nodes as $index => $node) {
                $key = $node['type'] . ':' . $node['id'];
                $angle = -M_PI / 2 + (2 * M_PI * $index / $count);
                $radius = $index === 0 ? 0 : 190;
                $positions[$key] = [260 + cos($angle) * $radius, 220 + sin($angle) * $radius];
            }
            ?>
            <svg viewBox="0 0 520 440" role="img" aria-label="رسم جوار السجل المحدد" width="100%" height="440">
              <?php foreach ($graph['edges'] as $edge): ?>
                <?php $a = $edge['sourceType'] . ':' . $edge['sourceId']; $b = $edge['targetType'] . ':' . $edge['targetId'];
                if (!isset($positions[$a], $positions[$b])) continue; ?>
                <line x1="<?= e((string) round($positions[$a][0])) ?>" y1="<?= e((string) round($positions[$a][1])) ?>"
                      x2="<?= e((string) round($positions[$b][0])) ?>" y2="<?= e((string) round($positions[$b][1])) ?>"
                      class="graph-edge graph-edge-<?= $edge['publicationStatus'] === 'published' ? 'published' : 'draft' ?>" stroke="<?= $edge['publicationStatus'] === 'published' ? '#2f6f4e' : '#b8860b' ?>" stroke-width="1.5" opacity="0.6" />
              <?php endforeach; ?>
              <?php foreach ($nodes as $index => $node): ?>
                <?php $key = $node['type'] . ':' . $node['id']; [$x, $y] = $positions[$key] ?? [260, 220]; ?>
                <circle cx="<?= e((string) round($x)) ?>" cy="<?= e((string) round($y)) ?>" r="<?= $index === 0 ? 9 : 5 ?>" class="graph-node<?= $index === 0 ? ' graph-node-center' : '' ?>" fill="<?= $index === 0 ? '#1d4ed8' : '#334155' ?>" />
                <text x="<?= e((string) round($x + 8)) ?>" y="<?= e((string) round($y + 4)) ?>" font-size="10" class="graph-label" fill="#111827"><?= e(mb_substr($node['id'], 0, 28)) ?></text>
              <?php endforeach; ?>
            </svg>
            <p>عقد: <?= e(arabicDigits((string) count($nodes))) ?> · علاقات: <?= e(arabicDigits((string) count($graph['edges']))) ?><?= $graph['truncated'] ? ' · اقتُطع العرض عند الحد' : '' ?>. الأخضر منشور، والأصفر مسودة.</p>
          <?php endif; ?>
        </section>
        <section class="panel">
          <h2>حسب القسم</h2>
          <?php foreach ($sections as $sectionRow): ?>
            <div class="row"><strong><?= e($sectionRow['sectionId']) ?></strong><span><?= e(arabicDigits((string) $sectionRow['total'])) ?></span><span>مراجع: <?= e(arabicDigits((string) $sectionRow['reviewed_with_relationships'])) ?></span><span>بلا علاقات: <?= e(arabicDigits((string) $sectionRow['reviewed_without_relationships'])) ?></span></div>
          <?php endforeach; ?>
        </section>
        <section class="panel">
          <h2>معلّق ومكسور</h2>
          <p>غير محلول: <?= e(arabicDigits((string) $unresolved['counts']['openQueue'])) ?> · مكسور: <?= e(arabicDigits((string) $unresolved['counts']['broken'])) ?>.</p>
          <?php if ($unresolved['counts']['broken'] > 0): ?>
            <form method="post"><?php controls('relationship_queue_broken'); ?><button class="quiet">تسجيل الأهداف المكسورة في قائمة المراجعة</button></form>
          <?php endif; ?>
          <?php foreach (array_slice($unresolved['brokenRelationships'], 0, 20) as $broken): ?><div class="row"><bdi><?= e($broken['id']) ?></bdi><span><?= e(implode(' · ', $broken['problems'])) ?></span></div><?php endforeach; ?>
          <h3>المعرّفات المعلّقة</h3>
          <?php foreach (array_slice($unresolved['unresolvedQueue'], 0, 30) as $queued): ?>
            <div class="row">
              <span class="section-name"><bdi>#<?= e((string) $queued['id']) ?></bdi> <small><?= e($queued['reason']) ?></small></span>
              <span class="section-actions">
                <?php foreach (['resolved' => 'اعتُمد', 'rejected' => 'مرفوض'] as $state => $label): ?>
                  <form method="post"><?php controls('catalog_unresolved_set'); ?><input type="hidden" name="id" value="<?= e((string) $queued['id']) ?>"><input type="hidden" name="status" value="<?= e($state) ?>"><button class="quiet"><?= e($label) ?></button></form>
                <?php endforeach; ?>
              </span>
            </div>
          <?php endforeach; ?>
          <?php if ($unresolved['unresolvedQueue'] === []): ?><p>لا مراجع معلّقة.</p><?php endif; ?>
          <p>إغلاق المرجع لا ينشئ علاقة؛ يلزم إنشاء المسودة بعد ذلك عبر مسار التحقق والمعاينة.</p>
        </section>
        <?php
        return;
    }
    if ($section === 'import_center') {
        ?>
        <section class="panel">
          <h2>مركز الاستيراد</h2>
          <?= adminImportSteps($packagePreview === null ? 1 : ($packagePreview['valid'] ? 3 : 2), $packagePreview !== null && !$packagePreview['valid']) ?>
          <p>الصق حزمة JSON وفق العقد. المعاينة تفحص المخطط والمعرّفات؛ التأكيد يحفظ مسودات فقط، ويطابق العلاقات الموجودة بدل تكرارها.</p>
          <form method="post">
            <?php controls('catalog_import_preview_dashboard'); ?>
            <textarea name="package_json" rows="10" dir="ltr" placeholder='{"schemaVersion":2,"importManifest":{"schemaVersion":2},"newRelationships":[]}' required></textarea>
            <button class="primary">فحص (Dry Run)</button>
          </form>
        </section>
        <?php if ($packagePreview !== null): ?>
          <section class="panel">
            <h2>نتيجة الفحص</h2>
            <p>صالحة: <?= $packagePreview['valid'] ? 'نعم' : 'لا' ?> · إنشاء: <?= e((string) $packagePreview['counts']['relationships']) ?> · مكرر: <?= e((string) $packagePreview['counts']['duplicates']) ?> · غير محلول: <?= e((string) $packagePreview['counts']['unresolved']) ?> · غير صالح: <?= e((string) $packagePreview['counts']['invalid']) ?>.</p>
            <?php foreach (array_slice($packagePreview['errors'], 0, 10) as $error): ?><p class="alert error"><?= e($error) ?></p><?php endforeach; ?>
            <?php if ($packagePreview['valid']): ?>
              <form method="post">
                <?php controls('catalog_import_commit'); ?>
                <input type="hidden" name="package_json" value="<?= e((string) field('package_json')) ?>">
                <label><input type="checkbox" name="confirmed" value="yes" required> أؤكد أن هذه الحزمة تُحفظ كمسودات فقط</label>
                <button class="primary">استيراد كمسودات</button>
              </form>
            <?php endif; ?>
          </section>
        <?php endif; ?>
        <section class="panel">
          <h2>سجل الاستيراد</h2>
          <?php foreach (catalogImportStatus($db)['imports'] as $import): ?>
            <div class="row"><bdi><?= e($import['id']) ?></bdi><span><?= e($import['state']) ?></span><span><?= e('created ' . $import['created'] . ' · dup ' . $import['duplicates'] . ' · unresolved ' . $import['unresolved']) ?></span><span><?= e(date('Y-m-d H:i', $import['at'])) ?></span>
              <?php if ($import['state'] === 'committed' && $import['created'] > 0): ?>
                <form method="post"><?php controls('catalog_import_rollback'); ?><input type="hidden" name="import_id" value="<?= e($import['id']) ?>"><button class="quiet danger">تراجع عن مسودات الدفعة</button></form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </section>
        <?php
        return;
    }
}
