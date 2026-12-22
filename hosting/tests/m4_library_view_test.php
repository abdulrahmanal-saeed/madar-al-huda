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
require_once __DIR__ . '/../admin/bulk.php';
require_once __DIR__ . '/../admin/library-m4-admin.php';

/*
 * M4-04: the dashboard page and its actions, run for real against an in-memory library. The three helpers index.php owns
 * (e, controls) are the ones the page needs; they are defined here exactly as index.php defines them.
 */
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void
{
    echo '<input type="hidden" name="action" value="' . e($action) . '">';
    if ($revision !== null) echo '<input type="hidden" name="revision" value="' . e($revision) . '">';
}
function mv(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
set_error_handler(static function (int $no, string $message, string $file, int $line): bool { throw new RuntimeException("PHP warning: $message at $file:$line"); });

$S1 = 'season-' . str_repeat('1', 16);
$file = static fn (string $c): string => 'Library-' . str_repeat($c, 32) . '.mp3';
$ep = static fn (string $id, int $n, string $c): array => ['id' => $id, 'number' => $n, 'title' => ['ar' => 'حلقة ' . $n, 'en' => 'Episode ' . $n], 'media' => ['audio' => ['file' => $file($c), 'bytes' => 2048, 'sha256' => str_repeat($c, 64)]]];
$article = ['id' => 'first', 'categoryId' => 'heart', 'title' => ['ar' => 'ع', 'en' => 'T'], 'description' => ['ar' => 'و', 'en' => 'd'], 'body' => ['ar' => 'ن', 'en' => 'B'], 'references' => ['ar' => 'م', 'en' => 'r'], 'lifecycle' => ['state' => 'approved']];
$payload = ['appearance' => ['sections' => [['id' => 's-seerah', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'السيرة', 'en' => 'Seerah'], 'items' => [], 'contentType' => 'seerah',
    'seasons' => [['id' => $S1, 'title' => ['ar' => 'الأول', 'en' => 'One'], 'episodes' => [$ep('ep-a', 1, 'a'), $ep('ep-b', 2, 'b')]]]]]], 'library' => ['articles' => [$article]]];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($payload), json_encode($payload)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$render = static function (?array $result = null) use ($db, $owner): string { ob_start(); libM4View($db, $owner, $result); return (string) ob_get_clean(); };

// The page renders with nothing pending: the catalog, the article panel and the provider panel are there, in Arabic, with forms.
$html = $render();
foreach (['السلاسل والمواسم والحلقات', 'learning:s-seerah-' . $S1 . ':1', 'name="op" value="aliases"', 'name="op" value="episode_up"', 'معاينة نشر المكتبة', 'مزوّد الحديث', 'hadeethenc', 'معاينة سحب المقال'] as $needle) {
    mv(str_contains($html, $needle), "the page shows: $needle");
}
mv(!str_contains($html, 'm4_token'), 'nothing to confirm yet, so no confirmation is on the page');

// Every action of the page runs through libM4Action.
$_POST = ['id' => 'first', 'mode' => 'withdraw'];
$result = libM4Action($db, $owner, 'lib_article_preview');
mv($result['kind'] === 'article' && strlen($result['preview']['confirmation']['token']) === 48, 'the article preview issues a confirmation');
$html = $render($result);
mv(str_contains($html, 'معاينة سحب المقال') && str_contains($html, 'غير متاح (404)') && str_contains($html, 'name="token" value="' . $result['preview']['confirmation']['token'] . '"'), 'the preview page shows the reading before/after and the confirmation form');
$_POST = ['id' => 'first', 'mode' => 'withdraw', 'token' => $result['preview']['confirmation']['token']];
$done = libM4Action($db, $owner, 'lib_article_apply');
mv(isset($done['notice']) && str_contains($done['notice'], 'سُحب'), 'the confirmed withdrawal runs');
mv(str_contains($render(), 'معاينة استعادة المقال'), 'the page now offers the restoration');
$_POST = ['id' => 'first', 'mode' => 'rollback'];
$back = libM4Action($db, $owner, 'lib_article_preview');
$_POST = ['id' => 'first', 'mode' => 'rollback', 'token' => $back['preview']['confirmation']['token']];
libM4Action($db, $owner, 'lib_article_apply');

// A draft change, a provider choice and the publish preview.
$_POST = ['id' => 'first', 'state' => 'approved', 'not_before' => '2031-01-01T10:30', 'locale_ar' => '1', 'locale_en' => '1', 'fallback_ar' => '1', 'revision' => (string) (int) $db->query('SELECT revision FROM library')->fetchColumn()];
mv(str_contains(libM4Action($db, $owner, 'lib_article_draft')['notice'], 'المسودة'), 'the lifecycle draft is saved');
$_POST['not_before'] = 'not a date';
$_POST['revision'] = (string) (int) $db->query('SELECT revision FROM library')->fetchColumn();
try { libM4Action($db, $owner, 'lib_article_draft'); mv(false, 'a bad date was accepted'); } catch (InvalidArgumentException) { }
$_POST = ['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'use_cached' => '1', 'revision' => (string) (int) $db->query('SELECT revision FROM library')->fetchColumn()];
libM4Action($db, $owner, 'lib_provider_save');
$_POST = ['primary' => 'https://free.example/api', 'secondary' => '', 'revision' => (string) (int) $db->query('SELECT revision FROM library')->fetchColumn()];
try { libM4Action($db, $owner, 'lib_provider_save'); mv(false, 'a free address was accepted'); } catch (InvalidArgumentException) { }
$_POST = [];
$pub = libM4Action($db, $owner, 'lib_publish_preview');
$html = $render($pub);
mv($pub['kind'] === 'publish' && in_array('provider', $pub['preview']['areas'], true) && in_array('articles', $pub['preview']['areas'], true), 'the publish preview sees the provider and the article change');
foreach (['معاينة نشر المكتبة', 'name="m4_token"', 'hadeethenc.com', 'نعم، انشر المكتبة بما رأيته', 'يُسمح من'] as $needle) mv(str_contains($html, $needle), "the publish preview shows: $needle");
$_POST = ['token' => $pub['preview']['confirmation']['token']];
mv(str_contains(libM4Action($db, $owner, 'lib_cancel')['notice'], 'أُلغيت'), 'cancelling');
try { libraryM4Gate($db, $owner, $pub['preview']['confirmation']['token'], json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true), json_decode((string) $db->query('SELECT published FROM library')->fetchColumn(), true), $pub['preview']['revision']); mv(false, 'a cancelled confirmation published'); } catch (InvalidArgumentException) { }
$_POST = ['id' => 'first', 'mode' => 'withdraw'];
try { libM4Action($db, $owner, 'unknown'); mv(false, 'unknown action'); } catch (InvalidArgumentException) { }

// The legacy story buttons start a preview instead of moving files; the keys come from the file name.
mv(libM4StoryKey('Madar-Idris-007.mp3') === 'Idris-007' && libM4StoryKey('0123456789abcdef--Madar-Idris-007.mp4') === 'Idris-007' && libM4StoryKey('../Madar-Idris-007.mp3') === null, 'story keys come from file names');
mv(libM4Handles('archive_story') && libM4Handles('restore_stories') && !libM4Handles('save'), 'the legacy story actions are routed to the preview');
$source = (string) file_get_contents(__DIR__ . '/../admin/index.php');
mv(strpos($source, 'libM4Handles($action)') < strpos($source, "isset(CONFIRMATIONS[\$action])"), 'the preview branch runs before the old confirm-and-move branch');
mv(!str_contains((string) file_get_contents(__DIR__ . '/../admin/governance.php'), "'lib_article_apply' => ['editor']"), 'the withdrawal is not an editor action');
mv(ACTION_ROLES['lib_article_apply'] === ['owner'] && ACTION_ROLES['lib_provider_save'] === ['owner'] && ACTION_ROLES['lib_publish_preview'] === ['owner'] && isset(AUDIT_ACTIONS['lib_story_apply']) && in_array('library_catalog', OWNER_SECTIONS, true), 'owner-only actions, audit labels and the owner-only section are registered');

echo "m4 library view and actions: all checks passed\n";
