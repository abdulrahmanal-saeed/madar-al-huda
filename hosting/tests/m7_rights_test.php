<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-08: the menu by right, over real HTTP: a reviewer and an editor have only their own pages, every one of them opens, and monitoring stays closed to them by the menu, by the address and by its buttons. */
function m7j(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1', 'MADAR_M7=1'] as $e) putenv($e);
$site = new M4Site('m7rights');
$site->enrol();
$db = $site->db();
$say = static fn (string $m): string => $m . ': ' . $site->status . ' ' . $site->location() . ' ' . $site->complaints();

$entry = static fn (string $id): array => ['id' => $id, 'title' => ['ar' => "ذكر $id", 'en' => "Dhikr $id"], 'hadith' => 11];
$draft = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true) + ['reciters' => [['id' => '159', 'ar' => 'قارئ وهمي', 'en' => 'Made up', 'source' => 'made up', 'enabled' => true]], 'duas' => ['forgiveness' => [[2, 286, 286]]],
    'adhkar' => ['daily' => ['entries' => [$entry('a'), $entry('b')], 'groups' => [['id' => 'morning', 'entries' => ['a', 'b']]]], 'merits' => [$entry('m')], 'hisn' => ['chapterTitles' => [['ar' => 'باب', 'en' => 'Chapter']], 'topics' => [['id' => 'home', 'title' => ['ar' => 'الدخول', 'en' => 'Home'], 'chapterIds' => [0], 'hadiths' => [5]]]]]];
$draft['library']['names'] = [['id' => 'n1', 'number' => 1, 'title' => ['ar' => 'اسم', 'en' => 'Name'], 'body' => ['ar' => 'نص', 'en' => 'text'], 'source' => 'https://example.test/1']];
$db->prepare('UPDATE library SET draft = ? WHERE id = 1')->execute([json_encode($draft, JSON_UNESCAPED_UNICODE)]);
$index = static function (string $page): array { preg_match('/<ul id="admin-search-index".*?<\/ul>/s', $page, $m); preg_match_all('/href="\.\/\?([^"]+)"/', $m[0] ?? '', $h); return array_map('html_entity_decode', $h[1]); };
$menu = array_values(array_unique($index($site->get('section=home'))));

// ---- The same menu by right
$forms = ['ops_health' => 'ops_check', 'ops_recovery' => 'ops_drill', 'ops_deploys' => 'ops_deploy_check'];
foreach ($forms as $s => $b) $forms[$s] = M4Site::form($site->get("section=$s"), 'value="' . $b . '"');
$count = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM audit WHERE action IN ('ops_check', 'ops_drill', 'ops_deploy_check')")->fetchColumn();
$walked = [];
foreach (['reviewer', 'editor'] as $role) {
    $db->exec("UPDATE users SET role = '$role' WHERE id = 1");
    $page = $site->get('section=home'); $theirs = array_values(array_unique($index($page)));
    m7j($theirs !== [] && array_diff($theirs, $menu) === [] && count($theirs) < count($menu), "$role: fewer pages, none of their own");
    foreach (['ops_health', 'ops_recovery', 'ops_deploys', 'books', 'users', 'cloud'] as $s) m7j(array_filter($theirs, static fn (string $h): bool => str_starts_with($h, "section=$s")) === [], "$role: $s is not in the menu");
    // What both of them have is opened once.
    foreach (array_diff($theirs, $walked) as $h) { $site->get($h); m7j($site->status === 200, $say("$role: a link of the menu opens: $h")); $walked[] = $h; }
    $n = $count();
    foreach ($forms as $s => $form) { m7j(!str_contains($site->get("section=$s"), 'ops-card'), "$role: $s stays closed by its address"); $site->send(...$form); }
    m7j($count() === $n, "$role: and its buttons do nothing");
}
$db->exec("UPDATE users SET role = 'owner' WHERE id = 1");
$db = null; $site->close();
echo 'm7_rights_test passed: ', count($walked), " pages of other roles open\n";
