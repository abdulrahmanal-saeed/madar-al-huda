import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat, NumberFormat;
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
import '../data/academy_made_data.dart';
import '../data/academy_path_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_made.dart';
import '../domain/academy_models.dart';
import 'academy_labels.dart';
import 'academy_made_screen.dart';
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
  static const Key failureKey = ValueKey('academy-exam-failure');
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
    AcademyExamFailure.expired,
    AcademyExamFailure.notPublished,
    AcademyExamFailure.notFound,
  };

  bool get _made => isAcademyMadeId(widget.examId);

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
      if (_made) {
        final store = await ref.read(academyUserStoreProvider.future);
        await store?.startExam(widget.examId);
        if (mounted) ref.read(academyProgressVersionProvider.notifier).bump();
      }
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
    // An exam made in the dashboard is described by the made outline.
    final outline = _made ? ref.watch(academyMadeProvider).asData?.value : null;
    final standing = _made
        ? ref.watch(academyMadeStandingProvider).asData?.value
        : null;
    final limit = _made
        ? ref.watch(academyMadeAttemptsProvider(widget.examId)).asData?.value
        : null;
    final AcademyMadeNode? node = outline?.nodes[widget.examId];
    ({int questionCount, int passMark})? blueprint;
    if (_made) {
      if (outline == null || standing == null || limit == null) {
        return Scaffold(
          appBar: AppBar(),
          body: const Center(child: CircularProgressIndicator()),
        );
      }
      if (node != null) {
        blueprint = (
          questionCount: node.questionCount,
          passMark: node.passMark,
        );
      }
    } else {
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
      final exam = catalog.exams[widget.examId];
      if (exam != null) {
        blueprint = (
          questionCount: exam.questionCount,
          passMark: exam.passMark,
        );
      }
    }
    final attempt = _attempt;
    final result = _result;
    final theme = Theme.of(context);
    final failure = _failure == null
        ? null
        : academyExamFailureMessage(l10n, _failure!);
    final failureNote = failure == null
        ? null
        : Padding(
            key: AcademyExamScreen.failureKey,
            padding: const EdgeInsets.only(bottom: AppSpacing.md),
            child: Semantics(
              liveRegion: true,
              child: Text(
                failure,
                style: TextStyle(color: theme.colorScheme.error),
              ),
            ),
          );
    final path = _made ? null : ref.watch(academyPathProvider).asData?.value;
    final retryAt = limit?.retryAt;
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
    if (blueprint == null && attempt == null) {
      body = Text(l10n.academyLessonUnavailable);
    } else if (attempt == null && node != null && !standing!.isOpen(node.id)) {
      body = Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const SizedBox(height: AppSpacing.xl),
          const Center(child: AcademyLockHeader()),
          const SizedBox(height: AppSpacing.lg),
          FilledButton(
            key: AcademyExamScreen.lockedKey,
            onPressed: () =>
                openAcademyMade(context, outline!, standing, node.id),
            child: Text(
              l10n.academyMadeLockedTitle(node.name(l10n.localeName)),
            ),
          ),
        ],
      );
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
            l10n.digits(
              l10n.academyExamIntro(
                blueprint!.questionCount,
                blueprint.passMark,
              ),
            ),
          ),
          if (node?.description?.forLanguage(l10n.localeName)
              case final note?) ...[
            const SizedBox(height: AppSpacing.md),
            Text(note),
          ],
          if (node != null && node.durationMinutes > 0) ...[
            const SizedBox(height: AppSpacing.md),
            Text(
              l10n.academyExamTimeLimit(
                l10n.digits(l10n.academyMadeMinutes(node.durationMinutes)),
              ),
            ),
          ],
          ..._limitNote(l10n, limit),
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
            onTap: retryAt == null ? () => unawaited(_start()) : null,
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
              ..._limitNote(l10n, limit),
              const SizedBox(height: AppSpacing.sm),
              OutlinedButton.icon(
                onPressed: _busy || retryAt != null
                    ? null
                    : () => unawaited(_start()),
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
          if (attempt.endsAt case final endsAt? when result == null)
            _TimeLeft(key: ValueKey(endsAt), endsAt: endsAt),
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
          // Beside the button that failed: the top of a long exam is off screen.
          if (result == null) ?failureNote,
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
      appBar: AppBar(
        title: Text(
          node?.name(l10n.localeName) ?? academyExamTitle(l10n, widget.examId),
        ),
      ),
      body: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          child: ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (attempt == null || result != null) ?failureNote,
                if (_busy) const LinearProgressIndicator(),
                body,
              ],
            ),
          ),
        ),
      ),
    );
  }

  List<Widget> _limitNote(
    AppLocalizations l10n,
    ({bool allowed, int? left, int? retryAt})? limit,
  ) {
    final retryAt = limit?.retryAt;
    final left = limit?.left;
    if (left == null) return const [];
    return [
      const SizedBox(height: AppSpacing.md),
      Text(
        retryAt == null
            ? l10n.digits(l10n.academyExamAttemptsLeft(left))
            : l10n.academyExamRetryAt(
                DateFormat.yMMMd(l10n.localeName).add_jm().format(
                  DateTime.fromMillisecondsSinceEpoch(retryAt * 1000),
                ),
              ),
        key: const ValueKey('academy-exam-limit'),
      ),
    ];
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

/// The time left of an attempt, by this device's clock. The server decides
/// with its own, and allows a little more for the connection.
class _TimeLeft extends StatefulWidget {
  const _TimeLeft({required this.endsAt, super.key});
  final DateTime endsAt;

  @override
  State<_TimeLeft> createState() => _TimeLeftState();
}

class _TimeLeftState extends State<_TimeLeft> {
  late final Timer _tick;

  @override
  void initState() {
    super.initState();
    _tick = Timer.periodic(const Duration(seconds: 1), (_) => setState(() {}));
  }

  @override
  void dispose() {
    _tick.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final left = widget.endsAt.difference(DateTime.now());
    final over = left <= Duration.zero;
    final digits = NumberFormat('00', l10n.localeName);
    final clock = [
      if (left.inHours > 0) digits.format(left.inHours),
      digits.format(left.inMinutes.remainder(60)),
      digits.format(left.inSeconds.remainder(60)),
    ].join(':');
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: over,
        child: Text(
          over
              ? l10n.academyExamTimeOver
              : l10n.digits(l10n.academyExamTimeLeft(clock)),
          key: const ValueKey('academy-exam-time'),
          style: Theme.of(context).textTheme.titleMedium?.copyWith(
            color: over ? Theme.of(context).colorScheme.error : null,
          ),
        ),
      ),
    );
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
  AcademyExamFailure.expired => l10n.academyExamExpired,
};
