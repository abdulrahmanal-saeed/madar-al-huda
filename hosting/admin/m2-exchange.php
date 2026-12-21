<?php
declare(strict_types=1);

/*
 * M2 content exchange and bounded import/export (M2-R03-02).
 *
 * Small bundles stay on the R02 schemaVersion=2 single-bundle contract. Larger
 * exports use schemaVersion=3 partitioned manifests with validated, bounded
 * chunks. Every successful export is importable under the documented limits.
 * Imports validate metadata, chunk digests/sizes, duplicate records and
 * untrusted fields before any mutation; commits remain draft-only, staged,
 * stale-checked, retryable and audited.
 */

const M2_EXCHANGE_CHUNK_MAX_ITEMS = 50;
const M2_EXCHANGE_CHUNK_MAX_BYTES = 524288;      // 512 KiB serialized chunk payload
const M2_EXCHANGE_MAX_ITEM_BYTES = 1048576;      // 1 MiB single record (explicit oversized-record limit)
const M2_EXCHANGE_MAX_ITEMS = 10000;
const M2_EXCHANGE_MAX_CHUNKS = 200;
const M2_EXCHANGE_MAX_IMPORT_BYTES = 16777216;   // 16 MiB outer JSON bound (pretty-printed large bundle)
const M2_EXCHANGE_MAX_CATEGORIES = 500;
const M2_EXCHANGE_RECORD_FIELDS = ['id','categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'];

/** Exact compact JSON encoding contract shared by chunk sizing, export, hashing and import validation. */
function m2ExchangeCompactJson(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Exact pretty JSON encoding contract used for exported downloads and outer import bounds. */
function m2ExchangePrettyJson(array $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
}

/**
 * Exact serialized byte length of a JSON array after adding one encoded record.
 * A compact JSON array has two brackets and one comma between adjacent records:
 *   first record: 2 + itemBytes; later records: previousBytes + 1 + itemBytes.
 */
function m2ExchangeChunkArrayBytes(int $currentBytes, int $currentCount, int $itemBytes): int
{
    return $currentCount === 0 ? $itemBytes + 2 : $currentBytes + 1 + $itemBytes;
}

/** Safe to display before a download starts. No record data in this message. */
final class M2CategoryLimitExceeded extends InvalidArgumentException {}

/** Structural validation shared by both directions of the exchange. */
function m2ExchangeValidateCategoryList(mixed $categories): array
{
    if ($categories === null) return [];
    if (!is_array($categories) || !array_is_list($categories)) {
        throw new InvalidArgumentException(m2L('قائمة التصنيفات في الحزمة غير صالحة أو تتجاوز الحد المدعوم.', 'Bundle category list is invalid or exceeds the supported limit.'));
    }
    if (count($categories) > M2_EXCHANGE_MAX_CATEGORIES) {
        $limit = M2_EXCHANGE_MAX_CATEGORIES;
        throw new M2CategoryLimitExceeded(m2L(
            "تجاوزت الحزمة الحد الأقصى وهو $limit تصنيفًا مختلفًا. استخدم حزمًا أصغر مع تعريفات التصنيفات المرتبطة بكل حزمة.",
            "The bundle exceeds the limit of $limit distinct categories. Use smaller bundles with their referenced category definitions."
        ));
    }
    $out = [];
    $seen = [];
    foreach ($categories as $category) {
        if (!is_array($category) || array_is_list($category)) {
            throw new InvalidArgumentException(m2L('سجل تصنيف في الحزمة غير صالح.', 'Bundle category entry is invalid.'));
        }
        $extra = array_diff(array_keys($category), ['id','title','order','visible']);
        if ($extra !== []) {
            $forbidden = array_intersect($extra, ['rights','approvals','permissions','owner','provenance','createdAt','updatedAt']);
            throw new InvalidArgumentException($forbidden !== []
                ? m2L('حزمة غير موثوقة: لا يُسمح باستيراد صلاحيات/موافقات/تواريخ/حقوق داخل تصنيف.', 'Untrusted bundle: permissions/approvals/dates/rights inside a category are not allowed.')
                : m2L('حقول تصنيف غير معروفة: ', 'Unknown category fields: ') . implode(', ', array_slice($extra, 0, 5)));
        }
        $id = $category['id'] ?? null;
        if (!is_string($id) || $id === '' || strlen($id) > 120) {
            throw new InvalidArgumentException(m2L('كل تصنيف في الحزمة يحتاج معرّفًا نصيًا صالحًا.', 'Each bundle category needs a valid string identifier.'));
        }
        if (isset($seen[$id])) {
            throw new InvalidArgumentException(m2L('معرّف تصنيف مكرر في حزمة الاستيراد: ', 'Duplicate category identifier in import bundle: ') . $id);
        }
        $seen[$id] = true;
        $out[] = $category;
    }
    return $out;
}

function m2ExchangeCategoryValid(array $category): bool
{
    try { articleCheckCategory($category); return true; }
    catch (Throwable) { return false; }
}

/** Canonical supported category fields only (stable id, bilingual title, order, visibility). */
function m2ExchangeCategoryComparable(array $category): array
{
    $title = $category['title'] ?? null;
    return [
        'id' => $category['id'] ?? null,
        'title' => is_array($title) ? ['ar' => $title['ar'] ?? null, 'en' => $title['en'] ?? null] : $title,
        'order' => $category['order'] ?? null,
        'visible' => $category['visible'] ?? null,
    ];
}

function m2ExchangeCategoryHash(array $category): string
{
    return hash('sha256', m2ExchangeCompactJson(m2ExchangeCategoryComparable($category)));
}

/**
 * Evaluate category dependencies against the target draft without mutating it.
 * Reuses the authoritative article category model (articleCheckCategory/articleCategories).
 */
function m2ExchangeCategoryPlan(array $draft, array $importCategories, string $policy = 'block', array $referencedIds = []): array
{
    if (!in_array($policy, ['block','keep','update'], true)) {
        throw new InvalidArgumentException(m2L('سياسة حل تعارض التصنيفات غير معروفة.', 'Unknown category conflict resolution policy.'));
    }
    $targetMap = [];
    foreach (articleCategories($draft) as $targetCategory) {
        if (is_array($targetCategory) && is_string($targetCategory['id'] ?? null) && !isset($targetMap[$targetCategory['id']])) {
            $targetMap[$targetCategory['id']] = $targetCategory;
        }
    }
    $rows = [];
    $rowsById = [];
    $explicitIds = [];
    $effectiveMap = $targetMap;
    foreach ($importCategories as $importCategory) {
        if (!is_array($importCategory) || array_is_list($importCategory)) continue;
        $id = is_string($importCategory['id'] ?? null) ? $importCategory['id'] : '';
        if ($id === '' || isset($rowsById[$id])) continue;
        $explicitIds[$id] = true;
        $row = ['id' => $id, 'status' => 'invalid', 'action' => 'invalid', 'valid' => false,
            'detail' => '', 'beforeHash' => '', 'afterHash' => '', 'importCategory' => null, 'targetCategory' => null];
        if (!m2ExchangeCategoryValid($importCategory)) {
            $row['detail'] = m2L('تعريف التصنيف المستورد غير صالح (المعرّف أو العنوان العربي/الإنجليزي أو الترتيب أو الظهور).', 'Imported category definition is invalid (ID, Arabic/English title, order or visibility).');
            $rows[] = $row; $rowsById[$id] = $row; continue;
        }
        $canonical = m2ExchangeCategoryComparable($importCategory);
        $importHash = m2ExchangeCategoryHash($canonical);
        $row['importCategory'] = $importCategory;
        $row['afterHash'] = $importHash;
        if (!isset($targetMap[$id])) {
            $row['status'] = 'new'; $row['action'] = 'create'; $row['valid'] = true;
            $row['detail'] = m2L('تصنيف جديد غير موجود في الهدف؛ سيُنشأ في المسودة.', 'New category absent from target; it will be created in the draft.');
            $effectiveMap[$id] = $canonical;
        } else {
            $existing = $targetMap[$id];
            $existingCanonical = m2ExchangeCategoryComparable($existing);
            $existingHash = m2ExchangeCategoryHash($existingCanonical);
            $row['beforeHash'] = $existingHash;
            $row['targetCategory'] = $existing;
            if ($existingCanonical === $canonical) {
                $row['status'] = 'unchanged'; $row['action'] = 'none'; $row['valid'] = true;
                $row['afterHash'] = $existingHash;
                $row['detail'] = m2L('التصنيف موجود بنفس البيانات؛ لن يتغير.', 'Category already exists with identical metadata; no change.');
            } else {
                $row['status'] = 'conflicting';
                if ($policy === 'update') {
                    $row['action'] = 'update'; $row['valid'] = true;
                    $row['detail'] = m2L('تعارض تصنيف: سيُستخدم التعريف المستورد بتحديد صريح وتحديث المسودة.', 'Category conflict: imported definition will be applied by explicit update.');
                    $effectiveMap[$id] = $canonical;
                } elseif ($policy === 'keep') {
                    $row['action'] = 'none'; $row['valid'] = true;
                    $row['detail'] = m2L('تعارض تصنيف: سيُبقى التعريف الحالي دون كتابة فوقه (حل صريح).', 'Category conflict: existing definition will be kept without overwrite (explicit resolution).');
                } else {
                    $row['action'] = 'blocked'; $row['valid'] = false;
                    $row['detail'] = m2L('تعارض تصنيف غير محلول: المعرّف موجود ببيانات مختلفة. اختر صراحة الإبقاء على الحالي أو استخدام المستورد.', 'Unresolved category conflict: ID exists with different metadata. Explicitly choose keeping existing or using imported data.');
                }
            }
        }
        $rows[] = $row; $rowsById[$id] = $row;
    }
    $implicitOrder = [];
    foreach ($referencedIds as $refId) {
        if (!is_string($refId) || $refId === '' || isset($explicitIds[$refId]) || isset($rowsById[$refId])) continue;
        if (isset($targetMap[$refId])) {
            $target = $targetMap[$refId];
            $canonical = m2ExchangeCategoryComparable($target);
            $hash = m2ExchangeCategoryHash($canonical);
            $row = ['id' => $refId, 'status' => 'existing', 'action' => 'none', 'valid' => true,
                'detail' => m2L('التصنيف موجود في الهدف وتستخدمه المقالة؛ الحزمة الأقدم لا تتضمن تعريفًا له.', 'Category exists in target and is used by the article; older bundle carries no definition.'),
                'beforeHash' => $hash, 'afterHash' => $hash, 'importCategory' => null, 'targetCategory' => $target];
        } else {
            $row = ['id' => $refId, 'status' => 'invalid', 'action' => 'invalid', 'valid' => false,
                'detail' => m2L('تعريف التصنيف مفقود في الحزمة وغير موجود في الهدف؛ لا يُستنتج تصنيف ضمنيًا.', 'Category definition is missing from the bundle and absent in target; no category is inferred.'),
                'beforeHash' => '', 'afterHash' => '', 'importCategory' => null, 'targetCategory' => null];
        }
        $rows[] = $row; $rowsById[$refId] = $row; $implicitOrder[] = $refId;
    }
    $issues = [];
    foreach ($rows as $row) if (!$row['valid']) $issues[$row['id']] = $row['detail'];
    $counts = ['new' => 0, 'existing' => 0, 'unchanged' => 0, 'conflicting' => 0, 'invalid' => 0];
    foreach ($rows as $row) $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
    return ['policy' => $policy, 'rows' => $rows, 'byId' => $rowsById, 'issues' => $issues,
        'counts' => $counts, 'effectiveCategories' => array_values($effectiveMap),
        'targetCategories' => $targetMap, 'categoryStateHash' => hash('sha256', m2ExchangeCompactJson(array_map('m2ExchangeCategoryComparable', array_values($targetMap))))];
}

/** Public preview shape for category dependencies. */
function m2ExchangeCategoryPreview(array $plan): array
{
    $items = [];
    foreach ($plan['rows'] as $row) {
        $items[] = ['id' => $row['id'], 'status' => $row['status'], 'action' => $row['action'],
            'valid' => $row['valid'], 'detail' => $row['detail'], 'beforeHash' => $row['beforeHash'], 'afterHash' => $row['afterHash']];
    }
    return ['counts' => $plan['counts'], 'items' => $items, 'policy' => $plan['policy']];
}

function m2ExportBundle(PDO $db, array $user, string $type = 'article', bool $rightsFiltered = true): array
{
    m2AssertAllowed($user, $rightsFiltered ? 'm2_bulk_export' : 'm2_bulk_export_all', 'bulk_center');
    m2TypeAuthorized($user, 'article', 'export');
    if ($type !== 'article') throw new InvalidArgumentException(m2L('التصدير المتاح حاليًا لنوع article فقط.', 'Only article export is currently supported.'));
    $owner = m2SourceOwner('article');
    if (!($owner['administrative_owner'] ?? false)) throw new InvalidArgumentException(m2L('مسؤول المصدر غير موثق؛ التصدير معطل.', 'Source owner is not verified; export is disabled.'));
    m2Prepare($db);
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $items = []; $excluded = []; $referencedCategoryIds = []; $seenIds = [];
    foreach ($draft['library']['articles'] ?? [] as $article) {
        if (!is_array($article) || !is_string($article['id'] ?? null)) {
            throw new InvalidArgumentException(m2L('معرّف مقال مفقود. أُلغي التصدير.', 'Missing article ID. Export cancelled.'));
        }
        $id = $article['id'];
        $rights = m2RightsState($db, 'article', $id, $article);
        if ($rightsFiltered && !$rights['cleared']) { $excluded[] = ['id' => $id, 'reason' => $rights['reason']]; continue; }
        $record = m2ArticleExportRecord($article);
        m2ExchangeValidateRecord($record, count($items), $seenIds);
        $recordPayload = m2ExchangeCompactJson($record);
        if (strlen($recordPayload) > M2_EXCHANGE_MAX_ITEM_BYTES) {
            throw new InvalidArgumentException(m2L('المقال ' . $id . ' يتجاوز حد السجل الواحد في التصدير (' . M2_EXCHANGE_MAX_ITEM_BYTES . ' بايت)؛ لم يُنشأ تصدير مبتور.',
                'Article ' . $id . ' exceeds the single-record export limit (' . M2_EXCHANGE_MAX_ITEM_BYTES . ' bytes); no truncated export was produced.'));
        }
        $items[] = $record;
        $categoryId = $record['categoryId'] ?? null;
        if (is_string($categoryId) && $categoryId !== '') $referencedCategoryIds[$categoryId] = true;
    }
    if (count($items) > M2_EXCHANGE_MAX_ITEMS) {
        throw new InvalidArgumentException(m2L('عدد سجلات التصدير يتجاوز الحد المدعوم (' . M2_EXCHANGE_MAX_ITEMS . ').', 'Export record count exceeds the supported limit (' . M2_EXCHANGE_MAX_ITEMS . ').'));
    }
    // Self-contained supported category dependencies: only categories referenced by included items,
    // in source category order (restricted exports never leak metadata for excluded articles).
    $sourceCategories = articleCategories($draft);
    $sourceCategoryMap = [];
    foreach ($sourceCategories as $category) {
        if (is_array($category) && is_string($category['id'] ?? null) && !isset($sourceCategoryMap[$category['id']])) $sourceCategoryMap[$category['id']] = $category;
    }
    $exportCategories = [];
    $exportedCategoryIds = [];
    foreach ($sourceCategories as $category) {
        if (!is_array($category) || !is_string($category['id'] ?? null) || !isset($referencedCategoryIds[$category['id']]) || isset($exportedCategoryIds[$category['id']])) continue;
        if (!m2ExchangeCategoryValid($category)) {
            throw new InvalidArgumentException(m2L('تعريف التصنيف ' . $category['id'] . ' غير صالح في المصدر؛ لم يُنشأ تصدير ناقص.', 'Category definition ' . $category['id'] . ' is invalid in the source; no incomplete export was produced.'));
        }
        $exportCategories[] = m2ExchangeCategoryComparable($category);
        $exportedCategoryIds[$category['id']] = true;
    }
    foreach (array_keys($referencedCategoryIds) as $refId) {
        if (!isset($sourceCategoryMap[$refId])) {
            throw new InvalidArgumentException(m2L('المقالات تشير إلى تصنيف غير معروف في المصدر: ' . $refId . '؛ لم يُنشأ تصدير ناقص.', 'Articles reference an unknown source category: ' . $refId . '; no incomplete export was produced.'));
        }
    }
    // Count only distinct dependencies of included records, before either format is returned.
    m2ExchangeValidateCategoryList($exportCategories);
    $legacy = [
        'schemaVersion' => 2, 'kind' => 'madar-content-export/1', 'exportedAt' => date(DATE_ATOM),
        'libraryRevision' => (int) $row['revision'], 'contentType' => 'article', 'rightsFilter' => $rightsFiltered,
        'owner' => $owner, 'categories' => $exportCategories, 'items' => $items, 'excluded' => $excluded,
        'counts' => ['exported' => count($items), 'excluded' => count($excluded)],
    ];
    $legacyEncoded = m2ExchangePrettyJson($legacy);
    if (count($items) <= M2_BULK_MAX_ITEMS && strlen($legacyEncoded) <= M2_CONTENT_IMPORT_MAX_BYTES) {
        return $legacy;
    }
    // Partitioned manifest for large exports: every chunk is independently bounded with the exact
    // serialized JSON array size (brackets and commas included) and digest-checked.
    $chunks = [];
    $current = [];
    $currentBytes = 0;
    $flush = static function () use (&$chunks, &$current, &$currentBytes): void {
        if ($current === []) return;
        $payload = m2ExchangeCompactJson($current);
        $chunks[] = ['index' => count($chunks), 'itemCount' => count($current), 'bytes' => strlen($payload),
            'sha256' => hash('sha256', $payload), 'items' => $current];
        $current = [];
        $currentBytes = 0;
    };
    foreach ($items as $record) {
        $itemPayload = m2ExchangeCompactJson($record);
        $itemBytes = strlen($itemPayload);
        if ($itemBytes > M2_EXCHANGE_MAX_ITEM_BYTES) {
            throw new InvalidArgumentException(m2L('المقال ' . (string) ($record['id'] ?? '') . ' يتجاوز حد السجل الواحد في التصدير؛ لم يُنشأ تصدير مبتور.',
                'Article ' . (string) ($record['id'] ?? '') . ' exceeds the single-record export limit; no truncated export was produced.'));
        }
        if ($current !== []) {
            $candidateBytes = m2ExchangeChunkArrayBytes($currentBytes, count($current), $itemBytes);
            if (count($current) >= M2_EXCHANGE_CHUNK_MAX_ITEMS || $candidateBytes > M2_EXCHANGE_CHUNK_MAX_BYTES) $flush();
        }
        $current[] = $record;
        $currentBytes = m2ExchangeChunkArrayBytes($currentBytes, count($current) - 1, $itemBytes);
        // Oversized individual records (within max item) or max-item chunks get their own single-record chunk.
        if (count($current) >= M2_EXCHANGE_CHUNK_MAX_ITEMS || $currentBytes > M2_EXCHANGE_CHUNK_MAX_BYTES) {
            $payload = m2ExchangeCompactJson($current);
            if (strlen($payload) !== $currentBytes) throw new RuntimeException('Serialized chunk accounting mismatch.');
            $flush();
        }
    }
    $flush();
    if (count($chunks) > M2_EXCHANGE_MAX_CHUNKS) {
        throw new InvalidArgumentException(m2L('عدد شرائح التصدير يتجاوز الحد المدعوم (' . M2_EXCHANGE_MAX_CHUNKS . ').', 'Export chunk count exceeds the supported limit (' . M2_EXCHANGE_MAX_CHUNKS . ').'));
    }
    foreach ($chunks as $chunk) {
        if ($chunk['itemCount'] > 1 && $chunk['bytes'] > M2_EXCHANGE_CHUNK_MAX_BYTES) {
            throw new RuntimeException('Generated multi-record chunk exceeds serialized limit.');
        }
    }
    $payloadBytes = array_sum(array_column($chunks, 'bytes'));
    $chunked = [
        'schemaVersion' => 3, 'kind' => 'madar-content-export/1', 'format' => 'chunked', 'exportedAt' => date(DATE_ATOM),
        'libraryRevision' => (int) $row['revision'], 'contentType' => 'article', 'rightsFilter' => $rightsFiltered,
        'owner' => $owner, 'categories' => $exportCategories, 'excluded' => $excluded,
        'counts' => ['exported' => count($items), 'excluded' => count($excluded), 'chunks' => count($chunks), 'payloadBytes' => $payloadBytes],
        'manifest' => ['totalItems' => count($items), 'totalChunks' => count($chunks),
            'chunkMaxItems' => M2_EXCHANGE_CHUNK_MAX_ITEMS, 'chunkMaxBytes' => M2_EXCHANGE_CHUNK_MAX_BYTES,
            'maxItemBytes' => M2_EXCHANGE_MAX_ITEM_BYTES],
        'chunks' => $chunks,
    ];
    // Final complete serialized export must fit the corresponding outer import bound.
    $outerEncoded = m2ExchangePrettyJson($chunked);
    if (strlen($outerEncoded) > M2_EXCHANGE_MAX_IMPORT_BYTES) {
        throw new InvalidArgumentException(m2L('الحزمة النهائية تتجاوز الحد الخارجي للاستيراد (' . M2_EXCHANGE_MAX_IMPORT_BYTES . ' بايت)؛ لم يُنشأ تصدير غير قابل للاستيراد.',
            'Final export exceeds the outer import bound (' . M2_EXCHANGE_MAX_IMPORT_BYTES . ' bytes); no unimportable export was produced.'));
    }
    return $chunked;
}

function m2ExchangeValidateRecord(mixed $record, int $index, array &$seenIds): array
{
    if (!is_array($record) || array_is_list($record)) throw new InvalidArgumentException(m2L('سجل استيراد غير صالح في العنصر ' . ($index + 1) . '.', 'Invalid import record at item ' . ($index + 1) . '.'));
    $extra = array_diff(array_keys($record), M2_EXCHANGE_RECORD_FIELDS);
    if ($extra !== []) {
        $forbidden = array_intersect($extra, ['rights','approvals','permissions','owner','provenance','createdAt','updatedAt']);
        throw new InvalidArgumentException($forbidden !== []
            ? m2L('حزمة غير موثوقة: لا يُسمح باستيراد صلاحيات/موافقات/تواريخ/حقوق من ملف.', 'Untrusted bundle: permissions/approvals/dates/rights cannot be imported from a file.')
            : m2L('حقول سجل استيراد غير معروفة: ', 'Unknown import record fields: ') . implode(', ', array_slice($extra, 0, 5)));
    }
    $id = $record['id'] ?? null;
    if (!is_string($id) || !articleId($id)) throw new InvalidArgumentException(m2L('كل سجل استيراد يحتاج معرّف مقال صالحًا.', 'Every import record needs a valid article identifier.'));
    if (isset($seenIds[$id])) throw new InvalidArgumentException(m2L('معرّف مقال مكرر في حزمة الاستيراد: ', 'Duplicate article identifier in import bundle: ') . $id);
    $seenIds[$id] = true;
    return ['key' => $id, 'record' => $record];
}

/**
 * Strict import contract for madar-content-export/1:
 * schemaVersion=2 legacy/R02 single bundle and schemaVersion=3 chunked manifest.
 */
function m2ImportBundleValidate(mixed $input): array
{
    $outerBytes = null;
    if (is_string($input)) {
        $outerBytes = strlen($input);
        if ($outerBytes > M2_EXCHANGE_MAX_IMPORT_BYTES) {
            throw new InvalidArgumentException(m2L('ملف الاستيراد يتجاوز الحد الأقصى (' . M2_EXCHANGE_MAX_IMPORT_BYTES . ' بايت).', 'Import file exceeds the maximum size (' . M2_EXCHANGE_MAX_IMPORT_BYTES . ' bytes).'));
        }
        try { $bundle = json_decode($input, true, 64, JSON_THROW_ON_ERROR); }
        catch (JsonException) { throw new InvalidArgumentException(m2L('JSON الاستيراد غير صالح.', 'Import JSON is invalid.')); }
    } else {
        $bundle = $input;
    }
    if (!is_array($bundle) || array_is_list($bundle)) throw new InvalidArgumentException(m2L('حزمة الاستيراد غير صالحة.', 'Import bundle is invalid.'));
    $schema = $bundle['schemaVersion'] ?? null;
    if (!in_array($schema, [2, 3], true)) throw new InvalidArgumentException(m2L('إصدار حزمة الاستيراد غير مدعوم (المطلوب 2 أو 3).', 'Import bundle schemaVersion is unsupported (expected 2 or 3).'));
    $categories = array_key_exists('categories', $bundle) ? m2ExchangeValidateCategoryList($bundle['categories']) : [];
    if ($schema === 2) {
        if ($outerBytes !== null && $outerBytes > M2_CONTENT_IMPORT_MAX_BYTES) {
            throw new InvalidArgumentException(m2L('ملف الاستيراد يتجاوز الحد الأقصى (1 MiB) للحزم الصغيرة.', 'Import file exceeds the small-bundle limit (1 MiB).'));
        }
        $topAllowed = ['schemaVersion','kind','exportedAt','libraryRevision','contentType','rightsFilter','owner','categories','items','excluded','counts'];
        if (array_diff(array_keys($bundle), $topAllowed) !== []) throw new InvalidArgumentException(m2L('حقول حزمة استيراد غير معروفة.', 'Unknown import bundle fields.'));
        if (($bundle['kind'] ?? null) !== 'madar-content-export/1') throw new InvalidArgumentException(m2L('نوع حزمة الاستيراد غير مدعوم.', 'Import bundle kind is unsupported.'));
        if (($bundle['contentType'] ?? null) !== 'article') throw new InvalidArgumentException(m2L('نوع محتوى حزمة الاستيراد غير مدعوم (article فقط).', 'Import bundle contentType is unsupported (article only).'));
        if (array_key_exists('exportedAt', $bundle) && (!is_string($bundle['exportedAt']) || strlen($bundle['exportedAt']) > 80)) throw new InvalidArgumentException(m2L('تاريخ التصدير غير صالح.', 'Invalid export date.'));
        if (array_key_exists('libraryRevision', $bundle) && (!is_int($bundle['libraryRevision']) || $bundle['libraryRevision'] < 1)) throw new InvalidArgumentException(m2L('مراجعة المكتبة في الحزمة غير صالحة.', 'Invalid libraryRevision in bundle.'));
        if (array_key_exists('rightsFilter', $bundle) && !is_bool($bundle['rightsFilter'])) throw new InvalidArgumentException(m2L('قيمة تصفية الحقوق غير صالحة.', 'Invalid rightsFilter value.'));
        if (array_key_exists('owner', $bundle) && !is_array($bundle['owner'])) throw new InvalidArgumentException(m2L('بيانات مالك الحزمة غير صالحة.', 'Invalid bundle owner metadata.'));
        if (array_key_exists('excluded', $bundle) && (!is_array($bundle['excluded']) || !array_is_list($bundle['excluded']))) throw new InvalidArgumentException(m2L('قائمة المستبعد غير صالحة.', 'Invalid excluded list.'));
        if (array_key_exists('counts', $bundle) && !is_array($bundle['counts'])) throw new InvalidArgumentException(m2L('عدّادات الحزمة غير صالحة.', 'Invalid bundle counts.'));
        $items = $bundle['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) > M2_BULK_MAX_ITEMS) {
            throw new InvalidArgumentException(m2L('حزمة الاستيراد يجب أن تحتوي من 0 إلى ' . M2_BULK_MAX_ITEMS . ' عنصرًا.', 'Import bundle must contain 0 to ' . M2_BULK_MAX_ITEMS . ' items.'));
        }
        $out = []; $seenIds = [];
        foreach ($items as $index => $record) $out[] = m2ExchangeValidateRecord($record, $index, $seenIds);
        $keys = array_column($out, 'key');
        $chunks = [];
        if ($out !== []) {
            $chunks[] = ['index' => 0, 'itemCount' => count($out), 'keys' => $keys];
        }
        return ['schemaVersion' => 2, 'format' => 'single', 'kind' => 'madar-content-export/1', 'contentType' => 'article',
            'libraryRevision' => isset($bundle['libraryRevision']) ? (int) $bundle['libraryRevision'] : null,
            'rightsFilter' => (bool) ($bundle['rightsFilter'] ?? false), 'categories' => $categories, 'items' => $out,
            'totalItems' => count($out), 'totalChunks' => count($chunks), 'chunks' => $chunks];
    }
    // schemaVersion 3: chunked manifest bundle.
    $topAllowed = ['schemaVersion','kind','format','exportedAt','libraryRevision','contentType','rightsFilter','owner','categories','excluded','counts','manifest','chunks'];
    if (array_diff(array_keys($bundle), $topAllowed) !== []) throw new InvalidArgumentException(m2L('حقول حزمة استيراد غير معروفة.', 'Unknown import bundle fields.'));
    if (($bundle['kind'] ?? null) !== 'madar-content-export/1') throw new InvalidArgumentException(m2L('نوع حزمة الاستيراد غير مدعوم.', 'Import bundle kind is unsupported.'));
    if (($bundle['format'] ?? null) !== 'chunked') throw new InvalidArgumentException(m2L('تنسيق حزمة الاستيراد غير مدعوم.', 'Import bundle format is unsupported.'));
    if (($bundle['contentType'] ?? null) !== 'article') throw new InvalidArgumentException(m2L('نوع محتوى حزمة الاستيراد غير مدعوم (article فقط).', 'Import bundle contentType is unsupported (article only).'));
    if (array_key_exists('exportedAt', $bundle) && (!is_string($bundle['exportedAt']) || strlen($bundle['exportedAt']) > 80)) throw new InvalidArgumentException(m2L('تاريخ التصدير غير صالح.', 'Invalid export date.'));
    if (array_key_exists('libraryRevision', $bundle) && (!is_int($bundle['libraryRevision']) || $bundle['libraryRevision'] < 1)) throw new InvalidArgumentException(m2L('مراجعة المكتبة في الحزمة غير صالحة.', 'Invalid libraryRevision in bundle.'));
    if (array_key_exists('rightsFilter', $bundle) && !is_bool($bundle['rightsFilter'])) throw new InvalidArgumentException(m2L('قيمة تصفية الحقوق غير صالحة.', 'Invalid rightsFilter value.'));
    if (array_key_exists('owner', $bundle) && !is_array($bundle['owner'])) throw new InvalidArgumentException(m2L('بيانات مالك الحزمة غير صالحة.', 'Invalid bundle owner metadata.'));
    if (array_key_exists('excluded', $bundle) && (!is_array($bundle['excluded']) || !array_is_list($bundle['excluded']))) throw new InvalidArgumentException(m2L('قائمة المستبعد غير صالحة.', 'Invalid excluded list.'));
    $manifest = $bundle['manifest'] ?? null;
    $manifestAllowed = ['totalItems','totalChunks','chunkMaxItems','chunkMaxBytes','maxItemBytes'];
    if (!is_array($manifest) || array_is_list($manifest) || array_diff(array_keys($manifest), $manifestAllowed) !== [] ||
        !isset($manifest['totalItems'], $manifest['totalChunks'], $manifest['chunkMaxItems']) ||
        !is_int($manifest['totalItems']) || $manifest['totalItems'] < 0 || $manifest['totalItems'] > M2_EXCHANGE_MAX_ITEMS ||
        !is_int($manifest['totalChunks']) || $manifest['totalChunks'] < 0 || $manifest['totalChunks'] > M2_EXCHANGE_MAX_CHUNKS ||
        !is_int($manifest['chunkMaxItems']) || $manifest['chunkMaxItems'] < 1 || $manifest['chunkMaxItems'] > M2_EXCHANGE_CHUNK_MAX_ITEMS) {
        throw new InvalidArgumentException(m2L('بيان الحزمة (manifest) غير صالح.', 'Bundle manifest is invalid.'));
    }
    if (array_key_exists('chunkMaxBytes', $manifest) && (!is_int($manifest['chunkMaxBytes']) || $manifest['chunkMaxBytes'] < 1 || $manifest['chunkMaxBytes'] > M2_EXCHANGE_MAX_ITEM_BYTES)) throw new InvalidArgumentException(m2L('حد بايتات الشريحة غير صالح.', 'Invalid chunk byte limit.'));
    if (array_key_exists('maxItemBytes', $manifest) && (!is_int($manifest['maxItemBytes']) || $manifest['maxItemBytes'] < 1 || $manifest['maxItemBytes'] > M2_EXCHANGE_MAX_ITEM_BYTES)) throw new InvalidArgumentException(m2L('حد بايتات السجل غير صالح.', 'Invalid record byte limit.'));
    $counts = $bundle['counts'] ?? null;
    if ($counts !== null) {
        if (!is_array($counts) || array_is_list($counts) || array_diff(array_keys($counts), ['exported','excluded','chunks','payloadBytes']) !== []) throw new InvalidArgumentException(m2L('عدّادات الحزمة غير صالحة.', 'Invalid bundle counts.'));
        if (isset($counts['exported']) && (!is_int($counts['exported']) || $counts['exported'] !== $manifest['totalItems'])) throw new InvalidArgumentException(m2L('عدّاد السجلات لا يطابق بيان الحزمة.', 'Record count does not match bundle manifest.'));
        if (isset($counts['chunks']) && (!is_int($counts['chunks']) || $counts['chunks'] !== $manifest['totalChunks'])) throw new InvalidArgumentException(m2L('عدّاد الشرائح لا يطابق بيان الحزمة.', 'Chunk count does not match bundle manifest.'));
        if (array_key_exists('excluded', $counts) && (!is_int($counts['excluded']) || $counts['excluded'] < 0)) throw new InvalidArgumentException(m2L('عدّاد المستبعد غير صالح.', 'Invalid excluded count.'));
        if (array_key_exists('payloadBytes', $counts) && (!is_int($counts['payloadBytes']) || $counts['payloadBytes'] < 0)) throw new InvalidArgumentException(m2L('عدّاد بايتات الحمولة غير صالح.', 'Invalid payload byte count.'));
    }
    $chunks = $bundle['chunks'] ?? null;
    if (!is_array($chunks) || !array_is_list($chunks) || count($chunks) > M2_EXCHANGE_MAX_CHUNKS) {
        throw new InvalidArgumentException(m2L('شرائح الحزمة غير صالحة أو تتجاوز الحد.', 'Bundle chunks are invalid or exceed the limit.'));
    }
    if (count($chunks) !== $manifest['totalChunks']) throw new InvalidArgumentException(m2L('عدد شرائح الحزمة لا يطابق بيان الحزمة (شريحة مفقودة أو زائدة).', 'Bundle chunk count does not match the manifest (missing or extra chunk).'));
    $out = []; $seenIds = []; $chunkSummaries = []; $payloadBytes = 0;
    $chunkAllowed = ['index','itemCount','bytes','sha256','items'];
    foreach ($chunks as $expectedIndex => $chunk) {
        if (!is_array($chunk) || array_is_list($chunk) || array_diff(array_keys($chunk), $chunkAllowed) !== [] ||
            array_diff($chunkAllowed, array_keys($chunk)) !== []) {
            throw new InvalidArgumentException(m2L('بنية الشريحة غير صالحة أو ناقصة الحقول.', 'Chunk structure is invalid or missing fields.'));
        }
        if (!is_int($chunk['index']) || $chunk['index'] !== $expectedIndex) {
            throw new InvalidArgumentException(m2L('ترتيب شرائح الحزمة مفقود أو مكرر أو غير متطابق.', 'Bundle chunk order is missing, duplicated or mismatched.'));
        }
        $chunkItems = $chunk['items'];
        if (!is_array($chunkItems) || !array_is_list($chunkItems)) throw new InvalidArgumentException(m2L('عناصر الشريحة غير صالحة.', 'Chunk items are invalid.'));
        if (!is_int($chunk['itemCount']) || $chunk['itemCount'] !== count($chunkItems)) throw new InvalidArgumentException(m2L('عدد عناصر الشريحة لا يطابق محتواها.', 'Chunk itemCount does not match content.'));
        if ($chunk['itemCount'] > M2_EXCHANGE_CHUNK_MAX_ITEMS && $chunk['itemCount'] !== 1) throw new InvalidArgumentException(m2L('عدد عناصر الشريحة يتجاوز الحد.', 'Chunk item count exceeds the limit.'));
        if (!is_int($chunk['bytes']) || $chunk['bytes'] < 0) throw new InvalidArgumentException(m2L('حجم الشريحة غير صالح.', 'Invalid chunk byte size.'));
        if (!is_string($chunk['sha256']) || preg_match('/^[a-f0-9]{64}$/D', $chunk['sha256']) !== 1) throw new InvalidArgumentException(m2L('بصمة الشريحة مفقودة أو غير صالحة.', 'Chunk digest is missing or invalid.'));
        $payload = m2ExchangeCompactJson($chunkItems);
        if (strlen($payload) !== $chunk['bytes']) throw new InvalidArgumentException(m2L('حجم الشريحة لا يطابق المحتوى (manifest/payload mismatch).', 'Chunk byte size does not match content (manifest/payload mismatch).'));
        if (!hash_equals($chunk['sha256'], hash('sha256', $payload))) throw new InvalidArgumentException(m2L('بصمة الشريحة لا تطابق المحتوى (شريحة تالفة).', 'Chunk digest does not match content (corrupt chunk).'));
        // Exact serialized-array contract: every multi-record chunk must fit the chunk byte limit;
        // a single-record chunk may exceed the chunk limit only up to the individual-record limit.
        if ($chunk['itemCount'] > 1 && $chunk['bytes'] > M2_EXCHANGE_CHUNK_MAX_BYTES) {
            throw new InvalidArgumentException(m2L('حجم الشريحة يتجاوز الحد.', 'Chunk byte size exceeds the limit.'));
        }
        if (count($out) + count($chunkItems) > M2_EXCHANGE_MAX_ITEMS) throw new InvalidArgumentException(m2L('عدد سجلات الحزمة يتجاوز الحد المدعوم.', 'Bundle record count exceeds the supported limit.'));
        $keys = [];
        foreach ($chunkItems as $itemIndex => $record) {
            $recordPayload = m2ExchangeCompactJson($record);
            if (strlen($recordPayload) > M2_EXCHANGE_MAX_ITEM_BYTES) {
                throw new InvalidArgumentException(m2L('السجل داخل الشريحة يتجاوز حد السجل الواحد (' . M2_EXCHANGE_MAX_ITEM_BYTES . ' بايت).', 'Record inside chunk exceeds the single-record limit (' . M2_EXCHANGE_MAX_ITEM_BYTES . ' bytes).'));
            }
            $validated = m2ExchangeValidateRecord($record, count($out), $seenIds);
            $out[] = $validated;
            $keys[] = $validated['key'];
        }
        $payloadBytes += strlen($payload);
        $chunkSummaries[] = ['index' => $expectedIndex, 'itemCount' => count($chunkItems), 'keys' => $keys,
            'bytes' => strlen($payload), 'sha256' => $chunk['sha256']];
    }
    if (count($out) !== $manifest['totalItems']) throw new InvalidArgumentException(m2L('إجمالي السجلات لا يطابق بيان الحزمة.', 'Total records do not match the bundle manifest.'));
    if ($counts !== null && isset($counts['payloadBytes']) && $counts['payloadBytes'] !== $payloadBytes) throw new InvalidArgumentException(m2L('إجمالي بايتات الحمولة لا يطابق الشرائح.', 'Total payload bytes do not match the chunks.'));
    return ['schemaVersion' => 3, 'format' => 'chunked', 'kind' => 'madar-content-export/1', 'contentType' => 'article',
        'libraryRevision' => isset($bundle['libraryRevision']) ? (int) $bundle['libraryRevision'] : null,
        'rightsFilter' => (bool) ($bundle['rightsFilter'] ?? false), 'categories' => $categories, 'items' => $out,
        'totalItems' => count($out), 'totalChunks' => count($chunkSummaries), 'chunks' => $chunkSummaries,
        'manifest' => $manifest];
}

/** Per-batch summary used by bulk preview/result views. */
function m2ExchangeBatchSummary(array $chunks, array $statusByKey): array
{
    $out = [];
    foreach ($chunks as $chunk) {
        if (!is_array($chunk) || !isset($chunk['keys']) || !is_array($chunk['keys'])) continue;
        $counts = [];
        foreach ($chunk['keys'] as $key) {
            $status = (string) ($statusByKey[(string) $key] ?? 'unknown');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        $out[] = ['index' => (int) ($chunk['index'] ?? count($out)), 'itemCount' => (int) ($chunk['itemCount'] ?? count($chunk['keys'])),
            'ready' => (int) ($counts['ready'] ?? 0), 'invalid' => (int) ($counts['invalid'] ?? 0),
            'unchanged' => (int) ($counts['unchanged'] ?? 0), 'applied' => (int) ($counts['applied'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0), 'counts' => $counts];
    }
    return $out;
}

/** Collect referenced category IDs from import item records in encounter order. */
function m2ExchangeReferencedCategoryIds(array $items): array
{
    $ids = [];
    foreach ($items as $item) {
        $record = is_array($item) ? ($item['record'] ?? null) : null;
        if (!is_array($record)) continue;
        $categoryId = $record['categoryId'] ?? null;
        if (is_string($categoryId) && $categoryId !== '' && !in_array($categoryId, $ids, true)) $ids[] = $categoryId;
    }
    return $ids;
}

/**
 * Revalidate and apply previewed category dependencies inside the caller's transaction.
 * Existing category metadata is never overwritten without an explicit preview policy.
 */
function m2ExchangeApplyImportCategories(array $job, array &$draft, int $now, array $items = []): array
{
    $options = is_array($job['payload']['options'] ?? null) ? $job['payload']['options'] : [];
    $categoriesInput = m2ExchangeValidateCategoryList($options['categories'] ?? []);
    $policy = (string) ($options['category_policy'] ?? 'block');
    if (!in_array($policy, ['block','keep','update'], true)) throw new InvalidArgumentException(m2L('سياسة حل تعارض التصنيفات غير معروفة.', 'Unknown category conflict resolution policy.'));
    $previewRows = is_array($options['category_plan'] ?? null) ? $options['category_plan'] : [];
    $importById = [];
    foreach ($categoriesInput as $category) {
        if (is_array($category) && is_string($category['id'] ?? null) && !isset($importById[$category['id']])) $importById[$category['id']] = $category;
    }
    $targetMap = [];
    foreach (articleCategories($draft) as $targetCategory) {
        if (is_array($targetCategory) && is_string($targetCategory['id'] ?? null) && !isset($targetMap[$targetCategory['id']])) $targetMap[$targetCategory['id']] = $targetCategory;
    }
    if ($previewRows === []) {
        // Defensive compatibility for jobs constructed without a stored preview plan.
        $plan = m2ExchangeCategoryPlan($draft, $categoriesInput, $policy, m2ExchangeReferencedCategoryIds($items));
        $previewRows = [];
        foreach ($plan['rows'] as $row) {
            $previewRows[] = ['id' => $row['id'], 'status' => $row['status'], 'action' => $row['action'],
                'valid' => $row['valid'], 'detail' => $row['detail'], 'beforeHash' => $row['beforeHash'], 'afterHash' => $row['afterHash']];
        }
    }
    $issues = [];
    $results = [];
    $changed = false;
    foreach ($previewRows as $previewRow) {
        $id = is_string($previewRow['id'] ?? null) ? $previewRow['id'] : '';
        $status = (string) ($previewRow['status'] ?? 'invalid');
        $action = (string) ($previewRow['action'] ?? 'invalid');
        $valid = !empty($previewRow['valid']);
        $beforeHash = (string) ($previewRow['beforeHash'] ?? '');
        $afterHash = (string) ($previewRow['afterHash'] ?? '');
        $exists = $id !== '' && isset($targetMap[$id]);
        $currentHash = $exists ? m2ExchangeCategoryHash($targetMap[$id]) : '';
        $resultDetail = (string) ($previewRow['detail'] ?? '');
        $outcome = 'unchanged';
        $fail = static function (string $detail) use (&$issues, $id, &$resultDetail): void {
            $issues[$id] = $detail;
            $resultDetail = $detail;
        };
        if ($id === '' || !$valid || in_array($status, ['invalid'], true) || in_array($action, ['invalid','blocked'], true)) {
            if ($id !== '' && !$valid) $issues[$id] = $resultDetail !== '' ? $resultDetail : m2L('تبعية تصنيف غير صالحة أو غير محلولة.', 'Invalid or unresolved category dependency.');
            $outcome = 'blocked';
        } elseif ($status === 'new' && $action === 'create') {
            $importRaw = $importById[$id] ?? null;
            if (!is_array($importRaw) || !m2ExchangeCategoryValid($importRaw) || m2ExchangeCategoryHash($importRaw) !== $afterHash) {
                $fail(m2L('تعارض: تعريف التصنيف الجديد تغيّر أو أصبح غير صالح منذ المعاينة.', 'Conflict: new category definition changed or became invalid since preview.'));
                $outcome = 'failed';
            } elseif (!$exists) {
                try {
                    $canonical = m2ExchangeCategoryComparable($importRaw);
                    $draft = articleApply($draft, [['kind' => 'category', 'operation' => 'create', 'record' => $canonical]], $now);
                    $targetMap = [];
                    foreach (articleCategories($draft) as $cat) if (is_array($cat) && is_string($cat['id'] ?? null) && !isset($targetMap[$cat['id']])) $targetMap[$cat['id']] = $cat;
                    $changed = true; $outcome = 'created';
                    $resultDetail = m2L('أُنشئ التصنيف في مسودة المكتبة.', 'Category created in the library draft.');
                } catch (Throwable $failure) {
                    $fail(m2L('فشل إنشاء التصنيف: ', 'Category creation failed: ') . ($failure instanceof InvalidArgumentException ? $failure->getMessage() : m2L('خطأ غير متوقع.', 'unexpected error.')));
                    $outcome = 'failed';
                }
            } elseif ($currentHash === $afterHash) {
                $outcome = 'already_applied';
            } else {
                $fail(m2L('تعارض: أُنشئ تصنيف بالمعرّف نفسه ببيانات مختلفة بعد المعاينة؛ لم يُستبدل.', 'Conflict: a category with the same ID appeared with different metadata after preview; it was not overwritten.'));
                $outcome = 'failed';
            }
        } elseif (in_array($status, ['unchanged','existing'], true) || ($status === 'conflicting' && $action === 'none')) {
            if (!$exists || !hash_equals($beforeHash, $currentHash)) {
                $fail(m2L('تعارض: تغيّر التصنيف الحالي أو حُذف منذ المعاينة؛ راجع التبعية وأعد المعاينة.', 'Conflict: the existing category changed or was removed since preview; review the dependency and re-preview.'));
                $outcome = 'failed';
            } elseif ($status === 'conflicting') {
                $outcome = 'kept_existing';
            } else {
                $outcome = 'verified';
            }
        } elseif ($status === 'conflicting' && $action === 'update') {
            $importRaw = $importById[$id] ?? null;
            if (!is_array($importRaw) || !m2ExchangeCategoryValid($importRaw) || m2ExchangeCategoryHash($importRaw) !== $afterHash) {
                $fail(m2L('تعارض: تعريف التصنيف المستورد تغيّر أو أصبح غير صالح منذ المعاينة.', 'Conflict: imported category definition changed or became invalid since preview.'));
                $outcome = 'failed';
            } elseif ($exists && $currentHash === $afterHash) {
                $outcome = 'already_applied';
            } elseif ($exists && hash_equals($beforeHash, $currentHash)) {
                try {
                    $canonical = m2ExchangeCategoryComparable($importRaw);
                    $draft = articleApply($draft, [['kind' => 'category', 'operation' => 'update', 'record' => $canonical]], $now);
                    $targetMap = [];
                    foreach (articleCategories($draft) as $cat) if (is_array($cat) && is_string($cat['id'] ?? null) && !isset($targetMap[$cat['id']])) $targetMap[$cat['id']] = $cat;
                    $changed = true; $outcome = 'updated';
                    $resultDetail = m2L('حُدّث التصنيف الحالي بتحديد صريح من الحزمة.', 'Existing category updated by explicit imported-metadata policy.');
                } catch (Throwable $failure) {
                    $fail(m2L('فشل تحديث التصنيف: ', 'Category update failed: ') . ($failure instanceof InvalidArgumentException ? $failure->getMessage() : m2L('خطأ غير متوقع.', 'unexpected error.')));
                    $outcome = 'failed';
                }
            } else {
                $fail(m2L('تعارض: تغيّر التصنيف الحالي بعد المعاينة؛ لم تُكتب البيانات المستوردة فوق الأحدث.', 'Conflict: existing category changed after preview; imported data was not written over newer state.'));
                $outcome = 'failed';
            }
        } else {
            $fail(m2L('تبعية تصنيف غير صالحة أو غير محلولة.', 'Invalid or unresolved category dependency.'));
            $outcome = 'failed';
        }
        $results[] = ['id' => $id, 'status' => $status, 'action' => $action, 'outcome' => $outcome,
            'detail' => $resultDetail, 'beforeHash' => $beforeHash, 'afterHash' => $afterHash];
    }
    return ['issues' => $issues, 'results' => $results, 'changed' => $changed,
        'categories' => array_values(articleCategories($draft))];
}

/**
 * Apply a pending article_import job atomically inside the caller's transaction.
 * Revalidates category dependencies, supports forward references and cycles,
 * isolates missing/stale items, and updates the library draft once.
 */
function m2ExchangeApplyImportBatch(PDO $db, array $user, array $job, array $items, array $itemRows, array &$draft, int $currentRevision): array
{
    m2BulkActionAuthorized($user, 'article_import');
    $now = time();
    $previewRevision = (int) ($job['preview_revision'] ?? 0) ?: (int) $job['library_revision'];
    $categoryApply = m2ExchangeApplyImportCategories($job, $draft, $now, $items);
    $categoryIssues = $categoryApply['issues'];
    $categoryChanged = $categoryApply['changed'];
    $categoryResults = $categoryApply['results'];
    $rows = [];
    foreach ($draft['library']['articles'] ?? [] as $article) if (is_array($article) && is_string($article['id'] ?? null)) $rows[$article['id']] = $article;
    $categories = array_values(articleCategories($draft));
    $updates = [];
    $candidates = [];
    foreach ($items as $index => $item) {
        $key = is_array($item) ? (string) ($item['key'] ?? ('item-' . $index)) : (string) $item;
        $existing = $itemRows[$key] ?? null;
        if ($existing === null) continue;
        if (in_array($existing['status'], ['applied','invalid','unchanged','skipped'], true)) continue;
        $fail = static function (string $detail) use ($key, &$updates): void {
            $updates[$key] = ['status' => 'failed', 'detail' => $detail, 'afterHash' => ''];
        };
        try {
            if ((int) $existing['item_revision'] !== $previewRevision) {
                $fail(m2L('تعارض: ربط العنصر بمراجعة معاينة غير متطابق.', 'Conflict: item preview revision binding mismatch.'));
                continue;
            }
            $recordInput = is_array($item) ? ($item['record'] ?? null) : null;
            if (!is_array($recordInput)) throw new InvalidArgumentException(m2L('سجل العنصر مفقود.', 'Item record is missing.'));
            $categoryId = $recordInput['categoryId'] ?? null;
            if (is_string($categoryId) && $categoryId !== '' && isset($categoryIssues[$categoryId])) {
                throw new InvalidArgumentException($categoryIssues[$categoryId]);
            }
            $nextInput = array_intersect_key($recordInput, array_flip(['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured']));
            $mode = (string) ($existing['operation_mode'] ?? '');
            $current = $rows[$key] ?? null;
            $expectedHash = (string) $existing['before_hash'];
            if ($mode === 'create') {
                if ($current !== null || $expectedHash !== '') throw new InvalidArgumentException(m2L('تعارض: أُنشئ مقال بالمعرّف نفسه بعد المعاينة؛ لم يُستبدل.', 'Conflict: an article with this ID was created after preview; it was not replaced.'));
                $base = m2ArticleBaseRecord(['id' => $key]);
                $next = m2WorkspaceInput($key, $nextInput, $categories, $base);
                $candidates[$key] = ['mode' => 'create', 'next' => $next];
            } elseif ($mode === 'update') {
                if ($current === null) throw new InvalidArgumentException(m2L('تعارض: لم يعد المقال موجودًا بعد المعاينة.', 'Conflict: the article no longer exists after preview.'));
                if (preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1 || !hash_equals($expectedHash, m2ArticleHash($current))) {
                    throw new InvalidArgumentException(m2L('تعارض: عُدّل المقال منذ معاينة الاستيراد؛ لم تُكتب النسخة القديمة.', 'Conflict: the article changed since import preview; the older version was not written.'));
                }
                $next = m2WorkspaceInput($key, $nextInput, $categories, $current);
                $candidates[$key] = ['mode' => 'update', 'next' => $next];
            } else {
                throw new InvalidArgumentException(m2L('وضع استيراد غير صالح.', 'Invalid import mode.'));
            }
        } catch (Throwable $failure) {
            $fail($failure instanceof InvalidArgumentException ? $failure->getMessage() : m2L('فشل: ', 'Failure: ') . get_class($failure));
        }
    }
    // Resolve relationships across chunks (forward references and cycles are supported when both records are in the batch or existing).
    $blocked = [];
    do {
        $available = array_fill_keys(array_keys($rows), true);
        foreach ($candidates as $key => $candidate) if (!isset($blocked[$key])) $available[$key] = true;
        $loop = false;
        foreach ($candidates as $key => $candidate) {
            if (isset($blocked[$key])) continue;
            foreach ($candidate['next']['relatedIds'] ?? [] as $relatedId) {
                if (!is_string($relatedId) || !isset($available[$relatedId])) {
                    $blocked[$key] = m2L('مرجع مقال غير موجود: ', 'Related article not found: ') . (is_string($relatedId) ? $relatedId : '?');
                    $loop = true;
                    break;
                }
            }
        }
    } while ($loop);
    foreach ($blocked as $key => $detail) {
        $updates[$key] = ['status' => 'failed', 'detail' => $detail, 'afterHash' => ''];
        unset($candidates[$key]);
    }
    if ($candidates === []) return ['changed' => $categoryChanged, 'updates' => $updates, 'categories' => $categoryResults];
    $finalRows = $rows;
    $applied = [];
    foreach ($candidates as $key => $candidate) {
        $previous = $finalRows[$key] ?? ['createdAt' => $now];
        $nextRow = array_replace($previous, $candidate['next']);
        if ($nextRow !== $previous) $nextRow['updatedAt'] = $now;
        $finalRows[$key] = $nextRow;
        $applied[$key] = $candidate['mode'];
    }
    // Final full validation (all rows and their related references are present now).
    $valid = true;
    try {
        foreach ($applied as $key => $mode) {
            articleValidate($finalRows[$key], $categories, false);
            foreach ($finalRows[$key]['relatedIds'] ?? [] as $relatedId) {
                if (!isset($finalRows[$relatedId])) throw new InvalidArgumentException(m2L('مرجع مقال غير موجود: ', 'Related article not found: ') . $relatedId);
            }
        }
    } catch (Throwable $failure) {
        $valid = false;
    }
    if (!$valid) {
        // Isolate any final validation failure by retrying candidates one-by-one against the stable base.
        $finalRows = $rows;
        $singleApplied = [];
        foreach ($candidates as $key => $candidate) {
            $trial = $finalRows;
            $previous = $trial[$key] ?? ['createdAt' => $now];
            $nextRow = array_replace($previous, $candidate['next']);
            if ($nextRow !== $previous) $nextRow['updatedAt'] = $now;
            $trial[$key] = $nextRow;
            try {
                articleValidate($trial[$key], $categories, false);
                foreach ($trial[$key]['relatedIds'] ?? [] as $relatedId) if (!isset($trial[$relatedId])) throw new InvalidArgumentException(m2L('مرجع مقال غير موجود: ', 'Related article not found: ') . $relatedId);
                $finalRows = $trial;
                $singleApplied[$key] = $candidate['mode'];
            } catch (Throwable $failure) {
                $updates[$key] = ['status' => 'failed', 'detail' => $failure instanceof InvalidArgumentException ? $failure->getMessage() : m2L('فشل تحقق السجل.', 'Record validation failed.'), 'afterHash' => ''];
            }
        }
        $applied = $singleApplied;
    }
    if ($applied === []) return ['changed' => $categoryChanged, 'updates' => $updates, 'categories' => $categoryResults];
    // If some candidates were dropped in the fallback, re-check related refs against the final rows.
    foreach (array_keys($applied) as $key) {
        foreach ($finalRows[$key]['relatedIds'] ?? [] as $relatedId) {
            if (!isset($finalRows[$relatedId])) {
                unset($applied[$key]);
                $updates[$key] = ['status' => 'failed', 'detail' => m2L('مرجع مقال غير موجود: ', 'Related article not found: ') . $relatedId, 'afterHash' => ''];
                // Remove unapplied create row so nothing inconsistent remains.
                if (($candidates[$key]['mode'] ?? '') === 'create') unset($finalRows[$key]);
                break;
            }
        }
    }
    if ($applied === []) return ['changed' => $categoryChanged, 'updates' => $updates, 'categories' => $categoryResults];
    $draft['library']['articles'] = array_values($finalRows);
    $draft['library']['articleCategories'] = $categories;
    $draft['library']['articleSchemaVersion'] = 1;
    foreach ($applied as $key => $mode) {
        $updates[$key] = ['status' => 'applied', 'detail' => $mode === 'create' ? m2L('أُنشئت مسودة مقال جديدة.', 'New article draft created.') : m2L('حُدّثت مسودة المقال.', 'Article draft updated.'), 'afterHash' => m2ArticleHash($finalRows[$key])];
    }
    return ['changed' => true, 'updates' => $updates, 'categories' => $categoryResults];
}
