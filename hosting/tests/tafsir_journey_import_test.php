<?php
declare(strict_types=1);

require __DIR__ . '/../admin/catalog-agent.php';
require __DIR__ . '/../admin/tafsir-journey-agent.php';

function requireJourney(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function rejectJourney(callable $call, string $expected): void
{
    try {
        $call();
    } catch (InvalidArgumentException|JsonException $error) {
        requireJourney(str_contains($error->getMessage(), $expected), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected failure containing: $expected");
}

function journeyFixture(string $id, bool $allowed, ?int $base = null, string $text = 'Synthetic test fixture'): array
{
    $unit = qtjMushaf()['units']['QTJ-001'] + ['title' => ['ar' => 'اختبار', 'en' => 'Test']];
    $docs = [];
    foreach (range(1, 7) as $kind) {
        $docs[] = ['kind' => $kind, 'documentId' => sprintf('test_document_%02d', $kind),
            'revisionId' => 'test-revision', 'sourceSha256' => hash('sha256', $text),
            'plainText' => $text, 'sections' => [['blocks' => []]]];
    }
    $drafts = catalogJson(['units' => [['unit' => $unit, 'baseRevision' => $base, 'documents' => $docs]]]);
    $audit = catalogJson(['packageId' => $id, 'visibility' => 'private_staging', 'publishAllowed' => false]);
    $manifest = catalogJson(['schemaVersion' => 1, 'packageId' => $id, 'unitIds' => ['QTJ-001'],
        'visibility' => 'private_staging', 'importAllowed' => $allowed, 'publishAllowed' => false,
        'checksums' => ['drafts.json' => hash('sha256', $drafts), 'source-audit.json' => hash('sha256', $audit)]]);
    return [$manifest, $drafts, $audit];
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
[$manifest, $drafts, $audit] = journeyFixture('test-blocked', false);
rejectJourney(fn () => qtjReadImport('{bad', $drafts, $audit), 'Syntax error');
rejectJourney(fn () => qtjReadImport($manifest, $drafts . ' ', $audit), 'checksum failed');
$blocked = qtjReadImport($manifest, $drafts, $audit);
$preview = qtjPreviewImport($db, $blocked, 7, $blocked['digest']);
requireJourney($preview['blocked'] && !isset($preview['confirmation']), 'Flag cannot be bypassed by approving its digest');
rejectJourney(fn () => qtjCommitImport($db, $blocked, 7, 'test', $blocked['digest'], 'token', true), 'blocked');

$package = qtjReadImport(...journeyFixture('test-create', true));
$missingApproval = qtjPreviewImport($db, $package, 7, null);
requireJourney($missingApproval['blocked'] && !isset($missingApproval['confirmation']), 'Requires a trusted digest');
$preview = qtjPreviewImport($db, $package, 7, $package['digest']);
requireJourney($preview['counts']['created'] === 1 && qtjStoredHeads($db) === [], 'Preview predicts create without saving');
$token = $preview['confirmation'];
rejectJourney(fn () => qtjCommitImport($db, $package, 7, 'test', $package['digest'], $token, false), 'blocked');
rejectJourney(fn () => qtjCommitImport($db, $package, 9, 'test', $package['digest'], $token, true), 'TOKEN_MISMATCH');
$other = qtjReadImport(...journeyFixture('test-other', true, null, 'Other synthetic revision'));
rejectJourney(fn () => qtjCommitImport($db, $other, 7, 'test', $other['digest'], $token, true), 'TOKEN_PAYLOAD_MISMATCH');
$attempt = qtjCommitImport($db, $package, 7, 'test', $package['digest'], $token, true);
requireJourney($attempt['saved'] && qtjStoredHeads($db)['QTJ-001']['revision'] === 1, 'First draft revision');
$retry = qtjCommitImport($db, $package, 7, 'test', $package['digest'], $token, true);
requireJourney($retry['replayed'] && qtjStoredHeads($db)['QTJ-001']['revision'] === 1, 'Idempotent retry');
requireJourney(qtjPreviewImport($db, $other, 7, $other['digest'])['counts']['conflicts'] === 1, 'Needs base revision');

$update = qtjReadImport(...journeyFixture('test-update', true, 1, 'Updated synthetic draft'));
$preview = qtjPreviewImport($db, $update, 7, $update['digest']);
$db->exec("CREATE TRIGGER fail_journey_head BEFORE UPDATE ON qtj_unit_heads BEGIN SELECT RAISE(ABORT, 'interrupted'); END");
try {
    qtjCommitImport($db, $update, 7, 'test', $update['digest'], $preview['confirmation'], true);
    throw new RuntimeException('Expected the simulated interruption');
} catch (PDOException $error) {
    requireJourney(str_contains($error->getMessage(), 'interrupted'), $error->getMessage());
}
requireJourney((int) $db->query('SELECT COUNT(*) FROM qtj_unit_revisions')->fetchColumn() === 1, 'Partial changes rolled back');
$db->exec('DROP TRIGGER fail_journey_head');
qtjCommitImport($db, $update, 7, 'test', $update['digest'], $preview['confirmation'], true);
rejectJourney(fn () => qtjRollbackImport($db, $package['digest'], 'test'), 'later Journey draft');
requireJourney(qtjRollbackImport($db, $update['digest'], 'test') === 1, 'Restore previous revision');
requireJourney(qtjStoredHeads($db)['QTJ-001']['revision'] === 1, 'Previous draft restored');
requireJourney(qtjRollbackImport($db, $package['digest'], 'test') === 1, 'Restore empty head');
requireJourney(qtjStoredHeads($db)['QTJ-001']['revision'] === 0, 'Removed only active pointer');
requireJourney((int) $db->query('SELECT COUNT(*) FROM qtj_unit_revisions')->fetchColumn() === 2, 'Preserved audit history');
putenv('MADAR_TAFSIR_JOURNEY_MCP_KEY_IDS');
requireJourney(qtjAgentTools() === [], 'Journey connector tools are absent with the flag disabled');
rejectJourney(fn () => qtjAgentCall($db, ['id' => 7], 'tafsir_journey_get_coverage', []), 'PERMISSION_DENIED');
putenv('MADAR_TAFSIR_JOURNEY_MCP_KEY_IDS=7');
rejectJourney(fn () => qtjAgentCall($db, ['id' => 8], 'tafsir_journey_get_unit', ['id' => 'QTJ-001']), 'PERMISSION_DENIED');
$coverage = qtjAgentCall($db, ['id' => 7], 'tafsir_journey_get_coverage', []);
requireJourney($coverage['coverage']['primaryVerses'] === 6236, 'Scoped connector reads canonical coverage');
$active = qtjAgentCall($db, ['id' => 7], 'tafsir_journey_get_unit', ['id' => 'QTJ-001', 'originalKind' => 2]);
requireJourney($active['draftRevision'] === 0 && !isset($active['original']), 'Rolled-back originals are isolated');
putenv('MADAR_TAFSIR_JOURNEY_MCP_KEY_IDS');
echo "tafsir_journey_import_test passed\n";
