<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/advanced.php';
require_once __DIR__ . '/../admin/stories.php';
require_once __DIR__ . '/../admin/manage.php';
require_once __DIR__ . '/../admin/appearance.php';
require_once __DIR__ . '/../admin/episode-texts.php';
require_once __DIR__ . '/../admin/fiqh-public.php';
require_once __DIR__ . '/../admin/library-catalog.php';

/*
 * M4-04, REQ-032 / REQ-033: series, seasons, episodes, aliases and covers.
 *   1 content types and the read model            4 aliases map to stable ids and collisions are caught
 *   2 an episode moves without touching references 5 old links and resume keys survive a season reorder
 *   3 a published episode cannot be renumbered     6 covers, removal impact, transcripts and the publish gate
 */
function mc(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function mrefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}

$file = static fn (string $c, string $ext): string => 'Library-' . str_repeat($c, 32) . '.' . $ext;
$ep = static fn (string $id, int $n, array $media = [], array $more = []): array => $more + ['id' => $id, 'number' => $n,
    'title' => ['ar' => 'حلقة ' . $n, 'en' => 'Episode ' . $n], 'media' => $media];
$audio = static fn (string $c): array => ['audio' => ['file' => $file($c, 'mp3'), 'bytes' => 2048, 'sha256' => str_repeat($c, 64)]];
$S1 = 'season-' . str_repeat('1', 16);
$S2 = 'season-' . str_repeat('2', 16);
$series = static fn (array $extra = []): array => $extra + ['id' => 's-seerah', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'السيرة', 'en' => 'Seerah'], 'items' => [],
    'contentType' => 'seerah', 'seasons' => [
        ['id' => $S1, 'title' => ['ar' => 'الأول', 'en' => 'One'], 'episodes' => [$ep('ep-a', 1, $audio('a')), $ep('ep-b', 2, $audio('b')), $ep('ep-c', 3, $audio('c'))]],
        ['id' => $S2, 'title' => ['ar' => 'الثاني', 'en' => 'Two'], 'episodes' => [$ep('ep-d', 1, $audio('d'))]]]];
$other = ['id' => 's-companions', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'الصحابة', 'en' => 'Companions'], 'items' => [], 'contentType' => 'companions', 'aliases' => ['sahaba'], 'seasons' => []];
$payload = static fn (array ...$sections): array => ['appearance' => ['sections' => [['id' => 'hadith', 'kind' => 'builtin', 'visible' => true], ...$sections]]];

// --- 1. Content types and the read model ---------------------------------------------------------------------------------------------
$types = libraryContentTypes();
mc(array_keys($types) === ['prophet-story', 'seerah', 'companions', 'islamic-series'], 'the types are explicit and separate from series, seasons and episodes');
$draft = $payload($series(), $other);
$transcripts = ['s-seerah-' . $S1 . '|2' => ['draft' => true, 'published' => true], 'idris|3' => ['draft' => true, 'published' => false]];
$catalog = libraryCatalog($draft, $draft, ['transcripts' => $transcripts,
    'stories' => [['key' => 'Idris-003', 'label' => 'x', 'files' => ['mp3' => 'Madar-Idris-003.mp3']]],
    'held' => [['key' => 'Idris-004', 'label' => 'y', 'files' => ['mp4' => 'ab--Madar-Idris-004.mp4']]]]);
$byId = array_column($catalog['series'], null, 'id');
mc($byId['s-seerah']['type'] === 'seerah' && $byId['s-companions']['type'] === 'companions' && $byId['idris']['type'] === 'prophet-story', 'every series reports its content type');
mc(count($byId['s-seerah']['seasons']) === 2 && count($byId['s-seerah']['seasons'][0]['episodes']) === 3, 'series → season → episode hierarchy');
$e2 = $byId['s-seerah']['seasons'][0]['episodes'][1];
mc($e2['playbackKey'] === 'learning:s-seerah-' . $S1 . ':2' && $e2['transcript'] === 'published' && $e2['media']['audio']['file'] === $file('b', 'mp3') && $e2['media']['audio']['sha256'] === str_repeat('b', 64),
    'the source file, its digest, the transcript state and the playback key of an episode are all shown');
mc($byId['s-seerah']['seasons'][0]['episodes'][0]['transcript'] === 'none' && $e2['state'] === 'published', 'no text is "none"; an episode in the published payload is published');
$stories = array_column($byId['idris']['episodes'], null, 'key');
mc($stories['Idris-003']['state'] === 'live' && $stories['Idris-003']['transcript'] === 'draft' && $stories['Idris-003']['playbackKey'] === 'learning:idris:3' && $stories['Idris-004']['state'] === 'held', 'story recordings: live or held, with their transcript state and playback key');
mc(libraryCatalog($draft, null)['series'][0]['seasons'][0]['episodes'][0]['state'] === 'draft', 'against no published payload, an episode is a draft');
mc($catalog['collisions'] === [], 'a clean library has no alias collision');
mc($byId['s-seerah']['seasons'][0]['episodes'][0]['order'] === null, 'an episode without an owner order reports none');

// --- 2. An episode moves without touching references --------------------------------------------------------------------------------
$keysBefore = libraryPlaybackKeys($draft);
$_POST = ['op' => 'episode_down', 'id' => 's-seerah', 'season' => $S1, 'episode' => 'ep-a'];
$moved = changeSections($draft, false);
$movedSection = array_column($moved['appearance']['sections'], null, 'id')['s-seerah'];
$orderOf = static fn (array $section, string $seasonId): array => array_map(static fn (array $e): string => $e['id'], libraryDisplayOrder(array_column($section['seasons'], null, 'id')[$seasonId]));
mc($orderOf($movedSection, $S1) === ['ep-b', 'ep-a', 'ep-c'], 'moving the first episode down puts it second');
mc(libraryPlaybackKeys($moved) === $keysBefore, 'every playback key, number, file and episode id is exactly as before');
$firstSeason = $movedSection['seasons'][0]['episodes'];
mc(array_column($firstSeason, 'number', 'id') === ['ep-a' => 1, 'ep-b' => 2, 'ep-c' => 3] && $firstSeason[0]['media'] === $audio('a') && $firstSeason[0]['title'] === ['ar' => 'حلقة 1', 'en' => 'Episode 1'], 'numbers, files and titles did not move');
mc(array_column($firstSeason, 'order', 'id') === ['ep-a' => 2, 'ep-b' => 1, 'ep-c' => 3], 'the place is a separate order field');
mc($movedSection['seasons'][1] === $series()['seasons'][1], 'the other season is untouched');
$_POST = ['op' => 'episode_up', 'id' => 's-seerah', 'season' => $S1, 'episode' => 'ep-a'];
mc($orderOf(array_column(changeSections($moved, false)['appearance']['sections'], null, 'id')['s-seerah'], $S1) === ['ep-a', 'ep-b', 'ep-c'], 'up undoes down');
$_POST = ['op' => 'episode_up', 'id' => 's-seerah', 'season' => $S1, 'episode' => 'ep-a'];
mc($orderOf(array_column(changeSections($draft, false)['appearance']['sections'], null, 'id')['s-seerah'], $S1) === ['ep-a', 'ep-b', 'ep-c'], 'the first episode cannot go higher; nothing breaks');
foreach ([['season' => 'season-' . str_repeat('9', 16), 'episode' => 'ep-a'], ['season' => $S1, 'episode' => 'ep-zzz']] as $bad) {
    $_POST = ['op' => 'episode_down', 'id' => 's-seerah'] + $bad;
    mrefused(fn () => changeSections($draft, false), 'غير موجود');
}
$_POST = ['op' => 'episode_down', 'id' => 'hadith', 'season' => $S1, 'episode' => 'ep-a'];
mrefused(fn () => changeSections($draft, false), 'للأقسام الإضافية');
// An explicit order wins over the number; ties fall back to the number.
$explicit = $series();
$explicit['seasons'][0]['episodes'][0]['order'] = 3;
$explicit['seasons'][0]['episodes'][2]['order'] = 1;
mc($orderOf($explicit, $S1) === ['ep-c', 'ep-b', 'ep-a'], 'an explicit order wins over the number');
// A section without any media-bearing episode still moves safely and keeps the keys equal.
$bare = $series();
$bare['seasons'][1]['episodes'] = [$ep('ep-x', 5), $ep('ep-y', 6)];
$_POST = ['op' => 'episode_down', 'id' => 's-seerah', 'season' => $S2, 'episode' => 'ep-x'];
mc(libraryPlaybackKeys(changeSections($payload($bare), false)) === libraryPlaybackKeys($payload($bare)), 'episodes without files are not playback keys and moving them changes none');
// Story episodes move by number in a separate order list; titles, files and text are left alone.
$content = ['stories' => ['idris' => ['ar' => 'إدريس', 'en' => 'Idris', 'episodes' => ['1' => ['ar' => 'أ', 'en' => 'A'], '2' => ['ar' => 'ب', 'en' => 'B']], 'hidden' => false]]];
$_POST = ['story' => 'idris', 'op' => 'move_episode', 'number' => '1', 'direction' => 'down'];
$storyMoved = changeStoryTitles($content);
mc($storyMoved['stories']['idris']['order'] === [2, 1] && $storyMoved['stories']['idris']['episodes'] === $content['stories']['idris']['episodes'] && $storyMoved['stories']['idris']['ar'] === 'إدريس',
    'a story episode has a new place; its title and the rest of the entry are unchanged');
$_POST = ['story' => 'idris', 'op' => 'move_episode', 'number' => '9', 'direction' => 'down'];
mrefused(fn () => changeStoryTitles($content), 'غير موجودة');
$_POST = ['story' => 'idris', 'title_ar' => 'إدريس', 'title_en' => 'Idris', 'description_ar' => '', 'description_en' => '', 'episodes' => "1: أ | A\n2: ب | B"];
mc(changeStoryTitles($storyMoved)['stories']['idris']['order'] === [2, 1], 'saving the story titles later keeps the owner order');
$_POST = ['story' => 'nobody', 'op' => 'move_episode', 'number' => '1', 'direction' => 'down'];
mrefused(fn () => changeStoryTitles($content), 'قصة صالحة');

// --- 3. A published episode cannot be renumbered ------------------------------------------------------------------------------------
$published = $payload($series());
$renumber = $series();
$renumber['seasons'][0]['episodes'][0]['number'] = 7;
mrefused(fn () => libraryAssertPlaybackStable($payload($renumber), $published), 'لا يتغيّر');
$swap = $series();
$swap['seasons'][0]['episodes'][0]['number'] = 2;
$swap['seasons'][0]['episodes'][1]['number'] = 1;
mrefused(fn () => libraryAssertPlaybackStable($payload($swap), $published), 'لا يتغيّر');
libraryAssertPlaybackStable($payload($series()), $published);
libraryAssertPlaybackStable($payload($moved['appearance']['sections'][1]), $published);   // moving is fine
$replace = $series();
array_splice($replace['seasons'][0]['episodes'], 0, 1, [$ep('ep-new', 1, $audio('e'))]);
libraryAssertPlaybackStable($payload($replace), $published);   // removing one and adding another is an explicit replacement
$added = $series();
$added['seasons'][0]['episodes'][] = $ep('ep-more', 4, $audio('f'));
libraryAssertPlaybackStable($payload($added), $published);
libraryAssertPlaybackStable($payload($renumber), null);   // nothing published: nothing to protect
$draftOnly = $series();
$draftOnly['seasons'][0]['episodes'][] = $ep('ep-draft', 8);
$draftRenumber = $draftOnly;
$draftRenumber['seasons'][0]['episodes'][3]['number'] = 9;
libraryAssertPlaybackStable($payload($draftRenumber), $payload($series()));   // a draft-only episode may be renumbered
$_POST = ['op' => 'rename_episode', 'id' => 's-seerah', 'season' => $S1, 'episode' => 'ep-a', 'number' => '7', 'episode_ar' => 'ع', 'episode_en' => 'e'];
$_POST['revision'] = '1';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($payload($series())), json_encode($published)]);
$seed = ['ayahCounts' => []];
mrefused(fn () => updateLibrary($db, 'save', $seed, 'library_sections', '', null), 'لا يتغيّر');
mc(json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true) === $payload($series()) && (int) $db->query('SELECT revision FROM library')->fetchColumn() === 1,
    'the renumbering through the dashboard was refused with nothing saved and the revision unchanged');

// --- 4. Aliases map to stable ids and collisions are caught ------------------------------------------------------------------------
mc(libraryAliasToken('  Old_Seerah Name ') === 'old-seerah-name' && libraryAliasToken('السيرة القديمة') === 'السيرة-القديمة', 'names are compared in one form (case, spaces, underscores)');
foreach (['', 'a', '-x', 'bad!name', str_repeat('x', 61)] as $bad) mrefused(fn () => libraryAliasToken($bad), 'غير صالح');
$_POST = ['op' => 'aliases', 'id' => 's-seerah', 'aliases' => "seerah-old\nالسيرة القديمة, Seerah_Legacy"];
$withAliases = changeSections($draft, false);
$stored = array_column($withAliases['appearance']['sections'], null, 'id')['s-seerah']['aliases'];
mc($stored === ['seerah-old', 'السيرة-القديمة', 'seerah-legacy'], 'aliases are stored normalised on the stable section id: ' . json_encode($stored));
mc(libraryResolveName($withAliases, 'Seerah_Old') === ['status' => 'found', 'id' => 's-seerah', 'kind' => 'section', 'via' => 'alias', 'owners' => [['owner' => 's-seerah', 'kind' => 'section', 'via' => 'alias']]],
    'an old name opens the series by its stable id');
mc(libraryResolveName($withAliases, 's-seerah')['via'] === 'id' && libraryResolveName($withAliases, 'nope-nothing')['status'] === 'unknown' && libraryResolveName($withAliases, '!!')['status'] === 'unknown', 'the id opens it; an unknown or malformed name opens nothing');
$_POST = ['op' => 'aliases', 'id' => 's-seerah', 'aliases' => ''];
mc(!isset(array_column(changeSections($withAliases, false)['appearance']['sections'], null, 'id')['s-seerah']['aliases']), 'an empty list removes the aliases');
$collide = static function (string $names) use ($draft): void {
    $_POST = ['op' => 'aliases', 'id' => 's-seerah', 'aliases' => $names];
    changeSections($draft, false);
};
mrefused(fn () => $collide('sahaba'), 'يتعارض');                // another series' alias
mrefused(fn () => $collide('s-companions'), 'يتعارض');          // another series' id
mrefused(fn () => $collide('Noah'), 'يتعارض');                  // a prophet's file-name alias
mrefused(fn () => $collide('idris'), 'يتعارض');                 // a prophet id
mrefused(fn () => $collide('hadith'), 'يتعارض');                // a built-in section
mrefused(fn () => $collide('s-seerah'), 'معرّف السلسلة نفسه');
mrefused(fn () => $collide("x-name\nX_name"), 'مكرر');
mrefused(fn () => $collide(implode(',', array_map(static fn (int $i): string => 'name-' . $i, range(1, 11)))), 'الحد الأقصى');
$_POST = ['op' => 'aliases', 'id' => 's-nope', 'aliases' => 'x-name'];
mrefused(fn () => changeSections($draft, false), 'غير موجود');
$_POST = ['op' => 'aliases', 'id' => 'hadith', 'aliases' => 'x-name'];
mrefused(fn () => changeSections($draft, false), 'للأقسام الإضافية');
mc(array_column($draft['appearance']['sections'], null, 'id')['s-seerah'] === $series(), 'a refused alias changed nothing in the draft');
// A collision created some other way (an import, an old edit) is found, never guessed, and blocks publication.
$tangled = $payload($series(['aliases' => ['shared-name']]), array_replace($other, ['aliases' => ['shared-name']]));
$collisions = libraryAliasCollisions($tangled);
mc(count($collisions) === 1 && $collisions[0]['name'] === 'shared-name' && count($collisions[0]['owners']) === 2, 'the collision names the name and both owners');
mc(libraryResolveName($tangled, 'shared-name')['status'] === 'ambiguous' && libraryResolveName($tangled, 'shared-name')['id'] === null, 'an ambiguous old link is never resolved by guessing');
$db->prepare('UPDATE library SET draft = ?, revision = 3')->execute([json_encode($tangled)]);
$_POST = ['revision' => '3'];
mrefused(fn () => updateLibrary($db, 'publish', $seed, 'library_sections', '', null), 'تعارض في أسماء');
mc((string) $db->query('SELECT published FROM library')->fetchColumn() === json_encode($published), 'publication was refused with the live payload untouched');

// --- 5. Old links and resume keys survive a season reorder -------------------------------------------------------------------------
$_POST = ['op' => 'season_down', 'id' => 's-seerah', 'season' => $S1];
$reordered = changeSections($draft, false);
$seasonIds = array_map(static fn (array $s): string => $s['id'], array_column($reordered['appearance']['sections'], null, 'id')['s-seerah']['seasons']);
mc($seasonIds === [$S2, $S1], 'the season moved');
mc(libraryPlaybackKeys($reordered) === libraryPlaybackKeys($draft), 'the resume key of every episode (series id and number) and its file are identical after the season moved');
mc(libraryResolveName($reordered, 's-seerah')['id'] === 's-seerah', 'the old link by series id still opens the same series');
libraryAssertPlaybackStable($reordered, $draft);
$resume = 'learning:s-seerah-' . $S1 . ':2';
mc(libraryPlaybackKeys($reordered)[$resume]['files']['audio'] === $file('b', 'mp3'), 'the saved progress of episode 2 still points at the same recording');

// --- 6. Covers, removal impact, transcripts and the publish gate -------------------------------------------------------------------
$_POST = ['op' => 'series_cover', 'id' => 's-seerah', 'cover' => 'https://example.org/cover.png'];
$covered = changeSections($draft, false);
mc(array_column($covered['appearance']['sections'], null, 'id')['s-seerah']['cover'] === 'https://example.org/cover.png', 'a series cover is an HTTPS reference');
$_POST = ['op' => 'series_cover', 'id' => 's-seerah', 'cover' => 'http://example.org/cover.png'];
mrefused(fn () => changeSections($draft, false), 'HTTPS');
$_POST = ['op' => 'season_cover', 'id' => 's-seerah', 'season' => $S1, 'cover' => 'https://example.org/season.png'];
$seasonCovered = changeSections($covered, false);
mc(libraryCoverChanges($seasonCovered, $draft) === ['section:s-seerah', 'season:s-seerah:' . $S1], 'cover changes are listed against the published payload');
$_POST = ['op' => 'season_cover', 'id' => 's-seerah', 'season' => $S1, 'cover' => ''];
mc(libraryCoverChanges(changeSections($seasonCovered, false), $covered) === [], 'removing a season cover restores the published state');
mc(libraryPlaybackKeys($seasonCovered) === libraryPlaybackKeys($draft), 'covers touch no playback reference');
$_POST = ['op' => 'content_type', 'id' => 's-seerah', 'content_type' => 'islamic-series'];
mc(array_column(changeSections($draft, false)['appearance']['sections'], null, 'id')['s-seerah']['contentType'] === 'islamic-series', 'an Islamic series is a content type of its own');
$_POST = ['op' => 'content_type', 'id' => 's-seerah', 'content_type' => 'podcast'];
mrefused(fn () => changeSections($draft, false), 'غير صالح');
// What the next publication removes, with the written text each carries; files are never deleted.
$trimmed = $series();
array_splice($trimmed['seasons'][0]['episodes'], 1, 1);
$impact = libraryRemovalImpact($payload($trimmed), $draft, $transcripts);
mc(count($impact) === 1 && $impact[0]['playbackKey'] === $resume && $impact[0]['transcript'] === 'published' && $impact[0]['files'] === ['audio' => $file('b', 'mp3')], 'removing an episode lists its playback key, file and transcript');
mc(libraryRemovalImpact($draft, $draft, $transcripts) === [] && libraryRemovalImpact($draft, null, $transcripts) === [], 'no change, or nothing published: no impact');
$storyImpact = libraryStoryImpact($content, ['Idris-003', 'Nobody-001'], ['idris|3' => ['draft' => true, 'published' => true]], 'withdraw');
mc($storyImpact[0]['transcript'] === 'published' && $storyImpact[0]['playback'] === 'learning:idris:3' && $storyImpact[1]['known'] === false, 'hiding a story recording shows its playback key and transcript; an unknown file is flagged');
// The transcript index reads the real table.
$db->exec('CREATE TABLE episode_texts (series TEXT NOT NULL, episode INTEGER NOT NULL, draft_ar TEXT NOT NULL DEFAULT \'\', draft_en TEXT NOT NULL DEFAULT \'\', published_ar TEXT, published_en TEXT, PRIMARY KEY (series, episode))');
$db->exec("INSERT INTO episode_texts VALUES ('idris', 1, 'a', '', NULL, NULL), ('idris', 2, '', '', 'p', NULL), ('idris', 3, '', '', NULL, NULL)");
$index = libraryTranscriptIndex($db);
mc($index['idris|1'] === ['draft' => true, 'published' => false] && $index['idris|2'] === ['draft' => false, 'published' => true] && $index['idris|3'] === ['draft' => false, 'published' => false], 'transcript flags come from the texts table');
mc(libraryTranscriptIndex(new PDO('sqlite::memory:')) === [], 'no texts table: no transcripts');
// The shared payload has no bytes of any recording in it, only references.
mc(!str_contains(json_encode(libraryCatalog($draft, $draft)), 'AAAA'), 'the catalog carries references, never file contents');

echo "m4 library (REQ-032/033: 1-6): all checks passed\n";
