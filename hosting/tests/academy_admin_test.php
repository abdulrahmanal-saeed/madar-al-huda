<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-admin.php';

/* Academy dashboard: actions, permissions and page rendering. Synthetic placeholder text only. */
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function aca(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acaRejects(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { aca(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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
aca(allowedAction($reviewer, 'academy_review', 'academy') && !allowedAction($editor, 'academy_review', 'academy'), 'reviewers review, editors do not');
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
$review = function (array $u, string $role) use ($db, $item): string {
    $_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'revision' => (string) $item()['revision'], 'hash' => $item()['content_hash'], 'role' => $role,
        'verdict' => 'approve', 'reviewer_name' => 'Named Reviewer', 'qualification' => 'Qualification', 'note' => ''];
    return academyAdminChange($db, $u, 'academy_review');
};
acaRejects(fn() => $review($editor, 'sources'), 'role');
foreach (['sources', 'rights', 'scholarly'] as $role) $review($reviewer, $role);
$notice = $review($reviewer, 'language');
aca(str_contains($notice, 'معتمد') && $item()['status'] === 'approved', 'fully reviewed lesson is approved');
$_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'revision' => '1', 'hash' => 'stale', 'role' => 'sources', 'verdict' => 'approve', 'reviewer_name' => 'Named Reviewer'];
acaRejects(fn() => academyAdminChange($db, $reviewer, 'academy_review'), 'changed');
$_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'revision' => '1'];
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_publish'), 'أكّد');
$_POST['academy_confirm'] = 'yes';
acaRejects(fn() => academyAdminChange($db, $reviewer, 'academy_publish'), 'role');
aca(str_contains(academyAdminChange($db, $owner, 'academy_publish'), 'نُشرت') && $item()['published_revision'] == 1, 'owner publishes with confirmation');
$_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => 'سبب'];
acaRejects(fn() => academyAdminChange($db, $owner, 'academy_withdraw'), 'أكّد');
$_POST['academy_confirm'] = 'yes';
aca(str_contains(academyAdminChange($db, $owner, 'academy_withdraw'), 'سُحب') && $item()['status'] === 'withdrawn', 'owner withdraws with reason and confirmation');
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
    foreach (['overview', 'curriculum', 'review', 'bank', 'center', 'import', 'media'] as $tab) {
        $html = $render($u, ['tab' => $tab]);
        aca(str_contains($html, 'أكاديمية مدار الهدى') && !str_contains($html, 'Warning') && !str_contains($html, 'Notice:'), "{$u['role']} renders {$tab}");
    }
}
$html = $render($owner, ['tab' => 'overview']);
aca(str_contains($html, 'FND') && str_contains($html, '/ 80') && str_contains($html, 'مُطفأ'), 'overview shows planned counts and the switch');
$html = $render($reviewer, ['tab' => 'review', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(str_contains($html, 'تسجيل مراجعة') && !str_contains($html, 'النشر والسحب'), 'reviewer sees the review form but not publish');
$html = $render($owner, ['tab' => 'review', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(str_contains($html, 'النشر والسحب') && str_contains($html, 'name="action" value="academy_publish"') === false, 'owner sees publish area; not approved, so no publish form');
$html = $render($editor, ['tab' => 'review', 'kind' => 'lesson', 'id' => 'FND-AQD-01']);
aca(!str_contains($html, 'تسجيل مراجعة') && !str_contains($html, 'النشر والسحب'), 'editor sees neither form');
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
$index = file_get_contents(__DIR__ . '/../admin/index.php');
aca(str_contains($index, "'academy' => 'الأكاديمية'") && str_contains($index, "academy-admin-view.php") && str_contains($index, "Invalid academy action"), 'index.php wires the section and guards its actions');
aca(!str_contains(file_get_contents(__DIR__ . '/../admin/academy-admin.php'), 'agent'), 'dashboard code does not touch MCP');

echo "Academy admin tests passed\n";
