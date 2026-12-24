<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/academy-text-clean.php';

$failed = 0;
function check(string $lang, string $in, string $want, array $ambiguous = []): void
{
    global $failed;
    $got = academyCleanText($in, $lang, $ambiguous);
    if ($got === $want) return;
    $failed++;
    echo "FAIL [$lang] $in\n  want: $want\n  got:  $got\n";
}

// Citation brackets and parentheses.
check('ar', 'قال تعالى [القلم ٤، E01].', 'قال تعالى [القلم ٤].');
check('ar', 'الحديث [مسلم ٢٥٥٣a، E02، موضع الشاهد].', 'الحديث [مسلم ٢٥٥٣].');
check('ar', 'ما الإسلام؟ [مسلم، 8a].', 'ما الإسلام؟ [مسلم، ٨].');
check('en', 'He said [Sahih Muslim, 8a].', 'He said [Sahih Muslim, 8a].');
check('ar', 'العبادة مقصودة [S05].', 'العبادة مقصودة.');
check('ar', 'فقرة [E01، E02] ثم أخرى', 'فقرة ثم أخرى');
check('en', 'He confirmed it [Al-Bukhari 7257, E05.]', 'He confirmed it [Al-Bukhari 7257.]');
check('en', 'Plain words [E01, original explanation of meaning.]', 'Plain words [original explanation of meaning.]');
check('ar', 'النوافل بعد الأساس (E02). ليس معنى ذلك', 'النوافل بعد الأساس. ليس معنى ذلك');
check('en', 'the report (al-Bukhari 1968, E03). Next', 'the report (al-Bukhari 1968). Next');
check('en', 'Reckoning (E04–E06); Recompense (E07/E09).', 'Reckoning; Recompense.');
check('ar', 'المصدر [البقرة:158، مقتطف، E06]', 'المصدر [البقرة:158، مقتطف]');

check('ar', 'لا نحقق إسناده. (E01–E02). ثم', 'لا نحقق إسناده. ثم');
check('en', 'not a ruling. [E04، E05].', 'not a ruling.');

// Labels, tails and whole sentences made of codes.
check('ar', 'S01 • المصحف، النساء 59 https://quran.ksu.edu.sa/a S02 • الطبري', 'المصحف، النساء 59 https://quran.ksu.edu.sa/a • الطبري');
check('en', 'E01/E02, At-Tur 35 asks what?', 'At-Tur 35 asks what?');
check('en', 'Appearance is not proof. Key X. E06,E08. Correct.', 'Appearance is not proof. Key X. Correct.');
check('en', 'Does not discharge later Hajj. E03.', 'Does not discharge later Hajj.');
check('en', 'E02. The narrative supplies the aim.', 'The narrative supplies the aim.');
check('en', 'End the duty. Evidence: E01/E06', 'End the duty.');
// A block that is nothing but a label stays rather than turning into an empty paragraph.
check('ar', 'المصدر: E01–E11', 'المصدر: E01–E11');
check('ar', 'قرأنا الآية. المصدر: E01–E11', 'قرأنا الآية.');
check('ar', 'التوحيد • E01، E04', 'التوحيد');
check('en', 'Documentation rule | E01–E03', 'Documentation rule');
check('en', 'Term | E03، نزهة النظر', 'Term | نزهة النظر');
check('ar', 'البناء العلمي | العقيدة | INT-AQD-01', 'البناء العلمي | العقيدة');
check('ar', 'FND-AQD-09 | مسودة v1.0 | المستوى التأسيسي', 'مسودة v1.0 | المستوى التأسيسي');
check('ar', 'ADV-ETH-01 — منهج دراسة التزكية', 'منهج دراسة التزكية');

// Left alone: codes a sentence depends on, other identifiers, narration letters, addresses.
check('ar', 'تفصيل الأدلة E01–E11 في ملف الدرس.', 'تفصيل الأدلة E01–E11 في ملف الدرس.');
check('ar', 'البطاقتان B01 وB02 من سندين.', 'البطاقتان B01 وB02 من سندين.');
check('ar', 'متطلب مساعد: INT-QUR-08 (تمييز النص).', 'متطلب مساعد: INT-QUR-08 (تمييز النص).');
check('ar', 'في صحيح مسلم 335c سألت معاذة', 'في صحيح مسلم 335c سألت معاذة');
check('ar', 'رواية [مسلم 2653b]', 'رواية [مسلم 2653b]', ['2653' => ['a' => true, 'b' => true]]);
check('en', 'About 85g pure gold', 'About 85g pure gold');
check('ar', 'https://sunnah.com/muslim:8a', 'https://sunnah.com/muslim:8a');
check('ar', 'E02.', 'E02.');

// Trees: only {ar, en} text changes; ids, evidence and accepted answers stay.
$tree = ['id' => 'FND-AQD-01-E01', 'evidence' => ['FND-AQD-01-E01'], 'acceptedAlternatives' => ['I01' => ['E01']],
    'blocks' => [['text' => ['ar' => 'نص [E01].', 'en' => 'Text (E01).']]]];
$clean = academyCleanTree($tree, []);
$want = $tree;
$want['blocks'][0]['text'] = ['ar' => 'نص.', 'en' => 'Text.'];
if ($clean !== $want) { $failed++; echo "FAIL tree\n"; }
if (academyCleanTree($clean, []) !== $clean) { $failed++; echo "FAIL not idempotent\n"; }

// A paragraph and an answer note that were only codes go; an option stays.
$only = academyCleanTree(['blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'المصدر: E01–E11', 'en' => 'Source: E01–E11']],
        ['type' => 'heading', 'text' => ['ar' => 'عنوان', 'en' => 'Title']]],
    'feedback' => ['I01' => ['correct' => ['ar' => 'E12.', 'en' => 'E12.']]], 'options' => [['text' => ['en' => 'E03']]]], []);
if (count($only['blocks']) !== 1 || $only['blocks'][0]['type'] !== 'heading' || $only['feedback']['I01']['correct'] !== ['ar' => '', 'en' => '']
    || $only['options'][0]['text']['en'] !== 'E03') { $failed++; echo "FAIL code-only texts\n"; }

$numbers = academyAmbiguousNumbers(['ar' => 'مسلم 2653a', 'en' => 'Muslim 2653b', 'x' => 'مسلم 8a']);
if (array_keys($numbers) !== [2653]) { $failed++; echo "FAIL ambiguous numbers\n"; }

echo $failed === 0 ? "academy text clean: ok\n" : "academy text clean: $failed failed\n";
exit($failed === 0 ? 0 : 1);
