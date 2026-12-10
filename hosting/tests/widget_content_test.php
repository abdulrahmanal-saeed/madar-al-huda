<?php
declare(strict_types=1);

require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';

function widgetCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function savePanel(array $draft, string $surface, string $mode, array $items): array
{
    $_POST = ['widget_surface' => $surface, 'widget_mode' => $mode];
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
$draft = savePanel($draft, 'android', 'daily', [
    ['text_ar' => 'عنصر تجريبي', 'source_ar' => 'مصدر تجريبي'],
    ['text_en' => 'Another example', 'url' => 'https://example.com/resource'],
    [],
]);
$draft = savePanel($draft, 'home', 'fixed', [['text_en' => 'Home example']]);
$android = widgetContentSettings($draft, 'android');
widgetCheck($android['mode'] === 'daily' && count($android['items']) === 2, 'Blank rows are omitted.');
widgetCheck($android['items'][1]['url'] === 'https://example.com/resource', 'An HTTPS link is saved.');
widgetCheck(widgetContentSettings($draft, 'home')['items'][0]['text_en'] === 'Home example', 'Placements are independent.');
widgetCheck($draft['app']['features']['academy'] === true, 'Other app fields survive a widget save.');

$_POST = ['academy_enabled' => '1'];
$updated = changeAppSettings($draft, []);
widgetCheck($updated['app']['widget_content'] === $draft['app']['widget_content'], 'Other settings retain widget content.');
$updated = savePanel($updated, 'home', 'fixed', []);
widgetCheck(widgetContentSettings($updated, 'home')['items'] === [], 'Clearing a placement restores its default.');
widgetCheck(widgetContentSettings($updated, 'android') === $android, 'Clearing Home leaves Android intact.');

foreach (['javascript:alert(1)', 'http://example.com', 'https://user:pass@example.com/'] as $url) {
    try {
        savePanel($draft, 'home', 'fixed', [['text_en' => 'Fixture', 'url' => $url]]);
        throw new RuntimeException('An invalid link was accepted.');
    } catch (InvalidArgumentException) {
        // The draft was never changed.
    }
}

echo "Widget content tests passed\n";
