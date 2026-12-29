<?php
declare(strict_types=1);
// Backups go to a temporary folder, never into the repository.
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-admin.php';

/* Academy dashboard: actions, permissions and page rendering. Synthetic placeholder text only. */
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function m2L(string $ar, string $en): string { return $ar; }
function aca(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acaRejects(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { aca(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
// A file database, as in production: the pre-import backup snapshots it from a second connection.
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/acadm-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->prepare('INSERT INTO library VALUES (1, ?, 1, NULL)')->execute([json_encode(['app' => ['features' => ['academy' => false]]])]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner', 'name' => 'o'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'name' => 'r'];
$editor = ['id' => 3, 'role' => 'editor', 'name' => 'e'];

// Permissions.
foreach (['academy_import_preview', 'academy_import_commit'] as $a) {
    foreach ([$owner, $reviewer, $editor] as $u) aca(allowedAction($u, $a, 'academy'), "{$u['role']} may {$a}");
}
foreach ([$owner, $reviewer, $editor] as $u) aca(!allowedAction($u, 'academy_review', 'academy'), 'review workflow disabled');
foreach (['academy_publish', 'academy_withdraw', 'academy_grant_create', 'academy_grant_revoke'] as $a) {
    aca(allowedAction($owner, $a, 'academy') && !allowedAction($reviewer, $a, 'academy') && !allowedAction($editor, $a, 'academy'), "only the owner may {$a}");
}
aca(!allowedAction($owner, 'academy_unknown', 'academy'), 'unknown academy actions refused for everyone');
aca(canSee($editor, 'academy'), 'every role sees the page');
foreach (['academy_publish', 'academy_withdraw', 'academy_review', 'academy_import_commit', 'academy_grant_create', 'academy_grant_revoke'] as $a) aca(isset(AUDIT_ACTIONS[$a]), "{$a} is audited with a label");

// Import: preview, token, commit.
$package = ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 't', 'items' => [['kind' => 'lesson', 'body' => ['id' => 'FND-AQD-01',
    'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]]], ['kind' => 'lesson', 'body' => ['id' => 'bad']]]];
$_POST = ['import_payload' => json_encode($package, JSON_UNESCAPED_UNICODE)];
$preview = academyAdminImportPreview($db, $editor);
aca($preview['report']['created'] === 1 && $preview['report']['quarantined'] === 1 && !$preview['strict'], 'preview counts');
aca((int) $db->query('SELECT COUNT(*) FROM academy_items')->fetchColumn() === 0, 'preview saves nothing');
$_POST = ['import_payload' => json_encode($package), 'token' => str_repeat('0', 64)];
acaRejects(fn() => academyAdminChange($db, $editor, 'academy_import_commit'), 'قديمة');
$_POST = ['import_payload' => json_encode($package, JSON_UNESCAPED_UNICODE), 'token' => $preview['token']];
$_POST['import_payload'] = json_encode($package, JSON_UNESCAPED_UNICODE);
$notice = academyAdminChange($db, $editor, 'academy_import_commit');
aca(str_contains($notice, 'جديد 1') && str_contains($notice, 'محجوز 1') && str_contains($notice, 'لم يُعتمد'), 'commit notice says nothing was approved');
aca(academyItem($db, 'lesson', 'FND-AQD-01')['status'] === 'draft', 'saved as draft');
$_POST = ['import_payload' => '', 'token' => $preview['token']];
acaRejects(fn() => academyAdminImportPreview($db, $editor), 'الصق');
$_POST = ['import_payload' => '{nope'];
acaRejects(fn() => academyAdminImportPreview($db, $editor), 'JSON');
$_POST = ['import_payload' => json_encode($package), 'strict' => '1'];
acaRejects(fn() => academyAdminImportPreview($db, $editor), 'Strict');
$_POST = ['import_payload' => str_repeat('x', ACADEMY_ADMIN_MAX_PAYLOAD + 1)];
acaRejects(fn() => academyAdminImportPreview($db, $editor), 'أكبر');

// Review and publish through the dashboard actions.
$item = fn () => academyItem($db, 'lesson', 'FND-AQD-01');
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_review'), 'غير معروف');
$selection = 'FND-AQD-01:' . academyPublicationSnapshot(academyPublicationBundle($db, 'FND-AQD-01'));
$_POST = ['selected_lessons' => [$selection]];
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_publish'), 'علامة التأكيد');
$_POST['academy_confirm'] = 'yes';
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_publish'), 'المعاينة مفقودة');   // a checkbox alone does nothing
acaRejects(fn() => academyAdminChange($db, $reviewer, 'academy_publish'), 'role');
$lcToken = static function (string $action) use ($db, $owner): string {
    $preview = academyAdminLifecyclePreview($db, $owner, $action)['lifecycle'];
    aca($preview['confirmation'] !== null, 'the preview issued a confirmation: ' . implode(' ', $preview['simulation']['errors']));
    return $preview['confirmation']['token'];
};
$beforePreview = $item();
$_POST['token'] = $lcToken('academy_publish_preview');
aca($item() === $beforePreview, 'previewing a publication changed nothing');
aca(str_contains(academyAdminChange($db, $owner, 'academy_publish'), 'نُشر ما راجعته') && $item()['published_revision'] == 1, 'owner publishes draft after the preview and the confirmation');
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_publish'), 'لا يمكن تنفيذ هذا الإجراء');
$_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => 'سبب'];
$_POST['token'] = $lcToken('academy_archive_preview');
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_withdraw'), 'علامة التأكيد');
$_POST['academy_confirm'] = 'yes';
aca(str_contains(academyAdminChange($db, $owner, 'academy_withdraw'), 'أُرشف') && $item()['status'] === 'archived' && $item()['published_revision'] === null, 'the old withdraw action archives, with reason, preview and confirmation');
$_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => ''];
$_POST['token'] = $lcToken('academy_restore_preview');
$_POST['academy_confirm'] = 'yes';
aca(str_contains(academyAdminChange($db, $owner, 'academy_restore'), 'مسودة') && $item()['status'] === 'draft', 'owner brings an archived lesson back to draft');
acaRejects(fn() => academyAdminChange($db, $reviewer, 'academy_archive'), 'role');
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_nothing'), 'غير معروف');

// Pages render for every role and tab (and keep markup safe).
$render = function (array $u, array $get, ?array $preview = null) use ($db): string {
    $_GET = $get;
    $active = true;
    $user = $u;
    $academyPreview = $preview;
    ob_start();
    require __DIR__ . '/../admin/academy-admin-view.php';
    return (string) ob_get_clean();
};
$db->exec("INSERT INTO academy_media(id, lesson_id, language, type, status, updated_at) VALUES ('FND-AQD-01-AR.mp3','FND-AQD-01','ar','audio','missing',1)");
academySave($db, 'question', ['id' => 'FND-AQD-01-Q01', 'type' => 'multiple_choice', 'prompt' => ['ar' => '<b>س</b>', 'en' => ''],
    'options' => [['id' => 'O01', 'text' => ['ar' => 'أ']], ['id' => 'O02', 'text' => ['ar' => 'ب']]], 'answer' => 'O01', 'eligibleFor' => ['lesson_quiz']], 0, 'user:9');
foreach ([$owner, $reviewer, $editor] as $u) {
    foreach (['overview', 'curriculum', 'lessons', 'review', 'exams', 'bank', 'center', 'drive', 'import', 'media'] as $tab) {
        $html = $render($u, ['tab' => $tab]);
        aca(str_contains($html, 'أكاديمية مدار الهدى') && !str_contains($html, 'Warning') && !str_contains($html, 'Notice:'), "{$u['role']} renders {$tab}");
    }
}
$html = $render($owner, ['tab' => 'overview']);
aca(str_contains($html, 'FND') && str_contains($html, '/ 80') && str_contains($html, 'name="academy_enabled" value="1" >'), 'overview shows planned counts and the switch, off');
aca(!str_contains($render($editor, ['tab' => 'overview']), 'academy_enabled') && !str_contains($render($owner, ['tab' => 'lessons']), 'academy_enabled'), 'only the owner has the switch, on the overview');
$html = $render($reviewer, ['tab' => 'review', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(!str_contains($html, 'تسجيل مراجعة') && !str_contains($html, 'النشر والحالة'), 'reviewer has no review or publication form');
$html = $render($owner, ['tab' => 'review', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(str_contains($html, 'النشر والحالة') && str_contains($html, 'value="academy_publish_preview"') && !str_contains($html, 'value="academy_publish"') && !str_contains($html, 'تسجيل مراجعة'), 'owner reaches publishing only through the preview');
$html = $render($editor, ['tab' => 'review', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(!str_contains($html, 'تسجيل مراجعة') && !str_contains($html, 'النشر والحالة'), 'editor sees neither form');
$html = $render($owner, ['tab' => 'lessons', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(str_contains($html, 'value="academy_item_save"') && str_contains($html, 'value="academy_archive_preview"') && !str_contains($html, 'academy_withdraw')
    && str_contains($html, 'الحالة الفنية والملاحظات'), 'lesson page: edit, archive, technical state; no withdraw');
$html = $render($editor, ['tab' => 'lessons', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(!str_contains($html, 'academy_item_save') && !str_contains($html, 'academy_archive'), 'editor cannot edit or archive');
// AI extraction fallback panel: manual mode on the lesson page.
$html = $render($editor, ['tab' => 'lessons', 'kind' => 'lesson', 'id' => 'FND-AQD-01', 'ai_part' => 'activity']);
aca(str_contains($html, 'قراءة بمساعدة الذكاء الاصطناعي') && str_contains($html, 'SOURCE_NOT_INDEXED') && !str_contains($html, 'academy_ai_run'), 'AI panel: no source is diagnosed; no provider run for an editor');
$aiLines = [['NORMAL_TEXT', 'FND-AQD-09-A01 • نشاط تجريبي / Sample activity'], ['NORMAL_TEXT', 'اكتب ملاحظة تجريبية. Write a sample note.']];
academySave($db, 'lesson', ['id' => 'FND-AQD-09', 'title' => ['ar' => 'درس', 'en' => 'Lesson'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'ف', 'en' => 'P']]],
    'internal' => ['activityRaw' => $aiLines]], 0, 'user:9');
$html = $render($editor, ['tab' => 'lessons', 'kind' => 'lesson', 'id' => 'FND-AQD-09', 'ai_part' => 'activity']);
aca(str_contains($html, 'value="academy_ai_preview"') && str_contains($html, '&lt;&lt;&lt;SOURCE') && str_contains($html, 'لا حاجة للذكاء الاصطناعي'), 'AI panel: source, prompt and the deterministic result');
$aiSrc = academyAiSource($db, 'FND-AQD-09', 'activity');
$_POST = ['lesson_id' => 'FND-AQD-09', 'part' => 'activity', 'from_drive' => '0', 'source_hash' => $aiSrc['sourceHash'],
    'output' => json_encode(['records' => [['kind' => 'activity', 'body' => ['id' => 'FND-AQD-09-A01', 'type' => 'written_reflection', 'gradingMode' => 'ungraded',
        'completionMode' => 'mark_complete', 'instructions' => ['ar' => 'اكتب ملاحظة تجريبية.', 'en' => 'Write a sample note.']]]]], JSON_UNESCAPED_UNICODE)];
$aiPreview = academyAdminAiPreview($db, $editor, false);
aca($aiPreview['result']['ok'] && isset($aiPreview['result']['token']) && academyItem($db, 'activity', 'FND-AQD-09-A01') === null, 'AI preview saves nothing');
$html = $render($editor, ['tab' => 'lessons', 'kind' => 'lesson', 'id' => 'FND-AQD-09'], $aiPreview);
aca(str_contains($html, 'value="academy_ai_commit"') && str_contains($html, 'جديد'), 'AI preview shows the diff and the save form');
$_POST += ['token' => $aiPreview['result']['token'], 'provenance' => json_encode($aiPreview['provenance'])];
acaRejects(fn () => academyAdminAiCommit($db, $editor), 'التأكيد');
$_POST['academy_confirm'] = 'yes';
aca(str_contains(academyAdminAiCommit($db, $editor), 'لم يُنشر شيء') && academyItem($db, 'activity', 'FND-AQD-09-A01')['status'] === 'draft', 'AI reading saved as a draft');
$_POST['source_hash'] = str_repeat('0', 64);
acaRejects(fn () => academyAdminAiCommit($db, $editor), 'SOURCE_MISMATCH');
$_POST = [];
$html = $render($owner, ['tab' => 'overview']);
aca(!str_contains($html, '>النشر<') && !str_contains($html, 'مراجعة') && str_contains($html, 'tab=exams'), 'no review tab; an exams tab');
$html = $render($owner, ['tab' => 'review']);
aca(str_contains($html, 'نشر الدروس المحددة') && str_contains($html, 'selected_lessons[]'), 'owner sees bulk selection');
$html = $render($owner, ['tab' => 'bank']);
aca(str_contains($html, 'FND-AQD-01') && !str_contains($html, '<b>س</b>'), 'bank lists coverage');
$html = $render($owner, ['tab' => 'review', 'kind' => 'question', 'id' => 'FND-AQD-01-Q01']);
aca(str_contains($html, '&lt;b&gt;') && !str_contains($html, '<b>س</b>'), 'record text is escaped');
$html = $render($owner, ['tab' => 'import'], $preview);
aca(str_contains($html, 'نتيجة المعاينة') && str_contains($html, 'name="token"') && str_contains($html, 'hidden'), 'import page carries the preview and token');
$html = $render($owner, ['tab' => 'media']);
aca(str_contains($html, 'FND-AQD-01-AR.mp3'), 'media lists missing slots');
$html = $render($owner, ['tab' => 'center']);
aca(str_contains($html, 'مركز المتابعة') && str_contains($html, 'غير موصول') && str_contains($html, 'لا مهام بعد') && !str_contains($html, 'private_key')
    && str_contains($html, 'لا أنها صحيحة أو مراجَعة'), 'monitoring centre renders the drive state, jobs and the honest disclaimer');
aca(!str_contains($html, '<form'), 'the monitoring centre is read-only');
$db->prepare("INSERT INTO academy_import_jobs(id, kind, scope, status, counts, actor, created_at, updated_at, error) VALUES ('job-20261207-000000-abcdef12','scan','{}','failed','{\"files\":3}','mcp-key:1',1,1,'<script>x</script>')")->execute();
$html = $render($owner, ['tab' => 'center']);
aca(str_contains($html, 'job-20261207-000000-abcdef12') && !str_contains($html, '<script>x'), 'jobs are listed and their errors escaped');
$html = $render($owner, ['tab' => 'bogus', 'kind' => '"><script>', 'id' => '"><script>']);
aca(!str_contains($html, '<script>'), 'unknown tab or ids never inject markup');

// Wiring in index.php.

// --- Drive import tab: permissions, actions through the same functions as MCP, Arabic states, errors, progress ---
foreach (ACADEMY_DRIVE_ACTIONS as $a) {
    aca(isset(ACTION_ROLES[$a]) && isset(AUDIT_ACTIONS[$a]) && !allowedAction(['id' => 9, 'role' => 'viewer'], $a, 'academy'), "{$a} is role-checked and audited");
}
aca(!allowedAction($editor, 'academy_media_select', 'academy') && !allowedAction($editor, 'academy_exam_import', 'academy') && allowedAction($editor, 'academy_drive_preview', 'academy'), 'editors preview; only owner/reviewer choose media and exams');
$docOf = static function (array $pairs): array {
    $body = [];
    foreach ($pairs as [$st, $t]) $body[] = ['paragraph' => ['elements' => [['textRun' => ['content' => $t . "\n"]]], 'paragraphStyle' => ['namedStyleType' => $st]]];
    return ['content' => ['tabs' => [['documentTab' => ['body' => ['content' => $body]]]]]];
};
$f = static fn (string $id, string $name, string $mime = ACADEMY_DRIVE_DOC_MIME): array => ['id' => $id, 'name' => $name, 'mimeType' => $mime, 'modifiedTime' => '2026-12-07T00:00:00Z', 'version' => '1'];
$tree = ['DRIVEROOT0001' => [$f('LESSONFOLDER1', 'FND-AQD-02 تعريف', ACADEMY_DRIVE_FOLDER_MIME), $f('STRAYFILE0001', 'notes.txt', 'text/plain')],
    'LESSONFOLDER1' => [$f('ARDOC00000001', '01 - Lesson AR'), $f('ENDOC00000001', '02 - Lesson EN')]];
$GLOBALS['academy_drive_client'] = new AcademyFakeDrive($tree, ['ARDOC00000001' => $docOf([['TITLE', 'عنوان'], ['NORMAL_TEXT', 'فقرة.']]), 'ENDOC00000001' => $docOf([['TITLE', 'Title'], ['NORMAL_TEXT', 'Paragraph.']])]);
$_POST = ['folder_id' => 'DRIVEROOT0001'];
$msg = academyAdminChange($db, $editor, 'academy_drive_scan');
aca(str_contains($msg, 'فحص') && str_contains($msg, 'اكتمل'), 'scan from the dashboard: ' . $msg);
$_POST = [];
aca(str_contains(academyAdminChange($db, $editor, 'academy_drive_rescan'), 'اكتمل'), 'rescan of the last folder');
aca(str_contains(academyAdminChange($db, $editor, 'academy_drive_reclassify'), 'أُعيد تصنيف'), 'reclassify');
$rows = academyDriveLessonRows($db);
aca($rows['total'] === 1 && $rows['rows'][0]['state'] === 'incomplete' && $rows['rows'][0]['parts']['quiz']['state'] === 'incomplete'
    && $rows['rows'][0]['parts']['article_ar']['state'] === 'new' && $rows['rows'][0]['parts']['script_ar']['state'] === 'not_required', 'lesson states ' . json_encode($rows['rows'][0]['parts']));
aca(academyDriveLessonRows($db, ['state' => 'ready'])['total'] === 0 && academyDriveLessonRows($db, ['level' => 'FND', 'part' => 'quiz', 'state' => 'incomplete'])['total'] === 1, 'filters');
$_POST = ['lessons' => 'FND-AQD-02', 'mode' => 'all'];
$msg = academyAdminChange($db, $editor, 'academy_drive_preview');
aca(str_contains($msg, 'معاينة') && str_contains($msg, 'لا يُحفظ'), 'preview from the dashboard: ' . $msg);
$prev = academyJobList($db, 1, 0, 'import')[0];
$prevItem = academyDriveImportItems($db, $prev['id'])[0];
aca((int) $prev['counts']['failed'] === 0 && json_decode($prevItem['detail'], true)['importable'] === false && academyItem($db, 'lesson', 'FND-AQD-02') === null, 'incomplete lesson is reported as not importable; nothing saved');
$_POST = ['lessons' => 'bad id'];
acaRejects(fn() => academyAdminChange($db, $editor, 'academy_drive_preview'), 'غير صالح');
$_POST = ['job_id' => $prev['id']];
acaRejects(fn() => academyAdminChange($db, $editor, 'academy_drive_commit'), 'التأكيد');
$_POST = ['job_id' => $prev['id'], 'academy_confirm' => 'yes', 'confirmation' => str_repeat('0', 64)];
acaRejects(fn() => academyAdminChange($db, $editor, 'academy_drive_commit'), 'دروس ناقصة');
$_POST['confirmation'] = academyDriveAgentToken($db, $prev['actor'], academyJobGet($db, $prev['id']));
acaRejects(fn() => academyAdminChange($db, $editor, 'academy_drive_commit'), 'دروس ناقصة');
aca(academyItem($db, 'lesson', 'FND-AQD-02') === null, 'even a valid token cannot save an incomplete lesson');
// Pause / resume / step.
$sj = academyDriveScanStart($db, 'DRIVEROOT0001', 'user:3');
$_POST = ['job_id' => $sj];
aca(str_contains(academyAdminChange($db, $editor, 'academy_job_pause'), 'مؤقتًا') && academyJobGet($db, $sj)['status'] === 'paused', 'pause');
aca(academyDriveScanStep($db, $GLOBALS['academy_drive_client'], $sj)['status'] === 'paused', 'a paused job does not move');
acaRejects(fn() => academyAdminChange($db, $editor, 'academy_job_pause'), 'ليست قيد التنفيذ');
aca(str_contains(academyAdminChange($db, $editor, 'academy_job_resume'), 'اكتمل'), 'resume runs it');
$p = academyJobProgress(academyJobGet($db, $sj));
aca($p['percent'] === 100 && $p['done'] === $p['total'] && $p['unit'] === 'مجلد', 'progress ' . json_encode($p));
$_POST = ['job_id' => 'job-1'];
acaRejects(fn() => academyAdminChange($db, $editor, 'academy_job_step'), 'غير موجودة');
$_POST = [];
$db->exec("INSERT INTO academy_drive_files(file_id, root_id, first_seen, last_seen, name, path, mime, modified_time, lesson_id, part, state, extract_error)
    VALUES ('REVIEWDOC001', 'DRIVEROOT0001', 1, 1, 'FND-AQD-02 - 10 - Review', 'x/FND-AQD-02 - 10 - Review', 'application/vnd.google-apps.document', '2026-12-08T00:00:00Z', 'FND-AQD-02', 'review', 'new', 'line not placed: x')");
$noteRows = array_values(array_filter(academyErrorReport($db, ['category' => 'extraction'])['rows'], static fn (array $r): bool => $r['file'] === 'FND-AQD-02 - 10 - Review'));
aca(count($noteRows) === 1 && $noteRows[0]['severity'] === 'warning' && str_contains($noteRows[0]['action'], 'does not block'), 'a lesson-card note is a warning, not an error');
$db->exec("DELETE FROM academy_drive_files WHERE file_id = 'REVIEWDOC001'");
$err = academyErrorReport($db);
aca($err['counts']['classification'] >= 1 && in_array('notes.txt', array_column($err['rows'], 'file'), true), 'stray file in the error report');
$cards = academyDriveStatCards($db);
aca($cards['planned'][1] === 360 && $cards['discovered'][1] === 1 && $cards['published'][1] === 0, 'stat cards ' . json_encode(array_map(fn($c) => $c[1], $cards)));
$html = $render($owner, ['tab' => 'drive', 'job' => $prev['id']]);
foreach (['الاستيراد من Google Drive', 'ناقص', 'مكتشف حديثًا', 'غير مطلوب', 'المخطط', '<progress', 'academy_errors=csv', 'تفاصيل', 'لا يُنشر شيء', 'غير مصنف'] as $needle) {
    aca(str_contains($html, $needle), "drive tab shows {$needle}");
}
aca(!str_contains($html, 'academy_publish') && !str_contains($html, 'private_key'), 'no publish control or secret on the drive tab');
$html = $render($editor, ['tab' => 'drive', 'state' => 'incomplete', 'category' => 'classification']);
aca(str_contains($html, 'FND-AQD-02') && str_contains($html, 'notes.txt'), 'filtered views');
$csv = academyErrorReportCsv($db, ['category' => 'classification']);
aca(str_contains($csv, 'notes.txt'), 'CSV download content');
unset($GLOBALS['academy_drive_client']);
$index = file_get_contents(__DIR__ . '/../admin/index.php');
aca(str_contains($index, "'academy' => 'الأكاديمية'") && str_contains($index, "academy-admin-view.php") && str_contains($index, "Invalid academy action"), 'index.php wires the section and guards its actions');
aca(!str_contains(file_get_contents(__DIR__ . '/../admin/academy-admin.php'), 'agent'), 'dashboard code does not touch MCP');

echo "Academy admin tests passed\n";
