import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_reading.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_blocks.dart';
import '../domain/academy_lesson_state.dart';
import 'academy_activity_panel.dart';
import 'academy_links_panel.dart';
import 'academy_media_panel.dart';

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
  bool _restored = false;
  bool _openedUpdated = false;
  AcademyUserStore? _store;
  int _revision = 0;

  @override
  void dispose() {
    _savePosition();
    _scroll.dispose();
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
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final catalog = ref.watch(academyCatalogProvider).asData?.value;
    final lesson = catalog?.lessons[widget.lessonId];
    final store = ref.watch(academyUserStoreProvider).asData?.value;
    final progress = ref.watch(academyLessonProgressProvider).asData?.value;
    final scale = ref.watch(academyTextScaleProvider);
    if (catalog == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: CircularProgressIndicator()),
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
    final blocks = lessonBlocks(lesson.body, l10n.localeName);
    final ids = catalog.levels[lesson.level]?[lesson.track] ?? const [];
    final index = ids.indexOf(lesson.id);
    final previous = index > 0 ? ids[index - 1] : null;
    final next = index >= 0 && index < ids.length - 1 ? ids[index + 1] : null;

    return Scaffold(
      appBar: AppBar(
        title: Text(lesson.title?.forLanguage(l10n.localeName) ?? lesson.id),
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
                          AcademyBlockKind.heading => Text(
                            block.text,
                            style: block.level <= 1
                                ? theme.textTheme.headlineSmall
                                : theme.textTheme.titleLarge,
                          ),
                          AcademyBlockKind.paragraph => Text(
                            block.text,
                            style: theme.textTheme.bodyLarge?.copyWith(
                              height: 1.8,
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
                    const SizedBox(height: AppSpacing.lg),
                    FilledButton.icon(
                      key: AcademyLessonScreen.completeKey,
                      onPressed: done || store == null ? null : _complete,
                      icon: Icon(done ? Icons.check_circle : Icons.check),
                      label: Text(
                        done
                            ? l10n.academyLessonCompleted
                            : l10n.academyMarkComplete,
                      ),
                    ),
                    if (lesson.quiz != null &&
                        lesson.quiz!.questions.isNotEmpty) ...[
                      const SizedBox(height: AppSpacing.sm),
                      OutlinedButton(
                        key: AcademyLessonScreen.quizKey,
                        onPressed: () =>
                            context.push(AppRoutes.academyQuiz(lesson.id)),
                        child: Text(l10n.academyTakeQuiz),
                      ),
                    ],
                    const SizedBox(height: AppSpacing.md),
                    Row(
                      children: [
                        if (previous != null)
                          TextButton(
                            onPressed: () => context.pushReplacement(
                              AppRoutes.academyLesson(previous),
                            ),
                            child: Text(l10n.academyPreviousLesson),
                          ),
                        const Spacer(),
                        if (next != null)
                          TextButton(
                            onPressed: () => context.pushReplacement(
                              AppRoutes.academyLesson(next),
                            ),
                            child: Text(l10n.academyNextLesson),
                          ),
                      ],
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
