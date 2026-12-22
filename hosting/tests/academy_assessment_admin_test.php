<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acasadm-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-admin.php';

/* M4-02 admin surface: owner-only actions, the draft -> preview -> confirm -> publish flow through the page handlers, rendering. */
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function asm(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function asmRejects(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { asm(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/acasadm-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->prepare('INSERT INTO library VALUES (1, ?, 1, NULL)')->execute([json_encode(['app' => ['features' => ['academy' => false]]])]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner', 'name' => 'o'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'name' => 'r'];
$editor = ['id' => 3, 'role' => 'editor', 'name' => 'e'];

foreach (array_merge(ACADEMY_ASSESSMENT_ACTIONS, ACADEMY_ASSESSMENT_PREVIEW_ACTIONS) as $action) {
    asm(isset(ACTION_ROLES[$action]) && ACTION_ROLES[$action] === ['owner'], "{$action} is owner only");
    asm(allowedAction($owner, $action, 'academy') && !allowedAction($reviewer, $action, 'academy') && !allowedAction($editor, $action, 'academy'), "{$action} permission");
}
$governance = (string) file_get_contents(__DIR__ . '/../admin/governance.php');
foreach (array_merge(ACADEMY_ASSESSMENT_ACTIONS, ACADEMY_ASSESSMENT_PREVIEW_ACTIONS) as $action) asm(str_contains($governance, "'{$action}' =>"), "{$action} has an audit label");
$index = (string) file_get_contents(__DIR__ . '/../admin/index.php');
asm(str_contains($index, 'ACADEMY_ASSESSMENT_PREVIEW_ACTIONS') && str_contains($index, 'academyAdminAssessmentPreview'), 'index.php routes the preview step');

$save = static fn (string $kind, array $body, int $expected = 0) => academySave($db, $kind, $body, $expected, 'user:9');
$opts = [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]];
$save('lesson', ['id' => 'FND-AQD-01', 'level' => 'FND', 'track' => 'AQD', 'title' => ['ar' => 'درس', 'en' => 'L'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'ن', 'en' => 'T']]]]);
academyPublish($db, $owner, 'lesson', 'FND-AQD-01', 1);
foreach ([1, 2, 3] as $n) {
    $id = "FND-AQD-01-Q0{$n}";
    $save('question', ['id' => $id, 'type' => 'multiple_choice', 'prompt' => ['ar' => "س{$n}", 'en' => "Q{$n}"], 'options' => $opts, 'answer' => 'O02', 'eligibleFor' => ['lesson_quiz']]);
    academyPublish($db, $owner, 'question', $id, 1);
}
$save('quiz', ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q02', 'FND-AQD-01-Q03'], 'questionCount' => 3, 'passMark' => 2]);
academyPublish($db, $owner, 'quiz', 'FND-AQD-01-QUIZ', 1);
$legacy = academyHash(academyPublishedBody($db, 'quiz', 'FND-AQD-01-QUIZ'));

$render = function (array $u, array $get, ?array $preview = null) use ($db): string {
    $_GET = $get;
    $active = true;
    $user = $u;
    $isOwner = $u['role'] === 'owner';
    $academyPreview = $preview;
    ob_start();
    require __DIR__ . '/../admin/academy-admin-view.php';
    return (string) ob_get_clean();
};
foreach ([$owner, $reviewer, $editor] as $u) {
    $html = $render($u, ['tab' => 'exams']);
    asm(str_contains($html, 'إعدادات الاختبارات') && str_contains($html, 'قالب الشهادة') && !str_contains($html, 'Warning') && !str_contains($html, 'Notice:'), "{$u['role']} renders the exams tab");
    asm(($u['role'] === 'owner') === str_contains($html, 'academy_assessment_passmark'), "only the owner sees the editing controls ({$u['role']})");
}

// ---- Pass mark through the handlers.
$_POST = ['kind' => 'quiz', 'id' => 'fnd-aqd-01-quiz', 'base_revision' => '1', 'pass_mark' => '3'];
asmRejects(fn () => academyAdminChange($db, $reviewer, 'academy_assessment_passmark'), 'role');
asm(str_contains(academyAdminChange($db, $owner, 'academy_assessment_passmark'), 'لم يتغير شيء عند المتعلمين'), 'drafted');
asm(academyHash(academyPublishedBody($db, 'quiz', 'FND-AQD-01-QUIZ')) === $legacy, 'a draft changes nothing live');
$_POST = ['kind' => 'quiz', 'id' => 'FND-AQD-01-QUIZ', 'base_revision' => '2', 'pass_mark' => '9'];
asmRejects(fn () => academyAdminChange($db, $owner, 'academy_assessment_passmark'), 'between 1 and 3');
$_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01-QUIZ', 'base_revision' => '2', 'pass_mark' => '3'];
asmRejects(fn () => academyAdminChange($db, $owner, 'academy_assessment_passmark'), 'اختر اختبارًا');
$_POST = ['kind' => 'quiz', 'id' => 'FND-AQD-01-QUIZ'];
$preview = academyAdminAssessmentPreview($db, $owner, 'academy_assessment_preview');
asm($preview['assessment']['simulation']['ok'] && $preview['assessment']['confirmation'] !== null, 'preview ok');
$html = $render($owner, ['tab' => 'exams'], $preview);
asm(str_contains($html, 'معاينة نشر') && str_contains($html, 'academy_assessment_publish') && str_contains($html, $preview['assessment']['confirmation']['token']) && !str_contains($html, 'O02'), 'preview page: confirm form, no answers');
$_POST = ['kind' => 'quiz', 'id' => 'FND-AQD-01-QUIZ', 'token' => $preview['assessment']['confirmation']['token']];
asmRejects(fn () => academyAdminChange($db, $owner, 'academy_assessment_publish'), 'علامة التأكيد');
$_POST['academy_confirm'] = 'yes';
$_POST['token'] = str_repeat('2', 48);
asmRejects(fn () => academyAdminChange($db, $owner, 'academy_assessment_publish'), 'غير معروفة');
$_POST['token'] = $preview['assessment']['confirmation']['token'];
asm(str_contains(academyAdminChange($db, $owner, 'academy_assessment_publish'), 'لا تُعاد'), 'published after confirmation');
asm(academyPublishedBody($db, 'quiz', 'FND-AQD-01-QUIZ')['passMark'] === 3, 'live pass mark changed only now');
// Rollback draft through the handlers.
$_POST = ['kind' => 'quiz', 'id' => 'FND-AQD-01-QUIZ', 'base_revision' => '2', 'to_revision' => '1'];
asm(str_contains(academyAdminChange($db, $owner, 'academy_assessment_rollback'), 'المراجعة 1'), 'rollback drafted');
asm(academyPublishedBody($db, 'quiz', 'FND-AQD-01-QUIZ')['passMark'] === 3, 'still the new mark until confirmed');
// Cancel.
$_POST = ['kind' => 'quiz', 'id' => 'FND-AQD-01-QUIZ'];
$preview = academyAdminAssessmentPreview($db, $owner, 'academy_assessment_preview');
$_POST = ['token' => $preview['assessment']['confirmation']['token']];
asm(str_contains(academyAdminChange($db, $owner, 'academy_preview_cancel'), 'أُلغيت'), 'cancel');
$_POST = ['kind' => 'quiz', 'id' => 'FND-AQD-01-QUIZ', 'academy_confirm' => 'yes', 'token' => $preview['assessment']['confirmation']['token']];
asmRejects(fn () => academyAdminChange($db, $owner, 'academy_assessment_publish'), 'أُلغيت');
asm(academyPublishedBody($db, 'quiz', 'FND-AQD-01-QUIZ')['passMark'] === 3, 'cancel changed nothing');

// ---- Certificate template through the handlers.
$_POST = [];
asm(str_contains(academyAdminChange($db, $owner, 'academy_certificate_draft'), 'مسودة قالب الشهادة'), 'draft');
$draft = academyCertificateByStatus($db, 'draft');
$_POST = ['version' => (string) $draft['version'], 'base_revision' => (string) $draft['revision'], 'title_ar' => 'شهادة <script>', 'title_en' => 'Certificate', 'line_ar' => '', 'line_en' => ''];
asmRejects(fn () => academyAdminChange($db, $owner, 'academy_certificate_save'), 'markup, links or control');
$_POST = ['version' => (string) $draft['version'], 'base_revision' => (string) $draft['revision'], 'title_ar' => 'شهادة الإتمام', 'title_en' => 'Completion', 'line_ar' => 'أتم {scope}', 'line_en' => 'Completed {scope}',
    'name' => 'فلان', 'disclaimer' => 'لا شيء', 'criteria' => 'x'];
asm(str_contains(academyAdminChange($db, $owner, 'academy_certificate_save'), 'لم يُنشر'), 'saved');
$body = academyCertificateBody(academyCertificateByStatus($db, 'draft'));
asm(!str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), 'فلان') && academyCertificateErrors($body) === [], 'extra posted fields (name, disclaimer, criteria) were ignored');
$_POST = ['version' => (string) $draft['version'], 'preview_action' => 'publish'];
$preview = academyAdminAssessmentPreview($db, $owner, 'academy_certificate_preview');
$html = $render($owner, ['tab' => 'exams'], $preview);
asm(str_contains($html, 'شهادة الإتمام') && str_contains($html, 'academy_certificate_publish') && str_contains($html, 'لا يقرؤه') || str_contains($html, 'لا يقرأ أي إصدار'), 'certificate preview page');
$_POST = ['version' => (string) $draft['version'], 'token' => $preview['certificate']['confirmation']['token'], 'academy_confirm' => 'yes'];
asm(str_contains(academyAdminChange($db, $owner, 'academy_certificate_publish'), 'التنبيه القانوني ثابت'), 'published');
$_POST = ['version' => (string) $draft['version'], 'preview_action' => 'withdraw'];
$preview = academyAdminAssessmentPreview($db, $owner, 'academy_certificate_preview');
$_POST = ['version' => (string) $draft['version'], 'token' => $preview['certificate']['confirmation']['token'], 'academy_confirm' => 'yes'];
asm(str_contains(academyAdminChange($db, $owner, 'academy_certificate_withdraw'), 'سُحب') && academyCertificateLiveProjection($db) === null, 'withdrawn');
asm(academyHash(academyPublishedBody($db, 'quiz', 'FND-AQD-01-QUIZ')) !== $legacy, 'sanity: the quiz kept its own (new) live mark through all this');
echo "academy assessment admin: all checks passed\n";
