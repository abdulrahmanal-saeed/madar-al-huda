<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/academy-import.php';

/* Production ids: review cards are -R<nn>; the legacy -F<nn> spelling maps to the same record. */
function aci2(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);

aci2(academyIdValid('flashcard', 'FND-AQD-01-R01') && academyIdValid('flashcard', 'FND-AQD-01-F01'), 'both spellings valid');
aci2(!academyIdValid('flashcard', 'FND-AQD-01-X01') && !academyIdValid('flashcard', 'FND-AQD-01-R1'), 'other shapes refused');
aci2(academyCanonicalId('flashcard', 'FND-AQD-01-F03') === 'FND-AQD-01-R03', 'F becomes R');
aci2(academyCanonicalId('flashcard', 'FND-AQD-01-R03') === 'FND-AQD-01-R03', 'R unchanged');
aci2(academyCanonicalId('question', 'FND-AQD-01-Q01') === 'FND-AQD-01-Q01', 'other kinds untouched');
aci2(academyKindOf('FND-AQD-01-R02') === 'flashcard' && academyKindOf('FND-AQD-01-F02') === 'flashcard', 'kind of both');
aci2(academyIdAliases('flashcard', 'FND-AQD-01-F02') === ['FND-AQD-01-R02', 'FND-AQD-01-F02'], 'aliases');

$card = fn (string $id) => ['kind' => 'flashcard', 'body' => ['id' => $id, 'front' => ['ar' => 'س', 'en' => 'Q'], 'back' => ['ar' => 'ج', 'en' => 'A']]];
$pkg = fn (array $items) => ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 't', 'items' => $items];
$r1 = academyImport($db, $pkg([$card('FND-AQD-01-F01')]), 'user:1', true);
aci2($r1['created'] === 1, 'legacy spelling imports');
aci2((int) $db->query("SELECT COUNT(*) FROM academy_items WHERE kind='flashcard' AND id='FND-AQD-01-R01'")->fetchColumn() === 1, 'stored as R');
// The same card under either spelling is the same record, never a second one.
$r2 = academyImport($db, $pkg([$card('FND-AQD-01-R01')]), 'user:1', true);
aci2($r2['unchanged'] === 1 && $r2['created'] === 0, 'production spelling is unchanged: ' . json_encode($r2));
$r3 = academyImport($db, $pkg([$card('FND-AQD-01-F01')]), 'user:1', true);
aci2($r3['unchanged'] === 1 && (int) $db->query("SELECT COUNT(*) FROM academy_items WHERE kind='flashcard'")->fetchColumn() === 1, 'no duplicate by spelling');
aci2(academyItem($db, 'flashcard', 'FND-AQD-01-F01')['id'] === 'FND-AQD-01-R01', 'lookup by alias finds it');
aci2(academyItem($db, 'flashcard', 'FND-AQD-01-R01')['parent_id'] === 'FND-AQD-01', 'parent is the lesson');

// A pre-existing legacy row is never silently doubled.
$db->exec("INSERT INTO academy_items(kind,id,level,track,parent_id,revision,status,content_hash,sort_order,updated_at,updated_by) VALUES ('flashcard','FND-AQD-02-F01','FND','AQD','FND-AQD-02',1,'draft','h',1,1,'x')");
$r4 = academyImport($db, $pkg([$card('FND-AQD-02-R01')]), 'user:1', true);
aci2($r4['quarantined'] === 1 && str_contains(json_encode($r4['items']), 'legacy'), 'legacy row blocks a second card');

echo "Academy id tests passed\n";
