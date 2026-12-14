import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../related/presentation/related_content_section.dart';
import '../data/academy_data.dart';
import '../data/academy_path_data.dart';
import '../data/academy_reading.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_blocks.dart';
import '../domain/academy_lesson_state.dart';
import '../domain/academy_models.dart';
import '../domain/academy_path.dart';
import 'academy_activity_panel.dart';
import 'academy_labels.dart';
import 'academy_links_panel.dart';
import 'academy_media_panel.dart';
import 'academy_path_actions.dart';
import 'academy_path_widgets.dart';
import 'academy_widgets.dart';

/// One published lesson: its blocks in the learner's language, adjustable
/// text size, a resumable reading position and completion, all kept on this
/// device. Practice activities sit under the text; quizzes open separately.
class AcademyLessonScreen extends ConsumerStatefulWidget {
  const AcademyLessonScreen({required this.lessonId, super.key});
  final String lessonId;

  static const Key completeKey = ValueKey('academy-complete');
  static const Key quizKey = ValueKey('academy-quiz');

  @override
  ConsumerState<AcademyLessonScreen> createState() =>
      _AcademyLessonScreenState();
}

class _AcademyLessonScreenState extends ConsumerState<AcademyLessonScreen> {
  final _scroll = ScrollController();
  final _read = ValueNotifier<double>(0);
  bool _restored = false;
  bool _openedUpdated = false;
  AcademyUserStore? _store;
  int _revision = 0;

  @override
  void initState() {
    super.initState();
    _scroll.addListener(() => _read.value = _fraction);
  }

  @override
  void dispose() {
    _savePosition();
    _scroll.dispose();
    _read.dispose();
    super.dispose();
  }

  double get _fraction {
    if (!_scroll.hasClients) return 0;
    final max = _scroll.position.maxScrollExtent;
    return max <= 0 ? 0 : (_scroll.offset / max).clamp(0.0, 1.0);
  }

  void _savePosition() {
    final store = _store;
    if (store == null || !_restored || !_scroll.hasClients) return;
    unawaited(
      store
          .savePosition(
            widget.lessonId,
            revision: _revision,
            position: _fraction,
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
    await _store?.completeLesson(widget.lessonId, revision: _revision);
    ref.read(academyProgressVersionProvider.notifier).bump();
    final catalog = ref.read(academyCatalogProvider).asData?.value;
    final path = await ref.read(academyPathProvider.future);
    if (!mounted || catalog == null) return;
    await _showOpened(catalog, path);
  }

  /// After a lesson is completed: what opened because of it.
  Future<void> _showOpened(AcademyCatalog catalog, AcademyPath path) async {
    final lesson = catalog.lessons[widget.lessonId];
    if (lesson == null) return;
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final number = decimalFormat(l10n.localeName).format;
    final ids = catalog.levels[lesson.level]?[lesson.track] ?? const <String>[];
    final index = ids.indexOf(lesson.id);
    final next = index >= 0 && index + 1 < ids.length ? ids[index + 1] : null;
    final nextOpen = next != null && path.lesson(next).isOpen;
    await showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (sheet) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.gutter,
            0,
            AppSpacing.gutter,
            AppSpacing.xl,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Center(
                child: Container(
                  width: 72,
                  height: 72,
                  decoration: BoxDecoration(
                    color: theme.colorScheme.primary,
                    shape: BoxShape.circle,
                  ),
                  child: Icon(
                    Icons.check_rounded,
                    size: 40,
                    color: theme.colorScheme.onPrimary,
                  ),
                ),
              ),
              const SizedBox(height: AppSpacing.md),
              Text(
                lesson.title?.forLanguage(l10n.localeName) ?? lesson.id,
                textAlign: TextAlign.center,
                style: theme.textTheme.titleLarge?.copyWith(
                  fontWeight: FontWeight.w800,
                ),
              ),
              if (nextOpen) ...[
                const SizedBox(height: AppSpacing.lg),
                AcademyWayCard(
                  icon: Icons.lock_open_rounded,
                  title:
                      catalog.lessons[next]?.title?.forLanguage(
                        l10n.localeName,
                      ) ??
                      next,
                  subtitle:
                      '${l10n.academyOpenedNow}${context.labelSeparator}${l10n.academyLessonNumber(number(index + 2))}',
                ),
                const SizedBox(height: AppSpacing.lg),
                FilledButton.icon(
                  onPressed: () {
                    Navigator.of(sheet).pop();
                    openAcademyLesson(
                      context,
                      catalog,
                      path,
                      next,
                      replace: true,
                    );
                  },
                  icon: const Icon(Icons.play_arrow_rounded),
                  label: Text(l10n.academyGoToLesson(number(index + 2))),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final loading = ref.watch(academyLessonCatalogProvider(widget.lessonId));
    if (loading.hasError) {
      return Scaffold(appBar: AppBar(), body: const AcademyRetry());
    }
    final catalog = loading.asData?.value;
    final lesson = catalog?.lessons[widget.lessonId];
    final store = ref.watch(academyUserStoreProvider).asData?.value;
    final progress = ref.watch(academyLessonProgressProvider).asData?.value;
    final scale = ref.watch(academyTextScaleProvider);
    if (catalog == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: MadarLoader()),
      );
    }
    if (lesson == null) {
      return Scaffold(
        appBar: AppBar(),
        body: Padding(
          padding: const EdgeInsets.all(AppSpacing.gutter),
          child: Center(child: Text(l10n.academyLessonUnavailable)),
        ),
      );
    }
    final path = ref.watch(academyPathProvider).asData?.value;
    if (path != null && !path.lesson(lesson.id).isOpen) {
      return _LockedLesson(catalog: catalog, path: path, lesson: lesson);
    }
    _store = store;
    _revision = lesson.revision;
    final mine = progress?[lesson.id];
    if (progress != null && !_restored) {
      // Decided once, when the lesson opens: saving the position below moves
      // the stored revision up, which must not hide the notice at once.
      _openedUpdated =
          mine != null &&
          academyLessonUpdated((
            revision: mine.revision,
            completed: mine.status == AcademyLessonStatus.completed,
          ), lesson);
    }
    if (progress != null) _restore(mine?.position ?? 0);
    final done = mine?.status == AcademyLessonStatus.completed;
    final hasQuiz = lesson.quiz != null && lesson.quiz!.questions.isNotEmpty;
    final blocks = lessonBlocks(lesson.body, l10n.localeName);
    final ids = catalog.levels[lesson.level]?[lesson.track] ?? const [];
    final index = ids.indexOf(lesson.id);
    final previous = index > 0 ? ids[index - 1] : null;
    final next = index >= 0 && index < ids.length - 1 ? ids[index + 1] : null;
    final number = decimalFormat(l10n.localeName).format;

    return Scaffold(
      appBar: AppBar(
        title: Text(lesson.title?.forLanguage(l10n.localeName) ?? lesson.id),
        bottom: PreferredSize(
          preferredSize: const Size.fromHeight(3),
          child: ValueListenableBuilder<double>(
            valueListenable: _read,
            builder: (context, value, _) => LinearProgressIndicator(
              value: value,
              minHeight: 3,
              backgroundColor: theme.colorScheme.surfaceContainerHighest,
            ),
          ),
        ),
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
            _savePosition();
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
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Padding(
                      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                      child: Wrap(
                        spacing: AppSpacing.sm,
                        runSpacing: AppSpacing.sm,
                        children: [
                          Chip(
                            avatar: Icon(
                              academyTrackIcon(lesson.track),
                              size: 18,
                            ),
                            label: Text(academyTrackTitle(l10n, lesson.track)),
                          ),
                          if (index >= 0)
                            Chip(
                              label: Text(
                                '${number(index + 1)} / ${number(ids.length)}',
                              ),
                            ),
                        ],
                      ),
                    ),
                    if (_openedUpdated)
                      Padding(
                        padding: const EdgeInsets.only(bottom: AppSpacing.md),
                        child: Chip(
                          avatar: const Icon(Icons.update, size: 18),
                          label: Text(l10n.academyLessonUpdated),
                        ),
                      ),
                    if (lesson.media.isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.only(bottom: AppSpacing.md),
                        child: AcademyMediaPanel(
                          lessonId: lesson.id,
                          title:
                              lesson.title?.forLanguage(l10n.localeName) ??
                              lesson.id,
                          media: lesson.media,
                        ),
                      ),
                    for (final block in blocks)
                      Padding(
                        padding: const EdgeInsets.only(bottom: AppSpacing.md),
                        child: switch (block.kind) {
                          AcademyBlockKind.heading => Padding(
                            padding: const EdgeInsets.only(top: AppSpacing.md),
                            child: Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Container(
                                  width: 4,
                                  height: 28,
                                  margin: const EdgeInsetsDirectional.only(
                                    end: AppSpacing.md,
                                  ),
                                  decoration: BoxDecoration(
                                    color: theme.colorScheme.primary,
                                    borderRadius: BorderRadius.circular(99),
                                  ),
                                ),
                                Expanded(
                                  child: Text(
                                    block.text,
                                    style: block.level <= 1
                                        ? theme.textTheme.headlineSmall
                                        : theme.textTheme.titleLarge,
                                  ),
                                ),
                              ],
                            ),
                          ),
                          AcademyBlockKind.paragraph => Text(
                            block.text,
                            style: theme.textTheme.bodyLarge?.copyWith(
                              height: 1.9,
                            ),
                          ),
                          AcademyBlockKind.table => SingleChildScrollView(
                            scrollDirection: Axis.horizontal,
                            child: Text(
                              block.text,
                              style: theme.textTheme.bodyMedium,
                            ),
                          ),
                        },
                      ),
                    if (lesson.activities.isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.only(bottom: AppSpacing.md),
                        child: AcademyActivityPanel(
                          lessonId: lesson.id,
                          activities: lesson.activities,
                        ),
                      ),
                    if (lesson.links.isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.only(bottom: AppSpacing.md),
                        child: AcademyLinksPanel(links: lesson.links),
                      ),
                    RelatedContentSection(
                      type: 'academy_lesson',
                      id: lesson.id,
                      // The lesson's own references are the panel above.
                      skipPrefix: 'academy-rel-',
                    ),
                    const SizedBox(height: AppSpacing.lg),
                    if (hasQuiz && !done)
                      MadarActionCard(
                        key: AcademyLessonScreen.quizKey,
                        icon: Icons.quiz_rounded,
                        title: l10n.academyTakeQuiz,
                        subtitle: l10n.academyQuizCompletesLesson,
                        onTap: () =>
                            context.push(AppRoutes.academyQuiz(lesson.id)),
                      )
                    else if (done) ...[
                      MadarActionCard(
                        key: AcademyLessonScreen.completeKey,
                        icon: Icons.check_rounded,
                        title: l10n.academyLessonCompleted,
                        subtitle: l10n.academyLessonDoneNote,
                        done: true,
                      ),
                      if (hasQuiz)
                        Align(
                          alignment: AlignmentDirectional.centerEnd,
                          child: TextButton.icon(
                            key: AcademyLessonScreen.quizKey,
                            onPressed: () =>
                                context.push(AppRoutes.academyQuiz(lesson.id)),
                            icon: const Icon(Icons.refresh_rounded),
                            label: Text(l10n.academyRetakeQuiz),
                          ),
                        ),
                    ] else
                      MadarActionCard(
                        key: AcademyLessonScreen.completeKey,
                        icon: Icons.task_alt_rounded,
                        title: l10n.academyMarkComplete,
                        subtitle: l10n.academyMarkCompleteHint,
                        onTap: store == null ? null : _complete,
                      ),
                    const SizedBox(height: AppSpacing.md),
                    Row(
                      children: [
                        if (previous != null)
                          TextButton.icon(
                            onPressed: () => context.pushReplacement(
                              AppRoutes.academyLesson(previous),
                            ),
                            icon: const Icon(Icons.chevron_left),
                            label: Text(l10n.academyPreviousLesson),
                          ),
                        const Spacer(),
                        if (next != null)
                          TextButton(
                            onPressed: () => path == null
                                ? context.pushReplacement(
                                    AppRoutes.academyLesson(next),
                                  )
                                : openAcademyLesson(
                                    context,
                                    catalog,
                                    path,
                                    next,
                                    replace: true,
                                  ),
                            child: Row(
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                if (path != null &&
                                    !path.lesson(next).isOpen) ...[
                                  const Icon(Icons.lock_outline, size: 18),
                                  const SizedBox(width: AppSpacing.xs),
                                ],
                                Text(l10n.academyNextLesson),
                                const Icon(Icons.chevron_right),
                              ],
                            ),
                          ),
                      ],
                    ),
                    if (next != null &&
                        path != null &&
                        !path.lesson(next).isOpen)
                      Padding(
                        padding: const EdgeInsets.only(top: AppSpacing.xs),
                        child: Text(
                          l10n.academyNextLockedHint,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                        ),
                      ),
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

/// Shown instead of a lesson that is not open yet.
class _LockedLesson extends StatelessWidget {
  const _LockedLesson({
    required this.catalog,
    required this.path,
    required this.lesson,
  });

  final AcademyCatalog catalog;
  final AcademyPath path;
  final AcademyLesson lesson;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final number = decimalFormat(l10n.localeName).format;
    final ids = catalog.levels[lesson.level]?[lesson.track] ?? const <String>[];
    final trackOpen = path.track(lesson.level, lesson.track).isOpen;
    final blocker = path.blockerOf(lesson.id);
    final exam = academyAvailableTrackExam(
      catalog,
      path,
      lesson.level,
      lesson.track,
    );
    return Scaffold(
      appBar: AppBar(
        title: Text(lesson.title?.forLanguage(l10n.localeName) ?? lesson.id),
      ),
      body: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(AppSpacing.gutter),
          child: ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.xl),
                const Center(child: AcademyLockHeader()),
                const SizedBox(height: AppSpacing.lg),
                Text(
                  l10n.academyLessonLockedTitle(
                    number(ids.indexOf(lesson.id) + 1),
                  ),
                  textAlign: TextAlign.center,
                  style: theme.textTheme.titleLarge?.copyWith(
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const SizedBox(height: AppSpacing.sm),
                Text(
                  trackOpen
                      ? l10n.academyLessonLockedBody
                      : l10n.academyTrackLockedTitle(
                          academyTrackTitle(l10n, lesson.track),
                        ),
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodyMedium?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                    height: 1.7,
                  ),
                ),
                const SizedBox(height: AppSpacing.xl),
                if (trackOpen && blocker != null)
                  FilledButton.icon(
                    onPressed: () => context.pushReplacement(
                      AppRoutes.academyLesson(blocker),
                    ),
                    icon: const Icon(Icons.play_arrow_rounded),
                    label: Text(
                      l10n.academyGoToLesson(number(ids.indexOf(blocker) + 1)),
                    ),
                  ),
                if (!trackOpen)
                  FilledButton.icon(
                    onPressed: () => showAcademyTrackLocked(
                      context,
                      catalog,
                      path,
                      lesson.level,
                      lesson.track,
                    ),
                    icon: const Icon(Icons.lock_outline),
                    label: Text(
                      l10n.academyLevelPathHeading(
                        academyLevelTitle(l10n, lesson.level),
                      ),
                    ),
                  ),
                if (trackOpen && exam != null) ...[
                  const SizedBox(height: AppSpacing.sm),
                  OutlinedButton.icon(
                    onPressed: () => context.push(AppRoutes.academyExam(exam)),
                    icon: const Icon(Icons.fast_forward_rounded),
                    label: Text(l10n.academyOrTakeTrackExam),
                  ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}
