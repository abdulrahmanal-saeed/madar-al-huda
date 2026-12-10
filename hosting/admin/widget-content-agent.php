<?php
declare(strict_types=1);

require_once __DIR__ . '/manage.php';

function widgetContentAgentTools(): array
{
    $surfaces = array_keys(WIDGET_CONTENT_SURFACES);
    $fields = [];
    foreach (WIDGET_CONTENT_FIELDS as $field => $limit) {
        $fields[$field] = ['type' => 'string', 'maxLength' => $limit];
    }
    $fields['url']['description'] = 'Optional HTTPS link to the resource.';
    return [
        [
            'name' => 'widget_content_list',
            'description' => 'Read the current draft lists and interval (0 pinned, 24 daily) for the Android home-screen widget and the in-app Home card.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'widget_content_add',
            'description' => 'Append one item to the Android widget, the in-app Home card, or both. Use text_ar or text_en. Keep user-supplied wording and attribution. Confirm the exact text and destination with the owner first. Saves a draft using the existing list order and interval. An identical item already in the list is kept once. Publication follows the standard dashboard flow.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'surface' => ['type' => 'string', 'enum' => [...$surfaces, 'both']],
                    'item' => ['type' => 'object', 'properties' => $fields, 'additionalProperties' => false],
                    'ownerConfirmed' => ['type' => 'boolean'],
                ],
                'required' => ['surface', 'item', 'ownerConfirmed'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true],
        ],
    ];
}

function widgetContentAgentCall(PDO $db, array $key, string $tool, array $args): array
{
    if ($tool === 'widget_content_list') {
        $state = library($db);
        $draft = json_decode($state['draft'], true, 64, JSON_THROW_ON_ERROR);
        $panels = [];
        foreach (WIDGET_CONTENT_SURFACES as $surface => $title) {
            $panels[$surface] = ['title' => $title] + widgetContentSettings($draft, $surface);
        }
        return ['revision' => (int) $state['revision'], 'panels' => $panels];
    }

    $surface = $args['surface'] ?? null;
    if (!is_string($surface) || ($surface !== 'both' && !isset(WIDGET_CONTENT_SURFACES[$surface]))) {
        throw new AgentError('Choose android, home or both for the widget content.');
    }
    if (($args['ownerConfirmed'] ?? false) !== true) {
        throw new AgentError('Confirm the exact widget content and destination with the owner first.');
    }
    $row = $args['item'] ?? null;
    if (!is_array($row) || array_diff_key($row, WIDGET_CONTENT_FIELDS) !== []) {
        throw new AgentError('Pass an item using the supported widget content fields.');
    }
    $surfaces = $surface === 'both' ? array_keys(WIDGET_CONTENT_SURFACES) : [$surface];
    try {
        $item = widgetContentItem($row);
        if ($item === null) throw new AgentError('Pass text_ar or text_en.');
        return locked($db, static function () use ($db, $key, $surfaces, $item): array {
            $state = library($db);
            $draft = json_decode($state['draft'], true, 64, JSON_THROW_ON_ERROR);
            $revision = (int) $state['revision'];
            $added = [];
            $unchanged = [];
            foreach ($surfaces as $surface) {
                $panel = widgetContentSettings($draft, $surface);
                if (in_array($item, $panel['items'], true)) {
                    $unchanged[] = $surface;
                    continue;
                }
                $draft = setWidgetContentPanel($draft, $surface, $panel['interval_hours'], [...$panel['items'], $item]);
                $added[] = $surface;
            }
            if ($added !== []) {
                $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([encode($draft)]);
                audit($db, agentActor($key), 'save', 'widget_content', implode(', ', $added));
                $revision++;
            }
            return ['added' => $added, 'alreadyPresent' => $unchanged, 'revision' => $revision, 'published' => false];
        });
    } catch (InvalidArgumentException $failure) {
        throw new AgentError($failure->getMessage());
    }
}
