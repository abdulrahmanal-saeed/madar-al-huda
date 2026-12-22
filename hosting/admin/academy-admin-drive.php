<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-drive-agent.php';

/*
 * The «الاستيراد من Drive» dashboard tab: Arabic labels, stat cards, per-lesson states, real job progress, filters,
 * the error drill-down and its CSV/JSON download, and actions that call the same functions as the MCP tools.
 * Every action writes drafts at most. Only the owner publishes in «النشر».
 */

const ACADEMY_PART_LABELS = [
    'article_ar' => 'الدرس بالعربية', 'article_en' => 'الدرس بالإنجليزية', 'script_ar' => 'نص التسجيل بالعربية', 'script_en' => 'نص التسجيل بالإنجليزية',
    'activity' => 'النشاط', 'quiz' => 'الاختبار', 'flashcards' => 'بطاقات المراجعة', 'evidence' => 'الأدلة والمصادر', 'review' => 'بطاقة الدرس',
    'visual' => 'المرئيات والنص البديل', 'media' => 'صوت/فيديو', 'subtitle' => 'ترجمة نصية', 'image' => 'صورة', 'pdf' => 'PDF', 'group_source' => 'مصدر مجموعة',
    'exam_ar' => 'امتحان بالعربية', 'exam_en' => 'امتحان بالإنجليزية', 'exam_paper' => 'ورقة الامتحان باللغتين', 'exam_key' => 'مفتاح الإجابات', 'exam_bank' => 'بنك الأسئلة', 'exam_coverage' => 'مصفوفة التغطية',
    'exam_evidence' => 'أدلة الامتحان', 'exam_review' => 'مراجعة الامتحان', 'exam_tracker' => 'متابعة الامتحان', 'exam_results' => 'مواصفات النتائج', 'exam_certificate' => 'مواصفات الشهادة', 'exam_other' => 'مستند امتحان غير مصنف', 'other' => 'غير مصنف',
];

/** The ten states the dashboard shows, by key. */
const ACADEMY_STATE_LABELS = [
    'new' => 'مكتشف حديثًا', 'changed' => 'معدّل', 'imported' => 'مستورد', 'unchanged' => 'لم يتغير', 'incomplete' => 'ناقص',
    'unmatched' => 'غير مطابق', 'extract_failed' => 'فشل الاستخراج', 'awaiting_review' => 'ينتظر النشر', 'ready' => 'جاهز', 'not_required' => 'غير مطلوب',
];

const ACADEMY_JOB_LABELS = [
    'scan' => 'فحص', 'import' => 'استيراد', 'running' => 'قيد التنفيذ', 'paused' => 'متوقف مؤقتًا', 'done' => 'اكتمل', 'failed' => 'فشل', 'cancelled' => 'أُلغي',
    'queued' => 'في الانتظار', 'skipped' => 'لم يتغير',
];

const ACADEMY_ERROR_LABELS = ['classification' => 'تصنيف', 'extraction' => 'استخراج', 'import' => 'استيراد', 'media' => 'وسائط'];

function academyLabel(array $map, string $key): string
{
    return $map[$key] ?? $key;
}

/** One document's state label key. */
function academyDocumentState(array $f): string
{
    if ($f['part'] === 'other') return 'unmatched';
    if (($f['extract_error'] ?? '') !== '') return 'extract_failed';
    if ($f['state'] === 'new') return 'new';
    if ($f['state'] === 'changed') return 'changed';
    return ($f['imported_sha256'] ?? null) !== null && $f['imported_sha256'] !== '' ? 'imported' : 'unchanged';
}

/**
 * Lessons seen in Drive, with their documents by part and one state: incomplete, extract_failed, new, changed,
 * awaiting_review or ready. Filters: level, track, lesson, part, state.
 *
 * @return array{total: int, rows: list<array<string, mixed>>, counts: array<string, int>}
 */
function academyDriveLessonRows(PDO $db, array $filter = [], int $limit = 100, int $offset = 0): array
{
    $files = $db->query("SELECT file_id, name, path, lesson_id, part, state, imported_sha256, extract_error FROM academy_drive_files
        WHERE removed = 0 AND lesson_id IS NOT NULL ORDER BY lesson_id, part")->fetchAll(PDO::FETCH_ASSOC);
    $byLesson = [];
    foreach ($files as $f) $byLesson[$f['lesson_id']][] = $f;
    $items = [];
    foreach ($db->query("SELECT id, status, published_revision FROM academy_items WHERE kind = 'lesson'")->fetchAll(PDO::FETCH_ASSOC) as $i) $items[$i['id']] = $i;
    $rows = [];
    $counts = [];
    foreach ($byLesson as $lesson => $docs) {
        $parts = [];
        foreach ($docs as $d) {
            if (!in_array($d['part'], ACADEMY_IMPORT_PARTS, true)) continue;
            $parts[$d['part']] = ['name' => $d['name'], 'state' => academyDocumentState($d), 'error' => (string) $d['extract_error']];
        }
        foreach (array_merge(ACADEMY_REQUIRED_PARTS, ['review', 'script_ar', 'script_en']) as $p) {
            $parts[$p] ??= ['name' => '', 'state' => in_array($p, ACADEMY_REQUIRED_PARTS, true) ? 'incomplete' : 'not_required', 'error' => ''];
        }
        $states = array_column($parts, 'state');
        $item = $items[$lesson] ?? null;
        $state = match (true) {
            in_array('extract_failed', $states, true) => 'extract_failed',
            in_array('incomplete', $states, true) => 'incomplete',
            $item === null => 'new',
            in_array('new', $states, true) || in_array('changed', $states, true) => 'changed',
            $item['status'] === 'published' => 'ready',
            default => 'awaiting_review',
        };
        [$level, $track] = array_pad(explode('-', (string) $lesson), 2, '');
        $row = ['lesson' => $lesson, 'level' => $level, 'track' => $track, 'state' => $state, 'parts' => $parts,
            'review' => $item['status'] ?? null, 'published' => $item !== null && $item['published_revision'] !== null];
        if (!empty($filter['level']) && $level !== $filter['level']) continue;
        if (!empty($filter['track']) && $track !== $filter['track']) continue;
        if (!empty($filter['lesson']) && !str_contains($lesson, strtoupper((string) $filter['lesson']))) continue;
        if (!empty($filter['part']) && !isset($parts[$filter['part']])) continue;
        if (!empty($filter['part']) && !empty($filter['state']) && $parts[$filter['part']]['state'] !== $filter['state']) continue;
        if (empty($filter['part']) && !empty($filter['state']) && $state !== $filter['state']) continue;
        $counts[$state] = ($counts[$state] ?? 0) + 1;
        $rows[] = $row;
    }
    return ['total' => count($rows), 'counts' => $counts, 'rows' => array_slice($rows, max(0, $offset), max(1, min(500, $limit)))];
}

/** Numbers for the stat cards. */
function academyDriveStatCards(PDO $db): array
{
    $report = academyReadinessReport($db);
    $sum = static fn (string $k): int => array_sum(array_column($report['levels'], $k));
    $media = [];
    foreach ($db->query("SELECT type, COUNT(*) c FROM academy_media_variants WHERE status = 'ready' GROUP BY type")->fetchAll(PDO::FETCH_ASSOC) as $r) $media[$r['type']] = (int) $r['c'];
    $errors = academyErrorReport($db, [], 1, 0)['counts'];
    return [
        'planned' => ['المخطط', array_sum(ACADEMY_LEVELS)],
        'discovered' => ['اكتُشف في Drive', (int) $db->query('SELECT COUNT(DISTINCT lesson_id) FROM academy_drive_files WHERE removed = 0 AND lesson_id IS NOT NULL')->fetchColumn()],
        'imported' => ['مستورد', $sum('imported')],
        'complete' => ['مكتمل المكونات', $sum('complete')],
        'incomplete' => ['ناقص', $sum('imported') - $sum('complete')],
        'awaiting' => ['ينتظر النشر', (int) $report['unpublishedLessons']],
        'published' => ['منشور', $sum('published')],
        'audio' => ['صوت جاهز', $media['audio'] ?? 0],
        'video' => ['فيديو جاهز', $media['video'] ?? 0],
        'subtitle' => ['ترجمات جاهزة', $media['subtitle'] ?? 0],
        'image' => ['صور جاهزة', ($media['image'] ?? 0) + ($media['pdf'] ?? 0)],
        'quizzes' => ['اختبارات الدروس', (int) $db->query("SELECT COUNT(*) FROM academy_items WHERE kind = 'quiz'")->fetchColumn()],
        'exams' => ['امتحانات مخزنة', (int) $db->query('SELECT COUNT(DISTINCT exam_id) FROM academy_exam_forms')->fetchColumn()],
        'storage' => ['المساحة المستخدمة (MB)', (int) round(academyMediaBytesUsed($db) / 1048576)],
        'errors' => ['مشكلات', array_sum($errors)],
    ];
}

/** Real progress of a job: done and total units, percent, and what the unit is. */
function academyJobProgress(array $job): array
{
    $c = $job['counts'];
    if ($job['kind'] === 'scan') {
        $queued = count((array) ($job['cursor']['queue'] ?? []));
        $total = (int) ($c['folders'] ?? 0) + 1;
        $done = $job['status'] === 'done' ? $total : max(0, $total - $queued);
        $unit = 'مجلد';
    } else {
        $total = (int) ($c['lessons'] ?? 0);
        $done = (int) ($c['done'] ?? 0) + (int) ($c['skipped'] ?? 0) + (int) ($c['failed'] ?? 0);
        $unit = 'درس';
    }
    return ['done' => $done, 'total' => max($done, $total), 'percent' => $total > 0 ? (int) floor(100 * $done / max($done, $total)) : ($job['status'] === 'done' ? 100 : 0), 'unit' => $unit];
}

/** The latest scanned root folder, for "rescan". */
function academyDriveLastRoot(PDO $db): ?string
{
    foreach ($db->query("SELECT scope FROM academy_import_jobs WHERE kind = 'scan' ORDER BY created_at DESC, id DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN) as $scope) {
        $root = json_decode((string) $scope, true)['root'] ?? null;
        if (is_string($root) && academyDriveId($root)) return $root;
    }
    return null;
}

/** Scope from the dashboard form: lessons (space separated) or a prefix; mode. */
function academyAdminDriveScope(): array
{
    $lessons = array_values(array_filter(preg_split('/[\s,،]+/u', strtoupper(academyPost('lessons'))) ?: []));
    $prefix = strtoupper(trim(academyPost('prefix')));
    $scope = ['mode' => academyPost('mode') === 'all' ? 'all' : 'changed'];
    if ($lessons !== []) {
        foreach ($lessons as $l) if (!academyIdValid('lesson', $l)) throw new InvalidArgumentException('معرّف درس غير صالح: ' . $l);
        $scope['lessons'] = array_slice($lessons, 0, 100);
    } elseif ($prefix !== '') {
        if (preg_match('/^(FND|INT|ADV)(-[A-Z]{3})?-?$/', $prefix) !== 1) throw new InvalidArgumentException('البادئة مثل FND- أو FND-AQD-');
        $scope['prefix'] = rtrim($prefix, '-') . '-';
    } elseif ($scope['mode'] !== 'all') {
        throw new InvalidArgumentException('حدّد دروسًا أو بادئة أو اختر «كل الدروس».');
    }
    return $scope;
}

/** Runs one Drive action from the dashboard and returns the Arabic notice. */
function academyAdminDriveAction(PDO $db, array $user, string $action): string
{
    academyMigrate($db);
    $actor = academyActor($user);
    $jobId = academyPost('job_id');
    $job = static function () use ($db, $jobId): array {
        $j = preg_match('/^job-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/', $jobId) === 1 ? academyJobGet($db, $jobId) : null;
        return $j ?? throw new InvalidArgumentException('المهمة غير موجودة.');
    };
    $step = static function (array $j) use ($db): array {
        $drive = academyDriveAgentClient();
        return $j['kind'] === 'scan' ? academyDriveScanStep($db, $drive, $j['id']) : academyDriveImportStep($db, $drive, $j['id']);
    };
    $say = static function (array $j): string {
        $p = academyJobProgress($j);
        return sprintf('%s %s: %s — %d/%d %s (%d%%).', academyLabel(ACADEMY_JOB_LABELS, $j['kind']), $j['id'], academyLabel(ACADEMY_JOB_LABELS, $j['status']), $p['done'], $p['total'], $p['unit'], $p['percent'])
            . ($j['status'] === 'running' ? ' اضغط «متابعة» لإكمالها.' : '');
    };
    switch ($action) {
        case 'academy_drive_scan':
        case 'academy_drive_rescan':
            $root = $action === 'academy_drive_rescan' ? (academyDriveLastRoot($db) ?? throw new InvalidArgumentException('لا يوجد فحص سابق؛ أدخل معرّف المجلد.')) : trim(academyPost('folder_id'));
            if (!academyDriveId($root)) throw new InvalidArgumentException('معرّف مجلد Drive غير صالح.');
            $drive = academyDriveAgentClient();
            return $say(academyDriveScanStep($db, $drive, academyDriveScanStart($db, $root, $actor)));
        case 'academy_drive_reclassify':
            $r = academyDriveReclassify($db, null, 50);
            return "أُعيد تصنيف {$r['checked']} ملفًا؛ تغيّر تصنيف {$r['changed']}. الملفات التي تغيّرت صارت «معدّل» وستُقرأ في المعاينة التالية. لم يُستورد شيء.";
        case 'academy_drive_preview':
            $drive = academyDriveAgentClient();
            $id = academyDriveImportStart($db, $actor, academyAdminDriveScope() + ['dryRun' => true]);
            return 'معاينة (لا يُحفظ شيء). ' . $say(academyDriveImportStep($db, $drive, $id));
        case 'academy_drive_commit':
            if (academyPost('academy_confirm') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة نتيجة المعاينة.');
            $preview = $job();
            if ($preview['kind'] !== 'import' || empty($preview['scope']['dryRun']) || $preview['status'] !== 'done') throw new InvalidArgumentException('اختر معاينة مكتملة.');
            if (!academyDriveAgentPreviewClean($db, $preview)) throw new InvalidArgumentException('المعاينة فيها دروس ناقصة أو سجلات معزولة؛ أصلحها أو ضيّق النطاق.');
            if (time() - (int) $preview['updated_at'] > ACADEMY_DRIVE_AGENT_PREVIEW_TTL) throw new InvalidArgumentException('انتهت صلاحية المعاينة؛ أعد المعاينة.');
            // The page carried a token of the preview and the Drive inventory as they were; a changed inventory or a
            // second submit (the inventory moved when the first one imported) is refused.
            if (!hash_equals(academyDriveAgentToken($db, (string) $preview['actor'], $preview), academyPost('confirmation'))) {
                throw new InvalidArgumentException('تغيّر محتوى Drive أو استُخدمت هذه المعاينة؛ أعد المعاينة.');
            }
            $scope = array_intersect_key($preview['scope'], array_flip(['lessons', 'prefix', 'mode']));
            $drive = academyDriveAgentClient();
            $id = academyDriveImportStart($db, $actor, $scope + ['dryRun' => false, 'requireComplete' => true]);
            academyJobLog($db, $id, 'info', 'committed from preview ' . $preview['id'] . ' in the dashboard by ' . $actor);
            return 'استيراد كمسودات (لا يُنشر شيء). ' . $say(academyDriveImportStep($db, $drive, $id));
        case 'academy_job_step':
            return $say($step($job()));
        case 'academy_job_pause':
            $j = $job();
            if ($j['status'] !== 'running') throw new InvalidArgumentException('المهمة ليست قيد التنفيذ.');
            academyJobSave($db, $j['id'], 'paused', $j['cursor'], $j['counts']);
            academyJobLog($db, $j['id'], 'info', 'paused by ' . $actor);
            return 'أُوقفت المهمة مؤقتًا. ما أُنجز محفوظ.';
        case 'academy_job_resume':
            $j = $job();
            if ($j['status'] !== 'paused') throw new InvalidArgumentException('المهمة ليست متوقفة.');
            academyJobSave($db, $j['id'], 'running', $j['cursor'], $j['counts']);
            academyJobLog($db, $j['id'], 'info', 'resumed by ' . $actor);
            return $say($step(academyJobGet($db, $j['id'])));
        case 'academy_job_retry':
            $j = $job();
            if ($j['kind'] !== 'import') throw new InvalidArgumentException('تُعاد محاولة مهام الاستيراد فقط؛ للفحص ابدأ فحصًا جديدًا.');
            $n = academyDriveImportRetry($db, $j['id']);
            return "أُعيدت {$n} درسًا إلى الانتظار. " . $say($step(academyJobGet($db, $j['id'])));
        case 'academy_media_drive':
            $lessons = array_values(array_filter(preg_split('/[\s,،]+/u', strtoupper(academyPost('lessons'))) ?: []));
            $prefix = strtoupper(trim(academyPost('prefix')));
            $opts = $lessons !== [] ? ['lessons' => $lessons] : ($prefix !== '' ? ['prefix' => $prefix] : throw new InvalidArgumentException('حدّد دروسًا أو بادئة.'));
            $commit = academyPost('academy_confirm') === 'yes';
            $type = academyPost('media_type');
            if ($type !== '') {
                if (!in_array($type, ['audio', 'video', 'subtitle', 'image', 'pdf'], true)) throw new InvalidArgumentException('نوع وسائط غير صالح');
                $opts['types'] = [$type];
            }
            $opts['retry'] = academyPost('media_retry') === 'yes';
            $r = academyMediaDriveImport($db, academyDriveAgentClient(), $actor, $opts + ['dryRun' => !$commit]);
            return ($commit ? 'نُزّل' : 'معاينة: سيُنزّل') . " {$r['attached']}، بلا تغيير {$r['unchanged']}، غير مطابق {$r['unmatched']}، متعارض {$r['ambiguous']}، مرفوض {$r['rejected']}"
                . "، مستبعد {$r['excluded']}، مؤجل {$r['blocked']}" . ($r['capacityError'] !== null ? ' — ' . $r['capacityError'] : '')
                . ($r['remaining'] > 0 ? "، متبقٍ {$r['remaining']}" . ($r['capacityError'] === null ? ' (اضغط مرة أخرى)' : ' (عالج التخزين أولًا)') : '') . ($r['choiceRequired'] > 0 ? "، يلزم اختيار النسخة في {$r['choiceRequired']} خانة" : '') . '. لم يُنشر شيء.';
        case 'academy_media_select':
            $r = m1PublishRun($db, $user, m1AttachmentsSpec($action, academyPost('media_id'), static fn (PDO $db): ?array => academyMediaVariant($db, academyPost('media_id')),
                static fn (PDO $db): array => academyMediaVariantSelect($db, $actor, academyPost('media_id'))));
            return 'صارت ' . $r['mediaId'] . ' النسخة النشطة' . ($r['slot'] !== null ? ' في ' . $r['slot'] : '') . '. لم يُنشر شيء.';
        case 'academy_exam_import':
            $examId = academyPost('exam_id');
            if (preg_match('/^(' . ACADEMY_EXAM_ID_RE . ')$/', $examId) !== 1) throw new InvalidArgumentException('معرّف امتحان غير صالح.');
            $commit = academyPost('academy_confirm') === 'yes';
            $r = academyExamImport($db, academyDriveAgentClient(), $examId, $actor, $commit);
            return ($commit ? 'حُفظ' : 'معاينة:') . " نموذج {$examId} المراجعة {$r['revision']}" . ($r['changed'] ? '' : ' (لم يتغير)') . '. المفاتيح على الخادم فقط، والامتحان مسودة.';
    }
    throw new InvalidArgumentException('إجراء غير معروف.');
}

const ACADEMY_DRIVE_ACTIONS = ['academy_drive_scan', 'academy_drive_rescan', 'academy_drive_reclassify', 'academy_drive_preview', 'academy_drive_commit',
    'academy_job_step', 'academy_job_pause', 'academy_job_resume', 'academy_job_retry', 'academy_media_drive', 'academy_media_select', 'academy_exam_import'];
