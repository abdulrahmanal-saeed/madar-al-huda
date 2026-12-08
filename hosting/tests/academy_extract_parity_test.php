<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/academy-extract.php';

/*
 * The PHP extractor must produce exactly what tool/academy/extract_docs.py produces. Cases come from
 * tool/academy/parity_dump.py (synthetic documents). Skipped (with a notice) when python3 is not installed.
 */
function axp(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function axpCanon(mixed $v): mixed
{
    if (!is_array($v)) return $v;
    $v = array_map('axpCanon', $v);
    if ($v !== [] && !array_is_list($v)) ksort($v);
    return $v;
}

$python = trim((string) shell_exec('command -v python3'));
if ($python === '') { echo "Academy extract parity skipped (no python3)\n"; exit(0); }
$raw = shell_exec(escapeshellarg($python) . ' ' . escapeshellarg(__DIR__ . '/../../tool/academy/parity_dump.py'));
$cases = json_decode((string) $raw, true);
axp(is_array($cases) && count($cases) >= 15, 'python produced the cases');

foreach ($cases as $c) {
    $lines = academyDocLines($c['doc']);
    axp(axpCanon($lines) === axpCanon(array_map(static fn(array $l): array => [$l[0], $l[1]], $c['lines'])), "{$c['name']}: document lines differ");
    $lid = $c['lessonId'];
    $e = $c['expected'];
    switch ($c['kind']) {
        case 'quiz':
            [$quiz, $questions, $problems] = academyParseQuiz($lines, $lid);
            $got = ['quiz' => $quiz, 'questions' => $questions, 'problems' => $problems];
            break;
        case 'cards':
            [$cards, $problems] = academyParseFlashcards($lines, $lid);
            $got = ['cards' => $cards, 'problems' => $problems];
            break;
        case 'activity':
            [$a, $un, $problems] = academyParseActivity($lines, $lid);
            $got = ['activity' => $a, 'unparsed' => $un, 'problems' => $problems];
            break;
        case 'evidence':
            [$ev, $un, $problems] = academyParseEvidence($lines, $lid);
            $got = ['evidence' => $ev, 'unparsed' => $un, 'problems' => $problems];
            break;
        case 'activity_generic':
            [$acts, $warns] = axGenericActivities($lines, $lid);
            $got = ['activities' => $acts, 'warnings' => $warns];
            break;
        case 'split':
            $got = ['split' => academySplitBilingualArticle($lines, $lid)];
            break;
        case 'review':
            [$card, $problems] = academyParseReviewLog($lines, $lid);
            $got = ['card' => $card, 'problems' => $problems];
            break;
        default:
            [$title, $blocks] = academyParseArticle($lines, 'ar', $lid);
            $got = ['title' => $title, 'blocks' => $blocks];
    }
    $a = json_encode(axpCanon($got), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $b = json_encode(axpCanon($e), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($a !== $b) {
        file_put_contents('/tmp/axp-php.json', $a);
        file_put_contents('/tmp/axp-py.json', $b);
        axp(false, "{$c['name']}: PHP and Python differ (see /tmp/axp-php.json and /tmp/axp-py.json)");
    }
}

// Tables and nested tabs are read the same way.
$tabbed = ['content' => ['tabs' => [['documentTab' => ['body' => ['content' => [
    ['paragraph' => ['elements' => [['textRun' => ['content' => "A\n"]]], 'paragraphStyle' => ['namedStyleType' => 'HEADING_1']]],
    ['table' => ['tableRows' => [['tableCells' => [
        ['content' => [['paragraph' => ['elements' => [['textRun' => ['content' => "خلية\n"]]]]]]],
        ['content' => [['paragraph' => ['elements' => [['textRun' => ['content' => "cell\n"]]]]]]],
    ]]]]],
]]], 'childTabs' => [['documentTab' => ['body' => ['content' => [
    ['paragraph' => ['elements' => [['textRun' => ['content' => "child\n"]]]]],
]]]]]]]]];
axp(academyDocLines($tabbed) === [['HEADING_1', 'A'], ['TABLE', 'خلية | cell'], ['NORMAL_TEXT', 'child']], 'tables and child tabs');
echo "Academy extract parity tests passed (" . count($cases) . " cases)\n";
