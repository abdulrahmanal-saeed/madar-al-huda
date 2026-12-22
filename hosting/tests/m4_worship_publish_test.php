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
require_once __DIR__ . '/../admin/worship-m4.php';

/*
 * M4-07, M4-PRE for the worship content: a publication that changes the routine's order, an edited dhikr, merit, Hisn topic, supplication
 * or Name, the zakat presets or the new tasbih/khatma defaults needs the library's previewed, single-use confirmation, bound to the draft,
 * the live payload and the dependencies; an edited item also needs its source and an approval of exactly its current text.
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
$entry = static fn (string $id, array $more = []): array => ['id' => $id, 'title' => ['ar' => "ذكر $id", 'en' => "Dhikr $id"]] + $more;
$base = [
    'reciters' => [['id' => '159', 'ar' => 'ماهر المعيقلي', 'en' => 'Maher', 'source' => 'Quran Foundation · MP3Quran', 'enabled' => true]],
    'adhkar' => [
        'daily' => ['entries' => [$entry('a', ['hadith' => 11]), $entry('b', ['hadith' => 12]), $entry('c', ['hadith' => 13])],
            'groups' => [['id' => 'morning', 'entries' => ['a', 'b', 'c']]]],
        'merits' => [$entry('m1', ['hadith' => 7])],
        'hisn' => ['chapterTitles' => [['ar' => 'باب', 'en' => 'Chapter']], 'topics' => [['id' => 'home', 'title' => ['ar' => 'الدخول', 'en' => 'Home'], 'chapterIds' => [0], 'hadiths' => [5]]]],
    ],
    'duas' => ['forgiveness' => [[2, 286, 286]]],
    'library' => ['names' => [['id' => 'n1', 'number' => 1, 'title' => ['ar' => 'الله', 'en' => 'Allah'], 'body' => ['ar' => 'اسم', 'en' => 'name'], 'source' => 'https://example.org/names/1']]],
    'note' => 'a',
];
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
$gold = ['currency' => 'EGP', 'perGram' => '3500', 'unit' => 'gram', 'source' => 'سعر محلي', 'asOf' => '2026-12-01', 'maxAgeDays' => '7'];

// 1. Order, zakat and defaults are drafts: nothing live changes, and the publication needs a confirmation.
$save(static fn (array $p): array => worshipReorder($p, 'group:morning', ['c', 'a', 'b']));
$save(static fn (array $p): array => worshipZakatSet($p, ['basis' => 'silver', 'gold' => $gold]));
$save(static fn (array $p): array => worshipDefaultsSet($p, ['tasbih' => ['goal' => '99'], 'khatma' => ['pagesPerSession' => '10']]));
mp($published() === $base, 'saving changed nothing live');
mp(libraryM4Areas($draftNow(), $base) === ['worship'], 'the worship content is one area of the library publication');
mprefused(fn () => $publish(''), 'معاينة');
mprefused(fn () => $publish(str_repeat('0', 48)), 'غير معروفة');
mp($published() === $base, 'refused publications changed nothing');

// 2. The preview: order and counters, zakat example, sample devices; then the bound confirmation.
$preview = libraryM4Preview($db, $owner, $T);
mp($preview['areas'] === ['worship'] && $preview['blockers'] === [] && $preview['publication']['allowed'] === true && strlen($preview['confirmation']['token'] ?? '') === 48, 'the preview offers one confirmation');
$w = $preview['worship'];
mp($w['order']['groups'][0]['kind'] === 'reordered' && $w['order']['groups'][0]['after'] === ['c', 'a', 'b'] && $w['counters']['keptOnReorder'] === true && $w['items'] === [], 'a pure reorder: no item changes, counters kept');
mp($w['releaseNeeds'] === ['zakat-presets', 'tasbih-khatma-defaults'], 'zakat and defaults need a newer reader; the reorder does not');
mp(array_keys($w['defaults']['personas']) === ['new', 'counter', 'plan', 'same'] && $w['zakat']['example']['basis'] === 'silver', 'sample devices and a zakat example');
mp($preview['parts']['dependencies']['worship']['limits'] === worshipLimits() && $preview['parts']['renderer']['visualChange'] === false, 'the limits are bound as a dependency and nothing is a declared visual change');
mp($published() === $base, 'previewing wrote nothing to the live payload');
mprefused(fn () => $publish($preview['confirmation']['token'], 1), 'تغيّرت');
mp(m4PreviewRevoke($db, 'user:1', $preview['confirmation']['token'], $T + 1) === true, 'the owner cancels');
mprefused(fn () => $publish($preview['confirmation']['token']), 'أُلغيت');
mp($published() === $base, 'cancelling published nothing');
$preview = libraryM4Preview($db, $owner, $T + 2);
$save(static fn (array $p): array => worshipReorder($p, 'merits', ['m1']));   // a harmless second edit, then a real one
$save(static fn (array $p): array => worshipDefaultsSet($p, ['tasbih' => ['goal' => '100'], 'khatma' => ['pagesPerSession' => '10']]));
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
mp($published() === $base, 'a stale preview published nothing');
$preview = libraryM4Preview($db, $owner, $T + 3);
$moved = $base;
$moved['adhkar']['daily']['groups'][] = ['id' => 'evening', 'entries' => ['a']];   // the live routine moved inside the area after the preview
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($moved)]);
mprefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($base)]);
$stranger = libraryM4Preview($db, ['id' => 2], $T + 4);
mprefused(fn () => $publish($stranger['confirmation']['token']), 'مستخدمًا آخر');
$preview = libraryM4Preview($db, $owner, $T + 5);
$publish($preview['confirmation']['token']);
$live = $published();
mp($live['adhkar']['daily']['groups'][0]['entries'] === ['c', 'a', 'b'] && $live['adhkar']['daily']['entries'] === $base['adhkar']['daily']['entries'], 'the reorder is live and the entries are exactly as they were (ids, text, references)');
mp((int) $db->query('SELECT COUNT(*) FROM publications')->fetchColumn() === 1, 'the publication is recorded');
$feed = libraryPublicPayload($db, $live);
mp($feed['library']['worship']['defaults'] === ['khatma' => ['pagesPerSession' => 10], 'tasbih' => ['goal' => 100]] && ($feed['library']['worship']['zakat']['basis'] ?? '') === 'silver' && !isset($feed['library']['worship']['reviews']), 'readers get the presets and defaults, and never the reviews');
mp($feed['adhkar']['daily']['groups'][0]['entries'] === ['c', 'a', 'b'], 'the feed carries the new order');
$again = $live;
$again['adhkar']['daily']['groups'][0]['entries'] = ['a', 'b', 'c'];
$setDraft($again);
mprefused(fn () => $publish($preview['confirmation']['token']), 'استُخدم');
$base = $published();
$setDraft($base);

// 3. An edited item needs its source and an approval of its current text.
$edit = $base;
$edit['adhkar']['daily']['entries'][0]['title']['ar'] = 'ذكر معدَّل';
$setDraft($edit);
$preview = libraryM4Preview($db, $owner, $T + 6);
mp($preview['confirmation'] === null && str_contains(implode(' ', $preview['blockers']), 'غير معتمد') && $preview['worship']['items'][0]['key'] === 'dhikr:a' && $preview['worship']['items'][0]['review'] === 'pending', 'an unapproved edit blocks the preview and is listed');
mprefused(fn () => $publish(''), 'غير معتمد');
$edit = worshipApprove($edit, 'dhikr:a', 'owner', 100);
$setDraft($edit);
$preview = libraryM4Preview($db, $owner, $T + 7);
mp($preview['blockers'] === [] && $preview['worship']['items'][0]['eligible'] === true && $preview['confirmation'] !== null, 'once approved, the preview offers its confirmation');
$edit['adhkar']['daily']['entries'][0]['title']['en'] = 'Edited again';   // edited after the approval
$setDraft($edit);
$stale = libraryM4Preview($db, $owner, $T + 8);
mp($stale['confirmation'] === null && str_contains(implode(' ', $stale['blockers']), 'عُدِّل بعد اعتماده'), 'an edit after the approval blocks again');
$edit = worshipApprove($edit, 'dhikr:a', 'owner', 101);
$setDraft($edit);
$preview = libraryM4Preview($db, $owner, $T + 9);
$publish($preview['confirmation']['token']);
mp($published()['adhkar']['daily']['entries'][0]['title']['en'] === 'Edited again', 'approved text publishes');
$feed = libraryPublicPayload($db, $published());
mp($feed['adhkar']['daily']['entries'][0]['title']['ar'] === 'ذكر معدَّل' && !isset($feed['library']['worship']['reviews']) && !isset($feed['library']['worship']['history']), 'the feed carries the content, not the approvals');
$base = $published();
$setDraft($base);

// 4. References: a bad verse range, a name without an https source, a merit without a source, even when somebody forged an approval.
foreach ([
    'dua range' => static function (array $p): array { $p['duas']['forgiveness'][] = [2, 287, 290]; return $p; },
    'name source' => static function (array $p): array { $p['library']['names'][0]['source'] = 'http://example.org/x'; return $p; },
    'merit source' => static function (array $p): array { $p['adhkar']['merits'][] = $p['adhkar']['merits'][0]; $p['adhkar']['merits'][1] = ['id' => 'm9', 'title' => ['ar' => 'فضيلة', 'en' => 'Merit']]; return $p; },
    'hisn' => static function (array $p): array { $p['adhkar']['hisn']['topics'][0]['chapterIds'] = []; $p['adhkar']['hisn']['topics'][0]['hadiths'] = []; return $p; },
] as $name => $change) {
    $bad = $change($base);
    foreach (worshipChangedItems($bad, $base) as $key => $row) {
        $bad['library']['worship']['reviews'][$key] = ['at' => 1, 'by' => 'owner', 'fp' => worshipFingerprint($row['item'])];   // forged approval
    }
    $setDraft($bad);
    $preview = libraryM4Preview($db, $owner, $T + 10);
    mp($preview['confirmation'] === null && $preview['blockers'] !== [], "$name: a forged approval does not make a bad reference publishable");
    mprefused(fn () => $publish(''), '');
    mp($published() === $base, "$name: nothing was published");
}
$setDraft($base);

// 5. Hisn: restore an earlier approved version, through review, under the same id.
$h = $base;
$h = worshipApprove($h, 'hisn:home', 'owner', 1000);
$h['adhkar']['hisn']['topics'][0]['hadiths'] = [5, 6];
$h = worshipApprove($h, 'hisn:home', 'owner', 2000);
$setDraft($h);
$preview = libraryM4Preview($db, $owner, $T + 11);
$publish($preview['confirmation']['token']);
mp($published()['adhkar']['hisn']['topics'][0]['hadiths'] === [5, 6], 'the second version is live');
$fp1 = worshipHisnHistory($draftNow(), 'home')[1]['fp'];
$save(static fn (array $p): array => worshipHisnRestore($p, 'home', $fp1));
mp($draftNow()['adhkar']['hisn']['topics'][0]['id'] === 'home' && $draftNow()['adhkar']['hisn']['topics'][0]['hadiths'] === [5], 'restored under the same id');
$preview = libraryM4Preview($db, $owner, $T + 12);
mp($preview['confirmation'] === null && str_contains(implode(' ', $preview['blockers']), 'غير معتمد'), 'the restored version cannot be published until it is approved');
$save(static fn (array $p): array => worshipApprove($p, 'hisn:home', 'owner', 3000));
$preview = libraryM4Preview($db, $owner, $T + 13);
mp($preview['blockers'] === [] && $preview['confirmation'] !== null, 'after the review it can');
$publish($preview['confirmation']['token']);
mp($published()['adhkar']['hisn']['topics'][0]['hadiths'] === [5] && $published()['adhkar']['hisn']['topics'][0]['id'] === 'home', 'and goes live under the same id');
$base = $published();
$setDraft($base);

// 6. Unrelated content keeps its old path, and an old untouched problem never blocks it.
$plain = $base;
$plain['note'] = 'b';
$setDraft($plain);
mp(libraryM4Areas($plain, $base) === ['other'], 'a change outside the areas is a live change too (M4-09)');
mprefused(fn () => $publish(''), 'معاينة');
mp(($published()['note'] ?? '') !== 'b', 'without the preview nothing went live');
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($published()['note'] === 'b', 'with its preview it publishes');
$old = $published();
unset($old['adhkar']['daily']['entries'][1]['hadith']);
$db->prepare('UPDATE library SET draft = ?, published = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($old), json_encode($old)]);
$unrelated = $old;
$unrelated['note'] = 'c';
$setDraft($unrelated);
$publish(libraryM4Preview($db, $owner)['confirmation']['token']);
mp($published()['note'] === 'c', 'an item already live without a source, untouched, does not block unrelated content');

// 7. The server table knows the batch, and the coverage row is bound.
mp(count(array_filter(m4PreviewCoverage(), static fn (array $r): bool => $r['batch'] === '07' && $r['status'] === 'bound')) === 1, 'the coverage table has one bound row for batch 07');
mp(count(array_filter(m4PreviewCoverage(), static fn (array $r): bool => $r['status'] === 'pending')) <= 1, 'at most the acceptance batch is left pending');
echo "m4 worship publish (M4-PRE for REQ-025/026/027/028/029/030): all checks passed\n";
