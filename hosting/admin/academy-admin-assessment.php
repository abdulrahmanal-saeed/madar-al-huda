<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-assessment.php';
require_once __DIR__ . '/academy-certificates.php';

/*
 * Admin actions for assessment settings and certificate templates (M4-02). Every action works on a private draft;
 * publishing and withdrawing need the owner's confirmation from the preview, checked again on the server.
 */

const ACADEMY_ASSESSMENT_ACTIONS = ['academy_assessment_passmark', 'academy_assessment_rollback', 'academy_assessment_publish', 'academy_preview_cancel',
    'academy_certificate_draft', 'academy_certificate_save', 'academy_certificate_discard', 'academy_certificate_rollback',
    'academy_certificate_publish', 'academy_certificate_withdraw'];
const ACADEMY_ASSESSMENT_PREVIEW_ACTIONS = ['academy_assessment_preview', 'academy_certificate_preview'];

function academyAdminM4Int(string $name, string $message): int
{
    $value = filter_var(academyPost($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($value === false) throw new InvalidArgumentException($message);
    return $value;
}

function academyAdminM4Confirmed(): void
{
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة المعاينة.');
}

function academyAdminM4Target(): array
{
    $kind = academyPost('kind');
    $id = strtoupper(trim(academyPost('id')));
    if (!in_array($kind, ACADEMY_ASSESSMENT_KINDS, true) || preg_match('/^[A-Z0-9-]{3,40}$/', $id) !== 1) throw new InvalidArgumentException('اختر اختبارًا أو امتحانًا صالحًا.');
    return [$kind, $id];
}

/** The preview step for both domains; it writes nothing to the content. */
function academyAdminAssessmentPreview(PDO $db, array $user, string $action): array
{
    academyMigrate($db);
    if ($action === 'academy_assessment_preview') {
        [$kind, $id] = academyAdminM4Target();
        return ['assessment' => academyAssessmentPreview($db, $user, $kind, $id)];
    }
    $mode = academyPost('preview_action') === 'withdraw' ? 'withdraw' : 'publish';
    return ['certificate' => academyCertificatePreview($db, $user, academyAdminM4Int('version', 'رقم قالب الشهادة غير صالح.'), $mode)];
}

function academyAdminAssessment(PDO $db, array $user, string $action): string
{
    academyMigrate($db);
    switch ($action) {
        case 'academy_assessment_passmark':
            [$kind, $id] = academyAdminM4Target();
            $done = academyAssessmentDraftPassMark($db, $user, $kind, $id, academyAdminM4Int('base_revision', 'رقم المراجعة غير صالح. أعد فتح الصفحة.'), academyAdminM4Int('pass_mark', 'درجة النجاح غير صالحة.'));
            return "حُفظت درجة النجاح {$done['passMark']} كمسودة (مراجعة {$done['revision']}). لم يتغير شيء عند المتعلمين قبل المعاينة والتأكيد.";
        case 'academy_assessment_rollback':
            [$kind, $id] = academyAdminM4Target();
            $done = academyAssessmentRollbackDraft($db, $user, $kind, $id, academyAdminM4Int('base_revision', 'رقم المراجعة غير صالح. أعد فتح الصفحة.'), academyAdminM4Int('to_revision', 'رقم المراجعة المطلوب العودة إليها غير صالح.'));
            return "أُنشئت مسودة (مراجعة {$done['revision']}) بمحتوى المراجعة {$done['from']}. لا تظهر للمتعلمين قبل المعاينة والتأكيد.";
        case 'academy_assessment_publish':
            academyAdminM4Confirmed();
            [$kind, $id] = academyAdminM4Target();
            academyAssessmentPublish($db, $user, $kind, $id, academyPost('token'));
            return "نُشرت إعدادات {$id}. المحاولات المفتوحة تكمل بالقواعد التي بدأت بها، ونتائج المتعلمين المحفوظة لا تُعاد.";
        case 'academy_preview_cancel':
            m4PreviewRevoke($db, academyActor($user), academyPost('token'));
            return 'أُلغيت المعاينة. لم يتغير شيء.';
        case 'academy_certificate_draft':
            $draft = academyCertificateOpenDraft($db, $user);
            return 'فُتحت مسودة قالب الشهادة رقم ' . $draft['version'] . '. لا تظهر لأحد قبل المعاينة والتأكيد.';
        case 'academy_certificate_save':
            $draft = academyCertificateSave($db, $user, academyAdminM4Int('version', 'رقم قالب الشهادة غير صالح.'), academyAdminM4Int('base_revision', 'رقم المراجعة غير صالح. أعد فتح الصفحة.'), [
                'schema' => 1, 'title' => ['ar' => academyPost('title_ar'), 'en' => academyPost('title_en')],
                'line' => ['ar' => academyPost('line_ar'), 'en' => academyPost('line_en')], 'criteria' => ACADEMY_CERTIFICATE_CRITERIA]);
            return 'حُفظ القالب في المسودة (مراجعة ' . $draft['revision'] . '). لم يُنشر شيء.';
        case 'academy_certificate_discard':
            academyAdminM4Confirmed();
            academyCertificateDiscard($db, $user, academyAdminM4Int('version', 'رقم قالب الشهادة غير صالح.'), academyAdminM4Int('base_revision', 'مراجعة المسودة غير صالحة.'));
            return 'أُلغيت مسودة القالب. الشهادات على حالها.';
        case 'academy_certificate_rollback':
            $draft = academyCertificateRollbackDraft($db, $user, academyAdminM4Int('to_version', 'رقم القالب المطلوب العودة إليه غير صالح.'));
            return 'أُنشئت مسودة بصياغة القالب القديم (رقم ' . $draft['version'] . '). لا تظهر قبل المعاينة والتأكيد.';
        case 'academy_certificate_publish':
            academyAdminM4Confirmed();
            academyCertificatePublish($db, $user, academyAdminM4Int('version', 'رقم قالب الشهادة غير صالح.'), academyPost('token'));
            return 'نُشر قالب الشهادة. لا يقرؤه أي إصدار من التطبيق حتى إصدار لاحق، والتنبيه القانوني ثابت لا يتغير.';
        case 'academy_certificate_withdraw':
            academyAdminM4Confirmed();
            academyCertificateWithdraw($db, $user, academyPost('token'));
            return 'سُحب قالب الشهادة. عادت الصياغة إلى ما يطبعه التطبيق بنفسه.';
    }
    throw new InvalidArgumentException('إجراء غير معروف.');
}
