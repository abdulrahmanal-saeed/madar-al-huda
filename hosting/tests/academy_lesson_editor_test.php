<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/aced-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-admin.php';

/* Visual lesson editor: merge that keeps unknown fields, base revisions and conflicts, validation, new ids, restore,
   preview, permissions and rendering. Synthetic placeholder text only. */
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function ok(bool $c, string $m): void { if (!$c) throw new RuntimeException('FAILED: ' . $m); }
function rejects(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { ok(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/aced-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->prepare('INSERT INTO library VALUES (1, ?, 1, NULL)')->execute([json_encode(['app' => ['features' => ['academy' => false]]])]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner', 'name' => 'o'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'name' => 'r'];
$editor = ['id' => 3, 'role' => 'editor', 'name' => 'e'];
$L = 'FND-AQD-03';

// Synthetic lesson with fields the editor does not show (they must survive every save).
academySave($db, 'lesson', ['id' => $L, 'title' => ['ar' => 'عنوان تجريبي', 'en' => 'Sample title'], 'customField' => ['keep' => 1],
    'blocks' => [['type' => 'heading', 'level' => 2, 'text' => ['ar' => 'رأس', 'en' => 'Head'], 'anchor' => 'x1'], ['type' => 'paragraph', 'text' => ['ar' => 'فقرة', 'en' => 'Para']],
        ['type' => 'figure', 'src' => 'fig-1']],
    'evidence' => ['entries' => [['id' => $L . '-E01', 'parts' => [['label' => 'تسمية', 'text' => ['سطر']]], 'ref' => 'r1']], 'register' => [['id' => 'reg']], 'studies' => [], 'crossReferences' => [], 'notes' => []]], 0, 'importer:test');
academySave($db, 'question', ['id' => $L . '-Q01', 'lessonId' => $L, 'type' => 'multiple_choice', 'prompt' => ['ar' => 'سؤال', 'en' => 'Question'],
    'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]], 'answer' => 'O01', 'eligibleFor' => ['lesson_quiz'], 'difficulty' => 'easy'], 0, 'importer:test');
academySave($db, 'quiz', ['id' => $L . '-QUIZ', 'lessonId' => $L, 'questionIds' => [$L . '-Q01'], 'passMark' => 1], 0, 'importer:test');
academySave($db, 'flashcard', ['id' => $L . '-R01', 'lessonId' => $L, 'front' => ['ar' => 'وجه', 'en' => 'Front'], 'back' => ['ar' => 'ظهر', 'en' => 'Back']], 0, 'importer:test');
academySave($db, 'activity', ['id' => $L . '-A01', 'lessonId' => $L, 'schemaVersion' => 2, 'type' => 'guided_research', 'gradingMode' => 'ungraded', 'completionMode' => 'mark_complete',
    'instructions' => ['ar' => 'ابحث', 'en' => 'Research'], 'prompts' => [['id' => 'P01', 'text' => ['ar' => 'سؤال بحث', 'en' => 'Research question']]], 'extraction' => ['method' => 'ai-manual']], 0, 'importer:test');

// Permissions: saving and restoring are the owner's; there is no review action.
foreach (['academy_editor_save', 'academy_editor_restore'] as $a) {
    ok(allowedAction($owner, $a, 'academy') && !allowedAction($reviewer, $a, 'academy') && !allowedAction($editor, $a, 'academy'), "only the owner may {$a}");
    ok(isset(AUDIT_ACTIONS[$a]), "{$a} is audited");
}
rejects(fn() => academyEditorSave($db, $editor, $L, 'general', []), 'role');

$bundle = academyEditorBundle($db, $L);
ok($bundle['quiz'] !== null && isset($bundle['questions'][$L . '-Q01']) && count($bundle['cards']) === 1 && count($bundle['activities']) === 1, 'bundle');
ok(academyEditorBundle($db, 'FND-AQD-04') === null, 'missing lesson');
$base = static function () use ($db, $L): array {
    $out = [];
    foreach (['lesson' => $L, 'quiz' => $L . '-QUIZ', 'question' => $L . '-Q01', 'flashcard' => $L . '-R01', 'activity' => $L . '-A01'] as $k => $id) $out["{$k}:{$id}"] = (string) academyItem($db, $k, $id)['revision'];
    return $out;
};

// General: edited fields change, the rest of the body is kept, the record stays a draft.
$r = academyEditorSave($db, $owner, $L, 'general', ['base' => $base(), 'title' => ['ar' => " عنوان معدل \r", 'en' => 'Edited'], 'description' => ['ar' => 'وصف', 'en' => ''], 'duration' => '10']);
$body = academyLatestBody($db, 'lesson', $L);
ok($r['saved'] && $r['changed'] === [$L], 'general saved');
ok($body['title'] === ['ar' => 'عنوان معدل', 'en' => 'Edited'] && $body['description'] === ['ar' => 'وصف', 'en' => ''] && $body['duration'] === '10', 'general fields');
ok($body['customField'] === ['keep' => 1] && count($body['blocks']) === 3 && $body['evidence']['register'] === [['id' => 'reg']], 'unknown fields kept');
ok(academyItem($db, 'lesson', $L)['status'] === 'draft' && academyItem($db, 'lesson', $L)['published_revision'] === null, 'nothing published');
$r = academyEditorSave($db, $owner, $L, 'general', ['base' => $base(), 'title' => ['ar' => 'عنوان معدل', 'en' => 'Edited'], 'description' => ['ar' => 'وصف', 'en' => ''], 'duration' => '10']);
ok($r['saved'] && $r['changed'] === [], 'same content makes no revision');

// Validation: nothing saved, what was typed is returned.
$rev = academyItem($db, 'lesson', $L)['revision'];
$r = academyEditorSave($db, $owner, $L, 'general', ['base' => $base(), 'title' => ['ar' => '', 'en' => ''], 'description' => ['ar' => 'محفوظ في النموذج']]);
ok(!$r['saved'] && isset($r['errors'][$L]) && academyItem($db, 'lesson', $L)['revision'] === $rev, 'validation refuses and saves nothing');
ok($r['changes'][0][3]['description']['ar'] === 'محفوظ في النموذج', 'typed input returned');

// Conflict: a base older than the record (someone saved since the page opened) is refused, nothing written.
$stale = $base();
academySave($db, 'lesson', ['title' => ['ar' => 'تعديل آخر', 'en' => 'Other']] + academyLatestBody($db, 'lesson', $L), (int) $stale["lesson:{$L}"], 'user:7');
$rev = academyItem($db, 'lesson', $L)['revision'];
$r = academyEditorSave($db, $owner, $L, 'general', ['base' => $stale, 'title' => ['ar' => 'لن يُحفظ', 'en' => 'Not saved']]);
ok(!$r['saved'] && isset($r['conflict']) && academyItem($db, 'lesson', $L)['revision'] === $rev && academyLatestBody($db, 'lesson', $L)['title']['ar'] === 'تعديل آخر', 'stale base is a conflict');

// Article: reorder, language, remove, add; a block without text is kept as it was.
$r = academyEditorSave($db, $owner, $L, 'article', ['base' => $base(), 'blocks' => [
    ['from' => '0', 'type' => 'heading', 'level' => '3', 'text' => ['ar' => 'رأس', 'en' => 'Head'], 'position' => '2'],
    ['from' => '1', 'type' => 'paragraph', 'text' => ['ar' => 'فقرة', 'en' => 'Para'], 'position' => '1', 'remove' => '1'],
    ['from' => '2', 'type' => 'figure', 'text' => ['ar' => '', 'en' => ''], 'position' => '3'],
    ['type' => 'quote', 'language' => 'en', 'text' => ['ar' => '', 'en' => 'Quoted'], 'position' => '1'],
]]);
$blocks = academyLatestBody($db, 'lesson', $L)['blocks'];
ok($r['saved'] && count($blocks) === 3, 'article saved');
ok($blocks[0] == ['type' => 'quote', 'text' => ['en' => 'Quoted'], 'language' => 'en'], 'new block first, English only');
ok($blocks[1]['type'] === 'heading' && $blocks[1]['level'] === 3 && $blocks[1]['anchor'] === 'x1', 'moved heading keeps its own fields');
ok($blocks[2] == ['type' => 'figure', 'src' => 'fig-1'], 'block without text kept');

// Evidence: existing entries keep their id and extra fields; a new entry takes the next id.
$r = academyEditorSave($db, $owner, $L, 'evidence', ['base' => $base(), 'entries' => [
    ['id' => $L . '-E01', 'parts' => [['label' => 'تسمية', 'text' => "سطر\r\nسطر ثان", 'position' => '1']], 'position' => '1'],
    ['parts' => [['label' => 'جديد', 'text' => 'نص', 'position' => '1']], 'position' => '2'],
]]);
$ev = academyLatestBody($db, 'lesson', $L)['evidence'];
ok($r['saved'] && $ev['entries'][0]['ref'] === 'r1' && $ev['entries'][0]['parts'][0]['text'] === ['سطر', 'سطر ثان'] && $ev['entries'][1]['id'] === $L . '-E02', 'evidence');
ok($ev['register'] === [['id' => 'reg']], 'register untouched');

// Research and notes.
$r = academyEditorSave($db, $owner, $L, 'research', ['base' => $base(), 'studies' => [['heading' => 'دراسة', 'text' => 'سطر', 'position' => '1']], 'notes' => "ملاحظة\n\n"]);
$ev = academyLatestBody($db, 'lesson', $L)['evidence'];
ok($r['saved'] && $ev['studies'][0]['id'] === $L . '-S01' && $ev['notes'] === ['ملاحظة'] && count($ev['entries']) === 2, 'research');

// Quiz: edit a question (option ids and extra fields kept), add one (next id), key required.
$r = academyEditorSave($db, $owner, $L, 'quiz', ['base' => $base(), 'passMark' => '2', 'questions' => [
    ['id' => $L . '-Q01', 'prompt' => ['ar' => 'سؤال معدل', 'en' => 'Edited question'], 'answer' => 'O02', 'position' => '1',
        'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A'], 'position' => '1'], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B'], 'position' => '2']]],
    ['prompt' => ['ar' => 'سؤال جديد', 'en' => 'New question'], 'position' => '2',
        'options' => [['text' => ['ar' => 'ج', 'en' => 'C'], 'position' => '1'], ['text' => ['ar' => 'د', 'en' => 'D'], 'position' => '2']]],
]]);
ok(!$r['saved'] && isset($r['errors'][$L . '-Q02']) && academyItem($db, 'question', $L . '-Q02') === null, 'a new question needs its key');
$post = ['base' => $base(), 'passMark' => '2', 'questions' => [
    ['id' => $L . '-Q01', 'prompt' => ['ar' => 'سؤال معدل', 'en' => 'Edited question'], 'answer' => 'O02', 'position' => '1',
        'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A'], 'position' => '1'], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B'], 'position' => '2']]],
    ['prompt' => ['ar' => 'سؤال جديد', 'en' => 'New question'], 'answer' => 'O01', 'position' => '2',
        'options' => [['text' => ['ar' => 'ج', 'en' => 'C'], 'position' => '1'], ['text' => ['ar' => 'د', 'en' => 'D'], 'position' => '2']]],
]];
$r = academyEditorSave($db, $owner, $L, 'quiz', $post);
$q1 = academyLatestBody($db, 'question', $L . '-Q01');
$q2 = academyLatestBody($db, 'question', $L . '-Q02');
$quiz = academyLatestBody($db, 'quiz', $L . '-QUIZ');
ok($r['saved'] && $q1['answer'] === 'O02' && $q1['difficulty'] === 'easy' && $q1['prompt']['ar'] === 'سؤال معدل', 'question edited, extra fields kept');
ok($q2 !== null && $q2['options'][0]['id'] === 'O01' && $q2['answer'] === 'O01' && academyItem($db, 'question', $L . '-Q02')['status'] === 'draft', 'new question with stable option ids');
ok($quiz['questionIds'] === [$L . '-Q01', $L . '-Q02'] && $quiz['passMark'] === 2, 'quiz order and pass mark');

// Cards: edit and add (next id).
$r = academyEditorSave($db, $owner, $L, 'cards', ['base' => $base(), 'cards' => [['id' => $L . '-R01', 'front' => ['ar' => 'وجه معدل', 'en' => 'F'], 'back' => ['ar' => 'ظهر', 'en' => 'B']],
    ['front' => ['ar' => 'بطاقة', 'en' => 'Card'], 'back' => ['ar' => 'خلف', 'en' => 'Back']], ['front' => ['ar' => '', 'en' => ''], 'back' => ['ar' => '', 'en' => '']]]]);
ok($r['saved'] && academyLatestBody($db, 'flashcard', $L . '-R01')['front']['ar'] === 'وجه معدل' && academyItem($db, 'flashcard', $L . '-R02') !== null && academyItem($db, 'flashcard', $L . '-R03') === null, 'cards');

// Activities: research stays research and ungraded; the internal extraction record is kept; a new open activity.
$r = academyEditorSave($db, $owner, $L, 'activities', ['base' => $base(), 'activities' => [
    ['id' => $L . '-A01', 'type' => 'guided_research', 'gradingMode' => 'ungraded', 'completionMode' => 'mark_complete', 'instructions' => ['ar' => 'ابحث جيدًا', 'en' => 'Research well'],
        'prompts' => [['id' => 'P01', 'text' => ['ar' => 'سؤال بحث', 'en' => 'Research question'], 'model' => ['ar' => 'نموذج', 'en' => ''], 'position' => '1']]],
    ['instructions' => ['ar' => 'اكتب', 'en' => 'Write'], 'prompts' => [['text' => ['ar' => 'سؤال', 'en' => 'Prompt'], 'position' => '1']]],
    ['instructions' => ['ar' => '', 'en' => '']],
]]);
$a1 = academyLatestBody($db, 'activity', $L . '-A01');
$a2 = academyLatestBody($db, 'activity', $L . '-A02');
ok($r['saved'] && $a1['type'] === 'guided_research' && $a1['gradingMode'] === 'ungraded' && $a1['extraction'] === ['method' => 'ai-manual'], 'research activity kept open');
ok($a1['modelAnswer']['byPrompt']['P01'] === [['ar' => 'نموذج', 'en' => '']], 'model answer per prompt');
ok($a2 !== null && $a2['type'] === 'open_question' && $a2['gradingMode'] === 'ungraded' && $a2['prompts'][0]['id'] === 'P01' && academyItem($db, 'activity', $L . '-A03') === null, 'new open activity');
$r = academyEditorSave($db, $owner, $L, 'activities', ['base' => $base(), 'activities' => [['id' => $L . '-A01', 'gradingMode' => 'not-a-mode', 'instructions' => ['ar' => 'ابحث جيدًا', 'en' => 'Research well'],
    'prompts' => [['id' => 'P01', 'text' => ['ar' => 'سؤال بحث', 'en' => 'Research question'], 'model' => ['ar' => 'نموذج', 'en' => ''], 'position' => '1']]]]]);
ok(academyLatestBody($db, 'activity', $L . '-A01')['gradingMode'] === 'ungraded', 'unknown grading mode ignored');

// All or nothing across records: one stale base stops the whole section.
$b = $base() + ["flashcard:{$L}-R02" => (string) academyItem($db, 'flashcard', $L . '-R02')['revision']];
academySave($db, 'flashcard', ['front' => ['ar' => 'تغيير', 'en' => 'Change']] + academyLatestBody($db, 'flashcard', $L . '-R02'), (int) $b["flashcard:{$L}-R02"], 'user:7');
$rev1 = academyItem($db, 'flashcard', $L . '-R01')['revision'];
$r = academyEditorSave($db, $owner, $L, 'cards', ['base' => $b, 'cards' => [['id' => $L . '-R01', 'front' => ['ar' => 'مرة أخرى', 'en' => 'Again'], 'back' => ['ar' => 'ظهر', 'en' => 'B']],
    ['id' => $L . '-R02', 'front' => ['ar' => 'قديم', 'en' => 'Old'], 'back' => ['ar' => 'خلف', 'en' => 'Back']]]]);
ok(!$r['saved'] && isset($r['conflict']) && academyItem($db, 'flashcard', $L . '-R01')['revision'] === $rev1, 'one conflict saves nothing');

// Restore: an earlier revision becomes a new draft; history is kept.
$revs = academyEditorRevisions($db, 'lesson', $L);
$current = (int) academyItem($db, 'lesson', $L)['revision'];
ok(count($revs) === $current && (int) $revs[0]['revision'] === $current, 'revisions newest first');
$_POST = ['kind' => 'lesson', 'record_id' => $L, 'restore_revision' => '1', 'base_revision' => (string) $current];
rejects(fn() => academyAdminChange($db, $owner, 'academy_editor_restore'), 'التأكيد');
$_POST['academy_confirm'] = 'yes';
rejects(fn() => academyAdminChange($db, $reviewer, 'academy_editor_restore'), 'role');
ok(str_contains(academyAdminChange($db, $owner, 'academy_editor_restore'), 'لم يُنشر شيء'), 'restore notice');
ok((int) academyItem($db, 'lesson', $L)['revision'] === $current + 1 && academyLatestBody($db, 'lesson', $L)['title']['ar'] === 'عنوان تجريبي', 'restored as a new revision');
$_POST['base_revision'] = (string) $current;
rejects(fn() => academyAdminChange($db, $owner, 'academy_editor_restore'), 'onflict');

// Dashboard save wrapper refuses sections that cannot be saved.
$_POST = ['lesson_id' => $L, 'section' => 'preview'];
rejects(fn() => academyAdminEditorSave($db, $owner), 'قسم');
$_POST = ['lesson_id' => 'bad', 'section' => 'general'];
rejects(fn() => academyAdminEditorSave($db, $owner), 'معرّف');

// Preview: one language, falls back to the other side, never shows keys.
$view = academyEditorPreview(academyEditorBundle($db, $L), 'en');
ok($view['title'] === 'Sample title' && count($view['questions']) === 2, 'preview');
ok(!str_contains(json_encode($view), 'answer') && !str_contains(json_encode($view), 'O01'), 'no keys in the preview');

// Rendering: every section for every role, read-only for non-owners, failed save shown again.
$render = function (array $u, array $get, ?array $preview = null) use ($db): string {
    $_GET = $get;
    $active = true;
    $user = $u;
    $academyPreview = $preview;
    ob_start();
    require __DIR__ . '/../admin/academy-admin-view.php';
    return (string) ob_get_clean();
};
foreach ([$owner, $reviewer, $editor] as $u) {
    $html = $render($u, ['tab' => 'editor']);
    ok(str_contains($html, 'محرر الدروس') && str_contains($html, $L), "{$u['role']} sees the lesson list");
    foreach (array_keys(ACADEMY_EDITOR_SECTIONS) as $s) {
        $html = $render($u, ['tab' => 'editor', 'id' => $L, 'ed' => $s]);
        ok(!str_contains($html, 'Warning') && !str_contains($html, 'Notice:') && !str_contains($html, 'Deprecated'), "{$u['role']} renders {$s}");
        ok(str_contains($html, 'academy_editor_save') === ($u['role'] === 'owner' && !in_array($s, ['media', 'preview', 'revisions'], true)), "{$u['role']} save control on {$s}");
        ok(!str_contains($html, 'academy_publish') && !str_contains($html, 'academy_review') && !str_contains($html, 'قيد المراجعة'), "no publish control or review step on {$s}");
    }
}
$html = $render($owner, ['tab' => 'editor', 'id' => $L, 'ed' => 'general']);
ok(str_contains($html, 'dir="rtl"') && str_contains($html, 'dir="ltr"') && str_contains($html, 'name="base[lesson:' . $L . ']"') && str_contains($html, 'data-editor-form'), 'bilingual form with base revisions');
$html = $render($owner, ['tab' => 'editor', 'id' => $L, 'ed' => 'revisions']);
ok(str_contains($html, 'academy_editor_restore'), 'restore offered');
$html = $render($owner, ['tab' => 'editor', 'id' => $L, 'ed' => 'preview', 'lang' => 'en']);
ok(str_contains($html, 'lang="en"') && str_contains($html, 'Sample title'), 'student preview');
$failed = ['editor' => true, 'lessonId' => $L, 'section' => 'general', 'saved' => false, 'changed' => [], 'errors' => [$L => ['title: ar is required']],
    'changes' => [['lesson', $L, 1, ['title' => ['ar' => '', 'en' => 'Typed <b>x</b>']] + academyLatestBody($db, 'lesson', $L)]]];
$html = $render($owner, ['tab' => 'editor', 'id' => $L, 'ed' => 'cards'], $failed);
ok(str_contains($html, 'role="alert"') && str_contains($html, 'Typed &lt;b&gt;x&lt;/b&gt;') && str_contains($html, 'value="general"'), 'failed save re-shown with typed input, escaped');
$html = $render($owner, ['tab' => 'editor', 'id' => $L, 'ed' => 'general'], $failed + ['conflict' => 'Revision conflict']);
ok(str_contains($html, 'تغيّر سجل'), 'conflict explained');
$html = $render($owner, ['tab' => 'editor', 'id' => 'FND-AQD-08']);
ok(str_contains($html, 'غير موجود'), 'unknown lesson');

// Readiness distinguishes imported, complete, draft, published (with unpublished changes), missing parts,
// missing activities, activities waiting for a key, missing media, unresolved references and technical errors.
academySave($db, 'lesson', ['id' => 'FND-AQD-05', 'title' => ['ar' => 'درس ناقص', 'en' => ''], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]], 0, 'importer:test');
academySave($db, 'lesson', ['id' => 'FND-AQD-06', 'title' => ['ar' => 'درس', 'en' => 'Lesson'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص', 'en' => 'Text']]]], 0, 'importer:test');
academySave($db, 'activity', ['id' => 'FND-AQD-06-A01', 'lessonId' => 'FND-AQD-06', 'schemaVersion' => 2, 'type' => 'open_question', 'gradingMode' => 'ungraded', 'completionMode' => 'mark_complete',
    'declaredType' => 'matching', 'instructions' => ['ar' => 'طابق', 'en' => 'Match']], 0, 'importer:test');
$db->exec("INSERT INTO academy_media(id, lesson_id, language, type, status, updated_at) VALUES ('FND-AQD-05-AR.mp3','FND-AQD-05','ar','audio','missing',1)");
$db->exec("INSERT INTO academy_relationships(from_id, target_type, target_ref, status) VALUES ('FND-AQD-06', 'hadith', 'h1', 'unresolved')");
$report = academyReadinessReport($db);
$fnd = $report['levels']['FND'];
ok($fnd['imported'] === 3 && $fnd['notImported'] === $fnd['planned'] - 3 && $fnd['draft'] === 3 && $fnd['published'] === 0, 'imported and draft counts');
ok($report['lessons']['completeDrafts'] === [$L] && $fnd['complete'] === 1 && $fnd['incomplete'] === 2, 'complete draft vs incomplete');
ok($report['lessons']['missingActivities'] === ['FND-AQD-05'] && $report['lessons']['activitiesWaitingKey'] === ['FND-AQD-06'], 'missing activity vs activity waiting for its key');
ok($report['lessons']['missingMedia'] === ['FND-AQD-05'] && $report['lessons']['unresolvedReferences'] === ['FND-AQD-06'], 'missing media and unresolved references');
ok($report['lessons']['publishedWithChanges'] === [], 'nothing published');
// Simulate a published lesson that was edited afterwards (the app still serves the published revision).
$rev = (int) academyItem($db, 'lesson', $L)['revision'];
$db->prepare("UPDATE academy_items SET status = 'published', published_revision = ? WHERE kind = 'lesson' AND id = ?")->execute([$rev - 1, $L]);
$report = academyReadinessReport($db);
ok($report['levels']['FND']['published'] === 1 && $report['lessons']['publishedWithChanges'] === [$L] && $report['lessons']['completeDrafts'] === [], 'published with draft changes');
ok(count(array_filter($report['nextSteps'], static fn (string $s): bool => str_contains($s, 'draft changes'))) === 1, 'next step names the unpublished changes');
$db->prepare("UPDATE academy_items SET status = 'draft', published_revision = NULL WHERE kind = 'lesson' AND id = ?")->execute([$L]);
$html = $render($editor, ['tab' => 'center']);
ok(str_contains($html, 'مكتمل وما زال مسودة') && str_contains($html, 'دروس فيها نشاط ينتظر مفتاحه من المصدر') && str_contains($html, 'tab=editor&amp;id=FND-AQD-06'), 'readiness table and lists link to the editor');

$index = file_get_contents(__DIR__ . '/../admin/index.php');
ok(str_contains($index, "'academy_editor_save'") && str_contains($index, 'academy-editor.js') && str_contains($index, "'job', 'ed']"), 'index.php wires the editor');
$js = file_get_contents(__DIR__ . '/../admin/academy-editor.js');
ok(str_contains($js, 'beforeunload') && str_contains($js, 'data-editor-form'), 'script warns before leaving');

echo "Academy lesson editor tests passed\n";
