<?php
declare(strict_types=1);
// Prints the machine-readable MCP tool manifest from the running tool registry.
// Usage: php hosting/tools/mcp-v2-manifest.php > docs/mcp/tool-manifest.json
require_once __DIR__ . '/../admin/content.php';
require_once __DIR__ . '/../admin/storage.php';
require_once __DIR__ . '/../admin/agent.php';

$tools = agentTools('dashboard');
$manifest = ['schemaVersion' => 2, 'generatedBy' => 'hosting/tools/mcp-v2-manifest.php',
    'server' => 'Madar Al-Huda MCP', 'toolCount' => count($tools), 'tools' => []];
foreach ($tools as $tool) {
    $manifest['tools'][] = [
        'name' => $tool['name'],
        'description' => $tool['description'],
        'inputSchema' => $tool['inputSchema'],
        'annotations' => $tool['annotations'] ?? [],
        'write' => ($tool['annotations']['readOnlyHint'] ?? false) !== true,
    ];
}
$json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
if (is_string($argv[1] ?? null) && $argv[1] !== '') {
    file_put_contents($argv[1], $json);
} else {
    echo $json;
}
