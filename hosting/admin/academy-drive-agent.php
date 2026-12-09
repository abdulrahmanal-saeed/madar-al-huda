<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-drive-import.php';
require_once __DIR__ . '/academy-grants.php';
require_once __DIR__ . '/academy-media-drive.php';
require_once __DIR__ . '/academy-readiness.php';
require_once __DIR__ . '/academy-exams.php';
require_once __DIR__ . '/academy-errors.php';
require_once __DIR__ . '/academy-storage-health.php';
require_once __DIR__ . '/academy-activity-backfill.php';
require_once __DIR__ . '/academy-ai-extract.php';
require_once __DIR__ . '/agent-limits.php';

/*
 * MCP tools for the Google Drive -> Academy pipeline. Drive is only ever read (drive.readonly). Everything
 * that reaches the Academy lands as a DRAFT through the same importer as the package tools. There is no tool
 * here to approve, publish, withdraw or delete.
 *
 * The cycle an assistant follows:
 *   academy_drive_status -> academy_drive_scan (+ academy_drive_job_step until done) -> academy_drive_inventory
 *   -> academy_drive_extract (one lesson, nothing saved) -> academy_drive_import_preview (a dry-run job)
 *   -> show the owner -> academy_drive_import_commit (preview job + token + ownerConfirmed=true).
 */

const ACADEMY_DRIVE_AGENT_PREVIEW_TTL = 900;
/** Lessons per bulk preview chunk. */
const ACADEMY_DRIVE_AGENT_CHUNK = 50;

/** The Drive client for this host; tests replace it through $GLOBALS['academy_drive_client']. */
function academyDriveAgentClient(): AcademyDriveClient
{
    $override = $GLOBALS['academy_drive_client'] ?? null;
    if ($override instanceof AcademyDriveClient) return $override;
    $path = academyDriveCredentialsPath();
    $status = academyDriveSetupStatus($path);
    if (!$status['configured']) throw new RuntimeException('Google Drive is not connected: ' . $status['reason']);
    return AcademyGoogleDrive::fromFile($path);
}

function academyDriveAgentTools(): array
{
    $schema = static fn (array $props, array $required): array => [
        'type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $required, 'additionalProperties' => false];
    $read = ['readOnlyHint' => true];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false];
    $paging = ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0]];
    $jobId = ['type' => 'string', 'pattern' => '^job-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$'];
    $lesson = ['type' => 'string', 'maxLength' => 40];
    $scope = [
        'lessons' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $lesson, 'description' => 'Only these lessons (e.g. FND-AQD-01).'],
        'prefix' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Lesson id prefix, e.g. FND- or FND-AQD-.'],
        'mode' => ['type' => 'string', 'enum' => ['changed', 'all'], 'description' => 'changed (default): lessons with a new or changed document. all: every lesson in the inventory.'],
        'force' => ['type' => 'boolean', 'description' => 'Overwrite a draft that a person edited in the dashboard, or replace values of a draft saved from an MCP package. Leave out unless the owner asks: without it a package draft is completed (missing parts added, existing values, questions, links and media kept) and a dashboard edit is a conflict.'],
    ];
    return [
        ['name' => 'academy_drive_status', 'description' => 'Is Google Drive connected (read-only key present), which account must the folder be shared with, and what the Drive inventory holds by document part and state. Never returns secrets.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'academy_drive_scan', 'description' => 'Start a scan of a shared Drive folder tree into the inventory (read-only on Drive) and run its first step. Continue with academy_drive_job_step until the job is done. The inventory records new, changed, unchanged and removed documents.',
            'inputSchema' => $schema(['folderId' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{10,128}$']], ['folderId']), 'annotations' => $write],
        ['name' => 'academy_drive_job_step', 'description' => 'Advance a scan or import job by a bounded amount of work (safe to repeat; resumes after a crash). A finished dry-run import returns the confirmation token.',
            'inputSchema' => $schema(['jobId' => $jobId], ['jobId']), 'annotations' => $write],
        ['name' => 'academy_drive_job', 'description' => 'One job with counts, per-lesson results (import) and log lines, or - without jobId - the recent jobs. Paged.',
            'inputSchema' => $schema(['jobId' => $jobId, 'state' => ['type' => 'string', 'enum' => ['queued', 'done', 'skipped', 'failed']],
                'logAfter' => ['type' => 'integer', 'minimum' => 0], 'kind' => ['type' => 'string', 'enum' => ['scan', 'import']]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_drive_job_control', 'description' => 'retry: queue the failed lessons of an import job again (up to 3 attempts each). cancel: stop a running or queued job; finished work stays.',
            'inputSchema' => $schema(['jobId' => $jobId, 'action' => ['type' => 'string', 'enum' => ['retry', 'cancel']]], ['jobId', 'action']), 'annotations' => $write],
        ['name' => 'academy_drive_inventory', 'description' => 'Documents found in Drive, up to 50 per page, by lesson, part, state (new, changed, unchanged, removed) or lesson prefix. Parts: article_ar, article_en, quiz, flashcards, activity, evidence and others.',
            'inputSchema' => $schema(['lesson' => $lesson, 'prefix' => ['type' => 'string', 'maxLength' => 20],
                'part' => ['type' => 'string', 'maxLength' => 24], 'state' => ['type' => 'string', 'enum' => ['new', 'changed', 'unchanged']]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_drive_extract', 'description' => 'Read one lesson\'s documents from Drive and report what the extractor found (blocks, questions, cards, evidence, problems, unplaced lines) without saving anything. Use it to check a lesson before importing.',
            'inputSchema' => $schema(['lessonId' => $lesson], ['lessonId']), 'annotations' => $read],
        ['name' => 'academy_drive_import_preview', 'description' => 'Start a DRY-RUN import job for a scope (nothing is saved): per lesson it records whether drafts would be created, updated or left unchanged, and what would be quarantined or refused. Continue with academy_drive_job_step until done; the finished job gives the confirmation token. Show the owner the result.',
            'inputSchema' => $schema($scope, []), 'annotations' => $write],
        ['name' => 'academy_drive_import_commit', 'description' => 'Import exactly what a finished dry-run job previewed, as DRAFTS. Needs the preview job, its confirmation token (valid 15 minutes, only while the Drive inventory for those lessons is unchanged) and either ownerConfirmed=true or a grantId: an owner-created, revocable grant that covers the folders, levels, document kinds and size of the preview. Never approves or publishes anything.',
            'inputSchema' => $schema(['previewJob' => $jobId, 'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]],
                'grantId' => ['type' => 'string', 'pattern' => '^gr-[a-f0-9]{12}$']], ['previewJob', 'confirmation']), 'annotations' => $write],
        ['name' => 'academy_media_status', 'description' => 'Lesson media slots: counts by status and type, how many ready files have no recorded duration, the unmatched-file queue size, and a page of slots (filter by status or lesson prefix).',
            'inputSchema' => $schema(['status' => ['type' => 'string', 'enum' => ['missing', 'ready']], 'prefix' => ['type' => 'string', 'maxLength' => 20]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_media_verify', 'description' => 'Re-check one ready slot against storage: file present, size, content type and SHA-256 match the record.',
            'inputSchema' => $schema(['slotId' => ['type' => 'string', 'pattern' => '^(FND|INT|ADV)-[A-Z]{3}-[0-9]{2}-(AR|EN)\\.(mp3|mp4)$']], ['slotId']), 'annotations' => $read],
        ['name' => 'academy_media_import_from_drive', 'description' => 'Import verified lesson media in resumable batches. types optionally filters audio/video/subtitle/image/pdf; retry=true explicitly retries rejected files. Excluded producer versions are never downloaded. Stop on capacityError; otherwise repeat until remaining is 0 and inspect rejected. Requires ownerConfirmed=true or an allowed grant for real runs. Nothing is published.',
            'inputSchema' => $schema(['lessons' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $lesson], 'prefix' => ['type' => 'string', 'maxLength' => 20],
                'retry' => ['type' => 'boolean'], 'types' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => ['type' => 'string', 'enum' => ['audio', 'video', 'subtitle', 'image', 'pdf']]],
                'dryRun' => ['type' => 'boolean'], 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]], 'grantId' => ['type' => 'string', 'pattern' => '^gr-[a-f0-9]{12}$']], ['dryRun']), 'annotations' => $write],
        ['name' => 'academy_list_missing_content', 'description' => 'Imported lessons that lack a component (Arabic or English article, quiz, questions, review cards, activity, evidence), optionally for one level or one component. Paged.',
            'inputSchema' => $schema(['level' => ['type' => 'string', 'enum' => array_keys(ACADEMY_LEVELS)], 'component' => ['type' => 'string', 'enum' => ACADEMY_COMPONENTS]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_validate_relationships', 'description' => 'Referential checks over the whole Academy: quizzes, questions, cards, activities and media slots without their lesson or quiz, links that start at nothing or have an invalid target. Unresolved links are counted, not treated as errors.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'academy_drive_reclassify', 'description' => 'Run the current classification rules again over the stored Drive inventory (no Drive call): numbered part folders, lesson ids from folders, media/subtitle/image types. A file whose lesson or part changes goes back to "changed" so the next import preview reads it. Nothing is imported, deleted or published.',
            'inputSchema' => $schema(['prefix' => ['type' => 'string', 'maxLength' => 20]], []), 'annotations' => $write],
        ['name' => 'academy_grant_status', 'description' => 'The owner-created import grants this key may use: state, folders, levels, document kinds, what each allows (create/update drafts, media, choosing the media version, exams), the per-commit lesson limit and expiry. Read-only: grants are created and revoked by the owner in the dashboard; none ever allows approving or publishing.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'academy_media_variants', 'description' => 'Every media version of lessons grouped by lesson, language and type (audio, video, subtitle, image, pdf): plain/illustrated variants and versions, status, size, SHA-256, duration, which one is active and where a choice is required. Nothing is chosen automatically when there are several.',
            'inputSchema' => $schema(['lessons' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $lesson], 'prefix' => ['type' => 'string', 'maxLength' => 20],
                'type' => ['type' => 'string', 'enum' => ['audio', 'video', 'subtitle', 'image', 'pdf']], 'status' => ['type' => 'string', 'enum' => ['discovered', 'downloading', 'ready', 'changed', 'conflict', 'rejected']]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_media_select_active', 'description' => 'Make one downloaded and verified media version the active one for its lesson, language and type (audio, video or subtitle); it then fills the served slot. Logged. Needs ownerConfirmed=true or a grantId that allows choosing the media version. Publishes nothing.',
            'inputSchema' => $schema(['mediaId' => ['type' => 'string', 'maxLength' => 120, 'pattern' => '^(FND|INT|ADV)-[A-Z]{3}-[0-9]{2}\\.(AR|EN|XX)\\.(audio|video|subtitle)\\.[a-z0-9-]{1,40}\\.v[0-9]{1,3}$'],
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]], 'grantId' => ['type' => 'string', 'pattern' => '^gr-[a-f0-9]{12}$']], ['mediaId']), 'annotations' => $write],
        ['name' => 'academy_subtitles_status', 'description' => 'Subtitle files (SRT/VTT) per lesson and language, which version is active, and lessons whose audio or video in a language has no subtitles.',
            'inputSchema' => $schema(['prefix' => ['type' => 'string', 'maxLength' => 20]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_images_status', 'description' => 'Images and PDFs per lesson with their status, and lessons whose visuals document (the source of alt text) is missing. Alt text is never invented.',
            'inputSchema' => $schema(['prefix' => ['type' => 'string', 'maxLength' => 20]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_error_report', 'description' => 'Everything that keeps a Drive file from the Academy, one row per problem: category (classification, extraction, import, media), lesson, file, path, kind, reason and the action to take. Paged; counts per category.',
            'inputSchema' => $schema(['category' => ['type' => 'string', 'enum' => ACADEMY_ERROR_CATEGORIES], 'prefix' => ['type' => 'string', 'maxLength' => 20]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_bulk_import_preview', 'description' => 'DRY-RUN import of a whole level (optionally one track) in chunks of ' . ACADEMY_DRIVE_AGENT_CHUNK . ' lessons. Step the job with academy_drive_job_step until done, then commit with academy_bulk_import_commit. With mode "changed" (default) committed lessons drop out of the selection, so preview chunk 0 again after each commit.',
            'inputSchema' => $schema(['level' => ['type' => 'string', 'enum' => array_keys(ACADEMY_LEVELS)], 'track' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                'mode' => ['type' => 'string', 'enum' => ['changed', 'all']], 'chunk' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 20]], ['level']), 'annotations' => $write],
        ['name' => 'academy_bulk_import_commit', 'description' => 'Import a finished bulk preview as DRAFTS under an owner grant (required here) that covers its folders, levels, kinds and size. Same checks as academy_drive_import_commit. Never approves or publishes.',
            'inputSchema' => $schema(['previewJob' => $jobId, 'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'grantId' => ['type' => 'string', 'pattern' => '^gr-[a-f0-9]{12}$']], ['previewJob', 'confirmation', 'grantId']), 'annotations' => $write],
        ['name' => 'academy_complete_missing', 'description' => 'Start a DRY-RUN import of only the lessons that are incomplete (a missing article, quiz, cards, activity or evidence) or not imported yet but have documents in Drive (up to 100). Each lesson is re-read in full; the draft keeps what it had. Commit the finished preview with academy_drive_import_commit.',
            'inputSchema' => $schema(['level' => ['type' => 'string', 'enum' => array_keys(ACADEMY_LEVELS)], 'prefix' => ['type' => 'string', 'maxLength' => 20]], []), 'annotations' => $write],
        ['name' => 'academy_exams_status', 'description' => 'Track exams, level finals and the academy final: which exam documents are in Drive (form AR/EN, answer key, bank, coverage, evidence, review), whether a fixed form is stored, its revision, question count and pass mark. Never returns answer keys.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
        ['name' => 'academy_exam_extract', 'description' => 'Read one exam\'s documents from Drive and check them (same question ids in AR, EN and the key, options, the key names an existing option, lesson ids, declared count and pass mark) without saving. Reports counts and problems; never returns the answers.',
            'inputSchema' => $schema(['examId' => ['type' => 'string', 'pattern' => '^(' . ACADEMY_EXAM_ID_RE . ')$']], ['examId']), 'annotations' => $read],
        ['name' => 'academy_exam_import', 'description' => 'Store a checked exam form (questions and server-side answer key, append-only) and its exam blueprint as a DRAFT. dryRun=true says what would change. A real run needs ownerConfirmed=true or a grantId that allows exams. Questions and keys are taken exactly as written; nothing is published.',
            'inputSchema' => $schema(['examId' => ['type' => 'string', 'pattern' => '^(' . ACADEMY_EXAM_ID_RE . ')$'], 'dryRun' => ['type' => 'boolean'],
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]], 'grantId' => ['type' => 'string', 'pattern' => '^gr-[a-f0-9]{12}$']], ['examId', 'dryRun']), 'annotations' => $write],
        ['name' => 'academy_activity_backfill', 'description' => 'Give imported lessons the activities that were kept only as internal text: read from the original lines stored on the lesson (or, with fromDrive=true, from the lesson documents in Drive, read-only), structured readers first, otherwise kept as written as an ungraded open activity. dryRun=true shows per lesson what would be created, unchanged or in conflict and returns a token; the real run needs that token and ownerConfirmed=true. missingOnly (default true) skips lessons that already have an activity. A record a person edited in the dashboard is never overwritten. Saves drafts only; publishes nothing; does not touch the lesson or learner progress.',
            'inputSchema' => $schema(['lessons' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $lesson], 'prefix' => ['type' => 'string', 'maxLength' => 20],
                'missingOnly' => ['type' => 'boolean'], 'fromDrive' => ['type' => 'boolean'], 'dryRun' => ['type' => 'boolean'],
                'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'], 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['dryRun']), 'annotations' => $write],
        ['name' => 'academy_ai_source', 'description' => 'AI extraction fallback, manual mode: the source text of one lesson part (activity, flashcards or quiz), what the deterministic parser makes of it (an AI reading is needed only when deterministic.ok is false), the source hash, revision and parser/schema versions, and a ready prompt. Read the source with fromDrive=true (read-only) when it is not stored on the lesson. Also says whether an automated provider is configured (never the key). Writes nothing.',
            'inputSchema' => $schema(['lessonId' => $lesson, 'part' => ['type' => 'string', 'enum' => ['activity', 'flashcards', 'quiz']], 'fromDrive' => ['type' => 'boolean']], ['lessonId', 'part']), 'annotations' => $read],
        ['name' => 'academy_ai_submit', 'description' => 'AI extraction fallback, manual mode: validate the JSON an assistant produced from academy_ai_source\'s prompt. Every learner-facing text must appear in the source, keys need the source excerpt that states them (keySource), ids must belong to the lesson, state and internal fields are refused. dryRun=true returns diagnostics, the diff against what is stored, the import preview and a token; the real run needs the same output, the token and ownerConfirmed=true, re-reads the source (refused with SOURCE_MISMATCH if it changed), takes a verified snapshot and saves drafts only. A person\'s edit is a conflict, never overwritten.',
            'inputSchema' => $schema(['lessonId' => $lesson, 'part' => ['type' => 'string', 'enum' => ['activity', 'flashcards', 'quiz']], 'fromDrive' => ['type' => 'boolean'],
                'sourceHash' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'], 'output' => ['type' => 'string', 'maxLength' => 524288],
                'assistant' => ['type' => 'string', 'maxLength' => 60, 'description' => 'Which assistant produced the output (recorded as provenance).'],
                'dryRun' => ['type' => 'boolean'], 'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'], 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['lessonId', 'part', 'sourceHash', 'output', 'dryRun']), 'annotations' => $write],
        ['name' => 'academy_ai_run', 'description' => 'AI extraction fallback, automated mode (only when a provider is configured on the server): sends academy_ai_source\'s prompt to the provider within the daily limits, then applies exactly the academy_ai_submit checks. Refused when the deterministic parser already reads the part. dryRun=true previews and returns a token; the real run needs the token and ownerConfirmed=true (the cached answer is reused, so the commit saves what was previewed). Drafts only.',
            'inputSchema' => $schema(['lessonId' => $lesson, 'part' => ['type' => 'string', 'enum' => ['activity', 'flashcards', 'quiz']], 'fromDrive' => ['type' => 'boolean'],
                'dryRun' => ['type' => 'boolean'], 'confirmation' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'], 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['lessonId', 'part', 'dryRun']), 'annotations' => $write],
        ['name' => 'academy_storage_health', 'description' => 'Read-only diagnostics of the private storage behind imports: database, WAL and SHM files (size, mode, owner), free space and account quota where the host shows it, process file-size limits, the temp folder, the backup snapshots and media folders. check=true adds an integrity quick_check of the live file and of the newest snapshot. probe=true starts a probe job and returns its probeJob id at once: after the answer the server writes a trial snapshot with each backup method (or only method="vacuum" or "online") into the backup folder, checks it and deletes it (the database and existing snapshots are untouched). Read the result by calling again with probeJob alone, while status is queued or running (a large database takes minutes per method). Never returns content or secrets.',
            'inputSchema' => $schema(['check' => ['type' => 'boolean'], 'probe' => ['type' => 'boolean'], 'method' => ['type' => 'string', 'enum' => ACADEMY_BACKUP_METHODS],
                'probeJob' => ['type' => 'string', 'pattern' => '^probe-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$']], []), 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true]],
        ['name' => 'academy_readiness_report', 'description' => 'Where the Academy stands: lessons planned vs imported vs complete per level, missing components, media, links, items by status, and the next steps. Complete never means reviewed, approved or publishable.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
    ];
}

/** Ties a commit to the dry run: actor, job, scope, the source files as they were, and the previewed counts. */
function academyDriveAgentToken(PDO $db, string $actor, array $job): string
{
    $scope = $job['scope'];
    $lessons = academyDriveImportSelection($db, $scope);
    $counts = array_intersect_key($job['counts'], array_flip(['lessons', 'done', 'skipped', 'failed', 'created', 'updated', 'unchanged', 'quarantined']));
    ksort($counts);
    return academyHash(['actor' => $actor, 'job' => $job['id'], 'scope' => [
        'mode' => $scope['mode'] ?? 'changed', 'force' => !empty($scope['force']), 'lessons' => $scope['lessons'] ?? null, 'prefix' => $scope['prefix'] ?? null],
        'selection' => $lessons, 'snapshot' => academyDriveImportSnapshot($db, $lessons), 'counts' => $counts]);
}

/** Completed processing is not the same as a complete import. Old preview jobs are checked too. */
function academyDriveAgentPreviewClean(PDO $db, array $job): bool
{
    if ((int) ($job['counts']['failed'] ?? 0) !== 0 || (int) ($job['counts']['quarantined'] ?? 0) !== 0) return false;
    $q = $db->prepare("SELECT state, detail FROM academy_import_job_items WHERE job_id = ?");
    $q->execute([$job['id']]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['state'] === 'skipped') continue;
        if ($row['state'] !== 'done') return false;
        $detail = json_decode((string) $row['detail'], true);
        if (!is_array($detail) || ($detail['importable'] ?? false) !== true || !empty($detail['skippedParts']) || !empty($detail['counts']['quarantined'])) return false;
    }
    return true;
}

/** Job view shared by several tools; the token appears only for a finished, clean dry run. */
function academyDriveAgentJobView(PDO $db, string $actor, array $job): array
{
    $view = ['id' => $job['id'], 'kind' => $job['kind'], 'status' => $job['status'], 'counts' => $job['counts'], 'error' => $job['error'] ?? '',
        'createdAt' => (int) $job['created_at'], 'updatedAt' => (int) $job['updated_at']];
    if (!empty($job['busy'])) $view['busy'] = 'Another request is stepping this job now (DATABASE_BUSY avoided); call the step again in a few seconds.';
    if ($job['kind'] === 'import') {
        $view['dryRun'] = !empty($job['scope']['dryRun']);
        $view['complete'] = $job['status'] === 'done';
        if ($view['dryRun'] && $job['status'] === 'done') {
            $clean = academyDriveAgentPreviewClean($db, $job);
            $view['importable'] = $clean;
            $view['confirmation'] = $clean ? academyDriveAgentToken($db, $actor, $job) : null;
            if (!$clean) $view['note'] = 'Some lessons failed, have incomplete parts or quarantined records; fix them or narrow the scope before committing.';
        }
    }
    return $view;
}

function academyDriveAgentCall(PDO $db, array $key, string $tool, array $args): array
{
    $keyId = filter_var($key['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($keyId === false) throw new AgentError('Authenticated MCP key required');
    $tools = academyDriveAgentTools();
    $index = array_search($tool, array_column($tools, 'name'), true);
    if ($index === false) throw new AgentError('Unknown academy drive tool');
    $schema = $tools[$index]['inputSchema'];
    if (array_diff(array_keys($args), array_keys((array) $schema['properties'])) !== []
        || array_diff($schema['required'], array_keys($args)) !== []) {
        throw new AgentError('Unexpected or missing arguments');
    }
    try {
        academyMigrate($db);
        $actor = 'mcp-key:' . $keyId;
        $limit = $args['limit'] ?? 50;
        $offset = $args['offset'] ?? 0;
        if (!is_int($limit) || $limit < 1 || $limit > 50 || !is_int($offset) || $offset < 0) throw new InvalidArgumentException('Invalid pagination');
        $jobId = isset($args['jobId']) ? (string) $args['jobId'] : null;
        $loadJob = static function (?string $id, ?string $kind = null) use ($db): array {
            $job = $id === null ? null : academyJobGet($db, $id);
            if ($job === null || ($kind !== null && $job['kind'] !== $kind)) throw new InvalidArgumentException('Job not found');
            return $job;
        };
        switch ($tool) {
            case 'academy_list_missing_content':
                return academyMissingContent($db, isset($args['level']) ? (string) $args['level'] : null, isset($args['component']) ? (string) $args['component'] : null, $limit, $offset);
            case 'academy_validate_relationships':
                return academyValidateRelationships($db);
            case 'academy_readiness_report':
                return academyReadinessReport($db);
            case 'academy_media_status':
                return academyMediaStatus($db, isset($args['status']) ? (string) $args['status'] : null, isset($args['prefix']) ? (string) $args['prefix'] : null, $limit, $offset);
            case 'academy_media_verify':
                return academyMediaVerifySlot($db, (string) $args['slotId']);
            case 'academy_media_import_from_drive':
                $opts = array_intersect_key($args, array_flip(['lessons', 'prefix', 'types', 'retry']));
                if (empty($opts['lessons']) && empty($opts['prefix'])) throw new InvalidArgumentException('Give lessons or a prefix; an unscoped media import is refused');
                if (($args['dryRun'] ?? null) === true) return academyMediaDriveImport($db, academyDriveAgentClient(), $actor, $opts + ['dryRun' => true]);
                $grantId = isset($args['grantId']) ? (string) $args['grantId'] : null;
                if ($grantId === null && ($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation (or a grant that allows media) is required');
                $drive = academyDriveAgentClient();
                if ($grantId !== null) academyGrantAuthoriseMedia($db, $grantId, $keyId, academyMediaDriveImport($db, $drive, $actor, $opts + ['dryRun' => true]));
                return academyMediaDriveImport($db, $drive, $actor, $opts + ['dryRun' => false]);
            case 'academy_activity_backfill':
                $scope = array_intersect_key($args, array_flip(['lessons', 'prefix', 'missingOnly', 'fromDrive']));
                if (!isset($scope['lessons']) && !isset($scope['prefix'])) throw new InvalidArgumentException('Give lessons or a prefix');
                $driveExtract = !empty($scope['fromDrive']) ? static function (string $lessonId) use ($db): array {
                    $x = academyDriveLessonExtract($db, academyDriveAgentClient(), $lessonId);
                    $acts = array_values(array_map(static fn (array $i): array => $i['body'], array_filter($x['items'], static fn (array $i): bool => $i['kind'] === 'activity')));
                    return [$acts, array_values(array_filter($x['warnings'], static fn (string $w): bool => str_starts_with($w, 'activity')))];
                } : null;
                if (($args['dryRun'] ?? null) === true) return academyActivityBackfill($db, $scope, $actor, false, null, $driveExtract);
                if (($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation is required');
                return academyActivityBackfill($db, $scope, $actor, true, isset($args['confirmation']) ? (string) $args['confirmation'] : null, $driveExtract);
            case 'academy_ai_source':
            case 'academy_ai_submit':
            case 'academy_ai_run':
                $drive = !empty($args['fromDrive']) ? static fn (string $id): array => academyDriveLessonSources($db, academyDriveAgentClient(), $id) : null;
                $source = academyAiSource($db, (string) $args['lessonId'], (string) $args['part'], $drive);
                $config = academyAiConfig();
                if ($tool === 'academy_ai_source') {
                    return $source['found'] ? array_diff_key($source, ['lines' => 1]) + ['prompt' => academyAiPrompt($source), 'automated' => academyAiConfigView($config)]
                        : $source + ['automated' => academyAiConfigView($config)];
                }
                if (!$source['found']) throw new AcademyAiException($source['code'], 'There is no source text for this part');
                $commit = ($args['dryRun'] ?? null) !== true;
                if ($commit && ($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation is required');
                $token = isset($args['confirmation']) ? (string) $args['confirmation'] : null;
                if ($tool === 'academy_ai_submit') {
                    academyAiAssertSource($source, (string) $args['sourceHash']);
                    return academyAiApply($db, $source, (string) $args['output'], $actor, $commit, $token,
                        ['method' => 'ai-manual', 'provider' => isset($args['assistant']) ? mb_substr(trim((string) $args['assistant']), 0, 60) : null]);
                }
                if ($config === null) throw new InvalidArgumentException('No AI provider is configured; use academy_ai_source and academy_ai_submit (manual mode)');
                if ($source['deterministic']['ok']) throw new InvalidArgumentException('The deterministic parser already reads this part; no AI reading is needed');
                $answer = academyAiCall($db, $config, academyAiPrompt($source), storage());
                return academyAiApply($db, $source, $answer['text'], $actor, $commit, $token,
                    ['method' => 'ai-auto', 'provider' => $config['provider'], 'model' => $config['model']]) + ['cached' => $answer['cached'], 'output' => $answer['text']];
            case 'academy_storage_health':
                $probe = ($args['probe'] ?? false) === true;
                $method = isset($args['method']) ? (string) $args['method'] : null;
                if (isset($args['probeJob'])) {
                    if ($probe || $method !== null || ($args['check'] ?? false) === true) throw new InvalidArgumentException('probeJob reads a probe already started; pass it alone');
                    return ['probe' => academyBackupProbePoll($db, (string) $args['probeJob'])];
                }
                if ($method !== null && !$probe) throw new InvalidArgumentException('method applies only with probe=true');
                return academyStorageHealth($db, ['check' => ($args['check'] ?? false) === true, 'probe' => $probe, 'method' => $method]);
            case 'academy_drive_status':
                $setup = academyDriveSetupStatus();
                return ['drive' => $setup, 'inventory' => academyDriveSummary($db), 'readOnly' => true, 'scope' => ACADEMY_DRIVE_SCOPE];
            case 'academy_drive_scan':
                $drive = academyDriveAgentClient();
                $id = academyDriveScanStart($db, (string) $args['folderId'], $actor);
                return ['job' => academyDriveAgentJobView($db, $actor, academyDriveScanStep($db, $drive, $id))];
            case 'academy_drive_job_step':
                $job = $loadJob($jobId);
                $drive = academyDriveAgentClient();
                $job = $job['kind'] === 'scan' ? academyDriveScanStep($db, $drive, $job['id']) : academyDriveImportStep($db, $drive, $job['id']);
                return ['job' => academyDriveAgentJobView($db, $actor, $job)];
            case 'academy_drive_job':
                if ($jobId === null) {
                    return ['jobs' => academyJobList($db, $limit, $offset, isset($args['kind']) ? (string) $args['kind'] : null)];
                }
                $job = $loadJob($jobId);
                $out = ['job' => academyDriveAgentJobView($db, $actor, $job), 'log' => academyJobLogLines($db, $jobId, (int) ($args['logAfter'] ?? 0), $limit)];
                if ($job['kind'] === 'import') $out['lessons'] = academyDriveImportItems($db, $jobId, isset($args['state']) ? (string) $args['state'] : null, $limit, $offset);
                return $out;
            case 'academy_drive_job_control':
                $job = $loadJob($jobId);
                if ($args['action'] === 'retry') {
                    if ($job['kind'] !== 'import') throw new InvalidArgumentException('Only import jobs can be retried; start a new scan instead');
                    $n = academyDriveImportRetry($db, $jobId);
                    return ['requeued' => $n, 'job' => academyDriveAgentJobView($db, $actor, $loadJob($jobId))];
                }
                if (in_array($job['status'], ['done', 'failed', 'cancelled'], true)) throw new InvalidArgumentException('The job already finished');
                academyJobLog($db, $jobId, 'info', 'cancelled by ' . $actor);
                academyJobSave($db, $jobId, 'cancelled', $job['cursor'], $job['counts']);
                return ['job' => academyDriveAgentJobView($db, $actor, $loadJob($jobId))];
            case 'academy_drive_inventory':
                $filter = array_filter(['lesson' => $args['lesson'] ?? null, 'prefix' => $args['prefix'] ?? null, 'part' => $args['part'] ?? null, 'state' => $args['state'] ?? null],
                    static fn ($v): bool => $v !== null);
                return academyDriveInventory($db, $filter, $limit, $offset) + ['limit' => $limit, 'offset' => $offset];
            case 'academy_drive_extract':
                $lessonId = (string) $args['lessonId'];
                if (!academyIdValid('lesson', $lessonId)) throw new InvalidArgumentException('Invalid lesson id');
                return academyDriveAgentExtract($db, academyDriveAgentClient(), $lessonId);
            case 'academy_drive_import_preview':
                $scope = array_intersect_key($args, array_flip(['lessons', 'prefix', 'mode', 'force']));
                if ($scope === []) throw new InvalidArgumentException('Give lessons, a prefix or mode "all"; an unscoped import is refused');
                $drive = academyDriveAgentClient();
                $id = academyDriveImportStart($db, $actor, $scope + ['dryRun' => true]);
                return ['saved' => false, 'published' => false, 'job' => academyDriveAgentJobView($db, $actor, academyDriveImportStep($db, $drive, $id))];
            case 'academy_drive_import_commit':
            case 'academy_bulk_import_commit':
                $grantId = isset($args['grantId']) ? (string) $args['grantId'] : null;
                if ($grantId === null && ($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation (or an owner grant) is required');
                $preview = $loadJob($jobId = (string) $args['previewJob'], 'import');
                if (empty($preview['scope']['dryRun']) || $preview['status'] !== 'done') throw new InvalidArgumentException('The preview job has not finished; keep stepping it, then commit');
                if ($preview['actor'] !== $actor) throw new InvalidArgumentException('That preview belongs to another key');
                if (time() - (int) $preview['updated_at'] > ACADEMY_DRIVE_AGENT_PREVIEW_TTL) throw new InvalidArgumentException('The preview expired; run a new preview');
                if (!academyDriveAgentPreviewClean($db, $preview)) throw new InvalidArgumentException('The preview had failed or incomplete lessons or quarantined records; fix them or narrow the scope');
                $expected = academyDriveAgentToken($db, $actor, $preview);
                if (!hash_equals($expected, (string) $args['confirmation'])) throw new InvalidArgumentException('The preview is stale (the Drive inventory or the preview changed); preview again');
                if ($grantId !== null) academyGrantAuthorise($db, $grantId, $keyId, $preview);
                $scope = array_intersect_key($preview['scope'], array_flip(['lessons', 'prefix', 'mode', 'force']));
                $drive = academyDriveAgentClient();
                $id = academyDriveImportStart($db, $actor, $scope + ['dryRun' => false, 'requireComplete' => true]);
                academyJobLog($db, $id, 'info', 'committed from preview ' . $jobId . ($grantId !== null ? ' under grant ' . $grantId : ' with owner confirmation'));
                return ['saved' => true, 'published' => false, 'job' => academyDriveAgentJobView($db, $actor, academyDriveImportStep($db, $drive, $id))];
            case 'academy_drive_reclassify':
                return academyDriveReclassify($db, isset($args['prefix']) ? (string) $args['prefix'] : null, 100) + ['imported' => false, 'published' => false];
            case 'academy_grant_status':
                return academyGrantStatus($db, $keyId);
            case 'academy_media_variants':
                return academyMediaVariantsList($db, array_intersect_key($args, array_flip(['lessons', 'prefix', 'type', 'status'])), $limit, $offset);
            case 'academy_media_select_active':
                $grantId = isset($args['grantId']) ? (string) $args['grantId'] : null;
                if ($grantId === null && ($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation (or a grant that allows choosing the media version) is required');
                if (preg_match('/^[A-Z0-9.-]{10,120}$/i', (string) $args['mediaId']) !== 1) throw new InvalidArgumentException('Invalid media id');
                $variant = academyMediaVariant($db, (string) $args['mediaId']) ?? throw new InvalidArgumentException('Media not found');
                if ($grantId !== null) academyGrantAuthoriseSelect($db, $grantId, $keyId, $variant);
                return academyMediaVariantSelect($db, $actor . ($grantId !== null ? ' under grant ' . $grantId : ' with owner confirmation'), (string) $args['mediaId']) + ['published' => false];
            case 'academy_subtitles_status':
                return academySubtitlesStatus($db, isset($args['prefix']) ? (string) $args['prefix'] : null, $limit, $offset);
            case 'academy_images_status':
                return academyImagesStatus($db, isset($args['prefix']) ? (string) $args['prefix'] : null, $limit, $offset);
            case 'academy_error_report':
                return academyErrorReport($db, array_intersect_key($args, array_flip(['category', 'prefix'])), $limit, $offset) + ['limit' => $limit, 'offset' => $offset];
            case 'academy_bulk_import_preview':
                if (!isset(ACADEMY_LEVELS[(string) $args['level']]) || (isset($args['track']) && preg_match('/^[A-Z]{3}$/', (string) $args['track']) !== 1)) throw new InvalidArgumentException('Invalid level or track');
                if (isset($args['chunk']) && (!is_int($args['chunk']) || $args['chunk'] < 0 || $args['chunk'] > 20)) throw new InvalidArgumentException('Invalid chunk');
                $prefix = (string) $args['level'] . '-' . (isset($args['track']) ? (string) $args['track'] . '-' : '');
                $mode = (string) ($args['mode'] ?? 'changed');
                $all = academyDriveImportSelection($db, ['prefix' => $prefix, 'mode' => $mode]);
                sort($all);
                $chunk = (int) ($args['chunk'] ?? 0);
                $lessons = array_slice($all, $chunk * ACADEMY_DRIVE_AGENT_CHUNK, ACADEMY_DRIVE_AGENT_CHUNK);
                if ($lessons === []) return ['saved' => false, 'published' => false, 'totalLessons' => count($all), 'note' => $all === [] ? 'Nothing to import for ' . $prefix . ' in mode ' . $mode : 'That chunk is past the end'];
                $drive = academyDriveAgentClient();
                $id = academyDriveImportStart($db, $actor, ['lessons' => $lessons, 'mode' => $mode, 'dryRun' => true]);
                return ['saved' => false, 'published' => false, 'totalLessons' => count($all), 'chunk' => $chunk, 'chunks' => (int) ceil(count($all) / ACADEMY_DRIVE_AGENT_CHUNK),
                    'lessons' => $lessons, 'job' => academyDriveAgentJobView($db, $actor, academyDriveImportStep($db, $drive, $id))];
            case 'academy_complete_missing':
                $level = isset($args['level']) ? (string) $args['level'] : null;
                if ($level !== null && !isset(ACADEMY_LEVELS[$level])) throw new InvalidArgumentException('Invalid level');
                $prefix = strtoupper((string) preg_replace('/[^A-Za-z0-9-]/', '', (string) ($args['prefix'] ?? '')));
                $inDrive = array_flip(academyDriveImportSelection($db, ['mode' => 'all'] + ($prefix !== '' ? ['prefix' => $prefix] : [])));
                $targets = [];
                foreach (academyMissingContent($db, $level, null, 5000, 0)['lessons'] as $l) {
                    if (isset($inDrive[$l['lessonId']])) $targets[$l['lessonId']] = $l['missing'];
                }
                foreach (array_keys($inDrive) as $l) {
                    if (($level === null || str_starts_with($l, $level . '-')) && !isset($targets[$l]) && academyItem($db, 'lesson', $l) === null) $targets[$l] = ['not imported'];
                }
                ksort($targets);
                $targets = array_slice($targets, 0, 100, true);
                if ($targets === []) return ['saved' => false, 'published' => false, 'lessons' => [], 'note' => 'No incomplete lesson has documents in Drive'];
                $drive = academyDriveAgentClient();
                $id = academyDriveImportStart($db, $actor, ['lessons' => array_keys($targets), 'mode' => 'all', 'dryRun' => true]);
                return ['saved' => false, 'published' => false, 'lessons' => array_map(static fn (string $l, array $m): array => ['lessonId' => $l, 'missing' => $m], array_keys($targets), $targets),
                    'job' => academyDriveAgentJobView($db, $actor, academyDriveImportStep($db, $drive, $id))];
            case 'academy_exams_status':
                return ['exams' => academyExamStatus($db), 'keysReturned' => false];
            case 'academy_exam_extract':
                if (preg_match('/^(' . ACADEMY_EXAM_ID_RE . ')$/', (string) $args['examId']) !== 1) throw new InvalidArgumentException('Invalid exam id');
                $x = academyExamExtract($db, academyDriveAgentClient(), (string) $args['examId']);
                unset($x['form']);
                return $x + ['saved' => false, 'keysReturned' => false];
            case 'academy_exam_import':
                $examId = (string) $args['examId'];
                if (preg_match('/^(' . ACADEMY_EXAM_ID_RE . ')$/', $examId) !== 1) throw new InvalidArgumentException('Invalid exam id');
                $drive = academyDriveAgentClient();
                if (($args['dryRun'] ?? null) === true) return academyExamImport($db, $drive, $examId, $actor, false) + ['published' => false];
                $grantId = isset($args['grantId']) ? (string) $args['grantId'] : null;
                if ($grantId === null && ($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation (or a grant that allows exams) is required');
                if ($grantId !== null) academyGrantAuthoriseExam($db, $grantId, $keyId, $examId);
                return academyExamImport($db, $drive, $examId, $actor, true) + ['published' => false];
        }
    } catch (InvalidArgumentException | RuntimeException $error) {
        throw new AgentError($error->getMessage());
    }
    throw new AgentError('Unknown academy drive tool');
}

/** Reads a lesson's documents and summarises the extraction, per component. Saves nothing. */
function academyDriveAgentExtract(PDO $db, AcademyDriveClient $drive, string $lessonId): array
{
    $any = $db->prepare('SELECT part, name FROM academy_drive_files WHERE lesson_id = ? AND removed = 0 ORDER BY part, name');
    $any->execute([$lessonId]);
    $all = $any->fetchAll(PDO::FETCH_ASSOC);
    if ($all === []) throw new InvalidArgumentException('No documents for this lesson in the inventory; scan the folder first');
    $x = academyDriveLessonExtract($db, $drive, $lessonId);
    $components = array_map(static fn(array $c): array => array_diff_key($c, ['fileId' => 1]), $x['components']);
    $other = [];
    foreach ($all as $f) if (!in_array($f['part'], ACADEMY_IMPORT_PARTS, true)) $other[$f['part']][] = $f['name'];
    return ['lessonId' => $lessonId, 'importable' => $x['importable'], 'components' => $components, 'citations' => $x['citations'],
        'problems' => $x['problems'], 'warnings' => $x['warnings'], 'otherFiles' => $other,
        'records' => array_count_values(array_map(static fn(array $i): string => $i['kind'], $x['items'])), 'saved' => false];
}
