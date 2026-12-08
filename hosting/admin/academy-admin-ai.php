<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-ai-extract.php';
require_once __DIR__ . '/academy-drive-agent.php';

/*
 * Dashboard side of the AI extraction fallback (docs/academy/AI_EXTRACTION.md): on a lesson page, for a part the
 * deterministic parser cannot read, show the source and a prompt, accept the JSON an assistant returned (or run the
 * configured provider), validate it, show the diff and the preview, and save drafts with the preview token.
 */

const ACADEMY_AI_ACTIONS = ['academy_ai_preview', 'academy_ai_run', 'academy_ai_commit'];

/** The source for the dashboard: stored lines, or the Drive document when asked (read-only). */
function academyAdminAiSource(PDO $db, string $lessonId, string $part, bool $fromDrive): array
{
    $drive = $fromDrive ? static fn (string $id): array => academyDriveLessonSources($db, academyDriveAgentClient(), $id) : null;
    return academyAiSource($db, $lessonId, $part, $drive);
}

/** Reads the posted lesson and part. */
function academyAdminAiTarget(): array
{
    $lessonId = academyPost('lesson_id');
    $part = academyPost('part');
    if (!academyIdValid('lesson', $lessonId)) throw new InvalidArgumentException('معرّف الدرس غير صالح.');
    if (!isset(ACADEMY_AI_PARTS[$part])) throw new InvalidArgumentException('الجزء غير مدعوم.');
    return [$lessonId, $part, academyPost('from_drive') === '1'];
}

/** Validates and previews (manual output or the provider's answer). Nothing is saved. */
function academyAdminAiPreview(PDO $db, array $user, bool $run): array
{
    academyMigrate($db);
    [$lessonId, $part, $fromDrive] = academyAdminAiTarget();
    $source = academyAdminAiSource($db, $lessonId, $part, $fromDrive);
    if (!$source['found']) throw new InvalidArgumentException('لا يوجد نص مصدر لهذا الجزء (' . $source['code'] . ').');
    $provenance = ['method' => 'ai-manual', 'provider' => mb_substr(trim(academyPost('assistant')), 0, 60) ?: null];
    if ($run) {
        $config = academyAiConfig() ?? throw new InvalidArgumentException('لم يُضبط مزوّد ذكاء اصطناعي على الخادم؛ استخدم الوضع اليدوي.');
        if ($source['deterministic']['ok']) throw new InvalidArgumentException('القارئ الآلي يقرأ هذا الجزء بالفعل؛ لا حاجة لقراءة بالذكاء الاصطناعي.');
        $answer = academyAiCall($db, $config, academyAiPrompt($source), storage());
        $output = $answer['text'];
        $provenance = ['method' => 'ai-auto', 'provider' => $config['provider'], 'model' => $config['model']];
    } else {
        academyAiAssertSource($source, academyPost('source_hash'));
        $output = academyPost('output');
        if (trim($output) === '') throw new InvalidArgumentException('الصق ناتج المساعد (JSON) أولًا.');
    }
    $result = academyAiApply($db, $source, $output, academyActor($user), false, null, $provenance);
    return ['ai' => true, 'lessonId' => $lessonId, 'part' => $part, 'fromDrive' => $fromDrive, 'sourceHash' => $source['sourceHash'],
        'output' => $output, 'provenance' => $provenance, 'result' => $result];
}

/** Saves the previewed reading as drafts: same output, same source, the preview token and the confirmation box. */
function academyAdminAiCommit(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد للحفظ.');
    [$lessonId, $part, $fromDrive] = academyAdminAiTarget();
    $source = academyAdminAiSource($db, $lessonId, $part, $fromDrive);
    academyAiAssertSource($source, academyPost('source_hash'));
    $provenance = json_decode(academyPost('provenance'), true);
    $provenance = is_array($provenance) ? array_intersect_key($provenance, array_flip(['method', 'provider', 'model'])) : [];
    if (!in_array($provenance['method'] ?? 'ai-manual', ['ai-manual', 'ai-auto'], true)) $provenance['method'] = 'ai-manual';
    $result = academyAiApply($db, $source, academyPost('output'), academyActor($user), true, academyPost('token'), $provenance);
    if (!$result['saved']) throw new InvalidArgumentException('لم يُحفظ شيء: ' . implode('؛ ', $result['errors'] ?? []));
    return "حُفظت القراءة كمسودات: جديد {$result['created']}، محدَّث {$result['updated']}، بلا تغيير {$result['unchanged']}، تعارض {$result['conflicts']}. لم يُنشر شيء.";
}

/** Labels for diagnostic codes, shown next to the code itself. */
const ACADEMY_AI_CODE_LABELS = [
    'SOURCE_NOT_FOUND' => 'لا يوجد مستند لهذا الجزء', 'SOURCE_NOT_INDEXED' => 'الدرس غير مفهرس من Drive', 'SOURCE_UNCLASSIFIED' => 'مستند غير مصنّف',
    'UNSUPPORTED_LAYOUT' => 'تنسيق لا يقرؤه القارئ الآلي', 'PARTIAL_EXTRACTION' => 'قراءة جزئية', 'INVALID_ANSWER_KEY' => 'مفتاح إجابة غير مدعوم بالمصدر',
    'AMBIGUOUS_LANGUAGE_BOUNDARY' => 'حدود اللغة ملتبسة', 'UNSUPPORTED_ACTIVITY_TYPE' => 'نوع نشاط غير مدعوم', 'AI_OUTPUT_REJECTED' => 'ناتج مرفوض',
    'SOURCE_MISMATCH' => 'تغيّر المصدر', 'DATABASE_BUSY' => 'قاعدة البيانات مشغولة', 'IMPORT_CONFLICT' => 'تعارض مع تعديل بشري',
];
