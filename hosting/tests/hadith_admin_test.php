<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/hadith-admin.php';

// The dashboard's own helpers live in index.php, which cannot be included.
if (!function_exists('e')) {
    function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('controls')) {
    function controls(string $action, ?int $revision = null): void
    {
        echo '<input type="hidden" name="csrf" value="x"><input type="hidden" name="action" value="' . e($action) . '">';
    }
}
const MADAR_ADMIN = true;
// Any PHP warning or notice in a rendered page is a failure.
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

$db = hdb();
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'username' => 'rev'];
$editor = ['id' => 3, 'role' => 'editor', 'username' => 'ed'];

/** Runs one dashboard action as [$user] with the given POST fields. */
function hact(PDO $db, array $user, string $action, array $post): string
{
    $_POST = $post + ['action' => $action];
    return hadithAdminChange($db, $user, $action);
}

// --- Roles ---------------------------------------------------------------------
foreach (['hadith_save', 'hadith_submit', 'hadith_import_preview', 'hadith_import_commit', 'hadith_bulk_submit'] as $action) {
    foreach ([$owner, $reviewer, $editor] as $who) hcheck(allowedAction($who, $action, 'hadith_editor'), $who['role'] . ' may ' . $action);
}
foreach (['hadith_approve', 'hadith_reject', 'hadith_publish', 'hadith_archive', 'hadith_rollback', 'hadith_source_save', 'hadith_package_build',
    'hadith_bulk_approve', 'hadith_bulk_publish'] as $action) {
    hcheck(allowedAction($owner, $action, 'hadith_editor') && allowedAction($reviewer, $action, 'hadith_editor'), 'reviewers may ' . $action);
    hcheck(!allowedAction($editor, $action, 'hadith_editor'), 'editors may not ' . $action);
}
hcheck(canSee($editor, 'hadith_editor'), 'every role sees the section');

// --- Actions -------------------------------------------------------------------
hact($db, $owner, 'hadith_source_save', ['record' => hadithJson(hsource()), 'revision' => '0']);
hact($db, $editor, 'hadith_save', ['kind' => 'topic', 'record' => hadithJson(['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => '']]), 'revision' => '0']);
hact($db, $editor, 'hadith_save', ['kind' => 'book', 'record' => hadithJson(hbook()), 'revision' => '0']);
hact($db, $editor, 'hadith_save', ['kind' => 'chapter', 'record' => hadithJson(['id' => 'test-book-ch1', 'bookId' => 'test-book', 'title' => ['ar' => 'باب', 'en' => '']]), 'revision' => '0']);
hact($db, $editor, 'hadith_save', ['kind' => 'hadith', 'record' => hadithJson(hhadith()), 'revision' => '0']);
hreject(fn () => hact($db, $editor, 'hadith_save', ['kind' => 'source', 'record' => hadithJson(hsource('y')), 'revision' => '0']), 'sources tab');
hreject(fn () => hact($db, $editor, 'hadith_save', ['kind' => 'hadith', 'record' => '{not json', 'revision' => '0']), 'JSON');
hreject(fn () => hact($db, $editor, 'hadith_save', ['kind' => 'hadith', 'record' => '[1,2]', 'revision' => '0']), 'object');
hreject(fn () => hact($db, $editor, 'hadith_save', ['kind' => 'nonsense', 'record' => '{}', 'revision' => '0']), 'Unknown kind');
hreject(fn () => hact($db, $editor, 'hadith_approve', ['kind' => 'hadith', 'id' => 'mh:test-1', 'revision' => '1']), 'role');
hreject(fn () => hact($db, $editor, 'hadith_source_save', ['record' => hadithJson(hsource('z')), 'revision' => '0']), 'role') ;

hact($db, $editor, 'hadith_submit', ['kind' => 'hadith', 'id' => 'mh:test-1', 'revision' => '1']);
hact($db, $reviewer, 'hadith_approve', ['kind' => 'hadith', 'id' => 'mh:test-1', 'revision' => '1']);
hreject(fn () => hact($db, $reviewer, 'hadith_publish', ['kind' => 'hadith', 'id' => 'mh:test-1', 'revision' => '1']), 'أكّد');
// Dependencies publish through bulk steps, each checked on its own.
foreach (['topic' => 'topic-1', 'book' => 'test-book', 'chapter' => 'test-book-ch1'] as $kind => $id) {
    foreach (['submit', 'approve', 'publish'] as $step) {
        hact($db, $reviewer, 'hadith_' . $step, ['kind' => $kind, 'id' => $id, 'revision' => '1', 'hadith_confirm' => 'yes']);
    }
}
$notice = hact($db, $reviewer, 'hadith_publish', ['kind' => 'hadith', 'id' => 'mh:test-1', 'revision' => '1', 'hadith_confirm' => 'yes']);
hcheck(str_contains($notice, 'تم النشر'), 'published');
hact($db, $editor, 'hadith_save', ['kind' => 'hadith', 'record' => hadithJson(hhadith('mh:test-2', ['entries' => [['bookId' => 'test-book', 'number' => '2', 'order' => 2, 'edition' => '']]])), 'revision' => '0']);
$_POST = ['items' => ['hadith|mh:test-2|1', 'hadith|mh:missing|1'], 'note' => ''];
$notice = hadithAdminChange($db, $editor, 'hadith_bulk_submit');
hcheck(str_contains($notice, 'تمت المعالجة: 1') && str_contains($notice, 'mh:missing'), 'bulk reports what was skipped');
$_POST = ['items' => ['hadith|mh:test-2|1', 'not-a-selection']];
hreject(fn () => hadithAdminChange($db, $reviewer, 'hadith_bulk_approve'), 'selection');
hact($db, $reviewer, 'hadith_bulk_approve', ['items' => ['hadith|mh:test-2|1']]);
hreject(fn () => hact($db, $reviewer, 'hadith_bulk_publish', ['items' => ['hadith|mh:test-2|1']]), 'أكّد');
hact($db, $reviewer, 'hadith_bulk_publish', ['items' => ['hadith|mh:test-2|1'], 'hadith_confirm' => 'yes']);
hreject(fn () => hact($db, $reviewer, 'hadith_package_build', []), 'أكّد');
$notice = hact($db, $reviewer, 'hadith_package_build', ['hadith_confirm' => 'yes']);
hcheck(str_contains($notice, 'بُنيت 1'), 'package built: ' . $notice);

// --- Import through the dashboard ---------------------------------------------
$_FILES = [];
$_POST = ['action' => 'hadith_import_preview', 'import_format' => 'csv', 'import_payload' => "stableId,bookId,number,order,title_ar,text_ar,textSource,sourceVersion\nmh:csv-9,test-book,9,9,عنوان,نص تاسع,test-source,1.0.0"];
$preview = hadithAdminImportPreview($db, $editor);
hcheck($preview['saved'] === false && $preview['summary']['created'] === 1 && is_string($preview['confirmation']), 'preview');
hcheck(hadithItem($db, 'hadith', 'mh:csv-9') === null, 'a preview saves nothing');
$_POST = ['action' => 'hadith_import_commit', 'confirmation' => $preview['confirmation'], 'import_payload' => hadithJson($preview['payload'])];
hcheck(str_contains(hadithAdminCommit($db, $editor), 'مسودة'), 'commit');
hcheck(hadithItem($db, 'hadith', 'mh:csv-9')['status'] === 'draft', 'imports arrive as drafts');
$_POST = ['action' => 'hadith_import_commit', 'confirmation' => str_repeat('0', 64), 'import_payload' => hadithJson($preview['payload'])];
hreject(fn () => hadithAdminCommit($db, $editor), 'stale');

// --- Every tab renders without a PHP warning ----------------------------------
function hrender(PDO $db, array $user, string $tab, array $get = [], ?array $import = null): string
{
    $_GET = ['section' => 'hadith_editor', 'tab' => $tab] + $get;
    $_POST = [];
    $_SESSION = ['csrf' => 'x'];
    $active = true;
    $error = null;
    $hadithImportPreview = $import;
    ob_start();
    try {
        require __DIR__ . '/../admin/hadith-admin-view.php';
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
}
foreach ([$owner, $reviewer, $editor] as $who) {
    foreach (['dashboard', 'books', 'hadiths', 'sources', 'import', 'packages'] as $tab) {
        $html = hrender($db, $who, $tab);
        hcheck(str_contains($html, 'موسوعة الحديث النبوي'), $who['role'] . ' ' . $tab . ' renders');
    }
}
$html = hrender($db, $reviewer, 'dashboard');
hcheck(str_contains($html, 'كتاب اختبار') && str_contains($html, '/ 2'), 'dashboard shows coverage against the expected count');
hact($db, $editor, 'hadith_save', ['kind' => 'hadith', 'record' => hadithJson(hhadith('mh:test-1', ['editorNote' => ['ar' => 'ملاحظة', 'en' => '']])), 'revision' => '1']);
$html = hrender($db, $reviewer, 'hadiths', ['id' => 'mh:test-1']);
hcheck(str_contains($html, 'name="record"') && str_contains($html, 'شرح اختبار') && str_contains($html, 'استعادة ونشر'), 'record editor, preview and history');
hcheck(str_contains(hrender($db, $editor, 'hadiths', ['id' => 'mh:test-1']), 'استعادة ونشر') === false, 'editors do not see rollback');
hcheck(str_contains(hrender($db, $reviewer, 'books', ['id' => 'test-book']), 'الأبواب'), 'book with chapters');
hcheck(str_contains(hrender($db, $reviewer, 'sources', ['id' => 'test-source']), 'redistribution'), 'source editor');
hcheck(!str_contains(hrender($db, $editor, 'sources'), 'name="record"'), 'editors cannot edit licences');
hcheck(str_contains(hrender($db, $reviewer, 'import', [], $preview), 'حفظ كمسودات'), 'import result with commit');
hcheck(str_contains(hrender($db, $reviewer, 'packages'), 'test-book v1.0.0'), 'packages');
$html = hrender($db, $reviewer, 'hadiths', ['id' => 'mh:test-1', 'status' => 'published', 'q' => "x'<script>"]);
hcheck(!str_contains($html, '<script>'), 'filters are escaped');

echo "Hadith dashboard checks passed\n";
