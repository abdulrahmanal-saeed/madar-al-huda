<?php
declare(strict_types=1);

// «بعد أي صلاة»: which prayers an after-prayer dhikr belongs to, and the order of a group. Synthetic text only.

require __DIR__ . '/../admin/storage.php';
require_once __DIR__ . '/../admin/content.php';
require_once __DIR__ . '/../admin/manage.php';
require_once __DIR__ . '/../admin/agent.php';

function ap(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
}
function apRejects(callable $work, string $what): void
{
    try { $work(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('FAILED: accepted ' . $what);
}

$ayahs = array_fill(0, 114, 286);
$content = ['adhkar' => ['daily' => ['entries' => [['id' => 'one', 'title' => ['ar' => 'أ', 'en' => 'A'], 'wording' => ['ar' => 'نص تجريبي']]],
    'groups' => [['id' => 'after-prayer', 'title' => ['ar' => 'بعد', 'en' => 'After'], 'entries' => ['one']]]], 'merits' => []]];
$save = static function (array $content, string $id, array $more = []) use ($ayahs): array {
    $_POST = ['original' => $id, 'ar' => 'أ', 'en' => 'A', 'wording' => 'نص تجريبي', 'groups' => ['after-prayer']] + $more;
    try { return changeContent($content, $ayahs, 'daily', '', false); } finally { $_POST = []; }
};
$entry = static fn (array $content): array => $content['adhkar']['daily']['entries'][0];

ap(!isset($entry($save($content, 'one'))['prayers']), 'no choice means every prayer');
$some = $save($content, 'one', ['prayers' => ['', 'maghrib', 'fajr']]);
ap($entry($some)['prayers'] === ['fajr', 'maghrib'], 'the choice is kept in the order of the day');
ap($entry($save($some, 'one'))['prayers'] === ['fajr', 'maghrib'], 'an editor that does not send the field leaves it alone');
ap(!isset($entry($save($some, 'one', ['prayers' => ['']]))['prayers']), 'the form with nothing ticked clears it');
ap(!isset($entry($save($some, 'one', ['prayers' => []]))['prayers']), 'the connector clears it with an empty list');
ap(!isset($entry($save($some, 'one', ['prayers' => array_keys(DHIKR_PRAYERS)]))['prayers']), 'all five is the same as none');
apRejects(fn () => $save($content, 'one', ['prayers' => ['duha']]), 'an unknown prayer');
apRejects(fn () => $save($content, 'one', ['prayers' => 'fajr']), 'a value that is not a list');
apRejects(fn () => $save($content, 'one', ['prayers' => [['fajr']]]), 'a nested list');

// The app names the prayers the same way.
$dart = (string) file_get_contents(__DIR__ . '/../../apps/mobile/lib/features/adhkar/data/adhkar_catalog.dart');
preg_match("/static const prayers = \[(.*?)\]/", $dart, $m);
ap(preg_replace('/[\s\']/', '', $m[1] ?? '') === implode(',', array_keys(DHIKR_PRAYERS)), 'the app and the dashboard name the five prayers alike');

// The order of a group: whole, of adhkar that exist, each once.
$pair = $content;
$pair['adhkar']['daily']['entries'][] = ['id' => 'two'] + $entry($content);
$order = static function (array $entries, string $group = 'after-prayer') use ($pair): array {
    $_POST = ['group' => $group, 'title_ar' => 'بعد', 'title_en' => 'After', 'entries' => implode("\n", $entries)];
    try { return changeAdhkarGroups($pair)['adhkar']['daily']; } finally { $_POST = []; }
};
ap($order(['two', 'one'])['groups'][0]['entries'] === ['two', 'one'], 'the order is the one given');
ap(count($order(['two'])['entries']) === 2, 'a dhikr left out of the group stays in the section');
apRejects(fn () => $order(['one', 'missing']), 'a dhikr that does not exist');
apRejects(fn () => $order(['one', 'one']), 'a dhikr twice');
apRejects(fn () => $order([]), 'an empty group');
apRejects(fn () => $order(['one'], 'missing'), 'an unknown group');

// The connector's order tool: listed, a draft write, and offered in restricted mode since its review (m1_connector_tools_test).
$tool = array_column(agentTools('dashboard'), null, 'name')['order_adhkar_group'] ?? null;
ap($tool !== null && $tool['annotations']['readOnlyHint'] === false && m1AgentTool($tool), 'the order tool writes the draft and is offered in restricted mode');
ap(isset(AGENT_FIELDS['daily']['prayers']), 'the connector is told about the field');

echo "adhkar prayers: all checks passed\n";
