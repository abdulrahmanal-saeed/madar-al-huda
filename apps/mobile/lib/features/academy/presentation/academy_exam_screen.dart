import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_exam_drafts.dart';
import '../data/academy_exam_service.dart';
import '../data/academy_path_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_models.dart';
import 'academy_labels.dart';
import 'academy_path_widgets.dart';
import 'academy_question_card.dart';
import 'academy_structured_answer.dart';
import 'academy_widgets.dart';

/// An exam built and graded by the server (no keys on the device). The
/// result is kept on this device only. An unfinished attempt is kept on the
/// device and resumed: the server pinned it to the exam version it began
/// with, so it is answered and graded on that version.
class AcademyExamScreen extends ConsumerStatefulWidget {
  const AcademyExamScreen({required this.examId, super.key});
  final String examId;

  static const Key startKey = ValueKey('academy-exam-start');
  static const Key submitKey = ValueKey('academy-exam-submit');
  static const Key lockedKey = ValueKey('academy-exam-locked');
  static const Key openedKey = ValueKey('academy-exam-opened');
  static const Key resumedKey = ValueKey('academy-exam-resumed');

  @override
  ConsumerState<AcademyExamScreen> createState() => _AcademyExamScreenState();
}

class _AcademyExamScreenState extends ConsumerState<AcademyExamScreen> {
  AcademyExamAttempt? _attempt;
  AcademyExamResult? _result;
  final _answers = <String, String?>{};
  bool _busy = false;
  bool _resumed = false;
  AcademyExamFailure? _failure;

  @override
  void initState() {
    super.initState();
    final draft = ref.read(academyExamDraftsProvider).read(widget.examId);
    if (draft != null) {
      _attempt = draft.attempt;
      _answers.addAll(draft.answers);
      _resumed = true;
    }
  }

  void _answer(String id, String? value) {
    setState(() => _answers[id] = value);
    final attempt = _attempt;
    if (attempt != null && _result == null) {
      unawaited(ref.read(academyExamDraftsProvider).save(attempt, _answers));
    }
  }

  /// Failures after which the attempt cannot be graded any more: the draft
  /// is dropped and the learner starts a new attempt.
  static const _attemptGone = {
    AcademyExamFailure.attemptNotFound,
    AcademyExamFailure.versionNotFound,
    AcademyExamFailure.alreadySubmitted,
    AcademyExamFailure.notPublished,
    AcademyExamFailure.notFound,
  };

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
        _resumed = false;
        _answers.clear();
      });
      await ref.read(academyExamDraftsProvider).save(attempt, _answers);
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
      await ref.read(academyExamDraftsProvider).clear(attempt.examId);
      if (!mounted) return;
      setState(() {
        _result = result;
        _busy = false;
        _resumed = false;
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
      // Offline or busy: the answers stay on the device; submitting again is
      // safe (the server grades an attempt once).
      if (_attemptGone.contains(e.failure)) {
        await ref.read(academyExamDraftsProvider).clear(attempt.examId);
        if (mounted) setState(() => _attempt = null);
      }
      if (mounted) setState(() => _failure = e.failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final loading = ref.watch(academyCatalogProvider);
    if (loading.hasError) {
      return Scaffold(appBar: AppBar(), body: const AcademyRetry());
    }
    final catalog = loading.asData?.value;
    if (catalog == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: CircularProgressIndicator()),
      );
    }
    final blueprint = catalog.exams[widget.examId];
    final attempt = _attempt;
    final result = _result;
    final theme = Theme.of(context);
    final failure = _failure == null
        ? null
        : academyExamFailureMessage(l10n, _failure!);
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
          if (_resumed && result == null)
            Padding(
              key: AcademyExamScreen.resumedKey,
              padding: const EdgeInsets.only(bottom: AppSpacing.md),
              child: Text(l10n.academyExamResumed),
            ),
          for (final (i, q) in attempt.questions.indexed)
            if (AcademyStructuredQuestionCard.types.contains(q.type))
              AcademyStructuredQuestionCard(
                number: i + 1,
                question: q,
                value: result == null
                    ? _answers[q.id]
                    : _reviewLine(result, q.id)?.given,
                l10n: l10n,
                marked: result != null,
                answerKey: result == null
                    ? null
                    : _reviewLine(result, q.id)?.answer,
                feedback: result == null
                    ? null
                    : _reviewLine(result, q.id)?.feedback,
                onChanged: (v) => _answer(q.id, v),
              )
            else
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
                onSelect: (v) => _answer(q.id, v),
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

  AcademyReviewLine? _reviewLine(AcademyExamResult result, String id) {
    for (final line in result.review) {
      if (line.id == id) return line;
    }
    return null;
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

/// The learner-facing reason for each exam failure, in the interface language.
String academyExamFailureMessage(
  AppLocalizations l10n,
  AcademyExamFailure failure,
) => switch (failure) {
  AcademyExamFailure.offline => l10n.academyExamOffline,
  AcademyExamFailure.unavailable => l10n.academyExamUnavailable,
  AcademyExamFailure.rejected => l10n.academyExamRejected,
  AcademyExamFailure.tooManyRequests => l10n.academyExamTooMany,
  AcademyExamFailure.notFound => l10n.academyExamNotFound,
  AcademyExamFailure.notPublished => l10n.academyExamNotPublished,
  AcademyExamFailure.versionNotFound => l10n.academyExamVersionGone,
  AcademyExamFailure.invalidConfiguration => l10n.academyExamNotReady,
  AcademyExamFailure.invalidAnswerKey => l10n.academyExamNotReady,
  AcademyExamFailure.attemptNotFound => l10n.academyExamAttemptGone,
  AcademyExamFailure.alreadySubmitted => l10n.academyExamAlreadySubmitted,
  AcademyExamFailure.prerequisitesNotMet => l10n.academyExamLockedNote,
  AcademyExamFailure.serverError => l10n.academyExamServerError,
};
