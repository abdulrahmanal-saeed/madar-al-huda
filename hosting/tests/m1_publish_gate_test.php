<?php
declare(strict_types=1);

/*
 * M4-09: no live change without its preview. For each domain: the state readers get is read before and after, a write
 * without a confirmation leaves it exactly as it was, and the right confirmation then changes it once. Synthetic data.
 */
$media = sys_get_temp_dir() . '/m1g-' . bin2hex(random_bytes(6));
define('ACADEMY_MEDIA_DIR', $media . '/media');
define('ACADEMY_MEDIA_STAGING', $media . '/stage');
const MADAR_ADMIN = true;
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/m1_publish_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/fiqh-admin.php';
require_once __DIR__ . '/../admin/fiqh-public.php';
require_once __DIR__ . '/../admin/hadith-admin.php';
require_once __DIR__ . '/../admin/tafsir-admin.php';
require_once __DIR__ . '/../admin/catalog-admin.php';
require_once __DIR__ . '/../admin/academy-review.php';
require_once __DIR__ . '/../admin/academy-feed.php';
require_once __DIR__ . '/../admin/academy-admin.php';
require_once __DIR__ . '/../admin/review-selection.php';
require_once __DIR__ . '/../admin/content-news.php';
if (!function_exists('e')) { function e(string|int $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } }
if (!function_exists('controls')) { function controls(string $a, ?int $r = null): void { echo '<input type="hidden" name="action" value="' . e($a) . '">'; } }
if (!function_exists('encode')) { function encode(mixed $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); } }

$_SESSION = ['csrf' => 'x', 'user' => 1];
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$second = ['id' => 5, 'role' => 'owner', 'username' => 'second'];
$dump = static fn (PDO $db, string ...$tables): Closure => static fn (): array => array_map(static fn (string $t): array => $db->query("SELECT * FROM $t ORDER BY 1,2,3")->fetchAll(PDO::FETCH_NUM), $tables);

// ---- Fiqh ------------------------------------------------------------------------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER)');
$db->exec("INSERT INTO users VALUES (1,'o','owner',0),(2,'e','editor',0),(3,'r','reviewer',0),(5,'o2','owner',0)");
$seed = json_decode(file_get_contents(__DIR__ . '/../../docs/content/fiqh/seed.json'), true, 64, JSON_THROW_ON_ERROR);
fiqhMigration($db, $seed); fiqhMetadataMigration($db); fiqhReviewMigration($db); fiqhPermissionMigration($db); fiqhDirectMigration($db);
$bi = ['ar' => 'اختبار اصطناعي فقط', 'en' => 'Synthetic test only'];
fiqhSaveMetadata($db, 'source', ['id' => 'test-source', 'title' => $bi, 'author' => $bi, 'sourceType' => 'book', 'edition' => 'synthetic', 'publisher' => 'synthetic', 'license' => 'test only', 'status' => 'draft'], null, 'user:2');
$issue = static function (string $id, int $n, array $text) use ($bi): array {
    $body = ['id' => $id, 'number' => 'FIQH-' . $n, 'slug' => $id, 'categoryId' => 'taharah', 'title' => $text];
    foreach (['summary', 'introduction', 'scope', 'scholarlySummary'] as $key) $body[$key] = $bi;
    $body['evidence'] = [['id' => 'e1', 'type' => 'other', 'text' => $bi, 'explanation' => $bi, 'reference' => $bi, 'sourceIds' => ['test-source']]];
    foreach (FIQH_SCHOOLS as $school) $body['positions'][$school] = ['ruling' => $bi, 'explanation' => $bi, 'reasoning' => $bi, 'sourceReferences' => [['sourceId' => 'test-source', 'locator' => $bi]], 'evidenceIds' => ['e1']];
    foreach (['agreements', 'disagreements', 'reasonsForDifferences'] as $key) $body[$key] = ['applicable' => true, 'entries' => [$bi]];
    return $body;
};
foreach ([['one', 901], ['two', 902], ['three', 903]] as [$id, $n]) fiqhSaveDraft($db, $issue($id, $n, $bi), 0, 'user:2');
$db->exec("INSERT INTO fiqh_settings VALUES ('public_enabled','true')");
$fiqhLive = static fn (): array => array_map(static fn (array $i): array => array_diff_key($i, ['publishedAt' => 1]), json_decode(json_encode(fiqhPublicCatalog($db)), true)['issues']);
$fiqh = static fn (string $action): Closure => static fn (array $post): string => fiqhAdminChange($db, $owner, $action);
$post = ['id' => 'one', 'fiqh_revision' => '1', 'fiqh_review_event' => '0', 'notes' => 'n', 'fiqh_confirm' => 'yes'];
$fiqhWorld = $dump($db, 'fiqh_published', 'fiqh_revisions', 'fiqh_review_events', 'fiqh_events', 'fiqh_categories');
$preview = gDomain($db, 'fiqh publish', $post, $fiqh('fiqh_publish'), $fiqhLive, $fiqhWorld, fn () => fiqhAdminChange($db, $second, 'fiqh_publish'));
g($preview['counts']['starts'] === 1, 'fiqh: one question starts to appear');
// Mixed selection: a stale row is skipped, the preview says so, and only the shown result is applied.
$event = static fn (string $id): int => (int) (fiqhReviewCurrent($db, $id, 1)['id'] ?? 0);
$bulk = ['issues' => ['two|1|' . $event('two'), 'three|9|0'], 'fiqh_confirm' => 'yes'];
$preview = m1gPreview($bulk, $fiqh('fiqh_publish_bulk'));
g(array_keys($preview['changes']) === ['issue:two'] && $preview['outcome'] !== '', 'fiqh bulk: the preview names what goes live and reports the skipped one');
// An item changed after the preview: refused as a whole.
fiqhSaveDraft($db, $issue('two', 902, ['ar' => 'نص تغيّر', 'en' => 'Changed']), 1, 'user:2');
$before = $fiqhLive();
gNo(function () use ($bulk, $preview, $fiqh): void { $_POST = m1gFields($bulk, $preview); $fiqh('fiqh_publish_bulk')($_POST); }, '', 'fiqh bulk: a selected item changed after the preview');
g($fiqhLive() === $before, 'fiqh bulk: refused as a whole');
// Categories are read straight from their table: a rename is live, an unchanged save is not a change.
$row = $db->query("SELECT * FROM fiqh_categories WHERE id = 'taharah'")->fetch(PDO::FETCH_ASSOC);
$stored = json_decode($row['body'], true);
$catPost = static fn (string $title): array => ['kind' => 'category', 'record' => json_encode(array_replace($stored, ['title' => ['ar' => $title, 'en' => 'Purification']]), JSON_UNESCAPED_UNICODE), 'edit_token' => fiqhMetadataToken($row["body"])];
$preview = m1gPreview($catPost('اسم جديد للتصنيف'), $fiqh('fiqh_metadata_save'));
g(isset($preview['changes']['category:taharah']), 'fiqh: renaming a visible category needs a preview');
// Withdrawal.
$ev = static fn (string $id, int $rev): string => (string) (fiqhReviewCurrent($db, $id, $rev)['id'] ?? 0);
$post = ['id' => 'one', 'fiqh_revision' => '1', 'fiqh_review_event' => $ev('one', 1), 'notes' => 'سحب تجريبي', 'fiqh_confirm' => 'yes'];
$preview = gDomain($db, 'fiqh archive', $post, $fiqh('fiqh_archive'), $fiqhLive, $fiqhWorld, fn () => fiqhAdminChange($db, $second, 'fiqh_archive'));
g($preview['counts']['stops'] === 1 && $fiqhLive() === [], 'fiqh: withdrawn');
// The review queue is the same door.
$queue = ['kind' => 'fiqh', 'decision' => 'publish', 'confirmed' => 'yes', 'note' => 'n', 'picked' => ['three|1|' . $event('three')]];
gDomain($db, 'queue fiqh', $queue, fn (array $p): string => reviewSelection($db, $owner, $p), $fiqhLive, $fiqhWorld, fn (array $p): string => reviewSelection($db, $second, $p));

// ---- Hadith ----------------------------------------------------------------------------
$db = hdb();
hlibrary($db);
hadithPackageMigrate($db);
$hLive = static fn (): array => array_map(static fn (array $e): string => $e['hash'], m1HadithLive($db));
$hWorld = $dump($db, 'hadith_items', 'hadith_revisions', 'hadith_events', 'hadith_packages');
$had = static fn (string $action): Closure => static fn (): string => hadithAdminChange($db, $owner, $action);
hadithSave($db, 'hadith', hhadith('mh:new', ['text' => ['ar' => 'نص جديد', 'en' => 'New'], 'entries' => [['bookId' => 'test-book', 'chapterId' => null, 'number' => '3', 'order' => 3, 'edition' => '']]]), 0, 'user:3');
foreach (['submit', 'approve'] as $step) hadithTransition($db, $owner, 'hadith', 'mh:new', $step, 1);
$post = ['kind' => 'hadith', 'id' => 'mh:new', 'revision' => '1', 'hadith_confirm' => 'yes'];
gDomain($db, 'hadith publish', $post, $had('hadith_publish'), $hLive, $hWorld, fn () => hadithAdminChange($db, $second, 'hadith_publish'));
// A private save of a published record leaves readers alone and needs no preview.
$before = $hLive();
$_POST = ['kind' => 'hadith', 'revision' => '1', 'record' => hadithJson(hhadith('mh:new', ['title' => ['ar' => 'عنوان معدل', 'en' => 'Test title'], 'text' => ['ar' => 'نص جديد', 'en' => 'New'], 'entries' => [['bookId' => 'test-book', 'chapterId' => null, 'number' => '3', 'order' => 3, 'edition' => '']]]))];
hadithAdminChange($db, $owner, 'hadith_save');
g($hLive() === $before, 'hadith: saving a new draft of a published record changes nothing for readers');
// Its rollback/withdrawal is live and does not carry the unpublished edit.
$post = ['kind' => 'hadith', 'id' => 'mh:new', 'revision' => '2', 'hadith_confirm' => 'yes'];
$preview = gDomain($db, 'hadith archive', $post, $had('hadith_archive'), $hLive, $hWorld, fn () => hadithAdminChange($db, $second, 'hadith_archive'));
g(!str_contains(json_encode($preview['detail'], JSON_UNESCAPED_UNICODE), 'عنوان معدل'), 'hadith: the unpublished edit is not part of the withdrawal');
// Going back to an older published revision publishes that text again, not an edit somebody left in the draft.
$second2 = hhadith('mh:roll', ['entries' => [['bookId' => 'test-book', 'chapterId' => null, 'number' => '8', 'order' => 8, 'edition' => '']]]);
hpublish($db, 'hadith', ['title' => ['ar' => 'عنوان أول', 'en' => 'First']] + $second2);
$two = hadithSave($db, 'hadith', ['title' => ['ar' => 'عنوان ثان', 'en' => 'Second']] + $second2, 1, 'user:2')['revision'];
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, huser(), 'hadith', 'mh:roll', $step, $two);
hadithSave($db, 'hadith', ['title' => ['ar' => 'تعديل لم يُنشر', 'en' => 'Unpublished']] + $second2, 2, 'user:3');
$post = ['kind' => 'hadith', 'id' => 'mh:roll', 'to_revision' => '1', 'revision' => '3', 'note' => 'n', 'hadith_confirm' => 'yes'];
$preview = gDomain($db, 'hadith rollback', $post, $had('hadith_rollback'), $hLive, $hWorld, fn () => hadithAdminChange($db, $second, 'hadith_rollback'));
g(hadithPublishedBody($db, 'hadith', 'mh:roll')['title']['ar'] === 'عنوان أول', 'hadith rollback: the first text is live again');
g(!str_contains(json_encode($preview['detail'], JSON_UNESCAPED_UNICODE), 'تعديل لم يُنشر'), 'hadith rollback: the unpublished edit is not smuggled in');
// Closing a source licence hides what depends on it: live, so previewed.
$source = hadithSources($db)['test-source'];
$srcRev = (string) hadithItem($db, 'source', 'test-source')['revision'];
$post = ['record' => hadithJson(['redistribution' => 'restricted'] + $source), 'revision' => $srcRev];
$preview = m1gPreview($post, $had('hadith_source_save'));
g($preview['changes'] !== [], 'hadith: a licence change readers feel is previewed');
// A new cover of a published book is a visual change: shown, but no confirmation is offered before M4-13.
$book = hadithPublishedBody($db, 'book', 'test-book');
hadithSave($db, 'book', ['coverUrl' => 'https://example.test/cover.png'] + $book, 1, 'user:3');
foreach (['submit', 'approve'] as $step) hadithTransition($db, $owner, 'book', 'test-book', $step, 2);
$preview = m1gPreview(['kind' => 'book', 'id' => 'test-book', 'revision' => '2', 'hadith_confirm' => 'yes'], $had('hadith_publish'));
g($preview['token'] === null && $preview['publication']['visual'] === true, 'hadith: a new cover stays blocked until its layout is proven');

// ---- Relationships ---------------------------------------------------------------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
relationshipTables($db);
catalogTables($db);
$rel = static function (string $id) use ($db): void {
    $db->prepare("INSERT INTO relationship_records(id,schema_version,source_type,source_id,target_type,target_id,relation_type,created_at,updated_at,created_by,updated_by) VALUES (?,2,'quran_verse','1:1','quran_verse','1:2','thematic',1,1,'t','t')")->execute([$id]);
};
foreach (['r1', 'r2'] as $id) $rel($id);
$rLive = static fn (): array => $db->query("SELECT id FROM relationship_records WHERE publication_status = 'published' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$rWorld = $dump($db, 'relationship_records', 'relationship_revisions', 'relationship_reviews');
$queue = ['kind' => 'relations', 'decision' => 'publish', 'confirmed' => 'yes', 'note' => 'n', 'picked' => ['r1|1']];
gDomain($db, 'queue relations', $queue, fn (array $p): string => reviewSelection($db, $owner, $p), $rLive, $rWorld, fn (array $p): string => reviewSelection($db, $second, $p));
$bulkCall = fn (): string => catalogAdminChange($db, $owner, 'relationships', 'relationship_bulk_publish');
// A draft added after the preview must not slip into the bulk.
$preview = m1gPreview(['confirm_override' => '1'], $bulkCall);
$rel('r3');
gNo(function () use ($preview, $bulkCall): void { $_POST = m1gFields(['confirm_override' => '1'], $preview); $bulkCall(); }, 'المعاينة', 'relations bulk: a draft added after the preview');
g($rLive() === ['r1'], 'relations bulk: nothing slipped in');
// A draft removed and typed again with the same content is a different draft.
$preview = m1gPreview(['confirm_override' => '1'], $bulkCall);
$db->exec("DELETE FROM relationship_records WHERE id = 'r2'");
$rel('r2');
$db->exec("UPDATE relationship_records SET created_at = 2, updated_at = 2 WHERE id = 'r2'");
gNo(function () use ($preview, $bulkCall): void { $_POST = m1gFields(['confirm_override' => '1'], $preview); $bulkCall(); }, 'المعاينة', 'relations bulk: a draft cancelled and typed again');
// A failure after some rows were written.
$db->exec("CREATE TRIGGER g_fail BEFORE UPDATE ON relationship_records WHEN NEW.id = 'r3' AND NEW.publication_status = 'published' AND (SELECT COUNT(*) FROM g_switch) > 0 BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
$db->exec('CREATE TABLE g_switch (x)');
$preview = m1gPreview(['confirm_override' => '1'], $bulkCall);
$db->exec('INSERT INTO g_switch VALUES (1)');
$all = $rWorld();
gNo(function () use ($preview, $bulkCall): void { $_POST = m1gFields(['confirm_override' => '1'], $preview); $bulkCall(); }, 'synthetic failure', 'relations bulk: a failure in the middle');
g($rWorld() === $all && $rLive() === ['r1'], 'relations bulk: no partial write');
$db->exec('DELETE FROM g_switch');
$_POST = m1gFields(['confirm_override' => '1'], $preview);
$bulkCall();
g($rLive() === ['r1', 'r2', 'r3'], 'relations bulk: the same confirmation still works after the failure was taken back');

// ---- Lesson attachments ------------------------------------------------------------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$mp3 = static fn (int $seed): string => "ID3\x04\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00" . chr($seed) . str_repeat("\x00", 413), 6);
$lesson = static fn (string $id): array => ['kind' => 'lesson', 'body' => ['id' => $id, 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]]];
academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 't', 'items' => [$lesson('FND-AQD-01'), $lesson('FND-AQD-02')],
    'media' => [['lessonId' => 'FND-AQD-01', 'language' => 'ar', 'type' => 'audio'], ['lessonId' => 'FND-AQD-02', 'language' => 'ar', 'type' => 'audio']]], 'user:1', true);
academyPublish($db, $owner, 'lesson', 'FND-AQD-01', 1);
$upload = static function (string $slot, int $seed) use ($db, $mp3): string {
    $data = $mp3($seed);
    $up = academyMediaUploadStart($db, 'user:1', $slot, strlen($data), hash('sha256', $data));
    academyMediaUploadChunk($db, 'user:1', $up['uploadId'], 0, $data);
    return $up['uploadId'];
};
$aLive = static fn (): array => [academyMediaForLesson($db, 'FND-AQD-01'), academyRelationsForLesson($db, 'FND-AQD-01')];
$aWorld = static fn (): array => [$dump($db, 'academy_media', 'academy_media_uploads', 'academy_relationships')(), glob($media . '/media/*') ?: []];
$finish = static fn (): array => academyAdminMediaUpload($db, $owner, 'academy_media_finish');
$id = $upload('FND-AQD-01-AR.mp3', 1);
gDomain($db, 'lesson media', ['uploadId' => $id, 'duration' => '9'], $finish, $aLive, $aWorld, fn () => academyAdminMediaUpload($db, $second, 'academy_media_finish'));
g(academyMediaServable($db, 'FND-AQD-01-AR.mp3') !== null, 'lesson media: the file is really served');
// A draft lesson keeps the direct path.
$_POST = ['uploadId' => $upload('FND-AQD-02-AR.mp3', 2), 'duration' => '9'];
g(($finish()['slot'] ?? '') === 'FND-AQD-02-AR.mp3', 'lesson media: a draft lesson needs no preview');
// The other roads to the same slot stop: the storage function and the folder import.
$before = $aLive();
$id = $upload('FND-AQD-01-AR.mp3', 3);
gNo(fn () => academyMediaUploadFinish($db, 'user:1', $id, 9), 'منشور', 'lesson media: the storage function by itself');
@mkdir($media . '/stage', 0700, true);
file_put_contents($media . '/stage/FND-AQD-01-AR.mp3', $mp3(4));
$report = academyMediaImportFolder($db, 'user:1', $media . '/stage', true);
g($report['attached'] === 0 && $report['rejected'] === 1 && $aLive() === $before, 'lesson media: a folder import cannot replace a live file');
// A link of a live lesson.
academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 't2', 'items' => [], 'relationships' => [['from' => 'FND-AQD-01', 'targetType' => 'quran_verse', 'targetRef' => '1:1'], ['from' => 'FND-AQD-02', 'targetType' => 'quran_verse', 'targetRef' => '1:1']]], 'user:1', true);
g($aLive() === $before, 'lesson link: an import does not add a link to a live lesson');
g(academyRelationsForLesson($db, 'FND-AQD-02') !== [], 'lesson link: a draft lesson keeps the old behaviour');
$link = (string) $db->query("SELECT id FROM academy_relationships WHERE from_id = 'FND-AQD-01'")->fetchColumn();
gDomain($db, 'lesson link', ['id' => $link, 'status' => 'resolved', 'note' => 'n'], fn (): string => academyAdminChange($db, $owner, 'academy_relation_set'), $aLive, $aWorld, fn () => academyAdminChange($db, $second, 'academy_relation_set'));

// ---- Notifications ------------------------------------------------------------------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT, revision INTEGER, published TEXT)');
$db->exec("INSERT INTO library VALUES (1, '{}', 4, '{}')");
contentNewsTable($db);
if (!function_exists('library')) { function library(PDO $db): array { return $db->query('SELECT draft, revision, published FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC); } }
$news = ['news_title' => 'عنوان', 'news_body' => 'نص', 'news_route' => '/home', 'news_channel' => 'dev'];
$nLive = static fn (): array => $db->query('SELECT title, body, route, channel FROM content_news')->fetchAll(PDO::FETCH_ASSOC);
gDomain($db, 'notification', $news, fn (): int => m1NewsPublish($db, $owner), $nLive, $nLive, fn () => m1NewsPublish($db, $second));

// ---- The rule itself -----------------------------------------------------------------------
foreach (m4PreviewCoverage() as $row) g($row['status'] === 'bound' || $row['status'] === 'draft-only', 'no unbound row: ' . $row['action']);
g(m4PreviewPublication('someone.new', 'publish', ['renderer' => 'fiqh-publication/1'])['allowed'] === false, 'an unknown domain is refused');
g(m4PreviewPublication('fiqh.publication', 'schedule', ['renderer' => 'fiqh-publication/1'])['allowed'] === false, 'an unknown action is refused');
$bad = m1PublishSpec('someone.new', 'fiqh-publication/1', 'x', 'publish', 'x', ['request' => [], 'form' => [], 'tx' => 'nestedTx',
    'live' => static fn (PDO $db): array => array_map(static fn (array $r): array => m1LiveEntry('t', $r), $db->query('SELECT * FROM library')->fetchAll(PDO::FETCH_ASSOC)),
    'work' => static fn (PDO $db): mixed => $db->exec("UPDATE library SET draft = '[]'")]);
try { m1PublishRun($db, $owner, $bad, []); g(false, 'ran'); } catch (M1PublishPreview $e) { g($e->preview['token'] === null, 'an undescribed domain gets a preview without a confirmation'); }
// A handler whose second run does something else than what was shown (a clock, a random choice, an outside file): all of it is taken back.
$db->exec('CREATE TABLE drift (v TEXT)');
$run = 0;
$drift = m1PublishSpec('fiqh.publication', 'fiqh-publication/1', 'x', 'publish', 'x', ['request' => [], 'form' => [], 'tx' => 'nestedTx',
    'live' => static fn (PDO $db): array => array_map(static fn (array $r): array => m1LiveEntry('t', $r), $db->query('SELECT v FROM drift')->fetchAll(PDO::FETCH_ASSOC)),
    'work' => static function (PDO $db) use (&$run): string { $run++; $db->exec("INSERT INTO drift VALUES ('run $run')"); return 'done'; }]);
$preview = m1gPreview([], static fn (array $p): mixed => m1PublishRun($db, $owner, $drift, $p));
gNo(fn () => m1PublishRun($db, $owner, $drift, m1gFields([], $preview)), 'لا تطابق المعاينة', 'a result different from the preview');
g($db->query('SELECT COUNT(*) FROM drift')->fetchColumn() == 0, 'the different result was rolled back');
g(!m1PublishActive() && !m1PublishIsTrial(), 'the gate leaves no open state');

$wipe = static function (string $path) use (&$wipe): void { foreach (glob($path . '/*') ?: [] as $f) is_dir($f) ? $wipe($f) : unlink($f); @rmdir($path); };
$wipe($media);
echo 'M1 publish gate: ' . gCount() . " checks passed\n";
