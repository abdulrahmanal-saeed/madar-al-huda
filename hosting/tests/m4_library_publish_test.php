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
require_once __DIR__ . '/../admin/library-m4.php';

/*
 * M4-04, M4-PRE for the library: the publication that changes series, seasons, aliases, covers, articles or the Hadith provider
 * needs a previewed confirmation bound to the draft, the files, the live payload and the embargo dates; stories are hidden and shown
 * through a preview too; nothing publishes during the test except through the gate it checks.
 */
function mp(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function mprefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}

$T = 1_800_000_000;
$file = static fn (string $c, string $ext): string => 'Library-' . str_repeat($c, 32) . '.' . $ext;
$ep = static fn (string $id, int $n, string $c): array => ['id' => $id, 'number' => $n, 'title' => ['ar' => 'حلقة ' . $n, 'en' => 'Episode ' . $n],
    'media' => ['audio' => ['file' => $file($c, 'mp3'), 'bytes' => 2048, 'sha256' => str_repeat($c, 64)]]];
$S1 = 'season-' . str_repeat('1', 16);
$series = static fn (array $extra = [], array $episodes = null): array => $extra + ['id' => 's-seerah', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'السيرة', 'en' => 'Seerah'],
    'items' => [], 'contentType' => 'seerah', 'seasons' => [['id' => $S1, 'title' => ['ar' => 'الأول', 'en' => 'One'], 'episodes' => $episodes ?? [$ep('ep-a', 1, 'a'), $ep('ep-b', 2, 'b'), $ep('ep-c', 3, 'c')]]]];
$article = static fn (string $id, array $life = null): array => ['id' => $id, 'categoryId' => 'heart', 'title' => ['ar' => 'ع ' . $id, 'en' => 'T ' . $id], 'description' => ['ar' => 'و', 'en' => 'd'],
    'body' => ['ar' => 'ن ' . $id, 'en' => 'B ' . $id], 'references' => ['ar' => 'م', 'en' => 'r']] + ($life === null ? [] : ['lifecycle' => $life]);
$base = ['appearance' => ['sections' => [['id' => 'hadith', 'kind' => 'builtin', 'visible' => true], $series()]], 'library' => ['articles' => [$article('first')]], 'note' => 'a'];

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($base), json_encode($base)]);
$owner = ['id' => 1, 'role' => 'owner'];
$seed = ['ayahCounts' => []];
$setDraft = static function (array $payload, ?int $revision = null) use ($db): void {
    $db->prepare('UPDATE library SET draft = ?, revision = ' . ($revision === null ? 'revision + 1' : (string) $revision) . ' WHERE id = 1')->execute([json_encode($payload)]);
};
$revision = static fn (): int => (int) $db->query('SELECT revision FROM library')->fetchColumn();
$published = static fn (): array => json_decode((string) $db->query('SELECT published FROM library')->fetchColumn(), true);
$publish = static function (string $token = '', ?int $rev = null) use ($db, $seed, $revision, $owner): void {
    $_POST = ['revision' => (string) ($rev ?? $revision()), 'm4_token' => $token];
    updateLibrary($db, 'publish', $seed, 'library_sections', '', $owner);
};

// 1. The publication gate and the preview ------------------------------------------------------------------------------------------------
mp(libraryM4Areas($base, $base) === [], 'a draft equal to the live payload touches no area');
$changed = $base;
$changed['appearance']['sections'][1]['aliases'] = ['seerah-old'];
$setDraft($changed);
$preview = libraryM4Preview($db, $owner, $T);
mp($preview['areas'] === ['series'] && $preview['blockers'] === [] && $preview['publication']['allowed'] === true && strlen($preview['confirmation']['token'] ?? '') === 48, 'an alias change is a series-area change with a confirmation to give');
mp($preview['series']['aliases']['s-seerah']['after'] === ['seerah-old'] && $preview['series']['playbackUnchanged'] === 3 && $preview['series']['playbackRemoved'] === [], 'the preview names the change and says every old playback reference is unchanged');
mp($published() === $base, 'previewing wrote nothing to the live payload');
mprefused(fn () => $publish(''), 'معاينة');                      // no confirmation: nothing publishes
mprefused(fn () => $publish(str_repeat('0', 48)), 'غير معروفة');     // a made-up confirmation
mp($published() === $base, 'refused publications changed nothing');
// Someone else's confirmation does not work for the owner.
$stranger = libraryM4Preview($db, ['id' => 2], $T);
mprefused(fn () => $publish($stranger['confirmation']['token']), 'مستخدمًا آخر');
// Cancel: a revoked confirmation has no effect and no trace.
mp(m4PreviewRevoke($db, 'user:1', $preview['confirmation']['token'], $T + 1) === true, 'the owner cancels the preview');
mprefused(fn () => $publish($preview['confirmation']['token']), 'أُلغيت');
mp($published() === $base, 'cancelling published nothing');
// Stale preview: the draft changes after the preview (two editing windows).
$preview = libraryM4Preview($db, $owner, $T + 2);
$edited = $changed;
$edited['appearance']['sections'][1]['aliases'] = ['seerah-old', 'seerah-two'];
$setDraft($edited);
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
mp($published() === $base, 'a stale preview published nothing');
// A change of the live payload after the preview is also caught (the live base is bound).
$preview = libraryM4Preview($db, $owner, $T + 3);
$liveMoved = $base;
$liveMoved['appearance']['sections'][1]['title'] = ['ar' => 'السيرة النبوية', 'en' => 'Seerah'];
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($liveMoved)]);
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($base)]);
// The real publication.
$preview = libraryM4Preview($db, $owner, $T + 4);
$publish($preview['confirmation']['token']);
mp($published() === $edited && (int) $db->query('SELECT COUNT(*) FROM publications')->fetchColumn() === 1, 'with its own fresh confirmation the publication goes through and is recorded');
$again = $edited;
$again['appearance']['sections'][1]['aliases'] = ['seerah-old', 'seerah-two', 'seerah-three'];
$setDraft($again);
mprefused(fn () => $publish($preview['confirmation']['token']), 'استُخدم');    // a used confirmation cannot publish a second change
$setDraft($edited);
// A change outside this batch's areas goes through the same preview (M4-09: no publication is exempt).
$plain = $edited;
$plain['note'] = 'b';
$setDraft($plain);
mp(libraryM4Areas($plain, $edited) === ['other'], 'a change outside series/articles/provider is a live change too');
mprefused(fn () => $publish(''), 'معاينة');
mp(($published()['note'] ?? '') !== 'b', 'without the preview nothing went live');
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($published()['note'] === 'b', 'with its preview it publishes');

// 2. Assets, dependencies and the embargo dates are bound ---------------------------------------------------------------------------------
$base = $plain;
$moved = $base;
$moved['appearance']['sections'][1]['seasons'][0]['episodes'] = [$ep('ep-b', 2, 'b'), $ep('ep-a', 1, 'a'), $ep('ep-c', 3, 'c')];
$moved['appearance']['sections'][1]['seasons'][0]['episodes'][0]['order'] = 1;
$moved['appearance']['sections'][1]['seasons'][0]['episodes'][1]['order'] = 2;
$moved['appearance']['sections'][1]['seasons'][0]['episodes'][2]['order'] = 3;
$setDraft($moved);
$preview = libraryM4Preview($db, $owner, $T + 5);
mp($preview['series']['orderChanged'] === ['s-seerah / ' . $S1] && $preview['series']['playbackUnchanged'] === 3, 'reordering an episode is shown as such and every playback reference stays the same');
// Replacing a file the preview pinned invalidates it.
$swapped = $moved;
$swapped['appearance']['sections'][1]['seasons'][0]['episodes'][2]['media']['audio'] = ['file' => $file('z', 'mp3'), 'bytes' => 1, 'sha256' => str_repeat('z', 64)];
$setDraft($swapped);
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
$setDraft($moved);
// An embargo date in an article is part of the binding.
$scheduled = $moved;
$scheduled['library']['articles'][] = $article('later', ['state' => 'approved', 'notBefore' => $T + 9000]);
$setDraft($scheduled);
$preview = libraryM4Preview($db, $owner, $T + 6);
mp($preview['areas'] === ['series', 'articles'] || $preview['areas'] === ['articles'] || in_array('articles', $preview['areas'], true), 'the article change is in the preview');
$later = array_values(array_filter($preview['articles'], static fn (array $a): bool => $a['id'] === 'later'))[0];
mp($later['reading']['now']['after']['feed'] === 'غائب عن التغذية' && $later['reading']['atNotBefore']['after']['feed'] === 'ظاهر في التغذية' && $later['reading']['now']['before'] === null,
    'the preview shows the article hidden now and visible at its date');
$rescheduled = $scheduled;
$rescheduled['library']['articles'][1]['lifecycle']['notBefore'] = $T + 9500;
$setDraft($rescheduled);
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
$setDraft($scheduled);
$preview = libraryM4Preview($db, $owner, $T + 7);
$publish($preview['confirmation']['token']);
mp(articleFeedRow(articleM4Find($published(), 'later') ?? [], $T + 100) === null && articleFeedRow(articleM4Find($published(), 'later') ?? [], $T + 9000) !== null, 'after the publication the article is embargoed until its date and then allowed (no scheduler involved)');

// 3. Blockers: a renumbered published episode, an alias collision and a bad provider never reach a confirmation --------------------------------
$base = $scheduled;
$renumbered = $base;
$renumbered['appearance']['sections'][1]['seasons'][0]['episodes'][0]['number'] = 9;
$setDraft($renumbered);
$preview = libraryM4Preview($db, $owner, $T + 8);
mp($preview['blockers'] !== [] && $preview['confirmation'] === null && str_contains($preview['blockers'][0], 'لا يتغيّر'), 'a renumbered published episode blocks the preview');
mprefused(fn () => $publish(''), 'لا يتغيّر');
$collision = $base;
$collision['appearance']['sections'][] = ['id' => 'another', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'أخرى', 'en' => 'Another'], 'items' => [], 'contentType' => 'islamic-series', 'aliases' => ['s-seerah']];
$setDraft($collision);
$preview = libraryM4Preview($db, $owner, $T + 9);
mp($preview['blockers'] !== [] && $preview['confirmation'] === null, 'an alias that is another series id blocks the preview');
$badProvider = $base;
$badProvider['library']['hadithProvider'] = ['primary' => 'https://free.example/api'];
$setDraft($badProvider);
$preview = libraryM4Preview($db, $owner, $T + 10);
mp($preview['blockers'] !== [] && $preview['confirmation'] === null, 'a free provider address blocks the preview');
$goodProvider = $base;
$goodProvider['library']['hadithProvider'] = ['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'useCached' => true];
$setDraft($goodProvider);
$preview = libraryM4Preview($db, $owner, $T + 11);
mp($preview['areas'] === ['provider'] && $preview['provider']['scenarios'] !== [] && $preview['provider']['public']['providers'][0]['host'] === 'hadeethenc.com', 'a supported provider is previewed with its outage scenarios and its fixed attribution');
mp(array_values(array_column($preview['provider']['scenarios'], 'source')) === ['live', 'cache', 'none'], 'the outage scenarios show live, cached, and the honest unavailable answer when nothing valid is left');
$publish($preview['confirmation']['token']);
mp($published()['library']['hadithProvider']['primary'] === 'hadeethenc', 'the choice is published (readers get it rebuilt from the list by the feed)');
mp(hadithProviderProject($published())['library']['hadithProvider']['providers'][0]['id'] === 'hadeethenc', 'the feed projection rebuilds it');

// 4. A cover is a visual change: previewed, never finally published from the server ---------------------------------------------------------
$base = $goodProvider;
$withCover = $base;
$withCover['appearance']['sections'][1]['cover'] = 'https://example.org/cover.png';
$setDraft($withCover);
$preview = libraryM4Preview($db, $owner, $T + 12);
mp($preview['parts']['renderer']['visualChange'] === true && $preview['publication']['allowed'] === false && $preview['confirmation'] === null && $preview['publication']['visual'] === true
    && in_array('layout', $preview['publication']['missing'], true), 'a series cover is a declared visual change and cannot be finally published');
mprefused(fn () => $publish(''), 'معاينة');
mp(($published()['appearance']['sections'][1]['cover'] ?? null) === null, 'the draft with a cover stays a draft');
$draftArticleCover = $base;
$draftArticleCover['library']['articles'][] = $article('hidden-cover', ['state' => 'draft']);
$draftArticleCover['library']['articles'][2]['coverImage'] = 'https://example.org/a.png';
$setDraft($draftArticleCover);
$preview = libraryM4Preview($db, $owner, $T + 13);
mp($preview['parts']['renderer']['visualChange'] === false && $preview['publication']['allowed'] === true, 'a cover on an unapproved draft article is not shown to anyone, so it is not a visual change');
$setDraft($base);

// 5. Stories: hiding and showing go through a preview; uploads wait hidden -------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/m4-stories-' . bin2hex(random_bytes(4));
$media = $tmp . '/media';
$archive = $tmp . '/archive';
mkdir($media, 0700, true);
mkdir($archive, 0700, true);
foreach (['Madar-Idris-001.mp3', 'Madar-Idris-001.mp4', 'Madar-Idris-002.mp3'] as $name) file_put_contents($media . '/' . $name, 'x' . $name);
$names = static fn (string $dir): array => array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
$storyPayload = ['storyProphets' => [['id' => 'idris', 'name' => ['ar' => 'إدريس', 'en' => 'Idris']]]];
$setDraft($storyPayload);
$none = libraryM4StoryPreview($db, $owner, 'withdraw', [], $media, $archive, $T);
mp($none['problems'] !== [] && $none['confirmation'] === null, 'an empty selection gets no confirmation');
$p = libraryM4StoryPreview($db, $owner, 'withdraw', ['Idris-001', 'Missing-009'], $media, $archive, $T);
mp($p['problems'] !== [] && $p['confirmation'] === null, 'a missing episode blocks the preview');
$p = libraryM4StoryPreview($db, $owner, 'withdraw', ['Idris-001'], $media, $archive, $T);
mp($p['problems'] === [] && $p['publication']['allowed'] === true && count($p['files']) === 2 && is_array($p['confirmation']), 'hiding an episode previews both of its files');
mp(count($names($media)) === 3 && $names($archive) === [], 'previewing moved nothing');
mprefused(fn () => libraryM4StoryApply($db, $owner, 'withdraw', ['Idris-002'], $p['confirmation']['token'], $media, $archive, $T + 1));   // token for another episode
mprefused(fn () => libraryM4StoryApply($db, $owner, 'publish', ['Idris-001'], $p['confirmation']['token'], $media, $archive, $T + 1));   // token for another action
file_put_contents($media . '/Madar-Idris-001.mp3', 'replaced');       // the file changed after the preview
mprefused(fn () => libraryM4StoryApply($db, $owner, 'withdraw', ['Idris-001'], $p['confirmation']['token'], $media, $archive, $T + 2), 'تغيّر');
mp(count($names($media)) === 3 && $names($archive) === [], 'refused applications moved nothing');
$p = libraryM4StoryPreview($db, $owner, 'withdraw', ['Idris-001'], $media, $archive, $T + 3);
mp(libraryM4StoryApply($db, $owner, 'withdraw', ['Idris-001'], $p['confirmation']['token'], $media, $archive, $T + 4) === 2, 'the confirmed hiding moves the two files');
mp($names($media) === ['Madar-Idris-002.mp3'] && count($names($archive)) === 2, 'the episode is out of the live folder and kept in the archive');
mprefused(fn () => libraryM4StoryApply($db, $owner, 'withdraw', ['Idris-001'], $p['confirmation']['token'], $media, $archive, $T + 5));
$back = libraryM4StoryPreview($db, $owner, 'publish', ['Idris-001'], $media, $archive, $T + 6);
mp($back['problems'] === [] && count($back['files']) === 2, 'showing it again previews its files');
libraryM4StoryApply($db, $owner, 'publish', ['Idris-001'], $back['confirmation']['token'], $media, $archive, $T + 7);
mp(count($names($media)) === 3 && $names($archive) === [], 'it is back under the same names');
// An upload waits hidden: it lands in the private archive under a name the restore preview reads, and is not in the live folder.
$held = storyHoldTarget($archive, 'Madar-Idris-005.mp3');
mp(dirname($held) === $archive && preg_match('/\A[a-f0-9]{16}--Madar-Idris-005\.mp3\z/', basename($held)) === 1, 'a held upload gets an archive name');
file_put_contents($held, 'waiting');
mprefused(fn () => storyHoldTarget($archive, 'Madar-Idris-005.mp3'), 'في الانتظار');
mp(!file_exists($media . '/Madar-Idris-005.mp3'), 'a held upload is not in the live folder');
$shown = libraryM4StoryPreview($db, $owner, 'publish', ['Idris-005'], $media, $archive, $T + 7);
mp($shown['problems'] === [] && $shown['confirmation'] !== null, 'a held upload is released only through the showing preview');
libraryM4StoryApply($db, $owner, 'publish', ['Idris-005'], $shown['confirmation']['token'], $media, $archive, $T + 7);
mp(is_file($media . '/Madar-Idris-005.mp3'), 'after the confirmation it is live under its own name');
unlink($media . '/Madar-Idris-005.mp3');
// Any restore that would overwrite a live file is refused.
file_put_contents($archive . '/' . bin2hex(random_bytes(8)) . '--Madar-Idris-002.mp3', 'old');
$dup = libraryM4StoryPreview($db, $owner, 'publish', ['Idris-002'], $media, $archive, $T + 8);
mp($dup['problems'] !== [] && $dup['confirmation'] === null, 'showing an archived copy of an episode that is already live is refused');
foreach (array_merge(glob($media . '/*') ?: [], glob($archive . '/*') ?: []) as $f) @unlink($f);
@rmdir($media);
@rmdir($archive);
@rmdir($tmp);

// M4-09: the readable texts of the episodes travel with the library publication, so they are part of the preview, and the connector never publishes.
episodeTextsTable($db);
$setDraft($published());
$textLive = static fn (): array => $db->query('SELECT series, episode, published_ar, published_en FROM episode_texts ORDER BY 1, 2')->fetchAll();
episodeTextSave($db, 's-seerah', 1, 'نص أول', 'First text', 'user:1');
mp(in_array('texts', libraryM4Areas($published(), $published(), $db), true), 'a waiting text is a change readers will see');
$before = $textLive();
mprefused(fn () => $publish(''), 'معاينة');
mp($textLive() === $before && $before[0]['published_ar'] === null, 'without the preview the text stays private');
$preview = libraryM4Preview($db, $owner);
episodeTextSave($db, 's-seerah', 1, 'نص غيره محرر آخر', 'First text', 'user:2');
mprefused(fn () => $publish($preview['confirmation']['token']), '');
mp($textLive() === $before, 'a text edited after the preview is not carried by it');
putenv('MADAR_M1=0');
require_once __DIR__ . '/../admin/reports.php';
agentTables($db);
$refused = 'nothing was refused';
try { agentCall($db, ['id' => 1, 'name' => 'synthetic', 'scope' => 'draft_write'], 'publish', ['confirm' => true]); } catch (AgentError $error) { $refused = $error->getMessage(); }
mp(str_contains($refused, 'preview and a one-time confirmation') && $textLive() === $before, 'the connector cannot publish: ' . $refused);
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($textLive()[0]['published_ar'] === 'نص غيره محرر آخر', 'with a fresh preview the text is published');

echo "m4 library publish (M4-PRE for REQ-032/033/035/038): all checks passed\n";
