<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-package.php';
require_once __DIR__ . '/hadith-import.php';
require_once __DIR__ . '/hadith-review-admin.php';
require_once __DIR__ . '/hadith-pipeline.php';

/*
 * Dashboard actions for the hadith encyclopedia. Roles are checked twice:
 * by ACTION_ROLES before an action runs, and again by the storage layer.
 */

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
        if (!is_string($value) || preg_match('/^(hadith|book|chapter|topic)\|([A-Za-z0-9:_.-]{1,90})\|(\d{1,9})$/D', $value, $m) !== 1) {
            throw new InvalidArgumentException('Invalid selection');
        }
        $items[] = ['kind' => $m[1], 'id' => $m[2], 'revision' => (int) $m[3]];
    }
    return $items;
}

/** @return string notice shown after the action (every action is also logged by the dashboard's audit) */
function hadithAdminChange(PDO $db, array $user, string $action): string
{
    hadithMigrate($db);
    if (str_starts_with($action, 'hadith_review_')) return hadithReviewAdminChange($db, $user, $action);
    $actor = hadithActor($user);
    $needConfirm = static function (): void {
        if (field('hadith_confirm') !== 'yes') throw new InvalidArgumentException('أكّد الإجراء أولًا.');
    };
    $revision = static fn (): int => integer(field('revision') === '' ? '0' : field('revision'), 0, PHP_INT_MAX);
    switch ($action) {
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
            $result = hadithRollback($db, $user, $kind, field('id'), integer(field('to_revision'), 1, PHP_INT_MAX),
                integer(field('revision'), 1, PHP_INT_MAX), field('note'));
            return 'أُعيد نشر الإصدار المختار كإصدار جديد ' . $result['revision'] . '. السجل السابق محفوظ.';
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
    return ['draft' => 'مسودة', 'pending_review' => 'بانتظار المراجعة', 'approved' => 'معتمد', 'published' => 'منشور',
        'rejected' => 'مرفوض', 'archived' => 'مؤرشف'][$status] ?? $status;
}
