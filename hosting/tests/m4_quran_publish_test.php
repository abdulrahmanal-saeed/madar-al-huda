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
 * M4-05, M4-PRE for the Quran resources: a publication that changes the installed-edition availability, the reciters and their
 * details, or the translations needs the library's previewed, single-use confirmation, bound to the draft, the live payload, the
 * reciter portraits and the dependencies; private drafts (a mushaf proposal, a font) are not a change readers can see.
 * Nothing publishes except through the gate checked here.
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
$catalog = quranReaderCatalog();
$licensed = 'mp3quran-1-1';
$row = $catalog[$licensed];
$readerRow = static fn (bool $enabled): array => ['id' => $licensed, 'ar' => $row['ar'], 'en' => $row['en'], 'source' => $row['source'], 'base' => $row['base'], 'chapters' => $row['chapters'], 'enabled' => $enabled];
$base = ['reciters' => [['id' => '159', 'ar' => 'ماهر المعيقلي', 'en' => 'Maher', 'source' => 'Quran Foundation · MP3Quran', 'enabled' => true], $readerRow(false)], 'note' => 'a'];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($base), json_encode($base)]);
$owner = ['id' => 1, 'role' => 'owner'];
$seed = ['ayahCounts' => []];
$setDraft = static function (array $payload) use ($db): void {
    $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($payload)]);
};
$revision = static fn (): int => (int) $db->query('SELECT revision FROM library')->fetchColumn();
$published = static fn (): array => json_decode((string) $db->query('SELECT published FROM library')->fetchColumn(), true);
$publish = static function (string $token = '', ?int $rev = null) use ($db, $seed, $revision, $owner): void {
    $_POST = ['revision' => (string) ($rev ?? $revision()), 'm4_token' => $token];
    updateLibrary($db, 'publish', $seed, 'reciters', '', $owner);
};
$save = static function (callable $change) use ($db, $revision): void { quranM4Draft($db, $revision(), $change); };

// 1. Drafts are private: a mushaf proposal and a font change nothing readers can see, so they need no confirmation.
$save(static fn (array $p): array => quranProposalSave($p, ['key' => 'trial-hafs', 'name_ar' => 'تجريبية', 'name_en' => 'Trial', 'riwaya' => 'hafs', 'source' => 'quran-foundation', 'version' => '1.0',
    'template' => 'qcf-v2-pages', 'pages' => 604, 'verseIndex' => 6236, 'juzIndex' => 30, 'downloadBytes' => 1000, 'sha256' => str_repeat('b', 64), 'fontKeys' => []]));
$draft = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
mp(isset($draft['library']['quran']['proposals']) && libraryM4Areas($draft, $base) === [], 'a saved proposal is stored but is not a publication difference');
mp(!isset(quranResourcesProject($draft)['library']['quran']), 'and it never reaches the feed');
$publish('');   // nothing a reader sees changes, so there is nothing to confirm
mp(($published()['library']['quran']['proposals'][0]['key'] ?? '') === 'trial-hafs', 'it is carried with the library as a private draft');
$base = $published();
// A wrong save: the window saw an older revision.
mprefused(fn () => quranM4Draft($db, 1, static fn (array $p): array => $p), 'تغيّرت المسودة');

// 2. Reciter and edition changes are gated: previewed, bound, single use.
$save(static fn (array $p): array => ['reciters' => [$p['reciters'][0], $readerRow(true)]] + $p);
$save(static fn (array $p): array => quranEditionAvailability($p, 'madinah', false));
$draft = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
mp(libraryM4Areas($draft, $base) === ['quran'], 'a new reciter and a switched-off edition are a Quran-area change');
$preview = libraryM4Preview($db, $owner, $T);
mp($preview['areas'] === ['quran'] && $preview['blockers'] === [] && $preview['publication']['allowed'] === true && strlen($preview['confirmation']['token'] ?? '') === 48, 'the preview offers one confirmation');
$q = $preview['quran'];
mp(in_array($licensed, array_keys($q['reciters']['after']), true) && count($q['reciters']['added']) === 1 && $q['reciters']['unchanged'] === 1, 'the preview names who is added and who stays');
mp($q['editions']['before'] === ['tajweed', 'madinah'] && $q['editions']['after'] === ['tajweed'], 'the preview shows the editions before and after');
mp($q['editions']['samples']['chose madinah'] === ['before' => 'madinah', 'after' => 'tajweed'] && $q['editions']['samples']['new reader'] === ['before' => 'tajweed', 'after' => 'tajweed'], 'a new and a returning reader are simulated');
mp($q['releaseNeeds'] === ['quran-edition-availability'] && $q['reciters']['returning'][0]['stillOffered'] === true, 'what needs a newer app is listed and the existing reciter stays offered');
mp(array_column($preview['parts']['dependencies']['quran']['translations'] ?? [], null) === ['quranenc:english_rwwad'] || $preview['parts']['dependencies']['quran']['translations'] === ['quranenc:english_rwwad'], 'the translation catalog is bound as a dependency');
mp($published() === $base, 'previewing wrote nothing to the live payload');
mprefused(fn () => $publish(''), 'معاينة');                             // UI bypass: no confirmation
mprefused(fn () => $publish(str_repeat('0', 48)), 'غير معروفة');         // a made-up one
mprefused(fn () => $publish($preview['confirmation']['token'], 1), 'تغيّرت');   // an older window
mp($published() === $base, 'refused publications changed nothing');
// Cancel
mp(m4PreviewRevoke($db, 'user:1', $preview['confirmation']['token'], $T + 1) === true, 'the owner cancels');
mprefused(fn () => $publish($preview['confirmation']['token']), 'أُلغيت');
mp($published() === $base, 'cancelling published nothing');
// Stale: a second editing window changes a surah of the new reciter after the preview.
$preview = libraryM4Preview($db, $owner, $T + 2);
$save(static fn (array $p): array => quranReciterDetailsSave($p, ['id' => $licensed, 'disabledSurahs' => [2]], quranReaderCatalog()));
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
mp($published() === $base, 'a stale preview published nothing');
// Live moved after the preview.
$preview = libraryM4Preview($db, $owner, $T + 3);
$moved = $base;
$moved['reciters'][0]['en'] = 'Maher Al Muaiqly';   // live moved inside the Quran area
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($moved)]);
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($base)]);
// Another user's confirmation
$stranger = libraryM4Preview($db, ['id' => 2], $T + 4);
mprefused(fn () => $publish($stranger['confirmation']['token']), 'مستخدمًا آخر');
// The preview shows the per-reciter effect of the switched-off surah, and the real publication
$preview = libraryM4Preview($db, $owner, $T + 5);
$detail = $preview['quran']['reciters']['details'][0] ?? null;
mp($detail !== null && $detail['id'] === $licensed && $detail['surahsAfter'] === 113 && $detail['shippedAppHonoursSurahList'] === true, 'the preview says how many surahs the reciter keeps and that the shipped app reads that list');
$publish($preview['confirmation']['token']);
$live = $published();
mp((int) $db->query('SELECT COUNT(*) FROM publications')->fetchColumn() >= 1 && count(array_filter($live['reciters'], static fn (array $r): bool => !empty($r['enabled']))) === 2, 'with its own fresh confirmation the publication goes through and is recorded');
mp(!in_array(2, $live['reciters'][1]['chapters'], true), 'the shipped app\'s own surah list for the licensed reciter follows the switch');
$next = $live;
$next['reciters'][0]['enabled'] = false;
$setDraft($next);
mprefused(fn () => $publish($preview['confirmation']['token']), 'استُخدم');   // a used confirmation publishes nothing else
$setDraft($live);
$base = $published();

// 2b. What the feed carries: the public payload of the real publication path holds the Quran settings readers may get, and no private draft.
$fiqhSupport = $db->exec('CREATE TABLE IF NOT EXISTS fiqh_entries (id TEXT PRIMARY KEY)');
try {
    $feed = libraryPublicPayload($db, $published());
    mp(isset($feed['library']['quran']['editions']) && !str_contains(json_encode($feed), 'trial-hafs') && !isset($feed['library']['quran']['proposals']), 'the feed carries the public Quran settings and never a proposal');
} catch (PDOException $failure) {
    mp(false, 'the public feed path needs its tables: ' . $failure->getMessage());
}

// 3. Blockers: a restricted licence, a claim beyond the real audio, a source that left the list stop the preview from issuing a confirmation.
$blocked = $base;
$blocked['reciters'][1]['chapters'] = array_merge($row['chapters'], [250]);
$setDraft($blocked);
$preview = libraryM4Preview($db, $owner, $T + 6);
mp($preview['confirmation'] === null && $preview['blockers'] !== [] && str_contains(implode(' ', $preview['blockers']), 'يدّعي سورًا بلا تسجيل'), 'a claim beyond the real audio blocks the preview');
mprefused(fn () => $publish(''), 'يدّعي سورًا بلا تسجيل');
$restricted = quranReciterDetailsSave($base, ['id' => $licensed, 'license' => 'restricted'], quranReaderCatalog());
$setDraft($restricted);
$preview = libraryM4Preview($db, $owner, $T + 7);
mp($preview['confirmation'] === null && str_contains(implode(' ', $preview['blockers']), 'مقيَّد'), 'a restricted licence on an enabled reciter blocks the preview');
$restricted['reciters'][1]['enabled'] = false;
$setDraft($restricted);
mp(quranReciterProblems($restricted, quranReaderCatalog()) === [], 'the same reciter switched off is allowed');
$setDraft($base);

// 4. A portrait is a picture readers see: a declared visual change, previewed, never finally published from the server.
$withPortrait = quranReciterDetailsSave($base, ['id' => $licensed, 'portrait' => 'https://cdn.mp3quran.net/img/a.jpg'], quranReaderCatalog());
$setDraft($withPortrait);
$preview = libraryM4Preview($db, $owner, $T + 8);
mp($preview['parts']['renderer']['visualChange'] === true && $preview['publication']['allowed'] === false && $preview['confirmation'] === null && in_array('layout', $preview['publication']['missing'], true), 'a reciter portrait is a declared visual change and cannot be finally published');
mp($preview['quran']['reciters']['portraits']['after'] === [$licensed => 'https://cdn.mp3quran.net/img/a.jpg'], 'but the preview shows it');
mprefused(fn () => $publish(''), 'معاينة');
mp(!isset($published()['library']['quran']['reciterDetails'][0]['portrait']), 'the draft with a portrait stays a draft');
// A portrait of a reciter who is switched off is not shown to anyone, so it is not a visual change.
$off = quranReciterDetailsSave(array_replace($base, ['reciters' => [$base['reciters'][0], $readerRow(false)]]), ['id' => $licensed, 'portrait' => 'https://cdn.mp3quran.net/img/a.jpg'], quranReaderCatalog());
mp(libraryM4VisualChange($off, $base) === false, 'a portrait of a reciter who is off is not a visual change');
$setDraft($base);

// 5. Translations: the choice is a gated change; the catalog is bound.
$save(static fn (array $p): array => quranTranslationSet($p, 'quranenc:english_rwwad', false));
$preview = libraryM4Preview($db, $owner, $T + 9);
mp($preview['areas'] === ['quran'] && $preview['quran']['translations'] === ['before' => ['quranenc:english_rwwad'], 'after' => []] && $preview['quran']['releaseNeeds'] === ['translation-catalog'], 'a switched-off translation is previewed and flagged as needing a newer app');
mp($preview['confirmation'] !== null, 'a translation switch can be confirmed');
$publish($preview['confirmation']['token']);
mp(($published()['library']['quran']['translations'][0] ?? null) === ['key' => 'quranenc:english_rwwad', 'enabled' => false], 'the translation switch is published');
// A change outside the areas goes through the same preview (M4-09).
$plain = $published();
$plain['note'] = 'b';
$setDraft($plain);
mp(libraryM4Areas($plain, $published()) === ['other'], 'a change outside the batch areas is a live change too');
mprefused(fn () => $publish(''), 'معاينة');
mp(($published()['note'] ?? '') !== 'b', 'without the preview nothing went live');
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($published()['note'] === 'b', 'with its preview it publishes');

// 6. An older untouched problem must not stop unrelated content (only a publication that changes the Quran part is checked).
$old = $published();
$old['reciters'][] = ['id' => 'mp3quran-9999-9999', 'ar' => 'غائب', 'en' => 'Gone', 'enabled' => true];
$db->prepare('UPDATE library SET draft = ?, published = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($old), json_encode($old)]);
$unrelated = $old;
$unrelated['note'] = 'c';
$setDraft($unrelated);
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($published()['note'] === 'c', 'a reciter that left the sources, already live and untouched, does not block unrelated content');
$touch = $unrelated;
$touch['reciters'][0]['enabled'] = false;
$setDraft($touch);
mprefused(fn () => $publish(''), 'لم يعد في قائمة المصادر');   // a publication that touches the Quran part is checked in full

// 7. The shipped policy table knows this domain.
mp((m4PreviewPolicy()['library.content|publish']['visual'] ?? '') === 'declared', 'the server table keeps the library publication a declared visual action (portraits, covers)');
mp(count(array_filter(m4PreviewCoverage(), static fn (array $r): bool => $r['batch'] === '05' && $r['status'] === 'bound')) === 1, 'the coverage table has one bound row for batch 05');
mp(count(array_filter(m4PreviewCoverage(), static fn (array $r): bool => $r['batch'] === '05' && $r['status'] === 'pending')) === 0, 'and no pending row for batch 05');
echo "m4 quran publish (M4-PRE for REQ-012/013/014/015/020): all checks passed\n";
