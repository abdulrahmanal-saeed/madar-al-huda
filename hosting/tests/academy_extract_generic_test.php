<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/academy-extract.php';
require_once __DIR__ . '/../admin/academy-model.php';

/*
 * The generic block readers (Phase 3): one reader for quiz and card layouts whose parts are the same but whose
 * line breaks and labels differ. Synthetic wording only; the layouts copy the shapes found in the Drive documents.
 */
function axg(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$doc = static fn(array $texts): array => array_map(static fn(string $t): array => ['NORMAL_TEXT', $t], $texts);
$valid = static function (array $questions): void {
    foreach ($questions as $q) axg(academyValidate('question', $q) === [], "{$q['id']} validates: " . json_encode(academyValidate('question', $q), JSON_UNESCAPED_UNICODE));
};

// 1. Everything on one line: metadata, prompt with an Arabic question mark, `A …; B …; C …`, `Key A.` and a rationale.
$L = 'INT-HAD-01';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    "{$L}-QUIZ | 2 × 1 | نجاح 2/2 بلا تقريب | v0.1",
    'Single choice; stable option IDs A/B/C.',
    'Q01 O1 | recall | E01 | ما الفكرة الأولى؟ What is the first idea? A فكرة أ / idea a; B فكرة ب / idea b; C فكرة ج / idea c. Key A. السبب الأول. First reason.',
    'Q02 O2 | analysis | E02/E04 | ما الإجراء؟ A post says something. What should you do? A تحقق / verify; B انشر / share; C تجاهل / ignore. Key A. لا يكفي العمر. Age alone is not enough.',
    'عند الخطأ راجع الدليل. Review the evidence.',
]), $L);
axg($p === [], 'one-line layout read: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
axg($quiz['passMark'] === 2 && $quiz['questionCount'] === 2, 'pass mark from the header');
axg($qs[0]['prompt'] === ['ar' => 'ما الفكرة الأولى؟', 'en' => 'What is the first idea?'], 'prompt split at the question mark');
axg($qs[1]['prompt']['en'] === 'A post says something. What should you do?' && array_column($qs[1]['options'], 'id') === ['A', 'B', 'C'], 'an English prompt starting with "A" is not an option');
axg($qs[1]['evidence'] === ["{$L}-E02", "{$L}-E04"] && $qs[0]['objective'] === 'O1' && $qs[0]['skill']['ar'] === 'recall', 'metadata');
axg($qs[0]['feedback']['correct'] === ['ar' => 'السبب الأول.', 'en' => 'First reason.'], 'rationale is the correct-answer feedback');
$valid($qs);

// 2. Prompt line, then `a: … b: …` on one line, then `Key a. صواب: … خطأ: … Correct: …`, with a summary key.
$L = 'ADV-AQD-09';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    "{$L}-QUIZ | 2 single-choice questions | v0.1 | one point each; 2/2 passes, no rounding.",
    'Q01 | O1 | understanding | E01/E02. ما المعنى؟ / What is the meaning?',
    'a: الأول / the first. b: الثاني / the second. c: الثالث / the third.',
    'Key a. صواب: حددت. خطأ: راجع. Correct: identified; reread.',
    'Q02 | O2/O3 | application | E04–E06. ما الأنسب؟ / Which fits?',
    'a: هذا / this. b: ذاك / that.',
    'Key b. صواب: نعم. خطأ: لا. Correct: yes.',
    'Full key a,b.',
]), $L);
axg($p === [], 'option-line layout read: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
axg($qs[0]['answer'] === 'a' && count($qs[0]['options']) === 3 && $qs[0]['options'][2]['text'] === ['ar' => 'الثالث', 'en' => 'the third'], 'lowercase ids kept as written');
axg($qs[0]['feedback'] === ['correct' => ['ar' => 'حددت.', 'en' => 'identified; reread.'], 'incorrect' => ['ar' => 'راجع.', 'en' => '']], 'labelled feedback ' . json_encode($qs[0]['feedback'], JSON_UNESCAPED_UNICODE));
axg($qs[1]['evidence'] === ["{$L}-E04", "{$L}-E05", "{$L}-E06"] && $qs[1]['objective'] === 'O2/O3', 'evidence range expanded');
$valid($qs);
// The same document with a summary key that disagrees is refused, not corrected.
[, , $p] = axGenericQuiz($doc(["{$L}-QUIZ | 2/2 passes", 'Q01 | O1 | x | E01. س؟ / Q?', 'a: أ / a. b: ب / b.', 'Key a.', 'Q02 | O1 | x | E01. س؟ / Q?', 'a: أ / a. b: ب / b.', 'Key b.', 'Full key a,a.']), $L);
axg(in_array('the summary key does not agree with the keys of the questions', $p, true), 'summary key checked');

// 3. One option per line (`A — …`), `answer_key=B`, labelled explanation lines.
$L = 'INT-USL-01';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    "{$L}-QUIZ | 1 × 1 | النجاح 1/1 بلا تقريب | pass 1/1",
    "{$L}-Q01 | O1 | recall | E01/E02",
    'أي علم يدرس الطرق؟ / Which discipline studies methods?',
    'A — علم أ / Discipline a',
    'B — علم ب / Discipline b',
    'answer\_key=B',
    'التفسير / Correct: لأنه كذلك. / Because it is so.',
    'عند الخطأ / Incorrect: راجع المقال. Revisit the article.',
]), $L);
axg($p === [] && $qs[0]['answer'] === 'B' && $qs[0]['skill']['ar'] === 'recall', 'lettered option lines read: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
axg($qs[0]['feedback']['incorrect'] === ['ar' => 'راجع المقال.', 'en' => 'Revisit the article.'] && $qs[0]['feedback']['correct']['en'] === 'Because it is so.', 'explanation lines');
$valid($qs);

// 4. `Key B. E01,E02.` evidence after the key; an Arabic-only option (a quoted text) is allowed.
$L = 'INT-QUR-09';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    'خمسة أسئلة؛ نجاح 1/1 دون خصم.',
    'Q01 | O3 | معرفة / recall',
    'أي مما يلي النص؟ / Which is the text?',
    'A ﴿نص مقتبس﴾؛ B شرح عربي / Arabic explanation؛ C شرح آخر / another explanation.',
    'Key A. E01,E09. صحيح: هذا هو النص. / This is the text. خطأ: الشرح غير النص. / Commentary is not the text.',
    'المفتاح A. لا اختبار على غير ذلك.',
]), $L);
axg($p === [] && $qs[0]['options'][0]['text'] === ['ar' => '﴿نص مقتبس﴾', 'en' => ''] && $qs[0]['evidence'] === ["{$L}-E01", "{$L}-E09"], 'Arabic-only option and key evidence: ' . json_encode([$p, $qs[0]['evidence']], JSON_UNESCAPED_UNICODE));
axg($qs[0]['skill'] === ['ar' => 'معرفة', 'en' => 'recall'] && $qs[0]['feedback']['incorrect']['en'] === 'Commentary is not the text.', 'skill and feedback');
$valid($qs);

// 5. Missing parts are reported, never filled in.
[, , $p] = axGenericQuiz($doc(['نجاح 2/2', 'Q01 | O1 | x | E01. س؟ / Q?', 'a: أ / a. b: ب / b.', 'Q02 | O1 | x | E01. س؟ / Q?', 'a: أ / a.', 'Key c.']), 'ADV-AQD-10');
axg(in_array('ADV-AQD-10-Q01: no answer found', $p, true) && in_array('ADV-AQD-10-Q02: fewer than two options read', $p, true), 'missing key and options reported ' . json_encode($p, JSON_UNESCAPED_UNICODE));
[, , $p] = axGenericQuiz($doc(['Q01 | O1 | x | E01. س؟ / Q?', 'a: أ / a. b: ب / b.', 'Key a.']), 'ADV-AQD-10');
axg($p === ['pass mark not found in the quiz header'], 'no pass mark is a problem');
// A document the layout readers already read is never read differently.
$compact = academyParseQuiz($doc(['FND-AQD-01-QUIZ • النجاح 1/1', 'FND-AQD-01-Q01 • O1 • تذكر / recall • E01', 'سؤال؟ / Question?', 'A / أ / a • B / ب / b', 'المفتاح A. صحيح / Correct.']), 'FND-AQD-01');
axg(($compact[1][0]['layout'] ?? null) === null, 'layout readers keep precedence');

// 6. Cards: `R01 O1 E01 | front | back` and `R01 | O1 | E01 | kind. أمام: … خلف: …`, `وجه / Front:` lines.
$L = 'INT-HAD-01';
[$cards, $p] = academyParseFlashcards($doc(["{$L} | Flashcards | v0.1", 'R01 O1 E01 | ما هذا؟ / What is this? | شيء / a thing.', 'R02 O2 E03/E05 | ما ذاك؟ / What is that? | آخر / another.', 'مراجعة 1،3،7 يومًا. No grades.']), $L);
axg($p === [] && count($cards) === 2 && $cards[0]['back'] === ['ar' => 'شيء', 'en' => 'a thing'] && $cards[1]['evidence'] === ["{$L}-E03", "{$L}-E05"], 'pipe cards ' . json_encode([$p, $cards], JSON_UNESCAPED_UNICODE));
$L = 'ADV-AQD-09';
[$cards, $p] = academyParseFlashcards($doc(['FLASHCARDS | review after 1,3,7 days.', 'R01 | O1 | E01 | principle. أمام: ما الأصل؟ / What principle? خلف: أصل / a principle.', 'All short IDs prefixed.']), $L);
axg($p === [] && $cards[0]['front'] === ['ar' => 'ما الأصل؟', 'en' => 'What principle?'] && $cards[0]['kind'] === ['ar' => '', 'en' => 'principle'], 'labelled cards ' . json_encode([$p, $cards], JSON_UNESCAPED_UNICODE));
$L = 'INT-USL-01';
[$cards, $p] = academyParseFlashcards($doc(['بطاقات المراجعة | Retrieval cards', "{$L}-R01 | O1 | مصطلح / term | E01", 'وجه / Front: ما هذا؟ / What is it?', 'ظهر / Back: هو كذا. / It is so.', 'المراجعة بعد 1 و3 أيام.']), $L);
axg($p === [] && $cards[0]['back'] === ['ar' => 'هو كذا.', 'en' => 'It is so'] && $cards[0]['kind'] === ['ar' => 'مصطلح', 'en' => 'term'], 'front/back lines ' . json_encode([$p, $cards], JSON_UNESCAPED_UNICODE));
[$cards, $p] = axGenericFlashcards($doc(['R01 | O1 | E01 | أمام: سؤال فقط / question only']), $L);
axg($cards === [] && $p !== [], 'a card without its back is not written');

// 7. The title written beside the lesson id when no line has the Title style.
[$title, $blocks] = academyParseArticle([['NORMAL_TEXT', 'عنوان الدرس — INT-AQD-06'], ['HEADING_1', 'مقدمة'], ['NORMAL_TEXT', 'نص.']], 'ar', 'INT-AQD-06');
axg($title === 'عنوان الدرس' && count($blocks) === 2, 'title beside the id');
[$title, $blocks] = academyParseArticle([['NORMAL_TEXT', 'مقدمة بلا معرف'], ['NORMAL_TEXT', 'نص.']], 'ar', 'INT-AQD-06');
axg($title === '' && count($blocks) === 2, 'no title invented');
[$title] = academyParseArticle([['TITLE', 'العنوان'], ['NORMAL_TEXT', 'INT-AQD-06']], 'ar', 'INT-AQD-06');
axg($title === 'العنوان', 'the Title style wins');

echo "Academy generic extract tests passed\n";
