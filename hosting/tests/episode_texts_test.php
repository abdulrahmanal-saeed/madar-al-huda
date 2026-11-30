<?php
declare(strict_types=1);
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/episode-texts.php';
function etCheck(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function etReject(callable $work): void { try { $work(); } catch (Exception) { return; } throw new RuntimeException('Expected rejection'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
episodeTextsTable($db);

// Drafts are private until published.
episodeTextSave($db, 'adam', 1, "# العنوان\r\n\r\nنص\x07 القصة", 'Story text', 'user:1');
etCheck(episodeTextsDirty($db), 'draft is dirty');
etCheck(episodeTextIndex($db) === [], 'nothing public before publish');
etCheck(episodeTextGet($db, 'adam', 1)['draft_ar'] === "# العنوان\n\nنص القصة", 'line endings and control characters cleaned');
etCheck(count(episodeTextChanges($db)) === 1 && episodeTextChanges($db)[0]['kind'] === 'added', 'change listed as added');

episodeTextsPublish($db);
etCheck(!episodeTextsDirty($db), 'clean after publish');
$index = episodeTextIndex($db);
etCheck(array_keys($index) === ['adam:1'] && strlen($index['adam:1']) === 16, 'index lists the published text');

// Editing changes the version only after publishing.
episodeTextSave($db, 'adam', 1, 'نص جديد', '', 'user:1');
etCheck(episodeTextIndex($db) === $index, 'published version kept while editing');
etCheck(episodeTextChanges($db)[0]['kind'] === 'changed', 'edit listed as changed');
episodeTextsPublish($db);
etCheck(episodeTextIndex($db) !== $index, 'version changes after publish');
etCheck(episodeTextGet($db, 'adam', 1)['published_en'] === null, 'empty English stays empty');

// Clearing both fields removes the text on publish.
episodeTextSave($db, 'adam', 1, '', '', 'user:1');
etCheck(episodeTextChanges($db)[0]['kind'] === 'removed', 'removal listed');
episodeTextsPublish($db);
etCheck(episodeTextIndex($db) === [] && episodeTextGet($db, 'adam', 1) === null, 'text removed');

// Validation.
etReject(fn () => episodeTextSave($db, '../x', 1, 'a', '', 'u'));
etReject(fn () => episodeTextSave($db, 'adam', 0, 'a', '', 'u'));
etReject(fn () => episodeTextSave($db, 'adam', 1, '', 'English only', 'u'));
etReject(fn () => episodeTextSave($db, 'adam', 1, str_repeat('ا', EPISODE_TEXT_MAX_CHARS + 1), '', 'u'));

// Bulk saves are all or none.
etReject(fn () => episodeTextSaveMany($db, [
    ['series' => 'nuh', 'episode' => 1, 'text_ar' => 'أ'],
    ['series' => 'nuh', 'episode' => -1, 'text_ar' => 'ب'],
], 'u'));
etCheck(episodeTextsFor($db, 'nuh') === [], 'failed bulk leaves nothing');
etCheck(count(episodeTextSaveMany($db, [
    ['series' => 'nuh', 'episode' => 1, 'text_ar' => 'أ'],
    ['series' => 'seerah-season-0123456789abcdef', 'episode' => 4, 'text_ar' => 'ب', 'text_en' => 'b'],
], 'u')) === 2, 'bulk saves');
etReject(fn () => episodeTextSaveMany($db, array_fill(0, EPISODE_TEXT_BULK_MAX + 1, ['series' => 'nuh', 'episode' => 1, 'text_ar' => 'x']), 'u'));

// The catalog lists prophet stories from recordings and titles, and library seasons.
$folder = sys_get_temp_dir() . '/madar-episode-texts-' . bin2hex(random_bytes(4));
mkdir($folder);
touch("$folder/Madar-noah-2.mp3");
touch("$folder/Madar-nuh-1.mp4");
touch("$folder/other.mp3");
$draft = ['stories' => ['nuh' => ['episodes' => ['3' => ['ar' => 'الطوفان']]]],
    'appearance' => ['sections' => [['id' => 'seerah', 'kind' => 'links', 'title' => ['ar' => 'السيرة'],
        'seasons' => [['id' => 'season-0123456789abcdef', 'title' => ['ar' => 'مكة'],
            'episodes' => [['number' => 4, 'title' => ['ar' => 'الهجرة']]]]]]]]];
$catalog = episodeTextCatalog($draft, $folder);
$nuh = array_values(array_filter($catalog, fn ($s) => $s['id'] === 'nuh'))[0];
etCheck($nuh['episodes'] === [1 => '', 2 => '', 3 => 'الطوفان'], 'prophet episodes from files, aliases and titles');
$season = array_values(array_filter($catalog, fn ($s) => $s['kind'] === 'season'))[0];
etCheck($season['id'] === 'seerah-season-0123456789abcdef' && $season['episodes'] === [4 => 'الهجرة'], 'library season listed with the app id');
array_map('unlink', glob("$folder/*"));
rmdir($folder);
echo "episode texts: ok\n";
