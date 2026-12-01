<?php
declare(strict_types=1);
// Router for `php -S` in agent_limits_test.php: serves the real serveMcp() against a throwaway SQLite file. Synthetic data only.
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/reports.php';
$db = new PDO('sqlite:' . getenv('AGENT_TEST_DB'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout = 5000');
if (preg_match('#^/mcp/([0-9a-f]{64})$#', (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m) !== 1) {
    http_response_code(404);
    exit;
}
serveMcp($db, $m[1]);
