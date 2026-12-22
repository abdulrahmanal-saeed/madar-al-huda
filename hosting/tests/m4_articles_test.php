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
require_once __DIR__ . '/../admin/articles-public.php';
require_once __DIR__ . '/../admin/articles-m4.php';

/*
 * M4-04, REQ-035: the life of an article.
 *   1 legacy rows are unchanged                 4 withdrawal and restoration (preview, binding, single use, per article)
 *   2 before / at / after the embargo date      5 the shipped feed shape and newer readers' fields
 *   3 a translation or the original withdrawn   6 nothing withdrawn or draft is ever served, even from the stored copy
 */
function ma(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function marefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}

$T = 1_800_000_000;                  // the embargo date used below
$article = static fn (string $id, array $life = null, array $more = []): array => $more + ['id' => $id, 'categoryId' => 'heart',
    'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id], 'description' => ['ar' => 'وصف', 'en' => 'Description'],
    'body' => ['ar' => 'نص ' . $id, 'en' => 'Body ' . $id], 'references' => ['ar' => 'مرجع', 'en' => 'Reference']]
    + ($life === null ? [] : ['lifecycle' => $life]);

// --- 1. A row with no lifecycle behaves exactly as before ----------------------------------------------------------------------------------
$legacy = $article('legacy');
ma(articleLifecycleOf($legacy)['legacy'] === true && articleLifecycleOf($legacy)['state'] === 'approved', 'a legacy article is approved');
ma(articleFeedRow($legacy, 0) === $legacy && articleFeedRow($legacy, PHP_INT_MAX) === $legacy, 'a legacy row reaches the feed unchanged at any time');
ma(articleLocaleView($legacy, 'en', 5)['fallback'] === false, 'a legacy row has both languages');
$plainPayload = ['library' => ['articles' => [$legacy]]];
ma(articleVisiblePayload($plainPayload, 1)['library']['articles'] === [$legacy], 'the visible payload of legacy rows equals the old behaviour');
marefused(fn () => articleLifecycleValidate(['state' => 'live']), 'state');
marefused(fn () => articleLifecycleValidate(['state' => 'approved', 'notBefore' => '2030']), 'notBefore');
marefused(fn () => articleLifecycleValidate(['state' => 'approved', 'fallback' => ['fr']]), 'fallback');
marefused(fn () => articleLifecycleValidate(['state' => 'approved', 'url' => 'https://x.invalid']), 'lifecycle');
marefused(fn () => articleValidate($article('x', ['state' => 'approved', 'locales' => ['ar' => true, 'en' => 'yes']]), articleCategories([]), true), 'locales');

// --- 2. Before, at and after the allowed date ----------------------------------------------------------------------------------------------
$timed = $article('timed', ['state' => 'approved', 'notBefore' => $T]);
ma(articleFeedRow($timed, $T - 1) === null, 'one second before the date: not in the feed');
ma(articleLocaleStatus($timed, 'ar', $T - 1)['reason'] === 'embargo', 'before the date the reason is the embargo');
$atRow = articleFeedRow($timed, $T);
ma($atRow !== null && $atRow['locales'] === ['ar', 'en'] && !isset($atRow['lifecycle']) && !isset($atRow['localeFallback']), 'exactly at the date: in the feed, both languages, lifecycle stays private');
ma(articleFeedRow($timed, $T + 86400) !== null, 'after the date: still in the feed');
ma(articleLocaleView($timed, 'ar', $T - 1) === null && articleLocaleView($timed, 'ar', $T) !== null, 'the page is 404 before and shown at the date');
ma(articleVisiblePayload(['library' => ['articles' => [$timed]]], $T - 1)['library']['articles'] === [], 'the visible payload hides the embargoed row');
// An unapproved article is never live, whatever the date.
foreach (['draft', 'review', 'withdrawn'] as $state) {
    ma(articleFeedRow($article('u', ['state' => $state]), PHP_INT_MAX >> 8) === null && !articleIsLive($article('u', ['state' => $state]), $T + 1), "state $state is never in a feed");
}

// --- 3. A translation or the original withdrawn --------------------------------------------------------------------------------------------
$noEn = $article('no-en', ['state' => 'approved', 'locales' => ['ar' => true, 'en' => false], 'fallback' => ['ar']]);
$row = articleFeedRow($noEn, $T);
ma($row['locales'] === ['ar'] && $row['localeFallback'] === ['en' => 'ar'], 'translation withdrawn: the feed says it has Arabic only, and Arabic stands in for English');
ma($row['title']['en'] === $noEn['title']['ar'] && $row['body']['en'] === $noEn['body']['ar'], 'the shipped app still gets two complete languages');
ma(articleLocaleView($noEn, 'ar', $T)['fallback'] === false && articleLocaleView($noEn, 'en', $T) !== null && articleLocaleView($noEn, 'en', $T)['lang'] === 'ar' && articleLocaleView($noEn, 'en', $T)['fallback'] === true,
    'the English page shows the Arabic text as a stand-in (and is flagged so it is not indexed)');
ma(articleLocaleStatus($noEn, 'en', $T)['reason'] === 'locale-off', 'the reason is the language switched off');
// The original withdrawn while the translation stays: Arabic readers do not get English unless the owner allows it.
$noAr = $article('no-ar', ['state' => 'approved', 'locales' => ['ar' => false, 'en' => true], 'fallback' => ['ar']]);
ma(articleFeedRow($noAr, $T) === null, 'original withdrawn, no English stand-in allowed: the shipped app cannot read it, so it is not in the feed');
ma(articleLocaleView($noAr, 'ar', $T) === null && articleLocaleView($noAr, 'en', $T)['fallback'] === false, 'the Arabic page is 404, the English page is the translation itself');
// A lifecycle that does not say who may stand in defaults to Arabic only: English never stands in for an Arabic reader by accident.
$noFallbackKey = $article('no-fallback-key', ['state' => 'approved', 'locales' => ['ar' => false, 'en' => true]]);
ma(articleFeedRow($noFallbackKey, $T) === null && articleLocaleView($noFallbackKey, 'ar', $T) === null, 'with no fallback stated, English does not replace the withdrawn Arabic original');
$allowEn = $article('allow-en', ['state' => 'approved', 'locales' => ['ar' => false, 'en' => true], 'fallback' => ['ar', 'en']]);
$row = articleFeedRow($allowEn, $T);
ma($row !== null && $row['locales'] === ['en'] && $row['localeFallback'] === ['ar' => 'en'] && $row['title']['ar'] === $allowEn['title']['en'], 'the owner may allow English to stand in for Arabic, and then it does');
// The coming release reads an article in one language: it gets the eligible one alone, and never the other's text in its place.
$row = articleFeedRow($noAr, $T, 2);
ma($row !== null && $row['locales'] === ['en'] && !isset($row['localeFallback']) && array_keys($row['title']) === ['en'] && array_keys($row['body']) === ['en'], 'reader 2: the withdrawn original is absent, not replaced');
ma(!str_contains(json_encode($row, JSON_UNESCAPED_UNICODE), $noAr['body']['ar']), 'reader 2: no trace of the withdrawn text');
$row = articleFeedRow($noEn, $T, 2);
ma($row['locales'] === ['ar'] && $row['localeFallback'] === ['en' => 'ar'] && array_keys($row['title']) === ['ar'], 'reader 2: an allowed stand-in is named, not copied under the other language');
ma(articleFeedRow($article('both', ['state' => 'approved']), $T, 2)['locales'] === ['ar', 'en'] && articleFeedRow($legacy, $T, 2) === $legacy, 'reader 2: two languages and a legacy row read as before');
ma(articleFeedRow($article('none', ['state' => 'approved', 'locales' => ['ar' => false, 'en' => false]]), $T, 2) === null && articleFeedRow($timed, $T - 1, 2) === null && articleFeedRow($article('w', ['state' => 'withdrawn']), $T, 2) === null, 'reader 2: nothing eligible, too early or withdrawn is still in no feed');
ma(str_contains(articleM4Reading($noAr, $T)['feed'], 'إصدار التطبيق القادم') && articleM4Reading($noAr, $T)['locales'] === ['en'] && articleM4Reading($noEn, $T)['feed'] === 'ظاهر في التغذية', 'the owner is told which app shows a single-language article');
// A language with no text is not eligible even when switched on.
$empty = $article('empty-en', ['state' => 'approved'], ['body' => ['ar' => 'نص', 'en' => '']]);
ma(articleLocaleStatus($empty, 'en', $T)['reason'] === 'text-missing', 'switched on but empty: not eligible');
marefused(fn () => articleValidate($empty, articleCategories([]), true), 'body');
articleValidate($article('en-off', ['state' => 'approved', 'locales' => ['ar' => true, 'en' => false]], ['body' => ['ar' => 'نص', 'en' => ''], 'title' => ['ar' => 'ع', 'en' => ''], 'references' => ['ar' => 'م', 'en' => '']]), articleCategories([]), true);
// Both languages off, or a withdrawn row edited back to life, is refused.
$draftPayload = ['library' => ['articles' => [$article('a', ['state' => 'draft'])]]];
marefused(fn () => articleLifecycleDraft($draftPayload, 'a', ['locales' => ['ar' => false, 'en' => false]], $T), 'لغة واحدة');
marefused(fn () => articleLifecycleDraft($draftPayload, 'missing', ['state' => 'review'], $T), 'غير موجود');
$approved = articleLifecycleDraft($draftPayload, 'a', ['state' => 'approved', 'notBefore' => $T + 100], $T);
ma(articleLifecycleOf($approved['library']['articles'][0])['state'] === 'approved' && $approved['library']['articles'][0]['updatedAt'] === $T, 'the draft change approves with an embargo date');
marefused(fn () => articleLifecycleDraft($approved, 'a', ['state' => 'approved', 'notBefore' => $T - 90 * 86400], $T), 'الماضي');
$incomplete = ['library' => ['articles' => [['id' => 'inc', 'categoryId' => 'heart', 'title' => ['ar' => 'ع', 'en' => 'T'], 'body' => ['ar' => 'ن', 'en' => ''], 'lifecycle' => ['state' => 'draft']]]]];
marefused(fn () => articleLifecycleDraft($incomplete, 'inc', ['state' => 'approved'], $T), 'body');
$review = articleLifecycleDraft($incomplete, 'inc', ['state' => 'review'], $T);
ma(articleLifecycleOf($review['library']['articles'][0])['state'] === 'review', 'an unfinished article may go to review but not to approval');
// An unfinished draft never blocks a publication of other content: it is not going live.
articleValidatePublication($review, ['library' => ['articles' => []]]);
marefused(fn () => articleValidatePublication(['library' => ['articles' => [['id' => 'inc', 'categoryId' => 'heart', 'title' => ['ar' => 'ع', 'en' => 'T'], 'body' => ['ar' => 'ن', 'en' => '']]]]], ['library' => ['articles' => []]]), 'body');

// --- 4. Withdrawal and restoration, bound to the article ----------------------------------------------------------------------------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$live = $article('live', ['state' => 'approved']);
$other = $article('other', ['state' => 'approved']);
$payload = ['library' => ['articles' => [$live, $other, $legacy]]];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($payload), json_encode($payload)]);
$owner = ['id' => 1, 'role' => 'owner'];
$stored = static fn (): array => json_decode((string) $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn(), true);
$storedDraft = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library WHERE id = 1')->fetchColumn(), true);
$findIn = static fn (array $p, string $id): array => articleM4Find($p, $id) ?? [];

marefused(fn () => articleM4Preview($db, $owner, 'nope', 'withdraw', $T), 'غير منشور');
marefused(fn () => articleM4Preview($db, $owner, 'live', 'rollback', $T), 'ليس مسحوبًا');
$preview = articleM4Preview($db, $owner, 'live', 'withdraw', $T);
ma($preview['publication']['allowed'] === true && is_array($preview['confirmation']) && strlen($preview['confirmation']['token']) === 48, 'a withdrawal preview issues a confirmation');
ma($preview['simulation']['before']['now']['pages']['en'] === 'متاح' && $preview['simulation']['after']['now']['pages']['en'] === 'غير متاح (404)' && $preview['simulation']['after']['now']['feed'] === 'غائب عن التغذية', 'the preview shows the reader before and after');
ma($stored() === $payload, 'previewing changed nothing');
// Nobody else's token, and a token for another article, do nothing.
marefused(fn () => articleM4Apply($db, ['id' => 2], 'live', 'withdraw', $preview['confirmation']['token'], $T + 1));
marefused(fn () => articleM4Apply($db, $owner, 'other', 'withdraw', $preview['confirmation']['token'], $T + 1));
ma($stored() === $payload, 'refused applications changed nothing');
// A change between the preview and the action invalidates the preview.
$payload2 = $payload;
$payload2['library']['articles'][0]['coverImage'] = 'https://example.org/c.png';
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($payload2)]);
marefused(fn () => articleM4Apply($db, $owner, 'live', 'withdraw', $preview['confirmation']['token'], $T + 2));
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($payload)]);
$preview = articleM4Preview($db, $owner, 'live', 'withdraw', $T);
$done = articleM4Apply($db, $owner, 'live', 'withdraw', $preview['confirmation']['token'], $T + 3);
ma($done['lifecycle']['state'] === 'withdrawn' && $done['lifecycle']['withdrawnAt'] === $T + 3 && $done['lifecycle']['previousState'] === 'approved', 'the withdrawal is recorded');
ma(count(articleVisiblePayload($stored(), $T + 4)['library']['articles']) === 2 && articleFeedRow($findIn($stored(), 'live'), $T + 4) === null, 'the withdrawn article is gone from the feed, the others remain');
ma($findIn($stored(), 'live')['body']['ar'] === $live['body']['ar'], 'the text is kept');
ma(articleLifecycleOf($findIn($storedDraft(), 'live'))['state'] === 'withdrawn' && (int) $db->query('SELECT revision FROM library')->fetchColumn() === 2, 'the draft mirrors the withdrawal (so the next publication does not bring it back)');
marefused(fn () => articleM4Apply($db, $owner, 'live', 'withdraw', $preview['confirmation']['token'], $T + 5));   // single use
ma((int) $db->query('SELECT COUNT(*) FROM article_lifecycle_events')->fetchColumn() === 1, 'one event written');
marefused(fn () => articleM4Draft($db, $owner, 'live', ['state' => 'approved'], 2, $T + 6), 'مسحوب');
// Restoration.
$back = articleM4Preview($db, $owner, 'live', 'rollback', $T + 10);
ma($back['simulation']['after']['now']['pages']['ar'] === 'متاح', 'the restoration preview shows the article back');
$restored = articleM4Apply($db, $owner, 'live', 'rollback', $back['confirmation']['token'], $T + 11);
ma($restored['lifecycle']['state'] === 'approved' && !isset($restored['lifecycle']['withdrawnAt']) && articleFeedRow($findIn($stored(), 'live'), $T + 12) !== null, 'the article returns with its saved text');
ma(articleLifecycleOf($findIn($storedDraft(), 'live'))['state'] === 'approved', 'the draft mirrors the restoration');
// Restoring a withdrawn article that has lost text is refused.
$broken = $article('broken', ['state' => 'withdrawn', 'previousState' => 'approved', 'withdrawnAt' => $T], ['body' => ['ar' => '', 'en' => '']]);
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode(['library' => ['articles' => [$broken]]])]);
marefused(fn () => articleM4Preview($db, $owner, 'broken', 'rollback', $T + 20), 'لا يمكن استعادته');
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($payload)]);

// A draft lifecycle change needs the revision the window saw, and writes nothing live.
$rev = (int) $db->query('SELECT revision FROM library')->fetchColumn();
marefused(fn () => articleM4Draft($db, $owner, 'other', ['state' => 'review'], $rev - 1, $T), 'تغيّرت');
$before = $stored();
articleM4Draft($db, $owner, 'other', ['state' => 'approved', 'notBefore' => $T + 5000], $rev, $T);
ma($stored() === $before && articleLifecycleOf($findIn($storedDraft(), 'other'))['notBefore'] === $T + 5000, 'a draft change leaves the live payload untouched');
marefused(fn () => articleM4Draft($db, $owner, 'other', ['state' => 'review'], $rev, $T), 'تغيّرت');   // two windows: the second one is stale

// --- 5. The shipped feed shape and newer readers -------------------------------------------------------------------------------------------
$feedPayload = ['library' => ['articles' => [$legacy, $noEn, $noAr, $timed, $article('gone', ['state' => 'withdrawn'])], 'articleCategories' => articleCategories([])]];
$db2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db2->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db2->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($feedPayload), json_encode($feedPayload)]);
$catalogBefore = articlePublicCatalog($db2, $T - 10);
$catalogAt = articlePublicCatalog($db2, $T);
ma(array_column($catalogBefore['articles'], 'id') === ['legacy', 'no-en'] && array_column($catalogAt['articles'], 'id') === ['legacy', 'no-en', 'timed'], 'the feed lists exactly the eligible articles at each moment');
ma($catalogBefore['contentVersion'] !== $catalogAt['contentVersion'], 'the content version changes when the embargo passes, so caches revalidate');
foreach ($catalogAt['articles'] as $item) {
    ma(!isset($item['lifecycle']), 'the private lifecycle never reaches a feed');
    foreach (['title', 'body', 'references'] as $field) ma(is_string($item[$field]['ar'] ?? null) && trim($item[$field]['ar']) !== '' && is_string($item[$field]['en'] ?? null) && trim($item[$field]['en']) !== '', "the shipped app can read {$item['id']}.$field");
    ma($item['status'] === 'published', 'status published');
}
$byId = array_column($catalogAt['articles'], null, 'id');
ma(!isset($byId['legacy']['locales']) && $byId['no-en']['locales'] === ['ar'], 'legacy rows are byte-for-byte what they were; a single-language row says so');

// --- 6. Withdrawn or draft is never served from the stored copy ----------------------------------------------------------------------------
$stale = ['library' => ['articles' => [$article('live', ['state' => 'withdrawn']), $article('draft', ['state' => 'draft'])], 'articleCategories' => articleCategories([])]];
ma(articleVisiblePayload($stale, $T)['library']['articles'] === [], 'a withdrawn or draft row in a stored payload is never visible');
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($stale)]);
ma(articlePublicCatalog($db, $T + 10)['articles'] === [], 'the public catalog of a stored payload holding only withdrawn or draft rows is empty');

// An agent (MCP import) can never set or change the lifecycle: approval, embargo and withdrawal are the owner's, from the dashboard.
marefused(fn () => articleApply(['library' => ['articles' => []]], [['kind' => 'article', 'operation' => 'create', 'record' => $article('agent', ['state' => 'approved'])]], $T), 'dashboard');
marefused(fn () => articleApply(['library' => ['articles' => [$legacy]]], [['kind' => 'article', 'operation' => 'update', 'record' => ['id' => 'legacy', 'lifecycle' => ['state' => 'withdrawn']]]], $T), 'dashboard');

echo "m4 articles (REQ-035: 1-6): all checks passed\n";
