<?php
declare(strict_types=1);

require_once __DIR__ . '/import-wizard.php';

require_once __DIR__ . '/status-ui.php';
require_once __DIR__ . '/academy-review.php';
require_once __DIR__ . '/academy-import.php';
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-grants.php';
require_once __DIR__ . '/academy-media-drive.php';
require_once __DIR__ . '/academy-readiness.php';
require_once __DIR__ . '/academy-admin-drive.php';
require_once __DIR__ . '/academy-editor.php';
require_once __DIR__ . '/academy-admin-ai.php';
require_once __DIR__ . '/academy-lesson-editor.php';
require_once __DIR__ . '/academy-media-gc.php';

/** The academy page's tabs; the admin menu links to each one directly. */
const ACADEMY_ADMIN_TABS = ['overview' => 'نظرة عامة', 'curriculum' => 'شجرة المنهج', 'lessons' => 'الدروس والنشر', 'editor' => 'محرر الدروس', 'exams' => 'الامتحانات', 'bank' => 'بنك الأسئلة', 'center' => 'مركز المتابعة', 'drive' => 'الاستيراد من Drive', 'import' => 'الاستيراد', 'media' => 'الوسائط', 'links' => 'الروابط', 'storage' => 'إدارة التخزين'];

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

function academyAdminPublish(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('أكّد النشر بوضع علامة في خانة التأكيد.');
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (isset($_POST['selected_lessons'])) {
        if (!is_array($_POST['selected_lessons'])) throw new InvalidArgumentException('اختيار الدروس غير صالح.');
        $out = academyPublishLessons($db, $user, $_POST['selected_lessons']);
        return 'تم نشر ' . $out['lessons'] . ' درسًا وملحقاتها (' . $out['records'] . ' سجلًا).';
    }
    if (academyPost('kind') === 'lesson') throw new InvalidArgumentException('اختر الدرس من قائمة النشر الحالية وأعد المحاولة.');
    $revision = filter_var(academyPost('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) throw new InvalidArgumentException('رقم النسخة غير صالح.');
    $out = academyPublish($db, $user, academyPost('kind'), academyPost('id'), $revision);
    return 'نُشرت النسخة ' . $out['publishedRevision'] . ' من ' . $out['id'] . '. تظهر في التطبيق فقط إذا كان مفتاح الأكاديمية مفعّلًا.';
}

function academyAdminWithdraw(PDO $db, array $user): string
{
    return academyAdminArchive($db, $user);
}

/** Takes a record (a lesson with its components) off the app and keeps it as an editable draft. */
function academyAdminUnpublish(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('أكّد إلغاء النشر بوضع علامة في خانة التأكيد.');
    $out = academyUnpublish($db, $user, academyPost('kind'), academyPost('id'), academyPost('reason'));
    return 'أُلغي نشر ' . $out['id'] . ' وأصبح مسودة (' . $out['records'] . ' سجل). لم يُحذف شيء.';
}

function academyAdminArchive(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('أكّد الأرشفة بوضع علامة في خانة التأكيد.');
    $out = academyArchive($db, $user, academyPost('kind'), academyPost('id'), academyPost('reason'));
    return 'أُرشف ' . $out['id'] . ' (' . $out['records'] . ' سجل). لا يظهر في التطبيق، ويبقى بسجله كاملًا ويمكن إعادته مسودة.';
}

/** The owner's edit of a record (JSON) saved as a new draft revision; publishing stays a separate step. */
function academyAdminItemSave(PDO $db, array $user): string
{
    academyMigrate($db);
    $base = filter_var(academyPost('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($base === false) throw new InvalidArgumentException('رقم النسخة غير صالح.');
    $json = is_string($_POST['body'] ?? null) ? $_POST['body'] : '';
    if (strlen($json) > 512 * 1024) throw new InvalidArgumentException('المحتوى أكبر من المسموح.');
    $out = academyOwnerSaveItem($db, $user, academyPost('kind'), academyPost('id'), $base, $json);
    return $out['changed'] ? 'حُفظ التعديل كمسودة (نسخة ' . $out['revision'] . '). انشره من نفس الصفحة عندما تريد.' : 'لا يوجد تغيير في المحتوى.';
}

/** The owner's decisions on held or unkeyed questions of a fixed exam form, and its pass mark. */
function academyAdminExamDecide(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('أكّد القرار بوضع علامة في خانة التأكيد.');
    $base = filter_var(academyPost('form_revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($base === false) throw new InvalidArgumentException('رقم نسخة النموذج غير صالح.');
    $decisions = [];
    foreach ((array) ($_POST['decision'] ?? []) as $qid => $action) {
        if (!is_string($qid) || !is_string($action) || $action === '' || strlen($qid) > 64) continue;
        $decisions[$qid] = ['action' => $action, 'answer' => (string) (($_POST['answer'][$qid] ?? '')), 'note' => (string) ($_POST['note'][$qid] ?? '')];
    }
    $pass = academyPost('pass_mark') === '' ? null : filter_var(academyPost('pass_mark'), FILTER_VALIDATE_INT);
    if ($pass === false) throw new InvalidArgumentException('درجة النجاح غير صالحة.');
    $out = academyExamDecide($db, $user, academyPost('id'), $base, $decisions, $pass);
    return 'حُفظ القرار في نسخة النموذج ' . $out['formRevision'] . ' (' . $out['questionCount'] . ' سؤالًا، النجاح ' . $out['passMark'] . '). الامتحان مسودة حتى تنشره'
        . ($out['problems'] === [] ? '.' : '؛ ما زال فيه: ' . implode('؛ ', $out['problems']));
}

/** The staging folder the owner fills by FTP or the file manager: private, next to the other admin storage. */
function academyMediaStagingFolder(): string
{
    $dir = defined('ACADEMY_MEDIA_STAGING') ? ACADEMY_MEDIA_STAGING : storage() . '/academy-media-staging';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('Staging folder unavailable');
    return $dir;
}

/** JSON steps of a chunked upload: start (slot, bytes, sha256), chunk (uploadId, offset, binary), finish. */
function academyAdminMediaUpload(PDO $db, array $user, string $action): array
{
    academyMigrate($db);
    $actor = academyActor($user);
    $int = static fn (string $name): int => (int) (filter_var(academyPost($name), FILTER_VALIDATE_INT) ?: 0);
    try {
        return match ($action) {
            'academy_media_start' => academyMediaUploadStart($db, $actor, academyPost('slot'), $int('bytes'), academyPost('sha256')),
            'academy_media_chunk' => (static function () use ($db, $actor, $int): array {
                $tmp = $_FILES['chunk']['tmp_name'] ?? '';
                if (($_FILES['chunk']['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) throw new InvalidArgumentException('تعذّر استلام الجزء.');
                $data = file_get_contents($tmp, false, null, 0, ACADEMY_MEDIA_CHUNK_BYTES + 1);
                return academyMediaUploadChunk($db, $actor, academyPost('uploadId'), $int('offset'), $data === false ? '' : $data);
            })(),
            'academy_media_finish' => academyMediaUploadFinish($db, $actor, academyPost('uploadId'), academyPost('duration')),
        };
    } catch (RuntimeException $failure) {
        throw new InvalidArgumentException($failure->getMessage());
    }
}

function academyAdminMediaScan(PDO $db, array $user): string
{
    academyMigrate($db);
    $report = academyMediaImportFolder($db, academyActor($user), academyMediaStagingFolder(), academyPost('academy_confirm') === 'yes');
    $head = $report['committed'] ? 'اكتمل الاستيراد' : 'معاينة فقط (لم يُحفظ شيء، ضع علامة التأكيد للحفظ)';
    return "{$head}: رُبط {$report['attached']}، غير مطابق {$report['unmatched']}، ملتبس {$report['ambiguous']}، مكرر {$report['duplicate']}، مرفوض {$report['rejected']}. لم يُعتمد أو يُنشر شيء.";
}

/** Read-only storage scan: the numbers, without changing anything. */
function academyAdminGcScan(PDO $db, array $user): string
{
    academyMigrate($db);
    $scan = academyGcScan($db);
    $mb = static fn (int $bytes): string => number_format($bytes / 1048576, 1);
    return 'فُحص تخزين الوسائط: ' . $mb($scan['totals']['physicalBytes']) . ' MB مستخدمة على القرص، '
        . ($scan['totals']['reclaimableBytes'] > 0 ? $mb($scan['totals']['reclaimableBytes']) . ' MB قابلة للتحرير.' : 'لا شيء قابل للتحرير الآن.');
}

/** The preview: the exact action list, nothing touched. */
function academyAdminGcPreview(PDO $db, array $user): string
{
    academyMigrate($db);
    $run = academyGcRun($db, ['apply' => false, 'actor' => academyActor($user), 'actions' => ['temp', 'repoint_slot']]);
    $bytes = 0;
    foreach ($run['actions'] as $row) $bytes += (int) ($row['disk'] ?? 0);
    return 'معاينة التنظيف: ' . count($run['actions']) . ' عملية، تُحرر نحو ' . number_format($bytes / 1048576, 1)
        . ' MB. لم يُحذف شيء ولم يُغيَّر أي مسار.';
}

/** Apply the safe actions. Requires the owner's confirmation checkbox. */
function academyAdminGcApply(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد قبل تشغيل التنظيف.');
    $run = academyGcRun($db, ['apply' => true, 'actor' => academyActor($user), 'actions' => ['temp', 'repoint_slot']]);
    $mb = number_format($run['bytesSaved'] / 1048576, 1);
    return 'تم التنظيف الآمن. نُفّذت ' . $run['done'] . ' عملية، وتُخطّيت ' . $run['skipped'] . '، وفشلت ' . $run['failed']
        . '. المساحة المحررة: ' . $mb . ' MB. النسخ المحذوفة محفوظة في مجلد الحجر ويمكن استعادتها من السجل'
        . ($run['runId'] !== null ? ' (العملية ' . $run['runId'] . ').' : '.');
}

/** Put one run's quarantined files back where they were. */
function academyAdminGcRestore(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد قبل الاستعادة.');
    $out = academyGcRestore($db, academyActor($user), (int) academyPost('run'));
    return 'الاستعادة: ' . $out['restored'] . ' ملفًا.' . ($out['failed'] > 0 ? ' فشل: ' . $out['failed'] . '.' : '')
        . ($out['problems'] !== [] ? ' ' . implode('؛ ', array_slice($out['problems'], 0, 3)) : '');
}

/** Runs one non-preview action and returns the notice. Errors surface as InvalidArgumentException. */
function academyAdminChange(PDO $db, array $user, string $action): string
{
    try {
        return match ($action) {
            'academy_import_commit' => academyAdminImportCommit($db, $user),
            'academy_media_scan' => academyAdminMediaScan($db, $user),
            'academy_gc_scan' => academyAdminGcScan($db, $user),
            'academy_gc_preview' => academyAdminGcPreview($db, $user),
            'academy_gc_apply' => academyAdminGcApply($db, $user),
            'academy_gc_restore' => academyAdminGcRestore($db, $user),
            'academy_media_dismiss' => (static function () use ($db): string {
                academyMediaDismissUnmatched($db, (int) academyPost('id'));
                return 'أُغلق الملف غير المطابق.';
            })(),
            'academy_relation_set' => (static function () use ($db, $user): string {
                $out = academyRelationSet($db, $user, (int) academyPost('id'), academyPost('status'), academyPost('note'));
                return 'حُدّثت حالة الرابط: ' . $out['status'] . '. لا يظهر في التطبيق إلا إذا كان درسه منشورًا.';
            })(),
            'academy_grant_create' => (static function () use ($db, $user): string {
                $list = static fn (string $name): array => array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', academyPost($name)) ?: [])));
                $levels = array_values(array_filter(array_keys(ACADEMY_LEVELS), static fn (string $l): bool => academyPost('level_' . $l) === 'yes'));
                $kinds = array_values(array_filter(array_keys(ACADEMY_GRANT_KINDS), static fn (string $k): bool => academyPost('kind_' . $k) === 'yes'));
                $id = academyGrantCreate($db, $user, ['label' => academyPost('label'), 'folders' => $list('folders'), 'levels' => $levels, 'kinds' => $kinds,
                    'keyId' => academyPost('key_id') === '' ? null : (int) academyPost('key_id'), 'allowCreate' => academyPost('allow_create') === 'yes',
                    'allowUpdate' => academyPost('allow_update') === 'yes', 'allowMedia' => academyPost('allow_media') === 'yes',
                    'allowMediaSelect' => academyPost('allow_media_select') === 'yes', 'allowExams' => academyPost('allow_exams') === 'yes',
                    'maxLessons' => (int) academyPost('max_lessons'), 'days' => (int) academyPost('days')]);
                return "أُنشئ التفويض {$id}. يسمح بالاستيراد كمسودات داخل حدوده فقط، ولا ينشر شيئًا، ويمكن إلغاؤه فورًا.";
            })(),
            'academy_grant_revoke' => (static function () use ($db, $user): string {
                academyGrantRevoke($db, $user, academyPost('grant_id'));
                return 'أُلغي التفويض فورًا.';
            })(),
            'academy_publish' => academyAdminPublish($db, $user),
            'academy_withdraw', 'academy_archive' => academyAdminArchive($db, $user),
            'academy_unpublish', 'academy_restore' => academyAdminUnpublish($db, $user),
            'academy_item_save' => academyAdminItemSave($db, $user),
            'academy_exam_decide' => academyAdminExamDecide($db, $user),
            'academy_ai_commit' => academyAdminAiCommit($db, $user),
            'academy_editor_restore' => academyAdminEditorRestore($db, $user),
            default => in_array($action, ACADEMY_DRIVE_ACTIONS, true) ? academyAdminDriveAction($db, $user, $action) : throw new InvalidArgumentException('إجراء غير معروف.'),
        };
    } catch (RuntimeException $conflict) {
        throw new InvalidArgumentException($conflict->getMessage());
    }
}

function academyStatusLabel(string $status): string
{
    return ADMIN_STATES[adminState(in_array($status, ACADEMY_STATUSES, true) ? $status : 'draft')];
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

/** Restores an earlier revision of a lesson record as a new draft (the editor's "Revisions" section). */
function academyAdminEditorRestore(PDO $db, array $user): string
{
    academyMigrate($db);
    if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد للاستعادة.');
    $kind = academyPost('kind');
    $id = academyPost('record_id');
    if (!in_array($kind, ACADEMY_EDITABLE_KINDS, true) || !academyIdValid($kind, $id)) throw new InvalidArgumentException('سجل غير صالح.');
    $revision = academyPost('restore_revision');
    $base = academyPost('base_revision');
    if (!ctype_digit($revision) || !ctype_digit($base)) throw new InvalidArgumentException('رقم النسخة غير صالح.');
    $saved = academyEditorRestore($db, $user, $kind, $id, (int) $revision, (int) $base);
    return $saved['changed'] ? "استُعيدت النسخة {$revision} كمسودة جديدة ({$saved['revision']}). لم يُنشر شيء." : 'النسخة المختارة مطابقة للحالية؛ لم يتغير شيء.';
}

/** Saves one editor section as drafts; on errors or a conflict the page is shown again with what was typed. */
function academyAdminEditorSave(PDO $db, array $user): array
{
    academyMigrate($db);
    $lessonId = academyPost('lesson_id');
    $section = academyPost('section');
    if (!academyIdValid('lesson', $lessonId)) throw new InvalidArgumentException('معرّف الدرس غير صالح.');
    if (!isset(ACADEMY_EDITOR_SECTIONS[$section]) || in_array($section, ['media', 'preview', 'revisions'], true)) throw new InvalidArgumentException('قسم غير قابل للحفظ.');
    $result = academyEditorSave($db, $user, $lessonId, $section, $_POST);
    return ['editor' => true, 'lessonId' => $lessonId, 'section' => $section] + $result;
}
