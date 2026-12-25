<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';

/* Errors from phones: one line for each kind, nothing that names a person, a limit for one sender, and a solved one comes back only from a newer build. */
putenv('MADAR_M7=1');
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../public-web', FilesystemIterator::SKIP_DOTS)) as $f) mput("$mediaTmp/site/public-web/" . substr(str_replace('\\', '/', $f->getPathname()), strlen(str_replace('\\', '/', __DIR__ . '/../public-web')) + 1), (string) file_get_contents($f->getPathname()));
foreach (['cloud-admin', 'academy-backup', 'publication-admin', 'news-campaigns', 'support', 'agent', 'media-workspace', 'releases', 'ops-admin'] as $f) require_once "$mediaTmp/site/admin/$f.php";
$db = mproject(['schemaVersion' => 1, 'version' => 1, 'library' => ['articles' => []], 'appearance' => ['sections' => defaultSections()]]);
cloudEnsureTables($db); publicationTables($db); opsInboxTables($db); opsTables($db); appErrorTables($db);
$t = 1798000000;
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner']; $editor = ['id' => 3, 'role' => 'editor', 'username' => 'editor'];
$sent = ['type' => 'StateError', 'message' => 'Bad state: someone@example.com 0501234567 محمد', 'where' => 'while building', 'stack' => ['#0 main (package:madar_al_huda/main.dart:1:1)'], 'build' => 13, 'device' => 'samsung SM-A155F', 'android' => 34];
$clean = appErrorClean($sent);
mcheck($clean !== null && !str_contains($clean['message'], '@') && !str_contains($clean['message'], '050') && !str_contains($clean['message'], 'محمد') && $clean['device'] === 'samsung SM-A155F · API 34', 'cleaned: ' . json_encode($clean));
mcheck(appErrorClean(['message' => 'no type']) === null && appErrorClean('text') === null, 'not a report');
$rows = static fn (): array => $db->query('SELECT * FROM app_errors')->fetchAll(PDO::FETCH_ASSOC);

mcheck(appErrorKeep($db, $clean, 'a', $t) && appErrorKeep($db, ['message' => 'other words'] + $clean, 'b', $t + 60), 'kept');
mcheck(count($rows()) === 1 && (int) $rows()[0]['n'] === 2 && $rows()[0]['builds'] === '13', 'one kind, counted twice');
appErrorKeep($db, ['type' => 'RangeError'] + $clean, 'a', $t + 70);
mcheck(count($rows()) === 2, 'another kind');

// ---- One sender cannot fill it
for ($i = 0; $i < APP_ERROR_DAILY_SENDER; $i++) appErrorKeep($db, $clean, 'loud', $t + 100 + $i);
mcheck(!appErrorKeep($db, $clean, 'loud', $t + 200) && appErrorKeep($db, $clean, 'quiet', $t + 200), 'the loud one waits, others do not');
mcheck(appErrorKeep($db, $clean, 'loud', $t + 90000), 'until the next day');

// ---- The inbox hears of it
opsInboxCollect($db, $t + 90100, true, ['app_errors' => opsEventSources()['app_errors']]);
$event = $db->query("SELECT * FROM ops_events WHERE key = 'app_errors'")->fetch(PDO::FETCH_ASSOC);
mcheck($event !== false && $event['state'] === 'open' && $event['subject'] === '2', 'one event for what waits: ' . json_encode($event));

// ---- Solved: an older build keeps it closed, a newer one opens it
$key = $db->query("SELECT key FROM app_errors WHERE type = 'StateError'")->fetchColumn();
$_POST['error'] = $key;
appErrorAction($db, $owner, 'ops_error_done');
appErrorKeep($db, $clean, 'c', $t + 90200);
mcheck(count(appErrorsOpen($db, $t + 90200)) === 1, 'the old build does not open it');
appErrorKeep($db, ['build' => 14] + $clean, 'c', $t + 90300);
mcheck(count(appErrorsOpen($db, $t + 90300)) === 2, 'the newer one does');

// ---- The page
ob_start(); $_GET = []; appErrorsView($db, $owner, $t + 90400); $page = (string) ob_get_clean();
mcheck(str_contains($page, 'StateError') && str_contains($page, 'RangeError') && str_contains($page, 'ops_error_done') && str_contains($page, 'SM-A155F'), 'the owner sees both');
mcheck(!canSee($editor, 'app_errors') && canSee($owner, 'app_errors') && !allowedAction($editor, 'ops_error_done', 'app_errors'), 'only the owner');

// ---- Old ones leave
appErrorKeep($db, ['type' => 'LateError'] + $clean, 'd', $t + 100 * 86400);
mcheck(count($rows()) === 1, 'not seen for 90 days');
echo "app errors: ok\n";
