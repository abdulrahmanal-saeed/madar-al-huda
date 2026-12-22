<?php
declare(strict_types=1);

/* M4-10 test helpers: a store with core lessons, and short ways to write catalog records as the owner. */

function ctStore(string $dir): PDO
{
    $db = new PDO('sqlite:' . $dir . '/store.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->prepare('INSERT INTO library VALUES (1, ?, 1, NULL)')->execute([json_encode(['app' => ['features' => ['academy' => true]]])]);
    academyMigrate($db);
    foreach (['FND-AQD-01', 'FND-AQD-02'] as $id) {
        academySave($db, 'lesson', ['id' => $id, 'level' => 'FND', 'track' => 'AQD', 'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص', 'en' => 'Text']]]], 0, 'user:9');
        academyPublish($db, CT_OWNER, 'lesson', $id, 1);
    }
    return $db;
}
const CT_OWNER = ['id' => 1, 'role' => 'owner', 'name' => 'o'];

function ctPair(string $ar, string $en): array { return ['ar' => $ar, 'en' => $en]; }
function ctNew(PDO $db, string $kind, string $parent, string $name, array $more = []): string
{
    return academyCatalogSave($db, CT_OWNER, $kind, '', $parent, ['title' => ctPair($name, "EN {$name}")] + $more, 0)['id'];
}
/** Edits some fields of a record as its form would, keeping the rest. */
function ctEdit(PDO $db, string $id, array $change): array
{
    $i = academyCatalogItem($db, $id);
    $b = $i['body'];
    if ($i['kind'] === 'lesson') {
        $b['text'] = ctPair(academyCatalogBlocksText($b['blocks'], 'ar'), academyCatalogBlocksText($b['blocks'], 'en'));
        $b['references'] = implode("\n", $b['references']);
    }
    return academyCatalogSave($db, CT_OWNER, $i['kind'], $id, $i['parent'], $change + $b, $i['revision']);
}
function ctChoice(string $prompt, int $right = 1, array $more = []): array
{
    $options = [];
    foreach (['أول', 'ثان', 'ثالث'] as $n => $text) $options[] = ['text' => ctPair("{$prompt} {$text}", "o{$n}")] + ($n === $right ? ['correct' => '1'] : []);
    return ['type' => 'multiple_choice', 'prompt' => ctPair($prompt, "EN {$prompt}"), 'options' => $options, 'explanation' => ctPair("شرح {$prompt}", '')] + $more;
}
/** A level with one subject, two units of [$perUnit] lessons and the five exam places. */
function ctCurriculum(PDO $db, int $perUnit): array
{
    $c = ['level' => ctNew($db, 'level', '', 'مستوى تجريبي', ['ordered' => '1', 'certificate' => '1'])];
    $c['subject'] = ctNew($db, 'subject', $c['level'], 'مادة تجريبية', ['ordered' => '1']);
    foreach ([1, 2] as $u) {
        $c["unit{$u}"] = ctNew($db, 'unit', $c['subject'], "وحدة {$u}", ['ordered' => '1']);
        for ($n = 1; $n <= $perUnit; $n++) $c['lessons'][] = $c["u{$u}"][] = ctNew($db, 'lesson', $c["unit{$u}"], "درس {$u}-{$n}", ['text' => ctPair("# عنوان\n\nنص الدرس {$u}-{$n}", "# Title\n\nText")]);
    }
    $exam = ['passMark' => 1, 'required' => '1', 'shuffle' => '1'];
    $c['exams'] = ['middle' => ctNew($db, 'exam', $c['unit1'], 'امتحان وسط الوحدة', ['after' => $c['u1'][0]] + $exam), 'unit1' => ctNew($db, 'exam', $c['unit1'], 'امتحان الوحدة 1', $exam),
        'unit2' => ctNew($db, 'exam', $c['unit2'], 'امتحان الوحدة 2', $exam), 'subject' => ctNew($db, 'exam', $c['subject'], 'امتحان المادة', $exam), 'level' => ctNew($db, 'exam', $c['level'], 'امتحان المستوى', $exam)];
    foreach ($c['exams'] as $place => $id) foreach ([1, 2] as $q) academyCatalogAddQuestion($db, CT_OWNER, $id, ctChoice("سؤال {$place} {$q}"));
    academyCatalogState($db, CT_OWNER, $c['level'], 'ready');
    return $c;
}
function ctPublish(PDO $db): string { return m1gRun(['action' => 'academy_cat_publish'], static fn () => academyCatalogPublish($db, CT_OWNER)); }
/** The right answers of an exam in the version it is graded against, or wrong ones. */
function ctAnswers(PDO $db, array $attempt, bool $right): array
{
    $body = academyCatalogContent($db, academyCatalogVersion($db, $attempt['version']), $attempt['examId']);
    $keys = array_column($body['questions'], null, 'id');
    return array_map(static function (array $q) use ($keys, $right): array {
        $key = $keys[$q['id']]['answer'];
        return ['id' => $q['id'], 'answer' => $right ? $key : array_values(array_diff(array_column($q['options'], 'id'), [$key]))[0]];
    }, $attempt['questions']);
}
