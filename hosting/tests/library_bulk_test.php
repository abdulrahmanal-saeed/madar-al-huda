<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/advanced.php';
require_once __DIR__ . '/../admin/stories.php';
require_once __DIR__ . '/../admin/bulk-view.php';

/*
 * «تحديد الكل» and multi-select in the library lists: recordings (archive/restore), library sections, links, seasons, episodes, and the
 * generic content lists. Every selection goes through the single-item rules, is saved as one draft revision, and is all or nothing.
 */
if (!function_exists('e')) {
    function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('controls')) {
    function controls(string $action, ?int $revision = null): void
    {
        echo '<input type="hidden" name="csrf" value="x"><input type="hidden" name="action" value="' . e($action) . '">' . ($revision !== null ? '<input type="hidden" name="revision" value="' . e($revision) . '">' : '');
    }
}
function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function refused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}

// --- The selection itself -----------------------------------------------------------------------------------------------------------
$_POST = [];
check(bulkSelection() === [], 'no selection is an empty list');
$_POST = ['selected' => ['b', 'a', 'b', '3']];
check(bulkSelection() === ['b', 'a', '3'], 'duplicates are dropped, order kept');
foreach ([['selected' => 'a'], ['selected' => ['k' => 'a']], ['selected' => [['a']]], ['selected' => [1]], ['selected' => ['']], ['selected' => [str_repeat('x', 201)]], ['selected' => ["a\nb"]], ['selected' => ["a\0"]],
    ] as $bad) {
    $_POST = $bad;
    refused(fn () => bulkSelection(), 'التحديد');
}
$_POST = ['selected' => array_map('strval', range(1, 501))];
refused(fn () => bulkSelection(), 'الحد الأقصى');
$_POST = ['selected' => array_map('strval', range(1, 500))];
check(count(bulkSelection()) === 500, 'five hundred are allowed');
check(bulkOrder(['2', '10', '1']) === ['10', '2', '1'] && bulkOrder(['b', 'a']) === ['b', 'a'] && bulkOrder(['2', 'a']) === ['2', 'a'], 'positions are applied from the end, ids in the order given');
$_POST = ['original' => 'kept'];
bulkApply([], 'original', ['1', '2'], static fn (array $c): array => $c);
check($_POST === ['original' => 'kept'], 'the field the single-item code reads is restored afterwards');
$_POST = [];
bulkApply([], 'original', ['1'], static fn (array $c): array => $c);
check($_POST === [], 'and removed if it was not there');

// --- Library sections, links, seasons, episodes -----------------------------------------------------------------------------------------
$episode = static fn (string $id, int $n, array $media = []): array => ['id' => $id, 'number' => $n, 'title' => ['ar' => 'حلقة ' . $n, 'en' => 'Episode ' . $n], 'media' => $media];
$payload = ['appearance' => ['sections' => [
    ['id' => 'duas', 'kind' => 'builtin', 'visible' => true],
    ['id' => 's-a', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'أ', 'en' => 'A'], 'items' => [
        ['title' => ['ar' => 'رابط ١', 'en' => 'L1'], 'url' => 'https://example.org/1'], ['title' => ['ar' => 'رابط ٢', 'en' => 'L2'], 'url' => 'https://example.org/2'],
        ['title' => ['ar' => 'رابط ٣', 'en' => 'L3'], 'url' => 'https://example.org/3'], ['title' => ['ar' => 'رابط ٤', 'en' => 'L4'], 'url' => 'https://example.org/4']],
        'seasons' => [
            ['id' => 'season-1', 'title' => ['ar' => 'الأول', 'en' => 'One'], 'episodes' => [$episode('ep-1', 1, ['audio' => ['file' => 'Library-' . str_repeat('a', 32) . '.mp3', 'bytes' => 10]]), $episode('ep-2', 2), $episode('ep-3', 3,
                ['video' => ['file' => 'Library-' . str_repeat('b', 32) . '.mp4', 'bytes' => 20]])]],
            ['id' => 'season-2', 'title' => ['ar' => 'الثاني', 'en' => 'Two'], 'episodes' => [$episode('ep-9', 9)]],
            ['id' => 'season-3', 'title' => ['ar' => 'الثالث', 'en' => 'Three'], 'episodes' => []]]],
    ['id' => 's-b', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'ب', 'en' => 'B'], 'items' => []],
    ['id' => 's-c', 'kind' => 'links', 'visible' => false, 'title' => ['ar' => 'ج', 'en' => 'C'], 'items' => []],
]]];
$ids = static fn (array $p): array => array_values(array_column(array_filter($p['appearance']['sections'], static fn (array $s): bool => $s['kind'] !== 'builtin'), 'id'));
$builtins = static fn (array $p): int => count(array_filter($p['appearance']['sections'], static fn (array $s): bool => $s['kind'] === 'builtin'));
$before = $payload;
$_POST = ['op' => 'sections', 'selected' => ['s-b', 's-c']];
$after = changeSections($payload, true);
check($ids($after) === ['s-a'] && $builtins($after) === 7, 'two custom sections are deleted together');
$legacy = currentSections(['appearance' => ['sections' => [['id' => 'lessons', 'kind' => 'builtin', 'visible' => true], ['id' => 'duas', 'kind' => 'builtin', 'visible' => true]]]]);
check(!in_array('lessons', array_column($legacy, 'id'), true) && count($legacy) === 7, 'the old lessons book is dropped from a saved library order');
$_POST = ['op' => 'sections', 'selected' => ['s-a', 'duas']];
refused(fn () => changeSections($payload, true), 'الأساسية');
check($payload === $before, 'a built-in section in the selection refuses it whole: nothing changed');
$_POST = ['op' => 'sections', 'selected' => ['s-b', 'nope']];
refused(fn () => changeSections($payload, true));
$_POST = ['op' => 'sections', 'selected' => []];
refused(fn () => changeSections($payload, true), 'حدّد');
$_POST = ['op' => 'sections', 'selected' => ['s-a', 's-b', 's-c']];
$all = changeSections($payload, true);
check($ids($all) === [] && $builtins($all) === 7, 'select all: every custom section goes, the built-in ones stay');
$_POST = ['id' => 's-b'];
check($ids(changeSections($payload, true)) === ['s-a', 's-c'], 'the one-by-one delete still works');

$_POST = ['op' => 'links', 'id' => 's-a', 'selected' => ['0', '2']];
$out = changeSections($payload, true);
check(array_column(array_column($out['appearance']['sections'][1]['items'], 'title'), 'en') === ['L2', 'L4'], 'links 1 and 3 are deleted, whatever order they are sent in');
$_POST = ['op' => 'links', 'id' => 's-a', 'selected' => ['3', '0', '1', '2']];
check(changeSections($payload, true)['appearance']['sections'][1]['items'] === [], 'select all links');
foreach (['9', 'x', '-1', '01x'] as $bad) {
    $_POST = ['op' => 'links', 'id' => 's-a', 'selected' => ['0', $bad]];
    refused(fn () => changeSections($payload, true), 'الرابط');
}
$_POST = ['op' => 'links', 'id' => 'duas', 'selected' => ['0']];
refused(fn () => changeSections($payload, true));

$_POST = ['op' => 'episodes', 'id' => 's-a', 'season' => 'season-1', 'selected' => ['ep-1', 'ep-3']];
$out = changeSections($payload, true);
check(array_column($out['appearance']['sections'][1]['seasons'][0]['episodes'], 'id') === ['ep-2'] && count($out['appearance']['sections'][1]['seasons'][1]['episodes']) === 1,
    'episodes with recordings are deleted from the draft with the others, in their season only');
$_POST = ['op' => 'episodes', 'id' => 's-a', 'season' => 'season-1', 'selected' => ['ep-1', 'ep-2', 'ep-3']];
check(changeSections($payload, true)['appearance']['sections'][1]['seasons'][0]['episodes'] === [], 'select all episodes');
$_POST = ['op' => 'episodes', 'id' => 's-a', 'season' => 'season-1', 'selected' => ['ep-1', 'ep-9']];
refused(fn () => changeSections($payload, true), 'غير موجودة');
check($payload === $before, 'an episode of another season in the selection refuses it whole');
$_POST = ['op' => 'episodes', 'id' => 's-a', 'season' => 'season-1', 'selected' => []];
refused(fn () => changeSections($payload, true), 'حدّد');
$_POST = ['op' => 'seasons', 'id' => 's-a', 'selected' => ['season-1', 'season-3']];
$out = changeSections($payload, true);
check(array_column($out['appearance']['sections'][1]['seasons'], 'id') === ['season-2'], 'seasons are deleted together, with their episodes or without');
$_POST = ['op' => 'seasons', 'id' => 's-a', 'selected' => ['season-1', 'season-x']];
refused(fn () => changeSections($payload, true));
$_POST = ['op' => 'bogus', 'id' => 's-a', 'selected' => ['x']];
refused(fn () => changeSections($payload, true), 'الإجراء');
$_POST = ['op' => 'episodes', 'id' => 'duas', 'season' => 's', 'selected' => ['x']];
refused(fn () => changeSections($payload, true), 'الإضافية');
check(array_key_exists('media', $payload['appearance']['sections'][1]['seasons'][0]['episodes'][0]) && $payload === $before, 'the original draft is never modified in place');

// --- Recordings ---------------------------------------------------------------------------------------------------------------------------
$media = sys_get_temp_dir() . '/bulkmedia-' . bin2hex(random_bytes(4));
$archive = sys_get_temp_dir() . '/bulkarchive-' . bin2hex(random_bytes(4));
mkdir($media);
mkdir($archive);
register_shutdown_function(static function () use ($media, $archive): void {
    foreach ([$media, $archive] as $dir) { foreach (glob($dir . '/*') ?: [] as $f) @unlink($f); @rmdir($dir); }
});
foreach (['Madar-Idris-001.mp3', 'Madar-Idris-001.mp4', 'Madar-Idris-002.mp3', 'Madar-Nuh-001.mp4', 'Madar-Nuh-002.mp3'] as $name) file_put_contents($media . '/' . $name, 'x');
file_put_contents($media . '/notes.txt', 'not a recording');
$names = static fn (string $dir): array => array_values(array_map('basename', glob($dir . '/*') ?: []));
$grouped = groupStoryFiles(listStoryFiles($media, false), false);
check(array_column($grouped, 'key') === ['Idris-001', 'Idris-002', 'Nuh-001', 'Nuh-002'], 'each episode has a key for its checkbox');
$moved = changeStoryBulk('archive_stories', $media, $archive, ['Idris-001', 'Nuh-001']);
check($moved === 3 && $names($media) === ['Madar-Idris-002.mp3', 'Madar-Nuh-002.mp3', 'notes.txt'] && count($names($archive)) === 3, 'selected episodes are archived with all their files (audio and video)');
foreach ($names($archive) as $file) check(preg_match('/\A[a-f0-9]{16}--Madar-(Idris-001\.mp3|Idris-001\.mp4|Nuh-001\.mp4)\z/', $file) === 1, 'archived under the usual hidden name: ' . $file);
refused(fn () => changeStoryBulk('archive_stories', $media, $archive, ['Idris-002', 'Missing-001']), 'غير موجودة');
check($names($media) === ['Madar-Idris-002.mp3', 'Madar-Nuh-002.mp3', 'notes.txt'], 'a missing episode in the selection refuses it whole: nothing moved');
foreach (['../x', 'Idris', 'Idris-', 'Idris-1.mp3', 'a/b-1', '', 'Idris-0000001', "Idris-001\n"] as $bad) {
    refused(fn () => changeStoryBulk('archive_stories', $media, $archive, [$bad]), 'غير صالح');
}
refused(fn () => changeStoryBulk('archive_stories', $media, $archive, []), 'حدّد');
$restored = changeStoryBulk('restore_stories', $media, $archive, ['Idris-001']);
check($restored === 2 && count($names($archive)) === 1 && in_array('Madar-Idris-001.mp3', $names($media), true) && in_array('Madar-Idris-001.mp4', $names($media), true), 'restoring brings every file of the episode back');
file_put_contents($media . '/Madar-Nuh-001.mp4', 'a new one with the same name');
$beforeArchive = $names($archive);
refused(fn () => changeStoryBulk('restore_stories', $media, $archive, ['Nuh-001']), 'تكرار');
check($names($archive) === $beforeArchive, 'a name that is already taken refuses it, and the archive is untouched');
$all = array_column(groupStoryFiles(listStoryFiles($media, false), false), 'key');
$recordingsLeft = count(array_filter($names($media), static fn (string $n): bool => str_starts_with($n, 'Madar-')));
check(changeStoryBulk('archive_stories', $media, $archive, $all) === $recordingsLeft, 'select all moves every file');
check(array_values(array_filter($names($media), static fn (string $n): bool => str_starts_with($n, 'Madar-'))) === [] && in_array('notes.txt', $names($media), true), 'select all archives every recording and nothing else');
$_POST = ['episodes' => ['Idris-001']];
check(bulkSelection('episodes') === ['Idris-001'], 'recordings are selected under their own name');

// --- Generic lists, through updateLibrary: one revision or none -----------------------------------------------------------------------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$article = static fn (string $id): array => ['id' => $id, 'categoryId' => null, 'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id], 'body' => ['ar' => 'نص', 'en' => 'Text'], 'description' => ['ar' => '', 'en' => ''],
    'references' => ['ar' => '', 'en' => ''], 'source' => '', 'coverImage' => '', 'relatedIds' => []];
$draft = ['library' => ['articles' => [$article('a1'), $article('a2'), $article('a3'), $article('a4')], 'names' => []]];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 5, NULL)')->execute([json_encode($draft)]);
$rows = static fn (): array => array_column(json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true)['library']['articles'], 'id');
$revision = static fn (): int => (int) $db->query('SELECT revision FROM library')->fetchColumn();
$seed = ['ayahCounts' => []];
$_POST = ['revision' => '5', 'selected' => ['a2', 'a4']];
updateLibrary($db, 'delete', $seed, 'articles', '', null);
check($rows() === ['a1', 'a3'] && $revision() === 6, 'two articles are deleted together as ONE new draft revision');
$_POST = ['revision' => '6', 'selected' => ['a1', 'nope']];
refused(fn () => updateLibrary($db, 'delete', $seed, 'articles', '', null), 'غير موجود');
check($rows() === ['a1', 'a3'] && $revision() === 6, 'an unknown item in the selection: nothing is deleted and the revision is unchanged');
$_POST = ['revision' => '5', 'selected' => ['a1']];
refused(fn () => updateLibrary($db, 'delete', $seed, 'articles', '', null), 'تغيّرت المسودة');
check($rows() === ['a1', 'a3'], 'a stale page cannot delete');
foreach (['app_settings', 'library_promo', 'story_titles', 'adhkar_groups', 'appearance'] as $section) {
    $_POST = ['revision' => '6', 'selected' => ['x']];
    refused(fn () => updateLibrary($db, 'delete', $seed, $section, '', null), 'غير متاح');
}
$_POST = ['revision' => '6', 'selected' => ['a1', 'a3']];
updateLibrary($db, 'delete', $seed, 'articles', '', null);
check($rows() === [] && $revision() === 7, 'select all empties the list in one revision');
$_POST = ['revision' => '7', 'original' => 'x'];
refused(fn () => updateLibrary($db, 'delete', $seed, 'articles', '', null));
// Related-article references of the remaining records are cleaned as in the single delete.
$draft = ['library' => ['articles' => [$article('r1'), array_replace($article('r2'), ['relatedIds' => ['r1', 'r3']]), $article('r3')], 'names' => []]];
$db->prepare('UPDATE library SET draft = ?, revision = 10')->execute([json_encode($draft)]);
$_POST = ['revision' => '10', 'selected' => ['r1', 'r3']];
updateLibrary($db, 'delete', $seed, 'articles', '', null);
$left = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true)['library']['articles'];
check(count($left) === 1 && $left[0]['id'] === 'r2' && $left[0]['relatedIds'] === [], 'the single-item rules run for each: references to deleted articles are removed too');

// --- Permissions, audit, confirmation text and markup -----------------------------------------------------------------------------------------
$owner = ['id' => 1, 'role' => 'owner']; $reviewerU = ['id' => 2, 'role' => 'reviewer']; $editorU = ['id' => 3, 'role' => 'editor'];
foreach (['archive_stories', 'restore_stories'] as $action) {
    check(allowedAction($owner, $action, 'stories') && allowedAction($reviewerU, $action, 'stories') && !allowedAction($editorU, $action, 'stories'), $action . ': owner and reviewer, as the one-by-one archive');
    check(isset(AUDIT_ACTIONS[$action]), $action . ' is labelled in the audit log');
}
check(allowedAction($editorU, 'delete', 'library_sections') === allowedAction($editorU, 'delete', 'library_sections') && ACTION_ROLES['delete'] === ['owner', 'reviewer', 'editor'], 'deleting from the draft keeps its roles');
$_POST = ['selected' => ['a', 'b', 'c'], 'id' => 's-a'];
check(str_contains(auditDetail('delete'), 'selected=3'), 'the audit line says how many were selected');
check(str_contains((string) bulkConfirmMessage('library_sections', 'delete', 'sections', 3), '٣ قسمًا') && str_contains((string) bulkConfirmMessage('library_sections', 'delete', 'episodes', 12), 'ملفات التسجيل نفسها لا تُحذف')
    && str_contains((string) bulkConfirmMessage('articles', 'delete', '', 2), 'سجل النشر') && str_contains((string) bulkConfirmMessage('stories', 'archive_stories', '', 4), 'يمكن استعادتها')
    && bulkConfirmMessage('articles', 'delete', '', 0) === null && bulkConfirmMessage('articles', 'publish', '', 3) === null && bulkConfirmMessage('library_sections', 'delete', 'bogus', 3) === null, 'the confirmation page says what and how many');
ob_start();
bulkForm('bulk-x', 'delete', 7, ['op' => 'links', 'id' => 's-"><script>'], 'حذف <المحدد>', 'تحديد "الكل"');
bulkCheckbox('bulk-x', '"><img src=x onerror=alert(1)>', 'تحديد <b>', 'selected');
$html = (string) ob_get_clean();
check(!str_contains($html, '<script>') && !str_contains($html, '<img') && !str_contains($html, '<b>') && str_contains($html, '&lt;script&gt;') && str_contains($html, '&quot;&gt;&lt;img'), 'everything shown or submitted is escaped');
check(str_contains($html, 'name="csrf"') && str_contains($html, 'name="action" value="delete"') && str_contains($html, 'name="revision" value="7"') && str_contains($html, 'name="multi" value="1"')
    && str_contains($html, 'form="bulk-x"') && str_contains($html, 'name="selected[]"') && str_contains($html, 'data-bulk-all') && str_contains($html, 'data-bulk-all-label hidden') && str_contains($html, 'data-bulk-submit'),
    'the form carries the CSRF token, the action and revision; the checkbox belongs to it; «تحديد الكل» is hidden until the script runs');
check(!str_contains($html, ' disabled') && !str_contains($html, 'style='), 'the button works without the script, and there is no inline style (CSP)');

// The scripts exist and are served from the site (the dashboard allows scripts from the site only).
$js = (string) file_get_contents(__DIR__ . '/../admin/bulk-select.js');
check(str_contains($js, 'data-bulk-all') && str_contains($js, 'shiftKey') && str_contains($js, 'indeterminate') && !str_contains($js, 'eval(') && !str_contains($js, 'innerHTML'), 'the script selects all, ranges and the partial state, and builds no HTML');
$index = (string) file_get_contents(__DIR__ . '/../admin/index.php');
check(str_contains($index, 'bulk-select.js') && str_contains($index, "'archive_stories'") && str_contains($index, "'restore_stories'"), 'the dashboard loads the script and routes the new actions');

echo "library_bulk_test passed\n";
