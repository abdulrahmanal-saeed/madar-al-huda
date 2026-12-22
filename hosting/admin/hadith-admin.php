<?php
declare(strict_types=1);

require_once __DIR__ . '/import-wizard.php';

require_once __DIR__ . '/status-ui.php';
require_once __DIR__ . '/hadith-package.php';
require_once __DIR__ . '/hadith-import.php';
require_once __DIR__ . '/hadith-review-admin.php';
require_once __DIR__ . '/hadith-pipeline.php';
require_once __DIR__ . '/hadith-workspace.php';
require_once __DIR__ . '/hadith-release-admin.php';
require_once __DIR__ . '/m1-publish-m4.php';

/**
 * Actions that can change what the app downloads or reads. Some usually do not (a source licence, a review decision, the
 * completeness rules): the gate measures the effect and lets those run at once when nothing published moves.
 */
const HADITH_GATED_ACTIONS = ['hadith_publish', 'hadith_archive', 'hadith_bulk_publish', 'hadith_rollback', 'hadith_package_build',
    'hadith_source_save', 'hadith_submit', 'hadith_approve', 'hadith_reject', 'hadith_bulk_submit', 'hadith_bulk_approve', 'hadith_editorial_commit', 'hadith_workspace_commit', 'hadith_workspace_policy', 'hadith_workspace_exception', 'hadith_workspace_enroll', 'hadith_editorial_ready'];

/*
 * Dashboard actions for the hadith encyclopedia. Roles are checked twice:
 * by ACTION_ROLES before an action runs, and again by the storage layer.
 */

const HADITH_EDITOR_LIST_FIELDS = [
    'editorialNarrators' => 'الرواة الموثّقون', 'benefits' => 'الفوائد', 'words' => 'معاني الكلمات',
    'gradings' => 'أحكام العلماء', 'references' => 'المراجع', 'topics' => 'الموضوعات', 'entries' => 'مواضع الحديث في الكتب',
    'editorialGlossary' => 'معجم الألفاظ', 'editorialEnrichment' => 'شروح وفوائد وروايات موازية وتوضيحات الترجمة',
    'editorialWarnings' => 'التنبيهات العلمية',
];

function hadithAdminJson(string $raw): array
{
    if (strlen($raw) > 1048576) throw new InvalidArgumentException('JSON exceeds 1 MiB');
    try {
        $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('راجع صيغة JSON.');
    }
    if (!is_array($value) || ($value !== [] && array_is_list($value))) throw new InvalidArgumentException('JSON must be an object');
    return $value;
}

function hadithAdminKind(string $kind): string
{
    if (!in_array($kind, HADITH_KINDS, true)) throw new InvalidArgumentException('Unknown kind');
    return $kind;
}

/**
 * The text fields a person edits in the form, applied onto the latest saved record. Lists (gradings,
 * benefits, words, references, topics, entries) are not touched by the form, so editing a title cannot
 * lose them; they stay editable in the JSON box. Wording from a protected source is still refused by
 * the storage layer.
 *
 * @return array<string, mixed>
 */
function hadithApplyForm(PDO $db, string $kind, string $id, int $expected): array
{
    $bilingual = static fn (string $name): array => ['ar' => field($name . '_ar'), 'en' => field($name . '_en')];
    $latest = $id === '' || $expected === 0 ? null : hadithLatestBody($db, $kind, $id);
    if ($expected > 0 && $latest === null) throw new InvalidArgumentException('السجل غير موجود.');
    $body = $latest ?? ['id' => $id, 'stableId' => $id];
    $apply = static function (array $names) use (&$body, $bilingual): void {
        foreach ($names as $name) $body[$name] = $bilingual($name);
    };
    switch ($kind) {
        case 'hadith':
            $apply(['title', 'text', 'intro', 'explanation', 'takhrij', 'editorNote']);
            $body['narrator'] = ['id' => field('narrator_id') === '' ? ($body['narrator']['id'] ?? null) : field('narrator_id'),
                'ar' => field('narrator_ar'), 'en' => field('narrator_en')];
            $body['isnad'] = field('isnad');
            foreach (HADITH_EDITOR_LIST_FIELDS as $name => $_label) {
                if (!array_key_exists('hadith_' . $name, $_POST)) continue;
                try { $value = json_decode(field('hadith_' . $name), true, 64, JSON_THROW_ON_ERROR); }
                catch (JsonException) { throw new InvalidArgumentException('راجع صيغة ' . $name); }
                if (!is_array($value) || !array_is_list($value)) throw new InvalidArgumentException($name . ' must be a list');
                $body[$name] = $value;
            }
            $body += ['legacyId' => null, 'sources' => [], 'sourceVersion' => '', 'references' => [], 'gradings' => [], 'benefits' => [],
                'words' => [], 'topics' => [], 'entries' => []];
            break;
        case 'chapter':
            $apply(['title', 'description', 'intro']);
            $body += ['bookId' => field('book_id'), 'parentId' => null, 'sortOrder' => 0];
            if ($expected === 0) {
                $body['bookId'] = field('book_id');
                $body['parentId'] = field('parent_id') === '' ? null : field('parent_id');
                $body['sortOrder'] = integer(field('sort_order') === '' ? '0' : field('sort_order'), 0, 100000);
            }
            break;
        case 'book':
            $apply(['title', 'author', 'description']);
            $body['edition'] = field('edition');
            $body['coverUrl'] = field('cover_url');
            $body += ['sortOrder' => 0];
            break;
    }
    return $body;
}

/** "kind|id|revision" rows ticked in a list. */
function hadithAdminBulkItems(mixed $posted): array
{
    if (!is_array($posted)) return [];
    if (count($posted) > 200) throw new InvalidArgumentException('الحد الأقصى 200 سجل في المرة.');
    $items = [];
    foreach ($posted as $value) {
        if (!is_string($value) || preg_match('/^(hadith|book|chapter|topic|relationship)\|([A-Za-z0-9:_.-]{1,90})\|(\d{1,9})$/D', $value, $m) !== 1) {
            throw new InvalidArgumentException('Invalid selection');
        }
        $items[] = ['kind' => $m[1], 'id' => $m[2], 'revision' => (int) $m[3]];
    }
    return $items;
}

/** What the publication gate needs to know about one hadith action. The action itself stays in hadithAdminChange. */
function hadithAdminGate(array $user, string $action): array
{
    $workspace = $action === 'hadith_workspace_commit' ? ($_SESSION['hadith_workspace_preview'] ?? null) : null;
    $items = match ($action) {
        'hadith_bulk_publish', 'hadith_bulk_submit', 'hadith_bulk_approve' => hadithAdminBulkItems($_POST['items'] ?? null),
        'hadith_workspace_commit' => array_map(static fn (int|string $id): array => ['kind' => 'hadith', 'id' => (string) $id], array_keys(is_array($workspace['items'] ?? null) ? $workspace['items'] : [])),
        'hadith_publish', 'hadith_archive', 'hadith_rollback', 'hadith_submit', 'hadith_approve', 'hadith_reject' => [['kind' => hadithAdminKind(field('kind')), 'id' => field('id')]],
        'hadith_workspace_exception', 'hadith_editorial_ready' => [['kind' => 'hadith', 'id' => field('id')]],
        default => [],
    };
    return m1HadithSpec($action, match ($action) { 'hadith_archive' => 'withdraw', 'hadith_rollback' => 'rollback', 'hadith_bulk_publish' => 'bulk', default => 'publish' },
        [$items, field('book'), $action === 'hadith_source_save' ? field('record') : ''], $items, static fn (PDO $db): string => hadithAdminChange($db, $user, $action),
        ['request' => [m1PublishRequest($_POST), $workspace === null ? null : m1PublishHash($workspace)]]);
}

/** @return string notice shown after the action (every action is also logged by the dashboard's audit) */
function hadithAdminChange(PDO $db, array $user, string $action): string
{
    hadithMigrate($db);
    if (str_starts_with($action, 'hadith_review_')) return hadithReviewAdminChange($db, $user, $action);
    if (in_array($action, HADITH_GATED_ACTIONS, true) && !m1PublishActive('hadith.publication')) {
        return m1PublishRun($db, $user, hadithAdminGate($user, $action));
    }
    $actor = hadithActor($user);
    $needConfirm = static function (): void {
        if (field('hadith_confirm') !== 'yes') throw new InvalidArgumentException('أكّد الإجراء أولًا.');
    };
    $revision = static fn (): int => integer(field('revision') === '' ? '0' : field('revision'), 0, PHP_INT_MAX);
    switch ($action) {
        case 'hadith_workspace_policy':
            $needConfirm();
            hadithCompletenessRecordPolicy($db, $user, field('book'), $revision(), integer(field('policy_event'), 0, PHP_INT_MAX),
                hadithAdminJson(field('policy')), field('note'));
            return 'حُفظت متطلبات اكتمال الكتاب.';
        case 'hadith_workspace_exception':
            $needConfirm();
            $fields = $_POST['exception_fields'] ?? [];
            $action = field('exception_decision');
            if (!is_array($fields) || !in_array($action, ['allow', 'withdraw'], true)) throw new InvalidArgumentException('Invalid exception decision');
            hadithCompletenessRecordException($db, $user, field('book'), field('id'), $revision(), field('completeness_basis'),
                $fields, $action === 'allow', field('note'));
            return 'سُجّل قرار الاستثناء للإصدار.';
        case 'hadith_workspace_enroll':
            $needConfirm();
            hadithPublicationEnroll($db, $user, field('book'), $revision());
            return 'فُعّل مسار الاعتماد على الإصدارات القادمة لهذا الكتاب.';
        case 'hadith_workspace_commit':
            $needConfirm();
            $selection = $_SESSION['hadith_workspace_preview'] ?? null;
            if (!is_array($selection) || $selection['actor'] !== $actor || $selection['expires'] < time()
                || !hash_equals($selection['token'], field('workspace_token'))) throw new InvalidArgumentException('Preview the decisions again');
            hadithPublicationRecordDecisions($db, $user, $selection['bookId'], $selection['items'], $selection['axis'], $selection['decision'], $selection['note']);
            unset($_SESSION['hadith_workspace_preview']);
            return 'سُجّلت قرارات الإصدارات المختارة (' . count($selection['items']) . ').';
        case 'hadith_editorial_commit':
            $needConfirm();
            $preview = $_SESSION['hadith_editorial_preview'] ?? null;
            if (!is_array($preview) || $preview['actor'] !== $actor || $preview['expires'] < time()
                || !hash_equals($preview['token'], field('editorial_token'))) throw new InvalidArgumentException('أعد معاينة المسودة التحريرية.');
            $saved = hadithEditorialCommit($db, $user, $preview['payload'], $preview['hash']);
            unset($_SESSION['hadith_editorial_preview']);
            return 'حُفظت المسودات التحريرية (' . count(array_filter($saved, static fn (array $row): bool => $row['changed'])) . ').';
        case 'hadith_editorial_ready':
            $needConfirm();
            hadithEditorialRecordReadiness($db, $user, field('id'), $revision(), field('issues_hash'), field('note'));
            return 'سُجّل قرار الجاهزية لهذا الإصدار. النشر إجراء منفصل.';
        case 'hadith_save':
            hadithAssertHuman($user, HADITH_ROLES_EDIT);
            $kind = hadithAdminKind(field('kind'));
            if ($kind === 'source') throw new InvalidArgumentException('Sources are saved from the sources tab');
            $record = hadithAdminJson(field('record'));
            // The id of a relationship is derived from what it links, so the form fills it in (a wrong one is still refused).
            if ($kind === 'relationship' && !isset($record['id']) && is_string($record['sourceHadithId'] ?? null) && is_string($record['targetType'] ?? null) && is_string($record['relationType'] ?? null)
                && in_array($record['targetType'], HADITH_REL_TARGETS, true) && ($target = hadithRelationshipTargetId($record['targetType'], $record['targetId'] ?? null)) !== null) {
                $record['id'] = hadithRelationshipId($record['sourceHadithId'], $record['targetType'], $target, $record['relationType']);
            }
            $saved = hadithSave($db, $kind, $record, $revision(), $actor);
            return $saved['changed'] ? 'تم حفظ المسودة (الإصدار ' . $saved['revision'] . '). لم يُنشر شيء.' : 'لا تغيير في المحتوى.';
        case 'hadith_save_form':
            hadithAssertHuman($user, HADITH_ROLES_EDIT);
            $kind = hadithAdminKind(field('kind'));
            if (!in_array($kind, ['hadith', 'chapter', 'book'], true)) throw new InvalidArgumentException('Form editing is for hadiths, chapters and books');
            $saved = hadithSave($db, $kind, hadithApplyForm($db, $kind, field('id'), $revision()), $revision(), $actor);
            return $saved['changed'] ? 'تم حفظ المسودة من النموذج (الإصدار ' . $saved['revision'] . '). لم يُنشر شيء.' : 'لا تغيير في المحتوى.';
        case 'hadith_source_save':
            hadithAssertHuman($user, HADITH_ROLES_REVIEW);
            $saved = hadithSave($db, 'source', hadithAdminJson(field('record')), $revision(), $actor);
            return $saved['changed'] ? 'تم حفظ المصدر وترخيصه.' : 'لا تغيير في المصدر.';
        case 'hadith_submit':
        case 'hadith_approve':
        case 'hadith_reject':
        case 'hadith_publish':
        case 'hadith_archive':
            $step = substr($action, 7);
            if (in_array($step, ['publish', 'archive'], true)) $needConfirm();
            $kind = hadithAdminKind(field('kind'));
            hadithTransition($db, $user, $kind, field('id'), $step, integer(field('revision'), 1, PHP_INT_MAX), field('note'));
            return match ($step) {
                'submit' => 'أُرسل للمراجعة.', 'approve' => 'تم الاعتماد. النشر خطوة منفصلة.', 'reject' => 'أُعيد للتحرير مع الملاحظة.',
                'publish' => 'تم النشر. يصل التطبيق بعد بناء الحزم.', default => 'سُحب من النشر مع حفظ السجل.',
            };
        case 'hadith_bulk_submit':
        case 'hadith_bulk_approve':
        case 'hadith_bulk_publish':
            $step = substr($action, 12);
            if ($step === 'publish') $needConfirm();
            $done = 0;
            $skipped = [];
            foreach (hadithAdminBulkItems($_POST['items'] ?? null) as $item) {
                try {
                    hadithTransition($db, $user, $item['kind'], $item['id'], $step, $item['revision'], field('note'));
                    $done++;
                } catch (InvalidArgumentException | RuntimeException $error) {
                    $skipped[] = $item['id'] . ': ' . mb_substr($error->getMessage(), 0, 120);
                }
            }
            return 'تمت المعالجة: ' . $done . ($skipped ? ' · لم يُعالج ' . count($skipped) . ': ' . implode(' · ', array_slice($skipped, 0, 5)) : '');
        case 'hadith_rollback':
            $needConfirm();
            $kind = hadithAdminKind(field('kind'));
            hadithFeedMigrate($db);
            [$result, $packages] = hadithTx($db, static function () use ($db, $user, $kind): array {
                $restored = hadithRollback($db, $user, $kind, field('id'), integer(field('to_revision'), 1, PHP_INT_MAX),
                    integer(field('revision'), 1, PHP_INT_MAX), field('note'), true);
                hadithPublishedSync($db);
                return [$restored, hadithBuildPackages($db, $user)];
            });
            $text = 'أُعيد نشر الإصدار المختار كإصدار جديد ' . $result['revision'] . ' · حزم محدّثة ' . count($packages['built']);
            foreach ($packages['errors'] as $book => $errors) $text .= ' · ' . $book . ' · ' . implode('، ', $errors);
            return $text;
        case 'hadith_package_build':
            $needConfirm();
            $result = hadithBuildPackages($db, $user);
            $text = 'بُنيت ' . count($result['built']) . ' حزمة، ودون تغيير ' . count($result['unchanged']);
            foreach ($result['errors'] as $book => $errors) $text .= ' · ' . $book . ': ' . implode('، ', array_slice($errors, 0, 3));
            return $text;
    }
    throw new InvalidArgumentException('Unknown hadith action');
}

/** Parses the pasted text or uploaded file, then previews it. Nothing is saved. */
function hadithAdminImportPreview(PDO $db, array $user): array
{
    hadithAssertHuman($user, HADITH_ROLES_EDIT);
    hadithMigrate($db);
    $format = field('import_format');
    $content = field('import_payload');
    if (isset($_FILES['import_file']) && is_array($_FILES['import_file']) && ($_FILES['import_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $path = (string) $_FILES['import_file']['tmp_name'];
        if (!is_uploaded_file($path) || (int) $_FILES['import_file']['size'] > HADITH_IMPORT_MAX_BYTES * 2) {
            throw new InvalidArgumentException('الملف غير صالح أو كبير.');
        }
        $content = (string) file_get_contents($path);
        $extension = strtolower(pathinfo((string) $_FILES['import_file']['name'], PATHINFO_EXTENSION));
        if (in_array($extension, ['json', 'csv', 'zip'], true)) $format = $extension;
    }
    $payload = hadithParseImport($content, $format);
    return hadithImportRun($db, $payload, hadithActor($user), null, ['allowRemovals' => in_array($user['role'] ?? '', HADITH_ROLES_REVIEW, true)]) + ['payload' => $payload];
}

function hadithAdminCommit(PDO $db, array $user): string
{
    hadithAssertHuman($user, HADITH_ROLES_EDIT);
    hadithMigrate($db);
    $payload = hadithAdminJson(field('import_payload'));
    $result = hadithImportRun($db, $payload, hadithActor($user), field('confirmation'), ['allowRemovals' => in_array($user['role'] ?? '', HADITH_ROLES_REVIEW, true)]);
    return 'حُفظت ' . ($result['summary']['created'] + $result['summary']['updated']) . ' مسودة (دون تغيير ' . $result['summary']['unchanged'] . '). لم يُنشر شيء.';
}

/** Arabic label for a status. */
function hadithStatusLabel(string $status): string
{
    return ADMIN_STATES[hadithShownState($status)];
}

/** Hadith content is a draft until it is published or withdrawn; review states belong to the review archive. */
function hadithShownState(string $status): string
{
    return in_array($status, ['published', 'archived'], true) ? adminState($status) : 'draft';
}

function hadithStateChip(string $status): string
{
    return adminStateChip(hadithShownState($status) === 'withdrawn' ? 'archived' : hadithShownState($status));
}


/** A single, expiring, actor-bound preview is held on the server. */
function hadithAdminEditorialPreview(PDO $db, array $user): array
{
    hadithAssertHuman($user, HADITH_ROLES_EDIT);
    unset($_SESSION['hadith_editorial_preview']);
    $payload = hadithAdminJson(field('editorial_payload'));
    $selected = $_POST['editorial_reviews'] ?? [];
    if ($selected !== []) {
        $reviewRevisions = hadithReviewBatchSelection($selected);
        $targetId = field('editorial_hadith');
        if (!is_array($payload['items'] ?? null)) throw new InvalidArgumentException('Include the selected hadith in the draft payload');
        $matched = false;
        foreach ($payload['items'] as &$item) {
            if (!is_array($item) || ($item['hadithId'] ?? null) !== $targetId) continue;
            foreach ($reviewRevisions as $id => $expected) {
                $row = hadithReviewRow($db, $id);
                if ($row === null || (int) $row['review_revision'] !== $expected) throw new RuntimeException('A selected review changed: ' . $id);
            }
            // Preserve explicit JSON selections and carry the UI choices into the exact preview.
            if (!is_array($item['reviewIds'] ?? [])) throw new InvalidArgumentException('Review IDs must be a list');
            $item['reviewIds'] = array_values(array_unique([...($item['reviewIds'] ?? []), ...array_keys($reviewRevisions)]));
            $matched = true;
        }
        unset($item);
        if (!$matched) throw new InvalidArgumentException('Include the selected hadith in the draft payload');
    }
    $plan = hadithEditorialDraftPlan($db, $payload);
    $token = bin2hex(random_bytes(24));
    $_SESSION['hadith_editorial_preview'] = ['payload' => $payload, 'hash' => hadithHash($plan),
        'actor' => hadithActor($user), 'token' => $token, 'expires' => time() + 900];
    foreach ($plan as &$row) unset($row['body']);
    unset($row);
    return ['token' => $token, 'plan' => $plan];
}

/** Build an all-or-nothing draft preview. No review content is copied or changed. */
function hadithEditorialDraftPlan(PDO $db, array $payload): array
{
    $items = $payload['items'] ?? null;
    if (array_keys($payload) !== ['items'] || !is_array($items) || !array_is_list($items) || $items === [] || count($items) > 50) {
        throw new InvalidArgumentException('Provide an items array with one to fifty hadiths');
    }
    $plan = [];
    $sources = hadithSources($db);
    $versions = hadithPublicationSourceVersions($db);
    foreach ($items as $item) {
        if (!is_array($item) || hadithKeysError($item, ['hadithId', 'expectedRevision', 'reviewIds', ...HADITH_EDITORIAL_FIELDS], 'item') !== null
            || !hadithStableId($item['hadithId'] ?? null) || !is_int($item['expectedRevision'] ?? null)) {
            throw new InvalidArgumentException('An editorial item needs a stable hadith ID and an exact expected revision');
        }
        $id = $item['hadithId'];
        $revision = $item['expectedRevision'];
        if (isset($plan[$id])) throw new InvalidArgumentException('Duplicate hadith in editorial draft batch: ' . $id);
        $current = hadithItem($db, 'hadith', $id);
        if ($current === null || (int) $current['revision'] !== $revision) throw new RuntimeException('Hadith revision changed: ' . $id);
        $given = hadithEditorialFields($item);
        if ($given === []) throw new InvalidArgumentException('Provide at least one editorial field: ' . $id);
        $editorial = hadithEditorialNormalize($given);
        $sourceSnapshot = [];
        foreach (hadithEditorialSources($editorial) as $sourceId) {
            if (!isset($sources[$sourceId])) throw new InvalidArgumentException('Unknown editorial source: ' . $sourceId);
            $sourceSnapshot[$sourceId] = $versions[$sourceId];
        }
        $reviewIds = $item['reviewIds'] ?? [];
        if (!is_array($reviewIds) || !array_is_list($reviewIds) || count($reviewIds) > 100 || ($reviewIds !== [] && $editorial === [])) {
            throw new InvalidArgumentException('Review IDs must accompany authored annotations');
        }
        $reviews = [];
        foreach ($reviewIds as $reviewId) {
            if (!hadithId($reviewId) || isset($reviews[$reviewId]) || !hadithReviewTablesReady($db)) throw new InvalidArgumentException('Invalid or duplicate editorial review ID');
            $row = hadithReviewRow($db, $reviewId);
            if ($row === null || $row['hadith_id'] !== $id || $row['rights_status'] !== 'permitted'
                || !in_array($row['status'], ['approved', 'resolved'], true)
                || !hadithReviewTargetCurrent($db, $row)['current']
                || $row['rights_basis'] !== hadithReviewRightsBasis(hadithReviewAuthored($row), $sources)) {
                throw new InvalidArgumentException('Selected review must be current, approved, permitted and about this hadith: ' . $reviewId);
            }
            if ($row['source_id'] !== null && !isset($sourceSnapshot[$row['source_id']])) {
                throw new InvalidArgumentException('Cite the selected review’s material source in the authored draft: ' . $reviewId);
            }
            $reviews[$reviewId] = (int) $row['review_revision'];
        }
        $body = hadithRevisionBody($db, 'hadith', $id, $revision) ?? throw new RuntimeException('Hadith revision missing');
        $next = array_diff_key($body, $given) + $editorial;
        $plan[$id] = ['revision' => $revision, 'before' => hadithEditorialFields($body), 'after' => hadithEditorialFields($next), 'reviews' => $reviews, 'sourceRevisions' => $sourceSnapshot, 'body' => $next];
    }
    return $plan;
}

function hadithEditorialCommit(PDO $db, array $user, array $payload, string $previewHash): array
{
    hadithAssertHuman($user, HADITH_ROLES_EDIT);
    return hadithTx($db, static function () use ($db, $user, $payload, $previewHash): array {
        $plan = hadithEditorialDraftPlan($db, $payload);
        if (!hash_equals(hadithHash($plan), $previewHash)) throw new RuntimeException('Editorial preview changed; preview the draft again');
        $actor = hadithActor($user);
        $saved = [];
        foreach ($plan as $id => $row) {
            $result = hadithSave($db, 'hadith', $row['body'], $row['revision'], $actor);
            if ($result['changed'] && $row['reviews'] !== []) {
                hadithEvent($db, 'hadith', $id, $result['revision'], 'editorial_draft_from_reviews', $actor, hadithJson($row['reviews']));
            }
            $saved[] = $result;
        }
        return $saved;
    });
}
