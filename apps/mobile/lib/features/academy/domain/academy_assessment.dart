/// Pure assessment rules shared by lesson quizzes and exams.
library;

import 'dart:math';

import 'academy_models.dart';

/// Question types this build can answer and mark with an option id.
const academyOptionTypes = {'multiple_choice', 'true_false', 'scenario'};

bool isOptionQuestion(AcademyQuestion question) =>
    academyOptionTypes.contains(question.type) && question.options.length >= 2;

/// The options in a random order for one sitting. Ids never change, so the
/// answer given is always the option id, whatever position it was shown in.
List<AcademyOption> shuffledOptions(AcademyQuestion question, Random random) {
  // True/false keeps its natural order: reordering it only confuses.
  if (question.type == 'true_false') return question.options;
  return [...question.options]..shuffle(random);
}

/// Correct/total per skill of a marked quiz, for the result breakdown.
Map<String, ({int correct, int total})> skillBreakdown({
  required List<AcademyQuestion> questions,
  required Map<String, AcademyQuestionKey> keys,
  required Map<String, String> answers,
}) {
  final out = <String, ({int correct, int total})>{};
  for (final q in questions) {
    final skill = q.skill;
    if (skill == null) continue;
    final key = keys[q.id];
    final right =
        key != null &&
        key.revision == q.revision &&
        answers[q.id] == key.answer;
    final now = out[skill] ?? (correct: 0, total: 0);
    out[skill] = (correct: now.correct + (right ? 1 : 0), total: now.total + 1);
  }
  return out;
}
