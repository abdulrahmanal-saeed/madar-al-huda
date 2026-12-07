<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-review.php';
require_once __DIR__ . '/academy-import.php';

/*
 * Dashboard actions for the Academy. They read the posted form, call the same
 * import and review code that the tests cover, and never publish by
 * themselves: publishing and withdrawing are the owner's own steps, each with
 * an explicit confirmation box.
 */

const ACADEMY_ADMIN_MAX_PAYLOAD = 2097152;
const ACADEMY_ADMIN_MAX_ITEMS = 500;

function academyPost(string $name): string
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? $value : '';
}

/** The package typed or pasted into the import box. */
function academyAdminPackage(): array
{
    $raw = academyPost('import_payload');
    if (trim($raw) === '') throw new InvalidArgumentException('الصق حزمة الاستيراد أولًا.');
    if (strlen($raw) > ACADEMY_ADMIN_MAX_PAYLOAD) throw new InvalidArgumentException('الحزمة أكبر من الحد المسموح (2 ميجابايت). قسّمها إلى حزم أصغر.');
    try {
        $package = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('الحزمة ليست JSON صالحًا.');
    }
    if (!is_array($package)) throw new InvalidArgumentException('الحزمة يجب أن تكون كائن JSON.');
    if (count($package['items'] ?? []) > ACADEMY_ADMIN_MAX_ITEMS) throw new InvalidArgumentException('أكثر من ' . ACADEMY_ADMIN_MAX_ITEMS . ' سجل في حزمة واحدة.');
    return $package;
}

/** @return array{report: array, token: string, payload: string, strict: bool} */
function academyAdminImportPreview(PDO $db, array $user): array
{
    academyMigrate($db);
    $strict = academyPost('strict') === '1';
    $report = academyImport($db, academyAdminPackage(), academyActor($user), false, $strict);
    return ['report' => $report, 'token' => academyImportToken(academyActor($user), $report), 'payload' => academyPost('import_payload'), 'strict' => $strict];
}

function academyAdminImportCommit(PDO $db, array $user): string
{
    academyMigrate($db);
    $package = academyAdminPackage();
    $strict = academyPost('strict') === '1';
    $actor = academyActor($user);
    $preview = academyImport($db, $package, $actor, false, $strict);
    $token = academyPost('token');
    if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1 || !hash_equals(academyImportToken($actor, $preview), $token)) {
        throw new InvalidArgumentException('المعاينة قديمة أو تغيّرت الحزمة. أعد المعاينة قبل الحفظ.');
    }
    $done = academyImport($db, $package, $actor, true, $strict);
    return "حُفظت مسودات الأكاديمية: جديد {$done['created']}، محدّث {$done['updated']}، دون تغيير {$done['unchanged']}، محجوز {$done['quarantined']}. لم يُعتمد أو يُنشر شيء.";
}

function academyAdminReview(PDO $db, array $user): string
{
    academyMigrate($db);
    $revision = filter_var(academyPost('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) throw new InvalidArgumentException('رقم النسخة غير صالح.');
    $result = academyReviewRecord($db, $user, academyPost('kind'), academyPost('id'), $revision, academyPost('hash'),
        academyPost('role'), academyPost('verdict'), academyPost('reviewer_name'), academyPost('qualification'), academyPost('note'));
    return 'سُجّلت المراجعة. الحالة الآن: ' . academyStatusLabel($result['status']) . ($result['blockers'] ? ' — ما زال ينقص: ' . implode('، ', $result['blockers']) : '');
}

function academyAdminPublish(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('أكّد النشر بوضع علامة في خانة التأكيد.');
    $revision = filter_var(academyPost('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) throw new InvalidArgumentException('رقم النسخة غير صالح.');
    $out = academyPublish($db, $user, academyPost('kind'), academyPost('id'), $revision);
    return 'نُشرت النسخة ' . $out['publishedRevision'] . ' من ' . $out['id'] . '. تظهر في التطبيق فقط إذا كان مفتاح الأكاديمية مفعّلًا.';
}

function academyAdminWithdraw(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('أكّد السحب بوضع علامة في خانة التأكيد.');
    $out = academyWithdraw($db, $user, academyPost('kind'), academyPost('id'), academyPost('reason'));
    return 'سُحب ' . $out['id'] . ' من النشر. تحتاج إعادة نشره إلى مراجعة جديدة.';
}

/** Runs one non-preview action and returns the notice. Errors surface as InvalidArgumentException. */
function academyAdminChange(PDO $db, array $user, string $action): string
{
    try {
        return match ($action) {
            'academy_import_commit' => academyAdminImportCommit($db, $user),
            'academy_review' => academyAdminReview($db, $user),
            'academy_publish' => academyAdminPublish($db, $user),
            'academy_withdraw' => academyAdminWithdraw($db, $user),
            default => throw new InvalidArgumentException('إجراء غير معروف.'),
        };
    } catch (RuntimeException $conflict) {
        throw new InvalidArgumentException($conflict->getMessage());
    }
}

function academyStatusLabel(string $status): string
{
    return ['draft' => 'مسودة', 'source_verified' => 'المصادر مُتحقَّق منها', 'scholarly_reviewed' => 'روجع شرعيًا', 'language_reviewed' => 'روجع لغويًا',
        'approved' => 'معتمد', 'published' => 'منشور', 'withdrawn' => 'مسحوب'][$status] ?? $status;
}

function academyRoleLabel(string $role): string
{
    return ['sources' => 'المصادر', 'rights' => 'الحقوق', 'scholarly' => 'المراجعة الشرعية', 'language' => 'المراجعة اللغوية',
        'assessment' => 'مراجعة التقويم', 'media' => 'الوسائط'][$role] ?? $role;
}

/** Lessons grouped for the curriculum tree: level => track => rows. */
function academyCurriculum(PDO $db): array
{
    $tree = [];
    foreach ($db->query("SELECT id, level, track, status, revision, published_revision FROM academy_items WHERE kind = 'lesson' ORDER BY level, track, sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tree[$row['level']][$row['track']][] = $row;
    }
    return $tree;
}

/** Question coverage per lesson of one level: counts by what each question is eligible for. */
function academyQuestionCoverage(PDO $db, string $level): array
{
    $coverage = [];
    foreach ($db->query("SELECT id, parent_id, track FROM academy_items WHERE kind = 'question' AND level = " . $db->quote($level))->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $body = academyLatestBody($db, 'question', $row['id']) ?? [];
        $lesson = (string) $row['parent_id'];
        $coverage[$lesson]['questions'] = ($coverage[$lesson]['questions'] ?? 0) + 1;
        foreach (ACADEMY_ELIGIBLE as $use) {
            if (in_array($use, (array) ($body['eligibleFor'] ?? []), true)) $coverage[$lesson][$use] = ($coverage[$lesson][$use] ?? 0) + 1;
        }
    }
    ksort($coverage);
    return $coverage;
}
