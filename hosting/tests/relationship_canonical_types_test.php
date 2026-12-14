<?php
declare(strict_types=1);
// Regression: no write path may create a relationship whose Quran type does not match its id (KG-003). Synthetic data only.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/catalog-admin.php';
require_once __DIR__ . '/../admin/academy-relations.php';

$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute(['{}', '{}']);
hlibrary($db);
$context = ['actor' => 'test', 'keyId' => 1, 'scope' => 'draft_write', 'ownerConfirmed' => true];
$count = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM relationship_records')->fetchColumn();
$record = static fn (string $type, string $id, array $extra = []): array => $extra + ['sourceType' => 'hadith', 'sourceId' => 'hadeethenc:9001',
    'targetType' => $type, 'targetId' => $id, 'relationType' => 'thematic', 'direction' => 'directed', 'description' => ['ar' => 'اختبار', 'en' => 'Test'],
    'evidence' => [['sourceId' => 'test-source', 'reference' => 'entry 1', 'note' => ['ar' => 'سبب', 'en' => 'why']]]];
$payload = static fn (array ...$rows): array => ['schemaVersion' => 2, 'relationships' => $rows];
$codes = static fn (array $check): array => array_column($check['errors'], 'code');
relationshipTables($db);

$bad = [['quran_verse', '2:1-3'], ['quran_verse_range', '2:255'], ['quran_verse', '2:5-5'], ['quran_verse', '02:255'], ['quran_surah', '002'],
    ['quran_verse', 'quran_verse:2:255']];
foreach ($bad as [$type, $id]) {
    $label = $type . ' ' . $id;
    // Single check, as the dashboard form and every batch use it, in both directions of the link.
    hcheck(in_array('INVALID_CANONICAL_TYPE', $codes(relationshipCheck($db, $record($type, $id))), true), 'target refused: ' . $label);
    hcheck(in_array('INVALID_CANONICAL_TYPE', $codes(relationshipCheck($db, $record('hadith', 'hadeethenc:9001', ['sourceType' => $type, 'sourceId' => $id]))), true), 'source refused: ' . $label);
    foreach (['create', 'update'] as $operation) {
        $row = $record($type, $id, $operation === 'update' ? ['expectedRevision' => 1] : []);
        $preview = relationshipRun($db, $payload($row), $operation, $context);
        hcheck(!$preview['valid'], $operation . ' preview is invalid: ' . $label);
        hreject(static fn () => relationshipRun($db, $payload($row), $operation, $context, $preview['confirmation']), 'not valid');
    }
}
// One bad row stops a whole batch.
$mixed = relationshipRun($db, $payload($record('quran_verse', '2:255'), $record('quran_verse', '2:1-3')), 'batch', $context);
hcheck(!$mixed['valid'] && $count() === 0, 'a mixed batch writes nothing');
// Canonical forms still save.
foreach ([['quran_surah', '2'], ['quran_verse', '2:255'], ['quran_verse_range', '2:1-3']] as [$type, $id]) {
    hcheck($codes(relationshipCheck($db, $record($type, $id))) === [], 'canonical accepted: ' . $type . ' ' . $id);
}
// A ruling can point at a range, so the rule does not take that link away.
hcheck($codes(relationshipCheck($db, $record('quran_verse_range', '2:1-3', ['relationType' => 'fiqh_ruling']))) === [], 'fiqh_ruling accepts a range');

// Import package: the bad row is reported and not stored.
$package = ['schemaVersion' => CATALOG_IMPORT_SCHEMA_VERSION, 'newRelationships' => [$record('quran_verse', '2:1-3')]];
$preview = catalogImportRun($db, $package, $context);
hcheck(str_contains(catalogJson($preview), 'INVALID_CANONICAL_TYPE') && $count() === 0, 'the import preview names the problem');

// A row stored before the rule is left exactly as it was.
$old = relationshipCheck($db, $record('quran_verse', '2:1-3'))['record'];
$stored = relationshipStore($db, ['id' => relationshipExpectedId($old)] + $old, 'seed', false);
relationshipRun($db, $payload($record('quran_verse', '2:1-3', ['expectedRevision' => 1, 'description' => ['ar' => 'جديد', 'en' => 'New']])), 'update', $context);
relationshipCacheClear($db);
hcheck(relationshipRow($db, $stored['id']) === $stored, 'the existing row is not modified');

// The academy store only ever held single verses; keep it that way.
hcheck(academyRelationRef('quran_verse', '2:1-3') === null && academyRelationRef('quran_verse', '2:255') === '2:255', 'academy refuses a range');

echo "Canonical Quran relationship type checks passed\n";
