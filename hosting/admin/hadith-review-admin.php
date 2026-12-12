<?php
declare(strict_types=1);

require_once __DIR__ . '/status-ui.php';
require_once __DIR__ . '/hadith-review.php';
require_once __DIR__ . '/hadith-review-batch.php';

/*
 * Dashboard actions for editorial reviews. Roles are checked by ACTION_ROLES before an action runs and again by the review layer.
 *   save / submit ........ editors, reviewers, owner
 *   approve, needs changes, reject, resolve, reopen ... reviewers and owner
 *   rights ............... owner only (an owner's approval of text is not a verification of rights; this is a separate, noted decision)
 * Nothing here publishes anything or changes a hadith: a review is an observation.
 */

function hadithReviewStatusLabel(string $status): string
{
    return ['draft' => 'مسودة', 'in_review' => 'قيد المراجعة', 'needs_changes' => 'تحتاج تعديلًا', 'approved' => 'معتمد', 'rejected' => 'مرفوضة',
        'resolved' => 'عولجت', 'stale' => 'قديمة (تغيّر المحتوى)'][$status] ?? $status;
}

function hadithReviewSeverityLabel(string $severity): string
{
    return ['low' => 'منخفضة', 'medium' => 'متوسطة', 'high' => 'عالية', 'critical' => 'حرجة'][$severity] ?? $severity;
}

function hadithReviewRightsLabel(string $rights): string
{
    return ['pending' => 'الحقوق قيد التحقق', 'permitted' => 'مسموح', 'restricted' => 'مقيّد'][$rights] ?? $rights;
}

/** The review item a person's form describes. */
function hadithReviewItemFromForm(): array
{
    $json = static function (string $name): mixed {
        $raw = field($name);
        if (trim($raw) === '') return null;
        if (strlen($raw) > 65536) throw new InvalidArgumentException($name . ': too long');
        try {
            return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('راجع صيغة JSON في ' . $name);
        }
    };
    $id = field('review_id');
    $item = ['op' => $id === '' ? 'create' : 'update', 'hadithId' => field('hadith_id'), 'fieldPath' => field('field_path'), 'language' => field('language'),
        'category' => field('category'), 'issueType' => field('issue_type'), 'severity' => field('severity'), 'originalExcerpt' => field('original_excerpt'),
        'suggestedText' => ['ar' => field('suggested_ar'), 'en' => field('suggested_en')], 'reason' => ['ar' => field('reason_ar'), 'en' => field('reason_en')],
        'sourceId' => field('source_id') === '' ? null : field('source_id'), 'groupId' => field('group_id') === '' ? null : field('group_id')];
    if (field('original_hash') !== '') $item['originalHash'] = field('original_hash');
    $references = $json('references');
    $item['references'] = $references ?? [];
    $alignment = $json('alignment');
    if ($alignment !== null) $item['alignment'] = $alignment;
    if ($id !== '') {
        $item['id'] = $id;
        $item['expectedReviewRevision'] = integer(field('revision') === '' ? '0' : field('revision'), 1, PHP_INT_MAX);
    }
    return $item;
}

/** @return string the notice shown after the action */
function hadithReviewAdminChange(PDO $db, array $user, string $action): string
{
    hadithReviewMigrate($db);
    $id = field('id');
    $revision = static fn (): int => integer(field('revision') === '' ? '0' : field('revision'), 1, PHP_INT_MAX);
    switch ($action) {
        case 'hadith_review_save':
            $result = hadithReviewSave($db, $user, hadithReviewItemFromForm());
            return match ($result['status']) {
                'created' => 'حُفظت مراجعة جديدة كمسودة (' . $result['id'] . '). لم يتغير الحديث.',
                'updated' => 'حُدّثت المراجعة وعادت مسودة (الإصدار ' . $result['reviewRevision'] . '). لم يتغير الحديث.',
                'duplicate' => 'هذه المراجعة موجودة (' . $result['id'] . '). لم يُنشأ شيء.',
                default => 'لا تغيير في المراجعة.',
            } . ($result['warnings'] !== [] ? ' تنبيهات: ' . implode(' · ', array_slice($result['warnings'], 0, 3)) : '');
        case 'hadith_review_submit':
        case 'hadith_review_approve':
        case 'hadith_review_changes':
        case 'hadith_review_reject':
        case 'hadith_review_resolve':
        case 'hadith_review_reopen':
            $to = ['hadith_review_submit' => 'in_review', 'hadith_review_approve' => 'approved', 'hadith_review_changes' => 'needs_changes', 'hadith_review_reject' => 'rejected',
                'hadith_review_resolve' => 'resolved', 'hadith_review_reopen' => 'draft'][$action];
            $result = hadithReviewTransition($db, $user, $id, $to, $revision(), field('note'));
            if (($result['stale'] ?? false) === true) return 'تغيّر المحتوى الذي كُتبت عنه المراجعة، فصارت قديمة ولم تُعتمد. قارنها من جديد ثم حدّثها.';
            return 'أصبحت المراجعة: ' . hadithReviewStatusLabel($to) . '. الاعتماد لا يعني النشر ولا تطبيق الاقتراح.';
        case 'hadith_review_batch_commit':
            $preview = $_SESSION['hadith_review_batch'] ?? null;
            if (!is_array($preview) || $preview['actor'] !== hadithActor($user) || $preview['expires'] < time()
                || !hash_equals($preview['token'], field('review_token')) || field('hadith_confirm') !== 'yes') {
                throw new InvalidArgumentException('Preview and confirm the review batch first');
            }
            hadithReviewBatchCommit($db, $user, $preview);
            unset($_SESSION['hadith_review_batch']);
            return 'سُجّل القرار لكل مراجعة في الاختيار (' . count($preview['items']) . ').';
    }
    throw new InvalidArgumentException('Unknown review action');
}

/** The filters in the address, checked (the same names as the MCP tool). */
function hadithReviewFiltersFromQuery(array $query): array
{
    $names = ['bookId' => 'book', 'hadithId' => 'hadith', 'hadithNumber' => 'number', 'category' => 'category', 'language' => 'language', 'issueType' => 'issue',
        'severity' => 'severity', 'status' => 'status', 'rightsStatus' => 'rights', 'groupId' => 'group', 'sourceId' => 'source', 'query' => 'q'];
    $in = [];
    foreach ($names as $filter => $param) {
        if (isset($query[$param]) && is_string($query[$param]) && $query[$param] !== '') $in[$filter] = $query[$param];
    }
    return hadithReviewFilters($in);
}

/**
 * The answer to GET ?hadith_review_export=json|csv[&after=<cursor>] with the same filters: a page of up to 1000 reviews, for reviewers and
 * the owner only. Returned (not sent) so that it can be tested; hadithReviewServeExport() sends it.
 *
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function hadithReviewExportResponse(PDO $db, array $user, string $method, array $get): array
{
    $refuse = static fn (int $status): array => ['status' => $status, 'headers' => [], 'body' => ''];
    if ($method !== 'GET') return $refuse(405);
    if (!in_array($user['role'] ?? '', HADITH_ROLES_REVIEW, true)) return $refuse(403);
    $format = $get['hadith_review_export'] ?? '';
    if (!in_array($format, ['json', 'csv'], true)) return $refuse(400);
    try {
        $filters = hadithReviewFiltersFromQuery($get);
        $after = isset($get['after']) && is_string($get['after']) && ctype_digit($get['after']) ? (int) $get['after'] : 0;
        $page = hadithReviewExportPage($db, $filters, $after, 1000);
    } catch (InvalidArgumentException) {
        return $refuse(400);
    }
    $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
    if ($page['nextCursor'] !== null) $headers['X-Next-Cursor'] = (string) $page['nextCursor'];
    if ($format === 'json') {
        return ['status' => 200, 'headers' => $headers + ['Content-Type' => 'application/json; charset=utf-8', 'Content-Disposition' => 'attachment; filename="hadith-editorial-reviews.json"'],
            'body' => hadithJson(['schemaVersion' => HADITH_REVIEW_SCHEMA_VERSION, 'filters' => $filters, 'count' => count($page['rows']), 'nextCursor' => $page['nextCursor'], 'rows' => $page['rows']], true)];
    }
    return ['status' => 200, 'headers' => $headers + ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="hadith-editorial-reviews.csv"'],
        'body' => hadithReviewExportCsv($page['rows'])];
}

function hadithReviewServeExport(PDO $db, array $user): never
{
    $response = hadithReviewExportResponse($db, $user, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $_GET);
    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) header($name . ': ' . $value);
    echo $response['body'];
    exit;
}

/** Keep the private editorial queue and decision rules in the Hadith module. */
function hadithQueueRows(PDO $db, callable $reviewLink): array
{
    hadithReviewMigrate($db);
    $open = ['in_review', 'needs_changes', 'stale'];
    $counts = hadithReviewCounts($db, [], 'status');
    $count = array_sum(array_intersect_key($counts, array_flip($open)));
    if ($count === 0) return [0, []];
    $query = $db->query("SELECT id, review_revision, hadith_id, field_path, status FROM hadith_reviews WHERE status IN ('in_review', 'needs_changes', 'stale') ORDER BY updated_at DESC, id");
    $rows = [];
    foreach ($query as $row) {
        $rows[] = [$row['hadith_id'] . ' · ' . $row['field_path'], adminStateChip($row['status'], hadithReviewStatusLabel($row['status'])),
            $reviewLink('hadith_editor', ['tab' => 'archive', 'id' => $row['hadith_id']]), $row['status'] === 'in_review' ? $row['id'] . '|' . $row['review_revision'] : null];
    }
    return [$count, $rows];
}

function hadithQueueApprove(PDO $db, array $user, string $id, int $revision, string $note): void
{
    $row = hadithReviewRow($db, $id);
    if (($row['status'] ?? '') !== 'in_review') throw new InvalidArgumentException('الملاحظة ليست قيد المراجعة.');
    $result = hadithReviewTransition($db, $user, $id, 'approved', $revision, $note);
    if (!empty($result['stale'])) throw new InvalidArgumentException('تغيّر النص.');
}
