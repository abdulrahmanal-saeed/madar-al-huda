import 'dart:async';
import 'dart:math';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_made_data.dart';
import '../data/academy_reading.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_assessment.dart';
import '../domain/academy_blocks.dart';
import '../domain/academy_made.dart';
import '../domain/academy_models.dart';
import 'academy_blocks_view.dart';
import 'academy_lesson_screen.dart';
import 'academy_made_screen.dart';
import 'academy_media_panel.dart';
import 'academy_path_widgets.dart';
import 'academy_question_card.dart';
import 'academy_quiz_screen.dart';
import 'academy_structured_answer.dart';
import 'academy_widgets.dart';

Scaffold _message(Widget child) => Scaffold(
  appBar: AppBar(),
  body: Padding(
    padding: const EdgeInsets.all(AppSpacing.gutter),
    child: Center(child: child),
  ),
);

/// The step after [id] in its unit, then in the next units of the subject.
String? _after(AcademyMadeOutline outline, String id) {
  final steps = [
    for (final node in outline.nodes.values)
      if (node.isStep) node.id,
  ];
  final i = steps.indexOf(id);
  if (i < 0 || i + 1 >= steps.length) return null;
  String? subject(String step) {
    final holder = outline.nodes[outline.nodes[step]?.parent];
    return holder?.kind == AcademyMadeKind.unit ? holder?.parent : holder?.id;
  }

  return subject(steps[i + 1]) == subject(id) ? steps[i + 1] : null;
}

/// One lesson made in the dashboard: its text, files, short quiz and
/// completion. The reading place and what was finished stay on this device.
class AcademyMadeLessonScreen extends ConsumerStatefulWidget {
  const AcademyMadeLessonScreen({required this.lessonId, super.key});
  final String lessonId;

  @override
  ConsumerState<AcademyMadeLessonScreen> createState() => _LessonState();
}

class _LessonState extends ConsumerState<AcademyMadeLessonScreen> {
  final _scroll = ScrollController();
  AcademyUserStore? _store;
  bool _restored = false;
  int _version = 0;

  @override
  void dispose() {
    _save();
    _scroll.dispose();
    super.dispose();
  }

  void _save() {
    final store = _store;
    if (store == null || !_restored || !_scroll.hasClients) return;
    final max = _scroll.position.maxScrollExtent;
    unawaited(
      store
          .savePosition(
            widget.lessonId,
            revision: _version,
            position: max <= 0 ? 0 : (_scroll.offset / max).clamp(0.0, 1.0),
          )
          .catchError((Object _) {}),
    );
  }

  void _restore(double position) {
    if (_restored) return;
    _restored = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || !_scroll.hasClients) return;
      _scroll.jumpTo(_scroll.position.maxScrollExtent * position);
    });
  }

  Future<void> _complete() async {
    await _store?.completeLesson(widget.lessonId, revision: _version);
    ref.read(academyProgressVersionProvider.notifier).bump();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final outline = ref.watch(academyMadeProvider).asData?.value;
    final standing = ref.watch(academyMadeStandingProvider).asData?.value;
    if (outline == null || standing == null) {
      return _message(const MadarLoader());
    }
    final node = outline.nodes[widget.lessonId];
    if (node == null) return _message(Text(l10n.academyLessonUnavailable));
    if (!standing.isOpen(node.id)) {
      return Scaffold(
        appBar: AppBar(title: Text(node.name(l10n.localeName))),
        body: Padding(
          padding: const EdgeInsets.all(AppSpacing.gutter),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const SizedBox(height: AppSpacing.xl),
              const Center(child: AcademyLockHeader()),
              const SizedBox(height: AppSpacing.lg),
              FilledButton(
                onPressed: () =>
                    openAcademyMade(context, outline, standing, node.id),
                child: Text(
                  l10n.academyMadeLockedTitle(node.name(l10n.localeName)),
                ),
              ),
            ],
          ),
        ),
      );
    }
    final loading = ref.watch(academyMadeLessonProvider(node.id));
    if (loading.hasError) {
      return Scaffold(
        appBar: AppBar(),
        body: AcademyRetry(
          onRetry: () => ref.invalidate(academyMadeLessonProvider(node.id)),
        ),
      );
    }
    final lesson = loading.asData?.value;
    if (lesson == null) return _message(const MadarLoader());
    final progress = ref.watch(academyLessonProgressProvider).asData?.value;
    _store = ref.watch(academyUserStoreProvider).asData?.value;
    _version = outline.version;
    if (progress != null) _restore(progress[node.id]?.position ?? 0);
    final scale = ref.watch(academyTextScaleProvider);
    final done = standing.isDone(node.id);
    final hasQuiz = lesson.questions.isNotEmpty;
    final next = _after(outline, node.id);
    return Scaffold(
      appBar: AppBar(
        title: Text(lesson.title.forLanguage(l10n.localeName) ?? lesson.id),
        actions: [
          PopupMenuButton<void>(
            tooltip: l10n.academyTextSize,
            icon: const Icon(Icons.text_fields),
            itemBuilder: (_) => [
              PopupMenuItem<void>(
                enabled: false,
                child: Consumer(
                  builder: (context, ref, _) => SizedBox(
                    width: 220,
                    child: Slider(
                      min: AcademyTextScale.min,
                      max: AcademyTextScale.max,
                      value: ref.watch(academyTextScaleProvider),
                      onChanged: (v) =>
                          ref.read(academyTextScaleProvider.notifier).set(v),
                    ),
                  ),
                ),
              ),
            ],
          ),
        ],
      ),
      body: SafeArea(
        top: false,
        child: NotificationListener<ScrollEndNotification>(
          onNotification: (_) {
            _save();
            return false;
          },
          child: SingleChildScrollView(
            controller: _scroll,
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
            child: ResponsiveContent(
              child: MediaQuery.withClampedTextScaling(
                minScaleFactor: scale,
                maxScaleFactor: scale,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    if (lesson.minutes > 0)
                      Padding(
                        padding: const EdgeInsets.only(bottom: AppSpacing.md),
                        child: Text(
                          l10n.digits(l10n.academyMadeMinutes(lesson.minutes)),
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                      ),
                    if (lesson.media.isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.only(bottom: AppSpacing.md),
                        child: AcademyMediaPanel(
                          lessonId: lesson.id,
                          title:
                              lesson.title.forLanguage(l10n.localeName) ??
                              lesson.id,
                          media: lesson.media,
                        ),
                      ),
                    AcademyBlocksView(
                      lessonBlocks(lesson.body, l10n.localeName),
                    ),
                    if (lesson.references.isNotEmpty) ...[
                      AcademySectionHeading(l10n.academyMadeSources),
                      Text(
                        lesson.references,
                        style: Theme.of(context).textTheme.bodyMedium
                            ?.copyWith(height: 1.7),
                      ),
                    ],
                    const SizedBox(height: AppSpacing.lg),
                    if (done)
                      MadarActionCard(
                        key: AcademyLessonScreen.completeKey,
                        icon: Icons.check_rounded,
                        title: l10n.academyLessonCompleted,
                        subtitle: l10n.academyLessonDoneNote,
                        done: true,
                      )
                    else if (!node.quizCompletes)
                      MadarActionCard(
                        key: AcademyLessonScreen.completeKey,
                        icon: Icons.task_alt_rounded,
                        title: l10n.academyMarkComplete,
                        subtitle: l10n.academyMarkCompleteHint,
                        onTap: _store == null
                            ? null
                            : () => unawaited(_complete()),
                      ),
                    if (hasQuiz) ...[
                      const SizedBox(height: AppSpacing.md),
                      MadarActionCard(
                        key: AcademyLessonScreen.quizKey,
                        icon: Icons.quiz_rounded,
                        title: done
                            ? l10n.academyRetakeQuiz
                            : l10n.academyTakeQuiz,
                        subtitle: done ? null : l10n.academyQuizCompletesLesson,
                        onTap: () =>
                            context.push(AppRoutes.academyQuiz(node.id)),
                      ),
                    ],
                    if (next != null) ...[
                      const SizedBox(height: AppSpacing.md),
                      TextButton.icon(
                        key: const ValueKey('academy-made-next'),
                        onPressed: () => openAcademyMade(
                          context,
                          outline,
                          standing,
                          next,
                          replace: true,
                        ),
                        iconAlignment: IconAlignment.end,
                        icon: Icon(
                          standing.isOpen(next)
                              ? Icons.chevron_right
                              : Icons.lock_outline,
                        ),
                        label: Text(academyMadeName(context, outline, next)),
                      ),
                    ],
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// The short quiz of a made lesson, marked on the device.
class AcademyMadeQuizScreen extends ConsumerStatefulWidget {
  const AcademyMadeQuizScreen({required this.lessonId, super.key});
  final String lessonId;

  @override
  ConsumerState<AcademyMadeQuizScreen> createState() => _QuizState();
}

class _QuizState extends ConsumerState<AcademyMadeQuizScreen> {
  final _answers = <String, String?>{};
  final _order = <String, List<AcademyOption>>{};
  var _random = Random();
  ({int score, int total, bool passed})? _result;

  Future<void> _submit(AcademyMadeLesson lesson, int version) async {
    final right = lesson.questions
        .where((q) => _answers[q.id] == lesson.keys[q.id]!.answer)
        .length;
    final result = (
      score: right,
      total: lesson.questions.length,
      passed: right >= lesson.quizPass,
    );
    setState(() => _result = result);
    final store = await ref.read(academyUserStoreProvider.future);
    if (store == null) return;
    await store.recordAttempt(
      AcademyAttempt(
        kind: 'lesson_quiz',
        assessmentId: lesson.id,
        assessmentRevision: version,
        score: result.score,
        total: result.total,
        passMark: lesson.quizPass,
        passed: result.passed,
        answers: {
          for (final q in lesson.questions)
            q.id: (revision: q.revision, answer: _answers[q.id]),
        },
        takenAt: DateTime.now(),
      ),
    );
    ref.read(academyProgressVersionProvider.notifier).bump();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final outline = ref.watch(academyMadeProvider).asData?.value;
    final loading = ref.watch(academyMadeLessonProvider(widget.lessonId));
    if (loading.hasError) {
      return Scaffold(
        appBar: AppBar(),
        body: AcademyRetry(
          onRetry: () =>
              ref.invalidate(academyMadeLessonProvider(widget.lessonId)),
        ),
      );
    }
    final lesson = loading.asData?.value;
    if (outline == null || lesson == null) return _message(const MadarLoader());
    if (!outline.nodes.containsKey(lesson.id) || lesson.questions.isEmpty) {
      return _message(Text(l10n.academyLessonUnavailable));
    }
    final marked = _result != null;
    return Scaffold(
      appBar: AppBar(title: Text(l10n.academyQuizTitle)),
      body: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          child: ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (_result case final result?) ...[
                  AcademyScoreSummary(
                    score: result.score,
                    total: result.total,
                    passMark: lesson.quizPass,
                    passed: result.passed,
                    l10n: l10n,
                  ),
                  const SizedBox(height: AppSpacing.lg),
                ],
                for (final (i, q) in lesson.questions.indexed)
                  if (AcademyStructuredQuestionCard.types.contains(q.type))
                    AcademyStructuredQuestionCard(
                      number: i + 1,
                      question: q,
                      value: _answers[q.id],
                      l10n: l10n,
                      marked: marked,
                      answerKey: marked ? lesson.keys[q.id]!.answer : null,
                      feedback: marked ? lesson.keys[q.id]!.feedback : null,
                      onChanged: (v) => setState(() => _answers[q.id] = v),
                    )
                  else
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
                      answerKey: marked ? lesson.keys[q.id] : null,
                      onSelect: (v) => setState(() => _answers[q.id] = v),
                    ),
                const SizedBox(height: AppSpacing.md),
                if (!marked)
                  FilledButton(
                    key: AcademyQuizScreen.submitKey,
                    onPressed: () =>
                        unawaited(_submit(lesson, outline.version)),
                    child: Text(l10n.academySubmitAnswers),
                  )
                else
                  OutlinedButton(
                    key: AcademyQuizScreen.retryKey,
                    onPressed: () => setState(() {
                      _answers.clear();
                      _order.clear();
                      _random = Random();
                      _result = null;
                    }),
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
