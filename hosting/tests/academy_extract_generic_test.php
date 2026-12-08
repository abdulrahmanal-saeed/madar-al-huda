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
axg($qs[1]['evidence'] === ["{$L}-E02", "{$L}-E04"] && $qs[0]['objective'] === 'O1' && $qs[0]['skill'] === ['ar' => '', 'en' => 'recall'], 'metadata');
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
axg($p === [] && $qs[0]['answer'] === 'B' && $qs[0]['skill'] === ['ar' => '', 'en' => 'recall'], 'lettered option lines read: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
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

// 8. One line, `OBJ1 E01:` metadata, options separated by `؛` or `;`, bare-number options, a case reference.
$L = 'ADV-ZAK-08';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    "{$L}-QUIZ — 3 أسئلة، نجاح 2/3؛ خيارات A/B/C.",
    'Q01 OBJ1 E03 — هل الأول هو الثاني؟ / Is the first the second? A لا no؛ B نعم yes؛ C أحيانًا sometimes. Key A. صواب: مختلفان / distinct. خطأ: راجع / revisit.',
    'Q02 OBJ3 C06 — 60−10؟ / Model base? A 60 B 50 C 70. Key B. صواب: حسم / deduction.',
    'Q03 OBJ2 understanding E01: ما العلامة؟ / Which sign? a الأولى / first; b الثانية / second; c الثالثة / third. Key a. صحيح: هي. Correct: it is. خطأ: راجع. Incorrect: review.',
    'R01 OBJ1: بطاقة؟ / Card? ظهر البطاقة / card back.',
]), $L);
axg($p === [], 'semicolon and bare-number options: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
axg($qs[0]['objective'] === 'OBJ1' && $qs[0]['options'][1]['text'] === ['ar' => 'نعم', 'en' => 'yes'] && $qs[0]['prompt']['en'] === 'Is the first the second?', 'OBJ metadata and `؛` options');
axg($qs[1]['options'][1]['text'] === ['ar' => '50', 'en' => '50'] && $qs[1]['prompt'] === ['ar' => '60−10؟', 'en' => 'Model base?'], 'a number reads the same in both languages; the case reference is not the prompt');
axg($qs[2]['answer'] === 'a' && $qs[2]['skill']['en'] === 'understanding' && $qs[2]['evidence'] === ["{$L}-E01"] && $qs[2]['feedback']['incorrect'] === ['ar' => 'راجع.', 'en' => 'review.'], 'skill word before the evidence ' . json_encode($qs[2], JSON_UNESCAPED_UNICODE));
$valid($qs);

// 9. A key written as a bare letter after the last option; a later update adds questions after the cards.
$L = 'ADV-FST-01';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    'Quiz 2 objective questions Q01–Q02; 1 point each; pass proposed 2/2 after approval.',
    'Q01 O1 E01: ما الحالة؟ / What is the case? a إكمال / completion؛ b 31؛ c زيادة / addition. a؛ في النص.',
    'Q02 O2 E02: هل يكفي؟ / Is it enough? a نعم؛ b لا؛ c لا أعلم. b.',
]), $L);
axg($p === [] && $qs[0]['answer'] === 'a' && $qs[0]['options'][2]['text'] === ['ar' => 'زيادة', 'en' => 'addition'] && $qs[1]['answer'] === 'b', 'bare key letter: ' . json_encode([$p, $qs], JSON_UNESCAPED_UNICODE));
axg($qs[0]['feedback']['correct']['ar'] === 'في النص.' && $quiz['passMark'] === 2, 'text after a bare key is its explanation');
[, , $p] = axGenericQuiz($doc(['pass 1/1', 'Q01 O1: س؟ / Q? a أ / a؛ b ب / b. d؛ شرح.']), $L);
axg(in_array("{$L}-Q01: no answer found", $p, true), 'a bare letter that is not an option is not a key');

// 10. Option lines `a نص / text` with no separator; options written with the question id and `Answer:`; `Answer key:`
// with `Evidence:` and prompts on two lines.
$L = 'ADV-HAD-02';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    "{$L}-QUIZ | v0.1 | 1 questions", 'النجاح 1/1 بعد الاعتماد.',
    'Q01 OBJ1 understanding E01: من المتكلم؟ / Who speaks?', 'a الشيخ / teacher', 'b الطالب / student', 'Key a. صواب: هو. خطأ: راجع. Correct: it is.',
    'المفتاح a.',
]), $L);
axg($p === [] && array_column($qs[0]['options'], 'id') === ['a', 'b'] && $qs[0]['options'][0]['text'] === ['ar' => 'الشيخ', 'en' => 'teacher'], 'plain lettered lines: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
$L = 'ADV-ETH-02';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    "{$L}-QUIZ | v0.1 | 10 أسئلة", 'اختيار واحد؛ النجاح 1/1.',
    "{$L}-Q01 | OBJ1 | فهم Understanding | E01,E02 | skill: comparison | tags X,Y | single\\_choice", 'ما المعنى؟ / What is meant?',
    "{$L}-Q01-A: الأول / the first", "{$L}-Q01-B: الثاني / the second",
    "Answer: {$L}-Q01-B | alternatives: none", 'Correct feedback: نعم. / Yes.', 'Incorrect feedback: لا. / No.', 'review\\_status: draft',
    'Blueprint: 1 فهم. المفتاح: 01=B',
]), $L);
axg($p === [] && $qs[0]['answer'] === 'B' && $qs[0]['prompt']['en'] === 'What is meant?' && $qs[0]['feedback'] === ['correct' => ['ar' => 'نعم.', 'en' => 'Yes.'], 'incorrect' => ['ar' => 'لا.', 'en' => 'No.']], 'question-id options and Answer: ' . json_encode([$p, $qs[0]], JSON_UNESCAPED_UNICODE));
axg($qs[0]['evidence'] === ["{$L}-E01", "{$L}-E02"] && $qs[0]['skill'] === ['ar' => 'فهم', 'en' => 'Understanding'], 'pipe metadata with descriptive fields');
$L = 'ADV-QUR-02';
[$quiz, $qs, $p] = academyParseQuiz($doc([
    "{$L}-QUIZ | draft v0.1 | 1 questions, 1 point each, pass 1/1 proposed.",
    "{$L}-Q01 | OBJ1 | فهم | Understanding", 'ما الموضوع؟', 'What is the subject?',
    'a: الأول | the first', 'b: الثاني | the second', 'Answer key: a',
    'Correct: لأنه كذا. | Because so.', 'Incorrect: راجع. | Review.', 'Evidence: E01/E02',
]), $L);
axg($p === [] && $qs[0]['prompt'] === ['ar' => 'ما الموضوع؟', 'en' => 'What is the subject?'] && $qs[0]['skill'] === ['ar' => 'فهم', 'en' => 'Understanding'], 'two-line prompt: ' . json_encode([$p, $qs[0]], JSON_UNESCAPED_UNICODE));
axg($qs[0]['evidence'] === ["{$L}-E01", "{$L}-E02"] && $qs[0]['feedback']['incorrect'] === ['ar' => 'راجع.', 'en' => 'Review.'], 'Evidence: line is evidence, not feedback');
$valid($qs);
[, , $p] = axGenericQuiz($doc(['USL quiz | 1 questions single choice | 1/1 proposed mastery.', 'Q01 O1: س؟ / Q? a أ / a; b ب / b. Key b.']), 'ADV-USL-02');
axg($p === [], 'mastery pass mark ' . json_encode($p));

// 11. Cards: back label only; `front؟ / front? back / back` with or without a dash; a note after the last card.
$L = 'ADV-HAD-02';
[$cards, $p] = academyParseFlashcards($doc(['R01 OBJ1 E01: ما السماع؟ / Hearing? خلف: الشيخ يحدث. / Teacher speaks.', 'جدولة 1 و3 أيام.']), $L);
axg($p === [] && $cards[0]['front'] === ['ar' => 'ما السماع؟', 'en' => 'Hearing?'] && $cards[0]['back'] === ['ar' => 'الشيخ يحدث.', 'en' => 'Teacher speaks'], 'back label only ' . json_encode([$p, $cards], JSON_UNESCAPED_UNICODE));
$L = 'ADV-ETH-02';
[$cards, $p] = academyParseFlashcards($doc([
    'R01 | OBJ1 | E01,E02 | مفهوم | ما الإخلاص؟ / What is it? — توجيه القصد. / Directing intent.',
    'R02 E01: ما القسمة؟ / Model share? 50÷10=5 U.', 'R03 OBJ1: الحكم؟ / Ruling? ليس كذلك / not so.', 'معرف كامل ADV-ETH-02-Rxx؛ draft.',
]), $L);
axg($p === [] && count($cards) === 3 && $cards[0]['back'] === ['ar' => 'توجيه القصد.', 'en' => 'Directing intent'] && $cards[0]['kind'] === ['ar' => 'مفهوم', 'en' => ''], 'question-answer cards ' . json_encode([$p, $cards], JSON_UNESCAPED_UNICODE));
axg($cards[1]['back'] === ['ar' => '50÷10=5 U', 'en' => '50÷10=5 U'] && $cards[2]['back'] === ['ar' => 'ليس كذلك', 'en' => 'not so'], 'a formula back reads the same in both languages; a closing note is not a card');

echo "Academy generic extract tests passed\n";
