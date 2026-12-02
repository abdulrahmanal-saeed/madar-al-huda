<?php
declare(strict_types=1);
// Hisn al-Muslim topics keep a stable id: assigned once, never rewritten, identical in the draft and the published copy, and a link written for a
// topic keeps opening that topic after topics are reordered, inserted or deleted. Synthetic data only.
require_once __DIR__ . '/hadith_support.php';

$title = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
$topic = static fn (string $en, array $chapters, ?string $id = null, array $extra = []): array => ($id === null ? [] : ['id' => $id]) + ['title' => $title('عنوان ' . $en, $en), 'chapterIds' => $chapters] + $extra;
$payload = static fn (array $topics): array => ['adhkar' => ['hisn' => ['chapterTitles' => [], 'topics' => $topics], 'merits' => []], 'library' => ['articles' => []]];
$ids = static fn (array $p): array => array_map(static fn (array $t): ?string => $t['id'] ?? null, $p['adhkar']['hisn']['topics']);

// 1. Assignment: existing ids, content and order are preserved; only a missing id is added (first).
$topics = [$topic('Waking', [0, 1], 'daily'), $topic('Home', [2]), $topic('Travel', [3], 'travel', ['hadiths' => [5], 'entries' => [['id' => 'own-1']]]), $topic('Mosque', [4, 5])];
$before = $payload($topics);
$after = hisnTopicsEnsureIds($before);
hcheck($ids($after)[0] === 'daily' && $ids($after)[2] === 'travel', 'existing ids are never rewritten');
hcheck(str_starts_with($ids($after)[1], 'hisn-') && str_starts_with($ids($after)[3], 'hisn-') && $ids($after)[1] !== $ids($after)[3], 'a missing id is assigned, and is unique');
hcheck(array_map(static fn (array $t): array => array_diff_key($t, ['id' => 1]), $after['adhkar']['hisn']['topics']) === array_map(static fn (array $t): array => array_diff_key($t, ['id' => 1]), $topics), 'content, references and order are untouched');
hcheck(array_key_first($after['adhkar']['hisn']['topics'][1]) === 'id', 'the id is written first');
hcheck(hisnTopicsEnsureIds($after) === $after, 'running it again changes nothing');
hcheck($after['adhkar']['merits'] === [] && $after['library'] === $before['library'], 'nothing outside the topics changes');
// Two different topics that would derive the same id still get different ones.
$twins = hisnTopicsEnsureIds($payload([$topic('Same', [1]), $topic('Same', [1])]));
hcheck(count(array_unique($ids($twins))) === 2, 'identical-looking topics get distinct ids');
// A payload without Hisn topics is returned as it is.
hcheck(hisnTopicsEnsureIds(['library' => []]) === ['library' => []], 'no topics, no change');
hcheck(hisnTopicId(['id' => 'daily']) === 'daily' && hisnTopicId(['title' => []]) === null && hisnTopicId(['id' => 'bad id']) === null, 'the id is read as stored, never from a position');

// 2. The one-time migration of the stored library (draft and published agree; idempotent; safe).
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$published = $payload([$topic('Home', [2]), $topic('Waking', [0, 1], 'daily'), $topic('Mosque', [4, 5])]);
// The draft has since been reordered, one topic renamed, and a new one added; none has an id yet except "daily".
$draft = $payload([$topic('Waking', [0, 1], 'daily'), $topic('New topic', [9]), $topic('Mosque (renamed)', [4, 5]), $topic('Home', [2])]);
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 7, ?)')->execute([json_encode($draft, JSON_UNESCAPED_UNICODE), json_encode($published, JSON_UNESCAPED_UNICODE)]);
hisnIdsMigrate($db);
$row = $db->query('SELECT draft, revision, published FROM library')->fetch();
$d = json_decode($row['draft'], true);
$p = json_decode($row['published'], true);
hcheck((int) $row['revision'] === 8, 'the draft revision moves once, so an open editor reloads');
hcheck(!in_array(null, $ids($d), true) && !in_array(null, $ids($p), true), 'every topic of both copies has an id');
$byTitle = static fn (array $payload): array => array_column(array_map(static fn (array $t): array => ['t' => $t['title']['en'], 'id' => $t['id']], $payload['adhkar']['hisn']['topics']), 'id', 't');
hcheck($byTitle($d)['Home'] === $byTitle($p)['Home'] && $byTitle($d)['Waking'] === 'daily' && $byTitle($p)['Waking'] === 'daily', 'the same topic has the same id in the draft and the published copy');
hcheck(array_diff($byTitle($d), ['daily']) === array_unique(array_diff($byTitle($d), ['daily'])), 'ids are unique inside the draft');
hcheck((int) $db->query("SELECT COUNT(*) FROM maintenance WHERE name = 'hisn-topic-ids-v1'")->fetchColumn() === 1, 'the migration is recorded');
$snapshot = $db->query('SELECT draft, revision, published FROM library')->fetch();
hisnIdsMigrate($db);
hcheck($db->query('SELECT draft, revision, published FROM library')->fetch() === $snapshot, 'running it again changes nothing');
// Two processes arriving together (two connections to one file): the work happens once.
$file = tempnam(sys_get_temp_dir(), 'hisn');
$open = static function () use ($file): PDO {
    $c = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $c->exec('PRAGMA busy_timeout = 5000');
    return $c;
};
$one = $open();
$one->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$one->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 3, NULL)')->execute([json_encode($payload([$topic('Home', [2]), $topic('Travel', [3])]), JSON_UNESCAPED_UNICODE)]);
$two = $open();
hisnIdsMigrate($one);
hisnIdsMigrate($two);
hcheck((int) $one->query('SELECT revision FROM library')->fetchColumn() === 4 && (int) $one->query('SELECT COUNT(*) FROM maintenance')->fetchColumn() === 1, 'two connections run the migration once (revision moved once)');
// With the marker lost, a new connection finds every id already present and changes nothing.
$one->exec('DELETE FROM maintenance');
$three = $open();
$draftBefore = $one->query('SELECT draft FROM library')->fetchColumn();
hisnIdsMigrate($three);
hcheck($one->query('SELECT draft FROM library')->fetchColumn() === $draftBefore && (int) $one->query('SELECT revision FROM library')->fetchColumn() === 4, 'ids that exist are never rewritten, even if the migration runs again');
unset($one, $two, $three);
@unlink($file);

// 3. A link keeps opening its topic when topics are reordered, inserted and deleted.
$library = static function (PDO $db, array $published): void {
    $db->exec('DELETE FROM library');
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($published, JSON_UNESCAPED_UNICODE), json_encode($published, JSON_UNESCAPED_UNICODE)]);
};
$stable = hisnTopicsEnsureIds($payload([$topic('Waking', [0]), $topic('Home', [2]), $topic('Mosque', [4]), $topic('Travel', [3])]));
$homeId = $stable['adhkar']['hisn']['topics'][1]['id'];
$resolve = static fn (PDO $db, string $id): array => hadithRelationshipResolver($db)('hisn', $id);
$library($db, $stable);
hcheck($resolve($db, $homeId)['label']['en'] === 'Home' && $resolve($db, $homeId)['published'] === true, 'the topic resolves by its id');
$reordered = $stable;
$reordered['adhkar']['hisn']['topics'] = array_reverse($stable['adhkar']['hisn']['topics']);
$library($db, $reordered);
hcheck($resolve($db, $homeId)['label']['en'] === 'Home', 'after reordering, the id still opens Home');
$inserted = $reordered;
array_unshift($inserted['adhkar']['hisn']['topics'], hisnTopicsEnsureIds($payload([$topic('Brand new', [8])]))['adhkar']['hisn']['topics'][0]);
$library($db, $inserted);
hcheck($resolve($db, $homeId)['label']['en'] === 'Home', 'after inserting a topic before it, the id still opens Home');
$deleted = $inserted;
$deleted['adhkar']['hisn']['topics'] = array_values(array_filter($inserted['adhkar']['hisn']['topics'], static fn (array $t): bool => $t['title']['en'] !== 'Mosque'));
$library($db, $deleted);
hcheck($resolve($db, $homeId)['label']['en'] === 'Home', 'after deleting another topic, the id still opens Home');
$gone = $stable['adhkar']['hisn']['topics'][2]['id'];
hcheck($resolve($db, $gone)['exists'] === false, 'the deleted topic is simply not found (a broken link is reported, never redirected to another topic)');
hcheck($resolve($db, '0')['exists'] === false && $resolve($db, '1')['exists'] === false, 'a position is never an identity');
hcheck(hadithRelationshipTargetId('hisn', '2') === null && hadithRelationshipTargetId('hisn', $homeId) === $homeId, 'a bare number is refused as a Hisn target');
// A link saved for Home is a draft that resolves, and still resolves after the list changed.
hadithSave($db, 'source', hsource(), 0, 'user:1');
hpublish($db, 'topic', ['id' => 'topic-1', 'title' => $title('موضوع', 'Topic'), 'sortOrder' => 1]);
hpublish($db, 'book', hbook('hs-book'));
hpublish($db, 'hadith', hhadith('mh:hs-1', ['entries' => [['bookId' => 'hs-book', 'chapterId' => null, 'number' => '1', 'order' => 1, 'edition' => '']]]));
$record = ['sourceHadithId' => 'mh:hs-1', 'targetType' => 'hisn', 'targetId' => $homeId, 'relationType' => 'excerpt', 'description' => $title('جزء', 'Excerpt'),
    'evidence' => [['sourceId' => 'test-source', 'reference' => 'Ref', 'note' => $title('', '')]]];
$record['id'] = hadithRelationshipId($record['sourceHadithId'], 'hisn', $homeId, 'excerpt');
$library($db, $stable);
hpublish($db, 'relationship', $record);
$library($db, $inserted);
$out = hadithPublishedRelationships($db, ['mh:hs-1'])['mh:hs-1'] ?? [];
hcheck(count($out) === 1 && $out[0]['targetId'] === $homeId && $out[0]['targetLabel']['en'] === 'Home', 'a published link still points at Home after the list was reordered and extended');

// 4. A topic added from the dashboard gets its id when the draft is saved; editing a topic (even its title) keeps its id.
require_once __DIR__ . '/../admin/content.php';
require_once __DIR__ . '/../admin/advanced.php';
$db4 = hdb();
$db4->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db4->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$start = $payload([$topic('Waking', [0], 'daily')]);
$start['adhkar']['hisn']['chapterTitles'] = [$title('باب', 'Chapter'), $title('باب ٢', 'Chapter 2')];
$db4->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, NULL)')->execute([json_encode($start, JSON_UNESCAPED_UNICODE)]);
$topics4 = static fn (): array => json_decode((string) $db4->query('SELECT draft FROM library')->fetchColumn(), true)['adhkar']['hisn']['topics'];
$_POST = ['revision' => '1', 'original' => '', 'ar' => 'موضوع جديد', 'en' => 'A new topic', 'chapters' => '0 1', 'hadiths' => '', 'own_items' => ''];
updateLibrary($db4, 'save', ['ayahCounts' => []], 'hisn', '');
$saved = $topics4();
hcheck(count($saved) === 2 && $saved[0]['id'] === 'daily' && preg_match('/^hisn-[a-f0-9]{10}$/', $saved[1]['id']) === 1, 'a new topic gets a stable id on save; the old one keeps its own');
$newId = $saved[1]['id'];
$_POST = ['revision' => '2', 'original' => $newId, 'ar' => 'عنوان معدّل', 'en' => 'A renamed topic', 'chapters' => '0', 'hadiths' => '', 'own_items' => ''];
updateLibrary($db4, 'save', ['ayahCounts' => []], 'hisn', '');
hcheck($topics4()[1]['id'] === $newId && $topics4()[1]['title']['en'] === 'A renamed topic', 'renaming a topic keeps its id');
$_POST = [];

echo "hisn ids checks passed\n";
