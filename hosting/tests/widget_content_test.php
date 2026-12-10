<?php
declare(strict_types=1);

require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/agent.php';

function widgetCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function savePanel(array $draft, string $surface, string $interval, array $items): array
{
    $_POST = ['widget_surface' => $surface, 'widget_interval_hours' => $interval];
    foreach (WIDGET_CONTENT_FIELDS as $key => $_) {
        $_POST['widget_' . $key] = array_map(static fn ($item) => $item[$key] ?? '', $items);
    }
    return changeWidgetContent($draft);
}

$owner = ['role' => 'owner'];
widgetCheck(allowedAction($owner, 'save', 'widget_content'), 'Owner can save content.');
foreach (['editor', 'reviewer', 'guest'] as $role) {
    widgetCheck(!canSee(['role' => $role], 'widget_content'), "$role cannot open this section.");
    widgetCheck(!allowedAction(['role' => $role], 'save', 'widget_content'), "$role cannot save.");
}

$draft = ['app' => ['features' => ['academy' => true]]];
$draft = savePanel($draft, 'android', '5', [
    ['text_ar' => 'عنصر تجريبي', 'source_ar' => 'مصدر تجريبي'],
    ['text_en' => 'Another example', 'url' => 'https://example.com/resource'],
    [],
]);
$draft = savePanel($draft, 'home', '0', [['text_en' => 'Home example']]);
$android = widgetContentSettings($draft, 'android');
widgetCheck($android['mode'] === 'daily' && count($android['items']) === 2, 'Blank rows are omitted.');
widgetCheck($android['interval_hours'] === 5, 'The selected interval is stored with the legacy mode.');
widgetCheck($android['items'][1]['url'] === 'https://example.com/resource', 'An HTTPS link is saved.');
widgetCheck(widgetContentSettings($draft, 'home')['items'][0]['text_en'] === 'Home example', 'Placements are independent.');
widgetCheck($draft['app']['features']['academy'] === true, 'Other app fields survive a widget save.');

$_POST = ['academy_enabled' => '1'];
$updated = changeAppSettings($draft, []);
widgetCheck($updated['app']['widget_content'] === $draft['app']['widget_content'], 'Other settings retain widget content.');
$updated = savePanel($updated, 'home', '0', []);
widgetCheck(widgetContentSettings($updated, 'home')['items'] === [], 'Clearing a placement restores its default.');
widgetCheck(widgetContentSettings($updated, 'android') === $android, 'Clearing Home leaves Android intact.');

foreach (['javascript:alert(1)', 'http://example.com', 'https://user:pass@example.com/'] as $url) {
    try {
        savePanel($draft, 'home', '0', [['text_en' => 'Fixture', 'url' => $url]]);
        throw new RuntimeException('An invalid link was accepted.');
    } catch (InvalidArgumentException) {
        // The draft was never changed.
    }
}

foreach (['-1', '25', '1.5', 'daily'] as $interval) {
    try {
        savePanel($draft, 'home', $interval, []);
        throw new RuntimeException('An invalid interval was accepted.');
    } catch (InvalidArgumentException) {
    }
}
$legacy = ['app' => ['widget_content' => ['home' => ['mode' => 'daily', 'items' => []]]]];
widgetCheck(widgetContentSettings($legacy, 'home')['interval_hours'] === 24, 'Legacy daily retains midnight rotation.');

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT, revision INTEGER, published TEXT)');
auditTable($db);
$published = encode($draft);
$emptyHome = savePanel($draft, 'home', '2', []);
$db->prepare('INSERT INTO library VALUES (1, ?, 1, ?)')->execute([encode($emptyHome), $published]);
$key = ['id' => 1, 'label' => 'Test connector'];
$tools = array_column(agentTools(), null, 'name');
widgetCheck($tools['widget_content_list']['annotations']['readOnlyHint'], 'MCP lists the draft with a read-only tool.');
widgetCheck(!$tools['widget_content_add']['annotations']['readOnlyHint'], 'MCP scopes addition as a write.');
$args = ['surface' => 'both', 'item' => ['text_ar' => 'نص الويدجت من الشات', 'url' => 'https://example.com/']];
try {
    agentCall($db, $key, 'widget_content_add', $args);
    throw new RuntimeException('An unconfirmed write was accepted.');
} catch (AgentError) {
}
$args['ownerConfirmed'] = true;
$added = agentCall($db, $key, 'widget_content_add', $args);
widgetCheck($added['added'] === ['android', 'home'] && $added['revision'] === 2, 'MCP appends to both in one revision.');
$listed = agentCall($db, $key, 'widget_content_list', [])['panels'];
widgetCheck($listed['android']['interval_hours'] === 5 && count($listed['android']['items']) === 3, 'MCP preserves the Android layout and schedule.');
widgetCheck($listed['home']['interval_hours'] === 2 && count($listed['home']['items']) === 1, 'An empty scheduled Home list can be filled through MCP.');
$repeat = agentCall($db, $key, 'widget_content_add', $args);
widgetCheck($repeat['alreadyPresent'] === ['android', 'home'] && $repeat['revision'] === 2, 'A retry does not duplicate content.');
widgetCheck((int) $db->query("SELECT COUNT(*) FROM audit WHERE section = 'widget_content'")->fetchColumn() === 1, 'Only the successful append is audited.');
widgetCheck(library($db)['published'] === $published, 'MCP cannot publish as part of an add.');

$fullHome = savePanel($draft, 'home', '2', array_map(
    static fn ($n) => ['text_en' => 'Item ' . $n], range(1, WIDGET_CONTENT_LIMIT),
));
$db->prepare('UPDATE library SET draft = ? WHERE id = 1')->execute([encode($fullHome)]);
try {
    agentCall($db, $key, 'widget_content_add', $args);
    throw new RuntimeException('A full destination accepted an item.');
} catch (AgentError) {
}
widgetCheck(library($db)['draft'] === encode($fullHome), 'If one list is full, neither list changes.');

echo "Widget content tests passed\n";
