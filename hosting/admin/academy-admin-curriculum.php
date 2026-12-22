<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-curriculum.php';

/*
 * Admin actions for the versioned curriculum (M4-01). Every action here works on a private draft; publishing and
 * withdrawing need the owner's confirmation from the preview, checked again on the server (m4-preview.php).
 * Called from academyAdminChange() / index.php with the same POST fields the forms in the curriculum tab send.
 */

const ACADEMY_CURRICULUM_ACTIONS = ['academy_curriculum_draft', 'academy_curriculum_unit_save', 'academy_curriculum_unit_remove',
    'academy_curriculum_discard', 'academy_curriculum_preview', 'academy_curriculum_cancel', 'academy_curriculum_publish', 'academy_curriculum_withdraw'];

/** @return list<string> */
function academyAdminCurriculumList(string $name): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[\s,،;]+/u', academyPost($name)) ?: []), static fn (string $v): bool => $v !== ''));
}

function academyAdminCurriculumVersion(): int
{
    $version = filter_var(academyPost('version'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($version === false) throw new InvalidArgumentException('رقم نسخة المنهج غير صالح.');
    return $version;
}

function academyAdminCurriculumBase(): int
{
    $revision = filter_var(academyPost('base_revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) throw new InvalidArgumentException('رقم مراجعة المسودة غير صالح. أعد فتح الصفحة.');
    return $revision;
}

function academyAdminCurriculumConfirmed(): void
{
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة المعاينة.');
}

/** The preview step: shows the diff and the simulation and hands back the single-use confirmation. Writes nothing to the content. */
function academyAdminCurriculumPreview(PDO $db, array $user): array
{
    academyMigrate($db);
    $action = academyPost('preview_action') === 'withdraw' ? 'withdraw' : 'publish';
    return ['curriculum' => academyCurriculumPreview($db, $user, academyAdminCurriculumVersion(), $action)];
}

/** Runs one curriculum action and returns the notice. Errors surface as InvalidArgumentException/RuntimeException. */
function academyAdminCurriculum(PDO $db, array $user, string $action): string
{
    academyMigrate($db);
    switch ($action) {
        case 'academy_curriculum_draft':
            $draft = academyCurriculumOpenDraft($db, $user);
            return 'فُتحت مسودة المنهج رقم ' . $draft['version'] . '. لا يتغير شيء في التطبيق قبل المعاينة والتأكيد.';
        case 'academy_curriculum_unit_save':
            $draft = academyCurriculumSaveUnit($db, $user, academyAdminCurriculumVersion(), academyAdminCurriculumBase(), [
                'key' => academyPost('unit_key'), 'level' => academyPost('level'), 'track' => academyPost('track'),
                'title' => ['ar' => academyPost('title_ar'), 'en' => academyPost('title_en')],
                'after' => academyPost('after'), 'requires' => academyAdminCurriculumList('requires'), 'lessons' => academyAdminCurriculumList('lessons'),
            ]);
            return 'حُفظت الوحدة في المسودة (مراجعة ' . $draft['revision'] . '). لم يُنشر شيء.';
        case 'academy_curriculum_unit_remove':
            $draft = academyCurriculumRemoveUnit($db, $user, academyAdminCurriculumVersion(), academyAdminCurriculumBase(), academyPost('unit_key'));
            return 'أُزيلت الوحدة من المسودة (مراجعة ' . $draft['revision'] . '). لم يُنشر شيء.';
        case 'academy_curriculum_discard':
            academyAdminCurriculumConfirmed();
            academyCurriculumDiscard($db, $user, academyAdminCurriculumVersion(), academyAdminCurriculumBase());
            return 'أُلغيت المسودة. الدروس باقية كمسودات ولم يتغير شيء حي.';
        case 'academy_curriculum_cancel':
            m4PreviewRevoke($db, academyActor($user), academyPost('token'));
            return 'أُلغيت المعاينة. لم يتغير شيء.';
        case 'academy_curriculum_publish':
            academyAdminCurriculumConfirmed();
            $done = academyCurriculumPublish($db, $user, academyAdminCurriculumVersion(), academyPost('token'));
            return 'نُشرت نسخة المنهج ' . $done['version'] . ' (' . $done['units'] . ' وحدة اختيارية). مسار التعلم المطلوب وما يقرؤه التطبيق الحالي لم يتغيرا.';
        case 'academy_curriculum_withdraw':
            academyAdminCurriculumConfirmed();
            $done = academyCurriculumWithdraw($db, $user, academyPost('token'));
            return 'سُحبت نسخة المنهج ' . $done['version'] . '. عادت الوحدات الاختيارية غير ظاهرة، ولم يتغير شيء في المسار المطلوب.';
    }
    throw new InvalidArgumentException('إجراء غير معروف.');
}
