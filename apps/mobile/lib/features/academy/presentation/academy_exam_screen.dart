import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_exam_service.dart';
import '../data/academy_path_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_models.dart';
import 'academy_labels.dart';
import 'academy_path_widgets.dart';
import 'academy_question_card.dart';

/// An exam built and graded by the server (no keys on the device). The
/// result is kept on this device only.
class AcademyExamScreen extends ConsumerStatefulWidget {
  const AcademyExamScreen({required this.examId, super.key});
  final String examId;

  static const Key startKey = ValueKey('academy-exam-start');
  static const Key submitKey = ValueKey('academy-exam-submit');
  static const Key lockedKey = ValueKey('academy-exam-locked');
  static const Key openedKey = ValueKey('academy-exam-opened');

  @override
  ConsumerState<AcademyExamScreen> createState() => _AcademyExamScreenState();
}

class _AcademyExamScreenState extends ConsumerState<AcademyExamScreen> {
  AcademyExamAttempt? _attempt;
  AcademyExamResult? _result;
  final _answers = <String, String?>{};
  bool _busy = false;
  AcademyExamFailure? _failure;

  Future<void> _start() async {
    setState(() {
      _busy = true;
      _failure = null;
    });
    try {
      final attempt = await ref
          .read(academyExamServiceProvider)
          .start(widget.examId);
      if (!mounted) return;
      setState(() {
        _attempt = attempt;
        _result = null;
        _answers.clear();
      });
    } on AcademyExamException catch (e) {
      if (mounted) setState(() => _failure = e.failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _submit() async {
    final attempt = _attempt!;
    setState(() {
      _busy = true;
      _failure = null;
    });
    try {
      final result = await ref
          .read(academyExamServiceProvider)
          .grade(attempt, _answers);
      if (!mounted) return;
      setState(() {
        _result = result;
        _busy = false;
      });
      final store = await ref.read(academyUserStoreProvider.future);
      await store?.recordAttempt(
        AcademyAttempt(
          kind: 'exam',
          assessmentId: attempt.examId,
          assessmentRevision: attempt.examRevision,
          score: result.score,
          total: result.total,
          passMark: result.passMark,
          passed: result.passed,
          answers: {
            for (final q in attempt.questions)
              q.id: (revision: q.revision, answer: _answers[q.id]),
          },
          breakdown: {
            'level': {
              for (final e in result.byLevel.entries)
                e.key: {'correct': e.value.correct, 'total': e.value.total},
            },
            'track': {
              for (final e in result.byTrack.entries)
                e.key: {'correct': e.value.correct, 'total': e.value.total},
            },
          },
          takenAt: DateTime.now(),
        ),
      );
      ref.read(academyProgressVersionProvider.notifier).bump();
    } on AcademyExamException catch (e) {
      if (mounted) setState(() => _failure = e.failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final catalog = ref.watch(academyCatalogProvider).asData?.value;
    final blueprint = catalog?.exams[widget.examId];
    final attempt = _attempt;
    final result = _result;
    final theme = Theme.of(context);
    final failure = _failure == null
        ? null
        : switch (_failure!) {
            AcademyExamFailure.offline => l10n.academyExamOffline,
            AcademyExamFailure.unavailable => l10n.academyExamUnavailable,
            AcademyExamFailure.rejected => l10n.academyExamRejected,
            AcademyExamFailure.tooManyRequests => l10n.academyExamTooMany,
          };
    final path = ref.watch(academyPathProvider).asData?.value;
    final trackExam = RegExp(r'^([A-Z]{3})-([A-Z]{3})-EXAM$')
        .firstMatch(widget.examId);
    final examLevel = trackExam?[1];
    final examTrack = trackExam?[2];
    String? nextTrack;
    if (path != null && examLevel != null) {
      final tracks = path.tracks[examLevel] ?? const <String>[];
      final i = tracks.indexOf(examTrack!);
      if (i >= 0 && i + 1 < tracks.length) nextTrack = tracks[i + 1];
    }
    Widget body;
    if (blueprint == null) {
      body = Text(l10n.academyLessonUnavailable);
    } else if (attempt == null &&
        path != null &&
        !path.canTakeExam(widget.examId)) {
      body = Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const SizedBox(height: AppSpacing.xl),
          const Center(child: AcademyLockHeader()),
          const SizedBox(height: AppSpacing.lg),
          Text(
            l10n.academyExamLockedNote,
            key: AcademyExamScreen.lockedKey,
            textAlign: TextAlign.center,
            style: theme.textTheme.bodyLarge,
          ),
        ],
      );
    } else if (attempt == null) {
      body = Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            l10n.academyExamIntro(blueprint.questionCount, blueprint.passMark),
          ),
          if (examTrack != null) ...[
            const SizedBox(height: AppSpacing.lg),
            AcademyWayCard(
              icon: Icons.lock_open_rounded,
              title: l10n.academyExamIfPassTitle,
              subtitle: l10n.academyExamIfPass,
            ),
            const SizedBox(height: AppSpacing.sm),
            AcademyWayCard(
              icon: Icons.refresh_rounded,
              title: l10n.academyExamIfFailTitle,
              subtitle: l10n.academyExamIfFail,
              secondary: true,
            ),
          ],
          const SizedBox(height: AppSpacing.lg),
          MadarActionCard(
            key: AcademyExamScreen.startKey,
            icon: Icons.play_arrow_rounded,
            title: l10n.academyStartExam,
            subtitle: l10n.academyStartExamHint,
            busy: _busy,
            onTap: () => unawaited(_start()),
          ),
        ],
      );
    } else {
      body = Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (result != null) ...[
            AcademyScoreSummary(
              score: result.score,
              total: result.total,
              passMark: result.passMark,
              passed: result.passed,
              l10n: l10n,
            ),
            AcademyBreakdown(title: l10n.academyByLevel, rows: result.byLevel),
            AcademyBreakdown(title: l10n.academyByTrack, rows: result.byTrack),
            const SizedBox(height: AppSpacing.lg),
            if (result.passed && examLevel != null && nextTrack != null) ...[
              AcademyWayCard(
                key: AcademyExamScreen.openedKey,
                icon: academyTrackIcon(nextTrack),
                title: academyTrackTitle(l10n, nextTrack),
                subtitle: l10n.academyOpenedNow,
              ),
              const SizedBox(height: AppSpacing.sm),
              FilledButton.icon(
                onPressed: () => context.pushReplacement(
                  AppRoutes.academyTrack(examLevel, nextTrack!),
                ),
                icon: const Icon(Icons.play_arrow_rounded),
                label: Text(
                  l10n.academyContinueTrack(academyTrackTitle(l10n, nextTrack)),
                ),
              ),
              const SizedBox(height: AppSpacing.lg),
            ],
            if (!result.passed) ...[
              Text(l10n.academyExamProgressKept),
              const SizedBox(height: AppSpacing.sm),
              OutlinedButton.icon(
                onPressed: _busy ? null : () => unawaited(_start()),
                icon: const Icon(Icons.refresh_rounded),
                label: Text(l10n.academyTryAgain),
              ),
              const SizedBox(height: AppSpacing.lg),
            ],
          ],
          for (final (i, q) in attempt.questions.indexed)
            AcademyQuestionCard(
              number: i + 1,
              question: q,
              options: q.options,
              selected: result == null
                  ? _answers[q.id]
                  : result.review
                        .where((r) => r.id == q.id)
                        .map((r) => r.given)
                        .firstOrNull,
              l10n: l10n,
              marked: result != null,
              answerKey: result == null ? null : _keyFromReview(result, q.id),
              onSelect: (v) => setState(() => _answers[q.id] = v),
            ),
          if (result == null)
            FilledButton(
              key: AcademyExamScreen.submitKey,
              onPressed: _busy ? null : () => unawaited(_submit()),
              child: Text(l10n.academySubmitAnswers),
            ),
        ],
      );
    }
    return Scaffold(
      appBar: AppBar(title: Text(academyExamTitle(l10n, widget.examId))),
      body: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          child: ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (failure != null)
                  Padding(
                    padding: const EdgeInsets.only(bottom: AppSpacing.md),
                    child: Text(
                      failure,
                      style: TextStyle(color: theme.colorScheme.error),
                    ),
                  ),
                if (_busy) const LinearProgressIndicator(),
                body,
              ],
            ),
          ),
        ),
      ),
    );
  }

  /// The server's own review line, shown as a key (never stored as one).
  AcademyQuestionKey? _keyFromReview(AcademyExamResult result, String id) {
    for (final line in result.review) {
      if (line.id == id && line.answer != null) {
        return AcademyQuestionKey(
          revision: line.revision,
          answer: line.answer!,
          feedback: line.feedback,
        );
      }
    }
    return null;
  }
}
