<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/accadm-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-admin.php';

/* M4-01 admin surface: permissions, the draft -> preview -> confirm -> publish -> withdraw flow through the page handlers, and rendering. */
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function acm(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acmRejects(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { acm(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/accadm-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->prepare('INSERT INTO library VALUES (1, ?, 1, NULL)')->execute([json_encode(['app' => ['features' => ['academy' => false]]])]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner', 'name' => 'o'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'name' => 'r'];
$editor = ['id' => 3, 'role' => 'editor', 'name' => 'e'];

// Every curriculum action is registered, labelled and owner-only (index.php keeps academy_ actions on the academy page).
foreach (ACADEMY_CURRICULUM_ACTIONS as $action) {
    acm(isset(ACTION_ROLES[$action]) && ACTION_ROLES[$action] === ['owner'], "{$action} is owner only");
    acm(allowedAction($owner, $action, 'academy') && !allowedAction($reviewer, $action, 'academy') && !allowedAction($editor, $action, 'academy'), "{$action} permission");
}
$labels = file_get_contents(__DIR__ . '/../admin/governance.php');
foreach (ACADEMY_CURRICULUM_ACTIONS as $action) acm(str_contains($labels, "'{$action}' =>"), "{$action} has an audit label");
// M1 mode lets only registered actions through; ACTION_ROLES registration (checked above) is what admits them.
$index = file_get_contents(__DIR__ . '/../admin/index.php');
acm(str_contains($index, "'academy_curriculum_preview'") && str_contains($index, 'academyAdminCurriculumPreview'), 'index.php routes the preview step');

$save = static fn (string $kind, array $body) => academySave($db, $kind, $body, 0, 'user:9');
$lesson = static fn (string $id, string $level, string $track): array => ['id' => $id, 'level' => $level, 'track' => $track,
    'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص', 'en' => 'Text']]]];
foreach (['FND-AQD-01', 'FND-AQD-02'] as $id) {
    $save('lesson', $lesson($id, 'FND', 'AQD'));
    academyPublish($db, $owner, 'lesson', $id, 1);
}
foreach (['FND-AQD-101', 'FND-AQD-102'] as $id) $save('lesson', $lesson($id, 'FND', 'AQD'));
$legacy = academyCurriculumLegacyFingerprint($db);

$render = function (array $u, array $get, ?array $preview = null) use ($db): string {
    $_GET = $get;
    $active = true;
    $user = $u;
    $academyPreview = $preview;
    ob_start();
    require __DIR__ . '/../admin/academy-admin-view.php';
    return (string) ob_get_clean();
};

// The page without a draft offers to open one; non-owners never see the editing controls.
$html = $render($owner, ['tab' => 'curriculum']);
acm(str_contains($html, 'academy_curriculum_draft') && str_contains($html, 'نسخ المنهج') && !str_contains($html, 'Warning'), 'owner sees the draft button');
$html = $render($editor, ['tab' => 'curriculum']);
acm(!str_contains($html, 'academy_curriculum_draft') && str_contains($html, 'FND-AQD-01'), 'an editor sees the panel read only and the unchanged tree');

// Draft -> unit.
$_POST = [];
acm(str_contains(academyAdminChange($db, $owner, 'academy_curriculum_draft'), 'مسودة المنهج'), 'draft opened');
$draft = academyCurriculumDraft($db);
$_POST = ['version' => (string) $draft['version'], 'base_revision' => (string) $draft['revision'], 'unit_key' => 'bonus-unit', 'level' => 'FND', 'track' => 'AQD',
    'title_ar' => 'وحدة إضافية', 'title_en' => 'Bonus unit', 'after' => 'FND-AQD-02', 'requires' => '', 'lessons' => "FND-AQD-101\nFND-AQD-102"];
acmRejects(fn () => academyAdminChange($db, $reviewer, 'academy_curriculum_unit_save'), 'role');
acm(str_contains(academyAdminChange($db, $owner, 'academy_curriculum_unit_save'), 'لم يُنشر'), 'unit saved as draft');
acmRejects(fn () => academyAdminChange($db, $owner, 'academy_curriculum_unit_save'), 'changed while you were editing');
$draft = academyCurriculumDraft($db);
acm(academyCurriculumLegacyFingerprint($db) === $legacy, 'drafting changed nothing live');

// Preview shows the facts and the single-use confirmation; publishing without it is refused.
$_POST = ['version' => (string) $draft['version'], 'preview_action' => 'publish'];
$preview = academyAdminCurriculumPreview($db, $owner);
acm($preview['curriculum']['simulation']['ok'] && $preview['curriculum']['confirmation'] !== null, 'preview ok');
$html = $render($owner, ['tab' => 'curriculum'], $preview);
acm(str_contains($html, 'معاينة النشر') && str_contains($html, 'academy_curriculum_publish') && str_contains($html, $preview['curriculum']['confirmation']['token']) && str_contains($html, 'bonus-unit'), 'preview page shows the diff and the confirm form');
$_POST = ['version' => (string) $draft['version'], 'token' => $preview['curriculum']['confirmation']['token']];
acmRejects(fn () => academyAdminChange($db, $owner, 'academy_curriculum_publish'), 'علامة التأكيد');
$_POST['academy_confirm'] = 'yes';
$_POST['token'] = str_repeat('1', 48);
acmRejects(fn () => academyAdminChange($db, $owner, 'academy_curriculum_publish'), 'غير معروفة');
acm(academyCurriculumPublished($db) === null, 'nothing published without a valid confirmation');
$_POST['token'] = $preview['curriculum']['confirmation']['token'];
acm(str_contains(academyAdminChange($db, $owner, 'academy_curriculum_publish'), 'لم يتغيرا'), 'published after confirmation');
acm(academyCurriculumLegacyFingerprint($db) === $legacy, 'publishing changed nothing an installed app reads');
$html = $render($owner, ['tab' => 'curriculum']);
acm(str_contains($html, 'معاينة سحب النسخة المنشورة'), 'a published version offers withdrawal preview');

// Withdraw through the page handlers.
$_POST = ['version' => (string) academyCurriculumPublished($db)['version'], 'preview_action' => 'withdraw'];
$preview = academyAdminCurriculumPreview($db, $owner);
$html = $render($owner, ['tab' => 'curriculum'], $preview);
acm(str_contains($html, 'معاينة السحب') && str_contains($html, 'academy_curriculum_withdraw'), 'withdraw preview page');
$_POST = ['version' => '1', 'token' => $preview['curriculum']['confirmation']['token'], 'academy_confirm' => 'yes'];
acm(str_contains(academyAdminChange($db, $owner, 'academy_curriculum_withdraw'), 'سُحبت'), 'withdrawn');
acm(academyCurriculumPublished($db) === null && academyCurriculumLegacyFingerprint($db) === $legacy, 'withdrawal left every legacy fact alone');

// Cancel leaves no trace.
$_POST = [];
academyAdminChange($db, $owner, 'academy_curriculum_draft');
$_POST = ['version' => (string) academyCurriculumDraft($db)['version'], 'preview_action' => 'publish'];
$preview = academyAdminCurriculumPreview($db, $owner);
$_POST = ['token' => $preview['curriculum']['confirmation']['token']];
acm(str_contains(academyAdminChange($db, $owner, 'academy_curriculum_cancel'), 'أُلغيت'), 'cancel');
$_POST = ['version' => (string) academyCurriculumDraft($db)['version'], 'token' => $preview['curriculum']['confirmation']['token'], 'academy_confirm' => 'yes'];
acmRejects(fn () => academyAdminChange($db, $owner, 'academy_curriculum_publish'), 'أُلغيت');
echo "academy curriculum admin: all checks passed\n";
