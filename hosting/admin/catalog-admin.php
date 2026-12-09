<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/relationships-v2.php';
require_once __DIR__ . '/topics.php';
require_once __DIR__ . '/catalog-import.php';
require_once __DIR__ . '/graph-analysis.php';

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
        case 'relationship_archive':
            $id = field('id');
            $row = relationshipRow($db, $id);
            if ($row === null) throw new InvalidArgumentException('العلاقة غير موجودة.');
            if ($row['readOnly']) throw new InvalidArgumentException('علاقات الحديث والأكاديمية تُؤرشف من قسمها الأصلي.');
            if ($row['publicationStatus'] === 'published') throw new InvalidArgumentException('سحب علاقة منشورة إجراء بشري من مسار النشر، وليس من هنا.');
            if ((int) field('revision') !== $row['revision']) throw new InvalidArgumentException('تغيرت العلاقة؛ حدّث الصفحة.');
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
        $filters = [];
        foreach (['relationType' => 'type', 'publicationStatus' => 'status', 'origin' => 'origin', 'query' => 'q'] as $key => $param) {
            if (is_string($_GET[$param] ?? null) && $_GET[$param] !== '') $filters[$key] = $_GET[$param];
        }
        $page = relationshipList($db, $filters, 50, 0);
        $overview = ['total' => count(relationshipAll($db)), 'types' => relationshipTypes()];
        ?>
        <section class="panel">
          <h2>مدير العلاقات</h2>
          <p>الإجمالي: <?= e(arabicDigits((string) $overview['total'])) ?>. العلاقات من مخزن الحديث والأكاديمية تظهر للقراءة فقط بمعرّفاتها الأصلية.</p>
          <form method="get" action="<?= e($base . 'relationships') ?>" class="inline">
            <input type="hidden" name="section" value="relationships">
            <input name="q" value="<?= e((string) ($_GET['q'] ?? '')) ?>" placeholder="بحث في الوصف والمعرّفات" aria-label="بحث">
            <select name="type" aria-label="نوع العلاقة"><option value="">كل الأنواع</option><?php foreach ($overview['types'] as $code => $definition): ?><option value="<?= e($code) ?>" <?= ($_GET['type'] ?? '') === $code ? 'selected' : '' ?>><?= e($code) ?></option><?php endforeach; ?></select>
            <select name="status" aria-label="الحالة"><option value="">كل الحالات</option><?php foreach (CATALOG_PUBLICATION_STATUSES as $state): ?><option value="<?= e($state) ?>" <?= ($_GET['status'] ?? '') === $state ? 'selected' : '' ?>><?= e($state) ?></option><?php endforeach; ?></select>
            <button class="primary">تصفية</button>
          </form>
          <p>المعروض: <?= e(arabicDigits((string) $page['total'])) ?></p>
          <?php foreach ($page['items'] as $row): ?>
            <div class="row">
              <span class="section-name"><strong><?= e($row['sourceType'] . ':' . $row['sourceId']) ?></strong> ← <bdi><?= e($row['targetType'] . ':' . $row['targetId']) ?></bdi><br><small><?= e($row['description']['ar'] ?? '') ?></small></span>
              <span class="badge"><?= e($row['relationType']) ?></span>
              <span class="badge <?= $row['publicationStatus'] === 'published' ? 'published' : 'warn' ?>"><?= e($row['publicationStatus']) ?></span>
              <span><?= e($row['origin']) ?><?php if ($row['readOnly']): ?> · قراءة فقط<?php endif; ?></span>
              <?php if (!$row['readOnly'] && $row['publicationStatus'] !== 'published'): ?>
                <form method="post"><?php controls('relationship_archive'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>"><input type="hidden" name="revision" value="<?= e((string) $row['revision']) ?>"><button class="quiet">أرشفة المسودة</button></form>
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
          <p>لا يوجد زر نشر. العلاقة تُحفظ مسودة، ويكمل الاعتماد الشرعي والنشر في مسارهما البشري.</p>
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
            <div class="row"><strong><?= e($topic['title']['ar']) ?></strong><span><bdi><?= e($topic['id']) ?></bdi></span><span class="badge <?= $topic['reviewStatus'] === 'approved' ? 'published' : 'warn' ?>"><?= e($topic['reviewStatus']) ?></span></div>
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
          <p>هذه الصفحة تقارير مجمعة فقط؛ لا تُحمَّل الشبكة كاملة في المتصفح. لعرض جوار سجل استخدم <bdi>relationships_get_graph</bdi> بحدود عمق وعقد.</p>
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
          <?php foreach (array_slice($unresolved['brokenRelationships'], 0, 20) as $broken): ?><div class="row"><bdi><?= e($broken['id']) ?></bdi><span><?= e(implode(' · ', $broken['problems'])) ?></span></div><?php endforeach; ?>
        </section>
        <?php
        return;
    }
    if ($section === 'import_center') {
        ?>
        <section class="panel">
          <h2>مركز الاستيراد</h2>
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
            <div class="row"><bdi><?= e($import['id']) ?></bdi><span><?= e($import['state']) ?></span><span><?= e('created ' . $import['created'] . ' · dup ' . $import['duplicates'] . ' · unresolved ' . $import['unresolved']) ?></span><span><?= e(date('Y-m-d H:i', $import['at'])) ?></span></div>
          <?php endforeach; ?>
        </section>
        <?php
        return;
    }
}
