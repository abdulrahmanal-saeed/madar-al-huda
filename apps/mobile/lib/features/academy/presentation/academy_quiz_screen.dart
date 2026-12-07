import 'dart:async';
import 'dart:math';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_assessment.dart';
import '../domain/academy_models.dart';
import 'academy_question_card.dart';

/// A lesson quiz, marked on the device from the published keys: it works
/// offline. Attempts are saved with the question revisions the learner saw.
class AcademyQuizScreen extends ConsumerStatefulWidget {
  const AcademyQuizScreen({required this.lessonId, super.key});
  final String lessonId;

  static const Key submitKey = ValueKey('academy-quiz-submit');
  static const Key retryKey = ValueKey('academy-quiz-retry');

  @override
  ConsumerState<AcademyQuizScreen> createState() => _AcademyQuizScreenState();
}

class _AcademyQuizScreenState extends ConsumerState<AcademyQuizScreen> {
  final _answers = <String, String>{};
  late Random _random = Random();
  final _order = <String, List<AcademyOption>>{};
  ({int score, int total, bool? passed})? _result;
  Map<String, ({int correct, int total})> _skills = {};

  void _reset() => setState(() {
    _answers.clear();
    _order.clear();
    _result = null;
    _random = Random();
  });

  Future<void> _submit(
    AcademyLesson lesson,
    List<AcademyQuestion> questions,
    AcademyCatalog catalog,
  ) async {
    final quiz = lesson.quiz!;
    final result = scoreQuiz(
      questions: questions,
      keys: catalog.keys,
      answers: _answers,
      passMark: quiz.passMark,
    );
    setState(() {
      _result = result;
      _skills = skillBreakdown(
        questions: questions,
        keys: catalog.keys,
        answers: _answers,
      );
    });
    final store = await ref.read(academyUserStoreProvider.future);
    if (store == null) return;
    await store.recordAttempt(
      AcademyAttempt(
        kind: 'lesson_quiz',
        assessmentId: quiz.id,
        assessmentRevision: lesson.revision,
        score: result.score,
        total: result.total,
        passMark: quiz.passMark,
        passed: result.passed,
        answers: {
          for (final q in questions)
            q.id: (revision: q.revision, answer: _answers[q.id]),
        },
        breakdown: {
          'skill': {
            for (final e in _skills.entries)
              e.key: {'correct': e.value.correct, 'total': e.value.total},
          },
        },
        takenAt: DateTime.now(),
      ),
    );
    ref.read(academyProgressVersionProvider.notifier).bump();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final catalog = ref.watch(academyCatalogProvider).asData?.value;
    final lesson = catalog?.lessons[widget.lessonId];
    final quiz = lesson?.quiz;
    if (catalog == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: CircularProgressIndicator()),
      );
    }
    if (lesson == null || quiz == null || quiz.questions.isEmpty) {
      return Scaffold(
        appBar: AppBar(),
        body: Center(child: Text(l10n.academyLessonUnavailable)),
      );
    }
    final all = quiz.questions;
    // Only questions this build can show and mark are asked; the rest are
    // reported, never silently dropped.
    final questions = [
      for (final q in all)
        if (isOptionQuestion(q) && catalog.keys.containsKey(q.id)) q,
    ];
    final skipped = all.length - questions.length;
    final marked = _result != null;
    return Scaffold(
      appBar: AppBar(title: Text(l10n.academyQuizTitle)),
      body: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          child: ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (marked) ...[
                  AcademyScoreSummary(
                    score: _result!.score,
                    total: _result!.total,
                    passMark: quiz.passMark,
                    passed: _result!.passed,
                    l10n: l10n,
                  ),
                  AcademyBreakdown(title: l10n.academyBySkill, rows: _skills),
                  const SizedBox(height: AppSpacing.lg),
                ],
                if (skipped > 0)
                  Padding(
                    padding: const EdgeInsets.only(bottom: AppSpacing.md),
                    child: Text(l10n.academyQuestionsSkipped(skipped)),
                  ),
                for (final (i, q) in questions.indexed)
                  AcademyQuestionCard(
                    number: i + 1,
                    question: q,
                    options: _order.putIfAbsent(
                      q.id,
                      () => shuffledOptions(q, _random),
                    ),
                    selected: _answers[q.id],
                    l10n: l10n,
                    marked: marked,
                    answerKey: marked ? catalog.keys[q.id] : null,
                    onSelect: (v) => setState(() => _answers[q.id] = v),
                  ),
                const SizedBox(height: AppSpacing.md),
                if (!marked)
                  FilledButton(
                    key: AcademyQuizScreen.submitKey,
                    onPressed: questions.isEmpty
                        ? null
                        : () => unawaited(_submit(lesson, questions, catalog)),
                    child: Text(l10n.academySubmitAnswers),
                  )
                else
                  OutlinedButton(
                    key: AcademyQuizScreen.retryKey,
                    onPressed: _reset,
                    child: Text(l10n.academyTryAgain),
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
