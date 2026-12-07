<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-drive-import.php';
require_once __DIR__ . '/academy-grants.php';
require_once __DIR__ . '/academy-media-drive.php';
require_once __DIR__ . '/academy-readiness.php';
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
        'force' => ['type' => 'boolean', 'description' => 'Overwrite a draft that a person edited after the last import. Leave out unless the owner asks.'],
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
        ['name' => 'academy_media_import_from_drive', 'description' => 'Match the audio/video files found in Drive to lesson slots by file name (e.g. FND-AQD-01-AR.mp3) and, unless dryRun, download, verify by content and fill them (up to 5 files per call; repeat until remaining is 0). The lesson must already be imported. Ambiguous, unmatched and unsupported files are reported, never guessed. Real runs need ownerConfirmed=true or a grantId that allows media. Nothing is published.',
            'inputSchema' => $schema(['lessons' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $lesson], 'prefix' => ['type' => 'string', 'maxLength' => 20],
                'dryRun' => ['type' => 'boolean'], 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]], 'grantId' => ['type' => 'string', 'pattern' => '^gr-[a-f0-9]{12}$']], ['dryRun']), 'annotations' => $write],
        ['name' => 'academy_list_missing_content', 'description' => 'Imported lessons that lack a component (Arabic or English article, quiz, questions, review cards, activity, evidence), optionally for one level or one component. Paged.',
            'inputSchema' => $schema(['level' => ['type' => 'string', 'enum' => array_keys(ACADEMY_LEVELS)], 'component' => ['type' => 'string', 'enum' => ACADEMY_COMPONENTS]] + $paging, []), 'annotations' => $read],
        ['name' => 'academy_validate_relationships', 'description' => 'Referential checks over the whole Academy: quizzes, questions, cards, activities and media slots without their lesson or quiz, links that start at nothing or have an invalid target. Unresolved links are counted, not treated as errors.',
            'inputSchema' => $schema([], []), 'annotations' => $read],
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

/** Job view shared by several tools; the token appears only for a finished, clean dry run. */
function academyDriveAgentJobView(PDO $db, string $actor, array $job): array
{
    $view = ['id' => $job['id'], 'kind' => $job['kind'], 'status' => $job['status'], 'counts' => $job['counts'], 'error' => $job['error'] ?? '',
        'createdAt' => (int) $job['created_at'], 'updatedAt' => (int) $job['updated_at']];
    if ($job['kind'] === 'import') {
        $view['dryRun'] = !empty($job['scope']['dryRun']);
        $view['complete'] = $job['status'] === 'done';
        if ($view['dryRun'] && $job['status'] === 'done') {
            $clean = (int) ($job['counts']['failed'] ?? 0) === 0;
            $view['confirmation'] = $clean ? academyDriveAgentToken($db, $actor, $job) : null;
            if (!$clean) $view['note'] = 'Some lessons failed in the preview; fix them or narrow the scope before committing.';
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
                $opts = array_intersect_key($args, array_flip(['lessons', 'prefix']));
                if ($opts === []) throw new InvalidArgumentException('Give lessons or a prefix; an unscoped media import is refused');
                if (($args['dryRun'] ?? null) === true) return academyMediaDriveImport($db, academyDriveAgentClient(), $actor, $opts + ['dryRun' => true]);
                $grantId = isset($args['grantId']) ? (string) $args['grantId'] : null;
                if ($grantId === null && ($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation (or a grant that allows media) is required');
                $drive = academyDriveAgentClient();
                if ($grantId !== null) academyGrantAuthoriseMedia($db, $grantId, $keyId, academyMediaDriveImport($db, $drive, $actor, $opts + ['dryRun' => true]));
                return academyMediaDriveImport($db, $drive, $actor, $opts + ['dryRun' => false]);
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
                $grantId = isset($args['grantId']) ? (string) $args['grantId'] : null;
                if ($grantId === null && ($args['ownerConfirmed'] ?? null) !== true) throw new InvalidArgumentException('Explicit owner confirmation (or an owner grant) is required');
                $preview = $loadJob($jobId = (string) $args['previewJob'], 'import');
                if (empty($preview['scope']['dryRun']) || $preview['status'] !== 'done') throw new InvalidArgumentException('The preview job has not finished; keep stepping it, then commit');
                if ($preview['actor'] !== $actor) throw new InvalidArgumentException('That preview belongs to another key');
                if (time() - (int) $preview['updated_at'] > ACADEMY_DRIVE_AGENT_PREVIEW_TTL) throw new InvalidArgumentException('The preview expired; run a new preview');
                if ((int) ($preview['counts']['failed'] ?? 0) !== 0) throw new InvalidArgumentException('The preview had failed lessons; fix them or narrow the scope');
                $expected = academyDriveAgentToken($db, $actor, $preview);
                if (!hash_equals($expected, (string) $args['confirmation'])) throw new InvalidArgumentException('The preview is stale (the Drive inventory or the preview changed); preview again');
                if ($grantId !== null) academyGrantAuthorise($db, $grantId, $keyId, $preview);
                $scope = array_intersect_key($preview['scope'], array_flip(['lessons', 'prefix', 'mode', 'force']));
                $drive = academyDriveAgentClient();
                $id = academyDriveImportStart($db, $actor, $scope + ['dryRun' => false]);
                academyJobLog($db, $id, 'info', 'committed from preview ' . $jobId . ($grantId !== null ? ' under grant ' . $grantId : ' with owner confirmation'));
                return ['saved' => true, 'published' => false, 'job' => academyDriveAgentJobView($db, $actor, academyDriveImportStep($db, $drive, $id))];
        }
    } catch (InvalidArgumentException | RuntimeException $error) {
        throw new AgentError($error->getMessage());
    }
    throw new AgentError('Unknown academy drive tool');
}

/** Reads a lesson's documents and summarises the extraction. Saves nothing. */
function academyDriveAgentExtract(PDO $db, AcademyDriveClient $drive, string $lessonId): array
{
    $files = $db->prepare('SELECT file_id, part, name, modified_time FROM academy_drive_files WHERE lesson_id = ? AND removed = 0 ORDER BY part, modified_time DESC');
    $files->execute([$lessonId]);
    $byPart = [];
    foreach ($files->fetchAll(PDO::FETCH_ASSOC) as $f) $byPart[$f['part']] ??= $f;
    if ($byPart === []) throw new InvalidArgumentException('No documents for this lesson in the inventory; scan the folder first');
    $report = ['lessonId' => $lessonId, 'parts' => [], 'problems' => []];
    foreach ($byPart as $part => $file) {
        if (!in_array($part, ACADEMY_IMPORT_PARTS, true)) {
            $report['parts'][$part] = ['document' => $file['name'], 'extracted' => false, 'note' => 'part type is not imported yet'];
            continue;
        }
        $lines = academyDocLines(academyDriveRetry(fn(): array => $drive->exportDocument($file['file_id'])));
        $entry = ['document' => $file['name'], 'modified' => $file['modified_time'], 'lines' => count($lines), 'extracted' => true];
        $problems = [];
        if ($part === 'article_ar' || $part === 'article_en') {
            [$title, $blocks] = academyParseArticle($lines, $part === 'article_ar' ? 'ar' : 'en');
            $entry += ['title' => $title, 'blocks' => count($blocks)];
            if ($blocks === []) $problems[] = 'no text blocks found';
        } elseif ($part === 'quiz') {
            [$quiz, $questions, $problems] = academyParseQuiz($lines, $lessonId);
            $entry += ['questions' => count($questions)];
        } elseif ($part === 'activity') {
            [$activity, $unparsed, $problems] = academyParseActivity($lines, $lessonId);
            $entry += ['activityFound' => $activity !== null, 'unplacedLines' => count($unparsed)];
        } elseif ($part === 'flashcards') {
            [$cards, $problems] = academyParseFlashcards($lines, $lessonId);
            $entry += ['cards' => count($cards)];
        } elseif ($part === 'evidence') {
            [$evidence, $unparsed, $problems] = academyParseEvidence($lines, $lessonId);
            $entry += ['entries' => count($evidence), 'unplacedLines' => count($unparsed)];
        }
        $entry['problems'] = $problems;
        foreach ($problems as $p) $report['problems'][] = $part . ': ' . $p;
        $report['parts'][$part] = $entry;
    }
    $report['importable'] = isset($byPart['article_ar']) || isset($byPart['article_en']);
    $report['saved'] = false;
    return $report;
}
