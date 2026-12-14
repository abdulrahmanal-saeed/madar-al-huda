<?php
declare(strict_types=1);
// Fixtures for the relationship export/pagination tests. Synthetic ids and
// placeholder text only; no religious text is real and no production count is assumed.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/catalog-agent.php';
require_once __DIR__ . '/../admin/relationships-v2.php';
require_once __DIR__ . '/../admin/agent-limits.php';
require_once __DIR__ . '/../tools/relationships-export.php';

function rcheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

/** One universal row written straight to the store (the engine's validation is not under test here). */
function rinsert(PDO $db, string $sourceType, string $sourceId, string $targetType, string $targetId, string $relationType, array $extra = []): string
{
    relationshipTables($db);
    $id = relationshipId($sourceType, $sourceId, $targetType, $targetId, $relationType);
    $row = $extra + ['id' => $id, 'schema_version' => 2, 'source_type' => $sourceType, 'source_id' => $sourceId,
        'target_type' => $targetType, 'target_id' => $targetId, 'relation_type' => $relationType, 'description_ar' => 'وصف تجريبي',
        'description_en' => 'Fixture description', 'evidence' => '[{"sourceId":"test-source","reference":"ref","note":{"ar":"","en":""}}]',
        'publication_status' => 'draft', 'origin' => 'mcp', 'created_at' => 1000, 'updated_at' => 1000, 'created_by' => 'test', 'updated_by' => 'test'];
    $db->prepare('INSERT INTO relationship_records (' . implode(', ', array_keys($row)) . ') VALUES ('
        . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    return $row['id'];
}

/**
 * More universal rows than the old 1000-row window, plus both legacy stores.
 * @return array{universal: int, hadith: int, academy: int, total: int, supporting: int, tafsirDua: int}
 */
function rfixtures(PDO $db, int $supporting = 1180, int $tafsirDua = 181, int $other = 120): array
{
    $db->beginTransaction();
    for ($i = 0; $i < $supporting; $i++) {
        $dua = $i < $tafsirDua;
        rinsert($db, $dua ? 'tafsir' : 'hadith', 'fx-source-' . $i, $dua ? 'dua' : 'quran_verse', 'fx-target-' . $i, 'supporting_evidence',
            ['publication_status' => $i % 3 === 0 ? 'published' : ($i % 50 === 1 ? 'archived' : 'draft')]);
    }
    for ($i = 0; $i < $other; $i++) rinsert($db, 'article', 'fx-article-' . $i, 'name_of_allah', 'fx-name-' . $i, 'thematic');
    $db->commit();
    foreach (['hadeethenc:9001' => '2:255', 'mh:test-2' => '2:256'] as $hadith => $verse) {
        $legacy = ['id' => hadithRelationshipId($hadith, 'quran_verse', $verse, 'supporting_evidence'),
            'sourceHadithId' => $hadith, 'targetType' => 'quran_verse', 'targetId' => $verse, 'relationType' => 'supporting_evidence',
            'description' => ['ar' => 'دليل', 'en' => 'Evidence'], 'evidence' => [['sourceId' => 'test-source', 'reference' => 'مرجع', 'note' => ['ar' => '', 'en' => '']]]];
        hadithSave($db, 'relationship', $legacy, 0, 'user:1');
    }
    $db->exec('CREATE TABLE IF NOT EXISTS academy_relationships (id INTEGER PRIMARY KEY, from_id TEXT, target_type TEXT, target_ref TEXT, status TEXT)');
    $db->exec("INSERT INTO academy_relationships (from_id, target_type, target_ref, status) VALUES ('lesson-1','article','article-1','resolved'), ('lesson-2','quran_verse','2:255','unresolved')");
    relationshipCacheClear($db);
    return ['universal' => $supporting + $other, 'hadith' => 2, 'academy' => 2, 'total' => $supporting + $other + 4,
        'supporting' => $supporting + 2, 'tafsirDua' => $tafsirDua];
}

function rdb(): PDO
{
    $db = hdb();
    hlibrary($db);
    return $db;
}

function rcall(PDO $db, string $tool, array $args = []): array
{
    return catalogAgentCall($db, ['id' => 7, 'label' => 'test'], $tool, $args);
}

/** The connector as the CLI sees it: the real tool, encoded and decoded exactly like a JSON-RPC answer. */
function rwire(PDO $db): callable
{
    return static function (array $arguments) use ($db): object {
        try {
            $result = agentToolResult(rcall($db, 'relationships_export', json_decode(json_encode($arguments), true)));
        } catch (AgentError | InvalidArgumentException $error) {
            $result = ['content' => [['type' => 'text', 'text' => $error->getMessage()]], 'isError' => true];
        }
        return exportReadResponse(200, [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    };
}

/** Everything the export must leave exactly as it was. */
function rfingerprint(PDO $db): string
{
    $hash = hash_init('sha256');
    foreach (['relationship_records', 'relationship_revisions', 'relationship_reviews', 'hadith_items', 'hadith_revisions', 'academy_relationships'] as $table) {
        hash_update($hash, $table . json_encode($db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC)));
    }
    return hash_final($hash);
}

function rfolder(): string
{
    $path = sys_get_temp_dir() . '/madar-rx-' . bin2hex(random_bytes(6));
    mkdir($path, 0700, true);
    register_shutdown_function(static function () use ($path): void {
        foreach (glob($path . '/*') ?: [] as $file) @unlink($file);
        @rmdir($path);
    });
    return $path;
}

/** @return string the code the refusal carried */
function rrefused(callable $work): string
{
    try {
        $work();
    } catch (ExportRefused | ExportRetry $failure) {
        return $failure->kind;
    } catch (AgentError | InvalidArgumentException $failure) {
        return explode(':', $failure->getMessage())[0];
    }
    throw new RuntimeException('FAILED: expected a refusal');
}
