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
require_once __DIR__ . '/../admin/defaults-m4.php';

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
$base = ['reciters' => [['id' => '159', 'ar' => 'ماهر المعيقلي', 'en' => 'Maher', 'source' => 'Quran Foundation · MP3Quran', 'enabled' => true]], 'app' => ['features' => ['qibla' => true]], 'note' => 'a'];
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
$draftNow = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$published = static fn (): array => json_decode((string) $db->query('SELECT published FROM library')->fetchColumn(), true);
$publish = static function (string $token = '', ?int $rev = null) use ($db, $seed, $revision, $owner): void {
    $_POST = ['revision' => (string) ($rev ?? $revision()), 'm4_token' => $token];
    updateLibrary($db, 'publish', $seed, 'reciters', '', $owner);
};
$save = static function (callable $change) use ($db, $revision): void { quranM4Draft($db, $revision(), $change); };

// 1. Saving a default is a draft: nothing live changes, and the publication needs a confirmation.
$save(static fn (array $p): array => defaultsSetSimple($p, 'reading', ['fontSize' => 32, 'paper' => 'warm']));
$save(static fn (array $p): array => defaultsPrayerSet($p, ['country' => 'EG', 'method' => 'muslimWorldLeague', 'iqama' => ['fajr' => '30']]));
$save(static fn (array $p): array => defaultsCalendarSet($p, ['hijriAdjust' => '1', 'hidden' => ['ashura'], 'overrides' => []]));
mp($published() === $base, 'saving defaults changed nothing live');
mp(libraryM4Areas($draftNow(), $base) === ['defaults'], 'the defaults are one area of the library publication');
mprefused(fn () => $publish(''), 'معاينة');                             // UI bypass: no confirmation
mprefused(fn () => $publish(str_repeat('0', 48)), 'غير معروفة');         // a made-up one
mp($published() === $base, 'refused publications changed nothing');

// 2. The preview: sample users, regions, the day, what stays, what needs a release; then the bound confirmation.
$preview = libraryM4Preview($db, $owner, $T);
mp($preview['areas'] === ['defaults'] && $preview['blockers'] === [] && $preview['publication']['allowed'] === true && strlen($preview['confirmation']['token'] ?? '') === 48, 'the preview offers one confirmation');
$d = $preview['defaults'];
mp(array_keys($d['personas']) === ['new', 'chose', 'chose-same', 'legacy'], 'the preview simulates four kinds of user');
$new = array_column($d['personas']['new']['changes'], null, 'setting');
mp($new['reading.fontSize']['after'] === 32 && $new['prayer.method']['after'] === 'muslimWorldLeague', 'a new user gets the new defaults');
mp(in_array('reading.fontSize', $d['personas']['chose']['keptAsChosen'], true) && !in_array('reading.fontSize', array_column($d['personas']['chose']['changes'], 'setting'), true), 'a user who chose keeps the choice');
mp($d['releaseNeeds'] === ['reader-defaults', 'regional-prayer-defaults', 'calendar-overrides'], 'what needs an app release is listed');
mp($d['regions'][0]['country'] === 'EG' && $d['today']['adjustAfter'] === 1, 'the region and the day are shown');
mp($preview['parts']['dependencies']['defaults']['methods'] === array_keys(defaultsMethods()) && $preview['parts']['renderer']['visualChange'] === false, 'the method list is bound as a dependency and nothing is a declared visual change');
mp($published() === $base, 'previewing wrote nothing to the live payload');
mprefused(fn () => $publish($preview['confirmation']['token'], 1), 'تغيّرت');   // an older window
mp(m4PreviewRevoke($db, 'user:1', $preview['confirmation']['token'], $T + 1) === true, 'the owner cancels');
mprefused(fn () => $publish($preview['confirmation']['token']), 'أُلغيت');
mp($published() === $base, 'cancelling published nothing');
// Two editing windows: the draft changes after the preview.
$preview = libraryM4Preview($db, $owner, $T + 2);
$save(static fn (array $p): array => defaultsSetSimple($p, 'playback', ['speed' => 1.25]));
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
mp($published() === $base, 'a stale preview published nothing');
// The live payload moves inside the area after the preview.
$preview = libraryM4Preview($db, $owner, $T + 3);
$moved = $base;
$moved['app']['ramadan'] = ['start' => '2027-02-08'];
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($moved)]);
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($base)]);
$stranger = libraryM4Preview($db, ['id' => 2], $T + 4);
mprefused(fn () => $publish($stranger['confirmation']['token']), 'مستخدمًا آخر');
// The real publication, and the confirmation is used up.
$preview = libraryM4Preview($db, $owner, $T + 5);
$publish($preview['confirmation']['token']);
$live = $published();
mp($live['library']['defaults']['reading'] === ['fontSize' => 32, 'paper' => 'warm'] && (int) $db->query('SELECT COUNT(*) FROM publications')->fetchColumn() === 1, 'with its own fresh confirmation the publication goes through and is recorded');
$next = $live;
$next['library']['defaults']['reading']['fontSize'] = 34;
$setDraft($next);
mprefused(fn () => $publish($preview['confirmation']['token']), 'استُخدم');
$setDraft($live);
$base = $published();

// 3. The feed: readers get the defaults rebuilt from the fixed lists.
$feed = libraryPublicPayload($db, $published());
mp(($feed['library']['defaults']['readerLevel'] ?? 0) === DEFAULTS_READER_LEVEL && $feed['library']['defaults']['prayer'][0]['country'] === 'EG' && isset($feed['library']['defaults']['playback']), 'the feed carries the validated defaults and the reader level');

// 4. The Ramadan journey dates are the same area: previewed, checked, and flagged as reaching the installed app.
$ram = $base;
$ram['app']['ramadan'] = ['start' => '2027-02-09', 'show_from' => '2027-01-20', 'show_until' => '2027-03-20'];
$setDraft($ram);
$preview = libraryM4Preview($db, $owner, $T + 6);
mp($preview['areas'] === ['defaults'] && $preview['defaults']['ramadan']['changed'] === true && $preview['defaults']['ramadan']['reachesInstalledApp'] === true && $preview['confirmation'] !== null, 'a Ramadan date change is a previewed change and says the installed app reads it');
mp($preview['defaults']['releaseNeeds'] === [], 'it needs no release: the installed app already reads it');
mprefused(fn () => $publish(''), 'معاينة');
$badRam = $base;
$badRam['app']['ramadan'] = ['start' => '2027-03-20'];
$setDraft($badRam);
$preview = libraryM4Preview($db, $owner, $T + 7);
mp($preview['confirmation'] === null && str_contains(implode(' ', $preview['blockers']), 'الحساب الجدولي'), 'a start far from the calendar blocks the preview');
mprefused(fn () => $publish(''), 'الحساب الجدولي');
$setDraft($base);

// 5. Blockers: a stored default that fails the lists stops the preview, and is named.
$bad = $base;
$bad['library']['defaults']['reading']['fontSize'] = 999;
$setDraft($bad);
$preview = libraryM4Preview($db, $owner, $T + 8);
mp($preview['confirmation'] === null && str_contains(implode(' ', $preview['blockers']), 'حجم الخط'), 'a bad default blocks the preview');
mprefused(fn () => $publish(''), 'حجم الخط');
$setDraft($base);

// 6. Unrelated content keeps its old path, and an old untouched problem never blocks it.
$plain = $base;
$plain['note'] = 'b';
$setDraft($plain);
mp(libraryM4Areas($plain, $base) === ['other'], 'a change outside the named areas is still a live change (M4-09)');
mprefused(fn () => $publish(''), 'معاينة');
mp(($published()['note'] ?? 'a') !== 'b', 'without the preview nothing went live');
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($published()['note'] === 'b', 'with its preview it publishes');
$old = $published();
$old['library']['defaults']['calendar'] = ['hijriAdjust' => 9];
$db->prepare('UPDATE library SET draft = ?, published = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($old), json_encode($old)]);
$unrelated = $old;
$unrelated['note'] = 'c';
$setDraft($unrelated);
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($published()['note'] === 'c', 'a bad default already live and untouched does not block unrelated content');

// 7. The server table knows the domain, and the coverage row for this batch is bound.
mp(count(array_filter(m4PreviewCoverage(), static fn (array $r): bool => $r['batch'] === '06' && $r['status'] === 'bound')) === 1, 'the coverage table has one bound row for batch 06');
mp(count(array_filter(m4PreviewCoverage(), static fn (array $r): bool => $r['batch'] === '06' && $r['status'] === 'pending')) === 0, 'and no pending row for batch 06');
echo "m4 defaults publish (M4-PRE for REQ-017/018/021/023/024/052): all checks passed\n";
